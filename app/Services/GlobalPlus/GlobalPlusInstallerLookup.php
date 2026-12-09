<?php

namespace App\Services\GlobalPlus;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class GlobalPlusInstallerLookup
{
    public const DIRECTORY_URL = 'https://recherche-entreprises.api.gouv.fr/search';

    public function __construct(private GlobalPlusClient $client) {}

    public function find(string $siren): array
    {
        $matches = collect($this->client->isConfigured() ? $this->client->installers() : [])
            ->filter(fn (array $installer): bool => preg_replace('/\s+/u', '', (string) $installer['siren']) === $siren)
            ->unique('address_id')->values();
        if ($matches->isNotEmpty()) {
            $available = $matches->where('blocked', false);
            if ($available->count() !== 1) {
                return ['status' => $available->isEmpty() ? 'blocked' : 'multiple'];
            }

            return ['status' => 'catalogue', 'address_id' => $available->first()['address_id']];
        }

        return Cache::remember('global_plus:installer_public:'.$siren, now()->addHour(), fn () => $this->publicCompany($siren));
    }

    private function publicCompany(string $siren): array
    {
        try {
            $response = Http::acceptJson()->withUserAgent('TechCalendar (recherche SIREN installateur)')
                ->withoutRedirecting()->connectTimeout(2)->timeout(5)->get(self::DIRECTORY_URL, ['q' => $siren]);
        } catch (ConnectionException) {
            throw new RuntimeException('Annuaire des Entreprises indisponible. Vous pouvez saisir les coordonnées à la main.');
        }
        if (! $response->ok()) {
            throw new RuntimeException('Annuaire des Entreprises temporairement indisponible. Vous pouvez saisir les coordonnées à la main.');
        }
        $results = $response->json('results');
        if (! is_array($results) || ! array_is_list($results)) {
            throw new RuntimeException('Réponse de l’Annuaire illisible. Vous pouvez saisir les coordonnées à la main.');
        }
        $company = collect($results)->first(fn ($item) => is_array($item) && ($item['siren'] ?? null) === $siren);
        $name = self::publicText($company['nom_raison_sociale'] ?? null, 255)
            ?? self::publicText($company['nom_complet'] ?? null, 255);
        if (! $company || ($company['statut_diffusion'] ?? null) === 'P' || $name === null) {
            return ['status' => 'not_found'];
        }
        if (($company['etat_administratif'] ?? null) === 'C') {
            return ['status' => 'closed'];
        }

        $headOffice = is_array($company['siege'] ?? null) ? $company['siege'] : [];
        $postal = self::publicText($headOffice['code_postal'] ?? null, 20);
        $city = self::publicText($headOffice['libelle_commune'] ?? null, 120);
        $address = self::publicText($headOffice['adresse'] ?? null, 255);
        if ($address && $postal && $city) {
            $address = preg_replace('/\s+'.preg_quote($postal, '/').'\s+'.preg_quote($city, '/').'\z/iu', '', $address);
        }

        return ['status' => 'public', 'installer' => [
            'name' => $name, 'address' => $address, 'postal_code' => $postal, 'city' => $city, 'phone' => null,
        ]];
    }

    private static function publicText(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value) || trim($value) === '' || preg_match('/\[(?:ND|PROTÉGÉ)\]|[\x00-\x1F\x7F]/u', $value)) {
            return null;
        }

        return mb_substr(trim($value), 0, $maxLength);
    }
}
