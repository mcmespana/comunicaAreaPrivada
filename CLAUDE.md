# Notas para agentes — comunicaAreaPrivada

Plugin de WordPress que monta el **área privada web de Comunica (MCM)** sobre una instancia de SinergiaCRM (SuiteCRM
deslucrativizado). Se usa sobre todo desde el navegador del móvil: *mobile first*. **Este repositorio es público**: nada de
credenciales, correos de personas ni datos del CRM en el código, los documentos o los PR.

**Mergear a `main` despliega a producción** ([`docs/despliegue.md`](docs/despliegue.md)). Antes: `composer lint` y
`vendor/bin/phpunit`.

- Pendientes de este repo: [`TODO.md`](TODO.md). La lista conjunta de los cuatro repos de Comunica está en
  `comunicaTools:docs/PENDIENTES.md`; si el propietario dice «sigue con el área privada», empieza por ahí.
- Planes con detalle y su estado: [`plans/README.md`](plans/README.md). Lo que está en `plans/archive/` está hecho: no se repite,
  pero ahí están las decisiones del propietario y sus porqués.

## La MCM App ya no usa este plugin

El área privada de la app es nativa (`mcmapp`, pestaña Comunica) y lee y escribe por **comunicaMiddleware**. La WebView que
cargaba este plugin está deprecada desde el 14/11/2026.

- **No hagas** nada nuevo para `?app=1`, `sticpa_is_app_mode()`, el tema de la app ni el contrato de la WebView
  (`docs/comunica/CONTRATO-APP-WEBVIEW.md`). Tampoco lo borres sin preguntar: es la vuelta atrás de la app
  (`global.comunicaNativa = "off"`). Retirarlo está apuntado para más adelante.
- **Sí se mantiene** `inc/stic-app-links.php` (enlaces universales y la ruta puente `/app/acceso`) y las páginas que la app abre con
  un pase de 2 minutos (`/v1/web-pass` del middleware).
- Una regla que también valga para la app (quién ve qué, campos del CRM) hay que llevarla **al middleware**: la app no la verá si
  solo cambia aquí.

## Los campos del CRM: `CAMPOS.md` es la fuente de la verdad

[`docs/comunica/CAMPOS.md`](docs/comunica/CAMPOS.md) tiene nombres técnicos, etiquetas, tipos y claves de cada desplegable;
[`CAMPOS-RESUMEN.md`](docs/comunica/CAMPOS-RESUMEN.md) es la chuleta de una página por módulo, la que sirve el MCP con
`crm_fields_guide` (la lee de `main`). Si no dicen lo mismo, manda `CAMPOS.md`.

- **No supongas nombres de campo**: si no está ahí, pregunta. Antes de crear un campo, mira que no exista ya con otro nombre (el nivel
  personal del COM es `ajmcm_nivel_com_c`; un «segmento» del grupo es otra cosa).
- Si cambias un campo en `CAMPOS.md`, cambia también el resumen en el mismo commit (si sale allí).
- **El original está en este repo.** Comunica Tools (`docs/crm/`) y comunicaFormularios tienen copias, y las Actions que las traían
  están desactivadas (13/12/2026): tras cambiarlo aquí, copia el fichero a mano. Vale también para `PASAR-LISTA-CAMPOS-CRM.md` y para
  `inc/eventos-cuerpo.php` (copia en comunicaFormularios).
- Si `CAMPOS.md` y los datos reales del CRM se contradicen, dilo en vez de elegir por tu cuenta.

## Reglas repetidas en otros repos

Delegaciones, ámbito de un evento, IBAN, cuerpo de los eventos…: cada repo tiene su código y todos pasan los casos de `tests/reglas/`, cuyo
original está aquí. Si falla `ReglasCompartidasTest`, lee [`REGLAS-COMPARTIDAS.md`](docs/comunica/REGLAS-COMPARTIDAS.md) antes de cambiar un caso. Al
cambiar uno, cópialo a los otros tres repos.

## Consultas al CRM por MCP

El MCP devuelve respuestas enormes: acota siempre lo que pides.

- Empieza por `crm_fields_guide` con los `modules` que necesites; `get_module_fields`, solo para lo que no esté ahí. Pide siempre
  `fields`, y una llamada por colección, nunca una por fila. Si hay que explorar mucho, que lo haga un subagente (Sonnet) y devuelva
  solo el dato.
- **La API no valida los desplegables**: acepta cualquier cadena. Si no conoces la clave exacta, mírala en `CAMPOS.md` o pregunta.
- **Un `or` sobre el mismo campo no funciona en `get_entry_list`**: la última condición pisa a las demás, sin error, y parece que el
  otro registro no existe. Varios ids, `get_entry` uno a uno; varios valores, una llamada por valor. (El plugin no lo sufre: consulta
  por la API v4.1.)
- **Las fechas se escriben `YYYY-MM-DD HH:MM:SS`, en hora de Madrid.** En ISO con `T` y desfase el CRM no da error: guarda la fecha de
  ahora y cambia el nombre del registro.
- **Un timeout al escribir no es un fallo**: el CRM suele acabar después. Antes de repetir un `create_entry`, mira si ya existe (también
  con la fecha de hoy). Un duplicado se reaprovecha con `update_entry`; una sesión arrastra sus asistencias.
- Se borra con `update_entry` y `deleted: true`, y nunca sin enseñar antes al propietario qué se va a borrar (id, nombre, tipo) y que lo
  apruebe.

## Quién ve qué

- **Los grupos de seguridad del CRM no protegen el área privada.** El plugin se conecta con un usuario técnico, no con la persona que
  ha entrado: todo lo que no filtre el plugin, se ve. Por eso la delegación se compara a mano (`assigned_user_id`,
  `sticpa_pl_delegation()`). Nada interdelegacional, salvo los eventos que se comparten a propósito (`EVENTOS.md`).
- **La delegación de trabajo no es siempre la de la ficha**: quien colabora con otra (monitor, coordinación o acompañamiento vigente
  asignado a ella) la elige en un selector, y `sticpa_pl_delegation()` devuelve esa. Lo personal (eventos, inscripciones, pagos) usa
  `sticpa_pl_home_delegation()`. La coordinación de una delegación no vale en otra
  ([`PASAR-LISTA-COORDINACION.md`](docs/comunica/PASAR-LISTA-COORDINACION.md), «Varias delegaciones»).
- **Un handler nuevo pasa por [`inc/stic-security.php`](inc/stic-security.php)**: `sticpa_require_session()` lo primero,
  `sticpa_user_owns_record()` para cualquier `id` de la petición, `sticpa_request_to_module_data()` para lo que se escribe (nunca un
  `foreach ($_REQUEST …)`) y `wp_safe_redirect(sticpa_return_url() …)` para volver. Una acción que cambia algo sin escribir campos
  (borrar, baja) exige `sticpa_form_is_genuine()`, que es la protección contra CSRF. Un campo `html` que pinte sus propios `<input>`
  los declara con `'posts'`, o no se guardan. `SecurityTest` vigila los `admin_post_nopriv_*`.
- **Qué dato de otra persona ve cada papel lo dice la matriz de su delegación** (Comunica Tools → Privacidad) y lo aplica el middleware: lo
  oculto no llega. Aquí solo se dice con palabras ([`inc/stic-privacidad.php`](inc/stic-privacidad.php)); la ficha se guarda en caché **por
  quien la mira**, nunca por delegación ([`MIDDLEWARE.md`](docs/comunica/MIDDLEWARE.md), «Quién ve qué»).
- **El acceso dice cuándo un correo no existe** (decisión del propietario: la gente esperaba un correo que no llegaba). Va con un freno
  por IP y con la salida del DNI en la misma pantalla. No lo devuelvas al silencio sin preguntar: `docs/ACCESO.md` §2.
- **Monitor solo de grupos que no pasan lista = no es monitor** (decisión del propietario): el grupo tiene que tener la casilla
  `ajmcm_pasar_lista_c`; el comodín «POR DEFINIR» cuenta como sin ella y, en cualquier otra duda, no se quita el papel. Quien lo pierde
  conserva «Monitor/a» y el aviso del certificado. Tampoco lo es en la delegación de su ficha
  quien solo es monitor en otra: entra directamente en esa. **Hay otra copia de la regla en el middleware**: `monitorOutsideRollCall` y
  `sticpa_pl_monitor_fuera_de_pasar_lista()` tienen que decir lo mismo.

## Lo que se escribe en el CRM

- **Todo lo que se crea va asignado a su delegación** (`assigned_user_id`), porque de ahí cuelga el grupo de seguridad. **Lo de un
  evento (inscripción, compromiso y pagos) es de quien lo organiza**: el `assigned_user_id` del evento.
- **Un importe se escribe sin «.00»** («35.00» se guarda como 3.500 €): usa `sticpa_crm_amount()`.
- Un pago que genera el CRM al crear un compromiso nace **sin persona**: pónsela (`stic_payments_contacts`) o no sale en Pagos.
- El compromiso de un pago no llega en su campo plano por la API v4.1: usa `sticpa_payment_commitment_id()`.

## Pasar Lista y el middleware

- Antes de tocar Pasar Lista, lee [`PASAR-LISTA-ESTADO.md`](docs/comunica/PASAR-LISTA-ESTADO.md): las trampas que ya han costado días
  (enlaces anidados que esta instancia no devuelve, dobles de test que mienten sobre la forma de la API, el CSS y los `<button>` del
  tema de WordPress) y los ids del piloto. El mapa de los demás documentos, en
  [`PASAR-LISTA-README.md`](docs/comunica/PASAR-LISTA-README.md).
- **Lee por el middleware** (`inc/stic-middleware.php`) cuando está encendido: el cargador pide su recurso con `sticpa_pl_mw()` y, si
  devuelve null, sigue por la API. El middleware da las filas de la misma consulta con los nombres de la API; no copies allí lo que
  el cargador hace después. `tests/MiddlewareTest.php` comprueba que cada pantalla sale igual por los dos caminos.
- **Guarda por la cola del middleware** (`inc/stic-pasar-lista-envio.php`), con la API detrás. Donde está encendido, quien escribe la
  lista es el middleware: un cambio en cómo se guarda hay que hacerlo en los dos ([`MIDDLEWARE.md`](docs/comunica/MIDDLEWARE.md)).

## Diseño

[`design.md`](design.md) es la ley de diseño de las dos superficies (área privada y formularios públicos): léelo antes de tocar una
pantalla. [`docs/design-system.md`](docs/design-system.md) dice dónde está cada cosa en este repo. Tokens en `css/custom-style.css` §1;
los componentes que ya existen se reutilizan. `!important` tiene un tope por hoja (`tests/CssImportantTest.php`).

Para pulir, animar o romper una pantalla están las skills de Emil Kowalski ([`.claude/skills/README.md`](.claude/skills/README.md)); si chocan con
`design.md`, manda `design.md`.

## Documentación por funcionalidad

Un documento cuenta cómo son las cosas hoy; lo hecho y su fecha van a git o a `plans/archive/`.

| Tema | Documento |
|---|---|
| Campos del CRM (**la fuente de la verdad**) | `docs/comunica/CAMPOS.md` |
| Campos del CRM — **resumen de una página** (lo sirve el MCP) | `docs/comunica/CAMPOS-RESUMEN.md` |
| **Reglas repetidas en otros repos** y sus casos comunes | `docs/comunica/REGLAS-COMPARTIDAS.md` |
| Eventos e inscripciones | `docs/comunica/EVENTOS.md` |
| **Forma de pago** (IBAN y medio de cada persona; solo toca lo no cobrado) | `docs/comunica/FORMA-DE-PAGO.md` |
| **Cuerpo de los eventos** (renderizador compartido con la web; original aquí, copia en formularios) | `inc/eventos-cuerpo.php` + `EVENTOS.md` §9 |
| **Formulario completo de un evento** (campamentos; se configura en Comunica Tools → Formularios) | `inc/stic-formulario-evento.php` + `EVENTOS.md` |
| **Pasar Lista — índice de todo** | `docs/comunica/PASAR-LISTA-README.md` |
| **Pasar Lista por el middleware** (lecturas por SQL vía comunicaMiddleware, con la API detrás; cómo se enciende) | `docs/comunica/MIDDLEWARE.md` |
| **Mis Grupos** (leer fichas sin pasar lista) | `docs/comunica/MIS-GRUPOS.md` |
| **Pasar lista en un evento** (el autobús) | `docs/comunica/PASAR-LISTA-EVENTOS.md` |
| **Grupos de actividad** (patrullas, habitaciones… de Comunica Tools; pestañas del evento) | `docs/comunica/GRUPOS-ACTIVIDAD.md` |
| Pasar Lista: estado y trampas | `docs/comunica/PASAR-LISTA-ESTADO.md` |
| Pasar Lista — diseño funcional | `docs/comunica/PASAR-LISTA.md` |
| Pasar Lista — campos del CRM | `docs/comunica/PASAR-LISTA-CAMPOS-CRM.md` |
| Pasar Lista — fases y futuro | `docs/comunica/PASAR-LISTA-ROADMAP.md` |
| Pasar Lista — recuentos y monitores | `docs/comunica/PASAR-LISTA-RECUENTOS.md` |
| Pasar Lista — coordinación y monitores | `docs/comunica/PASAR-LISTA-COORDINACION.md` |
| Pasar Lista — seguimientos de monitores | `docs/comunica/PASAR-LISTA-SEGUIMIENTOS.md` |
| **Cómo se entra** (enlace mágico, código, DNI) | `docs/ACCESO.md` |
| Contrato de la WebView de la app (deprecado) | `docs/comunica/CONTRATO-APP-WEBVIEW.md` |
| Guardián Nocturno del CRM (mantenimiento de madrugada) | `docs/comunica/GUARDIAN-NOCTURNO.md` |
| **Ley de diseño (las dos superficies)** | `design.md` |
| Sistema de diseño de este repo | `docs/design-system.md` |
| Deuda de diseño y unificación entre repos | `plans/archive/039-unificar-el-lenguaje-visual-mcm.md` |
| Área privada nativa de la MCM App (en el repo de la app) | `mcmapp/docs/planes/area-nativa/` |
