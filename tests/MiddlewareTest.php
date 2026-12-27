<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/PasarListaRenderTest.php';

/**
 * PASAR LISTA POR EL MIDDLEWARE (inc/stic-middleware.php, fase 1 del plan de
 * comunicaMiddleware).
 *
 * El middleware de mentira de aquí saca sus filas de los MISMOS datos del doble
 * del CRM (FakeSCP::datosDe…, que no cuentan llamadas) y las manda con la forma
 * del middleware de verdad: campos planos con los nombres de la API, los
 * enlaces de la consulta de relaciones anidados, la salud como marca y ningún
 * bloque `link_list`. Así la prueba que importa es posible: cada pantalla,
 * pintada por la API y por el middleware, tiene que salir IGUAL, y por el
 * middleware sin una sola lectura al CRM.
 */
class MiddlewareTest extends TestCase
{
    const SECRET = 'secreto-de-pruebas-con-mas-de-32-caracteres';

    private $scp;
    /** Los recursos de cada petición al lote. */
    private $lotes = array();
    /** 'ok', 'caido' (no contesta) o 'rechaza' (403). */
    private $modo = 'ok';
    /** Lo que hace `/guardar`: 'sin_ruta' (404), 'cola', 'hecho', 'omite', 'rechaza' (422), 'apagado' o 'no_contesta'. */
    private $guardar = 'sin_ruta';
    /** Lo que contesta `/guardado`: un estado, o null (no contesta). */
    private $guardado = 'cola';
    /** Los cuerpos mandados a `/guardar`. */
    private $enviados = array();
    /** Lo que tapa la matriz en las fichas: bloque => campos. */
    private $oculto = array();
    /** Las filas de `privacidad` y de `tarjeta`, el estado del botón de cubrir y los cuerpos de `/cubrir`. */
    private $marcasOcultas = array();
    private $tarjeta = array();
    private $cubre = '';
    private $cubiertos = array();
    private $matrizAbreAcompanamiento = false;

    protected function setUp(): void
    {
        $GLOBALS['__stic_pl_now'] = mktime(17, 0, 0, 11, 15, 2025);
        $GLOBALS['__stic_transients'] = array();
        $GLOBALS['__stic_options'] = array();
        $GLOBALS['__stic_filters'] = array('sticpa_pl_seguimientos_enabled' => true);
        unset($GLOBALS['sticpa_mw'], $GLOBALS['sticpa_mw_http']);
        $_SESSION = array('scp_user_id' => 'm1', 'scp_user_assigned_user_id' => 'deleg-castellon', 'scp_user_contact_name' => 'David Soler');
        $_REQUEST = array();
        $_GET = array();
        $_POST = array();
        $this->scp = new FakeSCP();
        $this->lotes = array();
        $this->modo = 'ok';
        $this->guardar = 'sin_ruta';
        $this->guardado = 'cola';
        $this->enviados = array();
        $this->oculto = array();
        $this->marcasOcultas = array();
        $this->cubre = '';
        $this->cubiertos = array();
        $this->tarjeta = array();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__stic_pl_now'], $GLOBALS['sticpa_mw'], $GLOBALS['sticpa_mw_http']);
        $GLOBALS['__stic_filters'] = array();
        $_SESSION = array();
        $_REQUEST = array();
        $_GET = array();
    }

    /** Enciende el middleware para todos, contra el de mentira. */
    private function encender()
    {
        $GLOBALS['__stic_filters']['sticpa_mw_url'] = 'https://mw.test';
        $GLOBALS['__stic_filters']['sticpa_mw_secret'] = self::SECRET;
        $GLOBALS['__stic_options']['sticpa_mw_modo'] = 'todos';
        $test = $this;
        $GLOBALS['sticpa_mw_http'] = function ($url, $raw, $headers) use ($test) {
            return $test->servir($url, $raw, $headers);
        };
    }

    private function render($page)
    {
        $objSCP = $this->scp;
        $html = '';
        $pageSettings = array();
        $formSettings = array();
        set_error_handler(function ($no, $str, $file, $line) {
            throw new ErrorException($str, 0, $no, $file, $line);
        });
        try {
            require __DIR__ . '/../pages/' . $page . '.php';
        } finally {
            restore_error_handler();
        }
        return $html;
    }

    /** La cola de mentira (src/plugin/guardar.ts). 'hecho' escribe en el doble, como haría el middleware. */
    private function servirGuardado($ruta, $raw, $headers)
    {
        $h = array();
        foreach ($headers as $line) {
            list($k, $v) = array_map('trim', explode(':', $line, 2));
            $h[strtolower($k)] = $v;
        }
        $this->assertSame(sticpa_mw_signature(self::SECRET, $h['x-mw-ts'], 'POST', $ruta, $raw), $h['x-mw-sig']);
        $json = function ($status, $body) {
            return array('status' => $status, 'body' => json_encode($body), 'error' => '');
        };
        $cortado = array('status' => 0, 'body' => '', 'error' => 'Operation timed out');
        if ($ruta === '/plugin/v1/guardado') {
            return $this->guardado === null ? $cortado : $json(200, array('estado' => $this->guardado, 'omitidos' => array()));
        }
        // El cuerpo se mira tal cual llega: `marks` y `notes` son objetos, no listas.
        $this->enviados[] = json_decode($raw);
        switch ($this->guardar) {
            case 'sin_ruta':
                return $json(404, array('error' => array('code' => 'not_found')));
            case 'rechaza':
                return $json(422, array('error' => array('code' => 'validation', 'reason' => 'session_in_future')));
            case 'apagado':
                return $json(503, array('error' => array('code' => 'crm_unavailable', 'reason' => 'switched_off')));
            case 'no_contesta':
                return $cortado;
            case 'cola':
                return $json(200, array('estado' => 'cola'));
            case 'omite':
                return $json(200, array('estado' => 'hecho', 'omitidos' => array('c1')));
        }
        $body = json_decode($raw, true);
        $st = &sticpa_mw_state();
        $antes = $st['forzar'];
        $st['forzar'] = 'api';
        $regMap = sticpa_pl_event_registrations($this->scp, 'ev-com');
        sticpa_pl_save($this->scp, $body['params']['sid'], $body['params']['gid'], $body['datos']['marks'], false, $regMap, $body['datos']['notes'], 'ev-com');
        $st['forzar'] = $antes;
        return $json(200, array('estado' => 'hecho', 'omitidos' => array()));
    }

    // ---- Pasar lista por la cola (inc/stic-pasar-lista-envio.php) --------

    /** Pasa lista de g1 con esas marcas y devuelve la pantalla. */
    private function guardarG1($marks = array('c1' => 'no_justified'))
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array('pl_action' => 'save', 'pl_nonce' => wp_create_nonce('pl_save_g1'), 'pl_marks' => json_encode($marks));
        return $this->render('single_stic_pasar_lista_marcar');
    }

    /** Volver a abrir la lista de g1 (otra petición). */
    private function abrirG1()
    {
        unset($GLOBALS['sticpa_mw']['memo']);
        $GLOBALS['sticpa_mw'] = null;
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array();
        return $this->render('single_stic_pasar_lista_marcar');
    }

    private function asistenciasEscritas()
    {
        return array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        }));
    }

    private function claveG1()
    {
        $this->assertSame(1, preg_match('/clave=(grupo%3A[^"&]+)/', $this->ultima, $m), 'la pantalla dice por qué envío preguntar');
        return rawurldecode($m[1]);
    }

    private $ultima = '';

    public function testEnColaSeDiceYSePintaLoMandado()
    {
        $this->encender();
        $this->guardar = 'cola';
        $html = $this->guardarG1();

        $this->assertStringContainsString('Subiendo a Comunica', $html);
        $this->assertStringContainsString('data-pl-enviado', $html);
        $this->assertStringContainsString('action=stic_pl_envio', $html);
        $this->assertStringContainsString('>Enviada ✓</button>', $html);
        $this->assertStringNotContainsString('Lista guardada', $html);
        $this->assertStringNotContainsString('data-pl-saved-ok', $html);
        $this->assertMatchesRegularExpression('/data-contact="c1"[^>]*data-state="no_justified"|data-state="no_justified"[^>]*data-contact="c1"/', $html);
        $this->assertSame(array(), $this->scp->writes, 'con la lista en cola, la web no escribe nada');

        $this->assertCount(1, $this->enviados);
        $body = $this->enviados[0];
        $this->assertSame('grupo', $body->operacion);
        $this->assertSame('m1', $body->persona);
        $this->assertSame('g1', $body->params->gid);
        $this->assertSame('save', $body->datos->action);
        $this->assertSame('no_justified', $body->datos->marks->c1);
        $this->assertSame('', $body->datos->notes->c1, 'sin motivo se manda vacío: el de antes se borra');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $body->datos->clientId);
    }

    public function testAlVolverMientrasSubeSigueDiciendoloSinSoltarElBorrador()
    {
        $this->encender();
        $this->guardar = 'cola';
        $this->guardarG1();
        $html = $this->abrirG1();
        $this->assertStringContainsString('Subiendo a Comunica', $html);
        $this->assertStringContainsString('data-pl-envio=', $html);
        $this->assertStringNotContainsString('data-pl-enviado', $html, 'al volver puede haber marcas nuevas en el móvil: no se sueltan');
        $this->assertCount(1, $this->enviados);
    }

    public function testCuandoHaEntradoSeOlvidaElEnvio()
    {
        $this->encender();
        $this->guardar = 'cola';
        $this->ultima = $this->guardarG1();
        $clave = $this->claveG1();
        $this->assertSame(array('estado' => 'cola', 'texto' => ''), sticpa_pl_envio_estado($this->scp, $clave));

        $this->guardado = 'hecho';
        $this->assertSame(array('estado' => 'hecho', 'texto' => 'Lista guardada · 0 vinieron, 1 ausencia'), sticpa_pl_envio_estado($this->scp, $clave));
        $this->assertNull(sticpa_pl_envio_leer($clave));
        $this->assertStringNotContainsString('Subiendo', $this->abrirG1());
    }

    public function testElEnvioEsDeQuienLoMando()
    {
        $this->encender();
        $this->guardar = 'cola';
        $this->ultima = $this->guardarG1();
        $clave = $this->claveG1();
        $_SESSION['scp_user_id'] = 'otra-persona';
        $this->assertNull(sticpa_pl_envio_leer($clave));
    }

    public function testSiNoEntraSeDiceYElSiguienteGuardarVaPorLaApi()
    {
        $this->encender();
        $this->guardar = 'cola';
        $this->guardarG1();
        $this->guardado = 'fallo';
        $html = $this->abrirG1();
        $this->assertStringContainsString('No se ha guardado. Tus marcas siguen aquí', $html);
        $this->assertMatchesRegularExpression('/data-contact="c1"[^>]*data-state="no_justified"|data-state="no_justified"[^>]*data-contact="c1"/', $html);
        $this->assertStringNotContainsString('data-pl-envio=', $html);
        $this->assertStringContainsString('>Guardar lista</button>', $html);

        $html = $this->guardarG1();
        $this->assertStringContainsString('Lista guardada', $html);
        $this->assertCount(1, $this->enviados, 'no se vuelve a mandar a la cola');
        $this->assertCount(1, $this->asistenciasEscritas());
    }

    public function testSiEntraAlMomentoSeConfirmaReleyendo()
    {
        $this->encender();
        $this->guardar = 'hecho';
        $html = $this->guardarG1();
        $this->assertStringContainsString('Lista guardada · 0 vinieron, 1 ausencia', $html);
        $this->assertStringContainsString('data-pl-saved-ok', $html);
        $this->assertCount(1, $this->asistenciasEscritas(), 'escribe el middleware (aquí, su doble) y la web no repite');
    }

    public static function caminoDeSiempre()
    {
        return array(
            'sin la ruta' => array('sin_ruta', 'cola'),
            'un rechazo' => array('rechaza', 'cola'),
            'apagado' => array('apagado', 'cola'),
            'a quien no marca' => array('omite', 'cola'),
            'no contesta y allí no hay nada' => array('no_contesta', 'nada'),
            'no contesta a nada' => array('no_contesta', null),
        );
    }

    #[PHPUnit\Framework\Attributes\DataProvider('caminoDeSiempre')]
    public function testSiLaColaNoPuedeSeGuardaPorLaApi($guardar, $guardado)
    {
        $this->encender();
        $this->guardar = $guardar;
        $this->guardado = $guardado;
        $html = $this->guardarG1();
        $this->assertStringContainsString('Lista guardada', $html);
        $this->assertCount(1, $this->enviados);
        $this->assertCount(1, $this->asistenciasEscritas());
    }

    public function testSiSeCortaPeroLlegoNoSeEscribeDosVeces()
    {
        $this->encender();
        $this->guardar = 'no_contesta';
        $this->guardado = 'cola';
        $html = $this->guardarG1();
        $this->assertStringContainsString('Subiendo a Comunica', $html);
        $this->assertSame(array(), $this->scp->writes);
    }

    public function testLaListaDeMonitoresMandaLasMarcasEfectivas()
    {
        $this->scp->coordEtapa = 'COM';
        $_SESSION['scp_user_id'] = 'coord1';
        $this->encender();
        $this->guardar = 'cola';
        $_REQUEST = array();
        $_POST = array('pl_action' => 'save', 'pl_nonce' => wp_create_nonce('pl_monitores'), 'pl_marks' => '{}');
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringContainsString('Subiendo a Comunica', $html);
        $this->assertSame(array(), $this->scp->writes);
        $body = $this->enviados[0];
        $this->assertSame('monitores', $body->operacion);
        $this->assertSame('weekly', $body->datos->kind);
        $marcas = array_column(json_decode(json_encode($body->datos->marks), true), 'mark', 'personId');
        $this->assertSame('yes', $marcas['m1'], 'quien no está marcado va como «vino»');
    }

    public function testLaListaDeUnEventoMandaElDia()
    {
        $this->scp->conEventos = true;
        $this->encender();
        $this->guardar = 'cola';
        $_REQUEST = $_GET = array('evento' => 'ev-bus');
        $html = $this->render('single_stic_pasar_lista_evento');
        $this->assertSame(1, preg_match('/data-contact="([^"]+)"/', $html, $m));

        $_POST = array('pl_action' => 'save', 'pl_nonce' => wp_create_nonce('pl_save_ev_ev-bus'), 'pl_marks' => json_encode(array($m[1] => 'yes')));
        $html = $this->render('single_stic_pasar_lista_evento');
        $this->assertStringContainsString('Subiendo a Comunica', $html);
        $this->assertSame(array(), $this->scp->writes);
        $body = $this->enviados[0];
        $this->assertSame('evento', $body->operacion);
        $this->assertSame('ev-bus', $body->params->id);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $body->datos->day);
        $this->assertSame('yes', $body->datos->marks->{$m[1]}->mark);
    }

    // ---- El middleware de mentira ----------------------------------------

    public function servir($url, $raw, $headers)
    {
        if (in_array($url, array('https://mw.test/plugin/v1/guardar', 'https://mw.test/plugin/v1/guardado'), true)) {
            return $this->servirGuardado(substr($url, strlen('https://mw.test')), $raw, $headers);
        }
        if ($url === 'https://mw.test/plugin/v1/cubrir') {
            $this->cubiertos[] = json_decode($raw, true);
            $this->cubre = 'hoy';
            $this->oculto = array_intersect_key($this->oculto, array('notices' => 1));
            return array('status' => 200, 'body' => '{"estado":"hoy","dia":"2026-10-03"}', 'error' => '');
        }
        $this->assertContains($url, array('https://mw.test/plugin/v1/lote', 'https://mw.test/plugin/v1/sensible'));
        $ruta = substr($url, strlen('https://mw.test'));
        $h = array();
        foreach ($headers as $line) {
            list($k, $v) = array_map('trim', explode(':', $line, 2));
            $h[strtolower($k)] = $v;
        }
        // La firma que comprueba el middleware (src/authz/plugin-signature.ts).
        $this->assertSame(sticpa_mw_signature(self::SECRET, $h['x-mw-ts'], 'POST', $ruta, $raw), $h['x-mw-sig']);
        $body = json_decode($raw, true);
        $this->assertSame($_SESSION['scp_user_id'], $body['persona']);
        $this->lotes[] = array_column($body['peticiones'], 'recurso');
        // Lo sensible, solo por su ruta; lo demás, nunca por ella.
        foreach ($body['peticiones'] as $pet) {
            $this->assertSame(in_array($pet['recurso'], sticpa_mw_sensibles(), true), $ruta === '/plugin/v1/sensible', $pet['recurso']);
        }

        if ($this->modo === 'caido') {
            return array('status' => 0, 'body' => '', 'error' => 'Operation timed out');
        }
        if ($this->modo === 'rechaza') {
            return array('status' => 403, 'body' => '{"error":{"code":"forbidden","reason":"wrong_delegation"}}', 'error' => '');
        }
        $deleg = isset($body['delegacion']) ? $body['delegacion'] : '';
        $out = array();
        // Como el middleware: lo oculto llega vacío, y se dice qué es.
        $tapar = function ($recurso, $rows) {
            // De la familia, nada si no se ven ni los teléfonos ni los correos; y los avisos, vacíos.
            if ((in_array($recurso, array('familyRels', 'familyContacts'), true) && isset($this->oculto['phones'], $this->oculto['mail']))
                || ($recurso === 'avisos' && isset($this->oculto['notices']))) {
                return array();
            }
            if (!in_array($recurso, array('ficha', 'monitorFicha'), true) || $this->oculto === array()) {
                return $rows;
            }
            foreach ($rows as $i => $row) {
                foreach (array_merge(...array_values($this->oculto)) as $campo) {
                    $rows[$i][$campo] = '';
                }
                $rows[$i]['_oculto'] = implode(',', array_keys($this->oculto));
                $rows[$i]['_temporal'] = $this->cubre === 'hoy' ? '1' : '';
            }
            return $rows;
        };
        foreach ($body['peticiones'] as $p) {
            $params = is_array($p['params']) ? $p['params'] : array();
            $out[$p['clave']] = array('ok' => true, 'rows' => $tapar($p['recurso'], $this->filas($p['recurso'], $params, $deleg, $body['persona'])), 'ms' => 1);
        }
        return array('status' => 200, 'body' => json_encode(array('resultados' => $out)), 'error' => '');
    }

    /** Las filas de un recurso, de los datos del doble, con la forma del middleware. */
    private function filas($recurso, $p, $deleg, $persona)
    {
        $d = $deleg;
        $rel = function ($module, $id, $link, $fields, $links = array()) {
            return $this->scp->datosDeRelacion(array(
                'module_name' => $module, 'module_id' => $id, 'link_field_name' => $link,
                'related_fields' => $fields, 'related_module_link_name_to_fields_array' => $links,
                'deleted' => 0, 'order_by' => '', 'offset' => 0, 'limit' => 0,
            ));
        };
        switch ($recurso) {
            case 'vinculo':
                // Lo de familias (src/reads/vinculos.ts): los campos pedidos, más el id; '' lo que no haya.
                list($m, $l) = explode(':', $p['enlace'], 2);
                $out = array();
                foreach (self::planas($rel($m, $p['id'], $l, $p['campos'])) as $fila) {
                    $rec = array('id' => isset($fila['id']) ? $fila['id'] : '');
                    foreach ($p['campos'] as $c) {
                        $rec[$c] = isset($fila[$c]) ? $fila[$c] : '';
                    }
                    $out[] = $rec;
                }
                return $out;
            case 'inscripcion':
            case 'pago':
            case 'compromiso':
                $mod = array('inscripcion' => 'stic_Registrations', 'pago' => 'stic_Payments', 'compromiso' => 'stic_Payment_Commitments');
                $filas = self::planas((array) ($this->scp->detalleDeRegistro($p['id'], $mod[$recurso], $p['campos'])->entry_list ?? array()));
                $out = array();
                foreach ($filas as $fila) {
                    $rec = array('id' => isset($fila['id']) ? $fila['id'] : $p['id']);
                    foreach ($p['campos'] as $c) {
                        $rec[$c] = isset($fila[$c]) ? $fila[$c] : '';
                    }
                    $out[] = $rec;
                }
                return $out;
            case 'eventosVentana':
            case 'evento':
                // Los eventos de la web (src/reads/eventos-web.ts): los campos pedidos, más el id.
                $filas = $recurso === 'evento'
                    ? self::planas((array) ($this->scp->detalleDeRegistro($p['id'], 'stic_Events', $p['campos'])->entry_list ?? array()))
                    : self::planas($this->scp->datosDeModulo('stic_Events', '', $p['campos']));
                $out = array();
                foreach ($filas as $fila) {
                    $rec = array('id' => isset($fila['id']) ? $fila['id'] : '');
                    foreach ($p['campos'] as $c) {
                        $rec[$c] = isset($fila[$c]) ? $fila[$c] : '';
                    }
                    $out[] = $rec;
                }
                return $out;
            case 'groups':
                return self::planas($this->scp->datosDeModulo('ajmcm_GRUPOS', "ajmcm_grupos.assigned_user_id = '$d'", array(
                    'id', 'name', 'code', 'level', 'cursos_c', 'ajmcm_n_participantes_c', 'ajmcm_n_monitores_c',
                    'ajmcm_monitores_c', 'ajmcm_recuento_al_c', 'ajmcm_segmento_com_c', 'ajmcm_pasar_lista_c',
                )));
            case 'relations':
                $tipos = "'" . implode("', '", $p['tipos']) . "'";
                $rows = $this->scp->datosDeModulo(
                    'stic_Contacts_Relationships',
                    "stic_contacts_relationships.assigned_user_id = '$d' AND stic_contacts_relationships.relationship_type IN ($tipos)",
                    array('id', 'name', 'relationship_type', 'start_date', 'end_date',
                        'stic_contacts_relationships_contactscontacts_ida', 'stic_contacts_relationships_contacts_name',
                        'ajmcm_grupos_stic_contacts_relationshipsajmcm_grupos_ida', 'ajmcm_grupos_stic_contacts_relationships_name',
                        'ajmcm_curso_escolar_c'),
                    array(
                        'grupo' => array('relationshipName' => 'ajmcm_grupos_stic_contacts_relationships', 'fields' => array('id', 'name')),
                        'persona' => array('relationshipName' => 'stic_contacts_relationships_contacts', 'fields' => array_merge(
                            array('id', 'name', 'first_name', 'last_name', 'birthdate', 'stic_age_c', 'phone_mobile', 'photo', 'date_modified'),
                            sticpa_pl_marcas_campos()
                        )),
                    )
                );
                return self::planas($rows, array('grupo', 'persona'));
            case 'myRels':
                return self::planas($this->scp->datosDeRelacion(sticpa_pl_mis_rels_params($persona)), array(),
                    array('ajmcm_grupos_stic_contacts_relationshipsajmcm_grupos_ida'));
            case 'events':
                return self::planas($this->scp->datosDeModulo('stic_Events', "stic_events.assigned_user_id = '$d'",
                    array('id', 'name', 'start_date', 'end_date', 'ajmcm_etapa_c')));
            case 'eventSessions':
                return self::planas($rel('stic_Events', $p['evento'], 'stic_sessions_stic_events', array('id', 'name', 'start_date', 'end_date')));
            case 'eventRegistrations':
                return self::planas($rel('stic_Events', $p['evento'], 'stic_registrations_stic_events',
                    array('id', 'status', 'stic_registrations_contactscontacts_ida'),
                    array(array('name' => 'stic_registrations_contacts', 'value' => array('id')))
                ), array(), array('stic_registrations_contactscontacts_ida'));
            case 'sessionAttendances':
                return self::planas($rel('stic_Sessions', $p['sesion'], 'stic_attendances_stic_sessions',
                    array('id', 'status', 'description', 'stic_attendances_stic_registrationsstic_registrations_ida'),
                    array(array('name' => 'stic_attendances_stic_registrations', 'value' => array('id')))
                ), array(), array('stic_attendances_stic_registrationsstic_registrations_ida'));
            case 'attendancesForSessions':
                $rows = self::planas($this->scp->datosDeModulo('stic_Attendances', "stic_attendances.assigned_user_id = '$d' AND (1=1)",
                    array('id', 'status', 'description', 'stic_attendances_stic_sessionsstic_sessions_ida',
                        'stic_attendances_stic_registrationsstic_registrations_ida'),
                    array(
                        'sesion' => array('relationshipName' => 'stic_attendances_stic_sessions', 'fields' => array('id', 'name')),
                        'inscripcion' => array('relationshipName' => 'stic_attendances_stic_registrations', 'fields' => array('id', 'name')),
                    )
                ), array(), array(), array(
                    'sesion' => 'stic_attendances_stic_sessionsstic_sessions_ida',
                    'inscripcion' => 'stic_attendances_stic_registrationsstic_registrations_ida',
                ));
                // Por las sesiones pedidas, como el middleware (no por fechas).
                return array_values(array_filter($rows, function ($r) use ($p) {
                    return in_array($r['stic_attendances_stic_sessionsstic_sessions_ida'], $p['sesiones'], true);
                }));
            case 'listas':
                return self::planas($this->scp->datosDeModulo('LIS_listas', "lis_listas.assigned_user_id = '$d'",
                    array('id', 'estado', 'pasada_el', 'n_asistieron', 'n_faltaron', 'ajmcm_tipo_c',
                        'lis_listas_stic_sessionsstic_sessions_ida', 'lis_listas_ajmcm_gruposajmcm_grupos_ida', 'lis_listas_contactscontacts_ida'),
                    array(
                        'sesion' => array('relationshipName' => 'lis_listas_stic_sessions', 'fields' => array('id', 'name')),
                        'grupo' => array('relationshipName' => 'lis_listas_ajmcm_grupos', 'fields' => array('id', 'name')),
                    )
                ), array(), array(), array(
                    'sesion' => 'lis_listas_stic_sessionsstic_sessions_ida',
                    'grupo' => 'lis_listas_ajmcm_gruposajmcm_grupos_ida',
                ));
            // ---- Paso 1c: la ficha del participante ----
            case 'ficha':
                $det = $this->scp->detalleDeRegistro($p['contacto'], 'Contacts', sticpa_pl_ficha_fields());
                return self::planas(isset($det->entry_list) ? $det->entry_list : array());
            case 'familyRels':
            case 'familyContacts':
                // Los dos sentidos, y cada lado resuelto por su tabla de enlace (lo que hace la base).
                $rels = array();
                foreach (array('stic_personal_environment_contacts', 'stic_personal_environment_contacts_1') as $link) {
                    $filas = self::planas($rel('Contacts', $p['contacto'], $link, array('id', 'relationship_type', 'start_date', 'end_date',
                        'date_entered', 'stic_personal_environment_contactscontacts_ida', 'stic_personal_environment_contacts_1contacts_ida')));
                    foreach ($filas as $f) {
                        foreach (array('stic_personal_environment_contacts_1' => 'stic_personal_environment_contacts_1contacts_ida',
                            'stic_personal_environment_contacts' => 'stic_personal_environment_contactscontacts_ida') as $l => $campo) {
                            if (empty($f[$campo])) {
                                $c = $rel('stic_Personal_Environment', $f['id'], $l, array('id', 'first_name', 'last_name', 'name', 'phone_mobile', 'email1'));
                                $f[$campo] = isset($c[0]->name_value_list->id->value) ? (string) $c[0]->name_value_list->id->value : '';
                            }
                        }
                        $rels[$f['id']] = $f;
                    }
                }
                if ($recurso === 'familyRels') {
                    return array_values($rels);
                }
                $ids = array();
                foreach ($rels as $f) {
                    foreach (array('stic_personal_environment_contactscontacts_ida', 'stic_personal_environment_contacts_1contacts_ida') as $campo) {
                        if ($f[$campo] !== '' && $f[$campo] !== $p['contacto']) {
                            $ids[] = "'" . $f[$campo] . "'";
                        }
                    }
                }
                return empty($ids) ? array() : self::planas($this->scp->datosDeModulo('Contacts', 'contacts.id IN (' . implode(',', array_unique($ids)) . ')',
                    array('id', 'first_name', 'last_name', 'name', 'phone_mobile', 'email1')));
            case 'avisos':
                $map = sticpa_pl_avi_map();
                return self::planas($rel('Contacts', $p['contacto'], $map['link_contacts'], array('id', $map['f_name'], $map['f_date'],
                    $map['f_motivo'], $map['f_puesto_por'], $map['f_notificado'], 'date_entered')));
            case 'registrationAttendances':
                return self::planas($rel('stic_Registrations', $p['inscripcion'], 'stic_attendances_stic_registrations',
                    array('id', 'status', 'description', 'stic_attendances_stic_sessionsstic_sessions_ida'),
                    array(array('name' => 'stic_attendances_stic_sessions', 'value' => array('id')))
                ), array(), array('stic_attendances_stic_sessionsstic_sessions_ida'));
            case 'personEvents':
                $out = array();
                foreach (self::planas($rel('Contacts', $p['contacto'], 'stic_registrations_contacts', array('id', 'status'))) as $reg) {
                    $ev = $rel('stic_Registrations', $reg['id'], 'stic_registrations_stic_events', array('id', 'name', 'start_date', 'end_date'));
                    $reg['stic_registrations_stic_eventsstic_events_ida'] = isset($ev[0]->name_value_list->id->value) ? (string) $ev[0]->name_value_list->id->value : '';
                    $reg['asistencias'] = self::planas($rel('stic_Registrations', $reg['id'], 'stic_attendances_stic_registrations',
                        array('id', 'status', 'start_date', 'description')));
                    $out[] = $reg;
                }
                return $out;
            // ---- Paso 1d: coordinación ----
            case 'monitorFicha':
                $det = $this->scp->detalleDeRegistro($p['monitor'], 'Contacts', sticpa_pl_monitor_fields());
                return self::planas(isset($det->entry_list) ? $det->entry_list : array());
            case 'seguimientos':
                $map = sticpa_pl_seg_map();
                $rows = self::planas($rel('Contacts', $p['monitor'], $map['link_contacts'],
                    array('id', $map['f_name'], $map['f_text'], $map['f_type'], $map['f_date'], 'assigned_user_name', 'date_entered')));
                // Los tipos los filtra el middleware con la matriz; de serie, coordinación no lee el acompañamiento.
                return $this->matrizAbreAcompanamiento ? $rows : array_values(array_filter($rows, function ($r) use ($map) {
                    return $r[$map['f_type']] !== 'mcm_acompanamiento';
                }));
            // ---- Paso 1e: pasar lista en un evento y grupos de actividad ----
            case 'evInscripciones':
            case 'evPersonas':
            case 'evRelaciones':
                // Cada inscripción con su persona resuelta por su tabla de enlace (lo que hace la base).
                $ins = self::planas($rel('stic_Events', $p['evento'], 'stic_registrations_stic_events',
                    array('id', 'status', 'ajmcm_curso_escolar_c', 'stic_registrations_contactscontacts_ida', 'participation_type'),
                    array(array('name' => 'stic_registrations_contacts', 'value' => array('id')))
                ), array(), array('stic_registrations_contactscontacts_ida'));
                foreach ($ins as $i => $r) {
                    if ($r['stic_registrations_contactscontacts_ida'] === '') {
                        $c = $rel('stic_Registrations', $r['id'], 'stic_registrations_contacts', array('id'));
                        $ins[$i]['stic_registrations_contactscontacts_ida'] = isset($c[0]->name_value_list->id->value) ? (string) $c[0]->name_value_list->id->value : '';
                    }
                }
                if ($recurso === 'evInscripciones') {
                    return $ins;
                }
                $ids = array_values(array_unique(array_filter(array_column($ins, 'stic_registrations_contactscontacts_ida'))));
                if (empty($ids)) {
                    return array();
                }
                if ($recurso === 'evPersonas') {
                    return self::planas($this->scp->datosDeModulo('Contacts', "contacts.id IN ('" . implode("','", $ids) . "')",
                        array('id', 'name', 'first_name', 'last_name', 'ajmcm_etapa_c', 'assigned_user_id', 'assigned_user_name')));
                }
                // Las de cada inscrito, de los tipos de la lista.
                $out = array();
                foreach ($ids as $cid) {
                    foreach (self::planas($this->scp->datosDeRelacion(sticpa_pl_mis_rels_params($cid))) as $r) {
                        $t = strtolower(isset($r['relationship_type']) ? $r['relationship_type'] : '');
                        if (in_array($t, array('participante_mic_com', 'grupo', 'monitor'), true) || strpos($t, 'acompa') === 0) {
                            $r['stic_contacts_relationships_contactscontacts_ida'] = $cid;
                            $out[] = $r;
                        }
                    }
                }
                return $out;
            // La matriz de privacidad (src/plugin/privado.ts). Por defecto, nada oculto y nadie cubre.
            case 'privacidad':
                return $this->marcasOcultas;
            case 'cobertura':
                return array(array('estado' => $this->cubre));
            case 'tarjeta':
                return $this->tarjeta;
            case 'gacGrupos':
            case 'gacMiembros':
                $n = sticpa_gac_nombres();
                $filas = ($recurso === 'gacGrupos')
                    ? self::planas($this->scp->datosDeModulo($n['mod_grupos'], $n['tabla_grupos'] . ".evento_id = '" . $p['evento'] . "'",
                        array('id', 'name', 'tipo', 'agrupacion', 'con_monitor', 'plazas', 'activo', 'evento_id', 'assigned_user_id')))
                    : self::planas($this->scp->datosDeModulo($n['mod_miembros'], $n['tabla_miembros'] . ".evento_id = '" . $p['evento'] . "'",
                        array('id', 'name', 'papel', 'tipo', 'agrupacion', 'evento_id', 'assigned_user_id', $n['m_grupo_ida']),
                        array(
                            'gac_grupo' => array('relationshipName' => $n['m_grupo_link'], 'fields' => array('id')),
                            'gac_persona' => array('relationshipName' => $n['m_persona_link'], 'fields' => array('id')),
                            'gac_insc' => array('relationshipName' => $n['m_insc_link'], 'fields' => array('id')),
                        )
                    ), array('gac_grupo', 'gac_persona', 'gac_insc'));
                // Como la base: solo de la delegación y de ese evento, y el grupo también en su campo plano.
                $out = array();
                foreach ($filas as $f) {
                    if ($f['assigned_user_id'] !== $d || $f['evento_id'] !== $p['evento']) {
                        continue;
                    }
                    if ($recurso === 'gacMiembros' && empty($f[$n['m_grupo_ida']])) {
                        $f[$n['m_grupo_ida']] = !empty($f['gac_grupo']['id']) ? $f['gac_grupo']['id'] : '';
                    }
                    $out[] = $f;
                }
                return $out;
        }
        $this->fail('recurso desconocido: ' . $recurso);
    }

    /**
     * Filas de la API → filas del middleware. `$anidados`: enlaces que el
     * middleware manda anidados. `$planosDeEnlace`: campos planos que el
     * middleware rellena desde su tabla de enlace (en la API pueden venir solo
     * en `link_list`). `$aPlano`: enlaces que el middleware manda como su campo
     * plano.
     */
    private static function planas($rows, $anidados = array(), $planosDeEnlace = array(), $aPlano = array())
    {
        $out = array();
        foreach ((array) $rows as $row) {
            $v = $row->name_value_list;
            $rec = array();
            $enlaces = array();
            foreach ($v as $k => $o) {
                if (substr($k, -5) === '_link') {
                    $enlaces[] = substr($k, 0, -5);
                }
            }
            foreach ($v as $k => $o) {
                $base = preg_replace('/(_link|_id)$/', '', $k);
                if (in_array($k, $enlaces, true) || (in_array($base, $enlaces, true) && $base !== $k)) {
                    continue;
                }
                $rec[$k] = is_object($o) && isset($o->value) && is_scalar($o->value) ? (string) $o->value : '';
            }
            foreach ($enlaces as $e) {
                $lv = $v->{$e . '_link'};
                if (in_array($e, $anidados, true)) {
                    if (!$lv) {
                        $rec[$e] = null;
                        continue;
                    }
                    $campos = array();
                    foreach ($lv as $k => $o) {
                        $campos[$k] = isset($o->value) ? (string) $o->value : '';
                    }
                    $campos['id'] = (string) $v->{$e . '_id'}->value;
                    $campos['name'] = (string) $v->$e->value;
                    // La salud viaja como marca, nunca el texto (src/reads/pasar-lista.ts).
                    foreach (array('ajmcm_descripcion_allergies__c', 'ajmcm_descripcion_intoler_c', 'ajmcm_descripcion_tratam_c') as $s) {
                        if (isset($campos[$s])) {
                            $campos[$s] = trim($campos[$s]) !== '' ? 'si' : '';
                        }
                    }
                    $rec[$e] = $campos;
                } elseif (isset($aPlano[$e]) && (!isset($rec[$aPlano[$e]]) || $rec[$aPlano[$e]] === '')) {
                    $rec[$aPlano[$e]] = (string) $v->{$e . '_id'}->value;
                }
            }
            foreach ($planosDeEnlace as $campo) {
                if (!isset($rec[$campo]) || $rec[$campo] === '') {
                    $rec[$campo] = sticpa_pl_link_id($row);
                }
            }
            $out[] = $rec;
        }
        return $out;
    }

    // ---- Las pruebas -------------------------------------------------------

    /** Las pantallas de los pasos 1a y 1b. */
    public static function pantallas()
    {
        return array(
            'portada' => array('single_stic_pasar_lista', array()),
            'portada de coordinación' => array('single_stic_pasar_lista', array('__coord' => 'COM')),
            'árbol de grupos' => array('single_stic_pasar_lista_grupos', array()),
            'marcar' => array('single_stic_pasar_lista_marcar', array('grupo' => 'g1')),
            'resumen' => array('single_stic_pasar_lista_resumen', array()),
            'mis grupos' => array('single_stic_mis_grupos', array()),
            'mis grupos, un grupo' => array('single_stic_mis_grupos', array('grupo' => 'g1')),
            'coordinación' => array('single_stic_coordinacion', array('__coord' => 'COM')),
            // Paso 1c.
            'ficha' => array('single_stic_pasar_lista_ficha', array('participante' => 'c1', 'grupo' => 'g1')),
            'ficha con eventos' => array('single_stic_pasar_lista_ficha', array('participante' => 'c1', 'grupo' => 'g1', '__evPersona' => true)),
            // Paso 1d: la ficha de un monitor vista por otra persona que coordina, con seguimientos de los tres tipos.
            'ficha del monitor' => array('single_stic_pasar_lista_monitor', array('__coord' => 'COM', '__como' => 'coord1', '__seg' => true, 'monitor' => 'm1')),
            'lista de monitores' => array('single_stic_pasar_lista_monitores', array('__coord' => 'COM')),
            // Paso 1e: la lista del autobús (con alguien de Burriana), con grupos de actividad y su pestaña.
            'evento' => array('single_stic_pasar_lista_evento', array('evento' => 'ev-bus', '__scp' => array('conEventos' => true, 'conBurriana' => true))),
            'evento con grupos' => array('single_stic_pasar_lista_evento', array('evento' => 'ev-bus', '__scp' => array('conEventos' => true, 'conGac' => true))),
            'pestaña de patrullas' => array('single_stic_pasar_lista_evento', array('evento' => 'ev-bus', 'grupos' => 'patrulla|', '__scp' => array('conEventos' => true, 'conGac' => true))),
        );
    }

    private function pintar($page, $req, $conMiddleware)
    {
        $this->setUp();
        if ($conMiddleware) {
            $this->encender();
        }
        if (isset($req['__coord'])) {
            $this->scp->coordEtapa = $req['__coord'];
            unset($req['__coord']);
        }
        if (isset($req['__scp'])) {
            foreach ($req['__scp'] as $prop => $valor) {
                $this->scp->$prop = $valor;
            }
            unset($req['__scp']);
        }
        if (isset($req['__como'])) {
            $_SESSION['scp_user_id'] = $req['__como'];
            unset($req['__como']);
        }
        if (isset($req['__seg'])) {
            $this->scp->seguimientos = array(
                array('type' => 'mcm_incidencia', 'texto' => 'Se fue antes sin avisar'),
                array('type' => 'mcm_valoracion', 'texto' => 'Buen trimestre'),
                array('type' => 'mcm_acompanamiento', 'texto' => 'ESTO ES PRIVADO'),
            );
            unset($req['__seg']);
        }
        if (isset($req['__evPersona'])) {
            $this->scp->conEventos = true;
            $this->scp->evPersona = true;
            unset($req['__evPersona']);
        }
        $_REQUEST = $req;
        $_GET = $req;
        return $this->render($page);
    }

    #[PHPUnit\Framework\Attributes\DataProvider('pantallas')]
    public function testCadaPantallaSaleIgualPorElMiddleware($page, $req)
    {
        $porApi = $this->pintar($page, $req, false);
        $llamadasApi = $this->scp->calls;
        $this->assertNotEmpty($llamadasApi, 'la pantalla tiene que leer algo');

        $porMw = $this->pintar($page, $req, true);
        // La tarjeta de un compañero solo la sabe dar el middleware (inc/stic-privacidad.php): por la API, la fila es solo su nombre.
        $porMw = preg_replace(array('/ pl-rowtap" role="button"[^>]*>/', '/(<div class="pl-rowwrap pl-rowstatic">.*?)<span class="pl-detail pl-detail--static">.*?<\/span><\/div>/s'), array('">', '$1</div>'), $porMw);
        $this->assertSame($porApi, $porMw, 'la pantalla cambia al leer por el middleware');
        $this->assertNotEmpty($this->lotes, 'no ha pedido nada al middleware');
        $this->assertSame('sql', sticpa_mw_estado());

        // Lo que sigue yendo al CRM son solo los cargadores de pasos posteriores
        // (fichas, seguimientos…), nunca uno de los de 1a y 1b.
        $deFase1 = array('getRecordsModule:ajmcm_GRUPOS', 'getRecordsModule:stic_Contacts_Relationships',
            'getRecordsModule:stic_Events', 'getRecordsModule:LIS_listas', 'getRecordsModule:stic_Attendances');
        $this->assertSame(array(), array_values(array_intersect($this->scp->calls, $deFase1)),
            'una lectura de la fase 1 ha ido a la API');
        $this->assertLessThan(count($llamadasApi), count($this->scp->calls));
    }

    /**
     * GUARDAR CON EL MIDDLEWARE ENCENDIDO. Escribir sigue por la API; la
     * relectura que confirma «Lista guardada» va a la base (decisión
     * `relectura`), sin memo: tiene que ver lo que se acaba de escribir.
     */
    public function testGuardarEscribePorLaApiYReleePorElMiddleware()
    {
        $this->setUp();
        $this->encender();
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'no_justified')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString('Lista guardada', $html);
        $escritas = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        }));
        $this->assertCount(1, $escritas);
        $this->assertSame('no_justified', $escritas[0]['data']['status']);
        // Después de escribir, la relectura de la sesión ha salido del middleware.
        $despues = array_merge(...array_slice($this->lotes, 1));
        $this->assertContains('sessionAttendances', $despues);
        $this->assertSame(array(), array_values(array_intersect($this->scp->calls, array('getRecordsModule:LIS_listas'))));
    }

    public function testLaPortadaEsUnLotePorTanda()
    {
        $this->pintar('single_stic_pasar_lista', array(), true);
        $this->assertSame(array(), $this->scp->calls, 'la portada no debería tocar el CRM');
        $this->assertCount(2, $this->lotes, 'una petición por tanda: ' . json_encode($this->lotes));
        $primera = $this->lotes[0];
        sort($primera);
        $this->assertSame(array('events', 'groups', 'listas', 'myRels', 'relations'), $primera);
        $this->assertSame(array('eventSessions'), array_unique($this->lotes[1]));
    }

    /**
     * EL COSTE CON EL MIDDLEWARE: peticiones al middleware por pantalla (cada
     * una es un viaje y una conexión a la base) y ninguna lectura al CRM. Es
     * el CosteLlamadasTest de este camino: el número no sube sin que se vea.
     */
    public function testTopesDePeticionesAlMiddleware()
    {
        $topes = array(
            'portada' => 2, 'portada de coordinación' => 2, 'árbol de grupos' => 2, 'marcar' => 3,
            'resumen' => 2, 'mis grupos' => 1, 'mis grupos, un grupo' => 1, 'coordinación' => 2,
            // La ficha: lo sensible va en su propia petición dentro de la misma tanda.
            'ficha' => 5, 'ficha con eventos' => 5, 'ficha del monitor' => 5, 'lista de monitores' => 3,
            // El evento: 2 peticiones (por la API, además, una consulta por inscrito para su curso).
            'evento' => 2, 'evento con grupos' => 2, 'pestaña de patrullas' => 2,
        );
        foreach (self::pantallas() as $nombre => $p) {
            $this->pintar($p[0], $p[1], true);
            $this->assertLessThanOrEqual($topes[$nombre], count($this->lotes), $nombre . ': ' . json_encode($this->lotes));
            $this->assertSame(array(), $this->scp->calls, $nombre . ' ha leído del CRM');
        }
    }

    // ---- Quién ve qué (la matriz de privacidad de cada delegación) --------

    /** La ficha de alguien de otro grupo: sin contacto, ni salud, ni papeles. */
    private function ocultarTodo()
    {
        $this->encender();
        $this->oculto = array(
            'allergies' => array('ajmcm_descripcion_allergies__c', 'ajmcm_descripcion_intoler_c'),
            'treatments' => array('ajmcm_descripcion_tratam_c'),
            'conditions' => array('ajmcm_descripcion_enfermed_c', 'ajmcm_descripcion_otros_c'),
            'phones' => array('phone_mobile', 'phone_other'),
            'mail' => array('email1'),
            'consents' => array('ajmcm_menorwhatsapp_c', 'ajmcm_aut_participar_c', 'ajmcm_acepta_lopd_c'),
            'notices' => array(),
        );
        $_REQUEST = $_GET = array('participante' => 'c1', 'grupo' => 'g1');
    }

    public function testLoQueLaDelegacionNoEnsenaSeDiceYNoPareceQueFalta()
    {
        $this->ocultarTodo();
        $html = $this->render('single_stic_pasar_lista_ficha');
        $this->assertStringContainsString('Tu delegación no te enseña los teléfonos, los correos, la salud, las autorizaciones y los avisos.', $html);
        foreach (array('sin teléfono', 'Nadie de la familia', 'no tiene familia', 'Autorizaciones', 'Avisos de comportamiento', 'data-pl-aviso-form',
            'pl-cubrir', 'data-pl-no-guardar') as $no) {
            $this->assertStringNotContainsString($no, $html);
        }
    }

    public function testConLosAvisosOcultosTampocoSePonen()
    {
        $this->ocultarTodo();
        $_POST = array('pl_aviso_motivo' => 'Algo', 'pl_nonce' => wp_create_nonce('pl_ficha_c1'));
        $html = $this->render('single_stic_pasar_lista_ficha');
        $this->assertStringContainsString('tampoco puedes ponerlos', $html);
        $this->assertSame(array(), $this->scp->writes);
    }

    public function testCubrirUnGrupoLoAbreHoyYNoSeGuardaEnElMovil()
    {
        $this->ocultarTodo();
        $this->cubre = 'disponible';
        $antes = $this->render('single_stic_pasar_lista_ficha');
        $this->assertStringContainsString('name="pl_cubrir"', $antes);
        $this->assertStringContainsString('Queda apuntado y lo ve coordinación', $antes);

        $_POST = array('pl_cubrir' => '1', 'pl_nonce' => wp_create_nonce('pl_cubrir_g1'));
        $html = $this->render('single_stic_pasar_lista_ficha');
        $this->assertCount(1, $this->cubiertos);
        $this->assertSame('g1', $this->cubiertos[0]['grupo']);
        // La ficha se vuelve a leer: la de antes, en caché, era sin cubrir.
        $this->assertStringContainsString('Hoy estás cubriendo este grupo', $html);
        $this->assertStringContainsString('Tu delegación no te enseña los avisos.', $html);
        $this->assertStringContainsString('data-pl-no-guardar', $html);
        $this->assertStringNotContainsString('name="pl_cubrir"', $html);
    }

    public function testLaFichaEnCacheEsDeQuienMira()
    {
        $this->ocultarTodo();
        $this->assertTrue(sticpa_pl_oculto(sticpa_pl_ficha($this->scp, 'c1'), 'phones'));
        $_SESSION['scp_user_id'] = 'm2';
        $this->oculto = array();
        $this->assertFalse(sticpa_pl_oculto(sticpa_pl_ficha($this->scp, 'c1'), 'phones'), 'ha visto la ficha filtrada para otra persona');
        $_SESSION['scp_user_id'] = 'm1';
        $this->assertTrue(sticpa_pl_oculto(sticpa_pl_ficha($this->scp, 'c1'), 'phones'));
    }

    public function testLasMarcasQueNoPuedeVerNoSalen()
    {
        $this->encender();
        $persona = array('id' => 'c1', 'marcas' => array('no_solo', 'salud', 'patologias'));
        $this->marcasOcultas = array(array('id' => 'c1', 'marcas' => 'patologias'));
        $this->assertSame(array('no_solo', 'salud'), sticpa_pl_marcas_para($this->scp, $persona));
        $this->assertSame(array('salud'), sticpa_pl_marcas_para($this->scp, array('id' => 'c2', 'marcas' => array('salud'))));
    }

    public function testLaTarjetaDeUnCompanero()
    {
        $this->encender();
        $this->tarjeta = array(array('id' => 'm2', 'nombre' => 'Ana Prueba', 'grupos' => 'C1.1', 'movil' => '600 111 222', 'otro' => '',
            'correo' => '', 'no_llamar' => '', 'alergias' => 'Nueces', 'intolerancias' => '', '_oculto' => 'mail'));
        $t = sticpa_pl_tarjeta($this->scp, 'm2');
        $this->assertSame(array('Monitor/a de', 'Teléfono', 'Alergias'), array_column($t['items'], 'label'));
        $this->assertCount(2, $t['acciones']);
        $this->assertSame('Tu delegación no te enseña su correo.', $t['nota']);
        // Lo delicado que la delegación haya abierto, línea a línea; abierto y vacío, se dice.
        $this->tarjeta[0]['mas'] = array(
            array('block' => 'health', 'title' => 'Otra salud', 'rows' => array()),
            array('block' => 'identity', 'title' => 'Dirección y nacimiento', 'rows' => array(array('label' => 'Dirección', 'value' => 'Calle Inventada 1'))),
        );
        $t = sticpa_pl_tarjeta($this->scp, 'm2');
        $this->assertSame(array('Otra salud', 'Dirección'), array_column(array_slice($t['items'], 3), 'label'));
        $this->assertSame(array('Nada anotado.', 'Calle Inventada 1'), array_column(array_slice($t['items'], 3), 'text'));
        // Quien pide que no le llamen: su número, sin botones.
        $this->tarjeta[0]['no_llamar'] = '1';
        $t = sticpa_pl_tarjeta($this->scp, 'm2');
        $this->assertSame(array(), $t['acciones']);
        $this->assertStringContainsString('no se le llame', $t['nota']);
        // Sin fila no hay tarjeta, y no se busca por la API.
        $this->tarjeta = array();
        $this->assertNull(sticpa_pl_tarjeta($this->scp, 'm2'));
        $this->assertSame(array(), $this->scp->calls);
    }

    public function testLaFichaDeUnMonitorConElPapeleoOculto()
    {
        $req = array('__coord' => 'COM', '__como' => 'coord1', '__seg' => true, 'monitor' => 'm1');
        $entera = $this->pintar('single_stic_pasar_lista_monitor', $req, true);
        $this->assertStringContainsString('En regla', $entera);
        $this->oculto = array('paperwork' => array('ajmcm_aut_del_sex_c', 'ajmcm_cert_del_sex_c'), 'mail' => array('email1'));
        $html = $this->render('single_stic_pasar_lista_monitor');
        $this->assertStringContainsString('Tu delegación no te enseña su correo y su papeleo.', $html);
        foreach (array('En regla', 'Falta:', 'Sin correo en el CRM') as $no) {
            $this->assertStringNotContainsString($no, $html);
        }
    }

    /** Qué tipos lee cada papel lo dice la matriz: lo que llega del middleware se enseña. */
    public function testLaMatrizPuedeAbrirElAcompanamientoACoordinacion()
    {
        $porApi = $this->pintar('single_stic_pasar_lista_monitor', array('__coord' => 'COM', '__como' => 'coord1', '__seg' => true, 'monitor' => 'm1'), false);
        $this->assertStringNotContainsString('ESTO ES PRIVADO', $porApi);
        $this->matrizAbreAcompanamiento = true;
        $porMw = $this->pintar('single_stic_pasar_lista_monitor', array('__coord' => 'COM', '__como' => 'coord1', '__seg' => true, 'monitor' => 'm1'), true);
        $this->assertStringContainsString('ESTO ES PRIVADO', $porMw);
        // Lo de uno mismo, nunca.
        $_SESSION['scp_user_id'] = 'm1';
        $this->assertSame(array(), sticpa_pl_seguimientos($this->scp, 'm1', array('coordinacion')));
    }

    public function testMarcarSinTocarElCrm()
    {
        $this->pintar('single_stic_pasar_lista_marcar', array('grupo' => 'g1'), true);
        $this->assertSame(array(), $this->scp->calls);
        $recursos = array_merge(...$this->lotes);
        foreach (array('eventSessions', 'eventRegistrations', 'sessionAttendances', 'attendancesForSessions') as $r) {
            $this->assertContains($r, $recursos);
        }
    }

    public function testSiNoContestaSeLeePorLaApiYSePausa()
    {
        $porApi = $this->pintar('single_stic_pasar_lista', array(), false);
        $this->setUp();
        $this->encender();
        $this->modo = 'caido';
        $_REQUEST = $_GET = array();
        $html = $this->render('single_stic_pasar_lista');
        $this->assertSame($porApi, $html);
        $this->assertCount(1, $this->lotes, 'tras el primer fallo no se vuelve a intentar en la misma petición');
        $this->assertNotEmpty($this->scp->calls);
        $this->assertNotFalse(get_transient('sticpa_mw_caido'), 'queda en pausa para las siguientes');
        $this->assertStringContainsString('API', sticpa_mw_badge_html() ?: 'API');

        // La siguiente petición ni lo intenta.
        unset($GLOBALS['sticpa_mw']);
        $this->lotes = array();
        $this->scp = new FakeSCP();
        $this->render('single_stic_pasar_lista');
        $this->assertSame(array(), $this->lotes);
    }

    public function testUnRechazoEsDeEstaPersonaYNoPausaALosDemas()
    {
        $porApi = $this->pintar('single_stic_pasar_lista', array(), false);
        $this->setUp();
        $this->encender();
        $this->modo = 'rechaza';
        $this->assertSame($porApi, $this->render('single_stic_pasar_lista'));
        $this->assertCount(1, $this->lotes);
        $this->assertFalse(get_transient('sticpa_mw_caido'));
    }

    public function testSinConfigurarOEnModoAdminsNoSeUsa()
    {
        // Sin URL ni secreto: nada.
        $this->assertFalse(sticpa_mw_on('groups'));
        // Configurado pero en modo «admins» y quien entra no lo es.
        $this->encender();
        $GLOBALS['__stic_options']['sticpa_mw_modo'] = 'admins';
        unset($GLOBALS['sticpa_mw']);
        $this->assertFalse(sticpa_mw_on('groups'));
        // En la lista de quienes lo prueban.
        $GLOBALS['__stic_options']['sticpa_mw_admins'] = 'otro, m1';
        unset($GLOBALS['sticpa_mw']);
        $this->assertTrue(sticpa_mw_on('groups'));
        // Y con ?mw=0 un administrador ve la pantalla por la API.
        $_GET['mw'] = '0';
        $this->assertFalse(sticpa_mw_on('groups'));
        // Un secreto corto deja la puerta cerrada.
        $_GET = array();
        $GLOBALS['__stic_filters']['sticpa_mw_secret'] = 'corto';
        $this->assertFalse(sticpa_mw_on('groups'));
    }

    public function testElCalentadorNuncaVaPorElMiddleware()
    {
        $this->encender();
        $this->assertTrue(sticpa_mw_on('groups'));
        sticpa_pl_delegation_forced('deleg-castellon');
        try {
            $this->assertFalse(sticpa_mw_on('groups'));
        } finally {
            sticpa_pl_delegation_forced('');
        }
    }

    public function testLaFirmaEsLaDelMiddleware()
    {
        // Calculada con src/authz/plugin-signature.ts (`sign`) para estos mismos datos.
        $this->assertSame(
            '6f16987064b7cc140e6d53acf893ce15a5583d0465da5e08752ebd3dfdfbbe37',
            sticpa_mw_signature(self::SECRET, '1793268000', 'post', '/plugin/v1/lote', '{"persona":"m1"}')
        );
    }

    public function testLasFilasTomanLaFormaDeLaApi()
    {
        $rows = sticpa_mw_api_rows(array(array(
            'id' => 'r1',
            'relationship_type' => 'monitor',
            'grupo' => array('id' => 'g1', 'name' => 'C1'),
            'persona' => null,
        )));
        $v = $rows[0]->name_value_list;
        $this->assertSame('r1', $rows[0]->id);
        $this->assertSame('monitor', $v->relationship_type->value);
        $this->assertSame('C1', $v->grupo->value);
        $this->assertSame('g1', $v->grupo_id->value);
        $this->assertSame('C1', $v->grupo_link->name->value);
        $this->assertSame('', $v->persona->value);
        $this->assertNull($v->persona_link);
        $this->assertSame(array(), $rows[0]->link_list);
    }

    /** El modo comparar de los administradores, con la ficha de una persona: todo igual por los dos lados. */
    public function testElModoCompararNoEncuentraDiferencias()
    {
        $this->encender();
        $this->scp->conEventos = true;
        $this->scp->evPersona = true;
        $_GET = array('participante' => 'c1', 'mw_comparar' => '1');
        $html = sticpa_mw_comparar_html($this->scp);
        foreach (array('groups', 'relations', 'myRels', 'events', 'listas', 'ficha', 'familyRels', 'avisos', 'personEvents') as $caso) {
            $this->assertStringContainsString('<code>' . $caso . '</code>', $html);
        }
        $this->assertStringContainsString('<code>registrationAttendances ', $html);
        $this->assertStringNotContainsString('diferencias', strip_tags($html), $html);
        $this->assertStringNotContainsString('no ha contestado', $html);
        // Y sin un solo dato de la persona en pantalla: solo ids y formas.
        $this->assertStringNotContainsString('Solete', $html);
    }

    /** Y con la ficha de un monitor vista por quien coordina. */
    public function testElModoCompararIncluyeLaFichaDelMonitor()
    {
        $this->encender();
        $this->scp->coordEtapa = 'COM';
        $_SESSION['scp_user_id'] = 'coord1';
        $this->scp->seguimientos = array(array('type' => 'mcm_incidencia', 'texto' => 'Se fue antes sin avisar'));
        $_GET = array('monitor' => 'm1', 'mw_comparar' => '1');
        $html = sticpa_mw_comparar_html($this->scp);
        $this->assertStringContainsString('<code>monitorFicha</code>', $html);
        $this->assertStringContainsString('<code>seguimientos</code>', $html);
        $this->assertStringNotContainsString('diferencias', strip_tags($html), $html);
        $this->assertStringNotContainsString('Se fue antes', $html);
    }

    /** Lo de familias (06/11/2026): sus inscripciones y lo que cuelga, con `?mw_comparar=familias` y nada de Pasar Lista. */
    public function testElModoCompararIncluyeLoDeFamilias()
    {
        require_once __DIR__ . '/../inc/stic-events.php';
        $this->encender();
        $this->scp->evPersona = true;
        $_SESSION['scp_user_id'] = 'c1';
        $_GET = array('mw_comparar' => 'familias');
        $html = sticpa_mw_comparar_html($this->scp);
        foreach (array('vinculo inscripciones', 'vinculo pagos', 'vinculo compromisos que paga', 'vinculo evento de la inscripción evr-bus', 'eventosVentana') as $caso) {
            $this->assertStringContainsString('<code>' . $caso . '</code>', $html);
        }
        $this->assertStringNotContainsString('<code>groups</code>', $html);
        $this->assertStringNotContainsString('diferencias', strip_tags($html), $html);
        $this->assertStringNotContainsString('no ha contestado', $html);
    }

    /** Después de escribir, lo traído del middleware en la tanda no se sirve (Pagos al volver del TPV). */
    public function testOlvidarLaMemoriaDeLaApiOlvidaTambienLaDelMiddleware()
    {
        $st = &sticpa_mw_state();
        $st['memo'] = array('clave' => array('ok' => true, 'rows' => array()));
        SugarRestApiCall::forgetMemo();
        $this->assertSame(array(), sticpa_mw_state()['memo']);
    }

    /** Y con un evento de pasar lista y sus grupos de actividad. */
    public function testElModoCompararIncluyeElEvento()
    {
        $this->encender();
        $this->scp->conEventos = true;
        $this->scp->conBurriana = true;
        $this->scp->conGac = true;
        $_GET = array('evento' => 'ev-bus', 'mw_comparar' => '1');
        $html = sticpa_mw_comparar_html($this->scp);
        foreach (array('evInscripciones', 'evPersonas', 'evRelaciones', 'gacGrupos', 'gacMiembros') as $caso) {
            $this->assertStringContainsString('<code>' . $caso . '</code>', $html);
        }
        $this->assertStringNotContainsString('diferencias', strip_tags($html), $html);
        $this->assertStringNotContainsString('no ha contestado', $html);
    }

    public function testGuardarOlvidaLoTraido()
    {
        $this->encender();
        $st = &sticpa_mw_state();
        $st['memo']['x'] = array('ok' => true, 'rows' => array());
        sticpa_pl_flush($this->scp, 'state');
        $this->assertSame(array(), $st['memo']);
    }

    public function testLaEtiquetaSoloLaVenLosAdministradores()
    {
        $this->encender();
        $this->assertSame('', sticpa_mw_badge_html(), 'en modo todos, quien no es administrador no la ve');
        $GLOBALS['__stic_options']['sticpa_mw_admins'] = 'm1';
        unset($GLOBALS['sticpa_mw']);
        $this->pintar('single_stic_pasar_lista', array(), true);
        $GLOBALS['__stic_options']['sticpa_mw_admins'] = 'm1';
        $st = &sticpa_mw_state();
        $st['admin'] = null;
        $this->assertStringContainsString('SQL', sticpa_mw_badge_html());
    }
}
