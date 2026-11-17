<?php

namespace Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Unwahas\ErrorRedirect\ErrorRedirectServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [ErrorRedirectServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite.database', ':memory:');
        $app['config']->set('database.connections.sqlite.foreign_key_constraints', true);
        $app['config']->set('error-redirect.api.key', 'test-api-key');
        $app['config']->set('error-redirect.report_exceptions', true);
        $app['config']->set('error-redirect.firebase.enabled', false);
        $app['config']->set('error-redirect.firebase.credentials', null);
        $app['config']->set('error-redirect.firebase.project_id', null);
        $app['config']->set('error-redirect.firebase.topic', 'error-logs');
        $app['config']->set('error-redirect.firebase.token', null);
    }
}
