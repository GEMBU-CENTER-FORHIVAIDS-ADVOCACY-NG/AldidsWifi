<?php

namespace App\Enums;

enum TeamPermission: string
{
    case UpdateTeam = 'team:update';
    case DeleteTeam = 'team:delete';

    case AddMember = 'member:add';
    case UpdateMember = 'member:update';
    case RemoveMember = 'member:remove';

    case CreateInvitation = 'invitation:create';
    case CancelInvitation = 'invitation:cancel';

    case RouterManage = 'router.manage';
    case RouterApply = 'router.apply';
    case GatewayManage = 'gateway.manage';

    case PlansManage = 'plans.manage';
    case VouchersGenerate = 'vouchers.generate';
    case VouchersPrint = 'vouchers.print';
    case VouchersDisable = 'vouchers.disable';

    case SalesCreate = 'sales.create';
    case SalesVoid = 'sales.void';
    case SalesDiscount = 'sales.discount';
    case SalesRefund = 'sales.refund';

    case ReportsView = 'reports.view';
    case ReportsExport = 'reports.export';

    case SettingsManage = 'settings.manage';
    case ShiftsManage = 'shifts.manage';
    case ResellersManage = 'resellers.manage';
    case CustomersManage = 'customers.manage';

    public function label(): string
    {
        return ucfirst(str_replace(['.', '_'], ' ', $this->value));
    }
}
