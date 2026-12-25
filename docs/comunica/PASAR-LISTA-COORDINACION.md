# Pasar Lista — coordinación y monitores

Lo de los monitores y lo que puede hacer coordinación. El diseño de la pantalla
de participantes está en [`PASAR-LISTA.md`](PASAR-LISTA.md); los campos, en
[`PASAR-LISTA-CAMPOS-CRM.md`](PASAR-LISTA-CAMPOS-CRM.md); las fases, en
[`PASAR-LISTA-ROADMAP.md`](PASAR-LISTA-ROADMAP.md).

---

## 1. ¿Evento aparte para los monitores, o el mismo?

Preguntabas opinión. **El mismo evento y las mismas sesiones para lo semanal, y
un evento aparte solo para las reuniones de programación.** Y no es un término
medio para quedar bien: son dos casos que no se parecen.

### Lo semanal: el mismo evento

El sábado a las 16:30 **es el mismo hecho** para el chaval y para el monitor. Si
se duplica en dos eventos, hay dos calendarios que dicen cuándo es la sesión, y
en cuanto se mueva un sábado por una fiesta local, uno de los dos se queda
viejo. Es exactamente el problema que nos hizo tirar el modelo de «un evento por
grupo»: **dos fuentes de verdad para un solo hecho.**

Y hay algo más concreto: duplicar el evento obliga a **duplicar las 24 sesiones**
y a mantenerlas en paralelo a mano, todos los cursos y en todas las
delegaciones. Eso no se sostiene.

Los monitores se **inscriben al mismo evento** (`stic_Registrations`), y con eso:

- Sus asistencias las genera el CRM solas, igual que a los chavales.
- Su `attendance_percentage` sale gratis y es correcto.
- La pantalla de marcar monitores usa las **mismas sesiones**, así que no hay
  nada que sincronizar.

### Sobre la «contaminación» de los números

Lo dices y tienes razón a medias, así que conviene ser preciso en qué se
contamina y qué no:

| | ¿Se mezcla? |
|---|---|
| El % de asistencia de cada persona | **No.** Es por inscripción, y una inscripción es de una persona |
| El % de un grupo, tal como lo calcula la pantalla | **No.** Se calcula sobre los participantes del grupo |
| `total_attendances` / `validated_attendances` del **evento** | **Sí**, suman chavales y monitores |
| El recuento de inscritos del evento | **Sí** |

O sea: lo único que se mezcla son **dos contadores agregados a nivel de evento
que la pantalla no usa** (y que ya dijimos que no sirven a mitad de curso, §6.5
de `PASAR-LISTA.md`). Todos los números que se ven en el área privada los calcula
la pantalla contando lo que toca.

Así que la contaminación es real pero está en un sitio que no leemos. Cambiar el
modelo por eso sería pagar dos calendarios para arreglar un número que nadie
mira.

**Si algún día molesta de verdad**, la salida no es duplicar el evento: es
enseñar el recuento partido en el propio resumen (X chavales, Y monitores), que
es un cálculo de pantalla, no de modelo.

### Las reuniones: evento aparte, y este sí

Una reunión de programación **no es el sábado**. Es otra actividad, otra
duración, otra gente (los monitores de la etapa, no los grupos) y otras 3-4
fechas al año que no siguen el calendario semanal. Meterla como sesión del evento
semanal metería en el calendario de las familias una reunión que no es para
ellas.

Un evento por curso y delegación:

```
Monitores | Reuniones de programación 2025-2026
```

Y **coordinación le añade sesiones desde el área privada**: nombre, fecha y
duración. Es un evento que crece durante el curso, y por eso tiene sentido
poderlo tocar desde aquí en vez de entrar al CRM.

---

## 2. Quién coordina qué

La relación se llama **`coordinacion_mic_com`**, en
`stic_Contacts_Relationships` (el por qué está en
`PASAR-LISTA-CAMPOS-CRM.md` §7: esa tabla ya lleva vigencia y delegación).

Y lo bueno: **el alcance sale de la propia relación**, sin campos nuevos.
`stic_Contacts_Relationships` ya tiene `ajmcm_etapa_relacion_c`, y con el
segmento que se cree en Grupos la regla queda así:

| La relación de coordinación lleva… | Coordinas… |
|---|---|
| etapa `COM` + segmento `com_2` | los grupos COM II y sus monitores |
| etapa `COM`, sin segmento | todos los grupos del COM y sus monitores |
| nada (ni etapa ni segmento) | **toda la delegación** |

Es la misma idea que «tu grupo» pero un nivel arriba: **si tienes alcance, entras
directo a lo tuyo; si no lo tienes, navegas por todo.** Quien no tenga segmento
ni grupo puede moverse entre segmentos y ver dónde se ha pasado lista y dónde no,
que es justo lo que necesita alguien que mira el conjunto.

Los monitores de un segmento salen de los **grupos** de ese segmento: no hace
falta marcar la etapa en cada monitor.

### Monitor solo de grupos que no pasan lista: no es monitor (20/11/2026)

Hay gente con la relación de **monitor** que no es monitor del día a día: lleva un
grupo de adultos (Comser), está de monitor/a de **Apoyo** solo para el seguro, o
está en formación. Con el papel veía la app y el área de otra manera: fichas de
chavales, listas y asistencias de todos los grupos. Se resuelve con la casilla que
ya existe en el grupo, **sin campo nuevo**:

> Quien tiene relaciones de monitor vigentes en la delegación de trabajo y **todas**
> cuelgan de un grupo de esa delegación **sin** la casilla «entra en Pasar Lista»
> (`ajmcm_pasar_lista_c`), **no es monitor** allí, ni con la marca de la ficha.

- Pierde lo de equipo (pantallas de Pasar Lista, grupos, fichas, salud) y los avisos de
  «pasa lista». **Conserva «Monitor/a»** (sus datos) **y el aviso del certificado de delitos
  sexuales**, que son suyos mientras tenga la relación (`monitorData` en `/v1/me`; en la web,
  `sticpa_equipo_secciones_de_cuenta()` lee la marca de la ficha). **Coordinación y acompañamiento
  no se tocan**: quien coordina y solo lleva Apoyo, coordina, y ve lo de equipo como coordinación
  (solo le falta la tarjeta de «tu grupo»). Quien lleva un grupo de cada clase, es monitor.
- Ante la duda, **no se quita nada**: sin ningún grupo marcado en la delegación (el filtro no
  actúa, como en `sticpa_pl_groups`); relación sin enlace a ningún grupo (se arregla vinculando);
  grupo de otra delegación; o solo la marca de la ficha, sin ninguna relación de monitor.
  **El comodín «POR DEFINIR» SÍ es de fuera**: no pasa lista (no tiene delegación; se reconoce por
  el nombre del grupo de la relación). Quien solo está ahí sigue saliendo en «Tu equipo» de
  coordinación para vincularlo.
- **Dos implementaciones que deben decir lo mismo**: aquí `sticpa_pl_monitor_fuera_de_pasar_lista()`
  (la web, con la marca de la ficha en `sticpa_equipo_papeles()`) y `monitorOutsideRollCall`
  en `comunicaMiddleware:src/authz/principal.ts` (la app, por `/v1/me` → `roles`). Tests:
  `MonitorFueraDePasarListaTest` y `test/principal.test.ts` + `test/mariadb-rollcall.test.ts`, en el mismo orden.
- Coste en la web: el menú era «coste cero»; ahora, solo con la marca de monitor, hay una
  consulta de grupos (cacheada, la que ya calienta el Guardián) cada 10 min por sesión
  (`scp_equipo_fuera`). Por eso el tope de la home en `CosteLlamadasAreaTest` sube de 3 a 4 esperas en frío.
- Coordinación sigue viendo a estos monitores en «Tu equipo» (Apoyo y «de otros grupos»): el papel
  se quita de quien lo tiene, no de la lista que ve quien coordina.

### Varias delegaciones (23/10/2026)

**El caso.** David Soler y Jesús Segarra son de Castellón (su ficha, `Contacts.assigned_user_id`)
y coordinan Burriana; David además lleva el COM 1 de Burriana. Antes la delegación era
una sola (la de la ficha) y nunca habrían visto Burriana. Y peor: el alcance de
coordinación no miraba de qué delegación era la relación, así que coordinar Burriana
te hacía **coordinador de Castellón**.

**Cómo queda** (`inc/stic-pasar-lista-crm.php`):

- **Delegación de la ficha** (`sticpa_pl_home_delegation()`): la de siempre. Es la que
  manda en lo PERSONAL: a qué eventos puede apuntarse (`sticpa_viewer_audience()`), de
  quién es su inscripción o su pago si el evento no tiene dueño.
- **Delegaciones del equipo** (`sticpa_pl_team_delegations()`): la de la ficha más cada
  delegación donde tenga una relación **vigente** de monitor, coordinación o acompañamiento
  asignada a ella (`assigned_user_id` de la relación). Ser participante no cuenta. Sale de
  `sticpa_pl_mis_rels()`, que ahora trae también la delegación de cada relación: cero
  consultas más.
- **Delegación de trabajo** (`sticpa_pl_delegation()`): la de la ficha, o la que haya
  elegido en el **selector** (pestañas «Castellón · Burriana» bajo la cabecera de Pasar
  lista, Coordinación y Grupos y fichas; solo sale a quien tiene más de una). Todo Pasar
  Lista, Mis Grupos, Coordinación, reuniones y sesiones trabajan con ella, igual que antes
  con la única que había: grupos, monitores, eventos, cachés y lo que se escribe
  (`assigned_user_id`) son de la delegación elegida.
- El selector manda `?delegacion=<id>` y lo recoge la puerta de las páginas del equipo
  (`sticpa_equipo_puede_abrir()`) antes de mirar el papel, y después `sticpa_pl_maybe_refresh()`;
  `sticpa_pl_set_active_delegation()` solo acepta una de sus delegaciones del equipo. La
  elegida va atada al perfil (`scp_user_id`): una madre que pasa a ver a su hija no se la
  pasa. Se borra al cerrar sesión.
- **La coordinación (y el acompañamiento) solo vale en su delegación**
  (`sticpa_pl_rel_en_mi_delegacion()`): en Castellón cuentan las relaciones de Castellón y
  en Burriana las de Burriana. Una relación sin delegación cuenta solo en la de la ficha.
  Las 7 coordinaciones que había el 23/10/2026 tenían todas delegación.
- **Monitor solo en otra delegación** (decidido por el propietario el 25/12/2026): ve los grupos de donde es monitor y
  no los de la delegación de su ficha, aunque esta lleve la marca «monitor» (`sticpa_pl_monitor_solo_en_otra()`). Entra
  directamente en la otra, sin pestaña de la suya (`sticpa_equipo_ir_a_su_delegacion()`), y conserva «Monitor/a» y el
  aviso del certificado. Con la marca y ninguna relación de monitor vigente, todo como siempre. El middleware hace lo
  mismo para la app (`computePrincipal`).
- Un enlace a un grupo de otra de sus delegaciones (pasar lista, ficha del grupo) se abre
  en la delegación del grupo (`sticpa_pl_follow_group_delegation()`), solo cuando no está
  en la actual.

**Monitores del COM que llevan un grupo del MIC** (p. ej. Ainhoa Cebrián en Burriana): no
hay doble inscripción en el mismo evento. Son dos eventos distintos: en el del COM está
inscrita como participante (`attendant`) y en el del MIC como monitora (`organizer`).

---

## 3. La lista de monitores: el defecto es al revés, y a propósito

En los chavales, sin marcar **no** es una falta: no sabemos si vino y escribirlo
metería una ausencia falsa en el porcentaje que ve la familia.

En los monitores es lo contrario: **se asume que vienen siempre.** Coordinación
no repasa doce nombres uno a uno, sino que afirma «vinieron todos menos estos».
Así que la pantalla arranca **todo en verde** y solo se marca en rojo quien no
estuvo.

Consecuencia importante en el guardado: al guardar se escribe **`yes` explícito**
para todos los no marcados, no se dejan vacíos. Si se dejaran vacíos, el
porcentaje del monitor saldría a cero aunque hubiera venido siempre. Aquí el
verde **es un dato**, no un hueco — y por eso se puede escribir.

Es la única pantalla del sistema donde no marcar significa algo. Está dicho aquí
para que nadie lo «arregle» dentro de un año.

### El motivo de una falta (26/09/2026)

En los chavales el motivo es un extra; en los monitores, y sobre todo en las
**reuniones de programación**, es lo que se viene a mirar: una falta a una de
las tres o cuatro reuniones del año se habla, y lo primero es el porqué.

- Se escribe en la misma hoja del gesto largo que en los chavales (justificada,
  parcial y el campo «Añadir un motivo») y va a
  **`stic_Attendances.description`**. No hay otro campo para esto: se miró el
  módulo entero por MCP el 26/09/2026. La categoría ya la lleva `status`
  (`no_justified` frente a `no_unjustified`).
- En la lista de monitores el motivo **se dice bajo el nombre**
  («Justificada · Examen»), cortado a una línea; entero se lee en la hoja.
- En la **ficha del monitor**, debajo de los cuadraditos de «Reuniones», va
  cada falta con su reunión y su porqué —o «sin motivo», que también es un
  dato—, y el motivo sale en el título de cada cuadradito (sábados incluidos).
- Volver a «vino» se lleva el motivo, y «Quitar la marca» vuelve a verde: en
  esta lista no existe «sin marcar».

Hasta ese día la hoja ya dejaba escribir el motivo, pero el formulario de
monitores no lo enviaba: se perdía sin avisar.

### Guardar con monitores sin inscribir (26/09/2026)

Casi ningún monitor está inscrito al evento (y al de reuniones, ninguno al
empezar el curso), así que el primer guardado de cada evento **crea sus
inscripciones**. Va en tandas y la pantalla relee con ellas; antes iba uno a
uno —~75 llamadas para 14 monitores— y la relectura, con el mapa de antes,
decía que no se había guardado nada. El detalle está en el parte de estado §1.

---

### Quién sale en la lista de monitores (26/09/2026)

Sale quien tiene una relación **`monitor` vigente** (sin `end_date` o con ella
en el futuro), asignada a la delegación, y colgada de un **grupo de la
delegación** que entre en el alcance. **La inscripción al evento no cuenta**:
las inscripciones las crea Pasar Lista al guardar.

- **Sin grupo de la delegación** (vacía, o el comodín «⚠️ Grupo monitoreado -
  POR DEFINIR!», que no es de ninguna): sale solo a quien coordina **toda la
  delegación**, en «Sin etapa» y con «Sin grupo asignado». Es como llegan los
  monitores nuevos, y la reunión de septiembre es justo la suya.
- **Se vincula desde la app** (27/09/2026): en su ficha («Sus grupos» dice
  «Sin grupo asignado» con un desplegable y «Vincular») o en Mis grupos →
  Monitores, sección «Sin grupo». La relación sale de la lista de monitores,
  no del POST, y `sticpa_pl_assign_group()` vuelve a comprobar coordinación,
  grupo y relación de la delegación.
- **Un monitor del curso pasado que sigue saliendo** tiene la relación abierta:
  se arregla en el CRM poniéndole `end_date`.

La regla está en `sticpa_pl_coord_monitors()` y la usan la lista, la ficha y
Mis grupos, así que lo que se ve en una se puede abrir en las otras.

## 4. Los datos del monitor: mejor que el CRM, y en otro orden

**Reescrita el 28/08/2026.** La primera versión abría con el certificado de
delitos sexuales; el propietario pidió lo contrario: «poniendo más arriba los
datos de más interés (por ejemplo el de delitos sexuales pues el primero no hace
falta)». Tiene razón — es una obligación legal, sí, pero es una casilla, y una
casilla no es la persona.

El orden es el de la conversación real de seguimiento (afinado el 28/08/2026
por el propietario: **el papeleo, al final**):

1. **Quién es y cómo se le llama.** Nombre grande, la línea que le sitúa
   (grupos · curso · edad · desde cuándo es monitor) y los dos botones de
   WhatsApp y Llamar. Debajo, **una sola línea**: el correo, que se LEE, y el
   otro teléfono, que solo se PULSA y por eso cabe en un botón redondo con el
   número en su `aria-label`. El móvil no se repite: ya está en los botones.
   Si ha pedido que no se le llame, se dice aquí y no enterrado abajo.
2. **Cómo va este curso** — es el motivo de abrir la ficha. Tres pistas de
   cuadraditos **separadas y nunca promediadas** (plan 038):
   - *Sábados*, con porcentaje.
   - *Reuniones de programación*, con fracción y no porcentaje: con tres o
     cuatro al año, un 75 % suena a nota y es una sola falta.
   - *Listas de su grupo*, con quién la pasó. **Esta fila se lee junto a la de
     sábados o no se lee**: una lista de grupo la puede pasar cualquiera que
     cubra ese sábado, así que «no la pasó» puede querer decir «no vino y la
     pasó un compañero», que es correcto. Está dicho en la propia pantalla.
   - Un sábado sin marcar es un hueco, no una falta: no cuenta en el
     porcentaje y se dice aparte.
3. **Sus grupos**: el que lleva y **el suyo** —la relación `grupo` COM-LC, que en
   el CRM está en otra pestaña y aquí no—, con los recuentos calculados en vivo
   y con quién los comparte. El que lleva enlaza a su lista.
4. **Seguimientos**, y solo los de ESTE curso: el CRM devuelve las notas de
   todos los años en la misma lectura y una lista de cinco cursos es un
   archivo, no una pantalla de seguimiento. Un enlace discreto trae los del
   curso anterior, y no cuesta ninguna consulta porque los datos ya estaban.
   Sin nada apuntado, un vacío tranquilo —contorno discontinuo y una frase—, no
   un aviso con icono de información: que no haya notas en octubre es lo normal.
   El alta va **detrás de un botón** que abre el formulario y pone el foco en el
   desplegable: se escribe entera sin tocar la pantalla otra vez.
5. **Por dónde ha pasado**: curso a curso y con quién estaba. Plegable y
   abierto de partida, con la cuenta de cursos en la cabecera.
6. **El papeleo, al final**: «En regla» (aquí dentro va el certificado de
   delitos sexuales), «Datos MCM» (nivel, etapa, pañuelo, desde cuándo) y
   «Formación» (solo lo que tiene, con el aviso de «titulado pero sin archivo»).
   Y cerrando, plegados, los **datos personales**: documento, nacimiento,
   dirección, centro educativo y nº de persona.

**Sin familia y sin salud.** Un monitor es un adulto: sus datos de salud no son
asunto de coordinación en esta pantalla.

En la **lista** de monitores, en cambio, no va nada de esto: solo una nota en
rojo cuando algo no va. Ahí la pregunta es *a quién hay que mirar* de los
treinta, y una lista con treinta porcentajes es una lista que nadie lee.

---

## 5. Cómo conviven grupos y monitores en la misma pantalla

Preguntas si los monitores van encima o debajo de los grupos. **Debajo, y como
una sección más del mismo árbol.**

El razonamiento: coordinación también tiene grupos (o no), así que no puede haber
dos interfaces. La pantalla es **la misma** y lo que cambia es cuántas secciones
tiene:

```
Tu grupo                        ← si lo tienes (ya existe)
MIC · COM · LC                  ← los grupos de tu alcance (ya existe)
─────────────────────────────
Monitores                       ← solo si coordinas
Reuniones                       ← solo si coordinas
```

Debajo y no encima porque **lo frecuente es pasar lista de tu grupo**, incluso
siendo coordinador: eso pasa cada sábado, y coordinar monitores pasa una vez al
mes. Lo que se usa más va arriba, y el orden no cambia según quién entre — que
es lo que permite aprender la pantalla una vez.

---

## 5 bis. Cómo se LLEGA a lo de coordinación (10/09/2026)

Todo lo de arriba estaba construido y no se veía. Coordinación entraba por el
final de la home de Pasar lista, y la puerta de Pasar lista se abría con una
sola condición: *ser monitor*. Dos consecuencias:

1. **Quien coordina sin llevar la marca de monitor no veía nada.** Ni «Pasar
   lista», ni «Mis grupos», ni por tanto las pantallas de coordinación. Hoy no
   le pasa a nadie porque la única persona con `coordinacion_mic_com` lleva
   también `monitor`: funcionaba **de casualidad**.
2. **Nada decía que el acceso ampliado venía de coordinar.** Aparecían dos
   filas más al final de una pantalla y ya está.

Lo que hay ahora:

- **Un solo sitio decide** quién es del equipo de monitores y qué secciones lo
  forman: `sticpa_equipo_secciones()` (`inc/stic-equipo.php`), que responde por
  los tres papeles —monitor, coordinación, acompañamiento— y **sin llamar al
  CRM**. El menú y la home la usan; no se vuelve a escribir la condición.
- **El «menú de datos de monitores» es un grupo propio en la home**, entre «Tu
  día a día» y «Tu cuenta»: ~~Monitor/a · Pasar lista · Mis grupos · Monitores ·
  Reuniones~~ → desde el 28/09/2026, **Pasar lista · Mis grupos · Coordinación**
  (§5 quater). La barra de navegación es de una sola línea con desbordamiento a
  «Más» y no admite encabezados de grupo, así que el agrupado visual vive donde
  hay sitio para leerlo.
- **«Monitores» es la puerta a los seguimientos**: la lista → la ficha de cada
  monitor → sus seguimientos. Antes solo se llegaba bajando del todo en la home
  de Pasar lista.
- **Acompañamiento entra a «Monitores» pero no a «Reuniones»**: acompañar no es
  coordinar (§7 y `PASAR-LISTA-SEGUIMIENTOS.md` §5), y las reuniones de
  programación las monta coordinación.
- **Se dice por qué**: un chip «Coordinación» / «Acompañamiento» junto al
  grupo de la home, y el **alcance en la cabecera** de cada pantalla de
  coordinación. (Hubo también una frase *«Ves esta pantalla porque
  coordinas…»*; se quitó el 24/09/2026 porque repetía el chip y la cabecera —
  `design.md` §6.4—.) El alcance sale de `sticpa_pl_coord_scope_label()`, que
  **no se come el segmento**: antes un coordinador de COM II leía «COM» a secas.

## 5 ter. Las pantallas, repasadas (26/09/2026)

Una pasada de UI/UX sobre Monitores, Reuniones, la ficha y el bloque de la
portada, a la vez que el arreglo del guardado (parte de estado §1):

- **La cabecera dice de quién es la lista, siempre.** Monitores enseñaba el
  alcance solo si había etapa o segmento: quien coordina la delegación entera
  no veía nada. Ahora sale siempre («toda la delegación» incluido), y el
  subtítulo dice **cuántos monitores** hay que repasar (el día ya lo dice el
  selector de al lado). En una **reunión** el título es su nombre
  («Programación del 2.º trimestre») y debajo, fecha y alcance. Reuniones
  lleva también el alcance.
- **La pista cuenta lo del motivo.** La de los chavales decía «vino / no vino»
  y «parcial o justificar»; en monitores el toque solo pone y quita faltas, y
  lo importante vive en el gesto largo: *«Toca la fila para marcar una falta.
  Mantén pulsado para justificarla y escribir el motivo.»*
- **Reuniones: el estado con el idioma del historial de un grupo.** ✓ verde
  con «11 vinieron · 3 faltas», círculo vacío con «sin pasar», «sin registro»
  si se omitió, y nada si todavía no ha llegado. Antes era una frase al final
  de la línea gris.
- **Crear una reunión va detrás de «+ Nueva reunión».** A esta pantalla se
  viene a elegir una reunión; crearla pasa tres o cuatro veces al año, y con
  el formulario siempre abierto «Crear reunión» era el único botón de marca y
  parecía lo principal. Sale abierto solo si no hay ninguna reunión o si el
  alta acaba de fallar (para corregir sin buscar el botón). Usa el mismo
  desplegable que el alta de un seguimiento en la ficha.
- **La portada avisa de la reunión sin pasar**, con el ámbar y el «Recuperar»
  de las listas de grupo, que llevan directo a su lista. Solo la **última**
  reunión celebrada y solo durante **un mes**: una reunión suspendida no se
  puede borrar ni marcar «Sin registro» desde aquí, y el ámbar se quedaría
  hasta la siguiente. **La lista semanal de monitores no avisa, a propósito**:
  si coordinación no la pasa cada sábado, sería un ámbar fijo que enseña a no
  mirar el ámbar (también el de las listas de grupo). Cero consultas: las
  sesiones de reuniones van en la segunda tanda de la portada.
- **Ficha**: sin inscripción al evento de reuniones dice *«Todavía no aparece
  en ninguna lista de reunión.»* en vez de un «0 de 0» con cuadraditos vacíos.
- **44 px** (`design.md` §2): las pestañas «Chavales / Monitores» de Mis grupos
  medían 32 px (37 las de arriba) y el `<select>` del día se quedaba en 42 px
  dentro de su pastilla de 44. Anotado en `MIS-GRUPOS.md` §8 para que nadie lo
  «arregle» de vuelta.
- **Los avisos de guardado** (verde / rojo) llevan clase —`pl-notice--ok`,
  `pl-notice--error`— y no un color en `style=`, que `design.md` §4 prohíbe.

## 5 quater. Nombres y sitios, repasados (28/09/2026)

El propietario: *«las de monitores y coordinación son un poco mareantes porque
los nombres no están muy claros»*. Lo eran. Cinco secciones con nombres que no
se entendían juntos:

| Antes | Qué era de verdad | El problema |
|---|---|---|
| **Monitor/a** | Tus datos de monitor (trayectoria, formación, delitos sexuales) | El nombre de un papel, no de una pantalla. Y al lado de «Monitores» parecían lo mismo. |
| **Monitores** | *Pasar lista* a los monitores el sábado | La descripción prometía «fichas y seguimientos»; las fichas estaban en otra pantalla. |
| **Reuniones** | Otra forma de pasar esa misma lista | Sin decir de qué reuniones. |
| **Mis grupos → Monitores** | El directorio de fichas de monitores | Metía monitores en la pantalla de los chavales. |
| **Pasar lista** | Solo la lista de los chavales… y al final, la de monitores | — |

**Y un fallo**: quien **solo acompaña** tenía «Monitores» en el menú y la
pantalla le contestaba «Esta pantalla es de coordinación», igual que la pestaña
de Mis grupos. No tenía por dónde llegar a las fichas y seguimientos que sí
puede leer. **Otro**: en Mis grupos, dentro de un grupo, el nombre de cada
monitor enlazaba a su ficha también para un monitor raso, que acababa en el
mismo «es de coordinación».

Lo que hay ahora — **un verbo por sección**:

| Sección | Para qué | Quién |
|---|---|---|
| **Pasar lista** | Marcar quién ha venido. Para coordinación incluye, en su bloque del final, la **Lista de monitores** y las **Reuniones de programación**: pasar lista es pasar lista, sea de quien sea. | Equipo |
| **Grupos y fichas** *(antes «Mis grupos»)* | Leer las fichas de los chavales, sin marcar nada. Dentro de un grupo se ve quién lo lleva. | Equipo |
| **Coordinación** *(nueva, `single_stic_coordinacion`)* | Todo lo de coordinar en una pantalla: la reunión sin pasar (ámbar), **Lista de monitores**, **Reuniones de programación**, **Resumen de grupos** y **Tu equipo** — el directorio de monitores por etapa, con buscador, «Sin grupo» y «Vincular»; cada fila abre la ficha y sus seguimientos. | Coordinación y acompañamiento (este sin la lista ni las reuniones) |
| **Monitor/a** *(antes «Mis datos de monitor», que antes fue «Monitor/a»; vuelve el 20/11/2026)* | Tu formación y certificados. Va en **Tu perfil**, junto a «Mis datos»: es dato tuyo, no herramienta del equipo. | Monitores |

**Los bloques del menú** (igual en la barra, el móvil y la portada, y sin
mezclarse): **Actividades** (Eventos, Inscripciones, Calendario, Pagos,
Documentos — lo de miembro del MCM) · **Equipo de monitores** (Pasar lista,
Grupos y fichas, Coordinación) · **Tu perfil** (Mis datos, Mis datos de
monitor, Usuario y contraseña). **Para quien es del equipo, «Equipo de
monitores» va el primero**, delante de Actividades, en los tres sitios a la vez
(plan 043, CAR-1, 10/10/2026): pasa lista todos los sábados y se apunta a algo
tres o cuatro veces al curso. Para los demás, el orden de arriba.

Decisiones:

- **La Lista de monitores y las Reuniones tienen dos puertas** (Pasar lista y
  Coordinación). Es la misma pantalla, no dos: se vuelve por la que se entró
  (`&desde=coordinacion`, lista blanca de un valor). Desde el plan 042 (COO-3)
  el **Resumen de grupos** también: entra con `desde=coordinacion` y vuelve a
  Coordinación; y una lista o una ficha de monitor abierta desde el Resumen
  vuelve al Resumen (`desde=resumen` / `resumen-coordinacion`, `vengo=resumen`).
  La lista blanca de `desde` está en `sticpa_pl_desde()`. El menú resalta la
  sección de la subpantalla (`sticpa_menu_section_for()`, `menu.php`), por la
  puerta de entrada: lo abierto desde Coordinación es de Coordinación.
- **La ficha del monitor vuelve a Coordinación** (antes a la lista del sábado,
  que no es de donde se viene a leer una ficha). Desde Mis grupos sigue
  volviendo a Mis grupos.
- **El aviso de la reunión sin pasar** sale en las dos portadas con la misma
  regla: `sticpa_pl_reunion_pendiente()` (`inc/stic-pasar-lista-ui.php`).
- **Coste**: sin cargador propio. 7 llamadas en 3 viajes con la caché fría
  (`CosteLlamadasTest`), lo que ya pedían sus piezas por separado. Desde el
  plan 042 (COO-2), 9 en los mismos 3 viajes: ver abajo.
- **Cada fila dice lo que hay, no lo que es** (plan 042, COO-2, 09/10/2026). La
  portada era un índice: para saber si se pasó lista el sábado había que entrar
  en el Resumen. Ahora «Resumen de grupos» dice «sáb 15 nov · 1 de 2 listas ·
  falta C2» (o «todas pasadas»), con el alcance de quien mira y la misma cuenta
  que la tarjeta del Resumen (`sticpa_pl_ultima_sesion_estado()`); y «Lista de
  monitores», la última sesión celebrada: «pasada: 11 vinieron, 3 faltas»,
  «sin registro» o «sin pasar», **en gris**: la regla de §5 ter (la lista
  semanal de monitores no avisa) se mantiene. La reunión sin pasar lleva su
  cabecera («Falta 1 lista»), como en la portada de Pasar lista. Cuesta las
  sesiones de los eventos de etapa (1-2 llamadas), que viajan en la tanda de
  las de reuniones.

## 6. Campos y valores que hay que crear

**Nada: está todo hecho.** Verificado contra el CRM el 10/09/2026 (por MCP), y
las marcas 🔨 de abajo estaban obsoletas — que es exactamente lo que hace que
alguien cree un campo duplicado, así que quedan corregidas.

### ✅ `stic_Contacts_Relationships.relationship_type` → un valor más

```
coordinacion_mic_com
```

**Existe y está en uso** (10/09/2026): hay relaciones reales con ese valor, y
también con `acompanamiento_mic_com`.

El alcance se lee de `ajmcm_etapa_relacion_c` (ya existe) y del segmento del
grupo. No hace falta ningún campo nuevo en la relación.

### ✅ `LIS_listas` → `ajmcm_tipo_c`

| | |
|---|---|
| **Módulo** | `LIS_listas` |
| **Etiqueta** | Tipo de lista |
| **Tipo** | Desplegable |
| **Valores** | `participantes` [Participantes] · `monitores` [Monitores] |
| **Por defecto** | `participantes` |

Por qué hace falta: hoy una lista es sesión × grupo. La lista de monitores de un
sábado es otra cosa distinta en la **misma** sesión, y sin este campo las dos se
pisarían. Con él, «la lista del C1» y «la lista de monitores del COM» conviven.

Un solo campo, y las listas que ya existen siguen valiendo porque el valor por
defecto es el que ya son.

> **Estado 27/08/2026: hecho y en uso.** El campo existe en el CRM y es
> **requerido** (verificado con `get_module_fields`). El plugin lo manda
> explícito en las dos familias, y `LIS_listas` se lee una vez para ambas
> (`sticpa_pl_listas_index()`), con un índice por familia.
>
> La lista de monitores va **sin grupo**, porque el alcance es la etapa. Eso
> deja **una por sesión y delegación**: si MIC y COM comparten evento, sus
> coordinadores comparten la lista y el último que guarde deja sus números (las
> asistencias por persona siguen siendo correctas). Separarlas pediría un campo
> de etapa en `LIS_listas`, que **no existe** y no se ha inventado. Si se decide
> que hace falta, se pide al CRM y se documenta en `CAMPOS.md`.

### ✅ El evento de reuniones

No es un campo: es un registro. Uno por delegación y curso, asignado al usuario
de la delegación:

```
Monitores | Reuniones de programación 2025-2026
```

Se puede crear a mano una vez, o dejar que lo cree la pantalla la primera vez que
coordinación añada una reunión. **Lo crea la pantalla**, que es una cosa menos
que recordar en septiembre.

Y de hecho **ya está creado** en el CRM con ese nombre exacto (10/09/2026).

> ⚠️ **16/10/2026: el nombre ya no tiene que ser exacto.** El de 2026-2027 de
> Castellón se creó como `Monitores | Reuniones de programación CS 2026-2027`
> (con el código de la delegación) y la pantalla de Reuniones salía vacía con
> dos reuniones con su lista pasada (Segart y Soñación). Ahora vale el prefijo
> `Monitores | Reuniones de programación` más el curso, con lo que haya en
> medio (`sticpa_pl_es_evento_reuniones()`); si hay uno con el nombre exacto,
> gana ese. Así tampoco se abre un segundo evento al crear una reunión.

> **16/10/2026: «Crear la sesión de hoy».** Cuando el evento de la lista de
> monitores (o el de un grupo) no tiene ninguna sesión todavía, la pantalla ya
> no se queda en «Este evento aún no tiene sesiones»: ofrece crear la de hoy
> (una hora desde la hora en punto, con el mismo creador que «Pasar lista en un
> evento», que relee antes para no duplicar) y abre la lista sobre ella.

### ✅ Depende de lo ya pedido

- `ajmcm_GRUPOS.ajmcm_segmento_com_c` — **ya existe** (enum, con `com_1`,
  `com_2` y `com_3`; verificado el 10/09/2026), así que el alcance por segmento
  filtra.

---

## 7. Anotado para la siguiente iteración: seguimientos de monitores

**No se hace ahora.** Queda escrito para no perderlo:

Dos tipos de nota, que son distintas y no conviene mezclar:

1. **Incidencia puntual** — «este día, a este monitor le pasó esto». Fecha,
   quién lo escribe, qué pasó.
2. **Valoración de trimestre** — un texto por monitor y trimestre, más largo y
   más pensado.

Y una tercera cosa, con visibilidad propia:

3. **Notas de acompañamiento** — más privadas todavía. Las escribe y las lee
   **solo quien acompaña**. Ni coordinación general.

Las reglas de quién ve qué, que es lo delicado:

| | Ve las suyas | Ve las de otros |
|---|---|---|
| Un monitor | **No** | No |
| Coordinación (de su alcance) | — | Sí (1 y 2) |
| Acompañante | — | Sí, y además las de acompañamiento |

Que un monitor **no vea ni su propia valoración** es una decisión de encuadre,
no un descuido: una valoración escrita para hablarla en persona deja de servir si
se lee antes por una pantalla.

**Antes de crear módulo, hay que buscar si ya existe uno** de valoraciones o
notas en SinergiaCRM que sirva. Es lo mismo que hicimos con las listas: mirar
antes de crear.

---

## 8. Lo que arregla coordinación desde aquí

La lista de «datos por revisar» ya está en el resumen. Sobre los participantes
sin grupo, la regla exacta:

- Solo **participantes MIC-COM** (`relationship_type = participante_mic_com`).
  Un monitor sin grupo no es el mismo problema y no se mezcla en la misma lista.
- Solo relaciones **vigentes**: una relación acabada el curso pasado no es un
  dato que falte, es historia.
- Se asigna el grupo tocando **la relación**, no la persona: el grupo de alguien
  es un dato con vigencia.
- El grupo destino tiene que ser **de la propia delegación**. Se comprueba en el
  guardado, no solo al pintar el desplegable.
