/**
 * La lógica del Guardián, SIN red.
 * ---------------------------------------------------------------------------
 * Todo lo que se puede decidir con datos ya traídos vive aquí, en funciones
 * puras. Es lo que permite que `guardian.test.mjs` pruebe las reglas de verdad
 * —la vigencia, el recuento, el diff, qué modo toca— sin tocar el CRM.
 *
 * Si añades una tarea nueva: la parte que piensa, aquí; la que llama al CRM, en
 * su fichero de `tareas/`.
 *
 * NO hay guarda de la hora, y es a propósito. Antes el workflow lanzaba dos
 * crons (uno por horario) y aquí se descartaba el que no cayera cerca de la
 * 1:30. Con un solo cron no hay nada que descartar, y una guarda de la hora solo
 * puede hacer daño: si el cron llega tarde —y los de Actions llegan tarde—
 * significa no pasar esa noche. Lo único que se mira de la fecha es el DÍA, para
 * saber si toca pasada suave o completa.
 */

// ─────────────────────────────────────────────────────────────────────────────
// Los dos modos: suave y completo
// ─────────────────────────────────────────────────────────────────────────────

/**
 * `full`  — recalcula TODOS los grupos. Una llamada por grupo, y es el único
 *           modo que se entera de una relación **borrada**: el API excluye los
 *           borrados de cualquier consulta, así que si una relación desaparece
 *           no hay forma de saber a qué grupo pertenecía. Solo recontando el
 *           grupo entero sale el número bueno.
 * `soft`   — recalcula solo los grupos con alguna relación tocada hace poco.
 *           Dos o tres llamadas en vez de cien. Rápido, pero ciego a los
 *           borrados (ver arriba) y a una vigencia que caduca sola: un
 *           `end_date` que llega no modifica el registro.
 *
 * Por eso el suave NO puede ir solo: el completo del viernes y del sábado es la
 * red que recoge lo que el suave no puede ver.
 */
export const MODOS = ['soft', 'full'];

/** Los días (0 = domingo) en los que toca pasada completa: viernes y sábado. */
export const DIAS_COMPLETOS = [5, 6];

const DIA_A_NUMERO = { Sun: 0, Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6 };

/**
 * Día de la semana en Madrid (0 = domingo).
 *
 * Se mira la zona de aquí y no la del runner por lo mismo que la hora: a la 1:30
 * de un viernes de verano, en UTC son las 23:30 del JUEVES. Con el día del
 * runner, la pasada completa del viernes caería en jueves media parte del año.
 */
export function diaEnMadrid(fecha = new Date()) {
  const corto = new Intl.DateTimeFormat('en-US', {
    timeZone: 'Europe/Madrid',
    weekday: 'short',
  }).format(fecha);
  return DIA_A_NUMERO[corto] ?? -1;
}

/** Qué modo toca esta noche: completo el viernes y el sábado, suave el resto. */
export function modoDeLaNoche(fecha = new Date()) {
  return DIAS_COMPLETOS.includes(diaEnMadrid(fecha)) ? 'full' : 'soft';
}

/**
 * Desde qué día mira el modo suave, en `YYYY-MM-DD`.
 *
 * La ventana es de varios días y no de 24 horas a propósito: así una noche que
 * falle (o que se retrase) no abre un agujero — la siguiente pasada vuelve a
 * cubrir ese día. Se usa día entero y no hora exacta porque el filtro con fecha
 * suelta es el que está comprobado contra el CRM, y porque redondear hacia atrás
 * solo ensancha la ventana, que es el lado seguro de equivocarse.
 */
export function ventanaDesde(hoy = new Date(), dias = 3) {
  const atras = new Date(hoy.getTime() - Math.max(1, dias) * 86_400_000);
  return atras.toISOString().slice(0, 10);
}

/**
 * El campo de la relación que lleva el **id** del grupo.
 *
 * Comprobado contra el CRM (24/08): en una consulta al módulo viene relleno con
 * el id de verdad, no con el nombre. Eso es lo que hace viable el modo suave —
 * el atajo que `PASAR-LISTA-RECUENTOS.md` §2 descarta era emparejar por NOMBRE,
 * que sí se rompe con dos grupos que se llaman igual.
 */
export const CAMPO_GRUPO_EN_RELACION = 'ajmcm_grupos_stic_contacts_relationshipsajmcm_grupos_ida';

/**
 * De un montón de relaciones, los ids de los grupos que hay que recalcular.
 *
 * Las relaciones sin grupo se cuentan aparte y no son un problema: el
 * acompañamiento de monitores es una relación sin grupo por diseño.
 */
export function gruposTocados(relaciones, campo = CAMPO_GRUPO_EN_RELACION) {
  const ids = new Set();
  let sinGrupo = 0;

  for (const rel of relaciones ?? []) {
    const id = String(rel?.[campo] ?? '').trim();
    if (id === '') {
      sinGrupo += 1;
      continue;
    }
    ids.add(id);
  }

  return { ids, sinGrupo };
}

// ─────────────────────────────────────────────────────────────────────────────
// Relaciones persona ↔ grupo
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Los `relationship_type` que nos interesan, con el papel que juegan.
 *
 * `grupo` es el papel de los +18 en su grupo de referencia: no llevan
 * "participante_mic_com" pero cuentan igual como participantes del grupo.
 * MISMO mapa que `sticpa_pl_rel_types()` en PHP — si un rol cambia, cambia
 * en los dos sitios o el número del área privada y el del Guardián dejan de
 * cuadrar.
 */
export const PAPELES = {
  participante_mic_com: 'participante',
  grupo: 'participante',
  monitor: 'monitor',
};

/**
 * ¿Sigue vigente esta relación?
 *
 * MISMA regla que `sticpa_pl_group_people()` en PHP: solo cuenta `end_date`, y
 * una relación sin fecha de fin se considera vigente. Es a propósito que sea la
 * misma y no "la correcta según yo": si el guardián contase con otra regla, el
 * número del árbol no cuadraría con la lista de marcado y nadie sabría cuál de
 * los dos mirar.
 */
export function estaVigente(rel, hoy = new Date()) {
  if (String(rel?.deleted ?? '0') === '1') return false;
  const fin = String(rel?.end_date ?? '').trim();
  if (fin === '') return true;
  const ts = Date.parse(`${fin}T23:59:59`);
  if (Number.isNaN(ts)) return true;   // fecha ilegible: no se descarta a nadie
  return ts >= hoy.getTime();
}

/** El nombre de la persona de una relación, tal como lo trae el CRM. */
export function nombreDe(rel) {
  return String(rel?.stic_contacts_relationships_contacts_name ?? '').trim();
}

/**
 * Reparte las relaciones de un grupo en participantes y monitores vigentes.
 *
 * Se cuentan PERSONAS y no relaciones: si alguien tiene dos relaciones vigentes
 * con el mismo grupo (pasa cuando se rehace una a mano), contarla dos veces
 * daría un grupo de 12 donde hay 11.
 */
export function clasificarRelaciones(relaciones, hoy = new Date()) {
  const participantes = new Map();
  const monitores = new Map();

  for (const rel of relaciones ?? []) {
    const papel = PAPELES[String(rel?.relationship_type ?? '')];
    if (!papel) continue;
    if (!estaVigente(rel, hoy)) continue;

    const nombre = nombreDe(rel);
    // Si no hay id de contacto, el nombre hace de clave: es lo único que queda
    // para no contar a la misma persona dos veces.
    const clave = String(rel?.stic_contacts_relationships_contactscontacts_ida ?? '').trim()
      || `nombre:${nombre.toLowerCase()}`;

    (papel === 'monitor' ? monitores : participantes).set(clave, nombre);
  }

  return {
    nParticipantes: participantes.size,
    nMonitores: monitores.size,
    nombresMonitores: [...monitores.values()].filter(Boolean),
  };
}

/**
 * Los nombres de los monitores para el campo de texto del grupo.
 *
 * Solo el nombre de pila: en una fila de móvil «David Soler Balado, Mercedes
 * Ramos Pérez» no cabe, y quien lee la pantalla ya sabe quién es «David». Se
 * ordenan para que el valor no cambie —y no se reescriba el registro— solo
 * porque el CRM haya devuelto las relaciones en otro orden.
 *
 * El separador es la coma, SIN «y» final: el «Juan, Antonio y María» lo monta la
 * pantalla, que sabe en qué idioma está y cuánto sitio tiene. Guardar la frase
 * ya montada es meter una decisión de presentación en la base de datos.
 */
export function formatearMonitores(nombres, { maxLargo = 255 } = {}) {
  const pilas = [...new Set(
    (nombres ?? [])
      .map((n) => String(n).trim().split(/\s+/)[0] ?? '')
      .filter(Boolean),
  )].sort((a, b) => a.localeCompare(b, 'es'));

  if (!pilas.length) return '';

  let texto = pilas.join(', ');
  if (texto.length <= maxLargo) return texto;

  // No cabe: se recorta por nombres enteros y se dice cuántos faltan, en vez de
  // cortar a media palabra.
  const salida = [];
  for (const p of pilas) {
    const restantes = pilas.length - salida.length - 1;
    const sufijo = restantes > 0 ? ` +${restantes}` : '';
    const prueba = [...salida, p].join(', ') + sufijo;
    if (prueba.length > maxLargo) break;
    salida.push(p);
  }
  if (!salida.length) return pilas[0].slice(0, maxLargo);
  const faltan = pilas.length - salida.length;
  return salida.join(', ') + (faltan > 0 ? ` +${faltan}` : '');
}

// ─────────────────────────────────────────────────────────────────────────────
// Escribir solo lo que cambia
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Qué campos hay que escribir de verdad.
 *
 * Escribir los 105 grupos cada noche llenaría el registro de auditoría del CRM
 * de cambios que no son cambios, y luego no se puede ver quién tocó un grupo de
 * verdad. Así que se compara con lo que ya hay y se devuelve solo la diferencia.
 *
 * `ajmcm_recuento_al_c` (el sello de cuándo se calculó) se añade SOLO si algún
 * otro campo cambia. Si se pusiera siempre, cada noche habría 105 escrituras y
 * volveríamos justo al problema que esto evita.
 */
export function camposQueCambian(grupo, calculado, { sello, campos }) {
  const cambios = {};

  const iguales = (a, b) => String(a ?? '').trim() === String(b ?? '').trim();
  const pares = [
    [campos.nParticipantes, calculado.nParticipantes],
    [campos.nMonitores, calculado.nMonitores],
    [campos.monitores, calculado.monitores],
  ];

  for (const [campo, valor] of pares) {
    if (!iguales(grupo[campo], valor)) cambios[campo] = valor;
  }

  if (Object.keys(cambios).length > 0 && sello) cambios[campos.recuentoAl] = sello;
  return cambios;
}

// ─────────────────────────────────────────────────────────────────────────────
// Revisión de datos
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Problemas de datos que merece la pena cantar cada noche.
 *
 * `recuentos` es lo ya calculado por la tarea de recuentos, así que esto no
 * cuesta ni una llamada más.
 *
 * En modo suave solo se ha recalculado un puñado de grupos, así que para los
 * demás se usa **el número que ya está escrito en el grupo** (que lo dejó la
 * última pasada). Así el suave revisa los 105 igual que el completo, en vez de
 * callarse sobre 102 de ellos — que sería peor que no revisar: un informe que
 * dice "nada que revisar" cuando en realidad no ha mirado.
 *
 * Si no hay ni recuento fresco ni número guardado, de ese grupo **no se opina**.
 * Un hueco se entiende; inventarse un cero y avisar de un grupo vacío que no lo
 * está, no.
 */
export function revisarDatos(grupos, recuentos, campos = null) {
  const sinCodigo = [];
  const sinMonitor = [];
  const idsSinMonitor = [];
  const sinNadie = [];

  for (const g of grupos ?? []) {
    const etiqueta = String(g.code ?? '').trim() || String(g.name ?? '').trim() || g.id;
    if (String(g.code ?? '').trim() === '') sinCodigo.push(etiqueta);

    const fresco = recuentos?.get(g.id);
    const nParticipantes = fresco ? fresco.nParticipantes : numeroGuardado(g, campos?.nParticipantes);
    const nMonitores = fresco ? fresco.nMonitores : numeroGuardado(g, campos?.nMonitores);
    if (nParticipantes === null || nMonitores === null) continue;

    if (nMonitores === 0 && nParticipantes > 0) {
      sinMonitor.push(etiqueta);
      idsSinMonitor.push(g.id);
    }
    if (nMonitores === 0 && nParticipantes === 0) sinNadie.push(etiqueta);
  }

  return { sinCodigo, sinMonitor, idsSinMonitor, sinNadie };
}

/**
 * Lo que ya se avisó otras noches y no hay que repetir (31/12/2026, decisión del
 * propietario: que una delegación no haya puesto monitor a un grupo se dice UNA vez).
 *
 * Sale del informe de la pasada anterior (`avisados`: clave de tarea → ids). Hay
 * tres casos: sin informe no se sabe nada y se avisa de todo; un informe de antes
 * de que existiera esto (`null`) significa que llevaba saliendo cada noche, así que
 * la tarea lo da todo por dicho; y lo normal, los ids.
 */
export function yaAvisados(informeAnterior, clave) {
  if (!informeAnterior) return new Set();
  if (!informeAnterior.avisados) return null;
  return new Set(informeAnterior.avisados[clave] ?? []);
}

/**
 * Lo que se guarda para la noche siguiente. Solo cuenta como avisado si el aviso
 * salió de verdad (`avisoOk`) y no era una prueba en seco. Una pasada que no
 * incluye la tarea arrastra lo que había.
 */
export function avisadosSiguientes(informeAnterior, resultados, { avisoOk }) {
  if (!avisoOk) return informeAnterior ? informeAnterior.avisados : {};
  const siguiente = { ...(informeAnterior?.avisados ?? {}) };
  let nuevos = false;
  for (const r of resultados) {
    if (r.avisados) { siguiente[r.clave] = r.avisados; nuevos = true; }
  }
  return nuevos || !informeAnterior ? siguiente : informeAnterior.avisados;
}

/** Un entero guardado en el grupo, o `null` si no hay nada que leer. */
function numeroGuardado(grupo, campo) {
  if (!campo) return null;
  const bruto = String(grupo?.[campo] ?? '').trim();
  if (bruto === '') return null;
  const n = Number(bruto);
  return Number.isFinite(n) ? n : null;
}

/**
 * Las delegaciones que salen de una lista de grupos, sin repetir y ordenadas.
 *
 * De cada grupo cuelga su delegación en `assigned_user_id`: es de donde el CRM
 * saca el grupo de seguridad, así que es también la clave por la que el área
 * privada cachea. Se ordenan para que dos pasadas con los mismos datos manden
 * exactamente la misma petición (y el informe se lea igual).
 */
export function delegacionesDe(grupos) {
  const vistas = new Set();
  for (const g of grupos ?? []) {
    const id = String(g?.assigned_user_id ?? '').trim();
    if (id !== '') vistas.add(id);
  }
  return [...vistas].sort();
}

// ─────────────────────────────────────────────────────────────────────────────
// Entorno personal: la familia al derecho (21/10/2026)
// ─────────────────────────────────────────────────────────────────────────────
//
// Al guardar una inscripción, el CRM ata al tutor con el crío por su cuenta y
// desde el 25/09/2026 lo hace AL REVÉS: el tutor en `contacts` (A) y el crío en
// `contacts_1` (B), o sea «el crío es el padre del tutor», y sin
// `authorized_signer`, así que el módulo Firmas no encuentra quién firma por el
// menor. comunicaFormularios lo endereza justo después del alta, pero si la
// familia cierra la página se queda así: esta es la red de la noche.

export const ENTORNO_A = 'stic_personal_environment_contactscontacts_ida';
export const ENTORNO_B = 'stic_personal_environment_contacts_1contacts_ida';
export const TIPOS_TUTOR = ['mother', 'father', 'legal'];
export const ETIQUETA_TUTOR = { mother: 'Madre', father: 'Padre', legal: 'Tutor/a legal' };

/** Años (aprox.) que B le saca a A. `null` si falta alguna fecha. */
function anosDeDiferencia(nacA, nacB) {
  const a = Date.parse(String(nacA ?? '').slice(0, 10));
  const b = Date.parse(String(nacB ?? '').slice(0, 10));
  if (Number.isNaN(a) || Number.isNaN(b)) return null;
  return (a - b) / (365.25 * 86_400_000);
}

const esUno = (v) => v === true || String(v ?? '') === '1';

/**
 * Qué hacer con las relaciones de padre, madre o tutor/a de `revisar`.
 *
 * Quién es el crío lo dice la EDAD, no el nombre (el CRM compone el nombre igual
 * en las buenas y en las malas): en una relación de tutor, la persona de B tiene
 * que sacarle al menos `margen` años a la de A. Sin las dos fechas no se toca.
 *
 * `todos` son TODAS las relaciones (para saber si la buena ya existe, aunque sea
 * vieja); `personas` es `Map(id → { birthdate, nombre })`.
 *
 * Devuelve operaciones: `girar` (con los campos a escribir), `borrar` (repite
 * una buena), `firmante` (buena sin la casilla) y `dudosa` (no se toca, se avisa).
 */
export function planEntorno(todos, revisar, personas, { margen = 10, hoy = new Date() } = {}) {
  const tutor = (r) => TIPOS_TUTOR.includes(r?.relationship_type);
  const pares = new Set();
  const clave = (a, b) => `${a}>${b}`;

  // Las buenas que ya hay: crío en A, tutor en B, y el tutor el mayor.
  for (const r of todos ?? []) {
    const a = r?.[ENTORNO_A], b = r?.[ENTORNO_B];
    if (!tutor(r) || !a || !b || a === b) continue;
    const d = anosDeDiferencia(personas.get(a)?.birthdate, personas.get(b)?.birthdate);
    if (d === null || d >= margen) pares.add(clave(a, b));
  }

  const ops = [];
  const orden = [...(revisar ?? [])].sort((x, y) =>
    String(x.date_entered ?? '').localeCompare(String(y.date_entered ?? '')));
  for (const r of orden) {
    if (!tutor(r)) continue;
    const a = r[ENTORNO_A], b = r[ENTORNO_B];
    if (!a || !b) { ops.push({ op: 'dudosa', id: r.id, motivo: 'le falta un lado' }); continue; }
    if (a === b) { ops.push({ op: 'dudosa', id: r.id, motivo: 'la persona atada consigo misma' }); continue; }

    const d = anosDeDiferencia(personas.get(a)?.birthdate, personas.get(b)?.birthdate);
    // Muchos tutores no tienen fecha de nacimiento. Si en A hay un menor y el
    // firmante ya está marcado, está al derecho: un menor no es tutor de nadie.
    // No se escribe nada con esto; solo se deja de avisar.
    const edadA = anosDeDiferencia(hoy.toISOString(), personas.get(a)?.birthdate);
    if (d === null && edadA !== null && edadA < 18 && esUno(r.authorized_signer)
      && !personas.get(b)?.birthdate) continue;
    if (d === null || Math.abs(d) < margen) {
      ops.push({ op: 'dudosa', id: r.id, motivo: d === null ? 'sin las dos fechas de nacimiento' : 'edades que no dicen quién es el crío' });
      continue;
    }
    if (d >= margen) {
      // Al derecho. Solo le puede faltar la casilla.
      if (!esUno(r.authorized_signer)) ops.push({ op: 'firmante', id: r.id });
      continue;
    }
    // Al revés: A es el mayor. ¿Ya existe la buena (crío b, tutor a)?
    if (pares.has(clave(b, a))) {
      ops.push({ op: 'borrar', id: r.id });
      continue;
    }
    pares.add(clave(b, a));
    const nombreTutor = personas.get(a)?.nombre ?? '';
    const nombreCrio = personas.get(b)?.nombre ?? '';
    const campos = { [ENTORNO_A]: b, [ENTORNO_B]: a, authorized_signer: 1 };
    if (nombreTutor && nombreCrio) {
      campos.name = `${nombreTutor} - ${ETIQUETA_TUTOR[r.relationship_type]} - ${nombreCrio}`;
    }
    ops.push({ op: 'girar', id: r.id, campos });
  }
  return ops;
}
