<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FormularioEventoTest.php';

/**
 * EL FORMULARIO DEL FESTIVAL SAMUEL (inc/stic-formulario-samuel.php). Lo que no
 * se puede aflojar: con el DNI solo se enseña lo justo y tapado, lo entero pide
 * además la fecha de nacimiento, hay topes y un menor que se apunta solo no
 * queda como autorizado.
 */
class FormularioSamuelTest extends TestCase
{
    const DOC = '00000000T';

    protected function setUp(): void
    {
        $GLOBALS['__stic_transients'] = array();
    }

    private function crm()
    {
        $crm = new FakeFevCrm();
        $crm->contacts[] = array('id' => 'ana', 'doc' => self::DOC, 'first' => 'Lucía', 'last' => 'García Pérez', 'birth' => '2005-03-10', 'roles' => '^participante^');
        $crm->fichas['ana'] = array('first_name' => 'Lucía', 'last_name' => 'García Pérez', 'birthdate' => '2005-03-10',
            'email1' => 'lucia.garcia@example.com', 'phone_mobile' => '600 000 127', 'assigned_user_id' => '00000cd2-159a-eef9-3639-68cd21b90b6a');
        return $crm;
    }

    public function test_para_ver_lo_entero_hace_falta_ademas_el_nacimiento(): void
    {
        $crm = $this->crm();
        $this->assertSame('Lucía', sticpa_samuel_buscar($crm, self::DOC)['first_name']);
        $this->assertNull(sticpa_samuel_buscar($crm, '12345678Z'));
        $this->assertNull(sticpa_samuel_buscar($crm, self::DOC, '2005-03-11'));
        $this->assertNull(sticpa_samuel_buscar($crm, self::DOC, ''));
        $datos = sticpa_samuel_datos(sticpa_samuel_buscar($crm, self::DOC, '2005-03-10'));
        $this->assertSame(array('Lucía García Pérez', 'lucia.garcia@example.com', '600000127'), array_values($datos));
    }

    public function test_probar_fechas_tiene_tope(): void
    {
        $crm = $this->crm();
        for ($i = 1; $i <= 8; $i++) {
            sticpa_samuel_buscar($crm, self::DOC, '2004-01-0' . $i);
        }
        $this->assertNull(sticpa_samuel_buscar($crm, self::DOC, '2005-03-10'), 'agotados los intentos, ni la buena');
        $this->assertNotNull(sticpa_samuel_buscar($crm, self::DOC), 'apuntarse sigue funcionando');
    }

    public function test_probar_documentos_tiene_tope(): void
    {
        $crm = $this->crm();
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        for ($i = 0; $i < 100; $i++) {
            sticpa_samuel_buscar($crm, self::DOC);
        }
        $this->assertNull(sticpa_samuel_buscar($crm, self::DOC));
        unset($_SERVER['REMOTE_ADDR']);
    }

    public function test_lo_que_se_ensena_va_tapado(): void
    {
        $json = json_encode(sticpa_samuel_mascara($this->crm()->fichas['ana']), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Lucía Gar••• Pér•••', $json);
        $this->assertStringContainsString('luc••••@example.com', $json);
        $this->assertStringContainsString('6•• ••• 127', $json);
        $this->assertStringContainsString('Castellón', $json);
        foreach (array('García', 'lucia.garcia', '600000127', '600 000 127') as $entero) {
            $this->assertStringNotContainsString($entero, $json);
        }
    }

    public function test_quien_ya_esta_no_escribe_sus_datos(): void
    {
        $in = array('p_conocido' => '1', 'p_doc' => self::DOC, 'p_bd' => '10', 'p_bm' => '03', 'p_by' => '2005', 'p_first' => '', 'p_email' => 'nuevo@example.com');
        list($datos, $tapado) = sticpa_samuel_completar($this->crm(), $in);
        $this->assertSame(array('Lucía', 'García Pérez', 'castellon'), array($datos['p_first'], $datos['p_last'], $datos['p_mcm']));
        $this->assertSame('nuevo@example.com', $datos['p_email'], 'lo que escribe manda');
        $this->assertSame('600000127', $datos['p_phone']);
        $this->assertSame('Lucía', $tapado['nombre']);

        $in['p_doc'] = '12345678Z';
        list($datos, $tapado) = sticpa_samuel_completar($this->crm(), $in);
        $this->assertSame($in, $datos);
        $this->assertNull($tapado);
    }

    public function test_con_el_dni_basta_y_la_edad_sale_de_la_ficha(): void
    {
        list($datos, $tapado) = sticpa_samuel_completar($this->crm(), array('p_conocido' => '1', 'p_doc' => self::DOC));
        $this->assertSame(array('10', '03', '2005'), array($datos['p_bd'], $datos['p_bm'], $datos['p_by']));
        $this->assertSame('adulto', $tapado['edad']);
        $this->assertStringNotContainsString('2005', json_encode($tapado), 'la fecha no vuelve a la página');

        $crm = $this->crm();
        $crm->fichas['ana']['birthdate'] = '';
        list($datos, $tapado) = sticpa_samuel_completar($crm, array('p_doc' => self::DOC, 'p_bd' => '10', 'p_bm' => '03', 'p_by' => '2005'));
        $this->assertSame('2005', $datos['p_by'], 'sin fecha en la ficha vale la que escribe');
        $this->assertSame('', $tapado['edad']);
    }

    public function test_un_menor_que_se_apunta_solo_no_queda_autorizado(): void
    {
        $cfg = array('aspecto' => 'samuel', 'preguntas' => array('imagenes' => 'obligatoria', 'salidas' => 'obligatoria'), 'propias' => array(), 'formas_pago' => array());
        $in = array('p_first' => 'Hugo', 'p_last' => 'Sanz', 'p_birth' => '2011-03-10', 'p_doc' => '12345678Z', 'privacy' => '1', 'x_imagenes' => '1',
            't_first' => 'Marta', 't_last' => 'Sanz', 't_doc' => 'X1234567L', 't_phone' => '600222333', 't_email' => 'marta@example.com', 't_rel' => 'mother');
        list($data) = sticpa_ext_parse($in, '2027-01-20');
        $data['autoriza_despues'] = true;
        list($completo, $err) = sticpa_fev_parse($in, $cfg, $data, '2027-01-20');
        $this->assertArrayNotHasKey('x_imagenes', $err);
        $this->assertArrayNotHasKey('x_salidas', $err);
        foreach (array('ajmcm_aut_participar_c', 'ajmcm_cesionimagenes_interne_c', 'ajmcm_actividadesout_c') as $campo) {
            $this->assertArrayNotHasKey($campo, $completo['contacto']);
        }
    }

    public function test_quien_viene_de_otro_sitio_cuelga_de_quien_organiza(): void
    {
        $crm = $this->crm();
        list($data) = sticpa_ext_parse(array('p_first' => 'Noa', 'p_last' => 'Gil', 'p_birth' => '2000-01-01', 'p_doc' => '12345678Z', 'p_mcm' => 'otros', 'privacy' => '1'), '2027-01-20');
        $data['fuera_a_quien_organiza'] = true;
        $event = array('id' => 'ev', 'name' => 'Samuel', 'start' => '2027-04-17', 'owner' => 'deleg-samuel', 'nvl' => null);
        $this->assertTrue(sticpa_ext_register($crm, $event, $data, '2027-01-20', '10:00:00')['ok']);
        $this->assertSame('deleg-samuel', $crm->of('Contacts')[0]['assigned_user_id']);
    }

    public function test_la_pagina_ensena_el_lema_y_no_los_datos(): void
    {
        $event = array('id' => 'aaaaaaaa-1111-2222-3333-444444444444', 'name' => 'Samuel', 'start' => '2027-04-17', 'owner' => 'deleg-samuel', 'nvl' => null);
        $view = sticpa_ext_event_view($event);
        $view['lema'] = 'Nacidos de lo alto';
        $cfg = array('aspecto' => 'samuel', 'precio' => 25.0, 'formas_pago' => array('transferencia'), 'preguntas' => array('talla' => 'obligatoria'),
            'propias' => array(), 'textos' => array('intro' => '', 'pago' => '', 'final' => ''));
        $state = array('values' => array('p_conocido' => '1', 'p_doc' => self::DOC), 'errors' => array(), 'msg' => '', 'done' => false, 'cfg' => $cfg,
            'conocido' => sticpa_samuel_mascara($this->crm()->fichas['ana']));
        $html = sticpa_samuel_page_html($event, $view, $state);
        $this->assertStringContainsString('<h1>Nacidos de lo alto</h1>', $html);
        $this->assertStringContainsString('name="x_talla" value="XXXL"', $html);
        $this->assertStringNotContainsString('name="authorize"', $html);
        $this->assertStringNotContainsString('lucia.garcia', $html);
        $this->assertStringNotContainsString('García', $html);
    }
}
