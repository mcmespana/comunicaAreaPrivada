<?php

/**
 * This action is used for managing tutor-user functionality (Parents-Children)
 * 
 * When the connected contact has a Personal Environment relationship where he/she is tutor/father/mother of some other
 * contact, it will be displayed as a selectable participant. The connected contact could have more than selectable participant.
 */

add_action('admin_post_single_stic_profile_selection', 'prefix_admin_single_stic_profile_selection'); 
add_action('admin_post_nopriv_single_stic_profile_selection', 'prefix_admin_single_stic_profile_selection'); 
function prefix_admin_single_stic_profile_selection()
{
    // Cambio de participante SOLO con sesión abierta (las URLs de cambio llegan
    // por GET desde el selector rápido: sin sesión no hay nada que cambiar).
    sticpa_require_session();

    if (is_array($_REQUEST) && isset($_REQUEST['profile_selected_id'])) {
        // EL ID SE VALIDA Y EL NOMBRE SALE DEL SERVIDOR (plan 004). Antes se
        // copiaban los dos del enlace, así que cualquiera con sesión cambiaba
        // `profile_selected_id` por el id de otra persona y pasaba a SER esa
        // persona en todas las pantallas. Solo vale uno mismo o alguien de su
        // lista de participantes.
        $objSCP = SugarRestApiCall::getObjSCP();
        $perfil = sticpa_allowed_profile(sanitize_text_field($_REQUEST['profile_selected_id']), $objSCP);
        if ($perfil === null) {
            wp_safe_redirect(sticpa_return_path() . '?internalpage=single_stic_profile_selection');
            exit;
        }
        $requestUserId = $perfil['id'];

        // El FAMILIAR (quien inició sesión) queda fijado la primera vez y ya no
        // cambia. Es quien está en sesión AHORA, no quien diga el enlace: el
        // enlace también traía `scp_user_id`, y fiarse de él era otra puerta.
        if (!isset($_SESSION['scp_tutor_user_id'])) {
            $_SESSION['scp_tutor_user_id'] = $_SESSION['scp_user_id'];
        }
        if (!isset($_SESSION['scp_tutor_user_contact_name'])) {
            $_SESSION['scp_tutor_user_contact_name'] = $_SESSION['scp_user_contact_name'] ?? '';
        }
        $requestUserName = $perfil['name'] !== '' ? $perfil['name'] : ($requestUserId === $_SESSION['scp_tutor_user_id'] ? $_SESSION['scp_tutor_user_contact_name'] : '');

        // scp_user_* pasa a ser el PARTICIPANTE activo: es lo que leen todas las
        // páginas. Si el familiar se elige a sí mismo, scp_tutor_is_user = true.
        $_SESSION['scp_tutor_is_user'] = ($_SESSION['scp_tutor_user_id'] == $requestUserId);
        $_SESSION['scp_user_id'] = $requestUserId;
        $_SESSION['scp_user_contact_name'] = $requestUserName;

        // Y EL ROL SE INVALIDA. El rol cacheado en sesión es el del PERFIL
        // ACTIVO, y el perfil activo acaba de cambiar: sin esto, una madre que
        // además es monitora abría la ficha de su hija y la hija salía con el
        // menú de monitora —«Pasar lista», «Mis grupos»— porque el rol seguía
        // siendo el de la madre. Se borra la marca de resolución para que
        // sticpa_get_comunica_role() vuelva a preguntar por quien toca.
        //
        // Lo de la madre NO se pierde: sticpa_recordar_si_familiar_es_miembro()
        // lo guardó aparte en `scp_tutor_es_miembro` al entrar
        // (ver inc/stic-family.php).
        unset($_SESSION['scp_role'], $_SESSION['scp_role_resolved'], $_SESSION['scp_relationship_raw']);
        // La caché del calendario es POR PARTICIPANTE y su clave ya lo tiene en
        // cuenta, así que no hace falta tirarla: la del nuevo participante se
        // calentará sola.
    }

    // Sin sesión de familiar montada → de vuelta a la selección; si no, a la
    // home (salvo las dos excepciones de abajo). Antes se saltaba a `default_page` (= 'list_stic_events'), así que
    // cambiar de participante te dejaba en Eventos, con el contexto perdido:
    // acabas de decir "quiero ver a X" y lo primero que quieres es el panel de X,
    // no una sección cualquiera. El parámetro `default_page` ya no se usa (se
    // acepta en la URL por compatibilidad con enlaces antiguos, pero se ignora).
    //
    // LA EXCEPCIÓN (FAM-a1): si la selección se pintó en lugar de la página de
    // un enlace profundo, la tarjeta trae ese destino en `dest` y se vuelve a
    // él. Pasa por la misma lista blanca que el login —una página de `pages/`
    // y `action`/`id`/`from` con su forma—, nada de URLs, y solo con una
    // elección válida. La página de destino hace sus comprobaciones de siempre.
    //
    // Y LA OTRA (FAM-a8, plan 043): el selector de la barra manda en `volver`
    // la página en la que se estaba, y se vuelve a ella si no es de nadie —la
    // lista de eventos, la ficha de un evento, el calendario— para apuntar al
    // otro hermano sin pasar por la portada. La lista blanca, más corta que la
    // de `dest`, está en sticpa_family_switch_destination(); se mira DESPUÉS
    // de cambiar, con quien se está viendo ahora. Lo demás, a la portada.
    $destino = array();
    if (isset($perfil) && $perfil !== null && isset($_REQUEST['dest']) && is_string($_REQUEST['dest'])) {
        $destino = sticpa_family_deep_link_destination(wp_unslash($_REQUEST['dest']));
    }
    if (empty($destino) && isset($perfil) && $perfil !== null && isset($_REQUEST['volver']) && is_string($_REQUEST['volver'])) {
        $destino = sticpa_family_switch_destination(wp_unslash($_REQUEST['volver']));
    }
    if (!isset($_SESSION['scp_tutor_user_id'])) {
        $redirectUrl = sticpa_return_path() . "?internalpage=single_stic_profile_selection";
    } elseif (!empty($destino)) {
        $redirectUrl = sticpa_url_with_destination(sticpa_return_path(), $destino);
    } else {
        $redirectUrl = sticpa_return_path() . "?internalpage=single_stic_home";
    }
    wp_safe_redirect($redirectUrl);
    exit;
}

/**
 * This action is used for managing user profile modifications.
 * 
 * It includes uploading pictures to the user Contact record.
 */
add_action('admin_post_single_stic_profile', 'prefix_admin_single_stic_profile'); 
add_action('admin_post_nopriv_single_stic_profile', 'prefix_admin_single_stic_profile'); 
function prefix_admin_single_stic_profile() 

{
    sticpa_require_session();

    $moduleName = getDestinationModule();

    $objSCP = SugarRestApiCall::getObjSCP();

    // Solo los campos que enseñaba el formulario, y SIEMPRE sobre la ficha de
    // quien está en sesión. Antes se volcaba todo el request y el `id` lo
    // decidía el navegador: se podía reescribir la ficha de cualquiera.
    $moduleData = sticpa_request_to_module_data('single_stic_profile');
    $id = $_SESSION['scp_user_id'];
    if ($moduleData === null) {
        wp_safe_redirect(sticpa_return_url() . '&action=detail&msg=error');
        exit;
    }
    $moduleData['id'] = $id;

    $isUpdate = $objSCP->set_entry($moduleName, $moduleData);
    // If there is a picture attached, we upload it first
    if ($isUpdate && isset($_FILES['photo']) && !empty($_FILES['photo']['name'])) {
        $redirect_url = upload_file_to_record('photo', 'Contacts', $id);
    } else if ($isUpdate) {
        $redirect_url = sticpa_return_url() . '&action=detail&msg=true';
    } else {
        $redirect_url = sticpa_return_url() . '&action=detail&msg=error';
    }
    wp_safe_redirect($redirect_url);
    exit;
}

/**
 * This action is used for managing tutor's user profile modifications.
 */
add_action('admin_post_single_stic_tutor_profile', 'prefix_admin_single_stic_tutor_profile'); 
add_action('admin_post_nopriv_single_stic_tutor_profile', 'prefix_admin_single_stic_tutor_profile'); 
function prefix_admin_single_stic_tutor_profile()
{
    $moduleName = getDestinationModule();

    $objSCP = SugarRestApiCall::getObjSCP();

    // El familiar solo puede editar SU ficha: id desde la sesión, nunca del request.
    sticpa_require_session();
    $tutorId = $_SESSION['scp_tutor_user_id'] ?? $_SESSION['scp_user_id'];

    // Solo los campos que enseñaba el formulario (ver sticpa_request_to_module_data).
    $moduleData = sticpa_request_to_module_data('single_stic_tutor_profile');
    if ($moduleData === null) {
        wp_safe_redirect(sticpa_return_url() . '&msg=error');
        exit;
    }
    if (function_exists('sticpa_apply_year_only_fields')) {
        sticpa_apply_year_only_fields($moduleData);
    }
    $moduleData['id'] = $tutorId;

    $isUpdate = $objSCP->set_entry($moduleName, $moduleData);
    if ($isUpdate) {
        // El nombre puede haber cambiado: refrescamos la identidad de la sesión.
        $first = $moduleData['first_name'] ?? '';
        $last = $moduleData['last_name'] ?? '';
        if ($first || $last) {
            $_SESSION['scp_tutor_user_contact_name'] = trim($last . ', ' . $first, ', ');
            if (!empty($_SESSION['scp_tutor_is_user'])) {
                $_SESSION['scp_user_contact_name'] = $_SESSION['scp_tutor_user_contact_name'];
            }
        }
        $redirect_url = sticpa_return_url() . '&msg=true';
    } else {
        $redirect_url = sticpa_return_url() . '&msg=error';
    }
    wp_safe_redirect($redirect_url);
    exit;
}

/**
 * FORMA DE PAGO (05/11/2026): medio, IBAN y titular de quien paga.
 *
 * La persona sale de la SESIÓN (sticpa_registration_payer), nunca de la
 * petición: nadie puede cambiar la cuenta de otro familiar. Lo que se escribe
 * es solo lo que el formulario firmó (sticpa_request_to_module_data), que a su
 * vez es la protección contra CSRF. Todo el criterio de qué se toca y qué no
 * está en inc/stic-forma-pago.php.
 */
add_action('admin_post_single_stic_forma_pago', 'prefix_admin_single_stic_forma_pago');
add_action('admin_post_nopriv_single_stic_forma_pago', 'prefix_admin_single_stic_forma_pago');
function prefix_admin_single_stic_forma_pago()
{
    sticpa_require_session();
    $objSCP = SugarRestApiCall::getObjSCP();
    $volver = sticpa_return_url();

    $input = sticpa_request_to_module_data('single_stic_forma_pago');
    $payerId = (string) (sticpa_registration_payer()['pagador'] ?? '');
    if ($input === null || $payerId === '') {
        wp_safe_redirect($volver . '&msg=error');
        exit;
    }

    $actual = sticpa_fp_read($objSCP, $payerId);
    $methods = sticpa_fp_methods($objSCP);
    if (!$actual['ok']) {
        wp_safe_redirect($volver . '&msg=error');
        exit;
    }
    $v = sticpa_fp_validate($input, $actual, $methods);
    if (!$v['ok']) {
        wp_safe_redirect($volver . '&msg=' . $v['error']);
        exit;
    }
    $clean = $v['clean'];

    if (!sticpa_fp_save($objSCP, $payerId, $clean)) {
        wp_safe_redirect($volver . '&msg=error');
        exit;
    }

    // Se vuelve a leer: el CRM acepta en silencio campos que no existen (así se
    // perdieron los IBAN de «Mis datos (familiar)» durante meses) y esto es
    // dinero. Si lo guardado no es lo enviado, no se dice que está bien.
    if (class_exists('SugarRestApiCall') && method_exists('SugarRestApiCall', 'forgetMemo')) {
        SugarRestApiCall::forgetMemo();
    }
    $despues = sticpa_fp_read($objSCP, $payerId);
    $domiciliacion = sticpa_fp_direct_debit_key();
    if (!$despues['ok'] || $despues['forma'] !== $clean['forma']
        || ($clean['forma'] === $domiciliacion
            && ($despues['iban'] !== $clean['iban'] || $despues['titular'] !== $clean['titular']))) {
        wp_safe_redirect($volver . '&msg=error');
        exit;
    }

    $extra = '';
    if ($v['propagar']) {
        // Escribió un IBAN: la cuenta nueva llega a lo que aún no se ha cobrado.
        $r = sticpa_fp_propagate($objSCP, $payerId, $clean['iban']);
        if ($r['sin_respuesta'] || $r['errores'] > 0) {
            wp_safe_redirect($volver . '&msg=parcial');
            exit;
        }
        $extra = '&fpc=' . (int) $r['compromisos'] . '&fpp=' . (int) $r['pagos'] . '&fpe=' . (int) $r['en_curso'];
    } elseif ($clean['forma'] !== $domiciliacion) {
        // Dejó la domiciliación: no se cambia nada solo, se avisa a tesorería.
        $etiqueta = (string) ($methods[$clean['forma']] ?? $clean['forma']);
        $extra = '&fpm=' . (int) sticpa_fp_flag_method_change($objSCP, $payerId, $etiqueta);
    }
    wp_safe_redirect($volver . '&msg=true' . $extra);
    exit;
}

/**
 * Action to manage uploading and downloading documents related to the current user
 * 1- Create a Document record
 * 2- Relate the Document to the Contact record of the current user
 * 3- Upload the file using a DocumentRevision and relating it to the parent Document
 */
add_action('admin_post_single_stic_documents', 'prefix_admin_single_stic_documents'); 
add_action('admin_post_nopriv_single_stic_documents', 'prefix_admin_single_stic_documents'); 
function prefix_admin_single_stic_documents() 
{
    sticpa_require_session();
    $objSCP = SugarRestApiCall::getObjSCP();
    $listUrl = sticpa_return_path() . "?internalpage=list_stic_documents";

    // Descargar, editar y borrar actúan sobre un documento que ya existe, y
    // ese documento tiene que ser TUYO: estar entre los que salen en tu
    // listado. Antes bastaba con saber (o adivinar, o encontrar en un enlace
    // reenviado) su id, y ni siquiera hacía falta haber entrado.
    $docId = (string) ($_REQUEST['id'] ?? '');
    if ($docId !== '' && !sticpa_user_owns_record($objSCP, 'Documents', $docId)) {
        wp_safe_redirect($listUrl);
        exit;
    }

    if (isset($_REQUEST['download']) && $_REQUEST['download'] == "true") {
        download_document($docId);
        exit;
    }

    $action = (string) ($_REQUEST['stic-action'] ?? '');
    if ($action === 'detail') {
        wp_safe_redirect($listUrl);
        exit;
    }

    if ($action === 'delete') {
        // Además de tuyo, desde TU formulario: sin la firma, un enlace ajeno
        // con el id de uno de tus documentos te lo borraba al abrirlo.
        if ($docId === '' || !sticpa_form_is_genuine('single_stic_documents')) {
            wp_safe_redirect($listUrl);
            exit;
        }
        $moduleData = array('id' => $docId, 'deleted' => 1);
        // Fetch the existing document name to satisfy CRM required fields validation
        $existing = $objSCP->getRecordDetail($docId, 'Documents');
        if (!empty($existing->entry_list)) {
            $doc_name = $existing->entry_list[0]->name_value_list->document_name->value ?? '';
            if ($doc_name) {
                $moduleData['document_name'] = $doc_name;
            }
        }
        $deleted = $objSCP->set_entry('Documents', $moduleData);
        wp_safe_redirect($listUrl . ($deleted ? '&msgDelete=true' : ''));
        exit;
    }

    // Crear o editar: solo los campos del formulario (sin la relación, sin la
    // delegación, sin `deleted`). El `id` es el que ya se ha comprobado arriba.
    $moduleData = sticpa_request_to_module_data('single_stic_documents');
    if ($moduleData === null) {
        wp_safe_redirect(sticpa_return_url() . '&msg=error');
        exit;
    }
    // `contacts`/`accounts` es el hidden de la relación: el documento se cuelga
    // de la sesión más abajo, así que lo que diga el formulario no viaja.
    unset($moduleData['filename'], $moduleData['download'], $moduleData['contacts'], $moduleData['accounts']); // Prevent request artifacts like 'admin-post.php' from being saved as filename
    if ($docId !== '') {
        $moduleData['id'] = $docId;
    }

    // El fichero se mira ANTES de escribir nada: si no vale, no se crea un
    // documento vacío que luego nadie sabe de dónde ha salido.
    $hayFichero = isset($_FILES['filename']) && ($_FILES['filename']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    if ($hayFichero && !sticpa_upload_is_acceptable($_FILES['filename'])) {
        wp_safe_redirect(sticpa_return_url() . '&msg=error_type' . ($docId !== '' ? '&id=' . rawurlencode($docId) : ''));
        exit;
    }

    // Creating a Document Record
    $documentEntryId = $objSCP->set_entry('Documents', $moduleData);
    if ($documentEntryId == null) {
        wp_safe_redirect(sticpa_return_url() . '&msg=error');
        exit;
    }

    // Relating the Document to the record of the person IN SESSION. Antes el
    // id salía de un campo oculto del formulario: se podía colgar el documento
    // de la ficha de otro.
    $relationship = getDestinationModule() === 'Accounts' ? 'accounts' : 'contacts';
    $resultRelationship = $objSCP->set_relationship('Documents', $documentEntryId, $relationship, array($_SESSION['scp_user_id']));
    $doneUrl = sticpa_return_url() . '&msg=true' . '&id=' . rawurlencode($documentEntryId) . ($action ? '&action=detail' : '');

    if ($resultRelationship != null && $hayFichero) {
        $contents = file_get_contents($_FILES['filename']['tmp_name']);
        $documentRevisionData = array(
            'id' => $documentEntryId,
            'file' => base64_encode($contents),
            'filename' => sticpa_header_filename($_FILES['filename']['name']),
        );
        // Uploading the file in a DocumentRevision record that is related to the Document.
        if ($objSCP->set_document_revision($documentRevisionData) == null) {
            $doneUrl = sticpa_return_url() . '&msg=error' . '&id=' . rawurlencode($documentEntryId);
        }
    }
    wp_safe_redirect($doneUrl);
    exit;
}

/*
 * EL HANDLER DE «Relaciones con la organización» SE HA ARCHIVADO (19/09/2026).
 * Está en inc/archivo/stic-action-modulos-retirados.php, que NO se incluye
 * en ninguna parte. El porqué y cómo se recupera: pages/archivo/README.md.
 */

/**
 * Action that manages creating and modificating Payment Commitments records
 */
add_action('admin_post_single_stic_payment_commitments', 'prefix_admin_single_stic_payment_commitments'); 
add_action('admin_post_nopriv_single_stic_payment_commitments', 'prefix_admin_single_stic_payment_commitments'); 
function prefix_admin_single_stic_payment_commitments() 
{
    // YA NO ESCRIBE NADA. Ninguna pantalla del área crea, edita ni borra
    // compromisos de pago (la ficha es de solo lectura desde el rediseño), y
    // este handler aceptaba sin sesión un `id` cualquiera más todo el request:
    // cualquiera podía reescribir o borrar el compromiso de otra familia. Lo
    // único que queda es la vuelta al listado que pedía el botón de la ficha.
    sticpa_require_session();
    wp_safe_redirect(sticpa_return_path() . "?internalpage=list_stic_payment_commitments");
    exit;
}

/**
 * Action that manages creating and modificating Payments records
 */
add_action('admin_post_single_stic_payments', 'prefix_admin_single_stic_payments'); 
add_action('admin_post_nopriv_single_stic_payments', 'prefix_admin_single_stic_payments'); 
function prefix_admin_single_stic_payments() 
{
    // YA NO ESCRIBE NADA, por lo mismo que los compromisos (arriba): no hay
    // ninguna pantalla que cree o edite un pago, y el handler dejaba hacerlo a
    // cualquiera, con o sin sesión, sobre el pago que quisiera.
    sticpa_require_session();
    wp_safe_redirect(sticpa_return_path() . "?internalpage=list_stic_payments");
    exit;
}

/**
 * Action that manages creating and modificating Registrations records
 */
add_action('admin_post_single_stic_registrations', 'prefix_admin_single_stic_registrations');
add_action('admin_post_nopriv_single_stic_registrations', 'prefix_admin_single_stic_registrations');

/**
 * ¿El usuario logueado ya tiene una inscripción ACTIVA (no cancelada) para el
 * evento indicado? Se usa tanto en la vista (deshabilitar el formulario) como en
 * el guardado (rechazar duplicados aunque la vista se salte: doble submit, POST
 * directo o consulta de la vista fallida).
 */
/**
 * IDs de los eventos en los que el usuario logueado tiene una inscripción ACTIVA
 * (no cancelada). Devuelve un array de strings (puede estar vacío).
 *
 * RENDIMIENTO: esta consulta cuesta 1+N llamadas al CRM (una por inscripción) y
 * se pedía hasta CUATRO veces en el flujo de inscribirse (listado de eventos,
 * ficha del evento, formulario y handler de guardado). Ahora se memoriza por
 * petición y, si el calendario ya tiene su caché caliente, se lee de ahí.
 *
 * @param bool $fresh true = ignorar memo y caché y preguntar al CRM. Lo usa el
 *                    handler de guardado: un guard anti-duplicado que decide si
 *                    se ESCRIBE no puede fiarse de una caché de 5 minutos.
 */
function prefix_user_active_event_ids($objSCP, $fresh = false)
{
    $memo = &sticpa_registration_memo('ids');
    if (!$fresh && $memo !== null) {
        return $memo;
    }

    // Atajo: sticpa_gather_calendar_data() ya calcula esta misma lista (misma
    // relación del CRM, mismo filtrado de canceladas) y la cachea. Se lee el
    // transient SOLO si YA está caliente: generarlo en frío cuesta más que la
    // consulta de abajo, así que no se provoca desde aquí.
    if (!$fresh && function_exists('sticpa_calendar_cache_key') && function_exists('sticpa_event_ids_from_calendar_cache')) {
        $cachedIds = sticpa_event_ids_from_calendar_cache(get_transient(sticpa_calendar_cache_key()));
        if ($cachedIds !== null) {
            $memo = $cachedIds;
            return $memo;
        }
    }

    $ids = array_keys(prefix_user_active_registration_map($objSCP, $fresh));
    // En la RECOLECTA de una tanda (sticpa_pl_prime) el CRM no contesta y esto
    // sale vacío: memorizarlo dejaría «no tienes plaza en nada» para el resto
    // de la petición. Se devuelve, pero no se guarda (plan 042, VEL-5).
    if (!sticpa_registration_memo_frozen()) {
        $memo = $ids;
    }
    return $ids;
}

/**
 * ¿Estamos en la recolecta de una tanda? Entonces los memos de las
 * inscripciones no se tocan: lo que se calcula ahí es vacío por construcción
 * (el CRM no contesta mientras se recolecta).
 */
function sticpa_registration_memo_frozen()
{
    return function_exists('sticpa_pl_collecting') && sticpa_pl_collecting();
}

/**
 * El memo POR PETICIÓN de tus inscripciones activas ('ids' y 'map'), en un
 * sitio que se puede vaciar. Eran dos `static $memo` y nadie podía vaciarlos:
 * los tests que pintan varias pantallas en el mismo proceso arrastraban el de
 * la anterior y medían cada pantalla más barata de lo que es (y una tanda que
 * sí existe salía o no según el orden de la suite).
 */
function &sticpa_registration_memo($cual)
{
    static $memos = array('ids' => null, 'map' => null);
    return $memos[$cual];
}

function sticpa_registration_memo_reset()
{
    foreach (array('ids', 'map') as $cual) {
        $m = &sticpa_registration_memo($cual);
        $m = null;
        unset($m);
    }
}

/**
 * Tus inscripciones activas (no canceladas), como evento => inscripción.
 * La lista de Eventos lo necesita para «Te has apuntado»: el evento y el
 * enlace a TU inscripción. Mismas consultas que antes hacía
 * prefix_user_active_event_ids(), que ahora sale de aquí.
 *
 * @return array<string,string>
 */
function prefix_user_active_registration_map($objSCP, $fresh = false)
{
    $memo = &sticpa_registration_memo('map');
    if (!$fresh && $memo !== null) {
        return $memo;
    }

    // El calendario ya lo tiene calculado y cacheado: se aprovecha SOLO si
    // está caliente y trae el id de la inscripción (las cachés de antes del
    // 30/09/2026 no lo traen; caducan solas).
    if (!$fresh && function_exists('sticpa_calendar_cache_key')) {
        $cached = get_transient(sticpa_calendar_cache_key());
        if (is_array($cached) && isset($cached['registered_events']) && is_array($cached['registered_events'])) {
            $map = array();
            $completo = true;
            foreach ($cached['registered_events'] as $ev) {
                $evId = (string) (is_array($ev) ? ($ev['id'] ?? '') : ($ev->id ?? ''));
                $regId = (string) (is_array($ev) ? ($ev['registration_id'] ?? '') : ($ev->registration_id ?? ''));
                if ($evId === '') {
                    continue;
                }
                if ($regId === '') {
                    $completo = false;
                    break;
                }
                $map[$evId] = $regId;
            }
            if ($completo) {
                $memo = $map;
                return $memo;
            }
        }
    }

    $module = getDestinationModule();
    $relationship = ($module === 'Accounts') ? 'stic_registrations_accounts' : 'stic_registrations_contacts';

    $map = array();
    $myRegs = $objSCP->getRelatedElementsForLoggedUser(array(
        'module_name' => $module,
        'module_id' => $_SESSION['scp_user_id'],
        'link_field_name' => $relationship,
        'related_fields' => array('id', 'status'),
        'related_module_link_name_to_fields_array' => array(),
        'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 0,
    ));
    if (!is_array($myRegs)) {
        if (!sticpa_registration_memo_frozen()) {
            $memo = $map;
        }
        return $map;
    }
    // El evento de cada inscripción, EN UNA TANDA (plan 011): eran 1+N
    // llamadas en fila. Son las mismas consultas, y la decisión (¿ya estás
    // inscrito?) no cambia: solo se esperan una vez en vez de N.
    $eventParams = function ($regId) {
        return array(
            'module_name' => 'stic_Registrations',
            'module_id' => $regId,
            'link_field_name' => 'stic_registrations_stic_events',
            'related_fields' => array('id'),
            'related_module_link_name_to_fields_array' => array(),
            'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 1,
        );
    };
    $activeRegs = array();
    foreach ($myRegs as $reg) {
        if (sticpa_registration_counts($reg->name_value_list->status->value ?? '')) {
            $activeRegs[] = $reg;
        }
    }
    if (function_exists('sticpa_pl_prime')) {
        sticpa_pl_prime($objSCP, function () use ($objSCP, $activeRegs, $eventParams) {
            foreach ($activeRegs as $reg) {
                $objSCP->getRelatedElementsForLoggedUser($eventParams($reg->id));
            }
        });
    }
    foreach ($activeRegs as $reg) {
        $regEvents = $objSCP->getRelatedElementsForLoggedUser($eventParams($reg->id));
        if (is_array($regEvents)) {
            foreach ($regEvents as $re) {
                if (!empty($re->id) && !isset($map[(string) $re->id])) {
                    $map[(string) $re->id] = (string) $reg->id;
                }
            }
        }
    }
    if (!sticpa_registration_memo_frozen()) {
        $memo = $map;
    }
    return $map;
}

function prefix_user_has_active_registration($objSCP, $eventId)
{
    if (empty($eventId)) {
        return false;
    }
    return in_array($eventId, prefix_user_active_event_ids($objSCP), true);
}

function prefix_admin_single_stic_registrations()
{
    sticpa_require_session();
    $listUrl = sticpa_return_path() . "?internalpage=list_stic_registrations";
    $action = (string) ($_REQUEST['stic-action'] ?? '');
    if ($action == 'detail') {
        wp_safe_redirect($listUrl);
        exit;
    }

    $moduleName = 'stic_Registrations';
    $objSCP = SugarRestApiCall::getObjSCP();

    // «Sí, vamos» / «No podemos» de un evento de sí/no (EVENTOS.md §10.6): no es
    // el alta de siempre y tiene su propio guard.
    if ($action === 'answer') {
        sticpa_handle_event_answer($objSCP);
    }

    // Editar, cancelar o borrar una inscripción: tiene que ser TUYA (estar en
    // tu listado). Antes valía el `id` de cualquiera, sin sesión incluso.
    $regId = (string) ($_REQUEST['id'] ?? '');
    if ($regId !== '' && !sticpa_user_owns_record($objSCP, 'stic_Registrations', $regId)) {
        wp_safe_redirect($listUrl);
        exit;
    }
    $detailUrl = sticpa_return_path() . '?internalpage=single_stic_registrations&action=detail&id=' . rawurlencode($regId);

    // El evento de una inscripción que YA existe, del CRM y no del formulario:
    // de él dependen el plazo (¿se puede cambiar?) y las preguntas.
    $eventoDeLaInscripcion = function () use ($objSCP, $regId) {
        $reg = $objSCP->getRecordDetail($regId, 'stic_Registrations', array('id', 'status', 'stic_registrations_stic_eventsstic_events_ida'));
        $regNvl = $reg->entry_list[0]->name_value_list ?? null;
        $eventId = trim((string) ($regNvl->stic_registrations_stic_eventsstic_events_ida->value ?? ''));
        $eventNvl = null;
        if ($eventId !== '') {
            $ev = $objSCP->getRecordDetail($eventId, 'stic_Events', sticpa_event_fields_to_request($objSCP));
            $eventNvl = $ev->entry_list[0]->name_value_list ?? null;
        }
        return array((string) ($regNvl->status->value ?? ''), $eventNvl);
    };

    // --- CANCELAR (EV-2) ---------------------------------------------------
    // No escribe campos del formulario pero cambia algo: exige la firma atada a
    // la sesión (CSRF), igual que el borrado. Y el plazo, que el botón de la
    // ficha es cortesía: esto es el guard.
    if ($action === 'cancel') {
        if ($regId === '' || !sticpa_form_is_genuine('single_stic_registrations')) {
            wp_safe_redirect($listUrl);
            exit;
        }
        list($status, $eventNvl) = $eventoDeLaInscripcion();
        $derechos = sticpa_registration_manage_rights($status, $eventNvl, sticpa_registration_definition($objSCP));
        if (empty($derechos['cancelar'])) {
            wp_safe_redirect($detailUrl . '&msg=cerrada');
            exit;
        }
        // Se CANCELA, no se borra: la delegación tiene que poder ver quién se
        // borró (y cuándo), y el resto del área ya no la cuenta como activa.
        $ok = $objSCP->set_entry($moduleName, array('id' => $regId, 'status' => sticpa_registration_cancel_status()));
        if (!$ok) {
            wp_safe_redirect($detailUrl . '&msg=error');
            exit;
        }
        sticpa_registration_end_commitments($objSCP, $regId);
        if (function_exists('sticpa_calendar_flush_cache')) {
            sticpa_calendar_flush_cache();
        }
        wp_safe_redirect($detailUrl . '&msg=cancelada');
        exit;
    }

    if ($action === 'delete') {
        // Desde TU formulario (CSRF): ver el borrado de documentos.
        if ($regId === '' || !sticpa_form_is_genuine('single_stic_registrations')) {
            wp_safe_redirect($listUrl);
            exit;
        }
        $moduleData = array('id' => $regId, 'deleted' => 1);
    } else {
        // Solo los campos del formulario. Y la persona inscrita es SIEMPRE
        // la de la sesión: el campo de la relación iba en un hidden, y
        // cambiándolo se inscribía (o se editaba la inscripción de) otro.
        $moduleData = sticpa_request_to_module_data('single_stic_registrations');
        if ($moduleData === null) {
            wp_safe_redirect(sticpa_return_url() . '&msg=error');
            exit;
        }
        $personaField = getDestinationModule() === 'Accounts'
            ? 'stic_registrations_accountsaccounts_ida'
            : 'stic_registrations_contactscontacts_ida';
        $moduleData[$personaField] = $_SESSION['scp_user_id'];
        if ($regId !== '') {
            $moduleData['id'] = $regId;
        }
    }

    $regDefinition = sticpa_registration_definition($objSCP);

    // --- MODIFICAR (EV-2) --------------------------------------------------
    // Solo lo que es de la persona. El evento, el estado y el resto se quitan
    // aunque vengan: el formulario de edición no los enseña, pero una firma de
    // un formulario viejo (el genérico, que sí los enseñaba) valdría igual.
    if ($action !== 'delete' && $regId !== '') {
        list($status, $eventNvl) = $eventoDeLaInscripcion();
        $derechos = sticpa_registration_manage_rights($status, $eventNvl, $regDefinition);
        if (empty($derechos['editar'])) {
            wp_safe_redirect($detailUrl . '&msg=cerrada');
            exit;
        }
        sticpa_registration_take_comments($moduleData);
        $editables = array_merge(array('id', 'special_needs', 'special_needs_description'), sticpa_event_question_answer_fields());
        $moduleData = array_intersect_key($moduleData, array_flip($editables));
        $questions = array_values(array_filter(sticpa_event_questions($eventNvl, $regDefinition), function ($q) use ($moduleData) {
            return array_key_exists($q['campo'], $moduleData);
        }));
        if (!sticpa_event_questions_resolve($questions, $moduleData)) {
            wp_safe_redirect(sticpa_return_path() . '?internalpage=single_stic_registrations&action=edit&id=' . rawurlencode($regId) . '&msg=error_respuestas');
            exit;
        }
        if (!$objSCP->set_entry($moduleName, $moduleData)) {
            wp_safe_redirect($detailUrl . '&msg=error');
            exit;
        }
        if (function_exists('sticpa_calendar_flush_cache')) {
            sticpa_calendar_flush_cache();
        }
        wp_safe_redirect($detailUrl . '&msg=true');
        exit;
    }

    // --- INSCRIBIRSE --------------------------------------------------------
    // GUARD anti-duplicado: al CREAR una inscripción (sin id) a un evento, si
    // ya existe una inscripción activa del usuario para ese evento, NO se crea
    // otra; se redirige a la pantalla de inscripción que mostrará el aviso
    // "Ya estás inscrito".
    //
    // Y GUARD DE AUDIENCIA Y DE PLAZO, que es EL de verdad. Que el listado
    // no ofrezca un evento y que la ficha explique que no es para ti son
    // cortesías de la interfaz: este endpoint se alcanza con un POST y el
    // id del evento en la mano. Si la inscripción no debe existir, es AQUÍ
    // donde no se crea. Mismo destino que el duplicado: la pantalla de
    // inscripción, que ya sabe explicar por qué.
    $eventNvl = null;
    $pago = null;
    if ($action !== 'delete') {
        $eventId = (string) ($moduleData['stic_registrations_stic_eventsstic_events_ida'] ?? '');
        $formUrl = sticpa_return_path()
            . "?internalpage=single_stic_registrations&action=create&from=stic_events&id=" . urlencode($eventId);
        // EN UNA TANDA (plan 042, VEL-9): el evento y tus inscripciones (el
        // guard de abajo, que pregunta al CRM sin caché) no dependen uno de
        // otro e iban en fila. Son los mismos cargadores de abajo, que
        // encuentran su respuesta ya traída: una espera menos antes de
        // guardar. El guard sigue preguntando al CRM en esta petición, no a una
        // caché: la tanda sale justo aquí. Los campos, FUERA de la recolecta
        // (revisión 042): con la definición fría, dentro salen solo los base y
        // el evento se pide dos veces.
        $camposEvento = $eventId !== '' ? sticpa_event_fields_to_request($objSCP) : array();
        if ($eventId !== '' && function_exists('sticpa_pl_prime')) {
            sticpa_pl_prime($objSCP, function () use ($objSCP, $eventId, $camposEvento) {
                $objSCP->getRecordDetail($eventId, 'stic_Events', $camposEvento);
                prefix_user_active_event_ids($objSCP, true);
            });
        }
        if ($eventId !== '') {
            // El evento se lee UNA vez: lo usan la audiencia, el plazo, las
            // preguntas y el precio.
            $ev = $objSCP->getRecordDetail($eventId, 'stic_Events', $camposEvento);
            $eventNvl = $ev->entry_list[0]->name_value_list ?? null;
        }
        // $fresh = true a propósito: este guard decide si se CREA un registro,
        // así que pregunta al CRM en vez de fiarse de la caché de 5 minutos.
        $duplicada = $eventId !== '' && in_array($eventId, prefix_user_active_event_ids($objSCP, true), true);
        $noAdmitida = false;
        if (!$duplicada && $eventId !== '' && function_exists('sticpa_event_signup_block')) {
            $noAdmitida = !empty(sticpa_event_signup_block($objSCP, $eventId, $eventNvl)['bloqueado']);
        }
        // Con formulario web avanzado, el alta corta no se crea (EV-3): ese
        // evento pide más datos. La pantalla de inscripción manda al FWA.
        $conFwa = false;
        if ($eventNvl && function_exists('sticpa_event_fwa_url')) {
            $campoFwa = sticpa_event_fwa_field();
            $conFwa = sticpa_event_fwa_url($eventNvl->$campoFwa->value ?? '') !== '';
        }
        if ($duplicada || $noAdmitida || $conFwa) {
            wp_safe_redirect($formUrl);
            exit;
        }

        // Las preguntas (EV-6): contestadas todas y con una opción que existe.
        // Lo que no sea una pregunta de ESTE evento no se guarda.
        $questions = sticpa_event_questions($eventNvl, $regDefinition);
        $conPregunta = array_column($questions, 'campo');
        foreach (sticpa_event_question_answer_fields() as $campo) {
            if (!in_array($campo, $conPregunta, true)) {
                unset($moduleData[$campo]);
            }
        }
        if (!sticpa_event_questions_resolve($questions, $moduleData)) {
            wp_safe_redirect($formUrl . '&msg=error_respuestas');
            exit;
        }

        // El pago (EV-7): con precio, hay que elegir cómo. No son campos del
        // CRM: se sacan antes de guardar.
        $precio = $eventNvl ? sticpa_event_price($eventNvl) : 0.0;
        if ($precio > 0) {
            $metodos = sticpa_registration_payment_methods($objSCP);
            if (!empty($metodos)) {
                $cuenta = (($moduleData['sticpa_pago_metodo'] ?? '') === 'direct_debit'
                    && sticpa_iban_normalize($moduleData['sticpa_pago_iban'] ?? '') === '')
                    ? sticpa_registration_saved_account($objSCP)
                    : null;
                $pago = sticpa_registration_take_payment_choice($moduleData, $metodos, $cuenta);
                if ($pago === null) {
                    wp_safe_redirect($formUrl . '&msg=error_pago');
                    exit;
                }
            }
        }
        unset($moduleData['sticpa_pago_metodo'], $moduleData['sticpa_pago_iban']);
        sticpa_registration_take_comments($moduleData);

        // DE QUIEN ORGANIZA EL EVENTO (plan 041, D-1, 01/10/2026): la
        // inscripción, su compromiso y sus pagos van al `assigned_user_id` del
        // evento. En lo local es la delegación, como siempre; en lo nacional
        // (el Foro, de ECE) deja de partirse entre la delegación de cada uno y
        // la del evento. Sin evento con dueño, la delegación de quien se apunta.
        // Antes se quedaba a nombre del usuario técnico.
        $delegacion = trim((string) ($eventNvl->assigned_user_id->value ?? ''));
        if ($delegacion === '' && function_exists('sticpa_pl_home_delegation')) {
            $delegacion = (string) sticpa_pl_home_delegation($objSCP);
        }
        if ($delegacion !== '') {
            $moduleData['assigned_user_id'] = $delegacion;
        }

        // SÍ/NO DE PAGO (06/12/2026, EVENTOS.md §10.7): quien dijo «no» y ahora
        // se apunta reaprovecha SU inscripción (que pasa a confirmada y sigue
        // por el cobro de siempre) en vez de crear una segunda. Solo un «No
        // participa» y solo de la persona de la sesión (la búsqueda es entre las
        // suyas); una baja vieja sigue como en cualquier evento (alta nueva).
        if ($regId === '' && $eventId !== '' && $eventNvl
            && function_exists('sticpa_event_answer_mode') && sticpa_event_answer_mode($eventNvl) === 'si_no_pago') {
            $previa = sticpa_event_answer_find($objSCP, $eventId, true);
            if ($previa && strtolower(trim((string) $previa['status'])) === 'not_participate') {
                $moduleData['id'] = $previa['id'];
                $moduleData['status'] = 'confirmed';
                unset(
                    $moduleData['stic_registrations_contactscontacts_ida'],
                    $moduleData['stic_registrations_accountsaccounts_ida'],
                    $moduleData['stic_registrations_stic_eventsstic_events_ida']
                );
            }
        }
    }

    $isUpdate = $objSCP->set_entry($moduleName, $moduleData);
    if ($isUpdate == null) {
        wp_safe_redirect(sticpa_return_url() . '&msg=error');
        exit;
    }
    // Inscripción creada/editada/borrada → invalida la caché del calendario
    // para que la home y el calendario reflejen el cambio al instante.
    if (function_exists('sticpa_calendar_flush_cache')) {
        sticpa_calendar_flush_cache();
    }
    if ($action === 'delete') {
        wp_safe_redirect($listUrl . "&msgDelete=true");
        exit;
    }

    $newDetail = sticpa_return_path() . '?internalpage=single_stic_registrations&action=detail&id=' . rawurlencode($isUpdate);
    $eventId = (string) ($moduleData['stic_registrations_stic_eventsstic_events_ida'] ?? '');

    // CON TARJETA TAMBIÉN SE CREA EL COMPROMISO (plan 041): así lo que se
    // debe se ve —en Pagos, en la ficha y en el CRM— aunque el pago no se
    // termine. Luego se va al formulario de tarjeta con SU pago pendiente, y
    // a la vuelta el pago con tarjeta lo sustituye (sticpa_pay_claim()): un
    // solo compromiso vivo, nunca dos cobros.
    if ($pago !== null && $pago['metodo'] === 'card') {
        $compromiso = sticpa_registration_ensure_commitment($objSCP, $isUpdate, $eventNvl, $pago, $delegacion);
        $pendiente = '';
        if ($compromiso['id'] !== '' && function_exists('sticpa_commitment_payments')) {
            foreach (sticpa_commitment_payments($objSCP, $compromiso['id']) as $row) {
                if ((string) ($row->name_value_list->status->value ?? '') === 'pending') {
                    $pendiente = (string) ($row->id ?? ($row->name_value_list->id->value ?? ''));
                    break;
                }
            }
        }
        wp_safe_redirect(sticpa_return_path() . '?internalpage=single_stic_payment_form'
            . ($pendiente !== ''
                ? '&paymentId=' . rawurlencode($pendiente)
                // Si el CRM no ha generado el pago, por la inscripción, como antes.
                : '&registrationId=' . rawurlencode($isUpdate) . '&eventId=' . rawurlencode($eventId)));
        exit;
    }
    if ($pago !== null) {
        $compromiso = sticpa_registration_ensure_commitment($objSCP, $isUpdate, $eventNvl, $pago, $delegacion);
        wp_safe_redirect($newDetail . '&msg=' . ($compromiso['estado'] === 'error' ? 'pago_error' : 'inscrita_pago'));
        exit;
    }
    if ($action == 'payment') {
        wp_safe_redirect(sticpa_return_path() . "?internalpage=single_stic_payment_form&registrationId=" . rawurlencode($isUpdate) . "&eventId=" . rawurlencode($eventId));
        exit;
    }
    wp_safe_redirect($newDetail . '&msg=' . ($regId === '' ? 'inscrita' : 'true'));
    exit;
}

/*
 * Ofertas de empleo y Candidaturas: RETIRADOS del área privada (04/09/2026).
 * No se usan, y el usuario de la API ni siquiera tiene acceso a stic_Job_Offers
 * ni a stic_Job_Applications (la llamada devuelve "Not Allowed"), así que las
 * pantallas no podían funcionar aunque alguien las configurara en el menú.
 *
 * Con ellos se van dos endpoints `admin_post_nopriv_*` que escribían en el CRM
 * sin comprobar la sesión — dos de los que el plan 001 lista como S1.
 */

/**
 * Action used for redirecting to the registration page of the provided Event ID
 */
add_action('admin_post_single_stic_events', 'prefix_admin_single_stic_events'); 
add_action('admin_post_nopriv_single_stic_events', 'prefix_admin_single_stic_events'); 
function prefix_admin_single_stic_events() 
{
    sticpa_require_session();
    if (!empty($_REQUEST['id'])) {
        $redirect_url = sticpa_return_path() . '?internalpage=single_stic_registrations&action=create&eventId=' . rawurlencode((string) $_REQUEST['id']);
    } else {
        $redirect_url = sticpa_return_path() . '?internalpage=list_stic_registrations';
    }
    wp_safe_redirect($redirect_url);
    exit;
}

/**
 * Action used for managing the update of the user's password.
 */
add_action('admin_post_single_stic_password_change', 'prefix_admin_single_stic_password_change'); 
add_action('admin_post_nopriv_single_stic_password_change', 'prefix_admin_single_stic_password_change'); 
/**
 * De QUIÉN es la contraseña que se cambia: la persona adulta que ha entrado o,
 * si ha entrado un familiar, el familiar (un menor no tiene contraseña propia).
 * La misma regla en la pantalla y en el handler, para que la pantalla no enseñe
 * el usuario de una persona y el handler guarde la contraseña de otra.
 */
function sticpa_password_owner_id()
{
    return !empty($_SESSION['scp_user_adult'])
        ? ($_SESSION['scp_user_id'] ?? '')
        : ($_SESSION['scp_tutor_user_id'] ?? ($_SESSION['scp_user_id'] ?? ''));
}

/**
 * EL USUARIO CON EL QUE SE ENTRA POR CONTRASEÑA (28/09/2026).
 *
 * Casi todo el mundo entra por el enlace del correo y nunca ha visto su
 * usuario: si se pone una contraseña y no sabe con qué usuario usarla, no le
 * sirve de nada. Por eso la pantalla lo ENSEÑA.
 *
 * Si la ficha no tiene usuario (`stic_pa_username_c`), el usuario es su DNI
 * (`stic_identification_number_c`), que es la convención de esta entidad
 * (docs/ACCESO.md): se enseña, no se puede cambiar, y se guarda como usuario la
 * primera vez que se pone contraseña. Mismo molde que el acceso por documento:
 * mayúsculas y sin espacios ni guiones.
 *
 * @param object|null $data name_value_list de la ficha.
 * @return array{usuario:string, desde_dni:bool}
 */
function sticpa_portal_username($data)
{
    $val = function ($campo) use ($data) {
        return (is_object($data) && isset($data->$campo->value)) ? trim((string) $data->$campo->value) : '';
    };
    $usuario = $val('stic_pa_username_c');
    if ($usuario !== '') {
        return array('usuario' => $usuario, 'desde_dni' => false);
    }
    $dni = preg_replace('/[^A-Z0-9]/', '', strtoupper($val('stic_identification_number_c')));
    return array('usuario' => $dni, 'desde_dni' => ($dni !== ''));
}

function prefix_admin_single_stic_password_change() 
{ 
    // Sin sesión, `$userId` quedaba vacío, la contraseña guardada también, y
    // una «antigua» vacía coincidía: el set_entry salía con un id vacío.
    sticpa_require_session();
    if (!sticpa_form_is_genuine('single_stic_password_change')) {
        wp_safe_redirect(sticpa_return_url() . '&error=1');
        exit;
    }
    $objSCP = SugarRestApiCall::getObjSCP();

    $userId = sticpa_password_owner_id();
    $getContactInfo = $objSCP->getUserInformation($userId)->entry_list[0]->name_value_list;
    $password = isset($getContactInfo->stic_pa_password_c->value) ? (string) $getContactInfo->stic_pa_password_c->value : '';
    $old = stripslashes_deep($_REQUEST['add-profile-old-password'] ?? '');
    $new = stripslashes_deep($_REQUEST['add-profile-new-password'] ?? '');
    $confirm = stripslashes_deep($_REQUEST['add-profile-confirm-password'] ?? '');

    // LA ANTIGUA SOLO SE PIDE SI LA HAY. Quien entró por el enlace del correo
    // y nunca se puso contraseña no tiene «antigua» que escribir, y pedírsela
    // era dejarle fuera. Lo que prueba que es él es la sesión (arriba), igual
    // que en cualquier otra pantalla del área.
    if ($password !== '' && $password !== $old) {
        wp_safe_redirect(sticpa_return_url() . '&error=2');
        exit;
    }
    if ($new === '' || $new !== $confirm) {
        wp_safe_redirect(sticpa_return_url() . '&error=1');
        exit;
    }
    if (strlen($new) < 6) {
        wp_safe_redirect(sticpa_return_url() . '&error=4');
        exit;
    }

    $updateUserInfo = array(
        'id' => $userId,
        'stic_pa_password_c' => $new,
    );

    // Sin usuario no hay con qué entrar: se usa el DNI, y se guarda.
    $cuenta = sticpa_portal_username($getContactInfo);
    if ($cuenta['usuario'] === '') {
        wp_safe_redirect(sticpa_return_url() . '&error=3');
        exit;
    }
    if ($cuenta['desde_dni']) {
        // Que ese DNI no sea ya el usuario de OTRA ficha: el login se queda
        // con la primera que encuentra y entraría en la cuenta equivocada.
        $otra = $objSCP->getUserInformationByUsername($cuenta['usuario']);
        $otraId = ($otra && isset($otra->entry_list[0]->id)) ? $otra->entry_list[0]->id : '';
        if ($otraId !== '' && $otraId !== $userId) {
            wp_safe_redirect(sticpa_return_url() . '&error=5');
            exit;
        }
        $updateUserInfo['stic_pa_username_c'] = $cuenta['usuario'];
    }

    $isChangePassword = $objSCP->set_entry(getDestinationModule(), $updateUserInfo);
    wp_safe_redirect(sticpa_return_url() . ($isChangePassword != null ? '&success=true' : '&error=1'));
    exit;
}

/**
 * Nombre "seguro" para el correo: nombre de pila + inicial del primer apellido
 * ("Juan Pérez García" -> "Juan P."). El correo puede acabar reenviado, quedar
 * en un buzón compartido o abrirse en una pantalla ajena, así que enseña lo
 * justo para que la persona se reconozca sin exponer el apellido completo.
 *
 * Si solo hay una palabra (habitual en Cuentas, que son organizaciones y no
 * personas) se devuelve tal cual: no hay apellido que enmascarar.
 */
function sticpa_mask_display_name($name)
{
    $name = trim((string) $name);
    if ($name === '') {
        return '';
    }
    $parts = preg_split('/\s+/', $name);
    if (count($parts) < 2) {
        return $parts[0];
    }
    return $parts[0] . ' ' . mb_strtoupper(mb_substr($parts[1], 0, 1)) . '.';
}

/**
 * Email HTML (branded, mobile-first) con las DOS formas de entrar, a la vista
 * las dos: el código grande, una «o» y el botón. Lo justo y nada más
 * (03/10/2026), como el correo de acceso de cualquier servicio: se fueron los
 * títulos y notas de cada opción, el «Has solicitado entrar…» y la dirección
 * larga para copiar y pegar —si el botón falla, para eso está el código—.
 * Por qué hacen falta las dos: `inc/stic-otp.php`.
 *
 * ⚠️ La app manda ESTE MISMO correo desde el middleware (`comunicaMiddleware:src/app/mailer.ts`, port
 * literal, 01/11/2026): si cambias algo aquí, cámbialo allí.
 *
 * Colores de marca MCM: azul #1c6fb3, magenta #9d1e74. Estilos inline porque
 * los clientes de correo no respetan <style> ni CSS externo.
 */
function sticpa_magic_email_html($name, $link, $portalName, $code = '')
{
    $name = esc_html(sticpa_mask_display_name($name));
    $portalName = esc_html($portalName);
    $linkAttr = esc_url($link);
    $minutos = (int) round(sticpa_otp_ttl() / MINUTE_IN_SECONDS);
    $saludo = $name !== '' ? sprintf(__('Hola %s,', 'sticpa'), $name) : __('Hola,', 'sticpa');
    $intro = $code !== ''
        ? __('Este es tu código para entrar en el área privada:', 'sticpa')
        : __('Pulsa el botón para entrar en el área privada:', 'sticpa');
    $btn = __('Acceder a mi área privada', 'sticpa');
    $letraPequena = sprintf(
        __('Caduca en %d minutos. Si no lo has pedido tú, ignora este correo: nadie puede entrar sin él.', 'sticpa'),
        $minutos
    );

    // La letra gris (la «o», la letra pequeña y el pie) es #6b7280, 4,8:1 sobre
    // blanco. Era #9ca3af, 2,5:1, justo en la frase que importa («Caduca en…
    // Si no lo has pedido tú…»). El correo no lee los tokens del área: los
    // colores van a pelo, y este es el --gray-500 de allí (plan 042, A11Y-6).
    //
    // El código y el botón, uno debajo del otro y con una «o» en medio.
    // Tablas y px porque es lo único que respetan Outlook y Gmail. El espacio
    // de «123 456» es literal (letter-spacing solo, sin el espacio, se pierde
    // en varios clientes).
    $codeBlock = '';
    if ($code !== '') {
        $codeBlock = '
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0;">
            <tr><td align="center" style="background:#f4f6fb;border:1px solid #e3e8f2;border-radius:14px;padding:20px 12px;">
              <div style="font-size:38px;line-height:1.1;font-weight:bold;color:#1c6fb3;letter-spacing:.12em;font-family:Consolas,Menlo,Monaco,monospace;">'
                . esc_html(sticpa_otp_format_code($code)) . '</div>
            </td></tr>
          </table>
          <div style="text-align:center;color:#6b7280;font-size:14px;margin:14px 0;">' . esc_html__('o', 'sticpa') . '</div>';
    }

    $btnBlock = '
          <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 auto;"><tr><td align="center" style="border-radius:12px;background:linear-gradient(135deg,#1c6fb3,#9d1e74);background-color:#1c6fb3;">
            <a href="' . $linkAttr . '" style="display:inline-block;padding:14px 28px;color:#ffffff;text-decoration:none;font-weight:bold;font-size:16px;border-radius:12px;">' . esc_html($btn) . '</a>
          </td></tr></table>';

    // Logo del pie: "Consolación para el Mundo", el logo institucional real
    // (antes había aquí una insignia "MCM" dibujada en CSS porque no teníamos
    // ninguna URL publicada). width/height van como ATRIBUTOS, no solo en
    // style: varios clientes de correo (Outlook clásico entre ellos) ignoran
    // el CSS de <img> pero sí respetan estos atributos, y sin ellos la imagen
    // "salta" el layout mientras carga. Se sirve por HTTPS: los avisos de
    // "contenido no seguro" de algunos clientes bloquean el HTTP a pelo.
    $footerBadge = '
          <img src="https://comunica.movimientoconsolacion.com/mcm_mini.png"
               width="120" height="45" alt="Consolación para el Mundo"
               style="display:block;width:120px;height:45px;border:0;margin:0 auto 10px;">';

    return '
<!DOCTYPE html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:0;background:#f4f6fb;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6fb;padding:24px 12px;">
    <tr><td align="center">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:480px;background:#ffffff;border-radius:18px;overflow:hidden;box-shadow:0 6px 24px rgba(21,36,71,.08);font-family:Arial,Helvetica,sans-serif;">
        <tr><td style="background:linear-gradient(135deg,#1c6fb3 0%,#6c4b9e 52%,#9d1e74 100%);padding:28px 28px;color:#ffffff;">
          <div style="font-size:13px;letter-spacing:.08em;text-transform:uppercase;opacity:.9;">' . $portalName . '</div>
          <div style="font-size:22px;font-weight:bold;margin-top:6px;">' . esc_html__('Tu acceso', 'sticpa') . '</div>
        </td></tr>
        <tr><td style="padding:28px 28px 8px;color:#1f2937;font-size:16px;line-height:1.55;">
          <p style="margin:0 0 6px;">' . $saludo . '</p>
          <p style="margin:0 0 18px;color:#4b5563;">' . esc_html($intro) . '</p>
          ' . $codeBlock . $btnBlock . '
          <p style="margin:24px 0 22px;color:#6b7280;font-size:13px;line-height:1.5;text-align:center;">' . esc_html($letraPequena) . '</p>
        </td></tr>
        <tr><td align="center" style="padding:4px 28px 26px;">'
          . $footerBadge . '
          <div style="color:#6b7280;font-size:12px;">comunica@movimientoconsolacion.com</div>
        </td></tr>
      </table>
    </td></tr>
  </table>
</body></html>';
}

/**
 * Pide acceso: la persona escribe su email y le mandamos UN correo con las dos
 * formas de entrar (código de 6 cifras + enlace mágico). Ver `inc/stic-otp.php`
 * para por qué hacen falta las dos.
 *
 * Sustituye al antiguo "he olvidado mi contraseña": ya no hay recuperación de
 * contraseña por correo. Se entra por aquí y, una vez dentro, quien quiera
 * contraseña se la pone en su perfil (`single_stic_password_change`).
 *
 * Si el correo no está en el CRM se dice (31/10/2026) y se ofrece entrar por el
 * DNI en la misma pantalla; el porqué y el freno, en la cabecera de
 * `inc/stic-otp.php`.
 *
 * `stic_forgot_password` se mantiene registrado como alias del nombre nuevo
 * para que un formulario ya pintado en una pestaña abierta no se rompa al
 * desplegar. Se puede quitar dentro de unas semanas.
 */
add_action('admin_post_sticpa_send_access', 'sticpa_handle_send_access');
add_action('admin_post_nopriv_sticpa_send_access', 'sticpa_handle_send_access');
add_action('admin_post_stic_forgot_password', 'sticpa_handle_send_access');
add_action('admin_post_nopriv_stic_forgot_password', 'sticpa_handle_send_access');
function sticpa_handle_send_access()
{
    $email = sanitize_email(stripslashes_deep($_REQUEST['forgot-password-email-address'] ?? ''));
    $returnUrl = sticpa_auth_return_url();

    // Desde el 31/10/2026 un correo que no existe SE DICE (antes se respondía
    // igual para todos y quien se equivocaba esperaba un mensaje que nunca
    // llegaba). Se vuelve a la pantalla del login, con el motivo y con el DNI
    // delante. El freno que sustituye al silencio: `sticpa_otp_miss_allowed()`.
    $volver = function ($error) use ($returnUrl) {
        wp_safe_redirect(add_query_arg(array('email_error' => $error), $returnUrl));
        exit;
    };

    if (!is_email($email)) {
        unset($_SESSION['sticpa_email_miss']);
        $volver('formato');
    }

    // Primero se pregunta y DESPUÉS se apunta: al revés, la petición que hace
    // de tope se contaría a sí misma y solo saldrían 4 de los 5 envíos.
    // El envío se apunta siempre, exista o no el email: es el tope de quien
    // bombardea un buzón, y no debe depender de si la dirección está en el CRM.
    $allowed = sticpa_otp_send_allowed($email);
    sticpa_otp_note_send($email);

    // Demasiados correos que no existen desde esta IP: ni se mira. La respuesta
    // no depende de la dirección, así que no dice nada de ella.
    if (!sticpa_otp_miss_allowed()) {
        $volver('throttled');
    }

    // Base ABSOLUTA para el enlace (REQUEST_URI es solo la ruta, sin dominio:
    // daría un enlace relativo que el cliente de correo no puede abrir).
    $areaUrl = get_option('sticpa_scp_area_url');
    if (empty($areaUrl)) {
        $areaUrl = home_url(strtok($returnUrl, '?'));
    }
    // El enlace del correo lleva a donde iba la persona (EV-8), no a la portada.
    $areaUrl = sticpa_url_with_destination($areaUrl, sticpa_login_destination_args($returnUrl));

    // Con el tope de envíos agotado no se mira en el CRM: se va a la pantalla
    // del código con el aviso (el que ya tiene un código en camino lo ve ahí).
    if ($allowed) {
        $objSCP = SugarRestApiCall::getObjSCP();
        $found = false;
        $crmFailed = false;
        foreach (sticpa_modules_to_try() as $module) {
            // TODAS las fichas del correo (20/12/2026): una familia comparte
            // buzón y antes entraba una cualquiera. Con varias, el código y el
            // enlace llevan las dos y se pregunta con cuál entrar.
            $contacts = $objSCP->getContactsByEmail($email, $module, sticpa_choice_max());
            if ($contacts) {
                sticpa_send_access_email($contacts[0], $module, $email, $areaUrl, $contacts);
                $found = true;
                break; // found in this module; stop
            }
            // «No hay nadie» y «el CRM no ha contestado» devuelven lo mismo
            // (null): sin mirar el error, una caída del CRM le diría a todo el
            // mundo que su correo no existe.
            if ($objSCP->lastError !== '') {
                $crmFailed = true;
            }
        }

        if (!$found) {
            if ($crmFailed) {
                $volver('crm');
            }
            sticpa_otp_note_miss();
            // Para devolverle el campo relleno y enseñarle qué escribió. Es lo
            // que tecleó quien lo va a mirar; solo viaja en su sesión.
            $_SESSION['sticpa_email_miss'] = $email;
            $volver('nohay');
        }
    }

    // Recordamos a quién se lo hemos mandado SOLO para poder pre-rellenar la
    // pantalla del código y enseñar el correo enmascarado. No autoriza nada.
    $_SESSION['sticpa_otp_email'] = $email;
    // Se ha entrado por el correo, no por el documento: la pantalla del
    // código vuelve a poder pintar la dirección (la ha escrito quien la
    // está mirando). Sin esto, quedaba pegada la marca de la vía anterior.
    unset($_SESSION['sticpa_otp_via'], $_SESSION['sticpa_email_miss']);

    // `wp_safe_redirect` porque `scp_current_url` viene del cliente y con
    // `wp_redirect` se podía saltar a un host externo (plan 005).
    $args = array('sticpa_code' => '1');
    if (!$allowed) {
        $args['otp_error'] = 'throttled';
    }
    wp_safe_redirect(add_query_arg($args, $returnUrl));
    exit;
}

/**
 * Manda EL correo de acceso: el enlace mágico y el código de 6 cifras, juntos.
 *
 * Estaba escrito dentro del handler del correo y ahora lo comparten las dos
 * puertas —correo y documento—, que es justo lo que hay que compartir: el
 * mensaje que recibe la persona tiene que ser el mismo por las dos, o acabamos
 * con dos correos distintos que envejecen por separado.
 *
 * @param object $contact  entry_list[0] del CRM (con ->id y ->name_value_list).
 * @param string $module   'Contacts' | 'Accounts'.
 * @param string $email    A dónde se manda (el del CRM, no el que se tecleó).
 * @param string $areaUrl  Base ABSOLUTA del área privada, para el enlace.
 * @param array  $contacts Todas las fichas que llevan ese correo (opcional). Con
 *                         más de una, el enlace y el código las llevan todas y
 *                         al entrar se pregunta «¿Quién eres?» (20/12/2026).
 */
function sticpa_send_access_email($contact, $module, $email, $areaUrl, $contacts = null)
{
    // El id (o los ids, separados por comas) a los que da paso este correo.
    $accessId = $contact->id;
    $name = $contact->name_value_list->name->value ?? '';
    if (is_array($contacts) && count($contacts) > 1) {
        $ids = array();
        foreach ($contacts as $c) {
            $ids[] = $c->id;
        }
        $ids = sticpa_contact_ids_split(implode(',', $ids));
        if (count($ids) > 1) {
            $accessId = implode(',', $ids);
            // Varias personas leen este correo: no se saluda a una sola.
            $name = '';
        }
    }

    // El enlace del correo pasa por la ruta puente `/app/acceso`: si quien lo
    // pulsa tiene la app MCM instalada, se abre ahí; si no, WordPress redirige
    // al área privada de siempre. Ver `inc/stic-app-links.php`.
    //
    // Se firma con la caducidad del código para que el correo pueda dar UNA
    // fecha de caducidad y sea verdad para las dos vías.
    $link = sticpa_app_link_url(
        sticpa_generate_magic_link($areaUrl, $module, $accessId, sticpa_otp_ttl())
    );
    $code = sticpa_otp_issue($email, $module, $accessId);

    $portalName = get_option('sticpa_scp_name') ?: __('Tu área privada', 'sticpa');
    $fromEmail = get_option('admin_email');
    $headers = array(
        'Content-Type: text/html; charset=UTF-8',
        'From: ' . $portalName . ' <' . $fromEmail . '>',
        'Reply-To: ' . $portalName . ' <' . $fromEmail . '>',
    );
    // El código va en el ASUNTO (02/10/2026): así se lee en la notificación
    // del móvil sin abrir el correo, y iOS/Android lo ofrecen para pegarlo en
    // el campo (`autocomplete='one-time-code'`). Se ve en la pantalla
    // bloqueada, sí: como en casi todos los servicios, y caduca en minutos.
    $subject = $code !== ''
        ? sprintf(__('%1$s es tu código de acceso a %2$s', 'sticpa'), sticpa_otp_format_code($code), $portalName)
        : sprintf(__('Tu acceso a %s', 'sticpa'), $portalName);
    $body = sticpa_magic_email_html($name, $link, $portalName, $code);

    return wp_mail($email, $subject, $body, $headers);
}

/**
 * Los correos a los que puede ir el acceso de una persona sin correo propio:
 * los de quien la cuida (madre, padre, tutor/a vigentes), **agrupados por
 * dirección** (si dos comparten buzón, es UNA opción con las dos fichas) y
 * como máximo 3. Cada opción lleva las fichas de esas personas, para que quien
 * abra el correo elija con cuál entrar. Solo direcciones válidas.
 *
 * @param object $objSCP  Cliente del CRM.
 * @param object $contact La persona que escribió su documento (sin correo).
 * @return array[] array(array('email' => …, 'tutors' => array(array('id' => …, 'name' => …), …)), …)
 */
function sticpa_tutor_mail_options($objSCP, $contact)
{
    $options = array();
    foreach ((array) $objSCP->getTutorsOfContact($contact->id) as $tutor) {
        $mail = sticpa_otp_normalize_email($tutor->name_value_list->email1->value ?? '');
        if ($mail === '' || !is_email($mail)) {
            continue;
        }
        if (!isset($options[$mail])) {
            if (count($options) >= 3) {
                continue;
            }
            $options[$mail] = array('email' => $mail, 'tutors' => array());
        }
        $options[$mail]['tutors'][] = array(
            'id' => (string) $tutor->id,
            'name' => (string) ($tutor->name_value_list->name->value ?? ''),
        );
    }
    return array_values($options);
}

/**
 * Manda el acceso a UNA de esas direcciones, a la ficha de cada persona que la
 * lleva. Respeta el tope de envíos de esa dirección (pregunta primero y apunta
 * después, como en el resto de puertas). Devuelve false si el tope lo impide.
 *
 * @param array  $option  Una de las de `sticpa_tutor_mail_options`.
 * @param string $areaUrl Base absoluta del área privada.
 */
function sticpa_send_access_to_option($option, $areaUrl)
{
    $mail = (string) ($option['email'] ?? '');
    $contacts = array();
    foreach ((array) ($option['tutors'] ?? array()) as $t) {
        $contacts[] = (object) array(
            'id' => $t['id'],
            'name_value_list' => (object) array('name' => (object) array('value' => $t['name'])),
        );
    }
    if ($mail === '' || !$contacts) {
        return false;
    }
    $permitido = sticpa_otp_send_allowed($mail);
    sticpa_otp_note_send($mail);
    if (!$permitido) {
        return false;
    }
    sticpa_send_access_email($contacts[0], 'Contacts', $mail, $areaUrl, $contacts);
    return true;
}

/**
 * LA OTRA PUERTA: «no sé con qué correo me di de alta».
 *
 * Se escribe el DNI, buscamos a esa persona y le mandamos el acceso al correo
 * que tenemos guardado, diciéndole cuál es **enmascarado** (`dav••@mov•••.com`)
 * para que lo reconozca. El porqué está en `inc/stic-otp.php`.
 *
 * TRES REGLAS QUE NO SE TOCAN:
 *
 *  1. **Esto no abre sesión.** Un DNI no es un secreto —está en cualquier
 *     formulario que hayas firmado—, así que solo sirve para mandar el correo a
 *     donde ya estaba. Quien no tenga acceso a ese buzón, no entra.
 *  2. **El correo completo no viaja al navegador.** Se guarda en la sesión de
 *     PHP y la pantalla del código lo usa desde ahí (por eso se marca
 *     `sticpa_otp_via = dni`: en esa pantalla NO se pinta el campo oculto con
 *     la dirección, que si no bastaría con mirar el código fuente).
 *  3. **Mismo tope que la vía del correo**, por documento y por IP, y se apunta
 *     el intento acierte o falle.
 *
 * Aquí SÍ se contesta con la verdad («no encontramos ese documento»), y es una
 * decisión: para saber si un DNI está dado de alta hay que tener el DNI, que ya
 * es un dato personal de alguien; y sin respuesta clara esta puerta no sirve
 * para lo único que existe, que es sacar a alguien de un atasco. Desde el
 * 31/10/2026 la vía del correo también dice cuando no está, y manda aquí.
 */
add_action('admin_post_sticpa_send_access_dni', 'sticpa_handle_send_access_dni');
add_action('admin_post_nopriv_sticpa_send_access_dni', 'sticpa_handle_send_access_dni');
function sticpa_handle_send_access_dni()
{
    $dni = sticpa_dni_normalize(stripslashes_deep($_REQUEST['sticpa_dni'] ?? ''));
    $returnUrl = sticpa_auth_return_url();

    $volver = function ($error) use ($returnUrl) {
        // A la pantalla del login, no a la del código: aquí todavía no hay nada
        // que comprobar. `wp_safe_redirect` porque la URL viene del cliente.
        wp_safe_redirect(add_query_arg(array('dni_error' => $error), $returnUrl));
        exit;
    };

    if (!sticpa_dni_es_plausible($dni)) {
        $volver('formato');
    }

    // Preguntar primero y apuntar después, como en la vía del correo: al revés,
    // la petición que hace de tope se contaría a sí misma.
    $allowed = sticpa_dni_send_allowed($dni);
    sticpa_dni_note_send($dni);
    if (!$allowed) {
        $volver('throttled');
    }

    $areaUrl = get_option('sticpa_scp_area_url');
    if (empty($areaUrl)) {
        $areaUrl = home_url(strtok($returnUrl, '?'));
    }
    $areaUrl = sticpa_url_with_destination($areaUrl, sticpa_login_destination_args($returnUrl));

    $objSCP = SugarRestApiCall::getObjSCP();
    foreach (sticpa_modules_to_try() as $module) {
        $contact = $objSCP->getContactByDocument($dni, $module);
        if (!$contact) {
            continue;
        }
        $email = sticpa_otp_normalize_email($contact->name_value_list->email1->value ?? '');
        if ($email === '' || !is_email($email)) {
            // Sin correo propio (20/12/2026): lo normal en un hijo, que lo lleva
            // quien lo cuida. Entonces el acceso va al buzón de su madre, padre o
            // tutor/a, y a la ficha DE ELLOS (donde está el selector de hijos),
            // nunca a la del hijo: no se enseña nada que el familiar no viera ya.
            // Lo que ya no podemos resolver solos es que tampoco ellos tengan
            // correo, y hay que decirlo con su nombre: si no, la persona vuelve
            // a intentarlo diez veces.
            $options = $module === 'Contacts' ? sticpa_tutor_mail_options($objSCP, $contact) : array();
            if (!$options) {
                $volver('sincorreo');
            }
            if (count($options) > 1) {
                // Varios correos posibles (madre y padre con buzones distintos):
                // lo decide la persona, viendo los correos TAPADOS. El servidor
                // solo acepta uno de estos (`sticpa_handle_pick_mail`).
                $_SESSION['sticpa_mailpick'] = array(
                    'options' => $options,
                    'areaUrl' => $areaUrl,
                    'exp' => time() + 15 * MINUTE_IN_SECONDS,
                );
                unset($_SESSION['sticpa_email_miss']);
                wp_safe_redirect(add_query_arg(array('sticpa_correo' => '1'), $returnUrl));
                exit;
            }
            if (!sticpa_send_access_to_option($options[0], $areaUrl)) {
                $volver('throttled');
            }
            unset($_SESSION['sticpa_mailpick']);
            $_SESSION['sticpa_otp_email'] = $options[0]['email'];
            $_SESSION['sticpa_otp_via'] = 'dni';
            unset($_SESSION['sticpa_email_miss']);
            wp_safe_redirect(add_query_arg(array('sticpa_code' => '1'), $returnUrl));
            exit;
        }

        sticpa_send_access_email($contact, $module, $email, $areaUrl);

        // Para enmascarar y para verificar el código. No autoriza nada.
        $_SESSION['sticpa_otp_email'] = $email;
        $_SESSION['sticpa_otp_via'] = 'dni';
        // Ya no hay «ese correo no existe» que recordar: se pasó a la otra puerta.
        unset($_SESSION['sticpa_email_miss']);

        wp_safe_redirect(add_query_arg(array('sticpa_code' => '1'), $returnUrl));
        exit;
    }

    $volver('nohay');
}

/**
 * Verifica el código de 6 cifras y, si cuadra, abre sesión igual que haría el
 * enlace mágico (misma sesión, misma duración: no hay accesos de primera y de
 * segunda según por dónde entres).
 */
add_action('admin_post_sticpa_verify_code', 'sticpa_handle_verify_code');
add_action('admin_post_nopriv_sticpa_verify_code', 'sticpa_handle_verify_code');
function sticpa_handle_verify_code()
{
    $returnUrl = sticpa_auth_return_url();

    // El email puede venir del formulario (campo oculto o visible). Es lo que
    // permite pedir el código en el ordenador y teclearlo en la app; no da
    // ninguna ventaja a quien lo manipule, porque el código está guardado por
    // email y el contador de fallos también.
    $email = sanitize_email(stripslashes_deep($_REQUEST['sticpa_otp_email'] ?? ''));
    if (!is_email($email) && !empty($_SESSION['sticpa_otp_email'])) {
        $email = (string) $_SESSION['sticpa_otp_email'];
    }
    $code = sticpa_otp_normalize_code(stripslashes_deep($_REQUEST['sticpa_otp_code'] ?? ''));

    $locked = sticpa_otp_is_locked($email);
    $valid = $locked ? false : sticpa_otp_verify($email, $code);

    if ($valid) {
        list($module, $contactId) = $valid;
        // Varias fichas con ese correo (una familia): primero se elige con cuál.
        $ids = sticpa_contact_ids_split($contactId);
        if (count($ids) > 1) {
            $people = sticpa_choice_store($module, $ids);
            if (count($people) > 1) {
                unset($_SESSION['sticpa_otp_email'], $_SESSION['sticpa_otp_via']);
                wp_safe_redirect(add_query_arg(array('sticpa_quien' => '1'), $returnUrl));
                exit;
            }
            // Si el CRM solo devuelve una, es esa; si ninguna, se cae abajo en el
            // aviso de «no hemos podido cargar tu ficha».
            $contactId = $people ? $people[0]['id'] : '';
        }
        $result = SugarRestApiCall::getObjSCP()->getRecordDetail(
            $contactId,
            $module,
            sticpa_session_select_fields($module)
        );
        if ($contactId !== '' && isset($result->entry_list[0]) && $result->entry_list[0] != null) {
            sticpa_establish_session($result->entry_list[0], $module);
            unset($_SESSION['sticpa_otp_email'], $_SESSION['sticpa_choose']);
            sticpa_redirect_to_area($returnUrl);
        }
        // Código correcto pero el CRM no devuelve la ficha: es un fallo nuestro,
        // no de quien lo teclea. El código ya se ha consumido, así que hay que
        // pedir otro.
        wp_safe_redirect(add_query_arg(array('sticpa_code' => '1', 'otp_error' => 'crm'), $returnUrl));
        exit;
    }

    // Mismo mensaje para código incorrecto, caducado o sin código emitido: a
    // quien teclea no le aporta nada distinguirlos, y a quien prueba, sí.
    wp_safe_redirect(add_query_arg(array(
        'sticpa_code' => '1',
        'otp_error' => $locked || sticpa_otp_is_locked($email) ? 'locked' : 'bad',
    ), $returnUrl));
    exit;
}

/** Entra al área (o a donde iba la persona, EV-8) y corta. */
function sticpa_redirect_to_area($returnUrl)
{
    $areaUrl = get_option('sticpa_scp_area_url');
    wp_safe_redirect(sticpa_url_with_destination(
        $areaUrl ? $areaUrl : strtok($returnUrl, '?'),
        sticpa_login_destination_args($returnUrl)
    ));
    exit;
}

/**
 * «¿A qué correo te lo mando?»: quien escribió el DNI de alguien sin correo
 * propio elige, entre los correos TAPADOS de su familia, a cuál va el acceso.
 * Solo vale una opción de las que guardó la sesión al escribir el DNI
 * (`sticpa_mailpick_pending`): no se puede llamar «en frío» ni mandar a una
 * dirección que no estuviera allí. Esto no abre sesión: sigue haciendo falta el
 * código o el enlace del buzón elegido.
 */
add_action('admin_post_sticpa_pick_mail', 'sticpa_handle_pick_mail');
add_action('admin_post_nopriv_sticpa_pick_mail', 'sticpa_handle_pick_mail');
function sticpa_handle_pick_mail()
{
    $returnUrl = sticpa_auth_return_url();
    $pick = sticpa_mailpick_pending();
    if (!$pick) {
        wp_safe_redirect($returnUrl);
        exit;
    }
    $i = filter_var(stripslashes_deep($_REQUEST['sticpa_mail'] ?? ''), FILTER_VALIDATE_INT);
    if ($i === false || !isset($pick['options'][$i])) {
        wp_safe_redirect(add_query_arg(array('sticpa_correo' => '1'), $returnUrl));
        exit;
    }
    unset($_SESSION['sticpa_mailpick']);
    $option = $pick['options'][$i];
    if (!sticpa_send_access_to_option($option, (string) $pick['areaUrl'])) {
        wp_safe_redirect(add_query_arg(array('dni_error' => 'throttled'), $returnUrl));
        exit;
    }
    $_SESSION['sticpa_otp_email'] = $option['email'];
    $_SESSION['sticpa_otp_via'] = 'dni';
    unset($_SESSION['sticpa_email_miss']);
    wp_safe_redirect(add_query_arg(array('sticpa_code' => '1'), $returnUrl));
    exit;
}

/**
 * «¿Quién eres?»: la persona ya demostró que el buzón es suyo (código o enlace)
 * y elige con cuál de las fichas de ese correo entra. Solo vale una de las que
 * guardó la sesión al verificar (`sticpa_choice_store`): lo que llegue en el
 * formulario no amplía nada.
 */
add_action('admin_post_sticpa_choose_person', 'sticpa_handle_choose_person');
add_action('admin_post_nopriv_sticpa_choose_person', 'sticpa_handle_choose_person');
function sticpa_handle_choose_person()
{
    $returnUrl = sticpa_auth_return_url();
    $choice = sticpa_choice_pending();
    if (!$choice) {
        // Caducó o no hay: de vuelta al login, a pedir el acceso otra vez.
        wp_safe_redirect($returnUrl);
        exit;
    }
    $wanted = preg_replace('/[^A-Za-z0-9\-]/', '', (string) stripslashes_deep($_REQUEST['sticpa_person'] ?? ''));
    $ok = false;
    foreach ($choice['people'] as $p) {
        if ($p['id'] === $wanted && $wanted !== '') {
            $ok = true;
        }
    }
    if (!$ok) {
        wp_safe_redirect(add_query_arg(array('sticpa_quien' => '1'), $returnUrl));
        exit;
    }

    $module = $choice['module'];
    $result = SugarRestApiCall::getObjSCP()->getRecordDetail($wanted, $module, sticpa_session_select_fields($module));
    if (isset($result->entry_list[0]) && $result->entry_list[0] != null) {
        // Nada de la identidad anterior (si la había) pasa a la nueva.
        sticpa_clear_identity_session();
        sticpa_establish_session($result->entry_list[0], $module);
        unset($_SESSION['sticpa_choose'], $_SESSION['sticpa_otp_email'], $_SESSION['sticpa_otp_via']);
        sticpa_redirect_to_area($returnUrl);
    }
    unset($_SESSION['sticpa_choose']);
    wp_safe_redirect(add_query_arg(array('sticpa_code' => '1', 'otp_error' => 'crm'), $returnUrl));
    exit;
}

/**
 * URL de la pantalla de acceso a la que vuelven los handlers. Sale del campo
 * `scp_current_url` del formulario, así que se limpia: se conserva la RUTA y,
 * de la query, solo el destino saneado (sticpa_login_destination_args()).
 * Cualquier host, esquema u otro parámetro que venga del cliente se descarta,
 * que es justo por donde se colaba el open redirect.
 */
function sticpa_auth_return_url()
{
    $raw = (string) ($_REQUEST['scp_current_url'] ?? '');
    $path = parse_url(stripslashes($raw), PHP_URL_PATH);
    if (!is_string($path) || $path === '' || $path[0] !== '/') {
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    }
    if (!is_string($path) || $path === '' || $path[0] !== '/') {
        $path = '/';
    }
    // De la query solo se queda el DESTINO, saneado (TODO EV-8): a qué página
    // del área iba quien está entrando. Nada de hosts ni de URLs.
    return sticpa_url_with_destination(add_query_arg('stic_auth', '1', $path), sticpa_login_destination_args($raw));
}

/**
 * Action for managing the unsubscriptions of users.
 */
add_action('admin_post_single_stic_unsubscribe', 'prefix_admin_single_stic_unsubscribe'); 
add_action('admin_post_nopriv_single_stic_unsubscribe', 'prefix_admin_single_stic_unsubscribe'); 
function prefix_admin_single_stic_unsubscribe() 

{
    // Sin sesión el id quedaba vacío y set_entry CREABA un contacto nuevo.
    sticpa_require_session();
    // Y desde TU formulario: esto borra tu usuario y tu contraseña, y antes
    // bastaba con que abrieras un enlace ajeno (CSRF).
    if (!sticpa_form_is_genuine('single_stic_unsubscribe')) {
        wp_safe_redirect(sticpa_return_url() . '&msg=error');
        exit;
    }

    ##### customizable data ########################
    $moduleName = getDestinationModule(); // module name where to save/retrieve data
    ################################################

    $objSCP = SugarRestApiCall::getObjSCP();

    $moduleData['id'] = !empty($_SESSION['scp_tutor_user_id']) ? $_SESSION['scp_tutor_user_id'] : $_SESSION['scp_user_id'];
    $moduleData['stic_pa_username_c'] = ''; 
    $moduleData['stic_pa_password_c'] = '';

    $isUpdate = $objSCP->set_entry($moduleName, $moduleData);

    if ($isUpdate != null) {
        $redirect_url = sticpa_return_url() . '&logout=true';
    } else {
        $redirect_url = sticpa_return_url() . '&msg=error';
    }
    wp_safe_redirect($redirect_url);
    exit;
}


/*
 * EL ALTA DE USUARIOS NUEVOS SE HACÍA AQUÍ, Y SE HA QUITADO (10/09/2026).
 * ----------------------------------------------------------------------------
 * Había un `admin_post_nopriv_single_stic_signup` que cogía TODO el $_REQUEST,
 * lo metía en un array y llamaba a `set_entry()` sobre el módulo de destino.
 * Sin nonce, sin comprobar nada y accesible sin haber iniciado sesión: o sea,
 * cualquiera con la URL podía crear registros en el CRM con los campos que
 * quisiera.
 *
 * Y no lo usaba nadie: el formulario que lo llamaba,
 * `pages/single_stic_signup.php`, no se pintaba fuera de sesión (el enlace del
 * login, «¿Aún no tienes acceso?», llevaba a un div vacío). Está archivado en
 * `pages/archivo/` desde el 25/09/2026.
 *
 * Las altas se hacen en la web pública, con el formulario que corresponda a
 * cada caso. La URL está en `sticpa_signup_url()`.
 */

/**
 * Helper function for downloading attached files from the Documents module
 *
 * @param String $documentId
 * @return void
 */
function download_document($documentId) {
    // RENDIMIENTO: soltamos el candado del fichero de sesión antes de hablar con
    // el CRM. PHP lo mantiene bloqueado en exclusiva toda la petición, así que
    // una descarga lenta dejaba en cola CUALQUIER otra petición del mismo
    // usuario (incluida la página que esté cargando en paralelo).
    // A partir de aquí no se escribe en $_SESSION. Esta función NO autoriza:
    // la sesión y la propiedad del documento las comprueba el handler ANTES
    // de llamar aquí (prefix_admin_single_stic_documents).
    if (session_id()) {
        session_write_close();
    }

    $objSCP = SugarRestApiCall::getObjSCP();

    $resultDocument = $objSCP->getRecordDetail($documentId, 'Documents', array('document_revision_id'));

    $documentRevisionId = $resultDocument->entry_list[0]->name_value_list->document_revision_id->value;

    $document = $objSCP->getDocumentRevision($documentRevisionId);
    $fileData = $document->document_revision->file;
    $filename = $document->document_revision->filename;
    // $fileMime = $resultMime->entry_list[0]->name_value_list->file_mime_type->value;

    if (ob_get_level()) {
        ob_end_clean();
    }

    $decodedFileData = base64_decode($fileData);

    header('Expires: 0');
    header('Pragma: public');
    header('Cache-Control: must-revalidate');
    header('Content-Length: ' . strlen($decodedFileData));
    header('Content-Type: application/octet-stream');
    // El nombre viene del CRM y lo escribió quien subió el fichero: sin saltos
    // de línea ni comillas, o podría inyectar cabeceras en la respuesta.
    header('Content-Disposition: attachment; filename="' . sticpa_header_filename($filename) . '"');
    header('X-Content-Type-Options: nosniff');
    echo $decodedFileData;
}

/**
 * Ruta en disco de la miniatura cacheada de la foto de perfil de un contacto.
 * La clave es md5(id) para no exponer el id del CRM en el nombre del archivo.
 * El directorio photo-cache/ puede vaciarse sin riesgo: se regenera solo.
 *
 * @param String $userId
 * @return String
 */
function sticpa_profile_photo_cache_path($userId)
{
    $upload = wp_upload_dir();
    return $upload['basedir'] . '/stic-uploads/photo-cache/' . md5((string) $userId) . '.jpg';
}

/**
 * Endpoint que sirve la foto de perfil como miniatura JPEG cacheada en disco,
 * en lugar de incrustarla como data URI base64 en el HTML de las páginas.
 *
 * Sirve SIEMPRE la foto del usuario EN SESIÓN ($_SESSION['scp_user_id']):
 * el id nunca viene del request.
 */
add_action('admin_post_stic_profile_photo', 'prefix_admin_stic_profile_photo');
add_action('admin_post_nopriv_stic_profile_photo', 'prefix_admin_stic_profile_photo');
function prefix_admin_stic_profile_photo()
{
    if (empty($_SESSION['scp_user_id'])) {
        status_header(403);
        exit;
    }
    $userId = $_SESSION['scp_user_id'];

    // RENDIMIENTO: este endpoint es de SOLO LECTURA y ya tiene lo único que
    // necesita de la sesión, así que suelta el candado del fichero de sesión
    // (PHP lo mantiene en exclusiva hasta el final del script). Sin esto, la
    // foto se ponía a la cola detrás del HTML de la página que la pide —
    // esperaba a que terminaran TODAS sus llamadas al CRM— en vez de cargarse
    // en paralelo. Nada de aquí en adelante escribe en $_SESSION.
    if (session_id()) {
        session_write_close();
    }

    sticpa_serve_contact_photo($userId);
}

/**
 * Sirve la foto de UN contacto como miniatura JPEG cacheada, y termina.
 *
 * Es el cuerpo que antes vivía dentro del endpoint del perfil. Se saca aquí
 * porque «Mis grupos» necesita exactamente lo mismo para otra persona, y
 * duplicar un pipeline con caché en disco, redimensionado y sus tres caminos de
 * fallo es la forma segura de que uno de los dos se quede sin arreglar.
 *
 * OJO: esta función NO autoriza nada. Quien la llama tiene que haber decidido
 * ya que ese contacto se le puede enseñar a quien está pidiendo.
 */
function sticpa_serve_contact_photo($userId, $maxAge = DAY_IN_SECONDS)
{
    $cachePath = sticpa_profile_photo_cache_path($userId);
    // Lo que dura en disco una miniatura (16/10/2026: de 24 h a una semana).
    // Una foto de ficha no cambia, y cuando cambia desde el área (subida de
    // foto) se borra a mano. Cada vuelta al CRM es una llamada por cara.
    $ttlDisco = (int) apply_filters('sticpa_photo_disk_ttl', 7 * DAY_IN_SECONDS);
    sticpa_protect_dir(dirname($cachePath));
    // «No tiene foto» también se recuerda: sin esto, una lista con cien
    // chavales sin foto eran cien llamadas al CRM en CADA visita, para
    // contestar cien veces el mismo 404.
    $sinFotoPath = $cachePath . '.none';
    $ttlSinFoto = (int) apply_filters('sticpa_photo_none_ttl', DAY_IN_SECONDS);
    if (!is_file($cachePath) && is_file($sinFotoPath)
        && (time() - (int) filemtime($sinFotoPath)) < $ttlSinFoto) {
        if (ob_get_level()) {
            ob_end_clean();
        }
        status_header(404);
        header('Cache-Control: private, max-age=' . (int) min($ttlSinFoto, DAY_IN_SECONDS));
        exit;
    }

    // Miniatura cacheada y fresca → se sirve directamente, sin CRM.
    if (!is_file($cachePath) || (time() - (int) filemtime($cachePath)) >= $ttlDisco) {
        $objSCP = SugarRestApiCall::getObjSCP();
        $image = $objSCP->get_image(array('id' => $userId, 'field' => 'photo'));
        $binary = !empty($image->image_data->data) ? base64_decode($image->image_data->data) : false;
        if (empty($binary)) {
            // Sin foto en el CRM: el <img> mostrará el placeholder vía onerror.
            // Solo se apunta el «no tiene» si el CRM HA CONTESTADO: un fallo de
            // red no es una ausencia, y recordarlo dejaría a alguien sin cara
            // un día entero.
            if (is_object($image)) {
                $dir = dirname($sinFotoPath);
                if (!is_dir($dir)) {
                    wp_mkdir_p($dir);
                }
                @touch($sinFotoPath);
            }
            status_header(404);
            header('Cache-Control: private, max-age=' . (is_object($image) ? (int) min($ttlSinFoto, DAY_IN_SECONDS) : 0));
            exit;
        }
        @unlink($sinFotoPath);

        $cacheDir = dirname($cachePath);
        if (!is_dir($cacheDir)) {
            wp_mkdir_p($cacheDir);
        }
        sticpa_protect_dir($cacheDir);

        // wp_get_image_editor() necesita un archivo de origen en disco.
        $tmpPath = $cachePath . '.tmp';
        if (file_put_contents($tmpPath, $binary) === false) {
            status_header(500);
            exit;
        }

        $resized = false;
        $editor = wp_get_image_editor($tmpPath);
        if (!is_wp_error($editor)) {
            $editor->resize(400, 400, true);
            $editor->set_quality(82);
            $saved = $editor->save($cachePath, 'image/jpeg');
            $resized = !is_wp_error($saved);
        }
        if ($resized) {
            @unlink($tmpPath);
        } else {
            // Fallback integrado (STOP del plan resuelto por diseño): si el
            // hosting no tiene GD/Imagick (WP_Error) o el guardado falla, se
            // cachea y sirve el binario ORIGINAL sin redimensionar. Se pierde
            // la reducción a 400×400, pero la página deja igualmente de
            // incrustar base64 y las siguientes peticiones salen de disco.
            if (!@rename($tmpPath, $cachePath)) {
                @copy($tmpPath, $cachePath);
                @unlink($tmpPath);
            }
        }
        if (!is_file($cachePath)) {
            status_header(500);
            exit;
        }
    }

    if (ob_get_level()) {
        ob_end_clean();
    }
    header('Content-Type: image/jpeg');
    header('Cache-Control: private, max-age=' . max(0, (int) $maxAge));
    header('Content-Length: ' . filesize($cachePath));
    readfile($cachePath);
    exit;
}

/**
 * La foto de OTRA persona: la de un chaval o un monitor de tu delegación.
 *
 * LA AUTORIZACIÓN ES LO ÚNICO QUE IMPORTA AQUÍ, así que va explícita y en
 * primer lugar. El endpoint del perfil no acepta un id del request a propósito
 * («el id nunca viene del request»); este SÍ lo acepta, y por eso tiene que
 * ganarse el derecho a hacerlo:
 *
 *  1. Quien pide tiene que ser MONITOR y estar mirando sus propias pantallas
 *     (un familiar viendo la ficha de su hijo no navega fichas de nadie).
 *  2. La persona pedida tiene que salir en el mapa de relaciones de SU
 *     delegación. Es el mismo alcance que ya decide qué fichas puede abrir:
 *     esto no enseña a nadie a quien no pudiera ver ya entero.
 *
 * El mapa está cacheado, así que la comprobación no cuesta ninguna llamada al
 * CRM. Y si el id no está, se contesta 403 y no 404: un 404 diría «esa persona
 * no tiene foto», que es contar algo de alguien que no te toca.
 */
add_action('admin_post_stic_pl_photo', 'sticpa_pl_photo_endpoint');
add_action('admin_post_nopriv_stic_pl_photo', 'sticpa_pl_photo_endpoint');
function sticpa_pl_photo_endpoint()
{
    if (empty($_SESSION['scp_user_id'])) {
        status_header(403);
        exit;
    }
    $role = function_exists('sticpa_get_comunica_role') ? sticpa_get_comunica_role() : '';
    $audience = function_exists('sticpa_profile_audience') ? sticpa_profile_audience() : '';
    if ($role !== 'monitor' || $audience === 'participante') {
        status_header(403);
        exit;
    }

    $id = isset($_REQUEST['persona']) ? sticpa_pl_safe_id($_REQUEST['persona']) : '';
    if ($id === '') {
        status_header(400);
        exit;
    }

    $objSCP = SugarRestApiCall::getObjSCP();
    if (!sticpa_pl_persona_de_mi_delegacion($objSCP, $id)) {
        status_header(403);
        exit;
    }

    // A partir de aquí no se escribe en la sesión: se suelta el candado para que
    // las fotos de una lista se descarguen en paralelo y no en fila detrás del
    // HTML de la página que las pide (la misma razón que en el endpoint del
    // perfil, y aquí pesa más porque son varias).
    if (session_id()) {
        session_write_close();
    }

    /* UNA URL VERSIONADA SE CACHEA UN AÑO (16/10/2026). Las listas piden la
     * foto con `v=` (sale del nombre del archivo de la foto en el CRM, que
     * viaja gratis en el mapa de relaciones): si la foto cambia, cambia la URL.
     * Así el móvil no vuelve a preguntar nunca por una cara que ya tiene —el
     * service worker la guarda además, a nombre del usuario—. Sin `v=`, el día
     * de siempre. */
    $versionada = isset($_REQUEST['v']) && preg_match('/^[a-f0-9]{6,32}$/', (string) $_REQUEST['v']);
    sticpa_serve_contact_photo($id, $versionada ? YEAR_IN_SECONDS : DAY_IN_SECONDS);
}

/**
 * LA SALUD DE UN CHAVAL, PARA EL GLOBO de la pastilla «Alergia o tratamiento»
 * (Grupos y fichas, 16/10/2026).
 *
 * El texto de salud no va en el HTML de las listas —se guardan en el móvil
 * para usarlas sin cobertura—, así que el globo lo pide aquí al tocarlo. Y por
 * eso esto contesta `no-store`: ni el navegador ni el service worker se lo
 * quedan (el service worker solo guarda pantallas y fotos versionadas).
 *
 * La autorización, la MISMA que la de las fotos: sesión, monitor mirando sus
 * pantallas, y la persona en el mapa de relaciones de su delegación. Respeta
 * además el permiso de datos de salud: con `ajmcm_datossalud_c` a «0» no se
 * dice nada, igual que la pastilla no sale.
 *
 * Cuesta una llamada como mucho: la ficha está cacheada en el servidor
 * (`sticpa_pl_ficha()`), y si alguien ya la abrió hoy, cero.
 */
add_action('admin_post_stic_pl_salud', 'sticpa_pl_salud_endpoint');
add_action('admin_post_nopriv_stic_pl_salud', 'sticpa_pl_salud_endpoint');
function sticpa_pl_salud_endpoint()
{
    if (empty($_SESSION['scp_user_id'])) {
        status_header(403);
        exit;
    }
    list($objSCP, $id) = sticpa_pl_globo_persona();
    $ficha = sticpa_pl_ficha($objSCP, $id);
    if ($ficha === null) {
        wp_send_json_error(array('msg' => __('No se han podido cargar los datos.', 'sticpa')), 502);
    }
    $items = array();
    if (trim((string) $ficha['ajmcm_datossalud_c']) !== '0') {
        $campos = array(
            'ajmcm_descripcion_allergies__c' => __('Alergias', 'sticpa'),
            'ajmcm_descripcion_intoler_c' => __('Intolerancias', 'sticpa'),
            'ajmcm_descripcion_tratam_c' => __('Tratamientos', 'sticpa'),
            'ajmcm_descripcion_enfermed_c' => __('Enfermedades', 'sticpa'),
            'ajmcm_descripcion_otros_c' => __('Otras patologías', 'sticpa'),
        );
        foreach ($campos as $campo => $label) {
            $texto = isset($ficha[$campo]) ? trim((string) $ficha[$campo]) : '';
            if ($texto !== '') {
                $items[] = array('label' => $label, 'text' => $texto);
            }
        }
    }
    // Tiene algo y no se puede ver: se dice, en vez de «sin detalle».
    $ocultos = array_intersect(array('allergies', 'treatments', 'conditions'), sticpa_pl_ocultos($ficha));
    $nota = '';
    if (!empty($ocultos)) {
        $nota = empty($items)
            ? __('Tu delegación no te enseña el detalle. Pregunta a quien lleva su grupo.', 'sticpa')
            : sticpa_pl_oculto_texto(array('_oculto' => implode(',', $ocultos)));
    }
    wp_send_json_success(array('name' => $ficha['name'], 'items' => $items, 'nota' => $nota));
}

/**
 * LA TARJETA DE UN MONITOR/A, para el mismo globo: sus grupos y lo que la
 * delegación deje ver de su contacto y sus alergias. La lee el middleware, que
 * aplica la matriz; no hay vuelta por la API.
 */
add_action('admin_post_stic_pl_tarjeta', 'sticpa_pl_tarjeta_endpoint');
add_action('admin_post_nopriv_stic_pl_tarjeta', 'sticpa_pl_tarjeta_endpoint');
function sticpa_pl_tarjeta_endpoint()
{
    if (empty($_SESSION['scp_user_id'])) {
        status_header(403);
        exit;
    }
    list($objSCP, $id) = sticpa_pl_globo_persona();
    $tarjeta = sticpa_pl_tarjeta($objSCP, $id);
    if ($tarjeta === null) {
        wp_send_json_error(array('msg' => __('No se ha podido cargar.', 'sticpa')), 502);
    }
    wp_send_json_success($tarjeta);
}

/**
 * La puerta de los dos globos, con la sesión ya comprobada: monitor mirando sus
 * pantallas y persona de su delegación. Contesta `no-store`. Devuelve `array($objSCP, $id)` o corta.
 */
function sticpa_pl_globo_persona()
{
    nocache_headers();
    header('Cache-Control: no-store, private, max-age=0');
    $role = function_exists('sticpa_get_comunica_role') ? sticpa_get_comunica_role() : '';
    $audience = function_exists('sticpa_profile_audience') ? sticpa_profile_audience() : '';
    if ($role !== 'monitor' || $audience === 'participante') {
        status_header(403);
        exit;
    }
    $id = isset($_REQUEST['persona']) ? sticpa_pl_safe_id($_REQUEST['persona']) : '';
    if ($id === '') {
        status_header(400);
        exit;
    }
    $objSCP = SugarRestApiCall::getObjSCP();
    if (!sticpa_pl_persona_de_mi_delegacion($objSCP, $id)) {
        status_header(403);
        exit;
    }
    if (session_id()) {
        session_write_close();
    }
    return array($objSCP, $id);
}

/**
 * This helper function is used to upload files to a file field of a record
 *
 * @param String $fieldName
 * @param String $moduleName
 * @param String $id
 * @return void
 */
function upload_file_to_record($fieldName, $moduleName, $id) {
    if(isset($_FILES[$fieldName]['name']) && !empty($_FILES[$fieldName]['name'])) {
        define('KB', 1024);
        define('MB', 1048576);
        define('GB', 1073741824);
        define('TB', 1099511627776);
        if ($_FILES[$fieldName]['size'] > 6*MB) {
            return sticpa_return_url() . '&msg=error_size';
        } else {
            $fileName = $_FILES[$fieldName]['name'];
            $tmpName  = $_FILES[$fieldName]['tmp_name'];
            $contents = file_get_contents($tmpName);
            $supported_types = array('image/gif', 'image/png', 'image/jpg', 'image/jpeg', 'image/svg');
            $arr_file_type = wp_check_filetype(basename($fileName));
            $uploaded_type = $arr_file_type['type'];

            if(in_array($uploaded_type, $supported_types)) {
                $contactData = array(
                    'id' => $id,
                    'module' => $moduleName,
                    'field' => $fieldName,
                    'file' => base64_encode($contents),
                    'filename' => $fileName,
                );
                $objSCP = SugarRestApiCall::getObjSCP();
                if (!$objSCP->set_image($contactData)) {
                    return sticpa_return_url() . '&msg=error_upload';
                } else {
                    // Foto nueva subida: invalidar la miniatura cacheada del
                    // endpoint stic_profile_photo para que la próxima petición
                    // la regenere. Se invalida la del registro modificado y la
                    // del usuario en sesión (coinciden salvo al editar la ficha
                    // de otro miembro de la organización).
                    if ($fieldName === 'photo') {
                        $staleIds = array_unique(array_filter(array(
                            (string) $id,
                            (string) ($_SESSION['scp_user_id'] ?? ''),
                        )));
                        foreach ($staleIds as $staleId) {
                            @unlink(sticpa_profile_photo_cache_path($staleId));
                            @unlink(sticpa_profile_photo_cache_path($staleId) . '.none');
                        }
                    }
                    return sticpa_return_url() . '&msg=true';
                }
            }
            else {
                return sticpa_return_url() . '&msg=error_type';
            }
        }
    }
}

/* ============================================================================
 *  COMUNICA — Guardado de las páginas de edición por rol (perfil/laico/monitor)
 * ----------------------------------------------------------------------------
 *  Las tres páginas escriben campos del Contacto logueado. La de monitor además
 *  sube certificados (MAT/DAT/Delitos Sexuales/otros) como Documentos del CRM.
 *  Un único handler sirve a las tres: la foto y los certificados solo se
 *  procesan si vienen en la petición.
 * ========================================================================== */
add_action('admin_post_single_stic_comunica_perfil', 'prefix_comunica_save_contact');
add_action('admin_post_nopriv_single_stic_comunica_perfil', 'prefix_comunica_save_contact');
add_action('admin_post_single_stic_comunica_laico', 'prefix_comunica_save_contact');
add_action('admin_post_nopriv_single_stic_comunica_laico', 'prefix_comunica_save_contact');
add_action('admin_post_single_stic_comunica_monitor', 'prefix_comunica_save_contact');
add_action('admin_post_nopriv_single_stic_comunica_monitor', 'prefix_comunica_save_contact');

/**
 * Convierte los campos "solo año" (marcados por el motor de formularios con el
 * hidden stic_year_only_fields[]) de 'AAAA' a la fecha interna 'AAAA-01-01'
 * que espera el CRM. El 1 de enero es un convenio interno: al usuario nunca
 * se le muestra (el motor le enseña solo el año — clave 'yearOnly').
 */
function sticpa_apply_year_only_fields(&$moduleData)
{
    $yearFields = isset($_REQUEST['stic_year_only_fields']) ? (array) $_REQUEST['stic_year_only_fields'] : array();
    foreach ($yearFields as $fieldName) {
        $fieldName = sanitize_key($fieldName);
        if (!isset($moduleData[$fieldName])) {
            continue;
        }
        $year = trim((string) $moduleData[$fieldName]);
        if (preg_match('/^\d{4}$/', $year)) {
            $moduleData[$fieldName] = $year . '-01-01';
        }
    }
    unset($moduleData['stic_year_only_fields']);
}

function prefix_comunica_save_contact()
{
    $objSCP = SugarRestApiCall::getObjSCP();

    // El usuario solo puede editar SU propia ficha: id desde la sesión, nunca del request.
    sticpa_require_session();
    $id = $_SESSION['scp_user_id'];

    // Solo los campos que enseñaba ESTE formulario (perfil, laico o monitor:
    // cada uno firma los suyos). Antes se volcaba todo el request, así que
    // cualquiera podía escribir en su ficha la contraseña, el token de acceso
    // o la delegación.
    $moduleData = sticpa_request_to_module_data((string) ($_REQUEST['action'] ?? ''));
    if ($moduleData === null) {
        wp_safe_redirect(sticpa_return_url() . '&msg=error');
        exit;
    }
    sticpa_apply_year_only_fields($moduleData);
    $moduleData['id'] = $id;

    $isUpdate = $objSCP->set_entry('Contacts', $moduleData);
    $msg = $isUpdate ? 'true' : 'error';

    if ($isUpdate) {
        // Foto de perfil (si se ha subido).
        if (isset($_FILES['photo']) && !empty($_FILES['photo']['name'])) {
            upload_file_to_record('photo', 'Contacts', $id);
        }
        // Certificados de monitor (cada uno opcional).
        $certs = array(
            'mat_file'  => array('label' => 'Título MAT',                  'category' => 'formacion_titulo_mat',   'flag' => 'ajmcm_mat_file_c'),
            'dat_file'  => array('label' => 'Título DAT',                  'category' => 'formacion_titulo_fa',    'flag' => 'ajmcm_dat_file_c'),
            'ds_file'   => array('label' => 'Certificado Delitos Sexuales', 'category' => 'legal_cert_delitos',     'flag' => 'ajmcm_cert_del_sex_c'),
            'form_file' => array('label' => 'Otros certificados',          'category' => 'formacion_titulo_otros', 'flag' => 'ajmcm_cert_files_c'),
        );
        // Los flags de "archivo subido" se acumulan y se guardan en UN solo
        // set_entry al final: antes cada certificado hacía el suyo, así que
        // guardar el perfil con los 4 eran 4 escrituras idénticas al mismo
        // contacto (4 round-trips al CRM) dentro de una petición que el usuario
        // está esperando con el overlay puesto.
        $flagsToSet = array();
        foreach ($certs as $field => $meta) {
            if (isset($_FILES[$field]) && !empty($_FILES[$field]['name'])) {
                $uploaded = comunica_upload_certificate($objSCP, $id, $field, $meta);
                if (!empty($uploaded['flag'])) {
                    $flagsToSet[$uploaded['flag']] = '1';
                }
            }
        }
        if (!empty($flagsToSet)) {
            $objSCP->set_entry('Contacts', array_merge(array('id' => $id), $flagsToSet));
            // El aviso "te falta el certificado" se cachea en sesión: al subirlo
            // hay que recalcularlo (ver sticpa_monitor_ds_pending).
            unset($_SESSION['scp_ds_pending']);
        }
    }

    wp_safe_redirect(sticpa_return_url() . '&msg=' . $msg);
    exit;
}

/**
 * Sube un certificado como Documento del CRM y lo vincula al contacto.
 *
 * NO marca el flag `ajmcm_*_c` del contacto: devuelve cuál hay que marcar para
 * que el llamante los agrupe en un único set_entry (ver prefix_comunica_save_contact).
 *
 * @return array|false array('docId' => id del Documento, 'flag' => campo a marcar)
 *                     o false si no había archivo válido que subir.
 */
function comunica_upload_certificate($objSCP, $contactId, $field, $meta)
{
    // Tamaño y tipo: los mismos que anuncia el campo (PDF, JPG o PNG, 6 MB).
    if (!isset($_FILES[$field]) || !sticpa_upload_is_acceptable($_FILES[$field], array('pdf', 'jpg', 'jpeg', 'png'))) {
        return false;
    }
    $contents = file_get_contents($_FILES[$field]['tmp_name']);
    if ($contents === false) {
        return false;
    }
    $fileName = sticpa_header_filename($_FILES[$field]['name']);

    // 1) Crear el Documento.
    $docId = $objSCP->set_entry('Documents', array(
        'document_name' => $meta['label'] . ' · ' . $fileName,
        'revision'      => '1',
        'status_id'     => 'Active',
        'date_input'    => date('Y-m-d'),
        'category_id'   => $meta['category'],
    ));
    if (!$docId) {
        return false;
    }

    // 2) Vincularlo al contacto.
    $objSCP->set_relationship('Documents', $docId, 'contacts', array($contactId));

    // 3) Subir el contenido como revisión.
    $objSCP->set_document_revision(array(
        'id'       => $docId,
        'file'     => base64_encode($contents),
        'filename' => $fileName,
    ));

    // El flag del contacto lo escribe el llamante, agrupado con los demás.
    return array('docId' => $docId, 'flag' => $meta['flag']);
}

/*
 * EL HANDLER DE «Contactos de la organización» SE HA ARCHIVADO (19/09/2026).
 * Está en inc/archivo/stic-action-modulos-retirados.php, que NO se incluye
 * en ninguna parte. El porqué y cómo se recupera: pages/archivo/README.md.
 */

