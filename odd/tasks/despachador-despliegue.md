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
- [x] D4. Hallazgos de la revisión del PR #127 (seis), con prueba cada uno (RED y luego GREEN). Ruta: directa. Commit `4162473`.
  - R1. La trampa EXIT de `deploy.sh` corre `artisan up` primero y en silencio, y sus líneas de log no pueden fallar. El despachador ignora SIGPIPE y SIGHUP en `desplegar` y `revertir`, y `deploy.sh` escribe solo en `storage/logs/deploy.log`; su salida se imprime desde ese log al terminar.
  - R2. `desplegar` imprime el archivo `previous` después de `deploy.sh` (no la HEAD de antes); `estado` muestra `previous` y `deployed`.
  - R3. Migraciones sin detección de renombres: `previsualizar` lista las agregadas con `--no-renames`; `revertir` se niega ante cualquier migración agregada, copiada, renombrada, cambiada o borrada (`--diff-filter=ACDMR`).
  - R4. El candado guarda el pid del dueño y solo se retoma si ese pid ya no vive (`kill -0`), nunca por edad. Un candado sin pid se retoma después de 5 minutos (el dueño murió entre `mkdir` y escribir el pid). La carrera perdida sale con 75 y un mensaje. No se usa `flock`: Git for Windows no lo trae.
  - R5. `previsualizar` toma el mismo candado (75 si está tomado).
  - R6. `deploy.sh` en modo revert se niega con 65 antes del modo mantenimiento si hay cambios locales en archivos versionados, y nombra solo los archivos.
- [x] D5. Segunda revisión del PR #127 (dos). Ruta: directa.
  - S1. Si `artisan up` falla, `deploy.sh` lo dice (el sitio sigue en mantenimiento), no imprime «Application is back up» y sale distinto de 0 aunque el deploy haya ido bien. Sin borrar `storage/framework/down` a mano.
  - S2. `estado` imprime `deploy running: yes (pid N)` o `no`, leyendo el candado sin tomarlo ni borrarlo.

## Criterios de aceptación

- `ping` imprime `ok`; cualquier otra cosa fuera de la lista, mayúsculas, metacaracteres, tabuladores, saltos de línea o dobles espacios sale con 64 sin ejecutar nada.
- `previsualizar <sha>` cuenta y lista las migraciones que agrega `<sha>` frente a HEAD (un renombre cuenta como agregada), sin migrar ni mover HEAD, bajo el candado; sha desconocido: 65.
- `desplegar <sha>` exige 40 hex, que esté en `origin/main` y sea avance rápido de HEAD (si no, 65); usa `deploy/deploy.sh`; HEAD termina en `<sha>` (si no, 70); candado `storage/despachar.lock` con pid (tomado por un proceso vivo: 75; dueño muerto: se retoma); termina aunque el cliente cuelgue.
- `estado [desde]` imprime HEAD, mantenimiento, `previous`, `deployed` y los errores del log de hoy (o desde `YYYYMMDDHHMMSS` hora de Bogotá) solo como fecha, nivel y clase de excepción.
- `revertir <sha>` vuelve solo a la versión anterior registrada, solo si la actual no tocó migraciones y no hay cambios locales en archivos versionados (si no, 65 con el motivo).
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
- 2026-12-02: revisión del PR #127. RED: las 13 pruebas nuevas o cambiadas fallan por el motivo que cubren (candado sin pid ni comprobación de vida, `previous` impreso antes del deploy, `estado` sin archivos de versión, renombres ocultos, `previsualizar` sin candado, `reset --hard` sobre cambios locales, trampa EXIT cortada por `Broken pipe`, salida de `deploy.sh` sin `deploy.log`). GREEN sobre `4162473`: `bash -n` de ambos scripts sin errores; prueba enfocada 81/81 (366 aserciones); suite completa 3929 pruebas, 3921 pasan, 8 omitidas, 0 fallas; `pint --test` pasa. Sin prueba automática: la carrera perdida al retomar un candado viejo (no se puede forzar de forma determinista) y SIGHUP.
- 2026-12-02: segunda revisión. RED: las 6 pruebas nuevas o cambiadas fallan (salida 0 y «Application is back up» con `artisan up` fallido; `estado` sin la línea `deploy running`). GREEN: `bash -n` de ambos scripts sin errores; prueba enfocada 85/85 (384 aserciones); `pint --test` pasa. La suite completa no se corrió en esta ronda (solo cambian los dos scripts y su prueba, por indicación del coordinador).
