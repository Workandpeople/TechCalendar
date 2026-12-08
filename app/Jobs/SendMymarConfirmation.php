<?php

namespace App\Jobs;

use App\Services\Mymar\MymarAppointmentConfirmation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SendMymarConfirmation implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public bool $failOnTimeout = true;

    public function __construct(public int $deliveryId) {}

    public function handle(MymarAppointmentConfirmation $confirmations): void
    {
        $confirmations->deliver($this->deliveryId);
    }

    public function failed(?\Throwable $exception): void
    {
        app(MymarAppointmentConfirmation::class)->failed($this->deliveryId);
    }
}
