# Suplencias

Lado del portal del contrato aprobado `portal-suplencias` 0.1.1: [`docs/contrato-suplencias.md`](../../docs/contrato-suplencias.md). El contrato es la especificación; este documento no lo cambia. Lo que haya que interpretar queda abajo en «Interpretaciones y preguntas».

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

- [ ] S1. **Modelo y escritura.** Ruta: delegada (escritor). Migración `delegations` (id `dlg_` + ULID, titular, suplente, `starts_at`, `ends_at`, `status`, `created_by`, `created_at`, `revoked_at`, `revoked_by`, `revoked_via`, `seq`) y fila contadora `delegation_sequence` (`last_seq`, `purged_through`). Modelo `Delegation`, valor `Account` y servicio `DelegationWriter` (crear, editar, revocar por el portal, revocar por el directorio). Pruebas: `seq` creciente en cada alta, edición y revocación; el bloqueo es la primera consulta de cada transacción y compila a `for update` en MySQL; UTC guardado; revocada no se edita.
- [ ] S2. **Bajas del directorio.** Ruta: delegada (escritor). `DirectorySync` revoca, dentro de la misma transacción del inquilino, las suplencias activas donde la cuenta quitada es titular o suplente, con `revoked_by: null` y `revoked_via: "directory_sync"`. También cuando se quita un inquilino entero porque su empresa se desactivó. Pruebas con Graph falso.
- [ ] S3. **Permiso `delegations:read`.** Ruta: delegada (escritor). En `Integration::ABILITIES`; darlo pide confirmar con Microsoft (10 minutos) como `work:write`; la cuenta de emergencia no puede; convive con `work:write`. Documentación en `docs/api.md` §1 y `docs/manual-administracion.md` §1.3 y §2.7.
- [ ] S4. **Lecturas de la API.** Ruta: delegada (escritor). `GET /api/v1/delegations/active` (§6) y `GET /api/v1/delegations/changes` (§7) con sus parámetros, formas, códigos (`200`, `401`, `403`, `410` con `code: cursor_expired`, `422`), intervalo `[starts_at, ends_at)`, sin cadenas, hora de Bogotá. Documentación en `docs/api.md` (§4 campo `code`, sección nueva de suplencias).
- [ ] S5. **Pantalla del portal** (tramo 2). Crear, editar, revocar y renunciar con las reglas de §2.1 a §2.6.

## Criterios de aceptación (tramo 1)

- Solo un token con `delegations:read`, no revocado y desde una IP permitida lee las suplencias; sin el permiso responde `403`.
- `active` devuelve solo las vigentes en `at` (`status` activo y `starts_at ≤ at < ends_at`) para esa cuenta en ese papel; ninguna da `200` con `items: []`, nunca `404`.
- `changes` devuelve en orden de `seq` las filas con `seq > after`, `limit` de 1 a 500 (por defecto 100), `next_cursor` igual a `after` si no hay cambios y `has_more`.
- `at` sin zona y `limit` fuera de rango responden `422` con `errors`; un cursor anterior a una purga responde `410` con `"code": "cursor_expired"`.
- Cada alta, edición o revocación recibe un `seq` mayor que todos los anteriores, en la misma transacción que la escritura.
- Una baja del directorio revoca las suplencias activas de esa cuenta, con `revoked_by: null` y `revoked_via: "directory_sync"`.
- Dar `delegations:read` pide confirmar con Microsoft; la cuenta de emergencia no puede.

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

## Interpretaciones y preguntas

(Se completa durante la implementación.)

## Progreso

- 2026-12-22: plan creado. Espejo en Engram: `odd/suplencias/tasks`.
