<?php

namespace App\Domain\Operations;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * IMEI / serial-number tracking for whole-unit products (electronics stores).
 *
 * Invariant: for a serialized product, in each warehouse, the number of its serials with status
 * `in_stock` equals stock_balances.quantity. Every stock movement of a serialized product therefore
 * names its serials, and is applied here inside the same transaction, after StockLedger::move()
 * (lock order: branch -> products -> balances -> serials). Serial rows are mutable; every change
 * writes an append-only product_serial_events row.
 */
final class SerialNumbers
{
    public const MODES = ['none', 'serial', 'imei'];

    public const STATUSES = ['in_stock', 'sold', 'written_off'];

    /** Most serials one line / adjustment may carry. */
    public const MAX_PER_LINE = 500;

    /** Validation rules for an incoming `serials` list (raw; normalized and checked by prepare()). */
    public static function rules(): array
    {
        return ['sometimes', 'array', 'max:'.self::MAX_PER_LINE];
    }

    public static function itemRules(): array
    {
        return ['required', 'string', 'max:80'];
    }

    public static function serialized(?object $product): bool
    {
        return $product !== null && in_array($product->serial_tracking ?? 'none', ['serial', 'imei'], true);
    }

    /** Luhn check digit validation (IMEI). */
    public static function luhn(string $digits): bool
    {
        if ($digits === '' || ! ctype_digit($digits)) {
            return false;
        }
        $sum = 0;
        $double = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $d = (int) $digits[$i];
            if ($double) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
            $double = ! $double;
        }

        return $sum % 10 === 0;
    }

    /** Canonical form without format validation: digits only for IMEI, else trimmed, single-spaced, upper case. */
    public static function clean(string $mode, string $raw): string
    {
        if ($mode === 'imei') {
            return preg_replace('/\D+/', '', $raw);
        }

        return mb_strtoupper(preg_replace('/\s+/u', ' ', trim($raw)));
    }

    /** Normalized serial, or null when it is not valid for the mode. */
    public static function normalize(string $mode, string $raw): ?string
    {
        $value = self::clean($mode, $raw);
        if ($mode === 'imei') {
            return strlen($value) === 15 && self::luhn($value) ? $value : null;
        }

        return preg_match('/^[A-Z0-9\/\- ]{3,60}$/', $value) && preg_match('/[A-Z0-9]/', $value) ? $value : null;
    }

    /**
     * Validates the serials sent for one stock line of $product and returns them normalized.
     * Non-serialized products must not send any. Serialized products must send exactly $quantity
     * distinct, valid serials. Throws a 422 keyed by $field.
     *
     * @return string[]
     */
    public static function prepare(object $product, mixed $serials, string $quantity, string $field, bool $validateFormat = true): array
    {
        $serials = $serials ?? [];
        if (! is_array($serials)) {
            Decimal::fail($field, 'Serial numbers must be a list.');
        }
        if (! self::serialized($product)) {
            if ($serials) {
                Decimal::fail($field, $product->name.' does not track serial numbers.');
            }

            return [];
        }
        $label = $product->serial_tracking === 'imei' ? 'IMEI' : 'serial number';
        $wanted = bcadd(ltrim($quantity, '-'), '0', 3);
        if (bccomp($wanted, bcdiv($wanted, '1', 0), 3) !== 0) {
            Decimal::fail($field, $product->name.' is counted in whole units.');
        }
        $wanted = (int) bcdiv($wanted, '1', 0);
        if (count($serials) !== $wanted) {
            Decimal::fail($field, 'Enter exactly '.$wanted.' '.$label.($wanted === 1 ? '' : 's').' for '.$product->name.' ('.count($serials).' given).');
        }
        $out = [];
        foreach ($serials as $raw) {
            $value = is_string($raw) ? ($validateFormat ? self::normalize($product->serial_tracking, $raw) : self::clean($product->serial_tracking, $raw)) : null;
            if ($value === null || $value === '') {
                $shown = is_string($raw) ? mb_substr(trim($raw), 0, 60) : '';
                Decimal::fail($field, $product->serial_tracking === 'imei'
                    ? '"'.$shown.'" is not a valid IMEI. An IMEI has exactly 15 digits.'
                    : '"'.$shown.'" is not a valid serial number. Use 3-60 letters, digits, spaces, - or /.');
            }
            // Not array keys: numeric strings (IMEIs) would turn into integers.
            if (in_array($value, $out, true)) {
                Decimal::fail($field, ucfirst($label).' '.$value.' is entered more than once.');
            }
            $out[] = $value;
        }

        return $out;
    }

    /** Locks and returns this product's serial rows among $serials, keyed by serial. */
    private function lock(int $tenant, int $productId, array $serials): Collection
    {
        return DB::table('product_serials')->where('tenant_id', $tenant)->where('product_id', $productId)->whereIn('serial', $serials)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('serial');
    }

    private function event(int $tenant, int $serialId, string $type, string $sourceType, ?string $sourceId, ?int $warehouse, int $user, ?string $note): void
    {
        DB::table('product_serial_events')->insert([
            'tenant_id' => $tenant, 'product_serial_id' => $serialId, 'type' => $type, 'source_type' => $sourceType, 'source_id' => $sourceId,
            'warehouse_id' => $warehouse, 'user_id' => $user, 'note' => $note === null ? null : mb_substr($note, 0, 255), 'created_at' => now(),
        ]);
    }

    /**
     * Stock in (goods receipt, opening stock / positive adjustment). Brand-new serials are created;
     * a serial that was written off may come back in. A serial in stock anywhere, or sold to a
     * customer, is rejected. Call after StockLedger::move() inside the same transaction.
     */
    public function receive(int $tenant, int $branch, int $warehouse, object $product, array $serials, string $sourceType, string $sourceId, int $user, ?string $note, string $field): void
    {
        if (! $serials) {
            return;
        }
        if ($product->serial_tracking === 'imei') {
            // IMEIs are unique across the whole business, not only per product.
            $other = DB::table('product_serials as s')->join('products as p', 'p.id', '=', 's.product_id')->where('s.tenant_id', $tenant)
                ->whereIn('s.serial', $serials)->where('s.product_id', '!=', $product->id)->first(['s.serial', 'p.name']);
            if ($other) {
                Decimal::fail($field, 'IMEI '.$other->serial.' already belongs to '.$other->name.'.');
            }
        }
        $existing = $this->lock($tenant, $product->id, $serials);
        $now = now();
        foreach ($serials as $serial) {
            $row = $existing->get($serial);
            if ($row && $row->status === 'in_stock') {
                Decimal::fail($field, $serial.' is already in stock.');
            }
            if ($row && $row->status === 'sold') {
                Decimal::fail($field, $serial.' was already sold to a customer; use a sale return.');
            }
        }
        foreach ($serials as $serial) {
            $row = $existing->get($serial);
            $values = ['status' => 'in_stock', 'warehouse_id' => $warehouse, 'branch_id' => $branch, 'sale_id' => null, 'sale_line_id' => null, 'customer_id' => null,
                'sold_at' => null, 'warranty_ends_at' => null, 'received_at' => $now, 'updated_at' => $now];
            if ($row) {
                DB::table('product_serials')->where('id', $row->id)->update($values);
                $id = $row->id;
            } else {
                $id = DB::table('product_serials')->insertGetId($values + ['tenant_id' => $tenant, 'public_id' => (string) Str::uuid(), 'product_id' => $product->id, 'serial' => $serial, 'created_at' => $now]);
            }
            $this->event($tenant, $id, 'received', $sourceType, $sourceId, $warehouse, $user, $note);
        }
    }

    /** Stock out by adjustment (damage, expiry, negative adjustment): the named in-stock serials are written off. */
    public function writeOff(int $tenant, int $warehouse, object $product, array $serials, string $sourceType, string $sourceId, int $user, ?string $note, string $field): void
    {
        if (! $serials) {
            return;
        }
        $rows = $this->available($tenant, $warehouse, $product, $serials, $field);
        $now = now();
        foreach ($serials as $serial) {
            DB::table('product_serials')->where('id', $rows[$serial]->id)->update(['status' => 'written_off', 'updated_at' => $now]);
            $this->event($tenant, $rows[$serial]->id, 'written_off', $sourceType, $sourceId, $warehouse, $user, $note);
        }
    }

    /** Locks the serials and checks every one is in stock in the warehouse. */
    private function available(int $tenant, int $warehouse, object $product, array $serials, string $field): Collection
    {
        $rows = $this->lock($tenant, $product->id, $serials);
        foreach ($serials as $serial) {
            $row = $rows->get($serial);
            if (! $row || $row->status !== 'in_stock' || (int) $row->warehouse_id !== $warehouse) {
                Decimal::fail($field, $serial.' is not in stock in this warehouse.');
            }
        }

        return $rows;
    }

    /** Sale: the named in-stock serials of the sale's warehouse become `sold` to this sale line. */
    public function sell(int $tenant, object $sale, int $saleLineId, object $product, array $serials, ?string $warrantyEndsAt, int $user, string $field): void
    {
        if (! $serials) {
            return;
        }
        $rows = $this->available($tenant, (int) $sale->warehouse_id, $product, $serials, $field);
        $now = now();
        foreach ($serials as $serial) {
            DB::table('product_serials')->where('id', $rows[$serial]->id)->update([
                'status' => 'sold', 'sale_id' => $sale->id, 'sale_line_id' => $saleLineId, 'customer_id' => $sale->customer_id, 'sold_at' => $now,
                'warranty_ends_at' => $warrantyEndsAt, 'updated_at' => $now,
            ]);
            $this->event($tenant, $rows[$serial]->id, 'sold', 'sale', $sale->public_id, (int) $sale->warehouse_id, $user, null);
        }
    }

    /**
     * Sale return: the named serials must currently be sold on exactly this sale line. Restocked
     * units of a (still) serialized product go back in stock in the sale's warehouse; otherwise the
     * returned unit is written off (it did not come back into sellable stock).
     */
    public function returned(int $tenant, object $sale, object $saleLine, object $product, array $serials, bool $restock, string $returnUuid, int $user, ?string $note, string $field): void
    {
        $rows = $this->lock($tenant, $product->id, $serials);
        foreach ($serials as $serial) {
            $row = $rows->get($serial);
            if (! $row || $row->status !== 'sold' || (int) $row->sale_line_id !== (int) $saleLine->id) {
                Decimal::fail($field, $serial.' was not sold on this sale or has already been returned.');
            }
        }
        $restock = $restock && self::serialized($product);
        $now = now();
        foreach ($serials as $serial) {
            $row = $rows[$serial];
            DB::table('product_serials')->where('id', $row->id)->update([
                'status' => $restock ? 'in_stock' : 'written_off', 'warehouse_id' => $sale->warehouse_id, 'branch_id' => $sale->branch_id,
                'sale_id' => null, 'sale_line_id' => null, 'customer_id' => null, 'sold_at' => null, 'warranty_ends_at' => null, 'updated_at' => $now,
            ]);
            $this->event($tenant, $row->id, 'returned', 'sale_return', $returnUuid, (int) $sale->warehouse_id, $user, $note);
            if (! $restock) {
                $this->event($tenant, $row->id, 'written_off', 'sale_return', $returnUuid, (int) $sale->warehouse_id, $user, 'Returned without restocking');
            }
        }
    }

    /**
     * Serials named by one source document, per product id, in the order they were recorded.
     *
     * @return array<int, string[]>
     */
    public function forSource(int $tenant, string $sourceType, string $sourceId, string $type): array
    {
        return DB::table('product_serial_events as e')->join('product_serials as s', 's.id', '=', 'e.product_serial_id')
            ->where('e.tenant_id', $tenant)->where('e.source_type', $sourceType)->where('e.source_id', $sourceId)->where('e.type', $type)
            ->orderBy('e.id')->get(['s.product_id', 's.serial'])
            ->groupBy('product_id')->map(fn ($rows) => $rows->pluck('serial')->values()->all())->all();
    }

    /** End of a warranty of $months starting on the business date $start (Y-m-d); null without warranty. */
    public static function warrantyEnd(?int $months, CarbonImmutable $start): ?string
    {
        if (! $months) {
            return null;
        }

        return $start->startOfDay()->addMonthsNoOverflow($months)->toDateString();
    }

    /** Whether a product's tracking mode may change: no stock anywhere and no serial in stock. */
    public static function canChangeMode(int $tenant, int $productId): bool
    {
        $stock = DB::table('stock_balances')->where('tenant_id', $tenant)->where('product_id', $productId)->where('quantity', '!=', 0)->exists();

        return ! $stock && ! DB::table('product_serials')->where('tenant_id', $tenant)->where('product_id', $productId)->where('status', 'in_stock')->exists();
    }
}
