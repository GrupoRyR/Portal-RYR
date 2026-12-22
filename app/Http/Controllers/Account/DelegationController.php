<?php

namespace App\Http\Controllers\Account;

use App\Catalog\AppSearch;
use App\Delegations\Account;
use App\Delegations\DelegationAccounts;
use App\Delegations\DelegationActions;
use App\Delegations\DelegationPeople;
use App\Delegations\DelegationTime;
use App\Http\Controllers\Controller;
use App\Models\Delegation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * «Mis suplencias» (/suplencias, docs/contrato-suplencias.md §2): the
 * delegations of the signed-in account as principal («Te suplen») and as
 * substitute («Suples a»), creating one with the directory picker (a GET
 * search, then a POST), new dates, revoking and resigning, each behind a
 * confirmation page because a revocation cannot be undone.
 *
 * Plain HTML forms, no Livewire or Alpine: the page works without
 * JavaScript. Every rule lives in App\Delegations\DelegationActions, which
 * authorizes each action against App\Policies\DelegationPolicy again; the
 * emergency account and accounts without a Microsoft identity get a 403.
 */
class DelegationController extends Controller
{
    /** Rows of each list; older ones stay in Auditoría. */
    public const LIST_LIMIT = 50;

    public function index(Request $request): View
    {
        $user = $this->user($request);
        $mine = DelegationAccounts::of($user);
        $search = new AppSearch(is_string($request->query('buscar')) ? $request->query('buscar') : null);

        $asPrincipal = $this->rows($mine, Delegation::AS_PRINCIPAL);
        $asSubstitute = $this->rows($mine, Delegation::AS_SUBSTITUTE);

        return view('account.suplencias', [
            'asPrincipal' => $asPrincipal,
            'asSubstitute' => $asSubstitute,
            'people' => DelegationPeople::resolve($asPrincipal->concat($asSubstitute)->flatMap(fn (Delegation $row) => [$row->principal(), $row->substitute()])),
            'query' => $search->query(),
            'results' => DelegationPeople::search($search->query()),
            'linked' => DelegationAccounts::linkedOf($user),
            'now' => CarbonImmutable::now(),
        ]);
    }

    public function store(Request $request, DelegationActions $actions): RedirectResponse
    {
        $user = $this->user($request);
        $linked = DelegationAccounts::linkedOf($user);

        $alsoForErrors = Validator::make($request->only('also_for'), [
            'also_for' => ['nullable', 'array'],
            'also_for.*' => [Rule::in($linked->pluck('id')->all())],
        ], [
            'also_for.array' => 'Elige tus otras cuentas de la lista.',
            'also_for.*.in' => 'Esa cuenta no es una de tus cuentas vinculadas.',
        ])->errors()->messages();

        $substitute = $request->input('substitute');
        $entry = DelegationPeople::entry($substitute);
        [$startsAt, $endsAt] = $this->interval($request, array_filter([
            'substitute' => match (true) {
                blank($substitute) => 'Busca y elige a la suplente.',
                $entry === null => 'Esa persona ya no está en el directorio. Búscala de nuevo.',
                default => null,
            },
            ...array_map(fn (array $messages) => $messages[0], $alsoForErrors),
        ]));

        $alsoFor = $linked->whereIn('id', array_map('intval', (array) $request->input('also_for', [])))
            ->map(fn (User $account) => DelegationAccounts::of($account))
            ->values()
            ->all();

        $actions->create($user, DelegationAccounts::of($user), DelegationPeople::accountOf($entry), $startsAt, $endsAt, $alsoFor);

        return redirect()->route('delegations.index')->with('status', "Listo: {$entry->display_name} es tu suplente del ".DelegationTime::short($startsAt).' al '.DelegationTime::short($endsAt).'.');
    }

    public function edit(Request $request, Delegation $delegation): View
    {
        Gate::authorize('update', $delegation);

        return view('account.suplencias-editar', [
            'delegation' => $delegation,
            'substitute' => DelegationPeople::one($delegation->substitute()),
        ]);
    }

    public function update(Request $request, Delegation $delegation, DelegationActions $actions): RedirectResponse
    {
        $user = $this->user($request);
        [$startsAt, $endsAt] = $this->interval($request);
        $name = DelegationPeople::one($delegation->substitute())->name;

        $edited = $actions->edit($user, $delegation, $startsAt, $endsAt);

        return redirect()->route('delegations.index')->with('status', $edited === null
            ? 'No cambiaste ninguna fecha.'
            : "Cambiaste las fechas de la suplencia de {$name}.");
    }

    public function confirmRevoke(Request $request, Delegation $delegation): View
    {
        Gate::authorize('revoke', $delegation);

        return $this->confirmation($delegation, 'revoke');
    }

    public function revoke(Request $request, Delegation $delegation, DelegationActions $actions): RedirectResponse
    {
        $name = DelegationPeople::one($delegation->substitute())->name;
        $done = $actions->revoke($this->user($request), $delegation);

        return redirect()->route('delegations.index')->with('status', $done
            ? "Revocaste la suplencia de {$name}."
            : 'Esa suplencia ya estaba revocada.');
    }

    public function confirmResign(Request $request, Delegation $delegation): View
    {
        Gate::authorize('resign', $delegation);

        return $this->confirmation($delegation, 'resign');
    }

    public function resign(Request $request, Delegation $delegation, DelegationActions $actions): RedirectResponse
    {
        $name = DelegationPeople::one($delegation->principal())->name;
        $done = $actions->resign($this->user($request), $delegation);

        return redirect()->route('delegations.index')->with('status', $done
            ? "Renunciaste a suplir a {$name}. Le avisamos por correo."
            : 'Esa suplencia ya estaba revocada.');
    }

    /**
     * The signed-in account, if it can have delegations at all.
     */
    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->can('viewOwn', Delegation::class), 403);

        return $user;
    }

    /**
     * @param  Delegation::AS_PRINCIPAL|Delegation::AS_SUBSTITUTE  $role
     * @return Collection<int, Delegation>
     */
    private function rows(Account $account, string $role): Collection
    {
        return Delegation::query()
            ->where("{$role}_tenant_id", $account->tenantId)
            ->where("{$role}_oid", $account->oid)
            ->orderByDesc('starts_at')
            ->orderByDesc('seq')
            ->limit(self::LIST_LIMIT)
            ->get();
    }

    /**
     * The two instants of the form, refused together with $errors of the
     * other fields, so the person sees every problem at once.
     *
     * @param  array<string, string>  $errors
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     *
     * @throws ValidationException
     */
    private function interval(Request $request, array $errors = []): array
    {
        $startsAt = DelegationTime::parse($request->input('starts_at'));
        $endsAt = DelegationTime::parse($request->input('ends_at'));

        $errors += array_filter([
            'starts_at' => match (true) {
                blank($request->input('starts_at')) => 'Escribe la fecha y la hora de inicio.',
                $startsAt === null => 'Escribe una fecha y una hora de inicio válidas.',
                default => null,
            },
            'ends_at' => match (true) {
                blank($request->input('ends_at')) => 'Escribe la fecha y la hora de fin.',
                $endsAt === null => 'Escribe una fecha y una hora de fin válidas.',
                default => null,
            },
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$startsAt, $endsAt];
    }

    /**
     * @param  'revoke'|'resign'  $mode
     */
    private function confirmation(Delegation $delegation, string $mode): View
    {
        $people = DelegationPeople::resolve([$delegation->principal(), $delegation->substitute()]);

        return view('account.suplencias-confirmar', [
            'delegation' => $delegation,
            'mode' => $mode,
            'principal' => $people[DelegationPeople::key($delegation->principal())],
            'substitute' => $people[DelegationPeople::key($delegation->substitute())],
        ]);
    }
}
