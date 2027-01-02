<?php
/**
 * El formulario con aspecto del Samuel, a un fichero HTML para mirarlo.
 *   php tests/manual/render-formulario-samuel.php [conocido|errores|hecho|pronto|tarjeta|pagar|tarjeta-comunica] > /tmp/samuel.html
 * Las fuentes y el logo se piden en `assets/samuel/…`, relativo a la página.
 */
require_once __DIR__ . '/../bootstrap.php';
foreach (array('stic-formatter', 'stic-record-view', 'stic-events', 'stic-event-audience', 'eventos-cuerpo', 'stic-event-web', 'stic-registrations', 'stic-pay-card') as $f) {
    require_once __DIR__ . '/../../inc/' . $f . '.php';
}
if (!function_exists('wpautop')) {
    function wpautop($s) { return '<p>' . $s . '</p>'; }
}
if (!function_exists('is_email')) {
    function is_email($s) { return filter_var($s, FILTER_VALIDATE_EMAIL); }
}

$id = 'aaaaaaaa-1111-2222-3333-444444444444';
$event = array('id' => $id, 'name' => 'Festival Vocacional Samuel 2027', 'start' => '2027-04-17', 'owner' => 'deleg-samuel', 'nvl' => null);
$view = array('titulo' => 'Festival Vocacional Samuel 2027', 'etiqueta' => '', 'lema' => 'Nacidos de lo alto', 'cartel' => '', 'cuerpo' => '',
    'fechas' => '17 y 18 de abril de 2027', 'lugar' => 'Zaragoza', 'direccion' => '', 'horario' => '', 'precio' => '25 €', 'mapa' => '', 'plazo' => '');
$cfg = array('aspecto' => 'samuel', 'precio' => 25.0, 'formas_pago' => array('transferencia'),
    'preguntas' => array('talla' => 'obligatoria', 'alergias' => 'obligatoria', 'imagenes' => 'obligatoria'),
    'propias' => array(
        array('texto' => '¿Has estado antes en el Samuel?', 'opciones' => array('Es mi primera vez', '1 o 2 veces', '3 o más'), 'obligatoria' => true),
        array('texto' => '¿Te quedas al picnic del domingo?', 'opciones' => array('Sí, me quedo', 'No puedo'), 'obligatoria' => true),
        array('texto' => '¿Vas a actuar?', 'opciones' => array('No', 'Sí, con mi grupo'), 'obligatoria' => true),
        array('texto' => '¿Con qué grupo actúas?', 'opciones' => array(), 'obligatoria' => true, 'solo_si' => array('pregunta' => 3, 'es' => 'Sí, con mi grupo')),
        array('texto' => '¿Por qué vienes?', 'opciones' => array(), 'obligatoria' => false),
    ),
    'textos' => array('intro' => '', 'pago' => '', 'final' => 'Nos vemos en abril.'));

$modo = $argv[1] ?? '';
if ($modo === 'pronto') {
    echo sticpa_samuel_pronto_html($view, '2027-01-15');
    exit;
}
$state = array('values' => array(), 'errors' => array(), 'msg' => '', 'done' => $modo === 'hecho', 'cfg' => $cfg);
if ($modo === 'errores') {
    $state['values'] = array('p_first' => 'Lucía', 'p_last' => 'García', 'p_bd' => '10', 'p_bm' => '03', 'p_by' => '2005', 'p_doc' => '00000000T', 'privacy' => '1');
    list($d, $errs) = sticpa_ext_parse($state['values'], '2027-01-20');
    $state['errors'] = $errs + sticpa_fev_parse($state['values'], $cfg, $d, '2027-01-20')[1];
}
if ($modo === 'conocido') {
    $state['values'] = array('p_conocido' => '1', 'p_doc' => '00000000T', 'p_bd' => '10', 'p_bm' => '03', 'p_by' => '2005');
    $state['errors'] = array('x_talla' => 'Elige la talla.');
    $state['conocido'] = sticpa_samuel_mascara(array('first_name' => 'Lucía', 'last_name' => 'García Pérez', 'birthdate' => '2005-03-10', 'email1' => 'lucia.garcia@gmail.com',
        'phone_mobile' => '600000127', 'assigned_user_id' => '00000cd2-159a-eef9-3639-68cd21b90b6a'));
}
// El pago con tarjeta, con una inscripción inventada.
if (in_array($modo, array('tarjeta', 'pagar', 'tarjeta-comunica'), true)) {
    $ctx = array('estado' => 'pendiente', 'importe' => '25.00', 'marca' => '[insc:demo]', 'sustituye' => '', 'tipo' => 'services', 'dueno' => 'deleg-samuel',
        'concepto' => 'Festival Samuel 2027', 'paga' => array('nombre' => 'Lucía', 'apellidos' => 'García', 'correo' => 'lucia@example.org', 'doc' => '00000000T', 'para' => ''));
    $boton = $modo === 'tarjeta-comunica' ? 'primary-button full-width' : 's-boton';
    $state['done'] = true;
    $state['solo_pago'] = $modo === 'pagar';
    $state['pagar'] = sticpa_ext_pay_html($ctx, $event, 'aaaaaaaa-1111-2222-3333-444444444400', '', $boton)
        . ($modo === 'pagar' ? '' : '<p class="helper-text">¿Prefieres pagar luego? Te hemos mandado el enlace al correo.</p>');
    if ($modo === 'tarjeta-comunica') {
        echo sticpa_ext_page_html($event, $state);
        exit;
    }
}
echo sticpa_samuel_page_html($event, $view, $state);
