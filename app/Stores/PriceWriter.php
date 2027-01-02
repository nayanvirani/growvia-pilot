<?php

namespace App\Stores;

use App\Models\Integration;
use App\Models\Product;

/** Shops whose price can be changed from here. These two are for products without variants. */
interface PriceWriter
{
    public function readPrice(Integration $integration, Product $product): float;

    public function writePrice(Integration $integration, Product $product, string $price): void;
}
