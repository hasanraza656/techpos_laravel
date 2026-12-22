<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Repair tickets (electronics / mobile repair counter): a job card with a per-tenant running
 * number (R-000123), the customer and device, the problem, an estimate, a status board and an
 * append-only event log. Advances are customer khata entries of type `deposit` (store credit)
 * linked to the ticket; the delivery sale is a normal POS sale linked through `sale_id`.
 * Purely additive. The new permission is granted to every existing role that can already sell,
 * and the feature is entitled to every existing plan (plans are free for now).
 */
return new class extends Migration
{
    private const PERMISSION = 'repairs.manage';

    private const FEATURE = 'repairs';

    private const TRIGGERS = [
        'repair_ticket_events_update' => ['UPDATE', 'Repair ticket history is immutable'],
        'repair_ticket_events_delete' => ['DELETE', 'Repair ticket history cannot be deleted'],
    ];

    public function up(): void
    {
        Schema::create('repair_tickets', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('tenant_id')->constrained();
            $t->unsignedBigInteger('branch_id');
            // Per-tenant running number, shown as R-000123.
            $t->unsignedInteger('number');
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->string('customer_name', 120);
            $t->string('customer_phone', 30);
            $t->string('device_type', 40);
            $t->string('brand', 60);
            $t->string('model', 80);
            // IMEI / serial as typed (trimmed, upper-cased).
            $t->string('serial', 60)->nullable();
            // Warranty snapshot when the serial matched a unit this business sold.
            $t->unsignedBigInteger('product_serial_id')->nullable();
            $t->date('warranty_ends_at')->nullable();
            $t->boolean('under_warranty')->default(false);
            $t->string('accessories', 255)->nullable();
            $t->string('condition_note', 500)->nullable();
            $t->text('problem');
            $t->decimal('estimate', 14, 2)->nullable();
            // received | diagnosing | waiting_parts | in_repair | ready | delivered | cancelled | unrepairable
            $t->string('status', 20)->default('received');
            $t->foreignId('assigned_to')->nullable()->constrained('users');
            $t->date('promised_at')->nullable();
            $t->unsignedBigInteger('sale_id')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->foreignId('created_by')->constrained('users');
            $t->unsignedInteger('version')->default(1);
            $t->uuid('idempotency_key');
            $t->string('payload_hash', 64);
            $t->timestamps();
            $t->unique(['tenant_id', 'id']);
            $t->unique(['tenant_id', 'number']);
            $t->unique(['tenant_id', 'idempotency_key']);
            // A sale delivers at most one ticket (NULLs do not collide).
            $t->unique(['tenant_id', 'sale_id']);
            $t->index(['tenant_id', 'branch_id', 'status']);
            $t->index(['tenant_id', 'customer_phone']);
            $t->index(['tenant_id', 'serial']);
            $t->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches');
            $t->foreign(['tenant_id', 'customer_id'])->references(['tenant_id', 'id'])->on('customers');
            $t->foreign(['tenant_id', 'product_serial_id'])->references(['tenant_id', 'id'])->on('product_serials');
            $t->foreign(['tenant_id', 'sale_id'])->references(['tenant_id', 'id'])->on('sales');
        });
        Schema::create('repair_ticket_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('repair_ticket_id');
            // created | status | note | assigned | deposit | sale | updated
            $t->string('type', 20);
            $t->string('from_status', 20)->nullable();
            $t->string('to_status', 20)->nullable();
            $t->text('note')->nullable();
            $t->foreignId('user_id')->constrained();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['tenant_id', 'repair_ticket_id', 'id']);
            $t->foreign('tenant_id')->references('id')->on('tenants');
            $t->foreign(['tenant_id', 'repair_ticket_id'])->references(['tenant_id', 'id'])->on('repair_tickets');
        });
        foreach (self::TRIGGERS as $name => [$operation, $message]) {
            if (DB::getDriverName() === 'sqlite') {
                DB::unprepared("CREATE TRIGGER $name BEFORE $operation ON repair_ticket_events FOR EACH ROW BEGIN SELECT RAISE(ABORT, '$message'); END");
            } elseif (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                DB::unprepared("CREATE TRIGGER $name BEFORE $operation ON repair_ticket_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$message'");
            }
        }
        // Advances: customer_ledger.type is a plain string (no enum / CHECK), so `deposit` needs no
        // schema change. Adding a nullable column does not fire the ledger's immutability triggers.
        Schema::table('customer_ledger', function (Blueprint $t) {
            $t->unsignedBigInteger('repair_ticket_id')->nullable();
            $t->index(['tenant_id', 'repair_ticket_id'], 'customer_ledger_repair_ticket');
            $t->foreign(['tenant_id', 'repair_ticket_id'], 'customer_ledger_repair_ticket_fk')->references(['tenant_id', 'id'])->on('repair_tickets');
        });

        DB::table('permissions')->insertOrIgnore(['key' => self::PERMISSION, 'module' => 'repairs', 'name' => 'Manage repair tickets', 'description' => 'Create, view and update repair tickets, add notes and take advances within the assigned branch.']);
        // Existing roles that can sell may also run the repair counter (idempotent; the pair is the primary key).
        $permission = DB::table('permissions')->where('key', self::PERMISSION)->value('id');
        $sell = DB::table('permissions')->where('key', 'sales.create')->value('id');
        if ($permission && $sell) {
            foreach (DB::table('role_permissions')->where('permission_id', $sell)->pluck('role_id') as $role) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $permission]);
            }
        }
        DB::table('features')->insertOrIgnore(['key' => self::FEATURE, 'name' => 'Repair tickets', 'category' => 'Sales', 'description' => 'Repair job cards, status board, advances and delivery through the POS.', 'dependencies' => json_encode(['pos', 'customers']), 'requires_configuration' => false]);
        $feature = DB::table('features')->where('key', self::FEATURE)->value('id');
        // On a fresh install plans do not exist yet; the seeder entitles them when it creates them.
        foreach (DB::table('plans')->whereIn('key', ['free', 'standard', 'premium'])->pluck('id') as $plan) {
            DB::table('feature_entitlements')->insertOrIgnore(['plan_id' => $plan, 'feature_id' => $feature]);
        }
    }

    public function down(): void
    {
        // Catalog rows: entitlements, overrides and role grants cascade with them.
        DB::table('features')->where('key', self::FEATURE)->delete();
        $permission = DB::table('permissions')->where('key', self::PERMISSION)->value('id');
        if ($permission) {
            DB::table('role_permissions')->where('permission_id', $permission)->delete();
            DB::table('permissions')->where('id', $permission)->delete();
        }
        // Deposit rows stay in the (immutable) khata; only their link to the ticket goes.
        Schema::table('customer_ledger', function (Blueprint $t) {
            if (DB::getDriverName() !== 'sqlite') {
                $t->dropForeign('customer_ledger_repair_ticket_fk');
            }
            $t->dropIndex('customer_ledger_repair_ticket');
            $t->dropColumn('repair_ticket_id');
        });
        if (in_array(DB::getDriverName(), ['sqlite', 'mysql', 'mariadb'], true)) {
            foreach (array_keys(self::TRIGGERS) as $name) {
                DB::unprepared("DROP TRIGGER IF EXISTS $name");
            }
        }
        Schema::dropIfExists('repair_ticket_events');
        Schema::dropIfExists('repair_tickets');
    }
};
