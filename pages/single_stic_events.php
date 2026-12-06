<?php
/**
 * DETALLE DE UN EVENTO.
 * ----------------------------------------------------------------------------
 * Antes esta pantalla era el formulario genérico (makeForm) con TODOS los
 * campos puestos a `disabled`: cajas de texto grises que no se pueden tocar,
 * con etiquetas del CRM. Parecía un formulario roto, no la ficha de una
 * actividad — y encima no se enlazaba desde ningún sitio.
 *
 * Ahora es una ficha de verdad (cabecera + datos clave + descripción + CTA de
 * inscripción), que se pinta con sticpa_event_detail_html() (inc/stic-events.php),
 * el mismo formato que usan las tarjetas del listado.
 */

if (!defined('ABSPATH')) {
    exit;
}

$eventId = isset($_REQUEST['id']) ? sanitize_text_field($_REQUEST['id']) : '';

if ($eventId === '') {
    $html .= "<div class='stic-empty-state'>"
        . "<p class='stic-empty-title'>" . esc_html__('No hemos encontrado la actividad', 'sticpa') . "</p>"
        . "<p class='stic-empty-sub'>" . esc_html__('Puede que el enlace esté incompleto. Vuelve a Eventos y entra de nuevo.', 'sticpa') . "</p>"
        . "<a class='stic-rec-btn stic-rec-btn--ghost' href='?internalpage=list_stic_events'>" . esc_html__('Ver eventos', 'sticpa') . "</a>"
        . "</div>";
    return;
}

// EN UNA TANDA (plan 042, VEL-5). A esta ficha se llega desde fuera (el
// enlace de WhatsApp, un correo, la app) y muchas veces es la PRIMERA pantalla
// del día, con el calendario frío. Pedía en fila el evento, tus inscripciones
// (para saber si ya tienes plaza) y los documentos del evento, y las tres solo
// necesitan el id del evento y el tuyo: 4 esperas → 2 (la segunda es la tanda
// del evento de cada inscripción). Los cargadores son los mismos que se usan
// abajo, así que cada uno encuentra su respuesta ya traída; con la caché
// caliente no recolectan nada y esto no hace nada.
// Los campos se calculan FUERA de la recolecta (revisión 042, como VEL-3 en el
// calendario): con la definición de stic_Events fría, dentro salen solo los
// base, la tanda pide otra lista que la llamada de abajo y el evento se pide
// dos veces.
$camposEvento = sticpa_event_fields_to_request($objSCP, true);
if (function_exists('sticpa_pl_prime')) {
    sticpa_pl_prime($objSCP, function () use ($objSCP, $eventId, $camposEvento) {
        $objSCP->getRecordDetail($eventId, 'stic_Events', $camposEvento);
        if (function_exists('prefix_user_active_event_ids')) {
            prefix_user_active_event_ids($objSCP);
        }
        if (function_exists('sticpa_event_documents')) {
            sticpa_event_documents($objSCP, $eventId);
        }
    });
}

// Con los campos de la web (cuerpo, cartel, lema…): la ficha los pinta.
$detail = $objSCP->getRecordDetail($eventId, 'stic_Events', $camposEvento);
$nvl = $detail->entry_list[0]->name_value_list ?? null;
$event = $nvl ? sticpa_event_view_model($nvl) : null;

if (!$event) {
    $html .= "<div class='stic-empty-state'>"
        . "<p class='stic-empty-title'>" . esc_html__('Esta actividad ya no está disponible', 'sticpa') . "</p>"
        . "<p class='stic-empty-sub'>" . esc_html__('Es posible que se haya retirado. Consulta el resto de actividades abiertas.', 'sticpa') . "</p>"
        . "<a class='stic-rec-btn stic-rec-btn--ghost' href='?internalpage=list_stic_events'>" . esc_html__('Ver eventos', 'sticpa') . "</a>"
        . "</div>";
    return;
}

// Etiqueta traducida del estado (el valor crudo es un código del CRM). De la
// definición COMPARTIDA de eventos, la que ya se ha traído para saber qué
// campos pedir: `array('status')` era otra clave de caché y otra llamada para
// un campo que esa ya trae (ver sticpa_event_field_definition()).
$statusLabel = '';
$statusDef = sticpa_event_field_definition($objSCP);
if (!empty($statusDef['status']['options'][$event['status']])) {
    $option = $statusDef['status']['options'][$event['status']];
    $statusLabel = is_array($option) ? ($option['value'] ?? '') : (string) $option;
}

// Si ya hay inscripción activa, la ficha lo dice en vez de ofrecer el botón
// (mismo criterio que el guard del formulario de inscripción).
$canSignUp = true;
if (function_exists('prefix_user_has_active_registration')) {
    $canSignUp = !prefix_user_has_active_registration($objSCP, $eventId);
}

// ¿ADMITE ESTA ACTIVIDAD TU INSCRIPCIÓN? (audiencia + fechas del plazo). A
// esta ficha se llega por enlace directo, así que el filtro del listado no
// basta: aquí se comprueba otra vez y, si no, se le explica por qué en vez de
// ofrecerle un botón que el guardado le va a rechazar. No cuesta una llamada
// más: el evento ya está cargado y se le pasa su `name_value_list`.
$block = sticpa_event_signup_block($objSCP, $eventId, $nvl);

// LO DE LA WEB: el cartel, el lema, el cuerpo largo y los documentos subidos
// al evento, pintados con el mismo renderizador que la página pública. Una
// llamada más (los documentos), cacheada diez minutos por evento. Ver
// inc/stic-event-web.php.
$web = function_exists('sticpa_event_web_view') ? sticpa_event_web_view($objSCP, $eventId, $nvl) : null;

// EVENTO DE SÍ / NO (EVENTOS.md §10.6): en vez de «Inscribirme», el panel con lo
// que ya se ha contestado, los comentarios y los dos botones. Si el plazo está
// cerrado o no es para esta persona, solo se enseña lo contestado y el motivo.
$answerPanel = null;
$modoEvento = (string) ($event['modo'] ?? '');
if (function_exists('sticpa_event_answer_is_si_no') && sticpa_event_answer_is_si_no($modoEvento) && empty($event['is_past']) && function_exists('sticpa_event_answer_panel_html')) {
    $abierto = empty($block['bloqueado']);
    // Sí/no CON PRECIO: quien ya tiene plaza ve su inscripción (con el pago), no este panel.
    if ($modoEvento === 'si_no_pago' && !$canSignUp) {
        $answerPanel = array('html' => '', 'solo_nota' => true, 'note' => sticpa_event_answer_saved_note($_REQUEST['msg'] ?? ''));
    } else {
        $respuesta = sticpa_event_answer_find($objSCP, $eventId);
        $panelHtml = ($modoEvento === 'si_no_pago')
            ? sticpa_event_answer_pay_panel_html($eventId, $respuesta['answer'] ?? '', $respuesta['note'] ?? '', $abierto, sticpa_event_price($nvl), $abierto ? '' : (string) $block['texto'],
                $abierto ? sticpa_event_answer_quick_pay($objSCP, $nvl) : null)
            : sticpa_event_answer_panel_html($eventId, $respuesta['answer'] ?? '', $respuesta['note'] ?? '', $abierto, $abierto ? '' : (string) $block['texto']);
        $answerPanel = array(
            'html' => $panelHtml,
            'note' => sticpa_event_answer_saved_note($_REQUEST['msg'] ?? ''),
        );
    }
}

$html .= sticpa_event_detail_html($event, $statusLabel, $canSignUp, $block['texto'], $web, $answerPanel);
