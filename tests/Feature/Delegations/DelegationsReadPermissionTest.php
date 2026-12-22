<?php

namespace Tests\Feature\Delegations;

use App\Auth\RecentMicrosoftLogin;
use App\Livewire\Admin\IntegrationManager;
use App\Models\Company;
use App\Models\Integration;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * `delegations:read` (docs/contrato-suplencias.md §3) is handed out like
 * `work:write`: only a super admin, in Administración › Integraciones, with a
 * Microsoft sign-in from the last 10 minutes, never by the emergency
 * account. It may share an integration with `work:write`.
 */
class DelegationsReadPermissionTest extends TestCase
{
    use RefreshDatabase;

    private Company $segurex;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-22 10:00', 'America/Bogota'));

        $this->segurex = Company::factory()->create(['slug' => 'segurex']);
        $this->admin = $this->userWith('super_admin');
    }

    public function test_it_is_a_permission_of_its_own_offered_on_the_page(): void
    {
        $this->assertSame('delegations:read', Integration::DELEGATIONS_READ);
        $this->assertArrayHasKey(Integration::DELEGATIONS_READ, Integration::ABILITIES);

        $this->manager()
            ->call('startCreating')
            ->assertSee('delegations:read')
            ->assertSee(Integration::ABILITIES[Integration::DELEGATIONS_READ]);
    }

    public function test_granting_it_needs_a_recent_microsoft_login(): void
    {
        $tesoreria = $this->integration();

        $this->manager(fresh: false)
            ->call('select', $tesoreria->id)
            ->call('toggleAbility', Integration::DELEGATIONS_READ)
            ->assertRedirect(route('auth.microsoft.confirm', ['return' => '/admin/integraciones?sistema='.$tesoreria->id]));
        $this->assertNotContains(Integration::DELEGATIONS_READ, $tesoreria->fresh()->abilities);
        $this->assertSame(0, Activity::query()->where('event', 'integration.abilities_changed')->count());

        $this->manager()
            ->call('select', $tesoreria->id)
            ->call('toggleAbility', Integration::DELEGATIONS_READ)
            ->assertHasNoErrors()
            ->assertSee('Permisos actualizados.');

        $this->assertContains(Integration::DELEGATIONS_READ, $tesoreria->fresh()->abilities);
        $this->assertContains(Integration::DELEGATIONS_READ, PersonalAccessToken::query()->sole()->abilities);

        $entry = Activity::query()->where('log_name', 'api')->where('event', 'integration.abilities_changed')->sole();
        $this->assertTrue($entry->causer->is($this->admin));
        $this->assertSame([Integration::DELEGATIONS_READ], array_values(array_diff($entry->properties['attributes']['abilities'], $entry->properties['old']['abilities'])));
    }

    public function test_taking_it_away_is_one_click(): void
    {
        $tesoreria = $this->integration([Integration::CATALOG_READ, Integration::DELEGATIONS_READ]);

        $this->manager(fresh: false)
            ->call('select', $tesoreria->id)
            ->call('toggleAbility', Integration::DELEGATIONS_READ)
            ->assertNoRedirect()
            ->assertHasNoErrors();

        $this->assertSame([Integration::CATALOG_READ], $tesoreria->fresh()->abilities);
        $this->assertSame([Integration::CATALOG_READ], PersonalAccessToken::query()->sole()->abilities);
    }

    public function test_it_shares_an_integration_with_work_write(): void
    {
        $tesoreria = $this->integration([Integration::WORK_WRITE]);

        $this->manager()
            ->call('select', $tesoreria->id)
            ->call('toggleAbility', Integration::DELEGATIONS_READ)
            ->assertHasNoErrors();

        $this->assertSame([Integration::WORK_WRITE, Integration::DELEGATIONS_READ], $tesoreria->fresh()->abilities);
        $this->assertSame([Integration::WORK_WRITE, Integration::DELEGATIONS_READ], PersonalAccessToken::query()->sole()->abilities);
    }

    public function test_a_new_token_can_carry_it(): void
    {
        $component = $this->manager()
            ->call('startCreating')
            ->set('name', 'Tesorería')
            ->set('abilities', [Integration::DELEGATIONS_READ])
            ->call('create')
            ->assertHasNoErrors();

        $integration = Integration::query()->sole();
        $this->assertSame([Integration::DELEGATIONS_READ], $integration->abilities);
        $this->assertSame(hash('sha256', $component->get('plainToken')), PersonalAccessToken::query()->sole()->token);
    }

    public function test_the_emergency_account_cannot_grant_it(): void
    {
        $tesoreria = $this->integration();
        $emergency = User::factory()->emergency()->create();
        $emergency->assignRole('super_admin');

        Livewire::actingAs($emergency)
            ->test(IntegrationManager::class)
            ->call('select', $tesoreria->id)
            ->call('toggleAbility', Integration::DELEGATIONS_READ)
            ->assertForbidden();

        $this->assertNotContains(Integration::DELEGATIONS_READ, $tesoreria->fresh()->abilities);
        $this->assertStringContainsString('delegations:read', IntegrationManager::EMERGENCY_MESSAGE);
    }

    public function test_only_a_super_admin_can_grant_it(): void
    {
        $tesoreria = $this->integration();
        $portalAdmin = $this->userWith('portal_admin');
        session()->put(RecentMicrosoftLogin::SESSION_KEY, ['user_id' => $portalAdmin->id, 'at' => now()->getTimestamp()]);

        Livewire::actingAs($portalAdmin)
            ->test(IntegrationManager::class)
            ->assertForbidden();

        $this->assertNotContains(Integration::DELEGATIONS_READ, $tesoreria->fresh()->abilities);
    }

    private function userWith(string $role): User
    {
        $user = User::factory()->microsoft($this->segurex)->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * @param  list<string>  $abilities
     */
    private function integration(array $abilities = [Integration::CATALOG_READ]): Integration
    {
        $integration = Integration::factory()->create([
            'name' => 'Tesorería',
            'abilities' => $abilities,
            'created_by' => $this->admin->id,
        ]);
        $integration->issueToken();

        return $integration->fresh();
    }

    private function manager(bool $fresh = true): Testable
    {
        if ($fresh) {
            session()->put(RecentMicrosoftLogin::SESSION_KEY, ['user_id' => $this->admin->id, 'at' => now()->getTimestamp()]);
        } else {
            session()->forget(RecentMicrosoftLogin::SESSION_KEY);
        }

        return Livewire::actingAs($this->admin)->test(IntegrationManager::class);
    }
}
