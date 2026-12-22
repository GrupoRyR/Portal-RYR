<?php

namespace App\Livewire\Admin;

use App\Delegations\Account;
use App\Delegations\DelegationActions;
use App\Delegations\DelegationPeople;
use App\Delegations\DelegationTime;
use App\Delegations\UtcDateTime;
use App\Models\Delegation;
use App\Models\DirectoryEntry;
use App\Models\User;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Administración › Suplencias (docs/contrato-suplencias.md §2.1): a portal
 * administrator sees every delegation of the portal and creates one for
 * anyone, changes its dates or revokes it. The principal and the substitute
 * are picked from the directory of every active company (DelegationPeople).
 *
 * Every action goes through App\Delegations\DelegationActions, which
 * authorizes it again against App\Policies\DelegationPolicy and checks the
 * rules of §2.4; the component only reads the form. Resigning is the
 * substitute's own action, on «Mis suplencias».
 */
class DelegationManager extends Component
{
    use AuthorizesRequests;
    use WithPagination;

    public const PER_PAGE = 25;

    /** People whose name or e-mail matches the list search, at most. */
    private const SEARCH_ACCOUNTS = 200;

    public const STATES = [
        'open' => 'Vigentes y programadas',
        'all' => 'Todas',
    ];

    #[Url(as: 'estado')]
    public string $state = 'open';

    #[Url(as: 'q')]
    public string $search = '';

    #[Locked]
    public bool $creating = false;

    public string $principalSearch = '';

    #[Locked]
    public ?int $principalId = null;

    public string $substituteSearch = '';

    #[Locked]
    public ?int $substituteId = null;

    public string $startsAt = '';

    public string $endsAt = '';

    #[Locked]
    public ?string $editingId = null;

    public string $editStartsAt = '';

    public string $editEndsAt = '';

    #[Locked]
    public ?string $revokingId = null;

    /** Confirmation of the last change, read by screen readers. */
    #[Locked]
    public string $notice = '';

    public function mount(): void
    {
        $this->authorize('viewAny', Delegation::class);
    }

    public function updatedState(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function startCreating(): void
    {
        $this->authorize('viewAny', Delegation::class);

        $this->reset('principalSearch', 'principalId', 'substituteSearch', 'substituteId', 'startsAt', 'endsAt', 'editingId', 'revokingId');
        $this->resetErrorBag();
        $this->creating = true;
    }

    public function cancel(): void
    {
        $this->reset('creating', 'principalSearch', 'principalId', 'substituteSearch', 'substituteId', 'startsAt', 'endsAt', 'editingId', 'editStartsAt', 'editEndsAt', 'revokingId');
        $this->resetErrorBag();
    }

    public function choosePrincipal(int $entryId): void
    {
        $this->principalId = DelegationPeople::entry($entryId)?->id;
        $this->principalSearch = '';
    }

    public function chooseSubstitute(int $entryId): void
    {
        $this->substituteId = DelegationPeople::entry($entryId)?->id;
        $this->substituteSearch = '';
    }

    public function clearPrincipal(): void
    {
        $this->principalId = null;
    }

    public function clearSubstitute(): void
    {
        $this->substituteId = null;
    }

    public function create(DelegationActions $actions): void
    {
        $this->authorize('viewAny', Delegation::class);

        $principal = DelegationPeople::entry($this->principalId);
        $substitute = DelegationPeople::entry($this->substituteId);
        $startsAt = DelegationTime::parse($this->startsAt);
        $endsAt = DelegationTime::parse($this->endsAt);

        $errors = array_filter([
            'principal' => $principal === null ? 'Busca y elige a la titular.' : null,
            'substitute' => $substitute === null ? 'Busca y elige a la suplente.' : null,
            'starts_at' => $startsAt === null ? 'Escribe la fecha y la hora de inicio.' : null,
            'ends_at' => $endsAt === null ? 'Escribe la fecha y la hora de fin.' : null,
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $actions->create($this->admin(), DelegationPeople::accountOf($principal), DelegationPeople::accountOf($substitute), $startsAt, $endsAt);

        $this->cancel();
        $this->notice = "Listo: {$substitute->display_name} es suplente de {$principal->display_name} del ".DelegationTime::short($startsAt).' al '.DelegationTime::short($endsAt).'.';
    }

    public function startEditing(string $id): void
    {
        $delegation = $this->find($id);
        $this->authorize('update', $delegation);

        $this->cancel();
        $this->editingId = $delegation->id;
        $this->editStartsAt = DelegationTime::input($delegation->starts_at);
        $this->editEndsAt = DelegationTime::input($delegation->ends_at);
    }

    public function saveDates(DelegationActions $actions): void
    {
        $delegation = $this->find((string) $this->editingId);
        $startsAt = DelegationTime::parse($this->editStartsAt);
        $endsAt = DelegationTime::parse($this->editEndsAt);

        $errors = array_filter([
            'starts_at' => $startsAt === null ? 'Escribe la fecha y la hora de inicio.' : null,
            'ends_at' => $endsAt === null ? 'Escribe la fecha y la hora de fin.' : null,
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $edited = $actions->edit($this->admin(), $delegation, $startsAt, $endsAt);
        $name = DelegationPeople::one($delegation->substitute())->name;

        $this->cancel();
        $this->notice = $edited === null ? 'No cambiaste ninguna fecha.' : "Cambiaste las fechas de la suplencia de {$name}.";
    }

    public function confirmRevoke(string $id): void
    {
        $delegation = $this->find($id);
        $this->authorize('revoke', $delegation);

        $this->cancel();
        $this->revokingId = $delegation->id;
    }

    public function revoke(DelegationActions $actions): void
    {
        $delegation = $this->find((string) $this->revokingId);
        $people = DelegationPeople::resolve([$delegation->principal(), $delegation->substitute()]);
        $done = $actions->revoke($this->admin(), $delegation);

        $this->cancel();
        $this->notice = $done
            ? 'Revocaste la suplencia de '.$people[DelegationPeople::key($delegation->substitute())]->name.' para '.$people[DelegationPeople::key($delegation->principal())]->name.'.'
            : 'Esa suplencia ya estaba revocada.';
    }

    public function render(): View
    {
        $this->authorize('viewAny', Delegation::class);

        $now = CarbonImmutable::now();
        $state = array_key_exists($this->state, self::STATES) ? $this->state : 'open';

        $delegations = Delegation::query()
            ->when($state === 'open', fn (Builder $query) => $query
                ->where('status', Delegation::STATUS_ACTIVE)
                ->where('ends_at', '>', UtcDateTime::toStorage($now)))
            ->when(mb_strlen(trim($this->search)) >= 2, fn (Builder $query) => $this->matchingPeople($query, trim($this->search)))
            ->orderByDesc('starts_at')
            ->orderByDesc('seq')
            ->paginate(self::PER_PAGE);

        $accounts = collect($delegations->items())->flatMap(fn (Delegation $row) => [$row->principal(), $row->substitute(), $row->createdBy()]);

        return view('livewire.admin.delegation-manager', [
            'delegations' => $delegations,
            'people' => DelegationPeople::resolve($accounts),
            'now' => $now,
            'principal' => $this->creating ? DelegationPeople::entry($this->principalId) : null,
            'substitute' => $this->creating ? DelegationPeople::entry($this->substituteId) : null,
            'principalResults' => $this->creating ? DelegationPeople::search($this->principalSearch) : collect(),
            'substituteResults' => $this->creating ? DelegationPeople::search($this->substituteSearch) : collect(),
            'revoking' => $this->revokingId === null ? null : Delegation::query()->find($this->revokingId),
        ]);
    }

    private function admin(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function find(string $id): Delegation
    {
        return Delegation::query()->findOrFail($id);
    }

    /**
     * Rows where the principal or the substitute is someone whose name or
     * e-mail holds the search, in the directory or among portal accounts.
     *
     * @param  Builder<Delegation>  $query
     */
    private function matchingPeople(Builder $query, string $term): void
    {
        $like = Like::contains(mb_strtolower($term));

        /** @var Collection<int, Account> $accounts */
        $accounts = DirectoryEntry::query()
            ->where(fn (Builder $either) => $either
                ->whereRaw('lower(display_name) like ? '.Like::ESCAPE, [$like])
                ->orWhereRaw('lower(email) like ? '.Like::ESCAPE, [$like]))
            ->limit(self::SEARCH_ACCOUNTS)
            ->get(['tenant_id', 'azure_oid'])
            ->concat(User::query()
                ->whereNotNull('tenant_id')
                ->whereNotNull('azure_oid')
                ->where(fn (Builder $either) => $either
                    ->whereRaw('lower(name) like ? '.Like::ESCAPE, [$like])
                    ->orWhereRaw('lower(email) like ? '.Like::ESCAPE, [$like]))
                ->limit(self::SEARCH_ACCOUNTS)
                ->get(['tenant_id', 'azure_oid']))
            ->map(fn ($row) => new Account($row->tenant_id, $row->azure_oid))
            ->unique(fn (Account $account) => DelegationPeople::key($account));

        $query->where(function (Builder $either) use ($accounts) {
            // Nobody matches: no row either.
            $either->whereRaw('1 = 0');

            foreach ($accounts as $account) {
                foreach ([Delegation::AS_PRINCIPAL, Delegation::AS_SUBSTITUTE] as $role) {
                    $either->orWhere(fn (Builder $one) => $one
                        ->where("{$role}_tenant_id", $account->tenantId)
                        ->where("{$role}_oid", $account->oid));
                }
            }
        });
    }
}
