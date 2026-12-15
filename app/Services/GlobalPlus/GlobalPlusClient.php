<?php

namespace App\Services\GlobalPlus;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class GlobalPlusClient
{
    private const TOKEN_CACHE_KEY = 'global_plus:bearer_token';

    private const TOKEN_LOCK_KEY = 'global_plus:auth_token_lock';

    private const REFERENCE_CACHE_TTL_MINUTES = 30;

    private const ERROR_BODY_MAX_LENGTH = 500;

    public function isConfigured(): bool
    {
        return filled(config('services.global_plus.api_url'))
            && filled(config('services.global_plus.api_key'))
            && (int) config('services.global_plus.bureau_id') > 0;
    }

    public function directoryScope(): string
    {
        return hash('sha256', rtrim((string) config('services.global_plus.api_url'), '/').'|'.(int) config('services.global_plus.bureau_id'));
    }

    private function scopedKey(string $key): string
    {
        return $key.':'.$this->directoryScope();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function installers(): array
    {
        return Cache::remember($this->scopedKey('global_plus:installers'), now()->addMinutes(self::REFERENCE_CACHE_TTL_MINUTES), function (): array {
            return collect($this->listPayload($this->get('Entreprise/Liste')))
                ->filter(fn (mixed $installer): bool => is_array($installer))
                ->map(fn (array $installer): ?array => $this->normalizeInstaller($installer))
                ->filter()
                ->values()
                ->all();
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function controllers(): array
    {
        return Cache::remember($this->scopedKey('global_plus:controllers'), now()->addMinutes(self::REFERENCE_CACHE_TTL_MINUTES), function (): array {
            return collect($this->listPayload($this->get('Auth/Controllers')))
                ->filter(fn (mixed $controller): bool => is_array($controller))
                ->map(fn (array $controller): ?array => $this->normalizeController($controller))
                ->filter()
                ->values()
                ->all();
        });
    }

    public function clients(): array
    {
        return Cache::remember($this->scopedKey('global_plus:clients'), now()->addMinutes(self::REFERENCE_CACHE_TTL_MINUTES), function (): array {
            return collect($this->listPayload($this->get('Client/Liste')))
                ->filter(fn ($client): bool => is_array($client) && (int) data_get($client, 'adresseClient.id') > 0)
                ->map(fn (array $client): array => [
                    'address_id' => (int) $client['adresseClient']['id'],
                    'label' => trim((string) ($client['adresseClient']['raisonSociale'] ?? '')) ?: trim(($client['adresseClient']['nom'] ?? '').' '.($client['adresseClient']['prenom'] ?? '')),
                    'address' => $client['adresseClient']['adresse'] ?? null,
                    'postal_code' => $client['adresseClient']['codePostal'] ?? null,
                    'city' => $client['adresseClient']['ville'] ?? null,
                    'payload' => $client['adresseClient'],
                ])->values()->all();
        });
    }

    public function demand(string $demandId): array
    {
        $payload = $this->get('Demande/'.rawurlencode($demandId));
        if (! is_array($payload) || (string) ($payload['id'] ?? '') !== $demandId) {
            throw new GlobalPlusApiException('Impossible de vérifier le dossier créé dans Global+.');
        }

        return $payload;
    }

    public function demandNumber(string $demandId, ?string $expectedInterventionId = null): ?string
    {
        try {
            $payload = $this->demand($demandId);
        } catch (GlobalPlusApiException|ConnectionException) {
            // This read is optional: its failure must not undo a successful creation.
            return null;
        }

        if ($expectedInterventionId !== null && ! collect($payload['interventions'] ?? [])->contains(
            fn ($item): bool => is_array($item)
                && (string) ($item['id'] ?? '') === $expectedInterventionId
                && (string) ($item['idDemande'] ?? '') === $demandId,
        )) {
            return null;
        }

        return GlobalPlusDossierReference::extract(['numero' => $payload['numero'] ?? null]);
    }

    public function intervention(string $interventionId): array
    {
        $payload = $this->get('Intervention/'.rawurlencode($interventionId));
        if (! is_array($payload) || (string) ($payload['id'] ?? '') !== $interventionId) {
            throw new GlobalPlusApiException('Impossible de vérifier l’affectation du technicien dans Global+.');
        }

        return $payload;
    }

    public function demandInterventions(string $demandId): array
    {
        if (! ctype_digit($demandId) || (int) $demandId <= 0) {
            throw new GlobalPlusApiException('Identifiant de dossier Global+ invalide pour rechercher son intervention.');
        }

        $path = 'Intervention/ByDemande/'.rawurlencode($demandId);
        $payload = $this->get($path);
        if ($payload === null) {
            return [];
        }
        if (is_array($payload)) {
            if (array_is_list($payload)) {
                return $payload;
            }
            if (array_key_exists('id', $payload)) {
                return [$payload];
            }
            foreach (['items', 'data', 'results', 'value'] as $key) {
                if (isset($payload[$key]) && is_array($payload[$key])) {
                    if (array_is_list($payload[$key])) {
                        return $payload[$key];
                    }
                    if (array_key_exists('id', $payload[$key])) {
                        return [$payload[$key]];
                    }
                }
            }
        }

        throw new GlobalPlusApiException('Global+ a renvoyé un format de liste d’interventions inexploitable.', 200, 'GET', '/api/'.$path);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function activeFormVersions(): array
    {
        return Cache::remember($this->scopedKey('global_plus:active_form_versions'), now()->addMinutes(self::REFERENCE_CACHE_TTL_MINUTES), function (): array {
            return collect($this->listPayload($this->get('VersionFormulaire/GetVersionFormulaires/true')))
                ->filter(fn (mixed $version): bool => is_array($version))
                ->map(fn (array $version): ?array => $this->normalizeFormVersion($version))
                ->filter()
                ->values()
                ->all();
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function interventionTypes(?string $search = null, int $page = 1, int $pageSize = 100): array
    {
        $payload = $this->get('TypeIntervention/list', array_filter([
            'bureauId' => (int) config('services.global_plus.bureau_id'),
            'search' => $search,
            'page' => max(1, $page),
            'pageSize' => max(1, min(100, $pageSize)),
        ], fn (mixed $value): bool => $value !== null && $value !== ''));

        return collect($this->listPayload($payload))
            ->filter(fn (mixed $type): bool => is_array($type))
            ->values()
            ->all();
    }

    public function createDemand(array $payload): string
    {
        return $this->createDemandReceipt($payload)['id'];
    }

    public function createDemandReceipt(array $payload): array
    {
        $responsePayload = $this->post('Demande', $payload);
        $demandId = $this->extractId($responsePayload);

        if ($demandId === null) {
            throw new GlobalPlusApiException('Global+ a créé le dossier, mais la réponse ne contient pas d’identifiant exploitable.');
        }

        return ['id' => $demandId, 'reference' => GlobalPlusDossierReference::extract($responsePayload)];
    }

    /**
     * @param  array<int, array{fileName:string,fileContent:string,category:string}>  $files
     */
    public function replaceDemandFiles(string $demandId, array $files): mixed
    {
        if (trim($demandId) === '') {
            throw new GlobalPlusApiException('Identifiant de dossier Global+ absent pour synchroniser les documents.');
        }

        return $this->put('Demande/changeDemandFiles/'.$demandId, array_values($files), true);
    }

    /**
     * @param  array<int, array{op:string,path:string,value:mixed}>  $operations
     */
    public function patchIntervention(string $interventionId, array $operations): mixed
    {
        if (trim($interventionId) === '') {
            throw new GlobalPlusApiException('Identifiant d’intervention Global+ absent pour modifier le RDV.');
        }

        return $this->patch('Intervention/Patch/'.$interventionId, array_values($operations));
    }

    public function forgetToken(): void
    {
        Cache::forget($this->scopedKey(self::TOKEN_CACHE_KEY));
    }

    private function get(string $path, array $query = []): mixed
    {
        return $this->request('GET', $path, $query);
    }

    private function post(string $path, array $payload = [], bool $upload = false): mixed
    {
        return $this->request('POST', $path, $payload, $upload);
    }

    private function put(string $path, array $payload = [], bool $upload = false): mixed
    {
        return $this->request('PUT', $path, $payload, $upload);
    }

    private function patch(string $path, array $payload = []): mixed
    {
        return $this->request('PATCH', $path, $payload);
    }

    private function request(string $method, string $path, array $payload = [], bool $upload = false, bool $retried = false): mixed
    {
        $this->ensureConfigured();

        $context = [
            'api_host' => parse_url($this->endpoint($path), PHP_URL_HOST),
            'http_method' => $method,
            'api_path' => '/api/'.ltrim($path, '/'),
        ];
        if (str_starts_with($path, 'Intervention/ByDemande/')) {
            $context['demand_id'] = (int) basename($path);
        }
        $startedAt = hrtime(true);
        try {
            $response = $this->baseRequest($upload)
                ->withToken($this->bearerToken())
                ->when($method === 'PATCH', fn (PendingRequest $request) => $request->contentType('application/json-patch+json'))
                ->send($method, $this->endpoint($path), $method === 'GET'
                    ? ['query' => $payload]
                    : ['json' => $payload]);
        } catch (ConnectionException $exception) {
            Log::channel('global_plus')->warning('Global+ HTTP : connexion interrompue.', $context + ['elapsed_ms' => (int) ((hrtime(true) - $startedAt) / 1000000)]);
            throw $exception;
        }
        // Never log request/response bodies: they contain addresses, tokens and documents.
        Log::channel('global_plus')->log($response->failed() ? 'warning' : 'info', 'Global+ HTTP : réponse reçue.', $context + [
            'http_status' => $response->status(),
            'elapsed_ms' => (int) ((hrtime(true) - $startedAt) / 1000000),
            'response_type' => get_debug_type($response->json()),
        ]);

        if ($response->status() === 401 && ! $retried) {
            $this->forgetToken();

            return $this->request($method, $path, $payload, $upload, true);
        }

        if ($method === 'POST' && $path === 'Demande' && in_array($response->status(), [400, 422], true)) {
            $apiPath = '/api/'.$path;

            throw new GlobalPlusApiException(
                $this->demandValidationError($response).' ('.$method.' '.$apiPath.')',
                $response->status(),
                $method,
                $apiPath,
            );
        }

        try {
            return $this->decodedResponse($response, 'Appel Global+ refusé.');
        } catch (GlobalPlusApiException $exception) {
            $apiPath = '/api/'.ltrim($path, '/');
            $message = $response->status() === 403
                ? sprintf('Global+ refuse l’accès à %s %s (HTTP 403). Faire vérifier les droits de la clé API sur cette route par Global+.', $method, $apiPath)
                : $exception->getMessage().' ('.$method.' '.$apiPath.')';

            throw new GlobalPlusApiException($message, $response->status(), $method, $apiPath);
        }
    }

    private function bearerToken(): string
    {
        $cachedToken = Cache::get($this->scopedKey(self::TOKEN_CACHE_KEY));

        if (is_string($cachedToken) && trim($cachedToken) !== '') {
            return $cachedToken;
        }

        try {
            $lock = Cache::lock($this->scopedKey(self::TOKEN_LOCK_KEY), 15);
        } catch (Throwable) {
            // Some cache drivers used in tests/local environments do not support locks reliably.
            return $this->authenticate();
        }

        try {
            return $lock->block(10, function (): string {
                $cachedToken = Cache::get($this->scopedKey(self::TOKEN_CACHE_KEY));

                if (is_string($cachedToken) && trim($cachedToken) !== '') {
                    return $cachedToken;
                }

                return $this->authenticate();
            });
        } catch (LockTimeoutException) {
            $cachedToken = Cache::get($this->scopedKey(self::TOKEN_CACHE_KEY));

            if (is_string($cachedToken) && trim($cachedToken) !== '') {
                return $cachedToken;
            }

            throw new GlobalPlusApiException('Authentification Global+ déjà en cours. Réessaie dans quelques secondes.');
        }
    }

    private function authenticate(): string
    {
        $this->ensureConfigured();

        $response = $this->baseRequest()
            ->post($this->endpoint('Auth/token'), [
                'apiKey' => (string) config('services.global_plus.api_key'),
            ]);

        $payload = $this->decodedResponse($response, 'Authentification Global+ impossible.');
        $token = is_array($payload) ? trim((string) ($payload['token'] ?? '')) : '';

        if ($token === '') {
            throw new GlobalPlusApiException('Global+ n’a pas renvoyé de token Bearer exploitable.');
        }

        Cache::put($this->scopedKey(self::TOKEN_CACHE_KEY), $token, now()->addDays(6));

        return $token;
    }

    private function baseRequest(bool $upload = false): PendingRequest
    {
        return Http::acceptJson()
            ->asJson()
            ->timeout((int) config($upload ? 'services.global_plus.upload_timeout' : 'services.global_plus.timeout', 45))
            ->connectTimeout((int) config('services.global_plus.connect_timeout', 5));
    }

    private function ensureConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw new GlobalPlusApiException('API Global+ non configurée. Renseigne GLOBAL_PLUS_API_URL, GLOBAL_PLUS_API_KEY et GLOBAL_PLUS_BUREAU_ID.');
        }
    }

    private function endpoint(string $path): string
    {
        return rtrim((string) config('services.global_plus.api_url'), '/').'/api/'.ltrim($path, '/');
    }

    private function decodedResponse(Response $response, string $fallback): mixed
    {
        if ($response->failed()) {
            throw new GlobalPlusApiException($this->responseError($response, $fallback), $response->status());
        }

        $json = $response->json();

        if ($json !== null) {
            return $json;
        }

        $body = trim((string) $response->body());

        return $body !== '' ? trim($body, '"') : null;
    }

    private function responseError(Response $response, string $fallback): string
    {
        $payload = $response->json();

        if (is_array($payload)) {
            foreach (['message', 'Message', 'title', 'error'] as $key) {
                if (isset($payload[$key]) && is_string($payload[$key]) && trim($payload[$key]) !== '') {
                    return trim($payload[$key]);
                }
            }

            if (isset($payload['errors']) && is_array($payload['errors'])) {
                $firstError = collect($payload['errors'])->flatten()->first();

                if (is_string($firstError) && trim($firstError) !== '') {
                    return trim($firstError);
                }
            }
        }

        $body = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $response->body())));

        if ($body !== '') {
            return sprintf('%s Global+ a renvoyé HTTP %d: %s', $fallback, $response->status(), Str::limit($body, self::ERROR_BODY_MAX_LENGTH));
        }

        return sprintf('%s Global+ a renvoyé HTTP %d sans détail exploitable.', $fallback, $response->status());
    }

    private function demandValidationError(Response $response): string
    {
        $summary = sprintf('Demande refusée par Global+ (HTTP %d)', $response->status());
        $errors = $response->json('errors');
        $details = [];

        foreach (is_array($errors) ? $errors : [] as $field => $messages) {
            // Only keep ModelState paths, never the submitted values or raw upstream messages.
            if (! is_string($field) || strlen($field) > 100
                || ! preg_match('/\A(?:\$|(?:\$\.)?[a-z_][a-z_0-9]*(?:\[\d{1,5}\]|\.[a-z_][a-z_0-9]*)*)?\z/i', $field)) {
                continue;
            }

            $field = in_array($field, ['', '$'], true) ? 'Demande' : Str::after($field, '$.');
            $reasons = [];
            foreach (is_array($messages) ? $messages : [$messages] as $message) {
                if (is_string($message) && trim($message) !== '') {
                    $reasons[] = $this->demandValidationReason($message);
                }
            }

            if ($reasons !== []) {
                $details[] = $field.' : '.implode(', ', array_unique($reasons));
            }
        }

        return $summary.($details === []
            ? '. Global+ ne précise pas le champ refusé.'
            : ' : '.Str::limit(implode(' ; ', $details), 400));
    }

    private function demandValidationReason(string $message): string
    {
        $message = Str::lower(Str::ascii($message));

        return match (true) {
            preg_match('/\b(?:maximum length of\s+|(?:at most|au maximum)\s+(?=\d{1,4}\s+(?:characters|caracteres)))(\d{1,4})\b/', $message, $length) === 1 => 'maximum '.$length[1].' caractères',
            preg_match('/\b(?:minimum length of\s+|(?:at least|au moins)\s+(?=\d{1,4}\s+(?:characters|caracteres)))(\d{1,4})\b/', $message, $length) === 1 => 'minimum '.$length[1].' caractères',
            preg_match('/\b(?:is required|must not be (?:empty|null)|obligatoire|requis(?:e)?)\b/', $message) === 1 => 'champ obligatoire',
            preg_match('/\b(?:could not be converted|cannot be converted|type incompatible|conversion impossible)\b/', $message) === 1 => 'type de valeur incompatible',
            preg_match('/\b(?:already exists|already in use|existe deja|deja utilise(?:e)?)\b/', $message) === 1 => 'valeur déjà utilisée',
            preg_match('/\b(?:not found|does not exist|introuvable|inexistant(?:e)?)\b/', $message) === 1 => 'référence introuvable',
            preg_match('/\b(?:too long|trop long(?:ue)?)\b/', $message) === 1 => 'valeur trop longue',
            preg_match('/\b(?:too short|trop court(?:e)?)\b/', $message) === 1 => 'valeur trop courte',
            preg_match('/\b(?:email address|e-mail address|adresse e-?mail)\b/', $message) === 1 => 'adresse e-mail invalide',
            preg_match('/\b(?:format|regular expression|pattern)\b/', $message) === 1 => 'format non accepté',
            preg_match('/\b(?:out of range|must be between|doit etre compris(?:e)? entre)\b/', $message) === 1 => 'valeur hors limites',
            default => 'valeur refusée (motif non reconnu)',
        };
    }

    /**
     * @return array<int, mixed>
     */
    private function listPayload(mixed $payload): array
    {
        if (! is_array($payload)) {
            return [];
        }

        if (array_is_list($payload)) {
            return $payload;
        }

        foreach (['items', 'data', 'results', 'value'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                return $payload[$key];
            }
        }

        return [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizeInstaller(array $installer): ?array
    {
        $address = is_array($installer['adresseEntreprise'] ?? null) ? $installer['adresseEntreprise'] : [];
        $addressId = $address['id'] ?? null;
        $label = trim((string) ($address['raisonSociale'] ?? $installer['raisonSociale'] ?? ''));

        if ($addressId === null || $label === '') {
            return null;
        }

        return [
            'id' => (string) ($installer['idEntreprise'] ?? $addressId),
            'address_id' => (int) $addressId,
            'label' => $label,
            'name' => $label,
            'siren' => trim((string) ($address['siren'] ?? '')) ?: null,
            'phone' => trim((string) ($address['phone'] ?? '')) ?: null,
            'address' => trim((string) ($address['adresse'] ?? '')) ?: null,
            'postal_code' => trim((string) ($address['codePostal'] ?? '')) ?: null,
            'city' => trim((string) ($address['ville'] ?? '')) ?: null,
            'blocked' => (bool) ($installer['blocageActif'] ?? false),
            'payload' => $installer,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizeController(array $controller): ?array
    {
        $id = $controller['id'] ?? null;
        $email = trim((string) ($controller['email'] ?? ''));
        $name = trim(implode(' ', array_filter([
            trim((string) ($controller['prenom'] ?? '')),
            trim((string) ($controller['nom'] ?? '')),
        ])));

        if ($id === null || $email === '') {
            return null;
        }

        return [
            'id' => (int) $id,
            'email' => Str::lower($email),
            'name' => $name !== '' ? $name : $email,
            'active' => (bool) ($controller['etat'] ?? true),
            'payload' => $controller,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizeFormVersion(array $version): ?array
    {
        $versionFormulaireId = (int) ($version['versionFormulaireId'] ?? 0);

        if ($versionFormulaireId <= 0) {
            return null;
        }

        $label = trim((string) ($version['libelle'] ?? $version['codeRapport'] ?? ''));
        $code = trim((string) ($version['codeRapport'] ?? $version['code'] ?? ''));

        if ($label === '' && $code === '') {
            return null;
        }

        return [
            'version_formulaire_id' => $versionFormulaireId,
            'type_intervention_id' => (int) ($version['idTypeIntervention'] ?? $version['id'] ?? 0),
            'label' => $label !== '' ? $label : $code,
            'code' => $code !== '' ? $code : $label,
            'planning_enabled' => (bool) ($version['enablePlanning'] ?? true),
            'payload' => $version,
        ];
    }

    private function extractId(mixed $payload): ?string
    {
        if (is_scalar($payload)) {
            $id = trim((string) $payload);

            return $id !== '' ? $id : null;
        }

        if (! is_array($payload)) {
            return null;
        }

        foreach (['id', 'demandId', 'demandeId', 'dossierId', 'data.id', 'data'] as $path) {
            $value = data_get($payload, $path);

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }
}
