<?php

namespace Tests\Feature\Delegations;

use App\Audit\AuditEntry;
use App\Audit\AuditPresenter;
use App\Delegations\Account;
use App\Delegations\DelegationAccounts;
use App\Delegations\DelegationActions;
use App\Models\Company;
use App\Models\DirectoryEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * How Auditoría reads the delegation entries (App\Audit\AuditPresenter):
 * a Spanish line about the principal, and «Titular», «Suplente»,
 * «Suplencia», «Desde» and «Hasta» in «(ver cambios)».
 */
class DelegationAuditTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '6f1c2a9e-0000-4000-8000-000000000001';

    private User $ana;

    private User $luis;

    private User $admin;

    private DelegationActions $actions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Notification::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:12', 'America/Bogota'));

        $segurex = Company::factory()->forTenant(self::TENANT, ['segurex.com'])->create(['name' => 'Segurex Latam', 'short_name' => 'Segurex']);
        $this->ana = $this->person($segurex, 'Ana Pérez', 'ana@segurex.com');
        $this->luis = $this->person($segurex, 'Luis Mora', 'luis@segurex.com');
        $this->admin = $this->person($segurex, 'Jhon Castro', 'jhon@segurex.com');
        $this->admin->assignRole('portal_admin');

        $this->actions = $this->app->make(DelegationActions::class);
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

    private function entry(string $event): AuditEntry
    {
        return app(AuditPresenter::class)->activity(Activity::query()->where('event', $event)->latest('id')->firstOrFail());
    }

    public function test_each_action_reads_as_a_spanish_line_about_the_principal(): void
    {
        $delegation = $this->actions->create($this->ana, DelegationAccounts::of($this->ana), DelegationAccounts::of($this->luis), self::at('2026-12-20 00:00'), self::at('2027-01-05 00:00'));
        $this->actions->edit($this->admin, $delegation, $delegation->starts_at, self::at('2026-12-30 00:00'));
        $this->actions->resign($this->luis, $delegation->fresh());

        $created = $this->entry(DelegationActions::CREATED);
        $this->assertSame('Creó una suplencia para Ana Pérez', $created->what);
        $this->assertSame('Ana Pérez', $created->who);
        $this->assertSame([
            ['label' => 'Suplencia', 'old' => '—', 'new' => $delegation->id],
            ['label' => 'Titular', 'old' => '—', 'new' => 'Ana Pérez (ana@segurex.com)'],
            ['label' => 'Suplente', 'old' => '—', 'new' => 'Luis Mora (luis@segurex.com)'],
            ['label' => 'Desde', 'old' => '—', 'new' => '2026-12-20 00:00'],
            ['label' => 'Hasta', 'old' => '—', 'new' => '2027-01-05 00:00'],
        ], $created->changes);

        $updated = $this->entry(DelegationActions::UPDATED);
        $this->assertSame('Cambió las fechas de una suplencia de Ana Pérez', $updated->what);
        $this->assertContains(['label' => 'Hasta', 'old' => '2027-01-05 00:00', 'new' => '2026-12-30 00:00'], $updated->changes);

        $this->assertSame('Renunció a una suplencia de Ana Pérez', $this->entry(DelegationActions::RESIGNED)->what);
    }

    public function test_a_principal_without_a_portal_account_is_named_from_the_entry(): void
    {
        $company = Company::query()->firstOrFail();
        $marta = DirectoryEntry::factory()->forCompany($company)->create(['display_name' => 'Marta Ríos', 'email' => 'marta@segurex.com']);
        $delegation = $this->actions->create($this->admin, new Account($marta->tenant_id, $marta->azure_oid), DelegationAccounts::of($this->luis), self::at('2026-12-20 00:00'), self::at('2027-01-05 00:00'));
        $this->actions->revoke($this->admin, $delegation);

        $this->assertSame('Creó una suplencia para Marta Ríos (marta@segurex.com)', $this->entry(DelegationActions::CREATED)->what);
        $this->assertSame('Revocó una suplencia de Marta Ríos (marta@segurex.com)', $this->entry(DelegationActions::REVOKED)->what);
    }
}
