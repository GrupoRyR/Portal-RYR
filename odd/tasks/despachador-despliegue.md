# Despachador de despliegue por llave restringida

Línea `feat/despachador` (worktree `PORTAL_RYR-worktrees/t5-2-agente`, desde `origin/main` f39be6b). Espejo Engram `odd/despachador-despliegue/tasks`: pendiente (lo crea el coordinador).

## Objetivo

Que el coordinador de la oficina despliegue el Portal solo, con una llave ed25519 sin frase restringida en el servidor a un comando forzado:

```
restrict,command="bash ~/portal-ryr/deploy/despachar.sh" ssh-ed25519 AAAA... portal-ryr-deploy
```

sshd ignora el comando del cliente y corre `deploy/despachar.sh` con el pedido en `$SSH_ORIGINAL_COMMAND`. Modelo: el despachador de Bases SAP en producción, sin sus partes propias.

## Alcance

- `deploy/despachar.sh`: lista cerrada de órdenes `ping`, `previsualizar <sha>`, `desplegar <sha>`, `estado [desde]`, `revertir <sha>`.
- `deploy/deploy.sh`: `DEPLOY_REF=<sha>` (avance rápido a un commit que ya está en `origin/main`) y `DEPLOY_MODE=revert`; archivos de versión `previous` y `deployed` en `storage/app/deploy` solo cuando lo llama el despachador.
- `tests/Feature/Deploy/DispatcherTest.php`: pruebas PHPUnit que corren el script real contra repositorios git temporales con PHP y deploy de mentira.

Fuera de alcance: `pendientes`, `puede-desplegar`, `confirmar`, `estado-cron`, cron y `env-cambios` de Bases SAP; docs/ (los hace el documentador del Portal después del merge); instalar la llave en el servidor.

## Restricciones

- Nunca leer, imprimir ni cargar `.env`. Ninguna orden fija secretos.
- `bash deploy/deploy.sh` sin variables se comporta exactamente como hoy (`git pull --ff-only`, sin archivos de versión).
- Servidor GoDaddy cPanel compartido con CageFS: PATH mínimo, sin pty. El despachador agrega `/usr/local/bin:/usr/bin:/bin` cuando falta `/usr/bin`.
- Códigos de salida como Bases SAP: 64 orden no permitida, 65 rechazada (con el motivo), 70 HEAD no quedó en el sha, 75 reintentar (candado tomado).
- Superficies: `deploy/despachar.sh`, `deploy/deploy.sh`, `tests/Feature/Deploy/DispatcherTest.php`, este documento.
- Commits convencionales sin atribución; sin SSH ni conexiones remotas.

## Tareas

- [x] D1. Pruebas del despachador (RED observado: 68 pruebas, 67 fallan, 1 pasa, la de la corrida manual que fija el comportamiento de hoy). Ruta: directa.
- [x] D2. `deploy/despachar.sh` y modos de `deploy/deploy.sh` (GREEN: 68 pruebas, 306 aserciones). Ruta: directa.
- [x] D3. Verificación (`bash -n`, prueba enfocada, suite completa, Pint) y PR a main. Ruta: directa. Commit de código `e4d9d79`.

## Criterios de aceptación

- `ping` imprime `ok`; cualquier otra cosa fuera de la lista, mayúsculas, metacaracteres, tabuladores, saltos de línea o dobles espacios sale con 64 sin ejecutar nada.
- `previsualizar <sha>` cuenta y lista las migraciones que agrega `<sha>` frente a HEAD, sin migrar ni mover HEAD; sha desconocido: 65.
- `desplegar <sha>` exige 40 hex, que esté en `origin/main` y sea avance rápido de HEAD (si no, 65); usa `deploy/deploy.sh`; HEAD termina en `<sha>` (si no, 70); candado `storage/despachar.lock` (tomado: 75; uno de más de 30 minutos se retoma).
- `estado [desde]` imprime HEAD, mantenimiento y los errores del log de hoy (o desde `YYYYMMDDHHMMSS` hora de Bogotá) solo como fecha, nivel y clase de excepción.
- `revertir <sha>` vuelve solo a la versión anterior registrada y solo si la actual no agregó migraciones (si no, 65 con el motivo).
- `bash deploy/deploy.sh` manual sigue igual.

## Verificación

- `bash -n deploy/despachar.sh && bash -n deploy/deploy.sh`
- `php artisan test --compact tests/Feature/Deploy/DispatcherTest.php` (con `APP_KEY` en el entorno)
- `php artisan test --compact` (suite completa)
- `vendor/bin/pint --test`
- `git diff --stat origin/main...HEAD` solo con las superficies permitidas.

## Progreso

- 2026-12-02: documento creado antes de la primera escritura de código.
- 2026-12-02: RED con `deploy/despachar.sh` ausente (salida 127) y `deploy.sh` sin modos; GREEN tras el despachador y `DEPLOY_REF`/`DEPLOY_MODE=revert` en `deploy.sh`. La prueba de PATH mínimo (CageFS) no se automatiza: en Git for Windows quitar `/usr/bin` deja sin git a la propia prueba.
- 2026-12-02: verificación sobre `e4d9d79`: `bash -n` de ambos scripts sin errores; prueba enfocada 68/68 (306 aserciones); suite completa 3916 pruebas, 3908 pasan, 8 omitidas, 0 fallas; `pint --test` pasa. Nada se probó contra el servidor real (sin SSH).
