<?php

namespace App\Observers;

use App\Models\TechnicianIncident;
use App\Services\PlanningCounterCache;

final class TechnicianIncidentObserver
{
    public function __construct(private PlanningCounterCache $cache) {}

    public function saved(TechnicianIncident $incident): void
    {
        if ($incident->wasRecentlyCreated || $incident->wasChanged(['planning_status', 'billing_status'])) {
            $this->cache->invalidateIncidents();
        }
    }

    public function deleted(TechnicianIncident $incident): void
    {
        $this->cache->invalidateIncidents();
    }
}
