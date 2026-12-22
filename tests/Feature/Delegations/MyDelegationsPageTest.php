<?php

namespace Tests\Feature\Delegations;

use App\Delegations\Account;
use App\Delegations\DelegationAccounts;
use App\Delegations\DelegationActions;
use App\Models\Company;
use App\Models\Delegation;
use App\Models\DirectoryEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * «Mis suplencias» (/suplencias, docs/contrato-suplencias.md §2): the
 * delegations of the signed-in account as principal and as substitute,
 * creating one with the directory picker, new dates, revoking and
 * resigning. Plain HTML forms; App\Delegations\DelegationActions holds the
 * rules (DelegationActionsTest).
 */
class MyDelegationsPageTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '6f1c2a9e-0000-4000-8000-000000000001';

    private const OTHER_TENANT = '6f1c2a9e-0000-4000-8000-000000000009';

    private Company $segurex;

    private Company $derivados;

    private User $ana;

    private User $luis;

    private DirectoryEntry $luisEntry;

    private DirectoryEntry $marta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Notification::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:12', 'America/Bogota'));

        $this->segurex = Company::factory()->forTenant(self::TENANT, ['segurex.com'])->create(['name' => 'Segurex Latam', 'short_name' => 'Segurex']);
        $this->derivados = Company::factory()->forTenant(self::OTHER_TENANT, ['derivados.com'])->create(['name' => 'Soluciones y Derivados', 'short_name' => 'SDC']);

        $this->ana = $this->person($this->segurex, 'Ana Pérez', 'ana@segurex.com');
        $this->luis = $this->person($this->segurex, 'Luis Mora', 'luis@segurex.com');
        $this->luisEntry = DirectoryEntry::query()->where('azure_oid', $this->luis->azure_oid)->sole();
        $this->marta = DirectoryEntry::factory()->forCompany($this->derivados)->create(['display_name' => 'Marta Ríos', 'job_title' => 'Pagadora', 'email' => 'marta@derivados.com']);
    }

    private function person(Company $company, string $name, string $email): User
    {
        $user = User::factory()->microsoft($company)->create(['name' => $name, 'email' => $email]);
        DirectoryEntry::factory()->forCompany($company)->create(['azure_oid' => $user->azure_oid, 'display_name' => $name, 'email' => $email]);

        return $user;
    }

    private static function account(User $user): Account
    {
        return DelegationAccounts::of($user);
    }

    private static function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'America/Bogota');
    }

    private function delegate(User $by, User $principal, Account $substitute, string $from = '2026-12-20 00:00', string $until = '2027-01-05 00:00'): Delegation
    {
        return $this->app->make(DelegationActions::class)->create($by, self::account($principal), $substitute, self::at($from), self::at($until));
    }

    // --- Access ------------------------------------------------------------------

    public function test_guests_go_to_the_sign_in(): void
    {
        $this->get(route('delegations.index'))->assertRedirect(route('login'));
    }

    public function test_the_emergency_account_and_accounts_without_microsoft_are_forbidden(): void
    {
        $emergency = User::factory()->emergency()->create();
        $emergency->assignRole('super_admin');

        foreach ([$emergency, User::factory()->create()] as $user) {
            $this->actingAs($user)->get(route('delegations.index'))->assertForbidden();
            $this->actingAs($user)->post(route('delegations.store'), [
                'substitute' => $this->luisEntry->id,
                'starts_at' => '2026-12-20T00:00',
                'ends_at' => '2027-01-05T00:00',
            ])->assertForbidden();
        }

        $this->assertSame(0, Delegation::query()->count());
    }

    public function test_guest_accounts_of_another_organization_are_forbidden(): void
    {
        // A B2B guest signs in with Microsoft but is not in the directory.
        $guest = User::factory()->microsoft($this->segurex)->create(['is_guest' => true]);

        $this->actingAs($guest)->get(route('delegations.index'))->assertForbidden();
        $this->actingAs($guest)->get(route('delegations.index', ['buscar' => 'marta']))
            ->assertForbidden()
            ->assertDontSee('Marta Ríos');
        $this->actingAs($guest)->post(route('delegations.store'), [
            'substitute' => $this->luisEntry->id,
            'starts_at' => '2026-12-20T00:00',
            'ends_at' => '2027-01-05T00:00',
        ])->assertForbidden();

        $this->assertSame(0, Delegation::query()->count());
    }

    public function test_the_page_and_its_directory_search_are_throttled(): void
    {
        $this->assertContains('throttle:60,1', app('router')->getRoutes()->getByName('delegations.index')->gatherMiddleware());
    }

    public function test_the_account_menu_links_here_for_microsoft_accounts(): void
    {
        $this->actingAs($this->ana)->get(route('people.index'))
            ->assertOk()
            ->assertSee('href="'.route('delegations.index').'"', false)
            ->assertSee('Mis suplencias');
    }

    // --- The lists ---------------------------------------------------------------

    public function test_it_lists_mine_as_principal_and_as_substitute_with_their_state(): void
    {
        $mine = $this->delegate($this->ana, $this->ana, self::account($this->luis));
        $standIn = $this->delegate($this->luis, $this->luis, self::account($this->ana), '2026-12-14 10:12', '2026-12-18 00:00');
        $marta = DelegationAccounts::of(User::factory()->microsoft($this->derivados)->create());
        $notMine = $this->delegate($this->luis, $this->luis, new Account($this->marta->tenant_id, $this->marta->azure_oid), '2027-02-01 00:00', '2027-02-05 00:00');

        $this->actingAs($this->ana)->get(route('delegations.index'))
            ->assertOk()
            ->assertSeeInOrder(['Te suplen', 'Luis Mora', '20 dic 2026, 00:00', '5 ene 2027, 00:00', 'Programada'])
            ->assertSeeInOrder(['Suples a', 'Luis Mora', 'Vigente', 'Renunciar'])
            ->assertSee(route('delegations.edit', $mine))
            ->assertSee(route('delegations.revoke.confirm', $mine))
            ->assertSee(route('delegations.resign.confirm', $standIn))
            ->assertDontSee($notMine->id)
            ->assertDontSee('Marta Ríos');

        $this->assertNotNull($marta);
    }

    public function test_the_picker_searches_every_company_directory_from_three_characters(): void
    {
        $this->actingAs($this->ana)->get(route('delegations.index', ['buscar' => 'ma']))
            ->assertOk()
            ->assertSee('Escribe al menos 3 letras')
            ->assertDontSee('Marta Ríos');

        $this->actingAs($this->ana)->get(route('delegations.index', ['buscar' => 'marta']))
            ->assertOk()
            ->assertSee('Marta Ríos')
            ->assertSee('Pagadora')
            ->assertSee('SDC')
            ->assertSee('name="substitute" value="'.$this->marta->id.'"', false);
    }

    // --- Create --------------------------------------------------------------------

    public function test_creating_one_with_bogota_times(): void
    {
        $this->actingAs($this->ana)
            ->from(route('delegations.index', ['buscar' => 'marta']))
            ->post(route('delegations.store'), [
                'substitute' => $this->marta->id,
                'starts_at' => '2026-12-20T08:00',
                'ends_at' => '2027-01-05T18:00',
            ])
            ->assertRedirect(route('delegations.index'))
            ->assertSessionHas('status', 'Listo: Marta Ríos es tu suplente del 20 dic 2026, 08:00 al 5 ene 2027, 18:00.');

        $row = Delegation::query()->sole();
        $this->assertSame('2026-12-20 13:00:00', $row->getRawOriginal('starts_at'));
        $this->assertSame('2027-01-05 23:00:00', $row->getRawOriginal('ends_at'));
        $this->assertTrue($row->principal()->equals(self::account($this->ana)));
        $this->assertSame($this->marta->azure_oid, $row->substitute_oid);
    }

    public function test_a_refused_one_goes_back_to_the_search_with_the_errors(): void
    {
        $this->actingAs($this->ana)
            ->from(route('delegations.index', ['buscar' => 'marta']))
            ->post(route('delegations.store'), [
                'substitute' => $this->marta->id,
                'starts_at' => '2026-12-01T08:00',
                'ends_at' => '2027-01-05T18:00',
            ])
            ->assertRedirect(route('delegations.index', ['buscar' => 'marta']))
            ->assertSessionHasErrors(['starts_at' => 'El inicio no puede estar en el pasado.']);

        $this->actingAs($this->ana)
            ->post(route('delegations.store'), ['substitute' => '', 'starts_at' => 'mañana', 'ends_at' => ''])
            ->assertSessionHasErrors(['substitute', 'starts_at', 'ends_at']);

        $this->assertSame(0, Delegation::query()->count());
    }

    public function test_a_substitute_who_left_the_directory_is_refused(): void
    {
        $id = $this->marta->id;
        $this->marta->delete();

        $this->actingAs($this->ana)
            ->post(route('delegations.store'), ['substitute' => $id, 'starts_at' => '2026-12-20T08:00', 'ends_at' => '2027-01-05T18:00'])
            ->assertSessionHasErrors(['substitute' => 'Esa persona ya no está en el directorio. Búscala de nuevo.']);
    }

    // --- Edit, revoke, resign ------------------------------------------------------------

    public function test_the_principal_changes_the_dates(): void
    {
        $delegation = $this->delegate($this->ana, $this->ana, self::account($this->luis));

        $this->actingAs($this->ana)->get(route('delegations.edit', $delegation))
            ->assertOk()
            ->assertSee('value="2026-12-20T00:00"', false)
            ->assertSee('value="2027-01-05T00:00"', false);

        $this->actingAs($this->ana)->put(route('delegations.update', $delegation), ['starts_at' => '2026-12-20T00:00', 'ends_at' => '2026-12-28T12:00'])
            ->assertRedirect(route('delegations.index'))
            ->assertSessionHas('status', 'Cambiaste las fechas de la suplencia de Luis Mora.');

        $this->assertSame('2026-12-28 17:00:00', $delegation->fresh()->getRawOriginal('ends_at'));

        // The substitute only resigns.
        $this->actingAs($this->luis)->get(route('delegations.edit', $delegation))->assertForbidden();
        $this->actingAs($this->luis)->put(route('delegations.update', $delegation), ['starts_at' => '2026-12-20T00:00', 'ends_at' => '2026-12-22T00:00'])->assertForbidden();
    }

    public function test_an_ended_one_offers_no_new_dates_and_refuses_them(): void
    {
        $delegation = $this->delegate($this->ana, $this->ana, self::account($this->luis), '2026-12-14 10:12', '2026-12-16 00:00');
        $this->travelTo(self::at('2026-12-16 08:00'));

        $this->actingAs($this->ana)->get(route('delegations.index'))
            ->assertOk()
            ->assertSeeInOrder(['Te suplen', 'Luis Mora', 'Vencida'])
            ->assertDontSee(route('delegations.edit', $delegation));

        $this->actingAs($this->ana)->get(route('delegations.edit', $delegation))->assertForbidden();
        $this->actingAs($this->ana)->put(route('delegations.update', $delegation), ['starts_at' => '2026-12-14T10:12', 'ends_at' => '2026-12-20T00:00'])->assertForbidden();

        $this->assertSame('2026-12-16 05:00:00', $delegation->fresh()->getRawOriginal('ends_at'));
    }

    public function test_an_ended_one_admits_no_resignation(): void
    {
        $delegation = $this->delegate($this->ana, $this->ana, self::account($this->luis), '2026-12-14 10:12', '2026-12-16 00:00');
        $this->travelTo(self::at('2026-12-16 08:00'));
        Notification::fake();

        $this->actingAs($this->luis)->get(route('delegations.index'))
            ->assertOk()
            ->assertDontSee(route('delegations.resign.confirm', $delegation));
        $this->actingAs($this->luis)->get(route('delegations.resign.confirm', $delegation))->assertForbidden();
        $this->actingAs($this->luis)->post(route('delegations.resign', $delegation))->assertForbidden();

        $this->assertFalse($delegation->fresh()->isRevoked());
        Notification::assertNothingSent();
    }

    public function test_new_dates_never_end_in_the_past(): void
    {
        $delegation = $this->delegate($this->ana, $this->ana, self::account($this->luis), '2026-12-14 10:12', '2027-01-05 00:00');
        $this->travelTo(self::at('2026-12-17 10:12'));

        $this->actingAs($this->ana)
            ->from(route('delegations.edit', $delegation))
            ->put(route('delegations.update', $delegation), ['starts_at' => '2026-12-14T10:12', 'ends_at' => '2026-12-16T00:00'])
            ->assertRedirect(route('delegations.edit', $delegation))
            ->assertSessionHasErrors(['ends_at' => 'El fin no puede estar en el pasado.']);
    }

    public function test_the_principal_revokes_after_a_confirmation(): void
    {
        $delegation = $this->delegate($this->ana, $this->ana, self::account($this->luis));

        $this->actingAs($this->luis)->post(route('delegations.revoke', $delegation))->assertForbidden();

        $this->actingAs($this->ana)->get(route('delegations.revoke.confirm', $delegation))
            ->assertOk()
            ->assertSee('¿Revocar la suplencia de Luis Mora?')
            ->assertSee('No se puede deshacer');

        $this->actingAs($this->ana)->post(route('delegations.revoke', $delegation))
            ->assertRedirect(route('delegations.index'))
            ->assertSessionHas('status', 'Revocaste la suplencia de Luis Mora.');

        $this->assertTrue($delegation->fresh()->isRevoked());

        $this->actingAs($this->ana)->get(route('delegations.index'))->assertSeeInOrder(['Te suplen', 'Luis Mora', 'Revocada']);
    }

    public function test_the_substitute_resigns_after_a_confirmation(): void
    {
        $delegation = $this->delegate($this->ana, $this->ana, self::account($this->luis));

        $this->actingAs($this->ana)->post(route('delegations.resign', $delegation))->assertForbidden();

        $this->actingAs($this->luis)->get(route('delegations.resign.confirm', $delegation))
            ->assertOk()
            ->assertSee('¿Renunciar a suplir a Ana Pérez?');

        $this->actingAs($this->luis)->post(route('delegations.resign', $delegation))
            ->assertRedirect(route('delegations.index'))
            ->assertSessionHas('status', 'Renunciaste a suplir a Ana Pérez. Le avisamos por correo.');

        $fresh = $delegation->fresh();
        $this->assertTrue($fresh->isRevoked());
        $this->assertTrue($fresh->revokedBy()->equals(self::account($this->luis)));
    }

    public function test_an_unknown_delegation_is_a_404(): void
    {
        $this->actingAs($this->ana)->get('/suplencias/dlg_01JF8K2Q3W0000000000000000/editar')->assertNotFound();
        $this->actingAs($this->ana)->get('/suplencias/123/editar')->assertNotFound();
    }

    public function test_every_write_is_throttled(): void
    {
        foreach (['delegations.store', 'delegations.update', 'delegations.revoke', 'delegations.resign'] as $name) {
            $this->assertContains('throttle:20,1', app('router')->getRoutes()->getByName($name)->gatherMiddleware(), $name);
        }
    }
}
