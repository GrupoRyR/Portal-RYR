<?php

namespace App\Notifications;

use App\Delegations\DelegationAccounts;
use App\Delegations\DelegationPeople;
use App\Delegations\DelegationPerson;
use App\Models\Company;
use App\Models\Delegation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Sends the e-mails of the delegation screen (docs/contrato-suplencias.md
 * §2.5, DelegationNotice) by mail through Microsoft Graph, the portal's
 * channel that reaches everyone: a substitute may be in the directory and
 * never have signed in, so no push subscription nor home notice would reach
 * them.
 *
 * - Created or revoked: the substitute; the principal too when the actor is
 *   not the principal account (an administrator, or the person's other
 *   account, §2.6).
 * - Resigned: the principal and the portal administrators.
 *
 * Sent after the surrounding transaction commits, synchronously, like
 * CompanyAdminNotifier. A mail failure never undoes the change: it is logged.
 */
class DelegationNotifier
{
    public function created(Delegation $delegation, User $actor): void
    {
        $this->changed($delegation, $actor, DelegationNotice::CREATED, DelegationNotice::CREATED_FOR_YOU);
    }

    public function revoked(Delegation $delegation, User $actor): void
    {
        $this->changed($delegation, $actor, DelegationNotice::REVOKED, DelegationNotice::REVOKED_FOR_YOU);
    }

    public function resigned(Delegation $delegation, User $actor): void
    {
        [$principal, $substitute] = $this->people($delegation);
        $recipients = [[$principal->email, $principal->company, route('delegations.index')]];

        foreach ($this->administrators() as [$email, $company]) {
            $recipients[] = [$email, $company, route('delegations.index')];
        }

        $this->send($delegation, DelegationNotice::RESIGNED, $principal, $substitute, $substitute->name, $recipients);
    }

    private function changed(Delegation $delegation, User $actor, string $toSubstitute, string $toPrincipal): void
    {
        [$principal, $substitute] = $this->people($delegation);
        $url = route('delegations.index');

        $this->send($delegation, $toSubstitute, $principal, $substitute, $actor->name, [[$substitute->email, $substitute->company, $url]]);

        if (DelegationAccounts::of($actor)?->equals($delegation->principal()) !== true) {
            $this->send($delegation, $toPrincipal, $principal, $substitute, $actor->name, [[$principal->email, $principal->company, $url]]);
        }
    }

    /**
     * @return array{0: DelegationPerson, 1: DelegationPerson}
     */
    private function people(Delegation $delegation): array
    {
        $people = DelegationPeople::resolve([$delegation->principal(), $delegation->substitute()]);

        return [$people[DelegationPeople::key($delegation->principal())], $people[DelegationPeople::key($delegation->substitute())]];
    }

    /**
     * Users with an administrator role, plus the configured super admin
     * e-mails that are not users yet (like CompanyAdminNotifier).
     *
     * @return list<array{0: string, 1: ?Company}>
     */
    private function administrators(): array
    {
        $users = User::query()
            ->whereHas('roles', fn ($query) => $query->whereIn('name', DelegationAccounts::ADMIN_ROLES))
            ->whereNotNull('email')
            ->with('company')
            ->orderBy('id')
            ->get();

        $known = $users->map(fn (User $user) => strtolower((string) $user->email));

        $extra = collect(config('portal.super_admin_emails', []))
            ->map(fn (string $email) => strtolower(trim($email)))
            ->filter(fn (string $email) => $email !== '' && ! $known->contains($email))
            ->unique()
            ->map(fn (string $email) => [$email, null]);

        return $users->map(fn (User $user) => [(string) $user->email, $user->company])->concat($extra)->values()->all();
    }

    /**
     * @param  list<array{0: ?string, 1: ?Company, 2: string}>  $recipients  E-mail, brand and link of each one.
     */
    private function send(Delegation $delegation, string $kind, DelegationPerson $principal, DelegationPerson $substitute, string $actor, array $recipients): void
    {
        $startsAt = $delegation->starts_at;
        $endsAt = $delegation->ends_at;
        $id = $delegation->id;

        DB::afterCommit(function () use ($kind, $principal, $substitute, $actor, $recipients, $startsAt, $endsAt, $id) {
            $sent = [];

            foreach ($recipients as [$email, $company, $url]) {
                $address = strtolower(trim((string) $email));

                if ($address === '' || isset($sent[$address])) {
                    continue;
                }

                $sent[$address] = true;

                try {
                    Notification::route('mail', $address)->notifyNow(
                        new DelegationNotice($kind, $principal->name, $substitute->name, $actor, $startsAt, $endsAt, $company, $url),
                    );
                } catch (Throwable $e) {
                    Log::warning('Delegation notice could not be sent.', [
                        'delegation_id' => $id,
                        'kind' => $kind,
                        'exception' => $e::class,
                    ]);
                }
            }
        });
    }
}
