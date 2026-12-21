<?php

namespace App\Http\Requests\Crm;

use App\Services\Crm\ContentAudience;
use App\Services\Crm\DossierSpreadsheetAttachment;
use App\Services\Crm\PostVisitWorkflow;
use App\Services\DocumentUpload;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

class DossierDocumentRequest extends FormRequest
{
    private const DOCUMENT_FORMATS = 'pdf,jpg,jpeg,png,webp,docx,xlsx';

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('dossier')) ?? false;
    }

    public function rules(): array
    {
        $report = $this->input('document_type') === 'report';
        $visit = $this->input('document_type') === 'visit';
        $extensions = $report ? 'pdf' : ($visit ? self::DOCUMENT_FORMATS : self::DOCUMENT_FORMATS.',xls');
        $file = $this->file('document');
        $spreadsheet = ! $report && ! $visit && $file instanceof UploadedFile ? DossierSpreadsheetAttachment::forUpload($file) : null;
        $contentRule = $spreadsheet === null
            ? 'mimes:'.$extensions
            : static function (string $attribute, UploadedFile $file, Closure $fail) use ($spreadsheet): void {
                if (! $spreadsheet->matches($file)) {
                    $fail(DossierSpreadsheetAttachment::INVALID);
                }
            };

        return [
            ...ContentAudience::rules(),
            'name' => [Rule::requiredIf(! $report && ! $visit), 'nullable', 'string', 'max:190'],
            'description' => ['nullable', 'string', 'max:10000'],
            'document_type' => ['sometimes', Rule::in(['free', 'visit', 'report'])],
            'document' => ['bail', 'required', 'file', DocumentUpload::SIZE_RULE, 'extensions:'.$extensions, $contentRule],
            'operation_id' => ['nullable', 'integer'],
            'appointment_id' => [Rule::requiredIf($visit), 'nullable', 'integer'],
            'control_reference' => [Rule::requiredIf($report), 'nullable', 'string', 'max:190'],
            'inspected_on' => [Rule::requiredIf($report), 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'issued_on' => [Rule::requiredIf($report), 'nullable', 'date_format:Y-m-d', 'after_or_equal:inspected_on', 'before_or_equal:today'],
            'outcome' => [Rule::requiredIf($report), 'nullable', Rule::in(array_keys(PostVisitWorkflow::OUTCOMES))],
            'capcee_emmy_reference' => ['nullable', 'string', 'max:255', 'not_regex:/[\x00-\x1F\x7F]/'],
            'capcee_object_type' => ['nullable', Rule::in(['Operation__c', 'Action__c'])],
            'capcee_inspection_type' => ['nullable', Rule::in(['site', 'contact'])],
            'workflow_action' => ['sometimes', Rule::in(['store', 'submit_control', 'revise_control', 'validate_report'])],
            'version' => [Rule::requiredIf($report || $visit), 'nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        $format = match ($this->input('document_type')) {
            'report' => 'Le rapport de contrôle doit être un PDF. Pour ajouter un classeur Excel, choisis « Document libre ».',
            'visit' => 'Pour la visite technique, choisis un fichier PDF, JPG, PNG, WebP, DOCX ou XLSX valide.',
            default => 'Choisis un fichier PDF, JPG, PNG, WebP, DOCX, XLS ou XLSX valide.',
        };

        return ['document.max' => DocumentUpload::TOO_LARGE, 'document.mimes' => $format, 'document.extensions' => $format];
    }
}
