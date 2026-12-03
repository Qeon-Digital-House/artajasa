<?php

namespace Rrq\ArtaJasa\Tests;

use Illuminate\Support\Facades\Redis;
use Orchestra\Testbench\TestCase as Orchestra;
use Rrq\ArtaJasa\ArtaJasaServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        // STAN / RRN counters without a Redis server.
        Redis::swap(new FakeRedis);
    }

    protected function getPackageProviders($app): array
    {
        return [ArtaJasaServiceProvider::class];
    }
}
