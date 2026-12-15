<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Extraction;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Extraction\Exception\AiParsingException;
use ScanOrderIa\Extraction\GeminiSemanticParser;
use ScanOrderIa\Extraction\RawDecodedCode;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GeminiSemanticParserTest extends TestCase
{
    private string $tempImage;

    protected function setUp(): void
    {
        $tempImage = tempnam(sys_get_temp_dir(), 'test_img_');
        self::assertNotFalse($tempImage);
        file_put_contents($tempImage, 'fake jpeg content');
        $this->tempImage = $tempImage;
    }

    protected function tearDown(): void
    {
        if (file_exists($this->tempImage)) {
            unlink($this->tempImage);
        }
    }

    public function testParseProductsSuccessfullyWithRequestAssertionsAndBinding(): void
    {
        $rawCodes = [
            new RawDecodedCode('CODE-128', 'CODE1', 100),
            new RawDecodedCode('QR-Code', 'CODE2', 200),
            new RawDecodedCode('CODE-39', 'CODE3', 300),
        ];

        $geminiResponseJson = json_encode([
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            [
                                'text' => json_encode([
                                    'products' => [
                                        [
                                            'sku' => 'SKU12345',
                                            'batch_or_serial' => 'LOT001',
                                            'manufacturing_date' => '2026-01-01',
                                            'expiration_date' => '2030-01-01',
                                            'matched_raw_values' => ['CODE1', 'CODE2'],
                                            'extra_attributes' => [
                                                ['key' => 'power', 'value' => '-2.25'],
                                            ],
                                        ],
                                    ],
                                ]),
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($geminiResponseJson) {
            self::assertSame('POST', $method);
            self::assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-3.8-flash:generateContent', $url);

            /** @var array<string, string|list<string>> $headers */
            $headers = $options['headers'] ?? [];
            $apiKeyHeader = null;
            foreach ($headers as $header) {
                if (is_string($header) && str_starts_with(strtolower($header), 'x-goog-api-key:')) {
                    $apiKeyHeader = trim(substr($header, strlen('x-goog-api-key:')));
                }
            }
            if ($apiKeyHeader === null && isset($headers['x-goog-api-key'])) {
                $apiKeyHeader = is_array($headers['x-goog-api-key']) ? $headers['x-goog-api-key'][0] : $headers['x-goog-api-key'];
            }
            self::assertSame('my-super-secret-key', $apiKeyHeader);

            /** @var array<string, mixed>|null $jsonBody */
            $jsonBody = json_decode((string) ($options['body'] ?? ''), true);
            self::assertIsArray($jsonBody);
            self::assertArrayHasKey('contents', $jsonBody);
            /** @var mixed $contents */
            $contents = $jsonBody['contents'];
            self::assertIsArray($contents);
            /** @var mixed $firstContent */
            $firstContent = $contents[0] ?? null;
            self::assertIsArray($firstContent);
            self::assertSame('user', $firstContent['role'] ?? null);
            self::assertArrayHasKey('generationConfig', $jsonBody);
            /** @var array<string, mixed> $genConfig */
            $genConfig = $jsonBody['generationConfig'];
            /** @var array<string, mixed> $respSchema */
            $respSchema = $genConfig['responseSchema'];
            self::assertSame('OBJECT', $respSchema['type']);

            return new MockResponse($geminiResponseJson ?: '', ['http_code' => 200]);
        });

        $parser = new GeminiSemanticParser($httpClient, 'my-super-secret-key');
        $products = $parser->parseProducts($rawCodes, $this->tempImage);

        self::assertTrue($parser->isAiBacked());

        self::assertCount(1, $products);
        self::assertSame('SKU12345', $products[0]->sku);
        self::assertSame('-2.25', $products[0]->extraAttributes['power']);
        // Binding 3/2: passed 3 raw codes, matched 2
        self::assertCount(2, $products[0]->rawCodes);
        self::assertSame('CODE1', $products[0]->rawCodes[0]->data);
        self::assertSame('CODE2', $products[0]->rawCodes[1]->data);
    }

    public function testParseProductsVisualFallbackWithEmptyRawCodes(): void
    {
        $geminiResponseJson = json_encode([
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            [
                                'text' => json_encode([
                                    'products' => [
                                        [
                                            'sku' => 'VISUAL-SKU',
                                            'batch_or_serial' => 'VISUAL-LOT',
                                            'manufacturing_date' => '2026-02-01',
                                            'expiration_date' => '2028-02-01',
                                            'matched_raw_values' => [],
                                            'extra_attributes' => [],
                                        ],
                                    ],
                                ]),
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $httpClient = new MockHttpClient([
            new MockResponse($geminiResponseJson ?: '', ['http_code' => 200]),
        ]);

        $parser = new GeminiSemanticParser($httpClient, 'fake-api-key');
        $products = $parser->parseProducts([], $this->tempImage);

        self::assertCount(1, $products);
        self::assertSame('VISUAL-SKU', $products[0]->sku);
        self::assertEmpty($products[0]->rawCodes);
    }

    public function testThrowsExceptionOnTimeout(): void
    {
        $httpClient = new MockHttpClient(function () {
            throw new TransportException('Connection timed out');
        });

        $parser = new GeminiSemanticParser($httpClient, 'fake-api-key');

        $this->expectException(AiParsingException::class);
        $this->expectExceptionMessage('transport error');
        $parser->parseProducts([], $this->tempImage);
    }

    public function testRetriesTransportErrorAndSucceedsOnSecondAttempt(): void
    {
        $geminiResponseJson = json_encode([
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            [
                                'text' => json_encode([
                                    'products' => [
                                        [
                                            'sku' => 'RETRY-SKU',
                                            'batch_or_serial' => null,
                                            'manufacturing_date' => null,
                                            'expiration_date' => null,
                                            'matched_raw_values' => [],
                                            'extra_attributes' => [],
                                        ],
                                    ],
                                ]),
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $attempts = 0;
        $httpClient = new MockHttpClient(function () use (&$attempts, $geminiResponseJson) {
            $attempts++;
            if ($attempts === 1) {
                throw new TransportException('Idle timeout reached');
            }

            return new MockResponse($geminiResponseJson ?: '', ['http_code' => 200]);
        });

        $parser = new GeminiSemanticParser($httpClient, 'fake-api-key', maxAttempts: 2);
        $products = $parser->parseProducts([], $this->tempImage);

        self::assertSame(2, $attempts);
        self::assertCount(1, $products);
        self::assertSame('RETRY-SKU', $products[0]->sku);
    }

    public function testGivesUpAfterMaxAttemptsOnPersistentTransportError(): void
    {
        $attempts = 0;
        $httpClient = new MockHttpClient(function () use (&$attempts) {
            $attempts++;
            throw new TransportException('Idle timeout reached');
        });

        $parser = new GeminiSemanticParser($httpClient, 'fake-api-key', maxAttempts: 3);

        try {
            $parser->parseProducts([], $this->tempImage);
            self::fail('Expected AiParsingException.');
        } catch (AiParsingException $e) {
            self::assertSame(3, $attempts);
            self::assertStringContainsString('transport error', $e->getMessage());
            self::assertStringContainsString('3 attempt', $e->getMessage());
        }
    }

    public function testDoesNotRetryHttpErrors(): void
    {
        $attempts = 0;
        $httpClient = new MockHttpClient(function () use (&$attempts) {
            $attempts++;

            return new MockResponse('Internal Server Error', ['http_code' => 500]);
        });

        $parser = new GeminiSemanticParser($httpClient, 'fake-api-key', maxAttempts: 3);

        try {
            $parser->parseProducts([], $this->tempImage);
            self::fail('Expected AiParsingException.');
        } catch (AiParsingException $e) {
            self::assertSame(1, $attempts);
            self::assertStringContainsString('500', $e->getMessage());
        }
    }

    public function testThrowsExceptionOnHttpError429(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse('Rate limit exceeded', ['http_code' => 429]),
        ]);

        $parser = new GeminiSemanticParser($httpClient, 'fake-api-key');

        $this->expectException(AiParsingException::class);
        $parser->parseProducts([], $this->tempImage);
    }

    public function testThrowsExceptionOnHttpError500(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse('Internal Server Error', ['http_code' => 500]),
        ]);

        $parser = new GeminiSemanticParser($httpClient, 'fake-api-key');

        $this->expectException(AiParsingException::class);
        $parser->parseProducts([], $this->tempImage);
    }

    public function testThrowsExceptionOnInvalidJsonApiResponse(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse('not json at all', ['http_code' => 200]),
        ]);

        $parser = new GeminiSemanticParser($httpClient, 'fake-api-key');

        $this->expectException(AiParsingException::class);
        $parser->parseProducts([], $this->tempImage);
    }

    public function testThrowsExceptionOnMissingProductsKeyInStructuredResponse(): void
    {
        $geminiResponseJson = json_encode([
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            [
                                'text' => json_encode(['wrong_key' => []]),
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $httpClient = new MockHttpClient([
            new MockResponse($geminiResponseJson ?: '', ['http_code' => 200]),
        ]);

        $parser = new GeminiSemanticParser($httpClient, 'fake-api-key');

        $this->expectException(AiParsingException::class);
        $parser->parseProducts([], $this->tempImage);
    }

    public function testThrowsExceptionOnEmptyApiKey(): void
    {
        $httpClient = new MockHttpClient([]);
        $parser = new GeminiSemanticParser($httpClient, '');

        $this->expectException(AiParsingException::class);
        $parser->parseProducts([], $this->tempImage);
    }

    public function testThrowsExceptionOnNonExistentImage(): void
    {
        $httpClient = new MockHttpClient([]);
        $parser = new GeminiSemanticParser($httpClient, 'key');

        $this->expectException(AiParsingException::class);
        $parser->parseProducts([], '/non/existent/image.jpg');
    }

    public function testUsesVertexEndpointAndUserRoleWhenProviderIsVertex(): void
    {
        $geminiResponseJson = json_encode([
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            [
                                'text' => json_encode([
                                    'products' => [
                                        [
                                            'sku' => 'SKU-VERTEX',
                                            'batch_or_serial' => 'LOT-VERTEX',
                                            'manufacturing_date' => '2026-03-01',
                                            'expiration_date' => '2030-03-01',
                                            'matched_raw_values' => [],
                                            'extra_attributes' => [],
                                        ],
                                    ],
                                ]),
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($geminiResponseJson) {
            self::assertSame('POST', $method);
            self::assertSame(
                'https://aiplatform.googleapis.com/v1/projects/test-project/locations/global/publishers/google/models/gemini-3.8-flash:generateContent',
                $url
            );

            /** @var array<string, mixed>|null $jsonBody */
            $jsonBody = json_decode((string) ($options['body'] ?? ''), true);
            self::assertIsArray($jsonBody);
            /** @var mixed $contents */
            $contents = $jsonBody['contents'] ?? null;
            self::assertIsArray($contents);
            /** @var mixed $firstContent */
            $firstContent = $contents[0] ?? null;
            self::assertIsArray($firstContent);
            self::assertSame('user', $firstContent['role'] ?? null);

            return new MockResponse($geminiResponseJson ?: '', ['http_code' => 200]);
        });

        $parser = new GeminiSemanticParser(
            httpClient: $httpClient,
            apiKey: 'my-super-secret-key',
            model: 'gemini-3.8-flash',
            provider: 'vertex',
            project: 'test-project',
            location: 'global',
        );

        $products = $parser->parseProducts([], $this->tempImage);

        self::assertCount(1, $products);
        self::assertSame('SKU-VERTEX', $products[0]->sku);
    }

    public function testVertexProviderWithoutProjectThrows(): void
    {
        $httpClient = new MockHttpClient([]);
        $parser = new GeminiSemanticParser(
            httpClient: $httpClient,
            apiKey: 'my-super-secret-key',
            model: 'gemini-3.8-flash',
            provider: 'vertex',
            project: '',
        );

        $this->expectException(AiParsingException::class);
        $this->expectExceptionMessage('project');
        $parser->parseProducts([], $this->tempImage);
    }
}
