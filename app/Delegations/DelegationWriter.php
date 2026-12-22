<?php

namespace App\Delegations;

use App\Models\Delegation;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Every write of a delegation (docs/contrato-suplencias.md §2, §5, §7):
 * create, edit (`starts_at` and `ends_at` only), revoke on the portal and
 * revoke by the directory sync. The portal screen and the directory sync both
 * go through here.
 *
 * Each write runs in its own transaction (a savepoint inside a caller's) and
 * first takes the next `seq` from the locked counter row
 * (DelegationSequence): the counter lock is the first lock of the writer's
 * own transaction, before any delegation row, so every change reaches the
 * feed in commit order. A caller's outer transaction may already hold other
 * locks: inside DirectorySync::store() the tenant's `directory_entries` are
 * written first and revokeForAccounts() runs after, in a savepoint. A write
 * that turns out to change nothing rolls back (UnchangedDelegation; only its
 * savepoint when nested), so it spends no `seq`.
 *
 * Only the invariants of the data live here: two different accounts, a
 * non-empty interval, a revoked delegation is final, and no overlap with
 * another active delegation of the same principal and substitute (§2.4).
 * The overlap is read after the counter lock, which every write takes first,
 * so two simultaneous writes of one pair cannot both pass it. Who may write
 * and the screen's other rules (§2.1, §2.4) belong to the caller
 * (DelegationActions).
 */
final class DelegationWriter
{
    /** Accounts per query when the directory revokes many at once. */
    private const ACCOUNTS_PER_QUERY = 100;

    public function create(Account $principal, Account $substitute, DateTimeInterface $startsAt, DateTimeInterface $endsAt, Account $createdBy): Delegation
    {
        if ($principal->equals($substitute)) {
            throw new InvalidArgumentException('The substitute must be another account than the principal.');
        }

        self::assertInterval($startsAt, $endsAt);

        return DB::transaction(function () use ($principal, $substitute, $startsAt, $endsAt, $createdBy) {
            $seq = DelegationSequence::next();
            self::assertNoOverlap($principal, $substitute, $startsAt, $endsAt);
            $now = CarbonImmutable::now();

            $delegation = new Delegation;
            $delegation->forceFill([
                'id' => Delegation::ID_PREFIX.Str::ulid(),
                'principal_tenant_id' => $principal->tenantId,
                'principal_oid' => $principal->oid,
                'substitute_tenant_id' => $substitute->tenantId,
                'substitute_oid' => $substitute->oid,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'status' => Delegation::STATUS_ACTIVE,
                'created_by_tenant_id' => $createdBy->tenantId,
                'created_by_oid' => $createdBy->oid,
                'created_at' => $now,
                'updated_at' => $now,
                'seq' => $seq,
            ])->save();

            return $delegation;
        });
    }

    /**
     * New `starts_at` and `ends_at` (§2.2). The same instants change
     * nothing and keep the `seq`. A revoked delegation is final: editing it
     * throws, also when the caller still holds a copy from before the
     * revocation. Moving it over another active delegation of the same pair
     * throws OverlappingDelegation.
     */
    public function edit(Delegation $delegation, DateTimeInterface $startsAt, DateTimeInterface $endsAt): Delegation
    {
        self::assertInterval($startsAt, $endsAt);

        try {
            return DB::transaction(function () use ($delegation, $startsAt, $endsAt) {
                $seq = DelegationSequence::next();
                $current = $this->lockRow($delegation);

                if ($current->isRevoked()) {
                    throw new LogicException('A revoked delegation cannot be edited.');
                }

                if (UtcDateTime::toStorage($current->starts_at) === UtcDateTime::toStorage($startsAt)
                    && UtcDateTime::toStorage($current->ends_at) === UtcDateTime::toStorage($endsAt)) {
                    throw new UnchangedDelegation($current);
                }

                self::assertNoOverlap($current->principal(), $current->substitute(), $startsAt, $endsAt, $current->id);

                $current->forceFill([
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'updated_at' => CarbonImmutable::now(),
                    'seq' => $seq,
                ])->save();

                return $current;
            });
        } catch (UnchangedDelegation $unchanged) {
            return $unchanged->delegation;
        }
    }

    /**
     * Revoked on the portal by a person (§7.3): the principal, an
     * administrator, or the substitute resigning (§2.3). Revoking a revoked
     * delegation changes nothing.
     */
    public function revoke(Delegation $delegation, Account $by): Delegation
    {
        try {
            return DB::transaction(function () use ($delegation, $by) {
                $seq = DelegationSequence::next();
                $current = $this->lockRow($delegation);

                if ($current->isRevoked()) {
                    throw new UnchangedDelegation($current);
                }

                $this->markRevoked($current, $seq, $by, Delegation::VIA_PORTAL);

                return $current;
            });
        } catch (UnchangedDelegation $unchanged) {
            return $unchanged->delegation;
        }
    }

    /**
     * The directory sync deactivated or removed these accounts (§7.4):
     * their active delegations, as principal or as substitute, are revoked
     * with no account in `revoked_by` and `revoked_via: "directory_sync"`,
     * each with its own `seq`, in `seq` order. Returns how many.
     *
     * @param  iterable<Account>  $accounts
     */
    public function revokeForAccounts(iterable $accounts): int
    {
        $chunks = collect($accounts)->chunk(self::ACCOUNTS_PER_QUERY);

        if ($chunks->isEmpty()) {
            return 0;
        }

        try {
            return $this->revokeMatching($chunks);
        } catch (UnchangedDelegation) {
            return 0;
        }
    }

    /**
     * @param  Collection<int, Collection<int, Account>>  $chunks
     */
    private function revokeMatching(Collection $chunks): int
    {
        return DB::transaction(function () use ($chunks) {
            // The counter lock comes first, even when nothing matches.
            $seq = DelegationSequence::next();
            $revoked = 0;

            foreach ($chunks as $chunk) {
                $matches = Delegation::query()
                    ->where('status', Delegation::STATUS_ACTIVE)
                    ->where(function (Builder $query) use ($chunk) {
                        foreach ($chunk as $account) {
                            $query->orWhere(fn (Builder $either) => $either->activeFor($account));
                        }
                    })
                    ->orderBy('seq')
                    ->lockForUpdate()
                    ->get();

                foreach ($matches as $delegation) {
                    if ($revoked > 0) {
                        $seq = DelegationSequence::next();
                    }

                    $this->markRevoked($delegation, $seq, null, Delegation::VIA_DIRECTORY_SYNC);
                    $revoked++;
                }
            }

            if ($revoked === 0) {
                throw new UnchangedDelegation;
            }

            return $revoked;
        });
    }

    private function markRevoked(Delegation $delegation, int $seq, ?Account $by, string $via): void
    {
        $now = CarbonImmutable::now();

        $delegation->forceFill([
            'status' => Delegation::STATUS_REVOKED,
            'revoked_at' => $now,
            'revoked_by_tenant_id' => $by?->tenantId,
            'revoked_by_oid' => $by?->oid,
            'revoked_via' => $via,
            'updated_at' => $now,
            'seq' => $seq,
        ])->save();
    }

    /**
     * The row as it is now, locked until the commit: never the caller's
     * copy, which may predate another write.
     */
    private function lockRow(Delegation $delegation): Delegation
    {
        return Delegation::query()->whereKey($delegation->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * Another active delegation of the same principal and substitute whose
     * half-open interval meets [starts_at, ends_at) (§2.4, §5.3). Runs after
     * the counter lock: no lock of its own is needed, every writer waits on
     * that one.
     *
     * @throws OverlappingDelegation
     */
    private static function assertNoOverlap(Account $principal, Account $substitute, DateTimeInterface $startsAt, DateTimeInterface $endsAt, ?string $except = null): void
    {
        $existing = Delegation::query()
            ->where('principal_tenant_id', $principal->tenantId)
            ->where('principal_oid', $principal->oid)
            ->where('substitute_tenant_id', $substitute->tenantId)
            ->where('substitute_oid', $substitute->oid)
            ->where('status', Delegation::STATUS_ACTIVE)
            ->where('starts_at', '<', UtcDateTime::toStorage($endsAt))
            ->where('ends_at', '>', UtcDateTime::toStorage($startsAt))
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except))
            ->orderBy('seq')
            ->first();

        if ($existing !== null) {
            throw new OverlappingDelegation($existing);
        }
    }

    private static function assertInterval(DateTimeInterface $startsAt, DateTimeInterface $endsAt): void
    {
        if (UtcDateTime::toStorage($startsAt) >= UtcDateTime::toStorage($endsAt)) {
            throw new InvalidArgumentException('A delegation must end after it starts.');
        }
    }
}
