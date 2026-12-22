<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Returns/exchanges and expiry tracking are everyday shop basics, so the Free plan includes them
 * (like suppliers, purchasing and repairs). Platform admins can still change plan entitlements.
 * Expiry dates work on plain inventory (no batches needed), so its dependency becomes inventory.
 * Only adds rows; existing businesses keep their module on/off choices.
 */
return new class extends Migration
{
    private const FEATURES = ['returns', 'expiry'];

    public function up(): void
    {
        DB::table('features')->where('key', 'expiry')->update(['dependencies' => json_encode(['inventory'])]);
        $plan = DB::table('plans')->where('key', 'free')->value('id');
        if (! $plan) {
            return; // Fresh install: the seeder entitles the Free plan when it creates it.
        }
        foreach (DB::table('features')->whereIn('key', self::FEATURES)->pluck('id') as $feature) {
            DB::table('feature_entitlements')->insertOrIgnore(['plan_id' => $plan, 'feature_id' => $feature]);
        }
    }

    public function down(): void
    {
        DB::table('features')->where('key', 'expiry')->update(['dependencies' => json_encode(['batches'])]);
        $plan = DB::table('plans')->where('key', 'free')->value('id');
        if ($plan) {
            DB::table('feature_entitlements')->where('plan_id', $plan)->whereIn('feature_id', DB::table('features')->whereIn('key', self::FEATURES)->pluck('id'))->delete();
        }
    }
};
