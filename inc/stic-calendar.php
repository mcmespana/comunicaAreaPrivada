<?php
/**
 * ============================================================================
 *  HELPER COMPARTIDO DEL CALENDARIO  (inc/stic-calendar.php)
 * ----------------------------------------------------------------------------
 * Una sola fuente de verdad para TODO lo relacionado con el calendario de
 * actividades del área privada, reutilizada por:
 *   · pages/single_stic_activities_calendar.php  → el calendario completo (FullCalendar).
 *   · pages/single_stic_home.php                 → el widget "Próximas actividades".
 *
 * Modelo de datos en el CRM (SinergiaCRM/SuiteCRM):
 *   Contacto ─(stic_registrations_contacts)→ Inscripción
 *   Inscripción ─(stic_registrations_stic_events)→ Evento
 *   Evento ─(stic_sessions_stic_events)→ Sesión              (fecha/hora inicio y fin)
 *   Inscripción ─(stic_attendances_stic_registrations)→ Asistencia
 *   Asistencia ─(stic_attendances_stic_sessions)→ Sesión     (hereda fecha; tiene `status`)
 *
 * Estados de asistencia (campo `status` de stic_Attendances):
 *   vacío → aún no marcada · "Sí" → asistió · "Parcial" → parcial ·
 *   "No, justificada" → falta justificada · "No, sin justificar" → falta sin justificar.
 * Las claves internas del desplegable varían entre instancias, así que el
 * clasificador (sticpa_classify_attendance) es tolerante: reconoce varias
 * convenciones de clave y, como último recurso, la etiqueta localizada.
 *
 * RENDIMIENTO: la recogida hace varias llamadas al CRM (N+1 por diseño de la
 * API v4.1). Se cachea en un transient por usuario (TTL corto) para que la home
 * y el calendario compartan el resultado y no machaquen el CRM en cada carga.
 * ============================================================================
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ¿Cuenta esta inscripción? Fuente ÚNICA de «no cuenta» (agenda, listas de Pasar Lista, eventos de la persona).
 *
 * No cuentan: `dropped` («Baja», lo que escribe el área al cancelar desde el 01/11/2026), `not_participate` («No participa»: quien
 * ha dicho que NO a un evento de sí/no) y `cancelled`, que ya no está en el desplegable del CRM pero queda en datos antiguos y en
 * otras instancias. Los demás —`confirmed`, vacío, `rejected`…— cuentan como hasta ahora: ante la duda, que salga.
 */
function sticpa_registration_inactive_statuses()
{
    return (array) apply_filters('sticpa_registration_inactive_statuses', array('dropped', 'not_participate', 'cancelled'));
}

function sticpa_registration_counts($status)
{
    return !in_array(strtolower(trim((string) $status)), sticpa_registration_inactive_statuses(), true);
}

/**
 * Paleta ÚNICA de colores + etiquetas de cada estado del calendario.
 *
 * Los hex coinciden a propósito con los design tokens de :root (§1 de
 * custom-style.css): azul --primary #1c6fb3, verde --success #2f9e44, ámbar
 * --warning #f59e0b, rojo --danger #dc2626, violeta --accent #6c4b9e, gris
 * --gray-400 #9ca3af. La única excepción es 'partial' (teal #0ca678), un matiz
 * emparentado con el verde de "asististe". Se usan como DATO en los eventos de
 * FullCalendar y como color en línea de los puntos de la leyenda/agenda, de modo
 * que leyenda y eventos SIEMPRE coinciden (misma fuente, cero desincronización).
 */
function sticpa_calendar_palette()
{
    // Un familiar viendo a su hijo: «Vino», no «Asististe».
    $deHijo = function_exists('sticpa_viendo_a_nombre') && sticpa_viendo_a_nombre() !== '';
    return array(
        'upcoming' => array(
            'color' => '#1c6fb3', 'text' => '#ffffff',
            'label' => __('Próxima', 'sticpa'),
        ),
        'attended' => array(
            'color' => '#2f9e44', 'text' => '#ffffff',
            'label' => $deHijo ? __('Vino', 'sticpa') : __('Asististe', 'sticpa'),
        ),
        'partial' => array(
            'color' => '#0ca678', 'text' => '#ffffff',
            'label' => __('Asistencia parcial', 'sticpa'),
        ),
        'absent_justified' => array(
            'color' => '#f59e0b', 'text' => '#3d2600',
            'label' => __('Falta justificada', 'sticpa'),
        ),
        'absent_unjustified' => array(
            'color' => '#dc2626', 'text' => '#ffffff',
            'label' => $deHijo ? __('No vino', 'sticpa') : __('No asististe', 'sticpa'),
        ),
        // Ya pasó y no tiene lista: una actividad sin más. SIN etiqueta y fuera de la leyenda, a propósito: de una sesión en la
        // que no se pasó lista no se dice nada, ni que no se pasó (decisión del propietario, 01/01/2027).
        'past' => array(
            'color' => '#9ca3af', 'text' => '#ffffff',
            'label' => '',
        ),
        'available_event' => array(
            'color' => '#6c4b9e', 'text' => '#ffffff',
            'label' => __('Abierto a inscripción', 'sticpa'),
        ),
        'registered_event' => array(
            'color' => '#155a92', 'text' => '#ffffff',
            // Sin género, y vale igual viendo a un hijo (FAM-a4).
            'label' => __('Con plaza', 'sticpa'),
        ),
    );
}

/**
 * Clasifica el valor de `status` de una asistencia en una de las clases
 * semánticas: 'attended' | 'partial' | 'absent_justified' | 'absent_unjustified'
 * | '' (sin marcar / desconocido). Tolerante a la clave interna y a la etiqueta.
 */
function sticpa_classify_attendance($statusKey, $statusLabel = '')
{
    $k = strtolower(trim((string) $statusKey));
    $l = strtolower(trim((string) $statusLabel));
    // Normaliza acentos del label (es/ca) para comparar sin sorpresas.
    $l = strtr($l, array('í' => 'i', 'á' => 'a', 'é' => 'e', 'ó' => 'o', 'ú' => 'u', 'ï' => 'i'));

    if ($k === '' && $l === '') {
        return ''; // sin marcar
    }

    // --- Asistió (sesión completa) ---
    if (in_array($k, array('yes', 'si', '1', 'attended', 'present', 'asistio'), true)) {
        return 'attended';
    }
    // --- Parcial ---
    if (strpos($k, 'partial') !== false || strpos($k, 'parcial') !== false) {
        return 'partial';
    }

    // --- Ausencias: varias convenciones posibles de clave ---
    $looksAbsent = ($k === 'no' || $k === '0'
        || strpos($k, 'absent') !== false || strpos($k, 'ausen') !== false
        || strpos($k, 'justif') !== false || strpos($k, 'falta') !== false
        || strpos($k, 'unjust') !== false || strpos($k, 'no_') === 0);
    if ($looksAbsent) {
        if (strpos($k, 'sin') !== false || strpos($k, 'unjust') !== false
            || strpos($k, 'no_unjust') !== false || strpos($k, '_un') !== false) {
            return 'absent_unjustified';
        }
        if (strpos($k, 'justif') !== false) {
            return 'absent_justified';
        }
        return 'absent_unjustified'; // "no" a secas → sin justificar
    }

    // --- Fallback por etiqueta localizada ---
    if ($l !== '') {
        if (strpos($l, 'parcial') !== false) {
            return 'partial';
        }
        if ($l === 'si' || strpos($l, 'si,') !== false || strpos($l, 'asisti') !== false) {
            return 'attended';
        }
        if (strpos($l, 'sin justif') !== false) {
            return 'absent_unjustified';
        }
        if (strpos($l, 'justif') !== false) {
            return 'absent_justified';
        }
        if (strpos($l, 'no') === 0) {
            return 'absent_unjustified';
        }
    }
    return ''; // desconocido → se trata como sin marcar
}

/**
 * Decide el "bucket" de color de una SESIÓN combinando su estado de asistencia
 * y su fecha. Una sesión que aún no ha ACABADO siempre es 'upcoming', pase lo
 * que pase con el estado: mientras se pasa lista, media lista sale como faltas.
 */
function sticpa_session_bucket($statusClass, $isOver)
{
    if (!$isOver) {
        return 'upcoming';
    }
    switch ($statusClass) {
        case 'attended':
            return 'attended';
        case 'partial':
            return 'partial';
        case 'absent_justified':
            return 'absent_justified';
        case 'absent_unjustified':
            return 'absent_unjustified';
    }
    return 'past'; // ya pasada y sin lista: no se dice nada
}

/** La hora de ahora en la escala de las fechas del CRM, que llegan en hora local (ver sticpa_calendar_local_datetime). */
function sticpa_calendar_now()
{
    return function_exists('current_time') ? (int) strtotime(current_time('mysql')) : time();
}

/** ¿Ha acabado la sesión? Sin hora de fin (o con una anterior al inicio), cuando ha pasado su día. */
function sticpa_session_is_over($start, $end, $nowTs)
{
    $startTs = strtotime(sticpa_calendar_local_datetime($start));
    if (!$startTs) {
        return false;
    }
    $endTs = trim((string) $end) !== '' ? strtotime(sticpa_calendar_local_datetime($end)) : false;
    return ($endTs && $endTs >= $startTs)
        ? $endTs <= $nowTs
        : date('Y-m-d', $startTs) < date('Y-m-d', $nowTs);
}

/**
 * Estados granulares ACTIVOS. Comunica hoy no distingue "asistencia parcial" ni
 * "falta justificada" (no hay forma de justificar), así que van desactivados por
 * defecto. Reactivar cualquiera es una línea:
 *
 *   add_filter('sticpa_calendar_enabled_states', function ($s) {
 *       $s['partial'] = true; $s['absent_justified'] = true; return $s;
 *   });
 */
function sticpa_calendar_enabled_states()
{
    return apply_filters('sticpa_calendar_enabled_states', array(
        'partial' => false,
        'absent_justified' => false,
    ));
}

/**
 * Colapsa un bucket desactivado en su equivalente activo:
 *   · 'partial'          → 'attended'            (parcial también cuenta como asistir)
 *   · 'absent_justified' → 'absent_unjustified'  (sigue siendo "no asististe")
 * Si el estado está activo (vía filtro), se devuelve tal cual.
 */
function sticpa_calendar_effective_bucket($bucket)
{
    $enabled = sticpa_calendar_enabled_states();
    if ($bucket === 'partial' && empty($enabled['partial'])) {
        return 'attended';
    }
    if ($bucket === 'absent_justified' && empty($enabled['absent_justified'])) {
        return 'absent_unjustified';
    }
    return $bucket;
}

/**
 * Clave del transient de caché para el usuario/participante activo.
 */
function sticpa_calendar_cache_key()
{
    $userId = $_SESSION['scp_user_id'] ?? '';
    $module = function_exists('getDestinationModule') ? getDestinationModule() : 'Contacts';
    return 'sticpa_cal_' . md5($module . '|' . $userId);
}

/**
 * Extrae la lista de ids de eventos inscritos de una estructura ya cacheada por
 * sticpa_gather_calendar_data(). Función PURA (no toca CRM ni sesión) para que
 * pueda cubrirse con tests: la usa el guard anti-duplicado de inscripciones
 * (prefix_user_active_event_ids), que antes pagaba 1+N llamadas al CRM cada vez.
 *
 * @param mixed $cached lo que devuelva get_transient (false si no hay caché).
 * @return array|null lista de ids (puede estar VACÍA: significa "no hay ninguna
 *                    inscripción", que es una respuesta válida) o null si la
 *                    caché no existe o no tiene la forma esperada, y entonces
 *                    hay que preguntar al CRM.
 */
function sticpa_event_ids_from_calendar_cache($cached)
{
    if (!is_array($cached) || !isset($cached['registered_events']) || !is_array($cached['registered_events'])) {
        return null;
    }
    $ids = array();
    foreach ($cached['registered_events'] as $event) {
        // Tolerante a objeto o array: el transient guarda arrays, pero un filtro
        // de terceros podría inyectar objetos.
        $id = is_array($event) ? ($event['id'] ?? null) : ($event->id ?? null);
        if (!empty($id)) {
            $ids[] = (string) $id;
        }
    }
    return array_values(array_unique($ids));
}

/**
 * Invalida la caché del calendario del usuario activo (p. ej. tras inscribirse).
 */
function sticpa_calendar_flush_cache()
{
    if (!empty($_SESSION['scp_user_id'])) {
        delete_transient(sticpa_calendar_cache_key());
    }
}

/**
 * Recoge del CRM todo lo que el calendario necesita para el usuario activo.
 * Devuelve un array con:
 *   'sessions'              => [ ['id','title','event_id','event_name','start','end'], … ]
 *   'attendance_by_session' => [ sessionId => statusKey, … ]
 *   'registered_events'     => [ ['id','registration_id','name','start','end'], … ]
 *   'available_events'      => [ ['id','name','start','end'], … ]   (no inscritos)
 * Cacheado en transient (TTL vía filtro 'sticpa_calendar_cache_ttl', 300s por defecto).
 */
function sticpa_gather_calendar_data($objSCP)
{
    $userId = $_SESSION['scp_user_id'] ?? '';
    $ttl = (int) apply_filters('sticpa_calendar_cache_ttl', 300);
    $cacheKey = sticpa_calendar_cache_key();

    if ($ttl > 0 && $userId) {
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
    }

    $module = function_exists('getDestinationModule') ? getDestinationModule() : 'Contacts';
    $regRel = ($module === 'Accounts') ? 'stic_registrations_accounts' : 'stic_registrations_contacts';

    $registeredEventIds = array();
    $registeredEvents = array();   // evId => [...]
    $sessions = array();           // sessionId => [...]
    $sessionIdByName = array();    // nombre normalizado → sessionId (para el fallback de asistencias)
    $attendanceBySession = array();// sessionId => statusKey

    $prime = function ($fn) use ($objSCP) {
        if (function_exists('sticpa_pl_prime')) {
            sticpa_pl_prime($objSCP, $fn);
        }
    };

    // Los eventos de la ventana (paso 2, abajo) NO dependen de tus
    // inscripciones: solo se usan al final, para apartar los ya inscritos. Iban
    // solos, en fila, después de todo; ahora salen en la PRIMERA tanda, con la
    // lista de inscripciones (plan 042, VEL-3): una espera menos en la portada
    // y el calendario fríos, siempre. Los campos se calculan ANTES y fuera de
    // la recolecta: si la definición de eventos estuviera fría (6 h, de todo
    // el sitio), dentro saldría otra lista de campos, la consulta de la tanda
    // no casaría con la de abajo y se pediría dos veces.
    $eventsWindow = sticpa_calendar_events_window_query($objSCP);
    $regsParams = array(
        'module_name' => $module,
        'module_id' => $userId,
        'link_field_name' => $regRel,
        'related_fields' => array('id', 'status', 'participation_type'),
        'related_module_link_name_to_fields_array' => array(),
        'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 0,
    );
    $prime(function () use ($objSCP, $regsParams, $eventsWindow) {
        $objSCP->getRelatedElementsForLoggedUser($regsParams);
        $objSCP->getRecordsModule('stic_Events', $eventsWindow['filter'], $eventsWindow['fields']);
    });

    // 1) Inscripciones del usuario (se ignoran las canceladas).
    $regs = $objSCP->getRelatedElementsForLoggedUser($regsParams);

    // LAS CONSULTAS DE CADA NIVEL, EN PARALELO (plan 011). Antes eran
    // `2 + 2N + N×M` llamadas en fila: por cada inscripción sus eventos y sus
    // asistencias, y por cada evento sus sesiones. Ahora son las MISMAS
    // consultas, pero cada nivel sale en una tanda (sticpa_pl_prime):
    //   tanda 1 → eventos + asistencias de todas las inscripciones;
    //   tanda 2 → sesiones de todos los eventos.
    // Y el proceso va en EL MISMO ORDEN que antes (inscripción a inscripción,
    // sus sesiones antes que sus asistencias), porque el respaldo de las
    // asistencias —casar por nombre de sesión si es único ENTRE LAS VISTAS
    // HASTA AHÍ— depende de ese orden. Sin curl_multi, todo sale en fila como
    // siempre.
    $eventsParams = function ($regId) {
        return array(
            'module_name' => 'stic_Registrations',
            'module_id' => $regId,
            'link_field_name' => 'stic_registrations_stic_events',
            'related_fields' => array('id', 'name', 'start_date', 'end_date'),
            'related_module_link_name_to_fields_array' => array(),
            'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 0,
        );
    };
    $sessionsParams = function ($evId) {
        return array(
            'module_name' => 'stic_Events',
            'module_id' => $evId,
            'link_field_name' => 'stic_sessions_stic_events',
            'related_fields' => array('id', 'name', 'start_date', 'end_date'),
            'related_module_link_name_to_fields_array' => array(),
            'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 0,
        );
    };
    $attsParams = function ($regId) {
        return array(
            'module_name' => 'stic_Registrations',
            'module_id' => $regId,
            'link_field_name' => 'stic_attendances_stic_registrations',
            'related_fields' => array(
                'id', 'status', 'start_date',
                'stic_attendances_stic_sessionsstic_sessions_ida',
                'stic_attendances_stic_sessions_name',
            ),
            'related_module_link_name_to_fields_array' => array(),
            'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 0,
        );
    };
    // Las inscripciones que cuentan (las canceladas no), en su orden.
    $activeRegIds = array();
    $monitorRegIds = array(); // regId => true: inscrita como monitor/a o equipo
    $monitorRoles = function_exists('sticpa_pl_ev_papeles_equipo') ? sticpa_pl_ev_papeles_equipo() : array('organizer', 'equipo');
    foreach ((is_array($regs) ? $regs : array()) as $reg) {
        $regId = $reg->name_value_list->id->value ?? ($reg->id ?? null);
        $regStatus = $reg->name_value_list->status->value ?? '';
        if ($regId && sticpa_registration_counts($regStatus)) {
            $activeRegIds[] = $regId;
            $papel = strtolower(trim((string) ($reg->name_value_list->participation_type->value ?? '')));
            if ($papel !== '' && in_array($papel, $monitorRoles, true)) {
                $monitorRegIds[$regId] = true;
            }
        }
    }
    $eventAsMonitor = array();     // evId => true: lo llevas tú
    $eventAsParticipant = array(); // evId => true: vas a él como participante

    // Tanda 1: eventos y asistencias de todas las inscripciones.
    $prime(function () use ($objSCP, $activeRegIds, $eventsParams, $attsParams) {
        foreach ($activeRegIds as $regId) {
            $objSCP->getRelatedElementsForLoggedUser($eventsParams($regId));
            $objSCP->getRelatedElementsForLoggedUser($attsParams($regId));
        }
    });

    // 1a) Eventos de cada inscripción (salen de la tanda).
    $eventsByReg = array();
    foreach ($activeRegIds as $regId) {
        $events = $objSCP->getRelatedElementsForLoggedUser($eventsParams($regId));
        $eventsByReg[$regId] = is_array($events) ? $events : array();
    }

    // Tanda 2: las sesiones de todos esos eventos.
    $allEventIds = array();
    foreach ($eventsByReg as $events) {
        foreach ($events as $ev) {
            $evId = $ev->name_value_list->id->value ?? null;
            if ($evId) {
                $allEventIds[$evId] = true;
            }
        }
    }
    $prime(function () use ($objSCP, $allEventIds, $sessionsParams) {
        foreach (array_keys($allEventIds) as $evId) {
            $objSCP->getRelatedElementsForLoggedUser($sessionsParams($evId));
        }
    });

    $sessionsFetched = array(); // evId ya consultado: sus sesiones ya están dentro
    foreach ($activeRegIds as $regId) {
        foreach ($eventsByReg[$regId] as $ev) {
            $evData = $ev->name_value_list;
            $evId = $evData->id->value ?? null;
            if (!$evId) {
                continue;
            }
            if (isset($monitorRegIds[$regId])) {
                $eventAsMonitor[$evId] = true;
            } else {
                $eventAsParticipant[$evId] = true;
            }
            if (!isset($registeredEvents[$evId])) {
                $registeredEvents[$evId] = array(
                    'id' => $evId,
                    // La inscripción que lo hace «tuyo»: la lista de Eventos
                    // enlaza con ella desde «Te has apuntado».
                    'registration_id' => (string) $regId,
                    'name' => $evData->name->value ?? '',
                    'start' => $evData->start_date->value ?? '',
                    'end' => $evData->end_date->value ?? '',
                );
                $registeredEventIds[] = $evId;
            }

            // 1b) Sesiones del evento. Un evento que sale en dos inscripciones
            // se consultaba dos veces y la segunda no añadía nada (el dedupe
            // por $sessions[$sid] la descartaba entera): ahora, una.
            if (isset($sessionsFetched[$evId])) {
                continue;
            }
            $sessionsFetched[$evId] = true;
            $sess = $objSCP->getRelatedElementsForLoggedUser($sessionsParams($evId));
            if (is_array($sess)) {
                foreach ($sess as $s) {
                    $sd = $s->name_value_list;
                    $sid = $sd->id->value ?? null;
                    if (!$sid || isset($sessions[$sid])) {
                        continue;
                    }
                    $sName = $sd->name->value ?? '';
                    $sessions[$sid] = array(
                        'id' => $sid,
                        'title' => $sName,
                        'event_id' => $evId,
                        'event_name' => $registeredEvents[$evId]['name'],
                        'start' => $sd->start_date->value ?? '',
                        'end' => $sd->end_date->value ?? '',
                    );
                    $nkey = strtolower(trim($sName));
                    if ($nkey !== '') {
                        // Solo sirve de fallback si el nombre es único.
                        $sessionIdByName[$nkey] = isset($sessionIdByName[$nkey]) ? false : $sid;
                    }
                }
            }
        }

        // 1c) Asistencias de la inscripción → mapa sesión → estado.
        $atts = $objSCP->getRelatedElementsForLoggedUser($attsParams($regId));
        if (is_array($atts)) {
            foreach ($atts as $a) {
                $ad = $a->name_value_list;
                $statusKey = $ad->status->value ?? '';
                $sid = $ad->stic_attendances_stic_sessionsstic_sessions_ida->value ?? '';
                // Fallback: si la API no devolvió el id de la sesión, casa por nombre único.
                if ($sid === '' || $sid === null) {
                    $an = strtolower(trim($ad->stic_attendances_stic_sessions_name->value ?? ''));
                    if ($an !== '' && !empty($sessionIdByName[$an])) {
                        $sid = $sessionIdByName[$an];
                    }
                }
                if ($sid !== '' && $sid !== null) {
                    $attendanceBySession[$sid] = $statusKey;
                }
            }
        }
    }

    // 2) Todos los eventos en la ventana. Los ya inscritos se apartan; el resto
    //    son "abiertos a inscripción". La consulta salió en la primera tanda:
    //    aquí se recoge (ver sticpa_calendar_events_window_query()).
    $allEvents = $objSCP->getRecordsModule('stic_Events', $eventsWindow['filter'], $eventsWindow['fields']);
    if (is_array($allEvents) && function_exists('sticpa_filter_events_for_viewer')) {
        // Solo los NO inscritos pasan por el filtro: a un evento al que ya
        // estás apuntado se va igualmente (te apuntó tu delegación, o te
        // cambiaron de delegación después), y esconderlo sería esconderte tu
        // propia agenda. Los inscritos se recogen aparte, en el paso 1.
        $allEvents = sticpa_filter_events_for_viewer($objSCP, $allEvents);
    }
    $availableEvents = array();
    if (is_array($allEvents)) {
        foreach ($allEvents as $ev) {
            $evData = $ev->name_value_list;
            $evId = $evData->id->value ?? null;
            if (!$evId || in_array($evId, $registeredEventIds, true)) {
                continue;
            }
            $availableEvents[] = array(
                'id' => $evId,
                'name' => $evData->name->value ?? '',
                'start' => $evData->start_date->value ?? '',
                'end' => $evData->end_date->value ?? '',
            );
        }
    }

    // Las sesiones de un evento que LLEVAS (monitor/a, equipo) no son tus
    // citas: son las de los chavales, y tú entras por Pasar Lista. Siguen en
    // `sessions` (cuentan para saber que el evento tiene sesiones y no se pinta
    // su banda de curso entero), pero marcadas para que la home y el calendario
    // no las listen. Si además vas al mismo evento de participante, sí salen.
    foreach ($sessions as $sid => $s) {
        $ev = $s['event_id'];
        $sessions[$sid]['as_monitor'] = !empty($eventAsMonitor[$ev]) && empty($eventAsParticipant[$ev]);
    }

    $data = array(
        'sessions' => array_values($sessions),
        'attendance_by_session' => $attendanceBySession,
        'registered_events' => array_values($registeredEvents),
        'available_events' => $availableEvents,
    );

    if ($ttl > 0 && $userId) {
        set_transient($cacheKey, $data, $ttl);
    }
    return $data;
}

/**
 * La consulta de los eventos de la ventana que alimenta el calendario y la
 * home: su filtro y sus campos. En una función para que la primera tanda de
 * sticpa_gather_calendar_data() y la recogida de después pidan EXACTAMENTE lo
 * mismo (si no, la respuesta de la tanda no se aprovecha).
 *
 * Misma ventana que el listado de Eventos (fuente única en inc/stic-events.php):
 * -14 … +12 meses. En el calendario los eventos pasados no molestan (caen en su
 * fecha, y para verlos hay que navegar hasta su mes), y así se puede mirar
 * atrás el curso anterior completo.
 *
 * LA AUDIENCIA SE FILTRA AQUÍ TAMBIÉN, y no es opcional: por eso los campos de
 * audiencia. El listado de Eventos ya lo hacía (pages/list_stic_events.php),
 * pero esta consulta alimenta DOS pantallas más —el calendario y el widget
 * "Próximas actividades" de la home— y se traía todos los eventos de la
 * ventana, de cualquier delegación: una persona de Castellón veía en su agenda
 * las convivencias de Vila-real, con su botón «Inscríbete». El guardado sí las
 * rechazaba (inc/stic-action.php, vía sticpa_event_signup_block), así que nadie
 * llegó a apuntarse donde no debía; pero el nombre, la fecha y el lugar de lo
 * de otra delegación se veían, y la invitación era falsa. Recordatorio de por
 * qué no lo arregla el CRM: el área se conecta con un usuario técnico, así que
 * los grupos de seguridad no filtran nada de lo que se lee aquí (ver
 * inc/stic-event-audience.php).
 *
 * @return array{filter: string, fields: string[]}
 */
function sticpa_calendar_events_window_query($objSCP)
{
    $filter = function_exists('sticpa_events_window_filter')
        ? sticpa_events_window_filter()
        : "(stic_events.start_date BETWEEN DATE_ADD(curdate(), INTERVAL -14 MONTH) AND DATE_ADD(curdate(), INTERVAL 12 MONTH))";
    $fields = function_exists('sticpa_event_audience_fields_to_request')
        ? sticpa_event_audience_fields_to_request($objSCP, array('id', 'name', 'type', 'start_date', 'end_date'))
        : array('id', 'name', 'type', 'start_date', 'end_date');
    return array('filter' => $filter, 'fields' => $fields);
}

/**
 * FullCalendar espera el `end` de un evento de día completo en formato EXCLUSIVO
 * (un día más que el último día visible). Recibe una fecha inclusiva (Y-m-d…) y
 * devuelve el día siguiente.
 */
function sticpa_fc_all_day_end($dateStr)
{
    $d = substr((string) $dateStr, 0, 10);
    $ts = strtotime($d);
    if (!$ts) {
        return $d;
    }
    return date('Y-m-d', $ts + DAY_IN_SECONDS);
}

/**
 * Construye el array de eventos para FullCalendar a partir de los datos crudos.
 * Tres capas visuales:
 *   · Eventos inscritos      → barra de día completo, azul suave (contexto).
 *   · Eventos disponibles    → barra de día completo, violeta (CTA "inscríbete").
 *   · Sesiones               → bloques con hora, coloreados por asistencia.
 * Cada evento lleva extendedProps.href (destino al hacer clic) y .tooltip.
 */
function sticpa_calendar_fc_events($data)
{
    $palette = sticpa_calendar_palette();
    $now = sticpa_calendar_now();
    $events = array();

    // Eventos que YA aportan sesiones al calendario. Su banda de días no se
    // pinta: las sesiones son el detalle bueno (con día y hora reales) y la
    // banda solo taparía el mes. Es lo que hace ilegible un evento de curso
    // completo — "MIC · Castellón · 2024-2025" iría de octubre a mayo, así que
    // FullCalendar lo dibuja como un bloque continuo y solo lo etiqueta al
    // principio de cada semana. Un evento SIN sesiones (una convivencia, un
    // campamento) sí conserva su banda: ahí los días ocupados son el dato.
    $eventsWithSessions = array();
    foreach ($data['sessions'] as $s) {
        if (!empty($s['event_id']) && !empty($s['start'])) {
            $eventsWithSessions[$s['event_id']] = true;
        }
    }

    // --- Eventos en los que YA estás inscrito (contexto) ---
    foreach ($data['registered_events'] as $ev) {
        if (empty($ev['start']) || isset($eventsWithSessions[$ev['id']])) {
            continue;
        }
        $meta = $palette['registered_event'];
        $events[] = array(
            'title' => $ev['name'],
            'start' => substr($ev['start'], 0, 10),
            'end' => sticpa_fc_all_day_end($ev['end'] ?: $ev['start']),
            'allDay' => true,
            'display' => 'block',
            'color' => $meta['color'],
            'textColor' => $meta['text'],
            'classNames' => array('stic-fc-registered'),
            'extendedProps' => array(
                'kind' => 'registered_event',
                'href' => '?internalpage=list_stic_registrations',
                'tooltip' => $ev['name'] . ' · ' . $meta['label'],
            ),
        );
    }

    // --- Eventos abiertos a inscripción (CTA) ---
    //
    // Llevan a la FICHA del evento, no al formulario de inscripción (25/09/2026,
    // TODO EV-1). Desde la agenda y la home se aterrizaba en «Te inscribes a»,
    // que solo enseña el nombre, las fechas y la `description`: el cartel, el
    // cuerpo de la web y los documentos no se veían nunca por este camino. La
    // ficha tiene su «Inscribirme», así que apuntarse sigue a un toque.
    foreach ($data['available_events'] as $ev) {
        if (empty($ev['start']) || isset($eventsWithSessions[$ev['id']])) {
            continue;
        }
        $meta = $palette['available_event'];
        $events[] = array(
            'title' => $ev['name'],
            'start' => substr($ev['start'], 0, 10),
            'end' => sticpa_fc_all_day_end($ev['end'] ?: $ev['start']),
            'allDay' => true,
            'display' => 'block',
            'color' => $meta['color'],
            'textColor' => $meta['text'],
            'classNames' => array('stic-fc-available'),
            'extendedProps' => array(
                'kind' => 'available_event',
                'href' => '?internalpage=single_stic_events&action=detail&id=' . rawurlencode($ev['id']),
                'tooltip' => $ev['name'] . ' · ' . $meta['label'],
            ),
        );
    }

    // --- Sesiones de mis eventos, coloreadas por asistencia ---
    foreach ($data['sessions'] as $s) {
        if (empty($s['start']) || !empty($s['as_monitor'])) {
            continue;
        }
        $statusKey =$data['attendance_by_session'][$s['id']] ?? '';
        $cls = sticpa_classify_attendance($statusKey);
        $startLocal = sticpa_calendar_local_datetime($s['start']);
        $bucket = sticpa_session_bucket($cls, sticpa_session_is_over($s['start'], $s['end'] ?? '', $now));
        $bucket = sticpa_calendar_effective_bucket($bucket); // colapsa estados desactivados
        $meta = $palette[$bucket];
        $endLocal = !empty($s['end']) ? sticpa_calendar_local_datetime($s['end']) : '';
        $events[] = array(
            'id' => $s['id'],
            'title' => sticpa_calendar_session_title($s['title']),
            'start' => str_replace(' ', 'T', $startLocal),
            'end' => $endLocal ? str_replace(' ', 'T', $endLocal) : null,
            'color' => $meta['color'],
            'textColor' => $meta['text'],
            'classNames' => array('stic-fc-session', 'stic-fc-' . $bucket),
            'extendedProps' => array(
                'kind' => 'session',
                'href' => '?internalpage=single_stic_sessions&action=detail&id=' . $s['id'],
                'tooltip' => sticpa_calendar_session_title($s['title'])
                    . ($s['event_name'] ? ' · ' . $s['event_name'] : '')
                    . ($meta['label'] !== '' ? ' · ' . $meta['label'] : ''),
            ),
        );
    }

    return $events;
}

/**
 * La hora de una sesión del CRM, tal cual sale de la API v4.1.
 *
 * La API devuelve `Y-m-d H:i:s` YA en hora local (la del usuario técnico, la
 * misma con la que se escribió), no en UTC: Sesiones y Pasar Lista la leen así
 * (ver sticpa_pl_ts()). Pasarla por get_date_from_gmt() sumaba otra vez el
 * desfase de WordPress: «COM | Curso … 30/10/2026 17:30h» salía a las 18:30 en
 * la home y en el calendario (24/10/2026).
 */
function sticpa_calendar_local_datetime($value)
{
    return trim((string) $value);
}

/**
 * El nombre de una sesión sin el « | 30/10/2026 17:30h» que le pone el CRM al
 * final: en el calendario el día y la hora ya los dice el propio bloque, y
 * repetirlos alargaba cada título a tres líneas («COM | Curso 2026-2027 · BU»
 * dice lo mismo). Un nombre sin ese sufijo se queda como está. La app lo hace
 * igual en el middleware (`sessionTitle`).
 */
function sticpa_calendar_session_title($title)
{
    $short = preg_replace('~\s*\|\s*\d{1,2}/\d{1,2}/\d{4}(?:\s+\d{1,2}:\d{2}\s*h?)?\s*$~u', '', (string) $title);
    // Y la « · lista del 16/10» de la sesión que abre Pasar Lista en un evento (17/11/2026, igual que el middleware).
    $short = $short === null ? null : preg_replace('~\s*·\s*lista del \d{1,2}/\d{1,2}(?:/\d{2,4})?\s*$~iu', '', $short);
    return ($short === null || trim($short) === '') ? (string) $title : trim($short);
}

/**
 * Leyenda del calendario generada desde la paleta (así nunca se desincroniza de
 * los colores reales). Cada punto lleva su color en línea desde la misma fuente.
 * $buckets: claves de la paleta a mostrar, en orden.
 */
function sticpa_calendar_legend_html($buckets = null)
{
    $palette = sticpa_calendar_palette();
    if ($buckets === null) {
        // Solo los estados activos (parcial y falta justificada van ocultos por
        // defecto; ver sticpa_calendar_enabled_states).
        $enabled = sticpa_calendar_enabled_states();
        $buckets = array('upcoming', 'attended');
        if (!empty($enabled['partial'])) {
            $buckets[] = 'partial';
        }
        $buckets[] = 'absent_unjustified';
        if (!empty($enabled['absent_justified'])) {
            $buckets[] = 'absent_justified';
        }
        $buckets[] = 'available_event';
        $buckets[] = 'registered_event';
    }
    $out = "<ul class='stic-calendar-legend' aria-label='" . esc_attr__('Leyenda de colores', 'sticpa') . "'>";
    foreach ($buckets as $b) {
        if (!isset($palette[$b])) {
            continue;
        }
        $meta = $palette[$b];
        $out .= "<li class='stic-legend-item'>"
            . "<span class='stic-legend-dot' style='background:" . esc_attr($meta['color']) . "' aria-hidden='true'></span>"
            . "<span>" . esc_html($meta['label']) . "</span>"
            . "</li>";
    }
    $out .= "</ul>";
    return $out;
}

/**
 * Elementos "próximos" para el widget de la home: los eventos abiertos a
 * inscripción, de hoy en adelante y por fecha. Devuelve como mucho $limit.
 *
 * LAS SESIONES NO SALEN (24/10/2026). Te apuntas al evento, no a sus sesiones:
 * estás en todas por defecto, así que listarlas era ruido —las 22 de un curso
 * semanal, con su título largo— y a un monitor, además, le enseñaba las de los
 * chavales. Para mirar las sesiones está el calendario.
 */
function sticpa_home_agenda_items($data, $limit = 5)
{
    $palette = sticpa_calendar_palette();
    $todayTs = strtotime('today');

    // Eventos ABIERTOS A INSCRIPCIÓN (acción inmediata, suelen ser pocos).
    // Van a la ficha del evento, como en la agenda: ver arriba.
    $available = array();
    foreach ($data['available_events'] as $ev) {
        if (empty($ev['start'])) {
            continue;
        }
        $ts = strtotime(substr($ev['start'], 0, 10));
        if ($ts === false || $ts < $todayTs) {
            continue;
        }
        $available[] = array(
            'ts' => $ts,
            'has_time' => false,
            'type' => 'available_event',
            'title' => $ev['name'],
            // Sin subtítulo: «Abierto a inscripción» y al lado la píldora
            // «Inscríbete» decían lo mismo dos veces (FAM-a13). La píldora
            // basta, y el título respira.
            'subtitle' => '',
            'bucket' => 'available_event',
            'href' => '?internalpage=single_stic_events&action=detail&id=' . rawurlencode($ev['id']),
        );
    }

    $byTs = function ($a, $b) {
        return $a['ts'] <=> $b['ts'];
    };
    usort($available, $byTs);

    return array_slice($available, 0, max(1, (int) $limit));
}

/**
 * HTML del widget "Próximas actividades" de la home. Ligero (sin FullCalendar):
 * una tarjeta con la lista de próximos elementos y un botón al calendario.
 */
function sticpa_home_agenda_html($objSCP)
{
    $data = sticpa_gather_calendar_data($objSCP);
    $items = sticpa_home_agenda_items($data, 5);

    // Sin nada concreto que mostrar (ni eventos abiertos ni próximas sesiones),
    // el widget NO se pinta: vacío solo molesta. La home queda a ancho completo.
    if (empty($items)) {
        return '';
    }

    $palette = sticpa_calendar_palette();
    $calUrl = '?internalpage=single_stic_activities_calendar';

    $calIcon = "<svg viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='2' stroke-linecap='round' stroke-linejoin='round' aria-hidden='true'><rect x='3' y='4' width='18' height='18' rx='2'/><path d='M16 2v4M8 2v4M3 10h18'/></svg>";
    $goIcon = "<svg viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='2.2' stroke-linecap='round' stroke-linejoin='round' aria-hidden='true'><path d='M5 12h14'/><path d='m13 6 6 6-6 6'/></svg>";

    $html = "<section class='stic-agenda' aria-labelledby='stic-agenda-title'>";
    $html .= "<div class='stic-agenda-head'>"
        . "<span class='stic-agenda-ico'>" . $calIcon . "</span>"
        . "<h3 id='stic-agenda-title' class='stic-agenda-title'>" . esc_html__('Próximas actividades', 'sticpa') . "</h3>"
        . "</div>";

    {
        $html .= "<ul class='stic-agenda-list'>";
        foreach ($items as $it) {
            $meta = $palette[$it['bucket']] ?? $palette['upcoming'];
            $day = date_i18n('j', $it['ts']);
            $mon = date_i18n('M', $it['ts']);
            $weekday = date_i18n('D', $it['ts']);
            $timeStr = $it['has_time'] ? date_i18n('H:i', $it['ts']) : '';
            $badge = ($it['type'] === 'available_event')
                ? "<span class='stic-agenda-badge'>" . esc_html__('Inscríbete', 'sticpa') . "</span>"
                : ($timeStr ? "<span class='stic-agenda-time'>" . esc_html($timeStr) . "</span>" : '');

            $html .= "<li class='stic-agenda-item'>"
                . "<a class='stic-agenda-link' href='" . esc_url($it['href']) . "'>"
                . "<span class='stic-agenda-date' aria-hidden='true'>"
                . "<span class='stic-agenda-wd'>" . esc_html($weekday) . "</span>"
                . "<span class='stic-agenda-day'>" . esc_html($day) . "</span>"
                . "<span class='stic-agenda-mon'>" . esc_html($mon) . "</span>"
                . "</span>"
                . "<span class='stic-agenda-body'>"
                . "<span class='stic-agenda-item-title'>"
                . "<span class='stic-agenda-dot' style='background:" . esc_attr($meta['color']) . "' aria-hidden='true'></span>"
                . esc_html($it['title'])
                . "</span>"
                . ($it['subtitle'] ? "<span class='stic-agenda-sub'>" . esc_html($it['subtitle']) . "</span>" : '')
                . "</span>"
                . $badge
                . "</a></li>";
        }
        $html .= "</ul>";
    }

    $html .= "<a class='stic-agenda-cta' href='" . esc_url($calUrl) . "'>"
        . "<span>" . esc_html__('Ver calendario', 'sticpa') . "</span> " . $goIcon
        . "</a>";
    $html .= "</section>";

    return $html;
}
