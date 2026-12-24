<?php
/**
 * ============================================================================
 *  PASAR LISTA POR LA COLA (24/12/2026)
 * ============================================================================
 *
 * Guardar una lista eran decenas de llamadas seguidas a la API del CRM con el
 * monitor mirando la rueda. Ahora la lista se le manda al middleware, que la
 * sube como la de la MCM App: contesta en un par de segundos y, si el CRM
 * tarda, sigue solo. Aquí está lo que la web tiene que recordar mientras tanto
 * («el envío») y cómo se pregunta por él.
 *
 * EL ENVÍO es un transient por persona y lista, solo mientras no se sabe que
 * ha entrado: el `clientId` y lo que se marcó, para pintarlo aunque el CRM aún
 * no lo tenga, o para no perderlo si al final falla. 7 días, lo mismo que el
 * middleware tarda en darse por vencido.
 *
 * Sin middleware (apagado, caído o que dice que no) se guarda por la API como
 * siempre. Ver docs/comunica/MIDDLEWARE.md §«Pasar lista por la cola».
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Qué lista es: 'grupo:<sesión>:<grupo>', 'monitores:<sesión>', 'evento:<evento>:<día>'. */
function sticpa_pl_envio_clave($tipo, $ids)
{
    return $tipo . ':' . implode(':', (array) $ids);
}

/** Cada persona ve solo sus envíos: la persona de la sesión va dentro de la clave. */
function sticpa_pl_envio_transient($clave)
{
    return 'sticpa_pl_envio_' . md5(sticpa_mw_persona() . '|' . $clave);
}

function sticpa_pl_envio_leer($clave)
{
    if (sticpa_mw_persona() === '') {
        return null;
    }
    $envio = get_transient(sticpa_pl_envio_transient($clave));
    return is_array($envio) && !empty($envio['clientId']) ? $envio : null;
}

function sticpa_pl_envio_apuntar($clave, $envio)
{
    set_transient(sticpa_pl_envio_transient($clave), $envio, WEEK_IN_SECONDS);
}

function sticpa_pl_envio_borrar($clave)
{
    delete_transient(sticpa_pl_envio_transient($clave));
}

/**
 * Lo que el middleware ha podido escribir, fuera de la caché: el estado de la
 * delegación y, del evento, sus inscripciones (las crea él; con las de antes
 * no se reconocería la asistencia, y por la API se crearían dos veces) y sus
 * sesiones (la del día de un evento).
 */
function sticpa_pl_envio_refrescar($objSCP, $eventId)
{
    sticpa_pl_flush($objSCP, 'state');
    if ((string) $eventId !== '') {
        delete_transient(sticpa_pl_cache_key('regs', $objSCP, (string) $eventId));
        delete_transient(sticpa_pl_cache_key('sessions', $objSCP, (string) $eventId));
    }
}

/**
 * Manda la lista por la cola.
 *
 * @param array $apunte lo que hay que recordar si queda en cola: eventId,
 *                      marks, notes, counts y, en eventos, sessionId.
 * @return string 'hecho' (está en el CRM), 'cola' (subiendo) o 'api' (guárdala
 *                por la API: apagado, fuera de alcance, el último envío falló o
 *                no ha marcado a alguien que aquí sí está).
 */
function sticpa_pl_envio_mandar($objSCP, $clave, $operacion, $params, $datos, $apunte)
{
    $antes = sticpa_pl_envio_leer($clave);
    if ($antes !== null && $antes['estado'] === 'fallo') {
        return 'api';   // ya falló por ahí: esta vez, el camino de siempre
    }
    $res = sticpa_mw_guardar($objSCP, $operacion, $params, $datos);
    if ($res['estado'] === 'api') {
        return 'api';
    }
    sticpa_pl_envio_refrescar($objSCP, $apunte['eventId']);
    if ($res['estado'] === 'cola') {
        sticpa_pl_envio_apuntar($clave, $apunte + array('clientId' => $res['clientId'], 'estado' => 'cola'));
        return 'cola';
    }
    if (!empty($res['omitidos'])) {
        return 'api';   // a quien el middleware no marca, lo marca la API
    }
    sticpa_pl_envio_borrar($clave);
    return 'hecho';
}

/**
 * Cómo va el envío de una lista, preguntándoselo al middleware: null si no hay
 * ninguno; si no, el apunte con `estado` 'hecho' (y ya se olvida), 'cola' o
 * 'fallo'.
 */
function sticpa_pl_envio_resolver($objSCP, $clave)
{
    $envio = sticpa_pl_envio_leer($clave);
    if ($envio === null || $envio['estado'] === 'fallo') {
        return $envio;
    }
    $como = sticpa_mw_guardado($envio['clientId']);
    if ($como['estado'] === 'cola' || $como['estado'] === 'sin_respuesta') {
        return $envio;
    }
    sticpa_pl_envio_refrescar($objSCP, $envio['eventId']);
    if ($como['estado'] === 'hecho' && empty($como['omitidos'])) {
        sticpa_pl_envio_borrar($clave);
        $envio['estado'] = 'hecho';
        return $envio;
    }
    // Rechazada, perdida o a medias: se conserva lo marcado y el siguiente Guardar va por la API.
    $envio['estado'] = 'fallo';
    sticpa_pl_envio_apuntar($clave, $envio);
    return $envio;
}

/** Lo mandado, encima de lo que aún tiene el CRM: con la forma de `sticpa_pl_session_attendances()`. */
function sticpa_pl_envio_encima($attendances, $envio)
{
    $notes = isset($envio['notes']) ? (array) $envio['notes'] : array();
    foreach ((array) $envio['marks'] as $cid => $status) {
        $attendances[$cid]['status'] = $status;
        $attendances[$cid]['description'] = isset($notes[$cid]) ? $notes[$cid] : '';
    }
    return $attendances;
}

/** «Guardado · 12 vinieron, 1 falta», lo de la lista de monitores. */
function sticpa_pl_mon_saved_summary($counts)
{
    $yes = isset($counts['yes']) ? (int) $counts['yes'] : 0;
    $no = isset($counts['no']) ? (int) $counts['no'] : 0;
    return sprintf(
        /* translators: 1: «12 vinieron», 2: «1 falta» */
        __('Guardado · %1$s, %2$s', 'sticpa'),
        /* translators: %d: cuántos vinieron */
        sprintf(_n('%d vino', '%d vinieron', $yes, 'sticpa'), $yes),
        /* translators: %d: cuántas faltas */
        sprintf(_n('%d falta', '%d faltas', $no, 'sticpa'), $no)
    );
}

/** El resultado de un guardado hecho por el middleware, con la forma de `sticpa_pl_save()`. */
function sticpa_pl_envio_saved($counts, $marks)
{
    return array('saved' => count($marks), 'failed' => 0, 'errors' => array(), 'lista_id' => '', 'counts' => $counts);
}

/** «vinieron» y «ausencias» de unas marcas. */
function sticpa_pl_envio_counts($marks)
{
    $states = sticpa_pl_states();
    $counts = array('yes' => 0, 'no' => 0);
    foreach ((array) $marks as $key) {
        if (isset($states[$key])) {
            $counts[$states[$key]['counts'] ? 'yes' : 'no']++;
        }
    }
    return $counts;
}

/** «Lista guardada · …» con las palabras de cada pantalla. */
function sticpa_pl_envio_texto($clave, $counts, $omitida = false)
{
    if (strpos((string) $clave, 'evento:') === 0) {
        return sticpa_pl_ev_saved_summary($counts);
    }
    if (strpos((string) $clave, 'monitores:') === 0) {
        return sticpa_pl_mon_saved_summary($counts);
    }
    return sticpa_pl_saved_summary($counts, $omitida);
}

/** Los atributos de la raíz mientras un envío está en el aire: el JS pregunta por él. */
function sticpa_pl_envio_attrs($clave)
{
    return ' data-pl-envio="' . esc_url(admin_url('admin-post.php?action=stic_pl_envio&clave=' . rawurlencode($clave))) . '"'
        . ' data-msg-envio-slow="' . esc_attr__('Sigue subiendo. Puedes salir: se guarda sola.', 'sticpa') . '"';
}

/**
 * «¿Ya está?», lo que pregunta la pantalla que enseña «Subiendo». Solo contesta
 * por los envíos de quien pregunta (la persona va en la clave del transient).
 */
add_action('admin_post_stic_pl_envio', 'sticpa_pl_envio_endpoint');
add_action('admin_post_nopriv_stic_pl_envio', 'sticpa_pl_envio_endpoint');
function sticpa_pl_envio_endpoint()
{
    if (empty($_SESSION['scp_user_id'])) {
        status_header(403);
        exit;
    }
    nocache_headers();
    $clave = isset($_REQUEST['clave']) ? (string) wp_unslash($_REQUEST['clave']) : '';
    if (!preg_match('/^(grupo|evento|monitores)(:[A-Za-z0-9-]{1,36}){1,2}$/', $clave)) {
        status_header(400);
        exit;
    }
    wp_send_json_success(sticpa_pl_envio_estado(SugarRestApiCall::getObjSCP(), $clave));
}

/** La respuesta del endpoint: `estado` y la línea que hay que enseñar. */
function sticpa_pl_envio_estado($objSCP, $clave)
{
    $envio = sticpa_pl_envio_resolver($objSCP, $clave);
    if ($envio === null) {
        // Ya se había recogido (otra pestaña, o al recargar): no hay nada pendiente.
        return array('estado' => 'hecho', 'texto' => __('Lista guardada', 'sticpa'));
    }
    if ($envio['estado'] === 'hecho') {
        return array('estado' => 'hecho', 'texto' => sticpa_pl_envio_texto($clave, $envio['counts'], !empty($envio['omitida'])));
    }
    if ($envio['estado'] === 'fallo') {
        return array('estado' => 'fallo', 'texto' => __('No se ha guardado. Tus marcas siguen aquí: vuelve a guardar.', 'sticpa'));
    }
    return array('estado' => 'cola', 'texto' => '');
}
