<?php

namespace Unwahas\ErrorRedirect\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class FirebaseNotifier
{
    private const FCM_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
    private const SENT_COUNT_CACHE_KEY = 'error_redirect_firebase_sent_count';
    private const FAILED_COUNT_CACHE_KEY = 'error_redirect_firebase_failed_count';
    private const RECENT_MESSAGES_CACHE_KEY = 'error_redirect_firebase_recent_messages';

    public static function isEnabled(): bool
    {
        return (bool) config('error-redirect.firebase.enabled', false);
    }

    /**
     * Return a safe summary of the current Firebase configuration and send totals.
     *
     * @return array{
     *     enabled: bool,
     *     project_id: string|null,
     *     topic: string|null,
     *     has_credentials: bool,
     *     has_token: bool,
     *     total_sent: int,
     *     total_failed: int,
     *     recent_messages: list<array<string, mixed>>
     * }
     */
    public static function status(): array
    {
        $credentials = self::resolveCredentials();
        $projectId = config('error-redirect.firebase.project_id') ?: ($credentials['project_id'] ?? null);
        $topic = config('error-redirect.firebase.topic', 'error-logs');
        $token = config('error-redirect.firebase.token');

        return [
            'enabled' => self::isEnabled(),
            'project_id' => is_string($projectId) && $projectId !== '' ? $projectId : null,
            'topic' => is_string($topic) && trim($topic) !== '' ? trim($topic) : null,
            'has_credentials' => $credentials !== null,
            'has_token' => is_string($token) && trim($token) !== '',
            'total_sent' => self::getCounter(self::SENT_COUNT_CACHE_KEY),
            'total_failed' => self::getCounter(self::FAILED_COUNT_CACHE_KEY),
            'recent_messages' => self::getRecentMessages(),
        ];
    }

    /**
     * Send a recorded error log notification via Firebase Cloud Messaging (HTTP v1).
     * Failures are swallowed so exception reporting is never disrupted.
     *
     * @param array<string, mixed> $payload
     */
    public static function sendErrorLog(int $id, array $payload): bool
    {
        $result = self::dispatchMessage($id, $payload);

        return $result['sent'];
    }

    /**
     * Send a test notification and return diagnostic details.
     *
     * @return array{sent: bool, status: int|null, target: array<string, string>|null, response: mixed, error: string|null}
     */
    public static function sendTestNotification(
        ?string $token = null,
        ?string $topic = null,
        string $message = 'Test Firebase notification from Error Redirect',
        ?string $title = null,
    ): array {
        $targetOverride = null;

        if (is_string($token) && trim($token) !== '') {
            $targetOverride = ['token' => trim($token)];
        } elseif (is_string($topic) && trim($topic) !== '') {
            $targetOverride = ['topic' => trim($topic)];
        }

        return self::dispatchMessage(
            0,
            [
                'app' => config('app.name', 'Laravel'),
                'class' => 'TestNotification',
                'message' => $message,
                'file' => __FILE__,
                'line' => __LINE__,
                'url' => null,
                'method' => 'HTTP',
                'count' => 1,
                'created_at' => now()->toIso8601String(),
                'title' => $title,
            ],
            $targetOverride,
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param array{token: string}|array{topic: string}|null $targetOverride
     * @return array{sent: bool, status: int|null, target: array<string, string>|null, response: mixed, error: string|null}
     */
    private static function dispatchMessage(int $id, array $payload, ?array $targetOverride = null): array
    {
        try {
            if (!self::isEnabled()) {
                return ['sent' => false, 'status' => null, 'target' => null, 'response' => null, 'error' => 'Firebase is disabled.'];
            }

            $credentials = self::resolveCredentials();

            if ($credentials === null) {
                return ['sent' => false, 'status' => null, 'target' => null, 'response' => null, 'error' => 'Firebase credentials are missing or invalid.'];
            }

            $projectId = config('error-redirect.firebase.project_id') ?: ($credentials['project_id'] ?? null);

            if (!is_string($projectId) || $projectId === '') {
                return ['sent' => false, 'status' => null, 'target' => null, 'response' => null, 'error' => 'Firebase project_id is missing.'];
            }

            $target = $targetOverride ?? self::resolveTarget();

            if ($target === null) {
                return ['sent' => false, 'status' => null, 'target' => null, 'response' => null, 'error' => 'Firebase target token or topic is missing.'];
            }

            $timeout = max(1, (int) config('error-redirect.firebase.timeout', 5));
            $accessToken = self::getAccessToken($credentials, $projectId, $timeout);

            if ($accessToken === null) {
                return ['sent' => false, 'status' => null, 'target' => $target, 'response' => null, 'error' => 'Failed to obtain OAuth2 access token.'];
            }

            $endpointTemplate = (string) config(
                'error-redirect.firebase.endpoint',
                'https://fcm.googleapis.com/v1/projects/{project_id}/messages:send',
            );
            $endpoint = str_replace('{project_id}', urlencode($projectId), $endpointTemplate);

            $builtMessage = self::buildMessage($id, $payload, $target);
            $response = Http::withToken($accessToken)
                ->timeout($timeout)
                ->post($endpoint, [
                    'message' => $builtMessage,
                ]);

            $result = [
                'sent' => $response->successful(),
                'status' => $response->status(),
                'target' => $target,
                'response' => $response->json() ?? $response->body(),
                'error' => $response->successful() ? null : 'FCM request failed with HTTP '.$response->status(),
            ];

            self::recordDispatchStats($result, $builtMessage);

            return $result;
        } catch (Throwable $exception) {
            return [
                'sent' => false,
                'status' => null,
                'target' => $targetOverride,
                'response' => null,
                'error' => $exception->getMessage(),
            ];
        }
    }

    /**
     * @return array{client_email: string, private_key: string, project_id?: string, token_uri?: string}|null
     */
    private static function resolveCredentials(): ?array
    {
        $raw = config('error-redirect.firebase.credentials');

        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        $trimmed = trim($raw);
        $json = str_starts_with($trimmed, '{') ? $trimmed : self::readCredentialsFile($trimmed);

        if ($json === null) {
            return null;
        }

        $decoded = json_decode($json, true);

        if (
            !is_array($decoded)
            || empty($decoded['client_email'])
            || !is_string($decoded['client_email'])
            || empty($decoded['private_key'])
            || !is_string($decoded['private_key'])
        ) {
            return null;
        }

        return $decoded;
    }

    private static function readCredentialsFile(string $path): ?string
    {
        $candidate = $path;

        if (!is_file($candidate) && !self::isAbsolutePath($candidate)) {
            if (function_exists('base_path') && is_file(base_path($path))) {
                $candidate = base_path($path);
            } else {
                $packageRelative = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.$path;
                if (is_file($packageRelative)) {
                    $candidate = $packageRelative;
                }
            }
        }

        if (!is_file($candidate)) {
            return null;
        }

        $contents = file_get_contents($candidate);

        return $contents === false ? null : $contents;
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || (bool) preg_match('/^[A-Za-z]:[\\\\\\/]/', $path);
    }

    /**
     * @return array{token: string}|array{topic: string}|null
     */
    private static function resolveTarget(): ?array
    {
        $token = config('error-redirect.firebase.token');

        if (is_string($token) && trim($token) !== '') {
            return ['token' => trim($token)];
        }

        $topic = config('error-redirect.firebase.topic', 'error-logs');

        if (is_string($topic) && trim($topic) !== '') {
            return ['topic' => trim($topic)];
        }

        return null;
    }

    /**
     * @param array{client_email: string, private_key: string, token_uri?: string} $credentials
     */
    private static function getAccessToken(array $credentials, string $projectId, int $timeout): ?string
    {
        $cacheKey = 'error_redirect_fcm_token_'.sha1($credentials['client_email'].'|'.$projectId);

        $cached = Cache::get($cacheKey);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $tokenUri = (string) (config('error-redirect.firebase.token_uri')
            ?: ($credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token'));

        $jwt = self::createJwt($credentials['client_email'], $credentials['private_key'], $tokenUri);

        if ($jwt === null) {
            return null;
        }

        $response = Http::asForm()
            ->timeout($timeout)
            ->post($tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]);

        if (!$response->successful()) {
            return null;
        }

        $accessToken = $response->json('access_token');

        if (!is_string($accessToken) || $accessToken === '') {
            return null;
        }

        $expiresIn = max(120, (int) $response->json('expires_in', 3600));
        Cache::put($cacheKey, $accessToken, $expiresIn - 60);

        return $accessToken;
    }

    private static function createJwt(string $clientEmail, string $privateKey, string $tokenUri): ?string
    {
        $now = time();

        $header = self::base64UrlEncode((string) json_encode([
            'alg' => 'RS256',
            'typ' => 'JWT',
        ], JSON_THROW_ON_ERROR));

        $claims = self::base64UrlEncode((string) json_encode([
            'iss' => $clientEmail,
            'scope' => self::FCM_SCOPE,
            'aud' => $tokenUri,
            'iat' => $now,
            'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR));

        $signingInput = $header.'.'.$claims;
        $signature = '';

        if (!openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            return null;
        }

        return $signingInput.'.'.self::base64UrlEncode($signature);
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * @param array<string, mixed> $payload
     * @param array{token: string}|array{topic: string} $target
     * @return array<string, mixed>
     */
    private static function buildMessage(int $id, array $payload, array $target): array
    {
        $appName = (string) ($payload['app'] ?? config('app.name') ?? 'Laravel');
        $fullClass = (string) ($payload['class'] ?? 'Exception');
        $classParts = explode('\\', $fullClass);
        $shortClass = end($classParts) ?: $fullClass;
        $rawMessage = (string) ($payload['message'] ?? '');
        $customTitle = is_string($payload['title'] ?? null) && trim($payload['title']) !== ''
            ? trim($payload['title'])
            : null;

        return array_merge($target, [
            'notification' => [
                'title' => $customTitle ?? sprintf('[%s] %s', $appName, $shortClass),
                'body' => mb_strimwidth($rawMessage, 0, 200, '...'),
            ],
            'android' => [
                'priority' => 'high',
                'notification' => [
                    'channel_id' => 'errors',
                ],
            ],
            'data' => [
                'id' => (string) $id,
                'app' => (string) ($payload['app'] ?? ''),
                'class' => $fullClass,
                'message' => mb_strimwidth($rawMessage, 0, 1000, '...'),
                'file' => (string) ($payload['file'] ?? ''),
                'line' => (string) ($payload['line'] ?? ''),
                'url' => (string) ($payload['url'] ?? ''),
                'method' => (string) ($payload['method'] ?? ''),
                'count' => (string) ($payload['count'] ?? 1),
                'created_at' => (string) ($payload['created_at'] ?? now()->toIso8601String()),
            ],
        ]);
    }

    /**
     * @param array{sent: bool, status: int|null, target: array<string, string>|null, response: mixed, error: string|null} $result
     * @param array<string, mixed> $builtMessage
     */
    private static function recordDispatchStats(array $result, array $builtMessage): void
    {
        try {
            $counterKey = $result['sent'] ? self::SENT_COUNT_CACHE_KEY : self::FAILED_COUNT_CACHE_KEY;
            Cache::forever($counterKey, self::getCounter($counterKey) + 1);

            $recent = self::getRecentMessages();
            array_unshift($recent, [
                'sent' => $result['sent'],
                'status' => $result['status'],
                'target' => $result['target'],
                'title' => $builtMessage['notification']['title'] ?? null,
                'body' => $builtMessage['notification']['body'] ?? null,
                'message_name' => is_array($result['response']) ? ($result['response']['name'] ?? null) : null,
                'error' => $result['error'],
                'sent_at' => now()->toIso8601String(),
            ]);

            Cache::forever(self::RECENT_MESSAGES_CACHE_KEY, array_slice($recent, 0, 20));
        } catch (Throwable) {
            // Never disrupt caller if cache is unavailable.
        }
    }

    private static function getCounter(string $key): int
    {
        try {
            return (int) Cache::get($key, 0);
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function getRecentMessages(): array
    {
        try {
            $value = Cache::get(self::RECENT_MESSAGES_CACHE_KEY, []);

            return is_array($value) ? array_values($value) : [];
        } catch (Throwable) {
            return [];
        }
    }
}
