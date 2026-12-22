# Manual de administración — Portal RYR

Este manual explica cómo administrar el Portal RYR: cada pantalla de **Administración**, la cuenta de emergencia, las tareas más frecuentes, la lista de pruebas en celulares y tablets antes de publicar cambios, las cuentas vinculadas de las personas que trabajan en varias empresas (§8), cómo conectar Claude al portal (§10) y las suplencias (§17).

- **Dirección:** https://apps.segurexlatam.net
- **Para instalar o publicar el portal** en el servidor, vea `docs/despliegue.md`.
- **Para conectar otros sistemas por la API**, vea `docs/api.md`.
- **Para pasar una aplicación al portal**, vea `docs/migracion-apps.md`.

---

## 1. Antes de empezar

### 1.1 Cómo entrar a Administración

1. Inicie sesión en el portal con su cuenta de Microsoft.
2. En el inicio, toque su avatar (las iniciales, arriba a la derecha; en el celular también **Perfil** en la barra inferior).
3. Elija **Administración**.

También puede abrir directamente `https://apps.segurexlatam.net/admin`. Cada persona llega a la primera sección que puede usar.

### 1.2 Roles

Los roles no se reparten a mano, salvo el de editor de anuncios:

| Rol | Quién lo recibe | Qué puede hacer |
|---|---|---|
| **Súper administrador** (`super_admin`) | Quien tenga su correo en `PORTAL_SUPER_ADMIN_EMAILS` (archivo `.env` del servidor) y entre con Microsoft. | Todo: empresas, aplicaciones, categorías, anuncios, eventos, mercados, roles, suplencias, auditoría, informe de uso, integraciones y configuración. |
| **Administrador** (`portal_admin`) | Quien esté en el grupo de seguridad `APP-PortalAdmin` de la organización de Segurex, identificado por su ID de objeto (`PORTAL_ADMIN_GROUP_ID`), y haya entrado con esa organización (`PORTAL_ADMIN_TENANT_ID`). Se asigna y se quita solo, en cada inicio de sesión. | Aplicaciones, categorías, anuncios, eventos, mercados, roles (solo editores de anuncios), suplencias, auditoría e informe de uso. No ve Empresas, Integraciones ni Configuración. |
| **Editor de anuncios** (`announcements_editor`) | Se asigna a mano en **Roles**. | Solo **Anuncios**, **Eventos**, **Estado de TI** (§13) y **Mercados** (§16), y solo para su propia empresa. |

Un grupo con el nombre `APP-PortalAdmin` en otra empresa, o en un Team, no da ningún rol. Si `PORTAL_ADMIN_GROUP_ID` o `PORTAL_ADMIN_TENANT_ID` no están configurados, nadie es administrador del portal. Solo hay un grupo de administradores, el de Segurex: las empresas no tienen grupo propio.

La tabla «Qué puede hacer cada rol» de la pantalla **Roles** siempre muestra los permisos reales.

### 1.3 Confirmar con Microsoft

Las acciones que abren el portal a una organización entera o entregan llaves a otros sistemas piden **volver a confirmar con Microsoft**:

- Crear una empresa o seguir su asistente.
- Cambiar el inquilino (organización de Microsoft) de una empresa.
- Crear o rotar un token de Integraciones.
- Dar `work:write` a un sistema o cambiar su app de tareas (app del catálogo o URL base).
- Dar `delegations:read` a un sistema (leer las suplencias, `docs/contrato-suplencias.md` §3). Jhon autoriza cada app que lo recibe.

El portal lo lleva a Microsoft y lo devuelve a la misma pantalla. Microsoft debe haber registrado el inicio de sesión hace menos de 5 minutos: por eso pide la contraseña otra vez. Después de confirmar, la confirmación vale 10 minutos.

Si la confirmación no es de la misma cuenta o llega con una hora antigua, el portal cierra la sesión por seguridad.

Si Microsoft no envía la hora del inicio de sesión (dato `auth_time`), aparece la página **«No pudimos confirmar tu identidad con Microsoft»**. En ese caso no se confirma nada y **no se cierra la sesión**. Quien debe corregirlo es TI: agregar el dato opcional `auth_time` al token de identificación de la app en Microsoft Entra (`docs/despliegue.md`, sección 2.3).

### 1.4 Todo queda en Auditoría

Cada cambio de configuración, cada aplicación abierta, cada inicio de sesión y cada llamada de la API que cambia algo queda registrado en **Auditoría**, con quién, qué, cuándo y desde qué tipo de dispositivo.

---

## 2. Pantallas de Administración

### 2.1 Empresas (solo súper administrador)

Cada empresa del grupo entra con su propia organización de Microsoft (inquilino) y ve el portal con su marca.

**Lista.** Muestra cada empresa con su estado (**Activa** / **Inactiva**) y si es la **Principal** de su inquilino. Una empresa que quedó a medias en el asistente muestra «Paso 2 de 4 · Consentimiento» y el botón **Continuar**.

**Ficha de una empresa** (tocar la empresa en la lista):

- **Datos de la empresa:** nombre, nombre corto (se usa en el ícono del celular) y el interruptor de empresa activa. Una empresa inactiva no deja entrar a sus usuarios; no se borra nada, pero **las suplencias de sus cuentas se revocan** (también al cambiar la organización de Microsoft, que deja la empresa inactiva) en la siguiente sincronización del directorio (03:30) **y no vuelven** al reactivarla (`docs/contrato-suplencias.md` §7.4). Al desactivar, el portal pide confirmar. No puede desactivar la empresa con la que usted inició sesión.
- **Microsoft 365:** el ID de inquilino y si el consentimiento está verificado. **Cambiar la organización de Microsoft** pide confirmar con Microsoft, el nuevo ID de inquilino y escribir el nombre corto como confirmación. Los usuarios del inquilino actual pierden el acceso de inmediato; la empresa queda inactiva y vuelve al asistente (consentimiento y activación).
- **Dominios de correo:** los dominios de la empresa (por ejemplo `segurex.com`). Un dominio solo puede pertenecer a una empresa. Si dos empresas comparten inquilino, el dominio del correo decide a cuál entra cada persona.
- **Lista de todo el personal** y **Buzón remitente** (en la sección Microsoft 365, opcionales): la lista de Exchange en la que están todas las personas de la empresa (por ejemplo `todos@segurex.com`) y el buzón desde el que el portal le envía los anuncios (por ejemplo `segurex.info@segurex.com`). Van los dos o ninguno, y los dos deben ser de uno de los **Dominios de correo** de la empresa (un subdominio no cuenta): así una empresa nunca envía desde ni hacia el dominio de otra. Sin ellos, los anuncios de esa empresa no se envían por correo. El buzón necesita el permiso de envío de Exchange en el inquilino de la empresa (`docs/despliegue.md`, sección 1.13). El cambio queda en Auditoría como los demás campos.
- **Resumen de los lunes** (interruptor debajo de la lista, apagado por defecto): cada lunes por la mañana (hora de Bogotá) el portal envía a la **Lista de todo el personal**, desde el **Buzón remitente** y con Microsoft Graph, un correo con lo de la semana. Necesita los dos datos de arriba; sin ellos, o con la empresa inactiva, no sale nada. El cambio queda en Auditoría («Resumen de los lunes»).
  - **Qué lleva**, solo lo que cualquier persona de la empresa ve en el portal (va a una lista de todo el personal): los anuncios publicados desde el resumen de la semana anterior (si no hubo, desde las 7:00 del lunes anterior), así ninguno sale en dos resúmenes ni se pierde aunque uno salga tarde, y los de lectura obligatoria que siguen vigentes (título, fecha y enlace al anuncio; nunca el texto), las fechas de la semana de lunes a domingo (festivos, con «Puente festivo» si caen lunes o viernes, eventos y fechas de cada año de la empresa), los cumpleaños de la semana (solo de quienes eligieron mostrarlo, con día y mes, nunca el año) y los aniversarios de trabajo (día y años cumplidos, nunca la fecha de ingreso), y el botón «Abrir el portal». Un anuncio o evento dirigido solo a otras empresas no aparece.
  - **Cuándo**: el cron lo intenta cada hora de 7:00 a 12:00 del lunes. La primera vuelta lo envía; las siguientes solo envían a las empresas que aún no tienen el de esa semana (por ejemplo, si encendió el interruptor a las 9:00, sale a las 10:00). Después de la vuelta de las 12:00 ya no sale el de esa semana.
  - **Una vez por semana**: cada empresa lo recibe como máximo una vez por semana. Si la semana no tiene nada que contar, no se envía.
  - **Último resumen**, debajo del interruptor: «Enviado el …», «Sin contenido» (la semana no tenía nada y no se envió), «Enviando…», «Interrumpido: …» (el envío se cortó y no se sabe si salió: revise la lista), «No se pudo enviar (código)» con la misma pista en español de los correos de anuncios (sección 2.4; por ejemplo `ErrorAccessDenied` es el permiso de Exchange del buzón) o «Aún no se ha enviado.».
  - **No hay reenvío manual**: un resumen que falló o se interrumpió no se vuelve a enviar; el siguiente sale el próximo lunes. Corrija la causa (permiso, lista o buzón) antes de ese lunes.
- **Enlaces rápidos:** hasta 8 enlaces `https://` que aparecen en la sección «Microsoft 365» del inicio (por ejemplo SharePoint). Un enlace con el mismo nombre que uno predeterminado (Outlook, Teams, OneDrive) reemplaza su dirección.
- **Marca:** logo claro, logo oscuro (PNG, WebP o SVG de hasta 1 MB), ícono (PNG de exactamente 512 × 512 px) y los tres colores (`#RRGGBB`). Si el color principal no tiene buen contraste con texto blanco, el portal avisa y usa un tono más oscuro para los botones. La **Vista previa** muestra el resultado en claro, oscuro y celular antes de guardar.
- **Logos:** el **Logo oscuro** se ve sobre la franja oscura de la marca (en Segurex, el logo blanco). El **Logo claro** se ve sobre una pastilla blanca. Si el archivo falta, el portal escribe el nombre de la empresa en su lugar.
- **Colores del manual de marca:** si la empresa tiene los colores del manual, la ficha muestra la caja **Colores del manual de marca** con el color del botón, el texto de marca y el texto largo. Esos colores mandan sobre los calculados del principal. Si quiere que el portal los calcule otra vez a partir del principal, marque **Quitar colores del manual** y guarde. Si cambia el principal sin quitarlos, el portal lo avisa.
- El **ícono** también es el ícono del portal instalado en celulares y computadores de esa empresa (vea la sección 5). Si no hay ícono, se usa el ícono neutro del portal.

Pulse **Guardar cambios**. Cada cambio llega a Auditoría.

**Asistente de nueva empresa** (botón **Nueva empresa**, pide confirmar con Microsoft):

1. **Datos de la empresa:** nombre, nombre corto, identificador (va en las direcciones del portal y no se puede cambiar después), ID de inquilino (Microsoft Entra › Información general › ID de inquilino), dominios y colores. Si el inquilino ya lo usa otra empresa, elija si esta es la **principal** de ese inquilino (solo puede haber una). Pulse **Guardar y continuar**. La empresa queda inactiva: nadie de esa organización puede entrar todavía.
2. **Consentimiento:** copie el **Enlace de consentimiento** y envíelo a un administrador de Microsoft 365 de esa empresa. El portal comprueba cada minuto (o pulse **Comprobar ahora**). Si aparece «No se pudo comprobar», revise que el secreto de la app de Microsoft esté vigente en el servidor. Puede pulsar **Terminar más tarde** y volver con **Continuar** desde la lista.
3. **Grupos:** el administrador de esa empresa crea un grupo de **seguridad** `APP-<App>` por cada aplicación que use la empresa (por ejemplo `APP-Cartera`), con el script `docs/scripts/crear-grupos-app.ps1` (vea `docs/despliegue.md`, sección 1.10). No se crea un grupo de administradores por empresa: los administradores del portal vienen solo del grupo de Segurex.
4. **Activar:** **Activar empresa** solo se habilita con el consentimiento verificado. Desde ese momento todos los usuarios de esa organización pueden entrar. El portal avisa por correo a los administradores.

### 2.2 Aplicaciones

Lo que cada persona ve en su portal sale de aquí.

**Lista.** Arriba, los totales: **Publicadas**, **Con fallas**, **En mantenimiento** y **Entran con Microsoft**. Debajo, la lista con filtros por nombre, empresa, estado y categoría. **Editar** abre la ficha.

**Ficha de una aplicación** (**Editar**, o **Nueva aplicación**):

- **General:** nombre, identificador (minúsculas y guiones; no se puede cambiar después porque lo usan la API y el botón de Soporte TI), descripción corta (hasta 120 caracteres, se ve debajo del nombre en el inicio), categoría y **Empresas** a las que aplica. **Todas las empresas activas** incluye también las empresas que se agreguen después.
- **Cómo se abre:**
  - **Web:** dirección `https://` en un dominio permitido (vea Configuración), alojamiento, tipo de inicio de sesión (Microsoft / Propio) y **Abrir en** pestaña nueva o misma pestaña.
  - **Instalada en el equipo:** instrucciones (un paso por línea) y, opcional, una dirección de descarga. La tarjeta abre una ficha con esas instrucciones.
- **Quién la ve** (aparece después de crear la aplicación). Basta con cumplir **una** regla:
  - **+ Grupo de Microsoft:** el nombre del grupo tal como está en Microsoft 365 (por ejemplo `APP-Cartera`). Solo cuentan los **grupos de seguridad**: los grupos de Microsoft 365 y los de Teams no dan acceso. El portal sugiere solo los grupos `APP-…` de seguridad que ya tienen personas de esa empresa. Si una regla apunta a un grupo que es de Microsoft 365, la lista la marca con «Este grupo es de Microsoft 365 y no da acceso: debe ser un grupo de seguridad».
  - **+ Usuario:** una persona concreta. Escriba al menos 2 letras del nombre o del correo. Solo aparecen las personas de la empresa elegida que ya entraron al portal alguna vez: la búsqueda se hace en el portal, no en el directorio de Microsoft, y no muestra la cuenta de emergencia. Si nadie coincide, el portal dice: «Nadie con ese nombre ha entrado al portal en esta empresa. Solo aparecen las personas que ya iniciaron sesión al menos una vez.» Para dar acceso a alguien que aún no entra, use **+ Grupo de Microsoft** o pídale que entre una vez.
  - **+ Toda la empresa:** todas las personas de la empresa elegida.
  - Una regla para una empresa a la que la app no está asignada se marca «esta regla no aplica».
  - La aplicación también debe validar el acceso por su cuenta: el portal solo decide qué tarjetas se ven.
- **Estado que pone TI:**
  - **Activa:** normal.
  - **En mantenimiento:** la tarjeta se ve pero no abre; muestra el mensaje para las personas y, opcional, cuándo vuelve a estar disponible. El mantenimiento manda sobre lo que reporten otros sistemas.
  - **Oculta:** nadie la ve en el inicio. Sus registros de uso se conservan.
- **Estado reportado:** lo que reporta un sistema externo por la API (vea Integraciones), con los últimos reportes. Si un sistema deja de reportar una falla, la tarjeta vuelve a verse normal después del tiempo fijado en Configuración. **Limpiar estado** la vuelve normal de inmediato.
- **Ícono:** SVG, PNG o WebP de hasta 512 KB, con variante para modo oscuro, y un color de acento para la tarjeta sin ícono.

Pulse **Crear aplicación** o **Guardar cambios**. Las aplicaciones no se borran: se ocultan.

### 2.3 Categorías

Ordenan las tarjetas del inicio.

- Suba o baje una categoría con las flechas (**Subir** / **Bajar**); el inicio sigue ese orden.
- Con el botón del lápiz (**Renombrar**) cambie el nombre y pulse **Guardar**. El identificador no cambia.
- **Nueva categoría** + **Agregar** la pone al final.
- Las categorías vacías no se muestran a nadie (tampoco las que una persona no tiene). En la lista quedan agrupadas: **Mostrar** / **Ocultar vacías**.
- **Borrar** (papelera) solo funciona con una categoría vacía. Si tiene aplicaciones (incluso ocultas), muévalas antes a otra.

### 2.4 Anuncios

Se muestran en el inicio entre su fecha de inicio y de fin: en el computador, en una tarjeta lateral (hasta 3); en celular y tablet, en una franja con el más importante. **Ver todos** lleva a la página de anuncios.

**Lista.** Pestañas **Todos**, **Publicados**, **Programados**, **Vencidos** y **Retirados**, y filtro por empresa (solo administradores).

**Nuevo anuncio / editar:**

- **Contenido:** título, texto (solo texto, hasta 280 caracteres; los saltos de línea se respetan) e imagen opcional (PNG, JPG o WebP de hasta 2 MB; se recorta a 16:9).
- **Publicación:** **Para quién** (todas las empresas o algunas), **Desde** y **Hasta** (sin fecha de fin, se muestra hasta que lo retire) y **Fijar arriba** (se muestra primero y destacado con el color de la empresa).
- **Lectura obligatoria:** cada persona que ve el anuncio debe pulsar **Confirmar lectura** (en el inicio y en la página de anuncios); después ve «Leído el …». Quien tiene cuentas vinculadas confirma una sola vez, con cualquiera de ellas. Se puede marcar al crear o al editar, y el cambio queda en Auditoría.
- **Vista previa:** cómo se verá en escritorio y en celular.
- **Retirar** lo quita del inicio sin borrarlo; **Volver a publicar** lo devuelve.
- **Eliminar** lo borra para siempre, junto con sus lecturas confirmadas, recordatorios, correos a las listas, avisos al celular y su imagen. El portal pide confirmar antes («¿Eliminar este anuncio? Se borra para siempre…») y no se puede deshacer: para solo ocultarlo, use **Retirar**. Queda una línea en Auditoría con quién lo eliminó y el título («Eliminó el anuncio «…»»). Un correo o aviso que ya salió no se puede recoger.

Un editor de anuncios solo publica, retira y elimina anuncios de su propia empresa.

**Quién lo leyó.** Al editar un anuncio con lectura obligatoria aparece la tarjeta **Lectura**, debajo del formulario: «X de Y personas lo leyeron» y, en **Personas que faltan**, las personas que no lo han confirmado, con el nombre y sus empresas (hasta 200, en orden alfabético; si faltan más, «Y N más»). Solo la ve quien puede editar ese anuncio. Las cifras se cuentan al abrir la página y se actualizan cada minuto o al recargarla.

- **Se cuenta por persona.** Quien tiene cuentas vinculadas en dos empresas es una sola persona: confirma una vez, con cualquiera de sus cuentas, y en todas ve «Leído el …» con la fecha de la primera confirmación. Una cuenta sin vincular es una persona aparte, aunque tenga el mismo nombre que otra. Si se desvinculan las cuentas, cada una vuelve a contar sola y solo queda leída la que confirmó.
- **Ver el anuncio sigue siendo por cuenta.** Un anuncio solo para Segurex no se muestra en la cuenta de Derivados de la misma persona. En **Personas que faltan** solo aparecen las empresas del anuncio: el editor no ve en qué otras empresas tiene cuenta esa persona.
- **Y** cuenta a las personas con cuentas en las empresas activas del anuncio que ya entraron al portal (las cuentas se crean al iniciar sesión), sin cuentas de emergencia ni invitados. Quien aún no ha entrado nunca al portal no aparece.
- Una cuenta de la que todavía no se sabe si es invitada (no ha vuelto a iniciar sesión desde que el portal lo guarda) **sí se cuenta**: es mejor que sobre una cuenta pendiente que dejar por fuera a alguien que debía leerlo. En su siguiente inicio de sesión queda clara.
- Se cuenta según la empresa actual de cada cuenta: si una cuenta pasa a otra empresa, sale de X y de Y de los anuncios de la empresa anterior (su lectura se guarda y vuelve a contar si regresa); en un anuncio para todas las empresas sigue contando. Una persona que confirmó con una cuenta vinculada cuenta como leída aunque esa cuenta ya no esté entre las empresas del anuncio, porque en sus otras cuentas también ve «Leído».
- Si alguien pulsa **Confirmar lectura** en una página vieja de un anuncio que ya no la pide (retirado, vencido o ya no obligatorio), el portal lo devuelve con el aviso «Este anuncio ya no pide confirmación.» y no guarda nada.

**Correo a las listas de cada empresa.** La casilla **Enviar también por correo a la lista de cada empresa** (en **Publicación**) aparece cuando al menos una empresa del anuncio tiene **Lista de todo el personal** y **Buzón remitente** (Empresas, sección 2.1) y está activa. **En un anuncio nuevo viene marcada**: el anuncio sale por correo a todos salvo que la desmarque. Debajo dice qué listas lo reciben («Lo reciben: Derivados (todos@derivadoscol.com) y Segurex (todos@segurex.com).»). La cambia quien puede editar el anuncio: un editor de anuncios solo llega a la lista de su empresa. El cambio queda en Auditoría.

- **Empresas sin lista.** Si una empresa activa del anuncio no tiene **Lista de todo el personal** y **Buzón remitente** de sus dominios, el editor lo dice en un aviso: «Derivados no tiene lista de correo configurada; el anuncio no se enviará por correo a esa empresa. Revisa la lista de todo el personal y el buzón remitente en Admin › Empresas.». Si las dos direcciones están, pero una no es de los dominios de la empresa, dice «Derivados tiene la lista de correo o el buzón remitente fuera de sus dominios; …». Si guarda así, Auditoría lo anota («No envió por correo, por falta de lista, el anuncio …», con las empresas), al crear el anuncio, al cambiar sus empresas o al marcar la casilla. Las demás empresas sí lo reciben.
- **Borradores del asistente.** Un anuncio que se publica desde un borrador del asistente se guarda **sin** correo a las listas. Para enviarlo, ábralo en Administración y guárdelo con la casilla marcada.

- **Cuándo sale.** Al **guardar** el anuncio con la casilla marcada, el portal deja un correo pendiente para cada empresa de «Lo reciben» que todavía no lo tiene. El programador de tareas del portal (cada minuto) lo envía cuando el anuncio está publicado: uno programado sale cuando llega su fecha **Desde**; uno retirado o vencido no sale mientras siga así. Si desmarca la casilla y guarda antes de que salga, los pendientes no salen.
- **Desde dónde.** Cada empresa lo recibe desde su propio buzón remitente, con Microsoft (nunca con la contraseña de un buzón), y con la marca de la empresa: el logo, el título, el texto, la imagen si la tiene y el botón **Ver en el portal**, que abre el anuncio. Queda en **Elementos enviados** del buzón remitente.
- **Una sola vez.** Cada lista recibe el anuncio una vez. **Si lo edita después de enviado, no se vuelve a enviar**: corrija el texto en el portal o envíe un anuncio nuevo.
- **Empresas que llegan después.** Una empresa que se agrega al anuncio, que se activa o que recibe su lista después **no lo recibe sola**, tampoco los anuncios viejos. Para enviárselo, abra el anuncio y guárdelo de nuevo con la casilla marcada: sale solo a las empresas que aún no lo tienen; las que ya lo recibieron no lo reciben otra vez.
- **Cómo va.** Al editar el anuncio, la tarjeta **Correo a las listas** muestra cada empresa con su lista y su estado: «Enviado el …», «Pendiente: sale en los próximos minutos», «Pendiente: sale cuando se publique, el …», «Enviando…», «No se envía mientras el anuncio no esté publicado», «No se envía: la empresa está inactiva o ya no tiene lista y buzón remitente», «Sin enviar: guarda el anuncio con la casilla marcada para enviárselo» (una empresa que puede recibirlo pero llegó después) o «No se pudo enviar (código)». Solo la ve quien puede editar el anuncio, y solo con las empresas a las que va dirigido ahora.
- **Si falla.** El código dice qué pasó y, cuando se sabe, la tarjeta da una pista. Los más comunes:
  - `ErrorAccessDenied`: el buzón remitente no tiene el permiso de envío de Exchange. Siga la sección 1.13 de `docs/despliegue.md`.
  - `MailboxNotEnabledForRESTAPI` o `HTTP 404`: el buzón remitente no existe o no es un buzón de Exchange Online. Revise la dirección en Empresas.
  - `AADSTS…`: Microsoft no le dio a la app un permiso en el inquilino de esa empresa (consentimiento o secreto vencido).
  - `Interrupted`: el envío se cortó a mitad y no se sabe si salió. Revise la lista antes de reintentar, para no enviarlo dos veces.
  - `DomainMismatch`: el buzón o la lista ya no son de un dominio de la empresa.
  - `Unavailable` o `HTTP 5xx` (por ejemplo `HTTP 503`): Microsoft no respondió a tiempo o respondió con un error, o falta la configuración de la app en el servidor. Puede que el correo haya salido: revise la lista antes de reintentar.
- **Reintentar.** Un correo que falló tiene el botón **Reintentar**: lo deja pendiente y sale en el minuto siguiente. Se puede usar una vez cada 10 minutos por correo (la tarjeta dice «Podrás reintentar a las …»). El portal nunca reintenta solo. Cada reintento queda en Auditoría («Reintentó el correo a la lista de el anuncio …», con la empresa y el error anterior).

**Recordatorios.** En la tarjeta **Lectura**, **Enviar recordatorio** manda un correo a cada persona que falta. Solo aparece en un anuncio publicado (no programado, vencido ni retirado) con lectura obligatoria y con alguien pendiente, y solo para quien puede editar ese anuncio.

- **Uno cada 24 horas por anuncio.** Después de pedir uno, la tarjeta dice cuándo se puede pedir el siguiente («Podrás pedir otro recordatorio el …»). El portal lo comprueba también al recibir la petición: un doble clic o una página abierta desde antes no envían dos. Si en ese momento no se puede guardar el pedido, la tarjeta dice «No se pudo pedir el recordatorio. Inténtalo de nuevo.».
- **Un correo por persona.** Quien tiene cuentas vinculadas recibe un solo correo (también si las vincula después de recibirlo), en la cuenta más antigua de las que ven el anuncio, con la marca de la empresa de esa cuenta. El correo trae el título y el botón **Ver el anuncio**; el texto del anuncio se lee en el portal.
- **Lo envía el portal, no la pantalla.** El botón solo deja el pedido. El programador de tareas del portal (cada minuto) envía hasta 50 correos por vuelta, desde el buzón con el que el portal ya manda sus avisos. Mientras tanto la tarjeta dice «Enviando…»; al terminar, «Último recordatorio: pedido el … por … · enviado a N personas».
- **Se calcula al enviar.** Quien confirma la lectura antes de que le llegue el turno ya no recibe el correo. Si el anuncio se retira, vence o deja de ser obligatorio, el recordatorio se detiene y la tarjeta dice «se detuvo porque el anuncio ya no pide confirmación: enviado a N personas». Un recordatorio detenido no cuenta para las 24 horas: si el anuncio vuelve a publicarse con lectura obligatoria, se puede pedir otro enseguida (quien ya recibió el detenido puede recibir el nuevo).
- **Si un correo falla**, el portal lo anota en el log, sigue con los demás y no lo reintenta. Nadie recibe dos correos del mismo recordatorio.
- Pedir un recordatorio queda en **Auditoría** («Pidió un recordatorio de lectura para el anuncio …», con las personas que faltaban).

### 2.5 Eventos

Fechas de la empresa (reuniones, capacitaciones, jornadas) con **Agregar a mi calendario**. Las personas los ven en **Próximas fechas** del inicio, junto a los festivos, y en la página **Eventos** (`/eventos`), desde **Se muestra desde** hasta que el evento termina. Cada evento descarga un archivo `.ics` que abren Outlook, Google Calendar y el calendario del celular.

**Quién los maneja.** Las mismas personas que los anuncios, sin un rol nuevo: súper administrador y administrador, todos; el editor de anuncios, solo los de su propia empresa (no puede publicar para todas las empresas ni para otra).

**Lista.** Pestañas **Todos**, **Publicados**, **Programados**, **Pasados** y **Retirados**, con la fecha y las empresas de cada evento. Los que se repiten cada año muestran su próxima fecha y «Cada año».

**Nuevo evento / editar:**

- **Evento:** título (hasta 120 caracteres), descripción opcional (solo texto, hasta 500; los saltos de línea se respetan) y lugar opcional (hasta 120, por ejemplo «Sala de juntas» o «Teams»).
- **Fecha**, en hora de Colombia:
  - Con hora: **Empieza** y **Termina** (opcional; debe ser posterior al inicio). Sin fin, el evento sigue en el portal hasta que acaba ese día, y el calendario lo muestra como un momento.
  - **Todo el día:** **Primer día** y **Último día** (opcional; el mismo día o sin fecha es un solo día). En el calendario ocupa los días completos.
  - **Se repite cada año** (solo con **Todo el día**): para fechas que vuelven cada año, como el aniversario de la empresa, el cierre contable o la entrega de dotación. Las fechas que escriba son la primera vez. El portal muestra la próxima: la de este año hasta que termina y luego la del año siguiente (un 29 de febrero cae el 28 en los años que no son bisiestos). Nunca pasa a **Pasados** y en el inicio y en **Eventos** dice «Cada año» en lugar de «Evento». Su `.ics` lo repite cada año en el calendario de cada persona. Si quita **Todo el día**, la opción se desmarca: un evento con hora no puede repetirse. Debe durar menos de un año (el último día, antes de que vuelva el primero). Si desmarca la opción en una fecha cuyo primer día ya pasó, deja de verse en el portal, pero los calendarios que ya la importaron la siguen repitiendo hasta que cada persona la borre.
- **Publicación:** **Para quién** (todas las empresas o algunas) y **Se muestra desde** (antes de esa fecha queda programado y nadie lo ve).
- **Enviar también por correo a la lista de cada empresa:** igual que en los anuncios (sección 2.4), y **marcada en un evento nuevo**. El correo lleva el título, la fecha y la hora, el lugar, la descripción y el botón **Ver en el portal**, que abre **Eventos**. Sale una sola vez por empresa cuando el evento se muestra (uno programado, al llegar **Se muestra desde**; uno retirado o pasado no sale). Si una empresa del evento no tiene lista ni buzón remitente, el editor lo avisa («Segurex no tiene lista de correo configurada; el evento no se enviará por correo a esa empresa.») y Auditoría lo anota. La tarjeta **Correo a las listas** muestra cómo fue en cada empresa, con **Reintentar** si falló.
- **Retirar** lo quita del portal de inmediato sin borrarlo; **Volver a publicar** lo devuelve.
- **Eliminar** lo borra para siempre, con sus correos a las listas, después de confirmar. No se puede deshacer y queda en Auditoría («Eliminó el evento «…»», con quién lo hizo). Quien ya lo agregó a su calendario lo conserva allí: avísele si el evento se cancela.

Todo cambio queda en **Auditoría**. Quien ya agregó un evento a su calendario no recibe los cambios: si cambia la fecha, avísele para que lo descargue de nuevo.

### 2.6 Roles

- **Qué puede hacer cada rol:** la tabla de permisos (siempre la real).
- **Súper administrador** y **Administradores:** solo lectura. Para quitar a un administrador, sáquelo del grupo `APP-PortalAdmin` de la organización de Segurex en Microsoft; pierde el rol en su siguiente inicio de sesión. Después de cambiar la configuración del grupo, TI puede ejecutar `php artisan portal:sync-portal-admins` para aplicar la regla a todas las personas de una vez, según sus grupos guardados.
- **Editores de anuncios:** **+ Agregar persona**, busque por nombre o correo (al menos 2 letras; solo personas que ya entraron al portal) y pulse **Agregar**. **Quitar** pide confirmación.
- **Cuenta de emergencia:** muestra si existe, si tiene el segundo factor confirmado y su último uso. Se gestiona solo desde el servidor (sección 3).

### 2.7 Integraciones (solo súper administrador)

Tokens para que otros sistemas (monitores, herramientas de TI) lean el catálogo o reporten el estado de las aplicaciones, para que la app de tareas publique tareas y aprobaciones, y para que las apps lean las suplencias. Si nadie los usa, el portal funciona igual. Detalle técnico en `docs/api.md`, `docs/contrato-tareas-aprobaciones.md` y `docs/contrato-suplencias.md`.

- **Lista:** sistema, permisos, token enmascarado (`ryr_…xxxx`), último uso y estado (**Activo** / **Revocado**).
- **Nuevo token** (pide confirmar con Microsoft): nombre del sistema, permisos (leer el catálogo, reportar estados, publicar tareas y aprobaciones, publicar las cifras gerenciales, leer las suplencias) e IP permitidas (opcional; vacío = cualquier IP). Con `work:write` también pide la **app del catálogo** y la **URL base de la app** (vea 4.7). Pulse **Crear token**.
- **El token se muestra una sola vez.** Cópielo con **Copiar**, guárdelo en un lugar seguro, marque «Ya lo guardé en un lugar seguro» y pulse **Listo**. El portal no lo puede volver a mostrar.
- **Detalle de un sistema:** permisos (se pueden cambiar), IP permitidas (**+ Agregar IP**, **Quitar**), **App de tareas y aprobaciones** (app del catálogo y URL base, **Guardar app**), **Secreto de firma** (solo con `work:write`, vea 4.7) y últimos cambios de estado que hizo. Dar `work:write` o `delegations:read` y cambiar la app o la URL base piden confirmar con Microsoft; quitar un permiso no. `delegations:read` no pide nada más y puede ir en el mismo sistema que `work:write`: quien lo tiene ve todas las suplencias (quién falta y cuándo), por eso Jhon autoriza cada app que lo recibe.
- **Rotar** (pide confirmar con Microsoft): crea un token nuevo; el anterior deja de funcionar de inmediato y hay que poner el nuevo en el sistema.
- **Revocar:** el token deja de funcionar de inmediato y no se puede deshacer. No pide confirmar con Microsoft, para poder cortar rápido un token filtrado. Si tenía `work:write`, sus tareas y aprobaciones y su secreto de firma se borran del portal.
- **Panel gerencial:** con `kpis:write`, el robot de SAP publica las cifras de **una** empresa, la que elija en **Empresa de las cifras**. Vea §12.

### 2.8 Auditoría

Cada cambio de configuración, cada app abierta, cada inicio de sesión y lo que hacen los sistemas externos por la API.

- **Filtros:** **Buscar persona o app** (nombre, correo, aplicación o sistema), **Tipo de evento** (Todo, Cambios, Apps abiertas, Seguridad, API), **Empresa** y **Periodo** (Hoy, últimos 7, 30 o 90 días, o un rango **Desde**/**Hasta**). Pulse **Filtrar**. La dirección de la página guarda los filtros: puede guardarla como marcador.
- Columnas **Cuándo**, **Quién** («Sistema» cuando no hay una persona), **Qué hizo**, **Sobre qué** y **Desde** (tipo de dispositivo al abrir una app).
- **(ver cambios)** despliega **Campo**, **Antes** y **Después**.
- **Exportar CSV** descarga lo filtrado (separado por `;` para Excel con configuración regional de Colombia), hasta 50 000 filas.
- **Seguridad** incluye inicios de sesión con Microsoft (aceptados y rechazados), los de la cuenta de emergencia y las confirmaciones con Microsoft. Nunca se guardan contraseñas, códigos ni tokens.
- **Conector de Claude**, también en **Seguridad**:
  - «Conectó Claude («Claude») con su cuenta de …»: una persona aprobó una conexión, con las cuentas que incluyó.
  - «Desconectó Claude («Claude») · cuentas: …»: una persona cortó la conexión desde `/cuenta`. Quién aparece es la cuenta que pulsó **Desconectar**, que puede ser una de las cuentas incluidas y no la que aprobó.
  - «Revocó la conexión de Claude («Claude») · cuentas: …»: un súper administrador la cortó desde **Configuración**.
  - «Encendió el conector de Claude» o «Apagó el conector de Claude»: el interruptor de **Configuración**. Si además dice «PORTAL_MCP_ENABLED está apagado en el servidor», el cambio quedó guardado, pero el conector siguió apagado.
  - «Claude usó la herramienta mis_apps · conexión #12»: una línea por cada consulta de Claude, a nombre de la cuenta que aprobó la conexión, con la hora. Nunca se guarda qué preguntó Claude ni qué le respondió el portal. Para ver solo las de una persona, búsquela por nombre o correo.
  - Si la consulta terminó mal (por ejemplo, un dato de entrada que no sirve), la línea termina en «· terminó con error».
  - «Claude pidió una herramienta que no existe («…»)» o «Claude pidió una herramienta sin nombre»: el portal rechazó la consulta. Se guarda solo el nombre pedido, cortado a 64 caracteres.
- **Asistente del portal**, también en **Seguridad** (§15):
  - «Preguntó al asistente · usó mis_tareas, anuncio · claude-haiku-5-5 · 120 tokens de entrada, 2.400 leídos de caché, 0 escritos en caché y 210 de salida · US$ 0,0004»: una línea por pregunta, a nombre de la cuenta que preguntó, con las herramientas que usó (o «sin herramientas»), el modelo que respondió, los tokens y el costo. «(borrador)» marca las preguntas que propusieron un anuncio. Nunca se guarda la pregunta ni la respuesta.
  - Al final puede decir «· respondió el modelo de respaldo» (el modelo principal no quiso responder y respondió el segundo), «· el modelo no quiso responder», «· propuso un borrador de anuncio» o «· no pudo responder (timeout)» (con el motivo).
  - «Publicó un anuncio propuesto por el asistente · anuncio #45»: un editor publicó un borrador del asistente. El anuncio tiene además su propia línea de **Cambios**, como si se hubiera creado en Administración.
  - «El asistente no respondió: se alcanzó el presupuesto del mes · US$ 20,00 de US$ 20,00»: una pregunta que el presupuesto detuvo antes de llegar al modelo. «Aviso a los súper administradores: el asistente usó el 80 % del presupuesto de 2026-11 · …»: el correo del 80 % o del 100 %.
  - «Encendió el asistente» o «Apagó el asistente»: el interruptor de **Configuración**, con avisos si en ese momento faltaba `PORTAL_ASSISTANT_ENABLED` o `ANTHROPIC_API_KEY` en el servidor.
- Auditoría guarda un año: cada día, a las 4:30 a. m., se borran las líneas de más de 365 días (todas, no solo las de Claude).

### 2.9 Informe de uso

Qué apps se usan, quién entra y qué se puede retirar. Periodo de 7, 30 o 90 días.

- **Personas activas por empresa:** entraron al portal o abrieron una app al menos una vez en el periodo.
- **Aperturas de apps** y **Desde dónde abren las apps** (escritorio, tablet, celular).
- **Apps más abiertas:** las 10 primeras; **Ver como tabla** muestra los números exactos.
- **Sin uso en 90 días:** aplicaciones publicadas que nadie abrió desde el portal en 90 días. Revise si sus accesos están bien asignados o si conviene ocultarlas.

### 2.10 Configuración (solo súper administrador)

Ajustes que aplican a todo el portal y a todas las empresas. Se guardan con **Guardar cambios** y quedan en Auditoría con el antes y el después.

- **Soporte TI:** dirección de la plataforma de tickets. Si queda vacía, el botón «Soporte TI» no aparece. **Así llega el ticket** muestra el enlace que se abre: lleva `origen=portal`, la empresa y la última app que abrió la persona en los últimos 30 minutos. Nunca datos personales.
- **Sesión:** cerrar la sesión por inactividad después de 4, 8 o 24 horas; **Al salir, cerrar también Microsoft** (si está apagado, solo se cierra el portal). Este tiempo también limita cuánto tiempo el celular muestra la copia guardada del inicio sin conexión (sección 5).
- **Dominios permitidos para apps:** solo se aceptan direcciones `https://` en estos dominios. Un dominio incluye sus subdominios; `*` reemplaza parte de una sola etiqueta (`sgx-*.vercel.app`). No se puede quitar un dominio que usa una app publicada.
- **Estados reportados por la API:** después de cuántas horas sin reportes una tarjeta deja de mostrarse «Con fallas» (1, 2 o 4).
- **Respaldo diario de la base de datos:** cada noche, a las 2:30 a. m. (hora de Bogotá), el portal guarda en el servidor una copia de la base de datos y de los archivos subidos (logos, íconos e imágenes de anuncios). Esta tarjeta no depende de **Guardar cambios** y muestra datos reales:
  - **Último respaldo:** fecha y hora de la copia más reciente y, si el último intento salió bien, «correcto». Si nunca se ha hecho una copia, dice «nunca».
  - Debajo, el tamaño de esa copia y cuántas copias hay guardadas (las de los últimos 7 días y una por semana del mes anterior).
  - Si el último intento falló, lo dice en rojo con su fecha. Los súper administradores reciben además un correo con el motivo. La copia buena anterior sigue guardada. Avise al equipo de TI: la solución está en la guía de despliegue (`docs/despliegue.md`, sección 5).
  - **Respaldar ahora** pide una copia inmediata, por ejemplo antes de un cambio grande. La copia no se hace en ese instante: queda **Programado** y empieza en el minuto siguiente; mientras tanto el botón dice «Programado…». La tarjeta se actualiza sola. Solo se permite una a la vez y hasta 3 por hora. Cada pedido queda en Auditoría como «Pidió un respaldo inmediato de la base de datos».
  - Las copias no se descargan ni se restauran desde el portal: lo hace TI en el servidor (guía de despliegue, sección 6).
- **Asistente del portal:** el interruptor **Mostrar el asistente a las personas** enciende o apaga `/asistente` al instante, sin **Guardar cambios** (§15.4). Empieza apagado.
- **Conector de Claude:** esta tarjeta tampoco depende de **Guardar cambios**: cada acción se aplica al instante y queda en Auditoría › Seguridad.
  - **Permitir que Claude se conecte al portal** enciende o apaga el conector para todo el portal. Apagado, todas sus direcciones responden 404 desde la siguiente consulta: ninguna conexión funciona y nadie puede conectar una nueva. Las conexiones no se borran: al encenderlo otra vez, vuelven a funcionar con sus mismos permisos. Mientras está apagado, cada persona sigue viendo sus conexiones en `/cuenta`, con un aviso, y puede desconectarlas, para que no vuelvan a funcionar solas cuando lo enciendan. Quien no tiene conexiones no ve la sección.
  - El interruptor manda solo si el servidor tiene el conector encendido (`PORTAL_MCP_ENABLED=true`, guía de despliegue, paso 1.15). Si no, la tarjeta lo avisa en rojo y el conector sigue apagado, esté como esté el interruptor. Mientras nadie lo toque, el interruptor está encendido. Si dos administradores tienen la página abierta, cada clic deja el conector como lo pidió quien hizo clic: si otra persona ya lo había cambiado, no se cambia otra vez y la tarjeta lo avisa.
  - **Conexiones activas:** cada conexión con el nombre del cliente («Claude»), sus cuentas (nombre, correo, empresa; «(aprobó)» marca la que la aprobó), cuándo se conectó y su último uso. Se muestran las 50 más recientes.
  - **Revocar** corta la conexión completa, con todas sus cuentas, y anula sus tokens: Claude deja de leer de inmediato. La persona puede conectar otra vez desde Claude, con el inicio de sesión de Microsoft y la pantalla de permiso.
  - **Cómo desconecta una persona:** en `/cuenta` (menú de la cuenta), sección **Conexiones con Claude**, ve las conexiones en las que está cualquiera de sus cuentas y pulsa **Desconectar**. Una cuenta incluida también puede desconectar, porque Claude lee sus datos. Cada cuenta ve solo las conexiones en las que está: estar vinculada con otra cuenta de la misma persona no basta.

### 2.11 Noticias (solo súper administrador)

Fuentes RSS o Atom de la sección **Noticias** del inicio, con sus tres pestañas: **Colombia**, **Internacional** y **Sector**. Cada empresa tiene sus propias fuentes. El portal las lee cada hora y guarda solo el título, el enlace y la fecha de cada noticia, nunca el texto ni imágenes. Las personas ven las 5 noticias más recientes de cada pestaña.

Solo el súper administrador entra a esta pantalla, como a Integraciones: cada fuente hace que el servidor visite un sitio externo. Los demás roles no ven el enlace y la dirección `/admin/noticias` les responde con error 403.

- **Empresa y pestaña:** elija la empresa (si hay más de una) y la pestaña. Cada pestaña muestra cuántas fuentes tiene.
- **Lista:** nombre, dirección, **Última lectura** (o «Todavía no se ha leído») y el estado **Activa** o **Inactiva**. Si la última lectura falló, aparece el motivo en rojo con su código, por ejemplo «El sitio respondió 404 (http_404)» o «La fuente no trae noticias con título y enlace https (no_entries)». Los códigos están en la guía de despliegue (`docs/despliegue.md`, §1.17).
- **Agregar fuente:** nombre (hasta 80 caracteres, por ejemplo «El Tiempo») y dirección del RSS o Atom. Se agrega a la empresa y la pestaña que están elegidas. Al guardar, el portal visita la dirección una vez, con las mismas reglas de seguridad de la lectura de cada hora; las noticias llegan con la siguiente hora en punto.
- **Si pega la dirección de una página web** (por ejemplo `https://www.eltiempo.com/bogota`) y no la de su canal RSS:
  - si la página anuncia su canal RSS o Atom, el portal guarda la dirección del canal y lo dice: «Se encontró el canal RSS: https://…». Solo usa canales `https://` de sitios públicos;
  - si no lo anuncia, no se guarda y dice «Esta dirección es una página web, no un canal RSS. Busca en el sitio el enlace «RSS» y pega esa dirección.»;
  - si el sitio, o el canal que anuncia la página, no responde o no se puede leer en ese momento, la fuente se guarda como la escribió y la lectura de cada hora muestra el motivo (por ejemplo «El sitio respondió 503 (http_503)»). La revisión al guardar dura como máximo unos 20 segundos.
- **Fuentes guardadas antes con una página web:** en la lectura de cada hora, si la página anuncia su canal, el portal cambia la dirección de la fuente por la del canal y lo anota en Auditoría (lo hace «Sistema»). Si no lo anuncia, la fuente muestra «Esta dirección es una página web, no un canal RSS (html_page)»; cambie la dirección o borre la fuente. Si el canal que anuncia ya es otra fuente de la misma empresa y pestaña, la dirección no cambia y la fuente muestra «El canal que anuncia la página ya es otra fuente de esta pestaña (duplicate_feed)»: borre una de las dos.
- **Qué direcciones se aceptan:** `https://`, sin usuario, contraseña ni puerto, y con un nombre de dominio, no una IP (por ejemplo `https://www.eltiempo.com/rss/colombia.xml`). La misma dirección no se puede repetir en la misma pestaña de una empresa; la comparación no distingue mayúsculas (`https://Ejemplo.com/RSS` y `https://ejemplo.com/rss` cuentan como la misma). Aunque la dirección se acepte, el portal no la lee si el sitio apunta a una red interna, y lo muestra como «La dirección apunta a una red interna (blocked_address)».
- **Editar:** cambia el nombre, la dirección o la pestaña. La empresa no cambia: para otra empresa, agregue la fuente allí. Si cambia la dirección, el error anterior se borra hasta la siguiente lectura.
- **Desactivar / Activar:** una fuente inactiva no se lee y sus noticias no se muestran. Sirve para pausar una fuente que falla sin perderla.
- **Borrar:** pide confirmación y borra la fuente con sus noticias guardadas. No se puede deshacer.

Cada fuente guarda sus 30 noticias más recientes, y el portal borra las de más de 60 días. Si una fuente falla, las demás se leen igual y sus noticias anteriores se siguen mostrando.

Todo cambio queda en **Auditoría** («Creó la fuente de noticias «El Tiempo»», con la empresa, la pestaña, la dirección y si está activa). Las lecturas de cada hora no se registran en Auditoría.

### 2.12 Suplencias

Quién reemplaza a quién y entre qué fechas, para todas las personas del portal. La usan el súper administrador y el administrador; la cuenta de emergencia no («Acceso denegado»). Se explica en §17.5.

---

## 3. Cuenta de emergencia

Sirve para entrar a Administración **cuando el inicio de sesión con Microsoft no funciona** (secreto de la app vencido, consentimiento revocado, caída de Microsoft, acceso condicional mal configurado). No sirve para el uso diario.

- **Cómo entrar:** abra `https://apps.segurexlatam.net/acceso-emergencia` (o la ruta definida en `PORTAL_EMERGENCY_PATH`). No hay ningún enlace a esa página en el portal. Escriba el correo y la contraseña, y luego el código de 6 dígitos de la app autenticadora.
- **Qué puede hacer:** lo mismo que un súper administrador, **excepto** crear empresas, cambiar inquilinos, crear o rotar tokens, dar `work:write` o `delegations:read` y cambiar la app de tareas de un sistema (esas acciones exigen confirmar con Microsoft). Sí puede revocar tokens y quitar permisos.
- **Crear o cambiar la contraseña** (por SSH en el servidor):

  ```bash
  cd /home/<usuario>/<ruta-app>
  php artisan portal:emergency-account <correo>
  ```

  Pide una contraseña de al menos 16 caracteres, muestra **una sola vez** la dirección `otpauth://` y el secreto para agregar la cuenta a la app autenticadora (Microsoft Authenticator, Google Authenticator…; escriba el secreto a mano o convierta la dirección en QR en un equipo de confianza) y pide un código para confirmar. Si el código no es válido, no se guarda nada. Use un correo que **no** sea de una cuenta de Microsoft.

- **Cambiar solo el segundo factor** (por ejemplo, si se perdió el celular): `php artisan portal:emergency-account <correo> --reset-2fa`
- **Desactivarla:** `php artisan portal:emergency-account <correo> --disable` (borra la contraseña, el segundo factor y el rol; la fila se conserva para la auditoría).
- Guarde la contraseña en el gestor de contraseñas de TI. Después de cinco intentos fallidos por minuto, el acceso se bloquea un momento.
- Cada uso, correcto o fallido, queda en **Auditoría › Seguridad**.

---

## 4. Tareas frecuentes

### 4.1 Agregar una aplicación

1. **Aplicaciones › Nueva aplicación.**
2. Escriba el nombre, revise el identificador sugerido, la descripción y la categoría.
3. Marque las empresas (o **Todas las empresas activas**).
4. En **Cómo se abre**, elija **Web** y escriba la dirección `https://`. Si el dominio no está permitido, un súper administrador debe agregarlo en **Configuración › Dominios permitidos para apps**.
5. Suba el ícono (claro y oscuro).
6. Pulse **Crear aplicación**.
7. En **Quién la ve**, agregue al menos una regla (normalmente **+ Grupo de Microsoft** con `APP-<NombreApp>`). Sin reglas, nadie la ve.
8. Abra el portal con una cuenta de prueba que esté en el grupo y compruebe que la tarjeta aparece y abre.

### 4.2 Dar acceso a un grupo de Microsoft

1. En Microsoft 365 (centro de administración o Entra), cree el grupo de **seguridad** `APP-<NombreApp>` en la empresa correspondiente (o use el script `crear-grupos-app.ps1`) y agregue a las personas. En Entra, la columna **Group type** debe decir **Security**; un grupo de Microsoft 365 o de Teams no da acceso.
2. En el portal: **Aplicaciones › Editar › Quién la ve › + Grupo de Microsoft**, elija la empresa, escriba el nombre exacto del grupo y pulse **Agregar grupo**.
3. Las personas del grupo ven la app **la próxima vez que inicien sesión** en el portal: los grupos se leen de Microsoft al iniciar sesión. Si alguien no la ve, pídale que cierre sesión y vuelva a entrar.

### 4.3 Poner una aplicación en mantenimiento

1. **Aplicaciones › Editar › Estado que pone TI › En mantenimiento.**
2. Escriba el mensaje para las personas (hasta 200 caracteres) y, si sabe, cuándo vuelve a estar disponible.
3. Pulse **Guardar cambios**. La tarjeta muestra «En mantenimiento» y, al tocarla, el mensaje en lugar de abrir la app.
4. Al terminar, vuelva a **Activa** y guarde (el mensaje se borra solo).

### 4.4 Rotar un token de integración

1. **Integraciones**, elija el sistema y pulse **Rotar** (pide confirmar con Microsoft).
2. Copie el token nuevo; el anterior ya no funciona.
3. Póngalo en la configuración del sistema externo y compruebe que **Último uso** se actualiza en la siguiente llamada.
4. Si el token se filtró, use **Revocar** primero y cree uno nuevo después.

### 4.5 Una persona no ve una aplicación

Revise en este orden:

1. **¿La app está publicada?** En **Aplicaciones**, su estado no debe ser **Oculta**.
2. **¿Aplica a la empresa de la persona?** En la ficha, **Empresas** debe incluir su empresa (o **Todas las empresas activas**).
3. **¿Cumple alguna regla de «Quién la ve»?** Si la regla es un grupo, confirme en Microsoft 365 que la persona está en ese grupo **de su empresa**, que el nombre es idéntico y que el grupo es de **seguridad**. Si la regla dice «esta regla no aplica», la app no está asignada a esa empresa.
4. **¿Volvió a iniciar sesión** después de que la agregaron al grupo? Los grupos se actualizan al entrar.
5. **¿Su empresa está activa?** En **Empresas**.
6. **¿Entra con la cuenta correcta?** En **Auditoría**, busque su nombre o correo con el tipo **Seguridad**: verá sus inicios de sesión y con qué empresa entró. Un invitado de otra empresa entra con la marca y las apps de la empresa de su propia organización de Microsoft.
7. **¿Ve una copia guardada?** Si el portal muestra «Sin conexión · mostrando tus apps guardadas» o «Conexión lenta…», la lista puede ser vieja: pídale que recargue con conexión.
8. **¿Está en la cuenta de la otra empresa?** Si tiene cuentas vinculadas, el encabezado marca la empresa en la que está. Cada cuenta ve solo las apps de su empresa (§8).

### 4.6 Desvincular la cuenta de una persona

Cuando alguien deja una empresa del grupo, no reconoce un vínculo o una de sus cuentas pudo estar comprometida, un súper administrador la desvincula con `portal:unlink-account` (§8.5). La persona también puede hacerlo sola desde **Cuentas vinculadas** (§8.4).

### 4.7 Conectar la app de tareas y aprobaciones

1. En **Aplicaciones**, registre la app de tareas como app web con su dirección `https` (por ejemplo `https://tareas.segurexlatam.net`). Los enlaces «Ver tarea» solo pueden ir al host de esa dirección.
2. En **Integraciones**, pulse **Nuevo token**, marque `work:write`, elija esa app en **App del catálogo** y escriba la **URL base de la app** (`https`, sin usuario, sin `?` ni `#`). Agregue la IP del servidor de la app.
3. Copie el token y entréguelo por el gestor de secretos al equipo de la app.
4. En el detalle del sistema, en **Secreto de firma**, pulse **Generar secreto** (pide confirmar con Microsoft). Cópielo y entréguelo también por el gestor de secretos: el portal lo usa para firmar «Completar» y no lo vuelve a mostrar. Sin secreto, nadie puede completar tareas desde el portal. **Rotar secreto** reemplaza el anterior de inmediato.

La URL base debe estar en el mismo host (y puerto) que la dirección de la app del catálogo: **Guardar app** no acepta otra. Si después cambia la dirección de la app en el catálogo, «Completar» deja de aparecer hasta que corrija la URL base.

Para dar `work:write` a un sistema que ya existe, primero elija la app y la URL base en su detalle y pulse **Guardar app**; después marque el permiso. Las dos cosas piden confirmar con Microsoft: si el portal lo lleva a Microsoft al pulsar **Guardar app**, al volver elija de nuevo la app y la URL base y pulse **Guardar app** otra vez (la confirmación vale 10 minutos). Mientras tenga `work:write`, la app y la URL base no se pueden dejar vacías.

Si un sistema pierde `work:write` o su app del catálogo (por ejemplo, porque se borró la app), sus tareas y aprobaciones dejan de verse en el inicio, pero el portal las conserva: vuelven a verse cuando el sistema recupera las dos cosas. Revocar el token sí las borra.

---

## 5. El portal como aplicación (celular, tablet y computador)

El portal se puede **instalar** como una aplicación: queda un ícono en la pantalla de inicio o en el escritorio y se abre sin la barra del navegador.

- **Foto de perfil:** el portal ya no guarda la foto de Microsoft. Las personas ven sus iniciales.
- **Nombre e ícono:** los de la empresa de quien inicia sesión (nombre corto e ícono de la ficha de la empresa). Antes de iniciar sesión se usa el nombre y el ícono neutro del portal. La pantalla de carga usa el color claro de la marca.
- **Color de la barra del celular:** en las páginas que abren con la franja de marca, la barra del navegador toma el color oscuro de la empresa. En las demás páginas usa el color neutro del portal.
- **Sin conexión o con conexión lenta:** el portal guarda una copia del inicio de cada persona. Si no hay internet (o la red tarda más de 3 segundos), muestra esa copia con el aviso «Sin conexión · mostrando tus apps guardadas» (o «Conexión lenta…»). Las aplicaciones necesitan internet para abrirse: al tocar una sin conexión aparece la página «Sin conexión» con **Reintentar** e **Ir al inicio**.
- **Privacidad en equipos compartidos:**
  - **Cerrar sesión** borra todo lo que el navegador guardó del portal en ese equipo.
  - Si otra persona inicia sesión en el mismo equipo, la copia guardada de la anterior se borra al entrar.
  - Si la sesión venció (inactividad), la copia se borra en cuanto el equipo vuelve a abrir el portal con conexión.
  - La copia nunca se muestra después del tiempo de inactividad de **Configuración › Sesión**.
  - Límite: un equipo que se queda **sin conexión** después de que venció la sesión de una persona, sin que nadie abra el portal con conexión, puede mostrar las tarjetas guardadas de esa persona hasta que se cumpla ese tiempo. Por eso, en equipos compartidos pida siempre **Cerrar sesión**.
- Las páginas de Administración, los inicios de sesión, la API y Soporte TI nunca se guardan.

---

## 6. Lista de pruebas en dispositivos reales

La lista completa de pruebas de la aplicación (entrada, marca, inicio, Administración, API, servidor y seguridad) está en `docs/lista-de-chequeo.md`. Esta sección cubre solo los equipos.

Haga estas pruebas antes de publicar cada fase. Use `https://apps.segurexlatam.net` (la instalación y el modo sin conexión **solo funcionan con HTTPS**). Anote el modelo del equipo, la versión del sistema y del navegador, y el resultado.

### 6.1 Android (Chrome)

- [ ] Inicie sesión con Microsoft. El inicio muestra la marca, el ícono y los colores de su empresa.
- [ ] Menú ⋮ › **Instalar aplicación** (o **Agregar a la pantalla principal**). El ícono instalado es el de la empresa, recortado sin bordes raros (círculo o «squircle» según el teléfono).
- [ ] Abra el ícono: la pantalla de carga muestra el ícono sobre el color claro de la marca y el portal se abre **sin barra del navegador**.
- [ ] Las tarjetas se ven en 2 columnas, la barra inferior (Inicio · Favoritos · Buscar · Perfil) no tapa contenido y respeta la barra de gestos.
- [ ] Busque una app, marque y desmarque una favorita.
- [ ] Abra una app web y una «instalada en el equipo».
- [ ] Active el **modo avión**, cierre y vuelva a abrir el portal: aparecen sus tarjetas y el aviso «Sin conexión · mostrando tus apps guardadas».
- [ ] Sin conexión, toque una app: aparece la página «Sin conexión». Vuelva a conectar y pulse **Reintentar**: la app abre.
- [ ] Ajustes del teléfono › **Tamaño de fuente** al máximo: el texto crece, nada se corta y no hay que desplazarse de lado.
- [ ] Ajustes › **Tema oscuro**: el portal cambia a oscuro y el texto se lee bien.

### 6.2 iPhone (Safari)

- [ ] Inicie sesión con Microsoft en **Safari**.
- [ ] Botón **Compartir** › **Agregar a inicio**. El nombre propuesto es el nombre corto de la empresa y el ícono es el de la empresa (sin fondo negro).
- [ ] Abra el ícono: el portal se abre a pantalla completa, sin barra de Safari, y el contenido no queda debajo de la muesca ni de la barra de inicio.
- [ ] Repita búsqueda, favoritos, abrir una app web y una local.
- [ ] Modo avión: el inicio guardado aparece con el aviso; una app muestra «Sin conexión».
- [ ] Ajustes › Pantalla y brillo › **Tamaño del texto** grande y **Modo oscuro**: se ve bien en ambos.
- [ ] Nota: en iPhone la app instalada guarda su propia sesión; puede pedir iniciar sesión con Microsoft la primera vez aunque Safari ya tuviera la sesión.

### 6.3 Tablet (Android o iPad)

- [ ] En vertical y horizontal: tarjetas en 3–4 columnas, el buscador y el botón «Soporte TI» (si está configurado) visibles arriba, la franja de anuncios si hay anuncios.
- [ ] Instale el portal (Chrome: **Instalar aplicación**; iPad: **Compartir › Agregar a inicio**) y ábralo desde el ícono.
- [ ] Prueba sin conexión como en el celular.
- [ ] En iPad, Safari se identifica como computador: en el Informe de uso esas aperturas cuentan como «escritorio».

### 6.4 Computador (Chrome o Edge)

- [ ] En la barra de direcciones aparece el ícono **Instalar** (o menú › **Instalar Portal…**). Instale y abra: ventana propia con el ícono de la empresa.
- [ ] Con 1440 px de ancho: 5–6 columnas y anuncios a la derecha.

### 6.5 Cerrar sesión en un equipo compartido

- [ ] Persona A inicia sesión y abre el inicio (se guarda su copia).
- [ ] Persona A pulsa **Cerrar sesión**.
- [ ] Active el modo avión y abra el portal: **no** aparecen las tarjetas de A (aparece «Sin conexión»).
- [ ] Sin cerrar sesión: A abre el inicio; luego B inicia sesión en el mismo navegador y abre el inicio. Con modo avión, el inicio guardado es el de **B**, nunca el de A.

### 6.6 Después de un despliegue

- [ ] Abra el portal con conexión, cierre y vuelva a abrir: los cambios nuevos aparecen (el portal se actualiza solo al publicar archivos nuevos).
- [ ] Si un equipo sigue viendo la versión anterior, cierre todas las pestañas o ventanas del portal y ábralo de nuevo.

---

## 7. Lo que ven las personas: inicio de sesión e inicio

### 7.1 Inicio de sesión

- Las apps cruzan el fondo como cometas detrás de una tarjeta con el botón de Microsoft. En el celular hay menos cometas, y las apps se ven más pequeñas.
- Debajo del botón, en «Empresas del grupo», aparecen los logos de las empresas: el logo oscuro sobre su color, o el logo claro.
- **Escribe a soporte de TI** es un enlace solo si **Configuración › Soporte TI** tiene una dirección. Si está vacía, el texto aparece sin enlace.
- Con **Reducir movimiento** activo en el equipo, no hay movimiento: las apps se muestran fijas (en el celular, tres mosaicos sobre la tarjeta) y la tarjeta aparece sin animación.

### 7.2 Inicio

- Al abrir el inicio, los logos de las apps entran uno tras otro y en unos 1,5 segundos quedan quietos.
- Con el mouse encima, o al llegar con la tecla Tab, la tarjeta se levanta y el logo se balancea una vez. En el celular, al tocar, el logo se encoge un instante y la app abre.
- Apps en mantenimiento: logo gris y quieto. Apps con fallas: un punto rojo que late en la esquina del logo.
- Con **Reducir movimiento** activo, nada se mueve: los logos quedan fijos y el punto de fallas también.
- **Mi día › Próximas fechas:** hasta 5 fechas de los próximos 60 días, festivos y eventos juntos y en orden («Festivo» o «Evento»). **Ver eventos** lleva a la página de eventos, con **Agregar a mi calendario**.
  - Un festivo en lunes o viernes dice «Puente festivo», en el inicio y en el buscador (Ctrl K). De martes a jueves, o en fin de semana, dice «Festivo».
- **Mercados:** franja bajo el encabezado con el dólar (TRM) y el euro en pesos, la flecha del cambio frente al valor anterior y la fecha de vigencia. No aparece antes de la primera sincronización (`portal:sync-markets`); con una sola cifra, muestra solo esa.
- **Panel gerencial** («Solo Gerencia», sección 12): antes de las apps, solo para la Gerencia de la empresa de la cuenta activa, con las cifras del mes de Bases SAP (o, sin esa conexión, las publicadas por el robot). Una cifra con meta tiene un medidor («83 % de la meta»).
- **Noticias:** después de las apps, una pestaña por cada tipo de fuente con titulares (**Colombia**, **Internacional**, **Sector**), de la empresa de la cuenta activa. Cada titular abre la nota en otra pestaña. Sin titulares no aparece.
- **Catálogos y categorías** (sección 11): los productos publicados de la empresa, con un botón por categoría (**Todas** primero). Las fotos cargan a medida que se baja por la página. Sin productos publicados no aparece.
- **Mi día › Tareas pendientes:** primero **Por aprobar** y después **Tareas**, solo de la cuenta activa (contrato de tareas, §4). Las vencidas van primero y dicen «Vencida»; las que no tienen fecha, al final. Hasta 20 por grupo, con **Ver todas en …** hacia la app cuando hay más. **Ver tarea** y **Ver aprobación** abren la app en otra pestaña. **Completar** aparece solo en las tareas que la app marcó como completables y cuya integración tiene secreto de firma y URL base en el host de la app: pide confirmar (**Sí, completar**) y al volver muestra el mensaje en el mismo bloque («Tarea completada.»). Las aprobaciones nunca se completan desde el portal. Sin pendientes, el bloque no aparece.
- **Mi día › Estado de TI** (sección 13): «Todo funciona con normalidad» o lo que falla para la empresa de la cuenta activa (servicios y apps en mantenimiento o con fallas, lo peor primero), y **Reportar un problema** (lleva a Gestor TI por `/soporte`) cuando **Configuración › Soporte TI** tiene una dirección. La cuenta de emergencia no lo ve.
- Una búsqueda sin JavaScript (`/?q=`) muestra solo las apps: sin panel, noticias ni catálogos. Sin JavaScript, las pestañas de Noticias y los botones de categoría cargan la página otra vez (`?noticias=`, `?catalogo=`).

---

## 8. Cuentas vinculadas: una persona en varias empresas

Quien tiene una cuenta de Microsoft en cada empresa del grupo (por ejemplo, `nombre.apellido@segurex.com` y `nombre.apellido@derivadoscol.com`) puede vincularlas y cambiar de empresa desde el encabezado, sin cerrar la sesión. Sirve para cualquier número de empresas.

### 8.1 Reglas

- **Vincular nunca da una sesión.** Cambiar de empresa es siempre un inicio de sesión real de Microsoft con la cuenta de destino. Si Microsoft responde con otra cuenta, o la cuenta de destino ya no sirve (desactivada en Microsoft, empresa inactiva), la sesión queda como estaba.
- **Vincular no da permisos.** Cada cuenta conserva sus propios roles, grupos, aplicaciones, favoritos y anuncios. Ser súper administrador en una cuenta no lo hace súper administrador en la otra.
- **Vincular exige dos pruebas:** confirmar con Microsoft la cuenta actual (§1.3) y luego entrar con la otra cuenta. Nunca se vincula por correo ni por nombre.
- **No se pueden vincular** las cuentas de invitado (B2B) ni la cuenta de emergencia.
- **Solo empresas activas.** Si una empresa se desactiva, su cuenta deja de aparecer en el selector de empresas; el vínculo se conserva.
- **Una cuenta por empresa por persona.** Para cambiar la cuenta de una empresa, primero se desvincula la que hay.
- **Cambio de empresa automático.** Si una cuenta pasa a otra empresa (por ejemplo, porque se movió un dominio) y la persona ya tenía una cuenta en esa empresa, el portal la desvincula solo. En Auditoría aparece «por cambio de empresa».
- **Todo queda en Auditoría › Seguridad:** vínculos, rechazos, cambios de empresa (también los fallidos) y desvinculaciones. Cada cuenta de la persona recibe un correo cuando ella o un administrador vincula o desvincula sus cuentas (la desvinculación automática no envía correo).

### 8.2 Vincular (lo hace la persona)

1. En el inicio, toque su avatar y elija **Cuentas vinculadas**.
2. Pulse **Vincular otra empresa** y confirme con Microsoft (pide la contraseña).
3. Pulse **Continuar con Microsoft**, elija la cuenta de la otra empresa y entre con ella.
4. El portal vuelve al inicio con «Vinculaste tu cuenta de …». La sesión sigue en la cuenta con la que estaba.

### 8.3 Cambiar de empresa

- El selector aparece en el encabezado del inicio y de las páginas secundarias, solo si hay otra cuenta a la que se puede cambiar. Con hasta 3 empresas son botones; desde 4, un menú. La empresa actual está marcada y no es un botón.
- Al tocar otra empresa, Microsoft entra con esa cuenta, normalmente sin preguntar nada. Si pide la contraseña o el segundo factor, lo pide una sola vez.
- Al terminar aparece «Ahora estás en tu cuenta de …». Si no se pudo: «No pudimos cambiar de empresa. Sigues en tu cuenta actual.»

### 8.4 Desvincular (lo hace la persona)

1. Avatar › **Cuentas vinculadas** › **Desvincular** en la cuenta que quiere separar.
2. Confirme con Microsoft, revise la página de confirmación y pulse **Desvincular**.

- Puede desvincular la cuenta con la que está: sigue en ella, pero ya no cambia a las otras.
- Si solo le quedaban dos cuentas, las dos quedan separadas.
- La cuenta no se borra: conserva sus permisos y puede volver a vincularse.

### 8.5 Desvincular como administrador: `portal:unlink-account`

Mientras no exista **Administración › Usuarios**, Jhon o un súper administrador lo hace por SSH en el servidor:

```bash
cd /home/<usuario>/<ruta-app>
php artisan portal:unlink-account <correo>
```

- Muestra las cuentas de la persona, marca la que se desvincula y pide confirmar. `--force` omite la pregunta.
- Si la persona queda con una sola cuenta, lo avisa: esa también se desvincula.
- Si varias cuentas tienen ese correo (por ejemplo, la propia y una de invitado), las lista con su id y pide elegir una con `--id=<id>`.
- El correo solo sirve para encontrar la cuenta: nunca vincula ni da acceso.
- En Auditoría queda como «Sistema» con «por un administrador». Todas las cuentas de la persona reciben el correo.
- Si la cuenta no está vinculada, no cambia nada.

---

## 9. Directorio de personas

El buscador del inicio (**Ctrl K**, grupo **Personas**) y la página **Personas** (`/personas`, enlace **Ver directorio** en **Mi día**) muestran a las personas de la empresa: nombre, cargo, área, oficina, teléfono de la oficina, correo y **Chat en Teams**. La página busca por nombre, cargo, área, oficina o correo, sin importar tildes ni mayúsculas, y muestra 50 personas por página. El buscador del inicio lleva hasta 1.000 personas, por nombre; la página siempre las tiene todas.

### 9.1 De dónde salen los datos

No se escriben en el portal: se copian de Microsoft Entra. Para corregir un dato, cámbielo en Entra (centro de administración › **Usuarios** › la persona › **Propiedades**) y aparecerá en el portal después de la siguiente copia.

| En el portal | Campo de Entra |
|---|---|
| Nombre | Nombre para mostrar |
| Cargo | Puesto (Cargo) |
| Área | Departamento |
| Oficina | Oficina |
| Teléfono | Teléfono de la oficina (el primero) |
| Correo | Correo electrónico; si no tiene, el nombre principal de usuario |
| Fecha de contratación | Fecha de contratación del empleado (para los aniversarios de **Mi día**, sección 9.6; no se muestra la fecha) |

### 9.2 Cada cuánto se actualiza

Todas las noches a las 03:30 (hora de Bogotá), con `php artisan portal:sync-directory`. Quien se crea en Entra aparece al día siguiente; quien sale de Entra o queda deshabilitado desaparece en la misma copia. Si Microsoft no responde, falta el permiso en una empresa o Microsoft responde sin nadie que copiar cuando la empresa ya tenía personas, esa empresa conserva los datos de la copia anterior (`docs/despliegue.md`, sección 1.10). Solo corre una copia a la vez: si se lanza a mano mientras otra está en curso, no copia nada y avisa; repítala cuando la otra termine.

### 9.3 Qué no se copia nunca

- El celular personal.
- Los invitados de otras organizaciones (B2B) y las cuentas deshabilitadas.
- Las cuentas sin correo.
- Las personas de empresas inactivas.

### 9.4 Quién ve qué

Cada persona ve solo el directorio de su propia empresa, la de la cuenta con la que entró: con una cuenta vinculada de otra empresa, ve el de esa otra. Las personas de la empresa se reparten como al iniciar sesión (la empresa dueña del dominio del correo, o la principal del inquilino). La cuenta de emergencia, las cuentas de invitado y las cuentas sin empresa no ven ningún directorio.

**Excepción: el buscador de la suplente.** En «Mis suplencias» y en Administración › Suplencias (§17.2, §17.5) el buscador mira el directorio de **todas las empresas activas**, porque la suplente puede ser de otra empresa (`docs/contrato-suplencias.md` §2.4). Para no abrir más de lo necesario pide al menos 3 letras, muestra hasta 10 personas y solo nombre, cargo, área, empresa y correo. La cuenta de emergencia, las cuentas de invitado y las cuentas sin identidad de Microsoft no lo usan (§17.1).

El buscador del inicio guarda el directorio en el equipo hasta 24 horas, junto con la copia del inicio para usarlo sin conexión, igual que la libreta de direcciones de Outlook. En un equipo compartido, cierre la sesión al terminar (sección 6.5).

### 9.5 Cumpleaños

El cumpleaños no sale de Microsoft: cada persona lo escribe, si quiere, en **Mi cumpleaños** (menú de la cuenta › **Mi cumpleaños**, en la página `/cuenta`).

- Solo se guardan el día y el mes, nunca el año. El 29 de febrero se acepta.
- Nadie más lo ve hasta que la persona marca **Mostrar mi cumpleaños a las personas de mi empresa** (desmarcada al empezar, Ley 1581). Puede desmarcarla, cambiar la fecha o tocar **Quitar mi cumpleaños** cuando quiera; quitarlo borra el día, el mes y la casilla.
- Quitarlo o desmarcar la casilla vale de inmediato en el servidor, pero el celular o el computador de un compañero puede seguir mostrándolo hasta 24 horas en la copia del inicio que guardó para usar sin conexión.
- Es por cuenta: con cuentas vinculadas en dos empresas, cada cuenta tiene el suyo.
- Solo aparece para las cuentas que ven un directorio (sección 9.4): la cuenta de emergencia, las cuentas de invitado y las cuentas sin empresa no lo tienen. Si una cuenta deja de ver el directorio (pasa a invitado, queda sin empresa o la empresa se desactiva) con un cumpleaños guardado, en `/cuenta` solo le queda **Quitar mi cumpleaños**, para que siempre pueda borrarlo.
- Ninguna pantalla de Administración muestra ni cambia el cumpleaños.

### 9.6 Cumpleaños y aniversarios en «Mi día»

El inicio muestra, en **Mi día**, el bloque **Cumpleaños y aniversarios** con lo de hoy y los próximos 7 días (hora de Bogotá), solo de la empresa de la cuenta con la que se entró:

- **Cumpleaños**: solo de quien lo escribió en **Mi cumpleaños** y marcó la casilla (sección 9.5), y solo si está en el directorio de esa empresa (la misma cuenta de Microsoft y la misma empresa). Quien nació el 29 de febrero aparece el 28 de febrero en los años que no son bisiestos.
- **Aniversarios**: salen de la **Fecha de contratación** de Entra (sección 9.1), desde el primer año cumplido: «1 año en Segurex», «5 años en Segurex» (con el nombre corto de la empresa). Si la fecha está vacía en Entra, la persona no tiene aniversario; para corregirla, cámbiela en Entra y aparece después de la siguiente copia.
- Cada fila dice **Hoy**, **Mañana** o el día de la semana, y **Felicitar** abre un chat de Teams con la persona y un saludo escrito, sin enviarlo. La fila propia no tiene **Felicitar**.
- Van por fecha y luego por nombre, hasta 8; si hay más, **Ver directorio** lleva a `/personas`. Sin nada en esos días, el bloque no aparece.
- Salen de las mismas 1.000 personas que lleva el buscador del inicio (sección 9). En una búsqueda sin JavaScript (`/?q=`) el bloque no aparece.
- La copia del inicio guardada en el equipo (hasta 24 horas) quita las filas de días pasados y corrige **Hoy** y **Mañana**; los días nuevos aparecen con la siguiente conexión.

---

## 10. Conectar Claude al portal

Esta sección es para todas las personas, no solo para los administradores. Explica cómo conectar Claude (claude.ai) al portal para hacerle preguntas sobre lo que usted ya ve en él. La parte de administración está en §2.8 (Auditoría) y §2.10 (Configuración › **Conector de Claude**); la instalación en el servidor, en `docs/despliegue.md` §1.15.

### 10.1 Qué hace

Claude consulta el portal con sus cuentas y responde con lo mismo que usted ve al entrar. Es **solo lectura**: Claude no puede confirmar lecturas, completar tareas, aprobar, cambiar datos ni abrir apps por usted.

Lo que puede consultar:

- **Anuncios pendientes:** los anuncios que piden **Confirmar lectura** y que usted aún no ha confirmado. La lectura se confirma en el portal.
- **Un anuncio:** el texto completo de uno de esos anuncios.
- **Próximas fechas:** festivos de Colombia, eventos de su empresa y fechas que se repiten cada año.
- **Cumpleaños y aniversarios:** de las personas de su empresa, como en **Mi día** (§9.6).
- **Buscar personas:** en el directorio de su empresa, como en `/personas` (§9).
- **Mis apps:** las aplicaciones que usted puede abrir, con el enlace del portal. El enlace abre la app con la cuenta que tenga la sesión del portal en su navegador.
- **Mis tareas:** las tareas pendientes que la app de tareas y aprobaciones le asignó a cada una de sus cuentas, con su fecha límite, si están vencidas y el enlace para abrirlas en esa app. Primero las que vencen antes.
- **Mis aprobaciones:** lo que tiene por aprobar en la app de tareas y aprobaciones, igual que las tareas. Se aprueba o se rechaza solo en esa app.
- **Quién soy:** con qué cuentas del portal está conectado Claude.

Cada respuesta dice de qué empresa es cada dato («Segurex», «Derivados»). Si incluye sus cuentas vinculadas (§8), Claude lee con todas ellas, y cada una ve solo lo de su empresa, con sus propias reglas.

### 10.2 Cómo conectar

Necesita una cuenta de Claude (claude.ai). El plan gratuito permite un solo conector propio.

1. En Claude, abra **Customize › Connectors** (en español, «Personalizar › Conectores») y pulse **Add custom connector** («Agregar conector personalizado»).
2. Escriba un nombre, por ejemplo «Portal RYR», y esta dirección:

   ```text
   https://apps.segurexlatam.net/mcp/portal
   ```

   No escriba un ID ni un secreto de OAuth. Si Claude pregunta cómo identificarse ante el servidor, elija **Register automatically** («Registrar automáticamente»). Pulse **Add**.
3. Pulse **Connect** en el conector. Claude abre el portal.
4. Si no tiene la sesión abierta, entre con su cuenta de Microsoft de la empresa.
5. Revise la pantalla **¿Conectar «Claude» con el portal?**:
   - El nombre del cliente y «Después de aprobar, volverás a **claude.ai**». Lea el aviso: «Aprueba solo si acabas de agregar el conector en tu propio Claude. Si no lo pediste, elige Rechazar.» Si usted no acaba de pulsar **Connect** en su Claude, pulse **Rechazar**: alguien pudo enviarle ese enlace.
   - En **Las cuentas que usará**, la cuenta con la que entró aparece primero, «Siempre incluida».
   - Si tiene cuentas vinculadas, cada una tiene **Incluir**. Al pulsarlo, el portal lo lleva a Microsoft para entrar con esa cuenta (a veces sin preguntar nada, a veces con la contraseña o el segundo factor). Al volver dice «Confirmaste tu cuenta de Derivados. Se incluirá al aprobar.» (con el nombre de esa empresa), y la cuenta muestra «Confirmada a las …» y **Quitar**. Solo entran las cuentas que confirme antes de aprobar.
   - **Solo lectura: lo que podrá consultar** resume lo de §10.1.
6. Pulse **Aprobar**. El portal lo devuelve a Claude con el conector listo.

En una conversación, el conector se enciende o se apaga con el botón **+** del chat › **Connectors**. Claude puede pedir permiso antes de usar cada herramienta del portal.

**En un plan Team o Enterprise de Claude**, el propietario de la organización agrega el conector en **Organization settings › Connectors** (**Add › Custom**, con la misma dirección). Cada persona lo encuentra después en **Customize › Connectors**, con la etiqueta **Custom**, y pulsa **Connect**.

Los menús de Claude pueden cambiar de nombre o de idioma. La guía vigente de Anthropic está en https://claude.com/docs/connectors/custom.

### 10.3 Privacidad

- **Cuentas personales de Claude.** El conector funciona con cuentas personales de Claude (Free, Pro o Max), no solo con las de la empresa. El líder de IA del grupo aceptó este riesgo el 2026-10-30: lo que Claude lee del portal pasa por esa cuenta de Claude.
- **Apague la mejora de modelos.** En una cuenta personal, abra en Claude **Settings › Privacy** (Configuración › Privacidad, `https://claude.ai/settings/data-privacy-controls`) y apague la opción que permite usar sus chats para mejorar los modelos («Help improve Claude»; la ayuda de Anthropic la llama «Help Improve our AI models»). Así sus conversaciones nuevas no se usan para entrenar modelos.
- **No copie datos del portal a otros lugares:** ni a otros chats o servicios de IA, ni a documentos públicos o compartidos.
- **Lo que nunca sale del portal**, aunque Claude lo pida: el celular personal, el año de nacimiento, el cumpleaños de quien no marcó **Mostrar mi cumpleaños a las personas de mi empresa** y los datos de una empresa que no está entre las cuentas de la conexión.
- **Queda registro.** Cada consulta de Claude queda en Auditoría con la herramienta y la hora, nunca con lo que preguntó ni con lo que respondió el portal (§2.8).

### 10.4 Cómo desconectar

1. En el inicio, toque su avatar y elija **Cuentas vinculadas** (página `/cuenta`).
2. En **Conexiones con Claude** verá cada conexión con sus cuentas, cuándo se conectó y su último uso.
3. Pulse **Desconectar**. El portal confirma: «Desconectaste Claude («Claude»). Ya no puede leer los datos de esas cuentas.»

- Se corta la conexión completa, con todas sus cuentas. Cualquier cuenta de la conexión puede cortarla, también una incluida.
- Funciona aunque el conector esté apagado. En ese caso la sección lo avisa: «El conector de Claude está apagado: esta conexión no funciona por ahora, pero vuelve a funcionar si lo encienden. Puedes desconectarla.»
- Quite también el conector en Claude: **Customize › Connectors** › **Remove** (o el menú de tres puntos). Quitarlo solo en Claude no corta la conexión en el portal: desconéctela además en `/cuenta`.
- Si perdió el acceso a su cuenta de Claude, desconecte en `/cuenta` de inmediato. No pide confirmar con Microsoft.

### 10.5 Qué preguntar primero

- «¿Con qué cuentas estás conectado al portal?»
- «¿Qué anuncios tengo pendientes por leer en el portal?»
- «¿Qué festivos y eventos hay en los próximos 30 días?»
- «¿Quién cumple años o aniversario esta semana?»
- «Busca a las personas de Contabilidad en el portal.»
- «¿Qué apps tengo en el portal?»

### 10.6 Problemas frecuentes

| Qué pasa | Por qué | Qué hacer |
|---|---|---|
| Claude dice que el conector no está disponible o no responde, o la dirección da 404. | El conector está apagado en el portal (Configuración, §2.10) o en el servidor (`docs/despliegue.md` §1.15). | Pregunte a TI. Sus conexiones no se borran: vuelven a funcionar cuando lo enciendan. |
| Al conectar aparece «Esta cuenta no puede conectar Claude.» | La cuenta es de invitado, es la cuenta de emergencia o su empresa no tiene acceso al portal. | Entre con su propia cuenta de Microsoft de una empresa del grupo. |
| «No pudimos confirmar esa cuenta. No se incluyó en la conexión.» o «Microsoft respondió con otra cuenta. No se incluyó en la conexión.» | Microsoft no confirmó la cuenta de **Incluir**, o entró con otra. | Pulse **Incluir** otra vez y elija la cuenta correcta en Microsoft. |
| Claude ya no ve lo de una de sus empresas. | La cuenta incluida se desvinculó (§8.4), su empresa se desactivó o pasó a invitada. Sale sola en la siguiente consulta; la cuenta que aprobó sigue funcionando. | Pregunte a Claude «¿Con qué cuentas estás conectado al portal?». Si la cuenta vuelve a estar vinculada, conecte otra vez desde Claude e inclúyala. |
| Quiere agregar otra cuenta a una conexión que ya existe. | Las cuentas se eligen solo en la pantalla de permiso. | Conecte otra vez desde Claude e incluya todas las cuentas que quiera: al aprobar, la lista nueva reemplaza la anterior. |
| Claude pide conectar otra vez después de un tiempo sin usarlo. | La conexión vence tras 30 días sin uso. | En Claude, **Customize › Connectors** › **Connect**. Pasa de nuevo por Microsoft y por la pantalla de permiso; incluya otra vez sus cuentas vinculadas. |
| En `/cuenta` aparece una conexión que ya no usa. | Por ejemplo, quitó el conector en Claude y lo agregó otra vez. | Pulse **Desconectar** en la que no usa. |

---

## 11. Catálogos de productos

**Administración › Catálogos** reúne las categorías y los productos de cada empresa, con su foto. Por ejemplo, Segurex puede tener «Línea smart», «Residencial», «Comercial» y «Control de acceso», y SDC «Hipoclorito», «Aseo hogar», «Institucional» y «Fichas técnicas y FDS». Esta pantalla solo la usan el súper administrador y el administrador del portal: el editor de anuncios no la ve.

Lo que se publica aquí aparece en la sección «Catálogos y categorías» del inicio de las personas de esa empresa (sección 7.2).

### 11.1 Elegir la empresa

Arriba, en **Catálogo de**, elija la empresa. Cada empresa tiene sus propias categorías y productos; no se comparten. La dirección de la página recuerda la empresa elegida (`?empresa=`).

### 11.2 Categorías

- **Nueva categoría** + **Agregar** la pone al final. El nombre no puede repetirse dentro de la misma empresa (sí en otra) y admite hasta 60 caracteres.
- Suba o baje una categoría con las flechas (**Subir** / **Bajar**); ese es el orden de los botones de categoría en el inicio.
- El lápiz (**Renombrar**) cambia el nombre; pulse **Guardar**.
- **Borrar** (papelera) solo funciona con una categoría sin productos. Si tiene productos, muévalos antes a otra categoría o bórrelos.

### 11.3 Productos

Pulse **Nuevo producto** (o el lápiz de un producto para editarlo) y complete:

| Campo | Qué poner |
|---|---|
| **Nombre** | Obligatorio, hasta 120 caracteres. |
| **Categoría** | Obligatoria. Solo aparecen las de la empresa elegida. |
| **Resumen** | Opcional. Texto corto y sin formato, hasta 280 caracteres. |
| **Enlace** | Opcional, por ejemplo la ficha técnica. Debe empezar por `https://`; no se aceptan `http://`, enlaces con usuario ni con puerto. |
| **Foto** | Opcional. JPG, PNG o WebP de 200 px o más por lado, de hasta 2 MB y de hasta 16 megapíxeles (las fotos de celular de 12 megapíxeles caben). Se vuelve a codificar y las fotos mayores de 1200 px se reducen. |

- Un producto nuevo queda **Oculto**. Pulse **Publicar** cuando esté listo y **Ocultar** para retirarlo sin borrarlo. Solo los productos publicados se muestran a las personas.
- Debajo de cada producto que no sale en el inicio, la lista dice por qué: «No se muestra en el inicio: está oculto. Pulsa «Publicar» para mostrarlo.» o «No se muestra en el inicio: la empresa está inactiva.». La foto no es obligatoria para salir en el inicio.
- Cada persona ve en su inicio solo el catálogo de la empresa con la que entró: un producto de SDC no sale en el inicio de una cuenta de Segurex.
- Con **Reemplazar** sube otra foto y la anterior se borra del servidor. **Quitar la foto** también la borra.
- Las flechas ordenan los productos dentro de su categoría. Si cambia un producto de categoría, queda al final de la nueva.
- **Borrar** (papelera) elimina el producto y su foto. No se puede deshacer.
- Una categoría sin productos publicados no aparece en el inicio.

### 11.4 Auditoría

Cada cambio queda en **Auditoría**: quién creó, cambió, ordenó, publicó o borró una categoría o un producto, y qué campos cambiaron («Nombre», «Resumen», «Foto», «Enlace», «Categoría», «Publicado», «Posición»).

### 11.5 Problemas frecuentes

| Qué pasa | Por qué | Qué hacer |
|---|---|---|
| «El archivo no es una imagen JPG, PNG o WebP válida.» | El archivo es de otro tipo (SVG, PDF) o su extensión no coincide con su contenido. | Exporte la foto de nuevo como JPG, PNG o WebP. |
| «La foto pesa más de 2 MB.» | Supera el límite. | Reduzca su tamaño o su calidad antes de subirla. |
| «Escribe un enlace completo que empiece por https://…» | El enlace no es `https://` o está incompleto. | Copie la dirección completa desde el navegador. |
| «Esta empresa ya tiene una categoría con ese nombre.» | Los nombres no se repiten dentro de una empresa, sin importar mayúsculas. | Use otro nombre o edite la categoría existente. |
| Una foto subida no se ve. | Falta el enlace `public/storage` en el servidor. | Pida a TI revisar `docs/despliegue.md` §1.18. |
| Un producto agregado no sale en el inicio. | Está **Oculto** (todo producto nuevo lo está), la empresa está inactiva o la cuenta con la que mira el inicio es de otra empresa. | Lea el aviso debajo del producto en Catálogos, pulse **Publicar** y mire el inicio con una cuenta de esa empresa. |

## 12. Panel gerencial

El inicio de las personas de la gerencia muestra el bloque «Panel gerencial» («Solo Gerencia»), con las cifras del mes en curso de su empresa: venta neta, ganancia bruta y margen, cartera total, cartera por rango y top 5 de vendedores. Las cifras vienen de «Bases de datos SAP» (https://basessap.segurexlatam.net). Mientras esa conexión no esté configurada, el bloque muestra las cifras que publica el robot (§12.3). La instalación está en `docs/despliegue.md` §1.19 y §1.24; el formato de las cifras publicadas, en `docs/api.md` §8.

### 12.1 Quién lo ve

- Solo las cuentas con el rol **Gerencia** de esa misma empresa. Ningún otro rol lo abre, tampoco súper administrador ni administrador.
- El rol sale del grupo de seguridad `APP-PortalGerencia` del inquilino de la empresa. No se asigna a mano: en **Administración › Roles** la columna **Gerencia** no tiene acceso a ninguna sección de Administración.
- Una persona con cuentas vinculadas (§8) ve el panel solo cuando la cuenta activa es de una empresa en cuyo grupo está.
- Cada persona ve solo la empresa de la cuenta con la que entró. Para ver la otra empresa, debe cambiar de cuenta.

### 12.2 Configurar una empresa (solo súper administrador)

1. Pida a TI de la empresa que cree el grupo de seguridad `APP-PortalGerencia` en su inquilino y agregue a la gerencia.
2. En **Administración › Empresas** › la empresa › **Microsoft 365**, pegue el **Object ID** del grupo en **Grupo de Gerencia** y pulse **Guardar**. El portal acepta solo un Object ID (GUID), nunca el nombre del grupo. Cambiarlo pide confirmar con Microsoft, como cambiar el inquilino, y la cuenta de emergencia no puede hacerlo. El cambio queda en Auditoría.
3. Las personas del grupo reciben el rol la próxima vez que entran con Microsoft.

Para quitar el panel a toda la empresa, borre el **Grupo de Gerencia** y guarde: se cierra de inmediato.

### 12.3 El token del robot (solo súper administrador)

Con la conexión a Bases SAP configurada (`docs/despliegue.md` §1.24), el bloque no usa estas cifras y el token queda como respaldo. En **Administración › Integraciones › Nuevo token**, marque `kpis:write` y elija la **Empresa de las cifras**. Ese token solo puede reemplazar las cifras de esa empresa; para otra empresa, cree otro token. En la ficha de un sistema, **Panel gerencial › Empresa de las cifras** permite cambiarla. Dar `kpis:write` o cambiar la empresa pide confirmar con Microsoft; quitar el permiso es un clic.

- **Revocar** el token borra las cifras que publicó: el panel de esa empresa queda vacío hasta que otro token las publique.
- Cada publicación queda en **Auditoría** (filtro **API**) como «Publicó las cifras del panel gerencial de la empresa …», con el número de cifras. Los valores nunca quedan en Auditoría.

### 12.4 Problemas frecuentes

| Qué pasa | Por qué | Qué hacer |
|---|---|---|
| Una persona de la gerencia no ve el panel. | No está en `APP-PortalGerencia` de su empresa, el grupo es de Microsoft 365 y no de seguridad, el **Grupo de Gerencia** está vacío o tiene otro Object ID, o no ha vuelto a entrar desde que la agregaron. | Revise el grupo en Entra y el Object ID en la empresa. Pida a la persona cerrar sesión y entrar de nuevo con Microsoft. |
| El panel muestra cifras viejas. | Con Bases SAP: el robot de Bases SAP no cargó esta noche. Sin Bases SAP: el robot no publicó anoche. | Con Bases SAP, pulse **Actualizar ventas y cartera** y mire «Datos actualizados a las …». Sin Bases SAP, revise en Auditoría (filtro **API**) la última publicación y avise al responsable del robot. |
| Dice «No pudimos leer las cifras de SAP». | Bases SAP no respondió o falla la conexión de solo lectura. | Espere un minuto y recargue la página. Si sigue igual, revise `docs/despliegue.md` §1.24 y `storage/logs`. |

### 12.5 Qué significa cada cifra

- **Venta neta del mes:** suma de las ventas del mes en curso, por fecha de contabilización (hora de Bogotá). Las notas de crédito restan, y un documento anulado se compensa con su anulación, como en SAP.
- **Ganancia bruta y margen:** la ganancia bruta es la suma de las líneas de venta. El margen es la ganancia bruta entre la venta neta, calculado solo sobre las líneas que traen ganancia bruta. El aviso de cobertura dice sobre qué parte de la venta neta se calculó el margen.
- **Cartera total:** saldo de toda la cartera de la empresa.
- **Cartera por rango:** «Sin vencer» y los rangos de 0–30, 31–60, 61–90, 91–120, 121–150, 151–180 y más de 180 días. Su suma es el saldo total. Un rango con saldo a favor dice «Saldo a favor» y no lleva barra.
- **Top 5 vendedores del mes:** los cinco de mayor venta neta del mes en la empresa. Las ventas sin vendedor aparecen como «Sin vendedor».
- **Historial:** las ventas empiezan el 25 de octubre de 2026. Por ahora no hay comparaciones con meses anteriores.

### 12.6 Actualizar ventas y cartera

- El botón pide a Bases SAP datos nuevos de ventas y de cartera de la empresa de la cuenta. Lo puede pulsar quien ve el panel. El portal limita las pulsaciones a 6 por minuto.
- Mientras Bases SAP responde, la página muestra el estado de la petición. El estado se actualiza al recargar la página; no se actualiza solo.
- Cuando las dos peticiones terminan, el portal vuelve a leer las cifras. Si solo una de las dos fue aceptada, el portal no la da como actualizada.
- «Datos actualizados a las HH:MM» muestra la hora más antigua de la última actualización de ventas y de cartera. No aparece si Bases SAP no informa la hora.
- El robot de Bases SAP carga cada noche a las 02:00.

## 13. Estado de TI
| El robot recibe `403`. | El token no tiene `kpis:write`, no tiene empresa o la llamada viene de una IP que no está en su lista. | Revise el sistema en **Integraciones**. |

## 13. Estado de TI

**Administración › Estado de TI** registra los servicios de cada empresa que TI reporta a mano, por ejemplo el correo, internet, la VPN o la telefonía. Junto con las apps que están en mantenimiento o con fallas, forman el bloque «Estado de TI» del inicio: de un vistazo, cada persona sabe si algo está fallando para **su** empresa y tiene el enlace «Reportar un problema». El súper administrador y el administrador del portal administran los servicios de todas las empresas. El **editor de anuncios** (decisión del 3 de noviembre de 2026) administra solo los de **su propia empresa**, igual que sus anuncios. Gerencia no ve esta pantalla. La instalación está en `docs/despliegue.md` §1.21.

El bloque aparece en **Mi día** del inicio de cada persona con empresa activa (sección 7.2).

### 13.1 De dónde sale el estado

| Qué se muestra | De dónde sale |
|---|---|
| Apps **en mantenimiento** | El **Estado** de la app en **Aplicaciones** (con su mensaje y su hora de fin, si la tiene). |
| Apps **con fallas** | Lo que reporta otro sistema por la API, mientras el reporte esté vigente (Configuración › **Quitar «Con fallas» después de (horas)**). |
| **Servicios** con fallas o fuera de servicio | Esta pantalla. |

Cada persona ve solo las apps que puede abrir y solo los servicios de la empresa de la cuenta con la que entró. Con cuentas vinculadas (§8), al cambiar de empresa cambia también el estado.

El estado general del bloque es el peor de todos:

- **Todo funciona con normalidad**: ninguna app en mantenimiento o con fallas y ningún servicio con problemas.
- **Algunos servicios tienen fallas**: un servicio **Con fallas**, una app reportada con fallas parciales o una app en mantenimiento.
- **Hay servicios fuera de servicio**: un servicio **Fuera de servicio** o una app reportada como caída.

### 13.2 Elegir la empresa

Arriba, en **Servicios de**, elija la empresa. Cada empresa tiene sus propios servicios; no se comparten. La dirección de la página recuerda la empresa elegida (`?empresa=`).

El editor de anuncios solo ve su propia empresa en la lista. Si abre la página con `?empresa=` de otra empresa, el portal responde «Acceso denegado» (403). Un editor de anuncios sin empresa no puede abrir esta pantalla.

### 13.3 Servicios

Pulse **Nuevo servicio** (o el lápiz de un servicio para editarlo) y complete:

| Campo | Qué poner |
|---|---|
| **Nombre** | Obligatorio, hasta 80 caracteres. No puede repetirse dentro de la misma empresa, sin importar mayúsculas ni tildes («Telefonía» y «telefonia» son el mismo). Sí puede repetirse en otra empresa. |
| **Estado** | **Operativo**, **Con fallas** o **Fuera de servicio**. Un servicio nuevo empieza **Operativo**. |
| **Mensaje** | Opcional, hasta 160 caracteres, sin formato. Por ejemplo «Lento en la sede norte» o «Microsoft 365 no responde». Solo se muestra cuando el servicio no está operativo. |

- Un servicio **Operativo** no aparece en el inicio: el bloque muestra solo lo que tiene problemas. Los servicios **Fuera de servicio** van primero y luego los que tienen **Con fallas**; dentro de cada grupo, en el orden de esta pantalla.
- Las flechas (**Subir** / **Bajar**) cambian ese orden.
- Cuando el problema se resuelva, edite el servicio y póngalo **Operativo**. El estado no vence solo.
- **Borrar** (papelera) elimina el servicio. No se puede deshacer.
- El estado de las apps no se cambia aquí: use **Aplicaciones** (§2.2) para ponerlas en mantenimiento.

### 13.4 «Reportar un problema»

Lleva al mismo lugar que el botón **Soporte TI** (Gestor TI), con la empresa de la persona. Usa la **Dirección de soporte TI** de **Configuración**; si está vacía, el bloque no muestra el enlace.

### 13.5 Auditoría

Cada cambio queda en **Auditoría**: quién creó, cambió, ordenó o borró un servicio de TI y qué campos cambiaron («Nombre», «Estado», «Mensaje», «Posición», «Empresa»), con los estados en español.

### 13.6 Problemas frecuentes

| Qué pasa | Por qué | Qué hacer |
|---|---|---|
| «Esta empresa ya tiene un servicio con ese nombre.» | Los nombres no se repiten dentro de una empresa, sin importar mayúsculas ni tildes. | Use otro nombre o edite el servicio existente. |
| Un servicio arreglado sigue apareciendo con fallas. | El estado de un servicio no vence solo. | Edítelo y póngalo **Operativo**. |
| Una app sigue «Con fallas» en el bloque. | El sistema que la reporta no ha enviado un reporte operativo y el reporte aún no vence. | Espere a que venza o, en **Aplicaciones**, limpie las fallas reportadas de la app. |
| No aparece «Reportar un problema». | Falta la **Dirección de soporte TI** en Configuración. | Pida al súper administrador que la configure. |
| Un editor de anuncios recibe «Acceso denegado» en Estado de TI. | La dirección tiene `?empresa=` de otra empresa, o su cuenta no tiene empresa. | Abra **Estado de TI** desde el menú, sin `?empresa=`. Si sigue igual, revise la empresa de la cuenta. |

## 14. Avisos en el celular

Los anuncios más importantes pueden llegar al celular como notificación. Lo decide quien publica: solo los anuncios guardados con la casilla **Enviar al celular** envían un aviso. Nada más del portal envía avisos (ni tareas ni estado de TI). La instalación está en `docs/despliegue.md` §1.22: mientras TI no configure las llaves, la casilla y el control de la cuenta no aparecen.

### 14.1 Activarlos en un dispositivo (cada persona)

1. En el portal, abra **Cuentas vinculadas** (`/cuenta`) desde el inicio y busque **Avisos en el celular**.
2. Toque **Activar en este dispositivo** y acepte el permiso de notificaciones del navegador.
3. Se activa por dispositivo: hágalo en cada celular o computador donde quiera recibirlos. **Desactivar en este dispositivo** los quita solo de ese equipo.

- **iPhone y iPad:** solo con iOS 16.4 o posterior y con el portal instalado en la pantalla de inicio (Safari › Compartir › «Agregar a inicio»). Abra el portal desde ese ícono y actívelos ahí.
- Si el navegador dice que las notificaciones están bloqueadas, hay que permitirlas para el portal en los ajustes del navegador.
- El dispositivo recibe los avisos de la cuenta con la que se activó o se abrió `/cuenta` por última vez. Con cuentas vinculadas (§8), cada aviso llega solo a los dispositivos de la cuenta que ve el anuncio.
- **Cerrar sesión** borra lo que el navegador guardó del portal y la suscripción de ese navegador: el siguiente que use el equipo no recibe los avisos de la persona anterior. Al volver a entrar hay que activarlos de nuevo.
- Si TI cambia las llaves de los avisos, basta con abrir `/cuenta` en cada dispositivo: el portal los activa de nuevo solo.
- **Si la cuenta no entra al portal en 90 días deja de recibir avisos**, y el portal olvida sus dispositivos esa noche. Al volver a entrar, hay que activarlos de nuevo.

### 14.2 Enviar un anuncio al celular (quien publica)

En **Administración › Anuncios**, al crear o editar un anuncio, marque **Enviar al celular** y guarde. Pueden hacerlo las mismas personas que pueden publicar ese anuncio (administradores, y editores de anuncios para su empresa). El cambio queda en Auditoría como «Enviar al celular».

- **Cuándo sale:** cuando el anuncio está publicado. Uno programado sale al llegar su fecha «Desde»; uno retirado o vencido no sale.
- **A quién:** a los dispositivos de las personas que ven el anuncio en el inicio (las de sus empresas) y activaron los avisos, si su empresa está activa y entraron al portal en los últimos 90 días. Nunca a la cuenta de emergencia.
- **Qué dice:** el título, el comienzo del texto (unos 140 caracteres) y el ícono de la empresa. Al tocarlo se abre el anuncio en el portal. No lleva datos de la persona.
- **Una sola vez por dispositivo.** Guardar otros cambios no lo envía de nuevo. Un dispositivo que se activa después de que el aviso ya salió no lo recibe. Si desmarca, guarda, vuelve a marcar y guarda, solo lo reciben los dispositivos que aún no lo tenían.
- Úselo solo para lo importante: si llegan muchos avisos, la gente los desactiva.

### 14.3 Problemas frecuentes

| Qué pasa | Por qué | Qué hacer |
|---|---|---|
| No aparece **Enviar al celular** ni **Avisos en el celular**. | Faltan las llaves VAPID en el servidor. | TI sigue `docs/despliegue.md` §1.22. |
| En un iPhone dice que el navegador no puede recibir avisos. | Se abrió en Safari sin instalar, o el iOS es anterior a 16.4. | Instale el portal en la pantalla de inicio y actívelos desde ese ícono. |
| Una persona no recibió el aviso. | No activó los avisos en ese dispositivo, su cuenta no ve el anuncio, el anuncio todavía no está publicado, o el dispositivo estuvo apagado o sin conexión más de 12 horas. | Revise que el anuncio esté publicado para su empresa y pídale que active los avisos en `/cuenta`. |
| Dejaron de llegar avisos a todos. | TI cambió las llaves VAPID: las suscripciones anteriores dejan de servir. | Cada persona abre `/cuenta` en cada dispositivo: el portal los activa de nuevo solo. |

## 15. Asistente del portal

El **Asistente** (`/asistente`) responde preguntas en lenguaje natural sobre lo que la persona ya ve en el portal con su cuenta activa. Usa Claude, de Anthropic, a través de su API. Está apagado hasta que TI lo instale (`docs/despliegue.md` §1.23) y un súper administrador lo encienda (§15.4). El diseño está en `odd/tasks/asistente.md`.

### 15.1 Qué puede hacer

Lee, solo con la cuenta activa y su empresa, lo mismo que esa cuenta ve en el portal, con las mismas reglas de las páginas:

- **Anuncios:** los recientes (como `/anuncios`), los que piden **Confirmar lectura** y aún no se han confirmado, y el texto completo de uno.
- **Próximas fechas:** festivos de Colombia, eventos de la empresa y fechas que se repiten cada año.
- **Cumpleaños y aniversarios:** como en **Mi día** (§9.6): solo los cumpleaños de quienes eligieron mostrarlos, sin el año.
- **Personas:** el directorio de la empresa, como `/personas` (§9).
- **Apps:** las que la cuenta puede abrir, con su enlace del portal.
- **Tareas y aprobaciones:** las pendientes de la app de tareas y aprobaciones.
- **Estado de TI:** si algo está fallando para la empresa (§13).

Usa las mismas consultas del conector de Claude (§10), pero solo con la cuenta activa: no lee las cuentas vinculadas. Para preguntar por otra empresa, la persona cambia de empresa en el encabezado (§8).

Las respuestas solo hacen clic en enlaces del propio portal. Cualquier otro enlace o marca que escriba el modelo se muestra como texto.

### 15.2 Lo que no puede hacer

- No publica, no confirma lecturas, no completa tareas, no aprueba ni cambia ningún dato. Para eso da el enlace del portal.
- No ve nada que la cuenta no vea en el portal, ni el celular personal, el año de nacimiento o el cumpleaños de quien no lo muestra.
- No guarda las conversaciones: viven solo en la sesión del navegador y se borran al cerrar sesión, al cambiar de empresa o con **Nueva conversación**.
- Una conversación admite hasta 10 preguntas (`PORTAL_ASSISTANT_CONVERSATION_TURNS`). Al llegar, la página dice que está llena y ofrece **Nueva conversación**: el portal nunca borra ni resume preguntas anteriores (§15.7). Si cambian los permisos de la persona o la configuración del asistente, la conversación vuelve a empezar y la página lo avisa.
- Cada persona tiene un límite de preguntas por día (40 por defecto, `PORTAL_ASSISTANT_DAILY_QUESTIONS`), contado desde la medianoche de Bogotá. Al llegar al límite, la página lo dice y no llama al modelo.
- El portal tiene un presupuesto mensual en dólares para todos (§15.7). Al alcanzarlo, la página dice «El asistente alcanzó el límite de uso de este mes. Vuelve a estar disponible el 1.º del próximo mes.»

Las respuestas las genera un modelo de lenguaje y pueden tener errores. La página lo recuerda: los datos importantes se revisan en el portal.

### 15.3 Borradores de anuncios (editores)

Quien hoy puede crear anuncios (súper administrador, administrador del portal y editor de anuncios, §2.4 y §2.6) puede pedirle al asistente que redacte uno, por ejemplo: «Redacta un anuncio sobre la pausa activa de hoy a las 3 p. m.».

1. El asistente **solo propone**: el borrador aparece en la página, en un formulario con **Título**, **Texto** y **Lectura obligatoria**. No se guarda nada todavía.
2. La persona lo revisa y lo corrige. Valen las mismas reglas del editor: título de una línea de hasta 120 caracteres y texto de hasta 280.
3. Para publicarlo, marca **Revisé el anuncio y quiero publicarlo ahora para …** y pulsa **Publicar**. Sin esa casilla no se publica.
4. Se publica para la empresa de la cuenta activa, desde ese minuto, sin fecha de fin, sin fijar, sin imagen, sin correo a la lista y sin aviso al celular. Para cambiar cualquiera de esas opciones, edítelo después en **Administración › Anuncios**.
5. **Descartar borrador** lo borra de la sesión.

Publicar pasa por las mismas reglas de permisos del editor de anuncios: si la persona perdió el rol, recibe un error y no se publica nada. El texto de los anuncios, eventos o tareas que lee el asistente nunca puede publicar nada por sí solo: como mucho, deja un borrador que la persona debe revisar y confirmar.

### 15.4 Encenderlo y apagarlo (súper administrador)

El asistente funciona solo si están encendidos los dos:

- `PORTAL_ASSISTANT_ENABLED=true` en el servidor (TI, `docs/despliegue.md` §1.23). Apagado, el asistente está apagado aunque Administración diga otra cosa.
- **Administración › Configuración › Asistente del portal › Mostrar el asistente a las personas.** Se aplica al instante, sin **Guardar cambios**. Empieza **apagado**: alguien tiene que encenderlo, porque cada pregunta tiene un costo y envía a Anthropic los datos del portal que la respuesta necesita.

Mientras está apagado, `/asistente` responde 404 y el enlace **Asistente** no aparece. Encendido, aparece en la barra de las páginas secundarias (junto al logo) y en el menú de la cuenta del inicio.

La tarjeta muestra el modelo de cada rol (personas que preguntan, editores de anuncios y respaldo), el gasto del mes frente al presupuesto y los límites, y avisa en rojo si falta `PORTAL_ASSISTANT_ENABLED` o `ANTHROPIC_API_KEY` en el servidor o si se alcanzó el presupuesto. Sin la llave, la página dice «El asistente no está disponible en este momento» y no envía nada. El presupuesto y los modelos no se cambian aquí: los cambia TI en el servidor (`docs/despliegue.md` §1.23).

### 15.5 Auditoría y privacidad

- Cada pregunta deja una línea en **Auditoría › Seguridad** (§2.8) con las herramientas que usó, el modelo, los tokens (de entrada, leídos y escritos en caché, y de salida), su costo en dólares y si el modelo no quiso responder, respondió el de respaldo, la respuesta se cortó o falló. **Nunca** la pregunta, la respuesta ni los datos que leyó (Ley 1581 de 2012: solo lo necesario).
- Lo que el modelo necesita para responder (la pregunta, la conversación de la sesión y los resultados de las herramientas) viaja a la API de Anthropic. No pregunte por datos que no deban salir del portal.
- Para ver el uso de una persona, filtre **Seguridad** por su nombre o correo.

### 15.6 Problemas frecuentes

| Qué pasa | Por qué | Qué hacer |
|---|---|---|
| No aparece **Asistente** y `/asistente` da 404. | Está apagado en Configuración o en el servidor. | Encienda el interruptor (§15.4) y revise con TI `PORTAL_ASSISTANT_ENABLED`. |
| La página dice «El asistente no está disponible en este momento». | Falta `ANTHROPIC_API_KEY` en el servidor. | TI sigue `docs/despliegue.md` §1.23. |
| «El asistente no pudo responder en este momento». | La API no respondió a tiempo, rechazó la llave o llegó a su límite. La línea de Auditoría dice el motivo (`timeout`, `auth`, `rate_limited`...). | Intente de nuevo en unos minutos. Si sigue con `auth` o `connection`, avise a TI. |
| «El asistente alcanzó el límite de uso de este mes». | Se gastó el presupuesto mensual. | Vuelve el 1.º del mes siguiente (hora de Bogotá). TI puede subir `ASSISTANT_MONTHLY_BUDGET_USD`. |
| «Esta conversación está llena». | Llegó a 10 preguntas. | Pulse **Nueva conversación**. |
| «Llegaste al límite de 40 preguntas de hoy». | La persona usó sus preguntas del día. | Se renueva a medianoche (hora de Bogotá). TI puede cambiar el límite. |
| El asistente dice que no encuentra algo que la persona ve. | Mira solo la cuenta activa, o el dato es de otra empresa. | Cambie de empresa en el encabezado y pregunte de nuevo. |

### 15.7 Modelos, consumo de tokens y presupuesto

**Un modelo por rol**, fijo durante toda la conversación:

| Quién | Modelo | Precio por millón de tokens (entrada / salida) |
|---|---|---|
| Personas que solo preguntan | Claude Haiku 5.5 | US$ 0,10 / US$ 0,50 |
| Editores de anuncios | Claude Sonnet 5.5 | US$ 2 / US$ 10 |
| Respaldo, solo si el modelo no quiere responder | Claude Opus 5.5 | US$ 4 / US$ 20 |

El respaldo repite la pregunta como una petición nueva, con la conversación en texto: no conoce el razonamiento anterior del primer modelo. La conversación sigue después con su modelo de siempre.

**Cómo ahorra tokens:**

- Las instrucciones y las herramientas son las mismas para todos y quedan en la caché de la API; leer de la caché cuesta una fracción de la entrada normal. El nombre, la empresa y la fecha van en cada pregunta, no en las instrucciones.
- La conversación solo crece: el portal reenvía lo anterior tal cual, y la API lo lee de la caché. Por eso no se recorta: cuando se llena, se empieza una nueva.
- Cada herramienta devuelve pocas filas (por ejemplo, 5 anuncios recientes o 30 apps) y se le pide al modelo que responda corto.
- Las preguntas se responden en el momento: no se usan lotes.

**Presupuesto del mes:** 20 dólares por defecto para todo el portal (`ASSISTANT_MONTHLY_BUDGET_USD`, en el servidor), contados desde el día 1 a la medianoche de Bogotá. Al 80 % y al 100 % los súper administradores reciben un correo, una vez por umbral y mes. Al 100 % el asistente deja de responder hasta el mes siguiente, también a mitad de una pregunta larga. Una pregunta tiene además un tiempo máximo (90 segundos): si se pasa, la página dice «La respuesta tardó demasiado; intenta de nuevo.» La consola de Anthropic tiene además su propio límite de gasto, como segunda barrera (TI, `docs/despliegue.md` §1.23).

**Reporte:** TI puede ver el consumo por día con `php artisan portal:assistant-usage --days=7` (tokens, aciertos de caché y costo por día, separados entre preguntas y borradores, y el gasto del mes).

### 15.8 Otros proveedores (DeepSeek)

TI puede hacer que un rol use otro proveedor en lugar de Anthropic, por ejemplo DeepSeek (`docs/despliegue.md` §1.23, punto 12). Las herramientas, los permisos y la regla del borrador son los mismos.

- **Antes de activarlo:** se ha informado que la API propia de DeepSeek guarda los datos en China. Usarla con datos de empleados necesita una revisión legal de la transferencia internacional (Ley 1581 de 2012). Mientras algún rol use un proveedor que no es Anthropic, **Configuración › Asistente del portal** lo advierte en rojo: «Este proveedor procesa los datos fuera de Anthropic; revisa la Ley 1581 (transferencia internacional) antes de activarlo.»
- **Lo que se pierde:** la caché del prompt de Anthropic, el razonamiento adaptativo con esfuerzo y el historial con razonamiento preservado solo existen con Anthropic.
- La tarjeta de Configuración muestra el proveedor y el modelo de cada rol. El presupuesto del mes suma todos los proveedores.

### 15.9 Proveedor secundario

Si Anthropic falla (sin saldo, llave inválida, límite de peticiones, sobrecarga o sin conexión) y TI configuró un proveedor secundario (por ejemplo DeepSeek, `docs/despliegue.md` §1.23, punto 13), la conversación sigue en el secundario:

- La página muestra «Respondiendo con el proveedor secundario.» La conversación se queda allí hasta que la persona empiece una **Nueva conversación**.
- El secundario recibe solo el texto de las preguntas y respuestas anteriores: no conoce el razonamiento del primer modelo.
- Tras un error de saldo o de llave, el portal deja de probar Anthropic durante 30 minutos y avisa por correo a los súper administradores, una vez por espera: «Anthropic sin saldo o llave inválida; el asistente usa el proveedor secundario.»
- Un error del propio portal (una petición mal formada) o el presupuesto del mes alcanzado nunca pasan al secundario.
- Si los dos proveedores fallan, la página dice «El asistente no está disponible en este momento.»
- En Auditoría › Seguridad: «El asistente pasó al proveedor secundario · de anthropic:claude-haiku-5-5 a deepseek:deepseek-chat · motivo: billing», y las preguntas respondidas allí terminan en «· respondió el proveedor secundario».
- **Ley 1581:** con DeepSeek como secundario, una falla de Anthropic envía a DeepSeek los datos de empleados que la respuesta necesita. Necesita la misma revisión legal de §15.8 antes de configurarlo.

## 16. Mercados

**Administración › Mercados** decide qué ve cada empresa en la banda «Mercados» del inicio, debajo del encabezado. La banda tiene tres partes, en este orden:

1. **Indicadores para todos:** dólar (TRM), euro, petróleo Brent, tasa de política del Banco de la República y COLCAP. Llegan solos y no se pueden quitar.
2. **Insumos automáticos** que elija aquí para cada empresa. También llegan solos, una vez al día.
3. **Precios ingresados a mano** de esa empresa, por ejemplo cotizaciones de proveedores.

El súper administrador y el administrador del portal administran todas las empresas. El **editor de anuncios** administra solo **su propia empresa**, igual que Estado de TI (§13). Gerencia no ve esta pantalla. La instalación (la llave de FRED y la primera carga) está en `docs/despliegue.md` §1.16.

### 16.1 Elegir la empresa

Arriba, en **Mercados de**, elija la empresa. Cada empresa tiene sus propios insumos y precios; no se comparten. La dirección de la página recuerda la empresa elegida (`?empresa=`). Como en Estado de TI, un editor de anuncios que abre la página con `?empresa=` de otra empresa recibe «Acceso denegado» (403).

### 16.2 Insumos que ve esta empresa

Marque las casillas de los insumos que la empresa debe ver y pulse **Guardar insumos**. Sin ninguno marcado, la empresa ve solo los indicadores para todos. Cada casilla dice la unidad, cada cuánto llega el dato y qué mide.

| Insumo | Qué es | Cada cuánto llega |
|---|---|---|
| **Zinc**, **Cobre**, **Aluminio** (US$/t) | Precio internacional en dólares por tonelada, del Fondo Monetario Internacional. Es un precio real. | Mensual, con unos dos meses de rezago: en noviembre se ve el dato de septiembre. |
| **Latón (índice)**, **Acero (índice)** | Índices de precios al productor de EE. UU. (BLS). **No son precios**: valen 100 en un año base y muestran cuánto subió o bajó el precio frente al mes anterior. | Mensual, con unos dos meses de rezago. |
| **Cloro y soda (índice)**, **Resinas plásticas (índice)**, **Envases plásticos (índice)** | Igual que los anteriores: índices de precios al productor de EE. UU., para esos productos. | Mensual, con unos dos meses de rezago. |

- En la banda, un índice muestra su nivel (por ejemplo «312,46») y su variación del mes en porcentaje; lo que importa es la flecha y el porcentaje, no el número.
- Una serie mensual muestra el mes del dato («sep 2026»), no el día.
- Sugerencia de partida: Segurex con zinc, cobre, aluminio, latón y acero; SDC con cloro y soda, resinas y envases plásticos. Es solo una sugerencia: el portal no decide por empresa.
- Los insumos automáticos necesitan la llave de FRED en el servidor. Sin ella, no llegan datos y la banda no los muestra, aunque estén marcados.

### 16.3 Precios ingresados a mano

Para precios reales que ninguna fuente gratuita publica: soda cáustica, cloro, hipoclorito, PET, HDPE, latón o acero terminado. Pulse **Nuevo precio** (o el lápiz de un precio para editarlo) y complete:

| Campo | Qué poner |
|---|---|
| **Insumo** | Obligatorio, hasta 40 caracteres, por ejemplo «Soda cáustica». Use **siempre el mismo nombre** para el mismo insumo: así la banda compara cada precio con el anterior. Si escribe un nombre que ya existe con otras mayúsculas o tildes («soda caustica»), el portal usa el que ya estaba («Soda cáustica»). |
| **Valor** | Obligatorio, mayor que cero, hasta cuatro decimales. Como se escribe en Colombia: el punto separa los miles y la coma los decimales. «4.200,50», «4200,50» y «4.200» valen. Un punto que podría ser decimal («4.2», «1,234.5») no se adivina: el portal pide «Usa coma para los decimales, por ejemplo 4.200,50.». La banda y la lista muestran los decimales que escribió (dos como mínimo), por ejemplo «$0,1234/kg». |
| **Unidad** | Pesos por kilo, pesos por unidad, pesos por tonelada, dólares por kilo o dólares por tonelada. |
| **Fecha del precio** | Obligatoria: el día de la cotización, hoy o antes, nunca futura, y de los últimos 400 días como máximo (la banda no lee precios más viejos). Al crear un precio, empieza con la fecha de hoy. |
| **Fuente** | Opcional, hasta 80 caracteres, por ejemplo «Cotización Brenntag». Se ve en esta pantalla, no en la banda. |

- La lista muestra los 50 precios más recientes de la empresa, del más nuevo al más viejo.
- **En la banda** aparece, después de los indicadores y los insumos, el **último precio de cada insumo** con su fecha («Soda cáustica $4.200,00/kg ▲ 2,44 % 3 nov»). La flecha compara con el precio anterior del mismo insumo: verde si subió, roja si bajó. Si el anterior estaba en otra unidad, no se compara. Los precios de más de 400 días no se muestran.
- **La banda muestra hasta 12 precios manuales**, uno por insumo: los de los 12 insumos cuyo último precio se cargó o se cambió más recientemente, ordenados por nombre. Los demás siguen guardados y vuelven a la banda cuando se les carga un precio nuevo.
- Dos precios del mismo insumo con la misma fecha: la banda muestra el que se cargó de último. Dos nombres que solo cambian en mayúsculas o tildes («Soda Cáustica» y «soda caustica») son el mismo insumo.
- **Borrar** (papelera) pide confirmación y elimina ese precio. No se puede deshacer. Si borra el último precio de un insumo, la banda vuelve a mostrar el anterior.
- Un precio cargado o cambiado se ve en el inicio en la siguiente carga de la página.

### 16.4 Auditoría

Cada cambio queda en **Auditoría**:

- los insumos elegidos, como «Cambió la empresa …» con el campo **Insumos de Mercados** antes y después;
- cada precio, como «Creó / Cambió / Borró el precio manual «Soda cáustica»», con **Nombre**, **Unidad**, **Valor**, **Fecha**, **Fuente** y **Empresa**.

### 16.5 Problemas frecuentes

| Qué pasa | Por qué | Qué hacer |
|---|---|---|
| Un insumo marcado no aparece en la banda. | Todavía no hay datos: falta la llave de FRED o la primera carga. | Pida a TI revisar `docs/despliegue.md` §1.16. |
| El insumo muestra un mes de hace dos meses. | Así publica la fuente. | Nada: es normal. Para un precio del día, cárguelo a mano. |
| Un precio a mano aparece dos veces en la banda. | Se escribió con dos nombres distintos («Soda» y «Soda cáustica»). | Edite los precios para que usen el mismo nombre. |
| La flecha de un precio a mano no aparece. | Es el primer precio de ese insumo, o el anterior estaba en otra unidad. | Nada; aparecerá con el siguiente precio en la misma unidad. |
| Un editor de anuncios recibe «Acceso denegado» en Mercados. | La dirección tiene `?empresa=` de otra empresa, o su cuenta no tiene empresa. | Abra **Mercados** desde el menú, sin `?empresa=`. |

## 17. Suplencias

Una **suplencia** dice que, entre dos fechas, una cuenta (la **suplente**) reemplaza a otra (la **titular**), por ejemplo durante unas vacaciones. Vale para todas las aplicaciones que leen las suplencias del portal (la primera es Tesorería), no para una sola. Las reglas completas están en `docs/contrato-suplencias.md` §2.

- **Una suplencia no da permisos.** Cada aplicación revisa que la suplente tenga el rol en esa empresa antes de dejarla actuar.
- **No hay motivo.** El portal no pregunta ni guarda por qué se ausenta la persona.
- **Vence sola** al llegar la fecha de fin, que no se incluye: una suplencia «hasta el 5 de enero a las 00:00» deja de valer justo a esa hora.
- **Las fechas son en hora de Bogotá.** El portal las guarda en UTC y las apps las comparan como instantes.

### 17.1 Quién puede hacer qué

| Acción | Quién |
|---|---|
| Crear, cambiar fechas y revocar | La **cuenta titular** (la persona que se va a ausentar) o un **administrador del portal** (súper administrador o administrador). |
| Renunciar | La **cuenta suplente**, sobre una suplencia donde ella es la suplente. |

- Nadie más: ni el jefe de la persona ni la suplente crean una suplencia.
- **La cuenta de emergencia no puede** crear, cambiar, revocar ni renunciar («Acceso denegado»): no tiene cuenta de Microsoft para quedar registrada. Tampoco una cuenta sin identidad de Microsoft ni una **cuenta de invitado** de otra organización (B2B): no está en el directorio (§9.3), así que no abre «Mis suplencias» ni su buscador.
- El portal lo comprueba en el servidor en cada acción, no solo escondiendo botones.

### 17.2 «Mis suplencias» (cada persona)

1. En el inicio, toque su avatar y elija **Mis suplencias** (`/suplencias`).
2. En **Nueva suplencia**, busque a la suplente por nombre, cargo, área o correo (al menos 3 letras) y pulse **Buscar**. La búsqueda mira el directorio de **todas las empresas activas** del portal: la suplente puede ser de otra empresa. Aparece aunque nunca haya entrado al portal; muestra solo nombre, cargo, área, empresa y correo, hasta 10 personas (§9.4).
3. Elija a la persona, escriba **Desde** y **Hasta (sin incluir)** en hora de Bogotá y pulse **Crear suplencia**.
4. Si se ausenta de varias cuentas (por ejemplo, Segurex y Derivados), son **varias suplencias, una por cuenta**: cambie de empresa en el encabezado (§8.3) y créela también desde la otra cuenta. Vincular cuentas no deja crear una suplencia para la otra.

La página muestra dos listas, cada una con su estado (ícono y palabra: **Programada**, **Vigente**, **Vencida** o **Revocada**):

- **Te suplen:** las suplencias donde usted es la titular, con **Cambiar fechas** y **Revocar** mientras no hayan terminado.
- **Suples a:** las suplencias donde usted es la suplente, con **Renunciar** mientras no hayan terminado.

Cada lista muestra las 50 más recientes.

### 17.3 Cambiar fechas, revocar y renunciar

- **Cambiar fechas:** solo se cambian el inicio y el fin. Para cambiar la suplente, revoque la suplencia y cree otra. Si cambia el inicio, no puede quedar en el pasado; acortar una suplencia que ya empezó sí se puede, si el nuevo fin sigue en el futuro. El fin nunca puede quedar en el pasado. Una suplencia revocada o vencida no se cambia («Acceso denegado»).
- **Revocar** (la titular o un administrador) y **Renunciar** (la suplente) piden confirmación, porque **no se pueden deshacer**: si hace falta otra vez, se crea una suplencia nueva. Una suplencia vencida o revocada no admite renuncia: ya no hay nada que dejar.

### 17.4 Lo que el portal rechaza

| Mensaje | Por qué |
|---|---|
| «La suplente no puede ser la misma cuenta titular.» | Nadie se suple a sí mismo. |
| «La suplente es otra cuenta de la misma persona titular: elige a otra persona.» | Las cuentas vinculadas de una persona (§8) no se suplen entre ellas. |
| «El inicio no puede estar en el pasado.» | El inicio puede ser ahora (con 5 minutos de tolerancia) o más adelante. Al cambiar fechas, solo cuenta si cambia el inicio. |
| «El fin no puede estar en el pasado.» | Al cambiar fechas, el fin debe ser ahora (con 5 minutos de tolerancia) o más adelante, aunque el inicio no cambie. |
| «Una suplencia dura como máximo 90 días.» | Entre el inicio y el fin hay más de 90 días. |
| «La suplente no está en el directorio de ninguna empresa activa del portal.» o «Esa persona ya no está en el directorio. Búscala de nuevo.» | La persona salió del directorio de Microsoft, o su empresa se desactivó en el portal. |
| «Ya hay una suplencia activa de … para … que se cruza con esas fechas: del … al ….» | La misma titular ya tiene a la misma suplente en esas fechas. Dos suplentes distintas a la vez sí se permiten. |

### 17.5 Administración › Suplencias (súper administrador y administrador)

En **Administración › Suplencias** (`/admin/suplencias`) un administrador del portal ve todas las suplencias y crea, cambia las fechas o revoca la de cualquier persona. La cuenta de emergencia no entra. Renunciar es solo de la suplente, en «Mis suplencias».

- **Lista:** cada suplencia dice quién suple a quién, la empresa y el correo de las dos cuentas, las fechas en hora de Bogotá, quién la creó, su identificador (`dlg_…`) y el estado con ícono y palabra. Arriba, **Vigentes y programadas** (por defecto) o **Todas** (también las vencidas y las revocadas), y **Buscar titular o suplente** por nombre o correo. 25 por página.
- **Nueva suplencia:** busque y elija a la **titular** y a la **suplente** en el directorio de todas las empresas activas (al menos 3 letras), escriba **Desde** y **Hasta (sin incluir)** y pulse **Crear suplencia**. Valen las mismas reglas de §17.4.
- **Cambiar fechas** y **Revocar** aparecen en las suplencias que no han terminado. Revocar pide confirmación porque no se puede deshacer.
- Cuando un administrador crea o revoca una suplencia, el portal avisa por correo a la suplente **y a la titular** (§17.6).
- La tabla «Qué puede hacer cada rol» de **Roles** tiene la fila **Suplencias**.

### 17.6 Avisos por correo

El portal envía un correo, con la marca de la empresa de quien lo recibe:

- Al **crear** o **revocar** una suplencia, a la **suplente**.
- Si lo hizo un administrador (§17.5), también a la **titular**.
- Cuando la suplente **renuncia**, a la **titular** y a los **administradores del portal** (súper administradores, administradores y los correos de `PORTAL_SUPER_ADMIN_EMAILS`), para que nombren a otra persona. El correo a los administradores lleva a **Administración › Suplencias**.

Cambiar fechas no envía correo. Si un correo falla, la suplencia queda igual y el error queda en el registro del servidor.

### 17.7 Auditoría

Cada alta, cambio de fechas, revocación y renuncia queda en **Auditoría › Cambios**, a nombre de la cuenta que lo hizo y sobre la cuenta titular: «Creó una suplencia para Ana Pérez», «Cambió las fechas de una suplencia de …», «Revocó una suplencia de …» o «Renunció a una suplencia de …». Si la titular nunca entró al portal, la línea la nombra con su nombre y correo del directorio. **(ver cambios)** muestra **Suplencia** (el identificador `dlg_…`, el mismo que las aplicaciones guardan en su propia auditoría), **Titular** y **Suplente** con nombre y correo, y **Desde** y **Hasta** en hora de Bogotá. Al cambiar fechas muestra el antes y el después. Para ver las de una persona, búsquela por nombre o correo: aparecen las que hizo y las que son de su cuenta titular.

Las revocaciones automáticas de la sincronización del directorio (una cuenta que sale de Microsoft o una empresa desactivada, `docs/contrato-suplencias.md` §7.4) no son de una persona: no aparecen en Auditoría ni envían correo.
