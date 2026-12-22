{{--
    «Cambiar fechas» of a delegation (App\Http\Controllers\Account\DelegationController::edit,
    docs/contrato-suplencias.md §2.2): only `starts_at` and `ends_at`, in
    Bogotá's time. Changing the substitute is revoking and creating another
    one. No JavaScript. Liquid Glass: a title banner and a card.
--}}
@use('App\Delegations\DelegationActions')
@use('App\Delegations\DelegationTime')
<x-layouts.app title="Cambiar fechas" glass assistant noindex>
    <a href="#contenido" class="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50 focus:rounded-control focus:bg-surface focus:px-4 focus:py-3 focus:font-semibold">Saltar al contenido</a>

    <x-portal-header />

    <main id="contenido" class="g-page">
        <div class="g-banner g-page__hello">
            <a href="{{ route('delegations.index') }}" class="g-page__back">
                <x-home.icon name="chevron-left" stroke-width="2" class="size-[18px]" />Mis suplencias
            </a>
            <h1>Cambiar fechas de la suplencia de {{ $substitute->name }}</h1>
        </div>

        <section aria-labelledby="fechas" class="g-card">
            <div class="g-card__head">
                <span class="g-mark" aria-hidden="true"></span>
                <h2 id="fechas">Fechas</h2>
            </div>
            <div class="g-card__body">
                @if ($errors->any())
                    <div role="alert" class="flex flex-col gap-2" data-error-summary>
                        <p class="g-page__error">No pudimos cambiar las fechas:</p>
                        <ul role="list" class="g-page__bullets">
                            @foreach ($errors->all() as $message)
                                <li>{{ $message }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form method="POST" action="{{ route('delegations.update', $delegation) }}" class="flex flex-col gap-4" novalidate>
                    @csrf
                    @method('PUT')
                    <div class="flex flex-wrap gap-3">
                        <div class="g-page__field">
                            <label for="starts_at">Desde</label>
                            <input id="starts_at" name="starts_at" type="datetime-local" required value="{{ old('starts_at', DelegationTime::input($delegation->starts_at)) }}" class="g-input" aria-describedby="fechas-ayuda @error('starts_at') starts_at-error @enderror" @error('starts_at') aria-invalid="true" @enderror>
                        </div>
                        <div class="g-page__field">
                            <label for="ends_at">Hasta (sin incluir)</label>
                            <input id="ends_at" name="ends_at" type="datetime-local" required value="{{ old('ends_at', DelegationTime::input($delegation->ends_at)) }}" class="g-input" aria-describedby="fechas-ayuda @error('ends_at') ends_at-error @enderror" @error('ends_at') aria-invalid="true" @enderror>
                        </div>
                    </div>
                    <p id="fechas-ayuda" class="g-page__fine">Hora de Bogotá. Como máximo {{ DelegationActions::MAX_DAYS }} días. Si cambias el inicio, no puede quedar en el pasado; acortar una suplencia que ya empezó sí se puede. Para cambiar la suplente, revoca esta suplencia y crea otra.</p>
                    @error('starts_at')
                        <p id="starts_at-error" class="g-page__error">{{ $message }}</p>
                    @enderror
                    @error('ends_at')
                        <p id="ends_at-error" class="g-page__error">{{ $message }}</p>
                    @enderror

                    <div class="g-page__actions">
                        <button type="submit" class="g-btn g-btn--primary px-5">Guardar fechas</button>
                        <a href="{{ route('delegations.index') }}" class="g-btn px-5">Cancelar</a>
                    </div>
                </form>
            </div>
        </section>
    </main>
</x-layouts.app>
