# Suplencias

Lado del portal del contrato aprobado `portal-suplencias` 0.1.3: [`docs/contrato-suplencias.md`](../../docs/contrato-suplencias.md). El contrato es la especificación; este documento no lo cambia. Lo que haya que interpretar queda abajo en «Interpretaciones y preguntas».

## Objetivo

Que el portal guarde las suplencias (quién reemplaza a quién y entre qué fechas), las revoque solo cuando la sincronización del directorio da de baja una cuenta, y las entregue a las apps por dos lecturas de la API con el permiso nuevo `delegations:read`. Después, que las personas las creen, editen, revoquen o renuncien en una pantalla del portal.

## Problema y por qué

- Tesorería necesita saber quién suple a quién para mandar tareas a las suplentes y autorizar pagos (contrato §1, §6, §8).
- El portal es la fuente de verdad: una suplencia vale para todas las apps, es por cuenta (`{tenant_id, oid}`), no por app.
- Las apps guardan una copia por cursor (`seq`): si un `seq` menor se confirma después de uno mayor, una app lo pierde para siempre (contrato §5.2, nota).

## Alcance

- Tramo 1 (este PR): modelo de datos, servicio de escritura con `seq` transaccional, revocación por la sincronización del directorio, permiso `delegations:read` y las dos lecturas `GET /api/v1/delegations/active` y `GET /api/v1/delegations/changes`, con su documentación.
- Tramo 2 (PR siguiente): la pantalla del portal para crear, editar, revocar y renunciar, con las validaciones de §2.4 y los avisos de §2.5.

## Fuera de alcance

- Crear, cambiar o revocar por la API (contrato §1, regla 2).
- Motivo de la ausencia (contrato §5.2).
- Purgar filas (contrato §7.5: en 0.1.x el portal no purga). Solo se deja el umbral que responde `410`.
- Marcar el contrato como `published` (lo hace el coordinador).

## Restricciones

- Identidad solo por `{tenant_id, oid}` en minúsculas; `person_id` nunca autoriza.
- Fechas guardadas en UTC; respuestas en hora de Bogotá con su zona (`-05:00`).
- `seq` global y estrictamente creciente, asignado en la misma transacción que la escritura desde una fila contadora bloqueada con `SELECT … FOR UPDATE`.
- Nombres de índices y llaves de MySQL/MariaDB de 64 caracteres o menos (las pruebas corren en SQLite y producción es MariaDB).
- Las pruebas nunca usan la red y corren con `APP_KEY` en el entorno (`.env*` bloqueado). Solo GUID inventados.
- Commits convencionales sin atribución de IA. Sin push, PR ni despliegue desde el agente.

## Tareas

- [x] S1. **Modelo y escritura.** Ruta: delegada (escritor). Migración `delegations` (id `dlg_` + ULID, titular, suplente, `starts_at`, `ends_at`, `status`, `created_by`, `created_at`, `revoked_at`, `revoked_by`, `revoked_via`, `seq`) y fila contadora `delegation_sequence` (`last_seq`, `purged_through`). Modelo `Delegation`, valor `Account` y servicio `DelegationWriter` (crear, editar, revocar por el portal, revocar por el directorio). Pruebas: `seq` creciente en cada alta, edición y revocación; el bloqueo es la primera consulta de cada transacción y compila a `for update` en MySQL; UTC guardado; revocada no se edita.
  - Evidencia: RED 0/20 (`App\Delegations\Account` y la migración no existían); GREEN 20/20 en `tests/Feature/Delegations` + `tests/Unit/Delegations`. Una edición o revocación que no cambia nada se deshace y no gasta `seq`. Commit `ce346c2`.
- [x] S2. **Bajas del directorio.** Ruta: delegada (escritor). `DirectorySync` revoca, dentro de la misma transacción del inquilino, las suplencias activas donde la cuenta quitada es titular o suplente, con `revoked_by: null` y `revoked_via: "directory_sync"`. También cuando se quita un inquilino entero porque su empresa se desactivó. Pruebas con Graph falso.
  - Evidencia: RED 2/4 (cuenta deshabilitada y empresa desactivada no revocaban); GREEN 4/4 en `DirectorySyncRevocationTest`; `tests/Feature/Directory` y `tests/Feature/Console` siguen en verde (187 pruebas, 1 omitida que ya existía). Commit `4916b1d`.
- [x] S3. **Permiso `delegations:read`.** Ruta: delegada (escritor). En `Integration::ABILITIES`; darlo pide confirmar con Microsoft (10 minutos) como `work:write`; la cuenta de emergencia no puede; convive con `work:write`. Documentación en `docs/api.md` §1 y `docs/manual-administracion.md` §1.3 y §2.7.
  - Evidencia: RED 0/7 (`Integration::DELEGATIONS_READ` no existía); GREEN 7/7 en `DelegationsReadPermissionTest`; `IntegrationsPageTest` e `IntegrationSigningSecretTest` sin cambios y en verde (66 pruebas con las nuevas). Commit `f62ec17`.
- [x] S4. **Lecturas de la API.** Ruta: delegada (escritor). `GET /api/v1/delegations/active` (§6) y `GET /api/v1/delegations/changes` (§7) con sus parámetros, formas, códigos (`200`, `401`, `403`, `410` con `code: cursor_expired`, `422`), intervalo `[starts_at, ends_at)`, sin cadenas, hora de Bogotá. Documentación en `docs/api.md` (§4 campo `code`, sección nueva de suplencias).
  - Evidencia: las pruebas se escribieron antes, pero la primera corrida ya tenía el código: 32/52 y 20 en error porque `DelegationChangesRequest::after()` chocaba con el gancho `after()` de `FormRequest` (se renombró a `cursor()`). No hubo RED limpio sin código. GREEN 52/52 en `DelegationsApiTest`. Commit `06f9032`.
- [ ] S5. **Pantalla del portal** (tramo 2, rama `feat/suplencias-pantalla` desde `origin/main` 61825c2). Crear, editar, revocar y renunciar con las reglas de §2.1 a §2.6.
  - [x] S5a. **Sin cruces bajo el bloqueo.** Ruta: en línea. `DelegationWriter` rechaza (`OverlappingDelegation`) un alta o una edición que se cruza con otra suplencia activa de la misma titular y la misma suplente, leyendo después del bloqueo del contador; prueba en MariaDB con una segunda conexión que espera ese bloqueo.
    - Evidencia: RED 3/5 en `DelegationOverlapTest` (no había comprobación; la quinta es una guarda que ya pasaba); GREEN 5/5, y `tests/Feature/Delegations` + `tests/Unit/Delegations` 88 pasan y 3 omitidas (MariaDB). La prueba nueva de `DelegationsMariaDbTest` no corre en esta máquina (no hay MariaDB): la corre el trabajo `mysql` de CI.
  - [x] S5b. **Reglas de la pantalla, permisos, Auditoría y avisos.** Ruta: en línea. Política `DelegationPolicy` (§2.1), servicio `DelegationActions` con las validaciones de §2.4 (lecturas simples antes de la transacción de escritura), Auditoría de cada acción (registro `delegations`) y avisos por correo (`DelegationNotifier`, §2.5).
    - Evidencia: **sin RED limpio**: el servicio, la política y los avisos se escribieron antes que `DelegationActionsTest`. La primera corrida de esas pruebas falló porque la ruta `delegations.index` (enlace de los correos) aún no existía; con la página, GREEN 16/16 (15 después de S5e, que cambió las dos pruebas de §2.6 por una).
  - [x] S5c. **«Mis suplencias».** Ruta: en línea. Página de la persona (`/suplencias`, formularios sin JavaScript): las suyas como titular y como suplente, crear con el buscador del directorio, cambiar fechas, revocar y renunciar con confirmación. «Crear también para mis otras cuentas» (§2.6) se construyó y se quitó: ver interpretación 11 y «Pendiente». Enlace en el menú de la cuenta. Sección §17 del manual.
    - Evidencia: RED 26 de 30 en error en `MyDelegationsPageTest` + `DelegationActionsTest` (sin rutas ni controlador); GREEN 30/30; `tests/Feature/Delegations` + `tests/Unit/Delegations` 118 pasan y 4 omitidas (MariaDB). `vendor/bin/pint --test`: limpio.
  - [x] S5d. **Administración › Suplencias.** Ruta: en línea. Vista de administrador (`/admin/suplencias`, Livewire `DelegationManager`) para ver todas, filtrar, crear con dos buscadores del directorio, cambiar fechas y revocar con confirmación. Entrada en el menú «Organización». El correo de una renuncia lleva a los administradores a esta sección. Secciones §2.12 y §17.5 del manual.
    - Evidencia: **sin RED limpio**: `AdminDelegationsTest` se escribió antes que el componente, pero no se corrió antes de escribirlo. GREEN 6/6 (una aserción de orden corregida en la primera corrida); `tests/Feature/Delegations` 114 pasan y 4 omitidas (MariaDB); `tests/Feature/Admin` en verde.
  - [x] S5e. **Sin autorización por la persona.** Ruta: en línea. La primera suite completa (4075 pruebas: 4061 pasan, 2 fallan, 12 omitidas) mostró que `PersonNeverAuthorizesTest` rechaza `LinkedAccounts` en `DelegationAccounts` (crear para otra cuenta de la persona, §2.6) y `person_id` en `DelegationActions` (rechazo de la misma persona, §2.4). Se quitó la creación para cuentas vinculadas y el rechazo pasó a `SamePerson`. Queda roja una prueba: ver «Pendiente».

- [ ] S6. **Hallazgos de la revisión del PR #137** (2026-12-22, revisión de código y de seguridad). Rama `feat/suplencias-pantalla` desde `b939ef4`.
  - [x] S6a. **V1 (seguridad, media): sin cuentas invitadas.** Ruta: delegada (escritor). `DelegationAccounts::of()` devuelve `null` para `is_guest === true` (como `DirectoryEntry::companyIdFor()`): una invitada B2B no abre `/suplencias`, no busca en el directorio de todas las empresas ni crea. `GET /suplencias` (la página que lleva el buscador) pasa a `throttle:60,1`. Manual §17.1.
    - Evidencia: RED 0/2 en `MyDelegationsPageTest` (la invitada recibía `200`; la ruta no tenía `throttle`); GREEN 2/2; `--filter=Delegation` 149 pasan y 4 omitidas (MariaDB). Commit `d7e6db9`.
  - [x] S6b. **H1 (decisión de Jhon, «Sí, bloquéalo»): vencida no se edita y el fin nunca queda en el pasado.** Ruta: delegada (escritor). `DelegationPolicy::update` rechaza una suplencia cuyo `ends_at` ya llegó (además de la revocada); `DelegationActions::edit` rechaza un `ends_at` nuevo anterior a ahora menos `PAST_TOLERANCE_MINUTES`, cambie o no `starts_at` («El fin no puede estar en el pasado.»); acortar una en curso a un fin futuro sigue valiendo. Las dos pantallas ya escondían «Cambiar fechas» en las vencidas (interpretación 16); una prueba lo fija. Contrato 0.1.3 (§2.1, §2.2, §2.4, §15) y manual §17.3 y §17.4.
    - Evidencia: RED 0/4 (`DelegationActionsTest`: vencida editable y fin pasado aceptado; `MyDelegationsPageTest`: `GET`/`PUT` de una vencida daban `200`/`302` y el fin pasado no daba error); GREEN 4/4; `--filter=Delegation` 153 pasan y 4 omitidas.
  - [x] S6c. **N1 (baja): el manual decía que el directorio es solo de la propia empresa.** Ruta: en línea. §9.4 del manual suma la excepción del buscador de la suplente (todas las empresas activas, como permite §2.4 y dice la interpretación 10) y §17.2 nombra el área, que el buscador sí muestra (`DirectoryEntry::roleLine()`).
    - Evidencia: solo documentación; releída contra `DelegationPeople::search()` (`MIN_SEARCH` 3, `MAX_RESULTS` 10, empresas activas) y las dos vistas.
  - [x] S6d. **N2 (baja): nombres como Markdown en los correos.** Ruta: en línea. El proyecto no tenía un ayudante para esto: `DelegationNotice` suma uno privado que escapa la barra invertida, el acento grave, `*`, `_`, `[`, `]`, `|`, `~` y `#`, y un `+`, `-` o `1.` al inicio, solo en el cuerpo (el asunto es texto plano). El HTML ya lo escapa la plantilla (`{{ $line }}`).
    - Evidencia: RED 0/1 en `DelegationActionsTest::test_names_in_the_e_mail_are_never_markdown` (la línea salía sin escapar); GREEN 1/1: el correo renderizado no tiene el enlace, ni `<em>`, ni un `<h1>` con el nombre.
    - Ronda 2 (verificador independiente, baja): un salto de línea dentro de un nombre abría una lista, un bloque de código o un `<br>`. Ahora todo espacio en blanco (`\s+`, Unicode) se junta en uno antes de escapar. RED 0/1 en `test_line_breaks_in_a_name_never_start_a_new_markdown_block` (la línea salía con los saltos); GREEN 1/1.
  - [x] S6e. **Revisión de código (importante): renuncia a una vencida.** Ruta: delegada (escritor). `DelegationPolicy::resign` solo miraba la suplente: un `POST /suplencias/{id}/renunciar` sobre una vencida la revocaba y escribía a la titular y a cada administrador «nombra a otra persona». Ahora rechaza una revocada o una cuyo `ends_at` ya llegó (mismo chequeo que `update`, en un `open()` privado); `revoke` no cambia (interpretación 16). Contrato 0.1.3 §2.3 y fila de §15 (mismo PATCH); manual §17.3.
    - Evidencia: RED 0/2 (`DelegationActionsTest::test_an_ended_or_revoked_one_admits_no_resignation`: la renuncia a una vencida no daba 403; `MyDelegationsPageTest::test_an_ended_one_admits_no_resignation`: la confirmación daba `200`); GREEN 2/2, sin correos ni entrada en Auditoría; la renuncia a una en curso sigue valiendo.
  - [ ] S6f. **Revisión de código (seguridad, baja): `is_guest` nulo.** Ruta: en línea, solo investigación; la guarda no cambió. `is_guest` es nulo hasta la primera entrada con Microsoft desde su migración (`2026_10_29_000003`), para empleados e invitados por igual. Cada entrada (`MicrosoftLogin::applyIdentity`, también al cambiar de cuenta vinculada) escribe un booleano; no hay «recordarme» y la web solo entra con Microsoft o con la cuenta de emergencia, así que una cuenta con `is_guest` nulo solo llega a `/suplencias` con una sesión anterior a esa migración. No hay de dónde rellenarlo: `upn` se guarda nulo para un UPN de invitado (`#EXT#`) y no hay `userType` en `users`; `directory_entries` solo prueba que una cuenta es miembro, no que otra sea invitada. Decide el coordinador (ver el informe de la ronda 3).

## Criterios de aceptación (tramo 1)

- Solo un token con `delegations:read`, no revocado y desde una IP permitida lee las suplencias; sin el permiso responde `403`.
- `active` devuelve solo las vigentes en `at` (`status` activo y `starts_at ≤ at < ends_at`) para esa cuenta en ese papel; ninguna da `200` con `items: []`, nunca `404`.
- `changes` devuelve en orden de `seq` las filas con `seq > after`, `limit` de 1 a 500 (por defecto 100), `next_cursor` igual a `after` si no hay cambios y `has_more`.
- `at` sin zona y `limit` fuera de rango responden `422` con `errors`; un cursor anterior a una purga responde `410` con `"code": "cursor_expired"`.
- Cada alta, edición o revocación recibe un `seq` mayor que todos los anteriores, en la misma transacción que la escritura.
- Una baja del directorio revoca las suplencias activas de esa cuenta, con `revoked_by: null` y `revoked_via: "directory_sync"`.
- Dar `delegations:read` pide confirmar con Microsoft; la cuenta de emergencia no puede.

## Criterios de aceptación (tramo 2)

- Crean, cambian fechas y revocan solo la cuenta titular y un administrador del portal (`portal_admin`, `super_admin`) con identidad de Microsoft; la suplente solo renuncia (`revoked_by` = suplente, `revoked_via: "portal"`); la cuenta de emergencia y una cuenta sin `azure_oid`/`tenant_id` reciben `403`. Lo impone `DelegationPolicy` en el servidor, en cada acción.
- Solo se editan `starts_at` y `ends_at`; una revocada o vencida no se edita ni admite renuncia (0.1.3); la regla del inicio en el pasado solo aplica si cambia `starts_at`; el fin nuevo nunca queda en el pasado (5 minutos de tolerancia).
- Una cuenta invitada (B2B) recibe `403` en toda la pantalla, también en el buscador.
- Se rechazan: la misma cuenta, otra cuenta de la misma persona (`person_id` solo para rechazar), inicio en el pasado (5 minutos de tolerancia), más de 90 días, suplente fuera del directorio de una empresa activa (lectura simple antes de la transacción) y un cruce con otra activa de la misma titular y la misma suplente (dentro de `DelegationWriter`, después del bloqueo del contador).
- Los formularios reciben la hora de Bogotá y el escritor guarda UTC.
- Avisos por correo (§2.5): a la suplente al crear y revocar; a la titular si lo hizo otra cuenta; a la titular y a los administradores en una renuncia.
- §2.6: cada fila es de cuenta a cuenta; una cuenta vinculada no crea para otra (interpretación 11).
- Cada alta, edición, revocación y renuncia queda en Auditoría (registro `delegations`).
- «Mis suplencias» para toda cuenta con Microsoft y Administración › Suplencias para los administradores, con su sección en el manual.

## Comprobaciones

- `APP_KEY=base64:… php artisan test` (suite completa) y las pruebas de `tests/Feature/Delegations` y `tests/Unit/Delegations`.
- `vendor/bin/pint --test`.
- Longitud de los nombres de índices de la migración (≤ 64).
- RED antes de implementar; GREEN después.

## Entrega

- Estrategia `auto-chain`, cadena `stacked-to-main` (PR apilados contra `main`).
- **Tramo 1** — rama `feat/suplencias`, desde `origin/main` 2538a38: S1 a S4. Termina cuando las dos lecturas y el permiso están documentados y probados. Sin pantallas.
- **Tramo 2** — rama nueva desde la punta de `feat/suplencias`: S5. Su PR apunta a `feat/suplencias` mientras el tramo 1 no esté en `main`, y a `main` después.
- Cada tarea cierra con un commit por unidad de trabajo, con sus pruebas y su documentación. ~400 líneas por PR es una guía de planeación, no un tope.
- El coordinador abre los PR, fusiona y despliega.

## Pendiente (fuera de la superficie de este tramo)

1. **`tests/Unit/Auth/PersonNeverAuthorizesTest.php` falla para `app/Delegations/SamePerson.php`** (menciona `person_id`). El contrato §2.4 exige rechazar otra cuenta de la misma persona y dice que `person_id` se usa «solo para rechazar». Hace falta una línea en `ALLOWED` de esa prueba, con su comentario: `'app/Delegations/SamePerson.php' => ['person_id'],` (rechaza una suplente que es otra cuenta de la misma persona titular; nunca autoriza). Hecho en el seguimiento (ver «Progreso»).
2. **`app/Audit/AuditPresenter.php`**: verbos y etiquetas en español para el registro `delegations` (`delegation.created` → «Creó una suplencia de», `delegation.updated` → «Cambió las fechas de una suplencia de», `delegation.revoked` → «Revocó una suplencia de», `delegation.resigned` → «Renunció a una suplencia de»; campos `principal` → «Titular», `substitute` → «Suplente», `delegation` → «Suplencia»). Hecho en el seguimiento (ver «Progreso»).
3. **`app/Admin/RoleMatrix.php` y su prueba**: una fila «Suplencias» (súper administrador y administrador). `RoleMatrixTest` crea usuarios sin identidad de Microsoft, y la política exige una, así que la fila necesita también cambiar esa prueba. Hecho en el seguimiento (ver «Progreso»).
4. **§2.6 «Crear también para mis otras cuentas»**: no se ofrece (interpretación 11). Volver a ofrecerlo es una decisión de Jhon sobre `PersonNeverAuthorizesTest`.

## Interpretaciones y preguntas

Decisiones tomadas donde el contrato no dice el detalle. Ninguna cambia el contrato; cualquiera se puede revisar.

1. **`after` es obligatorio** en `changes`: sin él responde `422`. El contrato dice «primera carga: `after=0`» pero no da un valor por defecto.
2. **Cuándo responde `410`.** La fila contadora guarda `purged_through` (0 en 0.1.x, porque no se purga). Responde `410` solo si `0 < after < purged_through`. `after=0` siempre funciona, porque es la recarga que el contrato pide tras un `410` (§7.5); si también diera `410`, la app quedaría en un ciclo.
3. **Qué revoca la sincronización.** Todas las filas con `status: active` de la cuenta dada de baja, también las que ya vencieron por fecha (el contrato dice «las suplencias activas», y «vencida» no es un estado). También cuenta como baja que la empresa de esa cuenta se desactive: sus personas salen del directorio.
4. **Sin cambios, sin `seq`.** Editar con las mismas fechas, o revocar una ya revocada, no cambia nada ni gasta un `seq`.
5. **Orden de `active`:** por `seq`. El contrato no fija un orden.
6. **Hora de las respuestas:** siempre `America/Bogota` (lo fija el contrato), no `config('app.timezone')`. Las suplencias se guardan en UTC, a diferencia del resto del portal, que guarda la hora de Bogotá.
7. **Precisión:** los instantes se guardan al segundo. `at` admite fracciones de segundo y se compara bien con el intervalo semiabierto.
8. **Mensajes de error** en inglés, como el resto de la API; `errors` nombra el parámetro.
9. **Reglas de la pantalla** (§2.1 quién puede, §2.4 validaciones) quedan para el tramo 2. El servicio de escritura solo impone lo que vale para todos: dos cuentas distintas, intervalo no vacío y que una revocada es final. En el tramo 2 se le sumó el cruce de la misma pareja, para leerlo bajo el bloqueo del contador.

Tramo 2:

10. **Buscador de la suplente en todas las empresas.** El contrato permite titular y suplente en inquilinos distintos (§2.4), así que el buscador mira el directorio de todas las empresas activas, no solo el de la propia (como `/personas`). Para no abrir el directorio de otra empresa más de lo necesario: al menos 3 letras, máximo 10 personas, y solo nombre, cargo, área, empresa y correo.
11. **«Crear también para mis otras cuentas» (§2.6) no se ofrece.** El contrato dice que la pantalla «puede» ofrecerlo. Se construyó y la suite completa lo rechazó: `Tests\Unit\Auth\PersonNeverAuthorizesTest` prohíbe que la persona (`person_id`, `LinkedAccounts`) autorice algo fuera del código de vinculación, y crear para otra cuenta de la persona es eso. Se quitó: cada cuenta crea la suya (cambiando de empresa en el encabezado), y el manual lo explica. Volver a ofrecerlo necesita que Jhon decida una excepción en esa prueba.
12. **Aviso a la titular.** El contrato dice «si quien la creó o la revocó fue un administrador». Se avisa a la titular siempre que la acción la hizo otra cuenta que la titular, que hoy solo puede ser un administrador. Si un administrador crea una suplencia para sí mismo, no se le avisa a sí mismo.
13. **Administradores avisados en una renuncia:** usuarios con `super_admin` o `portal_admin` más los correos de `PORTAL_SUPER_ADMIN_EMAILS` que aún no son cuentas, como `CompanyAdminNotifier`.
14. **Canal de los avisos: correo** (Microsoft Graph, `Notification::route('mail', …)`), con la marca de la empresa de quien lo recibe. Es el único canal del portal que llega a una suplente que está en el directorio pero nunca entró (el aviso al celular necesita una suscripción y la campana del inicio se calcula, no guarda avisos). Cambiar fechas no envía correo: el contrato no lo pide.
15. **Revocar una revocada** no es un `403`: no cambia nada, no audita ni avisa, y la pantalla dice «ya estaba revocada».
16. **Botones solo en las que no han terminado.** La pantalla no ofrece botones en las vencidas porque no cambian nada para las apps. Desde 0.1.3 (H1) el contrato tampoco deja editarlas y `DelegationPolicy::update` lo impone en el servidor; revocar una vencida sigue permitido en el servicio, sin botón.
17. **Auditoría.** `subject_id` de `activity_log` es numérico y el `id` de una suplencia es texto, así que el sujeto es la cuenta titular en el portal (si existe) y el `id` va en las propiedades (`delegation`). `App\Audit\AuditPresenter` no está en la superficie de este tramo: Auditoría muestra el evento crudo (`delegation.created · Ana Pérez`) y las etiquetas `principal`, `substitute` y `delegation`. Ver «Pendiente» abajo.
18. **Errores de la pantalla en español**, a diferencia de la API.

## Plan del tramo 2 (S5)

- Rama nueva desde la punta de `feat/suplencias`.
- Pantalla «Suplencias» para la persona (las suyas como titular y como suplente) y vista de administrador (`portal_admin` y `super_admin`). Cumple `marca-ryr`.
- Permisos de §2.1: crea, edita y revoca la titular o un administrador; la suplente solo renuncia; la cuenta de emergencia no puede nada (403).
- Validaciones de §2.4: no la misma cuenta ni otra cuenta de la misma persona (`person_id` solo para rechazar), inicio no en el pasado con 5 minutos de tolerancia (en una edición, solo si cambia `starts_at`), 90 días como máximo, suplente en `directory_entries`, sin cruce con otra activa de la misma titular y la misma suplente. El cruce se comprueba dentro de `DelegationWriter`, después del bloqueo del contador, para que dos altas simultáneas no se crucen.
- «Crear también para mis otras cuentas» (§2.6), una fila por cuenta.
- Avisos de §2.5 y Auditoría de cada alta, edición, revocación y renuncia.

## Impacto

- **0.1.3 (2026-12-22, PATCH):** contrato `portal-suplencias` 0.1.2 → 0.1.3 por H1 (no se edita una vencida; una edición no acepta un fin en el pasado) y la aclaración de V1 (una cuenta invitada no usa la pantalla ni aparece en el buscador). Solo cambia la pantalla del portal: la API de lectura (`/api/v1/delegations/active` y `/changes`) no cambia, ni sus campos ni sus códigos. El consumidor `tesoreria` solo lee, así que no tiene nada que cambiar.

## Progreso

- 2026-12-22: plan creado. Espejo en Engram: `odd/suplencias/tasks`.
- 2026-12-22: tramo 1 (S1 a S4) terminado en `feat/suplencias`. Commits `a3febd4` (plan), `ce346c2`, `4916b1d`, `f62ec17`, `06f9032`. Unas 2.385 líneas: 991 de código, 1.235 de pruebas y 159 de documentación. Pasa de las ~400 por las pruebas de cada regla del contrato; no se partió más para no separar cada regla de sus pruebas.
- Suite completa: 4026 pruebas, 4018 pasan y 8 omitidas (ninguna de las nuevas), 23520 aserciones. `vendor/bin/pint --test`: limpio. Nombres de índices: 22, 27 y 28 caracteres (`DelegationsSchemaTest` compila la migración para MySQL y comprueba ≤ 64).
- 2026-12-22: PR #134 fusionado en `main` (`fcb3e46`). A pedido del Revisor, antes de desplegar, rama `test/suplencias-mariadb`: `DelegationsMariaDbTest` (grupo `mysql`, mismas variables `AGENT_TEST_MARIADB_*` que `AgentViewsMariaDbTest`) prueba en MariaDB real alta, edición, revocación, `changes` paginado, `active` con `at` en `+09:00` y el borde del intervalo, `revokeForAccounts` dentro de una transacción externa (punto de guardado sin coincidencias: `last_seq` no cambia y la escritura externa se confirma) y una corrida de `DirectorySync` que da de baja una cuenta. No hay MariaDB en esta máquina: lo corre el trabajo `mysql` de CI. Se corrigió además el docblock de `DelegationWriter` sobre el orden de los bloqueos.
- 2026-12-22: tramo 2 (S5a a S5e) en `feat/suplencias-pantalla`. Commits `88a112f`, `82cf93a`, `d333ca7`, `1ba4117`, `9261d4c` (assets). Unas 3.380 líneas sumadas (≈1.540 de código y vistas, ≈1.090 de pruebas, ≈130 de documentación): pasa de las ~400 por las reglas del contrato y sus pruebas; un solo PR cohesivo.
- Suite completa: 4081 pruebas, 4068 pasan, 1 falla, 12 omitidas, 23761 aserciones. La que falla es `PersonNeverAuthorizesTest` para `app/Delegations/SamePerson.php` («Pendiente» 1). `vendor/bin/pint --test`: limpio. `npm run build`: solo cambió `public/build` por `.pb-2`, ya incluido en el commit de assets. S5 queda abierta hasta resolver «Pendiente».
- 2026-12-22, seguimiento autorizado por el coordinador («Pendiente» 1 a 3): `41836d2` (`SamePerson` en `ALLOWED` de `PersonNeverAuthorizesTest`; releído: su respuesta solo la usa `DelegationActions` para rechazar), `d04a1c8` (verbos y etiquetas en español en `AuditPresenter`; RED 0/2 y GREEN 2/2 en `DelegationAuditTest`; manual §17.7), `4089ab7` (fila «Suplencias» en `RoleMatrix`; `RoleMatrixTest` revisa cada celda con cuentas de Microsoft y aparte la cuenta de emergencia). «Pendiente» 4 (§2.6) sigue fuera.
- Suite completa: 4084 pruebas, 4072 pasan, 0 fallan, 12 omitidas, 23779 aserciones. `vendor/bin/pint --test`: limpio.
- 2026-12-22, hallazgos de la revisión del PR #137 (S6): V1 `d7e6db9`, H1 y contrato 0.1.3 `122d35b`, N1 `7e68326`, N2 `0a851ba`. Sin cambios de front end (las pantallas ya escondían «Cambiar fechas» en las vencidas), así que no hubo `npm run build`.
- Suite completa: 4091 pruebas, 4079 pasan, 0 fallan, 12 omitidas, 23807 aserciones (código de salida 0). `--filter=Delegation`: 154 pasan y 4 omitidas (MariaDB). `vendor/bin/pint --test`: limpio. S6 queda abierta hasta la verificación independiente del coordinador.
- 2026-12-22, ronda 3 (revisión de código del PR #137): S6e `372bc8f`; S6f investigado sin cambio de código. Suite completa: 4094 pruebas, 4082 pasan, 0 fallan, 12 omitidas, 23824 aserciones (salida 0). `--filter=Delegation`: 157 pasan y 4 omitidas. `vendor/bin/pint --test`: limpio.
