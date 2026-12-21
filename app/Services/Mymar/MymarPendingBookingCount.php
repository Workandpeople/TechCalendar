<?php

declare(strict_types=1);

namespace App\Services\Mymar;

use App\Jobs\RefreshMymarBookingCount;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Aggregates only: sidebar rendering never reads MYMAR over the network. */
class MymarPendingBookingCount
{
    private const REFRESH_AFTER = 20;

    public function __construct(private MymarBookingReaderSettings $settings, private Factory $http) {}

    public function count(bool $cachedOnly = false): ?int
    {
        return $this->read($cachedOnly, false);
    }

    public function refresh(): void
    {
        $this->read(false, true);
    }

    private function read(bool $cachedOnly, bool $worker): ?int
    {
        $configuration = $this->settings->load();
        if ($configuration === null) {
            return 0;
        }
        $namespace = hash('sha256', $configuration['generation']);
        $epoch = Cache::get('mymar:pending:epoch:'.$namespace);
        $key = 'mymar:pending-count:v2:'.$namespace.':'.hash('sha256', is_string($epoch) ? $epoch : '');
        $cached = Cache::get($key);
        $count = $cached['count'] ?? null;
        if ($cachedOnly || ($cached['checked_at'] ?? 0) > now()->timestamp - self::REFRESH_AFTER) {
            return $count;
        }
        if (Cache::has($key.':unavailable')) {
            return null;
        }
        $async = in_array(config('queue.connections.'.config('queue.default').'.driver'), ['database', 'redis', 'sqs', 'beanstalkd'], true);
        if ($async && ! $worker) {
            RefreshMymarBookingCount::dispatch();

            return $count;
        }
        $lock = Cache::lock($key.':lock', 8);
        if (! $lock->get()) {
            return $count;
        }
        try {
            $cached = Cache::get($key);
            if (($cached['checked_at'] ?? 0) > now()->timestamp - self::REFRESH_AFTER) {
                return $cached['count'];
            }
            $count = (new MymarBookingClient($this->http, enabled: true, writesEnabled: false,
                port: $configuration['port'], token: $this->settings->token()))->pendingCount();
            Cache::put($key, ['count' => $count, 'checked_at' => now()->timestamp], $async ? 60 : 30);

            return $count;
        } catch (Throwable) {
            Cache::forget($key);
            Cache::put($key.':unavailable', true, 15);

            return null;
        } finally {
            try {
                $lock->release();
            } catch (Throwable) { /* The bounded lease still expires. */
            }
        }
    }
}
