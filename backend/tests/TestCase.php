<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        if (! $app->environment('testing') || $app['db']->connection()->getDatabaseName() !== 'lala_test') {
            throw new \RuntimeException('Use the dedicated lala_test database with uncached configuration');
        }

        return $app;
    }
}
