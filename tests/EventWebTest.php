<?php

use PHPUnit\Framework\TestCase;

/**
 * LA INFORMACIÓN DE LA WEB DE UN EVENTO, en el área privada.
 *
 * inc/eventos-cuerpo.php (el renderizador compartido con la página pública) e
 * inc/stic-event-web.php (lo que lo lleva a la ficha del evento).
 *
 * El renderizador tiene su batería grande en el repo de formularios
 * (`inicio/pruebas/eventos.test.php`), que es donde más se usa. Aquí se prueba
 * lo que es de aquí —el reparto del cartel y los documentos, que los enlaces a
 * los documentos pasen por NUESTRO endpoint y que la ficha no cuente el texto
 * dos veces— y las reglas de seguridad del renderizador, que se prueban en los
 * dos sitios porque son las que no pueden romperse nunca.
 */
class EventWebTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../inc/stic-formatter.php';
        require_once __DIR__ . '/../inc/stic-formController.php';
        require_once __DIR__ . '/../inc/stic-image-size.php';
        require_once __DIR__ . '/../inc/stic-record-view.php';
        require_once __DIR__ . '/../inc/stic-events.php';
        require_once __DIR__ . '/../inc/eventos-cuerpo.php';
        require_once __DIR__ . '/../inc/stic-event-web.php';
    }

    protected function setUp(): void
    {
        $GLOBALS['__stic_filters'] = array();
        $GLOBALS['__stic_transients'] = array();
    }

    private function nvl(array $fields)
    {
        $o = new stdClass();
        foreach ($fields as $k => $v) {
            $o->$k = (object) array('value' => $v);
        }
        return $o;
    }

    /** Un CRM de mentira que solo sabe de los documentos de un evento. */
    private function crm(array $docs, &$llamadas = 0)
    {
        $self = $this;
        return new class($docs, $llamadas, $self) {
            private $docs;
            private $llamadas;
            private $t;
            public function __construct($docs, &$llamadas, $t)
            {
                $this->docs = $docs;
                $this->llamadas = &$llamadas;
                $this->t = $t;
            }
            public function getRelatedElementsForLoggedUser($p)
            {
                $this->llamadas++;
                $salida = array();
                foreach ($this->docs as $d) {
                    $o = new stdClass();
                    foreach ($d as $k => $v) {
                        $o->$k = (object) array('value' => $v);
                    }
                    $salida[] = (object) array('name_value_list' => $o);
                }
                return $salida;
            }
        };
    }

    // ── El renderizador: lo que no puede romperse ─────────────────────────

    public function test_un_script_escrito_en_el_crm_sale_como_texto()
    {
        // Escrito como TEXTO en el editor: SuiteCRM lo guarda doblemente codificado.
        $h = mcm_cuerpo_html(mcm_cuerpo_bloques(htmlspecialchars('<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>')));
        $this->assertStringNotContainsString('<script', $h);
        $this->assertStringContainsString('&lt;script&gt;', $h);
    }

    public function test_un_enlace_javascript_se_cae_y_se_queda_el_texto()
    {
        $h = mcm_cuerpo_html(mcm_cuerpo_bloques('<p>Pincha <a href="javascript:alert(1)">aquí</a> porfa</p>'));
        $this->assertStringNotContainsString('javascript', $h);
        $this->assertStringContainsString('aquí', $h);
    }

    public function test_el_html_de_un_editor_se_sanea()
    {
        $h = mcm_cuerpo_html(mcm_cuerpo_bloques(
            '<p style="color:red" onclick="x()">Hola <b>mundo</b></p><img src="x" onerror="alert(1)"><script>alert(2)</script>'
        ));
        $this->assertStringContainsString('<p>Hola <strong>mundo</strong></p>', $h);
        $this->assertStringNotContainsString('onclick', $h);
        $this->assertStringNotContainsString('onerror', $h);
        $this->assertStringNotContainsString('alert(2)', $h);
        $this->assertStringNotContainsString('style=', $h);
    }

    public function test_un_salto_de_linea_es_un_salto_de_linea()
    {
        $h = mcm_cuerpo_html(mcm_cuerpo_bloques('<p>60 €<br>Incluye el alojamiento</p>'));
        $this->assertStringContainsString("60 €<br>\nIncluye", $h);
    }

    public function test_los_titulos_del_cuerpo_van_por_debajo_de_los_de_la_ficha()
    {
        $h = mcm_cuerpo_html(mcm_cuerpo_bloques('<h1>Sección</h1><h3>Sub</h3>'), array('titulo_base' => 5));
        $this->assertStringContainsString('<h5>Sección</h5>', $h);
        $this->assertStringContainsString('<h6>Sub</h6>', $h);
    }

    public function test_la_cita_del_editor_es_el_aviso_y_un_enlace_solo_es_un_boton()
    {
        $h = mcm_cuerpo_html(mcm_cuerpo_bloques(htmlspecialchars(
            '<blockquote><p>Plazo</p></blockquote><p><a href="https://x.org/a.pdf">Descargar</a></p>'
        )));
        $this->assertStringContainsString('class="evento-aviso"', $h);
        $this->assertStringContainsString('class="evento-boton"', $h);
    }

    public function test_el_nombre_con_la_convencion_del_crm()
    {
        $t = mcm_cuerpo_titulo('COM | Convivencia Inicial 2026 · Buñol · CS');
        $this->assertSame('COM', $t['etiqueta']);
        $this->assertSame('Convivencia Inicial 2026 · Buñol', $t['titulo']);
        $this->assertSame('Congreso · MCM', mcm_cuerpo_titulo('Congreso · MCM')['titulo']);
    }

    // ── La ficha ──────────────────────────────────────────────────────────

    public function test_el_cartel_del_cuerpo_sube_y_no_sale_dos_veces()
    {
        $nvl = $this->nvl(array(
            'web_cartel_c' => 'http://',   // lo que pone SuiteCRM en un URL vacío
            mcm_cuerpo_campo() => '<p><img src="https://i.imgur.com/a.png"></p><h1>De qué va</h1><p>Algo</p>',
        ));
        $v = sticpa_event_web_view($this->crm(array()), 'e1', $nvl);
        $this->assertSame('https://i.imgur.com/a.png', $v['cartel']);
        $this->assertStringNotContainsString('<img', $v['cuerpo_html']);
        $this->assertStringContainsString('<h5>De qué va</h5>', $v['cuerpo_html']);
    }

    public function test_los_documentos_se_reparten_y_van_por_nuestro_endpoint()
    {
        $docs = array(
            array('id' => '0000aaaa-1111', 'document_name' => 'Autorización', 'filename' => 'aut.pdf'),
            array('id' => '0000bbbb-1111', 'document_name' => 'Cartel', 'filename' => 'cartel.jpg'),
            array('id' => '0000cccc-1111', 'document_name' => 'Foto', 'filename' => 'foto.png'),
            array('id' => '0000dddd-1111', 'document_name' => 'Peligro', 'filename' => 'x.svg'),
        );
        $v = sticpa_event_web_view($this->crm($docs), '0000eeee-1111', $this->nvl(array(mcm_cuerpo_campo() => '<p>Texto</p>')));

        $this->assertStringContainsString('action=sticpa_evento_archivo', $v['cartel'], 'la primera imagen subida es el cartel');
        $this->assertStringContainsString('d=0000bbbb-1111', $v['cartel']);
        $this->assertCount(1, $v['galeria'], 'el resto de imágenes, a la galería');
        $this->assertCount(1, $v['adjuntos'], 'el PDF, a descargar; el SVG no se anuncia');
        $this->assertSame('Autorización', $v['adjuntos'][0]['titulo']);
        $this->assertStringContainsString('e=0000eeee-1111', $v['adjuntos'][0]['url']);
    }

    public function test_un_archivo_php_del_cuerpo_de_este_evento_pasa_a_nuestro_endpoint()
    {
        $docs = array(array('id' => '0000aaaa-2222', 'document_name' => 'Info', 'filename' => 'info.pdf'));
        $v = sticpa_event_web_view($this->crm($docs), '0000eeee-2222', $this->nvl(array(
            mcm_cuerpo_campo() => '<p><a href="/archivo.php?d=0000aaaa-2222">Info</a></p><p><a href="/archivo.php?d=0000ffff-9999">Otro</a></p>',
        )));
        $this->assertStringContainsString('action=sticpa_evento_archivo', $v['cuerpo_html']);
        // El de otro evento NO se reescribe: nuestro endpoint no lo serviría.
        $this->assertStringContainsString('/archivo.php?d=0000ffff-9999', $v['cuerpo_html']);
    }

    public function test_los_documentos_se_piden_una_vez_cada_diez_minutos()
    {
        $n = 0;
        $crm = $this->crm(array(array('id' => '0000aaaa-3333', 'document_name' => 'A', 'filename' => 'a.pdf')), $n);
        sticpa_event_documents($crm, 'ev-cache');
        sticpa_event_documents($crm, 'ev-cache');
        $this->assertSame(1, $n);
    }

    public function test_la_pagina_publica_solo_si_esta_publicado()
    {
        $v = sticpa_event_web_view($this->crm(array()), 'e1', $this->nvl(array(mcm_cuerpo_campo() => '<p>x</p>', 'web_publicar_c' => '0')));
        $this->assertSame('', $v['pagina']);
        $v = sticpa_event_web_view($this->crm(array()), 'e1', $this->nvl(array(
            mcm_cuerpo_campo() => '<p>x</p>', 'web_publicar_c' => '1', 'web_slug_c' => 'convivencia26')));
        $this->assertStringEndsWith('?e=convivencia26', $v['pagina']);
    }

    public function test_con_la_web_la_ficha_no_repite_la_descripcion()
    {
        $nvl = $this->nvl(array(
            'id' => 'e1', 'name' => 'Convivencia', 'start_date' => date('Y-m-d', strtotime('+10 days')),
            'status' => 'registration', 'description' => 'Nota interna del equipo',
            mcm_cuerpo_campo() => '<h1>De qué va</h1><p>Un fin de semana.</p>', 'web_lema_c' => 'Sin Rodeos',
        ));
        $html = sticpa_event_detail_html(sticpa_event_view_model($nvl), '', true, '',
            sticpa_event_web_view($this->crm(array()), 'e1', $nvl));
        $this->assertStringContainsString('Un fin de semana.', $html);
        $this->assertStringContainsString('Sin Rodeos', $html);
        $this->assertStringNotContainsString('Nota interna del equipo', $html);
    }

    public function test_sin_la_web_la_ficha_sigue_como_siempre()
    {
        $nvl = $this->nvl(array(
            'id' => 'e1', 'name' => 'Convivencia', 'start_date' => date('Y-m-d', strtotime('+10 days')),
            'status' => 'registration', 'description' => 'La descripción de siempre',
        ));
        $html = sticpa_event_detail_html(sticpa_event_view_model($nvl), '', true, '',
            sticpa_event_web_view($this->crm(array()), 'e1', $nvl));
        $this->assertStringContainsString('La descripción de siempre', $html);
        $this->assertStringContainsString('Sobre esta actividad', $html);
        $this->assertStringNotContainsString('stic-rec-cover', $html);
    }

    public function test_el_listado_no_pide_el_cuerpo_de_la_web_y_la_ficha_si()
    {
        // Un CRM en el que los campos de la web EXISTEN.
        $crm = new class {
            public function getFieldDefinition($module, $fields)
            {
                $def = array();
                foreach ($fields as $f) {
                    $def[$f] = array('name' => $f);
                }
                return (object) array('module_fields' => $def);
            }
        };
        $this->assertNotContains(mcm_cuerpo_campo(), sticpa_event_fields_to_request($crm),
            'el listado no se trae el cuerpo largo de cada evento');
        $this->assertContains(mcm_cuerpo_campo(), sticpa_event_fields_to_request($crm, true),
            'la ficha, sí');
    }

    /**
     * EV-1 (25/09/2026): la definición cacheada 6 h NO sabe de un campo creado
     * después en Studio. Si a la ficha le falta el cuerpo, se pregunta otra vez
     * — una vez, no en cada visita.
     */
    public function test_si_la_definicion_cacheada_no_tiene_el_cuerpo_la_ficha_vuelve_a_preguntar_una_vez()
    {
        $crm = new class {
            public $llamadas = 0;
            public $conCuerpo = false;
            public function getFieldDefinition($module, $fields)
            {
                $this->llamadas++;
                $def = array();
                foreach ($fields as $f) {
                    if ($f === mcm_cuerpo_campo() && !$this->conCuerpo) {
                        continue;
                    }
                    $def[$f] = array('name' => $f);
                }
                return (object) array('module_fields' => $def);
            }
        };

        // Se cachea sin el cuerpo (el campo aún no estaba creado).
        $this->assertNotContains(mcm_cuerpo_campo(), sticpa_event_fields_to_request($crm));
        $this->assertSame(1, $crm->llamadas);

        // Se crea en Studio. El listado no lo necesita y no pregunta de más…
        $crm->conCuerpo = true;
        sticpa_event_fields_to_request($crm);
        $this->assertSame(1, $crm->llamadas, 'el listado no paga la comprobación');

        // …pero la ficha sí: lo ve sin esperar a que caduque la copia.
        $this->assertContains(mcm_cuerpo_campo(), sticpa_event_fields_to_request($crm, true));
        $this->assertSame(2, $crm->llamadas);

        // Y ya está en la copia: la siguiente ficha no vuelve a preguntar.
        sticpa_event_fields_to_request($crm, true);
        $this->assertSame(2, $crm->llamadas);
    }

    public function test_si_el_cuerpo_no_existe_de_verdad_solo_se_pregunta_una_vez_cada_15_minutos()
    {
        $crm = new class {
            public $llamadas = 0;
            public function getFieldDefinition($module, $fields)
            {
                $this->llamadas++;
                $def = array();
                foreach ($fields as $f) {
                    if ($f !== mcm_cuerpo_campo()) {
                        $def[$f] = array('name' => $f);
                    }
                }
                return (object) array('module_fields' => $def);
            }
        };
        sticpa_event_fields_to_request($crm, true);
        sticpa_event_fields_to_request($crm, true);
        sticpa_event_fields_to_request($crm, true);
        $this->assertSame(2, $crm->llamadas, 'la caché normal + UNA comprobación, no una por visita');
    }

    public function test_con_cartel_la_ficha_parte_en_dos_columnas_y_sin_cartel_no()
    {
        $nvl = $this->nvl(array(
            'id' => 'e1', 'name' => 'Convivencia', 'start_date' => date('Y-m-d', strtotime('+10 days')),
            'status' => 'registration',
            'web_cartel_c' => 'https://example.org/cartel.png',
            mcm_cuerpo_campo() => '&lt;p&gt;Hola&lt;/p&gt;',
        ));
        $html = sticpa_event_detail_html(sticpa_event_view_model($nvl), '', true, '',
            sticpa_event_web_view($this->crm(array()), 'e1', $nvl));
        $this->assertStringContainsString("<div class='stic-rec-split'><figure class='stic-rec-cover'>", $html);
        // El texto va en la columna de al lado, no debajo del cartel.
        $this->assertMatchesRegularExpression("#<div class='stic-rec-split-main'>.*Hola.*Inscribirme#s", $html);
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'), 'los <div> cierran');

        $sin = sticpa_event_detail_html(sticpa_event_view_model($this->nvl(array(
            'id' => 'e2', 'name' => 'Sin cartel', 'start_date' => date('Y-m-d', strtotime('+10 days')),
        ))), '', true, '', null);
        $this->assertStringNotContainsString('stic-rec-split', $sin);
    }

    public function test_el_horario_no_deja_la_h_suelta_en_otra_linea()
    {
        $nb = "\u{00A0}";
        $this->assertSame("De{$nb}16:00 a{$nb}18:00{$nb}h", sticpa_record_no_orphan('De 16:00 a 18:00 h'));
        // Sin nada que pegar, el texto no cambia.
        $this->assertSame('Residencia Bouco, Castellón', sticpa_record_no_orphan('Residencia Bouco, Castellón'));
        $this->assertSame('', sticpa_record_no_orphan(''));

        $html = sticpa_record_detail_html(array(
            'title' => 'X',
            'facts' => array(array('icon' => 'clock', 'label' => 'Horario', 'text' => 'De 16:00 a 18:00 h')),
        ));
        $this->assertStringContainsString("18:00{$nb}h</span>", $html);
    }

    public function test_con_las_medidas_sabidas_el_hueco_sale_puesto()
    {
        $url = 'https://example.org/apaisado.png';
        $ficha = function () use ($url) { return sticpa_record_detail_html(array('title' => 'X', 'cover' => array('src' => $url))); };
        $this->assertStringContainsString("<div class='stic-rec-split'><figure class='stic-rec-cover'><img src=", $ficha());

        $this->assertTrue(sticpa_image_size_save($url, 1600, 500));
        $this->assertStringContainsString("<div class='stic-rec-split stic-rec-split--banner'><figure class='stic-rec-cover'><img width='1600' height='500' style='--img-w:1600;--img-h:500' src=", $ficha());
        sticpa_image_size_save($url, 1000, 1414);
        $this->assertStringContainsString("stic-rec-split--poster'", $ficha());
        $this->assertFalse(sticpa_image_size_save($url, 0, 500));

        // Las fotos del cuerpo, tal como las pinta el renderizador compartido.
        $foto = 'https://example.org/foto.jpg?a=1&b=2';
        sticpa_image_size_save($foto, 1200, 800);
        $cuerpo = mcm_cuerpo_html(array(array('tipo' => 'imagen', 'src' => $foto)), array());
        $this->assertStringContainsString("<img width='1200' height='800'", sticpa_image_size_in_html($cuerpo));
    }

    public function test_las_medidas_salen_de_los_bytes()
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $this->assertSame(array(1, 1), sticpa_image_size_from_bytes($png));
        $this->assertNull(sticpa_image_size_from_bytes('esto no es una imagen'));
    }

    public function test_el_cartel_lo_clasifica_stic_ui_y_el_css_tiene_los_dos_estados()
    {
        $js = file_get_contents(__DIR__ . '/../js/stic-ui.js');
        $this->assertStringContainsString('stic-rec-split--banner', $js);
        $this->assertStringContainsString('naturalWidth / img.naturalHeight', $js);
        $css = file_get_contents(__DIR__ . '/../css/custom-style.css');
        $this->assertStringContainsString('.stic-rec-split.stic-rec-split--banner { display: block; }', $css);
        $this->assertStringContainsString('.stic-rec-split--banner > .stic-rec-cover img', $css);
        // El cartel carga ya (no «lazy»): hay que medirlo para colocarlo.
        $html = sticpa_record_detail_html(array('title' => 'X', 'cover' => array('src' => 'https://example.org/c.png')));
        $this->assertStringNotContainsString("loading='lazy'", $html);
    }

    public function test_la_informacion_y_la_respuesta_son_tarjetas_y_el_ancho_se_reparte_con_encabezado()
    {
        $css = file_get_contents(__DIR__ . '/../css/custom-style.css');
        $this->assertStringContainsString('.stic-rec-detail .stic-evweb {', $css);
        $this->assertStringContainsString('.stic-rec-detail .stic-sino-seccion {', $css);
        // Con encabezado y pantalla ancha: la información en la columna grande y los datos, la respuesta y el botón al lado.
        $this->assertStringContainsString('grid-template-rows: repeat(6, auto) 1fr;', $css);
        $this->assertStringContainsString('grid-row: 1 / -1;', $css);
    }
}
