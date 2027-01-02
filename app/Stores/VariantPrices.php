<?php

namespace App\Stores;

use App\Models\Integration;
use App\Models\Product;

/** Shops where each variant of a product has a number of its own, so that it is clear whose price is meant. */
interface VariantPrices extends PriceWriter
{
    /** @param string $variant The number of the shop, as kept in the options of the product */
    public function readVariantPrice(Integration $integration, Product $product, string $variant): float;

    public function writeVariantPrice(Integration $integration, Product $product, string $variant, string $price): void;
}
