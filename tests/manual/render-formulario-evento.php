<?php
/**
 * El formulario completo de un evento, a un fichero HTML para mirarlo.
 *   php tests/manual/render-formulario-evento.php [errores|adulto|hecho] > /tmp/evento.html
 * La hoja de estilos es la de comunicaFormularios (CSS=ruta para otra).
 */
require_once __DIR__ . '/../bootstrap.php';
foreach (array('stic-formatter', 'stic-record-view', 'stic-events', 'stic-event-audience', 'eventos-cuerpo', 'stic-event-web', 'stic-registrations') as $f) {
    require_once __DIR__ . '/../../inc/' . $f . '.php';
}
if (!function_exists('wpautop')) {
    function wpautop($s) { return '<p>' . $s . '</p>'; }
}

$id = 'aaaaaaaa-1111-2222-3333-444444444444';
$nvl = (object) array();
foreach (array('name' => 'Campamento de ejemplo', 'price' => '180', 'ajmcm_lugar_c' => 'Albergue de ejemplo', 'start_date' => '2027-07-05', 'end_date' => '2027-07-12',
    'description' => 'Una semana juntos en la montaña.') as $k => $v) {
    $nvl->$k = (object) array('value' => $v);
}
$event = array('id' => $id, 'name' => 'Campamento de ejemplo', 'start' => '2027-07-05', 'owner' => '00000cd2-159a-eef9-3639-68cd21b90b6a', 'nvl' => $nvl);
// Lo que trae «Campamento» en Comunica Tools (`PRESETS.campamento`), con CAMPAMENTO=1; si no, todo.
$todas = getenv('CAMPAMENTO') ? array('doc', 'genero', 'talla', 'curso', 'alergias', 'intolerancias', 'enfermedades', 'medicacion', 'emergencia', 'salidas', 'imagenes')
    : array('doc', 'genero', 'talla', 'centro', 'curso', 'clase', 'emergencia', 'alergias', 'enfermedades', 'salidas', 'solo_a_casa', 'imagenes');
$cfg = array('precio' => 180.0, 'formas_pago' => array('cargo_cuenta', 'transferencia'),
    'preguntas' => array_fill_keys($todas, 'obligatoria') + array_fill_keys(getenv('CAMPAMENTO') ? array() : array('direccion', 'movil', 'tutor2', 'intolerancias', 'medicacion', 'otros_salud'), 'opcional'),
    'propias' => array(array('texto' => '¿En qué parada sube al autobús?', 'opciones' => array('Castellón', 'Nules', 'Burriana'), 'obligatoria' => true),
        array('texto' => '¿Con quién le gustaría dormir?', 'opciones' => array(), 'obligatoria' => false)),
    'textos' => array('intro' => 'Cuéntanos quién viene y reservamos su plaza.', 'pago' => 'Lo pasaremos en la primera semana de junio.', 'final' => 'En junio os escribiremos con la lista de cosas para la maleta.'));
$modo = $argv[1] ?? '';
$vals = $modo === 'errores' ? array('p_first' => 'Hugo', 'p_bd' => '10', 'p_bm' => '03', 'p_by' => '2015', 'x_alergias_si' => '1', 'x_pago' => 'cargo_cuenta', 'x_iban' => 'ES00', 'x_t2' => '1') : array();
$errs = array();
if ($vals) {
    list($d, $errs) = sticpa_ext_parse($vals, '2027-05-10');
    $errs += sticpa_fev_parse($vals, $cfg, $d, '2027-05-10')[1];
}
$html = sticpa_ext_page_html($event, array('values' => $vals, 'errors' => $errs, 'msg' => '', 'done' => $modo === 'hecho', 'cfg' => $cfg));
$css = getenv('CSS') ?: dirname(__DIR__, 3) . '/comunicaFormularios/crm_comunica_estilos.css';
echo preg_replace('#<link rel="stylesheet"[^>]*>#', '<link rel="stylesheet" href="file://' . $css . '">', $html);
