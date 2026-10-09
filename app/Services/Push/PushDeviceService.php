<?php

namespace App\Services\Push;

use App\Models\PersonalAccessToken;
use App\Models\Push\PushDevice;
use App\Models\User;
use Illuminate\Support\Collection;

class PushDeviceService
{
    /**
     * Tokens are unique per install: re-registering moves the token to the
     * current user and session (e.g. after signing in as someone else).
     *
     * @param  array{platform: string, push_token: string, device_name?: string|null, app_version?: string|null}  $data
     */
    public function register(User $user, array $data): PushDevice
    {
        $token = $user->currentAccessToken();

        return PushDevice::query()->updateOrCreate(
            ['push_token' => $data['push_token']],
            [
                'user_id' => $user->id,
                'personal_access_token_id' => $token instanceof PersonalAccessToken && $token->exists && $token->getKey() ? $token->getKey() : null,
                'platform' => $data['platform'],
                'device_name' => $data['device_name'] ?? null,
                'app_version' => $data['app_version'] ?? null,
                'last_seen_at' => now(),
            ],
        );
    }

    /**
     * @return Collection<int, PushDevice>
     */
    public function forUser(User $user): Collection
    {
        return PushDevice::query()
            ->where('user_id', $user->id)
            ->orderByDesc('last_seen_at')
            ->limit(50)
            ->get();
    }

    public function unregister(User $user, int $deviceId): void
    {
        $deleted = PushDevice::query()
            ->where('user_id', $user->id)
            ->whereKey($deviceId)
            ->delete();

        if ($deleted === 0) {
            abort(404, 'Device not found.');
        }
    }

    public function forget(string $pushToken): void
    {
        PushDevice::query()->where('push_token', $pushToken)->delete();
    }
}
