<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Extraction;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Extraction\CodeExtractor;
use ScanOrderIa\Extraction\Exception\InvalidConfigException;
use ScanOrderIa\Extraction\ExtractionFactory;
use Symfony\Component\HttpClient\MockHttpClient;

final class ExtractionFactoryTest extends TestCase
{
    public function testFromConfigFileBuildsCodeExtractor(): void
    {
        $extractor = ExtractionFactory::fromConfigFile(
            __DIR__ . '/../../../config/extraction.json',
            new MockHttpClient(),
            'dummy-api-key',
            project: 'test-project',
        );

        self::assertInstanceOf(CodeExtractor::class, $extractor);
    }

    public function testFromConfigFileThrowsOnUnsupportedProvider(): void
    {
        $data = [
            'order_region' => ['x' => 0.40, 'y' => 0.0, 'width' => 0.60, 'height' => 0.50],
            'order_barcode' => ['symbology' => 'CODE-39', 'year_prefix_digits' => 2, 'transition_days_into_new_year' => 30],
            'decoder' => ['binary' => 'zbarimg', 'timeout_seconds' => 10, 'bands' => 10, 'data_matrix_binary' => 'dmtxread', 'data_matrix_timeout_seconds' => 30, 'data_matrix_scan_gap' => 64],
            'ai' => [
                'provider' => 'openai',
                'model' => 'gpt-4',
                'fallback_only' => false,
                'temperature' => 0.0,
                'timeout_seconds' => 30,
            ],
        ];

        $tmpFile = tempnam(sys_get_temp_dir(), 'cfg_');
        self::assertNotFalse($tmpFile);
        file_put_contents($tmpFile, json_encode($data));

        try {
            $this->expectException(InvalidConfigException::class);
            $this->expectExceptionMessage('openai');

            ExtractionFactory::fromConfigFile(
                $tmpFile,
                new MockHttpClient(),
                'dummy-api-key',
            );
        } finally {
            unlink($tmpFile);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function vertexConfigData(string $project): array
    {
        return [
            'order_region' => ['x' => 0.40, 'y' => 0.0, 'width' => 0.60, 'height' => 0.50],
            'order_barcode' => ['symbology' => 'CODE-39', 'year_prefix_digits' => 2, 'transition_days_into_new_year' => 30],
            'decoder' => ['binary' => 'zbarimg', 'timeout_seconds' => 10, 'bands' => 10, 'data_matrix_binary' => 'dmtxread', 'data_matrix_timeout_seconds' => 30, 'data_matrix_scan_gap' => 64],
            'ai' => [
                'provider' => 'vertex',
                'model' => 'gemini-3.8-flash',
                'project' => $project,
                'location' => 'global',
                'enabled' => true,
                'fallback_only' => false,
                'temperature' => 0.0,
                'timeout_seconds' => 30,
            ],
        ];
    }

    public function testFromConfigFileBuildsCodeExtractorForVertexWithConfigProject(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'cfg_');
        self::assertNotFalse($tmpFile);
        file_put_contents($tmpFile, json_encode(self::vertexConfigData('test-project'), JSON_THROW_ON_ERROR));

        try {
            $extractor = ExtractionFactory::fromConfigFile(
                $tmpFile,
                new MockHttpClient(),
                'dummy-api-key',
            );

            self::assertInstanceOf(CodeExtractor::class, $extractor);
        } finally {
            unlink($tmpFile);
        }
    }

    public function testFromConfigFileThrowsWhenVertexProviderHasNoProject(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'cfg_');
        self::assertNotFalse($tmpFile);
        file_put_contents($tmpFile, json_encode(self::vertexConfigData(''), JSON_THROW_ON_ERROR));

        try {
            $this->expectException(InvalidConfigException::class);
            $this->expectExceptionMessage('ai.project');

            ExtractionFactory::fromConfigFile(
                $tmpFile,
                new MockHttpClient(),
                'dummy-api-key',
            );
        } finally {
            unlink($tmpFile);
        }
    }
}
