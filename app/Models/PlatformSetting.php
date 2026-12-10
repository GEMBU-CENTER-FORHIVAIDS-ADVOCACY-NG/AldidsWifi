<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Install-wide platform settings (defaults for new tenants).
 * Values are JSON-encoded in a text column; unknown keys fall
 * back to DEFAULTS.
 *
 * @property int $id
 * @property string $key
 * @property string|null $value
 */
#[Fillable(['key', 'value'])]
class PlatformSetting extends Model
{
    /** @var array<string, mixed> */
    public const DEFAULTS = [
        'default_currency' => 'NGN',
        'default_timezone' => 'Africa/Lagos',
        'default_locale' => 'en',
        'new_tenant_status' => 'trial',
        'default_max_staff' => null,
        'default_max_vouchers' => null,
        'default_template_type' => null,
    ];

    public static function get(string $key, mixed $default = null): mixed
    {
        $row = static::query()->where('key', $key)->first();

        if ($row === null) {
            return $default ?? (self::DEFAULTS[$key] ?? null);
        }

        $decoded = json_decode((string) $row->value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $row->value;
    }

    public static function set(string $key, mixed $value): void
    {
        static::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value === null ? null : json_encode($value)],
        );
    }

    public static function seedDefaults(): void
    {
        foreach (self::DEFAULTS as $key => $value) {
            static::query()->firstOrCreate(['key' => $key], [
                'value' => $value === null ? null : json_encode($value),
            ]);
        }
    }
}
