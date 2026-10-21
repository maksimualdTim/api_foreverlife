<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        if (config('database.default') !== 'pgsql'
            || ! str_ends_with((string) $app['db']->connection()->getDatabaseName(), '_test')) {
            throw new \RuntimeException('Tests require a dedicated PostgreSQL database ending in _test.');
        }

        TestResponse::macro('assertJsonHas', function (string $path): TestResponse {
            /** @var TestResponse $this */
            Assert::assertTrue(data_get($this->json(), $path, '__missing__') !== '__missing__', "JSON path [{$path}] is missing.");

            return $this;
        });

        return $app;
    }
}
