<?php

namespace App\Services\Crm;

use DOMDocument;
use DOMElement;
use Illuminate\Http\UploadedFile;
use ZipArchive;

enum DossierSpreadsheetAttachment: string
{
    case Xls = 'xls';
    case Xlsx = 'xlsx';

    public const INVALID = 'Le contenu du fichier ne correspond pas à un classeur Excel .xls ou .xlsx valide. Réenregistre le classeur au format .xlsx et réessaie.';

    private const XML_LIMIT = 1024 * 1024;

    public static function forUpload(UploadedFile $file): ?self
    {
        return self::tryFrom(strtolower($file->getClientOriginalExtension()));
    }

    public function mime(): string
    {
        return match ($this) {
            self::Xls => 'application/vnd.ms-excel',
            self::Xlsx => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        };
    }

    public function matches(UploadedFile $file): bool
    {
        return match ($this) {
            self::Xls => $file->getMimeType() === $this->mime()
                && file_get_contents($file->getPathname(), length: 8) === hex2bin('d0cf11e0a1b11ae1'),
            self::Xlsx => $this->isXlsx($file->getPathname()),
        };
    }

    private function isXlsx(string $path): bool
    {
        if (! class_exists(ZipArchive::class)) {
            return false;
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }

        try {
            $workbook = $this->xmlRoot($zip, 'xl/workbook.xml');
            if ($workbook?->localName !== 'workbook' || ! in_array($workbook->namespaceURI, [
                'http://schemas.openxmlformats.org/spreadsheetml/2006/main',
                'http://purl.oclc.org/ooxml/spreadsheetml/main',
            ], true) || $zip->locateName('xl/vbaProject.bin', ZipArchive::FL_NOCASE) !== false) {
                return false;
            }

            $types = $this->xmlRoot($zip, '[Content_Types].xml');
            $namespace = 'http://schemas.openxmlformats.org/package/2006/content-types';
            if ($types?->localName !== 'Types' || $types->namespaceURI !== $namespace) {
                return false;
            }
            foreach ($types->getElementsByTagNameNS($namespace, 'Override') as $part) {
                if ($part->getAttribute('PartName') === '/xl/workbook.xml') {
                    return $part->getAttribute('ContentType') === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';
                }
            }

            return false;
        } finally {
            $zip->close();
        }
    }

    private function xmlRoot(ZipArchive $zip, string $part): ?DOMElement
    {
        // Inspect only bounded package metadata, never extract or render a workbook.
        $xml = $zip->getFromName($part, self::XML_LIMIT + 1);
        if ($xml === false || $xml === '' || strlen($xml) > self::XML_LIMIT) {
            return null;
        }
        $document = new DOMDocument;
        $options = LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING;
        if (defined('LIBXML_NO_XXE')) {
            $options |= LIBXML_NO_XXE;
        }

        return $document->loadXML($xml, $options) && $document->doctype === null
            ? $document->documentElement
            : null;
    }
}
