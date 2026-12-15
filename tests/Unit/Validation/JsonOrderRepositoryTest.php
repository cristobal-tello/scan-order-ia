<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Validation;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Validation\Exception\OrderRepositoryException;
use ScanOrderIa\Validation\JsonOrderRepository;

final class JsonOrderRepositoryTest extends TestCase
{
    private const FIXTURE_PATH = __DIR__ . '/../../fixtures/orders.json';

    public function testLoadsRealFixture(): void
    {
        $repository = new JsonOrderRepository(self::FIXTURE_PATH);

        $order = $repository->findByOrderNumber('265495312');

        self::assertNotNull($order);
        self::assertSame('265495312', $order->orderNumber);
        self::assertCount(1, $order->lines);
        self::assertSame('00730822254878', $order->lines[0]->sku);
        self::assertSame(1, $order->lines[0]->quantity);
        self::assertSame('C4101956', $order->lines[0]->expectedBatch);
    }

    public function testReturnsNullForUnknownOrder(): void
    {
        $repository = new JsonOrderRepository(self::FIXTURE_PATH);

        self::assertNull($repository->findByOrderNumber('999999999'));
    }

    public function testNormalizesOrderNumberOnLookup(): void
    {
        $path = $this->writeTempJson(<<<'JSON'
{
    "orders": {
        "ord-test-001": {
            "order_number": "ord-test-001",
            "customer_reference": "TEST",
            "lines": [
                {"sku": "SKU-A", "quantity": 1, "expected_batch": null}
            ]
        }
    }
}
JSON);

        try {
            $repository = new JsonOrderRepository($path);
            $order = $repository->findByOrderNumber('  ORD-TEST-001  ');

            self::assertNotNull($order);
            self::assertSame('ord-test-001', $order->orderNumber);
        } finally {
            unlink($path);
        }
    }

    public function testNumericOrderNumberIsNotPaddedLikeGtin(): void
    {
        $path = $this->writeTempJson(<<<'JSON'
{
    "orders": {
        "12345678": {
            "order_number": "12345678",
            "customer_reference": "TEST",
            "lines": [
                {"sku": "SKU-A", "quantity": 1, "expected_batch": null}
            ]
        }
    }
}
JSON);

        try {
            $repository = new JsonOrderRepository($path);

            self::assertNotNull($repository->findByOrderNumber(' 12345678 '));
            self::assertNull($repository->findByOrderNumber('00000012345678'));
        } finally {
            unlink($path);
        }
    }

    public function testThrowsWhenFileDoesNotExist(): void
    {
        $this->expectException(OrderRepositoryException::class);

        new JsonOrderRepository(sys_get_temp_dir() . '/missing-orders-' . uniqid('', true) . '.json');
    }

    public function testThrowsWhenJsonIsCorrupt(): void
    {
        $path = $this->writeTempJson('{invalid-json');

        try {
            $this->expectException(OrderRepositoryException::class);

            new JsonOrderRepository($path);
        } finally {
            unlink($path);
        }
    }

    public function testThrowsWhenOrdersKeyIsMissing(): void
    {
        $path = $this->writeTempJson('[]');

        try {
            $this->expectException(OrderRepositoryException::class);

            new JsonOrderRepository($path);
        } finally {
            unlink($path);
        }
    }

    public function testThrowsWhenLineHasNoSku(): void
    {
        $path = $this->writeTempJson(<<<'JSON'
{
    "orders": {
        "ORD-1": {
            "order_number": "ORD-1",
            "lines": [
                {"quantity": 1, "expected_batch": null}
            ]
        }
    }
}
JSON);

        try {
            $this->expectException(OrderRepositoryException::class);

            new JsonOrderRepository($path);
        } finally {
            unlink($path);
        }
    }

    public function testThrowsWhenQuantityIsNotAPositiveInteger(): void
    {
        $path = $this->writeTempJson(<<<'JSON'
{
    "orders": {
        "ORD-1": {
            "order_number": "ORD-1",
            "lines": [
                {"sku": "SKU-A", "quantity": "1", "expected_batch": null}
            ]
        }
    }
}
JSON);

        try {
            $this->expectException(OrderRepositoryException::class);

            new JsonOrderRepository($path);
        } finally {
            unlink($path);
        }
    }

    public function testThrowsWhenDuplicateSkuAppearsInSameOrder(): void
    {
        $path = $this->writeTempJson(<<<'JSON'
{
    "orders": {
        "ORD-1": {
            "order_number": "ORD-1",
            "lines": [
                {"sku": "SKU-A", "quantity": 1, "expected_batch": null},
                {"sku": " sku-a ", "quantity": 1, "expected_batch": null}
            ]
        }
    }
}
JSON);

        try {
            $this->expectException(OrderRepositoryException::class);

            new JsonOrderRepository($path);
        } finally {
            unlink($path);
        }
    }

    public function testThrowsWhenTwoGtinFormsNormalizeToSameSku(): void
    {
        $path = $this->writeTempJson(<<<'JSON'
{
    "orders": {
        "ORD-1": {
            "order_number": "ORD-1",
            "lines": [
                {"sku": "0730822254878", "quantity": 1, "expected_batch": null},
                {"sku": "00730822254878", "quantity": 1, "expected_batch": null}
            ]
        }
    }
}
JSON);

        try {
            $this->expectException(OrderRepositoryException::class);

            new JsonOrderRepository($path);
        } finally {
            unlink($path);
        }
    }

    public function testThrowsWhenTwoOrdersNormalizeToSameKey(): void
    {
        $path = $this->writeTempJson(<<<'JSON'
{
    "orders": {
        "ORD-1": {
            "order_number": "ORD-1",
            "lines": [
                {"sku": "SKU-A", "quantity": 1, "expected_batch": null}
            ]
        },
        "ord-1": {
            "order_number": "ord-1",
            "lines": [
                {"sku": "SKU-B", "quantity": 1, "expected_batch": null}
            ]
        }
    }
}
JSON);

        try {
            $this->expectException(OrderRepositoryException::class);

            new JsonOrderRepository($path);
        } finally {
            unlink($path);
        }
    }

    private function writeTempJson(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'orders_');
        self::assertNotFalse($path);
        file_put_contents($path, $contents);

        return $path;
    }
}
