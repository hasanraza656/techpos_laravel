<?php

namespace App\Http\Controllers\Api;

use App\Domain\Operations\Decimal;
use App\Domain\Operations\SupplierLedger;
use App\Http\Controllers\Controller;
use App\Services\Entitlements;
use App\Support\Audit;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SupplierController extends Controller
{
    private const MONEY = '/^\d{1,10}(?:\.\d{1,2})?$/';

    private const SIGNED_MONEY = '/^-?\d{1,10}(?:\.\d{1,2})?$/';

    /** Anyone who needs to pick a supplier may list them. */
    public const PICKERS = ['suppliers.view', 'suppliers.manage', 'purchases.create', 'purchases.receive', 'purchases.pay'];

    public static function row(object $s): array
    {
        return ['public_id' => $s->public_id, 'name' => $s->name, 'phone' => $s->phone, 'email' => $s->email, 'address' => $s->address, 'notes' => $s->notes, 'balance' => SupplierLedger::money($s->balance)];
    }

    private function authorizeAny(TenantContext $c, array $permissions): void
    {
        foreach ($permissions as $permission) {
            if ($c->allowsInAnyBranch($permission)) {
                return;
            }
        }
        abort(403, 'You do not have permission for this action.');
    }

    public function index(Request $r, TenantContext $c)
    {
        $d = $r->validate(['q' => 'nullable|string|max:150', 'page' => 'sometimes|integer|min:1']);
        $this->authorizeAny($c, self::PICKERS);
        app(Entitlements::class)->authorize($c->tenant->id, 'suppliers');
        $q = DB::table('suppliers')->where('tenant_id', $c->tenant->id)->whereNull('deleted_at');
        if (! empty($d['q'])) {
            $term = addcslashes($d['q'], '%_\\');
            $q->where(fn ($s) => $s->where('name', 'like', "%$term%")->orWhere('phone', 'like', "%$term%")->orWhere('email', 'like', "%$term%"));
        }
        $page = $q->orderBy('name')->orderBy('id')->select('public_id', 'name', 'phone', 'email', 'address', 'notes', 'balance')->paginate(50);
        $page->setCollection($page->getCollection()->map(fn ($row) => self::row($row)));

        return $page;
    }

    public function save(Request $r, TenantContext $c, ?string $supplier = null)
    {
        $d = $r->validate(['name' => 'required|string|max:150', 'phone' => 'nullable|string|max:40', 'email' => ['nullable', 'email', 'max:254', 'not_regex:/[\r\n]/'], 'address' => 'nullable|string|max:255', 'notes' => 'nullable|string|max:3000']);
        // Suppliers are tenant-wide shared records, so writes need a tenant-wide grant.
        $c->authorize('suppliers.manage');
        app(Entitlements::class)->authorize($c->tenant->id, 'suppliers');

        return DB::transaction(function () use ($d, $c, $supplier) {
            DB::table('tenants')->where('id', $c->tenant->id)->lockForUpdate()->first();
            $old = $supplier ? DB::table('suppliers')->where('tenant_id', $c->tenant->id)->where('public_id', $supplier)->whereNull('deleted_at')->first() : null;
            if ($supplier) {
                abort_unless($old, 404, 'Supplier not found.');
            }
            if (! empty($d['phone']) && DB::table('suppliers')->where('tenant_id', $c->tenant->id)->whereNull('deleted_at')->where('phone', $d['phone'])->when($old, fn ($q) => $q->where('id', '!=', $old->id))->exists()) {
                Decimal::fail('phone', 'A supplier with this phone already exists.');
            }
            // The balance is ledger-owned and never accepted here.
            $row = ['name' => $d['name'], 'phone' => $d['phone'] ?? null, 'email' => $d['email'] ?? null, 'address' => $d['address'] ?? null, 'notes' => $d['notes'] ?? null, 'updated_at' => now()];
            if ($old) {
                $id = $old->id;
                DB::table('suppliers')->where('id', $id)->update($row);
            } else {
                $row += ['tenant_id' => $c->tenant->id, 'public_id' => (string) Str::uuid(), 'created_at' => now()];
                $id = DB::table('suppliers')->insertGetId($row);
            }
            $saved = DB::table('suppliers')->find($id);
            Audit::record('supplier.saved', $c->tenant->id, $saved->public_id);

            return response()->json(self::row($saved), $old ? 200 : 201);
        }, 3);
    }

    public function ledger(Request $r, string $supplier, TenantContext $c, SupplierLedger $ledger)
    {
        $d = $r->validate(['from' => 'sometimes|date_format:Y-m-d', 'to' => 'sometimes|date_format:Y-m-d', 'page' => 'sometimes|integer|min:1']);

        return $ledger->statement($c, $supplier, $d);
    }

    public function payment(Request $r, string $supplier, TenantContext $c, SupplierLedger $ledger)
    {
        $d = $r->validate([
            // A branch is needed for cash (to find the drawer); back-office bank/card payments may omit it.
            'branch' => 'required_if:method,cash|required_with:shift|nullable|uuid', 'shift' => 'nullable|uuid', 'method' => 'required|in:cash,bank_transfer,external_card',
            'amount' => ['required', 'string', 'regex:'.self::MONEY], 'reference' => 'nullable|string|min:4|max:120', 'note' => 'nullable|string|max:500', 'idempotency_key' => 'required|uuid',
        ], ['amount.regex' => 'Amount must be a positive amount with at most 2 decimal places.', 'reference.min' => 'The reference must be at least 4 characters.', 'branch.required_if' => 'Choose the branch whose drawer pays this cash.']);

        return response()->json($ledger->collect($c, $supplier, $d), 201);
    }

    public function adjustment(Request $r, string $supplier, TenantContext $c, SupplierLedger $ledger)
    {
        $d = $r->validate([
            'type' => 'required|in:opening_balance,adjustment', 'amount' => ['required', 'string', 'regex:'.self::SIGNED_MONEY],
            'note' => 'required_if:type,adjustment|nullable|string|min:5|max:500', 'idempotency_key' => 'required|uuid',
        ], ['amount.regex' => 'Amount must be a decimal with at most 2 decimal places.', 'note.required_if' => 'Explain the adjustment in a note.', 'note.min' => 'The note must be at least 5 characters.']);

        return response()->json($ledger->adjust($c, $supplier, $d), 201);
    }

    /** Last unit cost paid to this supplier for a product, to prefill purchase order and receipt lines. */
    public function productCosts(Request $r, string $supplier, TenantContext $c, SupplierLedger $ledger)
    {
        $d = $r->validate(['product' => 'required|uuid']);
        $this->authorizeAny($c, ['purchases.create', 'purchases.receive']);
        app(Entitlements::class)->authorize($c->tenant->id, 'suppliers');
        $s = $ledger->find($c, $supplier);
        $product = DB::table('products')->where('tenant_id', $c->tenant->id)->where('public_id', $d['product'])->value('id');
        abort_unless($product, 404, 'Product not found.');
        $last = DB::table('goods_receipt_lines as l')->join('goods_receipts as g', 'g.id', '=', 'l.goods_receipt_id')
            ->where('l.tenant_id', $c->tenant->id)->where('g.tenant_id', $c->tenant->id)->where('g.supplier_id', $s->id)->where('l.product_id', $product)
            ->orderByDesc('g.id')->orderByDesc('l.id')->first(['l.unit_cost', 'g.created_at']);

        return [
            'last_unit_cost' => $last ? bcadd((string) $last->unit_cost, '0', 4) : null,
            'last_received_at' => $last ? Carbon::parse($last->created_at, 'UTC')->toIso8601String() : null,
        ];
    }
}
