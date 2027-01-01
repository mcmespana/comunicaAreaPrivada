<?php
/**
 * ASISTENCIA DE UN HIJO — a qué sesiones ha venido este curso (01/01/2027).
 * ----------------------------------------------------------------------------
 * Lo que ve un familiar: una tarjeta en la portada (sticpa_asistencia_portada_html) y la pantalla `list_stic_attendances`
 * (sticpa_asistencia_pagina_html). Es la misma pantalla que la de la MCM App (`utils/comunica/familyAttendance.ts`, documento
 * `docs/funcionalidades/comunica/ASISTENCIA.md` de ese repo): si cambia una regla, cambia en los dos.
 *
 * Sale del calendario (sticpa_gather_calendar_data), que la portada ya pide y guarda: no cuesta ni una llamada más al CRM.
 *
 *   · Solo existe lo que YA HA ACABADO y tiene marca. Una sesión futura, en curso o sin lista no sale, no cuenta y NO SE DICE, ni que
 *     no se ha pasado (decisión del propietario).
 *   · Dos estados: «Parcial» es que vino y «Justificada», que no.
 *   · Por actividad: un campamento no se mezcla con los sábados.
 *   · Solo el curso en marcha: del anterior faltaría un trozo y su % sería mentira.
 *   · No se usa el `attendance_percentage` de la inscripción: no sale de las sesiones con lista y queda muy por debajo.
 *   · Sin rojo y sin avisos de faltas seguidas: a una familia se le informa, no se le riñe.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Desde cuántas sesiones se da un porcentaje: con una sola, «0 %» o «100 %» no dicen nada. */
const STICPA_ASISTENCIA_MIN_PORCENTAJE = 3;
/** Desde cuántas seguidas se celebra. */
const STICPA_ASISTENCIA_MIN_RACHA = 3;

/** «COM | Curso 2026-2027 · BU» → «Curso 2026-2027»; lo demás, tal cual. */
function sticpa_asistencia_etiqueta($nombre)
{
    return preg_match('~curso\s+\d{4}\s*[-/]\s*\d{2,4}~iu', (string) $nombre, $m) ? $m[0] : trim((string) $nombre);
}

/** El 1 de septiembre del curso en marcha (`Y-m-d`). */
function sticpa_asistencia_inicio_curso($nowTs)
{
    $year = (int) date('Y', $nowTs);
    return ((int) date('n', $nowTs) >= 9 ? $year : $year - 1) . '-09-01';
}

/**
 * Cada actividad del curso con alguna sesión marcada; la de la última sesión, primero. Función pura.
 *
 * @param array $data Lo que devuelve sticpa_gather_calendar_data().
 * @return array[] event_id, label, came, counted, percent (null con pocas), streak, last y months (el más reciente primero).
 */
function sticpa_asistencia_calcular($data, $nowTs)
{
    $desde = sticpa_asistencia_inicio_curso($nowTs);
    $porEvento = array();
    foreach ((array) ($data['sessions'] ?? array()) as $s) {
        if (!empty($s['as_monitor']) || !sticpa_session_is_over($s['start'] ?? '', $s['end'] ?? '', $nowTs)) {
            continue;
        }
        $s['ts'] = strtotime(sticpa_calendar_local_datetime($s['start']));
        if (date('Y-m-d', $s['ts']) >= $desde) {
            $porEvento[$s['event_id']][] = $s;
        }
    }

    $out = array();
    foreach ($porEvento as $eventId => $sesiones) {
        usort($sesiones, function ($a, $b) {
            return $a['ts'] <=> $b['ts'];
        });
        $sellos = array();
        $racha = 0;
        foreach ($sesiones as $s) {
            $clase = sticpa_classify_attendance($data['attendance_by_session'][$s['id']] ?? '');
            if ($clase === '') {
                $racha = 0; // un hueco corta la racha: no se afirma lo que no se sabe
                continue;
            }
            $vino = in_array($clase, array('attended', 'partial'), true);
            $racha = $vino ? $racha + 1 : 0;
            $sellos[] = array('ts' => $s['ts'], 'came' => $vino);
        }
        if (empty($sellos)) {
            continue;
        }
        $total = count($sellos);
        $vinos = count(array_filter(array_column($sellos, 'came')));
        $meses = array();
        foreach ($sellos as $sello) {
            $meses[date('Y-m', $sello['ts'])][] = $sello;
        }
        $out[] = array(
            'event_id' => (string) $eventId,
            'label'    => sticpa_asistencia_etiqueta($sesiones[0]['event_name'] ?? ''),
            'came'     => $vinos,
            'counted'  => $total,
            'percent'  => $total >= STICPA_ASISTENCIA_MIN_PORCENTAJE ? (int) round($vinos / $total * 100) : null,
            'streak'   => $racha,
            'last'     => end($sellos),
            'months'   => array_reverse($meses, true),
        );
    }
    usort($out, function ($a, $b) {
        return $b['last']['ts'] <=> $a['last']['ts'];
    });
    return $out;
}

/** «Lucía ha venido a 8 de 10 sesiones»; a todas, «…a las 10 sesiones»; sin nombre, «Ha venido a…». */
function sticpa_asistencia_frase($a, $nombre = '')
{
    $inicio = $nombre !== ''
        /* translators: %s: nombre de pila del participante */
        ? sprintf(__('%s ha venido', 'sticpa'), $nombre)
        : __('Ha venido', 'sticpa');
    if ($a['came'] === $a['counted'] && $a['counted'] > 1) {
        /* translators: 1: «Lucía ha venido», 2: número de sesiones */
        return sprintf(__('%1$s a las %2$d sesiones', 'sticpa'), $inicio, $a['counted']);
    }
    /* translators: 1: «Lucía ha venido», 2: a cuántas vino, 3: cuántas hubo */
    return sprintf(_n('%1$s a %2$d de %3$d sesión', '%1$s a %2$d de %3$d sesiones', $a['counted'], 'sticpa'), $inicio, $a['came'], $a['counted']);
}

/** «Vino el sábado 19 de diciembre» / «No vino el…». */
function sticpa_asistencia_ultima($sello)
{
    $dia = date_i18n('l j \d\e F', $sello['ts']);
    /* translators: %s: día, «sábado 19 de diciembre» */
    return sprintf($sello['came'] ? __('Vino el %s', 'sticpa') : __('No vino el %s', 'sticpa'), $dia);
}

/** El anillo: la parte llena es a lo que vino; dentro, «82 %» o «1 de 2» mientras hay pocas. La frase de al lado lo dice todo. */
function sticpa_asistencia_anillo_html($a, $grande = false)
{
    $texto = $a['percent'] === null
        /* translators: 1: a cuántas vino, 2: cuántas hubo */
        ? sprintf(__('%1$d de %2$d', 'sticpa'), $a['came'], $a['counted'])
        /* translators: %d: porcentaje */
        : sprintf(__('%d %%', 'sticpa'), $a['percent']);
    $lleno = round($a['came'] / $a['counted'] * 100, 1);
    return "<span class='stic-asis-ring" . ($grande ? ' stic-asis-ring--l' : '') . "' aria-hidden='true'>"
        . "<svg viewBox='0 0 40 40'><circle class='stic-asis-ring-track' cx='20' cy='20' r='17.5'/>"
        // Con 0 no se pinta: el remate redondo dejaría un punto verde.
        . ($lleno > 0 ? "<circle class='stic-asis-ring-fill' cx='20' cy='20' r='17.5' pathLength='100' stroke-dasharray='" . $lleno . " 100'/>" : '')
        . "</svg><span class='stic-asis-ring-text'>" . esc_html($texto) . "</span></span>";
}

/** La tarjeta de la portada. '' si no se está viendo a un hijo o no hay nada que contar. */
function sticpa_asistencia_portada_html($objSCP)
{
    if (sticpa_viendo_a_nombre() === '') {
        return '';
    }
    $lista = sticpa_asistencia_calcular(sticpa_gather_calendar_data($objSCP), sticpa_calendar_now());
    if (empty($lista)) {
        return '';
    }
    return "<a class='stic-asis-entry' href='?internalpage=list_stic_attendances'>"
        . sticpa_asistencia_anillo_html($lista[0])
        . "<span class='stic-asis-entry-body'>"
        . "<span class='stic-asis-entry-title'>" . esc_html(sticpa_asistencia_frase($lista[0])) . "</span>"
        . "<span class='stic-asis-entry-sub'>" . esc_html(sticpa_asistencia_ultima($lista[0]['last'])) . "</span>"
        . "</span>"
        . "<svg class='stic-asis-entry-go' viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='2' stroke-linecap='round' stroke-linejoin='round' aria-hidden='true'><path d='m9 6 6 6-6 6'/></svg>"
        . "</a>";
}

/** La pantalla: la respuesta arriba y, debajo, un sello por sesión, mes a mes. $elegida: id de la actividad, si hay varias. */
function sticpa_asistencia_pagina_html($lista, $nombre, $elegida = '')
{
    /* translators: %s: nombre de pila del participante */
    $html = "<div class='stic-entry-header'><h3>" . esc_html(sprintf(__('Asistencia de %s', 'sticpa'), $nombre)) . "</h3></div>";
    if (empty($lista)) {
        return $html . sticpa_record_empty_html(
            'check',
            /* translators: %s: nombre de pila del participante */
            sprintf(__('Aquí verás la asistencia de %s', 'sticpa'), $nombre),
            __('A qué sesiones ha venido durante el curso.', 'sticpa')
        );
    }

    $a = $lista[0];
    foreach ($lista as $candidata) {
        if ($candidata['event_id'] === (string) $elegida) {
            $a = $candidata;
        }
    }

    if (count($lista) > 1) {
        $html .= "<nav class='stic-asis-tabs' aria-label='" . esc_attr__('Elegir actividad', 'sticpa') . "'>";
        foreach ($lista as $otra) {
            $html .= "<a class='stic-asis-tab' href='" . esc_url('?internalpage=list_stic_attendances&actividad=' . rawurlencode($otra['event_id'])) . "'"
                . ($otra['event_id'] === $a['event_id'] ? " aria-current='true'" : '') . ">" . esc_html($otra['label']) . "</a>";
        }
        $html .= "</nav>";
    }

    $html .= "<div class='stic-asis'><section class='stic-asis-card'><div class='stic-asis-hero'>"
        . sticpa_asistencia_anillo_html($a, true)
        . "<div class='stic-asis-hero-body'>"
        . (count($lista) === 1 ? "<p class='stic-asis-label'>" . esc_html($a['label']) . "</p>" : '')
        . "<p class='stic-asis-sentence'>" . esc_html(sticpa_asistencia_frase($a, $nombre)) . "</p>";
    if ($a['streak'] >= STICPA_ASISTENCIA_MIN_RACHA && $a['came'] < $a['counted']) {
        /* translators: %d: número de sesiones seguidas */
        $html .= "<p class='stic-asis-streak'>" . esc_html(sprintf(__('Ha venido a las %d últimas', 'sticpa'), $a['streak'])) . "</p>";
    }
    $html .= "</div></div><p class='stic-asis-last'>" . sticpa_record_icon('calendar')
        . "<span>" . esc_html(sticpa_asistencia_ultima($a['last'])) . "</span></p></section>";

    $html .= "<section class='stic-asis-detail'><div class='stic-asis-card'><h4 class='stic-asis-h'>" . esc_html__('Sesión a sesión', 'sticpa') . "</h4>";
    foreach ($a['months'] as $sellos) {
        $vinos = count(array_filter(array_column($sellos, 'came')));
        $html .= "<div class='stic-asis-month'><div class='stic-asis-month-head'>"
            . "<h5>" . esc_html(ucfirst(date_i18n('F', $sellos[0]['ts']))) . "</h5>"
            /* translators: 1: a cuántas vino, 2: cuántas hubo */
            . "<span>" . esc_html(sprintf(__('%1$d de %2$d', 'sticpa'), $vinos, count($sellos))) . "</span></div><ul class='stic-asis-stamps'>";
        foreach ($sellos as $sello) {
            $html .= "<li class='stic-asis-stamp" . ($sello['came'] ? ' is-came' : '') . "'>"
                . "<span aria-hidden='true'>" . esc_html(date('j', $sello['ts'])) . "</span>"
                . "<span class='sr-only'>" . esc_html(date_i18n('l j \d\e F', $sello['ts']) . ', ' . ($sello['came'] ? __('vino', 'sticpa') : __('no vino', 'sticpa'))) . "</span></li>";
        }
        $html .= "</ul></div>";
    }
    return $html . "<p class='stic-asis-legend' aria-hidden='true'>"
        . "<span><i class='is-came'></i>" . esc_html__('Vino', 'sticpa') . "</span>"
        . "<span><i></i>" . esc_html__('No vino', 'sticpa') . "</span></p></div>"
        . "<p class='stic-asis-foot'>" . esc_html__('¿Algo no cuadra? Coméntaselo a su monitor o monitora.', 'sticpa') . "</p></section></div>";
}

/** El dato «Asistencia» de la ficha de una inscripción: «9 de 11 sesiones», con su enlace si es la de un hijo. null si no hay nada. */
function sticpa_asistencia_dato($lista, $eventId, $deHijo)
{
    foreach ($lista as $a) {
        if ($a['event_id'] !== (string) $eventId) {
            continue;
        }
        $dato = array(
            'icon'  => 'clock',
            'label' => __('Asistencia', 'sticpa'),
            /* translators: 1: a cuántas fue, 2: cuántas hubo */
            'text'  => sprintf(_n('%1$d de %2$d sesión', '%1$d de %2$d sesiones', $a['counted'], 'sticpa'), $a['came'], $a['counted']),
        );
        if ($deHijo) {
            $dato['link'] = array('label' => __('Asistencia', 'sticpa'), 'url' => '?internalpage=list_stic_attendances&actividad=' . rawurlencode($a['event_id']));
        }
        return $dato;
    }
    return null;
}
