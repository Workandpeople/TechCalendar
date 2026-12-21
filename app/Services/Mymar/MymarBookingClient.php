<?php

declare(strict_types=1);

namespace App\Services\Mymar;

use Illuminate\Http\Client\Factory;
use RuntimeException;
use Throwable;

/** Loopback client. Readers never gain write permission through this shared contract. */
final readonly class MymarBookingClient
{
    public function __construct(
        private Factory $http,
        private bool $enabled = false,
        private bool $writesEnabled = false,
        private int $port = 19847,
        #[\SensitiveParameter] private ?string $token = null,
    ) {}

    public function assertEnabled(bool $write = false): void
    {
        if (! $this->enabled || ($write && ! $this->writesEnabled)) {
            throw new RuntimeException('mymar.booking_disabled');
        }
        if ($this->port < 1024 || $this->port > 65535 || $this->port === 19846
            || ! is_string($this->token) || ! preg_match('/^[a-f0-9]{64}$/D', $this->token)
            || count(array_unique(str_split($this->token))) < 8) {
            throw new RuntimeException('mymar.invalid_booking_connection');
        }
    }

    public function submit(MymarBookingCommand $command): MymarBookingAttempt
    {
        $this->assertEnabled(write: true);

        return $this->request($command, true);
    }

    public function result(MymarBookingCommand $command): MymarBookingAttempt
    {
        $this->assertEnabled();

        return $this->request($command, false);
    }

    public function pending(int $after = 0, int $limit = 50): MymarPendingBookingPage
    {
        $this->assertEnabled();
        if ($after < 0 || $limit < 1 || $limit > 100) {
            throw new RuntimeException('mymar.invalid_booking_page');
        }
        try {
            [$status, $data] = $this->exchange('GET', '/v1/pending-bookings', ['after' => $after, 'limit' => $limit], 2097152);
            if ($status !== 200) {
                throw new RuntimeException('mymar.booking_pending_unavailable');
            }

            return MymarPendingBookingPage::fromArray($data, $after, $limit);
        } catch (Throwable) {
            throw new RuntimeException('mymar.booking_pending_unavailable');
        }
    }

    public function pendingCount(): int
    {
        $this->assertEnabled();
        [$status, $data] = $this->exchange('GET', '/v1/pending-bookings/count', [], 4096);
        if ($status !== 200 || count($data) !== 3 || ($data['format'] ?? null) !== 'cofrac.mymar-pending-booking-count'
            || ($data['version'] ?? null) !== 1 || ! is_int($data['count'] ?? null) || $data['count'] < 0
            || $data['count'] > 9_007_199_254_740_991) {
            throw new RuntimeException('mymar.invalid_pending_booking_count');
        }

        return $data['count'];
    }

    public function supportsOnSiteRebooking(): bool
    {
        $this->assertEnabled();
        try {
            [$status, $data] = $this->exchange('GET', '/v1/capabilities', [], 4096);

            return $status === 200 && ! array_diff(array_keys($data), ['format', 'version', 'on_site_rebook', 'incident_status_review'])
                && ($data['format'] ?? null) === 'cofrac.mymar-booking-capabilities'
                && ($data['version'] ?? null) === 1 && ($data['on_site_rebook'] ?? null) === true;
        } catch (Throwable) {
            return false;
        }
    }

    public function supportsIncidentStatusReview(): bool
    {
        $this->assertEnabled();
        try {
            [$status, $data] = $this->exchange('GET', '/v1/capabilities', [], 4096);

            return $status === 200 && ($data['format'] ?? null) === 'cofrac.mymar-booking-capabilities'
                && ($data['version'] ?? null) === 1 && ($data['incident_status_review'] ?? null) === true;
        } catch (Throwable) {
            return false;
        }
    }

    public function incidentContext(int $dossierId): array
    {
        $this->assertEnabled();
        if ($dossierId < 1) {
            throw new RuntimeException('mymar.invalid_booking_id');
        }
        try {
            [$status, $data] = $this->exchange('GET', '/v1/incident-dossiers/'.$dossierId, [], 16384);
            if ($status !== 200 || count($data) !== 6 || ($data['format'] ?? null) !== 'cofrac.mymar-incident-context'
                || ($data['version'] ?? null) !== 1 || ($data['dossier_id'] ?? null) !== $dossierId
                || ! is_int($data['status_id'] ?? null) || ! array_key_exists($data['status_id'], MymarBookingCommand::REVIEW_STATUSES)
                || ! is_string($data['expected_revision'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $data['expected_revision'])
                || ! is_array($data['statuses'] ?? null) || ! array_is_list($data['statuses'])
                || count($data['statuses']) < 1 || count($data['statuses']) > count(MymarBookingCommand::REVIEW_STATUSES)) {
                throw new RuntimeException;
            }
            $seen = [];
            foreach ($data['statuses'] as $row) {
                if (! is_array($row) || count($row) !== 2 || ! is_int($row['id'] ?? null)
                    || ($row['label'] ?? null) !== (MymarBookingCommand::REVIEW_STATUSES[$row['id']] ?? null) || isset($seen[$row['id']])) {
                    throw new RuntimeException;
                }
                $seen[$row['id']] = true;
            }

            return $data;
        } catch (Throwable) {
            throw new RuntimeException('mymar.incident_context_unavailable');
        }
    }

    public function calendarLabels(MymarReadWindow $window): array
    {
        $this->assertEnabled();
        try {
            [$status, $data] = $this->exchange('GET', '/v1/calendar-labels', $window->query(), 2097152);
            if ($status !== 200) {
                throw new RuntimeException('mymar.calendar_labels_unavailable');
            }

            return MymarCalendarLabels::validate($data, $window, new \DateTimeImmutable);
        } catch (Throwable) {
            throw new RuntimeException('mymar.calendar_labels_unavailable');
        }
    }

    public function scheduled(int $rdvId): array
    {
        $this->assertEnabled();
        if ($rdvId < 1) {
            throw new RuntimeException('mymar.invalid_booking_id');
        }
        try {
            [$status, $data] = $this->exchange('GET', '/v1/scheduled-bookings/'.$rdvId, [], 16384);
            if ($status !== 200 || count($data) !== (array_key_exists('email', $data) ? 11 : 10) || ($data['format'] ?? null) !== 'cofrac.mymar-scheduled-booking'
                || ($data['version'] ?? null) !== 1 || ($data['rdv_id'] ?? null) !== $rdvId) {
                throw new RuntimeException;
            }
            if (isset($data['email']) && (! is_string($data['email']) || ! filter_var($data['email'], FILTER_VALIDATE_EMAIL))) {
                throw new RuntimeException;
            }
            foreach (['customer' => 1024, 'address' => 4096] as $field => $limit) {
                if (! is_string($data[$field] ?? null) || strlen($data[$field]) > $limit || ! mb_check_encoding($data[$field], 'UTF-8')
                    || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $data[$field])) {
                    throw new RuntimeException;
                }
            }
            MymarBookingCommand::fromArray(['format' => 'cofrac.mymar-booking-command', 'version' => 1,
                'request_id' => '00000000-0000-4000-8000-000000000000', 'cofrac_actor_id' => 1, 'action' => 'reschedule',
                ...array_intersect_key($data, array_flip(['rdv_id', 'dossier_id', 'expected_revision', 'technician_id', 'starts_at', 'duration_minutes']))]);

            return $data;
        } catch (Throwable) {
            throw new RuntimeException('mymar.scheduled_booking_unavailable');
        }
    }

    private function request(MymarBookingCommand $command, bool $submit): MymarBookingAttempt
    {
        try {
            // Never retry a POST automatically: a timeout can happen after the source COMMIT.
            [$status, $data] = $this->exchange($submit ? 'POST' : 'GET', '/v1/booking-commands'.($submit ? '' : '/'.$command->payload['request_id']), $submit ? $command->payload : [], 8192);
            if ($status === 200) {
                return new MymarBookingAttempt('confirmed', result: $this->validateResult($data, $command));
            }
            $reason = $data['error'] ?? '';
            if (! is_string($reason) || ! preg_match('/^(?:invalid_)?booking_[a-z0-9_]{1,80}$/D', $reason)) {
                $reason = 'booking_gateway_unavailable';
            }
            if ($submit && $status >= 400 && $status < 500 && ($data['source_committed'] ?? null) === false
                && in_array($data['outcome'] ?? null, ['rejected', 'not_executed'], true)) {
                return new MymarBookingAttempt('rejected', $reason);
            }

            return new MymarBookingAttempt('uncertain', $reason);
        } catch (Throwable) {
            // Do not expose HTTP exceptions: they can carry the bearer token or request body.
            return new MymarBookingAttempt('uncertain', 'booking_gateway_unavailable');
        }
    }

    private function exchange(string $method, string $path, array $payload, int $maximumBytes): array
    {
        $stream = null;
        try {
            $request = $this->http->withToken($this->token)->acceptJson()->withoutRedirecting()
                ->connectTimeout(1)->timeout(5)->withOptions([
                    'proxy' => '', 'cookies' => false, 'stream' => true, 'read_timeout' => 2, 'decode_content' => false,
                    'progress' => static function (float $total, float $received) use ($maximumBytes): void {
                        if (max($total, $received) > $maximumBytes) {
                            throw new RuntimeException('mymar.booking_response_limit');
                        }
                    },
                ]);
            $url = 'http://127.0.0.1:'.$this->port.$path;
            $response = $method === 'POST' ? $request->post($url, $payload) : $request->get($url, $payload);
            $stream = $response->toPsrResponse()->getBody();
            if (strtolower(trim(explode(';', $response->header('Content-Type'))[0])) !== 'application/json'
                || ! in_array(strtolower($response->header('Content-Encoding')), ['', 'identity'], true)
                || (int) $response->header('Content-Length') > $maximumBytes) {
                throw new RuntimeException('mymar.invalid_booking_response');
            }
            $body = '';
            $deadline = hrtime(true) + 5_000_000_000;
            while (! $stream->eof()) {
                $chunk = $stream->read(min(4096, $maximumBytes + 1 - strlen($body)));
                $body .= $chunk;
                if (($chunk === '' && ! $stream->eof()) || strlen($body) > $maximumBytes || hrtime(true) > $deadline) {
                    throw new RuntimeException('mymar.invalid_booking_response');
                }
            }
            $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
            if (! is_array($data)) {
                throw new RuntimeException('mymar.invalid_booking_response');
            }

            return [$response->status(), $data];
        } finally {
            $stream?->close();
        }
    }

    private function validateResult(array $result, MymarBookingCommand $command): array
    {
        $payload = $command->payload;
        $fields = ['format', 'version', 'request_id', 'action', 'dossier_id', 'status_id', 'rdv_id', 'starts_at', 'duration_minutes', 'source_committed'];
        if (array_diff(array_keys($result), $fields) || array_diff($fields, array_keys($result))
            || $result['format'] !== 'cofrac.mymar-booking-result' || $result['version'] !== 1 || $result['source_committed'] !== true
            || $result['request_id'] !== $payload['request_id'] || $result['dossier_id'] !== $payload['dossier_id']
            || $result['action'] !== $payload['action'] || ! in_array($result['status_id'], match ($payload['action']) {
                'place' => [3, 16], 'reschedule' => [16], 'on_site_problem' => [15], 'on_site_rebook' => [14],
                'review_status' => [$payload['target_status_id']], default => [2, 15]
            }, true)) {
            throw new RuntimeException('mymar.invalid_booking_result');
        }
        if (in_array($payload['action'], ['place', 'reschedule'], true)) {
            if (! is_int($result['rdv_id']) || $result['rdv_id'] < 1
                || ($payload['action'] === 'reschedule' && $result['rdv_id'] === $payload['rdv_id'])
                || $result['duration_minutes'] !== $payload['duration_minutes']
                || MymarBookingCommand::instant($result['starts_at'])->format(DATE_ATOM) !== $payload['starts_at']) {
                throw new RuntimeException('mymar.invalid_booking_result');
            }
        } elseif ($result['rdv_id'] !== null || $result['starts_at'] !== null || $result['duration_minutes'] !== null) {
            throw new RuntimeException('mymar.invalid_booking_result');
        }

        return $result;
    }
}
