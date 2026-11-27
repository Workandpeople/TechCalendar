<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\FirebaseCloudMessagingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendMarMobileNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public int $recipientId, public int $rdvId) {}

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(FirebaseCloudMessagingService $firebase): void
    {
        if ($recipient = User::query()->internal()->where('role', 2)->where('admin', false)->find($this->recipientId)) {
            $firebase->sendMarNotification($recipient, $this->rdvId);
        }
    }
}
