<?php
/**
 * PASAR LISTA — monitores (coordinación).
 * ----------------------------------------------------------------------------
 * La lista de monitores de una sesión. Dos diferencias con la de participantes,
 * y las dos son a propósito:
 *
 *   1. ARRANCA TODO EN VERDE. Se asume que los monitores vienen siempre, así
 *      que coordinación no repasa doce nombres: afirma "vinieron todos menos
 *      estos". El toque solo pone y quita faltas.
 *   2. Al guardar se escribe `yes` EXPLÍCITO para los no marcados. Aquí el
 *      verde es un dato afirmado, no un hueco; si se dejara vacío, el
 *      porcentaje de un monitor que ha venido a todo saldría a cero.
 *
 * Con ?reunion=1 la lista es de una reunión de programación en vez del sábado.
 *
 * Diseño: docs/comunica/PASAR-LISTA-COORDINACION.md §3
 */

if (!defined('ABSPATH')) {
    exit;
}

$pageSettings['fileName'] = basename(__FILE__, ".php");

// La tanda va ANTES de resolver el alcance: así la primera consulta de
// coordinación viaja con las otras cuatro en vez de abrir su propio viaje.
sticpa_pl_prime($objSCP, function () use ($objSCP) {
    sticpa_pl_coord_scope($objSCP);
    sticpa_pl_groups($objSCP);
    sticpa_pl_all_relationships($objSCP);
    sticpa_pl_etapa_events($objSCP);
    sticpa_pl_all_listas($objSCP);
});

$scope = sticpa_pl_coord_scope($objSCP);
if ($scope === null) {
    // No coordina: no se enseña media pantalla ni un error técnico.
    $html .= '<div class="pl-head"><a class="pl-back" href="?internalpage=single_stic_pasar_lista"'
        . ' aria-label="' . esc_attr__('Volver', 'sticpa') . '">' . sticpa_pl_icon('back') . '</a>'
        . '<div class="pl-head-titles"><div class="pl-title"><span class="pl-title-code">'
        . esc_html__('Monitores', 'sticpa') . '</span></div></div></div>';
    $html .= '<p class="pl-hint">' . sticpa_pl_icon('info') . '<span>'
        . esc_html__('Esta pantalla es de coordinación. Si crees que deberías verla, avisa a la oficina técnica.', 'sticpa')
        . '</span></p>';
    return;
}

$isReunion = !empty($_REQUEST['reunion']);
$sessionId = isset($_REQUEST['sesion']) ? sticpa_pl_safe_id($_REQUEST['sesion']) : '';

$monitors = sticpa_pl_coord_monitors($objSCP, $scope);

/* EN UNA REUNIÓN SE VE A TODOS LOS MONITORES (31/10/2026). En las sesiones de
 * los sábados cada coordinación pasa lista de su alcance —y eso no cambia—, pero
 * una reunión de programación es de todos: quien coordina una etapa o un
 * segmento ve y marca a los monitores de toda la delegación. Los que quedan
 * fuera de su alcance salen marcables pero SIN enlace a la ficha ni aviso de
 * seguimiento: lo que se abre al toque no se amplía, solo la lista. */
$scopeVista = $scope;
if ($isReunion) {
    $dentroDelAlcance = array();
    foreach ($monitors as $m) {
        $dentroDelAlcance[$m['id']] = true;
    }
    $scopeVista = array('etapa' => '', 'segmento' => '');
    $monitors = sticpa_pl_coord_monitors($objSCP, $scopeVista);
    foreach ($monitors as $i => $m) {
        if (!isset($dentroDelAlcance[$m['id']])) {
            $monitors[$i]['fuera_de_alcance'] = true;
        }
    }
}

/* LOS QUE NO VAN POR GRUPOS (25/10/2026; también en reuniones desde el
 * 31/10/2026). Quien no cuelga de un grupo de Pasar Lista —Apoyo, Najar, Ruah…
 * o un monitor nuevo sin grupo— salía en «Sin etapa» y en verde, como si fuera
 * a venir. No: no se les pasa lista, y la noticia es saber si han venido. Así
 * que arrancan SIN MARCAR («-») y no cuentan ni en los números ni en el guardado
 * hasta que se toquen (`opcional`, ver sticpa_pl_save_monitors()). En una
 * reunión pasa lo mismo: quizá a esa reunión no les toca ir. */
foreach ($monitors as $i => $m) {
    if (sticpa_pl_monitor_sin_grupo_pl($m)) {
        $monitors[$i]['opcional'] = true;
    }
}

// ---------------------------------------------------------------------------
// De qué evento y qué sesión
// ---------------------------------------------------------------------------

$events = sticpa_pl_etapa_events($objSCP);
$event = null;

if ($isReunion) {
    $event = sticpa_pl_reuniones_event($objSCP);
} else {
    /* EL SÁBADO: UNA LISTA POR ETAPA (06/12/2026). Cada monitor va contra el
     * evento de SU etapa —los del MIC, siempre contra el MIC—, porque MIC y COM
     * tienen eventos y sesiones distintos y la ficha mira el de su etapa
     * (sticpa_pl_monitor_event()). Quien coordina toda la delegación elige la
     * etapa arriba; por defecto, la del alcance o la primera de COM, MIC, LC,
     * que es donde salen también Apoyo y los demás sin grupo. Antes todos iban
     * al primer evento que hubiera (COM) y los del MIC puntuaban en el COM. */
    $listasEtapa = sticpa_pl_monitor_lists($scope, $events, $monitors);
    $etapaPedida = isset($_REQUEST['etapa']) ? strtoupper(preg_replace('/[^a-z]/i', '', (string) $_REQUEST['etapa'])) : '';
    $event = isset($listasEtapa[$etapaPedida]) ? $listasEtapa[$etapaPedida] : sticpa_pl_monitor_default_event($scope, $events);
    if ($event !== null) {
        $etapaLista = '';
        foreach ($listasEtapa as $e => $ev) {
            if ($ev['id'] === $event['id']) {
                $etapaLista = $e;
                break;
            }
        }
        // Todos, para avisar de quien lleva grupo de esta etapa pero sale en otra lista.
        $todosLosMonitores = $monitors;
        $monitors = array_values(array_filter($monitors, function ($m) use ($scope, $events, $event) {
            $ev = sticpa_pl_monitor_event($m, $scope, $events);
            return $ev !== null && $ev['id'] === $event['id'];
        }));
    }
}
$etapaLista = isset($etapaLista) ? $etapaLista : '';
$listasEtapa = isset($listasEtapa) ? $listasEtapa : array();
$todosLosMonitores = isset($todosLosMonitores) ? $todosLosMonitores : $monitors;
// Lo que la etapa elegida añade a cada enlace de esta pantalla (la sesión es de su evento).
$etapaQuery = (count($listasEtapa) > 1 && $etapaLista !== '') ? '&etapa=' . rawurlencode($etapaLista) : '';

if ($event === null) {
    $html .= '<div class="pl-head"><a class="pl-back" href="?internalpage=single_stic_pasar_lista"'
        . ' aria-label="' . esc_attr__('Volver', 'sticpa') . '">' . sticpa_pl_icon('back') . '</a>'
        . '<div class="pl-head-titles"><div class="pl-title"><span class="pl-title-code">'
        . esc_html__('Monitores', 'sticpa') . '</span></div></div></div>';
    $html .= '<p class="pl-hint">' . sticpa_pl_icon('info') . '<span>'
        . esc_html($isReunion
            ? __('Todavía no hay ninguna reunión creada.', 'sticpa')
            : __('No hay evento de sesiones semanales en el curso actual.', 'sticpa'))
        . '</span></p>';
    if ($isReunion) {
        $html .= '<p><a class="pl-session-pick" href="?internalpage=single_stic_pasar_lista_reuniones">'
            . esc_html__('Crear una reunión', 'sticpa') . '</a></p>';
    }
    return;
}

// «Crear la sesión de hoy» (16/10/2026): ANTES de la tanda, que así ya lee la
// sesión nueva. Solo sale cuando el evento no tiene ninguna (abajo).
$creada = sticpa_pl_crear_sesion_hoy_post($objSCP, $event, 'pl_monitores_hoy');
if ($creada !== null) {
    $sessionId = $creada['id'];
}

// TANDA 2: sesiones e inscripciones del evento.
sticpa_pl_prime($objSCP, function () use ($objSCP, $event) {
    sticpa_pl_event_sessions($objSCP, $event['id']);
    sticpa_pl_event_registrations($objSCP, $event['id']);
});

$sessions = sticpa_pl_event_sessions($objSCP, $event['id']);
$pick = null;
$session = null;
if ($sessionId !== '') {
    foreach ($sessions as $s) {
        if ($s['id'] === $sessionId) {
            $session = $s;
            break;
        }
    }
}
if ($session === null) {
    $pick = sticpa_pl_pick_session($sessions);
    $session = ($pick !== null) ? $pick['session'] : null;
}

if ($session === null) {
    // Con su cabecera y su vuelta atrás: antes era una línea suelta bajo el
    // menú, sin decir de qué pantalla ni de qué evento.
    $volverVacio = $isReunion
        ? '?internalpage=single_stic_pasar_lista_reuniones'
        : ((isset($_REQUEST['desde']) && $_REQUEST['desde'] === 'coordinacion')
            ? '?internalpage=single_stic_coordinacion' : '?internalpage=single_stic_pasar_lista');
    $html .= '<div class="pl-head"><a class="pl-back" href="' . esc_url($volverVacio) . '"'
        . ' aria-label="' . esc_attr__('Volver', 'sticpa') . '">' . sticpa_pl_icon('back') . '</a>'
        . '<div class="pl-head-titles"><div class="pl-title"><span class="pl-title-code">'
        . esc_html__('Lista de monitores', 'sticpa') . '</span></div>'
        . '<div class="pl-subtitle">' . esc_html($event['name']) . '</div></div></div>';
    $html .= '<p class="pl-hint">' . sticpa_pl_icon('info') . '<span>'
        . esc_html__('Este evento aún no tiene sesiones.', 'sticpa') . '</span></p>';
    $html .= sticpa_pl_crear_sesion_hoy_html('pl_monitores_hoy');
    return;
}

$regMap = sticpa_pl_event_registrations($objSCP, $event['id']);

// ---------------------------------------------------------------------------
// Guardado
// ---------------------------------------------------------------------------

$saved = null;
$saveProblems = array();
$savedOk = false;
// Guardado por la cola (stic-pasar-lista-envio.php): '' | 'cola' | 'fallo'.
$envio = '';
$envioApunte = null;
$envioNuevo = false;
$envioClave = sticpa_pl_envio_clave('monitores', array($session['id']));
$isPost = (isset($_SERVER['REQUEST_METHOD']) && strtoupper($_SERVER['REQUEST_METHOD']) === 'POST');
$marksRaw = isset($_POST['pl_marks']) ? (string) $_POST['pl_marks'] : '';

if (!empty($_POST['pl_action'])) {
    if (!isset($_POST['pl_nonce']) || !wp_verify_nonce($_POST['pl_nonce'], 'pl_monitores')) {
        sticpa_pl_log_save(array(
            'pantalla' => 'monitores', 'motivo' => 'nonce',
            'sesion' => $session['id'], 'marcas_post' => strlen($marksRaw),
        ));
        $html .= '<p class="pl-notice" data-pl-nonce-expired>' . sticpa_pl_icon('clock') . '<span>'
            . esc_html__('La sesión ha caducado. Vuelve a cargar la pantalla.', 'sticpa') . '</span></p>';
    } else {
        $marks = array();
        if (!empty($_POST['pl_marks'])) {
            $decoded = json_decode(wp_unslash($_POST['pl_marks']), true);
            if (is_array($decoded)) {
                foreach ($decoded as $cid => $st) {
                    $cid = sticpa_pl_safe_id($cid);
                    // Solo estados conocidos. El vacío se ignora: aquí no
                    // existe "sin marcar", y quien no venga marcado será verde.
                    if ($cid === '' || !sticpa_pl_is_state($st)) {
                        continue;
                    }
                    $marks[$cid] = $st;
                }
            }
        }
        // LOS MOTIVOS, como en la lista de los chavales: en su propio campo,
        // solo de monitores de ESTA lista y recortados a lo que cabe en el CRM.
        // La hoja siempre dejó escribirlos; hasta el 26/09/2026 no se mandaban
        // y se perdían sin avisar. En una reunión son justo lo que importa.
        $notes = array();
        if (!empty($_POST['pl_notes'])) {
            $decodedNotes = json_decode(wp_unslash($_POST['pl_notes']), true);
            if (is_array($decodedNotes)) {
                foreach ($decodedNotes as $cid => $txt) {
                    $cid = sticpa_pl_safe_id($cid);
                    if ($cid === '' || !is_string($txt)) {
                        continue;
                    }
                    $notes[$cid] = sanitize_textarea_field(mb_substr($txt, 0, 255));
                }
            }
        }
        $deLaLista = array();
        foreach ($monitors as $m) {
            $deLaLista[$m['id']] = true;
        }
        $notes = array_intersect_key($notes, $deLaLista);

        // POR LA COLA, como la app (24/12/2026). Se mandan las marcas
        // EFECTIVAS: quien no está marcado se guarda como «vino».
        $apunte = array(
            'eventId' => $event['id'],
            'marks' => sticpa_pl_monitors_efectivas($monitors, $marks),
            'notes' => $notes,
        );
        $apunte['counts'] = sticpa_pl_envio_counts($apunte['marks']);
        $lista = array();
        foreach ($apunte['marks'] as $cid => $st) {
            $lista[] = array('personId' => (string) $cid, 'mark' => $st, 'reason' => isset($notes[$cid]) ? $notes[$cid] : '');
        }
        $via = sticpa_pl_envio_mandar(
            $objSCP,
            $envioClave,
            'monitores',
            array('id' => $session['id']),
            array('kind' => $isReunion ? 'meeting' : 'weekly', 'marks' => $lista),
            $apunte
        );
        // Puede haber inscripciones nuevas (las del middleware incluidas).
        $regMap = sticpa_pl_event_registrations($objSCP, $event['id']);
        if ($via === 'cola') {
            $envio = 'cola';
            $envioApunte = $apunte;
            $envioNuevo = true;
            sticpa_pl_log_save(array(
                'pantalla' => 'monitores', 'motivo' => 'en_cola',
                'sesion' => $session['id'],
                'marcas_post' => strlen($marksRaw), 'marcas_usadas' => count($apunte['marks']),
            ));
        } elseif ($via === 'hecho') {
            $saved = sticpa_pl_envio_saved($apunte['counts'], $apunte['marks']);
            $saved['written'] = $apunte['marks'];
        } else {
            // `$regMap` vuelve con las inscripciones que se creen al guardar: la
            // relectura de más abajo las necesita, o daría por no guardado lo que
            // sí lo está (el fallo del 26/09/2026).
            $saved = sticpa_pl_save_monitors(
                $objSCP,
                $session['id'],
                $monitors,
                $marks,
                $regMap,
                $event['id'],
                isset($session['start']) ? (int) $session['start'] : 0,
                $notes
            );
            sticpa_pl_envio_borrar($envioClave);
        }
    }
} elseif ($isPost) {
    // Un POST sin acción: el mismo agujero que en la pantalla de participantes
    // (el botón deshabilitado antes de serializar). Aquí queda registrado.
    sticpa_pl_log_save(array(
        'pantalla' => 'monitores', 'motivo' => 'post_sin_accion',
        'sesion' => $session['id'], 'marcas_post' => strlen($marksRaw),
    ));
    $html .= '<p class="pl-notice pl-notice--error">' . sticpa_pl_icon('warn') . '<span>'
        . esc_html__('No se ha guardado: la petición llegó sin la orden de guardar. Vuelve a intentarlo.', 'sticpa')
        . '</span></p>';
}

// Sin guardar nada ahora, ¿queda un envío de antes subiendo o que falló?
if ($envio === '' && $saved === null) {
    $pendiente = sticpa_pl_envio_resolver($objSCP, $envioClave);
    if ($pendiente !== null && $pendiente['estado'] !== 'hecho') {
        $envio = $pendiente['estado'];
        $envioApunte = $pendiente;
    }
}

/* TANDA 3, y después del guardado a propósito: recolectar una lectura ANTES de
 * escribir dejaría en el memo la respuesta de antes de escribir, y la pantalla
 * enseñaría lo que había en vez de lo que acaba de guardarse. */
$seguimientoOn = apply_filters('sticpa_pl_avisos_seguimiento', true);
sticpa_pl_prime($objSCP, function () use ($objSCP, $session, $regMap, $sessions, $seguimientoOn, $saved) {
    sticpa_pl_session_attendances($objSCP, $session['id'], $regMap);
    if ($seguimientoOn) {
        sticpa_pl_attendances_for_sessions($objSCP, $sessions, $regMap);
    }
    // Y, si se acaba de guardar, la lista de monitores: el guardado vacía la
    // caché y salía SUELTA después de esta tanda, una espera más. Sin guardar
    // ya viene de la caché, y aquí solo se pediría dos veces.
    if (is_array($saved)) {
        sticpa_pl_all_listas_monitores($objSCP);
    }
});

$attendances = sticpa_pl_session_attendances($objSCP, $session['id'], $regMap);
// Lo mandado manda mientras el CRM no lo tenga (o si no ha entrado).
if ($envio !== '') {
    $attendances = sticpa_pl_envio_encima($attendances, $envioApunte);
}

/* EL SEGUIMIENTO, EN VERSIÓN MÍNIMA (plan 038 §4).
 *
 * En la ficha de un monitor se enseña el curso entero con sus cuadraditos. Aquí
 * se busca otra cosa: **a quién hay que mirar** de los treinta. Así que solo
 * sale una nota, en rojo y bajo el nombre, cuando algo no va —tres seguidas sin
 * venir, o menos del 60 %—, y quien va bien no lleva número. Una lista con
 * treinta porcentajes es una lista que nadie lee.
 *
 * Cuesta UNA consulta más, por rango de fechas y para todos a la vez, y viaja
 * en la misma tanda que la de arriba: ni un viaje más. Ninguna por monitor: si
 * aparece un 1+N aquí, el diseño está mal y hay que rehacerlo. */
$avisos = array();
$tracks = array();
if ($seguimientoOn) {
    $porPersona = array();
    foreach (sticpa_pl_attendances_for_sessions($objSCP, $sessions, $regMap) as $sid => $porContacto) {
        foreach ($porContacto as $cid => $att) {
            $porPersona[$cid][$sid] = isset($att['status']) ? (string) $att['status'] : '';
        }
    }
    foreach ($monitors as $m) {
        if (!empty($m['opcional']) || !empty($m['fuera_de_alcance'])) {
            continue;   // sin grupo de Pasar Lista, o de otro alcance: ni porcentaje ni aviso rojo
        }
        $marks = isset($porPersona[$m['id']]) ? $porPersona[$m['id']] : array();
        // El track entero, no solo el aviso: la fila enseña además el
        // porcentaje en pequeño, y calcularlo dos veces sería tirar el trabajo.
        $tracks[$m['id']] = sticpa_pl_att_track($sessions, $marks);
        $avisos[$m['id']] = sticpa_pl_seguimiento_aviso($tracks[$m['id']]);
    }
}

// La lista de monitores de esta sesión, releída del CRM. Se lee SIEMPRE (no
// solo tras guardar) para poder decir si ya estaba pasada: es la misma pregunta
// que contesta la pantalla de participantes, «¿la pasé o no?».
$listasMon = sticpa_pl_all_listas_monitores($objSCP);
$listaMon = isset($listasMon[$session['id']]) ? $listasMon[$session['id']] : null;

// La misma verificación por relectura que en participantes: las asistencias y,
// desde ahora, también la lista.
if (is_array($saved)) {
    $saveProblems = sticpa_pl_check_saved(
        isset($saved['written']) ? $saved['written'] : array(),
        $listaMon,
        $attendances,
        false,
        true
    );
    $savedOk = ((int) $saved['failed'] === 0 && empty($saveProblems));
    sticpa_pl_log_save(array(
        'pantalla' => 'monitores',
        'motivo' => $savedOk ? 'ok' : 'fallos',
        'sesion' => $session['id'],
        'marcas_post' => strlen($marksRaw),
        'marcas_usadas' => isset($saved['written']) ? count($saved['written']) : 0,
        'saved' => (int) $saved['saved'],
        'failed' => (int) $saved['failed'],
        'lista_id' => (string) $saved['lista_id'],
        'errores' => array_merge(
            isset($saved['errors']) ? (array) $saved['errors'] : array(),
            array_map(function ($p) { return array('paso' => 'relectura', 'error' => $p); }, $saveProblems)
        ),
    ));
}

// ---------------------------------------------------------------------------
// Pintado
// ---------------------------------------------------------------------------

// A esta lista se llega por dos puertas —Pasar lista y Coordinación— y se
// vuelve por la que se entró (`desde`, lista blanca de un solo valor).
$desdeCoord = (isset($_REQUEST['desde']) && $_REQUEST['desde'] === 'coordinacion');
$backUrl = $isReunion
    ? '?internalpage=single_stic_pasar_lista_reuniones' . ($desdeCoord ? '&desde=coordinacion' : '')
    : ($desdeCoord ? '?internalpage=single_stic_coordinacion' : '?internalpage=single_stic_pasar_lista');

$html .= '<div data-pl-marcar data-pl-monitores'
    . ($savedOk ? ' data-pl-saved-ok' : '')
    . ($envioNuevo ? ' data-pl-enviado' : '')
    . ($envio === 'cola' ? sticpa_pl_envio_attrs($envioClave) : '')
    . ' data-session="' . esc_attr($session['id']) . '"'
    . ' data-group="monitores"'
    . ' data-queue-label="' . esc_attr(($isReunion ? __('Reunión', 'sticpa') : __('Monitores', 'sticpa'))
        . ' · ' . sticpa_pl_session_short($session, true)) . '"'
    . ' data-msg-dirty="' . esc_attr__('Cambios sin guardar · los datos están solo en tu móvil', 'sticpa') . '"'
    . ' data-msg-draft="' . esc_attr__('Tienes marcas sin guardar de antes.', 'sticpa') . '"'
    . ' data-msg-offline="' . esc_attr__('Sin cobertura. Puedes marcar: se guardará en el móvil.', 'sticpa') . '"'
    . ' data-msg-queued="' . esc_attr__('Guardado en el móvil. Se enviará solo al volver la cobertura.', 'sticpa') . '"'
    . ' data-msg-sync="' . esc_attr__('Enviando lo que quedó pendiente…', 'sticpa') . '"'
    . ' data-msg-sent="' . esc_attr__('Lo pendiente ya está enviado.', 'sticpa') . '"'
    . ' data-msg-stuck="' . esc_attr__('No se ha podido enviar lo que quedó pendiente. Vuelve a marcar y guardar.', 'sticpa') . '"'
    . '>';

$html .= '<div class="pl-head">';
$html .= '<a class="pl-back" href="' . esc_url($backUrl) . '"'
    . ' aria-label="' . esc_attr__('Volver', 'sticpa') . '">' . sticpa_pl_icon('back') . '</a>';
$html .= '<div class="pl-head-titles">';
// El ALCANCE siempre en la cabecera (design.md §6.4), también cuando es la
// delegación entera: antes, quien coordinaba toda la delegación no veía nada y
// no había forma de saber de quién era la lista.
$scopeLabel = sticpa_pl_coord_scope_label($scopeVista);
if (!$isReunion && count($listasEtapa) > 1 && $etapaLista !== '') {
    // Con una lista por etapa, la cabecera dice de cuál es.
    $scopeLabel = $etapaLista;
}
if ($isReunion) {
    // En una reunión, lo que identifica la lista es su NOMBRE («Programación
    // del 2.º trimestre»): va de título, y la fecha y el alcance detrás. Aquí
    // no hay selector de día, así que la fecha no se puede quitar.
    $titulo = !empty($session['name']) ? $session['name'] : __('Reunión', 'sticpa');
    $html .= '<div class="pl-title"><span class="pl-title-code">' . esc_html($titulo) . '</span></div>';
    $subtitulo = sticpa_pl_session_label($session) . ' · ' . $scopeLabel;
} else {
    // El mismo nombre que la fila que la abre (plan 042, COO-9): «Monitores»
    // a secas era justo el nombre que confundía (§5 quater).
    $html .= '<div class="pl-title"><span class="pl-title-code">' . esc_html__('Lista de monitores', 'sticpa') . '</span>'
        . '<span class="pl-title-name">' . esc_html($scopeLabel) . '</span></div>';
    // El día ya lo dice el selector de al lado: el subtítulo cuenta a cuántos
    // hay que repasar, que es lo que no se ve sin bajar.
    $subtitulo = sprintf(
        /* translators: %d: cuántos monitores hay en la lista */
        _n('%d monitor', '%d monitores', count($monitors), 'sticpa'),
        count($monitors)
    );
}
$html .= '<div class="pl-subtitle">' . esc_html($subtitulo) . '</div>';
$html .= '</div>';
if (!$isReunion) {
    // El mismo desplegable nativo que la lista de participantes: la pregunta
    // "¿de qué día?" se contesta igual en las dos pantallas, y una interacción
    // que cambia de forma según la pantalla se aprende dos veces.
    $html .= sticpa_pl_session_select_html(
        $sessions,
        $session['id'],
        '',
        'single_stic_pasar_lista_monitores',
        array(),
        $etapaQuery . ($desdeCoord ? '&desde=coordinacion' : '')
    );
}
$html .= '</div>';

// El selector de etapa, solo si hay más de una lista (toda la delegación con
// MIC y COM en eventos separados). Cambiar de etapa es cambiar de evento: la
// sesión no viaja, cada lista abre en la suya.
if (!$isReunion && count($listasEtapa) > 1) {
    $html .= '<nav class="pl-etapa-tabs" aria-label="' . esc_attr__('Etapa', 'sticpa') . '">';
    foreach ($listasEtapa as $e => $ev) {
        $actual = ($e === $etapaLista);
        $html .= '<a class="pl-etapa-tab' . ($actual ? ' is-current' : '') . '"'
            . ' href="' . esc_url('?internalpage=single_stic_pasar_lista_monitores&etapa=' . rawurlencode($e)
                . ($desdeCoord ? '&desde=coordinacion' : '')) . '"'
            . ($actual ? ' aria-current="page"' : '') . '>' . esc_html($e) . '</a>';
    }
    $html .= '</nav>';
}

$html .= sticpa_pl_notice_html($pick);

// Si ya estaba pasada, se dice. Evita el «¿la pasé o no?» y el guardado doble.
if ($saved === null && $envio === '' && $listaMon !== null && $listaMon['estado'] !== '') {
    $html .= '<p class="pl-hint">' . sticpa_pl_icon('info') . '<span>' . esc_html(sprintf(
        /* translators: 1: cuántos vinieron, 2: cuántas faltas */
        __('Esta lista de monitores ya está pasada: %1$d vinieron, %2$d faltas. Si la cambias, se actualiza.', 'sticpa'),
        (int) $listaMon['n_asistieron'],
        (int) $listaMon['n_faltaron']
    )) . '</span></p>';
}

// El fallo, arriba y en su tarjeta; el éxito lo dice la barra de guardado,
// encima del botón (plan 042, PL-5).
$html .= sticpa_pl_save_result_html($saved, $saveProblems, $objSCP);

if (empty($monitors)) {
    $html .= '<p class="pl-hint">' . sticpa_pl_icon('info') . '<span>'
        . esc_html__('No hay monitores con relación vigente en los grupos de tu alcance.', 'sticpa')
        . '</span></p>';
    $html .= '</div>';
    return;
}

// La regla, dicha en la pantalla. Es lo contrario que en los chavales y quien
// entra por primera vez tiene que saberlo antes de guardar, no después.
$html .= '<p class="pl-hint pl-hint--rule">' . sticpa_pl_icon('info') . '<span>'
    . esc_html__('Están todos en verde. Marca solo a quien no vino.', 'sticpa')
    . '</span></p>';

$html .= '<form method="post" class="stic-loading-form" data-pl-form'
    . ' data-loading-text="' . esc_attr__('Guardando…', 'sticpa') . '">';
$html .= wp_nonce_field('pl_monitores', 'pl_nonce', true, false);
// La acción, también en un campo oculto: ver el comentario largo en la pantalla
// de participantes. Sin esto, un botón deshabilitado al enviar se traga la orden
// de guardar y no se escribe nada.
$html .= '<input type="hidden" name="pl_action" value="save" data-pl-action>';
$html .= '<input type="hidden" name="pl_marks" value="" data-pl-marks>';
// Los motivos de las faltas: el JS los recoge de las filas (`data-motive`).
$html .= '<input type="hidden" name="pl_notes" value="" data-pl-notes>';

/* POR ETAPA, Y LOS MIC PRIMERO.
 *
 * Una lista de treinta monitores seguidos no se lee: no se sabe dónde acaban
 * los del sábado de los pequeños y dónde empiezan los del COM. Se parte en las
 * mismas secciones que el árbol de grupos y con el mismo punto de color —rojo
 * para MIC, verde para COM—, que ya es el idioma de la aplicación.
 *
 * Dentro de cada sección, por CURSO: los de 4.º antes que los de 5.º, y a igual
 * curso por apellido. El orden lo pone sticpa_pl_monitors_of(); aquí solo se
 * reparte, así que el reparto no puede desordenarlo. */
$etapaDots = array('MIC' => 'var(--danger-color)', 'COM' => 'var(--success-color)', 'LC' => 'var(--primary-color)');

$porEtapa = array();
$deApoyo = array();
$deOtros = array();
foreach ($monitors as $m) {
    if (!empty($m['opcional'])) {
        // Aparte: Apoyo desplegado al final, y los demás plegados (abajo).
        if (sticpa_pl_grupo_es_apoyo(isset($m['grupo_fuera']) ? $m['grupo_fuera'] : '')) {
            $deApoyo[] = $m;
        } else {
            $deOtros[] = $m;
        }
        continue;
    }
    $etapa = (isset($m['etapa']) && $m['etapa'] !== '') ? $m['etapa'] : '?';
    $porEtapa[$etapa][] = $m;
}
// De joven a mayor (la fecha ya viene con la relación: ni una llamada más).
usort($deApoyo, 'sticpa_pl_cmp_joven_a_mayor');
usort($deOtros, 'sticpa_pl_cmp_joven_a_mayor');

/* QUIÉN FALTA DE CADA SECCIÓN, Y POR QUÉ.
 *
 * Un monitor que lleva grupo en DOS etapas sale una sola vez, en la del curso
 * más bajo — una fila, una marca; dos filas de la misma persona en una lista de
 * marcar acaban contradiciéndose. Pero entonces el coordinador que mira la
 * sección de COM no lo ve y da por hecho que no está.
 *
 * Y el caso peor: si TODOS los de una etapa están prestados, la sección
 * desaparecía entera y la pantalla decía, sin decirlo, «en COM no hay
 * monitores». Por eso los prestados se calculan ANTES de decidir qué secciones
 * se pintan: una sección con gente prestada se pinta igual, aunque no tenga ni
 * una fila propia, y CUENTA para decidir si hay que poner cabeceras. */
// Con una lista por etapa (06/12/2026), el prestado puede estar en OTRA lista:
// se mira entre todos, y se dice dónde sale. Solo las secciones de esta lista.
$deEstaLista = array();
foreach ($monitors as $m) {
    $deEstaLista[$m['id']] = true;
}
$seccionDeLaLista = function ($etapa) use ($isReunion, $listasEtapa, $events, $event) {
    if ($isReunion || count($listasEtapa) < 2 || $etapa === '?') {
        return true;
    }
    return isset($events[$etapa]) && $events[$etapa]['id'] === $event['id'];
};
$prestadosPor = array();
$prestadosFuera = array();
foreach (array('MIC', 'COM', 'LC', '?') as $etapa) {
    $prestadosPor[$etapa] = array();
    $prestadosFuera[$etapa] = array();
    if (!$seccionDeLaLista($etapa)) {
        continue;
    }
    foreach ($todosLosMonitores as $m) {
        if (empty($m['etapas']) || $m['etapa'] === $etapa) {
            continue;   // o no tiene etapas, o esta ES su sección
        }
        if (in_array($etapa, $m['etapas'], true)) {
            if (isset($deEstaLista[$m['id']])) {
                $prestadosPor[$etapa][] = $m['name'] . ' (' . $m['etapa'] . ')';
            } else {
                $prestadosFuera[$etapa][] = $m['name'] . ' (' . $m['etapa'] . ')';
            }
        }
    }
}

$conFilas = array();
foreach (array('MIC', 'COM', 'LC', '?') as $etapa) {
    if (!empty($porEtapa[$etapa]) || !empty($prestadosPor[$etapa]) || !empty($prestadosFuera[$etapa])) {
        $conFilas[] = $etapa;
    }
}

// Una sección sola no es una sección: si todo es de la misma etapa, la cabecera
// solo añadiría ruido.
$conSecciones = (count($conFilas) > 1);

foreach ($conFilas as $etapa) {
    $prestados = $prestadosPor[$etapa];
    if ($conSecciones) {
        $dot = isset($etapaDots[$etapa]) ? $etapaDots[$etapa] : 'var(--gray-300)';
        $titulo = ($etapa === '?') ? __('Sin etapa', 'sticpa') : $etapa;
        // La cuenta es de las filas PROPIAS. Una sección que solo tiene gente
        // prestada dice «0 monitores», que es la verdad: aquí no hay ninguno
        // que marcar, y la línea de debajo explica dónde están.
        $propios = isset($porEtapa[$etapa]) ? count($porEtapa[$etapa]) : 0;
        $html .= '<div class="pl-etapa-title">'
            . '<span class="pl-etapa-dot" style="background:' . esc_attr($dot) . '"></span>'
            . esc_html($titulo)
            . '<span class="pl-etapa-count">' . esc_html(sprintf(
                /* translators: %d: cuántos monitores hay en la etapa */
                _n('%d monitor', '%d monitores', $propios, 'sticpa'),
                $propios
            )) . '</span></div>';
    }

    if (!empty($prestados)) {
        $html .= '<p class="pl-hint pl-hint--rule"><span>' . esc_html(sprintf(
            /* translators: %s: lista de nombres con la etapa donde sí salen */
            _n(
                'También lleva grupo de esta etapa: %s. Sale una sola vez, en su otra sección.',
                'También llevan grupo de esta etapa: %s. Salen una sola vez, en su otra sección.',
                count($prestados),
                'sticpa'
            ),
            implode(', ', $prestados)
        )) . '</span></p>';
    }
    if (!empty($prestadosFuera[$etapa])) {
        $html .= '<p class="pl-hint pl-hint--rule"><span>' . esc_html(sprintf(
            /* translators: %s: lista de nombres con la etapa de la lista donde sí salen */
            _n(
                'También lleva grupo de esta etapa: %s. Se le pasa lista en la de su etapa.',
                'También llevan grupo de esta etapa: %s. Se les pasa lista en la de su etapa.',
                count($prestadosFuera[$etapa]),
                'sticpa'
            ),
            implode(', ', $prestadosFuera[$etapa])
        )) . '</span></p>';
    }

    if (empty($porEtapa[$etapa])) {
        continue;   // solo prestados: la nota de arriba ya lo ha dicho todo
    }

    $html .= '<div class="pl-list">';
    foreach ($porEtapa[$etapa] as $m) {
        // El estado del CRM si lo hay; si no, verde, que es el defecto de esta
        // pantalla y el que se va a escribir.
        $state = isset($attendances[$m['id']]['status']) && $attendances[$m['id']]['status'] !== ''
            ? $attendances[$m['id']]['status']
            : 'yes';
        // La línea de debajo dice de qué grupos es y de qué curso: es lo que
        // distingue a dos monitores con el mismo nombre de pila y lo que
        // explica por qué está en esta lista y en este sitio de ella.
        $sub = implode(' · ', $m['groups']);
        if (!empty($m['curso'])) {
            $sub = ($sub !== '') ? $sub . ' · ' . $m['curso'] : $m['curso'];
        }
        if (empty($m['groups'])) {
            // Monitor sin grupo de la delegación (un comodín «POR DEFINIR»):
            // sale para poder pasarle lista, y se dice qué le falta.
            $sub = __('Sin grupo asignado', 'sticpa');
        }
        $fichaUrl = !empty($m['fuera_de_alcance'])
            ? ''
            : '?internalpage=single_stic_pasar_lista_monitor&monitor=' . rawurlencode($m['id']);
        $aviso = isset($avisos[$m['id']]) ? $avisos[$m['id']] : '';
        $track = isset($tracks[$m['id']]) ? $tracks[$m['id']] : null;
        // El motivo que ya tuviera la asistencia, para que la hoja lo enseñe
        // al abrirse y la fila lo diga debajo del nombre.
        $motive = isset($attendances[$m['id']]['description']) ? (string) $attendances[$m['id']]['description'] : '';
        $html .= sticpa_pl_row_html($m, $state, 0, $fichaUrl, $sub, $motive, $aviso, $track, true);
    }
    $html .= '</div>';
}

/* APOYO Y OTROS MONITORES, AL FINAL. «-» por defecto: toca para anotar que
 * han venido (- → vino → no vino → -). Apoyo va desplegado, para todas las
 * coordinaciones; los de grupos que no pasan lista, plegados. */
$filaOpcional = function ($m) use ($attendances) {
    $state = isset($attendances[$m['id']]['status']) ? (string) $attendances[$m['id']]['status'] : '';
    $fuera = isset($m['grupo_fuera']) ? (string) $m['grupo_fuera'] : '';
    $sub = ($fuera !== '') ? $fuera : __('Sin grupo asignado', 'sticpa');
    $motive = isset($attendances[$m['id']]['description']) ? (string) $attendances[$m['id']]['description'] : '';
    return sticpa_pl_row_html(
        $m, $state, 0,
        !empty($m['fuera_de_alcance']) ? '' : '?internalpage=single_stic_pasar_lista_monitor&monitor=' . rawurlencode($m['id']),
        $sub, $motive, '', null, true, array(), true
    );
};
$pistaOpcional = '<p class="pl-hint pl-hint--rule"><span>'
    . esc_html($isReunion
        ? __('Puede que no les toque venir: salen con «-». Toca solo si han venido.', 'sticpa')
        : __('No se les pasa lista: salen con «-». Toca solo si han venido.', 'sticpa'))
    . '</span></p>';

if (!empty($deApoyo)) {
    $html .= '<div class="pl-etapa-title">'
        . '<span class="pl-etapa-dot" style="background:var(--gray-300)"></span>'
        . esc_html__('Apoyo', 'sticpa')
        . '<span class="pl-etapa-count">' . esc_html(sprintf(
            /* translators: %d: cuántos monitores de apoyo hay */
            _n('%d monitor', '%d monitores', count($deApoyo), 'sticpa'),
            count($deApoyo)
        )) . '</span></div>';
    $html .= $pistaOpcional;
    $html .= '<div class="pl-list">';
    foreach ($deApoyo as $m) {
        $html .= $filaOpcional($m);
    }
    $html .= '</div>';
}

if (!empty($deOtros)) {
    $html .= '<details class="pl-fold pl-evmon">'
        . '<summary class="pl-fold-sum pl-evmon-sum">'
        . '<span class="pl-evmon-tit">' . esc_html__('Otros monitores', 'sticpa') . '</span>'
        . '<span class="pl-etapa-count">' . esc_html(count($deOtros)) . '</span></summary>';
    $html .= $pistaOpcional;
    $html .= '<div class="pl-list">';
    foreach ($deOtros as $m) {
        $html .= $filaOpcional($m);
    }
    $html .= '</div></details>';
}

$html .= sticpa_pl_legend_html(true);

$html .= '<div class="pl-savebar">';
$html .= sticpa_pl_savebar_status_html(
    $saved,
    $savedOk,
    ($savedOk && isset($saved['counts'])) ? sticpa_pl_mon_saved_summary($saved['counts']) : '',
    $envio
);
// Los contadores se anuncian al cambiar (plan 042, PL-11): con lector de
// pantalla, tocar una fila no decía nada.
$html .= '<div class="pl-counts" aria-live="polite" aria-atomic="true">';
$html .= '<span class="pl-count"><span class="pl-count-dot pl-count-dot--yes"></span>'
    . '<span data-pl-count-yes>0</span>&nbsp;<span data-pl-word="yes"'
    . ' data-one="' . esc_attr__('vino', 'sticpa') . '" data-many="' . esc_attr__('vinieron', 'sticpa') . '">'
    . esc_html__('vinieron', 'sticpa') . '</span></span>';
$html .= '<span class="pl-count"><span class="pl-count-dot pl-count-dot--no"></span>'
    . '<span data-pl-count-no>0</span>&nbsp;<span data-pl-word="no"'
    . ' data-one="' . esc_attr__('falta', 'sticpa') . '" data-many="' . esc_attr__('faltas', 'sticpa') . '">'
    . esc_html__('faltas', 'sticpa') . '</span></span>';
$html .= '</div>';
$html .= '<button type="submit" name="pl_action" value="save" class="pl-save' . ($savedOk || $envio === 'cola' ? ' is-saved' : '') . '" data-pl-save'
    . ' data-label-sent="' . esc_attr__('Enviada ✓', 'sticpa') . '"'
    . ' data-label-full="' . esc_attr__('Guardar', 'sticpa') . '"'
    . ' data-label-partial="' . esc_attr__('Guardar', 'sticpa') . '"'
    . ' data-label-saved="' . esc_attr__('Guardada ✓', 'sticpa') . '"'
    . ' data-label-saving="' . esc_attr__('Guardando…', 'sticpa') . '">'
    . ($savedOk ? esc_html__('Guardada ✓', 'sticpa') : ($envio === 'cola' ? esc_html__('Enviada ✓', 'sticpa') : esc_html__('Guardar', 'sticpa'))) . '</button>';
$html .= '</div>';

$html .= '</form>';
$html .= sticpa_pl_sheet_html(sticpa_pl_session_label($session));
$html .= '</div>';
