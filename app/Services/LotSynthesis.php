<?php

namespace App\Services;

use App\Models\Lot;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class LotSynthesis
{
    public const RULES = ['bail', 'file', 'max:10240', 'extensions:xlsx,xls,csv,pdf'];

    /** @return array{path:string,name:string,format:string} */
    public function store(UploadedFile $file): array
    {
        $format = strtolower($file->getClientOriginalExtension());
        $mime = $file->getMimeType();
        $mimes = match ($format) {
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
            'xls' => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/CDFV2'],
            'csv' => ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel'],
            'pdf' => ['application/pdf'],
            default => [],
        };
        if (! in_array($mime, $mimes, true) || ($format === 'xlsx' && ! LotSynthesisPreview::isWorkbook($file->getPathname()))) {
            throw ValidationException::withMessages(['synthesis' => 'Le contenu de la synthèse ne correspond pas au format du fichier.']);
        }

        $path = $file->storeAs('lot-syntheses/'.now()->format('Y/m'), Str::uuid().'.'.$format, 'local');
        if (! $path) {
            throw new RuntimeException('Impossible de sauvegarder la synthèse du lot.');
        }

        $name = preg_replace('/[[:cntrl:]]/u', '_', str_replace(['/', chr(92)], '_', $file->getClientOriginalName()));

        return ['path' => $path, 'name' => Str::limit($name ?: 'synthese.'.$format, 190, ''), 'format' => $format];
    }

    public function replace(Lot $lot, UploadedFile $file): void
    {
        $synthesis = $this->store($file);
        try {
            $previous = DB::transaction(function () use ($lot, $synthesis): ?array {
                $current = Lot::query()->lockForUpdate()->findOrFail($lot->id);
                $old = $current->synthesis;
                $current->update(['synthesis' => $synthesis]);

                return $old;
            }, 3);
        } catch (Throwable $exception) {
            $this->delete($synthesis);
            throw $exception;
        }
        $this->delete($previous);
    }

    public function delete(?array $synthesis): void
    {
        if (isset($synthesis['path'])) {
            Storage::disk('local')->delete($synthesis['path']);
        }
    }
}
