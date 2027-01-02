<?php
/**
 * LOS PAGOS DE UNA INSCRIPCIÓN Y DE SU FAMILIA, LEÍDOS DE UNA VEZ (02/01/2027).
 * ----------------------------------------------------------------------------
 * La página de pagar con el DNI (inc/stic-pago-enlace.php) tardaba unos veinte
 * segundos: por la API del CRM son unas veinte llamadas, una detrás de otra. El
 * middleware lo da todo en una (`/plugin/v1/pagos-evento`) y SticpaPagoLector lo
 * contesta como si fuera la API, así las reglas de qué se debe siguen en un solo
 * sitio (inc/stic-pay-card.php). Si el middleware no contesta, se lee por la API
 * como antes, persona a persona.
 *
 * La familia paga con tarjeta, lo primero, persona a persona (un cobro del banco
 * no se reparte entre varios), o todo junto por transferencia o Bizum
 * (propietario, 02/01/2027). Como solo se pide un DNI, de los demás sale el
 * nombre de pila y el importe, nada más. El número de cuenta no está en este repositorio, que es
 * público: lo lee el middleware del correo de la inscripción.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Contesta como el cliente del CRM, solo de lectura, con lo que ha dado el middleware. */
class SticpaPagoLector
{
    private $d;

    public function __construct(array $datos)
    {
        $datos['cobrados'] = array_map('strtolower', (array) ($datos['cobrados'] ?? array()));
        foreach ((array) ($datos['pagos'] ?? array()) as $i => $p) {
            // Ya cobrado en el banco; que se ponga en su sitio del CRM es cosa de unos segundos.
            if (in_array(strtolower($p['id']), $datos['cobrados'], true)) {
                $datos['pagos'][$i]['status'] = 'paid';
            }
        }
        $this->d = $datos;
    }

    public function dato($k)
    {
        return $this->d[$k] ?? null;
    }

    private function fila(array $f)
    {
        $nvl = new stdClass();
        foreach ($f as $k => $v) {
            if (!is_array($v)) {
                $nvl->$k = (object) array('name' => $k, 'value' => (string) $v);
            }
        }
        return (object) array('id' => (string) ($f['id'] ?? ''), 'name_value_list' => $nvl);
    }

    private function filas($donde, $campo, $valor)
    {
        $out = array();
        foreach ((array) ($this->d[$donde] ?? array()) as $f) {
            if (in_array($valor, (array) ($f[$campo] ?? array()), true)) {
                $out[] = $this->fila($f);
            }
        }
        return $out;
    }

    public function getRecordDetail($id, $module, $fields)
    {
        $paga = (array) $this->d['paga'];
        $f = array();
        if ($module === 'stic_Registrations') {
            $f = $id === $paga['id'] ? $paga : ($this->filas('miembros', 'id', $id) ? array('id' => $id, 'status' => $this->estado($id)) : array());
        } elseif ($module === 'Contacts' && $id === $paga['contact_id']) {
            $f = array('id' => $id) + $paga;
        } elseif ($module === 'stic_Payments' || $module === 'stic_Payment_Commitments') {
            $filas = $this->filas($module === 'stic_Payments' ? 'pagos' : 'compromisos', 'id', $id);
            return (object) array('entry_list' => array_slice($filas, 0, 1));
        }
        return (object) array('entry_list' => $f ? array($this->fila($f)) : array());
    }

    public function getRelatedElementsForLoggedUser($p)
    {
        $id = (string) $p['module_id'];
        switch ($p['link_field_name']) {
            case 'stic_registrations_contacts':
                return $id === $this->d['paga']['id'] ? array($this->fila(array('id' => $this->d['paga']['contact_id']) + $this->d['paga'])) : array();
            case 'stic_payment_commitments_stic_registrations':
                if ($p['module_name'] === 'stic_Registrations') {
                    return $this->filas('compromisos', 'inscripciones', $id);
                }
                return array_map(function ($r) {
                    return $this->fila(array('id' => $r, 'stic_registrations_stic_events_name' => $this->d['paga']['event_name']));
                }, $this->de($id, 'compromisos', 'inscripciones'));
            case 'stic_payments_stic_payment_commitments':
                return $p['module_name'] === 'stic_Payments'
                    ? array_map(function ($c) { return $this->fila(array('id' => $c)); }, $this->de($id, 'pagos', 'compromiso'))
                    : $this->filas('pagos', 'compromiso', $id);
        }
        return array();
    }

    /** Reclamar un cobro es escribir en el CRM: se hace aparte, con el cliente de verdad (sticpa_pago_despues()). */
    public function getRecordsModule($module, $where, $fields)
    {
        return array();
    }

    private function de($id, $donde, $campo)
    {
        foreach ((array) $this->d[$donde] as $f) {
            if ($f['id'] === $id) {
                return (array) $f[$campo];
            }
        }
        return array();
    }

    public function estado($regId)
    {
        foreach ((array) $this->d['miembros'] as $m) {
            if ($m['id'] === $regId) {
                return (string) $m['estado'];
            }
        }
        return '';
    }

    /** ¿Se apuntaron o pagan juntos? Entonces se ve lo de todos. Si solo los une el CRM, cada uno se apuntó por su cuenta. */
    public function juntos()
    {
        return count((array) $this->d['miembros']) > 1 && array_intersect(array('form', 'pay'), (array) $this->d['via']);
    }
}

/**
 * Lo que dice el middleware de un documento o de una inscripción.
 *
 * @param array $quien array('doc' => …) o array('inscripcion' => …).
 * @return SticpaPagoLector|false|null false: no está apuntado. null: no ha contestado, se lee por la API.
 */
function sticpa_pago_lee($eventId, array $quien)
{
    if (!function_exists('sticpa_mw_configured') || !sticpa_mw_configured() || sticpa_mw_mode() === 'off') {
        return null;
    }
    if (isset($quien['doc'])) {
        $quien['doc'] = sticpa_dni_normalize($quien['doc']);
        if (strlen($quien['doc']) < 5) {
            return false;
        }
    }
    $r = sticpa_mw_post('/plugin/v1/pagos-evento', array('evento' => (string) $eventId) + $quien, 8000);
    if ($r['status'] !== 200 || !isset($r['json']['encontrada'])) {
        return null;
    }
    return $r['json']['encontrada'] ? new SticpaPagoLector($r['json']) : false;
}

/** El evento, que no cambia de un minuto a otro: por la API es casi un segundo en cada pantalla. */
function sticpa_pago_event_guardado($eventId, $today)
{
    $k = 'sticpa_pago_ev_' . md5(strtolower((string) $eventId));
    $event = get_transient($k);
    if (!is_array($event)) {
        $event = sticpa_pago_event(SugarRestApiCall::getObjSCP(), $eventId, $today);
        if ($event) {
            set_transient($k, $event, 10 * MINUTE_IN_SECONDS);
        }
    }
    return $event;
}

/**
 * Con la página ya enviada, se mira si hay un cobro con tarjeta que poner en su
 * sitio o un intento abandonado que cerrar. Antes se hacía con la persona
 * esperando. Lo que no dé tiempo lo hace cada noche el middleware.
 */
function sticpa_pago_despues(array $pagos, $esperando)
{
    $cierra = function_exists('litespeed_finish_request') ? 'litespeed_finish_request' : (function_exists('fastcgi_finish_request') ? 'fastcgi_finish_request' : '');
    $pagos = array_unique(array_filter($pagos));
    if (!$pagos || ($cierra === '' && !$esperando)) {
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if ($cierra !== '') {
        ignore_user_abort(true);
        $cierra();
    }
    $objSCP = SugarRestApiCall::getObjSCP();
    foreach ($objSCP ? $pagos : array() as $id) {
        // La página se recarga sola: que dos vueltas no coloquen el mismo cobro a la vez.
        $k = 'sticpa_pago_coloca_' . md5(strtolower($id));
        if (!get_transient($k)) {
            set_transient($k, 1, MINUTE_IN_SECONDS);
            sticpa_pay_claim($objSCP, $id);
            delete_transient($k);
        }
    }
}

/* ---- Lo que se enseña ---- */

/** Cómo se paga sin tarjeta, con los datos del correo de la inscripción. '' si no se saben. */
function sticpa_pago_transferencia_html($t)
{
    if (!is_array($t) || empty($t['iban'])) {
        return '';
    }
    $fila = function ($que, $valor, $copia = '') {
        return $valor === '' ? '' : '<div><dt>' . $que . '</dt><dd><span>' . esc_html($valor) . '</span>'
            . ($copia === '' ? '' : '<button type="button" class="ext-copiar" data-copia="' . esc_attr($copia) . '" aria-label="Copiar ' . esc_attr($que) . '">Copiar</button>') . '</dd></div>';
    };
    return '<div class="ext-como"><h2>Por transferencia</h2><dl>'
        . $fila('Titular', (string) $t['titular']) . $fila('Banco', (string) $t['banco'])
        . $fila('IBAN', (string) $t['iban'], str_replace(' ', '', (string) $t['iban'])) . $fila('Concepto', (string) $t['concepto']) . '</dl></div>'
        . (empty($t['bizum']) ? '' : '<div class="ext-como"><h2>Por Bizum</h2><p>En la app de tu banco, entra en Bizum y busca la opción de donar a una ONG.</p><dl>'
            . $fila('Código', (string) $t['bizum'], (string) $t['bizum']) . $fila('Concepto', (string) $t['concepto']) . '</dl>'
            . '<p>Después, contesta al correo de la inscripción diciendo que has pagado por Bizum, para que lo apuntemos.</p></div>')
        . '<script>document.querySelectorAll(".ext-copiar").forEach(function(b){b.onclick=function(){if(!navigator.clipboard)return;navigator.clipboard.writeText(b.dataset.copia).then(function(){b.textContent="Copiado";setTimeout(function(){b.textContent="Copiar"},2000)})}})</script>';
}

/** «Marta, Leo y Ona» (e Inés). */
function sticpa_pago_nombres(array $n)
{
    $ultimo = array_pop($n);
    return $n ? implode(', ', $n) . (preg_match('/^h?i(?!e)/iu', $ultimo) ? ' e ' : ' y ') . $ultimo : (string) $ultimo;
}

/**
 * Lo de toda la familia, sumado: cuánto queda, de quién y para cuándo.
 *
 * @return array queda, pagado, personas (nombre, queda, pagado, espera), fechas (Y-m-d => importe) y sin_partir.
 */
function sticpa_pago_familia(SticpaPagoLector $lector, array $event)
{
    $f = array('queda' => 0.0, 'pagado' => 0.0, 'personas' => array(), 'fechas' => array(), 'sin_partir' => false);
    $max = sticpa_pago_por_plazo($event['id'] ?? '');
    $vistos = array();
    foreach ((array) $lector->dato('miembros') as $m) {
        if ($m['estado'] === sticpa_registration_cancel_status()) {
            continue;
        }
        $p = array('nombre' => html_entity_decode((string) $m['nombre'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'queda' => 0.0, 'pagado' => 0.0, 'espera' => $m['estado'] === 'waiting_list');
        // Un compromiso puede ser de varios: cuenta una vez, en el primero.
        $lista = array_filter($p['espera'] ? array() : sticpa_pago_lista($lector, $m['id']), function ($x) use (&$vistos) {
            return !isset($vistos[$x['id']]) && ($vistos[$x['id']] = true);
        });
        $pendientes = array_filter($lista, function ($x) { return $x['estado'] === 'pendiente'; });
        $uno = reset($pendientes);
        // El plazo que le toca, el que se ofrece con tarjeta.
        $p['reg'] = $m['id'];
        $p['toca'] = $uno ?: null;
        $f['sin_partir'] = $f['sin_partir'] || ($max > 0 && count($lista) === 1 && $uno && $uno['importe'] > $max);
        foreach ($lista as $x) {
            $p[$x['estado'] === 'pagado' ? 'pagado' : 'queda'] += $x['importe'];
            if ($x['estado'] !== 'pagado') {
                $f['fechas'][$x['fecha']] = ($f['fechas'][$x['fecha']] ?? 0.0) + $x['importe'];
            }
        }
        $f['queda'] += $p['queda'];
        $f['pagado'] += $p['pagado'];
        $f['personas'][] = $p;
    }
    ksort($f['fechas']);
    return $f;
}

/** ¿Se vuelve del banco y ese pago aún sale pendiente? */
function sticpa_pago_familia_esperando(SticpaPagoLector $lector, array $q)
{
    $pago = (string) ($q['pago'] ?? '');
    foreach (($q['vuelta'] ?? '') === 'ok' && $pago !== '' ? (array) $lector->dato('pagos') : array() as $p) {
        if ($p['id'] === $pago) {
            return $p['status'] !== 'paid';
        }
    }
    return false;
}

/** Un botón de tarjeta por persona con algo pendiente. `$regId`: la inscripción de la página. */
function sticpa_pago_familia_tarjeta_html(array $event, array $personas, $regId, $esperado = '')
{
    $botones = '';
    foreach ($personas as $p) {
        $toca = $p['toca'] ?? null;
        if (!$toca || $p['espera'] || $toca['id'] === $esperado) {
            continue;
        }
        $botones .= '<form method="post" class="ext-pagar" action="' . esc_url(sticpa_pago_ver_url($event['id'], $regId)) . '"'
            . sticpa_pago_cargando_js('Abriendo el banco…') . '>'
            . '<input type="hidden" name="_n" value="' . esc_attr(wp_create_nonce('sticpa_pago_' . $event['id'])) . '">'
            . '<input type="hidden" name="cobrar" value="' . esc_attr($toca['id']) . '">'
            . '<input type="hidden" name="quien" value="' . esc_attr($p['reg']) . '">'
            . '<button type="submit" class="primary-button full-width"><span class="button-spinner" aria-hidden="true"></span><span>Pagar '
            . esc_html(sticpa_ext_pay_money($toca['importe'])) . ' de ' . esc_html($p['nombre']) . '</span></button></form>';
    }
    return $botones === '' ? '' : '<h2 class="ext-sub">Con tarjeta</h2>'
        . '<p class="helper-text">Se paga una persona cada vez.</p>' . $botones;
}

/** El resumen de la familia, para cuándo es cada pago y cómo se paga. */
function sticpa_pago_familia_ver_html(SticpaPagoLector $lector, array $event, $regId, array $q = array(), $aviso = '')
{
    $f = sticpa_pago_familia($lector, $event);
    $dinero = function ($n) {
        return esc_html(sticpa_ext_pay_money($n));
    };
    $nombres = array_column($f['personas'], 'nombre');
    $html = '<p class="ext-pagos__quien"><b>' . esc_html(sticpa_pago_nombres($nombres)) . '</b><span>'
        . esc_html(sticpa_pago_titulo($event)) . '</span></p>'
        . ($aviso !== '' ? '<div class="status-alert" role="alert">' . esc_html($aviso) . '</div>' : '');
    $vuelta = (string) ($q['vuelta'] ?? '');
    $esperando = sticpa_pago_familia_esperando($lector, $q);
    if ($f['sin_partir']) {
        sticpa_pago_avisa_tools();
        return $html . sticpa_pago_preparando_html($q);
    }
    $esperan = array_filter($f['personas'], function ($p) { return $p['espera']; });
    if ($esperan && count($esperan) === count($f['personas'])) {
        return $html . '<p class="helper-text">Estáis en lista de espera. No paguéis nada todavía: os escribiremos cuando tengáis plaza.</p>';
    }
    if ($f['queda'] + $f['pagado'] <= 0) {
        return $html . '<p class="helper-text">Todavía no hay ningún pago apuntado. Si os acabáis de apuntar, prueba en un rato.</p>';
    }
    $html .= '<div class="ext-total"><span>' . ($f['queda'] > 0 ? 'Os queda por pagar' : 'Está todo pagado') . '</span><b>' . $dinero($f['queda'] > 0 ? $f['queda'] : $f['pagado']) . '</b>'
        . ($f['queda'] > 0 && $f['pagado'] > 0 ? '<span>Ya habéis pagado ' . $dinero($f['pagado']) . ' de ' . $dinero($f['queda'] + $f['pagado']) . '</span>' : '')
        . '</div>';
    if ($esperando) {
        $html .= '<p class="helper-text"><b>Gracias.</b> Estamos esperando a que el banco lo confirme. Esta página se actualiza sola; no volváis a pagar ese pago.</p>';
    } elseif ($vuelta === 'ko' && $aviso === '') {
        $html .= '<div class="status-alert" role="alert">El pago no ha salido y no se ha cobrado nada. Puedes intentarlo otra vez.</div>';
    } elseif ($vuelta === 'ok') {
        $html .= '<p class="helper-text ext-pagos__gracias"><b>¡Gracias! Tu pago ya está apuntado.</b></p>';
    }
    $html .= '<ul class="ext-pagos ext-pagos--personas">';
    foreach ($f['personas'] as $p) {
        $html .= '<li class="ext-pagos__fila"><span>' . esc_html($p['nombre'])
            . ($p['queda'] > 0 && $p['pagado'] > 0 ? '<small>Pagado ' . $dinero($p['pagado']) . '</small>' : '') . '</span><b>'
            . ($p['espera'] ? 'En espera' : ($p['queda'] > 0 ? $dinero($p['queda']) : ($p['pagado'] > 0 ? 'Pagado' : $dinero(0)))) . '</b></li>';
    }
    $html .= '</ul>';
    if ($f['queda'] <= 0) {
        return $html;
    }
    // La tarjeta, lo primero.
    $html .= sticpa_pago_familia_tarjeta_html($event, $f['personas'], $regId, $esperando ? (string) $q['pago'] : '');
    $toca = array_key_first($f['fechas']);
    if (count($f['fechas']) > 1 || $toca !== '') {
        $html .= '<h2 class="ext-sub">Cuándo se paga</h2><ul class="ext-pagos">';
        foreach ($f['fechas'] as $dia => $importe) {
            $ts = $dia !== '' ? strtotime((string) $dia) : false;
            $html .= '<li class="ext-pagos__fila' . ($dia === $toca ? ' is-toca' : '') . '"><span class="ext-pagos__punto" aria-hidden="true"></span><span>'
                . ($ts ? 'Hasta el ' . esc_html(date_i18n('j \d\e F', $ts)) : 'Pendiente') . '</span><b>' . $dinero($importe) . '</b></li>';
        }
        $html .= '</ul>';
    }
    $como = sticpa_pago_transferencia_html($lector->dato('transferencia'));
    return $html . '<h2 class="ext-sub">O todo junto, sin tarjeta' . (count($f['fechas']) > 1 ? ': ahora ' . $dinero($f['fechas'][$toca]) : '') . '</h2>'
        . ($como !== '' ? $como : '<p class="helper-text">Por transferencia: los datos están en el correo de la inscripción.</p>')
        . '<p class="helper-text">¿Ya lo habéis pagado? Tarda unos días en salir aquí: no lo paguéis otra vez.</p>';
}
