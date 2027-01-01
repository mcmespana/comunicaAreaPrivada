<?php
/**
 * Pantalla de BIENVENIDA / DASHBOARD del área privada.
 * ----------------------------------------------------------------------------
 * Es la primera pantalla tras el login. Da la bienvenida al usuario e invita a
 * ir a las subsecciones con tarjetas grandes y funcionales. Las tarjetas se
 * generan automáticamente desde getSticMenuElements() (menu.php), así que se
 * sincronizan solas con las secciones que tengas activas.
 */

if (!defined('ABSPATH')) {
    exit;
}

list($menuElements, $defaultMenuElement) = getSticMenuElements();

// Las secciones se filtran por AUDIENCIA, igual que en el menú (misma función,
// para que la home y la barra no digan cosas distintas). A un familiar que solo
// es familiar, viéndose a sí mismo, le quedan sus datos y poco más: lo suyo de
// verdad está en la ficha de sus hijos.
if (function_exists('sticpa_visible_sections')) {
    $menuElements = sticpa_visible_sections($menuElements);
}
$ctx = function_exists('sticpa_viewing_context')
    ? sticpa_viewing_context()
    : array('solo_familiar' => false, 'participantes' => 0);

// Nombre de pila a partir de "Apellidos, Nombre" o "Nombre Apellidos".
$firstNameOf = function ($fullName) {
    $fullName = trim((string) $fullName);
    if ($fullName === '') { return ''; }
    if (strpos($fullName, ',') !== false) {
        $parts = explode(',', $fullName, 2);
        return trim($parts[1]) !== '' ? trim($parts[1]) : trim($parts[0]);
    }
    return preg_split('/\s+/', $fullName)[0];
};

// Audiencia: un familiar viendo la ficha de un participante ('participante')
// ve un mensaje distinto (habla del participante), no "tu espacio personal".
$audience = function_exists('sticpa_profile_audience') ? sticpa_profile_audience() : 'miembro';
$isFamilyView = ($audience === 'participante');

// Participante activo (para familias, el hijo/a que se está viendo).
$participantFirst = $firstNameOf($_SESSION['scp_user_contact_name'] ?? '');
// Familiar que ha accedido (para el saludo en modo familia).
$tutorFirst = $firstNameOf($_SESSION['scp_tutor_user_contact_name'] ?? '');

// Nombre para el saludo grande: el familiar si estamos en vista de familia; si
// no, la propia persona.
$firstName = $isFamilyView ? ($tutorFirst !== '' ? $tutorFirst : '') : $participantFirst;

/**
 * Iconos + descripción por sección: se reutiliza el mapa compartido
 * sticpa_section_meta() (definido en el plugin principal), el mismo que usa el
 * menú, para que ambos crezcan a la vez. Fallback por si no estuviera cargado.
 */
if (!function_exists('sticpa_home_card_meta')) :
function sticpa_home_card_meta($key)
{
    if (function_exists('sticpa_section_meta')) {
        return sticpa_section_meta($key);
    }
    return array(
        'desc' => __('Accede a esta sección.', 'sticpa'),
        'icon' => "<circle cx='12' cy='12' r='9'/><path d='M12 8v4l3 2'/>",
    );
}
endif;

$goIcon = "<svg viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='2.2' stroke-linecap='round' stroke-linejoin='round'><path d='M5 12h14'/><path d='m13 6 6 6-6 6'/></svg>";

$portalName = get_option('sticpa_scp_name');
?>
<div class="stic-welcome">
    <div class="stic-welcome-hero">
        <?php // Cerrarla la esconde durante un mes (js/stic-ui.js::bindHeroClose). ?>
        <button type="button" class="stic-hero-close" data-hero-close
                aria-label="<?= esc_attr__('Ocultar el saludo (volverá dentro de un mes)', 'sticpa'); ?>"
                title="<?= esc_attr__('Ocultar el saludo (volverá dentro de un mes)', 'sticpa'); ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
        </button>
        <h2 class="stic-welcome-title">
            <?php if ($firstName !== '') : ?>
                <?= esc_html__('Hola', 'sticpa'); ?>, <span class="stic-welcome-name"><?= esc_html($firstName); ?></span> 👋
            <?php else : ?>
                <?= esc_html__('¡Te damos la bienvenida!', 'sticpa'); ?> 👋
            <?php endif; ?>
        </h2>
        <p class="stic-welcome-lead">
            <?php if ($isFamilyView && $participantFirst !== '') : ?>
                <?= sprintf(
                    /* translators: %s = nombre del participante (hijo/a) */
                    esc_html__('Aquí ves los datos de %s y le inscribes a las actividades.', 'sticpa'),
                    '<strong>' . esc_html($participantFirst) . '</strong>'
                ); ?>
            <?php elseif (!empty($ctx['solo_familiar'])) : ?>
                <?php // Familiar y nada más: aquí solo están SUS datos. Decirlo
                      // evita que busque las inscripciones de su hijo donde no
                      // están, que es lo que pasaba antes. ?>
                <?= esc_html__('Aquí están tus datos y lo que se cobra de tu cuenta. Las inscripciones y los documentos de quienes tienes a tu cargo están en su ficha.', 'sticpa'); ?>
            <?php else : ?>
                <?= esc_html__('Tu espacio personal. Elige una sección para empezar.', 'sticpa'); ?>
            <?php endif; ?>
        </p>
        <?php if (isset($_GET['rol_debug'])) : ?>
            <span class="stic-role-chip" title="Valor del campo stic_relationship_type_c en el CRM">
                <?= esc_html__('Rol:', 'sticpa'); ?> <strong><?= esc_html(sticpa_get_comunica_role() ?: '(vacío)'); ?></strong>
                · <code><?= esc_html($_SESSION['scp_relationship_raw'] ?? '(vacío)'); ?></code>
            </span>
        <?php endif; ?>
    </div>

    <?php
    // LA ACCIÓN de la home de un familiar: ir a la ficha de sus hijos. Es a lo
    // único que entra, así que va arriba, antes que sus propios datos, y no
    // escondida en el selector de la barra.
    if (!empty($ctx['solo_familiar']) && !empty($ctx['participantes'])) {
        $perfiles = function_exists('sticpa_available_profiles') ? sticpa_available_profiles() : array();
        // Las MISMAS tarjetas de avatar que la pantalla de elegir: antes la
        // misma acción se pintaba de dos formas (FAM-a11).
        $tarjetas = '';
        foreach ($perfiles as $perfil) {
            $tarjetas .= sticpa_profile_card_html(
                esc_url(add_query_arg(array(
                    'action' => 'single_stic_profile_selection',
                    'profile_selected_id' => $perfil['id'],
                    'profile_selected_name' => rawurlencode($perfil['name']),
                    'scp_user_id' => $_SESSION['scp_tutor_user_id'] ?? '',
                    'scp_user_contact_name' => rawurlencode($_SESSION['scp_tutor_user_contact_name'] ?? ''),
                    'scp_current_url' => explode('?', $_SERVER['REQUEST_URI'], 2)[0],
                ), admin_url('admin-post.php'))),
                $perfil['name'],
                '',
                __('Ver su ficha', 'sticpa')
            );
        }
        if ($tarjetas !== '') {
            // Misma etiqueta de grupo que usa "Tu perfil" más abajo: no se
            // inventa una clase nueva para decir lo mismo.
            echo "<p class='stic-section-label stic-section-label--mini'>"
                . esc_html__('A quién tienes a tu cargo', 'sticpa') . "</p>";
            echo "<div class='stic-profiles-grid'>" . $tarjetas . "</div>";
        }
    }

    // A qué sesiones ha venido el hijo que se está viendo. Sin nada que contar, no sale.
    if (function_exists('sticpa_asistencia_portada_html') && isset($objSCP)) {
        echo sticpa_asistencia_portada_html($objSCP);
    }

    // Aviso accionable: monitor/a en modo manual sin el certificado de delitos
    // sexuales subido (sticpa_monitor_ds_pending consulta solo 2 campos al CRM).
    if (function_exists('sticpa_monitor_ds_pending') && sticpa_monitor_ds_pending()) {
        echo sticpa_ds_pending_alert_html(true);
    }
    ?>

    <?php
    // Layout de la home: en escritorio, las secciones a la izquierda y la agenda
    // "Próximas actividades" a un lado; en móvil se apilan (agenda debajo).
    // El widget es ligero (no carga FullCalendar). Se calcula ANTES: si no hay
    // nada concreto que mostrar devuelve '' y NO se pinta el panel (la home pasa
    // a una sola columna a ancho completo).
    $agendaHtml = '';
    if (function_exists('sticpa_home_agenda_html')
        && isset($objSCP)
        && isset($menuElements['single_stic_activities_calendar'])) {
        $agendaHtml = sticpa_home_agenda_html($objSCP);
    }
    $showAgenda = ($agendaHtml !== '');

    /**
     * ORDEN CON SENTIDO EN LA HOME.
     * ------------------------------------------------------------------
     * Los mismos tres bloques que el menú del móvil: primero lo que la
     * persona VIENE A HACER (apuntarse a algo, ver qué tiene), luego las
     * herramientas del equipo de monitores y aparte —más pequeño— lo de «tu
     * cuenta», que se toca una vez cada muchos meses. Para quien es del
     * equipo, lo que viene a hacer es pasar lista: su bloque va el primero
     * (plan 043, CAR-1). Dentro de cada bloque,
     * el orden del menú, así que añadir una sección nueva sigue funcionando
     * sin tocar esto.
     */
    $accountKeys = array(
        'single_stic_comunica_perfil',
        'single_stic_comunica_monitor',
        'single_stic_comunica_laico',
        'single_stic_profile',
        'single_stic_tutor_profile',
        'single_stic_forma_pago',
        'single_stic_profile_selection',
        'single_stic_password_change',
        'single_stic_unsubscribe',
    );
    // El orden de «Tu día a día» es EL DEL MENÚ (getSticMenuElements): antes
    // había aquí una segunda lista de prioridades, y la home y la barra decían
    // cosas distintas. Ahora el menú ya viene ordenado por uso, así que basta.

    /* EL GRUPO «EQUIPO DE MONITORES».
     * ------------------------------------------------------------------
     * Lo de monitor no es «tu día a día» (eso es lo que uno viene a hacer como
     * miembro: apuntarse, mirar sus pagos) ni «tu cuenta»: es otro sombrero.
     * Van aquí las HERRAMIENTAS del equipo (Pasar lista, Grupos y fichas,
     * Coordinación); tus propios datos de monitor van en «Tu perfil», con el
     * resto de tus datos.
     *
     * Aquí van juntas, en su propio bloque y con el motivo escrito: quien entra
     * ve de un vistazo qué le corresponde por ser del equipo y qué, además, por
     * coordinar. El orden y la lista los decide sticpa_equipo_secciones(), la
     * misma que usa el menú. */
    $equipoKeys = (function_exists('sticpa_equipo_es_del_equipo') && sticpa_equipo_es_del_equipo())
        ? array_keys(sticpa_equipo_secciones())
        : array();

    $mainCards = array();
    $accountCards = array();
    $equipoCards = array();
    foreach ($menuElements as $key => $label) {
        if (in_array($key, $equipoKeys, true)) {
            $equipoCards[$key] = $label;
        } elseif (in_array($key, $accountKeys, true)) {
            $accountCards[$key] = $label;
        } else {
            $mainCards[$key] = $label;
        }
    }
    // En el orden de sticpa_equipo_secciones(), no en el del menú.
    $ordenEquipo = array();
    foreach ($equipoKeys as $key) {
        if (isset($equipoCards[$key])) {
            $ordenEquipo[$key] = $equipoCards[$key];
        }
    }
    $equipoCards = $ordenEquipo;
    // Las de cuenta en el orden en que aparecen en $accountKeys.
    $orderedAccount = array();
    foreach ($accountKeys as $key) {
        if (isset($accountCards[$key])) {
            $orderedAccount[$key] = $accountCards[$key];
        }
    }
    $accountCards = $orderedAccount + $accountCards;

    // Si no hubiera nada "principal", no partimos en dos: todo junto.
    if (empty($mainCards)) {
        $mainCards = $accountCards;
        $accountCards = array();
    }

    /** Pinta una tarjeta de acceso. */
    $renderCard = function ($key, $label) use ($goIcon) {
        $meta = sticpa_home_card_meta($key);
        ?>
        <a class="stic-dash-card" href="?internalpage=<?= esc_attr($key); ?>">
            <span class="stic-dash-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $meta['icon']; ?></svg>
            </span>
            <span class="stic-dash-title"><?= esc_html(__($label, 'sticpa')); ?></span>
            <p class="stic-dash-desc"><?= esc_html($meta['desc']); ?></p>
            <span class="stic-dash-go"><?= esc_html__('Entrar', 'sticpa'); ?> <?= $goIcon; ?></span>
        </a>
        <?php
    };
    ?>
    <?php if ($equipoCards) : ?>
        <?php /* LO PRIMERO, ANTES QUE «ACTIVIDADES» (plan 043, CAR-1, 10/10/2026).
                 Iba entre «Actividades» y «Tu perfil», y un monitor pasa lista
                 todos los sábados y se apunta a algo tres o cuatro veces al
                 curso: a 375 «Pasar lista» quedaba bajo el pliegue, debajo de
                 cinco tarjetas y de la agenda. Mismo orden que el menú
                 (getSticMenuElements) y que el desplegable del móvil. Solo hay
                 tarjetas aquí para quien es del equipo, así que a los demás no
                 les cambia nada. El chip y la frase
                 dicen POR QUÉ se ve, que es lo que no se podía saber antes:
                 las pantallas de coordinación aparecían sin más. El alcance
                 concreto («coordinas el COM») no se dice aquí porque saberlo
                 cuesta una consulta al CRM y esto es la home; sí se dice
                 dentro, en las pantallas de coordinación. */ ?>
        <section class="stic-home-account stic-home-equipo">
            <p class="stic-section-label stic-section-label--mini stic-section-label--conchips">
                <?= esc_html__('Equipo de monitores', 'sticpa'); ?>
                <?= function_exists('sticpa_equipo_chips_html') ? sticpa_equipo_chips_html() : ''; ?>
            </p>
            <div class="stic-dashboard-grid stic-dashboard-grid--mini">
                <?php foreach ($equipoCards as $key => $label) { $renderCard($key, $label); } ?>
            </div>
        </section>
    <?php endif; ?>

    <div class="stic-home-layout<?= $showAgenda ? '' : ' stic-home-layout--solo'; ?>">
        <div class="stic-home-main">
            <?php
            // «Actividades» encabezando un único acceso, «Pagos», no dice nada
            // (la portada del familiar): entonces la etiqueta es «Tus pagos»
            // (FAM-a11).
            $mainLabel = $accountCards ? __('Actividades', 'sticpa') : __('Tus secciones', 'sticpa');
            if (array_keys($mainCards) === array('list_stic_payments')) {
                $mainLabel = __('Tus pagos', 'sticpa');
            }
            ?>
            <p class="stic-section-label"><?= esc_html($mainLabel); ?></p>

            <div class="stic-dashboard-grid">
                <?php foreach ($mainCards as $key => $label) { $renderCard($key, $label); } ?>
            </div>

        </div>

        <?php if ($showAgenda) : ?>
            <aside class="stic-home-aside"><?= $agendaHtml; ?></aside>
        <?php endif; ?>
    </div>

    <?php if ($accountCards) : ?>
        <?php // "Tu perfil" va FUERA de la rejilla de 2 columnas: es el cierre de
              // la página (en móvil, lo último; en escritorio, una fila a lo ancho). ?>
        <section class="stic-home-account">
            <p class="stic-section-label stic-section-label--mini"><?= esc_html__('Tu perfil', 'sticpa'); ?></p>
            <div class="stic-dashboard-grid stic-dashboard-grid--mini">
                <?php foreach ($accountCards as $key => $label) { $renderCard($key, $label); } ?>
            </div>
        </section>
    <?php endif; ?>
</div>
