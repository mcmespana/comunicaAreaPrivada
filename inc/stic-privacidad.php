<?php
/**
 * QUIÉN VE QUÉ — la matriz de privacidad de cada delegación (27/12/2026).
 * ----------------------------------------------------------------------------
 * La edita coordinación en Comunica Tools y la aplica comunicaMiddleware: lo
 * que no se puede ver NO LLEGA. Aquí no se decide nada; solo se dice con
 * palabras lo que falta (`_oculto`), para que nadie crea que falta en el CRM,
 * se quitan de las listas las marcas que no tocan y se pinta «Hoy le estoy
 * cubriendo».
 *
 * Con el middleware apagado o caído no hay matriz: la pantalla lee por la API y
 * enseña lo de siempre. Ver docs/comunica/MIDDLEWARE.md, «Quién ve qué».
 */

if (!defined('ABSPATH')) {
    exit;
}

/** ¿Le oculta la delegación ese bloque de esta ficha? (Claves: `_oculto` del middleware.) */
function sticpa_pl_oculto($ficha, $bloque)
{
    return in_array($bloque, sticpa_pl_ocultos($ficha), true);
}

function sticpa_pl_ocultos($ficha)
{
    $raw = is_array($ficha) && isset($ficha['_oculto']) ? (string) $ficha['_oculto'] : '';
    return ($raw === '') ? array() : explode(',', $raw);
}

/** La frase sola, sin decir qué falta: la de la ficha de un monitor/a (acompañamiento). */
function sticpa_pl_oculto_frase()
{
    return __('No se muestran algunos datos por privacidad', 'sticpa');
}

/**
 * «No se muestran algunos datos por privacidad (teléfonos, correos, salud…)», o ''.
 *
 * Nombra tres cosas como mucho, de más a menos relevante, y puntos suspensivos
 * si hay más. Las mismas frases que la MCM App (`utils/comunica/privacy.ts`).
 * Una clave que no se conoce no cuenta, y las notas de acompañamiento no se nombran.
 *
 * @param string $quien 'participante' | 'monitor'.
 */
function sticpa_pl_oculto_texto($ficha, $quien = 'participante')
{
    $hay = sticpa_pl_ocultos($ficha);
    if ($quien === 'monitor') {
        $textos = array(
            'phones' => __('teléfono', 'sticpa'),
            'mail' => __('correo', 'sticpa'),
            'allergies' => __('alergias', 'sticpa'),
            'paperwork' => __('papeleo', 'sticpa'),
            'assessments' => __('valoraciones', 'sticpa'),
        );
    } else {
        $textos = array(
            'phones' => __('teléfonos', 'sticpa'),
            'mail' => __('correos', 'sticpa'),
            'salud' => __('salud', 'sticpa'),
            'allergies' => __('alergias', 'sticpa'),
            'treatments' => __('tratamientos', 'sticpa'),
            'conditions' => __('otras patologías', 'sticpa'),
            'notices' => __('avisos', 'sticpa'),
            'consents' => __('autorizaciones', 'sticpa'),
            'document' => __('documento', 'sticpa'),
            'address' => __('dirección', 'sticpa'),
        );
        // Las tres de salud juntas se dicen de una vez.
        $salud = array('allergies', 'treatments', 'conditions');
        if (count(array_intersect($salud, $hay)) === count($salud)) {
            $hay = array_merge(array_diff($hay, $salud), array('salud'));
        }
    }
    $cosas = array_values(array_intersect_key($textos, array_flip($hay)));
    if (empty($cosas)) {
        return ($quien === 'monitor' && in_array('accompaniment', $hay, true)) ? sticpa_pl_oculto_frase() : '';
    }
    return sticpa_pl_oculto_frase() . ' (' . implode(', ', array_slice($cosas, 0, 3)) . (count($cosas) > 3 ? '…' : '') . ')';
}

/** La frase de arriba en su línea gris, con un candado. No es un aviso: no reclama nada. */
function sticpa_pl_oculto_html($texto)
{
    return ((string) $texto === '') ? '' : '<p class="pl-hint pl-privado">' . sticpa_pl_icon('lock')
        . '<span>' . esc_html($texto) . '</span></p>';
}

/**
 * La clave de caché de algo que NO ve igual todo el mundo: una ficha ya filtrada.
 *
 * Lleva a quien mira y el día (lo que se abre por un evento o por cubrir un
 * grupo se cierra a medianoche), y cambia al empezar a cubrir. Sin middleware
 * todos leen lo mismo y la clave es la de siempre, de la delegación.
 */
function sticpa_pl_clave_de_quien_mira($que, $objSCP, $extra = '')
{
    if (sticpa_pl_con_matriz()) {
        $extra .= '|' . sticpa_mw_persona() . '|' . date('Y-m-d', sticpa_pl_now())
            . '|' . (isset($_SESSION['scp_pl_cubre']) ? (string) $_SESSION['scp_pl_cubre'] : '');
    }
    return sticpa_pl_cache_key($que, $objSCP, $extra);
}

/** Y cuánto dura: cinco minutos, para que un cambio en la matriz se note. */
function sticpa_pl_ttl_de_quien_mira()
{
    $ttl = (int) sticpa_pl_ttl_structure();
    return sticpa_pl_con_matriz() ? min($ttl, 5 * MINUTE_IN_SECONDS) : $ttl;
}

/** ¿Se está leyendo por el middleware, que es quien aplica la matriz? */
function sticpa_pl_con_matriz()
{
    return function_exists('sticpa_mw_on') && sticpa_mw_on('ficha');
}

/**
 * Las marcas de una persona que quien mira puede ver en una lista.
 *
 * El mapa de relaciones es de toda la delegación y las lleva todas; de quién no
 * puede verlas lo dice el recurso `privacidad`, en la misma tanda.
 */
function sticpa_pl_marcas_para($objSCP, $persona)
{
    $marcas = isset($persona['marcas']) ? (array) $persona['marcas'] : array();
    if (empty($marcas)) {
        return array();
    }
    $ocultas = sticpa_pl_marcas_ocultas($objSCP);
    $id = isset($persona['id']) ? (string) $persona['id'] : '';
    return isset($ocultas[$id]) ? array_values(array_diff($marcas, $ocultas[$id])) : $marcas;
}

/** De quién no puede ver qué marcas: id => array('salud', 'patologias'). */
function sticpa_pl_marcas_ocultas($objSCP)
{
    if (!sticpa_pl_con_matriz()) {
        return array();
    }
    $clave = sticpa_pl_clave_de_quien_mira('marcasoc', $objSCP);
    $cached = get_transient($clave);
    if (is_array($cached)) {
        return $cached;
    }
    $rows = sticpa_mw_raw($objSCP, 'privacidad');
    if (!is_array($rows)) {
        return array();
    }
    $out = array();
    foreach ($rows as $row) {
        if (!empty($row['id']) && !empty($row['marcas'])) {
            $out[(string) $row['id']] = explode(',', (string) $row['marcas']);
        }
    }
    sticpa_pl_cache_put($clave, $out, sticpa_pl_ttl_de_quien_mira());
    return $out;
}

// ---------------------------------------------------------------------------
// «Hoy le estoy cubriendo»
// ---------------------------------------------------------------------------

/** Cómo está el botón de ese grupo: 'disponible', 'hoy' o '' (no sale). Sin caché: es de hoy. */
function sticpa_pl_cobertura($objSCP, $grupoId)
{
    $grupoId = sticpa_pl_safe_id($grupoId);
    if ($grupoId === '' || !sticpa_pl_con_matriz()) {
        return '';
    }
    $rows = sticpa_mw_raw($objSCP, 'cobertura', array('grupo' => $grupoId));
    $estado = is_array($rows) && isset($rows[0]['estado']) ? (string) $rows[0]['estado'] : '';
    return in_array($estado, array('disponible', 'hoy'), true) ? $estado : '';
}

/**
 * Atiende el botón. Quién puede y quién no lo decide el middleware, que además
 * lo apunta para coordinación.
 *
 * @return string lo que hay que decir ('' si ha ido bien o no se ha pulsado).
 */
function sticpa_pl_cubrir_post($objSCP, $grupoId)
{
    $grupoId = sticpa_pl_safe_id($grupoId);
    if (empty($_POST['pl_cubrir']) || $grupoId === '') {
        return '';
    }
    if (!isset($_POST['pl_nonce']) || !wp_verify_nonce($_POST['pl_nonce'], 'pl_cubrir_' . $grupoId)) {
        return __('La sesión ha caducado. Vuelve a cargar la pantalla.', 'sticpa');
    }
    if (!sticpa_mw_cubrir($objSCP, $grupoId)) {
        return __('No se ha podido. Vuelve a intentarlo en un momento.', 'sticpa');
    }
    // Lo que tenía en caché se leyó sin cubrir: con otra clave se vuelve a pedir.
    $_SESSION['scp_pl_cubre'] = $grupoId . '-' . sticpa_pl_now();
    return '';
}

/**
 * La tarjeta del botón, la nota de que es por hoy, o solo la frase de lo que no
 * se ve.
 *
 * @param string $estado  `sticpa_pl_cobertura()`.
 * @param string $oculto  la frase de lo que no se ve (en una ficha).
 */
function sticpa_pl_cubrir_html($grupoId, $estado, $oculto = '')
{
    if ($estado === 'hoy') {
        return '<p class="pl-hint pl-privado">' . sticpa_pl_icon('clock') . '<span>'
            . esc_html__('Hoy estás cubriendo este grupo. A medianoche deja de verse.', 'sticpa')
            . '</span></p>' . sticpa_pl_oculto_html($oculto);
    }
    if ($estado !== 'disponible') {
        return sticpa_pl_oculto_html($oculto);
    }
    $out = '<form method="post" class="pl-cubrir stic-loading-form" data-loading-text="' . esc_attr__('Un momento…', 'sticpa') . '">';
    $out .= wp_nonce_field('pl_cubrir_' . $grupoId, 'pl_nonce', true, false);
    if ($oculto !== '') {
        $out .= '<p class="pl-cubrir-oculto">' . sticpa_pl_icon('lock') . '<span>' . esc_html($oculto) . '</span></p>';
    }
    $out .= '<p class="pl-cubrir-text">'
        . esc_html__('¿Hoy te quedas con este grupo? Verás los teléfonos y la salud hasta medianoche. Queda apuntado y lo ve coordinación.', 'sticpa')
        . '</p>';
    $out .= '<button type="submit" name="pl_cubrir" value="1" class="pl-seg-add">'
        . esc_html__('Hoy le estoy cubriendo', 'sticpa') . '</button>';
    return $out . '</form>';
}

/** ¿Le falta algo de lo que abre el botón? (Los teléfonos o la salud.) */
function sticpa_pl_falta_por_cubrir($ficha)
{
    return (bool) array_intersect(array('phones', 'allergies', 'treatments', 'conditions'), sticpa_pl_ocultos($ficha));
}

// ---------------------------------------------------------------------------
// La tarjeta de un monitor/a
// ---------------------------------------------------------------------------

/**
 * Lo que ve de un monitor/a un compañero suyo: qué grupos lleva y lo que la
 * delegación deje ver de su contacto y sus alergias. Su ficha es de
 * coordinación y acompañamiento. null si no se ha podido leer (no hay vuelta
 * por la API: allí no hay matriz).
 *
 * Con la forma que pinta el globo (`js/stic-pasar-lista.js`).
 */
function sticpa_pl_tarjeta($objSCP, $monitorId)
{
    $rows = sticpa_mw_raw($objSCP, 'tarjeta', array('monitor' => sticpa_pl_safe_id($monitorId)));
    if (empty($rows[0]) || !is_array($rows[0])) {
        return null;
    }
    $r = $rows[0];
    $val = function ($k) use ($r) {
        return isset($r[$k]) ? trim((string) $r[$k]) : '';
    };
    $items = array();
    $acciones = array();
    if ($val('grupos') !== '') {
        $items[] = array('label' => __('Monitor/a de', 'sticpa'), 'text' => $val('grupos'));
    }
    $noLlamar = ($val('no_llamar') === '1');
    foreach (array('movil' => __('Teléfono', 'sticpa'), 'otro' => __('Otro teléfono', 'sticpa')) as $campo => $label) {
        $tel = sticpa_pl_phone($val($campo));
        if ($tel === null) {
            continue;
        }
        $items[] = array('label' => $label, 'text' => $tel['display']);
        if ($campo === 'movil' && !$noLlamar) {
            $acciones[] = array('text' => __('WhatsApp', 'sticpa'), 'href' => 'https://wa.me/' . $tel['wa']);
            $acciones[] = array('text' => __('Llamar', 'sticpa'), 'href' => 'tel:' . $tel['tel']);
        }
    }
    if ($val('correo') !== '') {
        $items[] = array('label' => __('Correo', 'sticpa'), 'text' => $val('correo'), 'href' => 'mailto:' . $val('correo'));
    }
    foreach (array('alergias' => __('Alergias', 'sticpa'), 'intolerancias' => __('Intolerancias', 'sticpa')) as $campo => $label) {
        if ($val($campo) !== '') {
            $items[] = array('label' => $label, 'text' => $val($campo));
        }
    }
    // Lo delicado que su delegación haya abierto a los monitores (casi siempre, nada).
    foreach (isset($r['mas']) && is_array($r['mas']) ? $r['mas'] : array() as $parte) {
        $lineas = isset($parte['rows']) && is_array($parte['rows']) ? $parte['rows'] : array();
        if (empty($lineas)) {
            $items[] = array('label' => (string) ($parte['title'] ?? ''), 'text' => __('Nada anotado.', 'sticpa'));
        }
        foreach ($lineas as $linea) {
            $items[] = array('label' => (string) ($linea['label'] ?? ''), 'text' => (string) ($linea['value'] ?? ''));
        }
    }
    $notas = array_filter(array(
        $noLlamar ? __('Ha pedido que no se le llame por teléfono.', 'sticpa') : '',
        sticpa_pl_oculto_texto($r, 'monitor'),
    ));
    return array('name' => $val('nombre'), 'items' => $items, 'acciones' => $acciones, 'nota' => implode(' ', $notas));
}

/** La fila de un compañero en su grupo: al tocarla, su tarjeta. Sin middleware, solo su nombre. */
function sticpa_pl_companero_html($persona)
{
    $tap = '';
    $flecha = '';
    if (sticpa_pl_con_matriz() && !empty($persona['id'])) {
        $url = admin_url('admin-post.php?action=stic_pl_tarjeta&persona=' . rawurlencode($persona['id']));
        /* translators: %s: nombre de un monitor o monitora */
        $tap = ' pl-rowtap" role="button" tabindex="0" aria-haspopup="dialog" data-pl-salud="' . esc_url($url) . '"'
            . ' data-pl-pop="tarjeta" aria-label="' . esc_attr(sprintf(__('%s: ver su tarjeta', 'sticpa'), $persona['name']));
        $flecha = '<span class="pl-detail pl-detail--static">' . sticpa_pl_icon('info') . '</span>';
    }
    return '<div class="pl-rowwrap pl-rowstatic' . $tap . '">' . sticpa_pl_avatar_html($persona, true)
        . '<span class="pl-row-body"><span class="pl-name">' . esc_html($persona['name']) . '</span></span>' . $flecha . '</div>';
}

/**
 * Una pantalla con algo que solo se ve hoy: el service worker no la guarda
 * (`js/stic-pasar-lista-sw.js`), o seguiría en el móvil mañana.
 */
function sticpa_pl_no_guardar_html($ficha)
{
    return (is_array($ficha) && !empty($ficha['_temporal'])) ? '<span data-pl-no-guardar hidden></span>' : '';
}
