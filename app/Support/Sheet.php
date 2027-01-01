<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use XMLReader;
use ZipArchive;

/** Reads the rows of an Excel file (.xlsx), one sheet after the other, without loading pictures, formulas or links. */
class Sheet
{
    /** Unpacked sizes. A small file can hide a very large one. */
    private const MOST_BYTES = 80_000_000;

    private const MOST_COLUMNS = 200;

    private const MOST_SHEETS = 8;

    public static function is(UploadedFile $file): bool
    {
        return file_get_contents($file->getRealPath(), length: 4) === "PK\x03\x04";
    }

    /** @return list<list<list<string>>> Sheets with rows with cells */
    public static function read(UploadedFile $file, int $max): array
    {
        $zip = new ZipArchive;
        if ($zip->open($file->getRealPath(), ZipArchive::RDONLY) !== true) {
            throw new UserError('This Excel file cannot be opened. Save it again in Excel, or save it as CSV.');
        }
        $names = [];
        $bytes = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);
            if (preg_match('#^xl/(worksheets/sheet\d+|sharedStrings)\.xml$#', $entry['name'])) {
                $names[] = $entry['name'];
                $bytes += $entry['size'];
            }
        }
        $zip->close();
        if ($bytes > self::MOST_BYTES) {
            throw new UserError('This Excel file is too large. Split it, for example by month.');
        }
        $path = $file->getRealPath();
        $words = in_array('xl/sharedStrings.xml', $names, true) ? self::words($path) : [];
        $sheets = array_values(array_filter($names, fn ($n) => str_contains($n, 'worksheets')));
        natsort($sheets);
        if (! $sheets) {
            throw new UserError('No table was found in this Excel file.');
        }

        return array_map(fn ($name) => self::rows($path, $name, $words, $max), array_slice(array_values($sheets), 0, self::MOST_SHEETS));
    }

    private static function open(string $path, string $entry): XMLReader
    {
        $reader = XMLReader::open("zip://{$path}#{$entry}", null, LIBXML_NONET | LIBXML_COMPACT);

        return $reader ?: throw new UserError('This Excel file cannot be read. Save it as CSV and try again.');
    }

    /** @return list<string> */
    private static function words(string $path): array
    {
        $xml = self::open($path, 'xl/sharedStrings.xml');
        $words = [];
        $text = '';
        while (@$xml->read()) {
            if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'si') {
                $text = '';
                $xml->isEmptyElement && $words[] = '';
            } elseif ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 't') {
                $text .= $xml->readString();
            } elseif ($xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'si') {
                $words[] = $text;
            }
        }

        return $words;
    }

    /** @return list<list<string>> */
    private static function rows(string $path, string $entry, array $words, int $max): array
    {
        $xml = self::open($path, $entry);
        $rows = [];
        $row = [];
        $at = 0;
        $type = '';
        $value = '';
        while (@$xml->read()) {
            if ($xml->nodeType === XMLReader::ELEMENT) {
                if ($xml->localName === 'row') {
                    $row = [];
                    $at = -1;
                } elseif ($xml->localName === 'c') {
                    $at = preg_match('/^[A-Z]{1,3}/', (string) $xml->getAttribute('r'), $m) ? self::column($m[0]) : $at + 1;
                    $type = (string) $xml->getAttribute('t');
                    $value = '';
                } elseif ($xml->localName === 'v' || ($xml->localName === 't' && $type === 'inlineStr')) {
                    $value .= $xml->readString();
                    if ($at < self::MOST_COLUMNS) {
                        $row[$at] = $type === 's' ? $words[(int) $value] ?? '' : $value;
                    }
                }
            } elseif ($xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'row' && array_filter($row, fn ($v) => trim($v) !== '')) {
                if (count($rows) > $max + 30) {
                    break; // The caller says that it is too long.
                }
                $line = array_fill(0, max(array_keys($row)) + 1, '');
                $rows[] = array_map(fn ($v) => trim(mb_scrub($v)), array_replace($line, $row));
            }
        }

        return $rows;
    }

    private static function column(string $letters): int
    {
        return array_reduce(str_split($letters), fn ($n, $l) => $n * 26 + ord($l) - 64, 0) - 1;
    }
}
