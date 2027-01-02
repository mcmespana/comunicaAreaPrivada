<?php
/**
 * PAGAR TU INSCRIPCIÓN CON EL DNI: `/pagar-inscripcion/?e=<evento>` (02/01/2027).
 * ----------------------------------------------------------------------------
 * Un enlace igual para todo el mundo, que se puede poner en el correo o en la
 * página de un evento. Se escribe el DNI de quien está apuntado y salen sus
 * pagos: lo pagado, lo que queda y el botón del que toca (un plazo cada vez,
 * inc/stic-pay-card.php).
 *
 * EL ENLACE PERSONAL (`&c=<id de la persona>`) es el de los correos: abre sus
 * pagos sin escribir nada. Lleva el id de su ficha y NO el DNI, que se quedaría
 * en historiales y registros. En las plantillas del CRM se escribe
 * `c=$contact_id`; si no se rellena, sale la pantalla de siempre. Quien reciba
 * el correo reenviado ve lo mismo que quien sabe el DNI: nombre e inicial,
 * importes y el botón de pagar.
 *
 * SIN PASAR POR EL CORREO, decisión del propietario (02/01/2027): «la gente no
 * quiere pagar cosas de otra gente». Lo que se cuida a cambio:
 *   · De la persona solo sale el nombre y la inicial del apellido.
 *   · El formulario de tarjeta del CRM lleva nombre, correo y documento de quien
 *     paga. Aquí NO van en la página: se lo manda el servidor y al navegador solo
 *     le llega el salto al banco (sticpa_pago_pasarela()).
 *   · Un tope de intentos por IP, que gastan más los DNI que no están.
 *   · El enlace que se queda en la barra (`ver=`) caduca en un día.
 *
 * Si el CRM contesta algo que no es el salto al banco, el enlace de pago de
 * siempre (inc/stic-externos-pago.php) va al correo de la inscripción.
 *
 * Solo se cobra lo que el CRM tiene pendiente: sin compromiso de pago no se
 * inventa un importe con el precio del evento, que no es el de un niño.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('STICPA_PAGO_PATH')) {
    define('STICPA_PAGO_PATH', '/pagar-inscripcion');
}

function sticpa_pago_url($eventId)
{
    return home_url(STICPA_PAGO_PATH . '/') . '?e=' . rawurlencode((string) $eventId);
}

/** El evento, esté o no abierto a gente de fuera, listo para cobrar por aquí. */
function sticpa_pago_event($objSCP, $eventId, $today)
{
    $event = $objSCP ? sticpa_ext_event($objSCP, $eventId, $today, false) : null;
    return $event ? array('pago_url' => sticpa_pago_url($event['id']), 'solo_compromiso' => true) + $event : null;
}

/** Cómo se llama la actividad, sin la etapa de delante («LC | »). */
function sticpa_pago_titulo(array $event)
{
    $nombre = html_entity_decode((string) $event['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = function_exists('mcm_cuerpo_titulo') ? mcm_cuerpo_titulo($nombre) : array('titulo' => '');
    return $t['titulo'] !== '' ? $t['titulo'] : $nombre;
}

/** ¿Hay algo que pagar con tarjeta en lo que dice sticpa_ext_pay_context()? */
function sticpa_pago_hay($ctx)
{
    return $ctx && $ctx['estado'] === 'pendiente' && is_email($ctx['aviso']);
}

/* ---- Los plazos y la lista de espera los pone Comunica Tools ---- */

/**
 * Cuánto es como mucho cada plazo de un evento que se paga a plazos, o 0. Aquí
 * nunca se ofrece más que eso de golpe. Tiene que decir lo mismo que los
 * ajustes del evento en Comunica Tools, que es quien parte el pago.
 */
function sticpa_pago_por_plazo($eventId)
{
    $todos = (array) apply_filters('sticpa_pago_por_plazo', array(
        '0000072f-d839-f2ac-0cc9-6b34e1ffd4b4' => 100, // Camino 2027, jóvenes
        '00000c78-f748-7c25-a121-6b34e17819fc' => 100, // Camino 2027, laicos y familias
    ));
    return (float) ($todos[strtolower((string) $eventId)] ?? 0);
}

/**
 * ¿Falta que Comunica Tools mire esta inscripción? Un solo pago con todo el
 * importe en un evento a plazos es una recién hecha: aún no se ha partido ni se
 * sabe si va a la lista de espera. Hasta entonces no se cobra nada.
 */
function sticpa_pago_sin_partir(array $event, $ctx)
{
    $max = sticpa_pago_por_plazo($event['id'] ?? '');
    return $max > 0 && $ctx && $ctx['estado'] === 'pendiente' && empty($ctx['plazo']) && (float) $ctx['importe'] > $max;
}

/** Le dice a Comunica Tools que hay algo nuevo, sin ningún dato. Lo mismo que hace el formulario del CRM; como mucho, una vez por minuto. */
function sticpa_pago_avisa_tools()
{
    if (get_transient('sticpa_pago_aviso')) {
        return;
    }
    set_transient('sticpa_pago_aviso', 1, MINUTE_IN_SECONDS);
    wp_remote_post('https://comunicatools.movimientoconsolacion.com/api/events/auto-ping', array('timeout' => 5, 'blocking' => false));
}

/** «Estamos preparando tus plazos»: se vuelve a mirar sola y, si tarda, no deja a nadie esperando. */
function sticpa_pago_preparando_html(array $q)
{
    $intento = max(0, (int) ($q['intento'] ?? 0));
    $hecha = !empty($q['recien']) ? '<b>Tu inscripción ya está guardada.</b> ' : '';
    if ($intento >= 20) {
        return '<p class="helper-text">' . $hecha . 'Preparar los pagos está tardando más de lo normal. Vuelve dentro de un rato a esta misma página, con tu DNI, y podrás pagar el primero.</p>';
    }
    return '<p class="helper-text" role="status">' . $hecha . 'Estamos preparando tus pagos. Tarda menos de un minuto y esta página se actualiza sola.</p>'
        . '<script>setTimeout(function(){var u=new URL(location.href);u.searchParams.set("intento","' . ($intento + 1) . '");location.replace(u)},6000)</script>';
}

/** Recién apuntado y el CRM aún no lo enseña: se vuelve a mandar el mismo documento, unas pocas veces. */
function sticpa_pago_buscando_html(array $event, $doc, $intento)
{
    return '<p class="helper-text" role="status">Estamos guardando tu inscripción. Tarda unos segundos y esta página se actualiza sola.</p>'
        . '<form method="post" id="ext-busca" action="' . esc_url(sticpa_pago_url($event['id']) . '&recien=1') . '">'
        . '<input type="hidden" name="doc" value="' . esc_attr($doc) . '"><input type="hidden" name="intento" value="' . ((int) $intento + 1) . '">'
        . '<noscript><button type="submit" class="primary-button full-width">Seguir</button></noscript></form>'
        . '<script>setTimeout(function(){document.getElementById("ext-busca").submit()},5000)</script>';
}

/* ---- Quién puede mirar y cuántas veces ---- */

/** ¿Le quedan intentos a esta conexión? Un DNI que no está gasta tres; lo demás, uno. */
function sticpa_pago_puede()
{
    $k = sticpa_ext_ip_key();
    return $k === '' || (int) get_transient($k . '_pago') < (int) apply_filters('sticpa_pago_ip_max', 30);
}

function sticpa_pago_gasta($puntos)
{
    $k = sticpa_ext_ip_key();
    if ($k !== '') {
        set_transient($k . '_pago', (int) get_transient($k . '_pago') + $puntos, HOUR_IN_SECONDS);
    }
}

function sticpa_pago_ver_sign($eventId, $regId, $caduca)
{
    // `ver|` y no `pagar|`: con este testigo no se abre la pantalla que lleva los datos de quien paga.
    return substr(hash_hmac('sha256', 'ver|' . strtolower($eventId) . '|' . strtolower($regId) . '|' . $caduca, sticpa_form_secret()), 0, 24);
}

/** La página con los pagos de una inscripción, durante un día. */
function sticpa_pago_ver_url($eventId, $regId, $ahora = null)
{
    $caduca = ($ahora === null ? time() : $ahora) + DAY_IN_SECONDS;
    return add_query_arg('ver', strtolower($regId) . '.' . $caduca . '.' . sticpa_pago_ver_sign($eventId, $regId, $caduca), sticpa_pago_url($eventId));
}

/** La inscripción de un `ver` bien firmado y sin caducar, o ''. */
function sticpa_pago_ver_reg($eventId, $token, $ahora = null)
{
    if (!preg_match('/^([0-9a-f\-]{36})\.(\d{10})\.([0-9a-f]{24})$/', (string) $token, $m)
        || (int) $m[2] < ($ahora === null ? time() : $ahora)) {
        return '';
    }
    return hash_equals(sticpa_pago_ver_sign($eventId, $m[1], $m[2]), $m[3]) ? $m[1] : '';
}

/** La inscripción de ese documento en el evento, o ''. Con dos fichas de la misma persona, la que tiene algo que pagar. */
function sticpa_pago_busca($objSCP, array $event, $doc)
{
    $doc = sticpa_dni_normalize($doc);
    $primera = '';
    foreach ($doc === '' ? array() : (array) sticpa_ext_find($objSCP, $doc) as $persona) {
        foreach (sticpa_ext_registrations($objSCP, $persona['id'], $event['id']) as $regId) {
            $ctx = sticpa_ext_pay_context($objSCP, $event, $regId);
            if ($ctx && $ctx['estado'] === 'pendiente') {
                return $regId;
            }
            $primera = $primera !== '' ? $primera : $regId;
        }
    }
    return $primera;
}

/* ---- Lo que se enseña ---- */

/** La inscripción de la persona del enlace personal en el evento, por la API. La que tiene algo que pagar, o ''. */
function sticpa_pago_de_persona($objSCP, array $event, $contactId)
{
    $primera = '';
    foreach ($objSCP ? sticpa_ext_registrations($objSCP, $contactId, $event['id']) : array() as $regId) {
        $ctx = sticpa_ext_pay_context($objSCP, $event, $regId);
        if ($ctx && $ctx['estado'] === 'pendiente') {
            return $regId;
        }
        $primera = $primera !== '' ? $primera : $regId;
    }
    return $primera;
}

/** «Ana R.»: para saber que es quien se busca, sin decir más. */
function sticpa_pago_nombre($objSCP, $regId)
{
    $filas = $objSCP->getRelatedElementsForLoggedUser(array(
        'module_name' => 'stic_Registrations', 'module_id' => $regId, 'link_field_name' => 'stic_registrations_contacts',
        'related_fields' => array('id', 'first_name', 'last_name'), 'related_module_link_name_to_fields_array' => array(),
        'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 1,
    ));
    $n = is_array($filas) && $filas ? (reset($filas)->name_value_list ?? null) : null;
    $limpio = function ($f) use ($n) {
        return trim(html_entity_decode((string) ($n->$f->value ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    };
    $inicial = mb_strtoupper(mb_substr($limpio('last_name'), 0, 1, 'UTF-8'), 'UTF-8');
    return trim($limpio('first_name') . ($inicial !== '' ? ' ' . $inicial . '.' : ''));
}

/**
 * Los pagos de una inscripción: primero lo pagado y luego lo que queda, por
 * fecha. Las mismas reglas que sticpa_registration_payment_state(), que es
 * quien dice cuál toca: de un compromiso ya cerrado solo cuenta lo cobrado.
 *
 * @return array de array(id, compromiso, estado: pagado|pendiente|domiciliado, importe, fecha).
 */
function sticpa_pago_lista($objSCP, $regId)
{
    $lista = array();
    foreach ((array) sticpa_registration_commitments($objSCP, $regId, array('id', 'amount', 'payment_method', 'end_date')) as $pc) {
        $pcId = (string) ($pc->id ?? ($pc->name_value_list->id->value ?? ''));
        if ($pcId === '') {
            continue;
        }
        $cerrado = trim((string) ($pc->name_value_list->end_date->value ?? '')) !== '';
        $pagos = sticpa_commitment_payments($objSCP, $pcId);
        $recobrados = sticpa_pay_replaced_ids($pagos);
        foreach ($pagos as $row) {
            $n = $row->name_value_list ?? null;
            $id = (string) ($row->id ?? ($n->id->value ?? ''));
            $status = (string) ($n->status->value ?? '');
            $estado = $status === 'paid' ? 'pagado' : ($status === 'not_remitted' ? 'domiciliado'
                : (sticpa_pay_is_payable($status, (string) ($n->payment_method->value ?? '')) ? 'pendiente' : ''));
            if ($estado === '' || ($cerrado && $estado !== 'pagado') || isset($recobrados[strtolower($id)])) {
                continue;
            }
            $lista[] = array('id' => $id, 'compromiso' => $pcId, 'estado' => $estado, 'importe' => (float) ($n->amount->value ?? 0),
                'fecha' => substr((string) ($n->payment_date->value ?? ''), 0, 10));
        }
    }
    usort($lista, function ($a, $b) {
        return array($a['estado'] !== 'pagado', $a['fecha'] === '', $a['fecha']) <=> array($b['estado'] !== 'pagado', $b['fecha'] === '', $b['fecha']);
    });
    return $lista;
}

/**
 * Lo que se puede pagar de una vez con el pago que toca: todo lo pendiente de su
 * compromiso. El cobro del banco es uno y ocupa un solo sitio. Vacío si solo queda ese.
 */
function sticpa_pago_juntos(array $lista, $toca)
{
    $del = array_column($lista, 'compromiso', 'id')[$toca] ?? '';
    $quedan = array_values(array_filter($lista, function ($p) use ($del) {
        return $del !== '' && $p['estado'] === 'pendiente' && $p['compromiso'] === $del;
    }));
    return count($quedan) > 1 ? $quedan : array();
}

/** La suma, como va y viene en el botón. */
function sticpa_pago_suma(array $pagos)
{
    return number_format(array_sum(array_column($pagos, 'importe')), 2, '.', '');
}

/**
 * Lo que dice sticpa_ext_pay_context(), pero para pagarlo todo de una vez
 * (propietario, 02/01/2027: «lo juntas y ya»): con la suma y la marca de cada
 * pago, que es lo que los salda al cobrarse. null si solo queda uno.
 */
function sticpa_pago_todo(array $lista, array $ctx)
{
    $quedan = sticpa_pago_juntos($lista, $ctx['sustituye']);
    $ids = array_column($quedan, 'id');
    $marcas = array_filter(array_map('sticpa_pay_marker', $ids));
    return !$ids || count($marcas) !== count($ids) ? null
        : array('importe' => sticpa_pago_suma($quedan), 'marca' => implode(' ', $marcas), 'juntos' => $ids, 'plazo' => null) + $ctx;
}

/** La lista en pantalla, con lo que llevas y lo que queda. `$toca`: el pago del botón. */
function sticpa_pago_lista_html(array $lista, $toca = '')
{
    if (!$lista) {
        return '';
    }
    $suma = array('pagado' => 0.0, 'queda' => 0.0);
    $filas = '';
    foreach ($lista as $p) {
        $pagado = $p['estado'] === 'pagado';
        $suma[$pagado ? 'pagado' : 'queda'] += $p['importe'];
        $ts = $p['fecha'] !== '' ? strtotime($p['fecha']) : false;
        $dia = $ts ? date_i18n('j \d\e F', $ts) : '';
        $texto = $pagado ? 'Pagado' . ($dia !== '' ? ' el ' . $dia : '')
            : ($p['estado'] === 'domiciliado' ? 'Por recibo' . ($dia !== '' ? ', el ' . $dia : '') : ($dia !== '' ? 'Hasta el ' . $dia : 'Pendiente'));
        $filas .= '<li class="ext-pagos__fila' . ($pagado ? ' is-pagado' : '') . ($p['id'] === $toca ? ' is-toca' : '') . '">'
            . '<span class="ext-pagos__punto" aria-hidden="true">' . ($pagado ? sticpa_ext_icon('check') : '') . '</span>'
            . '<span>' . esc_html($texto) . '</span><b>' . esc_html(sticpa_ext_pay_money($p['importe'])) . '</b></li>';
    }
    return '<p class="ext-pagos__resumen">' . ($suma['queda'] > 0
            ? 'Te quedan por pagar <b>' . esc_html(sticpa_ext_pay_money($suma['queda'])) . '</b>'
                . ($suma['pagado'] > 0 ? ' de ' . esc_html(sticpa_ext_pay_money($suma['queda'] + $suma['pagado'])) : '')
            : 'Está todo pagado: <b>' . esc_html(sticpa_ext_pay_money($suma['pagado'])) . '</b>') . '</p>'
        . '<ul class="ext-pagos">' . $filas . '</ul>';
}

/** Las otras formas de pagar, plegadas: aquí se viene a pagar con tarjeta. */
function sticpa_pago_otra_html($objSCP, array $q)
{
    if (!$objSCP instanceof SticpaPagoLector) {
        return empty($q['recien']) ? sticpa_pago_familia_html() : '';
    }
    $como = sticpa_pago_transferencia_html($objSCP->dato('transferencia'));
    return $como === '' ? '' : '<details class="ext-otra"><summary>Pagar por transferencia o Bizum</summary>' . $como . '</details>';
}

/** El consejo para quien ha apuntado a varios, cuando no se sabe si es una familia (se ha leído por la API). */
function sticpa_pago_familia_html()
{
    return '<p class="helper-text ext-nota"><b>¿Sois varios de la familia?</b> Con tarjeta se paga una persona cada vez. Para pagarlo todo junto, tenéis los datos de la transferencia en el correo de la inscripción.</p>';
}

/** Lo que hace un botón al enviar: se apaga, gira y lo dice. Pulsar dos veces crearía dos cobros en el CRM, que tarda unos segundos. */
function sticpa_pago_cargando_js($texto)
{
    return ' onsubmit="var b=this.querySelector(\'button[type=submit]\');if(b.disabled)return false;b.disabled=true;b.classList.add(\'is-loading\');b.setAttribute(\'aria-busy\',\'true\');b.lastElementChild.textContent=\'' . esc_attr($texto) . '\'"';
}

/** Un botón de pagar con tarjeta. `$mas`: `todo` (la suma, si es todo lo pendiente) y `quien` (en familia, de quién es). */
function sticpa_pago_boton_html(array $event, $regId, $pagoId, $texto, array $mas = array())
{
    $ocultos = '';
    foreach (array('_n' => wp_create_nonce('sticpa_pago_' . $event['id']), 'cobrar' => $pagoId) + $mas as $k => $v) {
        $ocultos .= '<input type="hidden" name="' . $k . '" value="' . esc_attr($v) . '">';
    }
    return '<form method="post" class="ext-pagar" action="' . esc_url(sticpa_pago_ver_url($event['id'], $regId)) . '"' . sticpa_pago_cargando_js('Abriendo el banco…') . '>' . $ocultos
        . '<button type="submit" class="' . (isset($mas['todo']) ? 'secondary-button' : 'primary-button') . ' full-width"><span class="button-spinner" aria-hidden="true"></span><span>'
        . esc_html($texto) . '</span></button></form>';
}

/** La pantalla con los pagos de una inscripción. `$aviso`: lo que ha pasado al intentar ir al banco. */
function sticpa_pago_ver_html($objSCP, array $event, $regId, array $q = array(), $aviso = '')
{
    $fin = '<p class="helper-text"><a href="' . esc_url(sticpa_pago_url($event['id'])) . '">Mirar otro DNI</a></p>'
        // Con «atrás» desde el banco, el botón volvía deshabilitado.
        . '<script>addEventListener("pageshow",function(e){if(e.persisted)location.reload()})</script>';
    $familia = '';
    if ($objSCP instanceof SticpaPagoLector && count((array) $objSCP->dato('miembros')) > 1) {
        if ($objSCP->juntos()) {
            return sticpa_pago_familia_ver_html($objSCP, $event, $regId, $q, $aviso) . $fin
                . sticpa_pay_wait_reload_html(sticpa_pago_familia_esperando($objSCP, $q), 'pendiente', (int) ($q['intento'] ?? 0));
        }
        // Se apuntaron por separado y los une el CRM: cada uno puede pagar lo suyo con tarjeta, y se dice lo de todos.
        $f = sticpa_pago_familia($objSCP, $event);
        $familia = count($f['personas']) > 1 && $f['queda'] > 0 && !$f['sin_partir'] && empty($q['recien'])
            ? '<p class="helper-text ext-nota">Entre toda la familia (' . esc_html(sticpa_pago_nombres(array_column($f['personas'], 'nombre'))) . ') os quedan por pagar <b>'
                . esc_html(sticpa_ext_pay_money($f['queda'])) . '</b>. Con el DNI de cada uno se ve y se paga lo suyo.</p>' : '';
    }
    $ctx = sticpa_ext_pay_context($objSCP, $event, $regId);
    $vuelta = in_array($q['vuelta'] ?? '', array('ok', 'ko'), true) ? (string) $q['vuelta'] : '';
    $pago = (string) ($q['pago'] ?? '');
    $esperando = sticpa_ext_pay_esperando($ctx, $vuelta, $pago);
    $estado = $ctx ? $ctx['estado'] : '';
    $p = function ($t, $clase = 'helper-text') {
        return '<p class="' . $clase . '">' . $t . '</p>';
    };
    $html = '<p class="ext-pagos__quien"><b>' . esc_html(sticpa_pago_nombre($objSCP, $regId)) . '</b><span>'
        . esc_html(sticpa_pago_titulo($event)) . '</span></p>'
        . ($aviso !== '' ? '<div class="status-alert" role="alert">' . esc_html($aviso) . '</div>' : '');
    if (sticpa_pago_sin_partir($event, $ctx) || ($estado === '' && !empty($q['recien']))) {
        sticpa_pago_avisa_tools();
        return $html . sticpa_pago_preparando_html($q);
    }
    if (in_array($estado, array('', 'cancelada', 'espera'), true)) {
        // Cancelada o en espera, la lista de pagos solo confundiría.
        $html .= $estado === '' ? $p('Todavía no hay ningún pago apuntado en esta inscripción. Si te acabas de apuntar, prueba en un rato.')
            : sticpa_ext_pay_html($ctx, $event, $regId, '', '');
    } else {
        if ($vuelta === 'ko' && $aviso === '' && $estado === 'pendiente' && in_array($pago, array('', $ctx['sustituye']), true)) {
            $html .= '<div class="status-alert" role="alert">El pago no ha salido y no se ha cobrado nada. Puedes intentarlo otra vez.</div>';
        } elseif ($vuelta === 'ok' && !$esperando) {
            $html .= $p('<b>¡Gracias! Tu pago ya está apuntado.</b>', 'helper-text ext-pagos__gracias');
        }
        if (!empty($q['recien']) && $vuelta === '' && $estado === 'pendiente') {
            $html .= $p('<b>¡Ya estás apuntado!</b> Solo falta el primer pago.', 'helper-text ext-pagos__gracias');
        }
        $toca = $estado === 'pendiente' ? $ctx['sustituye'] : '';
        $lista = sticpa_pago_lista($objSCP, $regId);
        $html .= sticpa_pago_lista_html($lista, $esperando ? '' : $toca);
        if ($esperando) {
            $html .= $p('<b>Gracias.</b> Estamos esperando a que el banco lo confirme. Esta página se actualiza sola; no vuelvas a pagar.');
        } elseif ($estado === 'pendiente') {
            $todo = sticpa_pago_todo($lista, $ctx);
            $html .= sticpa_pago_boton_html($event, $regId, $ctx['sustituye'], 'Pagar ' . sticpa_ext_pay_money($ctx['importe']) . ' con tarjeta')
                . ($todo ? sticpa_pago_boton_html($event, $regId, $ctx['sustituye'], 'Pagar los ' . sticpa_ext_pay_money($todo['importe']) . ' de una vez', array('todo' => $todo['importe'])) : '')
                . $p('¿Has hecho una transferencia? Tarda unos días en salir aquí: no lo pagues otra vez.')
                . sticpa_pago_otra_html($objSCP, $q);
        } elseif ($estado === 'sin_datos') {
            $html .= sticpa_ext_pay_html($ctx, $event, $regId, '', '');
        }
    }
    return $html . $familia . $fin
        // El aviso del banco llega un poco después que la persona: se vuelve a mirar sola.
        . sticpa_pay_wait_reload_html($esperando, 'pendiente', (int) ($q['intento'] ?? 0));
}

/* ---- El salto al banco ---- */

/**
 * Manda el formulario de tarjeta al CRM desde el servidor y devuelve los campos
 * del salto al banco: array(url, campos). null si la respuesta no es esa.
 */
function sticpa_pago_pasarela(array $ctx, $volver)
{
    $r = wp_remote_post((string) get_option('sticpa_scp_host_url') . '/index.php?entryPoint=stic_Web_Forms_save', array(
        'timeout' => 45,
        'redirection' => 0,
        'body' => sticpa_card_form_values(sticpa_ext_pay_values($ctx, $volver)),
    ));
    return is_wp_error($r) || (int) wp_remote_retrieve_response_code($r) !== 200 ? null
        : sticpa_pago_lee_salto((string) wp_remote_retrieve_body($r), $ctx['paga']);
}

/**
 * El formulario firmado del banco (Redsys) dentro de lo que contesta el CRM.
 * Solo se acepta si va al banco, y solo se copian sus campos `Ds_…`: nada más
 * de esa respuesta llega al navegador.
 */
function sticpa_pago_lee_salto($html, array $paga = array())
{
    if (trim($html) === '') {
        return null;
    }
    $doc = new DOMDocument();
    $antes = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($antes);
    foreach ($doc->getElementsByTagName('form') as $form) {
        $url = trim($form->getAttribute('action'));
        if (!preg_match('#^https://([a-z0-9\-]+\.)*redsys\.es(:\d+)?/#i', $url)) {
            continue;
        }
        $campos = array();
        foreach ($form->getElementsByTagName('input') as $i) {
            if (stripos($i->getAttribute('name'), 'ds_') === 0) {
                $campos[$i->getAttribute('name')] = $i->getAttribute('value');
            }
        }
        $claves = array_change_key_case($campos);
        if (empty($claves['ds_merchantparameters']) || empty($claves['ds_signature'])) {
            continue;
        }
        // Por si esta instancia metiera ahí los datos de quien paga: entonces, por correo.
        $dentro = (string) base64_decode(strtr($claves['ds_merchantparameters'], '-_', '+/'));
        foreach (array('correo', 'doc') as $k) {
            if (!empty($paga[$k]) && stripos(urldecode($dentro), (string) $paga[$k]) !== false) {
                return null;
            }
        }
        return array('url' => $url, 'campos' => $campos);
    }
    return null;
}

/** La página que salta al banco. Sin JavaScript, con un botón. */
function sticpa_pago_salto_html(array $salto)
{
    $h = '<form method="post" class="ext-pagar" id="ext-salto" action="' . esc_url($salto['url']) . '">';
    foreach ($salto['campos'] as $k => $v) {
        $h .= '<input type="hidden" name="' . esc_attr($k) . '" value="' . esc_attr($v) . '">';
    }
    return $h . '<p class="helper-text">Te llevamos a la página del banco…</p>'
        . '<button type="submit" class="primary-button full-width">Ir al banco</button></form>'
        . '<script>document.getElementById("ext-salto").submit()</script>';
}

/**
 * Cobra lo que toca: la página que salta al banco o, si no se puede, la de antes con el porqué.
 *
 * `$quien`: en familia se puede pagar lo de cualquiera de los suyos, y de nadie
 * más; `$lee` trae sus datos. La vuelta del banco es siempre a la misma página.
 * `$total`: lo que ponía el botón de pagarlo todo, o '' si es solo el pago que toca.
 */
function sticpa_pago_cobra($objSCP, array $event, $regId, $pagoId, $quien = '', $lee = null, $total = '')
{
    $suya = $regId;
    $suyo = $objSCP;
    if ($quien !== '' && strcasecmp($quien, $regId) !== 0) {
        $suya = $objSCP instanceof SticpaPagoLector && $objSCP->estado($quien) !== '' ? $quien : '';
        $suyo = $suya !== '' && $lee ? $lee($suya) : null;
    }
    $ctx = $suyo ? sticpa_ext_pay_context($suyo, $event, $suya) : null;
    // Quien no tiene documento o correo propios (un niño) no puede ser quien paga: paga el de la página, por él.
    if ($ctx && $ctx['estado'] === 'sin_datos' && $suya !== $regId) {
        $mio = sticpa_ext_pay_context($objSCP, $event, $regId);
        if ($mio && !empty($mio['paga']['doc']) && !empty($mio['paga']['correo'])) {
            $ctx = array('estado' => 'pendiente', 'paga' => array('para' => $ctx['persona']) + $mio['paga'], 'aviso' => $mio['aviso']) + $ctx;
        }
    }
    if (!$ctx || $ctx['estado'] !== 'pendiente' || $ctx['sustituye'] !== $pagoId || sticpa_pago_sin_partir($event, $ctx)) {
        // Se pagó en otra pestaña, ha cambiado o faltan datos: se enseña cómo está ahora.
        return sticpa_pago_ver_html($objSCP, $event, $regId, array(), $ctx && $ctx['estado'] === 'sin_datos'
            ? 'Faltan datos para cobrar este pago con tarjeta. Hacedlo por transferencia.' : '');
    }
    $todo = $total !== '' ? sticpa_pago_todo(sticpa_pago_lista($suyo, $suya), $ctx) : null;
    if ($total !== '' && (!$todo || $todo['importe'] !== $total)) {
        return sticpa_pago_ver_html($objSCP, $event, $regId, array(), 'Lo que queda por pagar ha cambiado. Míralo antes de seguir.');
    }
    $salto = sticpa_pago_pasarela($todo ?: $ctx, sticpa_pago_ver_url($event['id'], $regId));
    if ($salto) {
        return sticpa_pago_salto_html($salto);
    }
    return sticpa_pago_ver_html($objSCP, $event, $regId, array(), sticpa_pago_manda($event, $suya, $ctx)
        ? 'No hemos podido abrir el banco desde aquí. Te hemos mandado un enlace para pagar al correo de la inscripción.'
        : 'No hemos podido abrir el banco. Prueba dentro de unos minutos o paga por transferencia.');
}

/** Manda el enlace, como mucho uno cada diez minutos por inscripción. Con uno reciente también es «mandado». */
function sticpa_pago_manda(array $event, $regId, array $ctx)
{
    $freno = 'sticpa_pago_' . md5($regId);
    if (get_transient($freno)) {
        return true;
    }
    if (!sticpa_pago_hay($ctx) || !sticpa_pago_mail($event, $regId, $ctx)) {
        return false;
    }
    set_transient($freno, 1, 10 * MINUTE_IN_SECONDS);
    return true;
}

/** El correo con el enlace. Sin nombres, como el del formulario de un evento. */
function sticpa_pago_mail(array $event, $regId, array $ctx)
{
    $titulo = html_entity_decode((string) $event['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $desde = (string) get_option('admin_email');
    $de = (string) (get_option('sticpa_scp_name') ?: 'Comunica');
    $cuerpo = '<div style="font:16px/1.55 system-ui,sans-serif;color:#0b2440;max-width:480px">'
        . '<h2 style="margin:0 0 12px">Tu enlace para pagar</h2>'
        . '<p>Inscripción a <b>' . esc_html($titulo) . '</b>.<br>' . esc_html(sticpa_ext_pay_que($ctx)) . '</p>'
        . '<p><a href="' . esc_url(sticpa_ext_pay_url($event['id'], $regId, $event)) . '" style="display:inline-block;padding:14px 24px;border-radius:99px;background:#0e3358;color:#fff;font-weight:600;text-decoration:none">Pagar con tarjeta</a></p>'
        . (!empty($ctx['plazo']) ? '<p>Guarda este correo: el mismo enlace te sirve para los demás plazos.</p>' : '')
        . '<p>No lo reenvíes a quien no tenga que pagar. Si no lo has pedido tú, no tienes que hacer nada.</p>'
        . '</div>';
    return (bool) wp_mail($ctx['aviso'], $titulo . ': enlace para pagar', $cuerpo, array(
        'Content-Type: text/html; charset=UTF-8',
        'From: ' . $de . ' <' . $desde . '>',
    ));
}

/** La pantalla que pide el documento. */
function sticpa_pago_form_html(array $event, $msg = '')
{
    return ($msg !== '' ? '<div class="status-alert" role="alert">' . esc_html($msg) . '</div>' : '')
        . '<p class="helper-text">Escribe el DNI de quien está apuntado a <b>' . esc_html(sticpa_pago_titulo($event))
        . '</b>. Verás lo que ya está pagado y lo que queda. Si os apuntasteis en familia, con el de uno basta.</p>'
        . '<form method="post" class="ext-pagar" action="' . esc_url(sticpa_pago_url($event['id'])) . '"' . sticpa_pago_cargando_js('Buscando tus pagos…') . '>'
        . '<input type="hidden" name="_n" value="' . esc_attr(wp_create_nonce('sticpa_pago_' . $event['id'])) . '">'
        . '<div class="field"><label for="doc">DNI, NIE o pasaporte</label>'
        . '<input type="text" id="doc" name="doc" required maxlength="20" autocapitalize="characters" autocomplete="off" spellcheck="false" enterkeyhint="go"></div>'
        . '<button type="submit" class="primary-button full-width"><span class="button-spinner" aria-hidden="true"></span><span>Ver mis pagos</span></button></form>'
        // Con «atrás», el botón volvía apagado.
        . '<script>addEventListener("pageshow",function(e){if(e.persisted)location.reload()})</script>';
}

add_action('init', 'sticpa_pago_route', 0);
function sticpa_pago_route()
{
    $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
    if (is_admin() || rtrim((string) parse_url($uri, PHP_URL_PATH), '/') !== STICPA_PAGO_PATH) {
        return;
    }
    nocache_headers();
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');

    list($today) = sticpa_ext_madrid_now();
    $event = sticpa_pago_event_guardado(preg_replace('/[^0-9a-fA-F\-]/', '', (string) ($_GET['e'] ?? '')), $today);
    // Por el middleware, todo de una vez; si no contesta, por la API.
    $lector = function ($regId) use ($event) {
        return sticpa_pago_lee($event['id'], array('inscripcion' => $regId)) ?: SugarRestApiCall::getObjSCP();
    };
    $leido = null;
    $html = '';
    $reintenta = false;
    $codigo = $event ? 200 : 404;
    if ($event && isset($_GET['pagar'])) {
        $regId = sticpa_ext_pay_reg($event['id'], (string) wp_unslash($_GET['pagar']));
        if ($regId === '') {
            $codigo = 404;
            $html = '<p class="helper-text">Este enlace de pago no vale. Ábrelo desde el correo, entero, o <a href="' . esc_url(sticpa_pago_url($event['id'])) . '">pide otro</a>.</p>';
        } else {
            $vuelta = in_array($_GET['vuelta'] ?? '', array('ok', 'ko'), true) ? (string) $_GET['vuelta'] : '';
            $leido = $lector($regId);
            $ctx = sticpa_ext_pay_context($leido, $event, $regId);
            $pago = (string) ($_GET['pago'] ?? '');
            $html = sticpa_ext_pay_html($ctx, $event, $regId, $vuelta, 'primary-button full-width', $pago)
                // El aviso del banco llega un poco después que la persona: se vuelve a mirar sola.
                . sticpa_pay_wait_reload_html(sticpa_ext_pay_esperando($ctx, $vuelta, $pago), 'pendiente', (int) ($_GET['intento'] ?? 0));
        }
    } elseif ($event) {
        $in = wp_unslash($_POST);
        $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
        $ver = isset($_GET['ver']) ? sticpa_pago_ver_reg($event['id'], (string) wp_unslash($_GET['ver'])) : '';
        // Desde el formulario del CRM, recién apuntado, llega el DNI sin más (`recien=1`): buscar no cambia nada, así que no pide nonce.
        $recien = !empty($_GET['recien']);
        if ($post && !($recien && isset($in['doc'])) && !wp_verify_nonce((string) ($in['_n'] ?? ''), 'sticpa_pago_' . $event['id'])) {
            $html = sticpa_pago_form_html($event, 'La página llevaba demasiado rato abierta. Prueba otra vez.');
        } elseif ($post && !sticpa_pago_puede()) {
            $html = sticpa_pago_form_html($event, 'Se han hecho muchos intentos desde aquí. Prueba dentro de una hora.');
        } elseif ($ver !== '') {
            if ($post) {
                sticpa_pago_gasta(1);
            }
            $leido = $lector($ver);
            $html = $post ? sticpa_pago_cobra($leido, $event, $ver, (string) ($in['cobrar'] ?? ''), preg_replace('/[^0-9a-zA-Z\-]/', '', (string) ($in['quien'] ?? '')), $lector, (string) ($in['todo'] ?? ''))
                : sticpa_pago_ver_html($leido, $event, $ver, wp_unslash($_GET));
        } elseif (!$post && preg_match('/^[0-9a-f\-]{36}$/i', (string) ($_GET['c'] ?? ''))) {
            // El enlace personal del correo.
            $c = strtolower((string) $_GET['c']);
            if (!sticpa_pago_puede()) {
                $html = sticpa_pago_form_html($event, 'Se han hecho muchos intentos desde aquí. Prueba dentro de una hora.');
            } else {
                $leido = sticpa_pago_lee($event['id'], array('contacto' => $c));
                $regId = $leido ? (string) $leido->dato('inscripcion') : sticpa_pago_de_persona(SugarRestApiCall::getObjSCP(), $event, $c);
                sticpa_pago_gasta($regId === '' && !SugarRestApiCall::$sinRespuesta ? 3 : 1);
                if ($regId === '') {
                    $leido = null;
                    $html = sticpa_pago_form_html($event, 'No encontramos tu inscripción con este enlace. Prueba con tu DNI.');
                } else {
                    $suya = sticpa_pago_ver_url($event['id'], $regId);
                    if (!$leido) {
                        wp_safe_redirect($suya);
                        exit;
                    }
                    $html = '<script>history.replaceState(null,"",' . wp_json_encode($suya) . ')</script>'
                        . sticpa_pago_ver_html($leido, $event, $regId);
                }
            }
        } elseif ($post && isset($in['doc'])) {
            $leido = sticpa_pago_lee($event['id'], array('doc' => (string) $in['doc']));
            $regId = $leido ? (string) $leido->dato('inscripcion')
                : ($leido === false ? '' : sticpa_pago_busca(SugarRestApiCall::getObjSCP(), $event, (string) $in['doc']));
            $intento = $recien ? max(0, (int) ($in['intento'] ?? 0)) : 99;
            sticpa_pago_gasta($regId === '' && $intento >= 4 && !SugarRestApiCall::$sinRespuesta ? 3 : 1);
            // Recién apuntado, la página ya vuelve a probar sola.
            $reintenta = $regId === '' && $intento < 4;
            if ($regId !== '') {
                // Con dirección propia: recargar no vuelve a mandar el DNI.
                $suya = sticpa_pago_ver_url($event['id'], $regId) . ($recien ? '&recien=1' : '');
                if (!$leido) {
                    wp_safe_redirect($suya);
                    exit;
                }
                // Ya está todo leído: se enseña en esta misma respuesta, sin otra vuelta.
                $html = '<script>history.replaceState(null,"",' . wp_json_encode($suya) . ')</script>'
                    . sticpa_pago_ver_html($leido, $event, $regId, $recien ? array('recien' => '1') : array());
            } else {
                $html = $intento < 4 ? sticpa_pago_buscando_html($event, (string) $in['doc'], $intento)
                    : sticpa_pago_form_html($event, 'No encontramos ninguna inscripción con ese documento en esta actividad. Revisa que esté bien escrito o paga por transferencia.');
            }
        } else {
            $html = sticpa_pago_form_html($event, isset($_GET['ver']) ? 'Ha pasado un rato. Escribe otra vez el DNI.' : '');
        }
    }
    // Leído por la API y a medias: ni «cerrada», ni «no encontramos tu inscripción», ni unos pagos incompletos.
    if (SugarRestApiCall::$sinRespuesta && !$reintenta && !($leido instanceof SticpaPagoLector)) {
        sticpa_ext_caido(($_GET['vuelta'] ?? '') === 'ok');
    }
    status_header($codigo);
    header('Content-Type: text/html; charset=utf-8');
    echo sticpa_ext_page_html($event, array('values' => array(), 'errors' => array(), 'msg' => '', 'done' => true, 'inside' => false,
        'cfg' => null, 'pagar' => $html, 'solo_pago' => true, 'solo_caja' => true));
    if ($leido instanceof SticpaPagoLector && !isset($_POST['cobrar'])) {
        $estado = sticpa_registration_payment_state($leido, (string) $leido->dato('inscripcion'), 0.0, false);
        // En familia se vuelve del banco habiendo pagado lo de otro.
        $vuelto = ($_GET['vuelta'] ?? '') === 'ok' ? preg_replace('/[^0-9a-fA-F\-]/', '', (string) ($_GET['pago'] ?? '')) : '';
        sticpa_pago_despues(array_merge((array) $leido->dato('cobrados'), array($vuelto), $estado['estado'] === 'pendiente' ? array($estado['pago_id']) : array()),
            $leido->dato('cobrados') || ($_GET['vuelta'] ?? '') === 'ok');
    }
    exit;
}
