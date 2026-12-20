<?php
/**
 * PERSONAS DE FUERA — apuntarse a un evento sin estar en Comunica (20/12/2026).
 * ----------------------------------------------------------------------------
 * Página PÚBLICA (sin sesión) por evento: `/inscripcion-fuera/?e=<id del evento>`.
 * La rellena la familia (o la persona, si es mayor de edad) y deja en el CRM:
 *
 *   · la ficha de la persona con el papel `^externo^` («Externo»), asignada a la
 *     delegación del evento y con el evento escrito en su descripción;
 *   · si es menor, la ficha de su madre, padre o tutor/a (también Externo, o la
 *     que ya exista con ese documento) y su relación de familia, firmante;
 *   · su inscripción, confirmada, con el tutor en los campos `ajmcm_tutor1_*`.
 *
 * Lo mismo que el botón «Persona de fuera» de Comunica Tools
 * (`comunicaTools:api/_lib/externals.ts`, docs/EXTERNOS.md): si cambias una, mira la otra.
 *
 * Reglas:
 *   · Solo si el evento tiene marcada la casilla «Permite inscripciones de fuera»
 *     (`ajmcm_externos_c`). Si el campo aún no existe en el CRM, la página está
 *     CERRADA: ante la duda, no se abre una puerta pública que escribe.
 *   · Ni un evento ya acabado.
 *   · **Quien ya está en Comunica no se crea**: se le manda a su área privada. Se
 *     busca por documento y por nombre, apellidos y fecha de nacimiento. No se
 *     dice quién es ni de qué delegación (la página es pública).
 *   · Una ficha que ya era de fuera se reaprovecha (no se toca); si ya estaba
 *     apuntada a ese evento, se dice y no se crea nada.
 *   · Tope de envíos por IP y campo trampa. Nunca salud, IBAN ni token.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('STICPA_EXT_PATH')) {
    define('STICPA_EXT_PATH', '/inscripcion-fuera');
}

const STICPA_EXT_ROLE = 'externo';
const STICPA_EXT_FIELD = 'ajmcm_externos_c';

/** El enlace público de un evento (lo copia Comunica Tools con el mismo formato). */
function sticpa_ext_url($eventId)
{
    return home_url(STICPA_EXT_PATH . '/') . '?e=' . rawurlencode((string) $eventId);
}

/* ============================================================================
 *  Lo puro: limpiar y validar lo que llega
 * ========================================================================== */

/** Claves de un multiselección de SuiteCRM (`^a^,^b^`). */
function sticpa_ext_keys($raw)
{
    $out = array();
    foreach (explode(',', (string) $raw) as $k) {
        $k = strtolower(trim(str_replace('^', '', $k)));
        if ($k !== '') {
            $out[] = $k;
        }
    }
    return $out;
}

/** De fuera: el papel `externo` y ningún otro. */
function sticpa_ext_is_external($raw)
{
    $keys = sticpa_ext_keys($raw);
    if (empty($keys)) {
        return false;
    }
    foreach ($keys as $k) {
        if ($k !== STICPA_EXT_ROLE) {
            return false;
        }
    }
    return true;
}

/** `nif` · `nie` · `passport` por la forma del documento (normalizado). */
function sticpa_ext_doc_type($doc)
{
    if ($doc === '') {
        return '';
    }
    if (preg_match('/^\d{8}[A-Z]$/', $doc)) {
        return 'nif';
    }
    if (preg_match('/^[XYZ]\d{7}[A-Z]$/', $doc)) {
        return 'nie';
    }
    return 'passport';
}

/** Un DNI o NIE con la letra mal (un pasaporte no se comprueba). */
function sticpa_ext_doc_letter_wrong($doc)
{
    $letters = 'TRWAGMYFPDXBNJZSQVHLCKE';
    $t = sticpa_ext_doc_type($doc);
    if ($t === 'nif') {
        return $letters[((int) substr($doc, 0, 8)) % 23] !== $doc[8];
    }
    if ($t === 'nie') {
        return $letters[((int) (strpos('XYZ', $doc[0]) . substr($doc, 1, 7))) % 23] !== $doc[8];
    }
    return false;
}

/** Un nombre: solo letras, espacios, guiones, puntos y apóstrofos; 60 como mucho. */
function sticpa_ext_name($raw)
{
    $s = trim(preg_replace('/\s+/u', ' ', (string) $raw));
    $s = preg_replace("/[^\\p{L}\\p{M} .'\\-]/u", '', $s);
    return function_exists('mb_substr') ? mb_substr($s, 0, 60, 'UTF-8') : substr($s, 0, 60);
}

/** Para meter un texto ya limpio en la `query` de la API: comillas dobladas. */
function sticpa_ext_q($s)
{
    return str_replace(array('\\', "'"), array('', "''"), (string) $s);
}

function sticpa_ext_phone($raw)
{
    $s = preg_replace('/[^0-9+]/', '', (string) $raw);
    return substr($s, 0, 20);
}

function sticpa_ext_age($birthdate, $today)
{
    $b = DateTime::createFromFormat('!Y-m-d', $birthdate);
    $t = DateTime::createFromFormat('!Y-m-d', $today);
    return ($b && $t) ? (int) $b->diff($t)->y : -1;
}

/**
 * Lo que llega del formulario → `[datos, errores]`. Los errores van por campo,
 * con el texto que se enseña.
 */
function sticpa_ext_parse(array $in, $today)
{
    $g = function ($k) use ($in) {
        return isset($in[$k]) ? trim((string) $in[$k]) : '';
    };
    $err = array();
    $p = array(
        'firstName' => sticpa_ext_name($g('p_first')),
        'lastName' => sticpa_ext_name($g('p_last')),
        'birthdate' => $g('p_birth'),
        'gender' => in_array($g('p_gender'), array('female', 'male', 'other'), true) ? $g('p_gender') : '',
        'doc' => sticpa_dni_normalize($g('p_doc')),
        'email' => strtolower($g('p_email')),
        'phone' => sticpa_ext_phone($g('p_phone')),
    );
    if ($p['firstName'] === '') {
        $err['p_first'] = 'Falta el nombre.';
    }
    if ($p['lastName'] === '') {
        $err['p_last'] = 'Faltan los apellidos.';
    }
    $age = preg_match('/^\d{4}-\d{2}-\d{2}$/', $p['birthdate']) ? sticpa_ext_age($p['birthdate'], $today) : -1;
    if ($age < 0 || $age > 110) {
        $err['p_birth'] = 'Pon la fecha de nacimiento.';
        $p['birthdate'] = '';
    }
    $minor = $age >= 0 && $age < 18;
    if ($p['email'] !== '' && !is_email($p['email'])) {
        $err['p_email'] = 'Ese correo no parece bien escrito.';
    }
    if ($p['doc'] !== '' && (!sticpa_dni_es_plausible($p['doc']) || sticpa_ext_doc_letter_wrong($p['doc']))) {
        $err['p_doc'] = 'Revisa el documento: la letra no cuadra.';
    }
    // Desde los 14 el DNI es obligatorio en España; antes, puede no tenerlo.
    if ($p['doc'] === '' && $age >= 14) {
        $err['p_doc'] = 'Pon su DNI, NIE o pasaporte.';
    }
    if (!$minor && $age >= 0 && $p['email'] === '' && $p['phone'] === '') {
        $err['p_phone'] = 'Deja un teléfono o un correo para poder avisarte.';
    }

    $t = null;
    if ($minor) {
        $t = array(
            'firstName' => sticpa_ext_name($g('t_first')),
            'lastName' => sticpa_ext_name($g('t_last')),
            'doc' => sticpa_dni_normalize($g('t_doc')),
            'email' => strtolower($g('t_email')),
            'phone' => sticpa_ext_phone($g('t_phone')),
            'relation' => in_array($g('t_rel'), array('mother', 'father', 'legal'), true) ? $g('t_rel') : '',
        );
        if ($t['firstName'] === '' || $t['lastName'] === '') {
            $err['t_first'] = 'Pon el nombre y los apellidos de la madre, el padre o el tutor/a.';
        }
        if ($t['relation'] === '') {
            $err['t_rel'] = 'Elige qué es del menor.';
        }
        if ($t['doc'] === '' || !sticpa_dni_es_plausible($t['doc']) || sticpa_ext_doc_letter_wrong($t['doc'])) {
            $err['t_doc'] = 'Pon su DNI, NIE o pasaporte (revisa la letra).';
        } elseif ($t['doc'] === $p['doc']) {
            $err['t_doc'] = 'El documento del tutor/a no puede ser el del menor.';
        }
        if ($t['phone'] === '') {
            $err['t_phone'] = 'Pon un teléfono.';
        }
        if ($t['email'] !== '' && !is_email($t['email'])) {
            $err['t_email'] = 'Ese correo no parece bien escrito.';
        }
        if ($g('authorize') !== '1') {
            $err['authorize'] = 'Hace falta la autorización.';
        }
    }
    if ($g('privacy') !== '1') {
        $err['privacy'] = 'Hace falta aceptar el tratamiento de datos.';
    }
    $note = trim(preg_replace('/\s+/u', ' ', $g('note')));
    $note = function_exists('mb_substr') ? mb_substr($note, 0, 300, 'UTF-8') : substr($note, 0, 300);

    return array(array('person' => $p, 'tutor' => $t, 'minor' => $minor, 'note' => $note), $err);
}

/** Lo que se escribe en la descripción: a qué evento vino, cuándo y por dónde. */
function sticpa_ext_note($eventName, $eventStart, $today, $tutorOf = '')
{
    $d = function ($ymd) {
        return implode('/', array_reverse(explode('-', substr((string) $ymd, 0, 10))));
    };
    $when = $eventStart ? ' (' . $d($eventStart) . ')' : '';
    $who = $tutorOf !== '' ? 'Tutor/a de ' . $tutorOf . ', apuntado/a' : 'Apuntado/a';
    return 'Externo/a: ' . $who . ' al evento «' . $eventName . '»' . $when
        . ' desde el enlace público el ' . $d($today) . '. No está en los grupos de Comunica.';
}

/* ============================================================================
 *  El CRM
 * ========================================================================== */

function sticpa_ext_nvl($entry, $field)
{
    if (is_object($entry) && isset($entry->name_value_list->$field)) {
        return (string) $entry->name_value_list->$field->value;
    }
    return '';
}

/**
 * El evento, si admite gente de fuera. Por `get_entry` directo (no por el
 * middleware, que no conoce la casilla nueva). null = cerrado.
 */
function sticpa_ext_event($objSCP, $eventId, $today)
{
    if (!preg_match('/^[0-9a-f\-]{36}$/i', (string) $eventId)) {
        return null;
    }
    $r = $objSCP->call('get_entry', array(
        'session' => $objSCP->session_id,
        'module_name' => 'stic_Events',
        'id' => $eventId,
        'select_fields' => array('id', 'name', 'start_date', 'end_date', 'assigned_user_id', STICPA_EXT_FIELD),
        'link_name_to_fields_array' => array(),
    ), $objSCP->url);
    $e = isset($r->entry_list[0]) ? $r->entry_list[0] : null;
    if (!$e || sticpa_ext_nvl($e, 'id') === '' || sticpa_ext_nvl($e, STICPA_EXT_FIELD) !== '1') {
        return null;
    }
    $owner = sticpa_ext_nvl($e, 'assigned_user_id');
    if ($owner === '' || $owner === '1') {
        return null;
    }
    $end = substr(sticpa_ext_nvl($e, 'end_date') ?: sticpa_ext_nvl($e, 'start_date'), 0, 10);
    if ($end !== '' && $end < $today) {
        return null;
    }
    return array(
        'id' => sticpa_ext_nvl($e, 'id'),
        'name' => sticpa_ext_nvl($e, 'name'),
        'start' => substr(sticpa_ext_nvl($e, 'start_date'), 0, 10),
        'owner' => $owner,
    );
}

/** Fichas del CRM con ese documento o con ese nombre, apellidos y nacimiento. */
function sticpa_ext_find($objSCP, $doc, $first = '', $last = '', $birth = '')
{
    $or = array();
    if ($doc !== '') {
        $or[] = "stic_identification_number_c = '" . sticpa_ext_q($doc) . "'";
    }
    if ($first !== '' && $last !== '' && $birth !== '') {
        $or[] = "(first_name = '" . sticpa_ext_q($first) . "' AND last_name = '" . sticpa_ext_q($last)
            . "' AND birthdate = '" . sticpa_ext_q($birth) . "')";
    }
    if (empty($or)) {
        return array();
    }
    $r = $objSCP->call('get_entry_list', array(
        'session' => $objSCP->session_id,
        'module_name' => 'Contacts',
        'query' => '(' . implode(' OR ', $or) . ')',
        'order_by' => '',
        'offset' => 0,
        // Un campo custom en select_fields: así SuiteCRM hace el JOIN con contacts_cstm (ver getContactByDocument).
        'select_fields' => array('id', 'first_name', 'last_name', 'stic_relationship_type_c', 'stic_identification_number_c'),
        'max_results' => 5,
        'deleted' => 0,
    ), $objSCP->url);
    $out = array();
    foreach ((isset($r->entry_list) && is_array($r->entry_list)) ? $r->entry_list : array() as $e) {
        $id = sticpa_ext_nvl($e, 'id');
        if ($id !== '') {
            $out[] = array('id' => $id, 'external' => sticpa_ext_is_external(sticpa_ext_nvl($e, 'stic_relationship_type_c')));
        }
    }
    return $out;
}

/** ¿Ya tiene una inscripción viva en ese evento? */
function sticpa_ext_registered($objSCP, $contactId, $eventId)
{
    $r = $objSCP->call('get_relationships', array(
        'session' => $objSCP->session_id,
        'module_name' => 'Contacts',
        'module_id' => $contactId,
        'link_field_name' => 'stic_registrations_contacts',
        'related_module_query' => '',
        'related_fields' => array('id'),
        'related_module_link_name_to_fields_array' => array(),
        'deleted' => 0, 'order_by' => '', 'offset' => 0, 'limit' => 50,
    ), $objSCP->url);
    foreach ((isset($r->entry_list) && is_array($r->entry_list)) ? $r->entry_list : array() as $reg) {
        $regId = sticpa_ext_nvl($reg, 'id');
        if ($regId === '') {
            continue;
        }
        $ev = $objSCP->call('get_relationships', array(
            'session' => $objSCP->session_id,
            'module_name' => 'stic_Registrations',
            'module_id' => $regId,
            'link_field_name' => 'stic_registrations_stic_events',
            'related_module_query' => '',
            'related_fields' => array('id'),
            'related_module_link_name_to_fields_array' => array(),
            'deleted' => 0, 'order_by' => '', 'offset' => 0, 'limit' => 1,
        ), $objSCP->url);
        if (isset($ev->entry_list[0]) && sticpa_ext_nvl($ev->entry_list[0], 'id') === $eventId) {
            return true;
        }
    }
    return false;
}

/** Hora de Madrid: `[YYYY-MM-DD, HH:MM:SS]`. */
function sticpa_ext_madrid_now()
{
    $d = new DateTime('now', new DateTimeZone('Europe/Madrid'));
    return array($d->format('Y-m-d'), $d->format('H:i:s'));
}

/**
 * Apunta a la persona. Devuelve `['ok' => true]` o `['ok' => false, 'code' => …]`:
 * `inside` (ya está en Comunica), `registered` (ya apuntada), `crm` (algo falló).
 */
function sticpa_ext_register($objSCP, array $event, array $data, $today, $time)
{
    $p = $data['person'];
    $t = $data['tutor'];
    $owner = $event['owner'];

    // 1) ¿Ya está? De dentro: no se crea nada.
    $found = sticpa_ext_find($objSCP, $p['doc'], $p['firstName'], $p['lastName'], $p['birthdate']);
    foreach ($found as $m) {
        if (!$m['external']) {
            return array('ok' => false, 'code' => 'inside');
        }
    }
    $personId = isset($found[0]) ? $found[0]['id'] : '';
    if ($personId !== '' && sticpa_ext_registered($objSCP, $personId, $event['id'])) {
        return array('ok' => false, 'code' => 'registered');
    }
    $fullName = $p['firstName'] . ' ' . $p['lastName'];
    if ($personId === '') {
        $row = array(
            'first_name' => $p['firstName'],
            'last_name' => $p['lastName'],
            'birthdate' => $p['birthdate'],
            'stic_relationship_type_c' => '^' . STICPA_EXT_ROLE . '^',
            'assigned_user_id' => $owner,
            'description' => sticpa_ext_note($event['name'], $event['start'], $today),
        );
        if ($p['email'] !== '') {
            $row['email1'] = $p['email'];
        }
        if ($p['phone'] !== '') {
            $row['phone_mobile'] = $p['phone'];
        }
        if ($p['gender'] !== '') {
            $row['stic_gender_c'] = $p['gender'];
        }
        if ($p['doc'] !== '') {
            $row['stic_identification_number_c'] = $p['doc'];
            $row['stic_identification_type_c'] = sticpa_ext_doc_type($p['doc']);
        }
        $personId = (string) $objSCP->set_entry('Contacts', $row);
        if ($personId === '') {
            return array('ok' => false, 'code' => 'crm');
        }
    }

    // 2) El tutor: el que ya exista con ese documento (de dentro o de fuera, no se toca) o uno nuevo.
    if ($t) {
        $known = sticpa_ext_find($objSCP, $t['doc']);
        $tutorId = isset($known[0]) ? $known[0]['id'] : '';
        if ($tutorId === '') {
            $row = array(
                'first_name' => $t['firstName'],
                'last_name' => $t['lastName'],
                'phone_mobile' => $t['phone'],
                'stic_identification_number_c' => $t['doc'],
                'stic_identification_type_c' => sticpa_ext_doc_type($t['doc']),
                'stic_relationship_type_c' => '^' . STICPA_EXT_ROLE . '^',
                'assigned_user_id' => $owner,
                'description' => sticpa_ext_note($event['name'], $event['start'], $today, $fullName),
            );
            if ($t['email'] !== '') {
                $row['email1'] = $t['email'];
            }
            $tutorId = (string) $objSCP->set_entry('Contacts', $row);
        }
        if ($tutorId !== '') {
            $labels = array('mother' => 'Madre', 'father' => 'Padre', 'legal' => 'Tutor/a');
            $envId = (string) $objSCP->set_entry('stic_Personal_Environment', array(
                'name' => $t['firstName'] . ' ' . $t['lastName'] . ' - ' . $labels[$t['relation']] . ' - ' . $fullName,
                'relationship_type' => $t['relation'],
                'start_date' => $today,
                'authorized_signer' => '1',
                'assigned_user_id' => $owner,
                'description' => 'Persona de fuera: apuntada al evento «' . $event['name'] . '» desde el enlace público.',
                'stic_personal_environment_contactscontacts_ida' => $personId,
                'stic_personal_environment_contacts_1contacts_ida' => $tutorId,
            ));
            if ($envId !== '') {
                $objSCP->set_relationship('stic_Personal_Environment', $envId, 'stic_personal_environment_contacts', array($personId));
                $objSCP->set_relationship('stic_Personal_Environment', $envId, 'stic_personal_environment_contacts_1', array($tutorId));
            }
        }
    }

    // 3) La inscripción, de quien organiza el evento, confirmada.
    $reg = array(
        'stic_registrations_contactscontacts_ida' => $personId,
        'stic_registrations_stic_eventsstic_events_ida' => $event['id'],
        'status' => 'confirmed',
        'participation_type' => 'attendant',
        'registration_date' => $today . ' ' . $time,
        'assigned_user_id' => $owner,
    );
    if ($data['note'] !== '') {
        $reg['special_needs'] = '1';
        $reg['special_needs_description'] = $data['note'];
    }
    if ($t) {
        $reg += array(
            'ajmcm_tutor1_firstname_c' => $t['firstName'],
            'ajmcm_tutor1_lastname_c' => $t['lastName'],
            'ajmcm_tutor1_relationship_c' => $t['relation'],
            'ajmcm_tutor1_phone_c' => $t['phone'],
            'ajmcm_tutor1_dni_c' => $t['doc'],
        );
        if ($t['email'] !== '') {
            $reg['ajmcm_tutor1_email_c'] = $t['email'];
        }
    }
    $regId = (string) $objSCP->set_entry('stic_Registrations', $reg);
    if ($regId === '') {
        // Un timeout no es un fallo: si ya está, vale.
        if (sticpa_ext_registered($objSCP, $personId, $event['id'])) {
            return array('ok' => true);
        }
        return array('ok' => false, 'code' => 'crm');
    }
    $objSCP->set_relationship('stic_Registrations', $regId, 'stic_registrations_stic_events', array($event['id']));
    $objSCP->set_relationship('stic_Registrations', $regId, 'stic_registrations_contacts', array($personId));
    return array('ok' => true);
}

/* ============================================================================
 *  Tope por IP
 * ========================================================================== */

function sticpa_ext_ip_key()
{
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    return $ip === '' ? '' : 'sticpa_ext_ip_' . md5($ip);
}

/** ¿Puede mandar otro? 8 envíos por hora y por IP (una familia con varios hijos cabe). */
function sticpa_ext_allowed()
{
    $k = sticpa_ext_ip_key();
    return $k === '' || (int) get_transient($k) < (int) apply_filters('sticpa_ext_ip_max', 8);
}

function sticpa_ext_note_try()
{
    $k = sticpa_ext_ip_key();
    if ($k !== '') {
        set_transient($k, ((int) get_transient($k)) + 1, HOUR_IN_SECONDS);
    }
}

/* ============================================================================
 *  La página
 * ========================================================================== */

add_action('init', 'sticpa_ext_route', 0);
function sticpa_ext_route()
{
    if (is_admin()) {
        return;
    }
    $path = rtrim((string) parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_PATH), '/');
    if ($path !== STICPA_EXT_PATH) {
        return;
    }
    nocache_headers();
    header('X-Robots-Tag: noindex, nofollow');

    list($today, $time) = sticpa_ext_madrid_now();
    $eventId = isset($_GET['e']) ? preg_replace('/[^0-9a-fA-F\-]/', '', (string) $_GET['e']) : '';
    $objSCP = SugarRestApiCall::getObjSCP();
    $event = $objSCP ? sticpa_ext_event($objSCP, $eventId, $today) : null;

    $state = array('values' => array(), 'errors' => array(), 'msg' => '', 'done' => isset($_GET['ok']));
    if ($event && $_SERVER['REQUEST_METHOD'] === 'POST' && !$state['done']) {
        $in = wp_unslash($_POST);
        $state['values'] = $in;
        if (!empty($in['web'])) {
            // El campo trampa: un robot. Se le contesta como si nada.
            wp_safe_redirect(add_query_arg('ok', '1', sticpa_ext_url($event['id'])));
            exit;
        }
        if (!wp_verify_nonce(isset($in['_n']) ? (string) $in['_n'] : '', 'sticpa_ext_' . $event['id'])) {
            $state['msg'] = 'La página llevaba demasiado rato abierta. Vuelve a enviarla.';
        } elseif (!sticpa_ext_allowed()) {
            $state['msg'] = 'Se han enviado muchas inscripciones desde aquí. Prueba dentro de una hora.';
        } else {
            sticpa_ext_note_try();
            list($data, $errors) = sticpa_ext_parse($in, $today);
            $state['errors'] = $errors;
            if (empty($errors)) {
                $res = sticpa_ext_register($objSCP, $event, $data, $today, $time);
                if ($res['ok']) {
                    wp_safe_redirect(add_query_arg('ok', '1', sticpa_ext_url($event['id'])));
                    exit;
                }
                $area = get_option('sticpa_scp_area_url') ?: home_url('/');
                $msgs = array(
                    'inside' => 'Ya estás en Comunica, así que no hace falta este formulario: apúntate desde tu área privada (<a href="'
                        . esc_url($area) . '">entrar</a>). Si crees que es un error, escribe a quien organiza.',
                    'registered' => 'Ya estaba apuntado/a a este evento. No hace falta hacer nada más.',
                    'crm' => 'No se ha podido guardar ahora mismo. Prueba otra vez en un rato o avisa a quien organiza.',
                );
                $state['msg'] = $msgs[$res['code']];
            }
        }
    }

    status_header($event ? 200 : 404);
    header('Content-Type: text/html; charset=utf-8');
    echo sticpa_ext_page_html($event, $state);
    exit;
}

function sticpa_ext_page_html($event, array $state)
{
    $css = '';
    foreach (array('css/stic-base.css', 'css/custom-style.css') as $f) {
        $css .= '<link rel="stylesheet" href="' . esc_url(plugins_url($f, dirname(__FILE__) . '/sinergiacrm-private-area.php')) . '">';
    }
    $title = $event ? 'Inscripción: ' . $event['name'] : 'Inscripción cerrada';
    $h = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><title>' . esc_html($title) . '</title>' . $css
        . '<style>body{margin:0;background:var(--stic-bg,#f6f7f9);font-family:var(--stic-font,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif);color:#1d2939}.ext{max-width:560px;margin:0 auto;padding:24px 16px 48px;font-family:inherit}'
        . '.ext h1{font-size:1.5rem;margin:0 0 4px}.ext .sub{color:var(--stic-muted,#666);margin:0 0 20px}'
        . '.ext fieldset{border:1px solid var(--stic-border,#ddd);border-radius:12px;padding:16px;margin:0 0 16px;background:#fff}'
        . '.ext legend{font-weight:600;padding:0 6px}.ext label{display:block;font-size:.95rem;margin:10px 0 4px}'
        . '.ext input[type=text],.ext input[type=email],.ext input[type=tel],.ext input[type=date],.ext select,.ext textarea{width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid var(--stic-border,#ccc);border-radius:8px;font:inherit}'
        . '.ext .err{color:#b42318;font-size:.875rem;margin:4px 0 0}.ext .box{padding:12px 14px;border-radius:10px;margin:0 0 16px}'
        . '.ext .box.bad{background:#fef3f2;color:#7a271a}.ext .box.ok{background:#ecfdf3;color:#054f31}'
        . '.ext .check{display:flex;gap:10px;align-items:flex-start;margin:12px 0}.ext .check input{margin-top:4px}'
        . '.ext button{width:100%;padding:14px;border:0;border-radius:10px;font:inherit;font-weight:600;background:var(--stic-primary,#1d4ed8);color:#fff;cursor:pointer}'
        . '.ext .hp{position:absolute;left:-9999px}.ext #tutor[hidden]{display:none}</style></head><body><main class="ext">';

    if (!$event) {
        $h .= '<h1>Esta inscripción no está abierta</h1><p class="sub">El enlace no es de un evento que admita inscripciones de fuera, o el evento ya ha pasado. Pregunta a quien te lo ha mandado.</p>';
        return $h . '</main></body></html>';
    }
    $h .= '<h1>' . esc_html($event['name']) . '</h1>';
    if ($event['start']) {
        $h .= '<p class="sub">' . esc_html(implode('/', array_reverse(explode('-', $event['start'])))) . ' · Inscripción para quien no está en Comunica</p>';
    }
    if ($state['done']) {
        $h .= '<div class="box ok" role="status"><strong>¡Hecho!</strong> La inscripción está guardada. Si hay que apuntar a alguien más, puedes volver a rellenar el formulario.</div>'
            . '<p><a href="' . esc_url(sticpa_ext_url($event['id'])) . '">Apuntar a otra persona</a></p>';
        return $h . '</main></body></html>';
    }
    if ($state['msg'] !== '') {
        $h .= '<div class="box bad" role="alert">' . wp_kses($state['msg'], array('a' => array('href' => array()))) . '</div>';
    }
    $v = function ($k) use ($state) {
        return esc_attr(isset($state['values'][$k]) ? (string) $state['values'][$k] : '');
    };
    $e = function ($k) use ($state) {
        return isset($state['errors'][$k]) ? '<p class="err" id="err-' . $k . '">' . esc_html($state['errors'][$k]) . '</p>' : '';
    };
    $inp = function ($type, $k, $label, $extra = '') use ($v, $e, $state) {
        $bad = isset($state['errors'][$k]) ? ' aria-invalid="true" aria-describedby="err-' . $k . '"' : '';
        return '<label for="' . $k . '">' . esc_html($label) . '</label><input type="' . $type . '" id="' . $k . '" name="' . $k . '" value="' . $v($k) . '"' . $bad . ' ' . $extra . '>' . $e($k);
    };
    $sel = function ($k, $label, $opts) use ($state, $e) {
        $cur = isset($state['values'][$k]) ? (string) $state['values'][$k] : '';
        $o = '<option value="">—</option>';
        foreach ($opts as $val => $txt) {
            $o .= '<option value="' . esc_attr($val) . '"' . ($cur === $val ? ' selected' : '') . '>' . esc_html($txt) . '</option>';
        }
        return '<label for="' . $k . '">' . esc_html($label) . '</label><select id="' . $k . '" name="' . $k . '">' . $o . '</select>' . $e($k);
    };
    $chk = function ($k, $text) use ($state, $e) {
        $on = !empty($state['values'][$k]) ? ' checked' : '';
        return '<div class="check"><input type="checkbox" id="' . $k . '" name="' . $k . '" value="1"' . $on . '><label for="' . $k . '" style="margin:0">' . esc_html($text) . '</label></div>' . $e($k);
    };

    $h .= '<form method="post" action="' . esc_url(sticpa_ext_url($event['id'])) . '" novalidate>'
        . '<input type="hidden" name="_n" value="' . esc_attr(wp_create_nonce('sticpa_ext_' . $event['id'])) . '">'
        . '<div class="hp" aria-hidden="true"><label for="web">No rellenar</label><input type="text" id="web" name="web" tabindex="-1" autocomplete="off"></div>'
        . '<fieldset><legend>Quién viene</legend>'
        . $inp('text', 'p_first', 'Nombre', 'autocomplete="given-name" required')
        . $inp('text', 'p_last', 'Apellidos', 'autocomplete="family-name" required')
        . $inp('date', 'p_birth', 'Fecha de nacimiento', 'required')
        . $sel('p_gender', 'Sexo', array('female' => 'Chica / mujer', 'male' => 'Chico / hombre', 'other' => 'Otro'))
        . $inp('text', 'p_doc', 'DNI, NIE o pasaporte (obligatorio desde los 14)', 'autocapitalize="characters"')
        . $inp('tel', 'p_phone', 'Teléfono', 'autocomplete="tel"')
        . $inp('email', 'p_email', 'Correo', 'autocomplete="email"')
        . '<label for="note">¿Algo que debamos saber? (opcional)</label><textarea id="note" name="note" rows="2" maxlength="300">' . esc_textarea(isset($state['values']['note']) ? (string) $state['values']['note'] : '') . '</textarea>'
        . '</fieldset>'
        . '<fieldset id="tutor"><legend>Si es menor: madre, padre o tutor/a</legend>'
        . $sel('t_rel', 'Es su…', array('mother' => 'Madre', 'father' => 'Padre', 'legal' => 'Tutor/a legal'))
        . $inp('text', 't_first', 'Nombre')
        . $inp('text', 't_last', 'Apellidos')
        . $inp('text', 't_doc', 'DNI, NIE o pasaporte', 'autocapitalize="characters"')
        . $inp('tel', 't_phone', 'Teléfono')
        . $inp('email', 't_email', 'Correo (opcional)')
        . $chk('authorize', 'Soy su madre, padre o tutor/a legal y le autorizo a participar en esta actividad.')
        . '</fieldset>'
        . $chk('privacy', 'Acepto que el Movimiento Consolación para el Mundo guarde estos datos para organizar la actividad.')
        . '<button type="submit">Apuntar</button></form>'
        // Enseña el bloque del tutor solo si es menor (sin JS, se ve siempre).
        . '<script>(function(){var b=document.getElementById("p_birth"),t=document.getElementById("tutor");function u(){if(!b.value){t.hidden=false;return}var d=new Date(b.value),n=new Date(),a=n.getFullYear()-d.getFullYear();if(n.getMonth()<d.getMonth()||(n.getMonth()==d.getMonth()&&n.getDate()<d.getDate()))a--;t.hidden=a>=18}b.addEventListener("change",u);u()})();</script>';
    return $h . '</main></body></html>';
}
