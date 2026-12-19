<?php

namespace Unwahas\ErrorRedirect\Support;

use InvalidArgumentException;
use RuntimeException;
use Stringable;
use Throwable;

class LogRedirect
{
    /**
     * System is unusable.
     *
     * @param array<string, mixed> $context
     */
    public static function emergency(string|Stringable $message, array $context = [], ?bool $deduplicate = null): void
    {
        self::log('emergency', $message, $context, $deduplicate);
    }

    /**
     * Action must be taken immediately.
     *
     * @param array<string, mixed> $context
     */
    public static function alert(string|Stringable $message, array $context = [], ?bool $deduplicate = null): void
    {
        self::log('alert', $message, $context, $deduplicate);
    }

    /**
     * Critical conditions.
     *
     * @param array<string, mixed> $context
     */
    public static function critical(string|Stringable $message, array $context = [], ?bool $deduplicate = null): void
    {
        self::log('critical', $message, $context, $deduplicate);
    }

    /**
     * Runtime errors that do not require immediate action.
     *
     * @param array<string, mixed> $context
     */
    public static function error(string|Stringable $message, array $context = [], ?bool $deduplicate = null): void
    {
        self::log('error', $message, $context, $deduplicate);
    }

    /**
     * Exceptional occurrences that are not errors.
     *
     * @param array<string, mixed> $context
     */
    public static function warning(string|Stringable $message, array $context = [], ?bool $deduplicate = null): void
    {
        self::log('warning', $message, $context, $deduplicate);
    }

    /**
     * Normal but significant events.
     *
     * @param array<string, mixed> $context
     */
    public static function notice(string|Stringable $message, array $context = [], ?bool $deduplicate = null): void
    {
        self::log('notice', $message, $context, $deduplicate);
    }

    /**
     * Interesting events.
     *
     * @param array<string, mixed> $context
     */
    public static function info(string|Stringable $message, array $context = [], ?bool $deduplicate = null): void
    {
        self::log('info', $message, $context, $deduplicate);
    }

    /**
     * Detailed debug information.
     *
     * @param array<string, mixed> $context
     */
    public static function debug(string|Stringable $message, array $context = [], ?bool $deduplicate = null): void
    {
        self::log('debug', $message, $context, $deduplicate);
    }

    /**
     * Log a message with an arbitrary level.
     *
     * @param array<string, mixed> $context
     */
    public static function log(string $level, string|Stringable $message, array $context = [], ?bool $deduplicate = null): void
    {
        $normalizedLevel = strtolower(trim($level));

        if ($normalizedLevel === '') {
            throw new InvalidArgumentException('Log level cannot be empty.');
        }

        $messageText = (string) $message;
        $class = 'Log::'.$normalizedLevel;
        [$file, $line] = self::resolveCallerLocation();

        $deduplicationKey = hash('sha256', implode("\0", [
            $class,
            $messageText,
            $file,
            (string) $line,
        ]));

        ErrorLog::recordEntry(
            class: $class,
            message: $messageText,
            file: $file,
            line: $line,
            trace: (new RuntimeException($messageText))->getTraceAsString(),
            deduplicationKey: $deduplicationKey,
            context: $context,
            deduplicate: $deduplicate,
            notifyFirebase: self::shouldNotifyFirebase($normalizedLevel),
        );
    }

    private static function shouldNotifyFirebase(string $level): bool
    {
        $levels = config('error-redirect.firebase.levels');

        if (!is_array($levels)) {
            return true;
        }

        if (array_is_list($levels)) {
            return in_array($level, array_map('strtolower', $levels), true);
        }

        return (bool) ($levels[$level] ?? true);
    }

    /**
     * Record an exception directly.
     *
     * @param array<string, mixed> $context
     */
    public static function record(Throwable $exception, array $context = [], ?bool $deduplicate = null): void
    {
        ErrorLog::record($exception, $context, $deduplicate);
    }

    /**
     * @return array{0: string, 1: int}
     */
    private static function resolveCallerLocation(): array
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (!isset($frame['file'], $frame['line'])) {
                continue;
            }

            if ($frame['file'] === __FILE__) {
                continue;
            }

            return [$frame['file'], (int) $frame['line']];
        }

        return [__FILE__, __LINE__];
    }
}
