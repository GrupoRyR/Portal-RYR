<?php

namespace Tests\Feature\Delegations;

use App\Delegations\Account;
use App\Delegations\DelegationAccounts;
use App\Delegations\DelegationActions;
use App\Delegations\DelegationSequence;
use App\Models\Company;
use App\Models\Delegation;
use App\Models\DirectoryEntry;
use App\Models\Person;
use App\Models\User;
use App\Notifications\DelegationNotice;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * The rules of the delegation screens (docs/contrato-suplencias.md §2):
 * who may do what (§2.1), edits (§2.2), resignation (§2.3), the validations
 * (§2.4), the e-mails (§2.5), several accounts of one person (§2.6) and the
 * Auditoría entry of each action.
 */
class DelegationActionsTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '6f1c2a9e-0000-4000-8000-000000000001';

    private const OTHER_TENANT = '6f1c2a9e-0000-4000-8000-000000000009';

    private Company $segurex;

    private Company $derivados;

    private User $ana;

    private User $luis;

    private User $admin;

    private Account $marta;

    private DelegationActions $actions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Notification::fake();
        config(['portal.super_admin_emails' => ['jefe.ti@segurex.com']]);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:12', 'America/Bogota'));

        $this->segurex = Company::factory()->forTenant(self::TENANT, ['segurex.com'])->create(['name' => 'Segurex Latam', 'short_name' => 'Segurex']);
        $this->derivados = Company::factory()->forTenant(self::OTHER_TENANT, ['derivados.com'])->create(['name' => 'Soluciones y Derivados', 'short_name' => 'SDC']);

        $this->ana = $this->person($this->segurex, 'Ana Pérez', 'ana@segurex.com');
        $this->luis = $this->person($this->segurex, 'Luis Mora', 'luis@segurex.com');
        $this->admin = $this->person($this->segurex, 'Jhon Castro', 'jhon@segurex.com');
        $this->admin->assignRole('portal_admin');

        // In the directory of Derivados, never signed in to the portal.
        $entry = DirectoryEntry::factory()->forCompany($this->derivados)->create(['display_name' => 'Marta Ríos', 'email' => 'marta@derivados.com']);
        $this->marta = new Account($entry->tenant_id, $entry->azure_oid);

        $this->actions = $this->app->make(DelegationActions::class);
    }

    private function person(Company $company, string $name, string $email, bool $inDirectory = true): User
    {
        $user = User::factory()->microsoft($company)->create(['name' => $name, 'email' => $email]);

        if ($inDirectory) {
            DirectoryEntry::factory()->forCompany($company)->create(['azure_oid' => $user->azure_oid, 'display_name' => $name, 'email' => $email]);
        }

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

    /**
     * @param  list<Account>  $alsoFor
     */
    private function create(User $actor, ?Account $principal = null, ?Account $substitute = null, string $from = '2026-12-20 00:00', string $until = '2027-01-05 00:00', array $alsoFor = []): Delegation
    {
        return $this->actions->create($actor, $principal ?? self::account($this->ana), $substitute ?? self::account($this->luis), self::at($from), self::at($until), $alsoFor)[0];
    }

    /**
     * @return array<string, list<string>>
     */
    private function refusal(callable $action): array
    {
        try {
            $action();
        } catch (ValidationException $refused) {
            return $refused->errors();
        }

        $this->fail('The action should have been refused.');
    }

    private function assertForbidden(callable $action): void
    {
        try {
            $action();
            $this->fail('The action should have been forbidden.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    private function assertMailed(string $email, string $kind): void
    {
        Notification::assertSentOnDemand(
            DelegationNotice::class,
            fn (DelegationNotice $notice, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === $email && $notice->kind === $kind,
        );
    }

    // --- Create (§2.1) ---------------------------------------------------------

    public function test_the_principal_creates_one_for_their_own_account(): void
    {
        $delegation = $this->create($this->ana);

        $this->assertTrue($delegation->principal()->equals(self::account($this->ana)));
        $this->assertTrue($delegation->substitute()->equals(self::account($this->luis)));
        $this->assertTrue($delegation->createdBy()->equals(self::account($this->ana)));
        $this->assertSame('2026-12-20 05:00:00', $delegation->getRawOriginal('starts_at'));

        $entry = Activity::query()->where('log_name', DelegationActions::AUDIT_LOG)->sole();
        $this->assertSame(DelegationActions::CREATED, $entry->event);
        $this->assertTrue($entry->causer->is($this->ana));
        $this->assertTrue($entry->subject->is($this->ana));
        $this->assertSame([
            'delegation' => $delegation->id,
            'principal' => 'Ana Pérez (ana@segurex.com)',
            'substitute' => 'Luis Mora (luis@segurex.com)',
            'starts_at' => '2026-12-20 00:00',
            'ends_at' => '2027-01-05 00:00',
        ], $entry->properties['attributes']);

        // The substitute is told; the principal did it, so is not.
        $this->assertMailed('luis@segurex.com', DelegationNotice::CREATED);
        Notification::assertSentOnDemandTimes(DelegationNotice::class, 1);
    }

    public function test_an_administrator_creates_one_for_anyone_with_a_substitute_in_another_company(): void
    {
        $delegation = $this->create($this->admin, substitute: $this->marta);

        $this->assertTrue($delegation->createdBy()->equals(self::account($this->admin)));
        $this->assertMailed('marta@derivados.com', DelegationNotice::CREATED);
        $this->assertMailed('ana@segurex.com', DelegationNotice::CREATED_FOR_YOU);
        Notification::assertSentOnDemandTimes(DelegationNotice::class, 2);

        // Each e-mail in the brand of its recipient's company.
        Notification::assertSentOnDemand(DelegationNotice::class, fn (DelegationNotice $notice, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'marta@derivados.com'
            && $notice->brand?->is($this->derivados) === true
            && $notice->actor === 'Jhon Castro'
            && $notice->principal === 'Ana Pérez');
    }

    public function test_nobody_else_creates_one(): void
    {
        $emergency = User::factory()->emergency()->create();
        $emergency->assignRole('super_admin');
        $withoutMicrosoft = User::factory()->create();
        $withoutMicrosoft->assignRole('portal_admin');

        // Not the substitute, not another person, not the emergency account
        // nor an account without a Microsoft identity, admin roles or not.
        foreach ([$this->luis, $emergency, $withoutMicrosoft] as $actor) {
            $this->assertForbidden(fn () => $this->create($actor));
        }

        $this->assertSame(0, Delegation::query()->count());
        Notification::assertNothingSent();
    }

    // --- Validations (§2.4) ------------------------------------------------------

    public function test_the_substitute_is_neither_the_same_account_nor_another_account_of_the_same_person(): void
    {
        $this->assertSame(['La suplente no puede ser la misma cuenta titular.'], $this->refusal(fn () => $this->create($this->ana, substitute: self::account($this->ana)))['substitute']);

        $anaDerivados = $this->person($this->derivados, 'Ana Pérez', 'ana@derivados.com');
        $person = Person::query()->create();
        User::query()->whereKey([$this->ana->id, $anaDerivados->id])->update(['person_id' => $person->id]);

        $this->assertSame(
            ['La suplente es otra cuenta de la misma persona titular: elige a otra persona.'],
            $this->refusal(fn () => $this->create($this->admin, substitute: self::account($anaDerivados)))['substitute'],
        );

        $this->assertSame(0, DelegationSequence::current());
    }

    public function test_the_start_may_not_be_in_the_past_beyond_five_minutes(): void
    {
        $this->assertSame(['El inicio no puede estar en el pasado.'], $this->refusal(fn () => $this->create($this->ana, from: '2026-12-14 10:06'))['starts_at']);

        $delegation = $this->create($this->ana, from: '2026-12-14 10:07');

        $this->assertTrue($delegation->starts_at->equalTo(self::at('2026-12-14 10:07')));
    }

    public function test_it_lasts_ninety_days_at_most_and_ends_after_it_starts(): void
    {
        $this->assertSame(['Una suplencia dura como máximo 90 días.'], $this->refusal(fn () => $this->create($this->ana, from: '2026-12-20 00:00', until: '2027-03-20 00:01'))['ends_at']);
        $this->assertSame(['El fin debe ser después del inicio.'], $this->refusal(fn () => $this->create($this->ana, from: '2026-12-20 00:00', until: '2026-12-20 00:00'))['ends_at']);

        $this->create($this->ana, from: '2026-12-20 00:00', until: '2027-03-20 00:00');
        $this->assertSame(1, Delegation::query()->count());
    }

    public function test_the_substitute_must_be_in_the_directory_of_an_active_company(): void
    {
        $notInDirectory = $this->person($this->segurex, 'Pedro Gil', 'pedro@segurex.com', inDirectory: false);
        $message = ['La suplente no está en el directorio de ninguna empresa activa del portal.'];

        $this->assertSame($message, $this->refusal(fn () => $this->create($this->ana, substitute: self::account($notInDirectory)))['substitute']);

        $this->derivados->forceFill(['is_active' => false])->save();
        $this->assertSame($message, $this->refusal(fn () => $this->create($this->ana, substitute: $this->marta))['substitute']);

        $this->assertSame(0, Activity::query()->where('log_name', DelegationActions::AUDIT_LOG)->count());
        Notification::assertNothingSent();
    }

    public function test_an_overlap_with_the_same_pair_is_refused_with_its_dates(): void
    {
        $this->create($this->ana);

        $errors = $this->refusal(fn () => $this->create($this->admin, from: '2027-01-01 00:00', until: '2027-01-10 00:00'));

        $this->assertSame(['Ya hay una suplencia activa de Luis Mora para Ana Pérez (Segurex) que se cruza con esas fechas: del 2026-12-20 00:00 al 2027-01-05 00:00.'], $errors['starts_at']);
        $this->assertSame(1, Delegation::query()->count());
        $this->assertSame(1, DelegationSequence::current());
        $this->assertSame(1, Activity::query()->where('log_name', DelegationActions::AUDIT_LOG)->count());

        // Another substitute at the same time is fine (§2.4).
        $this->create($this->ana, substitute: $this->marta, from: '2027-01-01 00:00', until: '2027-01-10 00:00');
        $this->assertSame(2, Delegation::query()->count());
    }

    // --- Several accounts of one person (§2.6) -------------------------------------

    public function test_the_person_creates_it_for_their_other_accounts_too_one_row_per_account(): void
    {
        $anaDerivados = $this->person($this->derivados, 'Ana Pérez', 'ana@derivados.com');
        $person = Person::query()->create();
        User::query()->whereKey([$this->ana->id, $anaDerivados->id])->update(['person_id' => $person->id]);
        $this->ana->refresh();

        $rows = $this->actions->create($this->ana, self::account($this->ana), self::account($this->luis), self::at('2026-12-20 00:00'), self::at('2027-01-05 00:00'), [self::account($anaDerivados)]);

        $this->assertCount(2, $rows);
        $this->assertTrue($rows[1]->principal()->equals(self::account($anaDerivados)));
        $this->assertTrue($rows[1]->substitute()->equals(self::account($this->luis)));
        $this->assertTrue($rows[1]->createdBy()->equals(self::account($this->ana)));
        $this->assertSame(2, Activity::query()->where('log_name', DelegationActions::AUDIT_LOG)->count());
        // The other account is told: the person did it from another account.
        $this->assertMailed('ana@derivados.com', DelegationNotice::CREATED_FOR_YOU);

        // Only linked accounts: Luis cannot add Ana's.
        $this->assertForbidden(fn () => $this->actions->create($this->luis, self::account($this->luis), $this->marta, self::at('2027-02-01 00:00'), self::at('2027-02-05 00:00'), [self::account($anaDerivados)]));
    }

    public function test_all_rows_or_none_when_one_of_the_accounts_overlaps(): void
    {
        $anaDerivados = $this->person($this->derivados, 'Ana Pérez', 'ana@derivados.com');
        $person = Person::query()->create();
        User::query()->whereKey([$this->ana->id, $anaDerivados->id])->update(['person_id' => $person->id]);
        $this->ana->refresh();
        $this->create($this->admin, self::account($anaDerivados));
        Notification::fake();

        $errors = $this->refusal(fn () => $this->actions->create($this->ana, self::account($this->ana), self::account($this->luis), self::at('2026-12-21 00:00'), self::at('2026-12-24 00:00'), [self::account($anaDerivados)]));

        $this->assertStringContainsString('para Ana Pérez (SDC)', $errors['starts_at'][0]);
        $this->assertSame(1, Delegation::query()->count());
        $this->assertSame(1, DelegationSequence::current());
        Notification::assertNothingSent();
    }

    // --- Edit (§2.2) -----------------------------------------------------------

    public function test_only_the_dates_change_and_the_past_rule_only_when_the_start_moves(): void
    {
        $delegation = $this->create($this->ana, from: '2026-12-14 10:12', until: '2027-01-05 00:00');
        $this->travel(3)->days();

        // Shortening one that already started is valid.
        $edited = $this->actions->edit($this->ana, $delegation, $delegation->starts_at, self::at('2026-12-31 00:00'));
        $this->assertTrue($edited->ends_at->equalTo(self::at('2026-12-31 00:00')));
        $this->assertSame(2, $edited->seq);

        $entry = Activity::query()->where('event', DelegationActions::UPDATED)->sole();
        $this->assertSame(['starts_at' => '2026-12-14 10:12', 'ends_at' => '2027-01-05 00:00'], $entry->properties['old']);
        $this->assertSame('2026-12-31 00:00', $entry->properties['attributes']['ends_at']);

        // Moving the start to the past is not.
        $this->assertSame(['El inicio no puede estar en el pasado.'], $this->refusal(fn () => $this->actions->edit($this->ana, $edited, self::at('2026-12-15 00:00'), self::at('2026-12-31 00:00')))['starts_at']);
        $this->assertSame(['Una suplencia dura como máximo 90 días.'], $this->refusal(fn () => $this->actions->edit($this->admin, $edited, $edited->starts_at, self::at('2027-03-20 00:00')))['ends_at']);

        // The same dates change nothing.
        $this->assertNull($this->actions->edit($this->ana, $edited, $edited->starts_at, $edited->ends_at));
        $this->assertSame(1, Activity::query()->where('event', DelegationActions::UPDATED)->count());
    }

    public function test_the_substitute_and_others_do_not_edit_and_a_revoked_one_is_final(): void
    {
        $delegation = $this->create($this->ana);

        $this->assertForbidden(fn () => $this->actions->edit($this->luis, $delegation, self::at('2026-12-21 00:00'), self::at('2027-01-05 00:00')));

        $this->actions->revoke($this->ana, $delegation);
        $this->assertForbidden(fn () => $this->actions->edit($this->ana, $delegation->fresh(), self::at('2026-12-21 00:00'), self::at('2027-01-05 00:00')));

        // A copy read before the revocation is refused too.
        $this->assertSame(['Esta suplencia ya está revocada: no se puede cambiar.'], $this->refusal(fn () => $this->actions->edit($this->ana, $delegation, self::at('2026-12-21 00:00'), self::at('2027-01-05 00:00')))['starts_at']);
    }

    // --- Revoke and resign (§2.1, §2.3) ----------------------------------------------

    public function test_the_principal_revokes_and_the_substitute_is_told(): void
    {
        $delegation = $this->create($this->ana);
        Notification::fake();

        $this->assertTrue($this->actions->revoke($this->ana, $delegation));

        $delegation->refresh();
        $this->assertTrue($delegation->isRevoked());
        $this->assertSame(Delegation::VIA_PORTAL, $delegation->revoked_via);
        $this->assertTrue($delegation->revokedBy()->equals(self::account($this->ana)));
        $this->assertMailed('luis@segurex.com', DelegationNotice::REVOKED);
        Notification::assertSentOnDemandTimes(DelegationNotice::class, 1);
        $this->assertSame(1, Activity::query()->where('event', DelegationActions::REVOKED)->count());

        // A second click changes nothing and tells nobody.
        Notification::fake();
        $this->assertFalse($this->actions->revoke($this->ana, $delegation));
        Notification::assertNothingSent();
        $this->assertSame(1, Activity::query()->where('event', DelegationActions::REVOKED)->count());
    }

    public function test_an_administrator_revokes_and_the_principal_is_told_too(): void
    {
        $delegation = $this->create($this->ana);
        Notification::fake();

        $this->assertForbidden(fn () => $this->actions->revoke($this->luis, $delegation));
        $this->assertTrue($this->actions->revoke($this->admin, $delegation));

        $this->assertTrue($delegation->fresh()->revokedBy()->equals(self::account($this->admin)));
        $this->assertMailed('luis@segurex.com', DelegationNotice::REVOKED);
        $this->assertMailed('ana@segurex.com', DelegationNotice::REVOKED_FOR_YOU);
    }

    public function test_the_substitute_resigns_and_the_principal_and_the_administrators_are_told(): void
    {
        $delegation = $this->create($this->ana);
        Notification::fake();

        $this->assertForbidden(fn () => $this->actions->resign($this->ana, $delegation));
        $this->assertForbidden(fn () => $this->actions->resign($this->admin, $delegation));
        $this->assertTrue($this->actions->resign($this->luis, $delegation));

        $delegation->refresh();
        $this->assertSame(Delegation::STATUS_REVOKED, $delegation->status);
        $this->assertSame(Delegation::VIA_PORTAL, $delegation->revoked_via);
        $this->assertTrue($delegation->revokedBy()->equals(self::account($this->luis)));

        $this->assertMailed('ana@segurex.com', DelegationNotice::RESIGNED);
        $this->assertMailed('jhon@segurex.com', DelegationNotice::RESIGNED);
        // A configured super admin e-mail that is no account yet.
        $this->assertMailed('jefe.ti@segurex.com', DelegationNotice::RESIGNED);
        Notification::assertSentOnDemandTimes(DelegationNotice::class, 3);

        $entry = Activity::query()->where('event', DelegationActions::RESIGNED)->sole();
        $this->assertTrue($entry->causer->is($this->luis));
    }

    public function test_the_e_mail_says_who_whom_and_when_in_bogota_and_never_a_reason(): void
    {
        $delegation = $this->create($this->admin, substitute: $this->marta);

        $mail = (new DelegationNotice(DelegationNotice::CREATED, 'Ana Pérez', 'Marta Ríos', 'Jhon Castro', $delegation->starts_at, $delegation->ends_at, $this->derivados, route('delegations.index')))
            ->toMail(new AnonymousNotifiable);

        $this->assertSame('Eres suplente de Ana Pérez', $mail->subject);
        $this->assertContains('Jhon Castro te nombró suplente de Ana Pérez en el portal.', $mail->introLines);
        $this->assertContains('Del 20 de diciembre de 2026, 00:00 al 5 de enero de 2027, 00:00 (hora de Bogotá).', $mail->introLines);
        $this->assertSame(route('delegations.index'), $mail->actionUrl);
    }
}
