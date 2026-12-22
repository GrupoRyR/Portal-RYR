<?php

namespace App\View\Components\Layouts;

use App\Models\Company;
use App\Models\Delegation;
use App\Models\ItService;
use App\Models\MarketInput;
use App\Models\NewsSource;
use App\Models\User;
use App\Policies\AdminSections;
use App\Policies\AnnouncementPolicy;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\View\Component;

/**
 * Administration shell: sidebar with grouped navigation, user card and the
 * page content on the neutral ground (docs/diseno/AdminCompanies.dc.html).
 */
class Admin extends Component
{
    /**
     * Role labels, highest privilege first.
     */
    private const ROLE_LABELS = [
        'super_admin' => 'Súper administrador',
        'portal_admin' => 'Administrador del portal',
        'announcements_editor' => 'Editor de anuncios',
    ];

    public readonly ?User $user;

    public readonly ?Company $company;

    public function __construct(public ?string $title = null)
    {
        $user = Auth::user();

        $this->user = $user instanceof User ? $user : null;
        $this->company = $this->user?->company;
    }

    /**
     * Navigation groups. Items without a route are sections that do not exist
     * yet: they render as disabled text, never as links.
     *
     * @return list<array{label: ?string, items: list<array{label: string, icon: string, route: ?string, active: ?string}>}>
     */
    public function navigation(): array
    {
        $announcements = ['label' => 'Anuncios', 'icon' => 'megaphone', 'route' => 'admin.announcements.index', 'active' => 'admin.announcements.*'];
        $events = ['label' => 'Eventos', 'icon' => 'calendar', 'route' => 'admin.events.index', 'active' => 'admin.events.*'];
        $itServices = ['label' => 'Estado de TI', 'icon' => 'pulse', 'route' => 'admin.it-services.index', 'active' => 'admin.it-services.*'];
        $markets = ['label' => 'Mercados', 'icon' => 'trend', 'route' => 'admin.markets.index', 'active' => 'admin.markets.*'];

        // Announcements editors reach nothing else (events and their own
        // company's Estado de TI and Mercados are theirs too,
        // App\Policies\EventPolicy, ItServicePolicy and MarketInputPolicy): the
        // other sections are left out, not merely disabled. An editor
        // without a company gets neither Estado de TI nor Mercados.
        if ($this->user === null || ! AnnouncementPolicy::manages($this->user)) {
            return [['label' => null, 'items' => array_values(array_filter([
                $announcements,
                $events,
                $this->user?->can('create', ItService::class) ? $itServices : null,
                $this->user?->can('create', MarketInput::class) ? $markets : null,
            ]))]];
        }

        return array_values(array_filter([
            ['label' => 'Catálogo', 'items' => array_values(array_filter([
                ['label' => 'Aplicaciones', 'icon' => 'apps', 'route' => 'admin.apps.index', 'active' => 'admin.apps.*'],
                // Every company for admins (App\Policies\ItServicePolicy).
                $itServices,
                ['label' => 'Categorías', 'icon' => 'tag', 'route' => 'admin.categories.index', 'active' => 'admin.categories.*'],
                ['label' => 'Catálogos', 'icon' => 'box', 'route' => 'admin.products.index', 'active' => 'admin.products.*'],
                $announcements,
                $events,
                // News sources: super admins only (App\Policies\NewsSourcePolicy).
                $this->user->can('viewAny', NewsSource::class)
                    ? ['label' => 'Noticias', 'icon' => 'newspaper', 'route' => 'admin.news.index', 'active' => 'admin.news.*']
                    : null,
                // Every company for admins (App\Policies\MarketInputPolicy).
                $markets,
            ]))],
            ['label' => 'Organización', 'items' => array_values(array_filter([
                // Only super admins manage companies (CompanyPolicy): nobody
                // else is offered a link that ends in a 403.
                $this->user?->can('viewAny', Company::class)
                    ? ['label' => 'Empresas', 'icon' => 'building', 'route' => 'admin.companies.index', 'active' => 'admin.companies.*']
                    : null,
                ['label' => 'Roles', 'icon' => 'user-check', 'route' => 'admin.roles.index', 'active' => 'admin.roles.*'],
                // Portal administrators with a Microsoft identity (App\Policies\DelegationPolicy).
                $this->user->can('viewAny', Delegation::class)
                    ? ['label' => 'Suplencias', 'icon' => 'calendar', 'route' => 'admin.delegations.index', 'active' => 'admin.delegations.*']
                    : null,
                // API tokens: super admins only (AdminSections::INTEGRATIONS).
                $this->user->can(AdminSections::INTEGRATIONS)
                    ? ['label' => 'Integraciones', 'icon' => 'plug', 'route' => 'admin.integrations.index', 'active' => 'admin.integrations.*']
                    : null,
            ]))],
            ['label' => 'Seguimiento', 'items' => [
                ['label' => 'Auditoría', 'icon' => 'list', 'route' => 'admin.audit.index', 'active' => 'admin.audit.*'],
                ['label' => 'Informe de uso', 'icon' => 'chart', 'route' => 'admin.usage.index', 'active' => 'admin.usage.*'],
            ]],
            // Configuración is for super admins only (AdminSections::SETTINGS).
            $this->user->can(AdminSections::SETTINGS)
                ? ['label' => null, 'items' => [
                    ['label' => 'Configuración', 'icon' => 'gear', 'route' => 'admin.settings.index', 'active' => 'admin.settings.*'],
                ]]
                : null,
        ]));
    }

    public function userInitials(): string
    {
        $words = preg_split('/\s+/u', trim((string) $this->user?->name), -1, PREG_SPLIT_NO_EMPTY) ?: ['?'];

        return Str::upper(Str::substr($words[0], 0, 1).(count($words) > 1 ? Str::substr(end($words), 0, 1) : ''));
    }

    public function roleLabel(): ?string
    {
        foreach (self::ROLE_LABELS as $role => $label) {
            if ($this->user?->hasRole($role)) {
                return $label;
            }
        }

        return null;
    }

    public function render(): View
    {
        return view('components.layouts.admin');
    }
}
