<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Mymar\MymarPendingBookingCount;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RefreshMymarBookingCount implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 20;

    public int $tries = 1;

    public int $timeout = 12;

    public function handle(MymarPendingBookingCount $counter): void
    {
        // Resolve the current configuration and epoch here, never serialize credentials.
        $counter->refresh();
    }
}
