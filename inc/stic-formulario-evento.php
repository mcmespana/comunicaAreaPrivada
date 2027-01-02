<?php
/**
 * EL FORMULARIO COMPLETO DE UN EVENTO — «modo evento» (24/12/2026).
 * ----------------------------------------------------------------
 * La página pública `/inscripcion-ext/?e=<id>` (inc/stic-externos.php) pide lo
 * justo. Para un campamento hace falta más: salud, autorizaciones, talla,
 * dirección, el pago. Qué se pregunta lo decide la coordinación en Comunica
 * Tools → Formularios, y se publica en un fichero de solo configuración:
 *
 *   crm_proxy_privado/formularios/evento-<id>.json
 *
 * Lo guarda `formulario_recoger.php` (repo comunicaFormularios), que ya lo valida
 * (`formularioErroresEvento()` en `formularios_motor/motor.php`). Si el fichero
 * no está, no vale o es de otra delegación, sale el formulario corto de siempre.
 *
 * Aquí está el CATÁLOGO: de cada pregunta, a qué campo del CRM va. Las claves
 * son las mismas en tres sitios —aquí, `FORMULARIO_PREGUNTAS_EVENTO` del motor y
 * `comunicaTools:src/domain/forms.ts`—: una nueva se añade en los tres.
 *
 * Reglas:
 *   · Siempre se piden nombre, apellidos, nacimiento, autorización y protección
 *     de datos y, si es menor, madre, padre o tutor/a con teléfono y correo.
 *   · A quien YA tiene ficha no se le toca (la página es pública: bastaría saber
 *     un nombre y una fecha para cambiar la ficha de otro). Lo que haya escrito
 *     distinto queda como texto en la descripción de SU inscripción, y quien
 *     organiza lo ve en Comunica Tools. En una ficha «de fuera» sí se rellena lo
 *     que estaba vacío.
 *   · Salud: solo al CRM, con su consentimiento aparte y sin marcar de partida.
 *     Nunca a un registro ni a la configuración.
 *   · El pago no usa el automatismo del CRM (no se manda el IBAN del tutor en la
 *     inscripción): se crea UN compromiso, como en el área privada.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** La línea que separa, en la descripción de la inscripción, lo que no coincide con la ficha (la busca Comunica Tools). */
const STICPA_FEV_DISTINTO = 'Distinto de su ficha:';
/** Preguntas propias: las dos primeras tienen campo en el CRM (como en Comunica Tools y en el motor). */
const STICPA_FEV_MAX_PROPIAS = 12;

/** Cursos: el desplegable `ajmcm_curso_escolar_c_list` (CAMPOS.md), sin «no aplica». */
function sticpa_fev_cursos()
{
    return array(
        '3_primaria' => '3º Primaria', '4_primaria' => '4º Primaria', '5_primaria' => '5º Primaria', '6_primaria' => '6º Primaria',
        '1_eso' => '1º ESO', '2_eso' => '2º ESO', '3_eso' => '3º ESO', '4_eso' => '4º ESO',
        '1_bachillerato' => '1º Bachillerato', '2_bachillerato' => '2º Bachillerato',
        'fp_gm' => 'FP Grado Medio', 'fp_gs' => 'FP Grado Superior', 'universitario' => 'Universitario', 'otros' => 'Otros',
    );
}

/** Provincias: código del CRM → nombre, tal como salen en las altas (`FORMULARIO_PROVINCIAS`). */
function sticpa_fev_provincias()
{
    return array(
        '02' => 'Albacete', '03' => 'Alicante/Alacant', '04' => 'Almería', '01' => 'Araba/Álava', '33' => 'Asturias', '05' => 'Ávila',
        '06' => 'Badajoz', '07' => 'Balears, Illes', '08' => 'Barcelona', '48' => 'Bizkaia', '09' => 'Burgos', '10' => 'Cáceres',
        '11' => 'Cádiz', '39' => 'Cantabria', '12' => 'Castellón/Castelló', '51' => 'Ceuta', '13' => 'Ciudad Real', '14' => 'Córdoba',
        '15' => 'Coruña, A', '16' => 'Cuenca', '20' => 'Gipuzkoa', '17' => 'Girona', '18' => 'Granada', '19' => 'Guadalajara',
        '21' => 'Huelva', '22' => 'Huesca', '23' => 'Jaén', '24' => 'León', '25' => 'Lleida', '27' => 'Lugo', '28' => 'Madrid',
        '29' => 'Málaga', '52' => 'Melilla', '30' => 'Murcia', '31' => 'Navarra', '32' => 'Ourense', '34' => 'Palencia',
        '35' => 'Palmas, Las', '36' => 'Pontevedra', '26' => 'Rioja, La', '37' => 'Salamanca', '38' => 'Santa Cruz de Tenerife',
        '40' => 'Segovia', '41' => 'Sevilla', '42' => 'Soria', '43' => 'Tarragona', '44' => 'Teruel', '45' => 'Toledo',
        '46' => 'Valencia/València', '47' => 'Valladolid', '49' => 'Zamora', '50' => 'Zaragoza', '99' => 'No residentes',
    );
}

function sticpa_fev_tallas()
{
    $t = array('4', '5', '6', '7', '8', '9', '10', '12', '14', 'XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL');
    return array_combine($t, $t);
}

/** Las de salud: clave → [campo de la ficha, etiqueta, ayuda dentro del cuadro]. */
function sticpa_fev_salud()
{
    return array(
        // ⚠️ Doble guion bajo: así se llama el campo en el CRM.
        'alergias' => array('ajmcm_descripcion_allergies__c', 'Alergias', 'A qué, cómo reacciona y qué hay que hacer'),
        'intolerancias' => array('ajmcm_descripcion_intoler_c', 'Intolerancias y dieta', 'Celiaquía, lactosa, dieta sin cerdo…'),
        'enfermedades' => array('ajmcm_descripcion_enfermed_c', 'Enfermedades', 'Asma, epilepsia, diabetes…'),
        'medicacion' => array('ajmcm_descripcion_tratam_c', 'Medicación', 'Qué toma, cuánto y a qué horas'),
        'otros_salud' => array('ajmcm_descripcion_otros_c', 'Otros datos de salud', 'Cualquier otra cosa que el equipo deba saber'),
    );
}

/** Las de sí o no: clave → [campo de la ficha, pregunta, etiqueta corta]. */
function sticpa_fev_autorizaciones()
{
    return array(
        'salidas' => array('ajmcm_actividadesout_c', '¿Autorizas las salidas fuera del recinto?', 'Salidas fuera del recinto'),
        'solo_a_casa' => array('ajmcm_soloacasa_c', '¿Puede volver solo/a a casa al acabar?', 'Volver solo/a a casa'),
        'imagenes' => array('ajmcm_cesionimagenes_interne_c', '¿Autorizas el uso de su imagen?', 'Uso de su imagen'),
    );
}

/** Las formas de pago que se pueden ofrecer: clave de la configuración → [clave del CRM, título, explicación]. */
function sticpa_fev_formas_pago()
{
    return array(
        'cargo_cuenta' => array('direct_debit', 'Recibo bancario', 'Lo pasamos a vuestra cuenta y os avisamos antes.'),
        'transferencia' => array('transfer_received', 'Transferencia', 'Os mandamos el número de cuenta y el concepto.'),
        'tarjeta' => array('card', 'Tarjeta', 'En la pasarela del banco, ahora o más tarde.'),
    );
}

/* ============================================================================
 *  La configuración publicada
 * ========================================================================== */

/** La carpeta donde la web guarda lo publicado (está en la raíz del sitio, junto a los formularios de alta). */
function sticpa_fev_carpeta()
{
    return (string) apply_filters('sticpa_fev_carpeta', rtrim(ABSPATH, '/') . '/crm_proxy_privado/formularios');
}

/**
 * La configuración de HOY del formulario de un evento, o null (y sale el
 * formulario corto). `asignado` tiene que ser la delegación del evento: una
 * configuración ajena no manda aquí.
 */
function sticpa_fev_config(array $event, $today)
{
    $id = strtolower((string) ($event['id'] ?? ''));
    if (!preg_match('/^[0-9a-f\-]{36}$/', $id)) {
        return null;
    }
    $f = sticpa_fev_carpeta() . '/evento-' . $id . '.json';
    $d = is_readable($f) ? json_decode((string) file_get_contents($f), true) : null;
    $cfg = null;
    $desde = '';
    foreach (is_array($d['versiones'] ?? null) ? $d['versiones'] : array() as $v) {
        $dia = is_array($v) ? (string) ($v['desde'] ?? '') : '';
        if ($dia !== '' && $dia <= $today && $dia >= $desde && is_array($v['config'] ?? null)) {
            $cfg = $v['config'];
            $desde = $dia;
        }
    }
    if ($cfg === null || ($cfg['tipo'] ?? '') !== 'evento' || strtolower((string) ($cfg['evento'] ?? '')) !== $id
        || (string) ($cfg['asignado'] ?? '') !== (string) $event['owner'] || !is_array($cfg['preguntas'] ?? null)) {
        return null;
    }
    $cfg['textos'] = (array) ($cfg['textos'] ?? array()) + array('intro' => '', 'pago' => '', 'final' => '');
    $cfg['propias'] = array_slice(array_values(array_filter((array) ($cfg['propias'] ?? array()), 'is_array')), 0, STICPA_FEV_MAX_PROPIAS);
    // El precio manda desde el evento; sin precio no se habla de pagar.
    $cfg['precio'] = isset($event['nvl']) && function_exists('sticpa_event_price') ? sticpa_event_price($event['nvl']) : 0.0;
    $cfg['formas_pago'] = $cfg['precio'] > 0
        ? array_values(array_intersect(array_keys(sticpa_fev_formas_pago()), (array) ($cfg['formas_pago'] ?? array()))) : array();
    // El cobro con tarjeta pide el documento de quien paga: no se puede dejar sin preguntar.
    if (in_array('tarjeta', $cfg['formas_pago'], true) && ($cfg['preguntas']['doc'] ?? '') === 'no') {
        $cfg['preguntas']['doc'] = 'opcional';
    }
    return $cfg;
}

/**
 * ¿Se puede apuntar hoy? En un campamento el plazo del evento cierra la página (el
 * último día cuenta). El formulario corto no lo mira: ahí manda solo «Cerrar el enlace».
 */
function sticpa_fev_en_plazo(array $event, $today)
{
    $dia = function ($campo) use ($event) {
        $v = isset($event['nvl']->$campo->value) ? substr(trim((string) $event['nvl']->$campo->value), 0, 10) : '';
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && $v !== '0000-00-00' ? $v : '';
    };
    list($desde, $hasta) = array_map($dia, sticpa_event_registration_fields());
    return ($desde === '' || $desde <= $today) && ($hasta === '' || $hasta >= $today);
}

/** `obligatoria` · `opcional` · `no`. */
function sticpa_fev_nivel(array $cfg, $clave)
{
    $n = (string) ($cfg['preguntas'][$clave] ?? 'no');
    return in_array($n, array('obligatoria', 'opcional'), true) ? $n : 'no';
}

/** ¿Se pregunta alguna de estas? */
function sticpa_fev_alguna(array $cfg, array $claves)
{
    foreach ($claves as $c) {
        if (sticpa_fev_nivel($cfg, $c) !== 'no') {
            return true;
        }
    }
    return false;
}

/* ============================================================================
 *  Lo que llega
 * ========================================================================== */

/** Un texto libre: sin etiquetas ni caracteres de control, con sus saltos de línea y un máximo. */
function sticpa_fev_texto($raw, $max, $lineas = false)
{
    $s = preg_replace('/[^\P{C}\n]/u', '', str_replace(array("\r\n", "\r"), "\n", (string) $raw));
    $s = strtr((string) $s, array('<' => '', '>' => ''));
    $s = trim($lineas ? preg_replace('/[ \t]+/u', ' ', $s) : preg_replace('/\s+/u', ' ', $s));
    return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
}

/** Un teléfono para los campos de la inscripción, que solo guardan 10 caracteres: sin el +34. */
function sticpa_fev_telefono_corto($tel)
{
    $s = preg_replace('/^(\+34|0034)(?=\d{9}$)/', '', (string) $tel);
    return strlen($s) <= 10 ? $s : '';
}

/**
 * Lo que añade el formulario completo a sticpa_ext_parse(): `[completo, errores]`.
 *
 *   contacto  campo de la ficha => valor
 *   nombres   campo de la ficha => [etiqueta, valor como se lee]
 *   sin_salud campos de salud contestados con un «no tiene nada»
 *   inscripcion  campo de la inscripción => valor
 *   avisos    líneas para la descripción (lo que no cabe en su campo)
 *   pago      null | [metodo, iban]
 */
function sticpa_fev_parse(array $in, array $cfg, array $data, $today)
{
    $g = function ($k) use ($in) {
        return isset($in[$k]) && !is_array($in[$k]) ? trim((string) $in[$k]) : '';
    };
    $nivel = function ($k) use ($cfg) {
        return sticpa_fev_nivel($cfg, $k);
    };
    $err = array();
    $c = $nombres = $r = $sinSalud = $avisos = array();
    $menor = !empty($data['minor']);
    $p = $data['person'];
    $pon = function ($campo, $etiqueta, $valor, $leido = null) use (&$c, &$nombres) {
        if ($valor !== '') {
            $c[$campo] = $valor;
            $nombres[$campo] = array($etiqueta, $leido === null ? $valor : $leido);
        }
    };
    $elige = function ($k, $campoForm, $opciones, $falta) use ($g, $nivel, &$err) {
        if ($nivel($k) === 'no') {
            return '';
        }
        $v = $g($campoForm);
        if (!isset($opciones[$v])) {
            if ($nivel($k) === 'obligatoria') {
                $err[$campoForm] = $falta;
            }
            return '';
        }
        return $v;
    };

    // Quién viene
    if ($nivel('doc') === 'obligatoria' && $p['doc'] === '' && $g('x_sin_doc') !== '1') {
        $err['p_doc'] = 'Pon su DNI, NIE o pasaporte.';
    }
    $generos = array('female' => 'Mujer', 'male' => 'Hombre', 'other' => 'Otro');
    $gen = $elige('genero', 'p_gender', $generos, 'Elige una opción.');
    $pon('stic_gender_c', 'Género', $gen, $gen !== '' ? $generos[$gen] : '');
    $pon('ajmcm_tallas_c', 'Talla de camiseta', $elige('talla', 'x_talla', sticpa_fev_tallas(), 'Elige la talla.'));
    // Su teléfono y su correo: a un adulto se le piden siempre, porque no hay tutor a quien escribir.
    foreach (array('movil' => array('phone', 'p_phone', 'phone_mobile', 'Móvil', 'Pon un teléfono.'),
        'correo' => array('email', 'p_email', 'email1', 'Correo', 'Pon un correo.')) as $k => $d) {
        if ($p[$d[0]] === '' && (!$menor || $nivel($k) === 'obligatoria') && !isset($err[$d[1]])) {
            $err[$d[1]] = $d[4];
        }
        $pon($d[2], $d[3], $p[$d[0]]);
    }

    // En el cole
    if ($nivel('centro') !== 'no') {
        $v = sticpa_fev_texto($g('x_centro'), 100);
        if ($v === '' && $nivel('centro') === 'obligatoria') {
            $err['x_centro'] = 'Pon su centro educativo.';
        }
        $pon('ajmcm_centro_educativo_c', 'Centro educativo', $v);
    }
    $curso = $elige('curso', 'x_curso', sticpa_fev_cursos(), 'Elige el curso.');
    if ($curso !== '') {
        $r['ajmcm_curso_escolar_c'] = $curso;
    }
    $clase = $elige('clase', 'x_clase', array('a' => 'A', 'b' => 'B', 'c' => 'C', 'otros' => 'Otros'), 'Elige la clase.');
    if ($clase !== '') {
        $r['ajmcm_clase_c'] = $clase;
    }

    // Dónde vive: entera o nada
    if ($nivel('direccion') !== 'no') {
        $prov = sticpa_fev_provincias();
        $d = array(
            'x_calle' => sticpa_fev_texto($g('x_calle'), 150),
            'x_poblacion' => sticpa_fev_texto($g('x_poblacion'), 100),
            'x_cp' => preg_replace('/[^0-9A-Za-z\-]/', '', substr($g('x_cp'), 0, 12)),
            'x_provincia' => isset($prov[$g('x_provincia')]) ? $g('x_provincia') : '',
        );
        // La provincia viene elegida de partida: por sí sola no es empezar a escribir la dirección.
        if ($nivel('direccion') === 'obligatoria' || $d['x_calle'] !== '' || $d['x_poblacion'] !== '' || $d['x_cp'] !== '') {
            foreach (array('x_calle' => 'Pon la calle y el número.', 'x_poblacion' => 'Pon la población.', 'x_cp' => 'Pon el código postal.',
                'x_provincia' => 'Elige la provincia.') as $k => $falta) {
                if ($d[$k] === '') {
                    $err[$k] = $falta;
                }
            }
            $pon('primary_address_street', 'Dirección', $d['x_calle']);
            $pon('primary_address_city', 'Población', $d['x_poblacion']);
            $pon('primary_address_postalcode', 'Código postal', $d['x_cp']);
            $pon('primary_address_state', 'Provincia', $d['x_provincia'], $d['x_provincia'] !== '' ? $prov[$d['x_provincia']] : '');
        }
    }

    // La familia
    if ($menor) {
        $t = $data['tutor'];
        if ($t['phone'] === '') {
            $err['t_phone'] = 'Pon un teléfono de contacto.';
        }
        if ($t['email'] === '') {
            $err['t_email'] = 'Pon un correo de contacto.';
        }
        // Otro número por si no contestan: el de quien ya firma no sirve.
        if ($nivel('emergencia') !== 'no') {
            $v = sticpa_ext_phone($g('x_emergencia'));
            if ($v === '' && $nivel('emergencia') === 'obligatoria') {
                $err['x_emergencia'] = 'Pon otro teléfono, por si no os localizamos.';
            } elseif ($v !== '' && sticpa_fev_igualar('phone_other', $v) === sticpa_fev_igualar('phone_other', $t['phone'])) {
                $err['x_emergencia'] = 'Es el mismo de arriba: pon el de otra persona.';
            }
            $pon('phone_other', 'Teléfono para urgencias', $v);
        }
        if ($nivel('tutor2') === 'obligatoria' || ($nivel('tutor2') === 'opcional' && $g('x_t2') === '1')) {
            $t2 = array(
                'firstname' => sticpa_ext_name($g('x_t2_first')),
                'lastname' => sticpa_ext_name($g('x_t2_last')),
                'relationship' => in_array($g('x_t2_rel'), array('mother', 'father', 'legal'), true) ? $g('x_t2_rel') : '',
                'phone' => sticpa_ext_phone($g('x_t2_phone')),
                'email' => strtolower($g('x_t2_email')),
                'dni' => sticpa_dni_normalize($g('x_t2_doc')),
            );
            if ($t2['firstname'] === '' || $t2['lastname'] === '') {
                $err['x_t2_first'] = 'Pon su nombre y sus apellidos.';
            }
            if ($t2['relationship'] === '') {
                $err['x_t2_rel'] = 'Elige qué es del menor.';
            }
            if ($t2['phone'] === '') {
                $err['x_t2_phone'] = 'Pon un teléfono de contacto.';
            }
            if ($t2['email'] === '' || !is_email($t2['email'])) {
                $err['x_t2_email'] = 'Pon un correo que esté bien escrito.';
            }
            if ($t2['dni'] !== '' && (!sticpa_dni_es_plausible($t2['dni']) || sticpa_ext_doc_letter_wrong($t2['dni']))) {
                $err['x_t2_doc'] = 'Revisa el documento: la letra no cuadra.';
            }
            $corto = sticpa_fev_telefono_corto($t2['phone']);
            if ($corto === '' && $t2['phone'] !== '') {
                $avisos[] = 'Teléfono del segundo tutor/a: ' . $t2['phone'];
            }
            $t2['phone'] = $corto;
            if (strlen($t2['email']) > 48) {
                $avisos[] = 'Correo del segundo tutor/a: ' . $t2['email'];
                $t2['email'] = '';
            }
            foreach (array_filter($t2, 'strlen') as $k => $v) {
                $r['ajmcm_tutor2_' . $k . '_c'] = $v;
            }
        }
    }

    // Salud: en una obligatoria hay que decir algo, aunque sea «no tiene nada».
    $haySalud = false;
    foreach (sticpa_fev_salud() as $k => $d) {
        $n = $nivel($k);
        if ($n === 'no') {
            continue;
        }
        $txt = sticpa_fev_texto($g('x_' . $k), 1000, true);
        if ($n === 'obligatoria') {
            $si = $g('x_' . $k . '_si');
            if ($si === '0') {
                $sinSalud[$d[0]] = $d[1];
                $haySalud = true;
                continue;
            }
            if ($txt === '') {
                $err['x_' . $k . ($si === '1' ? '' : '_si')] = $si === '1' ? 'Cuéntanos qué hay que tener en cuenta.' : 'Elige una de las dos opciones.';
            }
        }
        $haySalud = $haySalud || $txt !== '';
        $pon($d[0], $d[1], $txt);
    }
    if ($haySalud) {
        if ($g('x_salud_ok') === '1') {
            $c['ajmcm_datossalud_c'] = '1';
        } else {
            $err['x_salud_ok'] = 'Para guardar los datos de salud hace falta que lo aceptes.';
        }
    }

    // Autorizaciones. Si es menor y la familia firma después (Samuel), no se le preguntan ni se dan por dadas.
    $despues = $menor && !empty($data['autoriza_despues']);
    foreach ($despues ? array() : sticpa_fev_autorizaciones() as $k => $d) {
        $v = $elige($k, 'x_' . $k, array('1' => 'Sí', '0' => 'No'), 'Elige sí o no.');
        $pon($d[0], $d[2], $v, $v === '1' ? 'Sí' : 'No');
    }
    if ($menor && !$despues) {
        $c['ajmcm_aut_participar_c'] = '1';
    }
    $c['ajmcm_acepta_lopd_c'] = '1';

    // Las preguntas propias del evento. Las dos primeras tienen campo en el CRM; las demás van a la descripción.
    $respuestas = array();
    $dadas = array();
    foreach ($cfg['propias'] as $i => $q) {
        $k = 'x_propia_' . ($i + 1);
        // «Solo si en la pregunta N contesta X»: si no toca, ni se pide ni se guarda lo que llegue.
        $si = $q['solo_si'] ?? null;
        if (is_array($si) && ($dadas[(int) ($si['pregunta'] ?? 0)] ?? null) !== (string) ($si['es'] ?? '')) {
            continue;
        }
        $ops = array_values((array) ($q['opciones'] ?? array()));
        $v = sticpa_fev_texto($g($k), 255);
        if (!empty($ops) && !in_array($v, $ops, true)) {
            $v = '';
        }
        $dadas[$i + 1] = $v;
        if ($v !== '' && $i < 2) {
            $r['ajmcm_respuesta_' . ($i + 1) . '_c'] = $v;
        } elseif ($v !== '') {
            $respuestas[] = trim(preg_replace('/\s+/u', ' ', (string) ($q['texto'] ?? ''))) . ' → ' . $v;
        } elseif (!empty($q['obligatoria'])) {
            $err[$k] = empty($ops) ? 'Falta esta respuesta.' : 'Elige una opción.';
        }
    }

    // El pago
    $pago = null;
    if (!empty($cfg['formas_pago'])) {
        $forma = count($cfg['formas_pago']) === 1 ? $cfg['formas_pago'][0] : $g('x_pago');
        if (!in_array($forma, $cfg['formas_pago'], true)) {
            $err['x_pago'] = 'Elige cómo queréis pagarlo.';
        } else {
            $iban = '';
            if ($forma === 'cargo_cuenta') {
                $iban = sticpa_iban_normalize($g('x_iban'));
                if (!sticpa_iban_is_valid($iban)) {
                    $err['x_iban'] = $iban === '' ? 'Pon el IBAN de la cuenta.' : 'Ese IBAN no es correcto: revísalo.';
                }
            }
            // El formulario de tarjeta del CRM pide el documento de quien paga.
            if ($forma === 'tarjeta' && ($data['tutor'] ? $data['tutor']['doc'] : $data['person']['doc']) === '') {
                $err['x_pago'] = 'Para pagar con tarjeta hace falta el DNI o NIE de quien paga.';
            }
            $pago = array('metodo' => sticpa_fev_formas_pago()[$forma][0], 'iban' => $iban);
        }
    }

    return array(array('contacto' => $c, 'nombres' => $nombres, 'sin_salud' => $sinSalud, 'inscripcion' => $r, 'avisos' => $avisos, 'respuestas' => $respuestas, 'pago' => $pago), $err);
}

/* ============================================================================
 *  El CRM
 * ========================================================================== */

/** La ficha que ya existe, con los campos del formulario. null si el CRM no contesta. */
function sticpa_fev_ficha($objSCP, $contactId, array $campos)
{
    $r = $objSCP->call('get_entry', array(
        'session' => $objSCP->session_id,
        'module_name' => 'Contacts',
        'id' => $contactId,
        'select_fields' => array_values(array_unique(array_merge(array('id'), $campos))),
        'link_name_to_fields_array' => array(),
    ), $objSCP->url);
    $e = isset($r->entry_list[0]) ? $r->entry_list[0] : null;
    if (!$e || sticpa_ext_nvl($e, 'id') === '') {
        return null;
    }
    $out = array();
    foreach ($campos as $c) {
        $out[$c] = html_entity_decode(sticpa_ext_nvl($e, $c), ENT_QUOTES, 'UTF-8');
    }
    return $out;
}

/** Para comparar: sin mayúsculas, espacios de más, tildes ni prefijo de teléfono. Un «no» o «ninguna» en salud es no tener nada. */
function sticpa_fev_igualar($campo, $valor)
{
    $s = trim(preg_replace('/\s+/u', ' ', function_exists('mb_strtolower') ? mb_strtolower((string) $valor, 'UTF-8') : strtolower((string) $valor)));
    if ($campo === 'phone_mobile' || $campo === 'phone_other') {
        return substr(preg_replace('/\D/', '', $s), -9);
    }
    $s = rtrim(strtr($s, array('á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'à' => 'a', 'è' => 'e', 'ò' => 'o', 'ü' => 'u')), ' .');
    if (strpos($campo, 'ajmcm_descripcion_') === 0 && preg_match('/^(-+|no|nada|ningun[oa]?|no tiene|no procede|n\/?a)$/u', $s)) {
        return '';
    }
    return $s;
}

/**
 * Lo que ha escrito distinto de lo que pone su ficha, en líneas para leer. Si
 * la ficha no se ha podido leer, sale todo: más vale repetir que callarse una
 * alergia.
 */
function sticpa_fev_diferencias(array $completo, $ficha)
{
    $lineas = array();
    foreach ($completo['nombres'] as $campo => $n) {
        if ($ficha === null || sticpa_fev_igualar($campo, $ficha[$campo] ?? '') !== sticpa_fev_igualar($campo, $completo['contacto'][$campo])) {
            $lineas[] = $n[0] . ': ' . preg_replace('/\s*\n\s*/u', ' / ', $n[1]);
        }
    }
    foreach ($completo['sin_salud'] as $campo => $etiqueta) {
        if ($ficha !== null && sticpa_fev_igualar($campo, $ficha[$campo] ?? '') !== '') {
            $lineas[] = $etiqueta . ': ha contestado que no tiene nada';
        }
    }
    return $lineas;
}

/** En una ficha «de fuera», lo que estaba vacío (las casillas a 0 cuentan como vacías si ahora se autorizan). */
function sticpa_fev_huecos(array $completo, array $ficha)
{
    $out = array();
    foreach ($completo['contacto'] as $campo => $v) {
        $hay = trim((string) ($ficha[$campo] ?? ''));
        if ($hay === '' || ($campo === 'ajmcm_aut_participar_c' && $hay === '0')) {
            $out[$campo] = $v;
        }
    }
    // Una dirección no se mezcla con otra: o estaba vacía entera, o se deja.
    $dir = array('primary_address_street', 'primary_address_city', 'primary_address_postalcode', 'primary_address_state');
    foreach ($dir as $d) {
        if ($d !== 'primary_address_state' && trim((string) ($ficha[$d] ?? '')) !== '') {
            foreach ($dir as $q) {
                unset($out[$q]);
            }
            break;
        }
    }
    return $out;
}

/** La descripción de la inscripción: quién lo mandó, lo que no cabía en su campo y lo distinto de su ficha. */
function sticpa_fev_descripcion(array $data, array $distinto, $today)
{
    $rel = array('mother' => 'madre', 'father' => 'padre', 'legal' => 'tutor/a');
    $t = $data['tutor'];
    $quien = $t ? $t['firstName'] . ' ' . $t['lastName'] . ' (' . $rel[$t['relation']] . ')' : $data['person']['firstName'] . ' ' . $data['person']['lastName'];
    $l = array('Formulario del evento enviado por ' . $quien . ' el ' . implode('/', array_reverse(explode('-', $today))) . '.');
    foreach ($data['completo']['avisos'] as $a) {
        $l[] = $a;
    }
    if (!empty($data['completo']['respuestas'])) {
        $l[] = 'Más respuestas:';
        foreach ($data['completo']['respuestas'] as $r) {
            $l[] = '- ' . $r;
        }
    }
    if (!empty($distinto)) {
        $l[] = STICPA_FEV_DISTINTO;
        foreach ($distinto as $d) {
            $l[] = '- ' . $d;
        }
    }
    return implode("\n", $l);
}

/**
 * El compromiso de pago de la inscripción: UNO, con la salvaguarda de siempre
 * (sticpa_registration_ensure_commitment()). Paga la madre, el padre o el
 * tutor/a si se conoce su ficha; si no, va a nombre de la propia persona.
 */
function sticpa_fev_pago($objSCP, $regId, array $event, array $data, $personId, $tutorId)
{
    $pago = $data['completo']['pago'];
    if ($pago === null) {
        return 'omitido';
    }
    if ($data['tutor'] && $tutorId === '') {
        $known = sticpa_ext_find($objSCP, $data['tutor']['doc']);
        $tutorId = isset($known[0]) ? $known[0]['id'] : '';
    }
    $paga = $tutorId !== '' && $tutorId !== $personId ? $tutorId : $personId;
    $r = sticpa_registration_ensure_commitment($objSCP, $regId, $event['nvl'], $pago, $event['owner'], array(
        'pagador' => $paga,
        'destinatario' => $paga !== $personId ? $personId : '',
        'participante' => $data['person']['firstName'] . ' ' . $data['person']['lastName'],
        'origen' => 'el formulario del evento',
    ));
    return $r['estado'];
}

/* ============================================================================
 *  La página: los bloques que se añaden a sticpa_ext_form_html()
 * ========================================================================== */

/**
 * Un bloque del formulario completo. `$ui` son las piezas de
 * sticpa_ext_form_html() (field, err, bad) más lo que se envió; así los campos
 * nuevos salen iguales que los de siempre.
 */
function sticpa_fev_html($bloque, array $cfg, array $ui)
{
    $vals = $ui['vals'];
    $req = $ui['req'];
    $opt = $ui['opt'];
    $err = $ui['err'];
    $bad = $ui['bad'];
    $field = $ui['field'];
    $val = function ($k, $def = '') use ($vals) {
        return isset($vals[$k]) && !is_array($vals[$k]) ? (string) $vals[$k] : (empty($vals) ? $def : '');
    };
    $marca = function ($k) use ($cfg, $req, $opt) {
        return sticpa_fev_nivel($cfg, $k) === 'obligatoria' ? $req : ' ' . $opt;
    };
    $hay = function ($k) use ($cfg) {
        return sticpa_fev_nivel($cfg, $k) !== 'no';
    };
    $lista = function ($k, $etiqueta, array $ops, $def = '', $span = false) use ($val, $bad, $err) {
        $h = '<option value="">Elige</option>';
        $cur = $val($k, $def);
        foreach ($ops as $o => $t) {
            $h .= '<option value="' . esc_attr((string) $o) . '"' . ((string) $o === $cur ? ' selected' : '') . '>' . esc_html($t) . '</option>';
        }
        return '<div class="field' . ($span ? ' span-2' : '') . '"><label for="' . $k . '">' . $etiqueta . '</label><select id="' . $k . '" name="' . $k . '" class="'
            . trim($bad($k)) . '">' . $h . '</select>' . $err($k) . '</div>';
    };
    $tarjetas = function ($k, $etiqueta, array $ops, $clase = 'ext-dos', $dentro = '') use ($val, $ui, $err) {
        $h = '';
        foreach ($ops as $o => $t) {
            $h .= '<label class="option-card"><input type="radio" name="' . $k . '" value="' . esc_attr((string) $o) . '"' . ((string) $o === $val($k) ? ' checked' : '') . '>'
                . '<span class="option-title">' . esc_html(is_array($t) ? $t[0] : $t) . '</span>'
                . (is_array($t) ? '<span class="option-desc">' . esc_html($t[1]) . '</span>' : '') . '</label>';
        }
        return '<div class="field span-2"><span class="ext-label" id="' . $k . '_l">' . $etiqueta . '</span>'
            . '<div class="option-grid ext-rel ' . $clase . ($ui['mal']($k) ? ' is-invalid' : '') . '" role="radiogroup" aria-labelledby="' . $k . '_l">' . $h . '</div>'
            . $dentro . $err($k) . '</div>';
    };
    $seccion = function ($id, $titulo, $cuerpo, $ayuda = '') {
        return '<section class="section" id="ext-' . $id . '" aria-labelledby="ext-' . $id . '-t"><div class="section-header" id="ext-' . $id . '-t">'
            . '<span class="section-number">·</span> ' . $titulo . '</div><div class="section-body">'
            . ($ayuda !== '' ? '<p class="helper-text">' . $ayuda . '</p>' : '') . $cuerpo . '</div></section>';
    };

    if ($bloque === 'quien') {
        $h = '';
        if ($hay('genero')) {
            $h .= $lista('p_gender', 'Género' . $marca('genero'), array('female' => 'Mujer', 'male' => 'Hombre', 'other' => 'Otro'));
        }
        if ($hay('talla') && sticpa_samuel_es($cfg)) {
            // De 4.º de la ESO en adelante: solo las de adulto, a un toque.
            $adulto = array('XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL');
            $h .= $tarjetas('x_talla', 'Talla de camiseta' . $marca('talla'), array_combine($adulto, $adulto), 'ext-tallas');
        } elseif ($hay('talla')) {
            $h .= $lista('x_talla', 'Talla de camiseta' . $marca('talla'), sticpa_fev_tallas());
        }
        return $h;
    }

    if ($bloque === 'antes_tutor') {
        $cole = '';
        if ($hay('centro')) {
            $cole .= $field('text', 'x_centro', 'Centro educativo' . $marca('centro'), 'autocomplete="off" autocapitalize="words" maxlength="100" enterkeyhint="next"', true);
        }
        if ($hay('curso')) {
            $cole .= $lista('x_curso', 'Curso escolar' . $marca('curso'), sticpa_fev_cursos(), '', !$hay('clase'));
        }
        if ($hay('clase')) {
            $cole .= $lista('x_clase', 'Clase' . $marca('clase'), array('a' => 'A', 'b' => 'B', 'c' => 'C', 'otros' => 'Otros'), '', !$hay('curso'));
        }
        $h = $cole !== '' ? $seccion('cole', 'En el cole', '<div class="form-grid">' . $cole . '</div>') : '';
        if ($hay('direccion')) {
            $h .= $seccion('direccion', 'Dónde vive' . ($hay('direccion') && sticpa_fev_nivel($cfg, 'direccion') === 'opcional' ? ' ' . $opt : ''), '<div class="form-grid">'
                . $field('text', 'x_calle', 'Calle, número y puerta', 'autocomplete="street-address" autocapitalize="sentences" maxlength="150" enterkeyhint="next"', true)
                . $field('text', 'x_cp', 'Código postal', 'autocomplete="postal-code" inputmode="numeric" maxlength="12" enterkeyhint="next"')
                . $field('text', 'x_poblacion', 'Población', 'autocomplete="address-level2" autocapitalize="words" maxlength="100" enterkeyhint="next"')
                . $lista('x_provincia', 'Provincia', sticpa_fev_provincias(), '', true)
                . '</div>');
        }
        return $h;
    }

    if ($bloque === 'tutor2') {
        $urg = $hay('emergencia') ? '<div class="form-grid">' . $field('tel', 'x_emergencia', 'Otro teléfono para urgencias' . $marca('emergencia'),
            'autocomplete="off" inputmode="tel" enterkeyhint="next"', true, '<p class="helper-text ext-nota">De un familiar o alguien de confianza, por si no os localizamos.</p>') . '</div>' : '';
        if (!$hay('tutor2')) {
            return $urg;
        }
        $fijo = sticpa_fev_nivel($cfg, 'tutor2') === 'obligatoria';
        $abierto = $fijo || $val('x_t2') === '1';
        $h = $fijo ? '' : '<label class="checkbox-field ext-consent" for="x_t2"><input type="checkbox" id="x_t2" name="x_t2" value="1"' . ($abierto ? ' checked' : '')
            . '><span>Añadir otra madre, padre o tutor/a</span></label>';
        return $urg . $h . '<div class="ext-sub' . ($abierto ? ' is-abierto' : '') . '" id="ext-t2"><h3 class="ext-h3">La otra persona</h3><div class="form-grid">'
            . $tarjetas('x_t2_rel', 'Es su…' . $req, array('mother' => 'Madre', 'father' => 'Padre', 'legal' => 'Tutor/a legal'), '')
            . $field('text', 'x_t2_first', 'Nombre' . $req, 'autocomplete="off" autocapitalize="words" enterkeyhint="next"')
            . $field('text', 'x_t2_last', 'Apellidos' . $req, 'autocomplete="off" autocapitalize="words" enterkeyhint="next"')
            . $field('tel', 'x_t2_phone', 'Teléfono' . $req, 'autocomplete="off" inputmode="tel" enterkeyhint="next"')
            . $field('email', 'x_t2_email', 'Correo' . $req, 'autocomplete="off" inputmode="email" autocapitalize="none" spellcheck="false" enterkeyhint="next"')
            . $field('text', 'x_t2_doc', 'DNI, NIE o pasaporte ' . $opt, 'autocapitalize="characters" autocomplete="off" spellcheck="false" enterkeyhint="next"', true)
            . '</div></div>';
    }

    if ($bloque !== 'despues_tutor') {
        return '';
    }
    $h = '';

    // Salud
    if (sticpa_fev_alguna($cfg, array_keys(sticpa_fev_salud()))) {
        $cuerpo = '';
        foreach (sticpa_fev_salud() as $k => $d) {
            if (!$hay($k)) {
                continue;
            }
            $caja = '<textarea id="x_' . $k . '" name="x_' . $k . '" rows="3" maxlength="1000" autocapitalize="sentences" placeholder="' . esc_attr($d[2]) . '"'
                . ' class="' . trim($bad('x_' . $k)) . '" aria-label="' . esc_attr($d[1]) . '">' . esc_textarea($val('x_' . $k)) . '</textarea>';
            if (sticpa_fev_nivel($cfg, $k) === 'opcional') {
                $cuerpo .= '<div class="field span-2"><label for="x_' . $k . '">' . $d[1] . ' ' . $opt . '</label>' . $caja . $err('x_' . $k) . '</div>';
                continue;
            }
            // El cuadro va dentro de la pregunta y solo se abre con el «sí» (sin JavaScript se ve siempre).
            $cuerpo .= $tarjetas('x_' . $k . '_si', $d[1] . $req, array('0' => 'No tiene nada', '1' => 'Sí, os cuento'), 'ext-dos',
                '<div class="ext-sub ext-sub--salud' . ($val('x_' . $k . '_si') === '1' ? ' is-abierto' : '') . '" data-si="x_' . $k . '_si">' . $caja . '</div>' . $err('x_' . $k));
        }
        $h .= $seccion('salud', 'Salud', '<div class="form-grid">' . $cuerpo . '</div>'
            . '<label class="checkbox-field ext-consent" for="x_salud_ok"><input type="checkbox" id="x_salud_ok" name="x_salud_ok" value="1"' . ($val('x_salud_ok') === '1' ? ' checked' : '') . '>'
            . '<span>Acepto que se guarden estos datos de salud para cuidar de la persona durante la actividad. <a href="' . esc_url(home_url('/legal-salud')) . '" target="_blank" rel="noopener">Ver cómo los usamos</a></span></label>'
            . $err('x_salud_ok'), 'Lo que el equipo tiene que saber para cuidar bien de quien viene.');
    }

    // Autorizaciones
    $cuerpo = '';
    foreach (sticpa_fev_autorizaciones() as $k => $d) {
        if ($hay($k) && $k === 'imagenes' && sticpa_samuel_es($cfg)) {
            $d[1] = '¿Podemos publicar fotos y vídeos donde salgas?';
        }
        if ($hay($k)) {
            $mas = $k === 'imagenes' ? '<p class="helper-text ext-nota"><a href="' . esc_url(home_url('/legal-imagenes')) . '" target="_blank" rel="noopener">Ver para qué usamos las fotos</a></p>' : '';
            $cuerpo .= $tarjetas('x_' . $k, $d[1] . $marca($k), array('1' => 'Sí', '0' => 'No'), 'ext-dos', $mas);
        }
    }
    if ($cuerpo !== '') {
        $bloqueAut = $seccion('autoriza', 'Autorizaciones', '<div class="form-grid">' . $cuerpo . '</div>');
        // En el Samuel un menor no las ve: las firma su familia (`data-adulto`, lo esconde el script).
        $h .= sticpa_samuel_es($cfg) ? str_replace('<section class="section"', '<section data-adulto class="section"', $bloqueAut) : $bloqueAut;
    }

    // Las preguntas del evento
    $cuerpo = '';
    foreach ($cfg['propias'] as $i => $q) {
        $k = 'x_propia_' . ($i + 1);
        $et = esc_html((string) ($q['texto'] ?? '')) . (!empty($q['obligatoria']) ? $req : ' ' . $opt);
        $ops = array_values((array) ($q['opciones'] ?? array()));
        $una = empty($ops)
            ? $field('text', $k, $et, 'maxlength="255" autocapitalize="sentences" enterkeyhint="next"', true)
            : (count($ops) <= 3 && max(array_map('strlen', $ops)) <= 24
                ? $tarjetas($k, $et, array_combine($ops, $ops), count($ops) === 3 ? '' : 'ext-dos')
                : $lista($k, $et, array_combine($ops, $ops), '', true));
        // La condicional, plegada hasta que se contesta aquello (sin JavaScript se ve siempre).
        $si = $q['solo_si'] ?? null;
        if (is_array($si)) {
            $de = 'x_propia_' . (int) ($si['pregunta'] ?? 0);
            $es = (string) ($si['es'] ?? '');
            $una = '<div class="span-2 ext-sub' . ($val($de) === $es ? ' is-abierto' : '') . '" data-cuando="' . $de . '" data-es="' . esc_attr($es) . '">' . $una . '</div>';
        }
        $cuerpo .= $una;
    }
    if ($cuerpo !== '') {
        $h .= $seccion('propias', 'Para esta actividad', '<div class="form-grid">' . $cuerpo . '</div>');
    }

    // El pago
    if ($cfg['precio'] > 0) {
        $formas = array_intersect_key(sticpa_fev_formas_pago(), array_flip($cfg['formas_pago']));
        $importe = $cfg['precio'] === floor($cfg['precio']) ? (string) (int) $cfg['precio'] : number_format($cfg['precio'], 2, ',', '');
        $cuerpo = '<div class="ext-dentro ext-precio">' . sticpa_ext_icon('precio') . '<span><b>' . esc_html($importe) . ' €</b>'
            . ($cfg['textos']['pago'] !== '' ? '<br>' . nl2br(esc_html($cfg['textos']['pago'])) : (count($formas) === 1 ? '<br>' . esc_html(reset($formas)[2]) : '')) . '</span></div>';
        $campos = '';
        if (count($formas) > 1) {
            $ops = array();
            foreach ($formas as $k => $f) {
                $ops[$k] = array($f[1], $f[2]);
            }
            $campos .= $tarjetas('x_pago', '¿Cómo preferís pagarlo?' . $req, $ops, 'ext-dos ext-pago');
        }
        if (isset($formas['cargo_cuenta'])) {
            $campos .= '<div class="span-2 ext-sub' . (count($formas) === 1 || $val('x_pago') === 'cargo_cuenta' ? ' is-abierto' : '') . '" id="ext-iban">'
                . $field('text', 'x_iban', 'IBAN de la cuenta' . $req, 'autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="42" placeholder="ES00 0000 0000 0000 0000 0000" enterkeyhint="next"', true)
                . '</div>';
        }
        $h .= $seccion('pago', 'El pago', $cuerpo . ($campos !== '' ? '<div class="form-grid">' . $campos . '</div>' : ''));
    }
    return $h;
}

/** Lo propio del formulario completo, encima de sticpa_ext_page_css(). Solo tokens. */
function sticpa_fev_css()
{
    return <<<'CSS'
.mcm-ext .ext-rel.ext-dos{grid-template-columns:repeat(2,minmax(0,1fr))}
.mcm-ext .ext-pago .option-card{align-items:flex-start;justify-content:flex-start;padding:14px;text-align:left}
.mcm-ext .ext-pago .option-title{font-size:.95rem}
.mcm-ext .crm-profile-app [hidden]{display:none!important}
.mcm-ext .ext-sub{display:grid;gap:14px}
.mcm-ext .form-grid>.span-2{grid-column:1/-1}
html.ext-js .mcm-ext .ext-sub:not(.is-abierto){display:none}
.mcm-ext .ext-sub--salud{margin-top:2px}
.mcm-ext .ext-h3{margin:6px 0 0;font-size:1rem;font-weight:700;line-height:1.3;color:var(--mcm-label)}
.mcm-ext .ext-intro{margin:0;white-space:pre-line}
.mcm-ext .ext-nota{margin:0}
.mcm-ext .ext-nota a,.mcm-ext .ext-dentro a{color:var(--form-accent);font-weight:700}
.mcm-ext .ext-dentro{display:flex;gap:10px;align-items:center;margin:0;padding:11px 14px;border-radius:var(--radius-md);background:var(--mcm-success-bg);font-size:.9rem;line-height:1.4;color:var(--mcm-label)}
.mcm-ext .ext-precio{align-items:flex-start;background:var(--mcm-surface-alt)}
.mcm-ext .ext-precio b{font-size:1.05rem}
.mcm-ext .ext-precio .evento-icono{width:22px;height:22px;flex-shrink:0;margin-top:1px;color:var(--form-accent)}
.mcm-ext .ext-sin-doc{margin-top:2px}
@media (max-width:420px){.mcm-ext .ext-pago{grid-template-columns:minmax(0,1fr)!important}}
CSS;
}
