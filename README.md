# Laravel Error Redirect

A Laravel package for recording application exceptions and custom error messages, deduplicating repeat exceptions, and exposing a protected JSON API to browse, resolve, and delete logs.

## Requirements

- PHP 8.1+
- Laravel 10, 11, 12, or 13

## Installation

Install the package with Composer (`composer require unwahas/error-managements`). Laravel package discovery registers `Unwahas\ErrorRedirect\ErrorRedirectServiceProvider` automatically. Publish its configuration if you want to customize it:

```sh
php artisan vendor:publish --tag=error-redirect-config
php artisan migrate
```

The package registers its migration automatically. Configure the API key in `.env` before making requests:

```env
ERROR_REDIRECT_API_KEY=replace-with-a-long-random-secret
ERROR_REDIRECT_REPORT_EXCEPTIONS=true
```

The routes are enabled by default at `/api/error-logs`. Every route requires the configured key in the `X-Error-Log-Key` header. Set `ERROR_REDIRECT_API_ENABLED=false` to disable the routes, or configure the route prefix, middleware, key header, and storage table in `config/error-redirect.php`.

## Recording errors

```php
use Unwahas\ErrorRedirect\Support\ErrorLog;
use Unwahas\ErrorRedirect\Support\LogRedirect;

try {
    // Application operation...
} catch (Throwable $exception) {
    ErrorLog::record($exception, ['order_id' => $orderId]);
}

ErrorLog::message('Payment provider timed out', ['order_id' => $orderId]);

// PSR-3 / Laravel Log-style helpers
LogRedirect::info('Order processed', ['order_id' => $orderId]);
LogRedirect::warning('Slow external API response', ['duration_ms' => 1450]);
LogRedirect::error('Payment webhook failed', ['order_id' => $orderId]);
LogRedirect::emergency('Database cluster unreachable');
LogRedirect::log('notice', 'Cache cleared', ['store' => 'redis']);
```

`record()` deduplicates by exception class, file, and line by default, incrementing the existing row's `count`. Override this for a single call with the third argument:

```php
ErrorLog::record($exception, ['source' => 'webhook'], deduplicate: false);
```

`ERROR_REDIRECT_REPORT_EXCEPTIONS=true` (enabled by default) automatically records exceptions passed through Laravel's exception reporter. Set `ERROR_REDIRECT_REPORT_EXCEPTIONS=false` to disable automatic exception reporting.

Generate a secure code for `ERROR_REDIRECT_API_KEY` with the package's Artisan command:

```sh
php artisan error-redirect:generate-code
```

The command prints a 64-character code by default. Set a custom length between 16 and 128 characters with `--length`, then copy the output into your `.env` file as `ERROR_REDIRECT_API_KEY`.

The Eloquent model is `Unwahas\ErrorRedirect\Models\ErrorLog`.

## Firebase Cloud Messaging (FCM) notifications

You can optionally send new error logs to Firebase Cloud Messaging (HTTP v1 API) by configuring your Firebase Service Account credentials in `.env`:

```env
ERROR_REDIRECT_FIREBASE_ENABLED=true
ERROR_REDIRECT_FIREBASE_CREDENTIALS=/path/to/firebase-service-account.json
ERROR_REDIRECT_FIREBASE_PROJECT_ID=your-firebase-project-id
ERROR_REDIRECT_FIREBASE_TOPIC=error-logs
ERROR_REDIRECT_FIREBASE_LEVELS=emergency,alert,critical,error,warning
# Optional: target a specific device registration token instead of a topic
# ERROR_REDIRECT_FIREBASE_TOKEN=device-fcm-token
# Optional: HTTP request timeout in seconds (default: 5)
# ERROR_REDIRECT_FIREBASE_TIMEOUT=5
```

- `ERROR_REDIRECT_FIREBASE_CREDENTIALS` accepts either a path to the Firebase Service Account JSON file (absolute or relative to the Laravel project root) or the raw JSON string itself.
- `ERROR_REDIRECT_FIREBASE_PROJECT_ID` is optional if `project_id` is already included in the service account JSON.
- Notifications are only sent when a new error log is created (deduplicated repeat occurrences increment `count` without re-sending).
- Any Firebase network or authentication failures are safely swallowed so application exception reporting is never disrupted.

### Environment Variables Reference

| Variable | Default | Description |
| --- | --- | --- |
| `ERROR_REDIRECT_API_KEY` | `null` | Secret key required in the `X-Error-Log-Key` header for all API routes |
| `ERROR_REDIRECT_REPORT_EXCEPTIONS` | `true` | Automatically record exceptions passed through Laravel's exception handler |
| `ERROR_REDIRECT_FIREBASE_ENABLED` | `false` | Enable or disable Firebase Cloud Messaging push notifications |
| `ERROR_REDIRECT_FIREBASE_CREDENTIALS` | `null` | Path to the Firebase Service Account JSON file or the raw JSON string |
| `ERROR_REDIRECT_FIREBASE_PROJECT_ID` | `null` | Firebase project ID (optional if `project_id` is present in credentials) |
| `ERROR_REDIRECT_FIREBASE_TOPIC` | `error-logs` | Default FCM topic for notifications when no device token is set |
| `ERROR_REDIRECT_FIREBASE_LEVELS` | `emergency,alert,critical,error,warning` | Comma-separated log levels that trigger FCM notifications (mapped to an array in `firebase.levels`) |
| `FIREBASE_WEB_API_KEY` | `null` | Optional Firebase Web SDK `apiKey` exposed via `config('error-redirect.firebase.web.api_key')` |
| `FIREBASE_WEB_AUTH_DOMAIN` | `null` | Optional Firebase Web SDK `authDomain` |
| `FIREBASE_WEB_PROJECT_ID` | `null` | Optional Firebase Web SDK `projectId` (also used as fallback for `ERROR_REDIRECT_FIREBASE_PROJECT_ID`) |
| `FIREBASE_WEB_STORAGE_BUCKET` | `null` | Optional Firebase Web SDK `storageBucket` |
| `FIREBASE_WEB_MESSAGING_SENDER_ID` | `null` | Optional Firebase Web SDK `messagingSenderId` |
| `FIREBASE_WEB_APP_ID` | `null` | Optional Firebase Web SDK `appId` |
| `FIREBASE_WEB_MEASUREMENT_ID` | `null` | Optional Firebase Web SDK `measurementId` |

> **Note on `ERROR_REDIRECT_FIREBASE_*`:** Controls server-side FCM push notifications when new error logs are created. By default, `emergency`, `alert`, `critical`, `error`, and `warning` trigger FCM notifications, while `notice`, `info`, and `debug` are excluded. Customize the list via `ERROR_REDIRECT_FIREBASE_LEVELS` (or `firebase.levels` in `config/error-redirect.php`).
>
> **Note on `FIREBASE_WEB_*`:** These variables are optional and only needed if your web/frontend app reads Firebase Web SDK client settings from `config('error-redirect.firebase.web')`. Server-side FCM notifications only require `ERROR_REDIRECT_FIREBASE_CREDENTIALS` (Service Account JSON) and `ERROR_REDIRECT_FIREBASE_PROJECT_ID` (which falls back to `FIREBASE_WEB_PROJECT_ID` if unset).

## API endpoints

All endpoints use the configured route prefix and require the API key header.

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/ping` | Health/connectivity check (verifies API key and returns server timestamp) |
| GET | `/` | Paginated logs; optional `per_page` and `app` / `X-App-Name` filter |
| GET | `/new?after_id={id}` | Up to 20 newer logs; optional `app` / `X-App-Name` filter |
| GET | `/latest-id` | Latest log ID; optional `app` / `X-App-Name` filter |
| GET | `/notifications/count` | Unresolved count and newest unresolved log; optional `app` / `X-App-Name` filter |
| GET | `/firebase/status` | Firebase configuration summary and send/failure counters |
| POST | `/firebase/test` | Send a test FCM notification (`token`, `topic`, `title`, `message`) |
| GET | `/{id}` | A log and its stored context/trace |
| PATCH | `/{id}/resolve` | Toggle the resolved state |
| DELETE | `/{id}` | Delete a log |

You can also test Firebase delivery from the CLI:

```sh
php artisan error-redirect:test-firebase
```

When using the default prefix `/api/error-logs`, for example, send `X-Error-Log-Key: <configured key>` with requests. API endpoints return JSON; deletion returns HTTP 204.

## Local development

This repository is itself a Composer package. Run `composer test` to execute the Testbench feature suite, or `composer validate` to validate its package metadata. To use it from a Laravel application during development, add it as a Composer path repository and require `unwahas/error-managements`.
