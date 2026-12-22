<?php

namespace Tests\Feature\Delegations;

use App\Delegations\Account;
use App\Delegations\DelegationAccounts;
use App\Delegations\DelegationActions;
use App\Livewire\Admin\DelegationManager;
use App\Models\Company;
use App\Models\Delegation;
use App\Models\DirectoryEntry;
use App\Models\User;
use App\Notifications\DelegationNotice;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Administración › Suplencias (App\Livewire\Admin\DelegationManager,
 * docs/contrato-suplencias.md §2.1): a portal administrator sees every
 * delegation and creates, changes the dates of and revokes any of them.
 * The rules are App\Delegations\DelegationActions' (DelegationActionsTest).
 */
class AdminDelegationsTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '6f1c2a9e-0000-4000-8000-000000000001';

    private const OTHER_TENANT = '6f1c2a9e-0000-4000-8000-000000000009';

    private Company $segurex;

    private Company $derivados;

    private User $admin;

    private User $ana;

    private DirectoryEntry $anaEntry;

    private User $luis;

    private DirectoryEntry $marta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Notification::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:12', 'America/Bogota'));

        $this->segurex = Company::factory()->forTenant(self::TENANT, ['segurex.com'])->create(['name' => 'Segurex Latam', 'short_name' => 'Segurex']);
        $this->derivados = Company::factory()->forTenant(self::OTHER_TENANT, ['derivados.com'])->create(['name' => 'Soluciones y Derivados', 'short_name' => 'SDC']);

        $this->admin = $this->person($this->segurex, 'Jhon Castro', 'jhon@segurex.com');
        $this->admin->assignRole('portal_admin');
        $this->ana = $this->person($this->segurex, 'Ana Pérez', 'ana@segurex.com');
        $this->anaEntry = DirectoryEntry::query()->where('azure_oid', $this->ana->azure_oid)->sole();
        $this->luis = $this->person($this->segurex, 'Luis Mora', 'luis@segurex.com');
        $this->marta = DirectoryEntry::factory()->forCompany($this->derivados)->create(['display_name' => 'Marta Ríos', 'email' => 'marta@derivados.com']);
    }

    private function person(Company $company, string $name, string $email): User
    {
        $user = User::factory()->microsoft($company)->create(['name' => $name, 'email' => $email]);
        DirectoryEntry::factory()->forCompany($company)->create(['azure_oid' => $user->azure_oid, 'display_name' => $name, 'email' => $email]);

        return $user;
    }

    private static function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'America/Bogota');
    }

    private function delegate(User $principal, Account $substitute, string $from = '2026-12-20 00:00', string $until = '2027-01-05 00:00'): Delegation
    {
        return $this->app->make(DelegationActions::class)->create($principal, DelegationAccounts::of($principal), $substitute, self::at($from), self::at($until));
    }

    private function martaAccount(): Account
    {
        return new Account($this->marta->tenant_id, $this->marta->azure_oid);
    }

    public function test_only_portal_administrators_with_microsoft_open_it(): void
    {
        $superAdmin = $this->person($this->segurex, 'Sara Gil', 'sara@segurex.com');
        $superAdmin->assignRole('super_admin');
        $editor = $this->person($this->segurex, 'Eva Ruiz', 'eva@segurex.com');
        $editor->assignRole('announcements_editor');
        $emergency = User::factory()->emergency()->create();
        $emergency->assignRole('super_admin');

        foreach ([$this->admin, $superAdmin] as $user) {
            $this->actingAs($user)->get(route('admin.delegations.index'))
                ->assertOk()
                ->assertSeeLivewire(DelegationManager::class)
                ->assertSee('href="'.route('admin.delegations.index').'" aria-current="page"', false);
        }

        $this->actingAs($editor)->get(route('admin.delegations.index'))->assertForbidden();
        $this->actingAs($emergency)->get(route('admin.delegations.index'))->assertForbidden();
        $this->actingAs($emergency)->get(route('admin.roles.index'))->assertDontSee(route('admin.delegations.index'));
        Livewire::actingAs($emergency)->test(DelegationManager::class)->assertForbidden();
    }

    public function test_it_lists_every_delegation_open_ones_first_and_filters(): void
    {
        $open = $this->delegate($this->ana, DelegationAccounts::of($this->luis));
        $revoked = $this->delegate($this->luis, $this->martaAccount(), '2027-01-10 00:00', '2027-01-20 00:00');
        $this->app->make(DelegationActions::class)->revoke($this->luis, $revoked);

        Livewire::actingAs($this->admin)->test(DelegationManager::class)
            ->assertSee($open->id)
            ->assertSeeInOrder(['Luis Mora suple a Ana Pérez', 'Programada'])
            ->assertDontSee($revoked->id)
            ->set('state', 'all')
            ->assertSee($revoked->id)
            ->assertSee('Revocada')
            ->set('search', 'marta')
            ->assertSee($revoked->id)
            ->assertDontSee($open->id);
    }

    public function test_an_administrator_creates_one_for_anyone(): void
    {
        Livewire::actingAs($this->admin)->test(DelegationManager::class)
            ->call('startCreating')
            ->set('principalSearch', 'ana pé')
            ->assertSee('Ana Pérez')
            ->call('choosePrincipal', $this->anaEntry->id)
            ->set('substituteSearch', 'marta')
            ->assertSee('SDC')
            ->call('chooseSubstitute', $this->marta->id)
            ->set('startsAt', '2026-12-20T08:00')
            ->set('endsAt', '2027-01-05T18:00')
            ->call('create')
            ->assertHasNoErrors()
            ->assertSet('creating', false)
            ->assertSee('Listo: Marta Ríos es suplente de Ana Pérez del 20 dic 2026, 08:00 al 5 ene 2027, 18:00.');

        $row = Delegation::query()->sole();
        $this->assertTrue($row->principal()->equals(DelegationAccounts::of($this->ana)));
        $this->assertTrue($row->substitute()->equals($this->martaAccount()));
        $this->assertTrue($row->createdBy()->equals(DelegationAccounts::of($this->admin)));

        Notification::assertSentOnDemand(DelegationNotice::class, fn (DelegationNotice $notice, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'ana@segurex.com' && $notice->kind === DelegationNotice::CREATED_FOR_YOU);
    }

    public function test_the_rules_are_shown_on_the_form(): void
    {
        Livewire::actingAs($this->admin)->test(DelegationManager::class)
            ->call('startCreating')
            ->call('create')
            ->assertHasErrors(['principal', 'substitute', 'starts_at', 'ends_at'])
            ->call('choosePrincipal', $this->anaEntry->id)
            ->call('chooseSubstitute', $this->anaEntry->id)
            ->set('startsAt', '2026-12-01T08:00')
            ->set('endsAt', '2027-01-05T18:00')
            ->call('create')
            ->assertHasErrors(['substitute', 'starts_at'])
            ->assertSee('La suplente no puede ser la misma cuenta titular.')
            ->assertSee('El inicio no puede estar en el pasado.');

        $this->assertSame(0, Delegation::query()->count());
    }

    public function test_an_administrator_changes_the_dates_and_revokes(): void
    {
        $delegation = $this->delegate($this->ana, DelegationAccounts::of($this->luis));
        Notification::fake();

        $component = Livewire::actingAs($this->admin)->test(DelegationManager::class)
            ->call('startEditing', $delegation->id)
            ->assertSet('editStartsAt', '2026-12-20T00:00')
            ->set('editEndsAt', '2026-12-28T00:00')
            ->call('saveDates')
            ->assertHasNoErrors()
            ->assertSet('editingId', null);

        $this->assertSame('2026-12-28 05:00:00', $delegation->fresh()->getRawOriginal('ends_at'));

        $component->call('confirmRevoke', $delegation->id)
            ->assertSee('No se puede deshacer')
            ->call('revoke')
            ->assertSet('revokingId', null)
            ->assertSee('Revocaste la suplencia de Luis Mora para Ana Pérez.');

        $fresh = $delegation->fresh();
        $this->assertTrue($fresh->isRevoked());
        $this->assertTrue($fresh->revokedBy()->equals(DelegationAccounts::of($this->admin)));
        Notification::assertSentOnDemand(DelegationNotice::class, fn (DelegationNotice $notice, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'ana@segurex.com' && $notice->kind === DelegationNotice::REVOKED_FOR_YOU);
    }

    public function test_a_resignation_mails_the_administrators_a_link_to_this_section(): void
    {
        $delegation = $this->delegate($this->ana, DelegationAccounts::of($this->luis));
        Notification::fake();

        $this->app->make(DelegationActions::class)->resign($this->luis, $delegation);

        Notification::assertSentOnDemand(DelegationNotice::class, fn (DelegationNotice $notice, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'jhon@segurex.com'
            && $notice->kind === DelegationNotice::RESIGNED
            && $notice->url === route('admin.delegations.index'));
        Notification::assertSentOnDemand(DelegationNotice::class, fn (DelegationNotice $notice, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'ana@segurex.com'
            && $notice->url === route('delegations.index'));
    }
}
