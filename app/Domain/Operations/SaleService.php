<?php

namespace App\Domain\Operations;

use App\Services\Entitlements;
use App\Services\ReceiptSettings;
use App\Support\Audit;
use App\Support\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class SaleService
{
    public function __construct(private SaleCalculator $calculator, private StockLedger $stock, private CustomerCredit $credit, private SerialNumbers $serials) {}

    public function finalize(TenantContext $c, array $data): array
    {
        ['branch' => $branch, 'warehouse' => $warehouse, 'hash' => $hash, 'credit' => $creditTenders] = $this->prepare($c, $data);

        try {
            return DB::transaction(function () use ($c, $data, $branch, $warehouse, $hash, $creditTenders) {
                // Branch serialization is deliberately conservative for first correctness milestone.
                DB::table('branches')->where('id', $branch->id)->lockForUpdate()->first();
                $old = DB::table('sales')->where('tenant_id', $c->tenant->id)->where('idempotency_key', $data['idempotency_key'])->first();
                if ($old) {
                    abort_unless(hash_equals($old->payload_hash, $hash) && $old->cashier_id === $c->user->id, 409, 'Idempotency key is bound to a different sale.');

                    return $this->document($c, $old->public_id, true);
                }
                // Repair delivery: the ticket is locked after the branch and before the shift/customer.
                $repairs = app(RepairService::class);
                $ticket = empty($data['repair_ticket']) ? null : $repairs->lockForDelivery($c, $data['repair_ticket'], $branch->id);
                $state = $this->begin($c, $data, $branch, $creditTenders);
                $this->commit($c, $data, $branch, $warehouse, $hash, $creditTenders, $state);
                if ($ticket) {
                    $repairs->deliverBySale($c, $ticket, DB::table('sales')->where('tenant_id', $c->tenant->id)->where('public_id', $data['idempotency_key'])->first(['id', 'public_id', 'receipt_number']));
                }

                return $this->document($c, $data['idempotency_key'], true);
            }, 3);
        } catch (QueryException $e) {
            // Different branches may race the same tenant-wide UUID. The failed
            // transaction has rolled back all stock writes before we acknowledge.
            $old = DB::table('sales')->where('tenant_id', $c->tenant->id)->where('idempotency_key', $data['idempotency_key'])->first();
            if ($old) {
                abort_unless(hash_equals($old->payload_hash, $hash) && $old->cashier_id === $c->user->id, 409, 'Idempotency key is bound to a different sale.');

                return $this->document($c, $old->public_id, true);
            }
            // A concurrent sale took this device sequence after our pre-check: same 409 as that check,
            // so sync reports this record for attention instead of failing the whole batch.
            if (isset($data['device_identifier'], $data['local_sequence']) && DB::table('sales')->where('tenant_id', $c->tenant->id)->where('cashier_id', $c->user->id)
                ->where('device_identifier', $data['device_identifier'])->where('local_sequence', $data['local_sequence'])->exists()) {
                abort(409, 'Device sequence already belongs to a different sale.');
            }
            throw $e;
        }
    }

    /**
     * Authorization, entitlements and the payload hash; no transaction or locks yet.
     *
     * @return array{branch: object, warehouse: object, hash: string, credit: array}
     */
    public function prepare(TenantContext $c, array $data): array
    {
        $scope = app(OperationScope::class);
        $branch = $scope->branch($data['branch'], 'sales.create');
        $warehouse = $scope->warehouse($data['warehouse'], $branch->id);
        app(Entitlements::class)->authorize($c->tenant->id, 'pos');
        if (isset($data['cashier'])) {
            abort_unless(hash_equals($c->user->public_id, $data['cashier']), 403, 'Sign in as the original cashier before synchronizing this transaction.');
        }
        $payload = $data;
        unset($payload['idempotency_key']);
        $canonical = function (array $v) use (&$canonical): array {
            if (! array_is_list($v)) {
                ksort($v);
            }foreach ($v as &$item) {
                if (is_array($item)) {
                    $item = $canonical($item);
                }
            }

            return $v;
        };
        $hash = hash('sha256', json_encode($canonical($payload), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        if (! empty($data['repair_ticket'])) {
            // Delivering a repair ticket changes live ticket state; never accepted offline.
            if (($data['channel'] ?? 'online') === 'offline') {
                Decimal::fail('repair_ticket', 'Repair tickets can only be delivered online.');
            }
            app(Entitlements::class)->authorize($c->tenant->id, 'repairs');
            $c->authorize('repairs.manage', $branch->id);
        }
        $creditTenders = array_values(array_filter($data['payments'], fn ($p) => $p['method'] === 'credit'));
        if ($creditTenders) {
            // Credit needs the live, locked customer balance; it can never be taken offline.
            if (($data['channel'] ?? 'online') === 'offline') {
                Decimal::fail('payments', 'Credit sales need a connection.');
            }
            if (count($creditTenders) > 1) {
                Decimal::fail('payments', 'Use a single credit tender per sale.');
            }
            if (empty($data['customer'])) {
                Decimal::fail('payments', 'Choose a customer for a credit sale.');
            }
            app(Entitlements::class)->authorize($c->tenant->id, 'customer_credit');
            $c->authorize('customers.credit_sell', $branch->id);
        }

        return ['branch' => $branch, 'warehouse' => $warehouse, 'hash' => $hash, 'credit' => $creditTenders];
    }

    /**
     * First half of a sale inside the caller's transaction (branch locked, key unused): shift,
     * device, customer and product locks, prices and the authoritative totals. Nothing is written.
     */
    public function begin(TenantContext $c, array $data, object $branch, array $creditTenders): array
    {
        $shift = DB::table('register_shifts')->where('tenant_id', $c->tenant->id)->where('branch_id', $branch->id)->where('public_id', $data['shift'])->lockForUpdate()->first();
        abort_unless($shift, 404, 'Shift not found.');
        abort_if($shift->closed_at, 422, 'This shift is closed.');
        abort_unless($shift->user_id === $c->user->id, 403, 'Sales must use your own assigned shift.');
        if (($data['channel'] ?? 'online') === 'offline') {
            app(Entitlements::class)->authorize($c->tenant->id, 'offline_basic');
        }
        if (! empty($data['device_identifier'])) {
            $device = DB::table('devices')->where('tenant_id', $c->tenant->id)->where('user_id', $c->user->id)->where('device_identifier', $data['device_identifier'] ?? null)->whereNull('revoked_at')->lockForUpdate()->first();
            abort_unless($device, 403, 'Register an active device before synchronizing offline sales.');
            abort_if(DB::table('sales')->where('tenant_id', $c->tenant->id)->where('cashier_id', $c->user->id)->where('device_identifier', $data['device_identifier'])->where('local_sequence', $data['local_sequence'])->exists(), 409, 'Device sequence already belongs to a different sale.');
        }
        $customer = null;
        if (! empty($data['customer'])) {
            $customer = DB::table('customers')->where('tenant_id', $c->tenant->id)->where('public_id', $data['customer'])->whereNull('deleted_at')->first();
            abort_unless($customer, 404, 'Customer not found.');
            if ($creditTenders) {
                // Locked so concurrent credit sales and collections serialize on the balance.
                $customer = $this->credit->lock($c->tenant->id, $customer->id);
            }
        }
        $products = DB::table('products')->where('tenant_id', $c->tenant->id)->whereIn('public_id', array_column($data['lines'], 'product'))->where('active', true)->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->get()->keyBy('public_id');
        $lines = [];
        $serials = [];
        foreach ($data['lines'] as $i => $line) {
            $p = $products->get($line['product']);
            abort_unless($p, 422, 'A product is no longer available.');
            $qty = Decimal::input($line['quantity'], 3);
            if ($p->type === 'standard' && bccomp($qty, bcdiv($qty, '1', 0), 3) !== 0) {
                Decimal::fail('quantity', 'Whole units are required for '.$p->name.'.');
            }
            if (SerialNumbers::serialized($p) && ($data['channel'] ?? 'online') === 'offline') {
                // Which unit was sold must be checked against live stock; never accepted offline.
                abort(422, "Serial-numbered items can't be sold offline.");
            }
            $serials[$i] = SerialNumbers::prepare($p, $line['serials'] ?? [], $qty, "lines.$i.serials");
            $price = bcadd((string) ($customer?->price_tier === 'wholesale' && $p->wholesale_price !== null ? $p->wholesale_price : $p->selling_price), '0', 2);
            if (isset($line['price_override'])) {
                $c->authorize('products.change_price', $branch->id);
                $price = Decimal::input($line['price_override']);
            }
            if (isset($line['expected_unit_price']) && bccomp(Decimal::input($line['expected_unit_price']), $price, 2) !== 0) {
                abort(409, 'A product price changed. Review the sale before retrying.');
            }
            $discount = Decimal::input($line['discount'] ?? '0');
            if (bccomp($discount, '0', 2) > 0) {
                $c->authorize('sales.discount', $branch->id);
            }
            $lines[] = ['product' => $p, 'quantity' => $qty, 'unit_price' => $price, 'discount' => $discount, 'tax_rate' => bcadd((string) $p->tax_rate, '0', 4), 'tax_inclusive' => (bool) $p->tax_inclusive];
        }
        $cart = Decimal::input($data['cart_discount'] ?? '0');
        if (bccomp($cart, '0', 2) > 0) {
            $c->authorize('sales.discount', $branch->id);
        }$calc = $this->calculator->calculate($lines, $cart);
        if (isset($data['expected_total']) && bccomp(Decimal::input($data['expected_total']), $calc['total'], 2) !== 0) {
            abort(409, 'The authoritative total differs from the local sale. Review taxes, prices and discounts.');
        }

        return ['shift' => $shift, 'customer' => $customer, 'serials' => $serials, 'cart' => $cart, 'calc' => $calc];
    }

    /**
     * Second half: validates tenders against the totals from begin() and writes the sale, its
     * lines, stock moves, serials, payments and khata entry. `exchange_credit` tenders are only
     * ever added by an exchange (clients cannot send them).
     */
    public function commit(TenantContext $c, array $data, object $branch, object $warehouse, string $hash, array $creditTenders, array $state): void
    {
        ['shift' => $shift, 'customer' => $customer, 'serials' => $serials, 'cart' => $cart, 'calc' => $calc] = $state;
        $paid = '0.00';
        $cash = '0.00';
        $credit = '0.00';
        foreach ($data['payments'] as $payment) {
            $amount = Decimal::input($payment['amount']);
            $zeroCashSale = bccomp($calc['total'], '0', 2) === 0 && count($data['payments']) === 1 && $payment['method'] === 'cash';
            if (bccomp($amount, '0', 2) <= 0 && ! $zeroCashSale) {
                Decimal::fail('payments', 'Payment amounts must be positive.');
            }$paid = bcadd($paid, $amount, 2);
            if ($payment['method'] === 'cash') {
                $cash = bcadd($cash, $amount, 2);
            } elseif ($payment['method'] === 'credit') {
                $credit = bcadd($credit, $amount, 2);
            } elseif ($payment['method'] !== 'exchange_credit' && empty($payment['reference'])) {
                Decimal::fail('payments', 'External payments need a terminal/bank reference.');
            }
        }
        if (bccomp($paid, $calc['total'], 2) < 0) {
            Decimal::fail('payments', 'Payment is less than the sale total.');
        }$change = bcsub($paid, $calc['total'], 2);
        if (bccomp($change, $cash, 2) > 0) {
            Decimal::fail('payments', 'Change can only be returned from cash tender.');
        }
        if (bccomp($paid, '999999999999.99', 2) > 0) {
            Decimal::fail('payments', 'Tender amount exceeds the supported limit.');
        }
        $override = false;
        if ($creditTenders) {
            // Credit only covers what other tenders leave unpaid, so it never produces change.
            if (bccomp($credit, bcsub($calc['total'], bcsub($paid, $credit, 2), 2), 2) > 0) {
                Decimal::fail('payments', 'Credit cannot exceed the amount left after other tenders, and gives no change.');
            }
            $override = $this->credit->assertChargeable($c, $customer, $branch->id, $credit, $data['credit_override_reason'] ?? null);
        }
        $uuid = $data['idempotency_key'];
        $cost = '0.0000';
        $lineRows = [];
        // Warranty runs from the sale's business date (tenant timezone); an offline sale's
        // date is when it happened on the till.
        $tz = $c->tenant->timezone ?: 'UTC';
        $businessDate = (($data['channel'] ?? 'online') === 'offline' && ! empty($data['client_occurred_at']) ? CarbonImmutable::parse($data['client_occurred_at']) : CarbonImmutable::now())->setTimezone($tz);
        foreach ($calc['lines'] as $i => $line) {
            $p = $line['product'];
            $cogs = $p->track_stock ? bcsub('0', $this->stock->move($c->tenant->id, $branch->id, $warehouse->id, $p, bcsub('0', $line['quantity'], 3), 'sale', 'sale', $uuid, $c->user->id, 'Finalized sale'), 4) : '0.0000';
            $cost = bcadd($cost, $cogs, 4);
            $months = $p->warranty_months === null ? null : (int) $p->warranty_months;
            $lineRows[] = ['tenant_id' => $c->tenant->id, 'product_id' => $p->id, 'position' => $i + 1, 'name' => $p->name, 'sku' => $p->sku, 'unit' => $p->unit, 'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'], 'tax_rate' => $p->tax_rate, 'tax_inclusive' => $p->tax_inclusive, 'stock_tracked' => $p->track_stock, 'subtotal' => $line['subtotal'], 'line_discount' => $line['line_discount'], 'cart_discount' => $line['cart_discount'], 'tax' => $line['tax'], 'total' => $line['total'], 'cost_value' => $cogs,
                'warranty_months' => $months, 'warranty_note' => $p->warranty_note, 'warranty_ends_at' => SerialNumbers::warrantyEnd($months, $businessDate)];
        }
        // UUID-derived receipt is globally unambiguous and needs no unsafe MAX()+1 counter.
        // The date part is informational only and follows the business day (tenant timezone).
        $receipt = 'TP-'.now($c->tenant->timezone ?: 'UTC')->format('ymd').'-'.strtoupper(str_replace('-', '', $uuid));
        if (isset($data['client_occurred_at'])) {
            $data['client_occurred_at'] = Carbon::parse($data['client_occurred_at'])->utc()->toDateTimeString();
        }
        // Reprints show the receipt exactly as issued: snapshot the header at acceptance
        // (offline-synced sales included). Written once in this INSERT, never updated.
        $header = ReceiptSettings::encode(ReceiptSettings::resolve($c->tenant, $branch->id));
        $id = DB::table('sales')->insertGetId(['receipt_header' => $header,'tenant_id' => $c->tenant->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'shift_id' => $shift->id, 'cashier_id' => $c->user->id, 'customer_id' => $customer?->id, 'public_id' => $uuid, 'idempotency_key' => $uuid, 'payload_hash' => $hash, 'receipt_number' => $receipt, 'currency' => $c->tenant->currency, 'channel' => $data['channel'] ?? 'online', 'device_identifier' => $data['device_identifier'] ?? null, 'local_sequence' => $data['local_sequence'] ?? null, 'payload_version' => 1, 'client_occurred_at' => $data['client_occurred_at'] ?? null, 'finalized_at' => now(), 'subtotal' => $calc['subtotal'], 'line_discount' => $calc['line_discount'], 'cart_discount' => $cart, 'tax_total' => $calc['tax_total'], 'total' => $calc['total'], 'amount_tendered' => $paid, 'change_due' => $change, 'cost_total' => $cost, 'note' => $data['note'] ?? null]);
        $saleRef = (object) ['id' => $id, 'public_id' => $uuid, 'warehouse_id' => $warehouse->id, 'customer_id' => $customer?->id];
        foreach ($lineRows as $i => $row) {
            $lineId = DB::table('sale_lines')->insertGetId($row + ['sale_id' => $id]);
            if ($serials[$i] ?? []) {
                // After the stock balances (locked by the moves above): branch -> products -> balances -> serials.
                $this->serials->sell($c->tenant->id, $saleRef, $lineId, $calc['lines'][$i]['product'], $serials[$i], $row['warranty_ends_at'], $c->user->id, "lines.$i.serials");
            }
        }
        foreach ($data['payments'] as $p) {
            DB::table('sale_payments')->insert(['tenant_id' => $c->tenant->id, 'sale_id' => $id, 'method' => $p['method'], 'amount' => Decimal::input($p['amount']), 'reference' => $p['reference'] ?? null, 'verification' => match ($p['method']) {
                'cash' => 'cash_received', 'credit' => 'customer_credit', 'exchange_credit' => 'exchange_credit', default => 'externally_recorded'
            }, 'created_at' => now()]);
        }
        if ($creditTenders) {
            $reason = $override ? trim($data['credit_override_reason']) : null;
            $entry = $this->credit->append($c, $customer, 'credit_sale', $credit, $uuid, $hash, ['branch_id' => $branch->id, 'shift_id' => $shift->id, 'sale_id' => $id, 'override_reason' => $reason]);
            if ($override) {
                Audit::record('customer.credit_override', $c->tenant->id, $customer->public_id, ['sale' => $uuid, 'amount' => $credit, 'balance_after' => CustomerCredit::money($entry->balance_after), 'credit_limit' => CustomerCredit::money($customer->credit_limit), 'reason' => $reason]);
            }
        }
        Audit::record('sale.finalized', $c->tenant->id, $uuid, ['total' => $calc['total'], 'branch' => $branch->public_id]);
    }

    public function document(TenantContext $c, string $uuid, bool $ownWrite = false): array
    {
        $sale = DB::table('sales')->where('tenant_id', $c->tenant->id)->where('public_id', $uuid)->first();
        abort_unless($sale, 404);
        if (! $ownWrite) {
            $c->authorize('sales.view', $sale->branch_id);
            $history = app(Entitlements::class)->plan($c->tenant->id)->limits['history_days'] ?? 30;
            abort_if(Carbon::parse($sale->finalized_at, 'UTC')->lt(now($c->tenant->timezone)->startOfDay()->subDays(max(0, $history - 1))->utc()), 403, 'This sale is outside your plan history access. Data is preserved.');
        }
        $canCost = $c->allows('products.view_cost', $sale->branch_id);
        $data = (array) $sale;
        unset($data['payload_hash']);
        if (! $canCost) {
            unset($data['cost_total']);
        }
        foreach (['subtotal', 'line_discount', 'cart_discount', 'tax_total', 'total', 'amount_tendered', 'change_due'] as $field) {
            $data[$field] = bcadd((string) $data[$field], '0', 2);
        }if ($canCost) {
            $data['cost_total'] = bcadd((string) $data['cost_total'], '0', 4);
        }
        $returned = DB::table('sale_return_lines')->where('tenant_id', $c->tenant->id)->whereIn('sale_line_id', DB::table('sale_lines')->where('sale_id', $sale->id)->select('id'))->get()->groupBy('sale_line_id');
        // Serial numbers sold on this sale (from the append-only history, so reprints stay stable
        // after a return) and those already brought back by its returns.
        $sold = $this->serials->forSource($c->tenant->id, 'sale', $sale->public_id, 'sold');
        $back = [];
        if ($sold) {
            foreach (DB::table('sale_returns')->where('tenant_id', $c->tenant->id)->where('sale_id', $sale->id)->orderBy('id')->pluck('public_id') as $returnUuid) {
                foreach ($this->serials->forSource($c->tenant->id, 'sale_return', $returnUuid, 'returned') as $productId => $list) {
                    $back[$productId] = array_merge($back[$productId] ?? [], $list);
                }
            }
        }
        $data['lines'] = DB::table('sale_lines as l')->join('products as p', 'p.id', '=', 'l.product_id')->where('l.tenant_id', $c->tenant->id)->where('l.sale_id', $sale->id)->select('l.*', 'p.public_id as product')->orderBy('position')->get()->map(function ($l) use ($canCost, $returned, $sold, $back) {
            $line = (array) $l;
            $line['warranty_months'] = $l->warranty_months === null ? null : (int) $l->warranty_months;
            $line['warranty_ends_at'] = $l->warranty_ends_at === null ? null : substr((string) $l->warranty_ends_at, 0, 10);
            $line['serials'] = $sold[$l->product_id] ?? [];
            $line['returned_serials'] = $back[$l->product_id] ?? [];
            foreach (['subtotal', 'line_discount', 'cart_discount', 'tax', 'total', 'unit_price'] as $f) {
                $line[$f] = bcadd((string) $line[$f], '0', 2);
            }$line['quantity'] = bcadd((string) $line['quantity'], '0', 3);
            $line['returned_quantity'] = Decimal::sum(($returned->get($l->id) ?? collect())->pluck('quantity'), 3);
            $line['tax_rate'] = bcadd((string) $line['tax_rate'], '0', 4);
            if (! $canCost) {
                unset($line['cost_value']);
            } else {
                $line['cost_value'] = bcadd((string) $line['cost_value'], '0', 4);
            }

            return $line;
        });
        $data['payments'] = DB::table('sale_payments')->where('tenant_id', $c->tenant->id)->where('sale_id', $sale->id)->get()->map(function ($p) {
            $p->amount = bcadd((string) $p->amount, '0', 2);

            return $p;
        });
        $data['business_name'] = $c->tenant->name;
        $data['branch_name'] = DB::table('branches')->where('id', $sale->branch_id)->value('name');
        // Sales finalized before receipt snapshots existed print with the current settings.
        $data['receipt_header'] = ReceiptSettings::snapshot($sale->receipt_header ?? null) ?? ReceiptSettings::resolve($c->tenant, $sale->branch_id);
        $data['cashier_name'] = DB::table('users')->where('id', $sale->cashier_id)->value('name');
        // Receipt-facing customer; historical sales still show it if the customer was archived later.
        $customer = $sale->customer_id ? DB::table('customers')->where('tenant_id', $c->tenant->id)->where('id', $sale->customer_id)->first(['public_id', 'name', 'phone']) : null;
        $data['customer'] = $customer ? ['public_id' => $customer->public_id, 'name' => $customer->name, 'phone' => $customer->phone, 'balance_before' => null, 'balance_after' => null] : null;
        if ($customer) {
            // Khata balance around this sale's credit tender (immutable ledger row, so stable on reprint).
            $entry = DB::table('customer_ledger')->where('tenant_id', $c->tenant->id)->where('sale_id', $sale->id)->where('type', 'credit_sale')->first(['amount', 'balance_after']);
            if ($entry) {
                $data['customer']['balance_after'] = CustomerCredit::money($entry->balance_after);
                $data['customer']['balance_before'] = bcsub(CustomerCredit::money($entry->balance_after), CustomerCredit::money($entry->amount), 2);
            }
        }
        // Repair ticket this sale delivered (charges collected at the counter).
        $ticket = DB::table('repair_tickets')->where('tenant_id', $c->tenant->id)->where('sale_id', $sale->id)->first(['public_id', 'number']);
        $data['repair_ticket'] = $ticket ? ['public_id' => $ticket->public_id, 'number' => RepairService::number((int) $ticket->number)] : null;
        // Returns made against this sale and how each was refunded.
        $returnService = app(ReturnService::class);
        $returns = DB::table('sale_returns')->where('tenant_id', $c->tenant->id)->where('sale_id', $sale->id)->orderBy('id')->get(['id', 'public_id', 'receipt_number', 'total', 'credit_amount', 'created_at']);
        $refundRows = $returnService->refundRows($c->tenant->id, $returns->pluck('id'));
        $links = $returns->isEmpty() ? collect() : DB::table('exchanges')->where('tenant_id', $c->tenant->id)->whereIn('return_id', $returns->pluck('id'))->pluck('public_id', 'return_id');
        $data['returns'] = $returns->map(fn ($r) => ['public_id' => $r->public_id, 'receipt_number' => $r->receipt_number, 'total' => CustomerCredit::money($r->total), 'created_at' => $r->created_at, 'refunds' => $returnService->refundsOf($r, $refundRows), 'exchange' => $links[$r->id] ?? null])->values()->all();
        // This sale is the new side of an exchange: the returned block it was settled against.
        $exchange = DB::table('exchanges')->where('tenant_id', $c->tenant->id)->where('sale_id', $sale->id)->first();
        $data['exchange'] = null;
        if ($exchange) {
            $r = DB::table('sale_returns')->where('id', $exchange->return_id)->first();
            $source = DB::table('sales')->where('id', $r->sale_id)->first(['public_id', 'receipt_number']);
            $data['exchange'] = ExchangeService::summary($exchange) + ['return' => [
                'public_id' => $r->public_id, 'receipt_number' => $r->receipt_number, 'total' => CustomerCredit::money($r->total), 'tax_total' => CustomerCredit::money($r->tax_total),
                'sale' => ['public_id' => $source->public_id, 'receipt_number' => $source->receipt_number],
                'refunds' => $returnService->refundsOf($r, $returnService->refundRows($c->tenant->id, [$r->id])),
                'lines' => $returnService->lines($c->tenant->id, $r)->map(function ($line) {
                    unset($line->cost_reversed);

                    return $line;
                })->values()->all(),
            ]];
        }

        return $data;
    }
}
