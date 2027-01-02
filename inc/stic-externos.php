<?php
/**
 * PERSONAS DE FUERA — apuntarse a un evento sin estar en Comunica (20/12/2026).
 * ----------------------------------------------------------------------------
 * Página PÚBLICA (sin sesión) por evento: `/inscripcion-ext/?e=<id del evento>`
 * (la primera versión vivía en `/inscripcion-fuera/`, que ahora redirige aquí).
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
 *   · Tope de envíos por IP y campo trampa. Nunca token; salud, IBAN y autorizaciones, solo si el
 *     evento tiene publicado un formulario completo (inc/stic-formulario-evento.php, 24/12/2026).
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('STICPA_EXT_PATH')) {
    define('STICPA_EXT_PATH', '/inscripcion-ext');
}
/** La ruta de la primera versión (20/12/2026): sus enlaces ya se habían copiado, así que redirige. */
const STICPA_EXT_OLD_PATH = '/inscripcion-fuera';

const STICPA_EXT_ROLE = 'externo';
const STICPA_EXT_FIELD = 'ajmcm_externos_c';
/** ECE: quien elige «Otro» en «¿Con qué MCM vienes?» queda de aquí (propietario, 20/12/2026). */
const STICPA_EXT_ECE = '00000b47-d61e-af55-2cf1-698f62242013';

/**
 * Los MCM que se ofrecen en «¿Con qué MCM vienes?»: clave de `ajmcm_procendencia_c` (con sus erratas: `madird`)
 * → [nombre, usuario del CRM de esa delegación]. Los usuarios, de la tabla `users` (los mismos que
 * `$MCM_LOCAL_USUARIOS` de comunicaFormularios, 20/11/2026).
 */
function sticpa_ext_mcms()
{
    return apply_filters('sticpa_ext_mcms', array(
        'benicarlovinaros' => array('MCM Benicarló-Vinaròs', '00000ff7-6d71-9fde-2161-68cd22c587de'),
        'burriana' => array('MCM Burriana', '00000cf9-ba07-d57b-7c55-68cd2162ad76'),
        'caravaca' => array('MCM Caravaca', '00000ec3-e6cc-49d5-9a6f-68cd2174cb65'),
        'castellon' => array('MCM Castellón', '00000cd2-159a-eef9-3639-68cd21b90b6a'),
        'ciutadella' => array('MCM Ciutadella', '00000ee1-579f-40c7-4b26-68e4e5b93fb8'),
        'espinardo' => array('MCM Espinardo', '000000fe-5d4f-03f8-4fcb-68cd216263c7'),
        'granada' => array('MCM Granada', '00000f26-a9ac-8357-368b-68e4e55ded84'),
        'huetor' => array('MCM Huétor-Santillán', '00000196-7e1f-3df8-eb2d-68e4e4d7f2fd'),
        'alcora' => array("MCM L'Alcora", '00000e1e-b9c9-ca31-14d9-68e4e4bddf83'),
        'madird' => array('MCM Madrid', '00000d4a-0d98-756b-6ca5-68cd215f8070'),
        'nules' => array('MCM Nules', '00000553-a1b6-48cc-1a09-68cd227c8165'),
        'onda' => array('MCM Onda', '00000845-9263-fefa-678f-68cd22dc0416'),
        'quintanar' => array('MCM Quintanar', '0000069f-1914-c73f-a261-68e4e3e8864f'),
        'reus' => array('MCM Reus', '00000088-1fc3-3f62-908f-68e4e42926de'),
        'tortosa' => array('MCM Tortosa', '000007ca-da9e-63bd-2a91-68e4e495f074'),
        'vila-real' => array('MCM Vila-real', '000000e9-a8a3-e85f-38f0-68cd227506ea'),
        'villacanas' => array('MCM Villacañas', '000009cb-c480-6675-f2f1-68cd220b6dd8'),
        'zaragoza' => array('MCM Zaragoza', '00000c17-ea7a-646a-0dc3-68cd22bedf0c'),
    ));
}

/** La clave del MCM de un usuario del CRM (la delegación del evento), u `otros` si no es ninguno (ECE…). */
function sticpa_ext_mcm_of($userId)
{
    foreach (sticpa_ext_mcms() as $k => $m) {
        if ($m[1] === (string) $userId) {
            return $k;
        }
    }
    return 'otros';
}

/** El MCM elegido → `[usuario del CRM, clave de procedencia]`. Sin elegir, el de quien organiza. */
function sticpa_ext_mcm_owner($key, $eventOwner)
{
    $mcms = sticpa_ext_mcms();
    if ($key === '') {
        $key = sticpa_ext_mcm_of($eventOwner);
        if ($key === 'otros') {
            return array((string) $eventOwner, '');
        }
    }
    if (isset($mcms[$key])) {
        return array($mcms[$key][1], $key);
    }
    return array(STICPA_EXT_ECE, 'otros');
}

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

/**
 * La fecha de nacimiento: de las tres casillas (día, mes, año, con números como
 * en los formularios de alta: el selector nativo de fecha es un suplicio para
 * una fecha de hace 40 años) o, si no vienen, de `p_birth` ya en `YYYY-MM-DD`.
 * '' si no es una fecha que exista.
 */
function sticpa_ext_birth_from($day, $month, $year, $iso = '')
{
    $day = preg_replace('/\D/', '', (string) $day);
    $month = preg_replace('/\D/', '', (string) $month);
    $year = preg_replace('/\D/', '', (string) $year);
    if ($day !== '' || $month !== '' || $year !== '') {
        if ($day === '' || $month === '' || strlen($year) !== 4 || !checkdate((int) $month, (int) $day, (int) $year)) {
            return '';
        }
        return sprintf('%04d-%02d-%02d', (int) $year, (int) $month, (int) $day);
    }
    $iso = trim((string) $iso);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return $iso;
    }
    return '';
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
        'birthdate' => sticpa_ext_birth_from($g('p_bd'), $g('p_bm'), $g('p_by'), $g('p_birth')),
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
        $err['p_birth'] = 'Pon la fecha de nacimiento (día, mes y año).';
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
    // Teléfono y correo, opcionales (propietario, 20/12/2026): también los de un adulto.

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
    $mcm = $g('p_mcm');
    if ($mcm !== 'otros' && !isset(sticpa_ext_mcms()[$mcm])) {
        $mcm = '';
    }
    $note = trim(preg_replace('/\s+/u', ' ', $g('note')));
    $note = function_exists('mb_substr') ? mb_substr($note, 0, 300, 'UTF-8') : substr($note, 0, 300);

    return array(array('person' => $p, 'tutor' => $t, 'minor' => $minor, 'note' => $note, 'mcm' => $mcm), $err);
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
function sticpa_ext_event($objSCP, $eventId, $today, $soloAbiertos = true)
{
    if (!preg_match('/^[0-9a-f\-]{36}$/i', (string) $eventId)) {
        return null;
    }
    $r = $objSCP->call('get_entry', array(
        'session' => $objSCP->session_id,
        'module_name' => 'stic_Events',
        'id' => $eventId,
        'select_fields' => array_values(array_unique(array_merge(
            array('id', 'name', 'start_date', 'end_date', 'assigned_user_id', STICPA_EXT_FIELD),
            sticpa_ext_event_info_fields($objSCP)
        ))),
        'link_name_to_fields_array' => array(),
    ), $objSCP->url);
    $e = isset($r->entry_list[0]) ? $r->entry_list[0] : null;
    if (!$e || sticpa_ext_nvl($e, 'id') === '' || ($soloAbiertos && sticpa_ext_nvl($e, STICPA_EXT_FIELD) !== '1')) {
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
        // Lo que se enseña del evento al lado del formulario (sticpa_ext_event_view()).
        'nvl' => isset($e->name_value_list) ? $e->name_value_list : null,
    );
}

/**
 * Los campos de la información del evento que se pinta junto al formulario
 * (cartel, lema, cuerpo de la web, lugar, horario, precio, plazo). Solo los que
 * existen en el CRM, con la misma definición cacheada que la ficha del área.
 */
function sticpa_ext_event_info_fields($objSCP)
{
    $wanted = array('description', 'ajmcm_lugar_c', 'ajmcm_direccion_c', 'timetable', 'price');
    if (function_exists('sticpa_event_map_field')) {
        $wanted[] = sticpa_event_map_field();
    }
    if (function_exists('sticpa_event_registration_fields')) {
        $wanted = array_merge($wanted, sticpa_event_registration_fields());
    }
    if (function_exists('sticpa_event_web_fields')) {
        $wanted = array_merge($wanted, sticpa_event_web_fields());
    }
    if (!function_exists('sticpa_event_field_definition')) {
        return array('description');
    }
    $def = sticpa_event_field_definition($objSCP);
    $existing = is_array($def) ? array_keys($def) : array();
    return array_values(array_intersect($wanted, $existing));
}

/**
 * Lo que se pinta del evento: título (sin la etiqueta de etapa ni la sede),
 * etiqueta, lema, cartel, fechas, lugar, horario, precio, plazo y el cuerpo de
 * la web con el mismo renderizador que la página pública. Sin los documentos
 * subidos al evento: esos los sirve el área solo con sesión.
 */
function sticpa_ext_event_view(array $event)
{
    $nvl = $event['nvl'] ?? null;
    $val = function ($campo) use ($nvl) {
        return (is_object($nvl) && isset($nvl->$campo->value)) ? trim((string) $nvl->$campo->value) : '';
    };
    $tit = function_exists('mcm_cuerpo_titulo') ? mcm_cuerpo_titulo($event['name']) : array('etiqueta' => '', 'titulo' => $event['name']);
    $v = array(
        'titulo' => $tit['titulo'] !== '' ? $tit['titulo'] : $event['name'],
        'etiqueta' => $tit['etiqueta'],
        'lema' => '', 'cartel' => '', 'cuerpo' => '', 'fechas' => '', 'lugar' => $val('ajmcm_lugar_c'),
        'direccion' => $val('ajmcm_direccion_c'), 'horario' => $val('timetable'), 'precio' => '', 'mapa' => '', 'plazo' => '',
    );
    $model = (is_object($nvl) && function_exists('sticpa_event_view_model')) ? sticpa_event_view_model($nvl) : null;
    if ($model) {
        $v['fechas'] = function_exists('sticpa_record_date_line') ? sticpa_record_date_line($model['start_ts'], $model['end_ts']) : '';
        $v['precio'] = isset($model['optional']['price']['text']) ? (string) $model['optional']['price']['text'] : '';
        $v['mapa'] = (string) ($model['mapa_url'] ?? '');
        // El plazo, solo si aún no ha pasado: un «hasta el 18» el día 20 confunde más que ayuda.
        $hasta = substr($val(function_exists('sticpa_event_registration_fields') ? sticpa_event_registration_fields()[1] : ''), 0, 10);
        if ($hasta !== '' && $hasta >= sticpa_ext_madrid_now()[0] && ($ts = strtotime($hasta))) {
            $v['plazo'] = date_i18n('j \d\e F', $ts);
        }
    }
    if (function_exists('mcm_cuerpo_bloques')) {
        $bloques = mcm_cuerpo_bloques($val(mcm_cuerpo_campo()));
        $cartel = mcm_cuerpo_url(mcm_cuerpo_normalizar($val('web_cartel_c')), false);
        if ($cartel === '') {
            $cartel = mcm_cuerpo_sacar_cartel($bloques);
        } else {
            mcm_cuerpo_sacar_cartel($bloques, $cartel);
        }
        $v['cartel'] = $cartel;
        $v['lema'] = mcm_cuerpo_una_linea(mcm_cuerpo_normalizar($val('web_lema_c')));
        $v['cuerpo'] = trim(mcm_cuerpo_html($bloques));
    }
    if ($v['cuerpo'] === '' && $val('description') !== '') {
        $v['cuerpo'] = wpautop(esc_html($val('description')));
    }
    return $v;
}

/**
 * Fichas del CRM con ese documento o con ese nombre, apellidos y nacimiento (y sin otro documento), las del
 * documento primero. `null` = el CRM no ha contestado bien, y entonces no se crea nada: el 20/12/2026 las
 * dos condiciones iban en una sola consulta con `first_name` sin tabla, el CRM la rechazaba y se tomó por
 * «no existe», así que a alguien de dentro se le hizo una ficha de fuera con su DNI.
 */
function sticpa_ext_find($objSCP, $doc, $first = '', $last = '', $birth = '')
{
    $queries = array();
    if ($doc !== '') {
        // Tal cual getContactByDocument() (el acceso por DNI), que sabemos que funciona.
        $queries['doc'] = "(stic_identification_number_c = '" . sticpa_ext_q($doc) . "')";
    }
    if ($first !== '' && $last !== '' && $birth !== '') {
        // Con la tabla delante, como searchContacts(): sin ella la columna es ambigua.
        $queries['name'] = "(contacts.first_name = '" . sticpa_ext_q($first) . "' AND contacts.last_name = '" . sticpa_ext_q($last)
            . "' AND contacts.birthdate = '" . sticpa_ext_q($birth) . "')";
    }
    $out = array();
    foreach ($queries as $by => $query) {
        $r = $objSCP->call('get_entry_list', array(
            'session' => $objSCP->session_id,
            'module_name' => 'Contacts',
            'query' => $query,
            'order_by' => '',
            'offset' => 0,
            // Un campo custom en select_fields: así SuiteCRM hace el JOIN con contacts_cstm (ver getContactByDocument).
            'select_fields' => array('id', 'first_name', 'last_name', 'stic_relationship_type_c', 'stic_identification_number_c'),
            'max_results' => 5,
            'deleted' => 0,
        ), $objSCP->url);
        if (!is_object($r) || !isset($r->entry_list) || !is_array($r->entry_list)) {
            return null;
        }
        foreach ($r->entry_list as $e) {
            $id = sticpa_ext_nvl($e, 'id');
            $hisDoc = sticpa_dni_normalize(sticpa_ext_nvl($e, 'stic_identification_number_c'));
            // Mismo nombre y nacimiento pero otro documento: es otra persona.
            if ($id === '' || isset($out[$id]) || ($by === 'name' && $doc !== '' && $hisDoc !== '' && $hisDoc !== $doc)) {
                continue;
            }
            $out[$id] = array('id' => $id, 'external' => sticpa_ext_is_external(sticpa_ext_nvl($e, 'stic_relationship_type_c')));
        }
    }
    return array_values($out);
}

/** ¿Ya tiene una inscripción viva en ese evento? */
function sticpa_ext_registered($objSCP, $contactId, $eventId)
{
    return (bool) sticpa_ext_registrations($objSCP, $contactId, $eventId, 1);
}

/** Las inscripciones de una persona en un evento (ids), como mucho `$max`. */
function sticpa_ext_registrations($objSCP, $contactId, $eventId, $max = 5)
{
    $suyas = array();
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
            $suyas[] = $regId;
            if (count($suyas) >= $max) {
                break;
            }
        }
    }
    return $suyas;
}

/** Hora de Madrid: `[YYYY-MM-DD, HH:MM:SS]`. */
function sticpa_ext_madrid_now()
{
    $d = new DateTime('now', new DateTimeZone('Europe/Madrid'));
    return array($d->format('Y-m-d'), $d->format('H:i:s'));
}

/**
 * Apunta a la persona. Devuelve `['ok' => true, 'inside' => bool]` o `['ok' => false, 'code' => …]`:
 * `registered` (ya apuntada), `crm` (algo falló). Quien ya está en Comunica (por su documento, o
 * por nombre, apellidos y nacimiento) se apunta con SU ficha, sin tocarla (propietario, 20/12/2026:
 * antes se le mandaba a su área privada).
 */
function sticpa_ext_register($objSCP, array $event, array $data, $today, $time)
{
    $p = $data['person'];
    $t = $data['tutor'];
    $owner = $event['owner'];
    // La ficha nueva (y su tutor y su relación) va al MCM que ha elegido; la inscripción, a quien organiza.
    list($deleg, $origin) = sticpa_ext_mcm_owner(isset($data['mcm']) ? (string) $data['mcm'] : '', $owner);
    // En un festival abierto a todos, quien viene «de otro sitio» cuelga de quien organiza y no de ECE.
    if (!empty($data['fuera_a_quien_organiza']) && ($data['mcm'] ?? '') === 'otros') {
        $deleg = $owner;
    }

    // 1) ¿Ya está? Si el CRM no contesta bien, no se crea nada.
    $found = sticpa_ext_find($objSCP, $p['doc'], $p['firstName'], $p['lastName'], $p['birthdate']);
    if ($found === null) {
        return array('ok' => false, 'code' => 'crm');
    }
    $inside = false;
    foreach ($found as $m) {
        if (!$m['external']) {
            $inside = $m['id'];
            break;
        }
    }
    $personId = $inside !== false ? $inside : (isset($found[0]) ? $found[0]['id'] : '');
    if ($personId !== '' && sticpa_ext_registered($objSCP, $personId, $event['id'])) {
        return array('ok' => false, 'code' => 'registered');
    }
    // El tutor de alguien de dentro ya está en su familia: no se busca ni se crea.
    $tutorId = '';
    if ($t && $inside === false) {
        $known = sticpa_ext_find($objSCP, $t['doc']);
        if ($known === null) {
            return array('ok' => false, 'code' => 'crm');
        }
        $tutorId = isset($known[0]) ? $known[0]['id'] : '';
    }
    $fullName = $p['firstName'] . ' ' . $p['lastName'];
    // ¿Se le crea la ficha ahora? Entonces lo que hay en ella es lo que acaba de escribir.
    $nueva = $personId === '';
    // El formulario completo (inc/stic-formulario-evento.php): null en el corto.
    $full = isset($data['completo']) ? $data['completo'] : null;
    $distinto = array();
    if ($full && $personId !== '') {
        $ficha = sticpa_fev_ficha($objSCP, $personId, array_values(array_unique(array_merge(array_keys($full['contacto']), array_keys($full['sin_salud'])))));
        $huecos = $inside === false && $ficha !== null ? sticpa_fev_huecos($full, $ficha) : array();
        if (!empty($huecos)) {
            $objSCP->set_entry('Contacts', array('id' => $personId) + $huecos);
        }
        $distinto = sticpa_fev_diferencias($full, $ficha === null ? null : array_merge($ficha, $huecos));
    }
    if ($personId === '') {
        $row = array(
            'first_name' => $p['firstName'],
            'last_name' => $p['lastName'],
            'birthdate' => $p['birthdate'],
            'stic_relationship_type_c' => '^' . STICPA_EXT_ROLE . '^',
            'assigned_user_id' => $deleg,
            'description' => sticpa_ext_note($event['name'], $event['start'], $today),
        );
        if ($origin !== '') {
            $row['ajmcm_procendencia_c'] = $origin;
        }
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
        if ($full) {
            $row = $full['contacto'] + $row;
        }
        $personId = (string) $objSCP->set_entry('Contacts', $row);
        if ($personId === '') {
            return array('ok' => false, 'code' => 'crm');
        }
    }

    // 2) El tutor: el que ya exista con ese documento (de dentro o de fuera, no se toca) o uno nuevo.
    if ($t && $inside === false) {
        if ($tutorId === '') {
            $row = array(
                'first_name' => $t['firstName'],
                'last_name' => $t['lastName'],
                'stic_identification_number_c' => $t['doc'],
                'stic_identification_type_c' => sticpa_ext_doc_type($t['doc']),
                'stic_relationship_type_c' => '^' . STICPA_EXT_ROLE . '^',
                'assigned_user_id' => $deleg,
                'description' => sticpa_ext_note($event['name'], $event['start'], $today, $fullName),
            );
            if ($origin !== '') {
                $row['ajmcm_procendencia_c'] = $origin;
            }
            if ($t['email'] !== '') {
                $row['email1'] = $t['email'];
            }
            if ($t['phone'] !== '') {
                $row['phone_mobile'] = $t['phone'];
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
                'assigned_user_id' => $deleg,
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
            'ajmcm_tutor1_dni_c' => $t['doc'],
        );
        // La inscripción solo guarda 10 y 48 caracteres; entero está en la ficha del tutor.
        $phone = sticpa_fev_telefono_corto($t['phone']);
        if ($phone !== '') {
            $reg['ajmcm_tutor1_phone_c'] = $phone;
        } elseif ($full && $t['phone'] !== '') {
            $data['completo']['avisos'][] = 'Teléfono de contacto: ' . $t['phone'];
        }
        if ($t['email'] !== '' && strlen($t['email']) <= 48) {
            $reg['ajmcm_tutor1_email_c'] = $t['email'];
        } elseif ($full && $t['email'] !== '') {
            $data['completo']['avisos'][] = 'Correo de contacto: ' . $t['email'];
        }
    }
    if ($full) {
        $reg += $full['inscripcion'];
        $reg['description'] = sticpa_fev_descripcion($data, $distinto, $today);
    }
    $regId = (string) $objSCP->set_entry('stic_Registrations', $reg);
    if ($regId === '') {
        // Un timeout no es un fallo: si ya está, vale.
        if (sticpa_ext_registered($objSCP, $personId, $event['id'])) {
            return array('ok' => true, 'inside' => $inside !== false, 'id' => '', 'nueva' => $nueva);
        }
        return array('ok' => false, 'code' => 'crm');
    }
    $objSCP->set_relationship('stic_Registrations', $regId, 'stic_registrations_stic_events', array($event['id']));
    $objSCP->set_relationship('stic_Registrations', $regId, 'stic_registrations_contacts', array($personId));
    // Un pago que falla no tumba la inscripción: quien organiza la ve sin pago en Comunica Tools.
    if ($full && sticpa_fev_pago($objSCP, $regId, $event, $data, $personId, $tutorId) === 'error') {
        error_log('[MCM] Formulario de evento: sin compromiso de pago para la inscripción ' . $regId);
    }
    return array('ok' => true, 'inside' => $inside !== false, 'id' => $regId, 'nueva' => $nueva);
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
    if ($path === STICPA_EXT_OLD_PATH) {
        $q = (string) parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_QUERY);
        wp_safe_redirect(home_url(STICPA_EXT_PATH . '/') . ($q !== '' ? '?' . $q : ''), 301);
        exit;
    }
    if ($path !== STICPA_EXT_PATH) {
        return;
    }
    nocache_headers();
    header('X-Robots-Tag: noindex, nofollow');

    list($today, $time) = sticpa_ext_madrid_now();
    $eventId = isset($_GET['e']) ? preg_replace('/[^0-9a-fA-F\-]/', '', (string) $_GET['e']) : '';
    $objSCP = SugarRestApiCall::getObjSCP();
    $event = $objSCP ? sticpa_ext_event($objSCP, $eventId, $today) : null;
    if (!$event && SugarRestApiCall::$sinRespuesta) {
        sticpa_ext_caido();
    }
    // Con un formulario completo publicado desde Comunica Tools, se piden más cosas.
    $cfg = $event ? sticpa_fev_config($event, $today) : null;
    // El enlace para pagar después (inc/stic-externos-pago.php): vale aunque la inscripción ya esté cerrada.
    if ($event && isset($_GET['pagar']) && !isset($_GET['ok'])) {
        $regId = sticpa_ext_pay_reg($event['id'], (string) wp_unslash($_GET['pagar']));
        $samuel = sticpa_samuel_es($cfg);
        $boton = $samuel ? 's-boton' : 'primary-button full-width';
        $vuelta = isset($_GET['vuelta']) && in_array($_GET['vuelta'], array('ok', 'ko'), true) ? $_GET['vuelta'] : '';
        $ctx = $regId === '' ? null : sticpa_ext_pay_context($objSCP, $event, $regId);
        if (!$ctx && SugarRestApiCall::$sinRespuesta) {
            sticpa_ext_caido($vuelta === 'ok');
        }
        $pagar = $regId === ''
            ? '<p class="helper-text">Este enlace de pago no vale. Ábrelo desde el correo, entero.</p>'
            : sticpa_ext_pay_html($ctx, $event, $regId, $vuelta, $boton, (string) ($_GET['pago'] ?? ''));
        status_header($regId === '' ? 404 : 200);
        header('Content-Type: text/html; charset=utf-8');
        $state = array('values' => array(), 'errors' => array(), 'msg' => '', 'done' => true, 'inside' => false,
            'cfg' => $cfg, 'pagar' => $pagar, 'solo_pago' => true);
        if ($samuel) {
            sticpa_samuel_cabeceras();
            echo sticpa_samuel_page_html($event, sticpa_ext_event_view($event), $state);
        } else {
            echo sticpa_ext_page_html($event, $state);
        }
        exit;
    }
    if ($cfg && !sticpa_fev_en_plazo($event, $today) && !isset($_GET['ok'])) {
        // El Samuel anuncia el día de apertura en vez de decir que no está abierta.
        $campo = sticpa_event_registration_fields()[0];
        $desde = substr(sticpa_ext_nvl((object) array('name_value_list' => $event['nvl']), $campo), 0, 10);
        if (sticpa_samuel_es($cfg) && $desde > $today) {
            sticpa_samuel_cabeceras();
            header('Content-Type: text/html; charset=utf-8');
            echo sticpa_samuel_pronto_html(sticpa_ext_event_view($event), $desde);
            exit;
        }
        $event = $cfg = null;
    }

    $state = array('values' => array(), 'errors' => array(), 'msg' => '', 'done' => isset($_GET['ok']),
        'inside' => isset($_GET['ok']) && $_GET['ok'] === '2', 'menor' => isset($_GET['menor']), 'cfg' => $cfg);
    // El mismo formulario con el aspecto del festival (inc/stic-formulario-samuel.php).
    $samuel = sticpa_samuel_es($cfg);
    if ($samuel) {
        sticpa_samuel_cabeceras();
        // Un grupo entero puede apuntarse desde la misma wifi.
        add_filter('sticpa_ext_ip_max', function () {
            return 40;
        });
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion']) && in_array($_POST['accion'], array('buscar', 'ver'), true)) {
            sticpa_samuel_responde($objSCP, $event, wp_unslash($_POST));
            exit;
        }
    }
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
            // Quien ya está no ha escrito sus datos: se ponen desde su ficha, sin devolverlos a la página.
            $datos = $in;
            if ($samuel && !empty($in['p_conocido'])) {
                list($datos, $state['conocido']) = sticpa_samuel_completar($objSCP, $in);
            }
            list($data, $errors) = sticpa_ext_parse($datos, $today);
            $data['fuera_a_quien_organiza'] = $samuel;
            // En el Samuel se apunta cada cual: la autorización de un menor la firma después su familia.
            $data['autoriza_despues'] = $samuel && !empty($data['minor']);
            if ($data['autoriza_despues']) {
                unset($errors['authorize']);
            }
            if ($cfg) {
                list($data['completo'], $more) = sticpa_fev_parse($datos, $cfg, $data, $today);
                $errors += $more;
            }
            $state['errors'] = $errors;
            if (empty($errors)) {
                // Solo cuenta lo que llega al CRM: con el formulario completo es normal que falte algo un par de veces.
                sticpa_ext_note_try();
                $res = sticpa_ext_register($objSCP, $event, $data, $today, $time);
                if ($res['ok']) {
                    $q = array('ok' => empty($res['inside']) ? '1' : '2');
                    if (!empty($data['autoriza_despues'])) {
                        $q['menor'] = '1';
                    }
                    $metodo = (string) ($data['completo']['pago']['metodo'] ?? '');
                    if ($cfg && $res['id'] !== '' && ($metodo === 'card' || $metodo === 'transfer_received')) {
                        $q['pago'] = $metodo === 'card' ? 'tarjeta' : 'transferencia';
                        // El botón, solo si los datos de quien paga se acaban de escribir; si salen de una ficha, van a su correo.
                        if ($metodo === 'card' && (!empty($res['nueva']) || !empty($data['tutor']))) {
                            $q['pagar'] = sticpa_ext_pay_token($event['id'], $res['id']);
                        }
                        if (($metodo === 'card' || $samuel)
                            && sticpa_ext_pay_mail($objSCP, $event, $res['id'], array('metodo' => $metodo, 'menor' => !empty($data['autoriza_despues'])) + $cfg, $samuel)) {
                            $q['correo'] = '1';
                        }
                    }
                    wp_safe_redirect(add_query_arg($q, sticpa_ext_url($event['id'])));
                    exit;
                }
                $msgs = array(
                    'registered' => 'Ya estaba apuntado/a a este evento. No hace falta hacer nada más.',
                    'crm' => 'No se ha podido guardar ahora mismo. Prueba otra vez en un rato o avisa a quien organiza.',
                );
                $state['msg'] = $msgs[$res['code']];
            }
        }
    }

    if ($event && $state['done'] && $cfg) {
        $state['pagar'] = sticpa_ext_pay_done_html($objSCP, $event, $cfg, wp_unslash($_GET), $samuel ? 's-boton' : 'primary-button full-width');
    }
    status_header($event ? 200 : 404);
    header('Content-Type: text/html; charset=utf-8');
    echo $samuel ? sticpa_samuel_page_html($event, sticpa_ext_event_view($event), $state) : sticpa_ext_page_html($event, $state);
    exit;
}

/** El CRM no contesta: se dice eso, con un 503, y no que la inscripción está cerrada. */
function sticpa_ext_caido($pagado = false)
{
    status_header(503);
    header('Retry-After: 120');
    header('Content-Type: text/html; charset=utf-8');
    echo sticpa_ext_page_html(null, array('caido' => true, 'pagado' => $pagado));
    exit;
}

/** Iconos de la información del evento: los mismos trazos que la página pública (`actividades.php`). */
function sticpa_ext_icon($name)
{
    $d = array(
        'fecha' => '<rect x="3.5" y="5" width="17" height="15.5" rx="2.5"/><path d="M3.5 10h17M8 3v4M16 3v4"/>',
        'lugar' => '<path d="M12 21s-6.5-5.6-6.5-11a6.5 6.5 0 0 1 13 0c0 5.4-6.5 11-6.5 11z"/><circle cx="12" cy="10" r="2.4"/>',
        'precio' => '<path d="M17 6.5A6.5 6.5 0 1 0 17 17.5M4.5 10.5h8M4.5 13.5h8"/>',
        'hora' => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
        'flecha' => '<path d="M7 17 17 7M9 7h8v8"/>',
        'check' => '<path d="M5 12.5l4.2 4.2L19 7"/>',
    );
    return '<svg class="evento-icono" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor"'
        . ' stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . ($d[$name] ?? '') . '</svg>';
}

/** ¿Se pregunta el sexo? No por ahora (propietario, 20/12/2026); el campo sigue en el código por si vuelve. */
function sticpa_ext_ask_gender()
{
    return (bool) apply_filters('sticpa_ext_ask_gender', false);
}

/**
 * LA PÁGINA. Se viste con el CSS de los formularios públicos
 * (`/crm_comunica_estilos.css`, repo comunicaFormularios, que ya se sirve en la
 * raíz del sitio): la ficha del evento con el lenguaje de `actividades.php`
 * (`.mcm-evento`) y el formulario con el de las altas (`.crm-profile-app`). En
 * escritorio, el evento a la izquierda y el formulario a la derecha; en el
 * móvil, el evento entero primero y el formulario después, con un botón fijo
 * abajo que lleva a él. Lo propio de esta página va en el `<style>` de abajo,
 * acotado a `.mcm-ext` y solo con tokens.
 */
function sticpa_ext_page_html($event, array $state)
{
    $view = $event ? sticpa_ext_event_view($event) : null;
    $css = home_url('/crm_comunica_estilos.css') . '?ver=' . rawurlencode(defined('STICPA_VERSION') ? (string) STICPA_VERSION : '20261220');
    $title = $view ? 'Inscripción · ' . $view['titulo'] : (!empty($state['caido']) ? 'Prueba en unos minutos' : 'Inscripción cerrada');

    $head = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
        . '<meta name="color-scheme" content="light"><meta name="robots" content="noindex,nofollow">'
        . '<title>' . esc_html($title) . '</title>';
    // La previsualización al mandar el enlace por WhatsApp (que no ejecuta JavaScript).
    if ($view) {
        $resumen = implode(' · ', array_filter(array('Inscripción abierta', $view['fechas'], $view['lugar'])));
        $head .= '<meta property="og:type" content="website"><meta property="og:title" content="' . esc_attr($view['titulo']) . '">'
            . '<meta property="og:description" content="' . esc_attr($resumen) . '"><meta name="description" content="' . esc_attr($resumen) . '">';
        $img = $view['cartel'];
        if ($img !== '' && $img[0] === '/') {
            $img = home_url($img);
        }
        if (preg_match('#^https://#i', $img)) {
            $head .= '<meta property="og:image" content="' . esc_url($img) . '">';
        }
    }
    $head .= '<link rel="stylesheet" href="' . esc_url($css) . '"><style>' . sticpa_ext_page_css() . sticpa_fev_css() . '</style></head>'
        . '<body class="mcm-evento-body"><div class="mcm-evento mcm-ext">';
    $foot = '</div></body></html>';

    if (!$view && !empty($state['caido'])) {
        return $head . '<div class="evento-vacio"><span class="evento-capsula"><span class="evento-capsula__punto"></span>Comunica</span>'
            . '<h1>Ahora mismo no podemos consultarlo</h1>'
            . '<p>Es un problema nuestro, no de tu enlace. Prueba otra vez en unos minutos.</p>'
            . (!empty($state['pagado']) ? '<p>Si acabas de pagar, no vuelvas a hacerlo: lo verás aquí cuando se arregle.</p>' : '')
            . '</div>' . $foot;
    }
    if (!$view) {
        return $head . '<div class="evento-vacio"><span class="evento-capsula"><span class="evento-capsula__punto"></span>Comunica</span>'
            . '<h1>Esta inscripción no está abierta</h1>'
            . '<p>El enlace no es de una actividad abierta a inscripciones, o el plazo no está abierto. Pregunta a quien te lo ha mandado.</p></div>'
            . $foot;
    }

    // Pagar con el DNI: solo la caja de los pagos. Quien llega ya sabe de qué actividad es.
    if (!empty($state['solo_caja'])) {
        return $head . '<div class="ext-grid ext-grid--caja"><div class="ext-form-col">' . sticpa_ext_form_html($event, $view, $state) . '</div></div>' . $foot;
    }

    // Hecho: el aviso va lo primero también en el móvil (si no, quedaba debajo de toda la información).
    return $head . '<div class="ext-grid' . ($state['done'] ? ' ext-grid--hecho' : '') . '">' . sticpa_ext_info_html($view)
        . '<div class="ext-form-col" id="apuntarse">' . sticpa_ext_form_html($event, $view, $state) . '</div></div>'
        . ($state['done'] ? '' : '<div class="evento-cta ext-cta" id="ext-cta"><a class="evento-boton evento-boton--grande" href="#apuntarse">Apuntarme</a>'
            . ($view['plazo'] !== '' ? '<span class="evento-cta__plazo">Plazo hasta el ' . esc_html($view['plazo']) . '</span>' : '') . '</div>')
        . $foot;
}

/** La columna del evento: cartel, título, datos de un vistazo, el texto de la web y el recuadro de datos. */
function sticpa_ext_info_html(array $v)
{
    // Con las medidas sabidas, el hueco del cartel sale ya puesto (inc/stic-image-size.php).
    $size = ($v['cartel'] !== '' && function_exists('sticpa_image_size')) ? sticpa_image_size($v['cartel']) : null;
    $h = '<article class="ext-info"><header class="evento-hero' . ($size !== null && $size[0] > $size[1] ? ' evento-hero--ancho' : '') . '">';
    if ($v['cartel'] !== '') {
        $h .= '<div class="evento-hero__marco"><img class="evento-hero__cartel"' . ($size === null ? '' : sticpa_image_size_attrs($size)) . ' src="' . esc_url($v['cartel']) . '"'
            . ' onload="if(this.naturalWidth>this.naturalHeight){this.closest(\'.evento-hero\').classList.add(\'evento-hero--ancho\')}"'
            . ' alt="' . esc_attr('Cartel de ' . $v['titulo']) . '"></div>';
    }
    $h .= '<div class="evento-hero__texto">';
    if ($v['etiqueta'] !== '') {
        $h .= '<p class="evento-etiqueta">' . esc_html($v['etiqueta']) . '</p>';
    }
    $h .= '<h1>' . esc_html($v['titulo']) . '</h1>';
    if ($v['lema'] !== '') {
        $h .= '<p class="evento-lema">' . esc_html($v['lema']) . '</p>';
    }
    $chips = '';
    if ($v['fechas'] !== '') {
        $chips .= '<li>' . sticpa_ext_icon('fecha') . esc_html(ucfirst($v['fechas'])) . '</li>';
    }
    if ($v['lugar'] !== '') {
        $chips .= '<li>' . sticpa_ext_icon('lugar') . esc_html($v['lugar']) . '</li>';
    }
    if ($v['precio'] !== '') {
        $chips .= '<li>' . sticpa_ext_icon('precio') . esc_html($v['precio']) . '</li>';
    }
    if ($chips !== '') {
        $h .= '<ul class="evento-chips">' . $chips . '</ul>';
    }
    $h .= '</div></header>';
    if ($v['cuerpo'] !== '') {
        $h .= '<div class="evento-cuerpo">'
            . (function_exists('sticpa_image_size_in_html') ? sticpa_image_size_in_html($v['cuerpo']) : $v['cuerpo']) . '</div>';
    }

    $dl = '';
    if ($v['fechas'] !== '') {
        $dl .= '<dt>Cuándo</dt><dd>' . esc_html(ucfirst($v['fechas'])) . '</dd>';
    }
    if ($v['horario'] !== '') {
        $dl .= '<dt>Horario</dt><dd>' . esc_html($v['horario']) . '</dd>';
    }
    if ($v['lugar'] !== '' || $v['direccion'] !== '') {
        $dl .= '<dt>Dónde</dt><dd>'
            . ($v['lugar'] !== '' ? '<span class="evento-datos__lugar">' . esc_html($v['lugar']) . '</span>' : '')
            . ($v['direccion'] !== '' && $v['direccion'] !== $v['lugar'] ? '<span class="evento-datos__direccion">' . esc_html($v['direccion']) . '</span>' : '')
            . ($v['mapa'] !== '' ? '<a class="evento-datos__mapa" href="' . esc_url($v['mapa']) . '" target="_blank" rel="noopener noreferrer">'
                . sticpa_ext_icon('lugar') . '<span>Cómo llegar</span>' . sticpa_ext_icon('flecha') . '</a>' : '')
            . '</dd>';
    }
    if ($v['precio'] !== '') {
        $dl .= '<dt>Precio</dt><dd>' . esc_html($v['precio']) . '</dd>';
    }
    if ($v['plazo'] !== '') {
        $dl .= '<dt>Inscripción</dt><dd>Hasta el ' . esc_html($v['plazo']) . '</dd>';
    }
    if ($dl !== '') {
        $h .= '<aside class="evento-datos" aria-label="Los datos de la actividad"><dl>' . $dl . '</dl></aside>';
    }
    return $h . '</article>';
}

/** La columna del formulario (o el «hecho» después de enviar). */
function sticpa_ext_form_html(array $event, array $view, array $state)
{
    $url = sticpa_ext_url($event['id']);
    $cfg = isset($state['cfg']) ? $state['cfg'] : null;
    $h = '<div class="crm-profile-app ext-app"><div class="form-body">';

    if (!empty($state['solo_pago'])) {
        return $h . '<div class="lookup-panel ext-hecho"><div class="lookup-title"' . (empty($state['solo_caja']) ? '>El pago de tu inscripción' : ' role="heading" aria-level="1">Mis pagos') . '</div>'
            . $state['pagar'] . '</div></div></div>';
    }
    if ($state['done']) {
        $pagar = isset($state['pagar']) ? (string) $state['pagar'] : '';
        return $h . '<div class="lookup-panel ext-hecho" role="status">'
            . '<span class="ext-hecho__icono">' . sticpa_ext_icon('check') . '</span>'
            . '<div class="lookup-title">¡Inscripción hecha!</div>'
            . '<p class="helper-text">' . (empty($state['inside'])
                ? 'Ya tenemos tus datos para <b>' . esc_html($view['titulo']) . '</b>.'
                : 'Ya estabas en Comunica: te hemos apuntado a <b>' . esc_html($view['titulo']) . '</b> con tu ficha de siempre.')
            . ($cfg && $cfg['textos']['final'] !== '' ? '</p><p class="helper-text ext-intro">' . esc_html($cfg['textos']['final']) : '') . '</p>'
            // Con algo que pagar, manda el pago y apuntar a otra persona queda en un enlace.
            . ($pagar !== ''
                ? $pagar . '<p class="helper-text"><a href="' . esc_url($url) . '">Apuntar a otra persona</a></p>'
                : '<p class="helper-text">Si quieres apuntar a alguien más, rellena otra vez el formulario.</p>'
                    . '<a class="primary-button full-width" href="' . esc_url($url) . '">Apuntar a otra persona</a>')
            . '</div></div></div>';
    }

    $vals = $state['values'];
    $sent = !empty($vals);
    $errs = $state['errors'];
    $v = function ($k) use ($vals) {
        return esc_attr(isset($vals[$k]) ? (string) $vals[$k] : '');
    };
    $bad = function ($k) use ($errs) {
        return isset($errs[$k]) ? ' is-invalid" aria-invalid="true" aria-describedby="err-' . $k : '';
    };
    $err = function ($k) use ($errs) {
        return isset($errs[$k]) ? '<p class="ext-err" id="err-' . $k . '">' . esc_html($errs[$k]) . '</p>' : '';
    };
    $opt = '<span class="optional-tag">opcional</span>';
    $req = '<span class="required" aria-hidden="true">*</span>';
    $field = function ($type, $k, $label, $attrs = '', $span = false, $after = '') use ($v, $bad, $err) {
        return '<div class="field' . ($span ? ' span-2' : '') . '"><label for="' . $k . '">' . $label . '</label>'
            . '<input type="' . $type . '" id="' . $k . '" name="' . $k . '" value="' . $v($k) . '" class="' . trim($bad($k)) . '" ' . $attrs . '>'
            . $after . $err($k) . '</div>';
    };
    $toggle = function ($k, $text) use ($vals, $sent, $err) {
        // Marcadas de partida (propietario, 20/12/2026); si se ha enviado, como se dejaron.
        $on = $sent ? !empty($vals[$k]) : true;
        return '<label class="checkbox-field ext-consent" for="' . $k . '"><input type="checkbox" id="' . $k . '" name="' . $k . '" value="1"' . ($on ? ' checked' : '') . '>'
            . '<span>' . $text . '</span></label>' . $err($k);
    };

    $h .= '<div class="lookup-panel ext-head"><div class="lookup-title">Apúntate</div>'
        . ($cfg && $cfg['textos']['intro'] !== '' ? '<p class="helper-text ext-intro">' . esc_html($cfg['textos']['intro']) . '</p>' : '')
        . '<p class="helper-text">' . ($cfg ? 'Unos cinco minutos.' : 'Te lleva un par de minutos.') . ' Lo marcado con <span class="required">*</span> es obligatorio.</p>'
        . ($cfg ? '<p class="ext-dentro"><span>¿Ya vienes a los grupos? <a href="' . esc_url((string) apply_filters('sticpa_ext_area_url', home_url('/area-privada/'))) . '">Apúntate desde tu área privada</a>, sin escribir todo esto.</span></p>' : '')
        . '</div>';
    if ($state['msg'] !== '') {
        $h .= '<div class="status-alert" role="alert">' . wp_kses($state['msg'], array('a' => array('href' => array()))) . '</div>';
    } elseif (!empty($errs)) {
        $h .= '<div class="status-alert" role="alert"><strong>Falta algo.</strong> Revisa lo que está en rojo.</div>';
    }

    // Las piezas para los bloques del formulario completo; en el corto, nada.
    $ui = array('vals' => $vals, 'req' => $req, 'opt' => $opt, 'err' => $err, 'bad' => $bad, 'field' => $field,
        'mal' => function ($k) use ($errs) { return isset($errs[$k]); });
    $mas = function ($bloque) use ($cfg, $ui) {
        return $cfg ? sticpa_fev_html($bloque, $cfg, $ui) : '';
    };
    $docLevel = $cfg ? sticpa_fev_nivel($cfg, 'doc') : '';
    // Su teléfono y su correo, según el formulario; `data-adulto` = solo se enseñan (y se piden) a mayores de edad.
    $propio = function ($k) use ($cfg, $opt, $req) {
        if (!$cfg) {
            return array(' ' . $opt, '');
        }
        $n = sticpa_fev_nivel($cfg, $k);
        // El que se queda solo en su fila la ocupa entera.
        return array($n === 'opcional' ? ' <span data-menor>' . $opt . '</span><span class="required" data-adulto aria-hidden="true">*</span>' : $req, ($n === 'no' ? ' data-adulto' : '') . ((sticpa_fev_nivel($cfg, 'movil') === 'no') !== (sticpa_fev_nivel($cfg, 'correo') === 'no') ? ' data-solo' : ''));
    };

    $h .= '<form id="ext-form" method="post" action="' . esc_url($url) . '" novalidate>'
        . '<input type="hidden" name="_n" value="' . esc_attr(wp_create_nonce('sticpa_ext_' . $event['id'])) . '">'
        . '<div class="ext-hp" aria-hidden="true"><label for="web">No rellenar</label><input type="text" id="web" name="web" tabindex="-1" autocomplete="off"></div>';

    // 1 · Quién viene
    $bdBad = isset($errs['p_birth']) ? ' is-invalid' : '';
    $h .= '<section class="section" aria-labelledby="ext-s1"><div class="section-header" id="ext-s1"><span class="section-number">1</span> Quién viene</div>'
        . '<div class="section-body"><div class="form-grid">'
        . $field('text', 'p_first', 'Nombre' . $req, 'autocomplete="given-name" autocapitalize="words" enterkeyhint="next" required')
        . $field('text', 'p_last', 'Apellidos' . $req, 'autocomplete="family-name" autocapitalize="words" enterkeyhint="next" required')
        . '<div class="field"><label for="p_bd">Fecha de nacimiento' . $req . '</label><div class="birthdate-grid">'
        . '<input type="text" id="p_bd" name="p_bd" value="' . $v('p_bd') . '" class="' . trim($bdBad) . '" inputmode="numeric" pattern="[0-9]*" maxlength="2" placeholder="DD" aria-label="Día de nacimiento" autocomplete="bday-day" enterkeyhint="next">'
        . '<input type="text" id="p_bm" name="p_bm" value="' . $v('p_bm') . '" class="' . trim($bdBad) . '" inputmode="numeric" pattern="[0-9]*" maxlength="2" placeholder="MM" aria-label="Mes de nacimiento" autocomplete="bday-month" enterkeyhint="next">'
        . '<input type="text" id="p_by" name="p_by" value="' . $v('p_by') . '" class="' . trim($bdBad) . '" inputmode="numeric" pattern="[0-9]*" maxlength="4" placeholder="AAAA" aria-label="Año de nacimiento" autocomplete="bday-year" enterkeyhint="next">'
        . '</div>' . $err('p_birth') . '</div>'
        . $field('text', 'p_doc', 'DNI, NIE o pasaporte<span class="required" id="p_doc_req" aria-hidden="true">*</span>',
            'autocapitalize="characters" autocomplete="off" spellcheck="false" enterkeyhint="next"', false,
            '<p class="helper-text" id="p_doc_hint">Obligatorio desde los 14 años.</p>'
            . ($docLevel === 'obligatoria' ? '<label class="checkbox-field ext-consent ext-sin-doc" for="x_sin_doc" id="ext-sin-doc"><input type="checkbox" id="x_sin_doc" name="x_sin_doc" value="1"'
                . (!empty($vals['x_sin_doc']) ? ' checked' : '') . '><span>Todavía no tiene documento</span></label>' : ''))
        . $mas('quien');
    // ¿Con qué MCM vienes? Por defecto, el de quien organiza; «Otro» queda de ECE (propietario, 20/12/2026).
    // En el Samuel lo organiza alguien que no es un MCM Local: hay que elegir.
    $samuel = sticpa_samuel_es($cfg);
    $mcmCur = isset($vals['p_mcm']) ? (string) $vals['p_mcm'] : ($samuel ? '' : sticpa_ext_mcm_of($event['owner']));
    $mcmOpts = $samuel ? '<option value="">Elige</option>' : '';
    foreach (sticpa_ext_mcms() as $k => $m) {
        $mcmOpts .= '<option value="' . esc_attr($k) . '"' . ($mcmCur === $k ? ' selected' : '') . '>' . esc_html($m[0]) . '</option>';
    }
    $mcmOpts .= '<option value="otros"' . ($mcmCur === 'otros' ? ' selected' : '') . '>' . ($samuel ? 'De otro sitio' : 'Otro') . '</option>';
    $h .= '<div class="field span-2"><label for="p_mcm">' . ($samuel ? '¿De qué MCM Local vienes?' . $req : '¿Con qué MCM vienes?') . '</label><select id="p_mcm" name="p_mcm">' . $mcmOpts . '</select></div>';
    if (!$cfg && sticpa_ext_ask_gender()) {
        $cur = isset($vals['p_gender']) ? (string) $vals['p_gender'] : '';
        $o = '<option value="">Elige</option>';
        foreach (array('female' => 'Chica / mujer', 'male' => 'Chico / hombre', 'other' => 'Otro') as $k => $t) {
            $o .= '<option value="' . $k . '"' . ($cur === $k ? ' selected' : '') . '>' . $t . '</option>';
        }
        $h .= '<div class="field"><label for="p_gender">Sexo ' . $opt . '</label><select id="p_gender" name="p_gender">' . $o . '</select></div>';
    }
    list($telTag, $telQuien) = $propio('movil');
    list($mailTag, $mailQuien) = $propio('correo');
    $h .= str_replace('<div class="field">', '<div class="field"' . $telQuien . '>', $field('tel', 'p_phone', ($samuel ? 'Tu móvil' : ($cfg ? 'Su teléfono' : 'Teléfono')) . $telTag, 'autocomplete="tel" inputmode="tel" enterkeyhint="next"'))
        . str_replace('<div class="field">', '<div class="field"' . $mailQuien . '>', $field('email', 'p_email', ($samuel ? 'Tu correo' : ($cfg ? 'Su correo' : 'Correo')) . $mailTag, 'autocomplete="email" inputmode="email" autocapitalize="none" spellcheck="false" enterkeyhint="next"'))
        . '</div></div></section>'
        . $mas('antes_tutor');

    // 2 · El tutor (solo si es menor: lo esconde el script mientras no lo sea)
    $rel = isset($vals['t_rel']) ? (string) $vals['t_rel'] : '';
    $cards = '';
    foreach (array('mother' => 'Madre', 'father' => 'Padre', 'legal' => 'Tutor/a legal') as $k => $t) {
        $cards .= '<label class="option-card"><input type="radio" name="t_rel" value="' . $k . '"' . ($rel === $k ? ' checked' : '') . '>'
            . '<span class="option-title">' . $t . '</span></label>';
    }
    $h .= '<section class="section" id="ext-tutor" aria-labelledby="ext-s2"><div class="section-header" id="ext-s2"><span class="section-number">2</span> Su madre, padre o tutor/a</div>'
        . '<div class="section-body"><p class="helper-text ext-solo-sin-js">Solo si es menor de edad.</p>'
        . ($samuel ? '<p class="helper-text">Eres menor: dinos quién es tu madre, tu padre o quien tenga tu tutela. La autorización, también la de las fotos, la firmará tu familia.</p>' : '')
        . '<div class="form-grid">'
        . '<div class="field span-2"><span class="ext-label" id="t_rel_l">' . ($samuel ? '¿Quién es?' : 'Es su…') . $req . '</span>'
        . '<div class="option-grid ext-rel' . (isset($errs['t_rel']) ? ' is-invalid' : '') . '" role="radiogroup" aria-labelledby="t_rel_l">' . $cards . '</div>' . $err('t_rel') . '</div>'
        . $field('text', 't_first', 'Nombre' . $req, 'autocomplete="off" autocapitalize="words" enterkeyhint="next"')
        . $field('text', 't_last', 'Apellidos' . $req, 'autocomplete="off" autocapitalize="words" enterkeyhint="next"')
        . $field('text', 't_doc', 'DNI, NIE o pasaporte' . $req, 'autocapitalize="characters" autocomplete="off" spellcheck="false" enterkeyhint="next"', true)
        . $field('tel', 't_phone', 'Teléfono' . ($cfg ? $req : ' ' . $opt), 'autocomplete="tel" inputmode="tel" enterkeyhint="next"')
        . $field('email', 't_email', 'Correo' . ($cfg ? $req : ' ' . $opt), 'autocomplete="email" inputmode="email" autocapitalize="none" spellcheck="false" enterkeyhint="next"')
        . '</div>'
        . $mas('tutor2')
        . ($samuel ? '' : $toggle('authorize', 'Soy su madre, padre o tutor/a legal y le <b>autorizo</b> a participar en esta actividad.'))
        . '</div></section>'
        . $mas('despues_tutor');

    // 3 · Para terminar
    $h .= '<section class="section" aria-labelledby="ext-s3"><div class="section-header" id="ext-s3"><span class="section-number" id="ext-n3">3</span> Para terminar</div>'
        . '<div class="section-body"><div class="field"><label for="note">' . ($cfg ? '¿Algo más que debamos saber? ' : '¿Algo que debamos saber? ') . $opt . '</label>'
        . '<textarea id="note" name="note" rows="3" maxlength="300" placeholder="Cualquier cosa que quieras contarnos">' . esc_textarea(isset($vals['note']) ? (string) $vals['note'] : '') . '</textarea></div>'
        . $toggle('privacy', 'Acepto que el Movimiento Consolación para el Mundo guarde estos datos para organizar la actividad. <a href="'
            . esc_url(home_url('/legal-rgpd')) . '" target="_blank" rel="noopener">Ver protección de datos</a>')
        . '</div></section>'
        . '<div class="actions"><button type="submit" class="primary-button full-width has-spinner" id="ext-send">'
        . '<span class="button-text">Enviar la inscripción</span><span class="button-spinner" aria-hidden="true"></span></button></div>'
        . '</form></div></div>'
        . '<script>' . sticpa_ext_page_js() . '</script>';
    return $h;
}

/** Lo propio de esta página, encima del CSS de los formularios. Solo tokens. */
function sticpa_ext_page_css()
{
    return <<<'CSS'
.mcm-ext{max-width:1180px;padding-bottom:128px}
.mcm-ext .ext-grid{display:grid;gap:36px}
.mcm-ext article{display:block}
.mcm-ext .evento-hero{margin-bottom:24px}
.mcm-ext .evento-cuerpo{max-width:none}
.mcm-ext .evento-hero{--cartel-max:40vh}
@media (min-width:700px){.mcm-ext .evento-hero{--cartel-max:420px}}
.mcm-ext .evento-hero:not(.evento-hero--ancho) .evento-hero__cartel[width]{width:min(var(--img-w)*1px,var(--cartel-max)*var(--img-w)/var(--img-h))}
.mcm-ext .evento-imagen img[width]{width:min(var(--img-w)*1px,70vh*var(--img-w)/var(--img-h))}
.mcm-ext .evento-datos{position:static;max-width:none;margin:28px 0 0}
.mcm-ext .ext-app{max-width:none;margin:0;padding:0}
.mcm-ext .ext-head{gap:6px}
.mcm-ext .ext-head .helper-text{margin:0}
.mcm-ext .ext-hp{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}
.mcm-ext .ext-label{font-size:.9rem;font-weight:600;line-height:1.4;color:var(--mcm-label)}
.mcm-ext .ext-err{margin:0;font-size:.82rem;font-weight:600;line-height:1.4;color:var(--mcm-danger)}
.mcm-ext .optional-tag{display:inline-flex;align-items:center;margin-left:6px;padding:2px 9px;border-radius:var(--radius-full);background:var(--mcm-surface-alt);color:var(--mcm-helper);font-size:.7rem;font-weight:700;letter-spacing:.02em;text-transform:none;line-height:1.5;vertical-align:1px}
.mcm-ext #p_doc_hint{margin:0}
.mcm-ext .birthdate-grid,.mcm-ext .birthdate-grid input:last-child{grid-template-columns:minmax(0,1fr) minmax(0,1fr) minmax(0,1.5fr);grid-column:auto}
.mcm-ext .birthdate-grid input:not([type="checkbox"]):not([type="radio"]):not([type="range"]):not([type="file"]){padding-left:4px;padding-right:4px}
.mcm-ext .ext-rel{grid-template-columns:repeat(3,minmax(0,1fr));gap:8px}
.mcm-ext .ext-rel .option-card{align-items:center;justify-content:center;min-height:52px;padding:10px 6px;text-align:center}
.mcm-ext .ext-rel .option-title{padding-right:0;font-size:.92rem;line-height:1.25}
.mcm-ext .ext-rel .option-card:has(input:checked)::after{display:none}
.mcm-ext .ext-rel .option-card:has(input:focus-visible){box-shadow:0 0 0 4px var(--form-ring)}
.mcm-ext .ext-rel.is-invalid .option-card{border-color:var(--mcm-danger)}
.mcm-ext .ext-consent{align-items:flex-start;line-height:1.45;font-weight:500}
.mcm-ext .ext-consent input[type="checkbox"]{margin-top:1px}
.mcm-ext .ext-consent a{color:var(--form-accent);font-weight:700}
.mcm-ext .ext-hecho{align-items:flex-start;gap:12px}
.mcm-ext .ext-hecho__icono{display:inline-grid;place-items:center;width:48px;height:48px;border-radius:var(--radius-full);background:var(--mcm-success-bg);color:var(--mcm-success)}
.mcm-ext .ext-hecho__icono .evento-icono{width:26px;height:26px;color:currentColor}
.mcm-ext .ext-hecho .helper-text{margin:0;font-size:.95rem}
.mcm-ext .ext-hecho .primary-button{margin-top:8px}
.mcm-ext .ext-hecho .ext-pagar{width:100%}
.mcm-ext .ext-pagar .primary-button{width:100%}
.mcm-ext .ext-pagos__quien{display:grid;gap:2px;margin:0;font-size:1.05rem;color:var(--mcm-heading)}
.mcm-ext .ext-pagos__quien span{font-size:.88rem;color:var(--mcm-helper)}
.mcm-ext .ext-pagos__resumen{margin:4px 0 0;font-size:1.05rem;line-height:1.4;color:var(--mcm-label)}
.mcm-ext .ext-pagos{width:100%;margin:0;padding:0;list-style:none}
.mcm-ext .ext-pagos__fila{display:grid;grid-template-columns:22px minmax(0,1fr) auto;gap:10px;align-items:center;min-height:48px;margin:0;border-top:1px solid var(--mcm-card-border);color:var(--mcm-label)}
.mcm-ext .ext-pagos__fila b{font-variant-numeric:tabular-nums}
.mcm-ext .ext-pagos__punto{display:grid;place-items:center;width:20px;height:20px;border:2px solid var(--mcm-card-border);border-radius:var(--radius-full)}
.mcm-ext .ext-pagos__punto .evento-icono{width:14px;height:14px}
.mcm-ext .ext-pagos__fila.is-pagado{color:var(--mcm-helper)}
.mcm-ext .ext-pagos__fila.is-pagado .ext-pagos__punto{border-color:transparent;background:var(--mcm-success-bg);color:var(--mcm-success)}
.mcm-ext .ext-pagos__fila.is-toca{color:var(--mcm-heading);font-weight:700}
.mcm-ext .ext-pagos__fila.is-toca .ext-pagos__punto{border-color:var(--form-accent)}
.mcm-ext .ext-total{display:grid;gap:2px;width:100%;padding:16px 18px;border-radius:var(--radius-md,16px);background:var(--mcm-surface-alt);color:var(--mcm-label);font-size:.95rem;line-height:1.4}
.mcm-ext .ext-total b{font-size:2rem;line-height:1.15;color:var(--mcm-heading);font-variant-numeric:tabular-nums}
.mcm-ext .ext-total p{margin:6px 0 0;font-size:.9rem;color:var(--mcm-helper)}
.mcm-ext .ext-pagos--personas .ext-pagos__fila{grid-template-columns:minmax(0,1fr) auto;overflow-wrap:anywhere}
.mcm-ext .ext-pagos--personas .ext-pagos__fila:first-child{border-top:0}
.mcm-ext .ext-pagos__fila small{display:block;font-size:.82rem;color:var(--mcm-helper)}
.mcm-ext .ext-sub{margin:10px 0 0;font-size:1.05rem;font-weight:700;line-height:1.3;color:var(--mcm-heading)}
.mcm-ext .ext-como{width:100%;padding:14px 16px;border:1px solid var(--mcm-card-border);border-radius:var(--radius-md,16px)}
.mcm-ext .ext-como h2{margin:0 0 6px;font-size:.98rem;font-weight:700;line-height:1.3;color:var(--mcm-heading)}
.mcm-ext .ext-como p{margin:0 0 6px;font-size:.9rem;line-height:1.45;color:var(--mcm-helper)}
.mcm-ext .ext-como p:last-child{margin:8px 0 0}
.mcm-ext .ext-como dl{display:grid;gap:8px;margin:0}
.mcm-ext .ext-como dl>div{display:grid;gap:0}
.mcm-ext .ext-como dt{font-size:.82rem;color:var(--mcm-helper)}
.mcm-ext .ext-como dd{display:flex;align-items:center;justify-content:space-between;gap:10px;margin:0;font-weight:600;color:var(--mcm-heading);font-variant-numeric:tabular-nums}
.mcm-ext .ext-copiar{flex:none;min-height:40px;min-width:84px;margin:-8px 0;padding:0 12px;border:1px solid var(--mcm-card-border);border-radius:var(--radius-full);background:transparent;color:var(--form-accent);font:inherit;font-size:.85rem;font-weight:700;cursor:pointer}
.mcm-ext .ext-otra{width:100%}
.mcm-ext .ext-otra summary{min-height:44px;display:flex;align-items:center;color:var(--form-accent);font-weight:700;cursor:pointer}
.mcm-ext .ext-otra .ext-como+.ext-como{margin-top:10px}
.mcm-ext .ext-otra .ext-pagar+.ext-pagar{margin-top:10px}
.mcm-ext .secondary-button .button-spinner{display:none;width:18px;height:18px;border:2px solid var(--mcm-card-border);border-top-color:var(--form-accent);border-radius:var(--radius-full);animation:crm-spin 0.8s linear infinite}
.mcm-ext .secondary-button.is-loading .button-spinner{display:inline-block}
.mcm-ext .ext-hecho .ext-pagos__gracias{color:var(--mcm-success)}
.mcm-ext .ext-hecho .status-alert{width:100%;margin:0}
.mcm-ext .ext-pagar .field{margin-bottom:12px}
.mcm-ext .ext-hecho a:not(.primary-button){color:var(--form-accent);font-weight:700}
.mcm-ext .ext-cta{position:fixed;left:0;right:0;bottom:0;margin:0;padding:10px 16px calc(10px + env(safe-area-inset-bottom,0px));justify-content:center;border-top:1px solid var(--mcm-card-border);background:var(--mcm-card-bg);transition:transform .22s cubic-bezier(.23,1,.32,1)}
@media (max-width:1023px){.mcm-ext .ext-grid--hecho .ext-form-col{order:-1}}
.mcm-ext .ext-cta.is-fuera{transform:translateY(110%);pointer-events:none}
.mcm-ext .ext-cta .evento-boton{flex:1 1 auto;max-width:420px}
html.ext-js .mcm-ext .ext-solo-sin-js{display:none}
@media (max-width:420px){.mcm-ext .ext-rel .option-title{font-size:.84rem}}
@media (min-width:1024px){
.mcm-ext{padding:40px 32px 72px}
.mcm-ext .ext-grid{grid-template-columns:minmax(0,1fr) minmax(440px,540px);gap:48px;align-items:start}
.mcm-ext .evento-hero:has(.evento-hero__marco){display:block}
.mcm-ext .evento-hero:has(.evento-hero__marco) .evento-hero__texto{margin-top:24px}
.mcm-ext .evento-hero__marco{justify-content:flex-start}
.mcm-ext .evento-hero{--cartel-max:380px}
.mcm-ext .evento-hero__cartel{max-height:380px}
.mcm-ext .ext-cta{display:none}
}
.mcm-ext .ext-grid.ext-grid--caja{grid-template-columns:minmax(0,1fr);max-width:540px;margin:0 auto}
@media (prefers-reduced-motion:reduce){.mcm-ext .ext-cta{transition:none}}
CSS;
}

/**
 * Los atajos de los formularios de alta (comunicaFormularios, `setupAtajos` y
 * la fecha de nacimiento): casillas de la fecha que solo aceptan números y
 * saltan solas, Enter que pasa al campo siguiente en vez de enviar, documentos
 * en mayúsculas sin espacios, nombres con mayúscula inicial. Además: el bloque
 * del tutor solo para menores, el asterisco del documento desde los 14, el
 * botón fijo de abajo que se esconde al llegar al formulario y el botón de
 * enviar que no se pulsa dos veces mientras envía. Sin JavaScript, todo se ve y
 * el servidor valida igual.
 */
function sticpa_ext_page_js()
{
    return <<<'JS'
(function(){
var d=document,f=d.getElementById('ext-form');d.documentElement.classList.add('ext-js');
var cta=d.getElementById('ext-cta'),col=d.getElementById('apuntarse');
if(cta&&col&&'IntersectionObserver' in window){new IntersectionObserver(function(es){cta.classList.toggle('is-fuera',es[0].isIntersecting)},{rootMargin:'0px 0px -35% 0px'}).observe(col)}
if(!f)return;
var aviso=d.querySelector('.ext-app .status-alert');if(aviso)aviso.scrollIntoView({block:'center'});
function $(id){return d.getElementById(id)}
var bd=[$('p_bd'),$('p_bm'),$('p_by')],tutor=$('ext-tutor'),docReq=$('p_doc_req'),docHint=$('p_doc_hint');
function edad(){var dd=+bd[0].value,mm=+bd[1].value,yy=bd[2].value;if(!dd||!mm||yy.length!==4)return -1;yy=+yy;var b=new Date(yy,mm-1,dd);if(b.getMonth()!==mm-1||b.getDate()!==dd)return -1;var n=new Date(),a=n.getFullYear()-yy;if(n.getMonth()<mm-1||(n.getMonth()===mm-1&&n.getDate()<dd))a--;return a}
function pinta(){var a=f.hasAttribute('data-edad')?+f.getAttribute('data-edad'):edad(),menor=a>=0&&a<18;tutor.hidden=!menor;var i=0;Array.prototype.forEach.call(f.querySelectorAll('.section'),function(s){if(!s.hidden)s.querySelector('.section-number').textContent=++i});
Array.prototype.forEach.call(f.querySelectorAll('[data-adulto]'),function(x){x.hidden=menor||a<0});Array.prototype.forEach.call(f.querySelectorAll('[data-solo]'),function(x){x.classList.toggle('span-2',menor)});Array.prototype.forEach.call(f.querySelectorAll('[data-menor]'),function(x){x.hidden=!menor&&a>=0});
var sin=$('ext-sin-doc'),obl=a>=14||(!!sin&&!$('x_sin_doc').checked);docReq.hidden=!obl;docHint.hidden=obl||!!sin;if(sin)sin.hidden=a>=14}
/* Lo del formulario completo: cuadros que se abren con su «sí», el segundo tutor y el IBAN. */
function abre(id,si){var c=typeof id==='string'?$(id):id;if(c)c.classList.toggle('is-abierto',si)}
/* Las preguntas que dependen de otra respuesta. En orden: si la de arriba está plegada, la que cuelga de ella también. */
function cuando(){Array.prototype.forEach.call(f.querySelectorAll('[data-cuando]'),function(b){var n=b.getAttribute('data-cuando'),r=f.querySelector('[name="'+n+'"]:checked')||f.querySelector('select[name="'+n+'"]');
abre(b,!!r&&!r.closest('[data-cuando]:not(.is-abierto)')&&r.value===b.getAttribute('data-es'))})}
f.addEventListener('change',function(e){var c=e.target;cuando();if(c.id==='x_t2')abre('ext-t2',c.checked);if(c.id==='x_sin_doc'){if(c.checked)$('p_doc').value='';pinta()}if(c.name==='x_pago')abre('ext-iban',c.value==='cargo_cuenta');
var s=f.querySelector('[data-si="'+c.name+'"]');if(s){abre(s,c.value==='1');if(c.value==='1')s.querySelector('textarea').focus()}});
var ib=$('x_iban');if(ib)ib.addEventListener('blur',function(){ib.value=ib.value.toUpperCase().replace(/[^A-Z0-9]/g,'').replace(/(.{4})(?=.)/g,'$1 ')});
bd.forEach(function(inp,i){
inp.addEventListener('input',function(){var v=inp.value.replace(/\D/g,'');if(v!==inp.value)inp.value=v;if(v.length>=inp.maxLength){var sig=bd[i+1]||(d.body.classList.contains('samuel')?null:$('p_doc'));if(sig)sig.focus()}pinta()});
inp.addEventListener('keydown',function(e){if(e.key==='Backspace'&&inp.value===''&&i>0){bd[i-1].focus()}});
inp.addEventListener('blur',function(){if(i<2&&inp.value.length===1)inp.value='0'+inp.value;pinta()});
});
f.addEventListener('keydown',function(e){if(e.key!=='Enter')return;var c=e.target;if(!c||c.tagName==='TEXTAREA'||c.tagName==='BUTTON'||c.type==='submit'||c.type==='checkbox'||c.type==='radio')return;e.preventDefault();var l=Array.prototype.filter.call(f.querySelectorAll('input:not([type=hidden]):not([tabindex="-1"]),select,textarea'),function(n){return n.offsetParent!==null&&!n.disabled&&n.type!=='radio'&&n.type!=='checkbox'});var k=l.indexOf(c);if(k>=0&&l[k+1])l[k+1].focus()});
['p_doc','t_doc','x_t2_doc'].forEach(function(id){var c=$(id);if(c)c.addEventListener('blur',function(){c.value=c.value.toUpperCase().replace(/[\s.\-\/]/g,'')})});
['p_first','p_last','t_first','t_last','x_t2_first','x_t2_last'].forEach(function(id){var c=$(id);if(c)c.addEventListener('blur',function(){if(c.value)c.value=c.value.replace(/\s+/g,' ').trim().toLowerCase().replace(/(^|[\s\-.'’])(\p{Ll})/gu,function(m,a,l){return a+l.toUpperCase()})})});
f.addEventListener('input',function(e){var c=e.target;if(c.classList.contains('is-invalid')){c.classList.remove('is-invalid');c.removeAttribute('aria-invalid')}var g=c.closest('.ext-rel');if(g)g.classList.remove('is-invalid')});
f.addEventListener('submit',function(){var b=$('ext-send');if(b.disabled)return;setTimeout(function(){b.disabled=true;b.classList.add('is-loading')},0)});
f.addEventListener('ext-edad',pinta);
pinta();cuando();
})();
JS;
}
