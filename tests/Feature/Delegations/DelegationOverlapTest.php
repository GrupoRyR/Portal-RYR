<?php

namespace Tests\Feature\Delegations;

use App\Delegations\Account;
use App\Delegations\DelegationSequence;
use App\Delegations\DelegationWriter;
use App\Delegations\OverlappingDelegation;
use App\Models\Delegation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * docs/contrato-suplencias.md §2.4: the portal refuses a delegation that
 * overlaps in time another active one with the same principal and the same
 * substitute. App\Delegations\DelegationWriter checks it after taking the
 * counter lock, so two simultaneous writes of the same pair cannot both pass.
 */
class DelegationOverlapTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '6f1c2a9e-0000-4000-8000-000000000001';

    private const OTHER_TENANT = '6f1c2a9e-0000-4000-8000-000000000009';

    private Account $ana;

    private Account $luis;

    private Account $marta;

    private DelegationWriter $writer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:12', 'America/Bogota'));
        $this->ana = new Account(self::TENANT, '0b7d5e3a-0000-4000-8000-000000000002');
        $this->luis = new Account(self::TENANT, '5c2e8d14-0000-4000-8000-000000000003');
        $this->marta = new Account(self::OTHER_TENANT, '7a1b2c3d-0000-4000-8000-000000000004');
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

    public function test_an_overlapping_active_delegation_of_the_same_pair_is_refused_and_spends_no_seq(): void
    {
        $existing = $this->create();

        foreach ([
            ['2026-12-19 00:00', '2026-12-21 00:00'],
            ['2027-01-04 23:59', '2027-01-10 00:00'],
            ['2026-12-22 00:00', '2026-12-23 00:00'],
            ['2026-12-01 00:00', '2027-02-01 00:00'],
        ] as [$from, $until]) {
            try {
                $this->create(from: $from, until: $until);
                $this->fail("{$from} – {$until} overlaps and should have been refused.");
            } catch (OverlappingDelegation $refused) {
                $this->assertSame($existing->id, $refused->existing->id);
            }
        }

        $this->assertSame(1, Delegation::query()->count());
        $this->assertSame(1, DelegationSequence::current());
    }

    public function test_back_to_back_intervals_do_not_overlap(): void
    {
        $this->create();

        // [starts_at, ends_at) is half-open (§5.3): one ends where the next starts.
        $after = $this->create(from: '2027-01-05 00:00', until: '2027-01-10 00:00');
        $before = $this->create(from: '2026-12-15 00:00', until: '2026-12-20 00:00');

        $this->assertSame([2, 3], [$after->seq, $before->seq]);
    }

    public function test_revoked_delegations_and_other_pairs_never_overlap(): void
    {
        $this->writer->revoke($this->create(), $this->ana);

        $this->create();
        // Two substitutes at once for one principal (§2.4).
        $this->create($this->ana, $this->marta);
        // The same two accounts the other way round are another pair.
        $this->create($this->luis, $this->ana);

        $this->assertSame(3, Delegation::query()->where('status', Delegation::STATUS_ACTIVE)->count());
    }

    public function test_an_edit_into_another_delegation_of_the_pair_is_refused(): void
    {
        $first = $this->create();
        $second = $this->create(from: '2027-01-10 00:00', until: '2027-01-20 00:00');

        // Its own interval is never an overlap.
        $moved = $this->writer->edit($first, self::at('2026-12-21 00:00'), self::at('2027-01-06 00:00'));
        $this->assertSame(3, $moved->seq);

        try {
            $this->writer->edit($first, self::at('2026-12-21 00:00'), self::at('2027-01-11 00:00'));
            $this->fail('The edit overlaps the second delegation.');
        } catch (OverlappingDelegation $refused) {
            $this->assertSame($second->id, $refused->existing->id);
        }

        $this->assertTrue($first->fresh()->ends_at->equalTo(self::at('2027-01-06 00:00')));
        $this->assertSame(3, DelegationSequence::current());
    }

    public function test_the_overlap_is_read_after_the_counter_lock(): void
    {
        $this->create();

        $log = [];
        Event::listen(TransactionBeginning::class, function () use (&$log) {
            $log[] = 'begin';
        });
        DB::listen(function (QueryExecuted $query) use (&$log) {
            $log[] = $query->sql;
        });

        $this->create(from: '2027-01-05 00:00', until: '2027-01-10 00:00');

        $begin = array_search('begin', $log, true);
        $this->assertNotFalse($begin);
        $this->assertStringContainsString('from "delegation_sequence"', $log[$begin + 1]);

        $overlap = collect($log)->search(fn (string $sql) => str_starts_with($sql, 'select') && str_contains($sql, 'from "delegations"') && str_contains($sql, '"ends_at" >'));
        $insert = collect($log)->search(fn (string $sql) => str_starts_with($sql, 'insert into "delegations"'));

        $this->assertNotFalse($overlap, 'No overlap query was run.');
        $this->assertGreaterThan($begin + 1, $overlap);
        $this->assertLessThan($insert, $overlap);
    }
}
