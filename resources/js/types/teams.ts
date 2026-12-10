export type TeamRole =
    | 'owner'
    | 'admin'
    | 'cashier'
    | 'member'
    | 'viewer'
    | 'reseller';

export type Team = {
    id: number;
    name: string;
    slug: string;
    isPersonal: boolean;
    role?: TeamRole;
    roleLabel?: string;
    isCurrent?: boolean;
    currency?: string;
    timezone?: string;
    locale?: string;
    status?: string;
    taxPct?: number;
    supportPhone?: string | null;
    receiptFooter?: string | null;
    portalWelcome?: string | null;
    bankDetails?: string | null;
    ssid?: string | null;
    transferRequiresConfirmation?: boolean;
    requireOpenShift?: boolean;
    portalOfflinePayment?: boolean;
    posAutoPrint?: string;
    macBindingEnabled?: boolean;
    logoUrl?: string | null;
    maxStaff?: number | null;
    maxVouchers?: number | null;
};

export type TeamMember = {
    id: number;
    name: string;
    email: string;
    avatar?: string | null;
    role: TeamRole;
    role_label: string;
};

export type TeamInvitation = {
    code: string;
    email: string;
    role: TeamRole;
    role_label: string;
    created_at: string;
};

export type TeamInvitationContext = {
    code: string;
    teamName: string;
};

export type DashboardInvitation = {
    code: string;
    inviterName: string;
    team: {
        name: string;
        slug: string;
    };
};

export type TeamPermissions = {
    canUpdateTeam: boolean;
    canDeleteTeam: boolean;
    canAddMember: boolean;
    canUpdateMember: boolean;
    canRemoveMember: boolean;
    canCreateInvitation: boolean;
    canCancelInvitation: boolean;
    canManageRouter?: boolean;
    canApplyRouterConfig?: boolean;
    canManageGateway?: boolean;
    canManagePlans?: boolean;
    canGenerateVouchers?: boolean;
    canPrintVouchers?: boolean;
    canDisableVouchers?: boolean;
    canCreateSales?: boolean;
    canVoidSales?: boolean;
    canDiscountSales?: boolean;
    canRefundSales?: boolean;
    canViewReports?: boolean;
    canExportReports?: boolean;
    canManageSettings?: boolean;
    canManageShifts?: boolean;
    canManageResellers?: boolean;
    canManageCustomers?: boolean;
};

export type PermissionMatrixRow = {
    role: string;
    label: string;
    permissions: string[];
};

export type RoleOption = {
    value: TeamRole;
    label: string;
};
