<?php
/**
 * ASISTENCIA de un hijo o una hija: a qué sesiones ha venido este curso.
 * Las reglas y el HTML, en inc/stic-asistencia.php.
 */

if (!defined('ABSPATH')) {
    exit;
}

$sticpaHijo = sticpa_viendo_a_nombre();
if ($sticpaHijo === '') {
    // Cada uno, lo suyo, en el calendario (igual que en la app): aquí solo se llega por un enlace suelto.
    $html .= "<div class='stic-entry-header'><h3>" . esc_html__('Asistencia', 'sticpa') . "</h3></div>"
        . sticpa_record_empty_html(
            'calendar',
            __('Tus sesiones están en el calendario', 'sticpa'),
            '',
            array('label' => __('Ver calendario', 'sticpa'), 'url' => '?internalpage=single_stic_activities_calendar', 'primary' => true)
        );
    return;
}
$html .= sticpa_asistencia_pagina_html(
    sticpa_asistencia_calcular(sticpa_gather_calendar_data($objSCP), sticpa_calendar_now()),
    $sticpaHijo,
    sanitize_text_field($_REQUEST['actividad'] ?? '')
);
