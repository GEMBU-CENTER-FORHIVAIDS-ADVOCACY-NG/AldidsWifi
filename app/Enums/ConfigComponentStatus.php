<?php

namespace App\Enums;

enum ConfigComponentStatus: string
{
    case Ok = 'ok';
    case Missing = 'missing';
    case Drifted = 'drifted';
    case Error = 'error';
}
