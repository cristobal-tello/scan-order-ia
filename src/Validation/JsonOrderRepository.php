<?php

declare(strict_types=1);

namespace ScanOrderIa\Validation;

use ScanOrderIa\Validation\Exception\OrderRepositoryException;

final class JsonOrderRepository implements OrderRepositoryInterface
{
    /** @var array<string, ExpectedOrder> */
    private readonly array $orders;

    public function __construct(string $filePath)
    {
        $this->orders = $this->load($filePath);
    }

    public function findByOrderNumber(string $orderNumber): ?ExpectedOrder
    {
        return $this->orders[self::normalizeKey($orderNumber)] ?? null;
    }

    /**
     * @return array<string, ExpectedOrder>
     */
    private function load(string $filePath): array
    {
        if (!is_file($filePath)) {
            throw new OrderRepositoryException(sprintf('Orders file not found: %s', $filePath));
        }

        $contents = file_get_contents($filePath);
        if ($contents === false) {
            throw new OrderRepositoryException(sprintf('Cannot read orders file: %s', $filePath));
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new OrderRepositoryException(
                sprintf('Invalid JSON in orders file: %s', $filePath),
                0,
                $e
            );
        }

        if (!is_array($decoded) || !array_key_exists('orders', $decoded) || !is_array($decoded['orders'])) {
            throw new OrderRepositoryException(sprintf('Orders file must contain an "orders" object: %s', $filePath));
        }

        $orders = [];

        foreach ($decoded['orders'] as $rawKey => $rawOrder) {
            if (!is_array($rawOrder)) {
                throw new OrderRepositoryException(sprintf('Invalid order entry in %s.', $filePath));
            }

            $order = $this->mapOrder((string) $rawKey, $rawOrder);
            $key = self::normalizeKey($order->orderNumber);

            if (isset($orders[$key])) {
                throw new OrderRepositoryException(sprintf(
                    'Duplicated order number after normalization: "%s".',
                    $order->orderNumber
                ));
            }

            $orders[$key] = $order;
        }

        return $orders;
    }

    /**
     * @param array<mixed> $rawOrder
     */
    private function mapOrder(string $rawKey, array $rawOrder): ExpectedOrder
    {
        $orderNumber = $rawOrder['order_number'] ?? null;
        if (!is_string($orderNumber) || trim($orderNumber) === '') {
            throw new OrderRepositoryException(sprintf('Order "%s" has no valid "order_number".', $rawKey));
        }

        $rawLines = $rawOrder['lines'] ?? null;
        if (!is_array($rawLines)) {
            throw new OrderRepositoryException(sprintf('Order "%s" has no valid "lines" list.', $orderNumber));
        }

        $lines = [];
        $seenSkus = [];

        foreach ($rawLines as $rawLine) {
            if (!is_array($rawLine)) {
                throw new OrderRepositoryException(sprintf('Order "%s" contains an invalid line.', $orderNumber));
            }

            $sku = $rawLine['sku'] ?? null;
            if (!is_string($sku) || trim($sku) === '') {
                throw new OrderRepositoryException(sprintf('Order "%s" contains a line without a valid "sku".', $orderNumber));
            }

            $quantity = $rawLine['quantity'] ?? null;
            if (!is_int($quantity) || $quantity <= 0) {
                throw new OrderRepositoryException(sprintf(
                    'Order "%s" line "%s" must have a positive integer "quantity".',
                    $orderNumber,
                    $sku
                ));
            }

            $expectedBatch = $rawLine['expected_batch'] ?? null;
            if ($expectedBatch !== null && !is_string($expectedBatch)) {
                throw new OrderRepositoryException(sprintf(
                    'Order "%s" line "%s" has an invalid "expected_batch".',
                    $orderNumber,
                    $sku
                ));
            }

            if (is_string($expectedBatch) && trim($expectedBatch) === '') {
                $expectedBatch = null;
            }

            $expectedExpirationDate = self::parseOptionalDate($rawLine, 'expected_expiration_date', $orderNumber, $sku);
            $expectedManufacturingDate = self::parseOptionalDate($rawLine, 'expected_manufacturing_date', $orderNumber, $sku);

            $normalizedSku = SkuNormalizer::normalize($sku);
            if (isset($seenSkus[$normalizedSku])) {
                throw new OrderRepositoryException(sprintf(
                    'Order "%s" contains duplicated SKU "%s".',
                    $orderNumber,
                    $sku
                ));
            }

            $seenSkus[$normalizedSku] = true;
            $lines[] = new ExpectedOrderLine($sku, $quantity, $expectedBatch, $expectedExpirationDate, $expectedManufacturingDate);
        }

        return new ExpectedOrder($orderNumber, $lines);
    }

    /**
     * @param array<mixed> $rawLine
     */
    private static function parseOptionalDate(array $rawLine, string $field, string $orderNumber, string $sku): ?string
    {
        $value = $rawLine[$field] ?? null;
        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new OrderRepositoryException(sprintf(
                'Order "%s" line "%s" has an invalid "%s".',
                $orderNumber,
                $sku,
                $field
            ));
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);
        if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
            throw new OrderRepositoryException(sprintf(
                'Order "%s" line "%s" field "%s" must be YYYY-MM-DD or null, got "%s".',
                $orderNumber,
                $sku,
                $field,
                $trimmed
            ));
        }

        return $trimmed;
    }

    private static function normalizeKey(string $value): string
    {
        return strtoupper(trim($value));
    }
}
