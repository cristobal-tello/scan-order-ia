<?php

declare(strict_types=1);

namespace ScanOrderIa\Validation;

enum DiscrepancyType: string
{
    case ORDER_NOT_FOUND = 'order_not_found';
    case MISSING_PRODUCT = 'missing_product';
    case UNEXPECTED_PRODUCT = 'unexpected_product';
    case QUANTITY_MISMATCH = 'quantity_mismatch';
    case BATCH_MISMATCH = 'batch_mismatch';
    case EXPIRED_PRODUCT = 'expired_product';
}
