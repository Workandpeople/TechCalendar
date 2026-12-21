<?php

namespace App\Models;

use App\Casts\CofracLabel;
use App\Support\ReportOutcome;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class DossierDocument extends Model
{
    use SoftDeletes;

    protected $fillable = ['author_id', 'name', 'path', 'mime_type', 'size', 'client_visible', 'delegataire_visible',
        'description', 'document_type', 'dossier_operation_id', 'control_reference', 'inspected_on', 'issued_on', 'control_outcome',
        'capcee_emmy_reference', 'capcee_object_type', 'capcee_inspection_type'];

    protected function casts(): array
    {
        return ['name' => CofracLabel::class, 'description' => CofracLabel::class, 'client_visible' => 'boolean', 'delegataire_visible' => 'boolean', 'inspected_on' => 'date', 'issued_on' => 'date'];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id')->withTrashed();
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(DossierOperation::class, 'dossier_operation_id');
    }

    /** @param iterable<DossierOperation> $operations Already loaded for the current dossier. */
    public function reportOutcome(iterable $operations = []): ?string
    {
        if ($this->document_type !== 'report') {
            return null;
        }
        $outcome = ReportOutcome::normalize($this->control_outcome);
        if ($outcome !== null || ! $this->exists) {
            return $outcome;
        }

        // A previous version of the report must not inherit the latest verdict.
        foreach ($operations as $operation) {
            if ((int) $operation->report_document_id === (int) $this->id
                && (int) $operation->dossier_id === (int) $this->dossier_id
                && ($this->dossier_operation_id === null || (int) $this->dossier_operation_id === (int) $operation->id)) {
                return ReportOutcome::normalize($operation->control_outcome);
            }
        }

        return null;
    }

    public function dossier(): BelongsTo
    {
        return $this->belongsTo(Dossier::class)->withTrashed();
    }
}
