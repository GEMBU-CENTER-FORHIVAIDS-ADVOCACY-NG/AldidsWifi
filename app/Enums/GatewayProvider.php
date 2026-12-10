<?php

namespace App\Enums;

enum GatewayProvider: string
{
    case Paystack = 'paystack';
    case Flutterwave = 'flutterwave';
}
