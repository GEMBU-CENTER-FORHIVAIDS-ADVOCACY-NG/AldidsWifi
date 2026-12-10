import { Form, Head, router } from '@inertiajs/react';
import { ChevronDown, Mail, UserPlus, X } from 'lucide-react';
import { useMemo, useState } from 'react';
import CancelInvitationModal from '@/components/cancel-invitation-modal';
import DeleteTeamModal from '@/components/delete-team-modal';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import InviteMemberModal from '@/components/invite-member-modal';
import RemoveMemberModal from '@/components/remove-member-modal';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useInitials } from '@/hooks/use-initials';
import { edit, index, update } from '@/routes/teams';
import { update as updateMember } from '@/routes/teams/members';
import type {
    PermissionMatrixRow,
    RoleOption,
    Team,
    TeamInvitation,
    TeamMember,
    TeamPermissions,
} from '@/types';

type Props = {
    team: Team;
    members: TeamMember[];
    invitations: TeamInvitation[];
    permissions: TeamPermissions;
    availableRoles: RoleOption[];
    permissionMatrix?: PermissionMatrixRow[];
    allPermissions?: { value: string; label: string }[];
    canEditRolePermissions?: boolean;
};

export default function TeamEdit({
    team,
    members,
    invitations,
    permissions,
    availableRoles,
    permissionMatrix = [],
    allPermissions = [],
    canEditRolePermissions = false,
}: Props) {
    const getInitials = useInitials();

    const [rolePerms, setRolePerms] = useState<Record<string, string[]>>(() =>
        Object.fromEntries(
            permissionMatrix.map((row) => [row.role, [...row.permissions]]),
        ),
    );
    const [savingRolePerms, setSavingRolePerms] = useState(false);

    const toggleRolePermission = (
        role: string,
        permission: string,
        checked: boolean,
    ) => {
        setRolePerms((current) => {
            const existing = current[role] ?? [];
            return {
                ...current,
                [role]: checked
                    ? [...new Set([...existing, permission])]
                    : existing.filter((p) => p !== permission),
            };
        });
    };

    const saveRolePermissions = () => {
        setSavingRolePerms(true);
        router.patch(
            `/settings/teams/${team.slug}/role-permissions`,
            { permissions: rolePerms },
            { preserveScroll: true, onFinish: () => setSavingRolePerms(false) },
        );
    };

    const [inviteDialogOpen, setInviteDialogOpen] = useState(false);
    const [deleteDialogOpen, setDeleteDialogOpen] = useState(false);
    const [removeMemberDialogOpen, setRemoveMemberDialogOpen] = useState(false);
    const [memberToRemove, setMemberToRemove] = useState<TeamMember | null>(
        null,
    );
    const [cancelInvitationDialogOpen, setCancelInvitationDialogOpen] =
        useState(false);
    const [invitationToCancel, setInvitationToCancel] =
        useState<TeamInvitation | null>(null);

    const pageTitle = useMemo(
        () =>
            permissions.canUpdateTeam
                ? `Edit ${team.name}`
                : `View ${team.name}`,
        [permissions.canUpdateTeam, team.name],
    );

    const updateMemberRole = (member: TeamMember, newRole: string) => {
        router.visit(updateMember([team.slug, member.id]), {
            data: { role: newRole },
            preserveScroll: true,
        });
    };

    const confirmRemoveMember = (member: TeamMember) => {
        setMemberToRemove(member);
        setRemoveMemberDialogOpen(true);
    };

    const confirmCancelInvitation = (invitation: TeamInvitation) => {
        setInvitationToCancel(invitation);
        setCancelInvitationDialogOpen(true);
    };

    return (
        <>
            <Head title={pageTitle} />

            <h1 className="sr-only">{pageTitle}</h1>

            <div className="flex flex-col space-y-10">
                <div className="space-y-6">
                    {permissions.canUpdateTeam ? (
                        <>
                            <Heading
                                variant="small"
                                title="Team settings"
                                description="Update your team name and settings"
                            />

                            <Form
                                action={`/settings/teams/${team.slug}/logo`}
                                method="post"
                                encType="multipart/form-data"
                                className="space-y-3 rounded-lg border bg-card p-4"
                            >
                                {({ errors }) => (
                                    <>
                                        <div>
                                            <h3 className="font-medium">
                                                Logo
                                            </h3>
                                            <p className="text-sm text-muted-foreground">
                                                Shown on voucher cards, receipts
                                                and the portal. PNG works
                                                everywhere (including ESC/POS
                                                thermals); JPG/WebP work in
                                                browser/PDF printing.
                                            </p>
                                        </div>
                                        {team.logoUrl ? (
                                            <div className="flex items-center gap-3">
                                                <img
                                                    src={team.logoUrl}
                                                    alt=""
                                                    className="max-h-16 rounded border bg-background object-contain p-1"
                                                />
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        router.delete(
                                                            `/settings/teams/${team.slug}/logo`,
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    Remove logo
                                                </Button>
                                            </div>
                                        ) : null}
                                        <div className="flex flex-wrap items-end gap-2">
                                            <div className="grid gap-2">
                                                <Label htmlFor="logo">
                                                    Logo file (max 2 MB)
                                                </Label>
                                                <Input
                                                    id="logo"
                                                    name="logo"
                                                    type="file"
                                                    accept=".png,.jpg,.jpeg,.webp"
                                                    required
                                                />
                                                <InputError
                                                    message={errors.logo}
                                                />
                                            </div>
                                            <Button type="submit">
                                                Upload logo
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>

                            <Form
                                {...update.form(team.slug)}
                                className="space-y-6"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <div className="grid gap-2">
                                            <Label htmlFor="name">
                                                Team name
                                            </Label>
                                            <Input
                                                id="name"
                                                name="name"
                                                data-test="team-name-input"
                                                defaultValue={team.name}
                                                required
                                            />
                                            <InputError message={errors.name} />
                                        </div>

                                        <div className="grid gap-4 md:grid-cols-2">
                                            <div className="grid gap-2">
                                                <Label htmlFor="currency">
                                                    Currency
                                                </Label>
                                                <Input
                                                    id="currency"
                                                    name="currency"
                                                    defaultValue={
                                                        team.currency ?? 'NGN'
                                                    }
                                                    maxLength={3}
                                                />
                                                <InputError
                                                    message={errors.currency}
                                                />
                                            </div>
                                            <div className="grid gap-2">
                                                <Label htmlFor="timezone">
                                                    Timezone
                                                </Label>
                                                <Input
                                                    id="timezone"
                                                    name="timezone"
                                                    defaultValue={
                                                        team.timezone ??
                                                        'Africa/Lagos'
                                                    }
                                                />
                                                <InputError
                                                    message={errors.timezone}
                                                />
                                            </div>
                                            <div className="grid gap-2">
                                                <Label htmlFor="max_staff">
                                                    Max staff (blank =
                                                    unlimited)
                                                </Label>
                                                <Input
                                                    id="max_staff"
                                                    name="max_staff"
                                                    type="number"
                                                    min={0}
                                                    defaultValue={
                                                        team.maxStaff ?? ''
                                                    }
                                                />
                                                <InputError
                                                    message={errors.max_staff}
                                                />
                                            </div>
                                            <div className="grid gap-2">
                                                <Label htmlFor="max_vouchers">
                                                    Max vouchers (blank =
                                                    unlimited)
                                                </Label>
                                                <Input
                                                    id="max_vouchers"
                                                    name="max_vouchers"
                                                    type="number"
                                                    min={0}
                                                    defaultValue={
                                                        team.maxVouchers ?? ''
                                                    }
                                                />
                                                <InputError
                                                    message={
                                                        errors.max_vouchers
                                                    }
                                                />
                                            </div>
                                            <div className="grid gap-2">
                                                <Label htmlFor="tax_pct">
                                                    Tax / VAT %
                                                </Label>
                                                <Input
                                                    id="tax_pct"
                                                    name="tax_pct"
                                                    type="number"
                                                    step="0.01"
                                                    defaultValue={
                                                        team.taxPct ?? 0
                                                    }
                                                />
                                                <InputError
                                                    message={errors.tax_pct}
                                                />
                                            </div>
                                            <div className="grid gap-2">
                                                <Label htmlFor="support_phone">
                                                    Support phone
                                                </Label>
                                                <Input
                                                    id="support_phone"
                                                    name="support_phone"
                                                    defaultValue={
                                                        team.supportPhone ?? ''
                                                    }
                                                />
                                                <InputError
                                                    message={
                                                        errors.support_phone
                                                    }
                                                />
                                            </div>
                                            <div className="grid gap-2">
                                                <Label htmlFor="ssid">
                                                    Wi-Fi SSID (QR Wi-Fi mode)
                                                </Label>
                                                <Input
                                                    id="ssid"
                                                    name="ssid"
                                                    defaultValue={
                                                        team.ssid ?? ''
                                                    }
                                                />
                                            </div>
                                            <div className="grid gap-2">
                                                <Label htmlFor="portal_welcome">
                                                    Portal welcome text
                                                </Label>
                                                <Input
                                                    id="portal_welcome"
                                                    name="portal_welcome"
                                                    defaultValue={
                                                        team.portalWelcome ?? ''
                                                    }
                                                />
                                            </div>
                                            <div className="grid gap-2 md:col-span-2">
                                                <Label htmlFor="receipt_footer">
                                                    Receipt footer
                                                </Label>
                                                <Input
                                                    id="receipt_footer"
                                                    name="receipt_footer"
                                                    defaultValue={
                                                        team.receiptFooter ?? ''
                                                    }
                                                />
                                            </div>
                                            <div className="grid gap-2 md:col-span-2">
                                                <Label htmlFor="bank_details">
                                                    Bank details (portal offline
                                                    payment)
                                                </Label>
                                                <Input
                                                    id="bank_details"
                                                    name="bank_details"
                                                    defaultValue={
                                                        team.bankDetails ?? ''
                                                    }
                                                />
                                            </div>
                                        </div>

                                        <div className="space-y-2 text-sm">
                                            <label className="flex items-center gap-2">
                                                <input
                                                    type="hidden"
                                                    name="transfer_requires_confirmation"
                                                    value="0"
                                                />
                                                <input
                                                    type="checkbox"
                                                    name="transfer_requires_confirmation"
                                                    value="1"
                                                    defaultChecked={
                                                        team.transferRequiresConfirmation
                                                    }
                                                />
                                                Bank transfers need admin
                                                confirmation before voucher
                                                release
                                            </label>
                                            <label className="flex items-center gap-2">
                                                <input
                                                    type="hidden"
                                                    name="require_open_shift"
                                                    value="0"
                                                />
                                                <input
                                                    type="checkbox"
                                                    name="require_open_shift"
                                                    value="1"
                                                    defaultChecked={
                                                        team.requireOpenShift
                                                    }
                                                />
                                                Block POS sales when no shift is
                                                open
                                            </label>
                                            <label className="flex items-center gap-2">
                                                <input
                                                    type="hidden"
                                                    name="portal_offline_payment"
                                                    value="0"
                                                />
                                                <input
                                                    type="checkbox"
                                                    name="portal_offline_payment"
                                                    value="1"
                                                    defaultChecked={
                                                        team.portalOfflinePayment
                                                    }
                                                />
                                                Show offline payment
                                                instructions on the portal
                                            </label>
                                            <label className="flex items-center gap-2">
                                                <input
                                                    type="hidden"
                                                    name="mac_binding_enabled"
                                                    value="0"
                                                />
                                                <input
                                                    type="checkbox"
                                                    name="mac_binding_enabled"
                                                    value="1"
                                                    defaultChecked={
                                                        team.macBindingEnabled
                                                    }
                                                />
                                                MAC binding: disable a voucher
                                                seen on a different device than
                                                it activated on (shared-user
                                                plans exempt)
                                            </label>
                                            <label className="flex items-center gap-2">
                                                Auto-print after a POS sale:
                                                <select
                                                    name="pos_auto_print"
                                                    className="rounded-md border bg-background px-2 py-1"
                                                    defaultValue={
                                                        team.posAutoPrint ??
                                                        'none'
                                                    }
                                                >
                                                    <option value="none">
                                                        Off
                                                    </option>
                                                    <option value="combo">
                                                        Receipt + tickets
                                                    </option>
                                                    <option value="receipt">
                                                        Receipt only
                                                    </option>
                                                    <option value="tickets">
                                                        Tickets only
                                                    </option>
                                                </select>
                                            </label>
                                        </div>

                                        <div className="flex items-center gap-4">
                                            <Button
                                                type="submit"
                                                data-test="team-save-button"
                                                disabled={processing}
                                            >
                                                Save
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>
                        </>
                    ) : (
                        <>
                            <Heading variant="small" title={team.name} />
                        </>
                    )}
                </div>

                <div className="space-y-6">
                    <div className="flex items-center justify-between">
                        <Heading
                            variant="small"
                            title="Team members"
                            description={
                                permissions.canCreateInvitation
                                    ? 'Manage who belongs to this team'
                                    : ''
                            }
                        />

                        {permissions.canCreateInvitation ? (
                            <Button
                                data-test="invite-member-button"
                                onClick={() => setInviteDialogOpen(true)}
                            >
                                <UserPlus /> Invite member
                            </Button>
                        ) : null}
                    </div>

                    <div className="space-y-3">
                        {members.map((member) => (
                            <div
                                key={member.id}
                                data-test="member-row"
                                className="flex items-center justify-between rounded-lg border bg-card p-4"
                            >
                                <div className="flex items-center gap-4">
                                    <Avatar className="h-10 w-10">
                                        {member.avatar ? (
                                            <AvatarImage
                                                src={member.avatar}
                                                alt={member.name}
                                            />
                                        ) : null}
                                        <AvatarFallback>
                                            {getInitials(member.name)}
                                        </AvatarFallback>
                                    </Avatar>
                                    <div>
                                        <div className="font-medium">
                                            {member.name}
                                        </div>
                                        <div className="text-sm text-muted-foreground">
                                            {member.email}
                                        </div>
                                    </div>
                                </div>

                                <div className="flex items-center gap-2">
                                    {member.role !== 'owner' &&
                                    permissions.canUpdateMember ? (
                                        <DropdownMenu>
                                            <DropdownMenuTrigger asChild>
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    data-test="member-role-trigger"
                                                >
                                                    {member.role_label}
                                                    <ChevronDown className="ml-2 h-4 w-4 opacity-50" />
                                                </Button>
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent>
                                                {availableRoles.map((role) => (
                                                    <DropdownMenuItem
                                                        key={role.value}
                                                        data-test="member-role-option"
                                                        onSelect={() =>
                                                            updateMemberRole(
                                                                member,
                                                                role.value,
                                                            )
                                                        }
                                                    >
                                                        {role.label}
                                                    </DropdownMenuItem>
                                                ))}
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    ) : (
                                        <Badge variant="secondary">
                                            {member.role_label}
                                        </Badge>
                                    )}

                                    {member.role !== 'owner' &&
                                    permissions.canRemoveMember ? (
                                        <TooltipProvider>
                                            <Tooltip>
                                                <TooltipTrigger asChild>
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        data-test="member-remove-button"
                                                        onClick={() =>
                                                            confirmRemoveMember(
                                                                member,
                                                            )
                                                        }
                                                    >
                                                        <X className="h-4 w-4" />
                                                    </Button>
                                                </TooltipTrigger>
                                                <TooltipContent>
                                                    <p>Remove member</p>
                                                </TooltipContent>
                                            </Tooltip>
                                        </TooltipProvider>
                                    ) : null}
                                </div>
                            </div>
                        ))}
                    </div>
                </div>

                {invitations.length > 0 ? (
                    <div className="space-y-6">
                        <Heading
                            variant="small"
                            title="Pending invitations"
                            description="Invitations that haven't been accepted yet"
                        />

                        <div className="space-y-3">
                            {invitations.map((invitation) => (
                                <div
                                    key={invitation.code}
                                    data-test="invitation-row"
                                    className="flex items-center justify-between rounded-lg border bg-card p-4"
                                >
                                    <div className="flex items-center gap-4">
                                        <div className="flex h-10 w-10 items-center justify-center rounded-full bg-muted">
                                            <Mail className="h-5 w-5 text-muted-foreground" />
                                        </div>
                                        <div>
                                            <div className="font-medium">
                                                {invitation.email}
                                            </div>
                                            <div className="text-sm text-muted-foreground">
                                                {invitation.role_label}
                                            </div>
                                        </div>
                                    </div>

                                    {permissions.canCancelInvitation ? (
                                        <TooltipProvider>
                                            <Tooltip>
                                                <TooltipTrigger asChild>
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        data-test="invitation-cancel-button"
                                                        onClick={() =>
                                                            confirmCancelInvitation(
                                                                invitation,
                                                            )
                                                        }
                                                    >
                                                        <X className="h-4 w-4" />
                                                    </Button>
                                                </TooltipTrigger>
                                                <TooltipContent>
                                                    <p>Cancel invitation</p>
                                                </TooltipContent>
                                            </Tooltip>
                                        </TooltipProvider>
                                    ) : null}
                                </div>
                            ))}
                        </div>
                    </div>
                ) : null}

                {permissionMatrix.length > 0 ? (
                    <div className="space-y-6">
                        <Heading
                            variant="small"
                            title="Role permissions"
                            description={
                                canEditRolePermissions
                                    ? 'Adjust what each role can do in this tenant (owners always keep full access). Changes apply immediately.'
                                    : 'What each role can do in this tenant. Assign roles per member above.'
                            }
                        />
                        <div className="space-y-3">
                            {permissionMatrix.map((row) => (
                                <div
                                    key={row.role}
                                    className="rounded-lg border bg-card p-4"
                                >
                                    <p className="font-medium capitalize">
                                        {row.label}
                                        {row.role === 'owner' ? (
                                            <span className="ml-2 text-xs font-normal text-muted-foreground">
                                                (full access, cannot be changed)
                                            </span>
                                        ) : null}
                                    </p>
                                    {canEditRolePermissions &&
                                    row.role !== 'owner' &&
                                    allPermissions.length > 0 ? (
                                        <div className="mt-2 grid gap-1.5 sm:grid-cols-2 lg:grid-cols-3">
                                            {allPermissions.map(
                                                (permission) => (
                                                    <label
                                                        key={permission.value}
                                                        className="flex items-center gap-2 text-sm"
                                                    >
                                                        <input
                                                            type="checkbox"
                                                            checked={(
                                                                rolePerms[
                                                                    row.role
                                                                ] ?? []
                                                            ).includes(
                                                                permission.value,
                                                            )}
                                                            onChange={(e) =>
                                                                toggleRolePermission(
                                                                    row.role,
                                                                    permission.value,
                                                                    e.target
                                                                        .checked,
                                                                )
                                                            }
                                                        />
                                                        {permission.label}
                                                    </label>
                                                ),
                                            )}
                                        </div>
                                    ) : (
                                        <div className="mt-2 flex flex-wrap gap-1">
                                            {row.permissions.map(
                                                (permission) => (
                                                    <Badge
                                                        key={permission}
                                                        variant="secondary"
                                                    >
                                                        {permission}
                                                    </Badge>
                                                ),
                                            )}
                                            {row.permissions.length === 0 ? (
                                                <span className="text-sm text-muted-foreground">
                                                    No permissions
                                                </span>
                                            ) : null}
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                        {canEditRolePermissions ? (
                            <Button
                                onClick={saveRolePermissions}
                                disabled={savingRolePerms}
                            >
                                Save role permissions
                            </Button>
                        ) : null}
                    </div>
                ) : null}

                {permissions.canDeleteTeam && !team.isPersonal ? (
                    <div className="space-y-6">
                        <Heading
                            variant="small"
                            title="Delete team"
                            description="Permanently delete your team"
                        />
                        <div className="space-y-4 rounded-lg border border-red-100 bg-red-50 p-4 dark:border-red-200/10 dark:bg-red-700/10">
                            <div className="relative space-y-0.5 text-red-600 dark:text-red-100">
                                <p className="font-medium">Warning</p>
                                <p className="text-sm">
                                    Please proceed with caution, this cannot be
                                    undone.
                                </p>
                            </div>
                            <Button
                                variant="destructive"
                                data-test="delete-team-button"
                                onClick={() => setDeleteDialogOpen(true)}
                            >
                                Delete team
                            </Button>
                        </div>
                    </div>
                ) : null}
            </div>

            {permissions.canCreateInvitation ? (
                <InviteMemberModal
                    team={team}
                    availableRoles={availableRoles}
                    open={inviteDialogOpen}
                    onOpenChange={setInviteDialogOpen}
                />
            ) : null}

            <RemoveMemberModal
                team={team}
                member={memberToRemove}
                open={removeMemberDialogOpen}
                onOpenChange={setRemoveMemberDialogOpen}
            />

            <CancelInvitationModal
                team={team}
                invitation={invitationToCancel}
                open={cancelInvitationDialogOpen}
                onOpenChange={setCancelInvitationDialogOpen}
            />

            {permissions.canDeleteTeam && !team.isPersonal ? (
                <DeleteTeamModal
                    team={team}
                    open={deleteDialogOpen}
                    onOpenChange={setDeleteDialogOpen}
                />
            ) : null}
        </>
    );
}

TeamEdit.layout = (props: { team: { name: string; slug: string } }) => ({
    breadcrumbs: [
        {
            title: 'Teams',
            href: index(),
        },
        {
            title: props.team.name,
            href: edit(props.team.slug),
        },
    ],
});
