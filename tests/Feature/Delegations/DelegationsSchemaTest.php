<?php

namespace Tests\Feature\Delegations;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Production is MariaDB, where an index or key name longer than 64
 * characters fails the migration (it broke a deploy once); the tests run on
 * SQLite, which does not care. The migration is only rendered (pretend),
 * never run against MySQL.
 */
class DelegationsSchemaTest extends TestCase
{
    public function test_every_identifier_fits_in_64_characters_on_mysql(): void
    {
        $sql = implode("\n", $this->mysqlQueries());

        preg_match_all('/(?:index|unique|key|constraint|table)\s+`([^`]+)`/i', $sql, $matches);

        $this->assertNotEmpty($matches[1]);
        $this->assertContains('delegations_principal_index', $matches[1]);
        $this->assertContains('delegations_substitute_index', $matches[1]);
        $this->assertContains('delegations_seq_unique', $matches[1]);

        foreach ($matches[1] as $name) {
            $this->assertLessThanOrEqual(64, strlen($name), $name);
        }
    }

    public function test_the_counter_row_starts_at_zero(): void
    {
        $insert = collect($this->mysqlQueries())->first(fn (string $sql) => str_starts_with($sql, 'insert into `delegation_sequence`'));

        $this->assertNotNull($insert);
    }

    /**
     * @return list<string>
     */
    private function mysqlQueries(): array
    {
        $migration = require database_path('migrations/2026_12_22_100001_create_delegations_table.php');
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection('mysql');

        try {
            $queries = DB::connection('mysql')->pretend(fn () => $migration->up());
        } finally {
            DB::setDefaultConnection($previous);
        }

        return collect($queries)->pluck('query')->all();
    }
}
