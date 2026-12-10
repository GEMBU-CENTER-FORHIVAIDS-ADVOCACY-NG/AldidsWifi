<?php

namespace App\Enums;

enum SaleChannel: string
{
    case Portal = 'portal';
    case Pos = 'pos';
    case Reseller = 'reseller';
}
