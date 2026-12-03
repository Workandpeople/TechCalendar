<?php

namespace App\Services\Crm;

use App\Mail\MailTemplateMailable;
use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\DossierActivity;
use App\Models\MailTemplate;
use App\Models\User;
use App\Services\AppointmentMailTemplateData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class AppointmentConfirmation
{
    public function __construct(private AppointmentMailTemplateData $templateData, private DossierMailDelivery $delivery) {}

    public static function bookingChanged(Appointment $appointment): bool
    {
        return $appointment->status === Appointment::STATUS_SCHEDULED
            && $appointment->isDirty(['starts_at', 'ends_at', 'technician_id', 'status']);
    }

    public function schedule(Appointment $appointment, User $actor): void
    {
        if (! config('crm.v2_enabled') || ! config('mail.delivery_enabled') || config('simulation.enabled')
            || app()->environment('demo') || in_array(config('mail.default'), ['log', 'array'], true)) {
            return;
        }
        $context = $this->context($appointment);
        if ($context === null) {
            return;
        }
        [$dossier, $template, $recipient] = $context;
        $mailable = new MailTemplateMailable($template, [
            ...$this->templateData->forAppointment($appointment),
            'customer_email' => $recipient,
            'company_name' => $dossier->company_name ?? '',
            'site_name' => $dossier->site_name ?? '',
            'comment' => '',
        ]);
        $activity = $dossier->activities()->create([
            'author_id' => $actor->id, 'kind' => 'mail_queued',
            'body' => 'Confirmation automatique du RDV #'.$appointment->id.' en attente d’envoi.',
            'client_visible' => false, 'delegataire_visible' => false,
            'changed_fields' => [
                'recipient' => $recipient, 'subject' => $mailable->renderedSubject, 'template_id' => $template->id,
                'delivery_status' => 'queued', 'appointment_confirmation' => $this->snapshot($appointment),
            ],
        ]);
        $mailable->dossierMailActivityId = $activity->id;
        $mailable->tries = 1;
        $mailable->timeout = 90;
        $mailable->failOnTimeout = true;
        if (in_array(config('queue.default'), ['sync', 'deferred', 'background', 'null'], true)) {
            $mailable->onConnection('database');
        }

        DB::afterCommit(function () use ($recipient, $mailable): void {
            try {
                Mail::to($recipient)->queue($mailable);
            } catch (Throwable $exception) {
                try {
                    $this->delivery->queueFailed($mailable->dossierMailActivityId);
                } catch (Throwable $trackingException) {
                    report($trackingException);
                }
                report($exception);
            }
        });
    }

    public function stillCurrent(DossierActivity $activity): bool
    {
        $fields = $activity->changed_fields;
        $snapshot = $fields['appointment_confirmation'] ?? null;
        if (! config('crm.v2_enabled') || ! is_array($snapshot) || empty($snapshot['appointment_id'])) {
            return false;
        }
        $appointment = Appointment::query()->find($snapshot['appointment_id']);
        // MySQL may reorder the keys in a JSON object.
        if (! $appointment || $snapshot != $this->snapshot($appointment)) {
            return false;
        }
        $context = $this->context($appointment);
        if ($context === null || DossierStatusCatalog::describe($appointment->dossierOperation->legacy_status)['key'] !== 'awaiting_visit') {
            return false;
        }
        [$dossier, $template, $recipient] = $context;
        if ($dossier->id !== $activity->dossier_id || $template->id !== ($fields['template_id'] ?? null) || $recipient !== ($fields['recipient'] ?? null)) {
            return false;
        }

        return ! $dossier->activities()->whereIn('kind', DossierMailDelivery::KINDS)
            ->where('id', '>', $activity->id)
            ->where('changed_fields->appointment_confirmation->appointment_id', $appointment->id)->exists();
    }

    /** @return array{Dossier,MailTemplate,string}|null */
    private function context(Appointment $appointment): ?array
    {
        if (! $appointment->dossier_operation_id || $appointment->status !== Appointment::STATUS_SCHEDULED
            || ! $appointment->starts_at?->isFuture() || in_array($appointment->external_source, ['mar', 'mymar'], true)) {
            return null;
        }
        $appointment->load('service.bookingConfirmationTemplate');
        $template = $appointment->service?->bookingConfirmationTemplate;
        if (! $template?->is_active) {
            return null;
        }
        $appointment->load('dossierOperation.dossier');
        $operation = $appointment->dossierOperation;
        $dossier = $operation?->dossier;
        $recipient = trim((string) $dossier?->email);

        return $dossier && ! $dossier->trashed() && (int) $operation->service_id === (int) $appointment->service_id
            && filter_var($recipient, FILTER_VALIDATE_EMAIL)
            ? [$dossier, $template, $recipient] : null;
    }

    private function snapshot(Appointment $appointment): array
    {
        return [
            'appointment_id' => $appointment->id,
            'operation_id' => $appointment->dossier_operation_id,
            'service_id' => $appointment->service_id,
            'technician_id' => $appointment->technician_id,
            'starts_at' => $appointment->starts_at?->toDateTimeString(),
            'ends_at' => $appointment->ends_at?->toDateTimeString(),
        ];
    }
}
