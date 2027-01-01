<?php

namespace App\Catalog;

use App\Models\OrderItem;
use App\Models\PageReview;
use App\Models\Product;
use App\Support\SafeHttp;
use App\Support\UserError;
use Illuminate\Contracts\Pagination\Paginator;

/** Reads a product page like a customer and looks for the usual reasons not to buy. Words and numbers only, no AI. */
class ProductPages
{
    public const AT_ONCE = 10;

    /** Finding => how much it matters, its name, why it matters, what to do, and whether a new listing text can solve it. */
    public const FINDINGS = [
        'closed' => ['high', 'The page does not open', 'Nobody can buy it here.', 'Check the product in your shop, or take it out of your ads and posts.', false],
        'no_button' => ['high', 'No button to buy was found', 'Visitors do not know how to order.', 'Open the page on your phone and try to put the product in the basket.', false],
        'no_phone' => ['high', 'The page is not made for phones', 'Most visitors come with a phone.', 'Choose a theme that adapts to phones.', false],
        'sold_out' => ['high', 'It is shown as sold out', 'Visitors leave, or buy somewhere else.', 'Restock it, or suggest a similar product on the page.', false],
        'no_size' => ['high', 'No size or amount was found', 'Customers cannot tell if it fits.', 'Write the size, weight or amount into the title and the text.', true],
        'no_delivery' => ['high', 'Nothing about delivery', 'People want to know cost and time before they order.', 'Write delivery time and cost below the price.', false],
        'no_returns' => ['high', 'Nothing about returns', 'A clear promise takes away the fear of a wrong choice.', 'Write in one line how a customer can send it back.', false],
        'late_delivery' => ['medium', 'Delivery is only mentioned at the end of the page', 'On a phone it takes long to get there.', 'Repeat delivery time and cost below the price.', false],
        'few_pictures' => ['medium', 'Fewer than 3 pictures', 'Customers cannot touch it, so they need to see it.', 'Add the back, a detail, and the product in use.', false],
        'short_text' => ['medium', 'The description is short', 'Open questions stop people from buying.', 'Say what it is made of, how it is used and who it is for.', true],
        'no_material' => ['medium', 'Nothing about material or care', 'People ask this before they buy.', 'Write what it is made of and how to clean it.', true],
        'no_reviews' => ['medium', 'No reviews were found', 'Words of other buyers build trust.', 'Ask happy customers for a review, and show only real ones.', false],
    ];

    public function look(Product $product): PageReview
    {
        if (! $product->url) {
            throw new UserError('The shop gave no public address for this product.');
        }
        $found = [];
        try {
            $page = SafeHttp::page($product->url);
            $found = $this->read($product, $page['html']);
        } catch (UserError) {
            $found = ['closed'];
        }

        return PageReview::updateOrCreate(['product_id' => $product->id], ['findings' => $found, 'checked_at' => now()]);
    }

    /** @return list<string> */
    private function read(Product $p, string $html): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">'.$html, LIBXML_NONET | LIBXML_NOERROR);
        $x = new \DOMXPath($dom);
        $raw = implode(' ', array_map(fn ($n) => $n->textContent, iterator_to_array($x->query('//script[@type="application/ld+json"]'))));
        foreach (iterator_to_array($x->query('//script|//style|//noscript|//svg|//template|//nav|//header')) as $node) {
            $node->parentNode?->removeChild($node);
        }
        $clean = fn (string $s) => trim(preg_replace('/\s+/u', ' ', $s));
        $text = $clean(SafeHttp::words($x));
        $about = $p->title.' '.$p->description.' '.implode(' ', array_map(fn ($s) => ($s['name'] ?? '').' '.($s['value'] ?? ''), $p->specs ?? [])).' '.$text;
        $has = fn (string $words, string $in) => (bool) preg_match("/{$words}/iu", $in);
        $buttons = $clean(implode(' | ', array_map(fn ($n) => $n->textContent.' '.$n->getAttribute('value').' '.$n->getAttribute('aria-label').' '.$n->getAttribute('name'), iterator_to_array($x->query('//button|//input[@type="submit"]|//a[contains(@class, "button") or contains(@class, "btn") or contains(@class, "cart")]')))));
        $buy = $has('add to (cart|bag|basket)|add-to-cart|buy (it )?now|order now|in den warenkorb|jetzt kaufen|ajouter au panier|añadir al carrito|aggiungi al carrello', $buttons) || $x->query('//form[contains(@action, "/cart")]')->length > 0;
        $delivery = '\b(deliver(y|ed|ies)?|shipping|ships|dispatch(ed)?|versand|lieferung|lieferzeit|livraison|envío|spedizione)\b';
        $where = preg_match("/{$delivery}/iu", $text, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] / max(1, strlen($text)) : null;

        return array_keys(array_filter([
            'no_button' => ! $buy && ! $has('sold out|out of stock|ausverkauft|épuisé|agotado', $text),
            'no_phone' => $x->query('//meta[@name="viewport"]')->length === 0,
            'sold_out' => $p->stock === 0 || $has('sold out|out of stock|ausverkauft|épuisé|agotado', $buttons) || (! $raw ? false : $has('"availability"\s*:\s*"[^"]*OutOfStock', $raw) && ! $has('InStock', $raw)),
            'no_size' => ! $has('\d\s*(x|×|by)\s*\d|\d\s?(cm|mm|m|inch(es)?|in|ft|ml|l|cl|g|kg|oz|lb|gsm)\b|\d\s?["″]|size (guide|chart)|\bsizes?\s*:|one size|set of \d|pack of \d', $about),
            'no_delivery' => $where === null,
            'late_delivery' => $where !== null && $where > 0.75 && strlen($text) > 2000,
            'no_returns' => ! $has('\b(returns?|refunds?|exchange|money.back|rückgabe|rücksendung|widerruf|retours?|devoluci(ó|o)n(es)?|reso)\b', $text),
            'few_pictures' => count($p->images ?? []) < 3,
            'short_text' => mb_strlen(trim((string) $p->description)) < 250,
            'no_material' => ! $has('material|made (of|from|with)|cotton|linen|wool|silk|wood|metal|steel|brass|silver|gold|leather|ceramic|clay|glass|paper|jute|ingredient|\bcare\b|wash|wipe|clean', $about),
            'no_reviews' => ! $has('reviews?|rating|testimonial|bewertung|avis client|reseñas', $text) && ! $has('aggregateRating', $raw),
        ]));
    }

    /** The pages with the most visits first. Without Google Analytics, the most sold ones. */
    public function list(?string $search): Paginator
    {
        $page = Product::where('products.status', 'active')->whereNotNull('products.url')->when($search, fn ($q, $v) => $q->whereLike('title', "%{$v}%"))
            ->leftJoin('page_reviews', fn ($j) => $j->on('page_reviews.product_id', '=', 'products.id')->on('page_reviews.tenant_id', '=', 'products.tenant_id'))
            ->orderByRaw('COALESCE(products.page_views, 0) DESC')->orderBy('products.score')->orderBy('products.id')
            ->simplePaginate(25, ['products.id', 'products.store_id', 'products.external_id', 'products.title', 'products.page_views', 'page_reviews.findings', 'page_reviews.checked_at']);
        $sold = self::sold($page->getCollection());

        return $page->through(function ($p) use ($sold) {
            $found = $p->checked_at ? json_decode($p->findings, true) : null;

            return ['id' => $p->id, 'title' => $p->title, 'visits' => $p->page_views, 'sold' => $sold["{$p->store_id}:{$p->external_id}"] ?? 0, 'checked' => $p->checked_at !== null, 'count' => count($found ?? []), 'reason' => $found ? self::FINDINGS[$found[0]][1] : null, 'level' => $found ? self::FINDINGS[$found[0]][0] : null];
        });
    }

    public function one(Product $p): array
    {
        $review = PageReview::where('product_id', $p->id)->first();
        $found = $review?->findings ?? [];

        return $p->only(['id', 'title', 'url']) + [
            'visits' => $p->page_views, 'sold' => array_values(self::sold(collect([$p])))[0] ?? 0, 'checked_at' => $review?->checked_at,
            'findings' => array_map(fn ($key) => array_combine(['key', 'level', 'name', 'why', 'todo', 'text'], [$key, ...self::FINDINGS[$key]]), $found),
            'good' => $review && ! in_array('closed', $found, true) ? array_values(array_filter([
                in_array('no_button', $found, true) ? null : 'The button to buy is there', in_array('no_phone', $found, true) ? null : 'The page is made for phones', in_array('no_size', $found, true) ? null : 'Size or amount is given',
                array_intersect(['no_delivery', 'late_delivery'], $found) ? null : 'Delivery is explained early', in_array('no_returns', $found, true) ? null : 'Returns are explained', in_array('no_reviews', $found, true) ? null : 'Reviews are shown',
            ])) : [],
        ];
    }

    /** The next pages worth a look. @return list<int> */
    public function due(): array
    {
        return Product::where('status', 'active')->whereNotNull('url')->whereNotIn('id', PageReview::where('checked_at', '>=', now()->subDays(7))->select('product_id'))
            ->orderByRaw('COALESCE(page_views, 0) DESC')->orderBy('score')->orderBy('id')->limit(self::AT_ONCE)->pluck('id')->all();
    }

    private static function sold($products): array
    {
        return OrderItem::sold()->whereIn('orders.store_id', $products->pluck('store_id')->unique())->whereIn('product_ref', $products->pluck('external_id'))->where('placed_at', '>=', now()->subDays(30))
            ->groupBy('orders.store_id', 'product_ref')->selectRaw('orders.store_id, product_ref, SUM(quantity) as n')->toBase()->get()->mapWithKeys(fn ($r) => ["{$r->store_id}:{$r->product_ref}" => (int) $r->n])->all();
    }

    /** Saves how often each product page was opened. @param array<string, int> $views path => views */
    public static function visits(array $views): void
    {
        $sum = [];
        foreach ($views as $path => $n) {
            $key = rtrim(rawurldecode($path), '/');
            $sum[$key] = ($sum[$key] ?? 0) + $n;
        }
        Product::whereNotNull('page_views')->toBase()->update(['page_views' => null]);
        Product::whereNotNull('url')->select(['id', 'url'])->chunkById(500, function ($products) use ($sum) {
            foreach ($products as $p) {
                // Without touching updated_at: that is when the shop's copy was read.
                Product::whereKey($p->id)->toBase()->update(['page_views' => $sum[rtrim(rawurldecode((string) parse_url($p->url, PHP_URL_PATH)), '/')] ?? 0]);
            }
        });
    }
}
