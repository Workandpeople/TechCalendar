<?php

namespace App\Observers;

use App\Models\TechnicianIncident;
use App\Services\PlanningCounterCache;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

final class TechnicianIncidentObserver implements ShouldHandleEventsAfterCommit
{
    public function saved(TechnicianIncident $incident): void
    {
        if ($incident->wasRecentlyCreated || $incident->wasChanged(['planning_status', 'billing_status'])) {
            $this->invalidate();
        }
    }

    public function deleted(TechnicianIncident $incident): void
    {
        $this->invalidate();
    }

    private function invalidate(): void
    {
        PlanningCounterCache::forget('incidents:planning');
        PlanningCounterCache::forget('incidents:billing');
    }
}
