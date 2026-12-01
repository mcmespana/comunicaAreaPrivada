/**
 * TAREA · Dejar la caché del área privada calentita
 * ---------------------------------------------------------------------------
 * Va LA ÚLTIMA a propósito: cuando corre, el Guardián ya ha escrito los
 * recuentos y los monitores en los grupos, así que lo que se cachea es el estado
 * bueno y no el de antes de la pasada.
 *
 * ── Qué hace ──────────────────────────────────────────────────────────────
 * Una petición firmada al área privada
 * (`POST /wp-json/comunica/v1/pasar-lista/calentar`) diciendo qué delegaciones
 * calentar. El trabajo lo hace WordPress, que es quien tiene la caché: desde
 * aquí no se puede escribir en sus transients. Ver
 * `inc/stic-pasar-lista-warm.php`.
 *
 * ── Por qué no se calienta desde aquí con los datos que ya tenemos ─────────
 * Porque la caché del área privada no guarda "los grupos": guarda el resultado
 * de SUS cargadores, con su forma, su clave (que lleva delegación, curso y un
 * número de generación) y su TTL. Reproducir todo eso desde Node sería
 * mantener el mismo formato en dos idiomas, y el día que cambie uno se rompe en
 * silencio. Lo que se manda es la ORDEN; los datos los vuelve a pedir quien
 * sabe guardarlos. Sí, eso repite las llamadas al CRM — a las dos de la mañana,
 * que es cuando salen gratis.
 *
 * ── Si no está configurado ────────────────────────────────────────────────
 * Sin `AREA_PRIVADA_URL` y `AREA_PRIVADA_CALENTAR_SECRET` la tarea se salta y lo
 * DICE. No es un fallo: es opcional. Lo que sería un fallo es callárselo y que
 * alguien crea que la caché se está calentando cada noche.
 */

import { createHmac } from 'node:crypto';
import { delegacionesDe } from '../logica.mjs';

export const clave = 'calentar-cache';
export const titulo = 'Caché del área privada';

const RUTA = '/wp-json/comunica/v1/pasar-lista/calentar';

export async function ejecutar(ctx) {
  const { log, secoDePrueba } = ctx;

  const base = (process.env.AREA_PRIVADA_URL ?? '').trim().replace(/\/+$/, '');
  const secreto = (process.env.AREA_PRIVADA_CALENTAR_SECRET ?? '').trim();
  if (!base || !secreto) {
    return {
      resumen: 'sin configurar, no se ha calentado nada',
      detalles: [
        'Falta ' + (!base ? 'AREA_PRIVADA_URL' : 'AREA_PRIVADA_CALENTAR_SECRET')
        + ' en los secretos del repo. El área privada necesita además'
        + ' STICPA_PL_WARM_SECRET en wp-config.php con el MISMO valor.',
      ],
      problemas: [],
    };
  }

  // Las delegaciones salen de los grupos, que ya están cacheados para toda la
  // pasada: esta tarea no cuesta ni una llamada más al CRM.
  const delegaciones = delegacionesDe(await ctx.grupos());
  if (delegaciones.length === 0) {
    return { resumen: 'ningún grupo tiene delegación asignada', detalles: [], problemas: [] };
  }

  if (secoDePrueba) {
    return {
      resumen: `en seco: se habrían calentado ${delegaciones.length}`,
      detalles: [`delegaciones: ${delegaciones.length}`],
      problemas: [],
    };
  }

  // UNA PETICIÓN POR DELEGACIÓN (01/12/2026). Antes iban todas en una: cada una hace varias llamadas al CRM y la petición
  // pasaba de los 45 s, se cortaba y se REINTENTABA (el servidor seguía trabajando cada vez). Así falló todas las noches
  // del 2 al 9/10/2026 y el Guardián se apagó. Ahora cada delegación tiene su margen, sin reintentos, y una que no llega a
  // tiempo es un aviso, no un fallo: la caché es opcional y la pantalla sabe pedir sus datos sola.
  const detalles = [];
  const problemas = [];
  let ok = 0;
  for (const delegacion of delegaciones) {
    let resp;
    try {
      resp = await pedirUna(base, secreto, delegacion);
    } catch (err) {
      problemas.push(`la delegación ${corto(delegacion)} no se pudo calentar: ${err?.name === 'TimeoutError' ? `más de ${TIEMPO_POR_DELEGACION_MS / 1000} s` : err?.message ?? err}`);
      continue;
    }
    const texto = await resp.text();
    if (!resp.ok) {
      // El 501 es "no lo has configurado en WordPress" y el 403, la firma: eso no es de una delegación, es de todas.
      if (resp.status === 501) {
        throw new Error(
          'El área privada no tiene el calentador configurado: falta STICPA_PL_WARM_SECRET'
          + ' en wp-config.php (con el mismo valor que AREA_PRIVADA_CALENTAR_SECRET).',
        );
      }
      if (resp.status === 403) throw new Error(`El área privada rechaza la firma o la hora: ${texto.slice(0, 200)}`);
      problemas.push(`la delegación ${corto(delegacion)} no se pudo calentar: HTTP ${resp.status}`);
      continue;
    }
    let datos;
    try {
      datos = JSON.parse(texto);
    } catch {
      problemas.push(`la delegación ${corto(delegacion)}: respuesta no interpretable`);
      continue;
    }
    for (const d of datos?.delegaciones ?? []) {
      if (d.error) {
        problemas.push(`la delegación ${corto(d.delegacion)} no se pudo calentar: ${d.error}`);
        continue;
      }
      ok += 1;
      detalles.push(
        `${corto(d.delegacion)}: ${d.grupos ?? 0} grupos, ${d.relaciones ?? 0} relaciones, `
        + `${d.eventos ?? 0} eventos, ${d.sesiones ?? 0} sesiones, `
        + `${d.inscripciones ?? 0} inscripciones (${d.ms ?? '?'} ms)`,
      );
    }
  }
  log(`   ${ok}/${delegaciones.length} delegaciones calentadas`);

  return {
    resumen: ok === 1 ? '1 delegación calentada' : `${ok} delegaciones calentadas`,
    etiquetaDetalles: 'delegaciones calentadas',
    detalles,
    problemas,
  };
}

/** Margen de UNA delegación. Sin reintentos: si se corta, el servidor sigue trabajando y reintentar solo duplica la carga. */
export const TIEMPO_POR_DELEGACION_MS = 120_000;

async function pedirUna(base, secreto, delegacion) {
  // El cuerpo se firma TAL CUAL se manda: se serializa una vez y se usa la misma cadena para firmar y enviar.
  const cuerpo = JSON.stringify({ ts: Math.floor(Date.now() / 1000), delegaciones: [delegacion] });
  const firma = createHmac('sha256', secreto).update(cuerpo).digest('hex');
  return fetch(`${base}${RUTA}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Comunica-Firma': `sha256=${firma}` },
    body: cuerpo,
    signal: AbortSignal.timeout(TIEMPO_POR_DELEGACION_MS),
  });
}

/** Un id de 36 caracteres en un informe no aporta nada: con el principio basta. */
function corto(id) {
  const s = String(id ?? '');
  return s.length > 8 ? `${s.slice(0, 8)}…` : s;
}
