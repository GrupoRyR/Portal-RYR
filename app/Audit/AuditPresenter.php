<?php

namespace App\Audit;

use App\Api\StatusReporter;
use App\Assistant\AssistantLog;
use App\Assistant\AssistantSwitch;
use App\Backups\BackupRequests;
use App\Delegations\DelegationActions;
use App\Livewire\Admin\RoleManager;
use App\Markets\MarketSeries;
use App\Markets\MarketUnit;
use App\Mcp\AccountConfirmation;
use App\Mcp\Connections;
use App\Mcp\McpSwitch;
use App\Models\Announcement;
use App\Models\App;
use App\Models\AppCategory;
use App\Models\AppLaunch;
use App\Models\Company;
use App\Models\Event;
use App\Models\Integration;
use App\Models\ItService;
use App\Models\MarketInput;
use App\Models\NewsSource;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Settings\PortalSettings;
use App\Work\TaskCompleter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

/**
 * Turns activity log entries and app launches into Auditoría rows: who,
 * a readable «Sobre qué» and, for changes, the before/after of each field.
 * Known attribute names get a Spanish label; unknown ones are shown raw.
 */
final class AuditPresenter
{
    public const SYSTEM = 'Sistema';

    /** Verb of each named event; created/updated/deleted are generic. */
    private const VERBS = [
        'created' => 'Creó',
        'updated' => 'Cambió',
        'deleted' => 'Borró',
        'company.created' => 'Registró',
        'company.tenant_changed' => 'Cambió el inquilino de',
        'company.consent_verified' => 'Se verificó el consentimiento de',
        'company.activated' => 'Activó',
        'company.deactivated' => 'Desactivó',
        'app.status_changed' => 'Cambió el estado de',
        'app.access_rule_added' => 'Agregó un acceso a',
        'app.access_rule_removed' => 'Quitó un acceso de',
        'app.companies_changed' => 'Cambió las empresas de',
        'app.external_status_cleared' => 'Limpió las fallas reportadas de',
        'announcement.withdrawn' => 'Retiró',
        'announcement.republished' => 'Volvió a publicar',
        'announcement.companies_changed' => 'Cambió las empresas de',
        'announcement.reminder_requested' => 'Pidió un recordatorio de lectura para',
        'announcement.list_email_retried' => 'Reintentó el correo a la lista de',
        'announcement.list_email_skipped' => 'No envió por correo, por falta de lista,',
        'announcement.deleted' => 'Eliminó',
        'event.withdrawn' => 'Retiró',
        'event.republished' => 'Volvió a publicar',
        'event.companies_changed' => 'Cambió las empresas de',
        'event.list_email_retried' => 'Reintentó el correo a la lista de',
        'event.list_email_skipped' => 'No envió por correo, por falta de lista,',
        'event.deleted' => 'Eliminó',
        'category.moved' => 'Movió',
        'role.assigned' => 'Hizo editor de anuncios a',
        'role.removed' => 'Quitó como editor de anuncios a',
        'settings.updated' => 'Cambió',
        'api.status_reported' => 'Reportó el estado de',
        'integration.created' => 'Creó el token de',
        'integration.rotated' => 'Rotó el token de',
        'integration.revoked' => 'Revocó el token de',
        'integration.abilities_changed' => 'Cambió los permisos de',
        'integration.ips_changed' => 'Cambió las IP permitidas de',
        'integration.work_app_changed' => 'Cambió la app de tareas de',
        'integration.kpi_company_changed' => 'Cambió la empresa de las cifras de',
        'integration.signing_secret_created' => 'Generó el secreto de firma de',
        'integration.signing_secret_rotated' => 'Rotó el secreto de firma de',
        TaskCompleter::COMPLETED => 'Completó una tarea de',
        TaskCompleter::FAILED => 'No pudo completar una tarea de',
        'kpis.updated' => 'Publicó las cifras del panel gerencial de',
        'backup.requested' => 'Pidió',
        'product.moved' => 'Movió',
        'product_category.moved' => 'Movió',
        'it_service.moved' => 'Movió',
        // Suplencias (App\Delegations\DelegationActions), about the principal.
        DelegationActions::CREATED => 'Creó una suplencia para',
        DelegationActions::UPDATED => 'Cambió las fechas de una suplencia de',
        DelegationActions::REVOKED => 'Revocó una suplencia de',
        DelegationActions::RESIGNED => 'Renunció a una suplencia de',
    ];

    private const REJECTION_REASONS = [
        'tenant_not_allowed' => 'organización sin acceso',
        'no_company' => 'organización sin acceso',
        'missing_email' => 'sin correo',
        'missing_claims' => 'datos incompletos',
        'emergency_account' => 'cuenta de emergencia',
        'provider_error' => 'error de Microsoft',
    ];

    /** Reasons of App\Auth\LinkRefused; the sign-in ones come from REJECTION_REASONS. */
    private const LINK_REFUSAL_REASONS = [
        'same_account' => 'la misma cuenta',
        'not_microsoft' => 'sin cuenta de Microsoft',
        'guest_account' => 'cuenta de invitado',
        'guest_unknown' => 'falta confirmar la cuenta',
        'company_inactive' => 'empresa sin acceso',
        'same_company' => 'misma empresa',
        'company_already_linked' => 'empresa ya vinculada',
        'different_people' => 'ya está vinculada con otras cuentas',
    ];

    private const UNLINK_REASONS = [
        'company_changed' => 'por cambio de empresa',
        'admin' => 'por un administrador',
        'user' => 'por la misma persona',
    ];

    /** Reasons of a failed switch; the sign-in ones come from REJECTION_REASONS. */
    private const SWITCH_FAILURE_REASONS = [
        'wrong_account' => 'Microsoft respondió con otra cuenta',
        'target_unavailable' => 'la cuenta ya no se puede usar',
        'login_required' => 'Microsoft pidió iniciar sesión',
        'interaction_required' => 'Microsoft pidió una acción de la persona',
        'consent_required' => 'falta un consentimiento en Microsoft',
        'account_selection_required' => 'Microsoft pidió elegir la cuenta',
        'access_denied' => 'cancelado o denegado en Microsoft',
    ];

    /** Reasons of a failed confirmation for a Claude connection beyond the switch ones. */
    private const MCP_INCLUDE_FAILURE_REASONS = [
        'account_not_allowed' => 'la cuenta no puede conectar Claude',
        'authorization_lost' => 'la autorización pendiente ya no existe',
        'microsoft_error' => 'error de Microsoft',
    ];

    private const ROLE_LABELS = [
        'super_admin' => 'Súper administrador',
        'portal_admin' => 'Administrador',
        'announcements_editor' => 'Editor de anuncios',
        'management' => 'Gerencia',
    ];

    /** Spanish labels of the audited attributes. */
    public const FIELD_LABELS = [
        'name' => 'Nombre',
        'short_name' => 'Nombre corto',
        'slug' => 'Identificador',
        'tenant_id' => 'Inquilino',
        'management_group_id' => 'Grupo de Gerencia',
        'is_primary_for_tenant' => 'Principal del inquilino',
        'domains' => 'Dominios',
        'all_staff_email' => 'Lista de todo el personal',
        'mail_sender' => 'Buzón remitente',
        'weekly_digest_enabled' => 'Resumen de los lunes',
        'logo_light_path' => 'Logo claro',
        'logo_dark_path' => 'Logo oscuro',
        'icon_path' => 'Ícono',
        'icon_dark_path' => 'Ícono oscuro',
        'color_primary' => 'Color principal',
        'color_accent' => 'Color de acento',
        'color_dark' => 'Color oscuro',
        'quick_links' => 'Accesos rápidos',
        'is_active' => 'Activa',
        'consent_verified_at' => 'Consentimiento verificado',
        'description' => 'Descripción',
        'accent_color' => 'Color de acento',
        'url' => 'URL',
        'type' => 'Tipo',
        'open_in' => 'Abrir en',
        'hosting' => 'Alojamiento',
        'login_type' => 'Inicio de sesión',
        'app_category_id' => 'Categoría',
        'available_to_all_companies' => 'Todas las empresas',
        'sort_order' => 'Orden',
        'status' => 'Estado',
        'maintenance_message' => 'Mensaje de mantenimiento',
        'maintenance_until' => 'Mantenimiento hasta',
        'local_instructions' => 'Instrucciones',
        'download_url' => 'URL de descarga',
        'external_status' => 'Estado reportado',
        'external_status_message' => 'Mensaje reportado',
        'title' => 'Título',
        'body' => 'Texto',
        'image_path' => 'Imagen',
        'audience' => 'Para quién',
        'starts_at' => 'Desde',
        'ends_at' => 'Hasta',
        'is_pinned' => 'Fijado arriba',
        'requires_read' => 'Lectura obligatoria',
        'email_lists' => 'Enviar por correo a las listas',
        'push_phone' => 'Enviar al celular',
        'company' => 'Empresa',
        'previous_error' => 'Error anterior',
        'author_id' => 'Autor',
        'companies' => 'Empresas',
        'missing_people' => 'Personas que faltan',
        'location' => 'Lugar',
        'all_day' => 'Todo el día',
        'repeats_yearly' => 'Se repite cada año',
        'published_at' => 'Se muestra desde',
        'created_by' => 'Creado por',
        'position' => 'Posición',
        'role' => 'Rol',
        'abilities' => 'Permisos',
        'allowed_ips' => 'IP permitidas',
        'app' => 'App del catálogo',
        'app_base_url' => 'URL base de la app',
        'items' => 'Cifras',
        // «Completar» (App\Work\TaskCompleter).
        'external_id' => 'Elemento',
        'request_id' => 'Pedido',
        'http_status' => 'Respuesta HTTP',
        'reason' => 'Motivo',
        PortalSettings::SUPPORT_URL => 'Dirección de soporte TI',
        PortalSettings::IDLE_TIMEOUT => 'Cierre por inactividad (minutos)',
        PortalSettings::MICROSOFT_LOGOUT => 'Cerrar también Microsoft',
        PortalSettings::ALLOWED_APP_HOSTS => 'Dominios permitidos',
        PortalSettings::API_STATUS_TTL => 'Quitar «Con fallas» después de (horas)',
        // News sources (App\Models\NewsSource); name, url and company use the labels above.
        'tab' => 'Pestaña',
        'active' => 'Activa',
        'summary' => 'Resumen',
        'photo_path' => 'Foto',
        'link_url' => 'Enlace',
        'product_category_id' => 'Categoría',
        'published' => 'Publicado',
        'company_id' => 'Empresa',
        // Estado de TI (App\Models\ItService); name, status and position use the labels above.
        'message' => 'Mensaje',
        // Administración › Mercados: the inputs a company chose
        // (App\Models\Company) and its manual prices (App\Models\MarketInput).
        'market_codes' => 'Insumos de Mercados',
        'label' => 'Nombre',
        'unit' => 'Unidad',
        'value' => 'Valor',
        'valid_on' => 'Fecha',
        'source' => 'Fuente',
        // Suplencias (App\Delegations\DelegationActions); starts_at and ends_at use «Desde» and «Hasta».
        'delegation' => 'Suplencia',
        'principal' => 'Titular',
        'substitute' => 'Suplente',
    ];

    /** Labels of an event that differ from FIELD_LABELS (an announcement's window is «Desde»/«Hasta»). */
    private const EVENT_FIELD_LABELS = [
        'starts_at' => 'Empieza',
        'ends_at' => 'Termina',
    ];

    private const MAX_VALUE = 300;

    public function activity(Activity $activity): AuditEntry
    {
        $causer = $activity->causer instanceof User ? $activity->causer : null;
        $system = $activity->causer instanceof Integration ? $activity->causer : null;
        $security = $activity->log_name === SecurityLog::LOG;

        return new AuditEntry(
            AuditEntry::KIND_ACTIVITY,
            (int) $activity->id,
            CarbonImmutable::instance($activity->created_at),
            $causer?->name ?? $system?->name ?? self::SYSTEM,
            $causer?->email,
            match (true) {
                $security => AuditEntry::CATEGORY_SECURITY,
                $activity->log_name === StatusReporter::AUDIT_LOG => AuditEntry::CATEGORY_API,
                default => AuditEntry::CATEGORY_CHANGE,
            },
            $security ? $this->security($activity) : $this->change($activity),
            $causer?->company?->short_name ?: $causer?->company?->name,
            null,
            $security ? [] : $this->changes($activity),
        );
    }

    public function launch(AppLaunch $launch): AuditEntry
    {
        return new AuditEntry(
            AuditEntry::KIND_LAUNCH,
            (int) $launch->id,
            CarbonImmutable::instance($launch->launched_at),
            $launch->user?->name ?? self::SYSTEM,
            $launch->user?->email,
            AuditEntry::CATEGORY_LAUNCH,
            $launch->app?->name ?? 'App eliminada',
            $launch->company?->short_name ?: $launch->company?->name,
            $launch->device,
        );
    }

    private function change(Activity $activity): string
    {
        $event = (string) ($activity->event ?: $activity->description);
        $verb = self::VERBS[$event] ?? null;
        $subject = $this->subject($activity);

        return $verb === null ? trim("{$event} · {$subject}") : "{$verb} {$subject}";
    }

    private function subject(Activity $activity): string
    {
        if ($activity->log_name === PortalSettings::AUDIT_LOG) {
            return 'la configuración del portal';
        }

        if ($activity->log_name === BackupRequests::AUDIT_LOG) {
            return 'un respaldo inmediato de la base de datos';
        }

        // The principal's portal account, or the name and e-mail stored in
        // the entry when the principal never signed in (no subject then).
        if ($activity->log_name === DelegationActions::AUDIT_LOG) {
            return $activity->subject instanceof User
                ? (string) $activity->subject->name
                : (string) data_get($activity->properties, 'attributes.principal', '');
        }

        $model = $activity->subject;
        $name = fn (string $attribute) => $model?->getAttribute($attribute)
            ?? data_get($activity->properties, "attributes.{$attribute}")
            ?? data_get($activity->properties, "old.{$attribute}");

        return match ($activity->subject_type) {
            (new Company)->getMorphClass() => 'la empresa '.($name('name') ?? '(eliminada)'),
            (new App)->getMorphClass() => 'la app '.($name('name') ?? '(eliminada)'),
            (new AppCategory)->getMorphClass() => 'la categoría '.($name('name') ?? '(eliminada)'),
            (new Announcement)->getMorphClass() => 'el anuncio «'.($name('title') ?? '(eliminado)').'»',
            (new Event)->getMorphClass() => 'el evento «'.($name('title') ?? '(eliminado)').'»',
            (new User)->getMorphClass() => $name('name') ?? '(persona eliminada)',
            (new Integration)->getMorphClass() => $name('name') ?? '(sistema eliminado)',
            (new NewsSource)->getMorphClass() => 'la fuente de noticias «'.($name('name') ?? '(eliminada)').'»',
            (new ProductCategory)->getMorphClass() => 'la categoría de productos «'.($name('name') ?? '(eliminada)').'»',
            (new Product)->getMorphClass() => 'el producto «'.($name('name') ?? '(eliminado)').'»',
            (new ItService)->getMorphClass() => 'el servicio de TI «'.($name('name') ?? '(eliminado)').'»',
            (new MarketInput)->getMorphClass() => 'el precio manual «'.($name('label') ?? '(eliminado)').'»',
            default => $model instanceof Model ? class_basename($model).' #'.$model->getKey() : '',
        };
    }

    private function security(Activity $activity): string
    {
        $properties = $activity->properties;

        return match ($activity->event) {
            SecurityLog::MICROSOFT => 'Entró con Microsoft'.$this->roleChanges($properties->get('roles_added', []), $properties->get('roles_removed', [])),
            SecurityLog::MICROSOFT_REJECTED => 'Inicio con Microsoft rechazado · '
                .(self::REJECTION_REASONS[$properties->get('reason')] ?? (string) $properties->get('reason'))
                .($properties->get('tenant_id') ? ' · inquilino '.$properties->get('tenant_id') : ''),
            SecurityLog::EMERGENCY => 'Entró con la cuenta de emergencia',
            SecurityLog::EMERGENCY_FAILED => 'Intento fallido con la cuenta de emergencia'
                .($properties->get('email') ? ' ('.$properties->get('email').')' : '')
                .($properties->get('step') === 'code' ? ' · código' : ' · contraseña'),
            SecurityLog::REAUTH_CONFIRMED => 'Confirmó su identidad con Microsoft',
            SecurityLog::ROLES_SYNCED => 'Sincronizó los administradores: '.$properties->get('name')
                .($properties->get('email') ? ' ('.$properties->get('email').')' : '')
                .$this->roleChanges($properties->get('roles_added', []), $properties->get('roles_removed', [])),
            SecurityLog::REAUTH_FAILED => 'Otra cuenta de Microsoft intentó confirmar su identidad, o no fue un inicio reciente',
            SecurityLog::REAUTH_UNAVAILABLE => 'No se pudo comprobar su identidad: falta configurar auth_time en Microsoft',
            SecurityLog::ACCOUNT_LINKED => 'Vinculó su cuenta de '.$this->account($properties->get('linked_company'), $properties->get('linked_email')),
            SecurityLog::ACCOUNT_LINK_REFUSED => 'Vinculación de cuentas rechazada · '
                .(self::LINK_REFUSAL_REASONS[$properties->get('reason')] ?? self::REJECTION_REASONS[$properties->get('reason')] ?? (string) $properties->get('reason'))
                .($properties->get('tenant_id') ? ' · inquilino '.$properties->get('tenant_id') : ''),
            SecurityLog::ACCOUNT_UNLINKED => 'Desvinculó la cuenta de '.$this->account($properties->get('company'), $properties->get('email'))
                .' · '.(self::UNLINK_REASONS[$properties->get('reason')] ?? (string) $properties->get('reason')),
            SecurityLog::ACCOUNT_SWITCHED => 'Cambió a su cuenta de '.$this->account($properties->get('to_company'), $properties->get('to_email')),
            SecurityLog::ACCOUNT_SWITCH_FAILED => 'Cambio de empresa rechazado · '
                .(self::SWITCH_FAILURE_REASONS[$properties->get('reason')] ?? self::REJECTION_REASONS[$properties->get('reason')] ?? (string) $properties->get('reason'))
                .' · hacia '.$this->account($properties->get('to_company'), $properties->get('to_email'))
                .($properties->get('tenant_id') ? ' · inquilino '.$properties->get('tenant_id') : ''),
            Connections::CONNECTED => 'Conectó Claude («'.$properties->get('client').'») con su cuenta de '.$this->account($properties->get('company'), $properties->get('email'))
                .$this->includedAccounts($properties->get('accounts', [])),
            AccountConfirmation::INCLUDED => 'Confirmó su cuenta de '.$this->account($properties->get('included_company'), $properties->get('included_email'))
                .' para Claude («'.$properties->get('client').'»)',
            AccountConfirmation::INCLUDE_FAILED => 'Confirmación de una cuenta para Claude rechazada · '
                .(self::MCP_INCLUDE_FAILURE_REASONS[$properties->get('reason')] ?? self::SWITCH_FAILURE_REASONS[$properties->get('reason')] ?? self::REJECTION_REASONS[$properties->get('reason')] ?? (string) $properties->get('reason'))
                .' · '.$this->account($properties->get('included_company'), $properties->get('included_email'))
                .($properties->get('tenant_id') ? ' · inquilino '.$properties->get('tenant_id') : ''),
            Connections::DISCONNECTED => 'Desconectó Claude («'.$properties->get('client').'»)'.$this->connectionAccounts($properties->get('accounts', [])),
            Connections::REVOKED_BY_ADMIN => 'Revocó la conexión de Claude («'.$properties->get('client').'»)'.$this->connectionAccounts($properties->get('accounts', [])),
            Connections::TOOL_CALLED => match (true) {
                $properties->get('refused') === true && $properties->get('tool') === null => 'Claude pidió una herramienta sin nombre',
                $properties->get('refused') === true => 'Claude pidió una herramienta que no existe («'.$properties->get('tool').'»)',
                default => 'Claude usó la herramienta '.$properties->get('tool'),
            }.' · conexión #'.$properties->get('connection_id')
                .($properties->get('error') === true && $properties->get('refused') !== true ? ' · terminó con error' : ''),
            McpSwitch::SWITCHED => ($properties->get('enabled') ? 'Encendió' : 'Apagó').' el conector de Claude'
                .($properties->get('deployed') === false ? ' · PORTAL_MCP_ENABLED está apagado en el servidor' : ''),
            AssistantSwitch::SWITCHED => ($properties->get('enabled') ? 'Encendió' : 'Apagó').' el asistente'
                .($properties->get('deployed') === false ? ' · PORTAL_ASSISTANT_ENABLED está apagado en el servidor' : '')
                .($properties->get('configured') === false ? ' · falta ANTHROPIC_API_KEY en el servidor' : ''),
            AssistantLog::ASKED => $this->assistantQuestion($properties->all()),
            AssistantLog::DRAFT_PUBLISHED => 'Publicó un anuncio propuesto por el asistente · anuncio #'.$properties->get('announcement_id'),
            AssistantLog::FAILOVER => 'El asistente pasó al proveedor secundario · de '.$properties->get('from').' a '.$properties->get('to').' · motivo: '.$properties->get('reason'),
            AssistantLog::PRIMARY_DOWN_ALERT => 'Aviso a los súper administradores: el proveedor '.$properties->get('provider').' del asistente falló ('.$properties->get('reason').') y se usa el secundario',
            AssistantLog::BUDGET_BLOCKED => 'El asistente no respondió: se alcanzó el presupuesto del mes · '.self::usd($properties->get('spent_usd')).' de '.self::usd($properties->get('budget_usd')),
            AssistantLog::BUDGET_ALERT => 'Aviso a los súper administradores: el asistente usó el '.$properties->get('threshold').' % del presupuesto de '.$properties->get('month').' · '.self::usd($properties->get('spent_usd')).' de '.self::usd($properties->get('budget_usd')),
            default => (string) $activity->description,
        };
    }

    /**
     * «Preguntó al asistente · usó mis_tareas, anuncio · claude-haiku-5-5 ·
     * 120 tokens de entrada, 2.400 leídos de caché, 0 escritos en caché y
     * 210 de salida · US$ 0,0004» (App\Assistant\AssistantLog::asked()):
     * never the question nor the answer, which are not stored.
     *
     * @param  array<string, mixed>  $properties
     */
    private function assistantQuestion(array $properties): string
    {
        $tools = array_values(array_filter(is_array($properties['tools'] ?? null) ? $properties['tools'] : [], 'is_string'));
        $number = fn (mixed $value) => number_format((int) $value, 0, ',', '.');

        return 'Preguntó al asistente'
            .(($properties['feature'] ?? null) === 'draft' ? ' (borrador)' : '')
            .($tools === [] ? ' · sin herramientas' : ' · usó '.implode(', ', $tools))
            .' · '.($properties['model'] ?? '')
            .' · '.$number($properties['input_tokens'] ?? 0).' tokens de entrada, '
            .$number($properties['cache_read_input_tokens'] ?? 0).' leídos de caché, '
            .$number($properties['cache_creation_input_tokens'] ?? 0).' escritos en caché y '
            .$number($properties['output_tokens'] ?? 0).' de salida'
            .' · '.self::usd($properties['cost_usd'] ?? 0, 4)
            .(($properties['fallback'] ?? false) === true ? ' · respondió el modelo de respaldo' : '')
            .(($properties['failover'] ?? false) === true ? ' · respondió el proveedor secundario' : '')
            .(($properties['refused'] ?? false) === true ? ' · el modelo no quiso responder' : '')
            .(($properties['truncated'] ?? false) === true ? ' · la respuesta se cortó' : '')
            .match ($properties['stopped'] ?? null) {
                'budget' => ' · se detuvo al alcanzar el presupuesto del mes',
                'deadline' => ' · se detuvo por tiempo',
                default => '',
            }
        .(($properties['draft'] ?? false) === true ? ' · propuso un borrador de anuncio' : '')
        .(is_string($properties['error'] ?? null) ? ' · no pudo responder ('.$properties['error'].')' : '');
    }

    /**
     * «US$ 12,34».
     */
    private static function usd(mixed $value, int $decimals = 2): string
    {
        return 'US$ '.number_format((float) $value, $decimals, ',', '.');
    }

    /**
     * « · cuentas: Empresa (correo), …» of an ended connection (`accounts`
     * of mcp.disconnected and mcp.revoked_by_admin, the approving one first).
     */
    private function connectionAccounts(mixed $accounts): string
    {
        $listed = collect(is_array($accounts) ? $accounts : [])
            ->map(fn ($account) => $this->account($account['company'] ?? null, $account['email'] ?? null));

        return $listed->isEmpty() ? '' : ' · cuentas: '.$listed->implode(', ');
    }

    /**
     * « e incluyó su cuenta de …» for the linked accounts of a connection
     * (`accounts` of mcp.connected, the approving one first); empty when it
     * has only the approving account (or predates C2b).
     */
    private function includedAccounts(mixed $accounts): string
    {
        $included = collect(is_array($accounts) ? array_slice($accounts, 1) : [])
            ->map(fn ($account) => $this->account($account['company'] ?? null, $account['email'] ?? null));

        return match ($included->count()) {
            0 => '',
            1 => ' e incluyó su cuenta de '.$included->first(),
            default => ' e incluyó sus cuentas de '.$included->implode(', '),
        };
    }

    /**
     * «Empresa (correo)» of a linked account.
     */
    private function account(?string $company, ?string $email): string
    {
        return ($company ?? 'otra empresa').($email ? " ({$email})" : '');
    }

    /**
     * @param  array<int, string>  $added
     * @param  array<int, string>  $removed
     */
    private function roleChanges(array $added, array $removed): string
    {
        $label = fn (string $role) => self::ROLE_LABELS[$role] ?? $role;
        $parts = [
            ...array_map(fn (string $role) => 'ahora es '.$label($role), $added),
            ...array_map(fn (string $role) => 'ya no es '.$label($role), $removed),
        ];

        return $parts === [] ? '' : ' · '.implode(', ', $parts);
    }

    /**
     * @return list<array{label: string, old: string, new: string}>
     */
    private function changes(Activity $activity): array
    {
        $old = (array) $activity->properties->get('old', []);
        $new = (array) $activity->properties->get('attributes', []);

        if ($activity->log_name === RoleManager::AUDIT_LOG) {
            $new = ['role' => self::ROLE_LABELS[$activity->properties->get('role')] ?? $activity->properties->get('role')];
        }

        $labels = $activity->subject_type === (new Event)->getMorphClass()
            ? [...self::FIELD_LABELS, ...self::EVENT_FIELD_LABELS]
            : self::FIELD_LABELS;

        $catalog = in_array($activity->subject_type, [(new Product)->getMorphClass(), (new ProductCategory)->getMorphClass(), (new ItService)->getMorphClass(), (new MarketInput)->getMorphClass()], true);
        $itService = $activity->subject_type === (new ItService)->getMorphClass();
        $marketInput = $activity->subject_type === (new MarketInput)->getMorphClass();
        $company = $activity->subject_type === (new Company)->getMorphClass();

        $rows = [];
        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $field) {
            $before = $old[$field] ?? null;
            $after = $new[$field] ?? null;

            // Catalog and Estado de TI rows store ids; show the company or category by name.
            if ($catalog && in_array($field, ['company_id', 'product_category_id'], true)) {
                $before = $this->catalogName($field, $before);
                $after = $this->catalogName($field, $after);
            }

            // Estado de TI stores operational/degraded/down; show the Spanish name.
            if ($itService && $field === 'status') {
                $before = $before === null ? null : ItService::statusLabel((string) $before);
                $after = $after === null ? null : ItService::statusLabel((string) $after);
            }

            // A manual price: its unit by name, its value and day in Spanish.
            if ($marketInput && in_array($field, ['unit', 'value', 'valid_on'], true)) {
                $before = self::marketInputValue($field, $before);
                $after = self::marketInputValue($field, $after);
            }

            // The inputs of a company's markets band, by the catalogue's names.
            if ($company && $field === 'market_codes') {
                $before = self::marketSeriesNames($before);
                $after = self::marketSeriesNames($after);
            }

            $rows[] = [
                'label' => $labels[$field] ?? (string) $field,
                'old' => self::value($before),
                'new' => self::value($after),
            ];
        }

        return $rows;
    }

    /**
     * «Pesos por kilo ($/kg)», «4.200,00» (up to four decimals) or
     * «3 nov 2026»; anything unexpected is shown as stored.
     */
    private static function marketInputValue(string $field, mixed $value): mixed
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return $value;
        }

        return match ($field) {
            'unit' => MarketUnit::tryFrom((string) $value)?->label() ?? $value,
            // Two decimals at least, the other two only when they say something.
            'value' => is_numeric($value) ? MarketUnit::preciseNumber((float) $value) : $value,
            default => preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $value) === 1
                ? str_replace('.', '', CarbonImmutable::parse(substr((string) $value, 0, 10))->locale('es')->isoFormat('D MMM YYYY'))
                : $value,
        };
    }

    /**
     * The catalogue names of the stored input codes («Zinc (US$/t)»); an
     * unknown code is shown as stored.
     */
    private static function marketSeriesNames(mixed $codes): mixed
    {
        if (! is_array($codes)) {
            return $codes;
        }

        return array_map(fn ($code) => is_string($code) ? (MarketSeries::find($code)->label ?? $code) : $code, $codes);
    }

    /** @var array<string, string|null> Names already looked up, by «field:id». */
    private array $catalogNames = [];

    /**
     * The name behind a company or product category id of a catalog entry,
     * or the id itself when the row no longer exists. Looked up once per id.
     */
    private function catalogName(string $field, mixed $id): mixed
    {
        if (! is_numeric($id)) {
            return $id;
        }

        $key = $field.':'.$id;

        if (! array_key_exists($key, $this->catalogNames)) {
            $company = $field === 'company_id' ? Company::query()->whereKey($id)->first(['name', 'short_name']) : null;

            $this->catalogNames[$key] = $field === 'company_id'
                ? ($company?->short_name ?: $company?->name)
                : ProductCategory::query()->whereKey($id)->value('name');
        }

        return $this->catalogNames[$key] ?? $id;
    }

    public static function value(mixed $value): string
    {
        $text = match (true) {
            $value === null, $value === '', $value === [] => '—',
            is_bool($value) => $value ? 'Sí' : 'No',
            is_array($value) => collect($value)->map(fn ($item) => is_scalar($item) ? (string) $item : json_encode($item, JSON_UNESCAPED_UNICODE))->implode(', '),
            default => (string) $value,
        };

        return Str::limit($text, self::MAX_VALUE);
    }
}
