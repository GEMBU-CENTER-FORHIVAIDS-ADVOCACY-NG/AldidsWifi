<?php

namespace App\Support;

use App\Enums\QrMode;

/**
 * Single source of truth for print-template layout options.
 * Stored as JSON on print_templates.layout; normalize() fills
 * defaults for legacy/partial rows so rendering is deterministic.
 */
class PrintTemplateLayout
{
    /** @var array<int, int> */
    public const PER_PAGE_OPTIONS = [1, 2, 4, 8, 12, 16, 24];

    /** @var array<string, int> qr size label => SVG pixel size */
    public const QR_SIZES = [
        'small' => 160,
        'medium' => 220,
        'large' => 320,
    ];

    /** @var array<int, string> */
    public const ERROR_CORRECTIONS = ['L', 'M', 'Q', 'H'];

    /** @var array<int, string> */
    public const QR_PLACEMENTS = ['top', 'bottom'];

    /** @var array<int, string> */
    public const FONT_FAMILIES = ['sans', 'serif', 'mono'];

    /** @var array<int, string> boolean field toggles stored in layout */
    public const TOGGLES = [
        'cut_lines',
        'show_logo',
        'show_tenant_name',
        'show_plan_name',
        'show_price',
        'show_duration',
        'show_data_limit',
        'show_validity',
        'show_rate_limit',
        'show_code',
        'show_password',
        'show_qr',
        'show_ssid',
        'show_support_phone',
        'show_serial',
        'show_expiry',
    ];

    /**
     * @param  array<string, mixed>|null  $layout
     * @return array<string, mixed>
     */
    public static function normalize(?array $layout): array
    {
        $layout ??= [];

        $normalized = [
            'qr_mode' => self::choice($layout['qr_mode'] ?? null, array_column(QrMode::cases(), 'value'), QrMode::AutoLogin->value),
            'per_page' => self::perPage($layout['per_page'] ?? null),
            'qr_size' => self::choice($layout['qr_size'] ?? null, array_keys(self::QR_SIZES), 'medium'),
            'qr_error_correction' => self::choice($layout['qr_error_correction'] ?? null, self::ERROR_CORRECTIONS, 'M'),
            'qr_placement' => self::choice($layout['qr_placement'] ?? null, self::QR_PLACEMENTS, 'top'),
            'font_family' => self::choice($layout['font_family'] ?? null, self::FONT_FAMILIES, 'sans'),
            'footer_text' => is_string($layout['footer_text'] ?? null) ? mb_substr($layout['footer_text'], 0, 200) : '',
            'accent_color' => self::accentColor($layout['accent_color'] ?? null),
        ];

        $defaults = [
            'cut_lines' => true,
            'show_logo' => true,
            'show_tenant_name' => true,
            'show_plan_name' => true,
            'show_price' => true,
            'show_duration' => true,
            'show_data_limit' => true,
            'show_validity' => true,
            'show_rate_limit' => false,
            'show_code' => true,
            'show_password' => true,
            'show_qr' => true,
            'show_ssid' => false,
            'show_support_phone' => true,
            'show_serial' => false,
            'show_expiry' => false,
        ];

        foreach (self::TOGGLES as $toggle) {
            $normalized[$toggle] = self::boolean($layout[$toggle] ?? null, $defaults[$toggle]);
        }

        return $normalized;
    }

    public static function qrSize(string $label): int
    {
        return self::QR_SIZES[$label] ?? self::QR_SIZES['medium'];
    }

    /**
     * @param  array<int, string>  $allowed
     */
    protected static function choice(mixed $value, array $allowed, string $default): string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : $default;
    }

    protected static function perPage(mixed $value): int
    {
        $int = is_scalar($value) ? (int) $value : 0;

        return in_array($int, self::PER_PAGE_OPTIONS, true) ? $int : 12;
    }

    protected static function boolean(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                '1', 'true', 'yes', 'on' => true,
                '0', 'false', 'no', 'off', '' => false,
                default => $default,
            };
        }

        return $default;
    }

    protected static function accentColor(mixed $value): string
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', trim($value))
            ? strtolower(trim($value))
            : '';
    }
}
