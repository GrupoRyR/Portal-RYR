<?php

use App\Http\Controllers\Account\AccountController;
use App\Http\Controllers\Account\BirthdayController;
use App\Http\Controllers\Account\ClaudeConnectionController;
use App\Http\Controllers\Account\DelegationController;
use App\Http\Controllers\Account\LinkedAccountController;
use App\Http\Controllers\Account\PushSubscriptionController;
use App\Http\Controllers\Account\SwitchAccountController;
use App\Http\Controllers\Admin\AnnouncementController as AdminAnnouncementController;
use App\Http\Controllers\Admin\AppController;
use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\CompanyController;
use App\Http\Controllers\Admin\CompanyWizardController;
use App\Http\Controllers\Admin\UsageController;
use App\Http\Controllers\Agent\ManifestController as AgentManifestController;
use App\Http\Controllers\Agent\TokenController as AgentTokenController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\AnnouncementReadController;
use App\Http\Controllers\AppLaunchController;
use App\Http\Controllers\AppsViewController;
use App\Http\Controllers\Assistant\AssistantController;
use App\Http\Controllers\Assistant\AssistantDraftController;
use App\Http\Controllers\Auth\EmergencyLoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\MicrosoftLoginController;
use App\Http\Controllers\EventCalendarController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\FavoriteController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Management\SapRefreshController;
use App\Http\Controllers\People\PeopleController;
use App\Http\Controllers\Pwa\ManifestController;
use App\Http\Controllers\Pwa\ServiceWorkerController;
use App\Http\Controllers\SupportController;
use App\Http\Controllers\WorkItemCompletionController;
use App\Management\ManagementPanel;
use App\Models\Announcement;
use App\Models\App;
use App\Models\AppCategory;
use App\Models\Company;
use App\Models\Delegation;
use App\Models\Event;
use App\Models\ItService;
use App\Models\MarketInput;
use App\Models\NewsSource;
use App\Models\Product;
use App\Policies\AdminSections;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Spatie\Permission\Models\Role;

// Installable app (PWA): the manifest of the signed-in user's company,
// the neutral portal one for guests, and the service worker at the root
// so that its scope is the whole portal.
Route::get('/manifest.webmanifest', ManifestController::class)->name('pwa.manifest');
Route::get('/sw.js', ServiceWorkerController::class)->name('pwa.service-worker');

// The Portal's tool manifest for the agent (docs/agente-conexion.md): public,
// no data, no session and no cookies, so it carries nothing of any account.
Route::get('/.well-known/agente-ryr.json', AgentManifestController::class)
    ->middleware('throttle:60,1')
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        AddQueuedCookiesToResponse::class,
        EncryptCookies::class,
        PreventRequestForgery::class,
    ])
    ->name('agent.manifest');

Route::middleware('guest')->group(function () {
    Route::get('/login', [MicrosoftLoginController::class, 'show'])->name('login');

    Route::middleware('throttle:20,1')->group(function () {
        Route::get('/auth/microsoft/redirect', [MicrosoftLoginController::class, 'redirect'])
            ->name('auth.microsoft.redirect');
    });

    // Emergency local sign-in (password + TOTP) for when Microsoft is down.
    // Unlinked; throttled inside App\Auth\EmergencyLogin so that lockouts
    // stay indistinguishable from any other failure.
    Route::prefix(config('portal.emergency_path'))->name('emergency.')->group(function () {
        Route::get('/', [EmergencyLoginController::class, 'show'])->name('login');
        Route::post('/', [EmergencyLoginController::class, 'credentials'])->name('credentials');
        Route::get('/codigo', [EmergencyLoginController::class, 'showCode'])->name('code');
        Route::post('/codigo', [EmergencyLoginController::class, 'code'])->name('verify');
    });
});

// Shared by sign-in (guests) and re-authentication (signed-in users).
Route::get('/auth/microsoft/callback', [MicrosoftLoginController::class, 'callback'])
    ->middleware('throttle:20,1')
    ->name('auth.microsoft.callback');

Route::middleware('auth')->group(function () {
    Route::get('/', HomeController::class)->name('home');

    // The agent's launcher asks for a fresh panel token when the person clicks
    // (docs/agente-conexion.md). `auth` and CSRF as any POST; the third
    // `throttle` argument is a key prefix: ten a minute per account in a
    // bucket of its own, not shared with the other `throttle:N,1` routes.
    Route::post('/agente/token', AgentTokenController::class)
        ->middleware('throttle:'.AgentTokenController::PER_MINUTE.',1,agent-token:')
        ->name('agent.token');

    // «Actualizar ventas y cartera» of the «Panel gerencial» (Bases de datos
    // SAP): Gerencia of the account's own company only, and its own bucket
    // of the rate limit, as /agente/token.
    Route::post('/panel-gerencial/actualizar', SapRefreshController::class)
        ->middleware(['can:'.ManagementPanel::ABILITY, 'throttle:'.SapRefreshController::PER_MINUTE.',1,sap-refresh:'])
        ->name('management.sap-refresh');

    // Re-authentication before sensitive actions (middleware microsoft.recent).
    Route::get('/auth/microsoft/confirm', [MicrosoftLoginController::class, 'confirm'])
        ->middleware('throttle:20,1')
        ->name('auth.microsoft.confirm');

    Route::post('/logout', LogoutController::class)->middleware('throttle:20,1')->name('logout');

    // «Cuentas vinculadas»: the person's accounts. Unlinking one is a
    // confirmation page and a POST, both behind a fresh Microsoft
    // confirmation that the controller checks itself (a 404, not the 403
    // of microsoft.recent, for emergency accounts).
    Route::get('/cuenta', [AccountController::class, 'show'])->name('account.show');
    Route::middleware('throttle:20,1')->group(function () {
        Route::get('/cuenta/desvincular/{user}', [AccountController::class, 'confirmUnlink'])
            ->whereNumber('user')
            ->name('account.unlink.confirm');
        Route::post('/cuenta/desvincular/{user}', [AccountController::class, 'unlink'])
            ->whereNumber('user')
            ->name('account.unlink');
    });

    // «Mi cumpleaños» on /cuenta: day and month only, shown to the
    // company only when the person says so (404 without a directory).
    Route::middleware('throttle:20,1')->group(function () {
        Route::post('/cuenta/cumpleanos', [BirthdayController::class, 'update'])->name('account.birthday.update');
        Route::delete('/cuenta/cumpleanos', [BirthdayController::class, 'destroy'])->name('account.birthday.destroy');
    });

    // «Conexiones con Claude» on /cuenta: «Desconectar» ends a connection
    // the account takes part in (404 otherwise). It works with the connector
    // off too: turning it on again resumes every connection, so people must
    // be able to end theirs first. No fresh Microsoft confirmation: it only
    // removes access.
    Route::post('/cuenta/claude/{connection}/desconectar', [ClaudeConnectionController::class, 'destroy'])
        ->whereNumber('connection')
        ->middleware('throttle:20,1')
        ->name('account.claude.disconnect');

    // «Avisos en el celular» on /cuenta: the page's script stores and
    // removes this browser's push subscription (App\Push\PushSubscriptions).
    // JSON with the CSRF token; a 404 while the VAPID settings are missing.
    Route::middleware('throttle:20,1')->group(function () {
        Route::post('/cuenta/avisos', [PushSubscriptionController::class, 'store'])->name('account.push.store');
        Route::delete('/cuenta/avisos', [PushSubscriptionController::class, 'destroy'])->name('account.push.destroy');
    });

    // Linking another company's account (App\Auth\LinkedAccounts): a fresh
    // Microsoft confirmation first, then a sign-in to the other account.
    // microsoft.recent only guards GET; the POST checks it itself.
    Route::get('/cuenta/vincular', [LinkedAccountController::class, 'create'])
        ->middleware('microsoft.recent')
        ->name('account.link');
    Route::post('/cuenta/vincular', [LinkedAccountController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('account.link.start');

    // Switching to another linked account: a real Microsoft sign-in with
    // that account (App\Http\Controllers\Account\SwitchAccountController).
    Route::post('/cuenta/cambiar/{user}', [SwitchAccountController::class, 'store'])
        ->whereNumber('user')
        ->middleware('throttle:20,1')
        ->name('account.switch');

    // «Mis suplencias» (docs/contrato-suplencias.md §2,
    // App\Http\Controllers\Account\DelegationController): the account's
    // delegations as principal and as substitute. Revoking and resigning
    // are a confirmation page, then a POST. A 403 for the emergency account,
    // guests (B2B) and accounts without a Microsoft identity
    // (App\Policies\DelegationPolicy).
    // The page holds the directory search of every company (§2.4): throttled.
    Route::get('/suplencias', [DelegationController::class, 'index'])
        ->middleware('throttle:60,1')
        ->name('delegations.index');
    Route::middleware('throttle:20,1')->group(function () {
        $delegation = 'dlg_[0-9A-HJKMNP-TV-Z]{26}';

        Route::post('/suplencias', [DelegationController::class, 'store'])->name('delegations.store');
        Route::get('/suplencias/{delegation}/editar', [DelegationController::class, 'edit'])
            ->where('delegation', $delegation)
            ->name('delegations.edit');
        Route::put('/suplencias/{delegation}', [DelegationController::class, 'update'])
            ->where('delegation', $delegation)
            ->name('delegations.update');
        Route::get('/suplencias/{delegation}/revocar', [DelegationController::class, 'confirmRevoke'])
            ->where('delegation', $delegation)
            ->name('delegations.revoke.confirm');
        Route::post('/suplencias/{delegation}/revocar', [DelegationController::class, 'revoke'])
            ->where('delegation', $delegation)
            ->name('delegations.revoke');
        Route::get('/suplencias/{delegation}/renunciar', [DelegationController::class, 'confirmResign'])
            ->where('delegation', $delegation)
            ->name('delegations.resign.confirm');
        Route::post('/suplencias/{delegation}/renunciar', [DelegationController::class, 'resign'])
            ->where('delegation', $delegation)
            ->name('delegations.resign');
    });

    // Every announcement the user may see (the home shows the latest ones).
    Route::get('/anuncios', [AnnouncementController::class, 'index'])->name('announcements.index');
    // One of them, on its page of the list (the «Ctrl K» search links here).
    Route::get('/anuncios/{announcement}', [AnnouncementController::class, 'show'])
        ->whereNumber('announcement')
        ->middleware('throttle:60,1')
        ->name('announcements.show');
    // «Confirmar lectura» of a mandatory announcement (once per account).
    // Its own limiter (AppServiceProvider): `throttle:N,1` routes share one
    // counter per account, so other pages could use up its budget.
    Route::post('/anuncios/{announcement}/leido', [AnnouncementReadController::class, 'store'])
        ->whereNumber('announcement')
        ->middleware('throttle:announcement-read')
        ->name('announcements.read');

    // Company events the user may see (App\Models\Event::scopeVisibleTo),
    // soonest first, and «Agregar a mi calendario» of one of them: an .ics
    // file, or a 404 when the user cannot see it right now.
    Route::get('/eventos', [EventController::class, 'index'])->name('events.index');
    Route::get('/eventos/{event}.ics', EventCalendarController::class)
        ->whereNumber('event')
        ->middleware('throttle:60,1')
        ->name('events.calendar');

    // The directory of the user's own company, copied from Microsoft
    // (App\Models\DirectoryEntry::companyIdFor(); the «Ctrl K» search
    // links here with ?q=).
    Route::get('/personas', [PeopleController::class, 'index'])->name('people.index');

    // Catalog (App\Catalog\AppCatalog decides access; no access is a 404).
    Route::get('/apps/{app:slug}', AppLaunchController::class)
        ->middleware('throttle:60,1')
        ->name('apps.open');

    // «Asistente» (App\Http\Controllers\Assistant\AssistantController): a 404
    // while it is off (App\Assistant\AssistantSwitch). Each question is a
    // plain POST that waits for the model, in a bucket of its own
    // (`assistant`, AppServiceProvider); the daily cap is checked inside.
    // «Publicar» of a draft is the person's own POST, through the
    // announcement policy (AssistantDraftController). The floating chat
    // panel sends the same POSTs as JSON and reads the conversation here.
    Route::get('/asistente', [AssistantController::class, 'show'])->name('assistant.show');
    Route::get('/asistente/conversacion', [AssistantController::class, 'conversation'])
        ->middleware('throttle:assistant-read')
        ->name('assistant.conversation');
    Route::post('/asistente', [AssistantController::class, 'ask'])
        ->middleware('throttle:assistant')
        ->name('assistant.ask');
    Route::middleware('throttle:20,1')->group(function () {
        Route::post('/asistente/nueva', [AssistantController::class, 'clear'])->name('assistant.clear');
        Route::post('/asistente/borrador/publicar', [AssistantDraftController::class, 'publish'])->name('assistant.draft.publish');
        Route::post('/asistente/borrador/descartar', [AssistantDraftController::class, 'discard'])->name('assistant.draft.discard');
    });

    // Soporte TI: redirect to the ticket platform of Configuración with
    // where the person comes from (404 when no support URL is set).
    Route::get('/soporte', SupportController::class)
        ->middleware('throttle:60,1')
        ->name('support');

    // «Completar» of one of the account's own tasks: a signed call to the
    // tasks app (docs/contrato-tareas-aprobaciones.md §6). Its own limiter
    // (AppServiceProvider), like «Confirmar lectura».
    Route::post('/tareas/{workItem}/completar', [WorkItemCompletionController::class, 'store'])
        // At most 18 digits: a larger id is not found, never an overflow.
        ->where('workItem', '[0-9]{1,18}')
        ->middleware('throttle:'.WorkItemCompletionController::LIMITER)
        ->name('work-items.complete');

    Route::middleware('throttle:60,1')->group(function () {
        Route::post('/favoritos/{app:slug}', [FavoriteController::class, 'store'])->name('favorites.store');
        Route::delete('/favoritos/{app:slug}', [FavoriteController::class, 'destroy'])->name('favorites.destroy');
    });

    // The view of «Mis aplicaciones» (App\View\Home\AppsView): a plain form
    // in the card head, back to the card afterwards.
    Route::put('/inicio/vista', [AppsViewController::class, 'update'])
        ->middleware('throttle:20,1')
        ->name('home.apps-view');
});

// Administration: super_admin, portal_admin and announcements_editor (role
// names from Database\Seeders\RoleSeeder). Each section narrows access
// further; announcements editors only reach the announcements.
Route::middleware(['auth', 'role:super_admin|portal_admin|announcements_editor'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        // Each role lands on the first section it may use: companies for
        // the super admin, the app catalog for portal admins, announcements
        // for announcements editors.
        Route::get('/', fn () => redirect()->route(match (true) {
            Gate::allows('viewAny', Company::class) => 'admin.companies.index',
            Gate::allows('viewAny', App::class) => 'admin.apps.index',
            default => 'admin.announcements.index',
        }))->name('index');

        // App\Policies\AnnouncementPolicy: admins any announcement,
        // announcements editors only their own company's.
        Route::get('/anuncios', [AdminAnnouncementController::class, 'index'])
            ->can('viewAny', Announcement::class)
            ->name('announcements.index');
        Route::get('/anuncios/nuevo', [AdminAnnouncementController::class, 'create'])
            ->can('create', Announcement::class)
            ->name('announcements.create');
        Route::get('/anuncios/{announcement}', [AdminAnnouncementController::class, 'edit'])
            ->whereNumber('announcement')
            ->can('update', 'announcement')
            ->name('announcements.edit');

        // App\Policies\EventPolicy: the same people as announcements.
        // App\Livewire\Admin\EventList and EventEditor re-authorize every
        // action. The edit page binds {event} by its typed parameter (no
        // global Route::model), so `can` gets the model and a missing one
        // is a 404.
        Route::view('/eventos', 'admin.events.index')
            ->can('viewAny', Event::class)
            ->name('events.index');
        Route::view('/eventos/nuevo', 'admin.events.edit', ['event' => null])
            ->can('create', Event::class)
            ->name('events.create');
        Route::get('/eventos/{event}', fn (Event $event) => view('admin.events.edit', ['event' => $event]))
            ->whereNumber('event')
            ->can('update', 'event')
            ->name('events.edit');

        // App\Policies\AppPolicy: super_admin and portal_admin.
        Route::get('/aplicaciones', [AppController::class, 'index'])
            ->can('viewAny', App::class)
            ->name('apps.index');
        Route::get('/aplicaciones/nueva', [AppController::class, 'create'])
            ->can('create', App::class)
            ->name('apps.create');
        Route::get('/aplicaciones/{app:slug}', [AppController::class, 'edit'])
            ->can('update', 'app')
            ->name('apps.edit');

        // App\Policies\AppCategoryPolicy: super_admin and portal_admin.
        Route::view('/categorias', 'admin.categories.index')
            ->can('viewAny', AppCategory::class)
            ->name('categories.index');

        // App\Policies\ProductPolicy and ProductCategoryPolicy: super_admin
        // and portal_admin. App\Livewire\Admin\ProductManager re-authorizes
        // every action.
        Route::view('/catalogos', 'admin.products.index')
            ->can('viewAny', Product::class)
            ->name('products.index');

        // App\Policies\ItServicePolicy (Estado de TI): the same people as the
        // apps (AppPolicy::ROLES). App\Livewire\Admin\ItServiceManager
        // re-authorizes every action.
        Route::view('/estado-ti', 'admin.it-services.index')
            ->can('viewAny', ItService::class)
            ->name('it-services.index');

        // App\Policies\MarketInputPolicy (Mercados): the same people as Estado de
        // TI, editors only for their own company. App\Livewire\Admin\MarketManager
        // re-authorizes every action.
        Route::view('/mercados', 'admin.markets.index')
            ->can('viewAny', MarketInput::class)
            ->name('markets.index');

        // App\Policies\RolePolicy: super_admin and portal_admin; both only
        // add or remove announcements editors.
        Route::view('/roles', 'admin.roles.index')
            ->can('viewAny', Role::class)
            ->name('roles.index');

        // Suplencias (docs/contrato-suplencias.md §2.1): portal administrators
        // with a Microsoft identity, never the emergency account
        // (App\Policies\DelegationPolicy::viewAny). App\Livewire\Admin\DelegationManager
        // re-authorizes every action through App\Delegations\DelegationActions.
        Route::view('/suplencias', 'admin.suplencias')
            ->can('viewAny', Delegation::class)
            ->name('delegations.index');

        // App\Policies\AdminSections::ACTIVITY (Auditoría and Informe de uso):
        // super_admin and portal_admin.
        Route::middleware('can:'.AdminSections::ACTIVITY)->group(function () {
            Route::get('/auditoria', [AuditController::class, 'index'])->name('audit.index');
            Route::get('/auditoria/exportar', [AuditController::class, 'export'])
                ->middleware('throttle:10,1')
                ->name('audit.export');
            Route::get('/informe-uso', UsageController::class)->name('usage.index');
        });

        // App\Policies\AdminSections::SETTINGS (Configuración): super_admin
        // only; App\Livewire\Admin\SettingsEditor re-authorizes each action.
        Route::view('/configuracion', 'admin.settings.index')
            ->middleware('can:'.AdminSections::SETTINGS)
            ->name('settings.index');

        // App\Policies\AdminSections::INTEGRATIONS (Integraciones, API tokens):
        // super_admin only; App\Livewire\Admin\IntegrationManager
        // re-authorizes each action.
        Route::view('/integraciones', 'admin.integrations.index')
            ->middleware('can:'.AdminSections::INTEGRATIONS)
            ->name('integrations.index');

        // App\Policies\NewsSourcePolicy (Noticias, RSS/Atom sources): super_admin
        // only, like Integraciones, because the sources make the server request
        // third-party URLs; App\Livewire\Admin\NewsManager re-authorizes each action.
        Route::view('/noticias', 'admin.news.index')
            ->can('viewAny', NewsSource::class)
            ->name('news.index');

        // App\Policies\CompanyPolicy: super_admin only (portal_admin cannot
        // manage companies, decision 2026-10-05).
        Route::get('/empresas', [CompanyController::class, 'index'])
            ->can('viewAny', Company::class)
            ->name('companies.index');
        // Creating a company opens the portal to a whole Microsoft
        // organization: super_admin plus a fresh Microsoft re-authentication.
        Route::middleware('microsoft.recent')->group(function () {
            Route::get('/empresas/nueva', [CompanyWizardController::class, 'create'])
                ->can('create', Company::class)
                ->name('companies.create');
            Route::get('/empresas/{company:slug}/asistente', [CompanyWizardController::class, 'resume'])
                ->can('update', 'company')
                ->name('companies.wizard');
        });
        Route::get('/empresas/{company:slug}', [CompanyController::class, 'show'])
            ->can('update', 'company')
            ->name('companies.show');
    });
