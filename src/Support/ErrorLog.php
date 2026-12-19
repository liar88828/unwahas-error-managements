<?php

namespace Unwahas\ErrorRedirect\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

class ErrorLog
{
    /**
     * Record an exception. Logging errors are intentionally swallowed so this
     * recorder can safely run from the application's exception reporting path.
     *
     * @param array<string, mixed> $context
     */
    public static function record(Throwable $exception, array $context = [], ?bool $deduplicate = null): void
    {
        $deduplicationKey = hash('sha256', implode("\0", [
            $exception::class,
            $exception->getFile(),
            (string) $exception->getLine(),
        ]));

        self::recordEntry(
            class: $exception::class,
            message: $exception->getMessage(),
            file: $exception->getFile(),
            line: $exception->getLine(),
            trace: $exception->getTraceAsString(),
            deduplicationKey: $deduplicationKey,
            context: $context,
            deduplicate: $deduplicate,
        );
    }

    /**
     * Record a pre-built log entry. Logging errors are intentionally swallowed so
     * this recorder can safely run from application reporting paths.
     *
     * @param array<string, mixed> $context
     */
    public static function recordEntry(
        string $class,
        string $message,
        string $file,
        int $line,
        string $trace,
        string $deduplicationKey,
        array $context = [],
        ?bool $deduplicate = null,
        bool $notifyFirebase = true,
    ): void {
        try {
            $deduplicate ??= (bool) config('error-redirect.deduplicate', true);

            $request = app()->runningInConsole() ? null : request();
            $now = now();

            $payload = [
                'app' => config('app.name'),
                'class' => $class,
                'message' => $message,
                'file' => $file,
                'line' => $line,
                'deduplication_key' => $deduplicationKey,
                'trace' => $trace,
                'context' => $context === [] ? null : json_encode($context, JSON_INVALID_UTF8_SUBSTITUTE),
                'count' => 1,
                'url' => $request?->fullUrl(),
                'method' => $request?->method(),
                'user_id' => auth()->id(),
                'ip' => $request?->ip(),
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $id = 0;

            try {
                if ($deduplicate) {
                    $existing = DB::table(config('error-redirect.table', 'error_logs'))
                        ->where('deduplication_key', $deduplicationKey)
                        ->latest('id')
                        ->first(['id']);

                    if ($existing !== null) {
                        DB::table(config('error-redirect.table', 'error_logs'))
                            ->where('id', $existing->id)
                            ->increment('count', 1, ['updated_at' => $now]);

                        return;
                    }
                }

                $id = DB::table(config('error-redirect.table', 'error_logs'))->insertGetId($payload);
            } catch (Throwable) {
                // Allow Firebase-only usage even when the database or error_logs table is not set up.
            }

            if ($notifyFirebase) {
                FirebaseNotifier::sendErrorLog($id, [
                    ...$payload,
                    'created_at' => $now->toIso8601String(),
                ]);
            }
        } catch (Throwable) {
            // Do not cause recursive exception-reporting failures.
        }
    }

    /**
     * Record a message as a RuntimeException.
     *
     * @param array<string, mixed> $context
     */
    public static function message(string $message, array $context = [], ?bool $deduplicate = null): void
    {
        self::record(new \RuntimeException($message), $context, $deduplicate);
    }
}
