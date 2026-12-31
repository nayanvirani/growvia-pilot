<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class Csv
{
    /** @return list<array<string, string>> */
    public static function read(UploadedFile $file, array $required, int $max = 5000): array
    {
        $text = self::utf8((string) file_get_contents($file->getRealPath()));
        // Excel uses the separator of the computer's region.
        $first = strtok($text, "\r\n") ?: '';
        $counts = array_map(fn ($c) => substr_count($first, $c), [',' => ',', ';' => ';', "\t" => "\t"]);
        arsort($counts);
        $separator = array_key_first($counts);
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $text);
        rewind($handle);
        try {
            $header = array_map(fn ($h) => strtolower(trim((string) $h)), fgetcsv($handle, separator: $separator, escape: '') ?: []);
            if ($missing = array_diff($required, $header)) {
                throw ValidationException::withMessages(['file' => 'Missing column: '.implode(', ', $missing).'.']);
            }
            $rows = [];
            $width = count($header);
            while (($line = fgetcsv($handle, separator: $separator, escape: '')) !== false) {
                if ($line === [null]) {
                    continue;
                }
                if (count($rows) >= $max) {
                    throw ValidationException::withMessages(['file' => "The file has more than {$max} rows. Split it and import in parts."]);
                }
                $rows[] = array_map(fn ($v) => trim(mb_scrub((string) $v)), array_combine($header, array_slice(array_pad($line, $width, ''), 0, $width)));
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /** Reads 1,299.50 and 1.299,50 as the same number. A comma followed by one or two digits at the end is a decimal comma. */
    public static function number(string $value): string
    {
        $value = str_replace([' ', "\u{A0}", "\u{202F}"], '', $value);

        return preg_match('/,\d{1,2}$/', $value) ? str_replace(',', '.', str_replace('.', '', $value)) : str_replace(',', '', $value);
    }

    /** Excel saves "CSV" in the old Windows letters and "Unicode text" as UTF-16. */
    private static function utf8(string $text): string
    {
        return match (true) {
            str_starts_with($text, "\xEF\xBB\xBF") => substr($text, 3),
            str_starts_with($text, "\xFF\xFE") => mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16LE'),
            str_starts_with($text, "\xFE\xFF") => mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16BE'),
            mb_check_encoding($text, 'UTF-8') => $text,
            default => mb_convert_encoding($text, 'UTF-8', 'Windows-1252'),
        };
    }

    public static function download(string $name, array $header, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // Without this mark Excel shows Hindi or accents as strange signs.
            fputcsv($out, $header, escape: '');
            foreach ($rows as $row) {
                fputcsv($out, array_map(self::safe(...), $row), escape: '');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Stops spreadsheet apps from running a cell as a formula. */
    private static function safe(mixed $value): string
    {
        $value = (string) $value;

        return ! is_numeric($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
