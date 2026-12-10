<?php

namespace App\Enums;

enum CashMovementType: string
{
    case Payout = 'payout';
    case Deposit = 'deposit';
    case Handover = 'handover';
    case Expense = 'expense';
}
