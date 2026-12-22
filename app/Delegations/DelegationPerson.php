<?php

namespace App\Delegations;

use App\Models\Company;

/**
 * How the portal shows and reaches one account of a delegation: its name,
 * email and company, from the synced directory or else from the portal
 * account (DelegationPeople). A delegation itself stores only
 * `{tenant_id, oid}`.
 */
final readonly class DelegationPerson
{
    public function __construct(
        public Account $account,
        public string $name,
        public ?string $email,
        public ?Company $company,
    ) {}

    /**
     * Neither in the directory nor a portal account: only its object ID.
     */
    public static function unknown(Account $account): self
    {
        return new self($account, 'Cuenta '.substr($account->oid, 0, 8), null, null);
    }

    public function companyName(): ?string
    {
        return $this->company?->short_name ?: $this->company?->name;
    }

    /**
     * «Ana Pérez (ana@segurex.com)», for Auditoría and the e-mails.
     */
    public function label(): string
    {
        return $this->email === null ? $this->name : "{$this->name} ({$this->email})";
    }
}
