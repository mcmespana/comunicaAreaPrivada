# Eventos e inscripciones — qué se pinta y quién puede apuntarse

Cómo se pintan los eventos (listado, ficha de detalle e inscripción) y, sobre
todo, **cómo se decide a qué eventos puede apuntarse cada persona**, que es la
parte nueva y la que más cuesta entender.

El formato vive en [`inc/stic-events.php`](../../inc/stic-events.php); la
audiencia, en [`inc/stic-event-audience.php`](../../inc/stic-event-audience.php).

> Los campos del CRM de este módulo están en
> [`CAMPOS.md`](CAMPOS.md) §1 → Eventos, que es **la fuente de la verdad**.
> Verificado contra el CRM por MCP el 09/09/2026.

---

## 1. Lo primero, porque cambia cómo se piensa todo lo demás

**Los grupos de seguridad del CRM no protegen el área privada.**

El área privada **no** se conecta al CRM como la persona que ha entrado: se
conecta con **un usuario técnico** (`SugarRestApiCall::login()`, con las
credenciales del plugin). Los grupos de seguridad de SuiteCRM —que sí separan
por delegación cuando un monitor entra en el CRM con su cuenta— **no filtran ni
una fila** de lo que lee el área privada.

Consecuencia práctica: **todo lo que no filtre el plugin, se ve.** Hasta el
09/09/2026 «Eventos» no filtraba nada, así que una madre de Reus veía —y podía
apuntarse a— la convivencia de Castellón, y los tres cursos de la ESO veían las
sesiones semanales del MIC, que son de 4.º, 5.º y 6.º de primaria.

La delegación se filtra en el plugin comparando `assigned_user_id`, igual que ya
hace Pasar Lista (`sticpa_pl_delegation()`). Es la misma regla de `CLAUDE.md`:
todo lo que se crea en el CRM va asignado a su delegación, y de ahí cuelga
todo lo demás.

---

## 2. Qué se usa HOY (campos que ya existen en `stic_Events`)

| Campo CRM | Dónde se ve | Notas |
|-----------|-------------|-------|
| `name` | Título de la tarjeta y de la ficha | Obligatorio: sin nombre el evento no se pinta |
| `start_date` | Cápsula de fecha + "del 1 al 10 de julio de 2026" | Sin fecha, la cápsula muestra un icono genérico |
| `end_date` | Rango de fechas y cálculo de duración | Si falta, se asume evento de un día |
| `status` | Chip de estado (etiqueta traducida del desplegable) | El valor crudo (`registration`…) no se muestra nunca |
| `description` | Bloque "Sobre esta actividad" de la ficha | Texto plano; los saltos de línea se respetan |
| `type` | Se recupera, aún sin uso visual | Reservado para agrupar/filtrar por tipo |
| `assigned_user_id` | No se ve | **La delegación del evento.** Decide quién puede apuntarse (§3) |
| `ajmcm_filtro_edades_c` | No se ve | **Los cursos a los que va dirigido.** Decide quién puede apuntarse (§3) |

**"Ya celebrado"** no es un campo: se calcula con `end_date` (o `start_date` si
no hay fin). Los eventos pasados se muestran apagados, al final de la lista y
sin botón de inscripción.

---

## 3. LA AUDIENCIA: quién puede apuntarse a qué

Tres ejes, y son tres a propósito. Se cumplen **todos a la vez** (es un Y).

```
1. ÁMBITO   ¿de quién es el evento?      → assigned_user_id + ajmcm_ambito_c (+ ajmcm_delegaciones_c)
2. PERFIL   ¿a qué papel va dirigido?    → ajmcm_dirigido_a_c
3. CURSO    ¿de qué cursos escolares?    → ajmcm_filtro_edades_c
```

Los dos casos reales que hay que poder expresar:

| Caso | Ámbito | Perfil | Curso |
|---|---|---|---|
| Sesiones semanales del MIC de Castellón | local (asignado a Castellón) | *(vacío)* | 4.º, 5.º y 6.º de primaria |
| Congreso nacional de monitores | nacional | monitores | *(vacío)* |
| Cena de Navidad de Castellón con Burriana | `interdelegaciones` (asignado a Castellón, invitada Burriana) | *(vacío)* | *(vacío)* |
| Encuentro de miembros COM-LC de la delegación | local | `grupo` (miembros del MCM) | *(vacío)* |

### 3.1 Por qué tres campos y no uno

Meter «monitores» y «4.º de primaria» en el mismo desplegable parece más
cómodo, y es la forma de acabar sin poder decir «los monitores de 4.º» ni
«cualquiera de 4.º». Son **dos preguntas distintas sobre la misma persona**: qué
papel tiene y en qué curso está.

Es el mismo error, en otra parte del CRM, que confundir `ajmcm_segmento_com_c`
(el segmento del grupo) con `ajmcm_nivel_com_c` (el itinerario personal): dos
ejes **sin ninguna correspondencia entre ellos**, y que solo se parecen en que
los dos usan números romanos.

### 3.2 De dónde sale el dato de la PERSONA

| Eje | De dónde | Coste |
|---|---|---|
| Delegación | `assigned_user_id` del contacto, ya en sesión (`sticpa_pl_delegation()`) | 0 llamadas |
| Perfil | `Contacts.stic_relationship_type_c`, ya en sesión (`scp_relationship_raw`) + los `relationship_type` de sus relaciones vigentes | 0 ó 1 llamada, cacheada |
| Curso | `stic_Contacts_Relationships.ajmcm_curso_escolar_c` de sus relaciones **de participante** vigentes | la misma llamada de arriba |

La llamada es `sticpa_pl_mis_rels()`, que **ya existía** para Pasar Lista: se le
añadieron dos campos (`active` y `ajmcm_curso_escolar_c`) a la misma petición.
Dos campos más en la misma llamada son gratis; una llamada nueva no. Y solo se
pide **si algún evento de la lista restringe** por perfil o por curso: un
listado sin restricciones no la paga.

⚠️ **El curso de una relación de MONITOR es el de SU GRUPO, no el suyo.** En los
datos reales hay monitoras adultas con `5_primaria` en su relación de monitora.
Por eso el curso se lee **solo de las relaciones de participante**
(`participante_mic_com` y `grupo`). Contarlo mal metería a una monitora en los
eventos de 5.º de primaria y —peor— la dejaría fuera de los de su edad.

⚠️ **Se comprueba el PERFIL ACTIVO, no quien inició sesión.** Cuando una madre
está viendo a su hija, la inscripción es de la hija (`scp_user_id` ya es la
hija), así que la audiencia que se comprueba es la de la hija. Es lo correcto,
y es gratis: la sesión ya lo tenía resuelto.

### 3.3 Qué se hace cuando NO SE SABE

Es la parte que decide hacia qué lado se falla, y hay dos formas de fallar mal:
esconder de más (el área parece rota: «no hay eventos») y esconder de menos
(alguien se apunta a lo que no le toca). La regla es la misma distinción que
salvó a los monitores de quedarse sin menú (`scp_role_resolved`): **un vacío
resuelto es un dato; un vacío por no haber podido preguntar, no.**

| Situación | Qué se hace | Por qué |
|---|---|---|
| No sabemos la delegación de quien mira | **No se esconde nada** | Un problema de sesión no puede vaciar la pantalla |
| El evento no tiene delegación | **No se esconde a nadie** | Es de todas |
| El CRM contestó: la persona no tiene ningún papel | **Sí se esconde** un evento restringido por perfil | Es un «no» de verdad |
| No se pudo preguntar por sus papeles | **No se esconde nada** | No es un «no», es un «no sé» |
| La persona no tiene curso escolar propio | **El filtro de cursos no se le aplica** | Un monitor no tiene curso: si se aplicara, los monitores del MIC quedarían fuera de las sesiones del MIC |
| El campo no existe todavía en el CRM | **No restringe** y ni se le pide al CRM | Se puede desplegar hoy y rellenar el CRM mañana |

### 3.4 Dónde se comprueba (cinco sitios, y solo uno cuenta)

| Sitio | Qué hace | Papel |
|---|---|---|
| `pages/list_stic_events.php` | Quita de la lista lo que no es tuyo | Cortesía |
| `inc/stic-calendar.php` → `sticpa_gather_calendar_data()` | Quita de la **agenda** y del widget «Próximas actividades» de la home lo que no es tuyo | Cortesía |
| `pages/single_stic_events.php` | Sin botón, y **explica el motivo** | Cortesía |
| `pages/single_stic_registrations.php` | No enseña el formulario | Cortesía |
| `inc/stic-action.php` → `prefix_admin_single_stic_registrations()` | **No crea la inscripción** | **EL guard** |

> **La fila del calendario se añadió el 20/09/2026, y faltaba.** Esta tabla
> tenía cuatro filas porque se pensó en «el listado de Eventos», y el
> calendario hace **su propia consulta** a `stic_Events`, que alimenta dos
> pantallas más. O sea que alguien de Castellón veía en su agenda y en su home
> las convivencias de Vila-real, con su botón «Inscríbete» —falso: el guard las
> rechazaba—. Cubierto por `tests/CalendarAudienceTest.php`.
>
> **La regla, para no repetirlo:** cada consulta a `stic_Events` es un sitio
> nuevo donde filtrar. No basta con que «ya lo hace Eventos».

Los cuatro primeros son interfaz. El último es el que importa: el endpoint de
guardado se alcanza con un POST y el id del evento en la mano. Si la
inscripción no debe existir, es ahí donde no se crea. Es la misma doctrina que
el guard anti-duplicado, que está justo al lado.

La ficha **explica** por qué no puedes en vez de esconder el evento: a una ficha
se llega por un enlace que alguien te pasa por WhatsApp, y un «no puedes» sin
motivo es la peor pantalla posible.

### 3.5 Qué cambia el día que esto entra (mirado en el CRM real)

Hay que saberlo antes de desplegar. Comprobado el 09/09/2026:

- En el CRM hay **5 eventos**, y **los cinco están asignados a la misma
  delegación** (la del piloto de Castellón).
- Las personas, en cambio, están repartidas entre **una decena de usuarios de
  delegación** distintos.

O sea que, en cuanto el filtro entra, **quien no es de esa delegación deja de
ver esos cinco eventos** y le sale el estado vacío («Cuando se abra la
inscripción de una actividad, aparecerá aquí»). Eso es lo correcto —esos
eventos no son suyos—, pero es un cambio visible: hasta ahora los veía todo el
mundo. Lo que hay que hacer no es tocar el filtro, es **que cada delegación
cree sus eventos** y los deje asignados a su usuario, como todo lo demás.

Si hiciera falta volver atrás mientras se ordena el CRM, se apaga sin
desplegar con el filtro de §3.6.

### 3.6 Cómo se apaga

```php
add_filter('sticpa_event_audience_enabled', '__return_false');   // todo
add_filter('sticpa_event_audience_field_perfiles', fn() => 'otro_campo_c');
add_filter('sticpa_event_audience_perfil_map', /* … */);         // el vocabulario
add_filter('sticpa_event_audience_non_delegation_users', fn() => array('1', '17'));
```

---

## 4. Los campos de la audiencia

En Pasar Lista y en Coordinación tampoco queda nada pendiente
(`PASAR-LISTA-CAMPOS-CRM.md` §2 y `PASAR-LISTA-COORDINACION.md` §6 tenían marcas
de «por crear» obsoletas, ya corregidas).

## ✅ CREADOS — ya no queda nada por crear

**Los cinco existen en el CRM**, verificados uno a uno por MCP el **10/09/2026**
con el nombre exacto que esperaba el código:

| Campo | Tipo real en el CRM | Para qué |
|---|---|---|
| `ajmcm_lugar_c` | `varchar(255)` | El nombre del sitio. **El que más se nota** |
| `ajmcm_direccion_c` | `varchar(255)` | La dirección completa |
| `ajmcm_mapa_c` | **`url`(255)** | El enlace al mapa (mejor tipo del que se pidió, que era texto) |
| `ajmcm_dirigido_a_c` | **`enum`** ⚠️ ver abajo | A qué perfiles va dirigido |
| `ajmcm_ambito_c` | `enum(100)` | Local o de todas las delegaciones |

**Están los cinco vacíos en los cinco eventos** (10/09/2026), así que de momento
no restringen nada y el área se comporta igual que ayer. Empiezan a hacer efecto
en cuanto alguien los rellene, evento por evento.

> ⚠️ **`ajmcm_dirigido_a_c`: el código no casa con la lista del CRM.** Leída en
> Studio el 08/10/2026, es la de etapa (`MIC`, `COM`, `LC`…) y §4.2 espera
> perfiles: un evento marcado así se escondería a todos. Está sin resolver.
> De `ajmcm_ambito_c` está confirmada `local`; la de «nacional», no. Ficha en
> [`CAMPOS.md`](CAMPOS.md) § Lo que queda por revisar.

### ✅ `ajmcm_dirigido_a_c` ya es MÚLTIPLE

Se creó simple (10/09/2026) y el 25/09/2026 el CRM ya lo devuelve como
`multienum`: se puede decir **«monitores Y coordinación» en un mismo evento**.
Los valores llegan envueltos en circunflejos (`^participante_mic_com^`) y el
troceador los aguanta (`sticpa_event_audience_multi()`, con test propio), igual
que aguantaba la forma simple. El código no se tocó.

---

## 4. Los campos y por qué son como son

Las fichas de abajo se quedan aunque los campos ya existan: explican **por qué**
son así, que es lo que hace falta el día que alguien se plantee cambiarlos.

> **`ajmcm_filtro_edades_c` NO está en la lista, y esto es lo bueno del asunto.**
> No solo existe y está relleno: **usa el MISMO desplegable
> (`ajmcm_curso_escolar_c_list`) que el campo de la persona**, no una copia. O
> sea que los dos lados del filtro de cursos comparten la lista y **no pueden
> divergir nunca**: quien añada un curso lo añade en los dos sitios a la vez.
> Nada que crear, nada que ampliar y nada que sincronizar. Ver §4.3.

---

### Los dos de la audiencia

Uno de ellos es opcional. El de los cursos **ya existía**.

### 4.1 `stic_Events` → `ajmcm_dirigido_a_c` ✅ **creado**

| | |
|---|---|
| **Módulo** | `stic_Events` (Eventos) |
| **Etiqueta** | Dirigido a |
| **Tipo** | Selección múltiple (`multienum`) — verificado el 25/09/2026 |
| **Obligatorio** | No |
| **Por defecto** | *(vacío = para todos)* |

| Clave interna | Etiqueta |
|---|---|
| `grupo` | Miembros del MCM (con grupo) |
| `monitor` | Monitores/as |
| `participante_mic_com` | Participantes de MIC y COM |
| `coordinacion` | Equipo de coordinación |
| `familiar_menor` | Familias |

**Por qué múltiple:** un encuentro puede ser de monitores **y** de coordinación,
y con un desplegable simple habría que crear dos eventos.

**Por qué estas claves y no otras:** son **literalmente las de
`relationship_type`**, las que ya usa el CRM para decir qué es cada persona. No
es un vocabulario nuevo, y por eso el mapa
(`sticpa_event_audience_perfil_map()`) es casi la identidad: dos listas que
significan lo mismo acaban divergiendo, y una que no existe no. `coordinacion`
es el único agrupador —cubre `coordinacion_mic_com` y
`acompanamiento_mic_com`—.

⚠️ **«Miembros COM-LC» se dice con `grupo`, y no hay clave «laico».** Ser del
MCM es tener `grupo` —del COM o laico, la ficha es la misma—; encima puedes ser
monitor. El área ya tuvo un rol 'laico' que buscaba `com-lc`, `laic` y
`grupo com`, tres cadenas que no existen en este CRM, y que por tanto no se
disparó jamás. Ver [`CAMPOS.md`](CAMPOS.md) §2.

**Si se añade un valor nuevo al desplegable y se olvida el mapa**, no pasa nada
grave: una clave que no está en el mapa casa con el papel del mismo nombre.

### 4.2 `stic_Events` → `ajmcm_ambito_c` ✅ **creado** *(era opcional)*

| | |
|---|---|
| **Módulo** | `stic_Events` (Eventos) |
| **Etiqueta** | Ámbito |
| **Tipo** | Desplegable (`enum`) |
| **Obligatorio** | No |
| **Por defecto** | *(vacío = se deduce de la delegación)* |

| Clave interna | Etiqueta |
|---|---|
| `local` | Solo su delegación |
| `nacional` | Todas las delegaciones |
| `interdelegaciones` | Varias delegaciones (la que organiza y las invitadas, §4.4) |

**Para qué, si ya se deduce.** Vacío, el ámbito se saca de `assigned_user_id`:
con delegación es local, sin delegación (o asignado al «Administrador MCM») es
de todas. Eso cubre lo normal. El campo hace falta para el caso que no se puede
deducir: **un evento que organiza Castellón y que aun así es para todas las
delegaciones** —el congreso lo monta una delegación, pero va todo el mundo—.
Sin el campo habría que dejarlo sin asignar, y `CLAUDE.md` dice que todo va
asignado a su delegación por el grupo de seguridad.

### 4.3 `stic_Events` → `ajmcm_filtro_edades_c` ✅ **nada que tocar**

Está creado, **relleno** (las sesiones del MIC llevan
`^4_primaria^,^5_primaria^,^6_primaria^`) y —lo importante— **usa el mismo
desplegable que el campo de la persona**: `ajmcm_curso_escolar_c_list`.

```
stic_Events.ajmcm_filtro_edades_c            ┐
                                             ├── ajmcm_curso_escolar_c_list
stic_Contacts_Relationships.ajmcm_curso_escolar_c ┘
```

Eso es lo que hace que el filtro funcione y siga funcionando. Se comparan clave
a clave, y como **no son dos listas sino una**, no pueden divergir: el día que
alguien añada un curso, lo añade en los dos lados a la vez. (Si fueran dos
listas, el día que una guardara `1_eso` y la otra `eso_1` el filtro dejaría de
casar y nadie vería un error: simplemente todo el mundo pasaría el filtro.)

Dominio completo en [`CAMPOS.md`](CAMPOS.md) §1 → Relaciones con Personas:
`3_primaria` … `6_primaria`, `1_eso` … `4_eso`, `1_bachillerato`,
`2_bachillerato`, `fp_gm`, `fp_gs`, `universitario`, `otros`, `na`.

⚠️ **`na` [NA] no es un curso: es «no aplica».** Para el filtro cuenta como *no
tener curso*, no como un curso que no casa con ninguno — si contara como curso,
una persona marcada `na` quedaría fuera de cualquier evento que restrinja
cursos. `otros` sí es un curso, y casa solo con `otros`
(`sticpa_event_audience_cursos_no_aplica()`).

### 4.4 `stic_Events` → `ajmcm_delegaciones_c` ✅ **creado** (24/12/2026)

Para compartir un evento entre varias delegaciones sin hacerlo nacional (la cena
de Navidad de Castellón y Burriana). El evento sigue siendo de UNA delegación, la
que organiza (`assigned_user_id`): ella lo edita, cobra, da plazas y hace el
check-in, y las inscripciones y los pagos son suyos, como siempre. Las invitadas
lo ven en la web y en la app y su gente se apunta; en Comunica Tools, cada una ve
a **sus** inscritos y el total en números (`comunicaTools:docs/EVENTOS.md`
§Varias delegaciones).

**Cómo se creó en el CRM** (Administración), por si hay que repetirlo:

1. **Editor de listas desplegables** → `ajmcm_ambito_c_list` → añadir la clave
   `interdelegaciones` con la etiqueta «Varias delegaciones» → Guardar.
2. **Estudio** → Eventos → Campos → Añadir campo:

| | |
|---|---|
| **Tipo** | Selección múltiple (`multienum`) |
| **Nombre** | `ajmcm_delegaciones` (Studio añade `_c`) |
| **Etiqueta** | Delegaciones invitadas |
| **Lista** | `ajmcm_procendencia_c_list` (la de «MCM Local», **ya existe**) |
| **Obligatorio** | No |

3. (Si se quiere ver en el CRM) Estudio → Eventos → Diseños → Vista de edición y
   de detalle: ponerlo junto a «Ámbito».

**Comprobado el 24/12/2026** con un evento de prueba en el CRM real, creado y
editado por la API: el ámbito y las invitadas se guardan como espera el código
(`^burriana^,^nules^`). Con el valor guardado, las reglas de la app y de Comunica
Tools dejan verlo a la que organiza y a las dos invitadas, y a ninguna otra.

Si el campo faltara, un evento con ese ámbito se comportaría como local: nadie de
más lo ve. Un campo nuevo, Comunica Tools y la app lo notan solos (10 minutos como
mucho); **la web guarda 6 horas la lista de campos del CRM**.

**A dónde se inclina la duda.** Una clave que no se conoce no invita a nadie, y
la lista no cuenta si el ámbito es otro. Las claves se traducen al usuario de cada
delegación con `sticpa_ext_mcms()` (`inc/stic-externos.php`), que tiene copia en
el middleware, en Comunica Tools y en los formularios: una delegación nueva va en
las cuatro ([`REGLAS-COMPARTIDAS.md`](REGLAS-COMPARTIDAS.md)).

**Para el futuro, sin empezar:** un evento conjunto con salidas distintas
(Benicarló, con autobuses desde Castellón, Nules y Burriana a distinta hora).
Primera idea: un solo evento con «puntos de salida» (lugar, hora, delegación) que
se eligen al apuntarse; eventos hijos, solo si cambian también precio, plazas o
responsables.

---

## 5. Los campos que se pintan, y los nombres que estaban mal

`sticpa_event_optional_fields()` declara los campos que la ficha pinta sola si
existen en el CRM. Pedía tres que **NO EXISTEN**, y que sí existen con otro
nombre: o sea que el aforo, el horario y la ventana de inscripción estaban
rellenos en el CRM, no se pintaban, y la lista invitaba a crear campos
duplicados. Corregido el 10/09/2026:

| Lo que el código pedía | Lo que hay de verdad en el CRM |
|---|---|
| `capacity` | **`max_attendees`** (entero) |
| `start_time` | **`timetable`** (texto libre con el horario) |
| `registration_end` | **`ajmcm_end_inscripcion_c`** + `ajmcm_start_inscripcion_c` (§5.2) |
| `price` | **`price`** ✅ coincidía |
| `location` / `city` / `address` | No existen. Se sustituyen por `ajmcm_lugar_c` y `ajmcm_direccion_c`, **ya creados** (§5.3) |

### 5.1 Un 0 no es una respuesta

Los cinco eventos del CRM tienen `max_attendees = 0` y `price = 0.00`: es el
valor por defecto de SuiteCRM, no un dato. Sin tratarlo, la ficha decía:

- **«Plazas 0»**, que se lee como *no hay plazas* — exactamente lo contrario de
  *sin límite*, que es lo que significa;
- **«Precio 0,00 €»** en TODAS las actividades.

Y con el precio no se arregla poniendo «Gratis»: nadie ha dicho que sea gratis,
solo que el campo está sin rellenar, y equivocarse con el dinero es la peor
forma de equivocarse. Así que un 0 en estos dos campos **no se enseña**
(`'skip_zero' => true`).

Por lo mismo, **la duración no se cuenta si no es una duración**: «Sesiones
semanales 2026-2027» va de septiembre a junio y la ficha decía «Duración: 231
días». Es cierto y no significa nada — eso no es una actividad de 231 días, es
un curso. Por encima de un mes (`sticpa_event_max_dias_duracion`) el número es
ruido y se deja fuera; las fechas ya están en la cabecera.

### 5.2 La ventana de inscripción, que además cierra la inscripción

`ajmcm_start_inscripcion_c` y `ajmcm_end_inscripcion_c` existían desde antes
que esta pantalla y no se miraban. Ahora son un dato clave («Hasta el 25 de
octubre», «Se abre el 1 de octubre») **y deciden si se puede apuntar**, que es
justo lo que este documento llamaba «la forma limpia» de cerrar una inscripción
sin que nadie tenga que acordarse de cambiar el estado a mano.

| Estado | Cuándo | Qué pasa |
|---|---|---|
| `sin_datos` | los dos campos vacíos | **abierta** — ver la regla de abajo |
| `antes` | aún no se ha abierto | sin botón, chip «Inscripción no abierta» |
| `abierta` | dentro de plazo | botón, y la fecha límite a la vista |
| `cerrada` | el plazo terminó | sin botón, chip «Inscripción cerrada» |

**Regla de seguridad:** hoy solo **1 de los 5 eventos** del CRM tiene estas
fechas, así que el vacío cuenta como *abierta*. Tratarlo como cerrada dejaría
el área sin poder apuntarse a nada. Misma doctrina que la casilla de Pasar
Lista.

El día de fin **cuenta entero** (hasta las 23:59): un plazo «hasta el 25» que
cierra a las 00:00 del 25 le roba un día a la gente.

⚠️ **Y el chip lo dice, aunque el CRM diga otra cosa.** `status` está en
`registration` («Inscripción abierta») en los cinco eventos, lo pongan al día o
no. Sin esto, una tarjeta decía «INSCRIPCIÓN ABIERTA» y justo debajo «Cerrada
el 6 de septiembre»: es la clase de pantalla que hace que nadie se crea nada de
lo que pone. **Cuando hay fechas, mandan las fechas**
(`sticpa_event_registration_chip()`).

El bloqueo por fechas pasa por las MISMAS cuatro puertas que la audiencia
(§3.4), guardado incluido, y por la misma fuente única:
`sticpa_event_signup_block()`. Si las fechas del CRM estuvieran mal y hubiera
que desactivarlo:

```php
add_filter('sticpa_event_registration_window', function ($w) {
    return array('estado' => 'sin_datos', 'start_ts' => null, 'end_ts' => null, 'abierta' => true);
});
```

### 5.3 El lugar: tres campos (ya creados) y el botón del mapa

Es el dato que más se echa en falta. En el CRM existe un módulo de ubicaciones
(`stic_events_fp_event_locations`, una relación) y **se ha decidido no usarlo**:
para un puñado de eventos por delegación y curso, mantener un catálogo de
sitios es más trabajo del que ahorra, y además costaría una consulta más por
listado. El precio de decidirlo así es que «Casa de Espiritualidad» se acabará
escribiendo de cinco maneras, como ya pasa con `cursos_c`; se asume **porque
este dato se lee, y no se filtra ni se agrupa por él**.

#### `ajmcm_lugar_c` — Lugar (texto) ✅ **creado**

| | |
|---|---|
| **Módulo** | `stic_Events` |
| **Tipo** | Texto (255) |
| **Obligatorio** | No, pero es el que hay que rellenar siempre |

El **nombre corto** del sitio: «Casa de Espiritualidad, Benigànim». Sale en la
**tarjeta del listado** y en la ficha, así que conviene que quepa en una línea
de móvil.

#### `ajmcm_direccion_c` — Dirección (texto) ✅ **creado**

| | |
|---|---|
| **Módulo** | `stic_Events` |
| **Tipo** | Texto (255) |
| **Obligatorio** | No |

La **dirección completa**: «C/ Santiago 24, 28200 San Lorenzo de El Escorial».
Solo en la ficha, y es lo que se le manda al mapa (es más preciso que el
nombre). Son dos campos y no uno porque hacen dos cosas: uno cabe en la
tarjeta y el otro sirve para llegar.

#### `ajmcm_mapa_c` — Enlace del mapa (URL) ✅ **creado** *(y sigue siendo opcional de verdad)*

| | |
|---|---|
| **Módulo** | `stic_Events` |
| **Tipo** | URL (o texto) |
| **Obligatorio** | No |

**El botón del mapa NO necesita este campo.** Con el nombre del sitio ya se
arma una búsqueda de Google Maps, así que el botón funciona desde el primer día
con `ajmcm_lugar_c` relleno. Si hiciera falta pegar un enlace, no habría botón
hasta que alguien se acordara de hacerlo en cuarenta eventos.

Este campo es **el arreglo** para cuando la búsqueda no acierta —de «Casa de
Espiritualidad» hay unas cuantas— o cuando ya se tiene el enlace bueno. Si está
relleno, manda él.

```
ajmcm_mapa_c        →  se usa tal cual
si no, dirección    →  búsqueda de Google Maps
si no, lugar        →  búsqueda de Google Maps
si no hay nada      →  no hay botón
```

⚠️ **Solo se aceptan `http` y `https`.** El valor lo escribe una persona en el
CRM, así que quien tenga cuenta podría dejar un `javascript:…` en un enlace que
después pulsa una familia. Un esquema que no valga se descarta y se cae a la
búsqueda (`sticpa_record_safe_url()`).

#### Cómo se ve

El dato «Lugar» de la ficha **entero** es el enlace, no un icono al final: en un
móvil, 44px de alto por todo el ancho se acierta con el pulgar y un icono de
18px no. La flecha del final es la señal de que se puede tocar, no el objetivo.
Se abre en otra pestaña con `rel="noopener noreferrer"`, y el lector de pantalla
oye «Ver en el mapa: …», que una flecha sola no dice a dónde lleva.

No compite con «Inscribirme»: sigue habiendo **una sola acción principal** por
pantalla (design.md §6.2). Es un dato que además se puede tocar.

Esto es genérico, no de eventos: `sticpa_record_detail_html()` acepta
`'link' => array('url', 'label')` en cualquier dato clave, así que el día que un
pago quiera enlazar a su recibo, ya está.

> El plugin **pregunta primero al CRM qué campos existen**
> (`sticpa_event_fields_to_request()`), así que declarar aquí un campo que aún
> no está creado no rompe nada: simplemente no se pide ni se pinta. Eso vale
> también para los campos de audiencia.

---

## 6. Pantallas

| Pantalla | Archivo | Qué muestra |
|----------|---------|-------------|
| Listado | `pages/list_stic_events.php` | Tarjetas con fecha, nombre, lugar y estado, **solo lo que viene** (lo ya celebrado está en «Inscripciones»). En dos bloques desde el 30/09/2026 (y **«Para apuntarte» arriba** desde el 08/10): **«Para apuntarte»** —**filtrado por audiencia**, y sin botón fuera de plazo— y **«Te has apuntado»** —lo que ya tienes inscrito, con «Mi inscripción», sin filtro de audiencia, igual que la ficha—. El chip del estado `registration` del evento dice «Inscripciones abiertas» (`sticpa_event_status_label()`); «Mis inscripciones» lleva un aviso con enlace a Eventos y no enseña el chip de `uninvited` («No invitado»). Antes lo inscrito se ocultaba y quien volvía a mirar si se había apuntado no lo encontraba. El evento → inscripción sale de `prefix_user_active_registration_map()` |
| Detalle | `pages/single_stic_events.php` | Ficha completa + botón de inscripción, o el motivo por el que no lo hay. **Con la información de la web** si el evento la tiene (§9) |
| Inscripción | `pages/single_stic_registrations.php` | Formulario con la tarjeta del evento arriba; o el aviso de que no es para ti |

El listado **ya no usa DataTables**: eran tres filas de "ETIQUETA: valor" por
evento y el buscador sobra con pocos eventos. Si algún día la lista crece
mucho, el sitio natural para un filtro (por tipo o por fecha) es
`sticpa_events_list_html()`.

---

## 7. Cómo se verifica la pantalla

Hay arnés de render offline, porque design.md §9 exige capturar a 375px y
mirarlo, y aquí no hay WordPress:

```bash
php tests/manual/render-events.php > /tmp/eventos.html
```

Pinta los cinco estados de la tarjeta, el estado vacío y las seis fichas
(completa, con ceros, con enlace de mapa propio, otra audiencia, fuera de plazo,
ya inscrito). Los meses
salen en inglés y **no es un fallo**: el doble de `date_i18n()` no tiene
idioma. Comprobado el 10/09/2026 en claro y en oscuro: sin scroll horizontal a
375px, ningún objetivo táctil por debajo de 44px y los chips por encima de
4,5:1 de contraste.

De hacer esa comprobación salieron dos arreglos que no eran de eventos:
`.stic-rec-btn` tenía `min-height: 42px` —el botón de las tarjetas y fichas de
los ocho módulos del área, incumpliendo la comprobación 5 de §9— y el chip
apagado usaba `--gray-500` sobre `--gray-100`, que da 4,39:1 cuando §3 exige
4,5. Ahora son 44px y `--gray-600` (6,87:1).

---

## 8. Qué NO hace falta

- **No hace falta un campo «abierto a inscripción»**: lo hacen `status` y las
  fechas de `ajmcm_start_inscripcion_c` / `ajmcm_end_inscripcion_c` (§5.2).
- **No hace falta un campo de audiencia en `Contacts`.** El papel de cada
  persona ya está en `stic_relationship_type_c` y en sus relaciones, y el curso
  en `ajmcm_curso_escolar_c` de la relación. Crear un «perfil para eventos» en
  la ficha de la persona sería una tercera fuente de verdad que alguien tendría
  que mantener a mano.
- **No hace falta tocar `target_audience`.** Existe (es de SinergiaCRM), está
  vacío en todos los eventos y es de selección simple. Se deja quieto: no se le
  mete nuestro vocabulario a un campo ajeno, y con uno solo no se puede decir
  «monitores Y coordinación».
- **No hace falta usar `ajmcm_etapa_c` para la audiencia** aunque sea el
  candidato natural. Dice a qué etapas sirve el evento **en Pasar Lista**, no a
  quién se le ofrece: un congreso de monitores marcado `^COM^` dejaría fuera a
  los monitores del MIC.

---

## 9. La información de la web, también aquí (24/09/2026)

Un evento tiene, además de `description`, **lo que se escribe para su página
pública** (`/actividades/?e=…`, repo comunicaFormularios): el cartel, el lema,
el cuerpo largo y los documentos subidos al evento. Campos `web_*_c`, en
[`CAMPOS.md`](CAMPOS.md) §1 → Eventos. Hasta ahora eso solo se veía fuera; la
ficha del evento lo pinta ahora dentro.

| Qué | Dónde |
|---|---|
| Renderizador del cuerpo (HTML del editor, con lista blanca) | [`inc/eventos-cuerpo.php`](../../inc/eventos-cuerpo.php) — **el mismo fichero** que usa la web |
| Llevarlo a la ficha, documentos y endpoint | [`inc/stic-event-web.php`](../../inc/stic-event-web.php) |
| Estilos | `css/custom-style.css` §59 |
| Pruebas | `tests/EventWebTest.php`; render en `tests/manual/render-events.php` |

### 9.1 Un fichero, dos repos

`inc/eventos-cuerpo.php` **es el original**. comunicaFormularios tiene una
copia (`eventos_cuerpo.php`) que trae sola su Action
`sync-cuerpo-eventos.yml`, como con `CAMPOS.md`. Se edita aquí; allí se pisa.
Existe para que una actividad se lea **igual** en la web, en el modal de la
convivencia de los formularios y aquí, y se escriba una sola vez.

El renderizador trabaja en dos pasos —texto → **bloques** → HTML—, y los
bloques son el contrato: el día que el mismo contenido tenga que ir en un
**correo**, se escribe otro pintor sobre los mismos bloques.

### 9.2 Qué enseña la ficha

- El **cartel** arriba, entero y a su tamaño. Por orden: `web_cartel_c`, la
  imagen con la que empiece el cuerpo, la primera imagen subida al evento.
  Su hueco sale reservado si se saben sus medidas (`inc/stic-image-size.php`):
  se apuntan la primera vez que alguien ve la imagen (las de fuera, por el cron
  de WordPress). En esa primera visita los datos aún bajan al llegar el cartel.
- El **lema** bajo el título.
- **«Toda la información»**: el cuerpo, la galería (el resto de imágenes
  subidas) y los PDF para descargar, con el nombre que se les puso en el CRM.
- **«Ver la página pública»**, solo si `web_publicar_c` está marcada.

⚠️ **Con cuerpo de la web, la `description` NO se enseña.** Contaban lo mismo
dos veces con palabras distintas, y la `description` es donde el equipo apunta
notas. Sin cuerpo, la ficha sigue como antes («Sobre esta actividad»).

Se pinta **aunque el evento no esté publicado**: `web_publicar_c` decide si hay
página pública, no si la información existe (misma decisión que el modal de la
convivencia). La audiencia la sigue decidiendo el área.

El listado **no** pide `web_cuerpo_c` (`sticpa_event_fields_to_request($objSCP)`
sin el segundo parámetro): diez cuerpos largos para no pintarlos. Solo la ficha
(`…, true`).

### 9.3 Los documentos: endpoint propio, con permisos

Se sirven por `admin-post.php?action=sticpa_evento_archivo&e=<evento>&d=<doc>`,
que comprueba, por este orden: **sesión abierta**, que el documento **cuelga de
ese evento** (relación `stic_events_documents_1`) y que el evento **es para
quien lo pide** (`sticpa_event_audience_check`, la misma que la inscripción).
Cualquier otra cosa, 404. Tipos: PDF, JPG, PNG, GIF, WEBP (sin SVG).

No se usa `/archivo.php` de la web (solo sirve los de eventos publicados) ni la
descarga genérica de Documentos. Un `/archivo.php?d=<id>` escrito a mano en el
cuerpo se reescribe a este endpoint **si ese documento es del evento**.

La lista de documentos de cada evento se cachea **10 minutos** (transient
`sticpa_evdocs_*`): subir un PDF tarda hasta eso en verse aquí.

### 9.4 El cuerpo es HTML: el cutover (24/09/2026)

El cuerpo pasa de `web_cuerpo_c` (TextArea en Markdown, un drama de escribir
en la caja de Sinergia) a **`web_cuerpo_html_c`, un campo WYSIWYG** (TinyMCE):
títulos en grande mientras se escribe. Studio no deja cambiar el tipo de un
campo ya creado, así que es un campo NUEVO. **Sin compatibilidad con
Markdown**: los eventos viejos se migran a mano.

Qué se acepta y en qué se convierte está en la cabecera de
`inc/eventos-cuerpo.php`; lo esencial: Título 1 = sección, Título 2 =
subtítulo, Cita = aviso, **un enlace solo en su párrafo = botón**, la primera
imagen = cartel, imágenes seguidas = galería. Todo estilo se ignora.

Cuatro secciones tienen formato propio según su Título 1: **Preguntas
frecuentes** (cada Título 2, una pregunta que se despliega), **Qué llevar**,
**Qué incluye** (con «No incluye» de Título 2) y **Plan de viaje** o **Plan de pagos** (cada
Título 2, una parada). Acaban en el siguiente Título 1 o en una línea
horizontal; las reconoce `mcm_cuerpo_seccion()`.

**Orden del cutover, y por qué ese orden.** Pedir a la API un campo que no
existe tumba la consulta entera (400) y la web se queda sin eventos, así que:

1. Crear `web_cuerpo_html_c` en Studio (WYSIWYG) con la plantilla por defecto
   (`comunicaFormularios/inicio/plantilla-evento.html`) y desplegar.
2. Pasar el texto de los eventos al campo nuevo.
3. Mezclar los dos PR (este y el de formularios) → se despliegan.
4. Después, y solo después, borrar `web_cuerpo_c` en Studio.

Entre 1 y 3 la web sigue leyendo el campo viejo; desde 3, el nuevo. No hay
ventana sin eventos. El área privada no tiene riesgo (pide solo los campos que
existen), pero la definición de campos está cacheada 6 h: como la lista de
campos cambia, la clave de caché es otra y se refresca sola.

> ✅ **Resuelto (visto el 25/09/2026):** la descarga genérica de Documentos
> (`download_document()` en `inc/stic-action.php`) servía cualquier documento
> con su id y sin sesión. Hoy solo se llega a ella desde
> `prefix_admin_single_stic_documents()`, que pide antes la sesión
> (`sticpa_require_session()`) y que el documento sea tuyo
> (`sticpa_user_owns_record()`): lo cerraron los planes 001-003 (24/09/2026).

### 9.5 Dos arreglos del 25/09/2026 (TODO EV-1)

- **El cartel, a la izquierda.** Con cartel, desde 768 px la ficha va en dos
  columnas: el cartel a la izquierda y los datos, el cuerpo y el botón a la
  derecha, como la página pública (`.stic-rec-split`, CSS §59). En móvil no
  cambia: el cartel arriba y el resto debajo.
- **La agenda y la home llevan a la FICHA**, no al formulario de inscripción.
  Por ese camino se aterrizaba en «Te inscribes a», que solo enseña el nombre,
  las fechas y la `description`: el cartel, el cuerpo y los documentos no se
  veían nunca. El formulario lleva además un enlace «Ver toda la información de
  la actividad».
- **La ficha se cura sola si falta el cuerpo.** La definición de campos va
  cacheada 6 h; un campo creado en Studio después no existía para el área hasta
  que caducaba, y la ficha salía sin cuerpo y sin error. Si a la ficha le falta
  `mcm_cuerpo_campo()`, vuelve a preguntar al CRM (una vez cada 15 minutos como
  mucho). Con los datos reales del CRM el cuerpo se pinta bien
  (`tests/EventWebTest.php`); si aun así no sale, abrir la ficha con
  `&refresh_fields=1` fuerza la definición nueva.

---

## 10. Gestionar la inscripción: preguntas, pago, cancelar y modificar (25/09/2026)

Hasta el 25/09/2026, desde el área solo se podía **apuntarse**. Todo pasa por el
mismo formulario (`pages/single_stic_registrations.php`) y el mismo handler
(`prefix_admin_single_stic_registrations()`); las piezas están en
`inc/stic-registrations.php` § «GESTIONAR LA INSCRIPCIÓN» y las pruebas —con el
handler de verdad y un CRM de mentira que apunta cada escritura— en
`tests/RegistrationManageTest.php`.

### 10.1 Preguntas simples (EV-6) — ✅ campos creados (01/11/2026)

Un evento sí/no con una o dos preguntas no necesita un formulario web avanzado.
En el evento se escribe la pregunta en una caja de texto:

```
Sí, voy en autobús;No, voy por mi cuenta
¿Cómo vienes? | Sí, voy en autobús; No, voy por mi cuenta
```

Opciones separadas por `;` (no por comas: «Sí, voy en autobús» lleva una); la
pregunta, opcional, delante de una `|`. Con menos de dos opciones no hay
pregunta. El formulario las pinta como opciones obligatorias, el valor viaja
como número y el servidor lo cambia por el TEXTO de la opción, que es lo que se
guarda en la inscripción (se lee en el CRM sin ir al evento). Una respuesta que
no está entre las opciones no se guarda.

Los campos **existen** (comprobado en la base el 01/11/2026): la pregunta va en el
EVENTO (`ajmcm_pregunta_1_c` / `ajmcm_pregunta_2_c` en `stic_Events`) y la respuesta en la
INSCRIPCIÓN (`ajmcm_respuesta_1_c` / `ajmcm_respuesta_2_c` en `stic_Registrations`; ficha en
`CAMPOS.md`). Antes de que existieran, hasta que
existan, el área no los pide ni enseña nada. Si se crean con otro nombre, se
cambia en `sticpa_event_question_fields()`.

### 10.2 El pago al inscribirse (EV-7)

Con `price` > 0, el formulario dice cuánto cuesta y pregunta **cómo se va a
pagar**. Se ofrecen solo los medios que existen en el desplegable
`payment_method` del CRM (la lista de candidatas es `bizum`, `transfer`,
`transfer_received`, `cash`, `direct_debit`, `card`; la API no valida los
`enum`, así que una clave que no esté en el CRM no se enseña). Domiciliación
pide un IBAN y se comprueba (módulo 97) antes de escribir nada.

| Medio | Qué pasa al inscribirse |
|---|---|
| Cualquiera | Se crea **UN** compromiso: importe = `price`, `punctual`, tipo `services`, primer pago hoy, **de quien organiza el evento** (su `assigned_user_id`, plan 041), atado a quien paga (el familiar si la sesión es de un participante, y el participante como destinatario) y a la inscripción. El CRM le genera solo su pago (`pending`, o `not_remitted` si es domiciliación) |
| Tarjeta, además | Se va al formulario de tarjeta con **ese pago pendiente** (`paymentId`). El formulario del CRM crea otro compromiso (no sabe pagar uno que ya existe), y a la vuelta **lo sustituye**: ver §10.2.1. Desde el 01/10/2026; antes con tarjeta no se creaba nada aquí |

⚠️ **El CRM tiene su propio automatismo.** Al guardar una inscripción con el
IBAN del tutor y un importe (lo que manda la renovación), crea él solo un
compromiso «… - Domiciliación - importe». No es un workflow (no hay ninguno de
inscripciones ni de compromisos, mirado por MCP el 25/09/2026): es código del
CRM, y su condición exacta no se ve desde aquí. Las inscripciones del área no
mandan ni el IBAN del tutor ni `ajmcm_registration_amount_c`, que es por lo que
no salía ningún compromiso. **Antes de crear, se mira si la inscripción ya tiene
uno: si lo tiene se completa ese, y si no se crea.** Es la misma salvaguarda de
la renovación, que cobró dos veces el 22/09/2026.

La ficha de la inscripción dice **cómo está el pago en una línea**
(`sticpa_registration_payment_state()`): «110,00 € · Pendiente de pagar ·
Transferencia», «Se cobra por domiciliación el 16 oct», «Pagado · Tarjeta» o
«No se pudo cobrar». Si hay algo que pagar, **«Pagar X € con tarjeta» es la
acción principal** y lleva al pago pendiente. Ya no enlaza al «compromiso»:
esa palabra no es de las familias (plan 041). Sin nada anotado y con precio
(inscripciones de antes del 01/10/2026), se paga por el precio del evento,
como antes.

⚠️ **Dos fallos del 02/10/2026, ya arreglados** (salieron con el pago de David
en el Congreso de Monitores):

- **El importe se guardaba ×100.** El área mandaba `amount = "35.00"` y el CRM
  guardó **3.500 €**: el usuario técnico de la API tiene la coma como separador
  decimal y el punto como el de miles. Ahora va `sticpa_crm_amount()`: sin
  decimales si es entero («35»), que se lee igual con cualquier preferencia, y
  con coma si lleva céntimos. Es el mismo fallo que ya tuvo el precio del evento.
- **El pago salía sin persona** y por eso no aparecía en Pagos: el CRM genera el
  pago al guardar el compromiso, antes de que el área le ponga la persona (por la
  API es una segunda llamada), y solo lo completa si viene de un FWA. Ahora el
  área le pone la persona al pago en cuanto lo crea, y Pagos enseña —y arregla—
  los que se quedaron así (`sticpa_payments_without_payer()`).

#### 10.2.1 Pagar con tarjeta (EV-9, 29/09/2026; plan 041, 01/10/2026)

> **La pantalla de pago es un resumen, no un formulario (02/10/2026).** Se ve
> qué se paga, cuánto, quién paga y cómo, y un único botón «Pagar 35,00 €».
> Nada es editable: lo que va al CRM son campos ocultos. **La excepción es el
> importe**, detrás de «Pagar otra cantidad» (descuentos, becas, arreglos con la
> delegación): se escribe la cantidad y el botón la repite. Si se cambia, la
> descripción del compromiso con tarjeta lo dice («Importe cambiado por la
> persona al pagar: 20.00 (lo indicado era 35.00)») y, al sustituir, el
> compromiso viejo se cierra igual con una nota «se pagaron X en vez de Y». Se
> trata como un descuento, no como un pago a medias: lo que no se pagó no queda
> pendiente. Si un día hacen falta pagos en partes, eso es otra cosa.

> **Desde el 01/10/2026 lo que se paga con tarjeta es un PAGO pendiente**, no
> una inscripción: `single_stic_payment_form&paymentId=<pago>`. El importe, el
> tipo y el dueño son los de ese pago. La marca es `[pago:<id>:<firma>]`, y a
> la vuelta `sticpa_pay_claim()` hace la **sustitución**:
> - el compromiso con tarjeta hereda las inscripciones y el tipo del viejo;
> - el viejo se cierra (fecha de fin y nota) y su pago sin cobrar pasa a
>   «anulado», o se borra si el CRM no tiene ese estado;
> - un intento que no se termina se cierra a las 24 h.
>
> **Desde el 01/12/2026 no espera a que vuelva nadie.** La vuelta del banco
> llega antes que su aviso al CRM, la app ya no abre el plugin y muchas veces
> paga la madre o el padre con su ficha: había 11 pagos cobrados sueltos en la
> ficha de quien pagó y la inscripción con su pendiente al lado (caso de Candela
> Fuente, 08/11/2026; atados a mano el 01/12). Ahora:
> - la ficha recién vuelta del TPV (`msg=pagado`) se **recarga sola cada 15 s
>   durante 2 min** mientras siga sin cobrar, y en cada vuelta reclama
>   (`sticpa_pay_wait_reload_html()`): se ata en cuanto llega el aviso;
> - la red de cada noche es la **tarea diaria del middleware**
>   (`/internal/cron/close-card-attempts`, `src/app/card-sweep.ts` de
>   comunicaMiddleware), que ata los cobrados con marca viva aunque nadie entre.
>   Sin cron nuevo.
>
> Lo de abajo (la marca `[insc:…]`) sigue valiendo para las inscripciones sin
> compromiso. Sin pago ni inscripción, **el formulario ya no deja hacer un
> donativo suelto**. Todo en `inc/stic-pay-card.php` y en
> `plans/archive/041-pagos-un-solo-flujo.md`.


Hasta el 29/09 el formulario de pago mandaba a fuego `payment_type = donation` y
`assigned_user_id = 1`: el precio de una actividad acababa como **donación** (y
en el modelo 182) y a nombre del «Administrador MCM», fuera de la delegación.
**Una inscripción nunca es una donación.**

El formulario web del CRM (`stic_Web_Forms_save`, clase `Donation`; su código es
`modules/stic_Web_Forms/Catcher/` de SinergiaCRM) copia al compromiso **cualquier
campo del módulo que le llegue** con el prefijo `stic_Payment_Commitments___`, y
asigna el compromiso y su pago al `assigned_user_id` del formulario. Así que,
cuando se paga una inscripción propia:

| Campo | Valor |
|---|---|
| `payment_type` | `services` (como los compromisos del resto de medios) |
| `assigned_user_id` | la delegación (`sticpa_pl_delegation()`); `1` solo si no se sabe |
| `amount` | el del pago pendiente (o el `price` del evento), oculto; solo cambia con «Pagar otra cantidad» |
| `payment_method` | solo `card` |
| `banking_concept` | el nombre del evento (lo que se ve en el TPV y en el extracto) |
| `description` | «Pago con tarjeta de la inscripción a «…»» + una **marca firmada** `[insc:<id>:<firma>]` |
| `redirect_url` | la ficha de la inscripción, con `msg=pagado`, **en el área** (`/ap/`, `sticpa_area_absolute_url()`): el plugin original usaba `home_url()` y volvía a la raíz de la web |

**Atarlo a la inscripción.** El enlace compromiso–inscripción es una relación,
no un campo, y el formulario web no la puede escribir. Lo hace el área: al
abrir la ficha de una inscripción con precio y sin compromiso, busca el
compromiso por la marca y, **si tiene un pago cobrado (`paid`)**, lo ata
(`sticpa_registration_claim_card_commitment()`). Si el pago se abandonó o el
banco lo rechazó, el compromiso existe igual (el CRM lo crea antes de mandar al
TPV) pero no se ata, y la ficha sigue ofreciendo pagar. Si el aviso del banco
llega después que la persona, se ata en la siguiente visita; mientras, la ficha
recién vuelta del TPV no ofrece pagar otra vez.

⚠️ **El CRM lo guarda como donativo aunque se le mande `services`** (primer pago
de prueba, 30/09/2026: «David Soler Balado - Donativo - 110,00»). El código
público de SinergiaCRM copia el `payment_type` del formulario y no hay ningún
flujo de trabajo en Compromisos, así que la causa está en esta instancia y no se
ve desde fuera. Por eso, al atarlo, el área lo **corrige**: `payment_type =
services` y «Servicios» en vez de «Donativo» en el nombre, en el compromiso y en
sus pagos, y los pagos con `m182_excluded = 1` (el modelo 182 es de donaciones).
`sticpa_card_commitment_as_service()`.

Lo que llegue aún a la raíz con `?internalpage=` (enlaces viejos) se reenvía al
área con sus parámetros (`sticpa_root_internalpage_redirect()`).

La marca va firmada con el secreto del área (`sticpa_form_secret()`): el
formulario web del CRM está abierto a internet y, sin firma, cualquiera podría
colgar un compromiso suyo de una inscripción ajena.

El pago suelto desde «Mis pagos» sigue siendo una aportación (`donation`), pero
ya también de la delegación.

**La campaña.** El formulario de pago de SinergiaCRM la exige: «todos los
formularios de captación de fondos deben estar vinculados obligatoriamente a
una campaña» (wiki de SinergiaTIC, «Formularios»), y tiene que estar **activa**
o el pago falla. Ata a ella el compromiso y apunta a la persona en la campaña.
Es **«Pagos con tarjeta»** (`00000edb-e11b-2a0f-4757-6abc23a90262`, creada por
MCP el 29/09/2026, activa, del «Administrador MCM»); se puede cambiar en los
ajustes del plugin (**Campaña de los pagos con tarjeta**,
`sticpa_card_campaign_id`). ⚠️ La que iba fija hasta entonces (`ab11ebc9-…`)
**no existía**: el formulario se paraba al no encontrarla y el pago con tarjeta
no había funcionado nunca (en el CRM no había ni un compromiso `card`). Si se
desactiva la campaña, vuelve a pasar. ⚠️ El TPV del CRM está en **modo pruebas** (`TPV_TEST = 1`,
29/09/2026): hasta ponerlo a `0`, la tarjeta no cobra de verdad. Solo la usa el
pago con tarjeta: con Bizum, transferencia, efectivo o domiciliación el
compromiso lo crea el área directamente por la API, sin formulario ni campaña.

### 10.2.1 Lo del 01/12/2026: domiciliación por defecto, preguntas abiertas, comentarios y un trozo de la información

Revisando la salida a Tortosa (12/12/2026) salieron cuatro cosas, hechas en el área (aquí) y en la app (por el middleware):

- **Domiciliación por defecto con la cuenta guardada** (`sticpa_registration_saved_account()`): si quien paga —o, si no, la propia persona que se
  inscribe, que en los menores es donde suele estar la cuenta con el titular escrito— tiene `ajmcm_forma_pago_c = cargo_cuenta` y un IBAN SEPA válido,
  «¿Cómo pagas?» sale con **Domiciliación elegida y su cuenta tapada** («Cuenta ES91 •••• 1332 · Marta…»), sin pedir el IBAN; los demás medios, plegados bajo
  **«Pagar de otra forma»**. Al guardar, la cuenta se vuelve a leer en el servidor (nunca viaja del formulario). Sin cuenta guardada (p. ej. COM-LC), como
  siempre: se elige el medio y, con domiciliación, se escribe el IBAN.
- **Preguntas abiertas**: un `ajmcm_pregunta_N_c` sin `;` es una pregunta de respuesta libre y **opcional** (cuadro de texto, 255). Antes se ignoraba y
  no salía. La ficha de la inscripción enseña la respuesta con su pregunta.
- **Comentarios** en vez de «Necesidades especiales: sí/no» + descripción: un solo cuadro; con texto, `special_needs = 1` y el texto en
  `special_needs_description`; sin texto, `0` (`sticpa_registration_take_comments()`). Igual al apuntarse y al modificar.
- **Un trozo de la información** (`sticpa_event_excerpt()`): del cuerpo de la web (sin sus títulos) o de la descripción. En la tarjeta de Eventos, dos
  líneas; en el formulario de inscripción, unas líneas y **«Leer más»**, que despliega toda la información sin salir. La lista pide ya el cuerpo de la web
  (también por el middleware: 13 eventos y 18 KB en la ventana, medido ese día).

### 10.2.2 Eventos con formulario web avanzado (EV-3, 02/10/2026)

Si el evento tiene relleno **`ajmcm_fwa_url_c`**, el área **no hace la
inscripción corta**: ese evento necesita más datos (el Foro, el Congreso…).
«Inscribirme», en la tarjeta del listado y en la ficha, lleva al FWA.

- **Por una puerta del área**, no directo: `admin-post.php?action=sticpa_evento_fwa&e=<evento>`
  (`sticpa_event_fwa_endpoint()`). Mira la sesión, que no estés ya inscrito
  (sin caché), y la audiencia y el plazo; si algo no cuadra, vuelve al alta del
  área, que es la pantalla que explica cada caso. Si todo cuadra, redirige al FWA.
- **El FWA sale relleno** con los datos de quien ha entrado. El FWA de
  SinergiaCRM rellena cualquier campo cuyo nombre llegue en la URL
  (`FormRenderService::prefillFieldsFromRequest()` y `prefillFromUrl()` en el
  navegador; admite también `[disabled]campo` y `[hidden]campo`, que aquí no se
  usan). Se mandan `first_name`, `last_name`, `email1`, `phone_mobile`,
  `stic_identification_number_c` y `stic_identification_supp_c`
  (`sticpa_event_fwa_prefill_fields()`): con su correo y su DNI exactos, el FWA
  encuentra a la persona en el CRM en vez de crear otra. Lo vacío no viaja, y lo
  que ya trae el enlace (`id` del formulario) no se toca. Ojo: si el FWA tiene
  dos bloques de contacto (participante y tutor), los dos salen rellenos con lo
  mismo; hoy los FWA con enlace son de adultos.
- **El CRM devuelve el enlace escapado** (`…renderForm&amp;id=…`): se deshace
  antes de usarlo (`sticpa_event_fwa_url()`), o el FWA no sabe qué formulario
  pintar.
- **El alta corta queda cerrada para ese evento**: la pantalla de inscripción,
  si se llega por un enlace viejo, enseña «Esta actividad tiene su propio
  formulario» con el botón al FWA, y el guardado no crea nada.
- El pago lo hace el FWA (el medio lo elige la persona en el propio FWA). Lo
  que quede pendiente sale en **Pagos** y se puede pagar con tarjeta desde ahí.
- **Configurar en el FWA**: a dónde vuelve al terminar. Lo natural es el área,
  `https://comunica.movimientoconsolacion.com/ap/?internalpage=list_stic_registrations`.

### 10.3 Cancelar y modificar (EV-2)

Desde la ficha de la inscripción, **mientras el plazo esté abierto** (el mismo
de §5.2) y la actividad no haya pasado:

- **Modificar mis datos**: las respuestas y las necesidades especiales. NADA
  más. Antes `action=edit` pintaba un desplegable con TODOS los eventos del
  CRM: se podía mover una inscripción a otra actividad saltándose la audiencia
  y el plazo, que solo se miraban al crear. El handler se queda solo con esos
  campos aunque lleguen otros.
- **Cancelar mi inscripción**: con confirmación, pone el estado a `dropped` («Baja»; hasta el 01/11/2026 escribía `cancelled`, que no existe en el desplegable del CRM)
  (no se borra: la delegación ve quién se borró) y da de **baja** su compromiso
  de pago (fecha de fin hoy y una nota), para que una domiciliación de algo
  cancelado no siga viva. No se toca ningún pago: si ya se cobró, devolverlo lo
  decide la delegación. Es un POST con la firma del formulario atada a la
  sesión (`sticpa_form_is_genuine()`), como el borrado de documentos.

**Un curso no se cancela desde aquí.** «MIC | Curso 2026-2027» también es un
evento con inscripción, a menudo con el plazo abierto o sin fechas (que cuenta
como abierto): cancelarlo sería darse de baja del curso entero —fuera de las
listas de Pasar Lista y con la cuota dada de baja—. Por encima de un mes
(`sticpa_event_max_dias_duracion`, el mismo corte con el que la ficha deja de
contar la duración) se puede **modificar** pero no cancelar: la ficha dice
«Para darte de baja del curso, habla con tu delegación».

`dropped` solo se escribe si existe en el desplegable de estado del CRM (se
mira su definición). Fuera de plazo, la ficha dice que hay que hablar con la
delegación, y el handler lo rechaza aunque le llegue el POST
(`sticpa_registration_manage_rights()`, fuente única para la ficha y el guard).

### 10.4 Y de paso: la inscripción, asignada a su delegación

El alta de una inscripción no ponía `assigned_user_id`: se quedaba a nombre del
usuario técnico, en contra de la regla de `CLAUDE.md`. Ahora va a la delegación
de la persona (`sticpa_pl_delegation()`), igual que su compromiso.

### 10.5 La ayuda en la ficha del CRM y la guía (27/09/2026, TODO EV-4)

- **Guía larga** para quien administra eventos: `comunicaFormularios/webs_landing_wordpress/guia_eventos_administradores.html`
  (se pega a mano en una página de WordPress). Parte A: las tres puertas (área
  privada, formulario web avanzado, clásico); parte B: la página del evento.
- **Ayuda corta dentro del CRM**: `docs/comunica/AYUDA-FICHA-EVENTO.html`, para
  un campo de tipo HTML de Studio en la vista de edición de Eventos. Solo HTML
  básico con estilos en línea: el editor del CRM se lleva los `<style>`.

### 10.6 Eventos «sí / no» (01/11/2026 — ✅ hecho; falta probarlo con el CRM real)

Caso real: el evento solo para 1.º y 2.º ESO de Castellón, al que se llega desde un correo con el botón «Entrar». No se «inscribe»
nadie: se contesta **sí o no**, y a la delegación le importa tanto saber quién ha dicho que NO como quién ha dicho que sí
(distinguirlo de quien no ha contestado).

| Pieza | Valor |
|---|---|
| Qué evento es así | `stic_Events.ajmcm_modo_respuesta_c = si_no` (vacío o `inscripcion` = inscripción de siempre). **Con precio, ver §10.7** |
| El «sí» | Inscripción en `confirmed`, como hoy (con el pago si lo hubiera) |
| El «no» | Inscripción en **`not_participate`** («No participa»): queda registrado quién dijo que no. Cuenta como «no cuenta» para agenda y Pasar Lista (`sticpa_registration_counts()`) |
| Las necesidades especiales | Se llaman «Comentarios, necesidades, avisos…» en estos eventos y se piden con el sí **y** con el no |
| Cambiar de idea | Mientras el plazo esté abierto, de `not_participate` a `confirmed` y al revés (la misma inscripción, no una nueva) |
| Destino del correo | `…/app/acceso?token=XXX&internalpage=list_stic_events` (ver `ACCESO.md` §4.b) |
| Familia con varios hijos | «¿A quién quieres apuntar?» primero (FAM-a1); cada hijo contesta por separado |
| Comunica Tools | Lee el estado tal cual; `not_participate` se añade a los estados que puede escribir (`REG_WRITABLE_STATUS`) |
| MCM App | Apuntado en `mcmapp: docs/planes/area-nativa/PENDIENTE-WEB-A-LA-APP.md` |

**Cómo está hecho** (`inc/stic-registrations.php` §4, tests en `tests/EventAnswerTest.php`):

- **Modo**: `sticpa_event_answer_mode($eventNvl)` → `si_no` si el campo vale `si_no` y el evento no tiene precio; **con precio, `si_no_pago`** (§10.7). Antes
  (hasta el 06/12/2026) un evento con precio volvía a la inscripción de siempre, porque el «sí» de aquí no sabe cobrar. Sin el campo en el CRM, vacío o un valor raro: lo de siempre. El campo se pide con los demás del
  evento (`sticpa_event_wanted_fields()`) solo si existe.
- **La ficha** (`pages/single_stic_events.php`): en vez de «Inscribirme», la sección «Tu respuesta» (`sticpa_event_answer_panel_html()`): lo que se ha
  contestado («Has dicho que vienes» / «Lucía no puede venir»), la caja «Comentarios, necesidades, avisos…» (con lo ya escrito) y los botones «Sí, vamos» y
  «No podemos». **Una vez contestado** se lee lo guardado («Martina viene.» y sus comentarios) y el formulario queda plegado tras el botón
  **«Modificar mi respuesta»** (un `<details>`, sin JavaScript): al guardar no se vuelve a ver el formulario, que parecía obligar a contestar otra vez
  (visto el 01/11/2026 en la primera prueba). Si el plazo está cerrado o no es para esa persona, solo se enseña lo contestado y el motivo, sin formulario.
- **El guardado** (`stic-action=answer`, `sticpa_handle_event_answer()`; el guard de verdad): firma del formulario atada a la sesión, evento que existe y
  es de sí/no, **audiencia y plazo** (`sticpa_event_signup_block()`), y que el CRM tenga la clave del estado en su desplegable (si no, no se escribe una clave
  rota). Los comentarios, 255 caracteres como mucho (lo que cabe en el campo; hasta el 01/12/2026 eran 500 y el CRM cortaba), van a `special_needs_description` (y `special_needs` = 1 si hay).
- **Cambiar de idea = modificar la misma inscripción** (decidido el 01/11/2026): se busca la inscripción de la persona del perfil activo para ese evento
  —la que cuenta, un «No participa» anterior o una baja— y se cambia su estado y sus comentarios. Solo si no hay ninguna se crea, **de la persona de la
  sesión** (con un hijo, el hijo) y asignada a quien organiza el evento. Nunca se toca la de otra persona: la búsqueda es solo entre las propias.
- **«Mi inscripción»** de un evento de sí/no: sin «Modificar» ni «Cancelar» (también los rechaza el handler); un solo botón, «Cambiar mi respuesta», a la ficha.
- **El listado** de Eventos ofrece «Responder» en vez de «Inscribirme».

**Límites conocidos:**

- El listado **no recuerda** que dijiste «no»: ese evento sigue saliendo como «Responder» (saberlo costaría una consulta por evento). La ficha sí lo dice.
- `ajmcm_modo_respuesta_c` + formulario web avanzado (`ajmcm_fwa_url_c`) en el mismo evento no tiene sentido; el modo sí/no no mira el FWA.
- En la app MCM, hoy, un evento de sí/no se vería como una inscripción normal (ver `PENDIENTE-WEB-A-LA-APP.md`).

### 10.7 Sí/no CON PRECIO (06/12/2026 — ✅ hecho; falta probarlo con el CRM real)

Por qué hacía falta: el «sí» de §10.6 solo escribe una inscripción `confirmed`; no pregunta cómo se paga ni crea el compromiso con sus pagos. Por eso un
evento con precio caía en la inscripción de siempre y no había dónde recoger el «no». Decidido el 06/12/2026 por el propietario: que se pueda tener precio **y**
recoger el «no».

**Cómo se enciende**: igual que el sí/no (`ajmcm_modo_respuesta_c = si_no`) **y** con `price` > 0. Sin tocar el CRM ni crear claves nuevas. Un evento con precio y
modo `inscripcion` (o vacío) **no cambia nada** (el de Tortosa del 12/12/2026 sigue así).

| Pieza | Qué pasa |
|---|---|
| Modo interno | `si_no_pago` (`sticpa_event_answer_mode()`); `sticpa_event_answer_is_si_no()` vale para los dos |
| «Sí» | **No se guarda en el panel**: un botón «Sí, vamos: apuntarme» lleva a la inscripción de siempre (elegir cómo pagar, compromiso, pagos, tarjeta). Si el POST de «sí» llega al handler de respuesta, redirige a esa pantalla sin escribir nada |
| «Sí» de un solo toque | **Sin preguntas, sin FWA y con «Domiciliación» y un IBAN SEPA ya guardados** (de quien paga o de la persona; `sticpa_event_answer_quick_pay()`): el panel dice «se pagan 10 € por domiciliación en tu cuenta ES91 •••• 1332 · titular», una caja de comentarios opcional y «Sí, vamos». Manda el alta de siempre (`stic-action=create`, firmada) con `direct_debit` y SIN IBAN: el servidor lee la cuenta guardada y lo comprueba todo otra vez. «Pagar de otra forma» lleva al formulario. Con preguntas (como Tortosa) o sin cuenta, el formulario de siempre, que ya trae la domiciliación guardada elegida |
| «No» | Plegado tras «No podemos venir». Escribe la inscripción en `not_participate` con sus comentarios, **sin compromiso ni pagos**. Solo si no tiene ya plaza |
| Ya tiene plaza | No ve el panel, ve su inscripción (con el pago). Un «no» suelto por POST se rechaza (`msg=sino_inscrita`): tiene compromiso y pagos colgando. Para decir que no, «Cancelar mi inscripción» (`dropped`, y se acaban sus compromisos) |
| Dijo «no» y luego se apunta | **Reaprovecha su inscripción** (`not_participate` → `confirmed`) en `stic-action.php`, sin crear una segunda; después, el cobro de siempre. Solo un «No participa» y solo de la persona de la sesión; una baja vieja sigue como en cualquier evento (alta nueva) |
| «Mi inscripción» | La que cuenta se gestiona como siempre (modificar, cancelar). El «No participa» solo lleva a «Cambiar mi respuesta» (`sticpa_registration_manage_rights()`) |
| Listado | «Responder», como el sí/no |
| Audiencia y plazo | Los mismos guards que el sí/no, también para el «no» |

**Límites conocidos:**

- **La MCM App y comunicaMiddleware no lo saben todavía** (ni el sí/no sin precio): la app pinta estos eventos como inscripción normal (ver
  `mcmapp: docs/planes/area-nativa/PENDIENTE-WEB-A-LA-APP.md`). Hasta que se haga, el «no» solo se recoge en la web.
- Comunica Tools impedía guardar un sí/no con precio (`event-setup.ts`): hay que levantar esa regla a la vez que se despliega esto.
- Quien dice «no» no vuelve a aparecer como «Responder» en el listado (igual que el sí/no).
- Falta probarlo con el CRM real (los tests usan un CRM de mentira): probar con un evento de prueba con precio, modo `si_no`, un «no», un «sí» después y comprobar
  que queda UNA inscripción `confirmed` con su compromiso.

### 10.8 Personas de fuera: la página pública (20/12/2026)

Para apuntar a alguien que **no está en Comunica** (un invitado a la cena, un chaval de otro pueblo en un campamento). Lo mismo
que el botón «Persona de fuera» de Comunica Tools (`comunicaTools:docs/EXTERNOS.md`), pero lo rellena la familia.

- **Dónde**: `/inscripcion-ext/?e=<id del evento>`, sin sesión (`inc/stic-externos.php`, enganchado en `init`). La primera
  ruta, `/inscripcion-fuera/`, redirige (301) con su `?e=`. Comunica Tools copia el enlace desde el evento.
- **Cuándo se abre**: solo si el evento tiene la casilla `ajmcm_externos_c` («Permite inscripciones de fuera», creada el
  20/12/2026; sin ella la página está cerrada) y no ha acabado.
- **Cómo se ve** (rehecha el 20/12/2026 a petición del propietario): con el CSS de los formularios públicos
  (`/crm_comunica_estilos.css`, repo comunicaFormularios). A la izquierda la ficha del evento con el lenguaje de
  `actividades.php` (cartel, etiqueta, título, lema, datos de un vistazo, el cuerpo de la web y el recuadro de datos, sin los
  documentos subidos, que el área solo sirve con sesión); a la derecha el formulario con el de las altas (secciones numeradas,
  «opcional» en pastilla). En el móvil, la información entera primero y un botón «Apuntarme» fijo abajo que lleva al formulario.
  Atajos de los formularios: fecha en tres casillas numéricas que saltan solas, Enter que pasa al campo siguiente, documento en
  mayúsculas, nombres con mayúscula inicial. Única excepción a «el área no usa la hoja de los formularios» (`tests/PerfTest.php`).
- **Qué pide**: nombre, apellidos, nacimiento, documento (obligatorio desde los 14), teléfono y correo opcionales. El sexo ya no
  se pregunta (filtro `sticpa_ext_ask_gender` para volver a sacarlo). Si es menor, madre, padre o tutor/a con su documento
  (teléfono y correo opcionales) y la casilla de autorización. Siempre, la de datos. Las dos casillas salen marcadas.
- **¿Con qué MCM vienes?** (propietario, 20/12/2026): un desplegable con los MCM (`sticpa_ext_mcms()`: clave de
  `ajmcm_procendencia_c` → usuario de la delegación) y «Otro». Sale elegido el de quien organiza el evento. La ficha nueva, la del
  tutor y su relación quedan de ese MCM (y con esa procedencia); «Otro», de ECE. **La inscripción sigue siendo de quien organiza.**
- **Qué crea**: ficha `^externo^` (con el evento en la descripción), la del tutor si no existe ya con ese documento, su relación
  de familia (firmante) y la inscripción confirmada con `ajmcm_tutor1_*`.
- **Quien ya está en Comunica** (por documento, o por nombre, apellidos y nacimiento sin otro documento) **se apunta con su
  ficha**, sin tocarla ni crear tutor (propietario, 20/12/2026; antes se le mandaba a su área privada). Una ficha de fuera se
  reaprovecha; si ya estaba apuntada, no se repite. El documento y el nombre se buscan en **dos consultas**, el nombre con
  `contacts.` delante, y si el CRM no contesta bien **no se crea nada**: el 20/12/2026 iban juntas, la consulta fallaba y a
  alguien de dentro se le hizo una ficha de fuera con su DNI.
- **Frenos**: 8 envíos por hora y por IP, campo trampa, nonce y `noindex`. Tests: `tests/ExternosTest.php`.

### El formulario completo («modo evento», 24/12/2026)

Para un campamento hace falta más que el formulario corto. Coordinación decide qué se pregunta en **Comunica Tools → Formularios** y, al publicar, la
web guarda `crm_proxy_privado/formularios/evento-<id>.json` (lo recoge y lo valida `formulario_recoger.php`, repo comunicaFormularios). La página es la
misma, `/inscripcion-ext/?e=<id>`: **con ese fichero sale el formulario completo; sin él, o si no vale o es de otra delegación, el corto**. La casilla
`ajmcm_externos_c` sigue mandando sobre si está abierto. Código: `inc/stic-formulario-evento.php`; para verlo, `tests/manual/render-formulario-evento.php`.

- **Se añade**: documento, género, talla, centro, curso, clase, dirección, móvil y correo, otro teléfono para urgencias
  (`phone_other`; no vale el del tutor/a), segundo tutor/a, salud, autorizaciones, hasta doce preguntas propias
  (las dos primeras en `ajmcm_respuesta_1_c` y `_2_c`; las demás, en la descripción de la inscripción bajo «Más respuestas:»; de la tercera en adelante pueden salir solo según una respuesta anterior, `solo_si`) y el pago. Cada una, obligatoria, opcional o quitada. Fijas: nombre, nacimiento, autorización, protección de datos y
  tutor/a con teléfono y correo si es menor (y los de la propia persona si es mayor).
- **Plazo**: fuera de `ajmcm_start_inscripcion_c` … `ajmcm_end_inscripcion_c` la página se cierra (el último día cuenta). El formulario corto no lo
  mira: se cierra con «Cerrar el enlace».
- **Quien ya tiene ficha**: no se le toca. Lo que escriba distinto queda en la **descripción de su inscripción**, tras la línea «Distinto de su ficha:»
  (la busca Comunica Tools: no la cambies en un solo sitio). En una ficha de fuera sí se rellena lo que estaba vacío.
- **Salud** (aprobado por el propietario el 24/12/2026): solo al CRM, con consentimiento aparte que **no** viene marcado. En una obligatoria se contesta
  «No tiene nada» o se explica.
- **Pago**: con precio en el evento y forma de pago en el formulario se crea **un** compromiso (recibo o transferencia) con
  `sticpa_registration_ensure_commitment()`. El IBAN **no** se manda en la inscripción: dispararía el automatismo del CRM y cobraría dos veces.
- ⚠️ **Sin probar con el CRM real** (24/12/2026): hacer una inscripción de prueba antes del primer campamento.

### El aspecto del Festival Samuel (2/1/2027)

Con `"aspecto": "samuel"` en la configuración publicada (Comunica Tools → Formularios → Textos y pago), el mismo formulario sale con el estilo del
festival, paso a paso y pensado para ir en un iframe de su web. Preguntas, comprobaciones y guardado son los de siempre; el lema, las fechas y el lugar
salen del evento. Código: `inc/stic-formulario-samuel.php`; fuentes y logo en `assets/samuel/`; para verlo, `tests/manual/render-formulario-samuel.php`.

- Antes del día de apertura del evento anuncia cuándo abre, en vez de «no está abierta».
- **Quien ya está en Comunica** pone su DNI y ve lo justo, tapado, sin escribir nada (propietario, 2/1/2027). Solo si pulsa «Comprobar o cambiar mis
  datos» se le pide la fecha de nacimiento y, si acierta, ve su correo y su móvil enteros y puede cambiarlos; lo distinto queda apuntado en la inscripción,
  la ficha no se toca. Topes cada hora: 100 búsquedas por IP y 8 fechas falladas por documento.
- **Un menor se apunta solo**: dice quién es su madre, padre o tutor/a, pero no queda como autorizado ni se le preguntan las autorizaciones. La
  autorización la firma después su familia.
- Quien viene «de otro sitio» cuelga de la delegación que organiza, no de ECE. El tope de envíos por IP sube a 40 (un grupo desde la misma wifi).
- Solo `festivalsamuel.com` y nuestra web pueden enmarcarlo (filtro `sticpa_samuel_marcos`).
- ⚠️ **Sin probar con el CRM real ni dentro de su web.**

## Pagar desde el enlace público (2/1/2027)

Con «Tarjeta» entre las formas de pago del formulario publicado (`inc/stic-externos-pago.php`):

- Al apuntarse se crea el compromiso con medio `card` y su pago pendiente, como desde el área. Quien organiza lo ve pendiente.
- **Enlace de pago**: `/inscripcion-ext/?e=<evento>&pagar=<inscripción>.<firma>`. Vale también con la inscripción ya cerrada, hasta que acaba el evento.
- El botón manda al formulario de tarjeta del CRM con la marca de siempre (`[pago:…]`, o `[insc:…]` si no hay compromiso). Lo atan la vuelta a la
  página o la tarea nocturna del middleware.
- Paga la familia si se ha dado (datos de la inscripción); si no, la persona (datos de su ficha). Hace falta su documento y su correo.
- **El botón solo sale en pantalla cuando los datos de quien paga se acaban de escribir.** Si salen de una ficha que ya existía, el enlace va por correo:
  la pantalla de pago lleva esos datos en campos ocultos.
- El correo lleva el enlace y ningún nombre. Con el aspecto del Samuel también se manda con transferencia, con el texto «Cuándo y cómo se paga».

Sin probar con el CRM ni el banco reales.

## Pagar con tarjeta un evento a plazos (2/1/2027)

Comunica Tools parte el pago en varios del mismo compromiso (`comunicaTools:docs/EVENTOS.md` §Plazos). Con tarjeta se paga **un plazo cada vez**,
desde el área, la app o el enlace público. Solo en el enlace público se puede pagar también **todo lo que queda de una vez**.

- **Un plazo no sustituye al compromiso entero**: cerrarlo anularía los que faltan. El pago cobrado pasa al compromiso de siempre, hereda la
  marca `[plazo:…]`, el plazo se anula y se cierra el compromiso de la tarjeta (`sticpa_pay_substitute_instalment()`). La misma regla está en
  el middleware (`settleInstalment`, `src/app/card-claim.ts`): si cambia una, cambia la otra.
- **Todo de una vez** (propietario, 02/01/2027: «lo juntas y ya»): la descripción lleva la marca `[pago:…]` de cada plazo pendiente del mismo
  compromiso. El banco hace un solo cobro, así que pasa entero al sitio del que vencía antes y se anulan los que cubre, por orden de fecha: el total
  cuadra y no se apuntan cobros que el banco no ha hecho. Si se cobró de menos, el resto se sigue debiendo y la nota lo dice («Ojo»).
- Se ofrece el plazo que vence antes. En un plazo no sale «Pagar otra cantidad».
- **Un pago anulado no se debe** (`sticpa_pay_is_cancelled()`): el plazo pagado con tarjeta se queda anulado en su compromiso, y antes salía como
  «devuelto» y se podía pagar otra vez. Espejo: `isCancelled` del middleware.
- **Si el CRM no contesta**, `/inscripcion-ext/` y `/pagar-inscripcion/` dicen «Ahora mismo no podemos consultarlo» con un 503
  (`sticpa_ext_caido()`, por `SugarRestApiCall::$sinRespuesta`), nunca que la inscripción está cerrada o que no existe.
- **`/pagar-inscripcion/?e=<evento>`** (`inc/stic-pago-enlace.php`): un enlace igual para todos, para el correo y la página del evento. Con el DNI
  salen los pagos de esa inscripción y el botón del que toca. Vale para cualquier evento, aunque no esté abierto a gente de fuera. Sin compromiso
  de pago, o en lista de espera, no cobra.
  - **Se lee de una vez por el middleware** (`POST /plugin/v1/pagos-evento`, sin persona; `inc/stic-pago-familia.php`), esté en el modo que esté
    salvo apagado. Por la API eran unas veinte llamadas y veinte segundos; sigue detrás por si no contesta. `SticpaPagoLector` da esos datos con la
    forma de la API, para que las reglas de qué se debe no se repitan. Colocar un cobro en su sitio se hace con la página ya enviada
    (`sticpa_pago_despues()`).
  - **En familia** (el mismo envío del formulario o el mismo compromiso) sale lo pendiente de todos, sumado. **Primero, la tarjeta: un botón por
    persona** (propietario, 02/01/2027), porque un cobro del banco no se reparte entre varios. Debajo, cómo pagarlo todo junto por transferencia o
    Bizum. Un menor sin documento ni correo se cobra con los datos de quien ha abierto la página, y solo se cobra a quien es de esa familia. De los
    demás, solo nombre de pila e importe. El número de cuenta se lee del correo de la inscripción (`parseTransferInfo()` del middleware): coge desde
    el primer «por transferencia» hasta «por Bizum», así que **en el correo ninguna de esas dos expresiones puede ir antes de la sección de la
    transferencia**, y si cambia la cuenta allí, cambia aquí. A quienes solo une el CRM (un menor y su familiar apuntados por separado) se les dice
    el total, pero cada uno paga lo suyo.
  - **Enlace personal: `&c=<id del contacto>`** abre los pagos de esa persona sin teclear el DNI. En las plantillas de correo del CRM se escribe
    `c=$contact_id`, y el CRM lo rellena al enviar. Va el id y no el DNI para que el documento no quede en direcciones, historiales ni registros.
    Quien reciba el correo reenviado ve lo mismo que sabiendo el DNI (nombre de pila e importes) y puede pagar. Cuenta para el tope por IP, y la
    dirección se cambia por la firmada (`ver=`) nada más entrar. Si la variable llega vacía, sale la pantalla del DNI.
  - Solo sale la caja de los pagos, sin la información del evento (pedido por el propietario).
  - **No pasa por el correo** (decisión del propietario, 02/01/2027). De la persona solo sale el nombre y la inicial; un tope por IP frena a quien
    prueba DNI (el que no está gasta tres de treinta por hora); la dirección `ver=` caduca en un día.
  - El formulario de tarjeta del CRM lleva nombre, correo y documento de quien paga: aquí se lo manda el servidor y al navegador solo le llega el
    salto firmado al banco (`sticpa_pago_pasarela()`). Si el CRM contesta otra cosa, el enlace de siempre va al correo de la inscripción.
  - **Desde el formulario del CRM** (`&recien=1`): quien se apunta solo y elige «Tarjeta» llega aquí por POST con su DNI, sin nonce. Al CRM no le
    llega «tarjeta», que cobraría el total de golpe, sino transferencia.
  - **Nada se cobra hasta que Tools lo parte** (`sticpa_pago_por_plazo()`, hoy los dos Caminos, 100 €): un solo pago con todo es una
    inscripción que Comunica Tools aún no ha mirado, y puede acabar en lista de espera. Se le avisa (`auto-ping`) y la página espera. Si cambia lo
    de cada plazo en Comunica Tools, hay que cambiarlo aquí.
- **En Pagos**, cada uno dice «Plazo 1 de 3» y solo el que toca lleva el botón principal (`sticpa_payment_instalments()`). Espejo:
  `withInstalments()` del middleware.
- **«Ver mis pagos pendientes»** en la lista de Eventos del área (`sticpa_events_pay_level()`): discreto, y arriba desde seis días antes del cierre de la
  inscripción. En la página pública está en `comunicaFormularios:actividades.php` (`eventosPagos()`).
- **Familias**: cada persona tiene su compromiso, así que con tarjeta se paga una a una (en el área, en la app y en el enlace público).
- El formulario avanzado del CRM, con «Tarjeta», cobra el total de golpe: en un evento a plazos esa opción se esconde.
- ⚠️ Sin probar con un cobro real: que el salto al banco se reconozca (`sticpa_pago_lee_salto()`) y que el CRM mueva el pago de un compromiso al otro. Si no lo hace, el cobro no se pierde: la marca sigue viva y
  se reintenta cada noche.
