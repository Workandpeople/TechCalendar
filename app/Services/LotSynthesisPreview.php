<?php

namespace App\Services;

use Illuminate\Support\Str;
use SimpleXMLElement;
use ZipArchive;

final class LotSynthesisPreview
{
    private const ROWS = 120;

    private const COLUMNS = 32;

    private const XML_BYTES = 4 * 1024 * 1024;

    public static function isWorkbook(string $path): bool
    {
        if (! class_exists(ZipArchive::class)) {
            return false;
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }
        try {
            return self::xml($zip, 'xl/workbook.xml') !== null;
        } finally {
            $zip->close();
        }
    }

    public function spreadsheet(string $path, string $format, int $sheet): array
    {
        if ($format === 'csv') {
            return ['sheets' => [], 'sheet' => 0, 'rows' => $this->csv($path)];
        }

        if ($format !== 'xlsx' || ! class_exists(ZipArchive::class)) {
            return ['sheets' => [], 'sheet' => 0, 'rows' => []];
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return ['sheets' => [], 'sheet' => 0, 'rows' => []];
        }

        try {
            $sheets = $this->worksheets($zip);
            $sheet = isset($sheets[$sheet]) ? $sheet : 0;
            $worksheet = isset($sheets[$sheet]) ? self::xml($zip, $sheets[$sheet]['path']) : null;
            $strings = [];
            $shared = self::xml($zip, 'xl/sharedStrings.xml');
            foreach ($shared?->si ?? [] as $item) {
                $strings[] = $this->label($item);
            }

            $rows = [];
            foreach ($worksheet?->sheetData?->row ?? [] as $row) {
                $values = [];
                foreach ($row->c as $cell) {
                    if (! preg_match('/^([A-Z]{1,3})[0-9]+$/D', (string) $cell['r'], $match)) {
                        continue;
                    }
                    $column = 0;
                    foreach (str_split($match[1]) as $letter) {
                        $column = $column * 26 + ord($letter) - 64;
                    }
                    if ($column > self::COLUMNS) {
                        continue;
                    }
                    $value = match ((string) $cell['t']) {
                        's' => isset($cell->v) ? ($strings[(int) $cell->v] ?? '') : '',
                        'inlineStr' => isset($cell->is) ? $this->label($cell->is) : '',
                        'b' => (string) $cell->v === '1' ? 'VRAI' : 'FAUX',
                        default => (string) $cell->v,
                    };
                    $values[$column - 1] = Str::limit($value, 240, '');
                }
                $rows[] = $values;
                if (count($rows) === self::ROWS) {
                    break;
                }
            }

            return ['sheets' => array_column($sheets, 'label'), 'sheet' => $sheet, 'rows' => $rows];
        } finally {
            $zip->close();
        }
    }

    private static function xml(ZipArchive $zip, string $name): ?SimpleXMLElement
    {
        $entry = $zip->statName($name);
        if (! $entry || $entry['size'] > self::XML_BYTES) {
            return null;
        }
        $xml = $zip->getFromName($name);
        if (! $xml || str_contains($xml, '<!DOCTYPE')) {
            return null;
        }

        return simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) ?: null;
    }

    private function worksheets(ZipArchive $zip): array
    {
        $links = self::xml($zip, 'xl/_rels/workbook.xml.rels');
        $targets = [];
        foreach ($links?->Relationship ?? [] as $link) {
            $attributes = $link->attributes();
            $target = (string) $attributes['Target'];
            if ((string) $attributes['TargetMode'] !== 'External'
                && preg_match('~^(?:/xl/)?(worksheets/[A-Za-z0-9_.-]+[.]xml)$~D', $target, $match)) {
                $targets[(string) $attributes['Id']] = 'xl/'.$match[1];
            }
        }
        $workbook = self::xml($zip, 'xl/workbook.xml');
        $sheets = [];
        foreach ($workbook?->sheets?->sheet ?? [] as $sheet) {
            if (in_array((string) $sheet['state'], ['hidden', 'veryHidden'], true)) {
                continue;
            }
            $relation = (string) ($sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] ?? '');
            if (isset($targets[$relation])) {
                $sheets[] = ['label' => Str::limit((string) $sheet['name'], 80, ''), 'path' => $targets[$relation]];
            }
            if (count($sheets) === 30) {
                break;
            }
        }

        return $sheets;
    }

    private function label(SimpleXMLElement $element): string
    {
        $text = (string) $element->t;
        foreach ($element->r as $part) {
            $text .= (string) $part->t;
        }

        return Str::limit($text, 240, '');
    }

    private function csv(string $path): array
    {
        $sample = file_get_contents($path, false, null, 0, 256 * 1024);
        if ($sample === false || $sample === '' || ! mb_check_encoding($sample, 'UTF-8')) {
            return [];
        }
        $sample = preg_replace('/^\xEF\xBB\xBF/', '', $sample);
        $firstLine = strtok($sample, "\r\n") ?: '';
        $delimiters = [',', ';', "\t"];
        usort($delimiters, fn ($a, $b) => count(str_getcsv($firstLine, $b, '"', '')) <=> count(str_getcsv($firstLine, $a, '"', '')));
        $handle = fopen('php://temp', 'w+b');
        fwrite($handle, $sample);
        rewind($handle);
        try {
            $rows = [];
            while (count($rows) < self::ROWS && ($line = fgetcsv($handle, 0, $delimiters[0], '"', '')) !== false) {
                $rows[] = array_map(fn ($value) => Str::limit((string) $value, 240, ''), array_slice($line, 0, self::COLUMNS));
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }
}
