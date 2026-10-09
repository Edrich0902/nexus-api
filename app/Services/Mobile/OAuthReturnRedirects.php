<?php

namespace App\Services\Mobile;

use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Lets the native app start an OAuth connect flow and get bounced back to
 * its own URL scheme instead of the web frontend. The return URL is pinned
 * to the OAuth state server-side, so the callback can't be redirected anywhere
 * the client didn't ask for at connect time.
 */
class OAuthReturnRedirects
{
    private const TTL_MINUTES = 15;

    public function validate(?string $returnTo): ?string
    {
        if ($returnTo === null || trim($returnTo) === '') {
            return null;
        }

        $returnTo = trim($returnTo);
        foreach ((array) config('services.mobile.oauth_return_allowlist', []) as $prefix) {
            $prefix = rtrim((string) $prefix, '/');
            if ($prefix !== '' && ($returnTo === $prefix || str_starts_with($returnTo, $prefix.'/'))) {
                return $returnTo;
            }
        }

        throw ValidationException::withMessages([
            'return_to' => ['This return URL is not allowed.'],
        ]);
    }

    public function remember(string $authorizationUrl, ?string $returnTo): void
    {
        if ($returnTo === null) {
            return;
        }

        parse_str((string) parse_url($authorizationUrl, PHP_URL_QUERY), $query);
        $state = $query['state'] ?? null;

        if (is_string($state) && $state !== '') {
            Cache::put($this->key($state), $returnTo, now()->addMinutes(self::TTL_MINUTES));
        }
    }

    /**
     * Not consumed on read: the callback may resolve it on both the success
     * and the failure path, and OAuth states are single-use anyway.
     */
    public function resolve(?string $state): ?string
    {
        if ($state === null || $state === '') {
            return null;
        }

        $value = Cache::get($this->key($state));

        return is_string($value) ? $value : null;
    }

    private function key(string $state): string
    {
        return 'oauth-return:'.hash('sha256', $state);
    }
}
