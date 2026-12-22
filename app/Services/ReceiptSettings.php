<?php

namespace App\Services;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Receipt header/footer settings, stored in tenants.settings.receipt (same pattern as
 * tenants.settings.tax_profile). One place resolves what a receipt prints, so sale
 * snapshots, return/payment documents and the POS bootstrap never disagree.
 */
final class ReceiptSettings
{
    public const DEFAULT_FOOTER = 'Thank you for shopping with us!';

    public const PAPERS = ['58', '80', 'a4'];

    /** Receipt label language; both = bilingual English / Urdu labels. */
    public const LANGUAGES = ['en', 'ur', 'both'];

    /** Free-text fields that may span several printed lines. */
    private const MULTILINE = ['address', 'header_note', 'policy', 'footer_message'];

    /** Editable keys with their validation rules (the PUT body). */
    public static function rules(): array
    {
        return [
            'show_logo' => 'required|boolean',
            'display_name' => 'present|nullable|string|max:80',
            'address' => 'present|nullable|string|max:255',
            'phone' => 'present|nullable|string|max:40',
            'email' => 'present|nullable|string|email|max:120',
            'show_tax_number' => 'required|boolean',
            'header_note' => 'present|nullable|string|max:200',
            'policy' => 'present|nullable|string|max:600',
            'footer_message' => 'present|nullable|string|max:300',
            'show_customer' => 'required|boolean',
            'default_paper' => 'required|in:'.implode(',', self::PAPERS),
            'language' => 'required|in:'.implode(',', self::LANGUAGES),
        ];
    }

    /** Values used for keys a saved record does not carry (e.g. keys added later). */
    private static function base(): array
    {
        return ['show_logo' => true, 'display_name' => null, 'address' => null, 'phone' => null, 'email' => null,
            'show_tax_number' => true, 'header_note' => null, 'policy' => null, 'footer_message' => self::DEFAULT_FOOTER,
            'show_customer' => true, 'default_paper' => '80', 'language' => 'en', 'updated_at' => null];
    }

    /**
     * Stored settings with defaults applied. Until the first save, address and phone come from
     * the onboarding answers so a new business prints a sensible receipt without any setup.
     *
     * @return array{receipt: array, source: string}
     */
    public static function settings(Tenant $tenant): array
    {
        $saved = $tenant->settings['receipt'] ?? null;
        if (is_array($saved)) {
            return ['receipt' => array_replace(self::base(), array_intersect_key($saved, self::base())), 'source' => 'saved'];
        }
        $onboarding = json_decode((string) DB::table('onboarding_progress')->where('tenant_id', $tenant->id)->value('data'), true);
        $onboarding = is_array($onboarding) ? $onboarding : [];
        $line = fn ($v) => is_string($v) && trim($v) !== '' ? trim($v) : null;
        $address = implode(', ', array_filter([$line($onboarding['address'] ?? null), $line($onboarding['city'] ?? null)]));
        $phone = $line($onboarding['phone'] ?? null);

        return ['receipt' => array_replace(self::base(), [
            // Clipped to the PUT limits so saving the untouched form always validates.
            'address' => $address === '' ? null : mb_substr($address, 0, 255),
            'phone' => $phone === null ? null : mb_substr($phone, 0, 40),
        ]), 'source' => 'defaults'];
    }

    /** Normalizes a validated PUT body into the stored record. */
    public static function fromInput(array $d): array
    {
        $out = [];
        foreach (self::rules() as $key => $_) {
            $value = $d[$key] ?? null;
            if (in_array($key, ['show_logo', 'show_tax_number', 'show_customer'], true)) {
                // A validated "0" string would otherwise be truthy in the SPA.
                $out[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            } elseif ($key === 'default_paper' || $key === 'language') {
                $out[$key] = (string) $value;
            } else {
                $out[$key] = self::text($value, in_array($key, self::MULTILINE, true));
            }
        }

        return $out + ['updated_at' => now()->toIso8601String()];
    }

    private static function text(mixed $value, bool $multiline): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = str_replace(["\r\n", "\r"], "\n", (string) $value);
        // Printers choke on control characters; keep line breaks only where several lines make sense.
        $value = preg_replace($multiline ? '/[^\P{Cc}\n]/u' : '/\p{Cc}+/u', $multiline ? '' : ' ', $value) ?? '';
        if ($multiline) {
            $value = preg_replace("/\n{3,}/", "\n\n", $value) ?? $value;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * What a receipt prints. The branch address and phone win over the business ones when the
     * branch has them; email is business-level.
     */
    public static function resolve(Tenant $tenant, ?int $branchId = null): array
    {
        $s = self::settings($tenant)['receipt'];
        $address = $s['address'];
        $phone = $s['phone'];
        if ($branchId !== null) {
            $branch = DB::table('branches')->where('tenant_id', $tenant->id)->where('id', $branchId)->first(['address', 'phone']);
            $address = self::branchAddress($branch?->address) ?? $address;
            $phone = self::branchPhone($branch?->phone) ?? $phone;
        }
        $tax = $tenant->settings['tax_profile'] ?? [];
        $number = trim((string) ($tax['registration_number'] ?? ''));
        $name = trim((string) ($tax['name'] ?? '')) ?: 'Tax';

        return [
            'display_name' => $s['display_name'] ?? $tenant->name,
            'address' => $address,
            'phone' => $phone,
            'email' => $s['email'],
            'tax_label' => $name.' No',
            'tax_number' => $s['show_tax_number'] && $number !== '' ? $number : null,
            'header_note' => $s['header_note'],
            'policy' => $s['policy'],
            'footer_message' => $s['footer_message'],
            'show_logo' => (bool) $s['show_logo'],
            'show_customer' => (bool) $s['show_customer'],
            'language' => $s['language'],
        ];
    }

    public static function branchAddress(mixed $address): ?string
    {
        $address = is_string($address) ? trim($address) : '';

        return $address === '' ? null : $address;
    }

    public static function branchPhone(mixed $phone): ?string
    {
        return self::branchAddress($phone);
    }

    /** Decodes a sale's stored snapshot; null when the sale predates snapshots or is unreadable. */
    public static function snapshot(mixed $stored): ?array
    {
        if (! is_string($stored) || $stored === '') {
            return null;
        }
        $decoded = json_decode($stored, true);

        return is_array($decoded) ? $decoded : null;
    }

    public static function encode(array $header): string
    {
        return json_encode($header, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
