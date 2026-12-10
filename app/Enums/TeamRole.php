<?php

namespace App\Enums;

use App\Models\Team;

enum TeamRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Cashier = 'cashier';
    case Member = 'member';
    case Viewer = 'viewer';
    case Reseller = 'reseller';

    /**
     * Get the display label for the role.
     */
    public function label(): string
    {
        return ucfirst($this->value);
    }

    /**
     * Get all the permissions for this role.
     *
     * @return array<TeamPermission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Owner => TeamPermission::cases(),
            self::Admin => [
                TeamPermission::UpdateTeam,
                TeamPermission::CreateInvitation,
                TeamPermission::CancelInvitation,
                TeamPermission::RouterManage,
                TeamPermission::RouterApply,
                TeamPermission::PlansManage,
                TeamPermission::VouchersGenerate,
                TeamPermission::VouchersPrint,
                TeamPermission::VouchersDisable,
                TeamPermission::SalesCreate,
                TeamPermission::SalesVoid,
                TeamPermission::SalesDiscount,
                TeamPermission::SalesRefund,
                TeamPermission::ReportsView,
                TeamPermission::ReportsExport,
                TeamPermission::SettingsManage,
                TeamPermission::ShiftsManage,
                TeamPermission::ResellersManage,
                TeamPermission::CustomersManage,
            ],
            self::Cashier, self::Member => [
                TeamPermission::SalesCreate,
                TeamPermission::VouchersPrint,
                TeamPermission::ShiftsManage,
            ],
            self::Viewer => [
                TeamPermission::ReportsView,
                TeamPermission::ReportsExport,
            ],
            self::Reseller => [
                TeamPermission::SalesCreate,
                TeamPermission::VouchersPrint,
            ],
        };
    }

    /**
     * Determine if the role has the given permission.
     */
    public function hasPermission(TeamPermission $permission): bool
    {
        return in_array($permission, $this->permissions());
    }

    /**
     * Get the hierarchy level for this role.
     * Higher numbers indicate higher privileges.
     */
    public function level(): int
    {
        return match ($this) {
            self::Owner => 5,
            self::Admin => 4,
            self::Cashier => 3,
            self::Member => 2,
            self::Viewer, self::Reseller => 1,
        };
    }

    /**
     * Check if this role is at least as privileged as another role.
     */
    public function isAtLeast(TeamRole $role): bool
    {
        return $this->level() >= $role->level();
    }

    /**
     * Get the roles that can be assigned to team members (excludes Owner).
     *
     * @return array<array{value: string, label: string}>
     */
    public static function assignable(): array
    {
        return collect(self::cases())
            ->filter(fn (self $role) => $role !== self::Owner)
            ->map(fn (self $role) => ['value' => $role->value, 'label' => $role->label()])
            ->values()
            ->toArray();
    }

    /**
     * Permission matrix: each assignable role plus Owner, with the
     * permission values it grants. When a team is given, effective
     * (owner-customized) permissions are returned. Used by the
     * permission matrix UI.
     *
     * @return array<int, array{role: string, label: string, permissions: array<int, string>}>
     */
    public static function permissionMatrix(?Team $team = null): array
    {
        return collect(self::cases())
            ->map(fn (self $role) => [
                'role' => $role->value,
                'label' => $role->label(),
                'permissions' => $team !== null
                    ? $team->effectiveRolePermissions($role->value)
                    : array_map(fn (TeamPermission $permission) => $permission->value, $role->permissions()),
            ])
            ->values()
            ->toArray();
    }
}
