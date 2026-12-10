<?php

namespace App\Enums;

enum PrintTemplateType: string
{
    case A4Grid = 'a4_grid';
    case ThermalReceipt = 'thermal_receipt';
    case ThermalVoucher = 'thermal_voucher';
}
