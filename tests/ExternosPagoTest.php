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
        $this->assertStringContainsString('persona a persona', $h);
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
