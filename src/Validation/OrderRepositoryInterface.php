<?php

declare(strict_types=1);

namespace ScanOrderIa\Validation;

interface OrderRepositoryInterface
{
    public function findByOrderNumber(string $orderNumber): ?ExpectedOrder;
}
