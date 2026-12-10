<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case PendingConfirmation = 'pending_confirmation';
    case Confirmed = 'confirmed';
    case Failed = 'failed';
    case Reversed = 'reversed';
}
