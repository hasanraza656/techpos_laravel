<?php

namespace App\Domain\Operations;

use App\Support\Audit;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * In-store barcodes and scale PLUs for label printing.
 *
 * - Products without a barcode get an in-store EAN-13 in the GS1 restricted-circulation range:
 *   `21` + product id (10 digits, zero-padded) + check digit. Deterministic and unique because
 *   product ids are global.
 * - Weighted products get a PLU (1-99999, unique per business) used in scale-style barcodes:
 *   `22` + PLU (5 digits) + weight in grams (5 digits) + check digit. Those codes are built and
 *   parsed by the client; the server only assigns the PLU.
 */
final class ProductBarcodes
{
    public const IN_STORE_PREFIX = '21';

    public const SCALE_PREFIX = '22';

    public const MAX_PLU = 99999;

    /** EAN-13 check digit for 12 digits (or EAN-8 for 7): weights 3,1,3,... from the right. */
    public static function checkDigit(string $digits): int
    {
        if (! preg_match('/^\d+$/', $digits)) {
            throw new \InvalidArgumentException('Digits only.');
        }
        $sum = 0;
        $reversed = strrev($digits);
        for ($i = 0, $n = strlen($reversed); $i < $n; $i++) {
            $sum += (int) $reversed[$i] * ($i % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10;
    }

    public static function inStoreCode(int $productId): string
    {
        $body = self::IN_STORE_PREFIX.str_pad((string) $productId, 10, '0', STR_PAD_LEFT);
        if (strlen($body) !== 12) {
            throw new \OverflowException('Product id does not fit an in-store EAN-13.');
        }

        return $body.self::checkDigit($body);
    }

    public static function scaleCode(int $plu, int $grams): string
    {
        $body = self::SCALE_PREFIX.str_pad((string) $plu, 5, '0', STR_PAD_LEFT).str_pad((string) $grams, 5, '0', STR_PAD_LEFT);

        return $body.self::checkDigit($body);
    }

    /** Smallest PLU not used by any product of the business (soft-deleted ones keep theirs). */
    public static function nextPlu(int $tenantId): int
    {
        $next = 1;
        foreach (DB::table('products')->where('tenant_id', $tenantId)->whereNotNull('plu')->orderBy('plu')->pluck('plu') as $plu) {
            if ((int) $plu > $next) {
                break;
            }
            $next = max($next, (int) $plu + 1);
        }
        if ($next > self::MAX_PLU) {
            Decimal::fail('products', 'All PLU numbers (1-99999) are in use.');
        }

        return $next;
    }

    /**
     * Generates in-store barcodes (and PLUs for weighted products) in one transaction.
     *
     * @param  string[]  $uuids  distinct product public ids
     * @return array<int, array{product: string, barcode: ?string, plu: ?int, status: string}>
     */
    public function generate(TenantContext $c, array $uuids): array
    {
        return DB::transaction(function () use ($c, $uuids) {
            // Same lock as product saves, so PLU assignment and barcode uniqueness checks are serialized.
            DB::table('tenants')->where('id', $c->tenant->id)->lockForUpdate()->first();
            $products = DB::table('products')->where('tenant_id', $c->tenant->id)->whereIn('public_id', $uuids)->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->get()->keyBy('public_id');
            if ($products->count() !== count($uuids)) {
                Decimal::fail('products', 'Some products were not found.');
            }
            $existing = DB::table('product_barcodes')->where('tenant_id', $c->tenant->id)->whereIn('product_id', $products->pluck('id'))
                ->orderByRaw('CASE WHEN quantity = 1 THEN 0 ELSE 1 END')->orderBy('id')->get()->groupBy('product_id');
            $results = [];
            $generated = [];
            foreach ($uuids as $uuid) {
                $p = $products[$uuid];
                $barcode = ($existing->get($p->id) ?? collect())->first()?->barcode;
                $changes = [];
                if ($barcode === null) {
                    $barcode = self::inStoreCode((int) $p->id);
                    abort_if(DB::table('product_barcodes')->where('tenant_id', $c->tenant->id)->where('barcode', $barcode)->exists(), 409, 'Barcode already in use.');
                    DB::table('product_barcodes')->insert(['tenant_id' => $c->tenant->id, 'product_id' => $p->id, 'barcode' => $barcode, 'quantity' => '1.000']);
                    $changes['barcode'] = $barcode;
                }
                $plu = $p->plu === null ? null : (int) $p->plu;
                if ($p->type === 'weighted' && $plu === null) {
                    $plu = self::nextPlu($c->tenant->id);
                    $changes['plu'] = $plu;
                }
                if ($changes) {
                    // Bump the version so offline catalogs and open product forms pick up the change.
                    DB::table('products')->where('id', $p->id)->update(['plu' => $plu, 'version' => $p->version + 1, 'updated_at' => now()]);
                    $generated[] = ['product' => $uuid] + $changes;
                }
                $results[] = ['product' => $uuid, 'barcode' => $barcode, 'plu' => $plu, 'status' => $changes ? 'generated' : 'skipped'];
            }
            Audit::record('products.barcodes_generated', $c->tenant->id, null, ['generated' => $generated, 'skipped' => count($results) - count($generated)]);

            return $results;
        }, 3);
    }
}
