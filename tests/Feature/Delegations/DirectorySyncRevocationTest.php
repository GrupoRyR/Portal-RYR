<?php

namespace Tests\Feature\Delegations;

use App\Delegations\Account;
use App\Delegations\DelegationSequence;
use App\Delegations\DelegationWriter;
use App\Directory\DirectorySync;
use App\Models\Company;
use App\Models\Delegation;
use App\Models\DirectoryEntry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * When the directory copy deactivates or removes an account, its active
 * delegations are revoked with no account in `revoked_by` and
 * `revoked_via: "directory_sync"` (docs/contrato-suplencias.md §7.4).
 * Graph and the token endpoint are always faked: never the real network.
 */
class DirectorySyncRevocationTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '6f1c2a9e-0000-4000-8000-000000000001';

    private const OTHER_TENANT = '6f1c2a9e-0000-4000-8000-000000000009';

    /** Graph users (or an HTTP status) per tenant: a single page. */
    private array $users = [];

    private Company $segurex;

    private Company $derivados;

    private DelegationWriter $writer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-22 03:30', 'America/Bogota'));
        Http::preventStrayRequests();
        config(['services.microsoft.client_id' => 'client-id', 'services.microsoft.client_secret' => 'client-secret']);

        Http::fake([
            'login.microsoftonline.com/*' => fn (Request $request) => Http::response([
                'access_token' => 'token-'.explode('/', (string) parse_url($request->url(), PHP_URL_PATH))[1],
                'expires_in' => 3600,
            ]),
            'graph.microsoft.com/*' => function (Request $request) {
                $users = $this->users[Str::after((string) ($request->header('Authorization')[0] ?? ''), 'Bearer token-')] ?? [];

                return is_int($users) ? Http::response(['error' => ['code' => 'Failure']], $users) : Http::response(['value' => $users]);
            },
        ]);

        $this->segurex = Company::factory()->forTenant(self::TENANT, ['segurex.com'])->create();
        $this->derivados = Company::factory()->forTenant(self::OTHER_TENANT, ['derivados.com'])->create();
        $this->writer = $this->app->make(DelegationWriter::class);
    }

    public function test_an_account_disabled_in_microsoft_loses_its_delegations_as_principal_and_as_substitute(): void
    {
        [$ana, $luis, $marta] = [$this->person($this->segurex), $this->person($this->segurex), $this->person($this->derivados)];
        $anaAway = $this->delegate($ana, $luis);
        $anaStandsIn = $this->delegate($marta, $ana);
        $untouched = $this->delegate($luis, $marta);
        $this->users[self::TENANT] = [$this->graphUser($ana, ['accountEnabled' => false]), $this->graphUser($luis)];
        $this->users[self::OTHER_TENANT] = [$this->graphUser($marta)];
        $this->travel(1)->hour();

        $this->app->make(DirectorySync::class)->run();

        $this->assertFalse(DirectoryEntry::query()->where('azure_oid', $ana->oid)->exists());

        foreach ([$anaAway, $anaStandsIn] as $delegation) {
            $delegation->refresh();
            $this->assertSame(Delegation::STATUS_REVOKED, $delegation->status);
            $this->assertSame(Delegation::VIA_DIRECTORY_SYNC, $delegation->revoked_via);
            $this->assertNull($delegation->revokedBy());
            $this->assertTrue($delegation->revoked_at->equalTo(now()));
        }

        $this->assertSame([4, 5], [$anaAway->seq, $anaStandsIn->seq]);
        $this->assertSame(Delegation::STATUS_ACTIVE, $untouched->fresh()->status);
        $this->assertSame(3, $untouched->fresh()->seq);
    }

    public function test_a_tenant_that_fails_to_copy_keeps_its_people_and_their_delegations(): void
    {
        [$ana, $luis] = [$this->person($this->segurex), $this->person($this->segurex)];
        $delegation = $this->delegate($ana, $luis);
        $this->users[self::TENANT] = 500;

        $this->app->make(DirectorySync::class)->run();

        $this->assertSame(Delegation::STATUS_ACTIVE, $delegation->fresh()->status);
        $this->assertSame(1, DelegationSequence::current());
    }

    public function test_people_still_in_the_directory_keep_their_delegations_and_no_seq_is_spent(): void
    {
        [$ana, $luis] = [$this->person($this->segurex), $this->person($this->segurex)];
        $delegation = $this->delegate($ana, $luis);
        $this->users[self::TENANT] = [$this->graphUser($ana), $this->graphUser($luis)];

        $this->app->make(DirectorySync::class)->run();

        $this->assertSame(Delegation::STATUS_ACTIVE, $delegation->fresh()->status);
        $this->assertSame(1, DelegationSequence::current());
    }

    public function test_the_people_of_a_deactivated_company_lose_their_delegations(): void
    {
        [$ana, $luis, $marta] = [$this->person($this->segurex), $this->person($this->segurex), $this->person($this->derivados)];
        $acrossTenants = $this->delegate($marta, $ana);
        $sameTenant = $this->delegate($luis, $ana);
        $this->derivados->forceFill(['is_active' => false])->save();
        $this->users[self::TENANT] = [$this->graphUser($ana), $this->graphUser($luis)];

        $this->app->make(DirectorySync::class)->run();

        $this->assertFalse(DirectoryEntry::query()->where('tenant_id', self::OTHER_TENANT)->exists());
        $this->assertSame(Delegation::VIA_DIRECTORY_SYNC, $acrossTenants->fresh()->revoked_via);
        $this->assertSame(Delegation::STATUS_ACTIVE, $sameTenant->fresh()->status);
    }

    private function person(Company $company): Account
    {
        $entry = DirectoryEntry::factory()->forCompany($company)->create(['synced_at' => now()->subDay()]);

        return new Account($entry->tenant_id, $entry->azure_oid);
    }

    private function delegate(Account $principal, Account $substitute): Delegation
    {
        return $this->writer->create(
            $principal,
            $substitute,
            CarbonImmutable::parse('2026-12-24 00:00', 'America/Bogota'),
            CarbonImmutable::parse('2027-01-05 00:00', 'America/Bogota'),
            $principal,
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function graphUser(Account $account, array $overrides = []): array
    {
        $domain = $account->tenantId === self::TENANT ? 'segurex.com' : 'derivados.com';

        return array_merge([
            'id' => $account->oid,
            'displayName' => fake()->name(),
            'mail' => 'persona.'.substr($account->oid, 0, 8).'@'.$domain,
            'userPrincipalName' => 'persona.'.substr($account->oid, 0, 8).'@'.$domain,
            'accountEnabled' => true,
            'userType' => 'Member',
        ], $overrides);
    }
}
