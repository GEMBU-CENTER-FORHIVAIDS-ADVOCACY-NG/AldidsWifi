<?php

namespace App\Enums;

enum SaleStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Partial = 'partial';
    case Void = 'void';
    case Refunded = 'refunded';
    case Failed = 'failed';
}
