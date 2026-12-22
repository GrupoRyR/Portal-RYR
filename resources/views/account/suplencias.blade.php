{{--
    «Mis suplencias» (App\Http\Controllers\Account\DelegationController::index,
    docs/contrato-suplencias.md §2): a new delegation (a GET search of every
    company's directory, then a POST with the chosen person and the dates in
    Bogotá's time), the account's delegations as principal («Te suplen») and
    as substitute («Suples a»). No Livewire or Alpine. Status is always icon
    + word. Liquid Glass (odd/tasks/liquid-glass.md G9,
    resources/css/glass-pages.css): a title banner, then one g-card per
    section.
--}}
@use('App\Delegations\DelegationActions')
@use('App\Delegations\DelegationPeople')
@use('App\Delegations\DelegationTime')
@use('App\Catalog\AppSearch')
@use('App\Models\Company')
<x-layouts.app title="Mis suplencias" glass assistant noindex>
    <a href="#contenido" class="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50 focus:rounded-control focus:bg-surface focus:px-4 focus:py-3 focus:font-semibold">Saltar al contenido</a>

    <x-portal-header />

    <main id="contenido" class="g-page">
        <div class="g-banner g-page__hello">
            <a href="{{ route('home') }}" class="g-page__back">
                <x-home.icon name="chevron-left" stroke-width="2" class="size-[18px]" />Volver al inicio
            </a>
            <h1>Mis suplencias</h1>
        </div>

        @if (is_string($status = session('status')) && $status !== '')
            <p role="status" data-flash class="g-card g-page__flash">{{ $status }}</p>
        @endif

        <section id="nueva" aria-labelledby="nueva-titulo" class="g-card">
            <div class="g-card__head">
                <span class="g-mark" aria-hidden="true"></span>
                <h2 id="nueva-titulo">Nueva suplencia</h2>
            </div>
            <div class="g-card__body">
                <p class="g-page__text">Elige a la persona que te reemplaza mientras no estás y desde cuándo hasta cuándo. Vale para todas las aplicaciones, pero no le da permisos: cada aplicación revisa sus roles antes de dejarla actuar.</p>

                @if ($errors->any())
                    <div role="alert" class="flex flex-col gap-2" data-error-summary>
                        <p class="g-page__error">No pudimos crear la suplencia:</p>
                        <ul role="list" class="g-page__bullets">
                            @foreach ($errors->all() as $message)
                                <li>{{ $message }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form role="search" aria-label="Buscar suplente" method="GET" action="{{ route('delegations.index') }}#nueva" class="g-page__field">
                    <label for="buscar-suplente">Busca a tu suplente por nombre, cargo, área o correo, en cualquier empresa del portal</label>
                    <div class="g-page__search">
                        <input id="buscar-suplente" name="buscar" type="search" value="{{ $query }}" maxlength="{{ AppSearch::MAX_LENGTH }}" minlength="{{ DelegationPeople::MIN_SEARCH }}" autocomplete="off" enterkeyhint="search" aria-describedby="suplente-resultados" class="g-input">
                        <button type="submit" class="g-btn g-btn--primary shrink-0">
                            <x-home.icon name="search" stroke-width="2" class="size-[18px]" />Buscar
                        </button>
                    </div>
                </form>

                <p id="suplente-resultados" aria-live="polite" class="g-page__fine">
                    @if ($query !== '' && mb_strlen($query) < DelegationPeople::MIN_SEARCH)
                        Escribe al menos {{ DelegationPeople::MIN_SEARCH }} letras.
                    @elseif ($query !== '' && $results->isEmpty())
                        No encontramos a nadie para «{{ $query }}» en el directorio.
                    @elseif ($results->isNotEmpty())
                        {{ $results->count() === 1 ? '1 persona' : $results->count().' personas' }}. Si no ves a quien buscas, escribe más letras.
                    @else
                        Solo aparecen personas del directorio de las empresas activas, aunque nunca hayan entrado al portal.
                    @endif
                </p>

                @if ($results->isNotEmpty())
                    <form method="POST" action="{{ route('delegations.store') }}" class="flex flex-col gap-4" novalidate>
                        @csrf
                        <fieldset class="flex flex-col gap-3" @error('substitute') aria-describedby="substitute-error" @enderror>
                            <legend class="g-page__strong pb-2">Elige a tu suplente</legend>
                            @foreach ($results as $person)
                                <label class="g-page__check">
                                    <input type="radio" name="substitute" value="{{ $person->id }}" required @checked((string) old('substitute') === (string) $person->id)>
                                    <span class="g-page__who">
                                        <span>{{ $person->display_name }}</span>
                                        @if ($role = $person->roleLine())
                                            <span>{{ $role }}</span>
                                        @endif
                                        <span>{{ $person->company?->short_name ?: Company::displayName($person->company) }} · {{ $person->email }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </fieldset>
                        @error('substitute')
                            <p id="substitute-error" class="g-page__error">{{ $message }}</p>
                        @enderror

                        <div class="flex flex-wrap gap-3">
                            <div class="g-page__field">
                                <label for="starts_at">Desde</label>
                                <input id="starts_at" name="starts_at" type="datetime-local" required value="{{ old('starts_at') }}" class="g-input" aria-describedby="fechas-ayuda @error('starts_at') starts_at-error @enderror" @error('starts_at') aria-invalid="true" @enderror>
                            </div>
                            <div class="g-page__field">
                                <label for="ends_at">Hasta (sin incluir)</label>
                                <input id="ends_at" name="ends_at" type="datetime-local" required value="{{ old('ends_at') }}" class="g-input" aria-describedby="fechas-ayuda @error('ends_at') ends_at-error @enderror" @error('ends_at') aria-invalid="true" @enderror>
                            </div>
                        </div>
                        <p id="fechas-ayuda" class="g-page__fine">Hora de Bogotá. Empieza ahora o más adelante y dura como máximo {{ DelegationActions::MAX_DAYS }} días. Termina sola al llegar la fecha de fin.</p>
                        @error('starts_at')
                            <p id="starts_at-error" class="g-page__error">{{ $message }}</p>
                        @enderror
                        @error('ends_at')
                            <p id="ends_at-error" class="g-page__error">{{ $message }}</p>
                        @enderror

                        @if ($linked->isNotEmpty())
                            <fieldset class="flex flex-col gap-3">
                                <legend class="g-page__strong pb-2">Crear también para mis otras cuentas</legend>
                                <p class="g-page__fine">Se crea una suplencia por cuenta, con la misma suplente y las mismas fechas.</p>
                                @foreach ($linked as $account)
                                    <label class="g-page__check">
                                        <input type="checkbox" name="also_for[]" value="{{ $account->id }}" @checked(in_array((string) $account->id, array_map('strval', (array) old('also_for', [])), true))>
                                        <span>{{ Company::displayName($account->company) }} · {{ $account->email }}</span>
                                    </label>
                                @endforeach
                            </fieldset>
                        @endif

                        <button type="submit" class="g-btn g-btn--primary self-start px-6">Crear suplencia</button>
                    </form>
                @endif
            </div>
        </section>

        @foreach ([
            ['id' => 'te-suplen', 'title' => 'Te suplen', 'rows' => $asPrincipal, 'other' => 'substitute', 'empty' => 'Nadie te suple por ahora.'],
            ['id' => 'suples-a', 'title' => 'Suples a', 'rows' => $asSubstitute, 'other' => 'principal', 'empty' => 'No suples a nadie por ahora.'],
        ] as $list)
            <section id="{{ $list['id'] }}" aria-labelledby="{{ $list['id'] }}-titulo" class="g-card">
                <div class="g-card__head">
                    <span class="g-mark" aria-hidden="true"></span>
                    <h2 id="{{ $list['id'] }}-titulo">{{ $list['title'] }}</h2>
                </div>
                <div class="g-card__body">
                    @if ($list['rows']->isEmpty())
                        <p class="g-page__strong">{{ $list['empty'] }}</p>
                    @else
                        <ul role="list" class="g-page__rows">
                            @foreach ($list['rows'] as $delegation)
                                @php($person = $people[DelegationPeople::key($list['other'] === 'substitute' ? $delegation->substitute() : $delegation->principal())])
                                @php($state = DelegationTime::state($delegation, $now))
                                @php($badge = DelegationTime::badge($state))
                                @php($open = in_array($state, ['scheduled', 'in_force'], true))
                                <li class="g-page__row" data-delegation="{{ $delegation->id }}">
                                    <span class="g-page__who">
                                        <span>{{ $person->name }}</span>
                                        <span>{{ collect([$person->companyName(), $person->email])->filter()->implode(' · ') }}</span>
                                        <span>Del {{ DelegationTime::short($delegation->starts_at) }} al {{ DelegationTime::short($delegation->ends_at) }}</span>
                                        <span @class(['g-pill', $badge['tone'] => $badge['tone'] !== ''])>
                                            <x-home.icon :name="$badge['icon']" stroke-width="2" class="size-4" />{{ $badge['label'] }}
                                        </span>
                                    </span>
                                    @if ($open)
                                        <span class="g-page__actions">
                                            @if ($list['other'] === 'substitute')
                                                <a href="{{ route('delegations.edit', $delegation) }}" class="g-btn g-btn--small">
                                                    Cambiar fechas<span class="sr-only"> de la suplencia de {{ $person->name }}</span>
                                                </a>
                                                <a href="{{ route('delegations.revoke.confirm', $delegation) }}" class="g-btn g-btn--danger g-btn--small">
                                                    Revocar<span class="sr-only"> la suplencia de {{ $person->name }}</span>
                                                </a>
                                            @else
                                                <a href="{{ route('delegations.resign.confirm', $delegation) }}" class="g-btn g-btn--danger g-btn--small">
                                                    Renunciar<span class="sr-only"> a suplir a {{ $person->name }}</span>
                                                </a>
                                            @endif
                                        </span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </section>
        @endforeach

        <p class="g-card g-page__fine">Una suplencia vence sola al llegar la fecha de fin. Si una de las dos cuentas sale del directorio de Microsoft, o su empresa se desactiva en el portal, la suplencia se revoca en la sincronización de la madrugada y no vuelve: hay que crear otra.</p>
    </main>
</x-layouts.app>
