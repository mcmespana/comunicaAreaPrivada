<?php

use PHPUnit\Framework\TestCase;

if (!class_exists('StiRedirect')) {
    /** El handler «redirige»: se corta aquí, antes del `exit`, y se mira a dónde. */
    class StiRedirect extends Exception
    {
        public $url;
        public function __construct($url)
        {
            parent::__construct('redirect: ' . $url);
            $this->url = (string) $url;
        }
    }
}
if (!function_exists('wp_safe_redirect')) {
    function wp_safe_redirect($url, $status = 302)
    {
        throw new StiRedirect($url);
    }
}
if (!function_exists('is_admin')) {
    function is_admin()
    {
        return false;
    }
}
if (!function_exists('remove_query_arg')) {
    function remove_query_arg($keys, $url = false)
    {
        $url = $url !== false ? $url : (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $parts = explode('?', $url, 2);
        parse_str($parts[1] ?? '', $q);
        foreach ((array) $keys as $k) {
            unset($q[$k]);
        }
        return $parts[0] . ($q ? '?' . http_build_query($q) : '');
    }
}
if (!function_exists('sanitize_email')) {
    function sanitize_email($e) { return filter_var(trim((string) $e), FILTER_VALIDATE_EMAIL) ?: ''; }
}
if (!function_exists('is_email')) {
    function is_email($e) { return (bool) filter_var((string) $e, FILTER_VALIDATE_EMAIL); }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key($k) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $k)); }
}
if (!function_exists('wp_mail')) {
    /** Los correos «enviados» se apuntan, para mirar a quién se mandó y qué llevaban. */
    function wp_mail($to, $subject, $body, $headers = '')
    {
        $GLOBALS['__stic_mails'][] = array('to' => $to, 'subject' => $subject, 'body' => $body);
        return true;
    }
}

/** El CRM de mentira de una familia: madre (con correo) e hijas (con el mismo correo, o sin ninguno). */
class CrmDeFamilia extends SugarRestApiCall
{
    /** @var array id => array('name' =>, 'email' =>, 'dni' =>, 'tutores' => [ids]) */
    public $personas = array();
    public $caido = false;

    public function __construct()
    {
        // A propósito sin parent::__construct(): aquel abre sesión con el CRM.
    }

    private function entry($id)
    {
        $p = $this->personas[$id];
        return (object) array('id' => $id, 'name_value_list' => (object) array(
            'name' => (object) array('value' => $p['name']),
            'email1' => (object) array('value' => $p['email']),
        ));
    }

    public function getContactsByEmail($email, $module, $max = 8)
    {
        $this->lastError = $this->caido ? 'red: timeout' : '';
        $out = array();
        foreach ($this->personas as $id => $p) {
            if (!$this->caido && $p['email'] === $email) {
                $out[] = $this->entry($id);
            }
        }
        usort($out, function ($a, $b) {
            return strcmp($a->name_value_list->name->value . $a->id, $b->name_value_list->name->value . $b->id);
        });
        return array_slice($out, 0, $max);
    }

    public function getContactsByIds($ids, $module)
    {
        $out = array();
        foreach ($ids as $id) {
            if (isset($this->personas[$id])) {
                $out[] = $this->entry($id);
            }
        }
        return $out;
    }

    public function getContactByDocument($dni, $module)
    {
        foreach ($this->personas as $id => $p) {
            if (($p['dni'] ?? '') === $dni) {
                return $this->entry($id);
            }
        }
        return null;
    }

    public function getTutorsOfContact($childId, $tipos = array(), $max = 4)
    {
        $out = array();
        foreach ($this->personas[$childId]['tutores'] ?? array() as $t) {
            $out[] = $this->entry($t);
        }
        return $out;
    }

    public function getRecordDetail($id, $module, $fields = null)
    {
        return (object) array('entry_list' => isset($this->personas[$id]) ? array($this->entry($id)) : array());
    }
}

/**
 * UN CORREO, VARIAS FICHAS (20/12/2026).
 * ----------------------------------------------------------------------------
 * Una madre y sus dos hijas llevaban el mismo correo en la ficha. El acceso cogía
 * UNA al azar (siempre la misma, la de una hija) y la madre no podía pasar a la
 * otra hija: el selector de hijos solo existe en la ficha del tutor. Y con el
 * DNI de una hija sin correo propio, «no tenemos ningún correo tuyo» aunque la
 * madre sí tuviera.
 *
 * Aquí se fija: el correo lleva todas las fichas; tras el código o el enlace se
 * pregunta con cuál entrar; y un hijo sin correo manda el acceso a SU familia.
 */
final class AccesoFamiliaTest extends TestCase
{
    private const MAIL = 'madre@ejemplo.org';

    /** @var CrmDeFamilia */
    private $crm;

    public static function setUpBeforeClass(): void
    {
        // El enlace del correo pasa por la ruta puente de la app.
        require_once __DIR__ . '/../inc/stic-app-links.php';
    }

    protected function setUp(): void
    {
        $_SESSION = array();
        $_REQUEST = array();
        $_GET = array();
        $_SERVER['REQUEST_URI'] = '/ap/';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $GLOBALS['__stic_transients'] = array();
        $GLOBALS['__stic_mails'] = array();
        $GLOBALS['__stic_filters'] = array();
        $this->crm = new CrmDeFamilia();
        $this->crm->personas = array(
            'paula' => array('name' => 'Paula Barbera', 'email' => self::MAIL, 'dni' => '20471700K', 'tutores' => array()),
            'berta' => array('name' => 'Berta Granell', 'email' => self::MAIL, 'dni' => '27416303G', 'tutores' => array('paula')),
            'candela' => array('name' => 'Candela Granell', 'email' => self::MAIL, 'dni' => '27416304M', 'tutores' => array('paula')),
            'sola' => array('name' => 'Lucía Sola', 'email' => 'lucia@ejemplo.org', 'dni' => '11111111H', 'tutores' => array()),
            // Un hijo SIN correo propio, cuyo tutor sí lo tiene.
            'nico' => array('name' => 'Nico Soler', 'email' => '', 'dni' => '22222222J', 'tutores' => array('paula')),
            // Y uno cuya familia tampoco tiene.
            'huerfano' => array('name' => 'Hugo Huérfano', 'email' => '', 'dni' => '33333333P', 'tutores' => array()),
        );
        SugarRestApiCall::$objSCP = $this->crm;
    }

    protected function tearDown(): void
    {
        SugarRestApiCall::$objSCP = null;
        $_SESSION = array();
        $_REQUEST = array();
        $_GET = array();
    }

    /** Llama a un handler que acaba en redirección y devuelve a dónde. */
    private function redirigido(callable $f): string
    {
        try {
            $f();
        } catch (StiRedirect $r) {
            return $r->url;
        }
        $this->fail('No redirigió');
    }

    private function pedirAcceso(string $correo): string
    {
        $_REQUEST = array('forgot-password-email-address' => $correo, 'scp_current_url' => '/ap/?stic_auth=1');
        return $this->redirigido('sticpa_handle_send_access');
    }

    private function pedirAccesoPorDni(string $dni): string
    {
        $_REQUEST = array('sticpa_dni' => $dni, 'scp_current_url' => '/ap/?stic_auth=1');
        return $this->redirigido('sticpa_handle_send_access_dni');
    }

    /** El código de 6 cifras del último correo (va en el asunto). */
    private function codigoDelUltimoCorreo(): string
    {
        $mail = end($GLOBALS['__stic_mails']);
        preg_match('/^(\d{3}) (\d{3}) /', $mail['subject'], $m);
        return $m[1] . $m[2];
    }

    /** El enlace mágico del último correo. */
    private function enlaceDelUltimoCorreo(): string
    {
        $mail = end($GLOBALS['__stic_mails']);
        preg_match('/href="([^"]+)"/', $mail['body'], $m);
        $url = html_entity_decode($m[1]);
        // Pasa por la ruta puente de la app: el enlace del área va dentro.
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        if (isset($q['acceso_magico'])) {
            return $q['acceso_magico'];
        }
        foreach ($q as $v) {
            if (is_string($v) && strpos($v, 'acceso_magico=') !== false) {
                parse_str((string) parse_url($v, PHP_URL_QUERY), $q2);
                return $q2['acceso_magico'];
            }
        }
        $this->fail('El correo no lleva enlace mágico: ' . $url);
    }

    // -----------------------------------------------------------------
    // Varias fichas con el mismo correo
    // -----------------------------------------------------------------

    public function test_un_correo_compartido_manda_un_solo_correo_que_lleva_todas_las_fichas(): void
    {
        $url = $this->pedirAcceso(self::MAIL);

        $this->assertStringContainsString('sticpa_code=1', $url);
        $this->assertCount(1, $GLOBALS['__stic_mails'], 'un correo, no uno por ficha');
        // No se saluda a una sola: lo leen varias.
        $this->assertStringNotContainsString('Hola Paula', $GLOBALS['__stic_mails'][0]['body']);

        $valid = sticpa_validate_magic_link($this->enlaceDelUltimoCorreo());
        $this->assertSame('Contacts', $valid[0]);
        $this->assertEqualsCanonicalizing(array('paula', 'berta', 'candela'), sticpa_contact_ids_split($valid[1]));
    }

    public function test_un_correo_con_una_sola_ficha_sigue_como_siempre(): void
    {
        $this->pedirAcceso('lucia@ejemplo.org');

        $valid = sticpa_validate_magic_link($this->enlaceDelUltimoCorreo());
        $this->assertSame(array('Contacts', 'sola'), $valid);
        $this->assertSame(array('Contacts', 'sola'), sticpa_otp_verify('lucia@ejemplo.org', $this->codigoDelUltimoCorreo()));
    }

    public function test_el_codigo_de_un_correo_compartido_pregunta_con_cual_entrar_y_no_abre_sesion(): void
    {
        $this->pedirAcceso(self::MAIL);
        $_REQUEST = array(
            'sticpa_otp_email' => self::MAIL,
            'sticpa_otp_code' => $this->codigoDelUltimoCorreo(),
            'scp_current_url' => '/ap/?stic_auth=1',
        );
        $url = $this->redirigido('sticpa_handle_verify_code');

        $this->assertStringContainsString('sticpa_quien=1', $url);
        $this->assertArrayNotHasKey('scp_user_id', $_SESSION, 'todavía no ha elegido: no hay identidad');
        $choice = sticpa_choice_pending();
        $this->assertNotNull($choice);
        $this->assertSame(array('Berta Granell', 'Candela Granell', 'Paula Barbera'), array_column($choice['people'], 'name'));
    }

    public function test_elegir_una_ficha_de_las_del_correo_entra_como_ella(): void
    {
        $this->pedirAcceso(self::MAIL);
        $_REQUEST = array('sticpa_otp_email' => self::MAIL, 'sticpa_otp_code' => $this->codigoDelUltimoCorreo(), 'scp_current_url' => '/ap/?stic_auth=1');
        $this->redirigido('sticpa_handle_verify_code');

        $_REQUEST = array('sticpa_person' => 'paula', 'scp_current_url' => '/ap/?stic_auth=1');
        $url = $this->redirigido('sticpa_handle_choose_person');

        $this->assertStringNotContainsString('sticpa_quien', $url);
        $this->assertSame('paula', $_SESSION['scp_user_id']);
        $this->assertArrayNotHasKey('sticpa_choose', $_SESSION, 'la elección se gasta');
    }

    public function test_no_se_puede_elegir_una_ficha_que_no_era_del_correo(): void
    {
        $this->pedirAcceso(self::MAIL);
        $_REQUEST = array('sticpa_otp_email' => self::MAIL, 'sticpa_otp_code' => $this->codigoDelUltimoCorreo(), 'scp_current_url' => '/ap/?stic_auth=1');
        $this->redirigido('sticpa_handle_verify_code');

        // «sola» existe en el CRM pero es de otro correo: el formulario no amplía nada.
        $_REQUEST = array('sticpa_person' => 'sola', 'scp_current_url' => '/ap/?stic_auth=1');
        $url = $this->redirigido('sticpa_handle_choose_person');

        $this->assertStringContainsString('sticpa_quien=1', $url);
        $this->assertArrayNotHasKey('scp_user_id', $_SESSION);
    }

    public function test_sin_haber_verificado_nada_no_se_puede_elegir(): void
    {
        // Llamar al handler «en frío», sin pasar por el código o el enlace.
        $_REQUEST = array('sticpa_person' => 'paula', 'scp_current_url' => '/ap/?stic_auth=1');
        $url = $this->redirigido('sticpa_handle_choose_person');

        $this->assertStringNotContainsString('sticpa_quien', $url);
        $this->assertArrayNotHasKey('scp_user_id', $_SESSION);
    }

    public function test_la_eleccion_caduca(): void
    {
        $this->pedirAcceso(self::MAIL);
        $_REQUEST = array('sticpa_otp_email' => self::MAIL, 'sticpa_otp_code' => $this->codigoDelUltimoCorreo(), 'scp_current_url' => '/ap/?stic_auth=1');
        $this->redirigido('sticpa_handle_verify_code');
        $_SESSION['sticpa_choose']['exp'] = time() - 1;

        $this->assertNull(sticpa_choice_pending());
        $_REQUEST = array('sticpa_person' => 'paula', 'scp_current_url' => '/ap/?stic_auth=1');
        $this->redirigido('sticpa_handle_choose_person');
        $this->assertArrayNotHasKey('scp_user_id', $_SESSION);
    }

    public function test_el_enlace_de_un_correo_compartido_tambien_pregunta(): void
    {
        $this->pedirAcceso(self::MAIL);
        $_REQUEST = array('acceso_magico' => $this->enlaceDelUltimoCorreo());
        $url = $this->redirigido('sticpa_process_passwordless_login');

        $this->assertStringContainsString('sticpa_quien=1', $url);
        $this->assertStringNotContainsString('acceso_magico', $url, 'el token no se queda en la URL');
        $this->assertArrayNotHasKey('scp_user_id', $_SESSION);
        $this->assertCount(3, sticpa_choice_pending()['people']);
    }

    public function test_con_sesion_de_una_de_las_fichas_el_enlace_no_toca_nada(): void
    {
        $this->pedirAcceso(self::MAIL);
        $_SESSION = array('scp_user_id' => 'candela', 'scp_tutor_user_id' => 'paula');
        $antes = $_SESSION;
        $_REQUEST = array('acceso_magico' => $this->enlaceDelUltimoCorreo());
        $this->redirigido('sticpa_process_passwordless_login');

        $this->assertSame($antes, $_SESSION);
    }

    public function test_con_sesion_de_otra_persona_el_enlace_la_cierra_y_pregunta(): void
    {
        $this->pedirAcceso(self::MAIL);
        $_SESSION = array('scp_user_id' => 'sola', 'scp_user_contact_name' => 'Lucía Sola');
        $_REQUEST = array('acceso_magico' => $this->enlaceDelUltimoCorreo());
        $url = $this->redirigido('sticpa_process_passwordless_login');

        $this->assertStringContainsString('sticpa_quien=1', $url);
        $this->assertArrayNotHasKey('scp_user_id', $_SESSION, 'nada de la anterior se hereda');
        $this->assertNotNull(sticpa_choice_pending());
    }

    public function test_los_ids_del_enlace_se_limpian_y_se_acotan(): void
    {
        $this->assertSame(array('a-1', 'b2'), sticpa_contact_ids_split("a-1, b2 ,a-1,';, "));
        $this->assertCount(sticpa_choice_max(), sticpa_contact_ids_split(implode(',', range(1, 30))));
        $this->assertSame(array(), sticpa_contact_ids_split(''));
    }

    public function test_el_quien_eres_pinta_un_boton_por_ficha_y_escapa_los_nombres(): void
    {
        $_SESSION['sticpa_choose'] = array(
            'module' => 'Contacts',
            'people' => array(array('id' => 'a', 'name' => 'Ana <script>x</script>'), array('id' => 'b', 'name' => 'Bea')),
            'exp' => time() + 60,
        );
        $html = sticpa_access_choose_html('/ap/?stic_auth=1');

        $this->assertStringContainsString('¿Quién eres?', $html);
        $this->assertSame(2, substr_count($html, "name='sticpa_person'"));
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('sticpa_choose_person', $html);
    }

    // -----------------------------------------------------------------
    // El DNI de alguien sin correo propio
    // -----------------------------------------------------------------

    public function test_un_hijo_sin_correo_manda_el_acceso_al_correo_de_su_familia_y_a_la_ficha_de_ella(): void
    {
        $url = $this->pedirAccesoPorDni('22222222J');

        $this->assertStringContainsString('sticpa_code=1', $url);
        $this->assertStringNotContainsString('dni_error', $url);
        $this->assertCount(1, $GLOBALS['__stic_mails']);
        $this->assertSame(self::MAIL, $GLOBALS['__stic_mails'][0]['to']);
        // La ficha de ELLA, no la del hijo: el selector de hijos está allí.
        $this->assertSame(array('Contacts', 'paula'), sticpa_validate_magic_link($this->enlaceDelUltimoCorreo()));
        $this->assertSame(array('Contacts', 'paula'), sticpa_otp_verify(self::MAIL, $this->codigoDelUltimoCorreo()));
        // Como la vía del DNI: el correo vive en la sesión y no se pinta entero.
        $this->assertSame(self::MAIL, $_SESSION['sticpa_otp_email']);
        $this->assertSame('dni', $_SESSION['sticpa_otp_via']);
    }

    public function test_si_la_familia_tampoco_tiene_correo_se_dice_sin_mandar_nada(): void
    {
        $url = $this->pedirAccesoPorDni('33333333P');

        $this->assertStringContainsString('dni_error=sincorreo', $url);
        $this->assertSame(array(), $GLOBALS['__stic_mails']);
    }

    public function test_dos_tutores_con_el_mismo_correo_reciben_un_solo_correo_con_las_dos_fichas(): void
    {
        $this->crm->personas['padre'] = array('name' => 'Pere Granell', 'email' => self::MAIL, 'dni' => '', 'tutores' => array());
        $this->crm->personas['nico']['tutores'] = array('paula', 'padre');
        $url = $this->pedirAccesoPorDni('22222222J');

        // Un solo correo posible: no hay nada que elegir, se manda directo.
        $this->assertStringContainsString('sticpa_code=1', $url);
        $this->assertCount(1, $GLOBALS['__stic_mails']);
        // Y quien lo abre elige después con cuál de las dos fichas entra.
        $this->assertSame(array('Contacts', 'paula,padre'), sticpa_otp_verify(self::MAIL, $this->codigoDelUltimoCorreo()));
    }

    public function test_dos_tutores_con_distinto_correo_preguntan_a_cual_y_no_mandan_nada_todavia(): void
    {
        $this->crm->personas['padre'] = array('name' => 'Pere Granell', 'email' => 'padre@ejemplo.org', 'dni' => '', 'tutores' => array());
        $this->crm->personas['nico']['tutores'] = array('paula', 'padre');
        $url = $this->pedirAccesoPorDni('22222222J');

        $this->assertStringContainsString('sticpa_correo=1', $url);
        $this->assertStringNotContainsString('sticpa_code', $url);
        $this->assertSame(array(), $GLOBALS['__stic_mails'], 'hasta que elija, no sale ningún correo');
        $this->assertCount(2, sticpa_mailpick_pending()['options']);
    }

    public function test_la_pantalla_enseña_los_correos_tapados_y_nunca_enteros(): void
    {
        $this->crm->personas['padre'] = array('name' => 'Pere Granell', 'email' => 'padre@ejemplo.org', 'dni' => '', 'tutores' => array());
        $this->crm->personas['nico']['tutores'] = array('paula', 'padre');
        $this->pedirAccesoPorDni('22222222J');
        $html = sticpa_access_mailpick_html('/ap/?stic_auth=1');

        $this->assertStringContainsString('¿A qué correo te lo mando?', $html);
        $this->assertSame(2, substr_count($html, "name='sticpa_mail'"));
        $this->assertStringContainsString('ma•••@ejemplo.org', $html);
        $this->assertStringContainsString('pa•••@ejemplo.org', $html);
        $this->assertStringNotContainsString('madre@ejemplo.org', $html);
        $this->assertStringNotContainsString('padre@ejemplo.org', $html);
        // Quién lo lleva, recortado (nombre y inicial del apellido).
        $this->assertStringContainsString('Paula B.', $html);
        $this->assertStringContainsString('sticpa_pick_mail', $html);
    }

    public function test_elegir_un_correo_manda_solo_a_ese_y_a_la_ficha_de_quien_lo_lleva(): void
    {
        $this->crm->personas['padre'] = array('name' => 'Pere Granell', 'email' => 'padre@ejemplo.org', 'dni' => '', 'tutores' => array());
        $this->crm->personas['nico']['tutores'] = array('paula', 'padre');
        $this->pedirAccesoPorDni('22222222J');

        $_REQUEST = array('sticpa_mail' => '1', 'scp_current_url' => '/ap/?stic_auth=1');
        $url = $this->redirigido('sticpa_handle_pick_mail');

        $this->assertStringContainsString('sticpa_code=1', $url);
        $this->assertSame(array('padre@ejemplo.org'), array_column($GLOBALS['__stic_mails'], 'to'));
        $this->assertSame(array('Contacts', 'padre'), sticpa_otp_verify('padre@ejemplo.org', $this->codigoDelUltimoCorreo()));
        $this->assertSame('padre@ejemplo.org', $_SESSION['sticpa_otp_email']);
        $this->assertSame('dni', $_SESSION['sticpa_otp_via']);
        $this->assertNull(sticpa_mailpick_pending(), 'la elección se gasta: otra vez, con el DNI');
    }

    public function test_elegir_sin_lista_en_la_sesion_o_una_opcion_que_no_existe_no_manda_nada(): void
    {
        // «En frío»: sin haber escrito un DNI.
        $_REQUEST = array('sticpa_mail' => '0', 'scp_current_url' => '/ap/?stic_auth=1');
        $this->redirigido('sticpa_handle_pick_mail');
        $this->assertSame(array(), $GLOBALS['__stic_mails']);

        // Con lista, pero una posición que no está (o que no es un número).
        $this->crm->personas['padre'] = array('name' => 'Pere Granell', 'email' => 'padre@ejemplo.org', 'dni' => '', 'tutores' => array());
        $this->crm->personas['nico']['tutores'] = array('paula', 'padre');
        $this->pedirAccesoPorDni('22222222J');
        foreach (array('7', '-1', 'padre@ejemplo.org', '') as $malo) {
            $_REQUEST = array('sticpa_mail' => $malo, 'scp_current_url' => '/ap/?stic_auth=1');
            $url = $this->redirigido('sticpa_handle_pick_mail');
            $this->assertStringContainsString('sticpa_correo=1', $url);
        }
        $this->assertSame(array(), $GLOBALS['__stic_mails']);
    }

    public function test_la_eleccion_de_correo_caduca(): void
    {
        $this->crm->personas['padre'] = array('name' => 'Pere Granell', 'email' => 'padre@ejemplo.org', 'dni' => '', 'tutores' => array());
        $this->crm->personas['nico']['tutores'] = array('paula', 'padre');
        $this->pedirAccesoPorDni('22222222J');
        $_SESSION['sticpa_mailpick']['exp'] = time() - 1;

        $_REQUEST = array('sticpa_mail' => '0', 'scp_current_url' => '/ap/?stic_auth=1');
        $this->redirigido('sticpa_handle_pick_mail');
        $this->assertSame(array(), $GLOBALS['__stic_mails']);
    }

    public function test_un_tutor_sin_correo_no_es_una_opcion(): void
    {
        $this->crm->personas['padre'] = array('name' => 'Pere Granell', 'email' => '', 'dni' => '', 'tutores' => array());
        $this->crm->personas['nico']['tutores'] = array('padre', 'paula');
        $url = $this->pedirAccesoPorDni('22222222J');

        // Solo queda el de la madre: se manda sin preguntar.
        $this->assertStringContainsString('sticpa_code=1', $url);
        $this->assertSame(array(self::MAIL), array_column($GLOBALS['__stic_mails'], 'to'));
    }

    public function test_quien_tiene_correo_propio_sigue_recibiendolo_en_el_suyo(): void
    {
        $this->pedirAccesoPorDni('11111111H');

        $this->assertSame('lucia@ejemplo.org', $GLOBALS['__stic_mails'][0]['to']);
        $this->assertSame(array('Contacts', 'sola'), sticpa_validate_magic_link($this->enlaceDelUltimoCorreo()));
    }

    public function test_el_aviso_de_sin_correo_ya_habla_de_la_familia(): void
    {
        $this->assertStringContainsString('ni de tu familia', sticpa_dni_error_message('sincorreo'));
    }
}
