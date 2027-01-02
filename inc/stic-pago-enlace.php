<?php
/**
 * PAGAR TU INSCRIPCIÓN SIN ENTRAR EN EL ÁREA: `/pagar-inscripcion/?e=<evento>` (02/01/2027).
 * ----------------------------------------------------------------------------
 * Un enlace igual para todo el mundo, que se puede poner en el correo de un
 * evento. Se escribe el DNI de quien está apuntado y el enlace de pago llega al
 * correo que dejó: aquí no se enseña ningún dato ni se dice si ese DNI existe.
 * Hecho para los eventos a plazos que se apuntan con un formulario del CRM (el
 * Camino de Santiago): cada vez se paga el plazo que toca (inc/stic-pay-card.php).
 *
 * El enlace del correo es el mismo testigo firmado de inc/stic-externos-pago.php.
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

/** ¿Hay algo que pagar con tarjeta en lo que dice sticpa_ext_pay_context()? */
function sticpa_pago_hay($ctx)
{
    return $ctx && $ctx['estado'] === 'pendiente' && is_email($ctx['aviso']);
}

/**
 * Manda el enlace de cada inscripción pendiente de ese documento a su correo.
 * No devuelve nada a propósito: la pantalla dice siempre lo mismo.
 */
function sticpa_pago_manda($objSCP, array $event, $doc)
{
    $doc = sticpa_dni_normalize($doc);
    if ($doc === '') {
        return;
    }
    foreach ((array) sticpa_ext_find($objSCP, $doc) as $persona) {
        foreach (sticpa_ext_registrations($objSCP, $persona['id'], $event['id']) as $regId) {
            // Un correo cada diez minutos por inscripción: que nadie llene el buzón de otro.
            $freno = 'sticpa_pago_' . md5($regId);
            if (get_transient($freno)) {
                continue;
            }
            $ctx = sticpa_ext_pay_context($objSCP, $event, $regId);
            if (sticpa_pago_hay($ctx) && sticpa_pago_mail($event, $regId, $ctx)) {
                set_transient($freno, 1, 10 * MINUTE_IN_SECONDS);
            }
        }
    }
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

/** La pantalla que pide el documento, o el aviso de después. */
function sticpa_pago_form_html(array $event, $enviado, $msg = '')
{
    if ($enviado) {
        return '<p class="helper-text" role="status"><b>Mira tu correo.</b> Si esa inscripción tiene algo pendiente, en unos minutos llega el enlace al correo con el que se hizo.</p>'
            . '<p class="helper-text">¿No llega? Mira en la carpeta de spam. Si no está, paga por transferencia o escribe a quien organiza.</p>'
            . '<p class="helper-text"><a href="' . esc_url(sticpa_pago_url($event['id'])) . '">Probar con otro DNI</a></p>';
    }
    return ($msg !== '' ? '<div class="status-alert" role="alert">' . esc_html($msg) . '</div>' : '')
        . '<p class="helper-text"><b>' . esc_html(html_entity_decode((string) $event['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8')) . '</b></p>'
        . '<p class="helper-text">Escribe el DNI de quien está apuntado y te mandamos al correo el enlace para pagar con tarjeta.</p>'
        . '<form method="post" class="ext-pagar" action="' . esc_url(sticpa_pago_url($event['id'])) . '">'
        . '<input type="hidden" name="_n" value="' . esc_attr(wp_create_nonce('sticpa_pago_' . $event['id'])) . '">'
        . '<div class="field"><label for="doc">DNI, NIE o pasaporte</label>'
        . '<input type="text" id="doc" name="doc" required maxlength="20" autocapitalize="characters" autocomplete="off" spellcheck="false" enterkeyhint="send"></div>'
        . '<button type="submit" class="primary-button full-width">Enviarme el enlace</button></form>'
        . '<p class="helper-text">¿Has apuntado a varias personas? Con tarjeta se paga una a una. Por transferencia, todo junto.</p>';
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
    $objSCP = SugarRestApiCall::getObjSCP();
    $event = sticpa_pago_event($objSCP, preg_replace('/[^0-9a-fA-F\-]/', '', (string) ($_GET['e'] ?? '')), $today);
    $html = '';
    $codigo = $event ? 200 : 404;
    if ($event && isset($_GET['pagar'])) {
        $regId = sticpa_ext_pay_reg($event['id'], (string) wp_unslash($_GET['pagar']));
        if ($regId === '') {
            $codigo = 404;
            $html = '<p class="helper-text">Este enlace de pago no vale. Ábrelo desde el correo, entero, o <a href="' . esc_url(sticpa_pago_url($event['id'])) . '">pide otro</a>.</p>';
        } else {
            $vuelta = in_array($_GET['vuelta'] ?? '', array('ok', 'ko'), true) ? (string) $_GET['vuelta'] : '';
            $ctx = sticpa_ext_pay_context($objSCP, $event, $regId);
            $pago = (string) ($_GET['pago'] ?? '');
            $html = sticpa_ext_pay_html($ctx, $event, $regId, $vuelta, 'primary-button full-width', $pago)
                // El aviso del banco llega un poco después que la persona: se vuelve a mirar sola.
                . sticpa_pay_wait_reload_html(sticpa_ext_pay_esperando($ctx, $vuelta, $pago), 'pendiente', (int) ($_GET['intento'] ?? 0));
        }
    } elseif ($event && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $in = wp_unslash($_POST);
        if (!wp_verify_nonce((string) ($in['_n'] ?? ''), 'sticpa_pago_' . $event['id'])) {
            $html = sticpa_pago_form_html($event, false, 'La página llevaba demasiado rato abierta. Prueba otra vez.');
        } elseif (!sticpa_ext_allowed()) {
            $html = sticpa_pago_form_html($event, false, 'Se han hecho muchos intentos desde aquí. Prueba dentro de una hora.');
        } else {
            sticpa_ext_note_try();
            sticpa_pago_manda($objSCP, $event, (string) ($in['doc'] ?? ''));
            wp_safe_redirect(add_query_arg('enviado', '1', sticpa_pago_url($event['id'])));
            exit;
        }
    } elseif ($event) {
        $html = sticpa_pago_form_html($event, isset($_GET['enviado']));
    }
    status_header($codigo);
    header('Content-Type: text/html; charset=utf-8');
    echo sticpa_ext_page_html($event, array('values' => array(), 'errors' => array(), 'msg' => '', 'done' => true, 'inside' => false,
        'cfg' => null, 'pagar' => $html, 'solo_pago' => true));
    exit;
}
