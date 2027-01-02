<?php

namespace App\Support;

use Closure;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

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
        $ip = self::address($host);

        return Http::withOptions([
            'allow_redirects' => false,
            'decode_content' => false, // Unpacked below, where the real size can be limited.
            'proxy' => '',
            'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]],
            'progress' => function ($total, $downloaded) use ($maxBytes) {
                if ($downloaded > $maxBytes) {
                    throw new UserError('The answer was too large.');
                }
            },
        ])->withResponseMiddleware(fn (ResponseInterface $r) => self::unpack($r, $maxBytes))->timeout($timeout)->connectTimeout(8)->withUserAgent('CommercePilot/1.0');
    }

    /** The public address of a server, ready for a connection. Private networks are refused. */
    public static function address(string $host): string
    {
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (self::$resolver ? (self::$resolver)($host) : self::resolve($host));
        if ($ips === []) {
            throw new UserError("Could not find {$host}. Check the spelling.");
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) || self::wrapped($ip)) {
                throw new UserError('That address points to a private network and cannot be used.');
            }
        }

        return str_contains($ips[0], ':') ? "[{$ips[0]}]" : $ips[0];
    }

    /** Unpacks a compressed answer, but never beyond the limit: a few kilobytes can hide gigabytes. */
    private static function unpack(ResponseInterface $response, int $maxBytes): ResponseInterface
    {
        $how = strtolower(trim($response->getHeaderLine('Content-Encoding')));
        if ($how === '' || $how === 'identity') {
            return $response;
        }
        $packed = (string) $response->getBody();
        $plain = in_array($how, ['gzip', 'x-gzip', 'deflate'], true) ? ($packed === '' ? '' : (@zlib_decode($packed, $maxBytes) ?: @gzinflate($packed, $maxBytes))) : false;
        if ($plain === false) {
            throw new UserError('The answer was too large or could not be read.');
        }

        return $response->withBody(Utils::streamFor($plain))->withoutHeader('Content-Encoding')->withoutHeader('Content-Length');
    }

    /** IPv6 addresses that carry an IPv4 address inside, which could be a private one. */
    private static function wrapped(string $ip): bool
    {
        $bytes = (string) inet_pton($ip);

        return strlen($bytes) === 16 && (str_starts_with($bytes, "\x00\x64\xff\x9b") || str_starts_with($bytes, "\x20\x02"));
    }

    /** A web address that is safe to show as a link or picture, or null. */
    public static function link(mixed $url): ?string
    {
        return is_string($url) && preg_match('#^https?://[^\s"<>]+$#i', $url = str_replace(' ', '%20', trim($url))) ? $url : null;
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
            'text' => mb_substr($clean(self::words($xpath)), 0, 8000),
            'links' => array_slice(array_keys($links), 0, 300),
            'html' => $html,
        ];
    }

    /** The text of a page, with a space between its parts, so that words of neighbours do not grow together. */
    public static function words(\DOMXPath $page, string $path = '//body'): string
    {
        return implode(' ', array_map(fn ($n) => $n->nodeValue, iterator_to_array($page->query("{$path}//text()"))));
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
