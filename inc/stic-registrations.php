<?php
/**
 * INSCRIPCIONES — el listado y la ficha.
 * ----------------------------------------------------------------------------
 * Es la pantalla que más miran las familias, y era de las peores. Se pintaba
 * con el renderizador genérico de listados y tenía cuatro problemas de fondo:
 *
 *   1. La cápsula de fecha llevaba `registration_date`: el día en que te
 *      apuntaste. A una familia le da igual haberse apuntado el 14 de marzo;
 *      lo que necesita saber es que el campamento es del 1 al 10 de julio.
 *      Se enseñaba el dato administrativo y se escondía el útil.
 *   2. La acción principal de cada fila era **Editar**. La acción principal de
 *      una inscripción no es cambiarla: es verla, y si acaso pagarla.
 *   3. El título era "Registrations", en inglés y sin traducir.
 *   4. El detalle era el formulario genérico con todo deshabilitado.
 *
 * QUÉ SE PINTA Y DE DÓNDE SALE
 * Las fechas del evento NO están en la inscripción: están en stic_Events. Y
 * pedirlas por inscripción sería un 1+N, justo lo que persigue el plan 011. La
 * solución aquí es no pagar NADA: se aprovecha el transient del calendario
 * (`sticpa_gather_calendar_data`, 300s, que la home ya deja caliente) SOLO SI
 * está caliente. Si no lo está, la tarjeta enseña la fecha de inscripción y ya
 * está: se degrada, pero no añade ni un viaje al CRM. Es la misma doctrina que
 * el plan 029 aplicó al guard anti-duplicado.
 *
 * LOS CAMPOS son los que stic_Registrations tiene de verdad (consultados por
 * MCP). Los `ajmcm_*` son de nuestra adaptación: la clase y el curso escolar
 * del participante y los datos de los tutores. Todos se pintan SOLO si vienen
 * rellenos, así que una instancia que no los use no ve un hueco.
 */

if (!defined('ABSPATH')) {
    exit;
}

// Pagar con tarjeta lo que se debe (plan 041): la ficha de la inscripción lo usa.
require_once __DIR__ . '/stic-pay-card.php';

/**
 * Campos que se piden al CRM para el LISTADO. Cortos a propósito: cada campo
 * de más viaja por cada inscripción.
 */
function sticpa_registration_list_fields()
{
    return array(
        'id',
        'name',
        'status',
        'registration_date',
        'stic_registrations_stic_events_name',
        // El id del evento, de verdad. `ajmcm_eventid_c` existe en el módulo
        // pero está VACÍO en los registros reales (comprobado por MCP): el que
        // vale es el campo `_ida` del enlace. Con él, "Ver la actividad"
        // funciona siempre y no hace falta casar eventos por su nombre.
        'stic_registrations_stic_eventsstic_events_ida',
        'ajmcm_clase_c',
        'ajmcm_curso_escolar_c',
    );
}

/**
 * Campos que se piden para la FICHA. Aquí sí interesa el detalle: es un solo
 * registro y la persona ha entrado a propósito a verlo.
 */
function sticpa_registration_detail_fields()
{
    return array_merge(sticpa_registration_list_fields(), array(
        'attendees',
        'attendance_percentage',
        'attended_hours',
        'participation_type',
        'special_needs',
        'special_needs_description',
        'ajmcm_registration_amount_c',
        'ajmcm_convivencia_c',
        'ajmcm_convivencia_fecha_c',
        'ajmcm_convivencia_precio_c',
        'ajmcm_tutor1_firstname_c',
        'ajmcm_tutor1_lastname_c',
        'ajmcm_tutor1_relationship_c',
        'ajmcm_tutor1_phone_c',
        'ajmcm_tutor1_email_c',
        'ajmcm_tutor2_firstname_c',
        'ajmcm_tutor2_lastname_c',
        'ajmcm_tutor2_relationship_c',
        'ajmcm_tutor2_phone_c',
        'ajmcm_tutor2_email_c',
    ));
}

/**
 * Mapa de datos del evento (por id y por nombre), SIN pagar una sola llamada.
 *
 * Sale del transient del calendario, que la home deja caliente con las fechas
 * de los eventos en los que estás inscrito. Si está frío, se devuelve un array
 * vacío y las tarjetas se apañan con lo que traen. Nunca se calienta desde
 * aquí: calentarlo cuesta el 1+N entero del calendario, y esta pantalla no
 * puede permitírselo.
 *
 * La clave es el NOMBRE normalizado porque es lo único que la inscripción trae
 * del evento (el campo relate `stic_registrations_stic_events_name`).
 */
function sticpa_registration_event_index()
{
    if (!function_exists('sticpa_calendar_cache_key') || !function_exists('get_transient')) {
        return array();
    }
    $cached = get_transient(sticpa_calendar_cache_key());
    if (!is_array($cached) || empty($cached['registered_events']) || !is_array($cached['registered_events'])) {
        return array();
    }
    $index = array();
    foreach ($cached['registered_events'] as $event) {
        $event = (array) $event;
        $name = trim((string) ($event['name'] ?? ''));
        $id   = trim((string) ($event['id'] ?? ''));
        $entry = array('id' => $id, 'name' => $name,
            'start' => (string) ($event['start'] ?? ''), 'end' => (string) ($event['end'] ?? ''));
        // Se indexa por las dos vías: por id, que es exacto, y por nombre, que
        // es el plan B si algún día el enlace no viniera.
        if ($id !== '') {
            $index['id:' . $id] = $entry;
        }
        if ($name !== '') {
            $index['name:' . sticpa_registration_name_key($name)] = $entry;
        }
    }
    return $index;
}

/**
 * Ids de los eventos marcados «Ocultar en el área privada».
 *
 * Es lo que decide qué inscripciones van bajo «Otros eventos» (TODO 30/09/2026):
 * reuniones de monitores, actividades de otra etapa… que te constan pero no son
 * lo que vienes a mirar. La inscripción solo trae el nombre y el id de su
 * evento, no sus campos, así que se pregunta UNA vez por todos los ocultos.
 *
 * Coste: cero si el campo aún no existe (se mira en la definición cacheada de
 * eventos, que ya se paga en otras pantallas), y si existe, una sola consulta
 * de una columna cada 5 minutos para TODO el mundo (el transient no es por
 * persona, porque lo oculto no depende de quién mire). Si algo falla, la
 * respuesta es «ninguno oculto»: las inscripciones salen como siempre.
 *
 * @return array<string,true> id de evento => true
 */
function sticpa_registration_hidden_event_ids($objSCP)
{
    if (!function_exists('sticpa_event_hidden_field') || !function_exists('sticpa_event_field_definition')) {
        return array();
    }
    $field = sticpa_event_hidden_field();
    $cacheKey = 'sticpa_hidden_event_ids';
    if (function_exists('get_transient')) {
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
    }

    $definition = sticpa_event_field_definition($objSCP);
    if ($field === '' || !is_array($definition) || !isset($definition[$field])) {
        return array();   // el campo no existe: no hay nada oculto, y no se consulta
    }

    $rows = $objSCP->getRecordsModule('stic_Events', "(stic_events_cstm.{$field} = 1)", array('id'));
    $ids = array();
    foreach ((is_array($rows) ? $rows : array()) as $row) {
        $id = (string) ($row->name_value_list->id->value ?? '');
        if ($id !== '') {
            $ids[$id] = true;
        }
    }
    if (function_exists('set_transient')) {
        set_transient($cacheKey, $ids, 5 * MINUTE_IN_SECONDS);
    }
    return $ids;
}

/**
 * Clave de comparación de un nombre de evento: sin mayúsculas, sin acentos y
 * sin espacios de más. El nombre viaja por dos caminos distintos (el campo
 * relate y el módulo de eventos) y basta un espacio doble para no casar.
 */
function sticpa_registration_name_key($name)
{
    $name = trim(mb_strtolower((string) $name, 'UTF-8'));
    $name = strtr($name, array(
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u', 'ç' => 'c',
    ));
    return preg_replace('/\s+/', ' ', $name);
}

/**
 * Normaliza una inscripción del CRM a lo que necesita la interfaz.
 *
 * @param object $nvl        name_value_list del registro.
 * @param array  $eventIndex Salida de sticpa_registration_event_index().
 * @param array  $hiddenEvents Salida de sticpa_registration_hidden_event_ids(): si el
 *                           evento está oculto, la inscripción va a «Otros eventos».
 * @return array|null null si es una fila sin nombre (basura).
 */
function sticpa_registration_view_model($nvl, $eventIndex = array(), $hiddenEvents = array())
{
    $val = function ($field) use ($nvl) {
        return isset($nvl->$field->value) ? trim((string) $nvl->$field->value) : '';
    };

    $eventName = $val('stic_registrations_stic_events_name');
    $ownName   = $val('name');
    // El nombre que se enseña es el del EVENTO: es a lo que te has apuntado.
    // El de la inscripción suele ser un código administrativo ("INS-000123").
    $title = $eventName !== '' ? $eventName : $ownName;
    if ($title === '') {
        return null;
    }

    $signedTs = $val('registration_date') !== '' ? strtotime($val('registration_date')) : null;

    // Fechas del evento, si el calendario está caliente. Por id primero.
    $eventId = $val('stic_registrations_stic_eventsstic_events_ida');
    $event = null;
    if ($eventId !== '' && isset($eventIndex['id:' . $eventId])) {
        $event = $eventIndex['id:' . $eventId];
    } elseif ($eventName !== '' && isset($eventIndex['name:' . sticpa_registration_name_key($eventName)])) {
        $event = $eventIndex['name:' . sticpa_registration_name_key($eventName)];
    }
    $startTs = ($event && $event['start'] !== '') ? strtotime($event['start']) : null;
    $endTs   = ($event && $event['end'] !== '') ? strtotime($event['end']) : null;

    // "Ya pasado" se decide por la fecha de FIN del evento (un campamento sigue
    // vigente mientras dura). Sin fechas de evento no se decide nada: una
    // inscripción no se apaga por ser antigua la fecha en que se hizo.
    $refTs = $endTs ?: $startTs;
    $isPast = ($refTs !== null && $refTs < strtotime('today'));

    $resolvedEventId = $eventId !== '' ? $eventId : (string) ($event['id'] ?? '');

    return array(
        'id'         => $val('id'),
        'title'      => $title,
        'own_name'   => $ownName,
        'event_name' => $eventName,
        // El enlace manda sobre la caché: la caché puede estar fría, el
        // enlace viene siempre con el registro.
        'event_id'   => $resolvedEventId,
        'status'     => $val('status'),
        'signed_ts'  => $signedTs,
        'start_ts'   => $startTs,
        'end_ts'     => $endTs,
        'is_past'    => $isPast,
        'event_hidden' => $resolvedEventId !== '' && isset($hiddenEvents[$resolvedEventId]),
        'clase'      => $val('ajmcm_clase_c'),
        'curso'      => $val('ajmcm_curso_escolar_c'),
        'nvl'        => $nvl,
    );
}

/**
 * ¿La inscripción es de un monitor/a o del equipo (`participation_type` organizer / equipo)? (13/12/2026)
 *
 * Quien está en un evento como monitor no paga el precio del evento: sin compromiso de pago anotado, la ficha NO debe decir
 * «pendiente de pagar» ni ofrecer pagar con tarjeta. Si tiene pagos de verdad, se enseñan igual. Espejo en el middleware
 * (`TEAM_PARTICIPATION`, comunicaMiddleware:src/app/profile-registrations.ts): si cambias uno, cambia el otro.
 *
 * @param object|null $nvl name_value_list de la inscripción.
 */
function sticpa_registration_is_team($nvl)
{
    $tipo = strtolower(trim((string) ($nvl->participation_type->value ?? '')));
    return in_array($tipo, array('organizer', 'equipo'), true);
}

/**
 * La línea de "cuándo" de una inscripción, y el icono que le toca.
 *
 * Con fechas del evento manda el evento; sin ellas, se dice claramente que lo
 * que se enseña es la fecha en que te apuntaste, para que nadie la confunda
 * con la fecha de la actividad.
 *
 * @return array{icon:string,text:string}|null
 */
function sticpa_registration_when_line($reg)
{
    $eventLine = sticpa_record_date_line($reg['start_ts'], $reg['end_ts']);
    if ($eventLine !== '') {
        return array('icon' => 'calendar', 'text' => $eventLine);
    }
    if ($reg['signed_ts']) {
        return array(
            'icon' => 'check',
            /* translators: %s = fecha en que se hizo la inscripción */
            'text' => sprintf(__('Te apuntaste el %s', 'sticpa'), sticpa_record_date_line($reg['signed_ts'])),
        );
    }
    return null;
}

/**
 * LISTADO de inscripciones como tarjetas.
 *
 * @param array $rows       Registros del CRM.
 * @param array $definition Definición de campos cacheada (para las etiquetas
 *                          de los desplegables; nunca se enseña la clave cruda).
 */
function sticpa_registrations_list_html($rows, $definition = array(), $hiddenEvents = array())
{
    $eventIndex = sticpa_registration_event_index();

    $models = array();
    foreach ((array) $rows as $row) {
        $nvl = $row->name_value_list ?? null;
        if (!$nvl) {
            continue;
        }
        $model = sticpa_registration_view_model($nvl, $eventIndex, $hiddenEvents);
        if ($model) {
            $models[] = $model;
        }
    }

    if (empty($models)) {
        $viendoA = sticpa_viendo_a_nombre();
        return sticpa_record_empty_html(
            'check',
            ($viendoA !== '')
                /* translators: %s: nombre de pila del participante */
                ? sprintf(__('Todavía no hay inscripciones de %s', 'sticpa'), $viendoA)
                : __('Todavía no tienes ninguna inscripción', 'sticpa'),
            ($viendoA !== '')
                ? __('Cuando haya una, aparecerá aquí con su estado y lo que quede por hacer.', 'sticpa')
                : __('Cuando te apuntes a una actividad aparecerá aquí, con su estado y lo que quede por hacer.', 'sticpa'),
            array('label' => __('Ver actividades abiertas', 'sticpa'), 'url' => '?internalpage=list_stic_events', 'primary' => true)
        );
    }

    // Lo que está por venir, arriba: es donde puede quedar algo por hacer.
    // Lo ya celebrado, abajo y de lo más reciente a lo más antiguo.
    usort($models, function ($a, $b) {
        // "Cerrada" = ya celebrada O cancelada. Una inscripción cancelada no
        // tiene nada pendiente, así que no ocupa la primera pantalla aunque su
        // actividad sea futura.
        $aCerrada = $a['is_past'] || sticpa_record_status_tone($a['status']) === 'danger';
        $bCerrada = $b['is_past'] || sticpa_record_status_tone($b['status']) === 'danger';
        if ($aCerrada !== $bCerrada) {
            return $aCerrada ? 1 : -1;
        }
        $aTs = $a['start_ts'] ?? $a['signed_ts'] ?? PHP_INT_MAX;
        $bTs = $b['start_ts'] ?? $b['signed_ts'] ?? PHP_INT_MAX;
        $cmp = $aTs <=> $bTs;
        // Lo cerrado, de lo más reciente a lo más antiguo: de una inscripción
        // de hace tres años ya no te acuerdas.
        return $aCerrada ? -$cmp : $cmp;
    });

    $cards = array();
    $otherCards = array();   // inscripciones de eventos ocultos: bajo «Otros eventos»
    foreach ($models as $reg) {
        $lines = array();
        $when = sticpa_registration_when_line($reg);
        if ($when) {
            $lines[] = $when;
        }
        // El curso y la clase, en una sola línea: para una familia con varios
        // hijos es lo que distingue una inscripción de otra de un vistazo.
        $aula = array_filter(array(
            sticpa_registration_aula_label($definition, 'ajmcm_curso_escolar_c', $reg['curso']),
            sticpa_registration_aula_label($definition, 'ajmcm_clase_c', $reg['clase']),
        ));
        if (!empty($aula)) {
            $lines[] = array('icon' => 'book', 'text' => implode(' · ', $aula));
        }

        $chips = array();
        $statusLabel = sticpa_registration_status_label($definition, $reg['status']);
        if ($statusLabel !== '') {
            $chips[] = array('label' => $statusLabel, 'tone' => sticpa_record_status_tone($reg['status']));
        }

        $detailUrl = '?internalpage=single_stic_registrations&action=detail&id=' . rawurlencode($reg['id']);

        // SIN barra de acciones, a propósito, y esto se decidió MIRANDO la
        // captura. Primero llevaba "Ver la inscripción": hace exactamente lo
        // mismo que tocar la tarjeta, y encima se llevaba el degradado de
        // marca, que con tres inscripciones aparecía tres veces y dejaba de
        // firmar nada (design.md §3). Luego llevaba "Ver la actividad", que es
        // un atajo de un atajo: la ficha ya ofrece ese enlace como su acción
        // principal. Las dos veces era una fila de botón que no añadía ningún
        // destino nuevo.
        //
        // Sin ella, la tarjeta mide ~50px menos y entran dos inscripciones más
        // sin hacer scroll, que en un móvil de 375px es lo que de verdad
        // importa. Si algún día hay algo que hacer DESDE la lista (pagar un
        // recibo pendiente, firmar una autorización), ese sí es un botón que
        // se gana su sitio: se añade aquí.
        $actions = array();

        $card = array(
            'url'     => $detailUrl,
            // La cápsula lleva la fecha del EVENTO si se sabe; si no, la de la
            // inscripción, que es lo único que hay.
            'ts'      => $reg['start_ts'] ?: $reg['signed_ts'],
            'icon'    => 'check',
            'name'    => $reg['title'],
            'lines'   => $lines,
            'chips'   => $chips,
            'is_past' => $reg['is_past'] || sticpa_record_status_tone($reg['status']) === 'danger',
            'actions' => $actions,
        );
        if (!empty($reg['event_hidden'])) {
            $otherCards[] = $card;
        } else {
            $cards[] = $card;
        }
    }

    // Lo primero, qué es esta pantalla y dónde está lo otro (08/10/2026):
    // «Inscripciones» y «Eventos» se confundían.
    $intro = "<p class='stic-rec-note stic-rec-note--info'>" . sticpa_record_icon('info') . "<span>"
        . esc_html__('Aquí están las actividades y eventos a los que te has apuntado.', 'sticpa') . ' '
        . esc_html__('Si quieres ver a cuáles puedes apuntarte, mira la sección', 'sticpa') . ' '
        . "<a href='" . esc_url('?internalpage=list_stic_events') . "'>" . esc_html__('Eventos', 'sticpa') . "</a>.</span></p>";

    if (empty($otherCards)) {
        return $intro . sticpa_record_list_html($cards);
    }

    // EL PARAGUAS «OTROS EVENTOS» (30/09/2026). Lo que consta pero no es lo que
    // vienes a mirar —reuniones de monitores, actividades de otra etapa— sigue
    // ahí, plegado y contado, debajo de lo principal. Si TODO está bajo el
    // paraguas, se abre: una pantalla con solo un título cerrado parece vacía.
    $html = $intro . (empty($cards) ? '' : sticpa_record_list_html($cards));
    $html .= "<details class='stic-rec-other'" . (empty($cards) ? ' open' : '') . ">"
        . "<summary><span>" . esc_html__('Otros eventos', 'sticpa') . "</span>"
        . "<span class='stic-rec-other-count'>" . (int) count($otherCards) . "</span></summary>"
        . sticpa_record_list_html($otherCards)
        . "</details>";
    return $html;
}

/**
 * La etiqueta del estado de una inscripción para el chip. `uninvited` («No
 * invitado») es un estado interno de monitores y de pruebas: la persona está
 * inscrita y decírselo solo confunde (08/10/2026), así que no se enseña.
 */
function sticpa_registration_status_label($definition, $key)
{
    if (strtolower(trim((string) $key)) === 'uninvited') {
        return '';
    }
    return sticpa_record_enum_label($definition, 'status', $key);
}

/**
 * El curso o la clase de una inscripción, con la ETIQUETA del desplegable
 * («3.º ESO») y no su clave («3_eso»), que es lo que se enseñaba (TODO EV-11).
 *
 * `na` es «no aplica» (CAMPOS.md): no es un curso y no se enseña. Si la
 * definición no trae la etiqueta, la clave cruda es mejor que nada.
 */
function sticpa_registration_aula_label($definition, $field, $key)
{
    $key = trim((string) $key);
    if ($key === '' || strtolower($key) === 'na') {
        return '';
    }
    $label = sticpa_record_enum_label($definition, $field, $key);
    return $label !== '' ? $label : $key;
}

/**
 * Los datos de un tutor, si están. Devuelve null cuando no hay ni nombre: una
 * ficha con "Tutor 1: —" es peor que una ficha sin bloque de tutores.
 */
function sticpa_registration_tutor($nvl, $prefix, $definition)
{
    $val = function ($field) use ($nvl) {
        return isset($nvl->$field->value) ? trim((string) $nvl->$field->value) : '';
    };
    $nombre = trim($val($prefix . '_firstname_c') . ' ' . $val($prefix . '_lastname_c'));
    if ($nombre === '') {
        return null;
    }
    return array(
        'nombre'    => $nombre,
        'parentesco' => sticpa_record_enum_label($definition, $prefix . '_relationship_c', $val($prefix . '_relationship_c')),
        'telefono'  => $val($prefix . '_phone_c'),
        'email'     => $val($prefix . '_email_c'),
    );
}

/**
 * FICHA de una inscripción.
 *
 * @param array $reg        Modelo de sticpa_registration_view_model().
 * @param array $definition Definición de campos cacheada del módulo.
 * @param array $extra      Lo que la página ha averiguado aparte (EV-2/6/7):
 *   'aviso'       => nota tras guardar (sticpa_registration_saved_note()),
 *   'pago'        => sticpa_registration_payment_state() (plan 041),
 *   'metodos'     => clave => etiqueta de `payment_method`,
 *   'pagar_url'   => a dónde lleva «Pagar con tarjeta» si no hay compromiso,
 *   'esperando'   => recién vuelto del TPV: no se ofrece pagar otra vez,
 *   'derechos'    => sticpa_registration_manage_rights(),
 *   'gestion'     => HTML de sticpa_registration_manage_html().
 */
function sticpa_registration_detail_html($reg, $definition = array(), $extra = array())
{
    $nvl = $reg['nvl'];
    $val = function ($field) use ($nvl) {
        return isset($nvl->$field->value) ? trim((string) $nvl->$field->value) : '';
    };

    $statusLabel = sticpa_registration_status_label($definition, $reg['status']);
    $tone = sticpa_record_status_tone($reg['status']);

    $chips = array();
    if ($statusLabel !== '') {
        $chips[] = array('label' => $statusLabel, 'tone' => $tone);
    }
    if ($reg['is_past']) {
        $chips[] = array('label' => __('Ya celebrado', 'sticpa'), 'tone' => 'past');
    }

    // --- Avisos: lo que hay que saber antes que nada ---
    $notes = array();
    if (!empty($extra['aviso'])) {
        $notes[] = $extra['aviso'];
    }
    if ($tone === 'danger' && $statusLabel !== '') {
        $notes[] = array(
            'tone' => 'danger',
            /* translators: %s = estado de la inscripción, ya traducido por el CRM */
            'text' => sprintf(__('Esta inscripción está en estado «%s». Si crees que es un error, habla con tu delegación.', 'sticpa'), $statusLabel),
        );
    } elseif ($tone === 'warn' && $statusLabel !== '') {
        $notes[] = array(
            'tone' => 'warn',
            'text' => __('Todavía no está confirmada. Tu delegación la revisará y te avisará; no hace falta que hagas nada más.', 'sticpa'),
        );
    }
    $needsText = $val('special_needs_description');
    if ($needsText !== '') {
        $notes[] = array('tone' => 'info', 'icon' => 'info', 'text' => $needsText);
    }

    // --- El importe, si lo hay, es EL dato de la ficha ---
    $headline = null;
    $importe = $val('ajmcm_registration_amount_c');
    if ($importe !== '' && (float) $importe > 0) {
        $headline = array(
            'label' => __('Importe de la inscripción', 'sticpa'),
            'text'  => (string) formatValue($importe, 'currency'),
        );
    }

    // --- Datos clave ---
    $facts = array();
    // Solo si la cabecera está ocupada por las fechas del EVENTO. Si no, la
    // cabecera ya dice "Te apuntaste el…" y repetirlo aquí es decir dos veces
    // lo mismo en media pantalla (design.md §5).
    $when = sticpa_registration_when_line($reg);
    if ($reg['signed_ts'] && ($when['icon'] ?? '') === 'calendar') {
        $facts[] = array(
            'icon'  => 'check',
            'label' => __('Fecha de inscripción', 'sticpa'),
            'text'  => sticpa_record_date_line($reg['signed_ts']),
        );
    }
    $curso = sticpa_registration_aula_label($definition, 'ajmcm_curso_escolar_c', $reg['curso']);
    if ($curso !== '') {
        $facts[] = array('icon' => 'book', 'label' => __('Curso escolar', 'sticpa'), 'text' => $curso);
    }
    $clase = sticpa_registration_aula_label($definition, 'ajmcm_clase_c', $reg['clase']);
    if ($clase !== '') {
        $facts[] = array('icon' => 'users', 'label' => __('Clase', 'sticpa'), 'text' => $clase);
    }
    // «Tipo de participación» solo si NO es el de siempre (FAM-a12): el área
    // guarda todas las inscripciones como 'attendant', así que era el mismo
    // dato para todas las familias y sonaba a CRM. Si alguien lo cambia a mano
    // en el CRM (p. ej. monitor), entonces sí dice algo.
    $tipo = ($val('participation_type') !== 'attendant')
        ? sticpa_record_enum_label($definition, 'participation_type', $val('participation_type'))
        : '';
    if ($tipo !== '') {
        $facts[] = array('icon' => 'tag', 'label' => __('Tipo de participación', 'sticpa'), 'text' => $tipo);
    }
    // La asistencia solo tiene sentido cuando la actividad ya ha empezado.
    $pct = $val('attendance_percentage');
    if ($pct !== '' && (float) $pct > 0) {
        $facts[] = array(
            'icon'  => 'clock',
            'label' => __('Asistencia', 'sticpa'),
            /* translators: %s = porcentaje de asistencia */
            'text'  => sprintf(__('%s %%', 'sticpa'), rtrim(rtrim(number_format_i18n((float) $pct, 1), '0'), ',.')),
        );
    }
    // El número de plazas de la inscripción solo se enseña si es más de una:
    // "1 persona" no le dice nada a nadie.
    $attendees = (int) $val('attendees');
    if ($attendees > 1) {
        $facts[] = array(
            'icon'  => 'users',
            'label' => __('Personas', 'sticpa'),
            /* translators: %d = número de personas de la inscripción */
            'text'  => sprintf(_n('%d persona', '%d personas', $attendees, 'sticpa'), $attendees),
        );
    }
    // Lo que contestó al inscribirse (EV-6). El texto de la opción ya se
    // entiende solo («Sí, voy en autobús»): no hace falta ir a buscar la
    // pregunta al evento.
    // Una respuesta LIBRE («3», «Ana, 6 años») no se entiende sin su
    // pregunta: esa sí lleva la pregunta del evento como etiqueta.
    $libres = array();
    foreach ((array) ($extra['preguntas'] ?? array()) as $q) {
        if (!empty($q['libre'])) {
            $libres[$q['campo']] = $q['pregunta'];
        }
    }
    $respuestas = array();
    foreach (sticpa_event_question_answer_fields() as $campo) {
        if ($val($campo) !== '') {
            $respuestas[$campo] = $val($campo);
        }
    }
    $i = 0;
    foreach ($respuestas as $campo => $respuesta) {
        $i++;
        $facts[] = array(
            'icon'  => 'check',
            'label' => isset($libres[$campo]) ? $libres[$campo] : (count($respuestas) > 1
                /* translators: %d = número de la respuesta */
                ? sprintf(__('Tu respuesta (%d)', 'sticpa'), $i)
                : __('Tu respuesta', 'sticpa')),
            'text'  => $respuesta,
        );
    }
    // EL PAGO, en una línea y con lo que toca hacer (plan 041). Sin enlace
    // al «compromiso»: esa palabra no es de las familias, y lo que se viene a
    // mirar aquí es si está pagado y, si no, cómo se paga.
    $pago = (array) ($extra['pago'] ?? array());
    $pagoUi = sticpa_payment_state_ui($pago, (array) ($extra['metodos'] ?? array()), !empty($extra['esperando']));
    if ($pagoUi['fact'] !== null) {
        $facts[] = $pagoUi['fact'];
    }
    // El nombre del registro en el CRM («Ana Pérez - Foro | 2026») NO se
    // enseña (02/10/2026): salía como «Referencia» y a nadie le dice nada. Si
    // hay que localizar una inscripción por teléfono, con la persona y la
    // actividad basta.

    // --- Quién responde por el participante ---
    // Es LO que distingue esta pantalla del resto: aquí quien lee suele ser la
    // madre o el padre que hizo la inscripción, y necesita comprobar de un
    // vistazo que el teléfono que dejó es el bueno.
    $sections = array();
    $tutores = array_filter(array(
        sticpa_registration_tutor($nvl, 'ajmcm_tutor1', $definition),
        sticpa_registration_tutor($nvl, 'ajmcm_tutor2', $definition),
    ));
    if (!empty($tutores)) {
        $body = "<ul class='stic-rec-people'>";
        foreach ($tutores as $tutor) {
            $body .= "<li class='stic-rec-person'>";
            $body .= "<span class='stic-rec-person-ico'>" . sticpa_record_icon('user') . "</span>";
            $body .= "<span class='stic-rec-person-body'>";
            $body .= "<span class='stic-rec-person-name'>" . esc_html($tutor['nombre']) . "</span>";
            $meta = array_filter(array($tutor['parentesco'], $tutor['telefono'], $tutor['email']));
            if (!empty($meta)) {
                $body .= "<span class='stic-rec-person-meta'>" . esc_html(implode(' · ', $meta)) . "</span>";
            }
            $body .= "</span>";
            // El teléfono, pulsable: media pantalla de móvil y una llamada.
            if ($tutor['telefono'] !== '') {
                $tel = preg_replace('/[^0-9+]/', '', $tutor['telefono']);
                $body .= "<a class='stic-rec-person-call' href='tel:" . esc_attr($tel) . "'"
                    . " aria-label='" . esc_attr(sprintf(__('Llamar a %s', 'sticpa'), $tutor['nombre'])) . "'>"
                    . sticpa_record_icon('go') . "</a>";
            }
            $body .= "</li>";
        }
        $body .= "</ul>";
        $sections[] = array(
            'title' => __('Personas de contacto', 'sticpa'),
            'body'  => $body,
            'raw'   => true,
        );
    }

    // --- ¿Necesitas cambiar algo? (EV-2) ---
    if (!empty($extra['gestion'])) {
        $sections[] = array(
            'title' => __('¿Necesitas cambiar algo?', 'sticpa'),
            'body'  => $extra['gestion'],
            'raw'   => true,
            'class' => 'stic-reg-gestion-sec',
        );
    } elseif (!empty($extra['derechos']['motivo'])) {
        $notes[] = array('tone' => 'info', 'icon' => 'info', 'text' => $extra['derechos']['motivo']);
    }

    if ($pagoUi['note'] !== null) {
        $notes[] = $pagoUi['note'];
    }

    // --- Qué se puede hacer desde aquí ---
    $actions = array();
    // Pagar, si hay algo que pagar. Lo que se cobra es el PAGO pendiente (su
    // importe, no el precio del evento); sin compromiso anotado, por el precio
    // del evento, como antes. Nunca en una inscripción cancelada.
    $pagarUrl = '';
    if ($tone !== 'danger' && in_array($pago['estado'] ?? '', array('pendiente', 'devuelto'), true) && empty($extra['esperando'])) {
        $pagarUrl = sticpa_pay_url($pago['pago_id']);
    } elseif ($tone !== 'danger' && ($pago['estado'] ?? '') === 'sin_compromiso' && !$reg['is_past'] && empty($extra['esperando'])) {
        $pagarUrl = (string) ($extra['pagar_url'] ?? '');
    }
    // Si hay algo que pagar, pagar es LA acción de la pantalla; si no, ver la
    // actividad.
    if ($pagarUrl !== '') {
        $actions[] = array(
            /* translators: %s = importe, ya formateado */
            'label' => sprintf(__('Pagar %s con tarjeta', 'sticpa'), (string) formatValue((string) $pago['importe'], 'currency')),
            'url' => $pagarUrl,
            'primary' => true,
            'icon' => 'go',
        );
    }
    if ($reg['event_id'] !== '') {
        $actions[] = array(
            'label'   => __('Ver la actividad', 'sticpa'),
            'url'     => '?internalpage=single_stic_events&action=detail&id=' . rawurlencode($reg['event_id']),
            'primary' => $pagarUrl === '',
            'icon'    => 'go',
        );
    }

    return sticpa_record_detail_html(array(
        'back'     => array('url' => '?internalpage=list_stic_registrations', 'label' => (sticpa_viendo_a_nombre() !== '')
            /* translators: %s: nombre de pila del participante */
            ? sprintf(__('Inscripciones de %s', 'sticpa'), sticpa_viendo_a_nombre())
            : __('Mis inscripciones', 'sticpa')),
        'title'    => $reg['title'],
        'meta'     => array($when ?: array('icon' => 'calendar', 'text' => '')),
        'chips'    => $chips,
        'headline' => $headline,
        'notes'    => $notes,
        'facts'    => $facts,
        'sections' => $sections,
        'actions'  => $actions,
    ));
}

/* ==========================================================================
   GESTIONAR LA INSCRIPCIÓN — preguntas, pago, cancelar y modificar
   (TODO EV-6, EV-7 y EV-2, 25/09/2026)
   --------------------------------------------------------------------------
   Hasta aquí, desde el área solo se podía APUNTARSE: ni contestar a lo que la
   actividad necesita saber, ni dejar el pago en marcha, ni borrarse ni
   corregir nada. Tres piezas, y las tres pasan por el mismo formulario y el
   mismo handler (`prefix_admin_single_stic_registrations()`):

     · PREGUNTAS SIMPLES (EV-6). Un evento sí/no con una o dos preguntas
       («¿vas en autobús?») no debería necesitar un formulario web avanzado.
     · EL PAGO (EV-7). Una actividad con precio deja creado su compromiso de
       pago al inscribirse, con el medio que elija la persona.
     · CANCELAR Y MODIFICAR (EV-2). Mientras el plazo esté abierto.
   ========================================================================== */

/* ---- 1. Preguntas simples (EV-6) --------------------------------------- */

/**
 * Las parejas «pregunta del evento → respuesta de la inscripción».
 *
 * ⚠️ NOMBRES PROPUESTOS, NO CREADOS (25/09/2026). Ver `CAMPOS.md` → Eventos →
 * «Preguntas simples». Hasta que existan en Studio, el área no los pide ni
 * enseña nada: cada campo se cruza con la definición del CRM antes de usarlo.
 * Si se crean con otro nombre, se cambia aquí (o con el filtro) y ya está.
 */
function sticpa_event_question_fields()
{
    return (array) apply_filters('sticpa_event_question_fields', array(
        array('evento' => 'ajmcm_pregunta_1_c', 'respuesta' => 'ajmcm_respuesta_1_c'),
        array('evento' => 'ajmcm_pregunta_2_c', 'respuesta' => 'ajmcm_respuesta_2_c'),
    ));
}

/** Los campos de `stic_Events` con las preguntas. */
function sticpa_event_question_event_fields()
{
    return array_values(array_filter(array_map(function ($p) {
        return (string) ($p['evento'] ?? '');
    }, sticpa_event_question_fields())));
}

/** Los campos de `stic_Registrations` donde se guardan las respuestas. */
function sticpa_event_question_answer_fields()
{
    return array_values(array_filter(array_map(function ($p) {
        return (string) ($p['respuesta'] ?? '');
    }, sticpa_event_question_fields())));
}

/**
 * Una pregunta tal como se escribe en el CRM → pregunta y opciones.
 *
 * El formato es el que se escribe en una caja de texto sin pensar:
 *
 *     Sí, voy en autobús;No, voy por mi cuenta
 *     ¿Cómo vienes? | Sí, voy en autobús; No, voy por mi cuenta
 *     ¿Vendrán familiares? Indica cuántos            ← pregunta ABIERTA
 *
 * Las opciones van separadas por `;` (no por comas: «Sí, voy en autobús» lleva
 * una). La pregunta es opcional y va delante de una `|`.
 *
 * PREGUNTA ABIERTA (01/12/2026): un texto sin `;` (o con la `|` y nada
 * detrás) es una pregunta de respuesta libre, OPCIONAL: «¿Vendrán familiares?
 * Si no, déjalo en blanco». Antes se ignoraba y la pregunta no salía (la salida
 * a Tortosa tenía dos así). Lo que sigue sin valer es una lista con una sola
 * opción («Sí;» o «¿Vienes? | Sí»): se ignora, antes que obligar a contestar lo
 * único que hay.
 *
 * @return array|null pregunta (puede ser ''), opciones (2 o más); o pregunta,
 *                    opciones vacías y 'libre' => true.
 */
function sticpa_event_question_parse($raw)
{
    $t = function_exists('mcm_cuerpo_normalizar')
        ? mcm_cuerpo_normalizar((string) $raw)
        : trim(html_entity_decode((string) $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $t = trim(preg_replace('/\s+/u', ' ', $t));
    if ($t === '') {
        return null;
    }
    $pregunta = '';
    $conBarra = strpos($t, '|') !== false;
    if ($conBarra) {
        list($pregunta, $t) = explode('|', $t, 2);
        $t = trim($t);
    }
    $libre = $conBarra ? $t === '' : strpos($t, ';') === false;
    if ($libre) {
        $pregunta = trim($conBarra ? $pregunta : $t);
        return $pregunta === '' ? null : array('pregunta' => $pregunta, 'opciones' => array(), 'libre' => true);
    }
    $opciones = array();
    foreach (explode(';', $t) as $op) {
        $op = trim($op);
        // 255: lo que cabe en el campo de la respuesta.
        $op = function_exists('mb_substr') ? mb_substr($op, 0, 255, 'UTF-8') : substr($op, 0, 255);
        if ($op !== '' && !in_array($op, $opciones, true)) {
            $opciones[] = $op;
        }
    }
    if (count($opciones) < 2) {
        return null;
    }
    return array('pregunta' => trim($pregunta), 'opciones' => $opciones);
}

/**
 * Las preguntas de un evento que se pueden contestar AQUÍ: las que tienen
 * texto en el evento Y su campo de respuesta existe en la inscripción.
 *
 * @param object $eventNvl   name_value_list del evento.
 * @param array  $regDefinition Definición de `stic_Registrations` (la de
 *                           sticpa_registration_definition()).
 * @return array lista de n, campo (el de la respuesta), pregunta, opciones.
 */
function sticpa_event_questions($eventNvl, $regDefinition)
{
    $out = array();
    if (!$eventNvl) {
        return $out;
    }
    $n = 0;
    foreach (sticpa_event_question_fields() as $par) {
        $n++;
        $campoEvento = (string) ($par['evento'] ?? '');
        $campoRespuesta = (string) ($par['respuesta'] ?? '');
        if ($campoEvento === '' || $campoRespuesta === '' || !isset($regDefinition[$campoRespuesta])) {
            continue;
        }
        $q = sticpa_event_question_parse($eventNvl->$campoEvento->value ?? '');
        if ($q === null) {
            continue;
        }
        $out[] = array('n' => $n, 'campo' => $campoRespuesta) + $q;
    }
    return $out;
}

/**
 * Los campos de formulario de las preguntas: un grupo de opciones cada una.
 * El valor que viaja es el NÚMERO de la opción, no su texto: así se comprueba
 * en el servidor contra el evento (sticpa_event_questions_resolve()) y no se
 * puede guardar una respuesta que no estaba entre las opciones.
 *
 * @param array $questions Salida de sticpa_event_questions().
 * @param object|null $regNvl La inscripción, al editar (para marcar lo que ya
 *                    se contestó).
 */
function sticpa_event_question_form_fields($questions, $regNvl = null)
{
    $fields = array();
    foreach ($questions as $i => $q) {
        if (!empty($q['libre'])) {
            $campo = $q['campo'];
            $fields[] = array(
                'name' => $campo . '_row',
                'type' => 'html',
                'posts' => array($campo),
                'html' => sticpa_registration_text_question_html($campo, $q['pregunta'],
                    $regNvl ? trim((string) ($regNvl->$campo->value ?? '')) : ''),
            );
            continue;
        }
        $opciones = array();
        foreach ($q['opciones'] as $k => $op) {
            $opciones[(string) ($k + 1)] = array('title' => $op);
        }
        $actual = '';
        if ($regNvl) {
            $campo = $q['campo'];
            $guardada = trim((string) ($regNvl->$campo->value ?? ''));
            $pos = array_search($guardada, $q['opciones'], true);
            if ($pos !== false) {
                $actual = (string) ($pos + 1);
            }
        }
        $label = $q['pregunta'] !== ''
            ? $q['pregunta']
            : (count($questions) > 1
                /* translators: %d = número de la pregunta */
                ? sprintf(__('Elige una opción (%d)', 'sticpa'), $i + 1)
                : __('Elige una opción', 'sticpa'));
        $fields[] = array(
            'name' => $q['campo'] . '_row',
            'type' => 'html',
            // El <input> lo pinta la tarjeta: se declara para que se guarde.
            'posts' => array($q['campo']),
            'html' => sticpa_registration_choice_html($q['campo'], $label, $opciones, $actual),
        );
    }
    return $fields;
}

/**
 * Un grupo de opciones como TARJETAS (el componente de design-system §4,
 * «tarjetas de opción», en su versión compacta): se toca la tarjeta entera,
 * no un circulito de 20 px. Obligatorio: sin elegir no se manda.
 *
 * @param string $name    Nombre del campo (y id del grupo, para
 *                        `data-visible-when`).
 * @param array  $options clave => array('title', 'icon'?, 'desc'?).
 * @param string $aside   HTML a la derecha de la pregunta (el precio).
 */
function sticpa_registration_choice_html($name, $label, $options, $current = '', $aside = '')
{
    $labelId = $name . '_label';
    $html = "<li class='stic-option-row stic-choice'>"
        . "<div class='stic-choice-head'><span class='stic-choice-label' id='" . esc_attr($labelId) . "'>" . esc_html($label) . "</span>" . $aside . "</div>"
        . "<div class='stic-option-grid stic-choice-grid' role='radiogroup' aria-labelledby='" . esc_attr($labelId) . "' id='" . esc_attr($name) . "'>";
    foreach ($options as $key => $op) {
        $checked = ($current !== '' && (string) $current === (string) $key) ? ' checked' : '';
        $html .= "<label class='stic-option-card stic-choice-card'>"
            . "<input type='radio' name='" . esc_attr($name) . "' value='" . esc_attr((string) $key) . "' required{$checked}>"
            . "<span class='stic-option-title'>" . ($op['icon'] ?? '') . "<span>" . esc_html($op['title']) . "</span></span>"
            . (!empty($op['desc']) ? "<span class='stic-option-desc'>" . esc_html($op['desc']) . "</span>" : '')
            . "</label>";
    }
    return $html . "</div></li>";
}

/**
 * Una pregunta ABIERTA: un cuadro de texto, opcional («si no, déjalo en
 * blanco» lo escribe quien pone la pregunta). Cabe lo que cabe en el campo de
 * la respuesta.
 */
function sticpa_registration_text_question_html($name, $label, $current = '')
{
    return "<li class='stic-option-row stic-choice stic-text-question'>"
        . "<label class='stic-choice-label' for='" . esc_attr($name) . "'>" . esc_html($label) . "</label>"
        . "<textarea id='" . esc_attr($name) . "' name='" . esc_attr($name) . "' rows='2' maxlength='" . (int) sticpa_registration_text_max() . "'"
        . " placeholder='" . esc_attr__('Opcional', 'sticpa') . "'>" . esc_textarea($current) . "</textarea>"
        . "</li>";
}

/** Lo que cabe en una respuesta libre y en los comentarios (varchar(255) en el CRM). */
function sticpa_registration_text_max()
{
    return 255;
}

/**
 * Un texto libre de la persona, listo para el CRM: sin etiquetas ni caracteres
 * de control, sin espacios de más y cortado a lo que cabe.
 */
function sticpa_registration_clean_text($raw)
{
    $t = (string) $raw;
    // Etiquetas fuera, pero sin comerse un «<3» (strip_tags se llevaba lo que sigue).
    $t = preg_replace('#<[^<>]*>#', '', $t);
    $t = function_exists('sanitize_textarea_field') ? sanitize_textarea_field($t) : $t;
    $t = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $t));
    $t = preg_replace("/[ \t]+/u", ' ', $t);
    return function_exists('mb_substr') ? mb_substr($t, 0, sticpa_registration_text_max(), 'UTF-8') : substr($t, 0, sticpa_registration_text_max());
}

/**
 * Cambia el número de opción que llega del formulario por su TEXTO, que es lo
 * que se guarda (se lee en el CRM sin tener que ir al evento). Si alguna
 * pregunta se queda sin contestar o con un número que no existe, false: no se
 * guarda nada. Las preguntas abiertas no son obligatorias: su texto, limpio.
 */
function sticpa_event_questions_resolve($questions, &$moduleData)
{
    foreach ($questions as $q) {
        $campo = $q['campo'];
        if (!empty($q['libre'])) {
            $moduleData[$campo] = sticpa_registration_clean_text($moduleData[$campo] ?? '');
            continue;
        }
        $idx = isset($moduleData[$campo]) ? (int) $moduleData[$campo] : 0;
        if ($idx < 1 || $idx > count($q['opciones'])) {
            return false;
        }
        $moduleData[$campo] = $q['opciones'][$idx - 1];
    }
    return true;
}

/**
 * LA definición de `stic_Registrations` para inscribirse, ver y editar: una
 * sola lista, una sola clave de caché (el mismo cuidado que
 * sticpa_event_field_definition()). Lleva `status` —así nunca viene vacía y
 * se cachea aunque las respuestas aún no existan— y los campos de respuesta.
 */
function sticpa_registration_definition($objSCP)
{
    if (!function_exists('sticpa_cached_field_definition') || $objSCP === null) {
        return array();
    }
    $def = sticpa_cached_field_definition($objSCP, 'stic_Registrations', array_merge(
        array('status', 'participation_type', 'ajmcm_tutor1_relationship_c', 'ajmcm_tutor2_relationship_c',
            'ajmcm_curso_escolar_c', 'ajmcm_clase_c'),
        sticpa_event_question_answer_fields()
    ));
    return is_array($def) ? $def : array();
}

/** Los campos de respuesta que EXISTEN en el CRM (para pedirlos en la ficha). */
function sticpa_registration_existing_answer_fields($regDefinition)
{
    return array_values(array_filter(sticpa_event_question_answer_fields(), function ($f) use ($regDefinition) {
        return isset($regDefinition[$f]);
    }));
}

/* ---- 2. El pago (EV-7) ------------------------------------------------- */

/** El precio del evento, o 0 si no tiene (un 0,00 es el valor por defecto). */
function sticpa_event_price($eventNvl)
{
    $raw = trim((string) ($eventNvl->price->value ?? ''));
    $raw = str_replace(',', '.', $raw);
    return is_numeric($raw) && (float) $raw > 0 ? round((float) $raw, 2) : 0.0;
}

/** Un desplegable de la definición del CRM → clave => etiqueta. */
function sticpa_crm_enum_options($definition, $field)
{
    $out = array();
    foreach ((array) ($definition[$field]['options'] ?? array()) as $key => $item) {
        $name = is_array($item) ? (string) ($item['name'] ?? $key) : (string) $key;
        $label = is_array($item) ? (string) ($item['value'] ?? $name) : (string) $item;
        if (trim($name) !== '') {
            $out[$name] = $label !== '' ? $label : $name;
        }
    }
    return $out;
}

/**
 * Los medios de pago que se ofrecen al inscribirse, con la etiqueta del CRM.
 *
 * Se ofrecen SOLO los que existen en el desplegable del CRM (se lee su
 * definición, que sí trae las opciones). La API acepta cualquier cadena en un
 * `enum` sin rechistar, y en `CAMPOS.md` solo están confirmadas `direct_debit`
 * y `card`: una clave inventada no daría error, se guardaría rota. Así que la
 * lista de abajo es de CANDIDATAS; lo que sale es lo que el CRM dice que hay.
 *
 * `card` es distinto de los demás: no se deja un compromiso, se pasa al
 * formulario de pago con tarjeta (ver el handler).
 */
function sticpa_registration_payment_methods($objSCP)
{
    if ($objSCP === null || !function_exists('sticpa_cached_field_definition')) {
        return array();
    }
    // La misma lista que el formulario de pago: una sola clave de caché.
    $def = sticpa_cached_field_definition($objSCP, 'stic_Payment_Commitments', array('payment_method'));
    $crm = sticpa_crm_enum_options($def, 'payment_method');
    $candidatas = (array) apply_filters('sticpa_registration_payment_methods',
        array('bizum', 'transfer', 'transfer_received', 'cash', 'direct_debit', 'card'));
    $out = array();
    foreach ($candidatas as $key) {
        if (isset($crm[$key])) {
            $out[$key] = $crm[$key];
        }
    }
    return $out;
}

/** El tipo de cobro de una inscripción a una actividad. */
function sticpa_registration_payment_type()
{
    // `services` es el que pone el propio CRM a los compromisos que crea para
    // las convivencias (visto por MCP el 25/09/2026); `fee` (cuota) es para las
    // cuotas del curso. Ver CAMPOS.md → Compromisos de pago.
    return (string) apply_filters('sticpa_registration_payment_type', 'services');
}

/** El icono de cada medio de pago (los que no conocemos, sin icono). */
function sticpa_payment_method_icon($key)
{
    $map = array(
        'bizum' => 'phone',
        'transfer' => 'swap',
        'transfer_received' => 'swap',
        'cash' => 'cash',
        'direct_debit' => 'bank',
        'card' => 'card',
    );
    return isset($map[$key]) ? sticpa_record_icon($map[$key]) : '';
}

/**
 * LA CUENTA YA GUARDADA para domiciliar (01/12/2026): casi todas las familias
 * pagan por recibo y su cuenta ya está en el CRM. Si quien paga —o, si no, la
 * propia persona que se inscribe: en los menores la cuenta suele estar en su
 * ficha, con el titular escrito— tiene «Domiciliación» y un IBAN SEPA válido,
 * se ofrece por defecto con esa cuenta y no se pide el IBAN otra vez.
 *
 * La persona sale de la SESIÓN (sticpa_registration_payer()), nunca de la
 * petición. La cuenta no sale entera de aquí: se pinta tapada y al guardar se
 * vuelve a leer en el servidor.
 *
 * @return array|null iban, titular, contacto (de qué ficha sale).
 */
function sticpa_registration_saved_account($objSCP)
{
    if ($objSCP === null || !function_exists('sticpa_fp_read') || !function_exists('sticpa_fp_iban_is_sepa')) {
        return null;
    }
    $personas = sticpa_registration_payer();
    $ids = array_values(array_unique(array_filter(array(
        (string) $personas['pagador'],
        (string) ($_SESSION['scp_user_id'] ?? ''),
    ))));
    foreach ($ids as $id) {
        $ficha = sticpa_fp_read($objSCP, $id);
        if (!empty($ficha['ok']) && $ficha['forma'] === sticpa_fp_direct_debit_key() && sticpa_fp_iban_is_sepa($ficha['iban'])) {
            return array('iban' => $ficha['iban'], 'titular' => $ficha['titular'], 'contacto' => $id);
        }
    }
    return null;
}

/**
 * Los campos del formulario de inscripción para el pago: la pregunta con el
 * precio al lado y los medios como tarjetas. Nada más: el precio se ve, y lo
 * que pasa después se ve al elegir (el IBAN solo con domiciliación).
 *
 * Con una cuenta ya guardada (sticpa_registration_saved_account()), la
 * domiciliación con esa cuenta sale ELEGIDA y sola; los demás medios, plegados
 * bajo «Pagar de otra forma», por si alguien lo prefiere.
 */
function sticpa_registration_payment_form_fields($price, $methods, $cuenta = null)
{
    if ($price <= 0 || empty($methods)) {
        return array();
    }
    if ($cuenta !== null && isset($methods['direct_debit'])) {
        return array(array(
            'name' => 'sticpa_pago_row',
            'type' => 'html',
            'posts' => array('sticpa_pago_metodo'),
            'html' => sticpa_registration_saved_account_choice_html($price, $methods, $cuenta),
        ));
    }
    $opciones = array();
    foreach ($methods as $key => $label) {
        $opciones[$key] = array(
            'title' => $label,
            'icon' => sticpa_payment_method_icon($key),
            // Lo único que no se deduce del nombre: con tarjeta se paga ya.
            'desc' => $key === 'card' ? __('Pago online', 'sticpa') : '',
        );
    }
    $fields = array();
    $fields[] = array(
        'name' => 'sticpa_pago_row',
        'type' => 'html',
        'posts' => array('sticpa_pago_metodo'),
        'html' => sticpa_registration_choice_html(
            'sticpa_pago_metodo',
            __('¿Cómo pagas?', 'sticpa'),
            $opciones,
            '',
            "<span class='stic-choice-price'>" . esc_html((string) formatValue((string) $price, 'currency')) . "</span>"
        ),
    );
    if (isset($methods['direct_debit'])) {
        // Obligatorio cuando se ve: el JS de los campos condicionales le quita
        // el `required` mientras está escondido (js/stic-ui.js). El servidor
        // comprueba además que sea un IBAN de verdad.
        $fields[] = array(
            'name' => 'sticpa_pago_iban',
            'type' => 'text',
            'label' => __('IBAN', 'sticpa'),
            'required' => true,
            'placeholder' => 'ES00 0000 0000 0000 0000 0000',
            'attributes' => array(
                'data-visible-when' => 'sticpa_pago_metodo:direct_debit',
                'autocomplete' => 'off',
                'spellcheck' => 'false',
            ),
        );
    }
    return $fields;
}

/** «¿Cómo pagas?» con la domiciliación de la cuenta guardada elegida y el resto plegado. */
function sticpa_registration_saved_account_choice_html($price, $methods, $cuenta)
{
    $mask = function_exists('sticpa_fp_mask') ? sticpa_fp_mask($cuenta['iban']) : '';
    $desc = ($cuenta['titular'] ?? '') !== ''
        /* translators: 1 = cuenta tapada, 2 = titular */
        ? sprintf(__('Cuenta %1$s · %2$s', 'sticpa'), $mask, $cuenta['titular'])
        /* translators: %s = cuenta tapada */
        : sprintf(__('Cuenta %s', 'sticpa'), $mask);
    $card = function ($key, $title, $desc, $checked) {
        return "<label class='stic-option-card stic-choice-card'>"
            . "<input type='radio' name='sticpa_pago_metodo' value='" . esc_attr($key) . "' required" . ($checked ? ' checked' : '') . ">"
            . "<span class='stic-option-title'>" . sticpa_payment_method_icon($key) . "<span>" . esc_html($title) . "</span></span>"
            . ($desc !== '' ? "<span class='stic-option-desc'>" . esc_html($desc) . "</span>" : '')
            . "</label>";
    };
    $html = "<li class='stic-option-row stic-choice'>"
        . "<div class='stic-choice-head'><span class='stic-choice-label' id='sticpa_pago_metodo_label'>" . esc_html__('¿Cómo pagas?', 'sticpa') . "</span>"
        . "<span class='stic-choice-price'>" . esc_html((string) formatValue((string) $price, 'currency')) . "</span></div>"
        . "<div class='stic-option-grid stic-choice-grid stic-choice-grid--one' role='radiogroup' aria-labelledby='sticpa_pago_metodo_label' id='sticpa_pago_metodo'>"
        . $card('direct_debit', (string) $methods['direct_debit'], $desc, true)
        . "</div>";
    $otros = array_diff_key($methods, array('direct_debit' => true));
    if (!empty($otros)) {
        $html .= "<details class='stic-choice-more'><summary>" . esc_html__('Pagar de otra forma', 'sticpa') . "</summary>"
            . "<div class='stic-option-grid stic-choice-grid' role='radiogroup' aria-labelledby='sticpa_pago_metodo_label'>";
        foreach ($otros as $key => $label) {
            $html .= $card($key, (string) $label, $key === 'card' ? __('Pago online', 'sticpa') : '', false);
        }
        $html .= "</div></details>";
    }
    return $html . "</li>";
}

/** El IBAN sin espacios y en mayúsculas (así se guarda, ver CAMPOS.md). */
function sticpa_iban_normalize($iban)
{
    return preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $iban));
}

/** ¿Es un IBAN bien formado? Dígitos de control por módulo 97 (ISO 13616). */
function sticpa_iban_is_valid($iban)
{
    $iban = sticpa_iban_normalize($iban);
    if (!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/', $iban)) {
        return false;
    }
    if (strpos($iban, 'ES') === 0 && strlen($iban) !== 24) {
        return false;
    }
    $reordenado = substr($iban, 4) . substr($iban, 0, 4);
    $resto = 0;
    foreach (str_split($reordenado) as $c) {
        $n = ctype_alpha($c) ? (string) (ord($c) - 55) : $c;
        foreach (str_split($n) as $d) {
            $resto = ($resto * 10 + (int) $d) % 97;
        }
    }
    return $resto === 1;
}

/**
 * Saca del formulario la elección de pago (no son campos del CRM: no pueden
 * llegar a `set_entry`) y la comprueba.
 *
 * @return array|null metodo, iban; null si falta o no vale.
 */
function sticpa_registration_take_payment_choice(&$moduleData, $methods, $cuenta = null)
{
    $metodo = (string) ($moduleData['sticpa_pago_metodo'] ?? '');
    $iban = sticpa_iban_normalize($moduleData['sticpa_pago_iban'] ?? '');
    unset($moduleData['sticpa_pago_metodo'], $moduleData['sticpa_pago_iban']);
    if ($metodo === '' || !isset($methods[$metodo])) {
        return null;
    }
    // Domiciliación sin escribir cuenta: la guardada, leída aquí en el
    // servidor (sticpa_registration_saved_account()), nunca la del formulario.
    if ($metodo === 'direct_debit' && $iban === '' && $cuenta !== null) {
        $iban = (string) $cuenta['iban'];
    }
    if ($metodo === 'direct_debit' && !sticpa_iban_is_valid($iban)) {
        return null;
    }
    return array('metodo' => $metodo, 'iban' => $metodo === 'direct_debit' ? $iban : '');
}

/**
 * Quién paga y para quién es. Mismo criterio que el formulario de pago: si la
 * sesión es de un participante al que ve su familiar, paga el familiar y el
 * participante es el destinatario (SinergiaCRM separa las dos personas para
 * este caso exacto; ver sticpa_commitment_lo_paga_otra_persona()).
 *
 * @return array pagador, destinatario ('' si es la misma persona).
 */
function sticpa_registration_payer()
{
    $participante = (string) ($_SESSION['scp_user_id'] ?? '');
    $pagador = !empty($_SESSION['scp_user_adult'])
        ? $participante
        : (string) ($_SESSION['scp_tutor_user_id'] ?? $participante);
    if ($pagador === '') {
        $pagador = $participante;
    }
    return array('pagador' => $pagador, 'destinatario' => $pagador !== $participante ? $participante : '');
}

/** Los compromisos de pago que cuelgan de una inscripción. null si el CRM no contesta. */
function sticpa_registration_commitments($objSCP, $regId, $fields = array('id', 'name', 'amount', 'payment_method', 'active', 'end_date'))
{
    if ($objSCP === null || trim((string) $regId) === '') {
        return array();
    }
    $rows = $objSCP->getRelatedElementsForLoggedUser(array(
        'module_name' => 'stic_Registrations',
        'module_id' => (string) $regId,
        'link_field_name' => 'stic_payment_commitments_stic_registrations',
        'related_fields' => $fields,
        'related_module_link_name_to_fields_array' => array(),
        'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 0,
    ));
    return is_array($rows) ? $rows : null;
}

/**
 * EL COMPROMISO DE PAGO DE UNA INSCRIPCIÓN: exactamente uno.
 *
 * ⚠️ EL CRM TIENE SU PROPIO AUTOMATISMO. Al guardar una inscripción con el
 * IBAN del tutor y un importe (lo que manda la renovación), crea él solo un
 * compromiso «… - Domiciliación - importe». La renovación creaba además el
 * suyo y COBRÓ DOS VECES (22/09/2026). Las del área no mandan ni el IBAN del
 * tutor ni el importe de la inscripción, así que el automatismo no salta —por
 * eso no había compromiso—; pero su condición exacta no se ve por MCP (es
 * código del CRM, no un workflow). Así que antes de crear se mira si la
 * inscripción ya tiene uno: si lo tiene, se COMPLETA ese; si no, se crea. Es
 * la misma salvaguarda que dejó la renovación (`renovCrearCompromiso()`).
 *
 * @return array estado ('creado'|'completado'|'error'), id.
 */
/**
 * UN IMPORTE COMO LO ENTIENDE EL CRM AL ESCRIBIR POR LA API.
 *
 * ⚠️ «35.00» se guarda como 3.500 € (comprobado el 02/10/2026 con un pago del
 * Congreso de Monitores): el usuario técnico tiene la coma como separador
 * decimal y el punto como el de miles, y la API lo lee con esas preferencias.
 * Por eso un importe entero va SIN decimales («35»), que se lee igual con
 * cualquier preferencia, y uno con céntimos va con la coma del CRM.
 */
function sticpa_crm_amount($n)
{
    $n = round((float) $n, 2);
    if (abs($n - round($n)) < 0.005) {
        return (string) (int) round($n);
    }
    $sep = (string) apply_filters('sticpa_crm_decimal_separator', ',');
    return number_format($n, 2, $sep, '');
}

function sticpa_registration_ensure_commitment($objSCP, $regId, $eventNvl, $choice, $delegacion, $quien = null)
{
    // `$quien`: sin sesión (el formulario público de un evento) dice quién paga, para quién y desde dónde.
    $price = sticpa_event_price($eventNvl);
    if ($price <= 0 || $choice === null) {
        return array('estado' => 'omitido', 'id' => '');
    }
    $personas = $quien !== null ? $quien : sticpa_registration_payer();
    $eventName = trim(function_exists('mcm_cuerpo_normalizar')
        ? mcm_cuerpo_normalizar((string) ($eventNvl->name->value ?? ''))
        : (string) ($eventNvl->name->value ?? ''));
    $participante = $quien !== null ? (string) $quien['participante'] : trim((string) ($_SESSION['scp_user_contact_name'] ?? ''));
    $hoy = date('Y-m-d');

    $campos = array(
        'name' => trim($participante . ' - ' . $eventName, ' -'),
        // Lo que se ve en el extracto del banco: el nombre de la actividad, y
        // no más de lo que cabe en un concepto SEPA.
        'banking_concept' => function_exists('mb_substr') ? mb_substr($eventName, 0, 140, 'UTF-8') : substr($eventName, 0, 140),
        'amount' => sticpa_crm_amount($price),
        'payment_method' => $choice['metodo'],
        'payment_type' => sticpa_registration_payment_type(),
        'periodicity' => 'punctual',
        // Obligatorio en el módulo. Hoy: la persona se acaba de apuntar a algo
        // que cuesta dinero, y el pago se espera ya (la domiciliación entra en
        // la siguiente remesa de su delegación).
        'first_payment_date' => $hoy,
        'signature_date' => $hoy,
        'active' => 1,
        'description' => sprintf('Creado desde %s al inscribirse a «%s» el %s.',
            $quien !== null ? $quien['origen'] : 'el área privada', $eventName, date('d/m/Y')),
    );
    if ($choice['iban'] !== '') {
        $campos['bank_account'] = $choice['iban'];
    }
    if ($delegacion !== '') {
        // Por delegación, como todo lo demás: de aquí cuelga el grupo de
        // seguridad y así cada MCM Local cobra lo suyo.
        $campos['assigned_user_id'] = $delegacion;
    }

    $existentes = sticpa_registration_commitments($objSCP, $regId, array('id'));
    foreach ((array) $existentes as $row) {
        $cid = (string) ($row->id ?? ($row->name_value_list->id->value ?? ''));
        if ($cid !== '') {
            $campos['id'] = $cid;
            $campos['description'] = str_replace('Creado desde', 'Completado desde', $campos['description']);
            $id = $objSCP->set_entry('stic_Payment_Commitments', $campos);
            return array('estado' => $id ? 'completado' : 'error', 'id' => $id ? (string) $id : $cid);
        }
    }

    $id = $objSCP->set_entry('stic_Payment_Commitments', $campos);
    if (!$id) {
        return array('estado' => 'error', 'id' => '');
    }
    // Las personas y la inscripción, por relación: este módulo no tiene campos
    // planos `_ida` que valgan para escribir (CAMPOS.md).
    $accounts = function_exists('getDestinationModule') && getDestinationModule() === 'Accounts';
    $objSCP->set_relationship('stic_Payment_Commitments', $id,
        $accounts ? 'stic_payment_commitments_accounts' : 'stic_payment_commitments_contacts', array($personas['pagador']));
    if ($personas['destinatario'] !== '' && !$accounts) {
        $objSCP->set_relationship('stic_Payment_Commitments', $id, 'stic_payment_commitments_contacts_1', array($personas['destinatario']));
    }
    $objSCP->set_relationship('stic_Payment_Commitments', $id, 'stic_payment_commitments_stic_registrations', array((string) $regId));
    // EL PAGO QUE ACABA DE GENERAR EL CRM NO TIENE A NADIE: lo crea al guardar
    // el compromiso, antes de las relaciones de arriba, y solo lo completa
    // solo si viene de un FWA. Sin esto no salía en Pagos (02/10/2026).
    if (function_exists('sticpa_commitment_payments')) {
        foreach (sticpa_commitment_payments($objSCP, (string) $id) as $row) {
            $pid = (string) ($row->id ?? ($row->name_value_list->id->value ?? ''));
            if ($pid !== '') {
                $objSCP->set_relationship('stic_Payments', $pid,
                    $accounts ? 'stic_payments_accounts' : 'stic_payments_contacts', array($personas['pagador']));
            }
        }
    }
    return array('estado' => 'creado', 'id' => (string) $id);
}

/**
 * Al cancelar una inscripción, su compromiso se da de BAJA (fecha de fin hoy)
 * y se deja escrito por qué. No se borra ni se toca ningún pago: si ya se
 * cobró algo, devolverlo lo decide la delegación. Lo que sí se evita es que
 * una domiciliación de algo cancelado siga viva para la siguiente remesa.
 */
function sticpa_registration_end_commitments($objSCP, $regId)
{
    $rows = sticpa_registration_commitments($objSCP, $regId, array('id', 'description', 'end_date'));
    $n = 0;
    foreach ((array) $rows as $row) {
        $nvl = $row->name_value_list ?? null;
        $cid = (string) ($row->id ?? ($nvl->id->value ?? ''));
        if ($cid === '' || trim((string) ($nvl->end_date->value ?? '')) !== '') {
            continue;
        }
        $nota = trim((string) ($nvl->description->value ?? ''));
        $nota .= ($nota !== '' ? "\n" : '') . sprintf('Inscripción cancelada desde el área privada el %s.', date('d/m/Y'));
        if ($objSCP->set_entry('stic_Payment_Commitments', array('id' => $cid, 'end_date' => date('Y-m-d'), 'description' => $nota))) {
            $n++;
        }
    }
    return $n;
}

/*
 * PAGAR UNA INSCRIPCIÓN CON TARJETA (EV-9).
 *
 * El cobro con tarjeta lo hace un formulario web de SinergiaCRM
 * (`stic_Web_Forms_save`, clase `Donation`), que crea SU compromiso. Ese
 * formulario copia al compromiso cualquier campo del módulo que le llegue
 * (`payment_type`, `description`…), y lo asigna al `assigned_user_id` del
 * formulario; lo que no puede es atarlo a la inscripción: el enlace
 * compromiso–inscripción es una relación, no un campo. Así que el compromiso
 * se lleva en la descripción una MARCA con el id de la inscripción, y cuando
 * la persona vuelve del pago a su inscripción, el área busca el compromiso por
 * esa marca y lo ata ella (sticpa_registration_claim_card_commitment()).
 *
 * La marca va FIRMADA: el formulario web del CRM está abierto a internet, y
 * sin firma cualquiera podría colgar un compromiso suyo de una inscripción
 * ajena. La firma no depende de la sesión: el compromiso se ata cuando se
 * vuelve, y puede ser otro día.
 */
/**
 * LA CAMPAÑA de los pagos con tarjeta. El formulario de pago de SinergiaCRM
 * (clase `Donation`) la EXIGE —«todos los formularios de captación de fondos
 * deben estar vinculados obligatoriamente a una campaña», wiki de SinergiaTIC,
 * «Formularios»— y tiene que estar activa: ata a ella el compromiso y apunta
 * a la persona. Se puede cambiar en los ajustes del plugin; vacío, esta.
 *
 * ⚠️ La que iba fija hasta el 29/09/2026 (`ab11ebc9-…`) NO EXISTÍA en el CRM:
 * el formulario se paraba al no encontrarla y el pago con tarjeta no había
 * funcionado nunca (no había ni un compromiso `card`). La de ahora es «Pagos
 * con tarjeta», creada por MCP ese día, activa y del «Administrador MCM».
 */
function sticpa_card_campaign_default()
{
    return '00000edb-e11b-2a0f-4757-6abc23a90262';
}

function sticpa_card_campaign_id()
{
    $id = trim((string) get_option('sticpa_card_campaign_id', ''));
    return preg_match('/^[0-9a-f-]{36}$/i', $id) ? $id : sticpa_card_campaign_default();
}

function sticpa_registration_card_marker($regId)
{
    $regId = trim((string) $regId);
    if (!preg_match('/^[0-9a-f-]{36}$/i', $regId) || !function_exists('sticpa_form_secret')) {
        return '';
    }
    $firma = substr(hash_hmac('sha256', 'insc|' . strtolower($regId), sticpa_form_secret()), 0, 16);
    return '[insc:' . strtolower($regId) . ':' . $firma . ']';
}

/**
 * ¿Tiene este compromiso algún pago COBRADO? El formulario web crea el
 * compromiso y su pago (pendiente) ANTES de mandar al TPV; si la persona lo
 * abandona o el banco lo rechaza, el compromiso se queda. Atarlo quitaría el
 * botón de pagar de una inscripción sin pagar.
 */
function sticpa_commitment_has_paid_payment($objSCP, $commitmentId)
{
    foreach (sticpa_commitment_payments($objSCP, $commitmentId) as $row) {
        if ((string) ($row->name_value_list->status->value ?? '') === 'paid') {
            return true;
        }
    }
    return false;
}

/** Los pagos de un compromiso (id, estado, nombre y tipo). */
function sticpa_commitment_payments($objSCP, $commitmentId)
{
    $rows = $objSCP->getRelatedElementsForLoggedUser(array(
        'module_name' => 'stic_Payment_Commitments',
        'module_id' => (string) $commitmentId,
        'link_field_name' => 'stic_payments_stic_payment_commitments',
        'related_fields' => array('id', 'status', 'name', 'payment_type', 'amount', 'payment_date', 'payment_method', 'description'),
        'related_module_link_name_to_fields_array' => array(),
        'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 0,
    ));
    return is_array($rows) ? $rows : array();
}

/**
 * El cobro con tarjeta de una inscripción es un SERVICIO, no una donación.
 *
 * ⚠️ El formulario manda `payment_type = services` y el código público de
 * SinergiaCRM lo respeta (se copia al compromiso tal cual), pero ESTA instancia
 * lo guarda como `donation` igualmente: el primer pago de prueba (30/09/2026,
 * `000003ee-…`) salió «David Soler Balado - Donativo - 110,00», sin ningún
 * flujo de trabajo en Compromisos que lo explique. Así que, al atarlo, el área
 * lo corrige: el tipo y el «Donativo» del nombre, en el compromiso y en sus
 * pagos, y los pagos fuera del modelo 182 (`m182_excluded`), que es para
 * donaciones.
 */
function sticpa_card_commitment_as_service($objSCP, $commitmentId, $name, $type, array $payments, $tipo = null)
{
    // El tipo que le toca: el del pago al que sustituye (una cuota es `fee`),
    // o el de una actividad.
    $tipo = ($tipo !== null && $tipo !== '') ? (string) $tipo : sticpa_registration_payment_type();
    $labels = function_exists('sticpa_cached_field_definition')
        ? sticpa_crm_enum_options(sticpa_cached_field_definition($objSCP, 'stic_Payment_Commitments', array('payment_type')), 'payment_type')
        : array();
    $renombra = function ($nombre, $de) use ($labels, $tipo) {
        $viejo = (string) ($labels[$de] ?? '');
        $nuevo = (string) ($labels[$tipo] ?? '');
        if ($viejo === '' || $nuevo === '' || $viejo === $nuevo) {
            return (string) $nombre;
        }
        return str_replace(' - ' . $viejo . ' - ', ' - ' . $nuevo . ' - ', (string) $nombre);
    };

    if ($type !== $tipo) {
        $objSCP->set_entry('stic_Payment_Commitments', array(
            'id' => (string) $commitmentId,
            'payment_type' => $tipo,
            'name' => $renombra($name, $type),
        ));
    }
    foreach ($payments as $row) {
        $nvl = $row->name_value_list ?? null;
        $pid = (string) ($row->id ?? ($nvl->id->value ?? ''));
        $ptype = (string) ($nvl->payment_type->value ?? '');
        if ($pid === '' || $ptype === $tipo) {
            continue;
        }
        $objSCP->set_entry('stic_Payments', array(
            'id' => $pid,
            'payment_type' => $tipo,
            'name' => $renombra((string) ($nvl->name->value ?? ''), $ptype),
            'm182_excluded' => 1,
        ));
    }
}

/**
 * Ata a la inscripción el compromiso que dejó el pago con tarjeta, si lo hay
 * y está cobrado, y lo deja como servicio. Si el aviso del banco aún no ha
 * llegado, se ata en la siguiente visita.
 * Se llama desde la ficha cuando la actividad cuesta algo y la inscripción no
 * tiene compromiso: una consulta, solo en ese caso.
 *
 * @return int Cuántos compromisos se han atado.
 */
function sticpa_registration_claim_card_commitment($objSCP, $regId)
{
    $marca = sticpa_registration_card_marker($regId);
    if ($objSCP === null || $marca === '') {
        return 0;
    }
    // La marca solo lleva hexadecimales, guiones y corchetes: nada que escapar
    // en un LIKE (ni `%` ni `_` ni comillas).
    $rows = $objSCP->getRecordsModule('stic_Payment_Commitments',
        "stic_payment_commitments.description LIKE '%" . $marca . "%'", array('id', 'name', 'payment_type', 'date_entered', 'description'));
    $n = 0;
    foreach ((array) $rows as $row) {
        $nvl = $row->name_value_list ?? null;
        $cid = (string) ($row->id ?? ($nvl->id->value ?? ''));
        if ($cid === '') {
            continue;
        }
        $pagos = sticpa_commitment_payments($objSCP, $cid);
        $cobrado = false;
        foreach ($pagos as $p) {
            $cobrado = $cobrado || (string) ($p->name_value_list->status->value ?? '') === 'paid';
        }
        if (!$cobrado) {
            // Un intento abandonado se cierra a las 24 h (plan 041, D-4).
            if (function_exists('sticpa_pay_is_stale') && sticpa_pay_is_stale($nvl->date_entered->value ?? '')) {
                sticpa_pay_close_commitment($objSCP, $cid,
                    sprintf('Intento de pago con tarjeta sin terminar: cerrado por el área privada el %s.', date('d/m/Y')),
                    $marca, '[abandonado:' . strtolower((string) $regId) . ']');
            }
            continue;
        }
        if ($objSCP->set_relationship('stic_Payment_Commitments', $cid,
                'stic_payment_commitments_stic_registrations', array((string) $regId))) {
            $n++;
            sticpa_card_commitment_as_service($objSCP, $cid, (string) ($nvl->name->value ?? ''),
                (string) ($nvl->payment_type->value ?? ''), $pagos);
            // La marca, reescrita: ya está atado y no se vuelve a buscar.
            $objSCP->set_entry('stic_Payment_Commitments', array(
                'id' => $cid,
                'description' => str_replace($marca, '[atada:' . strtolower((string) $regId) . ']', (string) ($nvl->description->value ?? '')),
            ));
        }
    }
    return $n;
}

/* ---- 3. Cancelar y modificar (EV-2) ------------------------------------ */

/**
 * La clave de «cancelada» en el desplegable de estado de la inscripción: `dropped` («Baja»).
 *
 * Hasta el 01/11/2026 era `cancelled`, pero ESE NO ESTÁ en el desplegable de SinergiaCRM (se vio en Studio): la inscripción
 * cancelada salía con el estado en blanco en el CRM. Las dos que tenían `cancelled` se pasaron a `dropped`. Qué inscripciones no
 * cuentan lo decide `sticpa_registration_counts()` (inc/stic-calendar.php). Antes de escribirla se comprueba que existe en el
 * desplegable del CRM.
 */
function sticpa_registration_cancel_status()
{
    return (string) apply_filters('sticpa_registration_cancel_status', 'dropped');
}

/**
 * ¿Qué puede hacer la persona con su inscripción? Cambiarla y cancelarla,
 * mientras el plazo de la actividad siga abierto y la actividad no haya
 * pasado. Fuente única: la ficha lo usa para enseñar los botones y el handler
 * para aceptar o no el cambio (el botón es cortesía; esto es el guard).
 *
 * @param string      $status    Estado actual de la inscripción (clave).
 * @param object|null $eventNvl  El evento (con las fechas del plazo).
 * @param array       $regDefinition Definición de `stic_Registrations`.
 * @return array editar (bool), cancelar (bool), motivo, hasta_ts.
 */
function sticpa_registration_manage_rights($status, $eventNvl, $regDefinition)
{
    $no = function ($motivo) {
        return array('editar' => false, 'cancelar' => false, 'motivo' => $motivo, 'hasta_ts' => null);
    };
    $cancelKey = sticpa_registration_cancel_status();
    if ((string) $status === $cancelKey || (function_exists('sticpa_record_status_tone') && sticpa_record_status_tone($status) === 'danger')) {
        return $no('');
    }
    if (!$eventNvl) {
        // Sin el evento no se sabe si el plazo sigue abierto: no se ofrece.
        return $no('');
    }
    $event = function_exists('sticpa_event_view_model') ? sticpa_event_view_model($eventNvl) : null;
    if (!$event || !empty($event['is_past'])) {
        return $no('');
    }
    $plazo = $event['registro'] ?? array('abierta' => true, 'end_ts' => null);
    if (empty($plazo['abierta'])) {
        return $no(__('El plazo de inscripción ya ha terminado. Si necesitas cambiar algo o no puedes ir, habla con tu delegación.', 'sticpa'));
    }
    // UN EVENTO DE SÍ / NO NO SE «CANCELA» NI SE «MODIFICA» COMO UNA INSCRIPCIÓN
    // (§10.6): se cambia la respuesta, y los comentarios con ella, en la ficha de
    // la actividad. Por eso ni el formulario de modificar ni cancelar valen
    // aquí —también lo rechaza el handler, que usa esta misma función—.
    // En el sí/no de pago, la inscripción que cuenta se gestiona como siempre
    // (con su pago); solo el «No participa» se cambia desde la ficha.
    $esNoDePago = ($event['modo'] ?? '') === 'si_no_pago' && strtolower(trim((string) $status)) === 'not_participate';
    if ((($event['modo'] ?? '') === 'si_no' || $esNoDePago) && !empty($event['id'])) {
        return array(
            'editar' => false,
            'cancelar' => false,
            'motivo' => '',
            'hasta_ts' => $plazo['end_ts'] ?? null,
            'respuesta_url' => '?internalpage=single_stic_events&action=detail&id=' . rawurlencode((string) $event['id']),
        );
    }
    $options = sticpa_crm_enum_options($regDefinition, 'status');
    // UN CURSO NO SE CANCELA DESDE AQUÍ. «MIC | Curso 2026-2027» es también
    // un evento con inscripción, y a menudo con el plazo abierto (o sin fechas,
    // que cuenta como abierto): cancelarlo es darse de baja del curso entero —
    // fuera de las listas de Pasar Lista y con la cuota dada de baja—, y eso
    // se habla con la delegación. Se distingue igual que en la ficha del
    // evento: por encima de un mes no es una actividad, es un curso
    // (`sticpa_event_max_dias_duracion`).
    $maxDias = (int) apply_filters('sticpa_event_max_dias_duracion', 31);
    $esCurso = !empty($event['days']) && $event['days'] > $maxDias;
    return array(
        'editar' => true,
        // Solo si el CRM tiene esa clave: la API no valida los desplegables, y
        // un estado inventado no daría error — se quedaría guardado y roto.
        'cancelar' => isset($options[$cancelKey]) && !$esCurso,
        'motivo' => $esCurso ? __('Para darte de baja del curso, habla con tu delegación.', 'sticpa') : '',
        'hasta_ts' => $plazo['end_ts'] ?? null,
    );
}

/**
 * El bloque «¿Necesitas cambiar algo?» de la ficha de una inscripción:
 * modificar (un enlace) y cancelar (un formulario firmado, con confirmación).
 *
 * Cancelar es un POST con la firma del formulario atada a la sesión
 * (`sticpa_form_is_genuine()`): sin ella, un enlace ajeno con el id de tu
 * inscripción te la cancelaba al abrirlo. Mismo trato que el borrado de
 * documentos.
 */
function sticpa_registration_manage_html($regId, $rights)
{
    // Evento de sí/no: un solo botón, a la ficha donde se contesta.
    if (!empty($rights['respuesta_url'])) {
        $html = "<div class='stic-reg-gestion'><a class='stic-rec-btn stic-rec-btn--ghost' href='" . esc_url((string) $rights['respuesta_url']) . "'>"
            . sticpa_record_icon('edit') . "<span>" . esc_html__('Cambiar mi respuesta', 'sticpa') . "</span></a></div>";
        if (!empty($rights['hasta_ts']) && function_exists('sticpa_record_date_line')) {
            /* translators: %s = fecha de fin del plazo */
            $html .= "<p class='stic-reg-gestion-nota'>" . esc_html(sprintf(__('Hasta el %s.', 'sticpa'), sticpa_record_date_line($rights['hasta_ts'], null))) . "</p>";
        }
        return $html;
    }
    if (empty($rights['editar']) && empty($rights['cancelar'])) {
        return '';
    }
    $nota = trim((string) ($rights['motivo'] ?? ''));
    $html = "<div class='stic-reg-gestion'>";
    if (!empty($rights['editar'])) {
        $html .= "<a class='stic-rec-btn stic-rec-btn--ghost' href='?internalpage=single_stic_registrations&amp;action=edit&amp;id=" . esc_attr(rawurlencode((string) $regId)) . "'>"
            . sticpa_record_icon('edit') . "<span>" . esc_html__('Modificar mis datos', 'sticpa') . "</span></a>";
    }
    if (!empty($rights['cancelar'])) {
        $base = strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?');
        $html .= "<form class='stic-reg-cancel' method='post' action='" . esc_url(home_url() . '/wp-admin/admin-post.php') . "'"
            . " data-confirm-title='" . esc_attr__('¿Cancelar tu inscripción?', 'sticpa') . "'"
            . " data-confirm-msg='" . esc_attr__('Tu plaza quedará libre.', 'sticpa') . "'"
            . " data-confirm-cancel='" . esc_attr__('No, mantenerla', 'sticpa') . "'"
            . " data-confirm-ok='" . esc_attr__('Sí, cancelar', 'sticpa') . "'>"
            . "<input type='hidden' name='action' value='single_stic_registrations'>"
            . "<input type='hidden' name='stic-action' value='cancel'>"
            . "<input type='hidden' name='id' value='" . esc_attr((string) $regId) . "'>"
            . "<input type='hidden' name='scp_current_url' value='" . esc_attr($base . '?internalpage=single_stic_registrations') . "'>"
            . sticpa_form_fields_input('single_stic_registrations', array())
            . "<button type='submit' class='stic-rec-btn stic-danger-button' onclick='return sticConfirmSubmit(this)'>"
            . esc_html__('Cancelar mi inscripción', 'sticpa') . "</button>"
            . "</form>";
    }
    $html .= "</div>";
    if ($nota !== '') {
        // Se puede cambiar pero no cancelar (un curso): se dice por qué.
        $html .= "<p class='stic-reg-gestion-nota'>" . esc_html($nota) . "</p>";
    } elseif (!empty($rights['hasta_ts']) && function_exists('sticpa_record_date_line')) {
        /* translators: %s = fecha de fin del plazo */
        $html .= "<p class='stic-reg-gestion-nota'>" . esc_html(sprintf(__('Hasta el %s.', 'sticpa'), sticpa_record_date_line($rights['hasta_ts'], null))) . "</p>";
    }
    return $html;
}

/**
 * El aviso de la ficha después de guardar, según el `msg` con el que vuelve el
 * handler. Antes se volvía con `msg=true` a una ficha que no pinta mensajes:
 * guardabas y no pasaba nada visible.
 */
function sticpa_registration_saved_note($msg)
{
    // Sin «inscrito» (en masculino) y, si es de un hijo, diciendo de cuál: con
    // dos hijos, «ya estás inscrito» no decía a quién se había apuntado (FAM-a4).
    $viendoA = sticpa_viendo_a_nombre();
    switch ((string) $msg) {
        case 'inscrita':
        case 'inscrita_pago':
            return array('tone' => 'ok', 'icon' => 'check', 'text' => ($viendoA !== '')
                /* translators: %s: nombre de pila del participante */
                ? sprintf(__('Listo: %s ya tiene su plaza.', 'sticpa'), $viendoA)
                : __('Listo: ya tienes tu plaza.', 'sticpa'));
        case 'pagado':
            return array('tone' => 'ok', 'icon' => 'check', 'text' => ($viendoA !== '')
                /* translators: %s: nombre de pila del participante */
                ? sprintf(__('Pago hecho. %s ya tiene su plaza.', 'sticpa'), $viendoA)
                : __('Pago hecho. Ya tienes tu plaza.', 'sticpa'));
        case 'true':
            return array('tone' => 'ok', 'icon' => 'check', 'text' => __('Cambios guardados.', 'sticpa'));
        case 'cancelada':
            return array('tone' => 'info', 'icon' => 'info', 'text' => __('Inscripción cancelada.', 'sticpa'));
        case 'cerrada':
            return array('tone' => 'warn', 'text' => __('El plazo de inscripción ya ha terminado, así que no se ha cambiado nada. Si lo necesitas, habla con tu delegación.', 'sticpa'));
        case 'pago_error':
            return array('tone' => 'warn', 'text' => ($viendoA !== '')
                /* translators: %s: nombre de pila del participante */
                ? sprintf(__('%s tiene su plaza, pero no hemos podido dejar anotado el pago. Tu delegación lo revisará; no hace falta repetir la inscripción.', 'sticpa'), $viendoA)
                : __('Tienes tu plaza, pero no hemos podido dejar anotado el pago. Tu delegación lo revisará; no hace falta repetir la inscripción.', 'sticpa'));
        case 'error':
            return array('tone' => 'danger', 'text' => __('No hemos podido guardar el cambio. Inténtalo otra vez en un rato.', 'sticpa'));
    }
    return null;
}

/**
 * La tarjeta «Te inscribes a» del formulario, con el enlace a la ficha del
 * evento: el formulario solo enseña nombre y fechas, y lo que hace falta leer
 * antes de apuntarse (cartel, cuerpo de la web, documentos) está en la ficha.
 */
function sticpa_registration_event_card_html($kicker, $name, $dateLine, $desc = '', $eventId = '', $iconSvg = '', $moreHtml = '')
{
    if ($iconSvg === '') {
        $iconSvg = sticpa_record_icon('calendar');
    }
    $html = '<li class="stic-event-card">'
        . '<span class="stic-event-card-kicker">' . esc_html($kicker) . '</span>'
        . '<div class="stic-event-card-title">' . esc_html($name) . '</div>'
        . ($dateLine !== '' ? '<div class="stic-event-card-meta">' . $iconSvg . '<span>' . esc_html($dateLine) . '</span></div>' : '')
        . ($desc !== '' ? '<p class="stic-event-card-desc">' . esc_html($desc) . '</p>' : '');
    // «Leer más»: la información entera, aquí mismo (01/12/2026). Antes había
    // que salir del formulario a la ficha para saber de qué iba la actividad.
    if ($moreHtml !== '') {
        $html .= '<details class="stic-event-card-more"><summary>' . esc_html__('Leer más', 'sticpa') . '</summary>'
            . '<div class="stic-evweb">' . $moreHtml . '</div></details>';
    }
    if (trim((string) $eventId) !== '') {
        $html .= '<a class="stic-event-card-link" href="?internalpage=single_stic_events&amp;action=detail&amp;id=' . esc_attr(rawurlencode((string) $eventId)) . '">'
            . esc_html__('Ver la actividad', 'sticpa') . sticpa_record_icon('go') . '</a>';
    }
    return $html . '</li>';
}

/**
 * COMENTARIOS (01/12/2026): un solo cuadro de texto en lugar de «Necesidades
 * especiales: sí/no» + su descripción. Se pedía decir que sí para poder
 * escribir, y casi nadie lo hacía. Los campos del CRM son los mismos: el «sí»
 * lo pone el área cuando hay texto (como ya hacía el evento de sí/no).
 */
function sticpa_registration_comments_field($current = '')
{
    return array(
        'name' => 'sticpa_comentarios_row',
        'type' => 'html',
        'posts' => array('sticpa_comentarios'),
        'html' => "<li class='stic-option-row stic-choice stic-text-question'>"
            . "<label class='stic-choice-label' for='sticpa_comentarios'>" . esc_html__('Comentarios, necesidades, avisos…', 'sticpa') . "</label>"
            . "<textarea id='sticpa_comentarios' name='sticpa_comentarios' rows='3' maxlength='" . (int) sticpa_registration_text_max() . "'"
            . " placeholder='" . esc_attr__('Alergias, medicación, si llegáis tarde… lo que quieras que sepamos (opcional)', 'sticpa') . "'>"
            . esc_textarea((string) $current) . "</textarea>"
            . "</li>",
    );
}

/**
 * Los comentarios del formulario → `special_needs` (1 con texto, 0 sin él) y
 * `special_needs_description`. Solo si el formulario los trae: uno viejo con
 * los campos de antes sigue funcionando igual.
 */
function sticpa_registration_take_comments(&$moduleData)
{
    if (!array_key_exists('sticpa_comentarios', $moduleData)) {
        return;
    }
    $texto = sticpa_registration_clean_text($moduleData['sticpa_comentarios']);
    unset($moduleData['sticpa_comentarios']);
    $moduleData['special_needs'] = $texto !== '' ? '1' : '0';
    $moduleData['special_needs_description'] = $texto;
}

/** Enseña la descripción de las necesidades especiales solo si se marcan. */
function sticpa_registration_special_needs_js()
{
    return '
<script>
document.addEventListener("DOMContentLoaded", function(event) {
    (function($) {
        if ($("#registration_date").length) { $("#registration_date").val(getCurrentDateTime()); }
        function toggleNeeds() {
            if ($("#special_needs").val() == "1") {
                $("#special_needs_description").parent().parent().show();
            } else {
                $("#special_needs_description").parent().parent().hide();
            }
        }
        toggleNeeds();
        $("#special_needs").change(toggleNeeds);
    })(jQuery);
});
</script>';
}


/* ============================================================================
   4. EVENTOS «SÍ / NO»  (01/11/2026, EVENTOS.md §10.6)
   ----------------------------------------------------------------------------
   Caso real: la convivencia solo para 1.º y 2.º ESO de Castellón, a la que se
   llega desde un correo con el botón «Entrar». No se «inscribe» nadie: se
   contesta SÍ o NO, y a la delegación le importa saber quién ha dicho que NO
   (distinto de quien no ha contestado).

     · `stic_Events.ajmcm_modo_respuesta_c = si_no` activa el modo.
     · El «sí» es una inscripción `confirmed` y el «no», la MISMA inscripción
       en `not_participate`. Quien cambia de idea modifica su inscripción, no
       crea otra (una sola por persona y evento).
     · Las necesidades especiales se llaman «Comentarios, necesidades,
       avisos…» y se piden con el sí y con el no.
     · Con PRECIO es el sí/no «de pago» (`si_no_pago`, 06/12/2026): el «no» se
       anota aquí sin cobro; el «sí» lleva a la inscripción de siempre, que es
       la que cobra (el pago no se toca desde aquí). Quien dijo «no» y luego
       dice «sí» reaprovecha SU inscripción (sin duplicar).
   El guard de verdad (audiencia, plazo, firma) está en
   sticpa_handle_event_answer(); la pantalla es cortesía.
   ========================================================================== */

/** El campo del evento que dice cómo se contesta. */
function sticpa_event_answer_mode_field()
{
    return (string) apply_filters('sticpa_event_answer_mode_field', 'ajmcm_modo_respuesta_c');
}

/**
 * `si_no` o `inscripcion` (lo de siempre). Vacío, un valor raro o un evento de
 * pago son `inscripcion`: ante la duda, el camino que ya existe.
 *
 * @param object|null $eventNvl `name_value_list` del evento.
 */
function sticpa_event_answer_mode($eventNvl)
{
    if (!$eventNvl) {
        return 'inscripcion';
    }
    $campo = sticpa_event_answer_mode_field();
    $valor = strtolower(trim((string) ($eventNvl->$campo->value ?? '')));
    if ($valor !== 'si_no') {
        return 'inscripcion';
    }
    // Con PRECIO (decidido el 06/12/2026): sí/no «de pago». El «no» se anota
    // aquí, sin cobro; el «sí» pasa por la inscripción de siempre (que es la
    // que sabe cobrar). Antes, un evento con precio volvía a la inscripción
    // normal y no se podía recoger el «no».
    return sticpa_event_price($eventNvl) > 0 ? 'si_no_pago' : 'si_no';
}

/** ¿Es un evento de sí/no, con o sin precio? (`si_no` o `si_no_pago`). */
function sticpa_event_answer_is_si_no($modo)
{
    return in_array((string) $modo, array('si_no', 'si_no_pago'), true);
}

/** «10» o «12,50»: el precio como se lee en pantalla. */
function sticpa_event_answer_price_label($price)
{
    $txt = number_format((float) $price, 2, ',', '');
    return preg_replace('/,00$/', '', $txt) . ' €';
}

/** El estado de inscripción de cada respuesta: el sí, `confirmed`; el no, `not_participate` («No participa»). */
function sticpa_event_answer_status($answer)
{
    return $answer === 'yes' ? 'confirmed' : ($answer === 'no' ? 'not_participate' : '');
}

/**
 * Qué ha contestado quien tiene una inscripción en ese estado: `yes`, `no` o
 * `` (no ha contestado: una baja es de la inscripción de siempre, no un «no»).
 */
function sticpa_event_answer_of_status($status)
{
    $status = strtolower(trim((string) $status));
    if ($status === 'not_participate') {
        return 'no';
    }
    if ($status === '' || !sticpa_registration_counts($status)) {
        return '';
    }
    return 'yes';
}

/**
 * La inscripción de ESTA persona (la del perfil activo) para un evento, con el
 * estado que tenga: la que cuenta o, si no, la de «No participa» o «Baja».
 * Null si no hay ninguna.
 *
 * Las que cuentan salen del mapa de siempre; las demás, de la lista propia de
 * inscripciones (solo se mira el evento de las que NO cuentan: suelen ser
 * pocas). Todo sale de las inscripciones de la persona en sesión: nunca se
 * toca la de otra.
 *
 * @param bool $fresh true = preguntar al CRM (lo usa el guardado).
 * @return array|null {id, status, answer, note}
 */
function sticpa_event_answer_find($objSCP, $eventId, $fresh = false)
{
    $eventId = trim((string) $eventId);
    if ($eventId === '') {
        return null;
    }
    $regId = (string) (prefix_user_active_registration_map($objSCP, $fresh)[$eventId] ?? '');

    if ($regId === '') {
        $module = getDestinationModule();
        $mias = $objSCP->getRelatedElementsForLoggedUser(array(
            'module_name' => $module,
            'module_id' => $_SESSION['scp_user_id'],
            'link_field_name' => ($module === 'Accounts') ? 'stic_registrations_accounts' : 'stic_registrations_contacts',
            'related_fields' => array('id', 'status'),
            'related_module_link_name_to_fields_array' => array(),
            'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 0,
        ));
        $candidatas = array();
        foreach (is_array($mias) ? $mias : array() as $reg) {
            $estado = (string) ($reg->name_value_list->status->value ?? '');
            if (sticpa_registration_counts($estado)) {
                continue;
            }
            $eventos = $objSCP->getRelatedElementsForLoggedUser(array(
                'module_name' => 'stic_Registrations',
                'module_id' => $reg->id,
                'link_field_name' => 'stic_registrations_stic_events',
                'related_fields' => array('id'),
                'related_module_link_name_to_fields_array' => array(),
                'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 1,
            ));
            foreach (is_array($eventos) ? $eventos : array() as $ev) {
                if ((string) ($ev->id ?? '') === $eventId) {
                    // El «No participa» manda sobre una baja vieja.
                    $candidatas[strtolower(trim($estado)) === 'not_participate' ? 0 : 1][] = (string) $reg->id;
                }
            }
        }
        ksort($candidatas);
        $regId = $candidatas ? (string) reset($candidatas)[0] : '';
    }
    if ($regId === '') {
        return null;
    }
    $detalle = $objSCP->getRecordDetail($regId, 'stic_Registrations', array('id', 'status', 'special_needs_description'));
    $nvl = $detalle->entry_list[0]->name_value_list ?? null;
    if (!$nvl) {
        return null;
    }
    $status = (string) ($nvl->status->value ?? '');
    return array(
        'id' => $regId,
        'status' => $status,
        'answer' => sticpa_event_answer_of_status($status),
        'note' => trim((string) ($nvl->special_needs_description->value ?? '')),
    );
}

/** El máximo de caracteres de los comentarios (cabe en `special_needs_description`). */
function sticpa_event_answer_note_max()
{
    // 255: lo que cabe en `special_needs_description` (varchar(255)); con 500
    // el CRM cortaba sin avisar.
    return (int) apply_filters('sticpa_event_answer_note_max', 255);
}

/** El aviso de la ficha del evento después de contestar, según el `msg` con el que vuelve el handler. */
function sticpa_event_answer_saved_note($msg)
{
    $viendoA = function_exists('sticpa_viendo_a_nombre') ? sticpa_viendo_a_nombre() : '';
    switch ((string) $msg) {
        case 'sino_si':
            return array('tone' => 'ok', 'icon' => 'check', 'text' => ($viendoA !== '')
                /* translators: %s: nombre de pila del participante */
                ? sprintf(__('Apuntado: %s viene. Gracias por contestar.', 'sticpa'), $viendoA)
                : __('Apuntado: vienes. Gracias por contestar.', 'sticpa'));
        case 'sino_no':
            return array('tone' => 'info', 'icon' => 'info', 'text' => ($viendoA !== '')
                /* translators: %s: nombre de pila del participante */
                ? sprintf(__('Anotado: %s no puede venir. Gracias por avisar.', 'sticpa'), $viendoA)
                : __('Anotado: no puedes venir. Gracias por avisar.', 'sticpa'));
        case 'sino_inscrita':
            return array('tone' => 'warn', 'text' => __('Ya tienes plaza en esta actividad. Para decir que no puedes venir, cancela tu inscripción desde «Mi inscripción».', 'sticpa'));
        case 'sino_cerrada':
            return array('tone' => 'warn', 'text' => __('No se ha podido guardar: el plazo ya ha terminado o esta actividad no es para ti. Si lo necesitas, habla con tu delegación.', 'sticpa'));
        case 'sino_error':
            return array('tone' => 'warn', 'text' => __('No se ha podido guardar tu respuesta. Inténtalo de nuevo; si sigue fallando, avisa a tu delegación.', 'sticpa'));
    }
    return null;
}

/**
 * El panel de respuesta de la ficha del evento: lo que se ha contestado (si se
 * ha contestado), los comentarios y los dos botones. Sin `$abierto` (plazo
 * cerrado o no es para ti) solo se enseña lo contestado.
 *
 * @param string $answer `yes`, `no` o ``.
 * @param bool   $abierto Si se puede contestar o cambiar la respuesta.
 * @param string $motivo  Por qué no se puede (si no está abierto).
 */
function sticpa_event_answer_panel_html($eventId, $answer, $note, $abierto, $motivo = '')
{
    $viendoA = function_exists('sticpa_viendo_a_nombre') ? sticpa_viendo_a_nombre() : '';
    if ($answer === 'yes') {
        $estado = ($viendoA !== '')
            /* translators: %s: nombre de pila del participante */
            ? sprintf(__('%s viene.', 'sticpa'), $viendoA)
            : __('Has dicho que vienes.', 'sticpa');
    } elseif ($answer === 'no') {
        $estado = ($viendoA !== '')
            /* translators: %s: nombre de pila del participante */
            ? sprintf(__('%s no puede venir.', 'sticpa'), $viendoA)
            : __('Has dicho que no puedes venir.', 'sticpa');
    } else {
        $estado = ($viendoA !== '')
            /* translators: %s: nombre de pila del participante */
            ? sprintf(__('¿Viene %s? Contéstanos, nos ayuda a organizarlo.', 'sticpa'), $viendoA)
            : __('¿Vienes? Contéstanos, nos ayuda a organizarlo.', 'sticpa');
    }

    $html = "<div class='stic-sino' data-answer='" . esc_attr($answer) . "'>";
    $html .= "<p class='stic-sino-estado" . ($answer !== '' ? ' stic-sino-estado--' . esc_attr($answer) : '') . "'>" . esc_html($estado) . "</p>";
    // Lo contestado se LEE (con sus comentarios): quien acaba de guardar ve que está guardado, no el formulario otra vez.
    if ($answer !== '' && $note !== '') {
        $html .= "<p class='stic-sino-nota-leida'>" . esc_html($note) . "</p>";
    }
    if (!$abierto) {
        if ($motivo !== '') {
            $html .= "<p class='stic-sino-motivo'>" . esc_html($motivo) . "</p>";
        }
        return $html . "</div>";
    }

    $base = strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?');
    // Ya contestado: el formulario va plegado tras «Modificar mi respuesta» (sin JavaScript: <details>). Sin contestar, a la vista.
    $plegado = $answer !== '';
    if ($plegado) {
        $html .= "<details class='stic-sino-modificar'><summary class='stic-rec-btn stic-rec-btn--ghost'>"
            . sticpa_record_icon('edit') . "<span>" . esc_html__('Modificar mi respuesta', 'sticpa') . "</span></summary>";
    }
    $html .= "<form class='stic-sino-form' method='post' action='" . esc_url(home_url() . '/wp-admin/admin-post.php') . "'>"
        . "<input type='hidden' name='action' value='single_stic_registrations'>"
        . "<input type='hidden' name='stic-action' value='answer'>"
        . "<input type='hidden' name='sticpa_event_id' value='" . esc_attr((string) $eventId) . "'>"
        . "<input type='hidden' name='scp_current_url' value='" . esc_attr($base . '?internalpage=single_stic_events') . "'>"
        . sticpa_form_fields_input('single_stic_registrations', array())
        . "<label class='stic-sino-label' for='sticpa_answer_note'>" . esc_html__('Comentarios, necesidades, avisos…', 'sticpa') . "</label>"
        . "<textarea id='sticpa_answer_note' name='sticpa_answer_note' rows='3' maxlength='" . (int) sticpa_event_answer_note_max() . "'"
        . " placeholder='" . esc_attr__('Alergias, medicación, si llegáis tarde… lo que quieras que sepamos (opcional)', 'sticpa') . "'>"
        . esc_textarea($note) . "</textarea>"
        . "<div class='stic-sino-botones'>"
        . "<button type='submit' name='sticpa_answer' value='yes' class='stic-rec-btn stic-rec-btn--primary stic-sino-si' aria-pressed='" . ($answer === 'yes' ? 'true' : 'false') . "'>"
        . esc_html__('Sí, vamos', 'sticpa') . "</button>"
        . "<button type='submit' name='sticpa_answer' value='no' class='stic-rec-btn stic-rec-btn--ghost stic-sino-no' aria-pressed='" . ($answer === 'no' ? 'true' : 'false') . "'>"
        . esc_html__('No podemos', 'sticpa') . "</button>"
        . "</div>";
    $html .= "</form>";
    if ($plegado) {
        $html .= "</details>";
    }
    return $html . "</div>";
}

/** Los campos que manda el «Sí, vamos» de un solo toque (se firman tal cual). */
function sticpa_event_answer_quick_fields()
{
    return array('id', 'stic_registrations_stic_eventsstic_events_ida', 'status', 'participation_type', 'attendees',
        'sticpa_pago_metodo', 'sticpa_comentarios');
}

/**
 * ¿Se puede decir «sí» de UN SOLO TOQUE en un sí/no con precio? (06/12/2026)
 *
 * Solo si no hay nada que preguntar: el evento no tiene preguntas ni formulario
 * web avanzado, el CRM tiene la domiciliación y quien paga (o la persona) ya
 * tiene guardada «Domiciliación» con un IBAN SEPA válido. Entonces el «sí» se
 * guarda directamente por el alta de siempre (`stic-action=create`), que vuelve
 * a comprobarlo todo y lee la cuenta en el servidor. Si falta cualquier cosa,
 * null: el «sí» lleva al formulario de inscripción.
 *
 * @return array|null mask (cuenta tapada), titular.
 */
function sticpa_event_answer_quick_pay($objSCP, $eventNvl)
{
    if ($objSCP === null || !$eventNvl || sticpa_event_answer_mode($eventNvl) !== 'si_no_pago') {
        return null;
    }
    if (!empty(sticpa_event_questions($eventNvl, sticpa_registration_definition($objSCP)))) {
        return null;
    }
    if (function_exists('sticpa_event_fwa_field') && function_exists('sticpa_event_fwa_url')) {
        $campoFwa = sticpa_event_fwa_field();
        if (sticpa_event_fwa_url($eventNvl->$campoFwa->value ?? '') !== '') {
            return null;
        }
    }
    if (!isset(sticpa_registration_payment_methods($objSCP)['direct_debit'])) {
        return null;
    }
    $cuenta = sticpa_registration_saved_account($objSCP);
    if ($cuenta === null) {
        return null;
    }
    return array(
        'mask' => function_exists('sticpa_fp_mask') ? (string) sticpa_fp_mask($cuenta['iban']) : '',
        'titular' => (string) ($cuenta['titular'] ?? ''),
    );
}

/**
 * El panel de un sí/no CON PRECIO (`si_no_pago`): «Sí, vamos» no guarda nada,
 * lleva a la inscripción de siempre (donde se elige cómo pagar); «No podemos»
 * anota el no, sin cobro, con sus comentarios. Quien ya tiene plaza no ve este
 * panel (ve su inscripción), y quien dijo «no» puede apuntarse hasta el cierre.
 *
 * @param string $answer `no` o `` (el «sí» es una inscripción de verdad).
 * @param float  $price  El precio, para decirlo antes de que pulse.
 */
function sticpa_event_answer_pay_panel_html($eventId, $answer, $note, $abierto, $price, $motivo = '', $rapido = null)
{
    $viendoA = function_exists('sticpa_viendo_a_nombre') ? sticpa_viendo_a_nombre() : '';
    if ($answer === 'no') {
        $estado = ($viendoA !== '')
            /* translators: %s: nombre de pila del participante */
            ? sprintf(__('%s no puede venir.', 'sticpa'), $viendoA)
            : __('Has dicho que no puedes venir.', 'sticpa');
    } else {
        $estado = ($viendoA !== '')
            /* translators: %s: nombre de pila del participante */
            ? sprintf(__('¿Viene %s? Contéstanos, nos ayuda a organizarlo.', 'sticpa'), $viendoA)
            : __('¿Vienes? Contéstanos, nos ayuda a organizarlo.', 'sticpa');
    }
    $html = "<div class='stic-sino stic-sino--pago' data-answer='" . esc_attr($answer) . "'>";
    $html .= "<p class='stic-sino-estado" . ($answer !== '' ? ' stic-sino-estado--' . esc_attr($answer) : '') . "'>" . esc_html($estado) . "</p>";
    if ($answer === 'no' && $note !== '') {
        $html .= "<p class='stic-sino-nota-leida'>" . esc_html($note) . "</p>";
    }
    if (!$abierto) {
        if ($motivo !== '') {
            $html .= "<p class='stic-sino-motivo'>" . esc_html($motivo) . "</p>";
        }
        return $html . "</div>";
    }

    $precio = sticpa_event_answer_price_label($price);
    $apuntarse = '?internalpage=single_stic_registrations&action=create&from=stic_events&id=' . rawurlencode((string) $eventId);
    $base = strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?');
    if (is_array($rapido)) {
        // UN SOLO TOQUE: sin preguntas y con la domiciliación ya guardada, el
        // «sí» se guarda aquí mismo por el alta de siempre (que lo comprueba todo
        // otra vez y lee la cuenta en el servidor, nunca de este formulario).
        $cuentaTxt = $rapido['mask'] . (($rapido['titular'] ?? '') !== '' ? ' · ' . $rapido['titular'] : '');
        $html .= "<form class='stic-sino-form stic-sino-rapido' method='post' action='" . esc_url(home_url() . '/wp-admin/admin-post.php') . "'>"
            . "<input type='hidden' name='action' value='single_stic_registrations'>"
            . "<input type='hidden' name='stic-action' value='create'>"
            . "<input type='hidden' name='id' value=''>"
            . "<input type='hidden' name='stic_registrations_stic_eventsstic_events_ida' value='" . esc_attr((string) $eventId) . "'>"
            . "<input type='hidden' name='status' value='confirmed'>"
            . "<input type='hidden' name='participation_type' value='attendant'>"
            . "<input type='hidden' name='attendees' value='1'>"
            . "<input type='hidden' name='sticpa_pago_metodo' value='direct_debit'>"
            . "<input type='hidden' name='scp_current_url' value='" . esc_attr($base . '?internalpage=single_stic_registrations') . "'>"
            . sticpa_form_fields_input('single_stic_registrations', sticpa_event_answer_quick_fields())
            . "<p class='stic-sino-cambiar'>" . esc_html(sprintf(
                /* translators: 1: precio («10 €»), 2: cuenta tapada y titular */
                __('Si vienes, se pagan %1$s por domiciliación en tu cuenta %2$s.', 'sticpa'),
                $precio, $cuentaTxt
            )) . "</p>"
            . "<label class='stic-sino-label' for='sticpa_comentarios'>" . esc_html__('Comentarios, necesidades, avisos…', 'sticpa') . "</label>"
            . "<textarea id='sticpa_comentarios' name='sticpa_comentarios' rows='2' maxlength='" . (int) sticpa_registration_text_max() . "'"
            . " placeholder='" . esc_attr__('Alergias, medicación… (opcional)', 'sticpa') . "'></textarea>"
            . "<div class='stic-sino-botones stic-sino-botones--uno'>"
            . "<button type='submit' class='stic-rec-btn stic-rec-btn--primary stic-sino-si'>"
            . esc_html($answer === 'no' ? __('He cambiado de idea: vamos', 'sticpa') : __('Sí, vamos', 'sticpa')) . "</button>"
            . "</div></form>"
            . "<p class='stic-sino-cambiar'><a href='" . esc_url($apuntarse) . "'>" . esc_html__('Pagar de otra forma', 'sticpa') . "</a></p>";
    } else {
        $html .= "<p class='stic-sino-cambiar'>"
            . esc_html(sprintf(
                /* translators: %s: precio, p. ej. «10 €» */
                __('Esta actividad cuesta %s: si vienes, te apuntas y eliges cómo pagar.', 'sticpa'),
                $precio
            )) . "</p>";
        $html .= "<a class='stic-rec-btn stic-rec-btn--primary stic-sino-si' href='" . esc_url($apuntarse) . "'>"
            . esc_html($answer === 'no' ? __('He cambiado de idea: apuntarme', 'sticpa') : __('Sí, vamos: apuntarme', 'sticpa')) . "</a>";
    }
    // El «no» va plegado: lo normal es apuntarse, y no hay que pulsar «no» sin querer.
    $html .= "<details class='stic-sino-modificar'><summary class='stic-rec-btn stic-rec-btn--ghost'>"
        . "<span>" . esc_html($answer === 'no' ? __('Cambiar mi comentario', 'sticpa') : __('No podemos venir', 'sticpa')) . "</span></summary>"
        . "<form class='stic-sino-form' method='post' action='" . esc_url(home_url() . '/wp-admin/admin-post.php') . "'>"
        . "<input type='hidden' name='action' value='single_stic_registrations'>"
        . "<input type='hidden' name='stic-action' value='answer'>"
        . "<input type='hidden' name='sticpa_event_id' value='" . esc_attr((string) $eventId) . "'>"
        . "<input type='hidden' name='scp_current_url' value='" . esc_attr($base . '?internalpage=single_stic_events') . "'>"
        . sticpa_form_fields_input('single_stic_registrations', array())
        . "<label class='stic-sino-label' for='sticpa_answer_note'>" . esc_html__('Comentarios, avisos…', 'sticpa') . "</label>"
        . "<textarea id='sticpa_answer_note' name='sticpa_answer_note' rows='3' maxlength='" . (int) sticpa_event_answer_note_max() . "'"
        . " placeholder='" . esc_attr__('Si quieres contarnos por qué no podéis venir (opcional)', 'sticpa') . "'>"
        . esc_textarea($answer === 'no' ? $note : '') . "</textarea>"
        . "<div class='stic-sino-botones'>"
        . "<button type='submit' name='sticpa_answer' value='no' class='stic-rec-btn stic-rec-btn--ghost stic-sino-no' aria-pressed='" . ($answer === 'no' ? 'true' : 'false') . "'>"
        . esc_html__('No podemos', 'sticpa') . "</button>"
        . "</div></form></details>";
    return $html . "</div>";
}

/**
 * EL GUARD Y EL GUARDADO de «Sí, vamos» / «No podemos». Siempre termina en una
 * redirección a la ficha del evento (con `msg`).
 *
 * Que no se guarda si: no hay firma del formulario atada a la sesión (CSRF), el
 * evento no existe o no es de sí/no, no es para esta persona (audiencia) o el
 * plazo no está abierto, o el CRM no tiene el estado en su desplegable. Se
 * modifica la inscripción que ya hay (sea la que cuenta, un «No participa»
 * anterior o una baja); solo si no hay ninguna se crea, de la persona de la
 * sesión y asignada a quien organiza el evento (como la inscripción de
 * siempre). Nunca se toca la de otra persona: se busca solo entre las propias.
 */
function sticpa_handle_event_answer($objSCP)
{
    $eventId = trim((string) ($_REQUEST['sticpa_event_id'] ?? ''));
    $eventosUrl = sticpa_return_path() . '?internalpage=list_stic_events';
    if ($eventId === '' || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $eventId) || !sticpa_form_is_genuine('single_stic_registrations')) {
        wp_safe_redirect($eventosUrl);
        exit;
    }
    $fichaUrl = sticpa_return_path() . '?internalpage=single_stic_events&action=detail&id=' . rawurlencode($eventId);
    $answer = (string) ($_REQUEST['sticpa_answer'] ?? '');
    $status = sticpa_event_answer_status($answer);
    if ($status === '') {
        wp_safe_redirect($fichaUrl . '&msg=sino_error');
        exit;
    }
    $note = trim((string) wp_unslash($_REQUEST['sticpa_answer_note'] ?? ''));
    $note = function_exists('mb_substr') ? mb_substr($note, 0, sticpa_event_answer_note_max()) : substr($note, 0, sticpa_event_answer_note_max());
    $note = sanitize_textarea_field($note);

    $ev = $objSCP->getRecordDetail($eventId, 'stic_Events', sticpa_event_fields_to_request($objSCP));
    $eventNvl = $ev->entry_list[0]->name_value_list ?? null;
    if (!$eventNvl) {
        wp_safe_redirect($eventosUrl);
        exit;
    }
    // Un evento que no es de sí/no se contesta inscribiéndose, como siempre.
    $modo = sticpa_event_answer_mode($eventNvl);
    $inscribirseUrl = sticpa_return_path() . '?internalpage=single_stic_registrations&action=create&from=stic_events&id=' . urlencode($eventId);
    if (!sticpa_event_answer_is_si_no($modo)) {
        wp_safe_redirect($inscribirseUrl);
        exit;
    }
    // Sí/no de PAGO: el «sí» no se guarda aquí (no sabe cobrar), es la inscripción de siempre.
    if ($modo === 'si_no_pago' && $answer === 'yes') {
        wp_safe_redirect($inscribirseUrl);
        exit;
    }
    // Audiencia y plazo: el guard de verdad.
    if (!empty(sticpa_event_signup_block($objSCP, $eventId, $eventNvl)['bloqueado'])) {
        wp_safe_redirect($fichaUrl . '&msg=sino_cerrada');
        exit;
    }
    // Solo se escribe una clave que existe en el desplegable del CRM.
    $opciones = sticpa_crm_enum_options(sticpa_registration_definition($objSCP), 'status');
    if (!isset($opciones[$status])) {
        wp_safe_redirect($fichaUrl . '&msg=sino_error');
        exit;
    }

    $datos = array(
        'status' => $status,
        'special_needs' => $note !== '' ? '1' : '0',
        'special_needs_description' => $note,
    );
    $existente = sticpa_event_answer_find($objSCP, $eventId, true);
    // Con pago, quien YA tiene plaza no la pierde por un «no» suelto: tiene
    // un compromiso y pagos colgando. Para eso, «Cancelar mi inscripción».
    if ($modo === 'si_no_pago' && $existente && $existente['answer'] === 'yes') {
        wp_safe_redirect($fichaUrl . '&msg=sino_inscrita');
        exit;
    }
    if ($existente) {
        $datos['id'] = $existente['id'];
    } else {
        $personaField = getDestinationModule() === 'Accounts'
            ? 'stic_registrations_accountsaccounts_ida'
            : 'stic_registrations_contactscontacts_ida';
        $datos[$personaField] = $_SESSION['scp_user_id'];
        $datos['stic_registrations_stic_eventsstic_events_ida'] = $eventId;
        $datos['participation_type'] = 'attendant';
        $datos['attendees'] = 1;
        $datos['registration_date'] = gmdate('Y-m-d H:i:s');
        // De quien organiza el evento, como la inscripción de siempre (plan 041).
        $delegacion = trim((string) ($eventNvl->assigned_user_id->value ?? ''));
        if ($delegacion === '' && function_exists('sticpa_pl_home_delegation')) {
            $delegacion = (string) sticpa_pl_home_delegation($objSCP);
        }
        if ($delegacion !== '') {
            $datos['assigned_user_id'] = $delegacion;
        }
    }
    if (!$objSCP->set_entry('stic_Registrations', $datos)) {
        wp_safe_redirect($fichaUrl . '&msg=sino_error');
        exit;
    }
    if (function_exists('sticpa_calendar_flush_cache')) {
        sticpa_calendar_flush_cache();
    }
    sticpa_registration_memo_reset();
    wp_safe_redirect($fichaUrl . '&msg=' . ($answer === 'yes' ? 'sino_si' : 'sino_no'));
    exit;
}
