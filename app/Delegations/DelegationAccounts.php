<?php

namespace App\Delegations;

use App\Models\User;

/**
 * The delegation account of a portal account (docs/contrato-suplencias.md
 * §2.1, §4): its `{tenant_id, oid}`. The emergency account and an account
 * without a Microsoft identity have none, so they can do nothing with
 * delegations: they would have no account to write in `created_by` or
 * `revoked_by`. Neither has a guest (B2B) of another organization: it is
 * not in the synced directory (§7.4), so it never opens /suplencias nor its
 * search of every company's directory (like DirectoryEntry::companyIdFor()).
 */
final class DelegationAccounts
{
    /** «Administrador del portal» of §2.1 (manual de administración §1.2). */
    public const ADMIN_ROLES = ['super_admin', 'portal_admin'];

    public static function of(?User $user): ?Account
    {
        if ($user === null || $user->is_emergency || $user->is_guest === true || $user->tenant_id === null || $user->azure_oid === null) {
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
}
