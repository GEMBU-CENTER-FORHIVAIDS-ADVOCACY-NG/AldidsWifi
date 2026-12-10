<?php

namespace App\Enums;

enum TeamStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Trial = 'trial';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
