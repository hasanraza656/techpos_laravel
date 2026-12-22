<?php

namespace App\Services;

use App\Models\Tenant;

/**
 * Business-wide inventory settings, stored in tenants.settings.inventory (same pattern as
 * tenants.settings.receipt). For now only the expiry warning window.
 */
final class InventorySettings
{
    public const DEFAULT_EXPIRY_WARNING_DAYS = 30;

    /** Editable keys with their validation rules (the PUT body). */
    public static function rules(): array
    {
        return ['expiry_warning_days' => 'required|integer|min:1|max:365'];
    }

    private static function base(): array
    {
        return ['expiry_warning_days' => self::DEFAULT_EXPIRY_WARNING_DAYS, 'updated_at' => null];
    }

    /** @return array{inventory: array{expiry_warning_days: int, updated_at: ?string}, source: string} */
    public static function settings(Tenant $tenant): array
    {
        $saved = $tenant->settings['inventory'] ?? null;
        if (! is_array($saved)) {
            return ['inventory' => self::base(), 'source' => 'defaults'];
        }
        $out = array_replace(self::base(), array_intersect_key($saved, self::base()));
        $days = filter_var($out['expiry_warning_days'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
        $out['expiry_warning_days'] = $days === false ? self::DEFAULT_EXPIRY_WARNING_DAYS : $days;

        return ['inventory' => $out, 'source' => 'saved'];
    }

    public static function warningDays(Tenant $tenant): int
    {
        return self::settings($tenant)['inventory']['expiry_warning_days'];
    }

    /** Normalizes a validated PUT body into the stored record. */
    public static function fromInput(array $d): array
    {
        return ['expiry_warning_days' => (int) $d['expiry_warning_days'], 'updated_at' => now()->toIso8601String()];
    }
}
