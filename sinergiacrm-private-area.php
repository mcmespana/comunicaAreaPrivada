<?php

/*
 * Plugin Name:       SinergiaCRM Private Area
 * Description:       Private area plugin for SinergiaCRM
 * Version:           1.5
 * Author:            SinergiaTIC
 * Author URI:        https://www.sinergiacrm.org
 * Text Domain:       sticpa
 * Domain Path:       /languages
 */

// Comment the following line to disable tutor-profiles-family functionality
define ('RELATIONSHIP_TUTOR_TYPES',  array('father', 'mother', 'legal', 'carer'));

include_once plugin_dir_path(__FILE__) . '/inc/stic-class-6.php';
include_once plugin_dir_path(__FILE__) . '/inc/stic-formatter.php';
include_once plugin_dir_path(__FILE__) . 'menu.php';
include_once plugin_dir_path(__FILE__) . '/inc/stic-formController.php';
include_once plugin_dir_path(__FILE__) . '/inc/stic-listController.php';
include_once plugin_dir_path(__FILE__) . '/inc/stic-script-vars.php';

// Load translation files
add_action('plugins_loaded', 'sticpa_load_languages');

/**
 * This function is used through the rest of the plugin to determine if it has to use "Contacts" or "Accounts" module to log in users

 *
 * @return void
 */
function getDestinationModule()
{
    // $moduleToUse = 'Accounts';
    // $moduleToUse = 'Contacts';
    // Con sesión abierta manda la sesión, SIEMPRE. Antes ganaba `scp_module`
    // del request, y el guardado del perfil hacía set_entry sobre el módulo que
    // dijera el cliente. Del request solo se acepta en el login (el selector
    // de la opción "Any"), y solo con uno de los dos valores que existen.
    if (isset($_SESSION['scp_module'])) {
        $scp_module = $_SESSION['scp_module'];
    } elseif (isset($_REQUEST['scp_module']) && in_array($_REQUEST['scp_module'], array('Contacts', 'Accounts'), true)) {
        $scp_module = $_REQUEST['scp_module'];
    } else {
        $scp_module = get_option('sticpa_scp_module');
    }
    return $scp_module;
}

function sticpa_load_languages()
{
    $text_domain = 'sticpa';
    $path_languages = basename(dirname(__FILE__)) . '/languages/';
    load_plugin_textdomain($text_domain, false, $path_languages);
}

// Las comprobaciones de seguridad de los handlers (sesión, propiedad, campos
// firmados, destino de las redirecciones). Antes que stic-action.php, que las usa.
include plugin_dir_path(__FILE__) . 'inc/stic-security.php';
include plugin_dir_path(__FILE__) . 'inc/stic-action.php';
// stic-theme.php ANTES de stic-magic-login.php: la pantalla puente del enlace
// mágico resuelve su apariencia con sticpa_theme_pref().
include plugin_dir_path(__FILE__) . 'inc/stic-theme.php';
include plugin_dir_path(__FILE__) . 'inc/stic-magic-login.php';
include plugin_dir_path(__FILE__) . 'inc/stic-otp.php';
include plugin_dir_path(__FILE__) . 'inc/stic-app-links.php';
include plugin_dir_path(__FILE__) . 'inc/stic-comunica-roles.php';
include plugin_dir_path(__FILE__) . 'inc/stic-family.php';
// El equipo de monitores (quién entra en «lo de monitor» y POR QUÉ) va detrás
// de los roles y de la familia: usa la detección de rol y la audiencia.
include plugin_dir_path(__FILE__) . 'inc/stic-equipo.php';
include plugin_dir_path(__FILE__) . 'inc/stic-calendar.php';
// La ficha de registro va ANTES que los módulos que la usan (Eventos y el
// resto): les presta los iconos, las fechas en lenguaje humano y el formato.
include plugin_dir_path(__FILE__) . 'inc/stic-record-view.php';
include plugin_dir_path(__FILE__) . 'inc/stic-events.php';
// El cuerpo de los eventos: el MISMO renderizador que la página pública de
// actividades (comunicaFormularios la copia de aquí). Ver su cabecera.
include_once plugin_dir_path(__FILE__) . 'inc/eventos-cuerpo.php';
include plugin_dir_path(__FILE__) . 'inc/stic-event-web.php';
include plugin_dir_path(__FILE__) . 'inc/stic-event-audience.php';
include plugin_dir_path(__FILE__) . 'inc/stic-registrations.php';
include plugin_dir_path(__FILE__) . 'inc/stic-externos.php';
include plugin_dir_path(__FILE__) . 'inc/stic-formulario-evento.php';
include plugin_dir_path(__FILE__) . 'inc/stic-payments.php';
// La forma de pago de la persona (IBAN y medio) y cómo llega a lo que aún no se ha cobrado.
include plugin_dir_path(__FILE__) . 'inc/stic-forma-pago.php';
include plugin_dir_path(__FILE__) . 'inc/stic-documents.php';
include plugin_dir_path(__FILE__) . 'inc/stic-sessions.php';
// Pasar Lista: la lógica pura (curso, sesión que toca, porcentajes) va primero
// porque las otras dos la usan.
include plugin_dir_path(__FILE__) . 'inc/stic-pasar-lista.php';
include plugin_dir_path(__FILE__) . 'inc/stic-pasar-lista-crm.php';
// Pasar Lista por el middleware (comunicaMiddleware), con la API detrás.
include plugin_dir_path(__FILE__) . 'inc/stic-middleware.php';
include plugin_dir_path(__FILE__) . 'inc/stic-pasar-lista-ui.php';
include plugin_dir_path(__FILE__) . 'inc/stic-pasar-lista-eventos.php';
include plugin_dir_path(__FILE__) . 'inc/stic-pasar-lista-envio.php';
// Grupos de actividad de un evento (patrullas, habitaciones…), de Comunica Tools.
include plugin_dir_path(__FILE__) . 'inc/stic-grupos-actividad.php';
include plugin_dir_path(__FILE__) . 'inc/stic-pasar-lista-sw.php';
include plugin_dir_path(__FILE__) . 'inc/stic-pasar-lista-warm.php';
include plugin_dir_path(__FILE__) . 'inc/stic-pasar-lista-diag.php';
// Velocidad: lo que el área no pide (hojas y scripts ajenos que se apartan de
// sus páginas) y la medida de cada petición. Plan 042.
include plugin_dir_path(__FILE__) . 'inc/stic-perf.php';

add_action('admin_menu', 'sugar_crm_portal_create_menu');

/**
 * Página interna pedida (?internalpage), saneada con la misma whitelist que
 * sticpa_resolve_page_file. '' si no se pide ninguna (home/login).
 * Se usa para decidir qué librerías pesadas encolar (plan 010).
 */
function sticpa_current_internal_page()
{
    $page = isset($_REQUEST['internalpage']) ? (string) $_REQUEST['internalpage'] : '';
    return preg_match('/^[a-z0-9_]+$/', $page) ? $page : '';
}

// Add JS script for form management
// Don't add the action to avoid including the js in all the pages of the site. Instead it is loaded when the shortcode is applied
// add_action("wp_enqueue_scripts", "dcms_insertar_js");
/**
 * MAPA DE LIBRERÍAS POR PÁGINA (plan 010) — al añadir una página que use una
 * lib pesada hay que añadirla aquí:
 *   · FullCalendar (+locale)  → solo single_stic_activities_calendar.
 *   · DataTables (JS; el CSS vendorizado se encola en
 *     sugar_crm_portal_style_and_script) → solo páginas list_*.
 *   · Selectize (multiselect) → páginas de formulario single_* (los multienum
 *     pueden venir de la definición del CRM sin declararse en la página, así
 *     que se es conservador: TODAS las single_* menos el calendario).
 *   · iban.js → páginas con validación de IBAN (payment_form, tutor_profile,
 *     profile, payments, payment_commitments).
 *   · stic-cropper → solo páginas con input de archivo (documents,
 *     comunica_monitor, comunica_perfil, profile).
 *   · stic-utils / stic-ui / stic-init → SIEMPRE (propios, ligeros).
 * Sin ?internalpage (home/login/selección de perfil) no se carga ninguna pesada.
 */
function dcms_insertar_js()
{
    $page = sticpa_current_internal_page();
    $isList = strpos($page, 'list_') === 0;
    $isCalendar = ($page === 'single_stic_activities_calendar');
    $isPasarLista = function_exists('sticpa_es_pantalla_pl') && sticpa_es_pantalla_pl($page);
    $isSingleForm = (strpos($page, 'single_') === 0) && !$isCalendar && !$isPasarLista;
    $ibanPages = array(
        'single_stic_payment_form',
        'single_stic_forma_pago',
        'single_stic_tutor_profile',
        'single_stic_profile',
        'single_stic_payments',
        'single_stic_payment_commitments',
    );

    if (in_array($page, $ibanPages, true)) {
        wp_register_script('sugarcrm', plugin_dir_url(__FILE__) . 'js/iban.js', array('jquery'), '1', true);
        wp_enqueue_script('sugarcrm');
    }
    if ($isCalendar) {
        // Build minificado (269 KB vs 718 KB del sin minificar que se cargaba antes).
        wp_register_script('fullcalendar', plugin_dir_url(__FILE__) . 'js/fullcalendar/lib/main.min.js', array('jquery'), '1', true);
        wp_enqueue_script('fullcalendar');
        // Solo el locale del idioma activo; el paquete con TODOS los idiomas (24 KB)
        // queda como fallback si no existe el archivo del locale.
        $fcLocale = strtolower(str_replace('_', '-', get_locale()));
        $fcLocaleShort = explode('-', $fcLocale)[0];
        $fcLocaleRel = null;
        foreach (array($fcLocale, $fcLocaleShort) as $candidate) {
            if ($candidate && $candidate !== 'en' && file_exists(plugin_dir_path(__FILE__) . 'js/fullcalendar/lib/locales/' . $candidate . '.js')) {
                $fcLocaleRel = 'js/fullcalendar/lib/locales/' . $candidate . '.js';
                break;
            }
        }
        if ($fcLocaleRel === null && $fcLocaleShort !== 'en') {
            $fcLocaleRel = 'js/fullcalendar/lib/locales-all.min.js';
        }
        if ($fcLocaleRel !== null) {
            wp_register_script('fullcalendar-locale', plugin_dir_url(__FILE__) . $fcLocaleRel, array('fullcalendar'), '1', true);
            wp_enqueue_script('fullcalendar-locale');
        }
    }
    // Versión por filemtime en los JS propios: cada deploy rompe la caché.
    $jsver = function ($rel) {
        $path = plugin_dir_path(__FILE__) . $rel;
        return file_exists($path) ? filemtime($path) : '1';
    };
    wp_register_script('sugarcrm-own', plugin_dir_url(__FILE__) . 'js/stic-utils.js', array('jquery'), $jsver('js/stic-utils.js'), true);
    wp_enqueue_script('sugarcrm-own');
    // UI helpers: overlay de carga + toggle de contraseña (sin dependencias)
    wp_register_script('stic-ui', plugin_dir_url(__FILE__) . 'js/stic-ui.js', array(), $jsver('js/stic-ui.js'), true);
    wp_enqueue_script('stic-ui');
    // Cropper de fotos móvil-first: solo en las páginas que tienen input de
    // archivo. Se cargaba en TODAS (login, home, selección de participante
    // incluidos), que son justo las del primer arranque de la app.
    $cropperPages = array(
        'single_stic_documents',
        'single_stic_comunica_monitor',
        'single_stic_comunica_perfil',
        'single_stic_profile',
    );
    if (in_array($page, $cropperPages, true)) {
        wp_register_script('stic-cropper', plugin_dir_url(__FILE__) . 'js/stic-cropper.js', array(), $jsver('js/stic-cropper.js'), true);
        wp_enqueue_script('stic-cropper');
    }
    // Pasar Lista: ciclo de toque, gesto largo y guardado en lote. Sin jQuery,
    // porque es la pantalla que tiene que abrir rápido en la webview.
    if ($isPasarLista) {
        wp_register_script('stic-pasar-lista', plugin_dir_url(__FILE__) . 'js/stic-pasar-lista.js', array(), $jsver('js/stic-pasar-lista.js'), true);
        wp_enqueue_script('stic-pasar-lista');
    }
    // We use only one file for plugin literals, so although theoretically we should call this function twice (one efor each js), we only call it once.
    wp_localize_script('sugarcrm-own', 'stic_script_vars', getSticScriptVars());
    if ($isSingleForm) {
        wp_register_script('multiselect', plugin_dir_url(__FILE__) . 'js/selectize.min.js', array('jquery'), '1', true);
        wp_enqueue_script('multiselect');
    }
    // DataTables se REGISTRA pero no se carga (plan 031). Ningún listado la usa
    // ya —todos se pintan con tarjetas propias— y eran 90 KB de JS más su CSS
    // en cada toque de un listado. Si algún día vuelve a usarse makeList(), la
    // carga ella misma (inc/stic-listController.php).
    wp_register_script('datatables', plugin_dir_url(__FILE__) . 'js/jquery.dataTables.min.js', array('jquery'), '1', true);
    // Init dirigida por data-* (plan 021): lee data-dt-settings / data-fc-settings
    // y arranca DataTables/FullCalendar sin <script> inline en el body.
    if ($isList || $isCalendar) {
        $initDeps = array('jquery', 'sugarcrm-own');
        if ($isCalendar) {
            $initDeps[] = 'fullcalendar';
        }
        wp_register_script('stic-init', plugin_dir_url(__FILE__) . 'js/stic-init.js', $initDeps, $jsver('js/stic-init.js'), true);
        wp_enqueue_script('stic-init');
    }
}

function sugar_crm_portal_create_menu()
{

    //create admin side menu
    add_menu_page('SinergiaCRM Private Area', __('SinergiaCRM Private Area', 'sticpa'), 'administrator', 'sugar-crm-portal', 'sugar_crm_portal_settings_page');

    //call register settings function
    add_action('admin_init', 'register_sugar_crm_portal_settings');
}

function register_sugar_crm_portal_settings()
{
//register our settings
    register_setting('sugar_crm_portal-settings-group', 'sticpa_scp_name');
    register_setting('sugar_crm_portal-settings-group', 'sticpa_scp_host_url');
    register_setting('sugar_crm_portal-settings-group', 'sticpa_scp_rest_url');
    register_setting('sugar_crm_portal-settings-group', 'sticpa_scp_username');
    register_setting('sugar_crm_portal-settings-group', 'sticpa_scp_password');
    register_setting('sugar_crm_portal-settings-group', 'sticpa_scp_module');
    register_setting('sugar_crm_portal-settings-group', 'sticpa_scp_area_url');
    register_setting('sugar_crm_portal-settings-group', 'sticpa_scp_case_per_page');
    register_setting('sugar_crm_portal-settings-group', 'sticpa_scp_sugar_crm_version');
    register_setting('sugar_crm_portal-settings-group', 'sticpa_android_sha256');
    register_setting('sugar_crm_portal-settings-group', 'sticpa_card_campaign_id');
}

function sugar_crm_portal_settings_page()
{
    ; // Admin side page options
    ?>
        <div class='wrap'>
            <h2><?=__('SinergiaCRM Private Area Settings', 'sticpa');?></h2>

            <form method='post' action='options.php'>
                <?php settings_fields('sugar_crm_portal-settings-group');?>
                <?php do_settings_sections('sugar_crm_portal-settings-group');?>
                <table class='form-table'>
                    <tr valign='top'>
                        <th scope='row'><?=__('Portal Name', 'sticpa');?></th>
                        <td><input type='text'  class='regular-text' value="<?php echo get_option('sticpa_scp_name'); ?>" name='sticpa_scp_name'></td>
                    </tr>

                    <tr valign='top'>
                        <th scope='row'><?=__('Host URL', 'sticpa');?></th>
                        <td>
                            <input type='text'  class='regular-text' value="<?php echo get_option('sticpa_scp_host_url'); ?>" name='sticpa_scp_host_url'>
                            <p class="description"><?=__('CRM URL, ex: https://example.sinergiacrm.org', 'sticpa');?><p>
                        </td>
                    </tr>

                    <tr valign='top'>
                        <th scope='row'><?=__('REST URL', 'sticpa');?></th>
                        <td>
                            <input type='text'  class='regular-text' value="<?php echo get_option('sticpa_scp_rest_url'); ?>" name='sticpa_scp_rest_url'>
                            <p class="description"><?=__('URL API connection, ex: https://example.sinergiacrm.org/custom/service/v4_1_SticCustom/rest.php', 'sticpa');?><p>
                        </td>
                    </tr>

                    <tr valign='top'>
                        <th scope='row'><?=__('Username', 'sticpa');?></th>
                        <td><input type='text' value="<?php echo get_option('sticpa_scp_username'); ?>" name='sticpa_scp_username'></td>
                    </tr>

                    <tr valign='top'>
                        <th scope='row'><?=__('Password', 'sticpa');?></th>
                        <td><input type='password' value="<?php echo get_option('sticpa_scp_password'); ?>" name='sticpa_scp_password'></td>
                    </tr>

                    <tr valign='top'>
                        <th scope='row'>Module</th>
                        <!-- <td><input value="<?php echo get_option('sticpa_scp_module'); ?>" name='sticpa_scp_module'></td> -->
                        <td>
                            <?php echo build_dropdown_modules(); ?>
                        </td>
                    </tr>
                    <tr valign='top'>
                        <th scope='row'><?=__('URL del área privada', 'sticpa');?></th>
                        <td>
                            <input type='text' class='regular-text' value="<?php echo get_option('sticpa_scp_area_url'); ?>" name='sticpa_scp_area_url'>
                            <p class="description"><?=__('Página pública donde está el shortcode. Se usa para construir los enlaces de acceso. En MCM es https://comunica.movimientoconsolacion.com/ap/ (con la barra final).', 'sticpa');?></p>
                        </td>
                    </tr>

                    <tr valign='top'>
                        <th scope='row'><?=__('Huella SHA-256 de la app Android', 'sticpa');?></th>
                        <td>
                            <input type='text' class='regular-text' value="<?php echo esc_attr(get_option('sticpa_android_sha256')); ?>" name='sticpa_android_sha256'>
                            <p class="description"><?=__('Necesaria para que los enlaces de los correos abran la app en Android. Play Console → Setup → App integrity → App signing → «SHA-256 certificate fingerprint». Formato AA:BB:…:99, varias separadas por comas. En iOS no hace falta nada.', 'sticpa');?></p>
                        </td>
                    </tr>

                    <tr valign='top'>
                        <th scope='row'><?=__('Campaña de los pagos con tarjeta', 'sticpa');?></th>
                        <td>
                            <input type='text' class='regular-text' value="<?php echo esc_attr(get_option('sticpa_card_campaign_id')); ?>" name='sticpa_card_campaign_id' placeholder='<?php echo esc_attr(sticpa_card_campaign_default()); ?>'>
                            <p class="description"><?=__('Id de la campaña del CRM de la que cuelgan los pagos con tarjeta (el formulario de pago de SinergiaCRM la exige, y tiene que estar ACTIVA o el pago falla). Vacío = «Pagos con tarjeta».', 'sticpa');?></p>
                        </td>
                    </tr>

                    <tr>
                      <th scope='row'><?=__('Shortcode', 'sticpa');?></th>
                      <td>
                        <p><?=__('In order to show the private area, please insert this shortcode in a page', 'sticpa');?>: <code>[sinergiacrm-private-area]</code></p>
                        <p><?=__('Also, follow the documentation at', 'sticpa');?> <a href="https://wikisuite.sinergiacrm.org/index.php?title=Plugin_Wordpress_para_gesti%C3%B3n_de_%C3%81rea_Privada" target="_blank">https://wikisuite.sinergiacrm.org/index.php?title=Plugin_Wordpress_para_gesti%C3%B3n_de_%C3%81rea_Privada</a></p>
                      </td>

                    </tr>
                </table>
                <?php submit_button();?>
            </form>
        </div>
    <?php

    if (class_exists('SugarRestApiCall')) {
        $objSCP = SugarRestApiCall::getObjSCP();
        if ($objSCP->login() != null) {
            ?>
                    <div class='updated settings-error' id='setting-error-settings_updated'>
                        <p><strong><?=__('Successful connection', 'sticpa');?></strong></p>
                    </div>
                <?php
} else {
            ?>
                    <div class='error settings-error' id='setting-error-settings_updated'>
                        <p><strong><?=__('Connection not successful. Please check REST URL, Username and Password', 'sticpa');?></strong></p>
                    </div>
                <?php
}
    } else {
        ?>
                <div class='error settings-error' id='setting-error-settings_updated'>
                    <p><strong><?=__('Connection not successful. Please check REST URL, Username and Password', 'sticpa');?></strong></p>
                </div>
            <?php
}

    // Tools: bulk token generation, find user, view token, "log in as".
    if (function_exists('sticpa_render_admin_tools')) {
        sticpa_render_admin_tools();
    }
}

function build_dropdown_modules()
{
    $module = get_option('sticpa_scp_module');

    if ($module == 'Contacts') {
        ?> <select value="<?php echo $module; ?>" name='sticpa_scp_module'>
          <option value="" >  </option>
          <option value="Contacts" selected > <?php _e('Contacts', 'sticpa');?> </option>
          <option value="Accounts" > <?php _e('Accounts', 'sticpa');?> </option>
          <option value="Any"> <?php _e('Contacts or Accounts', 'sticpa');?> </option>
          </select> <?php
  } else if ($module == 'Accounts') {
          ?> <select value="<?php echo $module; ?>" name='sticpa_scp_module'>
          <option value="" >  </option>
          <option value="Contacts" > <?php _e('Contacts', 'sticpa');?> </option>
          <option value="Accounts" selected ><?php _e('Accounts', 'sticpa');?></option>
          <option value="Any" > <?php _e('Contacts or Accounts', 'sticpa');?> </option>
          </select> <?php
  } else if ($module == 'Any') {
          ?> <select value="<?php echo $module; ?>" name='sticpa_scp_module'>
          <option value="" >  </option>
          <option value="Contacts"><?php _e('Contacts', 'sticpa');?></option>
          <option value="Accounts" > <?php _e('Accounts', 'sticpa');?> </option>
          <option value="Any" selected> <?php _e('Contacts or Accounts', 'sticpa');?> </option>
          </select> <?php
  }  else {
    ?> <select value="" name='sticpa_scp_module'>
    <option value="" >  </option>
    <option value="Contacts"><?php _e('Contacts', 'sticpa');?></option>
    <option value="Accounts" > <?php _e('Accounts', 'sticpa');?> </option>
    <option value="Any" > <?php _e('Contacts or Accounts', 'sticpa');?> </option>
    </select> <?php
}
}

/**
 * Devuelve un icono SVG inline (stroke "currentColor") para usar en el área.
 * Mantiene el markup limpio y evita dependencias de fuentes de iconos.
 */
function sticpa_icon($name, $class = '')
{
    $paths = array(
        'user'     => "<circle cx='12' cy='8' r='4'/><path d='M4 21v-1a8 8 0 0 1 16 0v1'/>",
        'lock'     => "<rect x='4' y='11' width='16' height='10' rx='2'/><path d='M8 11V7a4 4 0 0 1 8 0v4'/>",
        'eye'      => "<path d='M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z'/><circle cx='12' cy='12' r='3'/>",
        'eye-off'  => "<path d='M9.9 4.24A10.6 10.6 0 0 1 12 4c6.5 0 10 7 10 7a16.6 16.6 0 0 1-3 3.7M6.2 6.2A16.4 16.4 0 0 0 2 11s3.5 7 10 7a10.5 10.5 0 0 0 4.3-.9'/><path d='M3 3l18 18'/>",
        'mail'     => "<rect x='3' y='5' width='18' height='14' rx='2'/><path d='m3 7 9 6 9-6'/>",
        'sparkles' => "<path d='M12 3l1.8 4.5L18 9l-4.2 1.5L12 15l-1.8-4.5L6 9l4.2-1.5L12 3Z'/><path d='M19 14l.9 2.3L22 17l-2.1.7L19 20l-.9-2.3L16 17l2.1-.7L19 14Z'/>",
        'send'     => "<path d='M22 2 11 13'/><path d='M22 2 15 22l-4-9-9-4 20-7Z'/>",
        'switch'   => "<path d='M17 2l4 4-4 4'/><path d='M3 11V9a4 4 0 0 1 4-4h14'/><path d='M7 22l-4-4 4-4'/><path d='M21 13v2a4 4 0 0 1-4 4H3'/>",
        'logout'   => "<path d='M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4'/><path d='M16 17l5-5-5-5'/><path d='M21 12H9'/>",
        'help'     => "<circle cx='12' cy='12' r='10'/><path d='M9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3'/><path d='M12 17h.01'/>",
        'chevron'  => "<path d='m6 9 6 6 6-6'/>",
        'more'     => "<path d='M5 12h.01M12 12h.01M19 12h.01'/>",
        'shield'   => "<path d='M12 3l8 3v6c0 4.5-3.2 7.7-8 9-4.8-1.3-8-4.5-8-9V6l8-3Z'/><path d='m9 12 2 2 4-4'/>",
        'arrow'    => "<path d='M5 12h14'/><path d='m13 6 6 6-6 6'/>",
        'calendar' => "<rect x='3' y='4' width='18' height='18' rx='2'/><path d='M16 2v4M8 2v4M3 10h18'/>",
        'check'    => "<path d='M9 11l3 3L22 4'/><path d='M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11'/>",
        'doc'      => "<path d='M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z'/><path d='M14 2v6h6M9 13h6M9 17h6'/>",
    );
    $inner = $paths[$name] ?? '';
    return "<svg class='" . esc_attr($class) . "' viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='2' stroke-linecap='round' stroke-linejoin='round' aria-hidden='true'>" . $inner . "</svg>";
}

/**
 * Metadatos (icono SVG interno + descripción) de cada sección del área privada.
 * Fuente ÚNICA usada por el menú (menu.php) y la pantalla de bienvenida
 * (pages/single_stic_home.php). Para añadir una sección nueva basta con sumar su
 * clave aquí; si no está, se usa un icono/descr. por defecto (nunca se rompe).
 *
 * @return array{icon:string,desc:string}
 */
function sticpa_section_meta($key)
{
    $map = array(
        'single_stic_home' => array(
            'desc' => __('Vuelve a tu página de inicio.', 'sticpa'),
            'icon' => "<path d='M3 11l9-8 9 8'/><path d='M5 10v10a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V10'/><path d='M9 21v-6h6v6'/>",
        ),
        'list_stic_events' => array(
            'desc' => __('Las actividades a las que te puedes apuntar.', 'sticpa'),
            'icon' => "<rect x='3' y='4' width='18' height='18' rx='2'/><path d='M16 2v4M8 2v4M3 10h18'/>",
        ),
        'list_stic_registrations' => array(
            'desc' => __('A qué estás apuntado y en qué estado está.', 'sticpa'),
            'icon' => "<path d='M9 11l3 3L22 4'/><path d='M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11'/>",
        ),
        'list_stic_documents' => array(
            'desc' => __('Tus documentos, para verlos y descargarlos.', 'sticpa'),
            'icon' => "<path d='M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z'/><path d='M14 2v6h6M9 13h6M9 17h6'/>",
        ),
        'list_stic_payments' => array(
            'desc' => __('Tus pagos y recibos, con su estado.', 'sticpa'),
            'icon' => "<rect x='2' y='5' width='20' height='14' rx='2'/><path d='M2 10h20'/>",
        ),
        'list_stic_payment_commitments' => array(
            'desc' => __('Revisa tus compromisos de pago.', 'sticpa'),
            'icon' => "<path d='M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6'/>",
        ),
        'single_stic_payment_form' => array(
            'desc' => __('Realiza un pago de forma segura.', 'sticpa'),
            'icon' => "<rect x='2' y='5' width='20' height='14' rx='2'/><path d='M2 10h20M6 15h4'/>",
        ),
        'single_stic_activities_calendar' => array(
            'desc' => __('Tus actividades, día a día.', 'sticpa'),
            'icon' => "<rect x='3' y='4' width='18' height='18' rx='2'/><path d='M16 2v4M8 2v4M3 10h18M8 14h.01M12 14h.01M16 14h.01'/>",
        ),
        'single_stic_password_change' => array(
            'desc' => __('Con qué usuario entras y tu contraseña, por si no quieres esperar al correo.', 'sticpa'),
            'icon' => "<rect x='4' y='11' width='16' height='10' rx='2'/><path d='M8 11V7a4 4 0 0 1 8 0v4'/>",
        ),
        'single_stic_profile' => array(
            'desc' => __('Consulta y edita tus datos personales.', 'sticpa'),
            'icon' => "<circle cx='12' cy='8' r='4'/><path d='M4 21v-1a8 8 0 0 1 16 0v1'/>",
        ),
        'single_stic_tutor_profile' => array(
            'desc' => __('Tus datos como familiar: contacto y dirección.', 'sticpa'),
            'icon' => "<circle cx='12' cy='8' r='4'/><path d='M4 21v-1a8 8 0 0 1 16 0v1'/>",
        ),
        'single_stic_forma_pago' => array(
            'desc' => __('Cómo pagas: domiciliación, transferencia o Bizum, y tu IBAN.', 'sticpa'),
            'icon' => "<rect x='2' y='5' width='20' height='14' rx='2'/><path d='M2 10h20M6 15h4'/>",
        ),
        'single_stic_profile_selection' => array(
            'desc' => __('Elige a qué participante quieres ver.', 'sticpa'),
            'icon' => "<path d='M16 21v-2a4 4 0 0 0-8 0v2'/><circle cx='12' cy='7' r='4'/><path d='M22 21v-2a4 4 0 0 0-3-3.87'/>",
        ),
        // «Relaciones con la organización», «Contactos de la organización» y
        // «Organizaciones miembro» tenían su icono aquí. Se archivaron el
        // 19/09/2026 (pages/archivo/README.md) y no se enseñan en ninguna
        // parte, así que su entrada en este mapa no describía ya nada.
        'list_stic_sessions' => array(
            'desc' => __('Tus sesiones programadas.', 'sticpa'),
            'icon' => "<circle cx='12' cy='12' r='9'/><path d='M12 7v5l3 2'/>",
        ),
        'list_stic_attendances' => array(
            'desc' => __('Registro de asistencias.', 'sticpa'),
            'icon' => "<path d='M9 11l3 3L22 4'/><path d='M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11'/>",
        ),
        'single_stic_unsubscribe' => array(
            'desc' => __('Gestiona tu baja.', 'sticpa'),
            'icon' => "<circle cx='12' cy='12' r='9'/><path d='M15 9l-6 6M9 9l6 6'/>",
        ),
        'custom_html' => array(
            'desc' => __('Información adicional.', 'sticpa'),
            'icon' => "<circle cx='12' cy='12' r='10'/><path d='M12 16v-4M12 8h.01'/>",
        ),
        'single_stic_comunica_perfil' => array(
            'desc' => __('Tus datos personales, de contacto, MCM, salud y RGPD.', 'sticpa'),
            'icon' => "<circle cx='12' cy='8' r='4'/><path d='M4 21v-1a8 8 0 0 1 16 0v1'/>",
        ),
        'single_stic_comunica_monitor' => array(
            'desc' => __('Tu trayectoria, formación y certificado de delitos sexuales.', 'sticpa'),
            'icon' => "<path d='M22 10 12 5 2 10l10 5 10-5Z'/><path d='M6 12v5c0 1 2 3 6 3s6-2 6-3v-5'/>",
        ),
        'single_stic_comunica_laico' => array(
            'desc' => __('Tu etapa, grupo y datos como laico/a.', 'sticpa'),
            'icon' => "<path d='M12 2v20M5 8h14M5 8l7-4 7 4'/>",
        ),
        // --- Equipo de monitores ---------------------------------------
        // Estas cuatro NO estaban en el mapa y caían al icono por defecto (un
        // reloj) y a «Accede a esta sección», que es la descripción de nada. En
        // la barra se nota poco; en la home, donde la tarjeta es grande y la
        // descripción se lee, se notaba mucho.
        'single_stic_pasar_lista' => array(
            'desc' => __('Marca quién ha venido, sábado a sábado.', 'sticpa'),
            'icon' => "<path d='M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2'/><rect x='9' y='3' width='6' height='4' rx='1'/><path d='m9 14 2 2 4-4'/>",
        ),
        'single_stic_mis_grupos' => array(
            'desc' => __('Los chavales de cada grupo y sus fichas, sin pasar lista.', 'sticpa'),
            'icon' => "<circle cx='9' cy='8' r='3.5'/><path d='M2 20v-1a6 6 0 0 1 12 0v1'/><path d='M17 8.5a3 3 0 0 1 0 5'/><path d='M19 20v-1a5 5 0 0 0-2.5-4'/>",
        ),
        // Una sola entrada para todo lo de coordinar (28/09/2026). Antes eran
        // dos, «Monitores» y «Reuniones», y las dos eran en realidad pasar
        // lista a los monitores; sus fichas estaban en otra pantalla.
        'single_stic_coordinacion' => array(
            // Quien solo acompaña no pasa la lista ni monta reuniones: no se le
            // prometen en la tarjeta.
            'desc' => (function_exists('sticpa_equipo_papeles') && !in_array('coordinacion', sticpa_equipo_papeles(), true))
                ? __('Las fichas y los seguimientos de tu equipo de monitores.', 'sticpa')
                : __('Tu equipo de monitores: fichas, seguimientos, asistencia y reuniones.', 'sticpa'),
            'icon' => "<circle cx='10' cy='8' r='3.5'/><path d='M3 20v-1a6 6 0 0 1 11-3.3'/><path d='m15 17 2 2 4-4'/>",
        ),
    );

    if (isset($map[$key])) {
        return $map[$key];
    }
    return array(
        'desc' => __('Accede a esta sección.', 'sticpa'),
        'icon' => "<circle cx='12' cy='12' r='9'/><path d='M12 8v4l3 2'/>",
    );
}

/** Devuelve el SVG completo del icono de una sección (envoltura sobre sticpa_section_meta). */
function sticpa_section_icon($key, $class = '')
{
    $meta = sticpa_section_meta($key);
    return "<svg class='" . esc_attr($class) . "' viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='2' stroke-linecap='round' stroke-linejoin='round' aria-hidden='true'>" . $meta['icon'] . "</svg>";
}

/**
 * Saludo según la hora del día ("¡Buenos días!"). Un detalle pequeño, pero es
 * la diferencia entre que la pantalla te salude y que te pida credenciales.
 */
function sticpa_greeting()
{
    $hour = (int) (function_exists('current_time') ? current_time('G') : date('G'));
    if ($hour < 6)  { return __('¡Buenas noches!', 'sticpa'); }
    if ($hour < 14) { return __('¡Buenos días!', 'sticpa'); }
    if ($hour < 21) { return __('¡Buenas tardes!', 'sticpa'); }
    return __('¡Buenas noches!', 'sticpa');
}

function sugar_crm_portal_login_form($html = "", $mode = 'magic')
{
    $scp_name = get_option('sticpa_scp_name');
    // Saludo cercano + UNA línea de contexto. Antes había tres cosas diciendo lo
    // mismo (kicker "ÁREA PRIVADA" + "Hola de nuevo" + "Accede a tu área privada
    // de X"), que ocupaban media pantalla de móvil para no aportar nada.
    $title = sticpa_greeting();
    $subtitle = $scp_name != null
        ? sprintf(__('Tu área privada de %s.', 'sticpa'), $scp_name)
        : __('Tu área privada.', 'sticpa');

    // URL de retorno para el enlace mágico (debe llevar un '?' para que el handler
    // pueda añadir '&success=true' al redirigir de vuelta a esta misma pantalla).
    // Con el DESTINO dentro: quien llegó por un enlace a una página del área
    // entra ahí, no a la portada (TODO EV-8, inc/stic-magic-login.php).
    $base_url = strtok($_SERVER['REQUEST_URI'], '?');
    $return_url = sticpa_url_with_destination($base_url . '?stic_auth=1', sticpa_login_destination_args($_GET));

    // ---- Panel de bienvenida (solo en pantallas anchas, ver §4.b del CSS) ----
    // En escritorio la tarjeta se parte en dos: aquí se cuenta qué hay dentro,
    // que es lo que da ganas de entrar; el formulario va al lado. En móvil este
    // bloque no se pinta (display:none) y manda el formulario.
    $perks = array(
        array('calendar', __('Las actividades y sus fechas', 'sticpa')),
        array('check',    __('Tus inscripciones, al día', 'sticpa')),
        array('doc',      __('Documentos siempre a mano', 'sticpa')),
    );
    $perksHtml = '';
    foreach ($perks as $perk) {
        $perksHtml .= "<li><span class='stic-auth-perk-ico'>" . sticpa_icon($perk[0]) . "</span>"
            . "<span class='stic-auth-perk-text'>" . esc_html($perk[1]) . "</span></li>";
    }
    $html .= "
        <aside class='stic-auth-aside' aria-hidden='true'>
            <div class='stic-auth-aside-logo'>" . sticpa_icon('shield') . "</div>
            <p class='stic-auth-aside-claim'>" . esc_html__('Todo lo tuyo, en un sitio', 'sticpa') . "</p>
            <ul class='stic-auth-perks'>" . $perksHtml . "</ul>
        </aside>";

    $html .= "<div class='stic-auth-panel'>";

    // Cabecera de marca.
    $html .= "
        <div class='stic-auth-brand'>
            <div class='stic-auth-logo'>" . sticpa_icon('shield') . "</div>
            <div>
                <h3>" . esc_html($title) . "</h3>
                <p class='stic-auth-sub'>" . esc_html($subtitle) . "</p>
            </div>
        </div>";

    // Mensaje genérico tras pedir un enlace mágico (no revela si el email existe).
    $magicMsg = "";
    if (isset($_REQUEST['success']) && $_REQUEST['success'] == true) {
        $magicMsg = "<span class='success' role='status'>" . __('¡Listo! Si tu correo está registrado, ya tienes el enlace en tu bandeja de entrada. 📩', 'sticpa') . "</span>";
    }
    // El de la vía del documento SÍ es concreto (y por qué, en
    // sticpa_handle_send_access_dni): quien llega aquí es alguien atascado, y
    // un «ha habido un error» lo deja igual de atascado.
    $dniError = isset($_REQUEST['dni_error']) ? sanitize_key($_REQUEST['dni_error']) : '';
    $dniMsg = ($dniError !== '') ? sticpa_dni_error_message($dniError) : '';
    if ($dniMsg !== '') {
        $magicMsg .= "<span class='error stic-msg-long' role='alert'>" . esc_html($dniMsg) . "</span>";
    }
    // El de la vía del correo (31/10/2026): si el correo no está, se dice, con
    // lo que se tecleó y el DNI debajo del botón. Lo tecleado vive en la sesión
    // y no en la URL: un correo en la query acaba en los logs del servidor.
    $emailError = isset($_REQUEST['email_error']) ? sanitize_key($_REQUEST['email_error']) : '';
    $emailMiss = ($emailError === 'nohay');
    $missEmail = '';
    if ($emailMiss) {
        $missEmail = isset($_SESSION['sticpa_email_miss']) ? (string) $_SESSION['sticpa_email_miss'] : '';
        if (!is_email($missEmail)) {
            $missEmail = '';
        }
        $magicMsg .= sticpa_email_miss_message_html($missEmail);
    } elseif ($emailError !== '') {
        $emailMsg = sticpa_email_error_message($emailError);
        if ($emailMsg !== '') {
            $magicMsg .= "<span class='error stic-msg-long' role='alert'>" . esc_html($emailMsg) . "</span>";
        }
    }

    // Selector de idioma (opcional, según plugin de traducción activo).
    $languageHtml = "";
    if (function_exists('pll_the_languages')) {
        $languageSelector = pll_the_languages(array('dropdown' => 1,'show_flags'=>1,'show_names'=>0,'hide_current'=>1, 'echo' => 0));
        $languageHtml = "
        <li class='input_login'>
            <label>" . __('Language', 'sticpa') . ": </label>
            <span>".$languageSelector."</span>
        </li>";
    } elseif (shortcode_exists('wpml_language_selector_widget')) {
        $languageHtml = "
        <li class='input_login'>
            <label>" . __('Language', 'sticpa') . ": </label>
            <div class='wpml-switcher'>".do_shortcode('[wpml_language_selector_widget]')."</div>
        </li>";
    }

    // Selector de módulo (solo cuando la config permite Contacts o Accounts).
    $moduleSelectHTML = "";
    if (get_option('sticpa_scp_module') == "Any") {
        $moduleSelectHTML = "
        <li class='input_login'>
            <label>" . __('Login as', 'sticpa') . ": </label>
            <span class='stic-field'>
                <select name='scp_module' id='stic-module'>
                    <option value='Contacts'>" . __('Contact', 'sticpa') . "</option>
                    <option value='Accounts'>" . __('Account', 'sticpa') . "</option>
                </select>
            </span>
        </li>";
    }

    // data-mode controla qué vista se muestra primero (CSS); el JS la alterna.
    $mode = ($mode === 'password') ? 'password' : 'magic';

    $html .= "<div class='stic-auth' data-mode='" . esc_attr($mode) . "'>";

    /* ---------- TABS: elegir cómo entrar (enlace mágico / contraseña) ---------- */
    $magicSelected = ($mode === 'password') ? 'false' : 'true';
    $passwordSelected = ($mode === 'password') ? 'true' : 'false';
    $html .= "
        <div class='stic-auth-tabs' role='tablist' aria-label='" . esc_attr__('Forma de acceso', 'sticpa') . "'>
            <button type='button' class='stic-auth-tab' data-auth-toggle='magic' role='tab' id='stic-auth-tab-magic' aria-controls='stic-auth-panel-magic' aria-selected='{$magicSelected}'>"
                . sticpa_icon('sparkles') . "<span>" . __('Por correo', 'sticpa') . "</span>
            </button>
            <button type='button' class='stic-auth-tab' data-auth-toggle='password' role='tab' id='stic-auth-tab-password' aria-controls='stic-auth-panel-password' aria-selected='{$passwordSelected}'>"
                . sticpa_icon('lock') . "<span>" . __('Contraseña', 'sticpa') . "</span>
            </button>
        </div>";

    /* ---------- VISTA 1: ENLACE MÁGICO (por defecto) ---------- */
    $html .= "
        <div class='stic-auth-view stic-auth-magic' id='stic-auth-panel-magic' role='tabpanel' aria-labelledby='stic-auth-tab-magic'>
            " . $magicMsg
            // Tras un «ese correo no está» el aviso ya explica qué hacer; la
            // frase de siempre solo repetiría una pantalla con dos ayudas.
            . ($emailMiss ? "" : "<p class='stic-auth-help'>" . __('Te mandamos un código al correo para entrar. Sin contraseñas ni líos.', 'sticpa') . "</p>") . "
            <form action='" . site_url() . "/wp-admin/admin-post.php' method='post' class='stic-loading-form'
                  data-loading-text='" . esc_attr__('Preparando tu acceso…', 'sticpa') . "'
                  data-loading-sub='" . esc_attr__('En unos segundos lo tienes en el correo.', 'sticpa') . "'>
                <ul>
                    <li class='input_login'>
                        <label for='stic-magic-email'>" . __('Tu correo', 'sticpa') . "</label>
                        <span class='stic-field'>
                            <span class='stic-field-icon'>" . sticpa_icon('mail') . "</span>
                            <input type='email' class='input-text' name='forgot-password-email-address' id='stic-magic-email' autocomplete='email' inputmode='email' placeholder='" . esc_attr__('nombre@correo.com', 'sticpa') . "'"
                                . ($missEmail !== '' ? " value='" . esc_attr($missEmail) . "'" : "")
                                . ($emailMiss ? " aria-invalid='true' aria-describedby='stic-email-miss'" : "") . " required>
                        </span>
                    </li>
                    <li class='stic-send'>
                        <input type='hidden' name='action' value='sticpa_send_access'>
                        <input type='hidden' name='scp_current_url' value='" . esc_attr($return_url) . "'>
                        <button type='submit' class='stic-btn-magic'>
                            <span class='stic-btn-magic-icon'>" . sticpa_icon('send') . "</span>
                            <span>" . __('Enviarme el acceso', 'sticpa') . "</span>
                        </button>
                    </li>
                </ul>
            </form>"
            // Debajo del botón: tras un «ese correo no está», la tarjeta del DNI
            // abierta (es la salida); en el resto, la ayuda plegada con qué
            // correo poner y el DNI, que se abre sola al volver de un error
            // del DNI.
            . ($emailMiss
                ? sticpa_email_miss_dni_html($return_url)
                : sticpa_login_help_html($return_url, $dniMsg !== '')) . "
        </div>";

    /* ---------- VISTA 2: USUARIO + CONTRASEÑA ---------- */
    $html .= "
        <div class='stic-auth-view stic-auth-login' id='stic-auth-panel-password' role='tabpanel' aria-labelledby='stic-auth-tab-password'>
            <p class='stic-auth-help'>" . __('Solo si ya creaste una contraseña. Tu usuario es tu DNI.', 'sticpa') . "</p>
            <form name='stic-login-form' id='stic-login-form' class='stic-loading-form' action='' method='post'
                  data-loading-text='" . esc_attr__('Un momento…', 'sticpa') . "'
                  data-loading-sub='" . esc_attr__('Comprobando tu acceso de forma segura.', 'sticpa') . "'>
                <ul>
                    " . $languageHtml . "
                    " . $moduleSelectHTML . "
                    <li class='input_login'>
                        <label for='stic-username'>" . __('Usuario', 'sticpa') . "</label>
                        <span class='stic-field'>
                            <span class='stic-field-icon'>" . sticpa_icon('user') . "</span>
                            <input type='text' class='input-text' name='scp_username' id='stic-username' autocomplete='username' required>
                        </span>
                    </li>
                    <li class='input_login'>
                        <label for='stic-password'>" . __('Contraseña', 'sticpa') . "</label>
                        <span class='stic-field'>
                            <span class='stic-field-icon'>" . sticpa_icon('lock') . "</span>
                            <input type='password' class='input-text' name='scp_password' id='stic-password' autocomplete='current-password' required>
                            <button type='button' class='stic-pass-toggle' data-pass-toggle='stic-password' aria-label='" . esc_attr__('Mostrar contraseña', 'sticpa') . "'>" . sticpa_icon('eye') . "</button>
                        </span>
                    </li>
                    <li class='actions_login'>
                        <span><input type='submit' name='scp_login_form_submit' id='stic-login-form-submit' value='" . esc_attr__('Iniciar sesión', 'sticpa') . "'></span>
                    </li>
                </ul>
            </form>
        </div>";

    $html .= "</div>"; // .stic-auth

    // Alta (común a ambas vistas). Va FUERA del área privada a propósito: aquí
    // no se da de alta nadie, y el enlace que había llevaba a una página que no
    // existe (ver sticpa_signup_url).
    $html .= "
        <p class='stic-auth-links'>"
        . esc_html__('¿Aún no tienes acceso?', 'sticpa') . " <a href='" . esc_url(sticpa_signup_url()) . "' target='_blank' rel='noopener'>"
        . esc_html__('Date de alta aquí', 'sticpa') . "</a>
        </p>";

    $html .= "</div>"; // .stic-auth-panel

    return $html;
}

/**
 * Pantalla "ya te hemos mandado el acceso", con el formulario del código de 6
 * cifras. Se llega aquí después de pedir acceso (`?sticpa_code=1`).
 *
 * El código va SIEMPRE abierto, grande y enfocado, en la app y en navegador
 * (02/10/2026). Antes, en navegador quedaba detrás de un <details> pequeño
 * («¿Prefieres introducir el código?») porque allí el enlace funciona bien;
 * pero mucha gente lee el correo en el móvil y entra en el ordenador, y el
 * código es lo único que sirve entre dos dispositivos. El enlace del correo
 * sigue funcionando igual: la pantalla solo lo recuerda debajo.
 */
function sticpa_access_code_form($html = "")
{
    $base_url = strtok($_SERVER['REQUEST_URI'], '?');
    // El destino sigue viajando (EV-8): el código también lleva a él.
    $return_url = sticpa_url_with_destination($base_url . '?stic_auth=1', sticpa_login_destination_args($_GET));

    // Solo sirve para pre-rellenar y para enseñar a dónde se mandó. Si no hay
    // nada (se pidió en otro dispositivo), se pide el correo a mano.
    $pending = isset($_SESSION['sticpa_otp_email']) ? (string) $_SESSION['sticpa_otp_email'] : '';
    $masked = $pending !== '' ? sticpa_otp_mask_email($pending) : '';
    // ¿Se ha llegado aquí escribiendo el DNI? Entonces la persona NO sabe cuál
    // es su correo: se le enseña tapado y no se pinta en ningún sitio entero.
    $viaDni = (isset($_SESSION['sticpa_otp_via']) && $_SESSION['sticpa_otp_via'] === 'dni');

    $error = isset($_REQUEST['otp_error']) ? sanitize_key($_REQUEST['otp_error']) : '';
    $errorMsg = '';
    if ($error === 'bad') {
        $errorMsg = __('Ese código no es correcto o ha caducado. Comprueba el último correo que te hemos enviado.', 'sticpa');
    } elseif ($error === 'locked') {
        $errorMsg = __('Has fallado demasiadas veces. Espera un rato antes de volver a probar con el código, o entra con el botón del correo, que sigue funcionando.', 'sticpa');
    } elseif ($error === 'throttled') {
        $errorMsg = __('Has pedido acceso varias veces seguidas. Espera unos minutos y revisa mientras tu bandeja de entrada (y la carpeta de spam).', 'sticpa');
    } elseif ($error === 'crm') {
        $errorMsg = __('El código era correcto, pero no hemos podido cargar tu ficha. Vuelve a pedir el acceso, por favor.', 'sticpa');
    }

    $html .= "
        <aside class='stic-auth-aside' aria-hidden='true'>
            <div class='stic-auth-aside-logo'>" . sticpa_icon('shield') . "</div>
            <p class='stic-auth-aside-claim'>" . esc_html__('Ya casi estás dentro', 'sticpa') . "</p>
        </aside>";

    $html .= "<div class='stic-auth-panel'>";

    $html .= "
        <div class='stic-auth-brand'>
            <div class='stic-auth-logo'>" . sticpa_icon('mail') . "</div>
            <div>
                <h3>" . esc_html__('Mira tu correo', 'sticpa') . "</h3>
                <p class='stic-auth-sub'>" . ($masked !== ''
                    ? sprintf(esc_html__('Te hemos enviado un código a %s', 'sticpa'), esc_html($masked))
                    : esc_html__('Escribe el código que te hemos enviado al correo.', 'sticpa')) . "</p>
            </div>
        </div>";

    if ($errorMsg !== '') {
        $html .= "<span class='error' role='alert'>" . esc_html($errorMsg) . "</span>";
    }

    /* ---------- Formulario del código ---------- */
    // ¿De quién es el código? Si se pidió en otro sitio (típico: correo en el
    // ordenador, app en el móvil), no lo sabemos y hay que preguntarlo. Ese
    // campo va ANTES que el código: el código se envía solo al llegar a la
    // sexta cifra (`bindCodeInput`), y con el correo debajo y vacío el envío
    // se paraba en «rellena este campo» y parecía que el código había fallado.
    $whose = '';
    if ($pending !== '' && !$viaDni) {
        $whose = "<input type='hidden' name='sticpa_otp_email' value='" . esc_attr($pending) . "'>";
    } elseif ($viaDni) {
        // POR DOCUMENTO NO SE PINTA LA DIRECCIÓN, ni siquiera oculta: quien
        // mirara el código fuente vería entera la que estamos enseñando
        // tapada, y entonces taparla no serviría de nada. El verificador la
        // saca de la sesión cuando no viene en el formulario
        // (`sticpa_handle_verify_code`).
    } else {
        $whose = "
            <label class='stic-code-label' for='stic-otp-email'>" . esc_html__('Tu correo', 'sticpa') . "</label>
            <span class='stic-field'>
                <span class='stic-field-icon'>" . sticpa_icon('mail') . "</span>
                <input type='email' class='input-text' id='stic-otp-email' name='sticpa_otp_email'
                       autocomplete='email' inputmode='email' placeholder='" . esc_attr__('nombre@correo.com', 'sticpa') . "' required autofocus>
            </span>";
    }
    $askEmail = ($pending === '' && !$viaDni);

    // maxlength 7 y no 6: al pegar «123 456» desde el correo cabe el espacio.
    // El servidor se queda solo con los dígitos.
    $codeForm = "
        <form action='" . site_url() . "/wp-admin/admin-post.php' method='post' class='stic-loading-form stic-code-form'
              data-loading-text='" . esc_attr__('Comprobando tu código…', 'sticpa') . "'
              data-loading-sub='" . esc_attr__('Un segundo y estás dentro.', 'sticpa') . "'>
            " . $whose . "
            <label class='stic-code-label' for='stic-otp-code'>" . esc_html__('Código de 6 cifras', 'sticpa') . "</label>
            <input type='text' id='stic-otp-code' name='sticpa_otp_code' class='stic-code-input" . ($error === 'bad' ? " is-wrong" : "") . "'
                   inputmode='numeric' autocomplete='one-time-code' maxlength='7'
                   placeholder='000 000' required" . ($askEmail ? "" : " autofocus") . ">";

    $codeForm .= "
            <input type='hidden' name='action' value='sticpa_verify_code'>
            <input type='hidden' name='scp_current_url' value='" . esc_attr($return_url) . "'>
            <button type='submit' class='stic-btn-magic'>
                <span class='stic-btn-magic-icon'>" . sticpa_icon('check') . "</span>
                <span>" . esc_html__('Entrar', 'sticpa') . "</span>
            </button>
        </form>";

    // Lo que hay en la pantalla, y nada más (03/10/2026, como cualquier
    // pantalla de «revisa tu correo»): el código, el botón, una línea que
    // recuerda el botón del correo, «Reenviar código · Usar otro correo» y la
    // ayuda plegada. Se fueron la frase de ayuda que repetía el
    // título, el «Caduca en N minutos» (lo dice el correo, y el error de código
    // caducado también) y la lista de consejos siempre abierta.
    $html .= "<div class='stic-code stic-code--hero'>"
        . $codeForm
        . "<p class='stic-code-or'>" . esc_html__('O entra con el botón del correo.', 'sticpa') . "</p>"
        . "</div>";

    /* ---------- Reenviar código · Usar otro correo ---------- */
    // Reenviar solo tiene sentido cuando escribió él el correo. Por la vía del
    // documento no se pinta: la dirección iría en un campo oculto y volveríamos
    // a enseñar entera la que estamos tapando.
    $otherEmail = "<a href='" . esc_url($return_url) . "'>" . esc_html__('Usar otro correo', 'sticpa') . "</a>";
    if ($pending !== '' && !$viaDni) {
        $html .= "
            <form action='" . site_url() . "/wp-admin/admin-post.php' method='post' class='stic-code-resend'>
                <input type='hidden' name='action' value='sticpa_send_access'>
                <input type='hidden' name='forgot-password-email-address' value='" . esc_attr($pending) . "'>
                <input type='hidden' name='scp_current_url' value='" . esc_attr($return_url) . "'>
                <button type='submit'>" . esc_html__('Reenviar código', 'sticpa') . "</button>
                <span aria-hidden='true'>·</span>
                " . $otherEmail . "
            </form>";
    } else {
        $html .= "<p class='stic-code-resend'>" . $otherEmail . "</p>";
    }

    // La ayuda vive en inc/stic-otp.php, con el resto del acceso: así se puede
    // pintar en el arnés de render sin arrastrar medio WordPress.
    $html .= sticpa_access_rescue_html($masked, $return_url);

    $html .= "</div>"; // .stic-auth-panel

    return $html;
}

    

function sugar_crm_portal_check_user_and_login($html = "")
{
    if (isset($_REQUEST['scp_login_form_submit']) == true) {
        $scp_module = getDestinationModule();
        $scp_username = $_REQUEST['scp_username'];
        $scp_password = $_REQUEST['scp_password'];


        $objSCP = SugarRestApiCall::getObjSCP();

        $isLogin = $objSCP->PortalLogin($scp_username, $scp_password, $scp_module);
        if ((isset($isLogin->entry_list[0]) && $isLogin->entry_list[0] != null) && ($scp_username != null) && ($scp_password != null)) {
            // Plan 007 — session fixation. Mismo motivo y mismo momento que en
            // `sticpa_establish_session` (inc/stic-magic-login.php), que cubre
            // las otras dos vías de entrada: rotar el id nada más validar y
            // antes de escribir las claves `scp_*`.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            $_SESSION['scp_module'] = $scp_module;
            $_SESSION['scp_user_id'] = $isLogin->entry_list[0]->id;
            $_SESSION['scp_user_contact_name'] = $isLogin->entry_list[0]->name_value_list->name->value;
            $_SESSION['scp_account_id'] = isset($isLogin->entry_list[0]->name_value_list->account_id) ? $isLogin->entry_list[0]->name_value_list->account_id->value : null;  
            $_SESSION['scp_user_account_name'] = $isLogin->entry_list[0]->name_value_list->stic_pa_username_c->value;
            $_SESSION['scp_user_assigned_user_id'] = $isLogin->entry_list[0]->name_value_list->assigned_user_id->value;
            $relationshipTypes = array();
            if (defined('RELATIONSHIP_TUTOR_TYPES')) {
                $relationshipTypes = RELATIONSHIP_TUTOR_TYPES;
                $_SESSION['scp_user_adult'] = check_user_adult($_SESSION['scp_user_id'], $relationshipTypes);
            } else {
                $_SESSION['scp_user_adult'] = true;
            }
            if (function_exists('sticpa_store_comunica_role')) {
                sticpa_store_comunica_role($isLogin->entry_list[0], $scp_module);
            }
            $html .= sugar_crm_portal_index();
        } else {
            // Login fallido: reabrimos directamente en la vista de usuario/contraseña.
            $html .= "<div class='stic-auth-shell'" . sticpa_theme_attr() . "><div class='stic-login-form stic-form'>";
            $html .= sugar_crm_portal_login_form("", 'password');
            $html .= "<span class='error' role='alert'>" . __('Username and/or password are not correct.', 'sticpa') . "</span>";
            $html .= "</div>" . sticpa_appearance_switch_html() . "</div>";

        }

    } elseif (isset($_REQUEST['sticpa_quien']) && sticpa_choice_pending()) {
        // Su correo está en varias fichas (una familia): ¿con cuál entra?
        $base_url = strtok($_SERVER['REQUEST_URI'], '?');
        $return_url = sticpa_url_with_destination($base_url . '?stic_auth=1', sticpa_login_destination_args($_GET));
        $html .= "<div class='stic-auth-shell'" . sticpa_theme_attr() . "><div class='stic-login-form stic-form'>";
        $html .= sticpa_access_choose_html($return_url);
        $html .= "</div>" . sticpa_appearance_switch_html() . "</div>";
    } elseif (isset($_REQUEST['sticpa_correo']) && sticpa_mailpick_pending()) {
        // DNI de alguien sin correo propio y varios correos en su familia: ¿a cuál?
        $base_url = strtok($_SERVER['REQUEST_URI'], '?');
        $return_url = sticpa_url_with_destination($base_url . '?stic_auth=1', sticpa_login_destination_args($_GET));
        $html .= "<div class='stic-auth-shell'" . sticpa_theme_attr() . "><div class='stic-login-form stic-form'>";
        $html .= sticpa_access_mailpick_html($return_url);
        $html .= "</div>" . sticpa_appearance_switch_html() . "</div>";
    } elseif (isset($_REQUEST['sticpa_code'])) {
        // Acaba de pedir acceso: pantalla "mira tu correo" + código de 6 cifras.
        $html .= "<div class='stic-auth-shell'" . sticpa_theme_attr() . "><div class='stic-login-form stic-form'>";
        $html .= sticpa_access_code_form();
        $html .= "</div>" . sticpa_appearance_switch_html() . "</div>";
    } else {
        // Vista inicial: por defecto enlace mágico; 'password' si se pide con ?mode=password.
        $mode = (isset($_REQUEST['mode']) && $_REQUEST['mode'] === 'password') ? 'password' : 'magic';
        $html .= "<div class='stic-auth-shell'" . sticpa_theme_attr() . "><div class='stic-login-form stic-form'>";
        $html .= sugar_crm_portal_login_form("", $mode);
        $html .= "</div>" . sticpa_appearance_switch_html() . "</div>";
    }
    return $html;
}

/**
 * OJO CON EL NOMBRE: esto NO comprueba si alguien es mayor de edad. Pregunta al
 * CRM si tiene personas A SU CARGO (relaciones de padre/madre/tutor/cuidador) y
 * devuelve `true` cuando NO tiene a ninguna. O sea que un padre de 45 años sale
 * `false`. Se conserva el nombre porque su valor vive en cookies de sesión de un
 * año; para leerlo con sentido está `sticpa_es_familiar()` (inc/stic-family.php).
 */
function check_user_adult($userId, $relationshipTypes = array()) {
    $objSCP = SugarRestApiCall::getObjSCP();
    if (empty($relationshipTypes)) {
        return false;
    }
    $query = "((stic_personal_environment.start_date <= DATE(NOW()) AND (stic_personal_environment.end_date >= DATE(NOW()) OR stic_personal_environment.end_date IS NULL)) AND stic_personal_environment.relationship_type in (";

    foreach($relationshipTypes as $key => $type) {
        if ($key) {
            $query .= ',';
        }
        $query.= "'".$type ."'";
    }
    $query .= "))";
    $params = array(
        'module_name' => 'Contacts',
        "module_id" => $userId,
        "link_field_name" => 'stic_personal_environment_contacts_1',
        "related_module_query" => $query,
        "related_fields" => array('id'), 
        "related_module_link_name_to_fields_array" => array(),
        "deleted" => 0, //show or not deleted elements (usually 0)
        "order_by" => "",
        "offset" => "",
        "limit" => 0,
    );
    
    $getRelatedElements = $objSCP->getRelatedElementsForLoggedUser($params);
    if (empty($getRelatedElements)) {
        return true;
    }
    return false;
}

/**
 * Sanea el parámetro ?internalpage y devuelve la ruta del archivo de pages/ a
 * incluir, o '' si no es válido. IMPRESCINDIBLE: internalpage viene del
 * navegador y sin esta comprobación permitiría incluir archivos arbitrarios
 * del servidor (path traversal, p. ej. ../../wp-config).
 */
function sticpa_resolve_page_file($page)
{
    $page = (string) $page;
    // Solo minúsculas, números y guion bajo: es el formato de todos los archivos de pages/.
    if ($page === '' || !preg_match('/^[a-z0-9_]+$/', $page)) {
        return '';
    }
    $file = plugin_dir_path(__FILE__) . 'pages/' . $page . '.php';
    return file_exists($file) ? $file : '';
}

function sugar_crm_portal_index($html = "")
{
    // index
    $current_url = explode('?', $_SERVER['REQUEST_URI'], 2);
    $current_url = $current_url[0];

    $objSCP = SugarRestApiCall::getObjSCP();

    // LA SESIÓN DE FAMILIA SE MONTA SIEMPRE, pida la URL la página que pida.
    // Antes esto solo pasaba dentro de sticpa_landing_page(), que únicamente
    // corre cuando NO hay `?internalpage`: con un enlace profundo —la app
    // abriendo una sección, un marcador, una pestaña restaurada— la persona
    // entraba sin `scp_tutor_user_id`, sin participantes y, si era familiar,
    // con el menú recortado y el selector vacío.
    if (function_exists('sticpa_bootstrap_family')) {
        sticpa_bootstrap_family($objSCP);
    }

    // Y el aterrizaje se decide ANTES de pintar el menú: el menú lee de la
    // sesión lo que deja puesto el arranque de arriba.
    if (!isset($_REQUEST['internalpage'])) {
        // A DÓNDE SE ATERRIZA. Antes se decidía aquí con `scp_user_adult` (que
        // no significa "es mayor de edad", ver inc/stic-family.php) y solo tenía
        // dos salidas: la home, o la pantalla de elegir participante — también
        // cuando había UN solo participante, o sea un toque para elegir entre
        // una cosa. Y a un familiar que solo es familiar le dejaba en un área
        // privada suya donde no hay nada suyo que ver.
        //
        // La regla vive ahora en sticpa_landing_page(), en un sitio, escrita.
        $currentPage = function_exists('sticpa_landing_page')
            ? sticpa_landing_page($objSCP)
            : 'single_stic_home';
    } else {
        $currentPage = $_REQUEST['internalpage'];
        // ENLACE PROFUNDO DE UNA FAMILIA CON VARIOS HIJOS (FAM-a1): mientras no
        // haya elegido a quién ve, la página pedida se cambia por la de elegir.
        // La URL sigue siendo la del destino, y la pantalla de selección lo
        // recoge de `$_GET` para llevar a él tras elegir. Se pinta en el sitio
        // (nada de redirigir), así que no hay bucle.
        if (function_exists('sticpa_family_must_choose_first')
            && sticpa_family_must_choose_first((string) $currentPage)) {
            $currentPage = 'single_stic_profile_selection';
        }
    }

    $html .= menu();

    $pageFile = sticpa_resolve_page_file($currentPage);
    // Las páginas del equipo de monitores comprueban el papel AQUÍ, en el
    // servidor, y no solo en el menú (inc/stic-equipo.php).
    if ($pageFile !== '' && function_exists('sticpa_equipo_puede_abrir') && !sticpa_equipo_puede_abrir($currentPage)) {
        $html .= sticpa_equipo_puerta_cerrada_html();
        $pageFile = '';
    }
    if ($pageFile !== '') {
        ob_start();
        include $pageFile;
        $returned = ob_get_contents();
        $html .= $returned;
        ob_end_clean();

    }
    // El control de apariencia va al final del contenido, dentro del contenedor
    // del área (así hereda los tokens del tema) y fuera de .stic-tab-content.
    $html .= "</div>" . sticpa_appearance_switch_html() . "
    </div>";


    return $html;
}

add_shortcode('sinergiacrm-private-area', 'sinergiacrm_private_area_shortcode'); // add shortcode [sinergiacrm-private-area]

/**
 * El área privada está detrás de login: no debe indexarse en buscadores.
 * Marca noindex/nofollow en cualquier página que contenga el shortcode.
 */
add_filter('wp_robots', 'sticpa_private_area_robots');
function sticpa_private_area_robots($robots)
{
    if (is_singular()) {
        $post = get_post();
        if ($post && has_shortcode($post->post_content, 'sinergiacrm-private-area')) {
            $robots['noindex'] = true;
            $robots['nofollow'] = true;
            unset($robots['max-image-preview']);
        }
    }
    return $robots;
}
function sinergiacrm_private_area_shortcode()
{
    // Load js only when shortcode is present
    dcms_insertar_js();

    if (isset($_SESSION['scp_user_id']) == true) {
        $content .= sugar_crm_portal_index();
    } else {
        // Ya no hay pantalla de "he olvidado mi contraseña": se entra con el
        // código o el enlace del correo (pestaña "Por correo" del login) y,
        // una vez dentro, quien quiera contraseña se la pone en su perfil.
        // Un ?internalpage=stic_forgot_password antiguo cae aquí, en el login.
        //
        // TAMPOCO HAY ALTA AQUÍ, y antes lo parecía: `?internalpage=single_stic_signup`
        // tenía su rama, su función y su handler, pero fuera de sesión la página
        // no se pintaba —el enlace del login llevaba a un `<div>` vacío—. (El
        // archivo sí existía y con sesión pintaba un alta que no guardaba nada:
        // archivado en pages/archivo/ el 25/09/2026.) Las altas se hacen en la web pública, con el
        // formulario que toque en cada caso (ver sticpa_signup_url()).
        $content .= sugar_crm_portal_check_user_and_login();
    }
    return $content;
}

// El modo app (?app=1) y el tema claro/oscuro del área viven juntos en
// inc/stic-theme.php (se incluye arriba): sticpa_is_app_mode(),
// sticpa_theme_pref(), sticpa_theme_attr() y sticpa_appearance_switch_html().

/**
 * Duración de la sesión (cookie + recolección en servidor).
 *
 * Por defecto 1 año. Es una ventana DESLIZANTE: se renueva en cada visita
 * (ver más abajo), así que mientras el usuario entre al menos una vez al año
 * su sesión no caduca nunca. Ideal para el área embebida en la app (Expo) y
 * también para quien entra por web de forma esporádica.
 *
 * Se puede ajustar sin tocar código con el filtro `sticpa_session_ttl`.
 */
function sticpa_session_ttl()
{
    return (int) apply_filters('sticpa_session_ttl', YEAR_IN_SECONDS);
}

add_action('init', 'sugar_crm_portal_start_session', 1); // start session
function sugar_crm_portal_start_session()
{
    if (session_id()) {
        return; // sesión ya iniciada en esta petición
    }

    $ttl = sticpa_session_ttl();

    // La sesión debe sobrevivir en servidor al menos tanto como la cookie; si no,
    // el recolector de basura de PHP borraría los datos aunque la cookie siga viva.
    // (Nota: algunos hostings gestionan la limpieza de sesiones por su cuenta y
    //  pueden ignorar este ajuste; si ocurre, habría que usar un save_path propio.)
    if ((int) ini_get('session.gc_maxlifetime') < $ttl) {
        @ini_set('session.gc_maxlifetime', (string) $ttl);
    }

    // Modo estricto: PHP rechaza un id de sesión que no haya creado él. Sin
    // esto, un id inventado que llegara en la cookie se aceptaba tal cual y
    // abría la puerta a fijar la sesión de otro (TODO.md, SEC-06). Solo cookie:
    // nunca un id en la URL.
    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.use_only_cookies', '1');

    // Cookie de sesión de larga duración (en vez de "hasta cerrar el navegador").
    $secure = is_ssl();
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params(array(
            'lifetime' => $ttl,
            'path'     => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
            'domain'   => defined('COOKIE_DOMAIN') ? COOKIE_DOMAIN : '',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax', // permite volver al área desde enlaces externos
        ));
    } else {
        session_set_cookie_params($ttl, '/', '', $secure, true);
    }

    session_start();

    // Ventana DESLIZANTE: PHP no reenvía la cookie de sesión si el navegador ya
    // trae una válida, así que la caducidad no se movería. La reenviamos nosotros
    // para que el año cuente desde la última vez que entró.
    //
    // Pero NO en cada petición: eso añadía un Set-Cookie a todas las respuestas
    // del sitio (también a las que no son del área) para mover una caducidad de
    // un año. Con reenviarla una vez al día la ventana sigue siendo deslizante a
    // todos los efectos y las respuestas quedan más limpias.
    $lastRefresh = isset($_SESSION['sticpa_cookie_refreshed']) ? (int) $_SESSION['sticpa_cookie_refreshed'] : 0;
    $needsRefresh = (time() - $lastRefresh) > DAY_IN_SECONDS;
    if ($needsRefresh && !headers_sent()) {
        $_SESSION['sticpa_cookie_refreshed'] = time();
        $params  = session_get_cookie_params();
        $expires = time() + $ttl;
        $path    = !empty($params['path']) ? $params['path'] : '/';
        if (PHP_VERSION_ID >= 70300) {
            setcookie(session_name(), session_id(), array(
                'expires'  => $expires,
                'path'     => $path,
                'domain'   => $params['domain'],
                'secure'   => $secure,
                'httponly' => true,
                'samesite' => !empty($params['samesite']) ? $params['samesite'] : 'Lax',
            ));
        } else {
            setcookie(session_name(), session_id(), $expires, $path, $params['domain'], $secure, true);
        }
    }
}

if (isset($_REQUEST['logout'])) // logout
{
    add_action('init', 'sugar_crm_portal_louout', 1);
    function sugar_crm_portal_louout()
    {
        // TODO lo que identifica o describe a quien había entrado: la lista única de
        // sticpa_identity_session_keys() (inc/stic-magic-login.php).
        sticpa_clear_identity_session();


        $redirect_url = explode('?', $_SERVER['REQUEST_URI'], 2);
        $redirect_url = $redirect_url[0];
        wp_redirect($redirect_url);
        exit;
    }
}

/**
 * ¿Estamos en una página que lleva el shortcode del área privada?
 * (Los estilos, scripts y el preload de la tipografía solo se encolan ahí, para
 * no ensuciar el resto de la web.)
 */
function sticpa_page_has_area_shortcode()
{
    global $post;
    return is_a($post, 'WP_Post') && has_shortcode($post->post_content, 'sinergiacrm-private-area');
}

/**
 * Igual que la anterior, pero válida ANTES de que empiece el loop (en
 * `template_redirect` todavía no hay $post). Se usa para tocar cabeceras, que
 * hay que enviar antes de cualquier salida.
 */
function sticpa_queried_page_has_area_shortcode()
{
    if (is_admin()) {
        return false;
    }
    $queried = get_queried_object();
    return ($queried instanceof WP_Post) && has_shortcode($queried->post_content, 'sinergiacrm-private-area');
}

/**
 * Cabeceras de caché del área privada.
 *
 * PROBLEMA: con una sesión de PHP abierta, el limitador de caché por defecto
 * (`nocache`) manda `Cache-Control: no-store, no-cache, must-revalidate` +
 * `Pragma: no-cache` + un `Expires` en 1981. Y `no-store` prohíbe al navegador
 * GUARDAR la respuesta, lo que deja INERTE cualquier precarga: las Speculation
 * Rules de más abajo no servirían de nada (verificado contra el sitio real).
 *
 * QUÉ SE CAMBIA: se sustituye `no-store` por `no-cache` + `must-revalidate`.
 * La diferencia importa y conviene tenerla clara:
 *   · `private`         → NINGUNA caché compartida (CDN, proxy del hosting)
 *                         puede guardar esto. Sigue siendo tan estricto como antes.
 *   · `no-cache`        → el navegador puede guardarla, pero NO puede reutilizarla
 *                         sin volver a preguntar al servidor. Así, tras cerrar
 *                         sesión, darle a "atrás" revalida y acaba en el login:
 *                         no se sirve contenido privado de una sesión cerrada.
 *   · lo que se pierde  → la respuesta puede quedar en la caché de disco del
 *                         navegador. En un dispositivo compartido, alguien con
 *                         acceso al perfil del navegador podría recuperarla.
 *                         Es el precio de la precarga, aceptado a conciencia.
 *
 * Solo se aplica a las páginas del área: el resto de la web conserva las
 * cabeceras que le ponga WordPress.
 */
add_action('template_redirect', 'sticpa_area_cache_headers');
function sticpa_area_cache_headers()
{
    if (headers_sent() || !sticpa_queried_page_has_area_shortcode()) {
        return;
    }
    // Reemplaza la cabecera homónima que ya hubiera puesto el limitador de sesión.
    header('Cache-Control: private, no-cache, must-revalidate, max-age=0');
    // Estas dos las pone el limitador `nocache` y contradicen lo anterior
    // (un Expires en el pasado y un Pragma que algunos intermediarios leen
    // como no-store).
    header_remove('Pragma');
    header_remove('Expires');
}

/**
 * PRECARGA de las secciones del menú (Speculation Rules).
 *
 * El área son recargas completas de página y el cuello de botella es el CRM, así
 * que la única forma de que un tap se sienta instantáneo es haber empezado a
 * pedir la página ANTES de soltar el dedo. Esto lo hace el navegador solo.
 *
 * `eagerness` por defecto: **conservative** = se dispara al APOYAR el dedo o el
 * botón (pointerdown), no antes. Elegido a propósito: cada precarga es un render
 * completo con sus llamadas al CRM, y con `moderate` (que además precarga al
 * pasar el ratón por encima 200 ms) una barra de menú HORIZONTAL como esta se
 * precargaría media al mover el cursón por encima. En móvil —el canal principal—
 * apenas hay diferencia entre ambos, porque no hay hover. Si algún día se ve que
 * el CRM va sobrado, subirlo a 'moderate' es una palabra:
 *     add_filter('sticpa_prefetch_eagerness', fn() => 'moderate');
 *
 * SEGURIDAD: solo se precargan GET idempotentes. Se exige `internalpage=` y se
 * excluye a mano todo lo que tenga efectos (salir, descargar, borrar, recargar
 * definiciones de campo). Nunca añadas aquí un enlace que cambie algo: una
 * precarga es una petición REAL al servidor.
 *
 * NO ES REDUNDANTE con las reglas que WordPress emite por su cuenta: las de core
 * excluyen `/*\?(.+)`, es decir, TODA url con query string. Y la navegación del
 * área es entera `?internalpage=…`, así que el área quedaba fuera de la precarga
 * de core. Comprobado en el HTML servido. Que conste para que nadie borre esto
 * pensando que sobra: los dos bloques de reglas conviven y el navegador los suma.
 */
add_action('wp_footer', 'sticpa_speculation_rules');
function sticpa_speculation_rules()
{
    if (!sticpa_page_has_area_shortcode() || empty($_SESSION['scp_user_id'])) {
        return; // sin sesión no hay menú que precargar
    }
    $eagerness = (string) apply_filters('sticpa_prefetch_eagerness', 'conservative');
    if (!in_array($eagerness, array('conservative', 'moderate', 'eager'), true)) {
        $eagerness = 'conservative';
    }
    $rules = array(
        'prefetch' => array(
            array(
                'where' => array(
                    'and' => array(
                        array('selector_matches' => "a[href*='internalpage=']"),
                        array('not' => array('selector_matches' =>
                            "a[href*='logout'], a[href*='download'], a[href*='action=delete'], a[href*='refresh_fields']")),
                    ),
                ),
                'eagerness' => $eagerness,
            ),
        ),
    );
    echo "<script type=\"speculationrules\">" . wp_json_encode($rules) . "</script>\n";
}

/**
 * Preload de la tipografía del cuerpo. Inter está AUTOALOJADA en fonts/ (ver los
 * @font-face al principio de css/stic-base.css): ya no hay preconnect a Google
 * porque ya no se sale del dominio. El preload sirve para que el .woff2 no espere
 * a que el navegador descubra la regla dentro de un CSS de 130 KB.
 */
add_action('wp_head', 'sticpa_preload_font', 2);
function sticpa_preload_font()
{
    if (!sticpa_page_has_area_shortcode()) {
        return;
    }
    printf(
        "<link rel='preload' href='%s' as='font' type='font/woff2' crossorigin>\n",
        esc_url(plugins_url('fonts/inter-latin-var.woff2', __FILE__))
    );
}

add_action('wp_enqueue_scripts', 'sugar_crm_portal_style_and_script'); // add custom style and script
function sugar_crm_portal_style_and_script()
{
    global $post;

    // only loads css if the shortcode is present, not polluting the rest of the site
    if (is_a($post, 'WP_Post') && has_shortcode($post->post_content, 'sinergiacrm-private-area')) {
        // Versión = fecha de modificación del archivo: cada deploy rompe la caché
        // del navegador automáticamente (antes '3.8' fijo dejaba CSS antiguo cacheado).
        $ver = function ($rel) {
            $path = plugin_dir_path(__FILE__) . $rel;
            return file_exists($path) ? filemtime($path) : null;
        };
        // CSS de librerías CONDICIONAL por página (plan 010): en este hook
        // $_REQUEST['internalpage'] ya está disponible, y las páginas que usan
        // cada lib solo se alcanzan pidiéndolas explícitamente por URL (sin
        // internalpage se sirve home/login/selección, que no usan ninguna).
        // Se mantienen aquí (y no en dcms_insertar_js) para conservar el orden
        // de cascada: SIEMPRE antes de custom-style.css, que las tematiza.
        $page = function_exists('sticpa_current_internal_page') ? sticpa_current_internal_page() : '';

        // La tipografía (Inter) va AUTOALOJADA: sus @font-face están al principio
        // de css/stic-base.css y los .woff2 en fonts/. Antes se pedía a
        // fonts.googleapis.com, que además encadenaba un segundo origen para los
        // archivos: dos saltos DNS+TLS delante del primer pintado.
        // Capa BASE consolidada (UI-15: ex stic-style + stic-modern-style, en ese orden).
        wp_enqueue_style('stic-base', plugins_url('css/stic-base.css', __FILE__), array(), $ver('css/stic-base.css'));
        $isPasarListaPage = function_exists('sticpa_es_pantalla_pl') && sticpa_es_pantalla_pl($page);
        if (strpos($page, 'single_') === 0 && $page !== 'single_stic_activities_calendar' && !$isPasarListaPage) {
            wp_enqueue_style('stic-multiselect', plugins_url('css/selectize.css', __FILE__), array('stic-base'), $ver('css/selectize.css'));
        }
        if ($page === 'single_stic_activities_calendar') {
            wp_enqueue_style('fullcalendar', plugins_url('js/fullcalendar/lib/main.min.css', __FILE__), array(), $ver('js/fullcalendar/lib/main.min.css'));
        }
        // CSS de DataTables vendorizado (plan 010): registrado, no cargado. Lo
        // pide makeList() si se vuelve a usar (plan 031).
        wp_register_style('stic-datatables', plugins_url('css/vendor/jquery.dataTables.min.css', __FILE__), array('stic-base'), $ver('css/vendor/jquery.dataTables.min.css'));
        // custom-style.css is loaded LAST on purpose so it can override/enhance everything above
        wp_enqueue_style('custom-style', plugins_url('css/custom-style.css', __FILE__), array('stic-base'), $ver('css/custom-style.css'));
        // Pasar Lista va DESPUÉS de custom-style porque usa sus tokens (§1) y
        // añade el único color que no estaba: el verde azulado de "parcial".
        if ($isPasarListaPage) {
            wp_enqueue_style('stic-pasar-lista', plugins_url('css/pasar-lista.css', __FILE__), array('custom-style'), $ver('css/pasar-lista.css'));
        }

        // Modo app (?app=1): esconder el header/footer del tema en la WebView.
        if (function_exists('sticpa_is_app_mode') && sticpa_is_app_mode()) {
            wp_add_inline_style('custom-style', sticpa_app_mode_css());
        }
    }

}

register_activation_hook(__FILE__, 'scp_folder');
function scp_folder()
{
    $upload_dir = wp_upload_dir();
    $upload_scp_uploads = $upload_dir['basedir'] . "/stic-uploads";
    if (!is_dir($upload_scp_uploads)) {
        wp_mkdir_p($upload_scp_uploads);
    }
}

function scp_deleteDirectory($dir)
{
    if (!file_exists($dir)) {
        return true;
    }

    if (!is_dir($dir)) {
        return unlink($dir);
    }

    foreach (scandir($dir) as $item) {
        if ($item == '.' || $item == '..') {
            continue;
        }

        if (!scp_deleteDirectory($dir . DIRECTORY_SEPARATOR . $item)) {
            return false;
        }

    }

    return rmdir($dir);
}

register_uninstall_hook(__FILE__, 'sugar_crm_portal_uninstall'); // uninstall plug-in
function sugar_crm_portal_uninstall()
{
    delete_option('sticpa_scp_name');
    delete_option('sticpa_scp_host_url');
    delete_option('sticpa_scp_rest_url');
    delete_option('sticpa_scp_username');
    delete_option('sticpa_scp_password');
    delete_option('sticpa_scp_module');
    delete_option('sticpa_scp_area_url');
    delete_option('sticpa_magic_secret');

    $upload_dir = wp_upload_dir();
    $upload_scp_uploads = $upload_dir['basedir'] . "/stic-uploads";

    if (is_dir($upload_scp_uploads)) {
        scp_deleteDirectory($upload_scp_uploads);
    }
}
