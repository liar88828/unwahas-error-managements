<?php

namespace Unwahas\ErrorRedirect\Console\Commands;

use Illuminate\Console\Command;
use Unwahas\ErrorRedirect\Support\FirebaseNotifier;

class TestFirebaseCommand extends Command
{
    protected $signature = 'error-redirect:test-firebase
        {--message=Test Firebase notification from Error Redirect : Notification body message}';

    protected $description = 'Send a test notification to Firebase Cloud Messaging using configured credentials';

    public function handle(): int
    {
        if (!FirebaseNotifier::isEnabled()) {
            $this->components->error('Firebase is disabled. Set ERROR_REDIRECT_FIREBASE_ENABLED=true in your .env file.');

            return self::FAILURE;
        }

        $sent = FirebaseNotifier::sendErrorLog(0, [
            'app' => config('app.name', 'Laravel'),
            'class' => 'TestNotification',
            'message' => (string) $this->option('message'),
            'file' => __FILE__,
            'line' => __LINE__,
            'url' => null,
            'method' => 'CLI',
            'count' => 1,
            'created_at' => now()->toIso8601String(),
        ]);

        if (!$sent) {
            $this->components->error('Failed to send Firebase notification. Check ERROR_REDIRECT_FIREBASE_CREDENTIALS, project_id, and network connectivity.');

            return self::FAILURE;
        }

        $this->components->info('Firebase notification sent successfully.');

        return self::SUCCESS;
    }
}
