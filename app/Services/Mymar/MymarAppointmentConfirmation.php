<?php

namespace App\Services\Mymar;

use App\Jobs\SendMymarConfirmation;
use App\Mail\MailTemplateMailable;
use App\Models\Appointment;
use App\Models\MymarConfirmationDelivery as Delivery;
use App\Models\User;
use App\Services\AppointmentMailTemplateData;
use App\Services\GlobalMailConfiguration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

final class MymarAppointmentConfirmation
{
    public function __construct(private MymarBookingActions $actions, private MymarAfterWorksService $services,
        private AppointmentMailTemplateData $templates) {}

    public function queue(User $actor, int $rdvId, string $revision): array
    {
        $source = $this->actions->scheduled($actor, $rdvId);
        if (! hash_equals($source['expected_revision'], $revision)) {
            throw ValidationException::withMessages(['expected_revision' => 'Le RDV ou le contact MYMAR a changé. Rouvrez la confirmation.']);
        }
        $fingerprint = $this->fingerprint($source);
        if ($delivery = Delivery::query()->where('fingerprint', $fingerprint)->first()) {
            return $this->result($delivery);
        }
        [, $template] = $this->context($source);
        if ($this->disabled()) {
            throw ValidationException::withMessages(['mail' => 'L’envoi réel des mails n’est pas activé dans TechCalendar.']);
        }

        $delivery = Delivery::query()->firstOrCreate(['fingerprint' => $fingerprint],
            ['source_rdv_id' => $rdvId, 'author_id' => $actor->id, 'template_id' => $template->id, 'state' => 'queued']);
        if ($delivery->wasRecentlyCreated) {
            try {
                $job = new SendMymarConfirmation($delivery->id);
                if (in_array(config('queue.default'), ['sync', 'deferred', 'background', 'null'], true)) {
                    $job->onConnection('database');
                }
                dispatch($job);
            } catch (Throwable $exception) {
                Delivery::query()->whereKey($delivery->id)->where('state', 'queued')->update(['state' => 'failed']);
                report($exception);
                $delivery->refresh();
            }
        }

        return $this->result($delivery);
    }

    public function deliver(int $id): void
    {
        if (! Delivery::query()->whereKey($id)->where('state', 'queued')->update(['state' => 'sending'])) {
            return;
        }
        $delivery = Delivery::query()->findOrFail($id);
        try {
            $actor = User::query()->findOrFail($delivery->author_id);
            $source = $this->actions->scheduled($actor, $delivery->source_rdv_id);
            [$recipient, $template, $service] = $this->context($source);
            app(GlobalMailConfiguration::class)->refresh();
            if ($this->disabled() || ! hash_equals($delivery->fingerprint, $this->fingerprint($source))
                || (int) $delivery->template_id !== $template->id) {
                $delivery->update(['state' => 'blocked']);

                return;
            }
            $start = Carbon::instance(MymarBookingCommand::instant($source['starts_at']))->setTimezone('Europe/Paris');
            $appointment = new Appointment(['customer_last_name' => $source['customer'], 'address' => $source['address'],
                'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes($source['duration_minutes']),
                'duration_minutes' => $source['duration_minutes'], 'external_payload' => ['customer_email' => $recipient]]);
            $appointment->setRelation('service', $service)->setRelation('creator', $actor)
                ->setRelation('technician', User::query()->findOrFail($source['technician_id']));
            $mail = new MailTemplateMailable($template, $this->templates->forAppointment($appointment));
        } catch (Throwable) {
            $delivery->update(['state' => 'blocked']);

            return;
        }

        try {
            $result = Mail::to($recipient)->send($mail);
            $delivery->update(['state' => $result ? 'sent' : 'unknown']);
        } catch (Throwable $exception) {
            $this->failed($id);
            throw $exception;
        }
    }

    public function failed(int $id): void
    {
        Delivery::query()->whereKey($id)->whereIn('state', ['queued', 'sending'])->update(['state' => 'unknown']);
    }

    private function context(array $source): array
    {
        $recipient = trim((string) ($source['email'] ?? ''));
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['mail' => 'Aucune adresse bénéficiaire valide n’est disponible dans MYMAR.']);
        }
        $service = $this->services->resolve();
        $template = $service->bookingConfirmationTemplate;
        if (! $template?->is_active || MymarBookingCommand::instant($source['starts_at']) <= now()) {
            throw ValidationException::withMessages(['mail' => 'Aucun modèle de confirmation actif pour cette prestation MAR, ou le RDV est passé.']);
        }

        return [$recipient, $template, $service];
    }

    private function fingerprint(array $source): string
    {
        return hash_hmac('sha256', json_encode([$source['rdv_id'], $source['dossier_id'], $source['starts_at'],
            $source['duration_minutes'], $source['technician_id'], trim((string) ($source['email'] ?? ''))], JSON_THROW_ON_ERROR), config('app.key'));
    }

    private function disabled(): bool
    {
        return ! config('mail.delivery_enabled') || config('simulation.enabled') || app()->environment('demo')
            || in_array(config('mail.default'), ['log', 'array'], true);
    }

    private function result(Delivery $delivery): array
    {
        return ['state' => $delivery->state, 'message' => match ($delivery->state) {
            'queued', 'sending' => 'Confirmation en attente d’envoi. Vous pouvez fermer cette fenêtre.',
            'sent' => 'Confirmation déjà envoyée pour ce rendez-vous.',
            'blocked', 'failed' => 'Confirmation non envoyée. Vérifiez le RDV et la configuration.',
            default => 'Envoi non confirmé. Ne renvoyez pas le message avant vérification.',
        }];
    }
}
