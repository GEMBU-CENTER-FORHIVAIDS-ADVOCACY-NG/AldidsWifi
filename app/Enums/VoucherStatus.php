<?php

namespace App\Enums;

enum VoucherStatus: string
{
    case Unused = 'unused';
    case Sold = 'sold';
    case Active = 'active';
    case Expired = 'expired';
    case Disabled = 'disabled';
}
