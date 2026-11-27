<?php

namespace App\Services\Mobile;

use App\Jobs\SendMarMobileNotification;
use App\Services\FirebaseCloudMessagingService;
use Illuminate\Support\Facades\Cache;

class MobileMarChanges
{
    public function __construct(private readonly FirebaseCloudMessagingService $firebase) {}

    public function queue(?array $previous, array $current): void
    {
        if (! $previous || ($previous['fingerprint'] ?? null) !== $current['fingerprint'] || ! $this->firebase->isConfigured()) {
            return;
        }
        $before = collect($previous['periods'])->keyBy('source_rdv_id');
        $after = collect($current['periods'])->keyBy('source_rdv_id');
        foreach ($before->keys()->merge($after->keys())->unique() as $id) {
            $old = $before[$id] ?? null;
            $new = $after[$id] ?? null;
            $fields = ['cofrac_user_id', 'starts_at_utc', 'ends_at_utc', 'visit_phase'];
            $oldState = $old ? array_map(fn ($field) => $old[$field], $fields) : null;
            $newState = $new ? array_map(fn ($field) => $new[$field], $fields) : null;
            if ($oldState === $newState || strtotime(($new ?? $old)['ends_at_utc']) <= now()->timestamp) {
                continue;
            }
            // A rolling cache window is not an appointment creation or cancellation.
            if ((! $old && ! $this->covers($previous, $new)) || (! $new && ! $this->covers($current, $old))) {
                continue;
            }
            $key = 'mobile.mar-change.'.hash('sha256', json_encode([$id, $oldState, $newState, $current['generated_at']], JSON_THROW_ON_ERROR));
            if (! Cache::add($key, true, 86400)) {
                continue;
            }
            try {
                foreach (array_unique(array_filter([$old['cofrac_user_id'] ?? null, $new['cofrac_user_id'] ?? null])) as $technician) {
                    SendMarMobileNotification::dispatch($technician, $id)->afterCommit();
                }
            } catch (\Throwable $error) {
                Cache::forget($key);
                throw $error;
            }
        }
    }

    private function covers(array $snapshot, array $period): bool
    {
        return strtotime($snapshot['window_start']) <= strtotime($period['starts_at_utc'])
            && strtotime($snapshot['window_end']) >= strtotime($period['ends_at_utc']);
    }
}
