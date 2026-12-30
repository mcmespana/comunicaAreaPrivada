# Grupos y fichas (antes «Mis grupos») — leer las fichas sin pasar lista

> En el menú se llama **«Grupos y fichas»** desde el 28/09/2026. El archivo y la
> clave (`single_stic_mis_grupos`) no cambian, para no romper enlaces.

Una sección del área privada, al lado de Pasar Lista y con la misma gente vista
de otra manera. Existe para una queja concreta: **para mirar un teléfono o leer
la ficha de un chaval había que entrar a marcar una lista**, que es un flujo
para otra cosa y que además ata lo que ves a una sesión concreta.

> Pedida y construida el 28/08/2026. Cierra el melón «navegador de fichas» del
> [roadmap](PASAR-LISTA-ROADMAP.md).

**Archivo:** `pages/single_stic_mis_grupos.php`
**Menú:** `menu.php`, con la misma condición que Pasar Lista — del equipo de
monitores (`sticpa_equipo_secciones()`), y no mirando la ficha de un
participante.

> **28/09/2026 — Mis grupos es de los CHAVALES.** La pestaña «Chavales /
> Monitores» que tenía coordinación se quitó: el directorio de monitores (con su
> «Sin grupo» y su «Vincular») vive ahora en **Coordinación**
> (`pages/single_stic_coordinacion.php`, ver `PASAR-LISTA-COORDINACION.md`
> §5 quater). Dentro de un grupo se sigue viendo quién lo lleva, pero el nombre
> del monitor solo enlaza a su ficha para coordinación y acompañamiento: a un
> monitor raso le llevaba a «Esta pantalla es de coordinación».

---

## 0. Cómo se llega

Por el **menú**, al lado de Pasar Lista, y por una línea al **pie del árbol de
grupos** («¿Solo quieres mirar las fichas?»). Esa línea va al pie y no como un
segundo botón en cada fila: veintiocho filas con dos acciones cada una
convierten un árbol que se escanea en un menú que se lee, y lo que se hace ahí
el 95 % de las veces es entrar a marcar.

---

## 1. Lo que hace

Tres vistas de la misma gente, que son tres formas de buscar a alguien, y dos
poblaciones:

| URL | Qué enseña |
|---|---|
| `?ver=grupos` *(por defecto)* | Tus grupos primero, luego los demás por etapa. Con recuentos. |
| `?ver=cursos` | Por curso escolar, que **cruza los grupos**: «todos los de 1.º de ESO» están repartidos en C1 y C2 y por grupo no se ven juntos nunca. |
| `?ver=az` | Toda la gente seguida, por apellido. |
| `?grupo=<id>` | La gente de un grupo: monitores arriba, participantes debajo. |
| ~~`?quien=monitores`~~ | **Retirado el 28/09/2026.** Los monitores están en Coordinación. Un enlace viejo pinta los chavales. |
| `?ver=sueltos` | Quien no está en ningún grupo, y el control para vincularlo. Se llega por la tarjeta del final del índice, que solo sale si hay alguien. |

Más un buscador que filtra lo ya pintado, sin acentos ni mayúsculas, y sin ir
al servidor.

> **16/10/2026 — «Cursos» y «A-Z» enseñan a TODOS los participantes MIC-COM.**
> Quien tiene una relación vigente de `participante_mic_com` con la delegación
> sale, tenga grupo o no (antes solo quien colgaba de un grupo de Pasar Lista:
> a principio de curso, casi nadie). **El curso es el de la relación**
> (`ajmcm_curso_escolar_c`, la más reciente que lo tenga); el `cursos_c` del
> grupo solo cubre a quien no lo tiene, y los dos caen bajo la misma cabecera
> (`sticpa_pl_curso_key_de_texto()`). Quien no tiene grupo sale con «Sin
> grupo» en ámbar, su ficha se abre igual (sin `grupo` en la URL basta con que
> tenga una relación de participante vigente con la delegación) y, a
> coordinación, lleva su «Vincular» en la fila, con los grupos de su curso
> primero (`sticpa_pl_grupos_para_curso()`).

De cada ficha se sale con la flecha de atrás **al sitio del que viniste**, y
desde el pie de la ficha se pasa a la siguiente persona del grupo sin volver al
índice: es lo que permite leerse un grupo entero de una sentada.

---

## 2. La regla que la define: NO TIENE NI UN CARGADOR PROPIO

Todo sale de los mismos cargadores que ya usa Pasar Lista:

- `sticpa_pl_groups()` — los grupos de la delegación, con la etapa, el curso y
  el recuento nocturno ya resueltos.
- `sticpa_pl_my_groups()` — cuáles son los tuyos.
- `sticpa_pl_all_relationships()` — **toda** la gente de la delegación con su
  grupo, su papel y su vigencia, en una consulta.
- `sticpa_pl_coord_scope()`, `sticpa_pl_scoped_groups()`,
  `sticpa_pl_monitors_of()` — el alcance de coordinación, tal cual.

Medido en `tests/CosteLlamadasTest.php`: **3 llamadas en una sola tanda**
partiendo de frío, y **cero** con la caché caliente. Es la pantalla más barata
de todas. El tope está puesto en 4 a propósito: cualquier consulta nueva aquí
es casi seguro una que ya se ha hecho en otro sitio.

La única excepción es `?grupo=<id>`, que puede llegar a 5 y solo cuando el mapa
de la delegación viene inservible: entonces cae al respaldo por grupo de
`sticpa_pl_group_people()`, igual que marcar y la ficha. Es una vez, no una por
grupo — el índice usa `sticpa_pl_group_people_bulk()`, que nunca cae.

---

## 3. Lo que se extrajo para compartirlo

«Reutilizarlo todo» significó sacar de las pantallas que ya existían lo que
esta necesitaba igual. Todo vive en `inc/stic-pasar-lista-ui.php`:

| Función | Qué es | Quién la usa |
|---|---|---|
| `sticpa_pl_buscador_html()` | El cuadro de búsqueda con su lupa | El árbol de grupos y esta |
| `sticpa_pl_buscador_vacio_html()` | El «nada coincide», oculto hasta que hace falta | Las dos |
| `sticpa_pl_grupos_ocultos_html()` | La nota al pie de los grupos sin marcar | Las dos |
| `sticpa_pl_avatar_html()` | El círculo con la foto o las iniciales | Las listas y las dos fichas |
| `sticpa_pl_person_link_html()` | Una persona como **enlace** a su ficha | Esta |
| `sticpa_pl_vengo_url()` | A dónde vuelve la flecha de atrás | Las dos fichas |
| `sticpa_pl_vecinos()` / `sticpa_pl_pager_html()` | Anterior/siguiente | La ficha del participante |

`sticpa_pl_person_link_html()` **no** reutiliza `sticpa_pl_row_html()`, y es
deliberado: aquella es un `<button>` que marca asistencia y lleva su gesto
largo, su anillo y su hoja de estados. Aquí no se marca nada. Meter un modo
dentro de aquella sería arriesgar la pantalla que de verdad importa un sábado
para ahorrarse veinte líneas. Lo que sí se reutiliza es todo lo visible: mismas
clases, mismo avatar, misma tipografía, misma flecha.

### `sticpa_es_pantalla_pl()`

Quién se lleva `pasar-lista.css`, `stic-pasar-lista.js` y el service worker
estaba escrito como `strpos($page, 'single_stic_pasar_lista') === 0` en **tres**
sitios. En cuanto apareció una pantalla de la misma familia con otro nombre, los
tres se quedaron cortos a la vez. Ahora es una función en
`inc/stic-pasar-lista.php`, y añadir una pantalla es añadir una línea.

⚠️ El service worker tiene su propia copia de la lista en
`js/stic-pasar-lista-sw.js` (no ve PHP). **Si se toca una, se toca la otra.**

---

## 4. Las fotos

El circuito ya existía entero —descarga del CRM, miniatura, caché en disco 24 h,
404 → placeholder— pero el endpoint del perfil sirve **solo la foto de quien
está en sesión**: «el id nunca viene del request», y eso es a propósito.

Para verlas en las fichas hay un endpoint nuevo, `stic_pl_photo`
(`inc/stic-action.php`), con su propia autorización:

1. Hay sesión del área privada.
2. El rol es `monitor` y la audiencia no es `participante`.
3. **La persona está en el mapa de relaciones de la delegación**
   (`sticpa_pl_persona_de_mi_delegacion()`, que no cuesta ninguna llamada:
   recorre el mapa que ya está en caché).

Fuera de ahí devuelve **403 y no 404**, a propósito: un 404 confirmaría de
rebote que esa persona existe y que lo que le falta es la foto.

El cuerpo que sirve la imagen se extrajo a `sticpa_serve_contact_photo()` y lo
comparten los dos endpoints. **Esa función NO autoriza** — autoriza quien la
llama. Está escrito en su docblock; si alguien la usa desde un tercer sitio, es
suyo comprobar quién pide qué.

En pantalla, la foto va **dentro** del círculo de las iniciales y encima: si no
hay foto, o el CRM tarda, o falla, debajo quedan las iniciales de siempre. Sin
hueco, sin salto y sin JavaScript se ven las iniciales.

**Dónde SÍ y dónde NO.** ~~En las vistas A-Z y por curso no.~~ **Desde el
16/10/2026 van en todas** (lo pidió el propietario: «cargando en segundo plano
y bien cacheado, que eso nunca cambia»). Lo que lo hace barato:

1. **Quien no tiene foto no se pide.** El enlace `persona` del mapa de
   relaciones trae ahora `photo` (el NOMBRE del archivo, no la imagen) y
   `date_modified`: ni una llamada más. `sticpa_pl_person_from_rel_row()` lo
   deja en `foto`: `''` = no tiene (no se pinta `<img>`), un hash corto = tiene.
   Sin la clave (una caché de antes, el respaldo por contactos) se pide como
   siempre: no saber no es «no tiene».
2. **La URL lleva la versión** (`&v=<hash>`): con ella el endpoint contesta
   `max-age` de un año, y el service worker la guarda (caché de páginas DEL
   USUARIO, la que se borra al cerrar sesión). Si la foto cambia, cambia la URL.
3. **En segundo plano**: `loading="lazy"`, `decoding="async"`,
   `fetchpriority="low"`.
4. **En el servidor**: la miniatura dura una semana en disco
   (`sticpa_photo_disk_ttl`) y el «no tiene foto» también se recuerda un día
   (`<miniatura>.none`, `sticpa_photo_none_ttl`) — antes cada 404 era una
   llamada al CRM en cada visita. Solo se apunta si el CRM ha contestado: un
   fallo de red no es una ausencia. Subir foto desde el área borra las dos.

---

## 5. El color de la vista por curso

Cada cabecera de curso lleva un punto **más intenso cuanto más mayores son**. En
una lista de trescientos, los títulos se leen uno a uno; el color se ve de un
vistazo y dice por dónde vas.

Sale de `sticpa_pl_curso_intensidad()`, que a su vez sale del **mismo**
`sticpa_pl_curso_rank()` que ordena la vista: el color y el orden no pueden
contradecirse. Si un curso va antes, su punto es más claro.

Tres decisiones que lo sostienen:

- **La escala es ABSOLUTA**, no relativa a lo que haya en pantalla. «1.º de ESO»
  tiene que ser del mismo color en Castellón y en cualquier otra delegación, y
  no cambiar porque este año no haya grupo de infantil.
- **Es opacidad sobre `--primary-color`, no un color fijo.** En oscuro el azul
  ya viene aclarado por el token, así que «más intenso» se sigue leyendo como
  «más mayores» sin mantener dos escalas de color.
- **Lo que no se reconoce no se colorea.** «Sin curso» va en gris: un color
  inventado sobre un dato que no se entiende miente.

La conversión rank → intensidad es una **tabla de anclajes interpolada**, con dos
por etapa (su principio y su final) para que 1.º y 6.º de primaria no salgan del
mismo color. Se hace así y no descomponiendo el rank en «base + curso» porque
las bases de `sticpa_pl_curso_rank()` no son todas múltiplos de cien —FP es
350—, y dividir por cien colaba FP por delante de universidad. Está cubierto por
un test que recorre la escalera entera y exige que sea monótona.

---

## 6. Los monitores: orden y flechas

`sticpa_pl_monitors_of()` ordena por **curso → grupo → apellido**:

- Por **curso**, porque es como empieza el sábado: los pequeños primero.
- Por **grupo** dentro del curso, para que los dos o tres monitores del mismo
  grupo salgan **seguidos**. Sin esto, con dos grupos del mismo curso salían
  intercalados por apellido y no había forma de ver quién lleva qué. El código
  se compara con `strnatcasecmp`, o C10 se cuela entre C1 y C2.
- Por **apellido** al final, que es como se lee una lista de personas.

Es el mismo orden que recorre el anterior/siguiente de la ficha del monitor, así
que la lista y las flechas no pueden ir cada una por su lado.

**Las flechas se ciñen a de dónde vienes.** Llegando desde un grupo concreto, la
lista son los monitores **de ese grupo**; si no, los de todo el alcance. Pasar de
la ficha de un monitor de MIC a la de uno de LC porque alfabéticamente tocaba no
es leer una lista, es perderse.

Los monitores **no** tienen vista por curso —se agrupan por etapa, que es como
los mira coordinación—, pero el dato está: `sticpa_pl_monitors_of()` ya devuelve
`curso` y `rank`.

---

## 7. La gente sin grupo

Quien tiene relación con la delegación pero no está en ningún grupo **no sale en
ninguna lista**: ni en el árbol, ni al pasar lista, ni aquí. Es una de las
razones de que «falte gente» un sábado.

La tarjeta del final del índice lo dice y lleva a `?ver=sueltos`, donde
**coordinación lo arregla en dos gestos**: un desplegable con los grupos —con su
curso al lado, que es lo que hace falta para decidir— y un botón. Un monitor
raso ve la lista pero no el control, y se le dice a quién avisar.

Escribe `sticpa_pl_assign_group()`, que es **el mismo** que ya usaba el resumen
de grupos: comprueba por su cuenta que quien llama coordina, que el grupo es de
su delegación y —desde el 27/09/2026— que la RELACIÓN también lo es (el id llega
en el POST), así que no hay una segunda copia de la regla que pueda quedarse
desfasada. Lo que se comprueba en la pantalla es el nonce, que es suyo.

**«Sin grupo» es sin grupo DE LA DELEGACIÓN** (27/09/2026): también quien
cuelga de un comodín como «⚠️ Grupo COM-LC - POR DEFINIR!», que no es de ninguna
delegación y antes no salía ni aquí ni en ninguna lista. Quien ya está en un
grupo de verdad no sale aunque le quede una relación vieja en el comodín.

**Monitores sin grupo** (27/09/2026; desde el 28/09 en **Coordinación**, que
heredó la vista de monitores): salen ARRIBA, en su sección «Sin grupo» y con el mismo «Vincular», para quien
coordina toda la delegación (ver `PASAR-LISTA-COORDINACION.md` §3). La ficha del
monitor lo ofrece también.

Tres detalles que importan:

- **Cada fila tiene SU desplegable**: `pl_assign_group[<relación>]`, leído por
  `sticpa_pl_assign_post()`. Todas las filas van en el mismo formulario, y cuando
  el desplegable se llamaba igual en todas, PHP se quedaba con el de la ÚLTIMA
  fila: con dos personas sueltas, vincular a la primera no funcionaba.
- **El POST va antes de la tanda que lee.** `sticpa_pl_assign_group()` vacía la
  caché al escribir; si se leyera primero, la persona recién vinculada seguiría
  saliendo suelta hasta recargar a mano.
- **Aquí no se enlaza a la ficha.** Sin grupo no hay ficha que enseñar: la ficha
  comprueba que la persona esté en el grupo de la URL, y ese es justo el dato que
  falta. Lo que se hace aquí es ponerle grupo, que es lo que desbloquea el resto.

⚠️ **Lo que esto NO hace:** dar de alta a alguien que no tiene *ninguna*
relación con la delegación. Aquí solo se le pone grupo a una relación que ya
existe. Crear la relación desde cero es otra cosa —y otra conversación—, porque
implica elegir el tipo de relación y la fecha de inicio, y eso hoy se hace en el
CRM.

---

## 8. Decisiones que parecen detalles y no lo son

**El cero inventado.** Si el mapa de relaciones viene a medias, contar da cero,
y un «0 chavalines» al lado de un grupo que tiene doce **se lee como un dato**, no
como un fallo. Cuando no hay a quién contar se usa el recuento que deja el
Guardián por la noche ([`PASAR-LISTA-RECUENTOS.md`](PASAR-LISTA-RECUENTOS.md)),
y si tampoco ese está fresco, un hueco.

**Los recuentos del índice se cuentan una vez.** La tentación era llamar a
`sticpa_pl_group_people()` por grupo: no cuesta llamadas al CRM, pero recorre el
mapa entero una vez por grupo — con 28 grupos y 600 relaciones son diecisiete
mil vueltas para pintar veintiocho números. Se recorre una vez y se cuenta todo.

**«Chavalines», en todos los recuentos de gente** (plan 043, fila 4,
decidido por el propietario el 10/10/2026): «9 chavalines», «1 chavalín», con
`_n()`. Antes Mis grupos decía «chavales» y Pasar Lista «participantes» para el
mismo número. Vale para las pastillas y las líneas de recuento de las dos
secciones; «participante» como papel (la relación, «participantes sin grupo
asignado») no cambia.

**`vengo` solo acepta valores conocidos.** Lo que venga en la URL nunca se
convierte en un enlace tal cual, y si no se reconoce **se tira**: si solo se
ignorara al construir el enlace de atrás, el pie de «siguiente» lo seguiría
arrastrando de ficha en ficha.

**El anterior/siguiente no da la vuelta.** Llegar al último y volver al primero
sin avisar es releer creyendo que avanzas. El hueco del lado que falta se
mantiene, para que el botón que queda no se descoloque al centro.

**Los enlaces del pie no llevan `sesion`.** Si se está leyendo, no se está
marcando. Era justo la pega de llegar a la ficha por la pantalla de marcar.

**Las pestañas miden 44 px de alto** (`.pl-tab`, 26/09/2026). Las de «Grupos /
Cursos / A-Z» medían 37 y las de «Chavales / Monitores» (ya retiradas), 32: por debajo del
mínimo táctil de `design.md` §2, que gana a lo demás. No hay artboard de esta
pantalla; si algún día lo hay y dibuja pestañas más bajas, esto no se «arregla»
de vuelta.

---

## 8 bis. Lo importante del grupo, de un vistazo (plan 043, fila 9; F3)

A las 18:00 la pregunta es «¿quién se puede ir solo?», y antes de subir fotos,
«¿quién no puede salir?». Eso estaba ficha a ficha, y nadie abre doce fichas un
sábado. Ahora, en la lista de un grupo (`?grupo=<id>`) **y en la de marcar**,
cada chaval lleva bajo el nombre como mucho cuatro pastillas de texto pequeñas:

| Pastilla | Cuándo sale |
|---|---|
| **No se va solo/a** | `ajmcm_soloacasa_c` es «0» |
| **Sin fotos** | `ajmcm_cesionimagenes_interne_c` es «0» |
| **Alergia o tratamiento** | Hay texto en `ajmcm_descripcion_allergies__c`, `_intoler_c` o `_tratam_c`, **salvo** que `ajmcm_datossalud_c` sea «0» |
| **Otras patologías** (menor, azul y más pequeña; 07/11/2026) | Hay texto en `ajmcm_descripcion_enfermed_c` u `ajmcm_descripcion_otros_c` (TEA, TDAH…), **salvo** que `ajmcm_datossalud_c` sea «0». Va aparte de la de alergia o tratamiento y pueden salir las dos. No dice cuál; se toca y abre el mismo globo |

Las decide `sticpa_pl_marcas_de()` y las pinta `sticpa_pl_marcas_html()`
(`css/pasar-lista.css`, `.pl-marca`). Reglas que no se discuten:

- **Un vacío no es un «no».** Las fichas migradas llegan con los permisos sin
  contestar (CAMPOS.md, «Llegó VACÍO»); solo marca el «0» explícito.
- **La de salud no dice cuál ni qué.** Ni en el texto ni en un atributo: estas
  pantallas se guardan en el móvil para usarlas sin conexión. El detalle está en
  la ficha. Lo que llega a la caché del mapa son las claves (`'salud'`), nunca
  el texto.
- **Solo los chavales.** Los monitores del grupo no llevan marcas.
- **Ni una llamada más.** Los seis campos viajan en el enlace `persona` del mapa
  de relaciones (`sticpa_pl_all_relationships_raw()`, caché `relshist2`) y en la
  consulta de contactos del respaldo. Lo vigila
  `CosteLlamadasTest::testLasMarcasDelGrupoNoCuestanLlamadas`.

**El filtro «¿Quién no puede salir en fotos?»** va bajo el buscador de la ficha
del grupo: el chip `.pl-evchip` de la lista de un evento, con cuántos son. Deja a
la vista solo las filas con `data-pl-sin-fotos` y se combina con el buscador, sin
ir al servidor. Solo sale si hay alguien con «Sin fotos»: un «0» no querría decir
«todos pueden salir», porque quien no ha contestado no lleva la marca.

---

---

## 8 ter. Lo del 16/10/2026: chips, «Asignar grupos», la ficha completa y la caché

Pedido por el propietario mirando Cursos y A-Z.

**Chips con su número** en Cursos y A-Z (`data-pl-gente-chips`): los
`.pl-evchip` de la lista de un evento, pegados arriba al bajar —el buscador de
estas dos vistas deja de pegarse, como en el evento—. «Todos», un chip por curso
(las mismas claves y el mismo orden que las cabeceras de la vista por curso) y
al final «Sin grupo» en ámbar. Filtran lo pintado junto con el buscador (cada
fila lleva `data-pl-curso`) y devuelven la lista a su principio.

**«Asignar grupos» es un interruptor** (solo coordinación, y solo si hay alguien
sin grupo). Los desplegables de «Vincular» de cada fila salen con él encendido;
el móvil lo recuerda (`localStorage`, `sticpa-pl-asignar`) y vuelve encendido
tras vincular. Elegir un grupo ya vincula, con una confirmación: el botón
«Vincular» se esconde. **Sin JavaScript todo está como antes**, a la vista y con
su botón (la clase `is-asignable` la pone el JS).

**Quién ve qué (27/12/2026).** Lo que la delegación no deja ver a quien mira no llega: las marcas de salud que no tocan no
salen, el globo dice «No se muestran algunos datos por privacidad» y la ficha lo cuenta bajo el nombre. En un grupo que no es
suyo sale «Hoy le estoy cubriendo», y al tocar a un compañero, su tarjeta (`stic_pl_tarjeta`). Ver
[`MIDDLEWARE.md`](MIDDLEWARE.md), «Quién ve qué».

**La salud en un globo.** La pastilla «Alergia o tratamiento» de Grupos y fichas
(cursos, A-Z y la lista de un grupo) se toca y abre un globo con alergias,
intolerancias, tratamientos, enfermedades y otras. **La regla de §8 bis sigue en
pie**: el texto no va en el HTML. Lo pide el globo al tocar a `stic_pl_salud`
(`inc/stic-action.php`), con la autorización de las fotos, `Cache-Control:
no-store`, y se guarda solo en memoria mientras la pantalla está abierta. Con
`ajmcm_datossalud_c` a «0» no dice nada. En la lista de MARCAR no: allí la fila
es un `<button>` y no cabe otro dentro.

**La ficha del chaval:**

- «**No puede irse solo/a a casa.**» arriba del todo, pegado al nombre y antes
  de los botones de llamar (`.pl-solo`), solo con el «0» explícito. La frase
  sola, sin explicación detrás (lo pidió el propietario).
- Al final, **dos pliegues** (`.pl-fold`, como la ficha del monitor), con lo que
  importa en la solapa: **Autorizaciones** (las siete del CRM, con «Sin
  contestar» donde no hay respuesta; antes eran tres en «Permisos») y **Datos
  personales** (nacimiento, documento, dirección —texto, sin mapa—, centro
  educativo, correo, talla, etapa, nivel COM, nº de persona). Los campos nuevos
  van en la MISMA lectura de la ficha (`sticpa_pl_ficha_fields()`), todos
  comprobados en CAMPOS.md y contra el CRM.
- El **correo de cada familiar** va en su tarjeta de «Contacto», debajo de su
  teléfono. Hubo un pliegue «Familia» al fondo y se quitó el mismo día: separaba
  a cada persona de su teléfono.
- **Ni «REF» ni «referencia» ni «firma»** (lo decidió el propietario: nadie lo
  mantiene). **El tutor 1 es el primer familiar que se dio de alta**: va el
  primero y a él llaman los botones grandes. Como el formulario de altas crea a
  padre y madre en el mismo minuto, desempata la hora que llevan los ids de esta
  instancia en su último bloque (`sticpa_pl_orden_alta()`).

**La familia que no salía** (Castellón, 16/10/2026; Laia Aguilar como caso).
En el CRM estaba todo bien —padre y madre en `stic_Personal_Environment`, el
chaval en el lado A, asignados a MCM Castellón—, y la ficha decía «no tiene
familia». La consulta de la ficha pedía, además de los campos planos, los
**enlaces anidados** (`related_module_link_name_to_fields_array`); la que sí
funciona en producción (la lista de hijos de una madre, `inc/stic-family.php`)
no los pide. Si la API rechaza una parte, la respuesta entera vuelve como error
y se leía como «sin familia», en silencio. Ahora `sticpa_pl_family_fetch()`:

- pide con la forma probada: `id`, tipo, fechas y los dos `_ida`, nada anidado;
- si una relación no trae el id del familiar, se lo pregunta **al registro de
  familia** (`stic_Personal_Environment` → `stic_personal_environment_contacts_1`),
  el mismo segundo paso que `inc/stic-family.php`, en una tanda;
- escribe en el log del servidor cuando el CRM contesta con error, en vez de
  callárselo;
- **junta a la misma persona repetida** (las altas de octubre crean a veces un
  contacto nuevo para un familiar que ya estaba: Jorge Flores tiene a «Carmen
  Soria Tena» dos veces); se queda una fila con el móvil y el correo que haya.

La caché de la familia es `familia2` (la `familia` del primer intento guardaba
la forma vieja). Si una ficha sigue sin familia, `&pl_diag=1` enseña la llamada.

**Caché de lo que cambia poco.** La ficha (`sticpa_pl_ficha()`, clave `ficha`) y
la familia (`familia2`) van ahora en la caché de estructura del servidor (24 h,
las tira «Refrescar»; el pañuelo borra la suya al guardar). Lo que cambia un
sábado —asistencia y avisos— sigue sin cachearse aquí. Es caché del SERVIDOR:
nada de salud se queda en el móvil.

## 9. Qué queda por decidir

- ~~El formulario de «datos por revisar» del resumen es un duplicado.~~
  **Hecho el 01/09/2026:** el resumen se queda con el aviso —que es lo que sabe
  hacer bien— y un enlace a `?ver=sueltos`. El manejador del POST se deja en pie
  para que un enlace viejo o un botón atrás no den un error raro.
- **No hay flechas en las vistas A-Z y por curso.** Recorrer trescientas fichas
  con el pie es un gesto raro; hoy las flechas recorren el grupo, que es la
  lista que alguien se lee entera de verdad.
- **Nadie da de alta a una persona nueva desde aquí** (ver §7).
