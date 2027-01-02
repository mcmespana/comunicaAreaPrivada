<?php
/**
 * PAGAR LA INSCRIPCIÓN DESDE EL ENLACE PÚBLICO (2/1/2027).
 * ----------------------------------------------------------------------------
 * Quien se apunta desde `/inscripcion-ext/` no ha entrado en ningún sitio. Con
 * tarjeta, paga en el momento o después con un enlace firmado
 * (`?e=<evento>&pagar=<inscripción>.<firma>`), y el cobro sigue el mismo camino
 * que en el área: sustituye al pago pendiente (inc/stic-pay-card.php) o, si no
 * hay compromiso, se ata a la inscripción por su marca.
 *
 * La pantalla de pago lleva los datos de quien paga en campos ocultos (el
 * formulario del CRM los pide). Por eso el enlace solo se enseña en la propia
 * pantalla cuando esos datos los acaba de escribir quien está delante; si salen
 * de una ficha que ya existía, se manda al correo de la ficha.
 */

if (!defined('ABSPATH')) {
    exit;
}

function sticpa_ext_pay_sign($eventId, $regId)
{
    return substr(hash_hmac('sha256', 'pagar|' . strtolower($eventId) . '|' . strtolower($regId), sticpa_form_secret()), 0, 24);
}

/** El testigo del enlace de pago, o '' si la inscripción no vale. */
function sticpa_ext_pay_token($eventId, $regId)
{
    return preg_match('/^[0-9a-f\-]{36}$/i', (string) $regId) ? strtolower($regId) . '.' . sticpa_ext_pay_sign($eventId, $regId) : '';
}

/** La inscripción de un testigo bien firmado para este evento, o ''. */
function sticpa_ext_pay_reg($eventId, $token)
{
    if (!preg_match('/^([0-9a-f\-]{36})\.([0-9a-f]{24})$/', (string) $token, $m)) {
        return '';
    }
    return hash_equals(sticpa_ext_pay_sign($eventId, $m[1]), $m[2]) ? $m[1] : '';
}

/** El enlace firmado. `$event['pago_url']`: la página que cobra, si no es la del formulario (inc/stic-pago-enlace.php). */
function sticpa_ext_pay_url($eventId, $regId, array $event = array())
{
    return add_query_arg('pagar', sticpa_ext_pay_token($eventId, $regId), !empty($event['pago_url']) ? $event['pago_url'] : sticpa_ext_url($eventId));
}

/** Recién vuelto del banco, ¿falta que confirme? A plazos, no si lo pendiente ya es otro plazo que el que se pagó. */
function sticpa_ext_pay_esperando($ctx, $vuelta, $pago = '')
{
    return $vuelta === 'ok' && $ctx && $ctx['estado'] === 'pendiente' && ($pago === '' || $pago === ($ctx['sustituye'] ?? ''));
}

/** Qué se paga, en una frase: «Plazo 2 de 3: 100 €, hasta el 30 de abril de 2027.» */
function sticpa_ext_pay_que(array $ctx)
{
    $dinero = sticpa_ext_pay_money($ctx['importe']);
    if (empty($ctx['plazo'])) {
        return 'Falta pagar ' . $dinero . '.';
    }
    $ts = strtotime(substr((string) ($ctx['fecha'] ?? ''), 0, 10));
    return sprintf('Plazo %d de %d: %s', $ctx['plazo']['n'], $ctx['plazo']['de'], $dinero)
        . ($ts ? ', hasta el ' . date_i18n('j \d\e F \d\e Y', $ts) : '') . '.';
}

/**
 * Cómo está el pago de esta inscripción y, si se puede pagar, con qué datos.
 *
 * @return array|null `estado`: pendiente (se puede pagar), pagado, domiciliado,
 *                    cancelada, espera (lista de espera) o sin_datos. null si no hay nada que enseñar.
 */
function sticpa_ext_pay_context($objSCP, array $event, $regId)
{
    $precio = !empty($event['nvl']) ? sticpa_event_price($event['nvl']) : 0.0;
    $soloCompromiso = !empty($event['solo_compromiso']);
    $detail = $precio > 0 || $soloCompromiso ? $objSCP->getRecordDetail($regId, 'stic_Registrations', array('id', 'status',
        'ajmcm_tutor1_firstname_c', 'ajmcm_tutor1_lastname_c', 'ajmcm_tutor1_email_c', 'ajmcm_tutor1_dni_c')) : null;
    $reg = $detail->entry_list[0]->name_value_list ?? null;
    $val = function ($o, $f) {
        return isset($o->$f->value) ? trim(html_entity_decode((string) $o->$f->value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
    };
    if (!$reg || $val($reg, 'id') === '') {
        return null;
    }
    if ($val($reg, 'status') === sticpa_registration_cancel_status()) {
        return array('estado' => 'cancelada');
    }
    if ($val($reg, 'status') === 'waiting_list') {
        return array('estado' => 'espera');
    }
    $pago = sticpa_registration_payment_state($objSCP, $regId, $soloCompromiso ? 0.0 : $precio);
    if (!in_array($pago['estado'], array('pendiente', 'devuelto', 'sin_compromiso'), true)) {
        return $pago['estado'] === '' ? null : array('estado' => $pago['estado']);
    }

    // De qué se cobra: del pago que se debe, o de la inscripción si no hay compromiso.
    if ($pago['estado'] === 'sin_compromiso') {
        $marca = sticpa_registration_card_marker($regId);
        $cobro = array('tipo' => sticpa_registration_payment_type(), 'dueno' => $event['owner'], 'concepto' => $event['name'], 'sustituye' => '');
    } else {
        $ctx = sticpa_pay_context($objSCP, $pago['pago_id']);
        $marca = sticpa_pay_marker($pago['pago_id']);
        $cobro = array(
            'tipo' => !empty($ctx['type']) && $ctx['type'] !== 'donation' ? $ctx['type'] : sticpa_registration_payment_type(),
            'dueno' => !empty($ctx['assigned']) ? $ctx['assigned'] : $event['owner'],
            'concepto' => !empty($ctx['concept']) ? $ctx['concept'] : $event['name'],
            'sustituye' => $pago['pago_id'],
        );
    }
    $importe = (float) $pago['importe'] > 0 ? (float) $pago['importe'] : $precio;

    // Quién paga: la madre, el padre o quien haga de tutor si lo hay; si no, la propia persona.
    $filas = $objSCP->getRelatedElementsForLoggedUser(array(
        'module_name' => 'stic_Registrations', 'module_id' => $regId, 'link_field_name' => 'stic_registrations_contacts',
        'related_fields' => array('id'), 'related_module_link_name_to_fields_array' => array(),
        'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 1,
    ));
    $fila = is_array($filas) && $filas ? reset($filas) : null;
    $persona = (string) ($fila->id ?? ($fila->name_value_list->id->value ?? ''));
    if ($val($reg, 'ajmcm_tutor1_dni_c') !== '') {
        $paga = array('nombre' => $val($reg, 'ajmcm_tutor1_firstname_c'), 'apellidos' => $val($reg, 'ajmcm_tutor1_lastname_c'),
            'correo' => $val($reg, 'ajmcm_tutor1_email_c'), 'doc' => $val($reg, 'ajmcm_tutor1_dni_c'), 'para' => $persona);
    } else {
        $c = $persona !== '' ? $objSCP->getRecordDetail($persona, 'Contacts', array('id', 'first_name', 'last_name', 'email1', 'stic_identification_number_c')) : null;
        $c = $c->entry_list[0]->name_value_list ?? null;
        $paga = array('nombre' => $val($c, 'first_name'), 'apellidos' => $val($c, 'last_name'), 'correo' => $val($c, 'email1'),
            'doc' => $val($c, 'stic_identification_number_c'), 'para' => '');
    }
    $completo = $marca !== '' && $paga['nombre'] !== '' && $paga['apellidos'] !== '' && $paga['correo'] !== '' && $paga['doc'] !== '';

    return array(
        'estado' => $completo ? 'pendiente' : 'sin_datos',
        'importe' => number_format($importe, 2, '.', ''),
        'marca' => $marca,
        'paga' => $paga,
        'plazo' => $pago['plazo'] ?? null,
        'fecha' => $pago['fecha'],
        'persona' => $persona,
        // A dónde se manda el enlace: si dejó el correo de un familiar, a ese, aunque pague la ficha de la persona.
        'aviso' => $val($reg, 'ajmcm_tutor1_email_c') !== '' ? $val($reg, 'ajmcm_tutor1_email_c') : $paga['correo'],
    ) + $cobro;
}

function sticpa_ext_pay_money($importe)
{
    $n = (float) $importe;
    return ($n === floor($n) ? (string) (int) $n : number_format($n, 2, ',', '')) . ' €';
}

/** Lo que se le manda al formulario de tarjeta del CRM. `$volver`: la página a la que devuelve el banco. */
function sticpa_ext_pay_values(array $ctx, $volver)
{
    if ($ctx['sustituye'] !== '') {
        $volver = add_query_arg('pago', $ctx['sustituye'], $volver);
    }
    return array(
        'ok' => add_query_arg('vuelta', 'ok', $volver),
        'ko' => add_query_arg('vuelta', 'ko', $volver),
        'dueno' => $ctx['dueno'],
        'tipo' => $ctx['tipo'],
        'descripcion' => sprintf('Pago con tarjeta de «%s», desde el formulario del evento.%s %s', $ctx['concepto'],
            !empty($ctx['juntos']) ? ' Sustituye a los pagos ' . implode(', ', $ctx['juntos']) . '.'
                : ($ctx['sustituye'] !== '' ? ' Sustituye al pago ' . $ctx['sustituye'] . '.' : ''), $ctx['marca']),
        'concepto' => $ctx['concepto'],
        'nombre' => $ctx['paga']['nombre'],
        'apellidos' => $ctx['paga']['apellidos'],
        'correo' => $ctx['paga']['correo'],
        'doc' => $ctx['paga']['doc'],
        'para' => $ctx['paga']['para'],
        'importe' => $ctx['importe'],
    );
}

/**
 * El botón de pagar (o en qué estado está). `$vuelta`: '' | 'ok' | 'ko', a la
 * vuelta del banco. `$boton`: la clase del botón según la pantalla. `$pagoVuelto`:
 * el pago que se fue a pagar, para distinguirlo del plazo siguiente.
 */
function sticpa_ext_pay_html($ctx, array $event, $regId, $vuelta, $boton, $pagoVuelto = '')
{
    $p = function ($t, $clase = 'helper-text') {
        return '<p class="' . $clase . '">' . $t . '</p>';
    };
    if (!$ctx) {
        return $p('No encontramos nada que pagar en esta inscripción.');
    }
    $otros = array(
        'pagado' => '<b>Pagado.</b> No tienes que hacer nada más.',
        'domiciliado' => 'Se cobrará por recibo. No tienes que hacer nada.',
        'cancelada' => 'Esta inscripción está cancelada. No hay nada que pagar.',
        'espera' => 'Esta inscripción está en lista de espera. No pagues nada todavía: te escribiremos cuando tengas plaza.',
        'sin_datos' => 'Nos falta algún dato para cobrarla con tarjeta. Escribe a quien organiza y te dicen cómo.',
    );
    if (isset($otros[$ctx['estado']])) {
        return $p($otros[$ctx['estado']]);
    }
    if (sticpa_ext_pay_esperando($ctx, $vuelta, $pagoVuelto)) {
        // El aviso del banco llega a veces después que la persona: no se ofrece pagar otra vez.
        return $p('<b>Gracias.</b> El banco todavía no lo ha confirmado. En cuanto lo haga quedará como pagado; no vuelvas a pagar.');
    }
    $campos = sticpa_card_form_fields(sticpa_ext_pay_values($ctx, sticpa_ext_pay_url($event['id'], $regId, $event)));
    $host = (string) get_option('sticpa_scp_host_url');
    // `target="_top"`: la pasarela del banco no se deja abrir dentro del iframe de otra web.
    return ($vuelta === 'ko' ? $p('El pago no ha salido. Puedes intentarlo otra vez.') : '')
        . ($vuelta === 'ok' ? $p('<b>Gracias, ese plazo ya está pagado.</b> Si quieres, adelanta el siguiente; si no, vuelve más adelante con este mismo enlace.') : '')
        . (!empty($ctx['plazo']) ? $p('<b>' . esc_html(sticpa_ext_pay_que($ctx)) . '</b>') : '')
        . '<form class="ext-pagar" method="POST" target="_top" action="' . esc_url($host . '/index.php?entryPoint=stic_Web_Forms_save') . '">'
        . $campos
        . '<button type="submit" class="' . esc_attr($boton) . '">Pagar ' . esc_html(sticpa_ext_pay_money($ctx['importe'])) . ' con tarjeta</button>'
        . '</form>';
}

/**
 * Lo que se dice del pago en «inscripción hecha», según lo que eligió.
 * `$q`: la consulta de la página (`pago`, `pagar`, `correo`).
 */
function sticpa_ext_pay_done_html($objSCP, array $event, $cfg, array $q, $boton)
{
    $pago = isset($q['pago']) ? (string) $q['pago'] : '';
    $texto = trim((string) ($cfg['textos']['pago'] ?? ''));
    if ($pago === 'transferencia') {
        return '<p class="helper-text ext-intro"><b>Falta la transferencia.</b> '
            . esc_html($texto !== '' ? $texto : 'Te mandaremos el número de cuenta y el concepto.') . '</p>';
    }
    if ($pago !== 'tarjeta') {
        return '';
    }
    $correo = !empty($q['correo']);
    $regId = sticpa_ext_pay_reg($event['id'], isset($q['pagar']) ? (string) $q['pagar'] : '');
    if ($regId === '') {
        return '<p class="helper-text">' . ($correo ? '<b>Falta el pago.</b> Te hemos mandado el enlace al correo.'
            : '<b>Falta el pago.</b> Puedes hacerlo desde tu área privada o escribiendo a quien organiza.') . '</p>';
    }
    return sticpa_ext_pay_html(sticpa_ext_pay_context($objSCP, $event, $regId), $event, $regId, '', $boton)
        . '<p class="helper-text">' . ($correo ? '¿Prefieres pagar luego? Te hemos mandado el enlace al correo.'
            : '¿Prefieres pagar luego? <a href="' . esc_url(sticpa_ext_pay_url($event['id'], $regId)) . '" target="_blank" rel="noopener">Guarda este enlace</a>.') . '</p>';
}

/**
 * El correo con lo que falta por pagar, a quien paga. Devuelve si ha salido.
 * No lleva nombres: el destinatario puede ser un correo recién escrito.
 */
function sticpa_ext_pay_mail($objSCP, array $event, $regId, array $cfg, $samuel)
{
    $ctx = sticpa_ext_pay_context($objSCP, $event, $regId);
    if (!$ctx || $ctx['estado'] !== 'pendiente' || !is_email($ctx['paga']['correo'])) {
        return false;
    }
    $tarjeta = (string) ($cfg['metodo'] ?? '') === 'card';
    $de = $samuel ? 'Festival Samuel' : (string) (get_option('sticpa_scp_name') ?: 'Comunica');
    $desde = (string) get_option('admin_email');
    $responder = (string) apply_filters('sticpa_ext_mail_reply_to', $samuel ? 'contacto@festivalsamuel.com' : $desde, $event);
    $titulo = html_entity_decode((string) $event['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $texto = trim((string) ($cfg['textos']['pago'] ?? ''));
    $cuerpo = '<div style="font:16px/1.55 system-ui,sans-serif;color:#0b2440;max-width:480px">'
        . '<h2 style="margin:0 0 12px">Inscripción hecha</h2>'
        . '<p>Ya tienes tu inscripción a <b>' . esc_html($titulo) . '</b>. Falta pagar <b>' . esc_html(sticpa_ext_pay_money($ctx['importe'])) . '</b>.</p>'
        . ($tarjeta
            ? '<p><a href="' . esc_url(sticpa_ext_pay_url($event['id'], $regId)) . '" style="display:inline-block;padding:14px 24px;border-radius:99px;background:#0e3358;color:#fff;font-weight:600;text-decoration:none">Pagar con tarjeta</a></p>'
                . '<p>El enlace sirve para pagar ahora o más adelante. No lo reenvíes a quien no tenga que pagar.</p>'
            : '<p>' . nl2br(esc_html($texto !== '' ? $texto : 'Te mandaremos el número de cuenta y el concepto.')) . '</p>')
        . (empty($cfg['menor']) ? '' : '<p>Como es la inscripción de alguien menor de edad, más adelante llegará otro correo para firmar la autorización.</p>')
        . '</div>';
    return (bool) wp_mail($ctx['paga']['correo'], $titulo . ': falta el pago', $cuerpo, array(
        'Content-Type: text/html; charset=UTF-8',
        'From: ' . $de . ' <' . $desde . '>',
        'Reply-To: ' . $de . ' <' . $responder . '>',
    ));
}
