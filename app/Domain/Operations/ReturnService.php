<?php

namespace App\Domain\Operations;

use App\Services\Entitlements;
use App\Services\ReceiptSettings;
use App\Support\Audit;
use App\Support\TenantContext;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ReturnService
{
    /** Refund methods a client may choose. `exchange` is internal: value applied to an exchange's new sale. */
    public const REFUND_METHODS = ['cash', 'card', 'bank_transfer', 'wallet', 'credit'];

    /** Methods that pay money back outside the drawer and so need a card/bank/wallet reference. */
    private const REFERENCED = ['card', 'bank_transfer', 'wallet'];

    /** Original sale tender -> the refund method that pays it back. */
    private const TENDER_REFUND = ['cash' => 'cash', 'external_card' => 'card', 'bank_transfer' => 'bank_transfer', 'wallet' => 'wallet', 'exchange_credit' => 'cash'];

    /** Order of the money-back methods in the default mix (rounding cents go to the first with room). */
    private const MIX_ORDER = ['cash', 'card', 'bank_transfer', 'wallet'];

    public function finalize(TenantContext $c, string $saleUuid, array $data): array
    {
        $sale = DB::table('sales')->where('tenant_id', $c->tenant->id)->where('public_id', $saleUuid)->first();
        abort_unless($sale, 404);
        $c->authorize('sales.refund', $sale->branch_id);
        app(Entitlements::class)->authorize($c->tenant->id, 'returns');
        $hash = hash('sha256', json_encode([$saleUuid, $data], JSON_UNESCAPED_UNICODE));

        return DB::transaction(function () use ($c, $sale, $data, $hash) {
            DB::table('branches')->where('id', $sale->branch_id)->lockForUpdate()->first();
            $old = DB::table('sale_returns')->where('public_id', $data['idempotency_key'])->first();
            if ($old) {
                abort_unless($old->tenant_id === $c->tenant->id && $old->user_id === $c->user->id && hash_equals($old->payload_hash, $hash), 409, 'Return key is bound to different details.');

                return $this->document($c, $old->public_id);
            }
            $this->write($c, $sale, $data, $hash);

            return $this->document($c, $data['idempotency_key']);
        }, 3);
    }

    /**
     * Writes one return inside the caller's transaction (the sale's branch is already locked).
     * Lock order: sale -> shift -> customer -> products -> stock balances -> serials, the same
     * order sales use. `$exchange` (exchanges only) receives the return value and answers the part
     * applied to the new sale; the rest is refunded by `refunds` or the default mix.
     *
     * @return array{id:int, total:string}
     */
    public function write(TenantContext $c, object $sale, array $data, string $hash, ?Closure $exchange = null): array
    {
        DB::table('sales')->where('id', $sale->id)->lockForUpdate()->first();
        $shift = DB::table('register_shifts')->where('tenant_id', $c->tenant->id)->where('branch_id', $sale->branch_id)->where('public_id', $data['shift'])->lockForUpdate()->first();
        abort_unless($shift, 404, 'Shift not found.');
        abort_if($shift->closed_at, 422, 'Open a shift before refunding cash.');
        abort_unless($shift->user_id === $c->user->id, 403, 'Refunds must use your own assigned shift.');
        // Khata still owed on this sale. The customer is locked before products, the same
        // order sales use, so returns and credit sales cannot deadlock on each other.
        $ledger = app(CustomerCredit::class);
        [$charged, $reversed] = $ledger->saleCredit($c->tenant->id, $sale->id);
        $open = bcsub($charged, $reversed, 2);
        $explicit = $data['refunds'] ?? null;
        $customer = null;
        if ($explicit !== null && collect($explicit)->contains(fn ($r) => $r['method'] === 'credit')) {
            // Khata / store credit refund: the sale's customer, or one chosen for a walk-in sale.
            $customerId = $sale->customer_id;
            if (! empty($data['customer'])) {
                $chosen = DB::table('customers')->where('tenant_id', $c->tenant->id)->where('public_id', $data['customer'])->whereNull('deleted_at')->first();
                abort_unless($chosen, 404, 'Customer not found.');
                if ($customerId && (int) $customerId !== (int) $chosen->id) {
                    Decimal::fail('customer', "Khata refunds go to the sale's own customer.");
                }
                $customerId = $chosen->id;
            }
            if (! $customerId) {
                Decimal::fail('refunds', 'Choose a customer to refund to khata / store credit.');
            }
            app(Entitlements::class)->authorize($c->tenant->id, 'customer_credit');
            $customer = $ledger->lock($c->tenant->id, (int) $customerId);
        } elseif ($explicit === null && $sale->customer_id && bccomp($open, '0', 2) > 0) {
            $customer = $ledger->lock($c->tenant->id, $sale->customer_id);
        }
        $quote = $this->quote($c->tenant->id, $sale, $data['lines']);
        $products = DB::table('products')->where('tenant_id', $c->tenant->id)->whereIn('public_id', array_column($data['lines'], 'product'))->orderBy('id')->lockForUpdate()->get()->keyBy('public_id');
        $rows = [];
        $cost = '0.0000';
        // Serials sold on this sale, per product: a line that sold serials must name the ones coming back.
        $serialNumbers = app(SerialNumbers::class);
        $sold = $serialNumbers->forSource($c->tenant->id, 'sale', $sale->public_id, 'sold');
        foreach ($data['lines'] as $i => $line) {
            ['original' => $original, 'quantity' => $qty, 'total' => $amount, 'tax' => $lineTax, 'cost' => $lineCost] = $quote['lines'][$i];
            $product = $products->get($line['product']);
            abort_unless($product, 422, 'Product record is unavailable.');
            if ($product->type === 'standard' && bccomp($qty, bcdiv($qty, '1', 0), 3) !== 0) {
                Decimal::fail('quantity', 'Whole units are required.');
            }
            $restock = (bool) ($line['restock'] ?? true);
            $returnedSerials = [];
            if (isset($sold[$original->product_id])) {
                // Matched against the serials sold on this line, so only normalized, not format-checked.
                $mode = SerialNumbers::serialized($product) ? $product->serial_tracking : 'serial';
                $returnedSerials = SerialNumbers::prepare((object) ['name' => $original->name, 'serial_tracking' => $mode], $line['serials'] ?? [], $qty, "lines.$i.serials", false);
            } else {
                if (! empty($line['serials'])) {
                    Decimal::fail("lines.$i.serials", 'No serial numbers were sold on this line.');
                }
                if ($restock && (bool) $original->stock_tracked && SerialNumbers::serialized($product)) {
                    // Restocking units without serials would break the serial count of the stock.
                    Decimal::fail("lines.$i.restock", $original->name.' now tracks serial numbers. Return it without restocking, then add the units to stock with their serial numbers.');
                }
            }
            $allocatedCost = $lineCost;
            $restocked = $restock && (bool) $original->stock_tracked;
            if ($restocked) {
                app(StockLedger::class)->move($c->tenant->id, $sale->branch_id, $sale->warehouse_id, $product, $qty, 'return', 'sale_return', $data['idempotency_key'], $c->user->id, $data['reason'], null, $lineCost);
                $cost = bcadd($cost, $lineCost, 4);
            } else {
                $lineCost = '0.0000';
            }
            if ($returnedSerials) {
                // After the stock balance (locked by the move above): balances -> serials.
                $serialNumbers->returned($c->tenant->id, $sale, $original, $product, $returnedSerials, $restocked, $data['idempotency_key'], $c->user->id, $data['reason'], "lines.$i.serials");
            }
            $rows[] = ['tenant_id' => $c->tenant->id, 'sale_line_id' => $original->id, 'quantity' => $qty, 'total' => $amount, 'tax' => $lineTax, 'cost_allocated' => $allocatedCost, 'cost_reversed' => $lineCost, 'restocked' => $restocked];
        }
        $total = $quote['total'];
        // Exchange: the part of the return value that pays for the new sale.
        $applied = $exchange ? $exchange($total) : '0.00';
        $remainder = bcsub($total, $applied, 2);
        $refunds = $explicit !== null
            ? $this->checkRefunds($explicit, $remainder)
            : $this->defaultMix($c->tenant->id, $sale, $remainder, $customer, $open);
        if (bccomp($applied, '0', 2) > 0) {
            array_unshift($refunds, ['method' => 'exchange', 'amount' => $applied, 'reference' => null]);
        }
        $creditPart = Decimal::sum(array_column(array_filter($refunds, fn ($r) => $r['method'] === 'credit'), 'amount'));
        // Never alter the source sale/tenders/COGS. Only the cash refunds reduce this shift's expected cash.
        $id = DB::table('sale_returns')->insertGetId(['public_id' => $data['idempotency_key'], 'tenant_id' => $c->tenant->id, 'branch_id' => $sale->branch_id, 'sale_id' => $sale->id, 'warehouse_id' => $sale->warehouse_id, 'shift_id' => $shift->id, 'user_id' => $c->user->id, 'payload_hash' => $hash, 'receipt_number' => 'CR-'.strtoupper(str_replace('-', '', $data['idempotency_key'])), 'total' => $total, 'tax_total' => $quote['tax'], 'cost_reversed' => $cost, 'credit_amount' => $creditPart, 'reason' => $data['reason'], 'created_at' => now()]);
        foreach ($rows as $row) {
            DB::table('sale_return_lines')->insert($row + ['return_id' => $id]);
        }
        foreach ($refunds as $refund) {
            DB::table('sale_return_refunds')->insert(['tenant_id' => $c->tenant->id, 'return_id' => $id, 'method' => $refund['method'], 'amount' => $refund['amount'], 'reference' => $refund['reference'], 'created_at' => now()]);
        }
        if ($customer && bccomp($creditPart, '0', 2) > 0) {
            // An explicit khata refund may take the balance below zero (store credit); the default
            // credit-first share never does (it is capped at the current balance).
            $ledger->append($c, $customer, 'credit_return', bcsub('0', $creditPart, 2), $data['idempotency_key'], $hash, ['branch_id' => $sale->branch_id, 'shift_id' => $shift->id, 'sale_id' => $sale->id, 'return_id' => $id, 'note' => $data['reason']], $explicit !== null);
        }
        Audit::record('sale.returned', $c->tenant->id, $data['idempotency_key'], ['sale' => $sale->public_id, 'total' => $total, 'credit_amount' => $creditPart, 'refunds' => array_map(fn ($r) => $r['method'].':'.$r['amount'], $refunds)]);

        return ['id' => $id, 'total' => $total];
    }

    /**
     * Amounts for the requested return lines, without writing anything. Each line must be part
     * of the sale and within its unreturned quantity; amounts are the cumulative share of the
     * original line so repeated partial returns never drift by a cent.
     *
     * @return array{lines: array<int, array{original: object, quantity: string, total: string, tax: string, cost: string}>, total: string, tax: string}
     */
    private function quote(int $tenant, object $sale, array $lines): array
    {
        $source = DB::table('sale_lines as l')->join('products as p', 'p.id', '=', 'l.product_id')->where('l.tenant_id', $tenant)->where('l.sale_id', $sale->id)->select('l.*', 'p.public_id as product')->get()->keyBy('product');
        $out = [];
        $total = '0.00';
        $tax = '0.00';
        foreach ($lines as $i => $line) {
            $original = $source->get($line['product']);
            abort_unless($original, 422, 'An item is not part of the original sale.');
            $qty = Decimal::input($line['quantity'], 3);
            if (bccomp($qty, '0', 3) <= 0) {
                Decimal::fail('quantity', 'Return quantity must be positive.');
            }
            $previous = DB::table('sale_return_lines')->where('tenant_id', $tenant)->where('sale_line_id', $original->id)->get();
            $used = Decimal::sum($previous->pluck('quantity'), 3);
            $remaining = bcsub($original->quantity, $used, 3);
            if (bccomp($qty, $remaining, 3) > 0) {
                Decimal::fail('quantity', 'Return exceeds the unreturned quantity for '.$original->name.'.');
            }
            $allocation = function (string $field, int $precision) use ($qty, $remaining, $previous, $original, $used): string {
                $allocated = Decimal::sum($previous->pluck($field), $precision);
                $sourceField = $field === 'cost_allocated' ? 'cost_value' : $field;
                $cumulative = bccomp($qty, $remaining, 3) === 0 ? $original->$sourceField : Decimal::round(bcdiv(bcmul($original->$sourceField, bcadd($used, $qty, 3), 12), $original->quantity, 12), $precision);

                return bcsub($cumulative, $allocated, $precision);
            };
            $out[$i] = ['original' => $original, 'quantity' => $qty, 'total' => $allocation('total', 2), 'tax' => $allocation('tax', 2), 'cost' => $allocation('cost_allocated', 4)];
            $total = bcadd($total, $out[$i]['total'], 2);
            $tax = bcadd($tax, $out[$i]['tax'], 2);
        }

        return ['lines' => $out, 'total' => $total, 'tax' => $tax];
    }

    /** Validates client-chosen refund rows; they must add up to exactly `$expected`. */
    private function checkRefunds(array $refunds, string $expected): array
    {
        $out = [];
        $sum = '0.00';
        $credit = 0;
        foreach ($refunds as $i => $r) {
            $amount = Decimal::input((string) $r['amount']);
            if (bccomp($amount, '0', 2) <= 0) {
                Decimal::fail("refunds.$i.amount", 'Refund amounts must be positive.');
            }
            $reference = isset($r['reference']) ? trim((string) $r['reference']) : '';
            if (in_array($r['method'], self::REFERENCED, true) && mb_strlen($reference) < 3) {
                Decimal::fail("refunds.$i.reference", 'Card, bank and wallet refunds need a reference (at least 3 characters, e.g. the card\'s last 4 digits or the transaction ID).');
            }
            if ($r['method'] === 'credit' && ++$credit > 1) {
                Decimal::fail('refunds', 'Use a single khata refund row.');
            }
            $sum = bcadd($sum, $amount, 2);
            $out[] = ['method' => $r['method'], 'amount' => $amount, 'reference' => $reference === '' ? null : $reference];
        }
        if (bccomp($sum, $expected, 2) !== 0) {
            Decimal::fail('refunds', "Refunds must add up to $expected.");
        }

        return $out;
    }

    /**
     * The default refund for `$amount`: the khata this sale still owes first (capped at the
     * customer's current balance, as before), then the sale's own tenders in proportion to what
     * each originally received, each capped at what it received net of earlier refunds. Anything
     * left (e.g. a khata that was already paid back) is refunded in cash.
     */
    public function defaultMix(int $tenant, object $sale, string $amount, ?object $customer, string $open): array
    {
        $credit = '0.00';
        if ($customer && $sale->customer_id && (int) $customer->id === (int) $sale->customer_id && bccomp($open, '0', 2) > 0) {
            $credit = Decimal::min(Decimal::min($amount, $open), CustomerCredit::money($customer->balance));
            if (bccomp($credit, '0', 2) < 0) {
                $credit = '0.00';
            }
        }
        $rest = bcsub($amount, $credit, 2);
        [$weights, $caps, $references] = $this->tenderCapacity($tenant, $sale);
        $alloc = array_fill_keys(self::MIX_ORDER, '0.00');
        $weight = Decimal::sum($weights);
        if (bccomp($weight, '0', 2) > 0) {
            foreach ($weights as $method => $w) {
                $share = bcdiv(bcmul($rest, $w, 12), $weight, 2);
                $alloc[$method] = Decimal::min($share, $caps[$method]);
            }
        }
        $left = bcsub($rest, Decimal::sum($alloc), 2);
        foreach (self::MIX_ORDER as $method) {
            if (bccomp($left, '0', 2) <= 0) {
                break;
            }
            $room = bcsub($caps[$method] ?? '0.00', $alloc[$method], 2);
            if (bccomp($room, '0', 2) > 0) {
                $take = Decimal::min($room, $left);
                $alloc[$method] = bcadd($alloc[$method], $take, 2);
                $left = bcsub($left, $take, 2);
            }
        }
        if (bccomp($left, '0', 2) > 0) {
            $alloc['cash'] = bcadd($alloc['cash'], $left, 2);
        }
        $rows = bccomp($credit, '0', 2) > 0 ? [['method' => 'credit', 'amount' => $credit, 'reference' => null]] : [];
        foreach ($alloc as $method => $value) {
            if (bccomp($value, '0', 2) > 0) {
                $rows[] = ['method' => $method, 'amount' => $value, 'reference' => $method === 'cash' ? null : ($references[$method] ?? null)];
            }
        }

        return $rows;
    }

    /**
     * Per refund method: what the sale's tenders originally received (cash net of change), what is
     * still refundable after earlier returns, and the original tender reference.
     *
     * @return array{0: array<string,string>, 1: array<string,string>, 2: array<string,string>}
     */
    private function tenderCapacity(int $tenant, object $sale): array
    {
        $weights = [];
        $references = [];
        foreach (DB::table('sale_payments')->where('tenant_id', $tenant)->where('sale_id', $sale->id)->orderBy('id')->get(['method', 'amount', 'reference']) as $p) {
            $method = self::TENDER_REFUND[$p->method] ?? null;
            if ($method === null) {
                continue;
            }
            $weights[$method] = bcadd($weights[$method] ?? '0.00', CustomerCredit::money($p->amount), 2);
            if ($p->reference !== null && ! isset($references[$method])) {
                $references[$method] = $p->reference;
            }
        }
        if (isset($weights['cash'])) {
            $weights['cash'] = bcsub($weights['cash'], CustomerCredit::money($sale->change_due), 2);
        }
        $weights = array_filter($weights, fn ($w) => bccomp($w, '0', 2) > 0);
        $caps = $weights;
        $returns = DB::table('sale_returns')->where('tenant_id', $tenant)->where('sale_id', $sale->id)->get(['id', 'total', 'credit_amount']);
        $rows = $this->refundRows($tenant, $returns->pluck('id'));
        foreach ($returns as $r) {
            foreach ($this->refundsOf($r, $rows) as $refund) {
                if (isset($caps[$refund['method']])) {
                    $caps[$refund['method']] = bcsub($caps[$refund['method']], $refund['amount'], 2);
                }
            }
        }
        foreach ($caps as $method => $cap) {
            $caps[$method] = bccomp($cap, '0', 2) > 0 ? $cap : '0.00';
        }

        return [$weights, $caps, $references];
    }

    /** Refund rows of the given returns, grouped by return id. */
    public function refundRows(int $tenant, $returnIds): Collection
    {
        $ids = collect($returnIds)->all();
        if (! $ids) {
            return collect();
        }

        return DB::table('sale_return_refunds')->where('tenant_id', $tenant)->whereIn('return_id', $ids)->orderBy('id')->get(['return_id', 'method', 'amount', 'reference'])->groupBy('return_id');
    }

    /**
     * How one return was refunded. Returns made before refund methods existed have no rows: their
     * khata part is `credit_amount` and the rest was cash.
     *
     * @return array<int, array{method: string, amount: string, reference: ?string}>
     */
    public function refundsOf(object $return, Collection $rows): array
    {
        $list = $rows->get($return->id);
        if ($list && $list->isNotEmpty()) {
            return $list->map(fn ($r) => ['method' => $r->method, 'amount' => CustomerCredit::money($r->amount), 'reference' => $r->reference])->values()->all();
        }
        $credit = CustomerCredit::money($return->credit_amount);
        $cash = bcsub(CustomerCredit::money($return->total), $credit, 2);
        $out = [];
        if (bccomp($credit, '0', 2) > 0) {
            $out[] = ['method' => 'credit', 'amount' => $credit, 'reference' => null];
        }
        if (bccomp($cash, '0', 2) > 0) {
            $out[] = ['method' => 'cash', 'amount' => $cash, 'reference' => null];
        }

        return $out;
    }

    /** What a return would refund (amounts and the default mix), without writing anything. */
    public function preview(TenantContext $c, string $saleUuid, array $data): array
    {
        $sale = DB::table('sales')->where('tenant_id', $c->tenant->id)->where('public_id', $saleUuid)->first();
        abort_unless($sale, 404);
        $c->authorize('sales.refund', $sale->branch_id);
        app(Entitlements::class)->authorize($c->tenant->id, 'returns');
        $quote = $this->quote($c->tenant->id, $sale, $data['lines']);
        $ledger = app(CustomerCredit::class);
        [$charged, $reversed] = $ledger->saleCredit($c->tenant->id, $sale->id);
        $open = bcsub($charged, $reversed, 2);
        $customer = $sale->customer_id ? DB::table('customers')->where('tenant_id', $c->tenant->id)->where('id', $sale->customer_id)->first() : null;
        [, $caps] = $this->tenderCapacity($c->tenant->id, $sale);

        return [
            'total' => $quote['total'], 'tax_total' => $quote['tax'],
            'refunds' => $this->defaultMix($c->tenant->id, $sale, $quote['total'], $customer, $open),
            'refundable' => (object) $caps,
            'customer' => $customer ? ['public_id' => $customer->public_id, 'name' => $customer->name, 'balance' => CustomerCredit::money($customer->balance), 'open_credit' => bccomp($open, '0', 2) > 0 ? $open : '0.00'] : null,
            'lines' => array_map(fn ($l) => ['product' => $l['original']->product, 'name' => $l['original']->name, 'quantity' => $l['quantity'], 'total' => $l['total'], 'tax' => $l['tax']], array_values($quote['lines'])),
        ];
    }

    public function document(TenantContext $c, string $uuid): array
    {
        $r = DB::table('sale_returns')->where('tenant_id', $c->tenant->id)->where('public_id', $uuid)->first();
        abort_unless($r, 404);
        $c->authorize('sales.refund', $r->branch_id);
        $data = (array) $r;
        unset($data['payload_hash']);
        foreach (['total', 'tax_total', 'credit_amount'] as $f) {
            $data[$f] = bcadd((string) $data[$f], '0', 2);
        }
        $data['refunds'] = $this->refundsOf($r, $this->refundRows($c->tenant->id, [$r->id]));
        // Cash that left the drawer (old returns: everything that was not khata).
        $data['cash_amount'] = Decimal::sum(array_column(array_filter($data['refunds'], fn ($f) => $f['method'] === 'cash'), 'amount'));
        $data['cost_reversed'] = bcadd((string) $data['cost_reversed'], '0', 4);
        $sale = DB::table('sales')->where('id', $r->sale_id)->first(['public_id', 'receipt_number']);
        $data['sale'] = ['public_id' => $sale->public_id, 'receipt_number' => $sale->receipt_number];
        $exchange = DB::table('exchanges')->where('tenant_id', $c->tenant->id)->where('return_id', $r->id)->first();
        $data['exchange'] = $exchange ? ExchangeService::summary($exchange) + ['sale' => DB::table('sales')->where('id', $exchange->sale_id)->first(['public_id', 'receipt_number'])] : null;
        // Printed when the return is made; current settings for the return's branch (no snapshot).
        $data['receipt_header'] = ReceiptSettings::resolve($c->tenant, $r->branch_id);
        $data['lines'] = $this->lines($c->tenant->id, $r);
        if (! $c->allows('products.view_cost', $r->branch_id)) {
            unset($data['cost_reversed']);
            foreach ($data['lines'] as $line) {
                unset($line->cost_reversed);
            }
        }

        return $data;
    }

    /** Return lines with the serial numbers that came back (cost included; callers redact). */
    public function lines(int $tenant, object $r): Collection
    {
        $serials = app(SerialNumbers::class)->forSource($tenant, 'sale_return', $r->public_id, 'returned');

        return DB::table('sale_return_lines as r')->join('sale_lines as l', 'l.id', '=', 'r.sale_line_id')->where('r.return_id', $r->id)->select('l.name', 'r.quantity', 'r.total', 'r.tax', 'r.cost_reversed', 'r.restocked', 'l.product_id')->get()
            ->each(function ($line) use ($serials) {
                // Same decimal strings on every driver (MySQL already returns them this way).
                $line->quantity = bcadd((string) $line->quantity, '0', 3);
                $line->total = bcadd((string) $line->total, '0', 2);
                $line->tax = bcadd((string) $line->tax, '0', 2);
                $line->cost_reversed = bcadd((string) $line->cost_reversed, '0', 4);
                $line->serials = $serials[$line->product_id] ?? [];
                unset($line->product_id);
            });
    }
}
