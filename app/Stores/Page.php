<?php

namespace App\Stores;

readonly class Page
{
    /** @param list<array<string, mixed>> $items */
    public function __construct(public array $items, public ?string $nextCursor) {}
}
