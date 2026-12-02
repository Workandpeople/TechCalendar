<?php

namespace App\Services\GlobalPlus;

use App\Models\ExternalDelegataire;
use App\Models\Service;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class GlobalPlusCatalogMappings
{
    public function __construct(private readonly GlobalPlusClient $client) {}

    public function choices(ExternalDelegataire|Service $record): array
    {
        $options = $this->options($record);

        return [
            'scope' => $this->client->directoryScope(),
            'mapping' => $this->view($record->global_plus_mapping, $options),
            'options' => $options,
        ];
    }

    public function save(ExternalDelegataire|Service $record, ?int $remoteId, ?string $scope): ?array
    {
        $mapping = null;
        if ($remoteId !== null) {
            if ($scope !== $this->client->directoryScope()) {
                throw ValidationException::withMessages(['remote_id' => 'Le référentiel Global+ a changé. Ferme et rouvre la section pour le recharger.']);
            }
            $option = collect($this->options($record))->firstWhere('id', $remoteId);
            if ($option === null) {
                throw ValidationException::withMessages(['remote_id' => 'Cette référence n’est pas disponible dans Global+.']);
            }
            $mapping = ['id' => $remoteId, 'label' => $option['label'], 'scope' => $scope];
        }

        $record->forceFill(['global_plus_mapping' => $mapping])->save();

        return $mapping === null ? null : ['id' => $mapping['id'], 'label' => $mapping['label'], 'available' => true];
    }

    public function mappedId(?array $mapping, array $references, string $key): ?int
    {
        if (($mapping['scope'] ?? null) !== $this->client->directoryScope()) {
            return null;
        }
        $id = (int) ($mapping['id'] ?? 0);

        return $id > 0 && collect($references)->contains(fn (array $reference): bool => (int) ($reference[$key] ?? 0) === $id)
            ? $id : null;
    }

    private function view(?array $mapping, array $options): ?array
    {
        if ($mapping === null) {
            return null;
        }

        return ['id' => $mapping['id'], 'label' => $mapping['label'], 'available' => $this->mappedId($mapping, $options, 'id') !== null];
    }

    private function options(ExternalDelegataire|Service $record): array
    {
        if (! $this->client->isConfigured()) {
            throw new GlobalPlusApiException('API Global+ non configurée.');
        }

        $organisation = $record instanceof ExternalDelegataire;
        $references = $organisation ? $this->client->clients() : $this->client->activeFormVersions();

        return collect($references)->map(function (array $reference) use ($organisation): array {
            $id = $organisation ? $reference['address_id'] : $reference['version_formulaire_id'];
            $detail = $organisation
                ? trim(implode(' ', array_filter([$reference['address'] ?? null, $reference['postal_code'] ?? null, $reference['city'] ?? null])))
                : ($reference['code'] ?? '');
            $label = Str::limit($reference['label'] ?: ($organisation ? 'Client' : 'Prestation'), 180, '');
            if ($detail !== '' && $detail !== $label) {
                $label .= ' · '.Str::limit($detail, 160, '');
            }

            return ['id' => $id, 'label' => $label.' (#'.$id.')'];
        })->unique('id')->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }
}
