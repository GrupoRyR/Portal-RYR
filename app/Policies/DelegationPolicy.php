<?php

namespace App\Policies;

use App\Delegations\Account;
use App\Delegations\DelegationAccounts;
use App\Models\Delegation;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Who may do what with a delegation (docs/contrato-suplencias.md §2.1):
 * the principal account and a portal administrator (`portal_admin`,
 * `super_admin`) create, edit and revoke; the substitute account only
 * resigns. The emergency account, a guest (B2B) of another organization and
 * an account without a Microsoft identity can do none of it
 * (DelegationAccounts::of()). Nobody else: not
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
     * For this principal: the account itself, or an administrator for
     * anyone. Never through linked accounts: the person never authorizes
     * (Tests\Unit\Auth\PersonNeverAuthorizesTest).
     */
    public function create(User $user, Account $principal): bool
    {
        $mine = DelegationAccounts::of($user);

        if ($mine === null) {
            return false;
        }

        return $mine->equals($principal) || DelegationAccounts::isAdmin($user);
    }

    /**
     * New dates (§2.2): whoever may create it, never on a revoked one nor
     * on one whose end already came (0.1.3: an ended one is final too).
     */
    public function update(User $user, Delegation $delegation): bool
    {
        return $this->open($delegation) && $this->principalOrAdmin($user, $delegation);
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
     * Only the substitute account resigns (§2.3), and only while it is not
     * over: an ended or revoked one admits no resignation (0.1.3), so the
     * principal and the administrators are never told to name another
     * substitute for nothing.
     */
    public function resign(User $user, Delegation $delegation): bool
    {
        return $this->open($delegation)
            && DelegationAccounts::of($user)?->equals($delegation->substitute()) === true;
    }

    /**
     * Neither revoked nor ended.
     */
    private function open(Delegation $delegation): bool
    {
        return ! $delegation->isRevoked() && CarbonImmutable::now()->lt($delegation->ends_at);
    }

    private function principalOrAdmin(User $user, Delegation $delegation): bool
    {
        $mine = DelegationAccounts::of($user);

        return $mine !== null && ($mine->equals($delegation->principal()) || DelegationAccounts::isAdmin($user));
    }
}
