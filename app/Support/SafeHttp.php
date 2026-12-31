<?php

namespace App\Support;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Outbound HTTP for addresses people or search results supply. Rejects private and reserved addresses,
 * and pins the connection to the address that was checked so DNS cannot change in between.
 */
class SafeHttp
{
    /** @var (Closure(string): list<string>)|null Replaceable in tests. */
    public static ?Closure $resolver = null;

    public static function client(string $url, bool $httpsOnly = false, int $maxBytes = 30_000_000, int $timeout = 25): PendingRequest
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        if ($host === '' || ! in_array($scheme, $httpsOnly ? ['https'] : ['http', 'https'], true)) {
            throw new UserError($httpsOnly ? 'The address must start with https://' : 'The address must start with http:// or https://');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UserError('Addresses with a password in them are not allowed.');
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if (! in_array($port, [80, 443], true)) {
            throw new UserError('Only standard web ports are allowed.');
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (self::$resolver ? (self::$resolver)($host) : self::resolve($host));
        if ($ips === []) {
            throw new UserError("Could not find {$host}. Check the spelling.");
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                throw new UserError('That address points to a private network and cannot be used.');
            }
        }
        $ip = str_contains($ips[0], ':') ? "[{$ips[0]}]" : $ips[0];

        return Http::withOptions([
            'allow_redirects' => false,
            'proxy' => '',
            'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]],
            'progress' => function ($total, $downloaded) use ($maxBytes) {
                if ($downloaded > $maxBytes) {
                    throw new UserError('The answer was too large.');
                }
            },
        ])->timeout($timeout)->connectTimeout(8)->withUserAgent('CommercePilot/1.0');
    }

    /** GET that follows a few redirects, checking every address on the way. Returns [final address, response]. */
    public static function get(string $url, string $accept = 'text/html', int $maxBytes = 2_000_000): array
    {
        for ($hop = 0; $hop < 4; $hop++) {
            try {
                $response = self::client($url, maxBytes: $maxBytes, timeout: 20)->accept($accept)->get($url);
            } catch (ConnectionException) {
                throw new UserError('The page did not answer.');
            }
            if (! $response->redirect()) {
                return [$url, $response];
            }
            $url = self::absolute($url, $response->header('Location'));
        }
        throw new UserError('The page redirects too often.');
    }

    /**
     * Fetch a public page and return its readable parts.
     *
     * @return array{url: string, title: string, description: string, text: string, links: list<string>, html: string}
     */
    public static function page(string $url): array
    {
        /** @var Response $response */
        [$url, $response] = self::get($url);
        if (! $response->successful()) {
            throw new UserError("The page answered with error {$response->status()}.");
        }
        $html = $response->body();
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">'.$html, LIBXML_NONET | LIBXML_NOERROR);
        $xpath = new \DOMXPath($dom);
        $links = [];
        $host = parse_url($url, PHP_URL_HOST);
        foreach ($xpath->query('//a[@href]') as $a) {
            $link = strtok(self::absolute($url, trim($a->getAttribute('href'))), '#');
            if ($link && parse_url($link, PHP_URL_HOST) === $host) {
                $links[$link] = true;
            }
        }
        foreach (iterator_to_array($xpath->query('//script|//style|//noscript|//svg')) as $node) {
            $node->parentNode->removeChild($node);
        }
        $clean = fn (?string $s) => trim(preg_replace('/\s+/u', ' ', (string) $s));

        return [
            'url' => $url,
            'title' => mb_substr($clean($xpath->evaluate('string(//title)')), 0, 250),
            'description' => mb_substr($clean($xpath->evaluate('string(//meta[@name="description"]/@content)')), 0, 500),
            'text' => mb_substr($clean($xpath->evaluate('string(//body)')), 0, 8000),
            'links' => array_slice(array_keys($links), 0, 300),
            'html' => $html,
        ];
    }

    public static function absolute(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location)) {
            return $location;
        }
        $p = parse_url($base);
        $origin = $p['scheme'].'://'.$p['host'];

        return match (true) {
            str_starts_with($location, '//') => $p['scheme'].':'.$location,
            str_starts_with($location, '/') => $origin.$location,
            default => $origin.rtrim(preg_replace('#[^/]*$#', '', $p['path'] ?? '/'), '/').'/'.$location,
        };
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $ips = array_values(array_filter(array_map(fn ($r) => $r['ip'] ?? $r['ipv6'] ?? null, $records)));
        // IPv4 first: many networks have no IPv6 route.
        usort($ips, fn ($a, $b) => str_contains($a, ':') <=> str_contains($b, ':'));

        return $ips ?: (gethostbynamel($host) ?: []);
    }
}
