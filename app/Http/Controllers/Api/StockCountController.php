<?php

namespace App\Http\Controllers\Api;

use App\Domain\Operations\Decimal;
use App\Domain\Operations\OperationScope;
use App\Domain\Operations\StockCountService;
use App\Http\Controllers\Controller;
use App\Services\Entitlements;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Stock counts (physical inventory count). Staff with Count stock enter counted quantities;
 * a manager with Adjust inventory starts, completes or cancels the count. Gated by the
 * existing inventory module.
 */
class StockCountController extends Controller
{
    public function __construct(private StockCountService $counts) {}

    private function readable(TenantContext $c, string $uuid): object
    {
        $count = $this->counts->find($c, $uuid);
        abort_unless($this->counts->canRead($c, $count->branch_id), 403, 'You do not have permission for this action.');
        app(Entitlements::class)->authorize($c->tenant->id, 'inventory');

        return $count;
    }

    private function managed(TenantContext $c, string $uuid): object
    {
        $count = $this->counts->find($c, $uuid);
        $c->authorize('inventory.adjust', $count->branch_id);
        app(Entitlements::class)->authorize($c->tenant->id, 'inventory');

        return $count;
    }

    public function index(Request $r, TenantContext $c, OperationScope $scope)
    {
        $d = $r->validate(['branch' => 'required|uuid', 'warehouse' => 'nullable|uuid', 'status' => 'nullable|in:in_progress,completed,cancelled', 'page' => 'sometimes|integer|min:1']);
        $b = DB::table('branches')->where('tenant_id', $c->tenant->id)->where('public_id', $d['branch'])->whereNull('deleted_at')->first();
        abort_unless($b, 404, 'Branch not found.');
        abort_unless($this->counts->canRead($c, $b->id), 403, 'You do not have permission for this action.');
        app(Entitlements::class)->authorize($c->tenant->id, 'inventory');
        $q = DB::table('stock_counts')->where('tenant_id', $c->tenant->id)->where('branch_id', $b->id);
        if (! empty($d['warehouse'])) {
            $q->where('warehouse_id', $scope->warehouse($d['warehouse'], $b->id)->id);
        }
        if (! empty($d['status'])) {
            $q->where('status', $d['status']);
        }
        $page = $q->orderByDesc('id')->paginate(25);
        $rows = collect($page->items());
        $refs = $this->counts->refs($c, $rows);
        $progress = $this->counts->progress($rows->pluck('id')->all());
        $page->setCollection($rows->map(fn ($count) => $this->counts->listItem($count, $refs, $progress)));

        return $page;
    }

    public function store(Request $r, TenantContext $c, OperationScope $scope)
    {
        $d = $r->validate([
            'branch' => 'required|uuid', 'warehouse' => 'required|uuid', 'scope' => 'required|in:all,category,products',
            // Fields of the other scopes are ignored (a form may send an empty products list with scope "all").
            'category' => 'exclude_unless:scope,category|required|uuid',
            'products' => 'exclude_unless:scope,products|required|array|min:1|max:5000', 'products.*' => 'exclude_unless:scope,products|uuid',
            'blind' => 'sometimes|boolean', 'note' => 'nullable|string|max:1000', 'idempotency_key' => 'required|uuid',
        ], ['category.required' => 'Choose the category to count.', 'products.required' => 'Choose at least one product to count.', 'products.min' => 'Choose at least one product to count.']);
        $b = $scope->branch($d['branch'], 'inventory.adjust');
        $w = $scope->warehouse($d['warehouse'], $b->id);
        app(Entitlements::class)->authorize($c->tenant->id, 'inventory');
        if ($d['scope'] === 'products') {
            // Checked here rather than with `distinct`, which is quadratic on 5000 items.
            if (count(array_unique($d['products'])) !== count($d['products'])) {
                Decimal::fail('products', 'Each product can appear only once.');
            }
        } else {
            unset($d['products']);
        }
        if ($d['scope'] !== 'category') {
            unset($d['category']);
        }
        $d['blind'] = (bool) ($d['blind'] ?? false);
        [$count, $replayed] = $this->counts->start($c, $b, $w, $d);
        $detail = $this->counts->detail($c, $count);

        return $replayed ? response()->json($detail + ['replayed' => true]) : response()->json($detail, 201);
    }

    public function show(string $count, TenantContext $c)
    {
        return $this->counts->detail($c, $this->readable($c, $count));
    }

    public function lines(Request $r, string $count, TenantContext $c)
    {
        $d = $r->validate(['filter' => 'nullable|in:all,counted,uncounted,variance', 'search' => 'nullable|string|max:120', 'category' => 'nullable|uuid', 'page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|min:1|max:500']);
        $sc = $this->readable($c, $count);
        $can = $this->counts->abilities($c, $sc);
        $filter = $d['filter'] ?? 'all';
        abort_if($filter === 'variance' && ! $can['see_expected'], 403, 'Differences are hidden on a blind count.');
        $q = $this->counts->lineQuery($c, $sc);
        if ($filter === 'counted') {
            $q->whereNotNull('l.counted_quantity');
        } elseif ($filter === 'uncounted') {
            $q->whereNull('l.counted_quantity');
        } elseif ($filter === 'variance') {
            $q->whereNotNull('l.counted_quantity');
            $sc->status === 'completed'
                ? $q->whereNotNull('l.applied_at')->where('l.variance_quantity', '<>', 0)
                : $q->whereColumn('l.counted_quantity', '<>', 'l.expected_quantity');
        }
        if (! empty($d['search'])) {
            $term = '%'.addcslashes($d['search'], '%_\\').'%';
            $q->where(fn ($s) => $s->where('p.name', 'like', $term)->orWhere('p.sku', 'like', $term)
                ->orWhereExists(fn ($e) => $e->from('product_barcodes as sb')->whereColumn('sb.product_id', 'p.id')->whereColumn('sb.tenant_id', 'p.tenant_id')->where('sb.barcode', 'like', $term)));
        }
        if (! empty($d['category'])) {
            $category = DB::table('product_categories')->where('tenant_id', $c->tenant->id)->where('public_id', $d['category'])->value('id');
            abort_unless($category, 404, 'Category not found.');
            $q->whereIn('p.category_id', $this->counts->categoryIds($c->tenant->id, $category));
        }
        $page = $q->orderBy('p.name')->orderBy('l.id')->paginate($d['per_page'] ?? 100);
        $page->setCollection(collect($page->items())->map(fn ($row) => $this->counts->line($row, $sc, $can)));

        return $page;
    }

    public function lookup(Request $r, string $count, TenantContext $c)
    {
        $d = $r->validate(['code' => 'required|string|max:100']);

        return $this->counts->lookup($c, $this->readable($c, $count), $d['code']);
    }

    public function saveLines(Request $r, string $count, TenantContext $c)
    {
        $d = $r->validate([
            'lines' => 'required|array|min:1|max:500', 'lines.*' => 'required|array:product,counted_quantity,note',
            'lines.*.product' => 'required|uuid|distinct', 'lines.*.counted_quantity' => ['present', 'nullable', 'string', 'regex:/^\d{1,10}(?:\.\d{1,3})?$/'],
            'lines.*.note' => 'sometimes|nullable|string|max:255',
        ], ['lines.*.counted_quantity.regex' => 'Counted quantity must be zero or more with at most 3 decimal places.', 'lines.*.product.distinct' => 'Each product can appear only once.']);
        $sc = $this->counts->find($c, $count);
        abort_unless($this->counts->canRead($c, $sc->branch_id), 403, 'You do not have permission for this action.');
        app(Entitlements::class)->authorize($c->tenant->id, 'inventory');

        return $this->counts->saveLines($c, $count, $d['lines']);
    }

    public function complete(Request $r, string $count, TenantContext $c)
    {
        $d = $r->validate(['idempotency_key' => 'required|uuid', 'note' => 'nullable|string|max:1000']);
        [$sc, $replayed] = $this->counts->complete($c, $this->managed($c, $count), $d);
        $detail = $this->counts->detail($c, $sc);

        return $replayed ? $detail + ['replayed' => true] : $detail;
    }

    public function cancel(Request $r, string $count, TenantContext $c)
    {
        $d = $r->validate(['reason' => 'required|string|min:3|max:500']);

        return $this->counts->detail($c, $this->counts->cancel($c, $this->managed($c, $count), $d['reason']));
    }
}
