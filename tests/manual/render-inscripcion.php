<?php
/**
 * ARNÉS DE RENDER OFFLINE del formulario de inscripción (01/12/2026): la
 * tarjeta del evento con su trozo y «Leer más», una pregunta abierta, el pago
 * con la cuenta ya guardada y los comentarios. Y una tarjeta del listado con
 * su trozo de descripción.
 *
 *   php tests/manual/render-inscripcion.php > /tmp/inscripcion.html
 */
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../inc/stic-formatter.php';
require_once __DIR__ . '/../../inc/stic-record-view.php';
require_once __DIR__ . '/../../inc/stic-events.php';
require_once __DIR__ . '/../../inc/stic-event-audience.php';
require_once __DIR__ . '/../../inc/eventos-cuerpo.php';
require_once __DIR__ . '/../../inc/stic-event-web.php';
require_once __DIR__ . '/../../inc/stic-registrations.php';
require_once __DIR__ . '/../../inc/stic-forma-pago.php';
require_once __DIR__ . '/../../inc/stic-payments.php';

function h_nvl(array $f) { $o = new stdClass(); foreach ($f as $k => $v) { $o->$k = (object) array('value' => $v); } return $o; }
$cuerpo = htmlspecialchars('<blockquote><p>Plazo de inscripción hasta el 6 de diciembre. Las plazas son limitadas.</p></blockquote><h1>¿Qué haremos?</h1><p>Os invitamos a pasar el día en la Casa Madre Consolación: el lugar donde vivió M. Rosa Molas, fundó la congregación y donde está enterrada. Celebramos el <strong>Cierre del Año Carismático</strong>.</p><h1>Qué hay que llevar</h1><ul><li>Comida del sábado</li><li>Pañuelo del MCM, si tienes</li></ul>');
$ev = h_nvl(array('id' => 'e1', 'name' => 'MIC y COM | Salida a Tortosa · 12 diciembre · CS', 'start_date' => date('Y-m-d', strtotime('+11 days')),
    'end_date' => date('Y-m-d', strtotime('+11 days')), 'status' => 'registration', 'web_cuerpo_html_c' => $cuerpo, 'web_lema_c' => 'Un día muy chulo en la Casa Madre',
    'ajmcm_lugar_c' => 'Casa Madre Consolación · Tortosa'));
$web = sticpa_event_web_view(null, 'e1', $ev);
$card = sticpa_registration_event_card_html('Inscribes a Martina en', 'MIC y COM | Salida a Tortosa · 12 diciembre · CS', 'Sábado, 12 de diciembre de 2026',
    sticpa_event_excerpt($ev, 220), 'e1', '', sticpa_event_web_section_html($web));
$preg = sticpa_event_question_form_fields(array(
    array('n' => 1, 'campo' => 'ajmcm_respuesta_1_c', 'pregunta' => '¿Vendrán familiares? Indicar número. Si es que no, DÉJALO EN BLANCO', 'opciones' => array(), 'libre' => true),
    array('n' => 2, 'campo' => 'ajmcm_respuesta_2_c', 'pregunta' => 'Indicar nombre de los familiares + edad (sobre todo si hay niños/as)', 'opciones' => array(), 'libre' => true),
));
$metodos = array('direct_debit' => 'Domiciliación', 'bizum' => 'Bizum', 'transfer' => 'Transferencia', 'card' => 'Tarjeta');
$pago = sticpa_registration_payment_form_fields(10, $metodos, array('iban' => 'ES9121000418450200051332', 'titular' => 'Marta Paradells Navarro'));
$pagoSin = sticpa_registration_payment_form_fields(10, $metodos, null);
$com = sticpa_registration_comments_field();
$form = $card;
foreach (array_merge($preg, $pago, array($com)) as $f) { $form .= $f['html']; }
$formSin = '';
foreach ($pagoSin as $f) { $formSin .= $f['html'] ?? ("<li><label>IBAN</label><input type='text' placeholder='ES00…'></li>"); }
$lista = sticpa_events_list_html(array((object) array('name_value_list' => $ev)), array('registration' => 'Inscripción abierta'));

$css = '';
foreach (array('stic-base.css', 'custom-style.css') as $f) {
    $p = __DIR__ . '/../../css/' . $f;
    if (is_file($p)) { $css .= file_get_contents($p); }
}
$scheme = getenv('SCHEME') ?: 'light';
echo <<<HTML
<!doctype html><html lang="es" data-stic-scheme="{$scheme}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Inscripción — render offline</title><style>{$css}</style>
<style>body{margin:0;background:var(--bg-color,#f6f7f9)} .harness{padding:1rem} .harness h2{font:700 .8rem/1.3 system-ui;text-transform:uppercase;color:#888;margin:1.5rem 0 .75rem}</style></head>
<body><div class="stic-container"><div class="stic-tab-content"><div class="harness">
<h2>Listado</h2>{$lista}
<h2>Formulario — con cuenta guardada</h2><form class="stic-form"><ul>{$form}</ul></form>
<h2>Pago sin cuenta guardada (COM-LC)</h2><form class="stic-form"><ul>{$formSin}</ul></form>
</div></div></div></body></html>
HTML;
