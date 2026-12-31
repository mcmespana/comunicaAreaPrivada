<?php

use PHPUnit\Framework\TestCase;

/**
 * Doble de SugarRestApiCall: devuelve respuestas con la MISMA forma que la API
 * v4.1 de SuiteCRM (`name_value_list`, `link_list → records → link_value`), que
 * es donde está toda la gracia: esa forma anidada es la que rompe el código si
 * se recorre a la ligera.
 *
 * Cuenta las llamadas, así que también sirve para comprobar que la pantalla de
 * marcado no se va a una consulta por participante.
 */
class FakeSCP
{
    public $calls = array();
    public $writes = array();
    public $relationships = array();
    /** Cuando es distinto de null, el usuario coordina con este alcance. */
    public $coordEtapa = null;
    /** Campos que se pisan en la ficha que devuelve el CRM, para probar los
     *  casos que el registro de ejemplo no cubre (un requisito sin cumplir,
     *  una ficha sin datos de salud). */
    public $fichaOverrides = array();
    /** Cuando es true, las relaciones de PARTICIPANTE llevan `end_date` en el
     *  pasado y las de monitor no: es el estado real de la instancia a partir
     *  del 1 de septiembre, cuando el curso se cierra y los chavales
     *  desaparecen de todas las listas mientras los monitores siguen. Hasta
     *  el 04/09/2026 ningún test cubría ese día, y es el que hace que la
     *  pantalla parezca rota. */
    public $cursoCerrado = false;
    /** Cuando es true, el usuario acompaña. */
    public $isAcomp = false;
    /** El evento de reuniones con el código de la delegación en el nombre,
     *  como el de Castellón: «… programación CS 2026-2027» (16/10/2026). */
    public $reunionesConCodigo = false;
    /** Cuando es true, los eventos de los sábados no tienen ninguna sesión
     *  (el principio de curso), salvo las que se creen. */
    public $sinSesiones = false;
    /** Curso escolar de la relación de Sol Mesado (sin grupo). */
    public $cursoSuelto = '';
    /** Seguimientos que devuelve el CRM (claves ya del CRM: mcm_*). */
    public $seguimientos = array();
    /** Campos de más de la ficha de cada persona (id de contacto => campos):
     *  los permisos y la salud de las marcas de la lista (plan 043, fila 9).
     *  Solo llegan si se PIDEN, como en el CRM: un doble que los devolviera
     *  siempre daría por buena una consulta que se olvidó de pedirlos. */
    public $personaExtra = array();

    /**
     * ESTE DOBLE GUARDA. Lo que se escribe con set_entry se ve al volver a
     * leer, como en el CRM de verdad.
     *
     * Antes no: una escritura se apuntaba en `$writes` y las lecturas seguían
     * devolviendo lo de siempre. Con eso no se puede probar lo único que
     * importaba —«¿está de verdad guardado?»— y es la misma trampa que dejó 175
     * tests en verde con la producción rota (parte de estado §3.2).
     */
    public $attStatus = array();       // id de asistencia => status escrito
    public $attSession = array();      // id de asistencia => sesión enlazada
    public $attReg = array();          // id de asistencia => inscripción enlazada
    public $listas = array();          // id de lista => campos escritos
    public $avisos = array();          // id de aviso => campos escritos
    public $avisosCiegos = false;      // el CRM acepta el aviso y no lo devuelve
    /** m1 lleva ADEMÁS un grupo de MIC: el caso del monitor de dos etapas. */
    public $monitorDeDosEtapas = false;

    /** Inscripciones creadas por el plugin: id => array('contact', 'event').
     *  Se ven al releer las inscripciones del evento, como en el CRM. */
    public $regsCreadas = array();
    /** Motivo escrito en cada asistencia (id => description). */
    public $attDesc = array();
    /** Cuando es true, m1 NO está inscrito al evento de los sábados: es el
     *  caso normal de un monitor, y el camino de crear inscripción y asistencia
     *  que rompía la relectura del guardado (26/09/2026). */
    public $monitorSinInscripcion = false;

    /** Cuando es true, el evento de reuniones no tiene inscripciones: es como
     *  empieza cada curso, antes de pasar la primera lista. */
    public $reunionSinInscripciones = false;

    /** Cuando es true, el evento de reuniones no tiene ninguna sesión: todavía
     *  no se ha creado ninguna reunión este curso. */
    public $reunionSinSesiones = false;

    /** Módulos en los que set_entry falla, como cuando el CRM lo rechaza. */
    public $failWrites = array();
    /** Cuando es true, set_relationship falla. */
    public $failRelationships = false;

    /** Cuando es true, esta instancia NO ata los campos planos al guardar: la
     *  asistencia o la inscripción nueva se queda sin sesión, inscripción o
     *  evento hasta que un `set_relationship` lo ate. Es el caso para el que
     *  existe el refuerzo, y el que su comprobación tiene que ver. */
    public $planosNoAtan = false;

    /** Cuando es true, hay una participante colgada de un grupo COMODÍN
     *  («⚠️ Grupo COM-LC - POR DEFINIR!»), que no es de la delegación: como
     *  llegaban Mencía Saiz y Ana Pardo el 26/09/2026. */
    public $conComodin = false;
    /** Un adulto de COM-LC (`grupo`) colgado de un grupo de laicos que no pasa lista. */
    public $conLaicoFuera = false;
    /** Monitores que no van por grupos de Pasar Lista (25/10/2026): m20 y m21
     *  de «Monitores Apoyo», m22 de «Najar» (no pasa lista) y m23 de Apoyo que
     *  además lleva el grupo real g3 (MIC). Con fecha de nacimiento, salvo m21. */
    public $conApoyo = false;
    /** MIC y COM con SU PROPIO evento y sus propias sesiones (como en Castellón
     *  y Burriana: mismo sábado, sesiones distintas). Por defecto un solo evento
     *  para las dos etapas. La lista del MIC (g3) cuelga de la sesión `mi1`. */
    public $eventosSeparados = false;
    /** De qué eventos se han pedido las inscripciones (la lista por etapa, 06/12/2026). */
    public $inscripcionesPedidas = array();

    /** Cuando es true, la delegación tiene además EVENTOS de salida (pasar
     *  lista en el autobús, inc/stic-pasar-lista-eventos.php): una convivencia
     *  que empieza HOY (15/11/2025) con dos días, una salida pasada, un
     *  campamento futuro SIN sesiones y uno del curso anterior. Apagado por
     *  defecto para no mover ninguna otra prueba. */
    public $conEventos = false;
    /** c1 apuntada a eventos del curso (la ficha los enseña, 17/10/2026). */
    public $evPersona = false;
    /** Con `$conEventos`: una persona de OTRA delegación (Burriana) inscrita en
     *  la convivencia, con su relación de participante en su delegación. */
    public $conBurriana = false;

    /** Grupos de actividad (GAC_*) en la convivencia `ev-bus`: dos patrullas
     *  («Patrulla 1» y «Patrulla 10», para el orden natural), una habitación
     *  de dos plazas con tres dentro, una patrulla anulada y una de otra
     *  delegación. `$gacAusente`: el CRM dice que el módulo no existe. */
    public $conGac = false;
    public $gacAusente = false;

    /** `set_entries`: 'ok' (la forma real, `{ids: [...]}`), 'no_soportado' (el
     *  CRM contesta un error sin ids y no escribe nada), 'sin_respuesta' (escribe
     *  pero la respuesta se pierde, como un timeout) o 'ids_incompletos'. */
    public $setEntries = 'ok';
    /** Lo que el transporte deja ahí para que arriba se pueda decir por qué. */
    public $lastError = '';

    /** Envuelve un array plano en la forma que devuelve la API. */
    private function nvl($fields, $links = array())
    {
        $row = new stdClass();
        $row->name_value_list = new stdClass();
        foreach ($fields as $k => $v) {
            $row->name_value_list->$k = (object) array('name' => $k, 'value' => $v);
        }
        if (!empty($links)) {
            $link = new stdClass();
            $link->records = array();
            foreach ($links as $linked) {
                $lv = new stdClass();
                foreach ($linked as $k => $v) {
                    $lv->$k = (object) array('name' => $k, 'value' => $v);
                }
                $link->records[] = (object) array('link_value' => $lv);
            }
            // OJO: los enlaces NO se cuelgan del registro. La API v4.1 los
            // devuelve en `relationship_list`, HERMANO de `entry_list`, y este
            // doble antes mentia colgandolos aqui: por eso los tests pasaban
            // en verde mientras la pantalla salia vacia en produccion. Se
            // guardan aparte y apiShape() los coloca donde el CRM los pone.
            $row->__links = array($link);
        }
        return $row;
    }

    /**
     * La forma REAL de `get_entry_list` con `link_name_to_fields_array`, pasada
     * por el aplanado del plugin. Cada fila del array de entrada lleva
     * 'fields' y, opcionalmente, un array por cada enlace ('grupo', 'persona').
     */
    private function entryListShape($rows, $relationshipFields)
    {
        // Las filas condicionales llegan como null: se caen aqui y no en cada
        // sitio que arma la lista.
        $rows = array_values(array_filter($rows));
        $entries = array();
        $relationshipList = array();

        foreach ($rows as $row) {
            $entries[] = $this->nvl($row['fields']);

            $linkList = array();
            // Cualquier clave de enlace, no solo grupo/persona: el cargador de
            // listas pide 'sesion' y 'grupo', y el de inscripciones 'evento'.
            $claves = is_array($relationshipFields) ? array_keys($relationshipFields) : array();
            foreach ($claves as $which) {
                if (empty($row[$which]) || !is_array($relationshipFields) || !isset($relationshipFields[$which])) {
                    continue;
                }
                $spec = $relationshipFields[$which];
                $lv = new stdClass();
                foreach ($row[$which] as $k => $v) {
                    $lv->$k = (object) array('name' => $k, 'value' => $v);
                }
                $link = new stdClass();
                $link->name = is_array($spec) ? $spec['relationshipName'] : (string) $spec;
                $link->records = array((object) array('link_value' => $lv));
                $linkList[] = $link;
            }
            $relationshipList[] = (object) array('link_list' => $linkList);
        }

        return SugarRestApiCall::flattenRelationshipFields($entries, $relationshipList, $relationshipFields);
    }

    /** Los grupos de actividad, con la forma real: los miembros traen el grupo
     *  y la persona unas veces por el campo plano y otras solo por el enlace. */
    private function datosGac($module, $query, $rel)
    {
        if ($this->gacAusente) {
            $this->lastError = 'Module Does Not Exist — #20';
            return array();
        }
        if (!$this->conGac || strpos((string) $query, "evento_id = 'ev-bus'") === false) {
            return array();
        }
        if ($module === 'GAC_grupos') {
            $g = function ($id, $name, $tipo, $extra = array()) {
                return $this->nvl(array_merge(array(
                    'id' => $id, 'name' => $name, 'tipo' => $tipo, 'agrupacion' => '',
                    'con_monitor' => '1', 'plazas' => '', 'activo' => '1',
                    'evento_id' => 'ev-bus', 'assigned_user_id' => 'deleg-castellon',
                ), $extra));
            };
            return array(
                $g('gp10', 'Patrulla 10', 'patrulla'),
                $g('gp1', 'Patrulla 1', 'patrulla'),
                $g('gh1', 'Habitación chicas', 'habitacion', array('plazas' => '2')),
                $g('gpx', 'Patrulla anulada', 'patrulla', array('activo' => '0')),
                $g('gpb', 'Patrulla de Burriana', 'patrulla', array('assigned_user_id' => 'deleg-burriana')),
            );
        }
        $m = function ($id, $name, $papel, $tipo, $grupo, $persona, $plano = true) {
            $f = array(
                'id' => $id, 'name' => $name, 'papel' => $papel, 'tipo' => $tipo, 'agrupacion' => '',
                'evento_id' => 'ev-bus', 'assigned_user_id' => 'deleg-castellon',
            );
            // Como el CRM real: el grupo es uno a muchos (con campo plano);
            // persona e inscripción, muchos a muchos: SOLO por el enlace.
            if ($plano) {
                $f['gac_grupos_gac_miembrosgac_grupos_ida'] = $grupo;
            }
            return array('fields' => $f, 'gac_grupo' => array('id' => $grupo), 'gac_persona' => array('id' => $persona));
        };
        return $this->entryListShape(array(
            $m('mb1', 'Solete Valverde', 'participante', 'patrulla', 'gp1', 'c1'),
            // Solo por el enlace: el campo plano llega vacío.
            $m('mb2', 'Jaume Pascual', 'participante', 'patrulla', 'gp1', 'c2', false),
            // Monitor NO inscrito en la convivencia.
            $m('mb3', 'David Soler', 'monitor', 'patrulla', 'gp1', 'm1'),
            $m('mb4', 'Marta Adulta', 'participante', 'patrulla', 'gp10', 'c3'),
            // Canceló después de que la colocaran.
            $m('mb5', 'Se Fue', 'participante', 'patrulla', 'gp10', 'c9'),
            $m('mb6', 'Solete Valverde', 'participante', 'habitacion', 'gh1', 'c1'),
            $m('mb7', 'Lucía Gil', 'participante', 'habitacion', 'gh1', 'c5'),
            $m('mb8', 'Marta Adulta', 'participante', 'habitacion', 'gh1', 'c3'),
        ), $rel);
    }

    /**
     * Añade a la persona de cada fila los campos de `$personaExtra`, pero
     * SOLO los que la consulta pide en el enlace 'persona': el CRM devuelve lo
     * que se le pide y nada más (trampa §3.2 del parte de estado).
     */
    private function conPersonaExtra($rows, $rel)
    {
        $pedidos = (is_array($rel) && isset($rel['persona']['fields'])) ? (array) $rel['persona']['fields'] : array();
        foreach ($rows as $i => $row) {
            if (!is_array($row) || empty($row['persona']['id']) || !isset($this->personaExtra[$row['persona']['id']])) {
                continue;
            }
            foreach ($this->personaExtra[$row['persona']['id']] as $k => $v) {
                if (in_array($k, $pedidos, true)) {
                    $rows[$i]['persona'][$k] = $v;
                }
            }
        }
        return $rows;
    }

    /**
     * Devuelve las filas con la forma REAL de `get_relationships` de la v4.1:
     * `entry_list` pelado y los enlaces aparte en `relationship_list`, y las
     * junta con el MISMO ensamblado que usa el plugin de verdad. Asi, si
     * alguien vuelve a tirar `relationship_list` a la basura, estos tests
     * se ponen rojos en vez de seguir mintiendo.
     */
    private function apiShape($rows)
    {
        $entries = array();
        $relationshipList = array();
        foreach ($rows as $row) {
            $links = isset($row->__links) ? $row->__links : null;
            unset($row->__links);
            $entries[] = $row;
            $relationshipList[] = ($links === null)
                ? new stdClass()
                : (object) array('link_list' => $links);
        }
        return SugarRestApiCall::attachLinkList($entries, $relationshipList);
    }

    public function getRecordDetail($id, $module, $fields = null)
    {
        // POR `servir()`, como todo lo demás. Contando la llamada a mano se
        // saltaba la recolecta: la ficha se pedía una vez al recolectar y otra
        // de verdad, o sea que el doble contaba DOS llamadas donde producción
        // hace una... y, peor, un `prime()` que no metiera la ficha en la tanda
        // habría pasado por bueno.
        $self = $this;
        return $this->servir(
            'gd|' . md5(serialize(array($id, $module, $fields))),
            'getRecordDetail:' . $module,
            function () use ($self, $id, $module, $fields) {
                return $self->detalleDeRegistro($id, $module, $fields);
            }
        );
    }

    public function detalleDeRegistro($id, $module, $fields = null)
    {
        $data = array('id' => $id, 'assigned_user_id' => 'deleg-castellon');
        if (is_array($fields) && in_array('ajmcm_mat_c', $fields, true)) {
            // Los valores tal como están en la instancia de verdad.
            $data = array_merge($data, array(
                'first_name' => 'David', 'last_name' => 'Soler', 'name' => 'David Soler',
                'stic_age_c' => '30', 'phone_mobile' => '600 000 093',
                'email1' => 'david@movimientoconsolacion.com',
                'ajmcm_monitor_desde_c' => '2012-01-01', 'ajmcm_monitor_de_c' => 'com',
                'ajmcm_aut_del_sex_c' => '1', 'ajmcm_cert_del_sex_c' => '1',
                'ajmcm_premonitores1_c' => 'finalizado', 'ajmcm_premonitores2_c' => 'finalizado',
                'ajmcm_premonitores_year_c' => '2012',
                'ajmcm_mat_c' => 'titulado', 'ajmcm_mat_year_c' => '2013', 'ajmcm_mat_file_c' => '1',
                'ajmcm_dat_c' => 'titulado', 'ajmcm_dat_year_c' => '2021 - EADB', 'ajmcm_dat_file_c' => '0',
                'ajmcm_fa_c' => 'no', 'ajmcm_alimentos_c' => '1',
                'ajmcm_congreso_monis_c' => '^2019_godelleta^,^2022_burriana^',
                'phone_other' => '964 200 300',
                // «En regla»: casi todo bien y UNA cosa que falta, que es el
                // caso que la pantalla tiene que saber contar. Y un permiso
                // sin dar, que NO es lo mismo que una obligación incumplida.
                'ajmcm_form_intera_proteccion_c' => '1',
                'stic_conduct_code_c' => '0',
                'stic_confidentiality_agreement_c' => '1',
                'ajmcm_vol_acuerdo_c' => '1', 'ajmcm_compromiso_c' => '1',
                'ajmcm_acepta_lopd_c' => '1', 'ajmcm_cesionimagenes_interne_c' => '0',
                // Trayectoria y datos personales.
                'ajmcm_nivel_com_c' => 'opcion_responsable', 'ajmcm_etapa_c' => 'LC',
                'ajmcm_mcm_desde_c' => '2005-09-01',
                'stic_gender_c' => 'male',
                'stic_identification_type_c' => 'nif',
                'stic_identification_number_c' => '12345678Z',
                'primary_address_city' => 'Castelló de la Plana',
            ));
        } elseif (is_array($fields) && in_array('ajmcm_panuelo_c', $fields, true)) {
            $data = array_merge($data, array(
                'first_name' => 'Solete', 'last_name' => 'Valverde', 'name' => 'Solete Valverde',
                'birthdate' => '2012-04-18', 'stic_age_c' => '13',
                'phone_mobile' => '600 111 222', 'phone_other' => '964 200 300',
                'ajmcm_etapa_c' => 'COM', 'ajmcm_panuelo_c' => 'verde', 'ajmcm_tallas_c' => 'S',
                'ajmcm_soloacasa_c' => '1', 'ajmcm_menorwhatsapp_c' => '0',
                'ajmcm_cesionimagenes_interne_c' => '1',
                'ajmcm_descripcion_allergies__c' => 'Frutos secos (anafilaxia)',
                'ajmcm_descripcion_intoler_c' => '',
            ));
            /* JAUME NO TIENE NADA DE SALUD, y hace falta que sea así.
             *
             * Este doble devolvía la MISMA ficha para cualquier id, así que la
             * mitad de las fichas del CRM —las que no tienen alergias ni
             * tratamientos— no existían en los tests. Con una sola ficha no se
             * puede probar que una tarjeta vacía NO se pinta, que es justo lo
             * que evita que todas las fichas lleven una franja roja y que el
             * rojo deje de significar nada. */
            if ((string) $id === 'c2') {
                $data = array_merge($data, array(
                    'first_name' => 'Jaume', 'last_name' => 'Pascual', 'name' => 'Jaume Pascual',
                    'ajmcm_descripcion_allergies__c' => '',
                    'ajmcm_descripcion_intoler_c' => '',
                    'ajmcm_descripcion_tratam_c' => '',
                    'ajmcm_descripcion_enfermed_c' => '',
                    'ajmcm_descripcion_otros_c' => '',
                ));
            }
        }
        if (!empty($this->fichaOverrides)) {
            $data = array_merge($data, $this->fichaOverrides);
        }
        $out = new stdClass();
        $out->entry_list = array($this->nvl($data));
        return $out;
    }

    /** Simula una instancia que NO devuelve los enlaces anidados. */
    public $sinEnlaces = false;

    /* ---- Recolecta y tanda paralela: el MISMO contrato que el transporte ----
     *
     * El doble tiene que modelar esto o los tests mienten: sin ello, la pasada
     * de recolecta ejecutaría las consultas de verdad y cada pantalla contaría
     * el doble de llamadas. Y al contrario: si el doble se limitara a devolver
     * los datos ignorando la recolecta, un `prime()` roto pasaría por bueno.
     *
     * Modelo, igual que en producción: recolectar NO llama a nadie; la tanda
     * ES la llamada (cuenta N); y después cada cargador encuentra su respuesta
     * ya traída y no cuenta ninguna.
     */
    /**
     * Qué grupos llevan marcada la casilla de «entra en Pasar Lista».
     * null = el campo no está relleno en ninguno, que es como está el CRM el
     * día que se crea: ahí el filtro NO debe esconder nada.
     */
    public $gruposActivos = null;

    /** Cuántas peticiones ha llevado cada tanda paralela. */
    public $batches = array();
    /** Y cuáles: lo que va aquí no es una espera más. */
    public $enTandas = array();
    /** Las escrituras que han salido SOLAS, fuera de una tanda: cada una es
     *  una espera entera. Es lo que hay que mirar para saber si un guardado
     *  va en tandas o en fila. */
    public $escriturasSueltas = array();
    private $enTanda = false;

    private $recolectando = false;
    private $recolectado = array();
    private $traido = array();

    public function collectRequests(callable $fn)
    {
        $this->recolectando = true;
        $this->recolectado = array();
        try {
            // Se enciende TAMBIÉN el interruptor del transporte real, que es el
            // que leen `sticpa_pl_collecting()`, la caché y los respaldos. Sin
            // esto, la pasada de recolecta cachearía los vacíos que devuelve a
            // propósito y la pantalla se quedaría sin datos — que es
            // exactamente el fallo que este doble tiene que poder detectar.
            SugarRestApiCall::collect(function () use ($fn) { $fn(); });
        } finally {
            $this->recolectando = false;
        }
        $out = $this->recolectado;
        $this->recolectado = array();
        return array_values($out);
    }

    public function callMany($requests)
    {
        $this->batches[] = count((array) $requests);
        $listas = 0;
        $this->enTanda = true;
        try {
            foreach ((array) $requests as $req) {
                // La tanda SÍ llama: se apunta la llamada, como en producción.
                $this->calls[] = $req['label'];
                $this->enTandas[] = $req['label'];
                $this->traido[$req['sig']] = call_user_func($req['producer']);
                $listas++;
            }
        } finally {
            $this->enTanda = false;
        }
        return $listas;
    }

    /**
     * El paso por el que entran las dos lecturas: recolecta, memo o llamada.
     */
    private function servir($sig, $label, callable $producer)
    {
        if ($this->recolectando) {
            if (!isset($this->recolectado[$sig])) {
                $this->recolectado[$sig] = array(
                    'sig' => $sig, 'label' => $label, 'producer' => $producer,
                );
            }
            return null;
        }
        // Una lectura que sale bien deja limpio el último error, igual que el
        // transporte de verdad: si no, un fallo de escritura anterior se leería
        // como un fallo de esta lectura y dispararía respaldos que en
        // producción no salen.
        $this->lastError = '';
        if (array_key_exists($sig, $this->traido)) {
            $datos = $this->traido[$sig];
            unset($this->traido[$sig]);
            return $datos;   // ya la trajo la tanda: no cuenta como llamada
        }
        $this->calls[] = $label;
        return call_user_func($producer);
    }

    public function getRecordsModule($module, $query = '', $fields = array(), $rel = null)
    {
        $self = $this;
        return $this->servir(
            'gr|' . md5(serialize(array($module, $query, $fields, $rel))),
            'getRecordsModule:' . $module,
            function () use ($self, $module, $query, $fields, $rel) {
                return $self->datosDeModulo($module, $query, $fields, $rel);
            }
        );
    }

    public function datosDeModulo($module, $query = '', $fields = array(), $rel = null)
    {
        if ($module === 'GAC_grupos' || $module === 'GAC_miembros') {
            return $this->datosGac($module, $query, $rel);
        }
        if ($module === 'ajmcm_GRUPOS') {
            $marcar = function ($fila) {
                if (!is_array($this->gruposActivos)) {
                    return $fila;   // campo vacío en todos, como recién creado
                }
                $fila['ajmcm_pasar_lista_c'] = in_array($fila['id'], $this->gruposActivos, true) ? '1' : '0';
                return $fila;
            };
            // `cursos_c` lleva el CURSO ESCOLAR, que es lo que hay en el CRM de
            // verdad: "1º ESO", "Adultos", "6º Primària"… NO el año académico.
            // Este doble decía "2025-2026" y por eso los tests daban por bueno
            // un filtro que en producción escondía 19 de los 27 grupos.
            // El recuento nocturno del Guardián: `ajmcm_recuento_al_c` es de
            // anoche respecto al «ahora» de los tests (15/11/2025), así que el
            // número se pinta. g2 lo tiene VIEJO a propósito: ahí la pantalla
            // tiene que callarse el número y enseñar el resto de la línea.
            return array(
                $this->nvl($marcar(array(
                    'id' => 'g1', 'name' => 'Los Peques', 'code' => 'C1', 'level' => 'COM',
                    'cursos_c' => '1 ESO',
                    'ajmcm_n_participantes_c' => '11', 'ajmcm_n_monitores_c' => '2',
                    'ajmcm_monitores_c' => 'David Soler', 'ajmcm_recuento_al_c' => '2025-11-15 01:30:00',
                ))),
                $this->nvl($marcar(array(
                    'id' => 'g2', 'name' => 'C2', 'code' => 'C2', 'level' => 'COM',
                    'cursos_c' => '2º ESO',
                    'ajmcm_n_participantes_c' => '10', 'ajmcm_n_monitores_c' => '1',
                    'ajmcm_monitores_c' => 'Mercedes', 'ajmcm_recuento_al_c' => '2025-09-01 01:30:00',
                ))),
                $this->nvl($marcar(array(
                    'id' => 'g3', 'name' => 'Los Micos', 'code' => 'M1', 'level' => 'MIC',
                    'cursos_c' => '5º Primaria',
                    'ajmcm_n_participantes_c' => '9', 'ajmcm_n_monitores_c' => '1',
                    'ajmcm_monitores_c' => 'Jaime', 'ajmcm_recuento_al_c' => '2025-11-14 23:40:00',
                ))),
                // Sin curso escolar y sin recuento: pasa igual, como en el CRM.
                $this->nvl($marcar(array('id' => 'g9', 'name' => 'Ruah', 'code' => '', 'level' => 'LC'))),
            );
        }
        if ($module === 'stic_Contacts_Relationships') {
            // La forma REAL de get_entry_list con `link_name_to_fields_array`:
            // los enlaces vienen en `relationship_list`, aparte, y el plugin los
            // aplana. Se pasa por el aplanado de verdad para que estos tests
            // comprueben el contrato y no una version inventada.
            //
            // La vigencia se filtra EN PHP, no en SQL (ver el comentario largo
            // de `sticpa_pl_all_relationships_raw()`), así que el CRM DEVUELVE
            // también las relaciones terminadas y el doble tiene que hacer lo
            // mismo. Si no las devolviera, el histórico «por dónde ha pasado»
            // saldría vacío en los tests y lleno en producción.
            if ($this->sinEnlaces) {
                // Ni enlaces anidados ni campos planos: solo el registro. Es lo
                // que hace la instancia real con `get_relationships`, y lo que
                // obliga a tener respaldo.
                return array(
                    $this->nvl(array('id' => 'r1', 'name' => 'Solete Valverde - Participante MIC-COM', 'relationship_type' => 'participante_mic_com', 'end_date' => '')),
                );
            }
            // El curso cerrado: las de participante caducan, las de monitor no.
            $fin = $this->cursoCerrado ? '2026-08-31' : '';
            return $this->entryListShape($this->conPersonaExtra(array(
                array(
                    'fields' => array('id' => 'r1', 'relationship_type' => 'participante_mic_com', 'start_date' => '2025-09-01', 'end_date' => $fin),
                    'grupo' => array('id' => 'g1', 'name' => 'Los Peques'),
                    'persona' => array('id' => 'c1', 'name' => 'Solete Valverde', 'first_name' => 'Solete', 'last_name' => 'Valverde', 'stic_age_c' => '13', 'phone_mobile' => '600111222'),
                ),
                array(
                    'fields' => array('id' => 'r2', 'relationship_type' => 'participante_mic_com', 'start_date' => '2025-09-01', 'end_date' => $fin),
                    'grupo' => array('id' => 'g1', 'name' => 'Los Peques'),
                    'persona' => array('id' => 'c2', 'name' => 'Jaume Pascual', 'first_name' => 'Jaume', 'last_name' => 'Pascual', 'stic_age_c' => '13'),
                ),
                // Un monitor del grupo g3, que es MIC: sin él la pantalla de
                // monitores tendría una sola etapa y no se podría comprobar que
                // se parte en secciones (ni que los del MIC van arriba).
                array(
                    'fields' => array('id' => 'r10', 'relationship_type' => 'monitor', 'end_date' => ''),
                    'grupo' => array('id' => 'g3', 'name' => 'Los Micos'),
                    'persona' => array('id' => 'm10', 'name' => 'Jaime Bort', 'first_name' => 'Jaime', 'last_name' => 'Bort'),
                ),
                // El monitor del grupo g1: David Soler, que es quien esta en sesion.
                array(
                    'fields' => array('id' => 'r4', 'relationship_type' => 'monitor', 'end_date' => ''),
                    'grupo' => array('id' => 'g1', 'name' => 'Los Peques'),
                    'persona' => array('id' => 'm1', 'name' => 'David Soler', 'first_name' => 'David', 'last_name' => 'Soler'),
                ),
                // Y, cuando se pide, ese MISMO monitor lleva ademas un grupo de
                // MIC: es el caso del monitor de dos etapas, que tiene que
                // salir UNA vez y ser nombrado por la seccion que no lo tiene.
                $this->monitorDeDosEtapas ? array(
                    'fields' => array('id' => 'r4b', 'relationship_type' => 'monitor', 'end_date' => ''),
                    'grupo' => array('id' => 'g3', 'name' => 'Los Micos'),
                    'persona' => array('id' => 'm1', 'name' => 'David Soler', 'first_name' => 'David', 'last_name' => 'Soler'),
                ) : null,
                $this->conLaicoFuera ? array(
                    'fields' => array('id' => 'r31', 'relationship_type' => 'grupo', 'end_date' => ''),
                    'grupo' => array('id' => 'g-ohana', 'name' => 'Ohana'),
                    'persona' => array('id' => 'c31', 'name' => 'Sara Laica', 'first_name' => 'Sara', 'last_name' => 'Laica'),
                ) : null,
                $this->conApoyo ? array(
                    'fields' => array('id' => 'r40', 'relationship_type' => 'monitor', 'end_date' => ''),
                    'grupo' => array('id' => 'g-apoyo', 'name' => 'Monitores Apoyo'),
                    'persona' => array('id' => 'm20', 'name' => 'Ana Apoyo', 'first_name' => 'Ana', 'last_name' => 'Apoyo', 'birthdate' => '2000-05-01'),
                ) : null,
                $this->conApoyo ? array(
                    'fields' => array('id' => 'r41', 'relationship_type' => 'monitor', 'end_date' => ''),
                    'grupo' => array('id' => 'g-apoyo', 'name' => 'Monitores Apoyo'),
                    'persona' => array('id' => 'm21', 'name' => 'Bea Sinfecha', 'first_name' => 'Bea', 'last_name' => 'Sinfecha'),
                ) : null,
                $this->conApoyo ? array(
                    'fields' => array('id' => 'r42', 'relationship_type' => 'monitor', 'end_date' => ''),
                    'grupo' => array('id' => 'g-apoyo', 'name' => 'Monitores Apoyo'),
                    'persona' => array('id' => 'm23', 'name' => 'Cris Doble', 'first_name' => 'Cris', 'last_name' => 'Doble', 'birthdate' => '2004-03-02'),
                ) : null,
                $this->conApoyo ? array(
                    'fields' => array('id' => 'r43', 'relationship_type' => 'monitor', 'end_date' => ''),
                    'grupo' => array('id' => 'g3', 'name' => 'Los Micos'),
                    'persona' => array('id' => 'm23', 'name' => 'Cris Doble', 'first_name' => 'Cris', 'last_name' => 'Doble', 'birthdate' => '2004-03-02'),
                ) : null,
                $this->conApoyo ? array(
                    'fields' => array('id' => 'r44', 'relationship_type' => 'monitor', 'end_date' => ''),
                    'grupo' => array('id' => 'g-najar', 'name' => 'Najar'),
                    'persona' => array('id' => 'm22', 'name' => 'Dani Najar', 'first_name' => 'Dani', 'last_name' => 'Najar', 'birthdate' => '1995-01-10'),
                ) : null,
                $this->conComodin ? array(
                    'fields' => array('id' => 'r30', 'relationship_type' => 'participante_mic_com', 'end_date' => ''),
                    'grupo' => array('id' => 'g-comodin', 'name' => '⚠️ Grupo COM-LC - POR DEFINIR!'),
                    'persona' => array('id' => 'c30', 'name' => 'Mencia Saiz', 'first_name' => 'Mencia', 'last_name' => 'Saiz'),
                ) : null,
                // El rol `grupo` de los +18: cuenta como participante.
                array(
                    'fields' => array('id' => 'r5', 'relationship_type' => 'grupo', 'end_date' => $fin),
                    'grupo' => array('id' => 'g1', 'name' => 'Los Peques'),
                    'persona' => array('id' => 'c3', 'name' => 'Marta Adulta', 'first_name' => 'Marta', 'last_name' => 'Adulta'),
                ),
                // Sin grupo: son los de "datos por revisar".
                array(
                    'fields' => array('id' => 'r7', 'relationship_type' => 'participante_mic_com', 'end_date' => '', 'ajmcm_curso_escolar_c' => $this->cursoSuelto),
                    'persona' => array('id' => 'c7', 'name' => 'Sol Mesado', 'first_name' => 'Sol', 'last_name' => 'Mesado'),
                ),
                array(
                    'fields' => array('id' => 'r8', 'relationship_type' => 'participante_mic_com', 'end_date' => ''),
                    'persona' => array('id' => 'c8', 'name' => 'Lucia Ripolles', 'first_name' => 'Lucia', 'last_name' => 'Ripolles'),
                ),
                // Monitor sin grupo: no sale en la lista de participantes.
                array(
                    'fields' => array('id' => 'r9', 'relationship_type' => 'monitor', 'end_date' => ''),
                    'persona' => array('id' => 'm9', 'name' => 'Un Monitor', 'first_name' => 'Un', 'last_name' => 'Monitor'),
                ),
                // EL CURSO PASADO, ya cerrado. David llevaba el grupo de los
                // MIC, y con él estaba Jaime. Es lo que pinta el histórico de la
                // ficha: «en 2024-2025 llevaba M1, con Jaime Bort».
                array(
                    'fields' => array('id' => 'r20', 'relationship_type' => 'monitor', 'start_date' => '2024-09-01', 'end_date' => '2025-07-31'),
                    'grupo' => array('id' => 'g3', 'name' => 'Los Micos'),
                    'persona' => array('id' => 'm1', 'name' => 'David Soler', 'first_name' => 'David', 'last_name' => 'Soler'),
                ),
                array(
                    'fields' => array('id' => 'r21', 'relationship_type' => 'monitor', 'start_date' => '2024-09-01', 'end_date' => '2025-07-31'),
                    'grupo' => array('id' => 'g3', 'name' => 'Los Micos'),
                    'persona' => array('id' => 'm10', 'name' => 'Jaime Bort', 'first_name' => 'Jaime', 'last_name' => 'Bort'),
                ),
                // Y su relación `grupo` COM-LC, abierta desde 2022: es el grupo
                // al que PERTENECE, distinto del que lleva.
                array(
                    'fields' => array('id' => 'r22', 'relationship_type' => 'grupo', 'start_date' => '2022-09-01', 'end_date' => $fin),
                    'grupo' => array('id' => 'g9', 'name' => 'Ruah'),
                    'persona' => array('id' => 'm1', 'name' => 'David Soler', 'first_name' => 'David', 'last_name' => 'Soler'),
                ),
            ), $rel), $rel);
        }
        // La comprobación de los enlaces de lo recién creado: por id, con los
        // campos planos tal como han quedado (ver `sticpa_pl_enlaces_pendientes`).
        if (in_array($module, array('stic_Attendances', 'stic_Registrations'), true)
            && preg_match('/\.id IN \(([^)]*)\)/', (string) $query, $m)) {
            $filas = array();
            foreach (explode(',', str_replace("'", '', $m[1])) as $id) {
                $id = trim($id);
                if ($module === 'stic_Attendances') {
                    $filas[] = array('fields' => array(
                        'id' => $id,
                        'stic_attendances_stic_sessionsstic_sessions_ida' => isset($this->attSession[$id]) ? $this->attSession[$id] : '',
                        'stic_attendances_stic_registrationsstic_registrations_ida' => isset($this->attReg[$id]) ? $this->attReg[$id] : '',
                    ));
                } elseif (isset($this->regsCreadas[$id])) {
                    $filas[] = array('fields' => array(
                        'id' => $id,
                        'stic_registrations_stic_eventsstic_events_ida' => $this->regsCreadas[$id]['event'],
                    ));
                }
            }
            return $this->entryListShape($filas, $rel);
        }
        if ($module === 'stic_Attendances') {
            // El cargador por rango de fechas: UNA llamada para las tres
            // sesiones que mira la racha.
            return $this->entryListShape(array(
                array(
                    'fields' => array('id' => 'a1', 'status' => 'yes'),
                    'sesion' => array('id' => 's1', 'name' => 'S1'),
                    'inscripcion' => array('id' => 'reg1', 'name' => 'R1'),
                ),
                array(
                    'fields' => array('id' => 'a2', 'status' => 'no_unjustified'),
                    'sesion' => array('id' => 's2', 'name' => 'S2'),
                    'inscripcion' => array('id' => 'reg1', 'name' => 'R1'),
                ),
                array(
                    'fields' => array('id' => 'a3', 'status' => 'no_unjustified'),
                    'sesion' => array('id' => 's3', 'name' => 'S3'),
                    'inscripcion' => array('id' => 'reg1', 'name' => 'R1'),
                ),
                // Y las del MONITOR. Sin ellas, la pantalla de monitores no
                // tiene de donde sacar ni el aviso de seguimiento ni el
                // porcentaje, y la mitad de esa pantalla no se podia probar:
                // los tests pasaban porque no habia dato, no porque el codigo
                // estuviera bien.
                array(
                    'fields' => array('id' => 'am1', 'status' => 'yes'),
                    'sesion' => array('id' => 's1', 'name' => 'S1'),
                    'inscripcion' => array('id' => 'regm1', 'name' => 'RM1'),
                ),
                array(
                    'fields' => array('id' => 'am2', 'status' => 'no_unjustified'),
                    'sesion' => array('id' => 's2', 'name' => 'S2'),
                    'inscripcion' => array('id' => 'regm1', 'name' => 'RM1'),
                ),
                array(
                    'fields' => array('id' => 'am3', 'status' => 'yes'),
                    'sesion' => array('id' => 's3', 'name' => 'S3'),
                    'inscripcion' => array('id' => 'regm1', 'name' => 'RM1'),
                ),
            ), $rel);
        }
        if ($module === 'LIS_listas') {
            // El cargador comun de listas: UNA llamada para toda la delegacion.
            // Solo la sesion s3 tiene lista pasada, igual que antes.
            $rows = array(
                array(
                    'fields' => array(
                        'id' => 'l1', 'estado' => 'pasada', 'pasada_el' => '2025-11-15 18:05:00',
                        'n_asistieron' => 2, 'n_faltaron' => 0, 'ajmcm_tipo_c' => 'participantes',
                        // Quién la pasó, en el campo PLANO. Es la forma real:
                        // verificado contra el CRM que `lis_listas_contactscontacts_ida`
                        // viene poblado con el id del monitor. El enlace anidado
                        // esta instancia no lo devuelve (trampa §3.1).
                        'lis_listas_contactscontacts_ida' => 'm1',
                    ),
                    'sesion' => array('id' => 's3', 'name' => 'Sesion 3'),
                    'grupo' => array('id' => 'g1', 'name' => 'Los Peques'),
                ),
            );
            // Lo escrito manda sobre lo de fábrica, como en el CRM.
            foreach ($rows as $i => $row) {
                $id = $row['fields']['id'];
                if (!isset($this->listas[$id])) {
                    continue;
                }
                foreach (array('estado', 'pasada_el', 'n_asistieron', 'n_faltaron', 'ajmcm_tipo_c') as $campo) {
                    if (array_key_exists($campo, $this->listas[$id])) {
                        $rows[$i]['fields'][$campo] = $this->listas[$id][$campo];
                    }
                }
            }
            // Y las creadas en esta prueba, con los enlaces que se les hayan
            // puesto: sin sesión y sin grupo, el CRM las devuelve igual y es el
            // plugin quien no puede colocarlas (eso también se prueba así).
            foreach ($this->listas as $id => $l) {
                if ($id === 'l1') {
                    continue;
                }
                $fields = array('id' => $id, 'ajmcm_tipo_c' => 'participantes');
                foreach (array('estado', 'pasada_el', 'n_asistieron', 'n_faltaron', 'ajmcm_tipo_c') as $campo) {
                    if (array_key_exists($campo, $l)) {
                        $fields[$campo] = $l[$campo];
                    }
                }
                $row = array('fields' => $fields);
                if (!empty($l['__sesion'])) {
                    $row['sesion'] = array('id' => $l['__sesion'], 'name' => 'Sesion');
                }
                if (!empty($l['__grupo'])) {
                    $row['grupo'] = array('id' => $l['__grupo'], 'name' => 'Grupo');
                }
                $rows[] = $row;
            }
            return $this->entryListShape($rows, $rel);
        }
        if ($module === 'Contacts') {
            // Contactos por id: la consulta de la familia (UNA para todos los
            // familiares) y la de la gente de un grupo (UNA para todo el
            // grupo, en vez de una por chaval, que era el 1+N que hacía lento
            // cambiar de fecha).
            $fam = array(
                'fam1' => array(
                    'id' => 'fam1', 'first_name' => 'Solete', 'last_name' => 'Mesado',
                    'name' => 'Solete Mesado', 'phone_mobile' => '600 333 444',
                    'email1' => 'sol@example.com',
                ),
                'c1' => array(
                    'id' => 'c1', 'first_name' => 'Solete', 'last_name' => 'Valverde',
                    'name' => 'Solete Valverde', 'stic_age_c' => '13',
                    'phone_mobile' => '600111222', 'birthdate' => '2012-04-18',
                ),
                'c2' => array(
                    'id' => 'c2', 'first_name' => 'Jaume', 'last_name' => 'Pascual',
                    'name' => 'Jaume Pascual', 'stic_age_c' => '13',
                ),
                'c3' => array(
                    'id' => 'c3', 'first_name' => 'Marta', 'last_name' => 'Adulta',
                    'name' => 'Marta Adulta',
                ),
                'c9' => array(
                    'id' => 'c9', 'first_name' => 'Se', 'last_name' => 'Fue', 'name' => 'Se Fue',
                ),
                'm1' => array(
                    'id' => 'm1', 'first_name' => 'David', 'last_name' => 'Soler',
                    'name' => 'David Soler',
                ),
            );
            if ($this->conEventos) {
                // La etapa de la ficha. Marta (c3) no la tiene: la lista la
                // deduce de su curso. Lucía (c5) solo existe en los eventos.
                $fam['c1']['ajmcm_etapa_c'] = 'COM';
                $fam['c2']['ajmcm_etapa_c'] = 'COM';
                $fam['c5'] = array('id' => 'c5', 'first_name' => 'Lucía', 'last_name' => 'Gil', 'name' => 'Lucía Gil', 'ajmcm_etapa_c' => 'MIC');
                if ($this->conBurriana) {
                    // Ficha de COM y de otra delegación; su curso solo está en
                    // SUS relaciones, que no salen en el mapa de Castellón.
                    $fam['cb1'] = array('id' => 'cb1', 'first_name' => 'Pau', 'last_name' => 'Ribes', 'name' => 'Pau Ribes',
                        'ajmcm_etapa_c' => 'COM', 'assigned_user_id' => 'deleg-burriana', 'assigned_user_name' => 'MCM Burriana');
                    $fam['cm1'] = array('id' => 'cm1', 'first_name' => 'Mónica', 'last_name' => 'Monitora', 'name' => 'Mónica Monitora', 'ajmcm_etapa_c' => 'COM');
                }
            }
            $out = array();
            foreach ($fam as $id => $datos) {
                if (strpos((string) $query, "'" . $id . "'") !== false) {
                    // Los campos de las marcas, solo si se piden (como arriba).
                    if (isset($this->personaExtra[$id])) {
                        foreach ($this->personaExtra[$id] as $k => $v) {
                            if (in_array($k, (array) $fields, true)) {
                                $datos[$k] = $v;
                            }
                        }
                    }
                    $out[] = $this->nvl($datos);
                }
            }
            return $out;
        }
        if ($module === 'stic_Events') {
            return array_merge(array_filter(array(
                // Un solo evento para MIC y COM, y el nombre NO dice la etapa:
                // así lo unico que puede resolverla es el campo de seleccion
                // multiple, que es lo que se quiere comprobar.
                $this->eventosSeparados
                    ? $this->nvl(array('id' => 'ev-com', 'name' => 'COM | Sesiones semanales 2025-2026', 'ajmcm_etapa_c' => ''))
                    : $this->nvl(array(
                        'id' => 'ev-todo',
                        'name' => 'Sesiones semanales 2025-2026',
                        'ajmcm_etapa_c' => '^MIC^,^COM^',
                    )),
                $this->eventosSeparados
                    ? $this->nvl(array('id' => 'ev-mic', 'name' => 'MIC | Sesiones semanales 2025-2026', 'ajmcm_etapa_c' => ''))
                    : null,
                // Sin campo relleno: cae en el nombre, que es lo que pasa con
                // los eventos creados antes de que el campo existiera.
                $this->nvl(array('id' => 'ev-lc', 'name' => 'LC | Sesiones semanales 2025-2026', 'ajmcm_etapa_c' => '')),
                // Trampa: lleva "COM" pero no es el evento de la etapa.
                $this->nvl(array('id' => 'ev-conv', 'name' => 'Convivencia de familias del COM 2025-2026', 'ajmcm_etapa_c' => '')),
                // El evento de reuniones de programación. El nombre tiene que
                // ser EXACTAMENTE el que compone `sticpa_pl_reuniones_event_name()`:
                // así es como lo encuentra el plugin, por nombre y no por id.
                $this->nvl(array('id' => 'ev-reu', 'name' => $this->reunionesConCodigo
                    ? 'Monitores | Reuniones de programación CS 2025-2026'
                    : 'Monitores | Reuniones de programación 2025-2026', 'ajmcm_etapa_c' => '')),
            )), $this->conEventos ? array(
                $this->nvl(array('id' => 'ev-bus', 'name' => 'Convivencia MIC y COM', 'start_date' => '2025-11-15 09:00:00', 'end_date' => '2025-11-16 18:00:00', 'ajmcm_etapa_c' => '')),
                $this->nvl(array('id' => 'ev-pasado', 'name' => 'Salida al parque', 'start_date' => '2025-10-04 10:00:00', 'end_date' => '2025-10-04 13:00:00', 'ajmcm_etapa_c' => '')),
                $this->nvl(array('id' => 'ev-futuro', 'name' => 'Campamento de Navidad', 'start_date' => '2025-12-27 10:00:00', 'end_date' => '2025-12-30 18:00:00', 'ajmcm_etapa_c' => '')),
                $this->nvl(array('id' => 'ev-viejo', 'name' => 'Campamento de verano', 'start_date' => '2025-07-01 10:00:00', 'end_date' => '2025-07-10 18:00:00', 'ajmcm_etapa_c' => '')),
            ) : array());
        }
        return array();
    }

    /**
     * LA DEFINICIÓN DE CAMPOS TAMBIÉN ES UNA LLAMADA AL CRM.
     *
     * No la usa ninguna pantalla de Pasar Lista, y por eso este doble no la
     * tenía; sí la usan las de todo el mundo (Eventos, Inscripciones, Pagos…)
     * para traducir las claves de los desplegables a etiquetas. Se cuenta como
     * lo que es: un viaje más. Devuelve la forma de la API y ningún campo, que
     * es suficiente para pintar y para CONTAR, que es de lo que va esto.
     */
    public function getFieldDefinition($module, $fields = array())
    {
        $self = $this;
        return $this->servir(
            'fdef|' . md5(serialize(array($module, $fields))),
            'getFieldDefinition:' . $module,
            function () use ($fields) {
                // DEVUELVE LOS CAMPOS PEDIDOS, no un objeto vacío, y eso
                // importa para medir: `sticpa_cached_field_definition()` solo
                // guarda en caché si la respuesta trae algo (`if (!empty($def))`).
                // Con una respuesta vacía no se cachea nunca y las cuentas
                // salen infladas — que es lo que pasaba la primera vez que se
                // escribió este doble.
                $mf = new stdClass();
                foreach ((array) $fields as $f) {
                    $mf->$f = (object) array('name' => $f, 'options' => new stdClass());
                }
                return (object) array('module_fields' => $mf);
            }
        );
    }

    public function getRelatedElementsForLoggedUser($p)
    {
        $self = $this;
        return $this->servir(
            'rel|' . md5(serialize($p)),
            $p['module_name'] . ':' . $p['link_field_name'],
            function () use ($self, $p) {
                return $self->datosDeRelacion($p);
            }
        );
    }

    public function datosDeRelacion($p)
    {
        $key = $p['module_name'] . ':' . $p['link_field_name'];

        // Los eventos de UNA persona (la ficha, 17/10/2026): sus inscripciones,
        // el evento de cada una y sus asistencias, como las lee el calendario.
        if ($this->evPersona) {
            $evDe = array('evr-bus' => 'ev-bus', 'evr-pasado' => 'ev-pasado', 'evr-futuro' => 'ev-futuro',
                'evr-sem' => 'ev-todo', 'evr-cancel' => 'ev-viejo');
            if ($key === 'Contacts:stic_registrations_contacts' && $p['module_id'] === 'c1') {
                return $this->apiShape(array(
                    $this->nvl(array('id' => 'evr-bus', 'status' => 'confirmed')),
                    $this->nvl(array('id' => 'evr-pasado', 'status' => 'confirmed')),
                    $this->nvl(array('id' => 'evr-futuro', 'status' => 'confirmed')),
                    $this->nvl(array('id' => 'evr-sem', 'status' => 'confirmed')),
                ));
            }
            if ($key === 'stic_Registrations:stic_registrations_stic_events' && isset($evDe[$p['module_id']])) {
                return $this->apiShape(array($this->nvl(array('id' => $evDe[$p['module_id']]))));
            }
            if ($key === 'stic_Registrations:stic_attendances_stic_registrations' && $p['module_id'] === 'evr-bus') {
                return $this->apiShape(array(
                    $this->nvl(array('id' => 'eva1', 'status' => 'no_unjustified', 'start_date' => '2025-11-15 09:00:00')),
                    $this->nvl(array('id' => 'eva2', 'status' => 'yes', 'start_date' => '2025-11-16 09:00:00')),
                ));
            }
            if ($key === 'stic_Registrations:stic_attendances_stic_registrations' && $p['module_id'] === 'evr-pasado') {
                return array();
            }
        }

        switch ($key) {
            // Personas del grupo: participantes y monitor, en UNA llamada.
            case 'ajmcm_GRUPOS:ajmcm_grupos_stic_contacts_relationships':
                // Solo g1 tiene gente. Devolver la misma para todos los grupos
                // haría que un alcance por etapa pareciese incluir monitores
                // que no le tocan, y el test dejaría de comprobar nada.
                if ($p['module_id'] !== 'g1') {
                    return array();
                }
                // EL CAMPO PLANO VA SIEMPRE, con enlace anidado o sin él. Es
                // lo que dice §3.1 del parte de estado y lo que hace el CRM de
                // verdad: `..._ida` existe por relación y llega aunque el
                // enlace no. Sin esto el doble mentía en el sentido contrario
                // al de siempre —escondía un dato que sí está— y hacía
                // parecer inevitable una llamada por persona.
                return $this->apiShape(array(
                    $this->nvl(
                        array('id' => 'r1', 'relationship_type' => 'participante_mic_com', 'start_date' => '2025-09-01', 'end_date' => '', 'stic_contacts_relationships_contactscontacts_ida' => 'c1'),
                        array(array('id' => 'c1', 'first_name' => 'Solete', 'last_name' => 'Valverde', 'stic_age_c' => '13', 'phone_mobile' => '600111222'))
                    ),
                    $this->nvl(
                        array('id' => 'r2', 'relationship_type' => 'participante_mic_com', 'start_date' => '2025-09-01', 'end_date' => '', 'stic_contacts_relationships_contactscontacts_ida' => 'c2'),
                        array(array('id' => 'c2', 'first_name' => 'Jaume', 'last_name' => 'Pascual', 'stic_age_c' => '13'))
                    ),
                    // Relación caducada: no debe salir en la lista de hoy.
                    $this->nvl(
                        array('id' => 'r3', 'relationship_type' => 'participante_mic_com', 'end_date' => '2025-10-01', 'stic_contacts_relationships_contactscontacts_ida' => 'c9'),
                        array(array('id' => 'c9', 'first_name' => 'Se', 'last_name' => 'Fue'))
                    ),
                    $this->nvl(
                        array('id' => 'r4', 'relationship_type' => 'monitor', 'end_date' => '', 'stic_contacts_relationships_contactscontacts_ida' => 'm1'),
                        array(array('id' => 'm1', 'first_name' => 'David', 'last_name' => 'Soler'))
                    ),
                    // `grupo`: el papel de los +18 en su grupo de referencia. No
                    // lleva "participante_mic_com" pero cuenta igual como
                    // participante del grupo.
                    $this->nvl(
                        array('id' => 'r5', 'relationship_type' => 'grupo', 'end_date' => '', 'stic_contacts_relationships_contactscontacts_ida' => 'c3'),
                        array(array('id' => 'c3', 'first_name' => 'Marta', 'last_name' => 'Adulta'))
                    ),
                ));

            case 'Contacts:stic_contacts_relationships_contacts':
                $rels = array();
                // La relacion de monitor es de m1, no de todo el mundo: sin
                // esto el doble le daba un grupo a cualquiera que preguntase.
                if ($p['module_id'] === 'm1') {
                    $rels[] = $this->nvl(
                        array('id' => 'r4', 'relationship_type' => 'monitor', 'end_date' => ''),
                        array(array('id' => 'g1'))
                    );
                }
                if ($this->coordEtapa !== null) {
                    $rels[] = $this->nvl(array(
                        'id' => 'rc1',
                        'relationship_type' => 'coordinacion_mic_com',
                        'end_date' => '',
                        'ajmcm_etapa_relacion_c' => $this->coordEtapa,
                    ));
                }
                if ($this->isAcomp) {
                    $rels[] = $this->nvl(array(
                        'id' => 'ra1',
                        'relationship_type' => 'acompanamiento_mic_com',
                        'end_date' => '',
                    ));
                }
                if ($this->conBurriana && $p['module_id'] === 'c5') {
                    // Lucía: sin curso en el mapa de la delegación, pero su
                    // relación SÍ lo tiene (el caso de Ana Ayora, 16/10/2026).
                    $rels[] = $this->nvl(array('id' => 'rl1', 'relationship_type' => 'participante_mic_com', 'start_date' => '2025-09-25', 'end_date' => '', 'active' => '1', 'ajmcm_curso_escolar_c' => '4_primaria'));
                }
                if ($this->conBurriana && $p['module_id'] === 'cm1') {
                    $rels[] = $this->nvl(array('id' => 'rmo1', 'relationship_type' => 'monitor', 'start_date' => '2025-09-01', 'end_date' => '', 'active' => '1', 'ajmcm_curso_escolar_c' => '1_eso'));
                    // Y una de participante creada de más (pasó el 16/10/2026 con
                    // los organizadores): manda la inscripción, que dice organizer.
                    $rels[] = $this->nvl(array('id' => 'rmo2', 'relationship_type' => 'participante_mic_com', 'start_date' => '2026-10-16', 'end_date' => '', 'active' => '1'));
                }
                if ($this->conBurriana && $p['module_id'] === 'cb1') {
                    // La del curso pasado sin cerrar y la de este: gana esta.
                    $rels[] = $this->nvl(array('id' => 'rbu1', 'relationship_type' => 'participante_mic_com', 'start_date' => '2024-09-01', 'end_date' => '', 'active' => '1', 'ajmcm_curso_escolar_c' => '6_primaria'));
                    $rels[] = $this->nvl(array('id' => 'rbu2', 'relationship_type' => 'participante_mic_com', 'start_date' => '2025-09-01', 'end_date' => '', 'active' => '1', 'ajmcm_curso_escolar_c' => '1_eso'));
                }
                return $this->apiShape($rels);

            // El respaldo: el contacto de una relacion, una llamada por
            // relacion. Sin enlaces anidados, solo el registro.
            case 'stic_Contacts_Relationships:stic_contacts_relationships_contacts':
                $map = array(
                    'r1' => array('id' => 'c1', 'first_name' => 'Solete', 'last_name' => 'Valverde', 'stic_age_c' => '13', 'phone_mobile' => '600111222'),
                    'r2' => array('id' => 'c2', 'first_name' => 'Jaume', 'last_name' => 'Pascual'),
                    'r4' => array('id' => 'm1', 'first_name' => 'David', 'last_name' => 'Soler'),
                );
                $rid = $p['module_id'];
                if (!isset($map[$rid])) {
                    return array();
                }
                return array($this->nvl($map[$rid]));

            // El respaldo de "mis grupos": el grupo de una relacion.
            case 'stic_Contacts_Relationships:ajmcm_grupos_stic_contacts_relationships':
                return ($p['module_id'] === 'r4')
                    ? array($this->nvl(array('id' => 'g1', 'name' => 'Los Peques')))
                    : array();

            case 'stic_Events:stic_sessions_stic_events':
                if ($this->sinSesiones && isset($p['module_id']) && $p['module_id'] !== 'ev-reu') {
                    $creadas = array();
                    foreach ($this->writes as $w) {
                        if ($w['module'] === 'stic_Sessions' && !empty($w['data']['name'])) {
                            $creadas[] = $this->nvl(array('id' => 'nueva-' . count($creadas), 'name' => $w['data']['name'],
                                'start_date' => $w['data']['start_date'], 'end_date' => $w['data']['end_date']));
                        }
                    }
                    return $this->apiShape($creadas);
                }
                // Los eventos de salida (`$conEventos`): la convivencia tiene
                // ida (hoy) y vuelta; el campamento futuro, NINGUNA sesión.
                if ($this->conEventos && isset($p['module_id']) && in_array($p['module_id'], array('ev-bus', 'ev-pasado', 'ev-futuro'), true)) {
                    if ($p['module_id'] === 'ev-bus') {
                        return $this->apiShape(array(
                            $this->nvl(array('id' => 'sb1', 'name' => 'Ida', 'start_date' => '2025-11-15 09:00:00', 'end_date' => '2025-11-15 10:00:00')),
                            $this->nvl(array('id' => 'sb2', 'name' => 'Vuelta', 'start_date' => '2025-11-16 17:00:00', 'end_date' => '2025-11-16 18:00:00')),
                        ));
                    }
                    if ($p['module_id'] === 'ev-pasado') {
                        return $this->apiShape(array(
                            $this->nvl(array('id' => 'sp1', 'start_date' => '2025-10-04 10:00:00', 'end_date' => '2025-10-04 13:00:00')),
                        ));
                    }
                    return $this->apiShape(array());
                }
                // POR EVENTO, no un juego de sesiones para todos: el de
                // reuniones y el de los sábados son dos eventos distintos y la
                // ficha del monitor los pinta en dos filas separadas. Un doble
                // que devolviera lo mismo para los dos daría las dos filas
                // iguales y no probaría nada.
                if (isset($p['module_id']) && $p['module_id'] === 'ev-reu') {
                    if ($this->reunionSinSesiones) {
                        return $this->apiShape(array());
                    }
                    return $this->apiShape(array(
                        $this->nvl(array('id' => 'ru1', 'name' => 'Programación del 1.er trimestre', 'start_date' => '2025-09-20 10:00:00', 'end_date' => '2025-09-20 13:00:00')),
                        $this->nvl(array('id' => 'ru2', 'name' => 'Programación del 2.º trimestre', 'start_date' => '2025-11-08 10:00:00', 'end_date' => '2025-11-08 13:00:00')),
                        // Futura: no cuenta todavía.
                        $this->nvl(array('id' => 'ru3', 'name' => 'Programación del 3.er trimestre', 'start_date' => '2026-02-14 10:00:00', 'end_date' => '2026-02-14 13:00:00')),
                    ));
                }
                if ($this->eventosSeparados && isset($p['module_id']) && $p['module_id'] === 'ev-mic') {
                    return $this->apiShape(array(
                        $this->nvl(array('id' => 'mi1', 'start_date' => '2025-11-08 16:30:00', 'end_date' => '2025-11-08 18:00:00')),
                    ));
                }
                return $this->apiShape(array(
                    $this->nvl(array('id' => 's1', 'start_date' => '2025-11-01 16:30:00', 'end_date' => '2025-11-01 18:00:00')),
                    $this->nvl(array('id' => 's2', 'start_date' => '2025-11-08 16:30:00', 'end_date' => '2025-11-08 18:00:00')),
                    $this->nvl(array('id' => 's3', 'start_date' => '2025-11-15 16:30:00', 'end_date' => '2025-11-15 18:00:00')),
                    $this->nvl(array('id' => 's4', 'start_date' => '2025-11-22 16:30:00', 'end_date' => '2025-11-22 18:00:00')),
                ));

            case 'stic_Events:stic_registrations_stic_events':
                $evento = isset($p['module_id']) ? (string) $p['module_id'] : '';
                $this->inscripcionesPedidas[$evento] = true;
                // Las que ha creado el plugin, con la forma real: el contacto
                // en el campo plano (esta instancia no devuelve el anidado).
                $creadas = array();
                foreach ($this->regsCreadas as $rid => $r) {
                    if ($r['event'] === $evento) {
                        $creadas[] = $this->nvl(array(
                            'id' => $rid, 'status' => '',
                            'stic_registrations_contactscontacts_ida' => $r['contact'],
                        ));
                    }
                }
                if ($this->conEventos && $evento === 'ev-bus') {
                    // (array_merge: con `$conBurriana`, una inscripción más.)
                    // Confirmadas con su curso; Marta sin etapa en la ficha
                    // (5.º de primaria → MIC); «Se Fue» cancelada; Jaume con
                    // una cancelada vieja Y una confirmada nueva (sale una vez).
                    // El contacto, unas por el campo plano y otras por el
                    // enlace: las dos formas que devuelve la instancia.
                    return $this->apiShape(array_merge(array(
                        $this->nvl(array('id' => 'rb1', 'status' => 'confirmed', 'ajmcm_curso_escolar_c' => '1_eso', 'stic_registrations_contactscontacts_ida' => 'c1')),
                        $this->nvl(array('id' => 'rb2v', 'status' => 'cancelled', 'ajmcm_curso_escolar_c' => '2_eso'), array(array('id' => 'c2'))),
                        $this->nvl(array('id' => 'rb2', 'status' => 'confirmed', 'ajmcm_curso_escolar_c' => '2_eso'), array(array('id' => 'c2'))),
                        $this->nvl(array('id' => 'rb3', 'status' => '', 'ajmcm_curso_escolar_c' => '5_primaria', 'stic_registrations_contactscontacts_ida' => 'c3')),
                        $this->nvl(array('id' => 'rb4', 'status' => 'cancelled', 'ajmcm_curso_escolar_c' => '1_eso', 'stic_registrations_contactscontacts_ida' => 'c9')),
                        $this->nvl(array('id' => 'rb5', 'status' => 'confirmed', 'ajmcm_curso_escolar_c' => 'na', 'stic_registrations_contactscontacts_ida' => 'c5')),
                    ), $this->conBurriana ? array(
                        $this->nvl(array('id' => 'rb6', 'status' => 'confirmed', 'ajmcm_curso_escolar_c' => '', 'stic_registrations_contactscontacts_ida' => 'cb1')),
                        $this->nvl(array('id' => 'rb7', 'status' => 'confirmed', 'ajmcm_curso_escolar_c' => '', 'participation_type' => 'organizer')),
                    ) : array()));
                }
                if ($this->conEventos && $evento === 'ev-futuro') {
                    return $this->apiShape(array(
                        $this->nvl(array('id' => 'rf1', 'status' => 'confirmed', 'ajmcm_curso_escolar_c' => '1_eso', 'stic_registrations_contactscontacts_ida' => 'c1')),
                    ));
                }
                if ($evento === 'ev-reu') {
                    return $this->apiShape(array_merge($this->reunionSinInscripciones ? array() : array(
                        $this->nvl(array('id' => 'regr1', 'status' => 'confirmed'), array(array('id' => 'm1'))),
                    ), $creadas));
                }
                return $this->apiShape(array_merge(array_values(array_filter(array(
                    $this->nvl(array('id' => 'reg1', 'status' => 'confirmed'), array(array('id' => 'c1'))),
                    $this->nvl(array('id' => 'reg2', 'status' => 'confirmed'), array(array('id' => 'c2'))),
                    // El monitor del g1 también está inscrito al evento semanal:
                    // sin inscripción no hay asistencias suyas que contar, y la
                    // fila de sábados de su ficha diría «no está inscrito».
                    $this->monitorSinInscripcion ? null
                        : $this->nvl(array('id' => 'regm1', 'status' => 'confirmed'), array(array('id' => 'm1'))),
                    // Cancelada: su asistencia no debe aparecer.
                    $this->nvl(array('id' => 'reg9', 'status' => 'cancelled'), array(array('id' => 'c9'))),
                ))), $creadas));

            case 'stic_Sessions:stic_attendances_stic_sessions':
                $filas = array(
                    'a1' => array('status' => 'yes', 'reg' => 'reg1'),
                    // Con MOTIVO ya escrito: hace falta para probar el caso de
                    // borrarlo, que es donde la tanda y la escritura de verdad
                    // se separaban y se pagaba dos veces.
                    'a2' => array('status' => '', 'reg' => 'reg2', 'desc' => 'Se fue antes'),
                );
                // Lo escrito se ve al releer.
                foreach ($filas as $id => $fila) {
                    if (isset($this->attStatus[$id])) {
                        $filas[$id]['status'] = $this->attStatus[$id];
                    }
                }
                // Y las asistencias creadas y enlazadas a ESTA sesión.
                $sesion = isset($p['module_id']) ? (string) $p['module_id'] : '';
                foreach ($this->attSession as $id => $sid) {
                    if ($sid !== $sesion || isset($filas[$id])) {
                        continue;
                    }
                    $filas[$id] = array(
                        'status' => isset($this->attStatus[$id]) ? $this->attStatus[$id] : '',
                        'reg' => isset($this->attReg[$id]) ? $this->attReg[$id] : '',
                    );
                }
                $out = array();
                foreach ($filas as $id => $fila) {
                    $desc = isset($this->attDesc[$id]) ? $this->attDesc[$id]
                        : (isset($fila['desc']) ? $fila['desc'] : '');
                    $out[] = $this->nvl(
                        array(
                            'id' => $id,
                            'status' => $fila['status'],
                            'description' => $desc,
                        ),
                        array(array('id' => $fila['reg']))
                    );
                }
                return $this->apiShape($out);

            // La persona de una inscripción, preguntada a la inscripción: rb7
            // no la dice ni por el campo plano ni por el enlace (la de un
            // monitor apuntado tarde).
            case 'stic_Registrations:stic_registrations_contacts':
                if ($this->conBurriana && isset($p['module_id']) && $p['module_id'] === 'rb7') {
                    return $this->apiShape(array($this->nvl(array('id' => 'cm1'))));
                }
                return $this->apiShape(array());

            // Histórico de un participante: todas sus asistencias del curso.
            case 'stic_Registrations:stic_attendances_stic_registrations':
                // Las del monitor en el evento semanal: una sin marcar a
                // propósito (s2), que es el hueco que NO puede contar como
                // falta en el porcentaje.
                if (isset($p['module_id']) && $p['module_id'] === 'regm1') {
                    return $this->apiShape(array(
                        $this->nvl(array('id' => 'am1', 'status' => 'yes'), array(array('id' => 's1'))),
                        $this->nvl(array('id' => 'am3', 'status' => 'no_unjustified'), array(array('id' => 's3'))),
                    ));
                }
                // Y las del mismo monitor en las reuniones: vino a la primera y
                // faltó a la segunda.
                if (isset($p['module_id']) && $p['module_id'] === 'regr1') {
                    // El motivo, si una prueba lo ha puesto (`attDesc`), viaja
                    // en la misma lectura: es `description` de la asistencia.
                    $desc = function ($id) {
                        return isset($this->attDesc[$id]) ? $this->attDesc[$id] : '';
                    };
                    return $this->apiShape(array(
                        $this->nvl(array('id' => 'ar1', 'status' => 'yes', 'description' => $desc('ar1')), array(array('id' => 'ru1'))),
                        $this->nvl(array('id' => 'ar2', 'status' => 'no_unjustified', 'description' => $desc('ar2')), array(array('id' => 'ru2'))),
                    ));
                }
                return $this->apiShape(array(
                    $this->nvl(array('id' => 'a1', 'status' => 'yes'), array(array('id' => 's1'))),
                    $this->nvl(array('id' => 'a2', 'status' => 'no_unjustified'), array(array('id' => 's2'))),
                    $this->nvl(array('id' => 'a3', 'status' => 'partial'), array(array('id' => 's3'))),
                ));

            // Familia, CON LA FORMA REAL (verificada en el CRM el 27/08/2026):
            //
            //  - Los dos lados de la relación son campos planos y los DOS
            //    acaban en `_ida`. El código pedía `..._1contacts_idb`, que no
            //    existe, y por eso la familia salía vacía en todas las fichas.
            //  - El enlace anidado NO trae los datos del contacto: ni nombre
            //    completo ni teléfono. Hay que leer el contacto aparte.
            //  - La relación solo contesta por el primer enlace; desde
            //    Contacts, el `_1` devuelve cero.
            //
            // Este doble tiene que mentir lo mismo que el CRM o el arreglo no
            // se puede probar.
            case 'Contacts:stic_personal_environment_contacts':
                return $this->apiShape(array($this->nvl(array(
                    'id' => 'pe1',
                    'relationship_type' => 'mother',
                    'reference_contact' => '1',
                    'authorized_signer' => '1',
                    'end_date' => '',
                    'stic_personal_environment_contactscontacts_ida' => 'c1',
                    'stic_personal_environment_contacts_1contacts_ida' => 'fam1',
                ))));

            // Seguimientos de una persona (stic_FollowUps).
            // Avisos de comportamiento. Módulo verificado contra el CRM con
            // get_module_fields: existe, y `ajmcm_notificado_el_c` de la
            // especificación NO se creó (solo el booleano). Dos avisos de este
            // curso y uno del curso pasado, que NO tiene que contar: el
            // recuento «de 3» es del curso.
            case 'Contacts:avi_avisos_contacts':
                // Los que se hayan creado en esta misma petición, que el CRM
                // devuelve desde la persona en cuanto se guarda el campo plano.
                $nuevos = array();
                foreach (($this->avisosCiegos ? array() : $this->avisos) as $id => $a) {
                    $suyo = isset($a['avi_avisos_contactscontacts_ida'])
                        ? (string) $a['avi_avisos_contactscontacts_ida'] : '';
                    if ($suyo !== '' && $suyo === (string) $p['module_id']) {
                        $nuevos[] = $this->nvl($a);
                    }
                }
                if ($p['module_id'] !== 'c1') {
                    return $nuevos ? $this->apiShape($nuevos) : array();
                }
                return $this->apiShape(array_merge($nuevos, array(
                    // A propósito en orden inverso: el número sale de ordenar
                    // por fecha, no del orden en que los devuelve el CRM.
                    $this->nvl(array(
                        'id' => 'av2', 'fecha' => '2025-12-13', 'motivo' => 'Faltas de respeto a una compañera',
                        'ajmcm_puesto_por_c' => 'David Soler',
                        'ajmcm_notificado_familia_c' => '0',
                    )),
                    $this->nvl(array(
                        'id' => 'av1', 'fecha' => '2025-11-08', 'motivo' => 'Se fue del local sin avisar',
                        'ajmcm_puesto_por_c' => 'Mercedes',
                        'ajmcm_notificado_familia_c' => '1',
                    )),
                    // Curso 2024-2025: es historia, no cuenta.
                    $this->nvl(array(
                        'id' => 'av0', 'fecha' => '2025-02-10', 'motivo' => 'Del curso pasado',
                        'ajmcm_puesto_por_c' => 'Alguien',
                        'ajmcm_notificado_familia_c' => '1',
                    )),
                )));

            case 'Contacts:stic_followups_contacts':
                $out = array();
                foreach ($this->seguimientos as $i => $seg) {
                    $out[] = $this->nvl(array(
                        'id' => 'seg' . $i,
                        'name' => 'x',
                        'description' => $seg['texto'],
                        'type' => $seg['type'],
                        // La fecha manda: la ficha enseña por defecto solo los
                        // de ESTE curso, así que un seguimiento con `curso`
                        // puesto se coloca en el que diga.
                        'start_date' => isset($seg['fecha']) ? $seg['fecha'] : '2026-01-10 12:00:00',
                        'assigned_user_name' => 'MCM Castellón',
                    // El estado solo llega si se pide, como en la API.
                    ) + (in_array('status', $p['related_fields'], true) ? array('status' => isset($seg['status']) ? $seg['status'] : 'done') : array()));
                }
                return $this->apiShape($out);

            case 'stic_Sessions:lis_listas_stic_sessions':
                // Solo la sesión s3 tiene lista pasada: las anteriores están sin
                // pasar, que es lo que el selector tiene que distinguir.
                if ($p['module_id'] !== 's3') {
                    return array();
                }
                return $this->apiShape(array($this->nvl(
                    array('id' => 'l1', 'estado' => 'pasada', 'pasada_el' => '2025-11-15 18:05:00', 'n_asistieron' => 2, 'n_faltaron' => 0),
                    array(array('id' => 'g1'))
                )));
        }
        return array();
    }

    public function set_entry($module, $data)
    {
        // UNA ESCRITURA EN MODO RECOLECTA NO ESCRIBE NADA.
        //
        // Es lo que hace el transporte de verdad: `call()` mira `$collecting`,
        // apunta la petición y sale sin tocar el CRM. El doble no lo modelaba y
        // contaba la pasada de recolecta como una escritura más: una lista de
        // doce habría parecido veinticuatro escrituras, y —peor— un `prime()`
        // que se colara antes de un `set_entry` de verdad habría pasado por
        // bueno escribiendo dos veces.
        if ($this->recolectando) {
            $sig = 'se|' . md5(serialize(array($module, $data)));
            if (!isset($this->recolectado[$sig])) {
                $self = $this;
                $this->recolectado[$sig] = array(
                    'sig' => $sig,
                    'label' => 'set_entry:' . $module,
                    'producer' => function () use ($self, $module, $data) {
                        return $self->escribir($module, $data);
                    },
                );
            }
            return null;
        }
        $sig = 'se|' . md5(serialize(array($module, $data)));
        if (array_key_exists($sig, $this->traido)) {
            $datos = $this->traido[$sig];
            unset($this->traido[$sig]);
            return $datos;   // ya la escribió la tanda: no se repite
        }
        return $this->escribir($module, $data);
    }

    public function set_entries($module, $rows)
    {
        // El mismo contrato que `set_entry()`: en recolecta no escribe, y lo
        // que trajo la tanda no se repite.
        $sig = 'ses|' . md5(serialize(array($module, $rows)));
        if ($this->recolectando) {
            if (!isset($this->recolectado[$sig])) {
                $self = $this;
                $this->recolectado[$sig] = array(
                    'sig' => $sig,
                    'label' => 'set_entries:' . $module,
                    'producer' => function () use ($self, $module, $rows) {
                        return $self->escribirVarias($module, $rows);
                    },
                );
            }
            return null;
        }
        if (array_key_exists($sig, $this->traido)) {
            $datos = $this->traido[$sig];
            unset($this->traido[$sig]);
            return $datos;
        }
        return $this->escribirVarias($module, $rows);
    }

    /** Varias altas en una petición, con la forma real de la respuesta. */
    public function escribirVarias($module, $rows)
    {
        if (!$this->enTanda) {
            $this->escriturasSueltas[] = 'set_entries:' . $module;
        }
        if ($this->setEntries === 'no_soportado' || in_array($module, $this->failWrites, true)) {
            $this->lastError = 'Invalid Method — #1';
            return (object) array('name' => 'Invalid Method', 'number' => 1, 'description' => 'set_entries');
        }
        $antes = $this->enTanda;
        $this->enTanda = true;   // una petición, no N escrituras sueltas
        $ids = array();
        foreach ((array) $rows as $row) {
            $ids[] = $this->escribir($module, $row);
        }
        $this->enTanda = $antes;
        $this->lastError = '';
        if ($this->setEntries === 'sin_respuesta') {
            $this->lastError = 'red: Operation timed out';
            return null;
        }
        if ($this->setEntries === 'ids_incompletos') {
            array_pop($ids);
        }
        return (object) array('ids' => $ids);
    }

    /** La escritura de verdad, para que la tanda y la llamada suelta compartan. */
    public function escribir($module, $data)
    {
        $this->writes[] = array('module' => $module, 'data' => $data);
        if (!$this->enTanda) {
            $this->escriturasSueltas[] = 'set_entry:' . $module;
        }

        if (in_array($module, $this->failWrites, true)) {
            // La forma real de un rechazo: el CRM contesta 200 con un cuerpo de
            // error y el transporte lo deja en lastError y devuelve null.
            $this->lastError = 'Access Denied — el usuario no tiene acceso a ' . $module . ' — #40';
            return null;
        }
        $this->lastError = '';

        $id = isset($data['id']) ? $data['id'] : 'new-' . count($this->writes);
        if ($module === 'stic_Attendances' && array_key_exists('status', $data)) {
            $this->attStatus[$id] = (string) $data['status'];
        }
        if ($module === 'stic_Attendances' && array_key_exists('description', $data)) {
            $this->attDesc[$id] = (string) $data['description'];
        }
        // LOS CAMPOS PLANOS ATAN AL GUARDAR, como en el CRM de verdad (parte de
        // estado §3.1-bis): una asistencia creada con su sesión y su
        // inscripción en el propio registro sale luego al leer la sesión, haya
        // o no un `set_relationship` detrás.
        if ($module === 'stic_Attendances' && !isset($data['id']) && !$this->planosNoAtan) {
            if (!empty($data['stic_attendances_stic_sessionsstic_sessions_ida'])) {
                $this->attSession[$id] = (string) $data['stic_attendances_stic_sessionsstic_sessions_ida'];
            }
            if (!empty($data['stic_attendances_stic_registrationsstic_registrations_ida'])) {
                $this->attReg[$id] = (string) $data['stic_attendances_stic_registrationsstic_registrations_ida'];
            }
        }
        // Y una inscripción creada con su persona y su evento sale al leer las
        // inscripciones del evento. Sin esto el doble no puede ver el bug de la
        // relectura con el mapa de inscripciones de antes de guardar.
        if ($module === 'stic_Registrations' && !isset($data['id'])) {
            $this->regsCreadas[$id] = array(
                'contact' => isset($data['stic_registrations_contactscontacts_ida']) ? (string) $data['stic_registrations_contactscontacts_ida'] : '',
                'event' => (!$this->planosNoAtan && isset($data['stic_registrations_stic_eventsstic_events_ida'])) ? (string) $data['stic_registrations_stic_eventsstic_events_ida'] : '',
            );
        }
        if ($module === 'LIS_listas') {
            $previo = isset($this->listas[$id]) ? $this->listas[$id] : array();
            $this->listas[$id] = array_merge($previo, $data, array('id' => $id));
        }
        // Un aviso creado con su persona SE VE desde esa persona. El CRM crea
        // la fila de la relación al guardar el campo plano, y el doble tiene
        // que hacer lo mismo o mentiría sobre justo lo que se quiere probar:
        // que el aviso queda a nombre de alguien.
        if ($module === 'AVI_avisos') {
            $previo = isset($this->avisos[$id]) ? $this->avisos[$id] : array();
            $this->avisos[$id] = array_merge($previo, $data, array('id' => $id));
        }
        return $id;
    }

    public function set_relationship($module, $id, $link, $ids)
    {
        // EN RECOLECTA NO ESCRIBE, y lo que trae la tanda no se repite: el
        // mismo contrato que `set_entry()` y que el transporte de verdad. Los
        // enlaces de una lista o de las asistencias nuevas van ahora en tanda,
        // y sin esto el doble los contaría dos veces.
        $sig = 'sr|' . md5(serialize(array($module, $id, $link, $ids)));
        if ($this->recolectando) {
            if (!isset($this->recolectado[$sig])) {
                $self = $this;
                $this->recolectado[$sig] = array(
                    'sig' => $sig,
                    'label' => 'set_relationship:' . $module,
                    'producer' => function () use ($self, $module, $id, $link, $ids) {
                        return $self->relacionar($module, $id, $link, $ids);
                    },
                );
            }
            return null;
        }
        if (array_key_exists($sig, $this->traido)) {
            $datos = $this->traido[$sig];
            unset($this->traido[$sig]);
            return $datos;
        }
        return $this->relacionar($module, $id, $link, $ids);
    }

    /** El enlace de verdad, para que la tanda y la llamada suelta compartan. */
    public function relacionar($module, $id, $link, $ids)
    {
        $this->relationships[] = array('module' => $module, 'id' => $id, 'link' => $link, 'ids' => $ids);
        if (!$this->enTanda) {
            $this->escriturasSueltas[] = 'set_relationship:' . $module;
        }

        if ($this->failRelationships) {
            $this->lastError = 'set_relationship(' . $link . ') ha fallado en 1 de 1';
            return false;
        }
        $this->lastError = '';

        $primero = isset($ids[0]) ? (string) $ids[0] : '';
        if ($module === 'stic_Attendances' && $link === 'stic_attendances_stic_sessions') {
            $this->attSession[$id] = $primero;
        }
        if ($module === 'stic_Attendances' && $link === 'stic_attendances_stic_registrations') {
            $this->attReg[$id] = $primero;
        }
        if ($module === 'LIS_listas' && $link === 'lis_listas_stic_sessions') {
            $this->listas[$id]['__sesion'] = $primero;
        }
        if ($module === 'LIS_listas' && $link === 'lis_listas_ajmcm_grupos') {
            $this->listas[$id]['__grupo'] = $primero;
        }
        if ($module === 'stic_Registrations' && $link === 'stic_registrations_stic_events' && isset($this->regsCreadas[$id])) {
            $this->regsCreadas[$id]['event'] = $primero;
        }
        // La forma real: {created, failed, deleted}.
        return (object) array('created' => count((array) $ids), 'failed' => 0, 'deleted' => 0);
    }
}

/**
 * Las pantallas de Pasar Lista, ejecutadas de verdad contra un CRM falso.
 *
 * Por qué existe este test: las páginas del plugin son PHP suelto que se
 * incluye, no funciones, así que un `php -l` no dice nada y un error tonto
 * (índice que no existe, función mal escrita) solo aparece cuando un monitor
 * abre la pantalla el sábado. Aquí se ejecutan enteras y se exige que no emitan
 * ni un aviso.
 */
final class PasarListaRenderTest extends TestCase
{
    private $scp;

    protected function setUp(): void
    {
        // Un sábado a las 17:00, en mitad de la sesión: el caso normal.
        $GLOBALS['__stic_pl_now'] = mktime(17, 0, 0, 11, 15, 2025);
        $GLOBALS['__stic_transients'] = array();
        $GLOBALS['__stic_filters'] = array();
        $_SESSION = array(
            'scp_user_id' => 'm1',
            'scp_user_assigned_user_id' => 'deleg-castellon',
            'scp_user_contact_name' => 'David Soler',
        );
        $_REQUEST = array();
        $_POST = array();
        $this->scp = new FakeSCP();
        $GLOBALS['__stic_filters']['sticpa_pl_seguimientos_enabled'] = true;
        // El diario de guardados vive en wp_options y se arrastraría entre
        // pruebas.
        unset($GLOBALS['__stic_options']['sticpa_pl_save_log']);
        unset($_SERVER['REQUEST_METHOD']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__stic_pl_now']);
        unset($_SERVER['REQUEST_METHOD']);
        $_SESSION = array();
        $_REQUEST = array();
        $_POST = array();
    }

    /**
     * Ejecuta una página como lo hace el plugin: con $objSCP y $html en scope.
     * Cualquier aviso de PHP se convierte en fallo del test.
     */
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

    // ---- Home ------------------------------------------------------------

    /**
     * LA LISTA OLVIDADA DEL SÁBADO PASADO, en la portada (plan 042, PL-4).
     * En el doble, la sesión de hoy (s3) de C1 está pasada y las dos
     * anteriores (s1, s2) no tienen lista: el atajo dice «Revisar la lista» y,
     * hasta ahora, del hueco no se decía nada. Y sin llamadas nuevas: las
     * listas son las de la primera tanda.
     */
    public function test_home_avisa_de_las_listas_atrasadas_del_grupo_del_atajo()
    {
        $html = $this->render('single_stic_pasar_lista');

        $this->assertStringContainsString('Revisar la lista', $html);
        $this->assertStringContainsString('Te faltan 2 listas', $html);
        $this->assertStringContainsString('grupo=g1&sesion=s2', $html);
        $this->assertStringContainsString('grupo=g1&sesion=s1', $html);
        // La más reciente primero.
        $this->assertLessThan(strpos($html, 'grupo=g1&sesion=s1'), strpos($html, 'grupo=g1&sesion=s2'));
        // La de hoy no se repite como deuda: ya la enseña el atajo.
        $this->assertSame(1, substr_count($html, 'grupo=g1&sesion=s3'));
        $this->assertCount(7, $this->scp->calls);
    }

    public function test_home_pinta_el_atajo_de_tu_grupo()
    {
        $html = $this->render('single_stic_pasar_lista');

        $this->assertStringContainsString('pl-hero', $html);
        $this->assertStringContainsString('C1', $html);
        $this->assertStringContainsString('Los Peques', $html);
        // La lista de g1 ya está pasada en el doble, así que el atajo lo dice.
        $this->assertStringContainsString('Revisar la lista', $html);
        $this->assertStringContainsString('single_stic_pasar_lista_grupos', $html);
    }

    // ---- Árbol de grupos -------------------------------------------------

    /**
     * El atajo lleva las dos piezas que contestan "¿qué toca?": la pastilla con
     * el CUÁNDO en relativo y la cápsula de fecha del §11 del sistema de
     * diseño, que es cómo se dice un día en toda el área privada.
     */
    public function test_home_atajo_con_pastilla_y_capsula_de_fecha()
    {
        $html = $this->render('single_stic_pasar_lista');

        // La cápsula es el componente que ya existe, no otro inventado aquí.
        $this->assertStringContainsString('stic-cell-badge pl-hero-date', $html);
        $this->assertStringContainsString('<span class="stic-cell-badge-day">15</span>', $html);
        // En el doble la lista de g1 ya está pasada, así que la pastilla lo dice
        // y la línea de datos enseña el RESULTADO en vez de la hora: cuando ya
        // está hecha, lo que se quiere saber es cómo fue.
        $this->assertStringContainsString('<span class="pl-hero-when">Pasada</span>', $html);
        $this->assertStringContainsString('2 vinieron, 0 ausencias', $html);
        $this->assertStringContainsString('pl-hero--done', $html);
    }

    /**
     * «CHAVALINES», Y SIEMPRE CON SU UNIDAD (plan 043, fila 4; auditoría
     * PL-10 punto 5). Las pastillas de «Pasar lista de otro grupo» decían «9»
     * al lado de «1 gr.», y la diferencia solo estaba en un `title`, que en el
     * móvil no existe. En el doble, MIC y COM tienen recuento fresco y LC no.
     */
    public function test_portada_las_pastillas_dicen_chavalines_y_grupos()
    {
        $html = $this->render('single_stic_pasar_lista');

        $this->assertStringContainsString('<span class="pl-bucket-count">9 chavalines</span>', $html);
        $this->assertStringContainsString('<span class="pl-bucket-count">11 chavalines</span>', $html);
        $this->assertStringContainsString('<span class="pl-bucket-count pl-bucket-count--groups">1 grupo</span>', $html);
        $this->assertStringNotContainsString(' gr.', $html);
        $this->assertStringNotContainsString('participantes', $html);
    }

    /** Con la lista aún por pasar, el atajo cuenta la gente del grupo igual. */
    public function test_portada_el_atajo_cuenta_chavalines()
    {
        $this->scp->listas['l1'] = array('estado' => '');
        $html = $this->render('single_stic_pasar_lista');

        $this->assertStringNotContainsString('pl-hero--done', $html);
        $this->assertStringContainsString('16:30 – 18:00 · 3 chavalines', $html);
    }

    public function test_arbol_pone_tu_grupo_primero_y_agrupa_por_etapa()
    {
        $html = $this->render('single_stic_pasar_lista_grupos');

        // Tu grupo, con el filete de degradado, antes que cualquier etapa.
        $this->assertStringContainsString('pl-mine', $html);
        $this->assertLessThan(strpos($html, 'pl-etapa-title'), strpos($html, 'pl-mine'));
        // Iniciales del monitor conectado, sacadas de la sesión.
        $this->assertStringContainsString('>DS<', $html);
        // Las dos etapas con grupos.
        $this->assertStringContainsString('>MIC<', $html);
        $this->assertStringContainsString('>COM<', $html);
    }

    /** El grupo de otro curso no aparece: es el filtro de `cursos_c`. */
    /**
     * El árbol dice de qué grupo FALTA la lista, que es para lo que se abre. El
     * círculo sale de una consulta por etapa, no por grupo.
     */
    public function test_arbol_pinta_el_estado_de_la_ultima_lista()
    {
        $html = $this->render('single_stic_pasar_lista_grupos');

        $this->assertStringContainsString('pl-tree-legend', $html);
        $this->assertStringContainsString('Pendiente', $html);
        $this->assertStringContainsString('No hubo', $html);
        // g1 pasó la última (s3): círculo verde.
        $this->assertStringContainsString('pl-done pl-done--yes', $html);
    }

    /**
     * El árbol enseña TODOS los grupos de la delegación: con curso escolar
     * puesto y sin él.
     *
     * Antes había aquí un filtro que descartaba el grupo si su `cursos_c` no
     * contenía el año académico ("2025-2026"). Pero ese campo lleva el curso
     * ESCOLAR ("1º ESO"), así que el filtro escondía todos los grupos que lo
     * tuvieran puesto: en Castellón, 19 de 27. El registro del grupo no tiene
     * ningún campo con el año, así que no hay nada que filtrar aquí; el año lo
     * pone la vigencia de las relaciones de cada persona.
     */
    public function test_arbol_enseña_todos_los_grupos_de_la_delegacion()
    {
        $html = $this->render('single_stic_pasar_lista_grupos');

        $this->assertStringContainsString('C1', $html);
        $this->assertStringContainsString('C2', $html);
        $this->assertStringContainsString('M1', $html);
        // El que no tiene curso escolar puesto también sale.
        $this->assertStringContainsString('Ruah', $html);
    }

    /** Y el curso escolar se enseña como dato, que es para lo que sirve. */
    public function test_arbol_enseña_el_curso_escolar_del_grupo()
    {
        $html = $this->render('single_stic_pasar_lista_grupos');
        $this->assertStringContainsString('1 ESO', $html);
        $this->assertStringContainsString('5º Primaria', $html);
    }

    /** El nombre igual al código no se repite: "C2", no "C2 · C2". */
    public function test_arbol_no_repite_codigo_y_nombre()
    {
        $html = $this->render('single_stic_pasar_lista_grupos');
        $this->assertStringNotContainsString('C2</span><span class="pl-title-name">C2', $html);
    }

    /** El selector de sesión enseña el estado de cada lista. */
    public function test_selector_de_sesiones()
    {
        $_REQUEST = array('grupo' => 'g1', 'sesiones' => '1');
        $html = $this->render('single_stic_pasar_lista_grupos');

        // El historial de listas: el selector rápido de sesión vive ahora en la
        // cabecera de marcado (un <select> nativo); esta pantalla es la que
        // enseña el ESTADO de cada lista, que en un desplegable no cabe.
        $this->assertStringContainsString('Historial de listas', $html);
        // La lista de s3 está pasada con 2 y 0; las otras, sin pasar.
        $this->assertStringContainsString('2 vinieron', $html);
        $this->assertStringContainsString('Sin pasar', $html);
        // La sesión que aún no ha llegado (s4) no se ofrece.
        $this->assertStringNotContainsString('sesion=s4', $html);

        // ESTRUCTURA, no solo cadenas (plan 042, PL-8): la cabecera se cierra
        // antes de la lista. Faltaba un `</div>` y la lista salía metida en la
        // fila de la cabecera, estrujada a la derecha del título.
        $head = strpos($html, '<div class="pl-head">');
        $list = strpos($html, '<div class="pl-list">');
        $this->assertNotFalse($head);
        $this->assertNotFalse($list);
        $tramo = substr($html, $head, $list - $head);
        $this->assertSame(substr_count($tramo, '<div'), substr_count($tramo, '</div>'));
    }

    /** El desplegable de fechas dice el estado de cada lista, y marcar
     *  enlaza al historial (plan 042, PL-8). */
    public function test_el_desplegable_de_fechas_dice_el_estado_de_cada_lista()
    {
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertMatchesRegularExpression('/<option[^>]*sesion=s3[^>]*>3 · [^<]* · pasada<\/option>/u', $html);
        $this->assertMatchesRegularExpression('/<option[^>]*sesion=s2[^>]*>2 · [^<]* · falta<\/option>/u', $html);
        $this->assertStringContainsString('single_stic_pasar_lista_grupos&grupo=g1&sesiones=1', $html);
    }

    // ---- Marcar ----------------------------------------------------------

    public function test_marcar_pinta_la_lista_con_el_estado_del_crm()
    {
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString('data-pl-marcar', $html);
        // c1 viene con 'yes' del CRM; c2 sin marcar.
        $this->assertStringContainsString('data-state="yes" data-contact="c1"', $html);
        $this->assertStringContainsString('data-state="" data-contact="c2"', $html);
        // c3 es `grupo` (un +18 en su grupo de referencia): también es
        // participante de la lista, aunque no lleve "participante_mic_com".
        $this->assertStringContainsString('data-contact="c3"', $html);
        // El monitor sale en la cabecera, no en la lista de marcar.
        $this->assertStringContainsString('David Soler', $html);
        $this->assertStringNotContainsString('data-contact="m1"', $html);
        // La relación caducada no está.
        $this->assertStringNotContainsString('data-contact="c9"', $html);
    }

    /**
     * Con lector de pantalla cada fila dice su estado, y los contadores y el
     * aviso de la barra se anuncian (plan 042, PL-11). El `aria-label` de la
     * fila sustituía a todo su contenido: «Lucía, botón», marcada o no.
     */
    public function test_marcar_dice_el_estado_al_lector_de_pantalla()
    {
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertDoesNotMatchRegularExpression('/<button type="button" class="pl-row"[^>]*aria-label=/', $html);
        // c1 viene «vino» del CRM y c2 sin marcar.
        $this->assertMatchesRegularExpression('/data-contact="c1".*?<span class="sr-only" data-pl-sr-state>, Vino<\/span>/s', $html);
        $this->assertMatchesRegularExpression('/data-contact="c2".*?<span class="sr-only" data-pl-sr-state>, Sin marcar<\/span>/s', $html);
        $this->assertStringContainsString('<div class="pl-counts" aria-live="polite" aria-atomic="true">', $html);
        $this->assertStringContainsString('class="pl-status" data-pl-status role="status"', $html);
    }

    /**
     * «Han venido todos» marca en cascada, y cada fila tocaba la región viva
     * de los recuentos: el lector encolaba un recuento por chaval (revisión
     * 042). La región se lee entera (aria-atomic) y va ocupada mientras dura
     * la cascada, en las tres pantallas que la tienen.
     */
    public function test_los_recuentos_se_leen_una_vez_tras_la_cascada()
    {
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_pasar_lista_monitores');
        $this->assertStringContainsString('<div class="pl-counts" aria-live="polite" aria-atomic="true">', $html);
        $evento = file_get_contents(dirname(__DIR__) . '/pages/single_stic_pasar_lista_evento.php');
        $this->assertStringContainsString('<div class="pl-counts" aria-live="polite" aria-atomic="true">', $evento);

        $js = file_get_contents(dirname(__DIR__) . '/js/stic-pasar-lista.js');
        $ini = strpos($js, 'allBtn.addEventListener(');
        $this->assertNotFalse($ini);
        $all = substr($js, $ini, strpos($js, 'haptic(10);', $ini) - $ini);
        $this->assertStringContainsString("live.setAttribute('aria-busy', 'true');", $all);
        $this->assertStringContainsString("if (i === empty.length - 1 && live) { live.removeAttribute('aria-busy'); }", $all);
        $this->assertStringContainsString("if (REDUCED && live) { live.removeAttribute('aria-busy'); }", $all);
    }

    public function test_marcar_incluye_leyenda_gesto_largo_y_hoja()
    {
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_marcar');

        // Sin el aviso del gesto, parcial y justificada son invisibles. Ya no
        // es un chip con aspecto de botón (plan 042, PL-10): el anillo que
        // late es el icono de la nota, y la explicación sale una sola vez.
        $this->assertStringContainsString('Mantén pulsado', $html);
        $this->assertStringContainsString('pl-hold-ring', $html);
        $this->assertStringNotContainsString('pl-hold-hint', $html);
        $this->assertSame(1, substr_count($html, 'Mantén pulsado'));
        // La hoja, con los cuatro estados del CRM.
        $this->assertStringContainsString('data-pl-sheet', $html);
        foreach (array('yes', 'partial', 'no_justified', 'no_unjustified') as $key) {
            $this->assertStringContainsString('data-value="' . $key . '"', $html);
        }
    }

    /** Sin sesión en curso, la de hoy: y a las 17:00 no hay aviso ninguno. */
    public function test_marcar_en_plena_sesion_no_avisa_de_nada()
    {
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_marcar');
        $this->assertStringNotContainsString('aún no han llegado', $html);
    }

    /** Un sábado a las 10:00 sí avisa de que la sesión no ha empezado. */
    public function test_marcar_por_la_manana_avisa_de_que_no_ha_empezado()
    {
        $GLOBALS['__stic_pl_now'] = mktime(10, 0, 0, 11, 15, 2025);
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_marcar');
        $this->assertStringContainsString('aún no han llegado', $html);
        $this->assertStringContainsString('16:30', $html);
    }

    /**
     * La propiedad que importa del rendimiento: marcar NO hace una consulta por
     * participante. Si alguien añade un bucle con una llamada dentro, esto salta.
     *
     * Las asistencias se piden por SESIÓN: una para la sesión que se marca y
     * hasta `umbral` más hacia atrás para las ausencias seguidas. Ese techo es
     * el que se fija aquí, y lo importante es que no depende de cuánta gente
     * haya en el grupo — que es justo lo que el test de abajo comprueba.
     */
    public function test_marcar_no_consulta_una_vez_por_participante()
    {
        $_REQUEST = array('grupo' => 'g1');
        $this->render('single_stic_pasar_lista_marcar');

        // Las personas ya NO se piden por grupo: salen del mapa comun de la
        // delegacion, que es una sola llamada para las 28 filas del arbol.
        $porGrupo = array_filter($this->scp->calls, function ($c) {
            return $c === 'ajmcm_GRUPOS:ajmcm_grupos_stic_contacts_relationships';
        });
        $mapa = array_filter($this->scp->calls, function ($c) {
            return $c === 'getRecordsModule:stic_Contacts_Relationships';
        });
        $att = array_filter($this->scp->calls, function ($c) {
            return $c === 'stic_Sessions:stic_attendances_stic_sessions';
        });
        $this->assertCount(0, $porGrupo, 'ya no se pide una vez por grupo');
        $this->assertLessThanOrEqual(1, count($mapa), 'el mapa de relaciones se pide UNA vez');
        $this->assertLessThanOrEqual(
            1 + sticpa_pl_streak_threshold(),
            count($att),
            'las asistencias se piden por sesión, no por participante'
        );
    }


    /** Un grupo que no existe no pinta media pantalla: manda al árbol. */
    public function test_marcar_sin_grupo_valido_manda_al_arbol()
    {
        $_REQUEST = array('grupo' => 'no-existe');
        $html = $this->render('single_stic_pasar_lista_marcar');
        $this->assertStringContainsString('Ver los grupos', $html);
        $this->assertStringNotContainsString('data-pl-marcar', $html);
    }

    // ---- El selector de sesión: un <select> nativo ------------------------

    /**
     * En el móvil —el 99 % de los usos— el desplegable nativo es una rueda a
     * pulgar y se abre en la misma pantalla. Antes esto era un viaje al árbol
     * para volver con una fecha: tres toques de más cada sábado.
     */
    public function test_marcar_lleva_el_selector_de_sesion_nativo()
    {
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString('data-pl-session-jump', $html);
        // Cada opción es "número · fecha corta": el número es como se habla de
        // una sesión, la fecha es como se comprueba que es la buena.
        $this->assertStringContainsString('3 · 15 Nov', $html);
        $this->assertStringContainsString('1 · 1 Nov', $html);
        // El valor de la opción ES la url: elegir es ir.
        $this->assertStringContainsString('sesion=s2', $html);
        // La sesión que aún no ha llegado no se ofrece: no se pasa lista del futuro.
        $this->assertStringNotContainsString('sesion=s4', $html);
    }

    // ---- Guardado --------------------------------------------------------

    /**
     * El motivo de la hoja de estados va al campo `description` de la
     * asistencia, que es donde el CRM lo espera y donde se puede leer luego.
     */
    public function test_guardar_escribe_el_motivo_en_description()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'no_justified')),
            // JSON_UNESCAPED_UNICODE porque es lo que manda el navegador:
            // JSON.stringify deja los acentos tal cual, sin escapes \uXXXX.
            'pl_notes' => json_encode(array('c1' => 'Avisó la madre por la mañana'), JSON_UNESCAPED_UNICODE),
        );
        $this->render('single_stic_pasar_lista_marcar');

        $attWrites = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        }));
        $this->assertCount(1, $attWrites);
        $this->assertSame('Avisó la madre por la mañana', $attWrites[0]['data']['description']);
    }

    /**
     * Y si el motivo NO cambia, no se manda: repetirlo en cada guardado llena
     * el registro de auditoría del CRM de cambios que no son cambios.
     */
    public function test_guardar_no_reescribe_un_motivo_que_no_cambia()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'partial')),
            'pl_notes' => json_encode(array('c1' => '')),
        );
        $this->render('single_stic_pasar_lista_marcar');

        $attWrites = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        }));
        $this->assertCount(1, $attWrites);
        $this->assertArrayNotHasKey('description', $attWrites[0]['data']);
    }

    /**
     * BORRAR UN MOTIVO NO PUEDE ESCRIBIR DOS VECES.
     *
     * Es el caso que separaba la tanda de la escritura de verdad. Con un motivo
     * ya puesto en el CRM y el campo vacío en pantalla, la escritura manda
     * `description => ''` para borrarlo; si la tanda no lo mandaba también, los
     * dos payloads dejaban de ser el mismo, el memo no acertaba, y la misma
     * asistencia se escribía dos veces. El memo va por la FIRMA de la petición:
     * un campo de diferencia y no vale de nada.
     */
    public function test_borrar_un_motivo_no_duplica_la_escritura()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            /* c2 tiene «Se fue antes» en el CRM y aquí se ha borrado.
             * OJO CON LA FORMA: el navegador NO manda `c2 => ''`, manda un
             * `pl_notes` SIN c2 — `collectNotes()` solo mete las filas cuyo
             * motivo no está vacío. Probarlo con la cadena vacía dentro no
             * ejercita el caso real y deja pasar el fallo. */
            'pl_marks' => json_encode(array('c1' => 'partial', 'c2' => 'yes')),
            'pl_notes' => json_encode(array()),
        );
        $this->render('single_stic_pasar_lista_marcar');

        $attWrites = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        }));
        $this->assertCount(2, $attWrites, 'una escritura por persona, ni una más');

        // Y el borrado va de verdad.
        $porId = array();
        foreach ($attWrites as $w) {
            $porId[$w['data']['id']] = $w['data'];
        }
        $this->assertArrayHasKey('description', $porId['a2']);
        $this->assertSame('', $porId['a2']['description']);
    }

    /** Un motivo de un contacto que no es del grupo no se escribe. */
    public function test_guardar_ignora_motivos_de_fuera_del_grupo()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'partial')),
            'pl_notes' => json_encode(array('c99' => 'de otro grupo')),
        );
        $this->render('single_stic_pasar_lista_marcar');

        foreach ($this->scp->writes as $w) {
            if ($w['module'] === 'stic_Attendances') {
                $this->assertNotSame('de otro grupo', isset($w['data']['description']) ? $w['data']['description'] : null);
            }
        }
    }



    // ---- EL bug: la orden de guardar tiene que llegar --------------------

    /**
     * LA REGRESIÓN QUE IMPORTA. «Pasar lista» no pasaba lista desde el primer
     * día por esto: el JS deshabilitaba el botón de enviar DENTRO del manejador
     * de `submit`, y un control deshabilitado no se serializa. `pl_action` no
     * salía del navegador, PHP se saltaba el guardado entero y la pantalla no
     * decía ni una palabra. Cero rastro en el CRM.
     *
     * El arreglo de fondo está en el JS (no deshabilitar hasta el tic
     * siguiente), pero eso ningún test de PHP lo puede ver. Lo que sí se puede
     * exigir es el cinturón: que la acción viaje también en un campo oculto,
     * que no depende de ningún botón.
     */
    public function test_el_formulario_manda_la_accion_en_un_campo_oculto()
    {
        // s2: una sesión SIN lista. En una ya pasada (s3) «Sin registro» no se
        // pinta (plan 042, PL-1), y aquí hacen falta los dos botones.
        $_REQUEST = array('grupo' => 'g1', 'sesion' => 's2');
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString(
            '<input type="hidden" name="pl_action" value="save" data-pl-action>',
            $html
        );
        // Y los botones siguen llevándola: sin JS son los que distinguen
        // guardar de «sin registro».
        $this->assertStringContainsString('name="pl_action" value="skip"', $html);
        $this->assertStringContainsString('name="pl_action" value="save"', $html);
    }

    /** La misma garantía en la pantalla de monitores. */
    public function test_monitores_tambien_manda_la_accion_en_un_campo_oculto()
    {
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringContainsString(
            '<input type="hidden" name="pl_action" value="save" data-pl-action>',
            $html
        );
    }

    /**
     * Y si aun así llega un POST sin acción, NO se traga en silencio: se dice y
     * se apunta. Es la diferencia entre «no se guarda y no sé por qué» y un
     * diagnóstico de treinta segundos.
     */
    public function test_un_post_sin_accion_no_se_traga_el_guardado()
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'yes')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString('llegó sin la orden de guardar', $html);
        $this->assertStringNotContainsString('Lista guardada', $html);
        $this->assertSame(array(), $this->scp->writes);

        $log = sticpa_pl_save_log();
        $this->assertNotEmpty($log);
        $this->assertSame('post_sin_accion', $log[0]['motivo']);
        // Con el tamaño de lo que sí llegó: prueba de que el POST no venía vacío.
        $this->assertGreaterThan(0, $log[0]['marcas_post']);
    }

    // ---- «Lista guardada» solo si es verdad ------------------------------

    /** Un guardado bueno deja la señal que el JS necesita para tirar el borrador. */
    public function test_un_guardado_bueno_marca_la_senal_para_el_borrador()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'yes')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString('Lista guardada', $html);
        $this->assertStringContainsString('data-pl-saved-ok', $html);

        $log = sticpa_pl_save_log();
        $this->assertSame('ok', $log[0]['motivo']);
        $this->assertSame(1, $log[0]['saved']);
        $this->assertSame(0, $log[0]['failed']);
    }

    /**
     * EL RESULTADO SE DICE EN LA BARRA, encima del botón, y no arriba en letra
     * pequeña mientras abajo seguía «Guardar lista» (plan 042, PL-5). Con el
     * guardado confirmado el botón pasa a «Guardada ✓», secundario.
     */
    public function test_el_resultado_del_guardado_sale_en_la_barra()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'yes')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertMatchesRegularExpression(
            '/<p class="pl-status" data-pl-status role="status" data-kind="ok" data-pl-server>.*Lista guardada · \d+ vin/sU',
            $html
        );
        $this->assertStringNotContainsString('pl-notice--ok', $html);
        $this->assertMatchesRegularExpression('/class="pl-save is-saved"/', $html);
        // La barra va DESPUÉS de la lista: es lo último del formulario.
        $this->assertGreaterThan(strpos($html, 'class="pl-list"'), strpos($html, 'Lista guardada'));
    }

    /** Y el fallo, arriba en su tarjeta y también en la barra. */
    public function test_el_fallo_del_guardado_sale_en_tarjeta_y_en_la_barra()
    {
        $this->scp->failWrites = array('stic_Attendances');
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'partial')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString('stic-alert stic-alert--danger', $html);
        $this->assertStringContainsString('data-kind="error"', $html);
        $this->assertStringNotContainsString('is-saved', $html);
        // El recuento ya no se repite en el aviso: baja al detalle.
        $this->assertStringContainsString('<code>recuento</code>', $html);
    }

    /**
     * Si el CRM rechaza la LISTA, la pantalla no puede felicitar. Este era el
     * agujero: el fallo de la lista no se contaba en `failed`, así que decía
     * «Lista guardada» con el CRM sin lista.
     */
    public function test_si_el_crm_rechaza_la_lista_no_se_dice_guardada()
    {
        $this->scp->failWrites = array('LIS_listas');
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'yes')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringNotContainsString('Lista guardada', $html);
        $this->assertStringNotContainsString('data-pl-saved-ok', $html);
        $this->assertStringContainsString('no se ha guardado del todo', mb_strtolower($html));

        // Y el motivo del CRM queda apuntado, con el paso exacto.
        $log = sticpa_pl_save_log();
        $pasos = array_column($log[0]['errores'], 'paso');
        $this->assertContains('lista_actualizar', $pasos);
        $this->assertStringContainsString('Access Denied', $log[0]['errores'][0]['error']);
    }

    /** Si rechaza las ASISTENCIAS, tampoco. */
    public function test_si_el_crm_rechaza_las_asistencias_no_se_dice_guardada()
    {
        $this->scp->failWrites = array('stic_Attendances');
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'partial')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringNotContainsString('Lista guardada', $html);
        $log = sticpa_pl_save_log();
        $this->assertContains('asistencia_actualizar', array_column($log[0]['errores'], 'paso'));
    }

    /**
     * Una asistencia CREADA a la que le falla el enlace queda huérfana: el CRM
     * no la cuenta en el porcentaje. Antes se lanzaba el enlace y nadie miraba
     * el resultado.
     */
    /**
     * GUARDAR NO PUEDE SER UNA ESCRITURA DETRÁS DE OTRA.
     *
     * Un C1 de doce eran doce `set_entry` en fila con el monitor mirando la
     * rueda: en móvil, seis segundos largos por pulsar Guardar. Son doce filas
     * distintas de la misma tabla, independientes entre sí, así que salen en
     * UNA tanda. Se escriben las mismas doce veces; lo que cambia es que no se
     * esperan una a otra.
     */
    public function test_guardar_manda_las_asistencias_en_una_tanda()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'partial', 'c2' => 'no_unjustified')),
        );
        $this->render('single_stic_pasar_lista_marcar');

        // Las dos asistencias, escritas una vez cada una.
        $att = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        }));
        $this->assertCount(2, $att);

        // Y las dos en la MISMA tanda: alguna de las tandas lleva 2 peticiones.
        $this->assertContains(2, $this->scp->batches, 'las asistencias no van juntas');
    }

    /**
     * LAS ALTAS VAN EN LOTES (27/09/2026). Tres monitores sin asistencia: sus
     * tres asistencias y sus inscripciones salen como `set_entries`, no como
     * una `set_entry` por fila, y se guarda bien.
     */
    public function test_las_altas_van_en_set_entries()
    {
        $this->scp->coordEtapa = '';
        $this->scp->monitorSinInscripcion = true;
        $_REQUEST = array('reunion' => '1', 'sesion' => 'ru2');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            // m9 no tiene grupo de Pasar Lista: sale con «-» y sin marca no se escribe
            // (31/10/2026, también en reuniones). Se marca para que sean tres altas.
            'pl_marks' => json_encode(array('m9' => 'yes')),
        );
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringContainsString('data-pl-saved-ok', $html);
        $this->assertContains('set_entries:stic_Attendances', $this->scp->calls);
        $this->assertContains('set_entries:stic_Registrations', $this->scp->calls);
        $this->assertNotContains('set_entry:stic_Attendances', $this->scp->calls);
        $altas = array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances' && !isset($w['data']['id']);
        });
        $this->assertCount(3, $altas, 'una asistencia por monitor, ni una más');
        $this->assertSame(array(), $this->scp->escriturasSueltas);
    }

    /** Si el CRM no conoce `set_entries` (error sin ids), se hace una a una, sin duplicar. */
    public function test_sin_set_entries_se_hace_una_a_una()
    {
        $this->scp->coordEtapa = '';
        $this->scp->monitorSinInscripcion = true;
        $this->scp->setEntries = 'no_soportado';
        $_REQUEST = array('reunion' => '1', 'sesion' => 'ru2');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            // m9 no tiene grupo de Pasar Lista: sale con «-» y sin marca no se escribe
            // (31/10/2026, también en reuniones). Se marca para que sean tres altas.
            'pl_marks' => json_encode(array('m9' => 'yes')),
        );
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringContainsString('data-pl-saved-ok', $html);
        $altas = array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances' && !isset($w['data']['id']);
        });
        $this->assertCount(3, $altas);
        // Y la lista, que viajaba con los lotes, UNA sola vez en el respaldo.
        $listas = array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'LIS_listas' && !isset($w['data']['id']);
        });
        $this->assertCount(1, $listas, 'la lista no se crea dos veces');
    }

    /**
     * Si la respuesta se PIERDE (timeout), no se reintenta: el CRM puede haberlo
     * escrito ya, y reintentar duplicaría. Se dice que no ha quedado guardado.
     */
    public function test_set_entries_sin_respuesta_no_duplica()
    {
        $this->scp->coordEtapa = '';
        $this->scp->monitorSinInscripcion = true;
        $this->scp->setEntries = 'sin_respuesta';
        $_REQUEST = array('reunion' => '1', 'sesion' => 'ru2');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array()),
        );
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringNotContainsString('data-pl-saved-ok', $html);
        $personas = array();
        foreach ($this->scp->writes as $w) {
            if ($w['module'] === 'stic_Registrations') {
                $personas[] = $w['data']['stic_registrations_contactscontacts_ida'];
            }
        }
        $this->assertNotEmpty($personas);
        $this->assertSame(count($personas), count(array_unique($personas)), 'cada inscripción una sola vez');
    }

    /** Con ids de menos no se adivina cuál es cuál: esas filas fallan, sin reintentar. */
    public function test_set_entries_con_ids_de_menos_no_adivina()
    {
        $this->scp->coordEtapa = '';
        $this->scp->setEntries = 'ids_incompletos';
        $_REQUEST = array('reunion' => '1', 'sesion' => 'ru2');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array()),
        );
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringNotContainsString('data-pl-saved-ok', $html);
        $altas = array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances' && !isset($w['data']['id']);
        });
        $this->assertLessThanOrEqual(3, count($altas), 'nada escrito dos veces');
    }

    /**
     * EL REFUERZO SOLO CUANDO HACE FALTA. Si el campo plano ha atado la
     * asistencia y la inscripción nuevas —lo normal—, una lectura por id lo
     * comprueba y no sale ni un `set_relationship`: eran dos por asistencia y
     * guardar una reunión de catorce tardaba 15-20 s (26/09/2026).
     */
    public function test_sin_refuerzo_si_el_campo_plano_ya_ata()
    {
        $this->scp->coordEtapa = '';
        $this->scp->monitorSinInscripcion = true;
        $_REQUEST = array('reunion' => '1', 'sesion' => 'ru2');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array()),
        );
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringContainsString('data-pl-saved-ok', $html);
        $refuerzos = array_filter($this->scp->relationships, function ($r) {
            return in_array($r['module'], array('stic_Attendances', 'stic_Registrations'), true);
        });
        $this->assertCount(0, $refuerzos, 'el campo plano ya ata: no hace falta reforzar');
    }

    /** …y si NO ata, se refuerza lo que falta y el guardado sale bien igual. */
    public function test_refuerzo_si_el_campo_plano_no_ata()
    {
        $this->scp->coordEtapa = '';
        $this->scp->monitorSinInscripcion = true;
        $this->scp->planosNoAtan = true;
        $_REQUEST = array('reunion' => '1', 'sesion' => 'ru2');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array()),
        );
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringContainsString('data-pl-saved-ok', $html);
        $links = array_count_values(array_map(function ($r) {
            return $r['module'] . ':' . $r['link'];
        }, $this->scp->relationships));
        $this->assertGreaterThan(0, isset($links['stic_Attendances:stic_attendances_stic_sessions']) ? $links['stic_Attendances:stic_attendances_stic_sessions'] : 0);
        $this->assertGreaterThan(0, isset($links['stic_Attendances:stic_attendances_stic_registrations']) ? $links['stic_Attendances:stic_attendances_stic_registrations'] : 0);
        $this->assertGreaterThan(0, isset($links['stic_Registrations:stic_registrations_stic_events']) ? $links['stic_Registrations:stic_registrations_stic_events'] : 0);
    }

    /**
     * SI NO SE PUEDE ATAR LA ASISTENCIA, NO SE ESCRIBE.
     *
     * Antes se creaba igual y se apuntaba el fallo del enlace. Esa asistencia
     * huérfana es la que llenó el CRM de «Unknown - Unknown»: sin inscripción
     * detrás no tiene nombre, no la cuenta el CRM y —lo grave— no se puede
     * volver a encontrar, así que el guardado siguiente creaba OTRA. Escribir
     * basura irrecuperable es peor que no escribir: no se nota.
     */
    public function test_una_relacion_fallida_cuenta_como_fallo()
    {
        // Una instancia que no ata el campo plano Y en la que el refuerzo
        // falla: es el único caso en que el enlace no se puede hacer. Si el
        // campo plano ata, el refuerzo ni se intenta.
        $this->scp->planosNoAtan = true;
        $this->scp->failRelationships = true;
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            // c3 no tiene asistencia previa ni inscripción: es el camino de CREAR.
            'pl_marks' => json_encode(array('c3' => 'yes')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringNotContainsString('Lista guardada', $html);
        $log = sticpa_pl_save_log();
        $pasos = array_column($log[0]['errores'], 'paso');
        $this->assertContains('sin_inscripcion', $pasos);

        // Y NINGUNA asistencia escrita: ni una huérfana.
        $att = array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        });
        $this->assertCount(0, $att, 'no se escribe una asistencia que no se puede atar');
    }

    /**
     * Una asistencia nueva nace con TODO lo que necesita para existir: los dos
     * enlaces en el propio registro (el CRM compone el nombre al guardar, así
     * que llegar tarde con los enlaces deja «Unknown - Unknown» para siempre) y
     * la fecha de la sesión, que es la columna por la que se consulta.
     */
    public function test_una_asistencia_nueva_nace_atada_y_con_fecha()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c3' => 'yes')),
        );
        $this->render('single_stic_pasar_lista_marcar');

        $att = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances' && !isset($w['data']['id']);
        }));
        $this->assertCount(1, $att);
        $d = $att[0]['data'];
        $this->assertNotSame('', $d['stic_attendances_stic_sessionsstic_sessions_ida']);
        $this->assertNotSame('', $d['stic_attendances_stic_registrationsstic_registrations_ida']);
        $this->assertArrayHasKey('start_date', $d);
        // `end_date` NO existe en stic_Attendances: la API contesta 400 si se
        // manda (verificado contra el CRM).
        $this->assertArrayNotHasKey('end_date', $d);
    }

    /**
     * A quien no está inscrito se le crea la inscripción, que es de donde
     * cuelga la asistencia. Es el caso NORMAL en monitores, no la excepción.
     */
    public function test_a_quien_no_esta_inscrito_se_le_crea_la_inscripcion()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c3' => 'yes')),
        );
        $this->render('single_stic_pasar_lista_marcar');

        $regs = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Registrations';
        }));
        $this->assertCount(1, $regs);
        $this->assertSame('c3', $regs[0]['data']['stic_registrations_contactscontacts_ida']);
    }

    /**
     * El caso traicionero: el CRM acepta la escritura y al releer no está el
     * dato. Sin relectura eso se cuenta como éxito y la pantalla felicita.
     */
    public function test_si_al_releer_no_esta_no_se_dice_guardada()
    {
        // Falta el estado de quien se marcó: no está guardado.
        $problemas = sticpa_pl_check_saved(
            array('c1' => 'yes'),
            array('id' => 'l1', 'estado' => 'pasada'),
            array('c1' => array('id' => 'a1', 'status' => '')),
            false
        );
        $this->assertNotEmpty($problemas);
        $this->assertStringContainsString('no ha quedado guardada', $problemas[0]);

        // Con todo en su sitio, ni un problema.
        $this->assertSame(array(), sticpa_pl_check_saved(
            array('c1' => 'yes'),
            array('id' => 'l1', 'estado' => 'pasada'),
            array('c1' => array('id' => 'a1', 'status' => 'yes')),
            false
        ));

        // Una lista que no aparece al releer también lo es.
        $this->assertNotEmpty(sticpa_pl_check_saved(array(), null, array(), false));

        // Y en «sin registro» se comprueba el estado de la lista, no las marcas.
        $this->assertSame(array(), sticpa_pl_check_saved(
            array(),
            array('id' => 'l1', 'estado' => 'omitida'),
            array(),
            true
        ));
        $this->assertNotEmpty(sticpa_pl_check_saved(
            array(),
            array('id' => 'l1', 'estado' => 'pasada'),
            array(),
            true
        ));
    }

    // ---- El diario de intentos -------------------------------------------

    /**
     * LA COLA DEL MÓVIL TIENE DE QUÉ AGARRARSE (plan 042, PL-9): la respuesta
     * a un nonce caducado lleva la señal y un nonce NUEVO de esta sesión (con
     * eso el JS reintenta una vez), la pantalla dice qué lista es para el aviso
     * de fuera, y la portada y el árbol tienen el hueco de ese aviso.
     */
    public function test_la_cola_del_movil_puede_reintentar_y_avisar()
    {
        $_REQUEST = array('grupo' => 'g1', 'sesion' => 's2');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => 'caducado',
            'pl_marks' => json_encode(array('c1' => 'yes')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');
        $this->assertStringContainsString('data-pl-nonce-expired', $html);
        $this->assertMatchesRegularExpression('/name="pl_nonce" value="[^"]+"/', $html);
        $this->assertMatchesRegularExpression('/data-queue-label="C1 · [^"]+"/u', $html);
        $this->assertSame(array(), $this->scp->writes);

        $_POST = array();
        $_REQUEST = array();
        foreach (array('single_stic_pasar_lista', 'single_stic_pasar_lista_grupos') as $page) {
            $html = $this->render($page);
            $this->assertMatchesRegularExpression('/<div class="pl-status pl-queue-notice" data-pl-queue-notice role="status" hidden/', $html, $page);
        }
    }

    /**
     * EL REINTENTO CON NONCE NUEVO TIENE LÍMITE (revisión 042). El nonce es el
     * mismo para todo el que entra en el área, así que el caducado era lo único
     * que paraba una entrada vieja de la cola: sin límite, una lista atascada
     * de hace semanas pisaba en el CRM la que se había vuelto a guardar. Solo
     * se reintenta la entrada reciente y no atascada.
     */
    public function test_la_cola_solo_reintenta_con_nonce_nuevo_lo_reciente()
    {
        $js = file_get_contents(dirname(__DIR__) . '/js/stic-pasar-lista.js');
        $ini = strpos($js, 'function queueFlush(');
        $this->assertNotFalse($ini);
        $flush = substr($js, $ini, strpos($js, 'function queueNotice(') - $ini);

        $this->assertMatchesRegularExpression('/var QUEUE_FRESH_MS = 72 \* 3600 \* 1000;/', $js);
        $this->assertMatchesRegularExpression(
            '/var retry = nonce && \(entry\.tries \|\| 0\) < QUEUE_MAX_TRIES\s*&& entry\.ts && \(Date\.now\(\) - entry\.ts\) < QUEUE_FRESH_MS;\s*return retry \? post\(entry, nonce\) : html;/',
            $flush
        );
        $this->assertStringNotContainsString('return nonce ? post(entry, nonce) : html;', $flush);
        $this->assertStringNotContainsString('misma sesión, así que no afloja', $flush);
    }

    /**
     * Un guardado confirmado (o apuntado en la cola del servidor) se lleva de la cola la entrada de ESA lista
     * (revisión 042): antes solo tiraba el borrador, y la entrada vieja de la
     * misma sesión y grupo se enviaba después y pisaba lo recién guardado. Y
     * lo hace antes de showConnectivity(), que es quien vacía la cola.
     */
    public function test_el_guardado_confirmado_saca_su_lista_de_la_cola()
    {
        $js = file_get_contents(dirname(__DIR__) . '/js/stic-pasar-lista.js');
        $this->assertMatchesRegularExpression(
            "/if \\(root\\.hasAttribute\\('data-pl-saved-ok'\\) \\|\\| root\\.hasAttribute\\('data-pl-enviado'\\)\\) \\{\\s*lsDel\\(draftKey\\);\\s*queueRemove\\(\\{ session: sessionId, group: groupId \\}\\);\\s*\\}\\s*restoreDraft\\(\\);\\s*showConnectivity\\(\\);/",
            $js
        );
    }

    /**
     * Un borrador olvidado no tapa lo que guardó otra persona (24/12/2026): va
     * con su punto de partida, y en la barra hay cómo descartarlo.
     */
    public function test_el_borrador_lleva_su_base_y_se_puede_descartar()
    {
        $js = file_get_contents(dirname(__DIR__) . '/js/stic-pasar-lista.js');
        $this->assertStringContainsString('base: { marks: serverMarks, notes: serverNotes },', $js);
        $this->assertStringContainsString('if (mine === was && why === wasWhy) { return; }', $js);
        foreach (array(sticpa_pl_savebar_status_html(null, false, ''), sticpa_pl_savebar_status_html(array(), true, 'ok'), sticpa_pl_savebar_status_html(array(), false, '')) as $html) {
            $this->assertStringContainsString('data-pl-discard hidden', $html);
        }
    }

    /**
     * El aviso del servidor («Lista guardada · …» o el fallo) vuelve cuando
     * vuelve la cobertura (revisión 042): un corte de un segundo lo cambiaba
     * por «Sin cobertura» y ahí se quedaba, con red. Se repinta tal cual llegó,
     * con su icono, y solo mientras no se haya tocado nada.
     */
    public function test_el_aviso_del_servidor_vuelve_tras_un_corte()
    {
        $js = file_get_contents(dirname(__DIR__) . '/js/stic-pasar-lista.js');
        $this->assertStringContainsString("var serverHtml = serverSaid ? status.innerHTML : '';", $js);
        $ini = strpos($js, 'function showConnectivity()');
        $this->assertNotFalse($ini);
        $show = substr($js, $ini, strpos($js, "window.addEventListener('online', showConnectivity);") - $ini);
        $this->assertMatchesRegularExpression(
            '/\} else if \(serverSaid\) \{\s*status\.innerHTML = serverHtml;\s*status\.setAttribute\(\'data-kind\', serverKind\);\s*status\.hidden = false;\s*\} else \{\s*hush\(\);\s*\}/',
            $show
        );
    }

    /**
     * COO-5, revisión 042. En la columna de 340 px de la ficha del monitor,
     * el resumen de un plegable («Premonitores I · …») iba pegado al rótulo,
     * porque `margin-left: auto` vale 0 cuando no cabe, y su segunda línea
     * salía a la izquierda. Hueco mínimo y alineado a la derecha.
     */
    public function test_la_cuenta_del_plegable_no_va_pegada_al_rotulo()
    {
        $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(dirname(__DIR__) . '/css/pasar-lista.css'));
        $this->assertMatchesRegularExpression('/(^|\})\s*\.pl-fold-count \{[^}]*padding-left: 0\.75rem;[^}]*text-align: right;[^}]*\}/', $css);
    }

    /** Un nonce caducado no escribe nada, y eso también se apunta. */
    public function test_el_diario_apunta_el_nonce_caducado()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => 'no-vale',
            'pl_marks' => json_encode(array('c1' => 'yes')),
        );
        $this->render('single_stic_pasar_lista_marcar');

        $log = sticpa_pl_save_log();
        $this->assertSame('nonce', $log[0]['motivo']);
        $this->assertSame(array(), $this->scp->writes);
    }

    /**
     * «Sin marcas» se apunta con el tamaño del campo crudo: es lo que distingue
     * «no marcó a nadie» de «las marcas llegaron y el filtrado se las comió»,
     * que son dos bugs distintos y desde fuera se ven igual.
     */
    public function test_el_diario_distingue_sin_marcas_de_filtrado()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            // Marcas de gente que no es del grupo: llegan y el filtrado las tira.
            'pl_marks' => json_encode(array('c99' => 'yes')),
        );
        $this->render('single_stic_pasar_lista_marcar');

        $log = sticpa_pl_save_log();
        $this->assertSame('sin_marcas', $log[0]['motivo']);
        $this->assertGreaterThan(0, $log[0]['marcas_post']);
        $this->assertSame(0, $log[0]['marcas_usadas']);
    }

    // ---- El tipo de lista -----------------------------------------------

    /** `ajmcm_tipo_c` es REQUERIDO en el CRM: se manda, no se deja al defecto. */
    public function test_la_lista_lleva_el_tipo_participantes()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'yes')),
        );
        $this->render('single_stic_pasar_lista_marcar');

        $listWrites = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'LIS_listas';
        }));
        $this->assertSame('participantes', $listWrites[0]['data']['ajmcm_tipo_c']);
    }

    /**
     * Una lista de MONITORES vive en la misma sesión que la del grupo (para eso
     * está `ajmcm_tipo_c`). No puede colarse como la lista del grupo: diría que
     * el grupo tiene la lista pasada cuando no la tiene.
     */
    public function test_una_lista_de_monitores_no_se_toma_por_la_del_grupo()
    {
        $id = $this->scp->set_entry('LIS_listas', array(
            'estado' => 'pasada', 'ajmcm_tipo_c' => 'monitores',
            'n_asistieron' => 3, 'n_faltaron' => 0,
        ));
        $this->scp->set_relationship('LIS_listas', $id, 'lis_listas_stic_sessions', array('s2'));
        $this->scp->set_relationship('LIS_listas', $id, 'lis_listas_ajmcm_grupos', array('g1'));

        $this->assertNull(sticpa_pl_lista($this->scp, 's2', 'g1'));
        // Y la de participantes de siempre sigue encontrándose.
        $this->assertNotNull(sticpa_pl_lista($this->scp, 's3', 'g1'));

        // Pero SÍ se encuentra en su propio índice, que es de donde la lee
        // coordinación para no duplicarla al volver a guardar.
        $monitores = sticpa_pl_all_listas_monitores($this->scp);
        $this->assertArrayHasKey('s2', $monitores);
        $this->assertSame($id, $monitores['s2']['id']);
        $this->assertSame(3, $monitores['s2']['n_asistieron']);
    }

    // ---- Caché: un vacío no vale doce horas ------------------------------

    /**
     * Un resultado VACÍO puede ser «no hay nada» o «el CRM no ha contestado», y
     * se guardaban igual: 12 horas. Un hipo del CRM dejaba el grupo «sin
     * participantes» hasta la madrugada — y el mapa de inscripciones vacío, que
     * es lo que impide escribir cualquier asistencia.
     */
    public function test_una_coleccion_vacia_caduca_enseguida()
    {
        $largo = sticpa_pl_ttl_structure();
        sticpa_pl_cache_put('k_vacia', array(), $largo);
        sticpa_pl_cache_put('k_llena', array('algo'), $largo);

        $expiraVacia = $GLOBALS['__stic_transients']['k_vacia']['expires'];
        $expiraLlena = $GLOBALS['__stic_transients']['k_llena']['expires'];
        $this->assertLessThan($expiraLlena, $expiraVacia);
        $this->assertLessThanOrEqual(
            stic_test_now() + sticpa_pl_ttl_empty(),
            $expiraVacia
        );
        // Y lo lleno conserva su TTL completo.
        $this->assertSame(stic_test_now() + $largo, $expiraLlena);
    }

    public function test_guardar_escribe_asistencias_y_la_lista()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'partial', 'c2' => 'no_unjustified')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString('Lista guardada', $html);

        $attWrites = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        }));
        $this->assertCount(2, $attWrites);
        $this->assertSame('partial', $attWrites[0]['data']['status']);
        $this->assertSame('a1', $attWrites[0]['data']['id']);
        $this->assertSame('no_unjustified', $attWrites[1]['data']['status']);

        $listWrites = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'LIS_listas';
        }));
        $this->assertCount(1, $listWrites);
        $this->assertSame('pasada', $listWrites[0]['data']['estado']);
        $this->assertSame(1, $listWrites[0]['data']['n_asistieron']);
        $this->assertSame(1, $listWrites[0]['data']['n_faltaron']);
        // Ya existía: se actualiza, no se duplica.
        $this->assertSame('l1', $listWrites[0]['data']['id']);
    }

    /**
     * Sin marcar NO se escribe. Es la propiedad importante: un hueco en los
     * datos no es una falta, y escribirlo pondría una ausencia falsa en el
     * porcentaje que ve la familia.
     */
    public function test_guardar_no_escribe_los_sin_marcar()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'partial', 'c2' => '')),
        );
        $this->render('single_stic_pasar_lista_marcar');

        $attWrites = array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        });
        $this->assertCount(1, $attWrites);
    }

    /** Lo que venga del navegador no manda: ni personas de fuera ni estados raros. */
    public function test_guardar_ignora_contactos_ajenos_y_estados_inventados()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array(
                'c1' => 'partial',
                'c-de-otra-delegacion' => 'yes',
                'c2' => 'zzz_valor_inventado',
            )),
        );
        $this->render('single_stic_pasar_lista_marcar');

        $attWrites = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        }));
        $this->assertCount(1, $attWrites);
        $this->assertSame('a1', $attWrites[0]['data']['id']);
    }

    /**
     * LO QUE NO CAMBIA NO SE ESCRIBE. c1 ya está «vino» en el CRM: volver a
     * guardarlo así no manda nada, y c2 (que cambia) sí. Antes se reescribían
     * todas: con treinta monitores, ocho esperas para corregir una (27/09/2026).
     */
    public function test_guardar_no_reescribe_lo_que_no_cambia()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'yes', 'c2' => 'no_unjustified')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString('Lista guardada', $html);
        $att = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        }));
        $this->assertCount(1, $att);
        $this->assertSame('a2', $att[0]['data']['id']);
    }

    /** Sin nonce válido no se escribe NADA. */
    public function test_guardar_sin_nonce_no_escribe()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => 'falso',
            'pl_marks' => json_encode(array('c1' => 'yes')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString('caducado', $html);
        $this->assertSame(array(), $this->scp->writes);
    }

    /**
     * «Sin registro» está a un roce de tirar las marcas: no escribe ninguna
     * asistencia y el JS borra el borrador al ver el guardado confirmado.
     * Por eso pide confirmación SIEMPRE (con un texto para cuando ya hay
     * marcas), y en una lista ya pasada no se ofrece: la reescribía como
     * «No hubo» con 0/0 (plan 042, PL-1).
     */
    public function test_sin_registro_pide_confirmacion_y_no_sale_en_una_lista_pasada()
    {
        $_REQUEST = array('grupo' => 'g1', 'sesion' => 's2');
        $html = $this->render('single_stic_pasar_lista_marcar');
        $this->assertMatchesRegularExpression('/<button[^>]*value="skip"[^>]*data-pl-confirm="[^"]+"/', $html);
        $this->assertMatchesRegularExpression('/<button[^>]*value="skip"[^>]*data-confirm-marks="[^"]+"/', $html);
        // Arriba, antes de la lista: se decide antes de marcar, no al lado de
        // «Guardar».
        $this->assertLessThan(strpos($html, 'class="pl-list"'), strpos($html, 'value="skip"'));
        $this->assertLessThan(strpos($html, 'data-pl-all-present'), strpos($html, 'value="skip"'));

        // s3 es la lista PASADA de g1.
        $_REQUEST = array('grupo' => 'g1', 'sesion' => 's3');
        $html = $this->render('single_stic_pasar_lista_marcar');
        $this->assertStringContainsString('Esta lista ya está pasada', $html);
        $this->assertStringNotContainsString('value="skip"', $html);
    }

    /** "Sin registro" marca la lista como omitida y no toca las asistencias. */
    public function test_sin_registro_no_escribe_asistencias()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'skip',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'yes', 'c2' => 'yes')),
        );
        $this->render('single_stic_pasar_lista_marcar');

        $attWrites = array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        });
        $this->assertCount(0, $attWrites);

        $listWrites = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'LIS_listas';
        }));
        $this->assertSame('omitida', $listWrites[0]['data']['estado']);
    }

    // ---- La etapa del evento --------------------------------------------

    // ---- Ficha ----------------------------------------------------------

    /**
     * Volver de una ficha a la lista vuelve a LA MISMA FECHA, también después
     * de pasar de ficha con el paginador (plan 042, PL-13). Antes la flecha
     * iba sin sesión y marcar elegía la de hoy.
     */
    public function test_la_vuelta_de_la_ficha_conserva_la_sesion()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1', 'sesion' => 's1');
        $html = $this->render('single_stic_pasar_lista_ficha');
        $this->assertMatchesRegularExpression(
            '/class="pl-back" href="\?internalpage=single_stic_pasar_lista_marcar&(amp;)?grupo=g1&(amp;)?sesion=s1"/',
            $html
        );
        // El paginador NO arrastra la sesión (un aviso de la ficha siguiente
        // no es de ese sábado), solo la vuelta.
        $this->assertDoesNotMatchRegularExpression('/single_stic_pasar_lista_ficha[^"]*[&;]sesion=s1/', $html);
        $this->assertMatchesRegularExpression('/single_stic_pasar_lista_ficha[^"]*vsesion=s1/', $html);

        // Desde la ficha siguiente, la flecha sigue volviendo a s1.
        $_REQUEST = array('participante' => 'c2', 'grupo' => 'g1', 'vsesion' => 's1');
        $html = $this->render('single_stic_pasar_lista_ficha');
        $this->assertMatchesRegularExpression(
            '/class="pl-back" href="\?internalpage=single_stic_pasar_lista_marcar&(amp;)?grupo=g1&(amp;)?sesion=s1"/',
            $html
        );
        // Y no se cuela como sesión de los avisos.
        $this->assertStringNotContainsString('name="pl_aviso_sesion"', $html);
    }

    public function test_ficha_pone_los_telefonos_primero()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        // Es lo primero después de la cabecera: la ficha se abre para llamar.
        $this->assertLessThan(strpos($html, 'Asistencia'), strpos($html, 'Teléfonos'));
        $this->assertStringContainsString('tel:600111222', $html);
        // La madre, sin «REF»: desde el 16/10/2026 no se marca referencia
        // (el tutor 1 es el primero que se dio de alta, y va el primero).
        $this->assertStringContainsString('Solete Mesado', $html);
        $this->assertStringNotContainsString('pl-phone-tag--ref', $html);
        $this->assertStringContainsString('wa.me/34600333444', $html);
    }

    /**
     * Sin permiso de WhatsApp del menor NO se pinta su botón de WhatsApp, pero
     * sí el de llamar: son dos cosas distintas.
     */
    /**
     * El nombre es la cara de la ficha y va en su bloque, no apretado en la
     * cabecera. Y encima de todo, los dos botones grandes: la ficha se abre
     * para llamar a una casa, así que llamar es lo primero que se puede tocar.
     */
    public function test_ficha_identidad_y_contacto_rapido()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('pl-ident-name', $html);
        $this->assertStringContainsString('pl-ident-avatar', $html);
        // Los botones grandes van ANTES de la lista de contacto.
        $this->assertLessThan(strpos($html, '>Contacto<'), strpos($html, 'pl-contact-btn'));
        // Y apuntan al contacto de REFERENCIA de la familia, no al primero que salga.
        $this->assertStringContainsString('Llamar a Solete Mesado', $html);
    }

    /**
     * LOS CUADRADITOS, AGRUPADOS POR MES Y CON EL MES ESCRITO.
     *
     * A veinticuatro sesiones la fila corrida solo decía «hay rojos», no
     * cuándo — y cuándo es el dato: cuatro faltas seguidas en enero y cuatro
     * repartidas por el curso no son el mismo chaval.
     */
    public function test_las_sesiones_se_agrupan_por_mes_con_su_etiqueta()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('pl-sq-mon', $html);
        $this->assertStringContainsString('pl-sq-mlabel', $html);
        // Y el hueco mudo de antes ya no se pinta.
        $this->assertStringNotContainsString('pl-sq-gap', $html);
        // El último lleva su anillo: «cómo va últimamente» sin contar hasta el
        // final.
        $this->assertStringContainsString('pl-sq--last', $html);
    }

    /**
     * «Formación» va plegada, pero con los títulos en la solapa: es la sección
     * más larga de la ficha y la que menos se abre, y aun así el «tiene el MAT»
     * se tiene que leer sin desplegar nada.
     */
    public function test_formacion_se_pliega_sin_esconder_los_titulos()
    {
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertMatchesRegularExpression(
            '/<summary class="pl-fold-sum">Formación<span class="pl-fold-count">[^<]*MAT/u',
            $html
        );
        // Y el contenido sigue estando, no se ha perdido por el camino.
        $this->assertStringContainsString('Director/a de tiempo libre', $html);
    }

    /**
     * EL PORCENTAJE DE CADA MONITOR, EN LA LISTA (ROADMAP «ausencias»).
     *
     * Coordinación quiere el número sin abrir treinta fichas. Va pequeño y al
     * final de la línea de los grupos: lo que salta a la vista sigue siendo la
     * nota roja, que solo sale cuando hay algo que mirar.
     */
    public function test_la_lista_de_monitores_enseña_el_porcentaje()
    {
        // El doble trae tres sesiones, y el mínimo real para opinar son cuatro
        // marcadas: se baja aquí para poder probar el pintado. El umbral de
        // verdad se prueba en el test de al lado.
        $GLOBALS['__stic_filters']['sticpa_pl_seguimiento_umbrales'] = array(
            'pct_minimo' => 60, 'seguidas' => 3, 'minimo_para_opinar' => 1,
        );
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringContainsString('pl-rowpct', $html);
    }

    /**
     * Y NO se pinta con cuatro datos: un porcentaje sobre dos sesiones es una
     * anécdota, y una anécdota con pinta de dato es peor que ningún dato.
     */
    public function test_sin_sesiones_suficientes_no_se_pinta_porcentaje()
    {
        $GLOBALS['__stic_filters']['sticpa_pl_seguimiento_umbrales'] = array(
            'pct_minimo' => 60, 'seguidas' => 3, 'minimo_para_opinar' => 99,
        );
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringNotContainsString('pl-rowpct', $html);
    }

    /**
     * UN MONITOR DE DOS ETAPAS SALE UNA VEZ, Y LA OTRA SECCIÓN LO DICE.
     *
     * Dos filas de la misma persona en una lista de marcar acaban
     * contradiciéndose, así que sale una sola vez —en la etapa de su curso más
     * bajo—. Pero entonces quien mira la otra sección da por hecho que no está,
     * y eso es peor: por eso la sección que no lo tiene lo nombra.
     */
    public function test_un_monitor_de_dos_etapas_sale_una_vez_y_se_dice()
    {
        $this->scp->coordEtapa = '';        // alcance ancho: entran las dos etapas
        $this->scp->monitorDeDosEtapas = true;
        $html = $this->render('single_stic_pasar_lista_monitores');

        // Una sola fila suya.
        $this->assertSame(1, substr_count($html, 'data-contact="m1"'));
        // Y la otra sección lo nombra, CON SU NOMBRE, que es lo que se busca.
        $this->assertStringContainsString('También lleva grupo de esta etapa', $html);
        $this->assertStringContainsString('David Soler (MIC)', $html);
        // EL CASO PEOR: en esta prueba la sección de COM se queda sin ninguna
        // fila propia. Antes desaparecía entera y la pantalla decía, sin
        // decirlo, «en COM no hay monitores». Tiene que seguir estando.
        $this->assertStringContainsString('>COM<', $html);
    }

    /**
     * «CAMBIOS SIN GUARDAR» TIENE QUE SER OTRA COSA QUE «GUARDADO».
     *
     * Uno es una promesa y el otro un hecho, y hasta ahora eran el mismo
     * párrafo gris. El texto viaja desde el servidor —el JS de esta área no
     * tiene puente de traducción— y lo pinta la barra de guardar.
     */
    public function test_las_dos_listas_traen_el_aviso_de_sin_guardar()
    {
        $_REQUEST = array('grupo' => 'g1');
        $marcar = $this->render('single_stic_pasar_lista_marcar');
        $this->assertStringContainsString('data-msg-dirty=', $marcar);
        $this->assertStringContainsString('solo en tu móvil', $marcar);

        $this->setUp();
        $this->scp->coordEtapa = 'COM';
        $monitores = $this->render('single_stic_pasar_lista_monitores');
        $this->assertStringContainsString('data-msg-dirty=', $monitores);
    }

    /** El porcentaje también se ve sin leer números. */
    public function test_ficha_asistencia_lleva_barra()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('pl-att-fill', $html);
        // El ancho es un dato, así que va en línea, y con su etiqueta accesible.
        $this->assertMatchesRegularExpression('/pl-att-fill" style="width:\d+%/', $html);
        $this->assertStringContainsString('de asistencia', $html);
    }

    // ---- Avisos de comportamiento ----------------------------------------

    /**
     * Un registro por aviso, con su fecha y quién lo puso: es justo lo que las
     * tres casillas de AppSheet no guardaban.
     */
    public function test_ficha_pinta_los_avisos_numerados_y_en_orden()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('Avisos de comportamiento', $html);
        // El número sale de ordenar por FECHA, no del orden del CRM: el doble
        // los devuelve al revés a propósito.
        $this->assertLessThan(
            strpos($html, 'Faltas de respeto'),
            strpos($html, 'Se fue del local'),
            'el aviso más antiguo va primero'
        );
        // Y con el color de su nivel: ámbar el 1, naranja el 2.
        $this->assertStringContainsString('#f59e0b', $html);
        $this->assertStringContainsString('#c2410c', $html);
        // Sobre el ámbar el número va en tinta oscura (con blanco eran 2,2:1);
        // sobre el naranja, blanco. Relleno fijo, tinta fija.
        $this->assertStringContainsString('background:#f59e0b;color:#451a03', $html);
        $this->assertStringContainsString('background:#c2410c;color:#fff', $html);
        // El quién y el cuándo, en la línea gris.
        $this->assertStringContainsString('lo puso Mercedes', $html);
        // El chip de la familia, uno de cada.
        $this->assertStringContainsString('Familia avisada', $html);
        $this->assertStringContainsString('Familia sin avisar', $html);
    }

    /** El recuento es DEL CURSO: un aviso del curso pasado no suma. */
    public function test_ficha_avisos_no_cuenta_los_de_otro_curso()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('2 de 3', $html);
        $this->assertStringNotContainsString('Del curso pasado', $html);
    }

    /**
     * Con dos de tres puestos, se avisa ANTES de poner el tercero: decirlo
     * después no sirve de nada.
     */
    public function test_ficha_avisos_avisa_de_que_el_tercero_es_la_salida()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('implica la salida del grupo', $html);
        $this->assertStringContainsString('pl-avi-warn', $html);
        // Va DEBAJO del último aviso y ANTES del botón de añadir.
        $this->assertLessThan(strpos($html, 'Añadir un aviso'), strpos($html, 'pl-avi-warn'));
    }

    /** El formulario sale oculto y con confirmación: poner un aviso no es un roce. */
    public function test_ficha_avisos_formulario_oculto_y_con_confirmacion()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('data-pl-aviso-form hidden', $html);
        $this->assertStringContainsString('data-pl-confirm', $html);
    }

    public function test_ficha_registra_un_aviso()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_ficha_c1'),
            'pl_aviso_motivo' => 'Tiró una silla',
            'pl_aviso_fecha' => '2025-11-15',
            'pl_aviso_notificado' => '1',
        );
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('Aviso registrado', $html);
        $writes = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'AVI_avisos';
        }));
        $this->assertCount(1, $writes);
        $this->assertSame('Tiró una silla', $writes[0]['data']['motivo']);
        $this->assertSame('2025-11-15', $writes[0]['data']['fecha']);
        $this->assertSame('1', $writes[0]['data']['ajmcm_notificado_familia_c']);
        // `ajmcm_notificado_el_c` (cuándo se avisó) NO se escribe: verificado
        // contra el CRM que ese campo de la especificación no se creó, solo el
        // booleano. Escribir una clave que no existe la ignora la API en
        // silencio, así que aquí se comprueba que el código ni lo intenta.
        $this->assertArrayNotHasKey('ajmcm_notificado_el_c', $writes[0]['data']);
        // Y queda relacionado con la persona, que es la única relación real.
        $rels = array_values(array_filter($this->scp->relationships, function ($r) {
            return $r['link'] === 'avi_avisos_contacts';
        }));
        $this->assertCount(1, $rels);
        $this->assertSame(array('c1'), $rels[0]['ids']);
        // Y el campo que fija la relación con el monitor es `contact_id_c`
        // (confirmado con get_module_fields), no una suposición.
        $this->assertSame('m1', $writes[0]['data']['contact_id_c']);
    }

    /**
     * LA PERSONA VA EN EL PROPIO REGISTRO, no solo en la relación.
     *
     * Los cuatro primeros avisos reales llegaron al CRM con «Persona del aviso»
     * vacía: se creaba el registro y se ataba después con `set_relationship`,
     * que escribe la tabla puente por detrás y deja el campo sin rellenar. El
     * campo plano de la relación es el camino que usa la propia pantalla del
     * CRM, y es el que hace que el aviso se vea a nombre de alguien.
     */
    public function test_ficha_el_aviso_lleva_la_persona_en_el_registro()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_ficha_c1'),
            'pl_aviso_motivo' => 'Algo',
        );
        $this->render('single_stic_pasar_lista_ficha');

        $writes = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'AVI_avisos';
        }));
        $this->assertSame('c1', $writes[0]['data']['avi_avisos_contactscontacts_ida']);
    }

    /**
     * LA SESIÓN VA EN SU CAMPO DE ID, no en el que se pinta.
     *
     * `ajmcm_sesion_c` es el campo que se muestra; meterle un id de 36
     * caracteres deja el registro con un texto ilegible y, aun así, sin sesión.
     * El id vive en `stic_sessions_id_c`, igual que `contact_id_c` para «puesto
     * por».
     */
    public function test_ficha_el_aviso_guarda_la_sesion_en_su_campo()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1', 'sesion' => 's2');
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_ficha_c1'),
            'pl_aviso_motivo' => 'Algo',
        );
        $this->render('single_stic_pasar_lista_ficha');

        $writes = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'AVI_avisos';
        }));
        $this->assertSame('s2', $writes[0]['data']['stic_sessions_id_c']);
        $this->assertArrayNotHasKey('ajmcm_sesion_c', $writes[0]['data']);
    }

    /**
     * Y la sesión llega hasta ahí sola: la lista la pone en el enlace de la
     * ficha, porque un aviso puesto un sábado es un aviso DE ese sábado.
     */
    public function test_marcar_pasa_la_sesion_al_enlace_de_la_ficha()
    {
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertMatchesRegularExpression(
            '/single_stic_pasar_lista_ficha&amp;participante=c1&amp;grupo=g1&amp;sesion=[^"&]+/',
            $html
        );
    }

    /**
     * SI EL AVISO NO QUEDA A NOMBRE DE NADIE, SE DICE.
     *
     * El caso real: el CRM acepta el registro, contesta un id, y el aviso se
     * queda sin persona. Antes la pantalla decía «Aviso registrado» y el
     * monitor se iba tan tranquilo; el aviso no existía para nadie.
     */
    public function test_ficha_avisa_si_el_aviso_no_queda_enlazado()
    {
        $this->scp->failRelationships = true;
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_ficha_c1'),
            'pl_aviso_motivo' => 'Algo',
        );
        // El doble deja de reconocer el campo plano: es el escenario de «se ha
        // escrito y no está».
        $this->scp->avisosCiegos = true;
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringNotContainsString('Aviso registrado', $html);
        $this->assertStringContainsString('no ha quedado registrado', $html);
    }

    /** Sin motivo no hay aviso: un aviso vacío no le sirve a nadie. */
    public function test_ficha_no_registra_un_aviso_sin_motivo()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_ficha_c1'),
            'pl_aviso_motivo' => '   ',
        );
        $this->render('single_stic_pasar_lista_ficha');

        $writes = array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'AVI_avisos';
        });
        $this->assertCount(0, $writes);
    }

    /** Sin nonce no se escribe: un enlace de fuera no pone avisos a nadie. */
    public function test_ficha_no_registra_un_aviso_sin_nonce()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $_POST = array('pl_aviso_motivo' => 'Sin nonce');
        $this->render('single_stic_pasar_lista_ficha');

        $writes = array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'AVI_avisos';
        });
        $this->assertCount(0, $writes);
    }

    /** Una fecha en el futuro se recorta a hoy: el dedo falla en un móvil. */
    public function test_ficha_un_aviso_no_se_pone_en_el_futuro()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_ficha_c1'),
            'pl_aviso_motivo' => 'Algo',
            'pl_aviso_fecha' => '2099-01-01',
        );
        $this->render('single_stic_pasar_lista_ficha');

        $writes = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'AVI_avisos';
        }));
        $this->assertCount(1, $writes);
        $this->assertSame('2025-11-15', $writes[0]['data']['fecha']);
    }

    /** Apagado el módulo, la sección no existe y no se consulta. */
    public function test_ficha_sin_modulo_de_avisos_no_pinta_la_seccion()
    {
        $GLOBALS['__stic_filters']['sticpa_pl_avisos_enabled'] = false;
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringNotContainsString('Avisos de comportamiento', $html);
        $this->assertNotContains('Contacts:avi_avisos_contacts', $this->scp->calls);
    }

    public function test_ficha_respeta_el_permiso_de_whatsapp_del_menor()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');
        $this->assertStringNotContainsString('wa.me/34600111222', $html);
        $this->assertStringContainsString('tel:600111222', $html);
    }

    /**
     * El porcentaje se dice con denominador, y el denominador son las sesiones
     * MARCADAS.
     *
     * Si el grupo pasó tres listas de diez, un chaval que vino a las tres no
     * tiene un 30 %: tiene un 100 % de lo que se sabe y siete sábados sin
     * datos. Los sábados sin lista se cuentan aparte y la ficha los dice.
     */
    public function test_ficha_asistencia_con_denominador()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        // yes + partial cuentan: 2 de las 3 sesiones marcadas (s4 no ha llegado).
        $this->assertStringContainsString('2 de 3 sesiones marcadas', $html);
        $this->assertStringContainsString('67', $html);
        // Y los cuadraditos, el mismo idioma que en la ficha de un monitor.
        $this->assertStringContainsString('pl-sq--yes', $html);
        $this->assertStringContainsString('pl-sq--partial', $html);
    }

    /** Solo los campos de salud con contenido: nada de etiquetas vacías. */
    public function test_ficha_salud_solo_lo_que_tiene_contenido()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');
        $this->assertStringContainsString('Alergias', $html);
        $this->assertStringContainsString('Frutos secos', $html);
        $this->assertStringNotContainsString('Intolerancias', $html);
    }

    /** El pañuelo va DESPUÉS de permisos, y cambiarlo pide confirmación. */
    public function test_ficha_panuelo_va_abajo_y_pide_confirmacion()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertLessThan(strpos($html, 'Pañuelo'), strpos($html, 'Permisos'));
        $this->assertStringContainsString('Verde', $html);
        $this->assertStringContainsString('data-pl-confirm', $html);
        // Las opciones salen ocultas: cambiarlo cuesta dos toques a propósito.
        $this->assertStringContainsString('data-pl-panuelo-opts hidden', $html);
    }

    public function test_ficha_cambia_el_panuelo()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $_POST = array('pl_panuelo' => 'azul', 'pl_nonce' => wp_create_nonce('pl_ficha_c1'));
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('Pañuelo actualizado', $html);
        $writes = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'Contacts';
        }));
        $this->assertCount(1, $writes);
        $this->assertSame('azul', $writes[0]['data']['ajmcm_panuelo_c']);
    }

    /** Un valor de pañuelo que no está en CAMPOS.md no se escribe. */
    public function test_ficha_no_escribe_panuelos_inventados()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $_POST = array('pl_panuelo' => 'fucsia', 'pl_nonce' => wp_create_nonce('pl_ficha_c1'));
        $this->render('single_stic_pasar_lista_ficha');
        $this->assertSame(array(), $this->scp->writes);
    }

    /** Un participante de otro grupo no se abre cambiando la URL. */
    public function test_ficha_de_alguien_que_no_es_del_grupo()
    {
        $_REQUEST = array('participante' => 'c-de-otro-sitio', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');
        $this->assertStringContainsString('no está en el grupo', $html);
        $this->assertStringNotContainsString('Teléfonos', $html);
    }

    // ---- Resumen de coordinación ----------------------------------------

    public function test_resumen_pinta_la_tira_de_listas()
    {
        $html = $this->render('single_stic_pasar_lista_resumen');

        $this->assertStringContainsString('Resumen de grupos', $html);
        // La tira: s3 pasada (verde), s1 y s2 sin pasar (huecos).
        $this->assertStringContainsString('pl-cell--ok', $html);
        $this->assertStringContainsString('pl-cell--gap', $html);
        // Y el número de huecos, dicho con palabras.
        $this->assertStringContainsString('sin pasar', $html);
        // Cuántas sesiones entran en la tira, dicho en vez de recortado en
        // silencio. En el doble hay tres, por debajo del tope de 12: se dice lo
        // que se ve, no el tope (plan 042, COO-9).
        $this->assertStringContainsString('La tira enseña las sesiones del curso hasta hoy.', $html);
        $this->assertStringNotContainsString('últimas 12', $html);
    }

    /** Con la tira llena, sí se dice el tope. */
    public function test_resumen_dice_el_tope_de_la_tira_cuando_lo_alcanza()
    {
        $GLOBALS['__stic_filters']['sticpa_pl_resumen_strip_sessions'] = 2;
        $html = $this->render('single_stic_pasar_lista_resumen');
        $this->assertStringContainsString('La tira enseña las últimas 2 sesiones.', $html);
    }

    /**
     * La primera pregunta de coordinación: "¿pasaron lista el sábado?". Va
     * arriba y con numerador Y denominador: "1" a secas no dice si van bien.
     */
    public function test_resumen_pinta_la_ultima_sesion_arriba()
    {
        $html = $this->render('single_stic_pasar_lista_resumen');

        $this->assertStringContainsString('pl-lasthero', $html);
        $this->assertStringContainsString('Última sesión', $html);
        // Cuatro grupos en el doble y solo g1 pasó la última: 1 de 4, y el
        // resto se dice en claro en vez de dejarlo a la resta.
        $this->assertStringContainsString('1 de 4 listas', $html);
        $this->assertStringContainsString('3 grupos sin pasarla todavía', $html);
        $this->assertStringContainsString('25%', $html);
        // Y va ANTES de las tiras por etapa, que es el orden en que se lee.
        $this->assertLessThan(strpos($html, 'pl-strip'), strpos($html, 'pl-lasthero'));
    }

    /**
     * EL RESUMEN RESPETA EL ALCANCE (plan 042, COO-1). A quien coordina el
     * COM le contaba toda la delegación: «1 de 4 listas», cuando lo suyo (C1 y
     * C2) era 1 de 2. Ahora cuenta lo suyo, lo dice en la cabecera, y el resto
     * de la delegación se ve, pero plegado y aparte.
     */
    public function test_el_resumen_cuenta_solo_el_alcance_de_quien_coordina()
    {
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_pasar_lista_resumen');

        $this->assertStringContainsString('1 de 2 listas', $html);
        $this->assertStringContainsString('1 grupo sin pasarla todavía', $html);
        $this->assertStringNotContainsString('1 de 4 listas', $html);
        // El alcance, en la cabecera.
        $this->assertMatchesRegularExpression('/pl-subtitle">[^<]*· COM</', $html);
        // M1 (MIC) y Ruah (LC) siguen a la vista, pero DENTRO del plegable.
        $fold = strpos($html, 'pl-fold--resto');
        $this->assertNotFalse($fold);
        $this->assertGreaterThan($fold, strpos($html, 'Los Micos'));
        $this->assertGreaterThan($fold, strpos($html, '>Ruah<'));
        $this->assertLessThan($fold, strpos($html, '>C2<'));
        // Y solo hay tarjeta de la etapa propia.
        $this->assertStringContainsString('pl-cards pl-cards--n1', $html);
    }

    /** Con toda la delegación de alcance, la pantalla es la de siempre. */
    public function test_el_resumen_de_toda_la_delegacion_no_pliega_nada()
    {
        $this->scp->coordEtapa = '';
        $html = $this->render('single_stic_pasar_lista_resumen');

        $this->assertStringContainsString('1 de 4 listas', $html);
        $this->assertStringNotContainsString('pl-fold--resto', $html);
        $this->assertStringContainsString('toda la delegación', $html);
    }

    /**
     * «3 GRUPOS SIN PASARLA» Y CUÁLES (plan 042, COO-2): la tarjeta nombra los
     * que faltan, y cada nombre abre su lista de esa sesión.
     */
    public function test_el_resumen_nombra_los_grupos_que_faltan()
    {
        $html = $this->render('single_stic_pasar_lista_resumen');

        $this->assertStringContainsString('pl-lasthero-miss', $html);
        $this->assertStringContainsString(
            'class="pl-lasthero-chip" href="?internalpage=single_stic_pasar_lista_marcar&grupo=g2&sesion=s3&desde=resumen"',
            $html
        );
        // C1 sí la pasó: no sale entre los que faltan.
        $miss = substr($html, strpos($html, 'pl-lasthero-miss'));
        $miss = substr($miss, 0, strpos($miss, '</span>'));
        $this->assertStringNotContainsString('grupo=g1&', $miss);
    }

    /**
     * LA PORTADA DE COORDINACIÓN DICE CÓMO VA (plan 042, COO-2): cada fila
     * dice lo que hay, con el alcance de quien mira, y la reunión sin lista
     * lleva su cabecera.
     */
    public function test_coordinacion_dice_como_va_la_ultima_sesion()
    {
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_coordinacion');

        // C1 pasó la del sábado, C2 no; MIC y LC no son de su alcance.
        $this->assertStringContainsString('1 de 2 listas · falta C2', $html);
        $this->assertStringNotContainsString('Ruah', $html);
        // La lista de monitores de la última sesión, sin pasar.
        $this->assertMatchesRegularExpression('/Lista de monitores<\/span><span class="pl-group-meta">[^<]+· sin pasar</', $html);
        // La reunión sin lista, con su cabecera.
        $this->assertStringContainsString('pl-etapa-title--warn', $html);
        $this->assertStringContainsString('Falta 1 lista', $html);
    }

    public function test_coordinacion_dice_cuantos_monitores_vinieron()
    {
        $this->scp->coordEtapa = 'COM';
        $id = $this->scp->set_entry('LIS_listas', array(
            'estado' => 'pasada', 'ajmcm_tipo_c' => 'monitores',
            'n_asistieron' => 11, 'n_faltaron' => 3,
        ));
        $this->scp->set_relationship('LIS_listas', $id, 'lis_listas_stic_sessions', array('s3'));
        $this->scp->writes = array();
        $this->scp->relationships = array();

        $html = $this->render('single_stic_coordinacion');

        $this->assertStringContainsString('pasada: 11 vinieron, 3 faltas', $html);
    }

    /** Toda la delegación: los cuatro grupos, y los que faltan con su nombre. */
    public function test_coordinacion_de_toda_la_delegacion_cuenta_todos_los_grupos()
    {
        $this->scp->coordEtapa = '';
        $html = $this->render('single_stic_coordinacion');

        $this->assertStringContainsString('1 de 4 listas · faltan M1, C2, Ruah', $html);
    }

    /**
     * QUIÉN LLEVA CADA GRUPO (plan 042, COO-7): del hueco al WhatsApp en dos
     * toques. Coordinación tiene el nombre como enlace a la ficha; un monitor
     * raso lo lee sin enlace, porque la ficha no es para él.
     */
    public function test_el_resumen_dice_quien_lleva_cada_grupo()
    {
        $this->scp->coordEtapa = '';
        $html = $this->render('single_stic_pasar_lista_resumen');
        $this->assertStringContainsString(
            '<a class="pl-who-link" href="?internalpage=single_stic_pasar_lista_monitor&monitor=m1&vengo=resumen">David Soler</a>',
            $html
        );
        // Sin relaciones de monitor, el texto del grupo en el CRM.
        $this->assertStringContainsString('<span class="pl-who-name">Mercedes</span>', $html);
    }

    public function test_un_monitor_raso_lee_quien_lleva_el_grupo_sin_enlace()
    {
        $this->scp->coordEtapa = null;
        $html = $this->render('single_stic_pasar_lista_resumen');
        $this->assertStringContainsString('<span class="pl-who-name">David Soler</span>', $html);
        $this->assertStringNotContainsString('class="pl-who-link"', $html);
    }

    /** Y de la ficha se vuelve al Resumen, a seguir repasando huecos. */
    public function test_la_ficha_del_monitor_abierta_desde_el_resumen_vuelve_al_resumen()
    {
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('monitor' => 'm1', 'vengo' => 'resumen');
        $html = $this->render('single_stic_pasar_lista_monitor');
        $this->assertStringContainsString('class="pl-back" href="?internalpage=single_stic_pasar_lista_resumen"', $html);
        $this->assertStringContainsString('Volver al resumen de grupos', $html);
    }

    /**
     * LAS TARJETAS DE ETAPA: LA SUMA, ENTERA O NADA, Y CON UNIDAD (plan 042,
     * COO-4). En el doble, C1 tiene 11 chavales con recuento del 15/11 y C2
     * un recuento viejo: la tarjeta COM decía «11» como si fuera el total.
     */
    public function test_la_tarjeta_de_etapa_no_da_una_suma_parcial_por_total()
    {
        $html = $this->render('single_stic_pasar_lista_resumen');

        $cards = substr($html, strpos($html, 'pl-cards'));
        $cards = substr($cards, 0, strpos($cards, 'pl-lasthero'));
        $com = substr($cards, strpos($cards, '>COM<'));
        $com = substr($com, 0, strpos($com, 'pl-card-head') ?: strlen($com));
        // El número grande es el de grupos, con su unidad, y se dice por qué.
        $this->assertStringContainsString('2<span class="pl-card-unit">grupos</span>', $com);
        $this->assertStringContainsString('1 sin recuento', $com);
        $this->assertStringNotContainsString('>11<', $com);
        // Donde todos tienen recuento, el número lleva su unidad pegada y la
        // línea de abajo no abrevia.
        $this->assertStringContainsString('<span class="pl-card-unit">chavalines</span>', $cards);
        $this->assertStringContainsString('1 monitor', $cards);
        $this->assertStringNotContainsString('mon.', $cards);
    }

    /**
     * DÓNDE ESTOY Y CÓMO VUELVO (plan 042, COO-3). Al Resumen se llega desde
     * Pasar lista y desde Coordinación, y se vuelve por donde se entró; lo
     * que se abre desde el Resumen vuelve al Resumen.
     */
    public function test_el_resumen_abierto_desde_coordinacion_vuelve_a_coordinacion()
    {
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_coordinacion');
        $this->assertStringContainsString('single_stic_pasar_lista_resumen&amp;desde=coordinacion', $html);

        $_REQUEST = array('desde' => 'coordinacion');
        $html = $this->render('single_stic_pasar_lista_resumen');
        $this->assertStringContainsString('class="pl-back" href="?internalpage=single_stic_coordinacion"', $html);
        $this->assertStringContainsString('Volver a coordinación', $html);
        $this->assertStringContainsString('refrescar=1&desde=coordinacion', $html);
        // Las listas que se abren desde aquí saben volver aquí, con el origen.
        $this->assertStringContainsString('grupo=g2&sesion=s3&desde=resumen-coordinacion', $html);
    }

    public function test_el_resumen_sin_origen_vuelve_a_pasar_lista()
    {
        $_REQUEST = array('desde' => 'https://otro.sitio');   // fuera de la lista blanca
        $html = $this->render('single_stic_pasar_lista_resumen');
        $this->assertStringContainsString('class="pl-back" href="?internalpage=single_stic_pasar_lista"', $html);
        $this->assertStringNotContainsString('otro.sitio', $html);
        $this->assertStringContainsString('&desde=resumen"', $html);
    }

    public function test_una_lista_abierta_desde_el_resumen_vuelve_al_resumen()
    {
        $_REQUEST = array('grupo' => 'g1', 'desde' => 'resumen-coordinacion');
        $html = $this->render('single_stic_pasar_lista_marcar');
        $this->assertStringContainsString(
            'class="pl-back" href="?internalpage=single_stic_pasar_lista_resumen&amp;desde=coordinacion"',
            $html
        );
        $this->assertStringContainsString('Volver al resumen de grupos', $html);

        // `desde=coordinacion` no es un origen de marcar: vuelve al árbol.
        $_REQUEST = array('grupo' => 'g1', 'desde' => 'coordinacion');
        $html = $this->render('single_stic_pasar_lista_marcar');
        $this->assertStringContainsString('class="pl-back" href="?internalpage=single_stic_pasar_lista_grupos"', $html);
    }

    /** El menú resalta la sección de una subpantalla, por la puerta de entrada. */
    public function test_el_menu_sabe_a_que_seccion_pertenece_una_subpantalla()
    {
        require_once __DIR__ . '/../menu.php';
        $_REQUEST = array();
        $this->assertSame('single_stic_pasar_lista', sticpa_menu_section_for('single_stic_pasar_lista_resumen'));
        $this->assertSame('single_stic_coordinacion', sticpa_menu_section_for('single_stic_pasar_lista_monitor'));
        $this->assertSame('single_stic_eventos', sticpa_menu_section_for('single_stic_eventos'));
        $_REQUEST = array('desde' => 'coordinacion');
        $this->assertSame('single_stic_coordinacion', sticpa_menu_section_for('single_stic_pasar_lista_resumen'));
        $this->assertSame('single_stic_coordinacion', sticpa_menu_section_for('single_stic_pasar_lista_reuniones'));
        $_REQUEST = array('desde' => 'resumen-coordinacion');
        $this->assertSame('single_stic_coordinacion', sticpa_menu_section_for('single_stic_pasar_lista_marcar'));
        $_REQUEST = array('vengo' => 'grupos');
        $this->assertSame('single_stic_mis_grupos', sticpa_menu_section_for('single_stic_pasar_lista_monitor'));
        $_REQUEST = array();
    }

    /**
     * Y LAS FICHAS DE LAS DEMÁS SECCIONES (plan 042, CAR-3): la ficha de un
     * evento, de una inscripción o de un pago marca la sección de su listado;
     * lo que no es una ficha conocida se queda como está.
     */
    public function test_el_menu_marca_la_seccion_de_cada_ficha()
    {
        require_once __DIR__ . '/../menu.php';
        $_REQUEST = array();
        $this->assertSame('list_stic_events', sticpa_menu_section_for('single_stic_events'));
        $this->assertSame('list_stic_registrations', sticpa_menu_section_for('single_stic_registrations'));
        foreach (array('single_stic_payments', 'single_stic_payment_form', 'single_stic_payment_error', 'single_stic_payment_commitments', 'list_stic_payment_commitments') as $pago) {
            $this->assertSame('list_stic_payments', sticpa_menu_section_for($pago), $pago);
        }
        $this->assertSame('list_stic_documents', sticpa_menu_section_for('single_stic_documents'));
        $this->assertSame('single_stic_activities_calendar', sticpa_menu_section_for('single_stic_sessions'));
        // Las secciones mismas y lo desconocido no se tocan.
        $this->assertSame('list_stic_events', sticpa_menu_section_for('list_stic_events'));
        $this->assertSame('single_stic_mis_grupos', sticpa_menu_section_for('single_stic_mis_grupos'));
        $this->assertSame('single_stic_comunica_perfil', sticpa_menu_section_for('single_stic_comunica_perfil'));
    }

    /** «Hora» y «Horas» se confundían; la duración, de un desplegable (COO-9). */
    public function test_nueva_reunion_dice_empieza_y_dura()
    {
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_pasar_lista_reuniones');
        $this->assertStringContainsString('Reuniones de programación', $html);
        $this->assertStringContainsString('>Empieza<', $html);
        $this->assertStringContainsString('>Dura<', $html);
        $this->assertStringContainsString('<option value="1.5" selected>1,5 h</option>', $html);
        $this->assertStringNotContainsString('>Horas<', $html);
    }

    /**
     * «1 de 3 · Las ha pasado siempre» se leía como que no había faltado
     * ninguna (plan 042, COO-9). En el doble, David pasó la única lista del C1
     * que hay, y faltan las otras dos.
     */
    public function test_la_ficha_del_monitor_no_dice_siempre_con_listas_que_faltan()
    {
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');
        $this->assertStringContainsString('Faltan 2 · la que hay es suya', $html);
        $this->assertStringNotContainsString('Las ha pasado siempre', $html);
    }

    public function test_resumen_lista_los_participantes_sin_grupo()
    {
        $html = $this->render('single_stic_pasar_lista_resumen');

        $this->assertStringContainsString('2 participantes sin grupo asignado', $html);
        $this->assertStringContainsString('Sol Mesado', $html);
        $this->assertStringContainsString('Lucia Ripolles', $html);
        // Un monitor sin grupo no es un participante sin grupo.
        $this->assertStringNotContainsString('Un Monitor', $html);
        // Una relación de un curso pasado no falta.
        $this->assertStringNotContainsString('Del Curso Pasado', $html);
    }

    /**
     * Un monitor VE los datos por revisar y no los edita. Es la regla que pidió
     * el proyecto, y el defecto correcto: sin sitio donde guardar quién es
     * coordinador, nadie edita.
     */
    public function test_un_monitor_ve_pero_no_edita()
    {
        $html = $this->render('single_stic_pasar_lista_resumen');
        $this->assertStringContainsString('Sol Mesado', $html);
        $this->assertStringNotContainsString('pl-review-select', $html);
        // Se dice quién lo arregla y dónde; el «tú puedes verlo, pero no
        // editarlo» era una frase de «por qué ves esto» (plan 042, COO-9).
        $this->assertStringContainsString('A su grupo los vincula coordinación, desde Grupos y fichas.', $html);
        $this->assertStringNotContainsString('no editarlo', $html);
    }

    /**
     * El resumen AVISA de quién no tiene grupo; vincularlos se hace en «Mis
     * grupos».
     *
     * Tenía aquí su propio formulario, y desde el 01/09/2026 era un duplicado
     * peor del de `?ver=sueltos` (sin foto, sin edad, sin el curso de cada
     * grupo en el desplegable). Dos formularios que escriben lo mismo acaban
     * divergiendo, así que la acción vive en un solo sitio y aquí queda el
     * aviso, que es lo que el resumen sabe hacer bien.
     */
    public function test_el_resumen_manda_a_mis_grupos_para_vincular()
    {
        $GLOBALS['__stic_filters']['sticpa_pl_is_coordinator'] = true;

        $html = $this->render('single_stic_pasar_lista_resumen');
        $this->assertStringContainsString('Sol Mesado', $html);
        $this->assertStringContainsString('single_stic_mis_grupos&ver=sueltos', $html);
        // Ya no hay un segundo formulario que mantener.
        $this->assertStringNotContainsString('pl-review-select', $html);
        $this->assertStringNotContainsString('pl_assign_rel', $html);

        unset($GLOBALS['__stic_filters']['sticpa_pl_is_coordinator']);
    }

    /**
     * Y el manejador del POST sigue en pie: un enlace viejo, o el botón atrás
     * con el formulario ya enviado, no puede dar un error raro.
     */
    public function test_el_resumen_sigue_aceptando_una_asignacion_por_post()
    {
        $GLOBALS['__stic_filters']['sticpa_pl_is_coordinator'] = true;
        $_POST = array(
            'pl_assign_rel' => 'r7',
            'pl_assign_group' => 'g1',
            'pl_nonce' => wp_create_nonce('pl_resumen'),
        );

        $html = $this->render('single_stic_pasar_lista_resumen');

        $this->assertStringContainsString('Grupo asignado', $html);
        $escrituras = array_filter($this->scp->relationships, function ($r) {
            return $r['module'] === 'stic_Contacts_Relationships';
        });
        $this->assertCount(1, $escrituras);

        unset($GLOBALS['__stic_filters']['sticpa_pl_is_coordinator']);
    }

    /** Un POST de asignación sin ser coordinación no escribe nada. */
    public function test_un_monitor_no_puede_asignar_por_post()
    {
        $_POST = array(
            'pl_assign_rel' => 'r7',
            'pl_assign_group' => 'g1',
            'pl_nonce' => wp_create_nonce('pl_resumen'),
        );
        $html = $this->render('single_stic_pasar_lista_resumen');

        $this->assertStringContainsString('Solo coordinación', $html);
        $this->assertSame(array(), $this->scp->relationships);
    }

    // ---- Fase 4: sin conexión, y el pulido del gesto -------------------

    /**
     * La pantalla de marcado lleva todo lo que el JS necesita para guardar sin
     * cobertura: sesión, grupo y los textos. Si esto falta, el borrador no sabe
     * de qué lista es y la cola no sabe qué reenviar.
     */
    public function test_marcar_lleva_los_datos_del_modo_sin_conexion()
    {
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString('data-session="s3"', $html);
        $this->assertStringContainsString('data-group="g1"', $html);
        // Los textos van en el HTML, no dentro del JS: así se traducen con el
        // resto de la interfaz en vez de quedarse en castellano.
        foreach (array('data-msg-draft', 'data-msg-offline', 'data-msg-queued', 'data-msg-sync', 'data-msg-sent') as $attr) {
            $this->assertStringContainsString($attr, $html);
        }
        // Y el hueco donde se pinta el aviso.
        $this->assertStringContainsString('data-pl-status', $html);
    }

    /** El overlay de carga del área privada, al enviar la lista. */
    public function test_marcar_pinta_carga_al_enviar()
    {
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_marcar');
        $this->assertStringContainsString('stic-loading-form', $html);
        $this->assertStringContainsString('data-label-saving', $html);
    }

    /**
     * El anillo del gesto largo se pinta SIEMPRE, no se inserta al empezar a
     * pulsar: meter un nodo en medio de un gesto es lo que produce el tirón del
     * primer fotograma.
     */
    public function test_el_anillo_del_gesto_largo_ya_esta_en_el_html()
    {
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_marcar');
        $this->assertStringContainsString('pl-hold-ring-svg', $html);
    }

    /**
     * El modo sin conexión completo viene ENCENDIDO, y se puede apagar con un
     * filtro: un service worker manda sobre todas las peticiones del sitio y
     * esto se instala en WordPress con cachés y plugins que no controlamos.
     */
    public function test_el_service_worker_se_puede_apagar()
    {
        $this->assertTrue(sticpa_pl_offline_enabled());

        $GLOBALS['__stic_filters']['sticpa_pl_offline_enabled'] = false;
        $html = $this->render('single_stic_pasar_lista');
        $this->assertStringNotContainsString('serviceWorker', $html);
        $this->assertFalse(sticpa_pl_offline_enabled());
    }

    /** Encendido, se registra con alcance de sitio y con la clave de usuario. */
    public function test_el_service_worker_se_registra_cuando_se_enciende()
    {
        $GLOBALS['__stic_filters']['sticpa_pl_offline_enabled'] = true;
        $html = $this->render('single_stic_pasar_lista');

        $this->assertStringContainsString('serviceWorker.register', $html);
        $this->assertStringContainsString('sticpa_sw=1', $html);
        // Alcance de sitio: si no, el service worker no puede controlar el área
        // privada, que está fuera de la carpeta del plugin.
        $this->assertStringContainsString("scope: '/'", $html);
        // La caché va nombrada por usuario, y con un hash, no con el id del CRM.
        $this->assertStringContainsString("type: 'sticpa:user'", $html);
        $this->assertStringNotContainsString("key: 'm1'", $html);
        // Y al cerrar sesión se borra todo.
        $this->assertStringContainsString("type: 'sticpa:logout'", $html);
    }

    // ---- Coordinación: monitores, ficha y reuniones ---------------------

    /** Sin relación de coordinación, la sección no existe en la home. */
    public function test_la_home_no_enseña_coordinacion_a_un_monitor()
    {
        $html = $this->render('single_stic_pasar_lista');
        $this->assertStringNotContainsString('Coordinación', $html);
        $this->assertStringNotContainsString('single_stic_pasar_lista_monitores', $html);
    }

    /** Con ella, aparece DEBAJO de los grupos y dice el alcance. */
    public function test_la_home_enseña_coordinacion_debajo_de_los_grupos()
    {
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_pasar_lista');

        $this->assertStringContainsString('Coordinación', $html);
        $this->assertStringContainsString('single_stic_pasar_lista_monitores', $html);
        $this->assertStringContainsString('single_stic_pasar_lista_reuniones', $html);
        // El alcance, visible sin abrir nada.
        $this->assertStringContainsString('pl-scope', $html);
        // Y debajo: los grupos van antes.
        $this->assertLessThan(strpos($html, 'Coordinación'), strpos($html, 'Ver todos los grupos'));
    }

    /** Un monitor que entra a la pantalla de monitores no ve media pantalla. */
    public function test_monitores_no_se_abre_sin_coordinar()
    {
        $html = $this->render('single_stic_pasar_lista_monitores');
        $this->assertStringContainsString('es de coordinación', $html);
        $this->assertStringNotContainsString('data-pl-form', $html);
    }

    /**
     * La lista de monitores arranca TODO EN VERDE. Es lo contrario que en los
     * chavales y es la propiedad que define esta pantalla.
     */
    public function test_monitores_arranca_todo_en_verde()
    {
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringContainsString('data-pl-monitores', $html);
        $this->assertStringContainsString('data-state="yes" data-contact="m1"', $html);
        // Y la regla se dice en la pantalla, antes de guardar.
        $this->assertStringContainsString('Marca solo a quien no vino', $html);
        // Sin contador de "sin marcar": aquí no existe ese estado.
        $this->assertStringNotContainsString('data-pl-count-none-wrap', $html);
    }

    /**
     * Al guardar se escribe `yes` EXPLÍCITO para los no marcados. Si se dejaran
     * vacíos, el porcentaje de un monitor que ha venido a todo saldría a cero.
     */
    public function test_monitores_escribe_el_verde_explicito()
    {
        $this->scp->coordEtapa = 'COM';
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array()),      // nadie marcado
        );
        $this->render('single_stic_pasar_lista_monitores');

        $writes = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        }));
        $this->assertCount(1, $writes, 'un monitor en el grupo del doble');
        $this->assertSame('yes', $writes[0]['data']['status']);
    }

    /** Y la falta marcada sí se escribe como falta. */
    public function test_monitores_escribe_la_falta_marcada()
    {
        $this->scp->coordEtapa = 'COM';
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array('m1' => 'no_unjustified')),
        );
        $this->render('single_stic_pasar_lista_monitores');

        $writes = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        }));
        $this->assertSame('no_unjustified', $writes[0]['data']['status']);
    }

    /**
     * EL FALLO DE «PASAR LISTA DE MONITORES» (26/09/2026).
     *
     * Visto en el CRM real: la primera lista de la reunión de Segart dejó en el
     * CRM las catorce inscripciones, las catorce asistencias y la lista, todo
     * bien… y la pantalla tuvo que decir que no se había guardado. Releía con
     * el mapa de inscripciones de ANTES de guardar, así que las asistencias
     * recién creadas no eran «de nadie» y salían como marcas perdidas.
     */
    public function test_monitor_sin_inscripcion_se_guarda_y_la_pantalla_lo_dice()
    {
        $this->scp->coordEtapa = 'COM';
        $this->scp->monitorSinInscripcion = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array()),
        );
        $html = $this->render('single_stic_pasar_lista_monitores');

        // Se le ha creado la inscripción, con la persona Y el evento dentro.
        $regs = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Registrations';
        }));
        $this->assertCount(1, $regs);
        $this->assertSame('m1', $regs[0]['data']['stic_registrations_contactscontacts_ida']);
        $this->assertNotSame('', $regs[0]['data']['stic_registrations_stic_eventsstic_events_ida']);

        // Y la asistencia nace atada a ella.
        $att = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances' && !isset($w['data']['id']);
        }));
        $this->assertCount(1, $att);
        $this->assertSame('yes', $att[0]['data']['status']);

        // Lo que importa: la pantalla dice que está guardado, porque lo está.
        $this->assertStringContainsString('data-pl-saved-ok', $html);
        $this->assertStringContainsString('Guardado', $html);
        $this->assertStringNotContainsString('no ha quedado guardada', $html);
    }

    /**
     * Y el guardado SIGUIENTE actualiza, no duplica. Antes el mapa cacheado no
     * se enteraba de la inscripción nueva (el `flush('struct')` no existía), y
     * cada guardado creaba otra inscripción y otra asistencia.
     */
    public function test_el_segundo_guardado_de_monitores_no_duplica_nada()
    {
        $this->scp->coordEtapa = 'COM';
        $this->scp->monitorSinInscripcion = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array()),
        );
        $this->render('single_stic_pasar_lista_monitores');
        $antes = count($this->scp->writes);

        // Otra petición: misma caché, mismo CRM. Ahora falta.
        $_POST['pl_marks'] = json_encode(array('m1' => 'no_unjustified'));
        $html = $this->render('single_stic_pasar_lista_monitores');

        $nuevas = array_slice($this->scp->writes, $antes);
        $regs = array_filter($nuevas, function ($w) {
            return $w['module'] === 'stic_Registrations';
        });
        $this->assertCount(0, $regs, 'no se crea otra inscripción');
        $altas = array_filter($nuevas, function ($w) {
            return $w['module'] === 'stic_Attendances' && !isset($w['data']['id']);
        });
        $this->assertCount(0, $altas, 'no se crea otra asistencia: se actualiza la que hay');
        $this->assertStringContainsString('data-pl-saved-ok', $html);
    }

    /**
     * Varios monitores sin inscribir: cada paso sale EN TANDA, no uno detrás
     * de otro. Eran cinco viajes en fila por monitor.
     */
    public function test_las_altas_de_monitores_van_en_tandas()
    {
        // Toda la delegación: m1 (COM), m10 (MIC) y m9 (sin grupo), ninguno
        // inscrito.
        $this->scp->coordEtapa = '';
        $this->scp->monitorSinInscripcion = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            // m9 no tiene grupo de Pasar Lista: sin marca no se escribe (25/10/2026),
            // así que se marca para que siga habiendo tres altas que agrupar.
            'pl_marks' => json_encode(array('m9' => 'yes')),
        );
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringContainsString('data-pl-saved-ok', $html);
        $regs = array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Registrations';
        });
        $this->assertCount(3, $regs);
        $altas = array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances' && !isset($w['data']['id']);
        });
        $this->assertCount(3, $altas);
        // Inscripciones, asistencias, la lista y sus enlaces: TODO en tandas.
        // La lista viaja con las asistencias y sus enlaces con la lectura de
        // comprobación (26/09/2026); antes era lo único que salía solo, y al
        // principio eran catorce escrituras en fila para dos monitores.
        $this->assertSame(array(), $this->scp->escriturasSueltas,
            'nada debería salir solo: ' . implode(', ', $this->scp->escriturasSueltas));
        // Y la lista, creada y atada a su sesión.
        $listas = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'LIS_listas' && !isset($w['data']['id']);
        }));
        $this->assertCount(1, $listas);
        $this->assertSame('s3', $listas[0]['data']['lis_listas_stic_sessionsstic_sessions_ida']);
    }

    /** Volver a guardar sin cambios: la lista se actualiza y las asistencias no se reescriben. */
    public function test_volver_a_guardar_monitores_sin_cambios_solo_toca_la_lista()
    {
        $this->scp->coordEtapa = 'COM';
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array()),
        );
        $this->render('single_stic_pasar_lista_monitores');
        $this->scp->escriturasSueltas = array();
        $antes = count($this->scp->writes);

        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringContainsString('data-pl-saved-ok', $html);
        $nuevas = array_slice($this->scp->writes, $antes);
        $listas = array_filter($nuevas, function ($w) {
            return $w['module'] === 'LIS_listas';
        });
        $this->assertCount(1, $listas, 'una sola escritura de la lista');
        $this->assertTrue(isset(array_values($listas)[0]['data']['id']), 'y es una actualización, no otra lista');
        // Sin cambios, ni una asistencia reescrita: ya están así en el CRM.
        $asistencias = array_filter($nuevas, function ($w) {
            return $w['module'] === 'stic_Attendances';
        });
        $this->assertCount(0, $asistencias);
    }

    /**
     * EL MOTIVO, TAMBIÉN EN LOS MONITORES. La hoja lo dejaba escribir y el
     * guardado lo tiraba. En una reunión de programación es lo que importa: por
     * qué no vino.
     */
    public function test_monitores_guarda_el_motivo_de_la_falta()
    {
        $this->scp->coordEtapa = 'COM';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array('m1' => 'no_justified')),
            'pl_notes' => json_encode(array('m1' => 'Examen en la universidad', 'intruso' => 'no')),
        );
        $html = $this->render('single_stic_pasar_lista_monitores');

        $att = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        }));
        $this->assertCount(1, $att);
        $this->assertSame('no_justified', $att[0]['data']['status']);
        $this->assertSame('Examen en la universidad', $att[0]['data']['description']);
        // Y al releer, la fila lo trae para que la hoja lo enseñe…
        $this->assertStringContainsString('data-motive="Examen en la universidad"', $html);
        // …y lo dice bajo el nombre, detrás del estado.
        $this->assertStringContainsString('Justificada · Examen en la universidad', $html);
        $this->assertStringContainsString('data-pl-saved-ok', $html);
    }

    /** En la lista de los chavales el motivo sigue solo en la hoja. */
    public function test_marcar_no_pinta_el_motivo_bajo_el_nombre()
    {
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_marcar');
        // a2 (Jaume) trae «Se fue antes» del CRM: está en la fila para la hoja…
        $this->assertStringContainsString('data-motive="Se fue antes"', $html);
        // …pero no se dice en la nota de debajo del nombre.
        $this->assertStringNotContainsString('data-motive-note', $html);
    }

    /** El formulario de monitores manda los motivos, como el de los chavales. */
    public function test_el_formulario_de_monitores_lleva_el_campo_de_motivos()
    {
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_pasar_lista_monitores');
        $this->assertStringContainsString('name="pl_notes"', $html);
        $this->assertStringContainsString('data-pl-notes', $html);
    }

    /**
     * La cabecera dice SIEMPRE el alcance (design.md §6.4), también la
     * delegación entera, y el subtítulo cuenta a cuántos hay que repasar: el
     * día ya lo dice el selector de al lado.
     */
    public function test_monitores_la_cabecera_dice_el_alcance_y_cuantos_son()
    {
        $this->scp->coordEtapa = '';
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringContainsString('<span class="pl-title-name">toda la delegación</span>', $html);
        $this->assertStringContainsString('<div class="pl-subtitle">3 monitores</div>', $html);
    }

    /**
     * Un monitor NUEVO llega con la relación apuntando a un grupo comodín («POR
     * DEFINIR») o sin grupo. Quien coordina toda la delegación lo ve —con
     * «Sin grupo asignado»— y puede abrir su ficha; quien coordina una etapa no,
     * porque sin grupo no se sabe de qué etapa es.
     */
    public function test_monitores_sin_grupo_salen_para_toda_la_delegacion()
    {
        $this->scp->coordEtapa = '';
        $html = $this->render('single_stic_pasar_lista_monitores');
        $this->assertStringContainsString('data-contact="m9"', $html);
        $this->assertStringContainsString('<span class="pl-rowsub">Sin grupo asignado</span>', $html);

        $_REQUEST = array('monitor' => 'm9');
        $ficha = $this->render('single_stic_pasar_lista_monitor');
        $this->assertStringNotContainsString('no está en los grupos de tu alcance', $ficha);
    }

    public function test_monitores_sin_grupo_no_salen_a_quien_coordina_una_etapa()
    {
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_pasar_lista_monitores');
        $this->assertStringNotContainsString('data-contact="m9"', $html);
    }

    /**
     * Quien no va por grupos de Pasar Lista (Apoyo, Najar…) sale al final y SIN
     * MARCAR, no en verde: no se espera que venga, y la noticia es saber si ha
     * venido (25/10/2026). Apoyo, desplegado; los demás, plegados en «Otros
     * monitores»; de joven a mayor, y sin fecha al final.
     */
    public function test_monitores_sin_grupo_de_pasar_lista_salen_sin_marcar_y_al_final()
    {
        $this->scp->coordEtapa = '';
        $this->scp->conApoyo = true;
        $html = $this->render('single_stic_pasar_lista_monitores');

        foreach (array('m20', 'm21', 'm22', 'm9') as $id) {
            $this->assertMatchesRegularExpression(
                '/<button[^>]*data-state=""[^>]*data-contact="' . $id . '"[^>]*data-optional|<button[^>]*data-contact="' . $id . '"[^>]*data-optional/',
                $html,
                $id . ' arranca sin marcar'
            );
            $this->assertDoesNotMatchRegularExpression('/data-state="yes"[^>]*data-contact="' . $id . '"/', $html);
        }
        // Los de un grupo de Pasar Lista siguen en verde, sin `data-optional`.
        $this->assertMatchesRegularExpression('/data-state="yes"[^>]*data-contact="m1"/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-contact="m1"[^>]*data-optional/', $html);

        // Ya no hay sección «Sin etapa».
        $this->assertStringNotContainsString('Sin etapa', $html);
        // Apoyo desplegado (no está dentro de ningún <details>) y m22, plegado.
        $posApoyo = strpos($html, 'pl-etapa-title"><span class="pl-etapa-dot" style="background:var(--gray-300)"></span>Apoyo');
        $posOtros = strpos($html, '<details class="pl-fold pl-evmon"><summary class="pl-fold-sum pl-evmon-sum"><span class="pl-evmon-tit">Otros monitores');
        $this->assertNotFalse($posApoyo);
        $this->assertNotFalse($posOtros);
        $this->assertLessThan($posOtros, $posApoyo);
        $this->assertGreaterThan(strpos($html, 'data-contact="m10"'), $posApoyo, 'Apoyo va después de las etapas');
        $this->assertSame(0, substr_count(substr($html, $posApoyo, $posOtros - $posApoyo), '<details'));
        $this->assertGreaterThan($posOtros, strpos($html, 'data-contact="m22"'));
        $this->assertGreaterThan($posOtros, strpos($html, 'data-contact="m9"'));
        // De joven a mayor: Cris (2004) no es de Apoyo aquí (lleva g3), Ana (2000)
        // antes que Bea (sin fecha).
        $this->assertLessThan(strpos($html, 'data-contact="m21"'), strpos($html, 'data-contact="m20"'));
        // Y dicen de qué grupo son, no «Sin grupo asignado».
        $this->assertStringContainsString('<span class="pl-rowsub">Monitores Apoyo</span>', $html);
        $this->assertStringContainsString('<span class="pl-rowsub">Najar</span>', $html);
    }

    /** Sin marca no se escribe nada (ni «vino») ni cuentan en los números. */
    public function test_guardar_no_escribe_a_los_monitores_sin_grupo_de_pasar_lista_sin_marca()
    {
        $this->scp->coordEtapa = '';
        $this->scp->conApoyo = true;
        $this->scp->monitorSinInscripcion = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array('m20' => 'yes')),
        );
        $html = $this->render('single_stic_pasar_lista_monitores');

        $altas = array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances' && !isset($w['data']['id']);
        });
        // m1, m10, m23 (los de grupo, en verde) + m20 (marcado). NO m21, m22, m9.
        $this->assertCount(4, $altas);
        $this->assertStringContainsString('data-pl-saved-ok', $html);
        $listas = array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'LIS_listas';
        });
        $lista = array_values($listas);
        $this->assertSame(4, (int) $lista[0]['data']['n_asistieron']);
        $this->assertSame(0, (int) $lista[0]['data']['n_faltaron']);
    }

    /**
     * Apoyo es de todas las etapas: lo ve también quien coordina solo una. Los
     * demás sin grupo de Pasar Lista (Najar, comodín) no. Y quien lleva un
     * grupo real de OTRA etapa no es «de Apoyo» para esa coordinación.
     */
    public function test_los_de_apoyo_salen_a_quien_coordina_una_etapa()
    {
        $this->scp->coordEtapa = 'COM';
        $this->scp->conApoyo = true;
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringContainsString('data-contact="m20"', $html);
        $this->assertStringContainsString('data-contact="m21"', $html);
        $this->assertStringNotContainsString('data-contact="m22"', $html, 'Najar no pasa lista ni es Apoyo');
        $this->assertStringNotContainsString('data-contact="m9"', $html);
        $this->assertStringNotContainsString('data-contact="m23"', $html, 'lleva un grupo de MIC');
        $this->assertStringNotContainsString('Otros monitores', $html);
    }

    /**
     * En una reunión los monitores sin grupo de Pasar Lista también salen sin
     * marcar («-»): quizá a esa reunión no les toca ir (31/10/2026). Los de un
     * grupo siguen en verde.
     */
    public function test_en_una_reunion_los_monitores_sin_grupo_salen_sin_marcar()
    {
        $this->scp->coordEtapa = '';
        $this->scp->conApoyo = true;
        $_REQUEST = array('reunion' => '1', 'sesion' => 'ru2');
        $html = $this->render('single_stic_pasar_lista_monitores');

        foreach (array('m20', 'm21', 'm22', 'm9') as $id) {
            $this->assertMatchesRegularExpression('/<button[^>]*data-contact="' . $id . '"[^>]*data-optional/', $html, $id);
            $this->assertDoesNotMatchRegularExpression('/data-state="yes"[^>]*data-contact="' . $id . '"/', $html);
        }
        $this->assertMatchesRegularExpression('/data-state="yes"[^>]*data-contact="m1"/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-contact="m1"[^>]*data-optional/', $html);
        $this->assertStringContainsString('Puede que no les toque venir', $html);
    }

    /** Y sin marca no se escribe nada ni cuentan en los números, también en una reunión. */
    public function test_guardar_una_reunion_no_escribe_a_los_monitores_sin_grupo_sin_marca()
    {
        $this->scp->coordEtapa = '';
        $this->scp->conApoyo = true;
        $this->scp->monitorSinInscripcion = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_REQUEST = array('reunion' => '1', 'sesion' => 'ru2');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array('m20' => 'yes')),
        );
        $this->render('single_stic_pasar_lista_monitores');

        $altas = array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances' && !isset($w['data']['id']);
        });
        // m1, m10, m23 (de grupo, en verde) + m20 (marcado). NO m21, m22, m9.
        $this->assertCount(4, $altas);
    }

    /**
     * EN UNA REUNIÓN SE VE A TODOS LOS MONITORES (31/10/2026): quien coordina
     * una etapa ve también los de las demás, sin enlace a su ficha. En la lista
     * semanal, no: ahí solo su alcance.
     */
    public function test_en_una_reunion_quien_coordina_una_etapa_ve_a_todos_los_monitores()
    {
        $this->scp->coordEtapa = 'COM';
        $this->scp->conApoyo = true;

        $_REQUEST = array('reunion' => '1', 'sesion' => 'ru2');
        $html = $this->render('single_stic_pasar_lista_monitores');
        // m10 es del MIC y m9 y m22 no cuelgan de ningún grupo de Pasar Lista.
        foreach (array('m1', 'm10', 'm9', 'm22', 'm23') as $id) {
            $this->assertStringContainsString('data-contact="' . $id . '"', $html, $id . ' sale en la reunión');
        }
        // Los de su alcance llevan enlace a la ficha; los demás, no.
        $this->assertStringContainsString('monitor=m1"', $html);
        $this->assertStringNotContainsString('monitor=m10', $html);
        $this->assertStringNotContainsString('monitor=m22', $html);
        // Y la cabecera no dice «COM»: la lista es de toda la delegación.
        $this->assertMatchesRegularExpression('/<div class="pl-subtitle">[^<]*· toda la delegación<\/div>/', $html);

        // La lista semanal NO cambia.
        $_REQUEST = array();
        $semanal = $this->render('single_stic_pasar_lista_monitores');
        $this->assertStringNotContainsString('data-contact="m10"', $semanal);
        $this->assertStringNotContainsString('data-contact="m22"', $semanal);
    }

    /** Al guardar una reunión, también se escribe a los de otras etapas. */
    public function test_guardar_una_reunion_escribe_a_los_monitores_de_todas_las_etapas()
    {
        $this->scp->coordEtapa = 'COM';
        $this->scp->monitorSinInscripcion = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_REQUEST = array('reunion' => '1', 'sesion' => 'ru2');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array('m10' => 'no_unjustified')),
        );
        $this->render('single_stic_pasar_lista_monitores');

        $lista = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'LIS_listas';
        }));
        // m1 (COM) vino y m10 (MIC), que no es de su alcance, faltó.
        $this->assertSame(1, (int) $lista[0]['data']['n_asistieron']);
        $this->assertSame(1, (int) $lista[0]['data']['n_faltaron']);
    }

    /**
     * LA FICHA Y EL RESUMEN DICEN LO MISMO (31/10/2026). La lista de un grupo
     * del MIC cuelga de la sesión del evento del MIC; la ficha la buscaba en el
     * evento COM cuando quien mira no tiene etapa (coordina todo, o acompaña) y
     * decía «0 de 1» de un grupo que el resumen daba por «todas pasadas».
     */
    public function test_la_ficha_busca_las_listas_de_un_grupo_en_las_sesiones_de_su_etapa()
    {
        $this->scp->eventosSeparados = true;
        $this->scp->coordEtapa = '';
        $this->scp->listas['lmic'] = array(
            'estado' => 'pasada', 'ajmcm_tipo_c' => 'participantes',
            '__sesion' => 'mi1', '__grupo' => 'g3',
        );
        $_REQUEST = array('monitor' => 'm10');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('Listas del M1', $html);
        $this->assertMatchesRegularExpression('/Listas del M1.*?1 de 1/s', $html);
        $this->assertStringNotContainsString('Sin lista', $html);
    }

    /**
     * UNA LISTA DE MONITORES POR ETAPA (06/12/2026). Con MIC y COM en eventos
     * separados, quien coordina toda la delegación pasaba la lista del sábado
     * sobre el COM y los monitores del MIC acababan inscritos en el COM. Ahora
     * elige la etapa: por defecto COM (con Apoyo y los sin grupo), y en la del
     * MIC salen los del MIC, contra las sesiones del MIC.
     */
    public function test_toda_la_delegacion_tiene_una_lista_de_monitores_por_etapa()
    {
        $this->scp->eventosSeparados = true;
        $this->scp->coordEtapa = '';
        $_REQUEST = array();
        $com = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringContainsString('pl-etapa-tabs', $com);
        $this->assertMatchesRegularExpression('/<a class="pl-etapa-tab is-current"[^>]*>COM<\/a>/', $com);
        $this->assertStringContainsString('etapa=MIC', $com);
        $this->assertStringContainsString('data-contact="m1"', $com);
        $this->assertStringNotContainsString('data-contact="m10"', $com);
        $this->assertArrayHasKey('ev-com', $this->scp->inscripcionesPedidas);
        $this->assertArrayNotHasKey('ev-mic', $this->scp->inscripcionesPedidas);

        $this->scp->inscripcionesPedidas = array();
        $_REQUEST = array('etapa' => 'MIC');
        $mic = $this->render('single_stic_pasar_lista_monitores');

        $this->assertMatchesRegularExpression('/<a class="pl-etapa-tab is-current"[^>]*>MIC<\/a>/', $mic);
        $this->assertStringContainsString('data-contact="m10"', $mic);
        $this->assertStringNotContainsString('data-contact="m1"', $mic);
        $this->assertArrayHasKey('ev-mic', $this->scp->inscripcionesPedidas);
        $this->assertArrayNotHasKey('ev-com', $this->scp->inscripcionesPedidas);
        // La cabecera dice de qué etapa es la lista.
        $this->assertStringContainsString('<span class="pl-title-name">MIC</span>', $mic);
    }

    /** Guardar la lista del MIC inscribe a sus monitores en el evento del MIC, no en el COM. */
    public function test_guardar_la_lista_del_mic_inscribe_en_el_evento_del_mic()
    {
        $this->scp->eventosSeparados = true;
        $this->scp->coordEtapa = '';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_REQUEST = array('etapa' => 'MIC', 'sesion' => 'mi1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array('m10' => 'no_unjustified')),
        );
        $this->render('single_stic_pasar_lista_monitores');

        $regs = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Registrations';
        }));
        $this->assertNotEmpty($regs);
        foreach ($regs as $r) {
            $this->assertSame('ev-mic', $r['data']['stic_registrations_stic_eventsstic_events_ida']);
        }
    }

    /** Una etapa que no está en las listas no se cuela: se abre la de por defecto. */
    public function test_una_etapa_inventada_abre_la_lista_por_defecto()
    {
        $this->scp->eventosSeparados = true;
        $this->scp->coordEtapa = '';
        $_REQUEST = array('etapa' => '<script>');
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertMatchesRegularExpression('/<a class="pl-etapa-tab is-current"[^>]*>COM<\/a>/', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    /** Con un solo evento para MIC y COM (el modelo antiguo) no hay selector: una lista. */
    public function test_con_un_evento_para_mic_y_com_no_hay_selector_de_etapa()
    {
        $this->scp->coordEtapa = '';
        $_REQUEST = array();
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringNotContainsString('pl-etapa-tabs', $html);
        $this->assertStringContainsString('data-contact="m1"', $html);
        $this->assertStringContainsString('data-contact="m10"', $html);
    }

    /**
     * LA FICHA MIRA LOS SÁBADOS EN EL EVENTO DE LA ETAPA DEL MONITOR, no en el
     * de quien la abre: la de un monitor del MIC abierta desde toda la
     * delegación iba al COM y no veía lo que le marcaba la coordinación del MIC.
     */
    public function test_la_ficha_mira_los_sabados_en_el_evento_de_su_etapa()
    {
        $this->scp->eventosSeparados = true;
        $this->scp->coordEtapa = '';
        $_REQUEST = array('monitor' => 'm10');
        $this->render('single_stic_pasar_lista_monitor');

        $this->assertArrayHasKey('ev-mic', $this->scp->inscripcionesPedidas);
        $this->assertArrayNotHasKey('ev-com', $this->scp->inscripcionesPedidas);
    }

    /** En una reunión, el título es la reunión. */
    public function test_la_lista_de_una_reunion_lleva_su_nombre_de_titulo()
    {
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('reunion' => '1', 'sesion' => 'ru2');
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringContainsString('<span class="pl-title-code">Programación del 2.º trimestre</span>', $html);
        // En una reunión la lista es de toda la delegación, no de su etapa.
        $this->assertMatchesRegularExpression('/<div class="pl-subtitle">[^<]*· toda la delegación<\/div>/', $html);
    }

    /** La pista de los monitores dice dónde se justifica y se escribe el porqué. */
    public function test_monitores_la_pista_explica_el_motivo()
    {
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_pasar_lista_monitores');
        $this->assertStringContainsString('Mantén pulsado para justificarla y escribir el motivo', $html);
        $this->assertStringNotContainsString('vino / no vino', $html);
    }

    /**
     * LA PORTADA AVISA de la reunión sin pasar, como de una lista de grupo:
     * ámbar, «Recuperar» y directo a la lista de esa reunión.
     */
    public function test_la_portada_avisa_de_la_reunion_sin_pasar()
    {
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_pasar_lista');

        $this->assertStringContainsString('Reunión: Programación del 2.º trimestre', $html);
        $this->assertStringContainsString('single_stic_pasar_lista_monitores&amp;reunion=1&amp;sesion=ru2', $html);
        $this->assertStringContainsString('Recuperar', $html);
    }

    /** Pasada la lista de esa reunión, el aviso desaparece. */
    public function test_la_portada_no_avisa_de_una_reunion_ya_pasada()
    {
        $this->scp->coordEtapa = 'COM';
        $id = $this->scp->set_entry('LIS_listas', array(
            'estado' => 'pasada', 'ajmcm_tipo_c' => 'monitores', 'n_asistieron' => 1, 'n_faltaron' => 0,
        ));
        $this->scp->set_relationship('LIS_listas', $id, 'lis_listas_stic_sessions', array('ru2'));
        $html = $this->render('single_stic_pasar_lista');

        $this->assertStringNotContainsString('Reunión: Programación del 2.º trimestre', $html);
    }

    /**
     * Pasado un mes, la reunión sin lista deja de reclamar en la portada: una
     * suspendida no se puede quitar, y el ámbar se quedaría hasta la siguiente.
     */
    public function test_la_portada_deja_de_avisar_de_una_reunion_de_hace_mas_de_un_mes()
    {
        $this->scp->coordEtapa = 'COM';
        $GLOBALS['__stic_pl_now'] = mktime(17, 0, 0, 12, 20, 2025);   // ru2 fue el 8/11
        $html = $this->render('single_stic_pasar_lista');

        $this->assertStringNotContainsString('Reunión: Programación', $html);
    }

    /** A quien no coordina, ni el bloque ni sus avisos. */
    public function test_la_portada_no_avisa_de_reuniones_a_un_monitor()
    {
        $html = $this->render('single_stic_pasar_lista');
        $this->assertStringNotContainsString('Reunión:', $html);
    }

    /**
     * Ficha: sin inscripción al evento de reuniones, no hay asistencias suyas.
     * Se dice con palabras en vez de «0 de 0».
     */
    public function test_la_ficha_dice_si_aun_no_aparece_en_ninguna_reunion()
    {
        $this->scp->coordEtapa = 'COM';
        $this->scp->reunionSinInscripciones = true;
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('Todavía no aparece en ninguna lista de reunión.', $html);
    }

    /** Y en la home, junto a las dos filas que solo salen si coordinas. */
    public function test_la_home_de_pasar_lista_explica_el_bloque_de_coordinacion()
    {
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_pasar_lista');

        $this->assertStringContainsString('Coordinación', $html);
    }

    /** A un monitor normal no le aparece ni el bloque ni la explicación. */
    public function test_un_monitor_normal_no_ve_el_bloque_de_coordinacion()
    {
        $this->scp->coordEtapa = null;
        $html = $this->render('single_stic_pasar_lista');

        $this->assertStringNotContainsString('single_stic_pasar_lista_reuniones', $html);
    }

    /**
     * EL DETALLE DEL FALLO LO VE TODO EL MUNDO. Estaba reservado a
     * coordinación, y eso convertía cada fallo en un teléfono escacharrado: el
     * monitor decía «no se guarda» y la respuesta del CRM —la que dice qué
     * pasa— no la leía nadie hasta que otra persona lo reproducía.
     */
    public function test_el_detalle_del_fallo_lo_ve_cualquiera()
    {
        // Sin alcance de coordinación: un monitor normal.
        $this->scp->coordEtapa = null;
        $this->scp->failWrites = array('LIS_listas');
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'yes')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString('Detalle técnico del fallo', $html);
        $this->assertStringContainsString('Access Denied', $html);
        // Dentro de un `details` cerrado: quien no quiera abrirlo ve el aviso
        // en castellano y ya está.
        $this->assertStringContainsString('<details', $html);
    }

    /** Y se puede apagar sin tocar código si algún día molesta. */
    public function test_el_detalle_se_puede_apagar_con_un_filtro()
    {
        $GLOBALS['__stic_filters']['sticpa_pl_debug_allowed'] = false;
        $this->scp->failWrites = array('LIS_listas');
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'yes')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringNotContainsString('Detalle técnico del fallo', $html);
        // Pero el aviso en castellano sigue estando: eso no se esconde nunca.
        $this->assertStringContainsString('no se ha guardado del todo', mb_strtolower($html));
    }

    // ---- UX: el paso siguiente y la salida a la ficha --------------------

    /**
     * Tras guardar bien, la pantalla ofrece qué hacer ahora. Antes se quedaba
     * igual que estaba: el monitor había terminado y la aplicación no le decía
     * nada, con el resumen y el árbol a tres toques.
     */
    public function test_tras_guardar_bien_se_ofrece_el_paso_siguiente()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'yes')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString('pl-next', $html);
        $this->assertStringContainsString('Ver el resumen', $html);
        $this->assertStringContainsString('Otro grupo', $html);
    }

    /** Y si el guardado FALLA, no se ofrece nada: sería una burla. */
    public function test_si_falla_el_guardado_no_se_ofrece_el_paso_siguiente()
    {
        $this->scp->failWrites = array('LIS_listas');
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'yes')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringNotContainsString('pl-next-btn', $html);
    }

    /**
     * La hoja de estados lleva salida a la ficha. Al marcar una falta, lo
     * siguiente que se quiere es el teléfono de casa — y la hoja tapa la
     * pantalla, así que la flecha de la fila queda detrás.
     */
    public function test_la_hoja_lleva_salida_a_la_ficha()
    {
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString('data-pl-sheet-ficha', $html);
        $this->assertStringContainsString('Ficha y teléfonos', $html);
    }

    // ---- La lista de monitores: por etapa y por curso --------------------

    /**
     * Treinta monitores seguidos no se leen. Se parten en las mismas secciones
     * que el árbol y con el mismo punto de color: MIC arriba (rojo), COM
     * debajo (verde).
     */
    public function test_monitores_se_parte_por_etapa_con_los_mic_arriba()
    {
        $this->scp->coordEtapa = '';   // alcance amplio: MIC y COM
        $html = $this->render('single_stic_pasar_lista_monitores');

        $mic = strpos($html, '>MIC<');
        $com = strpos($html, '>COM<');
        if ($mic === false || $com === false) {
            $this->markTestSkipped('el doble no tiene monitores de las dos etapas');
        }
        $this->assertLessThan($com, $mic, 'los del MIC van arriba');
        $this->assertStringContainsString('pl-etapa-dot', $html);
    }

    /**
     * El curso escolar es TEXTO LIBRE en el CRM, así que ordenar alfabéticamente
     * pone «1º ESO» antes que «4º Primaria» — justo al revés de como se lee una
     * lista de grupos.
     */
    public function test_el_curso_se_ordena_como_se_lee()
    {
        $r = function ($t) { return sticpa_pl_curso_rank($t); };

        // Primaria antes que ESO, y dentro por número.
        $this->assertLessThan($r('5º Primaria'), $r('4º Primaria'));
        $this->assertLessThan($r('1 ESO'), $r('6º Primaria'));
        $this->assertLessThan($r('1º Bachillerato'), $r('4º ESO'));
        // Valenciano y castellano, lo mismo.
        $this->assertSame($r('6º Primaria'), $r('6é Primària'));
        $this->assertSame($r('2º Bachillerato'), $r('2n Batxillerat'));
        // Lo que no se reconoce va al final, pero no se pierde.
        $this->assertGreaterThan($r('2º Bachillerato'), $r('Adultos'));
        $this->assertGreaterThan($r('Adultos'), $r('Vete a saber'));
        // Y sin curso, al final del todo pero antes que lo ilegible.
        $this->assertGreaterThan($r('2º Bachillerato'), $r(''));
    }

    // ---- La casilla de «este grupo entra en Pasar Lista» -----------------

    /**
     * LA REGLA DE SEGURIDAD. El día que se cree el campo en el CRM estará vacío
     * en los ~150 grupos: si el filtro actuara, Pasar Lista se quedaría SIN UN
     * SOLO GRUPO y parecería que se ha roto todo.
     */
    public function test_sin_ninguna_casilla_marcada_no_se_esconde_nada()
    {
        $this->scp->gruposActivos = null;   // el campo, vacío en todos
        $groups = sticpa_pl_groups($this->scp);

        $this->assertCount(4, $groups);
        $this->assertSame(0, sticpa_pl_grupos_ocultos($this->scp));
    }

    /** Y en cuanto alguien marca, salen solo los marcados. */
    public function test_con_casillas_marcadas_solo_salen_esos()
    {
        $this->scp->gruposActivos = array('g1', 'g3');
        $groups = sticpa_pl_groups($this->scp);

        $this->assertSame(array('g1', 'g3'), array_keys($groups));
        // Y se sabe cuántos quedan fuera, para poder decirlo.
        $this->assertSame(2, sticpa_pl_grupos_ocultos($this->scp));
    }

    /**
     * El árbol lo dice, en vez de dejar que alguien busque un grupo que no ve.
     * Pero como NOTA AL PIE: gris, pequeña y al final. Es un dato que hay que
     * poder saber, no un aviso que compita con la lista de grupos.
     */
    public function test_el_arbol_avisa_de_los_grupos_no_marcados()
    {
        $this->scp->gruposActivos = array('g1');
        $html = $this->render('single_stic_pasar_lista_grupos');

        $this->assertStringContainsString('sin marcar para Pasar Lista', $html);
        $this->assertStringContainsString('3 grupos', $html);
        $this->assertStringContainsString('pl-footnote', $html);
        // Y al final: después de la lista de grupos, no antes.
        $this->assertGreaterThan(strpos($html, 'pl-group'), strpos($html, 'pl-footnote'));
    }

    /**
     * Una casilla de SuiteCRM llega de muchas formas según por dónde salga.
     * Tratar solo `'1'` como sí escondería grupos que están marcados.
     */
    public function test_la_casilla_se_entiende_en_todas_sus_formas()
    {
        foreach (array('1', 'on', 'true', 'yes', 'checked', 'On', 'TRUE') as $si) {
            $this->assertTrue(sticpa_pl_bool_crm($si), $si . ' es sí');
        }
        foreach (array('', '0', 'off', 'false', 'no', null) as $no) {
            $this->assertFalse(sticpa_pl_bool_crm($no), var_export($no, true) . ' es no');
        }
    }

    /** Y se puede apagar del todo mientras el campo no exista en el CRM. */
    public function test_el_campo_se_puede_apagar_con_un_filtro()
    {
        $GLOBALS['__stic_filters']['sticpa_pl_has_grupo_activo'] = false;
        $this->scp->gruposActivos = array('g1');
        $groups = sticpa_pl_groups($this->scp);

        $this->assertCount(4, $groups, 'apagado, no filtra nada');
    }

    /**
     * LA FAMILIA, POR LOS CAMPOS PLANOS. Sin esto la ficha no sirve para nada
     * un sábado: sin familia no hay teléfonos, y el teléfono es lo que se busca
     * cuando un chaval no ha venido.
     *
     * El código pedía `stic_personal_environment_contacts_1contacts_idb`, que
     * NO EXISTE (los dos lados acaban en `_ida`), y leía los datos solo del
     * enlace anidado, que esta instancia no puebla. Resultado: bloque de
     * familia vacío en TODAS las fichas, sin un aviso.
     */
    public function test_la_familia_sale_por_los_campos_planos()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('Solete Mesado', $html, 'la familia tiene que salir');
        $this->assertStringContainsString('600 333 444', $html, 'y con su teléfono');
        // El parentesco, traducido: el CRM lo guarda en inglés.
        $this->assertStringContainsString('Madre', $html);
        $this->assertStringNotContainsString('mother', $html);
    }

    /** Y los familiares se leen en UNA consulta, no una por persona. */
    public function test_la_familia_se_lee_en_una_sola_consulta()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $this->render('single_stic_pasar_lista_ficha');

        $contactos = array_filter($this->scp->calls, function ($c) {
            return $c === 'getRecordsModule:Contacts';
        });
        $this->assertLessThanOrEqual(1, count($contactos));
    }

    /**
     * LO QUE DE VERDAD SE PAGA SON LOS VIAJES DE IDA Y VUELTA, no las consultas.
     *
     * Ocho consultas en fila a 400 ms son más de tres segundos de espera pura.
     * Las mismas ocho en dos tandas son menos de uno. `CosteLlamadasTest` cuenta
     * consultas —que también importan— y este test cuenta TANDAS, que es lo que
     * nota un monitor el sábado.
     */
    public function test_marcar_agrupa_sus_consultas_en_tres_tandas()
    {
        $_REQUEST = array('grupo' => 'g1');
        $this->render('single_stic_pasar_lista_marcar');

        // TRES desde el plan 042 (VEL-2): las asistencias de la sesión y las
        // rachas iban en fila después de las dos primeras.
        $this->assertCount(3, $this->scp->batches, 'tres tandas: lo independiente, lo que depende del evento y el estado');
        $this->assertSame(4, $this->scp->batches[0], 'grupos, relaciones, eventos y listas van juntos');
        $this->assertSame(2, $this->scp->batches[1], 'sesiones e inscripciones van juntas');
        $this->assertSame(2, $this->scp->batches[2], 'asistencias de la sesión y rachas van juntas');
        // Y nada suelto después: con los enlaces bien, todo va en tandas.
        $this->assertSame(array_sum($this->scp->batches), count($this->scp->calls));

        // Y el total de consultas no ha subido por paralelizar.
        $this->assertLessThanOrEqual(10, count($this->scp->calls));
    }

    /**
     * GUARDAR NO RELEE EN FILA (plan 042, VEL-2). Tras escribir se tira la
     * caché de estado y la pantalla vuelve a leer asistencias, listas y rachas
     * para comprobar el guardado (plan 033). Las tres van en UNA tanda: la
     * comprobación sigue entera, solo se espera una vez.
     */
    public function test_guardar_relee_el_estado_en_una_sola_tanda()
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_REQUEST = array('grupo' => 'g1', 'sesion' => 's3');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => json_encode(array('c1' => 'yes', 'c2' => 'no_unjustified')),
        );
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString('data-pl-saved-ok', $html);
        $this->assertSame(array(4, 2, 3), $this->scp->batches, 'la relectura: asistencias, rachas y listas, juntas');
        // Lo único suelto es la lectura de antes de escribir (qué asistencias
        // existen ya), que es la que decide crear o actualizar.
        $this->assertLessThanOrEqual(1, count($this->scp->calls) - array_sum($this->scp->batches));
    }

    /** Lo mismo en la pantalla de monitores, que era la más lenta. */
    public function test_monitores_agrupa_sus_consultas_en_tandas()
    {
        $this->scp->coordEtapa = 'COM';
        $this->render('single_stic_pasar_lista_monitores');

        $this->assertNotEmpty($this->scp->batches);
        // Tres tandas: lo independiente, lo que depende del evento, y las dos
        // lecturas de asistencias —la de la sesión y la del curso entero para
        // los avisos—, que van DESPUÉS del guardado y por eso no caben en la
        // segunda. Tres viajes, no siete consultas en fila.
        $this->assertLessThanOrEqual(3, count($this->scp->batches));
        // Y la mayoría de sus consultas viajan agrupadas.
        $this->assertGreaterThanOrEqual(7, array_sum($this->scp->batches));
    }

    /**
     * Y con la paralelización apagada todo sigue funcionando: es la red de
     * seguridad para un hosting sin `curl_multi`.
     */
    public function test_sin_paralelizar_la_pantalla_sigue_pintando()
    {
        $GLOBALS['__stic_filters']['sticpa_pl_paralelo'] = false;
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertSame(array(), $this->scp->batches, 'ni una tanda');
        $this->assertStringContainsString('data-pl-marcar', $html);
        $this->assertStringContainsString('Solete', $html);
    }

    /**
     * EL 1+N QUE HACÍA ETERNA LA PANTALLA DE MONITORES.
     *
     * `sticpa_pl_group_people()` caía al respaldo por grupo cuando ESE grupo
     * salía vacío, y coordinación recorre todos los grupos de su alcance: con
     * ~150 grupos en el CRM (casi todos históricos y vacíos) eran decenas de
     * llamadas para pintar doce monitores.
     *
     * La condición correcta es «el mapa de relaciones no sirve», no «este grupo
     * está vacío». Este test lo fija: con el mapa bueno, NO se pregunta por
     * ningún grupo, aunque haya grupos vacíos en el alcance (g2 lo está).
     */
    public function test_monitores_no_pregunta_grupo_a_grupo()
    {
        $this->scp->coordEtapa = 'COM';
        $this->render('single_stic_pasar_lista_monitores');

        $porGrupo = array_filter($this->scp->calls, function ($c) {
            return $c === 'ajmcm_GRUPOS:ajmcm_grupos_stic_contacts_relationships';
        });
        $this->assertSame(array(), array_values($porGrupo), 'ni una consulta por grupo');
        // Y ninguna llamada repetida: todas son de colección.
        $this->assertSame(
            array(),
            array_filter(array_count_values($this->scp->calls), function ($n) { return $n > 1; }),
            'ninguna consulta se repite: sería un 1+N'
        );
    }

    /**
     * Un grupo que se PINTA y sale vacío sí vuelve a preguntar: cuesta UNA
     * llamada y es lo que rescata a un grupo que existe pero cuya gente no vino
     * en el mapa de la delegación. Quitar esto dejó a C1 sin participantes un
     * sábado; el problema nunca fue el respaldo, fue el bucle.
     */
    public function test_un_grupo_vacio_que_se_pinta_vuelve_a_preguntar()
    {
        $antes = count($this->scp->calls);
        $people = sticpa_pl_group_people($this->scp, 'g2');
        $nuevas = array_slice($this->scp->calls, $antes);

        $this->assertSame(array(), $people['participants']);
        $this->assertContains('ajmcm_GRUPOS:ajmcm_grupos_stic_contacts_relationships', $nuevas);
    }

    /** Pero la puerta del bucle NO pregunta nunca: ahí es donde era un 1+N. */
    public function test_la_puerta_del_bucle_no_pregunta_por_grupo()
    {
        $antes = count($this->scp->calls);
        sticpa_pl_group_people_bulk($this->scp, 'g2');
        $nuevas = array_slice($this->scp->calls, $antes);

        $this->assertNotContains('ajmcm_GRUPOS:ajmcm_grupos_stic_contacts_relationships', $nuevas);
    }

    /** Y el filtro vuelve a su sitio: el siguiente grupo sí puede preguntar. */
    public function test_la_puerta_del_bucle_no_deja_el_filtro_puesto()
    {
        sticpa_pl_group_people_bulk($this->scp, 'g2');

        $antes = count($this->scp->calls);
        sticpa_pl_group_people($this->scp, 'g2');
        $nuevas = array_slice($this->scp->calls, $antes);
        $this->assertContains('ajmcm_GRUPOS:ajmcm_grupos_stic_contacts_relationships', $nuevas);
    }

    /**
     * Pero si el mapa NO sirve (la instancia no devuelve enlaces ni campos
     * planos), el respaldo tiene que seguir saltando: sin él un monitor se
     * queda sin poder pasar lista un sábado.
     */
    public function test_si_el_mapa_no_sirve_el_respaldo_sigue_saltando()
    {
        $this->scp->sinEnlaces = true;
        $people = sticpa_pl_group_people($this->scp, 'g1');
        $this->assertNotEmpty($people['participants'], 'el respaldo por grupo tiene que salvar la pantalla');
        $this->assertContains('ajmcm_GRUPOS:ajmcm_grupos_stic_contacts_relationships', $this->scp->calls);
    }

    /**
     * LA LISTA DE MONITORES SE ESCRIBE. Antes se guardaban las asistencias y no
     * quedaba constancia de que la lista se hubiera pasado: no había forma de
     * saber si un sábado nadie la pasó o si la pasaron y no vino nadie.
     *
     * Lleva `ajmcm_tipo_c = monitores` y NO lleva grupo: el alcance de
     * coordinación es la etapa, no un grupo.
     */
    public function test_la_lista_de_monitores_se_escribe_con_su_tipo()
    {
        $this->scp->coordEtapa = 'COM';
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array('m1' => 'no_unjustified')),
        );
        $this->render('single_stic_pasar_lista_monitores');

        $listas = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'LIS_listas';
        }));
        $this->assertCount(1, $listas);
        $this->assertSame('monitores', $listas[0]['data']['ajmcm_tipo_c']);
        $this->assertSame('pasada', $listas[0]['data']['estado']);
        $this->assertSame(0, $listas[0]['data']['n_asistieron']);
        $this->assertSame(1, $listas[0]['data']['n_faltaron']);

        // Enlazada a la sesión, y a NINGÚN grupo.
        $links = array_values(array_filter($this->scp->relationships, function ($r) {
            return $r['module'] === 'LIS_listas';
        }));
        $cuales = array_column($links, 'link');
        $this->assertContains('lis_listas_stic_sessions', $cuales);
        $this->assertNotContains('lis_listas_ajmcm_grupos', $cuales);
    }

    /** Y al volver a guardar se ACTUALIZA la misma, no se duplica. */
    public function test_la_lista_de_monitores_no_se_duplica()
    {
        $this->scp->coordEtapa = 'COM';
        $post = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array('m1' => 'no_unjustified')),
        );

        $_POST = $post;
        $this->render('single_stic_pasar_lista_monitores');
        $primera = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'LIS_listas';
        }));
        $this->assertArrayNotHasKey('id', $primera[0]['data'], 'la primera se crea');

        // Segundo guardado, ahora sin faltas.
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array()),
        );
        $this->render('single_stic_pasar_lista_monitores');

        $listas = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'LIS_listas';
        }));
        $this->assertCount(2, $listas, 'dos escrituras, no dos listas');
        $this->assertNotEmpty($listas[1]['data']['id'], 'la segunda actualiza la primera');
        $this->assertSame(1, $listas[1]['data']['n_asistieron']);
        $this->assertSame(0, $listas[1]['data']['n_faltaron']);
    }

    /** Y la pantalla lo dice al volver a entrar: evita pasarla dos veces. */
    public function test_monitores_dice_que_la_lista_ya_esta_pasada()
    {
        $this->scp->coordEtapa = 'COM';
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_monitores'),
            'pl_marks' => json_encode(array()),
        );
        $this->render('single_stic_pasar_lista_monitores');

        // Segunda visita, sin guardar nada.
        $_POST = array();
        $html = $this->render('single_stic_pasar_lista_monitores');
        $this->assertStringContainsString('ya está pasada', $html);
        $this->assertStringContainsString('1 vinieron, 0 faltas', $html);
    }

    /**
     * La ficha del monitor: el ORDEN es el diseño.
     *
     * Primero cómo va, y el certificado de delitos sexuales dentro de «En
     * regla», no abriendo la pantalla. Es lo que pidió el propietario y es lo
     * que distingue esta ficha del CRM, así que se prueba el orden y no solo
     * que los textos estén.
     */
    public function test_ficha_del_monitor()
    {
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        /* EL ORDEN COMPLETO, que es el que dictó el propietario:
         *   cómo va → sus grupos → seguimientos → por dónde ha pasado → papeleo
         * El papeleo va al final entero, y dentro de él «En regla» abre y los
         * datos de padrón cierran. */
        /* Con el `>` delante: son CABECERAS de sección, no texto suelto. Sin él,
         * «Formación» acertaba en «Formación en protección del menor», que está
         * dentro de «En regla», y el test daba por desordenada una pantalla que
         * estaba bien. */
        $orden = array(
            '>Cómo va este curso<',
            '>Sus grupos<',
            '>Seguimientos<',
            '>Por dónde ha pasado<',
            '>En regla<',
            '>Datos MCM<',
            '>Formación<',
            '>Datos personales<',
        );
        $anterior = -1;
        foreach ($orden as $seccion) {
            $donde = strpos($html, $seccion);
            $this->assertNotFalse($donde, 'falta la sección «' . $seccion . '»');
            $this->assertGreaterThan(
                $anterior,
                $donde,
                '«' . $seccion . '» está fuera de sitio'
            );
            $anterior = $donde;
        }
        // Y el certificado, dentro del papeleo y no abriendo la pantalla.
        $this->assertLessThan(
            strpos($html, 'Certificado de delitos sexuales'),
            strpos($html, 'Cómo va este curso'),
            'el certificado ya no abre la ficha'
        );

        // Formación, con el descuadre del DAT sin archivo.
        $this->assertStringContainsString('2021 - EADB', $html);
        $this->assertStringContainsString('sin archivo', $html);
        // FA dice 'no', así que no sale.
        $this->assertStringNotContainsString('>FA', $html);
        // Un monitor es un adulto: ni familia ni salud.
        $this->assertStringNotContainsString('Salud', $html);
        $this->assertStringNotContainsString('Alergias', $html);
        // Y el año de "monitor desde", sin el 1 de enero.
        $this->assertStringContainsString('2012', $html);
        $this->assertStringNotContainsString('2012-01-01', $html);
    }

    /** «En regla»: cuenta lo que falta, y un permiso no dado NO es una falta. */
    public function test_ficha_del_monitor_en_regla()
    {
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        // Solo el código de conducta está a cero de las OBLIGACIONES.
        $this->assertStringContainsString('falta 1', $html);
        $this->assertStringContainsString('pl-chk--bad', $html);
        // La cesión de imágenes tampoco está dada, pero es un permiso: gris, no
        // rojo, y con su explicación. Si esto se pintara en rojo, la ficha
        // diría que alguien incumple algo por haber dicho que no a una foto.
        $this->assertStringContainsString('pl-chk--opt', $html);
        $this->assertStringContainsString('No lo ha autorizado', $html);
        // Lo que sí está, con su check: la lista se enseña entera.
        $this->assertStringContainsString('Autorizó a pedirlo cada año', $html);
        $this->assertStringContainsString('Acuerdo de confidencialidad', $html);
    }

    /**
     * Las tres pistas de cuadraditos, y la regla que las gobierna.
     *
     * El monitor del doble tiene: sábados con una sesión sin marcar (s2), dos
     * reuniones (vino a una) y una lista pasada por él de tres sábados.
     */
    public function test_ficha_del_monitor_pistas_de_seguimiento()
    {
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        // SÁBADOS: vino a 1 y faltó a 1 de las DOS marcadas → 50 %. El hueco de
        // s2 no cuenta: si contara serían 33 % y sería una falta que nadie ha
        // registrado.
        $this->assertStringContainsString('Sábados', $html);
        $this->assertStringContainsString('50<i>%</i>', $html);
        $this->assertStringContainsString('Vino a 1 de 2', $html);
        $this->assertStringContainsString('sin marcar, fuera de la cuenta', $html);
        $this->assertStringContainsString('pl-sq--none', $html);

        // REUNIONES: separadas y con fracción, no con porcentaje. Con cuatro al
        // año, un 75 % suena a nota y es una sola falta.
        $this->assertStringContainsString('Reuniones', $html);
        $this->assertStringContainsString('1 de 2', $html);

        // LISTAS: la que pasó él en verde, y el aviso de que la puede pasar
        // cualquiera que cubra el sábado.
        $this->assertStringContainsString('Listas del C1', $html);
        $this->assertStringContainsString('pl-sq--suya', $html);
        $this->assertStringContainsString('quien cubra ese sábado', $html);
    }

    /** Sus grupos: el que lleva y el suyo, con los números calculados en vivo. */
    public function test_ficha_del_monitor_sus_grupos()
    {
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('Sus grupos', $html);
        // El que lleva, con enlace a su lista y los recuentos del mapa de
        // relaciones (3 chavalines en g1: c1, c2 y la del rol `grupo`).
        $this->assertStringContainsString('pl-grp-role--lleva', $html);
        $this->assertStringContainsString('3 chavalines', $html);
        $this->assertStringContainsString('single_stic_pasar_lista_marcar&amp;grupo=g1', $html);
        // Y el suyo, el COM-LC, que en el CRM está en otra pestaña y aquí no.
        $this->assertStringContainsString('pl-grp-role--suyo', $html);
        $this->assertStringContainsString('Ruah', $html);
        $this->assertStringContainsString('desde 2022', $html);
    }

    /**
     * El histórico: curso a curso, con quién estaba, y SIN la relación de
     * pertenencia repetida en cada año.
     */
    public function test_ficha_del_monitor_historico()
    {
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('Por dónde ha pasado', $html);
        $this->assertStringContainsString('2025-2026', $html);
        $this->assertStringContainsString('2024-2025', $html);
        // El curso pasado llevaba los MIC, y con Jaime.
        $this->assertStringContainsString('con Jaime Bort', $html);
        // Su relación `grupo` va de 2022 a hoy: si el histórico la incluyera,
        // habría un 2022-2023 y un 2023-2024 con solo «Ruah», que es ruido.
        $this->assertStringNotContainsString('2022-2023', $html);
        $this->assertStringNotContainsString('2023-2024', $html);
        // El curso de ahora, marcado.
        $this->assertStringContainsString('pl-hist-item--now', $html);
    }

    /**
     * El contacto no repite el móvil, y el otro teléfono no ocupa una fila.
     *
     * Los dos botones grandes de arriba YA son el móvil. Una fila más con el
     * mismo número debajo es el mismo dato dos veces empujando hacia abajo lo
     * que sí se viene a leer.
     */
    public function test_ficha_del_monitor_contacto_en_una_linea()
    {
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        // Los dos botones grandes, sí.
        $this->assertStringContainsString('pl-contact-btn--wa', $html);
        $this->assertStringContainsString('tel:600000093', $html);
        // Pero NO una fila «Móvil» repitiendo el número.
        $this->assertStringNotContainsString('>Móvil<', $html);

        // El correo se LEE: va en texto, en su propia fila y con etiqueta.
        $this->assertStringContainsString('pl-contactrow', $html);
        $this->assertStringContainsString('david@movimientoconsolacion.com', $html);
        // Y SE COPIA DE UN TOQUE, que es lo que se hace con un correo: pegarlo
        // en otro sitio. El valor va en el `data-`, no se lee del DOM, porque
        // ahí está recortado con puntos suspensivos.
        $this->assertStringContainsString('data-pl-copy="david@movimientoconsolacion.com"', $html);

        // El otro teléfono, EN SU PROPIA FILA Y CON SU ETIQUETA. Antes era un
        // botón redondo sin texto al lado del correo: se leía como «llamar a
        // esta persona» cuando es justo lo contrario —es el teléfono de una
        // urgencia— y de paso partía el correo en dos líneas.
        $this->assertStringContainsString('tel:964200300', $html);
        $this->assertStringContainsString('964 200 300', $html);
        $this->assertStringContainsString('Otro teléfono', $html);
        $this->assertStringNotContainsString('>Emergencias<', $html);
    }

    /**
     * Sin seguimientos: un vacío tranquilo, y el formulario detrás de un botón.
     *
     * Cuatro campos desplegados al final de la ficha son cuatro campos que hay
     * que pasar cada vez que se abre a alguien, y se escribe una nota de cada
     * veinte visitas.
     */
    public function test_ficha_del_monitor_seguimientos_vacios()
    {
        $this->asOtherPerson();
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('pl-empty', $html);
        $this->assertStringContainsString('Nada apuntado este curso', $html);
        // Ni icono de aviso ni la frase de antes, que sonaba a que faltaba algo.
        $this->assertStringNotContainsString('Todavía no hay seguimientos', $html);
        // El formulario existe, pero escondido detrás del botón.
        $this->assertStringContainsString('Escribir un seguimiento', $html);
        $this->assertStringContainsString('id="pl-seg-form"', $html);
        $this->assertMatchesRegularExpression('/<form[^>]*id="pl-seg-form"[^>]*hidden/', $html);
    }

    /**
     * Solo los de ESTE curso, y un enlace para traer los del anterior.
     *
     * El CRM los devuelve todos en la misma lectura, así que traer los de antes
     * no cuesta ninguna consulta: lo único que cambia es el filtro.
     */
    /**
     * EL BOTÓN DE REFRESCAR EN LAS DOS FICHAS (plan del middleware, fase 1:
     * faltaba en la ficha). Lleva a la misma pantalla con `refrescar=1`, y eso
     * tira la caché antes de leer nada.
     */
    public function test_las_dos_fichas_tienen_boton_de_refrescar_que_tira_la_cache()
    {
        $_GET = $_REQUEST = array('internalpage' => 'single_stic_pasar_lista_ficha', 'participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');
        $this->assertStringContainsString('href="?internalpage=single_stic_pasar_lista_ficha&amp;participante=c1&amp;grupo=g1&amp;refrescar=1"', $html);

        $antes = sticpa_pl_cache_gen('struct', 'deleg-castellon');
        $_GET['refrescar'] = $_REQUEST['refrescar'] = '1';
        $this->render('single_stic_pasar_lista_ficha');
        $this->assertSame($antes + 1, sticpa_pl_cache_gen('struct', 'deleg-castellon'));

        $this->asOtherPerson();
        $this->scp->coordEtapa = 'COM';
        $_GET = $_REQUEST = array('internalpage' => 'single_stic_pasar_lista_monitor', 'monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');
        $this->assertStringContainsString('href="?internalpage=single_stic_pasar_lista_monitor&amp;monitor=m1&amp;refrescar=1"', $html);
        $_GET = array();
    }

    /**
     * Y en Reuniones (fase 1 del middleware): una reunión creada en el CRM no
     * salía hasta que caducaba la caché de estructura, una hora. Vuelve a la
     * misma puerta por la que se entró (`desde`).
     */
    public function test_reuniones_tiene_boton_de_refrescar_que_tira_la_cache()
    {
        $this->scp->coordEtapa = 'COM';
        $_GET = $_REQUEST = array('internalpage' => 'single_stic_pasar_lista_reuniones', 'desde' => 'coordinacion');
        $html = $this->render('single_stic_pasar_lista_reuniones');
        $this->assertStringContainsString('href="?internalpage=single_stic_pasar_lista_reuniones&amp;desde=coordinacion&amp;refrescar=1"', $html);

        $antes = sticpa_pl_cache_key('structure', $this->scp);
        $_GET['refrescar'] = $_REQUEST['refrescar'] = '1';
        $this->render('single_stic_pasar_lista_reuniones');
        $this->assertNotSame($antes, sticpa_pl_cache_key('structure', $this->scp));
        $_GET = array();
    }

    public function test_ficha_del_monitor_seguimientos_solo_de_este_curso()
    {
        $this->asOtherPerson();
        $this->scp->coordEtapa = 'COM';
        $this->scp->seguimientos = array(
            array('type' => 'mcm_incidencia', 'texto' => 'LO DE ESTE CURSO', 'fecha' => '2025-11-08 12:00:00'),
            array('type' => 'mcm_incidencia', 'texto' => 'LO DEL CURSO PASADO', 'fecha' => '2025-02-14 12:00:00'),
        );

        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');
        $this->assertStringContainsString('LO DE ESTE CURSO', $html);
        $this->assertStringNotContainsString('LO DEL CURSO PASADO', $html);
        $this->assertStringContainsString('Ver también los de 2024-2025', $html);

        // Y con el enlace pulsado, los dos.
        $_REQUEST = array('monitor' => 'm1', 'seg' => 'antes');
        $html = $this->render('single_stic_pasar_lista_monitor');
        $this->assertStringContainsString('LO DE ESTE CURSO', $html);
        $this->assertStringContainsString('LO DEL CURSO PASADO', $html);
        $this->assertStringContainsString('Ver solo los de 2025-2026', $html);
    }

    /** Sin nada de antes, no se ofrece traer nada de antes. */
    public function test_ficha_del_monitor_sin_cursos_anteriores_no_hay_enlace()
    {
        $this->asOtherPerson();
        $this->scp->coordEtapa = 'COM';
        $this->scp->seguimientos = array(
            array('type' => 'mcm_incidencia', 'texto' => 'Solo esto', 'fecha' => '2025-11-08 12:00:00'),
        );
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');
        $this->assertStringNotContainsString('Ver también los de', $html);
    }

    /** No se abre la ficha de un monitor fuera del alcance cambiando la URL. */
    public function test_ficha_de_monitor_fuera_del_alcance()
    {
        $this->scp->coordEtapa = 'MIC';   // el monitor del doble está en un grupo COM
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');
        $this->assertStringContainsString('no está en los grupos de tu alcance', $html);
    }

    /**
     * LA FICHA DICE POR QUÉ FALTÓ A UNA REUNIÓN. Con tres o cuatro al año, una
     * falta a una reunión de programación se habla, y lo primero que se
     * pregunta es el porqué: va debajo de sus cuadraditos, una por línea.
     */
    public function test_la_ficha_dice_por_que_falto_a_una_reunion()
    {
        $this->scp->coordEtapa = 'COM';
        $this->scp->attDesc['ar2'] = 'Examen en la universidad';
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('pl-track-faltas', $html);
        $this->assertStringContainsString('Programación del 2.º trimestre', $html);
        $this->assertStringContainsString('No vino: Examen en la universidad', $html);
        // Y el cuadradito lo lleva en su título.
        $this->assertStringContainsString('No vino · Examen en la universidad', $html);
    }

    /** Sin motivo también se dice: que no conste es un dato. */
    public function test_una_falta_a_reunion_sin_motivo_se_dice()
    {
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('No vino: sin motivo', $html);
        // A la que vino no se la nombra: la lista es de faltas.
        $this->assertStringNotContainsString('Programación del 1.er trimestre</span>', $html);
    }

    /** Reuniones: se crean con nombre, día, hora y duración. */
    public function test_crear_una_reunion()
    {
        $this->scp->coordEtapa = 'COM';
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_reuniones'),
            'pl_reunion_name' => 'Programación 2.º trimestre',
            'pl_reunion_date' => '2026-01-17',
            'pl_reunion_time' => '19:00',
            'pl_reunion_hours' => '2',
        );
        $html = $this->render('single_stic_pasar_lista_reuniones');

        $this->assertStringContainsString('Reunión creada', $html);

        // El evento de reuniones del curso YA existe —es lo normal a partir de
        // la segunda reunión—, así que no se crea otro. Crear un segundo evento
        // con el mismo nombre partiría el histórico de asistencia en dos.
        $events = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Events';
        }));
        $this->assertSame(array(), $events, 'no se duplica el evento del curso');

        $sessions = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Sessions';
        }));
        $this->assertCount(1, $sessions);
        $this->assertSame('Programación 2.º trimestre', $sessions[0]['data']['name']);
        // Hora LOCAL con formato Y-m-d H:i:s: en ISO con desplazamiento la API
        // la ignora y pone la hora actual.
        $this->assertSame('2026-01-17 19:00:00', $sessions[0]['data']['start_date']);
        $this->assertSame('2026-01-17 21:00:00', $sessions[0]['data']['end_date']);
    }

    /**
     * La lista de reuniones dice cuáles están pasadas, y con qué números, sin
     * tener que entrar en cada una. Sale del índice de listas que ya se lee en
     * la misma tanda: ni una consulta más.
     */
    public function test_reuniones_dice_que_lista_esta_pasada()
    {
        $this->scp->coordEtapa = 'COM';
        $id = $this->scp->set_entry('LIS_listas', array(
            'estado' => 'pasada', 'ajmcm_tipo_c' => 'monitores',
            'n_asistieron' => 11, 'n_faltaron' => 3,
        ));
        $this->scp->set_relationship('LIS_listas', $id, 'lis_listas_stic_sessions', array('ru1'));
        $this->scp->writes = array();
        $this->scp->relationships = array();

        $html = $this->render('single_stic_pasar_lista_reuniones');

        // Con el MISMO idioma que el historial de un grupo: el círculo ✓ y los
        // números en la línea de debajo…
        $this->assertStringContainsString('11 vinieron · 3 faltas', $html);
        $this->assertStringContainsString('pl-done--yes', $html);
        // …la otra ya celebrada, pendiente (círculo vacío)…
        $this->assertStringContainsString('sin pasar', $html);
        $this->assertStringContainsString('pl-done--no', $html);
        // …y la que viene, sin círculo: no se debe nada todavía.
        $this->assertStringContainsString('todavía no ha llegado', $html);
        $this->assertSame(2, substr_count($html, 'class="pl-done '));
    }

    /**
     * A esta pantalla se viene a ELEGIR una reunión: el alta va detrás de un
     * botón secundario, y el único botón de marca deja de ser «Crear reunión».
     */
    public function test_reuniones_el_alta_va_detras_de_un_boton()
    {
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_pasar_lista_reuniones');

        $this->assertStringContainsString('data-pl-seg-add', $html);
        $this->assertMatchesRegularExpression('/<form[^>]*id="pl-reu-form"[^>]*\bhidden\b/', $html);
        // El foco va al nombre al abrir.
        $this->assertStringContainsString('name="pl_reunion_name" required maxlength="120" data-pl-seg-first', $html);
        // Y el alcance, en la cabecera.
        $this->assertStringContainsString('<span class="pl-title-name">COM</span>', $html);
    }

    /** Sin ninguna reunión no hay nada que elegir: el formulario sale abierto. */
    public function test_reuniones_sin_ninguna_el_formulario_sale_abierto()
    {
        $this->scp->coordEtapa = 'COM';
        $this->scp->reunionSinSesiones = true;
        $html = $this->render('single_stic_pasar_lista_reuniones');

        $this->assertStringNotContainsString('data-pl-seg-add', $html);
        $this->assertStringContainsString('id="pl-reu-form"', $html);
        $this->assertDoesNotMatchRegularExpression('/<form[^>]*id="pl-reu-form"[^>]*\bhidden\b/', $html);
        $this->assertStringContainsString('<div class="pl-sec">Nueva reunión</div>', $html);
    }

    /** Si el alta falla, el formulario se queda abierto para corregir. */
    public function test_reuniones_un_alta_fallida_deja_el_formulario_abierto()
    {
        $this->scp->coordEtapa = 'COM';
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_reuniones'),
            'pl_reunion_name' => 'Sin fecha',
            'pl_reunion_date' => 'mañana',
        );
        $html = $this->render('single_stic_pasar_lista_reuniones');

        $this->assertStringNotContainsString('data-pl-seg-add', $html);
        $this->assertDoesNotMatchRegularExpression('/<form[^>]*id="pl-reu-form"[^>]*\bhidden\b/', $html);
        $this->assertStringContainsString('pl-notice--error', $html);
    }

    /** Un monitor no puede crear reuniones por POST. */
    public function test_un_monitor_no_crea_reuniones()
    {
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_reuniones'),
            'pl_reunion_name' => 'La mía',
            'pl_reunion_date' => '2026-01-17',
        );
        $html = $this->render('single_stic_pasar_lista_reuniones');
        $this->assertStringContainsString('es de coordinación', $html);
        $this->assertSame(array(), $this->scp->writes);
    }

    /** Una fecha inválida no crea nada. */
    public function test_reunion_con_fecha_invalida()
    {
        $this->scp->coordEtapa = 'COM';
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_reuniones'),
            'pl_reunion_name' => 'Sin fecha',
            'pl_reunion_date' => 'mañana',
        );
        $html = $this->render('single_stic_pasar_lista_reuniones');
        $this->assertStringContainsString('Revisa la fecha', $html);
        $this->assertSame(array(), $this->scp->writes);
    }

    // ---- Seguimientos en la ficha del monitor ---------------------------

    /**
     * Quien mira es coordinación, y NO es el monitor de la ficha. Importa: si el
     * usuario conectado fuera m1, saltaría la regla de "sobre uno mismo, nada" y
     * el test pasaría por el motivo equivocado.
     */
    private function asOtherPerson()
    {
        $_SESSION['scp_user_id'] = 'coord1';
    }

    private function seedSeguimientos()
    {
        $this->scp->seguimientos = array(
            array('type' => 'mcm_incidencia', 'texto' => 'Se fue antes sin avisar'),
            array('type' => 'mcm_valoracion', 'texto' => 'Buen trimestre'),
            array('type' => 'mcm_acompanamiento', 'texto' => 'ESTO ES PRIVADO'),
        );
    }

    /**
     * Coordinación NO ve las notas de acompañamiento. Es la propiedad que hay
     * que romper para que esto sea un problema de verdad.
     */
    public function test_coordinacion_no_ve_acompanamiento_en_la_ficha()
    {
        $this->asOtherPerson();
        $this->scp->coordEtapa = 'COM';
        $this->seedSeguimientos();
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('Se fue antes sin avisar', $html);
        $this->assertStringContainsString('Buen trimestre', $html);
        $this->assertStringNotContainsString('ESTO ES PRIVADO', $html);
        // Y tampoco tiene la opción de escribirlo.
        $this->assertStringNotContainsString('value="acompanamiento"', $html);
    }

    /**
     * Las citas que la app deja «Programadas» o «No realizadas» no son
     * seguimientos: sin middleware, por la API, tampoco se enseñan.
     */
    public function test_lo_programado_en_la_app_no_sale_como_seguimiento()
    {
        $this->asOtherPerson();
        $this->scp->isAcomp = true;
        $this->scp->seguimientos = array(
            array('type' => 'mcm_acompanamiento', 'texto' => 'HABLADO'),
            array('type' => 'mcm_acompanamiento', 'texto' => 'AUN NO', 'status' => 'planned'),
            array('type' => 'mcm_acompanamiento', 'texto' => 'NO FUE', 'status' => 'not_done'),
        );
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('HABLADO', $html);
        $this->assertStringNotContainsString('AUN NO', $html);
        $this->assertStringNotContainsString('NO FUE', $html);
    }

    /** Quien acompaña sí las ve, y puede escribirlas. */
    public function test_acompanamiento_ve_sus_notas()
    {
        $this->asOtherPerson();
        $this->scp->isAcomp = true;
        $this->seedSeguimientos();
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('ESTO ES PRIVADO', $html);
        $this->assertStringContainsString('value="acompanamiento"', $html);
        // Y el aviso de privacidad se lee al escribir, no en un pie de página.
        $this->assertStringContainsString('La propia persona nunca ve estas notas', $html);
    }

    /** Un monitor sin papeles no ve la sección siquiera. */
    public function test_un_monitor_no_ve_la_seccion_de_seguimientos()
    {
        $this->seedSeguimientos();
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');
        // Sin coordinar ni acompañar, la ficha entera no se abre.
        $this->assertStringContainsString('es de coordinación', $html);
        $this->assertStringNotContainsString('Seguimientos', $html);
    }

    /** Coordinación no puede escribir acompañamiento aunque lo fuerce por POST. */
    public function test_coordinacion_no_puede_escribir_acompanamiento_por_post()
    {
        $this->asOtherPerson();
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('monitor' => 'm1');
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_seg_m1'),
            'pl_seg_tipo' => 'acompanamiento',
            'pl_seg_texto' => 'Intento colarlo',
            'pl_seg_fecha' => '2026-01-10',
        );
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('No se ha podido guardar', $html);
        $this->assertSame(array(), $this->scp->writes);
    }

    /** Y sí puede escribir una incidencia. */
    public function test_coordinacion_escribe_una_incidencia()
    {
        $this->asOtherPerson();
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('monitor' => 'm1');
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_seg_m1'),
            'pl_seg_tipo' => 'incidencia',
            'pl_seg_texto' => 'Llegó tarde tres sábados',
            'pl_seg_fecha' => '2026-01-10',
        );
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('Guardado', $html);
        $writes = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_FollowUps';
        }));
        $this->assertCount(1, $writes);
        // La clave del CRM, no la nuestra.
        $this->assertSame('mcm_incidencia', $writes[0]['data']['type']);
        $this->assertSame('Llegó tarde tres sábados', $writes[0]['data']['description']);
        // La fecha del HECHO, no la de hoy.
        $this->assertStringContainsString('2026-01-10', $writes[0]['data']['start_date']);
    }

    /**
     * NADIE escribe un seguimiento sobre sí mismo, ni coordinando. Si no se
     * puede leer, escribirlo solo serviría para dejarlo invisible.
     */
    public function test_nadie_escribe_un_seguimiento_sobre_si_mismo()
    {
        $this->scp->coordEtapa = 'COM';
        // El usuario conectado del doble es m1, y m1 es el monitor de la ficha.
        $_REQUEST = array('monitor' => 'm1');
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_seg_m1'),
            'pl_seg_tipo' => 'incidencia',
            'pl_seg_texto' => 'Me pongo una nota a mí mismo',
            'pl_seg_fecha' => '2026-01-10',
        );
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('No se ha podido guardar', $html);
        $this->assertSame(array(), $this->scp->writes);
    }

    /** Y tampoco los lee: la lista sale vacía aunque el CRM los devuelva. */
    public function test_nadie_lee_seguimientos_sobre_si_mismo()
    {
        $this->scp->coordEtapa = 'COM';
        $this->seedSeguimientos();
        $_REQUEST = array('monitor' => 'm1');    // m1 es el usuario conectado
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringNotContainsString('Se fue antes sin avisar', $html);
        $this->assertStringNotContainsString('Buen trimestre', $html);
    }

    /**
     * Encendidos, pero con salida de emergencia: los nombres de campo del módulo
     * no están verificados contra la instancia, así que si fallan hay que poder
     * apagar la sección sin tocar código ni dejar media pantalla rota.
     */
    public function test_los_seguimientos_se_pueden_apagar()
    {
        $GLOBALS['__stic_filters']['sticpa_pl_seguimientos_enabled'] = false;
        $this->scp->coordEtapa = 'COM';
        $this->seedSeguimientos();
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertFalse(sticpa_pl_seguimientos_enabled());
        $this->assertStringNotContainsString('Seguimientos', $html);
        $this->assertStringNotContainsString('Se fue antes sin avisar', $html);
    }

    /**
     * "Convivencia de familias del COM" NO es el evento de sesiones del COM.
     * Solo cuenta lo que hay antes del "|", que es la convención del proyecto.
     */
    public function test_solo_el_prefijo_antes_de_la_barra_marca_etapa()
    {
        $this->assertSame('COM', sticpa_pl_etapa_from_name('COM | Sesiones semanales 2025-2026'));
        $this->assertSame('MIC', sticpa_pl_etapa_from_name('MIC | Sesiones semanales 2025-2026'));
        $this->assertSame('', sticpa_pl_etapa_from_name('Convivencia de familias del COM 2025-2026'));
    }

    public function testEtapasDeSeleccionMultiple()
    {
        // El formato de SuiteCRM.
        $this->assertSame(array('MIC', 'COM'), sticpa_pl_etapas_from_multi('^MIC^,^COM^'));
        // Una sola, y en minusculas: el desplegable puede tener cualquier caja.
        $this->assertSame(array('COM'), sticpa_pl_etapas_from_multi('^com^'));
        // Lista pelada, array, y con espacios de mas.
        $this->assertSame(array('MIC', 'COM'), sticpa_pl_etapas_from_multi('MIC, COM'));
        $this->assertSame(array('MIC', 'LC'), sticpa_pl_etapas_from_multi(array('MIC', '^LC^')));
        // Repetida: la pantalla no tiene por que enterarse.
        $this->assertSame(array('COM'), sticpa_pl_etapas_from_multi('^COM^,^COM^'));
        // Vacio y basura: nada, y sin avisos de PHP.
        $this->assertSame(array(), sticpa_pl_etapas_from_multi(''));
        $this->assertSame(array(), sticpa_pl_etapas_from_multi('^^'));
        $this->assertSame(array(), sticpa_pl_etapas_from_multi('familias'));
        $this->assertSame(array(), sticpa_pl_etapas_from_multi(null));
    }

    public function testEventoMultietapaSirveALasDosEtapas()
    {
        $events = sticpa_pl_etapa_events(new FakeSCP());
        // El mismo evento bajo las dos claves, resuelto solo por el campo.
        $this->assertSame('ev-todo', $events['MIC']['id']);
        $this->assertSame('ev-todo', $events['COM']['id']);
        // Y el que no tiene campo sigue saliendo por el nombre.
        $this->assertSame('ev-lc', $events['LC']['id']);
        // La trampa no entra por ninguna via.
        $this->assertCount(3, $events);
    }

    // -----------------------------------------------------------------------
    // Arbol de grupos: buscador y linea de datos del artboard
    // -----------------------------------------------------------------------

    /**
     * La linea del artboard `Grupos`: monitores, curso y participantes. Antes
     * ponia la ETAPA, que ya esta en la cabecera de la seccion.
     */
    public function testElArbolPintaMonitoresYRecuento()
    {
        $html = $this->render('single_stic_pasar_lista_grupos');

        $this->assertStringContainsString('David Soler', $html);
        $this->assertStringContainsString('11 chavalines', $html);
        // g2 tiene el recuento VIEJO: su numero no se pinta, su monitor si.
        $this->assertStringContainsString('Mercedes', $html);
        $this->assertStringNotContainsString('10 chavalines', $html);
    }

    /**
     * La etapa ya no se repite en cada fila. Se comprueba sobre la linea de
     * datos concreta, no sobre la pagina: "COM" aparece legitimamente en la
     * cabecera de la seccion.
     */
    public function testLaLineaDeDatosNoRepiteLaEtapa()
    {
        $html = $this->render('single_stic_pasar_lista_grupos');
        if (preg_match_all('/<span class="pl-group-meta">(.*?)<\/span>/s', $html, $m)) {
            foreach ($m[1] as $meta) {
                $this->assertStringNotContainsString('MIC ·', $meta);
                $this->assertStringNotContainsString('COM ·', $meta);
            }
        } else {
            $this->fail('No se ha pintado ninguna linea de datos de grupo.');
        }
    }

    /** El buscador solo aparece cuando hay bastantes grupos para necesitarlo. */
    public function testElBuscadorNoSalePorCuatroGrupos()
    {
        // El doble devuelve 4 grupos, por debajo del umbral.
        $html = $this->render('single_stic_pasar_lista_grupos');
        $this->assertStringNotContainsString('data-pl-filter', $html);
    }

    // -----------------------------------------------------------------------
    // La invalidacion de caches (el boton de refrescar)
    // -----------------------------------------------------------------------

    /**
     * El fallo real: refrescar borraba cuatro claves fijas de las doce que se
     * usan, asi que las personas de un grupo seguian viniendo de la cache. Y
     * esa clave lleva DENTRO el id del grupo, asi que no se puede borrar por
     * nombre: hay que invalidarla por generacion.
     */
    public function testRefrescarInvalidaLasPersonasDeUnGrupo()
    {
        $antes = sticpa_pl_cache_key('people', $this->scp, 'g1');

        sticpa_pl_flush($this->scp, 'all');

        $this->assertNotSame($antes, sticpa_pl_cache_key('people', $this->scp, 'g1'));
    }

    /** Y lo mismo con las que no llevan id: grupos, coordinacion, monitores. */
    public function testRefrescarInvalidaTodaLaEstructura()
    {
        $antes = array();
        foreach (array('structure', 'mygroups', 'coord', 'acomp', 'events', 'nogroup') as $what) {
            $antes[$what] = sticpa_pl_cache_key($what, $this->scp);
        }

        sticpa_pl_flush($this->scp, 'all');

        foreach ($antes as $what => $key) {
            $this->assertNotSame($key, sticpa_pl_cache_key($what, $this->scp), $what . ' seguia cacheada');
        }
    }

    /**
     * Guardar una lista invalida el ESTADO, no la estructura: si tirase los
     * grupos y las personas, cada guardado costaria volver a pedirlo todo.
     */
    public function testGuardarSoloInvalidaElEstado()
    {
        $estructura = sticpa_pl_cache_key('people', $this->scp, 'g1');
        $estado = sticpa_pl_cache_key('state', $this->scp);

        sticpa_pl_flush($this->scp, 'state');

        $this->assertSame($estructura, sticpa_pl_cache_key('people', $this->scp, 'g1'));
        $this->assertNotSame($estado, sticpa_pl_cache_key('state', $this->scp));
    }

    /**
     * 'struct' también existe. Se usaba al crear una inscripción y la función
     * solo entendía 'state' y 'all': caía en 'state' y el mapa de
     * inscripciones se quedaba 24 horas viejo (el fallo del 26/09/2026).
     */
    public function testInvalidarLaEstructuraNoTocaElEstado()
    {
        $estructura = sticpa_pl_cache_key('regs', $this->scp, 'ev1');
        $estado = sticpa_pl_cache_key('state', $this->scp);

        sticpa_pl_flush($this->scp, 'struct');

        $this->assertNotSame($estructura, sticpa_pl_cache_key('regs', $this->scp, 'ev1'));
        $this->assertSame($estado, sticpa_pl_cache_key('state', $this->scp));
    }

    /**
     * EL BOTÓN DE REFRESCAR, EN LAS CUATRO PANTALLAS.
     *
     * Estaba pintado en cuatro y el `flush` solo en dos: en el árbol de grupos
     * —justo donde más se toca, porque es donde se ve que falta alguien— el
     * botón no hacía NADA. Se pulsaba, no cambiaba nada, y la conclusión era
     * que el dato del CRM estaba mal. Se comprueba pantalla por pantalla,
     * porque el fallo era exactamente "en esta sí y en esta no".
     */
    public function testElBotonDeRefrescarRefrescaEnTodasLasPantallas()
    {
        $paginas = array(
            'single_stic_pasar_lista',
            'single_stic_pasar_lista_grupos',
            'single_stic_pasar_lista_resumen',
            'single_stic_pasar_lista_marcar',
        );
        foreach ($paginas as $pagina) {
            $_REQUEST = array('refrescar' => '1', 'grupo' => 'g1');
            $antes = sticpa_pl_cache_key('structure', $this->scp);
            $this->render($pagina);
            $this->assertNotSame(
                $antes,
                sticpa_pl_cache_key('structure', $this->scp),
                $pagina . ': el botón de refrescar no tiró la caché'
            );
        }
    }

    /** Y sin `?refrescar=1` NO se tira: si no, no habría caché nunca. */
    public function testSinPedirloNoSeTiraLaCache()
    {
        $_REQUEST = array('grupo' => 'g1');
        $antes = sticpa_pl_cache_key('structure', $this->scp);
        $this->render('single_stic_pasar_lista_grupos');
        $this->assertSame($antes, sticpa_pl_cache_key('structure', $this->scp));
    }

    /**
     * El grupo sin participantes ofrece volver a mirar. Es el caso de "lo he
     * arreglado en el CRM ahora mismo": sin este enlace hay que salir a la
     * portada, refrescar allí y volver a entrar.
     */
    public function testUnGrupoVacioOfreceVolverAMirar()
    {
        // g3 es el grupo sin nadie del doble.
        $_REQUEST = array('grupo' => 'g3');
        $html = $this->render('single_stic_pasar_lista_marcar');
        // Sin mandar a un monitor al CRM, que no tiene (plan 042, PL-10).
        $this->assertStringContainsString('no tiene a nadie apuntado', $html);
        $this->assertStringNotContainsString('CRM', $html);
        $this->assertStringContainsString('refrescar=1', $html);
        $this->assertStringContainsString('Volver a mirar', $html);
    }

    /** Las rachas se calculan sobre las asistencias: caducan con ellas. */
    public function testLasRachasCaducanConElEstado()
    {
        $antes = sticpa_pl_cache_key('streaks', $this->scp);
        sticpa_pl_flush($this->scp, 'state');
        $this->assertNotSame($antes, sticpa_pl_cache_key('streaks', $this->scp));
    }

    // -----------------------------------------------------------------------
    // El mapa comun de relaciones (una llamada para toda la delegacion)
    // -----------------------------------------------------------------------

    /**
     * EL BUG GRAVE, fijado donde de verdad ocurria: un grupo con gente decia
     * "0 participantes". La causa final no era solo donde vienen los enlaces,
     * es que `get_relationships` NO los devuelve en esta instancia. Ahora las
     * personas salen de `get_entry_list`, que es la via probada.
     */
    public function testUnGrupoConGenteNoSaleVacio()
    {
        $people = sticpa_pl_group_people($this->scp, 'g1');

        $nombres = array_column($people['participants'], 'name');
        $this->assertContains('Solete Valverde', $nombres);
        $this->assertContains('Jaume Pascual', $nombres);
        // El rol `grupo` de los +18 cuenta como participante.
        $this->assertContains('Marta Adulta', $nombres);
        // Y el monitor va en su cubo, no con los participantes.
        $this->assertSame(array('David Soler'), array_column($people['monitors'], 'name'));
    }

    /** Los datos de la persona llegan enteros, no solo el nombre. */
    public function testLaPersonaLlegaConSusDatos()
    {
        $people = sticpa_pl_group_people($this->scp, 'g1');
        $solete = null;
        foreach ($people['participants'] as $p) {
            if ($p['name'] === 'Solete Valverde') { $solete = $p; }
        }
        $this->assertNotNull($solete);
        $this->assertSame('c1', $solete['id']);
        $this->assertSame('13', $solete['age']);
        $this->assertSame('600111222', $solete['mobile']);
        $this->assertSame('SV', $solete['initials']);
    }

    /** Un grupo sin nadie sigue devolviendo la forma, no un aviso. */
    public function testUnGrupoSinGenteDevuelveLosDosCubosVacios()
    {
        // g2, que en el doble no tiene ninguna relación. (g3 sí tiene monitor
        // desde que la pantalla de monitores necesita dos etapas para probarse.)
        $people = sticpa_pl_group_people($this->scp, 'g2');
        $this->assertSame(array(), $people['participants']);
        $this->assertSame(array(), $people['monitors']);
    }

    /** "Tu grupo": el monitor en sesion es m1, y su grupo es g1. */
    public function testMisGruposSaleDelMapa()
    {
        $_SESSION['scp_user_id'] = 'm1';
        $this->assertSame(array('g1'), sticpa_pl_my_groups($this->scp));
    }

    /** Y quien no es monitor de nada no tiene atajo, sin inventarse uno. */
    public function testSinRelacionDeMonitorNoHayGrupos()
    {
        $_SESSION['scp_user_id'] = 'nadie';
        $this->assertSame(array(), sticpa_pl_my_groups($this->scp));
    }

    /** Los que no tienen grupo, para "datos por revisar". */
    public function testParticipantesSinGrupo()
    {
        $sin = sticpa_pl_participants_without_group($this->scp);
        $nombres = array_column($sin, 'name');

        $this->assertContains('Sol Mesado', $nombres);
        $this->assertContains('Lucia Ripolles', $nombres);
        // Un MONITOR sin grupo no es un participante sin grupo.
        $this->assertNotContains('Un Monitor', $nombres);
        // Ni los que si tienen grupo.
        $this->assertNotContains('Solete Valverde', $nombres);
    }

    /**
     * Un adulto de COM-LC (`grupo`) sin grupo de Pasar Lista NO es un
     * participante sin grupo: cuelga de un grupo de laicos que no pasa lista.
     * Eran casi todos los 148 «sin grupo asignado» de Castellón (23/10/2026).
     */
    public function testUnAdultoDeComLcNoEsUnParticipanteSinGrupo()
    {
        $this->scp->conComodin = true;
        $this->scp->conLaicoFuera = true;
        $nombres = array_column(sticpa_pl_participants_without_group($this->scp), 'name');
        $this->assertNotContains('Sara Laica', $nombres);
        // El comodín sigue contando para un participante MIC-COM.
        $this->assertContains('Mencia Saiz', $nombres);
    }

    /**
     * Lo que se prometio: UNA llamada para toda la delegacion, no una por
     * grupo. Se pintan las 4 filas del arbol y se cuenta.
     */
    public function testElArbolNoPideLasPersonasGrupoAGrupo()
    {
        $this->render('single_stic_pasar_lista_grupos');

        $mapa = array_filter($this->scp->calls, function ($c) {
            return $c === 'getRecordsModule:stic_Contacts_Relationships';
        });
        $this->assertLessThanOrEqual(1, count($mapa));
    }

    // -----------------------------------------------------------------------
    // El respaldo: una instancia que NO devuelve enlaces anidados
    // -----------------------------------------------------------------------

    /**
     * ESTE es el test que importa. En la instancia real ni `get_relationships`
     * ni los campos planos traen la persona, y el sintoma era "0 participantes"
     * en un grupo con gente: un monitor sin poder pasar lista un sabado.
     *
     * Con el respaldo, Solete aparece igual.
     */
    public function testSinEnlacesAnidadosSoleteSigueSaliendo()
    {
        $this->scp->sinEnlaces = true;

        $people = sticpa_pl_group_people($this->scp, 'g1');

        $this->assertNotEmpty($people['participants'], 'el grupo NO puede salir vacio');

        $porId = array();
        foreach ($people['participants'] as $person) {
            $porId[$person['id']] = $person;
        }
        // Solete, con su id: es lo que hace falta para guardar la asistencia.
        $this->assertArrayHasKey('c1', $porId);
        $this->assertSame('Solete Valverde', $porId['c1']['name']);
        $this->assertSame('SV', $porId['c1']['initials']);
        // Y el monitor en su cubo.
        $this->assertSame(array('David Soler'), array_column($people['monitors'], 'name'));
        // Alfabetico por apellido: Adulta, Pascual, Valverde.
        $this->assertSame(
            array('Marta Adulta', 'Jaume Pascual', 'Solete Valverde'),
            array_column($people['participants'], 'name')
        );
    }

    /**
     * LOS DOS CAMINOS TIENEN QUE DAR LA MISMA LISTA.
     *
     * El respaldo resolvía a la gente una llamada por persona, y esa consulta
     * no encontraba a quien entra al grupo por el papel `grupo` (los +18 en su
     * grupo de referencia): con enlaces salían tres participantes y sin ellos
     * dos. Un grupo que cambia de tamaño según cómo conteste el CRM es un grupo
     * en el que no se puede pasar lista.
     */
    public function testLosDosCaminosDanLaMismaGente()
    {
        $conEnlaces = sticpa_pl_group_people(new FakeSCP(), 'g1');

        $GLOBALS['__stic_transients'] = array();
        $otro = new FakeSCP();
        $otro->sinEnlaces = true;
        $sinEnlaces = sticpa_pl_group_people($otro, 'g1');

        $this->assertSame(
            array_column($conEnlaces['participants'], 'id'),
            array_column($sinEnlaces['participants'], 'id')
        );
        $this->assertSame(
            array_column($conEnlaces['monitors'], 'id'),
            array_column($sinEnlaces['monitors'], 'id')
        );
    }

    /**
     * Y CUESTA UNA LLAMADA, NO UNA POR CHAVAL.
     *
     * Era un 1+N: `sticpa_pl_contact_of_relationship()` una vez por persona.
     * Un C1 de doce son doce viajes al CRM, y en móvil eso son seis segundos
     * con la pantalla quieta — el «cambiar de fecha es lentísimo».
     */
    public function testElRespaldoResuelveALaGenteEnUnaSolaConsulta()
    {
        $scp = new FakeSCP();
        $scp->sinEnlaces = true;
        sticpa_pl_group_people($scp, 'g1');

        $porPersona = array_filter($scp->calls, function ($c) {
            return $c === 'stic_Contacts_Relationships:stic_contacts_relationships_contacts';
        });
        $this->assertCount(0, $porPersona, 'ni una llamada por persona');

        $bulk = array_filter($scp->calls, function ($c) {
            return $c === 'getRecordsModule:Contacts';
        });
        $this->assertLessThanOrEqual(1, count($bulk), 'los contactos se piden juntos');
    }

    /** El respaldo tambien pinta la pantalla de marcado entera. */
    public function testSinEnlacesLaPantallaDeMarcadoPintaALaGente()
    {
        $this->scp->sinEnlaces = true;
        $_REQUEST = array('grupo' => 'g1');

        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString('Solete Valverde', $html);
        $this->assertStringNotContainsString('no tiene participantes con relación vigente', $html);
    }

    /**
     * El nombre de la relacion es «Persona - Papel». Partirlo por el ultimo
     * " - " no puede romper un apellido con guion.
     */
    public function testElNombreDeLaRelacionSePartePorElPapel()
    {
        $v = new stdClass();
        $v->name = (object) array('name' => 'name', 'value' => 'Ana Perez-Gil - Participante MIC-COM');
        $person = sticpa_pl_person_from_rel_row($v);
        $this->assertSame('Ana Perez-Gil', $person['name']);
    }

    /**
     * Sin enlaces anidados, "Tu grupo" tambien tiene que salir: si no, la
     * portada le dice "no tienes ningun grupo asignado" a un monitor con su
     * relacion vigente, y el atajo del sabado desaparece.
     */
    public function testSinEnlacesMisGruposSigueSaliendo()
    {
        $this->scp->sinEnlaces = true;
        $_SESSION['scp_user_id'] = 'm1';

        $this->assertSame(array('g1'), sticpa_pl_my_groups($this->scp));
    }

    /** Y la portada pinta el atajo en vez del aviso de que no hay grupo. */
    public function testSinEnlacesLaPortadaPintaElAtajo()
    {
        $this->scp->sinEnlaces = true;
        $_SESSION['scp_user_id'] = 'm1';

        $html = $this->render('single_stic_pasar_lista');

        $this->assertStringNotContainsString('No tienes ningún grupo asignado', $html);
    }

    // -----------------------------------------------------------------------
    // El guardado
    // -----------------------------------------------------------------------

    /**
     * Guardar SIN marcar a nadie no escribe nada. Antes escribia la lista con
     * "0 vinieron, 0 ausencias": una afirmacion falsa en el CRM —«esta pasada y
     * no vino nadie»— provocada por un roce en el boton.
     */
    public function testGuardarSinMarcasNoEscribeNada()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => '{}',
        );

        $html = $this->render('single_stic_pasar_lista_marcar');

        $listas = array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'LIS_listas';
        });
        $this->assertCount(0, $listas, 'no se puede escribir una lista sin marcas');
        $this->assertStringContainsString('No has marcado a nadie', $html);
    }

    /** Con una marca si se escribe, y con el recuento de verdad. */
    public function testGuardarConUnaMarcaEscribeLaLista()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => '{"c1":"yes"}',
        );

        $this->render('single_stic_pasar_lista_marcar');

        $listas = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'LIS_listas';
        }));
        $this->assertCount(1, $listas);
        $this->assertSame(1, $listas[0]['data']['n_asistieron']);
        $this->assertSame(0, $listas[0]['data']['n_faltaron']);
        $this->assertSame('pasada', $listas[0]['data']['estado']);
    }

    /**
     * «Sin registro» SI escribe con cero marcas: ahi el cero es la afirmacion
     * («no hubo sesion»), no un descuido.
     */
    public function testSinRegistroEscribeOmitidaConCero()
    {
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array(
            'pl_action' => 'skip',
            'pl_nonce' => wp_create_nonce('pl_save_g1'),
            'pl_marks' => '{}',
        );

        $this->render('single_stic_pasar_lista_marcar');

        $listas = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'LIS_listas';
        }));
        $this->assertCount(1, $listas);
        $this->assertSame('omitida', $listas[0]['data']['estado']);
    }

    // ---- Mis grupos ------------------------------------------------------

    /**
     * El índice por grupos: los tuyos primero, con su etiqueta, y los demás por
     * etapa. Es lo que se pidió y lo que se busca casi siempre.
     */
    public function test_mis_grupos_pone_tus_grupos_primero()
    {
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringContainsString('Tus grupos', $html);
        $this->assertStringContainsString('Tu grupo', $html);
        // g1 es el de David, que es quien está en sesión.
        $this->assertStringContainsString('Los Peques', $html);
        // Y va DELANTE de los demás, no en su sección de etapa.
        $this->assertLessThan(
            strpos($html, 'Los Micos'),
            strpos($html, 'Los Peques'),
            'Tu grupo tiene que ir el primero de la pantalla.'
        );
        // Enlaza dentro de «Mis grupos», no a marcar: aquí no se marca nada.
        $this->assertStringContainsString('internalpage=single_stic_mis_grupos', $html);
        $this->assertStringNotContainsString('single_stic_pasar_lista_marcar', $html);
    }

    /** Los recuentos que se pidieron, contados de la gente que hay de verdad. */
    public function test_mis_grupos_enseña_los_recuentos_de_cada_grupo()
    {
        $html = $this->render('single_stic_mis_grupos');

        // g1 tiene tres participantes vigentes (c1, c2 y la adulta c3) y un
        // monitor (m1). Se cuentan del mapa, no del recuento nocturno.
        $this->assertStringContainsString('3 chavalines', $html);
        $this->assertStringContainsString('1 monitor', $html);
    }

    /**
     * EL CERO INVENTADO, CASO REAL: grupo CON monitores y SIN participantes.
     *
     * Visto el 04/09/2026 en el entorno de pruebas, en 18 de los 19 grupos: el
     * curso había terminado, las relaciones de participante ya no estaban
     * vigentes y las de monitor sí. La guarda preguntaba `isset($recuentos[$gid])`
     * y con un monitor la clave YA existe, así que no saltaba y se pintaba
     * «0 chavales · 2 monitores» en toda la pantalla.
     *
     * g3 es ese caso en el doble: tiene monitor (m10) y ningún participante
     * vigente, con recuento nocturno fresco de 9.
     */
    public function test_un_grupo_con_monitores_y_sin_chavales_no_dice_cero()
    {
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringNotContainsString('0 chavalines', $html);
        // Sale el recuento del Guardián, que es el que sabe cuántos había.
        $this->assertStringContainsString('9 chavalines', $html);
        // Y los monitores contados de verdad, que es el dato de hoy.
        $this->assertStringContainsString('1 monitor', $html);
    }

    /**
     * EL CERO INVENTADO. Con el mapa de la delegación inservible, un grupo no
     * puede decir «0 chavales»: se lee como un dato y es un fallo. Sale el
     * recuento que dejó el Guardián, o no sale nada.
     */
    public function test_mis_grupos_no_inventa_un_cero_cuando_el_mapa_falla()
    {
        $this->scp->sinEnlaces = true;
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringNotContainsString('0 chavalines', $html);
        // g2 lleva `ajmcm_n_participantes_c = 10` con recuento del 1/9, que a
        // 15/11 ya no es fresco; g3 lo tiene del 14/11, o sea de anoche.
        $this->assertStringContainsString('9 chavalines', $html);
    }

    /** La ficha de un grupo: su gente, en dos secciones y sin marcar nada. */
    public function test_mis_grupos_de_un_grupo_lista_a_su_gente()
    {
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringContainsString('Solete Valverde', $html);
        $this->assertStringContainsString('Jaume Pascual', $html);
        $this->assertStringContainsString('Monitores', $html);
        $this->assertStringContainsString('Participantes', $html);
        // Filas que son ENLACES a la ficha, no botones de marcar.
        $this->assertStringContainsString('pl-rowlink', $html);
        $this->assertStringContainsString('single_stic_pasar_lista_ficha', $html);
        $this->assertStringNotContainsString('pl-mark', $html);
    }

    // ---- Lo importante del grupo, de un vistazo (plan 043, fila 9; F3) -----

    /**
     * Las fichas del doble para las marcas. c1 lo tiene todo; c2 tiene «Sí»
     * en los permisos y un tratamiento, pero NO autoriza el uso de sus datos
     * de salud; c3 no ha contestado nada (una ficha migrada, CAMPOS.md); y el
     * monitor m1 dice «No» a dos.
     */
    private function conMarcas()
    {
        $this->scp->personaExtra = array(
            'c1' => array(
                'ajmcm_soloacasa_c' => '0',
                'ajmcm_cesionimagenes_interne_c' => '0',
                'ajmcm_datossalud_c' => '1',
                'ajmcm_descripcion_allergies__c' => 'Frutos secos',
            ),
            'c2' => array(
                'ajmcm_soloacasa_c' => '1',
                'ajmcm_cesionimagenes_interne_c' => '1',
                'ajmcm_datossalud_c' => '0',
                'ajmcm_descripcion_tratam_c' => 'Ventolin antes de correr',
            ),
            'c3' => array(
                'ajmcm_soloacasa_c' => '',
                'ajmcm_cesionimagenes_interne_c' => '',
                'ajmcm_datossalud_c' => '',
            ),
            // El monitor también tiene su «No»: las marcas son de la lista de
            // los chavales y no le tienen que salir.
            'm1' => array('ajmcm_cesionimagenes_interne_c' => '0', 'ajmcm_soloacasa_c' => '0'),
        );
    }

    /** El trozo de HTML de la fila de una persona, para mirar SUS marcas. */
    private function filaDe($html, $nombre, $abre, $cierra)
    {
        $pos = strpos($html, $nombre);
        $this->assertNotFalse($pos, $nombre . ' no sale en la lista');
        $ini = strrpos(substr($html, 0, $pos), $abre);
        $fin = strpos($html, $cierra, $pos);
        return substr($html, $ini, $fin - $ini);
    }

    /**
     * Mis grupos: una pastilla por marca bajo el nombre, en el orden fijo y
     * como mucho tres; el «Sí» y el vacío no marcan, y la salud con el uso de
     * sus datos denegado tampoco. El texto de salud NO sale en el HTML.
     */
    public function test_mis_grupos_marca_lo_importante_junto_al_nombre()
    {
        $this->conMarcas();
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_mis_grupos');

        $solete = $this->filaDe($html, 'Solete Valverde', '<a class="pl-rowwrap', '</a>');
        $this->assertStringContainsString(
            '<span class="pl-marcas">'
            . '<span class="pl-marca pl-marca--no_solo" title="No tiene autorización para irse solo/a a casa">No se va solo/a</span>'
            . '<span class="pl-marca pl-marca--sin_fotos" title="No autoriza la cesión de imágenes">Sin fotos</span>'
            . '<span class="pl-marca pl-marca--salud pl-marca--tap" role="button" tabindex="0" aria-haspopup="dialog"'
            . ' data-pl-salud="/wp-admin/admin-post.php?action=stic_pl_salud&amp;persona=c1"'
            . ' aria-label="Alergia o tratamiento: ver el detalle">Alergia o tratamiento</span>'
            . '</span>',
            $solete
        );

        // c2: «Sí» en los dos permisos, y el tratamiento no se marca porque no
        // autoriza el uso de sus datos de salud (`ajmcm_datossalud_c` = 0).
        $this->assertStringNotContainsString('pl-marca', $this->filaDe($html, 'Jaume Pascual', '<a class="pl-rowwrap', '</a>'));
        // c3: sin contestar. Un vacío no es un «no».
        $this->assertStringNotContainsString('pl-marca', $this->filaDe($html, 'Marta Adulta', '<a class="pl-rowwrap', '</a>'));
        // Los monitores no llevan marcas: son de la lista de los chavales.
        $this->assertStringNotContainsString('pl-marca', $this->filaDe($html, 'David Soler', '<div class="pl-rowwrap', '</div>'));

        // Lo de salud, NUNCA en el HTML: ni el texto ni en un atributo.
        $this->assertStringNotContainsString('Frutos secos', $html);
        $this->assertStringNotContainsString('Ventolin', $html);
    }

    /** Sin marcas en las fichas, ni pastillas ni filtro: nada que decir. */
    public function test_mis_grupos_sin_marcas_no_pinta_nada()
    {
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringNotContainsString('pl-marca', $html);
        $this->assertStringNotContainsString('data-pl-filtro-fotos', $html);
        $this->assertStringNotContainsString('data-pl-sin-fotos', $html);
    }

    /**
     * «¿Quién no puede salir en fotos?»: el chip de filtro de la lista de un
     * evento, con cuántos son, y la marca que mira el JS solo en sus filas.
     */
    public function test_mis_grupos_filtra_quien_no_puede_salir_en_fotos()
    {
        $this->conMarcas();
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringContainsString(
            '<button type="button" class="pl-evchip" data-pl-filtro-fotos aria-pressed="false">'
            . '¿Quién no puede salir en fotos?<span class="pl-evchip-n">1</span></button>',
            $html
        );
        $this->assertSame(1, substr_count($html, 'data-pl-sin-fotos'));
        $this->assertStringContainsString('data-pl-sin-fotos', $this->filaDe($html, 'Solete Valverde', '<a class="pl-rowwrap', '</a>'));
        // Va con el buscador, que es quien lo aplica.
        $this->assertLessThan(strpos($html, 'data-pl-filtro-fotos'), strpos($html, 'data-pl-filter'));
    }

    /**
     * Con el mapa inservible, la gente sale del respaldo por grupo (una
     * consulta de contactos para todos): las marcas viajan también ahí.
     */
    public function test_mis_grupos_las_marcas_salen_tambien_por_el_respaldo()
    {
        $this->conMarcas();
        $this->scp->sinEnlaces = true;
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_mis_grupos');

        $solete = $this->filaDe($html, 'Solete Valverde', '<a class="pl-rowwrap', '</a>');
        $this->assertStringContainsString('pl-marca--no_solo', $solete);
        $this->assertStringContainsString('pl-marca--salud', $solete);
        $this->assertStringNotContainsString('Frutos secos', $html);
    }

    /** La pantalla de marcar lleva las mismas marcas, dentro de la fila. */
    public function test_marcar_lleva_las_marcas_del_grupo()
    {
        $this->conMarcas();
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_marcar');

        $solete = $this->filaDe($html, 'Solete Valverde</span>', '<div class="pl-rowwrap">', '</button>');
        $this->assertStringContainsString('pl-marca--no_solo', $solete);
        $this->assertStringContainsString('pl-marca--sin_fotos', $solete);
        $this->assertStringContainsString('pl-marca--salud', $solete);
        $this->assertStringNotContainsString('pl-marca', $this->filaDe($html, 'Jaume Pascual</span>', '<div class="pl-rowwrap">', '</button>'));
        $this->assertStringNotContainsString('Frutos secos', $html);
        // El filtro es de Mis grupos: aquí se marca, no se esconde a nadie.
        $this->assertStringNotContainsString('data-pl-filtro-fotos', $html);
    }

    /** La foto, que es lo que se pidió: en el avatar y por el endpoint propio. */
    public function test_mis_grupos_pide_la_foto_de_cada_persona()
    {
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringContainsString('action=stic_pl_photo', $html);
        $this->assertStringContainsString('persona=c1', $html);
        // Y las iniciales siguen debajo: si no hay foto, no queda un hueco.
        $this->assertStringContainsString('pl-avatar', $html);
        $this->assertStringContainsString('SV', $html);
    }

    /** La vista A-Z: toda la gente seguida y ordenada por apellido. */
    public function test_mis_grupos_az_ordena_por_apellido_y_no_repite()
    {
        $_REQUEST = array('ver' => 'az');
        $html = $this->render('single_stic_mis_grupos');

        // Adulta, Pascual, Valverde: por apellido.
        $this->assertLessThan(strpos($html, 'Jaume Pascual'), strpos($html, 'Marta Adulta'));
        $this->assertLessThan(strpos($html, 'Solete Valverde'), strpos($html, 'Jaume Pascual'));
        // Una sola ficha por persona, aunque tenga dos relaciones vigentes.
        $this->assertSame(1, substr_count($html, 'Solete Valverde'));
        // QUIEN NO TIENE GRUPO TAMBIÉN SALE (16/10/2026): a principio de curso
        // es casi todo el mundo, y esta vista es la que sirve para repartirlos.
        // Hasta ese día no salía, y Castellón veía 4 chavales de 210.
        $this->assertStringContainsString('Sol Mesado', $html);
        $this->assertStringContainsString('Lucia Ripolles', $html);
        $this->assertStringContainsString('<span class="pl-singrupo">Sin grupo</span>', $html);
        // Su ficha se abre sin grupo en la URL.
        $this->assertStringContainsString('participante=c7&amp;vengo=az', $html);
        // A un monitor raso no se le ofrece vincular.
        $this->assertStringNotContainsString('pl_assign_group[r7]', $html);
    }

    /** A coordinación, cada uno sin grupo lleva su «Vincular», con los de su curso primero. */
    public function test_mis_grupos_az_coordinacion_vincula_a_los_sin_grupo()
    {
        $this->scp->coordEtapa = 'COM';
        $this->scp->cursoSuelto = '1_eso';
        $_REQUEST = array('ver' => 'az');
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringContainsString('name="pl_assign_group[r7]"', $html);
        $this->assertStringContainsString('name="pl_assign_group[r8]"', $html);
        $this->assertStringContainsString('<form method="post">', $html);
        // g1 es el de 1.º de ESO: va el primero en el desplegable de Sol.
        $select = substr($html, strpos($html, 'pl_assign_group[r7]'));
        $select = substr($select, 0, strpos($select, '</select>'));
        $this->assertMatchesRegularExpression('/Elegir grupo…<\/option><option value="g1"/u', $select);
    }

    /**
     * EL CURSO VIVE EN LA RELACIÓN: quien no tiene grupo sale bajo el curso de
     * su relación, y en la MISMA cabecera que los del grupo de ese curso.
     */
    public function test_mis_grupos_por_curso_usa_el_curso_de_la_relacion()
    {
        $this->scp->cursoSuelto = '1_eso';
        $_REQUEST = array('ver' => 'cursos');
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringContainsString('Sol Mesado', $html);
        // c1, c2 y c3 del grupo de 1.º de ESO, más Sol por su relación.
        $this->assertStringContainsString('4 chavalines', $html);
        // Lucía no tiene curso en ningún sitio: «Sin curso», al final.
        $this->assertStringContainsString('Sin curso', $html);
        // La CABECERA «Sin curso» (los chips de arriba también lo nombran).
        $cabecera = strpos($html, 'Sin curso', strpos($html, 'pl-etapa-title'));
        $this->assertLessThan($cabecera, strpos($html, 'Sol Mesado'));
    }

    /**
     * LOS CHIPS DE CURSO (16/10/2026): con su número, «Todos» apretado, y al
     * final «Sin grupo». Cada fila lleva su curso para que el chip la filtre.
     */
    public function test_mis_grupos_az_lleva_chips_de_curso_con_numero()
    {
        $this->scp->cursoSuelto = '1_eso';
        $_REQUEST = array('ver' => 'az');
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringContainsString('data-pl-gente-chips', $html);
        $this->assertMatchesRegularExpression('/data-pl-curso-chip="" aria-pressed="true">Todos<span class="pl-evchip-n">\d+<\/span>/u', $html);
        $this->assertMatchesRegularExpression('/data-pl-curso-chip="sin-grupo" aria-pressed="false">Sin grupo<span class="pl-evchip-n">2<\/span>/u', $html);
        // La fila de Sol (sin grupo, 1.º ESO) lleva su curso y su «sin grupo».
        $sol = $this->filaDe($html, 'Sol Mesado', '<div class="pl-rowwrap', '</a>');
        $this->assertStringContainsString('data-pl-sin-grupo data-pl-curso="1_eso"', $sol);
        // Y todo va dentro de la caja de la gente, que es la que engancha el JS.
        $this->assertStringContainsString('<div class="pl-gente" data-pl-gente>', $html);
    }

    /** «Asignar grupos» es un interruptor, y solo para coordinación. */
    public function test_mis_grupos_asignar_grupos_es_un_interruptor_de_coordinacion()
    {
        $_REQUEST = array('ver' => 'az');
        $html = $this->render('single_stic_mis_grupos');
        $this->assertStringNotContainsString('data-pl-asignar', $html);

        $this->scp->coordEtapa = 'COM';
        $GLOBALS['__stic_transients'] = array();   // quién coordina va cacheado
        $html = $this->render('single_stic_mis_grupos');
        $this->assertStringContainsString('role="switch" data-pl-asignar', $html);
        $this->assertStringContainsString('Asignar grupos', $html);
        // Sin JavaScript los controles siguen ahí: el interruptor solo los pliega.
        $this->assertStringContainsString('name="pl_assign_group[r7]"', $html);
    }

    /**
     * «NO PUEDE IRSE SOLO/A A CASA», ARRIBA DEL TODO: antes que los botones de
     * llamar. Solo con el «0»; un vacío no es un «no».
     */
    public function test_la_ficha_dice_arriba_que_no_se_puede_ir_solo()
    {
        $this->scp->fichaOverrides = array('ajmcm_soloacasa_c' => '0');
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');
        $solo = strpos($html, 'No puede irse solo/a a casa.');
        $this->assertNotFalse($solo);
        $this->assertLessThan(strpos($html, 'pl-contact'), $solo);

        $this->scp->fichaOverrides = array('ajmcm_soloacasa_c' => '');
        $GLOBALS['__stic_transients'] = array();
        $html = $this->render('single_stic_pasar_lista_ficha');
        $this->assertStringNotContainsString('No puede irse solo/a a casa.', $html);
        $this->assertStringContainsString('Sin contestar', $html);
    }

    /** Los datos personales, plegados al final y sin una llamada más. */
    public function test_la_ficha_pliega_los_datos_personales_y_la_familia()
    {
        $this->scp->fichaOverrides = array(
            'primary_address_street' => 'C/ Mayor 1', 'primary_address_postalcode' => '12001',
            'primary_address_city' => 'Castelló de la Plana',
            'stic_identification_type_c' => 'nif', 'stic_identification_number_c' => '12345678Z',
            'ajmcm_centro_educativo_c' => 'Consolación Castellón',
        );
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('<summary class="pl-fold-sum">Datos personales<span class="pl-fold-count">Castelló de la Plana</span>', $html);
        $this->assertStringContainsString('C/ Mayor 1, 12001 Castelló de la Plana', $html);
        $this->assertStringContainsString('12345678Z', $html);
        $this->assertStringContainsString('Consolación Castellón', $html);
        $this->assertStringContainsString('<summary class="pl-fold-sum">Autorizaciones', $html);
        $this->assertStringNotContainsString('<summary class="pl-fold-sum">Familia', $html);
        $this->assertStringNotContainsString('google.com/maps', $html);
        // Plegados AL FINAL: después del pañuelo.
        $this->assertLessThan(strpos($html, 'Datos personales'), strpos($html, 'pl-panuelo'));
    }

    /** La ficha y la familia se cachean: la segunda visita no va al CRM a por ellas. */
    public function test_la_ficha_y_la_familia_se_cachean()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $this->render('single_stic_pasar_lista_ficha');
        $antes = count($this->scp->calls);
        $this->render('single_stic_pasar_lista_ficha');
        $segunda = array_slice($this->scp->calls, $antes);
        foreach ($segunda as $c) {
            $this->assertStringNotContainsString('getRecordDetail:Contacts', (string) $c);
            $this->assertStringNotContainsString('stic_personal_environment', (string) $c);
        }
    }

    /**
     * LA FOTO, SOLO DE QUIEN TIENE (16/10/2026): el mapa trae el nombre del
     * archivo, así que quien no tiene no se pide, y quien tiene lleva la
     * versión en la URL para cachearla un año. Sin el dato, como siempre.
     */
    public function test_el_avatar_pide_la_foto_solo_si_la_hay_y_versionada()
    {
        $sin = sticpa_pl_avatar_html(array('id' => 'c1', 'initials' => 'SV', 'foto' => ''), true);
        $this->assertStringNotContainsString('<img', $sin);
        $this->assertStringContainsString('SV', $sin);

        $con = sticpa_pl_avatar_html(array('id' => 'c1', 'initials' => 'SV', 'foto' => 'abc1234567'), true);
        $this->assertStringContainsString('persona=c1&amp;v=abc1234567', $con);

        $nose = sticpa_pl_avatar_html(array('id' => 'c1', 'initials' => 'SV'), true);
        $this->assertStringContainsString('persona=c1"', $nose);
    }

    /**
     * LA FAMILIA (16/10/2026): la consulta pide SOLO campos planos —la forma
     * que funciona en producción—; la misma madre dos veces es una fila; el
     * tutor 1 es el primero que se dio de alta; y una relación sin el id del
     * familiar se resuelve preguntando al registro de familia.
     */
    public function test_la_familia_ordena_por_alta_junta_duplicados_y_tiene_respaldo()
    {
        $nvl = function ($campos) {
            $v = new stdClass();
            foreach ($campos as $k => $val) {
                $v->$k = (object) array('name' => $k, 'value' => $val);
            }
            return (object) array('name_value_list' => $v);
        };
        $scp = new class($nvl) {
            public $lastError = '';
            public $pedidos = array();
            private $nvl;
            public function __construct($nvl) { $this->nvl = $nvl; }
            public function getRelatedElementsForLoggedUser($p)
            {
                $this->pedidos[] = $p;
                $n = $this->nvl;
                if ($p['module_name'] === 'stic_Personal_Environment') {
                    // El respaldo: desde el registro de familia, su contacto.
                    if ($p['module_id'] === 'pe4' && $p['link_field_name'] === 'stic_personal_environment_contacts_1') {
                        return array($n(array('id' => 'abuela', 'first_name' => 'Rosa', 'last_name' => 'Pi',
                            'name' => 'Rosa Pi', 'phone_mobile' => '611', 'email1' => 'rosa@x.es')));
                    }
                    return array();
                }
                if ($p['link_field_name'] !== 'stic_personal_environment_contacts') {
                    return array();
                }
                $fila = function ($id, $fam, $alta) use ($n) {
                    return $n(array('id' => $id, 'relationship_type' => 'mother', 'end_date' => '',
                        'date_entered' => $alta,
                        'stic_personal_environment_contactscontacts_ida' => 'kid',
                        'stic_personal_environment_contacts_1contacts_ida' => $fam));
                };
                return array(
                    // Padre y madre del mismo minuto: desempata la hora del id.
                    $fila('00000002-0000-0000-0000-6ab5976c8184', 'madre-nueva', '2026-09-24 19:36:00'),
                    $fila('00000001-0000-0000-0000-6ab5974effb2', 'padre', '2026-09-24 19:36:00'),
                    $fila('pe3', 'madre-vieja', '2025-08-31 22:00:00'),
                    $fila('pe4', '', '2026-10-01 10:00:00'),
                );
            }
            public function getRecordsModule($m, $q, $f)
            {
                $n = $this->nvl;
                return array(
                    $n(array('id' => 'madre-nueva', 'first_name' => 'Carmen', 'last_name' => 'Soria Tena',
                        'name' => 'Carmen Soria Tena', 'phone_mobile' => '600000092', 'email1' => '')),
                    $n(array('id' => 'madre-vieja', 'first_name' => 'Carmen', 'last_name' => 'Soria Tena',
                        'name' => 'Carmen Soria Tena', 'phone_mobile' => '', 'email1' => 'carmen@x.es')),
                    $n(array('id' => 'padre', 'first_name' => 'Paco', 'last_name' => 'Flores',
                        'name' => 'Paco Flores', 'phone_mobile' => '600', 'email1' => '')),
                );
            }
        };
        $fam = sticpa_pl_family_fetch($scp, 'kid');

        // Sin enlaces anidados: es lo que tumbaba la consulta entera.
        foreach ($scp->pedidos as $p) {
            $this->assertSame(array(), $p['related_module_link_name_to_fields_array']);
        }
        // La madre repetida es UNA fila, con el móvil de una y el correo de la
        // otra, y por ser la vieja (2025) es el tutor 1.
        $this->assertSame(array('Carmen Soria Tena', 'Paco Flores', 'Rosa Pi'), array_column($fam, 'name'));
        $this->assertSame('600000092', $fam[0]['mobile']);
        $this->assertSame('carmen@x.es', $fam[0]['email']);
        // El respaldo trae a quien la relación no nombraba.
        $this->assertSame('rosa@x.es', $fam[2]['email']);
    }

    /** El tutor 1 de dos altas del mismo minuto: el de la hora menor en el id. */
    public function test_el_orden_de_alta_desempata_por_la_hora_del_id()
    {
        $padre = sticpa_pl_orden_alta('00000569-4eee-dbcc-855e-6ab5974effb2', '2026-09-24 19:36:00');
        $madre = sticpa_pl_orden_alta('000002ae-4387-fb62-fe47-6ab5976c8184', '2026-09-24 19:36:00');
        $this->assertLessThan($madre, $padre);
        // Un id al azar no desempata, pero tampoco adelanta a nadie.
        $this->assertGreaterThan($padre, sticpa_pl_orden_alta('83da138e-a55d-402e-898f-bf053d479361', '2026-09-24 19:36:00'));
    }

    /**
     * LAS CONVIVENCIAS Y SALIDAS EN LA FICHA (17/10/2026): redondas en la
     * fila de cuadraditos, en su fecha, y en una lista debajo. Dos días con
     * «vino» uno = vino. Sin lista pasada, «Sin lista»; lo que aún no ha sido,
     * «Apuntado/a» y sin cuadradito. El de los sábados no sale como evento.
     */
    public function test_la_ficha_enseña_los_eventos_del_curso()
    {
        $this->scp->conEventos = true;
        $this->scp->evPersona = true;
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('pl-sq pl-sq--yes pl-sq--ev', $html);
        $this->assertMatchesRegularExpression('/title="15 Nov · Convivencia MIC y COM · Vino"/u', $html);
        $evs = substr($html, strpos($html, 'pl-att-evs'));
        $this->assertStringContainsString('Salida al parque', $evs);
        $this->assertStringContainsString('Sin lista', $evs);
        $this->assertStringContainsString('Campamento de Navidad', $evs);
        $this->assertStringContainsString('Apuntado/a', $evs);
        $this->assertStringNotContainsString('Sesiones semanales', $evs);
        // Lo futuro no lleva cuadradito en la fila.
        $this->assertStringNotContainsString('Campamento de Navidad · ', substr($html, 0, strpos($html, 'pl-att-evs')));
        // Por orden de fecha: la salida (4 oct) antes que la convivencia.
        $this->assertLessThan(strpos($evs, 'Convivencia MIC y COM'), strpos($evs, 'Salida al parque'));
    }

    /** La ficha de alguien sin grupo se abre desde Grupos y fichas. */
    public function test_la_ficha_se_abre_sin_grupo()
    {
        $_REQUEST = array('participante' => 'c7', 'vengo' => 'az');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringNotContainsString('no está en el grupo indicado', $html);
        $this->assertStringContainsString('Sin grupo', $html);
    }

    /** Con un grupo que no es el suyo se sigue cortando, como siempre. */
    public function test_la_ficha_sin_grupo_no_se_abre_con_un_grupo_ajeno()
    {
        $_REQUEST = array('participante' => 'c7', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('no está en el grupo indicado', $html);
    }

    /** Y la de alguien que no es de la delegación, sin grupo, tampoco. */
    public function test_la_ficha_sin_grupo_no_abre_a_cualquiera()
    {
        $_REQUEST = array('participante' => 'zz-de-fuera');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('no está en el grupo indicado', $html);
    }

    /**
     * EL EVENTO DE REUNIONES CON EL CÓDIGO DE LA DELEGACIÓN (16/10/2026). El de
     * Castellón se llama «… programación CS 2026-2027» y el nombre exacto no
     * casaba: Reuniones salía vacía, y crear una abría un segundo evento.
     */
    public function test_reuniones_encuentra_el_evento_con_el_codigo_de_la_delegacion()
    {
        $this->scp->coordEtapa = 'COM';
        $this->scp->reunionesConCodigo = true;
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_reuniones'),
            'pl_reunion_name' => 'Programación 2.º trimestre',
            'pl_reunion_date' => '2026-01-17',
            'pl_reunion_time' => '19:00',
            'pl_reunion_hours' => '2',
        );
        $html = $this->render('single_stic_pasar_lista_reuniones');

        $this->assertStringContainsString('Reunión creada', $html);
        $events = array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Events';
        });
        $this->assertSame(array(), array_values($events), 'no se abre un segundo evento');
    }

    public function test_es_evento_reuniones_acepta_el_codigo_y_no_otro_curso()
    {
        $this->assertTrue(sticpa_pl_es_evento_reuniones('Monitores | Reuniones de programación 2025-2026'));
        $this->assertTrue(sticpa_pl_es_evento_reuniones('Monitores | Reuniones de programación CS 2025-2026'));
        $this->assertTrue(sticpa_pl_es_evento_reuniones('monitores | reuniones de programacion 2025-2026 · CS'));
        $this->assertFalse(sticpa_pl_es_evento_reuniones('Monitores | Reuniones de programación CS 2024-2025'));
        $this->assertFalse(sticpa_pl_es_evento_reuniones('COM | Curso 2025-2026 · CS'));
    }

    /**
     * «CREAR LA SESIÓN DE HOY» (16/10/2026): un evento sin sesiones ya no es un
     * callejón sin salida en la lista de monitores.
     */
    public function test_monitores_sin_sesiones_ofrece_crear_la_de_hoy()
    {
        $this->scp->coordEtapa = 'COM';
        $this->scp->sinSesiones = true;
        $html = $this->render('single_stic_pasar_lista_monitores');

        $this->assertStringContainsString('Este evento aún no tiene sesiones', $html);
        $this->assertStringContainsString('name="pl_crear_sesion_hoy"', $html);
        $this->assertStringContainsString('class="pl-back"', $html);
    }

    public function test_monitores_crea_la_sesion_de_hoy_y_abre_la_lista()
    {
        $this->scp->coordEtapa = 'COM';
        $this->scp->sinSesiones = true;
        $_POST = array('pl_nonce' => wp_create_nonce('pl_monitores_hoy'), 'pl_crear_sesion_hoy' => '1');
        $html = $this->render('single_stic_pasar_lista_monitores');

        $sessions = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Sessions';
        }));
        $this->assertCount(1, $sessions);
        $this->assertStringContainsString('lista del', $sessions[0]['data']['name']);
        $this->assertStringNotContainsString('Este evento aún no tiene sesiones', $html);
    }

    public function test_marcar_sin_sesiones_ofrece_crear_la_de_hoy()
    {
        $this->scp->sinSesiones = true;
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_marcar');

        $this->assertStringContainsString('name="pl_crear_sesion_hoy"', $html);
    }

    /** Sin su nonce no se crea nada. */
    public function test_crear_sesion_de_hoy_sin_nonce_no_escribe()
    {
        $this->scp->sinSesiones = true;
        $_REQUEST = array('grupo' => 'g1');
        $_POST = array('pl_crear_sesion_hoy' => '1', 'pl_nonce' => 'malo');
        $this->render('single_stic_pasar_lista_marcar');

        $this->assertSame(array(), array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Sessions';
        })));
    }

    /** La vista por curso, que cruza los grupos: era lo que faltaba. */
    public function test_mis_grupos_por_curso_agrupa_cruzando_grupos()
    {
        $_REQUEST = array('ver' => 'cursos');
        $html = $this->render('single_stic_mis_grupos');

        // g1 es «1º ESO» en el doble: su gente sale bajo ese título, junta,
        // aunque estuvieran repartidos en varios grupos.
        $this->assertStringContainsString('1 ESO', $html);
        $this->assertStringContainsString('Solete Valverde', $html);
        // Y el título lleva su recuento: c1, c2 y c3 (plan 043, fila 4).
        $this->assertStringContainsString('3 chavalines', $html);
    }

    /** El buscador: solo se pinta una vez y con su mensaje de «nada coincide». */
    public function test_mis_grupos_lleva_buscador()
    {
        $html = $this->render('single_stic_mis_grupos');

        $this->assertSame(1, substr_count($html, 'data-pl-filter '));
        $this->assertStringContainsString('data-pl-filter-empty', $html);
    }

    /**
     * Mis grupos es de los CHAVALES (28/09/2026). La pestaña «Monitores» se fue
     * a Coordinación: un `?quien=monitores` viejo no pinta ni la pestaña ni la
     * lista de nadie, ni siquiera a quien coordina.
     */
    public function test_mis_grupos_ya_no_tiene_pestana_de_monitores()
    {
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('quien' => 'monitores');
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringNotContainsString('pl-tabs--quien', $html);
        $this->assertStringNotContainsString('Chavales</a>', $html);
        $this->assertStringContainsString('Tus grupos', $html);
    }

    /**
     * Dentro de un grupo, un monitor raso ve quién lo lleva pero SIN enlace: la
     * ficha de un monitor es de coordinación y acompañamiento, y el enlace
     * acababa en «Esta pantalla es de coordinación».
     */
    public function test_mis_grupos_un_monitor_raso_ve_a_sus_companeros_sin_enlace()
    {
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringContainsString('David Soler', $html);
        $this->assertStringNotContainsString('single_stic_pasar_lista_monitor&amp;monitor=', $html);
    }

    /** Y quien coordina sí llega desde el grupo a la ficha del monitor. */
    public function test_mis_grupos_coordinacion_abre_la_ficha_del_monitor_desde_el_grupo()
    {
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('grupo' => 'g1');
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringContainsString('single_stic_pasar_lista_monitor&amp;monitor=', $html);
    }

    // ---- Coordinación: la portada ------------------------------------------

    /** Sin coordinar ni acompañar, la portada lo dice y no enseña a nadie. */
    public function test_coordinacion_cerrada_a_un_monitor_raso()
    {
        $html = $this->render('single_stic_coordinacion');

        $this->assertStringContainsString('Esta pantalla es de coordinación', $html);
        $this->assertStringNotContainsString('single_stic_pasar_lista_monitor&amp;monitor=', $html);
    }

    /** Coordinación: sus listas, el resumen y el equipo por etapa, con buscador. */
    public function test_coordinacion_junta_listas_resumen_y_equipo()
    {
        $this->scp->coordEtapa = 'COM';
        $html = $this->render('single_stic_coordinacion');

        $this->assertStringContainsString('single_stic_pasar_lista_monitores', $html);
        $this->assertStringContainsString('single_stic_pasar_lista_reuniones', $html);
        $this->assertStringContainsString('single_stic_pasar_lista_resumen', $html);
        $this->assertStringContainsString('David Soler', $html);
        $this->assertStringContainsString('single_stic_pasar_lista_monitor&amp;monitor=', $html);
        // El alcance, de subtítulo.
        $this->assertStringContainsString('COM', $html);
        // Un solo buscador, y las filas de navegación fuera de lo que filtra.
        $this->assertSame(1, substr_count($html, 'data-pl-filter '));
        $this->assertStringContainsString('pl-list--nav', $html);
        // Y el equipo va DEBAJO de las listas.
        $this->assertLessThan(strpos($html, 'David Soler'), strpos($html, 'single_stic_pasar_lista_reuniones'));
    }

    /**
     * EL FALLO: quien solo acompaña tenía «Monitores» en el menú y la pantalla
     * le decía «es de coordinación». Ahora entra, ve las fichas, y no se le
     * ofrecen ni la lista del sábado ni las reuniones, que no son suyas.
     */
    public function test_coordinacion_deja_entrar_a_quien_solo_acompana()
    {
        $this->scp->isAcomp = true;
        $html = $this->render('single_stic_coordinacion');

        $this->assertStringNotContainsString('Esta pantalla es de coordinación', $html);
        $this->assertStringContainsString('Acompañamiento', $html);
        $this->assertStringContainsString('single_stic_pasar_lista_monitor&amp;monitor=', $html);
        $this->assertStringNotContainsString('single_stic_pasar_lista_monitores', $html);
        $this->assertStringNotContainsString('single_stic_pasar_lista_reuniones', $html);
    }

    /** Un modo inventado en la URL no rompe nada: se cae al de por defecto. */
    public function test_mis_grupos_ignora_un_modo_inventado()
    {
        $_REQUEST = array('ver' => '<script>');
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('Tus grupos', $html);
    }

    // ---- Anterior / siguiente en la ficha --------------------------------

    /**
     * Leer varias fichas seguidas sin volver al índice. El pie lleva el NOMBRE
     * de quien viene, que es lo que lo hace usable, y la posición.
     */
    public function test_ficha_lleva_anterior_y_siguiente_con_nombre()
    {
        // g1 ordenado por apellido: Marta Adulta, Jaume Pascual, Solete
        // Valverde. Jaume está en medio, así que tiene los dos lados.
        $_REQUEST = array('participante' => 'c2', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('pl-pager', $html);
        $this->assertStringContainsString('Marta Adulta', $html);
        $this->assertStringContainsString('Solete Valverde', $html);
        $this->assertStringContainsString('2 de 3', $html);
        $this->assertStringContainsString('participante=c1', $html);
        $this->assertStringContainsString('participante=c3', $html);
        // No arrastra la sesión: leer no es marcar.
        $this->assertStringNotContainsString('&sesion=', $html);
    }

    /** El primero no tiene anterior, pero el hueco se mantiene: si no, el
     *  «siguiente» se descoloca al centro y parece otro botón. */
    public function test_ficha_del_primero_no_inventa_un_anterior()
    {
        $_REQUEST = array('participante' => 'c3', 'grupo' => 'g1');   // Marta Adulta
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('pl-pager-side--none', $html);
        $this->assertStringContainsString('1 de 3', $html);
        // Y NO da la vuelta al último: eso es releer creyendo que avanzas.
        $this->assertSame(1, substr_count($html, 'pl-pager-side--none'));
    }

    /** La foto en la ficha, que es donde se pidió que se viera. */
    public function test_ficha_pide_la_foto_del_participante()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('action=stic_pl_photo', $html);
        $this->assertStringContainsString('persona=c1', $html);
        $this->assertStringContainsString('pl-ident-avatar', $html);
    }

    /**
     * DE DÓNDE VIENES. Llegando desde «Mis grupos», la flecha de atrás vuelve
     * ahí: devolverte a la lista de marcar sería el precio que esa pantalla
     * existe justo para no pagar.
     */
    public function test_ficha_vuelve_a_donde_venias()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1', 'vengo' => 'grupo');
        $html = $this->render('single_stic_pasar_lista_ficha');
        $this->assertStringContainsString('single_stic_mis_grupos&amp;grupo=g1', $html);

        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1', 'vengo' => 'az');
        $html = $this->render('single_stic_pasar_lista_ficha');
        $this->assertStringContainsString('single_stic_mis_grupos&amp;ver=az', $html);

        // Sin `vengo`, la de siempre: se ha llegado desde marcar.
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');
        $this->assertStringContainsString('single_stic_pasar_lista_marcar&amp;grupo=g1', $html);
    }

    /** Un `vengo` inventado no se convierte en un enlace: se cae al de siempre. */
    public function test_ficha_ignora_un_vengo_inventado()
    {
        $_REQUEST = array(
            'participante' => 'c1', 'grupo' => 'g1',
            'vengo' => 'https://evil.example/x',
        );
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringNotContainsString('evil.example', $html);
        $this->assertStringContainsString('single_stic_pasar_lista_marcar&amp;grupo=g1', $html);
    }

    // ---- Color por curso, orden de monitores y gente sin grupo -----------

    /**
     * El color de las cabeceras de curso: más intenso cuanto más mayores. Y NO
     * puede contradecir al orden, porque sale del mismo rank.
     */
    public function test_intensidad_de_curso_crece_con_la_edad()
    {
        $escalera = array('Infantil 3', '1º Primaria', '6º Primaria', '1 ESO',
            '4º ESO', '1º Bachillerato', 'FP', 'Universidad', 'Adultos');

        $previo = -1.0;
        foreach ($escalera as $curso) {
            $hoy = sticpa_pl_curso_intensidad($curso);
            $this->assertGreaterThan(
                $previo,
                $hoy,
                $curso . ' tiene que ser MÁS intenso que el curso anterior.'
            );
            $this->assertLessThanOrEqual(1.0, $hoy);
            $previo = $hoy;
        }
    }

    /**
     * FP tenía base 350, que no es múltiplo de cien: la primera versión lo
     * descomponía con `% 100` y lo colaba por delante de universidad.
     */
    public function test_intensidad_no_se_rompe_con_las_etapas_de_base_rara()
    {
        $this->assertLessThan(
            sticpa_pl_curso_intensidad('Universidad'),
            sticpa_pl_curso_intensidad('FP'),
            'FP va antes que universidad, así que tiene que ser menos intenso.'
        );
        $this->assertLessThan(
            sticpa_pl_curso_intensidad('Adultos'),
            sticpa_pl_curso_intensidad('Universidad')
        );
    }

    /** Lo que no se reconoce no se colorea: un color inventado miente. */
    public function test_intensidad_de_un_curso_desconocido_es_negativa()
    {
        $this->assertLessThan(0, sticpa_pl_curso_intensidad(''));
        $this->assertLessThan(0, sticpa_pl_curso_intensidad('Lo que sea'));
    }

    /** Y en pantalla: cada curso lleva su punto graduado. */
    public function test_mis_grupos_por_curso_pinta_los_puntos_graduados()
    {
        $_REQUEST = array('ver' => 'cursos');
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringContainsString('pl-curso-dot', $html);
        $this->assertStringContainsString('opacity:', $html);
        // «Sin curso» va en gris y sin punto graduado: no se colorea lo que no
        // se entiende.
        $this->assertStringContainsString('background:var(--gray-300)', $html);
    }

    /**
     * ORDEN DE MONITORES: curso, luego GRUPO —los del mismo grupo seguidos— y
     * luego apellido.
     */
    public function test_monitores_del_mismo_grupo_van_seguidos()
    {
        $this->scp->coordEtapa = '';        // alcance ancho: entran las dos etapas
        $this->scp->monitorDeDosEtapas = true;
        $groups = sticpa_pl_groups($this->scp);
        $monitors = sticpa_pl_monitors_of($this->scp, $groups);

        $this->assertNotEmpty($monitors);
        // El orden por curso no se rompe...
        $ranks = array();
        $grupos = array();
        foreach ($monitors as $m) {
            $ranks[] = isset($m['rank']) ? (int) $m['rank'] : 99999;
            $grupos[] = isset($m['grupo']) ? $m['grupo'] : '';
        }
        $ordenados = $ranks;
        sort($ordenados);
        $this->assertSame($ordenados, $ranks, 'Los monitores tienen que ir por curso.');

        // ...y dentro de un mismo curso, los del mismo grupo van SEGUIDOS: un
        // código de grupo no puede aparecer, desaparecer y volver.
        $vistos = array();
        $ultimo = null;
        foreach ($grupos as $g) {
            if ($g === $ultimo) {
                continue;
            }
            $this->assertNotContains(
                $g,
                $vistos,
                'El grupo ' . $g . ' sale en dos tramos: los del mismo grupo tienen que ir seguidos.'
            );
            $vistos[] = $g;
            $ultimo = $g;
        }
    }

    /** Las flechas también en la ficha del monitor. */
    public function test_ficha_del_monitor_lleva_anterior_y_siguiente()
    {
        $this->scp->coordEtapa = '';
        $_REQUEST = array('monitor' => 'm10');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('pl-pager', $html);
        $this->assertStringContainsString('David Soler', $html);
        $this->assertStringContainsString('monitor=m1', $html);
    }

    /**
     * Llegando desde un grupo, las flechas recorren LOS MONITORES DE ESE GRUPO.
     * Pasar de un monitor de MIC a uno de LC porque tocaba alfabéticamente no
     * es leer una lista, es perderse.
     */
    public function test_flechas_del_monitor_se_ciñen_al_grupo_del_que_vienes()
    {
        $this->scp->coordEtapa = '';
        // g3 (Los Micos) solo tiene a Jaime Bort: sin vecinos, no hay pie.
        $_REQUEST = array('monitor' => 'm10', 'vengo' => 'grupo', 'vgrupo' => 'g3');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringNotContainsString('pl-pager', $html);
        // Pero la vuelta atrás sí lleva a ese grupo.
        $this->assertStringContainsString('single_stic_mis_grupos&amp;grupo=g3', $html);
    }

    /** La gente sin grupo: la tarjeta del final del índice, y su vista. */
    public function test_mis_grupos_ofrece_vincular_a_quien_no_tiene_grupo()
    {
        $html = $this->render('single_stic_mis_grupos');
        // c7 y c8 están en el doble sin grupo.
        $this->assertStringContainsString('pl-orphans', $html);
        $this->assertStringContainsString('2 personas sin grupo', $html);
        $this->assertStringContainsString('ver=sueltos', $html);
    }

    /** Un monitor raso ve la lista, pero no puede vincular a nadie. */
    public function test_vista_de_sueltos_no_deja_vincular_a_un_monitor_raso()
    {
        $_REQUEST = array('ver' => 'sueltos');
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringContainsString('Sol Mesado', $html);
        $this->assertStringNotContainsString('pl_assign_rel', $html);
        $this->assertStringContainsString('cosa de coordinación', $html);
    }

    /** Coordinación lo arregla ahí mismo, con el curso del grupo a la vista. */
    public function test_vista_de_sueltos_deja_vincular_a_coordinacion()
    {
        $this->scp->coordEtapa = '';
        $_REQUEST = array('ver' => 'sueltos');
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringContainsString('pl_assign_rel', $html);
        $this->assertStringContainsString('pl_assign_group', $html);
        // El curso va en la opción: sin él no se puede decidir a dónde va nadie.
        $this->assertStringContainsString('1 ESO', $html);
    }

    /** Sin nonce válido no se escribe nada, aunque coordines. */
    public function test_vincular_sin_nonce_no_escribe()
    {
        $this->scp->coordEtapa = '';
        $_REQUEST = array('ver' => 'sueltos');
        $_POST = array('pl_assign_rel' => 'r7', 'pl_assign_group' => 'g1');

        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringContainsString('sesión ha caducado', $html);
        $escrituras = array_filter($this->scp->relationships, function ($r) {
            return $r['module'] === 'stic_Contacts_Relationships';
        });
        $this->assertEmpty($escrituras, 'Sin nonce no se toca ni una relación.');
    }

    /**
     * «VINCULAR» EN LA PRIMERA FILA VINCULA LA PRIMERA FILA. Todas las filas
     * iban en el mismo formulario con un desplegable que se llamaba igual, y
     * PHP se quedaba con el del último —vacío—: con dos personas sueltas, la
     * primera no se podía vincular (26/09/2026).
     */
    public function test_vincular_en_una_fila_usa_su_propio_desplegable()
    {
        $this->scp->coordEtapa = '';
        $_REQUEST = array('ver' => 'sueltos');
        $html = $this->render('single_stic_mis_grupos');
        $this->assertStringContainsString('name="pl_assign_group[r7]"', $html);
        $this->assertStringContainsString('name="pl_assign_group[r8]"', $html);

        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_mis_grupos'),
            'pl_assign_rel' => 'r7',
            'pl_assign_group' => array('r7' => 'g1', 'r8' => ''),
        );
        $this->render('single_stic_mis_grupos');
        $escrituras = array_values(array_filter($this->scp->relationships, function ($r) {
            return $r['module'] === 'stic_Contacts_Relationships';
        }));
        $this->assertCount(1, $escrituras);
        $this->assertSame('r7', $escrituras[0]['id']);
        $this->assertSame(array('g1'), $escrituras[0]['ids']);
    }

    /** Una relación que no es de la delegación no se vincula, aunque coordines. */
    public function test_vincular_una_relacion_de_otra_delegacion_no_escribe()
    {
        $this->scp->coordEtapa = '';
        $_REQUEST = array('ver' => 'sueltos');
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_mis_grupos'),
            'pl_assign_rel' => 'rel-de-otra-delegacion',
            'pl_assign_group' => array('rel-de-otra-delegacion' => 'g1'),
        );
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringContainsString('No se ha podido vincular', $html);
        $this->assertSame(array(), $this->scp->relationships);
    }

    /** Quien cuelga de un grupo COMODÍN tampoco está en ningún grupo: sale suelta. */
    public function test_un_grupo_comodin_cuenta_como_sin_grupo()
    {
        $this->scp->coordEtapa = '';
        $this->scp->conComodin = true;
        $_REQUEST = array('ver' => 'sueltos');
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringContainsString('Mencia Saiz', $html);
        $this->assertStringContainsString('name="pl_assign_group[r30]"', $html);
    }

    /**
     * Coordinación → Tu equipo: los monitores sin grupo, arriba y con
     * «Vincular», para quien coordina toda la delegación. Y no se repiten en
     * «Sin etapa». (Antes vivía en la pestaña Monitores de Mis grupos.)
     */
    public function test_coordinacion_monitores_sin_grupo_se_vinculan_ahi()
    {
        $this->scp->coordEtapa = '';
        $html = $this->render('single_stic_coordinacion');

        $this->assertStringContainsString('name="pl_assign_group[r9]"', $html);
        $this->assertSame(1, substr_count($html, '<span class="pl-name">Un Monitor</span>'), 'una sola fila');
        $this->assertStringNotContainsString('Sin etapa', $html);
    }

    /** Y el vincular de Coordinación escribe, con su propio nonce. */
    public function test_coordinacion_vincula_un_monitor_sin_grupo()
    {
        $this->scp->coordEtapa = '';
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_coordinacion'),
            'pl_assign_rel' => 'r9',
            'pl_assign_group' => array('r9' => 'g1'),
        );
        $html = $this->render('single_stic_coordinacion');

        $this->assertStringContainsString('Vinculado', $html);
    }

    /** La ficha de un monitor sin grupo dice que no tiene y deja vincularlo. */
    public function test_la_ficha_de_un_monitor_sin_grupo_deja_vincularlo()
    {
        $this->scp->coordEtapa = '';
        $_REQUEST = array('monitor' => 'm9');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('Sin grupo asignado', $html);
        $this->assertStringContainsString('name="pl_assign_group[r9]"', $html);

        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_asignar_m9'),
            'pl_assign_rel' => 'r9',
            'pl_assign_group' => array('r9' => 'g1'),
        );
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('Vinculado', $html);
        $escrituras = array_values(array_filter($this->scp->relationships, function ($r) {
            return $r['module'] === 'stic_Contacts_Relationships';
        }));
        $this->assertCount(1, $escrituras);
        $this->assertSame('r9', $escrituras[0]['id']);
        $this->assertSame('ajmcm_grupos_stic_contacts_relationships', $escrituras[0]['link']);
    }

    /** Desde la ficha solo se vincula SU relación: otra que llegue en el POST, no. */
    public function test_la_ficha_no_vincula_otra_relacion_que_la_suya()
    {
        $this->scp->coordEtapa = '';
        $_REQUEST = array('monitor' => 'm9');
        $_POST = array(
            'pl_nonce' => wp_create_nonce('pl_asignar_m9'),
            'pl_assign_rel' => 'r7',
            'pl_assign_group' => array('r7' => 'g1'),
        );
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('Elige un grupo de la lista', $html);
        $this->assertSame(array(), $this->scp->relationships);
    }

    // ---- Salud arriba ----------------------------------------------------

    /**
     * LO QUE PUEDE ACABAR EN URGENCIAS VA ARRIBA. Estaba tras contacto,
     * asistencia y avisos: cuatro secciones de scroll hasta «Frutos secos
     * (anafilaxia)». Un dato así no puede estar donde solo lo ve quien va
     * buscándolo. Sube el RESUMEN, en una cajita; los campos con su etiqueta
     * se quedan abajo, que el espacio de arriba es lo más caro que hay.
     */
    public function test_la_cajita_de_lo_urgente_va_antes_que_todo_lo_demas()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $salud = strpos($html, 'pl-urge');
        $this->assertNotFalse($salud, 'La ficha tiene que enseñar la cajita.');

        foreach (array('Contacto', 'Asistencia', 'Avisos de comportamiento',
            'Autorizaciones', 'Pañuelo') as $seccion) {
            $pos = strpos($html, $seccion);
            $this->assertNotFalse($pos);
            $this->assertLessThan(
                $pos,
                $salud,
                'La salud tiene que ir ANTES de «' . $seccion . '».'
            );
        }
    }

    /**
     * La cajita lleva el TEXTO de la alergia, no un «tiene alergias, mira
     * abajo»: quien lea solo la cajita tiene que saber de qué, o no sirve para
     * nada y encima da la falsa sensación de estar informado.
     */
    public function test_la_cajita_dice_de_que_es_la_alergia()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $caja = substr($html, strpos($html, 'pl-urge'), 600);
        $this->assertStringContainsString('Frutos secos (anafilaxia)', $caja);
    }

    /** Y los avisos abiertos, que es lo otro que hay que saber ya. */
    public function test_la_cajita_cuenta_los_avisos_abiertos()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringContainsString('pl-urge-bit--avisos', $html);
        $this->assertStringContainsString('2 avisos', $html);
    }

    /**
     * La sección de Salud sigue ABAJO y con sus etiquetas. Arriba va el
     * resumen para el vistazo de tres segundos; abajo, la ficha médica para
     * cuando se busca un dato concreto.
     */
    public function test_la_seccion_de_salud_sigue_abajo_con_sus_etiquetas()
    {
        $_REQUEST = array('participante' => 'c1', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $caja = strpos($html, 'pl-urge');
        $seccion = strpos($html, '>Salud<');
        $this->assertNotFalse($seccion, 'La sección de Salud tiene que seguir existiendo.');
        $this->assertGreaterThan($caja, $seccion, 'La sección va DEBAJO de la cajita.');
        // Con su etiqueta, que es lo que la cajita no lleva.
        $this->assertStringContainsString('>Alergias<', $html);
    }

    /**
     * Una ficha sin nada de salud no pinta la tarjeta, y sobre todo no pinta el
     * rojo: una tarjeta vacía en todas las fichas enseña a no mirarla, y el día
     * que tenga contenido tampoco se mirará.
     */
    public function test_sin_datos_de_salud_no_hay_tarjeta_ni_rojo()
    {
        $_REQUEST = array('participante' => 'c2', 'grupo' => 'g1');
        $html = $this->render('single_stic_pasar_lista_ficha');

        $this->assertStringNotContainsString('>Salud<', $html);
        // Y sin nada urgente que decir, tampoco hay cajita: una vacía en todas
        // las fichas enseña a no mirarla.
        $this->assertStringNotContainsString('pl-urge', $html);
    }

    // ---- La ficha del monitor: lo que bloquea, arriba --------------------

    /**
     * EL CERTIFICADO DE DELITOS SEXUALES NO ES UN CAMPO MÁS. Sin él esa persona
     * no puede estar con menores, y estaba enterrado bajo asistencia, grupos y
     * seguimientos, dentro de una lista de nueve filas donde ocho están bien.
     */
    public function test_la_ficha_del_monitor_avisa_de_lo_que_falta()
    {
        $this->scp->coordEtapa = 'COM';
        $this->scp->fichaOverrides = array('ajmcm_cert_del_sex_c' => '0');
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringContainsString('pl-urge', $html);
        $this->assertStringContainsString('Certificado de delitos sexuales', $html);
        // Y va ANTES de todo lo demás.
        $this->assertLessThan(
            strpos($html, 'Cómo va este curso'),
            strpos($html, 'pl-urge')
        );
    }

    /**
     * Con todo en regla no se pinta nada: una cajita verde de «todo bien» en
     * cada ficha enseña a no mirarla, y el día que se ponga roja tampoco se
     * verá.
     */
    public function test_la_ficha_del_monitor_no_pinta_cajita_si_esta_todo_bien()
    {
        $this->scp->coordEtapa = 'COM';
        // El registro de ejemplo lleva `stic_conduct_code_c = 0`, que es el
        // valor REAL de la instancia: David Soler tiene el código de conducta
        // sin firmar. Para probar el caso «todo en regla» hay que ponerlo.
        $this->scp->fichaOverrides = array('stic_conduct_code_c' => '1');
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringNotContainsString('pl-urge', $html);
    }

    /**
     * Los PERMISOS no son incumplimientos. Un «no» en cesión de imágenes es una
     * decisión suya, y meterla en la cajita roja la convertiría en una lista de
     * reproches en vez de en lo que bloquea.
     */
    public function test_un_permiso_denegado_no_es_un_requisito_que_falta()
    {
        $this->scp->coordEtapa = 'COM';
        $this->scp->fichaOverrides = array(
            'stic_conduct_code_c' => '1',   // lo único que le falta de verdad
            'ajmcm_cesionimagenes_interne_c' => '0',
            'ajmcm_acepta_lopd_c' => '0',
        );
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $this->assertStringNotContainsString('pl-urge', $html);
    }

    // ---- Las dos puertas que faltaban ------------------------------------

    /**
     * Cada celda de la tira abre SU lista. Antes la tira era decoración dentro
     * del enlace de la fila: veías el hueco de hace tres sábados y para
     * corregirlo había que entrar al grupo y buscar la fecha a mano.
     */
    public function test_cada_celda_del_resumen_abre_su_lista()
    {
        $html = $this->render('single_stic_pasar_lista_resumen');

        $this->assertMatchesRegularExpression(
            // (Con `&desde=` detrás desde COO-3: la lista sabe volver al Resumen.)
            '/<a class="pl-cell[^"]*" href="\?internalpage=single_stic_pasar_lista_marcar&grupo=g1&sesion=s\d+(&desde=resumen)?"/',
            $html,
            'Cada celda tiene que enlazar a la lista de ESA sesión.'
        );
    }

    /**
     * En el móvil las celdas no se distinguen con el dedo: la tira lleva
     * además UN enlace al historial del grupo, hermano de las celdas (plan
     * 042, PL-6). Y la pastilla no dice «Al día» si hay huecos: en el doble
     * C1 tiene la última pasada y dos sin pasar.
     */
    public function test_la_tira_del_resumen_lleva_al_historial_y_la_pastilla_no_miente()
    {
        $html = $this->render('single_stic_pasar_lista_resumen');

        $this->assertStringContainsString(
            '<a class="pl-strip-link" href="?internalpage=single_stic_pasar_lista_grupos&grupo=g1&sesiones=1"',
            $html
        );
        // La fila de C1: su enlace lleva `&desde=resumen` desde COO-3.
        $fila = substr($html, strpos($html, 'grupo=g1&desde=resumen"'), 1500);
        $this->assertStringContainsString('2 sin pasar', $fila);
        $this->assertStringNotContainsString('Al día', $fila);
        $this->assertStringContainsString('Pasada', $fila);
    }

    /**
     * Y NO anidados: un `<a>` dentro de otro no es HTML válido y deja el de
     * fuera inalcanzable con el teclado. La cabecera y la tira son hermanas.
     */
    public function test_la_fila_del_resumen_no_anida_enlaces()
    {
        $html = $this->render('single_stic_pasar_lista_resumen');

        $fila = substr($html, strpos($html, '<div class="pl-grouprow">'), 1400);
        $this->assertStringContainsString('<div class="pl-grouprow">', $fila);
        $this->assertStringContainsString('<a class="pl-grouprow-top"', $fila);
        // Entre la apertura de la cabecera y la tira tiene que haber un cierre.
        $cabecera = strpos($fila, '<a class="pl-grouprow-top"');
        $tira = strpos($fila, '<div class="pl-strip">');
        $this->assertNotFalse($tira);
        $this->assertStringContainsString('</a>', substr($fila, $cabecera, $tira - $cabecera));
    }

    /**
     * El árbol tiene UNA puerta a «Mis grupos», al pie. Y solo una: veintiocho
     * filas con dos acciones cada una convierten un árbol que se escanea en un
     * menú que se lee.
     */
    public function test_el_arbol_lleva_a_mis_grupos_sin_cargar_las_filas()
    {
        $html = $this->render('single_stic_pasar_lista_grupos');

        $this->assertSame(1, substr_count($html, 'internalpage=single_stic_mis_grupos'));
        $this->assertStringContainsString('pl-footnote-link', $html);
        // Las filas siguen llevando a marcar y a nada más.
        $this->assertStringNotContainsString('pl-group"', substr(
            $html,
            strpos($html, 'pl-footnote-link')
        ));
    }

    // ---- El curso que se acaba -------------------------------------------

    /**
     * A PARTIR DEL 1 DE SEPTIEMBRE LOS CHAVALES DESAPARECEN, y hay que decirlo.
     *
     * Las relaciones de un curso se cierran el 31 de agosto. Al día siguiente el
     * mapa deja de traer participantes vigentes: los grupos siguen ahí, los
     * monitores también —sus relaciones no caducan a la vez— y los chavales se
     * esfuman de todas las listas.
     *
     * Visto el 04/09/2026 en el entorno real: 19 grupos, cero participantes
     * vigentes y ni una palabra que lo explicara. Quien abre eso concluye que la
     * aplicación se ha roto.
     */
    public function test_avisa_cuando_el_curso_se_ha_cerrado()
    {
        $this->scp->cursoCerrado = true;
        $GLOBALS['__stic_pl_now'] = mktime(12, 0, 0, 10, 1, 2026);
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringContainsString('pl-hint--warn', $html);
        $this->assertStringContainsString('relación vigente', $html);
        $this->assertStringContainsString('No es un fallo de la aplicación', $html);
    }

    /**
     * Y la señal es la CONTRADICCIÓN, no el cero: en pleno curso, con gente
     * vigente, ese aviso no puede salir. Un aviso que sale siempre no avisa.
     */
    public function test_en_pleno_curso_no_avisa_de_nada()
    {
        $html = $this->render('single_stic_mis_grupos');

        $this->assertStringNotContainsString('pl-hint--warn', $html);
    }

    // ---- COO-5: el escritorio de coordinación ------------------------------

    /**
     * EL RESUMEN, UNA COLUMNA POR ETAPA EN ESCRITORIO (plan 042, COO-5). La
     * rejilla la pone el CSS a partir de 1024 px; lo que fija el HTML es que
     * cada etapa vaya en su envoltorio con su título JUSTO antes de su lista
     * (el buscador esconde los dos juntos) y en el orden MIC, COM, LC.
     */
    public function test_el_resumen_envuelve_cada_etapa_en_su_columna()
    {
        $this->scp->coordEtapa = '';
        $html = $this->render('single_stic_pasar_lista_resumen');

        $this->assertSame(1, substr_count($html, '<div class="pl-etapas">'));
        preg_match_all(
            '#<section class="pl-etapa-col"><div class="pl-etapa-title"><span class="pl-etapa-dot"[^>]*></span>([A-Z]+)</div><div class="pl-list">#',
            $html,
            $m
        );
        $this->assertSame(array('MIC', 'COM', 'LC'), $m[1]);
        // Todas las filas de grupo siguen dentro de una columna.
        $this->assertSame(substr_count($html, '<div class="pl-grouprow">'), substr_count(
            substr($html, strpos($html, '<div class="pl-etapas">')),
            '<div class="pl-grouprow">'
        ));
    }

    /**
     * «TU EQUIPO», IGUAL: una columna por etapa. Y las tres puertas de arriba
     * no se marcan como solas; para quien solo acompaña, que tiene una, sí.
     */
    public function test_coordinacion_reparte_el_equipo_y_las_puertas()
    {
        $this->scp->coordEtapa = '';
        $html = $this->render('single_stic_coordinacion');

        $this->assertStringContainsString('<div class="pl-list pl-list--nav">', $html);
        $this->assertStringNotContainsString('pl-list--nav-solo', $html);
        $dir = substr($html, strpos($html, '<div class="pl-etapas">'));
        $this->assertGreaterThanOrEqual(2, substr_count($dir, '<section class="pl-etapa-col">'));
        $this->assertSame(substr_count($html, 'class="pl-rowwrap pl-rowlink"'), substr_count($dir, 'class="pl-rowwrap pl-rowlink"'));

        $this->setUp();
        $this->scp->isAcomp = true;
        $html = $this->render('single_stic_coordinacion');
        $this->assertStringContainsString('<div class="pl-list pl-list--nav pl-list--nav-solo">', $html);
    }

    /**
     * LA FICHA DEL MONITOR, DOS COLUMNAS: el papeleo a la derecha en
     * escritorio, pero DESPUÉS en el HTML, que es el orden del móvil y del
     * lector de pantalla (PASAR-LISTA-COORDINACION.md §4).
     */
    public function test_la_ficha_del_monitor_deja_el_papeleo_en_su_columna()
    {
        $this->scp->coordEtapa = 'COM';
        $_REQUEST = array('monitor' => 'm1');
        $html = $this->render('single_stic_pasar_lista_monitor');

        $layout = strpos($html, '<div class="pl-mon-layout"><div class="pl-mon-main">');
        $aside = strpos($html, '<div class="pl-mon-aside">');
        $this->assertNotFalse($layout);
        $this->assertNotFalse($aside);
        $main = substr($html, $layout, $aside - $layout);
        $papeleo = substr($html, $aside);
        foreach (array('pl-ident-name', 'Cómo va este curso', 'Sus grupos') as $aqui) {
            $this->assertStringContainsString($aqui, $main);
        }
        foreach (array('En regla', 'Datos MCM', 'Formación') as $alli) {
            $this->assertStringContainsString($alli, $papeleo);
            $this->assertStringNotContainsString('>' . $alli . '<', $main);
        }
    }

    // ---- Pasar lista en un EVENTO (el autobús) ---------------------------
    // inc/stic-pasar-lista-eventos.php · pages/single_stic_pasar_lista_evento.php

    /** Los eventos que se ofrecen: el de hoy primero; luego los próximos (el
     *  más cercano arriba) y los pasados (el más reciente arriba); fuera los de
     *  otro curso, los sin fecha y los que se excluyen (sesiones semanales,
     *  reuniones). */
    public function test_ev_clasificar_ordena_hoy_proximos_y_pasados()
    {
        $now = mktime(17, 0, 0, 11, 15, 2025);
        $rows = array(
            array('id' => 'lejos', 'name' => 'Campamento', 'start_date' => '2026-03-01 10:00:00', 'end_date' => '2026-03-03 10:00:00'),
            array('id' => 'vuelta', 'name' => 'Vuelta hoy', 'start_date' => '2025-11-13 10:00:00', 'end_date' => '2025-11-15 19:00:00'),
            array('id' => 'cerca', 'name' => 'Excursión', 'start_date' => '2025-11-22 10:00:00', 'end_date' => ''),
            array('id' => 'ida', 'name' => 'Ida hoy', 'start_date' => '2025-11-15 09:00:00', 'end_date' => '2025-11-17 18:00:00'),
            array('id' => 'enmarcha', 'name' => 'En marcha', 'start_date' => '2025-11-14 09:00:00', 'end_date' => '2025-11-16 18:00:00'),
            array('id' => 'oct', 'name' => 'Octubre', 'start_date' => '2025-10-04 10:00:00', 'end_date' => '2025-10-04 13:00:00'),
            array('id' => 'sep', 'name' => 'Septiembre', 'start_date' => '2025-09-13 10:00:00', 'end_date' => ''),
            array('id' => 'viejo', 'name' => 'Curso pasado', 'start_date' => '2025-07-01 10:00:00', 'end_date' => '2025-07-10 10:00:00'),
            array('id' => 'sinfecha', 'name' => 'Sin fecha', 'start_date' => '', 'end_date' => ''),
            array('id' => 'semanal', 'name' => 'MIC | Sesiones', 'start_date' => '2025-09-15 10:00:00', 'end_date' => '2026-06-15 10:00:00'),
            // Más de 50 días: es de todo el curso, no una salida (aunque no
            // esté en la lista de excluidos). 50 justos sí entra.
            array('id' => 'anual', 'name' => 'Catequesis anual', 'start_date' => '2025-10-01 10:00:00', 'end_date' => '2026-05-30 10:00:00'),
            array('id' => 'cincuenta', 'name' => 'Cincuenta días', 'start_date' => '2025-12-01 10:00:00', 'end_date' => '2026-01-20 10:00:00'),
        );
        $out = sticpa_pl_ev_clasificar($rows, array('semanal'), $now);

        $this->assertSame(array('ida', 'vuelta', 'enmarcha', 'cerca', 'cincuenta', 'lejos', 'oct', 'sep'), array_column($out, 'id'));
        $porId = array_column($out, null, 'id');
        $this->assertSame('start', $porId['ida']['dia']);
        $this->assertSame('end', $porId['vuelta']['dia']);
        $this->assertSame('during', $porId['enmarcha']['dia']);
        $this->assertSame('hoy', $porId['enmarcha']['cuando']);
        $this->assertSame('proximo', $porId['cerca']['cuando']);
        $this->assertSame('pasado', $porId['oct']['cuando']);
        // Sin fecha de fin, la de inicio.
        $this->assertSame($porId['cerca']['start'], $porId['cerca']['end']);
    }

    /** La etapa: manda el CURSO (primaria → MIC; ESO, Bachillerato y FP →
     *  COM); si no dice nada, la del grupo y, al final, la de la ficha, que
     *  se queda vieja (Castellón, 11/10/2026: 20 de 47 de primaria con COM). */
    public function test_ev_etapa_del_curso_luego_grupo_luego_ficha()
    {
        // El caso real: ficha COM, relación de 5.º de primaria → MIC.
        $this->assertSame('MIC', sticpa_pl_ev_etapa('5_primaria', '', 'COM'));
        $this->assertSame('MIC', sticpa_pl_ev_etapa('4_primaria', 'COM', 'COM'));
        $this->assertSame('COM', sticpa_pl_ev_etapa('3_eso'));
        $this->assertSame('COM', sticpa_pl_ev_etapa('1_bachillerato'));
        $this->assertSame('COM', sticpa_pl_ev_etapa('fp_gm'));
        // Sin curso que diga algo: el grupo antes que la ficha.
        $this->assertSame('LC', sticpa_pl_ev_etapa('universitario', 'LC', 'COM'));
        $this->assertSame('MIC', sticpa_pl_ev_etapa('', 'MIC', 'COM'));
        $this->assertSame('LC', sticpa_pl_ev_etapa('', '', 'lc'));
        $this->assertSame('', sticpa_pl_ev_etapa('universitario'));
        $this->assertSame('', sticpa_pl_ev_etapa(''));
        // `na` no es un curso.
        $this->assertSame('', sticpa_pl_ev_curso_key('na'));
        $this->assertSame('', sticpa_pl_ev_curso_key('inventado'));
    }

    /** El curso sale de la relación de PARTICIPANTE vigente más reciente que
     *  lo tenga: la tanda vieja sin cerrar (6 EP) pierde contra la de este
     *  curso (1 ESO); las de monitor no cuentan; las terminadas tampoco. Y el
     *  grupo, con la misma elección. */
    public function test_ev_curso_y_grupo_de_la_relacion_mas_reciente()
    {
        $rel = function ($cid, $role, $start, $curso, $gid = '', $vigente = true) {
            return array('role' => $role, 'vigente' => $vigente, 'start' => $start,
                'curso_escolar' => $curso, 'group_id' => $gid, 'person' => array('id' => $cid));
        };
        $rels = array(
            $rel('p1', 'participante', 100, '6_primaria', 'gv'),
            $rel('p1', 'participante', 200, '1_eso', 'gn'),
            $rel('p2', 'monitor', 300, '5_primaria', 'gv'),
            $rel('p3', 'participante', 300, '4_eso', 'gn', false),
            $rel('p4', 'participante', 300, '', 'gn'),
            $rel('p4', 'participante', 100, '2_eso', 'gv'),
        );
        $this->assertSame(array('p1' => '1_eso', 'p4' => '2_eso'), sticpa_pl_ev_cursos_de($rels));
        $groups = array('gv' => array('code' => 'M6', 'etapa' => 'MIC'), 'gn' => array('code' => 'C1', 'etapa' => 'COM'));
        $g = sticpa_pl_ev_grupos_de($rels, $groups);
        $this->assertSame(array('id' => 'gn', 'code' => 'C1', 'etapa' => 'COM'), $g['p1']);
        $this->assertSame('gn', $g['p4']['id']);
        $this->assertArrayNotHasKey('p2', $g);
        $this->assertArrayNotHasKey('p3', $g);
    }

    /** Quien viene de OTRA delegación a un evento local sale, pero aparte y
     *  al final («COM · Burriana»), con el curso de SUS relaciones (la más
     *  reciente), sin enlace a una ficha que no es de esta delegación; y se
     *  puede marcar como los demás. */
    public function test_ev_los_de_otra_delegacion_salen_aparte()
    {
        $this->scp->conEventos = true;
        $this->scp->conBurriana = true;
        $_REQUEST = array('evento' => 'ev-bus');
        $html = $this->render('single_stic_pasar_lista_evento');

        $this->assertStringContainsString('<span>COM · Burriana</span>', $html);
        $this->assertSame(6, substr_count($html, 'class="pl-row"'));
        // La inscripción que no dice de quién es se pregunta a sí misma: es de
        // una monitora, que va en «Monitores», al final, sin curso ni chip.
        $this->assertStringContainsString('<summary class="pl-fold-sum pl-evmon-sum"><span class="pl-evmon-tit">Monitores</span>', $html);
        $this->assertStringContainsString('class="pl-avatar pl-avatar--mon"', $html);
        // Y un chip «Monitores» al final de los de curso, para ubicarlos.
        $this->assertStringContainsString('data-pl-ev-curso="monitor" aria-pressed="false">Monitores<span class="pl-evchip-n">1</span>', $html);
        // Y la de otra delegación lleva su pastilla.
        $this->assertStringContainsString('<span class="pl-marca pl-marca--deleg">Burriana</span>', $html);
        $this->assertGreaterThan(strpos($html, 'data-contact="cb1"'), strpos($html, 'data-contact="cm1"'));
        $this->assertLessThan(strpos($html, '<span>No van</span>'), strpos($html, 'data-contact="cm1"'));
        $this->assertMatchesRegularExpression('/data-pl-ev-curso="monitor"[^>]*>(<button[^>]*)?[^<]*<?[^>]*data-contact="cm1"/', $html);
        // Detrás de los de casa y antes de «No van».
        $this->assertGreaterThan(strpos($html, 'data-contact="c1"'), strpos($html, 'COM · Burriana'));
        $this->assertLessThan(strpos($html, '<span>No van</span>'), strpos($html, 'data-contact="cb1"'));
        $this->assertGreaterThan(strpos($html, 'COM · Burriana'), strpos($html, 'data-contact="cb1"'));
        // Su curso, de su relación de este curso (no la vieja sin cerrar).
        $this->assertMatchesRegularExpression('/data-pl-ev-curso="1_eso"[^>]*>(<button[^>]*)?[^<]*<?[^>]*data-contact="cb1"/', $html);
        $this->assertStringNotContainsString('participante=cb1', $html);
        // El curso sale de las relaciones de cada persona, no del mapa de la
        // delegación: Lucía no tiene curso en el mapa y sí en la suya.
        $this->assertMatchesRegularExpression('/data-pl-ev-curso="4_primaria"[^>]*>(<button[^>]*)?[^<]*<?[^>]*data-contact="c5"/', $html);
    }

    public function test_ev_curso_de_las_relaciones_de_una_persona()
    {
        $fila = function ($a) {
            return (object) array('name_value_list' => (object) array_map(function ($v) {
                return (object) array('value' => $v);
            }, $a));
        };
        $hoy = mktime(12, 0, 0, 10, 16, 2026);
        $rows = array(
            $fila(array('relationship_type' => 'participante_mic_com', 'start_date' => '2025-09-01', 'end_date' => '', 'active' => '1', 'ajmcm_curso_escolar_c' => '6_primaria')),
            $fila(array('relationship_type' => 'participante_mic_com', 'start_date' => '2026-09-01', 'end_date' => '', 'active' => '1', 'ajmcm_curso_escolar_c' => '1_eso')),
            $fila(array('relationship_type' => 'monitor', 'start_date' => '2026-10-01', 'end_date' => '', 'active' => '1', 'ajmcm_curso_escolar_c' => '4_primaria')),
            $fila(array('relationship_type' => 'participante_mic_com', 'start_date' => '2026-10-01', 'end_date' => '2026-10-02', 'active' => '1', 'ajmcm_curso_escolar_c' => '3_eso')),
        );
        $this->assertSame('1_eso', sticpa_pl_ev_curso_de_rels($rows, $hoy));
        // Una de monitor vigente manda por encima de una de participante.
        $this->assertTrue(sticpa_pl_ev_es_monitor_de_rels($rows, $hoy));
        $this->assertTrue(sticpa_pl_ev_es_monitor_de_rels(array($rows[2]), $hoy));
        $this->assertFalse(sticpa_pl_ev_es_monitor_de_rels(array($rows[0], $rows[1]), $hoy));
        $this->assertFalse(sticpa_pl_ev_es_monitor_de_rels(array(), $hoy));
        // Y una de acompañamiento, igual.
        $this->assertTrue(sticpa_pl_ev_es_monitor_de_rels(array($rows[1], $fila(array('relationship_type' => 'acompanamiento_mic_com', 'end_date' => '', 'active' => '1'))), $hoy));
        $this->assertSame('', sticpa_pl_ev_curso_de_rels(array(), $hoy));
        $this->assertSame('Burriana', sticpa_pl_ev_deleg_nombre('MCM Burriana'));
        $this->assertSame('Otra delegación', sticpa_pl_ev_deleg_nombre(''));
    }

    /** El armado de la lista: las canceladas al final y fuera del mapa que se
     *  puede escribir; una persona con una cancelada vieja y una confirmada
     *  nueva sale UNA vez, activa; los cursos y etapas se cuentan con las
     *  activas; orden por CURSO y, dentro, por apellidos (sin acentos). El
     *  curso de la inscripción manda; si falta, el de la relación. */
    public function test_ev_lista_separa_canceladas_y_no_duplica()
    {
        $ins = array(
            array('reg_id' => 'r1', 'contact_id' => 'a', 'status' => 'confirmed', 'curso' => '1_eso'),
            array('reg_id' => 'r2v', 'contact_id' => 'b', 'status' => 'cancelled', 'curso' => '2_eso'),
            array('reg_id' => 'r2', 'contact_id' => 'b', 'status' => 'confirmed', 'curso' => '2_eso'),
            array('reg_id' => 'r3', 'contact_id' => 'c', 'status' => 'cancelled', 'curso' => '1_eso'),
            array('reg_id' => 'r4', 'contact_id' => 'd', 'status' => '', 'curso' => '5_primaria'),
            array('reg_id' => 'r5', 'contact_id' => '', 'status' => 'confirmed', 'curso' => '1_eso'),
        );
        $per = array(
            'a' => array('first' => 'Ana', 'last' => 'Zurita', 'full' => 'Ana Zurita', 'etapa' => 'COM'),
            'b' => array('first' => 'Bea', 'last' => 'Alba', 'full' => 'Bea Alba', 'etapa' => ''),
            'c' => array('first' => 'Ciro', 'last' => 'Mas', 'full' => 'Ciro Mas', 'etapa' => 'COM'),
            'd' => array('first' => 'Dani', 'last' => 'Pons', 'full' => 'Dani Pons', 'etapa' => ''),
        );
        $ins[] = array('reg_id' => 'r6', 'contact_id' => 'e', 'status' => 'confirmed', 'curso' => '');
        $ins[] = array('reg_id' => 'r7', 'contact_id' => 'f', 'status' => 'confirmed', 'curso' => '');
        $per['e'] = array('first' => 'Eva', 'last' => 'Álvarez', 'full' => 'Eva Álvarez', 'etapa' => 'COM');
        $per['f'] = array('first' => 'Fran', 'last' => 'Beltrán', 'full' => 'Fran Beltrán', 'etapa' => 'COM');
        $l = sticpa_pl_ev_lista($ins, $per, array('a' => array('id' => 'g1', 'code' => 'C1')),
            array('e' => '5_primaria', 'f' => '5_primaria', 'a' => '4_primaria'));

        // 5 EP (Álvarez, Beltrán, Pons) · 1 ESO (Zurita: manda su inscripción) · 2 ESO.
        $this->assertSame(array('e', 'f', 'd', 'a', 'b'), array_column($l['activos'], 'id'));
        $this->assertSame('MIC', $l['activos'][0]['etapa']);   // ficha COM, curso de primaria
        $this->assertSame('5 EP', $l['activos'][0]['curso_label']);
        unset($l['activos']);
        $ins = array_slice($ins, 0, 6);
        $l = sticpa_pl_ev_lista($ins, $per, array('a' => array('id' => 'g1', 'code' => 'C1')));
        $this->assertSame(array('c'), array_column($l['fuera'], 'id'));
        $this->assertSame('Cancelada', $l['fuera'][0]['status_label']);
        $this->assertSame(array('r1' => 'a', 'r2' => 'b', 'r4' => 'd'), $l['regMap']);
        $this->assertSame(array('5_primaria' => 1, '1_eso' => 1, '2_eso' => 1), $l['cursos']);
        $this->assertSame(array('MIC' => 1, 'COM' => 2), $l['etapas']);
        $porId = array_column($l['activos'], null, 'id');
        $this->assertSame('g1', $porId['a']['grupo_id']);
        $this->assertSame('1 ESO', $porId['a']['curso_label']);
    }

    /** El selector: la convivencia que empieza HOY arriba y destacada, luego
     *  los próximos y los pasados del curso. Fuera el del curso anterior, el
     *  de las sesiones semanales y el de reuniones. */
    public function test_ev_selector_pone_el_de_hoy_arriba()
    {
        $this->scp->conEventos = true;
        $html = $this->render('single_stic_pasar_lista_evento');

        $this->assertStringContainsString('pl-evhoy', $html);
        $this->assertStringContainsString('Hoy empieza', $html);
        $this->assertStringContainsString('evento=ev-bus', $html);
        $this->assertLessThan(strpos($html, 'Próximos'), strpos($html, 'evento=ev-bus'));
        $this->assertLessThan(strpos($html, 'Ya pasados este curso'), strpos($html, 'evento=ev-futuro'));
        $this->assertGreaterThan(strpos($html, 'Ya pasados este curso'), strpos($html, 'evento=ev-pasado'));
        $this->assertStringNotContainsString('ev-viejo', $html);
        $this->assertStringNotContainsString('evento=ev-todo', $html);
        $this->assertStringNotContainsString('evento=ev-reu', $html);
    }

    /** La lista: por etapa (MIC, COM), con los chips de curso y sus números,
     *  NADA marcado de salida (una inscripción confirmada no es «está en el
     *  autobús») y las canceladas al final, sin botón. */
    public function test_ev_lista_por_etapa_sin_marcar_y_canceladas_al_final()
    {
        $this->scp->conEventos = true;
        $_REQUEST = array('evento' => 'ev-bus');
        $html = $this->render('single_stic_pasar_lista_evento');

        $this->assertStringContainsString('data-pl-evento', $html);
        // La sesión de hoy (la ida), no la vuelta.
        $this->assertStringContainsString('data-session="sb1"', $html);
        // Por etapa: MIC (Lucía, Marta por su curso) antes que COM.
        $this->assertLessThan(strpos($html, '>COM<'), strpos($html, '>MIC<'));
        $this->assertLessThan(strpos($html, '>COM<'), strpos($html, 'data-contact="c3"'));
        $this->assertGreaterThan(strpos($html, '>COM<'), strpos($html, 'data-contact="c1"'));
        // Cuatro que van: nadie marcado.
        $this->assertSame(4, substr_count($html, 'class="pl-row"'));
        $this->assertSame(4, substr_count($html, 'data-state=""'));
        // Cada fila lleva su curso para el filtro, en su elemento de fuera
        // (el envoltorio con la flecha de la ficha): es lo que se esconde.
        $this->assertMatchesRegularExpression('/<div data-pl-ev-curso="2_eso" data-pl-ev-hay="[^"]*Jaume[^"]*" class="pl-rowwrap"><button type="button" class="pl-row" data-state="" data-contact="c2"/', $html);
        $this->assertMatchesRegularExpression('/data-pl-ev-curso="-"[^>]*>(<button[^>]*)?[^<]*<?[^>]*data-contact="c5"/', $html);
        // Jaume una sola vez, aunque tenga una cancelada vieja.
        $this->assertSame(1, substr_count($html, 'data-contact="c2"'));
        // Chips: todos (4) y cada curso con su número; «Sin curso» para el `na`.
        $this->assertStringContainsString('data-pl-ev-curso="" aria-pressed="true">Todos<span class="pl-evchip-n">4</span>', $html);
        $this->assertStringContainsString('1 ESO<span class="pl-evchip-n">1</span>', $html);
        // Por etapa y, dentro, por curso con su subtítulo y su número; debajo
        // del nombre, el curso corto y el grupo.
        $this->assertStringContainsString('<span>5 EP</span><span class="pl-evcurso-n" aria-hidden="true">·</span><span class="pl-evcurso-n" data-pl-ev-n>1</span>', $html);
        $this->assertStringContainsString('<span class="pl-rowsub">2 ESO · C1</span>', $html);
        $this->assertLessThan(strpos($html, '<span>2 ESO</span>'), strpos($html, '<span>1 ESO</span>'));
        $this->assertStringContainsString('Sin curso<span class="pl-evchip-n">1</span>', $html);
        // «Se Fue» canceló: al final, sin botón y con su chip.
        $this->assertStringNotContainsString('data-contact="c9"', $html);
        $this->assertStringContainsString('No van', $html);
        $this->assertStringContainsString('Se Fue', $html);
        $this->assertGreaterThan(strpos($html, 'data-contact="c1"'), strpos($html, 'Se Fue'));
        $this->assertStringContainsString('Cancelada', $html);
        // El formulario lleva su URL (la cola del móvil la usa) y el nonce del evento.
        $this->assertMatchesRegularExpression('/<form method="post" action="\?internalpage=single_stic_pasar_lista_evento&(amp;|#038;)evento=ev-bus&(amp;|#038;)sesion=sb1"/', $html);
        $this->assertStringContainsString(wp_create_nonce('pl_save_ev_ev-bus'), $html);
        $this->assertStringContainsString('Están todos', $html);
    }

    /** Guardar: se escribe SOLO lo marcado de gente con plaza. Lo de una
     *  cancelada o de alguien que no está inscrito no llega al CRM. Las
     *  asistencias nacen en la sesión de hoy y atadas a SU inscripción, y la
     *  pantalla confirma el guardado releyendo. */
    public function test_ev_guardar_escribe_solo_lo_marcado_de_gente_con_plaza()
    {
        $this->scp->conEventos = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array(
            'pl_action' => 'save',
            'pl_nonce' => wp_create_nonce('pl_save_ev_ev-bus'),
            'pl_marks' => json_encode(array(
                'c1' => 'yes', 'c2' => 'no_unjustified', 'c3' => '',
                'c9' => 'yes',            // canceló
                'intruso' => 'yes',       // no está inscrito
                'c5' => 'inventado',      // estado que no existe
            )),
        );
        $_REQUEST = array_merge(array('evento' => 'ev-bus', 'sesion' => 'sb1'), $_POST);
        $html = $this->render('single_stic_pasar_lista_evento');

        $atts = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        }));
        $porReg = array();
        foreach ($atts as $w) {
            $porReg[$w['data']['stic_attendances_stic_registrationsstic_registrations_ida']] = $w['data'];
        }
        $this->assertSame(array('rb1', 'rb2'), array_keys($porReg));
        $this->assertSame('yes', $porReg['rb1']['status']);
        $this->assertSame('no_unjustified', $porReg['rb2']['status']);
        $this->assertSame('sb1', $porReg['rb1']['stic_attendances_stic_sessionsstic_sessions_ida']);
        $this->assertSame('2025-11-15 09:00:00', $porReg['rb1']['start_date']);
        // Ni listas de grupo ni sesiones nuevas: la convivencia ya tiene días.
        $this->assertCount(0, array_filter($this->scp->writes, function ($w) {
            return in_array($w['module'], array('LIS_listas', 'stic_Sessions'), true);
        }));
        // Confirmado contra el CRM: la marca que le dice al móvil que puede
        // tirar el borrador, y el resumen con las palabras del autobús.
        $this->assertStringContainsString('data-pl-saved-ok', $html);
        $this->assertStringContainsString('Lista guardada · 1 está, 1 falta', $html);
    }

    /** Un nonce caducado no escribe nada y deja la señal con la que la cola
     *  del móvil reintenta con el nonce nuevo (plan 042, PL-9). */
    public function test_ev_nonce_caducado_no_escribe()
    {
        $this->scp->conEventos = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array('pl_action' => 'save', 'pl_nonce' => 'viejo', 'pl_marks' => json_encode(array('c1' => 'yes')));
        $_REQUEST = array_merge(array('evento' => 'ev-bus'), $_POST);
        $html = $this->render('single_stic_pasar_lista_evento');

        $this->assertStringContainsString('data-pl-nonce-expired', $html);
        $this->assertStringNotContainsString('data-pl-saved-ok', $html);
        $this->assertCount(0, $this->scp->writes);
    }

    /** Un evento SIN días en el CRM: se dice, y al guardar se crea la sesión
     *  del día que viaja en la URL (el de cuando se marcó, aunque el envío
     *  llegue más tarde desde la cola), atada al evento y de la delegación, y
     *  la asistencia nace en ella. */
    public function test_ev_sin_sesiones_crea_la_del_dia_al_guardar()
    {
        $this->scp->conEventos = true;
        $_REQUEST = array('evento' => 'ev-futuro');
        $html = $this->render('single_stic_pasar_lista_evento');
        $this->assertStringContainsString('no tiene días en el CRM', $html);
        $this->assertStringContainsString('data-session="nueva-2025-11-15"', $html);
        $this->assertMatchesRegularExpression('/action="[^"]*evento=ev-futuro&(amp;|#038;)dia=2025-11-15"/', $html);
        $this->assertCount(0, $this->scp->writes);

        $this->setUp();
        $this->scp->conEventos = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array('pl_action' => 'save', 'pl_nonce' => wp_create_nonce('pl_save_ev_ev-futuro'), 'pl_marks' => json_encode(array('c1' => 'yes')));
        $_REQUEST = array_merge(array('evento' => 'ev-futuro', 'dia' => '2025-11-14'), $_POST);
        $html = $this->render('single_stic_pasar_lista_evento');

        $ses = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Sessions';
        }));
        $this->assertCount(1, $ses);
        $this->assertSame('2025-11-14 09:00:00', $ses[0]['data']['start_date']);
        $this->assertSame('deleg-castellon', $ses[0]['data']['assigned_user_id']);
        $this->assertSame('ev-futuro', $ses[0]['data']['stic_sessions_stic_eventsstic_events_ida']);
        $att = array_values(array_filter($this->scp->writes, function ($w) {
            return $w['module'] === 'stic_Attendances';
        }));
        $this->assertCount(1, $att);
        $this->assertSame('rf1', $att[0]['data']['stic_attendances_stic_registrationsstic_registrations_ida']);
        $this->assertStringStartsWith('new-', $att[0]['data']['stic_attendances_stic_sessionsstic_sessions_ida']);
    }

    /** Un id que no es de los eventos de tu delegación de este curso (otro
     *  curso, otra delegación, inventado) no enseña la lista. */
    public function test_ev_evento_ajeno_no_se_enseña()
    {
        $this->scp->conEventos = true;
        foreach (array('ev-viejo', 'ev-todo', 'no-existe') as $id) {
            $this->setUp();
            $this->scp->conEventos = true;
            $_REQUEST = array('evento' => $id);
            $html = $this->render('single_stic_pasar_lista_evento');
            $this->assertStringContainsString('no está entre los de tu delegación', $html, $id);
            $this->assertStringNotContainsString('data-pl-marcar', $html, $id);
        }
    }

    /** La portada de Pasar Lista: la convivencia que empieza hoy, arriba y a
     *  un toque, y la puerta a los demás eventos. SIN llamadas nuevas al CRM:
     *  los eventos ya los ha leído la primera tanda. */
    public function test_home_ofrece_el_evento_de_hoy_sin_llamadas_nuevas()
    {
        $this->render('single_stic_pasar_lista');
        $antes = count($this->scp->calls);

        $this->setUp();
        $this->scp->conEventos = true;
        $html = $this->render('single_stic_pasar_lista');

        $this->assertSame($antes, count($this->scp->calls));
        $this->assertStringContainsString('pl-evhoy', $html);
        $this->assertStringContainsString('Convivencia MIC y COM', $html);
        // Arriba: antes que la tarjeta del sábado.
        $this->assertLessThan(strpos($html, 'pl-hero'), strpos($html, 'pl-evhoy'));
        $this->assertStringContainsString('Pasar lista en un evento', $html);
        $this->assertStringContainsString('3 este curso', $html);
    }

    // ---- Grupos de actividad (patrullas, habitaciones…) ---------------------

    /** El grupo corto bajo el nombre: el nombre si ya dice el tipo; si no,
     *  con el tipo delante; y los tipos nuevos (clan, casa, agrupación). */
    public function test_gac_etiqueta_corta()
    {
        $this->assertSame('Patrulla 3', sticpa_gac_etiqueta_corta('patrulla', 'Patrulla 3'));
        $this->assertSame('Patrulla Halcones', sticpa_gac_etiqueta_corta('patrulla', 'Halcones'));
        $this->assertSame('Hab. 12', sticpa_gac_etiqueta_corta('habitacion', '12'));
        $this->assertSame('Habitación chicas', sticpa_gac_etiqueta_corta('habitacion', 'Habitación chicas'));
        $this->assertSame('Clan Norte', sticpa_gac_etiqueta_corta('clan', 'Norte'));
        $this->assertSame('Los de arriba', sticpa_gac_etiqueta_corta('agrupacion', 'Los de arriba'));
        $this->assertSame('Patrulla Los grandes explorado…', sticpa_gac_etiqueta_corta('patrulla', 'Los grandes exploradores del monte'));
        $tipos = sticpa_gac_tipos();
        $this->assertArrayHasKey('clan', $tipos);
        $this->assertArrayHasKey('casa', $tipos);
        $this->assertArrayHasKey('agrupacion', $tipos);
    }

    /** Sin grupos de actividad la lista del autobús sale como siempre: sin
     *  pestañas. Los miembros se piden (16/10/2026: la lista dice el grupo de
     *  cada uno), pero en la primera tanda, en paralelo: ni una espera más. */
    public function test_gac_sin_grupos_no_hay_pestanas()
    {
        $this->scp->conEventos = true;
        $_REQUEST = array('evento' => 'ev-bus');
        $html = $this->render('single_stic_pasar_lista_evento');

        $this->assertStringContainsString('data-pl-marcar', $html);
        $this->assertStringNotContainsString('pl-gac-tabs', $html);
        $this->assertContains('getRecordsModule:GAC_miembros', $this->scp->enTandas);
    }

    /** Con grupos: «Lista» y una pestaña por agrupación, en el orden de los
     *  tipos y con cuántos grupos tiene. Sin la anulada ni la de otra
     *  delegación. La lista sigue siendo la de marcar, y dice debajo del
     *  nombre el grupo del evento de cada uno (pedido el 16/10/2026). */
    public function test_gac_pestanas_en_la_lista()
    {
        $this->scp->conEventos = true;
        $this->scp->conGac = true;
        $_REQUEST = array('evento' => 'ev-bus');
        $html = $this->render('single_stic_pasar_lista_evento');

        $this->assertStringContainsString('pl-gac-tabs', $html);
        $this->assertMatchesRegularExpression('/aria-current="page" href="\?internalpage=single_stic_pasar_lista_evento&(amp;|#038;)evento=ev-bus">Lista<\/a>/', $html);
        $this->assertStringContainsString('Patrullas<span class="pl-gac-tab-n">2</span>', $html);
        $this->assertStringContainsString('Habitaciones<span class="pl-gac-tab-n">1</span>', $html);
        $this->assertLessThan(strpos($html, 'Habitaciones<'), strpos($html, 'Patrullas<'));
        $this->assertStringContainsString('data-pl-marcar', $html);
        $this->assertSame(1, count(array_keys($this->scp->calls, 'getRecordsModule:GAC_grupos', true)));
        $this->assertSame(1, count(array_keys($this->scp->calls, 'getRecordsModule:GAC_miembros', true)));
        // En la primera tanda, con las inscripciones: ni una espera más.
        $this->assertContains('getRecordsModule:GAC_grupos', $this->scp->enTandas);
        $this->assertContains('getRecordsModule:GAC_miembros', $this->scp->enTandas);
        // Debajo del nombre, tras el curso y el grupo de los sábados, su
        // patrulla y su habitación DE ESTE EVENTO, en el orden de los tipos.
        $this->assertStringContainsString('<span class="pl-rowsub">1 ESO · C1 · Patrulla 1 · Habitación chicas</span>', $html);
        $this->assertStringContainsString('<span class="pl-rowsub">5 EP · C1 · Patrulla 10 · Habitación chicas</span>', $html);
    }

    /** La pestaña de patrullas: para mirar. Cada patrulla con su gente
     *  (monitores primero, también el que no se inscribió), en orden natural;
     *  quien canceló, con su estado; y quien va y no tiene patrulla, al final.
     *  Nada se marca aquí y no se piden las sesiones. */
    public function test_gac_vista_de_patrullas()
    {
        $this->scp->conEventos = true;
        $this->scp->conGac = true;
        $_REQUEST = array('evento' => 'ev-bus', 'grupos' => 'patrulla|');
        $html = $this->render('single_stic_pasar_lista_evento');

        $this->assertStringNotContainsString('data-pl-marcar', $html);
        $this->assertStringContainsString('class="pl-tab is-active" aria-current="page"', $html);
        $this->assertStringContainsString('Patrullas<span class="pl-gac-tab-n">2</span></a>', $html);
        // «Patrulla 1» antes que «Patrulla 10».
        $p1 = strpos($html, '<span class="pl-gac-sec-name">Patrulla 1</span>');
        $p10 = strpos($html, '<span class="pl-gac-sec-name">Patrulla 10</span>');
        $this->assertNotFalse($p1);
        $this->assertLessThan($p10, $p1);
        // En la 1: el monitor (no inscrito) primero, Solete y Jaume (este, solo
        // por el enlace).
        $bloque1 = substr($html, $p1, $p10 - $p1);
        $this->assertStringContainsString('David Soler', $bloque1);
        $this->assertStringContainsString('Monitor/a', $bloque1);
        // Y se distingue de un vistazo: avatar azul y fila tintada.
        $this->assertStringContainsString('pl-avatar pl-avatar--mon', $bloque1);
        $this->assertStringContainsString('pl-gac-monitor', $bloque1);
        $this->assertLessThan(strpos($bloque1, 'Solete'), strpos($bloque1, 'David Soler'));
        $this->assertStringContainsString('Jaume', $bloque1);
        $this->assertStringContainsString('<span class="pl-gac-sec-n">3</span>', $bloque1);
        // Con grupo de los sábados: enlace a su ficha.
        $this->assertMatchesRegularExpression('/single_stic_pasar_lista_ficha&(amp;|#038;)participante=c1&(amp;|#038;)grupo=g1/', $bloque1);
        // En la 10: Marta, y Se Fue con su cancelación.
        $resto = substr($html, $p10);
        $this->assertStringContainsString('Marta', $resto);
        $this->assertStringContainsString('Cancelada', $resto);
        // Lucía va y no tiene patrulla.
        $this->assertStringContainsString('<span class="pl-gac-sec-name">Sin patrulla</span>', $html);
        $this->assertGreaterThan($p10, strpos($html, 'Sin patrulla'));
        $this->assertGreaterThan(strpos($html, 'Sin patrulla'), strpos($html, 'Lucía'));
        // Ni la anulada ni la de otra delegación.
        $this->assertStringNotContainsString('Patrulla anulada', $html);
        $this->assertStringNotContainsString('Burriana', $html);
        // A un toque de pasar lista por patrullas, o de una sola.
        $this->assertStringContainsString('Pasar lista por patrullas', $html);
        $this->assertMatchesRegularExpression('/por=patrulla%7C&(amp;|#038;)grupo=gp1/', $html);
        $this->assertNotContains('stic_Events:stic_sessions_stic_events', $this->scp->calls);
        $this->assertContains('getRecordsModule:GAC_grupos', $this->scp->enTandas);
        $this->assertContains('getRecordsModule:GAC_miembros', $this->scp->enTandas);
    }

    /** Una habitación con más gente que plazas se avisa en su cabecera. */
    public function test_gac_habitacion_con_plazas_pasadas()
    {
        $this->scp->conEventos = true;
        $this->scp->conGac = true;
        $_REQUEST = array('evento' => 'ev-bus', 'grupos' => 'habitacion|');
        $html = $this->render('single_stic_pasar_lista_evento');

        $this->assertStringContainsString('Habitación chicas', $html);
        $this->assertStringContainsString('<span class="pl-gac-sec-n is-over">3/2 plazas</span>', $html);
        // Jaume no tiene habitación.
        $this->assertStringContainsString('Sin habitación', $html);
    }

    /** Pasar lista POR PATRULLAS, empezando por la 1: la lista de marcar de
     *  siempre, partida por patrullas, con el chip de la 1 apretado. El
     *  monitor sin inscripción sale en la cabecera y no se marca; quien
     *  canceló, tampoco. Al guardar se vuelve a la misma vista. */
    public function test_gac_lista_por_patrullas()
    {
        $this->scp->conEventos = true;
        $this->scp->conGac = true;
        $_REQUEST = array('evento' => 'ev-bus', 'por' => 'patrulla|', 'grupo' => 'gp1');
        $html = $this->render('single_stic_pasar_lista_evento');

        $this->assertStringContainsString('data-pl-marcar', $html);
        $this->assertStringContainsString('Lista por patrullas.', $html);
        $this->assertStringContainsString('data-pl-ev-curso="gp1" aria-pressed="true">Patrulla 1<span class="pl-evchip-n">2</span>', $html);
        $this->assertStringContainsString('data-pl-ev-curso="" aria-pressed="false">Todos', $html);
        $this->assertStringContainsString('Sin inscripción, no se marca: David Soler', $html);
        // Quien canceló no es «sin inscripción»: sale en «No van».
        $this->assertStringNotContainsString('no se marca: Se Fue', $html);
        $this->assertStringNotContainsString('data-contact="m1"', $html);
        $this->assertMatchesRegularExpression('/data-pl-ev-curso="gp1"[^>]*>(<button[^>]*)?[^<]*<?[^>]*data-contact="c1"/', $html);
        $this->assertMatchesRegularExpression('/data-pl-ev-curso="sin"[^>]*>(<button[^>]*)?[^<]*<?[^>]*data-contact="c5"/', $html);
        // Cuatro que van, cada uno una vez.
        $this->assertSame(4, substr_count($html, 'class="pl-row"'));
        $this->assertMatchesRegularExpression('/<form method="post" action="[^"]*sesion=sb1&(amp;|#038;)por=patrulla%7C"/', $html);
    }

    /** Una pestaña que no existe (o un enlace viejo) cae en la lista. */
    public function test_gac_pestana_inventada_cae_en_la_lista()
    {
        $this->scp->conEventos = true;
        $this->scp->conGac = true;
        $_REQUEST = array('evento' => 'ev-bus', 'grupos' => 'autobus|');
        $html = $this->render('single_stic_pasar_lista_evento');
        $this->assertStringContainsString('data-pl-marcar', $html);
    }

    /** Mientras el módulo no exista en el CRM, se pregunta UNA vez y el «no
     *  existe» se recuerda: la pantalla del evento no paga una llamada fallida
     *  cada vez. */
    public function test_gac_modulo_ausente_se_recuerda()
    {
        $this->scp->gacAusente = true;
        $this->assertSame(array(), sticpa_gac_grupos($this->scp, 'ev-bus'));
        $antes = count($this->scp->calls);
        $this->assertSame(array(), sticpa_gac_grupos($this->scp, 'ev-bus'));
        $this->assertSame(array(), sticpa_gac_miembros($this->scp, 'ev-bus'));
        $this->assertSame($antes, count($this->scp->calls));
    }

    /** La portada de Pasar lista no pregunta por grupos de actividad. */
    public function test_gac_la_portada_no_los_pide()
    {
        $this->scp->conEventos = true;
        $this->scp->conGac = true;
        $this->render('single_stic_pasar_lista');
        $this->assertNotContains('getRecordsModule:GAC_grupos', $this->scp->calls);
        $this->assertNotContains('getRecordsModule:GAC_miembros', $this->scp->calls);
    }
}
