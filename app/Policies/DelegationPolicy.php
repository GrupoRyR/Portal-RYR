<?php

namespace App\Policies;

use App\Delegations\Account;
use App\Delegations\DelegationAccounts;
use App\Models\Delegation;
use App\Models\User;

/**
 * Who may do what with a delegation (docs/contrato-suplencias.md §2.1):
 * the principal account and a portal administrator (`portal_admin`,
 * `super_admin`) create, edit and revoke; the substitute account only
 * resigns. The emergency account and an account without a Microsoft
 * identity can do none of it (DelegationAccounts::of()). Nobody else: not
 * the person's manager, not the substitute creating one.
 *
 * App\Delegations\DelegationActions checks every action here again, so a
 * hidden button is never the only guard.
 */
class DelegationPolicy
{
    /**
     * Administración › Suplencias: every delegation of the portal.
     */
    public function viewAny(User $user): bool
    {
        return DelegationAccounts::isAdmin($user);
    }

    /**
     * «Mis suplencias»: any account that can be a principal or a substitute.
     */
    public function viewOwn(User $user): bool
    {
        return DelegationAccounts::of($user) !== null;
    }

    /**
     * For this principal: the account itself, one of the person's other
     * accounts («crear también para mis otras cuentas», §2.6), or an
     * administrator for anyone.
     */
    public function create(User $user, Account $principal): bool
    {
        $mine = DelegationAccounts::of($user);

        if ($mine === null) {
            return false;
        }

        return $mine->equals($principal)
            || DelegationAccounts::isAdmin($user)
            || DelegationAccounts::isLinkedTo($user, $principal);
    }

    /**
     * New dates (§2.2): whoever may create it, never on a revoked one.
     */
    public function update(User $user, Delegation $delegation): bool
    {
        return ! $delegation->isRevoked() && $this->principalOrAdmin($user, $delegation);
    }

    /**
     * Revoking an already revoked one changes nothing; it is allowed so a
     * second click is not a 403.
     */
    public function revoke(User $user, Delegation $delegation): bool
    {
        return $this->principalOrAdmin($user, $delegation);
    }

    /**
     * Only the substitute account resigns (§2.3).
     */
    public function resign(User $user, Delegation $delegation): bool
    {
        return DelegationAccounts::of($user)?->equals($delegation->substitute()) === true;
    }

    private function principalOrAdmin(User $user, Delegation $delegation): bool
    {
        $mine = DelegationAccounts::of($user);

        return $mine !== null && ($mine->equals($delegation->principal()) || DelegationAccounts::isAdmin($user));
    }
}
