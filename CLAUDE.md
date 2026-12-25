# Notas para agentes — comunicaAreaPrivada

Plugin de WordPress que monta el **área privada de Comunica (MCM)** sobre una
instancia de SinergiaCRM (SuiteCRM deslucrativizado). **Es solo para la web**
(navegador, móvil incluido): sigue siendo *mobile first*.

## La MCM App ya no usa este plugin (decidido el 14/11/2026)

El área privada de la **MCM App es nativa** (`mcmapp`, pestaña Comunica) y lee y
escribe por **comunicaMiddleware**, no por aquí. La WebView de la app que cargaba
este plugin queda **deprecada**: no se diseña ni se arregla nada pensando en ella.

- **No hagas**: nada nuevo para `?app=1`, `sticpa_is_app_mode()`, el tema de la
  app ni el contrato de la WebView (`docs/comunica/CONTRATO-APP-WEBVIEW.md`,
  marcado como deprecado). Tampoco lo borres sin preguntar: es la vuelta atrás
  de la app (interruptor `global.comunicaNativa = "off"`).
- **Sí se mantiene** lo que la app nativa sigue usando del dominio:
  `inc/stic-app-links.php` (los ficheros de enlaces universales y la ruta puente
  `/app/acceso`, para que los enlaces de Comunica abran la app) y las páginas que
  la app abre con un pase de 2 minutos (`/v1/web-pass` del middleware) para lo
  poco que no es nativo.
- Un cambio de reglas en el plugin que también valga para la app (quién ve qué,
  campos del CRM) hay que llevarlo **al middleware**: la app no lo verá si solo
  se cambia aquí.

---

## Los campos del CRM: `docs/comunica/CAMPOS.md` es la fuente de la verdad

**Para una mirada rápida, [`docs/comunica/CAMPOS-RESUMEN.md`](docs/comunica/CAMPOS-RESUMEN.md)**: una página por
módulo con los campos que se usan y las claves de sus desplegables. Es lo que sirve el MCP con `crm_fields_guide`.

**Antes de dar por bueno el nombre de un campo del CRM, mira
[`docs/comunica/CAMPOS.md`](docs/comunica/CAMPOS.md).** Es EL documento de los
campos: nombres técnicos, etiquetas, tipos y los valores internos de cada
desplegable. Se mantiene a mano y nos fiamos de lo que dice.

Reglas:

- **No inventes ni supongas nombres de campo.** Si no está en `CAMPOS.md`,
  pregunta antes de usarlo.
- **No crees un campo nuevo sin comprobar que no existe ya.** Es fácil acabar
  con dos campos para lo mismo (p. ej. el nivel personal del COM ya existe como
  `ajmcm_nivel_com_c`; un «segmento» del grupo es otra cosa distinta).
- **`CAMPOS.md` de ESTE repo es el original, y el único.** Las copias de
  `comunicaTools` (`docs/crm/`) y `comunicaFormularios` **se actualizan a mano**:
  sus Actions de sincronizar están desactivadas (13/12/2026). Si lo cambias,
  cópialo en la misma tanda.
- **Si cambias un campo en `CAMPOS.md`, cambia también `CAMPOS-RESUMEN.md`** en el mismo
  commit (si el campo sale allí). El resumen es la chuleta: lo detallado y el porqué se quedan
  en `CAMPOS.md`. Si los dos no dicen lo mismo, manda `CAMPOS.md`. Se copia a comunicaTools y
  comunicaFormularios a la vez que `CAMPOS.md`, y el MCP lo lee de `main` (`CRM_FIELDS_GUIDE_URL`).
- Cuando encuentres una contradicción entre `CAMPOS.md` y los datos reales del
  CRM, **dilo** en vez de elegir por tu cuenta.

Algún día verificaremos `CAMPOS.md` contra el CRM por MCP. Hasta entonces, el
documento manda.

---

## Consultas al CRM por MCP: con cuidado

El MCP de SinergiaCRM devuelve respuestas enormes y **consume muchísimo
contexto**. Reglas:

- **Lo primero, `crm_fields_guide`** (con `modules`, solo los que necesites): te da los
  nombres de campo y las claves de esta instancia sin explorar. `get_module_fields` solo
  para lo que no esté ahí.
- Usa siempre `fields` para acotar lo que pides. Sin `fields`, la API devuelve
  todos los campos del módulo.
- Agrupa: una llamada por colección, nunca una por fila.
- Si hace falta explorar mucho, **lanza un subagente** (Sonnet, esfuerzo bajo)
  que haga las llamadas y devuelva solo el dato mínimo, en vez de meter cientos
  de líneas de JSON en el hilo principal.
- No hay herramienta de borrado: se borra con `update_entry` poniendo
  `deleted: true` (borrado lógico de SuiteCRM).
- **La API no valida los desplegables**: acepta cualquier cadena. Si no conoces
  la clave interna exacta de un enum, no te la inventes — mírala en `CAMPOS.md`
  o pregunta.
- ⚠️ **Un `or` sobre el MISMO campo no funciona en `get_entry_list`**: el
  conector lo traduce a `filter[campo][operador]=valor`, la clave se repite y
  **la última condición pisa a las demás**. Pedir «id = A o id = B» devuelve
  solo B, sin error — y parece que A no existe (comprobado el 25/09/2026: casi
  se documentan relaciones con contactos «inexistentes» que sí existían). Para
  varios ids, `get_entry` uno a uno; para varios valores de un campo, una
  llamada por valor y se suman. Condiciones sobre campos DISTINTOS sí funcionan.
  El plugin no lo sufre: consulta por la API v4.1 con SQL, no por este conector.
- ⚠️ **Las fechas se escriben como `YYYY-MM-DD HH:MM:SS` (hora de Madrid), nunca
  en ISO con `T` y desfase.** Con `2026-10-24T16:30:00+02:00` el CRM no da error:
  crea la sesión con la fecha de AHORA y reescribe el nombre; el `update_entry`
  con ese formato no cambia nada. Con `2026-10-24 16:30:00` guarda bien (se
  comprueba al leer: sale `…16:30:00+02:00`). Descubierto el 22/10/2026 creando
  las sesiones del curso.
- ⚠️ **Un timeout al escribir NO es un fallo: el CRM suele terminar la escritura
  después.** Antes de reintentar un `create_entry`, mira si ya existe (y busca
  también por la fecha de hoy, que es la que se queda cuando falla el formato de
  arriba); si no, se duplica. Un duplicado no se borra: se reaprovecha con
  `update_entry` (la sesión arrastra sus asistencias).

---

## Convenciones del proyecto

- **Mergear a `main` despliega a producción** (06/12/2026: ya no hay rama
  `production`). Ver [`docs/despliegue.md`](docs/despliegue.md).

- **Diseño**: **[`design.md`](design.md) es LA ley de diseño** (marca, jerarquía,
  tono, anti-patrones, cómo se verifica) y vale para las dos superficies —área
  privada y formularios públicos—. Léelo antes de tocar pantallas.
  [`docs/design-system.md`](docs/design-system.md) es el manual de la casa:
  dónde está cada cosa en ESTE repo (ficheros, secciones de CSS, motor de
  formularios). Tokens en `css/custom-style.css` §1; componentes que ya existen,
  se reutilizan.
- **Todo lo que se cree en el CRM va asignado a su delegación**
  (`assigned_user_id` = el usuario de la delegación), porque de ahí cuelga el
  grupo de seguridad y así cada delegación controla lo suyo. Un monitor solo ve
  lo de su delegación. **Lo de un evento —la inscripción, su compromiso y sus
  pagos— es de quien lo organiza**: el `assigned_user_id` del evento (en lo
  local es la delegación; el Foro, de ECE). Decidido el 01/10/2026, plan 041.
- **Nada interdelegacional.**
- **Hay reglas escritas también en otros repos** (delegaciones, ámbito de un evento, IBAN, cuerpo de los eventos…). Todos
  pasan los casos de `tests/reglas/`; si `ReglasCompartidasTest` falla, lee
  [`docs/comunica/REGLAS-COMPARTIDAS.md`](docs/comunica/REGLAS-COMPARTIDAS.md) antes de cambiar un caso.
- ⚠️ **Un importe escrito por la API v4.1 se escribe sin «.00»**: «35.00» se
  guarda como 3.500 € (el usuario técnico tiene la coma decimal). Usa
  `sticpa_crm_amount()`. Y un pago que genera el CRM al crear un compromiso
  nace **sin persona**: pónsela tú (`stic_payments_contacts`), o no sale en
  Pagos. Los dos, 02/10/2026. Y **el compromiso de un pago no llega en su
  campo plano** (`stic_paymebfe2itments_ida` viene vacío por la API v4.1,
  aunque el MCP sí lo dé): usa `sticpa_payment_commitment_id()`, que pregunta
  por la relación.
- ⚠️ **Los grupos de seguridad del CRM NO protegen el área privada.** El plugin
  se conecta al CRM con **un usuario técnico**, no con la persona que ha
  entrado, así que los grupos de seguridad no filtran ni una fila de lo que se
  lee aquí: **todo lo que no filtre el plugin, se ve.** Por eso la delegación se
  compara a mano (`assigned_user_id`, ver `sticpa_pl_delegation()`). Da por
  hecho lo contrario y dejarás una pantalla abierta a otras delegaciones —le
  pasó a «Eventos» hasta el 09/09/2026—.
- **La delegación de TRABAJO no es siempre la de la ficha** (23/10/2026): quien
  colabora con otra delegación (monitor, coordinación o acompañamiento vigente
  asignado a ella) la elige en un selector, y `sticpa_pl_delegation()` devuelve
  esa. Lo personal (eventos, inscripciones, pagos) usa
  `sticpa_pl_home_delegation()`. Y la coordinación de una delegación no vale en
  otra. Ver «Varias delegaciones» en
  [`docs/comunica/PASAR-LISTA-COORDINACION.md`](docs/comunica/PASAR-LISTA-COORDINACION.md).
- **Un handler nuevo pasa por [`inc/stic-security.php`](inc/stic-security.php)**
  (planes 001-005, 24/09/2026): `sticpa_require_session()` lo primero,
  `sticpa_user_owns_record()` para cualquier `id` que llegue en la petición,
  `sticpa_request_to_module_data()` para lo que se escribe (nunca un
  `foreach ($_REQUEST …)`) y `wp_safe_redirect(sticpa_return_url() …)` para
  volver. Un campo `html` de un formulario que pinte sus propios `<input>` los
  declara con `'posts'`, o no se guardan. Una acción que cambia algo sin
  escribir campos (borrar, baja) exige `sticpa_form_is_genuine()`: la firma
  va atada a la sesión y es la protección contra CSRF. `SecurityTest` falla si un
  `admin_post_nopriv_*` se olvida de la sesión.

- **El acceso SÍ dice cuándo un correo no existe** (decidido por el propietario el 31/10/2026; antes se
  respondía igual para todos y la gente se quedaba esperando un correo que no llegaba). Va con un freno por IP
  a los correos que no existen y con la salida del DNI en la misma pantalla. No lo «arregles» devolviéndolo al
  silencio sin preguntar: ver `docs/ACCESO.md` §2 y `tests/AccesoCorreoTest.php`.
- **Monitor solo de grupos que no pasan lista = no es monitor** (decidido por el propietario el 20/11/2026):
  la relación de monitor no basta; el grupo tiene que tener la casilla `ajmcm_pasar_lista_c`. Sin campo nuevo, con la
  casilla que ya existía. **Hay dos implementaciones que deben decir lo mismo** —`sticpa_pl_monitor_fuera_de_pasar_lista()`
  aquí y `monitorOutsideRollCall` en el middleware—; si cambias una, cambia la otra. Ante la duda no se quita nada, salvo el comodín «POR DEFINIR», que
  cuenta como de fuera. Tampoco es monitor en la delegación de su ficha quien solo lo es en otra (25/12/2026): entra directamente en esa. Quien pierde el papel conserva «Monitor/a» y el aviso del certificado (ver
  `docs/comunica/PASAR-LISTA-COORDINACION.md` §2).
- **Pasar Lista lee por el middleware** (`inc/stic-middleware.php`, 29/10/2026) cuando está encendido: un cargador
  que entre en él pide su recurso con `sticpa_pl_mw()` y, si devuelve null, sigue por la API. El middleware da las
  filas de la MISMA consulta con los nombres de la API; no copies allí lo que el cargador hace después. Ver
  [`docs/comunica/MIDDLEWARE.md`](docs/comunica/MIDDLEWARE.md) y `tests/MiddlewareTest.php` (cada pantalla sale igual
  por los dos caminos).
- **Pasar Lista guarda por la cola del middleware** (`inc/stic-pasar-lista-envio.php`, 24/12/2026), con la API detrás. Donde
  está encendido, **quien escribe la lista es el middleware**: un cambio en cómo se guarda (asistencias, lista,
  inscripciones) hay que hacerlo en los dos. Ver `docs/comunica/MIDDLEWARE.md` §«Pasar lista por la cola».

---

## «Sigue con el área privada»

Si el propietario dice eso (o algo parecido) sin más: es
**[`plans/043-decisiones-del-10-10.md`](plans/043-decisiones-del-10-10.md)**.
Ahí están sus decisiones del 10/10/2026 ordenadas, fila a fila, con cómo
hacerlas y verificarlas. No vuelvas a preguntar lo que ya está decidido allí.

---

## Si vas a tocar Pasar Lista

Lee **[`docs/comunica/PASAR-LISTA-ESTADO.md`](docs/comunica/PASAR-LISTA-ESTADO.md)**
antes de empezar. Está el bug abierto, las cinco trampas que ya han costado días
(los enlaces anidados que esta instancia no devuelve, los dobles de test que
mienten sobre la forma de la API, el CSS de los artboards, los tokens que no
existen y los `<button>` que pinta el tema de WordPress) y los IDs del piloto.
El mapa de los demás documentos está en
[`PASAR-LISTA-README.md`](docs/comunica/PASAR-LISTA-README.md).

---

## Documentación por funcionalidad

| Tema | Documento |
|---|---|
| Campos del CRM (**la fuente de la verdad**) | `docs/comunica/CAMPOS.md` |
| Campos del CRM — **resumen de una página** (lo sirve el MCP) | `docs/comunica/CAMPOS-RESUMEN.md` |
| **Reglas repetidas en otros repos** (y los casos comunes que las vigilan) | `docs/comunica/REGLAS-COMPARTIDAS.md` |
| Eventos e inscripciones | `docs/comunica/EVENTOS.md` |
| **Forma de pago** (IBAN y medio de cada persona; solo toca lo no cobrado) | `docs/comunica/FORMA-DE-PAGO.md` |
| **Cuerpo de los eventos** (renderizador compartido con la web; original aquí, copia en formularios) | `inc/eventos-cuerpo.php` + `EVENTOS.md` §9 |
| **Formulario completo de un evento** (campamentos; se configura en Comunica Tools → Formularios) | `inc/stic-formulario-evento.php` + `EVENTOS.md` |
| **Pasar Lista — índice de todo** | `docs/comunica/PASAR-LISTA-README.md` |
| **Pasar Lista por el middleware** (lecturas por SQL vía comunicaMiddleware, con la API detrás; cómo se enciende) | `docs/comunica/MIDDLEWARE.md` |
| **Mis Grupos** (leer fichas sin pasar lista) | `docs/comunica/MIS-GRUPOS.md` |
| **Pasar lista en un evento** (el autobús) | `docs/comunica/PASAR-LISTA-EVENTOS.md` |
| **Grupos de actividad** (patrullas, habitaciones… de Comunica Tools; pestañas del evento) | `docs/comunica/GRUPOS-ACTIVIDAD.md` |
| **Pasar Lista — parte de estado: qué funciona, qué está roto** | `docs/comunica/PASAR-LISTA-ESTADO.md` |
| Pasar Lista — diseño funcional | `docs/comunica/PASAR-LISTA.md` |
| Pasar Lista — campos del CRM | `docs/comunica/PASAR-LISTA-CAMPOS-CRM.md` |
| Pasar Lista — fases y futuro | `docs/comunica/PASAR-LISTA-ROADMAP.md` |
| Pasar Lista — recuentos y monitores | `docs/comunica/PASAR-LISTA-RECUENTOS.md` |
| Pasar Lista — coordinación y monitores | `docs/comunica/PASAR-LISTA-COORDINACION.md` |
| Pasar Lista — seguimientos de monitores | `docs/comunica/PASAR-LISTA-SEGUIMIENTOS.md` |
| **Cómo se entra** (enlace mágico, código, DNI) | `docs/ACCESO.md` |
| ~~Contrato con MCM App (webview)~~ — **deprecado** el 14/11/2026: la app es nativa | `docs/comunica/CONTRATO-APP-WEBVIEW.md` |
| Guardián Nocturno del CRM (mantenimiento de madrugada) | `docs/comunica/GUARDIAN-NOCTURNO.md` |
| **Ley de diseño (las dos superficies)** | `design.md` |
| Sistema de diseño de este repo | `docs/design-system.md` |
| Deuda de diseño y unificación entre repos | `plans/archive/039-unificar-el-lenguaje-visual-mcm.md` |
| **Área privada nativa en MCM App** (la de la app desde el 14/11/2026; vive en el repo de la app) | `mcmapp/docs/planes/area-nativa/` |
