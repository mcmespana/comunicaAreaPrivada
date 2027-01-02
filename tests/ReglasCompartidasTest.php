<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/MonitorFueraDePasarListaTest.php';

/**
 * LAS REGLAS QUE ESTÁN ESCRITAS EN VARIOS REPOSITORIOS (25/12/2026).
 *
 * Los casos de `tests/reglas/*.json` son los ORIGINALES: el middleware, Comunica
 * Tools y los formularios llevan una copia y pasan los mismos casos por SU
 * versión de la regla. Si este test falla, has cambiado una regla: decide si es a
 * propósito y sigue docs/comunica/REGLAS-COMPARTIDAS.md.
 */
class ReglasCompartidasTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        foreach (array('formatter', 'formController', 'comunica-roles', 'family', 'record-view', 'events', 'event-audience', 'externos', 'pasar-lista',
            'pasar-lista-crm', 'pasar-lista-eventos', 'equipo', 'calendar', 'registrations', 'payments', 'forma-pago', 'formulario-evento', 'middleware') as $f) {
            require_once __DIR__ . '/../inc/stic-' . $f . '.php';
        }
        require_once __DIR__ . '/../inc/eventos-cuerpo.php';
    }

    protected function setUp(): void
    {
        $GLOBALS['__stic_filters'] = $GLOBALS['__stic_transients'] = $GLOBALS['__stic_options'] = array();
        $_GET = array();
        $_SESSION = array();
    }

    protected function tearDown(): void
    {
        SugarRestApiCall::$objSCP = null;
        $_SESSION = array();
    }

    private static function lee($fichero = 'reglas')
    {
        return json_decode(file_get_contents(__DIR__ . "/reglas/$fichero.json"), true, 512, JSON_THROW_ON_ERROR);
    }

    private function nvl(array $campos)
    {
        return (object) array_map(function ($v) { return (object) array('value' => $v); }, $campos);
    }

    private static function claves(array $a)
    {
        return array_map('strval', array_keys($a));   // PHP convierte la clave '12' en número
    }

    public function testDelegaciones(): void
    {
        $r = self::lee();
        $this->assertSame(
            array_map(function ($d) { return array('MCM ' . $d['nombre'], $d['usuario']); }, $r['delegaciones']),
            sticpa_ext_mcms()
        );
        foreach ($r['alias'] as $otra => $clave) {
            $this->assertSame(array($r['delegaciones'][$clave]['usuario']), sticpa_event_audience_invited_users(array($otra)), $otra);
        }
        $this->assertSame(array(), sticpa_event_audience_invited_users(array('na', 'otros')));
    }

    public function testAmbitoDeUnEvento(): void
    {
        foreach (self::lee()['ambito'] as $c) {
            $this->assertSame($c['es'], sticpa_event_audience_scope(array('ambito' => $c['ambito'], 'delegacion' => $c['dueno'])), json_encode($c));
        }
    }

    public function testQuienVeUnEvento(): void
    {
        foreach (self::lee()['audiencia'] as $c) {
            $e = $c['evento'];
            $audiencia = sticpa_event_audience_from_nvl($this->nvl(array(
                'assigned_user_id' => $e['delegacion'], 'ajmcm_ambito_c' => $e['ambito'], 'ajmcm_delegaciones_c' => $e['invitadas'],
                'ajmcm_dirigido_a_c' => $e['dirigido'], 'ajmcm_filtro_edades_c' => $e['cursos'],
            )));
            $r = sticpa_event_audience_match($audiencia, $c['persona'] + array('papeles_conocidos' => true));
            $this->assertSame($c['motivo'], $r['motivo'], json_encode($c, JSON_UNESCAPED_UNICODE));
            $this->assertSame($c['motivo'] === '', $r['ok']);
        }
    }

    public function testInscripciones(): void
    {
        $r = self::lee()['inscripcion'];
        $this->assertEqualsCanonicalizing($r['no_cuentan'], sticpa_registration_inactive_statuses());
        foreach ($r['cuentan'] as $s) {
            $this->assertTrue(sticpa_registration_counts($s), "«{$s}»");
        }
        foreach (array('equipo' => true, 'no_equipo' => false) as $k => $es) {
            foreach ($r[$k] as $tipo) {
                $this->assertSame($es, sticpa_registration_is_team($this->nvl(array('participation_type' => $tipo))), "«{$tipo}»");
            }
        }
        $this->assertEqualsCanonicalizing($r['equipo'], sticpa_pl_ev_papeles_equipo());
    }

    public function testMonitorSoloDeGruposQueNoPasanLista(): void
    {
        $r = self::lee()['monitor'];
        $cs = MonitorFueraDePasarListaTest::CS;
        $marcados = array_keys(array_filter($r['grupos'], function ($g) { return $g['pasa_lista']; }));
        foreach ($r['casos'] as $c) {
            $GLOBALS['__stic_transients'] = array();
            $_SESSION = array('scp_user_id' => 'mon', 'scp_user_assigned_user_id' => $cs, 'scp_relationship_raw' => '^grupo^,^monitor^', 'scp_role_resolved' => true);
            $rels = array();
            foreach ($c['relaciones'] as $i => $rel) {
                $rels[] = (object) array('name_value_list' => $this->nvl(array(
                    'id' => "r$i", 'relationship_type' => $rel['tipo'], 'assigned_user_id' => $rel['delegacion'], 'end_date' => $rel['fin'], 'active' => '1',
                    'ajmcm_grupos_stic_contacts_relationshipsajmcm_grupos_ida' => $rel['grupo'],
                    'ajmcm_grupos_stic_contacts_relationships_name' => $rel['grupo'] === $r['comodin']['id'] ? $r['comodin']['nombre'] : ($r['grupos'][$rel['grupo']]['nombre'] ?? ''),
                )));
            }
            SugarRestApiCall::$objSCP = $scp = new MonitorFueraFakeScp($rels, $marcados, $cs);
            $this->assertSame($c['fuera'], sticpa_pl_monitor_fuera_de_pasar_lista($scp), $c['que']);
        }
    }

    public function testDeFuera(): void
    {
        foreach (self::lee()['externo'] as $c) {
            $this->assertSame($c['es'], sticpa_ext_is_external($c['papeles']), $c['papeles']);
        }
    }

    public function testDevueltosQueYaSeVuelvenACobrar(): void
    {
        foreach (self::lee()['recobro'] as $c) {
            $filas = array_map(function ($p) { return (object) array('name_value_list' => $this->nvl($p)); }, $c['pagos']);
            $this->assertSame($c['devueltos'], array_keys(sticpa_pay_replaced_ids($filas)));
        }
    }

    public function testIbanDocumentoEImporte(): void
    {
        $r = self::lee();
        foreach ($r['iban'] as $c) {
            $this->assertSame($c['vale'], sticpa_iban_is_valid($c['iban']), $c['iban']);
            $this->assertSame($c['sepa'], sticpa_iban_is_valid($c['iban']) && in_array(substr(sticpa_iban_normalize($c['iban']), 0, 2), sticpa_fp_sepa_countries(), true), $c['iban']);
        }
        foreach ($r['iban_con_signos'] as $iban) {
            $this->assertTrue(sticpa_iban_is_valid($iban), $iban);
        }
        foreach ($r['documento'] as $c) {
            $this->assertSame($c['tipo'], sticpa_ext_doc_type($c['doc']), $c['doc']);
            $this->assertSame($c['letra_mal'], sticpa_ext_doc_letter_wrong($c['doc']), $c['doc']);
        }
        foreach ($r['importe'] as $c) {
            $this->assertSame($c['crm'], sticpa_crm_amount($c['n']));
        }
    }

    public function testCursos(): void
    {
        $r = self::lee();
        $this->assertSame($r['cursos'], self::claves(sticpa_fev_cursos()));
        $this->assertSame($r['cursos'], self::claves(sticpa_pl_ev_cursos()));
        foreach ($r['curso_de_texto'] as $c) {
            $this->assertSame($c['es'], sticpa_pl_curso_key_de_texto($c['texto']), $c['texto']);
        }
    }

    public function testElFormularioDeUnEventoConoceTodasLasPreguntas(): void
    {
        $r = self::lee('formularios');
        $this->assertSame($r['formas_pago_evento'], array_keys(sticpa_fev_formas_pago()));
        $this->assertSame(array_values($r['provincias']), array_values(sticpa_fev_provincias()));
        $this->assertSame(self::claves($r['provincias']), array_map(function ($k) { return sprintf('%02d', $k); }, self::claves(sticpa_fev_provincias())));
        $aqui = array_merge(array_keys(sticpa_fev_salud()), array_keys(sticpa_fev_autorizaciones()));
        $this->assertSame(array(), array_diff($aqui, $r['preguntas']));
        $codigo = file_get_contents(__DIR__ . '/../inc/stic-formulario-evento.php') . file_get_contents(__DIR__ . '/../inc/stic-externos.php');
        foreach ($r['preguntas'] as $p) {
            $this->assertStringContainsString("'$p'", $codigo, "La pregunta «{$p}» se puede publicar y aquí no la pinta nadie.");
        }
    }

    public function testCuerpoDeLosEventos(): void
    {
        foreach (self::lee('cuerpo-eventos') as $i => $c) {
            $this->assertSame($c['out'], mcm_cuerpo_html(mcm_cuerpo_bloques($c['in'])), "caso $i");
        }
    }

    public function testLoQueSePideAlMiddleware(): void
    {
        $r = self::lee('middleware');
        $this->assertSame($r['vinculos'], sticpa_mw_vinculos());
        $this->assertSame($r['fichas'], array_map(function ($f) { return $f['campos']; }, sticpa_mw_fichas()));
    }
}
