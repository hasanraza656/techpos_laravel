<?php

namespace App\Http\Controllers\Api;

use App\Domain\Operations\Decimal;
use App\Domain\Operations\ExpiryLots;
use App\Domain\Operations\OperationScope;
use App\Domain\Operations\SerialNumbers;
use App\Domain\Operations\StockLedger;
use App\Domain\Operations\SupplierLedger;
use App\Http\Controllers\Controller;
use App\Services\Entitlements;
use App\Support\Audit;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Goods receipts (GRN, "maal wasool"): the append-only event that adds stock immediately and
 * raises what we owe the supplier. With or without a purchase order.
 */
class GoodsReceiptController extends Controller
{
    private const MONEY = '/^\d{1,10}(?:\.\d{1,2})?$/';

    private function receipt(TenantContext $c, string $uuid): object
    {
        $g = DB::table('goods_receipts')->where('tenant_id', $c->tenant->id)->where('public_id', $uuid)->first();
        abort_unless($g, 404, 'Goods receipt not found.');

        return $g;
    }

    /** Receipt totals from their stored line totals. */
    private function totals(TenantContext $c, array $ids): array
    {
        return DB::table('goods_receipt_lines')->where('tenant_id', $c->tenant->id)->whereIn('goods_receipt_id', $ids)->get(['goods_receipt_id', 'line_total'])
            ->groupBy('goods_receipt_id')->map(fn ($lines) => Decimal::sum($lines->pluck('line_total')->map(fn ($v) => (string) $v)))->all();
    }

    public function index(Request $r, TenantContext $c, OperationScope $scope)
    {
        $d = $r->validate(['supplier' => 'nullable|uuid', 'branch' => 'nullable|uuid', 'purchase_order' => 'nullable|uuid', 'page' => 'sometimes|integer|min:1']);
        $allowed = $scope->branchIds(['purchases.receive']);
        abort_if($allowed === [], 403, 'You do not have permission for this action.');
        app(Entitlements::class)->authorize($c->tenant->id, 'purchases');
        $q = DB::table('goods_receipts')->where('tenant_id', $c->tenant->id);
        if ($allowed !== null) {
            $q->whereIn('branch_id', $allowed);
        }
        if (! empty($d['branch'])) {
            $q->where('branch_id', $scope->branch($d['branch'], 'purchases.receive')->id);
        }
        foreach (['supplier' => 'suppliers', 'purchase_order' => 'purchase_orders'] as $field => $table) {
            if (! empty($d[$field])) {
                $id = DB::table($table)->where('tenant_id', $c->tenant->id)->where('public_id', $d[$field])->value('id');
                abort_unless($id, 404, 'Not found.');
                $q->where($field.'_id', $id);
            }
        }
        $page = $q->orderByDesc('id')->paginate(50);
        $rows = collect($page->items());
        $suppliers = DB::table('suppliers')->where('tenant_id', $c->tenant->id)->whereIn('id', $rows->pluck('supplier_id')->unique())->get(['id', 'public_id', 'name'])->keyBy('id');
        $branches = DB::table('branches')->where('tenant_id', $c->tenant->id)->whereIn('id', $rows->pluck('branch_id')->unique())->get(['id', 'public_id', 'name'])->keyBy('id');
        $orders = DB::table('purchase_orders')->where('tenant_id', $c->tenant->id)->whereIn('id', $rows->pluck('purchase_order_id')->filter()->unique())->get(['id', 'public_id', 'number'])->keyBy('id');
        $totals = $this->totals($c, $rows->pluck('id')->all());
        $page->setCollection($rows->map(fn ($g) => [
            'public_id' => $g->public_id, 'number' => $g->number,
            'supplier' => ['public_id' => $suppliers[$g->supplier_id]->public_id, 'name' => $suppliers[$g->supplier_id]->name],
            'branch' => $branches[$g->branch_id]->name ?? null, 'branch_public_id' => $branches[$g->branch_id]->public_id ?? null,
            'purchase_order' => $g->purchase_order_id && $orders->has($g->purchase_order_id) ? ['public_id' => $orders[$g->purchase_order_id]->public_id, 'number' => $orders[$g->purchase_order_id]->number] : null,
            'supplier_invoice_reference' => $g->supplier_invoice_reference,
            'total' => $totals[$g->id] ?? '0.00',
            'created_at' => Carbon::parse($g->created_at, 'UTC')->toIso8601String(),
        ]));

        return $page;
    }

    public function show(string $receipt, TenantContext $c)
    {
        $g = $this->receipt($c, $receipt);
        $c->authorize('purchases.receive', $g->branch_id);
        app(Entitlements::class)->authorize($c->tenant->id, 'purchases');

        return $this->document($c, $g);
    }

    public function document(TenantContext $c, object $g): array
    {
        $supplier = DB::table('suppliers')->where('tenant_id', $c->tenant->id)->where('id', $g->supplier_id)->first(['public_id', 'name', 'phone']);
        $branch = DB::table('branches')->where('id', $g->branch_id)->first(['public_id', 'name']);
        $warehouse = DB::table('warehouses')->where('id', $g->warehouse_id)->first(['public_id', 'name']);
        $order = $g->purchase_order_id ? DB::table('purchase_orders')->where('id', $g->purchase_order_id)->first(['public_id', 'number', 'status']) : null;
        $lines = DB::table('goods_receipt_lines as l')->join('products as p', 'p.id', '=', 'l.product_id')->leftJoin('purchase_order_lines as pl', 'pl.id', '=', 'l.purchase_order_line_id')
            ->leftJoin('stock_expiry_lots as x', fn ($j) => $j->on('x.tenant_id', '=', 'l.tenant_id')->on('x.product_id', '=', 'l.product_id')->where('x.source_type', 'goods_receipt')->where('x.source_id', $g->public_id))
            ->where('l.tenant_id', $c->tenant->id)->where('l.goods_receipt_id', $g->id)->orderBy('l.position')->orderBy('l.id')
            ->get(['l.quantity', 'l.unit_cost', 'l.line_total', 'l.product_id', 'p.public_id as product', 'p.name', 'p.sku', 'pl.public_id as purchase_order_line', 'x.expiry_date']);
        $serials = app(SerialNumbers::class)->forSource($c->tenant->id, 'goods_receipt', $g->public_id, 'received');
        // Immutable ledger rows, so the balances stay stable on reprint.
        $entries = DB::table('supplier_ledger')->where('tenant_id', $c->tenant->id)->where('goods_receipt_id', $g->id)->orderBy('id')->get();
        $purchase = $entries->firstWhere('type', 'purchase');
        $payment = $entries->firstWhere('type', 'payment');
        $before = $purchase ? bcsub(SupplierLedger::money($purchase->balance_after), SupplierLedger::money($purchase->amount), 2) : null;
        $after = $payment ? SupplierLedger::money($payment->balance_after) : ($purchase ? SupplierLedger::money($purchase->balance_after) : null);

        return [
            'public_id' => $g->public_id, 'number' => $g->number,
            'supplier' => ['public_id' => $supplier->public_id, 'name' => $supplier->name, 'phone' => $supplier->phone, 'balance_before' => $before, 'balance_after' => $after],
            'branch' => $branch?->name, 'branch_public_id' => $branch?->public_id, 'warehouse' => $warehouse?->name, 'warehouse_public_id' => $warehouse?->public_id,
            'purchase_order' => $order ? ['public_id' => $order->public_id, 'number' => $order->number, 'status' => $order->status] : null,
            'supplier_invoice_reference' => $g->supplier_invoice_reference, 'supplier_invoice_date' => $g->supplier_invoice_date, 'note' => $g->note,
            'received_by' => DB::table('users')->where('id', $g->received_by)->value('name'),
            'created_at' => Carbon::parse($g->created_at, 'UTC')->toIso8601String(),
            'lines' => $lines->map(fn ($l) => [
                'product' => ['public_id' => $l->product, 'name' => $l->name, 'sku' => $l->sku],
                'quantity' => bcadd((string) $l->quantity, '0', 3), 'unit_cost' => bcadd((string) $l->unit_cost, '0', 4), 'line_total' => SupplierLedger::money($l->line_total),
                'purchase_order_line' => $l->purchase_order_line,
                'expiry_date' => $l->expiry_date === null ? null : substr((string) $l->expiry_date, 0, 10),
                'serials' => $serials[$l->product_id] ?? [],
            ])->values()->all(),
            'total' => Decimal::sum($lines->pluck('line_total')->map(fn ($v) => (string) $v)),
            'payment' => $payment ? ['public_id' => $payment->public_id, 'method' => $payment->method, 'amount' => bcsub('0', SupplierLedger::money($payment->amount), 2), 'reference' => $payment->reference] : null,
        ];
    }

    public function store(Request $r, TenantContext $c, OperationScope $scope, StockLedger $stock, SupplierLedger $ledger, ExpiryLots $expiry, SerialNumbers $serials)
    {
        $d = $r->validate([
            'supplier' => 'required|uuid', 'branch' => 'required|uuid', 'warehouse' => 'required|uuid', 'purchase_order' => 'nullable|uuid',
            'supplier_invoice_reference' => 'nullable|string|max:120', 'supplier_invoice_date' => 'nullable|date_format:Y-m-d', 'note' => 'nullable|string|max:1000',
            'lines' => 'required|array|min:1|max:200', 'lines.*' => 'required|array:product,quantity,unit_cost,purchase_order_line,expiry_date,serials',
            // One line per product: a receipt posts one stock movement per product.
            'lines.*.product' => 'required|uuid|distinct', 'lines.*.quantity' => ['required', 'string', 'regex:'.PurchaseOrderController::QUANTITY],
            'lines.*.unit_cost' => ['required', 'string', 'regex:'.PurchaseOrderController::COST], 'lines.*.purchase_order_line' => 'nullable|uuid|distinct',
            // Optional expiry date of the received stock; recorded as an expiry lot (basic expiry tracking).
            'lines.*.expiry_date' => ExpiryLots::dateRules($c->tenant),
            // IMEIs / serial numbers of the received units; required (one per unit) for serial-tracked products.
            'lines.*.serials' => SerialNumbers::rules(), 'lines.*.serials.*' => SerialNumbers::itemRules(),
            'payment' => 'nullable|array:method,amount,reference,shift', 'payment.method' => 'required_with:payment|in:cash,bank_transfer,external_card',
            'payment.amount' => ['required_with:payment', 'string', 'regex:'.self::MONEY], 'payment.reference' => 'nullable|string|min:4|max:120', 'payment.shift' => 'nullable|uuid',
            'idempotency_key' => 'required|uuid',
        ], [
            'lines.*.quantity.regex' => 'Quantity must be a positive number with at most 3 decimal places.', 'lines.*.unit_cost.regex' => 'Unit cost must be a non-negative amount with at most 4 decimal places.',
            'lines.*.product.distinct' => 'Each product can appear only once.', 'payment.amount.regex' => 'Amount must be a positive amount with at most 2 decimal places.', 'payment.reference.min' => 'The reference must be at least 4 characters.',
        ]);
        $b = $scope->branch($d['branch'], 'purchases.receive');
        $w = $scope->warehouse($d['warehouse'], $b->id);
        // Purchasing depends on suppliers and inventory, so this also requires both to be on.
        app(Entitlements::class)->authorize($c->tenant->id, 'purchases');
        $supplier = DB::table('suppliers')->where('tenant_id', $c->tenant->id)->where('public_id', $d['supplier'])->whereNull('deleted_at')->first();
        abort_unless($supplier, 404, 'Supplier not found.');
        $pay = null;
        if (! empty($d['payment'])) {
            $pay = ['method' => $d['payment']['method'], 'amount' => Decimal::input($d['payment']['amount']), 'reference' => $d['payment']['reference'] ?? null, 'shift' => null];
            if (bccomp($pay['amount'], '0', 2) <= 0) {
                Decimal::fail('payment.amount', 'Payment amount must be positive.');
            }
            if ($pay['method'] !== 'cash' && empty($pay['reference'])) {
                Decimal::fail('payment.reference', 'Bank and card payments need a reference.');
            }
        }
        foreach ($d['lines'] as $i => $l) {
            if (! empty($l['purchase_order_line']) && empty($d['purchase_order'])) {
                Decimal::fail("lines.$i.purchase_order_line", 'Choose the purchase order this line belongs to.');
            }
            if (bccomp(Decimal::input($l['quantity'], 3), '0', 3) <= 0) {
                Decimal::fail("lines.$i.quantity", 'Quantity must be positive.');
            }
        }
        $payload = $d;
        unset($payload['idempotency_key']);
        $hash = SupplierLedger::hash(['kind' => 'goods_receipt', 'payload' => $payload]);
        $key = $d['idempotency_key'];
        $replay = function () use ($c, $key, $hash) {
            $old = DB::table('goods_receipts')->where('tenant_id', $c->tenant->id)->where('idempotency_key', $key)->first();
            if ($old) {
                abort_unless(hash_equals($old->payload_hash, $hash) && (int) $old->received_by === $c->user->id, 409, 'Idempotency key is bound to a different goods receipt.');
            }

            return $old;
        };

        try {
            $g = DB::transaction(function () use ($c, $d, $b, $w, $supplier, $pay, $hash, $key, $replay, $stock, $ledger, $expiry, $serials) {
                // Lock order: branch, shift, products (by id), purchase order, stock balances, supplier.
                DB::table('branches')->where('id', $b->id)->lockForUpdate()->first();
                if ($old = $replay()) {
                    return $old;
                }
                abort_if(DB::table('supplier_ledger')->where('tenant_id', $c->tenant->id)->where('idempotency_key', $key)->exists(), 409, 'Idempotency key is bound to a different supplier ledger entry.');
                if ($pay && $pay['method'] === 'cash') {
                    // Cash paid on delivery comes out of the receiver's own open drawer in this branch.
                    $shifts = DB::table('register_shifts')->where('tenant_id', $c->tenant->id)->where('branch_id', $b->id);
                    $shift = ! empty($d['payment']['shift'])
                        ? $shifts->where('public_id', $d['payment']['shift'])->lockForUpdate()->first()
                        : $shifts->where('user_id', $c->user->id)->whereNull('closed_at')->orderByDesc('id')->lockForUpdate()->first();
                    if (! empty($d['payment']['shift'])) {
                        abort_unless($shift, 404, 'Shift not found.');
                    }
                    if (! $shift) {
                        Decimal::fail('payment.method', 'Open your shift to pay cash; it comes out of that drawer.');
                    }
                    SupplierLedger::assertOwnOpenShift($c, $shift);
                    $pay['shift'] = $shift;
                }
                $products = DB::table('products')->where('tenant_id', $c->tenant->id)->whereIn('public_id', array_column($d['lines'], 'product'))->whereNull('deleted_at')
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('public_id');
                $order = null;
                $orderLines = collect();
                if (! empty($d['purchase_order'])) {
                    $order = DB::table('purchase_orders')->where('tenant_id', $c->tenant->id)->where('public_id', $d['purchase_order'])->lockForUpdate()->first();
                    abort_unless($order, 404, 'Purchase order not found.');
                    if ((int) $order->supplier_id !== (int) $supplier->id) {
                        Decimal::fail('purchase_order', 'This order belongs to a different supplier.');
                    }
                    if (! in_array($order->status, ['ordered', 'partially_received'], true)) {
                        Decimal::fail('purchase_order', 'This order cannot receive any more goods.');
                    }
                    if ((int) $order->branch_id !== (int) $b->id) {
                        Decimal::fail('branch', 'Goods for this order must be received at its branch.');
                    }
                    $orderLines = DB::table('purchase_order_lines')->where('tenant_id', $c->tenant->id)->where('purchase_order_id', $order->id)->get()->keyBy('public_id');
                }
                $lines = [];
                foreach ($d['lines'] as $i => $l) {
                    $p = $products->get($l['product']);
                    if (! $p) {
                        Decimal::fail("lines.$i.product", 'This product was not found.');
                    }
                    if (! $p->track_stock) {
                        Decimal::fail("lines.$i.product", 'A non-stock service cannot be received into stock.');
                    }
                    $qty = Decimal::input($l['quantity'], 3);
                    if ($p->type === 'standard' && bccomp($qty, bcdiv($qty, '1', 0), 3) !== 0) {
                        Decimal::fail("lines.$i.quantity", 'This product requires whole units.');
                    }
                    $orderLine = null;
                    if (! empty($l['purchase_order_line'])) {
                        $orderLine = $orderLines->get($l['purchase_order_line']);
                        if (! $orderLine) {
                            Decimal::fail("lines.$i.purchase_order_line", 'This line is not part of the purchase order.');
                        }
                        if ((int) $orderLine->product_id !== (int) $p->id) {
                            Decimal::fail("lines.$i.purchase_order_line", 'This order line is for a different product.');
                        }
                    }
                    $cost = Decimal::input($l['unit_cost'], 4);
                    $lines[] = ['product' => $p, 'quantity' => $qty, 'unit_cost' => $cost, 'line_total' => Decimal::multiply($qty, $cost, 2), 'order_line' => $orderLine, 'expiry_date' => $l['expiry_date'] ?? null,
                        'serials' => SerialNumbers::prepare($p, $l['serials'] ?? [], $qty, "lines.$i.serials")];
                }
                $uuid = (string) Str::uuid();
                // Date part follows the business day (tenant timezone), like sale receipts.
                $number = 'TP-GRN-'.now($c->tenant->timezone ?: 'UTC')->format('ymd').'-'.strtoupper(str_replace('-', '', $uuid));
                foreach ($lines as $line) {
                    $stock->move($c->tenant->id, $b->id, $w->id, $line['product'], $line['quantity'], 'goods_receipt', 'goods_receipt', $uuid, $c->user->id, 'Goods receipt '.$number, $line['unit_cost']);
                    if ($line['expiry_date'] !== null) {
                        $expiry->record($c->tenant->id, $b->id, $w->id, $line['product'], $line['quantity'], $line['expiry_date'], 'goods_receipt', $uuid, $c->user->id, 'Goods receipt '.$number);
                    }
                }
                // Serials after every stock balance is locked (branch -> products -> balances -> serials).
                foreach ($lines as $i => $line) {
                    $serials->receive($c->tenant->id, $b->id, $w->id, $line['product'], $line['serials'], 'goods_receipt', $uuid, $c->user->id, 'Goods receipt '.$number, "lines.$i.serials");
                }
                $id = DB::table('goods_receipts')->insertGetId([
                    'tenant_id' => $c->tenant->id, 'public_id' => $uuid, 'number' => $number, 'supplier_id' => $supplier->id, 'branch_id' => $b->id, 'warehouse_id' => $w->id,
                    'purchase_order_id' => $order?->id, 'supplier_invoice_reference' => $d['supplier_invoice_reference'] ?? null, 'supplier_invoice_date' => $d['supplier_invoice_date'] ?? null,
                    'note' => $d['note'] ?? null, 'received_by' => $c->user->id, 'idempotency_key' => $key, 'payload_hash' => $hash, 'created_at' => now(),
                ]);
                foreach ($lines as $position => $line) {
                    DB::table('goods_receipt_lines')->insert([
                        'tenant_id' => $c->tenant->id, 'goods_receipt_id' => $id, 'product_id' => $line['product']->id, 'purchase_order_line_id' => $line['order_line']?->id,
                        'position' => $position, 'quantity' => $line['quantity'], 'unit_cost' => $line['unit_cost'], 'line_total' => $line['line_total'],
                    ]);
                }
                if ($order) {
                    foreach ($lines as $line) {
                        if ($line['order_line']) {
                            // Over-receiving is allowed (suppliers sometimes send extra); the cache just reflects it.
                            DB::table('purchase_order_lines')->where('id', $line['order_line']->id)->update(['quantity_received' => bcadd((string) $line['order_line']->quantity_received, $line['quantity'], 3)]);
                        }
                    }
                    $complete = DB::table('purchase_order_lines')->where('tenant_id', $c->tenant->id)->where('purchase_order_id', $order->id)->get()
                        ->every(fn ($l) => bccomp((string) $l->quantity_received, (string) $l->quantity_ordered, 3) >= 0);
                    DB::table('purchase_orders')->where('id', $order->id)->update(['status' => $complete ? 'received' : 'partially_received', 'version' => $order->version + 1, 'updated_at' => now()]);
                }
                $g = DB::table('goods_receipts')->find($id);
                $total = Decimal::sum(array_column($lines, 'line_total'));
                $ledger->purchase($c, $ledger->lock($c->tenant->id, $supplier->id), $g, $total, $pay, $key, $hash);
                Audit::record('goods_receipt.recorded', $c->tenant->id, $uuid, ['supplier' => $supplier->public_id, 'total' => $total, 'paid' => $pay['amount'] ?? '0.00', 'purchase_order' => $order?->public_id]);

                return $g;
            }, 3);
        } catch (QueryException $e) {
            $g = $replay();
            if (! $g) {
                throw $e;
            }
        }

        return response()->json($this->document($c, $g), 201);
    }
}
