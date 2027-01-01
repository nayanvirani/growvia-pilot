<?php

namespace App\Stores;

use App\Models\Integration;

/** Shops that let an app read what buyers wrote. */
interface ReadsReviews
{
    /** The newest ones, without the name of the buyer. @return list<array{external_id: string, product_ref: ?string, stars: ?int, text: ?string, written_on: ?string}> */
    public function fetchReviews(Integration $integration): array;
}
