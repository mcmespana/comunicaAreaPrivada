<?php
/**
 * ARNÉS DE RENDER OFFLINE de la asistencia de un hijo, con las páginas de verdad y datos inventados.
 *
 *   php tests/manual/render-asistencia.php [portada|asistencia|varias|vacia] [light|dark] > /tmp/asistencia.html
 */
function current_time($t) { return $t === 'mysql' ? '2026-12-22 10:00:00' : date($t); }
function date_i18n($f, $ts = null)
{
    return strtr(date($f, $ts ?? time()), array(
        'January' => 'enero', 'September' => 'septiembre', 'October' => 'octubre', 'November' => 'noviembre', 'December' => 'diciembre',
        'Monday' => 'lunes', 'Tuesday' => 'martes', 'Wednesday' => 'miércoles', 'Thursday' => 'jueves', 'Friday' => 'viernes',
        'Saturday' => 'sábado', 'Sunday' => 'domingo',
    ));
}
require_once __DIR__ . '/../bootstrap.php';
$B = dirname(__DIR__, 2) . '/';
foreach (array('events', 'record-view', 'asistencia') as $f) {
    require_once $B . "inc/stic-$f.php";
}
require_once $B . 'menu.php';

$que = $argv[1] ?? 'asistencia';
$esquema = $argv[2] ?? 'light';
$_SERVER['REQUEST_URI'] = '/area/';
$_SESSION = array(
    'scp_user_id' => 'lucia', 'scp_user_contact_name' => 'Ejemplo Prueba, Lucía', 'scp_module' => 'Contacts',
    'scp_tutor_user_id' => 'ana', 'scp_tutor_user_contact_name' => 'Prueba, Ana', 'scp_tutor_is_user' => false,
    'scp_available_profiles' => array(array('id' => 'lucia', 'name' => 'Ejemplo Prueba, Lucía')),
);

$data = array('sessions' => array(), 'attendance_by_session' => array(), 'registered_events' => array(), 'available_events' => array(
    array('id' => 'ev', 'name' => 'Convivencia de Pascua', 'start' => date('Y-m-d', strtotime('+60 days')), 'end' => ''),
));
$pon = function ($ev, $nombre, $dia, $estado) use (&$data) {
    $id = $ev . $dia;
    $data['sessions'][] = array('id' => $id, 'title' => $nombre, 'event_id' => $ev, 'event_name' => $nombre,
        'start' => $dia . ' 17:30:00', 'end' => $dia . ' 19:00:00', 'as_monitor' => false);
    $data['attendance_by_session'][$id] = $estado;
};
if ($que !== 'vacia') {
    foreach (array('2026-10-03' => 'yes', '2026-10-10' => 'yes', '2026-10-17' => 'no_justified', '2026-10-24' => 'yes', '2026-11-07' => 'yes',
        '2026-11-14' => 'no_unjustified', '2026-11-21' => 'yes', '2026-11-28' => 'yes', '2026-12-05' => '', '2026-12-12' => 'yes',
        '2026-12-19' => 'yes', '2027-01-09' => '') as $dia => $estado) {
        $pon('curso', 'COM | Curso 2026-2027 · BU', $dia, $estado);
    }
}
if ($que === 'varias') {
    $pon('conv', 'Convivencia de inicio de curso con todas las delegaciones de la zona', '2026-10-31', 'yes');
    $pon('conv', 'Convivencia de inicio de curso con todas las delegaciones de la zona', '2026-11-01', 'no_unjustified');
}
set_transient(sticpa_calendar_cache_key(), $data, 300);

$html = '';
$objSCP = new stdClass();
ob_start();
require $B . 'pages/' . ($que === 'portada' ? 'single_stic_home' : 'list_stic_attendances') . '.php';
$html .= ob_get_clean();

$css = '';
foreach (array('stic-base', 'custom-style') as $hoja) {
    $css .= str_replace('../fonts/', 'file://' . $B . 'fonts/', file_get_contents($B . "css/$hoja.css"));
}
echo "<!doctype html><html lang=es data-stic-scheme=$esquema><head><meta charset=utf-8><meta name=viewport content='width=device-width,initial-scale=1'>"
    . "<title>Asistencia</title><style>$css</style><style>body{margin:0;padding:1rem 1.75rem;background:" . ($esquema === 'dark' ? '#111215' : '#f6f7f9') . '}</style></head>'
    . "<body><div class='stic-container'><div class='stic-tab-content'>$html</div></div></body></html>";
