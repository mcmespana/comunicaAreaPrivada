<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExternosTest.php';
require_once __DIR__ . '/../inc/stic-formatter.php';
require_once __DIR__ . '/../inc/stic-record-view.php';
require_once __DIR__ . '/../inc/stic-events.php';
require_once __DIR__ . '/../inc/stic-registrations.php';
if (!function_exists('is_email')) {
    function is_email($s) { return filter_var($s, FILTER_VALIDATE_EMAIL); }
}

/** El CRM falso de ExternosTest, que además sabe leer una ficha y los compromisos de una inscripción. */
class FakeFevCrm extends FakeExtCrm
{
    public $fichas = array();        // contactId => [campo => valor]
    public $sinFicha = false;

    public function call($method, $p, $url)
    {
        if ($method === 'get_entry' && $p['module_name'] === 'Contacts') {
            if ($this->sinFicha) {
                return null;
            }
            $nvl = new stdClass();
            foreach (array('id' => $p['id']) + ($this->fichas[$p['id']] ?? array()) as $k => $v) {
                $nvl->$k = (object) array('name' => $k, 'value' => $v);
            }
            return (object) array('entry_list' => array((object) array('name_value_list' => $nvl)));
        }
        return parent::call($method, $p, $url);
    }

    public function getRelatedElementsForLoggedUser($p)
    {
        return array();
    }

    public function of($module)
    {
        return array_values(array_map(function ($w) { return $w[1]; }, array_filter($this->writes, function ($w) use ($module) { return $w[0] === $module; })));
    }
}

/**
 * EL FORMULARIO COMPLETO DE UN EVENTO (inc/stic-formulario-evento.php,
 * 24/12/2026). Lo que no se puede aflojar: sin configuración válida sale el
 * corto, una configuración de otra delegación no manda, a quien ya está en
 * Comunica no se le toca la ficha, la salud pide su consentimiento y el pago es
 * un solo compromiso sin mandar el IBAN en la inscripción.
 */
class FormularioEventoTest extends TestCase
{
    const TODAY = '2027-05-10';
    const EV = 'aaaaaaaa-1111-2222-3333-444444444444';
    private $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fev-' . getmypid();
        @mkdir($this->dir);
        $GLOBALS['__fev_dir'] = $this->dir;
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*'));
        @rmdir($this->dir);
    }

    private function event($price = '180')
    {
        return array('id' => self::EV, 'name' => 'Campamento', 'start' => '2027-07-05', 'owner' => 'deleg-cs', 'nvl' => (object) array(
            'price' => (object) array('value' => $price), 'name' => (object) array('value' => 'Campamento')));
    }

    private function cfg(array $extra = array(), $price = 180.0)
    {
        return $extra + array(
            'clave' => 'evento-' . self::EV, 'tipo' => 'evento', 'evento' => self::EV, 'asignado' => 'deleg-cs', 'nombre' => 'Campamento',
            'preguntas' => array('doc' => 'obligatoria', 'genero' => 'obligatoria', 'talla' => 'obligatoria', 'curso' => 'obligatoria', 'direccion' => 'opcional',
                'tutor2' => 'opcional', 'alergias' => 'obligatoria', 'medicacion' => 'opcional', 'salidas' => 'obligatoria', 'imagenes' => 'obligatoria'),
            'propias' => array(array('texto' => '¿En qué parada sube?', 'opciones' => array('Castellón', 'Nules'), 'obligatoria' => true)),
            'formas_pago' => array('cargo_cuenta', 'transferencia'),
            'textos' => array('intro' => '', 'pago' => '', 'final' => ''),
            'precio' => $price,
        );
    }

    private function in(array $extra = array())
    {
        return $extra + array(
            'p_first' => 'Hugo', 'p_last' => 'Sanz', 'p_birth' => '2015-03-10', 'x_sin_doc' => '1', 'p_gender' => 'male', 'x_talla' => '12', 'x_curso' => '6_primaria',
            't_first' => 'Marta', 't_last' => 'Sanz', 't_doc' => 'X1234567L', 't_phone' => '+34600222333', 't_email' => 'marta@example.com', 't_rel' => 'mother',
            'x_alergias_si' => '1', 'x_alergias' => "Frutos secos.\nLleva adrenalina", 'x_salud_ok' => '1', 'x_salidas' => '1', 'x_imagenes' => '0',
            'x_propia_1' => 'Nules', 'x_pago' => 'cargo_cuenta', 'x_iban' => 'es91 2100 0418 4502 0005 1332', 'authorize' => '1', 'privacy' => '1',
        );
    }

    private function parse(array $in, array $cfg)
    {
        list($d, $err) = sticpa_ext_parse($in, self::TODAY);
        list($d['completo'], $mas) = sticpa_fev_parse($in, $cfg, $d, self::TODAY);
        return array($d, $err + $mas);
    }

    private function guarda(array $versiones)
    {
        file_put_contents($this->dir . '/evento-' . self::EV . '.json', json_encode(array('revision' => 1, 'versiones' => $versiones)));
    }

    private function lee($today = self::TODAY)
    {
        add_filter('sticpa_fev_carpeta', function () { return $GLOBALS['__fev_dir']; });
        return sticpa_fev_config($this->event(), $today);
    }

    public function test_sin_fichero_o_con_uno_ajeno_sale_el_corto(): void
    {
        $this->assertNull($this->lee());
        file_put_contents($this->dir . '/evento-' . self::EV . '.json', '{roto');
        $this->assertNull($this->lee());
        $this->guarda(array(array('desde' => '2027-01-01', 'config' => $this->cfg(array('asignado' => 'otra-delegacion')))));
        $this->assertNull($this->lee());
        $this->guarda(array());
        $this->assertNull($this->lee());
    }

    public function test_con_tarjeta_el_documento_se_pregunta_y_va_como_tarjeta(): void
    {
        $cfg = $this->cfg(array('formas_pago' => array('tarjeta'), 'preguntas' => array('doc' => 'no')));
        list(, $err) = $this->parse($this->in(array('p_doc' => '', 'x_pago' => 'tarjeta', 'p_birth' => '1990-05-01', 'p_by' => '')), $cfg);
        $this->assertSame('Para pagar con tarjeta hace falta el DNI o NIE de quien paga.', $err['x_pago'] ?? '');
    }

    public function test_manda_la_version_del_dia_y_el_precio_del_evento(): void
    {
        $this->guarda(array(
            array('desde' => '2027-01-01', 'config' => $this->cfg(array('nombre' => 'Vieja'))),
            array('desde' => '2027-05-01', 'config' => $this->cfg(array('nombre' => 'Hoy', 'precio' => 1))),
            array('desde' => '2027-06-01', 'config' => $this->cfg(array('nombre' => 'Futura'))),
        ));
        $c = $this->lee();
        $this->assertSame('Hoy', $c['nombre']);
        $this->assertSame(180.0, $c['precio']);
        $this->assertNull($this->lee('2026-12-31'));
    }

    public function test_un_nino_nuevo_queda_con_todo_y_un_solo_compromiso(): void
    {
        list($d, $err) = $this->parse($this->in(), $this->cfg());
        $this->assertSame(array(), $err);
        $crm = new FakeFevCrm();
        $this->assertTrue(sticpa_ext_register($crm, $this->event(), $d, self::TODAY, '10:00:00')['ok']);

        list($hijo) = $crm->of('Contacts');
        $this->assertSame('^externo^', $hijo['stic_relationship_type_c']);
        $this->assertSame('12', $hijo['ajmcm_tallas_c']);
        $this->assertSame("Frutos secos.\nLleva adrenalina", $hijo['ajmcm_descripcion_allergies__c']);
        $this->assertSame('1', $hijo['ajmcm_datossalud_c']);
        $this->assertSame('1', $hijo['ajmcm_aut_participar_c']);
        $this->assertSame('0', $hijo['ajmcm_cesionimagenes_interne_c']);

        list($reg) = $crm->of('stic_Registrations');
        $this->assertSame('6_primaria', $reg['ajmcm_curso_escolar_c']);
        $this->assertSame('Nules', $reg['ajmcm_respuesta_1_c']);
        $this->assertSame('600222333', $reg['ajmcm_tutor1_phone_c']);
        $this->assertStringNotContainsString(STICPA_FEV_DISTINTO, $reg['description']);
        $this->assertStringNotContainsString('Frutos', $reg['description']);
        // El IBAN del tutor en la inscripción dispararía el automatismo del CRM: cobraría dos veces.
        $this->assertArrayNotHasKey('ajmcm_tutor1_iban_c', $reg);
        $this->assertArrayNotHasKey('ajmcm_registration_amount_c', $reg);

        $pagos = $crm->of('stic_Payment_Commitments');
        $this->assertCount(1, $pagos);
        $this->assertSame('180', $pagos[0]['amount']);
        $this->assertSame('direct_debit', $pagos[0]['payment_method']);
        $this->assertSame('ES9121000418450200051332', $pagos[0]['bank_account']);
        $this->assertSame('deleg-cs', $pagos[0]['assigned_user_id']);
        $this->assertStringContainsString('Hugo Sanz', $pagos[0]['name']);
        $this->assertStringContainsString('el formulario del evento', $pagos[0]['description']);
        // Paga la madre y es para Hugo.
        $this->assertContains(array('stic_Payment_Commitments', 'stic_payment_commitments_contacts'), $crm->links);
        $this->assertContains(array('stic_Payment_Commitments', 'stic_payment_commitments_contacts_1'), $crm->links);
    }

    public function test_la_pregunta_condicional_solo_se_pide_y_se_guarda_si_toca(): void
    {
        $preguntas = array(
            array('texto' => '¿Vas a actuar?', 'opciones' => array('Sí', 'No'), 'obligatoria' => true),
            array('texto' => '¿Picnic?', 'opciones' => array('Sí', 'No'), 'obligatoria' => false),
            array('texto' => '¿Con qué grupo?', 'opciones' => array(), 'obligatoria' => true, 'solo_si' => array('pregunta' => 1, 'es' => 'Sí')),
        );
        $cfg = $this->cfg(array('propias' => $preguntas));

        // No actúa: ni falta el grupo ni se guarda lo que venga escrito.
        list($d, $err) = $this->parse($this->in(array('x_propia_1' => 'No', 'x_propia_3' => 'Los de siempre')), $cfg);
        $this->assertArrayNotHasKey('x_propia_3', $err);
        $this->assertSame(array(), $d['completo']['respuestas']);

        // Actúa: el grupo es obligatorio y se guarda.
        list(, $err) = $this->parse($this->in(array('x_propia_1' => 'Sí')), $cfg);
        $this->assertArrayHasKey('x_propia_3', $err);
        list($d, $err) = $this->parse($this->in(array('x_propia_1' => 'Sí', 'x_propia_3' => 'Los de siempre')), $cfg);
        $this->assertArrayNotHasKey('x_propia_3', $err);
        $this->assertSame(array('¿Con qué grupo? → Los de siempre'), $d['completo']['respuestas']);
    }

    public function test_de_la_tercera_pregunta_propia_en_adelante_la_respuesta_va_a_la_descripcion(): void
    {
        $preguntas = array();
        foreach (array('¿Parada?', '¿Picnic?', '¿Vas a actuar?') as $texto) {
            $preguntas[] = array('texto' => $texto, 'opciones' => array(), 'obligatoria' => true);
        }
        list($d, $err) = $this->parse($this->in(array('x_propia_1' => 'Nules', 'x_propia_2' => 'Sí', 'x_propia_3' => 'Con mi grupo')), $this->cfg(array('propias' => $preguntas)));
        $this->assertSame(array(), $err);
        $crm = new FakeFevCrm();
        $this->assertTrue(sticpa_ext_register($crm, $this->event(), $d, self::TODAY, '10:00:00')['ok']);
        list($reg) = $crm->of('stic_Registrations');
        $this->assertSame('Sí', $reg['ajmcm_respuesta_2_c']);
        $this->assertArrayNotHasKey('ajmcm_respuesta_3_c', $reg);
        $this->assertStringContainsString("Más respuestas:\n- ¿Vas a actuar? → Con mi grupo", $reg['description']);
    }

    public function test_a_quien_ya_esta_no_se_le_toca_la_ficha_y_se_apunta_lo_distinto(): void
    {
        $crm = new FakeFevCrm();
        $crm->contacts[] = array('id' => 'c1', 'doc' => '', 'first' => 'Hugo', 'last' => 'Sanz', 'birth' => '2015-03-10', 'roles' => '^participante_mic_com^');
        $crm->fichas['c1'] = array('stic_gender_c' => 'male', 'ajmcm_tallas_c' => '10', 'ajmcm_descripcion_allergies__c' => 'Ninguna.',
            'ajmcm_actividadesout_c' => '1', 'ajmcm_cesionimagenes_interne_c' => '1');
        list($d) = $this->parse($this->in(array('x_pago' => 'transferencia')), $this->cfg());
        $res = sticpa_ext_register($crm, $this->event(), $d, self::TODAY, '10:00:00');
        $this->assertTrue($res['inside']);
        $this->assertSame(array(), $crm->of('Contacts'));
        list($reg) = $crm->of('stic_Registrations');
        $this->assertSame("Formulario del evento enviado por Marta Sanz (madre) el 10/05/2027.\n" . STICPA_FEV_DISTINTO
            . "\n- Talla de camiseta: 12\n- Alergias: Frutos secos. / Lleva adrenalina\n- Uso de su imagen: No", $reg['description']);
        $this->assertSame('transfer_received', $crm->of('stic_Payment_Commitments')[0]['payment_method']);
        $this->assertArrayNotHasKey('bank_account', $crm->of('stic_Payment_Commitments')[0]);
    }

    public function test_un_no_tiene_nada_contra_una_ficha_con_alergias_se_dice(): void
    {
        $crm = new FakeFevCrm();
        $crm->contacts[] = array('id' => 'c1', 'doc' => '', 'first' => 'Hugo', 'last' => 'Sanz', 'birth' => '2015-03-10', 'roles' => '^grupo^');
        $crm->fichas['c1'] = array('ajmcm_descripcion_allergies__c' => 'Polen');
        list($d) = $this->parse($this->in(array('x_alergias_si' => '0', 'x_alergias' => 'texto olvidado')), $this->cfg());
        sticpa_ext_register($crm, $this->event(), $d, self::TODAY, '10:00:00');
        $desc = $crm->of('stic_Registrations')[0]['description'];
        $this->assertStringContainsString('- Alergias: ha contestado que no tiene nada', $desc);
        $this->assertStringNotContainsString('olvidado', $desc);
        // La ficha no se puede leer: más vale repetir que callarse algo.
        $crm = new FakeFevCrm();
        $crm->sinFicha = true;
        $crm->contacts[] = array('id' => 'c1', 'doc' => '', 'first' => 'Hugo', 'last' => 'Sanz', 'birth' => '2015-03-10', 'roles' => '^grupo^');
        list($d) = $this->parse($this->in(), $this->cfg());
        sticpa_ext_register($crm, $this->event(), $d, self::TODAY, '10:00:00');
        $this->assertStringContainsString('- Alergias: Frutos secos.', $crm->of('stic_Registrations')[0]['description']);
    }

    public function test_en_una_ficha_de_fuera_solo_se_rellena_lo_vacio(): void
    {
        $crm = new FakeFevCrm();
        $crm->contacts[] = array('id' => 'x1', 'doc' => '', 'first' => 'Hugo', 'last' => 'Sanz', 'birth' => '2015-03-10', 'roles' => '^externo^');
        $crm->fichas['x1'] = array('ajmcm_tallas_c' => '10', 'ajmcm_aut_participar_c' => '0');
        list($d) = $this->parse($this->in(), $this->cfg());
        sticpa_ext_register($crm, $this->event(), $d, self::TODAY, '10:00:00');
        $c = $crm->of('Contacts')[0];
        $this->assertSame('x1', $c['id']);
        $this->assertArrayNotHasKey('ajmcm_tallas_c', $c);
        $this->assertSame('1', $c['ajmcm_aut_participar_c']);
        $this->assertStringContainsString('Frutos secos', $c['ajmcm_descripcion_allergies__c']);
        $desc = $crm->of('stic_Registrations')[0]['description'];
        $this->assertStringContainsString('- Talla de camiseta: 12', $desc);
        $this->assertStringNotContainsString('Alergias', $desc);
    }

    public function test_lo_obligatorio_se_pide(): void
    {
        $vacio = array('p_first' => 'Hugo', 'p_last' => 'Sanz', 'p_birth' => '2015-03-10', 't_first' => 'M', 't_last' => 'S', 't_doc' => 'X1234567L', 't_rel' => 'mother',
            'authorize' => '1', 'privacy' => '1');
        list(, $err) = $this->parse($vacio, $this->cfg());
        foreach (array('p_doc', 'p_gender', 'x_talla', 'x_curso', 't_phone', 't_email', 'x_alergias_si', 'x_salidas', 'x_imagenes', 'x_propia_1', 'x_pago') as $k) {
            $this->assertArrayHasKey($k, $err);
        }
        foreach (array('x_calle', 'p_phone', 'p_email', 'x_salud_ok', 'x_t2_first') as $k) {
            $this->assertArrayNotHasKey($k, $err);
        }
    }

    public function test_salud_sin_consentimiento_no_y_media_direccion_tampoco(): void
    {
        list($d, $err) = $this->parse($this->in(array('x_salud_ok' => '', 'x_calle' => 'Mayor 1', 'x_iban' => 'ES00')), $this->cfg());
        $this->assertArrayHasKey('x_salud_ok', $err);
        $this->assertArrayHasKey('x_cp', $err);
        $this->assertArrayHasKey('x_iban', $err);
        $this->assertArrayNotHasKey('ajmcm_datossalud_c', $d['completo']['contacto']);
    }

    public function test_un_adulto_deja_su_telefono_y_su_correo_y_no_hay_tutor(): void
    {
        $in = $this->in(array('p_birth' => '1990-05-01', 'p_doc' => '12345678Z', 'x_t2' => '1'));
        list(, $err) = $this->parse($in, $this->cfg());
        $this->assertSame(array('p_phone', 'p_email'), array_keys($err));
        list($d, $err) = $this->parse($in + array('p_phone' => '600111222', 'p_email' => 'a@example.com'), $this->cfg());
        $this->assertSame(array(), $err);
        $this->assertArrayNotHasKey('ajmcm_aut_participar_c', $d['completo']['contacto']);
    }

    public function test_el_segundo_tutor_va_a_la_inscripcion(): void
    {
        $in = $this->in(array('x_t2' => '1', 'x_t2_first' => 'Joan', 'x_t2_last' => 'Sanz', 'x_t2_rel' => 'father', 'x_t2_phone' => '+33612345678', 'x_t2_email' => 'joan@example.com'));
        list($d, $err) = $this->parse($in, $this->cfg());
        $this->assertSame(array(), $err);
        $this->assertSame('Joan', $d['completo']['inscripcion']['ajmcm_tutor2_firstname_c']);
        $this->assertSame('father', $d['completo']['inscripcion']['ajmcm_tutor2_relationship_c']);
        // No cabe en su campo (10 caracteres): se dice en la descripción en vez de cortarlo.
        $this->assertArrayNotHasKey('ajmcm_tutor2_phone_c', $d['completo']['inscripcion']);
        $this->assertSame(array('Teléfono del segundo tutor/a: +33612345678'), $d['completo']['avisos']);
    }

    public function test_el_telefono_de_urgencias_es_de_otra_persona_y_va_a_la_ficha(): void
    {
        $cfg = $this->cfg();
        $cfg['preguntas']['emergencia'] = 'obligatoria';
        $this->assertSame(array('x_emergencia'), array_keys($this->parse($this->in(), $cfg)[1]));
        // El mismo de la madre, escrito de otra forma.
        $this->assertSame(array('x_emergencia'), array_keys($this->parse($this->in(array('x_emergencia' => '600 22 23 33')), $cfg)[1]));
        list($d, $err) = $this->parse($this->in(array('x_emergencia' => '964 200 300')), $cfg);
        $this->assertSame(array(), $err);
        $crm = new FakeFevCrm();
        sticpa_ext_register($crm, $this->event(), $d, self::TODAY, '10:00:00');
        $this->assertSame('964200300', $crm->of('Contacts')[0]['phone_other']);
        $this->assertStringContainsString('name="x_emergencia"', $this->html($cfg));
        // Sin preguntarlo, lo que llegue no entra.
        $this->assertArrayNotHasKey('phone_other', $this->parse($this->in(array('x_emergencia' => '964200300')), $this->cfg())[0]['completo']['contacto']);
    }

    public function test_el_plazo_del_evento_cierra_el_formulario_completo(): void
    {
        $e = $this->event();
        $this->assertTrue(sticpa_fev_en_plazo($e, self::TODAY));
        $e['nvl']->ajmcm_start_inscripcion_c = (object) array('value' => '2027-05-01');
        $e['nvl']->ajmcm_end_inscripcion_c = (object) array('value' => '2027-05-10');
        $this->assertTrue(sticpa_fev_en_plazo($e, '2027-05-10'));
        $this->assertFalse(sticpa_fev_en_plazo($e, '2027-05-11'));
        $this->assertFalse(sticpa_fev_en_plazo($e, '2027-04-30'));
    }

    public function test_una_opcion_inventada_no_entra(): void
    {
        list($d, $err) = $this->parse($this->in(array('x_propia_1' => 'Marte', 'x_talla' => 'XXXXL', 'x_curso' => 'na')), $this->cfg());
        $this->assertSame(array('x_talla', 'x_curso', 'x_propia_1'), array_keys($err));
        $this->assertArrayNotHasKey('ajmcm_respuesta_1_c', $d['completo']['inscripcion']);
    }

    public function test_sin_precio_no_se_habla_de_pagar(): void
    {
        $cfg = $this->cfg(array('formas_pago' => array()), 0.0);
        list($d, $err) = $this->parse($this->in(array('x_pago' => '', 'x_iban' => '')), $cfg);
        $this->assertSame(array(), $err);
        $this->assertNull($d['completo']['pago']);
        $html = $this->html($cfg);
        $this->assertStringNotContainsString('El pago', $html);
    }

    public function test_la_pagina_ensena_solo_lo_configurado(): void
    {
        $html = $this->html($this->cfg());
        foreach (array('x_talla', 'x_curso', 'x_calle', 'x_alergias_si', 'x_medicacion', 'x_salidas', 'x_imagenes', 'x_propia_1', 'x_pago', 'x_iban', 'x_t2_first') as $k) {
            $this->assertStringContainsString('name="' . $k . '"', $html);
        }
        foreach (array('x_centro', 'x_clase', 'x_enfermedades', 'x_solo_a_casa') as $k) {
            $this->assertStringNotContainsString('name="' . $k . '"', $html);
        }
        // El consentimiento de salud no viene marcado, ni las autorizaciones elegidas.
        $this->assertStringContainsString('name="x_salud_ok" value="1">', $html);
        $this->assertStringNotContainsString('name="x_imagenes" value="1" checked', $html);
        $this->assertStringContainsString('/area-privada/', $html);
        // Sin «móvil» ni «correo» en el formulario, solo se enseñan a mayores de edad.
        $this->assertSame(2, substr_count($html, '<div class="field" data-adulto>'));
    }

    public function test_los_textos_se_escapan(): void
    {
        $html = $this->html($this->cfg(array('textos' => array('intro' => '<script>x</script>', 'pago' => '<b>y</b>', 'final' => ''),
            'propias' => array(array('texto' => '<i>q</i>', 'opciones' => array(), 'obligatoria' => false)))));
        $this->assertStringNotContainsString('<script>x', $html);
        $this->assertStringNotContainsString('<b>y', $html);
        $this->assertStringNotContainsString('<i>q', $html);
    }

    private function html(array $cfg)
    {
        return sticpa_ext_page_html($this->event(), array('values' => array(), 'errors' => array(), 'msg' => '', 'done' => false, 'cfg' => $cfg));
    }
}
