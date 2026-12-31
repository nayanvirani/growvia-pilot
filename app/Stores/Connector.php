<?php

namespace App\Stores;

use App\Models\Integration;
use App\Models\Product;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;

interface Connector
{
    /** @return list<string> Subset of product_read, product_write, order_read, webhooks */
    public function capabilities(): array;

    /** Throws ConnectorException when the connection does not work. */
    public function testConnection(Integration $integration): array;

    public function fetchProducts(Integration $integration, ?string $cursor, ?CarbonInterface $since): Page;

    public function fetchOrders(Integration $integration, ?string $cursor, ?CarbonInterface $since): Page;

    /** @param array{title?: string, description?: string, meta_title?: string, meta_description?: string} $changes */
    public function publishProduct(Integration $integration, Product $product, array $changes): void;

    /**
     * The texts exactly as the shop holds them now, with their formatting, so that a change can be undone.
     * Null when the platform offers no reliable way to read them.
     *
     * @return array{title: string, description: string, meta_title?: string, meta_description?: string}|null
     */
    public function readListing(Integration $integration, Product $product): ?array;

    /** Puts back what readListing returned, unchanged. */
    public function restoreListing(Integration $integration, Product $product, array $listing): void;

    public function registerWebhooks(Integration $integration, string $url): void;

    /** Returns [delivery id, resource] for a genuine delivery, or null when the signature is wrong. */
    public function verifyWebhook(Integration $integration, Request $request): ?array;

    /** Normalised row from a webhook body, or null when the event carries nothing to store. */
    public function parseWebhook(string $topic, array $payload): ?array;

    public function revoke(Integration $integration): void;
}
