<?php

namespace App\Services;

use App\Jobs\ProcessLotImportPreviewJob;
use App\Models\LotImportPreview;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class LotImportPreviewService
{
    public function createFromUpload(
        UploadedFile $file,
        int $userId,
        string $lotType,
        int $serviceId,
        ?float $samplingPercentage = null,
        ?float $physicalSamplingPercentage = null,
        ?float $contactSamplingPercentage = null,
        ?int $coffracServiceAliasId = null,
        ?string $requestedLotName = null,
        ?string $delegataire = null,
        ?string $receivedAt = null,
        ?string $comment = null,
        ?int $delegataireId = null,
        ?UploadedFile $synthesis = null,
    ): LotImportPreview {
        $storedFile = $this->storeOriginalFile($file);
        $storedSynthesis = null;

        try {
            $storedSynthesis = $synthesis ? app(LotSynthesis::class)->store($synthesis) : null;
            $preview = LotImportPreview::query()->create([
                'uuid' => (string) Str::uuid(),
                'status' => LotImportPreview::STATUS_PENDING,
                'progress' => 0,
                'stage' => 'Import en attente dans la file.',
                'name' => filled($requestedLotName) ? trim((string) $requestedLotName) : null,
                'type' => $lotType,
                'service_id' => $serviceId,
                'coffrac_service_alias_id' => $coffracServiceAliasId,
                'sampling_percentage' => $samplingPercentage,
                'physical_sampling_percentage' => $physicalSamplingPercentage,
                'contact_sampling_percentage' => $contactSamplingPercentage,
                'delegataire' => filled($delegataire) ? trim((string) $delegataire) : null,
                'delegataire_id' => $delegataireId,
                'received_at' => $receivedAt,
                'comment' => filled($comment) ? trim((string) $comment) : null,
                'original_filename' => $file->getClientOriginalName(),
                'original_file_disk' => $storedFile['disk'],
                'original_file_path' => $storedFile['path'],
                'original_file_size' => $storedFile['size'],
                'original_file_mime' => $storedFile['mime'],
                'synthesis' => $storedSynthesis,
                'ai_model' => config('services.openai.model'),
                'created_by' => $userId,
            ]);
        } catch (Throwable $exception) {
            Storage::disk($storedFile['disk'])->delete($storedFile['path']);
            app(LotSynthesis::class)->delete($storedSynthesis);
            throw $exception;
        }

        ProcessLotImportPreviewJob::dispatch($preview->id);

        return $preview;
    }

    public function retry(LotImportPreview $preview): LotImportPreview
    {
        if ($preview->status !== LotImportPreview::STATUS_FAILED) {
            throw new RuntimeException('Seul un import en erreur peut être relancé.');
        }

        if (! filled($preview->original_file_disk) || ! filled($preview->original_file_path)) {
            throw new RuntimeException('Le fichier original de cet import est introuvable.');
        }

        if (! Storage::disk((string) $preview->original_file_disk)->exists((string) $preview->original_file_path)) {
            throw new RuntimeException('Le fichier original de cet import n existe plus en stockage.');
        }

        $preview->update([
            'status' => LotImportPreview::STATUS_PENDING,
            'progress' => 0,
            'stage' => 'Import relancé et en attente dans la file.',
            'total_rows' => 0,
            'normalized_rows' => 0,
            'rejected_rows' => 0,
            'ai_model' => config('services.openai.model'),
            'payload' => null,
            'error_message' => null,
            'completed_at' => null,
        ]);

        ProcessLotImportPreviewJob::dispatch($preview->id);

        return $preview->refresh();
    }

    /**
     * @return array{disk:string,path:string,size:int|null,mime:string|null}
     */
    private function storeOriginalFile(UploadedFile $file): array
    {
        $disk = 'local';
        $extension = strtolower($file->getClientOriginalExtension() ?: 'bin');
        $path = $file->storeAs(
            'lot-import-previews/'.now()->format('Y/m'),
            Str::uuid()->toString().'.'.$extension,
            $disk,
        );

        if (! $path) {
            throw new \RuntimeException('Impossible de sauvegarder le fichier original du lot.');
        }

        return [
            'disk' => $disk,
            'path' => $path,
            'size' => $file->getSize(),
            'mime' => $file->getClientMimeType(),
        ];
    }
}
