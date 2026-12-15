<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

use ScanOrderIa\Extraction\Exception\AiParsingException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class GeminiSemanticParser implements SemanticParserInterface
{
    /** @var array<string, mixed> */
    private const SCHEMA = [
        'type' => 'OBJECT',
        'required' => ['products'],
        'properties' => [
            'products' => [
                'type' => 'ARRAY',
                'items' => [
                    'type' => 'OBJECT',
                    'required' => [
                        'sku',
                        'batch_or_serial',
                        'manufacturing_date',
                        'expiration_date',
                        'matched_raw_values',
                        'extra_attributes',
                    ],
                    'properties' => [
                        'sku' => ['type' => 'STRING'],
                        'batch_or_serial' => ['type' => 'STRING', 'nullable' => true],
                        'manufacturing_date' => ['type' => 'STRING', 'nullable' => true],
                        'expiration_date' => ['type' => 'STRING', 'nullable' => true],
                        'matched_raw_values' => [
                            'type' => 'ARRAY',
                            'items' => ['type' => 'STRING'],
                        ],
                        'extra_attributes' => [
                            'type' => 'ARRAY',
                            'items' => [
                                'type' => 'OBJECT',
                                'required' => ['key', 'value'],
                                'properties' => [
                                    'key' => ['type' => 'STRING'],
                                    'value' => ['type' => 'STRING'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $apiKey,
        private readonly string $model = 'gemini-3.8-flash',
        private readonly float $temperature = 0.0,
        private readonly int $timeoutSeconds = 90,
        private readonly string $provider = 'gemini',
        private readonly string $project = '',
        private readonly string $location = 'global',
        private readonly int $maxAttempts = 2,
    ) {
    }

    public function isAiBacked(): bool
    {
        return true;
    }

    private function buildUrl(): string
    {
        if ($this->provider === 'vertex') {
            if (trim($this->project) === '') {
                throw new AiParsingException('Vertex AI provider requires a non-empty project.');
            }

            return sprintf(
                'https://aiplatform.googleapis.com/v1/projects/%s/locations/%s/publishers/google/models/%s:generateContent',
                rawurlencode($this->project),
                rawurlencode($this->location),
                rawurlencode($this->model),
            );
        }

        if ($this->provider !== 'gemini') {
            throw new AiParsingException(sprintf('Unsupported AI provider: "%s".', $this->provider));
        }

        return sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent',
            rawurlencode($this->model),
        );
    }

    /**
     * @param list<RawDecodedCode> $rawCodes
     * @return list<ExtractedProduct>
     */
    public function parseProducts(array $rawCodes, string $imagePath): array
    {
        if (trim($this->apiKey) === '') {
            throw new AiParsingException('GEMINI_API_KEY is not configured or is empty.');
        }

        if (!file_exists($imagePath) || !is_readable($imagePath)) {
            throw new AiParsingException(sprintf('Image file does not exist or is not readable: %s', $imagePath));
        }

        $imageData = file_get_contents($imagePath);
        if ($imageData === false) {
            throw new AiParsingException(sprintf('Failed to read image file: %s', $imagePath));
        }

        $imageBase64 = base64_encode($imageData);

        $rawCodesArray = array_map(fn (RawDecodedCode $code) => [
            'symbology' => $code->symbology,
            'data' => $code->data,
            'centerY' => $code->centerY,
        ], $rawCodes);

        $prompt = sprintf(
            'Analyze the provided image of optical products (contact lenses, care solutions, lens cases, etc.). ' .
            'The raw decoded barcodes and 2D codes detected by the deterministic decoder are: %s. ' .
            'Consolidate matching barcodes/2D codes belonging to the same product, normalize manufacturing and expiration dates to ISO-8601 (YYYY-MM-DD), extract SKU, batch or serial numbers, and any extra optical attributes (such as power, base curve, diameter, volume, pack size). ' .
            'Read GS1 element strings exactly as printed. The date next to a factory/manufacturing symbol with (11) is the manufacturing date; (17) is the expiration date. Never use the large human-readable date next to a factory symbol as the expiration date. Do not estimate or add a shelf life: if (11) or (17) is not legible, set manufacturing_date or expiration_date to null instead of guessing. ' .
            'The product codes on the boxes are Data Matrix (2D), although the customer calls them QR. ' .
            'If a GS1 (01) GTIN is visible in a barcode or Data Matrix code, use it as the SKU (padded to GTIN-14 if needed) instead of the human-readable EAN/UPC number. Transcribe its digits one by one, keeping all leading zeros, and do not add, remove or reorder digits. ' .
            'If a GS1 (17) expiration date or (10) batch is visible in a barcode or Data Matrix code, use those values. ' .
            'Only extract product information from barcodes and 2D Data Matrix codes. Do not read printed text, prescriptions, invoices, or any other non-barcode content. ' .
            'If no product barcodes or Data Matrix codes are detected, return an empty products array. ' .
            'Include the power, addition, base curve, diameter and pack size in extra_attributes when available from the decoded codes.',
            json_encode($rawCodesArray, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );

        $url = $this->buildUrl();

        $payload = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        ['text' => $prompt],
                        [
                            'inlineData' => [
                                'mimeType' => 'image/jpeg',
                                'data' => $imageBase64,
                            ],
                        ],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => $this->temperature,
                'mediaResolution' => 'MEDIA_RESOLUTION_HIGH',
                'responseMimeType' => 'application/json',
                'responseSchema' => self::SCHEMA,
            ],
        ];

        $content = '';
        $attempt = 0;
        while (true) {
            $attempt++;

            try {
                $response = $this->httpClient->request('POST', $url, [
                    'headers' => [
                        'x-goog-api-key' => $this->apiKey,
                        'Content-Type' => 'application/json',
                    ],
                    'json' => $payload,
                    'timeout' => $this->timeoutSeconds,
                ]);

                $statusCode = $response->getStatusCode();
                $content = $response->getContent(false);

                if ($statusCode !== 200) {
                    throw new AiParsingException(sprintf('Gemini API returned status %d: %s', $statusCode, $content));
                }

                break;
            } catch (TransportExceptionInterface $e) {
                if ($attempt >= $this->maxAttempts) {
                    throw new AiParsingException(
                        sprintf(
                            'Gemini API transport error after %d attempt(s): %s',
                            $attempt,
                            $e->getMessage(),
                        ),
                        0,
                        $e,
                    );
                }
            }
        }

        /** @var mixed $decoded */
        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            throw new AiParsingException('Gemini API returned invalid JSON response.');
        }

        /** @var mixed $candidates */
        $candidates = $decoded['candidates'] ?? null;
        if (!is_array($candidates) || empty($candidates)) {
            throw new AiParsingException('Gemini API response missing candidates.');
        }

        /** @var mixed $firstCandidate */
        $firstCandidate = $candidates[0];
        /** @var mixed $parts */
        $parts = is_array($firstCandidate) ? ($firstCandidate['content']['parts'] ?? null) : null;
        if (!is_array($parts) || empty($parts)) {
            throw new AiParsingException('Gemini API response candidate missing content parts.');
        }

        $textPart = null;
        foreach ($parts as $part) {
            if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                $textPart = $part['text'];
                break;
            }
        }
        if (!is_string($textPart)) {
            throw new AiParsingException('Gemini API response text part is missing or not a string.');
        }

        /** @var mixed $parsedJson */
        $parsedJson = json_decode($textPart, true);
        if (!is_array($parsedJson) || !isset($parsedJson['products']) || !is_array($parsedJson['products'])) {
            throw new AiParsingException('Gemini API structured response missing "products" array.');
        }

        $rawCodesByData = [];
        foreach ($rawCodes as $code) {
            $rawCodesByData[$code->data] = $code;
        }

        $products = [];
        /** @var mixed $item */
        foreach ($parsedJson['products'] as $item) {
            if (!is_array($item)) {
                continue;
            }

            $sku = is_string($item['sku'] ?? null) ? $item['sku'] : '';
            if ($sku === '') {
                continue;
            }

            $batchOrSerial = is_string($item['batch_or_serial'] ?? null) ? $item['batch_or_serial'] : null;
            $manufacturingDate = is_string($item['manufacturing_date'] ?? null) ? $item['manufacturing_date'] : null;
            $expirationDate = is_string($item['expiration_date'] ?? null) ? $item['expiration_date'] : null;

            if ($manufacturingDate !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $manufacturingDate)) {
                $manufacturingDate = null;
            }
            if ($expirationDate !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expirationDate)) {
                $expirationDate = null;
            }

            /** @var mixed $matchedValues */
            $matchedValues = $item['matched_raw_values'] ?? [];
            $matchedRawCodes = [];
            if (is_array($matchedValues)) {
                foreach ($matchedValues as $val) {
                    if (is_string($val) && isset($rawCodesByData[$val])) {
                        $matchedRawCodes[] = $rawCodesByData[$val];
                    }
                }
            }

            /** @var mixed $extraAttrsList */
            $extraAttrsList = $item['extra_attributes'] ?? [];
            $safeExtraAttrs = [];
            if (is_array($extraAttrsList)) {
                foreach ($extraAttrsList as $attr) {
                    if (is_array($attr) && isset($attr['key'], $attr['value']) && is_string($attr['key']) && is_scalar($attr['value'])) {
                        $safeExtraAttrs[$attr['key']] = $attr['value'];
                    }
                }
            }

            $products[] = new ExtractedProduct(
                sku: $sku,
                batchOrSerial: $batchOrSerial,
                manufacturingDate: $manufacturingDate,
                expirationDate: $expirationDate,
                rawCodes: $matchedRawCodes,
                extraAttributes: $safeExtraAttrs,
            );
        }

        return $products;
    }
}
