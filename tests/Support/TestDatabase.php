<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Makes sure the database a test run points at exists. `testing_responsive` (the Responsive suite's own, see
 * `composer test:responsive`) is made by `docker/pgsql/create-testing-database.sql` on a fresh volume, which an existing one
 * never ran again: this creates it on first use, so nobody has to remember a command. Only a missing database is created.
 */
final class TestDatabase
{
    private static bool $checked = false;

    public static function ensureExists(): void
    {
        if (self::$checked) {
            return;
        }

        self::$checked = true;
        $connection = (string) config('database.default');
        $database = (string) config("database.connections.{$connection}.database");

        if ($connection !== 'pgsql' || $database === '') {
            return;
        }

        try {
            DB::connection($connection)->getPdo();

            return;
        } catch (Throwable) {
            // Missing, most likely: made below, from the maintenance database.
        }

        config(["database.connections.{$connection}.database" => 'postgres']);
        DB::purge($connection);

        try {
            DB::connection($connection)->statement('CREATE DATABASE "'.str_replace('"', '""', $database).'"');
        } catch (Throwable) {
            // The server is out of reach, or the role may not create databases: the test that needs it fails with its own error.
        } finally {
            config(["database.connections.{$connection}.database" => $database]);
            DB::purge($connection);
        }
    }
}
