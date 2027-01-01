<?php
/**
 * SESIONES — el listado. (La asistencia de un hijo, en inc/stic-asistencia.php.)
 * ----------------------------------------------------------------------------
 * Es una agenda, no gestión: «el martes 4 de 17:30 a 19:00, del campamento».
 * No abre ficha a propósito: una tarjeta que lleva a una pantalla que repite la
 * tarjeta son dos toques para leer lo mismo. Enlaza a la ACTIVIDAD, que sí
 * aporta. El día va en la cápsula y las horas en una línea («17:30 – 19:00»).
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * El tramo horario de algo que empieza y acaba el MISMO día: "17:30 – 19:00".
 *
 * Si cruza la medianoche (o no hay fin), devuelve solo la hora de inicio: un
 * rango que salta de día no se entiende sin la fecha, y la fecha ya está en la
 * cápsula de la tarjeta.
 */
function sticpa_time_range_text($startTs, $endTs = null)
{
    if (!$startTs) {
        return '';
    }
    $fmt = function ($ts) {
        return date_i18n(get_option('time_format') ?: 'H:i', $ts);
    };
    if (!$endTs || date('Y-m-d', $startTs) !== date('Y-m-d', $endTs) || $endTs <= $startTs) {
        return $fmt($startTs);
    }
    /* translators: 1 = hora de inicio, 2 = hora de fin */
    return sprintf(__('%1$s – %2$s', 'sticpa'), $fmt($startTs), $fmt($endTs));
}

/** Campos que se piden al CRM para el listado de sesiones. */
function sticpa_session_list_fields()
{
    return array(
        'id',
        'name',
        'start_date',
        'end_date',
        'stic_sessions_stic_events_name',
        // El id del evento: es lo que hace que la tarjeta pueda llevar a la
        // actividad, que es el único sitio al que tiene sentido ir desde aquí.
        'stic_sessions_stic_eventsstic_events_ida',
    );
}

/** Normaliza una sesión del CRM. */
function sticpa_session_view_model($nvl)
{
    $val = function ($field) use ($nvl) {
        return isset($nvl->$field->value) ? trim((string) $nvl->$field->value) : '';
    };

    $name = $val('name');
    if ($name === '') {
        return null;
    }
    $startTs = $val('start_date') !== '' ? strtotime($val('start_date')) : null;
    $endTs   = $val('end_date') !== '' ? strtotime($val('end_date')) : null;

    return array(
        'id'         => $val('id'),
        'name'       => $name,
        'event_name' => $val('stic_sessions_stic_events_name'),
        'event_id'   => $val('stic_sessions_stic_eventsstic_events_ida'),
        'start_ts'   => $startTs,
        'end_ts'     => $endTs,
        'is_past'    => ($startTs !== null && $startTs < strtotime('today')),
    );
}

/** LISTADO de sesiones como tarjetas. */
function sticpa_sessions_list_html($rows)
{
    $models = array();
    foreach ((array) $rows as $row) {
        $nvl = $row->name_value_list ?? null;
        if (!$nvl) {
            continue;
        }
        $model = sticpa_session_view_model($nvl);
        if ($model) {
            $models[] = $model;
        }
    }

    if (empty($models)) {
        return sticpa_record_empty_html(
            'clock',
            __('No hay sesiones programadas', 'sticpa'),
            __('Cuando una actividad en la que estás inscrito tenga sesiones, aparecerán aquí con su día y su hora.', 'sticpa'),
            array('label' => __('Ver mis inscripciones', 'sticpa'), 'url' => '?internalpage=list_stic_registrations')
        );
    }

    // Lo que está por venir primero, y dentro de eso lo más próximo: a una
    // lista de sesiones se entra a saber cuándo es la siguiente.
    usort($models, function ($a, $b) {
        if ($a['is_past'] !== $b['is_past']) {
            return $a['is_past'] ? 1 : -1;
        }
        $cmp = ($a['start_ts'] ?? PHP_INT_MAX) <=> ($b['start_ts'] ?? PHP_INT_MAX);
        return $a['is_past'] ? -$cmp : $cmp;
    });

    $cards = array();
    foreach ($models as $ses) {
        $lines = array();
        $hora = sticpa_time_range_text($ses['start_ts'], $ses['end_ts']);
        if ($hora !== '') {
            $lines[] = array('icon' => 'clock', 'text' => $hora);
        }
        if ($ses['event_name'] !== '' && $ses['event_name'] !== $ses['name']) {
            $lines[] = array('icon' => 'calendar', 'text' => $ses['event_name']);
        }

        $cards[] = array(
            // Enlaza a la ACTIVIDAD, no a una ficha de la sesión: la sesión ya
            // está entera en la tarjeta y la actividad sí tiene más que contar.
            'url'     => $ses['event_id'] !== ''
                ? '?internalpage=single_stic_events&action=detail&id=' . rawurlencode($ses['event_id'])
                : '',
            'ts'      => $ses['start_ts'],
            'icon'    => 'clock',
            'name'    => $ses['name'],
            'lines'   => $lines,
            'is_past' => $ses['is_past'],
        );
    }

    return sticpa_record_list_html($cards);
}
