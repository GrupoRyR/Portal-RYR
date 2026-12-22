{{--
    Confirmation before revoking a delegation (the principal) or resigning
    from it (the substitute, docs/contrato-suplencias.md §2.3)
    (App\Http\Controllers\Account\DelegationController::confirmRevoke and
    confirmResign). A revocation cannot be undone, so it is confirmed. The
    POST does it; no JavaScript. Liquid Glass: a title banner and a card.
--}}
@use('App\Delegations\DelegationTime')
@php
    $resign = $mode === 'resign';
    $title = $resign ? "¿Renunciar a suplir a {$principal->name}?" : "¿Revocar la suplencia de {$substitute->name}?";
@endphp
<x-layouts.app :title="$resign ? 'Renunciar a una suplencia' : 'Revocar una suplencia'" glass assistant noindex>
    <a href="#contenido" class="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50 focus:rounded-control focus:bg-surface focus:px-4 focus:py-3 focus:font-semibold">Saltar al contenido</a>

    <x-portal-header />

    <main id="contenido" class="g-page">
        <div class="g-banner g-page__hello">
            <a href="{{ route('delegations.index') }}" class="g-page__back">
                <x-home.icon name="chevron-left" stroke-width="2" class="size-[18px]" />Mis suplencias
            </a>
            <h1>{{ $title }}</h1>
        </div>

        <section aria-labelledby="la-suplencia" class="g-card">
            <div class="g-card__head">
                <span class="g-mark" aria-hidden="true"></span>
                <h2 id="la-suplencia">{{ $resign ? $principal->name : $substitute->name }}</h2>
            </div>
            <div class="g-card__body">
                <p class="g-page__fine -mt-1">Del {{ DelegationTime::short($delegation->starts_at) }} al {{ DelegationTime::short($delegation->ends_at) }} (hora de Bogotá)</p>
                <ul role="list" class="g-page__bullets">
                    @if ($resign)
                        <li>Dejas de suplir a {{ $principal->name }} en todas las aplicaciones.</li>
                        <li>Le avisamos por correo a {{ $principal->name }} y a los administradores del portal, para que nombren a otra persona.</li>
                    @else
                        <li>{{ $substitute->name }} deja de ser suplente en todas las aplicaciones.</li>
                        <li>Le avisamos por correo.</li>
                    @endif
                    <li>No se puede deshacer: si hace falta otra vez, hay que crear una suplencia nueva.</li>
                </ul>

                <div class="g-page__actions">
                    <form method="POST" action="{{ $resign ? route('delegations.resign', $delegation) : route('delegations.revoke', $delegation) }}">
                        @csrf
                        <button type="submit" class="g-btn g-btn--danger px-5">{{ $resign ? 'Renunciar' : 'Revocar' }}</button>
                    </form>
                    <a href="{{ route('delegations.index') }}" class="g-btn px-5">Cancelar</a>
                </div>
            </div>
        </section>
    </main>
</x-layouts.app>
