<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * Like RefreshDatabase, but runs `migrate` (a no-op when up to date) instead of `migrate:fresh`,
 * because 55 tables on MariaDB take minutes to rebuild each run. After editing a migration, rebuild the
 * test DB once with: php artisan migrate:fresh --database=mariadb --env=testing
 */
trait RefreshDatabaseFast
{
    use RefreshDatabase;

    protected function refreshTestDatabase(): void
    {
        if (! RefreshDatabaseState::$migrated) {
            $this->artisan('migrate', ['--force' => true]);
            RefreshDatabaseState::$migrated = true;
        }

        $this->beginDatabaseTransaction();
    }
}
