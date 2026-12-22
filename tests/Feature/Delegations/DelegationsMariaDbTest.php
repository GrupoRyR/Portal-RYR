<?php

namespace Tests\Feature\Delegations;

use App\Delegations\Account;
use App\Delegations\DelegationSequence;
use App\Delegations\DelegationWriter;
use App\Delegations\OverlappingDelegation;
use App\Directory\DirectorySync;
use App\Models\Company;
use App\Models\Delegation;
use App\Models\DirectoryEntry;
use App\Models\Integration;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/**
 * The delegations on a real MariaDB (docs/contrato-suplencias.md §5 to §7):
 * the counter lock, the UTC columns, the feed and the savepoint the directory
 * copy rolls back when an account it removes has no delegation. The normal
 * suite runs on SQLite, which ignores FOR UPDATE and has no MariaDB SQL.
 * Skipped unless configured.
 *
 * Like Tests\Feature\Agent\Views\AgentViewsMariaDbTest, it needs an EMPTY,
 * throw-away MariaDB 10.6+ database (the test refuses to run if it finds any
 * table) and the same environment variables:
 *
 *   AGENT_TEST_MARIADB_HOST, AGENT_TEST_MARIADB_DATABASE,
 *   AGENT_TEST_MARIADB_USER, AGENT_TEST_MARIADB_PASSWORD,
 *   AGENT_TEST_MARIADB_PORT (optional, 3306)
 *
 * Each test creates the portal schema with the migrations and wipes the
 * database after. No test transaction wraps it: every commit and savepoint
 * is real.
 *
 * Group `mysql`: the CI job on MariaDB runs it against its own empty database;
 * the SQLite job excludes the group.
 */
#[Group('mysql')]
class DelegationsMariaDbTest extends TestCase
{
    private const CONNECTION = 'delegations_mariadb';

    private const TENANT = '6f1c2a9e-0000-4000-8000-000000000001';

    private const OTHER_TENANT = '6f1c2a9e-0000-4000-8000-000000000009';

    private ?Connection $db = null;

    private string $previousDefault;

    private Account $ana;

    private Account $luis;

    private Account $marta;

    private DelegationWriter $writer;

    protected function setUp(): void
    {
        parent::setUp();

        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
            $this->app->forgetInstance('encrypter');
        }

        $host = getenv('AGENT_TEST_MARIADB_HOST');
        $database = getenv('AGENT_TEST_MARIADB_DATABASE');
        $user = getenv('AGENT_TEST_MARIADB_USER');

        if (! $host || ! $database || ! $user) {
            $this->markTestSkipped('No test MariaDB (AGENT_TEST_MARIADB_*): skipped.');
        }

        config(['database.connections.'.self::CONNECTION => [
            'driver' => 'mariadb',
            'host' => $host,
            'port' => getenv('AGENT_TEST_MARIADB_PORT') ?: '3306',
            'database' => $database,
            'username' => $user,
            'password' => (string) getenv('AGENT_TEST_MARIADB_PASSWORD'),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
        ]]);

        $connection = DB::connection(self::CONNECTION);

        if ($connection->select('SHOW FULL TABLES') !== []) {
            $this->markTestSkipped('The test database is not empty: it is not touched.');
        }

        $this->db = $connection;
        $this->previousDefault = config('database.default');
        config(['database.default' => self::CONNECTION]);
        DB::setDefaultConnection(self::CONNECTION);

        Artisan::call('migrate', ['--database' => self::CONNECTION, '--force' => true]);

        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:12', 'America/Bogota'));
        $this->ana = new Account(self::TENANT, '0b7d5e3a-0000-4000-8000-000000000002');
        $this->luis = new Account(self::TENANT, '5c2e8d14-0000-4000-8000-000000000003');
        $this->marta = new Account(self::OTHER_TENANT, '7a1b2c3d-0000-4000-8000-000000000004');
        $this->writer = $this->app->make(DelegationWriter::class);
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            // Views too: the migrations create the agent views, and without
            // --drop-views the next test finds the database «not empty».
            Artisan::call('db:wipe', ['--database' => self::CONNECTION, '--drop-views' => true, '--force' => true]);
            DB::setDefaultConnection($this->previousDefault);
            config(['database.default' => $this->previousDefault]);
        }

        parent::tearDown();
    }

    private static function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'America/Bogota');
    }

    private function delegate(Account $principal, Account $substitute, string $from = '2026-12-20 00:00', string $until = '2027-01-05 00:00'): Delegation
    {
        return $this->writer->create($principal, $substitute, self::at($from), self::at($until), $principal);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function read(string $token, string $endpoint, array $query): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->get('/api/v1/delegations/'.$endpoint.'?'.http_build_query($query), ['Authorization' => 'Bearer '.$token]);
    }

    /**
     * @return list<string>
     */
    private static function ids(TestResponse $response): array
    {
        return array_column($response->json('items'), 'id');
    }

    private function lastSeq(): int
    {
        return (int) $this->db->table('delegation_sequence')->where('id', 1)->value('last_seq');
    }

    public function test_writes_the_feed_and_active_work_on_mariadb(): void
    {
        $away = $this->delegate($this->ana, $this->luis);
        $resigned = $this->delegate($this->luis, $this->marta);
        $back = $this->delegate($this->marta, $this->ana);
        $this->assertSame([1, 2, 3], [$away->seq, $resigned->seq, $back->seq]);

        $this->travel(1)->hour();
        $away = $this->writer->edit($away, self::at('2026-12-20 00:00'), self::at('2026-12-31 00:00'));
        $resigned = $this->writer->revoke($resigned, $this->luis);
        $this->assertSame([4, 5, 5], [$away->seq, $resigned->seq, $this->lastSeq()]);

        // A write that changes nothing rolls back and spends no seq.
        $this->writer->edit($away, self::at('2026-12-20 00:00'), self::at('2026-12-31 00:00'));
        $this->writer->revoke($resigned, $this->ana);
        $this->assertSame(5, $this->lastSeq());
        $this->assertSame(4, $away->fresh()->seq);

        // Stored in UTC, to the second.
        $row = $this->db->table('delegations')->where('id', $away->id)->first();
        $this->assertSame('2026-12-20 05:00:00', $row->starts_at);
        $this->assertSame('2026-12-31 05:00:00', $row->ends_at);
        $this->assertSame('2026-12-14 15:12:00', $row->created_at);

        $token = Integration::factory()->create(['name' => 'Tesorería', 'abilities' => [Integration::DELEGATIONS_READ]])->issueToken();

        // changes (§7): pages in seq order, then the cursor stays put.
        $page = $this->read($token, 'changes', ['after' => '0', 'limit' => '2'])->assertOk();
        $this->assertSame([$back->id, $away->id], self::ids($page));
        $this->assertSame([3, 4], array_column($page->json('items'), 'seq'));
        $this->assertSame(4, $page->json('next_cursor'));
        $this->assertTrue($page->json('has_more'));
        $this->assertSame('2026-12-31T00:00:00-05:00', $page->json('items.1.ends_at'));

        $page = $this->read($token, 'changes', ['after' => '4', 'limit' => '2'])->assertOk();
        $this->assertSame([$resigned->id], self::ids($page));
        $this->assertSame(5, $page->json('next_cursor'));
        $this->assertFalse($page->json('has_more'));
        $this->assertSame('revoked', $page->json('items.0.status'));
        $this->assertSame('portal', $page->json('items.0.revoked_via'));
        $this->assertSame(['tenant_id' => self::TENANT, 'oid' => $this->luis->oid], $page->json('items.0.revoked_by'));
        $this->assertSame('2026-12-14T11:12:00-05:00', $page->json('items.0.revoked_at'));

        $this->read($token, 'changes', ['after' => '5', 'limit' => '2'])
            ->assertOk()
            ->assertExactJson(['items' => [], 'next_cursor' => 5, 'has_more' => false]);

        // active (§6): `at` in Tokyo time, compared as an instant over [starts_at, ends_at).
        $active = fn (string $at) => self::ids($this->read($token, 'active', [
            'tenant_id' => self::TENANT,
            'oid' => $this->ana->oid,
            'as' => 'principal',
            'at' => $at,
        ])->assertOk());

        $this->assertSame([], $active('2026-12-20T13:59:59+09:00'));
        $this->assertSame([$away->id], $active('2026-12-20T14:00:00+09:00'));
        $this->assertSame([$away->id], $active('2026-12-31T13:59:59+09:00'));
        $this->assertSame([], $active('2026-12-31T14:00:00+09:00'));

        // The revoked one is never in force.
        $this->assertSame([], self::ids($this->read($token, 'active', [
            'tenant_id' => self::TENANT,
            'oid' => $this->luis->oid,
            'as' => 'principal',
            'at' => '2026-12-22T09:30:00-05:00',
        ])->assertOk()));
    }

    /**
     * DirectorySync::store() writes `directory_entries` first and then calls
     * revokeForAccounts() inside its own transaction: the writer runs in a
     * savepoint. Nothing to revoke rolls the savepoint back (the counter
     * keeps its value) and the outer transaction still commits its own write.
     */
    public function test_revoking_inside_an_outer_transaction_uses_a_savepoint(): void
    {
        $company = Company::factory()->forTenant(self::TENANT, ['segurex.com'])->create();
        $away = $this->delegate($this->ana, $this->luis);
        $nobody = new Account(self::TENANT, '1d2e3f4a-0000-4000-8000-000000000006');

        DB::transaction(function () use ($company, $nobody) {
            DirectoryEntry::factory()->forCompany($company)->create(['azure_oid' => '2e3f4a5b-0000-4000-8000-000000000007']);

            $this->assertSame(0, $this->writer->revokeForAccounts([$nobody]));
            $this->assertSame(1, DB::transactionLevel());
            $this->assertSame(1, $this->lastSeq());
        });

        $this->assertTrue(DirectoryEntry::query()->where('azure_oid', '2e3f4a5b-0000-4000-8000-000000000007')->exists());
        $this->assertSame(1, $this->lastSeq());
        $this->assertSame(Delegation::STATUS_ACTIVE, $away->fresh()->status);

        // A savepoint rolled back, then a real revocation in the same outer transaction.
        DB::transaction(function () use ($company, $nobody) {
            DirectoryEntry::factory()->forCompany($company)->create(['azure_oid' => '3f4a5b6c-0000-4000-8000-000000000008']);

            $this->assertSame(0, $this->writer->revokeForAccounts([$nobody]));
            $this->assertSame(1, $this->writer->revokeForAccounts([$this->luis]));
        });

        $this->assertTrue(DirectoryEntry::query()->where('azure_oid', '3f4a5b6c-0000-4000-8000-000000000008')->exists());
        $away->refresh();
        $this->assertSame(Delegation::STATUS_REVOKED, $away->status);
        $this->assertSame(Delegation::VIA_DIRECTORY_SYNC, $away->revoked_via);
        $this->assertNull($away->revokedBy());
        $this->assertSame([2, 2], [$away->seq, $this->lastSeq()]);

        // The outer transaction failing takes the revocation back with it.
        $other = $this->delegate($this->marta, $this->ana);

        try {
            DB::transaction(function () {
                $this->assertSame(1, $this->writer->revokeForAccounts([$this->marta]));

                throw new RuntimeException('The directory copy failed.');
            });
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame(Delegation::STATUS_ACTIVE, $other->fresh()->status);
        $this->assertSame(3, $other->fresh()->seq);
        $this->assertSame(3, $this->lastSeq());
    }

    public function test_the_directory_copy_revokes_the_delegations_of_a_disabled_account(): void
    {
        config(['services.microsoft.client_id' => 'client-id', 'services.microsoft.client_secret' => 'client-secret']);
        Http::preventStrayRequests();

        $company = Company::factory()->forTenant(self::TENANT, ['segurex.com'])->create();
        $ana = DirectoryEntry::factory()->forCompany($company)->create(['azure_oid' => $this->ana->oid, 'synced_at' => now()->subDay()]);
        $luis = DirectoryEntry::factory()->forCompany($company)->create(['azure_oid' => $this->luis->oid, 'synced_at' => now()->subDay()]);
        $away = $this->delegate($this->ana, $this->luis);
        $standsIn = $this->delegate($this->luis, $this->ana);
        $lastSeq = $this->lastSeq();

        $graphUser = fn (DirectoryEntry $entry, bool $enabled) => [
            'id' => $entry->azure_oid,
            'displayName' => $entry->display_name,
            'mail' => 'persona.'.substr($entry->azure_oid, 0, 8).'@segurex.com',
            'userPrincipalName' => 'persona.'.substr($entry->azure_oid, 0, 8).'@segurex.com',
            'accountEnabled' => $enabled,
            'userType' => 'Member',
        ];

        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'token-'.self::TENANT, 'expires_in' => 3600]),
            'graph.microsoft.com/*' => fn (Request $request) => Str::contains((string) ($request->header('Authorization')[0] ?? ''), self::TENANT)
                ? Http::response(['value' => [$graphUser($ana, false), $graphUser($luis, true)]])
                : Http::response(['value' => []]),
        ]);
        $this->travel(1)->hour();

        $result = $this->app->make(DirectorySync::class)->run();

        $this->assertSame([], $result->failedTenants);
        $this->assertFalse(DirectoryEntry::query()->where('azure_oid', $this->ana->oid)->exists());
        $this->assertTrue(DirectoryEntry::query()->where('azure_oid', $this->luis->oid)->exists());

        foreach ([$away, $standsIn] as $delegation) {
            $delegation->refresh();
            $this->assertSame(Delegation::STATUS_REVOKED, $delegation->status);
            $this->assertSame(Delegation::VIA_DIRECTORY_SYNC, $delegation->revoked_via);
            $this->assertNull($delegation->revokedBy());
            $this->assertTrue($delegation->revoked_at->equalTo(now()));
        }

        $this->assertSame([$lastSeq + 1, $lastSeq + 2], [$away->seq, $standsIn->seq]);
        $this->assertSame($lastSeq + 2, DelegationSequence::current());

        // A second run removes nobody: no seq is spent.
        $this->app->make(DirectorySync::class)->run();
        $this->assertSame($lastSeq + 2, DelegationSequence::current());
    }

    /**
     * Contract §2.4: two overlapping delegations of one pair are refused.
     * DelegationWriter reads the overlap after the counter lock, so a second
     * connection that writes the same pair while the first one has not
     * committed waits on that lock (here it gives up after one second)
     * instead of reading a table without the first row. Once the first
     * commits, the second sees the row and is refused; no `seq` is spent.
     */
    public function test_an_overlap_of_the_same_pair_waits_on_the_counter_lock(): void
    {
        $second = self::CONNECTION.'_second';
        config(['database.connections.'.$second => config('database.connections.'.self::CONNECTION)]);
        DB::connection($second)->statement('SET SESSION innodb_lock_wait_timeout = 1');

        $this->db->beginTransaction();

        try {
            $first = $this->delegate($this->ana, $this->luis);

            DB::setDefaultConnection($second);

            try {
                $this->delegate($this->ana, $this->luis, '2026-12-22 00:00', '2026-12-30 00:00');
                $this->fail('The second write should wait on the counter lock.');
            } catch (QueryException $waited) {
                // 1205: Lock wait timeout exceeded.
                $this->assertSame(1205, $waited->errorInfo[1] ?? null, $waited->getMessage());
            } finally {
                DB::setDefaultConnection(self::CONNECTION);
            }

            $this->db->commit();
        } finally {
            if ($this->db->transactionLevel() > 0) {
                $this->db->rollBack();
            }
        }

        DB::setDefaultConnection($second);

        try {
            $this->delegate($this->ana, $this->luis, '2026-12-22 00:00', '2026-12-30 00:00');
            $this->fail('The overlap should be refused once the first write is committed.');
        } catch (OverlappingDelegation $refused) {
            $this->assertSame($first->id, $refused->existing->id);
        } finally {
            DB::setDefaultConnection(self::CONNECTION);
            DB::purge($second);
        }

        $this->assertSame(1, $this->lastSeq());
        $this->assertSame(1, Delegation::query()->count());

        // Back to back is not an overlap (§5.3).
        $next = $this->delegate($this->ana, $this->luis, '2027-01-05 00:00', '2027-01-10 00:00');
        $this->assertSame(2, $next->seq);
    }
}
