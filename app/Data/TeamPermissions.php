<?php

namespace App\Data;

readonly class TeamPermissions
{
    public function __construct(
        public bool $canUpdateTeam = false,
        public bool $canDeleteTeam = false,
        public bool $canAddMember = false,
        public bool $canUpdateMember = false,
        public bool $canRemoveMember = false,
        public bool $canCreateInvitation = false,
        public bool $canCancelInvitation = false,
        public bool $canManageRouter = false,
        public bool $canApplyRouterConfig = false,
        public bool $canManageGateway = false,
        public bool $canManagePlans = false,
        public bool $canGenerateVouchers = false,
        public bool $canPrintVouchers = false,
        public bool $canDisableVouchers = false,
        public bool $canCreateSales = false,
        public bool $canVoidSales = false,
        public bool $canDiscountSales = false,
        public bool $canRefundSales = false,
        public bool $canViewReports = false,
        public bool $canExportReports = false,
        public bool $canManageSettings = false,
        public bool $canManageShifts = false,
        public bool $canManageResellers = false,
        public bool $canManageCustomers = false,
    ) {
        //
    }
}
