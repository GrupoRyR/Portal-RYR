<?php

namespace Tests\Feature\Delegations;

use App\Delegations\Account;
use App\Delegations\DelegationSequence;
use App\Delegations\DelegationWriter;
use App\Models\Delegation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

/**
 * Every write of a delegation goes through App\Delegations\DelegationWriter
 * (docs/contrato-suplencias.md §5): a new global `seq` in the same
 * transaction, taken from a counter row locked with SELECT … FOR UPDATE, so
 * a lower `seq` is never committed after a higher one (§5.2, note).
 */
class DelegationWriterTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '6f1c2a9e-0000-4000-8000-000000000001';

    private const OTHER_TENANT = '6f1c2a9e-0000-4000-8000-000000000009';

    private Account $ana;

    private Account $luis;

    private Account $marta;

    private Account $admin;

    private DelegationWriter $writer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:12', 'America/Bogota'));
        $this->ana = new Account(self::TENANT, '0b7d5e3a-0000-4000-8000-000000000002');
        $this->luis = new Account(self::TENANT, '5c2e8d14-0000-4000-8000-000000000003');
        $this->marta = new Account(self::OTHER_TENANT, '7a1b2c3d-0000-4000-8000-000000000004');
        $this->admin = new Account(self::TENANT, '9e8d7c6b-0000-4000-8000-000000000005');
        $this->writer = $this->app->make(DelegationWriter::class);
    }

    private static function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'America/Bogota');
    }

    private function create(?Account $principal = null, ?Account $substitute = null, string $from = '2026-12-20 00:00', string $until = '2027-01-05 00:00'): Delegation
    {
        return $this->writer->create($principal ?? $this->ana, $substitute ?? $this->luis, self::at($from), self::at($until), $principal ?? $this->ana);
    }

    public function test_creating_stores_both_accounts_the_utc_instants_and_the_first_seq(): void
    {
        $delegation = $this->writer->create(
            new Account(strtoupper(self::TENANT), strtoupper($this->ana->oid)),
            $this->marta,
            self::at('2026-12-20 00:00'),
            CarbonImmutable::parse('2027-01-05T05:00:00Z'),
            $this->admin,
        );

        $this->assertMatchesRegularExpression('/\Adlg_[0-9A-HJKMNP-TV-Z]{26}\z/', $delegation->id);
        $this->assertSame(1, $delegation->seq);
        $this->assertSame(Delegation::STATUS_ACTIVE, $delegation->status);

        $row = (array) DB::table('delegations')->where('id', $delegation->id)->sole();
        $this->assertSame([
            'principal_tenant_id' => self::TENANT,
            'principal_oid' => $this->ana->oid,
            'substitute_tenant_id' => self::OTHER_TENANT,
            'substitute_oid' => $this->marta->oid,
            'created_by_tenant_id' => self::TENANT,
            'created_by_oid' => $this->admin->oid,
            'revoked_at' => null,
            'revoked_by_tenant_id' => null,
            'revoked_by_oid' => null,
            'revoked_via' => null,
        ], array_intersect_key($row, array_flip([
            'principal_tenant_id', 'principal_oid', 'substitute_tenant_id', 'substitute_oid',
            'created_by_tenant_id', 'created_by_oid', 'revoked_by_tenant_id', 'revoked_by_oid', 'revoked_via', 'revoked_at',
        ])));

        // Stored in UTC (contract §5.3), whatever zone the instant came in.
        $this->assertSame('2026-12-20 05:00:00', $row['starts_at']);
        $this->assertSame('2027-01-05 05:00:00', $row['ends_at']);
        $this->assertSame('2026-12-14 15:12:00', $row['created_at']);

        // And read back as the same instants.
        $fresh = Delegation::query()->findOrFail($delegation->id);
        $this->assertTrue($fresh->starts_at->equalTo(self::at('2026-12-20 00:00')));
        $this->assertTrue($fresh->ends_at->equalTo(self::at('2027-01-05 00:00')));
        $this->assertTrue($fresh->created_at->equalTo(now()));
        $this->assertTrue($fresh->principal()->equals($this->ana));
        $this->assertTrue($fresh->substitute()->equals($this->marta));
        $this->assertTrue($fresh->createdBy()->equals($this->admin));
        $this->assertNull($fresh->revokedBy());
    }

    public function test_every_create_edit_and_revocation_gets_a_higher_seq(): void
    {
        $first = $this->create();
        $second = $this->create($this->luis, $this->marta);
        $this->assertSame([1, 2], [$first->seq, $second->seq]);

        $edited = $this->writer->edit($first, self::at('2026-12-21 00:00'), self::at('2027-01-05 00:00'));
        $this->assertSame(3, $edited->seq);
        $this->assertTrue($edited->starts_at->equalTo(self::at('2026-12-21 00:00')));

        $revoked = $this->writer->revoke($second, $this->luis);
        $this->assertSame(4, $revoked->seq);

        $this->assertSame(1, $this->writer->revokeForAccounts([$this->ana]));
        $this->assertSame(5, $first->fresh()->seq);

        $this->assertSame(5, DelegationSequence::current());
        $this->assertSame([5, 4], Delegation::query()->orderByDesc('seq')->pluck('seq')->all());
    }

    public function test_an_edit_that_changes_nothing_keeps_the_seq(): void
    {
        $delegation = $this->create();

        $same = $this->writer->edit($delegation, self::at('2026-12-20 00:00'), CarbonImmutable::parse('2027-01-05T05:00:00Z'));

        $this->assertSame(1, $same->seq);
        $this->assertSame(1, DelegationSequence::current());
    }

    public function test_revoking_from_the_portal_records_who_when_and_the_portal_channel(): void
    {
        $delegation = $this->create();
        $this->travel(5)->minutes();

        // The substitute resigning is a revocation too (contract §2.3).
        $revoked = $this->writer->revoke($delegation, $this->luis);

        $this->assertSame(Delegation::STATUS_REVOKED, $revoked->status);
        $this->assertSame(Delegation::VIA_PORTAL, $revoked->revoked_via);
        $this->assertTrue($revoked->revokedBy()->equals($this->luis));
        $this->assertTrue($revoked->revoked_at->equalTo(now()));
        $this->assertSame('2026-12-14 15:17:00', DB::table('delegations')->value('revoked_at'));
    }

    public function test_a_revoked_delegation_is_final(): void
    {
        $delegation = $this->writer->revoke($this->create(), $this->ana);

        // Revoking again changes nothing.
        $again = $this->writer->revoke($delegation, $this->admin);
        $this->assertSame(2, $again->seq);
        $this->assertTrue($again->revokedBy()->equals($this->ana));

        $this->expectException(LogicException::class);
        $this->writer->edit($delegation, self::at('2026-12-21 00:00'), self::at('2027-01-05 00:00'));
    }

    public function test_a_revocation_seen_through_a_stale_copy_is_not_overwritten(): void
    {
        $stale = $this->create();
        $this->writer->revoke(Delegation::query()->findOrFail($stale->id), $this->ana);

        $this->expectException(LogicException::class);

        try {
            $this->writer->edit($stale, self::at('2026-12-21 00:00'), self::at('2027-01-05 00:00'));
        } finally {
            $this->assertSame(Delegation::STATUS_REVOKED, $stale->fresh()->status);
            $this->assertSame(2, DelegationSequence::current());
        }
    }

    public function test_the_directory_revokes_active_delegations_of_an_account_as_principal_or_substitute(): void
    {
        $asPrincipal = $this->create($this->ana, $this->luis);
        $asSubstitute = $this->create($this->marta, $this->ana);
        $alreadyRevoked = $this->writer->revoke($this->create($this->ana, $this->marta, '2027-02-01 00:00', '2027-02-10 00:00'), $this->ana);
        $other = $this->create($this->luis, $this->marta);
        $this->travel(1)->hour();

        $this->assertSame(2, $this->writer->revokeForAccounts([$this->ana]));

        foreach ([$asPrincipal, $asSubstitute] as $delegation) {
            $delegation->refresh();
            $this->assertSame(Delegation::STATUS_REVOKED, $delegation->status);
            $this->assertSame(Delegation::VIA_DIRECTORY_SYNC, $delegation->revoked_via);
            $this->assertNull($delegation->revokedBy());
            $this->assertNull($delegation->revoked_by_tenant_id);
            $this->assertTrue($delegation->revoked_at->equalTo(now()));
        }

        $this->assertSame([6, 7], [$asPrincipal->seq, $asSubstitute->seq]);
        $this->assertSame(Delegation::VIA_PORTAL, $alreadyRevoked->fresh()->revoked_via);
        $this->assertSame(4, $alreadyRevoked->fresh()->seq);
        $this->assertSame(Delegation::STATUS_ACTIVE, $other->fresh()->status);

        // The same account in another tenant is another account.
        $this->assertSame(0, $this->writer->revokeForAccounts([new Account(self::OTHER_TENANT, $this->luis->oid)]));
        $this->assertSame(0, $this->writer->revokeForAccounts([]));
        $this->assertSame(7, DelegationSequence::current());
    }

    public function test_principal_and_substitute_must_be_two_accounts_and_the_interval_not_empty(): void
    {
        foreach ([
            fn () => $this->create($this->ana, new Account(strtoupper(self::TENANT), $this->ana->oid)),
            fn () => $this->create(from: '2027-01-05 00:00', until: '2027-01-05 00:00'),
            fn () => $this->create(from: '2027-01-06 00:00', until: '2027-01-05 00:00'),
            fn () => $this->writer->edit($this->create(), self::at('2027-01-05 00:00'), self::at('2027-01-04 00:00')),
        ] as $index => $write) {
            try {
                $write();
                $this->fail("Write {$index} should have been refused.");
            } catch (InvalidArgumentException) {
                // Refused.
            }
        }

        // Only the delegation created for the last edit, untouched.
        $this->assertSame(1, Delegation::query()->count());
        $this->assertSame(1, DelegationSequence::current());
    }

    public function test_the_counter_row_is_locked_first_in_every_write_transaction(): void
    {
        $writes = [
            'create' => fn () => $this->create(),
            'edit' => fn () => $this->writer->edit(Delegation::query()->firstOrFail(), self::at('2026-12-22 00:00'), self::at('2027-01-05 00:00')),
            'revoke' => fn () => $this->writer->revoke(Delegation::query()->firstOrFail(), $this->ana),
            'directory' => fn () => $this->writer->revokeForAccounts([$this->luis]),
        ];

        $this->create($this->luis, $this->marta);

        foreach ($writes as $name => $write) {
            $log = [];
            Event::listen(TransactionBeginning::class, function () use (&$log) {
                $log[] = 'begin';
            });
            DB::listen(function (QueryExecuted $query) use (&$log) {
                $log[] = $query->sql;
            });

            $write();

            $first = $log[array_search('begin', $log, true) + 1] ?? '';
            $this->assertStringContainsString('from "delegation_sequence" where "id" = ?', $first, "{$name}: {$first}");
            Event::forget(TransactionBeginning::class);
            Event::forget(QueryExecuted::class);
        }

        $this->assertSame(5, DelegationSequence::current());
    }

    /**
     * SQLite ignores FOR UPDATE (it already allows one writer at a time);
     * production is MariaDB, where the lock is what keeps `seq` in commit
     * order. The query is only compiled, never run against MySQL.
     */
    public function test_the_counter_lock_is_select_for_update_on_mysql(): void
    {
        $sql = DelegationSequence::lockQuery(DB::connection('mysql'))->toSql();

        $this->assertSame('select * from `delegation_sequence` where `id` = ? limit 1 for update', $sql);
    }
}
