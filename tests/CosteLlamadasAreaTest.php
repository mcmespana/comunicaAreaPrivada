<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/PasarListaRenderTest.php';

/**
 * CUÁNTAS LLAMADAS AL CRM CUESTAN LAS PANTALLAS DE TODO EL MUNDO.
 * ----------------------------------------------------------------------------
 * `CosteLlamadasTest` mide once pantallas y las once son de Pasar Lista y Mis
 * Grupos: justo la parte que ya se optimizó. La home, Eventos, Inscripciones,
 * Pagos, Compromisos y Documentos —por donde entra una familia, que es el
 * usuario que viene— no las medía nadie. Si el rendimiento es el problema, la
 * medida no puede cubrir solo la mitad que ya está bien.
 *
 * Igual que su hermano: la primera prueba IMPRIME el detalle (no falla nunca) y
 * la segunda pone TOPES que sí fallan. El número que importa no es el total de
 * llamadas sino las TANDAS: diez llamadas en tres tandas paralelas son tres
 * viajes de ida y vuelta, no diez.
 *
 * CÓMO LEER UN NÚMERO DE AQUÍ. Es el coste con la caché FRÍA (cada prueba
 * arranca sin transients), que es el caso que se nota: el primer tap del día,
 * el que se hace con datos móviles en la puerta de un colegio.
 */
class CosteLlamadasAreaTest extends TestCase
{
    private $scp;

    public static function setUpBeforeClass(): void
    {
        // La home pinta sus tarjetas desde el menú y el menú decide qué enseña
        // según quién eres, así que las dos piezas hacen falta de verdad: sin
        // ellas se mediría una home que no es la que ve nadie.
        require_once __DIR__ . '/../menu.php';
        require_once __DIR__ . '/../inc/stic-formatter.php';
        // Los módulos que pintan estas pantallas. Se cargan aquí y no en
        // bootstrap.php porque solo los necesita este test.
        require_once __DIR__ . '/../inc/stic-formController.php';
        require_once __DIR__ . '/../inc/stic-listController.php';
        require_once __DIR__ . '/../inc/stic-record-view.php';
        require_once __DIR__ . '/../inc/stic-events.php';
        require_once __DIR__ . '/../inc/stic-event-audience.php';
        require_once __DIR__ . '/../inc/stic-registrations.php';
        require_once __DIR__ . '/../inc/stic-payments.php';
        require_once __DIR__ . '/../inc/stic-documents.php';
        require_once __DIR__ . '/../inc/stic-equipo.php';
    }

    protected function setUp(): void
    {
        $GLOBALS['__stic_pl_now'] = mktime(17, 0, 0, 11, 15, 2025);
        $GLOBALS['__stic_transients'] = array();
        $GLOBALS['__stic_options'] = array();
        $GLOBALS['__stic_filters'] = array();
        $_SESSION = array(
            'scp_user_id' => 'm1',
            'scp_module' => 'Contacts',
            'scp_user_assigned_user_id' => 'deleg-castellon',
            'scp_user_contact_name' => 'David Soler',
            'scp_user_adult' => true,
            // Rol ya resuelto: si no, la primera pantalla se gasta una llamada
            // en preguntarlo y el número diría más de la sesión que de la
            // pantalla.
            'scp_role' => 'monitor',
            'scp_role_resolved' => true,
            'scp_relationship_raw' => '^grupo^,^monitor^',
        );
        $_REQUEST = array();
        $_POST = array();
        $_GET = array();
        $this->scp = new FakeSCP();
        // El memo POR PETICIÓN de tus inscripciones: cada medida es una
        // petición nueva. Sin vaciarlo, la segunda pantalla que las pide las
        // encontraba ya sabidas y salía más barata de lo que es.
        sticpa_registration_memo_reset();
        SugarRestApiCall::forgetMemo();

        // EL DOBLE TAMBIÉN ES EL OBJETO GLOBAL, y no es un detalle del arnés:
        // no todo el código usa el `$objSCP` que recibe la pantalla. La home,
        // sin ir más lejos, comprueba el certificado de delitos sexuales
        // llamando a `SugarRestApiCall::getObjSCP()` por su cuenta. Si aquí no
        // se enchufara el doble, esa llamada no se contaría —y es justo la
        // clase de llamada que se escapa de las cuentas—.
        SugarRestApiCall::$objSCP = $this->scp;
    }

    protected function tearDown(): void
    {
        SugarRestApiCall::$objSCP = null;
    }

    private function render($page)
    {
        $html = '';
        $objSCP = $this->scp;
        $pageSettings = array();
        if (!defined('ABSPATH')) { define('ABSPATH', '/'); }
        require __DIR__ . '/../pages/' . $page . '.php';
        return $html;
    }

    /** Las pantallas que ve cualquiera, con los parámetros DE VERDAD. */
    private function pantallas()
    {
        return array(
            'single_stic_home' => array(),
            'list_stic_events' => array(),
            'list_stic_registrations' => array(),
            'list_stic_payments' => array(),
            'list_stic_payment_commitments' => array(),
            'list_stic_documents' => array(),
        );
    }

    /** Cuenta las llamadas de una pantalla y devuelve [n, tandas]. */
    private function medir($page, $req)
    {
        $this->setUp();
        $_REQUEST = $req;
        $this->render($page);
        return array(count($this->scp->calls), $this->scp->batches);
    }

    public function testCosteDeCadaPantalla()
    {
        $lineas = array();
        foreach ($this->pantallas() as $page => $req) {
            list($n, $tandas) = $this->medir($page, $req);
            $lineas[] = sprintf(
                '%-34s %3d llamadas en %d tandas (%s) + %d sueltas',
                $page,
                $n,
                count($tandas),
                implode('+', $tandas) ?: '-',
                $n - array_sum($tandas)
            );
            $cuenta = array_count_values($this->scp->calls);
            arsort($cuenta);
            foreach ($cuenta as $q => $veces) {
                $lineas[] = sprintf('      %2dx %s', $veces, $q);
            }
        }
        fwrite(STDERR, "\n" . implode("\n", $lineas) . "\n");
        $this->assertTrue(true);
    }

    /**
     * LOS TOPES. Aquí sí se falla.
     *
     * Son los números de HOY, no un objetivo: este archivo nace para que no
     * suban sin que nadie se entere, no para exigir una mejora que todavía no
     * se ha hecho. Si bajas uno, baja también su tope en la misma PR.
     *
     * Si un día uno sube por una razón buena, se sube el número Y se escribe
     * al lado por qué. Lo que no vale es subirlo en silencio.
     */
    public function testNingunaPantallaSeVaDeTope()
    {
        $topes = array(
            // 4, y eran 3 hasta el 20/09/2026. La cuarta es
            // `getFieldDefinition:stic_Events`, y entra porque el widget
            // «Próximas actividades» ahora FILTRA LA AUDIENCIA: sin saber qué
            // campos de audiencia existen no se les puede preguntar, y hasta
            // ese día la home enseñaba las actividades de otras delegaciones
            // (ver inc/stic-calendar.php). Se paga de buena gana, y en el sitio
            // real casi nunca se paga: es la MISMA definición cacheada 6h que
            // usa el listado de Eventos —una sola clave, `sticpa_event_field_definition()`—,
            // así que quien haya pasado por Eventos ya la tiene caliente.
            // Las otras tres: la ficha del contacto (el aviso del certificado
            // de delitos sexuales), las inscripciones y los eventos de la
            // agenda. La home es la pantalla a la que se vuelve TODO EL RATO
            // —es el destino de cada «volver»—, así que es donde más duele
            // cada llamada.
            // 5, y eran 4 hasta el 20/11/2026. La quinta es `getRecordsModule:ajmcm_GRUPOS`:
            // el menú ya no da por monitor a quien lleva SOLO grupos que no pasan lista
            // (Comser, Apoyo…), y para saberlo hay que ver la casilla de los grupos
            // (`sticpa_equipo_monitor_fuera()`). Solo la paga quien lleva la marca de
            // monitor, una vez cada 10 minutos por sesión, y es la estructura de grupos
            // que el calentado nocturno ya deja hecha (y que Pasar Lista necesita igual):
            // en régimen normal, cero llamadas de más.
            // 6, y eran 5 hasta el 25/12/2026: sus relaciones, para saber si solo es monitor en
            // otra delegación. En la misma tanda que los grupos y cacheadas: ni una espera más.
            'single_stic_home' => 6,
            // 3, y eran 4 hasta el 18/09/2026: pedía la definición de campos
            // dos veces con dos listas distintas. Ver sticpa_event_field_definition().
            'list_stic_events' => 3,
            // 4, y eran 2 hasta el 30/09/2026. Las dos de más son del paraguas
            // «Otros eventos» y SOLO se pagan con la caché fría: la definición de
            // eventos (`getFieldDefinition:stic_Events`, la MISMA cacheada 6 h que
            // usan Eventos y la home, así que casi siempre ya está caliente) y la
            // consulta de una columna con los eventos ocultos (cacheada 5 min
            // para TODO el mundo, no por persona). En régimen normal, cero
            // llamadas de más. Si el campo no existe en el CRM, ni se consulta.
            'list_stic_registrations' => 4,
            // 3, y eran 2 hasta el 01/10/2026 (plan 041): la de más son los
            // compromisos de quien paga, para no enseñar como deuda un intento
            // de tarjeta ni lo pendiente de algo ya sustituido, y para reclamar
            // el pago con tarjeta al volver del TPV.
            'list_stic_payments' => 3,
            // Desde el 01/10/2026 enseña Pagos (plan 041): su mismo tope.
            'list_stic_payment_commitments' => 3,
            'list_stic_documents' => 2,
        );

        foreach ($this->pantallas() as $page => $req) {
            list($n, ) = $this->medir($page, $req);
            $this->assertLessThanOrEqual(
                $topes[$page],
                $n,
                "{$page} hace {$n} llamadas al CRM y el tope es {$topes[$page]}. "
                    . 'Si la subida es inevitable, sube el tope en esta misma PR y di por qué.'
            );
        }
    }

    /**
     * ESPERAS, no llamadas: lo que de verdad se nota. Una llamada suelta es una
     * espera; una tanda de hasta 4 es UNA espera (las lanza a la vez), y una de
     * 5 a 8 son DOS, porque `callMany()` no tiene más de 4 en vuelo
     * (`sticpa_crm_multi_concurrency`). Contarla como una era mentir a favor.
     */
    private function esperas($n, array $tandas)
    {
        $esperas = $n - array_sum($tandas);
        foreach ($tandas as $t) {
            $esperas += (int) ceil($t / 4);
        }
        return $esperas;
    }

    /**
     * LAS ESPERAS DE CADA PANTALLA, con su tope. Aquí se falla.
     *
     * Hasta el 09/10/2026 ninguna de estas pantallas agrupaba sus consultas: el
     * test que lo apuntaba («hoy ninguna agrupa») pedía que se actualizara el
     * día que alguien lo hiciera. Ese día es el plan 042 (VEL-4 y VEL-5), y lo
     * que se fija ahora es la ganancia: si alguien vuelve a poner en fila lo
     * que va en tanda, esto sube y falla.
     */
    public function testEsperasDeCadaPantalla()
    {
        $topes = array(
            // 3, y eran 4: tus inscripciones y los eventos de la agenda van en
            // la misma tanda (VEL-3). Las otras dos: la ficha del contacto y
            // la definición de eventos (6 h, de todo el sitio: casi siempre
            // caliente). Con inscripciones se suman sus tandas (CalendarParallelTest).
            // 4, y eran 3 hasta el 20/11/2026: la espera de más es la estructura de grupos
            // del monitor (ver el tope de llamadas de arriba). Solo en frío.
            'single_stic_home' => 4,
            // 2, y eran 3: los eventos de la ventana y tus inscripciones van
            // en la misma tanda (VEL-5). Con este doble no tienes inscripciones;
            // con ellas se suma la tanda del evento de cada una (ViajesFamiliasTest).
            'list_stic_events' => 2,
            'list_stic_registrations' => 4,
            // 2, y eran 3: tus compromisos y tus pagos van en la misma tanda
            // (VEL-4). La otra es la definición de campos de Pagos (6 h).
            'list_stic_payments' => 2,
            'list_stic_payment_commitments' => 2,
            'list_stic_documents' => 2,
        );
        foreach ($this->pantallas() as $page => $req) {
            list($n, $tandas) = $this->medir($page, $req);
            $esperas = $this->esperas($n, $tandas);
            $this->assertLessThanOrEqual(
                $topes[$page],
                $esperas,
                "{$page} hace {$esperas} esperas al CRM ({$n} llamadas, tandas: " . (implode('+', $tandas) ?: '-')
                    . ") y el tope es {$topes[$page]}. ¿Ha vuelto a ir en fila algo que iba en tanda?"
            );
        }
    }

    /**
     * QUÉ PANTALLAS AGRUPAN. Antes era «ninguna» (y el test pedía que se
     * actualizara cuando alguien agrupara). Si una deja de agrupar, falla; si
     * agrupa una nueva, también: apúntala aquí y baja su tope de esperas.
     */
    public function testLasPantallasQueAgrupanSusLlamadas()
    {
        $conTandas = array();
        foreach ($this->pantallas() as $page => $req) {
            list($n, $tandas) = $this->medir($page, $req);
            if (!empty($tandas)) {
                $conTandas[$page] = count($tandas);
            }
        }
        ksort($conTandas);
        $this->assertSame(
            array(
                'list_stic_events' => 1,                // VEL-5: eventos + tus inscripciones
                'list_stic_payment_commitments' => 1,   // VEL-4: es Pagos (plan 041)
                'list_stic_payments' => 1,              // VEL-4: compromisos + pagos
                'single_stic_home' => 2,                // VEL-3: tus inscripciones + los eventos de la agenda; y tus relaciones + los grupos (monitor)
            ),
            $conTandas
        );
    }

    /**
     * Y NINGUNA PUEDE HACER UNA LLAMADA POR FILA.
     *
     * El 1+N es el fallo que más veces ha aparecido en este proyecto y el que
     * peor se ve leyendo el código: una llamada dentro de un `foreach` no
     * parece nada hasta que hay treinta filas. Aquí se caza solo: si una misma
     * consulta se repite, es que se está haciendo por elemento.
     */
    public function testNingunaPantallaLlamaUnaVezPorFila()
    {
        foreach ($this->pantallas() as $page => $req) {
            $this->medir($page, $req);
            $repes = array_filter(array_count_values($this->scp->calls), function ($n) {
                return $n > 1;
            });
            $this->assertSame(
                array(),
                $repes,
                "{$page} repite consultas (" . implode(', ', array_keys($repes)) . '): '
                    . 'huele a una llamada por fila. Agrupa en una sola consulta.'
            );
        }
    }
}
