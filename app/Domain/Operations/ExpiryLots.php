<?php

namespace App\Domain\Operations;

use App\Models\Tenant;
use App\Services\InventorySettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Basic expiry tracking ("expiry dates", not full batch tracking).
 *
 * Lots are immutable records of "this much stock, expiring on this date" written when stock
 * comes in. Sales never say which lot they consumed, so what is left of each lot is derived
 * first-expired-first-out from the warehouse's current on-hand quantity: on-hand is assigned to
 * lots starting from the LATEST expiry (the earliest-expiring units are assumed sold first) and a
 * lot's remaining quantity is min(lot quantity, on-hand still unassigned). On-hand beyond all
 * lots has no expiry recorded; a lot whose remaining quantity is zero is finished.
 */
final class ExpiryLots
{
    public const SOURCES = ['goods_receipt', 'adjustment', 'manual'];

    public const STATUSES = ['expired', 'expiring', 'ok'];

    /** Today in the business's timezone (expiry dates are calendar dates of the shop). */
    public static function today(Tenant $tenant): CarbonImmutable
    {
        return CarbonImmutable::now($tenant->timezone ?: 'UTC')->startOfDay();
    }

    /** Validation rules for an incoming expiry date: a real Y-m-d date, at most ~10 years in the past. */
    public static function dateRules(Tenant $tenant, bool $required = false): array
    {
        return [$required ? 'required' : 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.self::today($tenant)->subDays(3650)->toDateString()];
    }

    /** Whole days from today (tenant calendar) to the expiry date; negative once expired. */
    public static function daysLeft(string $expiry, CarbonImmutable $today): int
    {
        $expiry = CarbonImmutable::createFromFormat('!Y-m-d', substr($expiry, 0, 10), 'UTC');
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $today->toDateString(), 'UTC');

        return intdiv($expiry->getTimestamp() - $from->getTimestamp(), 86400);
    }

    public static function status(int $daysLeft, int $warningDays): string
    {
        return $daysLeft < 0 ? 'expired' : ($daysLeft <= $warningDays ? 'expiring' : 'ok');
    }

    /** Records a lot. Call inside the transaction that brings the stock in (or a manual record). */
    public function record(int $tenant, int $branch, int $warehouse, object $product, string $quantity, string $expiryDate, string $sourceType, ?string $sourceId, int $user, ?string $note = null): object
    {
        if (! in_array($sourceType, self::SOURCES, true)) {
            throw new \InvalidArgumentException('Unknown expiry lot source.');
        }
        if (! $product->track_stock) {
            Decimal::fail('product', 'A non-stock service cannot have expiry dates.');
        }
        $quantity = Decimal::input($quantity, 3);
        if (bccomp($quantity, '0', 3) <= 0) {
            Decimal::fail('quantity', 'Quantity must be positive.');
        }
        $uuid = (string) Str::uuid();
        DB::table('stock_expiry_lots')->insert([
            'tenant_id' => $tenant, 'public_id' => $uuid, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'product_id' => $product->id,
            'expiry_date' => substr($expiryDate, 0, 10), 'quantity' => $quantity, 'source_type' => $sourceType, 'source_id' => $sourceId,
            'note' => $note, 'created_by' => $user, 'created_at' => now(),
        ]);

        return DB::table('stock_expiry_lots')->where('public_id', $uuid)->first();
    }

    /**
     * Lots that still have stock in the given warehouses, with their derived remaining quantity.
     * Each item: the lot row plus `remaining` (3dp string), `on_hand` and `stock_value` of its
     * warehouse balance. Unordered.
     *
     * @param  int[]  $warehouseIds
     * @param  int[]|null  $productIds  null = every product
     */
    public function open(int $tenant, array $warehouseIds, ?array $productIds = null): Collection
    {
        if (! $warehouseIds || $productIds === []) {
            return collect();
        }
        $rows = DB::table('stock_expiry_lots as l')
            ->join('stock_balances as sb', function ($join) {
                $join->on('sb.tenant_id', '=', 'l.tenant_id')->on('sb.warehouse_id', '=', 'l.warehouse_id')->on('sb.product_id', '=', 'l.product_id');
            })
            ->where('l.tenant_id', $tenant)->whereIn('l.warehouse_id', $warehouseIds)->where('sb.quantity', '>', 0)
            ->when($productIds !== null, fn ($q) => $q->whereIn('l.product_id', $productIds))
            // Latest expiry first: on-hand is assigned to those lots before the older ones.
            ->orderBy('l.warehouse_id')->orderBy('l.product_id')->orderByDesc('l.expiry_date')->orderByDesc('l.id')
            ->get(['l.*', 'sb.quantity as on_hand', 'sb.cost_value as stock_value']);
        $out = collect();
        $group = null;
        $left = '0.000';
        foreach ($rows as $lot) {
            $key = $lot->warehouse_id.':'.$lot->product_id;
            if ($key !== $group) {
                $group = $key;
                $left = bcadd((string) $lot->on_hand, '0', 3);
            }
            if (bccomp($left, '0', 3) <= 0) {
                continue;
            }
            $remaining = Decimal::min((string) $lot->quantity, $left, 3);
            $left = bcsub($left, $remaining, 3);
            $lot->remaining = $remaining;
            $lot->expiry_date = substr((string) $lot->expiry_date, 0, 10);
            $out->push($lot);
        }

        return $out;
    }

    /**
     * Open lots with their status, sorted by expiry date (soonest first).
     * Each item gains `days_left` and `status`.
     */
    public function withStatus(Tenant $tenant, Collection $lots): Collection
    {
        $today = self::today($tenant);
        $warning = InventorySettings::warningDays($tenant);

        return $lots->map(function ($lot) use ($today, $warning) {
            $lot->days_left = self::daysLeft($lot->expiry_date, $today);
            $lot->status = self::status($lot->days_left, $warning);

            return $lot;
        })->sort(fn ($a, $b) => [$a->expiry_date, $a->product_id, $a->id] <=> [$b->expiry_date, $b->product_id, $b->id])->values();
    }

    /** Value of a lot's remaining stock at its warehouse's current average cost (2dp). */
    public static function value(object $lot): string
    {
        if (bccomp((string) $lot->on_hand, '0', 3) <= 0) {
            return '0.00';
        }

        return Decimal::round(bcdiv(bcmul((string) $lot->stock_value, $lot->remaining, 12), (string) $lot->on_hand, 12), 2);
    }
}
