<?php

namespace App\Domain\Operations;

use App\Services\Entitlements;
use App\Support\Audit;
use App\Support\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Owns every supplier_ledger write (what we owe suppliers). The mirror image of CustomerCredit:
 * positive amounts increase the payable (a goods receipt, an opening balance), negative amounts
 * reduce it (a payment). Callers run inside a transaction; the supplier row is locked before its
 * cached balance is read, so balance_after is always the running sum of the ledger.
 * Suppliers have no credit limit: nothing blocks how much is owed.
 */
final class SupplierLedger
{
    public const PERMISSIONS = [
        'suppliers.view' => ['View suppliers', 'Read the supplier directory and pick a supplier on purchase orders and goods receipts.'],
        'suppliers.manage' => ['Manage suppliers', 'Create and edit supplier records.'],
        'purchases.pay' => ['Pay suppliers', 'View supplier statements and record supplier payments, opening balances and adjustments.'],
        'purchases.create' => ['Create purchase orders', 'Create, edit, place and cancel purchase orders.'],
        'purchases.receive' => ['Receive goods', 'Record goods receipts that add stock and supplier payables.'],
    ];

    private const MAX = '999999999999.99';

    public static function hash(array $payload): string
    {
        return CustomerCredit::hash($payload);
    }

    public static function money(mixed $value): string
    {
        return bcadd((string) $value, '0', 2);
    }

    public function lock(int $tenantId, int $supplierId): object
    {
        $supplier = DB::table('suppliers')->where('tenant_id', $tenantId)->where('id', $supplierId)->lockForUpdate()->first();
        abort_unless($supplier, 404, 'Supplier not found.');

        return $supplier;
    }

    /** Archived suppliers keep their ledger: statements, payments and corrections still work. */
    public function find(TenantContext $c, string $uuid): object
    {
        $supplier = DB::table('suppliers')->where('tenant_id', $c->tenant->id)->where('public_id', $uuid)->first();
        abort_unless($supplier, 404, 'Supplier not found.');

        return $supplier;
    }

    /** Appends one entry to the locked supplier's ledger and refreshes the cached balance. */
    public function append(TenantContext $c, object $supplier, string $type, string $amount, string $key, string $hash, array $extra = []): object
    {
        $after = bcadd(self::money($supplier->balance), $amount, 2);
        if (bccomp($after, '0', 2) < 0) {
            Decimal::fail('amount', 'The supplier balance cannot become negative.');
        }
        if (bccomp($after, self::MAX, 2) > 0) {
            Decimal::fail('amount', 'Supplier balance exceeds the supported limit.');
        }
        $row = array_merge(['branch_id' => null, 'shift_id' => null, 'method' => null, 'reference' => null, 'goods_receipt_id' => null, 'note' => null], $extra, [
            'tenant_id' => $c->tenant->id, 'public_id' => (string) Str::uuid(), 'supplier_id' => $supplier->id, 'type' => $type, 'amount' => $amount,
            'balance_after' => $after, 'actor_id' => $c->user->id, 'idempotency_key' => $key, 'payload_hash' => $hash, 'created_at' => now(),
        ]);
        $id = DB::table('supplier_ledger')->insertGetId($row);
        DB::table('suppliers')->where('id', $supplier->id)->update(['balance' => $after]);
        $supplier->balance = $after;

        return DB::table('supplier_ledger')->find($id);
    }

    /** Previous entry for a key: null when unused, the row on an exact retry, 409 on conflicting reuse. */
    private function replay(TenantContext $c, string $key, string $hash): ?object
    {
        $old = DB::table('supplier_ledger')->where('tenant_id', $c->tenant->id)->where('idempotency_key', $key)->first();
        if ($old) {
            abort_unless(hash_equals($old->payload_hash, $hash) && (int) $old->actor_id === $c->user->id, 409, 'Idempotency key is bound to a different supplier ledger entry.');
        }

        return $old;
    }

    /** Runs a ledger write; a concurrent insert of the same key is resolved as a replay or 409. */
    private function once(TenantContext $c, string $key, string $hash, callable $write, callable $present): array
    {
        try {
            return DB::transaction($write, 3);
        } catch (QueryException $e) {
            $old = $this->replay($c, $key, $hash);
            if ($old) {
                return $present($old);
            }
            throw $e;
        }
    }

    /** Validates an open shift the actor may pay cash from. */
    public static function assertOwnOpenShift(TenantContext $c, object $shift): void
    {
        if ($shift->closed_at) {
            Decimal::fail('shift', 'This shift is closed.');
        }
        abort_unless($shift->user_id === $c->user->id, 403, 'Payments must use your own assigned shift.');
    }

    /** Records a payment made to a supplier. Cash comes out of the actor's own open shift drawer. */
    public function collect(TenantContext $c, string $uuid, array $d): array
    {
        $branch = null;
        if (! empty($d['branch'])) {
            $branch = app(OperationScope::class)->branch($d['branch'], 'purchases.pay');
        } else {
            abort_unless($c->allowsInAnyBranch('purchases.pay'), 403, 'You do not have permission for this action.');
        }
        app(Entitlements::class)->authorize($c->tenant->id, 'suppliers');
        $supplier = $this->find($c, $uuid);
        $payload = $d;
        unset($payload['idempotency_key']);
        $hash = self::hash(['kind' => 'payment', 'supplier' => $supplier->public_id, 'payload' => $payload]);
        $key = $d['idempotency_key'];

        return $this->once($c, $key, $hash, function () use ($c, $d, $branch, $supplier, $hash, $key) {
            $shift = null;
            if (! empty($d['shift'])) {
                // Shift is locked before the supplier, the same order sales and customer payments use.
                $shift = DB::table('register_shifts')->where('tenant_id', $c->tenant->id)->where('branch_id', $branch->id)->where('public_id', $d['shift'])->lockForUpdate()->first();
                abort_unless($shift, 404, 'Shift not found.');
            }
            $supplier = $this->lock($c->tenant->id, $supplier->id);
            if ($old = $this->replay($c, $key, $hash)) {
                return $this->paymentDocument($c, $old);
            }
            if ($d['method'] === 'cash') {
                if (! $shift) {
                    Decimal::fail('shift', 'Open your shift to pay cash; it comes out of that drawer.');
                }
            } elseif (empty($d['reference'])) {
                Decimal::fail('reference', 'Bank and card payments need a reference.');
            }
            if ($shift) {
                self::assertOwnOpenShift($c, $shift);
            }
            $amount = Decimal::input($d['amount']);
            if (bccomp($amount, '0', 2) <= 0) {
                Decimal::fail('amount', 'Payment amount must be positive.');
            }
            $balance = self::money($supplier->balance);
            if (bccomp($amount, $balance, 2) > 0) {
                Decimal::fail('amount', "Payment cannot exceed the supplier's balance of $balance.");
            }
            $row = $this->append($c, $supplier, 'payment', bcsub('0', $amount, 2), $key, $hash, [
                'branch_id' => $branch?->id, 'shift_id' => $shift?->id, 'method' => $d['method'], 'reference' => $d['reference'] ?? null, 'note' => $d['note'] ?? null,
            ]);
            Audit::record('supplier.payment_made', $c->tenant->id, $row->public_id, ['supplier' => $supplier->public_id, 'amount' => $amount, 'method' => $d['method'], 'branch' => $branch?->public_id]);

            return $this->paymentDocument($c, $row);
        }, fn ($old) => $this->paymentDocument($c, $old));
    }

    public function paymentDocument(TenantContext $c, object $row): array
    {
        abort_unless($row->type === 'payment', 409, 'Idempotency key is bound to a different supplier ledger entry.');
        $supplier = DB::table('suppliers')->where('tenant_id', $c->tenant->id)->where('id', $row->supplier_id)->first(['public_id', 'name', 'phone']);
        $after = self::money($row->balance_after);
        $amount = bcsub('0', self::money($row->amount), 2);
        $created = Carbon::parse($row->created_at, 'UTC');

        return ['payment' => [
            'public_id' => $row->public_id, 'amount' => $amount, 'method' => $row->method, 'reference' => $row->reference, 'note' => $row->note,
            'created_at' => $created->toIso8601String(), 'balance_before' => bcadd($after, $amount, 2), 'balance_after' => $after,
            'supplier' => ['public_id' => $supplier->public_id, 'name' => $supplier->name, 'phone' => $supplier->phone],
            'branch' => $row->branch_id ? DB::table('branches')->where('id', $row->branch_id)->value('name') : null,
            // Date part follows the business day (tenant timezone), like sale receipts.
            'number' => 'TP-SPAY-'.$created->copy()->setTimezone($c->tenant->timezone ?: 'UTC')->format('ymd').'-'.strtoupper(str_replace('-', '', $row->public_id)),
        ]];
    }

    public function adjust(TenantContext $c, string $uuid, array $d): array
    {
        abort_unless($c->allowsInAnyBranch('purchases.pay'), 403, 'You do not have permission for this action.');
        app(Entitlements::class)->authorize($c->tenant->id, 'suppliers');
        $supplier = $this->find($c, $uuid);
        $payload = $d;
        unset($payload['idempotency_key']);
        $hash = self::hash(['kind' => 'adjustment', 'supplier' => $supplier->public_id, 'payload' => $payload]);
        $key = $d['idempotency_key'];
        $present = fn ($row) => ['entry' => $this->entries($c, collect([$row]))[0], 'balance' => self::money($row->balance_after)];

        return $this->once($c, $key, $hash, function () use ($c, $d, $supplier, $hash, $key, $present) {
            $supplier = $this->lock($c->tenant->id, $supplier->id);
            if ($old = $this->replay($c, $key, $hash)) {
                return $present($old);
            }
            $note = isset($d['note']) ? trim($d['note']) : null;
            $amount = Decimal::input($d['amount'], 2, true);
            if ($d['type'] === 'opening_balance') {
                if (bccomp($amount, '0', 2) <= 0) {
                    Decimal::fail('amount', 'Opening balance must be positive.');
                }
                if (DB::table('supplier_ledger')->where('tenant_id', $c->tenant->id)->where('supplier_id', $supplier->id)->exists()) {
                    Decimal::fail('type', 'An opening balance can only be recorded before any other supplier ledger entry.');
                }
            } else {
                if (bccomp($amount, '0', 2) === 0) {
                    Decimal::fail('amount', 'Adjustment amount must not be zero.');
                }
                if ($note === null || mb_strlen($note) < 5) {
                    Decimal::fail('note', 'Explain the adjustment in at least 5 characters.');
                }
                if (bccomp(bcadd(self::money($supplier->balance), $amount, 2), '0', 2) < 0) {
                    Decimal::fail('amount', 'This adjustment would make the balance negative. Current balance: '.self::money($supplier->balance).'.');
                }
            }
            $row = $this->append($c, $supplier, $d['type'], $amount, $key, $hash, ['note' => $note === '' ? null : $note]);
            Audit::record('supplier.ledger_'.$d['type'], $c->tenant->id, $row->public_id, ['supplier' => $supplier->public_id, 'amount' => $amount]);

            return $present($row);
        }, $present);
    }

    /**
     * Records a goods receipt's payable on the locked supplier: a purchase entry (+total) and, when
     * the receipt carried an immediate payment, a payment entry (-amount). Runs inside the goods
     * receipt transaction, so both rows commit or roll back with the stock movements.
     *
     * @param  array{method:string,amount:string,reference:?string,shift:?object,branch_id:int}|null  $payment
     * @return array{0:object,1:?object} purchase and payment ledger rows
     */
    public function purchase(TenantContext $c, object $supplier, object $receipt, string $total, ?array $payment, string $key, string $hash): array
    {
        $purchase = $this->append($c, $supplier, 'purchase', $total, $key, $hash, [
            'branch_id' => $receipt->branch_id, 'goods_receipt_id' => $receipt->id, 'reference' => $receipt->supplier_invoice_reference, 'note' => 'Goods receipt '.$receipt->number,
        ]);
        $paid = null;
        if ($payment !== null) {
            $balance = self::money($supplier->balance);
            if (bccomp($payment['amount'], $balance, 2) > 0) {
                Decimal::fail('payment.amount', "Payment cannot exceed the supplier's balance of $balance.");
            }
            // Its own key, derived from the receipt key, so the pair stays unique per tenant.
            $paid = $this->append($c, $supplier, 'payment', bcsub('0', $payment['amount'], 2), self::derivedKey($key, 'payment'), $hash, [
                'branch_id' => $receipt->branch_id, 'shift_id' => $payment['shift']?->id, 'method' => $payment['method'], 'reference' => $payment['reference'],
                'goods_receipt_id' => $receipt->id, 'note' => 'Paid on goods receipt '.$receipt->number,
            ]);
        }

        return [$purchase, $paid];
    }

    /** Deterministic UUID-shaped key for a secondary row of one idempotent request. */
    public static function derivedKey(string $key, string $purpose): string
    {
        $h = substr(hash('sha256', $key.'|'.$purpose), 0, 32);
        $h[12] = '5';
        $h[16] = dechex((hexdec($h[16]) & 0x3) | 0x8);

        return substr($h, 0, 8).'-'.substr($h, 8, 4).'-'.substr($h, 12, 4).'-'.substr($h, 16, 4).'-'.substr($h, 20, 12);
    }

    public function statement(TenantContext $c, string $uuid, array $d): array
    {
        abort_unless($c->allowsInAnyBranch('purchases.pay'), 403, 'You do not have permission for this action.');
        app(Entitlements::class)->authorize($c->tenant->id, 'suppliers');
        $supplier = $this->find($c, $uuid);
        $tz = $c->tenant->timezone ?: 'UTC';
        $to = isset($d['to']) ? CarbonImmutable::parse($d['to'], $tz)->startOfDay() : CarbonImmutable::now($tz)->startOfDay();
        $from = isset($d['from']) ? CarbonImmutable::parse($d['from'], $tz)->startOfDay() : $to->subDays(29);
        if ($to->lt($from) || $from->diffInDays($to) > 365) {
            Decimal::fail('to', 'Choose an ordered range of at most 366 days.');
        }
        $start = $from->utc();
        $until = $to->addDay()->utc();
        $ledger = fn () => DB::table('supplier_ledger')->where('tenant_id', $c->tenant->id)->where('supplier_id', $supplier->id);
        $opening = $ledger()->where('created_at', '<', $start)->orderByDesc('id')->value('balance_after');
        $closing = $ledger()->where('created_at', '<', $until)->orderByDesc('id')->value('balance_after');
        $page = $ledger()->where('created_at', '>=', $start)->where('created_at', '<', $until)->orderBy('id')->paginate(50, ['*'], 'page', (int) ($d['page'] ?? 1));

        return [
            'supplier' => ['public_id' => $supplier->public_id, 'name' => $supplier->name, 'phone' => $supplier->phone, 'balance' => self::money($supplier->balance)],
            'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'opening_balance' => self::money($opening ?? '0'), 'closing_balance' => self::money($closing ?? '0'),
            'entries' => $this->entries($c, collect($page->items())),
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ];
    }

    /** Statement entry shape, with related names loaded once per page. */
    public function entries(TenantContext $c, $rows): array
    {
        $receipts = DB::table('goods_receipts')->where('tenant_id', $c->tenant->id)->whereIn('id', $rows->pluck('goods_receipt_id')->filter()->unique())->get(['id', 'public_id', 'number'])->keyBy('id');
        $branches = DB::table('branches')->where('tenant_id', $c->tenant->id)->whereIn('id', $rows->pluck('branch_id')->filter()->unique())->pluck('name', 'id');
        $actors = DB::table('users')->whereIn('id', $rows->pluck('actor_id')->unique())->pluck('name', 'id');

        return $rows->map(fn ($r) => [
            'public_id' => $r->public_id, 'type' => $r->type, 'amount' => self::money($r->amount), 'balance_after' => self::money($r->balance_after),
            'method' => $r->method, 'reference' => $r->reference, 'note' => $r->note,
            'goods_receipt' => $r->goods_receipt_id && $receipts->has($r->goods_receipt_id) ? ['public_id' => $receipts[$r->goods_receipt_id]->public_id, 'number' => $receipts[$r->goods_receipt_id]->number] : null,
            'branch' => $r->branch_id ? ($branches[$r->branch_id] ?? null) : null,
            'actor' => $actors[$r->actor_id] ?? null,
            'created_at' => Carbon::parse($r->created_at, 'UTC')->toIso8601String(),
        ])->values()->all();
    }
}
