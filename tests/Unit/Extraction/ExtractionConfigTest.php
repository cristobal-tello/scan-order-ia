<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Extraction;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Extraction\Exception\InvalidConfigException;
use ScanOrderIa\Extraction\ExtractionConfig;

final class ExtractionConfigTest extends TestCase
{
    /**
     * @return array{
     *     order_region: array{x: float, y: float, width: float, height: float},
     *     order_barcode: array{symbology: string, year_prefix_digits: int, transition_days_into_new_year: int},
     *     decoder: array{binary: string, timeout_seconds: int, bands: int, data_matrix_binary: string, data_matrix_timeout_seconds: int, data_matrix_scan_gap: int},
     *     ai: array{provider: string, model: string, enabled: bool, fallback_only: bool, temperature: float, timeout_seconds: int}
     * }
     */
    private static function validData(): array
    {
        return [
            'order_region' => [
                'x' => 0.40,
                'y' => 0.0,
                'width' => 0.60,
                'height' => 0.50,
            ],
            'order_barcode' => [
                'symbology' => 'CODE-39',
                'year_prefix_digits' => 2,
                'transition_days_into_new_year' => 30,
            ],
            'decoder' => [
                'binary' => 'zbarimg',
                'timeout_seconds' => 10,
                'bands' => 10,
                'data_matrix_binary' => 'dmtxread',
                'data_matrix_timeout_seconds' => 30,
                'data_matrix_scan_gap' => 64,
            ],
            'ai' => [
                'provider' => 'gemini',
                'model' => 'gemini-3.8-flash',
                'enabled' => true,
                'fallback_only' => false,
                'temperature' => 0.0,
                'timeout_seconds' => 30,
            ],
        ];
    }

    public function testFromArrayWithValidData(): void
    {
        $config = ExtractionConfig::fromArray(self::validData());

        self::assertSame(0.40, $config->orderRegionX);
        self::assertSame(0.0, $config->orderRegionY);
        self::assertSame(0.60, $config->orderRegionWidth);
        self::assertSame(0.50, $config->orderRegionHeight);

        self::assertSame('CODE-39', $config->orderBarcodeSymbology);
        self::assertSame(2, $config->yearPrefixDigits);
        self::assertSame(30, $config->transitionDays);

        self::assertSame('zbarimg', $config->decoderBinary);
        self::assertSame(10, $config->decoderTimeoutSeconds);
        self::assertSame(10, $config->decoderBands);
        self::assertSame('dmtxread', $config->decoderDataMatrixBinary);
        self::assertSame(30, $config->decoderDataMatrixTimeoutSeconds);
        self::assertSame(64, $config->decoderDataMatrixScanGap);

        self::assertSame('gemini', $config->aiProvider);
        self::assertSame('gemini-3.8-flash', $config->aiModel);
        self::assertSame('', $config->aiProject);
        self::assertSame('global', $config->aiLocation);
        self::assertTrue($config->aiEnabled);
        self::assertFalse($config->aiFallbackOnly);
        self::assertSame(0.0, $config->aiTemperature);
        self::assertSame(30, $config->aiTimeoutSeconds);
    }

    public function testAiIsEnabledByDefaultWhenKeyIsMissing(): void
    {
        $data = self::validData();
        unset($data['ai']['enabled']);

        $config = ExtractionConfig::fromArray($data);

        self::assertTrue($config->aiEnabled);
    }

    public function testAiCanBeDisabledExplicitly(): void
    {
        $data = self::validData();
        $data['ai']['enabled'] = false;

        $config = ExtractionConfig::fromArray($data);

        self::assertFalse($config->aiEnabled);
    }

    public function testAiProjectAndLocationCanBeConfigured(): void
    {
        $data = self::validData();
        $data['ai'] = array_merge($data['ai'], [
            'project' => 'my-project',
            'location' => 'us-central1',
        ]);

        $config = ExtractionConfig::fromArray($data);

        self::assertSame('my-project', $config->aiProject);
        self::assertSame('us-central1', $config->aiLocation);
    }

    public function testAiEnabledMustBeBoolean(): void
    {
        $data = self::validData();
        $data['ai']['enabled'] = 'false';

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('ai.enabled');

        ExtractionConfig::fromArray($data);
    }

    public function testFromFileWithRealConfig(): void
    {
        $config = ExtractionConfig::fromFile(__DIR__ . '/../../../config/extraction.json');

        self::assertSame('CODE-39', $config->orderBarcodeSymbology);
        self::assertSame('vertex', $config->aiProvider);
        self::assertSame('', $config->aiProject);
        self::assertSame('global', $config->aiLocation);
    }

    public function testFromFileThrowsOnMissingFile(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('not found');

        ExtractionConfig::fromFile('/no/existe.json');
    }

    public function testFromFileThrowsOnInvalidJson(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'cfg_');
        self::assertNotFalse($tmpFile);
        file_put_contents($tmpFile, '{broken');

        try {
            $this->expectException(InvalidConfigException::class);
            $this->expectExceptionMessage('Invalid JSON');

            ExtractionConfig::fromFile($tmpFile);
        } finally {
            unlink($tmpFile);
        }
    }

    public function testOrderRegionXAboveRange(): void
    {
        $data = self::validData();
        $data['order_region'] = array_merge($data['order_region'], ['x' => 1.5]);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('order_region.x');

        ExtractionConfig::fromArray($data);
    }

    public function testOrderRegionXNegative(): void
    {
        $data = self::validData();
        $data['order_region'] = array_merge($data['order_region'], ['x' => -0.1]);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('order_region.x');

        ExtractionConfig::fromArray($data);
    }

    public function testDecoderBandsZero(): void
    {
        $data = self::validData();
        $data['decoder'] = array_merge($data['decoder'], ['bands' => 0]);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('decoder.bands');

        ExtractionConfig::fromArray($data);
    }

    public function testDecoderBinaryEmpty(): void
    {
        $data = self::validData();
        $data['decoder'] = array_merge($data['decoder'], ['binary' => '']);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('decoder.binary');

        ExtractionConfig::fromArray($data);
    }

    public function testDecoderDataMatrixBinaryEmpty(): void
    {
        $data = self::validData();
        $data['decoder'] = array_merge($data['decoder'], ['data_matrix_binary' => '']);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('decoder.data_matrix_binary');

        ExtractionConfig::fromArray($data);
    }

    public function testDecoderDataMatrixScanGapZero(): void
    {
        $data = self::validData();
        $data['decoder'] = array_merge($data['decoder'], ['data_matrix_scan_gap' => 0]);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('decoder.data_matrix_scan_gap');

        ExtractionConfig::fromArray($data);
    }

    public function testAiTemperatureAboveRange(): void
    {
        $data = self::validData();
        $data['ai'] = array_merge($data['ai'], ['temperature' => 3.0]);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('ai.temperature');

        ExtractionConfig::fromArray($data);
    }

    public function testAiProviderEmpty(): void
    {
        $data = self::validData();
        $data['ai'] = array_merge($data['ai'], ['provider' => '']);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('ai.provider');

        ExtractionConfig::fromArray($data);
    }

    public function testMissingAiSection(): void
    {
        $data = self::validData();
        unset($data['ai']);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('ai');

        ExtractionConfig::fromArray($data);
    }
}
