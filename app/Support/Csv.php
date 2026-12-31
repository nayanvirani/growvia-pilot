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
        $handle = fopen($file->getRealPath(), 'r');
        try {
            $header = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), fgetcsv($handle, escape: '') ?: []);
            if ($missing = array_diff($required, $header)) {
                throw ValidationException::withMessages(['file' => 'Missing column: '.implode(', ', $missing).'.']);
            }
            $rows = [];
            $width = count($header);
            while (($line = fgetcsv($handle, escape: '')) !== false) {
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

    public static function download(string $name, array $header, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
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
