<?php

declare(strict_types=1);

namespace ScanOrderIa\Validation;

enum ValidationStatus: string
{
    case VALID = 'valid';
    case INVALID = 'invalid';
}
