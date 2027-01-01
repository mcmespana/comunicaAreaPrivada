/**
 * Tests del Guardián. Sin red: solo la lógica y el informe.
 *   node --test .github/scripts/guardian/
 *
 * Lo que se prueba es lo que puede hacer daño en silencio: contar mal, escribir
 * cuando no hace falta, ejecutarse a la hora que no toca, o no cantar un fallo.
 */

import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
  estaVigente, clasificarRelaciones,
  formatearMonitores, camposQueCambian, revisarDatos,
  diaEnMadrid, modoDeLaNoche, ventanaDesde, gruposTocados, CAMPO_GRUPO_EN_RELACION,
  delegacionesDe, yaAvisados, avisadosSiguientes,
} from './logica.mjs';
import { aMarkdown, aTexto, hayFallos, mereceAviso, titular, estadoDe } from './informe.mjs';
import { CAMPOS } from './tareas/recuentos-grupos.mjs';
import * as revisionDatos from './tareas/revision-datos.mjs';
import * as calentarCache from './tareas/calentar-cache.mjs';

// ─────────────────────────────────────────────────────────────────────────────
// Suave o completo
// ─────────────────────────────────────────────────────────────────────────────

test('el día se cuenta en Madrid, no en UTC (verano cambia de día)', () => {
  // ESTE es el fallo que se evita: en verano la 1:30 del VIERNES de Madrid son
  // las 23:30 del JUEVES en UTC. Con el día del runner, la pasada completa del
  // viernes caería en jueves media parte del año.
  assert.equal(diaEnMadrid(new Date('2026-08-20T23:30:00Z')), 5); // jueves en UTC, viernes aquí
  assert.equal(diaEnMadrid(new Date('2026-08-21T23:30:00Z')), 6); // viernes en UTC, sábado aquí
  assert.equal(diaEnMadrid(new Date('2026-08-22T23:30:00Z')), 0); // sábado en UTC, domingo aquí
  // En invierno no hay salto de día, y tiene que salir lo mismo.
  assert.equal(diaEnMadrid(new Date('2026-01-16T00:30:00Z')), 5);
  assert.equal(diaEnMadrid(new Date('2026-01-17T00:30:00Z')), 6);
});

test('completo el viernes y el sábado, suave el resto — en las dos estaciones', () => {
  // Verano, con el salto de día de UTC.
  assert.equal(modoDeLaNoche(new Date('2026-08-20T23:30:00Z')), 'full'); // viernes
  assert.equal(modoDeLaNoche(new Date('2026-08-21T23:30:00Z')), 'full'); // sábado
  assert.equal(modoDeLaNoche(new Date('2026-08-22T23:30:00Z')), 'soft'); // domingo
  // Invierno.
  assert.equal(modoDeLaNoche(new Date('2026-01-16T00:30:00Z')), 'full'); // viernes
  assert.equal(modoDeLaNoche(new Date('2026-01-17T00:30:00Z')), 'full'); // sábado
  assert.equal(modoDeLaNoche(new Date('2026-01-18T00:30:00Z')), 'soft'); // domingo
});

test('la ventana del suave mira varios días atrás, no 24 horas', () => {
  // Con 3 días, una noche que falle no abre un agujero: la siguiente pasada
  // vuelve a cubrir ese día.
  assert.equal(ventanaDesde(new Date('2026-08-24T01:30:00Z'), 3), '2026-08-21');
  assert.equal(ventanaDesde(new Date('2026-08-24T01:30:00Z'), 1), '2026-08-23');
  // Cero o negativo no puede dejar la ventana vacía: se fuerza a un día.
  assert.equal(ventanaDesde(new Date('2026-08-24T01:30:00Z'), 0), '2026-08-23');
});

test('de las relaciones tocadas salen ids de grupo, y las sin grupo se cuentan aparte', () => {
  // Una relación de acompañamiento NO lleva grupo, y eso es correcto: no puede
  // contar como problema ni colarse como un id vacío.
  const rels = [
    { [CAMPO_GRUPO_EN_RELACION]: 'g1' },
    { [CAMPO_GRUPO_EN_RELACION]: 'g2' },
    { [CAMPO_GRUPO_EN_RELACION]: 'g1' },   // el mismo grupo dos veces: una
    { [CAMPO_GRUPO_EN_RELACION]: '' },     // sin grupo
    {},                                     // el campo no viene
  ];
  const { ids, sinGrupo } = gruposTocados(rels);
  assert.deepEqual([...ids].sort(), ['g1', 'g2']);
  assert.equal(sinGrupo, 2);
  // Y sin nada, no revienta.
  assert.deepEqual(gruposTocados(undefined).ids.size, 0);
});

// Ya no hay tests de la guarda de la hora porque ya no hay guarda: un solo cron,
// nada que descartar, y un retraso solo hace que la pasada sea más tarde esa
// misma noche. Lo que SÍ se sigue probando es el día (justo arriba), que es lo
// único de la fecha que decide algo.

// ─────────────────────────────────────────────────────────────────────────────
// Vigencia y recuento
// ─────────────────────────────────────────────────────────────────────────────

const HOY = new Date('2026-08-23T02:00:00Z');

test('una relación sin fecha de fin sigue vigente', () => {
  assert.equal(estaVigente({ end_date: '' }, HOY), true);
  assert.equal(estaVigente({}, HOY), true);
});

test('una relación acabada el curso pasado no cuenta', () => {
  assert.equal(estaVigente({ end_date: '2025-06-30' }, HOY), false);
});

test('la relación que acaba hoy todavía cuenta', () => {
  // Acaba "el 23", así que el 23 la persona sigue en el grupo.
  assert.equal(estaVigente({ end_date: '2026-08-23' }, HOY), true);
});

test('una relación borrada no cuenta', () => {
  assert.equal(estaVigente({ deleted: '1', end_date: '' }, HOY), false);
});

test('una fecha ilegible no descarta a nadie', () => {
  // Ante la duda, la persona cuenta: es peor perder a alguien de la lista que
  // contar uno de más.
  assert.equal(estaVigente({ end_date: 'vete a saber' }, HOY), true);
});

test('separa participantes de monitores y coge los nombres', () => {
  const rels = [
    { relationship_type: 'participante_mic_com', end_date: '2026-08-31', stic_contacts_relationships_contactscontacts_ida: 'c1', stic_contacts_relationships_contacts_name: 'Solete Valverde' },
    { relationship_type: 'participante_mic_com', end_date: '', stic_contacts_relationships_contactscontacts_ida: 'c2', stic_contacts_relationships_contacts_name: 'Sol Mesado' },
    { relationship_type: 'monitor', end_date: '2026-08-31', stic_contacts_relationships_contactscontacts_ida: 'm1', stic_contacts_relationships_contacts_name: 'David Soler Balado' },
    // De otro curso: fuera.
    { relationship_type: 'participante_mic_com', end_date: '2024-06-30', stic_contacts_relationships_contactscontacts_ida: 'c9', stic_contacts_relationships_contacts_name: 'Del Curso Pasado' },
    // Un tipo que no nos interesa: fuera.
    { relationship_type: 'familiar_menor', end_date: '', stic_contacts_relationships_contactscontacts_ida: 'f1', stic_contacts_relationships_contacts_name: 'Una Madre' },
  ];
  const r = clasificarRelaciones(rels, HOY);
  assert.equal(r.nParticipantes, 2);
  assert.equal(r.nMonitores, 1);
  assert.deepEqual(r.nombresMonitores, ['David Soler Balado']);
});

test('`grupo` (el papel de los +18 en su grupo de referencia) cuenta como participante', () => {
  const rels = [
    { relationship_type: 'grupo', end_date: '', stic_contacts_relationships_contactscontacts_ida: 'a1', stic_contacts_relationships_contacts_name: 'Adulto Uno' },
    { relationship_type: 'participante_mic_com', end_date: '', stic_contacts_relationships_contactscontacts_ida: 'c1', stic_contacts_relationships_contacts_name: 'Sol Mesado' },
  ];
  assert.equal(clasificarRelaciones(rels, HOY).nParticipantes, 2);
});

test('la misma persona con dos relaciones vigentes cuenta UNA vez', () => {
  // Pasa cuando alguien rehace una relación a mano sin cerrar la anterior. Sin
  // esto un grupo de 11 saldría de 12.
  const rels = [
    { relationship_type: 'participante_mic_com', end_date: '', stic_contacts_relationships_contactscontacts_ida: 'c1', stic_contacts_relationships_contacts_name: 'Solete' },
    { relationship_type: 'participante_mic_com', end_date: '2026-08-31', stic_contacts_relationships_contactscontacts_ida: 'c1', stic_contacts_relationships_contacts_name: 'Solete' },
  ];
  assert.equal(clasificarRelaciones(rels, HOY).nParticipantes, 1);
});

test('sin id de contacto, el nombre evita el duplicado', () => {
  const rels = [
    { relationship_type: 'monitor', end_date: '', stic_contacts_relationships_contacts_name: 'Marta' },
    { relationship_type: 'monitor', end_date: '', stic_contacts_relationships_contacts_name: 'marta' },
  ];
  assert.equal(clasificarRelaciones(rels, HOY).nMonitores, 1);
});

test('un grupo sin nadie da cero y no revienta', () => {
  const r = clasificarRelaciones([], HOY);
  assert.deepEqual(r, { nParticipantes: 0, nMonitores: 0, nombresMonitores: [] });
  assert.deepEqual(clasificarRelaciones(undefined, HOY).nParticipantes, 0);
});

// ─────────────────────────────────────────────────────────────────────────────
// Los nombres de los monitores
// ─────────────────────────────────────────────────────────────────────────────

test('solo el nombre de pila, ordenado y sin repetir', () => {
  assert.equal(
    formatearMonitores(['David Soler Balado', 'Mercedes Ramos', 'Antonio Gil']),
    'Antonio, David, Mercedes',
  );
});

test('sin monitores, cadena vacía', () => {
  assert.equal(formatearMonitores([]), '');
  assert.equal(formatearMonitores(undefined), '');
});

test('el orden no depende de cómo los devuelva el CRM', () => {
  // Importa de verdad: si el valor cambia de orden, `camposQueCambian` lo ve
  // como un cambio y reescribiría el grupo cada noche.
  const a = formatearMonitores(['Ana Pérez', 'Bruno Díaz']);
  const b = formatearMonitores(['Bruno Díaz', 'Ana Pérez']);
  assert.equal(a, b);
});

test('si no cabe en el campo, se recorta por nombres enteros y se dice cuántos faltan', () => {
  const muchos = Array.from({ length: 60 }, (_, i) => `Nombrelargo${i} Apellido`);
  const salida = formatearMonitores(muchos, { maxLargo: 60 });
  assert.ok(salida.length <= 60, `se ha pasado de 60: ${salida.length}`);
  assert.match(salida, /\+\d+$/);
  assert.ok(!salida.includes('Nombrelargo1,,'));
});

// ─────────────────────────────────────────────────────────────────────────────
// Escribir solo lo que cambia
// ─────────────────────────────────────────────────────────────────────────────

const SELLO = '2026-08-23 01:30:00';

test('si nada ha cambiado, no se escribe NADA (ni el sello)', () => {
  const grupo = {
    [CAMPOS.nParticipantes]: '11',
    [CAMPOS.nMonitores]: '2',
    [CAMPOS.monitores]: 'David, Mercedes',
    [CAMPOS.recuentoAl]: '2026-08-20 01:30:00',
  };
  const cambios = camposQueCambian(grupo, { nParticipantes: 11, nMonitores: 2, monitores: 'David, Mercedes' },
    { sello: SELLO, campos: CAMPOS });
  assert.deepEqual(cambios, {});
});

test('si cambia el recuento, se escribe el recuento Y el sello', () => {
  const grupo = { [CAMPOS.nParticipantes]: '11', [CAMPOS.nMonitores]: '2', [CAMPOS.monitores]: 'David, Mercedes' };
  const cambios = camposQueCambian(grupo, { nParticipantes: 12, nMonitores: 2, monitores: 'David, Mercedes' },
    { sello: SELLO, campos: CAMPOS });
  assert.deepEqual(cambios, { [CAMPOS.nParticipantes]: 12, [CAMPOS.recuentoAl]: SELLO });
});

test('un grupo nuevo se rellena entero', () => {
  const cambios = camposQueCambian({}, { nParticipantes: 0, nMonitores: 0, monitores: '' },
    { sello: SELLO, campos: CAMPOS });
  // Con el grupo vacío, un 0 sí es un cambio respecto a "no hay nada puesto".
  assert.equal(cambios[CAMPOS.nParticipantes], 0);
  assert.equal(cambios[CAMPOS.recuentoAl], SELLO);
});

test('el CRM devuelve textos y nosotros números: eso NO es un cambio', () => {
  // Si esto falla, el guardián reescribe los 105 grupos cada noche.
  const grupo = { [CAMPOS.nParticipantes]: '11', [CAMPOS.nMonitores]: '0', [CAMPOS.monitores]: '' };
  const cambios = camposQueCambian(grupo, { nParticipantes: 11, nMonitores: 0, monitores: '' },
    { sello: SELLO, campos: CAMPOS });
  assert.deepEqual(cambios, {});
});

// ─────────────────────────────────────────────────────────────────────────────
// Revisión de datos
// ─────────────────────────────────────────────────────────────────────────────

test('avisa de grupos con chavales y sin monitor, y de los vacíos', () => {
  const grupos = [{ id: 'g1', code: 'C1' }, { id: 'g2', code: 'C2' }, { id: 'g3', name: 'Sin código' }];
  const recuentos = new Map([
    ['g1', { nParticipantes: 9, nMonitores: 0 }],
    ['g2', { nParticipantes: 0, nMonitores: 0 }],
    ['g3', { nParticipantes: 4, nMonitores: 1 }],
  ]);
  const r = revisarDatos(grupos, recuentos);
  assert.deepEqual(r.sinMonitor, ['C1']);
  assert.deepEqual(r.sinNadie, ['C2']);
  assert.deepEqual(r.sinCodigo, ['Sin código']);
});

test('en modo suave se revisa TODO: los no recalculados, con su número guardado', () => {
  // El suave solo recalcula g1. Si de g2 y g3 no se opinara, el informe diría
  // "nada que revisar" habiendo mirado uno de tres — peor que no revisar.
  const grupos = [
    { id: 'g1', code: 'C1' },
    { id: 'g2', code: 'C2', [CAMPOS.nParticipantes]: '7', [CAMPOS.nMonitores]: '0' },
    { id: 'g3', code: 'C3', [CAMPOS.nParticipantes]: '0', [CAMPOS.nMonitores]: '0' },
  ];
  const recuentos = new Map([['g1', { nParticipantes: 5, nMonitores: 2 }]]);

  const r = revisarDatos(grupos, recuentos, CAMPOS);
  assert.deepEqual(r.sinMonitor, ['C2']);   // del número guardado
  assert.deepEqual(r.sinNadie, ['C3']);     // del número guardado
});

test('de un grupo sin recuento fresco NI guardado no se opina', () => {
  // Inventarse un cero avisaría de un grupo vacío que a lo mejor está lleno. Un
  // hueco se entiende; un aviso falso hace que se dejen de leer los avisos.
  const grupos = [{ id: 'g1', code: 'C1' }, { id: 'g2', code: 'C2', [CAMPOS.nParticipantes]: '' }];
  const r = revisarDatos(grupos, new Map(), CAMPOS);
  assert.deepEqual(r.sinMonitor, []);
  assert.deepEqual(r.sinNadie, []);
  // Pero lo que SÍ se ve en el propio grupo se sigue revisando.
  assert.deepEqual(r.sinCodigo, []);
});

// ─────────────────────────────────────────────────────────────────────────────
// El informe: que CANTE
// ─────────────────────────────────────────────────────────────────────────────

const CTX = { cuando: '23 ago 2026, 1:30', llamadas: 120, duracionSeg: 42, secoDePrueba: false, avisosCrm: [] };

test('un fallo se ve en el titular, en la tabla y en el detalle', () => {
  const resultados = [
    { clave: 'a', titulo: 'Tarea A', resumen: '10 revisados', detalles: [], problemas: [] },
    { clave: 'b', titulo: 'Tarea B', error: { mensaje: 'Faltan campos en ajmcm_GRUPOS', pila: 'en algún sitio' } },
  ];
  assert.equal(hayFallos(resultados), true);
  assert.equal(titular(resultados), '1 tarea ha fallado');

  const md = aMarkdown({ resultados, contexto: CTX });
  assert.match(md, /❌/);
  assert.match(md, /Faltan campos en ajmcm_GRUPOS/);
  assert.match(md, /Tarea B/);
});

test('sin fallos ni avisos, no se manda correo', () => {
  const resultados = [{ clave: 'a', titulo: 'A', resumen: 'nada', detalles: [], problemas: [] }];
  assert.equal(mereceAviso(resultados), false);
  assert.equal(hayFallos(resultados), false);
  assert.equal(titular(resultados), 'todo bien · sin cambios');
});

test('un aviso sin fallo también merece correo, pero el job no sale rojo', () => {
  const resultados = [{ clave: 'a', titulo: 'A', resumen: 'ojo', problemas: ['3 grupos sin monitor'] }];
  assert.equal(mereceAviso(resultados), true);
  assert.equal(hayFallos(resultados), false);
  assert.equal(estadoDe(resultados[0]), 'aviso');
});

test('una barra en el texto no parte la tabla del resumen', () => {
  const resultados = [{ clave: 'a', titulo: 'A', resumen: 'esto | aquello', detalles: [], problemas: [] }];
  const md = aMarkdown({ resultados, contexto: CTX });
  assert.match(md, /esto \\\| aquello/);
});

test('la prueba en seco se dice en el informe', () => {
  const resultados = [{ clave: 'a', titulo: 'A', resumen: 'x', detalles: ['uno'], problemas: [] }];
  const md = aMarkdown({ resultados, contexto: { ...CTX, secoDePrueba: true } });
  assert.match(md, /prueba en seco/);
});

test('el texto del correo lleva el enlace a la ejecución', () => {
  const resultados = [{ clave: 'a', titulo: 'A', error: { mensaje: 'roto' } }];
  const txt = aTexto({ resultados, contexto: { ...CTX, enlaceEjecucion: 'https://github.com/x/y/actions/runs/1' } });
  assert.match(txt, /actions\/runs\/1/);
  assert.match(txt, /roto/);
});

// ─────────────────────────────────────────────────────────────────────────────
// Calentar la caché del área privada
// ─────────────────────────────────────────────────────────────────────────────

test('las delegaciones salen de los grupos, sin repetir y ordenadas', () => {
  const grupos = [
    { id: 'g1', assigned_user_id: 'cas' },
    { id: 'g2', assigned_user_id: 'cas' },
    { id: 'g3', assigned_user_id: 'ali' },
  ];
  assert.deepEqual(delegacionesDe(grupos), ['ali', 'cas']);
});

test('un grupo sin delegación no inventa una delegación vacía', () => {
  // Pasa de verdad: un grupo creado a mano en el CRM sin asignar. Si colara
  // como '' el área privada calentaría una caché de nadie.
  const grupos = [{ id: 'g1', assigned_user_id: '' }, { id: 'g2' }, { id: 'g3', assigned_user_id: '  cas  ' }];
  assert.deepEqual(delegacionesDe(grupos), ['cas']);
});

test('sin grupos no hay delegaciones y no revienta', () => {
  assert.deepEqual(delegacionesDe([]), []);
  assert.deepEqual(delegacionesDe(null), []);
});

test('sin configurar, calentar-cache lo dice en vez de fallar', async () => {
  const previo = { url: process.env.AREA_PRIVADA_URL, sec: process.env.AREA_PRIVADA_CALENTAR_SECRET };
  delete process.env.AREA_PRIVADA_URL;
  delete process.env.AREA_PRIVADA_CALENTAR_SECRET;
  try {
    const r = await calentarCache.ejecutar({ log: () => {}, secoDePrueba: false, grupos: async () => [] });
    assert.match(r.resumen, /sin configurar/);
    assert.deepEqual(r.problemas, []);
    assert.match(r.detalles.join(' '), /AREA_PRIVADA_URL/);
  } finally {
    if (previo.url !== undefined) process.env.AREA_PRIVADA_URL = previo.url;
    if (previo.sec !== undefined) process.env.AREA_PRIVADA_CALENTAR_SECRET = previo.sec;
  }
});

test('en seco no se llama al área privada', async () => {
  process.env.AREA_PRIVADA_URL = 'https://ejemplo.test';
  process.env.AREA_PRIVADA_CALENTAR_SECRET = 'secreto';
  try {
    const r = await calentarCache.ejecutar({
      log: () => {},
      secoDePrueba: true,
      // Si intentara llamar, `fetch` a ejemplo.test fallaría y el test se caería.
      grupos: async () => [{ id: 'g1', assigned_user_id: 'cas' }],
    });
    assert.match(r.resumen, /en seco/);
  } finally {
    delete process.env.AREA_PRIVADA_URL;
    delete process.env.AREA_PRIVADA_CALENTAR_SECRET;
  }
});

// ─────────────────────────────────────────────────────────────────────────────
// Entorno personal: la familia al derecho
// ─────────────────────────────────────────────────────────────────────────────

import { planEntorno, ENTORNO_A, ENTORNO_B } from './logica.mjs';

const rel = (id, a, b, tipo = 'mother', firma = '0', fecha = '2026-10-20') =>
  ({ id, relationship_type: tipo, authorized_signer: firma, date_entered: fecha, [ENTORNO_A]: a, [ENTORNO_B]: b });
const gente = new Map([
  ['nino', { birthdate: '2016-03-01', nombre: 'Aday C' }],
  ['madre', { birthdate: '1984-05-10', nombre: 'Deyanira A' }],
  ['padre', { birthdate: '1982-01-01', nombre: 'David C' }],
  ['hermana', { birthdate: '2014-01-01', nombre: 'H' }],
]);
const ops = (lista, op) => lista.filter((o) => o.op === op).map((o) => o.id);

test('entorno: la madre en A y el crío en B se gira, con firmante y nombre bueno', () => {
  const r = rel('r1', 'madre', 'nino');
  const plan = planEntorno([r], [r], gente);
  assert.deepEqual(ops(plan, 'girar'), ['r1']);
  assert.equal(plan[0].campos[ENTORNO_A], 'nino');
  assert.equal(plan[0].campos[ENTORNO_B], 'madre');
  assert.equal(plan[0].campos.authorized_signer, 1);
  assert.equal(plan[0].campos.name, 'Deyanira A - Madre - Aday C');
});

test('entorno: al revés y con la buena ya hecha (aunque sea vieja), se borra', () => {
  const buena = rel('buena', 'nino', 'madre', 'mother', '1', '2025-08-31');
  const mala = rel('mala', 'madre', 'nino');
  assert.deepEqual(ops(planEntorno([buena, mala], [mala], gente), 'borrar'), ['mala']);
});

test('entorno: dos al revés iguales, una se gira y la otra se borra', () => {
  const a = rel('a', 'padre', 'nino', 'father', '0', '2026-10-20 10:00');
  const b = rel('b', 'padre', 'nino', 'father', '0', '2026-10-20 10:01');
  const plan = planEntorno([a, b], [b, a], gente);
  assert.deepEqual(ops(plan, 'girar'), ['a']);
  assert.deepEqual(ops(plan, 'borrar'), ['b']);
});

test('entorno: una buena sin firmante se marca, y con firmante no se toca', () => {
  const sin = rel('sin', 'nino', 'madre');
  const con = rel('con', 'nino', 'padre', 'father', '1');
  assert.deepEqual(planEntorno([sin, con], [sin, con], gente), [{ op: 'firmante', id: 'sin' }]);
});

test('entorno: sin fechas, consigo mismo o entre hermanos no se toca: se avisa', () => {
  const sinFecha = rel('x', 'madre', 'desconocido');
  const yo = rel('yo', 'nino', 'nino');
  const hermanos = rel('h', 'hermana', 'nino');
  const plan = planEntorno([sinFecha, yo, hermanos], [sinFecha, yo, hermanos], gente);
  assert.deepEqual(ops(plan, 'dudosa'), ['x', 'yo', 'h']);
  assert.equal(plan.length, 3);
});

test('entorno: lo que no es de tutor ni se mira', () => {
  const r = rel('s', 'hermana', 'nino', 'sister');
  assert.deepEqual(planEntorno([r], [r], gente), []);
});

// ─────────────────────────────────────────────────────────────────────────────
// Los grupos sin monitor se avisan UNA vez
// ─────────────────────────────────────────────────────────────────────────────

/** Una noche entera: la revisión con esos grupos sin monitor y lo que queda apuntado. */
async function noche(anterior, sinMonitor, { avisoOk = true } = {}) {
  const grupos = sinMonitor.map((id) => ({ id, code: id.toUpperCase(), [CAMPOS.nParticipantes]: '5', [CAMPOS.nMonitores]: '0' }));
  const r = await revisionDatos.ejecutar({
    log() {}, grupos: async () => grupos, compartido: () => undefined, yaAvisados: (c) => yaAvisados(anterior, c),
  });
  const resultados = [{ clave: revisionDatos.clave, ...r }];
  return { r, informe: { avisados: avisadosSiguientes(anterior, resultados, { avisoOk }) }, avisa: mereceAviso(resultados) };
}

test('un grupo sin monitor se avisa la primera noche y no las siguientes; uno nuevo, sí', async () => {
  const una = await noche(null, ['g1']);
  assert.equal(una.avisa, true);
  const dos = await noche(una.informe, ['g1']);
  assert.equal(dos.avisa, false);
  assert.match(dos.r.detalles.join(), /ya avisado otra noche: G1/);
  const tres = await noche(dos.informe, ['g1', 'g2']);
  assert.match(tres.r.problemas.join(), /^1 grupo .*: G2$/);
  // g1 se arregla y vuelve a quedarse sin monitor: otra vez es noticia.
  const cuatro = await noche(tres.informe, ['g2']);
  assert.equal((await noche(cuatro.informe, ['g1', 'g2'])).avisa, true);
});

test('si el correo no salió, la noche siguiente se vuelve a avisar', async () => {
  const una = await noche(null, ['g1'], { avisoOk: false });
  assert.equal((await noche(una.informe, ['g1'])).avisa, true);
});

test('con un informe de antes de este cambio, los que ya salían cada noche no se repiten', async () => {
  const una = await noche({ resultados: [] }, ['g1']);
  assert.equal(una.avisa, false);
  assert.deepEqual(una.informe.avisados, { 'revision-datos': ['g1'] });
});

test('una pasada sin la revisión arrastra lo avisado', () => {
  const antes = { avisados: { 'revision-datos': ['g1'] } };
  assert.deepEqual(avisadosSiguientes(antes, [{ clave: 'otra' }], { avisoOk: true }), antes.avisados);
  // Y si el informe anterior era de los viejos, sigue sin saberse: no se inventa una lista vacía.
  assert.equal(avisadosSiguientes({ resultados: [] }, [{ clave: 'otra' }], { avisoOk: true }), undefined);
});

test('tutor sin fecha de nacimiento: con un menor en su sitio y firmante, no se avisa', () => {
  const rel = (firmante) => [{ id: 'r', relationship_type: 'mother', authorized_signer: firmante, [ENTORNO_A]: 'x', [ENTORNO_B]: 'y' }];
  const plan = (firmante, fechaA, fechaB = '') => planEntorno(rel(firmante), rel(firmante),
    new Map([['x', { birthdate: fechaA }], ['y', { birthdate: fechaB }]]), { hoy: new Date('2027-01-01T08:00:00Z') }).map((o) => o.op);
  assert.deepEqual(plan('1', '2012-06-02'), []);
  // Sin firmante, con un adulto en el lado del crío (puede estar al revés) o sin la fecha del crío: se sigue avisando.
  assert.deepEqual(plan('0', '2012-06-02'), ['dudosa']);
  assert.deepEqual(plan('1', '1980-06-02'), ['dudosa']);
  assert.deepEqual(plan('1', '', '2012-06-02'), ['dudosa']);
});
