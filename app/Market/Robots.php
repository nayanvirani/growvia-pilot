<?php

namespace App\Market;

use App\Support\SafeHttp;

/** What a website allows automatic visitors to read. Only the rules for everybody count here. */
class Robots
{
    private function __construct(private array $rules, public readonly array $sitemaps) {}

    public static function of(string $base): self
    {
        $text = rescue(function () use ($base) {
            [, $r] = SafeHttp::get("{$base}/robots.txt", 'text/plain', 500_000);

            return $r->successful() ? $r->body() : '';
        }, '', false);
        $rules = $maps = [];
        $mine = $open = false;
        foreach (preg_split('/\R/', $text) as $line) {
            [$key, $value] = array_map(trim(...), explode(':', preg_replace('/\s*#.*/', '', $line), 2) + ['', '']);
            $key = strtolower($key);
            if ($key === 'sitemap' && $value !== '') {
                $maps[] = $value;
            } elseif ($key === 'user-agent') {
                $mine = ($open ? $mine : false) || $value === '*';
                $open = true;
            } elseif (in_array($key, ['allow', 'disallow'], true)) {
                $open = false;
                if ($mine && $value !== '') {
                    $rules[] = [$value, $key === 'allow'];
                }
            }
        }

        return new self($rules, $maps);
    }

    /** The longest matching rule wins, as search engines do it. */
    public function allows(string $url): bool
    {
        $p = parse_url($url);
        $path = ($p['path'] ?? '/').(isset($p['query']) ? "?{$p['query']}" : '');
        [$best, $allowed] = [-1, true];
        foreach ($this->rules as [$rule, $allow]) {
            $pattern = '#^'.str_replace(['\*', '\$'], ['.*', '$'], preg_quote($rule, '#')).'#';
            if (preg_match($pattern, $path) && (strlen($rule) > $best || (strlen($rule) === $best && $allow))) {
                [$best, $allowed] = [strlen($rule), $allow];
            }
        }

        return $allowed;
    }
}
