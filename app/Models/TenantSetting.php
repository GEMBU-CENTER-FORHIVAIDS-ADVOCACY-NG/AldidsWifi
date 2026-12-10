<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Key/value per-tenant setting. Values flagged encrypted use the
 * encrypted cast (applied manually in get/set helpers below).
 *
 * @property int $id
 * @property int $team_id
 * @property string $key
 * @property string|null $value
 * @property bool $encrypted
 */
#[Fillable(['team_id', 'key', 'value', 'encrypted'])]
class TenantSetting extends Model
{
    use BelongsToTenant;

    protected $table = 'settings';

    public static function put(int $teamId, string $key, ?string $value, bool $encrypted = false): void
    {
        static::withoutGlobalScopes()->updateOrCreate(
            ['team_id' => $teamId, 'key' => $key],
            ['value' => $encrypted && $value !== null ? encrypt($value) : $value, 'encrypted' => $encrypted],
        );
    }

    public static function getValue(int $teamId, string $key, ?string $default = null): ?string
    {
        $setting = static::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('key', $key)
            ->first();

        if (! $setting || $setting->value === null) {
            return $default;
        }

        return $setting->encrypted ? decrypt($setting->value) : $setting->value;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['encrypted' => 'boolean'];
    }
}
