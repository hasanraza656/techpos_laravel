<?php

namespace App\Domain\Operations;

use App\Http\Controllers\Api\ProductController;
use App\Services\TenantMedia;
use App\Support\Audit;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Product groups with variants (model / colour / storage), like Shopify / Lightspeed variant products.
 *
 * A group defines 1-3 options with their values. Every combination that exists is an ordinary
 * product row (own SKU, barcodes, prices, stock, serials) linked by `group_id`, named
 * "<group> (<value1>, <value2>)". Variant products are created through ProductController::save,
 * so they get exactly the validation, permission checks, limits, audit and price history of any
 * other product; this class only adds the group link. Variants are archived (deactivated), never
 * deleted. Group changes that touch variant products (rename, brand, category, option changes,
 * archive) bump the product version so offline catalogs pick them up.
 */
final class ProductGroups
{
    public const MAX_OPTIONS = 3;

    public const MAX_VALUES = 30;

    public const MAX_VARIANTS = 100;

    private const NAME_MAX = 180;

    /** Fields of a variant row that override the group defaults. */
    private const VARIANT_OVERRIDES = ['sku', 'selling_price', 'cost_price', 'wholesale_price', 'barcode'];

    public static function optionRules(): array
    {
        return [
            'options' => 'required|array|min:1|max:'.self::MAX_OPTIONS,
            'options.*' => 'required|array:name,values',
            // `|`, `=`, `.` and `*` would break the combination key or validation paths.
            'options.*.name' => ['required', 'string', 'max:40', 'not_regex:/[|=.*]/'],
            'options.*.values' => 'required|array|min:1|max:'.self::MAX_VALUES,
            'options.*.values.*' => ['required', 'string', 'max:60', 'not_regex:/\|/'],
        ];
    }

    public static function variantRules(string $list, bool $required): array
    {
        return [
            $list => ($required ? 'required' : 'sometimes').'|array|min:1|max:'.self::MAX_VARIANTS,
            "$list.*" => 'required|array:values,sku,selling_price,cost_price,wholesale_price,barcode',
            "$list.*.values" => 'required|array|min:1|max:'.self::MAX_OPTIONS,
            "$list.*.values.*" => 'required|string|max:60',
            "$list.*.sku" => 'nullable|string|max:80',
            "$list.*.selling_price" => 'nullable|string',
            "$list.*.cost_price" => 'nullable|string',
            "$list.*.wholesale_price" => 'nullable|string',
            "$list.*.barcode" => 'nullable|string|max:100',
        ];
    }

    public static function defaultRules(bool $required): array
    {
        $req = $required ? 'required' : 'sometimes';

        return [
            'defaults' => "$req|array",
            'defaults.type' => 'sometimes|in:standard',
            'defaults.unit' => "$req|string|max:30",
            'defaults.cost_price' => "$req|string",
            'defaults.selling_price' => "$req|string",
            'defaults.wholesale_price' => 'sometimes|nullable|string',
            'defaults.tax_rate' => "$req|string",
            'defaults.tax_inclusive' => "$req|boolean",
            'defaults.reorder_level' => "$req|string",
            // Accepted for symmetry with products; standard products always track stock.
            'defaults.track_stock' => 'sometimes|boolean',
            'defaults.serial_tracking' => 'sometimes|in:'.implode(',', SerialNumbers::MODES),
            'defaults.warranty_months' => 'sometimes|nullable|integer|min:0|max:120',
            'defaults.warranty_note' => 'sometimes|nullable|string|max:120',
            'defaults.track_expiry' => 'sometimes|boolean',
        ];
    }

    public static function clean(mixed $value): string
    {
        return preg_replace('/\s+/u', ' ', trim((string) $value));
    }

    private static function lower(string $value): string
    {
        return mb_strtolower($value, 'UTF-8');
    }

    /** Trimmed options with unique names (per group) and unique values (per option), case-insensitive. */
    public static function normalizeOptions(array $options, string $field = 'options'): array
    {
        $out = [];
        $names = [];
        foreach (array_values($options) as $i => $option) {
            $name = self::clean($option['name'] ?? '');
            if ($name === '') {
                Decimal::fail("$field.$i.name", 'Option name is required.');
            }
            if (isset($names[self::lower($name)])) {
                Decimal::fail("$field.$i.name", 'Option names must be unique.');
            }
            $names[self::lower($name)] = true;
            $values = [];
            $seen = [];
            foreach (array_values($option['values'] ?? []) as $j => $value) {
                $value = self::clean($value);
                if ($value === '') {
                    Decimal::fail("$field.$i.values.$j", 'Option values cannot be empty.');
                }
                if (isset($seen[self::lower($value)])) {
                    Decimal::fail("$field.$i.values.$j", 'Values of an option must be unique.');
                }
                $seen[self::lower($value)] = true;
                $values[] = $value;
            }
            $out[] = ['name' => $name, 'values' => $values];
        }

        return $out;
    }

    /**
     * Maps sent values ({"colour": "black"}) onto the group's options, in option order and with the
     * options' spelling. Every option needs exactly one of its values.
     *
     * @return array<string, string>
     */
    public static function resolve(array $options, array $values, string $field): array
    {
        $sent = [];
        foreach ($values as $name => $value) {
            $key = self::lower(self::clean($name));
            if (isset($sent[$key])) {
                Decimal::fail($field, 'Each option can have only one value.');
            }
            $sent[$key] = [self::clean($name), self::clean($value)];
        }
        $out = [];
        foreach ($options as $option) {
            $key = self::lower($option['name']);
            if (! isset($sent[$key])) {
                Decimal::fail($field, 'Choose a value for '.$option['name'].'.');
            }
            $match = self::match($option['values'], $sent[$key][1]);
            if ($match === null) {
                Decimal::fail($field, '"'.$sent[$key][1].'" is not a value of '.$option['name'].'.');
            }
            $out[$option['name']] = $match;
            unset($sent[$key]);
        }
        if ($sent) {
            Decimal::fail($field, 'Unknown option: '.implode(', ', array_column($sent, 0)).'.');
        }

        return $out;
    }

    private static function match(array $values, string $value): ?string
    {
        foreach ($values as $candidate) {
            if (self::lower($candidate) === self::lower($value)) {
                return $candidate;
            }
        }

        return null;
    }

    /** Normalized combination, e.g. "colour=black|storage=128gb"; hashed if it would not fit the column. */
    public static function key(array $values): string
    {
        $key = implode('|', array_map(fn ($name, $value) => self::lower($name).'='.self::lower($value), array_keys($values), $values));

        return mb_strlen($key) > 255 ? 'sha256:'.hash('sha256', $key) : $key;
    }

    /** Case-insensitive, order-insensitive comparison of two value maps. */
    public static function sameValues(array $a, array $b): bool
    {
        $norm = function (array $values) {
            $out = [];
            foreach ($values as $name => $value) {
                $out[self::lower(self::clean($name))] = self::lower(self::clean($value));
            }
            ksort($out);

            return $out;
        };

        return $norm($a) === $norm($b);
    }

    public static function variantName(string $group, array $values): string
    {
        return $group.' ('.implode(', ', array_values($values)).')';
    }

    public static function decode(?string $json): ?array
    {
        return $json === null ? null : json_decode($json, true);
    }

    private static function encode(array $values): string
    {
        return json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Stored values in the group's option order (MySQL JSON columns do not keep key order). */
    public static function presentValues(?string $json, ?array $options): ?array
    {
        $values = self::decode($json);
        if ($values === null || ! $options) {
            return $values;
        }
        $out = [];
        foreach ($options as $option) {
            foreach ($values as $name => $value) {
                if (self::lower($name) === self::lower($option['name'])) {
                    $out[$option['name']] = $value;
                }
            }
        }

        return $out + $values;
    }

    /** Whether every value of a variant is still offered by the group's options. */
    public static function offered(array $options, array $values): bool
    {
        try {
            self::resolve($options, $values, 'variant_values');

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    /**
     * Group summaries for product lists: id => {public_id, name, options}.
     *
     * @return Collection<int, array{public_id: string, name: string, options: array}>
     */
    public static function summaries(int $tenantId, iterable $groupIds): Collection
    {
        $ids = collect($groupIds)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        return DB::table('product_groups')->where('tenant_id', $tenantId)->whereIn('id', $ids)->get(['id', 'public_id', 'name', 'options'])
            ->mapWithKeys(fn ($g) => [$g->id => ['public_id' => $g->public_id, 'name' => $g->name, 'options' => self::decode($g->options)]]);
    }

    /** @return array{0: object, 1: bool} the group and whether this was a replay */
    public function create(TenantContext $c, array $d): array
    {
        $payload = $d;
        unset($payload['idempotency_key']);
        $hash = SupplierLedger::hash(['kind' => 'product_group', 'payload' => $payload]);
        $key = $d['idempotency_key'];
        $replay = function () use ($c, $key, $hash) {
            $old = DB::table('product_groups')->where('tenant_id', $c->tenant->id)->where('idempotency_key', $key)->first();
            if ($old) {
                abort_unless(hash_equals($old->payload_hash, $hash) && (int) $old->created_by === $c->user->id, 409, 'Idempotency key is bound to a different product group.');
            }

            return $old;
        };
        $options = self::normalizeOptions($d['options']);
        $name = self::clean($d['name']);

        try {
            return DB::transaction(function () use ($c, $d, $hash, $key, $replay, $options, $name) {
                // Same lock as product saves, so SKU / barcode checks and the group are serialized.
                DB::table('tenants')->where('id', $c->tenant->id)->lockForUpdate()->first();
                if ($old = $replay()) {
                    return [$old, true];
                }
                [$categoryId, $categoryUuid] = $this->category($c, $d['category'] ?? null);
                $combos = $this->combinations($options, $d['variants'], 'variants', []);
                $uuid = (string) Str::uuid();
                $id = DB::table('product_groups')->insertGetId([
                    'tenant_id' => $c->tenant->id, 'public_id' => $uuid, 'name' => $name, 'brand' => self::nullable($d['brand'] ?? null), 'category_id' => $categoryId,
                    'options' => self::encode($options), 'version' => 1, 'created_by' => $c->user->id, 'idempotency_key' => $key, 'payload_hash' => $hash,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $group = DB::table('product_groups')->find($id);
                $created = $this->createVariants($c, $group, $categoryUuid, $combos, $d['variants'], $d['defaults'], 'variants');
                Audit::record('product_group.created', $c->tenant->id, $uuid, ['variants' => $created]);

                return [$group, false];
            }, 3);
        } catch (QueryException $e) {
            $old = $replay();
            if (! $old) {
                throw $e;
            }

            return [$old, true];
        }
    }

    public function update(TenantContext $c, string $uuid, array $d): object
    {
        return DB::transaction(function () use ($c, $uuid, $d) {
            DB::table('tenants')->where('id', $c->tenant->id)->lockForUpdate()->first();
            $group = DB::table('product_groups')->where('tenant_id', $c->tenant->id)->where('public_id', $uuid)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($group, 404, 'Product group not found.');
            abort_unless((int) $d['version'] === (int) $group->version, 409, 'Product group changed since you opened it. Reload before saving.');
            if (! empty($d['add_variants'])) {
                $c->authorize('products.create');
            }
            $oldOptions = self::decode($group->options);
            $options = self::normalizeOptions($d['options']);
            $name = self::clean($d['name']);
            $brand = array_key_exists('brand', $d) ? self::nullable($d['brand']) : $group->brand;
            if (array_key_exists('category', $d)) {
                [$categoryId, $categoryUuid] = $this->category($c, $d['category']);
            } else {
                $categoryId = $group->category_id === null ? null : (int) $group->category_id;
                $categoryUuid = $categoryId ? DB::table('product_categories')->where('id', $categoryId)->value('public_id') : null;
            }
            $variants = DB::table('products')->where('tenant_id', $c->tenant->id)->where('group_id', $group->id)->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->get();
            $archive = array_values(array_unique($d['archive_variants'] ?? []));
            $unknown = array_diff($archive, $variants->pluck('public_id')->all());
            if ($unknown) {
                Decimal::fail('archive_variants', 'Only variants of this group can be archived.');
            }

            // Existing options stay (they may be renamed in case only, reordered, and gain values);
            // new options get a value for every existing variant: the new option's first value.
            $newByName = [];
            foreach ($options as $option) {
                $newByName[self::lower($option['name'])] = $option;
            }
            foreach ($oldOptions as $option) {
                if (! isset($newByName[self::lower($option['name'])])) {
                    Decimal::fail('options', 'The option '.$option['name'].' cannot be removed: the variants use it.');
                }
            }
            $oldNames = array_map(fn ($o) => self::lower($o['name']), $oldOptions);
            $added = array_values(array_filter($options, fn ($o) => ! in_array(self::lower($o['name']), $oldNames, true)));
            $staysActive = fn ($v) => $v->active && ! in_array($v->public_id, $archive, true);
            foreach ($oldOptions as $option) {
                $kept = $newByName[self::lower($option['name'])];
                foreach ($option['values'] as $value) {
                    if (self::match($kept['values'], $value) !== null) {
                        continue;
                    }
                    $users = $variants->filter(fn ($v) => $staysActive($v) && self::lower((string) (self::valueOf(self::decode($v->variant_values) ?? [], $option['name']) ?? '')) === self::lower($value));
                    if ($users->isNotEmpty()) {
                        Decimal::fail('options', '"'.$value.'" ('.$option['name'].') is used by '.$users->first()->name.'. Archive that variant first.');
                    }
                }
            }

            $changed = [];
            foreach ($variants as $v) {
                $stored = self::decode($v->variant_values) ?? [];
                $values = [];
                foreach ($options as $option) {
                    $current = self::valueOf($stored, $option['name']);
                    if ($current === null) {
                        $values[$option['name']] = $option['values'][0];
                    } else {
                        // Archived variants may keep a value the group no longer offers.
                        $values[$option['name']] = self::match($option['values'], $current) ?? $current;
                    }
                }
                $row = [];
                $variantName = self::variantName($name, $values);
                if (mb_strlen($variantName) > self::NAME_MAX) {
                    Decimal::fail('name', 'Variant names would be longer than '.self::NAME_MAX.' characters. Use a shorter group name.');
                }
                if ($variantName !== $v->name) {
                    $row['name'] = $variantName;
                }
                if (self::encode($values) !== self::encode(self::presentValues($v->variant_values, $oldOptions) ?? [])) {
                    $row['variant_values'] = self::encode($values);
                }
                if (self::key($values) !== $v->variant_key) {
                    $row['variant_key'] = self::key($values);
                }
                if ($brand !== $group->brand && $v->brand !== $brand) {
                    $row['brand'] = $brand;
                }
                if ($categoryId !== ($group->category_id === null ? null : (int) $group->category_id) && ($v->category_id === null ? null : (int) $v->category_id) !== $categoryId) {
                    $row['category_id'] = $categoryId;
                }
                if ($v->active && in_array($v->public_id, $archive, true)) {
                    $row['active'] = false;
                }
                if ($row) {
                    DB::table('products')->where('id', $v->id)->update($row + ['version' => $v->version + 1, 'updated_at' => now()]);
                    $changed[] = $v->public_id;
                }
            }

            DB::table('product_groups')->where('id', $group->id)->update([
                'name' => $name, 'brand' => $brand, 'category_id' => $categoryId, 'options' => self::encode($options),
                'version' => $group->version + 1, 'updated_at' => now(),
            ]);
            $group = DB::table('product_groups')->find($group->id);

            $created = [];
            if (! empty($d['add_variants'])) {
                $existing = DB::table('products')->where('tenant_id', $c->tenant->id)->where('group_id', $group->id)->whereNull('deleted_at')->get(['variant_key', 'active'])->keyBy('variant_key');
                $combos = $this->combinations($options, $d['add_variants'], 'add_variants', $existing->all());
                $created = $this->createVariants($c, $group, $categoryUuid, $combos, $d['add_variants'], $this->templateDefaults($variants, $d['defaults'] ?? []), 'add_variants');
            }
            Audit::record('product_group.updated', $c->tenant->id, $group->public_id, [
                'version' => $group->version, 'added_options' => array_column($added, 'name'), 'updated_variants' => $changed,
                'archived' => array_values(array_intersect($archive, $variants->where('active', true)->pluck('public_id')->all())), 'created' => $created,
            ]);

            return $group;
        }, 3);
    }

    /** The group with its variants (archived ones included); stock for the given warehouse. */
    public function detail(TenantContext $c, object $group, ?object $warehouse): array
    {
        $options = self::decode($group->options);
        $q = DB::table('products as p')->where('p.tenant_id', $c->tenant->id)->where('p.group_id', $group->id)->whereNull('p.deleted_at');
        $fields = ['p.id', 'p.public_id', 'p.name', 'p.sku', 'p.type', 'p.unit', 'p.selling_price', 'p.wholesale_price', 'p.cost_price', 'p.tax_rate', 'p.tax_inclusive', 'p.reorder_level',
            'p.track_stock', 'p.track_expiry', 'p.serial_tracking', 'p.warranty_months', 'p.warranty_note', 'p.active', 'p.version', 'p.variant_values', 'p.updated_at'];
        if ($warehouse) {
            $q->leftJoin('stock_balances as sb', function ($join) use ($warehouse) {
                $join->on('sb.product_id', '=', 'p.id')->on('sb.tenant_id', '=', 'p.tenant_id')->where('sb.warehouse_id', $warehouse->id);
            });
            $fields[] = DB::raw('COALESCE(sb.quantity,0) as stock_quantity');
        }
        $products = $q->get($fields);
        $barcodes = DB::table('product_barcodes')->where('tenant_id', $c->tenant->id)->whereIn('product_id', $products->pluck('id'))->orderBy('id')->get()->groupBy('product_id');
        $media = DB::table('tenant_media')->where('tenant_id', $c->tenant->id)->whereIn('product_id', $products->pluck('id'))->get()->keyBy('product_id');
        $viewCost = $c->allows('products.view_cost');
        $variants = $products->map(function ($p) use ($options, $barcodes, $media, $viewCost, $warehouse) {
            $out = [
                'public_id' => $p->public_id, 'name' => $p->name, 'sku' => $p->sku, 'variant_values' => self::presentValues($p->variant_values, $options),
                'type' => $p->type, 'unit' => $p->unit, 'selling_price' => bcadd((string) $p->selling_price, '0', 2),
                'wholesale_price' => $p->wholesale_price === null ? null : bcadd((string) $p->wholesale_price, '0', 2),
                'tax_rate' => bcadd((string) $p->tax_rate, '0', 4), 'tax_inclusive' => (bool) $p->tax_inclusive, 'reorder_level' => bcadd((string) $p->reorder_level, '0', 3),
                'track_stock' => (bool) $p->track_stock, 'track_expiry' => (bool) $p->track_expiry, 'serial_tracking' => $p->serial_tracking ?? 'none',
                'warranty_months' => $p->warranty_months === null ? null : (int) $p->warranty_months, 'warranty_note' => $p->warranty_note,
                'active' => (bool) $p->active, 'version' => (int) $p->version, 'updated_at' => $p->updated_at,
                'barcodes' => ($barcodes->get($p->id) ?? collect())->map(fn ($b) => ['barcode' => $b->barcode, 'quantity' => bcadd((string) $b->quantity, '0', 3)])->values()->all(),
                'image' => TenantMedia::present($media->get($p->id)),
                'stock_quantity' => $warehouse ? bcadd((string) $p->stock_quantity, '0', 3) : null,
            ];
            if ($viewCost) {
                $out['cost_price'] = bcadd((string) $p->cost_price, '0', 4);
            }

            return $out;
        })->sortBy(fn ($v) => self::position($options, $v['variant_values'] ?? []))->values();
        $active = $variants->where('active', true)->pluck('selling_price');

        return [
            'public_id' => $group->public_id, 'name' => $group->name, 'brand' => $group->brand,
            'category' => $group->category_id ? DB::table('product_categories')->where('id', $group->category_id)->value('public_id') : null,
            'category_name' => $group->category_id ? DB::table('product_categories')->where('id', $group->category_id)->value('name') : null,
            'options' => $options, 'version' => (int) $group->version,
            'price_range' => $active->isEmpty() ? null : ['min' => $active->reduce(fn ($m, $p) => $m === null || bccomp($p, $m, 2) < 0 ? $p : $m), 'max' => $active->reduce(fn ($m, $p) => $m === null || bccomp($p, $m, 2) > 0 ? $p : $m)],
            'created_at' => $group->created_at, 'updated_at' => $group->updated_at,
            'variants' => $variants->all(),
        ];
    }

    /** Sort key: the variant's value positions in option order (unknown values last). */
    private static function position(array $options, array $values): string
    {
        $parts = [];
        foreach ($options as $option) {
            $value = self::valueOf($values, $option['name']);
            $index = $value === null ? false : array_search(self::lower($value), array_map(fn ($v) => self::lower($v), $option['values']), true);
            $parts[] = str_pad((string) ($index === false ? 99 : $index), 3, '0', STR_PAD_LEFT);
        }

        return implode('.', $parts);
    }

    private static function valueOf(array $values, string $option): ?string
    {
        foreach ($values as $name => $value) {
            if (self::lower((string) $name) === self::lower($option)) {
                return (string) $value;
            }
        }

        return null;
    }

    private static function nullable(mixed $value): ?string
    {
        $value = self::clean($value ?? '');

        return $value === '' ? null : $value;
    }

    /** @return array{0: ?int, 1: ?string} category id and public id */
    private function category(TenantContext $c, ?string $uuid): array
    {
        if (empty($uuid)) {
            return [null, null];
        }
        $id = DB::table('product_categories')->where('tenant_id', $c->tenant->id)->where('public_id', $uuid)->value('id');
        abort_unless($id, 404, 'Category not found.');

        return [(int) $id, $uuid];
    }

    /**
     * Resolves the requested combinations and rejects duplicates (within the request and against
     * the group's existing variants, archived ones included).
     *
     * @param  array<string, object>  $existing  variant_key => {active}
     * @return array<int, array{0: int, 1: array<string, string>, 2: string}>
     */
    private function combinations(array $options, array $variants, string $list, array $existing): array
    {
        $out = [];
        $seen = [];
        foreach (array_values($variants) as $i => $variant) {
            $values = self::resolve($options, $variant['values'], "$list.$i.values");
            $key = self::key($values);
            if (isset($seen[$key])) {
                Decimal::fail("$list.$i.values", 'This combination is listed twice.');
            }
            if (isset($existing[$key])) {
                Decimal::fail("$list.$i.values", $existing[$key]->active ? 'This combination already exists.' : 'This combination exists but is archived. Reactivate that product instead.');
            }
            $seen[$key] = true;
            $out[] = [$i, $values, $key];
        }

        return $out;
    }

    /** Defaults for new variants added later: the sent defaults over the first active (else first) existing variant. */
    private function templateDefaults(Collection $variants, array $sent): array
    {
        $t = $variants->firstWhere('active', true) ?? $variants->first();
        $base = $t ? [
            'type' => $t->type, 'unit' => $t->unit, 'cost_price' => bcadd((string) $t->cost_price, '0', 4), 'selling_price' => bcadd((string) $t->selling_price, '0', 2),
            'wholesale_price' => $t->wholesale_price === null ? null : bcadd((string) $t->wholesale_price, '0', 2), 'tax_rate' => bcadd((string) $t->tax_rate, '0', 4),
            'tax_inclusive' => (bool) $t->tax_inclusive, 'reorder_level' => bcadd((string) $t->reorder_level, '0', 3), 'serial_tracking' => $t->serial_tracking ?? 'none',
            'warranty_months' => $t->warranty_months === null ? null : (int) $t->warranty_months, 'warranty_note' => $t->warranty_note, 'track_expiry' => (bool) $t->track_expiry,
        ] : [];
        $defaults = array_replace($base, $sent);
        foreach (['unit', 'cost_price', 'selling_price', 'tax_rate', 'tax_inclusive', 'reorder_level'] as $field) {
            if (! array_key_exists($field, $defaults)) {
                Decimal::fail("defaults.$field", 'This default is required for new variants.');
            }
        }

        return $defaults;
    }

    /** Decimal scales of the price fields, as ProductController::save parses them. */
    private const SCALES = ['cost_price' => 4, 'selling_price' => 2, 'wholesale_price' => 2, 'tax_rate' => 4, 'reorder_level' => 3];

    /** Checks decimals up front so errors name the variant row or default (save reports a generic `decimal` key). */
    private static function checkDecimals(array $data, string $prefix): void
    {
        foreach (self::SCALES as $field => $scale) {
            if (array_key_exists($field, $data) && $data[$field] !== null && $data[$field] !== '') {
                try {
                    Decimal::input($data[$field], $scale);
                } catch (ValidationException) {
                    Decimal::fail($prefix.$field, 'Use a decimal string with at most '.$scale.' decimal places.');
                }
            }
        }
    }

    /** @return string[] public ids of the created variant products */
    private function createVariants(TenantContext $c, object $group, ?string $categoryUuid, array $combos, array $variants, array $defaults, string $list): array
    {
        $variants = array_values($variants);
        self::checkDecimals($defaults, 'defaults.');
        foreach ($combos as [$i]) {
            self::checkDecimals($variants[$i], "$list.$i.");
        }
        $created = [];
        $skus = [];
        foreach ($combos as [$i, $values, $key]) {
            $v = $variants[$i];
            $name = self::variantName($group->name, $values);
            if (mb_strlen($name) > self::NAME_MAX) {
                Decimal::fail("$list.$i.values", 'The variant name "'.Str::limit($name, 60).'" is longer than '.self::NAME_MAX.' characters. Use a shorter group name or values.');
            }
            $sku = trim((string) ($v['sku'] ?? ''));
            if ($sku === '') {
                $sku = $this->suggestSku($c->tenant->id, $group->name, $values, $skus);
            }
            $skus[] = $sku;
            $barcode = trim((string) ($v['barcode'] ?? ''));
            $pick = fn (string $field, mixed $fallback = null) => array_key_exists($field, $v) && $v[$field] !== null && $v[$field] !== '' ? $v[$field] : ($defaults[$field] ?? $fallback);
            $body = [
                'name' => $name, 'sku' => $sku, 'alternate_name' => null, 'brand' => $group->brand, 'category' => $categoryUuid, 'description' => null,
                'type' => $defaults['type'] ?? 'standard', 'unit' => $defaults['unit'],
                'cost_price' => (string) $pick('cost_price'), 'selling_price' => (string) $pick('selling_price'), 'wholesale_price' => $pick('wholesale_price'),
                'tax_rate' => (string) $defaults['tax_rate'], 'tax_inclusive' => filter_var($defaults['tax_inclusive'], FILTER_VALIDATE_BOOLEAN), 'reorder_level' => (string) $defaults['reorder_level'],
                'active' => true, 'serial_tracking' => $defaults['serial_tracking'] ?? 'none', 'warranty_months' => $defaults['warranty_months'] ?? null,
                'warranty_note' => $defaults['warranty_note'] ?? null, 'track_expiry' => filter_var($defaults['track_expiry'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'barcodes' => $barcode === '' ? [] : [['barcode' => $barcode, 'quantity' => '1']],
            ];
            $own = array_filter(self::VARIANT_OVERRIDES, fn ($f) => $f === 'sku' ? $sku !== '' : array_key_exists($f, $v) && $v[$f] !== null && $v[$f] !== '');
            $uuid = $this->saveProduct($c, $body, $list, $i, $own);
            DB::table('products')->where('tenant_id', $c->tenant->id)->where('public_id', $uuid)
                ->update(['group_id' => $group->id, 'variant_values' => self::encode($values), 'variant_key' => $key]);
            $created[] = $uuid;
        }

        return $created;
    }

    /** Creates one variant through ProductController::save; its errors are re-keyed to the variant row or defaults. */
    private function saveProduct(TenantContext $c, array $body, string $list, int $i, array $own): string
    {
        $request = Request::create('/product-groups', 'POST', $body);
        $request->setUserResolver(fn () => $c->user);
        try {
            $response = app(ProductController::class)->save($request, $c);
        } catch (ValidationException $e) {
            $errors = [];
            foreach ($e->errors() as $field => $messages) {
                $root = explode('.', $field)[0];
                $target = match (true) {
                    $root === 'name' => "$list.$i.values",
                    $root === 'barcodes' => "$list.$i.barcode",
                    $root === 'sku' || in_array($root, $own, true) => "$list.$i.$root",
                    default => "defaults.$root",
                };
                $errors[$target] = array_merge($errors[$target] ?? [], $messages);
            }
            throw ValidationException::withMessages($errors);
        }

        return $response->getData()->public_id;
    }

    /**
     * SKU for a variant sent without one: "<GROUP>-<V1>-<V2>", e.g. "SAMGALA15-BLC-128", made unique
     * in the business with a numeric suffix.
     */
    public function suggestSku(int $tenantId, string $group, array $values, array $taken = []): string
    {
        $base = '';
        foreach (preg_split('/\s+/u', strtoupper($group)) as $word) {
            $base .= substr(preg_replace('/[^A-Z0-9]/', '', $word), 0, 3);
        }
        $base = substr($base, 0, 12) ?: 'ITEM';
        $parts = [$base];
        foreach ($values as $value) {
            $parts[] = self::token($value);
        }
        $sku = substr(implode('-', array_filter($parts, fn ($p) => $p !== '')), 0, 72);
        $candidate = $sku;
        for ($n = 2; in_array($candidate, $taken, true) || DB::table('products')->where('tenant_id', $tenantId)->where('sku', $candidate)->exists(); $n++) {
            $candidate = $sku.'-'.$n;
        }

        return $candidate;
    }

    /** "Black" -> "BLC", "Midnight Blue" -> "MB", "128GB" -> "128", "1TB" -> "1TB". */
    private static function token(string $value): string
    {
        $upper = strtoupper($value);
        if (preg_match('/^(\d+)\s*GB$/', $upper, $m)) {
            return $m[1];
        }
        $words = array_values(array_filter(array_map(fn ($w) => preg_replace('/[^A-Z0-9]/', '', $w), preg_split('/\s+/', $upper))));
        if (! $words) {
            return '';
        }
        if (count($words) > 1) {
            return substr(implode('', array_map(fn ($w) => $w[0], $words)), 0, 4);
        }
        $word = $words[0];
        if (strlen($word) <= 3 || ctype_digit($word[0])) {
            return substr($word, 0, 6);
        }
        $picked = [0];
        for ($k = 1; $k < strlen($word) && count($picked) < 3; $k++) {
            if (! str_contains('AEIOU', $word[$k])) {
                $picked[] = $k;
            }
        }
        for ($k = 1; $k < strlen($word) && count($picked) < 3; $k++) {
            if (! in_array($k, $picked, true)) {
                $picked[] = $k;
            }
        }
        sort($picked);

        return implode('', array_map(fn ($k) => $word[$k], $picked));
    }
}
