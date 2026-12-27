<?php
/**
 * PASAR LISTA — ficha del participante.
 * ----------------------------------------------------------------------------
 * Se llega desde la flecha de una fila de la lista: ?participante=<id>&grupo=<id>.
 *
 * El orden lo manda para qué se abre esta pantalla: con prisa, para llamar a la
 * familia. Así que primero el contacto, y los datos después. El pañuelo baja
 * con los permisos porque no es un dato de urgencia.
 *
 * Diseño: docs/comunica/PASAR-LISTA.md §6.4
 */

if (!defined('ABSPATH')) {
    exit;
}

$pageSettings['fileName'] = basename(__FILE__, ".php");

$contactId = isset($_REQUEST['participante']) ? sticpa_pl_safe_id($_REQUEST['participante']) : '';
$groupId = isset($_REQUEST['grupo']) ? sticpa_pl_safe_id($_REQUEST['grupo']) : '';
// La sesión desde la que se ha abierto la ficha, si se ha abierto desde una.
// Sirve para una sola cosa: que un aviso puesto hoy quede atado al sábado de
// hoy. Es opcional — a la ficha se puede llegar sin sesión.
$sessionId = isset($_REQUEST['sesion']) ? sticpa_pl_safe_id($_REQUEST['sesion']) : '';
// La sesión a la que VUELVE la flecha (plan 042, PL-13). Sin ella, marcar
// elegía la de hoy: quien estaba recuperando el sábado pasado miraba una ficha
// y, al volver, aterrizaba en otra fecha con sus marcas «borradas» (seguían en
// el borrador de la otra sesión). El paginador no arrastra `sesion` a
// propósito —si se está leyendo, no se está marcando, y un aviso de la ficha
// siguiente no debe colgarse de ese sábado—, así que la vuelta viaja aparte,
// en `vsesion`, que solo usa la flecha.
$vueltaSesion = ($sessionId !== '')
    ? $sessionId
    : (isset($_REQUEST['vsesion']) ? sticpa_pl_safe_id($_REQUEST['vsesion']) : '');

if ($contactId === '') {
    $html .= '<p class="pl-hint">' . sticpa_pl_icon('info') . '<span>'
        . esc_html__('No se ha indicado ningún participante.', 'sticpa') . '</span></p>';
    return;
}

// El botón de refrescar de la cabecera: antes de la primera lectura, o se pinta
// con la caché vieja y hay que pulsarlo dos veces.
sticpa_pl_maybe_refresh($objSCP);

/* TANDAS, y hacían mucha falta: esta pantalla hacía TRECE viajes al CRM uno
 * detrás de otro, sin agrupar ni uno. En móvil, un sábado, eso son siete
 * segundos mirando una pantalla en blanco para ver un teléfono. La ficha del
 * MONITOR sí agrupaba —por eso «la velocidad de monitores va bien»— y aquí no
 * se había aplicado.
 *
 * TANDA 1: lo que hace falta para saber si esta ficha se puede enseñar. Va
 * ANTES de la comprobación de grupo, que es la que corta el paso. */
sticpa_pl_prime($objSCP, function () use ($objSCP) {
    sticpa_pl_groups($objSCP);
    sticpa_pl_all_relationships($objSCP);
});

// El participante tiene que ser de un grupo de MI delegación. El CRM ya limita
// por grupo de seguridad, pero comprobarlo aquí evita enseñar media pantalla
// vacía cuando alguien cambia el id en la URL.
$groups = sticpa_pl_groups($objSCP);
$group = ($groupId !== '' && isset($groups[$groupId])) ? $groups[$groupId] : null;
$people = ($group !== null) ? sticpa_pl_group_people($objSCP, $groupId) : array('participants' => array(), 'monitors' => array());

$inGroup = false;
foreach ($people['participants'] as $p) {
    if ($p['id'] === $contactId) {
        $inGroup = true;
        break;
    }
}
/* SIN GRUPO (16/10/2026). Desde las vistas por curso y A-Z de Grupos y fichas
 * se abre también la ficha de quien todavía no tiene grupo: a principio de
 * curso es casi todo el mundo, y su teléfono hace falta igual. Sin `grupo` en
 * la URL, basta con que tenga una relación de PARTICIPANTE vigente con la
 * delegación (del mapa ya cargado: cero llamadas). Con un `grupo` que no es el
 * suyo se sigue cortando, como siempre. */
$relSinGrupo = null;
if (!$inGroup && $groupId === '') {
    $relSinGrupo = sticpa_pl_ev_rel_reciente(sticpa_pl_all_relationships($objSCP), function ($rel) use ($contactId) {
        return $rel['person']['id'] === $contactId;
    });
    $relSinGrupo = isset($relSinGrupo[$contactId]) ? $relSinGrupo[$contactId] : null;
    $inGroup = ($relSinGrupo !== null);
}
if (!$inGroup) {
    $html .= '<p class="pl-hint">' . sticpa_pl_icon('info') . '<span>'
        . esc_html__('Este participante no está en el grupo indicado.', 'sticpa') . '</span></p>';
    return;
}

// «Hoy le estoy cubriendo»: va antes de leer la ficha, que cambia con él.
$cubrirMsg = sticpa_pl_cubrir_post($objSCP, $groupId);

// ---------------------------------------------------------------------------
// Cambio de pañuelo (la única escritura de esta pantalla)
// ---------------------------------------------------------------------------

$panueloMsg = '';
if (!empty($_POST['pl_panuelo'])) {
    if (!isset($_POST['pl_nonce']) || !wp_verify_nonce($_POST['pl_nonce'], 'pl_ficha_' . $contactId)) {
        $panueloMsg = __('La sesión ha caducado. Vuelve a cargar la pantalla.', 'sticpa');
    } else {
        $ok = sticpa_pl_set_panuelo($objSCP, $contactId, $_POST['pl_panuelo']);
        $panueloMsg = $ok
            ? __('Pañuelo actualizado.', 'sticpa')
            : __('No se ha podido cambiar el pañuelo.', 'sticpa');
    }
}

// ---------------------------------------------------------------------------
// Poner un aviso de comportamiento
// ---------------------------------------------------------------------------

$avisoMsg = '';
if (isset($_POST['pl_aviso_motivo'])) {
    if (!isset($_POST['pl_nonce']) || !wp_verify_nonce($_POST['pl_nonce'], 'pl_ficha_' . $contactId)) {
        $avisoMsg = __('La sesión ha caducado. Vuelve a cargar la pantalla.', 'sticpa');
    } elseif (sticpa_pl_oculto(sticpa_pl_ficha($objSCP, $contactId), 'notices')) {
        $avisoMsg = __('Tu delegación no te enseña los avisos, así que tampoco puedes ponerlos.', 'sticpa');
    } else {
        $ok = sticpa_pl_create_aviso(
            $objSCP,
            $contactId,
            sanitize_textarea_field(wp_unslash($_POST['pl_aviso_motivo'])),
            isset($_POST['pl_aviso_fecha']) ? $_POST['pl_aviso_fecha'] : '',
            !empty($_POST['pl_aviso_notificado']),
            isset($_POST['pl_aviso_sesion']) ? sticpa_pl_safe_id($_POST['pl_aviso_sesion']) : $sessionId
        );
        // Se dice la verdad: «registrado» solo si se ha releído el CRM y el
        // aviso estaba, con su persona. Un aviso que no queda enlazado no le
        // sirve a nadie, y decir que sí lo esconde para siempre.
        $avisoMsg = $ok
            ? __('Aviso registrado.', 'sticpa')
            : __('El aviso no ha quedado registrado a nombre de esta persona. Vuelve a intentarlo y, si sigue igual, avisa a coordinación.', 'sticpa');
    }
}

/* TANDA 2: el resto de lo que no depende de nada más. Va DESPUÉS de las
 * escrituras a propósito: una tanda lanzada antes de guardar trae respuestas de
 * antes de guardar, y la comprobación del aviso leería el CRM de hace un
 * segundo y diría que no está. */
sticpa_pl_prime($objSCP, function () use ($objSCP, $contactId, $groupId) {
    sticpa_pl_ficha($objSCP, $contactId);
    sticpa_pl_cobertura($objSCP, $groupId);
    sticpa_pl_family($objSCP, $contactId);
    sticpa_pl_etapa_events($objSCP);
    // Las convivencias y salidas del curso (17/10/2026): su primera consulta,
    // las inscripciones de la persona, viaja en esta tanda.
    sticpa_pl_ev_de_persona($objSCP, $contactId);
    if (sticpa_pl_avisos_enabled()) {
        sticpa_pl_avisos($objSCP, $contactId);
    }
});

$ficha = sticpa_pl_ficha($objSCP, $contactId);
if ($ficha === null) {
    $html .= '<p class="pl-hint">' . sticpa_pl_icon('info') . '<span>'
        . esc_html__('No se han podido cargar los datos.', 'sticpa') . '</span></p>';
    return;
}

$family = sticpa_pl_family($objSCP, $contactId);

// Lo que la delegación no le deja ver a quien mira no llega (inc/stic-privacidad.php).
$sinTelefonos = sticpa_pl_oculto($ficha, 'phones');
$cobertura = sticpa_pl_cobertura($objSCP, $groupId);
$html .= sticpa_pl_no_guardar_html($ficha);

// ---------------------------------------------------------------------------
// Cabecera
// ---------------------------------------------------------------------------

/* La vuelta atrás lleva a DONDE VENÍAS. Desde marcar, a marcar; desde «Mis
 * grupos», a «Mis grupos» — devolver ahí a la lista de marcar sería justo el
 * precio que esa pantalla existe para no pagar. */
$vengo = isset($_REQUEST['vengo']) ? (string) $_REQUEST['vengo'] : '';
$volver = sticpa_pl_vengo_url($vengo, $groupId);
$volverTexto = ($volver !== '') ? __('Volver a Grupos y fichas', 'sticpa') : __('Volver a la lista', 'sticpa');
if ($volver === '') {
    // Un `vengo` que no es de los nuestros se TIRA aquí, y no solo se ignora al
    // construir el enlace: si no, el pie de «siguiente» lo seguía arrastrando de
    // ficha en ficha. Nunca se propaga lo que no se ha reconocido.
    $vengo = '';
    $volver = '?internalpage=single_stic_pasar_lista_marcar&grupo=' . rawurlencode($groupId)
        . ($vueltaSesion !== '' ? '&sesion=' . rawurlencode($vueltaSesion) : '');
}

/* La cabecera es solo la vuelta atrás y la palabra "Ficha": el nombre no va
 * aquí, va en el bloque de identidad de debajo. Meterlo en la cabecera lo dejaba
 * a 1,15 rem y compitiendo con la flecha; un nombre propio es la cara de esta
 * pantalla y merece su sitio y su tamaño. */
$html .= '<div class="pl-head">';
$html .= '<a class="pl-back" href="' . esc_url($volver) . '"'
    . ' aria-label="' . esc_attr($volverTexto) . '">' . sticpa_pl_icon('back') . '</a>';
$html .= '<div class="pl-head-titles">';
$html .= '<div class="pl-subtitle">' . esc_html__('Ficha', 'sticpa') . '</div>';
$html .= '</div>';
$html .= sticpa_pl_refresh_link_html();
$html .= '</div>';

// Identidad: el avatar con el degradado de marca —la única "foto" que hay— y el
// nombre entero. Debajo, en una línea gris y sin etiquetas, lo que sitúa a la
// persona: grupo, etapa, curso y edad.
$bits = array();
if ($group === null) {
    $bits[] = __('Sin grupo', 'sticpa');
    $cursoSinGrupo = sticpa_pl_ev_cursos_de(array($relSinGrupo));
    $cursosTxt = sticpa_pl_ev_cursos();
    if (isset($cursoSinGrupo[$contactId], $cursosTxt[$cursoSinGrupo[$contactId]])) {
        $bits[] = $cursosTxt[$cursoSinGrupo[$contactId]];
    }
}
if ($group !== null) {
    $bits[] = $group['code'] . ($group['name'] !== '' ? ' · ' . $group['name'] : '');
    $groupEtapa = sticpa_pl_group_etapa($group['level']);
    if ($groupEtapa !== '') {
        $bits[] = $groupEtapa;
    }
    if ($group['cursos'] !== '') {
        $bits[] = $group['cursos'];
    }
}
if ($ficha['stic_age_c'] !== '') {
    $bits[] = sprintf(
        /* translators: %s: edad en años */
        __('%s años', 'sticpa'),
        $ficha['stic_age_c']
    );
}

$html .= '<div class="pl-ident">';
/* LA FOTO, si la hay. Va aquí y no en la lista: una ficha es UNA persona, así
 * que es una petición, no cincuenta. Debajo siguen las iniciales de siempre —si
 * no tiene foto, o el CRM tarda, o falla, no queda un hueco. */
$html .= sticpa_pl_avatar_html(
    array('id' => $contactId, 'initials' => sticpa_pl_initials('', '', $ficha['name'])),
    true,
    'pl-ident-avatar'
);
$html .= '<span class="pl-ident-body">';
$html .= '<span class="pl-ident-name">' . esc_html($ficha['name']) . '</span>';
if (!empty($bits)) {
    $html .= '<span class="pl-ident-meta">' . esc_html(implode(' · ', $bits)) . '</span>';
}
$html .= '</span>';
$html .= '</div>';

/* «NO SE PUEDE IR SOLO/A A CASA», ARRIBA DEL TODO (16/10/2026, lo pidió el
 * propietario). Es la pregunta de las 18:00 y antes vivía en «Permisos», al
 * fondo de la ficha: quien abría la ficha para llamar a casa no la veía. Va
 * pegada al nombre, antes que los botones, en ámbar y con su frase entera.
 *
 * Solo con el «0» explícito: un permiso sin contestar no es un «no» (las
 * fichas migradas llegan vacías, CAMPOS.md), y gritar «no se puede ir» de
 * medio grupo enseñaría a no leer el aviso. El vacío se dice abajo, en
 * Autorizaciones, como «Sin contestar». */
if (trim((string) $ficha['ajmcm_soloacasa_c']) === '0') {
    $html .= '<p class="pl-solo" role="note">' . sticpa_pl_icon('warn') . '<span>'
        . '<strong>' . esc_html__('No puede irse solo/a a casa.', 'sticpa') . '</strong>'
        . '</span></p>';
}

if ($cubrirMsg !== '') {
    $html .= '<p class="pl-notice pl-notice--error">' . sticpa_pl_icon('warn') . '<span>' . esc_html($cubrirMsg) . '</span></p>';
}
// Qué no se ve, dicho; y, si es por no llevar su grupo, el botón que lo abre hoy.
$html .= sticpa_pl_cubrir_html(
    $groupId,
    ($cobertura === 'hoy' || sticpa_pl_falta_por_cubrir($ficha)) ? $cobertura : '',
    sticpa_pl_oculto_texto($ficha)
);

if ($panueloMsg !== '') {
    $html .= '<p class="pl-notice"><span>' . esc_html($panueloMsg) . '</span></p>';
}
if ($avisoMsg !== '') {
    $html .= '<p class="pl-notice"><span>' . esc_html($avisoMsg) . '</span></p>';
}

// ---------------------------------------------------------------------------
// Teléfonos: lo primero, porque es para lo que se abre la ficha
// ---------------------------------------------------------------------------

/**
 * Una tarjeta de teléfono con sus dos botones.
 * $whatsapp = false cuando el permiso no lo autoriza: entonces solo se llama.
 */
/**
 * Una fila de teléfono, como la dibuja el artboard `Ficha`:
 *
 *   Sol Mesado  [REF]        (WA) (Llamar)
 *   Madre · 622 14 87 03
 *
 * El nombre manda en la primera línea; el parentesco acompaña al número abajo.
 * Amontonarlo todo en el nombre («Sol Mesado · Madre · REF») obliga a leer
 * una frase para encontrar a quién llamas.
 */
$phoneCard = function ($label, $rawPhone, $whatsapp = true, $sub = '', $tag = '', $tagKind = 'ref', $siempre = false, $email = '') use ($sinTelefonos) {
    $phone = sticpa_pl_phone($rawPhone);
    /* EL CORREO, en la misma tarjeta (16/10/2026). Vivía en un pliegue
     * «Familia» al fondo de la ficha, separado del resto de lo de esa persona;
     * aquí está con su nombre y su teléfono, en una línea pequeña. */
    $mail = (trim((string) $email) !== '')
        ? '<a class="pl-phone-mail" href="mailto:' . esc_attr(trim($email)) . '">' . esc_html(trim($email)) . '</a>'
        : '';
    // SIN TELÉFONO TAMBIÉN SE PINTA, cuando quien llama lo pide.
    //
    // La familia se caía de la ficha entera si no tenía número: la madre existe
    // en el CRM, está bien relacionada, y la pantalla decía «no hay ningún
    // teléfono en la ficha» sin nombrarla. Así nadie podía ni avisar de que
    // faltaba el número, porque nadie sabía que faltaba el de ELLA.
    if ($phone === null && !$siempre) {
        return '';
    }
    if ($phone === null) {
        $out = '<div class="pl-phone pl-phone--sinnum">';
        $out .= '<div class="pl-phone-who">';
        $out .= '<span class="pl-phone-name"><span class="pl-phone-label">' . esc_html($label) . '</span>';
        if ($tag !== '') {
            $out .= '<span class="pl-phone-tag pl-phone-tag--' . esc_attr($tagKind) . '">'
                . esc_html($tag) . '</span>';
        }
        $out .= '</span>';
        // Con los teléfonos ocultos no se dice «sin teléfono»: no se sabe.
        $falta = $sinTelefonos ? array($sub) : array($sub, __('sin teléfono', 'sticpa'));
        $out .= '<span class="pl-phone-num pl-phone-num--none">' . esc_html(implode(' · ', array_filter($falta)))
            . '</span>' . $mail . '</div></div>';
        return $out;
    }
    $numero = ($sub !== '') ? $sub . ' · ' . $phone['display'] : $phone['display'];
    $out = '<div class="pl-phone">';
    $out .= '<div class="pl-phone-who">';
    $out .= '<span class="pl-phone-name"><span class="pl-phone-label">' . esc_html($label) . '</span>';
    if ($tag !== '') {
        $out .= '<span class="pl-phone-tag pl-phone-tag--' . esc_attr($tagKind) . '">'
            . esc_html($tag) . '</span>';
    }
    $out .= '</span>';
    $out .= '<span class="pl-phone-num">' . esc_html($numero) . '</span>' . $mail . '</div>';
    $out .= '<div class="pl-phone-acts">';
    if ($whatsapp) {
        $out .= '<a class="pl-phone-btn pl-phone-btn--wa" href="https://wa.me/' . esc_attr($phone['wa']) . '"'
            . ' target="_blank" rel="noopener" aria-label="' . esc_attr__('WhatsApp', 'sticpa') . '">'
            . '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2Zm5.3 14.1c-.2.6-1.2 1.2-1.7 1.2-.5 0-1 .1-1.8-.2a12 12 0 0 1-5-4.4c-.5-.9-.8-1.7-.8-2.4 0-.7.4-1.4.7-1.7.2-.3.5-.3.7-.3h.5c.2 0 .4 0 .5.4l.7 1.7c.1.2 0 .4-.1.5l-.4.5c-.1.2-.2.3 0 .5.5.9 1.5 1.8 2.4 2.2.2.1.4.1.5 0l.6-.6c.2-.2.3-.1.5-.1l1.6.8c.2.1.3.2.3.3 0 .2 0 .8-.2 1.2Z"/></svg>'
            . '</a>';
    }
    $out .= '<a class="pl-phone-btn pl-phone-btn--call" href="tel:' . esc_attr($phone['tel']) . '"'
        . ' aria-label="' . esc_attr__('Llamar', 'sticpa') . '">'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2 4.2 2 2 0 0 1 4 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.4 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.2a2 2 0 0 1 2.1-.5c.9.4 1.8.6 2.8.8a2 2 0 0 1 1.7 2Z"/></svg>'
        . '</a>';
    $out .= '</div></div>';
    return $out;
};

/* Contacto rápido. Los dos botones grandes ANTES de la lista de teléfonos,
 * porque la ficha se abre casi siempre para lo mismo: llamar a una casa ya. El
 * número al que apuntan es el del TUTOR 1 —el primer familiar que se dio de
 * alta, con teléfono (16/10/2026, antes el marcado como «referencia», que nadie
 * mantenía)—. Elegir a quién llamar es la lista de debajo; esto es el caso
 * normal en un toque.
 *
 * Si no hay ningún teléfono de familia, los botones no se pintan: un botón
 * grande que no hace nada es peor que no tenerlo. */
$quick = null;
foreach ($family as $rel) {
    $p = sticpa_pl_phone($rel['mobile']);
    if ($p === null) {
        continue;
    }
    // La familia ya viene ordenada: el primero con teléfono es el tutor 1.
    $quick = array('phone' => $p, 'who' => $rel['name'], 'rel' => $rel);
    break;
}

if ($quick !== null) {
    /* A QUIÉN, escrito en el botón (plan 042, PL-10). Los dos botones van al
     * familiar de referencia, pero junto al nombre del chaval «Llamar» se leía
     * como «llamar al chaval»; el destinatario solo estaba en el `aria-label`.
     * Nombre de pila y parentesco: «Llamar a Marta (madre)». */
    $quickFirst = isset($quick['rel']['first']) ? trim((string) $quick['rel']['first']) : '';
    if ($quickFirst === '') {
        $quickFirst = (string) strtok($quick['who'], ' ');
    }
    $quickRel = sticpa_pl_parentesco_label(isset($quick['rel']['relationship']) ? $quick['rel']['relationship'] : '');
    $quickRel = function_exists('mb_strtolower') ? mb_strtolower($quickRel) : strtolower($quickRel);
    $quickCall = ($quickRel !== '')
        /* translators: 1: nombre de pila, 2: parentesco («madre») */
        ? sprintf(__('Llamar a %1$s (%2$s)', 'sticpa'), $quickFirst, $quickRel)
        /* translators: %s: nombre de pila */
        : sprintf(__('Llamar a %s', 'sticpa'), $quickFirst);
    /* translators: %s: nombre de pila */
    $quickWa = sprintf(__('WhatsApp a %s', 'sticpa'), $quickFirst);
}

if ($quick !== null) {
    $html .= '<div class="pl-contact">';
    $html .= '<a class="pl-contact-btn pl-contact-btn--wa" href="https://wa.me/'
        . esc_attr($quick['phone']['wa']) . '" target="_blank" rel="noopener"'
        . ' aria-label="' . esc_attr(sprintf(
            /* translators: %s: a quién se escribe */
            __('WhatsApp a %s', 'sticpa'),
            $quick['who']
        )) . '">'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>'
        . '<span>' . esc_html($quickWa) . '</span></a>';
    $html .= '<a class="pl-contact-btn pl-contact-btn--call" href="tel:'
        . esc_attr($quick['phone']['tel']) . '"'
        . ' aria-label="' . esc_attr(sprintf(
            /* translators: %s: a quién se llama */
            __('Llamar a %s', 'sticpa'),
            $quick['who']
        )) . '">'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2 4.2 2 2 0 0 1 4 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.4 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.2a2 2 0 0 1 2.1-.5c.9.4 1.8.6 2.8.8a2 2 0 0 1 1.7 2Z"/></svg>'
        . '<span>' . esc_html($quickCall) . '</span></a>';
    $html .= '</div>';
}

// ---------------------------------------------------------------------------
// Los datos de asistencia y avisos: se LEEN aquí, se PINTAN más abajo
// ---------------------------------------------------------------------------

/* La cajita de «lo imprescindible» va arriba del todo, y necesita la racha y
 * los avisos, que antes se calculaban a mitad de página. Se adelanta el
 * CÁLCULO y se deja el PINTADO donde estaba: son las mismas consultas, en la
 * misma tanda y en el mismo orden, así que esto no cuesta ni una llamada más
 * (lo vigila `CosteLlamadasTest`).
 *
 * La tanda va DESPUÉS de los manejadores del POST de arriba: si se leyera
 * antes, un aviso recién puesto no saldría hasta recargar. */
// Sin grupo, la etapa sale del curso de su relación (primaria es MIC; ESO y
// bachillerato, COM), la misma regla que la lista de un evento.
$etapa = ($group !== null)
    ? sticpa_pl_group_etapa($group['level'])
    : sticpa_pl_ev_etapa(isset($relSinGrupo['curso_escolar']) ? $relSinGrupo['curso_escolar'] : '');
$events = sticpa_pl_etapa_events($objSCP);

$track = null;
$streak = 0;
$sessions = array();
$marks = array();

if (isset($events[$etapa])) {
    // TANDA 2: las sesiones y las inscripciones del evento, juntas. Necesitan
    // el evento, así que no cabían en la primera.
    $eventId = $events[$etapa]['id'];
    sticpa_pl_prime($objSCP, function () use ($objSCP, $eventId) {
        sticpa_pl_event_sessions($objSCP, $eventId);
        sticpa_pl_event_registrations($objSCP, $eventId);
    });

    $sessions = sticpa_pl_event_sessions($objSCP, $eventId);
    $regMap = sticpa_pl_event_registrations($objSCP, $eventId);
    $regId = array_search($contactId, $regMap, true);

    if ($regId !== false) {
        $marks = sticpa_pl_contact_marks($objSCP, $regId, $sessions, $regMap);
        $track = sticpa_pl_att_track($sessions, $marks);
        $streak = sticpa_pl_absence_streak($sessions, $marks);
    }
}

$veAvisos = sticpa_pl_avisos_enabled() && !sticpa_pl_oculto($ficha, 'notices');
$avisos = $veAvisos
    ? sticpa_pl_avisos($objSCP, $contactId)
    : array();

/* LOS EVENTOS DEL CURSO (17/10/2026, lo pidió el propietario): convivencias,
 * salidas… lo que se pasa lista en «Pasar lista en un evento». Van en la MISMA
 * fila de cuadraditos, en su fecha y REDONDOS, y debajo una lista corta con
 * cada uno. No entran en el porcentaje: ese es el de los sábados, y mezclar
 * una convivencia de dos días con una sesión de dos horas lo descuadraría. */
$evPersona = sticpa_pl_ev_de_persona($objSCP, $contactId);
$evSquares = array();
foreach ($evPersona as $ev) {
    if ($ev['estado'] === 'apuntado' || $ev['estado'] === 'fuera') {
        continue;   // lo que no ha pasado (o no va) no es historia
    }
    $evSquares[] = array(
        'start' => $ev['start'],
        'state' => $ev['estado'],
        'evento' => $ev['name'],
        'motivo' => $ev['motivo'],
    );
}
/** Los cuadraditos de los sábados con los eventos intercalados por fecha. */
$conEventos = function ($squares) use ($evSquares) {
    $todos = array_merge((array) $squares, $evSquares);
    usort($todos, function ($a, $b) {
        return (int) (isset($a['start']) ? $a['start'] : 0) - (int) (isset($b['start']) ? $b['start'] : 0);
    });
    return $todos;
};
/** La lista corta de eventos, bajo los cuadraditos. */
$eventosHtml = function () use ($evPersona) {
    if (empty($evPersona)) {
        return '';
    }
    $estados = sticpa_pl_states();
    $textos = array(
        '' => array('none', __('Sin lista', 'sticpa')),
        'apuntado' => array('apuntado', __('Apuntado/a', 'sticpa')),
        'fuera' => array('fuera', __('No va', 'sticpa')),
    );
    $out = '<div class="pl-att-evs">';
    foreach ($evPersona as $ev) {
        if (isset($estados[$ev['estado']])) {
            $clase = $ev['estado'];
            $texto = $estados[$ev['estado']]['label'];
        } else {
            list($clase, $texto) = isset($textos[$ev['estado']]) ? $textos[$ev['estado']] : $textos[''];
        }
        $dias = date_i18n('j M', $ev['start']);
        if (date('Y-m-d', $ev['end']) !== date('Y-m-d', $ev['start'])) {
            $dias .= ' – ' . date_i18n('j M', $ev['end']);
        }
        $out .= '<div class="pl-att-ev">'
            . '<span class="pl-sq pl-sq--ev pl-sq--' . esc_attr($clase) . '" aria-hidden="true"></span>'
            . '<span class="pl-att-ev-body"><span class="pl-att-ev-name">' . esc_html($ev['name']) . '</span>'
            . '<span class="pl-att-ev-when">' . esc_html($dias
                . ($ev['motivo'] !== '' ? ' · ' . $ev['motivo'] : '')) . '</span></span>'
            . '<span class="pl-att-ev-st pl-att-ev-st--' . esc_attr($clase) . '">' . esc_html($texto) . '</span>'
            . '</div>';
    }
    return $out . '</div>';
};

// ---------------------------------------------------------------------------
// LO IMPRESCINDIBLE: una cajita, arriba, y nada más
// ---------------------------------------------------------------------------

/* Lo que hay que saber ANTES de darle la merienda a alguien o de dejarle
 * marchar, en una sola tira compacta bajo el nombre.
 *
 * POR QUÉ UNA CAJITA Y NO LA SECCIÓN ENTERA. Se probó a subir el bloque de
 * salud completo y ocupaba media pantalla de campos etiquetados —tratamientos,
 * enfermedades, otras patologías— para llegar al único dato urgente. Aquí el
 * espacio es lo más caro que hay: arriba va el RESUMEN, y los campos, cada uno
 * con su etiqueta, se quedan abajo en su sección de siempre.
 *
 * LO QUE SÍ ENTRA, y por qué solo esto:
 *   - Alergias e intolerancias, CON SU TEXTO. No un «tiene alergias, mira
 *     abajo»: quien lea solo la cajita tiene que saber de qué, o la cajita no
 *     sirve para nada y encima da la falsa sensación de estar informado.
 *   - La racha de ausencias, si pasa del umbral (plan 037, fila 3).
 *   - Los avisos abiertos, si los hay.
 *
 * Y NADA MÁS. Cada pastilla que se añada resta a las otras: una tira con seis
 * cosas ya no es «lo imprescindible», es otra sección.
 *
 * Si no hay nada que decir, no se pinta: una cajita vacía en todas las fichas
 * enseña a no mirarla, y el día que tenga contenido tampoco se mirará. */
$urgente = array();

$comida = array_filter(array(
    trim($ficha['ajmcm_descripcion_allergies__c']),
    trim($ficha['ajmcm_descripcion_intoler_c']),
));
if (!empty($comida)) {
    $urgente[] = array('warn', 'comida', implode(' · ', $comida));
}
if ($streak >= sticpa_pl_streak_threshold()) {
    $urgente[] = array('clock', 'faltas', sprintf(
        /* translators: %d: ausencias consecutivas */
        _n('%d falta seguida', '%d faltas seguidas', $streak, 'sticpa'),
        $streak
    ));
}
if ($avisos !== array()) {
    $urgente[] = array('warn', 'avisos', sprintf(
        /* translators: %d: avisos de comportamiento abiertos */
        _n('%d aviso', '%d avisos', count($avisos), 'sticpa'),
        count($avisos)
    ));
}

if (!empty($urgente)) {
    $html .= '<div class="pl-urge">';
    foreach ($urgente as $bit) {
        list($icono, $tipo, $texto) = $bit;
        $html .= '<span class="pl-urge-bit pl-urge-bit--' . esc_attr($tipo) . '">'
            . sticpa_pl_icon($icono)
            . '<span>' . esc_html($texto) . '</span></span>';
    }
    $html .= '</div>';
}

$phoneCards = '';
// El chaval primero si tiene móvil propio: en el COM lo tienen, y a veces es a
// quien hay que llamar. El botón de WhatsApp respeta ajmcm_menorwhatsapp_c.
$menorWa = ($ficha['ajmcm_menorwhatsapp_c'] === '1' || $ficha['ajmcm_menorwhatsapp_c'] === 'on');
$phoneCards .= $phoneCard(
    sticpa_pl_nombre_corto_ficha($ficha),
    $ficha['phone_mobile'],
    $menorWa,
    '',
    __('Suyo', 'sticpa'),
    'suyo'
);
foreach ($family as $rel) {
    // El parentesco, traducido y en su línea: el CRM lo guarda en inglés
    // («mother») y debajo del nombre de la madre eso se lee raro.
    // `true` al final: la familia SIEMPRE sale, con número o sin él.
    $phoneCards .= $phoneCard(
        $rel['name'],
        $rel['mobile'],
        true,
        sticpa_pl_parentesco_label($rel['relationship']),
        '',
        'ref',
        true,
        isset($rel['email']) ? $rel['email'] : ''
    );
}
$emergency = sticpa_pl_phone($ficha['phone_other']);
if ($emergency !== null) {
    $phoneCards .= $phoneCard(__('Emergencias', 'sticpa'), $ficha['phone_other'], false);
}

if ($phoneCards !== '') {
    // «Contacto» y no «Teléfonos»: ahora también salen los familiares que no
    // tienen número, y una sección llamada «Teléfonos» con una fila sin
    // teléfono se lee como un error.
    $html .= '<div class="pl-sec">' . esc_html__('Contacto', 'sticpa') . '</div>';
    $html .= '<div class="pl-list">' . $phoneCards . '</div>';
    if ($quick === null && !$sinTelefonos) {
        $html .= '<p class="pl-hint">' . sticpa_pl_icon('info') . '<span>'
            . esc_html__('Nadie de la familia tiene teléfono en el CRM. Avisa a coordinación para que lo completen.', 'sticpa')
            . '</span></p>';
    }
} elseif (!$sinTelefonos) {
    /* NI FAMILIA NI TELÉFONOS, y decir solo «no hay teléfonos» manda a buscar
     * en el sitio equivocado. Hay una causa concreta y conocida: el registro
     * del entorno personal tiene que estar ASIGNADO A LA DELEGACIÓN, porque de
     * ahí cuelga el grupo de seguridad. Si se creó con otro usuario (pasa: el
     * de Solete está a nombre de «Administrador MCM»), existe en el CRM, está
     * bien enlazado… y esta pantalla no lo ve. Se dice, para que coordinación
     * sepa qué mirar. */
    $html .= '<p class="pl-hint">' . sticpa_pl_icon('info') . '<span>'
        . esc_html__('Esta ficha no tiene familia ni teléfonos que esta pantalla pueda ver. Avisa a coordinación: o faltan en el CRM, o el entorno personal no está asignado a la delegación.', 'sticpa')
        . '</span></p>';
}

// ---------------------------------------------------------------------------
// Asistencia hasta hoy
// ---------------------------------------------------------------------------

/* Todo el histórico del participante en UNA llamada, desde su inscripción. El
 * porcentaje va sobre las sesiones YA CELEBRADAS y se escribe con denominador:
 * en febrero el curso no lleva 24 sesiones, y un 82 % de noviembre y uno de
 * mayo se leen igual si no se dice sobre cuántas.
 *
 * El cálculo está arriba, con el de los avisos: los necesita la cajita de «lo
 * imprescindible». Aquí solo se pinta. */
if ($track !== null) {
    /* EL DENOMINADOR SON LAS SESIONES MARCADAS, no las celebradas.
     *
     * Es el mismo cambio que en la ficha de un monitor y por la misma
     * razón: si el grupo pasó tres listas de diez, un chaval que vino a las
     * tres salía al 30 %. Ese 70 % que faltaba no eran ausencias suyas, era
     * la lista sin pasar — y el número quedaba escrito en su ficha como si
     * lo fueran. Los sábados sin marcar se cuentan aparte y se dicen.
     *
     * El porcentaje grande, y a su lado SIEMPRE el denominador: un 79 % de
     * noviembre y uno de mayo se leen igual si no se dice sobre cuántas.
     * La barra dice el mismo dato sin números, para el vistazo de un
     * segundo; el ancho se pone en línea porque es un dato, no un estilo. */
    $pct = max(0, min(100, (int) $track['pct']));
    $sinDatos = ((int) $track['pct'] < 0);
    $html .= '<div class="pl-sec">' . esc_html__('Asistencia', 'sticpa') . '</div>';
    $html .= '<div class="pl-att">';
    $html .= '<div class="pl-att-top">';
    $html .= $sinDatos
        ? '<span class="pl-att-pct pl-att-pct--none">' . esc_html__('Sin datos', 'sticpa') . '</span>'
        : '<span class="pl-att-pct">' . esc_html((string) $pct) . '<span>%</span></span>';
    // Las horas con la coma del idioma y sin «,0» (plan 042, PL-10): el float
    // iba tal cual a `%s` y salía «3 h de 4.5 h», con punto inglés.
    $fmtH = function ($h) {
        return preg_replace('/[.,]0$/', '', number_format_i18n((float) $h, 1));
    };
    $html .= '<span class="pl-att-meta">' . esc_html(sprintf(
        /* translators: 1: horas asistidas, 2: horas celebradas */
        __('%1$s h de %2$s h', 'sticpa'),
        $fmtH($track['hours']),
        $fmtH($track['hours_total'])
    )) . '</span>';
    $html .= '</div>';
    $html .= '<div class="pl-att-bar" role="img" aria-label="' . esc_attr(sprintf(
        /* translators: %d: porcentaje de asistencia */
        __('%d %% de asistencia', 'sticpa'),
        $pct
    )) . '"><div class="pl-att-fill" style="width:' . esc_attr($pct) . '%"></div></div>';
    $html .= '<div class="pl-att-body">';
    $html .= '<span class="pl-att-main">' . esc_html(sprintf(
        /* translators: 1: sesiones a las que vino, 2: sesiones con lista pasada */
        __('%1$d de %2$d sesiones marcadas', 'sticpa'),
        $track['attended'],
        $track['counted']
    )) . '</span>';
    if ($track['unknown'] > 0) {
        $html .= '<span class="pl-att-meta">' . esc_html(sprintf(
            /* translators: %d: sábados celebrados sin lista pasada */
            _n('%d sábado sin lista', '%d sábados sin lista', $track['unknown'], 'sticpa'),
            $track['unknown']
        )) . '</span>';
    }
    $html .= '</div>';
    $html .= sticpa_pl_squares_html(
        $conEventos($track['squares']),
        'asistencia',
        sprintf(
            /* translators: 1: a cuántas vino, 2: cuántas se contaron */
            __('Vino a %1$d de %2$d sesiones marcadas', 'sticpa'),
            $track['attended'],
            $track['counted']
        )
    );
    $html .= $eventosHtml();
    $html .= '</div>';

    if ($streak >= sticpa_pl_streak_threshold()) {
        // El aviso solo si son SEGUIDAS. Tres repartidas en el curso no
        // dicen nada; tres seguidas sí, y merece una llamada a casa.
        $html .= '<p class="pl-notice pl-notice--error" style="padding-top:0.5rem">'
            . sticpa_pl_icon('clock') . '<span>' . esc_html(sprintf(
                /* translators: %d: ausencias consecutivas */
                _n('Lleva %d ausencia seguida.', 'Lleva %d ausencias seguidas.', $streak, 'sticpa'),
                $streak
            )) . '</span></p>';
}
} elseif (!empty($evPersona)) {
    // Sin sábados que contar (sin grupo, o sin inscripción en el evento de su
    // etapa) pero con convivencias o salidas: se enseñan igual.
    $html .= '<div class="pl-sec">' . esc_html__('Asistencia', 'sticpa') . '</div>';
    $html .= '<div class="pl-att">';
    $html .= sticpa_pl_squares_html($conEventos(array()), 'asistencia', __('Eventos del curso', 'sticpa'));
    $html .= $eventosHtml();
    $html .= '</div>';
}

// ---------------------------------------------------------------------------
// Avisos de comportamiento
// ---------------------------------------------------------------------------

/* Un registro por aviso, con fecha y quién lo puso. El número (1, 2, 3) no está
 * guardado: sale de ordenar por fecha, así que retirar el de en medio renumera
 * los siguientes en vez de dejar un «1» y un «3» sin «2».
 *
 * El bloque se pinta aunque no haya ninguno: el monitor tiene que poder poner
 * el primero, y una sección que solo aparece cuando ya hay un problema no se
 * encuentra el día que hace falta. */
if ($veAvisos) {
    $limite = sticpa_pl_avisos_limite();
    $puestos = count($avisos);

    $html .= '<div class="pl-sec-row">';
    $html .= '<div class="pl-sec">' . esc_html__('Avisos de comportamiento', 'sticpa') . '</div>';
    if ($puestos > 0) {
        // La escala: un punto por aviso puesto y un hueco por los que quedan.
        $html .= '<div class="pl-avi-scale">';
        for ($i = 1; $i <= max($limite, $puestos); $i++) {
            if ($i <= $puestos) {
                $html .= '<span class="pl-avi-pip" style="background:'
                    . esc_attr(sticpa_pl_aviso_color($i)) . '"></span>';
            } else {
                // El hueco del ÚLTIMO va en rojo: es el que no quieres llenar.
                $html .= '<span class="pl-avi-pip pl-avi-pip--free'
                    . ($i === $limite ? ' pl-avi-pip--last' : '') . '"></span>';
            }
        }
        $html .= '<span class="pl-avi-count">' . esc_html(sprintf(
            /* translators: 1: avisos puestos, 2: avisos que implican la salida */
            __('%1$d de %2$d', 'sticpa'),
            $puestos,
            $limite
        )) . '</span>';
        $html .= '</div>';
    }
    $html .= '</div>';

    $html .= '<div class="pl-list">';

    if ($puestos === 0) {
        $html .= '<p class="pl-avi-empty">' . esc_html__('Ningún aviso este curso.', 'sticpa') . '</p>';
    }

    foreach ($avisos as $aviso) {
        $html .= '<div class="pl-avi" style="border-left-color:' . esc_attr($aviso['color']) . '">';
        // El número se anuncia entero al lector de pantalla: "2" a secas dentro
        // de un círculo no dice de qué es.
        $html .= '<span class="pl-avi-num" style="background:' . esc_attr($aviso['color'])
            . ';color:' . esc_attr($aviso['ink']) . '"'
            . ' aria-label="' . esc_attr(sprintf(
                /* translators: 1: número del aviso, 2: avisos que implican la salida */
                __('Aviso %1$d de %2$d', 'sticpa'),
                $aviso['num'],
                $limite
            )) . '">' . esc_html($aviso['num']) . '</span>';
        $html .= '<span class="pl-avi-body">';
        $html .= '<span class="pl-avi-text">' . esc_html($aviso['motivo']) . '</span>';
        $html .= '<span class="pl-avi-meta">';

        // "8 nov · lo puso Mercedes": el cuándo y el quién, que es exactamente
        // lo que las tres casillas de AppSheet no guardaban.
        $when = date_i18n('j M', $aviso['ts']);
        $html .= '<span class="pl-avi-when">' . esc_html($aviso['puesto_por'] !== ''
            ? sprintf(
                /* translators: 1: fecha corta, 2: quién puso el aviso */
                __('%1$s · lo puso %2$s', 'sticpa'),
                $when,
                $aviso['puesto_por']
            )
            : $when) . '</span>';

        if ($aviso['notificado']) {
            $html .= '<span class="pl-avi-chip pl-avi-chip--yes">' . sticpa_pl_glyph('check')
                . esc_html__('Familia avisada', 'sticpa') . '</span>';
        } else {
            $html .= '<span class="pl-avi-chip pl-avi-chip--no">' . sticpa_pl_icon('clock')
                . esc_html__('Familia sin avisar', 'sticpa') . '</span>';
        }

        $html .= '</span></span></div>';
    }

    /* El recordatorio de que el siguiente es la salida: DEBAJO del último aviso
     * y ANTES del botón de añadir. Se dice antes de poner el tercero, no
     * después, que es cuando ya no sirve de nada. */
    if ($puestos >= $limite) {
        $html .= '<p class="pl-avi-warn">' . sticpa_pl_icon('warn') . '<span>' . sprintf(
            /* translators: %s: "el límite" en negrita */
            esc_html__('Ya está en %s. Esto implica la salida del grupo: hablad en coordinación antes de hacer nada.', 'sticpa'),
            '<strong>' . esc_html(sprintf(
                /* translators: %d: número de avisos */
                _n('%d aviso', '%d avisos', $puestos, 'sticpa'),
                $puestos
            )) . '</strong>'
        ) . '</span></p>';
    } elseif ($puestos === $limite - 1) {
        $html .= '<p class="pl-avi-warn">' . sticpa_pl_icon('warn') . '<span>' . sprintf(
            /* translators: %s: "el tercer aviso" en negrita */
            esc_html__('%s implica la salida del grupo. Habla con coordinación antes.', 'sticpa'),
            '<strong>' . esc_html(sprintf(
                /* translators: %d: el número del aviso que implica la salida */
                __('El aviso %d', 'sticpa'),
                $limite
            )) . '</strong>'
        ) . '</span></p>';
    }

    // Añadir: el botón enseña el formulario, que sale oculto. Poner un aviso no
    // puede ser un roce — la misma regla que el pañuelo.
    $html .= '<button type="button" class="pl-avi-add" data-pl-aviso-add>'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"'
        . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M5 12h14"/><path d="M12 5v14"/></svg>'
        . esc_html__('Añadir un aviso', 'sticpa') . '</button>';

    $html .= '<form method="post" class="pl-avi-form" data-pl-aviso-form hidden>';
    $html .= wp_nonce_field('pl_ficha_' . $contactId, 'pl_nonce', true, false);
    if ($sessionId !== '') {
        $html .= '<input type="hidden" name="pl_aviso_sesion" value="' . esc_attr($sessionId) . '">';
    }
    $html .= '<div class="pl-field">';
    $html .= '<label class="pl-field-label" for="pl-aviso-motivo">'
        . esc_html__('Qué ha pasado', 'sticpa') . '</label>';
    $html .= '<textarea id="pl-aviso-motivo" name="pl_aviso_motivo" rows="3" required'
        . ' placeholder="' . esc_attr__('En tus palabras. Lo va a leer coordinación y quizá la familia.', 'sticpa')
        . '"></textarea>';
    $html .= '</div>';
    $html .= '<div class="pl-field-row">';
    $html .= '<div class="pl-field pl-field--date">';
    $html .= '<label class="pl-field-label" for="pl-aviso-fecha">'
        . esc_html__('Cuándo', 'sticpa') . '</label>';
    // Por defecto hoy, y no se puede poner en el futuro.
    $html .= '<input type="date" id="pl-aviso-fecha" name="pl_aviso_fecha"'
        . ' value="' . esc_attr(date('Y-m-d', sticpa_pl_now())) . '"'
        . ' max="' . esc_attr(date('Y-m-d', sticpa_pl_now())) . '">';
    $html .= '</div>';
    $html .= '</div>';
    $html .= '<label class="pl-avi-check">'
        . '<input type="checkbox" name="pl_aviso_notificado" value="1">'
        . '<span>' . esc_html__('Ya he hablado con la familia', 'sticpa') . '</span></label>';
    $html .= '<button type="submit" class="pl-avi-submit" data-pl-confirm="'
        . esc_attr(sprintf(
            /* translators: %s: nombre del participante */
            __('¿Poner un aviso a %s? Coordinación lo verá.', 'sticpa'),
            $ficha['name']
        )) . '">' . esc_html__('Registrar el aviso', 'sticpa') . '</button>';
    $html .= '</form>';

    $html .= '</div>';
}

// ---------------------------------------------------------------------------
// Salud: los cinco campos, cada uno con su etiqueta
// ---------------------------------------------------------------------------

/* AQUÍ ABAJO, y con todos los campos. Lo urgente ya se ha dicho arriba en la
 * cajita —alergias e intolerancias, con su texto—, así que esto es la ficha
 * médica completa para cuando se busca un dato concreto: qué tratamiento
 * sigue, qué enfermedad tiene.
 *
 * Sí, las alergias salen dos veces. Es a propósito: la cajita de arriba es
 * para el vistazo de tres segundos y esta sección para la consulta, y quitar
 * el dato de una de las dos rompe justo el sitio donde se estaba mirando. */
$healthFields = array(
    'ajmcm_descripcion_allergies__c' => __('Alergias', 'sticpa'),
    'ajmcm_descripcion_intoler_c' => __('Intolerancias', 'sticpa'),
    'ajmcm_descripcion_tratam_c' => __('Tratamientos', 'sticpa'),
    'ajmcm_descripcion_enfermed_c' => __('Enfermedades', 'sticpa'),
    'ajmcm_descripcion_otros_c' => __('Otras patologías', 'sticpa'),
);
$health = '';
foreach ($healthFields as $field => $label) {
    if (trim($ficha[$field]) === '') {
        continue;   // una ficha sin nada de salud no enseña la tarjeta
    }
    $health .= '<div class="pl-data"><span class="pl-data-label">' . esc_html($label) . '</span>'
        . '<span class="pl-data-value">' . esc_html($ficha[$field]) . '</span></div>';
}
if ($health !== '') {
    $html .= '<div class="pl-sec">' . esc_html__('Salud', 'sticpa') . '</div>';
    $html .= '<div class="pl-list pl-list--data">' . $health . '</div>';
}

// ---------------------------------------------------------------------------
// Pañuelo: editable, con confirmación
// ---------------------------------------------------------------------------

$panuelos = sticpa_pl_panuelos();
$current = isset($panuelos[$ficha['ajmcm_panuelo_c']]) ? $ficha['ajmcm_panuelo_c'] : 'na';

$html .= '<div class="pl-sec">' . esc_html__('Pañuelo', 'sticpa') . '</div>';
$html .= '<form method="post" class="pl-panuelo" data-pl-panuelo>';
$html .= wp_nonce_field('pl_ficha_' . $contactId, 'pl_nonce', true, false);
$html .= '<div class="pl-panuelo-now">';
$html .= '<span class="pl-panuelo-dot" style="background:' . esc_attr($panuelos[$current]['color']) . '"></span>';
$html .= '<span class="pl-panuelo-label">' . esc_html($panuelos[$current]['label']) . '</span>';
$html .= '<button type="button" class="pl-panuelo-edit" data-pl-panuelo-edit>'
    . esc_html__('Cambiar', 'sticpa') . '</button>';
$html .= '</div>';

// Las opciones salen ocultas y las enseña el botón: cambiar el pañuelo tiene
// que costar dos toques a propósito.
$html .= '<div class="pl-panuelo-opts" data-pl-panuelo-opts hidden>';
foreach ($panuelos as $key => $meta) {
    if ($key === $current) {
        continue;
    }
    $html .= '<button type="submit" name="pl_panuelo" value="' . esc_attr($key) . '" class="pl-panuelo-opt"'
        . ' data-pl-confirm="' . esc_attr(sprintf(
            /* translators: 1: nombre del participante, 2: color del pañuelo */
            __('¿Cambiar el pañuelo de %1$s a %2$s?', 'sticpa'),
            $ficha['name'],
            $meta['label']
        )) . '">'
        . '<span class="pl-panuelo-dot" style="background:' . esc_attr($meta['color']) . '"></span>'
        . esc_html($meta['label'])
        . '</button>';
}
$html .= '</div>';
$html .= '</form>';

// ---------------------------------------------------------------------------
// Lo que se mira una vez al año: plegado, al final
// ---------------------------------------------------------------------------

/* AUTORIZACIONES Y DATOS PERSONALES (16/10/2026). La ficha tenía la mitad de
 * lo que el CRM sabe de un chaval —ni dirección, ni DNI, ni colegio— y lo que
 * tenía iba suelto. Ahora va todo, en dos pliegues `<details>` como los de la
 * ficha del monitor: cerrados, al fondo, y con lo que importa ya escrito en la
 * solapa para no tener que abrirlos. El correo de la familia va en su tarjeta
 * de «Contacto», con su teléfono.
 *
 * Todo sale de la MISMA lectura de la ficha y de la familia que ya se ha hecho
 * arriba: ni una llamada más. */
$sino = function ($raw) {
    $raw = trim((string) $raw);
    if ($raw === '1' || $raw === 'on' || $raw === 'true') {
        return array('yes', __('Sí', 'sticpa'));
    }
    if ($raw === '0' || $raw === 'off' || $raw === 'false') {
        return array('no', __('No', 'sticpa'));
    }
    // Un vacío no es un «no»: la ficha migrada llegó sin contestar.
    return array('warn', __('Sin contestar', 'sticpa'));
};
$pliegue = function ($titulo, $solapa, $cuerpo, $clase = '') {
    return '<details class="pl-fold' . ($clase !== '' ? ' ' . $clase : '') . '">'
        . '<summary class="pl-fold-sum">' . esc_html($titulo)
        . ($solapa !== '' ? '<span class="pl-fold-count">' . esc_html($solapa) . '</span>' : '')
        . '</summary>' . $cuerpo . '</details>';
};
$kv = function ($filas) {
    $out = '<div class="pl-list pl-list--data">';
    foreach ($filas as $label => $value) {
        $out .= '<div class="pl-kv"><span class="pl-kv-label">' . esc_html($label) . '</span>'
            . '<span class="pl-kv-value">' . $value . '</span></div>';
    }
    return $out . '</div>';
};

// --- Autorizaciones ----------------------------------------------------------
// Todas las que el CRM guarda de un menor, con «Sin contestar» donde no hay
// respuesta. En la solapa, lo que falla: «Todo autorizado» o «2 sin autorizar».
$autorizaciones = array(
    'ajmcm_soloacasa_c' => __('Irse solo/a a casa', 'sticpa'),
    'ajmcm_cesionimagenes_interne_c' => __('Cesión de imágenes', 'sticpa'),
    'ajmcm_menorwhatsapp_c' => __('Grupos de WhatsApp', 'sticpa'),
    'ajmcm_actividadesout_c' => __('Actividades fuera del centro', 'sticpa'),
    'ajmcm_aut_participar_c' => __('Participar en las actividades', 'sticpa'),
    'ajmcm_datossalud_c' => __('Uso de datos de salud', 'sticpa'),
    'ajmcm_acepta_lopd_c' => __('Protección de datos (LOPD)', 'sticpa'),
);
$filasAut = '';
$nNo = 0;
$nSin = 0;
foreach ($autorizaciones as $campo => $label) {
    list($tipo, $texto) = $sino(isset($ficha[$campo]) ? $ficha[$campo] : '');
    if ($tipo === 'no') {
        $nNo++;
    } elseif ($tipo === 'warn') {
        $nSin++;
    }
    $filasAut .= '<div class="pl-flagrow"><span>' . esc_html($label) . '</span>'
        . '<span class="pl-flag pl-flag--' . esc_attr($tipo) . '">' . esc_html($texto) . '</span></div>';
}
$solapaAut = array();
if ($nNo > 0) {
    /* translators: %d: autorizaciones denegadas */
    $solapaAut[] = sprintf(_n('%d sin autorizar', '%d sin autorizar', $nNo, 'sticpa'), $nNo);
}
if ($nSin > 0) {
    /* translators: %d: autorizaciones sin contestar */
    $solapaAut[] = sprintf(_n('%d sin contestar', '%d sin contestar', $nSin, 'sticpa'), $nSin);
}
if (!sticpa_pl_oculto($ficha, 'consents')) {
    $html .= $pliegue(
        __('Autorizaciones', 'sticpa'),
        empty($solapaAut) ? __('Todo autorizado', 'sticpa') : implode(' · ', $solapaAut),
        '<div class="pl-list pl-list--data">' . $filasAut . '</div>'
    );
}

// --- Datos personales ---------------------------------------------------------
$pers = array();
if ($ficha['birthdate'] !== '') {
    $ts = strtotime($ficha['birthdate']);
    $pers[__('Nacimiento', 'sticpa')] = esc_html($ts ? date_i18n('j F Y', $ts) : $ficha['birthdate']);
}
$doc = trim($ficha['stic_identification_number_c']);
if ($doc !== '') {
    $tipoDoc = sticpa_pl_enum_label('stic_identification_type_c', $ficha['stic_identification_type_c']);
    $pers[($tipoDoc !== '') ? $tipoDoc : __('Documento', 'sticpa')] = esc_html($doc);
}
// Sin género: «Sexo no, no aporta nada aquí» (PASAR-LISTA.md §6.4).
// La dirección en una línea.
$direccion = implode(', ', array_filter(array(
    trim($ficha['primary_address_street']),
    trim($ficha['primary_address_postalcode'] . ' ' . $ficha['primary_address_city']),
), 'strlen'));
if ($direccion !== '') {
    $pers[__('Dirección', 'sticpa')] = esc_html($direccion);
}
if (trim($ficha['ajmcm_centro_educativo_c']) !== '') {
    $pers[__('Centro educativo', 'sticpa')] = esc_html($ficha['ajmcm_centro_educativo_c']);
}
if (trim($ficha['email1']) !== '') {
    $pers[__('Correo', 'sticpa')] = '<a href="mailto:' . esc_attr($ficha['email1']) . '">' . esc_html($ficha['email1']) . '</a>';
}
if ($ficha['ajmcm_tallas_c'] !== '') {
    $pers[__('Talla', 'sticpa')] = esc_html($ficha['ajmcm_tallas_c']);
}
$etapaFicha = sticpa_pl_enum_label('ajmcm_etapa_c', $ficha['ajmcm_etapa_c']);
if ($etapaFicha !== '') {
    $pers[__('Etapa', 'sticpa')] = esc_html($etapaFicha);
}
$nivel = sticpa_pl_enum_label('ajmcm_nivel_com_c', $ficha['ajmcm_nivel_com_c']);
if ($nivel !== '') {
    $pers[__('Nivel COM', 'sticpa')] = esc_html($nivel);
}
if (trim($ficha['ajmcm_numero_persona_c']) !== '') {
    $pers[__('Nº de persona', 'sticpa')] = esc_html($ficha['ajmcm_numero_persona_c']);
}
if (!empty($pers)) {
    $html .= $pliegue(
        __('Datos personales', 'sticpa'),
        trim($ficha['primary_address_city']),
        $kv($pers)
    );
}

// Los avisos de comportamiento llegan cuando exista el módulo AVI_avisos
// (PASAR-LISTA-CAMPOS-CRM.md §6). No se pinta un bloque vacío: enseñar una
// sección que no hace nada es peor que no enseñarla.

// ---------------------------------------------------------------------------
// Anterior / siguiente
// ---------------------------------------------------------------------------

/* Leer varias fichas seguidas sin volver al índice entre una y otra. Es lo que
 * hace falta para prepararse un sábado: te lees el grupo entero de una sentada.
 *
 * Va al FINAL porque leer una ficha es bajar hasta abajo, y aquí es donde se
 * decide pasar a la siguiente.
 *
 * La lista es la del grupo, que ya está cargada y ordenada por apellido: esto
 * no cuesta ni una llamada más. Y NO depende de la sesión —que era justo la
 * pega de llegar por marcar—, así que los enlaces no arrastran `sesion`: si se
 * está leyendo, no se está marcando.
 *
 * `vengo` sí viaja: si vuelves atrás desde la cuarta ficha, vuelves al sitio
 * del que saliste, no a la lista de marcar. */
$html .= sticpa_pl_pager_html(
    sticpa_pl_vecinos($people['participants'], $contactId),
    function ($p) use ($groupId, $vengo, $vueltaSesion) {
        return '?internalpage=single_stic_pasar_lista_ficha'
            . '&participante=' . rawurlencode($p['id'])
            . '&grupo=' . rawurlencode($groupId)
            . ($vengo !== '' ? '&vengo=' . rawurlencode($vengo) : '')
            // La fecha de la lista de la que se viene, solo para la vuelta.
            . ($vengo === '' && $vueltaSesion !== '' ? '&vsesion=' . rawurlencode($vueltaSesion) : '');
    }
);
