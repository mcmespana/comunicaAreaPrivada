<?php

use PHPUnit\Framework\TestCase;

/**
 * PERSONAS DE FUERA (inc/stic-externos.php, 20/12/2026): la página pública que
 * apunta a alguien que no está en Comunica a un evento. Lo que no se puede
 * aflojar: quien ya está en Comunica no se crea, una ficha de fuera se
 * reaprovecha, el menor lleva tutor y autorización, y todo va a la delegación
 * del evento con el papel «Externo».
 */
class FakeExtCrm
{
    public $session_id = 's';
    public $url = 'u';
    public $contacts = array();      // [ ['id','doc','first','last','birth','roles'] ]
    public $registered = array();    // contactId => [eventIds]
    public $writes = array();
    public $links = array();
    public $broken = false;          // el CRM rechaza la consulta (como el 20/12/2026)
    public $queries = array();
    private $n = 0;

    public function call($method, $p, $url)
    {
        if ($method === 'get_entry_list' && $p['module_name'] === 'Contacts') {
            $q = $p['query'];
            $this->queries[] = $q;
            if ($this->broken) {
                return (object) array('name' => 'Invalid Session ID', 'number' => 11, 'description' => 'x');
            }
            $out = array();
            foreach ($this->contacts as $c) {
                $byDoc = $c['doc'] !== '' && strpos($q, "(stic_identification_number_c = '" . $c['doc'] . "')") !== false;
                $byName = strpos($q, "contacts.first_name = '" . $c['first'] . "' AND contacts.last_name = '" . $c['last'] . "' AND contacts.birthdate = '" . $c['birth'] . "'") !== false;
                if ($byDoc || $byName) {
                    $out[] = $this->entry(array('id' => $c['id'], 'stic_relationship_type_c' => $c['roles'], 'stic_identification_number_c' => $c['doc']));
                }
            }
            return (object) array('entry_list' => $out);
        }
        if ($method === 'get_relationships' && $p['module_name'] === 'Contacts') {
            $out = array();
            foreach ($this->registered[$p['module_id']] ?? array() as $ev) {
                $out[] = $this->entry(array('id' => 'reg-' . $ev));
            }
            return (object) array('entry_list' => $out);
        }
        if ($method === 'get_relationships' && $p['module_name'] === 'stic_Registrations') {
            return (object) array('entry_list' => array($this->entry(array('id' => substr($p['module_id'], 4)))));
        }
        return null;
    }

    public function set_entry($module, $row)
    {
        $id = strtolower($module) . '-' . (++$this->n);
        $this->writes[] = array($module, $row);
        return $id;
    }

    public function set_relationship($module, $id, $link, $ids)
    {
        $this->links[] = array($module, $link);
        return (object) array('created' => 1);
    }

    private function entry(array $f)
    {
        $nvl = new stdClass();
        foreach ($f as $k => $v) {
            $nvl->$k = (object) array('name' => $k, 'value' => $v);
        }
        return (object) array('name_value_list' => $nvl);
    }
}

class ExternosTest extends TestCase
{
    const TODAY = '2026-12-20';
    private $event = array('id' => 'ev-1', 'name' => 'Cena de Navidad', 'start' => '2026-12-21', 'owner' => 'deleg-cs');

    private function adult(array $extra = array())
    {
        return $extra + array(
            'p_first' => 'Lucía', 'p_last' => 'García Pérez', 'p_birth' => '1990-05-01', 'p_gender' => 'female',
            'p_doc' => '12345678-z', 'p_phone' => '600 111 222', 'p_email' => '', 'privacy' => '1',
        );
    }

    private function kid(array $extra = array())
    {
        return $extra + array(
            'p_first' => 'Hugo', 'p_last' => 'Sanz', 'p_birth' => '2015-03-10', 'p_doc' => '',
            't_first' => 'Marta', 't_last' => 'Sanz', 't_doc' => 'X1234567L', 't_phone' => '600222333', 't_rel' => 'mother',
            'authorize' => '1', 'privacy' => '1',
        );
    }

    public function test_el_papel_externo_solo_si_no_tiene_otro(): void
    {
        $this->assertTrue(sticpa_ext_is_external('^externo^'));
        $this->assertFalse(sticpa_ext_is_external('^externo^,^participante_mic_com^'));
        $this->assertFalse(sticpa_ext_is_external(''));
    }

    public function test_documentos(): void
    {
        $this->assertSame('nif', sticpa_ext_doc_type('12345678Z'));
        $this->assertSame('nie', sticpa_ext_doc_type('X1234567L'));
        $this->assertSame('passport', sticpa_ext_doc_type('AB123456'));
        $this->assertFalse(sticpa_ext_doc_letter_wrong('12345678Z'));
        $this->assertTrue(sticpa_ext_doc_letter_wrong('12345678A'));
        $this->assertFalse(sticpa_ext_doc_letter_wrong('X1234567L'));
    }

    public function test_los_nombres_no_rompen_la_consulta(): void
    {
        $this->assertSame("O''Neill", sticpa_ext_q(sticpa_ext_name("O'Neill")));
        $this->assertSame("Ana'' OR  --", sticpa_ext_q(sticpa_ext_name("Ana' OR 1=1 --")));
    }

    public function test_un_adulto_valido(): void
    {
        list($d, $err) = sticpa_ext_parse($this->adult(), self::TODAY);
        $this->assertSame(array(), $err);
        $this->assertFalse($d['minor']);
        $this->assertSame('12345678Z', $d['person']['doc']);
        $this->assertNull($d['tutor']);
    }

    public function test_un_menor_pide_tutor_y_autorizacion(): void
    {
        list(, $err) = sticpa_ext_parse($this->kid(array('authorize' => '', 't_doc' => '')), self::TODAY);
        $this->assertArrayHasKey('authorize', $err);
        $this->assertArrayHasKey('t_doc', $err);
        list($d, $err) = sticpa_ext_parse($this->kid(), self::TODAY);
        $this->assertSame(array(), $err);
        $this->assertTrue($d['minor']);
    }

    public function test_desde_los_14_el_documento_es_obligatorio(): void
    {
        list(, $err) = sticpa_ext_parse($this->kid(array('p_birth' => '2010-01-01')), self::TODAY);
        $this->assertArrayHasKey('p_doc', $err);
    }

    public function test_sin_privacidad_no(): void
    {
        list(, $err) = sticpa_ext_parse($this->adult(array('privacy' => '')), self::TODAY);
        $this->assertArrayHasKey('privacy', $err);
    }

    public function test_quien_ya_esta_en_comunica_se_apunta_con_su_ficha(): void
    {
        $crm = new FakeExtCrm();
        $crm->contacts[] = array('id' => 'c1', 'doc' => '12345678Z', 'first' => 'x', 'last' => 'y', 'birth' => '', 'roles' => '^participante_mic_com^');
        list($d) = sticpa_ext_parse($this->adult(), self::TODAY);
        $res = sticpa_ext_register($crm, $this->event, $d, self::TODAY, '20:00:00');
        $this->assertSame(array('ok' => true, 'inside' => true, 'id' => 'stic_registrations-1', 'nueva' => false), $res);
        // Su ficha no se toca: solo la inscripción, de quien organiza.
        $this->assertCount(1, $crm->writes);
        $this->assertSame('stic_Registrations', $crm->writes[0][0]);
        $this->assertSame('c1', $crm->writes[0][1]['stic_registrations_contactscontacts_ida']);
        $this->assertSame('deleg-cs', $crm->writes[0][1]['assigned_user_id']);

        $crm->writes = array();
        $crm->registered['c1'] = array('ev-1');
        $this->assertSame('registered', sticpa_ext_register($crm, $this->event, $d, self::TODAY, '20:00:00')['code']);
        $this->assertSame(array(), $crm->writes);
    }

    public function test_tambien_por_nombre_y_nacimiento_y_sin_tocar_su_familia(): void
    {
        $crm = new FakeExtCrm();
        $crm->contacts[] = array('id' => 'c1', 'doc' => '', 'first' => 'Hugo', 'last' => 'Sanz', 'birth' => '2015-03-10', 'roles' => '^participante_mic_com^');
        list($d) = sticpa_ext_parse($this->kid(), self::TODAY);
        $res = sticpa_ext_register($crm, $this->event, $d, self::TODAY, '20:00:00');
        $this->assertTrue($res['inside']);
        $mods = array_map(function ($w) { return $w[0]; }, $crm->writes);
        $this->assertSame(array('stic_Registrations'), $mods);
        $this->assertSame('X1234567L', $crm->writes[0][1]['ajmcm_tutor1_dni_c']);
    }

    public function test_mismo_nombre_y_nacimiento_con_otro_documento_es_otra_persona(): void
    {
        $crm = new FakeExtCrm();
        $crm->contacts[] = array('id' => 'c1', 'doc' => '87654321X', 'first' => 'Lucía', 'last' => 'García Pérez', 'birth' => '1990-05-01', 'roles' => '^grupo^');
        list($d) = sticpa_ext_parse($this->adult(), self::TODAY);
        $res = sticpa_ext_register($crm, $this->event, $d, self::TODAY, '20:00:00');
        $this->assertFalse($res['inside']);
        $this->assertSame('Contacts', $crm->writes[0][0]);
    }

    public function test_si_el_crm_no_contesta_bien_no_se_crea_nada(): void
    {
        $crm = new FakeExtCrm();
        $crm->broken = true;
        list($d) = sticpa_ext_parse($this->adult(), self::TODAY);
        $this->assertSame(array('ok' => false, 'code' => 'crm'), sticpa_ext_register($crm, $this->event, $d, self::TODAY, '20:00:00'));
        $this->assertSame(array(), $crm->writes);
    }

    public function test_el_documento_y_el_nombre_van_en_consultas_separadas(): void
    {
        $crm = new FakeExtCrm();
        list($d) = sticpa_ext_parse($this->adult(), self::TODAY);
        sticpa_ext_register($crm, $this->event, $d, self::TODAY, '20:00:00');
        $this->assertSame("(stic_identification_number_c = '12345678Z')", $crm->queries[0]);
        $this->assertStringStartsWith('(contacts.first_name = ', $crm->queries[1]);
        $this->assertStringNotContainsString(' OR ', $crm->queries[1]);
    }

    public function test_el_mcm_elegido_es_el_dueno_de_la_ficha(): void
    {
        $ev = array('owner' => '00000cd2-159a-eef9-3639-68cd21b90b6a') + $this->event;
        // Nules: la ficha y su procedencia; la inscripción sigue siendo de quien organiza.
        $crm = new FakeExtCrm();
        list($d) = sticpa_ext_parse($this->adult(array('p_mcm' => 'nules')), self::TODAY);
        sticpa_ext_register($crm, $ev, $d, self::TODAY, '20:00:00');
        $this->assertSame('00000553-a1b6-48cc-1a09-68cd227c8165', $crm->writes[0][1]['assigned_user_id']);
        $this->assertSame('nules', $crm->writes[0][1]['ajmcm_procendencia_c']);
        $this->assertSame($ev['owner'], $crm->writes[1][1]['assigned_user_id']);
        // «Otro»: ECE.
        $crm = new FakeExtCrm();
        list($d) = sticpa_ext_parse($this->kid(array('p_mcm' => 'otros')), self::TODAY);
        sticpa_ext_register($crm, $ev, $d, self::TODAY, '20:00:00');
        $this->assertSame(STICPA_EXT_ECE, $crm->writes[0][1]['assigned_user_id']);
        $this->assertSame(STICPA_EXT_ECE, $crm->writes[1][1]['assigned_user_id']);
        $this->assertSame(STICPA_EXT_ECE, $crm->writes[2][1]['assigned_user_id']);
        $this->assertSame('otros', $crm->writes[0][1]['ajmcm_procendencia_c']);
        // Nada o una clave rara: el de quien organiza.
        $crm = new FakeExtCrm();
        list($d) = sticpa_ext_parse($this->adult(array('p_mcm' => 'marte')), self::TODAY);
        sticpa_ext_register($crm, $ev, $d, self::TODAY, '20:00:00');
        $this->assertSame($ev['owner'], $crm->writes[0][1]['assigned_user_id']);
        $this->assertSame('castellon', $crm->writes[0][1]['ajmcm_procendencia_c']);
    }

    public function test_el_selector_de_mcm_sale_con_el_del_evento(): void
    {
        $this->assertSame('castellon', sticpa_ext_mcm_of('00000cd2-159a-eef9-3639-68cd21b90b6a'));
        $this->assertSame('otros', sticpa_ext_mcm_of(STICPA_EXT_ECE));
    }

    public function test_un_adulto_nuevo_queda_externo_y_de_la_delegacion(): void
    {
        $crm = new FakeExtCrm();
        list($d) = sticpa_ext_parse($this->adult(), self::TODAY);
        $res = sticpa_ext_register($crm, $this->event, $d, self::TODAY, '20:00:00');
        $this->assertTrue($res['ok']);
        $this->assertCount(2, $crm->writes);
        list($m, $contact) = $crm->writes[0];
        $this->assertSame('Contacts', $m);
        $this->assertSame('^externo^', $contact['stic_relationship_type_c']);
        $this->assertSame('deleg-cs', $contact['assigned_user_id']);
        $this->assertSame('nif', $contact['stic_identification_type_c']);
        $this->assertStringContainsString('Cena de Navidad', $contact['description']);
        list($m, $reg) = $crm->writes[1];
        $this->assertSame('stic_Registrations', $m);
        $this->assertSame('confirmed', $reg['status']);
        $this->assertSame('deleg-cs', $reg['assigned_user_id']);
        $this->assertSame('2026-12-20 20:00:00', $reg['registration_date']);
    }

    public function test_un_menor_crea_tutor_relacion_e_inscripcion_con_tutor(): void
    {
        $crm = new FakeExtCrm();
        list($d) = sticpa_ext_parse($this->kid(), self::TODAY);
        $this->assertTrue(sticpa_ext_register($crm, $this->event, $d, self::TODAY, '20:00:00')['ok']);
        $mods = array_map(function ($w) { return $w[0]; }, $crm->writes);
        $this->assertSame(array('Contacts', 'Contacts', 'stic_Personal_Environment', 'stic_Registrations'), $mods);
        $this->assertSame('mother', $crm->writes[2][1]['relationship_type']);
        $this->assertSame('1', $crm->writes[2][1]['authorized_signer']);
        $this->assertSame('X1234567L', $crm->writes[3][1]['ajmcm_tutor1_dni_c']);
        $this->assertSame('Marta', $crm->writes[3][1]['ajmcm_tutor1_firstname_c']);
    }

    public function test_el_tutor_que_ya_esta_no_se_duplica(): void
    {
        $crm = new FakeExtCrm();
        $crm->contacts[] = array('id' => 'mama', 'doc' => 'X1234567L', 'first' => 'Marta', 'last' => 'Sanz', 'birth' => '', 'roles' => '^familiar^');
        list($d) = sticpa_ext_parse($this->kid(), self::TODAY);
        $this->assertTrue(sticpa_ext_register($crm, $this->event, $d, self::TODAY, '20:00:00')['ok']);
        $this->assertSame('mama', $crm->writes[1][1]['stic_personal_environment_contacts_1contacts_ida']);
        $this->assertCount(3, $crm->writes);
    }

    public function test_una_ficha_de_fuera_se_reaprovecha_y_no_se_apunta_dos_veces(): void
    {
        $crm = new FakeExtCrm();
        $crm->contacts[] = array('id' => 'ext1', 'doc' => '12345678Z', 'first' => 'Lucía', 'last' => 'García Pérez', 'birth' => '1990-05-01', 'roles' => '^externo^');
        list($d) = sticpa_ext_parse($this->adult(), self::TODAY);
        $this->assertTrue(sticpa_ext_register($crm, $this->event, $d, self::TODAY, '20:00:00')['ok']);
        $this->assertCount(1, $crm->writes);
        $this->assertSame('ext1', $crm->writes[0][1]['stic_registrations_contactscontacts_ida']);

        $crm->writes = array();
        $crm->registered['ext1'] = array('ev-1');
        $this->assertSame('registered', sticpa_ext_register($crm, $this->event, $d, self::TODAY, '20:00:00')['code']);
        $this->assertSame(array(), $crm->writes);
    }

    public function test_el_tope_por_ip(): void
    {
        $GLOBALS['__stic_transients'] = array();
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        for ($i = 0; $i < 8; $i++) {
            $this->assertTrue(sticpa_ext_allowed());
            sticpa_ext_note_try();
        }
        $this->assertFalse(sticpa_ext_allowed());
    }

    public function test_la_nota_del_crm(): void
    {
        $this->assertSame(
            'Externo/a: Tutor/a de Hugo Sanz, apuntado/a al evento «Cena» (21/12/2026) desde el enlace público el 20/12/2026. No está en los grupos de Comunica.',
            sticpa_ext_note('Cena', '2026-12-21', '2026-12-20', 'Hugo Sanz')
        );
    }

    public function test_la_fecha_va_en_tres_casillas_con_numeros(): void
    {
        $this->assertSame('2015-03-07', sticpa_ext_birth_from('7', '3', '2015'));
        $this->assertSame('', sticpa_ext_birth_from('31', '02', '2015'));
        $this->assertSame('', sticpa_ext_birth_from('07', '03', '15'));
        $this->assertSame('1990-05-01', sticpa_ext_birth_from('', '', '', '1990-05-01'));
        $in = $this->adult(array('p_bd' => '01', 'p_bm' => '05', 'p_by' => '1990'));
        unset($in['p_birth']);
        list($d, $err) = sticpa_ext_parse($in, self::TODAY);
        $this->assertSame(array(), $err);
        $this->assertSame('1990-05-01', $d['person']['birthdate']);
        list(, $err) = sticpa_ext_parse(array('p_bd' => '30', 'p_bm' => '02', 'p_by' => '1990') + $in, self::TODAY);
        $this->assertArrayHasKey('p_birth', $err);
    }

    public function test_telefono_y_correo_son_opcionales(): void
    {
        list(, $err) = sticpa_ext_parse($this->adult(array('p_phone' => '', 'p_email' => '')), self::TODAY);
        $this->assertSame(array(), $err);
        list($d, $err) = sticpa_ext_parse($this->kid(array('t_phone' => '')), self::TODAY);
        $this->assertSame(array(), $err);
        $crm = new FakeExtCrm();
        sticpa_ext_register($crm, $this->event, $d, self::TODAY, '20:00:00');
        $reg = end($crm->writes);
        $this->assertSame('stic_Registrations', $reg[0]);
        $this->assertArrayNotHasKey('ajmcm_tutor1_phone_c', $reg[1]);
    }

    public function test_la_pagina_sin_sexo_con_opcionales_y_casillas_marcadas(): void
    {
        $html = sticpa_ext_page_html($this->event, array('values' => array(), 'errors' => array(), 'msg' => '', 'done' => false));
        $this->assertStringNotContainsString('p_gender', $html);
        $this->assertStringNotContainsString('no está en Comunica', $html);
        $this->assertStringContainsString('name="p_bd"', $html);
        $this->assertStringContainsString('inputmode="numeric"', $html);
        $this->assertStringContainsString('id="authorize" name="authorize" value="1" checked', $html);
        $this->assertStringContainsString('id="privacy" name="privacy" value="1" checked', $html);
        $this->assertSame(5, substr_count($html, '<span class="optional-tag">opcional</span>'));
        $this->assertStringContainsString('/crm_comunica_estilos.css', $html);
        $this->assertStringContainsString('/inscripcion-ext/?e=ev-1', $html);
        // El evento de prueba no es de ningún MCM: sale «Otro» elegido.
        $this->assertStringContainsString('<option value="otros" selected>Otro</option>', $html);
        $ev = array('owner' => '00000553-a1b6-48cc-1a09-68cd227c8165') + $this->event;
        $this->assertStringContainsString('<option value="nules" selected>MCM Nules</option>', sticpa_ext_page_html($ev, array('values' => array(), 'errors' => array(), 'msg' => '', 'done' => false)));
        $done = sticpa_ext_page_html($this->event, array('values' => array(), 'errors' => array(), 'msg' => '', 'done' => true, 'inside' => true));
        $this->assertStringContainsString('con tu ficha de siempre', $done);
        // Si se envió sin marcar, se queda sin marcar.
        $html = sticpa_ext_page_html($this->event, array('values' => array('p_first' => 'A'), 'errors' => array('privacy' => 'x'), 'msg' => '', 'done' => false));
        $this->assertStringNotContainsString('id="privacy" name="privacy" value="1" checked', $html);
    }

    /** 02/01/2027: con el CRM caído, la página decía «Inscripción cerrada». */
    public function test_con_el_crm_caido_no_dice_que_esta_cerrada(): void
    {
        $crm = (new ReflectionClass('SugarRestApiCall'))->newInstanceWithoutConstructor();
        SugarRestApiCall::$sinRespuesta = false;
        $log = ini_set('error_log', '/dev/null');
        try {
            $this->assertNull($crm->call('get_entry', array(), 'http://127.0.0.1:1/'));
            $this->assertTrue(SugarRestApiCall::$sinRespuesta);
        } finally {
            SugarRestApiCall::$sinRespuesta = false;
            ini_set('error_log', (string) $log);
        }
        $caido = sticpa_ext_page_html(null, array('caido' => true, 'pagado' => true));
        $this->assertStringContainsString('Prueba otra vez en unos minutos', $caido);
        $this->assertStringContainsString('no vuelvas a hacerlo', $caido);
        $this->assertStringNotContainsString('cerrada', $caido);
        $this->assertStringNotContainsString('no está abierta', $caido);
        $this->assertStringContainsString('no está abierta', sticpa_ext_page_html(null, array()));
    }
}
