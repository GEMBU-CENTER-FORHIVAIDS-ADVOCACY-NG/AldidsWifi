<?php

namespace App\Enums;

enum ResellerTransactionType: string
{
    case Topup = 'topup';
    case Purchase = 'purchase';
    case Payout = 'payout';
    case Adjustment = 'adjustment';
}
