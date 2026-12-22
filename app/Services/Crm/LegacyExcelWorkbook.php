<?php

namespace App\Services\Crm;

use SplFileObject;

/** Recognise a BIFF workbook without loading sheets or trusting the MIME of the shared Office container. */
final class LegacyExcelWorkbook
{
    private const MAX_CHAIN = 64;

    private function __construct(
        private readonly SplFileObject $file,
        private readonly string $header,
        private readonly int $sectorSize,
    ) {}

    public static function matches(string $path): bool
    {
        $file = new SplFileObject($path, 'rb');
        $header = $file->fread(512);
        if ($header === false || strlen($header) !== 512 || ! str_starts_with($header, hex2bin('d0cf11e0a1b11ae1'))) {
            return false;
        }

        $format = unpack('vversion/vorder/vshift/vmini', $header, 26);
        if ($format['order'] !== 0xFFFE || $format['mini'] !== 6
            || ! in_array([$format['version'], $format['shift']], [[3, 9], [4, 12]], true)) {
            return false;
        }

        return (new self($file, $header, 1 << $format['shift']))->hasWorkbook();
    }

    private function hasWorkbook(): bool
    {
        $sector = unpack('V', $this->header, 48)[1];
        $directory = $this->readSector($sector);
        if ($directory === null || ord($directory[66]) !== 5) {
            return false;
        }

        // Follow only the root's sibling tree: embedded worksheets do not make a Word document an XLS.
        $pending = [unpack('V', $directory, 76)[1]];
        $visited = [];
        while ($pending !== [] && count($visited) < self::MAX_CHAIN) {
            $id = array_pop($pending);
            if ($id === 0xFFFFFFFF || isset($visited[$id])) {
                continue;
            }
            $visited[$id] = true;
            $offset = $id * 128;
            while ($offset >= strlen($directory)) {
                if (strlen($directory) >= self::MAX_CHAIN * $this->sectorSize
                    || ($sector = $this->nextSector($sector)) === null
                    || ($page = $this->readSector($sector)) === null) {
                    return false;
                }
                $directory .= $page;
            }

            $entry = substr($directory, $offset, 128);
            $fields = unpack('vlength/Ctype/x/Vleft/Vright', $entry, 64);
            $pending[] = $fields['left'];
            $pending[] = $fields['right'];
            if ($fields['type'] !== 2 || ! in_array($fields['length'], [10, 18], true)) {
                continue;
            }
            $name = mb_convert_encoding(substr($entry, 0, $fields['length']), 'UTF-8', 'UTF-16LE');
            if (in_array(strtolower($name), ["workbook\0", "book\0"], true)) {
                return $this->hasWorkbookHeader($entry, $directory);
            }
        }

        return false;
    }

    private function hasWorkbookHeader(string $entry, string $root): bool
    {
        ['sector' => $sector, 'size' => $size] = unpack('Vsector/Vsize', $entry, 116);
        if ($size < 12 || $size > $this->file->getSize()) {
            return false;
        }
        $offset = 0;
        if ($size < 4096) {
            // Small streams live in 64-byte slots in the root storage's mini stream.
            $offset = $sector * 64;
            if ($offset + 8 > unpack('V', $root, 120)[1] || $offset >= self::MAX_CHAIN * $this->sectorSize) {
                return false;
            }
            $sector = unpack('V', $root, 116)[1];
            while ($offset >= $this->sectorSize) {
                $sector = $this->nextSector($sector);
                if ($sector === null) {
                    return false;
                }
                $offset -= $this->sectorSize;
            }
        }

        $data = $this->readSector($sector);
        if ($data === null) {
            return false;
        }
        $bof = unpack('vrecord/vlength/vversion/vtype', $data, $offset);

        return $bof['record'] === 0x0809 && $bof['type'] === 0x0005
            && in_array($bof['version'], [0x0500, 0x0600], true)
            && $bof['length'] >= 8 && $size >= $bof['length'] + 4;
    }

    private function nextSector(int $sector): ?int
    {
        $entries = intdiv($this->sectorSize, 4);
        $index = intdiv($sector, $entries);
        // Bound random reads to the FAT pointers in the compound file header.
        if ($index >= 109) {
            return null;
        }
        $fat = $this->readSector(unpack('V', $this->header, 76 + 4 * $index)[1]);

        return $fat === null ? null : unpack('V', $fat, 4 * ($sector % $entries))[1];
    }

    private function readSector(int $sector): ?string
    {
        $offset = ($sector + 1) * $this->sectorSize;
        if ($offset + $this->sectorSize > $this->file->getSize() || $this->file->fseek($offset) !== 0) {
            return null;
        }
        $data = $this->file->fread($this->sectorSize);

        return $data !== false && strlen($data) === $this->sectorSize ? $data : null;
    }
}
