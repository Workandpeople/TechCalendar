<?php

namespace App\Services\GlobalPlus;

use App\Models\DossierOperation;
use App\Models\LotAppointment;
use Illuminate\Support\Str;

final class InvoiceCustomerNumber
{
    public function __construct(private InvoicePdfReader $reader) {}

    public function appliesTo(LotAppointment $row): bool
    {
        $name = $row->service?->name ?? $row->service_name ?? $row->appointment?->service?->name
            ?? $row->lot?->service?->name ?? $row->lot?->coffracServiceAlias?->external_name;
        $label = Str::upper(Str::ascii((string) $name));

        if (! preg_match('/\bRES[\s_-]*EC[\s_-]*104\b/', str_replace('_', ' ', $label))
            || preg_match('/\bSAV\b/', $label)) {
            return false;
        }

        // The luminaire sheet is also listed without a date or simply as "2025".
        $withoutVersion = preg_replace('~\b01[./-]01[./-](?:20)?25\b~', '', $label);

        return ! preg_match('~\b\d{2}[./-]\d{2}[./-]\d{2,4}\b|\b(?!2025\b)20\d{2}\b~', $withoutVersion);
    }

    public function forAppointment(LotAppointment $row): ?string
    {
        $files = [];
        if ($row->exists) {
            $row->loadMissing('documents');
            foreach ($row->documents as $file) {
                if ($this->isInvoice($file->name.' '.$file->original_name)) {
                    $files[] = [$file->disk, $file->mime, $file->path, 'lot-appointment-documents/'.$row->id];
                }
            }
        }

        $operation = $row->crmOperation ?? $row->appointment?->dossierOperation;
        if ($operation && $operation->dossier && ! $operation->dossier->trashed()) {
            foreach ($this->dossierInvoices($operation) as $file) {
                $files[] = ['local', $file->mime_type, $file->path, 'crm/dossiers/'.$operation->dossier_id];
            }
        }

        // Never pick one invoice arbitrarily, even if only one of them is machine-readable.
        if (count($files) !== 1) {
            return null;
        }
        [$disk, $mime, $path, $directory] = $files[0];
        if ($disk !== 'local' || $mime !== 'application/pdf') {
            return null;
        }

        return self::extract($this->reader->firstPage($directory, $path) ?? '');
    }

    private function dossierInvoices(DossierOperation $operation): iterable
    {
        $query = $operation->dossier->documents()->where('document_type', 'free');
        // A dossier-wide invoice cannot be attributed to one of several operations.
        $single = ! $operation->dossier->operations()->whereKeyNot($operation->id)->exists();
        $query->where(function ($query) use ($operation, $single): void {
            $query->where('dossier_operation_id', $operation->id);
            if ($single) {
                $query->orWhereNull('dossier_operation_id');
            }
        });

        return $query->get(['name', 'mime_type', 'path'])->filter(fn ($file) => $this->isInvoice($file->name));
    }

    private function isInvoice(string $label): bool
    {
        return preg_match('/(?<![a-z])facture(?![a-z])/i', Str::ascii($label)) === 1;
    }

    public static function extract(string $text): ?string
    {
        $text = str_replace(["\u{00a0}", "\u{202f}", '‑', '–'], [' ', ' ', '-', '-'], $text);
        $numbers = [];
        $label = '/\b(?:num[eé]ro|n[°ºo])\h*client\b\h*[:#]?\h*/iu';
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $parts = preg_split($label, $line);
            if (count($parts) === 1) {
                continue;
            }
            if (count($parts) !== 2) {
                return null;
            }
            // With pdftotext -layout, two or more spaces delimit an adjacent column.
            $value = preg_split('/\h{2,}/u', trim($parts[1]), 2)[0];
            if (! preg_match('/\A(?=.{3,45}\z)(?=.*[0-9])[A-Za-z0-9]+(?:[._\/-][A-Za-z0-9]+)*\z/', $value)
                || preg_match('/\A\d{1,2}[.\/-]\d{1,2}[.\/-]\d{2,4}\z/', $value)) {
                return null;
            }
            $numbers[] = $value;
        }

        return count(array_unique($numbers)) === 1 ? $numbers[0] : null;
    }
}
