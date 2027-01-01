<?php

namespace App\Jobs;

use App\Catalog\ProductPages;
use App\Models\Product;

/** Looks at the product pages with the most visits, one after the other. */
class ReviewPages extends TenantJob
{
    protected function process(): void
    {
        $started = now();
        $pages = app(ProductPages::class);
        foreach ($pages->due() as $id) {
            $pages->look(Product::findOrFail($id));
            if ($this->timeUp($started)) {
                return; // The rest is done with the next press of the button.
            }
        }
    }
}
