# API para sistemas externos — Portal RYR

Esta guía es para el equipo de TI que conecta un sistema (un monitor de disponibilidad, una herramienta de gestión) con el Portal RYR. Con la API usted puede:

- **leer el catálogo** de aplicaciones del portal;
- **reportar el estado** de una aplicación: si funciona, si está lenta o si está caída;
- **publicar tareas y aprobaciones** en el inicio de cada persona (solo la app de tareas, sección 7);
- **publicar las cifras del panel gerencial** de una empresa (solo el robot de SAP, sección 8);
- **leer las suplencias**: quién suple a quién y entre qué fechas (sección 9).

El portal no depende de estos sistemas: si ninguno usa la API, todo sigue funcionando igual.

- **Dirección base:** `https://apps.segurexlatam.net/api/v1`
- **Formato:** JSON, en UTF-8. Las fechas van en ISO 8601 con la hora de Bogotá (`2026-10-06T10:00:00-05:00`).

---

## 1. Token de acceso

Cada sistema tiene su propio token. Lo crea un súper administrador en **Administración → Integraciones → Nuevo token**, eligiendo:

- **Nombre del sistema**, por ejemplo «Monitor de disponibilidad». Es el nombre que aparece en Auditoría.
- **Permisos:**

  | Permiso | Qué permite |
  |---|---|
  | `catalog:read` | Leer el catálogo de apps, sin usuarios ni reglas de acceso |
  | `status:write` | Reportar si una app funciona, falla o está caída |
  | `work:write` | Publicar tareas y aprobaciones en el inicio de cada persona (sección 7) |
  | `kpis:write` | Publicar las cifras del panel gerencial de una empresa (sección 8) |
  | `delegations:read` | Leer las suplencias: quién suple a quién y entre qué fechas (sección 9). Puede ir en la misma integración que `work:write`. |

- **App del catálogo** y **URL base de la app**: solo con `work:write`, y obligatorias con él (sección 7).
- **Empresa de las cifras**: solo con `kpis:write`, y obligatoria con él. El token solo puede reemplazar las cifras de esa empresa (sección 8).
- **IP permitidas** (opcional): direcciones (`10.0.0.5`) o rangos (`192.168.1.0/24`) desde las que se acepta el token. Si la lista está vacía, se acepta desde cualquier IP. Se recomienda limitarla a la IP del servidor que hace las llamadas.

Para crear o rotar un token, dar `work:write`, `kpis:write` o `delegations:read`, o cambiar la app del catálogo, la URL base o la empresa de las cifras de un sistema, el portal pide confirmar de nuevo la sesión con Microsoft si la última confirmación tiene más de 10 minutos (igual que al crear una empresa). La cuenta de emergencia no puede hacer ninguna de esas cosas.

El token empieza por `ryr_` y **se muestra una sola vez**, al crearlo. Guárdelo en el gestor de secretos del sistema que lo va a usar; el portal solo conserva una huella del token y no puede volver a mostrarlo.

- **Rotar:** genera un token nuevo y el anterior deja de funcionar de inmediato. Úselo si el token se pudo haber filtrado o si se perdió.
- **Revocar:** el token deja de funcionar para siempre. El sistema queda en la lista como «Revocado». Si tenía `work:write`, sus tareas y aprobaciones se borran del portal; si tenía `kpis:write`, también las cifras gerenciales que publicó.

> Nunca escriba el token en el código fuente, en un ticket ni en un chat. Si ocurre, rótelo.

### Cómo enviarlo

En cada llamada, envíe el token en el encabezado `Authorization`:

```http
Authorization: Bearer <token>
```

En los ejemplos de esta guía, `$TOKEN` es su token:

```bash
export TOKEN='ryr_...'
```

---

## 2. Leer el catálogo

`GET /api/v1/apps` — permiso `catalog:read`.

Devuelve las aplicaciones del portal, en el orden en que se ven en la pantalla principal. Las apps **ocultas** no aparecen. Nunca incluye usuarios ni reglas de acceso.

```bash
curl -s https://apps.segurexlatam.net/api/v1/apps \
  -H "Authorization: Bearer $TOKEN"
```

Respuesta (`200`):

```json
{
  "data": [
    {
      "slug": "cartera",
      "name": "Visualizador de cartera",
      "type": "web",
      "url": "https://cartera.segurex.com.co",
      "category": { "slug": "tesoreria", "name": "Tesorería" },
      "all_companies": false,
      "companies": [ { "slug": "segurex", "name": "Segurex" } ],
      "hosting": "vercel",
      "login_type": "microsoft",
      "status": {
        "current": "failing",
        "maintenance": null,
        "reported": {
          "status": "down",
          "message": "Estamos revisando",
          "reported_at": "2026-10-06T09:35:00-05:00"
        }
      },
      "updated_at": "2026-10-06T09:35:00-05:00"
    }
  ]
}
```

| Campo | Descripción |
|---|---|
| `slug` | Identificador fijo de la app. No cambia aunque cambie el nombre o la URL. Es el que se usa para reportar el estado. |
| `type` | `web` (se abre en el navegador) o `local` (instalada en el equipo; `url` es `null`). |
| `all_companies` | `true` si la app está disponible para todas las empresas activas; `companies` las lista. |
| `hosting` | `godaddy`, `vercel`, `local` u `other`. |
| `login_type` | `microsoft`, `own` (inicio de sesión propio) o `local`. |
| `status.current` | Lo que ve la gente en la tarjeta: `active`, `maintenance` o `failing` («Con fallas»). |
| `status.maintenance` | Mensaje y fecha estimada de regreso, si TI puso la app en mantenimiento. |
| `status.reported` | Último estado reportado por un sistema externo, mientras siga vigente (ver 3.3); si no, `null`. |
| `updated_at` | Última modificación de la app, incluidos los cambios de estado reportados. |

### Solo lo que cambió

Agregue `updated_since` con una fecha ISO 8601 para traer solo las apps modificadas desde ese momento (incluido):

```bash
curl -s "https://apps.segurexlatam.net/api/v1/apps?updated_since=2026-10-06T08:00:00-05:00" \
  -H "Authorization: Bearer $TOKEN"
```

Codifique el signo `+` como `%2B` si su zona horaria lo usa, o envíe la hora en UTC con `Z` (`2026-10-06T13:00:00Z`).

Una app que se oculta o se borra simplemente deja de aparecer. Si su sistema guarda una copia del catálogo, haga además una lectura completa (sin `updated_since`) de vez en cuando, por ejemplo una vez al día.

---

## 3. Reportar el estado de una app

`PUT /api/v1/apps/{slug}/status` — permiso `status:write`.

```bash
curl -s -X PUT https://apps.segurexlatam.net/api/v1/apps/cartera/status \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"status": "down", "message": "Estamos revisando", "source": "uptime-kuma", "reference": "INC-1042"}'
```

| Campo | Obligatorio | Descripción |
|---|---|---|
| `status` | Sí | `operational` (funciona), `degraded` (funciona con problemas) o `down` (caída). |
| `message` | No | Texto para las personas, máximo 140 caracteres. Si no se envía, la tarjeta dice «Estamos revisando». |
| `source` | No | Qué sistema o regla generó el reporte, máximo 100 caracteres. |
| `reference` | No | Identificador del incidente en su sistema, máximo 100 caracteres. |

Respuesta (`200`):

```json
{
  "data": {
    "slug": "cartera",
    "changed": true,
    "status": {
      "current": "failing",
      "maintenance": null,
      "reported": { "status": "down", "message": "Estamos revisando", "reported_at": "2026-10-06T10:00:00-05:00" }
    }
  }
}
```

### 3.1 Qué ve la gente

- `degraded` y `down` ponen la tarjeta en **«Con fallas»**, en rojo, con el mensaje. La app se puede seguir abriendo, porque la falla puede ser parcial.
- `operational` devuelve la tarjeta a normal.
- **El mantenimiento manda.** Si TI puso la app en mantenimiento, el reporte se guarda en el historial pero la tarjeta sigue mostrando el mantenimiento (`current` es `maintenance`). Cuando termina el mantenimiento, se muestra el último reporte si sigue vigente.
- Las apps **ocultas** no aceptan reportes: responden `404`, igual que una app que no existe. Si una app se vuelve a mostrar, los reportes se aceptan de nuevo.

### 3.2 Reportes repetidos

Puede enviar el mismo estado cada vez que su monitor revise la app. Si el estado y el mensaje son iguales al último reporte vigente:

- la respuesta trae `"changed": false`;
- no se crea un registro nuevo en el historial ni en Auditoría;
- se renueva la hora del reporte, para que la falla no venza mientras usted la siga reportando.

Un mensaje distinto, un estado distinto o un reporte después del vencimiento sí cuentan como cambio.

### 3.3 Vencimiento

Si una app está «Con fallas» y no llega un reporte nuevo en **2 horas**, la tarjeta vuelve a verse normal sola, para que nunca quede en rojo por un sistema que dejó de reportar. El tiempo se cambia en **Administración → Configuración → Estados reportados por la API** (1, 2 o 4 horas).

Recomendación: mientras la app falle, repita el reporte al menos cada 30 minutos; cuando se recupere, envíe `operational`.

### 3.4 Historial y auditoría

Cada cambio queda guardado con la app, el estado, el mensaje, `source`, `reference`, el sistema que lo reportó y la fecha. Se ve en:

- **Administración → Aplicaciones →** la app **→ Estado reportado** (últimos reportes);
- **Administración → Integraciones →** el sistema **→ Últimos cambios que hizo**;
- **Administración → Auditoría**, tipo **API**, con el nombre del sistema.

En **Estado reportado** un administrador también puede limpiar a mano un estado reportado.

---

## 4. Errores

Todas las respuestas de error son JSON, aunque la llamada no envíe `Accept: application/json`:

```json
{ "message": "Unauthenticated." }
```

Algunos errores traen además un campo `code`, un identificador fijo en inglés para que su sistema decida sin leer `message` (el texto de `message` puede cambiar). Hoy solo existe uno:

| `code` | Código HTTP | Qué hacer |
|---|---|---|
| `cursor_expired` | `410` | El cursor de `GET /delegations/changes` es anterior a una purga. Borre su copia y recargue desde `after=0` (sección 9). |

```json
{ "message": "The cursor is older than a purge. Delete the copy and reload from after=0.", "code": "cursor_expired" }
```

| Código | Cuándo |
|---|---|
| `401` | Falta el token, no existe, fue revocado o fue reemplazado al rotarlo. |
| `403` | El token no tiene el permiso del endpoint, la llamada viene de una IP que no está en su lista, o un token con `kpis:write` no tiene empresa. |
| `404` | No existe una app con ese `slug`, el `external_id` tiene caracteres no permitidos, o la dirección no existe. |
| `410` | `"code": "cursor_expired"`: el cursor de `GET /delegations/changes` es anterior a una purga (sección 9). |
| `413` | El cuerpo de un `PUT /work-items/...` pasa de 8 KB, o el de un `PUT /kpis` pasa de 16 KB. |
| `422` | Datos inválidos. `errors` dice qué campo (o parámetro de la dirección) falló, por ejemplo `{"message": "...", "errors": {"status": ["..."]}}`. |
| `429` | Demasiadas llamadas (ver Límites). Espere los segundos que indica el encabezado `Retry-After`. |
| `5xx` | Error del portal. Reintente más tarde, con espera creciente. |

---

## 5. Límites

- **120 llamadas por minuto por token.** Cada respuesta trae los encabezados `X-RateLimit-Limit` y `X-RateLimit-Remaining`.
- Las llamadas sin un token válido se limitan a 30 por minuto por IP.
- El catálogo se devuelve completo en una sola respuesta (no hay paginación).

---

## 6. Preguntas frecuentes

**¿El token sirve para entrar al portal?** No. Solo sirve para la API, y solo para lo que permiten sus permisos.

**¿Puedo usar un token para varios sistemas?** Es mejor uno por sistema: así Auditoría muestra quién hizo cada cambio y puede revocar uno sin afectar a los demás.

**¿Qué pasa si el token se filtra?** Rótelo en Integraciones. El token anterior deja de funcionar de inmediato; ponga el nuevo en su sistema.

**¿Cómo pruebo sin afectar a las personas?** Envíe `operational` a una app que esté normal: no cambia lo que se ve. Las apps ocultas no sirven para probar, porque responden `404`.

---

## 7. Tareas y aprobaciones

La app de tareas y aprobaciones envía al portal una copia de cada elemento. El acuerdo completo (campos, reglas de `version`, enlaces, límites, ejemplos) está en [`contrato-tareas-aprobaciones.md`](contrato-tareas-aprobaciones.md). Esta sección resume lo que el portal ya recibe.

| Endpoint | Permiso | Qué hace |
|---|---|---|
| `PUT /api/v1/work-items/{external_id}` | `work:write` | Crea o actualiza un elemento. `201` con `created`; `200` con `updated`, `unchanged` o `ignored_stale` (contrato §3.2 y §3.3). |
| `DELETE /api/v1/work-items/{external_id}` | `work:write` | Borra un elemento. Siempre `204`, exista o no. El portal recuerda su `version` 30 días (contrato §3.4). |

Antes de usarlos, la integración necesita en **Administración → Integraciones**:

- el permiso `work:write`;
- la **app del catálogo** de la app de tareas: los enlaces `url` solo pueden ir a `https` en el mismo host (y puerto) de la dirección de esa app. Un `:443` escrito equivale a no escribir puerto; cualquier otro puerto tiene que coincidir exactamente;
- la **URL base de la app** (`https`, sin usuario, sin `?` ni `#`).

Reglas que el portal ya aplica:

- Un `external_id` fuera de `^[A-Za-z0-9][A-Za-z0-9._:-]{0,189}$` responde `404`.
- Un cuerpo de más de 8 KB responde `413`. Los campos que no están en el contrato se ignoran.
- `title` es una sola línea de texto: responde `422` con caracteres de control, separadores de línea o párrafo de Unicode, marcas y controles de dirección del texto (U+200E, U+200F, U+061C, U+202A a U+202E, U+2066 a U+2069), el espacio de ancho cero (U+200B) o la marca de orden de bytes (U+FEFF). Los espacios al principio y al final se quitan.
- `due_at` se guarda como el mismo instante, venga en la zona que venga (`Z`, `+02:00`, `-05:00`). Debe estar entre el 2000-01-01 y el 2037-12-31 (UTC), contando la zona; fuera de ese rango responde `422`.
- La persona se identifica solo por `assignee.tenant_id` y `assignee.oid`. El inquilino debe ser el de una empresa del portal. La persona no tiene que haber entrado al portal.
- Cada persona tiene como máximo 500 elementos pendientes por integración.
- Con una `version` mayor, un `PUT` puede cambiar el `assignee`: el elemento pasa del portal de una persona al de la otra y cuenta en los 500 pendientes de la nueva. Con la misma `version`, otro `assignee` responde `422` y pide subir la versión. `kind` nunca cambia: otro `kind` responde `422` con cualquier `version` (contrato §3.3).
- Cada integración ve y cambia solo sus propios `external_id`, que distinguen mayúsculas de minúsculas (`TAREA-1` y `tarea-1` son dos elementos).
- Si la integración pierde `work:write` o su app del catálogo, sus elementos dejan de verse (no se borran) hasta que recupere las dos cosas.
- Cada noche (3:00, hora de Bogotá) se borran los rastros de borrado y los elementos hechos o cancelados de más de 30 días.
- Los `PUT` y `DELETE` no crean una entrada en Auditoría: quedan en el «Último uso» de la integración. Los cambios de la app del catálogo y de la URL base sí quedan en Auditoría.

«Completar» (contrato §6) ya existe en el servidor: el portal firma con el **secreto de firma** de la integración (`ryrsig_…`, se genera en **Integraciones** y se muestra una sola vez) y llama a `POST {URL base}/api/portal/v1/tasks/{external_id}/complete`. Solo llama si la URL base es `https` en el mismo host (y puerto) que la app del catálogo. Cada intento queda en Auditoría (`work_item.completed` o `work_item.complete_failed`). El inicio lo ofrece en **Mi día › Tareas pendientes**: el botón **Completar** aparece solo en las tareas que la app marcó con `completable_from_portal: true` y cuya integración cumple esas condiciones; pide confirmar y, al volver, muestra el mensaje del portal en el mismo bloque. Las aprobaciones solo tienen **Ver aprobación**.

---

## 8. Panel gerencial

El robot nocturno de SAP publica las cifras clave del mes de **una** empresa: ventas contra la meta, cartera vencida, pedidos y pedidos atrasados, días de inventario. El portal las muestra en el bloque «Panel gerencial» del inicio, solo a las personas con el rol Gerencia de esa misma empresa (`docs/manual-administracion.md` §12).

| Endpoint | Permiso | Qué hace |
|---|---|---|
| `PUT /api/v1/kpis` | `kpis:write` | Reemplaza todas las cifras de la empresa del token. `200`. |

Antes de usarlo, la integración necesita en **Administración → Integraciones** el permiso `kpis:write` y la **empresa de las cifras**. La empresa sale **solo del token**: si el cuerpo trae `company_id`, `company` o cualquier otro campo que no está abajo, se ignora. Para publicar las cifras de dos empresas hacen falta dos tokens.

### 8.1 Cuerpo

```json
{
  "period_label": "Octubre",
  "as_of": "2026-11-04T23:59:00-05:00",
  "source_label": "SAP Business One",
  "items": [
    { "key": "ventas", "label": "Ventas del mes", "value": 1250000000, "unit": "COP", "goal": 1500000000, "note": "Sin IVA" },
    { "key": "cartera-vencida", "label": "Cartera vencida", "value": 12.5, "unit": "%" },
    { "key": "pedidos", "label": "Pedidos", "value": 340 },
    { "key": "pedidos-atrasados", "label": "Pedidos atrasados", "value": 18 }
  ]
}
```

| Campo | Obligatorio | Reglas |
|---|---|---|
| `period_label` | Sí | Texto de una línea, hasta 40 caracteres. Por ejemplo «Octubre». |
| `as_of` | Sí | Fecha y hora ISO 8601 **con zona** (`Z`, `-05:00`…), segundos opcionales: el cierre de las cifras («al cierre de ayer»). Se guarda como el mismo instante. Debe estar entre el 2000-01-01 y un día después de la hora actual del portal; fuera de ese rango responde `422`. |
| `source_label` | Sí | Texto de una línea, hasta 80 caracteres. Por ejemplo «SAP Business One». |
| `items` | Sí | Lista de 1 a 8 cifras, en el orden en que se muestran. |
| `items[].key` | Sí | Identificador en minúsculas, hasta 40 caracteres: letras, números y un solo `-` o `_` entre ellos (`cartera-vencida`). No se puede repetir en la misma llamada. |
| `items[].label` | Sí | Texto de una línea, hasta 60 caracteres. |
| `items[].value` | Sí | Número JSON (no texto ni `true`/`false`), entre -10^15 y 10^15. Se guardan 4 decimales. |
| `items[].unit` | No | Texto de una línea, hasta 16 caracteres (`COP`, `%`, `días`). |
| `items[].goal` | No | La meta, con las mismas reglas de `value`. Con meta, el inicio puede dibujar un medidor. |
| `items[].note` | No | Texto de una línea, hasta 120 caracteres. |

«Texto de una línea» no admite caracteres de control, separadores de línea o párrafo de Unicode, marcas ni controles de dirección del texto, el espacio de ancho cero ni la marca de orden de bytes (las mismas reglas del `title` de la sección 7). Los espacios al principio y al final se quitan.

El cuerpo admite hasta **16 KB**. Envíelo en UTF-8 sin escapar los acentos: `é` ocupa 6 bytes y «é» solo 2. En Python, `json.dumps(cuerpo, ensure_ascii=False).encode("utf-8")`; con `requests`, pase `data=` con ese texto y el encabezado `Content-Type: application/json; charset=utf-8` en lugar de `json=`, que escapa los acentos.

### 8.2 Respuesta

```json
{ "data": { "items": 4, "as_of": "2026-11-04T23:59:00-05:00" } }
```

La respuesta solo cuenta las cifras: nunca las repite. Los mensajes de error de `422` dicen qué campo falló, sin repetir el valor enviado.

### 8.3 Reglas que el portal aplica

- **Reemplazo completo y atómico.** Cada `PUT` reemplaza todo el juego de cifras de la empresa: una cifra que no viene en la llamada desaparece. Quien mira el inicio ve el juego anterior o el nuevo, nunca una mezcla. Si la llamada falla (`4xx` o `5xx`), las cifras anteriores siguen como estaban.
- **Solo el juego vigente.** El portal no guarda historial: para el mes anterior, consulte SAP.
- **Una llamada por noche basta.** Reintentar la misma llamada no hace daño: deja el mismo resultado.
- **Auditoría.** Cada `PUT` aceptado deja en Auditoría › API «Publicó las cifras del panel gerencial de la empresa …» con el número de cifras («Cifras»), nunca con los valores.
- **Revocar o cambiar el token durante una llamada.** Si el token se revoca, pierde `kpis:write` o cambia de empresa mientras un `PUT` está en curso, ese `PUT` responde `403` y no escribe nada. El portal no escribe los valores en sus registros.
- **Revocar** el token borra las cifras que publicó. Quitar `kpis:write` o cambiar la empresa del token no las borra: siguen siendo las cifras de esa empresa hasta que otra llamada las reemplace.

### 8.4 Ejemplo

```bash
curl -s -X PUT "https://apps.segurexlatam.net/api/v1/kpis" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  --data @cifras.json
```

---

## 9. Suplencias

Las apps leen quién suple a quién y entre qué fechas. El acuerdo completo (recurso, reglas de uso, ejemplos, pruebas desde staging) está en [`contrato-suplencias.md`](contrato-suplencias.md). Esta sección resume lo que el portal ya responde. La API **solo lee**: las suplencias se crean, editan y revocan en una pantalla del portal.

| Endpoint | Permiso | Qué hace |
|---|---|---|
| `GET /api/v1/delegations/active` | `delegations:read` | Las suplencias vigentes en un momento para una cuenta, como titular o como suplente (contrato §6). `200` con `{"items": [...]}`; si no hay ninguna, `"items": []`, nunca `404`. |
| `GET /api/v1/delegations/changes` | `delegations:read` | Los cambios desde un cursor, para la copia de la app (contrato §7). `200` con `items`, `next_cursor` y `has_more`. |

Antes de usarlos, la integración necesita el permiso `delegations:read` en **Administración → Integraciones** (sección 1). Puede ir en la misma integración que `work:write`.

### 9.1 `active`

```bash
curl -s "https://apps.segurexlatam.net/api/v1/delegations/active?tenant_id=6f1c2a9e-0000-4000-8000-000000000001&oid=5c2e8d14-0000-4000-8000-000000000003&as=substitute&at=2026-12-22T09:30:00-05:00" \
  -H "Authorization: Bearer $TOKEN"
```

| Parámetro | Obligatorio | Reglas |
|---|---|---|
| `tenant_id`, `oid` | Sí | La cuenta que se consulta: dos GUID. Mayúsculas o minúsculas dan lo mismo. |
| `as` | Sí | `principal` (quién suple a esta cuenta) o `substitute` (a quién suple esta cuenta). |
| `at` | No | ISO 8601 **con zona** (`Z`, `-05:00`…), segundos opcionales. Por defecto, ahora. Codifique el `+` como `%2B`. Sin zona responde `422`. |

- Vigente quiere decir `status: active` y `starts_at ≤ at < ends_at`: vale desde `starts_at` y deja de valer justo en `ends_at`.
- Solo suplencias directas: si C suple a B y B suple a A, la consulta de C no trae la de A.
- Van en orden de `seq`.

### 9.2 `changes`

```bash
curl -s "https://apps.segurexlatam.net/api/v1/delegations/changes?after=0&limit=500" \
  -H "Authorization: Bearer $TOKEN"
```

| Parámetro | Obligatorio | Reglas |
|---|---|---|
| `after` | Sí | El último `next_cursor` guardado; `0` para la primera carga. Un entero de 0 en adelante. |
| `limit` | No | Filas por página, de 1 a 500. Por defecto 100. Fuera de ese rango responde `422`. |

- Trae las suplencias cuyo `seq` es mayor que `after`, en orden de `seq`, cada una en su estado actual. Pida de nuevo con `after=<next_cursor>` mientras `has_more` sea `true`.
- Sin cambios nuevos responde `"items": []`, `next_cursor` igual al `after` enviado y `has_more: false`.
- `seq` puede tener huecos. Nunca se borra una fila: una revocación sale en el feed con `status: revoked`, `revoked_at` y `revoked_via` (`portal`, o `directory_sync` si la sincronización del directorio dio de baja una de las dos cuentas; entonces `revoked_by` es `null`).
- El portal asigna cada `seq` dentro de la misma transacción que el cambio, así que un `seq` menor nunca aparece después de uno mayor.
- Un cursor anterior a una purga responde `410` con `"code": "cursor_expired"` (sección 4); `after=0` siempre funciona. En esta versión el portal no purga filas.

### 9.3 El recurso

Cada elemento de `items` tiene exactamente los campos del contrato §5: `id` (`dlg_…`), `principal` y `substitute` (`{tenant_id, oid}`), `starts_at`, `ends_at`, `status` (`active` o `revoked`), `created_by`, `created_at`, `revoked_by`, `revoked_at`, `revoked_via` y `seq`. No hay motivo de la ausencia.

Las fechas se guardan en UTC y se responden en hora de Bogotá con su zona (`2026-12-20T00:00:00-05:00`). Compare **instantes**, nunca textos.

Las dos llamadas solo leen: repetirlas siempre es seguro y no crean una entrada en Auditoría (quedan en el «Último uso» de la integración). Cuentan en el límite de la sección 5.
