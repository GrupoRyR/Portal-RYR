<?php

namespace App\Delegations;

use App\Models\Delegation;
use RuntimeException;

/**
 * Internal to DelegationWriter: thrown inside a write's transaction when the
 * write changes nothing, so the transaction rolls back and the counter keeps
 * its `seq`. Carries the delegation as it is, if there is one.
 */
final class UnchangedDelegation extends RuntimeException
{
    public function __construct(public readonly ?Delegation $delegation = null)
    {
        parent::__construct('The delegation write changed nothing.');
    }
}
