<?php

namespace App\Jobs\Digest;

use App\Models\User;
use App\Services\Digest\WeeklyDigestService;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

class GenerateWeeklyDigestJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 120;

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('digest-weekly-generate'))
                ->dontRelease()
                ->expireAfter($this->timeout + 30),
        ];
    }

    public function handle(WeeklyDigestService $service): void
    {
        $weekDate = CarbonImmutable::now()->subDay()->startOfWeek(CarbonImmutable::MONDAY);

        User::query()->select(['id'])->chunkById(50, function ($users) use ($service, $weekDate): void {
            foreach ($users as $user) {
                $service->forWeek($user, $weekDate, refresh: true);
            }
        });
    }
}
