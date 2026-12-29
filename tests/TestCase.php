<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    private static ?bool $databaseHostNeedsLocalFallback = null;

    protected function refreshApplication()
    {
        parent::refreshApplication();

        if (self::$databaseHostNeedsLocalFallback === null) {
            $host = (string) config('database.connections.pgsql.host', '127.0.0.1');
            self::$databaseHostNeedsLocalFallback = gethostbyname($host) === $host;
        }

        if (self::$databaseHostNeedsLocalFallback) {
            config(['database.connections.pgsql.host' => '127.0.0.1']);
            DB::purge('pgsql');
        }
    }
}
