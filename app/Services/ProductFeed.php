<?php

namespace App\Services;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class ProductFeed
{
    private const FIELD_CANDIDATES = [
        'id' => ['id', 'product_id', 'article_id', 'item_id', 'sku', 'code', 'articlenumber', 'article_number', 'part_number', 'partnumber'],
        'name' => ['name', 'title', 'product_name', 'productname', 'article', 'article_name', 'description_short', 'short_description', 'bezeichnung', 'label'],
        'description' => ['description', 'long_description', 'details', 'info', 'body', 'text', 'content'],
        'price' => ['price', 'amount', 'sale_price', 'sales_price', 'gross_price', 'net_price', 'preis', 'uvp'],
        'image' => ['image', 'image_url', 'imageurl', 'picture', 'picture_url', 'photo', 'thumbnail', 'thumb', 'img', 'media_url'],
        'brand' => ['brand', 'manufacturer', 'make', 'vendor', 'producer'],
        'category' => ['category', 'type', 'group', 'product_group', 'productgroup', 'family'],
        'availability' => ['availability', 'stock', 'status', 'delivery', 'available'],
    ];

    public function all(): array
    {
        $feedUrl = (string) config('services.euras.feed_url');

        try {
            $response = Http::timeout(8)
                ->connectTimeout(3)
                ->acceptJson()
                ->get($feedUrl);

            if (! $response->successful()) {
                throw new \RuntimeException("Feed returned HTTP {$response->status()}.");
            }

            $payload = $this->parseBody($response->body());
            $rows = $this->extractProductRows($payload);
            $products = $this->normalizeProducts($rows, $feedUrl);

            if ($products === []) {
                throw new \RuntimeException('Feed did not contain recognizable products.');
            }

            return [
                'products' => $products,
                'source' => 'remote',
                'fetched_at' => now()->toISOString(),
            ];
        } catch (Throwable $exception) {
            return [
                'products' => $this->fallbackProducts(),
                'source' => 'fallback',
                'message' => 'The live feed is unavailable right now, so sample products are shown.',
                'fetched_at' => now()->toISOString(),
            ];
        }
    }

    private function parseBody(string $body): array
    {
        $decoded = json_decode($body, true);

        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        if (! function_exists('simplexml_load_string')) {
            return [];
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $xml) {
            return [];
        }

        $decodedXml = json_decode(json_encode($xml), true);

        return is_array($decodedXml) ? $decodedXml : [];
    }

    private function extractProductRows(mixed $payload): array
    {
        if (! is_array($payload)) {
            return [];
        }

        if ($this->isListOfArrays($payload)) {
            return $payload;
        }

        foreach (['products', 'product', 'items', 'item', 'data', 'records', 'articles', 'article', 'results'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                $rows = $this->extractProductRows($payload[$key]);

                if ($rows !== []) {
                    return $rows;
                }
            }
        }

        if ($this->looksLikeProduct($payload)) {
            return [$payload];
        }

        foreach ($payload as $value) {
            if (is_array($value)) {
                $rows = $this->extractProductRows($value);

                if ($rows !== []) {
                    return $rows;
                }
            }
        }

        return [];
    }

    private function isListOfArrays(array $value): bool
    {
        return array_is_list($value)
            && $value !== []
            && collect($value)->every(fn ($row) => is_array($row));
    }

    private function looksLikeProduct(array $row): bool
    {
        $flat = $this->flattenScalarFields($row);
        $keys = array_keys($flat);

        foreach (array_merge(...array_values(self::FIELD_CANDIDATES)) as $candidate) {
            if (in_array($this->normalizeKey($candidate), $keys, true)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeProducts(array $rows, string $feedUrl): array
    {
        return collect($rows)
            ->map(fn (array $row) => $this->normalizeProduct($row, $feedUrl))
            ->filter()
            ->values()
            ->all();
    }

    private function normalizeProduct(array $row, string $feedUrl): ?array
    {
        $flat = $this->flattenScalarFields($row);

        if ($flat === []) {
            return null;
        }

        $id = $this->firstField($flat, self::FIELD_CANDIDATES['id']);
        $name = $this->firstField($flat, self::FIELD_CANDIDATES['name']);
        $description = $this->firstField($flat, self::FIELD_CANDIDATES['description']);
        $price = $this->firstField($flat, self::FIELD_CANDIDATES['price']);
        $image = $this->resolveImage($this->firstField($flat, self::FIELD_CANDIDATES['image']), $feedUrl);
        $brand = $this->firstField($flat, self::FIELD_CANDIDATES['brand']);
        $category = $this->firstField($flat, self::FIELD_CANDIDATES['category']);
        $availability = $this->firstField($flat, self::FIELD_CANDIDATES['availability']);

        $id ??= sha1(json_encode($row, JSON_THROW_ON_ERROR));
        $name ??= $description ?? $brand ?? $category ?? "Product {$id}";

        return [
            'id' => (string) $id,
            'name' => $this->cleanText($name),
            'description' => $this->cleanText($description),
            'price' => $this->cleanText($price),
            'image' => $image,
            'brand' => $this->cleanText($brand),
            'category' => $this->cleanText($category),
            'availability' => $this->cleanText($availability),
            'details' => $this->detailsFor($flat, [$id, $name, $description, $price, $image, $brand, $category, $availability]),
        ];
    }

    private function flattenScalarFields(array $row): array
    {
        $fields = [];

        foreach (Arr::dot($row) as $key => $value) {
            if (! is_scalar($value)) {
                continue;
            }

            $value = trim((string) $value);

            if ($value === '') {
                continue;
            }

            $normalizedKey = $this->normalizeKey((string) $key);
            $lastKey = $this->normalizeKey(Str::afterLast((string) $key, '.'));

            $fields[$normalizedKey] ??= [
                'label' => (string) $key,
                'value' => $value,
            ];

            $fields[$lastKey] ??= [
                'label' => (string) $key,
                'value' => $value,
            ];
        }

        return $fields;
    }

    private function firstField(array $flat, array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            $key = $this->normalizeKey($candidate);

            if (isset($flat[$key])) {
                return $flat[$key]['value'];
            }
        }

        return null;
    }

    private function detailsFor(array $flat, array $alreadyUsed): array
    {
        $used = collect($alreadyUsed)
            ->filter()
            ->map(fn ($value) => $this->cleanComparable((string) $value))
            ->all();

        return collect($flat)
            ->reject(fn (array $field, string $key) => str_contains($key, 'image') || str_contains($key, 'url'))
            ->reject(fn (array $field) => in_array($this->cleanComparable($field['value']), $used, true))
            ->unique(fn (array $field) => $this->cleanComparable($field['value']))
            ->take(8)
            ->map(fn (array $field) => [
                'label' => Str::headline(Str::afterLast($field['label'], '.')),
                'value' => $this->cleanText($field['value']),
            ])
            ->values()
            ->all();
    }

    private function resolveImage(?string $image, string $feedUrl): ?string
    {
        $image = $this->cleanText($image);

        if (! $image) {
            return null;
        }

        if (str_starts_with($image, '//')) {
            return 'https:'.$image;
        }

        if (filter_var($image, FILTER_VALIDATE_URL)) {
            return $image;
        }

        $base = parse_url($feedUrl);

        if (! isset($base['scheme'], $base['host'])) {
            return $image;
        }

        if (str_starts_with($image, '/')) {
            return "{$base['scheme']}://{$base['host']}{$image}";
        }

        $directory = Str::beforeLast($base['path'] ?? '/', '/');

        return "{$base['scheme']}://{$base['host']}{$directory}/{$image}";
    }

    private function cleanText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5));

        return $value === '' ? null : preg_replace('/\s+/', ' ', $value);
    }

    private function cleanComparable(string $value): string
    {
        return Str::lower((string) $this->cleanText($value));
    }

    private function normalizeKey(string $key): string
    {
        return preg_replace('/[^a-z0-9]/', '', Str::lower($key));
    }

    private function fallbackProducts(): array
    {
        return [
            [
                'id' => 'sample-control-module',
                'name' => 'Control Module QX-210',
                'description' => 'Replacement control board for appliance diagnostics and repair workflows.',
                'price' => 'EUR 89.00',
                'image' => null,
                'brand' => 'EURAS Sample',
                'category' => 'Electronics',
                'availability' => 'In stock',
                'details' => [
                    ['label' => 'Part Number', 'value' => 'QX-210'],
                    ['label' => 'Warranty', 'value' => '12 months'],
                ],
            ],
            [
                'id' => 'sample-drain-pump',
                'name' => 'Drain Pump Assembly',
                'description' => 'Compact replacement pump assembly for service technicians.',
                'price' => 'EUR 42.50',
                'image' => null,
                'brand' => 'EURAS Sample',
                'category' => 'Appliance Parts',
                'availability' => 'Ships in 2 days',
                'details' => [
                    ['label' => 'Voltage', 'value' => '230 V'],
                    ['label' => 'Connector', 'value' => 'Two pin'],
                ],
            ],
            [
                'id' => 'sample-door-seal',
                'name' => 'Door Seal Gasket',
                'description' => 'Flexible gasket designed for a clean seal during wash cycles.',
                'price' => 'EUR 24.95',
                'image' => null,
                'brand' => 'EURAS Sample',
                'category' => 'Seals',
                'availability' => 'In stock',
                'details' => [
                    ['label' => 'Material', 'value' => 'EPDM rubber'],
                    ['label' => 'Diameter', 'value' => '320 mm'],
                ],
            ],
            [
                'id' => 'sample-heating-element',
                'name' => 'Heating Element 1800W',
                'description' => 'Service replacement heating element for fast temperature recovery.',
                'price' => 'EUR 57.20',
                'image' => null,
                'brand' => 'EURAS Sample',
                'category' => 'Heating',
                'availability' => 'Limited stock',
                'details' => [
                    ['label' => 'Power', 'value' => '1800 W'],
                    ['label' => 'Sensor Port', 'value' => 'Included'],
                ],
            ],
            [
                'id' => 'sample-filter-kit',
                'name' => 'Precision Filter Kit',
                'description' => 'Multi-pack replacement filters for maintenance jobs.',
                'price' => 'EUR 18.40',
                'image' => null,
                'brand' => 'EURAS Sample',
                'category' => 'Filters',
                'availability' => 'In stock',
                'details' => [
                    ['label' => 'Pack Size', 'value' => '4 pieces'],
                    ['label' => 'Use Case', 'value' => 'Routine maintenance'],
                ],
            ],
            [
                'id' => 'sample-sensor-probe',
                'name' => 'Temperature Sensor Probe',
                'description' => 'NTC sensor probe for accurate temperature readings.',
                'price' => 'EUR 15.75',
                'image' => null,
                'brand' => 'EURAS Sample',
                'category' => 'Sensors',
                'availability' => 'In stock',
                'details' => [
                    ['label' => 'Resistance', 'value' => '10 kOhm'],
                    ['label' => 'Lead Length', 'value' => '450 mm'],
                ],
            ],
        ];
    }
}
