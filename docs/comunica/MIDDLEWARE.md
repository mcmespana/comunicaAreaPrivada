# Pasar Lista por el middleware (comunicaMiddleware)

> Escrito el 29/10/2026 (fase 1 del plan de `comunicaMiddleware`, pasos 1a y 1b; del 1c al 1e, el 30/10: la fase entera,
> en `main`). El código está en [`inc/stic-middleware.php`](../../inc/stic-middleware.php); las consultas, en
> `comunicaMiddleware:src/reads/` (`pasar-lista.ts`, `ficha.ts`, `coordinacion.ts`, `eventos.ts`).

## Qué es

`comunicaMiddleware` (Vercel, `fra1`) lee la **base de datos del CRM** por SQL y aplica él el filtro por delegación y
papel (la base no tiene grupos de seguridad). Las pantallas de Pasar Lista le piden sus lecturas en vez de pedirlas a la
API v4.1; **si no contesta, siguen por la API como siempre** (decisión `plan-b`). De lo que se escribe, **pasar lista**
va por la cola del middleware (abajo); el resto, por la API.

Medido en la base real el 29/10/2026: las 581 relaciones de Castellón, sus 19 listas o las 216 asistencias de su evento
COM salen en décimas de segundo. Por la API, la portada eran ~9 llamadas en 5 esperas.

## Qué va por el middleware

| Cargador | Recurso | Paso |
|---|---|---|
| `sticpa_pl_groups` | `groups` | 1a |
| `sticpa_pl_all_relationships_raw` | `relations` | 1a |
| `sticpa_pl_mis_rels` (solo las de quien ha entrado) | `myRels` | 1a |
| `sticpa_pl_events_raw` | `events` | 1a |
| `sticpa_pl_event_sessions` | `eventSessions` | 1a |
| `sticpa_pl_listas_index` | `listas` | 1a |
| `sticpa_pl_event_registrations` | `eventRegistrations` | 1b |
| `sticpa_pl_session_attendances` (también la relectura de después de guardar) | `sessionAttendances` | 1b |
| `sticpa_pl_attendances_for_sessions` (y con ella las rachas) | `attendancesForSessions` | 1b |
| `sticpa_pl_ficha` (**salud y DNI**: por `/plugin/v1/sensible`) | `ficha` | 1c |
| `sticpa_pl_family_fetch` (los dos sentidos del entorno personal, y los familiares) | `familyRels`, `familyContacts` | 1c |
| `sticpa_pl_avisos` | `avisos` | 1c |
| `sticpa_pl_contact_attendance` (también la de un monitor en su ficha) | `registrationAttendances` | 1c |
| `sticpa_pl_ev_de_persona` (antes 1 + 2 consultas por inscripción) | `personEvents` | 1c |
| `sticpa_pl_monitor_ficha` (**DNI**: por `/plugin/v1/sensible`) | `monitorFicha` | 1d |
| `sticpa_pl_seguimientos` (el filtro por papel, en el middleware) | `seguimientos` | 1d |
| `sticpa_pl_ev_inscripciones` (pasar lista en un evento: el autobús) | `evInscripciones` | 1e |
| `sticpa_pl_ev_personas` (con el evento) | `evPersonas` | 1e |
| `sticpa_pl_ev_rels_de` (antes un `mis_rels` por inscrito) | `evRelaciones` | 1e |
| `sticpa_gac_grupos`, `sticpa_gac_miembros` | `gacGrupos`, `gacMiembros` | 1e |

Lo de la ficha solo sale si la persona tiene una relación de participante o monitor con la delegación de trabajo (la
regla de `sticpa_pl_persona_de_mi_delegacion()`); si no, el middleware dice 403 y el plugin lo lee por la API, que hace
sus propias comprobaciones. **Los avisos, solo los de la delegación**: por la API salían también los de otra.

La lista de monitores de coordinación (`sticpa_pl_coord_monitors`) no tiene consulta propia: sale de los grupos y las
relaciones. La ficha del monitor y sus seguimientos solo salen a quien **coordina o acompaña en la delegación por una
relación vigente** (la marca de la ficha no basta, igual que en `sticpa_pl_coord_scope` y `sticpa_pl_is_acompanante`) y
de un monitor de la delegación. De los seguimientos, solo los de la delegación y de los tipos que ese papel puede leer
según la matriz de su delegación (de serie, los de acompañamiento, solo quien acompaña), y nunca los de uno mismo. Con las claves de tipo cambiadas por filtro
(`sticpa_pl_seg_type_keys`), los seguimientos siguen por la API.

En un evento (paso 1e), todo es de un evento de la delegación. Sus inscritos pueden ser de otra: de ellos salen su
nombre, su delegación y sus relaciones (solo participante, monitor y acompañamiento), que es de donde la lista saca su
curso. Antes era una consulta a la API por inscrito; ahora es una sola lectura. La pantalla del evento son 2 peticiones al
middleware y ninguna al CRM, también la pestaña de grupos de actividad.

Con esto está toda la parte de monitores de la fase 1. De las escrituras, solo pasar lista va por el middleware (abajo).

## Lo de familias (06/11/2026)

Para que la web lea igual que la app, las lecturas de familias también van por el middleware. No se ha tocado ninguna
pantalla: el enganche está en el cliente de la API, en `getRelatedElementsForLoggedUser()` (`inc/stic-class-6.php`), que
antes de llamar al CRM pregunta a `sticpa_mw_related()`. Si el enlace es uno de estos, va al recurso `vinculo` del lote:

| Enlace (`módulo:link_field_name`) | Lo usa |
|---|---|
| `Contacts:stic_registrations_contacts` | Mis inscripciones, el calendario, la portada, Eventos («te has apuntado») |
| `Contacts:stic_payment_commitments_contacts` y `…_contacts_1` | Pagos, Forma de pago |
| `Contacts:stic_payments_contacts` | Pagos |
| `stic_Payment_Commitments:stic_payments_stic_payment_commitments` | Pagos (los de cada compromiso vivo), Forma de pago |
| `stic_Payment_Commitments:stic_payment_commitments_stic_registrations` | Pagos con tarjeta (de qué evento es) |
| `stic_Registrations:stic_registrations_stic_events` | El calendario, la portada |
| `stic_Registrations:stic_payment_commitments_stic_registrations` | La ficha de una inscripción |

Sigue por la API, sin decir nada, todo lo que no cuadre: otro enlace, un filtro u orden, otra página, un campo que el
middleware no sabe dar (la lista está en `sticpa_mw_vinculos()`, copia de `LINKS` en `comunicaMiddleware:src/reads/vinculos.ts`),
y lo de una persona que no es la de la sesión (viendo a un hijo, la sesión es el hijo; lo del tutor va por la API). El
middleware solo da lo de la persona de la sesión y lo que cuelga de algo suyo (una inscripción suya o que paga ella, un
compromiso que paga o del que es destinataria); lo demás es 403 y el plugin lo lee por la API.

Va sin delegación de trabajo (es de la persona): sirve a familias que no son de ningún equipo. Una diferencia buscada: el
id del compromiso de un pago (`stic_paymebfe2itments_ida`), que por la API llega vacío, aquí llega puesto; el plugin ya
lo rellenaba él preguntando por la relación, así que da lo mismo (el modo comparar no lo mira). Para comprobarlo con datos
reales: **`?mw_comparar=familias`** en cualquier pantalla, entrando como una familia, compara cada uno de estos enlaces
por los dos lados (y lo que cuelga de sus tres primeras inscripciones y compromisos); `?mw_comparar=1` lo incluye junto a
lo de Pasar Lista. Pruebas: `tests/MiddlewareFamiliasTest.php` y, en el
middleware, `test/mariadb-famweb.test.ts`.

**Los eventos (06/11/2026).** También salen del middleware la lista de eventos de la ventana (Eventos y el calendario:
`getRecordsModule('stic_Events', sticpa_events_window_filter(), …)`, recurso `eventosVentana`) y la ficha de un evento
(`getRecordDetail($id, 'stic_Events', …)`, recurso `evento`). Enganche en el cliente de la API, como lo de arriba:
`sticpa_mw_events_window()` y `sticpa_mw_record_detail()`. Son eventos de todas las delegaciones, igual que por la API: la
audiencia la sigue poniendo el plugin. Va por la API otro filtro (los «ocultos»), el cuerpo de la web pedido en la lista,
un campo que no está en `sticpa_mw_event_fields()` o un evento que el middleware no encuentra. El modo comparar
(`?mw_comparar=familias`) incluye la ventana y la ficha de sus dos primeros eventos.

**Las fichas (06/11/2026).** `getRecordDetail()` de una inscripción, un pago o un compromiso con campos concretos
(los de las pantallas de familias y del pago con tarjeta) va al middleware: recursos `inscripcion` (por `/plugin/v1/sensible`,
porque lleva las necesidades especiales), `pago` y `compromiso`. Solo si es de la persona de la sesión (las mismas reglas que
`vinculo`); si no, o si se piden todos los campos (`null`), por la API. Los campos, en `sticpa_mw_fichas()`. De paso, la
ficha del pago ya no pide `stic_payments_stic_payment_commitments_name` ni `stic_payments_stic_registrations_name`, que nadie
leía. Una familia sin delegación en su ficha ya puede leer lo suyo por el middleware (antes, 403 y a la API). El modo
comparar incluye su primera inscripción, su primer pago y su primer compromiso.

**El calendario y menos peticiones (07/11/2026).** `vinculo` contesta también las asistencias de una inscripción
(`stic_Registrations:stic_attendances_stic_registrations`) y las sesiones de un evento
(`stic_Events:stic_sessions_stic_events`, solo de uno en el que tiene una inscripción suya o que paga). Y en Pagos, el evento
que da nombre a un compromiso sin concepto se pide en la misma tanda que sus pagos (antes, una petición más por cada uno,
en fila). Menos peticiones = menos veces que se abre una conexión a la base, que tiene un tope de 5 a la vez para todo lo
que usa su usuario de lectura.

**Cómo encaja sin tocar las pantallas.** El middleware devuelve las filas de la MISMA consulta que hace cada cargador,
con los nombres de campo de la API; `sticpa_mw_rows()` les da la forma de `getRecordsModule()` y el cargador sigue con su
código de siempre (ordenar, marcas, vigencia, caché). Las filas que vienen de la base llevan `->mw = true`: sus enlaces
ya vienen resueltos en el campo plano y no se pregunta al CRM por ellos. Los respaldos de la API (las consultas «por si el
CRM no ha digerido el filtro») no corren con filas de la base.

**Las tandas.** En `sticpa_pl_prime()` la recolecta apunta lo que va al middleware y sale UNA petición
(`POST /plugin/v1/lote`) por tanda. La portada son 2 peticiones; marcar, 3; Mis grupos, 1 (`tests/MiddlewareTest.php`
vigila los topes). Si el lote falla entero, la tanda se recolecta otra vez para la API.

**La salud** de las marcas de la lista (alergias, intolerancias, tratamientos) llega solo como «hay algo escrito»: el
texto no sale de la base. La ficha sí la lleva (es donde se enseña), y por eso va por su propia ruta,
`POST /plugin/v1/sensible` (`sticpa_mw_sensibles()`), con `no-store, private`; el middleware rechaza la ficha por el
lote de siempre y cualquier otra cosa por esa ruta. En la ficha, esa petición sale aparte dentro de la misma tanda: son
5 peticiones al middleware y ninguna al CRM (antes, 13 viajes al CRM).

## Quién ve qué: la matriz de cada delegación (27/12/2026)

Qué dato de un chaval o de otro monitor ve cada papel (monitor, acompañamiento, coordinación) lo decide cada delegación en
**Comunica Tools → Privacidad**, y lo aplica el **middleware** (`comunicaMiddleware:docs/PRIVACIDAD.md`). Aquí no se decide
nada: lo que no se puede ver no llega, y [`inc/stic-privacidad.php`](../../inc/stic-privacidad.php) lo dice con palabras.

| Recurso | Qué hace el plugin |
|---|---|
| `ficha`, `monitorFicha` | Lo oculto llega vacío y `_oculto` dice qué es. La pantalla pone «No se muestran algunos datos por privacidad», con tres cosas como mucho entre paréntesis (en la ficha de un monitor/a, la frase sola), y no pinta el bloque ni dice que falta |
| `familyRels`, `familyContacts`, `avisos` | Llegan vacíos. Con los avisos ocultos tampoco se ponen |
| `seguimientos` | Llegan solo los tipos que toca: el plugin no vuelve a filtrar por papel, solo que no sean los de uno mismo |
| `privacidad` | De quién no puede ver las marcas «Alergia o tratamiento» y «Otras patologías» de las listas |
| `cobertura` y `POST /plugin/v1/cubrir` | El botón «Hoy le estoy cubriendo»: abre los teléfonos y la salud de un grupo hasta medianoche, y queda apuntado |
| `tarjeta` (por `/plugin/v1/sensible`) | Lo que ve de un monitor un compañero, en el globo de Mis grupos (`stic_pl_tarjeta`, `no-store`). Sin vuelta por la API |

- **La caché de una ficha es de quien la mira** (`sticpa_pl_clave_de_quien_mira()`): persona, día y si está cubriendo; 5
  minutos. Nunca guardes algo ya filtrado con la clave de la delegación.
- **Lo que se abre solo por hoy** llega con `_temporal`; la página lleva `data-pl-no-guardar` y el service worker no la guarda.
- **Sin middleware no hay matriz**: por la API se ve lo de siempre. Decisión del propietario (26/12/2026): el middleware se da
  por puesto y la lectura directa por la API se quitará, así que no se ha llevado la regla a ese camino. Para que valga para
  todos, `STICPA_MIDDLEWARE_MODO` tiene que estar en `todos`.
- El modo comparar sale distinto en una ficha con algo oculto: es la matriz, no un fallo.

Pruebas: `tests/MiddlewareTest.php`, y las pantallas con `tests/manual/render-privacidad.php`.

## Pasar lista por la cola (24/12/2026)

Guardar una lista eran decenas de llamadas seguidas a la API v4.1 con el monitor mirando la rueda. Ahora las tres listas
(grupo, evento y monitores) se le mandan al middleware (`sticpa_mw_guardar()`, `POST /plugin/v1/guardar`), que las sube
**con la misma ruta, las mismas barreras y la misma cola que la MCM App** (`comunicaMiddleware:docs/COLA.md`). En el
plugin: [`inc/stic-pasar-lista-envio.php`](../../inc/stic-pasar-lista-envio.php).

| Contesta | Qué ve el monitor |
|---|---|
| **hecho** | «Lista guardada · …», comprobada releyendo, como siempre |
| **cola** (el CRM tarda más de 2,5 s, o no contesta) | «Subiendo a Comunica. Puedes salir, se guarda sola.» y el botón «Enviada ✓». La pantalla pregunta unas veces durante un minuto y cambia sola a «Lista guardada» |
| nada que valga (apagado, caído, 403, 422, sin la ruta, o a alguien no lo marca) | Se guarda por la API, como antes |

- **El envío** es un transient por persona y lista (7 días), solo mientras no se sabe que ha entrado: el `clientId` y lo
  marcado. Con él, al volver a abrir la lista sale lo que se mandó aunque el CRM aún no lo tenga.
- **Si al final no entra**, la pantalla lo dice («No se ha guardado. Tus marcas siguen aquí…»), con las marcas puestas, y
  el siguiente «Guardar» va por la API.
- **Nunca dos escrituras a la vez**: si la petición se corta sin respuesta, se pregunta primero (`/plugin/v1/guardado`) si
  llegó; solo si no llegó se escribe por la API.
- El endpoint que pregunta la pantalla es `admin-post.php?action=stic_pl_envio` y solo contesta por los envíos de quien
  pregunta.
- **Solo donde el middleware está encendido** para esa persona (`STICPA_MIDDLEWARE_MODO`, abajo). Para apagar solo esto:
  `MW_OFF_RECURSOS=guardar` en Vercel, o el filtro `sticpa_mw_usar` con `'guardar'`.

## Pendiente para más adelante (7/11/2026)

Anotado a petición del propietario; el detalle de cada uno está en `comunicaMiddleware:docs/SIGUIENTE.md`
§«Familias de la web por el middleware».

1. **Mis datos por el middleware**: hoy pide TODOS los campos del contacto (`getRecordDetail($id, 'Contacts')` sin lista) y
   por eso sigue por la API. Fijar los campos que usan las pantallas de perfil y llevarlo por `/plugin/v1/sensible`.
2. **La familia del tutor** (`inc/stic-family.php`): se lee del tutor, no de la persona de la sesión, y sigue por la API.

Y fuera del código: el usuario de lectura de la base tiene un tope de 5 conexiones a la vez para todo (middleware, Comunica
Tools, MCP). Pedir más al hosting o un usuario propio para el middleware.

## Cómo se enciende

**En producción está en `todos`** (31/12/2026): las pantallas de monitores leen por el middleware para todo el mundo y la
API queda de respaldo.

En `wp-config.php`:

```php
define('STICPA_MIDDLEWARE_URL', 'https://comunica-middleware.vercel.app');
define('STICPA_MIDDLEWARE_SECRET', '…');        // el mismo valor que MW_PLUGIN_SECRET en Vercel (32+ caracteres)
define('STICPA_MIDDLEWARE_MODO', 'admins');     // off | admins | todos
define('STICPA_MIDDLEWARE_ADMINS', 'id1,id2');  // ids de contacto que lo prueban (opcional)
```

- Sin URL o sin secreto (o con un secreto corto) **no hace nada**.
- **`admins`** (por defecto): solo quien entra con un usuario de WordPress administrador («Entrar como…» desde los
  ajustes del plugin) o un contacto de `STICPA_MIDDLEWARE_ADMINS`. **`todos`**: todo el mundo. **`off`**: nadie.
  Sin la constante, manda la opción `sticpa_mw_modo` (y `sticpa_mw_admins`).
- Interruptores sin desplegar: en Vercel, `MW_OFF=1` apaga el middleware entero y `MW_OFF_RECURSOS=relations,listas`
  apaga recursos sueltos; los dos hacen que el plugin lea por la API. En el plugin, el filtro
  `sticpa_mw_usar($usar, $recurso)` apaga un recurso.

**Si se cae**: tope de 4 s (1,5 s para conectar). Un fallo de red, un 5xx o un 401 lo dejan **en pausa un minuto**
(transient `sticpa_mw_caido`) para que nadie espere el tope en cada pantalla; un 403 o 422 es de esa persona y solo
afecta a su petición. Lo apunta en el registro de errores (`[sticpa] middleware: …`), sin datos de nadie.

## Cachés con el middleware

Decisión `cache-plugin` (la recomendada, pendiente de confirmar): con el middleware encendido, la **estructura** (grupos,
personas, eventos, sesiones, inscripciones) se cachea **1 h** en vez de 24 h, y el **estado** (listas, asistencias,
rachas) **30 s** en vez de 5 min: lo justo para no repetir la misma lectura al pintar una pantalla. Guardar tira la
caché igual que antes, y olvida las respuestas traídas en la petición (`sticpa_mw_forget()`).

**El botón de refrescar** (el icono a la derecha de la cabecera) tira la caché de la delegación antes de leer
(`sticpa_pl_maybe_refresh()`). Está en todas las pantallas de monitores y coordinación (portada, árbol de grupos, Mis
Grupos, las dos fichas, coordinación, resumen, reuniones) **menos en las dos donde se marca** (la lista de un grupo y la
de monitores): ahí borraría lo marcado sin guardar, y su estado ya se relee a los 30 s.

## Para administradores

- **La etiqueta** (también en las pantallas de familias) de la esquina de abajo a la izquierda: «SQL · 2 pet. · 340 ms» (discreta) si todo ha salido del
  middleware; «API · relations» (clara, en ámbar) si algo ha vuelto a la API, con qué; «caché» si no se ha leído nada.
- **`?mw=0`** en cualquier pantalla: la misma pantalla por la API, para comparar a ojo.
- **`?mw_comparar=1`**: al pie, cada lectura de la fase 1 hecha por los dos lados sin caché, con sus tiempos y las
  diferencias (rutas con ids y la **forma** de los valores: 9 = dígito, a = letra; nunca datos de personas). En la ficha
  de un participante (`…&participante=<id>`) compara también su ficha, familia, avisos, eventos y asistencias; en la de un
monitor (`…&monitor=<id>`), su ficha y sus seguimientos; en la de un evento (`…&evento=<id>`), sus inscripciones, sus
personas, la lista armada y sus grupos de actividad. Es lento
  (lee todo por la API) y es temporal, como «Pruebas BBDD» de Comunica Tools.

## Plan para encenderlo

1. Propietario: enlazar `CRM_BBDD_*` al proyecto `comunica-middleware` de Vercel, crear `MW_PLUGIN_SECRET` (Production) y
   poner las constantes de arriba con `STICPA_MIDDLEWARE_MODO = 'admins'`.
2. Un administrador abre las pantallas con `?mw_comparar=1` en una o dos delegaciones, y la ficha de dos o tres chavales.
   Diferencias esperables: ninguna en ids; en formato, alguna fecha de un enlace sin la hora (`birthdate`), que el plugin
   no usa más que como día. Si salen avisos «solo por la API», son de otra delegación (por el middleware no salen, a
   propósito) o de un enlace borrado: en Castellón, 7 de sus 8 avisos tienen el enlace a la persona borrado (30/10/2026).
3. Si sale limpio, `STICPA_MIDDLEWARE_MODO = 'todos'`. Si algo va mal el sábado: `'off'` en `wp-config.php` o `MW_OFF=1`
   en Vercel, y todo vuelve a la API sin desplegar.

## La app y el middleware: lo que tiene que ir a la par con la web (1/11/2026)

El middleware también sirve a la MCM App (área privada nativa). Web y app tienen que comportarse igual; lo pendiente de igualar o decidir **en las dos** está en
`comunicaMiddleware:docs/MEJORAS-WEB-Y-APP.md` (avisos de pagos, anular el pago sin cobrar, qué se dice cuando el correo no existe, el pago con tarjeta…), y lo que hay que comprobar contra el CRM real,
en `comunicaMiddleware:docs/PRIORITARIAS-COMPROBAR.md`.

- **El correo de acceso es UNO**: el de `sticpa_magic_email_html()` (`inc/stic-action.php`). El middleware lo reproduce literal (`comunicaMiddleware:src/app/mailer.ts`, con un test que vigila las
  piezas). **Si cambias esta plantilla, cámbiala allí también.** Solo difiere el destino del botón (el enlace de la app) y el remitente. «Nombre del portal» = `sticpa_scp_name`; en Vercel, `MW_PORTAL_NAME`.
- Antes de encender el pago con tarjeta de la app, `TPV_TEST` (`EVENTOS.md` §10.2.1): comprobar que está a 0.
