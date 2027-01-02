<?php
/**
 * PAGAR CON TARJETA LO QUE SE DEBE (plan 041, 01/10/2026).
 * ----------------------------------------------------------------------------
 * Lo que se debe es un PAGO pendiente: el que el CRM genera solo al crear el
 * compromiso de una inscripción (`pending`, o `not_remitted` si es
 * domiciliación). Pagarlo con transferencia, Bizum o en mano lo marca la
 * delegación; con domiciliación, la remesa.
 *
 * CON TARJETA NO SE PUEDE SALDAR ESE PAGO: en SinergiaCRM el único camino al
 * TPV es su formulario web clásico, y ese formulario SIEMPRE crea un compromiso
 * nuevo (ver el plan 041 §1.1). Así que pagar con tarjeta es SUSTITUIR:
 *
 *   1. El formulario de tarjeta lleva en la descripción una marca firmada con
 *      el id del pago que viene a saldar: `[pago:<id>:<firma>]`.
 *   2. A la vuelta (sticpa_pay_claim()), si el pago con tarjeta está cobrado,
 *      el área le pasa lo del viejo —las inscripciones, el tipo y el nombre—
 *      y CIERRA el viejo: su compromiso con fecha de fin y una nota, y su pago
 *      sin cobrar, anulado. La marca se reescribe para no repetir el trabajo.
 *   3. Si el intento no se termina, a las 24 h se cierra él (decisión D-4 del
 *      plan): un intento abandonado no es una deuda, y dejarlo era ruido en las
 *      listas de la delegación y en «Pagos».
 *
 * UN PAGO A PLAZOS NO SE SUSTITUYE ENTERO (02/01/2027). Si del mismo compromiso
 * cuelgan otros pagos vivos (Comunica Tools, «Partir en plazos»), cerrar el
 * viejo anularía los plazos que faltan. Ahí es al revés: el pago cobrado PASA al
 * compromiso de siempre, en el sitio de su plazo, y se cierra el del formulario
 * de tarjeta (sticpa_pay_substitute_instalment()). Misma regla en el
 * middleware: src/app/card-claim.ts.
 *
 * VARIOS PLAZOS DE UNA VEZ («pagar todo junto», propietario, 02/01/2027): la
 * descripción lleva la marca de cada uno. El banco hace UN cobro, así que pasa
 * entero al sitio del primero y se anulan los que cubre; repartirlo en varios
 * pagos sería apuntar cobros que el banco no ha hecho.
 *
 * Nada se borra si hay dinero cobrado. Lo único que puede borrarse es el pago
 * SIN COBRAR de un compromiso sustituido, y solo si el CRM no tiene un estado
 * de «anulado» al que pasarlo (sticpa_pay_cancel_status()).
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Horas que se espera a un intento de tarjeta antes de darlo por abandonado. */
function sticpa_pay_abandon_hours()
{
    return (int) apply_filters('sticpa_pay_abandon_hours', 24);
}

/**
 * La marca firmada de un pago: `[pago:<id>:<firma>]`. Firmada por lo mismo que
 * la de la inscripción: el formulario web del CRM está abierto a internet.
 */
function sticpa_pay_marker($paymentId)
{
    $paymentId = strtolower(trim((string) $paymentId));
    if (!preg_match('/^[0-9a-f-]{36}$/', $paymentId) || !function_exists('sticpa_form_secret')) {
        return '';
    }
    $firma = substr(hash_hmac('sha256', 'pago|' . $paymentId, sticpa_form_secret()), 0, 16);
    return '[pago:' . $paymentId . ':' . $firma . ']';
}

/** Los pagos que salda un cobro con tarjeta, según las marcas bien firmadas de su descripción. */
function sticpa_pay_marked_ids($desc)
{
    $ids = array();
    preg_match_all('/\[pago:([0-9a-f-]{36}):[0-9a-f]{16}\]/', (string) $desc, $m);
    foreach ($m[1] as $i => $id) {
        if (hash_equals(sticpa_pay_marker($id), $m[0][$i])) {
            $ids[$id] = $id;
        }
    }
    return array_values($ids);
}

/**
 * ¿Se puede pagar con tarjeta este pago? Si está pendiente (y no es una
 * domiciliación, que la cobra la remesa) o si no se pudo cobrar (rechazado,
 * devuelto). Lo cobrado, lo que va a remesa y lo ANULADO, no: un plazo que ya se
 * pagó con tarjeta se queda anulado en su compromiso, y ofrecerlo cobraría dos veces.
 */
function sticpa_pay_is_payable($status, $method)
{
    $status = strtolower(trim((string) $status));
    if (sticpa_pay_is_cancelled($status)) {
        return false;
    }
    $tone = function_exists('sticpa_record_status_tone') ? sticpa_record_status_tone($status) : '';
    if ($tone === 'danger') {
        return true;
    }
    return $status === 'pending' && strtolower(trim((string) $method)) !== 'direct_debit';
}

/** ¿Está anulado? Su tono es el de un fallo (`danger`), pero no se debe. */
function sticpa_pay_is_cancelled($status)
{
    return (bool) preg_match('/cancel|anulad/i', (string) $status);
}

/** Campos que se leen de un pago para pagarlo. */
function sticpa_pay_fields()
{
    return array('id', 'name', 'amount', 'status', 'payment_method', 'payment_type', 'payment_date',
        'assigned_user_id', 'banking_concept', 'stic_paymebfe2itments_ida');
}

/**
 * EL COMPROMISO DEL QUE CUELGA UN PAGO.
 *
 * ⚠️ Por la API v4.1 el campo plano `stic_paymebfe2itments_ida` de un pago
 * llega VACÍO (visto el 02/10/2026: el MCP sí lo da, el área no). Fiarse de él
 * dejó sin cerrar el compromiso viejo al pagar con tarjeta: el pendiente seguía
 * vivo al lado del pagado. Si no viene, se pregunta por la relación, que sí
 * funciona desde los dos lados.
 */
function sticpa_payment_commitment_id($objSCP, $paymentId, $nvl = null)
{
    $plano = $nvl ? trim((string) ($nvl->stic_paymebfe2itments_ida->value ?? '')) : '';
    if ($plano !== '' || $objSCP === null || trim((string) $paymentId) === '') {
        return $plano;
    }
    $rows = $objSCP->getRelatedElementsForLoggedUser(array(
        'module_name' => 'stic_Payments',
        'module_id' => (string) $paymentId,
        'link_field_name' => 'stic_payments_stic_payment_commitments',
        'related_fields' => array('id'),
        'related_module_link_name_to_fields_array' => array(),
        'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 1,
    ));
    foreach ((is_array($rows) ? $rows : array()) as $row) {
        $id = (string) ($row->id ?? ($row->name_value_list->id->value ?? ''));
        if ($id !== '') {
            return $id;
        }
    }
    return '';
}

/**
 * ¿Un concepto que no dice de qué es? Vacío, o el nombre del medio de pago:
 * el FWA no rellena el concepto, y entonces lo único que había era
 * «Tarjeta (vía Redsys)», que acabó hasta en el TPV (02/10/2026).
 */
function sticpa_concept_is_blank($concepto)
{
    $concepto = trim(html_entity_decode((string) $concepto, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    return $concepto === ''
        || (bool) preg_match('/^(tarjeta|bizum|transferencia|domiciliaci[oó]n|efectivo|paypal|stripe|especie)\b[^|]*$/iu', $concepto);
}

/**
 * De qué es un compromiso que no lo dice: el evento de su inscripción. Del
 * nombre de la inscripción («David Soler - LC | Foro…») si el campo plano del
 * evento no llega.
 *
 * @param array $regRows Inscripciones ya leídas (si no, se piden).
 */
function sticpa_commitment_event_concept($objSCP, $commitmentId, $regRows = null)
{
    if ($regRows === null) {
        $regRows = $objSCP->getRelatedElementsForLoggedUser(array(
            'module_name' => 'stic_Payment_Commitments',
            'module_id' => (string) $commitmentId,
            'link_field_name' => 'stic_payment_commitments_stic_registrations',
            'related_fields' => array('id', 'name', 'stic_registrations_stic_events_name'),
            'related_module_link_name_to_fields_array' => array(),
            'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 0,
        ));
    }
    foreach ((is_array($regRows) ? $regRows : array()) as $row) {
        $nvl = $row->name_value_list ?? null;
        $evento = trim((string) ($nvl->stic_registrations_stic_events_name->value ?? ''));
        if ($evento === '' && function_exists('sticpa_payment_concept')) {
            $nombre = (string) ($nvl->name->value ?? '');
            $evento = strpos($nombre, '|') !== false ? sticpa_payment_concept($nombre)['title'] : '';
        }
        if ($evento !== '') {
            $evento = html_entity_decode($evento, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return function_exists('mb_substr') ? mb_substr($evento, 0, 140, 'UTF-8') : substr($evento, 0, 140);
        }
    }
    return '';
}

/**
 * El pago, su compromiso y las inscripciones del compromiso: todo lo que hace
 * falta para cobrarlo con tarjeta y, a la vuelta, para sustituirlo.
 *
 * @return array|null null si el pago no existe.
 */
function sticpa_pay_context($objSCP, $paymentId)
{
    $detail = $objSCP->getRecordDetail((string) $paymentId, 'stic_Payments', sticpa_pay_fields());
    $nvl = $detail->entry_list[0]->name_value_list ?? null;
    if (!$nvl) {
        return null;
    }
    $val = function ($o, $f) {
        return isset($o->$f->value) ? trim((string) $o->$f->value) : '';
    };
    $pcId = sticpa_payment_commitment_id($objSCP, $paymentId, $nvl);
    $pc = null;
    $regs = array();
    $regRows = array();
    if ($pcId !== '') {
        $pcDetail = $objSCP->getRecordDetail($pcId, 'stic_Payment_Commitments',
            array('id', 'name', 'banking_concept', 'description', 'end_date', 'payment_type', 'assigned_user_id'));
        $pc = $pcDetail->entry_list[0]->name_value_list ?? null;
        $rows = $objSCP->getRelatedElementsForLoggedUser(array(
            'module_name' => 'stic_Payment_Commitments',
            'module_id' => $pcId,
            'link_field_name' => 'stic_payment_commitments_stic_registrations',
            'related_fields' => array('id', 'name', 'stic_registrations_stic_events_name'),
            'related_module_link_name_to_fields_array' => array(),
            'deleted' => 0, 'order_by' => '', 'offset' => '', 'limit' => 0,
        ));
        $regRows = is_array($rows) ? $rows : array();
        foreach ((array) $rows as $row) {
            $rid = (string) ($row->id ?? ($row->name_value_list->id->value ?? ''));
            if ($rid !== '') {
                $regs[] = $rid;
            }
        }
    }
    // DE QUÉ ES: el concepto del compromiso o del pago si dicen algo; si no,
    // el evento de su inscripción; y solo al final, lo que se saque del nombre.
    $concepto = $pc ? $val($pc, 'banking_concept') : '';
    if (sticpa_concept_is_blank($concepto)) {
        $concepto = $val($nvl, 'banking_concept');
    }
    if (sticpa_concept_is_blank($concepto) && $pcId !== '') {
        $concepto = sticpa_commitment_event_concept($objSCP, $pcId, $regRows);
    }
    if (sticpa_concept_is_blank($concepto) && function_exists('sticpa_payment_concept')) {
        $concepto = sticpa_payment_concept($val($nvl, 'name'))['title'];
    }
    return array(
        'id'            => (string) $paymentId,
        'amount'        => $val($nvl, 'amount'),
        'status'        => $val($nvl, 'status'),
        'method'        => $val($nvl, 'payment_method'),
        'type'          => $val($nvl, 'payment_type'),
        'assigned'      => $val($nvl, 'assigned_user_id') !== '' ? $val($nvl, 'assigned_user_id') : ($pc ? $val($pc, 'assigned_user_id') : ''),
        'concept'       => $concepto,
        'commitment_id' => $pcId,
        'commitment'    => $pc,
        'registrations' => $regs,
    );
}

/**
 * La clave de «anulado» del desplegable de estado de Pagos, si el CRM tiene
 * una. Se busca en la definición del CRM (no se inventa: la API no valida los
 * desplegables). '' si no hay ninguna.
 */
function sticpa_pay_cancel_status($objSCP)
{
    if (!function_exists('sticpa_cached_field_definition') || !function_exists('sticpa_crm_enum_options')) {
        return '';
    }
    $opts = sticpa_crm_enum_options(sticpa_cached_field_definition($objSCP, 'stic_Payments', array('status')), 'status');
    foreach ($opts as $key => $label) {
        if (preg_match('/cancel|anulad/i', $key . ' ' . $label)) {
            return (string) $key;
        }
    }
    return '';
}

/**
 * Cierra un compromiso: fecha de fin hoy, inactivo y una nota que dice por
 * qué. Sus pagos SIN COBRAR pasan a «anulado» (o, si el CRM no tiene ese
 * estado, se borran: no hay dinero en ellos). Los cobrados no se tocan.
 *
 * @param string|array $de,$a Si vienen, en la descripción se cambia cada marca
 *                      $de por su $a (para que no se vuelva a reclamar).
 */
function sticpa_pay_close_commitment($objSCP, $commitmentId, $nota, $de = '', $a = '')
{
    $detail = $objSCP->getRecordDetail((string) $commitmentId, 'stic_Payment_Commitments', array('id', 'description'));
    $desc = trim((string) ($detail->entry_list[0]->name_value_list->description->value ?? ''));
    if (!empty($de)) {
        $desc = str_replace($de, $a, $desc);
    }
    $desc .= ($desc !== '' ? "\n" : '') . $nota;
    $objSCP->set_entry('stic_Payment_Commitments', array(
        'id' => (string) $commitmentId,
        'end_date' => date('Y-m-d'),
        'active' => 0,
        'description' => $desc,
    ));

    $anulado = sticpa_pay_cancel_status($objSCP);
    foreach (sticpa_commitment_payments($objSCP, $commitmentId) as $row) {
        $pid = (string) ($row->id ?? ($row->name_value_list->id->value ?? ''));
        $status = (string) ($row->name_value_list->status->value ?? '');
        // Solo lo que estaba ESPERANDO cobrarse. Lo cobrado no se toca, y un
        // devuelto o rechazado se queda como está: es un hecho del banco.
        if ($pid === '' || !in_array($status, array('pending', 'not_remitted'), true)) {
            continue;
        }
        $objSCP->set_entry('stic_Payments', $anulado !== ''
            ? array('id' => $pid, 'status' => $anulado)
            : array('id' => $pid, 'deleted' => 1));
    }
}

/** ¿Un intento de tarjeta lleva más de sticpa_pay_abandon_hours() sin cobrarse? */
function sticpa_pay_is_stale($dateEntered)
{
    $dateEntered = trim((string) $dateEntered);
    if ($dateEntered === '') {
        return false;
    }
    // La API v4.1 da las fechas en UTC y sin zona.
    $ts = strtotime($dateEntered . ' UTC');
    return $ts !== false && (time() - $ts) > sticpa_pay_abandon_hours() * 3600;
}

/**
 * A LA VUELTA DEL TPV: busca el pago con tarjeta que viene a saldar
 * $paymentId y, si está cobrado, hace la sustitución. Si es un intento
 * abandonado, lo cierra.
 *
 * @return string 'pagado' si se ha sustituido, 'abandonado' si se cerró un
 *                intento, '' si no había nada.
 */
function sticpa_pay_claim($objSCP, $paymentId)
{
    $marca = sticpa_pay_marker($paymentId);
    if ($objSCP === null || $marca === '') {
        return '';
    }
    // La marca solo lleva hexadecimales, guiones, dos puntos y corchetes:
    // nada que escapar en un LIKE.
    $rows = $objSCP->getRecordsModule('stic_Payment_Commitments',
        "stic_payment_commitments.description LIKE '%" . $marca . "%'",
        array('id', 'name', 'payment_type', 'date_entered', 'description'));
    $hecho = '';
    foreach ((array) $rows as $row) {
        $nvl = $row->name_value_list ?? null;
        $cid = (string) ($row->id ?? ($nvl->id->value ?? ''));
        if ($cid === '') {
            continue;
        }
        $juntos = array_values(array_unique(array_merge(array(strtolower((string) $paymentId)),
            sticpa_pay_marked_ids(html_entity_decode((string) ($nvl->description->value ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')))));
        $pagos = sticpa_commitment_payments($objSCP, $cid);
        $cobrado = false;
        foreach ($pagos as $p) {
            $cobrado = $cobrado || (string) ($p->name_value_list->status->value ?? '') === 'paid';
        }

        if (!$cobrado) {
            if (sticpa_pay_is_stale($nvl->date_entered->value ?? '')) {
                sticpa_pay_close_commitment($objSCP, $cid,
                    sprintf('Intento de pago con tarjeta sin terminar: cerrado por el área privada el %s.', date('d/m/Y')),
                    array_map('sticpa_pay_marker', $juntos), array_map(function ($id) { return '[abandonado:' . $id . ']'; }, $juntos));
                $hecho = $hecho ?: 'abandonado';
            }
            continue;
        }

        // COBRADO: el nuevo hereda lo del viejo y el viejo se cierra.
        sticpa_pay_substitute($objSCP, $cid, $nvl, $pagos, $paymentId, $marca, $juntos);
        $hecho = 'pagado';
    }
    return $hecho;
}

/**
 * ¿Es $paymentId un plazo? Lo es si en su compromiso hay otro pago vivo:
 * pendiente o ya cobrado. Lo anulado, devuelto o rechazado no cuenta.
 *
 * @param array $pagos sticpa_commitment_payments() de su compromiso.
 */
function sticpa_pay_is_instalment($pagos, $paymentId)
{
    foreach ((array) $pagos as $row) {
        $id = strtolower((string) ($row->id ?? ($row->name_value_list->id->value ?? '')));
        $status = (string) ($row->name_value_list->status->value ?? '');
        if ($id !== '' && $id !== strtolower((string) $paymentId) && $status !== ''
            && sticpa_record_status_tone($status) !== 'danger') {
            return true;
        }
    }
    return false;
}

/**
 * UN PLAZO PAGADO CON TARJETA: lo cobrado pasa al compromiso de siempre, en el
 * sitio del plazo $paymentId, y los demás plazos no se tocan.
 *
 * El orden importa, porque el CRM puede cortarse a medias: primero se anula el
 * plazo (así no se ofrece pagarlo dos veces), luego se mueve el pago cobrado y,
 * solo cuando se ve en su sitio, se cierra el compromiso de la tarjeta y se
 * reescribe la marca. Si algo falla antes, la marca sigue viva y se termina en
 * la siguiente vuelta o por la noche.
 *
 * @param array $juntos Todos los plazos que se han pagado de una vez, $paymentId incluido. El cobro ocupa el sitio
 *                      del que vencía antes. Un plazo que lo cobrado no llega a cubrir se queda pendiente.
 */
function sticpa_pay_substitute_instalment($objSCP, $cid, $nvl, $pagos, $paymentId, $marca, $ctx, $delViejo, array $juntos = array())
{
    $viejo = (string) $ctx['commitment_id'];
    $tipo = (string) ($ctx['type'] ?? '');
    sticpa_card_commitment_as_service($objSCP, $cid, (string) ($nvl->name->value ?? ''),
        (string) ($nvl->payment_type->value ?? ''), $pagos, $tipo !== '' && $tipo !== 'donation' ? $tipo : null);

    $pagado = 0.0;
    foreach ($pagos as $p) {
        $pagado += (string) ($p->name_value_list->status->value ?? '') === 'paid' ? (float) ($p->name_value_list->amount->value ?? 0) : 0;
    }
    // Los que se pagan, por orden de fecha: id => importe, estado y marca de plazo.
    $suyos = array();
    foreach ($delViejo as $row) {
        $n = $row->name_value_list ?? null;
        $id = strtolower((string) ($row->id ?? ($n->id->value ?? '')));
        if ($id === strtolower((string) $paymentId) || in_array($id, $juntos, true)) {
            $suyos[] = array('id' => $id, 'fecha' => (string) ($n->payment_date->value ?? ''), 'importe' => (float) ($n->amount->value ?? 0),
                'status' => (string) ($n->status->value ?? ''),
                'plazo' => preg_match('/\[plazo:[^\]\s]+\]/', (string) ($n->description->value ?? ''), $m) ? ' ' . $m[0] : '');
        }
    }
    usort($suyos, function ($a, $b) {
        return $a['fecha'] <=> $b['fecha'];
    });
    $varios = count($suyos) > 1;
    // Comunica Tools reconoce cada plazo por su marca: el pago la hereda.
    $plazo = $suyos[0]['plazo'] ?? '';
    $anulado = sticpa_pay_cancel_status($objSCP) ?: 'cancelled';
    if (!$varios) {
        // Aquí el plazo nunca se borra: si falta la clave en el desplegable, la que usa Comunica Tools.
        $objSCP->set_entry('stic_Payments', array('id' => (string) $paymentId, 'status' => $anulado));
    }
    $resta = $pagado;
    foreach ($varios ? $suyos : array() as $x) {
        if ($x['status'] === 'paid') {
            continue;
        }
        if ($x['importe'] > $resta + 0.005) {
            break;
        }
        // Uno ya anulado es de una vuelta que se cortó: también lo cubre este cobro.
        $resta -= $x['importe'];
        if (!sticpa_pay_is_cancelled($x['status'])) {
            $objSCP->set_entry('stic_Payments', array('id' => $x['id'], 'status' => $anulado));
        }
    }

    $concepto = (string) ($ctx['concept'] ?? '');
    $mover = array();
    foreach ($pagos as $p) {
        $n = $p->name_value_list ?? null;
        $pid = (string) ($p->id ?? ($n->id->value ?? ''));
        if ($pid === '' || (string) ($n->status->value ?? '') !== 'paid') {
            continue;
        }
        $mover[] = $pid;
        $datos = array('id' => $pid, 'description' => sprintf('%s con tarjeta (compromiso %s). En el sitio de%s.%s', $varios ? 'Varios plazos pagados de una vez' : 'Plazo pagado', $cid,
            $varios ? ' los pagos ' . implode(', ', array_column($suyos, 'id')) : 'l pago ' . $paymentId, $plazo));
        if (!sticpa_concept_is_blank($concepto)) {
            $datos['banking_concept'] = $concepto;
        }
        $objSCP->set_entry('stic_Payments', $datos);
        $objSCP->set_relationship('stic_Payments', $pid, 'stic_payments_stic_payment_commitments', array($viejo));
    }
    $ahora = array();
    foreach (sticpa_commitment_payments($objSCP, $viejo) as $row) {
        $ahora[] = (string) ($row->id ?? ($row->name_value_list->id->value ?? ''));
    }
    if (empty($mover) || array_diff($mover, $ahora)) {
        return;
    }
    $debia = $varios ? array_sum(array_column($suyos, 'importe')) : (float) ($ctx['amount'] ?? 0);
    $otra = $debia > 0 && abs($pagado - $debia) >= 0.005
        ? sprintf(' Ojo: se pagaron %s en vez de %s.', number_format($pagado, 2, ',', '.'), number_format($debia, 2, ',', '.')) : '';
    sticpa_pay_close_commitment($objSCP, $cid,
        sprintf('Plazo pagado con tarjeta el %s: el cobro está en el compromiso %s.', date('d/m/Y'), $viejo) . $otra,
        count($juntos) > 1 ? array_map('sticpa_pay_marker', $juntos) : $marca,
        count($juntos) > 1 ? array_map(function ($id) { return '[sustituido:' . $id . ']'; }, $juntos) : '[sustituido:' . strtolower((string) $paymentId) . ']');
}

/**
 * LA SUSTITUCIÓN: el compromiso con tarjeta $cid, ya cobrado, ocupa el sitio
 * del pago $paymentId. Hereda sus inscripciones, su tipo y su concepto; el
 * viejo se cierra y su pago sin cobrar se anula; y la marca $marca pasa a
 * `[sustituido:<pago>]` para que no se vuelva a hacer.
 *
 * La usa la vuelta del TPV y también el arreglo de las que quedaron a medias
 * (`[pagado:…]`, del 01-02/10/2026: el compromiso viejo no se encontraba, ver
 * sticpa_payment_commitment_id()).
 */
function sticpa_pay_substitute($objSCP, $cid, $nvl, $pagos, $paymentId, $marca, array $juntos = array())
{
    $ctx = sticpa_pay_context($objSCP, $paymentId);
    if (!empty($ctx['commitment_id']) && $ctx['commitment_id'] !== $cid) {
        $delViejo = sticpa_commitment_payments($objSCP, $ctx['commitment_id']);
        if (count($juntos) > 1 || sticpa_pay_is_instalment($delViejo, $paymentId)) {
            return sticpa_pay_substitute_instalment($objSCP, $cid, $nvl, $pagos, $paymentId, $marca, $ctx, $delViejo, $juntos);
        }
    }
    foreach ((array) ($ctx['registrations'] ?? array()) as $regId) {
        $objSCP->set_relationship('stic_Payment_Commitments', $cid,
            'stic_payment_commitments_stic_registrations', array($regId));
    }
    $tipo = (string) ($ctx['type'] ?? '');
    sticpa_card_commitment_as_service($objSCP, $cid, (string) ($nvl->name->value ?? ''),
        (string) ($nvl->payment_type->value ?? ''), $pagos, $tipo !== '' && $tipo !== 'donation' ? $tipo : null);

    // El concepto, en el compromiso nuevo y en sus pagos: es lo que se lee en
    // Pagos («LC | Foro…» y no «Tarjeta (vía Redsys)»).
    $concepto = (string) ($ctx['concept'] ?? '');
    if (!sticpa_concept_is_blank($concepto)) {
        $objSCP->set_entry('stic_Payment_Commitments', array('id' => $cid, 'banking_concept' => $concepto));
        foreach ($pagos as $p) {
            $pid = (string) ($p->id ?? ($p->name_value_list->id->value ?? ''));
            if ($pid !== '') {
                $objSCP->set_entry('stic_Payments', array('id' => $pid, 'banking_concept' => $concepto));
            }
        }
    }

    $viejoVivo = trim((string) ($ctx['commitment']->end_date->value ?? '')) === '';
    if (!empty($ctx['commitment_id']) && $ctx['commitment_id'] !== $cid && $viejoVivo) {
        // «Pagar otra cantidad» (02/10/2026): si lo cobrado no es lo que se
        // debía, se cierra igual —es un descuento o un arreglo, no una
        // deuda a medias— pero queda escrito, para que tesorería lo vea.
        $pagado = 0.0;
        foreach ($pagos as $p) {
            if ((string) ($p->name_value_list->status->value ?? '') === 'paid') {
                $pagado += (float) ($p->name_value_list->amount->value ?? 0);
            }
        }
        $debia = (float) ($ctx['amount'] ?? 0);
        $otra = ($pagado > 0 && $debia > 0 && abs($pagado - $debia) >= 0.005)
            ? sprintf(' Ojo: se pagaron %s en vez de %s (la persona cambió el importe al pagar).',
                number_format($pagado, 2, ',', '.'), number_format($debia, 2, ',', '.'))
            : '';
        sticpa_pay_close_commitment($objSCP, $ctx['commitment_id'],
            sprintf('Pagado con tarjeta desde el área privada el %s (compromiso %s).', date('d/m/Y'), $cid) . $otra);
    }
    // La marca, reescrita: este ya no se vuelve a reclamar.
    $desc = $objSCP->getRecordDetail($cid, 'stic_Payment_Commitments', array('id', 'description'));
    $texto = (string) ($desc->entry_list[0]->name_value_list->description->value ?? '');
    $objSCP->set_entry('stic_Payment_Commitments', array(
        'id' => $cid,
        'description' => str_replace($marca, '[sustituido:' . strtolower((string) $paymentId) . ']', $texto),
    ));
}

/**
 * CÓMO ESTÁ EL PAGO DE UNA INSCRIPCIÓN, en una palabra y con lo que hace falta
 * para enseñarlo y para pagarlo. Lo usa la ficha de la inscripción.
 *
 *   'pendiente'      → hay que pagar (transferencia, Bizum… o tarjeta)
 *   'devuelto'       → no se pudo cobrar (domiciliación devuelta, tarjeta
 *                      rechazada): se puede pagar con tarjeta
 *   'pagado'         → cobrado
 *   'domiciliado'    → entra en la próxima remesa: no hay nada que hacer
 *   'sin_compromiso' → la actividad cuesta algo y no hay nada anotado (las
 *                      inscripciones de antes del 01/10/2026): tarjeta por el
 *                      precio del evento, como antes
 *   ''               → nada que enseñar (gratis)
 *
 * De paso RECLAMA: si se vuelve del TPV, el pago con tarjeta sustituye al
 * pendiente (sticpa_pay_claim()). Los compromisos ya cerrados (sustituidos,
 * cancelados) no cuentan, salvo por lo que se cobró en ellos.
 *
 * A PLAZOS, el que se enseña es el primero por fecha de los que faltan, y
 * `plazo` dice cuál es: array('n' => 2, 'de' => 3).
 *
 * @return array estado, importe, metodo, fecha (Y-m-d), pago_id, plazo (o null).
 */
function sticpa_registration_payment_state($objSCP, $regId, $precio, $reclamar = true)
{
    $vacio = array('estado' => '', 'importe' => '', 'metodo' => '', 'fecha' => '', 'pago_id' => '', 'plazo' => null);
    if ($objSCP === null || trim((string) $regId) === '') {
        return $vacio;
    }
    $pcs = sticpa_registration_commitments($objSCP, $regId, array('id', 'amount', 'payment_method', 'end_date'));
    if (empty($pcs)) {
        if ($precio > 0 && sticpa_registration_claim_card_commitment($objSCP, $regId) > 0) {
            return sticpa_registration_payment_state($objSCP, $regId, $precio, false);
        }
        return $precio > 0
            ? array_merge($vacio, array('estado' => 'sin_compromiso', 'importe' => number_format((float) $precio, 2, '.', '')))
            : $vacio;
    }

    $porEstado = array();
    $vivos = array();
    foreach ((array) $pcs as $pc) {
        $pcId = (string) ($pc->id ?? ($pc->name_value_list->id->value ?? ''));
        $cerrado = trim((string) ($pc->name_value_list->end_date->value ?? '')) !== '';
        if ($pcId === '') {
            continue;
        }
        $pagosPc = sticpa_commitment_payments($objSCP, $pcId);
        $recobrados = sticpa_pay_replaced_ids($pagosPc);
        foreach ($pagosPc as $row) {
            $n = $row->name_value_list ?? null;
            if (isset($recobrados[strtolower((string) ($row->id ?? ($n->id->value ?? '')))])) {
                continue;
            }
            $status = (string) ($n->status->value ?? '');
            $method = (string) ($n->payment_method->value ?? '');
            $tone = sticpa_record_status_tone($status);
            if ($status === 'paid') {
                $estado = 'pagado';
            } elseif ($cerrado || sticpa_pay_is_cancelled($status)) {
                continue;
            } elseif ($tone === 'danger') {
                $estado = 'devuelto';
            } elseif ($status === 'not_remitted') {
                $estado = 'domiciliado';
            } elseif (sticpa_pay_is_payable($status, $method)) {
                $estado = 'pendiente';
            } else {
                continue;
            }
            $pagoId = (string) ($row->id ?? ($n->id->value ?? ''));
            $fecha = (string) ($n->payment_date->value ?? '');
            if ($estado !== 'devuelto') {
                $vivos[$pcId][$pagoId] = $fecha;
            }
            // De los pendientes, el que vence antes: el CRM no los da en orden.
            if (isset($porEstado[$estado]) && !($estado === 'pendiente' && $fecha !== '' && $fecha < $porEstado[$estado]['fecha'])) {
                continue;
            }
            $porEstado[$estado] = array(
                'pc_id'   => $pcId,
                'estado'  => $estado,
                'importe' => (string) ($n->amount->value ?? ''),
                'metodo'  => $method,
                'fecha'   => $fecha,
                'pago_id' => $pagoId,
                'plazo'   => null,
            );
        }
    }

    // Lo que pide hacer algo va primero; luego lo hecho; luego lo que llegará.
    foreach (array('devuelto', 'pendiente', 'pagado', 'domiciliado') as $estado) {
        if (!isset($porEstado[$estado])) {
            continue;
        }
        $hay = $porEstado[$estado];
        $plazos = $vivos[$hay['pc_id']] ?? array();
        unset($hay['pc_id']);
        if (count($plazos) > 1 && isset($plazos[$hay['pago_id']])) {
            asort($plazos);
            $hay['plazo'] = array('n' => array_search($hay['pago_id'], array_keys($plazos), true) + 1, 'de' => count($plazos));
        }
        if ($reclamar && in_array($estado, array('devuelto', 'pendiente'), true)
            && sticpa_pay_claim($objSCP, $hay['pago_id']) === 'pagado') {
            return sticpa_registration_payment_state($objSCP, $regId, $precio, false);
        }
        return $hay;
    }
    return $vacio;
}

/** A dónde lleva «Pagar con tarjeta» un pago pendiente. */
function sticpa_pay_url($paymentId)
{
    return '?internalpage=single_stic_payment_form&paymentId=' . rawurlencode((string) $paymentId);
}

/**
 * El estado del pago dicho en una línea, para la ficha de la inscripción: un
 * dato («110,00 € · Pendiente · Transferencia») y, si hace falta, un aviso.
 *
 * @param array $pago      sticpa_registration_payment_state().
 * @param array $metodos   clave => etiqueta de `payment_method`.
 * @param bool  $esperando Recién vuelto del TPV y el banco aún no ha contestado.
 * @return array fact (o null), note (o null).
 */
function sticpa_payment_state_ui($pago, $metodos = array(), $esperando = false)
{
    $out = array('fact' => null, 'note' => null);
    $estado = (string) ($pago['estado'] ?? '');
    if ($estado === '') {
        return $out;
    }
    $importe = (string) ($pago['importe'] ?? '');
    $importeTxt = $importe !== '' ? (string) formatValue($importe, 'currency') : '';
    $metodo = (string) ($metodos[$pago['metodo'] ?? ''] ?? '');
    $fechaTs = !empty($pago['fecha']) ? strtotime((string) $pago['fecha']) : null;
    $fecha = $fechaTs ? sticpa_record_date_line($fechaTs) : '';
    $recibo = !empty($pago['pago_id'])
        ? array('url' => '?internalpage=single_stic_payments&action=detail&id=' . rawurlencode((string) $pago['pago_id']), 'label' => __('Ver el pago', 'sticpa'))
        : null;

    switch ($estado) {
        case 'pagado':
            $texto = implode(' · ', array_filter(array($importeTxt, __('Pagado', 'sticpa'), $metodo, $fecha)));
            $out['fact'] = array('icon' => 'check', 'label' => __('Pago', 'sticpa'), 'text' => $texto, 'link' => $recibo);
            break;
        case 'domiciliado':
            $texto = implode(' · ', array_filter(array($importeTxt,
                /* translators: %s = fecha del cobro */
                $fecha !== '' ? sprintf(__('Se cobra por domiciliación el %s', 'sticpa'), $fecha) : __('Se cobra por domiciliación', 'sticpa'))));
            $out['fact'] = array('icon' => 'bank', 'label' => __('Pago', 'sticpa'), 'text' => $texto, 'link' => $recibo);
            break;
        case 'devuelto':
            $texto = implode(' · ', array_filter(array($importeTxt, __('No se pudo cobrar', 'sticpa'))));
            $out['fact'] = array('icon' => 'card', 'label' => __('Pago', 'sticpa'), 'text' => $texto, 'link' => $recibo);
            $out['note'] = array('tone' => 'danger', 'text' => __('Este pago no se pudo cobrar. Puedes pagarlo con tarjeta o hablar con tu delegación.', 'sticpa'));
            break;
        case 'pendiente':
        case 'sin_compromiso':
            $plazoTxt = !empty($pago['plazo'])
                /* translators: 1 = número de plazo, 2 = cuántos hay, 3 = fecha */
                ? sprintf($fecha !== '' ? __('Plazo %1$d de %2$d, hasta el %3$s', 'sticpa') : __('Plazo %1$d de %2$d', 'sticpa'), $pago['plazo']['n'], $pago['plazo']['de'], $fecha) : '';
            $texto = implode(' · ', array_filter(array($importeTxt, $plazoTxt !== '' ? $plazoTxt : __('Pendiente de pagar', 'sticpa'), $estado === 'pendiente' && ($pago['metodo'] ?? '') !== 'card' ? $metodo : '')));
            $out['fact'] = array('icon' => 'card', 'label' => __('Pago', 'sticpa'), 'text' => $texto);
            if ($esperando) {
                $out['note'] = array('tone' => 'info', 'icon' => 'info', 'text' => __('Estamos esperando la confirmación del banco. En unos minutos lo verás como pagado.', 'sticpa'));
            } elseif ($estado === 'pendiente' && in_array($pago['metodo'] ?? '', array('transfer', 'bizum', 'cash'), true)) {
                $out['note'] = array('tone' => 'info', 'icon' => 'info', 'text' => __('¿Ya lo has pagado? Tu delegación lo marcará en cuanto lo vea.', 'sticpa'));
            }
            break;
    }
    return $out;
}

/* ---- Esperar al banco sin que nadie tenga que volver (01/12/2026) ------- */

/*
 * La sustitución (sticpa_pay_claim()) y el atado de una inscripción
 * (sticpa_registration_claim_card_commitment()) se hacen al ENTRAR: a la vuelta
 * del banco, en la ficha de la inscripción o en «Pagos». Pero el aviso del banco
 * al CRM llega uno o dos minutos DESPUÉS que la persona, así que a la vuelta casi
 * nunca estaba cobrado; y si nadie volvía (la app ya no abre este plugin, o pagó
 * la madre con su ficha), el cobro se quedaba suelto. El 01/12/2026 había 11.
 *
 * Dos arreglos: la ficha recién vuelta del TPV se recarga sola unos minutos y en
 * cada vuelta reclama (aquí abajo), y la red de cada noche es la tarea diaria
 * del middleware (`/internal/cron/close-card-attempts`, comunicaMiddleware
 * src/app/card-sweep.ts), que ata los cobrados con marca viva aunque nadie entre.
 */

/** Veces que se recarga sola la ficha recién vuelta del TPV (cada 15 s: dos minutos). */
function sticpa_pay_wait_reloads()
{
    return max(0, (int) apply_filters('sticpa_pay_wait_reloads', 8));
}

/**
 * El script que recarga la ficha recién vuelta del TPV mientras el pago siga
 * sin cobrar. Cada recarga vuelve a reclamar (sticpa_registration_payment_state()).
 * Nada si no se viene del TPV, si ya está cobrado o si se han agotado las vueltas.
 */
function sticpa_pay_wait_reload_html($esperando, $estado, $intento)
{
    $intento = max(0, (int) $intento);
    if (!$esperando || !in_array((string) $estado, array('pendiente', 'sin_compromiso'), true) || $intento >= sticpa_pay_wait_reloads()) {
        return '';
    }
    return '<script>setTimeout(function(){var u=new URL(window.location.href);u.searchParams.set("intento","'
        . ($intento + 1) . '");window.location.replace(u.toString());},15000);</script>';
}

/**
 * Los campos ocultos del formulario de tarjeta de SinergiaCRM (`stic_Web_Forms_save`, clase `Donation`). Los usan la
 * pantalla de pago del área y el formulario público de un evento (inc/stic-externos-pago.php).
 *
 * @param array $v ok, ko, dueno, tipo, descripcion, concepto, nombre, apellidos, correo, doc, para (a quién es, si paga otro), importe.
 */
function sticpa_card_form_values(array $v)
{
    $campos = array(
        'campaign_id' => sticpa_card_campaign_id(),
        'redirect_url' => $v['ok'],
        'redirect_ko_url' => $v['ko'],
        'validate_identification_number' => '0',
        'allow_card_recurring_payments' => '0',
        'allow_paypal_recurring_payments' => '0',
        'assigned_user_id' => $v['dueno'],
        'req_id' => 'Contacts___first_name;Contacts___last_name;Contacts___email1;Contacts___stic_identification_number_c;stic_Payment_Commitments___amount;stic_Payment_Commitments___payment_method;stic_Payment_Commitments___periodicity;',
        'bool_id' => '',
        'webFormClass' => 'Donation',
        'stic_Payment_Commitments___payment_type' => $v['tipo'],
        'stic_Payment_Commitments___description' => $v['descripcion'],
        'web_module' => 'Contacts',
        'language' => 'es_ES',
        'defParams' => '%7B%22version%22%3A%222%22%2C%22email_template_id%22%3A%22%22%2C%22relation_type%22%3A%22%22%7D',
        'timeZone' => '',
        'stic_Payment_Commitments___periodicity' => 'punctual',
        'stic_Payment_Commitments___payment_method' => 'card',
        'stic_Payment_Commitments___stic_payment_commitments_contacts_1contacts_ida' => $v['para'],
    );
    if ($v['concepto'] !== '') {
        $campos['stic_Payment_Commitments___banking_concept'] = $v['concepto'];
    }
    return $campos + array(
        'Contacts___first_name' => $v['nombre'],
        'Contacts___last_name' => $v['apellidos'],
        'Contacts___email1' => $v['correo'],
        'Contacts___stic_identification_number_c' => $v['doc'],
        'stic_Payment_Commitments___amount' => $v['importe'],
    );
}

/** Los mismos campos, ya como `<input type="hidden">`. */
function sticpa_card_form_fields(array $v)
{
    $html = '';
    foreach (sticpa_card_form_values($v) as $nombre => $valor) {
        $html .= '<input type="hidden" id="' . esc_attr($nombre) . '" name="' . esc_attr($nombre) . '" value="' . esc_attr((string) $valor) . '" />';
    }
    return $html;
}
