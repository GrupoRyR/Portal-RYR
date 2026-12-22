<?php

namespace App\Delegations;

use App\Models\User;

/**
 * Contract §2.4: the portal refuses a substitute that is another account of
 * the same person as the principal. This is the only place a delegation
 * looks at `person_id`, and only to REFUSE (contract §2.4 and the tasks
 * contract §8, point 2): it never allows anything, so linked accounts keep
 * never authorizing (Tests\Unit\Auth\PersonNeverAuthorizesTest).
 */
final class SamePerson
{
    public static function accounts(Account $principal, Account $substitute): bool
    {
        $person = User::query()
            ->where('tenant_id', $principal->tenantId)
            ->where('azure_oid', $principal->oid)
            ->value('person_id');

        return $person !== null && User::query()
            ->where('person_id', $person)
            ->where('tenant_id', $substitute->tenantId)
            ->where('azure_oid', $substitute->oid)
            ->exists();
    }
}
