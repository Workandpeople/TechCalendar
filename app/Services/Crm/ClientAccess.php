<?php

namespace App\Services\Crm;

use App\Models\Dossier;
use App\Models\DossierActivity;
use App\Models\DossierOperation;
use App\Models\ExternalDelegataire;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\Service;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class ClientAccess
{
    public function __construct(private readonly PortalCategoryAccess $categories) {}

    public const DELEGATAIRE_UPLOAD = 'upload_delegataire_documents';

    public const PERMISSIONS = [
        'create_dossiers' => 'Créer des dossiers en prise de RDV',
        'documents' => 'Consulter les documents partagés',
        'comments' => 'Lire les commentaires partagés',
        'add_comments' => 'Ajouter des commentaires',
        'upload_documents' => 'Ajouter des documents',
        self::DELEGATAIRE_UPLOAD => 'Ajouter des documents',
        'upload_corrections' => 'Ajouter des justificatifs',
        'lots' => 'Consulter les lots attribués',
    ];

    public static function defaults(string $kind): array
    {
        return ['create_dossiers' => $kind === 'client', 'documents' => true, 'comments' => true,
            'add_comments' => $kind === 'client', 'upload_documents' => $kind === 'client',
            self::DELEGATAIRE_UPLOAD => false, 'upload_corrections' => $kind === 'client', 'lots' => true];
    }

    public static function configurablePermissions(?string $kind): array
    {
        return array_diff_key(self::PERMISSIONS, array_flip(match ($kind) {
            'client' => [self::DELEGATAIRE_UPLOAD],
            'delegataire' => ['create_dossiers', 'upload_documents', 'upload_corrections'],
            default => ['create_dossiers', 'upload_documents', 'upload_corrections', self::DELEGATAIRE_UPLOAD],
        }));
    }

    public function permissions(User $user): array
    {
        // Preserve explicit revocations; neither fallback grants document read access.
        $kind = $user->externalClient?->kind;
        $client = $kind === 'client';
        $permissions = ['create_dossiers' => $client,
            'upload_corrections' => $client, ...($user->portal_permissions ?? [])];

        return array_intersect_key($permissions, self::configurablePermissions($kind));
    }

    public function active(User $user): bool
    {
        return config('crm.v2_enabled') && $user->isExternal() && $user->role === User::ROLE_EXTERNAL
            && ! $user->admin && ! $user->trashed() && $user->portal_enabled
            && (bool) $user->externalClient?->is_active;
    }

    public function allows(User $user, string $permission): bool
    {
        $permissions = $this->permissions($user);
        $readPermission = ['add_comments' => 'comments', 'upload_documents' => 'documents',
            'upload_corrections' => 'documents', self::DELEGATAIRE_UPLOAD => 'documents'][$permission] ?? null;

        return $this->active($user) && ! $user->must_change_password
            && in_array($permission, array_keys(self::PERMISSIONS), true)
            && ($readPermission === null || ($permissions[$readPermission] ?? false) === true)
            && ($permissions[$permission] ?? false) === true;
    }

    public function uploadDocument(User $user, Dossier $dossier): bool
    {
        return ($this->allows($user, self::DELEGATAIRE_UPLOAD) || $this->allows($user, 'upload_corrections')
                || $this->allows($user, 'upload_documents')) && $this->viewDossier($user, $dossier);
    }

    public function removableDocuments(User $user, Dossier $dossier): Builder
    {
        $documents = $dossier->documents()->getQuery();
        if ($user->externalClient?->kind !== 'client' || ! $this->uploadDocument($user, $dossier)) {
            return $documents->whereRaw('1 = 0');
        }

        return $documents->where('author_id', $user->id)->where('document_type', 'free')->where('client_visible', true)
            ->whereNotExists(fn (QueryBuilder $query) => $query->selectRaw('1')->from('dossier_operations')
                ->whereColumn('dossier_operations.dossier_id', 'dossier_documents.dossier_id')
                ->whereColumn('report_document_id', 'dossier_documents.id'))
            ->whereNotExists(fn (QueryBuilder $query) => $query->selectRaw('1')->from('capcee_automatic_submissions')
                ->whereColumn('dossier_document_id', 'dossier_documents.id'))
            // Keep evidence already used by a visit or an explicit correction response.
            ->whereNotExists(fn (QueryBuilder $query) => $query->selectRaw('1')->from('dossier_activities')
                ->whereColumn('dossier_activities.dossier_id', 'dossier_documents.dossier_id')
                ->where(fn (QueryBuilder $references) => $references
                    ->whereColumn('changed_fields->visit_document_id', 'dossier_documents.id')
                    ->orWhereColumn('changed_fields->response_document_id', 'dossier_documents.id')));
    }

    public function createDossier(User $user): bool
    {
        return $this->allows($user, 'create_dossiers') && $user->externalClient->kind === 'client'
            && in_array('pending', $this->categoryKeys($user), true);
    }

    public function addComment(User $user, Dossier $dossier): bool
    {
        return $this->viewDossier($user, $dossier) && $this->allows($user, 'add_comments');
    }

    public function dossiers(User $user): Builder
    {
        abort_unless($this->active($user) && ! $user->must_change_password, 403);

        return $this->categories->restrict(Dossier::query(), $this->categoryKeys($user))->where(function ($query) use ($user): void {
            if ($user->externalClient->kind === 'client') {
                $query->where('client_id', $user->external_client_id)
                    ->orWhere(fn ($legacy) => $legacy->whereNull('client_id')->where('delegataire_id', $user->external_client_id))
                    ->orWhereHas('operations.lotAppointments', fn (Builder $rows) => app(LotClientTracking::class)->visibleRows($rows, $user->external_client_id));
            } else {
                $query->where('delegataire_id', $user->external_client_id);
            }
        });
    }

    public function viewDossier(User $user, Dossier $dossier): bool
    {
        return ! $dossier->trashed() && $this->active($user) && ! $user->must_change_password
            && $this->dossiers($user)->whereKey($dossier->id)->exists();
    }

    public function dossierServices(User $user): Builder
    {
        return Service::query()->whereIn('services.id', DossierOperation::query()->select('service_id')
            ->whereIn('dossier_id', $this->dossiers($user)->select('dossiers.id')));
    }

    public function dossierCompanies(User $user): Builder
    {
        return ExternalDelegataire::query()->whereIn('external_delegataires.id',
            $this->dossiers($user)->whereNotNull('dossiers.client_id')->select('dossiers.client_id'));
    }

    public function categoryKeys(User $user): array
    {
        return $this->categories->effective($user->externalClient);
    }

    public function lotRows(Builder $rows, User $user): Builder
    {
        if ($user->externalClient->kind === 'client') {
            $rows->where(fn ($query) => $query
                ->whereHas('lot', fn ($lot) => $lot->where('delegataire_id', $user->external_client_id))
                ->orWhere(fn (Builder $tracked) => app(LotClientTracking::class)->visibleRows($tracked, $user->external_client_id)));
        }
        $allowed = $this->categoryKeys($user);
        if ($allowed === []) {
            return $rows->whereRaw('1 = 0');
        }
        $visible = $this->categories->restrict(Dossier::query(), $allowed)->select('dossiers.id');
        $rows->where(fn (Builder $query) => $query->whereNull('lot_appointments.source')
            ->orWhere('lot_appointments.source', '!=', LotAppointment::SOURCE_CRM_LINK)
            ->orWhereHas('crmOperation.dossier', fn (Builder $dossier) => $dossier->whereNull('dossiers.deleted_at')
                ->where('dossiers.delegataire_id', $user->external_client_id)));
        $forbiddenOperations = DossierOperation::query()->whereNotIn('dossier_id', $visible)->select('id');
        // Query the appointment table directly to include cancelled/soft-deleted appointments.
        $forbiddenAppointments = DB::table('appointments')
            ->whereIn('dossier_operation_id', $forbiddenOperations)->select('id');
        $rows->where(fn ($query) => $query->whereNull('lot_appointments.dossier_operation_id')
            ->orWhereNotIn('lot_appointments.dossier_operation_id', $forbiddenOperations));
        $rows->where(fn ($query) => $query->whereNull('appointment_id')->orWhereNotIn('appointment_id', $forbiddenAppointments));
        if (! in_array('unknown', $allowed, true)) {
            $visibleOperations = DossierOperation::query()->whereIn('dossier_id', $visible)->select('id');
            $rows->where(fn (Builder $query) => $query->whereIn('appointment_id', DB::table('appointments')
                ->whereIn('dossier_operation_id', $visibleOperations)->select('id'))
                ->orWhere(fn (Builder $linked) => $linked->where('lot_appointments.source', LotAppointment::SOURCE_CRM_LINK)
                    ->whereIn('lot_appointments.dossier_operation_id', $visibleOperations)));
        }

        return $rows;
    }

    public function lots(User $user): Builder
    {
        abort_unless($this->allows($user, 'lots'), 403);

        return Lot::query()->where(fn ($query) => $query->where('delegataire_id', $user->external_client_id)
            ->when($user->externalClient->kind === 'client', fn ($query) => $query
                ->orWhereHas('appointments', fn (Builder $rows) => $this->lotRows($rows, $user))));
    }

    public function comments(User $user, Dossier $dossier): Builder
    {
        abort_unless($this->viewDossier($user, $dossier) && $this->allows($user, 'comments'), 403);

        return $dossier->comments()->getQuery()->where(function ($query) use ($user): void {
            $query->where($this->audienceColumn($user), true);
            // Cofrac clients saw public comments; delegataires had no comment section.
            if ($user->externalClient->kind === 'client') {
                $query->orWhere(fn ($query) => $this->whereLegacyFlag($query->where('kind', 'legacy_comment')
                    ->whereNull('visibility_reviewed_at'), 'changed_fields->is_private', false));
            }
        });
    }

    public function commentVisibleToClient(DossierActivity $comment, string $kind = 'client'): bool
    {
        return $comment->hidden_at === null && (($kind === 'delegataire' ? $comment->delegataire_visible : $comment->client_visible) || ($kind === 'client' && $comment->kind === 'legacy_comment'
            && $comment->visibility_reviewed_at === null
            && in_array($comment->changed_fields['is_private'] ?? null, [false, 0, '0'], true)));
    }

    public function audienceColumn(User $user): string
    {
        return $user->externalClient?->kind === 'delegataire' ? 'delegataire_visible' : 'client_visible';
    }

    public function legacyDocumentVisibility(array $payload, ?bool $override = null, ?bool $delegataireOverride = null): array
    {
        $public = $override ?? in_array($payload['is_private'] ?? null, [false, 0, '0'], true);

        return ['client_visible' => $public, 'delegataire_visible' => $public
            && ($delegataireOverride ?? ($override === true || in_array($payload['is_delegataire'] ?? null, [true, 1, '1'], true)))];
    }

    public function filterLegacyDocuments(QueryBuilder $query, User $user): QueryBuilder
    {
        abort_unless($this->allows($user, 'documents'), 403);

        $query->whereNull('hidden_at');
        if ($user->externalClient->kind === 'delegataire') {
            $query->where(function ($query): void {
                $query->where('delegataire_visible_override', true)
                    ->orWhere(function ($legacy): void {
                        $legacy->whereNull('delegataire_visible_override')->where(function ($fallback): void {
                            $fallback->where('client_visible_override', true)
                                ->orWhere(fn ($original) => $this->whereLegacyFlag($original->whereNull('client_visible_override'), 'payload->is_delegataire', true));
                        });
                    });
            });
        }

        return $query->where(function ($query): void {
            $query->where('client_visible_override', true)
                ->orWhere(function ($query): void {
                    $this->whereLegacyFlag($query->whereNull('client_visible_override'), 'payload->is_private', false);
                });
        });
    }

    public function canReadLegacyDocument(User $user, array $payload, ?bool $override = null, ?bool $delegataireOverride = null): bool
    {
        if (! $this->allows($user, 'documents')) {
            return false;
        }

        // An explicit local decision overrides the archive; missing metadata stays private.
        $visibility = $this->legacyDocumentVisibility($payload, $override, $delegataireOverride);

        return $visibility[$user->externalClient->kind === 'client' ? 'client_visible' : 'delegataire_visible'];
    }

    public function manage(User $actor): void
    {
        abort_unless(config('crm.v2_enabled') && ! $actor->isExternal() && ! $actor->trashed()
            && ! $actor->must_change_password && ($actor->admin || $actor->role === 0), 403);
    }

    private function whereLegacyFlag(Builder|QueryBuilder $query, string $field, bool $value): Builder|QueryBuilder
    {
        // Historical exports contain booleans, integers and strings; match only these exact values.
        return $query->where(fn ($query) => $query->whereJsonContains($field, $value)
            ->orWhereJsonContains($field, (int) $value)->orWhereJsonContains($field, $value ? '1' : '0'));
    }
}
