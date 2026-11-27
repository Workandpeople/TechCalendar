<?php

namespace App\Jobs;

use App\Models\Appointment;
use App\Models\User;
use App\Services\FirebaseCloudMessagingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendMobileAppointmentNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public int $appointmentId, public int $recipientId, public string $eventType) {}

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(FirebaseCloudMessagingService $firebase): void
    {
        $appointment = Appointment::withTrashed()->find($this->appointmentId);
        $recipient = User::query()->internal()->where('role', 2)->where('admin', false)->find($this->recipientId);
        if (! $appointment || ! $recipient) {
            return;
        }
        if ($this->eventType !== 'reassigned_from' && (int) $appointment->technician_id !== $recipient->id) {
            return;
        }

        $firebase->sendAppointmentNotification($appointment, $recipient, $this->eventType);
    }
}
