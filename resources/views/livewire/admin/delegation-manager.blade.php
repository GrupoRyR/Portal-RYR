{{--
    Administración › Suplencias (App\Livewire\Admin\DelegationManager): every
    delegation of the portal, «Nueva suplencia» with two directory pickers,
    and «Cambiar fechas» and «Revocar» inline (a revocation cannot be undone,
    so it is confirmed). Status is always icon + word. Laid out like the
    events list.
--}}
@use('App\Delegations\DelegationActions')
@use('App\Delegations\DelegationPeople')
@use('App\Delegations\DelegationTime')
@use('App\Livewire\Admin\DelegationManager')
@php
    $field = 'h-11 w-full rounded-[10px] border border-line-strong bg-surface px-3 text-[0.9375rem] text-fg';
    $label = 'text-[0.8125rem] font-semibold';
    $hint = 'text-[0.8125rem] text-fg-muted';
    $error = 'text-[0.8125rem] font-semibold text-status-failure';
    $card = 'flex flex-col gap-[18px] rounded-card border border-line bg-surface p-5 sm:p-6';
    $heading = 'font-sans text-lg font-bold tracking-normal';
    $primary = 'inline-flex min-h-touch items-center gap-2 rounded-control bg-brand-button px-[18px] text-[0.9375rem] font-semibold text-white';
    $secondary = 'inline-flex min-h-touch items-center rounded-control border border-line-strong bg-surface px-4 text-sm font-semibold hover:bg-subtle';
    $small = 'inline-flex min-h-touch shrink-0 items-center rounded-[10px] px-3 text-sm font-semibold text-fg-soft hover:bg-subtle hover:text-fg';
    $danger = 'inline-flex min-h-touch shrink-0 items-center rounded-[10px] px-3 text-sm font-semibold text-fg-soft hover:bg-subtle hover:text-status-failure';
    $chips = [
        'in_force' => 'bg-status-active-bg text-status-active',
        'scheduled' => 'bg-status-scheduled-bg text-status-scheduled',
        'ended' => 'bg-status-neutral-bg text-status-neutral',
        'revoked' => 'bg-status-failure-bg text-status-failure',
    ];
    $invalid = fn (string $name, string $id) => $errors->has($name) ? 'aria-invalid="true" aria-describedby="'.$id.'"' : '';
    $who = fn (\App\Delegations\DelegationPerson $person) => collect([$person->companyName(), $person->email])->filter()->implode(' · ');
@endphp
<div class="flex flex-col gap-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div class="flex flex-col gap-1">
            <h1 class="text-[2rem] leading-tight font-bold">Suplencias</h1>
            <p class="text-[0.9375rem] text-fg-muted">Quién reemplaza a quién y entre qué fechas, en todas las aplicaciones. Una suplencia no da permisos: cada aplicación revisa los roles de la suplente.</p>
        </div>
        @unless ($creating)
            <button type="button" wire:click="startCreating" class="{{ $primary }}">
                <svg class="size-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                Nueva suplencia
            </button>
        @endunless
    </div>

    <p role="status" @class(['rounded-control bg-status-active-bg px-4 py-3 text-sm font-semibold text-status-active', 'sr-only' => $notice === ''])>{{ $notice }}</p>

    @if ($creating)
        <form wire:submit="create" class="{{ $card }}" novalidate>
            <h2 class="{{ $heading }}">Nueva suplencia</h2>

            @if ($errors->any())
                <div role="alert" class="flex flex-col gap-1.5 rounded-control bg-status-failure-bg px-4 py-3 text-sm text-status-failure">
                    <p class="font-semibold">No pudimos crear la suplencia:</p>
                    <ul class="flex flex-col gap-1">
                        @foreach ($errors->all() as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @foreach ([
                ['key' => 'principal', 'title' => 'Titular (quien se ausenta)', 'chosen' => $principal, 'search' => 'principalSearch', 'results' => $principalResults, 'choose' => 'choosePrincipal', 'clear' => 'clearPrincipal'],
                ['key' => 'substitute', 'title' => 'Suplente (quien la reemplaza)', 'chosen' => $substitute, 'search' => 'substituteSearch', 'results' => $substituteResults, 'choose' => 'chooseSubstitute', 'clear' => 'clearSubstitute'],
            ] as $picker)
                <fieldset class="flex flex-col gap-2" @error($picker['key']) aria-describedby="d-{{ $picker['key'] }}-error" @enderror>
                    <legend class="{{ $label }} pb-1.5">{{ $picker['title'] }}</legend>
                    @if ($picker['chosen'])
                        <div class="flex items-center gap-2.5 rounded-[14px] border border-line py-1.5 pr-1.5 pl-3">
                            <span class="flex min-w-0 flex-1 flex-col">
                                <span class="truncate text-sm font-semibold">{{ $picker['chosen']->display_name }}</span>
                                <span class="truncate text-xs text-fg-muted">{{ $picker['chosen']->company?->short_name ?: $picker['chosen']->company?->name }} · {{ $picker['chosen']->email }}</span>
                            </span>
                            <button type="button" wire:click="{{ $picker['clear'] }}" class="{{ $small }}">Cambiar<span class="sr-only"> {{ mb_strtolower($picker['title']) }}</span></button>
                        </div>
                    @else
                        <label for="d-{{ $picker['key'] }}-search" class="sr-only">Buscar {{ mb_strtolower($picker['title']) }}</label>
                        <input id="d-{{ $picker['key'] }}-search" type="search" autocomplete="off" maxlength="100"
                               wire:model.live.debounce.300ms="{{ $picker['search'] }}"
                               placeholder="Nombre, cargo, área o correo (al menos {{ DelegationPeople::MIN_SEARCH }} letras)"
                               class="{{ $field }} placeholder:text-fg-muted">
                        @if ($picker['results']->isNotEmpty())
                            <ul class="flex flex-col divide-y divide-line rounded-[14px] border border-line" aria-label="Resultados">
                                @foreach ($picker['results'] as $result)
                                    <li wire:key="{{ $picker['key'] }}-{{ $result->id }}" class="flex items-center gap-2.5 py-1.5 pr-1.5 pl-3">
                                        <span class="flex min-w-0 flex-1 flex-col">
                                            <span class="truncate text-sm font-semibold">{{ $result->display_name }}</span>
                                            <span class="truncate text-xs text-fg-muted">{{ collect([$result->roleLine(), $result->company?->short_name ?: $result->company?->name, $result->email])->filter()->implode(' · ') }}</span>
                                        </span>
                                        <button type="button" wire:click="{{ $picker['choose'] }}({{ $result->id }})" class="inline-flex min-h-touch shrink-0 items-center rounded-[10px] bg-brand-button px-3 text-sm font-semibold text-white">
                                            Elegir<span class="sr-only"> a {{ $result->display_name }}</span>
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        @elseif (mb_strlen(trim($this->{$picker['search']})) >= DelegationPeople::MIN_SEARCH)
                            <p class="{{ $hint }}">Nadie del directorio coincide con «{{ trim($this->{$picker['search']}) }}».</p>
                        @endif
                    @endif
                    @error($picker['key'])
                        <p id="d-{{ $picker['key'] }}-error" class="{{ $error }}">{{ $message }}</p>
                    @enderror
                </fieldset>
            @endforeach

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="flex flex-col gap-1.5">
                    <label for="d-from" class="{{ $label }}">Desde</label>
                    <input id="d-from" type="datetime-local" wire:model="startsAt" class="{{ $field }}" {!! $invalid('starts_at', 'd-from-error') !!}>
                    @error('starts_at')
                        <p id="d-from-error" class="{{ $error }}">{{ $message }}</p>
                    @enderror
                </div>
                <div class="flex flex-col gap-1.5">
                    <label for="d-to" class="{{ $label }}">Hasta (sin incluir)</label>
                    <input id="d-to" type="datetime-local" wire:model="endsAt" class="{{ $field }}" {!! $invalid('ends_at', 'd-to-error') !!}>
                    @error('ends_at')
                        <p id="d-to-error" class="{{ $error }}">{{ $message }}</p>
                    @enderror
                </div>
            </div>
            <p class="{{ $hint }}">Hora de Bogotá. Empieza ahora o más adelante y dura como máximo {{ DelegationActions::MAX_DAYS }} días. Avisaremos por correo a la suplente y a la titular.</p>

            <div class="flex flex-wrap gap-2.5">
                <button type="submit" class="{{ $primary }}">Crear suplencia</button>
                <button type="button" wire:click="cancel" class="{{ $secondary }}">Cancelar</button>
            </div>
        </form>
    @endif

    <div class="flex flex-wrap items-end justify-between gap-4">
        <nav aria-label="Estado" class="max-w-full overflow-x-auto">
            <ul class="flex w-max gap-1.5 rounded-control bg-subtle p-1">
                @foreach (DelegationManager::STATES as $value => $text)
                    @php($isCurrent = $state === $value)
                    <li>
                        <button type="button" wire:click="$set('state', '{{ $value }}')"@if ($isCurrent) aria-current="page"@endif
                                @class([
                                    'inline-flex h-10 items-center rounded-[9px] px-3.5 text-sm whitespace-nowrap',
                                    'bg-surface font-bold shadow-sm' => $isCurrent,
                                    'font-semibold text-fg-soft hover:text-fg' => ! $isCurrent,
                                ])>{{ $text }}</button>
                    </li>
                @endforeach
            </ul>
        </nav>
        <div class="flex min-w-0 flex-col gap-1.5">
            <label for="d-filter" class="{{ $label }}">Buscar titular o suplente</label>
            <input id="d-filter" type="search" autocomplete="off" maxlength="100" wire:model.live.debounce.300ms="search" placeholder="Nombre o correo" class="{{ $field }} placeholder:text-fg-muted">
        </div>
    </div>

    @if ($delegations->isEmpty())
        <p class="rounded-card border border-line bg-surface px-4 py-10 text-center text-[0.9375rem] text-fg-muted">
            {{ trim($search) !== '' ? 'Ninguna suplencia coincide con la búsqueda.' : ($state === 'open' ? 'No hay suplencias vigentes ni programadas.' : 'Todavía no hay suplencias.') }}
        </p>
    @else
        <ul class="flex flex-col gap-3">
            @foreach ($delegations as $delegation)
                @php($principalPerson = $people[DelegationPeople::key($delegation->principal())])
                @php($substitutePerson = $people[DelegationPeople::key($delegation->substitute())])
                @php($creator = $people[DelegationPeople::key($delegation->createdBy())])
                @php($rowState = DelegationTime::state($delegation, $now))
                @php($badge = DelegationTime::badge($rowState))
                @php($open = in_array($rowState, ['scheduled', 'in_force'], true))
                <li wire:key="delegation-{{ $delegation->id }}" class="flex flex-col gap-3 rounded-[16px] border border-line bg-surface p-3 sm:p-4">
                    <div class="flex flex-wrap items-start gap-3">
                        <span class="flex min-w-0 flex-1 flex-col gap-1.5">
                            <span class="min-w-0 text-base font-bold break-words">{{ $substitutePerson->name }} suple a {{ $principalPerson->name }}</span>
                            <span class="text-sm text-fg-muted">Suplente: {{ $who($substitutePerson) }}</span>
                            <span class="text-sm text-fg-muted">Titular: {{ $who($principalPerson) }}</span>
                            <span class="text-sm text-fg-soft">Del {{ DelegationTime::short($delegation->starts_at) }} al {{ DelegationTime::short($delegation->ends_at) }} (hora de Bogotá)</span>
                            <span class="text-xs text-fg-muted">Creada por {{ $creator->name }} · <code>{{ $delegation->id }}</code></span>
                        </span>
                        <span class="inline-flex shrink-0 items-center gap-1 rounded-lg px-2.5 py-1 text-[0.8125rem] font-semibold whitespace-nowrap {{ $chips[$rowState] }}">
                            <x-home.icon :name="$badge['icon']" stroke-width="2" class="size-4" />{{ $badge['label'] }}
                        </span>
                    </div>

                    @if ($editingId === $delegation->id)
                        <form wire:submit="saveDates" class="flex flex-col gap-3 border-t border-line pt-3" novalidate>
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div class="flex flex-col gap-1.5">
                                    <label for="d-edit-from" class="{{ $label }}">Desde</label>
                                    <input id="d-edit-from" type="datetime-local" wire:model="editStartsAt" class="{{ $field }}" {!! $invalid('starts_at', 'd-edit-from-error') !!}>
                                    @error('starts_at')
                                        <p id="d-edit-from-error" class="{{ $error }}">{{ $message }}</p>
                                    @enderror
                                </div>
                                <div class="flex flex-col gap-1.5">
                                    <label for="d-edit-to" class="{{ $label }}">Hasta (sin incluir)</label>
                                    <input id="d-edit-to" type="datetime-local" wire:model="editEndsAt" class="{{ $field }}" {!! $invalid('ends_at', 'd-edit-to-error') !!}>
                                    @error('ends_at')
                                        <p id="d-edit-to-error" class="{{ $error }}">{{ $message }}</p>
                                    @enderror
                                </div>
                            </div>
                            <p class="{{ $hint }}">Si cambias el inicio, no puede quedar en el pasado. Para cambiar la suplente, revoca esta suplencia y crea otra.</p>
                            <div class="flex flex-wrap gap-2.5">
                                <button type="submit" class="{{ $primary }}">Guardar fechas</button>
                                <button type="button" wire:click="cancel" class="{{ $secondary }}">Cancelar</button>
                            </div>
                        </form>
                    @elseif ($revokingId === $delegation->id)
                        <div role="alert" class="flex flex-col gap-3 border-t border-line pt-3">
                            <p class="text-sm font-semibold">¿Revocar la suplencia de {{ $substitutePerson->name }} para {{ $principalPerson->name }}? No se puede deshacer. Avisaremos por correo a la suplente y a la titular.</p>
                            <div class="flex flex-wrap gap-2.5">
                                <button type="button" wire:click="revoke" class="inline-flex min-h-touch items-center rounded-control bg-status-failure px-[18px] text-[0.9375rem] font-semibold text-white">Revocar</button>
                                <button type="button" wire:click="cancel" class="{{ $secondary }}">Cancelar</button>
                            </div>
                        </div>
                    @elseif ($open)
                        <div class="flex flex-wrap gap-1.5 border-t border-line pt-2">
                            <button type="button" wire:click="startEditing('{{ $delegation->id }}')" class="{{ $small }}">
                                Cambiar fechas<span class="sr-only"> de la suplencia de {{ $substitutePerson->name }} para {{ $principalPerson->name }}</span>
                            </button>
                            <button type="button" wire:click="confirmRevoke('{{ $delegation->id }}')" class="{{ $danger }}">
                                Revocar<span class="sr-only"> la suplencia de {{ $substitutePerson->name }} para {{ $principalPerson->name }}</span>
                            </button>
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>

        @if ($delegations->hasPages())
            <nav aria-label="Páginas" class="flex items-center justify-between gap-3 text-sm font-semibold">
                @if ($delegations->onFirstPage())
                    <span></span>
                @else
                    <button type="button" wire:click="previousPage" rel="prev" class="{{ $secondary }}">Anterior</button>
                @endif
                <span class="text-fg-muted">Página {{ $delegations->currentPage() }} de {{ $delegations->lastPage() }}</span>
                @if ($delegations->hasMorePages())
                    <button type="button" wire:click="nextPage" rel="next" class="{{ $secondary }}">Siguiente</button>
                @else
                    <span></span>
                @endif
            </nav>
        @endif
    @endif
</div>
