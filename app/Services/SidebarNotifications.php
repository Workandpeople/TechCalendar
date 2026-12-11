<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\TechnicianIncident;
use App\Models\User;
use App\Services\Tech\TechnicianIncidentInbox;

class SidebarNotifications
{
    public function forUser(User $user, bool $useCachedIndicators = false): array
    {
        if ($user->isExternal()) {
            return ['settings' => 0, 'today' => 0, 'pending' => 0, 'incidents' => null];
        }

        $refreshIndicators = $useCachedIndicators ? false : null;
        $incidents = $user->can('viewAny', TechnicianIncident::class)
            ? app(TechnicianIncidentInbox::class)->counts($user, $refreshIndicators) : null;
        $booking = $user->admin || in_array($user->role, [0, 1], true)
            ? app(BookingPendingCounts::class)->snapshot(refreshIndicators: $refreshIndicators)
            : ['sources' => ['cofrac' => 0, 'lots' => 0, 'mar' => 0], 'total' => 0, 'complete' => true];

        return [
            'appointment_changes' => $incidents['appointment_changes']['pending'] ?? 0,
            'incidents' => $incidents,
            'settings' => $user->admin ? app(ApplicationSettings::class)->missingCount() : 0,
            'today' => Appointment::query()->where('technician_id', $user->id)
                ->where('status', Appointment::STATUS_SCHEDULED)
                ->where('starts_at', '>=', today())->where('starts_at', '<', today()->addDay())->count(),
            'pending' => $booking['total'],
            'booking_counts' => $booking,
        ];
    }
}
