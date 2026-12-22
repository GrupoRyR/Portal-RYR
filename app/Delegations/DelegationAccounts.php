<?php

namespace App\Delegations;

use App\Auth\LinkedAccounts;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The delegation account of a portal account (docs/contrato-suplencias.md
 * §2.1, §4): its `{tenant_id, oid}`. The emergency account and an account
 * without a Microsoft identity have none, so they can do nothing with
 * delegations: they would have no account to write in `created_by` or
 * `revoked_by`.
 */
final class DelegationAccounts
{
    /** «Administrador del portal» of §2.1 (manual de administración §1.2). */
    public const ADMIN_ROLES = ['super_admin', 'portal_admin'];

    public static function of(?User $user): ?Account
    {
        if ($user === null || $user->is_emergency || $user->tenant_id === null || $user->azure_oid === null) {
            return null;
        }

        return new Account($user->tenant_id, $user->azure_oid);
    }

    /**
     * A portal administrator with a Microsoft identity: the emergency account
     * is never one here, whatever its roles.
     */
    public static function isAdmin(User $user): bool
    {
        return self::of($user) !== null && $user->hasAnyRole(self::ADMIN_ROLES);
    }

    /**
     * The person's other accounts with a Microsoft identity, for «crear
     * también para mis otras cuentas» (§2.6). The person groups them; only
     * an account the person linked with two Microsoft sign-ins is offered.
     *
     * @return Collection<int, User>
     */
    public static function linkedOf(User $user): Collection
    {
        return app(LinkedAccounts::class)->accountsOf($user)
            ->reject(fn (User $account) => $account->is($user) || self::of($account) === null)
            ->values()
            ->toBase();
    }

    public static function isLinkedTo(User $user, Account $account): bool
    {
        return self::linkedOf($user)->contains(fn (User $linked) => self::of($linked)?->equals($account) === true);
    }
}
