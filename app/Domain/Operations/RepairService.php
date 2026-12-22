<?php

namespace App\Domain\Operations;

use App\Services\Entitlements;
use App\Services\ReceiptSettings;
use App\Support\Audit;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Repair tickets (job cards) for the electronics / mobile repair counter.
 *
 * A ticket has a per-tenant running number (R-000123) allocated under a lock on the tenant row.
 * Every change appends an immutable repair_ticket_events row. Advances are khata `deposit`
 * entries (store credit, may take the balance below zero) linked to the ticket; the delivery is a
 * normal POS sale that links the ticket inside the sale's transaction (SaleService). Lock order:
 * branch (sales only) -> ticket -> shift -> customer, the same order sales and returns use.
 */
final class RepairService
{
    public const PERMISSIONS = [
        'repairs.manage' => ['Manage repair tickets', 'Create, view and update repair tickets, add notes and take advances within the assigned branch.'],
    ];

    public const OPEN = ['received', 'diagnosing', 'waiting_parts', 'in_repair', 'ready'];

    public const STATUSES = ['received', 'diagnosing', 'waiting_parts', 'in_repair', 'ready', 'delivered', 'cancelled', 'unrepairable'];

    public const DEPOSIT_METHODS = ['cash', 'bank_transfer', 'wallet'];

    /** Fields a PUT may change while the ticket is open. */
    public const EDITABLE = ['customer_name', 'customer_phone', 'device_type', 'brand', 'model', 'serial', 'accessories', 'condition_note', 'problem', 'estimate', 'promised_at', 'assigned_to'];

    public const DEFAULT_TERMS = 'Device not collected within 30 days is not our responsibility.';

    public function __construct(private CustomerCredit $credit) {}

    public static function number(int $number): string
    {
        return 'R-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    private static function iso(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value, 'UTC')->toIso8601String();
    }

    private static function date(mixed $value): ?string
    {
        return $value === null ? null : substr((string) $value, 0, 10);
    }

    private static function text(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }

    /** IMEI / serial as stored on the ticket: trimmed, single-spaced, upper case. */
    public static function serial(?string $raw): ?string
    {
        $raw = self::text($raw);

        return $raw === null ? null : mb_substr(SerialNumbers::clean('serial', $raw), 0, 60);
    }

    private function entitled(TenantContext $c): void
    {
        app(Entitlements::class)->authorize($c->tenant->id, 'repairs');
    }

    /**
     * A ticket the user may manage. Without the permission anywhere: 403; with it only in other
     * branches: 404 (the ticket is not visible to them).
     */
    public function find(TenantContext $c, string $uuid, bool $lock = false): object
    {
        $q = DB::table('repair_tickets')->where('tenant_id', $c->tenant->id)->where('public_id', $uuid);
        $ticket = ($lock ? $q->lockForUpdate() : $q)->first();
        if (! $ticket || ! $c->allows('repairs.manage', $ticket->branch_id)) {
            abort_unless($c->allowsInAnyBranch('repairs.manage'), 403, 'You do not have permission for this action.');
            abort(404, 'Repair ticket not found.');
        }
        $this->entitled($c);

        return $ticket;
    }

    /** Active member of this business with access to the branch (owner, tenant-wide or branch role). */
    private function technician(TenantContext $c, ?string $uuid, int $branchId): ?object
    {
        if ($uuid === null) {
            return null;
        }
        $user = DB::table('users as u')->join('tenant_users as m', 'm.user_id', '=', 'u.id')->where('m.tenant_id', $c->tenant->id)
            ->where('u.public_id', $uuid)->where('u.status', 'active')->first(['u.id', 'u.public_id', 'u.name', 'm.is_owner']);
        if (! $user) {
            Decimal::fail('assigned_to', 'Choose an active staff member of this business.');
        }
        if (! $user->is_owner && ! DB::table('user_role_assignments')->where('tenant_id', $c->tenant->id)->where('user_id', $user->id)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId))->exists()) {
            Decimal::fail('assigned_to', $user->name.' has no access to this branch.');
        }

        return $user;
    }

    /**
     * The unit this business sold with this serial / IMEI (latest sale first), with its warranty.
     * Null when no sold unit matches.
     */
    public function warrantyFor(TenantContext $c, ?string $raw): ?array
    {
        $serial = self::serial($raw);
        if ($serial === null) {
            return null;
        }
        $digits = SerialNumbers::clean('imei', $serial);
        $candidates = array_values(array_unique(array_filter([$serial, strlen($digits) === 15 ? $digits : null])));
        $row = DB::table('product_serials as s')->join('products as p', 'p.id', '=', 's.product_id')->join('sales as sa', 'sa.id', '=', 's.sale_id')
            ->leftJoin('sale_lines as l', 'l.id', '=', 's.sale_line_id')
            ->where('s.tenant_id', $c->tenant->id)->where('s.status', 'sold')->whereNotNull('s.sale_line_id')->whereIn('s.serial', $candidates)
            ->orderByDesc('s.sold_at')->orderByDesc('s.id')
            ->first(['s.id', 's.warranty_ends_at as serial_warranty', 'l.warranty_ends_at as line_warranty', 'p.name', 'sa.public_id', 'sa.receipt_number', 'sa.finalized_at']);
        if (! $row) {
            return null;
        }
        $ends = self::date($row->line_warranty ?? $row->serial_warranty);

        return [
            'product_serial_id' => (int) $row->id,
            'product' => ['name' => $row->name],
            'sale' => ['public_id' => $row->public_id, 'receipt_number' => $row->receipt_number, 'finalized_at' => self::iso($row->finalized_at)],
            'warranty_ends_at' => $ends,
            'under_warranty' => $ends !== null && ExpiryLots::daysLeft($ends, ExpiryLots::today($c->tenant)) >= 0,
        ];
    }

    public function warrantyCheck(TenantContext $c, string $serial): array
    {
        abort_unless($c->allowsInAnyBranch('repairs.manage'), 403, 'You do not have permission for this action.');
        $this->entitled($c);
        $found = $this->warrantyFor($c, $serial);
        if (! $found) {
            return ['found' => false, 'product' => null, 'sale' => null, 'warranty_ends_at' => null, 'under_warranty' => false];
        }
        unset($found['product_serial_id']);

        return ['found' => true] + $found;
    }

    private function snapshot(TenantContext $c, ?string $serial): array
    {
        $w = $this->warrantyFor($c, $serial);

        return ['product_serial_id' => $w['product_serial_id'] ?? null, 'warranty_ends_at' => $w['warranty_ends_at'] ?? null, 'under_warranty' => $w['under_warranty'] ?? false];
    }

    private function event(TenantContext $c, object $ticket, string $type, ?string $from = null, ?string $to = null, ?string $note = null): void
    {
        DB::table('repair_ticket_events')->insert(['tenant_id' => $c->tenant->id, 'repair_ticket_id' => $ticket->id, 'type' => $type, 'from_status' => $from, 'to_status' => $to, 'note' => $note, 'user_id' => $c->user->id, 'created_at' => now()]);
    }

    /** @return array{0: object, 1: bool} the ticket and whether this was a replay */
    public function create(TenantContext $c, array $d): array
    {
        $branch = app(OperationScope::class)->branch($d['branch'], 'repairs.manage');
        $this->entitled($c);
        $payload = $d;
        unset($payload['idempotency_key']);
        $hash = CustomerCredit::hash(['kind' => 'repair_ticket', 'payload' => $payload]);
        $key = $d['idempotency_key'];
        $replay = function () use ($c, $key, $hash) {
            $old = DB::table('repair_tickets')->where('tenant_id', $c->tenant->id)->where('idempotency_key', $key)->first();
            if ($old) {
                abort_unless(hash_equals($old->payload_hash, $hash) && (int) $old->created_by === $c->user->id, 409, 'Idempotency key is bound to a different repair ticket.');
            }

            return $old;
        };
        if ($old = $replay()) {
            return [$old, true];
        }
        $customer = null;
        if (! empty($d['customer'])) {
            $customer = DB::table('customers')->where('tenant_id', $c->tenant->id)->where('public_id', $d['customer'])->whereNull('deleted_at')->first();
            if (! $customer) {
                Decimal::fail('customer', 'Customer not found.');
            }
        }
        $name = self::text($d['customer_name'] ?? null) ?? self::text($customer?->name);
        $phone = self::text($d['customer_phone'] ?? null) ?? self::text($customer?->phone);
        if ($name === null) {
            Decimal::fail('customer_name', "Enter the customer's name.");
        }
        if ($phone === null) {
            Decimal::fail('customer_phone', "Enter the customer's phone number.");
        }
        $technician = $this->technician($c, $d['assigned_to'] ?? null, $branch->id);
        $estimate = isset($d['estimate']) ? Decimal::input($d['estimate']) : null;
        $serial = self::serial($d['serial'] ?? null);
        $warranty = $this->snapshot($c, $serial);

        try {
            return DB::transaction(function () use ($c, $d, $branch, $customer, $name, $phone, $technician, $estimate, $serial, $warranty, $key, $hash, $replay) {
                // Serializes number allocation per business (and a concurrent retry of the same key).
                DB::table('tenants')->where('id', $c->tenant->id)->lockForUpdate()->first();
                if ($old = $replay()) {
                    return [$old, true];
                }
                $number = (int) DB::table('repair_tickets')->where('tenant_id', $c->tenant->id)->max('number') + 1;
                $uuid = (string) Str::uuid();
                $id = DB::table('repair_tickets')->insertGetId([
                    'public_id' => $uuid, 'tenant_id' => $c->tenant->id, 'branch_id' => $branch->id, 'number' => $number,
                    'customer_id' => $customer?->id, 'customer_name' => mb_substr($name, 0, 120), 'customer_phone' => mb_substr($phone, 0, 30),
                    'device_type' => trim($d['device_type']), 'brand' => trim($d['brand']), 'model' => trim($d['model']), 'serial' => $serial,
                    'accessories' => self::text($d['accessories'] ?? null), 'condition_note' => self::text($d['condition_note'] ?? null), 'problem' => trim($d['problem']),
                    'estimate' => $estimate, 'status' => 'received', 'assigned_to' => $technician?->id, 'promised_at' => $d['promised_at'] ?? null,
                    'created_by' => $c->user->id, 'version' => 1, 'idempotency_key' => $key, 'payload_hash' => $hash, 'created_at' => now(), 'updated_at' => now(),
                ] + $warranty);
                $ticket = DB::table('repair_tickets')->find($id);
                $this->event($c, $ticket, 'created', null, 'received');
                if ($technician) {
                    $this->event($c, $ticket, 'assigned', null, null, 'Assigned to '.$technician->name);
                }
                Audit::record('repair.created', $c->tenant->id, $uuid, ['number' => self::number($number), 'branch' => $branch->public_id, 'under_warranty' => $warranty['under_warranty']]);

                return [$ticket, false];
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
            $ticket = $this->find($c, $uuid, true);
            abort_unless((int) $d['version'] === (int) $ticket->version, 409, 'This repair ticket changed since you opened it. Reload before saving.');
            if (! in_array($ticket->status, self::OPEN, true)) {
                Decimal::fail('status', 'Only open repair tickets can be edited.');
            }
            $changes = [];
            foreach (array_intersect(self::EDITABLE, array_keys($d)) as $field) {
                $value = $d[$field];
                $current = $ticket->$field;
                if ($field === 'assigned_to') {
                    continue;
                }
                if ($field === 'estimate') {
                    $value = $value === null ? null : Decimal::input($value);
                    $current = $current === null ? null : CustomerCredit::money($current);
                } elseif ($field === 'serial') {
                    $value = self::serial($value);
                } elseif ($field === 'promised_at') {
                    $current = self::date($current);
                } else {
                    $value = is_string($value) ? self::text($value) : $value;
                }
                if (in_array($field, ['customer_name', 'customer_phone', 'device_type', 'brand', 'model', 'problem'], true) && $value === null) {
                    Decimal::fail($field, 'This field is required.');
                }
                if ($value !== $current) {
                    $changes[$field] = $value;
                }
            }
            if (array_key_exists('serial', $changes)) {
                $changes += $this->snapshot($c, $changes['serial']);
            }
            $assign = null;
            if (array_key_exists('assigned_to', $d)) {
                $technician = $this->technician($c, $d['assigned_to'], $ticket->branch_id);
                if (($technician?->id) !== ($ticket->assigned_to === null ? null : (int) $ticket->assigned_to)) {
                    $changes['assigned_to'] = $technician?->id;
                    $assign = $technician ? 'Assigned to '.$technician->name : 'Unassigned';
                }
            }
            if (! $changes) {
                return $ticket;
            }
            DB::table('repair_tickets')->where('id', $ticket->id)->update($changes + ['version' => $ticket->version + 1, 'updated_at' => now()]);
            $edited = array_values(array_intersect(array_keys($changes), array_diff(self::EDITABLE, ['assigned_to'])));
            if ($edited) {
                $this->event($c, $ticket, 'updated', null, null, 'Changed: '.implode(', ', str_replace('_', ' ', $edited)));
            }
            if ($assign !== null) {
                $this->event($c, $ticket, 'assigned', null, null, $assign);
            }
            Audit::record('repair.updated', $c->tenant->id, $ticket->public_id, ['fields' => array_keys($changes)]);

            return DB::table('repair_tickets')->find($ticket->id);
        }, 3);
    }

    public function changeStatus(TenantContext $c, string $uuid, string $to, ?string $note): object
    {
        return DB::transaction(function () use ($c, $uuid, $to, $note) {
            $ticket = $this->find($c, $uuid, true);
            $from = $ticket->status;
            $note = self::text($note);
            $reason = fn () => $note !== null && mb_strlen($note) >= 3;
            if (in_array($from, ['delivered', 'cancelled'], true)) {
                Decimal::fail('status', 'This repair ticket is closed ('.$from.').');
            }
            if ($to === $from) {
                Decimal::fail('status', 'The ticket already has this status.');
            }
            if ($from === 'unrepairable' && $to !== 'delivered') {
                Decimal::fail('status', 'An unrepairable device can only be handed back (delivered).');
            }
            if ($to === 'cancelled' && ! $reason()) {
                Decimal::fail('note', 'Give a reason for cancelling (at least 3 characters).');
            }
            if ($to === 'unrepairable' && ! $reason()) {
                Decimal::fail('note', 'Explain why the device cannot be repaired (at least 3 characters).');
            }
            if ($to === 'delivered') {
                if (! in_array($from, ['ready', 'unrepairable'], true)) {
                    Decimal::fail('status', 'Only a ready or unrepairable device can be delivered.');
                }
                if (! $reason()) {
                    Decimal::fail('note', 'Deliver through a sale to collect charges, or give the reason for handing it back without charge (at least 3 characters).');
                }
            }
            DB::table('repair_tickets')->where('id', $ticket->id)->update(['status' => $to, 'version' => $ticket->version + 1, 'updated_at' => now()] + ($to === 'delivered' ? ['delivered_at' => now()] : []));
            $this->event($c, $ticket, 'status', $from, $to, $note);
            Audit::record('repair.status_changed', $c->tenant->id, $ticket->public_id, ['from' => $from, 'to' => $to]);

            return DB::table('repair_tickets')->find($ticket->id);
        }, 3);
    }

    public function addNote(TenantContext $c, string $uuid, string $note): object
    {
        return DB::transaction(function () use ($c, $uuid, $note) {
            $ticket = $this->find($c, $uuid, true);
            $this->event($c, $ticket, 'note', null, null, trim($note));
            DB::table('repair_tickets')->where('id', $ticket->id)->update(['updated_at' => now()]);

            return DB::table('repair_tickets')->find($ticket->id);
        }, 3);
    }

    /** Advance (deposit) on a customer ticket: khata store credit, cash into the shift drawer. */
    public function deposit(TenantContext $c, string $uuid, array $d): object
    {
        $ticket = $this->find($c, $uuid);
        app(Entitlements::class)->authorize($c->tenant->id, 'customer_credit');
        $payload = $d;
        unset($payload['idempotency_key']);
        $hash = CustomerCredit::hash(['kind' => 'repair_deposit', 'ticket' => $ticket->public_id, 'payload' => $payload]);
        $key = $d['idempotency_key'];
        $replay = function () use ($c, $key, $hash) {
            $old = DB::table('customer_ledger')->where('tenant_id', $c->tenant->id)->where('idempotency_key', $key)->first();
            if ($old) {
                abort_unless(hash_equals($old->payload_hash, $hash) && (int) $old->actor_id === $c->user->id, 409, 'Idempotency key is bound to a different customer ledger entry.');
            }

            return $old;
        };
        if ($replay()) {
            return $ticket;
        }

        try {
            return DB::transaction(function () use ($c, $d, $ticket, $key, $hash, $replay) {
                $ticket = $this->find($c, $ticket->public_id, true);
                $shift = null;
                if (! empty($d['shift'])) {
                    $shift = DB::table('register_shifts')->where('tenant_id', $c->tenant->id)->where('branch_id', $ticket->branch_id)->where('public_id', $d['shift'])->lockForUpdate()->first();
                    abort_unless($shift, 404, 'Shift not found.');
                }
                if ($replay()) {
                    return $ticket;
                }
                if (! $ticket->customer_id) {
                    Decimal::fail('customer', 'Choose a customer for this ticket to take an advance.');
                }
                if (! in_array($ticket->status, self::OPEN, true)) {
                    Decimal::fail('status', 'Advances can only be taken on open repair tickets.');
                }
                $reference = self::text($d['reference'] ?? null);
                if ($d['method'] === 'cash') {
                    if (! $shift) {
                        Decimal::fail('shift', 'Open your shift to receive cash; it goes into that drawer.');
                    }
                } elseif ($reference === null || mb_strlen($reference) < 3) {
                    Decimal::fail('reference', 'Bank and wallet payments need a reference.');
                }
                if ($shift) {
                    if ($shift->closed_at) {
                        Decimal::fail('shift', 'This shift is closed.');
                    }
                    abort_unless($shift->user_id === $c->user->id, 403, 'Advances must use your own assigned shift.');
                }
                $amount = Decimal::input($d['amount']);
                if (bccomp($amount, '0', 2) <= 0) {
                    Decimal::fail('amount', 'Advance amount must be positive.');
                }
                $customer = $this->credit->lock($c->tenant->id, $ticket->customer_id);
                $number = self::number($ticket->number);
                $this->credit->append($c, $customer, 'deposit', bcsub('0', $amount, 2), $key, $hash, [
                    'branch_id' => $ticket->branch_id, 'shift_id' => $shift?->id, 'method' => $d['method'], 'reference' => $reference,
                    'repair_ticket_id' => $ticket->id, 'note' => 'Repair advance '.$number,
                ], allowNegative: true);
                $this->event($c, $ticket, 'deposit', null, null, 'Advance '.$amount.' ('.str_replace('_', ' ', $d['method']).')');
                DB::table('repair_tickets')->where('id', $ticket->id)->update(['updated_at' => now()]);
                Audit::record('repair.deposit', $c->tenant->id, $ticket->public_id, ['number' => $number, 'amount' => $amount, 'method' => $d['method']]);

                return DB::table('repair_tickets')->find($ticket->id);
            }, 3);
        } catch (QueryException $e) {
            if (! $replay()) {
                throw $e;
            }

            return DB::table('repair_tickets')->find($ticket->id);
        }
    }

    /**
     * Inside a sale's transaction (branch locked): locks and checks the ticket the sale delivers.
     * Fails with a `repair_ticket` validation error.
     */
    public function lockForDelivery(TenantContext $c, string $uuid, int $branchId): object
    {
        $ticket = DB::table('repair_tickets')->where('tenant_id', $c->tenant->id)->where('public_id', $uuid)->lockForUpdate()->first();
        if (! $ticket || (int) $ticket->branch_id !== $branchId) {
            Decimal::fail('repair_ticket', 'Repair ticket not found in this branch.');
        }
        if ($ticket->sale_id !== null || $ticket->status === 'delivered') {
            Decimal::fail('repair_ticket', 'Repair ticket '.self::number($ticket->number).' was already delivered.');
        }
        if (! in_array($ticket->status, ['ready', 'unrepairable'], true)) {
            Decimal::fail('repair_ticket', 'Repair ticket '.self::number($ticket->number).' is not ready for delivery.');
        }

        return $ticket;
    }

    /** Inside the same sale transaction, after the sale row exists. */
    public function deliverBySale(TenantContext $c, object $ticket, object $sale): void
    {
        DB::table('repair_tickets')->where('id', $ticket->id)->update(['sale_id' => $sale->id, 'status' => 'delivered', 'delivered_at' => now(), 'version' => $ticket->version + 1, 'updated_at' => now()]);
        $this->event($c, $ticket, 'sale', null, null, 'Sale '.$sale->receipt_number);
        $this->event($c, $ticket, 'status', $ticket->status, 'delivered', null);
        Audit::record('repair.delivered', $c->tenant->id, $ticket->public_id, ['number' => self::number($ticket->number), 'sale' => $sale->public_id]);
    }

    /** Deposits per ticket id (positive totals). */
    private function depositTotals(int $tenantId, array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $totals = [];
        foreach (DB::table('customer_ledger')->where('tenant_id', $tenantId)->whereIn('repair_ticket_id', $ids)->where('type', 'deposit')->select('repair_ticket_id', 'amount')->cursor() as $row) {
            $totals[$row->repair_ticket_id] = bcsub($totals[$row->repair_ticket_id] ?? '0.00', (string) $row->amount, 2);
        }

        return $totals;
    }

    public function index(TenantContext $c, array $d): array
    {
        $branch = app(OperationScope::class)->branch($d['branch'], 'repairs.manage');
        $this->entitled($c);
        $q = DB::table('repair_tickets')->where('tenant_id', $c->tenant->id)->where('branch_id', $branch->id);
        $status = $d['status'] ?? 'open';
        if ($status === 'open') {
            $q->whereIn('status', self::OPEN);
        } elseif ($status !== 'all') {
            $q->where('status', $status);
        }
        $term = self::text($d['q'] ?? null);
        if ($term !== null) {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $upper = '%'.addcslashes(mb_strtoupper($term), '%_\\').'%';
            $number = preg_match('/^(?:R\s*-?\s*)?0*(\d{1,9})$/i', $term, $m) ? (int) $m[1] : null;
            $q->where(function ($s) use ($like, $upper, $number) {
                $s->where('customer_phone', 'like', $like)->orWhere('serial', 'like', $upper)->orWhere('customer_name', 'like', $like)->orWhere('model', 'like', $like);
                if ($number !== null) {
                    $s->orWhere('number', $number);
                }
            });
        }
        $page = $q->orderByDesc('id')->paginate(25);
        $rows = collect($page->items());
        $deposits = $this->depositTotals($c->tenant->id, $rows->pluck('id')->all());
        $users = DB::table('users')->whereIn('id', $rows->pluck('assigned_to')->filter()->unique())->get(['id', 'public_id', 'name'])->keyBy('id');
        $customers = DB::table('customers')->where('tenant_id', $c->tenant->id)->whereIn('id', $rows->pluck('customer_id')->filter()->unique())->pluck('public_id', 'id');
        $page->setCollection($rows->map(fn ($t) => [
            'public_id' => $t->public_id, 'number' => self::number($t->number), 'status' => $t->status,
            'customer' => ['public_id' => $t->customer_id ? ($customers[$t->customer_id] ?? null) : null, 'name' => $t->customer_name, 'phone' => $t->customer_phone],
            'device' => ['type' => $t->device_type, 'brand' => $t->brand, 'model' => $t->model, 'serial' => $t->serial],
            'problem' => Str::limit($t->problem, 120),
            'estimate' => $t->estimate === null ? null : CustomerCredit::money($t->estimate),
            'deposits_total' => $deposits[$t->id] ?? '0.00',
            'assigned_to' => $t->assigned_to && $users->has($t->assigned_to) ? ['public_id' => $users[$t->assigned_to]->public_id, 'name' => $users[$t->assigned_to]->name] : null,
            'promised_at' => self::date($t->promised_at), 'under_warranty' => (bool) $t->under_warranty,
            'created_at' => self::iso($t->created_at), 'updated_at' => self::iso($t->updated_at),
        ]));
        $counts = array_fill_keys(self::OPEN, 0);
        foreach (DB::table('repair_tickets')->where('tenant_id', $c->tenant->id)->where('branch_id', $branch->id)->whereIn('status', self::OPEN)->groupBy('status')->selectRaw('status, COUNT(*) as total')->get() as $row) {
            $counts[$row->status] = (int) $row->total;
        }

        return $page->toArray() + ['counts' => $counts];
    }

    public function document(TenantContext $c, object $t): array
    {
        $branch = DB::table('branches')->where('id', $t->branch_id)->first(['public_id', 'name']);
        $customer = $t->customer_id ? DB::table('customers')->where('tenant_id', $c->tenant->id)->where('id', $t->customer_id)->first(['public_id', 'balance']) : null;
        $assigned = $t->assigned_to ? DB::table('users')->where('id', $t->assigned_to)->first(['public_id', 'name']) : null;
        $creator = DB::table('users')->where('id', $t->created_by)->first(['public_id', 'name']);
        $serialSale = null;
        if ($t->product_serial_id) {
            $serialSale = DB::table('product_serials as s')->join('sales as sa', 'sa.id', '=', 's.sale_id')->where('s.tenant_id', $c->tenant->id)->where('s.id', $t->product_serial_id)->first(['sa.public_id', 'sa.receipt_number']);
        }
        $deposits = DB::table('customer_ledger')->where('tenant_id', $c->tenant->id)->where('repair_ticket_id', $t->id)->where('type', 'deposit')->orderBy('id')->get();
        $sale = $t->sale_id ? DB::table('sales')->where('tenant_id', $c->tenant->id)->where('id', $t->sale_id)->first(['public_id', 'receipt_number', 'total']) : null;
        $events = DB::table('repair_ticket_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')->where('e.tenant_id', $c->tenant->id)->where('e.repair_ticket_id', $t->id)->orderBy('e.id')->get(['e.*', 'u.name as user_name']);
        $header = ReceiptSettings::resolve($c->tenant, (int) $t->branch_id);

        return [
            'public_id' => $t->public_id, 'number' => self::number($t->number), 'status' => $t->status,
            'branch' => ['public_id' => $branch->public_id, 'name' => $branch->name],
            'customer' => ['public_id' => $customer?->public_id, 'name' => $t->customer_name, 'phone' => $t->customer_phone, 'balance' => $customer ? CustomerCredit::money($customer->balance) : null],
            'device' => ['type' => $t->device_type, 'brand' => $t->brand, 'model' => $t->model, 'serial' => $t->serial],
            'accessories' => $t->accessories, 'condition_note' => $t->condition_note, 'problem' => $t->problem,
            'estimate' => $t->estimate === null ? null : CustomerCredit::money($t->estimate),
            'promised_at' => self::date($t->promised_at),
            'assigned_to' => $assigned ? ['public_id' => $assigned->public_id, 'name' => $assigned->name] : null,
            'created_by' => $creator ? ['public_id' => $creator->public_id, 'name' => $creator->name] : null,
            'under_warranty' => (bool) $t->under_warranty,
            'warranty' => ['product_serial' => $t->product_serial_id !== null, 'ends_at' => self::date($t->warranty_ends_at), 'under_warranty' => (bool) $t->under_warranty,
                'sale' => $serialSale ? ['public_id' => $serialSale->public_id, 'receipt_number' => $serialSale->receipt_number] : null],
            'deposits' => $deposits->map(fn ($r) => ['public_id' => $r->public_id, 'amount' => bcsub('0', CustomerCredit::money($r->amount), 2), 'method' => $r->method, 'reference' => $r->reference, 'created_at' => self::iso($r->created_at)])->values()->all(),
            'deposits_total' => Decimal::sum($deposits->map(fn ($r) => bcsub('0', CustomerCredit::money($r->amount), 2))),
            'sale' => $sale ? ['public_id' => $sale->public_id, 'receipt_number' => $sale->receipt_number, 'total' => CustomerCredit::money($sale->total)] : null,
            'delivered_at' => self::iso($t->delivered_at),
            'events' => $events->map(fn ($e) => ['type' => $e->type, 'from_status' => $e->from_status, 'to_status' => $e->to_status, 'note' => $e->note, 'user' => ['name' => $e->user_name], 'created_at' => self::iso($e->created_at)])->values()->all(),
            'version' => (int) $t->version,
            'created_at' => self::iso($t->created_at), 'updated_at' => self::iso($t->updated_at),
            // Job card header matches the branch's receipts (current settings, not snapshotted).
            'job_card' => $header + ['terms_text' => self::text($header['policy'] ?? null) ?? self::DEFAULT_TERMS],
        ];
    }
}
