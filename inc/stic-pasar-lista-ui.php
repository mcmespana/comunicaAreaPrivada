<?php
/**
 * PASAR LISTA — piezas de HTML reutilizadas por las pantallas.
 * ----------------------------------------------------------------------------
 * Los glifos, la fila de la lista, la leyenda y la hoja de estados. Están aquí
 * y no en las páginas para que el círculo verde de "vino" sea EL MISMO en la
 * lista, en la leyenda y en la hoja: si cada pantalla se pinta su propio SVG,
 * al mes hay tres checks distintos.
 *
 * Estilos: css/pasar-lista.css · Interacción: js/stic-pasar-lista.js
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Los cuatro glifos de estado, siempre los cuatro.
 *
 * Se pintan todos y el CSS enseña el del estado actual (`[data-state]`), en vez
 * de decidirlo en PHP: así el JS cambia un atributo y ya está, sin tener que
 * reconstruir HTML al marcar.
 */
function sticpa_pl_glyphs()
{
    return '<svg class="pl-glyph-check" viewBox="0 0 24 24" stroke-width="3.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>'
        . '<svg class="pl-glyph-half" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a10 10 0 0 1 0 20Z"/></svg>'
        . '<svg class="pl-glyph-dash" viewBox="0 0 24 24" stroke-width="3.2" stroke-linecap="round" aria-hidden="true"><path d="M6 12h12"/></svg>'
        . '<svg class="pl-glyph-cross" viewBox="0 0 24 24" stroke-width="3.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>';
}

/** Un glifo suelto, para la leyenda y la hoja. */
function sticpa_pl_glyph($which)
{
    switch ($which) {
        case 'check':
            return '<svg class="pl-glyph-check" viewBox="0 0 24 24" stroke-width="3.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>';
        case 'half':
            return '<svg class="pl-glyph-half" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a10 10 0 0 1 0 20Z"/></svg>';
        case 'dash':
            return '<svg class="pl-glyph-dash" viewBox="0 0 24 24" stroke-width="3.6" stroke-linecap="round" aria-hidden="true"><path d="M6 12h12"/></svg>';
        case 'cross':
            return '<svg class="pl-glyph-cross" viewBox="0 0 24 24" stroke-width="3.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>';
    }
    return '';
}

/** Iconos sueltos de la pantalla (chevron, reloj, info…). */
function sticpa_pl_icon($which)
{
    $icons = array(
        'back' => '<path d="m15 18-6-6 6-6"/>',
        'next' => '<path d="m9 18 6-6-6-6"/>',
        'down' => '<path d="m6 9 6 6 6-6"/>',
        'clock' => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
        'info' => '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/>',
        'check' => '<path d="M20 6 9 17l-5-5"/>',
        'skip' => '<path d="m5 4 10 8-10 8V4Z"/><path d="M19 5v14"/>',
        'refresh' => '<path d="M21 12a9 9 0 1 1-2.6-6.4"/><path d="M21 3v6h-6"/>',
        // La lupa del buscador del árbol de grupos.
        'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        // Las barras del botón de «Resumen de grupos» (artboard `Main`).
        'chart' => '<path d="M4 20V10"/><path d="M10 20V4"/><path d="M16 20v-6"/><path d="M22 20H2"/>',
        // El calendario de la entrada a los eventos (pasar lista en una salida).
        'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        // La persona con anillo de la tarjeta de «participantes sin grupo».
        'person' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="10" r="2.6"/><path d="M7.5 18a4.8 4.8 0 0 1 9 0"/>',
        // El triángulo de aviso: lo que reclama algo, no lo que informa. Se usa
        // en el título de las listas pendientes y en nada decorativo.
        'warn' => '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
        'pencil' => '<path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>',
        // El candado: algo que la delegación no deja ver (inc/stic-privacidad.php).
        'lock' => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        // El «+» de los botones que abren un alta (una reunión nueva).
        'plus' => '<path d="M12 5v14"/><path d="M5 12h14"/>',
    );
    if (!isset($icons[$which])) {
        return '';
    }
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . $icons[$which] . '</svg>';
}

/**
 * Una fila de la lista de marcado.
 *
 * `$person` viene de sticpa_pl_group_people(); `$state` es la clave del CRM o ''.
 * Es un <button> y no un <div> con onclick: así lo alcanza el teclado y lo
 * anuncia el lector de pantalla sin tener que añadir roles a mano.
 */
/**
 * El AVATAR de una persona: su foto si la tiene, y si no sus iniciales.
 *
 * La foto se pide al endpoint `stic_pl_photo`, que la sirve como miniatura
 * cacheada en disco — no va incrustada en el HTML. Si esa persona no tiene
 * foto, el endpoint contesta 404 y el `onerror` deja las iniciales, que están
 * DEBAJO desde el principio: así no hay salto ni hueco mientras carga, y sin
 * JavaScript se ven las iniciales de siempre.
 *
 * @param bool $conFoto false donde no se quiera pagar la descarga (una lista
 *                      larga son tantas peticiones como filas).
 */
function sticpa_pl_avatar_html($person, $conFoto = false, $clase = 'pl-avatar')
{
    $ini = isset($person['initials']) ? $person['initials'] : '';
    // `aria-hidden`: las iniciales y la foto son decoración — el nombre va al
    // lado, y un lector de pantalla que lea «ese ve» antes de «Solete
    // Valverde» solo estorba.
    $out = '<span class="' . esc_attr($clase) . '" aria-hidden="true">' . esc_html($ini);
    // `foto` (del mapa de relaciones): '' = sabemos que no tiene, y no se pide
    // — en una lista de doscientos son doscientas peticiones menos; un hash =
    // tiene, y va en la URL para que el móvil la guarde un año; sin la clave
    // = no se sabe, y se pide como siempre.
    $foto = (is_array($person) && array_key_exists('foto', $person)) ? (string) $person['foto'] : null;
    if ($conFoto && !empty($person['id']) && $foto !== '') {
        $src = admin_url('admin-post.php?action=stic_pl_photo&persona=' . rawurlencode($person['id'])
            . ($foto !== null ? '&v=' . rawurlencode($foto) : ''));
        // En segundo plano: perezosa, decodificada fuera del hilo principal y
        // con prioridad baja, para que nunca compita con la página.
        $out .= '<img class="pl-avatar-img" src="' . esc_url($src) . '" alt=""'
            . ' loading="lazy" decoding="async" fetchpriority="low"'
            . ' onerror="this.remove()">';
    }
    $out .= '</span>';
    return $out;
}

/**
 * EL BUSCADOR, en un solo sitio.
 *
 * Nació en el árbol de grupos y ahora lo usan las dos pantallas. Filtra lo YA
 * PINTADO, en el navegador: ni una consulta más, ni una recarga. Quien lo
 * pinta decide sobre qué filtra (grupos o personas); el JavaScript de
 * `stic-pasar-lista.js` se encarga del resto.
 *
 * @param string $placeholder lo que se busca en esta pantalla, en su idioma.
 * @param string $aria        etiqueta para el lector de pantalla.
 */
function sticpa_pl_buscador_html($placeholder, $aria = '')
{
    if ($aria === '') {
        $aria = __('Buscar', 'sticpa');
    }
    $html = '<div class="pl-search">';
    $html .= sticpa_pl_icon('search');
    $html .= '<input type="search" data-pl-filter'
        . ' placeholder="' . esc_attr($placeholder) . '"'
        . ' aria-label="' . esc_attr($aria) . '"'
        . ' autocomplete="off" enterkeyhint="search">';
    $html .= '</div>';
    return $html;
}

/**
 * El «no hay nada que coincida» del buscador.
 *
 * Va oculto y lo enseña el JavaScript cuando el filtro deja la lista vacía. Va
 * SIEMPRE al final de lo filtrable, no junto al cuadro de búsqueda: escribir y
 * ver desaparecer todo sin una palabra se lee como que la pantalla se ha roto.
 */
function sticpa_pl_buscador_vacio_html($msg = '')
{
    if ($msg === '') {
        $msg = __('Nada coincide con lo que buscas.', 'sticpa');
    }
    return '<p class="pl-search-empty" data-pl-filter-empty hidden>' . esc_html($msg) . '</p>';
}

/**
 * El recuento de un grupo: «12 chavalines · 2 monitores».
 *
 * «Chavalines», y en todas las pastillas y recuentos de gente de Pasar Lista y
 * Mis grupos: lo decidió el propietario el 10/10/2026 (plan 043, fila 4). Antes
 * una sección decía «chavales» y la otra «participantes» para el mismo número.
 *
 * Se cuenta la gente que de verdad se ha pintado, no el recuento nocturno del
 * grupo: aquí el mapa de relaciones ya está cargado, así que contar es gratis y
 * el número es el de ahora mismo. El recuento del Guardián sigue siendo el que
 * usa el árbol de Pasar Lista, donde no se recorre la gente
 * (PASAR-LISTA-RECUENTOS.md).
 *
 * Los monitores solo salen si los hay: «· 0 monitores» en un grupo de MIC es
 * un dato que nadie ha pedido y que además alarma.
 */
function sticpa_pl_recuento_texto($nParticipantes, $nMonitores = 0)
{
    $nParticipantes = (int) $nParticipantes;
    $nMonitores = (int) $nMonitores;

    $bits = array(sprintf(
        /* translators: %d: cuántos participantes tiene el grupo */
        _n('%d chavalín', '%d chavalines', $nParticipantes, 'sticpa'),
        $nParticipantes
    ));
    if ($nMonitores > 0) {
        $bits[] = sprintf(
            /* translators: %d: cuántos monitores tiene el grupo */
            _n('%d monitor', '%d monitores', $nMonitores, 'sticpa'),
            $nMonitores
        );
    }
    return implode(' · ', $bits);
}

/**
 * LAS MARCAS DE UNA PERSONA en la lista del grupo (plan 043, fila 9; F3).
 *
 * A las 18:00 la pregunta es «¿quién se puede ir solo?», y antes de subir
 * fotos, «¿quién no puede salir?». Eso estaba ficha a ficha. Aquí va una
 * pastilla de texto pequeña por cosa, debajo del nombre y como mucho cuatro
 * —`sticpa_pl_marcas_de()` decide cuáles—, sin color de alarma salvo la de
 * salud, y sin iconos: una fila de símbolos es lo que design.md §8 no quiere,
 * y un icono que solo se explica en un `title` no se explica en el móvil. El
 * `title` de cada pastilla solo amplía lo que ya se lee.
 *
 * Las de salud NO dicen cuál ni qué (la menor, «Otras patologías», tampoco):
 * el detalle está en la ficha. Ni en el texto
 * ni en un atributo, porque estas pantallas se guardan en el móvil.
 *
 * @param string[] $marcas claves de `sticpa_pl_marcas_de()`.
 */
function sticpa_pl_marcas_html($marcas, $personaId = '')
{
    $textos = array(
        'no_solo' => array(__('No se va solo/a', 'sticpa'), __('No tiene autorización para irse solo/a a casa', 'sticpa')),
        'sin_fotos' => array(__('Sin fotos', 'sticpa'), __('No autoriza la cesión de imágenes', 'sticpa')),
        'salud' => array(__('Alergia o tratamiento', 'sticpa'), __('Tiene alergias, intolerancias o tratamientos: el detalle está en su ficha', 'sticpa')),
        'patologias' => array(__('Otras patologías', 'sticpa'), __('Tiene enfermedades u otras patologías: el detalle está en su ficha', 'sticpa')),
    );
    $out = '';
    $personaId = function_exists('sticpa_pl_safe_id') ? sticpa_pl_safe_id($personaId) : '';
    foreach ((array) $marcas as $m) {
        if (!isset($textos[$m])) {
            continue;
        }
        /* LA DE SALUD SE PUEDE TOCAR (16/10/2026, lo pidió el propietario): un
         * globo con las alergias y tratamientos, sin abrir la ficha. El texto
         * NO va en el HTML —estas pantallas se guardan en el móvil—: lo pide
         * el globo al tocar, a `stic_pl_salud`, que contesta `no-store` y con
         * la misma autorización que las fotos. Aquí solo viaja a quién
         * preguntar. Solo donde la fila es un enlace (Grupos y fichas): en la
         * lista de marcar la fila es un botón, y un botón dentro de otro no se
         * puede tocar. */
        if (($m === 'salud' || $m === 'patologias') && $personaId !== '' && function_exists('admin_url')) {
            $url = admin_url('admin-post.php?action=stic_pl_salud&persona=' . rawurlencode($personaId));
            $out .= '<span class="pl-marca pl-marca--' . esc_attr($m) . ' pl-marca--tap" role="button" tabindex="0"'
                . ' aria-haspopup="dialog" data-pl-salud="' . esc_url($url) . '"'
                . ' aria-label="' . esc_attr($textos[$m][0] . ': ' . __('ver el detalle', 'sticpa')) . '">'
                . esc_html($textos[$m][0]) . '</span>';
            continue;
        }
        $out .= '<span class="pl-marca pl-marca--' . esc_attr($m) . '" title="' . esc_attr($textos[$m][1]) . '">'
            . esc_html($textos[$m][0]) . '</span>';
    }
    return ($out === '') ? '' : '<span class="pl-marcas">' . $out . '</span>';
}

/**
 * La nota al pie de los grupos que la casilla del CRM deja fuera.
 *
 * En gris pequeño y al final: es una nota al pie, no un aviso. Pero tiene que
 * estar, porque un grupo que existe y no aparece, sin explicación, se lee como
 * que la pantalla está rota. No cuesta una llamada: el número lo dejó contado
 * `sticpa_pl_groups()` al filtrar.
 */
function sticpa_pl_grupos_ocultos_html($objSCP)
{
    $ocultos = sticpa_pl_grupos_ocultos($objSCP);
    if ($ocultos <= 0) {
        return '';
    }
    return '<p class="pl-footnote">' . esc_html(sprintf(
        /* translators: %d: cuántos grupos no salen */
        _n(
            '%d grupo más en el CRM sin marcar para Pasar Lista.',
            '%d grupos más en el CRM sin marcar para Pasar Lista.',
            $ocultos,
            'sticpa'
        ),
        $ocultos
    )) . '</p>';
}

/**
 * Una persona como ENLACE a su ficha, con la misma pinta que una fila de lista.
 *
 * Es la fila de «Mis grupos». No reutiliza `sticpa_pl_row_html()` a propósito:
 * aquella es un `<button>` que marca asistencia y lleva su gesto largo, su
 * anillo y su hoja de estados. Aquí no se marca nada — se lee — y meter un
 * modo dentro de aquella sería arriesgar la pantalla que de verdad importa un
 * sábado para ahorrarse veinte líneas.
 *
 * Lo que SÍ se reutiliza es todo lo visible: las mismas clases, el mismo
 * avatar, la misma tipografía, la misma flecha. Se ve igual porque ES igual.
 */
function sticpa_pl_person_link_html($person, $href, $sub = '', $extra = '', $conFoto = false, $marcas = array(), $attrs = array())
{
    // `data-pl-sin-fotos` es lo que mira el filtro «¿Quién no puede salir en
    // fotos?» de Mis grupos. Solo esa marca: la de salud no se dice en el HTML.
    // `$attrs`: atributos `data-*` de quien pinta la fila (el curso, para los
    // chips de Grupos y fichas). Se escapan aquí.
    $html = '<a class="pl-rowwrap pl-rowlink" href="' . esc_url($href) . '"'
        . (in_array('sin_fotos', (array) $marcas, true) ? ' data-pl-sin-fotos' : '')
        . sticpa_pl_attrs_html($attrs) . '>';
    $html .= sticpa_pl_avatar_html($person, $conFoto);
    $html .= '<span class="pl-row-body">';
    $html .= '<span class="pl-name">' . esc_html($person['name']) . '</span>';
    $html .= sticpa_pl_marcas_html($marcas, isset($person['id']) ? $person['id'] : '');
    if ($sub !== '') {
        $html .= '<span class="pl-rowsub">' . esc_html($sub) . '</span>';
    }
    if ($extra !== '') {
        $html .= '<span class="pl-note" style="color:var(--danger-dark)">' . esc_html($extra) . '</span>';
    }
    $html .= '</span>';
    $html .= '<span class="pl-detail pl-detail--static">' . sticpa_pl_icon('next') . '</span>';
    $html .= '</a>';
    return $html;
}

/** Atributos sueltos (` data-x="y"`), escapados. Solo nombres `data-*`. */
function sticpa_pl_attrs_html($attrs)
{
    $out = '';
    foreach ((array) $attrs as $k => $v) {
        $k = strtolower((string) $k);
        if (!preg_match('/^data-[a-z0-9-]+$/', $k)) {
            continue;
        }
        $out .= ($v === true) ? ' ' . $k : ' ' . $k . '="' . esc_attr((string) $v) . '"';
    }
    return $out;
}

/**
 * DE DÓNDE VIENES, para poder volver ahí.
 *
 * La ficha se abre desde dos sitios muy distintos: desde la lista de marcar —y
 * entonces volver es volver a marcar, en mitad de un sábado— y desde «Mis
 * grupos», donde volver a marcar sería justo el precio que esa pantalla existe
 * para no pagar.
 *
 * `vengo` lo dice, y solo acepta valores CONOCIDOS: lo que venga en la URL nunca
 * se convierte en un enlace tal cual, ni se propaga de una ficha a la siguiente.
 * Esta función es la lista blanca, y devuelve '' para todo lo demás.
 */
function sticpa_pl_vengo_modo($vengo)
{
    $vengo = (string) $vengo;
    $conocidos = array('grupo', 'grupos', 'cursos', 'az', 'monitores', 'resumen');
    return in_array($vengo, $conocidos, true) ? $vengo : '';
}

/**
 * El enlace de vuelta que corresponde a un `vengo`, o '' si no es de los
 * nuestros. La lista blanca está en `sticpa_pl_vengo_modo()`, en un solo sitio.
 */
function sticpa_pl_vengo_url($vengo, $vgrupo = '')
{
    $vengo = sticpa_pl_vengo_modo($vengo);
    $base = '?internalpage=single_stic_mis_grupos';

    if ($vengo === 'grupo') {
        $vgrupo = sticpa_pl_safe_id($vgrupo);
        return ($vgrupo !== '') ? ($base . '&grupo=' . rawurlencode($vgrupo)) : $base;
    }
    if ($vengo === 'grupos' || $vengo === 'cursos' || $vengo === 'az') {
        return $base . '&ver=' . $vengo;
    }
    if ($vengo === 'monitores') {
        // El directorio de monitores vive en Coordinación desde el 28/09/2026.
        return '?internalpage=single_stic_coordinacion';
    }
    if ($vengo === 'resumen') {
        // Del nombre de quien lleva un grupo en el Resumen (plan 042, COO-7):
        // se vuelve a seguir repasando huecos.
        return '?internalpage=single_stic_pasar_lista_resumen';
    }
    return '';
}

/**
 * DE DÓNDE SE VIENE, para la flecha de volver (plan 042, COO-3).
 *
 * Al Resumen se llega desde Pasar lista y desde Coordinación, y a una lista
 * desde el árbol de grupos y desde el Resumen: la flecha tiene que volver por
 * donde se entró, no a un sitio fijo. `desde` viaja en la URL y, como `vengo`,
 * solo acepta valores CONOCIDOS: lo que llegue nunca se convierte en un enlace
 * tal cual. Esta es la lista blanca, en un solo sitio.
 *
 * `resumen-coordinacion` es el Resumen al que se llegó desde Coordinación: así
 * la vuelta de una lista lleva al Resumen y la del Resumen, a Coordinación.
 */
function sticpa_pl_desde($raw)
{
    $raw = (string) $raw;
    return in_array($raw, array('coordinacion', 'resumen', 'resumen-coordinacion'), true) ? $raw : '';
}

/** El enlace de vuelta de un `desde` de la lista blanca, o '' si no lo es. */
function sticpa_pl_desde_url($desde)
{
    switch (sticpa_pl_desde($desde)) {
        case 'coordinacion':
            return '?internalpage=single_stic_coordinacion';
        case 'resumen':
            return '?internalpage=single_stic_pasar_lista_resumen';
        case 'resumen-coordinacion':
            return '?internalpage=single_stic_pasar_lista_resumen&desde=coordinacion';
    }
    return '';
}

/**
 * Los vecinos de alguien en una lista: quién va antes, quién después y en qué
 * posición está.
 *
 * Es lo que hace falta para leer varias fichas seguidas sin volver al índice
 * entre una y otra. La lista es la que ya tiene la pantalla —la gente del
 * grupo, que llega ordenada por apellido—, así que esto no cuesta nada.
 *
 * NO da la vuelta al final a propósito: llegar al último y volver al primero
 * sin avisar es leer dos veces la misma ficha creyendo que se avanza.
 */
function sticpa_pl_vecinos($lista, $id)
{
    $lista = array_values($lista);
    $out = array('prev' => null, 'next' => null, 'pos' => 0, 'total' => count($lista));
    foreach ($lista as $i => $p) {
        if (!isset($p['id']) || $p['id'] !== $id) {
            continue;
        }
        $out['pos'] = $i + 1;
        if ($i > 0) {
            $out['prev'] = $lista[$i - 1];
        }
        if ($i + 1 < count($lista)) {
            $out['next'] = $lista[$i + 1];
        }
        break;
    }
    return $out;
}

/**
 * El pie de «anterior / siguiente» de una ficha.
 *
 * Va AL FINAL y no en la cabecera: leer una ficha es bajar hasta abajo, y el
 * sitio donde se decide pasar a la siguiente es donde se acaba la anterior.
 *
 * Lleva el NOMBRE de quien viene, no solo una flecha: saber a quién pasas es lo
 * que convierte esto en «me leo el grupo entero» en vez de en un botón a
 * ciegas. Y en medio, la posición: sin ella no se sabe cuánto queda.
 *
 * @param callable $href recibe la persona y devuelve su URL.
 */
function sticpa_pl_pager_html($vecinos, $href)
{
    if (empty($vecinos['prev']) && empty($vecinos['next'])) {
        return '';   // una sola ficha: un pie que no lleva a ningún sitio es ruido
    }

    $lado = function ($p, $dir) use ($href) {
        $clase = 'pl-pager-side pl-pager-side--' . $dir;
        if (empty($p)) {
            // El hueco se mantiene: sin él, el «siguiente» del último se
            // desplaza al centro y parece otro botón.
            return '<span class="' . $clase . ' pl-pager-side--none" aria-hidden="true"></span>';
        }
        $etiqueta = ($dir === 'prev') ? __('Anterior', 'sticpa') : __('Siguiente', 'sticpa');
        $out = '<a class="' . $clase . '" href="' . esc_url($href($p)) . '">';
        if ($dir === 'prev') {
            $out .= '<span class="pl-pager-arrow">' . sticpa_pl_icon('back') . '</span>';
        }
        $out .= '<span class="pl-pager-body">'
            . '<span class="pl-pager-label">' . esc_html($etiqueta) . '</span>'
            . '<span class="pl-pager-name">' . esc_html($p['name']) . '</span>'
            . '</span>';
        if ($dir === 'next') {
            $out .= '<span class="pl-pager-arrow">' . sticpa_pl_icon('next') . '</span>';
        }
        return $out . '</a>';
    };

    $html = '<nav class="pl-pager" aria-label="' . esc_attr__('Otras fichas del grupo', 'sticpa') . '">';
    $html .= $lado(isset($vecinos['prev']) ? $vecinos['prev'] : null, 'prev');
    if (!empty($vecinos['total']) && !empty($vecinos['pos'])) {
        $html .= '<span class="pl-pager-pos">' . esc_html(sprintf(
            /* translators: 1: posición de esta ficha, 2: cuántas hay en el grupo */
            __('%1$d de %2$d', 'sticpa'),
            $vecinos['pos'],
            $vecinos['total']
        )) . '</span>';
    }
    $html .= $lado(isset($vecinos['next']) ? $vecinos['next'] : null, 'next');
    $html .= '</nav>';
    return $html;
}

/**
 * `$motiveEnNota`: si el motivo se dice también bajo el nombre, y no solo en la
 * hoja. En la lista de MONITORES sí: una falta a una reunión se habla, y el
 * porqué tiene que verse sin abrir nada. En la de los chavales no, por ahora:
 * tiene su diseño medido y ahí el motivo pesa menos (26/09/2026).
 */
function sticpa_pl_row_html($person, $state, $streak = 0, $fichaUrl = '', $sub = '', $motive = '', $aviso = '', $track = null, $motiveEnNota = false, $marcas = array(), $opcional = false)
{
    $states = sticpa_pl_states();
    $state = sticpa_pl_is_state($state) ? $state : '';

    $warn = '';
    if ($streak >= sticpa_pl_streak_threshold()) {
        $warn = sprintf(
            /* translators: %d: número de ausencias consecutivas */
            _n('%d ausencia seguida', '%d ausencias seguidas', $streak, 'sticpa'),
            $streak
        );
    }
    // Un aviso ya escrito por quien llama —el seguimiento de un monitor— usa el
    // mismo sitio y el mismo rojo que la racha de ausencias de un chaval: es el
    // mismo mensaje («a esta persona hay que mirarla») y no merece un segundo
    // idioma en la misma lista.
    if ($aviso !== '') {
        $warn = $aviso;
    }

    // La nota bajo el nombre: el estado del gesto largo (que si no, es invisible)
    // y el aviso de ausencias seguidas, que solo sale si son SEGUIDAS. El JS la
    // recompone al marcar, y por eso el aviso viaja también en `data-warn`.
    $notes = array();
    $noteClass = '';
    if ($state === 'partial' || $state === 'no_justified') {
        $notes[] = $states[$state]['label'];
        $noteClass = 'style="color:' . esc_attr($states[$state]['ink']) . '"';
    }
    if ($warn !== '') {
        $notes[] = $warn;
        $noteClass = 'style="color:var(--danger-dark)"';
    }
    // El motivo, AL FINAL: «Justificada · Examen en la universidad». La nota
    // va en una línea y se corta con puntos suspensivos, y si algo se corta
    // tiene que ser el motivo (entero está en la hoja), nunca el aviso rojo.
    // Mismo criterio que el JS (`paintNote`), que la recompone al marcar.
    if ($motiveEnNota && $state !== '' && trim((string) $motive) !== '') {
        $notes[] = trim((string) $motive);
    }
    $note = implode(' · ', $notes);

    $html = '<button type="button" class="pl-row" data-state="' . esc_attr($state) . '"'
        . ' data-contact="' . esc_attr($person['id']) . '"'
        . ' data-warn="' . esc_attr($warn) . '"'
        . ' data-motive="' . esc_attr($motive) . '"'
        . ($motiveEnNota ? ' data-motive-note' : '')
        // Monitor sin grupo de Pasar Lista: arranca sin marcar y el toque solo
        // anota si ha venido (el JS cicla «- → vino → no vino → -»).
        . ($opcional ? ' data-optional' : '')
        . ' data-name="' . esc_attr($person['name']) . '"'
        . ' data-initials="' . esc_attr($person['initials']) . '"'
        . ' data-label-partial="' . esc_attr($states['partial']['label']) . '"'
        . ' data-label-no_justified="' . esc_attr($states['no_justified']['label']) . '"'
        // Para el lector de pantalla (plan 042, PL-11): los estados que NO se
        // dicen ya con palabras en la nota de debajo del nombre.
        . ' data-label-yes="' . esc_attr($states['yes']['label']) . '"'
        . ' data-label-no_unjustified="' . esc_attr($states['no_unjustified']['label']) . '"'
        . ' data-label-none="' . esc_attr__('Sin marcar', 'sticpa') . '">';

    /* SIN `aria-label` EN LA FILA (plan 042, PL-11). Sustituía a todo el
     * contenido: VoiceOver decía «Lucía Ferrer Albiol, botón» estuviera
     * marcada o no, y la nota («Parcial», «3 ausencias seguidas») no se
     * anunciaba nunca. Ahora el nombre del botón es su texto: el nombre, la
     * nota y el estado, que el JS rellena en `setState()`. Las iniciales del
     * avatar se callan: leídas son ruido («L F»). */
    $srState = '';
    if ($state === '') {
        $srState = __('Sin marcar', 'sticpa');
    } elseif ($state === 'yes' || $state === 'no_unjustified') {
        $srState = $states[$state]['label'];
    }
    $html .= '<span class="pl-avatar" aria-hidden="true">' . esc_html($person['initials']) . '</span>';
    $html .= '<span class="pl-row-body">';
    $html .= '<span class="pl-name">' . esc_html($person['name']) . '</span>';
    $html .= '<span class="sr-only" data-pl-sr-state>' . ($srState !== '' ? esc_html(', ' . $srState) : '') . '</span>';
    // Las marcas del grupo («No se va solo/a», «Sin fotos»…), solo en la
    // lista de los chavales: quien llama las pasa (plan 043, fila 9).
    $html .= sticpa_pl_marcas_html($marcas);
    // Línea fija: los grupos de un monitor. Es lo que distingue a dos personas
    // con el mismo nombre de pila y lo que explica por qué están en esta lista.
    if ($sub !== '' || $track !== null) {
        $html .= '<span class="pl-rowsub">';
        if ($sub !== '') {
            $html .= esc_html($sub);
        }
        /* EL PORCENTAJE, CALLADO. (ROADMAP «ausencias de monitores», 28/08/2026.)
         *
         * Coordinación quiere el número, pero treinta porcentajes en fila no se
         * leen: todos pesan lo mismo y ninguno destaca. Así que va pequeño, gris
         * y al final de la línea que ya explica de qué grupo es cada uno — se
         * encuentra cuando se busca y no compite cuando se escanea.
         *
         * Lo que SÍ salta a la vista sigue siendo la nota roja de debajo, que
         * solo sale cuando hay algo que mirar. Este número no la sustituye: la
         * acompaña, para poder comparar dos monitores sin abrir sus fichas.
         *
         * Con menos sesiones marcadas que el mínimo no se pinta nada: con dos
         * datos un porcentaje es una anécdota, y una anécdota con pinta de dato
         * es peor que ningún dato. */
        if (is_array($track)) {
            $u = sticpa_pl_seguimiento_umbrales();
            $pct = (int) $track['pct'];
            if ($pct >= 0 && (int) $track['counted'] >= (int) $u['minimo_para_opinar']) {
                $flojo = ($pct < (int) $u['pct_minimo']);
                $html .= '<span class="pl-rowpct' . ($flojo ? ' pl-rowpct--bajo' : '') . '"'
                    . ' title="' . esc_attr(sprintf(
                        /* translators: 1: a cuántas vino, 2: cuántas se contaron */
                        __('Vino a %1$d de %2$d sesiones marcadas', 'sticpa'),
                        (int) $track['attended'],
                        (int) $track['counted']
                    )) . '">' . esc_html(sprintf(
                        /* translators: %d: porcentaje de asistencia */
                        __('%d %%', 'sticpa'),
                        $pct
                    )) . '</span>';
            }
        }
        $html .= '</span>';
    }
    $html .= '<span class="pl-note" data-pl-state-note ' . $noteClass
        . ($note === '' ? ' hidden' : '') . '>' . esc_html($note) . '</span>';
    $html .= '</span>';

    // El anillo del gesto largo va DENTRO del círculo, y se dibuja siempre: lo
    // enseña y lo llena el CSS cuando la fila está en `is-holding`. Pintarlo
    // desde el principio evita insertar nodos en medio de un gesto.
    $html .= '<span class="pl-mark">' . sticpa_pl_glyphs()
        . '<svg class="pl-hold-ring-svg" viewBox="0 0 44 44" aria-hidden="true">'
        . '<circle cx="22" cy="22" r="20"/></svg>'
        . '</span>';
    $html .= '</button>';

    // La flecha va FUERA del botón de marcar: dos controles anidados no se
    // pueden separar con el teclado, y aquí son dos acciones distintas.
    if ($fichaUrl !== '') {
        $html .= '<a class="pl-detail" data-pl-detail href="' . esc_url($fichaUrl) . '"'
            . ' aria-label="' . esc_attr(sprintf(
                /* translators: %s: nombre del participante */
                __('Ver la ficha de %s', 'sticpa'),
                $person['name']
            )) . '">' . sticpa_pl_icon('next') . '</a>';
    }

    return '<div class="pl-rowwrap">' . $html . '</div>';
}

/**
 * La leyenda de los cuatro círculos, más el chip del gesto largo.
 *
 * Va debajo de la lista y no en cada fila: el color y el glifo se aprenden una
 * vez y así la lista queda limpia. El chip de "mantén pulsado" es obligatorio,
 * no decorativo: sin él, parcial y justificada no existen para el usuario.
 *
 * `$monitores`: la pista de la lista de MONITORES. Ahí el toque pone y quita
 * faltas (no hay «sin marcar») y lo que vive en el gesto largo importa más: en
 * una reunión, justificar la falta y escribir el porqué es lo que se viene a
 * dejar apuntado. Si la pista no lo dice, el motivo no existe para nadie.
 */
function sticpa_pl_legend_html($monitores = false)
{
    $states = sticpa_pl_states();
    $order = array('yes' => 'yes', 'partial' => 'partial', 'just' => 'no_justified', 'no' => 'no_unjustified');

    $html = '<div class="pl-legend">';
    foreach ($order as $css => $key) {
        $html .= '<span class="pl-legend-item">'
            . '<span class="pl-legend-dot pl-legend-dot--' . esc_attr($css) . '">'
            . sticpa_pl_glyph($states[$key]['glyph']) . '</span>'
            . '<span class="pl-legend-label">' . esc_html($states[$key]['label']) . '</span>'
            . '</span>';
    }
    $html .= '</div>';

    /* UNA SOLA EXPLICACIÓN DEL GESTO (plan 042, PL-10). Había un chip
     * «Mantén pulsado» con borde, fondo y letra de marca —parecía un botón
     * secundario y no hacía nada— y justo debajo la nota lo repetía. Se queda
     * la nota, y el anillo que late (lo que hace que el gesto se descubra)
     * pasa a ser su icono. */
    $ring = '<span class="pl-hold-ring" aria-hidden="true"></span>';

    if ($monitores) {
        $html .= '<p class="pl-hint pl-hint--hold">' . $ring . '<span>'
            . sprintf(
                /* translators: %s: "marcar una falta" en negrita */
                esc_html__('Toca la fila para %s. Mantén pulsado para justificarla y escribir el motivo.', 'sticpa'),
                '<strong>' . esc_html__('marcar una falta', 'sticpa') . '</strong>'
            )
            . '</span></p>';
        return $html;
    }

    $html .= '<p class="pl-hint pl-hint--hold">' . $ring . '<span>'
        . sprintf(
            /* translators: %s: "vino / no vino" en negrita */
            esc_html__('Toca la fila para %s. Mantén pulsado para parcial o justificar.', 'sticpa'),
            '<strong>' . esc_html__('vino / no vino', 'sticpa') . '</strong>'
        )
        . '</span></p>';

    return $html;
}

/**
 * El «Vincular a un grupo» de una fila: el desplegable con los grupos de la
 * delegación y su botón. Lo usan la vista «Sin grupo» de Mis grupos (chavales y
 * monitores) y la ficha de un monitor sin grupo, y lo recoge
 * `sticpa_pl_assign_post()`.
 *
 * El desplegable se llama `pl_assign_group[<relación>]` y no igual en todas las
 * filas: van varias en el mismo formulario y PHP se quedaba con el ÚLTIMO.
 */
/**
 * Los grupos de un «Vincular», con los del curso de la persona PRIMERO.
 *
 * En las vistas por curso y A-Z de Grupos y fichas hay un desplegable por
 * chaval sin grupo; con dieciocho grupos, buscar el suyo en cada fila es la
 * mitad del trabajo. Los de su curso (el `cursos_c` del grupo, leído como
 * clave) van arriba; los demás siguen detrás, por si el curso está mal.
 */
function sticpa_pl_grupos_para_curso($groups, $cursoKey)
{
    $cursoKey = (string) $cursoKey;
    if ($cursoKey === '') {
        return (array) $groups;
    }
    $suyos = array();
    $resto = array();
    foreach ((array) $groups as $gid => $g) {
        $k = sticpa_pl_curso_key_de_texto(isset($g['cursos']) ? $g['cursos'] : '');
        if ($k === $cursoKey) {
            $suyos[$gid] = $g;
        } else {
            $resto[$gid] = $g;
        }
    }
    return $suyos + $resto;
}

function sticpa_pl_vincular_html($relId, $groups, $nombre)
{
    $relId = sticpa_pl_safe_id($relId);
    $html = '<span class="pl-suelto-act">';
    $html .= '<select name="pl_assign_group[' . esc_attr($relId) . ']" class="pl-review-select"'
        . ' aria-label="' . esc_attr(sprintf(
            /* translators: %s: nombre de la persona */
            __('Grupo para %s', 'sticpa'),
            $nombre
        )) . '">';
    $html .= '<option value="">' . esc_html__('Elegir grupo…', 'sticpa') . '</option>';
    foreach ((array) $groups as $gid => $g) {
        $html .= '<option value="' . esc_attr($gid) . '">'
            . esc_html(trim($g['code'] . ($g['name'] !== '' ? ' · ' . $g['name'] : '')
                . ($g['cursos'] !== '' ? ' (' . $g['cursos'] . ')' : ''))) . '</option>';
    }
    $html .= '</select>';
    $html .= '<button type="submit" name="pl_assign_rel" value="' . esc_attr($relId)
        . '" class="pl-review-btn">' . esc_html__('Vincular', 'sticpa') . '</button>';
    $html .= '</span>';
    return $html;
}

/**
 * La hoja inferior con los cuatro estados.
 *
 * Es lo que abre el gesto largo. Se pinta una sola vez por pantalla y el JS le
 * cambia el nombre y la marca: no hace falta una hoja por participante.
 */
function sticpa_pl_sheet_html($whenLabel = '')
{
    $states = sticpa_pl_states();
    $descs = array(
        'partial' => __('Cuenta como asistencia', 'sticpa'),
        'no_justified' => __('No es necesario justificar, pero a veces avisan', 'sticpa'),
    );

    $html = '<div class="pl-sheet-veil" data-pl-veil></div>';
    $html .= '<div class="pl-sheet" data-pl-sheet role="dialog" aria-modal="true" aria-hidden="true"'
        . ' aria-label="' . esc_attr__('Estado de asistencia', 'sticpa') . '">';
    // El agarre no es solo decoración: es la zona por la que se arrastra, así que
    // su área táctil es alta aunque la rayita se vea fina.
    $html .= '<div class="pl-sheet-griparea" aria-hidden="true"><span class="pl-sheet-grip"></span></div>';

    $html .= '<div class="pl-sheet-who">'
        . '<span class="pl-avatar" data-pl-sheet-initials></span>'
        . '<span><span class="pl-sheet-name" data-pl-sheet-name></span><br>'
        . '<span class="pl-sheet-when">' . esc_html($whenLabel) . '</span></span>'
        . '</div>';

    foreach (array('yes', 'partial', 'no_justified', 'no_unjustified') as $key) {
        $html .= '<button type="button" class="pl-opt" role="radio" aria-checked="false"'
            . ' data-value="' . esc_attr($key) . '">'
            . '<span class="pl-opt-dot">' . sticpa_pl_glyph($states[$key]['glyph']) . '</span>'
            . '<span class="pl-opt-body">'
            . '<span class="pl-opt-label">' . esc_html($states[$key]['label']) . '</span>'
            . (isset($descs[$key]) ? '<span class="pl-opt-desc">' . esc_html($descs[$key]) . '</span>' : '')
            . '</span>'
            . '<span class="pl-opt-check">' . sticpa_pl_glyph('check') . '</span>'
            . '</button>';
    }

    /* El motivo, opcional. Va al campo `description` de la asistencia, que es
     * donde el CRM lo espera y donde se puede leer luego desde el propio CRM.
     * Aquí abajo y no arriba: primero se dice QUÉ pasó (los cuatro estados) y
     * solo después, si hace falta, POR QUÉ. Sin estado no se pinta (lo oculta
     * el CSS): un motivo sin marca no significa nada. */
    $html .= '<label class="pl-motive">'
        . sticpa_pl_icon('pencil')
        . '<input type="text" data-pl-sheet-motive maxlength="255" autocomplete="off"'
        . ' placeholder="' . esc_attr__('Añadir un motivo (opcional)', 'sticpa') . '"'
        . ' aria-label="' . esc_attr__('Motivo de la ausencia', 'sticpa') . '">'
        . '</label>';

    /* La salida a la ficha, DESDE la hoja. Cuando marcas una falta, lo
     * siguiente que quieres casi siempre es el teléfono de casa — y la hoja
     * tapa la pantalla, así que la flecha de la fila queda detrás. El JS le
     * pone la dirección de la persona que está abierta. */
    $html .= '<a class="pl-sheet-ficha" data-pl-sheet-ficha href="#" hidden>'
        . sticpa_pl_icon('person') . '<span>'
        . esc_html__('Ficha y teléfonos', 'sticpa') . '</span>'
        . sticpa_pl_icon('next') . '</a>';

    $html .= '<button type="button" class="pl-sheet-clear" data-pl-sheet-clear>'
        . esc_html__('Quitar la marca', 'sticpa') . '</button>';
    $html .= '</div>';

    return $html;
}

/**
 * La cápsula de fecha del área privada: día grande y mes debajo.
 *
 * Es el componente de `docs/design-system.md` §11 (`.stic-cell-badge`), el
 * mismo que llevan los listados con `$listSettings['cardDate']`. Se reutiliza
 * tal cual en vez de pintar otra cápsula: si cada pantalla se hace la suya, al
 * mes hay tres formas distintas de decir "15 de noviembre".
 *
 * `$class` permite revestirla para el sitio donde va (sobre el degradado del
 * atajo, por ejemplo, donde la marca sobre la marca no se leería).
 */
function sticpa_pl_date_capsule($ts, $class = '')
{
    $ts = (int) $ts;
    if ($ts <= 0) {
        return '';
    }
    return '<span class="stic-cell-badge' . ($class !== '' ? ' ' . esc_attr($class) : '') . '" aria-hidden="true">'
        . '<span class="stic-cell-badge-day">' . esc_html(date_i18n('j', $ts)) . '</span>'
        . '<span class="stic-cell-badge-mon">' . esc_html(date_i18n('M', $ts)) . '</span>'
        . '</span>';
}

/**
 * El CUÁNDO en relativo, para la pastilla del atajo: "Hoy", "Hace 3 días"…
 *
 * Va en relativo y no con la fecha porque la fecha ya está en la cápsula de al
 * lado. Lo que la pastilla contesta es otra pregunta —"¿esto es lo de hoy o me
 * he quedado atrás?"— y esa se contesta antes de leer el nombre del grupo.
 */
function sticpa_pl_when_pill($pick, $done = false)
{
    if ($done) {
        return __('Pasada', 'sticpa');
    }
    $why = (is_array($pick) && !empty($pick['why'])) ? $pick['why'] : '';
    switch ($why) {
        case 'recent':
            $days = isset($pick['days']) ? (int) $pick['days'] : 0;
            return sprintf(
                /* translators: %d: cuántos días hace de la sesión */
                _n('Hace %d día', 'Hace %d días', $days, 'sticpa'),
                $days
            );
        case 'future':
            return __('Próxima', 'sticpa');
        default:
            return __('Hoy', 'sticpa');
    }
}

/**
 * El selector de sesión: un <select> NATIVO dentro de la pastilla de siempre.
 *
 * En el móvil —que es el 99 % de los usos— el desplegable nativo es lo mejor
 * que hay: rueda a pulgar, se abre pegado al dedo y no cuesta ni una pantalla
 * ni una consulta más. Antes esto era un viaje a otra pantalla para volver con
 * una fecha, que en un sábado con prisa son cuatro toques de más.
 *
 * Cada opción lleva el NÚMERO de sesión delante de la fecha corta ("3 · 11 ago")
 * porque el número es como se habla de ellas ("la tercera") y la fecha es como
 * se comprueba que es la que toca. Las dos juntas caben de sobra.
 */
function sticpa_pl_session_select_html($sessions, $currentId, $groupId = '', $page = 'single_stic_pasar_lista_marcar', $marks = array(), $extraQuery = '')
{
    // `$extraQuery` («&etapa=MIC…»): lo que la pantalla necesita conservar al
    // cambiar de día (la lista de monitores de una etapa, 06/12/2026).
    // `$marks`: sesión => 'ok' | 'gap' | 'skip' (sticpa_pl_list_mark()). Con
    // él, cada opción dice si esa lista está pasada, falta o es «sin registro»
    // (plan 042, PL-8): sin eso, encontrar el sábado olvidado era ir abriendo
    // fechas. No cuesta llamadas: sale de las listas que ya están cargadas.
    $markWords = array(
        'ok' => __('pasada', 'sticpa'),
        'gap' => __('falta', 'sticpa'),
        'skip' => __('sin registro', 'sticpa'),
    );
    $groupId = (string) $groupId;
    $elapsed = sticpa_pl_elapsed_sessions($sessions);
    if (count($elapsed) < 2) {
        // Con una sola sesión celebrada no hay nada que elegir: la pastilla
        // diría "sáb 15" y al abrirla habría una sola línea. Se pinta el dato
        // sin control, que es más honesto que un desplegable de un elemento.
        $current = null;
        foreach ($sessions as $s) {
            if ($s['id'] === $currentId) {
                $current = $s;
                break;
            }
        }
        if ($current === null) {
            return '';
        }
        return '<span class="pl-session-pick"><span class="pl-session-pick-text">'
            . esc_html(sticpa_pl_session_short($current)) . '</span></span>';
    }

    // El número de sesión es su posición en el CURSO, contando desde la
    // primera: así "la 3" es la 3 para todo el mundo y no cambia según lo que
    // se esté enseñando en pantalla.
    $numbers = array();
    $n = 0;
    foreach ($sessions as $s) {
        $n++;
        $numbers[$s['id']] = $n;
    }

    // De la más reciente a la más antigua: se pasa lista de lo que acaba de
    // pasar, y lo más probable está arriba sin tener que desplazar.
    $elapsed = array_reverse($elapsed);
    $currentLabel = '';

    $out = '<span class="pl-session-pick pl-session-pick--select">';
    $out .= '<select data-pl-session-jump'
        . ' aria-label="' . esc_attr__('Elegir la sesión', 'sticpa') . '">';
    foreach ($elapsed as $s) {
        $num = isset($numbers[$s['id']]) ? $numbers[$s['id']] : 0;
        // "3 · 11 ago": número de sesión y fecha corta, que es como se nombra
        // una sesión al hablar y como se comprueba que es la buena.
        $label = ($num > 0 ? $num . ' · ' : '') . sticpa_pl_session_short($s, true);
        // Sin grupo (la lista de monitores) la url no lo lleva: es la misma
        // pregunta —"¿de qué día?"— pero de una pantalla que no tiene grupo.
        $url = '?internalpage=' . $page
            . (($groupId !== '') ? '&grupo=' . rawurlencode($groupId) : '')
            . '&sesion=' . rawurlencode($s['id'])
            . (string) $extraQuery;
        $selected = ($s['id'] === $currentId);
        if ($selected) {
            // La pastilla se queda con el número y la fecha: el estado de la
            // que está abierta ya lo dice la pantalla, y a 375 px no cabe.
            $currentLabel = $label;
        }
        $mark = isset($marks[$s['id']]) ? (string) $marks[$s['id']] : '';
        if (isset($markWords[$mark])) {
            $label .= ' · ' . $markWords[$mark];
        }
        $out .= '<option value="' . esc_url($url) . '"' . ($selected ? ' selected' : '') . '>'
            . esc_html($label) . '</option>';
    }
    $out .= '</select>';
    // El texto visible es el de la pastilla de siempre; el <select> va encima,
    // transparente y a pantalla completa de la pastilla (ver el CSS).
    $out .= '<span class="pl-session-pick-text">' . esc_html($currentLabel) . '</span>';
    $out .= sticpa_pl_icon('down');
    $out .= '</span>';

    return $out;
}

/**
 * Cómo se lee una sesión en pantalla: "sábado 15 de noviembre · 16:30".
 *
 * Se formatea a partir de `start_date`, NUNCA del `name` de la sesión: el CRM
 * genera ese nombre al crearla y no lo refresca si luego cambian las fechas,
 * y además arrastra un desajuste de zona horaria.
 */
function sticpa_pl_session_label($session, $withTime = true)
{
    if (empty($session['start'])) {
        return '';
    }
    $ts = (int) $session['start'];
    $label = function_exists('wp_date')
        ? wp_date('l j \d\e F', $ts)
        : date_i18n('l j \d\e F', $ts);
    if ($withTime) {
        $label .= ' · ' . date_i18n('H:i', $ts);
    }
    return $label;
}

/**
 * Versión corta de una sesión.
 *
 * Con `$withMonth` sale "11 ago", que es lo que hace falta en el desplegable:
 * un curso pasa por varios meses y "sáb 11" a secas se repite cuatro veces.
 * Sin él sale "sáb 15", que es lo que cabe en la pastilla de la cabecera.
 */
function sticpa_pl_session_short($session, $withMonth = false)
{
    if (empty($session['start'])) {
        return '';
    }
    $ts = (int) $session['start'];
    return $withMonth ? date_i18n('j M', $ts) : date_i18n('D j', $ts);
}

/**
 * El aviso de por qué se propone esta sesión y no otra.
 *
 * Solo se pinta cuando hay algo que decir: durante la sesión no hay aviso,
 * porque es el caso normal y un aviso ahí sería ruido.
 */
function sticpa_pl_notice_html($pick)
{
    if (!is_array($pick) || empty($pick['why'])) {
        return '';
    }
    $session = isset($pick['session']) ? $pick['session'] : array();
    $time = !empty($session['start']) ? date_i18n('H:i', (int) $session['start']) : '';
    $msg = '';

    switch ($pick['why']) {
        case 'today_before':
            $msg = sprintf(
                /* translators: %s: hora de inicio */
                __('Empieza a las %s — aún no han llegado', 'sticpa'),
                '<strong>' . esc_html($time) . '</strong>'
            );
            break;
        case 'recent':
            $msg = sprintf(
                /* translators: %s: cuántos días hace */
                _n('Es la sesión de hace %d día', 'Es la sesión de hace %d días', (int) $pick['days'], 'sticpa'),
                (int) $pick['days']
            );
            break;
        case 'future':
            $msg = sprintf(
                /* translators: %s: fecha de la próxima sesión */
                __('La próxima sesión es el %s', 'sticpa'),
                esc_html(sticpa_pl_session_label($session, false))
            );
            break;
        case 'today_now':
        case 'today_after':
        default:
            return '';
    }

    return '<p class="pl-notice">' . sticpa_pl_icon('clock') . '<span>' . $msg . '</span></p>';
}

/**
 * Qué hacer DESPUÉS de guardar bien.
 *
 * Hasta ahora la pantalla se quedaba igual que estaba, con un «Lista guardada»
 * pequeño arriba: el monitor ya ha terminado y la aplicación no le ofrece nada.
 * Lo que viene después es siempre una de estas dos cosas — mirar cómo va el
 * grupo, o pasar la lista de otro— y las dos estaban a tres toques.
 *
 * Solo se pinta cuando el guardado está CONFIRMADO contra el CRM: es una
 * recompensa, y una recompensa detrás de un fallo es una burla.
 */
function sticpa_pl_next_steps_html($groupId = '')
{
    $html = '<div class="pl-next">';
    $html .= '<a class="pl-next-btn" href="?internalpage=single_stic_pasar_lista_resumen">'
        . sticpa_pl_icon('chart') . '<span>' . esc_html__('Ver el resumen', 'sticpa') . '</span></a>';
    $html .= '<a class="pl-next-btn" href="?internalpage=single_stic_pasar_lista_grupos">'
        . sticpa_pl_icon('search') . '<span>' . esc_html__('Otro grupo', 'sticpa') . '</span></a>';
    $html .= '</div>';
    return $html;
}

/** El botón de refrescar de la cabecera, para las pantallas que lo pintan desde aquí (las dos fichas). */
function sticpa_pl_refresh_link_html()
{
    // La misma pantalla, con lo que lleve en la URL, y `refrescar=1`: lo recoge
    // sticpa_pl_maybe_refresh(), que la pantalla llama antes de leer nada.
    $q = array();
    foreach ((array) $_GET as $k => $v) {
        if (is_string($k) && is_scalar($v) && $k !== 'refrescar') {
            $q[$k] = (string) $v;
        }
    }
    $q['refrescar'] = '1';
    return '<a class="pl-session-pick" href="' . esc_url('?' . http_build_query($q)) . '"'
        . ' aria-label="' . esc_attr__('Refrescar datos', 'sticpa') . '">' . sticpa_pl_icon('refresh') . '</a>';
}

// ---------------------------------------------------------------------------
// El resultado de un guardado, dicho sin mentir
// ---------------------------------------------------------------------------

/**
 * ¿Se le puede enseñar a esta persona el detalle técnico de un fallo?
 *
 * SÍ, a todo el mundo, y es deliberado. Estaba reservado a coordinación, y eso
 * convertía cada fallo en un teléfono escacharrado: el monitor decía «no se
 * guarda», alguien tenía que reproducirlo con otra cuenta y, hasta entonces, la
 * respuesta del CRM —que es la que dice qué pasa— no la leía nadie.
 *
 * Lo que se enseña son ids del CRM y el mensaje de error de la API. No hay
 * datos personales ahí, y va dentro de un `<details>` cerrado: quien no quiera
 * abrirlo ve solo el aviso en castellano.
 *
 * Si algún día molesta, se apaga sin tocar código:
 *
 *     add_filter('sticpa_pl_debug_allowed', '__return_false');
 */
function sticpa_pl_debug_allowed($objSCP = null)
{
    return (bool) apply_filters('sticpa_pl_debug_allowed', true, $objSCP);
}

/**
 * El aviso de después de guardar.
 *
 * LA REGLA: «Lista guardada» SOLO si no ha fallado nada Y la relectura del CRM
 * lo confirma. Antes se decía siempre que no hubiera `failed`, y `failed` no
 * contaba ni el fallo de la lista ni el de las relaciones: la pantalla podía
 * felicitarte con el CRM vacío, que es exactamente el bug que nos ha costado
 * semanas.
 *
 * @param array $saved     lo que devolvió sticpa_pl_save()/_save_monitors()
 * @param array $problemas lo que devolvió sticpa_pl_check_saved() (relectura)
 */
function sticpa_pl_save_result_html($saved, $problemas = array(), $objSCP = null)
{
    if (!is_array($saved)) {
        return '';
    }
    $failed = isset($saved['failed']) ? (int) $saved['failed'] : 0;
    $problemas = (array) $problemas;
    $errors = isset($saved['errors']) ? (array) $saved['errors'] : array();

    // EL ÉXITO NO SE DICE AQUÍ ARRIBA (plan 042, PL-5): lo dice la barra de
    // guardado, que es donde el monitor acaba de tocar y donde sigue mirando
    // (sticpa_pl_savebar_status_html()). Arriba era una línea verde de 12 px
    // mientras abajo la barra seguía invitando a «Guardar lista».
    if ($failed === 0 && empty($problemas)) {
        return '';
    }

    // El fallo, en la tarjeta de aviso del área y en dos frases: qué ha
    // pasado y qué hacer. El recuento y la relectura, que antes se repetían
    // en el mismo párrafo («1 bien y 2 con fallo. 2 marcas no han quedado
    // guardadas»), bajan al detalle.
    $title = ($failed > 0)
        ? __('No se ha guardado del todo', 'sticpa')
        // Ni un fallo y aun así no está: es el caso traicionero.
        : __('El CRM ha aceptado el guardado, pero al volver a leerlo no está', 'sticpa');
    $html = '<div class="stic-alert stic-alert--danger pl-save-alert" role="alert">'
        . '<div class="stic-alert-ico">' . sticpa_pl_icon('warn') . '</div>'
        . '<div class="stic-alert-body">'
        . '<p class="stic-alert-title">' . esc_html($title) . '</p>'
        . '<p class="stic-alert-text">' . esc_html__('Tus marcas siguen en la pantalla: vuelve a guardar y, si falla otra vez, avisa a coordinación.', 'sticpa') . '</p>'
        . '</div></div>';

    // El detalle: el recuento, lo que vio la relectura y la respuesta del CRM.
    $detalle = array();
    if ($failed > 0) {
        $detalle[] = array('recuento', sprintf(
            /* translators: 1: escrituras que salieron bien, 2: las que fallaron */
            __('%1$d bien y %2$d con fallo', 'sticpa'),
            isset($saved['saved']) ? (int) $saved['saved'] : 0,
            $failed
        ), '');
    }
    foreach ($problemas as $p) {
        $detalle[] = array('relectura', (string) $p, '');
    }
    foreach ($errors as $e) {
        $detalle[] = array(
            isset($e['paso']) ? (string) $e['paso'] : '?',
            isset($e['error']) ? (string) $e['error'] : '',
            isset($e['id']) ? (string) $e['id'] : '',
        );
    }
    if (!empty($detalle) && sticpa_pl_debug_allowed($objSCP)) {
        $html .= '<details class="pl-hint"><summary>'
            . esc_html__('Detalle técnico del fallo', 'sticpa') . '</summary><ul>';
        foreach ($detalle as $d) {
            list($paso, $msg, $id) = $d;
            $html .= '<li><code>' . esc_html($paso) . '</code>'
                . ($id !== '' ? ' <code>' . esc_html($id) . '</code>' : '')
                . ($msg !== '' ? ' — ' . esc_html($msg) : '')
                . '</li>';
        }
        $html .= '</ul></details>';
    }

    return $html;
}

/**
 * El aviso de la barra de guardado, como sale del servidor (plan 042, PL-5).
 *
 * De los cuatro estados que importan, dos ya vivían en la barra (sin guardar,
 * sin cobertura) y dos no: el resultado del guardado salía arriba, en letra
 * pequeña, y abajo la barra seguía diciendo «Guardar lista» como si nada.
 * Ahora el resultado va en EL MISMO sitio que los demás avisos —una línea, un
 * motivo, encima del botón— y el JS lo deja estar hasta el primer toque, que
 * lo cambia por «Cambios sin guardar».
 *
 * @param array|null $saved   lo que devolvió el guardado (null: no se guardó)
 * @param bool       $savedOk guardado y confirmado al releer el CRM
 * @param string     $okText  qué decir cuando ha ido bien
 * @param string     $envio   '' | 'cola' (subiendo) | 'fallo' (no ha entrado),
 *                            para una lista mandada por la cola (stic-pasar-lista-envio.php)
 */
function sticpa_pl_savebar_status_html($saved, $savedOk, $okText, $envio = '')
{
    $attrs = ' class="pl-status" data-pl-status role="status"';
    // Lo enseña el JS mientras haya marcas sin guardar (24/12/2026).
    $discard = '<button type="button" class="pl-discard" data-pl-discard hidden'
        . ' data-msg-changed="' . esc_attr__('La lista ha cambiado desde que empezaste. Ves lo último, con tus cambios sin guardar encima.', 'sticpa') . '"'
        . ' data-msg-confirm="' . esc_attr__('¿Descartar tus cambios? Se quitan tus marcas sin guardar y se carga la última versión de la lista.', 'sticpa') . '">'
        . esc_html__('Descartar mis cambios', 'sticpa') . '</button>';
    if ($envio === 'cola') {
        return '<p' . $attrs . ' data-kind="sync" data-pl-server>'
            . sticpa_pl_icon('refresh') . '<span>'
            . esc_html__('Subiendo a Comunica. Puedes salir, se guarda sola.', 'sticpa')
            . '</span></p>' . $discard;
    }
    if ($envio === 'fallo') {
        $saved = array();
        $savedOk = false;
    }
    if (!is_array($saved)) {
        return '<p' . $attrs . ' hidden></p>' . $discard;
    }
    if ($savedOk) {
        return '<p' . $attrs . ' data-kind="ok" data-pl-server>'
            . sticpa_pl_icon('check') . '<span>' . esc_html($okText) . '</span></p>' . $discard;
    }
    return '<p' . $attrs . ' data-kind="error" data-pl-server>'
        . sticpa_pl_icon('warn') . '<span>'
        . esc_html__('No se ha guardado. Tus marcas siguen aquí: vuelve a guardar.', 'sticpa')
        . '</span></p>' . $discard;
}

/**
 * El hueco donde el JS dice qué listas se han quedado SOLO en el móvil (plan
 * 042, PL-9). Va en la portada y en el árbol, que es donde se vuelve a entrar:
 * hasta ahora el reenvío de la cola ahí era mudo, acertara o fallara. Sale
 * vacío y escondido; lo rellena `queueNotice()` con lo que haya en la cola.
 */
function sticpa_pl_queue_notice_html()
{
    return '<div class="pl-status pl-queue-notice" data-pl-queue-notice role="status" hidden'
        . ' data-msg-one="' . esc_attr__('Tienes una lista guardada solo en el móvil. Se envía sola con cobertura; si no, ábrela y guárdala:', 'sticpa') . '"'
        /* translators: {n}: cuántas listas */
        . ' data-msg-many="' . esc_attr__('Tienes {n} listas guardadas solo en el móvil. Se envían solas con cobertura; si no, ábrelas y guárdalas:', 'sticpa') . '"'
        . ' data-msg-stuck="' . esc_attr__('no se ha podido enviar', 'sticpa') . '"'
        . ' data-msg-nolabel="' . esc_attr__('Abrir la lista', 'sticpa') . '"'
        . '></div>';
}

/**
 * «Lista guardada · 2 vinieron, 1 ausencia», con los plurales bien.
 *
 * @param array $counts array('yes' => int, 'no' => int) de sticpa_pl_save()
 */
function sticpa_pl_saved_summary($counts, $omitida = false)
{
    if ($omitida) {
        return __('Guardada como «sin registro»', 'sticpa');
    }
    return sprintf(
        /* translators: %s: «2 vinieron, 1 ausencia» */
        __('Lista guardada · %s', 'sticpa'),
        sticpa_pl_vinieron_ausencias(
            isset($counts['yes']) ? $counts['yes'] : 0,
            isset($counts['no']) ? $counts['no'] : 0
        )
    );
}

/**
 * «2 vinieron, 1 ausencia», con el plural de cada número (plan 042, PL-10).
 * Era un número y una palabra fija: «1 vinieron, 1 ausencias».
 */
function sticpa_pl_vinieron_ausencias($yes, $no, $sep = ', ')
{
    $yes = (int) $yes;
    $no = (int) $no;
    return sprintf(
        /* translators: %d: cuántos vinieron */
        _n('%d vino', '%d vinieron', $yes, 'sticpa'),
        $yes
    ) . $sep . sprintf(
        /* translators: %d: cuántas ausencias */
        _n('%d ausencia', '%d ausencias', $no, 'sticpa'),
        $no
    );
}

// ---------------------------------------------------------------------------
// Las pistas de cuadraditos del seguimiento de monitores
// ---------------------------------------------------------------------------

/**
 * Los nombres y colores de cada cuadradito, por tipo de pista.
 *
 * `asistencia` reutiliza las cuatro claves de estado del marcado, así que el
 * verde de «vino» es EL MISMO verde de la lista: quien ha marcado una lista ya
 * sabe leer esta fila sin que nadie se la explique.
 */
function sticpa_pl_sq_meta($tipo)
{
    if ($tipo === 'listas') {
        return array(
            'suya' => array('class' => 'pl-sq--suya', 'label' => __('La pasó', 'sticpa')),
            'otra' => array('class' => 'pl-sq--otra', 'label' => __('La pasó otra persona', 'sticpa')),
            'omitida' => array('class' => 'pl-sq--omitida', 'label' => __('No hubo sesión', 'sticpa')),
            'sin' => array('class' => 'pl-sq--falta', 'label' => __('Sin lista', 'sticpa')),
        );
    }
    $out = array();
    foreach (sticpa_pl_states() as $key => $st) {
        $out[$key] = array('class' => 'pl-sq--' . $key, 'label' => $st['label']);
    }
    $out[''] = array('class' => 'pl-sq--none', 'label' => __('Sin marcar', 'sticpa'));
    return $out;
}

/**
 * La fila de cuadraditos.
 *
 * Un cuadrado por sesión celebrada, en orden, con una holgura extra cada vez
 * que cambia el mes: así se lee «esto fue en enero» sin poner ni una fecha, y
 * cuatro faltas seguidas de enero se ven como un bloque en vez de como cuatro
 * cuadrados sueltos entre veinte.
 *
 * Los cuadrados son decoración para el lector de pantalla —`aria-hidden`— y el
 * conjunto lleva un `aria-label` con el resumen en palabras: veinticuatro
 * «vino, vino, no vino» seguidos no ayudan a nadie.
 */
function sticpa_pl_squares_html($squares, $tipo = 'asistencia', $aria = '')
{
    if (empty($squares)) {
        return '';
    }
    $meta = sticpa_pl_sq_meta($tipo);

    /* AGRUPADOS POR MES, Y CON EL MES ESCRITO.
     *
     * Antes eran veinticuatro cuadraditos en fila con un respiro sin etiqueta
     * al cambiar de mes. A esa escala la fila no dice nada: se ve que «hay
     * rojos» pero no CUÁNDO, y cuándo es justo el dato — cuatro faltas seguidas
     * en enero y cuatro repartidas por el curso no son el mismo chaval.
     *
     * Con el mes debajo de cada grupo, la misma fila pasa a leerse como un
     * calendario pequeño: se localiza el bache sin abrir nada.
     */
    $grupos = array();
    foreach ($squares as $sq) {
        $ts = isset($sq['start']) ? (int) $sq['start'] : 0;
        $clave = ($ts > 0) ? date('Y-n', $ts) : '·';
        if (!isset($grupos[$clave])) {
            $grupos[$clave] = array('ts' => $ts, 'sqs' => array());
        }
        $grupos[$clave]['sqs'][] = $sq;
    }

    $ultimo = count($squares) - 1;
    $i = -1;
    $html = '<div class="pl-track-sqs" role="img" aria-label="' . esc_attr($aria) . '">';
    foreach ($grupos as $g) {
        $html .= '<span class="pl-sq-mon">';
        $html .= '<span class="pl-sq-row">';
        foreach ($g['sqs'] as $sq) {
            $i++;
            $ts = isset($sq['start']) ? (int) $sq['start'] : 0;
            $state = isset($sq['state']) ? (string) $sq['state'] : '';
            $m = isset($meta[$state]) ? $meta[$state] : $meta[''];
            $cuando = ($ts > 0) ? date_i18n('j M', $ts) : '';
            // Un EVENTO (convivencia, salida…) va en la misma fila, en su
            // fecha, pero redondo: «10 oct · Convivencia MIC · Vino».
            $evento = isset($sq['evento']) ? trim((string) $sq['evento']) : '';
            if ($evento !== '') {
                $cuando = ($cuando !== '') ? $cuando . ' · ' . $evento : $evento;
            }
            $titulo = ($cuando !== '') ? $cuando . ' · ' . $m['label'] : $m['label'];
            // Con motivo, el porqué va detrás: «12 sep · Justificada · Examen».
            if (!empty($sq['motivo'])) {
                $titulo .= ' · ' . $sq['motivo'];
            }

            // El ÚLTIMO lleva un anillo: «cómo va últimamente» es la pregunta
            // que se hace de verdad, y sin marca hay que contar hasta el final
            // para saber dónde acaba el curso vivido.
            $ultima = ($i === $ultimo) ? ' pl-sq--last' : '';

            $html .= '<span class="pl-sq ' . esc_attr($m['class']) . esc_attr($ultima) . ($evento !== '' ? ' pl-sq--ev' : '') . '"'
                . ' title="' . esc_attr($titulo) . '" aria-hidden="true"></span>';
        }
        $html .= '</span>';
        // La inicial del mes, en minúscula y pequeñísima: sitúa sin competir.
        $html .= '<span class="pl-sq-mlabel" aria-hidden="true">'
            . esc_html($g['ts'] > 0 ? date_i18n('M', $g['ts']) : '') . '</span>';
        $html .= '</span>';
    }
    $html .= '</div>';
    return $html;
}

/**
 * Una pista entera: título, marcador a la derecha, cuadrados y pie.
 *
 * El marcador NUNCA va solo. Un «78 %» no distingue a quien faltó cuatro
 * sábados seguidos en enero —y sigue sin venir— de quien falta uno de cada
 * cinco desde octubre, y esa diferencia es justo la que hace que coordinación
 * llame o no llame. Los cuadrados enseñan el patrón; el número sirve para
 * comparar y para apuntarlo.
 */
/**
 * `$extraHtml` va dentro de la pista, debajo del pie: la lista de faltas a
 * reuniones con su motivo, en la ficha del monitor. Ya viene escapado.
 */
function sticpa_pl_track_html($titulo, $squares, $marcador, $pie, $tipo = 'asistencia', $aria = '', $extraHtml = '')
{
    $html = '<div class="pl-track">';
    $html .= '<div class="pl-track-head">';
    $html .= '<span class="pl-track-title">' . esc_html($titulo) . '</span>';
    if ($marcador !== '') {
        $html .= '<span class="pl-track-score">' . $marcador . '</span>';
    }
    $html .= '</div>';
    $html .= sticpa_pl_squares_html($squares, $tipo, ($aria !== '') ? $aria : $pie);
    if ($pie !== '') {
        $html .= '<div class="pl-track-foot">' . esc_html($pie) . '</div>';
    }
    $html .= $extraHtml;
    $html .= '</div>';
    return $html;
}

/**
 * Las faltas a reuniones de un monitor, una por entrada y con su porqué: arriba
 * cuál («12 sep · Convivencia de Segart») y debajo por qué («Justificada:
 * examen en la universidad»).
 *
 * Son tres o cuatro al año, así que caben sin plegar nada. Sin motivo se dice
 * también («sin motivo»): que no conste es un dato, y es justo el que hace que
 * coordinación pregunte.
 *
 * @param array $faltas cuadraditos de `sticpa_pl_att_track()` (estado, fecha,
 *                      nombre y motivo), de la más reciente a la más antigua.
 */
function sticpa_pl_faltas_html($faltas)
{
    if (empty($faltas)) {
        return '';
    }
    $states = sticpa_pl_states();
    $html = '<ul class="pl-track-faltas" aria-label="' . esc_attr__('Faltas a reuniones', 'sticpa') . '">';
    foreach ($faltas as $f) {
        $ts = isset($f['start']) ? (int) $f['start'] : 0;
        $cuando = ($ts > 0) ? date_i18n('j M', $ts) : '';
        $nombre = isset($f['name']) ? trim((string) $f['name']) : '';
        $estado = (isset($f['state']) && isset($states[$f['state']])) ? $states[$f['state']]['label'] : '';
        $motivo = isset($f['motivo']) ? trim((string) $f['motivo']) : '';

        $html .= '<li class="pl-track-falta">';
        $html .= '<span class="pl-track-falta-que">'
            . esc_html(implode(' · ', array_filter(array($cuando, $nombre), 'strlen'))) . '</span>';
        $html .= '<span class="pl-track-falta-por">' . esc_html($estado) . ': '
            . esc_html($motivo !== '' ? $motivo : __('sin motivo', 'sticpa')) . '</span>';
        $html .= '</li>';
    }
    $html .= '</ul>';
    return $html;
}

/** El marcador de un porcentaje, con el `%` pequeño. `-1` es «no se sabe». */
function sticpa_pl_pct_html($pct)
{
    if ((int) $pct < 0) {
        return '<span class="pl-track-score--none">' . esc_html__('sin datos', 'sticpa') . '</span>';
    }
    return esc_html((string) (int) $pct) . '<i>%</i>';
}

/** La leyenda de los cuadraditos, en enano. Solo los estados que salen. */
function sticpa_pl_sq_legend_html($tipo, $usados)
{
    $meta = sticpa_pl_sq_meta($tipo);
    $trozos = array();
    foreach ($meta as $key => $m) {
        if (!in_array((string) $key, $usados, true)) {
            continue;
        }
        $trozos[] = '<span class="pl-sq-key"><span class="pl-sq ' . esc_attr($m['class'])
            . '" aria-hidden="true"></span>' . esc_html($m['label']) . '</span>';
    }
    if (empty($trozos)) {
        return '';
    }
    return '<div class="pl-sq-legend">' . implode('', $trozos) . '</div>';
}

/** Los estados que aparecen de verdad en una pista, para la leyenda. */
function sticpa_pl_sq_usados($squares)
{
    $out = array();
    foreach ((array) $squares as $sq) {
        $s = isset($sq['state']) ? (string) $sq['state'] : '';
        if (!in_array($s, $out, true)) {
            $out[] = $s;
        }
    }
    return $out;
}

/**
 * LA REUNIÓN SIN LISTA, como fila de deuda (ámbar y «Recuperar»).
 *
 * Solo la última celebrada y solo durante un MES: una reunión suspendida no se
 * puede borrar desde aquí ni marcar «Sin registro», y dejaría el ámbar puesto
 * hasta la siguiente, tres meses después. Pasado el mes sigue en Reuniones como
 * «sin pasar», que es donde se mira la historia.
 *
 * La lista de monitores del SÁBADO no avisa, a propósito: si coordinación no la
 * pasa cada semana, sería un ámbar fijo que enseña a no mirar el ámbar.
 *
 * Cero consultas si las sesiones del evento de reuniones y las listas de
 * monitores ya van en la tanda de quien llama. La usan la portada de Pasar
 * lista y la de Coordinación: el aviso es el mismo en las dos.
 *
 * @return array<int, array{when:string, what:string, href:string}>
 */
function sticpa_pl_reunion_pendiente($objSCP, $reuEvent)
{
    if (!is_array($reuEvent) || empty($reuEvent['id'])) {
        return array();
    }
    $listasMon = sticpa_pl_all_listas_monitores($objSCP);
    $ultima = null;
    foreach (sticpa_pl_elapsed_sessions(sticpa_pl_event_sessions($objSCP, $reuEvent['id'])) as $s) {
        $ultima = $s;   // van de la más antigua a la más reciente
    }
    if ($ultima === null || !empty($listasMon[$ultima['id']]['estado'])
        || sticpa_pl_now() - (int) $ultima['start'] > 30 * DAY_IN_SECONDS) {
        return array();
    }
    return array(array(
        'when' => sticpa_pl_session_label($ultima, false),
        'what' => (isset($ultima['name']) && $ultima['name'] !== '')
            ? sprintf(
                /* translators: %s: nombre de la reunión */
                __('Reunión: %s', 'sticpa'),
                $ultima['name']
            )
            : __('Reunión', 'sticpa'),
        'href' => '?internalpage=single_stic_pasar_lista_monitores&reunion=1&sesion=' . rawurlencode($ultima['id']),
    ));
}

/** Las filas ámbar de «Recuperar» para lo que devuelve sticpa_pl_reunion_pendiente(). */
function sticpa_pl_deudas_html($deudas)
{
    if (empty($deudas)) {
        return '';
    }
    $html = '<div class="pl-pending">';
    foreach ($deudas as $d) {
        $html .= '<a class="pl-pending-row" href="' . esc_url($d['href']) . '">';
        $html .= '<span class="pl-pending-body">';
        $html .= '<span class="pl-pending-when">' . esc_html($d['when']) . '</span>';
        $html .= '<span class="pl-pending-group">' . esc_html($d['what']) . '</span>';
        $html .= '</span>';
        $html .= '<span class="pl-pending-cta">' . esc_html__('Recuperar', 'sticpa') . '</span>';
        $html .= '</a>';
    }
    $html .= '</div>';
    return $html;
}

/**
 * LAS TIRAS DEL RESUMEN, sin pintar: por etapa, las sesiones celebradas que
 * entran en la tira y, por grupo, la marca de cada una.
 *
 * Sale del Resumen (plan 042, COO-1 y COO-2) porque ahora se calcula para dos
 * cosas: los grupos del alcance y «el resto de la delegación», y la portada de
 * Coordinación necesita la misma cuenta para decir cómo va la última sesión.
 * Una sola regla en un solo sitio: si el Resumen y Coordinación contaran por
 * separado, acabarían diciendo números distintos del mismo sábado.
 *
 * Cero consultas si las sesiones de los eventos y el índice de listas ya van
 * en la tanda de quien llama (sticpa_pl_listas_by_session() lee el índice).
 *
 * @param array $groups grupos a contar (id => grupo), ya filtrados por alcance.
 * @param array $events lo que devuelve sticpa_pl_etapa_events().
 * @return array<string, array{grid: array, filas: array}> etapa => tira; cada
 *               fila es array('group','marks' => [sid => marca],'gaps','last').
 */
function sticpa_pl_tiras_por_etapa($objSCP, $groups, $events, $limit)
{
    $out = array();
    foreach (array('MIC', 'COM', 'LC') as $etapa) {
        if (!isset($events[$etapa]['id'])) {
            continue;
        }
        $deEtapa = array();
        foreach ($groups as $gid => $g) {
            if (sticpa_pl_group_etapa(isset($g['level']) ? $g['level'] : '') === $etapa) {
                $deEtapa[$gid] = $g;
            }
        }
        if (empty($deEtapa)) {
            continue;
        }
        $grid = sticpa_pl_listas_by_session(
            $objSCP,
            sticpa_pl_event_sessions($objSCP, $events[$etapa]['id']),
            $limit
        );
        if (empty($grid)) {
            continue;
        }
        $filas = array();
        foreach ($deEtapa as $gid => $g) {
            $marks = array();
            $gaps = 0;
            $last = '';
            foreach ($grid as $sid => $cell) {
                $estado = isset($cell['listas'][$gid]['estado']) ? $cell['listas'][$gid]['estado'] : '';
                $mark = sticpa_pl_list_mark($estado, $cell['session']['start']);
                if ($mark === 'gap') {
                    $gaps++;
                }
                $marks[$sid] = $mark;
                $last = $mark;   // la sesión más reciente va la última
            }
            $filas[$gid] = array('group' => $g, 'marks' => $marks, 'gaps' => $gaps, 'last' => $last);
        }
        $out[$etapa] = array('grid' => $grid, 'filas' => $filas);
    }
    return $out;
}

/**
 * «¿PASARON LISTA EL SÁBADO?», contestado con nombres.
 *
 * La cuenta de la última sesión celebrada de cada etapa: cuántas listas tocaban,
 * cuántas están (pasada o «sin registro»: una lista cerrada a conciencia no es
 * una que falte) y CUÁLES faltan, con su grupo y su sesión para poder enlazar a
 * la lista. Las fechas van aparte porque cada etapa puede tener su última sesión
 * en un día distinto, y entonces no hay «el sábado» que decir.
 *
 * @param array $tiras lo que devuelve sticpa_pl_tiras_por_etapa().
 * @return array{done:int, total:int, fechas:int[], faltan: array<int, array{gid:string, code:string, sid:string, etapa:string}>}
 */
function sticpa_pl_ultima_sesion_estado($tiras)
{
    $out = array('done' => 0, 'total' => 0, 'fechas' => array(), 'faltan' => array());
    foreach ($tiras as $etapa => $tira) {
        $sids = array_keys($tira['grid']);
        $lastSid = (string) end($sids);
        foreach ($tira['filas'] as $gid => $fila) {
            if ($fila['last'] === '') {
                continue;
            }
            $out['total']++;
            if ($fila['last'] === 'ok' || $fila['last'] === 'skip') {
                $out['done']++;
            } elseif ($fila['last'] === 'gap') {
                $g = $fila['group'];
                $out['faltan'][] = array(
                    'gid' => (string) $gid,
                    'code' => (trim($g['code']) !== '') ? $g['code'] : $g['name'],
                    'sid' => $lastSid,
                    'etapa' => $etapa,
                );
            }
        }
        $start = isset($tira['grid'][$lastSid]['session']['start']) ? (int) $tira['grid'][$lastSid]['session']['start'] : 0;
        if ($start > 0 && !in_array($start, $out['fechas'], true)) {
            $out['fechas'][] = $start;
        }
    }
    return $out;
}

/**
 * Una fila de navegación de la casa: nombre, línea gris y flecha.
 *
 * Es el `pl-group` de siempre (árbol de grupos, bloque de coordinación). Se
 * saca a función porque la portada de Coordinación está hecha casi solo de
 * esto y escribirlo seis veces es escribirlo seis veces distinto.
 */
function sticpa_pl_nav_row_html($href, $name, $meta = '')
{
    $html = '<a class="pl-group" href="' . esc_url($href) . '">';
    $html .= '<span class="pl-group-body">';
    $html .= '<span class="pl-name">' . esc_html($name) . '</span>';
    if ($meta !== '') {
        $html .= '<span class="pl-group-meta">' . esc_html($meta) . '</span>';
    }
    $html .= '</span>';
    $html .= '<span class="pl-detail">' . sticpa_pl_icon('next') . '</span>';
    $html .= '</a>';
    return $html;
}

/**
 * EL DIRECTORIO DE MONITORES: los del alcance, por etapa, cada uno con el
 * enlace a su ficha (y de ahí a sus seguimientos).
 *
 * Vivía como la pestaña «Monitores» de Mis grupos, y esa pestaña era lo que
 * hacía de Mis grupos «un jaleo que habla de monitores y de niños». Desde el
 * 28/09/2026 está en la portada de Coordinación, que es donde se buscan los
 * monitores; Mis grupos se queda con los chavales.
 *
 * Los monitores SIN GRUPO de la delegación van primero y aparte, con su
 * «Vincular»: es donde se arregla que un monitor nuevo no salga en la lista de
 * su grupo. Solo existen para quien coordina toda la delegación
 * (`sticpa_pl_coord_monitors()`), y solo coordinación puede vincular.
 *
 * Cero consultas: todo sale del mapa de relaciones.
 *
 * @param array  $monitors lo que devuelve sticpa_pl_coord_monitors().
 * @param array  $groups   los grupos de la delegación (para el desplegable).
 * @param bool   $puedoVincular si quien mira coordina.
 * @param string $nonce    la acción del nonce del formulario de vincular.
 */
function sticpa_pl_directorio_monitores_html($monitors, $groups, $puedoVincular, $nonce)
{
    $html = '';
    if (empty($monitors)) {
        return '<p class="pl-hint">' . sticpa_pl_icon('info') . '<span>'
            . esc_html__('No hay monitores con relación vigente en los grupos de tu alcance.', 'sticpa')
            . '</span></p>';
    }

    // Dos clases de «sin grupo de Pasar Lista». SIN GRUPO de verdad (vacío o el
    // comodín «POR DEFINIR»): es lo que hay que arreglar, va arriba con su
    // «Vincular». Con un grupo REAL que no pasa lista (Apoyo, Jaire, Ruah…): no
    // hay nada que arreglar, no pasan lista, y no se les persigue; van plegados
    // al final (24/10/2026).
    $sinGrupo = array();
    $fueraDePl = array();
    $apoyo = array();
    foreach ($monitors as $i => $m) {
        if (empty($m['groups']) && !empty($m['rel_sin_grupo'])) {
            if (!empty($m['grupo_fuera'])) {
                // Apoyo se destaca: coordinación quiere tener su ficha a mano.
                // Los demás (Jaire, Ruah, Ohana…) ya se gestionan solos.
                if (sticpa_pl_grupo_es_apoyo($m['grupo_fuera'])) {
                    $apoyo[] = $m;
                } else {
                    $fueraDePl[] = $m;
                }
            } else {
                $sinGrupo[] = $m;
            }
            unset($monitors[$i]);
        }
    }
    usort($fueraDePl, function ($a, $b) {
        return strcasecmp($a['grupo_fuera'] . ' ' . $a['name'], $b['grupo_fuera'] . ' ' . $b['name']);
    });
    if (!empty($sinGrupo)) {
        $html .= '<div class="pl-sec-row"><div class="pl-sec">' . esc_html__('Sin grupo', 'sticpa') . '</div>'
            . '<span class="pl-etapa-count">' . esc_html(sprintf(
                /* translators: %d: cuántos monitores no tienen grupo */
                _n('%d monitor', '%d monitores', count($sinGrupo), 'sticpa'),
                count($sinGrupo)
            )) . '</span></div>';
        $html .= '<p class="pl-hint">' . sticpa_pl_icon('info') . '<span>'
            . esc_html__('Tienen relación de monitor, pero no cuelgan de ningún grupo de la delegación. Elige el grupo que llevan y ya salen en su lista.', 'sticpa')
            . '</span></p>';
        $html .= '<form method="post">';
        $html .= wp_nonce_field($nonce, 'pl_nonce', true, false);
        $html .= '<div class="pl-list">';
        foreach ($sinGrupo as $m) {
            $html .= '<div class="pl-rowwrap pl-suelto">';
            $html .= sticpa_pl_avatar_html($m, true);
            $html .= '<span class="pl-row-body">';
            $html .= '<span class="pl-name">' . esc_html($m['name']) . '</span>';
            $html .= '<span class="pl-rowsub">' . esc_html__('Sin grupo asignado', 'sticpa') . '</span>';
            $html .= '</span>';
            if ($puedoVincular) {
                $html .= sticpa_pl_vincular_html($m['rel_sin_grupo'], $groups, $m['name']);
            }
            $html .= '</div>';
        }
        $html .= '</div></form>';
    }

    // Monitores de Apoyo: visibles, justo después de «Sin grupo», con su ficha.
    if (!empty($apoyo)) {
        usort($apoyo, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });
        $html .= '<div class="pl-sec-row"><div class="pl-sec">' . esc_html__('Apoyo', 'sticpa') . '</div>'
            . '<span class="pl-etapa-count">' . esc_html(sprintf(
                /* translators: %d: cuántos monitores de apoyo hay */
                _n('%d monitor', '%d monitores', count($apoyo), 'sticpa'),
                count($apoyo)
            )) . '</span></div>';
        $html .= '<div class="pl-list">';
        foreach ($apoyo as $m) {
            $html .= sticpa_pl_person_link_html(
                $m,
                '?internalpage=single_stic_pasar_lista_monitor&monitor=' . rawurlencode($m['id'])
                    . '&vengo=monitores',
                $m['grupo_fuera'],
                '',
                true
            );
        }
        $html .= '</div>';
    }

    // Por etapa, con los mismos puntos de color que el árbol y que la lista de
    // monitores: es el idioma que la aplicación ya tiene.
    $porEtapa = array();
    foreach ($monitors as $m) {
        $etapa = (isset($m['etapa']) && $m['etapa'] !== '') ? $m['etapa'] : '?';
        $porEtapa[$etapa][] = $m;
    }

    $etapaDots = array('MIC' => 'var(--danger-color)', 'COM' => 'var(--success-color)', 'LC' => 'var(--primary-color)');
    // Cada etapa en su columna en escritorio, como las tiras del Resumen
    // (plan 042, COO-5). En el móvil, una debajo de otra, como siempre.
    $html .= '<div class="pl-etapas">';
    foreach (array('MIC', 'COM', 'LC', '?') as $etapa) {
        if (empty($porEtapa[$etapa])) {
            continue;
        }
        $html .= '<section class="pl-etapa-col">';
        if (count($porEtapa) > 1) {
            $dot = isset($etapaDots[$etapa]) ? $etapaDots[$etapa] : 'var(--gray-300)';
            $titulo = ($etapa === '?') ? __('Sin etapa', 'sticpa') : $etapa;
            $html .= '<div class="pl-etapa-title">'
                . '<span class="pl-etapa-dot" style="background:' . esc_attr($dot) . '"></span>'
                . esc_html($titulo)
                . '<span class="pl-etapa-count">' . esc_html(sprintf(
                    /* translators: %d: cuántos monitores hay en la etapa */
                    _n('%d monitor', '%d monitores', count($porEtapa[$etapa]), 'sticpa'),
                    count($porEtapa[$etapa])
                )) . '</span></div>';
        }
        $html .= '<div class="pl-list">';
        foreach ($porEtapa[$etapa] as $m) {
            $sub = implode(' · ', array_filter(array(
                implode(' · ', $m['groups']),
                isset($m['curso']) ? $m['curso'] : '',
            )));
            if (empty($m['groups'])) {
                // La relación de monitor no tiene grupo de la delegación (un
                // comodín «POR DEFINIR»): se dice, que es lo que hay que arreglar.
                $sub = __('Sin grupo asignado', 'sticpa');
            }
            $html .= sticpa_pl_person_link_html(
                $m,
                '?internalpage=single_stic_pasar_lista_monitor&monitor=' . rawurlencode($m['id'])
                    . '&vengo=monitores',
                $sub,
                '',
                true
            );
        }
        $html .= '</div>';
        $html .= '</section>';
    }
    $html .= '</div>';

    // Los de grupos que no pasan lista: plegado y al final. Cerrado, el
    // navegador ni pide sus fotos (son `loading="lazy"`).
    if (!empty($fueraDePl)) {
        $html .= '<details class="pl-fold pl-fold--resto"><summary class="pl-fold-sum">'
            . esc_html__('Monitores de grupos que no pasan lista', 'sticpa')
            . '<span class="pl-fold-count">' . esc_html(count($fueraDePl)) . '</span></summary>';
        $html .= '<div class="pl-list">';
        foreach ($fueraDePl as $m) {
            $html .= '<div class="pl-rowwrap pl-suelto">'
                . sticpa_pl_avatar_html($m, true)
                . '<span class="pl-row-body">'
                . '<span class="pl-name">' . esc_html($m['name']) . '</span>'
                . '<span class="pl-rowsub">' . esc_html($m['grupo_fuera']) . '</span>'
                . '</span></div>';
        }
        $html .= '</div></details>';
    }

    $html .= sticpa_pl_buscador_vacio_html();
    return $html;
}
