<?php

namespace App\Services\Tech;

use App\Models\TechnicianIncident;
use App\Models\User;
use App\Services\Crm\AppointmentChangeReviews;
use App\Services\Crm\GroupedFilterCounts;
use Illuminate\Database\Eloquent\Builder;
use App\Services\PlanningCounterCache;
use App\Services\PlanningCounterPerformance;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class TechnicianIncidentInbox
{
    public function counts(User $actor, ?bool $refreshIndicators = null): array
    {
        Gate::forUser($actor)->authorize('viewAny', TechnicianIncident::class);
        $canReviewBilling = Gate::forUser($actor)->allows('reviewBilling', TechnicianIncident::class);
        $compute = fn () => $this->liveCounts($actor, $canReviewBilling);

        // The inbox is global to authorized staff; the billing count is not.
        return $refreshIndicators === null ? $compute() : PlanningCounterCache::snapshot(
            $canReviewBilling ? 'incidents:billing' : 'incidents:planning', $compute, $refreshIndicators,
        );
    }

    private function liveCounts(User $actor, bool $canReviewBilling): array
    {
        $changes = PlanningCounterPerformance::track('global_plus', fn () => app(AppointmentChangeReviews::class)->counts($actor));

        return ['appointment_changes' => $changes] + PlanningCounterPerformance::track('incidents', fn () => [
            'pending' => TechnicianIncident::where('planning_status', 'pending')->count(),
            'billing' => $canReviewBilling
                ? TechnicianIncident::whereIn('billing_status', ['review', 'billable'])->count() : null,
            'latest_id' => (int) TechnicianIncident::max('id'),
        ]);
    }

    public function search(User $actor, array $filters): LengthAwarePaginator
    {
        $query = $this->scope($actor, $filters)->with(['dossier.client:id,name', 'dossier.delegataire:id,name',
            'appointment.lotAppointments:id,appointment_id,lot_id', 'appointment.dossierOperation.lotAppointments:id,dossier_operation_id,lot_id',
            'technician:id,first_name,last_name', 'document', 'handler:id,first_name,last_name',
            'billingReviewer:id,first_name,last_name']);
        if (filled($filters['source'] ?? null)) {
            $query->where('source', $filters['source']);
        }
        if (($filters['status'] ?? 'pending') !== 'all') {
            $query->where('planning_status', $filters['status'] ?? 'pending');
        }
        if (filled($filters['billing'] ?? null)) {
            Gate::forUser($actor)->authorize('reviewBilling', TechnicianIncident::class);
            $query->where('billing_status', $filters['billing']);
        }
        if (filled($filters['reason'] ?? null)) {
            $query->where('reason', $filters['reason']);
        }
        $results = $query->orderByDesc('reported_at')->orderByDesc('id')->paginate(20)->withQueryString();
        $results->getCollection()->where('source', 'mymar')->load(['sourceRequest:id,status,result', 'statusRequest:id,status,result']);

        return $results;
    }

    public function filterCounts(User $actor, array $filters): array
    {
        $filters['status'] ??= 'pending';

        return GroupedFilterCounts::incidents($this->scope($actor, $filters), $filters,
            Gate::forUser($actor)->allows('reviewBilling', TechnicianIncident::class));
    }

    private function scope(User $actor, array $filters): Builder
    {
        Gate::forUser($actor)->authorize('viewAny', TechnicianIncident::class);
        $query = TechnicianIncident::query();
        if (isset($filters['dossier_id'])) {
            $query->where('dossier_id', $filters['dossier_id']);
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
            if (filled($filters[$key] ?? null)) {
                $query->where('reported_at', $operator, $filters[$key].($key === 'from' ? ' 00:00:00' : ' 23:59:59'));
            }
        }
        if (filled($filters['q'] ?? null)) {
            $terms = array_map(fn ($word) => '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word).'%',
                preg_split('/\s+/u', trim($filters['q']), -1, PREG_SPLIT_NO_EMPTY));
            $query->where(function ($query) use ($terms): void {
                $query->whereHas('dossier', function ($dossiers) use ($terms): void {
                    foreach ($terms as $term) {
                        $dossiers->where(function ($dossiers) use ($term): void {
                            foreach (['reference', 'company_name', 'first_name', 'last_name', 'address', 'postal_code', 'city'] as $column) {
                                $dossiers->orWhereRaw("$column LIKE ? ESCAPE '!'", [$term]);
                            }
                        });
                    }
                })->orWhereHas('technician', function ($users) use ($terms): void {
                    foreach ($terms as $term) {
                        $users->where(fn ($users) => $users->whereRaw("first_name LIKE ? ESCAPE '!'", [$term])
                            ->orWhereRaw("last_name LIKE ? ESCAPE '!'", [$term]));
                    }
                })->orWhere(function ($remote) use ($terms): void {
                    $remote->where('source', 'mymar');
                    $grammar = DB::connection()->getQueryGrammar();
                    foreach ($terms as $term) {
                        $remote->where(fn ($remote) => $remote->whereRaw($grammar->wrap('source_context->customer')." LIKE ? ESCAPE '!'", [$term])
                            ->orWhereRaw($grammar->wrap('source_context->address')." LIKE ? ESCAPE '!'", [$term]));
                    }
                });
            });
        }

        return $query;
    }

    public function update(User $actor, TechnicianIncident $incident, array $data): void
    {
        DB::transaction(function () use ($actor, $incident, $data): void {
            $locked = TechnicianIncident::query()->lockForUpdate()->findOrFail($incident->id);
            $actor = User::query()->lockForUpdate()->find($actor->id);
            abort_unless($actor, 403);
            Gate::forUser($actor)->authorize('update', $locked);
            $billing = $data['section'] === 'billing';
            if ($billing) {
                Gate::forUser($actor)->authorize('reviewBilling', TechnicianIncident::class);
            }
            if ($locked->version !== (int) $data['version']) {
                throw ValidationException::withMessages(['version' => 'Ce signalement a été modifié par un collègue. Rechargez la page avant de réessayer.']);
            }
            $prefix = $billing ? 'billing' : 'planning';
            $before = $locked->only([$prefix.'_status', $prefix.'_note']);
            $after = [$prefix.'_status' => $data['status'], $prefix.'_note' => trim($data['note'])];
            if ($before === $after) {
                return;
            }
            $locked->forceFill([...$after, ...($billing
                ? ['billing_reviewed_by' => $actor->id, 'billing_reviewed_at' => now()]
                : ['handled_by' => $actor->id, 'handled_at' => now()]), 'version' => $locked->version + 1])->save();
            if ($locked->source === 'mymar') {
                DB::table('technician_incident_reviews')->insert(['incident_id' => $locked->id, 'author_id' => $actor->id,
                    'section' => $data['section'], 'before' => json_encode($before, JSON_THROW_ON_ERROR),
                    'after' => json_encode($after, JSON_THROW_ON_ERROR), 'created_at' => now()]);

                return;
            }
            $locked->dossier->activities()->create([
                'author_id' => $actor->id, 'kind' => 'on_site_reviewed',
                'body' => 'Signalement technicien #'.$locked->id.' · '.($billing ? 'Comptabilité : ' : 'Planning : ')
                    .($billing ? TechnicianIncident::BILLING_STATUSES : TechnicianIncident::PLANNING_STATUSES)[$data['status']],
                'changed_fields' => ['incident_id' => $locked->id, 'before' => $before, 'after' => $after],
                'client_visible' => false, 'delegataire_visible' => false,
            ]);
        }, 3);
    }
}
