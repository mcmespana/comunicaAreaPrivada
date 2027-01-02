<?php

use PHPUnit\Framework\TestCase;

if (!function_exists('is_email')) {
    function is_email($e)
    {
        return filter_var($e, FILTER_VALIDATE_EMAIL) !== false;
    }
}
if (!function_exists('wp_mail')) {
    function wp_mail($to, $subject, $body, $headers = array())
    {
        $GLOBALS['__stic_mails'][] = compact('to', 'subject', 'body', 'headers');
        return true;
    }
}

if (!function_exists('is_wp_error')) {
    function is_wp_error($r)
    {
        return $r === false;
    }
}
if (!function_exists('wp_remote_post')) {
    function wp_remote_post($url, $args = array())
    {
        $GLOBALS['__stic_posts'][] = compact('url', 'args');
        return $GLOBALS['__stic_post_answer'] ?? false;
    }
    function wp_remote_retrieve_response_code($r)
    {
        return $r['code'];
    }
    function wp_remote_retrieve_body($r)
    {
        return $r['body'];
    }
}

/**
 * PAGAR DESDE EL ENLACE PÚBLICO (inc/stic-externos-pago.php). Lo que no se puede
 * aflojar: el enlace va firmado para una inscripción de un evento, paga la
 * familia si la hay, no se ofrece pagar dos veces y el correo no lleva nombres.
 */
require_once __DIR__ . '/../inc/stic-registrations.php';
require_once __DIR__ . '/../inc/stic-pay-card.php';
require_once __DIR__ . '/../inc/stic-payments.php';
require_once __DIR__ . '/../inc/stic-record-view.php';

class FakePagoCrm
{
    public $reg = array('id' => 'r', 'status' => 'confirmed');
    public $person = array('id' => 'c-1', 'first_name' => 'Ana', 'last_name' => 'Ruiz', 'email1' => 'ana@example.org', 'stic_identification_number_c' => '12345678Z');
    public $commitments = array();   // [ ['id','status','method'] ]

    public function getRecordDetail($id, $module, $fields)
    {
        $f = $module === 'stic_Registrations' ? $this->reg : ($module === 'Contacts' ? $this->person : array('id' => $id));
        return (object) array('entry_list' => array($this->entry($f)));
    }

    public function getRelatedElementsForLoggedUser($p)
    {
        switch ($p['link_field_name']) {
            case 'stic_registrations_contacts':
                return array($this->entry($this->person));
            case 'stic_payment_commitments_stic_registrations':
                return $p['module_name'] === 'stic_Registrations'
                    ? array_map(function ($c) { return $this->entry(array('id' => $c['id'], 'end_date' => '')); }, $this->commitments) : array();
            case 'stic_payments_stic_payment_commitments':
                foreach ($this->commitments as $c) {
                    if ($c['id'] === $p['module_id'] && isset($c['plazos'])) {
                        return array_map(function ($x) { return $this->entry($x + array('payment_method' => 'transfer_received')); }, $c['plazos']);
                    }
                    if ($c['id'] === $p['module_id']) {
                        return array($this->entry(array('id' => str_replace('aa', 'bb', $c['id']), 'status' => $c['status'], 'payment_method' => $c['method'], 'amount' => '25.000000')));
                    }
                }
                return array();
        }
        return array();
    }

    public function getRecordsModule($module, $where, $fields)
    {
        return array();
    }

    private function entry(array $f)
    {
        $nvl = new stdClass();
        foreach ($f as $k => $v) {
            $nvl->$k = (object) array('name' => $k, 'value' => $v);
        }
        return (object) array('id' => $f['id'] ?? '', 'name_value_list' => $nvl);
    }
}

class ExternosPagoTest extends TestCase
{
    const EV = '00000abc-1111-2222-3333-444444444447';
    const REG = '00000abc-1111-2222-3333-444444444400';

    protected function setUp(): void
    {
        $GLOBALS['__stic_mails'] = array();
    }

    private function event()
    {
        return array('id' => self::EV, 'name' => 'Festival Samuel 2027', 'owner' => 'deleg-samuel', 'start' => '2027-04-17', 'nvl' => (object) array(
            'price' => (object) array('value' => '25')));
    }

    public function test_el_enlace_va_firmado_para_ese_evento_y_esa_inscripcion(): void
    {
        $t = sticpa_ext_pay_token(self::EV, self::REG);
        $this->assertSame(self::REG, sticpa_ext_pay_reg(self::EV, $t));
        $this->assertSame('', sticpa_ext_pay_reg('00000abc-1111-2222-3333-444444444448', $t));
        $this->assertSame('', sticpa_ext_pay_reg(self::EV, substr($t, 0, -1) . (substr($t, -1) === '0' ? '1' : '0')));
        $this->assertSame('', sticpa_ext_pay_token(self::EV, 'r-1'));
    }

    public function test_sin_compromiso_se_cobra_el_precio_y_se_marca_la_inscripcion(): void
    {
        $ctx = sticpa_ext_pay_context(new FakePagoCrm(), $this->event(), self::REG);
        $this->assertSame('pendiente', $ctx['estado']);
        $this->assertSame('25.00', $ctx['importe']);
        $this->assertSame('deleg-samuel', $ctx['dueno']);
        $this->assertStringStartsWith('[insc:' . self::REG . ':', $ctx['marca']);
        $this->assertSame('Ana', $ctx['paga']['nombre']);
        $h = sticpa_ext_pay_html($ctx, $this->event(), self::REG, '', 'primary-button');
        $this->assertStringContainsString('target="_top"', $h);
        $this->assertStringContainsString('name="stic_Payment_Commitments___amount" value="25.00"', $h);
        $this->assertStringContainsString('Pagar 25 € con tarjeta', $h);
    }

    public function test_con_familia_paga_la_familia_y_es_para_el_menor(): void
    {
        $crm = new FakePagoCrm();
        $crm->reg += array('ajmcm_tutor1_firstname_c' => 'Marta', 'ajmcm_tutor1_lastname_c' => 'Ruiz',
            'ajmcm_tutor1_email_c' => 'marta@example.org', 'ajmcm_tutor1_dni_c' => 'X1234567L');
        $ctx = sticpa_ext_pay_context($crm, $this->event(), self::REG);
        $this->assertSame('X1234567L', $ctx['paga']['doc']);
        $this->assertSame('c-1', $ctx['paga']['para']);
    }

    public function test_el_pago_pendiente_se_sustituye(): void
    {
        $crm = new FakePagoCrm();
        $crm->commitments = array(array('id' => '00000abc-1111-2222-3333-4444444444aa', 'status' => 'pending', 'method' => 'card'));
        $ctx = sticpa_ext_pay_context($crm, $this->event(), self::REG);
        $this->assertSame('pendiente', $ctx['estado']);
        $this->assertSame('00000abc-1111-2222-3333-4444444444bb', $ctx['sustituye']);
        $this->assertStringStartsWith('[pago:00000abc-1111-2222-3333-4444444444bb:', $ctx['marca']);
    }

    public function test_pagado_cancelado_o_a_la_vuelta_no_hay_boton(): void
    {
        $crm = new FakePagoCrm();
        $crm->commitments = array(array('id' => '00000abc-1111-2222-3333-4444444444aa', 'status' => 'paid', 'method' => 'card'));
        $pagado = sticpa_ext_pay_html(sticpa_ext_pay_context($crm, $this->event(), self::REG), $this->event(), self::REG, '', 'x');
        $this->assertStringContainsString('Pagado', $pagado);
        $this->assertStringNotContainsString('<form', $pagado);

        $crm = new FakePagoCrm();
        $crm->reg['status'] = 'dropped';
        $this->assertSame('cancelada', sticpa_ext_pay_context($crm, $this->event(), self::REG)['estado']);

        $vuelta = sticpa_ext_pay_html(sticpa_ext_pay_context(new FakePagoCrm(), $this->event(), self::REG), $this->event(), self::REG, 'ok', 'x');
        $this->assertStringNotContainsString('<form', $vuelta);
    }

    public function test_sin_datos_para_el_banco_no_se_ofrece(): void
    {
        $crm = new FakePagoCrm();
        $crm->person['stic_identification_number_c'] = '';
        $this->assertSame('sin_datos', sticpa_ext_pay_context($crm, $this->event(), self::REG)['estado']);
    }

    public function test_el_correo_lleva_el_enlace_y_ningun_nombre(): void
    {
        $this->assertTrue(sticpa_ext_pay_mail(new FakePagoCrm(), $this->event(), self::REG, array('metodo' => 'card', 'textos' => array('pago' => '')), true));
        $c = $GLOBALS['__stic_mails'][0];
        $this->assertSame('ana@example.org', $c['to']);
        $this->assertStringContainsString('pagar=' . self::REG, $c['body']);
        $this->assertStringNotContainsString('Ruiz', $c['body']);
        $this->assertStringContainsString('Reply-To: Festival Samuel <contacto@festivalsamuel.com>', implode("\n", $c['headers']));
    }

    public function test_el_correo_de_un_menor_avisa_de_la_autorizacion(): void
    {
        $cfg = array('metodo' => 'transfer_received', 'textos' => array('pago' => ''));
        $this->assertTrue(sticpa_ext_pay_mail(new FakePagoCrm(), $this->event(), self::REG, $cfg, true));
        $this->assertStringNotContainsString('autorización', $GLOBALS['__stic_mails'][0]['body']);
        $this->assertTrue(sticpa_ext_pay_mail(new FakePagoCrm(), $this->event(), self::REG, array('menor' => true) + $cfg, true));
        $this->assertStringContainsString('autorización', $GLOBALS['__stic_mails'][1]['body']);
    }

    /* ---- /pagar-inscripcion/ (inc/stic-pago-enlace.php) ---- */

    private function camino()
    {
        return array('pago_url' => sticpa_pago_url(self::EV), 'solo_compromiso' => true) + $this->event();
    }

    public function test_en_lista_de_espera_no_se_paga(): void
    {
        $crm = new FakePagoCrm();
        $crm->reg['status'] = 'waiting_list';
        $crm->commitments = array(array('id' => '00000abc-1111-2222-3333-4444444444aa', 'status' => 'pending', 'method' => 'transfer_received'));
        $h = sticpa_ext_pay_html(sticpa_ext_pay_context($crm, $this->camino(), self::REG), $this->camino(), self::REG, '', 'x');
        $this->assertStringContainsString('No pagues nada', $h);
        $this->assertStringNotContainsString('<form', $h);
    }

    public function test_sin_compromiso_no_se_cobra_el_precio_del_evento(): void
    {
        $this->assertNull(sticpa_ext_pay_context(new FakePagoCrm(), $this->camino(), self::REG));
    }

    public function test_el_enlace_va_al_familiar_si_lo_dejo_y_vuelve_a_su_pagina(): void
    {
        $crm = new FakePagoCrm();
        $crm->commitments = array(array('id' => '00000abc-1111-2222-3333-4444444444aa', 'status' => 'pending', 'method' => 'transfer_received'));
        $crm->reg['ajmcm_tutor1_email_c'] = 'marta@example.org';
        $ctx = sticpa_ext_pay_context($crm, $this->camino(), self::REG);
        $this->assertTrue(sticpa_pago_hay($ctx));
        $this->assertTrue(sticpa_pago_mail($this->camino(), self::REG, $ctx));
        $m = end($GLOBALS['__stic_mails']);
        $this->assertSame('marta@example.org', $m['to']);
        $this->assertStringContainsString('/pagar-inscripcion/?e=' . self::EV, $m['body']);
        $this->assertStringNotContainsString('Ruiz', $m['body']);
        $this->assertSame('ana@example.org', $ctx['paga']['correo'], 'el correo del familiar no va a la ficha de quien se apunta');
    }

    public function test_a_la_vuelta_solo_se_espera_por_el_plazo_que_se_pago(): void
    {
        $ctx = array('estado' => 'pendiente', 'sustituye' => 'p-2');
        $this->assertTrue(sticpa_ext_pay_esperando($ctx, 'ok', 'p-2'));
        $this->assertTrue(sticpa_ext_pay_esperando($ctx, 'ok'));
        $this->assertFalse(sticpa_ext_pay_esperando($ctx, 'ok', 'p-1'), 'el 1 ya está cobrado');
        $this->assertSame('Plazo 2 de 3: 100 €, hasta el', substr(sticpa_ext_pay_que(array('importe' => '100.00', 'plazo' => array('n' => 2, 'de' => 3), 'fecha' => '2027-04-30')), 0, 31));
    }

    /** Ana, con el primer plazo de 320 € pagado. */
    private function aPlazos()
    {
        $crm = new FakePagoCrm();
        $crm->commitments = array(array('id' => '00000abc-1111-2222-3333-4444444444aa', 'plazos' => array(
            array('id' => '00000abc-1111-2222-3333-4444444444b3', 'status' => 'pending', 'amount' => '120.000000', 'payment_date' => '2027-06-30'),
            array('id' => '00000abc-1111-2222-3333-4444444444b1', 'status' => 'paid', 'amount' => '100.000000', 'payment_date' => '2027-01-20'),
            array('id' => '00000abc-1111-2222-3333-4444444444b2', 'status' => 'pending', 'amount' => '100.000000', 'payment_date' => '2027-04-30'),
            array('id' => '00000abc-1111-2222-3333-4444444444b0', 'status' => 'cancelled', 'amount' => '100.000000', 'payment_date' => '2027-01-31'),
        )));
        return $crm;
    }

    public function test_con_el_dni_se_ve_lo_pagado_y_lo_que_queda_y_nada_mas_de_la_persona(): void
    {
        $h = sticpa_pago_ver_html($this->aPlazos(), $this->camino(), self::REG);
        $this->assertStringContainsString('<b>Ana R.</b>', $h);
        $this->assertStringContainsString('<b>220 €</b> de 320 €', $h);
        $this->assertSame(3, substr_count($h, 'ext-pagos__fila'), 'lo anulado no sale');
        $this->assertSame(1, substr_count($h, 'is-pagado'));
        $this->assertStringContainsString('Pagar 100 € con tarjeta', $h, 'toca el de abril, no el de junio');
        $this->assertStringContainsString('una persona cada vez', $h);
        foreach (array('Ruiz', 'ana@example.org', '12345678Z', 'Contacts___') as $dato) {
            $this->assertStringNotContainsString($dato, $h);
        }
    }

    /** Recién apuntado, el CRM tiene un solo pago con todo: hasta que Comunica Tools lo parte no se cobra, ni desde otra pestaña. */
    public function test_recien_apuntado_no_se_ofrece_el_total_de_golpe(): void
    {
        $crm = $this->aPlazos();
        $todos = $crm->commitments;
        $camino = array('id' => '00000c78-f748-7c25-a121-6b34e17819fc') + $this->camino();
        $pago = array('id' => '00000abc-1111-2222-3333-4444444444b1', 'status' => 'pending', 'amount' => '320.00', 'payment_date' => '2027-01-02');
        $crm->commitments[0]['plazos'] = array($pago);
        foreach (array(sticpa_pago_ver_html($crm, $camino, self::REG, array('recien' => '1')), sticpa_pago_cobra($crm, $camino, self::REG, $pago['id'])) as $h) {
            $this->assertStringContainsString('Estamos preparando tus pagos', $h);
            $this->assertStringNotContainsString('<button', $h);
            $this->assertStringNotContainsString('320', $h);
        }
        $this->assertStringNotContainsString('<script', sticpa_pago_ver_html($crm, $camino, self::REG, array('recien' => '1', 'intento' => '20')), 'no se queda mirando para siempre');

        $crm->commitments = $todos;
        $h = sticpa_pago_ver_html($crm, $camino, self::REG, array('recien' => '1'));
        $this->assertStringContainsString('¡Ya estás apuntado!', $h);
        $this->assertStringContainsString('Pagar 100 €', $h);
        $this->assertStringNotContainsString('Sois varios', $h);
        // En los demás eventos, un pago único se cobra entero.
        $crm->commitments[0]['plazos'] = array($pago);
        $this->assertStringContainsString('Pagar 320 €', sticpa_pago_ver_html($crm, $this->camino(), self::REG));
    }

    public function test_el_enlace_de_ver_caduca_y_no_vale_para_pagar_con_los_datos_en_pantalla(): void
    {
        parse_str((string) parse_url(sticpa_pago_ver_url(self::EV, self::REG), PHP_URL_QUERY), $q);
        $this->assertSame(self::REG, sticpa_pago_ver_reg(self::EV, $q['ver']));
        $this->assertSame('', sticpa_pago_ver_reg(self::EV, $q['ver'], time() + 2 * 86400));
        $this->assertSame('', sticpa_pago_ver_reg('00000abc-1111-2222-3333-444444444448', $q['ver']));
        $this->assertSame('', sticpa_ext_pay_reg(self::EV, $q['ver']));
        $trozos = explode('.', $q['ver']);
        $this->assertSame('', sticpa_ext_pay_reg(self::EV, $trozos[0] . '.' . $trozos[2]));
        $this->assertSame('', sticpa_pago_ver_reg(self::EV, $trozos[0] . '.' . ($trozos[1] + 9) . '.' . $trozos[2]));
    }

    public function test_al_banco_se_salta_sin_que_los_datos_pasen_por_la_pagina(): void
    {
        $GLOBALS['__stic_posts'] = array();
        $GLOBALS['__stic_post_answer'] = array('code' => 200, 'body' => '<html><body onload="document.f.submit()"><form name="f" action="https://sis.redsys.es/sis/realizarPago" method="post">'
            . '<input type="hidden" name="Ds_SignatureVersion" value="HMAC_SHA256_V1"/><input type="hidden" name="Ds_MerchantParameters" value="' . base64_encode('{"DS_MERCHANT_AMOUNT":"10000"}') . '"/>'
            . '<input type="hidden" name="Ds_Signature" value="abc="/><input type="hidden" name="otro" value="ana@example.org"/></form></body></html>');
        $h = sticpa_pago_cobra($this->aPlazos(), $this->camino(), self::REG, '00000abc-1111-2222-3333-4444444444b2');
        $this->assertStringContainsString('action="https://sis.redsys.es/sis/realizarPago"', $h);
        $this->assertSame(3, substr_count($h, 'name="Ds_'));
        $this->assertStringNotContainsString('ana@example.org', $h);
        $this->assertCount(1, $GLOBALS['__stic_posts']);
        $b = $GLOBALS['__stic_posts'][0]['args']['body'];
        $this->assertSame('100.00', $b['stic_Payment_Commitments___amount']);
        $this->assertStringContainsString('ver=', $b['redirect_ko_url'], 'al cancelar no se vuelve a la pantalla con los datos');
        $this->assertStringNotContainsString('pagar=', $b['redirect_ko_url']);
    }

    public function test_si_el_crm_contesta_otra_cosa_el_enlace_va_al_correo(): void
    {
        foreach (array('<p>error</p>', '<form action="https://malo.example/redsys.es/"><input name="Ds_Signature" value="a"><input name="Ds_MerchantParameters" value="b"></form>',
            '<form action="https://sis.redsys.es/x"><input name="Ds_Signature" value="a"><input name="Ds_MerchantParameters" value="' . base64_encode('{"T":"ana@example.org"}') . '"></form>') as $cuerpo) {
            $this->assertNull(sticpa_pago_lee_salto($cuerpo, array('correo' => 'ana@example.org', 'doc' => '12345678Z')));
        }
        $GLOBALS['__stic_post_answer'] = false;
        $GLOBALS['__stic_mails'] = array();
        $h = sticpa_pago_cobra($this->aPlazos(), $this->camino(), self::REG, '00000abc-1111-2222-3333-4444444444b2');
        $this->assertStringContainsString('mandado un enlace', $h);
        $this->assertCount(1, $GLOBALS['__stic_mails']);
        $this->assertSame('ana@example.org', $GLOBALS['__stic_mails'][0]['to']);
    }

    public function test_un_plazo_ya_pagado_en_otra_pestana_no_se_cobra_otra_vez(): void
    {
        $GLOBALS['__stic_posts'] = array();
        sticpa_pago_cobra($this->aPlazos(), $this->camino(), self::REG, '00000abc-1111-2222-3333-4444444444b1');
        $this->assertSame(array(), $GLOBALS['__stic_posts']);
    }

    /* ---- Leído de una vez por el middleware (inc/stic-pago-familia.php) ---- */

    /** Marta, con el primer plazo pagado, y Leo, que no tiene documento. Lo que contesta `/plugin/v1/pagos-evento`. */
    private function familia(array $cambios = array())
    {
        $pago = function ($id, $pc, $importe, $dia, $status = 'pending') {
            return array('id' => $id, 'compromiso' => $pc, 'status' => $status, 'amount' => $importe . '.000000', 'payment_date' => $dia,
                'payment_method' => 'transfer_issued', 'payment_type' => 'services', 'banking_concept' => '', 'assigned_user_id' => 'ece', 'description' => '');
        };
        $pc = function ($id, $reg) {
            return array('id' => $id, 'inscripciones' => array($reg), 'end_date' => '', 'payment_method' => 'transfer_issued', 'payment_type' => 'services', 'banking_concept' => '', 'assigned_user_id' => 'ece');
        };
        return $cambios + array(
            'encontrada' => true, 'inscripcion' => self::REG, 'via' => array('form'),
            'miembros' => array(array('id' => self::REG, 'nombre' => 'Marta', 'estado' => 'confirmed'), array('id' => 'r-leo', 'nombre' => 'Leo', 'estado' => 'confirmed')),
            'paga' => array('id' => self::REG, 'status' => 'confirmed', 'contact_id' => 'c-1', 'first_name' => 'Marta', 'last_name' => 'Ruiz', 'email1' => 'marta@example.org',
                'stic_identification_number_c' => '12345678Z', 'event_name' => 'Camino'),
            'compromisos' => array($pc('pc-1', self::REG), $pc('pc-2', 'r-leo')),
            'pagos' => array($pago('00000abc-1111-2222-3333-4444444444b1', 'pc-1', 100, '2027-01-31', 'paid'), $pago('00000abc-1111-2222-3333-4444444444b2', 'pc-1', 100, '2027-04-30'),
                $pago('00000abc-1111-2222-3333-4444444444b3', 'pc-1', 120, '2027-06-30'), $pago('p-leo-1', 'pc-2', 100, '2027-01-31'),
                $pago('p-leo-2', 'pc-2', 100, '2027-04-30'), $pago('p-leo-3', 'pc-2', 20, '2027-06-30')),
            'cobrados' => array(),
            'transferencia' => array('titular' => 'Asociación Inventada', 'banco' => 'Prueba', 'iban' => 'ES91 2100 0418 4502 0005 1332', 'concepto' => 'CAMINO - Nombre', 'bizum' => '01234'),
        );
    }

    public function test_con_el_dni_de_uno_sale_lo_de_toda_la_familia_primero_con_tarjeta(): void
    {
        $h = sticpa_pago_ver_html(new SticpaPagoLector($this->familia()), $this->camino(), self::REG);
        $this->assertStringContainsString('<b>Marta y Leo</b>', $h);
        $this->assertStringContainsString('Os queda por pagar</span><b>440 €</b>', $h);
        $this->assertStringContainsString('Ya habéis pagado 100 € de 540 €', $h);
        $this->assertStringContainsString('ahora 100 €', $h, 'a Leo le falta el de enero');
        $this->assertStringContainsString('Pagar 100 € de Marta', $h);
        $this->assertStringContainsString('Pagar 100 € de Leo', $h);
        $this->assertLessThan(strpos($h, 'ES91'), strpos($h, 'Pagar 100 € de Marta'), 'la tarjeta, lo primero');
        $this->assertMatchesRegularExpression('/April<\/span><b>200 €/', $h);
        $this->assertMatchesRegularExpression('/June<\/span><b>140 €/', $h);
        $this->assertStringContainsString('ES91 2100 0418 4502 0005 1332', $h);
        $this->assertStringContainsString('01234', $h);
        foreach (array('Ruiz', 'marta@example.org', '12345678Z') as $no) {
            $this->assertStringNotContainsString($no, $h);
        }
    }

    public function test_en_familia_se_paga_lo_de_un_nino_con_los_datos_de_quien_mira(): void
    {
        // Leo no tiene documento: la lectura de su inscripción lo trae sin datos para el banco.
        $d = $this->familia();
        $leo = array('paga' => array('id' => 'r-leo', 'status' => 'confirmed', 'contact_id' => 'c-2', 'first_name' => 'Leo', 'last_name' => 'Ruiz', 'email1' => '',
            'stic_identification_number_c' => '', 'event_name' => 'Camino'), 'inscripcion' => 'r-leo') + $d;
        $lee = function ($id) use ($leo) {
            return $id === 'r-leo' ? new SticpaPagoLector($leo) : null;
        };
        $vistas = array();
        $GLOBALS['__stic_posts'] = array();
        sticpa_pago_cobra(new SticpaPagoLector($this->familia()), $this->camino(), self::REG, 'p-leo-1', 'r-leo', $lee);
        $cuerpo = $GLOBALS['__stic_posts'][0]['args']['body'];
        $this->assertStringContainsString('12345678Z', json_encode($cuerpo), 'paga Marta');
        $this->assertStringContainsString('p-leo-1', json_encode($cuerpo));
        $this->assertStringContainsString('c-2', json_encode($cuerpo), 'y es por Leo');

        // Alguien que no es de la familia, no.
        $GLOBALS['__stic_posts'] = array();
        sticpa_pago_cobra(new SticpaPagoLector($this->familia()), $this->camino(), self::REG, 'p-leo-1', 'r-otro', $lee);
        $this->assertSame(array(), $GLOBALS['__stic_posts']);
    }

    /** «Lo juntas y ya»: todo lo que queda en un solo cobro, con la marca de cada plazo para que los salde. */
    public function test_con_tarjeta_se_puede_pagar_de_una_vez_todo_lo_que_queda(): void
    {
        $b = '00000abc-1111-2222-3333-4444444444b';
        $d = $this->familia(array('via' => array()));
        $d['miembros'] = array($d['miembros'][0]);
        $h = sticpa_pago_ver_html(new SticpaPagoLector($d), $this->camino(), self::REG);
        $this->assertStringContainsString('Pagar 100 € con tarjeta', $h, 'el plazo que toca, lo primero');
        $this->assertStringContainsString('Pagar los 220 € de una vez', $h);
        $this->assertStringContainsString('name="todo" value="220.00"', $h);

        $cobra = function ($total) use ($d, $b) {
            $GLOBALS['__stic_posts'] = array();
            $h = sticpa_pago_cobra(new SticpaPagoLector($d), $this->camino(), self::REG, $b . '2', '', null, $total);
            return array($h, $GLOBALS['__stic_posts'] ? json_encode($GLOBALS['__stic_posts'][0]['args']['body'], JSON_UNESCAPED_SLASHES) : '');
        };
        list(, $cuerpo) = $cobra('220.00');
        $this->assertMatchesRegularExpression('/"220([.,]00)?"/', $cuerpo);
        $this->assertStringContainsString(sticpa_pay_marker($b . '2') . ' ' . sticpa_pay_marker($b . '3'), $cuerpo);
        $this->assertStringNotContainsString(sticpa_pay_marker($b . '1'), $cuerpo, 'el ya pagado, no');
        list(, $cuerpo) = $cobra('');
        $this->assertStringNotContainsString(sticpa_pay_marker($b . '3'), $cuerpo, 'el botón de siempre, solo el que toca');
        list($h, $cuerpo) = $cobra('320.00');
        $this->assertSame('', $cuerpo, 'si ha cambiado lo que queda, no se cobra');
        $this->assertStringContainsString('ha cambiado', $h);

        // Con un solo plazo por pagar no hay nada que juntar.
        $d['pagos'][1]['status'] = 'paid';
        $this->assertStringNotContainsString('de una vez', sticpa_pago_ver_html(new SticpaPagoLector($d), $this->camino(), self::REG));

        // En familia, lo de cada uno, plegado.
        $h = sticpa_pago_ver_html(new SticpaPagoLector($this->familia()), $this->camino(), self::REG);
        $this->assertStringContainsString('Pagar los 220 € de Marta', $h);
        $this->assertStringContainsString('Pagar los 220 € de Leo', $h);
    }

    public function test_al_volver_del_banco_no_se_ofrece_otra_vez_lo_que_falta_por_confirmar(): void
    {
        $h = sticpa_pago_ver_html(new SticpaPagoLector($this->familia()), $this->camino(), self::REG, array('vuelta' => 'ok', 'pago' => 'p-leo-1'));
        $this->assertStringContainsString('esperando a que el banco', $h);
        $this->assertStringNotContainsString('de Leo</span>', $h);
        $this->assertStringContainsString('Pagar 100 € de Marta', $h);
        $this->assertStringContainsString('location.replace', $h);
    }

    public function test_el_enlace_personal_encuentra_la_inscripcion_de_esa_persona(): void
    {
        $crm = new class {
            public $session_id = 's';
            public $url = 'u';
            public function call($m, $p, $url)
            {
                $id = $p['module_name'] === 'Contacts' ? ($p['module_id'] === 'c-1' ? 'r-1' : '') : ExternosPagoTest::EV;
                return (object) array('entry_list' => $id === '' ? array() : array((object) array('id' => $id, 'name_value_list' => (object) array('id' => (object) array('value' => $id)))));
            }
            public function getRecordDetail($id, $module, $fields)
            {
                return (object) array('entry_list' => array());
            }
        };
        $this->assertSame('r-1', sticpa_pago_de_persona($crm, $this->camino(), 'c-1'));
        $this->assertSame('', sticpa_pago_de_persona($crm, $this->camino(), 'c-9'));
    }

    public function test_la_familia_espera_si_falta_partir_un_pago_o_si_no_tiene_plaza(): void
    {
        $camino = array('id' => '00000c78-f748-7c25-a121-6b34e17819fc') + $this->camino();
        $d = $this->familia();
        $d['pagos'] = array_slice($d['pagos'], 0, 4);
        $d['pagos'][3]['amount'] = '220.000000';
        $h = sticpa_pago_ver_html(new SticpaPagoLector($d), $camino, self::REG);
        $this->assertStringContainsString('Estamos preparando', $h);
        $this->assertStringNotContainsString('ES91', $h);

        $d = $this->familia();
        $d['miembros'][0]['estado'] = $d['miembros'][1]['estado'] = 'waiting_list';
        $h = sticpa_pago_ver_html(new SticpaPagoLector($d), $camino, self::REG);
        $this->assertStringContainsString('No paguéis nada', $h);
        $this->assertStringNotContainsString('ES91', $h);
    }

    public function test_un_compromiso_de_los_dos_cuenta_una_vez(): void
    {
        $d = $this->familia(array('via' => array('pay')));
        $d['compromisos'] = array(array('inscripciones' => array(self::REG, 'r-leo')) + $d['compromisos'][0]);
        $this->assertSame(220.0, sticpa_pago_familia(new SticpaPagoLector($d), $this->camino())['queda']);
    }

    public function test_quien_va_solo_paga_con_tarjeta_igual_que_leyendo_por_la_api(): void
    {
        $d = $this->familia(array('via' => array()));
        $d['miembros'] = array($d['miembros'][0]);
        $lector = new SticpaPagoLector($d);
        $h = sticpa_pago_ver_html($lector, $this->camino(), self::REG);
        $this->assertStringContainsString('<b>Marta R.</b>', $h);
        $this->assertStringContainsString('<b>220 €</b> de 320 €', $h);
        $this->assertStringContainsString('Pagar 100 € con tarjeta', $h);
        $this->assertStringContainsString('<details', $h);
        $this->assertStringNotContainsString('marta@example.org', $h);
        $ctx = sticpa_ext_pay_context($lector, $this->camino(), self::REG);
        $this->assertSame('00000abc-1111-2222-3333-4444444444b2', $ctx['sustituye']);
        $this->assertSame(array('nombre' => 'Marta', 'apellidos' => 'Ruiz', 'correo' => 'marta@example.org', 'doc' => '12345678Z', 'para' => ''), $ctx['paga']);
        $this->assertSame('Camino', $ctx['concepto']);
        $this->assertSame('ece', $ctx['dueno']);

        // Cobrado en el banco y aún sin colocar en el CRM: ya no se ofrece.
        $d['cobrados'] = array('00000abc-1111-2222-3333-4444444444b2');
        $h = sticpa_pago_ver_html(new SticpaPagoLector($d), $this->camino(), self::REG, array('vuelta' => 'ok', 'pago' => $d['cobrados'][0]));
        $this->assertStringContainsString('ya está apuntado', $h);
        $this->assertStringContainsString('Pagar 120 €', $h);
    }

    /** Hermanos que se apuntaron cada uno por su cuenta: la tarjeta sigue, y se dice lo de todos. */
    public function test_si_solo_los_une_el_crm_cada_uno_paga_lo_suyo(): void
    {
        $h = sticpa_pago_ver_html(new SticpaPagoLector($this->familia(array('via' => array('crm')))), $this->camino(), self::REG);
        $this->assertStringContainsString('con tarjeta', $h);
        $this->assertStringContainsString('<b>440 €</b>', $h);
    }

    public function test_se_pregunta_al_middleware_y_si_falla_se_lee_por_la_api(): void
    {
        $GLOBALS['__stic_filters']['sticpa_mw_url'] = 'https://mw.test';
        $GLOBALS['__stic_filters']['sticpa_mw_secret'] = str_repeat('s', 40);
        $vistas = array();
        $responde = array('status' => 200, 'body' => json_encode($this->familia()), 'error' => '');
        $GLOBALS['sticpa_mw_http'] = function ($url, $raw) use (&$vistas, &$responde) {
            $vistas[] = array($url, json_decode($raw, true));
            return $responde;
        };
        $this->assertInstanceOf(SticpaPagoLector::class, sticpa_pago_lee(self::EV, array('doc' => '12.345.678-z')));
        $this->assertStringEndsWith('/plugin/v1/pagos-evento', $vistas[0][0]);
        $this->assertSame(array('evento' => self::EV, 'doc' => '12345678Z'), $vistas[0][1]);
        $this->assertFalse(sticpa_pago_lee(self::EV, array('doc' => '12')));
        $this->assertCount(1, $vistas);
        $responde['body'] = '{"encontrada":false}';
        $this->assertFalse(sticpa_pago_lee(self::EV, array('doc' => '12345678Z')));
        $responde = array('status' => 503, 'body' => '{}', 'error' => '');
        $this->assertNull(sticpa_pago_lee(self::EV, array('doc' => '12345678Z')));
        unset($GLOBALS['sticpa_mw_http'], $GLOBALS['__stic_filters']['sticpa_mw_url'], $GLOBALS['__stic_filters']['sticpa_mw_secret']);
    }

    public function test_los_botones_dicen_que_estan_trabajando(): void
    {
        foreach (array(sticpa_pago_form_html($this->camino()), sticpa_pago_ver_html($this->aPlazos(), $this->camino(), self::REG)) as $h) {
            $this->assertStringContainsString('is-loading', $h);
            $this->assertStringContainsString('button-spinner', $h);
        }
    }

    public function test_los_dni_que_no_estan_gastan_antes_los_intentos(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        for ($i = 0; $i < 10; $i++) {
            $this->assertTrue(sticpa_pago_puede());
            sticpa_pago_gasta(3);
        }
        $this->assertFalse(sticpa_pago_puede());
        unset($_SERVER['REMOTE_ADDR']);
    }

    public function test_quien_ya_estaba_paga_desde_su_correo_y_no_en_pantalla(): void
    {
        $h = sticpa_ext_pay_done_html(new FakePagoCrm(), $this->event(), array('textos' => array('pago' => '')), array('pago' => 'tarjeta', 'correo' => '1'), 'x');
        $this->assertStringContainsString('correo', $h);
        $this->assertStringNotContainsString('<form', $h);
    }
}
