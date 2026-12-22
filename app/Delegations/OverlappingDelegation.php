<?php

namespace App\Delegations;

use App\Models\Delegation;
use RuntimeException;

/**
 * DelegationWriter refused a create or an edit: it would overlap in time
 * another active delegation with the same principal and the same substitute
 * (docs/contrato-suplencias.md §2.4). Nothing was written and no `seq` was
 * spent. Carries the delegation it overlaps.
 */
final class OverlappingDelegation extends RuntimeException
{
    public function __construct(public readonly Delegation $existing)
    {
        parent::__construct('The delegation overlaps another active one with the same principal and substitute.');
    }
}
