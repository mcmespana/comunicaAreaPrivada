<?php
/**
 * ARNÉS DE RENDER OFFLINE de «quién ve qué» (inc/stic-privacidad.php), con el
 * middleware y el CRM de mentira de los tests.
 *
 *   php tests/manual/render-privacidad.php <vista> [dark] > /tmp/privacidad.html
 *
 * Vistas: ficha (de otro grupo, con el botón de cubrir), hoy (cubriendo ese
 * grupo), oculta (sin botón), monitor (su ficha para coordinación, con el
 * papeleo oculto) y grupo (con las tarjetas y los globos, que contestan solos).
 */

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../MiddlewareTest.php';
$B = dirname(__DIR__, 2) . '/';
$vista = isset($argv[1]) ? $argv[1] : 'ficha';
$scheme = (isset($argv[2]) && $argv[2] === 'dark') ? 'dark' : 'light';

$pintar = Closure::bind(function ($vista) {
    $this->setUp();
    $this->ocultarTodo();
    $this->oculto['address'] = array('primary_address_street', 'primary_address_postalcode', 'primary_address_city');
    $this->oculto['document'] = array('birthdate', 'stic_identification_number_c');
    $this->cubre = 'disponible';
    if ($vista === 'monitor') {
        $this->scp->coordEtapa = 'COM';
        $_SESSION['scp_user_id'] = 'coord1';
        $this->oculto = array('paperwork' => array(), 'mail' => array('email1'), 'accompaniment' => array());
        $_REQUEST = $_GET = array('monitor' => 'm1');
        return $this->render('single_stic_pasar_lista_monitor');
    }
    if ($vista === 'grupo') {
        $this->scp->personaExtra = array('c1' => array('ajmcm_descripcion_allergies__c' => 'Nueces', 'ajmcm_soloacasa_c' => '0'));
        $_REQUEST = $_GET = array('grupo' => 'g1');
        return $this->render('single_stic_mis_grupos');
    }
    if ($vista === 'oculta') {
        $this->cubre = '';
    }
    if ($vista === 'hoy') {
        $this->cubre = 'hoy';
        $this->oculto = array('notices' => array());
    }
    return $this->render('single_stic_pasar_lista_ficha');
}, new MiddlewareTest('arnes'), MiddlewareTest::class);

$cuerpo = $pintar($vista);
$css = file_get_contents($B . 'css/custom-style.css') . file_get_contents($B . 'css/pasar-lista.css');
$globos = json_encode(array(
    'salud' => array('items' => array(), 'nota' => 'Tu delegación no te enseña el detalle. Pregunta a quien lleva su grupo.'),
    'tarjeta' => array(
        'items' => array(
            array('label' => 'Monitor/a de', 'text' => 'C1.1'), array('label' => 'Teléfono', 'text' => '600 111 222'),
            // Lo delicado, si la delegación lo abre.
            array('label' => 'Dirección', 'text' => 'Calle Inventada 1'), array('label' => 'Certificado de delitos sexuales', 'text' => 'Sí'),
        ),
        'acciones' => array(array('text' => 'WhatsApp', 'href' => 'https://wa.me/34600111222'), array('text' => 'Llamar', 'href' => 'tel:+34600111222')),
        'nota' => 'Tu delegación no te enseña su correo y sus alergias.',
    ),
), JSON_UNESCAPED_UNICODE);

echo "<!doctype html><html lang=es data-stic-scheme={$scheme}><head><meta charset=utf-8>
<meta name=viewport content='width=device-width,initial-scale=1'><title>Quién ve qué</title>
<style>{$css}</style><style>*{box-sizing:border-box}
body{margin:0;background:var(--bg-color,#f6f7f9)}.harness{padding:1rem;max-width:760px;margin:0 auto}</style></head><body>
<div class='stic-container'><div class='stic-tab-content'><div class=harness>{$cuerpo}</div></div></div>
<script>window.fetch=function(u){var d={$globos}[/tarjeta/.test(u)?'tarjeta':'salud'];return Promise.resolve({json:function(){return Promise.resolve({success:true,data:d});}});};</script>
<script>" . file_get_contents($B . 'js/stic-pasar-lista.js') . "</script></body></html>";
