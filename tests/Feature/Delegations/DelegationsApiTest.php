<?php

namespace Tests\Feature\Delegations;

use App\Delegations\Account;
use App\Delegations\DelegationWriter;
use App\Models\Delegation;
use App\Models\Integration;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The two reads of docs/contrato-suplencias.md (ability `delegations:read`):
 * GET /api/v1/delegations/active (§6) and GET /api/v1/delegations/changes
 * (§7), with the errors of §10. Only invented GUIDs (§9, point 4).
 */
class DelegationsApiTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '6f1c2a9e-0000-4000-8000-000000000001';

    private const OTHER_TENANT = '6f1c2a9e-0000-4000-8000-000000000009';

    private Account $ana;

    private Account $luis;

    private Account $marta;

    private Account $admin;

    private DelegationWriter $writer;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:12', 'America/Bogota'));
        $this->ana = new Account(self::TENANT, '0b7d5e3a-0000-4000-8000-000000000002');
        $this->luis = new Account(self::TENANT, '5c2e8d14-0000-4000-8000-000000000003');
        $this->marta = new Account(self::OTHER_TENANT, '7a1b2c3d-0000-4000-8000-000000000004');
        $this->admin = new Account(self::TENANT, '9e8d7c6b-0000-4000-8000-000000000005');
        $this->writer = $this->app->make(DelegationWriter::class);
        $this->token = $this->integration([Integration::DELEGATIONS_READ]);
    }

    /**
     * @param  list<string>  $abilities
     * @param  array<string, mixed>  $attributes
     */
    private function integration(array $abilities, array $attributes = []): string
    {
        return Integration::factory()->create(['name' => 'Tesorería', 'abilities' => $abilities, ...$attributes])->issueToken();
    }

    private static function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'America/Bogota');
    }

    private function delegate(Account $principal, Account $substitute, string $from = '2026-12-20 00:00', string $until = '2027-01-05 00:00', ?Account $by = null): Delegation
    {
        return $this->writer->create($principal, $substitute, self::at($from), self::at($until), $by ?? $principal);
    }

    /**
     * @param  array<string, string>  $query
     * @param  array<string, string>  $server
     */
    private function read(string $endpoint, array $query = [], ?string $token = null, array $server = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withServerVariables($server)->get(
            '/api/v1/delegations/'.$endpoint.($query === [] ? '' : '?'.http_build_query($query)),
            ['Authorization' => 'Bearer '.($token ?? $this->token)],
        );
    }

    /**
     * @param  array<string, string>  $query
     */
    private function active(Account $account, string $as, ?string $at = null, array $query = []): TestResponse
    {
        return $this->read('active', [
            'tenant_id' => $account->tenantId,
            'oid' => $account->oid,
            'as' => $as,
            ...($at === null ? [] : ['at' => $at]),
            ...$query,
        ]);
    }

    /**
     * @return list<string>
     */
    private static function ids(TestResponse $response): array
    {
        return array_column($response->json('items'), 'id');
    }

    // --- Access ---------------------------------------------------------------

    public function test_both_reads_need_a_live_token(): void
    {
        foreach (['active', 'changes?after=0'] as $endpoint) {
            $this->getJson('/api/v1/delegations/'.$endpoint)->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
            $this->get('/api/v1/delegations/'.$endpoint, ['Authorization' => 'Bearer ryr_not-a-token'])->assertUnauthorized();
        }

        Integration::query()->sole()->revoke();
        $this->read('changes', ['after' => '0'])->assertUnauthorized();
    }

    public function test_a_token_without_delegations_read_gets_403_even_with_work_write(): void
    {
        $token = $this->integration([Integration::WORK_WRITE, Integration::CATALOG_READ, Integration::KPIS_WRITE, Integration::STATUS_WRITE]);

        $this->read('active', ['tenant_id' => self::TENANT, 'oid' => $this->ana->oid, 'as' => 'principal'], $token)->assertForbidden();
        $this->read('changes', ['after' => '0'], $token)->assertForbidden()->assertJsonStructure(['message']);
    }

    public function test_a_token_with_work_write_and_delegations_read_reads(): void
    {
        $token = $this->integration([Integration::WORK_WRITE, Integration::DELEGATIONS_READ]);

        $this->read('changes', ['after' => '0'], $token)->assertOk();
    }

    public function test_only_from_an_allowed_ip(): void
    {
        $token = $this->integration([Integration::DELEGATIONS_READ], ['allowed_ips' => ['10.0.0.5']]);

        $this->read('changes', ['after' => '0'], $token, ['REMOTE_ADDR' => '10.0.0.6'])->assertForbidden();
        $this->read('changes', ['after' => '0'], $token, ['REMOTE_ADDR' => '10.0.0.5'])->assertOk();
    }

    public function test_reads_count_in_the_rate_limit_of_the_token(): void
    {
        $this->read('changes', ['after' => '0'])
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', (string) Integration::REQUESTS_PER_MINUTE)
            ->assertHeader('X-RateLimit-Remaining', (string) (Integration::REQUESTS_PER_MINUTE - 1));
    }

    // --- The resource (§5) ------------------------------------------------------

    public function test_a_delegation_has_exactly_the_fields_of_the_contract_in_bogota_time(): void
    {
        $delegation = $this->delegate($this->ana, $this->luis);

        $this->active($this->luis, 'substitute', '2026-12-22T09:30:00-05:00')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson(['items' => [[
                'id' => $delegation->id,
                'principal' => ['tenant_id' => self::TENANT, 'oid' => $this->ana->oid],
                'substitute' => ['tenant_id' => self::TENANT, 'oid' => $this->luis->oid],
                'starts_at' => '2026-12-20T00:00:00-05:00',
                'ends_at' => '2027-01-05T00:00:00-05:00',
                'status' => 'active',
                'created_by' => ['tenant_id' => self::TENANT, 'oid' => $this->ana->oid],
                'created_at' => '2026-12-14T10:12:00-05:00',
                'revoked_by' => null,
                'revoked_at' => null,
                'revoked_via' => null,
                'seq' => 1,
            ]]]);

        // Stored in UTC, answered in Bogotá time with its offset.
        $this->assertSame('2026-12-20 05:00:00', DB::table('delegations')->value('starts_at'));
    }

    public function test_revocations_carry_who_when_and_the_channel(): void
    {
        $resigned = $this->delegate($this->ana, $this->luis);
        $gone = $this->delegate($this->marta, $this->ana);
        $this->travel(90)->minutes();
        $this->writer->revoke($resigned, $this->luis);
        $this->writer->revokeForAccounts([$this->marta]);

        $items = collect($this->read('changes', ['after' => '2'])->assertOk()->json('items'))->keyBy('id');

        $this->assertSame([
            'status' => 'revoked',
            'revoked_by' => ['tenant_id' => self::TENANT, 'oid' => $this->luis->oid],
            'revoked_at' => '2026-12-14T11:42:00-05:00',
            'revoked_via' => 'portal',
            'seq' => 3,
        ], collect($items[$resigned->id])->only(['status', 'revoked_by', 'revoked_at', 'revoked_via', 'seq'])->all());

        $this->assertSame([
            'status' => 'revoked',
            'revoked_by' => null,
            'revoked_at' => '2026-12-14T11:42:00-05:00',
            'revoked_via' => 'directory_sync',
            'seq' => 4,
        ], collect($items[$gone->id])->only(['status', 'revoked_by', 'revoked_at', 'revoked_via', 'seq'])->all());
    }

    // --- Active at a moment (§6) ------------------------------------------------

    public function test_active_as_principal_lists_who_stands_in_for_the_account(): void
    {
        $luis = $this->delegate($this->ana, $this->luis);
        $marta = $this->delegate($this->ana, $this->marta, '2026-12-21 00:00', '2026-12-28 00:00', $this->admin);
        $this->delegate($this->luis, $this->ana);
        $this->delegate($this->ana, $this->admin, '2027-01-10 00:00', '2027-01-20 00:00');

        $response = $this->active($this->ana, 'principal', '2026-12-22T09:30:00-05:00')->assertOk();

        $this->assertSame([$luis->id, $marta->id], self::ids($response));
    }

    public function test_active_as_substitute_lists_whom_the_account_stands_in_for(): void
    {
        $forAna = $this->delegate($this->ana, $this->marta);
        $forLuis = $this->delegate($this->luis, $this->marta);
        $this->delegate($this->marta, $this->ana);

        $response = $this->active($this->marta, 'substitute', '2026-12-22T09:30:00-05:00')->assertOk();

        $this->assertSame([$forAna->id, $forLuis->id], self::ids($response));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function instants(): array
    {
        return [
            'a second before it starts' => ['2026-12-19T23:59:59-05:00', false],
            'the instant it starts' => ['2026-12-20T00:00:00-05:00', true],
            'the start, written in UTC' => ['2026-12-20T05:00:00Z', true],
            'the start, written in Madrid' => ['2026-12-20T06:00:00+01:00', true],
            'half a second before it starts' => ['2026-12-19T23:59:59.5-05:00', false],
            'a second before it ends' => ['2027-01-04T23:59:59-05:00', true],
            'half a second before it ends' => ['2027-01-04T23:59:59.5-05:00', true],
            'the instant it ends' => ['2027-01-05T00:00:00-05:00', false],
            'the end, written in UTC' => ['2027-01-05T05:00:00Z', false],
            'after it ends' => ['2027-01-06T00:00:00-05:00', false],
            'without seconds' => ['2026-12-22T09:30-05:00', true],
        ];
    }

    #[DataProvider('instants')]
    public function test_the_interval_is_half_open_and_compared_as_instants(string $at, bool $inForce): void
    {
        $delegation = $this->delegate($this->ana, $this->luis);

        $response = $this->active($this->ana, 'principal', $at)->assertOk();

        $this->assertSame($inForce ? [$delegation->id] : [], self::ids($response));
    }

    public function test_without_at_it_answers_for_now(): void
    {
        $delegation = $this->delegate($this->ana, $this->luis);

        $this->assertSame([], self::ids($this->active($this->ana, 'principal')->assertOk()));

        $this->travelTo(self::at('2026-12-20 00:00'));
        $this->assertSame([$delegation->id], self::ids($this->active($this->ana, 'principal')->assertOk()));

        $this->travelTo(self::at('2027-01-05 00:00'));
        $this->assertSame([], self::ids($this->active($this->ana, 'principal')->assertOk()));
    }

    public function test_none_in_force_is_an_empty_list_never_404(): void
    {
        $this->active($this->ana, 'principal', '2026-12-22T09:30:00-05:00')
            ->assertOk()
            ->assertExactJson(['items' => []]);
    }

    public function test_revoked_delegations_and_other_accounts_are_left_out(): void
    {
        $this->writer->revoke($this->delegate($this->ana, $this->luis), $this->ana);
        $this->delegate(new Account(self::OTHER_TENANT, $this->ana->oid), $this->luis);
        $this->delegate($this->luis, $this->marta);

        $this->active($this->ana, 'principal', '2026-12-22T09:30:00-05:00')->assertOk()->assertExactJson(['items' => []]);
        $this->active($this->luis, 'substitute', '2026-12-22T09:30:00-05:00')->assertOk()->assertJsonCount(1, 'items');
    }

    public function test_delegations_are_never_inherited_in_chains(): void
    {
        // Luis stands in for Ana, Marta stands in for Luis.
        $anaToLuis = $this->delegate($this->ana, $this->luis);
        $luisToMarta = $this->delegate($this->luis, $this->marta);

        $this->assertSame([$luisToMarta->id], self::ids($this->active($this->marta, 'substitute', '2026-12-22T09:30:00-05:00')));
        $this->assertSame([$anaToLuis->id], self::ids($this->active($this->ana, 'principal', '2026-12-22T09:30:00-05:00')));
    }

    public function test_guids_in_upper_case_are_the_same_account(): void
    {
        $delegation = $this->delegate($this->ana, $this->luis);

        $response = $this->read('active', [
            'tenant_id' => strtoupper(self::TENANT),
            'oid' => strtoupper($this->luis->oid),
            'as' => 'substitute',
            'at' => '2026-12-22T09:30:00-05:00',
        ])->assertOk();

        $this->assertSame([$delegation->id], self::ids($response));
    }

    /**
     * @return array<string, array{0: array<string, string|null>, 1: string}>
     */
    public static function invalidActiveQueries(): array
    {
        return [
            'at without a zone' => [['at' => '2026-12-22T09:30:00'], 'at'],
            'at as a date' => [['at' => '2026-12-22'], 'at'],
            'at with a plus sign not encoded' => [['at' => '2026-12-22T09:30:00 05:00'], 'at'],
            'at that is not a date' => [['at' => 'mañana'], 'at'],
            'at on a day that does not exist' => [['at' => '2026-02-30T09:30:00-05:00'], 'at'],
            'no tenant' => [['tenant_id' => null], 'tenant_id'],
            'a tenant that is not a GUID' => [['tenant_id' => 'segurex'], 'tenant_id'],
            'no oid' => [['oid' => null], 'oid'],
            'an email as oid' => [['oid' => 'ana@segurex.com'], 'oid'],
            'no role' => [['as' => null], 'as'],
            'another role' => [['as' => 'creator'], 'as'],
        ];
    }

    /**
     * @param  array<string, string|null>  $override
     */
    #[DataProvider('invalidActiveQueries')]
    public function test_invalid_active_queries_answer_422_naming_the_parameter(array $override, string $parameter): void
    {
        $query = array_filter([
            'tenant_id' => self::TENANT,
            'oid' => $this->ana->oid,
            'as' => 'principal',
            ...$override,
        ], fn (?string $value) => $value !== null);

        $this->read('active', $query)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$parameter])
            ->assertJsonStructure(['message', 'errors']);
    }

    public function test_parameters_sent_as_lists_are_refused(): void
    {
        $this->read('active', ['tenant_id' => [self::TENANT], 'oid' => $this->ana->oid, 'as' => 'principal'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tenant_id']);
        $this->read('changes', ['after' => ['0']])->assertUnprocessable()->assertJsonValidationErrors(['after']);
    }

    // --- Changes (§7) -----------------------------------------------------------

    public function test_the_first_load_brings_every_row_in_seq_order_in_its_current_state(): void
    {
        $first = $this->delegate($this->ana, $this->luis);
        $second = $this->delegate($this->luis, $this->marta);
        $this->writer->edit($first, self::at('2026-12-20 00:00'), self::at('2026-12-31 00:00'));

        $response = $this->read('changes', ['after' => '0'])->assertOk();

        $this->assertSame([$second->id, $first->id], self::ids($response));
        $this->assertSame([2, 3], array_column($response->json('items'), 'seq'));
        $this->assertSame('2026-12-31T00:00:00-05:00', $response->json('items.1.ends_at'));
        $this->assertSame(3, $response->json('next_cursor'));
        $this->assertFalse($response->json('has_more'));
    }

    public function test_pages_follow_next_cursor_while_has_more(): void
    {
        $rows = [
            $this->delegate($this->ana, $this->luis),
            $this->delegate($this->luis, $this->marta),
            $this->delegate($this->marta, $this->ana),
        ];

        $page = $this->read('changes', ['after' => '0', 'limit' => '2'])->assertOk();
        $this->assertSame([$rows[0]->id, $rows[1]->id], self::ids($page));
        $this->assertSame(2, $page->json('next_cursor'));
        $this->assertTrue($page->json('has_more'));

        $page = $this->read('changes', ['after' => '2', 'limit' => '2'])->assertOk();
        $this->assertSame([$rows[2]->id], self::ids($page));
        $this->assertSame(3, $page->json('next_cursor'));
        $this->assertFalse($page->json('has_more'));

        // Exactly a page left: has_more is false at once.
        $this->read('changes', ['after' => '1', 'limit' => '2'])->assertOk()->assertJson(['next_cursor' => 3, 'has_more' => false]);
    }

    public function test_without_new_changes_the_cursor_stays_where_it_was(): void
    {
        $this->delegate($this->ana, $this->luis);

        foreach (['1', '1041', '999999999999999999'] as $after) {
            $this->read('changes', ['after' => $after])
                ->assertOk()
                ->assertExactJson(['items' => [], 'next_cursor' => (int) $after, 'has_more' => false]);
        }

        $this->read('changes', ['after' => '0'])->assertOk()->assertJson(['next_cursor' => 1]);
    }

    public function test_seq_may_have_gaps(): void
    {
        $first = $this->delegate($this->ana, $this->luis);
        DB::table('delegation_sequence')->update(['last_seq' => 1041]);
        $second = $this->delegate($this->luis, $this->marta);

        $response = $this->read('changes', ['after' => '1'])->assertOk();

        $this->assertSame([$second->id], self::ids($response));
        $this->assertSame(1042, $response->json('next_cursor'));
        $this->assertSame([1, 1042], [$first->seq, $second->seq]);
    }

    public function test_the_page_size_is_100_by_default_and_500_at_most(): void
    {
        for ($i = 0; $i < 101; $i++) {
            $this->delegate($this->ana, new Account(self::TENANT, sprintf('5c2e8d14-0000-4000-8000-%012d', $i + 100)));
        }

        $this->read('changes', ['after' => '0'])->assertOk()->assertJsonCount(100, 'items')->assertJson(['next_cursor' => 100, 'has_more' => true]);
        $this->read('changes', ['after' => '0', 'limit' => '500'])->assertOk()->assertJsonCount(101, 'items')->assertJson(['next_cursor' => 101, 'has_more' => false]);
        $this->read('changes', ['after' => '0', 'limit' => '1'])->assertOk()->assertJsonCount(1, 'items')->assertJson(['next_cursor' => 1, 'has_more' => true]);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function invalidChangesQueries(): array
    {
        return [
            'no cursor' => [[], 'after'],
            'a negative cursor' => [['after' => '-1'], 'after'],
            'a cursor that is not a number' => [['after' => 'abc'], 'after'],
            'a decimal cursor' => [['after' => '1.5'], 'after'],
            'a cursor that is too large' => [['after' => '9999999999999999999'], 'after'],
            'a limit of 0' => [['after' => '0', 'limit' => '0'], 'limit'],
            'a limit of 501' => [['after' => '0', 'limit' => '501'], 'limit'],
            'a negative limit' => [['after' => '0', 'limit' => '-5'], 'limit'],
            'a limit that is not a number' => [['after' => '0', 'limit' => 'all'], 'limit'],
        ];
    }

    /**
     * @param  array<string, string>  $query
     */
    #[DataProvider('invalidChangesQueries')]
    public function test_invalid_changes_queries_answer_422_naming_the_parameter(array $query, string $parameter): void
    {
        $this->read('changes', $query)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$parameter]);
    }

    public function test_a_cursor_older_than_a_purge_answers_410_cursor_expired(): void
    {
        $this->delegate($this->ana, $this->luis);
        $this->delegate($this->luis, $this->marta);
        DB::table('delegation_sequence')->update(['purged_through' => 1]);

        $this->read('changes', ['after' => '0'])->assertOk()->assertJsonCount(2, 'items');
        $this->read('changes', ['after' => '1'])->assertOk()->assertJsonCount(1, 'items');

        DB::table('delegation_sequence')->update(['purged_through' => 2]);

        $this->read('changes', ['after' => '1'])
            ->assertStatus(410)
            ->assertExactJson([
                'message' => 'The cursor is older than a purge. Delete the copy and reload from after=0.',
                'code' => 'cursor_expired',
            ]);

        // A full reload always works.
        $this->read('changes', ['after' => '0'])->assertOk()->assertJsonCount(2, 'items');
    }
}
