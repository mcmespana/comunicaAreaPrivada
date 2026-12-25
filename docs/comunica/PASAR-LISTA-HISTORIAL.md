# Pasar Lista — historial de lo cerrado

Lo que se arregló, con su causa y su fecha. **No es el estado actual**: para eso
está [`PASAR-LISTA-ESTADO.md`](PASAR-LISTA-ESTADO.md), que empieza por lo que
sigue abierto.

Esto se conserva por una razón concreta: **explica por qué el código es como
es.** Media docena de decisiones que parecen raras —el respaldo que solo salta
cuando el mapa entero falla, los campos planos pedidos junto al enlace anidado,
el tipo explícito en cada `LIS_listas`— son cicatrices de los bugs de aquí. Si
alguien las «simplifica» sin leer esto, vuelven.

Las trampas que siguen mordiendo NO están aquí: están en §3 del parte de estado,
que es de lectura obligada.

---

## Lo cerrado, por orden

Lo más nuevo, arriba. Los «§» de estos apartados son de `PASAR-LISTA-ESTADO.md`.

### ✅ Una lista de monitores por etapa: los del MIC, siempre contra el MIC (06/12/2026)

**El problema** (la 🔴 del 31/10): con MIC y COM en eventos separados, quien coordina
toda la delegación pasaba la lista de monitores del sábado sobre el primer evento que
hubiera (COM). Los monitores del MIC acababan inscritos y puntuando en el COM, y su
ficha —que miraba el evento de quien la abría— no veía lo que les marcaba la
coordinación del MIC.

**Ahora** (lógica pura en `inc/stic-pasar-lista.php`):

- `sticpa_pl_monitor_event()`: cada monitor va **siempre contra el evento de su etapa**
  (la de su grupo de curso más bajo, la de su sección). Sin etapa (Apoyo, Najar, sin
  grupo), el de la lista por defecto: `sticpa_pl_monitor_default_event()`, la etapa del
  alcance o la primera de COM, MIC, LC.
- **La lista semanal** (`single_stic_pasar_lista_monitores.php`) es de UNA etapa. Quien
  coordina toda la delegación la elige con un selector (`?etapa=MIC`, solo valores de
  `sticpa_pl_monitor_lists()`; un evento para MIC y COM, como el modelo antiguo, da una
  sola lista y no hay selector). Apoyo y los sin grupo salen en la de por defecto. La
  cabecera dice la etapa; el aviso de «también lleva grupo de esta etapa» dice si se le
  pasa lista en la de su etapa. El selector de día conserva la etapa y `desde`.
- **La fila «Sábados» de la ficha** usa el mismo `sticpa_pl_monitor_event()`: la ficha y
  la lista miran siempre el mismo evento, la abra quien la abra.
- **Coordinación** enseña el estado de la lista por defecto.
- **La MCM App ya lo hacía así** (`getMonitorsRoll` y `getMonitor` en
  `comunicaMiddleware/src/app/coordination.ts` y `monitors.ts`): no ha hecho falta tocar
  el middleware, que solo da al plugin las filas de cada consulta.
- Tests en `tests/PasarListaRenderTest.php` (`…una_lista_de_monitores_por_etapa`,
  `…evento_del_mic`, `…sabados_en_el_evento_de_su_etapa`…).
- **Lo que queda del pasado**: si antes del arreglo alguien marcó a monitores del MIC
  sobre el COM, esas asistencias siguen en el COM y no salen en su ficha. No se mueven
  solas; mirar en el CRM si hay inscripciones `organizer` de monitores del MIC en el
  evento COM.
- **Sin probar en el móvil**: el selector es HTML y CSS nuevos (`.pl-etapa-tabs`).

### ✅ La ficha del monitor y el resumen ya dicen lo mismo; reuniones con todos (31/10/2026)

**El bug.** En la ficha de Vicente Navarro (M4.1) salía «Listas del M4.1 · 0 de 1 ·
sin lista» y en el resumen de grupos «M4.1 · al día · todas pasadas». Tenía razón
el resumen. La ficha buscaba la lista del grupo en las sesiones del evento con el
que se abre: el del alcance de quien mira o, si no tiene etapa (coordina toda la
delegación o solo acompaña), el primero que haya, **COM**. Pero MIC y COM tienen
**cada uno su evento y sus sesiones**, aunque caigan el mismo sábado: la lista del
M4.1 cuelga de la sesión del MIC. Mirado en el CRM el 31/10 (Castellón, 24/10):
sesión del MIC `0000005e…` con la lista pasada; sesión del COM `0000097e…`, sin ella.
**Ahora** `sticpa_pl_seguimiento_monitor()` busca las listas de cada grupo en las
sesiones de **la etapa de ese grupo** (parámetro `$eventos`); la ficha pide esas
sesiones en la misma tanda.

- **Sin tocar, a propósito:** la fila «Sábados» de la ficha y la lista semanal de
  monitores siguen usando el evento del alcance (o el primero, COM) para las
  asistencias de los monitores; cambiar solo uno de los dos haría que la ficha no
  encontrara lo que escribe la lista. **Pregunta abierta:** con MIC y COM en eventos
  separados, un monitor del MIC al que marca quien coordina toda la delegación se
  inscribe y puntúa en el evento COM. Es coherente, pero quizá debería ir contra el MIC.
- ✅ **Hecho el 06/12/2026** (ver arriba, «Una lista de monitores por etapa»). ~~**⏰ Mirar dentro de poco** (anotado el 31/10/2026): es la 🔴 de la tabla de pendientes
  («quien coordina toda la delegación pasa la lista sobre el evento de COM»). Síntoma a
  buscar: un monitor del MIC cuyas asistencias de sábado no aparecen en su ficha, porque
  unas semanas las marcó la coordinación del MIC (evento MIC) y otras la de toda la
  delegación (evento COM). Arreglo propuesto: una lista por etapa (selector MIC/COM) y
  los monitores del MIC siempre contra el evento MIC. Tiene que cambiar a la vez la lista
  semanal y la fila «Sábados» de la ficha. Anotado también en MCM App (BACKLOG §4).~~
- Vicente no está inscrito en ningún evento semanal (mirado en el CRM), así que su
  «Sábados: no está inscrito» es cierto.

**Reuniones de programación** (`single_stic_pasar_lista_monitores.php`, con `reunion=1`):

1. **Quien coordina una etapa o un segmento ve y marca a TODOS los monitores de la
   delegación.** Los sábados no cambian: cada coordinación pasa lista de su alcance.
   Los de fuera de su alcance salen **sin enlace a la ficha ni aviso de seguimiento**
   (`fuera_de_alcance`): lo que se abre al toque no se amplía, solo la lista. La
   cabecera dice «toda la delegación».
2. **Los monitores sin grupo de Pasar Lista (Apoyo, Najar, Ruah, sin grupo) salen con
   «-» también en las reuniones**, con el mismo ciclo que los chavales
   (- → vino → no vino → -), sin escribir nada sin marca y sin contar en los números.
   Antes de hoy las reuniones eran la excepción («se espera a todos»).
3. Volver a «-» una marca **ya guardada** no la borra del CRM (igual que en la lista
   de los chavales): sin marca no se escribe nada.

Tests nuevos en `tests/PasarListaRenderTest.php` (el doble tiene ahora
`$eventosSeparados`: MIC y COM con eventos y sesiones propias, que es como son de
verdad). **Anotado en MCM App** (`docs/planes/area-nativa/06-coordinacion.md`,
«Cambios del plugin del 31/10/2026») para revisarlo cuando se use el área nativa.

### ✅ Lista de monitores: los que no van por grupos salen «sin marcar» (25/10/2026)

«Sin etapa» no era una etapa: eran los monitores **sin grupo de Pasar Lista** —los
de Apoyo, los de grupos que no pasan lista (Najar, Ruah…) y los nuevos sin
grupo—, y salían en verde como si fueran a venir. En la **lista semanal**
(~~no en las reuniones~~: desde el 31/10/2026 también en las reuniones, ver arriba):

- Arrancan **«-» (sin marcar)** y el toque cicla `- → vino → no vino → -`
  (`data-optional` en la fila). Sin marca **no se escribe nada** y no cuentan en
  «N vinieron» ni en `n_asistieron` de la lista (`opcional` en
  `sticpa_pl_save_monitors()`). Sin porcentaje ni aviso rojo.
- **Apoyo** va desplegado al final, con su cabecera, y lo ven **todas las
  coordinaciones** (también las de una etapa). En el CRM no hay «refuerzo»: son
  los grupos **«Monitores Apoyo»** y **«Apoyo»** (código `apoyo`), con la casilla
  de pasar lista a 0 (mirado por MCP el 25/10/2026). Quien además lleva un grupo
  real de otra etapa no es de Apoyo para esa coordinación.
- **Otros monitores** (Najar, Ruah, sin grupo…): plegados al final, solo para
  quien coordina toda la delegación, diciendo su grupo en vez de «Sin grupo
  asignado».
- Los dos bloques, **de joven a mayor** por fecha de nacimiento (ya viene con el
  mapa de relaciones: cero llamadas nuevas); sin fecha, al final y por apellido
  (`sticpa_pl_cmp_joven_a_mayor()`).

**Sin probar en el móvil**: el ciclo del toque es JS nuevo (`nextState(current, row)`);
los tests cubren el HTML y el guardado, no el gesto.

### ✅ Burriana arranca, y quien colabora con dos delegaciones (23/10/2026)

Montado en el CRM por MCP el 23/10/2026 (todo asignado a **MCM Burriana**,
`00000cf9-ba07-d57b-7c55-68cd2162ad76`):

- **Grupos** (todos de edades mezcladas, pasar lista marcado): `MIC 1`…`MIC 5`
  (códigos `M1`…`M5`) y `COM 1` (`C1`). Los chavales se reparten desde Comunica Tools.
- **Eventos de etapa** (ya existían): `MIC | Curso 2026-2027 · BU`
  (`00000a90-3bee-f50c-7017-6abe02022a78`) y `COM | Curso 2026-2027 · BU`
  (`00000e4d-4ef1-e533-fccc-6abe02172914`), ahora del 23/10/2026 al 14/05/2027.
- **Sesiones: los viernes, 17:30–19:00** (⚠️ hora puesta por nosotros, a confirmar).
  23 en el MIC y 22 en el COM: 23/10, 30/10, 6/11, 13/11, 20/11, 27/11 (solo MIC: ese día
  no hay COM), 4/12, 11/12, 8/1, 15/1, 22/1, 29/1, 5/2, 12/2, 19/2, 26/2, 5/3, 9/4, 16/4,
  23/4, 30/4, 7/5 y 14/5. **Sin sesión**: 18/12 (último antes de Navidad), 25/12 y 1/1
  (Navidad), 12/3 (pegado a Fallas), 19/3 (San José), 26/3 y 2/4 (Pascua) y desde el
  tercer fin de semana de mayo.
- **Reuniones de monitores**: `Monitores | Reuniones de programación BU 2026-2027`
  (`00000b89-642b-6950-9e8d-6adbe79c1e33`), sin sesiones: las crea coordinación desde la
  pantalla de reuniones.
- **Equipo**: Jesús Segarra y David Soler coordinan toda la delegación
  (`coordinacion_mic_com` sin etapa); David es monitor del COM 1 y Ainhoa Cebrián, de
  prueba, monitora del MIC 1. David y Ainhoa, inscritos como monitores (`organizer`) en el
  evento de su etapa; Jesús, en el MIC, el COM y las reuniones de Burriana. Jesús y David son de Castellón: ver «Varias delegaciones» en
  [`PASAR-LISTA-COORDINACION.md`](PASAR-LISTA-COORDINACION.md) §2.
- ⚠️ **Ainhoa Cebrián tiene DOS inscripciones en el COM de Burriana** (18/10, 14:34 y
  14:39), cada una con su compromiso de domiciliación de 5 €. Pendiente de que alguien
  decida cuál se cancela (y su compromiso) para no cobrarle dos veces.

### ✅ Monitores: el «error» al guardar, la lentitud y el motivo de las faltas (26/09/2026)

**Lo que se veía.** Coordinación guardaba la lista de monitores (sobre todo la
primera de una reunión) y la pantalla decía *«El CRM ha aceptado el guardado,
pero al volver a leerlo no está. N marcas no han quedado guardadas»*, después
de una espera muy larga.

**Lo que había de verdad en el CRM** (mirado por MCP el mismo día): la lista de
la reunión de Segart que Enrique guardó a las 09:53 estaba **entera y bien** —
14 inscripciones creadas por el plugin, 14 asistencias (11 «vino», 3 «no vino»)
y la `LIS_listas` con 11/3—. El guardado funcionaba; lo que fallaba era la
comprobación, y el camino hasta ella.

**Las causas, las tres a la vez:**

1. **La relectura usaba el mapa de inscripciones de ANTES de guardar.** A un
   monitor sin inscripción se le crea al guardar, pero la pantalla releía con
   el mapa viejo: sus asistencias recién creadas no eran «de nadie» y salían
   como marcas perdidas. Siempre, en la primera lista de cada evento.
2. **`sticpa_pl_flush($objSCP, 'struct')` no existía.** La función solo entendía
   `'state'` y `'all'`: con `'struct'` tiraba el estado y dejaba el mapa de
   inscripciones cacheado 24 h. El guardado siguiente no encontraba la
   inscripción y **creaba otra, con otra asistencia** (en reuniones se libraba
   solo porque un evento sin inscripciones se cachea 2 minutos). Además ese
   `flush` iba dentro del bucle y tiraba las actualizaciones que la tanda ya
   había traído, que se volvían a mandar una a una.
3. **Todo en fila.** Por cada monitor sin asistencia: la inscripción, su
   enlace, la asistencia y sus dos enlaces — cinco viajes seguidos. Catorce
   monitores, ~75 llamadas: más de medio minuto, y la webview o el servidor
   pueden cortar antes.

**Lo que se ha hecho** (con tests que reproducen el texto exacto del fallo con
el código de antes y pasan con el de ahora):

- `sticpa_pl_ensure_registrations()` y `sticpa_pl_write_attendances()`: las
  inscripciones que faltan, las asistencias nuevas y todos sus enlaces salen
  **en tandas**. Las tandas van de cuatro en cuatro (lo que fijó el plan 034
  para no cargar el CRM), así que la primera lista de 14 monitores sin
  inscribir pasa de ~75 esperas a ~22, y a ~11 si se apaga el refuerzo de
  enlaces (abajo). Volver a guardar una lista ya pasada son ~6. La inscripción
  lleva ya el evento en su campo plano (`stic_registrations_stic_eventsstic_events_ida`,
  como el formulario de inscripción del área), y el `set_relationship` queda de
  refuerzo, apagable con el filtro `sticpa_pl_refuerzo_enlaces`.
- El mapa de inscripciones vuelve **por referencia** a la pantalla y se
  completa **en la caché** (`sticpa_pl_regmap_remember()`) en vez de tirarla.
- `sticpa_pl_flush()` entiende `'struct'`.
- Los enlaces de una lista nueva (sesión, grupo, quién la pasó) van en una
  tanda (`sticpa_pl_lista_enlazar()`), en las dos pantallas.
- **Los respaldos que se bajan toda la delegación** (`..._session_attendances_direct`,
  `..._event_registrations_direct` y el de la ficha) ya no saltan con un simple
  vacío: solo si el CRM falla o devuelve filas sin el enlace. Antes, una
  reunión sin asistencias —o un evento de reuniones sin inscripciones— se
  descargaba TODAS las de la delegación en cada visita, para concluir que no
  había ninguna.
- La consulta por fechas de los avisos pide **solo los días con sesión**
  (`sticpa_pl_attendance_days_sql()`), no el tramo entero: con cuatro reuniones
  al año el tramo eran todas las asistencias del curso.
- La pantalla de **reuniones** agrupa sus lecturas en una tanda y dice de cada
  reunión si su lista está pasada y con qué números.
- **El motivo de las faltas de los monitores.** La hoja de estados siempre
  dejaba escribirlo, pero el formulario de monitores no lo mandaba y se perdía
  sin avisar. Ahora va a `stic_Attendances.description` —el mismo campo que en
  los chavales; comprobado por MCP que el módulo no tiene otro para justificar,
  y `status` ya distingue justificada de no justificada—, se dice bajo el
  nombre en la lista de monitores y la ficha del monitor enseña **cada falta a
  una reunión con su porqué** (y el motivo en el título de cada cuadradito).
- En monitores, «Quitar la marca» vuelve a verde (ahí no existe «sin marcar») y
  volver a «vino» se lleva el motivo.

**Lo que queda por comprobar en el CRM real** (la próxima vez que se guarde una
lista de monitores):

1. La pantalla dice **«Guardado»** a la primera, también en una reunión con
   monitores sin inscribir, y tarda segundos, no medio minuto.
2. Un segundo guardado de la misma lista **no crea inscripciones ni asistencias
   nuevas** (se mira en el evento: siguen siendo las mismas).
3. Las inscripciones nuevas salen **con el nombre del evento** (el campo plano
   del evento va ahora en el propio registro).
4. Un motivo escrito en la hoja llega a `description` de la asistencia.

**Cómo medir lo que queda** (antes de tocar más rendimiento): abrir la pantalla
con `&pl_diag=1`, que enseña cada llamada al CRM y su tiempo. Lo que hay que
buscar está en la lista de abajo.

### ✅ Las pantallas de coordinación, repasadas (26/09/2026)

Una pasada de UI/UX sobre Monitores, Reuniones, la ficha del monitor y el bloque
de coordinación de la portada. El detalle y el porqué de cada cambio están en
[`PASAR-LISTA-COORDINACION.md`](PASAR-LISTA-COORDINACION.md) §5 ter; en corto:

- **Cabeceras**: el alcance sale siempre (también «toda la delegación»), el
  subtítulo de Monitores dice cuántos hay que repasar y una reunión se titula
  con su nombre.
- **La pista de la lista de monitores** dice dónde se justifica una falta y se
  escribe el motivo (el gesto largo).
- **Reuniones**: el estado de cada una con el ✓ / círculo vacío del historial
  de un grupo, y el alta detrás de «+ Nueva reunión» (ya no es el botón de
  marca de una pantalla a la que se viene a elegir).
- **La portada avisa de la última reunión sin lista**, en ámbar y con
  «Recuperar», durante un mes. La lista semanal de monitores **no** avisa, a
  propósito.
- **Ficha**: «Todavía no aparece en ninguna lista de reunión» en vez de «0 de 0».
- **44 px** en las pestañas de Mis grupos y en el `<select>` del día.
- **«¿Coordina?» viaja en la primera tanda de la portada**: una espera menos
  para todo el mundo (5 → 4), coordine o no.

**Por comprobar en la app**: que «+ Nueva reunión» abre el formulario con el
teclado en el nombre, y que el aviso de la portada lleva a la lista de esa
reunión.

### ✅ Lo que vio coordinación el primer día (26/09/2026, noche)

Probado en producción con la reunión de Soñación: guardó bien, pero:

- **El pulsado largo seleccionaba toda la página y la hoja salía al final de la
  lista.** Arreglado; es la trampa §3.7.
- **Monitores nuevos que no salían** (Mencía Saiz, Ana Pardo). Su relación de
  monitor apunta al grupo comodín «⚠️ Grupo monitoreado - POR DEFINIR!», que no
  es de ninguna delegación, y la lista solo cogía monitores de grupos de la
  delegación. Ahora quien coordina **toda la delegación** los ve en «Sin etapa»,
  con «Sin grupo asignado» (`sticpa_pl_coord_monitors()`, la regla en un solo
  sitio para lista, ficha y Mis grupos). Quien coordina una etapa no: sin grupo
  no se sabe de cuál son. **Lo que decide quién sale es la relación de monitor
  vigente, no la inscripción al evento** (las dos no tenían ninguna).
- **Monitores del curso pasado que sí salen**: sus relaciones de monitor no
  tienen fecha de fin. Es un dato del CRM: cerrarlas (`end_date`) las quita.
- **Guardar tardó 15-20 s.** Con catorce monitores eran ~17 esperas; siete eran
  el refuerzo de enlaces (dos `set_relationship` por asistencia nueva). Ahora
  una lectura por id comprueba si el campo plano ya ató sesión, inscripción y
  evento, y solo se refuerza lo que no (`sticpa_pl_enlaces_pendientes()`). La
  lista (`LIS_listas`) se crea en la MISMA tanda que las asistencias, con su
  sesión y quién la pasó en el propio registro, y sus enlaces viajan con la
  lectura de comprobación; y se relee dentro de la última tanda. Con catorce
  monitores ya inscritos quedan ~6-8 esperas (eran ~17).
- **Seguía tardando ~20 s** (27/09/2026, mediodía). Tres cosas más:
  - **Las altas van en lotes**: en vez de una `set_entry` por fila de cuatro
    en cuatro (treinta monitores = ocho esperas), cuatro `set_entries` a la
    vez, cada uno con un cuarto de las filas (`sticpa_pl_crear_en_lotes()`):
    una espera por paso, sea cual sea el número de filas. No puede ir más
    lento que antes (si todo fuera guardar, empataría; el arranque de cada
    petición se paga cuatro veces y no treinta). Red de seguridad: un error del
    CRM sin `ids` → a la antigua, una a una; sin respuesta o con ids de menos →
    no se reintenta, para no duplicar. Se apaga con `sticpa_pl_set_entries`.
  - **Lo que no cambia no se escribe**: volver a guardar reescribía todas las
    asistencias (`sticpa_pl_att_needs_update()`).
  - **El diario de guardados apunta cuánto ha tardado** (la petición, lo que
    ha sumado el CRM y las cinco llamadas más lentas). Se lee con `&pl_diag=1`
    desde cualquier navegador, aunque el guardado se hiciera en la app.
- **En la app, la hoja quedaba debajo de la barra de pestañas y de la píldora
  de atrás/adelante** (27/09/2026): `body.sticpa-app-mode .pl-sheet` reserva
  ~184 px abajo (CONTRATO-APP-WEBVIEW §3).
- **Vincular desde la app** (27/09/2026): quien coordina toda la delegación le
  pone grupo a un monitor sin grupo desde su ficha o desde Mis grupos →
  Monitores (sección «Sin grupo»). Y la vista «Sin grupo» de Mis grupos cuenta
  ya a quien cuelga de un comodín, no solo a quien tiene el grupo vacío.
  Arreglado de paso: con dos o más personas sueltas, «Vincular» cogía el
  desplegable de la ÚLTIMA fila (se llamaban todos igual en un solo formulario).

### ✅ «Lo imprescindible»: una cajita arriba en las dos fichas (01/09/2026)

Una tira compacta de pastillas bajo los botones de contacto, con lo que hay que
saber ANTES de nada. Misma clase (`.pl-urge`), mismos colores y mismo sitio en
la ficha de un participante y en la de un monitor: es el mismo gesto y no
merece un segundo idioma.

**En la ficha de un chaval:** alergias e intolerancias **con su texto**, la
racha de ausencias si pasa del umbral, y los avisos abiertos. Estaba todo tras
contacto, asistencia y avisos: cuatro secciones de scroll hasta «Frutos secos
(anafilaxia)».

**En la ficha de un monitor:** los requisitos que le faltan, **por su nombre**.
El certificado de delitos sexuales no es un campo más — sin él esa persona no
puede estar con menores— y estaba enterrado en una lista de nueve filas donde
ocho están bien. Los permisos (LOPD, cesión de imágenes) **no** cuentan: un
«no» ahí es una decisión suya, no un incumplimiento, y ya lo distingue `req` en
`sticpa_pl_monitor_bloques()`.

**Lo que NO se hizo, y por qué.** El primer intento subió el bloque de salud
entero. Ocupaba media pantalla de campos etiquetados —tratamientos,
enfermedades, otras patologías— para llegar al único dato urgente, y arriba el
espacio es lo más caro que hay. Ahora arriba va el RESUMEN y los campos con su
etiqueta se quedan abajo, en su sección de siempre.

Sí, las alergias salen dos veces. Es a propósito: la cajita es para el vistazo
de tres segundos y la sección para la consulta, y quitar el dato de una de las
dos rompe justo el sitio donde se estaba mirando.

Si no hay nada que decir **no se pinta nada**. Una cajita vacía —o una verde de
«todo bien»— en cada ficha enseña a no mirarla, y el día que se ponga roja
tampoco se verá.

⚠️ Regla para quien venga: **cada pastilla que se añada resta a las otras.** Una
tira con seis cosas ya no es «lo imprescindible», es otra sección.

Esto obligó a arreglar dos mentiras del doble de test: devolvía la MISMA ficha
para cualquier id (así que las fichas sin alergias no existían) y no había forma
de pisar un campo para probar un requisito sin cumplir. Ahora hay
`FakeSCP::$fichaOverrides`.

Cierra la parte urgente de la fila 3 del plan 037.

### ✅ Mirado en el ENTORNO REAL por primera vez (04/09/2026)

Hasta hoy todo se comprobaba con tests contra un doble. Se entró a
`/aptest` con la cuenta de pruebas, se descargaron las pantallas y se
renderizaron en local contra el CSS del repo. **Tres cosas que los tests no
veían:**

1. **«0 chavales · 2 monitores» en 18 de los 19 grupos.** Bug de la guarda del
   recuento: preguntaba `isset($recuentos[$gid])`, y con un solo monitor esa
   clave YA existe, así que el respaldo al recuento del Guardián no saltaba
   nunca. La pregunta buena es por los PARTICIPANTES, que es el número que se
   está tapando. Arreglado, con un test que reproduce el texto exacto.

2. **El curso se ha cerrado y la pantalla no lo dice.** Las relaciones de
   participante llevan fecha de fin y las de un curso se cierran el 31 de
   agosto; las de monitor no caducan a la vez. Resultado: 19 grupos, cero
   participantes vigentes, A-Z con UNA persona y ni una palabra que lo
   explique. Quien abre eso concluye que la aplicación está rota. Ahora hay un
   aviso ámbar que lo dice, y la señal es la CONTRADICCIÓN —grupos con gente
   apuntada según el Guardián y ningún vigente—, no el cero a secas: un aviso
   que sale siempre no avisa.

3. **`padding-inline` no se aplicaba.** `.stic-container` lleva
   `padding: 0 !important` en custom-style §2, así que el aire lateral se
   quedaba en cero y las tarjetas iban pegadas al cristal. Medido en el
   navegador: `paddingLeft: 0px` con la regla escrita. Con `!important`, 4.1 px.

**Cómo se hizo, por si hace falta repetirlo.** El navegador no puede salir a
internet en este entorno (el relay corta los túneles a los 6 s; le pasa a
cualquier dominio). Pero `curl` sí: se hace login con `curl -c/-b`, se bajan
las pantallas, se reescriben los `<link>` del plugin a los ficheros locales del
repo y se sirve con `python3 -m http.server`. Chromium mide contra `localhost`,
que no pasa por el relay. Así se ve HTML real con datos reales y el CSS que se
está tocando.

⚠️ **Trampa del montaje:** los `<link>` del HTML descargado incluyen las hojas
DEL PROPIO PLUGIN. Si se bajan sin filtrar, entran duplicadas en la versión de
producción y ganan por orden de cascada — se mide la versión vieja creyendo que
es la nueva. Hay que quitarlas y dejar solo las del tema.

### ✅ Los márgenes laterales: resueltos (01/09/2026)

Pedido el 28/08 («se pierde mucho espacio por los lados, hace falta un poco pero
no tanto») y arreglado el 01/09.

**Por qué no se arreglaba.** El relleno lateral de `.stic-tab-content` ya valía
CERO (§20.a lo pisa con `!important`), así que tocarlo no movía un píxel. El
hueco lo mete el tema de WordPress por fuera de `.stic-container`. El plan
anterior era medirlo en el móvil y restarlo — o sea, adivinar un número que
cambia con el tema, con el ancho y con la plantilla.

**Lo que se hizo en vez de eso.** `margin-inline: calc(50% - 50vw)` sobre
`.stic-container`: medio contenedor menos medio viewport es exactamente lo que
sobra a cada lado, **sea el que sea**. No hay número que medir ni que mantener.
Después se devuelve el aire deseado con `padding-inline: var(--pl-gutter)`, que
está en un solo sitio (hoy `0.25rem` ≈ 4 px: se pidió el mínimo).

⚠️ **El primer intento (01/09, por la mañana) NO FUNCIONABA y se dio por bueno.**
Sangraba `.stic-tab-content`, que va DENTRO de `.stic-container`… que tiene
`overflow-x: clip`. Y `clip` recorta a los hijos que se salen de la caja: el
padre le cortaba al hijo el sangrado entero. La página se veía exactamente igual
que antes, y encima el aire parecía «mucho» cuando lo que pasaba es que no se
estaba comiendo nada. Lo cazó el propietario mirándolo en el móvil, no los
tests. Ahora sangra `.stic-container` —un elemento no se recorta a sí mismo— y
el recorte que lo contiene a él vive en `body:has(.stic-container)`.

Tres cosas que lo sostienen, y las tres tienen test (`TokensCssTest`):

1. **Se sangra `.stic-container`, NO un hijo suyo.** Su `overflow-x: clip`
   recorta a los hijos que se salen, así que sangrar dentro no hace nada. Ese
   clip sigue haciendo falta: contiene a los bloques de dentro que sangran por
   su cuenta (plan 035). Al propio contenedor lo contiene un segundo recorte en
   `body:has(.stic-container)`, porque `50vw` incluye la barra de scroll en los
   escritorios que la pintan encima (~15 px).
2. **`clip` y no `hidden`.** `hidden` crearía un contenedor de scroll y se
   llevaría por delante el `position: sticky` de la barra de guardar.
3. **`width: auto !important`.** `menu.php` pinta ese div con
   `style="width:100%"` EN LÍNEA; con un ancho fijado, el margen negativo
   desplaza la caja a la izquierda en vez de ensancharla — el sangrado
   descoloca la página y no gana un píxel. Una hoja con `!important` gana a un
   estilo en línea que no lo lleva.

A partir de tablet (48rem) se desactiva: ahí no hay nada que recuperar, y
estirar hasta el viewport dejaría una lista de nombres de un metro de ancha.

Solo afecta a Pasar Lista y Mis Grupos: `pasar-lista.css` únicamente se carga
ahí.

### ✅ El navegador de fichas ya está: es «Mis grupos» (28/08/2026)

Se pidió y se hizo el mismo día. Sección propia en el menú, al lado de Pasar
Lista, con tres vistas (grupos / cursos / A-Z), buscador, recuentos, fotos y
anterior-siguiente entre fichas. Para coordinación, los monitores por etapa.

**El detalle entero está en [`MIS-GRUPOS.md`](MIS-GRUPOS.md)**, incluido cómo se
resolvieron las cinco preguntas que tenía abiertas. Lo que queda por decidir es
menor y está en su §6.

Lleva también el color graduado por curso, el orden de monitores por curso →
grupo → apellido con sus flechas, y la vista de **quien no está en ningún
grupo**, donde coordinación lo vincula en dos gestos con el mismo escritor que
ya usaba el resumen.

Lo que importa aquí: **no tiene ni un cargador propio**. Tres llamadas en una
sola tanda partiendo de frío, cero con la caché caliente. Si alguien añade una
consulta ahí, casi seguro está repitiendo una que ya existe — y salta el tope de
`CosteLlamadasTest`.

---

### ✅ Pasar lista ya pasa lista — pendiente de confirmar en producción

**La causa era el JavaScript, y llevaba ahí desde el primer commit de la fase 1**
(`88511ec`). Al enviar el formulario, el manejador de `submit` hacía:

```js
saveBtn.disabled = true;   // dentro del propio manejador de submit
```

Y **un control deshabilitado no se serializa**. El navegador construye los datos
del formulario DESPUÉS de ejecutar el manejador de `submit`, así que el botón
—que es quien lleva `name="pl_action"`— se quedaba fuera. Al servidor llegaba un
POST sin `pl_action`, PHP entraba en `if (!empty($_POST['pl_action']))`, decía
que no, y **se saltaba el guardado entero sin escribir ni una línea ni decir
nada**. La pantalla se recargaba igual y el borrador se había borrado ya.

Encaja con todo lo observado:

- **Cero rastro en el CRM**, que es justo lo que se verificó por MCP: ninguna
  `stic_Attendances` ni `LIS_listas` tocada después de las 14:00 UTC del 27/08
  (todo lo de ese día es de «API User MCP», la limpieza de la mañana).
- **Fallaba igual en participantes y en monitores**: las dos pantallas usan el
  mismo JS y el mismo botón.
- **«Sin registro» sí funcionaba**: ese botón no se deshabilita.
- **Ningún test lo veía**: un POST de PHPUnit trae `pl_action` puesto a mano. Es
  la misma familia de la trampa §3.2 — el doble (aquí, el test entero) no
  reproducía el comportamiento real del navegador.

Todo lo arreglado antes (los enlaces anidados, el `regMap`, la lista duplicada)
era real y necesario, pero estaba detrás de una puerta cerrada.

**El arreglo, por dos vías independientes:**

1. La acción viaja en un **campo oculto** (`<input type="hidden"
   name="pl_action" value="save" data-pl-action>`), que no depende de ningún
   botón. Los botones conservan su `name`/`value` para el caso sin JS, donde
   manda el último valor que llega — y «Sin registro» va después en el DOM, así
   que sigue ganando cuando se pulsa.
2. El JS ya **no deshabilita el botón hasta el tic siguiente**
   (`setTimeout(…, 0)`), y además pone la acción en el campo oculto.

### Y para que nunca vuelva a fallar en silencio

Esto es lo que convierte «no se guarda y no sé por qué» en un diagnóstico de
treinta segundos:

| Qué | Dónde |
|---|---|
| El transporte deja de tragarse los errores del CRM: `set_entry` ya no lee `->id` a ciegas, `set_relationship` mira su cuenta de fallos, y el motivo queda en `$objSCP->lastError` y en el `error_log` | `inc/stic-class-6.php` |
| El fallo de la `LIS_listas` y el de las relaciones **cuentan** como fallo (antes no: se decía «Lista guardada» con el CRM vacío) | `sticpa_pl_save()` |
| **Relectura del CRM tras guardar**: «Lista guardada» solo si se comprueba que está. Sin llamadas extra, la pantalla ya releía | `sticpa_pl_check_saved()` |
| **Diario de intentos** en `wp_options` (`sticpa_pl_save_log`), incluidos los que NO escriben: `nonce`, `sin_marcas`, `post_sin_accion`, con el tamaño del campo crudo recibido | `sticpa_pl_log_save()` |
| **Panel de diagnóstico** de solo lectura: `?pl_diag=1` en la portada, solo coordinación. Enseña el diario y las llamadas al CRM de la petición con sus milisegundos | `inc/stic-pasar-lista-diag.php` |
| El borrador del móvil ya no se borra al enviar, sino cuando el servidor confirma; y la cola sin conexión solo saca una entrada si el servidor confirma (antes un 200 con aviso se daba por enviado y la lista se perdía) | `js/stic-pasar-lista.js` |

### Cómo confirmar que está cerrado

Sigue valiendo el criterio de §7: un guardado real a mano en el navegador tiene
que dejar **una** `LIS_listas` con `estado = pasada`, sus dos enlaces y los
números correctos, y el `status` de cada persona marcada en la asistencia de ESA
sesión. Ahora, además, **la propia pantalla lo comprueba**: si dice «Lista
guardada» es que ha releído el CRM y estaba. Si algo falla, lo dice y lo apunta
en `?pl_diag=1`.

### ✅ Confirmado en producción el 27/08/2026

El propietario pasó lista de verdad y se guardó. **El bug está cerrado.**

### ✅ La lista de monitores ya se escribe (27/08/2026)

Antes se guardaban las asistencias de los monitores y **no quedaba constancia de
que la lista se hubiera pasado**: no había forma de distinguir «ese sábado nadie
la pasó» de «la pasaron y no vino nadie». El campo `ajmcm_tipo_c` existe justo
para esto y el plugin tenía `sticpa_pl_lista_tipos()` **sin que nadie la
llamara**.

Ahora:

- La lista de monitores se escribe con `ajmcm_tipo_c = monitores`, enlazada a la
  sesión y al monitor que la pasó, y **sin grupo**: el alcance de coordinación
  es la etapa, no un grupo.
- Las de participantes mandan su tipo explícito. Es un campo **REQUERIDO** en el
  CRM (verificado con `get_module_fields`): salía bien solo porque el CRM tiene
  `participantes` como valor por defecto, y apoyarse en eso es apoyarse en nada.
- `LIS_listas` se lee **una sola vez** para las dos familias
  (`sticpa_pl_listas_index()`), y cada una tiene su índice:
  `sticpa_pl_all_listas()` por sesión y grupo, `sticpa_pl_all_listas_monitores()`
  por sesión. Así una lista de monitores no puede aparecer como la lista de un
  grupo, que diría que un grupo pasó una lista que no es.
- La pantalla de monitores dice si ya está pasada, con sus números.

> ⚠️ **Límite conocido, a propósito.** Hay **una lista de monitores por sesión y
> delegación**. Si MIC y COM comparten evento —y por tanto sesiones— sus
> coordinadores comparten esa lista y el último que guarde deja sus números. Las
> asistencias de cada monitor son correctas en cualquier caso (son por persona);
> lo que se pisa es el resumen. Separarlas de verdad pide **un campo de etapa en
> `LIS_listas` que hoy no existe**, y aquí no se inventan campos. Si hace falta,
> se pide al CRM y se anota en `CAMPOS.md`.

### ✅ C1 se quedó sin participantes, y la causa era de las gordas (27/08/2026)

El grupo salía con «0 participantes» teniendo su gente viva en el CRM
(verificado: la relación de Solete existe, vigente hasta el 31/08/2026).

**La causa raíz: el CRM devolvía UNA PÁGINA y el plugin se la creía entera.**
Está contada como trampa en §3.5, porque va a volver a morder a quien escriba
una consulta nueva. En corto: `max_results = 0` no significa «sin límite»,
llegaban 20 de 109 relaciones, y los grupos que caían fuera salían vacíos.

Hubo además un agravante nuestro, y de ese día: por matar un 1+N en la pantalla
de monitores se quitó **entero** el respaldo por grupo, que es justo lo que
rescataba a un grupo cuya gente no venía en el mapa. El 1+N estaba en el bucle
sobre ~150 grupos, no en pintar un grupo:

- `sticpa_pl_group_people()` vuelve a rescatar el grupo que se está pintando.
  Cuesta UNA llamada y solo cuando ese grupo sale vacío.
- `sticpa_pl_group_people_bulk()` es la puerta para quien recorre grupos: no cae
  al respaldo nunca. Es la que usa `sticpa_pl_monitors_of()`.

### ✅ La ficha ya encuentra a la familia y sus teléfonos (27/08/2026)

Era el mismo tipo de trampa de §3.1, y llevaba a la ficha sin lo que más se
busca un sábado: el teléfono de casa.

- El código pedía el campo plano `stic_personal_environment_contacts_1contacts_idb`,
  que **no existe**: los DOS lados de la relación acaban en `_ida` (verificado
  con `get_module_fields`).
- Y leía los datos del familiar **solo del enlace anidado**, que esta instancia
  no puebla. Resultado: bloque de familia vacío en todas las fichas, sin un aviso.

Ahora se leen los dos campos planos, se descarta el lado del propio
participante, y los familiares se resuelven en **una sola consulta** para toda
la familia (el teléfono está en `phone_mobile`; no llega por el enlace). El
parentesco se traduce: el CRM lo guarda en inglés (`mother`) y debajo del nombre
de la madre eso se leía raro.

Detalle de campos, en [`PASAR-LISTA-CAMPOS-CRM.md`](PASAR-LISTA-CAMPOS-CRM.md).

### ✅ La casilla `ajmcm_pasar_lista_c` ya existe y está en uso (27/08/2026)

Creada en el CRM y rellenada: **20 grupos marcados de 28** en Castellón (fuera
quedan L1, L2, L3, L4, L6, L7, L8 y el grupo de apoyo sin código). Cuatro de los
que quedan fuera **tienen monitores** (L3, L4, L6, L8), así que esos monitores no
salen en la pantalla de coordinación — es lo que la casilla hace, pero conviene
saberlo antes de buscar el fallo en otro sitio.

> ⚠️ **El valor llega de dos formas distintas** según por dónde salga: la cadena
> `"1"` cuando está marcada y el booleano `false` cuando no. Por eso se normaliza
> con `sticpa_pl_bool_crm()` y no se compara nunca con `=== true` ni con `== '0'`.

Sirve para limpiar el árbol: en el CRM
hay ~150 grupos y la mayoría son históricos.

La regla de seguridad: **mientras no haya ninguna casilla marcada, no se esconde
nada**. Así se puede crear el campo y marcar los grupos poco a poco sin que
Pasar Lista se quede vacío ni un minuto. Y cuando el filtro actúa, el árbol dice
cuántos grupos quedan fuera.

Ficha completa del campo (etiqueta, tipo, interruptores para apagarlo) en
[`PASAR-LISTA-CAMPOS-CRM.md`](PASAR-LISTA-CAMPOS-CRM.md) §2.

### ✅ La ficha del monitor: seguimiento, datos agrupados, grupos e histórico (28/08/2026)

La pantalla que sustituye a abrir el CRM. **El orden ya no es el del CRM sino el
de la conversación de coordinación**, y el certificado de delitos sexuales ya no
la abre: es una obligación legal, sí, pero es una casilla, y una casilla no es
la persona. Ahora va dentro de «En regla», con las otras siete.

Lo que enseña, en este orden:

1. **Cómo va este curso**, en tres pistas de cuadraditos separadas y **nunca
   promediadas**: sábados (con porcentaje), reuniones de programación (con
   fracción, no porcentaje: con cuatro al año un 75 % suena a nota y es una
   sola falta) y listas del grupo (con quién la pasó).
2. **En regla**: ocho comprobaciones, con la cuenta de lo que falta en la
   cabecera. Un permiso no dado —la cesión de imágenes— sale en gris y no en
   rojo: es una decisión de la persona, no una deuda.
3. **Formación** (solo lo que tiene, con el descuadre de «titulado sin
   archivo»), **trayectoria** y **datos personales**, estos últimos plegados.
4. **Sus grupos**: el que lleva y el suyo (la relación `grupo` COM-LC, que en el
   CRM vive en otra pestaña), con los recuentos calculados **en vivo** del mapa
   de relaciones y con quién los comparte.
5. **Por dónde ha pasado**: curso a curso, con quién estaba en cada uno.

**Coste: cuatro tandas paralelas, y ni una consulta por grupo ni por curso.** El
histórico entero sale de las relaciones **terminadas**, que ya venían en la misma
consulta que las vigentes y se tiraban al filtrar por vigencia. Con la caché
caliente son dos consultas. El tope está escrito en `CosteLlamadasTest`.

### ✅ Un hueco no es una falta (28/08/2026)

`sticpa_pl_attendance()` metía las sesiones **sin marcar** en el denominador. Si
el grupo pasó tres listas de diez, un chaval que vino a las tres salía al 30 %
en su ficha: ese 70 % no eran ausencias suyas, era la lista sin pasar, y el
número quedaba escrito como si lo fueran.

La función se ha retirado. Queda `sticpa_pl_att_track()`, que cuenta sobre lo
**marcado**, cuenta los huecos aparte y los dice en pantalla, y devuelve «sin
datos» en vez de un 0 % cuando no hay nada marcado. Las horas siguen la misma
regla. Lo usan las tres pantallas: ficha del participante, ficha del monitor y
lista de monitores.

### ✅ Avisos de seguimiento en la lista de monitores (28/08/2026)

En la lista, una nota en rojo bajo el nombre **solo cuando algo no va** —tres
seguidas sin venir, o menos del 60 % de asistencia— y nada para quien va bien.
Lo que se busca ahí es *a quién hay que mirar* de los treinta: una lista con
treinta porcentajes es una lista que nadie lee. Umbrales en
`sticpa_pl_seguimiento_umbrales`, conservadores a propósito.

### ✅ Dos parejas de consultas que preguntaban lo mismo (28/08/2026)

Los eventos de la delegación se pedían **dos veces** (el cargador por etapa y el
del evento de reuniones) y las relaciones de quien está conectado también (el
alcance de coordinación y el acompañamiento). El memo de la tanda paralela no
las salvaba: **se consume de un solo uso**, así que dos cargadores con la misma
firma se reparten una respuesta y el segundo llama igual. La forma de no pagar
dos veces es no preguntar dos veces, así que ahora hay un cargador crudo debajo
—`sticpa_pl_events_raw()` y `sticpa_pl_mis_rels()`— y los dos de arriba filtran.

Los topes de `CosteLlamadasTest` bajaron a la vez: el árbol de grupos de 8 a 7 y
marcar de 10 a 9. Un tope que se queda holgado deja de proteger nada.

### ✅ Los avisos llegaban sin persona (28/08/2026, tarde)

De cuatro avisos reales en el CRM, **solo uno tenía la relación** con el chaval,
y hasta ese salía con «Persona del aviso» vacía en la pantalla de edición.

La causa: el aviso se creaba con `set_entry` y se ataba DESPUÉS con
`set_relationship`. Eso escribe la tabla puente por detrás y deja sin rellenar
el campo desde el que el CRM pinta el nombre. Ahora la persona va en el campo
plano **`avi_avisos_contactscontacts_ida` dentro del propio `set_entry`**, que
es el camino que usa la pantalla del CRM, y la relación se manda además por su
lado. Y se **comprueba releyendo**: si el aviso no queda a nombre de nadie, la
pantalla lo dice en vez de felicitar.

Y el id de la sesión iba a `ajmcm_sesion_c`, que es el campo que se PINTA. Va a
**`stic_sessions_id_c`**. La sesión, además, viaja desde la lista en el enlace
de la ficha: un aviso puesto un sábado es un aviso DE ese sábado.

### ✅ La fábrica de asistencias «Unknown - Unknown» (28/08/2026, tarde)

Un centenar de registros basura en el CRM en una noche. Al guardar la lista de
monitores se creaba una asistencia por monitor aunque el monitor **no estuviera
inscrito al evento** — y casi ninguno lo está, así que ese camino era el normal,
no la excepción.

Sin inscripción detrás, una asistencia:

- nace **sin nombre** (el CRM lo compone de la inscripción: «Unknown - Unknown»),
- nace **sin fecha**, así que las consultas por rango no la ven nunca,
- y **no se puede volver a encontrar**, porque lo único que la ata a una persona
  es justo la inscripción que no tiene.

Consecuencia: **cada guardado creaba otra**. Ahora se le crea la inscripción que
le falta —una llamada, y solo la primera vez—, los dos enlaces y la fecha van en
el propio `set_entry` (el CRM compone el nombre AL GUARDAR: llegar tarde con los
enlaces deja «Unknown» para siempre), y **si no se puede atar, no se escribe**.

### ✅ La ficha decía «0 de 0 sesiones marcadas» con las marcas puestas (28/08/2026)

Solete tiene 24 asistencias y **seis marcadas**; la ficha no veía ninguna.
`sticpa_pl_contact_marks()` pedía la sesión de cada asistencia por el enlace
anidado —que esta instancia no devuelve, §3.1— y era la única lectura sin el
respaldo que sí tienen las demás. Ahora cae al camino probado: por rango de
fechas, que son columnas de verdad. Cuesta cero llamadas cuando la pantalla ya
las ha pedido.

### ✅ El 1+N que hacía lento el sábado (28/08/2026)

El respaldo que resuelve a la gente de un grupo llamaba al CRM **una vez por
persona**. Un C1 de doce son doce viajes; en móvil, seis segundos con la
pantalla quieta. Es el «cambiar de fecha va lentísimo».

Ahora el campo plano del contacto viaja en la consulta de las relaciones del
grupo y **los contactos se piden todos juntos** (`sticpa_pl_contacts_bulk()`).
De paso, los dos caminos dan la misma lista: el de antes se dejaba fuera a quien
entra al grupo por el papel `grupo` (los +18 en su grupo de referencia).

Y **la ficha del participante hacía TRECE llamadas en fila sin agrupar ni una**,
mientras la del monitor sí agrupaba — de ahí que «la velocidad de monitores vaya
bien» y la de los niños no. Ahora agrupa igual.

Números en el modo que ocurre de verdad (sin enlaces anidados):

| Pantalla | Antes | Ahora |
|---|---|---|
| Portada | 14 llamadas | **9** |
| Árbol de grupos | 8 | **7** |
| Marcar | 13 | **10** |
| Ficha del participante | 16 llamadas / 13 esperas | **13 / 7** |
| Cambiar de fecha (caché caliente) | — | **4 llamadas** |

### ✅ Guardar eran doce escrituras en fila (28/08/2026)

Las asistencias de un guardado son filas distintas de la misma tabla,
independientes entre sí, y salían una detrás de otra. Ahora las que solo hay que
**actualizar** —el caso normal— van en una tanda. Las que hay que **crear**
siguen en serie: necesitan el id que devuelve el CRM para poder atarlas.

### ✅ La vuelta de diseño (28/08/2026, tarde)

- **Márgenes: NO arreglados, y conviene saber por qué.** El primer intento fue
  bajar el relleno lateral de `.stic-tab-content`… que ya vale CERO: §20.a de
  `custom-style.css` lo pisa entero con `!important`, en una regla global. El
  cambio no movía un píxel y se ha retirado, dejando el aviso escrito donde
  engaña. **El hueco lateral lo mete el tema de WordPress POR FUERA de
  `.stic-container`**, y comérselo pide sangrar con margen negativo — que es lo
  que ya hacen algunos bloques y lo que provocó los 32 px de desbordamiento que
  tapa `overflow-x: clip` (plan 035). Antes de volver a intentarlo hay que
  **medir el relleno real del tema en la página de verdad**; adivinarlo es lo
  que salió mal las dos veces.
- **Jerarquía**: el título de sección tenía 1,2 rem por arriba y 0,55 por abajo.
  Medio rem no se ve, y la ficha del monitor —ocho secciones seguidas de
  tarjetas blancas sobre página casi blanca— se leía como un muro. Ahora el
  hueco de arriba es más del triple. Separar por proximidad, sin una caja más.
- **«Formación» plegada**, con los títulos (MAT, DAT) en la solapa: plegar sin
  perder.
- **Los cuadraditos, por meses y con el mes escrito**, y el último con anillo.
  A 24 sesiones la fila corrida solo decía «hay rojos», no cuándo — y el cuándo
  es el dato.
- **Contacto del monitor**: cada dato en su fila, el correo se copia de un toque
  y el «otro teléfono» dice que es de urgencia en vez de parecer el suyo.
- **Oscuro**: las reglas de los controles nativos estaban escritas para
  `.stic-form` y los formularios de Pasar Lista son `.pl-field`; y los enlaces
  sin clase se quedaban con el azul del tema de WordPress.
- **La familia sale aunque no tenga teléfono**: la sección era la lista de
  teléfonos, así que quien no tenía número no existía — ni para llamarle ni para
  avisar de que faltaba su número.

---

