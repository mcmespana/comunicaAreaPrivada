<?php
/**
 * PASAR LISTA — marcar asistencia de un grupo en una sesión.
 * ----------------------------------------------------------------------------
 * La pantalla que importa. Se llega con ?grupo=<id> y, opcionalmente,
 * ?sesion=<id>; si no se dice la sesión, la elige sticpa_pl_pick_session().
 *
 * Tres consultas y ya está: las personas del grupo, las asistencias de la
 * sesión y la lista del grupo. Marcar no consulta nada: todo pasa en el
 * navegador hasta que se pulsa Guardar, y entonces se manda de una vez.
 *
 * Un monitor puede pasar lista de CUALQUIER grupo de su delegación, no solo del
 * suyo: a veces uno no está y le cubre otro, y esa es la realidad de un sábado.
 * El límite es la delegación, que la pone el CRM con su grupo de seguridad.
 *
 * Diseño: docs/comunica/PASAR-LISTA.md §6.3
 */

if (!defined('ABSPATH')) {
    exit;
}

$pageSettings['fileName'] = basename(__FILE__, ".php");

// El botón de refrescar de la cabecera. Tiene que ir ANTES de la primera
// lectura: si no, se pinta con la caché vieja y hay que pulsarlo dos veces.
sticpa_pl_maybe_refresh($objSCP);

$groupId = isset($_REQUEST['grupo']) ? sticpa_pl_safe_id($_REQUEST['grupo']) : '';
$sessionId = isset($_REQUEST['sesion']) ? sticpa_pl_safe_id($_REQUEST['sesion']) : '';

// TANDA 1: lo que no depende de nada. Estas cuatro consultas iban en fila y
// eran cuatro viajes de ida y vuelta al CRM; ahora salen juntas. Si el hosting
// no puede paralelizar, esto no hace nada y todo sigue igual.
sticpa_pl_prime($objSCP, function () use ($objSCP, $groupId) {
    sticpa_pl_groups($objSCP);              // los grupos de la delegación
    sticpa_pl_all_relationships($objSCP);   // y su gente (la usa group_people)
    sticpa_pl_etapa_events($objSCP);        // los eventos por etapa
    sticpa_pl_all_listas($objSCP);          // las listas ya pasadas
    sticpa_pl_marcas_ocultas($objSCP);      // las marcas que no puede ver
});

$groups = sticpa_pl_groups($objSCP);
// Un grupo de otra de sus delegaciones (quien colabora con dos): se pasa a ella.
// Solo cuando no está en esta, así que lo normal no cuesta ninguna consulta.
if ($groupId !== '' && !isset($groups[$groupId]) && sticpa_pl_follow_group_delegation($objSCP, $groupId)) {
    $groups = sticpa_pl_groups($objSCP);
}

if ($groupId === '' || !isset($groups[$groupId])) {
    // Sin grupo válido no se enseña una pantalla a medias: se manda al árbol.
    $html .= '<div class="stic-entry-header"><h3>' . esc_html__('Pasar lista', 'sticpa') . '</h3></div>';
    $html .= '<p class="pl-hint">' . sticpa_pl_icon('info') . '<span>'
        . esc_html__('Elige un grupo para pasar lista.', 'sticpa') . '</span></p>';
    $html .= '<p><a class="pl-session-pick" href="?internalpage=single_stic_pasar_lista_grupos">'
        . esc_html__('Ver los grupos', 'sticpa') . '</a></p>';
    return;
}

$group = $groups[$groupId];
$etapa = sticpa_pl_group_etapa($group['level']);
$events = sticpa_pl_etapa_events($objSCP);
$event = isset($events[$etapa]) ? $events[$etapa] : null;

if ($event === null) {
    // El evento de la etapa no existe o no sigue la convención de nombres. Se
    // dice en claro: callarlo deja al monitor mirando una lista vacía sin saber
    // que el problema está en el CRM y no en él.
    $html .= '<div class="stic-entry-header"><h3>' . esc_html($group['code']) . '</h3></div>';
    $html .= '<p class="pl-notice">' . sticpa_pl_icon('clock') . '<span>'
        . esc_html__('Este grupo no tiene evento de sesiones semanales en el curso actual. Avisa a coordinación.', 'sticpa')
        . '</span></p>';
    return;
}

// «Crear la sesión de hoy» (16/10/2026): antes de la tanda, que así ya lee la
// sesión nueva. Solo se ofrece cuando el evento no tiene ninguna (abajo).
$creada = sticpa_pl_crear_sesion_hoy_post($objSCP, $event, 'pl_marcar_hoy');
if ($creada !== null) {
    $sessionId = $creada['id'];
}

// TANDA 2: las dos que necesitaban saber de qué evento hablamos.
sticpa_pl_prime($objSCP, function () use ($objSCP, $event) {
    sticpa_pl_event_sessions($objSCP, $event['id']);
    sticpa_pl_event_registrations($objSCP, $event['id']);
});

$sessions = sticpa_pl_event_sessions($objSCP, $event['id']);

// Qué sesión se marca: la pedida, o la que toca según la regla.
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
    $html .= '<div class="stic-entry-header"><h3>' . esc_html($group['code']) . '</h3></div>';
    $html .= '<p class="pl-hint">' . sticpa_pl_icon('info') . '<span>'
        . esc_html__('Este evento aún no tiene sesiones.', 'sticpa') . '</span></p>';
    $html .= sticpa_pl_crear_sesion_hoy_html('pl_marcar_hoy');
    return;
}

$people = sticpa_pl_group_people($objSCP, $groupId);
$regMap = sticpa_pl_event_registrations($objSCP, $event['id']);

// ---------------------------------------------------------------------------
// Guardado
// ---------------------------------------------------------------------------

$saved = null;
$saveProblems = array();
$savedOk = false;
$marks = array();
$notes = array();
$omitida = false;
// Guardado por la cola (stic-pasar-lista-envio.php): '' | 'cola' | 'fallo', y
// lo que se mandó, para pintarlo mientras el CRM no lo tenga.
$envio = '';
$envioApunte = null;
$envioNuevo = false;
$envioClave = sticpa_pl_envio_clave('grupo', array($session['id'], $groupId));
$isPost = (isset($_SERVER['REQUEST_METHOD']) && strtoupper($_SERVER['REQUEST_METHOD']) === 'POST');
$marksRaw = isset($_POST['pl_marks']) ? (string) $_POST['pl_marks'] : '';

if (!empty($_POST['pl_action'])) {
    // El nonce evita que un enlace de fuera escriba asistencias en nombre del
    // monitor conectado. Sin esto, un GET disfrazado bastaría.
    if (!isset($_POST['pl_nonce']) || !wp_verify_nonce($_POST['pl_nonce'], 'pl_save_' . $groupId)) {
        // Se registra: «caducada» y «no llegó» se confunden desde fuera, y esta
        // rama no escribe nada en el CRM.
        sticpa_pl_log_save(array(
            'pantalla' => 'marcar', 'motivo' => 'nonce',
            'grupo' => $groupId, 'sesion' => $session['id'],
            'marcas_post' => strlen($marksRaw),
        ));
        // `data-pl-nonce-expired`: la señal con la que el reenvío de la cola
        // sabe que puede reintentar con el nonce nuevo de esta misma pantalla
        // (plan 042, PL-9).
        $html .= '<p class="pl-notice" data-pl-nonce-expired>' . sticpa_pl_icon('clock') . '<span>'
            . esc_html__('La sesión ha caducado. Vuelve a cargar la pantalla.', 'sticpa') . '</span></p>';
    } else {
        if (!empty($_POST['pl_marks'])) {
            $decoded = json_decode(wp_unslash($_POST['pl_marks']), true);
            if (is_array($decoded)) {
                foreach ($decoded as $cid => $st) {
                    // Solo personas de ESTE grupo y estados que conocemos: lo
                    // que venga del navegador no manda sobre el CRM.
                    $cid = sticpa_pl_safe_id($cid);
                    if ($cid === '' || !sticpa_pl_is_state($st)) {
                        continue;
                    }
                    $marks[$cid] = $st;
                }
            }
        }
        // Los motivos viajan en su propio campo. Se sanean igual que las marcas:
        // solo gente de ESTE grupo, y recortado a lo que cabe en el CRM.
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

        $allowed = array();
        foreach ($people['participants'] as $p) {
            $allowed[$p['id']] = true;
        }
        $marks = array_intersect_key($marks, $allowed);
        $notes = array_intersect_key($notes, $allowed);

        $omitida = ($_POST['pl_action'] === 'skip');

        // GUARDAR SIN NADA MARCADO NO ESCRIBE NADA. Antes escribia la lista con
        // «0 vinieron, 0 ausencias», o sea afirmaba en el CRM que la lista de
        // ese sabado esta pasada y que no vino nadie. Un roce en el boton
        // dejaba un dato falso que nadie iba a revisar.
        //
        // «Sin registro» (skip) si escribe con cero marcas: ahi el cero es la
        // afirmacion, no un descuido.
        if (!$omitida && empty($marks)) {
            // Y se apunta CON el tamaño del campo crudo: si venía lleno y aquí
            // está vacío, el problema es el filtrado (ids que no cuadran), no
            // que el monitor no marcara. Son dos bugs distintos y desde fuera
            // se ven igual.
            sticpa_pl_log_save(array(
                'pantalla' => 'marcar', 'motivo' => 'sin_marcas',
                'grupo' => $groupId, 'sesion' => $session['id'],
                'marcas_post' => strlen($marksRaw),
                'marcas_usadas' => 0,
                'errores' => array(array(
                    'paso' => 'filtrado',
                    'error' => 'participantes en pantalla: ' . count($people['participants']),
                )),
            ));
            $html .= '<p class="pl-notice">' . sticpa_pl_icon('info') . '<span>'
                . esc_html__('No has marcado a nadie, así que no se ha guardado nada. Marca al menos a una persona, o usa «Sin registro» si no hubo sesión.', 'sticpa')
                . '</span></p>';
        } else {
            // POR LA COLA, como la app (24/12/2026): el middleware contesta en
            // un par de segundos. El motivo va para cada marca, vacío incluido:
            // vacío es «borrado», y sin mandarlo se quedaría el de antes.
            $apunte = array(
                'eventId' => $event['id'],
                'marks' => $omitida ? array() : $marks,
                'notes' => $omitida ? array() : $notes,
                'omitida' => $omitida,
            );
            $apunte['counts'] = sticpa_pl_envio_counts($apunte['marks']);
            $motivos = array();
            foreach ($apunte['marks'] as $cid => $st) {
                $motivos[$cid] = isset($notes[$cid]) ? $notes[$cid] : '';
            }
            $via = sticpa_pl_envio_mandar(
                $objSCP,
                $envioClave,
                'grupo',
                array('sid' => $session['id'], 'gid' => $groupId),
                array('action' => $omitida ? 'skip' : 'save', 'marks' => (object) $apunte['marks'], 'notes' => (object) $motivos),
                $apunte
            );
            // Puede haber inscripciones nuevas (las del middleware incluidas).
            $regMap = sticpa_pl_event_registrations($objSCP, $event['id']);
            if ($via === 'cola') {
                $envio = 'cola';
                $envioApunte = $apunte;
                $envioNuevo = true;
                sticpa_pl_log_save(array(
                    'pantalla' => 'marcar', 'motivo' => 'en_cola',
                    'grupo' => $groupId, 'sesion' => $session['id'],
                    'marcas_post' => strlen($marksRaw), 'marcas_usadas' => count($marks),
                ));
            } elseif ($via === 'hecho') {
                $saved = sticpa_pl_envio_saved($apunte['counts'], $apunte['marks']);
            } else {
                // El evento y la hora de la sesión viajan al guardado: sin ellos
                // una asistencia nueva nace sin inscripción y sin fecha, que es
                // como se llenó el CRM de «Unknown - Unknown».
                $saved = sticpa_pl_save(
                    $objSCP,
                    $session['id'],
                    $groupId,
                    $marks,
                    $omitida,
                    $regMap,
                    $notes,
                    $event['id'],
                    isset($session['start']) ? (int) $session['start'] : 0
                );
                sticpa_pl_envio_borrar($envioClave);
            }
        }
    }
} elseif ($isPost) {
    // UN POST SIN ACCIÓN. Aquí vivía EL bug: el JS deshabilitaba el botón de
    // enviar dentro del propio manejador de `submit`, y un control
    // deshabilitado NO se serializa — así que `pl_action` no llegaba, PHP se
    // saltaba el guardado entero y la pantalla no decía nada. Ahora la acción
    // viaja además en un campo oculto, pero si volviera a pasar, se ve aquí.
    sticpa_pl_log_save(array(
        'pantalla' => 'marcar', 'motivo' => 'post_sin_accion',
        'grupo' => $groupId, 'sesion' => $session['id'],
        'marcas_post' => strlen($marksRaw),
    ));
    $html .= '<p class="pl-notice pl-notice--error">' . sticpa_pl_icon('warn') . '<span>'
        . esc_html__('No se ha guardado: la petición llegó sin la orden de guardar. Vuelve a intentarlo.', 'sticpa')
        . '</span></p>';
}

// ---------------------------------------------------------------------------
// Estado actual
// ---------------------------------------------------------------------------

// Sin guardar nada ahora, ¿queda un envío de antes subiendo o que falló?
if ($envio === '' && $saved === null) {
    $pendiente = sticpa_pl_envio_resolver($objSCP, $envioClave);
    if ($pendiente !== null && $pendiente['estado'] !== 'hecho') {
        $envio = $pendiente['estado'];
        $envioApunte = $pendiente;
    }
}

/* TANDA 3: las lecturas del estado, juntas (plan 042, VEL-2, 09/10/2026).
 *
 * Las asistencias de la sesión y las rachas son independientes —las dos solo
 * necesitan `$sessions` y `$regMap`— y salían en fila. Después de GUARDAR era
 * peor: se tira la caché de estado y la misma pantalla releía en fila
 * asistencias, listas y rachas, con el monitor mirando la rueda. Ahora van en
 * una tanda, y las listas solo cuando se acaba de guardar (sin guardar ya
 * vienen en la tanda 1). Medido con el doble de los tests: abrir marcar con el
 * estado caducado, de 3 a 2 esperas; guardar, de 6 a 4 (y de 8 a 6 sin los
 * enlaces anidados).
 *
 * Hasta el 09/10 aquí ponía «MEDIDO Y DESCARTADO»: el respaldo de las
 * asistencias salía igual después de la tanda y se pagaban las dos cosas. Eso
 * dejó de ser cierto el 26/09 (`a9e6634`), cuando el respaldo pasó a salir SOLO
 * si el CRM falla o devuelve asistencias sin inscripción. La verificación del
 * plan 033 (releer el CRM tras guardar) se mantiene entera: solo cambia que las
 * tres lecturas se esperan una vez. */
sticpa_pl_prime($objSCP, function () use ($objSCP, $session, $sessions, $regMap, $groupId, $saved) {
    sticpa_pl_session_attendances($objSCP, $session['id'], $regMap);
    sticpa_pl_group_streaks($objSCP, $sessions, $session['id'], $regMap);
    if (is_array($saved)) {
        sticpa_pl_all_listas($objSCP);
    }
});
$attendances = sticpa_pl_session_attendances($objSCP, $session['id'], $regMap);
$lista = sticpa_pl_lista($objSCP, $session['id'], $groupId);

// El aviso de ausencias seguidas, que es lo que convierte la lista en algo más
// que un registro: tres faltas seguidas merecen una llamada a casa, y quien lo
// tiene que saber es el monitor que está marcando.
//
// Se calcula con las asistencias de las ÚLTIMAS `umbral` sesiones celebradas
// —tres consultas, no una por participante— y el resultado se cachea con el TTL
// de estado, así que solo la primera carga las paga. Más atrás no hace falta
// mirar: el aviso salta AL llegar al umbral, y decir "5 seguidas" en vez de
// "3 seguidas" no cambia lo que hay que hacer.
$streaks = sticpa_pl_group_streaks($objSCP, $sessions, $session['id'], $regMap);

// Lo mandado manda mientras el CRM no lo tenga (o si no ha entrado).
if ($envio !== '') {
    $attendances = sticpa_pl_envio_encima($attendances, $envioApunte);
}

// ¿DE VERDAD SE HA GUARDADO? Se comprueba releyendo el CRM, que es lo que
// acaba de hacerse arriba (la caché de estado se invalida al guardar). No
// cuesta ninguna llamada extra y convierte «Lista guardada» en un hecho
// verificado en vez de una suposición.
if (is_array($saved)) {
    $saveProblems = sticpa_pl_check_saved($marks, $lista, $attendances, $omitida);
    $savedOk = ((int) $saved['failed'] === 0 && empty($saveProblems));
    sticpa_pl_log_save(array(
        'pantalla' => 'marcar',
        'motivo' => $savedOk ? 'ok' : ($omitida ? 'sin_registro_con_fallos' : 'fallos'),
        'grupo' => $groupId, 'sesion' => $session['id'],
        'marcas_post' => strlen($marksRaw),
        'marcas_usadas' => count($marks),
        'saved' => (int) $saved['saved'],
        'failed' => (int) $saved['failed'],
        'lista_id' => (string) $saved['lista_id'],
        'errores' => array_merge(
            isset($saved['errors']) ? (array) $saved['errors'] : array(),
            array_map(function ($p) { return array('paso' => 'relectura', 'error' => $p); }, $saveProblems)
        ),
    ));
}

$monitorNames = array();
foreach ($people['monitors'] as $m) {
    $monitorNames[] = $m['name'];
}

// ---------------------------------------------------------------------------
// Pintado
// ---------------------------------------------------------------------------

$html .= '<div data-pl-marcar'
    // La señal de «guardado de verdad». El JS solo tira el borrador del móvil
    // cuando la ve: antes lo borraba al enviar, así que un guardado fallido se
    // llevaba por delante las marcas del monitor.
    . ($savedOk ? ' data-pl-saved-ok' : '')
    // Mandada a la cola ahora mismo: el móvil ya puede soltar su copia.
    . ($envioNuevo ? ' data-pl-enviado' : '')
    . ($envio === 'cola' ? sticpa_pl_envio_attrs($envioClave) : '')
    . ' data-session="' . esc_attr($session['id']) . '"'
    . ' data-group="' . esc_attr($groupId) . '"'
    // Qué lista es, para decirlo fuera de esta pantalla si se queda en la cola
    // del móvil («C1 · 15 nov»), plan 042 PL-9.
    . ' data-queue-label="' . esc_attr($group['code'] . ' · ' . sticpa_pl_session_short($session, true)) . '"'
    . ' data-msg-dirty="' . esc_attr__('Cambios sin guardar · los datos están solo en tu móvil', 'sticpa') . '"'
    . ' data-msg-draft="' . esc_attr__('Tienes marcas sin guardar de antes.', 'sticpa') . '"'
    . ' data-msg-offline="' . esc_attr__('Sin cobertura. Puedes marcar: se guardará en el móvil.', 'sticpa') . '"'
    . ' data-msg-queued="' . esc_attr__('Guardado en el móvil. Se enviará solo al volver la cobertura.', 'sticpa') . '"'
    . ' data-msg-sync="' . esc_attr__('Enviando lo que quedó pendiente…', 'sticpa') . '"'
    . ' data-msg-sent="' . esc_attr__('Lo pendiente ya está enviado.', 'sticpa') . '"'
    . ' data-msg-stuck="' . esc_attr__('No se ha podido enviar lo que quedó pendiente. Vuelve a marcar y guardar.', 'sticpa') . '"'
    . '>';

// Cabecera: grupo, monitores y selector de sesión.
// Abierta desde el Resumen, la flecha vuelve al Resumen, donde se estaban
// repasando huecos, y no al árbol de grupos (plan 042, COO-3). El formulario se
// envía a la misma URL, así que el origen sobrevive al guardado.
$volverA = sticpa_pl_desde_url(isset($_REQUEST['desde']) && strpos((string) $_REQUEST['desde'], 'resumen') === 0 ? $_REQUEST['desde'] : '');
$html .= '<div class="pl-head">';
$html .= '<a class="pl-back" href="' . ($volverA !== '' ? esc_attr($volverA) : '?internalpage=single_stic_pasar_lista_grupos') . '"'
    . ' aria-label="' . esc_attr($volverA !== '' ? __('Volver al resumen de grupos', 'sticpa') : __('Volver a los grupos', 'sticpa')) . '">'
    . sticpa_pl_icon('back') . '</a>';
$html .= '<div class="pl-head-titles">';
$html .= '<div class="pl-title"><span class="pl-title-code">' . esc_html($group['code']) . '</span>';
if ($group['name'] !== '') {
    $html .= '<span class="pl-title-name">' . esc_html($group['name']) . '</span>';
}
$html .= '</div>';
$sub = array();
if (!empty($monitorNames)) {
    $sub[] = implode(', ', $monitorNames);
}
$sub[] = sprintf(
    /* translators: %d: número de participantes del grupo */
    _n('%d chavalín', '%d chavalines', count($people['participants']), 'sticpa'),
    count($people['participants'])
);
$html .= '<div class="pl-subtitle">' . esc_html(implode(' · ', $sub)) . '</div>';
$html .= '</div>';
// El selector de sesión es un desplegable NATIVO aquí mismo, no un viaje a otra
// pantalla: en el móvil es una rueda a pulgar y ahorra tres toques por lista de
// otro día. Cada opción dice si esa lista está pasada, falta o es «sin
// registro» (plan 042, PL-8), con las listas que ya están cargadas: cero
// llamadas. El historial entero sigue en su pantalla, enlazado bajo la leyenda.
$selectMarks = array();
foreach (sticpa_pl_listas_by_session($objSCP, $sessions, count($sessions)) as $sid => $cell) {
    $l = isset($cell['listas'][$groupId]) ? $cell['listas'][$groupId] : null;
    $selectMarks[$sid] = sticpa_pl_list_mark(($l !== null) ? (string) $l['estado'] : '', $cell['session']['start']);
}
$html .= sticpa_pl_session_select_html($sessions, $session['id'], $groupId, 'single_stic_pasar_lista_marcar', $selectMarks);
$html .= '</div>';

// Aviso de por qué esta sesión (solo si hay algo que decir).
$html .= sticpa_pl_notice_html($pick);

// El FALLO del guardado, contrastado con lo que dice el CRM al releerlo. El
// éxito no se pinta aquí: lo dice la barra de guardado (plan 042, PL-5).
$html .= sticpa_pl_save_result_html($saved, $saveProblems, $objSCP);
if ($savedOk || $envio === 'cola') {
    $html .= sticpa_pl_next_steps_html($groupId);
}

// Si la lista ya está pasada, se dice: evita el "¿la pasé o no?".
if ($envio === '' && $lista !== null && $lista['estado'] !== '') {
    $estados = sticpa_pl_lista_estados();
    $txt = ($lista['estado'] === $estados['omitida'])
        ? __('Esta sesión está marcada como «sin registro».', 'sticpa')
        : __('Esta lista ya está pasada. Si la cambias, se actualiza.', 'sticpa');
    $html .= '<p class="pl-hint">' . sticpa_pl_icon('info') . '<span>' . esc_html($txt) . '</span></p>';
}

if (empty($people['participants'])) {
    // Sin hablar de CRM (plan 042, PL-10): quien lee esto es un monitor, que
    // no tiene CRM, y el caso de siempre es el 1 de septiembre, cuando las
    // relaciones del curso se cierran. Lo mismo que ya dice Mis grupos.
    $html .= '<p class="pl-hint">' . sticpa_pl_icon('info') . '<span>'
        . esc_html__('Este grupo no tiene a nadie apuntado este curso todavía. Suele pasar al empezar el curso: avisa a coordinación.', 'sticpa')
        . '</span></p>';
    // Y una salida: el caso normal es que coordinación acabe de arreglar la
    // relación y haga falta volver a preguntar. Sin este enlace hay que salir a
    // la portada, refrescar allí y volver a entrar — o esperar a que caduque la
    // caché. El texto es neutro: «Ya lo he arreglado» solo lo podía decir
    // coordinación.
    $html .= '<p><a class="pl-session-pick" href="?internalpage=single_stic_pasar_lista_marcar&grupo='
        . rawurlencode($groupId) . '&sesion=' . rawurlencode($session['id']) . '&refrescar=1">'
        . sticpa_pl_icon('refresh') . '<span>'
        . esc_html__('Volver a mirar', 'sticpa') . '</span></a></p>';
    $html .= '</div>';
    return;
}

// `stic-loading-form` es lo que hace que js/stic-ui.js pinte el overlay de
// carga al enviar: entre el tap y el primer pintado está toda la ida y vuelta
// al CRM, y sin señal la lectura es "no ha hecho nada" y se toca otra vez.
$html .= '<form method="post" class="stic-loading-form" data-pl-form'
    . ' data-loading-text="' . esc_attr__('Guardando la lista…', 'sticpa') . '"'
    . ' data-loading-sub="' . esc_attr__('Un momento', 'sticpa') . '">';
$html .= wp_nonce_field('pl_save_' . $groupId, 'pl_nonce', true, false);
// LA ACCIÓN, EN UN CAMPO OCULTO. Los botones siguen llevando `name="pl_action"`
// (sin JS son los que distinguen guardar de «sin registro», y ahí manda el
// último valor que llega, que es el del botón pulsado), pero un campo oculto
// garantiza que la orden llegue SIEMPRE, aunque el botón esté deshabilitado en
// el momento de serializar. Eso es lo que hacía que no se guardara nada.
$html .= '<input type="hidden" name="pl_action" value="save" data-pl-action>';
$html .= '<input type="hidden" name="pl_marks" value="" data-pl-marks>';
$html .= '<input type="hidden" name="pl_notes" value="" data-pl-notes>';

// "Sin registro": cubre "no hubo reunión" y "se me olvidó y ya no me acuerdo".
// Un monitor honesto necesita poder cerrar el aviso sin inventarse datos.
//
// ARRIBA, PEQUEÑO Y CON CONFIRMACIÓN (plan 042, PL-1). Vivía al final de la
// lista, a 30 px de «Guardar», sin confirmar: un roce del pulgar tiraba las
// marcas recién puestas (con «sin registro» no se escribe ninguna asistencia),
// el JS borraba el borrador porque el guardado «había ido bien» y, si la lista
// ya estaba pasada, la reescribía como «No hubo» con 0/0. Se decide ANTES de
// marcar, así que va bajo la cabecera; y en una lista ya pasada (o ya «sin
// registro») no se pinta: pasar de pasada a omitida no es un caso real, y si
// alguna vez lo es se hace desde el CRM. El texto de la confirmación lo cambia
// el JS en cuanto hay alguna marca en pantalla (`data-confirm-marks`).
if ($envio !== 'cola' && ($lista === null || $lista['estado'] === '')) {
    $html .= '<button type="submit" name="pl_action" value="skip" class="pl-skip"'
        . ' data-pl-skip'
        . ' data-pl-confirm="' . esc_attr__('¿No hubo sesión con este grupo ese día? La lista se queda como «sin registro» y se deja de avisar.', 'sticpa') . '"'
        . ' data-confirm-empty="' . esc_attr__('¿No hubo sesión con este grupo ese día? La lista se queda como «sin registro» y se deja de avisar.', 'sticpa') . '"'
        . ' data-confirm-marks="' . esc_attr__('Se quedará como «sin registro» y no se guardará ninguna de las marcas que has puesto. ¿Seguro?', 'sticpa') . '">'
        . sticpa_pl_icon('skip')
        . '<span class="pl-skip-q">' . esc_html__('¿No hubo sesión?', 'sticpa') . '</span>'
        . '<span class="pl-skip-a">' . esc_html__('Sin registro', 'sticpa') . '</span></button>';
}

// "Han venido todos": desmarcar dos ausentes es más rápido que marcar diez.
// Solo rellena lo que está SIN MARCAR (plan 042, PL-2): mucha gente marca
// primero a los que faltan y luego «el resto, todos», y ese orden borraba en
// silencio las faltas y las justificadas. Con alguna marca puesta el JS
// cambia el texto a «El resto ha venido (N)» y lo apaga cuando N = 0.
$html .= '<button type="button" class="pl-all-present" data-pl-all-present'
    . ' data-label-all="' . esc_attr__('Han venido todos', 'sticpa') . '"'
    /* translators: {n}: cuántas personas quedan sin marcar */
    . ' data-label-rest="' . esc_attr__('El resto ha venido ({n})', 'sticpa') . '">'
    . sticpa_pl_glyph('check') . '<span data-pl-all-label>' . esc_html__('Han venido todos', 'sticpa') . '</span></button>';

$html .= '<div class="pl-list">';
foreach ($people['participants'] as $p) {
    $state = isset($attendances[$p['id']]['status']) ? $attendances[$p['id']]['status'] : '';
    $streak = isset($streaks[$p['id']]) ? (int) $streaks[$p['id']] : 0;
    // La sesión viaja con el enlace: un aviso puesto desde la ficha un sábado
    // es un aviso DE ese sábado, y sin este dato llegaba al CRM sin sesión.
    $fichaUrl = '?internalpage=single_stic_pasar_lista_ficha&participante=' . rawurlencode($p['id'])
        . '&grupo=' . rawurlencode($groupId)
        . '&sesion=' . rawurlencode($session['id']);
    // El motivo que ya tenga la asistencia, para que la hoja lo enseñe en vez
    // de aparecer vacía sobre algo que ya estaba escrito.
    $motive = isset($attendances[$p['id']]['description']) ? $attendances[$p['id']]['description'] : '';
    // Las marcas de «lo importante del grupo» (plan 043, fila 9): de la misma
    // consulta que ya ha traído a la gente, sin una llamada más.
    $html .= sticpa_pl_row_html($p, $state, $streak, $fichaUrl, '', $motive, '', null, false,
        sticpa_pl_marcas_para($objSCP, $p));
}
$html .= '</div>';

$html .= sticpa_pl_legend_html();
// La entrada al historial del grupo, con el estado de cada fecha (plan 042,
// PL-8): desde que la fecha se elige con el desplegable, nada llevaba allí.
$html .= '<p class="pl-history-link"><a class="pl-ghost" href="?internalpage=single_stic_pasar_lista_grupos&grupo='
    . rawurlencode($groupId) . '&sesiones=1">' . esc_html__('Ver todas las fechas', 'sticpa') . '</a></p>';

// Barra de guardado: contadores vivos y un solo botón. El resultado del
// guardado se dice AQUÍ, encima del botón, y no arriba (plan 042, PL-5).
$html .= '<div class="pl-savebar">';
$html .= sticpa_pl_savebar_status_html(
    $saved,
    $savedOk,
    is_array($saved) ? sticpa_pl_saved_summary(isset($saved['counts']) ? $saved['counts'] : array(), $omitida) : '',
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
    . ' data-one="' . esc_attr__('ausencia', 'sticpa') . '" data-many="' . esc_attr__('ausencias', 'sticpa') . '">'
    . esc_html__('ausencias', 'sticpa') . '</span></span>';
$html .= '<span class="pl-count pl-count--none" data-pl-count-none-wrap hidden>'
    . '<span class="pl-count-dot pl-count-dot--none"></span>'
    . '<span data-pl-count-none>0</span>&nbsp;' . esc_html__('sin marcar', 'sticpa') . '</span>';
$html .= '</div>';
// Con el guardado confirmado y sin cambios, el botón pasa a secundario
// («Guardada ✓»): el degradado solo invita a guardar cuando hay algo que
// guardar. El primer toque lo devuelve a principal (setDirty en el JS).
$html .= '<button type="submit" name="pl_action" value="save" class="pl-save' . ($savedOk || $envio === 'cola' ? ' is-saved' : '') . '" data-pl-save'
    . ' data-label-sent="' . esc_attr__('Enviada ✓', 'sticpa') . '"'
    . ' data-label-full="' . esc_attr__('Guardar lista', 'sticpa') . '"'
    . ' data-label-partial="' . esc_attr__('Guardar ({n} sin marcar)', 'sticpa') . '"'
    . ' data-label-saved="' . esc_attr__('Guardada ✓', 'sticpa') . '"'
    . ' data-label-saving="' . esc_attr__('Guardando…', 'sticpa') . '">'
    . ($savedOk ? esc_html__('Guardada ✓', 'sticpa') : ($envio === 'cola' ? esc_html__('Enviada ✓', 'sticpa') : esc_html__('Guardar lista', 'sticpa'))) . '</button>';
$html .= '</div>';

$html .= '</form>';

// La hoja de los cuatro estados, una por pantalla.
$html .= sticpa_pl_sheet_html(sticpa_pl_session_label($session));

$html .= '</div>';
