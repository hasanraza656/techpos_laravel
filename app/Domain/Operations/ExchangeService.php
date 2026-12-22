<?php

namespace App\Domain\Operations;

use App\Services\Entitlements;
use App\Support\Audit;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Exchange: items of an earlier sale come back and new items go out in one atomic call. The
 * return's value pays for the new sale (refund method `exchange` on the return, tender
 * `exchange_credit` on the new sale); the difference is paid by normal tenders or refunded by the
 * normal refund methods. Both documents stay ordinary sales/returns, linked by an `exchanges` row.
 */
final class ExchangeService
{
    public function __construct(private SaleService $sales, private ReturnService $returns) {}

    public function create(TenantContext $c, array $data): array
    {
        $original = DB::table('sales')->where('tenant_id', $c->tenant->id)->where('public_id', $data['sale'])->first();
        abort_unless($original, 404, 'Sale not found.');
        $c->authorize('sales.refund', $original->branch_id);
        app(Entitlements::class)->authorize($c->tenant->id, 'returns');
        $payload = $data;
        unset($payload['idempotency_key']);
        $hash = CustomerCredit::hash(['kind' => 'exchange', 'payload' => $payload]);
        $settlement = $data['settlement'] ?? [];
        $newSale = $data['new_sale'];
        if (! array_key_exists('customer', $newSale) && $original->customer_id) {
            // The customer stays the same unless the cashier chose another one (or explicitly none).
            $newSale['customer'] = DB::table('customers')->where('tenant_id', $c->tenant->id)->where('id', $original->customer_id)->whereNull('deleted_at')->value('public_id');
        }
        $saleData = array_merge($newSale, ['branch' => $data['branch'], 'shift' => $data['shift'], 'idempotency_key' => (string) Str::uuid(), 'channel' => 'online', 'payments' => $settlement['payments'] ?? []]);
        ['branch' => $branch, 'warehouse' => $warehouse, 'hash' => $saleHash, 'credit' => $creditTenders] = $this->sales->prepare($c, $saleData);
        if ((int) $original->branch_id !== (int) $branch->id) {
            Decimal::fail('sale', 'Exchange the sale in the branch where it was sold.');
        }

        try {
            return DB::transaction(function () use ($c, $data, $original, $branch, $warehouse, $hash, $saleHash, $saleData, $creditTenders, $settlement) {
                DB::table('branches')->where('id', $branch->id)->lockForUpdate()->first();
                $old = DB::table('exchanges')->where('public_id', $data['idempotency_key'])->first();
                if ($old) {
                    return $this->replay($c, $old, $hash);
                }
                // Lock order shared with sales and returns: sale -> shift -> customers -> products
                // (all of both sides, id order) -> stock balances -> serials.
                DB::table('sales')->where('id', $original->id)->lockForUpdate()->first();
                DB::table('register_shifts')->where('tenant_id', $c->tenant->id)->where('branch_id', $branch->id)->where('public_id', $data['shift'])->lockForUpdate()->first();
                $customerIds = array_filter([$original->customer_id, empty($saleData['customer']) ? null : DB::table('customers')->where('tenant_id', $c->tenant->id)->where('public_id', $saleData['customer'])->value('id')]);
                foreach (collect($customerIds)->map(fn ($id) => (int) $id)->unique()->sort()->values() as $customerId) {
                    DB::table('customers')->where('tenant_id', $c->tenant->id)->where('id', $customerId)->lockForUpdate()->first();
                }
                $productUuids = array_values(array_unique(array_merge(array_column($data['return_lines'], 'product'), array_column($saleData['lines'], 'product'))));
                DB::table('products')->where('tenant_id', $c->tenant->id)->whereIn('public_id', $productUuids)->orderBy('id')->lockForUpdate()->get();

                // Prices and totals of the new sale first (nothing written yet): the return needs them.
                $state = self::scoped('sale', fn () => $this->sales->begin($c, $saleData, $branch, $creditTenders));
                $newTotal = $state['calc']['total'];
                if (bccomp($newTotal, '0', 2) <= 0) {
                    Decimal::fail('new_sale.lines', 'The new items have no value. Use a return when the customer takes nothing new.');
                }
                $returnData = ['idempotency_key' => (string) Str::uuid(), 'shift' => $data['shift'], 'reason' => $data['reason'], 'lines' => $data['return_lines']];
                if (array_key_exists('refunds', $settlement) && $settlement['refunds'] !== null) {
                    $returnData['refunds'] = $settlement['refunds'];
                }
                if (! $original->customer_id && $state['customer']) {
                    // Walk-in sale: a khata refund of the difference goes to the exchange's customer.
                    $returnData['customer'] = $state['customer']->public_id;
                }
                $return = self::scoped('return', fn () => $this->returns->write($c, $original, $returnData, $hash, function (string $returnValue) use ($newTotal, $settlement): string {
                    $cmp = bccomp($newTotal, $returnValue, 2);
                    $direction = $cmp > 0 ? 'pay' : ($cmp < 0 ? 'refund' : 'even');
                    if ($direction !== 'pay' && ! empty($settlement['payments'])) {
                        Decimal::fail('settlement.payments', 'Nothing is left to pay: the returned items cover the new sale.');
                    }
                    if ($direction !== 'refund' && ! empty($settlement['refunds'])) {
                        Decimal::fail('settlement.refunds', 'Nothing is left to refund: the new sale uses the whole return value.');
                    }
                    if ($direction === 'pay' && empty($settlement['payments'])) {
                        Decimal::fail('settlement.payments', 'Collect the difference of '.bcsub($newTotal, $returnValue, 2).'.');
                    }

                    return Decimal::min($returnValue, $newTotal);
                }));
                $returnValue = $return['total'];
                $applied = Decimal::min($returnValue, $newTotal);
                if (bccomp($applied, '0', 2) > 0) {
                    array_unshift($saleData['payments'], ['method' => 'exchange_credit', 'amount' => $applied, 'reference' => null]);
                }
                self::scoped('sale', fn () => $this->sales->commit($c, $saleData, $branch, $warehouse, $saleHash, $creditTenders, $state));
                $saleId = DB::table('sales')->where('tenant_id', $c->tenant->id)->where('public_id', $saleData['idempotency_key'])->value('id');
                DB::table('exchanges')->insert(['public_id' => $data['idempotency_key'], 'tenant_id' => $c->tenant->id, 'branch_id' => $branch->id, 'return_id' => $return['id'], 'sale_id' => $saleId, 'user_id' => $c->user->id, 'payload_hash' => $hash, 'return_value' => $returnValue, 'new_total' => $newTotal, 'created_at' => now()]);
                Audit::record('sale.exchanged', $c->tenant->id, $data['idempotency_key'], ['sale' => $original->public_id, 'return' => $returnData['idempotency_key'], 'new_sale' => $saleData['idempotency_key'], 'return_value' => $returnValue, 'new_total' => $newTotal, 'direction' => self::direction($returnValue, $newTotal)]);

                return $this->document($c, DB::table('exchanges')->where('public_id', $data['idempotency_key'])->first());
            }, 3);
        } catch (QueryException $e) {
            // The same key raced in from another branch: acknowledge the winner or reject.
            $old = DB::table('exchanges')->where('public_id', $data['idempotency_key'])->first();
            if ($old) {
                return $this->replay($c, $old, $hash);
            }
            throw $e;
        }
    }

    /** Validation errors of one side, keyed by the exchange request's own field names. */
    private static function scoped(string $side, callable $work): mixed
    {
        try {
            return $work();
        } catch (ValidationException $e) {
            $map = $side === 'return'
                ? ['lines' => 'return_lines', 'quantity' => 'return_lines', 'refunds' => 'settlement.refunds', 'customer' => 'new_sale.customer']
                : ['lines' => 'new_sale.lines', 'quantity' => 'new_sale.lines', 'payments' => 'settlement.payments', 'customer' => 'new_sale.customer'];
            $errors = [];
            foreach ($e->errors() as $key => $messages) {
                $head = explode('.', $key, 2)[0];
                $errors[isset($map[$head]) ? $map[$head].substr($key, strlen($head)) : $key] = $messages;
            }
            throw ValidationException::withMessages($errors);
        }
    }

    private static function direction(string $returnValue, string $newTotal): string
    {
        $cmp = bccomp($newTotal, $returnValue, 2);

        return $cmp > 0 ? 'pay' : ($cmp < 0 ? 'refund' : 'even');
    }

    private function replay(TenantContext $c, object $old, string $hash): array
    {
        abort_unless((int) $old->tenant_id === (int) $c->tenant->id && (int) $old->user_id === (int) $c->user->id && hash_equals($old->payload_hash, $hash), 409, 'Exchange key is bound to different details.');

        return $this->document($c, $old);
    }

    public function show(TenantContext $c, string $uuid): array
    {
        $x = DB::table('exchanges')->where('tenant_id', $c->tenant->id)->where('public_id', $uuid)->first();
        abort_unless($x, 404);

        return $this->document($c, $x);
    }

    /** `{return, sale, exchange}`: the return document, the new sale's document and the link. */
    public function document(TenantContext $c, object $x): array
    {
        $returnUuid = DB::table('sale_returns')->where('id', $x->return_id)->value('public_id');
        $saleUuid = DB::table('sales')->where('id', $x->sale_id)->value('public_id');

        // The return document checks sales.refund in the exchange's branch.
        return ['return' => $this->returns->document($c, $returnUuid), 'sale' => $this->sales->document($c, $saleUuid, true), 'exchange' => self::summary($x)];
    }

    /** What the exchange settled: return value against the new total, and who paid whom. */
    public static function summary(object $x): array
    {
        $value = CustomerCredit::money($x->return_value);
        $new = CustomerCredit::money($x->new_total);
        $cmp = bccomp($new, $value, 2);

        return ['public_id' => $x->public_id, 'return_value' => $value, 'new_total' => $new, 'net' => $cmp >= 0 ? bcsub($new, $value, 2) : bcsub($value, $new, 2), 'direction' => self::direction($value, $new), 'created_at' => $x->created_at];
    }
}
