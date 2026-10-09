<?php

namespace App\Jobs\Sports\Concerns;

use App\Integrations\Exceptions\IntegrationException;
use App\Integrations\Support\UpstreamRateGate;
use DateTimeInterface;
use Illuminate\Support\Facades\Cache;

trait RunsLightSportsSync
{
    /**
     * Real failures (not rate-limit or overlap releases) before giving up.
     */
    public int $maxExceptions = 2;

    /**
     * Rate-limit and overlap releases are waiting, not failing, so they must not
     * use up attempts: retry freely within this window instead of a $tries count.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(max(5, (int) config('services.sportsdb.sync.retry_window_minutes', 30)));
    }

    /**
     * Fail fast on upstream rate limits — never sleep in the worker.
     * Releases the job until the SportsDB window frees up (plus jitter so jobs
     * released together do not all wake into the same exhausted window).
     *
     * Pass the wave lock this job claimed so its retry can claim it again;
     * otherwise the retry finds its own lock and silently skips the wave.
     */
    protected function runOrReleaseOnRateLimit(callable $callback, ?string $claimedWave = null): bool
    {
        try {
            $callback();

            return true;
        } catch (IntegrationException $e) {
            if ($e->statusCode !== 429) {
                throw $e;
            }

            if ($claimedWave !== null) {
                $this->releaseSyncWave($claimedWave);
            }
            $this->release($this->rateLimitReleaseSeconds());

            return false;
        }
    }

    protected function rateLimitReleaseSeconds(): int
    {
        $wait = app(UpstreamRateGate::class)->availableIn('sportsdb');
        $base = $wait > 0
            ? $wait + 1
            : max(5, (int) config('services.sportsdb.sync.rate_limit_release_seconds', 45));

        return $base + random_int(0, 10);
    }

    /**
     * Prevent stacked fixture/day waves from overlapping on a small worker.
     */
    protected function claimSyncWave(string $key, int $ttlSeconds = 2700): bool
    {
        return Cache::add($key, 1, $ttlSeconds);
    }

    protected function releaseSyncWave(string $key): void
    {
        Cache::forget($key);
    }
}
