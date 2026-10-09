<?php

namespace App\Services\Push;

use App\Integrations\Fcm\FcmClient;
use App\Jobs\Push\SendPushJob;
use App\Models\Push\PushDevice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class PushService
{
    private const ANALYSIS_ROUTES = [
        'cellar_wine' => '/cellar/wines/%d',
        'beer_beer' => '/beer/beers/%d',
        'spirit_spirit' => '/spirits/%d',
    ];

    public function __construct(
        private readonly FcmClient $fcm,
    ) {}

    /**
     * Queue one push per registered device. `route` in data is a web path the
     * app resolves with the same router, so notifications deep-link for free.
     *
     * @param  array<string, string>  $data
     */
    public function toUser(int $userId, string $title, string $body, array $data = []): int
    {
        if (! $this->fcm->enabled()) {
            return 0;
        }

        $deviceIds = PushDevice::query()->where('user_id', $userId)->pluck('id');

        foreach ($deviceIds as $deviceId) {
            SendPushJob::dispatch((int) $deviceId, $title, $body, $data)
                ->onQueue((string) config('services.fcm.queue', 'default'));
        }

        return $deviceIds->count();
    }

    public function analysisFinished(Model $record, string $type): void
    {
        $route = isset(self::ANALYSIS_ROUTES[$type])
            ? sprintf(self::ANALYSIS_ROUTES[$type], (int) $record->getKey())
            : '/home';

        $name = Str::limit((string) ($record->getAttribute('name') ?? 'Your drink'), 60);

        $this->toUser(
            (int) $record->getAttribute('user_id'),
            "{$name} is analysed",
            'Its taste fingerprint is ready. Tap to rate it.',
            ['kind' => 'analysis.finished', 'type' => $type, 'id' => (string) $record->getKey(), 'route' => $route],
        );
    }
}
