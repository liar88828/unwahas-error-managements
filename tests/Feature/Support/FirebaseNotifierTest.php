<?php

namespace Tests\Feature\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;
use Unwahas\ErrorRedirect\Support\ErrorLog;

/**
 * Note on obtaining real Firebase Service Account credentials (for production/manual testing):
 * 1. In Firebase Console, go to Project Settings (gear icon) -> Service accounts.
 * 2. Click "Generate new private key" to download the .json file.
 * 3. Save it in your Laravel project (e.g., storage/app/firebase-credentials.json, kept out of git) and set:
 *    ERROR_REDIRECT_FIREBASE_ENABLED=true
 *    ERROR_REDIRECT_FIREBASE_CREDENTIALS=storage/app/firebase-credentials.json
 *    ERROR_REDIRECT_FIREBASE_PROJECT_ID=<your-firebase-project-id>
 *    ERROR_REDIRECT_FIREBASE_TOPIC=error-logs
 */
class FirebaseNotifierTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_firebase_env_configuration_defaults_and_overrides(): void
    {
        $this->assertFalse(config('error-redirect.firebase.enabled'));
        $this->assertSame('error-logs', config('error-redirect.firebase.topic'));
        $this->assertSame(5, config('error-redirect.firebase.timeout'));
        $this->assertSame('https://oauth2.googleapis.com/token', config('error-redirect.firebase.token_uri'));
        $this->assertSame(
            'https://fcm.googleapis.com/v1/projects/{project_id}/messages:send',
            config('error-redirect.firebase.endpoint'),
        );

        $overrides = [
            'ERROR_REDIRECT_FIREBASE_ENABLED' => 'true',
            'ERROR_REDIRECT_FIREBASE_PROJECT_ID' => 'env-project-id',
            'ERROR_REDIRECT_FIREBASE_TOPIC' => 'env-topic',
            'ERROR_REDIRECT_FIREBASE_TIMEOUT' => '10',
        ];

        $this->withEnv($overrides, function (): void {
            $loaded = require __DIR__.'/../../../config/error-redirect.php';

            $this->assertTrue($loaded['firebase']['enabled']);
            $this->assertSame('env-project-id', $loaded['firebase']['project_id']);
            $this->assertSame('env-topic', $loaded['firebase']['topic']);
            $this->assertSame(10, $loaded['firebase']['timeout']);
        });
    }

    public function test_firebase_web_env_configuration_is_mapped_to_config(): void
    {
        $vars = [
            'ERROR_REDIRECT_FIREBASE_PROJECT_ID' => '',
            'FIREBASE_WEB_API_KEY' => 'test-web-api-key',
            'FIREBASE_WEB_AUTH_DOMAIN' => 'test-project.firebaseapp.com',
            'FIREBASE_WEB_PROJECT_ID' => 'test-web-project',
            'FIREBASE_WEB_STORAGE_BUCKET' => 'test-project.firebasestorage.app',
            'FIREBASE_WEB_MESSAGING_SENDER_ID' => '1234567890',
            'FIREBASE_WEB_APP_ID' => '1:1234567890:web:abcdef123456',
            'FIREBASE_WEB_MEASUREMENT_ID' => 'G-TEST1234',
        ];

        $this->withEnv($vars, function (): void {
            $loaded = require __DIR__.'/../../../config/error-redirect.php';

            $this->assertSame('test-web-project', $loaded['firebase']['project_id']);
            $this->assertSame([
                'api_key' => 'test-web-api-key',
                'auth_domain' => 'test-project.firebaseapp.com',
                'project_id' => 'test-web-project',
                'storage_bucket' => 'test-project.firebasestorage.app',
                'messaging_sender_id' => '1234567890',
                'app_id' => '1:1234567890:web:abcdef123456',
                'measurement_id' => 'G-TEST1234',
            ], $loaded['firebase']['web']);
        });
    }

    public function test_does_not_send_to_firebase_when_disabled(): void
    {
        Http::fake();
        config()->set('error-redirect.firebase.enabled', false);

        ErrorLog::record(new RuntimeException('Ignored by firebase'));

        Http::assertNothingSent();
    }

    public function test_sends_fcm_v1_notification_to_topic_only_for_new_errors(): void
    {
        $credentials = $this->createServiceAccountCredentials('demo-project');

        config()->set('app.name', 'MyApp');
        config()->set('error-redirect.firebase.enabled', true);
        config()->set('error-redirect.firebase.credentials', json_encode($credentials, JSON_THROW_ON_ERROR));
        config()->set('error-redirect.firebase.topic', 'app-errors');
        config()->set('error-redirect.firebase.token', null);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fake-access-token',
                'expires_in' => 3600,
            ], 200),
            'https://fcm.googleapis.com/v1/projects/demo-project/messages:send' => Http::response([
                'name' => 'projects/demo-project/messages/123',
            ], 200),
        ]);

        $exception = new RuntimeException('Payment gateway timeout');

        ErrorLog::record($exception);
        ErrorLog::record($exception);

        Http::assertSentCount(2);

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'https://fcm.googleapis.com/v1/projects/demo-project/messages:send') {
                return false;
            }

            $message = $request->data()['message'] ?? [];

            return $request->hasHeader('Authorization', 'Bearer fake-access-token')
                && ($message['topic'] ?? null) === 'app-errors'
                && ($message['notification']['title'] ?? null) === '[MyApp] RuntimeException'
                && ($message['notification']['body'] ?? null) === 'Payment gateway timeout'
                && ($message['data']['id'] ?? null) === '1'
                && ($message['data']['class'] ?? null) === RuntimeException::class
                && ($message['data']['message'] ?? null) === 'Payment gateway timeout'
                && ($message['data']['count'] ?? null) === '1';
        });
    }

    public function test_sends_to_device_token_from_credentials_file_when_token_is_configured(): void
    {
        $credentials = $this->createServiceAccountCredentials('file-project');
        $tempFile = tempnam(sys_get_temp_dir(), 'fcm_creds_');
        $this->assertNotFalse($tempFile);
        file_put_contents($tempFile, json_encode($credentials, JSON_THROW_ON_ERROR));

        try {
            config()->set('error-redirect.firebase.enabled', true);
            config()->set('error-redirect.firebase.credentials', $tempFile);
            config()->set('error-redirect.firebase.token', 'device-token-abc');

            Http::fake([
                'https://oauth2.googleapis.com/token' => Http::response([
                    'access_token' => 'file-access-token',
                    'expires_in' => 3600,
                ], 200),
                'https://fcm.googleapis.com/v1/projects/file-project/messages:send' => Http::response([
                    'name' => 'projects/file-project/messages/456',
                ], 200),
            ]);

            ErrorLog::record(new RuntimeException('File credentials error'));

            Http::assertSent(function (Request $request): bool {
                if ($request->url() !== 'https://fcm.googleapis.com/v1/projects/file-project/messages:send') {
                    return false;
                }

                $message = $request->data()['message'] ?? [];

                return ($message['token'] ?? null) === 'device-token-abc'
                    && !array_key_exists('topic', $message);
            });
        } finally {
            @unlink($tempFile);
        }
    }

    public function test_firebase_failure_does_not_prevent_recording_error_log(): void
    {
        $credentials = $this->createServiceAccountCredentials('failing-project');

        config()->set('error-redirect.firebase.enabled', true);
        config()->set('error-redirect.firebase.credentials', json_encode($credentials, JSON_THROW_ON_ERROR));

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 500),
        ]);

        ErrorLog::record(new RuntimeException('Still saved locally'));

        $this->assertDatabaseHas('error_logs', [
            'class' => RuntimeException::class,
            'message' => 'Still saved locally',
        ]);
    }

    public function test_firebase_status_and_test_endpoints_report_status_and_send_fcm(): void
    {
        $credentials = $this->createServiceAccountCredentials('api-project');

        config()->set('error-redirect.firebase.enabled', true);
        config()->set('error-redirect.firebase.credentials', json_encode($credentials, JSON_THROW_ON_ERROR));
        config()->set('error-redirect.firebase.topic', 'error-logs');

        $this->withHeader('X-Error-Log-Key', 'test-api-key')
            ->getJson('/api/error-logs/firebase/status')
            ->assertOk()
            ->assertJson([
                'enabled' => true,
                'project_id' => 'api-project',
                'topic' => 'error-logs',
                'has_credentials' => true,
            ]);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'endpoint-access-token',
                'expires_in' => 3600,
            ], 200),
            'https://fcm.googleapis.com/v1/projects/api-project/messages:send' => Http::response([
                'name' => 'projects/api-project/messages/789',
            ], 200),
        ]);

        $this->withHeader('X-Error-Log-Key', 'test-api-key')
            ->postJson('/api/error-logs/firebase/test', [
                'token' => 'device-token-xyz',
                'title' => 'Ping FCM',
                'message' => 'Hello from API test',
            ])
            ->assertOk()
            ->assertJson([
                'sent' => true,
                'status' => 200,
                'target' => ['token' => 'device-token-xyz'],
            ]);
    }

    public function test_sends_to_firebase_even_without_database_table(): void
    {
        Schema::dropIfExists(config('error-redirect.table', 'error_logs'));

        $credentials = $this->createServiceAccountCredentials('firebase-only-project');
        config()->set('error-redirect.firebase.enabled', true);
        config()->set('error-redirect.firebase.credentials', json_encode($credentials, JSON_THROW_ON_ERROR));

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'firebase-only-token',
                'expires_in' => 3600,
            ], 200),
            'https://fcm.googleapis.com/v1/projects/firebase-only-project/messages:send' => Http::response([
                'name' => 'projects/firebase-only-project/messages/321',
            ], 200),
        ]);

        ErrorLog::record(new RuntimeException('No database needed'));

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'https://fcm.googleapis.com/v1/projects/firebase-only-project/messages:send') {
                return false;
            }

            $message = $request->data()['message'] ?? [];

            return ($message['data']['id'] ?? null) === '0'
                && ($message['data']['message'] ?? null) === 'No database needed';
        });
    }

    /**
     * @return array{client_email: string, private_key: string, project_id: string, token_uri: string}
     */
    private function createServiceAccountCredentials(string $projectId): array
    {
        $opensslConfig = tempnam(sys_get_temp_dir(), 'openssl_');
        $this->assertNotFalse($opensslConfig);
        file_put_contents($opensslConfig, "[req]\ndistinguished_name=dn\n[dn]\n");

        try {
            $options = [
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'config' => $opensslConfig,
            ];

            $resource = openssl_pkey_new($options);
            $this->assertNotFalse($resource);

            $privateKey = '';
            $exported = openssl_pkey_export($resource, $privateKey, null, $options);
            $this->assertTrue($exported);
        } finally {
            @unlink($opensslConfig);
        }

        return [
            'client_email' => 'firebase-adminsdk@'.$projectId.'.iam.gserviceaccount.com',
            'private_key' => $privateKey,
            'project_id' => $projectId,
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ];
    }

    /**
     * @param array<string, string> $vars
     */
    private function withEnv(array $vars, callable $callback): void
    {
        $previous = [];

        foreach ($vars as $key => $value) {
            $previous[$key] = [
                'getenv' => getenv($key),
                'env' => array_key_exists($key, $_ENV) ? $_ENV[$key] : null,
                'server' => array_key_exists($key, $_SERVER) ? $_SERVER[$key] : null,
            ];

            putenv($key.'='.$value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        try {
            $callback();
        } finally {
            foreach ($previous as $key => $old) {
                if ($old['getenv'] === false) {
                    putenv($key);
                } else {
                    putenv($key.'='.$old['getenv']);
                }

                if ($old['env'] === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $old['env'];
                }

                if ($old['server'] === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $old['server'];
                }
            }
        }
    }
}
