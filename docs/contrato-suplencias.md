# Contrato de integración: suplencias — Portal RYR

> **Versión 0.1.3, aprobada por Jhon (2026-12-22).** En el portal están construidos los datos, la API de lectura y el permiso `delegations:read` (`main` d41347c); la pantalla de §2 todavía no.
> Es el acuerdo entre el portal y las apps que necesitan saber quién suple a quién, para que ambos lados se construyan por separado y encajen.

Este documento es para los equipos de las apps que leen las suplencias y para quien implemente la parte del portal. Nace del pedido de Tesorería (`buzon/portal/20261203-tesoreria-011.md` del centro de oficinas) y del diseño de Arquitectura e integración (`investigaciones/20261214-suplencias-portal.md` del centro).

Lo común con el [contrato de tareas y aprobaciones](contrato-tareas-aprobaciones.md) (v0.2.1) no se repite aquí: se cita por sección. Lo que no se dice en ninguno de los dos sigue las reglas de la API actual ([`docs/api.md`](api.md)).

| Dato | Valor |
|---|---|
| **Identificador** | `portal-suplencias` |
| **Versión** | 0.1.3 |
| **Estado** | Aprobado (`approved`) |
| **Dueño** | `portal` |
| **Consumidores** | `tesoreria` (primer consumidor) |
| **Interfaz** | API HTTP de solo lectura |
| **Dirección base** | `https://apps.segurexlatam.net/api/v1` |
| **Formato** | JSON, en UTF-8. Fechas en ISO 8601 con zona horaria, como en el contrato de tareas (encabezado y campo `due_at` de §3.2). |

---

## 1. Propósito y papeles

Una **suplencia** dice que, entre dos fechas, una cuenta (la **suplente**) reemplaza a otra (la **titular**), por ejemplo durante unas vacaciones. Vale para todas las apps, no para una sola: es por persona, no por app (decisión de Jhon, 2026-12-02).

| Quién | Qué hace |
|---|---|
| **Portal RYR** | Es la **fuente de verdad**. Guarda las suplencias, las muestra en su pantalla y deja crearlas y revocarlas (sección 2). Las entrega a las apps por la API de esta guía. |
| **App consumidora** (Tesorería, y las que se sumen) | Lee las suplencias, guarda una copia y decide con ella y con sus propios roles si la suplente puede actuar. |

Reglas de fondo:

1. **Va del portal a la app, y solo para leer.** Es el sentido contrario al contrato de tareas, que va de la app al portal para escribir. Por eso es un contrato aparte, con su propio permiso y su propio ritmo de versiones.
2. **La API no crea, cambia ni revoca nada.** En 0.1.0 eso se hace solo en una pantalla del portal (sección 2).
3. **Una suplencia une dos cuentas**, cada una como `{tenant_id, oid}` (sección 4).
4. **Una suplencia no da permisos.** Cada app comprueba que la cuenta suplente tenga el rol en esa empresa antes de dejarla actuar (sección 8).
5. **Una suplencia vence sola** al llegar `ends_at`, sin que nadie la toque.

```text
Persona o administrador ── pantalla del portal ──▶ Portal (crea o revoca)

App ── GET /api/v1/delegations/active ──▶ Portal   (quién suple a quién en un momento)
App ── GET /api/v1/delegations/changes ─▶ Portal   (cambios para la copia de la app)
          (token Bearer, permiso delegations:read)
```

---

## 2. Crear, editar y revocar una suplencia

Se hace en una **pantalla del portal**, no por la API. La API de 0.1.0 es solo de lectura para las apps. Las reglas de esta sección las decidió Jhon el 2026-12-22.

### 2.1 Quién puede hacer qué

| Acción | Quién |
|---|---|
| **Crear** | La **cuenta titular** (la persona que se va a ausentar) o un **administrador del portal**. |
| **Editar** | Quien puede crearla: la cuenta titular o un administrador del portal. |
| **Revocar** | La cuenta titular o un administrador del portal. |
| **Renunciar** | La **cuenta suplente**, sobre una suplencia donde ella es la suplente. |

- **Administrador del portal** quiere decir el administrador (`portal_admin`) y el súper administrador (`super_admin`) del [manual de administración](manual-administracion.md), sección 1.2.
- **La cuenta de emergencia no puede crear, editar ni revocar**: no tiene `oid` para figurar en `created_by` ni en `revoked_by`.
- **Una cuenta invitada (B2B) de otra organización tampoco**: no está en el directorio sincronizado (7.4), así que no crea, no edita, no revoca, no renuncia ni usa la pantalla, y no aparece en el buscador de la suplente.
- Nadie más crea una suplencia: ni el jefe de la persona ni la suplente.
- Además, el portal revoca solo cuando una de las dos cuentas sale del directorio sincronizado o se desactiva su empresa (7.4).

### 2.2 Ediciones

- Solo se pueden editar `starts_at` y `ends_at`.
- **Cambiar la suplente no es una edición:** es revocar la suplencia y crear otra. Así un `id` nunca cambia de persona.
- Una suplencia revocada no se edita: su `status` es final.
- **Una suplencia cuyo `ends_at` ya pasó (vencida) no se edita**, aunque su `status` siga en `active`.
- Cada edición recibe un `seq` nuevo y sale en el feed (7.3).
- Una edición cumple las mismas validaciones de 2.4. La de no empezar en el pasado solo se aplica si la edición cambia `starts_at`: acortar `ends_at` de una suplencia que ya empezó es válido, siempre que el nuevo fin siga en el futuro.
- **Una edición nunca deja `ends_at` en el pasado**, con la misma tolerancia de 5 minutos de 2.4, cambie o no `starts_at`.

### 2.3 Renuncia de la suplente

- Una renuncia es una revocación: `status: revoked`, `revoked_by` con la cuenta suplente y `revoked_via: "portal"`.
- Al renunciar, el portal avisa a la cuenta titular y a los administradores del portal, para que nombren a otra persona (2.5).
- Una suplencia vencida (su `ends_at` ya pasó) o revocada no admite renuncia.

### 2.4 Validaciones al crear y al editar

El portal rechaza:

- que la suplente sea la misma cuenta que la titular;
- que la suplente sea otra cuenta de la misma persona. Para esto el portal sí usa `person_id`, solo para rechazar, nunca para autorizar (contrato de tareas §8, punto 2);
- que `starts_at` esté en el pasado, con una tolerancia de **5 minutos** (al crear, o al cambiar `starts_at` en una edición);
- que una edición deje `ends_at` en el pasado, con la misma tolerancia (2.2);
- que dure más de **90 días** entre `starts_at` y `ends_at`;
- que la cuenta suplente no esté en el directorio sincronizado. Basta con que tenga cuenta allí, aunque nunca haya entrado al portal. Una cuenta invitada (B2B) nunca está (2.1, 7.4);
- que se cruce en el tiempo con otra suplencia activa de la **misma titular y la misma suplente**.

El portal permite:

- **titular y suplente en empresas (inquilinos) distintos**, como pide Tesorería;
- **dos o más suplentes a la vez** para la misma titular, siempre que sean cuentas distintas.

### 2.5 Avisos

Los avisos son un comportamiento de la pantalla del portal, **no son parte de la API**: las apps no los reciben ni los envían.

- Cuando se crea o se revoca una suplencia, el portal avisa a la **cuenta suplente**.
- Si quien la creó o la revocó fue un administrador, avisa también a la **cuenta titular**.
- Cuando la suplente renuncia, avisa a la cuenta titular y a los administradores del portal (2.3).

### 2.6 Varias cuentas de una misma persona

Si una persona tiene cuenta en Segurex y en Derivados y se ausenta de las dos, son **dos suplencias**, una por cuenta. La pantalla puede ofrecer «crear también para mis otras cuentas», pero cada fila sigue siendo de cuenta a cuenta.

---

## 3. Registro de la app en el portal

Cada app lee con el token de su propia integración, creada en **Administración › Integraciones** como dice [`docs/api.md`](api.md), sección 1, y el contrato de tareas §2.2:

| Dato | Qué es |
|---|---|
| **Nombre del sistema** | Por ejemplo «Tesorería». Es el nombre que aparece en Auditoría. |
| **Permiso `delegations:read`** | Nuevo. Permite leer las suplencias (secciones 6 y 7). Es independiente de `work:write`: una integración puede tener uno sin el otro. |
| **IP permitidas** | Las del servidor de la app. Se recomienda no dejar la lista vacía. |

El token se envía como en el resto de la API:

```http
Authorization: Bearer <token>
```

El token se crea, se guarda, se rota y se revoca igual que los demás ([`docs/api.md`](api.md), sección 1; contrato de tareas §2.2). `delegations:read` se emite igual que `work:write` (decisión de Jhon, 2026-12-22):

- Solo el súper administrador (`super_admin`) lo da, en **Administración › Integraciones**.
- Darlo pide confirmar de nuevo la sesión con Microsoft si la última confirmación tiene más de 10 minutos, como dice [`docs/api.md`](api.md), sección 1. La cuenta de emergencia no puede darlo.
- Puede ir en la misma integración que ya tiene `work:write`; no hace falta un token aparte.
- Jhon autoriza cada app que lo recibe, una por una.

---

## 4. Identidad

Las reglas de identidad son las del contrato de tareas: §1, regla de fondo 3 (una persona se identifica por `{tenant_id, oid}` de su cuenta de Microsoft, nunca por el correo) y §8, puntos 1 y 2 (solo `{tenant_id, oid}`; `person_id` nunca autoriza nada).

Aplicadas a las suplencias:

- **Cada suplencia une una cuenta titular con una cuenta suplente**, las dos como `{tenant_id, oid}`. No se ata a `person_id` ni a la persona vinculada.
- «Por persona, no por app» quiere decir que una suplencia vale para todas las apps, no que se ate a `person_id`.
- Los GUID siguen las mismas reglas que `assignee` en el contrato de tareas §3.2.

---

## 5. El recurso

### 5.1 Ejemplo

```json
{
  "id": "dlg_01JF8K2Q3W",
  "principal":  { "tenant_id": "6f1c2a9e-0000-4000-8000-000000000001", "oid": "0b7d5e3a-0000-4000-8000-000000000002" },
  "substitute": { "tenant_id": "6f1c2a9e-0000-4000-8000-000000000001", "oid": "5c2e8d14-0000-4000-8000-000000000003" },
  "starts_at": "2026-12-20T00:00:00-05:00",
  "ends_at":   "2027-01-05T00:00:00-05:00",
  "status": "active",
  "created_by": { "tenant_id": "6f1c2a9e-0000-4000-8000-000000000001", "oid": "0b7d5e3a-0000-4000-8000-000000000002" },
  "created_at": "2026-12-14T10:12:00-05:00",
  "revoked_by": null,
  "revoked_at": null,
  "revoked_via": null,
  "seq": 1042
}
```

Los GUID de los ejemplos son inventados. La documentación y las pruebas usan solo valores inventados como estos.

### 5.2 Campos

| Campo | Descripción |
|---|---|
| `id` | Identificador de la suplencia en el portal. Es fijo. La app lo guarda en su auditoría (sección 8). |
| `principal` | Cuenta titular, `{tenant_id, oid}`: la que se ausenta. |
| `substitute` | Cuenta suplente, `{tenant_id, oid}`: la que la reemplaza. Puede ser de otro inquilino. |
| `starts_at` | Desde cuándo vale. ISO 8601 con zona. |
| `ends_at` | Hasta cuándo vale, sin incluir ese instante (5.3). ISO 8601 con zona. |
| `status` | `active` o `revoked`. |
| `created_by` | Cuenta que la creó, `{tenant_id, oid}`: la titular o un administrador (sección 2). |
| `created_at` | Cuándo se creó. ISO 8601 con zona. |
| `revoked_by` | Cuenta que la revocó, `{tenant_id, oid}`: la titular, un administrador o, si renunció, la suplente (2.3). `null` si no está revocada o si la revocación fue automática (7.4). |
| `revoked_at` | Cuándo se revocó, o `null`. |
| `revoked_via` | Por dónde se revocó: `"portal"` (una persona en la pantalla del portal) o `"directory_sync"` (la sincronización del directorio, 7.4). `null` si no está revocada. Es el canal, no un motivo personal. |
| `seq` | Cursor de la sección 7. Es **global** (un solo contador para todas las suplencias), **solo crece** y **puede tener huecos**. El portal lo sube en cada alta, edición o revocación. |

**No hay campo de motivo.** Así «incapacidad» o «licencia» no viajan a ninguna app.

> **Nota para quien implemente el portal: `seq`.** Asigne el `seq` en la **misma transacción** que la escritura de la suplencia, tomándolo de una fila contadora bloqueada con `SELECT … FOR UPDATE`. Si no, dos escrituras simultáneas pueden confirmar 1043 antes que 1042, y una app que ya leyó `after=1043` pierde 1042 para siempre. Que haya huecos no importa; que se confirme un número menor después de uno mayor, sí.

### 5.3 Intervalo, estado y vencimiento

- **Intervalo semiabierto** `[starts_at, ends_at)`: la suplencia vale desde `starts_at` y deja de valer justo en `ends_at`. Así no hay huecos ni dobles a medianoche.
- Una suplencia está **vigente** en un instante `t` si `status` es `active` y `starts_at ≤ t < ends_at`.
- **«Vencida» no es un estado.** La app compara `ends_at` con la hora actual. Por eso la suplencia vence sola.
- **Fechas:** el portal guarda en UTC y responde con la hora de Bogotá y su zona (`-05:00`), como en el contrato de tareas. Las apps comparan **instantes**, nunca textos.
- **Cadenas:** una suplencia **no se hereda**. Si C suple a B y B suple a A, C no recibe lo de A. Ninguna app debe deducir otra cosa.

---

## 6. Vigentes en un momento: `GET /api/v1/delegations/active`

Permiso `delegations:read`.

```bash
curl -s "https://apps.segurexlatam.net/api/v1/delegations/active?tenant_id=6f1c2a9e-0000-4000-8000-000000000001&oid=5c2e8d14-0000-4000-8000-000000000003&as=substitute&at=2026-12-22T09:30:00-05:00" \
  -H "Authorization: Bearer $TOKEN"
```

| Parámetro | Descripción |
|---|---|
| `tenant_id`, `oid` | La cuenta que se consulta. |
| `as` | `principal`: quién suple a esta cuenta en ese momento. `substitute`: a quién suple esta cuenta en ese momento. |
| `at` | Opcional. El instante de la consulta, ISO 8601 **con zona**. Por defecto, ahora. Sin zona responde `422`, como `due_at` en el contrato de tareas §3.2. |

Responde `200` con las suplencias (recurso de la sección 5) vigentes en `at` (5.3) para esa cuenta en ese papel:

```json
{ "items": [ { "id": "dlg_01JF8K2Q3W", "…": "…" } ] }
```

- Sin cursor: es una consulta de un momento, no una página.
- Si no hay ninguna vigente, responde `200` con `"items": []`. **Nunca `404`.**

Usos:

- `as=principal`: Tesorería manda la tarea «Pagar solicitud N» a las pagadoras y también a sus suplentes vigentes, un elemento por persona con `PUT /api/v1/work-items/{external_id}` (contrato de tareas §3.2).
- `as=substitute`: la app lo consulta **en el momento** de una acción con dinero o aprobación, para autorizarla (sección 8).

---

## 7. Cambios para la copia de cada app: `GET /api/v1/delegations/changes`

Permiso `delegations:read`.

```bash
curl -s "https://apps.segurexlatam.net/api/v1/delegations/changes?after=1041&limit=500" \
  -H "Authorization: Bearer $TOKEN"
```

```json
{
  "items": [
    {
      "id": "dlg_01JF8K2Q3W",
      "principal":  { "tenant_id": "6f1c2a9e-0000-4000-8000-000000000001", "oid": "0b7d5e3a-0000-4000-8000-000000000002" },
      "substitute": { "tenant_id": "6f1c2a9e-0000-4000-8000-000000000001", "oid": "5c2e8d14-0000-4000-8000-000000000003" },
      "starts_at": "2026-12-20T00:00:00-05:00",
      "ends_at":   "2027-01-05T00:00:00-05:00",
      "status": "active",
      "created_by": { "tenant_id": "6f1c2a9e-0000-4000-8000-000000000001", "oid": "0b7d5e3a-0000-4000-8000-000000000002" },
      "created_at": "2026-12-14T10:12:00-05:00",
      "revoked_by": null,
      "revoked_at": null,
      "revoked_via": null,
      "seq": 1042
    }
  ],
  "next_cursor": 1042,
  "has_more": false
}
```

### 7.1 Por qué un cursor y no una fecha

Con una fecha se pierden o se repiten cambios hechos en el mismo segundo, y se depende del reloj de dos servidores. El cursor es `seq` (5.2).

### 7.2 Cómo se usa

1. **Primera carga:** `after=0`.
2. El portal devuelve en `items` las suplencias cuyo `seq` es mayor que `after`, en orden de `seq`, cada una en su estado actual.
3. La app reemplaza en su copia cada fila por su `id` y guarda `next_cursor`.
4. Si `has_more` es `true`, pide de nuevo con `after=<next_cursor>` hasta que sea `false`.
5. En la siguiente pasada de su cron, pide desde el último `next_cursor` guardado.

- `limit` es la cantidad de filas por página: de 1 a 500, por defecto 100. Fuera de ese rango responde `422`.
- Sin cambios nuevos, responde `"items": []`, `next_cursor` igual al `after` recibido (nunca `null`) y `has_more: false`.
- `seq` puede tener huecos (5.2): la app no espera números seguidos.

### 7.3 Ediciones y revocaciones

- **Nunca se borra una fila.** Revocar deja `status: revoked`, llena `revoked_at` y `revoked_via`, sube el `seq` y la fila sale en el feed.
- Una revocación hecha por una persona en la pantalla del portal, también la renuncia de la suplente (2.3), lleva `revoked_via: "portal"` y su cuenta en `revoked_by`.
- **Una edición** (solo `starts_at` o `ends_at`, 2.2; por ejemplo, acortar `ends_at`) también sube el `seq` y sale en el feed.
- Como cada fila tiene un solo `seq`, el feed trae el último estado de cada fila, no cada paso intermedio.

### 7.4 Cuentas que salen del directorio

Cuando una cuenta **deja de estar en el directorio sincronizado**, el portal revoca las suplencias activas donde está, como titular o como suplente. Pasa si la cuenta se deshabilita o se borra en Microsoft, si es de invitado, si no tiene correo (ni `mail` ni un `userPrincipalName` válido) o si su correo deja de llevarla a una empresa activa del portal: en un inquilino con varias empresas decide el dominio y, si ningún dominio coincide, la empresa principal del inquilino; sin empresa principal, la cuenta sale. En un inquilino con una sola empresa el dominio no cuenta. Además, **desactivar una empresa** en el portal revoca las suplencias de las cuentas de esa empresa. Todo esto ocurre en la siguiente sincronización del directorio (una vez al día, a las 03:30 de Bogotá), no en el momento del cambio. La revocación no se deshace: si la cuenta vuelve, hay que crear una suplencia nueva (decisión de Jhon, 2026-12-22). Esas revocaciones llevan `revoked_by: null` y `revoked_via: "directory_sync"`, y salen en el feed.

### 7.5 Cursor vencido: `410`

En 0.1.0 el portal no purga filas. Si algún día lo hace, un cursor anterior a la purga responde `410` con el cuerpo de error JSON de [`docs/api.md`](api.md), sección 4, y `"code": "cursor_expired"`. La app borra su copia y recarga desde `after=0`.

---

## 8. Reglas para las apps

1. **La suplencia no da permisos.** Antes de dejar actuar a la suplente, la app comprueba que esa cuenta tenga el rol en esa empresa. Ejemplo: una pagadora de Derivados que suple a una de Segurex solo paga en Segurex si Tesorería le dio ese rol.
2. **Nadie aprueba ni paga lo propio**, tampoco como suplente. La suplente no aprueba ni paga una solicitud que ella creó. Es una regla de cada app: el portal no lo sabe.
3. **Sin cadenas** (5.3): la app solo usa suplencias directas.
4. **Dos o más suplentes a la vez:** la app manda la tarea a todas y la primera que actúa la cierra.
5. **Copia fresca:** el cron de cada app lee `changes` **cada 5 minutos o menos**.
6. **Consulta en vivo para dinero y aprobaciones:** para pagar, aprobar u otra acción con dinero o aprobación, la app consulta `active?as=substitute` **en el momento** de la acción y espera la respuesta **3 s como máximo**. Usa su copia **solo** si el portal no responde en ese tiempo, hay un error de red, o responde `429` o `5xx`, y lo deja en la auditoría: «verificado con la copia de las 10:05». Un `401`, `403` o `422` **bloquea** la acción con suplencia: son errores de la app (token revocado, sin `delegations:read`, IP no permitida o parámetros mal formados), no del portal, y la copia no los resuelve.
7. **Auditoría:** la app guarda «por X en reemplazo de Y» con el `id` de la suplencia, para rastrearla en el portal.
8. **Comparar instantes:** la app compara fechas como instantes, con su zona, y respeta el intervalo semiabierto (5.3).

---

## 9. Seguridad y privacidad

Valen las reglas del contrato de tareas §8 que aplican a una lectura: identidad solo por `{tenant_id, oid}` (puntos 1 y 2), secretos en el gestor de secretos (punto 7), todo por HTTPS (punto 8) y lista de IP (punto 9). Además:

1. **El feed dice quién falta y cuándo.** Es un dato personal. Solo lo leen integraciones con `delegations:read`.
2. **Sin motivo de la ausencia** (5.2).
3. **Datos mínimos en la app:** cada app puede guardar solo las filas de sus propios usuarios.
4. **Ejemplos y pruebas** solo con GUID inventados.

---

## 10. Errores y límites

Los errores y límites son los del contrato de tareas §9.1 y §9.2 y de [`docs/api.md`](api.md), secciones 4 y 5. Para estas llamadas:

| Código | Cuándo |
|---|---|
| `401` | Falta el token, no existe, fue revocado o fue reemplazado al rotarlo (contrato de tareas §9.1). |
| `403` | El token no tiene el permiso `delegations:read`, o la llamada viene de una IP que no está en su lista. |
| `410` | `"code": "cursor_expired"`: el cursor es anterior a una purga (7.5). Recargue desde `after=0`. |
| `422` | Datos inválidos, por ejemplo `at` sin zona horaria o `limit` fuera de 1 a 500. `errors` dice qué parámetro falló. |
| `429` | Demasiadas llamadas. Espere los segundos de `Retry-After`. |
| `5xx` | Error del portal. Reintente con espera creciente. Para una acción con dinero o aprobación, aplique la regla 6 de la sección 8. |

Las dos llamadas son de lectura: repetirlas siempre es seguro. El límite de llamadas por token es el general de [`docs/api.md`](api.md), sección 5.

---

## 11. Pruebas desde staging

El portal existe **solo en producción**: no hay un portal de staging. Una app en staging no se conecta al portal real sin una decisión de Jhon.

Regla para las apps (Tesorería ya la eligió): en staging, la app usa un doble de `active` y `changes` con GUID inventados; nunca se conecta al portal de producción.

- El doble vive dentro de la propia app y prueba las secciones 6 y 7 con respuestas fijas armadas con los ejemplos de este contrato (5.1, 6 y 7): también `items: []`, `has_more: true`, una fila revocada por `portal` y otra por `directory_sync`, `410` y `422`.
- El día que pase a producción, la app hace una prueba de humo con su propio token real, ya autorizado por Jhon: solo lee `active` y `changes`, así que no cambia nada en el portal. No hay una integración de prueba en el portal (decisión de Jhon, 2026-12-22): un token con `delegations:read` ve todas las suplencias reales, y filtrarlo para una sola prueba costaría más de lo que aporta.

---

## 12. Versiones y compatibilidad

- **Versión semántica:** MAJOR rompe a los consumidores; MINOR agrega (un campo o un endpoint nuevo); PATCH solo cambia el texto.
- **La app ignora los campos que no conoce**, para que un cambio MINOR no la rompa.
- **Estados:** `draft`, `approved` (este), `published` (con el código del portal ya en `main`) y `deprecated`.
- **Consumidores:** `tesoreria` confirmó la 0.1.0 con su `consumer_ack` (2026-12-22). Otras oficinas que probablemente lo usen (`gestor-contabilidad`, `sgx-gastos`, `compras`) se suman como consumidores cuando lo pidan.
- **Cambios:** el portal los anuncia a los consumidores con un `contract_notice` del centro de oficinas. Un cambio en este contrato no obliga a reconfirmar el de tareas, ni al revés.
- La ficha de este contrato va en `contratos/` del centro de oficinas; el texto completo es este archivo.

---

## 13. Lista de chequeo para el equipo de la app

Registro:

- [ ] Hay una integración con `delegations:read` y las IP del servidor.
- [ ] El token está en el gestor de secretos, no en el código.

Copia:

- [ ] La primera carga usa `after=0`, y las siguientes el último `next_cursor` guardado.
- [ ] Pide de nuevo mientras `has_more` sea `true`; usa `limit` entre 1 y 500.
- [ ] No espera `seq` seguidos: puede haber huecos.
- [ ] Reemplaza cada fila por su `id`; no borra filas revocadas, las marca.
- [ ] Ante `410`, borra la copia y recarga desde `after=0`.
- [ ] El cron corre cada 5 minutos o menos.

Uso:

- [ ] Identifica las cuentas por `{tenant_id, oid}`, nunca por correo ni por `person_id`.
- [ ] Compara instantes con zona y usa el intervalo `[starts_at, ends_at)`.
- [ ] No hereda suplencias en cadena.
- [ ] Comprueba el rol de la suplente en esa empresa antes de dejarla actuar.
- [ ] No deja que nadie apruebe ni pague lo propio, tampoco como suplente.
- [ ] Para dinero o aprobaciones consulta `active?as=substitute` en el momento, con 3 s como máximo; usa la copia solo ante tiempo agotado, error de red, `429` o `5xx`, y lo registra; ante `401`, `403` o `422` bloquea la acción con suplencia.
- [ ] Trata `"items": []` de `active` como «sin suplencias vigentes».
- [ ] Guarda «por X en reemplazo de Y» con el `id` de la suplencia.
- [ ] Guarda solo las filas de sus propios usuarios, si así lo decide.

Pruebas (sección 11):

- [ ] En staging, la app usa un doble de `active` y `changes` con GUID inventados; nunca se conecta al portal de producción. El día que pasa a producción, hace una prueba de humo de solo lectura con su token real (sección 11).

---

## 14. Preguntas abiertas

Ninguna por ahora.

---

## 15. Registro de cambios

| Versión | Fecha | Cambio |
|---|---|---|
| 0.1.0 | 2026-12-22 | Primer borrador, con el diseño de Arquitectura e integración (2026-12-14) y la decisión de Jhon: crean una suplencia la cuenta titular y un administrador del portal, nadie más. Lectura por `delegations:read`, vigentes con `active` y copia con el cursor `seq` de `changes`. |
| 0.1.0 | 2026-12-22 | Revisión de Integración: `seq` global, creciente y con huecos, asignado en la misma transacción con `SELECT … FOR UPDATE`; `401` en errores; consulta en vivo con 3 s como máximo; nueva sección 11 de pruebas desde staging (doble de `active` y `changes`, nunca producción; prueba de humo solo con una integración de prueba del portal, si Jhon la aprueba); `revoked_by: null` en la revocación automática y nuevo campo `revoked_via` (`portal` o `directory_sync`); forma de `active` (`200` con `items`, nunca `404`), cuerpo del `410` con `code`, `limit` de 1 a 500 (por defecto 100) y `next_cursor` sin cambios. Se cierran las preguntas de `revoked_by` y de la forma de las respuestas; las demás llevan la recomendación de Integración. |
| 0.1.0 | 2026-12-22 | Decisiones del usuario sobre §14: crean, editan y revocan la titular y un administrador (`portal_admin` o `super_admin`), nunca la cuenta de emergencia; la suplente puede renunciar (`revoked_by` = suplente, `revoked_via: "portal"`); solo se editan `starts_at` y `ends_at`, y cambiar la suplente es revocar y crear; validaciones de la pantalla (sin inicio en el pasado, con 5 minutos de tolerancia; 90 días como máximo; suplente en el directorio sincronizado; sin cruces con la misma titular y la misma suplente); avisos de la pantalla del portal, fuera de la API. Quedan abiertas la emisión de tokens y la integración de prueba. |
| 0.1.0 | 2026-12-22 | Decisión de Jhon sobre la emisión de `delegations:read` (sección 3): la da solo el súper administrador, con la misma confirmación de sesión que `work:write`, puede ir en la misma integración, y Jhon autoriza cada app. Queda abierta la integración de prueba. |
| 0.1.0 | 2026-12-22 | Decisión de Jhon sobre la prueba antes de producción (sección 11): no hay integración de prueba en el portal; la app hace una prueba de humo de solo lectura con su token real el día que pasa a producción. Sin preguntas abiertas. |
| 0.1.0 | 2026-12-22 | Jhon aprueba el contrato completo («Sí, apruebo»). Pasa de `draft` a `approved`; será `published` cuando el código esté en `main`. |
| 0.1.1 | 2026-12-22 | PATCH por la revisión del Revisor, aprobado por Jhon («Sí, hazlo»): la consulta en vivo de 8.6 usa la copia solo ante tiempo agotado, error de red, `429` o `5xx`, y un `401`, `403` o `422` bloquea la acción (antes «o falla» podía leerse como fallar abierto); una suplencia revocada no se edita (2.2). |
| 0.1.2 | 2026-12-22 | PATCH por la nota 3 del Revisor sobre el PR #134, aprobado por Jhon («Sí, documéntalo»): 7.4 dice todo lo que revoca la sincronización (cuenta deshabilitada o borrada, invitada, sin correo, o cuyo correo ya no la lleva a una empresa activa: por dominio en un inquilino con varias empresas, o a la principal del inquilino) y que desactivar una empresa revoca las suplencias de sus cuentas; la revocación no se deshace. El encabezado dice qué ya está construido. |
| 0.1.3 | 2026-12-22 | PATCH por el hallazgo H1 de la revisión del PR #137, aprobado por Jhon («Sí, bloquéalo»): no se edita una suplencia cuyo fin ya pasó y una edición no acepta un fin en el pasado. Además, por el hallazgo V1 de la misma revisión, 2.1 y 2.4 dicen que una cuenta invitada (B2B) no usa la pantalla ni aparece en el buscador de la suplente. Por la revisión de código del mismo PR, 2.3 dice que una suplencia vencida o revocada no admite renuncia. |

Los cambios a este contrato los decide Jhon, con un PR en el repositorio del portal (GrupoRyR/Portal-RYR).
