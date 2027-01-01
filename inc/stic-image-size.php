<?php
/**
 * EL TAMAÑO DE LAS IMÁGENES DE UN EVENTO (cartel y fotos del texto).
 * ----------------------------------------------------------------------------
 * El CRM solo guarda el enlace, sin medidas. Sin ellas el navegador no puede
 * reservar el hueco: al llegar el cartel, los datos del evento bajaban hasta
 * 400px, y uno apaisado recolocaba además la ficha entera.
 *
 * Aquí se apunta el ancho y el alto de cada imagen la primera vez que se ve:
 *
 *   · Un documento del CRM, al servirlo (sticpa_event_file_endpoint).
 *   · Un enlace de fuera, en segundo plano con el cron de WordPress: nunca
 *     mientras alguien espera la página.
 *
 * Mientras no se saben, la página sale como antes, sin hueco.
 */

if (!defined('ABSPATH')) { exit; }

/** Con esto sobra para leer la cabecera de una foto; no se baja entera. */
const STICPA_IMAGE_SIZE_BYTES = 262144;

function sticpa_image_size_key($url)
{
    return 'sticpa_img_' . md5((string) $url);
}

/** Apunta las medidas de una imagen. Un valor imposible no se guarda. */
function sticpa_image_size_save($url, $w, $h)
{
    $w = (int) $w;
    $h = (int) $h;
    if ($w < 1 || $h < 1 || $w > 20000 || $h > 20000) {
        return false;
    }
    set_transient(sticpa_image_size_key($url), array($w, $h), 30 * DAY_IN_SECONDS);
    return true;
}

/**
 * Ancho y alto de una imagen por sus bytes (vale con el principio), o null.
 * Una foto de móvil girada por EXIF se ve con los lados cambiados.
 */
function sticpa_image_size_from_bytes($bytes)
{
    $info = @getimagesizefromstring((string) $bytes);
    if (!is_array($info) || empty($info[0]) || empty($info[1])) {
        return null;
    }
    $size = array((int) $info[0], (int) $info[1]);
    if (($info[2] ?? 0) === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode(substr((string) $bytes, 0, STICPA_IMAGE_SIZE_BYTES)));
        if (is_array($exif) && (int) ($exif['Orientation'] ?? 1) >= 5) {
            $size = array_reverse($size);
        }
    }
    return $size;
}

/** array(ancho, alto) si ya se saben; si no, null y se deja pedido. */
function sticpa_image_size($url)
{
    $url = (string) $url;
    if ($url === '') {
        return null;
    }
    $size = get_transient(sticpa_image_size_key($url));
    if (is_array($size) && count($size) === 2) {
        return array((int) $size[0], (int) $size[1]);
    }
    // `no`: se intentó y no se pudo; se vuelve a probar al día siguiente.
    // Los documentos del CRM se aprenden al servirlos: el cron no tiene sesión.
    if ($size !== 'no' && strpos($url, 'sticpa_evento_archivo') === false
        && function_exists('wp_schedule_single_event') && !wp_next_scheduled('sticpa_learn_image_size', array($url))) {
        wp_schedule_single_event(time(), 'sticpa_learn_image_size', array($url));
    }
    return null;
}

add_action('sticpa_learn_image_size', 'sticpa_learn_image_size');
function sticpa_learn_image_size($url)
{
    $url = (string) $url;
    $full = strpos($url, '/') === 0 && strpos($url, '//') !== 0 ? home_url($url) : $url;
    $res = wp_safe_remote_get($full, array('timeout' => 15, 'limit_response_size' => STICPA_IMAGE_SIZE_BYTES));
    $size = (!is_wp_error($res) && (int) wp_remote_retrieve_response_code($res) === 200)
        ? sticpa_image_size_from_bytes(wp_remote_retrieve_body($res))
        : null;
    if ($size === null || !sticpa_image_size_save($url, $size[0], $size[1])) {
        set_transient(sticpa_image_size_key($url), 'no', DAY_IN_SECONDS);
    }
}

/**
 * Los atributos de un <img>: `width`/`height` dan la proporción y las dos
 * variables, el ancho con el que el CSS reserva el hueco. '' si no se saben.
 */
function sticpa_image_size_attrs($size)
{
    return is_array($size)
        ? sprintf(" width='%1\$d' height='%2\$d' style='--img-w:%1\$d;--img-h:%2\$d'", $size[0], $size[1])
        : '';
}

/** Pone sus medidas a las fotos del cuerpo de un evento (`.evento-imagen`). */
function sticpa_image_size_in_html($html)
{
    return preg_replace_callback('#(<figure class="evento-imagen"><img) src="([^"]+)"#', function ($m) {
        $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return $m[1] . sticpa_image_size_attrs(sticpa_image_size($url)) . ' src="' . $m[2] . '"';
    }, (string) $html);
}
