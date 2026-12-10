<?php

namespace App\Models;

use App\Concerns\GeneratesUniqueTeamSlugs;
use App\Enums\TeamPermission;
use App\Enums\TeamRole;
use App\Enums\TeamStatus;
use Database\Factories\TeamFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A Team is a tenant: one business/site.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property bool $is_personal
 * @property TeamStatus $status
 * @property string $currency
 * @property string $timezone
 * @property string $locale
 * @property string|null $logo_path
 * @property array<string, mixed>|null $settings
 * @property array<string, mixed>|null $limits
 * @property int $receipt_counter
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Collection<int, TeamInvitation> $invitations
 * @property-read Collection<int, Membership> $memberships
 * @property-read Collection<int, User> $members
 * @property-read Router|null $router
 */
#[Fillable(['name', 'slug', 'is_personal', 'status', 'currency', 'timezone', 'locale', 'logo_path', 'settings', 'limits'])]
class Team extends Model
{
    /** @use HasFactory<TeamFactory> */
    use GeneratesUniqueTeamSlugs, HasFactory, SoftDeletes;

    /**
     * Bootstrap the model and its traits.
     */
    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Team $team) {
            if (empty($team->slug)) {
                $team->slug = static::generateUniqueTeamSlug($team->name);
            }
        });

        static::updating(function (Team $team) {
            if ($team->isDirty('name')) {
                $team->slug = static::generateUniqueTeamSlug($team->name, $team->id);
            }
        });
    }

    /**
     * Get the team owner.
     */
    public function owner(): ?User
    {
        return $this->members()
            ->wherePivot('role', TeamRole::Owner->value)
            ->first();
    }

    /**
     * Get all members of this team.
     *
     * @return BelongsToMany<User, $this, Membership, 'pivot'>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'team_members', 'team_id', 'user_id')
            ->using(Membership::class)
            ->withPivot(['role'])
            ->withTimestamps();
    }

    /**
     * Get all memberships for this team.
     *
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * Get all invitations for this team.
     *
     * @return HasMany<TeamInvitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(TeamInvitation::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_personal' => 'boolean',
            'status' => TeamStatus::class,
            'settings' => 'array',
            'limits' => 'array',
            'receipt_counter' => 'integer',
        ];
    }

    public function isSuspended(): bool
    {
        return $this->status === TeamStatus::Suspended;
    }

    public function isActive(): bool
    {
        return $this->status === TeamStatus::Active;
    }

    /**
     * Per-tenant storage path (logos, proofs, receipts, exports).
     */
    public function storagePath(string $subPath = ''): string
    {
        return trim("tenants/{$this->id}/{$subPath}", '/');
    }

    /**
     * Get a per-tenant setting value.
     */
    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings, $key, $default);
    }

    /**
     * Effective permission values for a role on this team: the
     * owner-curated override from settings.role_permissions when
     * present for that role, otherwise the code-defined defaults.
     * Owners always have every permission.
     *
     * @return array<int, string>
     */
    public function effectiveRolePermissions(string $roleValue): array
    {
        $role = TeamRole::tryFrom($roleValue);

        if ($role === null) {
            return [];
        }

        if ($role === TeamRole::Owner) {
            return array_column(TeamPermission::cases(), 'value');
        }

        $overrides = $this->setting('role_permissions', []);

        if (is_array($overrides) && array_key_exists($roleValue, $overrides) && is_array($overrides[$roleValue])) {
            $all = array_column(TeamPermission::cases(), 'value');

            return array_values(array_intersect($overrides[$roleValue], $all));
        }

        return array_map(fn ($permission) => $permission->value, $role->permissions());
    }

    /** @return HasOne<Router, $this> */
    public function router(): HasOne
    {
        return $this->hasOne(Router::class);
    }

    /** @return HasMany<Plan, $this> */
    public function plans(): HasMany
    {
        return $this->hasMany(Plan::class);
    }

    /** @return HasMany<Voucher, $this> */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }

    /** @return HasMany<VoucherBatch, $this> */
    public function voucherBatches(): HasMany
    {
        return $this->hasMany(VoucherBatch::class);
    }

    /** @return HasMany<Sale, $this> */
    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return HasMany<PaymentGateway, $this> */
    public function paymentGateways(): HasMany
    {
        return $this->hasMany(PaymentGateway::class);
    }

    /** @return HasMany<CashShift, $this> */
    public function cashShifts(): HasMany
    {
        return $this->hasMany(CashShift::class);
    }

    /** @return HasMany<Customer, $this> */
    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    /** @return HasMany<Reseller, $this> */
    public function resellers(): HasMany
    {
        return $this->hasMany(Reseller::class);
    }

    /**
     * Get the route key for the model.
     */
    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
