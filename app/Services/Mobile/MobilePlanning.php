<?php

namespace App\Services\Mobile;

use App\Models\Appointment;
use App\Models\TechnicianDailyRouteMetric;
use App\Models\User;
use App\Services\Mymar\MymarCalendarFeed;
use App\Services\Tech\TechnicianWorkspace;
use Carbon\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class MobilePlanning
{
    public function __construct(private readonly TechnicianWorkspace $workspace, private readonly MymarCalendarFeed $mar) {}

    public function window(User $actor, array $filters): array
    {
        $now = now('Europe/Paris');
        $from = isset($filters['start']) ? Carbon::parse($filters['start'], 'Europe/Paris')->startOfDay() : $now->copy()->startOfWeek();
        $to = isset($filters['end']) ? Carbon::parse($filters['end'], 'Europe/Paris')->endOfDay() : $now->copy()->addDays(45)->endOfDay();
        if ($to < $from) {
            throw ValidationException::withMessages(['end' => 'La fin doit suivre le debut de la periode.']);
        }
        $to = $to->min($from->copy()->addDays(120)->endOfDay());
        $appointments = $this->workspace->appointmentsQuery($actor)
            ->where('starts_at', '<=', $to)->where('ends_at', '>=', $from)->orderBy('starts_at')->orderBy('id')->get()
            ->filter(fn (Appointment $appointment) => Gate::forUser($actor)->allows('view', $appointment));
        $mar = $this->mar->window([$actor->id], $from, $to);
        $cards = $appointments->map(fn (Appointment $appointment) => $this->appointment($appointment))->values();
        foreach ($mar['events'] as $event) {
            $data = $event['extendedProps'];
            $cards->push([
                'id' => -$data['source_rdv_id'], 'external_source' => 'mymar', 'external_reference' => (string) $data['source_rdv_id'],
                'service_label' => $data['service_label'], 'service_type' => 'MAR', 'service_name' => $data['service_name'],
                'customer_name' => $data['customer_name'] ?: $data['service_label'], 'customer_phone' => null,
                'address' => trim(implode(', ', array_filter([$data['address'], trim($data['postal_code'].' '.$data['city'])]))),
                'postal_code' => $data['postal_code'], 'city' => $data['city'], 'latitude' => null, 'longitude' => null,
                'starts_at' => $event['start'], 'ends_at' => $event['end'], 'duration_minutes' => $data['duration_minutes'],
                'comment' => null, 'documents' => [], 'status_label' => 'Planifie',
                'details_path' => $data['visit_phase'] === 'after_works' ? '/mobile/mar/appointments/'.$data['source_rdv_id'] : null,
                'can_upload_document' => false, 'can_report' => $data['visit_phase'] === 'after_works',
            ]);
        }
        $cards = $cards->sortBy('starts_at')->values();
        $week = $cards->filter(fn (array $card) => Carbon::parse($card['starts_at'])->betweenIncluded($now->copy()->startOfWeek(), $now->copy()->endOfWeek()));
        $metrics = TechnicianDailyRouteMetric::query()->where('technician_id', $actor->id)
            ->whereBetween('service_date', [$now->copy()->startOfWeek()->toDateString(), $now->copy()->endOfWeek()->toDateString()])->get();

        return [
            'generated_at' => $now->toIso8601String(), 'period' => ['start' => $from->toDateString(), 'end' => $to->toDateString()],
            'mar_state' => $mar['state'], 'appointments' => $cards,
            'widgets' => [
                'today_count' => $cards->filter(fn (array $card) => Carbon::parse($card['starts_at'])->setTimezone('Europe/Paris')->isSameDay($now))->count(),
                'week_count' => $week->count(), 'week_planned_hours' => round($week->sum('duration_minutes') / 60, 1),
                'week_drive_km' => round((float) $metrics->sum('drive_distance_km'), 1),
                'week_drive_hours' => round($metrics->sum('drive_duration_minutes') / 60, 1),
                'week_overtime_hours' => round($metrics->sum('overtime_minutes') / 60, 1),
                'next_appointment' => $cards->first(fn (array $card) => Carbon::parse($card['ends_at']) > $now),
            ],
        ];
    }

    private function appointment(Appointment $appointment): array
    {
        preg_match('/\b(\d{5})\b(?:\s+([^,]+))?/u', (string) $appointment->address, $location);
        $phone = $this->workspace->card($appointment)['phone']['href'] ?? null;

        return [
            'id' => $appointment->id, 'external_source' => $appointment->external_source, 'external_reference' => $appointment->external_reference,
            'service_label' => $appointment->service ? $appointment->service->display_type.' - '.$appointment->service->name : 'Prestation',
            'service_type' => $appointment->service?->type, 'service_name' => $appointment->service?->name,
            'customer_name' => trim($appointment->customer_first_name.' '.$appointment->customer_last_name), 'customer_phone' => $phone ? substr($phone, 4) : null,
            'address' => $appointment->address, 'postal_code' => $location[1] ?? null, 'city' => isset($location[2]) ? trim($location[2]) : null,
            'latitude' => $appointment->latitude, 'longitude' => $appointment->longitude,
            'starts_at' => $appointment->starts_at?->toIso8601String(), 'ends_at' => $appointment->ends_at?->toIso8601String(),
            'duration_minutes' => $appointment->duration_minutes, 'comment' => $appointment->comment, 'documents' => [],
            'status_label' => $appointment->status === Appointment::STATUS_PROBLEM ? 'Probleme RDV' : 'Planifie',
            'details_path' => '/mobile/appointments/'.$appointment->id.'/details',
            'can_upload_document' => $appointment->dossierOperation?->dossier !== null,
        ];
    }
}
