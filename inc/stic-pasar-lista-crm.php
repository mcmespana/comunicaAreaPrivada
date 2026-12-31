<?php
/**
 * PASAR LISTA — consultas y escrituras contra el CRM.
 * ----------------------------------------------------------------------------
 * La lógica de curso, sesiones y porcentajes vive en inc/stic-pasar-lista.php
 * (sin CRM, con tests). Aquí está lo que habla con SinergiaCRM.
 *
 * TODOS los nombres técnicos de este archivo están VERIFICADOS contra la
 * instancia con get_module_fields. No se inventa ninguno: si hace falta uno
 * nuevo, primero se comprueba (ver CLAUDE.md).
 *
 *   ajmcm_GRUPOS                  code · name · level · cursos_c
 *     ├─ ajmcm_grupos_accounts                        → Accounts (delegación)
 *     ├─ ajmcm_grupos_stic_contacts_relationships     → stic_Contacts_Relationships
 *     └─ lis_listas_ajmcm_grupos                      → LIS_listas
 *   stic_Contacts_Relationships   relationship_type · role · start_date · end_date
 *     └─ stic_contacts_relationships_contacts         → Contacts
 *   stic_Sessions                 start_date · end_date
 *     ├─ stic_sessions_stic_events                    → stic_Events
 *     ├─ stic_attendances_stic_sessions               → stic_Attendances
 *     └─ lis_listas_stic_sessions                     → LIS_listas
 *   stic_Attendances              status · start_date · duration
 *     └─ stic_attendances_stic_registrations          → stic_Registrations
 *   LIS_listas                    estado · pasada_el · n_asistieron · n_faltaron
 *
 * CACHÉ. Dos vidas distintas, dos transients (§5 del diseño):
 *   estructura (grupos y quién está en ellos) → cambia una vez al año, TTL largo
 *   estado     (asistencias y listas)         → cambia cada sábado, TTL corto
 * La clave SIEMPRE lleva la delegación: un transient de WordPress no lo protege
 * el grupo de seguridad del CRM, así que si la clave no distingue delegación,
 * un monitor de Castellón podría leer la caché de Valencia.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Claves internas del desplegable `estado` de `LIS_listas`.
 *
 * La API no devuelve las opciones de los enum (comprobado), así que no se
 * pueden leer: se declaran aquí y se pueden corregir con un filtro sin tocar
 * código si en el CRM se llaman de otra forma.
 */
function sticpa_pl_lista_estados()
{
    return apply_filters('sticpa_pl_lista_estados', array(
        'pasada' => 'pasada',
        'omitida' => 'omitida',
    ));
}

/**
 * Valores de `relationship_type` que nos interesan de las relaciones.
 *
 * `grupo` es el papel de los +18 en su grupo de referencia (COM y en adelante):
 * no son "participante_mic_com" pero sí cuentan como participantes del grupo a
 * todos los efectos de la lista y del recuento.
 */
/**
 * De dos listas de la misma sesión y grupo, cuál manda.
 *
 * `pasada` gana a `omitida` —una lista pasada es un hecho y una omitida es una
 * ausencia de hecho— y, entre dos del mismo estado, la más reciente. Lo que
 * importa no es tanto el criterio como que sea SIEMPRE EL MISMO: si el orden
 * lo pone el CRM, el guardado y la relectura pueden coger listas distintas.
 */
function sticpa_pl_lista_gana($nueva, $actual)
{
    $estados = sticpa_pl_lista_estados();
    $rank = function ($l) use ($estados) {
        return ((string) $l['estado'] === (string) $estados['pasada']) ? 1 : 0;
    };
    $rn = $rank($nueva);
    $ra = $rank($actual);
    if ($rn !== $ra) {
        return $rn > $ra;
    }
    $tn = strtotime((string) $nueva['pasada_el']);
    $ta = strtotime((string) $actual['pasada_el']);
    if ($tn !== $ta) {
        return (int) $tn > (int) $ta;
    }
    return strcmp((string) $nueva['id'], (string) $actual['id']) > 0;   // estable
}

function sticpa_pl_rel_types()
{
    return apply_filters('sticpa_pl_rel_types', array(
        'participante' => array('participante_mic_com', 'grupo'),
        'monitor' => array('monitor'),
    ));
}

/**
 * ¿Qué papel tiene esta relación? Comparación tolerante (subcadena, sin
 * mayúsculas) por la misma razón que en sticpa_detect_role_from_relationship:
 * no queremos depender de la clave interna exacta para algo tan básico.
 */
function sticpa_pl_rel_role($raw)
{
    $v = function_exists('mb_strtolower') ? mb_strtolower((string) $raw, 'UTF-8') : strtolower((string) $raw);
    if (trim($v) === '') {
        return '';
    }
    foreach (sticpa_pl_rel_types() as $role => $needles) {
        foreach ((array) $needles as $needle) {
            if ($needle !== '' && strpos($v, strtolower($needle)) !== false) {
                return $role;
            }
        }
    }
    return '';
}

// ---------------------------------------------------------------------------
// Delegación y caché
// ---------------------------------------------------------------------------

/**
 * La delegación del usuario conectado, que es su `assigned_user_id`.
 *
 * De ahí cuelga el grupo de seguridad del CRM, así que es también el criterio
 * de "lo mío": un monitor solo ve lo de su delegación. Se guarda en sesión
 * porque no cambia mientras dure el login.
 */
/**
 * Fija (o consulta) la delegación a mano, sin sesión.
 *
 * La usa el calentador de caché: lo llama el Guardián Nocturno desde GitHub
 * Actions, donde no hay ni login ni `$_SESSION`, y tiene que poder decir "ahora
 * trabaja como si fueras de Castellón". Con `null` solo consulta; con `''` se
 * quita. Un estático y no una global para que no se pueda tocar desde fuera por
 * accidente.
 */
function sticpa_pl_delegation_forced($set = null)
{
    static $forced = '';
    if ($set !== null) {
        $forced = (string) $set;
    }
    return $forced;
}

/**
 * La delegación CON LA QUE SE TRABAJA en Pasar Lista, Mis Grupos y
 * Coordinación: la de la ficha (`sticpa_pl_home_delegation()`) o, si quien
 * entra colabora con otra delegación y la ha elegido en el selector, esa
 * (`sticpa_pl_active_delegation()`). Ver «Varias delegaciones» en
 * docs/comunica/PASAR-LISTA-COORDINACION.md (23/10/2026).
 *
 * Lo PERSONAL (a qué eventos puede apuntarse, de quién es su inscripción o su
 * pago) sigue con la de la ficha: eso llama a sticpa_pl_home_delegation().
 */
function sticpa_pl_delegation($objSCP)
{
    // Puesta a mano (calentador de caché): manda sobre todo lo demás. Va
    // primero para que ni siquiera se mire la sesión, que en ese contexto es de
    // otro o no existe.
    $forced = sticpa_pl_delegation_forced();
    if ($forced !== '') {
        return $forced;
    }
    $home = sticpa_pl_home_delegation($objSCP);
    $active = sticpa_pl_active_delegation();
    return ($active !== '' && $active !== $home) ? $active : $home;
}

/**
 * La delegación de la FICHA de quien entra (`Contacts.assigned_user_id`). Es la
 * suya de siempre, aunque colabore con otra.
 */
function sticpa_pl_home_delegation($objSCP)
{
    $forced = sticpa_pl_delegation_forced();
    if ($forced !== '') {
        return $forced;
    }
    // El login ya la guarda (inc/stic-magic-login.php): no hay que preguntarla.
    if (!empty($_SESSION['scp_user_assigned_user_id'])) {
        return $_SESSION['scp_user_assigned_user_id'];
    }
    if (!empty($_SESSION['scp_pl_delegation'])) {
        return $_SESSION['scp_pl_delegation'];
    }
    // Los flujos de login que no la guardan (los que no pasan por el enlace
    // mágico) sí obligan a preguntarla, una vez por sesión.
    $userId = isset($_SESSION['scp_user_id']) ? $_SESSION['scp_user_id'] : '';
    if (!$userId) {
        return '';
    }
    $module = function_exists('getDestinationModule') ? getDestinationModule() : 'Contacts';
    $detail = $objSCP->getRecordDetail($userId, $module, array('id', 'assigned_user_id'));
    $val = isset($detail->entry_list[0]->name_value_list->assigned_user_id->value)
        ? $detail->entry_list[0]->name_value_list->assigned_user_id->value
        : '';
    $_SESSION['scp_pl_delegation'] = $val;
    return $val;
}

/**
 * Clave de transient. Lleva delegación y curso SIEMPRE.
 *
 * Sin la delegación en la clave, dos delegaciones compartirían caché y el grupo
 * de seguridad del CRM no lo impediría: la caché vive en WordPress.
 */
/**
 * La otra delegación elegida en el selector, o '' si no hay ninguna.
 *
 * Va atada al perfil que la eligió (`scp_user_id`): si una madre pasa a ver a
 * su hija, la hija no hereda la delegación de trabajo de la madre. Se comprueba
 * al elegirla (sticpa_pl_set_active_delegation()) y otra vez cada vez que se
 * pinta el selector.
 */
function sticpa_pl_active_delegation()
{
    $active = isset($_SESSION['scp_pl_deleg_activa']) ? (string) $_SESSION['scp_pl_deleg_activa'] : '';
    $owner = isset($_SESSION['scp_pl_deleg_activa_de']) ? (string) $_SESSION['scp_pl_deleg_activa_de'] : '';
    $userId = isset($_SESSION['scp_user_id']) ? (string) $_SESSION['scp_user_id'] : '';
    if ($active === '' || $userId === '' || $owner !== $userId) {
        return '';
    }
    return $active;
}

/** «MCM Burriana» → «Burriana». */
function sticpa_pl_deleg_label($name)
{
    return trim((string) preg_replace('/^\s*MCM\s+/i', '', html_entity_decode((string) $name, ENT_QUOTES, 'UTF-8')));
}

/**
 * Las delegaciones en las que trabaja quien entra: la de su ficha y cada una
 * en la que tenga una relación VIGENTE de equipo (monitor, coordinación o
 * acompañamiento) asignada a ella. Lo de participante no cuenta: un chaval no
 * trabaja en ninguna delegación.
 *
 * Caso real (23/10/2026): David Soler y Jesús Segarra son de Castellón y
 * coordinan Burriana; David además lleva un grupo allí. Con esto ven las dos.
 *
 * Devuelve array(id => nombre), la de la ficha primero. Sale de
 * sticpa_pl_mis_rels(), la consulta que ya se hace al entrar: cero llamadas.
 */
function sticpa_pl_team_delegations($objSCP)
{
    $home = (string) sticpa_pl_home_delegation($objSCP);
    $userId = isset($_SESSION['scp_user_id']) ? (string) $_SESSION['scp_user_id'] : '';
    $out = array();
    if ($home !== '') {
        $out[$home] = '';
    }
    if ($userId === '' || sticpa_pl_delegation_forced() !== '') {
        return $out;
    }
    $now = sticpa_pl_now();
    foreach ((array) sticpa_pl_mis_rels($objSCP, $userId) as $rel) {
        $v = isset($rel->name_value_list) ? $rel->name_value_list : null;
        if (!$v) {
            continue;
        }
        $type = isset($v->relationship_type->value) ? strtolower((string) $v->relationship_type->value) : '';
        $equipo = ($type === 'monitor' || strpos($type, 'coordinaci') !== false || strpos($type, 'acompan') !== false);
        if (!$equipo) {
            continue;
        }
        $end = isset($v->end_date->value) ? trim((string) $v->end_date->value) : '';
        if ($end !== '') {
            $endTs = strtotime($end . ' 23:59:59');
            if ($endTs && $endTs < $now) {
                continue;
            }
        }
        if (isset($v->active->value) && (string) $v->active->value === '0') {
            continue;
        }
        $deleg = isset($v->assigned_user_id->value) ? trim((string) $v->assigned_user_id->value) : '';
        if ($deleg === '') {
            continue;
        }
        $name = isset($v->assigned_user_name->value) ? sticpa_pl_deleg_label($v->assigned_user_name->value) : '';
        if (!isset($out[$deleg]) || ($out[$deleg] === '' && $name !== '')) {
            $out[$deleg] = $name;
        }
    }
    foreach ($out as $id => $name) {
        if ($name === '') {
            $out[$id] = ($id === $home) ? __('Tu delegación', 'sticpa') : __('Otra delegación', 'sticpa');
        }
    }
    return $out;
}

/**
 * Elige la delegación de trabajo. Solo una de sticpa_pl_team_delegations(): lo
 * que llegue en la petición nunca abre otra delegación por sí solo. Elegir la
 * de la ficha es volver a lo normal. Devuelve si se ha aceptado.
 */
function sticpa_pl_set_active_delegation($objSCP, $id)
{
    $id = sticpa_pl_safe_id($id);
    $home = (string) sticpa_pl_home_delegation($objSCP);
    if ($id === '' || $id === $home) {
        unset($_SESSION['scp_pl_deleg_activa'], $_SESSION['scp_pl_deleg_activa_de'], $_SESSION['scp_pl_deleg_auto']);
        return $id !== '';
    }
    $allowed = sticpa_pl_team_delegations($objSCP);
    if (!isset($allowed[$id])) {
        return false;
    }
    $_SESSION['scp_pl_deleg_activa'] = $id;
    $_SESSION['scp_pl_deleg_activa_de'] = isset($_SESSION['scp_user_id']) ? (string) $_SESSION['scp_user_id'] : '';
    return true;
}

/**
 * Un enlace a un grupo de OTRA de sus delegaciones (o una lista que se quedó en
 * el móvil y se manda después de cambiar) se abre en la delegación del grupo,
 * en vez de acabar en «Elige un grupo». Solo entre las suyas
 * (sticpa_pl_team_delegations()); si no está en ninguna, se queda como estaba.
 * Una consulta de grupos por delegación probada, y solo cuando no está en la
 * actual. Devuelve si ha cambiado.
 */
function sticpa_pl_follow_group_delegation($objSCP, $groupId)
{
    $groupId = sticpa_pl_safe_id($groupId);
    if ($groupId === '') {
        return false;
    }
    $groups = sticpa_pl_groups($objSCP);
    if (isset($groups[$groupId])) {
        return false;
    }
    $delegs = sticpa_pl_team_delegations($objSCP);
    if (count($delegs) < 2) {
        return false;
    }
    $current = (string) sticpa_pl_delegation($objSCP);
    foreach (array_keys($delegs) as $deleg) {
        if ((string) $deleg === $current) {
            continue;
        }
        sticpa_pl_set_active_delegation($objSCP, $deleg);
        // La de la ficha está siempre en la lista, también sin papel de equipo en ella.
        if (function_exists('sticpa_equipo_es_del_equipo') && !sticpa_equipo_es_del_equipo()) {
            continue;
        }
        $other = sticpa_pl_groups($objSCP);
        if (isset($other[$groupId])) {
            return true;
        }
    }
    sticpa_pl_set_active_delegation($objSCP, $current);
    return false;
}

/**
 * ¿Es de la delegación con la que se trabaja esta relación de quien entra?
 * Una relación sin delegación cuenta solo en la de su ficha (las antiguas).
 * Sin esto, una coordinación de Burriana hacía coordinador DE CASTELLÓN a
 * quien es de Castellón (el alcance no miraba la delegación).
 */
function sticpa_pl_rel_en_mi_delegacion($objSCP, $v)
{
    $deleg = (string) sticpa_pl_delegation($objSCP);
    $of = isset($v->assigned_user_id->value) ? trim((string) $v->assigned_user_id->value) : '';
    if ($of === '') {
        return $deleg === (string) sticpa_pl_home_delegation($objSCP);
    }
    return $of === $deleg;
}

/**
 * El selector de delegación: «Castellón · Burriana», debajo de la cabecera de
 * las pantallas de equipo. Solo sale a quien trabaja en más de una (cadena
 * vacía para todos los demás). Cada pastilla vuelve a la misma pantalla con
 * `delegacion=<id>`, que recoge sticpa_pl_maybe_refresh().
 */
function sticpa_pl_deleg_switch_html($objSCP, $page)
{
    $delegs = sticpa_pl_team_delegations($objSCP);
    // La elegida ya no es de esta persona (se cerró su relación): vuelve a la suya.
    $active = sticpa_pl_active_delegation();
    if ($active !== '' && !isset($delegs[$active])) {
        sticpa_pl_set_active_delegation($objSCP, '');
    }
    // Sin papel en la de su ficha (inc/stic-equipo.php, sticpa_equipo_ir_a_su_delegacion()): esa pestaña no abriría nada.
    if (!empty($_SESSION['scp_pl_deleg_auto']) && sticpa_pl_active_delegation() !== '') {
        unset($delegs[(string) sticpa_pl_home_delegation($objSCP)]);
    }
    if (count($delegs) < 2) {
        return '';
    }
    $current = (string) sticpa_pl_delegation($objSCP);
    $page = preg_replace('/[^a-z0-9_]/', '', (string) $page);
    // Las mismas pestañas de siempre (.pl-tabs): los nombres de las
    // delegaciones ya dicen qué se elige.
    $html = '<nav class="pl-tabs" aria-label="' . esc_attr__('Delegación', 'sticpa') . '">';
    foreach ($delegs as $id => $name) {
        $href = '?internalpage=' . $page . '&delegacion=' . rawurlencode($id);
        $on = ($id === $current);
        $html .= '<a class="pl-tab' . ($on ? ' is-active' : '') . '" href="' . esc_url($href) . '"'
            . ($on ? ' aria-current="page"' : '') . '>' . esc_html($name) . '</a>';
    }
    return $html . '</nav>';
}

function sticpa_pl_cache_key($what, $objSCP = null, $extra = '')
{
    $deleg = $objSCP ? sticpa_pl_delegation($objSCP) : (isset($_SESSION['scp_pl_delegation']) ? $_SESSION['scp_pl_delegation'] : 'nodeleg');
    $course = sticpa_pl_course_for();
    // La GENERACIÓN va dentro de la clave. Ver sticpa_pl_flush(): es lo que
    // permite invalidar de golpe las cachés cuya clave lleva un id dentro
    // (las personas de un grupo, las inscripciones de un evento…), que no se
    // pueden borrar por nombre porque no se sabe cuáles hay.
    $gen = sticpa_pl_cache_gen(sticpa_pl_cache_family($what), $deleg);
    $key = 'sticpa_pl_' . $what . '_' . md5($gen . '|' . $deleg . '|' . $course['label'] . '|' . $extra);
    return $key;
}

/**
 * A qué familia pertenece cada caché: 'state' o 'struct'.
 *
 * El estado cambia cada sábado y se invalida al guardar una lista. La
 * estructura (grupos, personas de un grupo, quién coordina) cambia cuando
 * alguien toca el CRM, y de eso solo se entera el botón de refrescar.
 */
function sticpa_pl_cache_family($what)
{
    // Lo que se invalida al guardar una lista. El resto es estructura, que es
    // el defecto seguro: colarse en 'state' haría que un dato de estructura se
    // borrase cada cinco minutos y se volviera a pedir al CRM.
    //
    // 'listas' y 'attrange' son los cargadores de colección: LAS LISTAS y LAS
    // ASISTENCIAS de toda la delegación. Son estado puro —cambian justo cuando
    // alguien guarda—, pero al llamarse así caían en 'struct' por el defecto, y
    // `sticpa_pl_flush($objSCP, 'state')` de después de guardar no las tiraba.
    // Se salvaba por el TTL de cinco minutos, o sea que la lista que acababas
    // de pasar tardaba hasta cinco minutos en aparecer.
    // 'evins': las inscripciones de un evento para pasar lista en él
    // (inc/stic-pasar-lista-eventos.php). El día de la salida cambian, y el
    // guardado tiene que ver al momento a quien se acaba de apuntar.
    $state = array('state', 'streaks', 'listas', 'attrange', 'marks', 'avisos', 'evins', 'evpers');
    return in_array((string) $what, $state, true) ? 'state' : 'struct';
}

/**
 * El número de generación de una familia de cachés.
 *
 * Va en `wp_options` y no en un transient a propósito: si se perdiera, el
 * contador volvería a 1 y las claves viejas —que siguen ahí hasta que caduquen—
 * volverían a acertar. Es decir, resucitaría datos ya invalidados.
 */
function sticpa_pl_cache_gen($family, $deleg)
{
    if (!function_exists('get_option')) {
        return 1;
    }
    $gen = (int) get_option(sticpa_pl_cache_gen_option($family, $deleg), 1);
    return ($gen > 0) ? $gen : 1;
}

/** El nombre de la opción donde vive el contador. */
function sticpa_pl_cache_gen_option($family, $deleg)
{
    return 'sticpa_pl_gen_' . preg_replace('/[^a-z]/', '', (string) $family) . '_' . md5((string) $deleg);
}

/** TTL de la estructura: cambia una vez al año, así que se cachea de verdad. */
function sticpa_pl_ttl_structure()
{
    // 24 h y no 12: lo que hay dentro (grupos, personas, eventos, sesiones,
    // inscripciones) cambia a ritmo de curso, y con 12 h la caché caducaba a
    // media tarde del sábado — justo cuando se usa. El calentado nocturno la
    // deja hecha cada madrugada, y el botón de refrescar sigue estando para
    // quien acaba de tocar el CRM y quiere verlo ya.
    //
    // Con el middleware (inc/stic-middleware.php), 1 h: la base contesta en
    // décimas y así lo que se toca en el CRM se ve el mismo día sin pulsar
    // refrescar (decisión `cache-plugin` del plan del middleware).
    $ttl = (function_exists('sticpa_mw_on') && sticpa_mw_on()) ? HOUR_IN_SECONDS : 24 * HOUR_IN_SECONDS;
    return (int) apply_filters('sticpa_pl_ttl_structure', $ttl);
}

/** TTL del estado: cambia cada sábado y se invalida al guardar. */
function sticpa_pl_ttl_state()
{
    // Con el middleware, casi sin caché: 30 s, lo justo para no repetir la misma
    // lectura varias veces al pintar UNA pantalla (sticpa_pl_lista() pide el
    // índice de listas una vez por grupo). Guardar la tira igual.
    $ttl = (function_exists('sticpa_mw_on') && sticpa_mw_on()) ? 30 : 5 * MINUTE_IN_SECONDS;
    return (int) apply_filters('sticpa_pl_ttl_state', $ttl);
}

/**
 * ¿Estamos recolectando peticiones para lanzarlas en paralelo?
 *
 * Mientras se recolecta, los cargadores se ejecutan SIN CRM (ver
 * `SugarRestApiCall::collect()`): salen vacíos a propósito, así que ni se
 * cachea lo que devuelven ni se disparan sus respaldos.
 */
function sticpa_pl_collecting()
{
    return class_exists('SugarRestApiCall') && SugarRestApiCall::isCollecting();
}

/**
 * Las filas de un cargador por el middleware (inc/stic-middleware.php), con la
 * forma de la API, o null si hay que leerlo por la API como siempre.
 */
function sticpa_pl_mw($objSCP, $recurso, $params = array())
{
    return function_exists('sticpa_mw_rows') ? sticpa_mw_rows($objSCP, $recurso, $params) : null;
}

/** ¿La última lectura de ese recurso salió del middleware? Entonces sobran los respaldos de la API. */
function sticpa_pl_mw_ultimo($recurso)
{
    return function_exists('sticpa_mw_ultimo') && sticpa_mw_ultimo($recurso);
}

/**
 * UNA TANDA: ejecuta los cargadores en paralelo en vez de en fila.
 *
 * Se le pasa una función que llama a los cargadores que hacen falta. Se corre
 * dos veces: la primera en modo recolecta (no toca el CRM, solo apunta qué
 * consultas harían falta — las que ya están en caché no apuntan nada), y con
 * esa lista se lanza UNA tanda paralela. Después, quien llame ejecuta los
 * cargadores de verdad y cada uno encuentra su respuesta ya traída.
 *
 * Por qué así y no con una lista de consultas escrita a mano: los `fields` de
 * cada consulta viven en su cargador y ahí se quedan. Una segunda copia se
 * desincronizaría — y una consulta que pide campos distintos no acierta en el
 * memo, así que se pagaría DOS veces sin que nadie se enterara.
 *
 * Si el hosting no tiene `curl_multi`, o la recolecta no encuentra al menos dos
 * consultas, esto no hace nada y todo sigue funcionando en serie.
 *
 * @return int cuántas respuestas se han dejado listas.
 */
function sticpa_pl_prime($objSCP, callable $cargadores)
{
    // Se le pregunta AL CLIENTE, no a la clase: quien no sepa recolectar sigue
    // funcionando en serie sin enterarse.
    if (!is_object($objSCP)
        || !method_exists($objSCP, 'collectRequests')
        || !method_exists($objSCP, 'callMany')) {
        return 0;
    }
    // Una tanda dentro de otra no hace nada: la recolecta de fuera ya apunta lo
    // que pidan sus cargadores (y mandar aquí el lote lo partiría en dos).
    if (sticpa_pl_collecting()) {
        return 0;
    }
    // Lo que va por el middleware sale en UNA petición aunque el hosting no
    // sepa paralelizar: la recolecta se hace igual.
    $mw = function_exists('sticpa_mw_on') && sticpa_mw_on();
    $multi = (!class_exists('SugarRestApiCall') || SugarRestApiCall::supportsMulti())
        && apply_filters('sticpa_pl_paralelo', true);
    if (!$mw && !$multi) {
        return 0;
    }
    $peticiones = $objSCP->collectRequests($cargadores);
    // Los cargadores que van por el middleware han apuntado su recurso en vez
    // de una consulta a la API: va todo en un lote. Si el lote falla entero, se
    // recolecta otra vez —ahora el middleware ya no se intenta— y la tanda sale
    // por la API como siempre.
    if ($mw && !sticpa_mw_flush_pending()) {
        $peticiones = $objSCP->collectRequests($cargadores);
    }
    if (!$multi || count($peticiones) < 2) {
        return 0;   // una sola consulta no gana nada por ir «en paralelo»
    }
    return (int) $objSCP->callMany($peticiones);
}

/**
 * TTL de un resultado VACÍO. Corto, y por una razón concreta.
 *
 * Una colección vacía puede significar dos cosas muy distintas: «no hay nada»
 * (un grupo sin monitores) o «el CRM no ha contestado» (un tiempo de espera
 * agotado, un 400 por un filtro que rechaza). Se guardaban las dos igual, con
 * el TTL de la estructura: DOCE HORAS. Así, un solo hipo del CRM un sábado a
 * las cinco dejaba el grupo «sin participantes con relación vigente» hasta la
 * madrugada, con el monitor pulsando refrescar sin entender nada — y el mapa de
 * inscripciones vacío, que es lo que impide escribir cualquier asistencia.
 *
 * Con esto, un vacío se reintenta en un par de minutos y un vacío de verdad
 * sigue cacheado (solo se comprueba más a menudo, que es barato).
 */
function sticpa_pl_ttl_empty()
{
    return (int) apply_filters('sticpa_pl_ttl_empty', 2 * MINUTE_IN_SECONDS);
}

/**
 * Guarda en caché con la regla de arriba: lo vacío caduca enseguida.
 *
 * Se usa en los cargadores de COLECCIÓN. Los que guardan un valor envuelto
 * (`array('sig' => …)`, `array('is' => …)`) nunca están vacíos y conservan su
 * TTL completo, que es lo que queremos.
 */
function sticpa_pl_cache_put($key, $value, $ttl)
{
    $ttl = (int) $ttl;
    if ($ttl <= 0) {
        return;
    }
    // Durante la recolecta los cargadores corren sin CRM y salen vacíos:
    // guardar eso dejaría la caché envenenada con vacíos que no son datos.
    if (sticpa_pl_collecting()) {
        return;
    }
    if (is_array($value) && empty($value)) {
        $vacio = sticpa_pl_ttl_empty();
        $ttl = ($vacio > 0 && $vacio < $ttl) ? $vacio : $ttl;
    }
    set_transient($key, $value, $ttl);
}

/**
 * Tira la caché. `$scope`:
 *   'state'  → solo asistencias y listas (lo normal tras guardar)
 *   'all'    → también la estructura (el botón de refrescar de la pantalla)
 */
function sticpa_pl_flush($objSCP = null, $scope = 'state')
{
    if (!function_exists('update_option')) {
        return;
    }
    $deleg = $objSCP ? sticpa_pl_delegation($objSCP) : (isset($_SESSION['scp_pl_delegation']) ? $_SESSION['scp_pl_delegation'] : 'nodeleg');

    // Se SUBE LA GENERACIÓN en vez de borrar transients por nombre.
    //
    // Antes se borraban cuatro claves fijas ('state', 'streaks', 'structure',
    // 'sessions') de las DOCE que se usan, así que el botón de refrescar dejaba
    // intactas las personas de cada grupo, quién coordina, los grupos, las
    // inscripciones… Y esas no se pueden borrar por nombre ni queriendo: su
    // clave lleva dentro el id del grupo o del evento, y no hay forma de saber
    // qué ids hay cacheados. Subiendo un contador que va DENTRO de la clave,
    // todas dejan de acertar a la vez y caducan solas.
    // Y las respuestas que la tanda paralela trajo ANTES de esta escritura: son
    // una foto vieja, y quien las consumiera después las guardaría como frescas
    // con las 24 h por delante.
    if (class_exists('SugarRestApiCall')) {
        SugarRestApiCall::forgetMemo();
    }
    if (function_exists('sticpa_mw_forget')) {
        sticpa_mw_forget();
    }

    // 'struct' también se entiende: se usaba (al crear una inscripción) y aquí
    // solo existían 'state' y 'all', así que caía en 'state' y la estructura
    // se quedaba 24 horas vieja sin que nada fallara (26/09/2026).
    if ($scope === 'all') {
        $families = array('state', 'struct');
    } elseif ($scope === 'struct') {
        $families = array('struct');
    } else {
        $families = array('state');
    }
    foreach ($families as $family) {
        $option = sticpa_pl_cache_gen_option($family, $deleg);
        $gen = (int) get_option($option, 1);
        update_option($option, ($gen > 0 ? $gen : 1) + 1);
    }
}

/**
 * El selector de delegación (sticpa_pl_deleg_switch_html()): `?delegacion=<id>`.
 * Lo aplica primero la puerta de las páginas del equipo
 * (sticpa_equipo_puede_abrir()), para que el papel se mire en la delegación que
 * se va a enseñar. Repetirlo no cambia nada.
 */
function sticpa_pl_maybe_switch_delegation($objSCP)
{
    if (isset($_GET['delegacion']) && is_string($_GET['delegacion'])) {
        sticpa_pl_set_active_delegation($objSCP, wp_unslash($_GET['delegacion']));
    }
}

/**
 * El botón de refrescar de cualquier pantalla: `?refrescar=1`.
 *
 * Va aquí y no repetido en cada página porque ya pasó: el botón estaba pintado
 * en las cuatro pantallas y el `flush` solo en dos, así que en el árbol de
 * grupos —justo donde más se toca, porque es donde se ve que falta alguien— el
 * botón no hacía NADA. Un botón que no hace nada es peor que no tenerlo: se
 * pulsa, no cambia, y se concluye que el dato del CRM está mal.
 *
 * Tira las DOS familias ('all'), que es lo que hace falta cuando alguien acaba
 * de tocar el CRM y quiere verlo ya: los grupos y las personas son 'struct', y
 * con un flush de 'state' se seguirían viendo los de antes hasta 12 horas.
 *
 * @return bool true si se ha refrescado (para que la pantalla lo pueda decir).
 */
function sticpa_pl_maybe_refresh($objSCP)
{
    sticpa_pl_maybe_switch_delegation($objSCP);
    if (empty($_REQUEST['refrescar'])) {
        return false;
    }
    sticpa_pl_flush($objSCP, 'all');
    return true;
}

// ---------------------------------------------------------------------------
// Lectura: estructura
// ---------------------------------------------------------------------------

/**
 * Los grupos de la delegación, con etapa, curso escolar y código.
 *
 * Se filtra por `assigned_user_id`, que es lo que marca la delegación, y por
 * nada más: el registro del grupo no tiene ningún campo que diga de qué año
 * académico es, así que no hay por dónde filtrarlo aquí. Lo que sí tiene año es
 * la RELACIÓN de cada persona con el grupo (`start_date` / `end_date`), y de eso
 * se encarga sticpa_pl_group_people().
 *
 * Si algún día molestan los grupos que ya no tienen a nadie, el recuento que
 * deja cada noche el Guardián (`ajmcm_n_participantes_c`) permite esconderlos
 * sin una consulta por grupo. Hoy no molestan: en Castellón los 27 grupos de la
 * delegación son los del curso.
 */
function sticpa_pl_groups($objSCP)
{
    $cacheKey = sticpa_pl_cache_key('structure', $objSCP);
    $ttl = sticpa_pl_ttl_structure();
    if ($ttl > 0) {
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
    }

    $deleg = sticpa_pl_delegation($objSCP);
    if (!$deleg) {
        return array();
    }

    $query = "ajmcm_grupos.assigned_user_id = '" . sticpa_pl_safe_id($deleg) . "'";

    // `ajmcm_segmento_com_c` puede no existir todavía. La API devuelve un error
    // si se pide un campo inexistente, así que se pide aparte y se cae con
    // elegancia: sin segmento, el alcance por etapa sigue funcionando.
    // Los cuatro campos del recuento nocturno entran GRATIS en esta consulta:
    // es justo por lo que se eligió guardarlos en el grupo en vez de en un
    // módulo aparte (PASAR-LISTA-RECUENTOS.md). Los rellena el Guardián.
    $fields = array(
        'id', 'name', 'code', 'level', 'cursos_c',
        'ajmcm_n_participantes_c', 'ajmcm_n_monitores_c',
        'ajmcm_monitores_c', 'ajmcm_recuento_al_c',
    );
    if (sticpa_pl_has_segmento()) {
        $fields[] = 'ajmcm_segmento_com_c';
    }
    // La casilla de «entra en Pasar Lista». Va en la MISMA consulta: no cuesta
    // una llamada, solo una columna más.
    $campoActivo = sticpa_pl_has_grupo_activo() ? sticpa_pl_grupo_activo_field() : '';
    if ($campoActivo !== '') {
        $fields[] = $campoActivo;
    }
    // Por el middleware (paso 1a) si la casilla es la de siempre: es la columna
    // que lee la base. Si no contesta, por la API.
    $rows = ($campoActivo === '' || $campoActivo === 'ajmcm_pasar_lista_c') ? sticpa_pl_mw($objSCP, 'groups') : null;
    if ($rows === null) {
        $rows = $objSCP->getRecordsModule('ajmcm_GRUPOS', $query, $fields);
    }

    $groups = array();
    if (is_array($rows)) {
        foreach ($rows as $row) {
            $v = $row->name_value_list;
            $id = isset($v->id->value) ? $v->id->value : '';
            if (!$id) {
                continue;
            }
            // `cursos_c` es el CURSO ESCOLAR del grupo ("1º ESO", "Adultos"),
            // que es lo que se enseña en la línea de datos. NO es el año
            // académico: aquí no se filtra por él porque no hay ningún campo del
            // grupo que lo lleve. Qué gente está este curso lo dice la vigencia
            // de sus relaciones, y eso lo resuelve sticpa_pl_group_people().
            $cursos = isset($v->cursos_c->value) ? (string) $v->cursos_c->value : '';
            $label = sticpa_pl_group_label(
                isset($v->code->value) ? $v->code->value : '',
                isset($v->name->value) ? $v->name->value : ''
            );
            $level = isset($v->level->value) ? (string) $v->level->value : '';
            $groups[$id] = array(
                'id' => $id,
                'code' => $label['code'],
                'name' => $label['name'],
                'level' => $level,
                // Etapa y segmento resueltos aquí y no en cada pantalla: son lo
                // que decide el alcance de coordinación, y resolverlos en tres
                // sitios acaba con tres reglas distintas.
                'etapa' => sticpa_pl_group_etapa($level),
                'segmento' => isset($v->ajmcm_segmento_com_c->value)
                    ? trim((string) $v->ajmcm_segmento_com_c->value) : '',
                'cursos' => $cursos,
                'activo' => ($campoActivo !== '' && isset($v->$campoActivo))
                    ? sticpa_pl_bool_crm($v->$campoActivo->value) : false,
                // Recuento nocturno. Se guarda tal cual y quien lo pinte decide
                // si se puede fiar (sticpa_pl_recuento_fresco): un numero viejo
                // al lado del nombre de un grupo de menores es peor que un hueco.
                'n_participantes' => isset($v->ajmcm_n_participantes_c->value)
                    && trim((string) $v->ajmcm_n_participantes_c->value) !== ''
                    ? (int) $v->ajmcm_n_participantes_c->value : -1,
                'n_monitores' => isset($v->ajmcm_n_monitores_c->value)
                    && trim((string) $v->ajmcm_n_monitores_c->value) !== ''
                    ? (int) $v->ajmcm_n_monitores_c->value : -1,
                'monitores' => isset($v->ajmcm_monitores_c->value)
                    ? trim((string) $v->ajmcm_monitores_c->value) : '',
                'recuento_al' => isset($v->ajmcm_recuento_al_c->value)
                    ? trim((string) $v->ajmcm_recuento_al_c->value) : '',
            );
        }
    }

    // Por código y en orden natural, conservando el id como clave: el árbol y
    // la portada recorren esto tal cual, así que ordenar aquí ordena en todas
    // las pantallas a la vez.
    uasort($groups, 'sticpa_pl_cmp_group');

    // TODOS los grupos de la delegación, ANTES del filtro de abajo, para
    // `sticpa_pl_monitor_fuera_de_pasar_lista()`: quien lleva SOLO grupos que no
    // pasan lista no es monitor, y para saberlo hay que ver también los que el
    // filtro tira (con su nombre, por el comodín «POR DEFINIR»). Sale de la
    // misma respuesta: ni una llamada más.
    $todos = array();
    foreach ($groups as $gid => $g) {
        $todos[$gid] = array('nombre' => trim($g['code'] . ' ' . $g['name']), 'activo' => !empty($g['activo']));
    }
    sticpa_pl_cache_put(sticpa_pl_cache_key('groupsall', $objSCP), $todos, $ttl);

    // EL FILTRO DE «ESTE GRUPO ENTRA EN PASAR LISTA».
    //
    // En el CRM hay ~150 grupos y la mayoría son históricos: salían todos en el
    // árbol, en el buscador y en el alcance de coordinación. La casilla del
    // grupo decide, pero con una regla de seguridad importante:
    //
    //   **si NADIE ha marcado ninguna casilla todavía, no se esconde nada.**
    //
    // Sin esa regla, el día que se despliegue esto —con el campo recién creado
    // y vacío— Pasar Lista se quedaría sin un solo grupo y parecería que se ha
    // roto todo. Así, el filtro se enciende SOLO cuando alguien empieza a
    // marcar, que es justo cuando se quiere.
    //
    // Se guarda también cuántos quedan fuera: la pantalla lo dice, para que
    // nadie busque un grupo que está ahí pero sin marcar.
    $marcados = array();
    foreach ($groups as $id => $g) {
        if (!empty($g['activo'])) {
            $marcados[$id] = $g;
        }
    }
    if (!empty($marcados)) {
        $ocultos = count($groups) - count($marcados);
        foreach ($marcados as $id => $g) {
            $marcados[$id]['ocultos'] = $ocultos;
        }
        $groups = $marcados;
    }

    sticpa_pl_cache_put($cacheKey, $groups, $ttl);
    return $groups;
}

/**
 * Cuántos grupos de la delegación quedan fuera de Pasar Lista por la casilla.
 *
 * Cero significa dos cosas distintas y las dos se pintan igual de bien: o no
 * hay ninguno sin marcar, o todavía no se ha marcado ninguno y el filtro no
 * está actuando.
 */
function sticpa_pl_grupos_ocultos($objSCP)
{
    foreach (sticpa_pl_groups($objSCP) as $g) {
        return isset($g['ocultos']) ? (int) $g['ocultos'] : 0;
    }
    return 0;
}

/**
 * Todos los grupos de la delegación de trabajo, con su casilla, SIN el filtro de
 * `sticpa_pl_groups()`: id => array('nombre', 'activo'). Vacío si no se sabe
 * (caché de antes de existir esto, o el CRM no contestó): quien lo use no debe
 * esconder nada por un vacío.
 */
function sticpa_pl_groups_todos($objSCP)
{
    $key = sticpa_pl_cache_key('groupsall', $objSCP);
    $cached = get_transient($key);
    if (!is_array($cached)) {
        // Rellena la clave si la estructura estaba fría; si estaba caliente de
        // antes de que esto existiera, se queda vacío hasta que caduque.
        sticpa_pl_groups($objSCP);
        $cached = get_transient($key);
    }
    return is_array($cached) ? $cached : array();
}

/**
 * ¿Es monitor vigente en OTRA delegación y no en la de su ficha? Entonces la
 * marca «monitor» de la ficha no cuenta aquí: se ven los grupos de donde se es
 * monitor (decidido por el propietario el 25/12/2026). Espejo de
 * `computePrincipal` en el middleware.
 *
 * Una relación sin delegación es de la ficha. Las marcadas como no activas no
 * prueban que lo sea en otra (como en `sticpa_pl_team_delegations()`).
 */
function sticpa_pl_monitor_solo_en_otra($objSCP, $userId, $home)
{
    $now = sticpa_pl_now();
    $otra = false;
    foreach ((array) sticpa_pl_mis_rels($objSCP, $userId) as $rel) {
        $v = isset($rel->name_value_list) ? $rel->name_value_list : null;
        if (!$v || sticpa_pl_rel_role(isset($v->relationship_type->value) ? (string) $v->relationship_type->value : '') !== 'monitor') {
            continue;
        }
        $end = isset($v->end_date->value) ? trim((string) $v->end_date->value) : '';
        $endTs = $end !== '' ? strtotime($end . ' 23:59:59') : false;
        if ($endTs && $endTs < $now) {
            continue;
        }
        $d = isset($v->assigned_user_id->value) ? trim((string) $v->assigned_user_id->value) : '';
        if ($d === '' || $d === $home) {
            return false;
        }
        if (!isset($v->active->value) || (string) $v->active->value !== '0') {
            $otra = true;
        }
    }
    return $otra;
}

/**
 * ¿Es esta persona monitor SOLO de grupos que no pasan lista? (20/11/2026)
 *
 * Hay monitores que llevan un grupo de adultos o de Apoyo (dados de alta como
 * monitores para el seguro) o que están en formación: tienen la relación, pero no
 * son monitores del día a día y no tienen por qué ver fichas de chavales, grupos
 * ni asistencias. La casilla «entra en Pasar Lista» del grupo ya dice qué grupos
 * son de ese sistema; se reutiliza, sin campo nuevo. Es el ESPEJO de
 * `monitorOutsideRollCall` del middleware (comunicaMiddleware:src/authz/principal.ts),
 * que decide lo mismo para la app: si se toca una, la otra.
 *
 * Solo es «sí» cuando TODAS sus relaciones de monitor vigentes en la delegación
 * de trabajo cuelgan de un grupo de esa delegación sin marcar, y en ella hay
 * algún grupo marcado. Ante cualquier duda, «no» (que es lo que había):
 *  · sin grupo (relación sin enlace): es lo que coordinación arregla vinculando, no
 *    una prueba de nada. El comodín «POR DEFINIR» SÍ es de fuera: no pasa lista;
 *  · ningún grupo marcado en la delegación: el filtro no actúa (la misma regla de
 *    seguridad de `sticpa_pl_groups`);
 *  · un grupo que no es de la delegación de trabajo: un dato raro.
 * Sin ninguna relación de monitor (solo la marca de la ficha), tampoco: no hay
 * nada que juzgar. Con relación de monitor SOLO en otra delegación, en la de la
 * ficha es «sí» (25/12/2026): ver `sticpa_pl_monitor_solo_en_otra()`.
 *
 * Coste: sus relaciones y la estructura de grupos, las dos cacheadas y ya
 * calientes para quien abre Pasar Lista. Quien llama desde el menú lo guarda en
 * sesión (`sticpa_equipo_monitor_fuera()`).
 */
function sticpa_pl_monitor_fuera_de_pasar_lista($objSCP)
{
    $userId = isset($_SESSION['scp_user_id']) ? sticpa_pl_safe_id((string) $_SESSION['scp_user_id']) : '';
    if ($userId === '' || sticpa_pl_delegation_forced() !== '') {
        return false;
    }
    $deleg = (string) sticpa_pl_delegation($objSCP);
    $home = (string) sticpa_pl_home_delegation($objSCP);
    if ($deleg === '') {
        return false;
    }
    // Antes de mirar los grupos: esto no depende de que nadie haya marcado casillas.
    if ($deleg === $home) {
        // Sus relaciones y los grupos, a la vez: en frío es la misma espera que solo los grupos.
        sticpa_pl_prime($objSCP, function () use ($objSCP, $userId) {
            sticpa_pl_mis_rels($objSCP, $userId);
            sticpa_pl_groups($objSCP);
        });
        if (sticpa_pl_monitor_solo_en_otra($objSCP, $userId, $home)) {
            return true;
        }
    }
    $todos = sticpa_pl_groups_todos($objSCP);
    $hayMarcados = false;
    foreach ($todos as $g) {
        if (!empty($g['activo'])) {
            $hayMarcados = true;
            break;
        }
    }
    if (!$hayMarcados) {
        return false;
    }

    $now = sticpa_pl_now();
    $monitor = false;
    foreach ((array) sticpa_pl_mis_rels($objSCP, $userId) as $rel) {
        $v = isset($rel->name_value_list) ? $rel->name_value_list : null;
        if (!$v) {
            continue;
        }
        $type = isset($v->relationship_type->value) ? (string) $v->relationship_type->value : '';
        if (sticpa_pl_rel_role($type) !== 'monitor') {
            continue;
        }
        $end = isset($v->end_date->value) ? trim((string) $v->end_date->value) : '';
        if ($end !== '') {
            $endTs = strtotime($end . ' 23:59:59');
            if ($endTs && $endTs < $now) {
                continue;
            }
        }
        // Una relación sin delegación cuenta en la de la ficha (las antiguas).
        $d = isset($v->assigned_user_id->value) ? trim((string) $v->assigned_user_id->value) : '';
        if (($d !== '' ? $d : $home) !== $deleg) {
            continue;
        }
        $monitor = true;
        $gid = sticpa_pl_nvl_first($v, array('ajmcm_grupos_stic_contacts_relationshipsajmcm_grupos_ida'));
        if ($gid === '') {
            $gid = sticpa_pl_link_id($rel);
        }
        if ($gid === '') {
            return false;   // sin grupo: no se juzga
        }
        // El comodín «POR DEFINIR» no pasa lista (y no es de ninguna delegación: no sale en `$todos`).
        $nombre = sticpa_pl_nvl_first($v, array('ajmcm_grupos_stic_contacts_relationships_name'));
        if ($nombre !== '' && stripos($nombre, 'por definir') !== false) {
            continue;
        }
        if (!isset($todos[$gid])) {
            return false;   // de otra delegación: un dato raro, no se juzga
        }
        if (!empty($todos[$gid]['activo'])) {
            return false;   // lleva un grupo que pasa lista: es monitor
        }
    }
    return $monitor;
}

/**
 * TODAS las relaciones vigentes de la delegación, en UNA sola llamada.
 *
 * POR QUÉ EXISTE. Antes cada grupo pedía sus personas con `get_relationships` y
 * el enlace a Contacts poblado. En esta instancia ese enlace **no vuelve**: la
 * llamada responde 200, las relaciones llegan, y el enlace pedido en
 * `related_module_link_name_to_fields_array` no aparece por ningún lado. El
 * resultado era una lista vacía en un grupo que sí tiene gente.
 *
 * El camino que SÍ funciona aquí es `get_entry_list` con
 * `link_name_to_fields_array` — el que usaba `list_stic_job_offers.php` (retirado)
 * desde siempre en producción. Así que se pide por ahí.
 *
 * Y se pide UNA VEZ para toda la delegación en vez de una por grupo: son las
 * mismas relaciones, y el árbol de Castellón tiene 28 grupos. Una llamada
 * cacheada 12 h contra veintiocho por pantalla.
 *
 * Devuelve array de filas: rel_id, role, group_id, group_name, contact_id,
 * name, first, last, y los campos de la ficha que usa la lista de marcado.
 *
 * Solo las VIGENTES. Las terminadas están en
 * `sticpa_pl_all_relationships_raw()`, que es de donde sale esta: son la misma
 * consulta y la misma caché, así que el histórico de un monitor no cuesta ni
 * una llamada más.
 */
function sticpa_pl_all_relationships($objSCP)
{
    $out = array();
    foreach (sticpa_pl_all_relationships_raw($objSCP) as $rel) {
        if (!empty($rel['vigente'])) {
            $out[] = $rel;
        }
    }
    return $out;
}

/**
 * Lo mismo, pero SIN filtrar por vigencia: la historia entera.
 *
 * Existe porque la ficha de un monitor enseña por qué grupos ha pasado —«en
 * 2024-2025 llevaba 4.º de primaria»— y eso son justo las relaciones cerradas,
 * que la de arriba tira. Una relación terminada no es un dato de hoy, pero sí
 * es el dato de entonces.
 *
 * Cada fila lleva `vigente`, `start`, `end` y `cursos` (los AÑOS académicos
 * que cubre, calculados de las fechas). El CRM no guarda el año académico de
 * una relación en ningún campo, así que se deduce: septiembre manda. Y lleva
 * `curso_escolar`, que es otra cosa: el NIVEL (`5_primaria`) del campo
 * `ajmcm_curso_escolar_c`, solo en las de participante ('' en las demás).
 */
function sticpa_pl_all_relationships_raw($objSCP)
{
    $deleg = sticpa_pl_delegation($objSCP);
    if (!$deleg) {
        return array();
    }

    // Clave nueva ('relshist') y no la de antes: lo que se guarda aquí lleva
    // TAMBIÉN las relaciones terminadas, y una caché escrita por la versión
    // anterior tiene solo las vigentes. Colarla daría un histórico vacío sin
    // que nada fallara, que es la peor forma de fallar.
    //
    // Y 'relshist2' por lo mismo (plan 043, fila 9): cada persona lleva ahora
    // sus marcas («no se va solo/a», «sin fotos», «salud»), y una caché vieja
    // las daría por vacías hasta caducar — un día entero sin avisar de nada.
    //
    // Y cada fila lleva también `curso_escolar` (11/10/2026, la lista del
    // autobús): el NIVEL escolar de la relación de participante. Va en la
    // misma 'relshist2', que aún no se ha desplegado: si llega a producción
    // por separado de la fila 9, aquí haría falta otra clave por lo mismo.
    //
    // Y 'relshist3' (16/10/2026): las cachés escritas antes de esta fecha
    // llevan SOLO la primera página de relaciones (ver pedirOtraPagina() en
    // stic-class-6.php). Con la clave vieja se seguirían viendo 4 chavales y 2
    // monitores hasta que caducaran.
    // Y 'relshist4' (07/11/2026): cada persona lleva ahora también la marca
    // menor 'patologias' (TEA, TDAH…); una caché de antes la daría por vacía
    // hasta caducar.
    $cacheKey = sticpa_pl_cache_key('relshist4', $objSCP);
    $ttl = sticpa_pl_ttl_structure();
    if ($ttl > 0) {
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
    }

    // Se piden LAS DOS COSAS a la vez, y luego se usa la que haya venido:
    //
    //  a) los campos planos del propio registro (`..._ida` para el id y
    //     `..._name` para el nombre). Son los que la API V8 devuelve poblados.
    //  b) los enlaces anidados con `link_name_to_fields_array`.
    //
    // Se piden juntos a proposito y no uno detras del otro: es la MISMA
    // llamada, no cuesta nada, y asi la pantalla funciona sin depender de cual
    // de las dos formas soporte la instancia. Ya se perdio una tarde
    // averiguando que `get_relationships` no devuelve (b).
    $fields = array(
        'id', 'name', 'relationship_type', 'start_date', 'end_date',
        'stic_contacts_relationships_contactscontacts_ida',
        'stic_contacts_relationships_contacts_name',
        'ajmcm_grupos_stic_contacts_relationshipsajmcm_grupos_ida',
        'ajmcm_grupos_stic_contacts_relationships_name',
        // El NIVEL escolar de la persona (`4_primaria`, `1_eso`…): de aquí
        // sale el curso en la lista de un evento, porque el de la inscripción
        // llega vacío (CAMPOS.md). Una columna más, ni una llamada más.
        'ajmcm_curso_escolar_c',
    );

    // La vigencia se filtra en PHP y NO en SQL. En SQL era mas barato, pero si
    // la consulta no le gusta al CRM la respuesta vuelve VACIA y la pantalla
    // dice "no hay nadie" sin distinguirlo de que de verdad no haya nadie. Un
    // filtro que puede fallar en silencio no vale para esto.
    // SOLO LOS TIPOS QUE SE USAN (16/10/2026). Las de familia, coordinación y
    // acompañamiento se tiraban al leerlas (sticpa_pl_rel_role() no les da
    // papel), pero viajaban con su persona enlazada: en Castellón son cientos
    // de filas y alguna página más en cada carga en frío. Es un IN sobre un
    // campo del propio módulo con las claves de CAMPOS.md, no un filtro que
    // pueda fallar en silencio.
    $tipos = array();
    $tiposMw = array();
    foreach (sticpa_pl_rel_types() as $needles) {
        foreach ((array) $needles as $needle) {
            $needle = preg_replace('/[^a-z0-9_]/i', '', (string) $needle);
            if ($needle !== '') {
                $tipos[] = "'" . $needle . "'";
                $tiposMw[] = strtolower($needle);
            }
        }
    }
    $base = "stic_contacts_relationships.assigned_user_id = '" . sticpa_pl_safe_id($deleg) . "'";
    $query = $base;
    if (!empty($tipos)) {
        $query .= ' AND stic_contacts_relationships.relationship_type IN (' . implode(', ', array_unique($tipos)) . ')';
    }

    $links = array(
        'grupo' => array(
            'relationshipName' => 'ajmcm_grupos_stic_contacts_relationships',
            'fields' => array('id', 'name'),
        ),
        'persona' => array(
            'relationshipName' => 'stic_contacts_relationships_contacts',
            // Las marcas de la lista viajan en la MISMA llamada: ni una
            // consulta más (plan 043, fila 9).
            // Y `photo` (16/10/2026): el NOMBRE del archivo de la foto, no la
            // foto. Dice quién tiene cara sin preguntarlo uno a uno, y con
            // `date_modified` versiona la URL para cachearla un año.
            'fields' => array_merge(
                array('id', 'name', 'first_name', 'last_name', 'birthdate', 'stic_age_c', 'phone_mobile',
                    'photo', 'date_modified'),
                sticpa_pl_marcas_campos()
            ),
        ),
    );
    // Por el middleware (paso 1a): la misma consulta, de una vez y sin páginas.
    $rows = !empty($tiposMw)
        ? sticpa_pl_mw($objSCP, 'relations', array('tipos' => array_values(array_unique($tiposMw))))
        : null;
    $porMw = is_array($rows);
    if (!$porMw) {
        $rows = $objSCP->getRecordsModule('stic_Contacts_Relationships', $query, $fields, $links);
        // Seguro del filtro por tipo: si el CRM lo rechazara (vacío CON error, no
        // un vacío de verdad), se pide como antes, sin él. Mejor lento que nadie.
        if (empty($rows) && $query !== $base && !sticpa_pl_collecting()
            && class_exists('SugarRestApiCall') && !SugarRestApiCall::lastWalkComplete()) {
            $rows = $objSCP->getRecordsModule('stic_Contacts_Relationships', $base, $fields, $links);
        }
    }

    $out = array();
    $now = sticpa_pl_now();

    if (is_array($rows)) {
        foreach ($rows as $row) {
            $v = isset($row->name_value_list) ? $row->name_value_list : null;
            if (!$v || empty($v->id->value)) {
                continue;
            }
            $tipoRaw = isset($v->relationship_type->value) ? trim((string) $v->relationship_type->value) : '';
            $role = sticpa_pl_rel_role($tipoRaw);
            if ($role === '') {
                continue;
            }
            // Vigencia. Una relacion terminada es historia, no un dato de hoy:
            // se marca y se guarda, y cada pantalla decide si la quiere.
            $endRaw = isset($v->end_date->value) ? trim((string) $v->end_date->value) : '';
            $endTs = 0;
            if ($endRaw !== '') {
                $ts = strtotime($endRaw . ' 23:59:59');
                if ($ts) {
                    $endTs = (int) $ts;
                }
            }
            $startRaw = isset($v->start_date->value) ? trim((string) $v->start_date->value) : '';
            $startTs = 0;
            if ($startRaw !== '') {
                $ts = strtotime($startRaw . ' 00:00:00');
                if ($ts) {
                    $startTs = (int) $ts;
                }
            }

            $vigente = ($endTs === 0 || $endTs >= $now);

            $persona = sticpa_pl_person_from_rel_row($v);
            if (!$vigente) {
                // Una relación terminada solo se usa para el histórico, y allí
                // se pinta un nombre y poco más. Guardar su edad y su móvil
                // sería engordar la caché de TODA la delegación con datos que
                // ninguna pantalla lee, y que además son los de hace tres años.
                $persona = array(
                    'id' => $persona['id'],
                    'name' => $persona['name'],
                    'full' => $persona['full'],
                    'sort' => $persona['sort'],
                    'initials' => $persona['initials'],
                    'marcas' => array(),
                );
            }

            $out[] = array(
                'rel_id' => (string) $v->id->value,
                'role' => $role,
                // El `relationship_type` en crudo, además del papel resuelto:
                // `participante_mic_com` y `grupo` son los dos «participante»,
                // pero en la ficha de un monitor no son lo mismo — `grupo` es
                // el grupo COM-LC al que PERTENECE, y ese es el que se enseña.
                'tipo' => $tipoRaw,
                'vigente' => $vigente,
                'start' => $startTs,
                'end' => $endTs,
                'cursos' => sticpa_pl_rel_cursos($startTs, $endTs, $now),
                // OJO, DOS EJES: `cursos` son los AÑOS académicos que cubre la
                // relación (de sus fechas); `curso_escolar` es el NIVEL
                // (`5_primaria`), del campo. Solo en las de PARTICIPANTE: en
                // una de monitor el campo lleva el curso del grupo que lleva,
                // no el suyo (CAMPOS.md), y aquí no se guarda para que nadie
                // lo lea como «el curso de esta persona».
                'curso_escolar' => ($role === 'participante')
                    ? sticpa_pl_ev_curso_key(isset($v->ajmcm_curso_escolar_c->value) ? $v->ajmcm_curso_escolar_c->value : '')
                    : '',
                'group_id' => sticpa_pl_nvl_first($v, array(
                    'grupo_id',
                    'ajmcm_grupos_stic_contacts_relationshipsajmcm_grupos_ida',
                )),
                'group_name' => sticpa_pl_nvl_first($v, array(
                    'grupo',
                    'ajmcm_grupos_stic_contacts_relationships_name',
                )),
                'person' => $persona,
            );
        }
    }

    // A MEDIAS NO SE GUARDA COMO ENTERO: si una página ha fallado, lo que hay
    // vale para pintar ahora, pero se vuelve a pedir en un par de minutos en
    // vez de dejar a media delegación fuera de las listas doce horas.
    if (!$porMw && class_exists('SugarRestApiCall') && !SugarRestApiCall::lastWalkComplete()) {
        $corto = sticpa_pl_ttl_empty();
        $ttl = ($corto > 0 && $corto < $ttl) ? $corto : $ttl;
    }
    sticpa_pl_cache_put($cacheKey, $out, $ttl);
    return $out;
}

/**
 * El primer valor no vacio de una lista de campos de `name_value_list`.
 *
 * Existe porque el mismo dato puede llegar por dos nombres distintos segun la
 * forma que soporte la instancia (el enlace aplanado o el campo plano del
 * registro), y probar en orden es mas claro que un `??` de tres pisos.
 */
function sticpa_pl_nvl_first($v, $keys)
{
    foreach ((array) $keys as $k) {
        if (isset($v->$k->value)) {
            $val = trim((string) $v->$k->value);
            if ($val !== '') {
                return $val;
            }
        }
    }
    return '';
}

/**
 * La persona de una fila de relacion, de donde se pueda sacar.
 *
 * Por orden de preferencia: el enlace anidado (trae edad y movil), el campo
 * plano `..._name`, y como ultimo recurso el NOMBRE DE LA PROPIA RELACION, que
 * en este CRM es «Solete Valverde Mesadop - Participante MIC-COM». Es feo
 * partirlo por el guion, pero un nombre es infinitamente mejor que una fila en
 * blanco: sin el, el monitor no puede pasar lista.
 */
function sticpa_pl_person_from_rel_row($v)
{
    $lv = isset($v->persona_link) ? $v->persona_link : null;

    $id = sticpa_pl_nvl_first($v, array(
        'persona_id',
        'stic_contacts_relationships_contactscontacts_ida',
    ));

    $first = ($lv && isset($lv->first_name->value)) ? trim((string) $lv->first_name->value) : '';
    $last = ($lv && isset($lv->last_name->value)) ? trim((string) $lv->last_name->value) : '';

    $full = sticpa_pl_nvl_first($v, array(
        'persona',
        'stic_contacts_relationships_contacts_name',
    ));
    if ($full === '') {
        $full = trim($first . ' ' . $last);
    }
    if ($full === '') {
        // El nombre de la relacion: «Persona - Papel». Se parte por el ultimo
        // guion rodeado de espacios para no romper un apellido con guion.
        $relName = isset($v->name->value) ? trim((string) $v->name->value) : '';
        $cut = strrpos($relName, ' - ');
        $full = ($cut !== false) ? trim(substr($relName, 0, $cut)) : $relName;
    }

    $persona = array(
        'id' => $id,
        // El nombre de la lista es corto (nombre + primer apellido). El
        // completo se conserva en `full` para la ficha, donde sí cabe y sí
        // importa.
        'name' => sticpa_pl_short_name($first, $last, $full),
        'full' => $full,
        'first' => $first,
        'last' => $last,
        'sort' => ($last !== '' || $first !== '')
            ? sticpa_pl_sort_key($last, $first)
            : sticpa_pl_sort_key($full, ''),
        'initials' => sticpa_pl_initials($first, $last, $full),
        'age' => ($lv && isset($lv->stic_age_c->value)) ? (string) $lv->stic_age_c->value : '',
        'birthdate' => ($lv && isset($lv->birthdate->value)) ? (string) $lv->birthdate->value : '',
        'mobile' => ($lv && isset($lv->phone_mobile->value)) ? (string) $lv->phone_mobile->value : '',
        'marcas' => sticpa_pl_marcas_de($lv),
    );
    /* `foto`: '' = no tiene (no se pide), un hash corto = tiene, y esa es la
     * versión de su URL. Solo si el enlace trae el campo: sin él (una caché
     * de antes, el respaldo por contactos) la clave NO existe, y el avatar la
     * pide como siempre — no saber no es «no tiene». */
    if ($lv && isset($lv->photo)) {
        $archivo = trim((string) (isset($lv->photo->value) ? $lv->photo->value : ''));
        $persona['foto'] = ($archivo === '') ? '' : substr(md5($archivo . '|'
            . (isset($lv->date_modified->value) ? (string) $lv->date_modified->value : '')), 0, 10);
    }
    return $persona;
}

/**
 * Los campos de la ficha que hacen falta para las MARCAS de la lista.
 *
 * Plan 043, fila 9 (F3, «lo importante del grupo, de un vistazo»). Nombres y
 * tipos de CAMPOS.md: los tres primeros son desplegables 1 (Sí) / 0 (No); los
 * cinco de salud, texto libre (los tres primeros encienden «salud» y los dos
 * últimos «patologias»). El doble guion bajo de las alergias es de verdad.
 */
function sticpa_pl_marcas_campos()
{
    return array(
        'ajmcm_soloacasa_c', 'ajmcm_cesionimagenes_interne_c', 'ajmcm_datossalud_c',
        'ajmcm_descripcion_allergies__c', 'ajmcm_descripcion_intoler_c', 'ajmcm_descripcion_tratam_c',
        'ajmcm_descripcion_enfermed_c', 'ajmcm_descripcion_otros_c',
    );
}

/**
 * Las marcas de una persona: lo que un monitor tiene que saber de un vistazo,
 * sin abrir doce fichas un sábado. Como mucho cuatro, y en este orden:
 *
 *   - 'no_solo'   — `ajmcm_soloacasa_c` es «0»: no se va solo/a a casa.
 *   - 'sin_fotos' — `ajmcm_cesionimagenes_interne_c` es «0»: no sale en fotos.
 *   - 'salud'     — tiene algo escrito en alergias, intolerancias o
 *                   tratamientos. NO dice cuál ni qué: la lista se guarda en el
 *                   móvil para usarla sin conexión, y el detalle está en la
 *                   ficha. Y si `ajmcm_datossalud_c` es «0» (no autoriza el uso
 *                   de sus datos de salud), no se marca.
 *   - 'patologias' — tiene algo escrito en enfermedades u otras patologías
 *                   (TEA, TDAH…). Marca MENOR y aparte de 'salud': pueden ir
 *                   las dos. Mismas reglas: no dice cuál y con «0» en
 *                   `ajmcm_datossalud_c` no se marca.
 *
 * UN VACÍO NO ES UN «NO». Una ficha migrada llega con estos campos sin
 * contestar (CAMPOS.md, «Llegó VACÍO»), y marcar a media delegación como «sin
 * fotos» por eso sería ruido que enseña a no mirar las marcas. Solo «0».
 *
 * Devuelve solo las claves: el texto de salud no sale de aquí, ni a la caché
 * ni al HTML.
 *
 * @param object|null $nvl una fila con la forma de la API (`->campo->value`).
 */
function sticpa_pl_marcas_de($nvl)
{
    $val = function ($campo) use ($nvl) {
        return ($nvl && isset($nvl->$campo->value)) ? trim((string) $nvl->$campo->value) : '';
    };

    $marcas = array();
    if ($val('ajmcm_soloacasa_c') === '0') {
        $marcas[] = 'no_solo';
    }
    if ($val('ajmcm_cesionimagenes_interne_c') === '0') {
        $marcas[] = 'sin_fotos';
    }
    if ($val('ajmcm_datossalud_c') !== '0'
        && ($val('ajmcm_descripcion_allergies__c') !== ''
            || $val('ajmcm_descripcion_intoler_c') !== ''
            || $val('ajmcm_descripcion_tratam_c') !== '')) {
        $marcas[] = 'salud';
    }
    if ($val('ajmcm_datossalud_c') !== '0'
        && ($val('ajmcm_descripcion_enfermed_c') !== ''
            || $val('ajmcm_descripcion_otros_c') !== '')) {
        $marcas[] = 'patologias';
    }
    return $marcas;
}

/**
 * Participantes y monitores de un grupo, en UNA sola llamada.
 *
 * Es la consulta que hace viable el modelo de un evento por etapa: la
 * pertenencia al grupo está en `stic_Contacts_Relationships`, y pidiendo las
 * relaciones del grupo con el enlace a Contacts poblado vuelven las personas y
 * su papel de golpe. Sin bucle por persona.
 *
 * Devuelve array('participants' => [...], 'monitors' => [...]), cada persona con
 * id, nombre, iniciales y los campos de la ficha que se usan en la lista.
 */
/**
 * Las personas de un grupo SIN respaldo, para quien recorre muchos grupos.
 *
 * Existe para que el bucle no pueda equivocarse: `sticpa_pl_group_people()` cae
 * al respaldo de UNA llamada cuando el grupo sale vacío —y eso está bien cuando
 * se pinta un grupo—, pero multiplicado por ~150 grupos es lo que hacía eterna
 * la pantalla de monitores.
 */
function sticpa_pl_group_people_bulk($objSCP, $groupId)
{
    $sin = function () { return false; };
    add_filter('sticpa_pl_respaldo_por_grupo', $sin, 99);
    $out = sticpa_pl_group_people($objSCP, $groupId);
    remove_filter('sticpa_pl_respaldo_por_grupo', $sin, 99);
    return $out;
}

function sticpa_pl_group_people($objSCP, $groupId)
{
    $groupId = (string) $groupId;
    if ($groupId === '') {
        return array('participants' => array(), 'monitors' => array());
    }

    $out = array('participants' => array(), 'monitors' => array());

    // Camino normal: del mapa comun de la delegacion, sin una llamada propia.
    foreach (sticpa_pl_all_relationships($objSCP) as $rel) {
        if ($rel['group_id'] !== $groupId || $rel['person']['id'] === '') {
            continue;
        }
        $bucket = ($rel['role'] === 'monitor') ? 'monitors' : 'participants';
        // Indexado por id: dos relaciones vigentes con el mismo grupo salen una.
        $out[$bucket][$rel['person']['id']] = $rel['person'];
    }

    // RESPALDO, y OJO CON LA CONDICIÓN.
    //
    // Antes se disparaba cuando ESTE grupo salía vacío, y eso era un 1+N de los
    // caros: la pantalla de monitores recorre TODOS los grupos del alcance y en
    // el CRM hay ~150, la mayoría históricos y vacíos. Una llamada por cada uno.
    // Es exactamente por lo que la lista de monitores tardaba una eternidad.
    //
    // Un grupo vacío en un mapa que SÍ trae gente no es un fallo: es un grupo
    // vacío, y preguntar otra vez devuelve lo mismo. El respaldo solo tiene
    // sentido cuando el mapa entero viene vacío, que es la señal de que la
    // consulta de colección ha fallado.
    /* EL RESPALDO, Y LA LECCIÓN QUE COSTÓ UN GRUPO VACÍO.
     *
     * Primer intento: el respaldo saltaba cuando ESTE grupo salía vacío. Eso
     * era un 1+N carísimo en la pantalla de monitores, que recorre TODOS los
     * grupos del alcance (~150 en el CRM, casi todos históricos y vacíos).
     *
     * Segundo intento: se limitó a «solo si el mapa entero no sirve». Mató el
     * 1+N... y también mató el respaldo justo donde hacía falta, porque el mapa
     * de la delegación puede traer gente de OTROS grupos y no la de este (una
     * respuesta a medias del CRM, por ejemplo). Resultado: C1 sin participantes
     * un sábado, que es exactamente lo que no se puede permitir.
     *
     * Lo que estaba mal era el sitio, no el respaldo. Aquí se pregunta por UN
     * grupo —el que se está pintando—, así que cuesta UNA llamada y solo
     * cuando ese grupo sale vacío: la pantalla de marcar, la ficha y el atajo
     * de la portada piden un grupo cada una. El bucle sobre muchos grupos vive
     * en sticpa_pl_monitors_of(), y ES AHÍ donde el respaldo no puede correr.
     *
     * `sticpa_pl_group_people_bulk()` es la puerta para quien recorra grupos:
     * no cae al respaldo nunca.
     */
    if (empty($out['participants']) && empty($out['monitors'])
        && !sticpa_pl_collecting()
        && apply_filters('sticpa_pl_respaldo_por_grupo', true, $groupId)) {
        $out = sticpa_pl_group_people_direct($objSCP, $groupId);
    }

    // Alfabético por apellido, que es como se lee una lista de clase.
    foreach (array('participants', 'monitors') as $b) {
        $out[$b] = array_values($out[$b]);
        usort($out[$b], 'sticpa_pl_cmp_person');
    }

    return $out;
}

/**
 * Las personas de un grupo preguntando POR EL GRUPO, una persona por llamada.
 *
 * Es el respaldo de sticpa_pl_group_people(). Usa solo lo que esta instancia ha
 * demostrado que soporta: `get_relationships` devolviendo los REGISTROS (sin
 * enlaces anidados), que es lo que hace todo el plugin desde siempre.
 *
 * El tope existe para que un grupo con los datos mal (cientos de relaciones sin
 * cerrar) no convierta una pantalla en cien llamadas. Si se llega al tope se
 * dice en pantalla: una lista recortada en silencio es peor que una lista corta
 * que avisa de que lo esta.
 */
function sticpa_pl_group_people_direct($objSCP, $groupId)
{
    $out = array('participants' => array(), 'monitors' => array(), 'truncated' => false);

    $rels = $objSCP->getRelatedElementsForLoggedUser(array(
        'module_name' => 'ajmcm_GRUPOS',
        'module_id' => sticpa_pl_safe_id($groupId),
        'link_field_name' => 'ajmcm_grupos_stic_contacts_relationships',
        // El CAMPO PLANO del contacto viaja aquí, y es lo que convierte doce
        // llamadas en una: con el id delante no hay que preguntar por cada
        // relación quién hay detrás. Es la regla de §3.1 — pide siempre el
        // `..._ida` — aplicada a la consulta que faltaba.
        'related_fields' => array(
            'id', 'name', 'relationship_type', 'start_date', 'end_date',
            'stic_contacts_relationships_contactscontacts_ida',
        ),
        'related_module_link_name_to_fields_array' => array(),
        'deleted' => 0, 'order_by' => '', 'offset' => 0, 'limit' => 0,
    ));
    if (!is_array($rels)) {
        return $out;
    }

    $max = (int) apply_filters('sticpa_pl_max_people_per_group', 40);
    $now = sticpa_pl_now();
    $seen = 0;
    $pendientes = array();      // relaciones vivas, en orden

    foreach ($rels as $rel) {
        $v = isset($rel->name_value_list) ? $rel->name_value_list : null;
        if (!$v || empty($v->id->value)) {
            continue;
        }
        $role = sticpa_pl_rel_role(isset($v->relationship_type->value) ? $v->relationship_type->value : '');
        if ($role === '') {
            continue;
        }
        $endRaw = isset($v->end_date->value) ? trim((string) $v->end_date->value) : '';
        if ($endRaw !== '') {
            $endTs = strtotime($endRaw . ' 23:59:59');
            if ($endTs && $endTs < $now) {
                continue;
            }
        }
        if ($seen >= $max) {
            $out['truncated'] = true;
            break;
        }
        $seen++;

        $pendientes[] = array(
            'rel_id' => (string) $v->id->value,
            'row' => $v,
            'role' => $role,
            'contact_id' => sticpa_pl_nvl_first($v, array(
                'stic_contacts_relationships_contactscontacts_ida',
            )),
        );
    }

    // UNA CONSULTA PARA TODOS. Esto era un 1+N —una llamada por persona— y es
    // por donde se iba el «cambiar de fecha va lentísimo»: un grupo de doce son
    // doce viajes al CRM, y en móvil eso son seis segundos mirando una pantalla
    // quieta. Los contactos cuyo id ya viene se piden juntos.
    $ids = array();
    foreach ($pendientes as $p) {
        if ($p['contact_id'] !== '') {
            $ids[$p['contact_id']] = true;
        }
    }
    $gente = sticpa_pl_contacts_bulk($objSCP, array_keys($ids));

    foreach ($pendientes as $p) {
        $person = null;
        if ($p['contact_id'] !== '' && isset($gente[$p['contact_id']])) {
            $person = $gente[$p['contact_id']];
        } elseif ($p['contact_id'] === '') {
            // Sin campo plano no queda otra que preguntar por esa relación.
            // Es el camino de antes, ahora solo para las que se resistan.
            $person = sticpa_pl_contact_of_relationship($objSCP, $p['rel_id'], $p['row']);
        }
        if ($person === null || $person['id'] === '') {
            continue;
        }
        // El nombre de la relación como último recurso, igual que antes: es
        // «Solete Valverde Mesadop - Participante MIC-COM» y un nombre
        // imperfecto es infinitamente mejor que una fila en blanco.
        if ($person['full'] === '' && isset($p['row']->name->value)) {
            $relName = trim((string) $p['row']->name->value);
            $cut = strrpos($relName, ' - ');
            $person = sticpa_pl_person_array(
                $person['id'],
                '',
                '',
                ($cut !== false) ? trim(substr($relName, 0, $cut)) : $relName,
                $person['age'],
                $person['birthdate'],
                $person['mobile'],
                $person['marcas']
            );
        }
        $bucket = ($p['role'] === 'monitor') ? 'monitors' : 'participants';
        $out[$bucket][$person['id']] = $person;
    }

    return $out;
}

/**
 * Los datos de lista de VARIOS contactos, en UNA consulta.
 *
 * Existía ya para las familias (`sticpa_pl_family()`); lo que faltaba era
 * usarlo también para la gente de un grupo, que es donde el 1+N dolía de
 * verdad — ahí se recorre a los doce chavales de un C1 un sábado por la tarde.
 */
function sticpa_pl_contacts_bulk($objSCP, $ids)
{
    $ids = array_values(array_unique(array_filter(array_map('sticpa_pl_safe_id', (array) $ids))));
    if (empty($ids)) {
        return array();
    }
    $lista = array();
    foreach ($ids as $id) {
        $lista[] = "'" . $id . "'";
    }
    $rows = $objSCP->getRecordsModule(
        'Contacts',
        'contacts.id IN (' . implode(',', $lista) . ')',
        array_merge(
            array('id', 'name', 'first_name', 'last_name', 'birthdate', 'stic_age_c', 'phone_mobile'),
            sticpa_pl_marcas_campos()
        )
    );

    $out = array();
    if (!is_array($rows)) {
        return $out;
    }
    foreach ($rows as $row) {
        $v = isset($row->name_value_list) ? $row->name_value_list : null;
        if (!$v || empty($v->id->value)) {
            continue;
        }
        $first = isset($v->first_name->value) ? trim((string) $v->first_name->value) : '';
        $last = isset($v->last_name->value) ? trim((string) $v->last_name->value) : '';
        $full = trim($first . ' ' . $last);
        if ($full === '' && isset($v->name->value)) {
            $full = trim((string) $v->name->value);
        }
        $out[(string) $v->id->value] = sticpa_pl_person_array(
            (string) $v->id->value,
            $first,
            $last,
            $full,
            isset($v->stic_age_c->value) ? (string) $v->stic_age_c->value : '',
            isset($v->birthdate->value) ? (string) $v->birthdate->value : '',
            isset($v->phone_mobile->value) ? (string) $v->phone_mobile->value : '',
            sticpa_pl_marcas_de($v)
        );
    }
    return $out;
}

/** La forma de una persona de lista, en UN sitio: la arman tres funciones. */
function sticpa_pl_person_array($id, $first, $last, $full, $age = '', $birthdate = '', $mobile = '', $marcas = array())
{
    return array(
        'id' => (string) $id,
        'name' => sticpa_pl_short_name($first, $last, $full),
        'full' => $full,
        'first' => $first,
        'last' => $last,
        'sort' => ($last !== '' || $first !== '')
            ? sticpa_pl_sort_key($last, $first)
            : sticpa_pl_sort_key($full, ''),
        'initials' => sticpa_pl_initials($first, $last, $full),
        'age' => (string) $age,
        'birthdate' => (string) $birthdate,
        'mobile' => (string) $mobile,
        'marcas' => (array) $marcas,
    );
}

/**
 * El contacto de una relación, con sus datos de lista.
 *
 * $relRow es la fila de la relación, que se pasa para poder caer en su `name`
 * («Solete Valverde Mesadop - Participante MIC-COM») si el contacto viniera
 * sin nombre: un nombre imperfecto es mejor que una fila en blanco.
 */
function sticpa_pl_contact_of_relationship($objSCP, $relId, $relRow = null)
{
    $rows = $objSCP->getRelatedElementsForLoggedUser(array(
        'module_name' => 'stic_Contacts_Relationships',
        'module_id' => sticpa_pl_safe_id($relId),
        'link_field_name' => 'stic_contacts_relationships_contacts',
        'related_fields' => array_merge(
            array('id', 'name', 'first_name', 'last_name', 'birthdate', 'stic_age_c', 'phone_mobile'),
            sticpa_pl_marcas_campos()
        ),
        'related_module_link_name_to_fields_array' => array(),
        'deleted' => 0, 'order_by' => '', 'offset' => 0, 'limit' => 0,
    ));
    if (!is_array($rows)) {
        return null;
    }

    foreach ($rows as $row) {
        $c = isset($row->name_value_list) ? $row->name_value_list : null;
        if (!$c || empty($c->id->value)) {
            continue;
        }
        $first = isset($c->first_name->value) ? trim((string) $c->first_name->value) : '';
        $last = isset($c->last_name->value) ? trim((string) $c->last_name->value) : '';
        $full = trim($first . ' ' . $last);
        if ($full === '' && isset($c->name->value)) {
            $full = trim((string) $c->name->value);
        }
        if ($full === '' && $relRow !== null && isset($relRow->name->value)) {
            $relName = trim((string) $relRow->name->value);
            $cut = strrpos($relName, ' - ');
            $full = ($cut !== false) ? trim(substr($relName, 0, $cut)) : $relName;
        }

        return array(
            'id' => (string) $c->id->value,
            'name' => sticpa_pl_short_name($first, $last, $full),
            'full' => $full,
            'first' => $first,
            'last' => $last,
            'sort' => ($last !== '' || $first !== '')
                ? sticpa_pl_sort_key($last, $first)
                : sticpa_pl_sort_key($full, ''),
            'initials' => sticpa_pl_initials($first, $last, $full),
            'age' => isset($c->stic_age_c->value) ? (string) $c->stic_age_c->value : '',
            'birthdate' => isset($c->birthdate->value) ? (string) $c->birthdate->value : '',
            'mobile' => isset($c->phone_mobile->value) ? (string) $c->phone_mobile->value : '',
            'marcas' => sticpa_pl_marcas_de($c),
        );
    }
    return null;
}

/** Orden de personas: apellido y luego nombre. */
function sticpa_pl_cmp_person($a, $b)
{
    $x = isset($a['sort']) ? $a['sort'] : '';
    $y = isset($b['sort']) ? $b['sort'] : '';
    return strcmp($x, $y);
}

/** Clave de ordenación sin acentos, para que Álvarez no acabe tras Zamora. */
function sticpa_pl_sort_key($last, $first)
{
    $s = trim($last . ' ' . $first);
    $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    if (function_exists('iconv')) {
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT', $s);
        if ($ascii !== false) {
            $s = $ascii;
        }
    }
    return $s;
}

/** Iniciales para el avatar. Dos letras, y una si no hay apellido. */
function sticpa_pl_initials($first, $last, $full = '')
{
    $pick = function ($v) {
        $v = trim((string) $v);
        if ($v === '') {
            return '';
        }
        return function_exists('mb_substr')
            ? mb_strtoupper(mb_substr($v, 0, 1, 'UTF-8'), 'UTF-8')
            : strtoupper(substr($v, 0, 1));
    };
    $a = $pick($first);
    $b = $pick($last);
    if ($a === '' && $b === '' && $full !== '') {
        $parts = preg_split('/\s+/u', trim($full));
        $a = $pick(isset($parts[0]) ? $parts[0] : '');
        $b = $pick(isset($parts[1]) ? $parts[1] : '');
    }
    return $a . $b;
}

// ---------------------------------------------------------------------------
// Lectura: sesiones
// ---------------------------------------------------------------------------

/**
 * Las sesiones del evento de una etapa en el curso actual.
 *
 * Ojo con el `name` de la sesión: el CRM lo genera al crearla y NO lo refresca
 * si luego cambian las fechas, y además arrastra un desajuste de zona horaria.
 * Así que la pantalla formatea `start_date` / `end_date` y no usa `name` nunca.
 */
function sticpa_pl_event_sessions($objSCP, $eventId)
{
    $eventId = (string) $eventId;
    if ($eventId === '') {
        return array();
    }

    $cacheKey = sticpa_pl_cache_key('sessions', $objSCP, $eventId);
    $ttl = sticpa_pl_ttl_structure();
    if ($ttl > 0) {
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
    }

    // Por el middleware (paso 1a), solo si el evento es de la delegación.
    $rows = sticpa_pl_mw($objSCP, 'eventSessions', array('evento' => $eventId));
    if ($rows === null) {
        $rows = $objSCP->getRelatedElementsForLoggedUser(array(
            'module_name' => 'stic_Events',
            'module_id' => $eventId,
            'link_field_name' => 'stic_sessions_stic_events',
            // `name` hace falta para las REUNIONES: son «Programación del 2.º
            // trimestre», no «sábado 21». En las sesiones semanales el nombre no
            // aporta (es la fecha lo que se lee) y por eso no se pedía; pero no
            // pedirlo dejaba la pantalla de reuniones sin lo único que identifica
            // a cada una. Viene en la misma consulta: no cuesta nada.
            'related_fields' => array('id', 'name', 'start_date', 'end_date'),
            'related_module_link_name_to_fields_array' => array(),
            'deleted' => 0, 'order_by' => '', 'offset' => 0, 'limit' => 0,
        ));
    }

    $sessions = array();
    if (is_array($rows)) {
        foreach ($rows as $row) {
            $v = $row->name_value_list;
            $id = isset($v->id->value) ? $v->id->value : '';
            $start = isset($v->start_date->value) ? (string) $v->start_date->value : '';
            if (!$id || $start === '') {
                continue;
            }
            $endRaw = isset($v->end_date->value) ? (string) $v->end_date->value : '';
            $sessions[] = array(
                'id' => $id,
                'name' => isset($v->name->value) ? trim((string) $v->name->value) : '',
                'start' => sticpa_pl_ts($start),
                'end' => $endRaw !== '' ? sticpa_pl_ts($endRaw) : 0,
            );
        }
    }
    usort($sessions, 'sticpa_pl_cmp_start');

    sticpa_pl_cache_put($cacheKey, $sessions, $ttl);
    return $sessions;
}

/**
 * Fecha del CRM a timestamp.
 *
 * El CRM devuelve `Y-m-d H:i:s`. Las fechas se enviaron en hora local (mandar
 * ISO con desplazamiento hace que la API lo ignore y ponga la hora actual), así
 * que se interpretan en la zona de WordPress y no en UTC.
 */
function sticpa_pl_ts($value)
{
    $value = trim((string) $value);
    if ($value === '') {
        return 0;
    }
    $ts = strtotime($value);
    return $ts ? (int) $ts : 0;
}

// ---------------------------------------------------------------------------
// Lectura: estado (asistencias y listas)
// ---------------------------------------------------------------------------

/**
 * Sólo un id del CRM, para interpolarlo en un fragmento de WHERE.
 *
 * La API v4.1 acepta un trozo de SQL en crudo, así que lo que se interpola pasa
 * por una lista blanca: todos los ids del CRM son UUID, y lo que no lo parezca
 * no llega a la consulta. Lista blanca y no escapado, porque aquí no hay ningún
 * caso legítimo con comillas.
 */
function sticpa_pl_safe_id($v)
{
    return preg_replace('/[^A-Za-z0-9\-_]/', '', (string) $v);
}

/**
 * Mapa inscripción → contacto del evento de una etapa.
 *
 * Hace falta porque una asistencia cuelga de la INSCRIPCIÓN, no de la persona,
 * y la API sólo puebla un nivel de enlaces por llamada: desde la sesión se
 * llega a la asistencia y a su inscripción, pero no al contacto de esa
 * inscripción. Con este mapa (una llamada por evento, cacheada como estructura
 * porque las inscripciones del curso no cambian cada sábado) el cruce se hace
 * en memoria y marcar sigue costando dos consultas.
 */
function sticpa_pl_event_registrations($objSCP, $eventId)
{
    $eventId = (string) $eventId;
    if ($eventId === '') {
        return array();
    }

    $cacheKey = sticpa_pl_cache_key('regs', $objSCP, $eventId);
    $ttl = sticpa_pl_ttl_structure();
    if ($ttl > 0) {
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
    }

    // EL CAMPO PLANO, ademas del enlace anidado. Sin el id del contacto de cada
    // inscripcion NO SE PUEDE ESCRIBIR NINGUNA ASISTENCIA: la asistencia cuelga
    // de la inscripcion, no de la persona. Cuando este mapa venia vacio, el
    // guardado escribia una lista de «0 y 0» y ni una sola asistencia — la
    // pantalla decia "lista guardada" y en el CRM no habia nada.
    // Por el middleware (paso 1b), solo si el evento es de la delegación. Por la
    // base no hace falta el respaldo de abajo: la inscripción trae su persona.
    $rows = sticpa_pl_mw($objSCP, 'eventRegistrations', array('evento' => $eventId));
    $porMw = is_array($rows);
    if (!$porMw) {
        $rows = $objSCP->getRelatedElementsForLoggedUser(array(
            'module_name' => 'stic_Events',
            'module_id' => $eventId,
            'link_field_name' => 'stic_registrations_stic_events',
            'related_fields' => array('id', 'status', 'stic_registrations_contactscontacts_ida'),
            'related_module_link_name_to_fields_array' => array(
                array('name' => 'stic_registrations_contacts', 'value' => array('id')),
            ),
            'deleted' => 0, 'order_by' => '', 'offset' => 0, 'limit' => 0,
        ));
    }

    $fallo = !$porMw && (sticpa_pl_crm_error($objSCP) !== '');
    $filas = 0;
    $conContacto = 0;
    $map = array();
    if (is_array($rows)) {
        foreach ($rows as $row) {
            $v = isset($row->name_value_list) ? $row->name_value_list : null;
            if (!$v || empty($v->id->value)) {
                continue;
            }
            $filas++;
            // Primero el enlace anidado; si no vino, el campo plano.
            $contactId = sticpa_pl_link_id($row);
            if ($contactId === '') {
                $contactId = sticpa_pl_nvl_first($v, array('stic_registrations_contactscontacts_ida'));
            }
            if ($contactId !== '') {
                $conContacto++;
            }
            $status = isset($v->status->value) ? (string) $v->status->value : '';
            if (!sticpa_registration_counts($status) || $contactId === '') {
                continue;
            }
            $map[$v->id->value] = $contactId;
        }
    }

    // RESPALDO: las inscripciones de la delegación por get_entry_list con el
    // enlace anidado —la vía probada—, filtradas por evento en PHP.
    //
    // Solo si hace falta (26/09/2026), por lo mismo que en las asistencias: el
    // evento de reuniones empieza el curso SIN inscripciones, y cada visita a
    // la lista de una reunión se descargaba las ~180 inscripciones de la
    // delegación para concluir que ese evento no tiene ninguna. Sale si el CRM
    // ha fallado o si ha devuelto inscripciones sin decir de quién son.
    if (empty($map) && !$porMw && !sticpa_pl_collecting() && ($fallo || ($filas > 0 && $conContacto === 0))) {
        $map = sticpa_pl_event_registrations_direct($objSCP, $eventId);
    }

    sticpa_pl_cache_put($cacheKey, $map, $ttl);
    return $map;
}

/**
 * Las inscripciones de un evento por `get_entry_list`, con el enlace poblado.
 *
 * Es el respaldo de sticpa_pl_event_registrations(). Se pide por delegacion y
 * se filtra por evento en PHP porque el id del evento no esta en ninguna
 * columna consultable de la inscripcion (`ajmcm_eventid_c` existe pero esta
 * vacio), y una consulta que no se puede filtrar bien es mejor filtrarla aqui
 * que arriesgarse a que el CRM devuelva vacio sin decir por que.
 */
function sticpa_pl_event_registrations_direct($objSCP, $eventId)
{
    $deleg = sticpa_pl_delegation($objSCP);
    if (!$deleg) {
        return array();
    }

    $rows = $objSCP->getRecordsModule(
        'stic_Registrations',
        "stic_registrations.assigned_user_id = '" . sticpa_pl_safe_id($deleg) . "'",
        array('id', 'status', 'stic_registrations_contactscontacts_ida', 'stic_registrations_stic_eventsstic_events_ida'),
        array(
            'persona' => array(
                'relationshipName' => 'stic_registrations_contacts',
                'fields' => array('id', 'name'),
            ),
            'evento' => array(
                'relationshipName' => 'stic_registrations_stic_events',
                'fields' => array('id', 'name'),
            ),
        )
    );

    $map = array();
    if (!is_array($rows)) {
        return $map;
    }
    foreach ($rows as $row) {
        $v = isset($row->name_value_list) ? $row->name_value_list : null;
        if (!$v || empty($v->id->value)) {
            continue;
        }
        if (isset($v->status->value) && !sticpa_registration_counts((string) $v->status->value)) {
            continue;
        }
        $ev = sticpa_pl_nvl_first($v, array(
            'evento_id',
            'stic_registrations_stic_eventsstic_events_ida',
        ));
        // Sin saber de que evento es, NO se mete en el mapa: colgarle una
        // asistencia al evento equivocado es peor que no tenerla.
        if ($ev === '' || $ev !== (string) $eventId) {
            continue;
        }
        $contactId = sticpa_pl_nvl_first($v, array(
            'persona_id',
            'stic_registrations_contactscontacts_ida',
        ));
        if ($contactId === '') {
            continue;
        }
        $map[(string) $v->id->value] = $contactId;
    }
    return $map;
}

/**
 * Las asistencias de una sesión por `get_entry_list`, con el enlace poblado.
 *
 * Respaldo de sticpa_pl_session_attendances(). Se pide por delegación y se
 * filtra por sesión en PHP, por lo mismo que en las inscripciones: no hay
 * columna consultable con el id de la sesión, y es mejor filtrar aquí que
 * arriesgarse a una consulta que el CRM devuelva vacía sin decir por qué.
 */
function sticpa_pl_session_attendances_direct($objSCP, $sessionId, $regMap)
{
    $deleg = sticpa_pl_delegation($objSCP);
    if (!$deleg || empty($regMap)) {
        return array();
    }

    $rows = $objSCP->getRecordsModule(
        'stic_Attendances',
        "stic_attendances.assigned_user_id = '" . sticpa_pl_safe_id($deleg) . "'",
        array(
            'id', 'status', 'description',
            'stic_attendances_stic_registrationsstic_registrations_ida',
            'stic_attendances_stic_sessionsstic_sessions_ida',
        ),
        array(
            'inscripcion' => array(
                'relationshipName' => 'stic_attendances_stic_registrations',
                'fields' => array('id', 'name'),
            ),
            'sesion' => array(
                'relationshipName' => 'stic_attendances_stic_sessions',
                'fields' => array('id', 'name'),
            ),
        )
    );

    $out = array();
    if (!is_array($rows)) {
        return $out;
    }
    foreach ($rows as $row) {
        $v = isset($row->name_value_list) ? $row->name_value_list : null;
        if (!$v || empty($v->id->value)) {
            continue;
        }
        $sid = sticpa_pl_nvl_first($v, array(
            'sesion_id',
            'stic_attendances_stic_sessionsstic_sessions_ida',
        ));
        if ($sid === '' || $sid !== (string) $sessionId) {
            continue;
        }
        $regId = sticpa_pl_nvl_first($v, array(
            'inscripcion_id',
            'stic_attendances_stic_registrationsstic_registrations_ida',
        ));
        if ($regId === '' || !isset($regMap[$regId])) {
            continue;
        }
        $status = isset($v->status->value) ? (string) $v->status->value : '';
        $out[$regMap[$regId]] = array(
            'id' => (string) $v->id->value,
            'status' => sticpa_pl_is_state($status) ? $status : '',
            'description' => isset($v->description->value) ? (string) $v->description->value : '',
            'registration_id' => $regId,
        );
    }
    return $out;
}

/**
 * Asistencias de una sesión: array contactId => array('id','status').
 *
 * Una llamada por sesión, nunca una por participante. Las asistencias las crea
 * el CRM al crear la inscripción, así que normalmente ya existen y marcar es
 * actualizar; si falta alguna, sticpa_pl_save la crea.
 *
 * $regMap viene de sticpa_pl_event_registrations(): inscripción → contacto.
 */
function sticpa_pl_session_attendances($objSCP, $sessionId, $regMap = array())
{
    $sessionId = (string) $sessionId;
    if ($sessionId === '') {
        return array();
    }

    // Por el middleware (paso 1b), sin caché: es también la relectura de después
    // de guardar (decisión `relectura`). Solo si la sesión es de la delegación.
    $rows = sticpa_pl_mw($objSCP, 'sessionAttendances', array('sesion' => $sessionId));
    $porMw = is_array($rows);
    if (!$porMw) {
        $rows = $objSCP->getRelatedElementsForLoggedUser(array(
            'module_name' => 'stic_Sessions',
            'module_id' => $sessionId,
            'link_field_name' => 'stic_attendances_stic_sessions',
            // `description` es donde vive el motivo de la ausencia: se trae con el
            // estado para que la hoja lo enseñe al abrirse en vez de aparecer vacía
            // sobre un motivo que ya estaba escrito.
            'related_fields' => array(
                'id', 'status', 'description',
                'stic_attendances_stic_registrationsstic_registrations_ida',
            ),
            // La asistencia cuelga de la INSCRIPCIÓN: se trae su id y el contacto
            // se resuelve con $regMap, porque la API no puebla dos niveles.
            'related_module_link_name_to_fields_array' => array(
                array('name' => 'stic_attendances_stic_registrations', 'value' => array('id')),
            ),
            'deleted' => 0, 'order_by' => '', 'offset' => 0, 'limit' => 0,
        ));
    }

    $fallo = !$porMw && (sticpa_pl_crm_error($objSCP) !== '');
    $filas = 0;
    $conInscripcion = 0;
    $out = array();
    if (is_array($rows)) {
        foreach ($rows as $row) {
            $v = isset($row->name_value_list) ? $row->name_value_list : null;
            if (!$v || empty($v->id->value)) {
                continue;
            }
            $filas++;
            $status = isset($v->status->value) ? (string) $v->status->value : '';
            $regId = sticpa_pl_link_id($row);
            if ($regId === '') {
                $regId = sticpa_pl_nvl_first($v, array('stic_attendances_stic_registrationsstic_registrations_ida'));
            }
            if ($regId !== '') {
                $conInscripcion++;
            }
            if ($regId === '' || !isset($regMap[$regId])) {
                continue;   // asistencia sin inscripción conocida: no es de nadie de este curso
            }
            $out[$regMap[$regId]] = array(
                'id' => $v->id->value,
                'status' => sticpa_pl_is_state($status) ? $status : '',
                'description' => isset($v->description->value) ? (string) $v->description->value : '',
                'registration_id' => $regId,
            );
        }
    }

    // RESPALDO: se piden por get_entry_list con el enlace anidado —la vía
    // probada— y se filtran por sesión en PHP. Sin esto el guardado CREABA una
    // asistencia nueva en vez de actualizar la que ya había: dos asistencias de
    // la misma persona en la misma sesión, y la nueva sin fecha ni duración.
    //
    // PERO SOLO CUANDO HACE FALTA (26/09/2026). Saltaba con cualquier vacío, y
    // el vacío normal es «esta sesión aún no tiene asistencias»: una reunión
    // recién creada, un sábado sin pasar. En esos casos se descargaban TODAS
    // las asistencias de la delegación —sin caché y en páginas en fila— para
    // concluir lo mismo: que no hay ninguna. Con la lista de una reunión eso
    // pasaba en cada visita. Ahora el respaldo sale solo si el CRM ha fallado o
    // si ha devuelto asistencias sin decir de qué inscripción son, que es el
    // único caso en que el respaldo sabe algo que la consulta no.
    if (empty($out) && !$porMw && !sticpa_pl_collecting() && ($fallo || ($filas > 0 && $conInscripcion === 0))) {
        $out = sticpa_pl_session_attendances_direct($objSCP, $sessionId, $regMap);
    }

    return $out;
}

/**
 * Qué enlaces de unos registros RECIÉN CREADOS no han quedado atados, en UNA
 * lectura.
 *
 * El refuerzo de los enlaces era un `set_relationship` por enlace y registro
 * nuevo: en la lista de una reunión con catorce monitores, veintiocho llamadas
 * y unas siete esperas, para no crear nada, porque el campo plano ya los ata
 * al guardar (§3.1-bis del parte de estado). Guardar esa lista tardaba 15-20 s
 * (26/09/2026). Ahora se leen los registros nuevos por id —una llamada— y se
 * refuerza SOLO lo que no esté atado.
 *
 * `$esperados`: [id nuevo => [campo plano => id que tendría que llevar]].
 * Devuelve [id nuevo => [campos que faltan]]. Si la lectura falla, TODO queda
 * pendiente: se paga el refuerzo de antes, nunca se deja un enlace sin mirar.
 */
function sticpa_pl_enlaces_pendientes($objSCP, $module, $table, $esperados)
{
    $esperados = (array) $esperados;
    $ids = array();
    foreach (array_keys($esperados) as $id) {
        $id = sticpa_pl_safe_id($id);
        if ($id !== '') {
            $ids[] = "'" . $id . "'";
        }
    }
    $todos = array();
    foreach ($esperados as $id => $campos) {
        $todos[$id] = array_keys((array) $campos);
    }
    if (empty($ids)) {
        return $todos;
    }

    $campos = array('id');
    foreach ($esperados as $cs) {
        foreach (array_keys((array) $cs) as $c) {
            if (!in_array($c, $campos, true)) {
                $campos[] = $c;
            }
        }
    }
    $rows = $objSCP->getRecordsModule($module, $table . '.id IN (' . implode(',', $ids) . ')', $campos);
    if (!is_array($rows)) {
        return $todos;
    }

    $leidos = array();
    foreach ($rows as $row) {
        $v = isset($row->name_value_list) ? $row->name_value_list : null;
        if ($v && !empty($v->id->value)) {
            $leidos[(string) $v->id->value] = $v;
        }
    }

    $out = array();
    foreach ($esperados as $id => $cs) {
        $faltan = array();
        foreach ((array) $cs as $campo => $valor) {
            $tiene = isset($leidos[$id]->$campo->value) ? (string) $leidos[$id]->$campo->value : '';
            if ($tiene !== (string) $valor) {
                $faltan[] = $campo;
            }
        }
        if (!empty($faltan)) {
            $out[$id] = $faltan;
        }
    }
    return $out;
}

/**
 * ¿Se refuerzan con `set_relationship` los enlaces que ya van en el `set_entry`?
 *
 * Los enlaces de una inscripción o una asistencia nueva viajan DENTRO del
 * `set_entry`, en su campo plano (`..._ida`): es la regla del parte de estado
 * §3.1-bis y lo que hace la propia pantalla del CRM. El `set_relationship` de
 * después es un seguro por si esta instancia no los atara; si ya están atados
 * no crea nada. Cuesta dos llamadas por asistencia nueva (van en tanda), así
 * que cuando se haya comprobado en el CRM que los campos planos bastan, se
 * puede apagar sin tocar código:
 *
 *     add_filter('sticpa_pl_refuerzo_enlaces', '__return_false');
 */
function sticpa_pl_refuerzo_enlaces()
{
    return (bool) apply_filters('sticpa_pl_refuerzo_enlaces', true);
}

/**
 * Apunta en la caché del evento las inscripciones que se acaban de crear.
 *
 * AQUÍ HABÍA UN BUG QUE LO EXPLICA CASI TODO (26/09/2026). Tras crear una
 * inscripción se llamaba a `sticpa_pl_flush($objSCP, 'struct')`… y esa función
 * solo entiende 'state' y 'all': con 'struct' tiraba el ESTADO y dejaba el mapa
 * de inscripciones tal cual, con sus 24 horas por delante. Consecuencias:
 *
 *  - la pantalla, al releer tras guardar, no reconocía las asistencias
 *    recién creadas y decía «N marcas no han quedado guardadas» con todo bien
 *    escrito en el CRM;
 *  - y el guardado siguiente no encontraba la inscripción en el mapa y creaba
 *    OTRA, con su asistencia: duplicados en cada guardado hasta que la caché
 *    caducara o alguien pulsara refrescar.
 *
 * Además, el `flush` iba DENTRO del bucle de guardado y se llevaba por delante
 * (`forgetMemo()`) las actualizaciones que la tanda ya había traído, que se
 * volvían a mandar una a una.
 *
 * Ahora no se tira nada: el mapa cacheado se completa con lo que se sabe que
 * existe, que es exactamente lo que devolvería el CRM si se le preguntara.
 *
 * @param array $nuevas regId => contactId
 */
function sticpa_pl_regmap_remember($objSCP, $eventId, $nuevas)
{
    $eventId = (string) $eventId;
    $ttl = sticpa_pl_ttl_structure();
    if ($eventId === '' || empty($nuevas) || $ttl <= 0) {
        return;
    }
    $cacheKey = sticpa_pl_cache_key('regs', $objSCP, $eventId);
    $cached = get_transient($cacheKey);
    if (!is_array($cached)) {
        return;   // sin caché: la próxima lectura irá al CRM y ya las traerá
    }
    foreach ((array) $nuevas as $regId => $contactId) {
        $cached[(string) $regId] = (string) $contactId;
    }
    sticpa_pl_cache_put($cacheKey, $cached, $ttl);
}

/**
 * Las inscripciones que le faltan a un grupo de personas, creadas EN TANDA.
 *
 * POR QUÉ ESTO EXISTE. Una asistencia cuelga de la INSCRIPCIÓN, no de la
 * persona: es el modelo del CRM. Al guardar la lista de monitores se creaba una
 * asistencia por monitor aunque el monitor no estuviera inscrito al evento —y
 * casi ninguno lo está—, y esa asistencia nacía huérfana:
 *
 *  - sin nombre (el CRM lo compone de la inscripción: «Unknown - Unknown | »),
 *  - sin fecha, así que las consultas por rango no la ven,
 *  - y sin forma de volver a encontrarla, porque lo único que ata una
 *    asistencia a una persona es justo la inscripción que no tiene.
 *
 * Consecuencia: CADA guardado creaba otra. Un centenar de registros basura en
 * el CRM en una noche, y ninguno contaba para nada. Así que se crea la
 * inscripción que falta, la primera vez; a partir de ahí ya está en el mapa.
 *
 * EN TANDA, y no una a una (26/09/2026): la primera lista de una reunión son
 * catorce monitores sin inscribir, y eran catorce altas y catorce enlaces en
 * fila antes de escribir ni una asistencia. Medido en el CRM real: el primer
 * guardado de la reunión de Segart hizo unas setenta y cinco llamadas seguidas.
 *
 * `$regMap` se completa POR REFERENCIA: quien guarda y quien relee después
 * tienen que ver las inscripciones nuevas, o la relectura da por no guardado
 * lo que sí lo está.
 *
 * @return array regId => contactId de las que se han creado.
 */
function sticpa_pl_ensure_registrations($objSCP, $eventId, $contactIds, &$regMap)
{
    $eventId = sticpa_pl_safe_id($eventId);
    $regMap = (array) $regMap;
    if ($eventId === '') {
        return array();
    }

    $payloads = array();
    foreach ((array) $contactIds as $contactId) {
        $contactId = sticpa_pl_safe_id($contactId);
        if ($contactId === '' || isset($payloads[$contactId]) || in_array($contactId, $regMap, true)) {
            continue;
        }
        if (!apply_filters('sticpa_pl_crear_inscripciones', true, $contactId, $eventId)) {
            continue;
        }
        // LOS DOS ENLACES VAN EN EL PROPIO REGISTRO, en su campo plano. El de
        // la persona es el camino que usa la pantalla del CRM; el del evento es
        // el que usa el formulario de inscripción del área privada, que lleva
        // en producción desde siempre (inc/stic-action.php). Con el evento
        // atado al guardar, además, el CRM compone bien el nombre.
        $payloads[$contactId] = array(
            'stic_registrations_contactscontacts_ida' => $contactId,
            'stic_registrations_stic_eventsstic_events_ida' => $eventId,
            'assigned_user_id' => sticpa_pl_delegation($objSCP),
            // Sin fecha, la validación semanal del CRM marca «Fecha de inscripción
            // con valor no válido» (20/12/2026). Mismo formato que la inscripción
            // desde la ficha (inc/stic-registrations.php).
            'registration_date' => gmdate('Y-m-d H:i:s'),
        );
    }
    if (empty($payloads)) {
        return array();
    }

    // Las altas, en lotes y en UNA tanda: son independientes entre sí.
    $nuevas = array();
    foreach (sticpa_pl_crear_en_lotes($objSCP, 'stic_Registrations', $payloads) as $contactId => $newId) {
        if ($newId) {
            $nuevas[(string) $newId] = (string) $contactId;
        }
    }
    if (empty($nuevas)) {
        return array();
    }

    // El refuerzo del enlace al evento, también en una tanda. Si el campo
    // plano ya lo ató, esto no crea nada. Si FALLA, esa inscripción no se usa:
    // una asistencia colgada de una inscripción sin evento no la vería nadie, y
    // el guardado siguiente crearía otra.
    if (sticpa_pl_refuerzo_enlaces()) {
        // Solo las que el campo plano no haya atado (una lectura, ver
        // `sticpa_pl_enlaces_pendientes()`).
        $campoEvento = 'stic_registrations_stic_eventsstic_events_ida';
        $esperados = array();
        foreach ($nuevas as $regId => $contactId) {
            $esperados[$regId] = array($campoEvento => $eventId);
        }
        $sinAtar = array_intersect_key(
            $nuevas,
            sticpa_pl_enlaces_pendientes($objSCP, 'stic_Registrations', 'stic_registrations', $esperados)
        );
        $fallidas = array();
        $enlazar = function () use ($objSCP, $sinAtar, $eventId, &$fallidas) {
            foreach ($sinAtar as $regId => $contactId) {
                $ok = $objSCP->set_relationship('stic_Registrations', $regId, 'stic_registrations_stic_events', array($eventId));
                if ($ok === false && !sticpa_pl_collecting()) {
                    $fallidas[$regId] = true;
                }
            }
        };
        sticpa_pl_prime($objSCP, $enlazar);
        $enlazar();
        $nuevas = array_diff_key($nuevas, $fallidas);
    }

    foreach ($nuevas as $regId => $contactId) {
        $regMap[$regId] = $contactId;
    }
    sticpa_pl_regmap_remember($objSCP, $eventId, $nuevas);
    return $nuevas;
}

/**
 * El payload de ACTUALIZAR una asistencia, en un solo sitio.
 *
 * Lo arman dos: la tanda paralela que se adelanta a las escrituras y la
 * escritura de verdad. Tienen que mandar EXACTAMENTE lo mismo —el memo va por
 * la firma de la petición— o la tanda no sirve de nada y se paga dos veces.
 */
function sticpa_pl_att_update_payload($existing, $personId, $key, $note = null)
{
    $payload = array('id' => $existing[$personId]['id'], 'status' => $key);
    // El motivo SOLO si cambia: mandarlo igual en cada guardado ensucia el
    // registro de auditoría del CRM con cambios que no son cambios. Una cadena
    // vacía sí se escribe cuando antes había algo: borrar es deliberado.
    if ($note !== null) {
        $before = isset($existing[$personId]['description'])
            ? (string) $existing[$personId]['description'] : '';
        if ((string) $note !== $before) {
            $payload['description'] = (string) $note;
        }
    }
    return $payload;
}

/**
 * Crea varios registros del mismo módulo en POCAS peticiones y en UNA tanda.
 *
 * GUARDAR MONITORES TARDABA 20 s (27/09/2026). Con treinta monitores eran
 * treinta `set_entry`, de cuatro en cuatro: ocho esperas, y en cada una el CRM
 * arranca una petición entera para guardar UNA fila. Aquí las filas se reparten
 * en cuatro `set_entries` —la concurrencia del transporte— que salen a la vez:
 * una espera, y cada petición guarda un cuarto. Nunca va más lento que antes:
 * si todo el tiempo fuera guardar, sería lo mismo; todo lo demás (red, arranque,
 * sesión) se paga cuatro veces en vez de treinta.
 *
 * La red de seguridad, porque esto escribe:
 *  - Si el CRM contesta un error SIN `ids` (p. ej. no conoce `set_entries`),
 *    no ha escrito nada: ese lote se hace a la antigua, una a una.
 *  - Si no hay respuesta, o faltan ids, NO se reintenta: podría duplicar. Esas
 *    filas salen como fallidas; el guardado siguiente encuentra lo escrito
 *    (va atado por los campos planos) y lo actualiza.
 *  - Los enlaces se siguen comprobando después (`sticpa_pl_enlaces_pendientes`).
 *
 * `$tambien`: un acompañante que viaja en la misma tanda (la lista de
 * monitores), y le quita un hueco a los lotes. Se apaga con el filtro
 * `sticpa_pl_set_entries` y vuelve a ser una `set_entry` por fila.
 *
 * @return array [clave => id nuevo | null]; los motivos de los fallos, en $errores.
 */
function sticpa_pl_crear_en_lotes($objSCP, $module, $payloads, $tambien = null, &$errores = array())
{
    $payloads = (array) $payloads;
    $claves = array_keys($payloads);
    $out = array_fill_keys($claves, null);
    $errores = array();

    $enLotes = count($claves) >= 2
        && method_exists($objSCP, 'set_entries')
        && apply_filters('sticpa_pl_set_entries', true);

    // El acompañante va como PARÁMETRO y no capturado: en el respaldo ya viajó
    // con los lotes, y capturado aquí se habría mandado otra vez (una lista de
    // monitores escrita dos veces).
    $unaAUna = function ($lista, $conTambien) use ($objSCP, $module, $payloads, &$out, &$errores) {
        $escribir = function () use ($objSCP, $module, $payloads, $lista, $conTambien) {
            foreach ($lista as $k) {
                $objSCP->set_entry($module, $payloads[$k]);
            }
            if (is_callable($conTambien)) {
                $conTambien();
            }
        };
        sticpa_pl_prime($objSCP, $escribir);
        foreach ($lista as $k) {
            $id = $objSCP->set_entry($module, $payloads[$k]);
            $out[$k] = $id ? (string) $id : null;
            if (!$id) {
                $errores[$k] = sticpa_pl_crm_error($objSCP);
            }
        }
        if (is_callable($conTambien)) {
            $conTambien();
        }
    };

    if (!$enLotes) {
        $unaAUna($claves, $tambien);
        return $out;
    }

    $huecos = max(1, (int) apply_filters('sticpa_pl_lotes', 4) - (is_callable($tambien) ? 1 : 0));
    $lotes = array_chunk($claves, max(1, (int) ceil(count($claves) / $huecos)));
    $respuestas = array();
    $enviar = function () use ($objSCP, $module, $payloads, $lotes, $tambien, &$respuestas) {
        foreach ($lotes as $i => $lote) {
            $filas = array();
            foreach ($lote as $k) {
                $filas[] = $payloads[$k];
            }
            $r = $objSCP->set_entries($module, $filas);
            if (!sticpa_pl_collecting()) {
                $respuestas[$i] = array('r' => $r, 'error' => sticpa_pl_crm_error($objSCP));
            }
        }
        if (is_callable($tambien)) {
            $tambien();
        }
    };
    sticpa_pl_prime($objSCP, $enviar);
    $enviar();

    $aLaAntigua = array();
    foreach ($lotes as $i => $lote) {
        $r = isset($respuestas[$i]['r']) ? $respuestas[$i]['r'] : null;
        $motivo = isset($respuestas[$i]['error']) ? (string) $respuestas[$i]['error'] : '';
        $ids = (is_object($r) && isset($r->ids) && is_array($r->ids)) ? array_values($r->ids) : null;
        if ($ids !== null && count($ids) === count($lote)) {
            foreach ($lote as $j => $k) {
                $id = trim((string) $ids[$j]);
                if ($id !== '' && $id !== '-1') {
                    $out[$k] = $id;
                } else {
                    $errores[$k] = ($motivo !== '') ? $motivo : 'set_entries sin id para esta fila';
                }
            }
            continue;
        }
        if (is_object($r) && !isset($r->ids)) {
            $aLaAntigua = array_merge($aLaAntigua, $lote);   // error claro: no ha escrito nada
            continue;
        }
        foreach ($lote as $k) {
            $errores[$k] = ($motivo !== '') ? $motivo : 'set_entries sin respuesta completa: no se reintenta para no duplicar';
        }
    }
    if (!empty($aLaAntigua)) {
        $unaAUna($aLaAntigua, null);   // el acompañante ya viajó con los lotes
    }
    return $out;
}

/**
 * ¿Hay que escribir esta asistencia, o ya está así en el CRM?
 *
 * Volver a guardar una lista reescribía TODAS las asistencias, también las que
 * no habían cambiado: con treinta monitores, treinta escrituras (ocho esperas)
 * para corregir una falta (27/09/2026). Si el estado es el mismo y el motivo
 * también —o esta pantalla no tiene motivos—, no se escribe: el CRM ya lo dice.
 * Lo usan la tanda y la escritura de verdad, que tienen que decidir lo mismo o
 * el memo no acierta.
 */
function sticpa_pl_att_needs_update($existing, $personId, $key, $note = null)
{
    if (!isset($existing[$personId]['id'])) {
        return true;
    }
    $antes = isset($existing[$personId]['status']) ? (string) $existing[$personId]['status'] : '';
    if ($antes !== (string) $key) {
        return true;
    }
    if ($note === null) {
        return false;
    }
    $motivoAntes = isset($existing[$personId]['description']) ? (string) $existing[$personId]['description'] : '';
    return (string) $note !== $motivoAntes;
}

/**
 * Adelanta EN UNA TANDA todas las asistencias que solo hay que actualizar.
 *
 * Guardar la lista de un C1 de doce eran doce escrituras en fila, una detrás de
 * otra, con el monitor mirando la rueda: en móvil, seis segundos largos. Son
 * independientes entre sí —doce filas distintas de la misma tabla— así que
 * salen juntas y después cada una encuentra su respuesta ya traída.
 *
 * Las que hay que CREAR no entran: necesitan el id que devuelve el CRM para
 * atarlas, así que van en serie. Son la excepción, no el caso normal.
 */
function sticpa_pl_prime_attendance_updates($objSCP, $marks, $existing, $notes = null, $tambien = null)
{
    $payloads = array();
    foreach ((array) $marks as $personId => $key) {
        $key = (string) $key;
        if ($key === '' || !sticpa_pl_is_state($key) || !isset($existing[$personId]['id'])) {
            continue;
        }
        // EL MISMO CRITERIO QUE LA ESCRITURA DE VERDAD, o el memo no acierta.
        //
        // `$notes === null` significa «esta pantalla no tiene motivos» (los
        // monitores); un array significa «sí los tiene, y el de esta persona
        // está vacío», que NO es lo mismo: con un motivo escrito antes, el
        // vacío se escribe para borrarlo. Si aquí se pusiera `null` en los dos
        // casos, el payload de la tanda no llevaría `description`, el de la
        // escritura sí, y se pagarían las dos.
        $note = ($notes === null)
            ? null
            : (isset($notes[$personId]) ? (string) $notes[$personId] : '');
        if (!sticpa_pl_att_needs_update($existing, $personId, $key, $note)) {
            continue;   // ya está así en el CRM
        }
        $payloads[] = sticpa_pl_att_update_payload($existing, $personId, $key, $note);
    }
    // `$tambien`: otra escritura que viaja en la MISMA tanda (la lista de
    // monitores al volver a guardarla). Devuelve si ha habido tanda, para que
    // quien la pasa sepa si su escritura ya está traída.
    $extra = is_callable($tambien) ? 1 : 0;
    if (count($payloads) + $extra < 2) {
        return false;   // una sola escritura no gana nada por ir «en paralelo»
    }
    sticpa_pl_prime($objSCP, function () use ($objSCP, $payloads, $tambien) {
        foreach ($payloads as $p) {
            $objSCP->set_entry('stic_Attendances', $p);
        }
        if (is_callable($tambien)) {
            $tambien();
        }
    });
    return true;
}

/**
 * El payload de CREAR una asistencia, en un solo sitio (lo usan la tanda y la
 * escritura de verdad, y tienen que mandar exactamente lo mismo).
 */
function sticpa_pl_att_create_payload($objSCP, $sessionId, $regId, $key, $sessionStart = 0, $note = null)
{
    // LOS ENLACES VAN EN EL PROPIO `set_entry`, no en un `set_relationship` de
    // después. El CRM compone el nombre de la asistencia AL GUARDAR, a partir
    // de la persona y de la sesión: si los enlaces llegan más tarde, el nombre
    // ya se ha quedado en «Unknown - Unknown | » para siempre.
    $payload = array(
        'status' => $key,
        'assigned_user_id' => sticpa_pl_delegation($objSCP),
        'stic_attendances_stic_sessionsstic_sessions_ida' => sticpa_pl_safe_id($sessionId),
        'stic_attendances_stic_registrationsstic_registrations_ida' => (string) $regId,
    );
    // `start_date` es una columna de verdad y por ella se consulta por rango.
    // Sin ella la asistencia es invisible para media aplicación. (`end_date` no
    // existe en este módulo: verificado, la API devuelve 400 si se manda.)
    if ((int) $sessionStart > 0) {
        $payload['start_date'] = date('Y-m-d H:i:s', (int) $sessionStart);
    }
    if ($note !== null && (string) $note !== '') {
        $payload['description'] = (string) $note;
    }
    return $payload;
}

/**
 * Escribe las asistencias de una sesión: actualiza las que hay y crea las que
 * faltan, TODO EN TANDAS.
 *
 * Está en UN sitio porque participantes y monitores hacían lo mismo con dos
 * copias del código, y solo una de las dos se arreglaba cada vez.
 *
 * LA REGLA: no se crea una asistencia sin inscripción detrás. Una asistencia
 * huérfana no la cuenta el CRM, no se puede volver a encontrar y se duplica en
 * cada guardado — es peor que no escribir nada, porque además no se nota.
 *
 * EN TANDAS (26/09/2026). Antes era una persona detrás de otra, y para quien
 * no tenía asistencia eran CINCO viajes al CRM en fila: la inscripción, su
 * enlace, la asistencia y sus dos enlaces. Catorce monitores sin inscribir,
 * setenta viajes: un minuto largo mirando la rueda, y la webview o el servidor
 * cortaban antes. Ahora cada paso sale en UNA tanda para todos —las
 * inscripciones que faltan, las asistencias nuevas, sus enlaces— y las
 * actualizaciones, que son lo normal, siguen yendo en la suya. Una tanda no
 * lleva más de cuatro en vuelo (`sticpa_crm_multi_concurrency`, plan 034):
 * catorce altas son cuatro esperas, no una, pero tampoco catorce.
 *
 * `$regMap` se completa POR REFERENCIA con las inscripciones que se crean: la
 * pantalla relee después con él, y sin ellas daría por no guardado lo que sí.
 *
 * @param array      $marks  personId => clave de estado (lo vacío no se escribe).
 * @param array|null $notes  personId => motivo, o null si la pantalla no los tiene.
 * @return array personId => array('ok' => bool, 'error' => array|null)
 */
function sticpa_pl_write_attendances($objSCP, $sessionId, $marks, $existing, &$regMap, $eventId = '', $sessionStart = 0, $notes = null, $conLasAltas = null, $conLosEnlaces = null)
{
    $regMap = (array) $regMap;
    $out = array();

    /* LOS ACOMPAÑANTES (26/09/2026). `$conLasAltas` es otra escritura —la
     * lista de monitores— que viaja en la MISMA tanda que las asistencias; y
     * `$conLosEnlaces`, los enlaces de esa lista, en la tanda de la lectura de
     * comprobación. Antes eran dos esperas más, una detrás de otra, al final
     * del guardado. Se llaman dos veces cada uno (recolecta y de verdad), así
     * que tienen que mandar lo mismo las dos y guardar su resultado solo fuera
     * de la recolecta. Si su tanda no llega a hacerse, salen solos al final. */
    $correr = function ($fn) use ($objSCP) {
        if (is_callable($fn)) {
            sticpa_pl_prime($objSCP, $fn);
            $fn();
        }
    };
    $altasHechas = !is_callable($conLasAltas);
    $enlacesHechos = !is_callable($conLosEnlaces);

    $validas = array();
    foreach ((array) $marks as $personId => $key) {
        $key = (string) $key;
        if ($key !== '' && sticpa_pl_is_state($key)) {
            $validas[(string) $personId] = $key;
        }
    }
    if (empty($validas)) {
        $correr($altasHechas ? null : $conLasAltas);
        $correr($enlacesHechos ? null : $conLosEnlaces);
        return $out;
    }
    // `null` = esta pantalla no tiene motivos; un array = sí los tiene, y el
    // vacío de una persona BORRA el que hubiera (ver `..._att_update_payload`).
    $notaDe = function ($personId) use ($notes) {
        if ($notes === null) {
            return null;
        }
        return isset($notes[$personId]) ? (string) $notes[$personId] : '';
    };

    $sinAsistencia = array();
    foreach ($validas as $personId => $key) {
        if (!isset($existing[$personId]['id'])) {
            $sinAsistencia[] = $personId;
        }
    }

    // 1. Las que ya existen: actualizar, todas en una tanda. Si no hay nada
    // que crear, el acompañante va aquí (volver a guardar una lista).
    if (empty($sinAsistencia) && !$altasHechas) {
        sticpa_pl_prime_attendance_updates($objSCP, $validas, $existing, $notes, $conLasAltas);
        $conLasAltas();
        $altasHechas = true;
    } else {
        sticpa_pl_prime_attendance_updates($objSCP, $validas, $existing, $notes);
    }

    // 2. Las que no existen: primero la inscripción que les falte (en tanda)…
    if (!empty($sinAsistencia)) {
        sticpa_pl_ensure_registrations($objSCP, $eventId, $sinAsistencia, $regMap);
    }

    // …y después la asistencia, también en tanda.
    $altas = array();
    foreach ($sinAsistencia as $personId) {
        $regId = array_search($personId, $regMap, true);
        if ($regId === false || (string) $regId === '') {
            continue;
        }
        $altas[$personId] = sticpa_pl_att_create_payload(
            $objSCP, $sessionId, (string) $regId, $validas[$personId], $sessionStart, $notaDe($personId)
        );
    }
    // Las altas, en lotes y en UNA tanda (con la lista de acompañante).
    $idsAltas = array();
    $erroresAltas = array();
    if (!empty($altas)) {
        $tambienAqui = $altasHechas ? null : $conLasAltas;
        $idsAltas = sticpa_pl_crear_en_lotes($objSCP, 'stic_Attendances', $altas, $tambienAqui, $erroresAltas);
        if (is_callable($tambienAqui)) {
            $altasHechas = true;
        }
    }
    if (!$altasHechas) {
        $correr($conLasAltas);   // no ha habido tanda de altas: sale sola
        $altasHechas = true;
    }

    // 3. Las escrituras de verdad: casi todas encuentran ya su respuesta.
    $creadas = array();
    foreach ($validas as $personId => $key) {
        if (isset($existing[$personId]['id'])) {
            if (!sticpa_pl_att_needs_update($existing, $personId, $key, $notaDe($personId))) {
                $out[$personId] = array('ok' => true, 'error' => null);
                continue;   // ya está así en el CRM: no se reescribe
            }
            $payload = sticpa_pl_att_update_payload($existing, $personId, $key, $notaDe($personId));
            $out[$personId] = $objSCP->set_entry('stic_Attendances', $payload)
                ? array('ok' => true, 'error' => null)
                : array('ok' => false, 'error' => array(
                    'paso' => 'asistencia_actualizar',
                    'id' => $existing[$personId]['id'],
                    'error' => sticpa_pl_crm_error($objSCP),
                ));
            continue;
        }
        if (!isset($altas[$personId])) {
            $out[$personId] = array('ok' => false, 'error' => array(
                'paso' => 'sin_inscripcion',
                'id' => $personId,
                'error' => __('no tiene inscripción en el evento y no se ha podido crear: su asistencia NO se ha escrito, porque una asistencia sin inscripción no la cuenta el CRM y no se puede volver a encontrar', 'sticpa'),
            ));
            continue;
        }
        $newId = isset($idsAltas[$personId]) ? $idsAltas[$personId] : null;
        if (!$newId) {
            $out[$personId] = array('ok' => false, 'error' => array(
                'paso' => 'asistencia_crear',
                'id' => $personId,
                'error' => isset($erroresAltas[$personId]) ? $erroresAltas[$personId] : '',
            ));
            continue;
        }
        $creadas[(string) $newId] = $altas[$personId]['stic_attendances_stic_registrationsstic_registrations_ida'];
        $out[$personId] = array('ok' => true, 'error' => null);
    }

    // 4. Y por relación SOLO lo que el campo plano no haya atado: una lectura
    // de las nuevas y, si alguna falla, su refuerzo en UNA tanda.
    if (!empty($creadas) && sticpa_pl_refuerzo_enlaces()) {
        $campoSesion = 'stic_attendances_stic_sessionsstic_sessions_ida';
        $campoInsc = 'stic_attendances_stic_registrationsstic_registrations_ida';
        $esperados = array();
        foreach ($creadas as $attId => $regId) {
            $esperados[$attId] = array($campoSesion => $sessionId, $campoInsc => $regId);
        }
        // La lectura y los enlaces del acompañante, en UNA tanda.
        $leer = function () use ($objSCP, $esperados, $conLosEnlaces, $enlacesHechos) {
            sticpa_pl_enlaces_pendientes($objSCP, 'stic_Attendances', 'stic_attendances', $esperados);
            if (!$enlacesHechos && is_callable($conLosEnlaces)) {
                $conLosEnlaces();
            }
        };
        sticpa_pl_prime($objSCP, $leer);
        if (!$enlacesHechos) {
            $conLosEnlaces();
            $enlacesHechos = true;
        }
        $pendientes = sticpa_pl_enlaces_pendientes($objSCP, 'stic_Attendances', 'stic_attendances', $esperados);
        if (!empty($pendientes)) {
            $enlazar = function () use ($objSCP, $creadas, $sessionId, $pendientes, $campoSesion, $campoInsc) {
                foreach ($pendientes as $attId => $faltan) {
                    if (in_array($campoSesion, $faltan, true)) {
                        $objSCP->set_relationship('stic_Attendances', $attId, 'stic_attendances_stic_sessions', array($sessionId));
                    }
                    if (in_array($campoInsc, $faltan, true)) {
                        $objSCP->set_relationship('stic_Attendances', $attId, 'stic_attendances_stic_registrations', array($creadas[$attId]));
                    }
                }
            };
            sticpa_pl_prime($objSCP, $enlazar);
            $enlazar();
        }
    }
    if (!$enlacesHechos) {
        $correr($conLosEnlaces);   // sin altas que comprobar: salen solos
    }

    return $out;
}

/**
 * Ausencias seguidas de cada participante, hasta la sesión que se está marcando.
 *
 * El aviso de "3 ausencias seguidas" es lo que hace que la lista sirva para
 * algo más que registrar. El problema es el coste: el histórico completo de un
 * participante es una consulta POR PARTICIPANTE, y once llamadas al abrir la
 * pantalla más usada de la aplicación no se pagan con un aviso.
 *
 * Así que se da la vuelta a la consulta: en vez de preguntar por persona, se
 * preguntan las asistencias de las últimas `umbral` SESIONES celebradas —tres
 * llamadas, las mismas tanto para un grupo de 8 como de 30— y de ahí sale la
 * racha de todos a la vez.
 *
 * Mirar solo hasta el umbral es a propósito: el aviso salta al llegar a tres, y
 * saber que van cinco no cambia lo que hay que hacer. Se devuelve el umbral
 * como techo, que es lo que la fila necesita para decidir si avisa.
 *
 * Una sesión SIN marcar corta la racha, igual que en sticpa_pl_absence_streak():
 * un hueco en los datos no es una falta y no se acusa a nadie por él.
 *
 * La sesión que se está marcando se EXCLUYE: lo que se acaba de tocar en
 * pantalla no puede contar en un aviso que se pinta a la vez.
 */
/**
 * Las asistencias de VARIAS sesiones en UNA llamada, por rango de fechas.
 *
 * Las rachas de ausencias mira las tres últimas sesiones celebradas, y eso eran
 * tres llamadas al CRM en la pantalla más usada de la aplicación. Son la misma
 * tabla y fechas contiguas: `start_date` de `stic_Attendances` es una columna de
 * verdad, así que se piden por rango y se reparten aquí.
 *
 * Devuelve [sessionId][contactId] => array('id','status',…), o un array vacío
 * si no se puede: quien llame tiene que poder distinguirlo y reintentar por
 * sesión, porque un filtro de fechas que el CRM no digiera devuelve vacío sin
 * decir nada (la lección de §9 de PASAR-LISTA-CAMPOS-CRM.md).
 */
/**
 * El filtro por fechas de `sticpa_pl_attendances_for_sessions()`: SOLO los días
 * que tienen sesión, no el tramo entero entre la primera y la última.
 *
 * Con las sesiones de un sábado tras otro da casi lo mismo. Con las REUNIONES
 * no: son tres o cuatro repartidas por el curso, y el tramo de septiembre a
 * junio traía todas las asistencias de la delegación —las de cada sábado de
 * cada chaval— para quedarse con las de cuatro días (26/09/2026). Cada sesión
 * abre su ventana de un día por cada lado (la asistencia lleva la hora de la
 * sesión, y un desfase de zona horaria no puede dejar fuera un sábado), y las
 * que se solapan se juntan.
 *
 * @param int[] $starts inicios de las sesiones (timestamps).
 */
function sticpa_pl_attendance_days_sql($starts)
{
    $starts = array_values(array_filter(array_map('intval', (array) $starts)));
    sort($starts);
    $ventanas = array();
    foreach ($starts as $ts) {
        $desde = $ts - DAY_IN_SECONDS;
        $hasta = $ts + DAY_IN_SECONDS;
        $n = count($ventanas);
        if ($n > 0 && $desde <= $ventanas[$n - 1][1]) {
            $ventanas[$n - 1][1] = max($ventanas[$n - 1][1], $hasta);
        } else {
            $ventanas[] = array($desde, $hasta);
        }
    }
    $trozos = array();
    foreach ($ventanas as $v) {
        $trozos[] = "(stic_attendances.start_date >= '" . esc_sql(date('Y-m-d H:i:s', $v[0])) . "'"
            . " AND stic_attendances.start_date <= '" . esc_sql(date('Y-m-d H:i:s', $v[1])) . "')";
    }
    return empty($trozos) ? '1=0' : '(' . implode(' OR ', $trozos) . ')';
}

function sticpa_pl_attendances_for_sessions($objSCP, $sessions, $regMap)
{
    if (function_exists('sticpa_mw_reset_ultimo')) {
        sticpa_mw_reset_ultimo('attendancesForSessions');
    }
    $deleg = sticpa_pl_delegation($objSCP);
    if (!$deleg || empty($sessions) || empty($regMap)) {
        return array();
    }

    $starts = array();
    $ids = array();
    foreach ($sessions as $s) {
        if (!empty($s['start'])) {
            $starts[] = (int) $s['start'];
        }
        $ids[(string) $s['id']] = true;
    }
    if (empty($starts)) {
        return array();
    }

    // El rango se abre un día por cada lado: la asistencia lleva la hora de la
    // sesión, y un desfase de zona horaria no puede dejar fuera un sábado.
    $from = date('Y-m-d H:i:s', min($starts) - DAY_IN_SECONDS);
    $to = date('Y-m-d H:i:s', max($starts) + DAY_IN_SECONDS);

    $cacheKey = sticpa_pl_cache_key('attrange', $objSCP, $from . '|' . $to . '|' . md5(implode(',', array_keys($ids))));
    $ttl = sticpa_pl_ttl_state();
    if ($ttl > 0) {
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
    }

    // Por el middleware (paso 1b): por las sesiones, no por una ventana de fechas.
    $rows = sticpa_pl_mw($objSCP, 'attendancesForSessions', array('sesiones' => array_map('strval', array_keys($ids))));
    if ($rows === null) {
        $rows = $objSCP->getRecordsModule(
            'stic_Attendances',
            "stic_attendances.assigned_user_id = '" . sticpa_pl_safe_id($deleg) . "'"
            . ' AND ' . sticpa_pl_attendance_days_sql($starts),
            array(
                'id', 'status', 'description',
                'stic_attendances_stic_sessionsstic_sessions_ida',
                'stic_attendances_stic_registrationsstic_registrations_ida',
            ),
            array(
                'sesion' => array(
                    'relationshipName' => 'stic_attendances_stic_sessions',
                    'fields' => array('id', 'name'),
                ),
                'inscripcion' => array(
                    'relationshipName' => 'stic_attendances_stic_registrations',
                    'fields' => array('id', 'name'),
                ),
            )
        );
    }

    $out = array();
    if (is_array($rows)) {
        foreach ($rows as $row) {
            $v = isset($row->name_value_list) ? $row->name_value_list : null;
            if (!$v || empty($v->id->value)) {
                continue;
            }
            $sid = sticpa_pl_nvl_first($v, array('sesion_id', 'stic_attendances_stic_sessionsstic_sessions_ida'));
            if ($sid === '' || !isset($ids[$sid])) {
                continue;   // del rango, pero de otra sesión: no es de este grupo de fechas
            }
            $regId = sticpa_pl_nvl_first($v, array('inscripcion_id', 'stic_attendances_stic_registrationsstic_registrations_ida'));
            if ($regId === '' || !isset($regMap[$regId])) {
                continue;
            }
            $status = isset($v->status->value) ? (string) $v->status->value : '';
            $out[$sid][$regMap[$regId]] = array(
                'id' => (string) $v->id->value,
                'status' => sticpa_pl_is_state($status) ? $status : '',
                'description' => isset($v->description->value) ? (string) $v->description->value : '',
                'registration_id' => $regId,
            );
        }
    }

    sticpa_pl_cache_put($cacheKey, $out, $ttl);
    return $out;
}

function sticpa_pl_group_streaks($objSCP, $sessions, $currentSessionId, $regMap = array())
{
    $threshold = sticpa_pl_streak_threshold();
    if ($threshold < 1) {
        return array();
    }

    // Solo lo ya celebrado y sin la sesión que se está marcando.
    $elapsed = array();
    foreach (sticpa_pl_elapsed_sessions($sessions) as $s) {
        if ($s['id'] !== (string) $currentSessionId) {
            $elapsed[] = $s;
        }
    }
    // Las `umbral` últimas, de la más reciente hacia atrás.
    $look = array_reverse(array_slice($elapsed, -1 * $threshold));
    if (empty($look)) {
        return array();
    }

    // La firma va DENTRO del valor y no en la clave: así la clave es fija y
    // sticpa_pl_flush('state') la puede tirar al guardar, igual que el resto
    // del estado. Con la firma en la clave, cada grupo dejaría su propia
    // entrada y ninguna se invalidaría al guardar una lista.
    $ids = array();
    foreach ($look as $s) {
        $ids[] = $s['id'];
    }
    $sig = md5(implode(',', $ids) . '|' . implode(',', array_keys((array) $regMap)));
    $cacheKey = sticpa_pl_cache_key('streaks', $objSCP);
    $ttl = sticpa_pl_ttl_state();
    if ($ttl > 0) {
        $cached = get_transient($cacheKey);
        if (is_array($cached) && isset($cached['sig'], $cached['data']) && $cached['sig'] === $sig) {
            return $cached['data'];
        }
    }

    $states = sticpa_pl_states();
    $streaks = array();
    $closed = array();      // a quien ya se le ha cortado la racha no se le suma más

    // UNA llamada para las tres sesiones. Si el rango de fechas no devuelve
    // nada, se cae a preguntar sesión por sesión: un filtro que el CRM no
    // digiera devuelve vacío sin decir nada, y una racha que desaparece en
    // silencio se lleva por delante el aviso de "3 ausencias seguidas".
    $porSesion = sticpa_pl_attendances_for_sessions($objSCP, $look, $regMap);

    foreach ($look as $s) {
        $att = isset($porSesion[$s['id']])
            ? $porSesion[$s['id']]
            // El respaldo NO corre en la pasada de recolecta (la regla del plan
            // 034 para todo cargador que entre en una tanda): ahí `$porSesion`
            // sale vacío a propósito y se colaban en la tanda dos consultas
            // inútiles (plan 042, VEL-2: tanda de 4 en vez de 2).
            // Ni cuando las asistencias han salido del middleware: allí un vacío
            // es un vacío de verdad, no un filtro que el CRM no ha digerido.
            : ((empty($porSesion) && !sticpa_pl_collecting() && !sticpa_pl_mw_ultimo('attendancesForSessions'))
                ? sticpa_pl_session_attendances($objSCP, $s['id'], $regMap)
                : array());
        foreach ((array) $regMap as $contactId) {
            if (isset($closed[$contactId])) {
                continue;
            }
            $key = isset($att[$contactId]['status']) ? $att[$contactId]['status'] : '';
            if (!sticpa_pl_is_state($key) || !$states[$key]['absence']) {
                // Vino, o no hay dato: en los dos casos la racha se acaba aquí.
                $closed[$contactId] = true;
                continue;
            }
            $streaks[$contactId] = (isset($streaks[$contactId]) ? $streaks[$contactId] : 0) + 1;
        }
    }

    // Por `cache_put` y no por `set_transient` a pelo: es quien respeta la
    // pasada de recolecta (si no, cachearía el vacío que devuelve a propósito).
    sticpa_pl_cache_put($cacheKey, array('sig' => $sig, 'data' => $streaks), $ttl);
    return $streaks;
}

/**
 * La lista de un grupo en una sesión: null si no hay registro.
 *
 * `LIS_listas` es lo que distingue "no ha venido nadie" de "nadie ha pasado
 * lista", que en un modelo de un evento compartido por todos los grupos no se
 * puede deducir de las asistencias.
 */
/**
 * TODAS las listas de la delegación, en UNA llamada, indexadas por sesión y grupo.
 *
 * POR QUÉ EXISTE. El resumen pedía las listas SESIÓN POR SESIÓN: doce sesiones
 * por tres etapas son hasta treinta y seis llamadas al CRM para pintar una
 * pantalla, y cada llamada cuesta medio segundo largo. Medido: la pantalla
 * tardaba casi nueve segundos. La pantalla de marcado pedía otra por su cuenta.
 *
 * Son todas la misma tabla. Se pide una vez, filtrada por delegación, y de aquí
 * salen `sticpa_pl_lista()` y `sticpa_pl_listas_by_session()` sin gastar nada.
 *
 * El tamaño está acotado por la propia realidad: un curso son 24 sesiones y una
 * delegación grande 28 grupos, y solo existen las listas que alguien ha pasado.
 *
 * @return array [sessionId][groupId] => array('id','estado','pasada_el',…)
 */
function sticpa_pl_all_listas($objSCP)
{
    $index = sticpa_pl_listas_index($objSCP);
    return $index['participantes'];
}

/**
 * Las listas de MONITORES de la delegación: sessionId => datos de la lista.
 *
 * Van en su propio mapa, no colgadas de un grupo, porque una lista de monitores
 * no es de un grupo: el alcance de coordinación es la etapa. Sale de la MISMA
 * llamada y la MISMA caché que las de participantes (ver
 * `sticpa_pl_listas_index()`), así que no cuesta ninguna consulta extra.
 *
 * ⚠️ UNA POR SESIÓN Y DELEGACIÓN. Si MIC y COM comparten evento —y por tanto
 * sesiones— sus coordinadores comparten esta lista, y el último que guarde deja
 * sus números. Las ASISTENCIAS de cada monitor son correctas en cualquier caso
 * (son por persona); lo que se pisa es el resumen. Separarlas de verdad pide un
 * campo de etapa en `LIS_listas` que hoy NO existe, y aquí no se inventan
 * campos: está anotado en PASAR-LISTA-COORDINACION.md.
 */
function sticpa_pl_all_listas_monitores($objSCP)
{
    $index = sticpa_pl_listas_index($objSCP);
    return $index['monitores'];
}

/**
 * Una sola lectura de `LIS_listas` para las dos familias.
 *
 * Devuelve array('participantes' => [sesion][grupo] => …, 'monitores' =>
 * [sesion] => …). Lo que separa las dos es `ajmcm_tipo_c`, que es justo para
 * lo que existe ese campo: la lista del C1 y la de monitores del COM viven en
 * la misma sesión y no se pueden pisar.
 */
function sticpa_pl_listas_index($objSCP)
{
    // `v` es la VERSIÓN de la forma de este índice. Sin ella, una caché escrita
    // por la versión anterior —que no lleva `monitor_id`— se colaría tal cual y
    // la ficha de todos los monitores diría «no ha pasado ninguna lista»
    // durante cinco minutos, sin que nada fallara. Un dato que falta y no se
    // nota es peor que un error.
    $vacio = array('v' => 3, 'participantes' => array(), 'monitores' => array(), 'duplicadas' => array());

    $deleg = sticpa_pl_delegation($objSCP);
    if (!$deleg) {
        return $vacio;
    }

    $cacheKey = sticpa_pl_cache_key('listas', $objSCP);
    $ttl = sticpa_pl_ttl_state();
    if ($ttl > 0) {
        $cached = get_transient($cacheKey);
        // La comprobación de las dos claves NO es paranoia: una caché escrita
        // por la versión anterior tiene la forma vieja (plana) y colarla aquí
        // daría un índice sin monitores y con las participantes en el sitio
        // equivocado.
        if (is_array($cached) && isset($cached['participantes']) && isset($cached['monitores'])
            && isset($cached['v']) && (int) $cached['v'] === 3) {
            return $cached;
        }
    }

    // Por el middleware (paso 1a).
    $rows = sticpa_pl_mw($objSCP, 'listas');
    if ($rows === null) {
        $rows = $objSCP->getRecordsModule(
            'LIS_listas',
            "lis_listas.assigned_user_id = '" . sticpa_pl_safe_id($deleg) . "'",
            array(
                'id', 'estado', 'pasada_el', 'n_asistieron', 'n_faltaron', 'ajmcm_tipo_c',
                'lis_listas_stic_sessionsstic_sessions_ida',
                'lis_listas_ajmcm_gruposajmcm_grupos_ida',
                // QUIÉN la pasó. Es una columna más en la misma consulta, así que
                // no cuesta nada, y es lo único que hace falta para la fila de
                // «listas pasadas» de la ficha del monitor. Nombre verificado
                // contra el CRM (`get_module_fields` de LIS_listas) y comprobado
                // que viene poblado con un id, no vacío.
                'lis_listas_contactscontacts_ida',
            ),
            array(
                'sesion' => array(
                    'relationshipName' => 'lis_listas_stic_sessions',
                    'fields' => array('id', 'name'),
                ),
                'grupo' => array(
                    'relationshipName' => 'lis_listas_ajmcm_grupos',
                    'fields' => array('id', 'name'),
                ),
            )
        );
    }

    $tipos = sticpa_pl_lista_tipos();
    $out = $vacio;
    if (is_array($rows)) {
        foreach ($rows as $row) {
            $v = isset($row->name_value_list) ? $row->name_value_list : null;
            if (!$v || empty($v->id->value)) {
                continue;
            }
            $sid = sticpa_pl_nvl_first($v, array('sesion_id', 'lis_listas_stic_sessionsstic_sessions_ida'));
            // Sin sesión no se puede colocar ninguna de las dos.
            if ($sid === '') {
                continue;
            }
            $datos = array(
                'id' => (string) $v->id->value,
                'estado' => isset($v->estado->value) ? (string) $v->estado->value : '',
                'pasada_el' => isset($v->pasada_el->value) ? (string) $v->pasada_el->value : '',
                'n_asistieron' => isset($v->n_asistieron->value) ? (int) $v->n_asistieron->value : 0,
                'n_faltaron' => isset($v->n_faltaron->value) ? (int) $v->n_faltaron->value : 0,
                'monitor_id' => sticpa_pl_nvl_first($v, array(
                    'monitor_id',
                    'lis_listas_contactscontacts_ida',
                )),
            );

            // Vacío = participantes: es el valor por defecto del CRM y lo que
            // son todas las listas de antes de que existiera el campo.
            $tipo = isset($v->ajmcm_tipo_c->value) ? (string) $v->ajmcm_tipo_c->value : '';
            if ($tipo === $tipos['monitores']) {
                $out['monitores'][$sid] = $datos;
                continue;
            }

            $gid = sticpa_pl_nvl_first($v, array('grupo_id', 'lis_listas_ajmcm_gruposajmcm_grupos_ida'));
            // Una lista de participantes sin grupo no se puede colocar, y
            // colocarla mal es peor que no tenerla: diría que un grupo pasó una
            // lista que no es.
            if ($gid === '') {
                continue;
            }
            // DOS LISTAS PARA LA MISMA SESIÓN Y GRUPO: pasa, y hay que
            // elegir SIEMPRE LA MISMA. Antes ganaba la última que devolviera
            // el CRM, que no tiene por qué ser la misma dos veces seguidas: el
            // guardado actualizaba una y la relectura leía la otra, y salía el
            // «el CRM ha aceptado el guardado pero al releerlo no está; la
            // lista está en omitida y debería estar en pasada» con las marcas
            // bien guardadas. Gana la pasada sobre la omitida y, entre dos
            // iguales, la más reciente.
            if (isset($out['participantes'][$sid][$gid])
                && !sticpa_pl_lista_gana($datos, $out['participantes'][$sid][$gid])) {
                $out['duplicadas'][$sid][$gid] = true;
                continue;
            }
            if (isset($out['participantes'][$sid][$gid])) {
                $out['duplicadas'][$sid][$gid] = true;
            }
            $out['participantes'][$sid][$gid] = $datos;
        }
    }

    // El índice se cachea entero. Ojo con `sticpa_pl_cache_put`: este array
    // NUNCA está vacío (lleva sus dos claves), así que conserva el TTL de
    // estado completo, que es lo que queremos.
    sticpa_pl_cache_put($cacheKey, $out, $ttl);
    return $out;
}

function sticpa_pl_lista($objSCP, $sessionId, $groupId)
{
    $sessionId = (string) $sessionId;
    $groupId = (string) $groupId;
    if ($sessionId === '' || $groupId === '') {
        return null;
    }

    // Del cargador comun: cero llamadas propias. Antes era una por sesion y
    // grupo, y la pantalla de marcado la pedia en cada carga.
    $all = sticpa_pl_all_listas($objSCP);
    if (!isset($all[$sessionId][$groupId])) {
        return null;
    }
    $lista = $all[$sessionId][$groupId];
    $idx = sticpa_pl_listas_index($objSCP);
    $lista['duplicada'] = !empty($idx['duplicadas'][$sessionId][$groupId]);
    return $lista;
}

/** Primer id que aparece en el bloque de enlaces de un registro. */
function sticpa_pl_link_id($row)
{
    $links = isset($row->link_list) ? $row->link_list : array();
    foreach ((array) $links as $link) {
        if (!isset($link->records) || !is_array($link->records)) {
            continue;
        }
        foreach ($link->records as $record) {
            if (!empty($record->link_value->id->value)) {
                return (string) $record->link_value->id->value;
            }
        }
    }
    return '';
}

// ---------------------------------------------------------------------------
// Escritura
// ---------------------------------------------------------------------------

/**
 * El motivo del último fallo del CRM, si el transporte lo ha guardado.
 *
 * Tolerante a que no exista la propiedad: los dobles de test y cualquier otro
 * cliente siguen valiendo.
 */
function sticpa_pl_crm_error($objSCP)
{
    if (is_object($objSCP) && isset($objSCP->lastError) && (string) $objSCP->lastError !== '') {
        return (string) $objSCP->lastError;
    }
    return '';
}

/** Cuántas entradas del registro de guardados se conservan. */
function sticpa_pl_save_log_max()
{
    return (int) apply_filters('sticpa_pl_save_log_max', 20);
}

/**
 * Apunta un intento de guardado en `wp_options`, salga bien o mal.
 *
 * POR QUÉ EXISTE: el 27/08/2026 el usuario pasó lista y en el CRM no apareció
 * NADA — ni un registro tocado. Sin rastro por nuestro lado no había forma de
 * saber si el POST llegó, si las marcas venían vacías o si el CRM las rechazó,
 * y cada intento de diagnóstico costaba una sesión entera de pruebas a mano.
 * Ahora cada intento deja una línea, incluidos los que NO escriben (nonce
 * caducado, sin marcas), que son justo los que se confundían con «no llegó».
 */
function sticpa_pl_log_save($entry)
{
    if (!function_exists('update_option')) {
        return;
    }
    $entry = array_merge(array(
        'ts' => date('Y-m-d H:i:s', sticpa_pl_now()),
        'pantalla' => '',
        'motivo' => '',
        'grupo' => '',
        'sesion' => '',
        'marcas_post' => 0,
        'marcas_usadas' => 0,
        'saved' => 0,
        'failed' => 0,
        'lista_id' => '',
        'errores' => array(),
        'llamadas' => class_exists('SugarRestApiCall') ? (int) SugarRestApiCall::$callCount : 0,
        // CUÁNTO HA TARDADO, y en qué (27/09/2026). «Tarda 20 s» desde la app
        // no se podía mirar: el panel de `pl_diag` solo enseña la petición en
        // la que se abre. Esto queda en el diario y se lee luego desde un
        // navegador: el tiempo de la petición hasta aquí, lo que ha sumado el
        // CRM y las llamadas más lentas.
        'ms' => isset($_SERVER['REQUEST_TIME_FLOAT'])
            ? (int) round((microtime(true) - (float) $_SERVER['REQUEST_TIME_FLOAT']) * 1000) : 0,
        'crm_ms' => class_exists('SugarRestApiCall') ? (int) round((float) SugarRestApiCall::$callMs) : 0,
        'lentas' => sticpa_pl_llamadas_lentas(5),
    ), (array) $entry);

    // Los motivos se recortan: esto es un diario de diagnóstico, no un almacén.
    $entry['errores'] = array_slice((array) $entry['errores'], 0, 10);

    $log = get_option('sticpa_pl_save_log', array());
    if (!is_array($log)) {
        $log = array();
    }
    $log[] = $entry;
    $max = sticpa_pl_save_log_max();
    if (count($log) > $max) {
        $log = array_slice($log, -$max);
    }
    update_option('sticpa_pl_save_log', $log, false);
}

/** Las `$n` llamadas al CRM más lentas de esta petición, en texto corto. */
function sticpa_pl_llamadas_lentas($n = 5)
{
    if (!class_exists('SugarRestApiCall')) {
        return array();
    }
    $log = (array) SugarRestApiCall::$callLog;
    usort($log, function ($a, $b) {
        return ($b['ms'] <=> $a['ms']);
    });
    $out = array();
    foreach (array_slice($log, 0, (int) $n) as $c) {
        $out[] = $c['method'] . ($c['module'] !== '' ? ':' . $c['module'] : '') . ' ' . (int) round($c['ms']) . ' ms';
    }
    return $out;
}

/** El registro de intentos de guardado, del más reciente al más viejo. */
function sticpa_pl_save_log()
{
    $log = function_exists('get_option') ? get_option('sticpa_pl_save_log', array()) : array();
    if (!is_array($log)) {
        return array();
    }
    return array_reverse($log);
}

/**
 * Comprueba, LEYENDO EL CRM, que lo que se dijo que se guardó está guardado.
 *
 * Es el criterio de cierre del bug convertido en código: una lista con su
 * estado, y el estado de cada persona marcada en la asistencia de ESA sesión.
 * No cuesta ninguna llamada extra: la pantalla ya vuelve a leer las dos cosas
 * después de guardar (y la caché de estado se acaba de invalidar).
 *
 * Devuelve la lista de problemas encontrados; vacía es que de verdad se guardó.
 */
function sticpa_pl_check_saved($marks, $lista, $attendances, $omitida = false, $checkLista = true)
{
    $problemas = array();

    if (!$checkLista) {
        $lista = null;   // la lista de monitores no se escribe todavía (ver docs)
    } elseif (!is_array($lista) || empty($lista['id'])) {
        $problemas[] = __('la lista no aparece en el CRM al volver a leerla', 'sticpa');
    } elseif (is_array($lista)) {
        $estados = sticpa_pl_lista_estados();
        $esperado = $omitida ? $estados['omitida'] : $estados['pasada'];
        if ((string) $lista['estado'] !== (string) $esperado) {
            $problemas[] = sprintf(
                /* translators: 1: estado leído, 2: estado esperado */
                __('la lista está en «%1$s» y debería estar en «%2$s»', 'sticpa'),
                (string) $lista['estado'],
                (string) $esperado
            );
        }
        // DOS LISTAS PARA EL MISMO SÁBADO. No es un fallo del guardado —las
        // marcas están— pero explica por qué los números pueden no cuadrar, y
        // se arregla en el CRM, no aquí.
        if (!empty($lista['duplicada'])) {
            $problemas[] = __('hay más de una lista para este grupo en este sábado: coordinación tiene que borrar la que sobra', 'sticpa');
        }
    }

    if ($omitida) {
        return $problemas;   // sin registro: no hay asistencias que comprobar
    }

    $sinEscribir = 0;
    foreach ((array) $marks as $contactId => $key) {
        if ((string) $key === '' || !sticpa_pl_is_state($key)) {
            continue;
        }
        $leido = isset($attendances[$contactId]['status']) ? (string) $attendances[$contactId]['status'] : '';
        if ($leido !== (string) $key) {
            $sinEscribir++;
        }
    }
    if ($sinEscribir > 0) {
        $problemas[] = sprintf(
            /* translators: %d: número de marcas que no se han guardado */
            _n('%d marca no ha quedado guardada', '%d marcas no han quedado guardadas', $sinEscribir, 'sticpa'),
            $sinEscribir
        );
    }

    return $problemas;
}

/**
 * Ata una lista RECIÉN CREADA a su sesión, a su grupo (si lo lleva) y a quien
 * la pasó, en UNA tanda.
 *
 * Eran tres viajes en fila después de crearla —tres o cuatro décimas cada uno
 * con la rueda girando— y son independientes entre sí. El de quien la pasó es
 * informativo: si falla se anota, pero no invalida el guardado.
 *
 * @return array('failed' => int, 'errors' => array)
 */
function sticpa_pl_lista_enlazar($objSCP, $listaId, $sessionId, $groupId = '')
{
    $enlaces = sticpa_pl_lista_enlaces_de($sessionId, $groupId);

    $res = array('failed' => 0, 'errors' => array());
    $enlazar = sticpa_pl_lista_enlaces_fn($objSCP, $listaId, $enlaces, $res);
    sticpa_pl_prime($objSCP, $enlazar);
    $enlazar();
    return $res;
}

/**
 * Los enlaces de una lista como cierre, sin tanda propia: para meterlos en la
 * tanda de otro (el guardado de monitores los manda con su lectura de
 * comprobación). Apunta en `$res` los fallos, solo fuera de la recolecta.
 */
function sticpa_pl_lista_enlaces_fn($objSCP, $listaId, $enlaces, &$res)
{
    return function () use ($objSCP, $listaId, $enlaces, &$res) {
        foreach ($enlaces as $e) {
            $ok = $objSCP->set_relationship('LIS_listas', $listaId, $e[0], array($e[1]));
            if (sticpa_pl_collecting() || $ok !== false) {
                continue;
            }
            if ($e[3]) {
                $res['failed']++;
            }
            $res['errors'][] = array(
                'paso' => $e[2],
                'id' => $listaId,
                'error' => sticpa_pl_crm_error($objSCP),
            );
        }
    };
}

/** Qué enlaces lleva una lista: la sesión, el grupo si lo hay, y quién la pasó. */
function sticpa_pl_lista_enlaces_de($sessionId, $groupId = '')
{
    $enlaces = array(
        array('lis_listas_stic_sessions', (string) $sessionId, 'lista_enlazar_sesion', true),
    );
    if ((string) $groupId !== '') {
        $enlaces[] = array('lis_listas_ajmcm_grupos', (string) $groupId, 'lista_enlazar_grupo', true);
    }
    $who = isset($_SESSION['scp_user_id']) ? (string) $_SESSION['scp_user_id'] : '';
    if ($who !== '') {
        $enlaces[] = array('lis_listas_contacts', $who, 'lista_enlazar_monitor', false);
    }
    return $enlaces;
}

/**
 * Guarda la lista de un grupo en una sesión, DE GOLPE.
 *
 * $marks: array contactId => clave de estado ('' = sin marcar, no se escribe).
 *
 * Se guarda todo junto y no marca por marca a propósito: es lo que permite que
 * la pantalla funcione sin cobertura (se marca, se guarda al recuperar red) y
 * lo que evita dejar media lista escrita si algo falla a mitad.
 *
 * Devuelve array('saved','failed','lista_id','counts').
 */
function sticpa_pl_save($objSCP, $sessionId, $groupId, $marks, $omitida = false, &$regMap = array(), $notes = array(), $eventId = '', $sessionStart = 0)
{
    $sessionId = (string) $sessionId;
    $groupId = (string) $groupId;
    $result = array(
        'saved' => 0, 'failed' => 0, 'lista_id' => '',
        'counts' => array('yes' => 0, 'no' => 0),
        // Cada fallo, con el paso en el que ocurrió y lo que dijo el CRM. Un
        // `failed` a secas no se puede diagnosticar.
        'errors' => array(),
    );
    if ($sessionId === '' || $groupId === '') {
        return $result;
    }

    $states = sticpa_pl_states();
    $estados = sticpa_pl_lista_estados();

    if (!$omitida) {
        $existing = sticpa_pl_session_attendances($objSCP, $sessionId, $regMap);

        foreach ((array) $marks as $contactId => $key) {
            $key = (string) $key;
            if ($key === '' || !sticpa_pl_is_state($key)) {
                continue;   // sin marcar no se escribe: un hueco no es una falta
            }
            if ($states[$key]['counts']) {
                $result['counts']['yes']++;
            } else {
                $result['counts']['no']++;
            }
        }

        // TODO EN TANDAS: las actualizaciones, las inscripciones que falten y
        // las asistencias nuevas. Doce chavales eran doce escrituras en fila
        // con el monitor mirando la rueda.
        //
        // El motivo solo se escribe si CAMBIA: mandarlo igual en cada guardado
        // ensucia el registro de auditoría del CRM con cambios que no son
        // cambios. Una cadena vacía sí se escribe cuando antes había algo,
        // porque borrar el motivo es una acción deliberada.
        $escritas = sticpa_pl_write_attendances(
            $objSCP,
            $sessionId,
            $marks,
            $existing,
            $regMap,
            $eventId,
            $sessionStart,
            (array) $notes
        );
        foreach ($escritas as $res) {
            if ($res['ok']) {
                $result['saved']++;
            } else {
                $result['failed']++;
                $result['errors'][] = $res['error'];
            }
        }
    }

    // La lista: se crea o se actualiza, nunca se duplica.
    $lista = sticpa_pl_lista($objSCP, $sessionId, $groupId);
    $tipos = sticpa_pl_lista_tipos();
    $payload = array(
        'estado' => $omitida ? $estados['omitida'] : $estados['pasada'],
        // REQUERIDO en el CRM (verificado con get_module_fields el 27/08/2026).
        // Se enviaba vacío y salía bien solo porque el CRM tiene 'participantes'
        // como valor por defecto: apoyarse en eso es apoyarse en nada.
        'ajmcm_tipo_c' => $tipos['participantes'],
        'pasada_el' => date('Y-m-d H:i:s', sticpa_pl_now()),
        'n_asistieron' => $result['counts']['yes'],
        'n_faltaron' => $result['counts']['no'],
        'assigned_user_id' => sticpa_pl_delegation($objSCP),
    );
    if ($lista !== null) {
        $payload['id'] = $lista['id'];
        $listaId = $objSCP->set_entry('LIS_listas', $payload);
        // ANTES ESTE FALLO NO CONTABA: la pantalla decía «Lista guardada» aunque
        // la lista no se hubiera escrito.
        if (!$listaId) {
            // UN REINTENTO, y solo del estado. El caso real: el CRM contesta
            // que sí, `date_modified` cambia y `estado` se queda como estaba.
            // Un segundo intento con lo mínimo —el id y el estado— sale gratis
            // comparado con un monitor que no se fía de la pantalla.
            $listaId = $objSCP->set_entry('LIS_listas', array(
                'id' => $lista['id'],
                'estado' => $payload['estado'],
            ));
        }
        if (!$listaId) {
            $result['failed']++;
            $result['errors'][] = array(
                'paso' => 'lista_actualizar',
                'id' => $lista['id'],
                'error' => sticpa_pl_crm_error($objSCP),
            );
        }
        $result['lista_id'] = $listaId ? $listaId : $lista['id'];
    } else {
        $listaId = $objSCP->set_entry('LIS_listas', $payload);
        if ($listaId) {
            $enlaces = sticpa_pl_lista_enlazar($objSCP, $listaId, $sessionId, $groupId);
            $result['failed'] += $enlaces['failed'];
            $result['errors'] = array_merge($result['errors'], $enlaces['errors']);
        } else {
            $result['failed']++;
            $result['errors'][] = array(
                'paso' => 'lista_crear',
                'id' => '',
                'error' => sticpa_pl_crm_error($objSCP),
            );
        }
        $result['lista_id'] = $listaId ? $listaId : '';
    }

    sticpa_pl_flush($objSCP, 'state');
    return $result;
}

// ---------------------------------------------------------------------------
// Eventos por etapa
// ---------------------------------------------------------------------------

/**
 * Prefijos con los que se reconoce la etapa en el nombre del evento.
 *
 * ⚠️ PUNTO FLOJO CONOCIDO. El evento no tiene campo de etapa, así que la etapa
 * se saca del nombre ("COM | Sesiones semanales 2025-2026"). Funciona porque la
 * convención de nombres está fijada (ver el roadmap), pero un evento mal
 * nombrado desaparece de Pasar Lista sin decir por qué.
 *
 * YA NO ES EL CAMINO PRINCIPAL: la etapa se lee del campo del evento (ver
 * `sticpa_pl_event_etapa_field()`). Esto queda como red de seguridad para los
 * eventos a los que nadie haya rellenado el campo todavía, y sigue siendo
 * filtrable para una delegación con otra convención de nombres.
 */
function sticpa_pl_etapa_prefixes()
{
    return apply_filters('sticpa_pl_etapa_prefixes', array(
        'MIC' => array('mic'),
        'COM' => array('com'),
        'LC' => array('lc'),
    ));
}

/**
 * El campo de `stic_Events` que dice a qué etapas sirve el evento.
 *
 * Es de SELECCIÓN MÚLTIPLE: un mismo evento puede ser de MIC y de COM a la vez,
 * y entonces aparece en las dos etapas. Es lo normal en una delegación pequeña,
 * donde los sábados son los mismos para todos.
 */
function sticpa_pl_event_etapa_field()
{
    return apply_filters('sticpa_pl_event_etapa_field', 'ajmcm_etapa_c');
}

/**
 * Las etapas de un campo de selección múltiple, normalizadas a MIC/COM/LC.
 *
 * SuiteCRM guarda los multiselect como `^MIC^,^COM^`. La API los devuelve así
 * tal cual unas veces y como array otras, según el módulo, así que se aceptan
 * las dos formas y también la lista separada por comas a secas.
 *
 * Las claves se comparan contra el mismo mapa que los prefijos del nombre, de
 * modo que da igual si en el desplegable están como `MIC` o como `mic`.
 */
/**
 * TODOS los eventos de la delegación, en UNA consulta y una caché.
 *
 * Existe porque encima cuelgan DOS cargadores —los eventos por etapa y el de
 * reuniones de programación— que preguntaban lo mismo por separado: dos viajes
 * al CRM en cada pantalla de coordinación para leer la misma tabla. El memo de
 * la tanda paralela no los salvaba, porque se consume de un solo uso: dos
 * cargadores con la misma firma se reparten una respuesta y el segundo llama
 * igual. La forma de no pagar dos veces es no preguntar dos veces.
 */
function sticpa_pl_events_raw($objSCP)
{
    $deleg = sticpa_pl_delegation($objSCP);
    if (!$deleg) {
        return array();
    }
    $cacheKey = sticpa_pl_cache_key('evraw', $objSCP);
    $ttl = sticpa_pl_ttl_structure();
    if ($ttl > 0) {
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
    }

    $etapaField = sticpa_pl_event_etapa_field();
    // Por el middleware (paso 1a) si la etapa es el campo de siempre.
    $rows = ($etapaField === 'ajmcm_etapa_c') ? sticpa_pl_mw($objSCP, 'events') : null;
    if ($rows === null) {
        $rows = $objSCP->getRecordsModule(
            'stic_Events',
            "stic_events.assigned_user_id = '" . sticpa_pl_safe_id($deleg) . "'",
            array('id', 'name', 'start_date', 'end_date', $etapaField)
        );
    }

    $out = array();
    if (is_array($rows)) {
        foreach ($rows as $row) {
            $v = isset($row->name_value_list) ? $row->name_value_list : null;
            if (!$v || empty($v->id->value)) {
                continue;
            }
            $out[] = array(
                'id' => (string) $v->id->value,
                'name' => isset($v->name->value) ? (string) $v->name->value : '',
                'start_date' => isset($v->start_date->value) ? (string) $v->start_date->value : '',
                'end_date' => isset($v->end_date->value) ? (string) $v->end_date->value : '',
                'etapa_raw' => isset($v->$etapaField->value) ? (string) $v->$etapaField->value : '',
            );
        }
    }

    sticpa_pl_cache_put($cacheKey, $out, $ttl);
    return $out;
}

function sticpa_pl_etapas_from_multi($raw)
{
    if (is_object($raw)) {
        $raw = (array) $raw;
    }
    $parts = is_array($raw)
        ? $raw
        : explode(',', str_replace('^', '', (string) $raw));

    $map = array();
    foreach (sticpa_pl_etapa_prefixes() as $etapa => $needles) {
        $map[strtolower($etapa)] = $etapa;
        foreach ((array) $needles as $needle) {
            if ($needle !== '') {
                $map[strtolower($needle)] = $etapa;
            }
        }
    }

    $out = array();
    foreach ($parts as $part) {
        $key = strtolower(trim(str_replace('^', '', (string) $part)));
        if ($key === '' || !isset($map[$key])) {
            continue;
        }
        // Sin duplicados y en el orden en que vienen: si alguien marca MIC y COM
        // dos veces, la pantalla no tiene por qué enterarse.
        if (!in_array($map[$key], $out, true)) {
            $out[] = $map[$key];
        }
    }
    return $out;
}

/**
 * Los eventos de sesiones semanales de la delegación en el curso actual,
 * indexados por etapa: array('COM' => array('id','name'), …).
 *
 * Se filtra por `assigned_user_id` (la delegación) y por el curso en el nombre.
 * Una llamada, cacheada como estructura.
 */
function sticpa_pl_etapa_events($objSCP)
{
    $cacheKey = sticpa_pl_cache_key('events', $objSCP);
    $ttl = sticpa_pl_ttl_structure();
    if ($ttl > 0) {
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
    }

    $deleg = sticpa_pl_delegation($objSCP);
    if (!$deleg) {
        return array();
    }
    $course = sticpa_pl_course_for();
    $etapaField = sticpa_pl_event_etapa_field();

    $rows = sticpa_pl_events_raw($objSCP);

    $out = array();
    if (is_array($rows)) {
        foreach ($rows as $ev) {
            $v = (object) array_map(function ($x) {
                return (object) array('value' => $x);
            }, $ev);
            $v->$etapaField = (object) array('value' => $ev['etapa_raw']);
            $id = $ev['id'];
            $name = $ev['name'];
            if (!$id || $name === '') {
                continue;
            }
            if (strpos($name, $course['label']) === false) {
                continue;   // otro curso
            }

            // El campo manda. El nombre solo se mira si el campo está vacío,
            // que es lo que pasa con los eventos creados antes de que existiera.
            $etapas = isset($v->$etapaField->value)
                ? sticpa_pl_etapas_from_multi($v->$etapaField->value)
                : array();
            if (empty($etapas)) {
                $fromName = sticpa_pl_etapa_from_name($name);
                if ($fromName === '') {
                    continue;
                }
                $etapas = array($fromName);
            }

            foreach ($etapas as $etapa) {
                // Si hubiera dos del mismo curso y etapa, gana el primero: es un
                // problema de datos, no de la pantalla.
                if (!isset($out[$etapa])) {
                    $out[$etapa] = array('id' => $id, 'name' => $name);
                }
            }
        }
    }

    sticpa_pl_cache_put($cacheKey, $out, $ttl);
    return $out;
}

/** La etapa que anuncia el nombre de un evento, o '' si no la anuncia. */
function sticpa_pl_etapa_from_name($name)
{
    // Solo se mira lo que hay ANTES del "|": "COM | Sesiones…" es COM, pero
    // "Convivencia de familias del COM" no debe colarse como evento de etapa.
    $head = $name;
    $bar = strpos($name, '|');
    if ($bar !== false) {
        $head = substr($name, 0, $bar);
    } elseif (strpos($name, '-') !== false) {
        $head = substr($name, 0, strpos($name, '-'));
    }
    $head = function_exists('mb_strtolower') ? mb_strtolower(trim($head), 'UTF-8') : strtolower(trim($head));

    foreach (sticpa_pl_etapa_prefixes() as $etapa => $needles) {
        foreach ((array) $needles as $needle) {
            if ($needle !== '' && $head === strtolower($needle)) {
                return $etapa;
            }
        }
    }
    return '';
}

/**
 * La etapa de un grupo, a partir de su `level`.
 *
 * `level` es un enum del CRM cuyas opciones la API no expone, así que se
 * compara por subcadena: un level "com" o "COM-LC" cae en COM igual.
 */
function sticpa_pl_group_etapa($level)
{
    $v = function_exists('mb_strtolower') ? mb_strtolower((string) $level, 'UTF-8') : strtolower((string) $level);
    if (trim($v) === '') {
        return '';
    }
    foreach (sticpa_pl_etapa_prefixes() as $etapa => $needles) {
        foreach ((array) $needles as $needle) {
            if ($needle !== '' && strpos($v, strtolower($needle)) !== false) {
                return $etapa;
            }
        }
    }
    return '';
}

/**
 * ¿Esta persona es de MI delegación?
 *
 * La usa el endpoint de fotos, que es el único sitio del área privada donde un
 * id de persona llega desde el request y se convierte en un dato de esa
 * persona. La respuesta sale del mapa de relaciones, que ya está cacheado: la
 * comprobación no cuesta ninguna llamada al CRM.
 *
 * Se miran TODAS las relaciones, también las terminadas: quien fue del grupo el
 * curso pasado sigue saliendo en el histórico de una ficha, y su foto ahí no es
 * una fuga — es la misma pantalla que ya se puede abrir entera.
 */
function sticpa_pl_persona_de_mi_delegacion($objSCP, $contactId)
{
    $contactId = sticpa_pl_safe_id($contactId);
    if ($contactId === '') {
        return false;
    }
    foreach (sticpa_pl_all_relationships_raw($objSCP) as $rel) {
        if (isset($rel['person']['id']) && (string) $rel['person']['id'] === $contactId) {
            return true;
        }
    }
    return false;
}

/**
 * Los grupos en los que el usuario conectado es MONITOR.
 *
 * Es lo que permite el atajo de la home y el "Tu grupo" del árbol. No limita
 * nada: un monitor puede pasar lista de cualquier grupo de su delegación,
 * porque a veces uno no está y le cubre otro.
 */
function sticpa_pl_my_groups($objSCP)
{
    $userId = isset($_SESSION['scp_user_id']) ? (string) $_SESSION['scp_user_id'] : '';
    if ($userId === '') {
        return array();
    }

    $cacheKey = sticpa_pl_cache_key('mygroups', $objSCP, $userId);
    $ttl = sticpa_pl_ttl_structure();
    if ($ttl > 0) {
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
    }

    // Camino normal: del mapa comun. Devuelve TODOS sus grupos, no el primero:
    // se puede ser monitor de varios.
    $ids = array();
    foreach (sticpa_pl_all_relationships($objSCP) as $rel) {
        if ($rel['role'] !== 'monitor' || $rel['person']['id'] !== $userId) {
            continue;
        }
        if ($rel['group_id'] !== '') {
            $ids[$rel['group_id']] = true;
        }
    }

    // RESPALDO, por lo mismo que en las personas de un grupo: si los enlaces no
    // vienen, el mapa no sabe de quien es cada relacion. Se pregunta por MIS
    // relaciones —esa llamada si funciona, es la que ya usa el alcance de
    // coordinacion— y luego el grupo de cada una. Son una o dos relaciones de
    // monitor por persona, asi que el coste es de una o dos llamadas.
    //
    // Sin esto la portada dice "no tienes ningun grupo asignado como monitor/a"
    // a un monitor con su relacion vigente, y el atajo del sabado desaparece.
    if (empty($ids) && !sticpa_pl_collecting()) {
        $ids = sticpa_pl_my_groups_direct($objSCP, $userId);
    }

    $ids = array_keys($ids);
    sticpa_pl_cache_put($cacheKey, $ids, $ttl);
    return $ids;
}

/**
 * Mis grupos preguntando por MIS relaciones, y el grupo de cada una.
 *
 * Devuelve un mapa id => true, para que quien llame lo trate igual que el
 * camino normal.
 */
function sticpa_pl_my_groups_direct($objSCP, $userId)
{
    $ids = array();

    // LA MISMA PREGUNTA QUE EL ALCANCE DE COORDINACIÓN, así que la misma
    // consulta: «mis relaciones». Antes cada uno tenía la suya, con los mismos
    // campos menos uno, y la portada preguntaba dos veces lo mismo. Es la
    // lección de las dos parejas de consultas del 28/08, que se dejó a medias:
    // `sticpa_pl_mis_rels()` está cacheada, así que aquí no cuesta nada.
    $rels = sticpa_pl_mis_rels($objSCP, sticpa_pl_safe_id($userId));
    if (!is_array($rels)) {
        return $ids;
    }

    $now = sticpa_pl_now();
    $asked = 0;
    $maxAsk = (int) apply_filters('sticpa_pl_max_my_groups_lookups', 6);

    foreach ($rels as $rel) {
        $v = isset($rel->name_value_list) ? $rel->name_value_list : null;
        if (!$v || empty($v->id->value)) {
            continue;
        }
        if (sticpa_pl_rel_role(isset($v->relationship_type->value) ? $v->relationship_type->value : '') !== 'monitor') {
            continue;
        }
        $endRaw = isset($v->end_date->value) ? trim((string) $v->end_date->value) : '';
        if ($endRaw !== '') {
            $endTs = strtotime($endRaw . ' 23:59:59');
            if ($endTs && $endTs < $now) {
                continue;
            }
        }

        // Primero el campo plano, luego el enlace anidado si vino, y solo
        // como último recurso una llamada por relación.
        $gid = sticpa_pl_nvl_first($v, array('ajmcm_grupos_stic_contacts_relationshipsajmcm_grupos_ida'));
        if ($gid === '') {
            $gid = sticpa_pl_link_id($rel);
        }
        if ($gid === '' && $asked < $maxAsk && empty($rel->mw)) {
            $asked++;
            $gid = sticpa_pl_group_of_relationship($objSCP, (string) $v->id->value);
        }
        if ($gid !== '') {
            $ids[$gid] = true;
        }
    }

    return $ids;
}

/** El id del grupo al que apunta una relación, o '' si no apunta a ninguno. */
function sticpa_pl_group_of_relationship($objSCP, $relId)
{
    $rows = $objSCP->getRelatedElementsForLoggedUser(array(
        'module_name' => 'stic_Contacts_Relationships',
        'module_id' => sticpa_pl_safe_id($relId),
        'link_field_name' => 'ajmcm_grupos_stic_contacts_relationships',
        'related_fields' => array('id', 'name'),
        'related_module_link_name_to_fields_array' => array(),
        'deleted' => 0, 'order_by' => '', 'offset' => 0, 'limit' => 0,
    ));
    if (!is_array($rows)) {
        return '';
    }
    foreach ($rows as $row) {
        $g = isset($row->name_value_list) ? $row->name_value_list : null;
        if ($g && !empty($g->id->value)) {
            return (string) $g->id->value;
        }
    }
    return '';
}

// ---------------------------------------------------------------------------
// Ficha del participante (fase 2)
// ---------------------------------------------------------------------------

/**
 * Campos de la ficha que se piden al CRM.
 *
 * Todos salen de docs/comunica/CAMPOS.md, que es la fuente de la verdad. Se
 * piden EXPLÍCITAMENTE: sin lista de campos, la API devuelve el módulo entero
 * (unos 200 campos por contacto) y la pantalla se vuelve lenta y cara.
 */
/**
 * El nombre corto de la ficha: el de pila, y el completo si no lo hay.
 *
 * En la fila de su propio teléfono el artboard pone «Solete», no el nombre
 * entero: el apellido ya está tres centímetros más arriba, en el título.
 */
function sticpa_pl_nombre_corto_ficha($ficha)
{
    $first = isset($ficha['first_name']) ? trim((string) $ficha['first_name']) : '';
    if ($first !== '') {
        return $first;
    }
    return isset($ficha['name']) ? trim((string) $ficha['name']) : '';
}

function sticpa_pl_ficha_fields()
{
    return array(
        'id', 'first_name', 'last_name', 'name',
        'birthdate', 'stic_age_c',
        'phone_mobile', 'phone_other', 'email1',
        'ajmcm_etapa_c', 'ajmcm_nivel_com_c', 'ajmcm_panuelo_c', 'ajmcm_tallas_c',
        // Permisos
        'ajmcm_soloacasa_c', 'ajmcm_menorwhatsapp_c', 'ajmcm_cesionimagenes_interne_c', 'ajmcm_datossalud_c',
        // Salud: los cinco campos que en pantalla van en UNA tarjeta
        'ajmcm_descripcion_allergies__c', 'ajmcm_descripcion_intoler_c',
        'ajmcm_descripcion_tratam_c', 'ajmcm_descripcion_enfermed_c',
        'ajmcm_descripcion_otros_c',
        // Datos personales y el resto de autorizaciones (16/10/2026), para los
        // pliegues del final de la ficha. Misma llamada: lo caro es el viaje,
        // no la columna. Los nombres, de CAMPOS.md; los de identidad y
        // dirección son los mismos que ya lee la ficha del monitor.
        'stic_identification_type_c', 'stic_identification_number_c',
        'primary_address_street', 'primary_address_postalcode', 'primary_address_city',
        'ajmcm_centro_educativo_c', 'ajmcm_numero_persona_c',
        'ajmcm_actividadesout_c', 'ajmcm_aut_participar_c', 'ajmcm_acepta_lopd_c',
    );
}

/** Los valores del pañuelo, tal como están en CAMPOS.md, con su color. */
function sticpa_pl_panuelos()
{
    return array(
        'no' => array('label' => __('No', 'sticpa'), 'color' => '#9ca3af'),
        'rojo' => array('label' => __('Rojo', 'sticpa'), 'color' => '#dc2626'),
        'verde' => array('label' => __('Verde', 'sticpa'), 'color' => '#2f9e44'),
        'azul' => array('label' => __('Azul', 'sticpa'), 'color' => '#1c6fb3'),
        'amarillo' => array('label' => __('Amarillo', 'sticpa'), 'color' => '#f59e0b'),
        'cruz' => array('label' => __('Cruz', 'sticpa'), 'color' => '#6c4b9e'),
        'na' => array('label' => __('Desconocido', 'sticpa'), 'color' => '#d1d5db'),
    );
}

/**
 * La ficha de un participante, en una llamada y solo con lo que se usa.
 *
 * CACHEADA (16/10/2026): los datos de un chaval —su familia, su salud, sus
 * permisos— cambian a ritmo de curso, y la ficha los pedía en cada visita.
 * Va en la familia 'struct' (la tira el botón de refrescar), la clave lleva la
 * delegación, la generación y a quien mira (cada uno ve lo que su delegación le
 * deja: inc/stic-privacidad.php), y el pañuelo —la única escritura de
 * la ficha— borra la suya al guardar. Lo que NO se cachea es lo que cambia un
 * sábado: asistencia y avisos van por su lado.
 *
 * La caché vive en el SERVIDOR (transients), no en el móvil: la regla de no
 * dejar datos de salud en el dispositivo sigue igual.
 */
function sticpa_pl_ficha($objSCP, $contactId)
{
    $contactId = sticpa_pl_safe_id($contactId);
    if ($contactId === '') {
        return null;
    }
    $cacheKey = sticpa_pl_clave_de_quien_mira('ficha', $objSCP, $contactId);
    $cached = get_transient($cacheKey);
    if (is_array($cached) && isset($cached['id'])) {
        return $cached;
    }
    // Por el middleware (paso 1c), por su ruta de lo sensible: lleva salud y DNI.
    $rows = sticpa_pl_mw($objSCP, 'ficha', array('contacto' => $contactId));
    if (is_array($rows)) {
        if (empty($rows)) {
            return null;   // en la recolecta, o la persona no existe
        }
        $v = $rows[0]->name_value_list;
    } else {
        $detail = $objSCP->getRecordDetail($contactId, 'Contacts', sticpa_pl_ficha_fields());
        if (empty($detail->entry_list[0]->name_value_list)) {
            return null;
        }
        $v = $detail->entry_list[0]->name_value_list;
    }

    $out = array();
    foreach (sticpa_pl_ficha_fields() as $f) {
        $out[$f] = isset($v->$f->value) ? (string) $v->$f->value : '';
    }
    // Qué le oculta la delegación a quien mira, y si algo se abre solo por hoy (inc/stic-privacidad.php).
    foreach (array('_oculto', '_temporal') as $f) {
        $out[$f] = isset($v->$f->value) ? (string) $v->$f->value : '';
    }
    $out['initials'] = sticpa_pl_initials($out['first_name'], $out['last_name'], $out['name']);
    if (trim($out['name']) === '') {
        $out['name'] = trim($out['first_name'] . ' ' . $out['last_name']);
    }
    if ($out['id'] !== '') {
        sticpa_pl_cache_put($cacheKey, $out, sticpa_pl_ttl_de_quien_mira());
    }
    return $out;
}

/**
 * TODAS las asistencias de un participante en un evento, en UNA llamada.
 *
 * Se piden desde la inscripción, no sesión por sesión: la inscripción tiene
 * todas sus asistencias colgando, y con el enlace a la sesión poblado vuelve
 * también de qué día es cada una. Devuelve array sessionId => clave de estado,
 * que es justo lo que comen sticpa_pl_att_track() y sticpa_pl_absence_streak().
 */
function sticpa_pl_contact_marks($objSCP, $registrationId, $sessions = array(), $regMap = array())
{
    $datos = sticpa_pl_contact_attendance($objSCP, $registrationId, $sessions, $regMap);
    return $datos['marks'];
}

/**
 * Las asistencias de una inscripción: estado y motivo de cada sesión.
 *
 * @return array('marks' => sessionId => estado, 'motivos' => sessionId => texto)
 */
function sticpa_pl_contact_attendance($objSCP, $registrationId, $sessions = array(), $regMap = array())
{
    $vacio = array('v' => 2, 'marks' => array(), 'motivos' => array());
    $registrationId = sticpa_pl_safe_id($registrationId);
    if ($registrationId === '') {
        return $vacio;
    }

    // Cacheada como ESTADO: son las asistencias de una persona, cambian cuando
    // alguien guarda una lista y `sticpa_pl_flush($objSCP, 'state')` las tira.
    // Sin esto, abrir la ficha de un monitor costaba dos viajes al CRM cada
    // vez —el de las sesiones y el de las reuniones— también al volver atrás.
    //
    // `v` es la versión de la forma: antes se guardaba solo el mapa de estados,
    // y una caché escrita así se toma por vacía en vez de colarse sin motivos.
    $cacheKey = sticpa_pl_cache_key('marks', $objSCP, $registrationId);
    $ttl = sticpa_pl_ttl_state();
    if ($ttl > 0) {
        $cached = get_transient($cacheKey);
        if (is_array($cached) && isset($cached['v'], $cached['marks'], $cached['motivos']) && (int) $cached['v'] === 2) {
            return $cached;
        }
    }

    // Por el middleware (paso 1c), solo si la inscripción es de un evento de la
    // delegación. Por la base cada asistencia trae su sesión: sobra el respaldo.
    $rows = sticpa_pl_mw($objSCP, 'registrationAttendances', array('inscripcion' => $registrationId));
    $porMw = is_array($rows);
    if (!$porMw) {
        $rows = $objSCP->getRelatedElementsForLoggedUser(array(
            'module_name' => 'stic_Registrations',
            'module_id' => $registrationId,
            'link_field_name' => 'stic_attendances_stic_registrations',
            // `description` es el motivo: va en la misma consulta, así que la
            // ficha puede decir por qué faltó sin pedir nada más.
            'related_fields' => array('id', 'status', 'description', 'stic_attendances_stic_sessionsstic_sessions_ida'),
            'related_module_link_name_to_fields_array' => array(
                array('name' => 'stic_attendances_stic_sessions', 'value' => array('id')),
            ),
            'deleted' => 0, 'order_by' => '', 'offset' => 0, 'limit' => 0,
        ));
    }

    $fallo = !$porMw && (sticpa_pl_crm_error($objSCP) !== '');
    $filas = 0;
    $out = $vacio;
    if (is_array($rows)) {
        foreach ($rows as $row) {
            $v = isset($row->name_value_list) ? $row->name_value_list : null;
            if (!$v) {
                continue;
            }
            $filas++;
            $sid = sticpa_pl_link_id($row);
            if ($sid === '') {
                $sid = sticpa_pl_nvl_first($v, array('stic_attendances_stic_sessionsstic_sessions_ida'));
            }
            if ($sid === '') {
                continue;
            }
            $status = isset($v->status->value) ? (string) $v->status->value : '';
            $out['marks'][$sid] = sticpa_pl_is_state($status) ? $status : '';
            $motivo = isset($v->description->value) ? trim((string) $v->description->value) : '';
            if ($motivo !== '') {
                $out['motivos'][$sid] = $motivo;
            }
        }
    }

    // RESPALDO, Y ES EL QUE SALVA LA FICHA.
    //
    // Solete tiene sus 24 asistencias en el CRM, seis de ellas marcadas, y su
    // ficha decía «0 de 0 sesiones marcadas» y «24 sábados sin lista». La
    // consulta de arriba pedía la sesión de cada asistencia solo por el enlace
    // anidado, y esta instancia NO devuelve enlaces anidados (§3.1): sin sesión
    // no se puede colocar la marca, así que se descartaban las 24.
    //
    // El camino que sí funciona es el mismo que usan las demás pantallas: pedir
    // las asistencias por RANGO DE FECHAS, que son columnas de verdad. Cuesta
    // CERO llamadas cuando la pantalla ya las ha pedido —está cacheado— y una
    // cuando no.
    //
    // Solo si hace falta (26/09/2026): con la inscripción sin ninguna
    // asistencia —un monitor recién inscrito— el respaldo se bajaba las del
    // curso entero de la delegación para concluir lo mismo. Sale si el CRM ha
    // fallado o si ha devuelto asistencias sin decir de qué sesión son.
    if (empty($out['marks']) && !$porMw && !sticpa_pl_collecting() && !empty($sessions) && !empty($regMap)
        && ($fallo || $filas > 0)) {
        $contactId = isset($regMap[$registrationId]) ? (string) $regMap[$registrationId] : '';
        if ($contactId !== '') {
            foreach (sticpa_pl_attendances_for_sessions($objSCP, $sessions, $regMap) as $sid => $porContacto) {
                if (!isset($porContacto[$contactId])) {
                    continue;
                }
                $status = (string) $porContacto[$contactId]['status'];
                $out['marks'][$sid] = sticpa_pl_is_state($status) ? $status : '';
                $motivo = isset($porContacto[$contactId]['description']) ? trim((string) $porContacto[$contactId]['description']) : '';
                if ($motivo !== '') {
                    $out['motivos'][$sid] = $motivo;
                }
            }
        }
    }

    // Nunca vacío (lleva la versión), así que conserva el TTL de estado entero:
    // «esta persona no tiene asistencias» es un dato tan válido como otro.
    sticpa_pl_cache_put($cacheKey, $out, $ttl);
    return $out;
}

// ---------------------------------------------------------------------------
// Avisos de comportamiento (AVI_avisos)
// ---------------------------------------------------------------------------

/**
 * Los nombres del módulo de avisos, en UN sitio.
 *
 * Verificado contra el CRM con `get_module_fields` (el módulo ya está creado).
 * Dos cosas salieron distintas de la especificación de
 * `docs/comunica/PASAR-LISTA-CAMPOS-CRM.md` §6:
 *
 * - `f_puesto_por_id`: el campo relate `ajmcm_puesto_por_c` guarda el id en un
 *   campo aparte, y Studio lo llamó `contact_id_c` (mismo patrón que
 *   `stic_sessions_id_c` para el relate `ajmcm_sesion_c`) — no
 *   `ajmcm_puesto_por_c_id`, que era la suposición razonable antes de mirarlo.
 * - `ajmcm_notificado_el_c` (cuándo se avisó a la familia) **no se creó**. Solo
 *   existe el booleano `ajmcm_notificado_familia_c`. El código ya no lee ni
 *   escribe una fecha que no existe (ver `sticpa_pl_create_aviso()` y
 *   `sticpa_pl_avisos()`); si algún día se crea el campo, se añade aquí y en
 *   esas dos funciones, y ya.
 */
function sticpa_pl_avi_map()
{
    return apply_filters('sticpa_pl_avi_map', array(
        'module' => 'AVI_avisos',
        'link_contacts' => 'avi_avisos_contacts',
        'f_name' => 'name',
        'f_date' => 'fecha',
        'f_motivo' => 'motivo',
        'f_puesto_por' => 'ajmcm_puesto_por_c',
        'f_puesto_por_id' => 'contact_id_c',
        'f_sesion' => 'ajmcm_sesion_c',
        // El id de la sesión NO va en `ajmcm_sesion_c`: ese es el campo que se
        // PINTA, y escribirle un id de 36 caracteres deja el registro con un
        // texto ilegible y sin sesión. El id vive en su campo aparte, igual que
        // `contact_id_c` para «puesto por».
        'f_sesion_id' => 'stic_sessions_id_c',
        // «Persona del aviso». Es el campo plano de la relación
        // `avi_avisos_contacts`, y es POR AQUÍ por donde el CRM la pinta:
        // escribirlo en el `set_entry` hace que SuiteCRM cree la fila de la
        // relación al guardar, que es justo lo que hace su propia pantalla de
        // edición. `set_relationship` escribe la tabla puente por detrás y
        // deja el campo sin rellenar — de ahí «Persona del aviso» vacía en
        // avisos que sí estaban relacionados.
        'f_persona_id' => 'avi_avisos_contactscontacts_ida',
        'f_notificado' => 'ajmcm_notificado_familia_c',
    ));
}

/**
 * Si el módulo de avisos está disponible.
 *
 * Se puede apagar por delegación con el filtro. Mientras el módulo no exista en
 * el CRM, `sticpa_pl_avisos()` vuelve vacío por sí solo (la API no encuentra el
 * enlace y no devuelve filas), así que la ficha no se rompe: simplemente no
 * enseña la sección. Poner el filtro en `false` ahorra además la consulta.
 */
function sticpa_pl_avisos_enabled()
{
    return (bool) apply_filters('sticpa_pl_avisos_enabled', true);
}

/**
 * Cuántos avisos hacen falta para salir del grupo. Filtrable por delegación.
 */
function sticpa_pl_avisos_limite()
{
    return max(1, (int) apply_filters('sticpa_pl_avisos_limite', 3));
}

/**
 * El color de cada aviso según su NÚMERO. La escala sube: el tercero es la
 * salida del grupo y se tiene que ver venir desde el primero.
 *
 * Son hex fijos y a propósito: no son colores de marca ni de estado, son una
 * escala de gravedad propia de esta sección, y tienen que ser los mismos en
 * claro y en oscuro para que "el naranja" signifique siempre lo mismo.
 * (`docs/comunica/PASAR-LISTA-CAMPOS-CRM.md` §6.)
 */
function sticpa_pl_aviso_color($num)
{
    // El naranja del 2 es #c2410c y no el #ea580c de la especificación: con
    // #ea580c el número blanco de dentro del círculo se quedaba en 3,6:1, por
    // debajo del AA que necesita un texto pequeño. #c2410c lo sube a 5,2:1 y a
    // ojo es el mismo naranja. La progresión ámbar → naranja → rojo no cambia.
    $escala = apply_filters('sticpa_pl_aviso_escala', array('#f59e0b', '#c2410c', '#dc2626'));
    $num = (int) $num;
    if ($num < 1) {
        return $escala[0];
    }
    // Por encima del último tramo se queda en el último: un cuarto aviso no
    // necesita un color nuevo, ya está en lo más grave.
    $i = min($num, count($escala)) - 1;
    return $escala[$i];
}

/**
 * El color del NÚMERO que va dentro del círculo de un aviso.
 *
 * Sobre el ámbar el blanco se queda en 2,2:1 —ilegible—, así que ahí el número
 * va en marrón oscuro (7,0:1). Sobre el naranja y el rojo, blanco (5,2:1). El relleno
 * es un hex fijo, así que el texto de encima también: los dos tienen que ser
 * iguales en claro y en oscuro.
 */
function sticpa_pl_aviso_ink($num)
{
    // Solo el primer tramo es claro; del segundo en adelante el relleno ya es
    // oscuro y aguanta el blanco.
    return ((int) $num <= 1) ? '#451a03' : '#fff';
}

/**
 * Los avisos de TODA la delegación, en UNA llamada, filtrados aquí por persona.
 *
 * Es el respaldo de `sticpa_pl_avisos()` para cuando la relación no está puesta
 * —que es como llegaron los primeros avisos— y por eso NO se pregunta por la
 * relación sino por el campo plano `avi_avisos_contactscontacts_ida`, que sí se
 * escribe siempre.
 *
 * Devuelve filas con la misma forma que `getRelatedElementsForLoggedUser()`
 * para que quien llama no tenga que distinguir de dónde vienen.
 */
function sticpa_pl_avisos_deleg($objSCP, $contactId)
{
    $deleg = sticpa_pl_delegation($objSCP);
    if (!$deleg) {
        return array();
    }
    $map = sticpa_pl_avi_map();

    // La respuesta se cachea ENTERA (todos los avisos de la delegación) y el
    // filtro por persona se hace aquí: abrir cinco fichas seguidas no puede
    // costar cinco consultas del mismo módulo.
    $cacheKey = sticpa_pl_cache_key('avisos', $objSCP);
    $ttl = sticpa_pl_ttl_state();
    $rows = ($ttl > 0) ? get_transient($cacheKey) : false;
    if (!is_array($rows)) {
        $rows = $objSCP->getRecordsModule(
            $map['module'],
            "avi_avisos.assigned_user_id = '" . sticpa_pl_safe_id($deleg) . "'",
            array(
                'id',
                $map['f_name'],
                $map['f_date'],
                $map['f_motivo'],
                $map['f_puesto_por'],
                $map['f_notificado'],
                $map['f_persona_id'],
                'date_entered',
            ),
            array()
        );
        if (!is_array($rows)) {
            $rows = array();
        }
        sticpa_pl_cache_put($cacheKey, $rows, $ttl);
    }

    $out = array();
    foreach ($rows as $row) {
        $v = isset($row->name_value_list) ? $row->name_value_list : null;
        if (!$v) {
            continue;
        }
        if (sticpa_pl_nvl_first($v, array($map['f_persona_id'])) !== (string) $contactId) {
            continue;
        }
        $out[] = $row;
    }
    return $out;
}

/**
 * Los avisos de un participante EN EL CURSO ACTUAL, numerados.
 *
 * El número (1, 2, 3) NO se guarda: sale de ordenar por fecha y contar. Es lo
 * que hace que retirar el aviso de en medio renumere los siguientes en vez de
 * dejar un participante con un «1» y un «3» y ningún «2».
 *
 * El curso se filtra por fecha, que es también por lo que el módulo no lleva
 * campo de curso: al cambiar de curso los avisos no se borran, se quedan atrás.
 */
function sticpa_pl_avisos($objSCP, $contactId)
{
    if (!sticpa_pl_avisos_enabled()) {
        return array();
    }
    $contactId = sticpa_pl_safe_id($contactId);
    if ($contactId === '') {
        return array();
    }

    $map = sticpa_pl_avi_map();
    // Por el middleware (paso 1c): los de la persona y de la delegación.
    $rows = sticpa_pl_mw($objSCP, 'avisos', array('contacto' => $contactId));
    $porMw = is_array($rows);
    if (!$porMw) {
        $rows = $objSCP->getRelatedElementsForLoggedUser(array(
            'module_name' => 'Contacts',
            'module_id' => $contactId,
            'link_field_name' => $map['link_contacts'],
            'related_fields' => array(
                'id',
                $map['f_name'],
                $map['f_date'],
                $map['f_motivo'],
                $map['f_puesto_por'],
                $map['f_notificado'],
                'date_entered',
            ),
            'related_module_link_name_to_fields_array' => array(),
            'deleted' => 0, 'order_by' => '', 'offset' => 0, 'limit' => 0,
        ));
    }

    // RESPALDO, y hace falta. Los avisos de un contacto vistos «desde el
    // contacto» dependen de que la fila de la relación esté, y hubo cuatro
    // avisos de los que solo uno la tenía: en la ficha salía UNO y los otros
    // tres no existían para nadie. Por el módulo entero salen todos, porque el
    // campo plano de la persona sí está escrito. Es UNA llamada para toda la
    // delegación, cacheada, no una por persona.
    if (empty($rows) && !$porMw && !sticpa_pl_collecting()) {
        $rows = sticpa_pl_avisos_deleg($objSCP, $contactId);
    }

    $course = sticpa_pl_course_for();
    $out = array();
    if (is_array($rows)) {
        foreach ($rows as $row) {
            $v = isset($row->name_value_list) ? $row->name_value_list : null;
            if (!$v || empty($v->id->value)) {
                continue;
            }
            // La fecha es obligatoria en el módulo, pero si viniera vacía se
            // cae a la de creación antes que descartar el aviso: un aviso sin
            // fecha sigue siendo un aviso, y esconderlo es lo peor que se
            // puede hacer con él.
            $raw = isset($v->{$map['f_date']}->value) ? (string) $v->{$map['f_date']}->value : '';
            if ($raw === '' && isset($v->date_entered->value)) {
                $raw = (string) $v->date_entered->value;
            }
            $ts = sticpa_pl_ts($raw);
            if (!$ts) {
                continue;
            }
            if ($ts < $course['start'] || $ts > $course['end']) {
                continue;   // de otro curso: es historia, no el recuento de hoy
            }

            $notif = isset($v->{$map['f_notificado']}->value) ? (string) $v->{$map['f_notificado']}->value : '';
            $out[] = array(
                'id' => $v->id->value,
                'ts' => $ts,
                'motivo' => isset($v->{$map['f_motivo']}->value) ? trim((string) $v->{$map['f_motivo']}->value) : '',
                'puesto_por' => isset($v->{$map['f_puesto_por']}->value) ? trim((string) $v->{$map['f_puesto_por']}->value) : '',
                'notificado' => ($notif === '1' || $notif === 'on' || $notif === 'true'),
            );
        }
    }

    // Por fecha ascendente: el 1 es el más antiguo del curso.
    usort($out, function ($a, $b) {
        if ($a['ts'] === $b['ts']) {
            return strcmp($a['id'], $b['id']);   // orden estable
        }
        return ($a['ts'] < $b['ts']) ? -1 : 1;
    });

    $n = 0;
    foreach ($out as $i => $row) {
        $n++;
        $out[$i]['num'] = $n;
        $out[$i]['color'] = sticpa_pl_aviso_color($n);
        $out[$i]['ink'] = sticpa_pl_aviso_ink($n);
    }

    return $out;
}

/**
 * Pone un aviso a un participante.
 *
 * `$sessionId` es opcional: un aviso puede venir de una sesión concreta o de
 * cualquier otro momento (una salida, un grupo de WhatsApp), y forzar una
 * sesión obligaría a inventarse una.
 */
function sticpa_pl_create_aviso($objSCP, $contactId, $motivo, $date = '', $notificado = false, $sessionId = '')
{
    if (!sticpa_pl_avisos_enabled()) {
        return false;
    }
    $contactId = sticpa_pl_safe_id($contactId);
    $motivo = trim((string) $motivo);
    if ($contactId === '' || $motivo === '') {
        return false;   // un aviso sin motivo no sirve de nada a nadie
    }

    $map = sticpa_pl_avi_map();
    $ts = strtotime((string) $date . ' 12:00:00');
    if (!$ts) {
        $ts = sticpa_pl_now();
    }
    // Un aviso no se pone en el futuro: la fecha viene de un <input type=date>
    // y un dedo en el móvil acierta el mes de al lado con facilidad.
    $now = sticpa_pl_now();
    if ($ts > $now) {
        $ts = $now;
    }

    $who = isset($_SESSION['scp_user_id']) ? (string) $_SESSION['scp_user_id'] : '';

    $payload = array(
        // LA PERSONA, LO PRIMERO. Un aviso que no se sabe de quién es no es un
        // aviso, es una nota suelta — y así llegaron los cuatro primeros.
        $map['f_persona_id'] => $contactId,
        // El título lo pone el sistema: quien escribe teclea el motivo, no un
        // asunto. La especificación ya dice que `name` puede quedar vacío, pero
        // un registro sin título es ilegible en las listas del CRM.
        $map['f_name'] => sprintf(
            /* translators: %s: fecha del aviso */
            __('Aviso · %s', 'sticpa'),
            date('Y-m-d', $ts)
        ),
        $map['f_date'] => date('Y-m-d', $ts),
        $map['f_motivo'] => $motivo,
        // El «cuándo se avisó a la familia» no se guarda: el campo de fecha de
        // la especificación (`ajmcm_notificado_el_c`) no se creó en el módulo.
        // Solo queda el booleano, verificado contra el CRM con
        // `get_module_fields`. Si algún día se crea ese campo, se añade a
        // `sticpa_pl_avi_map()` y se escribe aquí igual que la fecha del aviso.
        $map['f_notificado'] => $notificado ? '1' : '0',
        'assigned_user_id' => sticpa_pl_delegation($objSCP),
    );
    if ($who !== '') {
        // `contact_id_c` es el campo real que fija la relación (confirmado
        // contra el CRM); `ajmcm_puesto_por_c` es solo el nombre para mostrar,
        // que SuiteCRM resuelve solo a partir del id — no hace falta escribirlo.
        $payload[$map['f_puesto_por_id']] = $who;
    }
    $sessionId = sticpa_pl_safe_id($sessionId);
    if ($sessionId !== '') {
        $payload[$map['f_sesion_id']] = $sessionId;
    }

    $id = $objSCP->set_entry($map['module'], $payload);
    if (!$id) {
        return false;
    }

    // Y ADEMÁS la relación por su lado. No es redundancia gratuita: el campo
    // plano de arriba es el camino que usa la propia pantalla del CRM, y este
    // es el que usa la API. Si el primero bastó, esto no crea nada y se dice en
    // el log; si el primero no llegó, esto lo salva.
    $rel = $objSCP->set_relationship($map['module'], $id, $map['link_contacts'], array($contactId));

    // COMPROBAR QUE ESTÁ. Un aviso que dice «registrado» y no aparece en la
    // ficha del que lo tiene es peor que uno que falla a la cara: nadie vuelve
    // a ponerlo. Se relee la ficha —una llamada— y se contesta la verdad.
    sticpa_pl_flush($objSCP, 'state');
    $puestos = sticpa_pl_avisos($objSCP, $contactId);
    foreach ($puestos as $a) {
        if ((string) $a['id'] === (string) $id) {
            return true;
        }
    }

    error_log('[sticpa] aviso ' . $id . ' creado pero NO enlazado a ' . $contactId
        . ' (set_relationship: ' . ($rel === false ? 'falló' : 'ok') . ')');
    return false;
}

/**
 * Cambia el pañuelo de un participante.
 *
 * Es la única escritura de la ficha, y va con confirmación en pantalla: es un
 * dato que se usa para saber quién puede hacer qué en una actividad, así que
 * cambiarlo por un toque accidental tiene consecuencias.
 */
function sticpa_pl_set_panuelo($objSCP, $contactId, $value)
{
    $contactId = sticpa_pl_safe_id($contactId);
    $panuelos = sticpa_pl_panuelos();
    if ($contactId === '' || !isset($panuelos[$value])) {
        return false;
    }
    $ok = $objSCP->set_entry('Contacts', array('id' => $contactId, 'ajmcm_panuelo_c' => $value));
    // La ficha está cacheada: sin esto, el pañuelo nuevo no se vería hasta
    // mañana (o hasta refrescar), y parecería que no se ha guardado.
    if (function_exists('delete_transient')) {
        delete_transient(sticpa_pl_clave_de_quien_mira('ficha', $objSCP, $contactId));
    }
    return (bool) $ok;
}

/**
 * La familia de un participante: quién es, cómo contactar y quién es la
 * referencia.
 *
 * ⚠️ `stic_Personal_Environment` enlaza DOS veces con Contacts
 * (`stic_personal_environment_contacts` y `..._contacts_1`) y los nombres no
 * dicen cuál es el menor y cuál el familiar. En vez de adivinarlo —que es
 * exactamente lo que prohíbe el CLAUDE.md— se piden los dos enlaces poblados y
 * se descarta al propio participante: quien quede es el familiar. Funciona sin
 * depender de cuál de los dos enlaces sea cuál.
 *
 * Se consulta desde los dos lados porque la relación puede estar creada en
 * cualquiera de los dos sentidos.
 */
function sticpa_pl_family($objSCP, $contactId)
{
    $contactId = sticpa_pl_safe_id($contactId);
    if ($contactId === '') {
        return array();
    }

    /* CACHEADA (16/10/2026). La familia de un chaval cambia una vez al año y
     * la ficha la pedía en cada visita: dos consultas al entorno personal y una
     * a los contactos, cada vez que alguien miraba un teléfono. Va en la
     * familia 'struct' —la tira el botón de refrescar y el TTL de la
     * estructura—, y un vacío caduca en dos minutos (`sticpa_pl_cache_put`),
     * así que un hipo del CRM no deja a nadie sin familia hasta mañana. */
    $cacheKey = sticpa_pl_clave_de_quien_mira('familia2', $objSCP, $contactId);
    $cached = get_transient($cacheKey);
    if (is_array($cached)) {
        return $cached;
    }
    $people = sticpa_pl_family_fetch($objSCP, $contactId);
    sticpa_pl_cache_put($cacheKey, $people, sticpa_pl_ttl_de_quien_mira());
    return $people;
}

/** Un nombre para comparar: sin acentos, sin mayúsculas, sin espacios dobles. */
function sticpa_pl_norm_nombre($s)
{
    $s = trim((string) $s);
    if (function_exists('remove_accents')) {
        $s = remove_accents($s);
    } elseif (function_exists('iconv')) {
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT', $s);
        if ($t !== false) {
            $s = $t;
        }
    }
    $s = function_exists('mb_strtolower') ? mb_strtolower($s) : strtolower($s);
    return preg_replace('/\s+/', ' ', $s);
}

/**
 * La familia, leída del CRM (sin caché). Ver `sticpa_pl_family()`.
 *
 * ⚠️ LA FORMA DE LA CONSULTA ES LA QUE YA FUNCIONA, Y NADA MÁS (16/10/2026).
 * La ficha de Laia Aguilar (Castellón) decía «no tiene familia» con su padre y
 * su madre perfectamente enlazados en el CRM —lado bueno, asignados a la
 * delegación—. La consulta pedía, además de los campos planos, los enlaces
 * ANIDADOS (`related_module_link_name_to_fields_array`) y los `_name` de los
 * dos lados; la que SÍ funciona en producción (la lista de hijos de una madre,
 * `inc/stic-family.php`) no pide ni lo uno ni lo otro. Si la API rechaza una
 * parte de la petición, la respuesta entera vuelve como error y aquí se leía
 * como «no hay familia», en silencio. Ahora se pide con esa misma forma:
 * `id`, el tipo, las fechas y los dos `_ida`.
 *
 * Y si aun así una relación no trae el id del familiar, se le pregunta AL
 * REGISTRO de familia por su contacto (`stic_personal_environment_contacts_1`
 * desde `stic_Personal_Environment`), que es exactamente el segundo paso que
 * hace `inc/stic-family.php`. En una tanda: son dos o tres por chaval.
 *
 * EL ORDEN: el primero que se dio de alta es el «tutor 1» (lo decidió el
 * propietario el 16/10/2026: ni «referencia» ni «firma», que nadie mantiene).
 */
function sticpa_pl_family_fetch($objSCP, $contactId)
{
    $ladoParticipante = 'stic_personal_environment_contactscontacts_ida';
    $ladoFamiliar = 'stic_personal_environment_contacts_1contacts_ida';
    $camposContacto = array('id', 'first_name', 'last_name', 'name', 'phone_mobile', 'email1');

    $vinculos = array();   // id de contacto => datos de la relación
    $sinId = array();      // relaciones sin el id del familiar: se preguntan aparte
    // Por el middleware (paso 1c): los registros de los dos sentidos en UNA
    // lectura, con los dos lados ya resueltos, y los familiares en la misma
    // tanda (se piden ya, aunque luego no hicieran falta).
    $mwRels = sticpa_pl_mw($objSCP, 'familyRels', array('contacto' => $contactId));
    $porMw = is_array($mwRels);
    $mwContactos = $porMw ? sticpa_pl_mw($objSCP, 'familyContacts', array('contacto' => $contactId)) : null;
    // Se pregunta por los dos enlaces porque la relación puede estar creada en
    // cualquiera de los dos sentidos (la carga del 24/09 dejó la mitad al revés).
    $enlaces = $porMw ? array('middleware') : array('stic_personal_environment_contacts', 'stic_personal_environment_contacts_1');
    foreach ($enlaces as $link) {
        $rows = $porMw ? $mwRels : $objSCP->getRelatedElementsForLoggedUser(array(
            'module_name' => 'Contacts',
            'module_id' => $contactId,
            'link_field_name' => $link,
            'related_fields' => array(
                'id', 'relationship_type', 'start_date', 'end_date', 'date_entered',
                $ladoParticipante,
                $ladoFamiliar,
            ),
            'related_module_link_name_to_fields_array' => array(),
            'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 0,
        ));
        if (!is_array($rows)) {
            continue;
        }
        if (empty($rows) && !$porMw && !sticpa_pl_collecting() && isset($objSCP->lastError) && $objSCP->lastError !== '') {
            // Un error no es «no tiene familia»: que quede escrito.
            error_log('[sticpa] familia de ' . $contactId . ' por ' . $link . ': ' . $objSCP->lastError);
        }

        foreach ($rows as $row) {
            $v = isset($row->name_value_list) ? $row->name_value_list : null;
            if (!$v || empty($v->id->value)) {
                continue;
            }
            // Una relación familiar terminada no se enseña como contacto actual.
            $end = isset($v->end_date->value) ? trim((string) $v->end_date->value) : '';
            if ($end !== '') {
                $endTs = strtotime($end . ' 23:59:59');
                if ($endTs && $endTs < sticpa_pl_now()) {
                    continue;
                }
            }
            $relId = sticpa_pl_safe_id($v->id->value);
            $rel = array(
                'rel_id' => $relId,
                'relationship' => isset($v->relationship_type->value) ? (string) $v->relationship_type->value : '',
                'orden' => sticpa_pl_orden_alta($relId, isset($v->date_entered->value) ? $v->date_entered->value : ''),
            );

            // Los DOS lados, y se descarta el del propio participante: el otro
            // es el familiar.
            $encontrado = false;
            foreach (array($ladoParticipante, $ladoFamiliar) as $campo) {
                $id = isset($v->$campo->value) ? sticpa_pl_safe_id($v->$campo->value) : '';
                if ($id === '' || $id === $contactId) {
                    continue;
                }
                $encontrado = true;
                if (!isset($vinculos[$id]) || $rel['orden'] < $vinculos[$id]['orden']) {
                    $vinculos[$id] = $rel;
                }
            }
            if (!$encontrado) {
                $sinId[$relId] = $rel;
            }
        }
    }

    // RESPALDO: al registro de familia, por su contacto. Los dos enlaces, y se
    // queda el que no es el chaval — igual que arriba.
    if (!empty($sinId) && !$porMw && !sticpa_pl_collecting()) {
        $params = function ($relId, $link) use ($camposContacto) {
            return array(
                'module_name' => 'stic_Personal_Environment',
                'module_id' => $relId,
                'link_field_name' => $link,
                'related_fields' => $camposContacto,
                'related_module_link_name_to_fields_array' => array(),
                'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 0,
            );
        };
        $links = array('stic_personal_environment_contacts_1', 'stic_personal_environment_contacts');
        sticpa_pl_prime($objSCP, function () use ($objSCP, $sinId, $params, $links) {
            foreach (array_keys($sinId) as $relId) {
                foreach ($links as $link) {
                    $objSCP->getRelatedElementsForLoggedUser($params($relId, $link));
                }
            }
        });
        foreach ($sinId as $relId => $rel) {
            foreach ($links as $link) {
                $res = $objSCP->getRelatedElementsForLoggedUser($params($relId, $link));
                foreach ((is_array($res) ? $res : array()) as $row) {
                    $datos = sticpa_pl_family_contacto($row);
                    if ($datos === null || $datos['id'] === $contactId) {
                        continue;
                    }
                    if (!isset($vinculos[$datos['id']]) || $rel['orden'] < $vinculos[$datos['id']]['orden']) {
                        $vinculos[$datos['id']] = array_merge($rel, $datos);
                    }
                }
            }
        }
    }

    if (empty($vinculos)) {
        return array();
    }

    // Los datos de los familiares, en UNA consulta para todos. El teléfono vive
    // en `phone_mobile` (verificado en el CRM), y no llega por la relación: hay
    // que leer el contacto. Una llamada para toda la familia, nunca una por
    // persona.
    $faltan = array();
    foreach ($vinculos as $id => $datos) {
        if (!isset($datos['name'])) {
            $faltan[] = "'" . sticpa_pl_safe_id($id) . "'";
        }
    }
    if (!empty($faltan)) {
        $rows = is_array($mwContactos)
            ? $mwContactos
            : $objSCP->getRecordsModule('Contacts', 'contacts.id IN (' . implode(',', $faltan) . ')', $camposContacto);
        foreach ((is_array($rows) ? $rows : array()) as $row) {
            $datos = sticpa_pl_family_contacto($row);
            if ($datos !== null && isset($vinculos[$datos['id']])) {
                $vinculos[$datos['id']] = array_merge($vinculos[$datos['id']], $datos);
            }
        }
    }

    $people = array();
    $vistos = array();
    foreach ($vinculos as $id => $datos) {
        $full = isset($datos['name']) ? $datos['name'] : '';
        // Sin nombre no se pinta: una fila con un teléfono y sin dueño no dice
        // a quién estás llamando.
        if ($full === '') {
            continue;
        }
        $first = isset($datos['first']) ? $datos['first'] : '';
        $last = isset($datos['last']) ? $datos['last'] : '';
        $mobile = isset($datos['mobile']) ? $datos['mobile'] : '';
        $email = isset($datos['email']) ? $datos['email'] : '';
        /* LA MISMA PERSONA DOS VECES (16/10/2026). Las altas de octubre crean a
         * veces un contacto nuevo para un familiar que ya estaba: Jorge Flores
         * (Castellón) tiene a «Carmen Soria Tena» dos veces, con dos ids y
         * el mismo nombre. Se junta por nombre normalizado; si una de las dos
         * no tiene móvil o correo, se queda con el que lo tiene, y con el
         * orden de la más antigua. */
        $clave = sticpa_pl_norm_nombre($full);
        if (isset($vistos[$clave])) {
            $i = $vistos[$clave];
            if ($people[$i]['mobile'] === '' && $mobile !== '') {
                $people[$i]['mobile'] = $mobile;
            }
            if ($people[$i]['email'] === '' && $email !== '') {
                $people[$i]['email'] = $email;
            }
            $people[$i]['orden'] = min($people[$i]['orden'], $datos['orden']);
            continue;
        }
        $vistos[$clave] = count($people);
        $people[] = array(
            'id' => $id,
            'name' => $full,
            // El nombre de pila, para decir a quién llaman los botones grandes
            // de la ficha («Llamar a Marta»), plan 042 PL-10.
            'first' => $first,
            'initials' => sticpa_pl_initials($first, $last, $full),
            'mobile' => $mobile,
            'email' => $email,
            'relationship' => isset($datos['relationship']) ? $datos['relationship'] : '',
            'orden' => $datos['orden'],
        );
    }

    // El tutor 1 —el primero que se dio de alta— primero: es a quien se llama.
    usort($people, 'sticpa_pl_cmp_family');
    return $people;
}

/** Nombre, móvil y correo de una fila de Contacts, o null si no trae id. */
function sticpa_pl_family_contacto($row)
{
    $v = isset($row->name_value_list) ? $row->name_value_list : null;
    if (!$v || empty($v->id->value)) {
        return null;
    }
    $first = isset($v->first_name->value) ? trim((string) $v->first_name->value) : '';
    $last = isset($v->last_name->value) ? trim((string) $v->last_name->value) : '';
    $full = trim($first . ' ' . $last);
    if ($full === '' && isset($v->name->value)) {
        $full = trim((string) $v->name->value);
    }
    return array(
        'id' => sticpa_pl_safe_id($v->id->value),
        'name' => $full,
        'first' => $first,
        'last' => $last,
        'mobile' => isset($v->phone_mobile->value) ? (string) $v->phone_mobile->value : '',
        'email' => isset($v->email1->value) ? (string) $v->email1->value : '',
    );
}

/**
 * Cuándo se dio de alta un registro, para ordenar: «el tutor 1 es el primero».
 *
 * `date_entered` va al minuto, y el formulario de altas crea al padre y a la
 * madre en el mismo minuto (Laia Aguilar: los dos a las 21:36). El desempate
 * es el propio id: los de esta instancia llevan en el último bloque la hora
 * de creación en hexadecimal (`…-6ab5974effb2` → 0x6ab5974e, 24/09/2026), y el
 * que se creó antes la lleva menor. Los ids viejos (uuid al azar) no la
 * llevan y desempatan por nada, que es lo mismo que antes.
 */
function sticpa_pl_orden_alta($id, $dateEntered)
{
    $ts = ($dateEntered !== '') ? strtotime((string) $dateEntered) : false;
    $base = ($ts !== false) ? (float) $ts : 9999999999.0;
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-([0-9a-f]{8})[0-9a-f]{4}$/i', (string) $id, $m)
        && strpos((string) $id, '0000') === 0) {
        $hex = hexdec($m[1]);
        // Solo si cae cerca de date_entered: si no, no es una hora.
        if ($ts === false || abs($hex - $ts) < 3 * DAY_IN_SECONDS) {
            return $base + (($hex % 60) / 100);
        }
    }
    return $base + 0.99;
}

/**
 * Cómo se lee un parentesco del CRM.
 *
 * Las claves están en INGLÉS (`mother`, verificado en el piloto) y pintarlas a
 * pelo deja «mother» debajo del nombre de la madre. La lista completa del
 * desplegable no está confirmada, así que lo que no esté aquí se enseña tal
 * cual con la primera letra en mayúscula: peor que la traducción, mejor que
 * esconder el dato.
 */
function sticpa_pl_parentescos()
{
    return apply_filters('sticpa_pl_parentescos', array(
        'mother' => __('Madre', 'sticpa'),
        'father' => __('Padre', 'sticpa'),
        'tutor' => __('Tutor/a', 'sticpa'),
        'grandmother' => __('Abuela', 'sticpa'),
        'grandfather' => __('Abuelo', 'sticpa'),
        'sister' => __('Hermana', 'sticpa'),
        'brother' => __('Hermano', 'sticpa'),
        'aunt' => __('Tía', 'sticpa'),
        'uncle' => __('Tío', 'sticpa'),
        'other' => __('Otro', 'sticpa'),
        // Y las de la convención en castellano, por si conviven las dos.
        'madre' => __('Madre', 'sticpa'),
        'padre' => __('Padre', 'sticpa'),
    ));
}

/** El parentesco, ya legible. */
function sticpa_pl_parentesco_label($raw)
{
    $raw = trim((string) $raw);
    if ($raw === '') {
        return '';
    }
    $mapa = sticpa_pl_parentescos();
    $clave = strtolower($raw);
    if (isset($mapa[$clave])) {
        return $mapa[$clave];
    }
    return function_exists('mb_strtoupper')
        ? mb_strtoupper(mb_substr($raw, 0, 1)) . mb_substr($raw, 1)
        : ucfirst($raw);
}

function sticpa_pl_cmp_family($a, $b)
{
    $oa = isset($a['orden']) ? (float) $a['orden'] : 0.0;
    $ob = isset($b['orden']) ? (float) $b['orden'] : 0.0;
    if ($oa !== $ob) {
        return ($oa < $ob) ? -1 : 1;
    }
    return strcmp($a['name'], $b['name']);
}

/**
 * Un teléfono en formato para `tel:` y `wa.me`.
 *
 * WhatsApp quiere el número sin signos ni espacios y con prefijo de país; los
 * teléfonos del CRM están escritos como cada uno quiso, así que se limpian. Si
 * no hay prefijo se asume España, porque es donde están todas las delegaciones;
 * es un supuesto y está dicho aquí para que se vea.
 */
function sticpa_pl_phone($raw)
{
    $raw = trim((string) $raw);
    if ($raw === '') {
        return null;
    }
    $digits = preg_replace('/[^0-9+]/', '', $raw);
    if ($digits === '' || $digits === '+') {
        return null;
    }
    $wa = ltrim($digits, '+');
    if (strpos($digits, '+') !== 0 && strlen($wa) === 9) {
        $wa = '34' . $wa;
    }
    return array('display' => $raw, 'tel' => $digits, 'wa' => $wa);
}

// ---------------------------------------------------------------------------
// Coordinación (fase 3)
// ---------------------------------------------------------------------------

/**
 * ¿Coordina algo el usuario conectado?
 *
 * Sale de tener una relación `coordinacion_mic_com` vigente
 * (sticpa_pl_coord_scope). Mientras esa clave no exista en el CRM, nadie
 * coordina y las pantallas se comportan como para un monitor: se VE todo, no se
 * EDITA nada. Que por defecto no se pueda editar es lo correcto — el error
 * seguro es el que no deja tocar.
 */
function sticpa_pl_is_coordinator($objSCP)
{
    $isCoord = (sticpa_pl_coord_scope($objSCP) !== null);
    return (bool) apply_filters('sticpa_pl_is_coordinator', $isCoord, $objSCP);
}

/**
 * ¿Existe el campo de segmento en Grupos?
 *
 * ENCENDIDO: el campo está creado. Se deja el interruptor porque pedir un campo
 * que no existe hace fallar la consulta ENTERA y deja la pantalla en blanco, así
 * que si una instancia se queda sin él hay una salida que no es tocar código:
 *
 *     add_filter('sticpa_pl_has_segmento', '__return_false');
 */
function sticpa_pl_has_segmento()
{
    return (bool) apply_filters('sticpa_pl_has_segmento', true);
}

/**
 * El campo del CRM que dice si un grupo ENTRA en Pasar Lista.
 *
 * En `ajmcm_GRUPOS` hay ~150 grupos y la mayoría son históricos: aparecían
 * todos en el árbol y en el alcance de coordinación, y eso era ruido para quien
 * usa la pantalla y trabajo de más para el servidor.
 *
 * Es una casilla (`bool`) y se llama `ajmcm_pasar_lista_c`. Si algún día se
 * renombra en el CRM, se arregla SIN TOCAR CÓDIGO con este filtro.
 */
function sticpa_pl_grupo_activo_field()
{
    return (string) apply_filters('sticpa_pl_grupo_activo_field', 'ajmcm_pasar_lista_c');
}

/**
 * ¿Se puede pedir ese campo al CRM?
 *
 * Se pide en la MISMA consulta que ya se hace, así que no cuesta nada — pero
 * hasta que exista en el CRM hay que poder apagarlo:
 *
 *     add_filter('sticpa_pl_has_grupo_activo', '__return_false');
 */
function sticpa_pl_has_grupo_activo()
{
    return sticpa_pl_grupo_activo_field() !== ''
        && (bool) apply_filters('sticpa_pl_has_grupo_activo', true);
}

/**
 * ¿Es «sí» el valor de una casilla del CRM?
 *
 * SuiteCRM devuelve las casillas de formas distintas según por dónde salgan:
 * `1`/`0`, `on`/`off`, `true`/`false` o vacío. Tratar solo `'1'` como sí deja
 * fuera la mitad de los casos, y con este campo eso significaría esconder
 * grupos que sí están marcados.
 */
function sticpa_pl_bool_crm($raw)
{
    $v = strtolower(trim((string) $raw));
    return in_array($v, array('1', 'on', 'yes', 'true', 'checked'), true);
}

/**
 * Todas las listas de un puñado de sesiones, indexadas por sesión y grupo.
 *
 * Una llamada por SESIÓN, no por sesión y grupo: cada llamada trae las listas de
 * todos los grupos de esa sesión de golpe. Es lo que hace viable la tira del
 * resumen, que si no serían grupos × sesiones consultas.
 *
 * Aun así son tantas llamadas como sesiones, así que el resumen las limita a las
 * últimas ($limit) y lo dice en pantalla en vez de recortar en silencio.
 */
function sticpa_pl_listas_by_session($objSCP, $sessions, $limit = 12)
{
    $sessions = sticpa_pl_elapsed_sessions($sessions);
    $sessions = array_slice($sessions, -1 * max(1, (int) $limit));

    // UNA sola carga para todas las sesiones. Antes esto era una llamada POR
    // SESION: doce sesiones por tres etapas son hasta treinta y seis llamadas
    // para pintar el resumen, y ahi se iban casi nueve segundos.
    $all = sticpa_pl_all_listas($objSCP);

    // Se conserva la forma de antes —cada celda con su sesión y sus listas—
    // porque el árbol y el resumen la recorren así: lo que cambia es de dónde
    // salen los datos, no lo que reciben.
    $out = array();
    foreach ($sessions as $s) {
        $sid = (string) $s['id'];
        $out[$sid] = array(
            'session' => $s,
            'listas' => isset($all[$sid]) ? $all[$sid] : array(),
        );
    }
    return $out;
}

/**
 * Participantes MIC-COM de la delegación, con relación VIGENTE y SIN grupo.
 *
 * Las tres condiciones son la regla, y las tres importan:
 *   · `participante_mic_com` — un monitor sin grupo no es el mismo problema y
 *     mezclarlo en la misma lista la vuelve inútil.
 *   · relación vigente — una acabada el curso pasado no es un dato que falte,
 *     es historia.
 *   · sin grupo — el enlace al grupo vuelve vacío.
 *
 * Una sola llamada: se piden las relaciones de la delegación con el enlace al
 * grupo poblado, y las que vuelven sin grupo son las que faltan.
 *
 * Devuelve array de array('rel_id','name','initials'): el `rel_id` es lo que hay
 * que tocar para asignar el grupo, NO el contacto — el grupo de alguien es un
 * dato con vigencia y vive en la relación.
 */
function sticpa_pl_participants_without_group($objSCP)
{
    $out = array();
    // SIN GRUPO DE LA DELEGACIÓN, no solo sin grupo: la relación puede colgar
    // de un comodín como «⚠️ Grupo COM-LC - POR DEFINIR!», que no es de ninguna
    // delegación, y entonces no salía ni aquí ni en ninguna lista (26/09/2026).
    // Quien ya está en un grupo de verdad no sale aunque le quede otra relación
    // en el comodín: no es gente suelta, es una relación vieja.
    $grupos = sticpa_pl_groups($objSCP);
    $rels = sticpa_pl_all_relationships($objSCP);
    $conGrupo = array();
    foreach ($rels as $rel) {
        if ($rel['role'] === 'participante' && $rel['group_id'] !== '' && isset($grupos[$rel['group_id']])) {
            $conGrupo[$rel['person']['id']] = true;
        }
    }
    // Del mapa comun: antes esta funcion hacia su propia consulta a TODAS las
    // relaciones de la delegacion, la misma que ya hace el mapa. Y ademas
    // pasaba el nombre del enlace a pelo, lo que en PHP 8 era un TypeError
    // fatal que se llevaba la pantalla de resumen entera.
    $vistos = array();
    foreach ($rels as $rel) {
        if ($rel['role'] !== 'participante') {
            continue;
        }
        // SOLO `participante_mic_com`, como dice la regla de arriba. `grupo` es
        // «Grupo COM-LC», adultos de laicos colgados de grupos que no pasan
        // lista (Ohana…): no son chavales sin grupo, y en Castellón eran casi
        // todos los 148 «sin grupo asignado» del resumen (23/10/2026).
        $tipo = isset($rel['tipo']) ? strtolower((string) $rel['tipo']) : '';
        if ($tipo !== '' && strpos($tipo, 'participante') === false) {
            continue;
        }
        if ($rel['group_id'] !== '' && isset($grupos[$rel['group_id']])) {
            continue;   // en un grupo de la delegación
        }
        $pid = $rel['person']['id'];
        if ($pid !== '' && (isset($conGrupo[$pid]) || isset($vistos[$pid]))) {
            continue;   // ya está en un grupo, o ya ha salido una vez
        }
        $vistos[$pid] = true;
        $name = $rel['person']['name'];
        // La EDAD y el id viajan también: sin la edad no se puede decidir a qué
        // grupo va alguien, que es lo único que se hace con esta lista, y sin el
        // id no se puede pedir su foto ni saber quién es si hay dos que se
        // llaman igual. Los dos salen del mapa: no cuestan nada.
        $out[] = array(
            'rel_id' => $rel['rel_id'],
            'id' => $rel['person']['id'],
            'name' => ($name !== '') ? $name : __('(sin nombre)', 'sticpa'),
            'initials' => $rel['person']['initials'],
            'sort' => isset($rel['person']['sort']) ? $rel['person']['sort'] : '',
            'age' => isset($rel['person']['age']) ? $rel['person']['age'] : '',
        );
    }

    // Por APELLIDO, como todas las listas de personas de la aplicación. Antes
    // era `strcmp` sobre el nombre compuesto, o sea por el nombre de pila: la
    // única lista del plugin que se ordenaba distinta a las demás.
    usort($out, 'sticpa_pl_cmp_person');
    return $out;
}

/**
 * La relación y el grupo de un «Vincular», del POST.
 *
 * El desplegable de cada fila se llama `pl_assign_group[<relación>]`: varias
 * filas viajan en el MISMO formulario, y cuando todas se llamaban igual PHP se
 * quedaba con el valor del ÚLTIMO desplegable —el que nadie había tocado—, así
 * que «Vincular» en la primera fila vinculaba al grupo equivocado o a ninguno
 * (26/09/2026). Se acepta también la forma vieja, un solo `pl_assign_group`,
 * por si llega un formulario de antes.
 *
 * @return array{0:string,1:string} [relación, grupo]
 */
function sticpa_pl_assign_post()
{
    $relId = isset($_POST['pl_assign_rel']) ? sticpa_pl_safe_id($_POST['pl_assign_rel']) : '';
    $grupo = '';
    if (isset($_POST['pl_assign_group'])) {
        $valor = $_POST['pl_assign_group'];
        if (is_array($valor)) {
            $grupo = isset($valor[$relId]) ? (string) $valor[$relId] : '';
        } else {
            $grupo = (string) $valor;
        }
    }
    return array($relId, sticpa_pl_safe_id($grupo));
}

/**
 * Asigna un grupo a una relación persona-grupo existente.
 *
 * Se toca la RELACIÓN, no el contacto: el grupo de una persona es un dato con
 * vigencia y vive en `stic_Contacts_Relationships`. Solo coordinación llega
 * aquí; la pantalla ni pinta el control para un monitor, y esto lo vuelve a
 * comprobar porque una pantalla que no pinta un botón no impide un POST.
 */
function sticpa_pl_assign_group($objSCP, $relId, $groupId)
{
    if (!sticpa_pl_is_coordinator($objSCP)) {
        return false;
    }
    $relId = sticpa_pl_safe_id($relId);
    $groupId = sticpa_pl_safe_id($groupId);
    if ($relId === '' || $groupId === '') {
        return false;
    }
    // El grupo tiene que ser de mi delegación: si no, esto sería una vía para
    // mover personas a grupos de otra.
    $groups = sticpa_pl_groups($objSCP);
    if (!isset($groups[$groupId])) {
        return false;
    }
    // Y la RELACIÓN también: el id llega en el POST, y sin esto se podía colgar
    // de un grupo propio la relación de una persona de otra delegación (los
    // grupos de seguridad del CRM no protegen el área: ver CLAUDE.md). El mapa
    // de relaciones ya viene filtrado por delegación y está en caché.
    $deLaDelegacion = false;
    foreach (sticpa_pl_all_relationships_raw($objSCP) as $rel) {
        if ($rel['rel_id'] === $relId) {
            $deLaDelegacion = true;
            break;
        }
    }
    if (!$deLaDelegacion) {
        return false;
    }

    $ok = $objSCP->set_relationship(
        'stic_Contacts_Relationships',
        $relId,
        'ajmcm_grupos_stic_contacts_relationships',
        array($groupId)
    );
    sticpa_pl_flush($objSCP, 'all');
    return (bool) $ok;
}

// ===========================================================================
// COORDINACIÓN Y MONITORES
// ---------------------------------------------------------------------------
// Diseño: docs/comunica/PASAR-LISTA-COORDINACION.md
// ===========================================================================

/** Clave interna de la relación de coordinación. Filtrable por si cambia. */
function sticpa_pl_coord_rel_type()
{
    return (string) apply_filters('sticpa_pl_coord_rel_type', 'coordinacion_mic_com');
}

/** Valores de `LIS_listas.ajmcm_tipo_c`. La API no expone los enum. */
function sticpa_pl_lista_tipos()
{
    return apply_filters('sticpa_pl_lista_tipos', array(
        'participantes' => 'participantes',
        'monitores' => 'monitores',
    ));
}

/**
 * El ALCANCE de coordinación del usuario conectado.
 *
 * Devuelve null si no coordina, o array('etapa' => 'COM'|'', 'segmento' => '').
 * Un array con las dos vacías significa que coordina TODA la delegación: quien
 * no tiene alcance marcado es justo quien mira el conjunto.
 *
 * Sale de la MISMA llamada que ya hace sticpa_pl_my_groups() en la práctica
 * (las relaciones del contacto), pero se cachea aparte porque se pregunta desde
 * casi todas las pantallas y así no se repite.
 */
/**
 * Las relaciones de quien está conectado, en UNA consulta y una caché.
 *
 * La misma historia que `sticpa_pl_events_raw()`: el alcance de coordinación y
 * el acompañamiento preguntan los dos «¿qué relaciones tengo?» y lo hacían por
 * separado. Ahora preguntan una vez y cada uno filtra lo suyo.
 *
 * Se pide el campo plano del grupo ADEMÁS del enlace anidado. Sin eso el
 * segmento del alcance salía SIEMPRE vacío, y un coordinador de COM II veía la
 * delegación entera en vez de su segmento: no es comodidad, es quién puede
 * editar los datos de quién.
 */
function sticpa_pl_mis_rels($objSCP, $userId)
{
    $userId = sticpa_pl_safe_id($userId);
    if ($userId === '') {
        return array();
    }
    // Clave nueva ('misrels2') y no la de antes: a esta consulta se le añadieron
    // `active` y `ajmcm_curso_escolar_c` para la audiencia de los eventos, y una
    // caché escrita por la versión anterior no los trae. Con la clave vieja, el
    // filtro de cursos se quedaría 24 h sin datos sin que nada fallara —la misma
    // trampa que obligó a renombrar 'relshist'—.
    // Y 'misrels3' (16/10/2026): lleva `start_date`, con el que la lista de
    // un evento elige la relación de participante más reciente de quien
    // viene de OTRA delegación (sticpa_pl_ev_curso_de_rels()).
    // Y 'misrels4' (23/10/2026): lleva la delegación de cada relación
    // (`assigned_user_id` y su nombre), con la que se sabe en qué delegaciones
    // trabaja alguien y qué coordinación vale en cada una.
    // Y 'misrels5' (20/11/2026): lleva el nombre del grupo de cada relación (el comodín «POR DEFINIR»).
    $cacheKey = sticpa_pl_cache_key('misrels5', $objSCP, $userId);
    $ttl = sticpa_pl_ttl_structure();
    if ($ttl > 0) {
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
    }

    // Por el middleware (paso 1a) cuando son las de quien ha entrado: el
    // middleware solo da las de la persona de la sesión.
    $rows = (function_exists('sticpa_mw_persona') && $userId === sticpa_mw_persona())
        ? sticpa_pl_mw($objSCP, 'myRels') : null;
    if ($rows === null) {
        $rows = $objSCP->getRelatedElementsForLoggedUser(sticpa_pl_mis_rels_params($userId));
    }
    // En la recolecta de una tanda (sticpa_pl_prime) no hay respuesta: no se
    // cachea un vacío que no es de verdad.
    if (sticpa_pl_collecting()) {
        return array();
    }
    $rows = is_array($rows) ? $rows : array();

    sticpa_pl_cache_put($cacheKey, $rows, $ttl);
    return $rows;
}

function sticpa_pl_mis_rels_params($userId)
{
    return array(
        'module_name' => 'Contacts',
        'module_id' => $userId,
        'link_field_name' => 'stic_contacts_relationships_contacts',
        'related_fields' => array(
            'id', 'relationship_type', 'start_date', 'end_date', 'ajmcm_etapa_relacion_c',
            'ajmcm_grupos_stic_contacts_relationshipsajmcm_grupos_ida',
            // El nombre de ese grupo: para reconocer el comodín «POR DEFINIR» (que no pasa
            // lista y no es de ninguna delegación) en `sticpa_pl_monitor_fuera_de_pasar_lista()`.
            'ajmcm_grupos_stic_contacts_relationships_name',
            // `active` y `ajmcm_curso_escolar_c` los usa la AUDIENCIA de los
            // eventos (inc/stic-event-audience.php): con ellos aquí, saber a
            // qué eventos puede apuntarse alguien no cuesta ni una llamada
            // más, porque esta ya se hace y está cacheada. Dos campos más en
            // la MISMA llamada son gratis; una llamada nueva no.
            'active', 'ajmcm_curso_escolar_c',
            // De qué delegación es cada relación: varias delegaciones
            // (sticpa_pl_team_delegations()) y la coordinación de cada una.
            'assigned_user_id', 'assigned_user_name',
        ),
        'related_module_link_name_to_fields_array' => array(
            array('name' => 'ajmcm_grupos_stic_contacts_relationships', 'value' => array('id')),
        ),
        'deleted' => 0, 'order_by' => '', 'offset' => 0, 'limit' => 0,
    );
}

function sticpa_pl_coord_scope($objSCP)
{
    $userId = isset($_SESSION['scp_user_id']) ? $_SESSION['scp_user_id'] : '';
    if (!$userId) {
        return null;
    }

    // 'coord2' (23/10/2026): antes no se miraba la delegación de la relación.
    $cacheKey = sticpa_pl_cache_key('coord2', $objSCP, $userId);
    $ttl = sticpa_pl_ttl_structure();
    if ($ttl > 0) {
        $cached = get_transient($cacheKey);
        // Se guarda envuelto porque `null` (no coordina) es un resultado válido
        // y hay que distinguirlo de "no hay caché".
        if (is_array($cached) && array_key_exists('scope', $cached)) {
            return $cached['scope'];
        }
    }

    $rels = sticpa_pl_mis_rels($objSCP, $userId);

    $scope = null;
    $needle = strtolower(sticpa_pl_coord_rel_type());
    $now = sticpa_pl_now();

    if (is_array($rels)) {
        foreach ($rels as $rel) {
            $v = isset($rel->name_value_list) ? $rel->name_value_list : null;
            if (!$v) {
                continue;
            }
            $type = isset($v->relationship_type->value) ? strtolower((string) $v->relationship_type->value) : '';
            // Comparación tolerante, como en el resto del proyecto: no queremos
            // que un guion o una mayúscula deje a alguien sin coordinar.
            if ($type === '' || strpos($type, 'coordinaci') === false) {
                continue;
            }
            unset($needle);
            // Coordinar Burriana no te hace coordinador de Castellón.
            if (!sticpa_pl_rel_en_mi_delegacion($objSCP, $v)) {
                continue;
            }
            $end = isset($v->end_date->value) ? trim((string) $v->end_date->value) : '';
            if ($end !== '') {
                $endTs = strtotime($end . ' 23:59:59');
                if ($endTs && $endTs < $now) {
                    continue;   // coordinó otro curso
                }
            }

            $etapa = isset($v->ajmcm_etapa_relacion_c->value) ? trim((string) $v->ajmcm_etapa_relacion_c->value) : '';
            $etapa = sticpa_pl_group_etapa($etapa);

            // El segmento del alcance sale del grupo al que apunte la relación
            // de coordinación, si apunta a alguno: "coordino el COM II" se dice
            // colgando la relación de un grupo COM II.
            $segmento = '';
            $gid = sticpa_pl_link_id($rel);
            if ($gid === '') {
                $gid = sticpa_pl_nvl_first($v, array('ajmcm_grupos_stic_contacts_relationshipsajmcm_grupos_ida'));
            }
            if ($gid === '' && empty($rel->mw)) {
                $gid = sticpa_pl_group_of_relationship($objSCP, (string) $v->id->value);
            }
            if ($gid !== '') {
                $groups = sticpa_pl_groups($objSCP);
                if (isset($groups[$gid]['segmento'])) {
                    $segmento = $groups[$gid]['segmento'];
                }
            }

            // Varias relaciones de coordinación: gana la MÁS AMPLIA. Si alguien
            // coordina el COM II y además la delegación entera, ve la delegación.
            $candidate = array('etapa' => $etapa, 'segmento' => $segmento);
            if ($scope === null) {
                $scope = $candidate;
            } elseif ($candidate['etapa'] === '' && $candidate['segmento'] === '') {
                $scope = $candidate;
            } elseif ($scope['segmento'] !== '' && $candidate['segmento'] === '') {
                $scope = $candidate;
            }
        }
    }

    sticpa_pl_cache_put($cacheKey, array('scope' => $scope), $ttl);
    return $scope;
}

/** Los grupos que entran en el alcance de coordinación. */
function sticpa_pl_scoped_groups($objSCP, $scope)
{
    $groups = sticpa_pl_groups($objSCP);
    if ($scope === null) {
        return $groups;
    }
    $out = array();
    foreach ($groups as $id => $g) {
        if (sticpa_pl_scope_matches($scope, $g)) {
            $out[$id] = $g;
        }
    }
    return $out;
}

/**
 * Los monitores de un conjunto de grupos, sin repetir.
 *
 * Una llamada POR GRUPO, que es la misma que ya usa la pantalla de marcado y
 * está cacheada como estructura: si el monitor acaba de abrir sus grupos, esto
 * no pide nada. Un monitor de dos grupos sale una vez, con los dos grupos
 * anotados, porque en la lista de monitores es una sola persona.
 */
/**
 * El curso escolar de un grupo, convertido en un número que se puede ordenar.
 *
 * `cursos_c` es TEXTO LIBRE en el CRM («4º Primaria», «1º ESO», «2n
 * Batxillerat», «Adultos»…), así que ordenar alfabéticamente pone «1º ESO»
 * antes que «4º Primaria», que es justo al revés de como se lee una lista de
 * grupos. Aquí se traduce a un número: primero primaria por curso, luego la
 * ESO, luego bachillerato, y al final lo que no se reconozca.
 *
 * Se aceptan las formas en castellano y en valenciano porque en el CRM
 * conviven las dos. Lo que no encaje va al final, nunca se pierde.
 */
function sticpa_pl_curso_rank($cursos)
{
    $txt = trim((string) $cursos);
    if ($txt === '') {
        return 9000;   // sin curso: al final, pero antes que lo desconocido
    }

    $norm = function_exists('mb_strtolower') ? mb_strtolower($txt) : strtolower($txt);
    // Sin acentos, para que «Primària» y «Primaria» sean lo mismo.
    $norm = strtr($norm, array('à' => 'a', 'á' => 'a', 'è' => 'e', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ï' => 'i', 'ü' => 'u'));

    $etapas = apply_filters('sticpa_pl_rangos_curso', array(
        'infantil' => 0,
        'primaria' => 100,
        'prim' => 100,
        'eso' => 200,
        'secundaria' => 200,
        'bach' => 300,
        'batxillerat' => 300,
        'bachillerato' => 300,
        'fp' => 350,
        'universi' => 400,
        'adult' => 500,
    ));

    $base = 8000;   // no reconocido: detrás de todo lo que sí lo está
    foreach ($etapas as $aguja => $valor) {
        if (strpos($norm, $aguja) !== false) {
            $base = $valor;
            break;
        }
    }

    $curso = 0;
    if (preg_match('/(\d+)/', $norm, $m)) {
        $curso = (int) $m[1];
    }
    return $base + $curso;
}

/**
 * ¿Es un grupo de Apoyo? En el CRM hay dos —«Monitores Apoyo» y «Apoyo»
 * (código `apoyo`)—, los dos con «pasar lista» apagado: comprobado por MCP el
 * 25/10/2026. No existe ningún grupo de «refuerzo»: es este mismo concepto.
 */
function sticpa_pl_grupo_es_apoyo($nombre)
{
    return stripos((string) $nombre, 'apoyo') !== false;
}

/**
 * ¿Es un monitor sin grupo de Pasar Lista? Los de Apoyo, los de grupos que no
 * pasan lista (Najar, Ruah…) y los nuevos sin grupo. A ellos no se les pasa
 * lista de grupo: la lista semanal los deja «sin marcar» (ver la pantalla de
 * monitores) y se anota solo si han venido.
 */
function sticpa_pl_monitor_sin_grupo_pl($m)
{
    return empty($m['groups']) && !empty($m['rel_sin_grupo']);
}

/**
 * De joven a mayor por fecha de nacimiento; quien no la tiene, al final y por
 * apellido. Ya viene en el mapa de relaciones: ordenar no cuesta ni una llamada.
 */
function sticpa_pl_cmp_joven_a_mayor($a, $b)
{
    $fa = isset($a['birthdate']) ? trim((string) $a['birthdate']) : '';
    $fb = isset($b['birthdate']) ? trim((string) $b['birthdate']) : '';
    if ($fa !== '' && $fb !== '' && $fa !== $fb) {
        return strcmp($fb, $fa);   // AAAA-MM-DD: la más reciente (más joven) primero
    }
    if (($fa === '') !== ($fb === '')) {
        return ($fa === '') ? 1 : -1;
    }
    return sticpa_pl_cmp_person($a, $b);
}

/**
 * Los monitores que ve coordinación: la regla, en UN sitio (lista, ficha y
 * Mis grupos). Los de los grupos de su alcance y, si coordina TODA la
 * delegación, también los que tienen la relación de monitor sin un grupo de la
 * delegación (ver `$sinGrupo` abajo).
 */
function sticpa_pl_coord_monitors($objSCP, $scope)
{
    // Los de Apoyo entran para CUALQUIER alcance (25/10/2026): son de todas las
    // etapas, y cada coordinación quiere tenerlos a mano. Los demás sin grupo
    // de Pasar Lista, solo para quien coordina toda la delegación (abajo).
    $todaLaDelegacion = is_array($scope)
        && (!isset($scope['etapa']) || $scope['etapa'] === '')
        && (!isset($scope['segmento']) || $scope['segmento'] === '');
    return sticpa_pl_monitors_of($objSCP, sticpa_pl_scoped_groups($objSCP, $scope), $todaLaDelegacion);
}

/**
 * `$sinGrupo`: incluir también a quien tiene una relación de monitor VIGENTE de
 * la delegación (la relación ya viene filtrada por `assigned_user_id`) pero sin
 * grupo, o con un grupo que no es de la delegación. Es como llegan los monitores
 * NUEVOS: el 26/09/2026 Mencía Saiz y Ana Pardo tenían su relación de monitor
 * apuntando al comodín «⚠️ Grupo monitoreado - POR DEFINIR!», que no es de
 * ninguna delegación, y no salían en la lista de la reunión de Soñación —que es
 * justo la reunión a la que van los nuevos—. Solo para quien coordina toda la
 * delegación: sin grupo no hay etapa, así que no se sabe de qué coordinador son.
 */
function sticpa_pl_monitors_of($objSCP, $groups, $sinGrupo = false)
{
    // Siempre: sin él no se distingue «Apoyo» (un grupo que no pasa lista) de un
    // grupo real de otra etapa. Sin llamada nueva: `sticpa_pl_scoped_groups()`
    // ya la ha pedido.
    $grupoDeLaDelegacion = sticpa_pl_groups($objSCP);
    // Quien tiene un grupo REAL fuera del alcance: no es «de Apoyo» para esta
    // coordinación aunque además ayude en Apoyo.
    $conGrupoReal = array();
    // UNA pasada por el mapa de relaciones, no una consulta por grupo.
    //
    // Antes esto llamaba a sticpa_pl_group_people() por cada grupo del alcance.
    // Con el mapa caliente eran cero llamadas, sí, pero cada grupo VACÍO caía
    // en el respaldo por grupo: con ~150 grupos en el CRM, decenas de llamadas
    // al CRM para pintar una lista de doce monitores. Ahora el recorrido es
    // local y el coste no depende de cuántos grupos haya.
    $out = array();
    $mapaSirve = false;
    foreach (sticpa_pl_all_relationships($objSCP) as $rel) {
        if ($rel['person']['id'] !== '') {
            $mapaSirve = true;
        }
        if ($rel['role'] !== 'monitor' || $rel['person']['id'] === '') {
            continue;
        }
        $gid = $rel['group_id'];
        if ($gid === '' || !isset($groups[$gid])) {
            // De otro alcance, o sin grupo. Sin grupo DE LA DELEGACIÓN (vacío o
            // un comodín) y con `$sinGrupo`, entra igual, sin etapa ni curso:
            // la pantalla lo pone en «Sin grupo». Si luego aparece otra relación
            // suya con grupo, esa rellena la etapa y el curso.
            $id = $rel['person']['id'];
            $sinGrupoPl = ($gid === '' || !isset($grupoDeLaDelegacion[$gid]));
            if (!$sinGrupoPl) {
                $conGrupoReal[$id] = true;
            }
            $esApoyo = ($sinGrupoPl && $gid !== '' && sticpa_pl_grupo_es_apoyo($rel['group_name']));
            if ($sinGrupoPl && isset($out[$id]) && $esApoyo && empty($out[$id]['groups'])
                && isset($out[$id]['rel_sin_grupo']) && !sticpa_pl_grupo_es_apoyo($out[$id]['grupo_fuera'])) {
                // Ayuda en Apoyo Y tiene otro grupo que no pasa lista: manda Apoyo.
                $out[$id]['grupo_fuera'] = trim(preg_replace('/\s+/', ' ', (string) $rel['group_name']));
            }
            if (($sinGrupo || $esApoyo) && !isset($out[$id]) && $sinGrupoPl) {
                $out[$id] = $rel['person'];
                $out[$id]['groups'] = array();
                $out[$id]['etapa'] = '';
                $out[$id]['etapas'] = array();
                $out[$id]['curso'] = '';
                $out[$id]['rank'] = 99999;
                $out[$id]['grupo'] = '';
                // La relación que hay que colgar de un grupo: la usa «Vincular»
                // en la ficha y en Mis grupos, sin fiarse de un id del POST.
                $out[$id]['rel_sin_grupo'] = $rel['rel_id'];
                // El grupo de verdad que NO entra en Pasar Lista («Monitores
                // Apoyo», con la casilla apagada): se dice cuál, en vez de un
                // «Sin grupo asignado» que no es verdad. El comodín «POR
                // DEFINIR» sí es no tener grupo.
                $fuera = (string) $rel['group_name'];
                $out[$id]['grupo_fuera'] = ($gid !== '' && $fuera !== '' && stripos($fuera, 'por definir') === false)
                    ? trim(preg_replace('/\s+/', ' ', $fuera)) : '';
            }
            continue;
        }
        $id = $rel['person']['id'];
        if (!isset($out[$id])) {
            $out[$id] = $rel['person'];
            $out[$id]['groups'] = array();
            // La etapa y el curso salen del grupo, y sirven para agrupar y
            // ordenar la pantalla. Con varios grupos manda el PRIMERO por
            // curso: un monitor de 4º de primaria y de 2º de la ESO se lee
            // antes con los pequeños, que es donde empieza su sábado.
            $out[$id]['etapa'] = '';
            $out[$id]['etapas'] = array();
            $out[$id]['curso'] = '';
            $out[$id]['rank'] = 99999;
        }
        // Un monitor de dos grupos sale UNA vez con sus dos códigos, y sin
        // repetir el mismo código si tiene dos relaciones con el mismo grupo.
        $code = $groups[$gid]['code'];
        if (!in_array($code, $out[$id]['groups'], true)) {
            $out[$id]['groups'][] = $code;
        }
        // TODAS sus etapas, no solo la principal. Quien lleva un grupo de MIC
        // y otro de COM sale UNA vez —una fila, una marca: dos filas de la
        // misma persona en una lista de marcar es pedir que se contradigan—
        // pero la pantalla necesita saber que también es de la otra, o el
        // coordinador que mira la sección de COM da por hecho que no está.
        $etapaG = isset($groups[$gid]['etapa']) ? (string) $groups[$gid]['etapa'] : '';
        if ($etapaG !== '' && !in_array($etapaG, $out[$id]['etapas'], true)) {
            $out[$id]['etapas'][] = $etapaG;
        }
        $rank = sticpa_pl_curso_rank(isset($groups[$gid]['cursos']) ? $groups[$gid]['cursos'] : '');
        if ($rank < $out[$id]['rank']) {
            $out[$id]['rank'] = $rank;
            $out[$id]['curso'] = isset($groups[$gid]['cursos']) ? (string) $groups[$gid]['cursos'] : '';
            $out[$id]['etapa'] = $etapaG;
            // El código del grupo que manda, para ORDENAR por él: dos monitores
            // del mismo grupo tienen que salir seguidos, que es como se piensan
            // («los de C1») y como se reparten las tareas de un sábado.
            $out[$id]['grupo'] = $code;
        }
    }

    // Con un alcance menor que la delegación, quien solo estaba por Apoyo pero
    // lleva un grupo real de OTRA etapa no es de esta coordinación.
    if (!$sinGrupo) {
        foreach ($out as $id => $m) {
            if (empty($m['groups']) && isset($conGrupoReal[$id])) {
                unset($out[$id]);
            }
        }
    }

    // RESPALDO, con la misma regla que en sticpa_pl_group_people(): solo si el
    // mapa entero viene vacío. Aquí sí se paga el precio por grupo, porque sin
    // monitores coordinación no puede pasar su lista.
    if (empty($out) && !$mapaSirve && !sticpa_pl_collecting()) {
        foreach ($groups as $gid => $g) {
            $people = sticpa_pl_group_people_bulk($objSCP, $gid);
            foreach ($people['monitors'] as $m) {
                if (!isset($out[$m['id']])) {
                    $out[$m['id']] = $m;
                    $out[$m['id']]['groups'] = array();
                    $out[$m['id']]['etapas'] = array();
                    $out[$m['id']]['grupo'] = $g['code'];
                }
                $etapaG = isset($g['etapa']) ? (string) $g['etapa'] : '';
                if ($etapaG !== '' && !in_array($etapaG, $out[$m['id']]['etapas'], true)) {
                    $out[$m['id']]['etapas'][] = $etapaG;
                }
                if (!in_array($g['code'], $out[$m['id']]['groups'], true)) {
                    $out[$m['id']]['groups'][] = $g['code'];
                }
            }
        }
    }

    $out = array_values($out);
    // Por curso primero (los de 4.º antes que los de 5.º) y, a igual curso,
    // alfabético por apellido, que es como se lee una lista de personas.
    /* CURSO → GRUPO → APELLIDO, en ese orden y por ese motivo:
     *
     *   - Por CURSO, porque es como empieza el sábado: los pequeños primero.
     *   - Por GRUPO dentro del curso, para que los DOS o TRES monitores del
     *     mismo grupo salgan SEGUIDOS. Sin esto, con dos grupos del mismo curso
     *     salían intercalados por apellido y no había forma de ver de un
     *     vistazo quién lleva qué.
     *   - Por APELLIDO al final, que es como se lee una lista de personas.
     *
     * Es el mismo orden que recorre el anterior/siguiente de la ficha, así que
     * la lista y las flechas no pueden ir cada una por su lado. */
    usort($out, function ($a, $b) {
        $ra = isset($a['rank']) ? (int) $a['rank'] : 99999;
        $rb = isset($b['rank']) ? (int) $b['rank'] : 99999;
        if ($ra !== $rb) {
            return ($ra < $rb) ? -1 : 1;
        }
        $ga = isset($a['grupo']) ? (string) $a['grupo'] : '';
        $gb = isset($b['grupo']) ? (string) $b['grupo'] : '';
        if ($ga !== $gb) {
            // Natural, no `strcmp`: si no, C10 se cuela entre C1 y C2.
            return strnatcasecmp($ga, $gb);
        }
        return sticpa_pl_cmp_person($a, $b);
    });
    return $out;
}

/**
 * La ficha de un monitor: lo esencial, no el módulo entero.
 *
 * Los nombres salen de pages/single_stic_comunica_monitor.php, que es el
 * formulario donde el propio monitor los rellena, así que están verificados por
 * uso. Se piden explícitamente: sin lista, la API devuelve los ~200 campos.
 */
function sticpa_pl_monitor_fields()
{
    // TODOS en la MISMA llamada. Son cuarenta y pico campos y siguen costando
    // una consulta: lo caro de la API es el viaje, no la columna. Pedir menos
    // aquí no ahorra nada y obliga a una segunda llamada en cuanto la ficha
    // quiere enseñar un dato más.
    //
    // Cada nombre está comprobado contra `get_module_fields` de `Contacts`
    // (revisión del 28/08/2026): un campo que no existe hace que la API
    // devuelva error y la ficha entera se queda en blanco, así que aquí no se
    // suponen nombres. Ver `docs/comunica/PASAR-LISTA-CAMPOS-CRM.md`.
    return array(
        // Identidad y contacto
        'id', 'first_name', 'last_name', 'name',
        'birthdate', 'stic_age_c', 'stic_gender_c',
        'phone_mobile', 'phone_other', 'email1',
        'primary_address_street', 'primary_address_postalcode', 'primary_address_city',
        'stic_identification_type_c', 'stic_identification_number_c',
        'ajmcm_centro_educativo_c', 'ajmcm_numero_persona_c',
        // `do_not_call` NO va con los datos de padrón: si alguien ha pedido que
        // no se le llame, eso se dice ARRIBA, al lado de los botones de llamar.
        'do_not_call',
        // Trayectoria
        'ajmcm_monitor_desde_c', 'ajmcm_monitor_de_c', 'ajmcm_mcm_desde_c',
        'ajmcm_ano_incorporacion_lc_c',
        'ajmcm_nivel_com_c', 'ajmcm_etapa_c', 'ajmcm_panuelo_c',
        // En regla: obligaciones legales y permisos
        'ajmcm_aut_del_sex_c', 'ajmcm_cert_del_sex_c',
        'ajmcm_form_intera_proteccion_c',
        'stic_conduct_code_c', 'stic_confidentiality_agreement_c',
        'ajmcm_vol_acuerdo_c', 'ajmcm_compromiso_c',
        'ajmcm_acepta_lopd_c', 'ajmcm_cesionimagenes_interne_c',
        // Titulaciones y sus archivos
        'ajmcm_premonitores1_c', 'ajmcm_premonitores2_c', 'ajmcm_premonitores_year_c',
        'ajmcm_mat_c', 'ajmcm_mat_year_c', 'ajmcm_mat_file_c',
        'ajmcm_dat_c', 'ajmcm_dat_year_c', 'ajmcm_dat_file_c',
        'ajmcm_fa_c', 'ajmcm_fa_year_c',
        'ajmcm_alimentos_c', 'ajmcm_cert_files_c',
        'ajmcm_formacion_academica_c', 'ajmcm_congreso_monis_c',
    );
}

/** La ficha de un monitor, en una llamada. */
function sticpa_pl_monitor_ficha($objSCP, $contactId)
{
    $contactId = sticpa_pl_safe_id($contactId);
    if ($contactId === '') {
        return null;
    }
    // Por el middleware (paso 1d), por su ruta de lo sensible (lleva el DNI), y
    // solo a quien coordina o acompaña en la delegación.
    $rows = sticpa_pl_mw($objSCP, 'monitorFicha', array('monitor' => $contactId));
    if (is_array($rows)) {
        if (empty($rows)) {
            return null;   // en la recolecta, o la persona no existe
        }
        $v = $rows[0]->name_value_list;
    } else {
        $detail = $objSCP->getRecordDetail($contactId, 'Contacts', sticpa_pl_monitor_fields());
        if (empty($detail->entry_list[0]->name_value_list)) {
            return null;
        }
        $v = $detail->entry_list[0]->name_value_list;
    }

    $out = array();
    foreach (sticpa_pl_monitor_fields() as $f) {
        $out[$f] = isset($v->$f->value) ? (string) $v->$f->value : '';
    }
    if (trim($out['name']) === '') {
        $out['name'] = trim($out['first_name'] . ' ' . $out['last_name']);
    }
    $out['initials'] = sticpa_pl_initials($out['first_name'], $out['last_name'], $out['name']);
    $out['_oculto'] = isset($v->_oculto->value) ? (string) $v->_oculto->value : '';
    return $out;
}

// ---------------------------------------------------------------------------
// Reuniones de programación
// ---------------------------------------------------------------------------

/** El nombre del evento de reuniones del curso. Sin delegación delante. */
function sticpa_pl_reuniones_event_name()
{
    $course = sticpa_pl_course_for();
    return sprintf(
        /* translators: %s: curso escolar, p. ej. 2025-2026 */
        __('Monitores | Reuniones de programación %s', 'sticpa'),
        $course['label']
    );
}

/**
 * ¿Es este nombre el del evento de reuniones de ESTE curso?
 *
 * No se compara el nombre exacto (16/10/2026). El de Castellón se creó a mano
 * como «Monitores | Reuniones de programación CS 2026-2027» —con el código de
 * la delegación, como el resto de sus eventos («COM | Curso 2026-2027 · CS»)—
 * y el exacto no casaba: Reuniones salía vacía con dos reuniones con lista
 * pasada, y crear una habría abierto un segundo evento. Vale el prefijo y el
 * curso, con lo que haya en medio (o detrás). Sin acentos ni mayúsculas.
 */
function sticpa_pl_es_evento_reuniones($nombre)
{
    $norm = function ($t) {
        $t = function_exists('mb_strtolower') ? mb_strtolower((string) $t, 'UTF-8') : strtolower((string) $t);
        $t = strtr($t, array('á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u'));
        return preg_replace('/\s+/', ' ', trim($t));
    };
    $n = $norm($nombre);
    $prefijo = $norm(sprintf(__('Monitores | Reuniones de programación %s', 'sticpa'), ''));
    $course = sticpa_pl_course_for();
    return $n !== ''
        && strpos($n, $prefijo) === 0
        && strpos($n, $norm($course['label'])) !== false;
}

/**
 * El evento de reuniones de la delegación, creándolo si no existe.
 *
 * Se crea desde aquí a propósito: son 3-4 reuniones al año y crear el evento a
 * mano cada septiembre es una cosa más que recordar. `$create = false` para solo
 * mirar, que es lo que hacen las pantallas que solo listan.
 */
function sticpa_pl_reuniones_event($objSCP, $create = false)
{
    $deleg = sticpa_pl_delegation($objSCP);
    if (!$deleg) {
        return null;
    }
    $name = sticpa_pl_reuniones_event_name();
    $cacheKey = sticpa_pl_cache_key('evreu', $objSCP);
    $ttl = sticpa_pl_ttl_structure();

    if ($ttl > 0) {
        $cached = get_transient($cacheKey);
        if (is_array($cached) && !empty($cached['id'])) {
            return $cached;
        }
    }

    // Del cargador común de eventos: cero consultas propias. Antes esto pedía
    // `stic_Events` otra vez, con dos columnas menos, para leer la misma tabla.
    $found = null;
    foreach (sticpa_pl_events_raw($objSCP) as $ev) {
        if ($ev['id'] !== '' && sticpa_pl_es_evento_reuniones($ev['name'])) {
            // El exacto gana; uno con el código de la delegación también vale.
            if ($found === null || $ev['name'] === $name) {
                $found = array('id' => $ev['id'], 'name' => (string) $ev['name']);
            }
            if ($ev['name'] === $name) {
                break;
            }
        }
    }

    if ($found === null && $create) {
        $id = $objSCP->set_entry('stic_Events', array(
            'name' => $name,
            'assigned_user_id' => $deleg,
        ));
        if ($id) {
            $found = array('id' => $id, 'name' => $name);
        }
    }

    if ($found !== null) {
        sticpa_pl_cache_put($cacheKey, $found, $ttl);
    }
    return $found;
}

/**
 * Crea una reunión: una sesión del evento de reuniones.
 *
 * Nombre, fecha y duración, que es lo que se puede teclear de pie en cinco
 * segundos. La fecha va en hora LOCAL con formato `Y-m-d H:i:s`: mandarla en ISO
 * con desplazamiento hace que la API la ignore y ponga la hora actual (está
 * comprobado, y es el tipo de fallo que no avisa).
 */
function sticpa_pl_create_reunion($objSCP, $name, $date, $time, $hours)
{
    if (!sticpa_pl_is_coordinator($objSCP)) {
        return null;
    }
    $name = trim((string) $name);
    $date = trim((string) $date);
    if ($name === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return null;
    }
    $time = preg_match('/^\d{2}:\d{2}$/', (string) $time) ? $time : '19:00';
    $hours = (float) $hours;
    if ($hours <= 0 || $hours > 12) {
        $hours = 1.5;
    }

    $event = sticpa_pl_reuniones_event($objSCP, true);
    if ($event === null) {
        return null;
    }

    $startTs = strtotime($date . ' ' . $time);
    if (!$startTs) {
        return null;
    }
    $endTs = $startTs + (int) round($hours * HOUR_IN_SECONDS);

    $id = $objSCP->set_entry('stic_Sessions', array(
        'name' => $name,
        'start_date' => date('Y-m-d H:i:s', $startTs),
        'end_date' => date('Y-m-d H:i:s', $endTs),
        'assigned_user_id' => sticpa_pl_delegation($objSCP),
    ));
    if (!$id) {
        return null;
    }
    $objSCP->set_relationship('stic_Sessions', $id, 'stic_sessions_stic_events', array($event['id']));

    sticpa_pl_flush($objSCP, 'all');
    return array('id' => $id, 'name' => $name, 'start' => $startTs, 'end' => $endTs);
}

/**
 * Las marcas EFECTIVAS de la lista de monitores: el que no está marcado se
 * guarda como «vino», que es una afirmación y no un hueco. Menos un `opcional`
 * (sin grupo de Pasar Lista: Apoyo, Najar, Ruah…), al que no se espera: sin
 * marca no se escribe nada ni cuenta en los números.
 */
function sticpa_pl_monitors_efectivas($monitors, $marks)
{
    $efectivas = array();
    foreach ((array) $monitors as $m) {
        $marcado = (isset($marks[$m['id']]) && sticpa_pl_is_state($marks[$m['id']]));
        if (!$marcado && !empty($m['opcional'])) {
            continue;
        }
        $efectivas[$m['id']] = $marcado ? $marks[$m['id']] : 'yes';
    }
    return $efectivas;
}

/**
 * Guarda la lista de MONITORES de una sesión.
 *
 * Diferencia clave con la de participantes: aquí se escribe `yes` EXPLÍCITO
 * para todos los que no vengan marcados como falta. Se asume que los monitores
 * vienen siempre, así que el verde es un dato afirmado por coordinación, no un
 * hueco — y si se dejara vacío, el porcentaje del monitor saldría a cero
 * habiendo venido a todo.
 *
 * `$regMap` va POR REFERENCIA: la pantalla relee después con él, y tiene que
 * conocer las inscripciones que se crean aquí (ver `..._ensure_registrations`).
 *
 * `$notes` son los motivos (monitor => texto), que van a `description` de la
 * asistencia igual que en la lista de los chavales. En los monitores importan
 * más —una falta a una reunión de programación se habla—, y hasta el
 * 26/09/2026 la hoja los dejaba escribir y esta función los tiraba.
 */
function sticpa_pl_save_monitors($objSCP, $sessionId, $monitors, $marks, &$regMap = array(), $eventId = '', $sessionStart = 0, $notes = array())
{
    $sessionId = (string) $sessionId;
    $result = array(
        'saved' => 0, 'failed' => 0, 'lista_id' => '',
        'counts' => array('yes' => 0, 'no' => 0),
        'errors' => array(),
        // Lo que se ha intentado escribir, para que la pantalla pueda releer el
        // CRM y comprobar que está. En monitores no coincide con lo marcado: el
        // que no está marcado se guarda como «vino», que aquí es una afirmación.
        'written' => array(),
    );
    if ($sessionId === '') {
        return $result;
    }

    $states = sticpa_pl_states();
    $existing = sticpa_pl_session_attendances($objSCP, $sessionId, $regMap);

    $efectivas = sticpa_pl_monitors_efectivas($monitors, $marks);
    foreach ($efectivas as $monitorId => $key) {
        if ($states[$key]['counts']) {
            $result['counts']['yes']++;
        } else {
            $result['counts']['no']++;
        }
        $result['written'][$monitorId] = $key;
    }

    // AQUÍ ESTABA LA FÁBRICA DE «Unknown - Unknown».
    //
    // Los monitores casi nunca están inscritos al evento, así que crear la
    // asistencia es el camino normal, no la excepción. Y creaba una asistencia
    // huérfana: sin inscripción detrás no tiene nombre, no tiene fecha, el CRM
    // no la cuenta y NO SE PUEDE VOLVER A ENCONTRAR. Ahora se le crea la
    // inscripción que le falta (solo la primera vez) y la asistencia nace bien
    // atada. Y todo en tandas: ver `sticpa_pl_write_attendances()`.
    // ---------------------------------------------------------------------
    // La lista de monitores de la sesión.
    // ---------------------------------------------------------------------
    // Antes esto no se escribía: se guardaban las asistencias y no quedaba
    // constancia de que la lista se hubiera pasado. `ajmcm_tipo_c` existe
    // justo para esto —`monitores` frente a `participantes`— y el plugin
    // tenía el mapa de valores sin que nadie lo llamara.
    //
    // NO lleva grupo, a diferencia de la de participantes: el alcance de
    // coordinación es la etapa, no un grupo. Ver el aviso de
    // `sticpa_pl_all_listas_monitores()` sobre qué pasa si dos etapas
    // comparten evento.
    //
    // SE PREPARA ANTES de escribir las asistencias, y viaja CON ellas: los
    // números salen de las marcas, no de lo escrito. Antes eran dos esperas
    // más al final —crearla, y después enlazarla— (26/09/2026).
    $estados = sticpa_pl_lista_estados();
    $tipos = sticpa_pl_lista_tipos();
    $existentes = sticpa_pl_all_listas_monitores($objSCP);
    $lista = isset($existentes[$sessionId]) ? $existentes[$sessionId] : null;

    $payload = array(
        'estado' => $estados['pasada'],
        'ajmcm_tipo_c' => $tipos['monitores'],
        'pasada_el' => date('Y-m-d H:i:s', sticpa_pl_now()),
        'n_asistieron' => $result['counts']['yes'],
        'n_faltaron' => $result['counts']['no'],
        'assigned_user_id' => sticpa_pl_delegation($objSCP),
    );
    $enlacesLista = sticpa_pl_lista_enlaces_de($sessionId, '');
    if ($lista !== null) {
        $payload['id'] = $lista['id'];
    } else {
        // Nueva: sus enlaces TAMBIÉN en el propio registro (§3.1-bis), y los
        // `set_relationship` de siempre detrás, en la tanda de la comprobación.
        foreach ($enlacesLista as $e) {
            if ($e[0] === 'lis_listas_stic_sessions') {
                $payload['lis_listas_stic_sessionsstic_sessions_ida'] = $e[1];
            } elseif ($e[0] === 'lis_listas_contacts') {
                $payload['lis_listas_contactscontacts_ida'] = $e[1];
            }
        }
    }

    $listaId = null;
    $listaError = '';
    $escribirLista = function () use ($objSCP, $payload, &$listaId, &$listaError) {
        $id = $objSCP->set_entry('LIS_listas', $payload);
        if (!sticpa_pl_collecting()) {
            $listaId = $id ? $id : null;
            $listaError = $id ? '' : sticpa_pl_crm_error($objSCP);
        }
    };
    $enlaces = array('failed' => 0, 'errors' => array());
    $enlazarLista = null;
    if ($lista === null) {
        $enlazarLista = function () use ($objSCP, &$listaId, $enlacesLista, &$enlaces) {
            if (!$listaId) {
                return;   // si no se ha creado, no hay nada que enlazar
            }
            $fn = sticpa_pl_lista_enlaces_fn($objSCP, $listaId, $enlacesLista, $enlaces);
            $fn();
        };
    }

    $escritas = sticpa_pl_write_attendances(
        $objSCP,
        $sessionId,
        $efectivas,
        $existing,
        $regMap,
        $eventId,
        $sessionStart,
        (array) $notes,
        $escribirLista,
        $enlazarLista
    );
    foreach ($efectivas as $monitorId => $key) {
        $res = isset($escritas[$monitorId]) ? $escritas[$monitorId] : null;
        if (is_array($res) && $res['ok']) {
            $result['saved']++;
            continue;
        }
        $result['failed']++;
        if (is_array($res) && !empty($res['error'])) {
            $result['errors'][] = $res['error'];
        }
        unset($result['written'][$monitorId]);   // no se ha escrito: no se afirma
    }

    // La lista ya se ha escrito con las asistencias: aquí solo se recoge.
    if ($lista !== null) {
        if (!$listaId) {
            $result['failed']++;
            $result['errors'][] = array(
                'paso' => 'lista_actualizar',
                'id' => $lista['id'],
                'error' => $listaError,
            );
        }
        $result['lista_id'] = $listaId ? $listaId : $lista['id'];
    } else {
        if (!$listaId) {
            $result['failed']++;
            $result['errors'][] = array(
                'paso' => 'lista_crear',
                'id' => '',
                'error' => $listaError,
            );
        } else {
            $result['failed'] += $enlaces['failed'];
            $result['errors'] = array_merge($result['errors'], $enlaces['errors']);
        }
        $result['lista_id'] = $listaId ? $listaId : '';
    }

    sticpa_pl_flush($objSCP, 'state');
    return $result;
}

// ===========================================================================
// SEGUIMIENTOS DE MONITORES — stic_FollowUps
// ---------------------------------------------------------------------------
// Diseño y por qué este módulo: docs/comunica/PASAR-LISTA-SEGUIMIENTOS.md
// ===========================================================================

/**
 * ENCENDIDO Y VERIFICADO. El acceso del usuario de la API a `stic_FollowUps`
 * está dado, y los nombres de `sticpa_pl_seg_map()` están comprobados contra la
 * instancia con `get_module_fields` — el único que no coincidía con la
 * convención documentada era la fecha (`start_date`, no `date_start`), y ya está
 * corregido. Si algún día cambiara, se arregla SIN TOCAR CÓDIGO con el filtro
 * `sticpa_pl_seg_map`. Y si hay que apagarlo:
 *
 *     add_filter('sticpa_pl_seguimientos_enabled', '__return_false');
 */
function sticpa_pl_seguimientos_enabled()
{
    return (bool) apply_filters('sticpa_pl_seguimientos_enabled', true);
}

/**
 * TODOS los nombres técnicos del módulo, en un solo sitio.
 *
 * Están juntos a propósito: así corregir uno es cambiar un filtro en vez de
 * buscar por seis archivos.
 *
 * ✅ **Verificado por MCP el 10/09/2026**, que era lo que faltaba: el usuario de
 * la API **sí** tiene acceso a `stic_FollowUps` (antes contestaba «The API user
 * does not have access to this module»), el listado funciona, y los cinco
 * nombres de aquí existen tal cual —`name`, `description`, `type`,
 * `start_date` y el enlace `stic_followups_contacts`—.
 *
 * ⚠️ Lo que NO se ha podido comprobar son las claves de los TIPOS
 * (`sticpa_pl_seg_type_keys`): el MCP no devuelve las opciones de los `enum`.
 * La API tampoco las valida, así que si `mcm_incidencia` y compañía no están
 * dadas de alta en el desplegable del CRM, esto guarda igual y en SuiteCRM se
 * lee la clave en crudo.
 */
function sticpa_pl_seg_map()
{
    return apply_filters('sticpa_pl_seg_map', array(
        'module' => 'stic_FollowUps',
        'link_contacts' => 'stic_followups_contacts',
        'f_name' => 'name',
        'f_text' => 'description',
        'f_type' => 'type',
        'f_date' => 'start_date',
        'f_status' => 'status',
    ));
}

/**
 * Las claves internas de nuestros tres tipos dentro de la lista de Seguimientos.
 *
 * Con prefijo `mcm_` para no chocar con los tipos que la entidad ya use en
 * Seguimientos para otras cosas: es un módulo compartido, no nuestro.
 */
function sticpa_pl_seg_type_keys()
{
    return apply_filters('sticpa_pl_seg_type_keys', array(
        'incidencia' => 'mcm_incidencia',
        'valoracion' => 'mcm_valoracion',
        'acompanamiento' => 'mcm_acompanamiento',
    ));
}

/** De la clave del CRM a la nuestra. Lo que no reconozcamos no se enseña. */
function sticpa_pl_seg_type_from_crm($raw)
{
    $raw = trim((string) $raw);
    foreach (sticpa_pl_seg_type_keys() as $ours => $theirs) {
        if ($raw === $theirs) {
            return $ours;
        }
    }
    return '';
}

/**
 * ¿Acompaña el usuario conectado?
 *
 * Mismo sitio y misma mecánica que coordinación: una relación
 * `acompanamiento_mic_com` vigente. Coordinar y acompañar NO son jerárquicos:
 * quien hace las dos cosas ve la unión, y quien solo coordina no ve
 * acompañamiento aunque coordine la delegación entera.
 */
function sticpa_pl_is_acompanante($objSCP)
{
    $userId = isset($_SESSION['scp_user_id']) ? $_SESSION['scp_user_id'] : '';
    if (!$userId) {
        return false;
    }

    $cacheKey = sticpa_pl_cache_key('acomp2', $objSCP, $userId);
    $ttl = sticpa_pl_ttl_structure();
    if ($ttl > 0) {
        $cached = get_transient($cacheKey);
        if (is_array($cached) && array_key_exists('is', $cached)) {
            return (bool) apply_filters('sticpa_pl_is_acompanante', $cached['is'], $objSCP);
        }
    }

    // El MISMO cargador que usa `sticpa_pl_coord_scope()`: una consulta para las
    // dos preguntas. Aquí sobran tres de los campos que trae; sobrar no cuesta
    // nada y un viaje al CRM sí.
    $rels = sticpa_pl_mis_rels($objSCP, $userId);

    $is = false;
    $now = sticpa_pl_now();
    if (is_array($rels)) {
        foreach ($rels as $rel) {
            $v = isset($rel->name_value_list) ? $rel->name_value_list : null;
            if (!$v) {
                continue;
            }
            $type = isset($v->relationship_type->value)
                ? (function_exists('mb_strtolower')
                    ? mb_strtolower((string) $v->relationship_type->value, 'UTF-8')
                    : strtolower((string) $v->relationship_type->value))
                : '';
            // Tolerante con la ñ y con los acentos, que en una clave interna
            // pueden estar de las dos formas.
            if ($type === '' || (strpos($type, 'acompan') === false && strpos($type, 'acompañ') === false)) {
                continue;
            }
            if (!sticpa_pl_rel_en_mi_delegacion($objSCP, $v)) {
                continue;
            }
            $end = isset($v->end_date->value) ? trim((string) $v->end_date->value) : '';
            if ($end !== '') {
                $endTs = strtotime($end . ' 23:59:59');
                if ($endTs && $endTs < $now) {
                    continue;
                }
            }
            $is = true;
            break;
        }
    }

    sticpa_pl_cache_put($cacheKey, array('is' => $is), $ttl);
    return (bool) apply_filters('sticpa_pl_is_acompanante', $is, $objSCP);
}

/**
 * Los seguimientos de un monitor que ESTE usuario puede leer.
 *
 * Dos cierres: la consulta ya no tiene sentido si no hay ningún tipo permitido
 * (se devuelve vacío sin llamar al CRM), y lo que vuelve pasa otra vez por
 * sticpa_pl_seg_filter(). Redundante a propósito — el coste de un fallo aquí no
 * es un dato de más.
 */
function sticpa_pl_seguimientos($objSCP, $monitorId, $roles)
{
    if (!sticpa_pl_seguimientos_enabled()) {
        return array();
    }
    $monitorId = sticpa_pl_safe_id($monitorId);
    if ($monitorId === '' || empty($roles)) {
        return array();
    }
    $allowed = sticpa_pl_seg_readable($roles);
    if (empty($allowed)) {
        return array();      // ni se pregunta
    }

    $map = sticpa_pl_seg_map();
    // Por el middleware (paso 1d), que filtra por delegación y por tipo según la
    // matriz de privacidad. Solo con las claves de siempre, que son las que conoce.
    $deSiempre = ($map['module'] === 'stic_FollowUps' && sticpa_pl_seg_type_keys() === array(
        'incidencia' => 'mcm_incidencia', 'valoracion' => 'mcm_valoracion', 'acompanamiento' => 'mcm_acompanamiento',
    ));
    $rows = $deSiempre ? sticpa_pl_mw($objSCP, 'seguimientos', array('monitor' => $monitorId)) : null;
    $porMw = is_array($rows);
    if (!$porMw) {
        $rows = $objSCP->getRelatedElementsForLoggedUser(array(
            'module_name' => 'Contacts',
            'module_id' => $monitorId,
            'link_field_name' => $map['link_contacts'],
            'related_fields' => array('id', $map['f_name'], $map['f_text'], $map['f_type'], $map['f_date'], $map['f_status'], 'assigned_user_name', 'date_entered'),
            'related_module_link_name_to_fields_array' => array(),
            'deleted' => 0, 'order_by' => '', 'offset' => 0, 'limit' => 0,
        ));
    }

    $out = array();
    if (is_array($rows)) {
        foreach ($rows as $row) {
            $v = isset($row->name_value_list) ? $row->name_value_list : null;
            if (!$v || empty($v->id->value)) {
                continue;
            }
            $rawType = isset($v->{$map['f_type']}->value) ? (string) $v->{$map['f_type']}->value : '';
            $tipo = sticpa_pl_seg_type_from_crm($rawType);
            if ($tipo === '') {
                continue;    // un tipo que no conocemos NO se enseña
            }
            // Citas de la app que aún no han pasado o que no se hicieron: no son
            // seguimientos. El middleware ya las quita (`NOT_HELD`); por la API, aquí.
            $status = isset($v->{$map['f_status']}->value) ? (string) $v->{$map['f_status']}->value : '';
            if ($status === 'planned' || $status === 'not_done') {
                continue;
            }
            $date = isset($v->{$map['f_date']}->value) ? (string) $v->{$map['f_date']}->value : '';
            if ($date === '' && isset($v->date_entered->value)) {
                $date = (string) $v->date_entered->value;
            }
            $out[] = array(
                'id' => $v->id->value,
                'tipo' => $tipo,
                'titulo' => isset($v->{$map['f_name']}->value) ? (string) $v->{$map['f_name']}->value : '',
                'texto' => isset($v->{$map['f_text']}->value) ? (string) $v->{$map['f_text']}->value : '',
                'ts' => sticpa_pl_ts($date),
                'autor' => isset($v->assigned_user_name->value) ? (string) $v->assigned_user_name->value : '',
            );
        }
    }

    // Segundo cierre, sobre lo que ha vuelto. Por el middleware, qué tipos lee
    // cada papel lo dice la matriz de la delegación —puede abrir a coordinación
    // las notas de acompañamiento—: aquí solo se comprueba que no son las suyas.
    $viewer = isset($_SESSION['scp_user_id']) ? (string) $_SESSION['scp_user_id'] : '';
    $out = sticpa_pl_seg_filter($out, $porMw ? array('coordinacion', 'acompanamiento') : $roles, $viewer, $monitorId);

    // De más reciente a más antiguo: lo de la semana pasada es lo que se busca.
    usort($out, 'sticpa_pl_cmp_seg');
    return $out;
}

/** Orden de seguimientos: el más reciente primero. */
function sticpa_pl_cmp_seg($a, $b)
{
    $x = isset($a['ts']) ? (int) $a['ts'] : 0;
    $y = isset($b['ts']) ? (int) $b['ts'] : 0;
    if ($x === $y) {
        return 0;
    }
    return ($x > $y) ? -1 : 1;
}

/**
 * Crea un seguimiento.
 *
 * Comprueba el permiso de ESCRITURA del tipo concreto, no solo que el usuario
 * tenga algún papel: coordinación no puede escribir acompañamiento aunque pueda
 * escribir incidencias, y una pantalla que no pinta una opción no impide un POST.
 */
function sticpa_pl_create_seguimiento($objSCP, $monitorId, $tipo, $texto, $date, $roles)
{
    if (!sticpa_pl_seguimientos_enabled()) {
        return false;
    }
    $monitorId = sticpa_pl_safe_id($monitorId);
    $tipo = (string) $tipo;
    $texto = trim((string) $texto);

    if ($monitorId === '' || $texto === '') {
        return false;
    }
    if (!in_array($tipo, sticpa_pl_seg_writable($roles), true)) {
        return false;
    }
    // Sobre uno mismo tampoco se escribe: si no se puede leer, escribir un
    // seguimiento propio solo serviría para dejarlo invisible.
    $viewer = isset($_SESSION['scp_user_id']) ? (string) $_SESSION['scp_user_id'] : '';
    if ($viewer !== '' && $viewer === $monitorId) {
        return false;
    }

    $keys = sticpa_pl_seg_type_keys();
    $map = sticpa_pl_seg_map();
    $tipos = sticpa_pl_seg_tipos();

    $ts = strtotime((string) $date . ' 12:00:00');
    if (!$ts) {
        $ts = sticpa_pl_now();
    }

    $payload = array(
        // El título lo pone el sistema: quien escribe teclea el texto, no un
        // asunto. Un campo más es un campo que se deja vacío.
        $map['f_name'] => $tipos[$tipo]['label'] . ' · ' . date('Y-m-d', $ts),
        $map['f_type'] => $keys[$tipo],
        $map['f_text'] => $texto,
        $map['f_date'] => date('Y-m-d H:i:s', $ts),
        'assigned_user_id' => sticpa_pl_delegation($objSCP),
    );

    $id = $objSCP->set_entry($map['module'], $payload);
    if (!$id) {
        return false;
    }
    $objSCP->set_relationship($map['module'], $id, $map['link_contacts'], array($monitorId));
    sticpa_pl_flush($objSCP, 'state');
    return true;
}

// ---------------------------------------------------------------------------
// Los grupos de un monitor: los de hoy y los de antes
// ---------------------------------------------------------------------------

/**
 * El índice de relaciones por grupo y curso, para no recorrer el mapa N veces.
 *
 * Devuelve grupo => curso => array de filas de relación. Se calcula una vez por
 * petición sobre el mapa que YA está en memoria: cero llamadas al CRM. Es lo
 * que permite contestar «¿quién más era monitor de ese grupo en 2024-2025?» sin
 * preguntárselo al CRM una vez por grupo y curso, que es exactamente el 1+N que
 * costó la pantalla de monitores.
 */
function sticpa_pl_rels_por_grupo_curso($objSCP)
{
    // El memo va por DELEGACIÓN, no suelto: el calentador nocturno recorre
    // varias delegaciones en el mismo proceso, y un estático global le daría a
    // la segunda el índice de la primera. Y no se memoriza durante la recolecta
    // en paralelo, donde los cargadores salen vacíos a propósito.
    static $memo = array();
    $deleg = (string) sticpa_pl_delegation($objSCP);
    if (isset($memo[$deleg])) {
        return $memo[$deleg];
    }

    $index = array();
    foreach (sticpa_pl_all_relationships_raw($objSCP) as $rel) {
        $gid = (string) $rel['group_id'];
        if ($gid === '') {
            continue;
        }
        foreach ((array) $rel['cursos'] as $curso) {
            $index[$gid][$curso][] = $rel;
        }
    }

    if (!sticpa_pl_collecting()) {
        $memo[$deleg] = $index;
    }
    return $index;
}

/**
 * Lo que se sabe de un grupo sin pagar ni una llamada.
 *
 * El código y el nombre salen del mapa de grupos si el grupo sigue en Pasar
 * Lista, y del nombre que trae la propia relación si no (un grupo histórico, o
 * uno sin la casilla marcada: existe, y esconderlo dejaría el histórico lleno
 * de huecos sin explicación).
 *
 * Los recuentos se calculan del mapa de relaciones —viven, son de hoy— y no del
 * recuento nocturno del grupo, que puede ser de anteayer.
 */
function sticpa_pl_grupo_info($objSCP, $groupId, $groupName = '', $curso = '')
{
    // El mapa de grupos, una vez por delegación y petición: el histórico llama
    // aquí una vez por grupo y curso, y cada llamada leía su transient.
    static $mapa = array();
    $deleg = (string) sticpa_pl_delegation($objSCP);
    if (!isset($mapa[$deleg]) || sticpa_pl_collecting()) {
        $cargado = sticpa_pl_groups($objSCP);
        if (sticpa_pl_collecting()) {
            $groups = $cargado;
        } else {
            $mapa[$deleg] = $cargado;
            $groups = $mapa[$deleg];
        }
    } else {
        $groups = $mapa[$deleg];
    }
    $g = isset($groups[$groupId]) ? $groups[$groupId] : null;

    $label = ($g !== null)
        ? array('code' => $g['code'], 'name' => $g['name'])
        : sticpa_pl_group_label('', $groupName);

    $out = array(
        'id' => (string) $groupId,
        'code' => $label['code'],
        'name' => $label['name'],
        'cursos' => ($g !== null) ? $g['cursos'] : '',
        'etapa' => ($g !== null) ? $g['etapa'] : '',
        'en_pasar_lista' => ($g !== null),
        'monitores' => array(),
        'n_participantes' => 0,
        'n_monitores' => 0,
    );

    $index = sticpa_pl_rels_por_grupo_curso($objSCP);
    // Sin curso, el de hoy: es lo que se quiere en la tarjeta del grupo actual.
    if ($curso === '') {
        $hoy = sticpa_pl_course_for();
        $curso = $hoy['label'];
    }
    $filas = isset($index[$groupId][$curso]) ? $index[$groupId][$curso] : array();

    $vistos = array();
    foreach ($filas as $rel) {
        $pid = (string) $rel['person']['id'];
        if ($pid === '' || isset($vistos[$rel['role'] . '|' . $pid])) {
            continue;   // dos relaciones de la misma persona no son dos personas
        }
        $vistos[$rel['role'] . '|' . $pid] = true;
        if ($rel['role'] === 'monitor') {
            $out['n_monitores']++;
            $out['monitores'][] = $rel['person'];
        } else {
            $out['n_participantes']++;
        }
    }
    usort($out['monitores'], 'sticpa_pl_cmp_person');
    return $out;
}

/**
 * Los grupos de un monitor HOY: el que lleva y el suyo.
 *
 * Son dos cosas distintas y la ficha las separa:
 *   - `monitor`: los grupos de los que es monitor/a. Puede haber varios.
 *   - `suyo`: su grupo COM-LC, el de la relación `grupo`, donde es uno más.
 *     Todos los monitores tienen uno, y es el que casi nadie mira porque en el
 *     CRM está en otra pestaña.
 *
 * Cero llamadas: todo sale del mapa de relaciones y del de grupos, que la
 * pantalla ya tiene cargados.
 */
function sticpa_pl_monitor_grupos($objSCP, $monitorId)
{
    $monitorId = (string) $monitorId;
    $out = array();
    if ($monitorId === '') {
        return $out;
    }

    foreach (sticpa_pl_all_relationships($objSCP) as $rel) {
        if ((string) $rel['person']['id'] !== $monitorId || $rel['group_id'] === '') {
            continue;
        }
        // `grupo` es la relación de pertenencia (COM-LC); `participante_mic_com`
        // es la de un menor y en un monitor no debería aparecer, pero si
        // aparece se trata igual: pertenece.
        $papel = ($rel['role'] === 'monitor') ? 'monitor' : 'suyo';
        $clave = $papel . '|' . $rel['group_id'];
        if (isset($out[$clave])) {
            continue;
        }
        $info = sticpa_pl_grupo_info($objSCP, $rel['group_id'], $rel['group_name']);
        $info['papel'] = $papel;
        $info['desde'] = (int) $rel['start'];
        // De la lista de monitores del grupo se quita a la propia persona: la
        // línea dice «con quién», y uno no está con uno mismo.
        $info['companeros'] = array();
        foreach ($info['monitores'] as $m) {
            if ((string) $m['id'] !== $monitorId) {
                $info['companeros'][] = $m;
            }
        }
        $out[$clave] = $info;
    }

    // Primero los que lleva —es la razón de abrir la ficha— y después el suyo.
    $orden = array();
    foreach (array('monitor', 'suyo') as $papel) {
        foreach ($out as $clave => $info) {
            if ($info['papel'] === $papel) {
                $orden[] = $info;
            }
        }
    }
    return $orden;
}

/**
 * Por dónde ha pasado: sus grupos curso a curso, del más reciente al primero.
 *
 * Esto es lo que el CRM no enseña de un vistazo y hay que reconstruir abriendo
 * relaciones una a una. Sale entero del mapa de relaciones —vigentes y
 * terminadas— sin una sola llamada extra, porque las terminadas ya vienen en la
 * misma consulta (ver `sticpa_pl_all_relationships_raw()`).
 *
 * De cada curso se dice también con QUIÉN estaba, que es la mitad de la memoria
 * de un monitor: «el año de 4.º con Jorge».
 *
 * SOLO las relaciones de MONITOR. La de pertenencia (`grupo` COM-LC) dura años
 * seguidos y saldría repetida en cada curso desde 2022 —cuatro entradas
 * idénticas— sepultando lo único que se viene a leer aquí, que es por qué
 * grupos ha pasado. Dónde pertenece ya lo dice, y mejor, la sección «Sus
 * grupos», con su fecha de inicio.
 *
 * @return array de array('curso', 'actual', 'grupos' => [...]).
 */
function sticpa_pl_monitor_historico($objSCP, $monitorId)
{
    $monitorId = (string) $monitorId;
    if ($monitorId === '') {
        return array();
    }
    $hoy = sticpa_pl_course_for();

    $porCurso = array();
    foreach (sticpa_pl_all_relationships_raw($objSCP) as $rel) {
        if ((string) $rel['person']['id'] !== $monitorId || $rel['group_id'] === ''
            || $rel['role'] !== 'monitor') {
            continue;
        }
        $papel = 'monitor';
        foreach ((array) $rel['cursos'] as $curso) {
            $clave = $papel . '|' . $rel['group_id'];
            if (isset($porCurso[$curso][$clave])) {
                continue;
            }
            $info = sticpa_pl_grupo_info($objSCP, $rel['group_id'], $rel['group_name'], $curso);
            $info['papel'] = $papel;
            $info['companeros'] = array();
            foreach ($info['monitores'] as $m) {
                if ((string) $m['id'] !== $monitorId) {
                    $info['companeros'][] = $m;
                }
            }
            $porCurso[$curso][$clave] = $info;
        }
    }

    // Del curso más reciente al más antiguo: la pregunta es «¿y antes?», y se
    // lee hacia atrás desde donde estamos.
    krsort($porCurso);

    $out = array();
    foreach ($porCurso as $curso => $grupos) {
        $lista = array_values($grupos);
        // Dentro de un curso, primero el grupo que llevaba.
        usort($lista, function ($a, $b) {
            if ($a['papel'] !== $b['papel']) {
                return ($a['papel'] === 'monitor') ? -1 : 1;
            }
            return strcasecmp($a['code'], $b['code']);
        });
        $out[] = array(
            'curso' => (string) $curso,
            'actual' => ((string) $curso === $hoy['label']),
            'grupos' => $lista,
        );
    }
    return $out;
}

// ---------------------------------------------------------------------------
// El seguimiento de un monitor: sesiones, reuniones y listas
// ---------------------------------------------------------------------------

/**
 * Cómo va un monitor este curso, en tres pistas separadas.
 *
 * Separadas y NO promediadas, que es la decisión de diseño de este bloque
 * (plan 038 §1): las reuniones de programación son tres o cuatro al año, así
 * que faltar a una pesa muchísimo más que faltar a un sábado. Un número que
 * junte las dos cosas esconde justo lo que coordinación viene a mirar.
 *
 * Coste: CERO consultas por grupo y como mucho dos por persona —sus asistencias
 * a las sesiones y a las reuniones—, y las dos van en la misma tanda paralela.
 * Todo lo demás (sesiones, inscripciones, listas, relaciones) sale de
 * cargadores de colección que la pantalla ya tenía cargados.
 *
 * @param array|null $event    el evento de sesiones semanales de su etapa.
 * @param array|null $reunion  el evento de reuniones de programación.
 * @param array      $grupos   lo que devuelve `sticpa_pl_monitor_grupos()`.
 * @param array      $eventos  los eventos de sesiones por etapa (`sticpa_pl_etapa_events()`).
 *                             Cada grupo mira las listas en las sesiones de SU etapa (31/10/2026).
 */
function sticpa_pl_seguimiento_monitor($objSCP, $monitorId, $event, $reunion, $grupos, $eventos = array())
{
    $monitorId = (string) $monitorId;
    $out = array(
        'sesiones' => null,
        'reuniones' => null,
        'listas' => array(),
    );
    if ($monitorId === '') {
        return $out;
    }

    $regSes = false;
    $regReu = false;
    $sesiones = array();
    $mapSes = array();
    $mapReu = array();
    $reuSesiones = array();

    if (is_array($event) && !empty($event['id'])) {
        $sesiones = sticpa_pl_event_sessions($objSCP, $event['id']);
        $mapSes = sticpa_pl_event_registrations($objSCP, $event['id']);
        $regSes = array_search($monitorId, $mapSes, true);
    }
    if (is_array($reunion) && !empty($reunion['id'])) {
        $reuSesiones = sticpa_pl_event_sessions($objSCP, $reunion['id']);
        $mapReu = sticpa_pl_event_registrations($objSCP, $reunion['id']);
        $regReu = array_search($monitorId, $mapReu, true);
    }

    // Las dos lecturas de asistencias, juntas. Se salta durante la recolecta:
    // ahí los cargadores corren sin CRM y una tanda dentro de otra no tiene
    // sentido (ni respuestas que repartir).
    if (!sticpa_pl_collecting() && ($regSes !== false || $regReu !== false)) {
        sticpa_pl_prime($objSCP, function () use ($objSCP, $regSes, $regReu, $sesiones, $mapSes, $reuSesiones, $mapReu) {
            if ($regSes !== false) {
                sticpa_pl_contact_attendance($objSCP, $regSes, $sesiones, $mapSes);
            }
            if ($regReu !== false) {
                sticpa_pl_contact_attendance($objSCP, $regReu, $reuSesiones, $mapReu);
            }
        });
    }

    if (is_array($event) && !empty($event['id'])) {
        // Estados y motivos salen de la MISMA lectura (y la misma caché).
        $asis = ($regSes !== false)
            ? sticpa_pl_contact_attendance($objSCP, $regSes, $sesiones, $mapSes)
            : array('marks' => array(), 'motivos' => array());
        $out['sesiones'] = array(
            // Sin inscripción no hay asistencias que contar, y eso NO es un
            // 0 %: es otra cosa, y la pantalla tiene que poder decirlo.
            'inscrito' => ($regSes !== false),
            'track' => sticpa_pl_att_track($sesiones, $asis['marks'], null, $asis['motivos']),
        );

        // Las listas, una pista por grupo que lleva. Del índice que ya está
        // cargado: ni una consulta más.
        //
        // ⚠️ LAS SESIONES SON LAS DE LA ETAPA DEL GRUPO, no las del evento con
        // el que se abre la ficha (31/10/2026). MIC y COM tienen cada uno su
        // evento y sus sesiones, aunque caigan el mismo sábado: la lista del
        // M4.1 cuelga de la sesión del MIC, y buscarla en la del COM (que es
        // lo que salía con quien no tiene etapa) decía «sin lista» de un grupo
        // que la tenía pasada, mientras el resumen decía «todas pasadas».
        $todas = sticpa_pl_all_listas($objSCP);
        foreach ($grupos as $g) {
            if ($g['papel'] !== 'monitor') {
                continue;
            }
            $etapaG = isset($g['etapa']) ? (string) $g['etapa'] : '';
            $sesionesG = $sesiones;
            if ($etapaG !== '' && isset($eventos[$etapaG]['id'])) {
                $sesionesG = sticpa_pl_event_sessions($objSCP, $eventos[$etapaG]['id']);
            }
            $suyas = array();
            foreach ($todas as $sid => $porGrupo) {
                if (isset($porGrupo[$g['id']])) {
                    $suyas[$sid] = $porGrupo[$g['id']];
                }
            }
            $out['listas'][] = array(
                'grupo' => $g,
                'track' => sticpa_pl_listas_track($sesionesG, $suyas, $monitorId),
            );
        }
    }

    if (is_array($reunion) && !empty($reunion['id'])) {
        $asisReu = ($regReu !== false)
            ? sticpa_pl_contact_attendance($objSCP, $regReu, $reuSesiones, $mapReu)
            : array('marks' => array(), 'motivos' => array());
        $trackReu = sticpa_pl_att_track($reuSesiones, $asisReu['marks'], null, $asisReu['motivos']);
        /* LAS FALTAS A REUNIONES, UNA A UNA Y CON SU PORQUÉ. Son tres o cuatro
         * al año, así que caben en la ficha sin ocupar nada, y una falta a una
         * reunión de programación se habla: lo primero que se pregunta es por
         * qué. De la más reciente a la más antigua. */
        $faltas = array();
        foreach (array_reverse($trackReu['squares']) as $sq) {
            if ($sq['state'] === 'no_justified' || $sq['state'] === 'no_unjustified') {
                $faltas[] = $sq;
            }
        }
        $out['reuniones'] = array(
            'inscrito' => ($regReu !== false),
            'track' => $trackReu,
            'faltas' => $faltas,
        );
    }

    return $out;
}
