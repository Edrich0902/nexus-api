<?php

namespace App\Jobs\Push;

use App\Integrations\Fcm\FcmClient;
use App\Models\Push\PushDevice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendPushJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    /**
     * @param  array<string, string>  $data
     */
    public function __construct(
        public int $deviceId,
        public string $title,
        public string $body,
        public array $data = [],
    ) {}

    public function handle(FcmClient $fcm): void
    {
        $device = PushDevice::query()->find($this->deviceId);
        if ($device === null) {
            return;
        }

        $result = $fcm->send($device->push_token, $this->title, $this->body, $this->data);

        if ($result === FcmClient::RESULT_INVALID_TOKEN) {
            $device->delete();
        }
    }
}
