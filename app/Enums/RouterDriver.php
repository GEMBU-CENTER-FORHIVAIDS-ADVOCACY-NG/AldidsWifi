<?php

namespace App\Enums;

enum RouterDriver: string
{
    case Rest = 'rest';
    case BinaryApi = 'binary_api';
    case Fake = 'fake';
}
