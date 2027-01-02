<?php
/**
 * EL FORMULARIO CON EL ASPECTO DEL FESTIVAL SAMUEL (2/1/2027).
 * ------------------------------------------------------------
 * Es el MISMO formulario que el de cualquier evento (stic-externos.php +
 * stic-formulario-evento.php): mismas preguntas, mismas comprobaciones y mismo
 * guardado en el CRM. Aquí solo se viste a la manera del Samuel y se parte en
 * pasos. Se enciende con `"aspecto": "samuel"` en la configuración publicada
 * desde Comunica Tools. El lema, las fechas y el lugar salen del evento.
 *
 * Los pasos los monta el script sobre el mismo HTML: sin JavaScript sale el
 * formulario entero, de una vez.
 *
 * CON EL DNI BASTA (propietario, 2/1/2027): a quien ya está en Comunica se le
 * enseña lo justo, tapado, y no tiene que escribir nada. Solo si quiere
 * comprobar o cambiar sus datos se le pide además la fecha de nacimiento. La
 * página es pública: las búsquedas y las fechas falladas tienen tope, y «no
 * existe» y «la fecha no es esa» contestan igual. La ficha no se toca: se usa
 * para apuntarle, y lo que cambie queda apuntado en su inscripción.
 */

if (!defined('ABSPATH')) {
    exit;
}

function sticpa_samuel_es($cfg)
{
    return is_array($cfg) && ($cfg['aspecto'] ?? '') === 'samuel';
}

/** Va dentro de un iframe de la web del festival: solo ella (y la nuestra) pueden enmarcarlo. */
function sticpa_samuel_cabeceras()
{
    $quien = apply_filters('sticpa_samuel_marcos', "'self' https://festivalsamuel.com https://www.festivalsamuel.com");
    header('Content-Security-Policy: frame-ancestors ' . $quien);
}

function sticpa_samuel_asset($fichero)
{
    $ruta = 'assets/samuel/' . $fichero;
    return function_exists('plugins_url') ? plugins_url($ruta, dirname(__DIR__) . '/sinergiacrm-private-area.php') : $ruta;
}

/* ============================================================================
 *  Quien ya está en Comunica
 * ========================================================================== */

/**
 * La ficha con ese documento, o null. Con `$birth` (para comprobar o cambiar sus
 * datos) tiene que ser además la de esa fecha de nacimiento. Cada IP tiene un
 * tope de búsquedas y cada documento, de fechas falladas.
 */
function sticpa_samuel_buscar($objSCP, $doc, $birth = null)
{
    if ($doc === '' || $birth === '' || !sticpa_dni_es_plausible($doc)) {
        return null;
    }
    $porDoc = 'sticpa_sam_doc_' . md5($doc);
    if ($birth !== null && (int) get_transient($porDoc) >= 8) {
        return null;
    }
    $ip = sticpa_ext_ip_key();
    if ($ip !== '') {
        $van = (int) get_transient($ip . '_sam');
        if ($van >= 100) {
            return null;
        }
        set_transient($ip . '_sam', $van + 1, HOUR_IN_SECONDS);
    }
    $found = sticpa_ext_find($objSCP, $doc);
    if ($found === null) {
        return null;
    }
    usort($found, function ($a, $b) {
        return (int) $a['external'] - (int) $b['external'];
    });
    foreach ($found as $m) {
        $f = sticpa_fev_ficha($objSCP, $m['id'], array('first_name', 'last_name', 'birthdate', 'email1', 'phone_mobile', 'assigned_user_id'));
        if ($f !== null && ($birth === null || substr($f['birthdate'], 0, 10) === $birth)) {
            return $f;
        }
    }
    if ($birth !== null) {
        set_transient($porDoc, (int) get_transient($porDoc) + 1, HOUR_IN_SECONDS);
    }
    return null;
}

/** 'menor', 'adulto' o '' (su ficha no tiene fecha de nacimiento): lo único que se dice de su edad. */
function sticpa_samuel_edad(array $f)
{
    $b = substr((string) ($f['birthdate'] ?? ''), 0, 10);
    $a = preg_match('/^\d{4}-\d{2}-\d{2}$/', $b) ? sticpa_ext_age($b, sticpa_ext_madrid_now()[0]) : -1;
    return $a < 0 || $a > 110 ? '' : ($a < 18 ? 'menor' : 'adulto');
}

/** Lo entero, solo tras acertar su fecha de nacimiento: para comprobarlo o cambiarlo. */
function sticpa_samuel_datos(array $f)
{
    return array('nombre' => trim($f['first_name'] . ' ' . $f['last_name']),
        'p_email' => is_email($f['email1']) ? $f['email1'] : '', 'p_phone' => sticpa_ext_phone($f['phone_mobile']));
}

/** Lo que se enseña de una ficha: lo justo para reconocerse. */
function sticpa_samuel_mascara(array $f)
{
    $corta = function ($s, $n) {
        return function_exists('mb_substr') ? mb_substr($s, 0, $n, 'UTF-8') : substr($s, 0, $n);
    };
    $apellidos = array();
    foreach (preg_split('/\s+/u', trim($f['last_name']), -1, PREG_SPLIT_NO_EMPTY) as $p) {
        $apellidos[] = $corta($p, 3) . '•••';
    }
    $correo = '';
    if (is_email($f['email1'])) {
        list($local, $dominio) = explode('@', $f['email1'], 2);
        $correo = $corta($local, 3) . '••••@' . $dominio;
    }
    $cifras = preg_replace('/\D/', '', $f['phone_mobile']);
    $movil = strlen($cifras) >= 9 ? substr($cifras, -9, 1) . '•• ••• ' . substr($cifras, -3) : '';
    $mcm = sticpa_ext_mcms()[sticpa_ext_mcm_of($f['assigned_user_id'])][0] ?? '';

    $filas = array(array('Nombre', trim($f['first_name'] . ' ' . implode(' ', $apellidos))));
    foreach (array('Correo' => $correo, 'Móvil' => $movil, 'MCM Local' => preg_replace('/^MCM /', '', $mcm)) as $et => $v) {
        if ($v !== '') {
            $filas[] = array($et, $v);
        }
    }
    return array('nombre' => $f['first_name'], 'filas' => $filas, 'correo' => $correo !== '', 'movil' => $movil !== '',
        'edad' => sticpa_samuel_edad($f));
}

/**
 * Lo que no ha tenido que escribir, puesto desde su ficha, SOLO para comprobar
 * y guardar: a la página no vuelve (`[datos, lo tapado | null]`).
 */
function sticpa_samuel_completar($objSCP, array $in)
{
    $g = function ($k) use ($in) {
        return isset($in[$k]) && !is_array($in[$k]) ? trim((string) $in[$k]) : '';
    };
    $f = sticpa_samuel_buscar($objSCP, sticpa_dni_normalize($g('p_doc')));
    if ($f === null) {
        return array($in, null);
    }
    $in['p_first'] = $f['first_name'];
    $in['p_last'] = $f['last_name'];
    $in['p_mcm'] = sticpa_ext_mcm_of($f['assigned_user_id']);
    // La fecha de su ficha manda. Si no la tiene, vale la que haya escrito.
    if (sticpa_samuel_edad($f) !== '') {
        list($in['p_by'], $in['p_bm'], $in['p_bd']) = explode('-', substr($f['birthdate'], 0, 10));
        unset($in['p_birth']);
    }
    // Si ha escrito un correo o un móvil nuevos, mandan: saldrán como «distinto de su ficha».
    foreach (array('p_email' => is_email($f['email1']) ? $f['email1'] : '', 'p_phone' => sticpa_ext_phone($f['phone_mobile'])) as $k => $v) {
        if ($g($k) === '') {
            $in[$k] = $v;
        }
    }
    return array($in, sticpa_samuel_mascara($f));
}

/** Las preguntas del script: «¿está este DNI?» (`buscar`) y «¿es este su nacimiento?» (`ver`). */
function sticpa_samuel_responde($objSCP, array $event, array $in)
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $g = function ($k) use ($in) {
        return isset($in[$k]) && !is_array($in[$k]) ? trim((string) $in[$k]) : '';
    };
    $ver = $g('accion') === 'ver';
    $f = null;
    if (wp_verify_nonce($g('_n'), 'sticpa_ext_' . $event['id'])) {
        $nacio = $ver ? sticpa_ext_birth_from($g('p_bd'), $g('p_bm'), $g('p_by')) : null;
        $f = sticpa_samuel_buscar($objSCP, sticpa_dni_normalize($g('p_doc')), $nacio);
    }
    echo wp_json_encode($ver
        ? array('datos' => $f === null ? null : sticpa_samuel_datos($f))
        : array('conocido' => $f === null ? null : sticpa_samuel_mascara($f)));
}

/* ============================================================================
 *  La página
 * ========================================================================== */

/** El pez del Samuel: dos trazos que se cruzan en la cola. */
function sticpa_samuel_pez($clase, $grosor)
{
    return '<svg viewBox="0 0 200 90" class="' . $clase . '" aria-hidden="true" focusable="false">'
        . '<path class="traza" pathLength="1" d="M8 45C50 0 125 5 190 76" fill="none" stroke="#fff" stroke-width="' . (int) $grosor . '" stroke-linecap="round"/>'
        . '<path class="traza b" pathLength="1" d="M8 45C50 90 125 85 190 14" fill="none" stroke="#fff" stroke-width="' . (int) $grosor . '" stroke-linecap="round"/></svg>';
}

function sticpa_samuel_documento($titulo, $cuerpo, array $atributos = array())
{
    $attr = '';
    foreach ($atributos as $k => $v) {
        $attr .= ' ' . $k . '="' . esc_attr($v) . '"';
    }
    return '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
        . '<meta name="color-scheme" content="dark"><meta name="robots" content="noindex,nofollow">'
        . '<title>' . esc_html($titulo) . '</title>'
        . '<style>' . sticpa_samuel_css() . '</style></head>'
        . '<body class="samuel"' . $attr . '><div class="cielo" aria-hidden="true"><div class="luz"></div></div>'
        . '<div class="samuel-app mcm-ext">' . $cuerpo . '</div></body></html>';
}

function sticpa_samuel_logo()
{
    return '<img class="s-logo" src="' . esc_url(sticpa_samuel_asset('logo.webp')) . '" alt="Festival Vocacional Samuel" width="537" height="200">';
}

/** Antes del día de apertura. */
function sticpa_samuel_pronto_html(array $view, $desde)
{
    $dia = ($ts = strtotime($desde)) ? date_i18n('j \d\e F', $ts) : '';
    return sticpa_samuel_documento('Inscripción · ' . $view['titulo'],
        '<main class="s-main"><div class="s-portada">' . sticpa_samuel_logo()
        . '<div class="s-flota">' . sticpa_samuel_pez('s-pezgrande', 5) . '</div>'
        . '<h1>' . esc_html($view['lema'] !== '' ? $view['lema'] : $view['titulo']) . '</h1>'
        . '<p class="s-cuando">La inscripción abre el ' . esc_html($dia) . '</p></div></main>');
}

function sticpa_samuel_page_html(array $event, array $view, array $state)
{
    $titulo = 'Inscripción · ' . $view['titulo'];
    $lema = $view['lema'] !== '' ? $view['lema'] : $view['titulo'];
    $datos = implode('<br>', array_map('esc_html', array_filter(array(ucfirst($view['fechas']), $view['lugar']))));
    $cfg = $state['cfg'];

    if (!empty($state['solo_pago'])) {
        return sticpa_samuel_documento($titulo, '<main class="s-main"><div class="s-fin">'
            . '<div class="s-sube">' . sticpa_samuel_pez('', 8) . '</div><h2>Tu pago</h2>'
            . '<p class="s-sub">' . esc_html($view['titulo']) . '</p>' . $state['pagar'] . '</div></main>');
    }
    if ($state['done']) {
        $filas = '';
        foreach (array('Cuándo' => ucfirst($view['fechas']), 'Dónde' => $view['lugar'], 'Precio' => $view['precio']) as $k => $v) {
            if ($v !== '') {
                $filas .= '<span>' . $k . '</span><span>' . esc_html($v) . '</span>';
            }
        }
        return sticpa_samuel_documento($titulo, '<main class="s-main"><div class="s-fin" role="status">'
            . '<div class="s-sube">' . sticpa_samuel_pez('', 8) . '</div>'
            . '<h2>¡Estás dentro!</h2>'
            . '<p class="s-sub">' . (empty($state['inside']) ? 'Ya tenemos tus datos.' : 'Te hemos apuntado con tu ficha de Comunica.')
            . (empty($state['menor']) ? '' : ' Como eres menor, a tu familia le llegará la autorización para firmarla.') . '</p>'
            . '<div class="s-entrada"><div class="s-entrada-cabeza"><b>' . esc_html($lema) . '</b><span>' . esc_html($view['titulo']) . '</span></div>'
            . ($filas !== '' ? '<div class="s-entrada-datos">' . $filas . '</div>' : '') . '</div>'
            . (isset($state['pagar']) ? $state['pagar'] : '')
            . ($cfg['textos']['final'] !== '' ? '<p class="s-nota">' . nl2br(esc_html($cfg['textos']['final'])) . '</p>' : '')
            . '<a class="s-boton s-boton--hueco" href="' . esc_url(sticpa_ext_url($event['id'])) . '">Apuntar a otra persona</a>'
            . '</div></main>');
    }

    $portada = '<section class="s-portada paso-portada">' . sticpa_samuel_logo()
        . '<div class="s-flota">' . sticpa_samuel_pez('s-pezgrande', 5) . '</div>'
        . '<h1>' . esc_html($lema) . '</h1>'
        . ($datos !== '' ? '<p class="s-cuando">' . $datos . '</p>' : '')
        . ($cfg['textos']['intro'] !== '' ? '<p class="s-sub">' . nl2br(esc_html($cfg['textos']['intro'])) . '</p>' : '')
        . '<a class="s-boton" href="#ext-form" data-empezar>Me apunto</a></section>';

    $cabeza = '<header class="s-top"><button type="button" class="s-atras" hidden>'
        . '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg>Atrás</button>'
        . '<div class="s-agua" role="progressbar" aria-label="Progreso" aria-valuemin="0" aria-valuemax="100" hidden><div class="s-via"></div><div class="s-avance"></div>'
        . '<svg viewBox="0 0 200 90" aria-hidden="true"><path d="M8 45C50 0 125 5 190 76M8 45C50 90 125 85 190 14" fill="none" stroke="#fff" stroke-width="15" stroke-linecap="round"/></svg></div></header>';

    $conocido = !empty($state['conocido']) ? array('data-conocido' => wp_json_encode($state['conocido'])) : array();
    return sticpa_samuel_documento($titulo,
        $cabeza . '<main class="s-main">' . $portada . sticpa_ext_form_html($event, $view, $state)
        . '<div class="s-buscando" role="status">' . sticpa_samuel_pez('', 7) . '<p>Buscándote…</p></div></main>'
        . '<script>' . sticpa_samuel_js() . '</script>',
        $conocido);
}

/** El estilo. Propio de arriba abajo: aquí no entra el CSS de Comunica. */
function sticpa_samuel_css()
{
    $fuentes = '';
    foreach (array(array('Poppins', 400, 'normal', 'poppins-400'), array('Poppins', 500, 'normal', 'poppins-500'),
        array('Poppins', 600, 'normal', 'poppins-600'), array('Playfair', 700, 'italic', 'playfair-700i'),
        array('Playfair', 800, 'normal', 'playfair-800')) as $f) {
        $fuentes .= '@font-face{font-family:"S ' . $f[0] . '";font-weight:' . $f[1] . ';font-style:' . $f[2]
            . ';font-display:swap;src:url("' . esc_url(sticpa_samuel_asset($f[3] . '.woff2')) . '") format("woff2")}';
    }
    return $fuentes . <<<'CSS'
:root{--noche:#081b31;--fondo:#0e3358;--azul:#1b6fae;--verde:#75d69c;--alba:#ffdf9e;--tinta:#0b2440;--suave:rgba(255,255,255,.74);--linea:rgba(255,255,255,.22);--cristal:rgba(255,255,255,.09);--mal:#ffb1a8;--p:0}
*{box-sizing:border-box;margin:0;padding:0}
html,body{height:100%}
body.samuel{font:400 16px/1.55 "S Poppins",system-ui,sans-serif;color:#fff;background:var(--noche);-webkit-tap-highlight-color:transparent}
body.con-pasos{overflow:hidden}
[hidden]{display:none!important}
h1,h2{font-family:"S Playfair",Georgia,serif;font-weight:800;line-height:1.08;text-wrap:balance}
h2{font-size:clamp(28px,8vw,36px)}
a{color:var(--verde)}

/* El cielo: la luz «de lo alto» crece según avanzas (--p va de 0 a 1) */
.cielo{position:fixed;inset:0;background:linear-gradient(180deg,#14466f 0%,var(--fondo) 42%,var(--noche) 100%);overflow:hidden}
.luz{position:absolute;left:50%;top:-52vmax;width:120vmax;height:100vmax;transform:translateX(-50%) scale(calc(.75 + var(--p)*.55));background:radial-gradient(closest-side,rgba(255,223,158,.62),rgba(117,214,156,.16) 45%,transparent 72%);opacity:calc(.35 + var(--p)*.65);transition:opacity 1.1s,transform 1.1s}
.samuel-app{position:relative;display:flex;flex-direction:column;min-height:100%;max-width:520px;margin:0 auto}
.con-pasos .samuel-app{height:100%;min-height:0}
.s-top{padding:calc(6px + env(safe-area-inset-top)) 20px 0;min-height:70px;display:none}
.con-pasos .s-top{display:block}
.s-atras{display:flex;align-items:center;gap:6px;min-height:44px;padding-right:12px;background:none;border:0;color:#fff;font:500 14px "S Poppins",sans-serif;cursor:pointer}
.s-agua{position:relative;height:18px}
.s-via,.s-avance{position:absolute;left:0;top:8px;height:2px;border-radius:2px;background:var(--linea);width:100%}
.s-avance{background:var(--verde);width:calc(var(--p)*100%);transition:width .7s cubic-bezier(.22,1,.36,1)}
.s-agua svg{position:absolute;top:1px;left:calc(var(--p)*(100% - 34px));width:34px;height:16px;transition:left .7s cubic-bezier(.22,1,.36,1);animation:nada 1.8s ease-in-out infinite}
@keyframes nada{0%,100%{rotate:-5deg}50%{rotate:5deg}}
.s-main{flex:1;min-height:0;padding:16px 20px calc(40px + env(safe-area-inset-bottom))}
.con-pasos .s-main{overflow-y:auto;overflow-x:hidden}

/* Portada y final */
.s-portada,.s-fin{display:flex;flex-direction:column;align-items:center;text-align:center}
.s-logo{width:min(250px,66vw);height:auto;margin-top:2vh}
.s-pezgrande{width:min(300px,78vw);margin:4vh 0 2vh;overflow:visible}
.s-portada h1{font-size:clamp(46px,14vw,66px);font-style:italic;font-weight:700}
.s-cuando{font-weight:600;margin-top:14px}
.s-sub{color:var(--suave);margin-top:10px;text-wrap:pretty}
.s-portada .s-boton{max-width:300px}
.traza{stroke-dasharray:1;stroke-dashoffset:1;animation:dibuja 1.5s .25s cubic-bezier(.65,0,.35,1) forwards}
.traza.b{animation-delay:.55s}
@keyframes dibuja{to{stroke-dashoffset:0}}
.s-flota{animation:flota 5s ease-in-out infinite}
@keyframes flota{0%,100%{translate:0 0;rotate:-2deg}50%{translate:0 -10px;rotate:2deg}}
.s-sube{height:150px;display:flex;justify-content:center;align-items:center;margin-bottom:14px}
.s-sube svg{width:150px;overflow:visible;animation:asciende 1.5s .1s cubic-bezier(.22,1,.36,1) both}
@keyframes asciende{from{transform:translateY(120px) rotate(-70deg);opacity:0}60%{opacity:1}to{transform:translateY(0) rotate(-22deg)}}
.s-entrada{width:100%;margin-top:24px;background:#fff;color:var(--tinta);border-radius:22px;text-align:left;overflow:hidden;box-shadow:0 20px 50px rgba(0,0,0,.35)}
.s-entrada-cabeza{background:var(--azul);color:#fff;padding:16px 20px}
.s-entrada-cabeza b{display:block;font:italic 700 26px/1.2 "S Playfair",Georgia,serif}
.s-entrada-cabeza span{font-size:13px}
.s-entrada-datos{display:grid;grid-template-columns:auto 1fr;gap:6px 14px;padding:16px 20px;border-top:2px dashed #c7d6e6;font-size:14px}
.s-entrada-datos span:nth-child(odd){color:#52677f}
.s-entrada-datos span:nth-child(even){font-weight:600;text-align:right}
.s-nota{margin-top:16px;font-size:14px;color:var(--suave);text-wrap:pretty}
.s-fin .helper-text{margin-top:16px;font-size:14px;color:var(--suave);text-wrap:pretty}
.s-fin .helper-text b{color:#fff}
.s-fin .ext-pagar{width:100%}

/* Botones */
.s-boton,.primary-button{display:flex;align-items:center;justify-content:center;width:100%;min-height:54px;margin-top:26px;border:0;border-radius:99px;background:#fff;color:var(--tinta);font:600 17px "S Poppins",sans-serif;text-decoration:none;cursor:pointer;box-shadow:0 8px 28px rgba(0,0,0,.25);transition:transform .15s,opacity .2s}
.s-boton:active,.primary-button:active{transform:scale(.97)}
.s-boton--hueco{background:transparent;color:#fff;border:1.5px solid var(--linea);box-shadow:none;margin-top:16px}
.primary-button.is-loading{opacity:.6}
.s-enlace{background:none;border:0;color:var(--verde);font:500 14px "S Poppins",sans-serif;text-decoration:underline;min-height:44px;cursor:pointer}

/* Campos */
.ext-hp{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}
.form-grid{display:grid;grid-template-columns:minmax(0,1fr);gap:18px}
.field{min-width:0}
.field>label,.ext-label{display:block;font-weight:500;font-size:15px;margin-bottom:6px}
input[type=text],input[type=email],input[type=tel],select,textarea{width:100%;background:var(--cristal);border:1.5px solid var(--linea);border-radius:16px;color:#fff;font:500 18px "S Poppins",sans-serif;padding:13px 16px;outline:0;transition:border-color .2s,background-color .2s}
input:focus,select:focus,textarea:focus{border-color:var(--verde);background-color:rgba(255,255,255,.14)}
input::placeholder,textarea::placeholder{color:rgba(255,255,255,.4);font-weight:400}
select{appearance:none;-webkit-appearance:none;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='9'%3E%3Cpath d='M1 1l6 6 6-6' fill='none' stroke='white' stroke-width='2'/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 16px center;padding-right:40px}
select option{color:var(--tinta)}
textarea{resize:vertical;min-height:92px;font-size:16px}
.birthdate-grid{display:grid;grid-template-columns:1fr 1fr 1.5fr;gap:10px}
.birthdate-grid input{text-align:center}
.option-grid{display:flex;flex-wrap:wrap;gap:10px}
.option-card{position:relative;display:flex;flex-direction:column;justify-content:center;min-height:46px;padding:10px 20px;border-radius:24px;border:1.5px solid var(--linea);background:var(--cristal);font-weight:500;font-size:15px;cursor:pointer;transition:transform .15s,background-color .2s,color .2s,border-color .2s}
.option-card:active{transform:scale(.95)}
.option-card input{position:absolute;opacity:0;width:1px;height:1px}
.option-card:has(input:checked){background:#fff;color:var(--tinta);border-color:#fff}
.option-card:has(input:focus-visible){outline:2px solid var(--alba);outline-offset:2px}
.option-desc{font-weight:400;font-size:13px;opacity:.8}
.ext-pago{flex-direction:column}
.ext-pago .option-card{padding:14px 18px;border-radius:20px}
.checkbox-field{display:flex;gap:12px;align-items:flex-start;margin-top:18px;font-size:14px;cursor:pointer}
.checkbox-field input{width:24px;height:24px;flex:none;accent-color:var(--verde)}
.required{color:var(--verde);margin-left:2px}
.s-opcional .required{display:none}
.s-tapado{display:none!important}
.optional-tag{margin-left:6px;font-weight:400;font-size:12px;color:var(--suave)}
.helper-text,.ext-err{margin-top:8px;font-size:13px;color:var(--suave)}
.ext-err{color:#ffd0d0;font-size:14px}
.is-invalid,.option-grid.is-invalid .option-card{border-color:var(--mal)}
.option-grid.is-invalid{border:0}
.status-alert{margin:0 0 16px;padding:12px 16px;border-radius:16px;border:1.5px solid var(--mal);font-size:14px}
.ext-sub{display:grid;gap:14px;margin-top:14px}
.form-grid>.ext-sub{margin-top:0}
html.ext-js .ext-sub:not(.is-abierto){display:none}
.ext-h3{font-size:16px}
.ext-dentro{display:flex;gap:10px;align-items:flex-start;padding:12px 16px;border-radius:16px;background:var(--cristal);font-size:14px;margin-bottom:16px}
.ext-dentro b{font-size:18px}
.evento-icono{display:none}
.ext-tallas{display:grid;grid-template-columns:repeat(4,minmax(0,1fr))}
.ext-tallas .option-card{align-items:center;padding:10px 4px}
.helper-text+.form-grid{margin-top:16px}
.s-cambios{display:flex;flex-wrap:wrap;gap:0 24px}
.con-pasos [data-paso=dni] label[for=p_doc]{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}
.ext-solo-sin-js{display:none}
.actions{margin-top:0}

/* Sin JavaScript, todo seguido; con pasos, uno cada vez */
.section{margin-top:30px}
.section-header{font-weight:600;font-size:19px;margin-bottom:12px}
.section-number{display:none}
.con-pasos .ext-head,.con-pasos .section.vacia,.con-pasos .section-header,.con-pasos #ext-form>.actions{display:none}
.con-pasos .section{margin-top:0}
.con-pasos .paso,.con-pasos .paso-portada{display:none}
.con-pasos .paso.on,.con-pasos .paso-portada.on{animation:sube .5s cubic-bezier(.22,1,.36,1) both}
.con-pasos .paso.on{display:block}
.con-pasos .paso-portada.on{display:flex}
.paso-titulo{margin-bottom:20px}
.paso-campos>*+*{margin-top:18px}
@keyframes sube{from{opacity:0;transform:translateY(26px)}}

/* El pez del DNI */
.s-pez{position:relative;margin:8px -6px 0}
.s-pez svg{display:block;width:100%;height:auto;overflow:visible}
.s-pez input[type=text]{position:absolute;left:8%;width:66%;top:50%;translate:0 -50%;background:none;border:0;text-align:center;font-size:clamp(23px,7vw,31px);font-weight:600;letter-spacing:.05em;text-transform:uppercase;padding:8px 0}
.s-pez input[type=text]:focus{background:none}
.s-pez .sombra{fill:none;stroke-linecap:round;stroke:var(--linea);stroke-width:5}
.s-pez:focus-within .sombra{stroke:rgba(255,223,158,.55)}
.s-pez .tinta{fill:none;stroke-linecap:round;stroke:#fff;stroke-width:7;stroke-dasharray:1;stroke-dashoffset:1;transition:stroke-dashoffset .35s cubic-bezier(.22,1,.36,1),stroke .3s}
.s-pez.bien .tinta{stroke:var(--verde)}
.s-pez.bien{animation:salta .7s cubic-bezier(.22,1,.36,1)}
.s-pez.mal .tinta{stroke:var(--mal)}
@keyframes salta{40%{transform:translateX(12px) scale(1.035)}}

/* Quien ya está y el repaso */
.s-filas{border-top:1px solid var(--linea)}
.s-fila{display:flex;justify-content:space-between;gap:14px;padding:12px 0;border-bottom:1px solid var(--linea);font-size:14px}
.s-fila>span:first-child{color:var(--suave);max-width:50%}
.s-fila>span:last-child{text-align:right;font-weight:500;overflow-wrap:anywhere}
.s-fila button{background:none;border:0;color:var(--verde);font:500 13px "S Poppins",sans-serif;cursor:pointer;margin-left:10px;min-height:24px}
.s-buscando{display:none;text-align:center;padding-top:12vh}
.s-buscando svg{width:170px;overflow:visible;animation:cruza 1.5s cubic-bezier(.45,0,.55,1) infinite}
.s-buscando .traza{animation:none;stroke-dashoffset:0}
@keyframes cruza{0%{transform:translateX(-90px);opacity:0}25%,75%{opacity:1}100%{transform:translateX(90px);opacity:0}}
.buscando .s-buscando{display:block}
.buscando #ext-form{display:none}

button:focus-visible,a:focus-visible,input:focus-visible,select:focus-visible,textarea:focus-visible{outline:2px solid var(--alba);outline-offset:2px}
.s-pez input:focus-visible{outline:none}
@media (max-height:700px){.s-top{min-height:62px}.s-main{padding-top:8px}.s-logo{width:min(180px,46vw);margin-top:0}.s-pezgrande{width:min(190px,48vw);margin:1vh 0}.s-portada h1{font-size:40px}.s-cuando{margin-top:8px}.s-portada .s-boton{margin-top:16px}}
@media (prefers-reduced-motion:reduce){*,*::before,*::after{animation-duration:.01ms!important;animation-delay:0s!important;animation-iteration-count:1!important;transition-duration:.01ms!important}}
CSS;
}

/** Los pasos. Mueve los campos del formulario de siempre; no crea ninguno que se envíe salvo `p_conocido`. */
function sticpa_samuel_js()
{
    return <<<'JS'
(function(){
var d=document,b=d.body,f=d.getElementById('ext-form');
if(!f)return;
var main=d.querySelector('.s-main'),portada=d.querySelector('.paso-portada'),atras=d.querySelector('.s-atras'),agua=d.querySelector('.s-agua');
var pasos=[],actual=null,conocido=null,buscado='',volver=false,comprueba=null,puestos=[];
function $(id){return d.getElementById(id)}
function el(t,c,txt){var e=d.createElement(t);if(c)e.className=c;if(txt!=null)e.textContent=txt;return e}
function todos(sel,en){return Array.prototype.slice.call((en||f).querySelectorAll(sel))}
function campo(id){var c=$(id)||f.querySelector('[name="'+id+'"]');return c?c.closest('.field'):null}
function val(id){var c=$(id);return c?c.value.trim():''}

function paso(nombre,titulo,nodos){
  nodos=nodos.filter(Boolean);
  if(!nodos.length)return null;
  var p=el('div','paso');p.setAttribute('data-paso',nombre);
  p.appendChild(el('h2','paso-titulo',titulo));
  var g=el('div','paso-campos');nodos.forEach(function(n){g.appendChild(n)});p.appendChild(g);
  if(nombre!=='fin'){var bt=el('button','s-boton','Continuar');bt.type='button';bt.setAttribute('data-sigue','');p.appendChild(bt)}
  pasos.push(p);f.appendChild(p);return p;
}
function seccion(id){var s=$('ext-'+id);if(s)s.setAttribute('data-seccion','');return s}

/* El DNI, dentro del pez */
var doc=$('p_doc'),pez=el('div','s-pez');
pez.innerHTML='<svg viewBox="0 0 360 150" aria-hidden="true"><path class="sombra" d="M12 75C80 0 240 0 340 128"/><path class="sombra" d="M12 75C80 150 240 150 340 22"/><path class="tinta" pathLength="1" d="M12 75C80 0 240 0 340 128"/><path class="tinta" pathLength="1" d="M12 75C80 150 240 150 340 22"/></svg>';
doc.parentNode.insertBefore(pez,doc);pez.appendChild(doc);doc.setAttribute('placeholder','12345678Z');
function letraBien(v){var m=v.match(/^([XYZ]|\d)(\d{7})([A-Z])$/);if(!m)return null;var n='XYZ'.indexOf(m[1]);return 'TRWAGMYFPDXBNJZSQVHLCKE'.charAt(+((n<0?m[1]:n)+m[2])%23)===m[3]}
function limpio(v){return v.toUpperCase().replace(/[\s.\-\/]/g,'')}
function pintaPez(){var v=limpio(doc.value),r=letraBien(v);
  todos('.tinta',pez).forEach(function(t){t.style.strokeDashoffset=1-Math.min(v.length/9,1)});
  pez.classList.toggle('bien',r===true);pez.classList.toggle('mal',r===false)}
doc.addEventListener('input',pintaPez);

var s1=d.querySelector('[aria-labelledby="ext-s1"]'),s3=d.querySelector('[aria-labelledby="ext-s3"]');
var nacio=campo('p_bd'),nota=el('p','helper-text','¿Formas parte del Movimiento Consolación para el Mundo y estás en Comunica? Entonces ya tenemos tus datos.');
paso('dni','¿Cuál es tu DNI?',[campo('p_doc'),nota]);
var filas=el('div');
paso('hola','¡Hola!',[filas]);
paso('quien','¿Quién eres?',[campo('p_first'),campo('p_last'),nacio]);
var movil=campo('p_phone'),correo=campo('p_email');
paso('contacto','¿Cómo te avisamos?',[movil,correo,campo('p_mcm')]);
paso('cole','En el cole',[seccion('cole')]);
paso('direccion','¿Dónde vives?',[seccion('direccion')]);
paso('familia','Tu familia',[seccion('tutor')]);

/* Las preguntas del evento, de tres en tres; las que cuelgan de otra van con ella */
var grupos=[],lote=[campo('p_gender'),campo('x_talla')].filter(Boolean),cuenta=lote.length,propias=$('ext-propias');
if(propias){todos('.form-grid>*',propias).forEach(function(n){
  if(n.parentNode!==propias.querySelector('.form-grid'))return;
  var cuelga=n.hasAttribute('data-cuando');
  if(!cuelga&&cuenta>=3){grupos.push(lote);lote=[];cuenta=0}
  lote.push(n);if(!cuelga)cuenta++;
});propias.classList.add('vacia')}
if(lote.length)grupos.push(lote);
var titulos=['Tu Samuel','Un par de cosas','Y lo más importante','Ya casi'];
grupos.forEach(function(g,i){var caja=el('div','form-grid');g.forEach(function(n){caja.appendChild(n)});paso('samuel'+i,titulos[Math.min(i,3)],[caja])});

paso('salud','Salud',[seccion('salud')]);
paso('autoriza','Autorizaciones',[seccion('autoriza')]);
paso('pago','El pago',[seccion('pago')]);
var resumen=el('div','s-filas');
paso('fin','¿Todo bien?',[resumen].concat(Array.prototype.slice.call(s3.querySelector('.section-body').children),[f.querySelector(':scope>.actions')]));
s1.classList.add('vacia');s3.classList.add('vacia');
var envia=$('ext-send');if(envia)envia.querySelector('.button-text').textContent='Apuntarme';

var marca=el('input');marca.type='hidden';marca.name='p_conocido';f.appendChild(marca);

/* Quien ya está en Comunica no escribe sus datos */
function elPaso(n){return pasos.filter(function(p){return p.getAttribute('data-paso')===n})[0]}
function esconde(n){return n.hasAttribute('data-adulto')&&!(edad()>=18)}
function pide(datos){
  var fd=new FormData();
  Object.keys(datos).forEach(function(k){fd.append(k,datos[k])});
  fd.append('_n',f.querySelector('[name="_n"]').value);
  return fetch(f.getAttribute('action'),{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()});
}
function pon(c){
  /* Lo que se trajo de la ficha de otro DNI no puede quedarse en el formulario */
  puestos.forEach(function(i){i.value=''});puestos=[];
  conocido=c||null;marca.value=conocido?'1':'';comprueba=null;
  if(conocido&&conocido.edad)f.setAttribute('data-edad',conocido.edad==='menor'?'17':'18');else f.removeAttribute('data-edad');
  f.dispatchEvent(new Event('ext-edad'));
  var hola=elPaso('hola'),enContacto=elPaso('contacto'),contacto=movil&&movil.closest('.paso');
  [movil,correo].forEach(function(n,i){if(!n)return;n.hidden=esconde(n);n.classList.remove('s-opcional','s-tapado');if(contacto!==enContacto){var g=enContacto.querySelector('.paso-campos');g.insertBefore(n,g.children[i]||null)}});
  nacio.hidden=false;elPaso('quien').querySelector('.paso-campos').appendChild(nacio);
  filas.innerHTML='';
  if(!conocido){return}
  hola.querySelector('.paso-titulo').textContent='¡Hola, '+conocido.nombre+'!';
  var lista=el('div','s-filas');
  function pinta(){lista.innerHTML='';conocido.filas.forEach(function(r){var x=el('div','s-fila');x.appendChild(el('span',null,r[0]));x.appendChild(el('span',null,r[1]));lista.appendChild(x)})}
  pinta();filas.appendChild(lista);
  filas.appendChild(el('p','helper-text','Formas parte del Movimiento Consolación para el Mundo y estás en Comunica, por eso tenemos tus datos.'));
  var nuevos=el('div','form-grid');filas.appendChild(nuevos);
  /* Sin fecha en su ficha, se pide aquí; con ella, solo para comprobar o cambiar */
  nuevos.appendChild(nacio);nacio.hidden=!!conocido.edad;
  [[movil,conocido.movil],[correo,conocido.correo]].forEach(function(x){if(!x[0])return;nuevos.appendChild(x[0]);if(x[1]){x[0].classList.add('s-opcional');x[0].classList.toggle('s-tapado',!x[0].querySelector('input').value)}});
  var acciones=el('div','s-cambios');
  if(conocido.edad){
    var abre=el('button','s-enlace','Comprobar o cambiar mis datos'),ver=el('button','s-boton s-boton--hueco','Ver mis datos');
    abre.type=ver.type='button';ver.hidden=true;
    abre.addEventListener('click',function(){abre.hidden=true;ver.hidden=nacio.hidden=false;nuevos.appendChild(ver);
      comprueba=function(){comprobar(ver,function(datos){
        conocido.filas=[['Nombre',datos.nombre]].concat(conocido.filas.filter(function(r){return r[0]==='MCM Local'}));pinta();
        [movil,correo].forEach(function(n){if(!n)return;var i=n.querySelector('input');if(!i.value&&datos[i.name]){i.value=datos[i.name];puestos.push(i)}n.classList.remove('s-opcional','s-tapado');n.hidden=esconde(n)});
        nacio.hidden=ver.hidden=true;comprueba=null;
      })};
      nacio.querySelector('input').focus();
    });
    ver.addEventListener('click',function(){if(comprueba)comprueba()});
    acciones.appendChild(abre);
  }
  var noSoy=el('button','s-enlace','No soy yo');noSoy.type='button';
  noSoy.addEventListener('click',function(){pon(null);buscado='';doc.value='';todos('input',nacio).forEach(function(i){i.value=''});pintaPez();ir(elPaso('dni'))});
  acciones.appendChild(noSoy);filas.appendChild(acciones);
}
function comprobar(boton,bien){
  limpiaErrores(nacio.parentNode);
  function mal(msg){var e=el('p','ext-err',msg);e.setAttribute('role','alert');nacio.appendChild(e)}
  if(tecleada()<0)return mal('Pon el día, el mes y el año.');
  boton.disabled=true;
  pide({accion:'ver',p_doc:val('p_doc'),p_bd:val('p_bd'),p_bm:val('p_bm'),p_by:val('p_by')})
    .then(function(j){boton.disabled=false;if(j&&j.datos)bien(j.datos);else mal('Esa fecha no coincide con tu ficha.')})
    .catch(function(){boton.disabled=false;mal('No se ha podido comprobar. Prueba otra vez.')});
}
function clave(){return limpio(val('p_doc'))}
function buscar(hecho){
  var k=clave();
  if(!k){pon(null);return hecho()}
  if(k===buscado)return hecho();
  b.classList.add('buscando');
  var desde=Date.now();
  function sigue(c){setTimeout(function(){b.classList.remove('buscando');pon(c);hecho()},Math.max(0,900-(Date.now()-desde)))}
  pide({accion:'buscar',p_doc:val('p_doc')}).then(function(j){buscado=k;sigue(j&&j.conocido)}).catch(function(){sigue(null)});
}

/* Por qué paso vas */
function activos(){return pasos.filter(function(p){
  var n=p.getAttribute('data-paso');
  if(n==='hola')return !!conocido;
  if(n==='quien'||n==='contacto')return !conocido;
  var s=p.querySelector('[data-seccion]');return !(s&&s.hidden);
})}
function ir(p){
  actual=p||null;
  pasos.forEach(function(x){x.classList.toggle('on',x===actual)});
  portada.classList.toggle('on',!actual);
  if(actual&&actual.getAttribute('data-paso')==='fin')repasa();
  if(actual&&actual.getAttribute('data-paso')==='contacto')actual.querySelector('.paso-titulo').textContent=(movil&&!movil.hidden)||(correo&&!correo.hidden)?'¿Cómo te avisamos?':'¿De dónde vienes?';
  var l=activos(),frac=actual?(l.indexOf(actual)+1)/(l.length+1):0;
  atras.hidden=agua.hidden=!actual;
  d.documentElement.style.setProperty('--p',frac.toFixed(3));agua.setAttribute('aria-valuenow',Math.round(frac*100));
  main.scrollTop=0;
}

/* Lo que falta en un paso, mirando las mismas marcas de obligatorio que ve la persona. El servidor vuelve a comprobarlo todo. */
function oculto(n,p){for(;n&&n!==p;n=n.parentNode){if(n.hidden)return true;if(n.classList.contains('ext-sub')&&!n.classList.contains('is-abierto'))return true}return false}
function edad(){if(conocido&&conocido.edad)return conocido.edad==='menor'?17:18;return tecleada()}
function tecleada(){var dd=+val('p_bd'),mm=+val('p_bm'),yy=val('p_by');if(!dd||!mm||yy.length!==4)return -1;var x=new Date(+yy,mm-1,dd);if(x.getMonth()!==mm-1||x.getDate()!==dd||x>new Date())return -1;return new Date().getFullYear()-yy}
function etiqueta(c){return c.querySelector(':scope>label,:scope>.ext-label')}
function control(c){return c.querySelector(':scope>input,:scope>select,:scope>textarea,:scope>.s-pez>input')}
function limpiaErrores(p){todos('.ext-err',p).forEach(function(x){x.remove()});todos('.is-invalid',p).forEach(function(x){x.classList.remove('is-invalid')})}
function falta(p){
  var primero=null;
  function mal(donde,nodo,msg){var e=el('p','ext-err',msg);e.setAttribute('role','alert');donde.appendChild(e);nodo.classList.add('is-invalid');primero=primero||nodo}
  limpiaErrores(p);
  todos('.field',p).forEach(function(c){
    if(oculto(c,p))return;
    var et=etiqueta(c),req=et&&et.querySelector('.required'),obligado=!!req&&!req.hidden&&!req.parentNode.hidden&&!c.classList.contains('s-opcional');
    if(c.querySelector('.birthdate-grid')){if(edad()<0)mal(c,c.querySelector('input'),'Pon el día, el mes y el año.');return}
    var radios=todos(':scope>.option-grid input[type=radio]',c);
    if(radios.length){
      var si=radios.filter(function(r){return r.checked})[0];
      if(obligado&&!si)mal(c,c.querySelector('.option-grid'),'Elige una opción.');
      var caja=c.querySelector(':scope>.ext-sub[data-si] textarea');
      if(caja&&si&&si.value==='1'&&!caja.value.trim())mal(c,caja,'Cuéntanos cuál.');
      return;
    }
    var i=control(c);if(!i)return;
    var v=i.value.trim();
    if(obligado&&!v)mal(c,i,i.tagName==='SELECT'?'Elige una opción.':'Falta este dato.');
    else if(v&&i.type==='email'&&!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v))mal(c,i,'Ese correo no parece completo.');
    else if(v&&/^(p_doc|t_doc|x_t2_doc)$/.test(i.id)&&letraBien(limpio(v))===false)mal(c,i,'Revisa el documento: la letra no cuadra.');
  });
  var sinDoc=$('x_sin_doc');
  if(p.contains(doc)&&!doc.value.trim()&&!(sinDoc&&sinDoc.checked)&&!p.querySelector('.ext-err'))mal(campo('p_doc'),doc,sinDoc?'Pon el documento o marca que no lo tiene.':'Pon tu DNI, NIE o pasaporte.');
  ['privacy','authorize'].forEach(function(id){var c=$(id);if(c&&p.contains(c)&&!oculto(c,p)&&!c.checked)mal(c.closest('label').parentNode,c,'Hace falta marcarlo.')});
  var ok=$('x_salud_ok');
  if(ok&&p.contains(ok)&&!ok.checked&&todos('textarea',p).some(function(t){return t.value.trim()&&!oculto(t,p)}))mal(ok.closest('label').parentNode,ok,'Para guardar los datos de salud hace falta que lo aceptes.');
  return primero;
}
function sigue(){
  var p=actual;if(!p)return;
  var mal=falta(p);
  if(mal){if(mal.focus&&mal.tagName!=='DIV')mal.focus({preventScroll:true});
    var e=p.querySelector('.ext-err');if(e){var s=e.getBoundingClientRect().bottom-main.getBoundingClientRect().bottom;if(s>0)main.scrollTop+=s+90}
    if(p.contains(doc)){pez.classList.remove('mal');void pez.offsetWidth;pez.classList.add('mal')}return}
  if(d.activeElement&&d.activeElement.blur)d.activeElement.blur();
  function avanza(){
    var l=activos();
    if(volver){var pend=l.filter(function(x){return x.getAttribute('data-paso')!=='fin'&&falta(x)})[0];if(pend)return ir(pend);volver=false;return ir(l[l.length-1])}
    ir(l[l.indexOf(p)+1]||p);
  }
  if(p.getAttribute('data-paso')==='dni')buscar(avanza);else avanza();
}

/* El repaso */
function lee(c){
  if(c.querySelector('.birthdate-grid'))return conocido&&conocido.edad?'':val('p_bd')+'/'+val('p_bm')+'/'+val('p_by');
  var r=c.querySelector(':scope>.option-grid input:checked');
  if(r){var t=r.parentNode.querySelector('.option-title').textContent,x=c.querySelector(':scope>.ext-sub textarea');return x&&r.value==='1'&&x.value.trim()?x.value.trim():t}
  var i=control(c);if(!i||!i.value.trim())return '';
  if(i.tagName==='SELECT')return i.options[i.selectedIndex].text;
  if(i.id==='x_iban')return '•••• '+i.value.replace(/\s/g,'').slice(-4);
  return i.value.trim();
}
function repasa(){
  resumen.innerHTML='';
  function fila(k,v,p){var x=el('div','s-fila');x.appendChild(el('span',null,k));var s=el('span',null,v),bt=el('button',null,'Cambiar');bt.type='button';bt.setAttribute('aria-label','Cambiar '+k);
    bt.addEventListener('click',function(){volver=true;ir(p)});s.appendChild(bt);x.appendChild(s);resumen.appendChild(x)}
  activos().forEach(function(p){
    var n=p.getAttribute('data-paso');if(n==='fin')return;
    if(n==='hola')fila('Nombre',conocido.filas[0][1],p);
    todos('.field',p).forEach(function(c){if(oculto(c,p))return;var v=lee(c),et=etiqueta(c);if(!v||!et)return;
      var k=et.cloneNode(true);todos('.required,.optional-tag',k).forEach(function(x){x.remove()});fila(k.textContent.trim(),v,p)});
  });
}

/* Al corregir, el aviso se va */
function corrige(e){var c=e.target.closest('.field,label.checkbox-field');if(!c)return;var caja=c.matches('label')?c.parentNode:c;todos(':scope>.ext-err',caja).forEach(function(x){x.remove()});todos('.is-invalid',c).forEach(function(x){x.classList.remove('is-invalid')});e.target.classList.remove('is-invalid')}
f.addEventListener('input',corrige);f.addEventListener('change',corrige);
d.querySelector('[data-empezar]').addEventListener('click',function(e){e.preventDefault();ir(activos()[0])});
atras.addEventListener('click',function(){if(b.classList.contains('buscando'))return;var l=activos();if(volver){volver=false;return ir(l[l.length-1])}ir(l[l.indexOf(actual)-1])});
f.addEventListener('click',function(e){if(e.target.closest('[data-sigue]'))sigue()});
f.addEventListener('keydown',function(e){var t=e.target;if(e.key!=='Enter'||t.tagName==='TEXTAREA'||t.tagName==='BUTTON'||t.tagName==='A')return;e.preventDefault();e.stopPropagation();if(comprueba&&nacio.contains(t))comprueba();else sigue()},true);
f.addEventListener('submit',function(e){
  var pend=activos().filter(function(x){return falta(x)})[0];
  if(pend){e.preventDefault();e.stopImmediatePropagation();volver=pend!==actual;ir(pend)}
},true);

b.classList.add('con-pasos');
if(b.getAttribute('data-conocido')){try{pon(JSON.parse(b.getAttribute('data-conocido')));buscado=clave()}catch(e){}}
pintaPez();
var error=f.querySelector('.ext-err,.is-invalid'),aviso=d.querySelector('.status-alert');
if(error){ir(activos().filter(function(p){return p.contains(error)})[0]||activos()[0])}
else if(aviso){ir(activos()[0])}
else ir(null);
})();
JS;
}
