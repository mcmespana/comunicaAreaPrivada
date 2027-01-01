<?php

use PHPUnit\Framework\TestCase;

/**
 * La asistencia que ve una familia (inc/stic-asistencia.php) y lo que dice el
 * calendario de una sesión ya pasada. Lo que aquí no puede romperse: de una
 * sesión que no ha acabado, o sin lista, no se dice NADA.
 */
class AsistenciaFamiliasTest extends TestCase
{
    private const AHORA = '2026-12-20 12:00:00';

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../inc/stic-events.php';
        require_once __DIR__ . '/../inc/stic-record-view.php';
        require_once __DIR__ . '/../inc/stic-asistencia.php';
    }

    protected function setUp(): void
    {
        $_SESSION = array();
        $_REQUEST = array();
        $GLOBALS['__stic_transients'] = array();
        $GLOBALS['__stic_filters'] = array();
    }

    protected function tearDown(): void
    {
        $this->setUp();
    }

    /** Una sesión por marca: [día, estado, evento?, hora de fin?]. */
    private function datos(array $filas)
    {
        $data = array('sessions' => array(), 'attendance_by_session' => array(), 'registered_events' => array(), 'available_events' => array());
        foreach ($filas as $i => $f) {
            $evento = $f[2] ?? 'curso';
            $data['sessions'][] = array(
                'id' => "s$i", 'title' => "Sesión $i", 'event_id' => $evento,
                'event_name' => $evento === 'curso' ? 'COM | Curso 2026-2027 · BU' : ucfirst($evento),
                'start' => $f[0] . ' 17:30:00', 'end' => $f[3] ?? $f[0] . ' 19:00:00', 'as_monitor' => $f[4] ?? false,
            );
            if ($f[1] !== null) {
                $data['attendance_by_session']["s$i"] = $f[1];
            }
        }
        return $data;
    }

    private function calcular(array $filas, $ahora = self::AHORA)
    {
        return sticpa_asistencia_calcular($this->datos($filas), strtotime($ahora));
    }

    private function viendoALucia()
    {
        $_SESSION = array(
            'scp_user_id' => 'lucia', 'scp_user_contact_name' => 'Prueba Ejemplo, Lucía', 'scp_module' => 'Contacts',
            'scp_tutor_user_id' => 'f1', 'scp_tutor_user_contact_name' => 'Ejemplo, Ana', 'scp_tutor_is_user' => false,
            'scp_user_ids' => array(array('id' => 'lucia', 'name' => 'Prueba Ejemplo, Lucía')),
        );
        $this->assertSame('Lucía', sticpa_viendo_a_nombre());
    }

    public function testSoloCuentaLoAcabadoYConLista()
    {
        $a = $this->calcular(array(
            array('2026-11-07', 'yes'), array('2026-11-14', 'partial'), array('2026-11-21', null), array('2026-11-28', ''),
            array('2026-12-05', 'no_justified'), array('2026-12-12', 'no_unjustified'),
            array('2026-12-26', 'yes'), // futura, aunque tenga marca
        ))[0];
        $this->assertSame(array(2, 4, 50), array($a['came'], $a['counted'], $a['percent']));
        $this->assertSame('Curso 2026-2027', $a['label']);
        $this->assertSame(array('2026-12', '2026-11'), array_keys($a['months']));
    }

    /** Mientras se pasa lista, media lista serían faltas. */
    public function testUnaSesionEnCursoNoCuentaHastaQueAcaba()
    {
        $filas = array(array('2026-12-19', 'yes'));
        $this->assertSame(array(), $this->calcular($filas, '2026-12-19 18:00:00'));
        $this->assertCount(1, $this->calcular($filas, '2026-12-19 19:00:00'));
        // Sin hora de fin: cuando pasa su día.
        $sinFin = array(array('2026-12-19', 'yes', 'curso', ''));
        $this->assertSame(array(), $this->calcular($sinFin, '2026-12-19 23:00:00'));
        $this->assertCount(1, $this->calcular($sinFin, '2026-12-20 00:00:00'));
    }

    public function testPorActividadYSoloEsteCurso()
    {
        $lista = $this->calcular(array(
            array('2026-06-06', 'yes'), // curso anterior
            array('2026-10-03', 'yes'), array('2026-12-19', 'no_unjustified'),
            array('2026-10-10', 'yes', 'convivencia'),
            array('2026-12-19', 'yes', 'equipo', '2026-12-19 19:00:00', true), // la lleva como monitor
        ));
        $this->assertSame(array('curso', 'convivencia'), array_column($lista, 'event_id'));
        $this->assertSame(2, $lista[0]['counted']);
        $this->assertSame('2026-09-01', sticpa_asistencia_inicio_curso(strtotime('2027-08-31')));
        $this->assertSame('2027-09-01', sticpa_asistencia_inicio_curso(strtotime('2027-09-01')));
    }

    public function testLaRachaLaCortanUnaFaltaYUnHueco()
    {
        $racha = function (...$marcas) {
            $filas = array();
            foreach ($marcas as $i => $m) {
                $filas[] = array(sprintf('2026-11-%02d', $i + 1), $m);
            }
            return $this->calcular($filas)[0]['streak'];
        };
        $this->assertSame(3, $racha('no_unjustified', 'yes', 'yes', 'yes'));
        $this->assertSame(1, $racha('yes', 'yes', null, 'yes'));
        $this->assertSame(0, $racha('yes', 'yes', 'no_justified'));
    }

    public function testLasFrases()
    {
        $f = function ($came, $counted) { return sticpa_asistencia_frase(array('came' => $came, 'counted' => $counted), 'Lucía'); };
        $this->assertSame('Lucía ha venido a 8 de 10 sesiones', $f(8, 10));
        $this->assertSame('Lucía ha venido a las 10 sesiones', $f(10, 10));
        $this->assertSame('Lucía ha venido a 1 de 1 sesión', $f(1, 1));
        $this->assertSame('Ha venido a 0 de 3 sesiones', sticpa_asistencia_frase(array('came' => 0, 'counted' => 3)));
    }

    public function testConPocasSesionesNoHayPorcentaje()
    {
        $html = sticpa_asistencia_anillo_html($this->calcular(array(array('2026-12-12', 'yes'), array('2026-12-19', 'no')))[0]);
        $this->assertStringContainsString('1 de 2', $html);
        $this->assertStringNotContainsString('%', $html);
    }

    /** Ni el nombre de la actividad ni el del hijo pueden colar HTML, y la elegida es la que se pide. */
    public function testLaPaginaEscapaYEligeActividad()
    {
        $lista = $this->calcular(array(array('2026-12-19', 'yes'), array('2026-10-10', 'yes', '<b>x</b>')));
        $html = sticpa_asistencia_pagina_html($lista, '<i>L</i>', '<b>x</b>');
        $this->assertStringNotContainsString('<b>x', $html);
        $this->assertStringNotContainsString('<i>L', $html);
        $this->assertStringContainsString('10 de October', $html);
        $this->assertStringNotContainsString('19 de December', $html);
        // Una que no es suya: la primera, sin más.
        $this->assertStringContainsString('19 de December', sticpa_asistencia_pagina_html($lista, 'Lucía', 'otra'));
    }

    public function testSinNadaQueContarNoSaleEnLaPortada()
    {
        $crm = new stdClass(); // con la caché caliente no se le pregunta nada
        $this->viendoALucia();
        $ayer = date('Y-m-d', strtotime('-1 day'));
        set_transient(sticpa_calendar_cache_key(), $this->datos(array(array($ayer, null))), 300);
        $this->assertSame('', sticpa_asistencia_portada_html($crm));
        set_transient(sticpa_calendar_cache_key(), $this->datos(array(array($ayer, 'yes'))), 300);
        $this->assertStringContainsString('Ha venido a 1 de 1 sesión', sticpa_asistencia_portada_html($crm));
        // Viéndose a sí mismo, tampoco.
        $_SESSION['scp_tutor_is_user'] = true;
        $this->assertSame('', sticpa_asistencia_portada_html($crm));
    }

    /** El dato de la ficha de la inscripción: solo el de su actividad, y con enlace solo si es de un hijo. */
    public function testElDatoDeLaInscripcion()
    {
        $lista = $this->calcular(array(array('2026-12-12', 'yes'), array('2026-12-19', 'no')));
        $this->assertNull(sticpa_asistencia_dato($lista, 'otra', true));
        $this->assertSame('1 de 2 sesiones', sticpa_asistencia_dato($lista, 'curso', false)['text']);
        $this->assertArrayNotHasKey('link', sticpa_asistencia_dato($lista, 'curso', false));
        $this->assertStringContainsString('list_stic_attendances', sticpa_asistencia_dato($lista, 'curso', true)['link']['url']);
    }

    /** El calendario: una pasada sin lista sale como una actividad, sin estado; y a una familia se le dice «Vino». */
    public function testElCalendarioNoDiceNadaDeUnaSesionSinLista()
    {
        $dia = function ($n) { return date('Y-m-d', strtotime("$n day")); };
        $datos = $this->datos(array(array($dia('-3'), null), array($dia('-2'), 'yes'), array($dia('-1'), 'no_unjustified'), array($dia('+2'), null)));
        $tooltips = function () use ($datos) {
            return array_map(function ($e) { return $e['extendedProps']['tooltip']; }, sticpa_calendar_fc_events($datos));
        };
        $this->assertSame(array(
            'Sesión 0 · COM | Curso 2026-2027 · BU',
            'Sesión 1 · COM | Curso 2026-2027 · BU · Asististe',
            'Sesión 2 · COM | Curso 2026-2027 · BU · No asististe',
            'Sesión 3 · COM | Curso 2026-2027 · BU · Próxima',
        ), $tooltips());
        $this->viendoALucia();
        $this->assertStringEndsWith('· Vino', $tooltips()[1]);
        $this->assertStringEndsWith('· No vino', $tooltips()[2]);

        $leyenda = sticpa_calendar_legend_html();
        $this->assertStringNotContainsString('<span></span>', $leyenda);
        $this->assertStringNotContainsStringIgnoringCase('registrar', $leyenda);
    }
}
