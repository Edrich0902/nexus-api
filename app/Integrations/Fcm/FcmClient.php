<?php

namespace App\Integrations\Fcm;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Minimal Firebase Cloud Messaging HTTP v1 client. Authenticates with a
 * service account (JWT bearer grant) and caches the OAuth token.
 */
class FcmClient
{
    public const RESULT_SENT = 'sent';

    public const RESULT_INVALID_TOKEN = 'invalid_token';

    public const RESULT_FAILED = 'failed';

    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function enabled(): bool
    {
        return $this->projectId() !== null && $this->credentials() !== null;
    }

    /**
     * @param  array<string, string>  $data
     */
    public function send(string $pushToken, string $title, string $body, array $data = []): string
    {
        if (! $this->enabled()) {
            return self::RESULT_FAILED;
        }

        $response = Http::withToken($this->accessToken())
            ->timeout(10)
            ->post("https://fcm.googleapis.com/v1/projects/{$this->projectId()}/messages:send", [
                'message' => [
                    'token' => $pushToken,
                    'notification' => ['title' => $title, 'body' => $body],
                    'data' => array_map('strval', $data),
                    'android' => ['priority' => 'high'],
                    'apns' => ['payload' => ['aps' => ['sound' => 'default']]],
                ],
            ]);

        if ($response->successful()) {
            return self::RESULT_SENT;
        }

        $errorCode = collect($response->json('error.details', []))
            ->pluck('errorCode')
            ->filter()
            ->first();

        if ($response->status() === 404 || in_array($errorCode, ['UNREGISTERED', 'INVALID_ARGUMENT'], true)) {
            return self::RESULT_INVALID_TOKEN;
        }

        Log::warning('fcm.send_failed', ['status' => $response->status(), 'error' => $errorCode]);

        return self::RESULT_FAILED;
    }

    private function accessToken(): string
    {
        return Cache::remember('fcm:access_token', now()->addMinutes(50), function (): string {
            $credentials = $this->credentials() ?? throw new RuntimeException('FCM credentials missing.');
            $now = time();

            $jwt = $this->signJwt([
                'iss' => $credentials['client_email'],
                'scope' => self::SCOPE,
                'aud' => $credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token',
                'iat' => $now,
                'exp' => $now + 3600,
            ], (string) $credentials['private_key']);

            $response = Http::asForm()
                ->timeout(10)
                ->post($credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token', [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt,
                ])
                ->throw();

            return (string) $response->json('access_token');
        });
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function signJwt(array $claims, string $privateKey): string
    {
        $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');

        $segments = [
            $encode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            $encode((string) json_encode($claims)),
        ];

        $signature = '';
        if (! openssl_sign(implode('.', $segments), $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Unable to sign FCM assertion.');
        }

        $segments[] = $encode($signature);

        return implode('.', $segments);
    }

    private function projectId(): ?string
    {
        $id = config('services.fcm.project_id') ?: ($this->credentials()['project_id'] ?? null);

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Accepts a path to the service account JSON, or the JSON itself (optionally base64).
     *
     * @return array<string, mixed>|null
     */
    private function credentials(): ?array
    {
        $raw = config('services.fcm.credentials');
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $raw = trim($raw);
        if (! str_starts_with($raw, '{')) {
            if (is_file($raw)) {
                $raw = (string) file_get_contents($raw);
            } else {
                $decoded = base64_decode($raw, true);
                $raw = $decoded === false ? $raw : $decoded;
            }
        }

        $json = json_decode($raw, true);

        return is_array($json) && isset($json['client_email'], $json['private_key']) ? $json : null;
    }
}
