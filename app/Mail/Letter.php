<?php

namespace App\Mail;

/** Reads the sender, the subject and the new words of a received e-mail. Attachments are never opened. */
class Letter
{
    private const DEEP = 6;

    /** @return array<string, string> Names in small letters */
    public static function heads(string $raw): array
    {
        $out = [];
        foreach (explode("\n", preg_replace('/\r?\n[ \t]+/', ' ', str_replace("\r\n", "\n", $raw))) as $line) {
            if (preg_match('/^([A-Za-z-]+):\s*(.*)$/', $line, $m)) {
                $out[strtolower($m[1])] ??= trim($m[2]);
            }
        }

        return $out;
    }

    public static function address(?string $from): ?string
    {
        preg_match_all('/[^\s<>"(),;:]+@[^\s<>"(),;:]+/', (string) $from, $m);
        $address = mb_strtolower(end($m[0]) ?: '');

        return filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : null;
    }

    /** @return list<string> */
    public static function ids(string ...$heads): array
    {
        preg_match_all('/<([^<>\s]{3,190})>/', implode(' ', $heads), $m);

        return array_slice(array_values(array_unique($m[1])), -30);
    }

    public static function text(string $raw): string
    {
        $text = self::part($raw, 0) ?? '';

        return trim(preg_replace(['/[^\P{C}\n\t]+/u', '/[ \t]+\n/', '/\n{3,}/'], ['', "\n", "\n\n"], str_replace("\r\n", "\n", $text)) ?? '');
    }

    /** What the other person wrote now, without the older e-mail below it. */
    public static function fresh(string $text): string
    {
        $kept = [];
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^\s*(>|-{2,}\s*(original|ursprüng|forwarded|message d)|_{10,}|from:\s.+@|von:\s.+@|de\s?:\s.+@)/iu', $line)
                || preg_match('/^\s*(on|am|le|el|il|op|em)\s.{5,200}(wrote|schrieb|écrit|escribió|scritto|schreef|escreveu).{0,80}:?\s*$/iu', $line)) {
                break;
            }
            $kept[] = $line;
        }

        return trim(implode("\n", $kept)) ?: trim($text);
    }

    private static function part(string $raw, int $deep): ?string
    {
        $raw = str_replace("\r\n", "\n", $raw);
        [$top, $body] = str_starts_with($raw, "\n") ? ['', substr($raw, 1)] : array_pad(explode("\n\n", $raw, 2), 2, '');
        $heads = self::heads($top);
        $type = strtolower(strtok($heads['content-type'] ?? 'text/plain', ';') ?: 'text/plain');
        if (stripos($heads['content-disposition'] ?? '', 'attachment') === 0) {
            return null;
        }
        if (str_starts_with($type, 'multipart/')) {
            if ($deep >= self::DEEP || ! preg_match('/boundary="?([^";\n]+)"?/i', $heads['content-type'], $m)) {
                return null;
            }
            $html = null;
            foreach (array_slice(explode('--'.trim($m[1]), $body), 1, 20) as $piece) {
                if (str_starts_with($piece, '--')) {
                    break;
                }
                $piece = preg_replace('/^[ \t]*\n/', '', $piece);
                $found = self::part($piece, $deep + 1);
                if ($found === null || trim($found) === '') {
                    continue;
                }
                if (stripos(explode("\n\n", $piece, 2)[0], 'text/html') === false) {
                    return $found; // Plain words are better than a page.
                }
                $html ??= $found;
            }

            return $html;
        }
        if (! in_array($type, ['text/plain', 'text/html'], true)) {
            return null;
        }
        $body = match (strtolower($heads['content-transfer-encoding'] ?? '')) {
            'base64' => (string) base64_decode(preg_replace('/[^A-Za-z0-9+\/=]/', '', $body)), 'quoted-printable' => quoted_printable_decode($body), default => $body
        };
        $from = preg_match('/charset="?([\w.:-]+)/i', $heads['content-type'] ?? '', $m) ? $m[1] : 'UTF-8';
        $body = @iconv($from, 'UTF-8//IGNORE', $body) ?: mb_scrub($body, 'UTF-8');
        if ($type === 'text/html') {
            $body = html_entity_decode(strip_tags(preg_replace(['#<(style|script|head|title)\b.*?</\1>#is', '#<blockquote\b.*#is', '#<br\s*/?>|</(p|div|tr|li|h\d)>#i'], ['', '', "\n"], $body) ?? ''), ENT_QUOTES | ENT_HTML5);
        }

        return $body;
    }
}
