<?php

namespace App\Models;

use App\Delegations\Account;
use App\Delegations\UtcDateTime;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A delegation (docs/contrato-suplencias.md §5): between `starts_at`
 * (included) and `ends_at` (excluded), the substitute account stands in for
 * the principal account, in every app. It gives no permission by itself
 * (§1, rule 4) and is never inherited in chains (§5.3).
 *
 * Written only through App\Delegations\DelegationWriter, which gives every
 * create, edit and revocation a new global `seq`. Rows are never deleted.
 * «Expired» is not a status: an app compares `ends_at` with the time.
 *
 * Instants are stored in UTC (App\Delegations\UtcDateTime) and read in the
 * app time zone; Eloquent's own timestamps are off so they go through the
 * same cast.
 *
 * @property string $id
 * @property string $principal_tenant_id
 * @property string $principal_oid
 * @property string $substitute_tenant_id
 * @property string $substitute_oid
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property string $status
 * @property string $created_by_tenant_id
 * @property string $created_by_oid
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property CarbonImmutable|null $revoked_at
 * @property string|null $revoked_by_tenant_id
 * @property string|null $revoked_by_oid
 * @property string|null $revoked_via
 * @property int $seq
 */
class Delegation extends Model
{
    public const ID_PREFIX = 'dlg_';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REVOKED = 'revoked';

    /** A person revoked it on the portal screen, the substitute's resignation too. */
    public const VIA_PORTAL = 'portal';

    /** The directory sync revoked it when one of its accounts left (§7.4). */
    public const VIA_DIRECTORY_SYNC = 'directory_sync';

    public const AS_PRINCIPAL = 'principal';

    public const AS_SUBSTITUTE = 'substitute';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'starts_at' => UtcDateTime::class,
            'ends_at' => UtcDateTime::class,
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'revoked_at' => UtcDateTime::class,
            'seq' => 'integer',
        ];
    }

    public function principal(): Account
    {
        return new Account($this->principal_tenant_id, $this->principal_oid);
    }

    public function substitute(): Account
    {
        return new Account($this->substitute_tenant_id, $this->substitute_oid);
    }

    public function createdBy(): Account
    {
        return new Account($this->created_by_tenant_id, $this->created_by_oid);
    }

    /**
     * Null while active, and when the directory sync revoked it (§7.4).
     */
    public function revokedBy(): ?Account
    {
        return $this->revoked_by_tenant_id === null || $this->revoked_by_oid === null
            ? null
            : new Account($this->revoked_by_tenant_id, $this->revoked_by_oid);
    }

    public function isRevoked(): bool
    {
        return $this->status === self::STATUS_REVOKED;
    }

    /**
     * In force at `$at` for this account in this role (§5.3, §6): active
     * and `starts_at ≤ at < ends_at`. Only direct delegations: a chain is
     * never followed.
     *
     * @param  Builder<self>  $query
     * @param  self::AS_PRINCIPAL|self::AS_SUBSTITUTE  $role
     */
    public function scopeInForce(Builder $query, Account $account, string $role, DateTimeInterface $at): void
    {
        $at = UtcDateTime::toStorage($at);

        $query->where("{$role}_tenant_id", $account->tenantId)
            ->where("{$role}_oid", $account->oid)
            ->where('status', self::STATUS_ACTIVE)
            ->where('starts_at', '<=', $at)
            ->where('ends_at', '>', $at);
    }

    /**
     * Active rows where the account is the principal or the substitute.
     *
     * @param  Builder<self>  $query
     */
    public function scopeActiveFor(Builder $query, Account $account): void
    {
        $query->where('status', self::STATUS_ACTIVE)
            ->where(fn (Builder $either) => $either
                ->where(fn (Builder $principal) => $principal
                    ->where('principal_tenant_id', $account->tenantId)
                    ->where('principal_oid', $account->oid))
                ->orWhere(fn (Builder $substitute) => $substitute
                    ->where('substitute_tenant_id', $account->tenantId)
                    ->where('substitute_oid', $account->oid)));
    }

    /**
     * A row is never deleted (§7.3): an app's copy learns of a revocation
     * only through the row and its new `seq`.
     */
    protected static function booted(): void
    {
        static::deleting(fn () => false);
    }
}
