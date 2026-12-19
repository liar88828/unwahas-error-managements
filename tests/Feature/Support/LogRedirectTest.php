<?php

namespace Tests\Feature\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Stringable;
use Tests\TestCase;
use Unwahas\ErrorRedirect\Models\ErrorLog as ErrorLogModel;
use Unwahas\ErrorRedirect\Support\LogRedirect;

class LogRedirectTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_records_info_and_all_psr3_log_levels_with_context(): void
    {
        $levels = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];

        foreach ($levels as $level) {
            LogRedirect::{$level}("Message for {$level}", ['level' => $level]);
        }

        $this->assertDatabaseCount('error_logs', count($levels));

        foreach ($levels as $level) {
            $log = ErrorLogModel::query()
                ->where('class', "Log::{$level}")
                ->firstOrFail();

            $this->assertSame("Message for {$level}", $log->message);
            $this->assertSame(['level' => $level], $log->context);
            $this->assertSame(__FILE__, $log->file);
            $this->assertGreaterThan(0, $log->line);
            $this->assertSame(1, $log->count);
        }
    }

    public function test_log_method_supports_custom_and_stringable_messages(): void
    {
        $stringable = new class implements Stringable
        {
            public function __toString(): string
            {
                return 'Stringable payload';
            }
        };

        LogRedirect::log('NOTICE', $stringable, ['source' => 'queue']);

        $log = ErrorLogModel::query()->firstOrFail();

        $this->assertSame('Log::notice', $log->class);
        $this->assertSame('Stringable payload', $log->message);
        $this->assertSame(['source' => 'queue'], $log->context);
    }

    public function test_repeated_calls_at_same_location_deduplicate_by_message_and_level(): void
    {
        $emit = static function (string $message): void {
            LogRedirect::info($message);
        };

        $emit('Repeated info message');
        $emit('Repeated info message');
        $emit('Different info message');

        $this->assertDatabaseCount('error_logs', 2);

        $this->assertDatabaseHas('error_logs', [
            'class' => 'Log::info',
            'message' => 'Repeated info message',
            'count' => 2,
        ]);

        $this->assertDatabaseHas('error_logs', [
            'class' => 'Log::info',
            'message' => 'Different info message',
            'count' => 1,
        ]);
    }

    public function test_deduplication_can_be_disabled_per_call(): void
    {
        $emit = static function (): void {
            LogRedirect::warning('Non-deduplicated warning', [], deduplicate: false);
        };

        $emit();
        $emit();

        $this->assertDatabaseCount('error_logs', 2);
    }

    public function test_empty_log_level_throws_invalid_argument_exception(): void
    {
        $this->expectException(InvalidArgumentException::class);

        LogRedirect::log('   ', 'Missing level');
    }

    public function test_record_delegates_to_error_log(): void
    {
        LogRedirect::record(new RuntimeException('Delegated exception'), ['via' => 'LogRedirect']);

        $log = ErrorLogModel::query()->firstOrFail();

        $this->assertSame(RuntimeException::class, $log->class);
        $this->assertSame('Delegated exception', $log->message);
        $this->assertSame(['via' => 'LogRedirect'], $log->context);
    }

    public function test_firebase_level_toggles_default_and_env_overrides(): void
    {
        $defaults = require __DIR__.'/../../../config/error-redirect.php';

        $this->assertTrue($defaults['report_exceptions']);
        $this->assertTrue($defaults['firebase']['levels']['error']);
        $this->assertTrue($defaults['firebase']['levels']['warning']);
        $this->assertFalse($defaults['firebase']['levels']['notice']);
        $this->assertFalse($defaults['firebase']['levels']['info']);
        $this->assertFalse($defaults['firebase']['levels']['debug']);

        putenv('ERROR_REDIRECT_FIREBASE_NOTICE=true');
        putenv('ERROR_REDIRECT_FIREBASE_INFO=true');
        putenv('ERROR_REDIRECT_FIREBASE_DEBUG=true');

        try {
            $loaded = require __DIR__.'/../../../config/error-redirect.php';

            $this->assertTrue($loaded['firebase']['levels']['notice']);
            $this->assertTrue($loaded['firebase']['levels']['info']);
            $this->assertTrue($loaded['firebase']['levels']['debug']);
        } finally {
            putenv('ERROR_REDIRECT_FIREBASE_NOTICE');
            putenv('ERROR_REDIRECT_FIREBASE_INFO');
            putenv('ERROR_REDIRECT_FIREBASE_DEBUG');
        }
    }

    public function test_firebase_notifications_respect_log_level_toggles(): void
    {
        Cache::flush();

        $privateKeyResource = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        openssl_pkey_export($privateKeyResource, $privateKey);

        config()->set('error-redirect.firebase.enabled', true);
        config()->set('error-redirect.firebase.project_id', 'test-project');
        config()->set('error-redirect.firebase.credentials', json_encode([
            'project_id' => 'test-project',
            'client_email' => 'firebase@test-project.iam.gserviceaccount.com',
            'private_key' => $privateKey,
        ]));

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3600], 200),
            'https://fcm.googleapis.com/v1/projects/test-project/messages:send' => Http::response(['name' => 'projects/test-project/messages/1'], 200),
        ]);

        LogRedirect::notice('Notice should not notify by default');
        LogRedirect::info('Info should not notify by default');
        LogRedirect::debug('Debug should not notify by default');

        Http::assertNothingSent();

        LogRedirect::error('Error should notify');

        Http::assertSentCount(2);

        config()->set('error-redirect.firebase.levels.notice', true);
        config()->set('error-redirect.firebase.levels.debug', true);

        LogRedirect::notice('Notice should notify when enabled');
        LogRedirect::debug('Debug should notify when enabled');

        Http::assertSentCount(4);
    }
}
