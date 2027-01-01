<?php

namespace App\Agent;

use App\Support\SafeHttp;
use App\Support\UserError;
use Closure;

/** Reads a shop from its public address: product list, main pages and currency. No sign-in, only what every visitor sees. */
class ShopReader
{
    private const MAX = 250;

    /** @return array{url: string, currency: string, pages: list<array>, links: list<string>, products: list<array>} */
    public function read(string $address, ?Closure $may = null): array
    {
        $may ??= fn () => true; // The owner asked us to read the own shop.
        $url = preg_match('#^https?://#i', $address) ? $address : "https://{$address}";
        $home = SafeHttp::page($url);
        $p = parse_url($home['url']);
        $base = "{$p['scheme']}://{$p['host']}";
        $currency = preg_match('/Shopify\.currency\s*=\s*\{"active":"([A-Z]{3})"/', $home['html'], $m) || preg_match('/"priceCurrency"\s*:\s*"([A-Z]{3})"/', $home['html'], $m) ? $m[1] : 'INR';
        $products = ($may("{$base}/products.json") ? $this->shopify($base, $currency) : []) ?: ($may("{$base}/wp-json/wc/store/v1/products") ? $this->woocommerce($base) : []) ?: $this->pages($home, $currency, $may);
        $pages = [$home];
        $about = array_find($home['links'], fn ($l) => preg_match('#/(about|our-story|story|ueber-uns|about-us)#i', $l));
        if ($about && $page = rescue(fn () => SafeHttp::page($about), report: false)) {
            $pages[] = $page;
        }

        return ['url' => $base, 'currency' => $products[0]['currency'] ?? $currency, 'products' => $products, 'pages' => array_map(fn ($x) => ['url' => $x['url'], 'title' => $x['title'], 'description' => $x['description'], 'text' => mb_substr($x['text'], 0, 3000)], $pages), 'links' => $home['links']];
    }

    private function shopify(string $base, string $currency): array
    {
        return array_map(fn ($p) => [
            'external_id' => "{$base}/products/{$p['handle']}", 'url' => "{$base}/products/{$p['handle']}", 'title' => $p['title'] ?: 'Untitled',
            'description' => $this->text($p['body_html'] ?? ''), 'sku' => ($p['variants'][0]['sku'] ?? '') ?: null, 'price' => $p['variants'][0]['price'] ?? null, 'currency' => $currency,
            'images' => array_values(array_filter(array_column($p['images'] ?? [], 'src'))), 'variants' => count($p['variants'] ?? []),
            'specs' => array_values(array_filter([['name' => 'Type', 'value' => $p['product_type'] ?? ''], ['name' => 'Tags', 'value' => implode(', ', (array) ($p['tags'] ?? []))]], fn ($s) => $s['value'] !== '')),
        ], array_filter($this->json("{$base}/products.json?limit=".self::MAX)['products'] ?? [], fn ($p) => ! empty($p['handle'])));
    }

    private function woocommerce(string $base): array
    {
        $rows = $this->json("{$base}/wp-json/wc/store/v1/products?per_page=100");

        return ! array_is_list($rows) ? [] : array_map(fn ($p) => [
            'external_id' => (string) ($p['permalink'] ?? $p['id']), 'url' => $p['permalink'] ?? null, 'title' => $this->text($p['name'] ?? '') ?: 'Untitled',
            'description' => $this->text(($p['description'] ?? '') ?: ($p['short_description'] ?? '')), 'sku' => ($p['sku'] ?? '') ?: null,
            'price' => isset($p['prices']['price']) && is_numeric($p['prices']['price']) ? $p['prices']['price'] / 10 ** (int) ($p['prices']['currency_minor_unit'] ?? 2) : null, 'currency' => $p['prices']['currency_code'] ?? 'INR',
            'images' => array_values(array_filter(array_column($p['images'] ?? [], 'src'))), 'variants' => count($p['variations'] ?? []),
            'specs' => array_map(fn ($a) => ['name' => $a['name'] ?? '', 'value' => implode(', ', array_column($a['terms'] ?? [], 'name'))], $p['attributes'] ?? []),
        ], array_filter($rows, fn ($p) => is_array($p) && isset($p['id'])));
    }

    /** Any other shop: product data that pages publish for search engines. */
    private function pages(array $home, string $currency, Closure $may): array
    {
        $links = array_slice(array_values(array_filter($home['links'], fn ($l) => preg_match('#/(products?|item|shop|p|listing)/[^/?]+#i', $l) && $may($l))), 0, 12);
        $found = $this->structured($home, $currency);
        foreach ($links as $link) {
            $page = rescue(fn () => SafeHttp::page($link), report: false);
            $found += $page ? $this->structured($page, $currency) : [];
        }

        return array_values($found);
    }

    private function structured(array $page, string $currency): array
    {
        preg_match_all('#<script[^>]+application/ld\+json[^>]*>(.*?)</script>#is', $page['html'], $blocks);
        $found = [];
        foreach ($blocks[1] as $block) {
            $json = json_decode(trim($block), true);
            foreach (is_array($json) ? $json['@graph'] ?? (array_is_list($json) ? $json : [$json]) : [] as $node) {
                if (! is_array($node) || ! in_array('Product', (array) ($node['@type'] ?? []), true) || ! is_string($node['name'] ?? null)) {
                    continue;
                }
                $offer = $node['offers'] ?? [];
                $offer = is_array($offer) && array_is_list($offer) ? $offer[0] ?? [] : $offer;
                $url = SafeHttp::absolute($page['url'], is_string($node['url'] ?? null) ? $node['url'] : $page['url']);
                $price = $offer['price'] ?? $offer['lowPrice'] ?? null;
                $images = array_map(fn ($i) => is_array($i) ? $i['url'] ?? null : $i, array_is_list($i = (array) ($node['image'] ?? [])) ? $i : [$i]);
                $found[$url] = ['external_id' => mb_substr($url, 0, 250), 'url' => $url, 'title' => $this->text($node['name']) ?: 'Untitled', 'description' => $this->text(is_string($node['description'] ?? null) ? $node['description'] : ''), 'sku' => is_scalar($node['sku'] ?? null) ? (string) $node['sku'] : null, 'price' => is_numeric($price) ? $price : null, 'currency' => $offer['priceCurrency'] ?? $currency, 'images' => array_values(array_filter($images, 'is_string')), 'specs' => []];
            }
        }

        return $found;
    }

    private function json(string $url): array
    {
        try {
            [, $response] = SafeHttp::get($url, 'application/json', 15_000_000);
        } catch (UserError) {
            return [];
        }
        $json = $response->successful() ? $response->json() : null;

        return is_array($json) ? $json : [];
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br', '</p>', '</li>'], [' <br', ' </p>', ' </li>'], $html)), ENT_QUOTES | ENT_HTML5)));
    }
}
