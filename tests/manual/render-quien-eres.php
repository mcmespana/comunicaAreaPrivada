<?php
/**
 * ARNÉS DE RENDER OFFLINE de «¿Quién eres?» (un correo en varias fichas).
 * design.md §9: una pantalla no está hecha hasta que se ha capturado y mirado.
 *
 *   php tests/manual/render-quien-eres.php > /tmp/quien.html
 *   php tests/manual/render-quien-eres.php dark > /tmp/quien-dark.html
 */

require_once __DIR__ . '/../bootstrap.php';
$B = dirname(__DIR__, 2) . '/';
require_once $B . 'inc/stic-otp.php';
if (!function_exists('sticpa_icon')
    && preg_match('/function sticpa_icon\(.*?\n}\n/s', file_get_contents($B . 'sinergiacrm-private-area.php'), $m)) {
    eval($m[0]);
}

$scheme = (isset($argv[1]) && $argv[1] === 'dark') ? 'dark' : 'light';
$_SESSION['sticpa_choose'] = array(
    'module' => 'Contacts',
    'people' => array(
        array('id' => 'a', 'name' => 'Berta Granell Barbera'),
        array('id' => 'b', 'name' => 'Candela Granell Barberá'),
        array('id' => 'c', 'name' => 'Paula Barbera'),
    ),
    'exp' => time() + 600,
);
$pantalla = sticpa_access_choose_html('/area-privada?stic_auth=1');
$css = file_get_contents($B . 'css/custom-style.css');

echo "<!doctype html><html lang=es data-stic-scheme={$scheme}><head><meta charset=utf-8>
<meta name=viewport content='width=device-width,initial-scale=1'><title>Acceso — ¿Quién eres?</title>
<style>{$css}</style><style>*{box-sizing:border-box}body{margin:0;background:var(--bg-color,#f6f7f9)}</style></head><body>
<div class='stic-auth-shell'><div class='stic-login-form stic-form'>{$pantalla}</div></div></body></html>";
