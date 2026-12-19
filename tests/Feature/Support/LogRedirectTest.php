<?php

namespace Tests\Feature\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
