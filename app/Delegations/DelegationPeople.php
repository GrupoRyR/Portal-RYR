<?php

namespace App\Delegations;

use App\Catalog\AppSearch;
use App\Models\DirectoryEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The people behind delegation accounts, read from the synced directory
 * (App\Models\DirectoryEntry) and the portal accounts, always by
 * `{tenant_id, oid}`, never by email (docs/contrato-suplencias.md §4).
 *
 * The substitute picker searches the directory of every active company,
 * not only the viewer's own: a substitute may be in another tenant (§2.4).
 * It shows only name, title, company and email, needs MIN_SEARCH
 * characters and lists at most MAX_RESULTS people.
 */
final class DelegationPeople
{
    public const MIN_SEARCH = 3;

    public const MAX_RESULTS = 10;

    /** Accounts per query when many rows are shown at once. */
    private const ACCOUNTS_PER_QUERY = 100;

    public static function key(Account $account): string
    {
        return $account->tenantId.'|'.$account->oid;
    }

    /**
     * Name, email and company of each account: the directory first (what
     * Microsoft says today), then the portal account, else unknown.
     *
     * @param  iterable<Account>  $accounts
     * @return array<string, DelegationPerson> By key().
     */
    public static function resolve(iterable $accounts): array
    {
        $wanted = collect($accounts)->keyBy(fn (Account $account) => self::key($account));
        $people = [];

        foreach ($wanted->chunk(self::ACCOUNTS_PER_QUERY) as $chunk) {
            $entries = self::matching(DirectoryEntry::query()->with('company'), $chunk)
                ->get(['id', 'company_id', 'tenant_id', 'azure_oid', 'display_name', 'email']);

            foreach ($entries as $entry) {
                $account = new Account($entry->tenant_id, $entry->azure_oid);
                $people[self::key($account)] = new DelegationPerson($account, $entry->display_name, $entry->email, $entry->company);
            }

            $missing = $chunk->reject(fn (Account $account, string $key) => isset($people[$key]));

            if ($missing->isEmpty()) {
                continue;
            }

            $users = self::matching(User::query()->with('company')->where('is_emergency', false), $missing)
                ->get(['id', 'company_id', 'tenant_id', 'azure_oid', 'name', 'email']);

            foreach ($users as $user) {
                $account = new Account($user->tenant_id, $user->azure_oid);
                $people[self::key($account)] = new DelegationPerson($account, $user->name, $user->email, $user->company);
            }
        }

        foreach ($wanted as $key => $account) {
            $people[$key] ??= DelegationPerson::unknown($account);
        }

        return $people;
    }

    public static function one(Account $account): DelegationPerson
    {
        return self::resolve([$account])[self::key($account)];
    }

    /**
     * In the synced directory of an active company (§2.4: «basta con que
     * tenga cuenta allí, aunque nunca haya entrado al portal»). A plain
     * read, before any write transaction.
     */
    public static function inDirectory(Account $account): bool
    {
        return self::directory()
            ->where('tenant_id', $account->tenantId)
            ->where('azure_oid', $account->oid)
            ->exists();
    }

    /**
     * One entry of the picker, by its id; null when it left the directory.
     */
    public static function entry(int|string|null $id): ?DirectoryEntry
    {
        if (! is_numeric($id)) {
            return null;
        }

        return self::directory()->with('company')->whereKey((int) $id)->first();
    }

    /**
     * The picker: every word of the search in name, title, area, office or
     * email, ignoring accents and case, like /personas.
     *
     * @return Collection<int, DirectoryEntry>
     */
    public static function search(string $query): Collection
    {
        $search = new AppSearch($query);

        if (mb_strlen(trim($search->query())) < self::MIN_SEARCH) {
            return collect();
        }

        return self::directory()
            ->with('company')
            ->matching($search)
            ->orderBy('display_name')
            ->orderBy('id')
            ->limit(self::MAX_RESULTS)
            ->get(['id', 'company_id', 'tenant_id', 'azure_oid', 'display_name', 'job_title', 'department', 'email'])
            ->toBase();
    }

    public static function accountOf(DirectoryEntry $entry): Account
    {
        return new Account($entry->tenant_id, $entry->azure_oid);
    }

    /**
     * @return Builder<DirectoryEntry>
     */
    private static function directory(): Builder
    {
        return DirectoryEntry::query()->whereHas('company', fn (Builder $company) => $company->where('is_active', true));
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  Collection<string, Account>  $accounts
     * @return Builder<TModel>
     */
    private static function matching(Builder $query, Collection $accounts): Builder
    {
        return $query->where(function (Builder $either) use ($accounts) {
            foreach ($accounts as $account) {
                $either->orWhere(fn (Builder $one) => $one->where('tenant_id', $account->tenantId)->where('azure_oid', $account->oid));
            }
        });
    }
}
