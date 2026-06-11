<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductFeedTest extends TestCase
{
    public function test_product_feed_endpoint_normalizes_remote_products(): void
    {
        Config::set('services.euras.feed_url', 'https://example.test/feed');

        Http::fake([
            'https://example.test/feed' => Http::response([
                'products' => [
                    [
                        'sku' => 'PUMP-001',
                        'product_name' => 'Drain Pump',
                        'price' => '49.99',
                        'image_url' => '/images/pump.jpg',
                        'manufacturer' => 'Acme Parts',
                        'category' => 'Pumps',
                        'stock' => 'Available',
                    ],
                ],
            ]),
        ]);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonPath('source', 'remote')
            ->assertJsonPath('products.0.id', 'PUMP-001')
            ->assertJsonPath('products.0.name', 'Drain Pump')
            ->assertJsonPath('products.0.brand', 'Acme Parts')
            ->assertJsonPath('products.0.category', 'Pumps')
            ->assertJsonPath('products.0.availability', 'Available')
            ->assertJsonPath('products.0.image', 'https://example.test/images/pump.jpg');
    }

    public function test_product_feed_endpoint_uses_sample_products_when_feed_fails(): void
    {
        Config::set('services.euras.feed_url', 'https://example.test/feed');

        Http::fake([
            'https://example.test/feed' => Http::response('', 500),
        ]);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonPath('source', 'fallback')
            ->assertJsonCount(6, 'products');
    }
}
