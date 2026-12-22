<?php

namespace App\Delegations;

use InvalidArgumentException;

/**
 * One Microsoft account of a delegation: `{tenant_id, oid}`
 * (docs/contrato-suplencias.md §4), never the email nor `person_id`. Both
 * GUIDs are kept in lower case, like the assignee of the tasks contract, so
 * two spellings of one account are the same account.
 */
final class Account
{
    private const GUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    public readonly string $tenantId;

    public readonly string $oid;

    public function __construct(string $tenantId, string $oid)
    {
        $tenantId = strtolower(trim($tenantId));
        $oid = strtolower(trim($oid));

        if (preg_match(self::GUID, $tenantId) !== 1 || preg_match(self::GUID, $oid) !== 1) {
            throw new InvalidArgumentException('An account is a tenant id and an object id, both GUIDs.');
        }

        $this->tenantId = $tenantId;
        $this->oid = $oid;
    }

    public function equals(self $other): bool
    {
        return $this->tenantId === $other->tenantId && $this->oid === $other->oid;
    }

    /**
     * @return array{tenant_id: string, oid: string}
     */
    public function toArray(): array
    {
        return ['tenant_id' => $this->tenantId, 'oid' => $this->oid];
    }
}
