<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Paystack = 'paystack';
    case Flutterwave = 'flutterwave';
    case Cash = 'cash';
    case BankTransfer = 'bank_transfer';
    case PosTerminal = 'pos_terminal';
    case Wallet = 'wallet';
    case Other = 'other';
}
