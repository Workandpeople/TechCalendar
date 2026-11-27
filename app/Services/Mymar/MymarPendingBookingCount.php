<?php

declare(strict_types=1);

namespace App\Services\Mymar;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Aggregates only: sidebar rendering never reads MYMAR over the network. */
class MymarPendingBookingCount
{
    public function __construct(private MymarBookingReaderSettings $settings, private Factory $http) {}

    public function count(bool $cachedOnly = false): ?int
    {
        $configuration = $this->settings->load();
        if ($configuration === null) {
            return 0;
        }
        $namespace = hash('sha256', $configuration['generation']);
        $epoch = Cache::get('mymar:pending:epoch:'.$namespace);
        $key = 'mymar:pending-count:v1:'.$namespace.':'.hash('sha256', is_string($epoch) ? $epoch : '');
        $cached = Cache::get($key);
        if (is_int($cached) && $cached >= 0) {
            return $cached;
        }
        if ($cachedOnly || Cache::has($key.':unavailable')) {
            return null;
        }
        $lock = Cache::lock($key.':lock', 8);
        if (! $lock->get()) {
            return null;
        }
        try {
            $cached = Cache::get($key);
            if (is_int($cached) && $cached >= 0) {
                return $cached;
            }
            $count = (new MymarBookingClient($this->http, enabled: true, writesEnabled: false,
                port: $configuration['port'], token: $this->settings->token()))->pendingCount();
            Cache::put($key, $count, 30);

            return $count;
        } catch (Throwable) {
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
