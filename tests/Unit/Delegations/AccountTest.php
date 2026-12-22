<?php

namespace Tests\Unit\Delegations;

use App\Delegations\Account;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An account of a delegation is `{tenant_id, oid}` (docs/contrato-suplencias.md
 * §4): two GUIDs, kept in lower case like the assignee of the tasks contract.
 */
class AccountTest extends TestCase
{
    private const TENANT = '6f1c2a9e-0000-4000-8000-000000000001';

    private const OID = '0b7d5e3a-0000-4000-8000-000000000002';

    public function test_it_keeps_both_guids_in_lower_case_without_spaces(): void
    {
        $account = new Account(' '.strtoupper(self::TENANT), strtoupper(self::OID).' ');

        $this->assertSame(self::TENANT, $account->tenantId);
        $this->assertSame(self::OID, $account->oid);
        $this->assertSame(['tenant_id' => self::TENANT, 'oid' => self::OID], $account->toArray());
    }

    public function test_two_accounts_are_equal_only_with_the_same_tenant_and_oid(): void
    {
        $account = new Account(self::TENANT, self::OID);

        $this->assertTrue($account->equals(new Account(strtoupper(self::TENANT), self::OID)));
        $this->assertFalse($account->equals(new Account(self::TENANT, '5c2e8d14-0000-4000-8000-000000000003')));
        $this->assertFalse($account->equals(new Account('6f1c2a9e-0000-4000-8000-000000000009', self::OID)));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function notGuids(): array
    {
        return [
            'empty tenant' => ['', self::OID],
            'empty oid' => [self::TENANT, ''],
            'no dashes' => [str_replace('-', '', self::TENANT), self::OID],
            'not hexadecimal' => [self::TENANT, 'zb7d5e3a-0000-4000-8000-000000000002'],
            'braces' => ['{'.self::TENANT.'}', self::OID],
            'an email' => [self::TENANT, 'ana@segurex.com'],
        ];
    }

    #[DataProvider('notGuids')]
    public function test_anything_but_two_guids_is_refused(string $tenantId, string $oid): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Account($tenantId, $oid);
    }
}
