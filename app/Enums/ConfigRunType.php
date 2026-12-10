<?php

namespace App\Enums;

enum ConfigRunType: string
{
    case Scan = 'scan';
    case Apply = 'apply';
    case Repair = 'repair';
    case Rollback = 'rollback';
    case Sync = 'sync';
}
