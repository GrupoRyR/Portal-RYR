<?php

namespace App\Delegations;

use App\Models\Delegation;
use App\Models\User;
use App\Notifications\DelegationNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * What a person does on the portal's delegation screens
 * (docs/contrato-suplencias.md §2): create, edit the dates, revoke and
 * resign. Shared by «Mis suplencias» and Administración › Suplencias.
 *
 * Each action authorizes against App\Policies\DelegationPolicy (§2.1),
 * checks the screen's rules (§2.4) with plain reads BEFORE any write
 * transaction, writes through DelegationWriter (which refuses overlaps
 * under its counter lock), records the change in Auditoría in the same
 * transaction, and sends the e-mails of §2.5 after the commit.
 *
 * Refusals are ValidationException with the form field and a Spanish
 * message, so a page and a Livewire component show them the same way.
 */
final class DelegationActions
{
    /** The form's time zone (§5.3: the portal answers in Bogotá). */
    public const TIMEZONE = 'America/Bogota';

    /** §2.4: «con una tolerancia de 5 minutos». */
    public const PAST_TOLERANCE_MINUTES = 5;

    /** §2.4: «que dure más de 90 días». */
    public const MAX_DAYS = 90;

    /** Activity log of the delegation changes («Cambios» in Auditoría). */
    public const AUDIT_LOG = 'delegations';

    public const CREATED = 'delegation.created';

    public const UPDATED = 'delegation.updated';

    public const REVOKED = 'delegation.revoked';

    public const RESIGNED = 'delegation.resigned';

    public function __construct(
        private readonly DelegationWriter $writer,
        private readonly DelegationNotifier $notifier,
    ) {}

    /**
     * One delegation from the principal to the substitute, and one more for
     * each of $alsoFor, the principal's other accounts (§2.6): every row is
     * account to account. All of them or none.
     *
     * @param  list<Account>  $alsoFor
     * @return list<Delegation>
     *
     * @throws ValidationException
     */
    public function create(User $actor, Account $principal, Account $substitute, CarbonImmutable $startsAt, CarbonImmutable $endsAt, array $alsoFor = []): array
    {
        $principals = collect([$principal, ...$alsoFor])->unique(fn (Account $account) => DelegationPeople::key($account))->values();

        foreach ($principals as $each) {
            Gate::forUser($actor)->authorize('create', [Delegation::class, $each]);
        }

        $errors = self::intervalErrors($startsAt, $endsAt, true);

        foreach ($principals as $each) {
            $errors += self::accountErrors($each, $substitute, $principals->count() > 1);
        }

        $errors += self::directoryErrors($substitute);
        self::refuse($errors);

        $by = self::accountOf($actor);

        $created = $this->write(fn () => $principals->map(function (Account $each) use ($substitute, $startsAt, $endsAt, $by, $actor) {
            $delegation = $this->writer->create($each, $substitute, $startsAt, $endsAt, $by);
            $this->audit(self::CREATED, $actor, $delegation);
            $this->notifier->created($delegation, $actor);

            return $delegation;
        })->all());

        return $created;
    }

    /**
     * New dates only (§2.2). The rule against the past applies only when
     * `starts_at` changes: shortening one that already started is valid.
     * Returns null when nothing changed.
     *
     * @throws ValidationException
     */
    public function edit(User $actor, Delegation $delegation, CarbonImmutable $startsAt, CarbonImmutable $endsAt): ?Delegation
    {
        Gate::forUser($actor)->authorize('update', $delegation);

        $startChanged = UtcDateTime::toStorage($startsAt) !== UtcDateTime::toStorage($delegation->starts_at);

        self::refuse(self::intervalErrors($startsAt, $endsAt, $startChanged)
            + self::accountErrors($delegation->principal(), $delegation->substitute(), false)
            + self::directoryErrors($delegation->substitute()));

        $old = $this->snapshot($delegation);

        return $this->write(function () use ($actor, $delegation, $startsAt, $endsAt, $old) {
            try {
                $edited = $this->writer->edit($delegation, $startsAt, $endsAt);
            } catch (LogicException) {
                // Revoked since the page was read: a revoked delegation is final.
                self::refuseOne('starts_at', 'Esta suplencia ya está revocada: no se puede cambiar.');
            }

            if (! $edited->wasChanged()) {
                return null;
            }

            $this->audit(self::UPDATED, $actor, $edited, $old);

            return $edited;
        });
    }

    /**
     * By the principal or an administrator. False when it was already
     * revoked (nothing changes, nobody is told again).
     */
    public function revoke(User $actor, Delegation $delegation): bool
    {
        Gate::forUser($actor)->authorize('revoke', $delegation);

        return $this->revokeAs($actor, $delegation, self::REVOKED);
    }

    /**
     * The substitute resigns (§2.3): a revocation with the substitute in
     * `revoked_by` and `revoked_via: "portal"`.
     */
    public function resign(User $actor, Delegation $delegation): bool
    {
        Gate::forUser($actor)->authorize('resign', $delegation);

        return $this->revokeAs($actor, $delegation, self::RESIGNED);
    }

    private function revokeAs(User $actor, Delegation $delegation, string $event): bool
    {
        $by = self::accountOf($actor);

        return $this->write(function () use ($actor, $delegation, $event, $by) {
            $revoked = $this->writer->revoke($delegation, $by);

            if (! $revoked->wasChanged('status')) {
                return false;
            }

            $this->audit($event, $actor, $revoked);
            $event === self::RESIGNED
                ? $this->notifier->resigned($revoked, $actor)
                : $this->notifier->revoked($revoked, $actor);

            return true;
        });
    }

    /**
     * The actor's account; the policy already refused an actor without one.
     */
    private static function accountOf(User $actor): Account
    {
        return DelegationAccounts::of($actor) ?? throw new LogicException('An authorized delegation actor has an account.');
    }

    /**
     * The write, its audit entry and the queued e-mails commit together.
     * The writer's own transaction is then a savepoint whose first lock is
     * still the counter row.
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     *
     * @throws ValidationException
     */
    private function write(callable $write): mixed
    {
        try {
            return DB::transaction($write);
        } catch (OverlappingDelegation $overlap) {
            $existing = $overlap->existing;
            $principal = DelegationPeople::one($existing->principal());
            $substitute = DelegationPeople::one($existing->substitute());

            self::refuseOne('starts_at', "Ya hay una suplencia activa de {$substitute->name} para {$principal->name}"
                .($principal->companyName() ? " ({$principal->companyName()})" : '')
                .' que se cruza con esas fechas: del '.self::local($existing->starts_at).' al '.self::local($existing->ends_at).'.');
        }
    }

    /**
     * @return array<string, string>
     */
    private static function intervalErrors(CarbonImmutable $startsAt, CarbonImmutable $endsAt, bool $checkPast): array
    {
        $errors = [];

        if ($checkPast && $startsAt->lt(CarbonImmutable::now()->subMinutes(self::PAST_TOLERANCE_MINUTES))) {
            $errors['starts_at'] = 'El inicio no puede estar en el pasado.';
        }

        if ($endsAt->lte($startsAt)) {
            $errors['ends_at'] = 'El fin debe ser después del inicio.';
        } elseif ($startsAt->addDays(self::MAX_DAYS)->lt($endsAt)) {
            $errors['ends_at'] = 'Una suplencia dura como máximo '.self::MAX_DAYS.' días.';
        }

        return $errors;
    }

    /**
     * Not the same account, nor another account of the same person: the
     * person groups accounts only to refuse here, never to allow (§2.4).
     *
     * @return array<string, string>
     */
    private static function accountErrors(Account $principal, Account $substitute, bool $several): array
    {
        if ($principal->equals($substitute)) {
            return ['substitute' => $several
                ? 'La suplente es una de las cuentas titulares: elige a otra persona.'
                : 'La suplente no puede ser la misma cuenta titular.'];
        }

        $person = User::query()
            ->where('tenant_id', $principal->tenantId)
            ->where('azure_oid', $principal->oid)
            ->value('person_id');

        $samePerson = $person !== null && User::query()
            ->where('person_id', $person)
            ->where('tenant_id', $substitute->tenantId)
            ->where('azure_oid', $substitute->oid)
            ->exists();

        return $samePerson ? ['substitute' => 'La suplente es otra cuenta de la misma persona titular: elige a otra persona.'] : [];
    }

    /**
     * §2.4: the substitute must be in the synced directory, signed in or
     * not. A plain read before the write transaction, never a lock.
     *
     * @return array<string, string>
     */
    private static function directoryErrors(Account $substitute): array
    {
        return DelegationPeople::inDirectory($substitute)
            ? []
            : ['substitute' => 'La suplente no está en el directorio de ninguna empresa activa del portal.'];
    }

    /**
     * @param  array<string, string>  $errors
     *
     * @throws ValidationException
     */
    private static function refuse(array $errors): void
    {
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @throws ValidationException
     */
    private static function refuseOne(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    /**
     * «2026-12-20 00:00» in Bogotá, for messages and Auditoría.
     */
    public static function local(CarbonImmutable $instant): string
    {
        return $instant->setTimezone(self::TIMEZONE)->format('Y-m-d H:i');
    }

    /**
     * @return array<string, string>
     */
    private function snapshot(Delegation $delegation): array
    {
        return [
            'starts_at' => self::local($delegation->starts_at),
            'ends_at' => self::local($delegation->ends_at),
        ];
    }

    /**
     * One Auditoría entry per action, by the signed-in account, about the
     * principal's portal account when there is one. `subject_id` is a
     * number, so the delegation's own id goes in the properties.
     *
     * @param  array<string, string>  $old
     */
    private function audit(string $event, User $actor, Delegation $delegation, array $old = []): void
    {
        $people = DelegationPeople::resolve([$delegation->principal(), $delegation->substitute()]);
        $principalUser = User::query()
            ->where('tenant_id', $delegation->principal_tenant_id)
            ->where('azure_oid', $delegation->principal_oid)
            ->first();

        $logger = activity(self::AUDIT_LOG)->causedBy($actor)->event($event);

        if ($principalUser !== null) {
            $logger->performedOn($principalUser);
        }

        $logger->withProperties(array_filter([
            'attributes' => [
                'delegation' => $delegation->id,
                'principal' => $people[DelegationPeople::key($delegation->principal())]->label(),
                'substitute' => $people[DelegationPeople::key($delegation->substitute())]->label(),
                ...$this->snapshot($delegation),
            ],
            'old' => $old,
        ], fn ($value) => $value !== []))->log($event);
    }
}
