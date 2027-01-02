<?php

define('sugarEntry', true);

class SugarRestApiCall
{

    public static $objSCP;
    public $username;
    public $password;
    public $url;
    public $session_id;
    public $destinationModule;
    /** Idioma que se le pide al CRM al autenticar (declarada: en PHP 8.2+ crear
     *  la propiedad al vuelo emite un "deprecated" en CADA petición). */
    public $language;

    /**
     * El último error que ha contado el CRM, en texto.
     *
     * EXISTE PORQUE NO EXISTÍA: `set_entry()` hacía `$r->id` sin mirar si la
     * respuesta era un error, así que el motivo real («Access Denied», «Invalid
     * Session ID», un campo que no existe) se tiraba a la basura y arriba solo
     * quedaba un null. Con esto, quien escribe puede DECIR por qué no pudo.
     */
    public $lastError = '';

    /**
     * ¿Ha dejado el CRM sin contestar alguna llamada de esta petición (red, timeout o
     * una página de error en vez de JSON)? No se apaga: quien no encuentra algo lo mira
     * para decir «prueba en unos minutos» y no «no existe».
     */
    public static $sinRespuesta = false;

    /**
     * Contadores de la petición HTTP en curso (no de la instancia): cuántas
     * llamadas al CRM se han hecho y cuánto han costado. Los leen el panel
     * `?pl_diag=1`, el aviso de petición lenta del `error_log` y la cabecera
     * `Server-Timing` de las páginas del área (`sticpa_server_timing_header()`,
     * en inc/stic-perf.php), que es la forma de saber desde fuera si una
     * pantalla va lenta por el CRM o por otra cosa.
     */
    public static $callCount = 0;
    public static $callMs = 0.0;
    public static $callLog = array();

    /**
     * MODO RECOLECTA. Mientras está encendido, `call()` NO llama al CRM: apunta
     * la petición y devuelve null.
     *
     * Es la pieza que permite paralelizar sin duplicar en ningún sitio la lista
     * de campos de cada consulta. Se ejecutan los cargadores de verdad —que ya
     * saben qué piden y ya miran su caché, así que los que están calientes no
     * apuntan nada—, se recogen las peticiones que habrían salido, y se lanzan
     * TODAS A LA VEZ con `callMany()`. Después se vuelve a ejecutar a los
     * cargadores y cada uno encuentra su respuesta ya traída.
     */
    private static $collecting = false;
    private static $collected = array();

    /** Respuestas ya traídas, por firma de peticion. De un solo uso. */
    private static $memo = array();

    /**
     * ¿Se quedó a medias el último recorrido por páginas? (16/10/2026)
     *
     * Una página que falla a mitad de camino (un tiempo de espera, un error
     * del CRM) cortaba el bucle como si fuera el final, y lo que se había
     * traído hasta ahí se cacheaba doce horas como si fuera TODO. Con esto,
     * quien cachea puede preguntarlo y guardarlo poco tiempo.
     */
    private static $walkIncomplete = false;

    /** Handle compartido para que las tandas paralelas reutilicen conexiones. */
    private static $shareHandle = null;

    /**
     * Handle de cURL reutilizado en TODAS las llamadas de esta petición.
     * Antes se creaba y destruía uno por llamada, así que cada round-trip pagaba
     * DNS + TCP + handshake TLS completos. Una sola pantalla hace de 2 a 40
     * llamadas al CRM: era el coste fijo más caro del área privada.
     */
    private $curlHandle = null;

    /**
     * Ventana durante la cual se reutiliza el session_id del CRM guardado en la
     * sesión de PHP. La sesión de WordPress dura un año (ver sticpa_session_ttl)
     * pero la del CRM caduca mucho antes: con un id viejo la primera llamada
     * falla y cuesta 3 round-trips (fallo → login → reintento), y eso caía
     * SIEMPRE en el primer tap al volver a la app. Renovar antes cuesta 1.
     */
    const SESSION_MAX_AGE = 1200; // 20 minutos

    private function __construct($url, $username, $password, $destinationModule)
    {
        $this->url = $url;
        $this->username = $username;
        $this->password = $password;
        $this->language = get_locale() == 'ca' ? 'ca_ES' : get_locale();
        $this->destinationModule = $destinationModule;
        if ($this->hasFreshSessionId()) {
            $this->session_id = $_SESSION['api_session_id'];
        }
        else if (($shared = $this->freshSharedSessionId()) !== null) {
            // PERF-03: la sesión técnica es LA MISMA para todo el mundo (un solo
            // usuario de servicio), así que la que renovó otra persona hace
            // menos de SESSION_MAX_AGE vale aquí. Se copia a la sesión PHP con
            // SU hora, no con la de ahora: caduca cuando le toca, no más tarde.
            $this->session_id = $shared['id'];
            $_SESSION['api_session_id'] = $shared['id'];
            $_SESSION['api_session_time'] = $shared['time'];
        }
        else if (!isset(self::$objSCP) || self::$objSCP->url !== $url || self::$objSCP->username !== $username || self::$objSCP->password !== $password) {
            $this->storeSessionId($this->login());
            self::$objSCP = $this;
        } else {
            $this->session_id = self::$objSCP->session_id;
        }

    }

    /**
     * ¿Hay un session_id del CRM en sesión y es lo bastante reciente para fiarse?
     * Sin marca de tiempo (sesiones creadas antes de este cambio) se considera
     * caducado: mejor un login de más que una llamada fallida más un reintento.
     */
    private function hasFreshSessionId()
    {
        if (empty($_SESSION['api_session_id'])) {
            return false;
        }
        $stamped = isset($_SESSION['api_session_time']) ? (int) $_SESSION['api_session_time'] : 0;
        if ($stamped <= 0) {
            return false;
        }
        $age = time() - $stamped;
        return $age >= 0 && $age < self::sessionMaxAge();
    }

    /**
     * Guarda el session_id del CRM en sesión junto a su marca de tiempo, y en
     * el transient COMPARTIDO (PERF-03). Un login fallido (id vacío) no se
     * comparte: se quedaría repartiendo un id que no sirve a todo el mundo.
     */
    private function storeSessionId($sessionId)
    {
        $this->session_id = $sessionId;
        $_SESSION['api_session_id'] = $sessionId;
        $_SESSION['api_session_time'] = time();
        if (!empty($sessionId) && function_exists('set_transient')) {
            set_transient($this->sharedSessionKey(), array('id' => (string) $sessionId, 'time' => time()), self::sessionMaxAge());
        }
    }

    /**
     * PERF-03 — LA SESIÓN TÉCNICA DEL CRM, COMPARTIDA ENTRE VISITAS.
     *
     * Antes vivía solo en la sesión PHP de cada persona: la primera pantalla de
     * alguien que entraba (o volvía tras 20 minutos) pagaba un login técnico
     * completo antes de pedir nada, aunque otra persona acabara de hacer ese
     * mismo login con el mismo usuario de servicio. En la app es justo la
     * pantalla que más se nota: la de abrirla.
     *
     * La clave lleva la URL y el usuario del CRM: si se cambia la conexión en
     * los ajustes, la sesión vieja no se reutiliza contra la nueva. Guarda el
     * mismo dato que ya se guardaba en cada sesión PHP; no es un secreto nuevo
     * (la contraseña del usuario técnico vive en wp_options igualmente).
     *
     * @return array|null array('id' => …, 'time' => …) si es reciente.
     */
    private function freshSharedSessionId()
    {
        if (!function_exists('get_transient')) {
            return null;
        }
        $shared = get_transient($this->sharedSessionKey());
        if (!is_array($shared) || empty($shared['id']) || empty($shared['time'])) {
            return null;
        }
        $age = time() - (int) $shared['time'];
        return ($age >= 0 && $age < self::sessionMaxAge()) ? array('id' => (string) $shared['id'], 'time' => (int) $shared['time']) : null;
    }

    private function sharedSessionKey()
    {
        return 'sticpa_crm_sid_' . md5($this->url . '|' . $this->username);
    }

    private static function sessionMaxAge()
    {
        return self::intSetting('sticpa_crm_session_max_age', self::SESSION_MAX_AGE);
    }

    /** Ajuste entero filtrable, tolerante a que WordPress no esté cargado (tests). */
    private static function intSetting($filter, $default)
    {
        $value = function_exists('apply_filters') ? apply_filters($filter, $default) : $default;
        return (int) $value;
    }

    /**
     * Un valor del usuario, listo para ir ENTRE COMILLAS SIMPLES dentro del
     * `query` de get_entry_list. SuiteCRM pega ese `query` tal cual en el WHERE
     * del SQL, así que sin esto una comilla en el usuario del login
     * (`x' OR '1'='1`) cambiaba la consulta y dejaba entrar como el primer
     * contacto que devolviera, sin contraseña (plan 008).
     *
     * La barra invertida se dobla y la comilla se duplica (`''`): así queda
     * bien escapado tanto si MySQL trata `\` como escape como si no.
     */
    public static function quoteValue($value)
    {
        return str_replace(array('\\', "'"), array('\\\\', "''"), (string) $value);
    }

    /**
     * VERIFICACIÓN TLS (plan 008). Estaba APAGADA (`VERIFYPEER = 0`): la
     * conexión iba cifrada, pero no se comprobaba que al otro lado estuviera de
     * verdad el CRM. Quien se pusiera en medio podía hacerse pasar por él y
     * quedarse con la sesión del usuario técnico —que lo puede todo— y con
     * todo lo que viaja: fichas, contraseñas del área, documentos.
     *
     * El CRM tiene un certificado válido (Let's Encrypt), así que se verifica
     * siempre: la cadena (PEER) y que el nombre sea el del CRM (HOST = 2).
     *
     * La vía de escape es el filtro `sticpa_crm_tls_verify` (devolver 0), SOLO
     * para salir del paso si el servidor se queda sin su almacén de CAs. No es
     * un ajuste: apagarlo es volver a dejar la puerta abierta.
     */
    private static function applyTls($handle)
    {
        $verify = self::intSetting('sticpa_crm_tls_verify', 1) === 1;
        curl_setopt($handle, CURLOPT_SSL_VERIFYPEER, $verify);
        curl_setopt($handle, CURLOPT_SSL_VERIFYHOST, $verify ? 2 : 0);
    }

    /**
     * Devuelve el handle de cURL de esta instancia, limpio de opciones previas.
     * curl_reset() vacía las opciones pero CONSERVA el pool de conexiones, que
     * es justo lo que queremos reutilizar.
     */
    private function getCurlHandle()
    {
        if ($this->curlHandle === null) {
            $this->curlHandle = curl_init();
        } else {
            curl_reset($this->curlHandle);
        }
        return $this->curlHandle;
    }

    /**
     * Tira el handle de cURL. Se llama tras un error de red por precaución: el
     * handle guarda su pool de conexiones y, tras un timeout, esa conexión queda
     * a medias (el servidor puede seguir escribiendo en ella más tarde).
     * Empezar de cero cuesta un handshake, pero solo en el camino de error.
     * Nota: en las pruebas contra un servidor que se cuelga a propósito, cURL ya
     * se recuperaba solo; esto es cinturón, no la corrección de un fallo visto.
     */
    private function closeCurlHandle()
    {
        if ($this->curlHandle !== null) {
            // Desde PHP 8 el handle se cierra al soltarlo (y curl_close()
            // avisa de deprecado en 8.5); antes hacía falta llamarlo.
            if (PHP_VERSION_ID < 80000) {
                curl_close($this->curlHandle);
            }
            $this->curlHandle = null;
        }
    }

    public function __destruct()
    {
        $this->closeCurlHandle();
    }

    public static function getObjSCP() {
        if (self::$objSCP == null) {
            $scp_sugar_rest_url = get_option('sticpa_scp_rest_url');
            $scp_sugar_username = get_option('sticpa_scp_username');
            $scp_sugar_password = get_option('sticpa_scp_password');
            self::$objSCP = new SugarRestApiCall($scp_sugar_rest_url, $scp_sugar_username, $scp_sugar_password, getDestinationModule());
        }
        return self::$objSCP;
    }

    public function call($method, $parameters, $url, $retry = false)
    {
        $firma = self::signature($method, $parameters);

        // En modo recolecta no se llama a nadie: se apunta y se sale.
        if (self::$collecting) {
            if (!isset(self::$collected[$firma])) {
                self::$collected[$firma] = array('method' => $method, 'parameters' => $parameters);
            }
            return null;
        }

        // ¿Ya la trajo una tanda paralela? Se consume y se devuelve. De un solo
        // uso a propósito: esto es un puente entre la tanda y el cargador, no
        // una caché (la caché de verdad son los transients, con su TTL).
        if (isset(self::$memo[$firma])) {
            $memoizada = self::$memo[$firma];
            unset(self::$memo[$firma]);
            // El error de la respuesta traída, igual que el de una llamada
            // suelta. Sin esto `lastError` se quedaba con el de la llamada
            // ANTERIOR, y quien pregunta «¿ha fallado la lectura?» para decidir
            // si tira de respaldo leía un error que no era el suyo.
            $this->lastError = self::errorFrom($memoizada);
            return $memoizada;
        }

        $curl_request = $this->getCurlHandle();

        curl_setopt($curl_request, CURLOPT_URL, $url);
        curl_setopt($curl_request, CURLOPT_POST, 1);
        // HTTP/1.1 (antes 1.0): 1.0 no negocia keep-alive, así que el servidor
        // cerraba la conexión tras cada respuesta y la siguiente llamada volvía
        // a pagar el handshake TLS.
        curl_setopt($curl_request, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
        // Sin cabeceras dentro del cuerpo: cURL las separa por su cuenta. Antes
        // se partía la respuesta a mano con explode("\r\n\r\n"), que es lo que
        // obligaba a usar HTTP/1.0 (con 1.1 puede llegar chunked o 100-continue).
        curl_setopt($curl_request, CURLOPT_HEADER, 0);
        self::applyTls($curl_request);
        curl_setopt($curl_request, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($curl_request, CURLOPT_FOLLOWLOCATION, 0);
        curl_setopt($curl_request, CURLOPT_TCP_KEEPALIVE, 1);
        // Respuestas comprimidas ('' = acepta lo que soporte cURL y descomprime).
        curl_setopt($curl_request, CURLOPT_ENCODING, '');
        // Antes NO había ningún timeout: un CRM colgado se comía el
        // max_execution_time entero y la WebView se quedaba en blanco.
        curl_setopt($curl_request, CURLOPT_CONNECTTIMEOUT, self::intSetting('sticpa_crm_connect_timeout', 5));
        curl_setopt($curl_request, CURLOPT_TIMEOUT, self::intSetting('sticpa_crm_timeout', 20));

        $jsonEncodedData = json_encode($parameters);

        $post = array(
            "method" => $method,
            "input_type" => "JSON",
            "response_type" => "JSON",
            "rest_data" => $jsonEncodedData,
        );

        curl_setopt($curl_request, CURLOPT_POSTFIELDS, $post);
        $startedAt = microtime(true);
        $result = curl_exec($curl_request);

        if ($result === false) {
            // Timeout o error de red: se devuelve null y cada consumidor pinta su
            // estado vacío, en vez de dejar la petición colgada.
            $curlError = curl_error($curl_request);
            // Y se tira el handle: la conexión que ha fallado no vale para la
            // siguiente llamada (ver closeCurlHandle).
            $this->closeCurlHandle();
            $this->lastError = 'red: ' . $curlError;
            self::$sinRespuesta = true;
            self::noteCall($method, $parameters, $startedAt, $this->lastError);
            error_log('[sticpa] Llamada al CRM fallida (' . $method . '): ' . $curlError);
            return null;
        }

        $response = json_decode($result);
        if ($response === null && trim($result) !== 'null') {
            self::$sinRespuesta = true;
        }
        $error = self::errorFrom($response);
        self::noteCall($method, $parameters, $startedAt, $error);

        if (isset($response->number) && $response->number == 11 && !$retry) {
            // Sesión del CRM caducada: re-login y reintento. El 'session' que
            // traen los $parameters es el viejo, así que hay que refrescarlo o el
            // reintento fallaría igual (antes se reenviaba el id muerto).
            $this->storeSessionId($this->login());
            if (is_array($parameters) && array_key_exists('session', $parameters)) {
                $parameters['session'] = $this->session_id;
            }
            return $this->call($method, $parameters, $url, true);
        }

        // El error se GUARDA y se registra. Antes llegaba arriba como un null
        // pelado y el motivo del CRM no lo veía nadie.
        if ($error !== '') {
            $this->lastError = $error;
            error_log('[sticpa] El CRM ha rechazado ' . $method
                . (isset($parameters['module_name']) ? ' (' . $parameters['module_name'] . ')' : '')
                . ': ' . $error);
        } else {
            $this->lastError = '';
        }

        return $response;
    }

    /**
     * ¿Es esta respuesta un error del CRM? Devuelve el motivo, o '' si va bien.
     *
     * SuiteCRM contesta **200 con un cuerpo de error** `{number, name,
     * description}`: no hay código HTTP que mirar. Una respuesta buena no trae
     * `number`, así que su simple presencia (con nombre, o con número distinto
     * de cero) es la señal.
     */
    public static function errorFrom($response)
    {
        if (!is_object($response) || !isset($response->number)) {
            return '';
        }
        $number = (int) $response->number;
        $hasName = isset($response->name) && (string) $response->name !== '';
        if ($number === 0 && !$hasName) {
            return '';
        }
        $parts = array();
        if ($hasName) {
            $parts[] = (string) $response->name;
        }
        if (isset($response->description) && (string) $response->description !== '') {
            $parts[] = (string) $response->description;
        }
        $parts[] = '#' . $number;
        return implode(' — ', $parts);
    }

    /** Apunta una llamada en los contadores de la petición. */
    private static function noteCall($method, $parameters, $startedAt, $error = '')
    {
        $ms = (microtime(true) - (float) $startedAt) * 1000;
        self::$callCount++;
        self::$callMs += $ms;
        // El detalle solo se guarda si alguien lo va a leer: sin el filtro
        // puesto, ~40 entradas por petición serían memoria para nada.
        if (count(self::$callLog) < 60) {
            self::$callLog[] = array(
                'method' => (string) $method,
                'module' => isset($parameters['module_name']) ? (string) $parameters['module_name'] : '',
                'ms' => round($ms, 1),
                'error' => (string) $error,
            );
        }
    }

    /**
     * La firma de una peticion, para memorizar su respuesta.
     *
     * El `session` se deja FUERA: puede refrescarse entre la recolecta y la
     * tanda, y no forma parte de la pregunta.
     */
    private static function signature($method, $parameters)
    {
        if (is_array($parameters)) {
            unset($parameters['session']);
        }
        return $method . '|' . md5(serialize($parameters));
    }

    /**
     * Quita de una página las filas cuyo id ya se traía, y dice si ha quedado
     * alguna nueva.
     *
     * Es el seguro contra un servidor que IGNORE el `offset` y conteste siempre
     * la misma página: sin esto, el bucle de paginación pediría lo mismo una y
     * otra vez hasta el tope. Con esto se para en cuanto una página no aporta
     * nada nuevo. Además protege de páginas que se solapan, que es lo que pasa
     * cuando alguien crea un registro a mitad del recorrido.
     *
     * @param array $vistos ids ya traídos, por referencia.
     * @return array las filas que aportan algo.
     */
    private static function soloNuevas($filas, &$vistos)
    {
        $nuevas = array();
        foreach ((array) $filas as $fila) {
            $id = isset($fila->name_value_list->id->value)
                ? (string) $fila->name_value_list->id->value : '';
            if ($id === '') {
                $nuevas[] = $fila;   // sin id no se puede deduplicar: se conserva
                continue;
            }
            if (isset($vistos[$id])) {
                continue;
            }
            $vistos[$id] = true;
            $nuevas[] = $fila;
        }
        return $nuevas;
    }

    /** ¿Se puede paralelizar en este hosting? */
    public static function supportsMulti()
    {
        return function_exists('curl_multi_init') && function_exists('curl_multi_exec');
    }

    /** ¿Estamos recolectando peticiones en vez de ejecutarlas? */
    public static function isCollecting()
    {
        return self::$collecting;
    }

    /**
     * Tira las respuestas ya traídas que aún no ha consumido nadie.
     *
     * Hace falta al invalidar la caché: si en la misma petición se ESCRIBE algo
     * y se tira la caché, una respuesta recolectada ANTES de esa escritura es
     * una foto vieja — y el cargador que la consuma después la guardaría como
     * si fuera fresca, con el TTL entero por delante.
     */
    public static function forgetMemo()
    {
        self::$memo = array();
        // Y lo traído del middleware en la misma tanda: después de escribir es
        // igual de viejo (Pagos, al volver del TPV, releía los pagos de antes).
        if (function_exists('sticpa_mw_forget')) {
            sticpa_mw_forget();
        }
    }

    /** ¿El último getRecordsModule()/get_relationships por páginas llegó entero? */
    public static function lastWalkComplete()
    {
        return !self::$walkIncomplete;
    }

    /**
     * ¿Hay que pedir la página siguiente? La regla de las dos colecciones.
     *
     * ⚠️ `total_count` NO SIEMPRE ES EL TOTAL (16/10/2026). Con
     * `disable_count_query` en la configuración del CRM, SuiteCRM devuelve
     * `-1` (o lo que lleva traído), y `$offset >= $total` cortaba tras la
     * PRIMERA página: 200 filas de las ~2.000 relaciones de Castellón, las de
     * id más bajo. Así salían 4 chavales en «Cursos» y 2 monitores en
     * Coordinación, siempre los mismos y siempre de ids `0000000…`–`000001a…`.
     * Con 109 relaciones (agosto) cabía todo en una página y no se veía.
     *
     * Por eso: una página LLENA siempre pide la siguiente, diga lo que diga
     * `total_count` (cuesta, como mucho, una llamada vacía cuando el total es
     * múltiplo exacto de la página). Una página corta para si `total_count`
     * (positivo) ya está alcanzado o el tope aprendido del CRM lo dice.
     */
    private static function pedirOtraPagina($recibidas, $pedidas, $offset, $total)
    {
        if ($recibidas >= $pedidas) {
            return true;
        }
        if ($total !== null && $total > 0) {
            return $offset < $total;
        }
        $cap = self::knownPageCap();
        return !($cap > 0 && $recibidas < $cap);
    }

    /** ¿Ha fallado esta respuesta (red o error del CRM), y no es un vacío de verdad? */
    private static function respuestaFallida($res)
    {
        return !is_object($res) || self::errorFrom($res) !== '';
    }

    /**
     * Ejecuta `$fn` en modo recolecta y devuelve las peticiones que habrían
     * salido a la red, sin haber llamado al CRM ni una vez.
     */
    public static function collect(callable $fn)
    {
        if (self::$collecting) {
            return array();   // recolecta anidada: la de fuera manda
        }
        self::$collecting = true;
        self::$collected = array();
        try {
            $fn();
        } catch (\Throwable $e) {
            // Un cargador que revienta en la recolecta NO puede tumbar la
            // pantalla: se pierde la paralelización y se sigue en serie.
            error_log('[sticpa] Recolecta de peticiones interrumpida: ' . $e->getMessage());
        } finally {
            self::$collecting = false;
        }
        $out = array_values(self::$collected);
        self::$collected = array();
        return $out;
    }

    /**
     * Recolecta las peticiones que harían los cargadores, sin ejecutarlas.
     *
     * Es método de INSTANCIA a propósito, aunque por dentro use el estado
     * estático: así el contrato («recolecta y luego lanza la tanda») lo puede
     * implementar cualquier cliente, y el doble de los tests puede modelarlo de
     * verdad en vez de ignorarlo — que es lo que convierte un test en verde con
     * la producción rota.
     */
    public function collectRequests(callable $fn)
    {
        return self::collect($fn);
    }

    /**
     * Lanza varias peticiones A LA VEZ y guarda sus respuestas en el memo.
     *
     * Esto es lo que convierte «nueve viajes de ida y vuelta en fila» en dos o
     * tres tandas. Con 400 ms de latencia por llamada, una pantalla fría pasa
     * de ~3,5 s a ~1 s.
     *
     * VENTANA DESLIZANTE (plan 042, VEL-6): nunca hay más de
     * `sticpa_crm_multi_concurrency` peticiones en vuelo (4), pero en cuanto
     * acaba una entra la siguiente. Antes se partía en olas de 4 y la quinta
     * esperaba a que acabara LA MÁS LENTA de las cuatro primeras: una consulta
     * de 800 ms y cinco de 200 eran ~1.010 ms; ahora, ~805 (medido contra un
     * servidor de verdad: `tests/manual/check-crm-multi.php`, que prueba
     * también cuelgues, cuerpos rotos y la sesión caducada). La carga máxima
     * que ve el CRM es la misma. Subir la concurrencia es otra cosa y la
     * decide el propietario (el filtro de siempre).
     *
     * Nunca es obligatorio que funcione: si el hosting no tiene curl_multi, si
     * una respuesta viene mal o si algo falla, el memo se queda sin esa entrada
     * y el cargador la pedirá en serie como siempre.
     *
     * @return int cuántas respuestas se han dejado listas.
     */
    public function callMany($requests)
    {
        $requests = array_values((array) $requests);
        if (count($requests) < 2 || !self::supportsMulti()) {
            return 0;
        }

        // 6 en vuelo desde el 11/10/2026 (plan 042, VEL-6, aprobado por el
        // propietario): una espera menos en las tandas de 5-6. Si el CRM se
        // resiente («Petición lenta» en el error_log), se vuelve a 4 con el
        // filtro, sin tocar código.
        $lote = self::intSetting('sticpa_crm_multi_concurrency', 6);
        if ($lote < 2) {
            return 0;
        }

        $listas = 0;
        $lanzadas = 0;
        $caducadas = array();
        $cola = $requests;
        $enVuelo = array();   // clave del handle => array('ch', 'req')
        $multi = curl_multi_init();
        $startedAt = microtime(true);

        // POR QUÉ ESTE BUCLE TERMINA SIEMPRE. Cada vuelta, o acaba alguna
        // petición (y son finitas), o espera en curl_multi_select (como mucho
        // 1 s; cada handle lleva su CURLOPT_TIMEOUT, así que cURL acaba dando
        // por terminada la que no conteste), o sale: por un error de
        // curl_multi, o porque cURL ya no tiene nada activo y aun así quedan
        // handles sin su mensaje de fin, que ya no llegará.
        do {
            // Rellenar la ventana: hasta $lote en vuelo.
            while (count($enVuelo) < $lote && !empty($cola)) {
                $req = array_shift($cola);
                $parametros = $req['parameters'];
                if (is_array($parametros) && array_key_exists('session', $parametros)) {
                    $parametros['session'] = $this->session_id;
                }
                $ch = $this->newHandleFor($req['method'], $parametros);
                curl_multi_add_handle($multi, $ch);
                $enVuelo[self::handleKey($ch)] = array('ch' => $ch, 'req' => $req);
                $lanzadas++;
            }

            $estado = curl_multi_exec($multi, $activas);

            // Las que han acabado dejan sitio a las de la cola.
            $acabadas = 0;
            while (($info = curl_multi_info_read($multi)) !== false) {
                if (!isset($info['msg']) || $info['msg'] !== CURLMSG_DONE) {
                    continue;
                }
                $clave = self::handleKey($info['handle']);
                if (!isset($enVuelo[$clave])) {
                    continue;
                }
                $h = $enVuelo[$clave];
                unset($enVuelo[$clave]);
                $acabadas++;
                // Una transferencia fallida (timeout, conexión cortada a
                // medias) NO se memoriza aunque su trozo de cuerpo parezca
                // JSON: es lo mismo que hace `call()`, donde curl_exec da
                // false. Comprobado contra un servidor que corta la respuesta.
                $fallo = isset($info['result']) && $info['result'] !== CURLE_OK;
                $cuerpo = $fallo ? '' : curl_multi_getcontent($h['ch']);
                curl_multi_remove_handle($multi, $h['ch']);
                if (PHP_VERSION_ID < 80000) {
                    curl_close($h['ch']); // ver closeCurlHandle()
                }
                if ($fallo) {
                    error_log('[sticpa] Llamada al CRM fallida (' . $h['req']['method']
                        . ', en tanda paralela): ' . curl_strerror($info['result']));
                    continue;   // que la pida el cargador
                }
                if ($this->absorbResponse($h['req'], $cuerpo, $caducadas)) {
                    $listas++;
                }
            }

            if ($estado === CURLM_CALL_MULTI_PERFORM) {
                continue;   // cURL antiguo (< 7.20): «vuelve a llamarme ya»
            }
            if ($estado !== CURLM_OK) {
                error_log('[sticpa] Tanda paralela interrumpida: curl_multi_exec devolvió ' . $estado);
                break;
            }
            if ($activas && $acabadas === 0) {
                // Sin esto el bucle quema CPU mientras espera la red. Y con
                // -1 (cURL no tiene descriptores que vigilar todavía) hay
                // que dormir a mano, o el select vuelve al instante y el
                // bucle gira igual de caliente.
                if (curl_multi_select($multi, 1.0) === -1) {
                    usleep(1000);
                }
            } elseif (!$activas && !empty($enVuelo) && $acabadas === 0) {
                // cURL dice que no queda nada activo pero hay handles sin
                // mensaje de fin: no van a acabar. Que los pida el cargador.
                break;
            }
        } while (!empty($enVuelo) || !empty($cola));

        // Lo que se quedó a medias (un fallo de curl_multi): fuera, sin
        // respuesta. El cargador lo pedirá en serie, igual que lo que no
        // llegó a salir de la cola.
        foreach ($enVuelo as $h) {
            curl_multi_remove_handle($multi, $h['ch']);
            if (PHP_VERSION_ID < 80000) {
                curl_close($h['ch']);
            }
        }
        curl_multi_close($multi);

        // Se apunta como UNA llamada por petición que ha salido (las que se
        // quedaron en la cola las contará el cargador al pedirlas), pero el
        // tiempo es el de la tanda entera, de la primera a la última: es lo
        // que hay que ver para saber si paralelizar sirve.
        $ms = (microtime(true) - $startedAt) * 1000;
        self::$callCount += $lanzadas;
        self::$callMs += $ms;
        if (count(self::$callLog) < 60) {
            self::$callLog[] = array(
                'method' => 'tanda(' . $lanzadas . ')',
                'module' => '',
                'ms' => round($ms, 1),
                'error' => '',
            );
        }

        if (!empty($caducadas)) {
            $this->storeSessionId($this->login());
            foreach ($caducadas as $req) {
                $parametros = $req['parameters'];
                if (is_array($parametros) && array_key_exists('session', $parametros)) {
                    $parametros['session'] = $this->session_id;
                }
                $respuesta = $this->call($req['method'], $parametros, $this->url, true);
                if ($respuesta !== null) {
                    self::$memo[self::signature($req['method'], $req['parameters'])] = $respuesta;
                    $listas++;
                }
            }
        }

        return $listas;
    }

    /** Clave estable de un handle de cURL: objeto en PHP 8, recurso en PHP 7. */
    private static function handleKey($ch)
    {
        return is_object($ch) ? spl_object_id($ch) : (int) $ch;
    }

    /**
     * Lo que se hace con la respuesta de UNA petición de la tanda: al memo,
     * a la lista de caducadas (sesión del CRM vencida) o a ninguna parte.
     *
     * @return bool si ha quedado lista en el memo.
     */
    private function absorbResponse(array $req, $cuerpo, array &$caducadas)
    {
        $firma = self::signature($req['method'], $req['parameters']);
        if (!is_string($cuerpo) || $cuerpo === '') {
            return false;   // sin respuesta: que la pida el cargador
        }
        $respuesta = json_decode($cuerpo);
        if ($respuesta === null) {
            return false;
        }
        // Sesión caducada: se reintenta al final, una sola vez y en
        // serie. Son raras y no merecen complicar la tanda.
        if (isset($respuesta->number) && (int) $respuesta->number === 11) {
            $caducadas[] = $req;
            return false;
        }
        $error = self::errorFrom($respuesta);
        if ($error !== '') {
            // Un error SÍ se memoriza: el cargador tiene que verlo y
            // decidir (sus respaldos viven ahí). Repetirlo en serie
            // solo costaría otra llamada para el mismo error.
            error_log('[sticpa] El CRM ha rechazado ' . $req['method']
                . ' (en tanda paralela): ' . $error);
        }
        self::$memo[$firma] = $respuesta;
        return true;
    }

    /**
     * Un handle nuevo con las MISMAS opciones que `call()`, para una tanda.
     *
     * Las opciones se repiten a mano y no se comparten con `call()` porque esa
     * reutiliza un único handle (keep-alive) y aquí hace falta uno por
     * petición. Lo que sí se comparte es el pool de conexiones, con
     * `curl_share`: sin él cada petición de la tanda pagaría su handshake TLS y
     * se perdería buena parte de lo ganado.
     */
    private function newHandleFor($method, $parameters)
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $this->url);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
        curl_setopt($ch, CURLOPT_HEADER, 0);
        self::applyTls($ch);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 0);
        curl_setopt($ch, CURLOPT_TCP_KEEPALIVE, 1);
        curl_setopt($ch, CURLOPT_ENCODING, '');
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::intSetting('sticpa_crm_connect_timeout', 5));
        curl_setopt($ch, CURLOPT_TIMEOUT, self::intSetting('sticpa_crm_timeout', 20));
        curl_setopt($ch, CURLOPT_POSTFIELDS, array(
            'method' => $method,
            'input_type' => 'JSON',
            'response_type' => 'JSON',
            'rest_data' => json_encode($parameters),
        ));

        $share = self::shareHandle();
        if ($share !== null) {
            curl_setopt($ch, CURLOPT_SHARE, $share);
        }
        return $ch;
    }

    /** El handle compartido, si esta versión de cURL sabe compartir conexiones. */
    private static function shareHandle()
    {
        if (self::$shareHandle !== null) {
            return self::$shareHandle;
        }
        if (!function_exists('curl_share_init') || !defined('CURL_LOCK_DATA_CONNECT')) {
            return null;
        }
        $share = curl_share_init();
        curl_share_setopt($share, CURLSHOPT_SHARE, CURL_LOCK_DATA_CONNECT);
        if (defined('CURL_LOCK_DATA_SSL_SESSION')) {
            curl_share_setopt($share, CURLSHOPT_SHARE, CURL_LOCK_DATA_SSL_SESSION);
        }
        self::$shareHandle = $share;
        return self::$shareHandle;
    }

    // login into sugar
    public function login()
    {
        $login_parameters = array(
            "user_auth" => array(
                "user_name" => $this->username,
                "password" => md5($this->password),
            ),

            // Application_name and Notifyonsave params must be set to allow SugarCRM
            // sending email notifications when assigning records to users through Private Area

            //application name
            "application_name" => "Case portal",

            //name value list for 'language' and 'notifyonsave'
            "name_value_list" => array(
                array(
                    "name" => "notifyonsave",
                    "value" => true,
                ),
                array(
                    "name" => "language",
                    "value" => $this->language,
                ),
            ),
        );
        $login_response = $this->call('login', $login_parameters, $this->url);
        $session_id = $login_response->id ?? null;
        return $session_id;
    }

    // login into Portal (login call in contacts/accounts module, retrieves contact/account data)
    public function PortalLogin($username, $password)   
    {
        /* $username and $password are passed from login page */
        if ($this->destinationModule === 'Contacts') {
            $selectFields = array('id', 'stic_pa_username_c', 'stic_pa_password_c', 'salutation', 'first_name', 'last_name', 'email1', 'account_id', 'title', 'phone_work', 'phone_mobile', 'assigned_user_id', 'assigned_user_name', 'name', 'stic_relationship_type_c');
        } else {
            $selectFields = array('id', 'stic_pa_username_c', 'stic_pa_password_c', 'name', 'email1', 'phone_office', 'assigned_user_id');
        }
        $get_entry_list = array(
            'session' => $this->session_id,
            'module_name' => $this->destinationModule,
            'query' => "stic_pa_username_c = '" . self::quoteValue($username) . "' AND  stic_pa_password_c = '" . self::quoteValue($password) . "'",
            'order_by' => '',
            'offset' => 0,
            'select_fields' => $selectFields,
            'max_results' => 0,
        );
        $get_entry_list_result = $this->call("get_entry_list", $get_entry_list, $this->url);
        return $get_entry_list_result;
    }

    // get field definition from any module
    public function getFieldDefinition($moduleName, $fields = array())
    {
        $get_field_definition_parameters = array(
            'session' => $this->session_id,
            'module_name' => $moduleName,
            'fields' => $fields,
        );
        $get_field_definition_result = $this->call("get_module_fields", $get_field_definition_parameters, $this->url);
        return $get_field_definition_result;
    }

    // Add or Update given record
    public function set_entry($module_name, $set_entry_dataArray)
    {
        $nameValueListArray = array();
        $i = 0;
        foreach ($set_entry_dataArray as $field => $value) {
            $nameValueListArray[$i]['name'] = $field;
            $nameValueListArray[$i]['value'] = $value;
            $i++;
        }
        $set_entry_parameters = array(
            "session" => $this->session_id,
            "module_name" => $module_name,
            "name_value_list" => $nameValueListArray,
        );
        $set_entry_result = $this->call("set_entry", $set_entry_parameters, $this->url);

        // ANTES ERA `$set_entry_result->id` A PELO. Si el CRM contestaba un
        // error (sin acceso al módulo, sesión inválida, campo inexistente) esto
        // devolvía null con un aviso de PHP y el motivo se perdía: es la razón
        // por la que «pasar lista» podía no escribir nada y no decir nada.
        if (!is_object($set_entry_result) || empty($set_entry_result->id)) {
            if ($this->lastError === '') {
                $this->lastError = 'set_entry sin id: ' . substr((string) wp_json_encode($set_entry_result), 0, 300);
            }
            error_log('[sticpa] set_entry(' . $module_name . ') no ha devuelto id: ' . $this->lastError);
            return null;
        }

        return $set_entry_result->id;
    }

    /**
     * Varias altas del MISMO módulo en UNA petición (`set_entries` de la API
     * v4.1). Cada fila es lo mismo que se le pasaría a `set_entry()`.
     *
     * Devuelve la respuesta tal cual —`{ids: [...]}` en el mismo orden que las
     * filas, o un cuerpo de error— o null si no ha llegado respuesta. No
     * interpreta nada: quien la usa decide si puede reintentar sin duplicar
     * (ver `sticpa_pl_crear_en_lotes()`).
     */
    public function set_entries($module_name, $rows)
    {
        $lists = array();
        foreach ((array) $rows as $row) {
            $nameValueList = array();
            foreach ((array) $row as $field => $value) {
                $nameValueList[] = array('name' => $field, 'value' => $value);
            }
            $lists[] = $nameValueList;
        }
        return $this->call('set_entries', array(
            'session' => $this->session_id,
            'module_name' => $module_name,
            'name_value_lists' => $lists,
        ), $this->url);
    }

    public function set_relationship($moduleName, $recordId, $relationship, $relatedIds = array())
    {
        $setRelationshipParameters = array(
            "session" => $this->session_id,
            "module_name" => $moduleName,
            "module_id" => $recordId,
            "link_field_name" => $relationship,
            "related_ids" => $relatedIds,
        );
        $setRelationshipResult = $this->call("set_relationship", $setRelationshipParameters, $this->url);

        // `set_relationship` contesta {created, failed, deleted}. Nadie miraba
        // `failed`, así que una asistencia podía quedarse SIN sesión o SIN
        // inscripción —huérfana, y el CRM no la cuenta en el porcentaje— sin
        // que constara en ningún sitio.
        if (!is_object($setRelationshipResult)) {
            if ($this->lastError === '') {
                $this->lastError = 'set_relationship sin respuesta';
            }
            return false;
        }
        if (!empty($setRelationshipResult->failed)) {
            $this->lastError = 'set_relationship(' . $relationship . ') ha fallado en '
                . (int) $setRelationshipResult->failed . ' de ' . count((array) $relatedIds);
            error_log('[sticpa] ' . $this->lastError);
            return false;
        }
        if (isset($setRelationshipResult->created) && (int) $setRelationshipResult->created === 0
            && empty($setRelationshipResult->deleted)) {
            // Cero creadas y cero borradas: o ya estaba (inofensivo) o no ha
            // hecho nada. No es un fallo, pero se deja rastro por si el
            // diagnóstico lo necesita.
            error_log('[sticpa] set_relationship(' . $relationship . ') no ha creado nada (¿ya existía?)');
        }
        return $setRelationshipResult;
    }

    // Add or Update given record
    public function set_document_revision($note)
    {
        $set_entry_parameters = array(
            "session" => $this->session_id,
            "note" => $note,
        );
        $set_entry_result = $this->call("set_document_revision", $set_entry_parameters, $this->url);
        $recordID = $set_entry_result->id;
        return $recordID;
    }

    // Add or Update given record
    public function set_image($record_file_data)
    {
        $set_entry_parameters = array(
            "session" => $this->session_id,
            "image_data" => $record_file_data,
        );
        $set_entry_result = $this->call("set_image", $set_entry_parameters, $this->url);
        $result = $set_entry_result;
        return $result;
    }

    // Get given record
    public function get_image($image_data)
    {
        $set_entry_parameters = array(
            "session" => $this->session_id,
            "image_data" => $image_data,
        );
        $set_entry_result = $this->call("get_image", $set_entry_parameters, $this->url);
        return $set_entry_result;
    }

    // get user information
    public function getUserInformation($userId)
    {
        $get_entry_parameters = array(
            'session' => $this->session_id,
            'module_name' => $this->destinationModule,
            'id' => $userId,
            'select_fields' => '',
            'link_name_to_fields_array' => '',

        );
        $get_entry_result = $this->call("get_entry", $get_entry_parameters, $this->url);
        return $get_entry_result;
    }

    // Get user information by username
    public function getUserInformationByUsername($username)
    {
        $get_entry_list = array(
            'session' => $this->session_id,
            'module_name' => $this->destinationModule,
            'query' => "stic_pa_username_c = '" . self::quoteValue($username) . "'",
            'order_by' => '',
            'offset' => 0,
            'select_fields' => array('id', 'stic_pa_username_c', 'stic_pa_password_c', 'email1'),
            'max_results' => 0,
        );
        $get_entry_list_result = $this->call("get_entry_list", $get_entry_list, $this->url);
        $isUser = $get_entry_list_result->entry_list[0]->name_value_list->stic_pa_username_c->value;
        if ($isUser == $username) {
            return $get_entry_list_result;
        } else {
            return false;
        }
    }

    /*
     * `getUserExists()` y `getAllEmail()` vivían aquí y se han borrado
     * (10/09/2026): solo los usaba el handler de alta de usuarios, que también
     * se ha ido (ver inc/stic-action.php). `getAllEmail()` además se traía el
     * correo de TODOS los contactos del CRM en una llamada sin límite, para
     * comprobar si uno estaba repetido.
     */

    // Get logged user related records for a certain module
    /**
     * EL TOPE DE FILAS POR PÁGINA DEL CRM, APRENDIDO (no supuesto).
     *
     * SuiteCRM corta cada página en su `list_max_entries_per_page` (20 en esta
     * instancia) aunque se le pidan 200, y `get_relationships` no dice si
     * quedan más. Por eso el bucle de paginación pedía SIEMPRE una página más
     * para comprobarlo — y esa comprobación, que casi siempre vuelve vacía,
     * doblaba el coste de cada lista (≈350 ms de más cada vez).
     *
     * Ahora el tope se APRENDE: solo cuando una página de N filas va seguida de
     * otra que trae más, está demostrado que el CRM corta en N. Con eso
     * sabido, una página de MENOS de N filas es la última y no hace falta
     * preguntar. Si trae N justas, se sigue comprobando como siempre.
     *
     * Se guarda el tope MÁS BAJO visto, y caduca a las 12 h: si alguien baja
     * el tope en el CRM, lo peor que pasa es que durante ese rato una lista
     * muy larga llegue cortada, y después se vuelve a medir. (La regla de
     * PASAR-LISTA-ESTADO §3.5 —«nunca te fíes de una página corta»— sigue en
     * pie: aquí no se supone el tope, se ha visto.)
     */
    const PAGE_CAP_KEY = 'sticpa_crm_page_cap';
    const PAGE_CAP_TTL = 43200; // 12 h

    private static function knownPageCap()
    {
        $forced = self::intSetting('sticpa_crm_page_cap', 0);
        if ($forced > 0) {
            return $forced;
        }
        $cap = function_exists('get_transient') ? (int) get_transient(self::PAGE_CAP_KEY) : 0;
        return $cap > 0 ? $cap : 0;
    }

    /** Una página de $size filas fue seguida de más: el CRM corta en $size. */
    private static function learnPageCap($size)
    {
        $size = (int) $size;
        if ($size < 1 || !function_exists('set_transient')) {
            return;
        }
        $cap = function_exists('get_transient') ? (int) get_transient(self::PAGE_CAP_KEY) : 0;
        if ($cap < 1 || $size < $cap) {
            set_transient(self::PAGE_CAP_KEY, $size, self::PAGE_CAP_TTL);
        }
    }

    public function getRelatedElementsForLoggedUser($params)
    {
        // Lo de familias (inscripciones, compromisos, pagos) sale del middleware
        // por SQL cuando está encendido; si no contesta, sigue por la API.
        if (function_exists('sticpa_mw_related')) {
            $mw = sticpa_mw_related($this, $params);
            if (is_array($mw)) {
                return $mw;
            }
        }
        $get_relationship_params = array(
            'session' => $this->session_id,
            'module_name' => $params['module_name'],
            "module_id" => $params['module_id'],
            "link_field_name" => $params['link_field_name'],
            "related_module_query" => isset($params['related_module_query']) ? $params['related_module_query'] : '', //set here the filters for records to show
            "related_fields" => $params['related_fields'],
            "related_module_link_name_to_fields_array" => $params['related_module_link_name_to_fields_array'],
            "deleted" => $params['deleted'],
            "order_by" => $params['order_by'],
            "offset" => $params['offset'],
            "limit" => $params['limit'],
        );

        if ($params['offset'] < 0) {
            $get_relationship_params['offset'] = 0;
        }

        // Se pagina por lo mismo que en getRecordsModule(): `limit` a 0 deja que
        // el servidor ponga su tope y devuelva una parte, y aquí nadie se
        // enteraba. Si quien llama pide un límite concreto, se respeta.
        $pedido = (int) $params['limit'];
        if ($pedido > 0) {
            $get_entry_list_result = $this->call("get_relationships", $get_relationship_params, $this->url);
            return self::attachLinkList(
                $get_entry_list_result->entry_list ?? null,
                $get_entry_list_result->relationship_list ?? null
            );
        }

        $pagina = self::intSetting('sticpa_crm_page_size', 200);
        $techo = self::intSetting('sticpa_crm_max_rows', 5000);
        if ($pagina < 1) {
            $pagina = 200;
        }

        $todas = array();
        $vistos = array();
        $offset = max(0, (int) $get_relationship_params['offset']);
        $total = null;
        $prevCount = null; // filas de la página anterior (para aprender el tope)

        self::$walkIncomplete = false;
        while (true) {
            $get_relationship_params['offset'] = $offset;
            $get_relationship_params['limit'] = $pagina;
            $res = $this->call("get_relationships", $get_relationship_params, $this->url);
            if (self::$collecting) {
                break;   // recolecta: la primera página se ha apuntado y basta
            }
            // Una página que falla a mitad NO es el final: se reintenta una vez
            // y, si sigue fallando, se dice que el recorrido va a medias.
            if (self::respuestaFallida($res) && $offset > 0) {
                $res = $this->call("get_relationships", $get_relationship_params, $this->url);
            }
            if (self::respuestaFallida($res)) {
                self::$walkIncomplete = true;
                error_log('[sticpa] ' . $params['module_name'] . ':' . $params['link_field_name']
                    . ': página en ' . $offset . ' fallida; el resultado va incompleto.');
                break;
            }

            $entries = isset($res->entry_list) && is_array($res->entry_list) ? $res->entry_list : array();
            if (empty($entries)) {
                break;
            }

            $juntas = self::soloNuevas(
                self::attachLinkList(
                    $entries,
                    isset($res->relationship_list) ? $res->relationship_list : null
                ),
                $vistos
            );
            if (empty($juntas)) {
                break;   // la página no aporta nada: el servidor no avanza
            }
            $todas = array_merge($todas, $juntas);
            // La página anterior iba LLENA (le ha seguido esta con filas
            // nuevas): ese es el tope del CRM.
            if ($prevCount !== null) {
                self::learnPageCap($prevCount);
            }
            $prevCount = count($entries);

            if ($total === null && isset($res->total_count) && (int) $res->total_count > 0) {
                $total = (int) $res->total_count;   // -1 / 0: no se sabe (ver pedirOtraPagina)
            }
            $offset += count($entries);

            if (!self::pedirOtraPagina(count($entries), $pagina, $offset, $total)) {
                break;
            }
            if ($offset >= $techo) {
                error_log('[sticpa] ' . $params['module_name'] . ':' . $params['link_field_name']
                    . ': cortado en ' . $offset . ' filas (tope sticpa_crm_max_rows).');
                break;
            }
        }

        return $todas;
    }

    /**
     * Pega los enlaces anidados dentro de cada registro, como `->link_list`.
     *
     * POR QUÉ EXISTE ESTO. `get_relationships` de la API v4.1 NO devuelve los
     * enlaces dentro de cada registro: los devuelve en `relationship_list`, un
     * HERMANO de `entry_list` indexado en paralelo (mismo orden, misma
     * posición). Quien solo se queda con `entry_list` —que es lo que hacía este
     * método— tira a la basura todo lo que se pidió en
     * `related_module_link_name_to_fields_array`, y encima sin error: la llamada
     * responde 200 y los registros llegan, solo que pelados. El síntoma es una
     * lista vacía donde el CRM sí tiene datos.
     *
     * Se junta aquí, en el transporte, y no en cada pantalla, porque la forma
     * de la respuesta de la API es asunto de esta clase: quien la use encuentra
     * el enlace donde es natural buscarlo, en `$registro->link_list`.
     *
     * Es estática y pública para poder probarla sin sesión ni red.
     *
     * @param array|null $entryList        `entry_list` tal cual llega.
     * @param array|null $relationshipList `relationship_list` tal cual llega.
     * @return array|null El mismo `entry_list`, con `link_list` donde lo haya.
     */
    public static function attachLinkList($entryList, $relationshipList)
    {
        if (!is_array($entryList) || empty($relationshipList) || !is_array($relationshipList)) {
            return $entryList;
        }
        foreach ($entryList as $i => $record) {
            // Los registros son objetos, así que se modifican en su sitio. Se
            // exige que la posición exista: si las dos listas no vinieran
            // alineadas, colgarle a alguien los datos de otro sería peor que
            // no tener datos.
            if (!is_object($record) || !isset($relationshipList[$i]->link_list)) {
                continue;
            }
            $record->link_list = $relationshipList[$i]->link_list;
        }
        return $entryList;
    }

    // get record details from any module
    public function getRecordDetail($id, $moduleName, $fieldsToReturn = null)
    {
        // Las fichas de familias (un evento, una inscripción, un pago, un
        // compromiso), igual.
        if (function_exists('sticpa_mw_record_detail')) {
            $mw = sticpa_mw_record_detail($this, $id, $moduleName, $fieldsToReturn);
            if (is_object($mw)) {
                return $mw;
            }
        }
        $getEntry = array(
            'session' => $this->session_id,
            'module_name' => $moduleName,
            'id' => $id,
            'select_fields' => $fieldsToReturn,
            'link_name_to_fields_array' => null,
        );
        $getEntryResults = $this->call("get_entry", $getEntry, $this->url);
        return $getEntryResults;
    }

    
    // get document revision
    public function getDocumentRevision($id)
    {
        $getDocumentRevision = array(
            'session' => $this->session_id,
            'i' => $id,
        );
        $getDocumentRevisionResults = $this->call("get_document_revision", $getDocumentRevision, $this->url);
        return $getDocumentRevisionResults;
    }

    // Get all records from a module using a give query
    /**
     * Todos los registros de un módulo que cumplan la consulta. TODOS: pagina.
     *
     * ⚠️ `max_results = 0` NO ES «sin límite». Es un valor falsy, así que
     * SuiteCRM no lo aplica y cae en su `list_max_entries_per_page` (20 por
     * defecto). Esto pedía las 109 relaciones de una delegación y recibía las
     * 20 primeras, sin que nadie leyera `total_count` — que la API sí devuelve.
     * Los grupos cuya gente caía fuera de esa página salían con CERO
     * participantes, indistinguibles de un grupo vacío de verdad. Así se quedó
     * C1 sin participantes un sábado.
     *
     * Ahora se pide por páginas y se sigue pidiendo hasta traerlas todas. El
     * corte lo decide `total_count` cuando viene; si no viene, se para cuando
     * una página llega vacía. **No se para porque una página venga más corta de
     * lo pedido**: el servidor puede tener su propio tope y devolver 20 aunque
     * se le pidan 200, y ese era justo el fallo que había que evitar.
     */
    public function getRecordsModule($moduleName, $query = '', $fieldsToReturn = array('id', 'name'), $relationshipFields = null)
    {
        // Los eventos de la ventana (Eventos, el calendario) salen del middleware
        // cuando está encendido; si no contesta, siguen por la API.
        if (function_exists('sticpa_mw_events_window')) {
            $mw = sticpa_mw_events_window($this, $moduleName, $query, $fieldsToReturn, $relationshipFields);
            if (is_array($mw)) {
                return $mw;
            }
        }
        $pagina = self::intSetting('sticpa_crm_page_size', 200);
        $techo = self::intSetting('sticpa_crm_max_rows', 5000);
        if ($pagina < 1) {
            $pagina = 200;
        }

        $todas = array();
        $vistos = array();
        $offset = 0;
        $total = null;
        $prevCount = null; // filas de la página anterior (para aprender el tope)

        self::$walkIncomplete = false;
        while (true) {
            $getEntryList = array(
                'session' => $this->session_id,
                'module_name' => $moduleName,
                'query' => $query,
                'order_by' => '',
                'offset' => $offset,
                'select_fields' => $fieldsToReturn,
                'link_name_to_fields_array' => $this->parseRelationshipFields($relationshipFields),
                'deleted' => 0,
                'max_results' => $pagina,
            );
            $res = $this->call("get_entry_list", $getEntryList, $this->url);
            if (self::$collecting) {
                // En modo recolecta la primera «página» no existe: se ha
                // apuntado la consulta y se ha devuelto null. No hay que pedir más.
                break;
            }
            // Una página que falla a mitad NO es el final (16/10/2026): antes
            // se cortaba aquí en silencio y lo traído se cacheaba como si fuera
            // todo. Se reintenta una vez; si sigue mal, el recorrido va a medias.
            if (self::respuestaFallida($res) && $offset > 0) {
                $res = $this->call("get_entry_list", $getEntryList, $this->url);
            }
            if (self::respuestaFallida($res)) {
                self::$walkIncomplete = true;
                if ($offset > 0) {
                    error_log('[sticpa] ' . $moduleName . ': página en ' . $offset
                        . ' fallida; el resultado va incompleto.');
                }
                break;
            }

            $entries = isset($res->entry_list) && is_array($res->entry_list) ? $res->entry_list : array();
            if (empty($entries)) {
                break;   // sin filas: se acabó
            }

            // El aplanado empareja `entry_list` con `relationship_list` POR
            // POSICIÓN, así que se hace página a página: mezclar primero las
            // filas de varias páginas descolocaría los enlaces.
            $planas = self::flattenRelationshipFields(
                $entries,
                isset($res->relationship_list) ? $res->relationship_list : null,
                $relationshipFields
            );
            $planas = self::soloNuevas($planas, $vistos);
            if (empty($planas)) {
                break;   // la página no aporta nada: el servidor no avanza
            }
            $todas = array_merge($todas, $planas);
            if ($prevCount !== null) {
                self::learnPageCap($prevCount); // ver knownPageCap()
            }
            $prevCount = count($entries);

            if ($total === null && isset($res->total_count) && (int) $res->total_count > 0) {
                $total = (int) $res->total_count;   // -1 / 0: no se sabe (ver pedirOtraPagina)
            }
            $offset += count($entries);

            // Sin `total_count` fiable no hay forma de saber cuántas quedan: se
            // sigue mientras las páginas vengan llenas, y una corta para solo
            // si el total o el tope APRENDIDO del CRM (knownPageCap) lo dicen.
            if (!self::pedirOtraPagina(count($entries), $pagina, $offset, $total)) {
                break;
            }
            if ($offset >= $techo) {
                error_log('[sticpa] ' . $moduleName . ': cortado en ' . $offset
                    . ' filas (tope sticpa_crm_max_rows). Hay ' . ($total === null ? '¿?' : $total) . '.');
                break;
            }
        }

        return $todas;
    }

    /**
     * Mete cada enlace pedido en `name_value_list` como si fuera un campo más.
     *
     * DOS COSAS QUE ANTES ESTABAN MAL, y las dos daban datos silenciosamente
     * equivocados en vez de un error:
     *
     * 1. Se leía SIEMPRE `link_list[0]`, o sea el primer enlace, para todos los
     *    campos pedidos. Con dos relaciones («el grupo» y «la persona»), las dos
     *    recibían el valor de la misma. Ahora se busca el enlace POR NOMBRE.
     * 2. Se accedía a `relationship_list[$index]->link_list[0]->records[0]->…`
     *    sin comprobar nada. Un registro sin ese enlace —lo normal: es justo lo
     *    que se quiere detectar, «este participante no tiene grupo»— reventaba
     *    en avisos de PHP encadenados. Ahora esa ausencia es una cadena vacía,
     *    que es el dato correcto.
     *
     * @param array|null $entryList
     * @param array|null $relationshipList
     * @param array|null $relationshipFields  clave => array('relationshipName' => …)
     * @return array|null
     */
    public static function flattenRelationshipFields($entryList, $relationshipList, $relationshipFields)
    {
        if (!is_array($entryList) || !is_array($relationshipFields) || empty($relationshipFields)) {
            return $entryList;
        }

        foreach ($entryList as $index => $record) {
            if (!is_object($record) || !isset($record->name_value_list)) {
                continue;
            }
            $links = isset($relationshipList[$index]->link_list) && is_array($relationshipList[$index]->link_list)
                ? $relationshipList[$index]->link_list
                : array();

            $linkIndex = -1;
            foreach ($relationshipFields as $keyField => $spec) {
                $linkIndex++;
                // Se tolera tanto la forma documentada (array con
                // 'relationshipName') como que se pase el nombre del enlace a
                // pelo: antes, un string aquí era un TypeError fatal en PHP 8 y
                // se llevaba la página entera por delante.
                if (is_array($spec)) {
                    $linkName = isset($spec['relationshipName']) ? (string) $spec['relationshipName'] : '';
                } else {
                    $linkName = (string) $spec;
                }

                $found = self::firstLinked($links, $linkName, $linkIndex);
                $record->name_value_list->$keyField = (object) array(
                    'name' => $keyField,
                    'value' => $found['name'],
                );
                // Y el ID del registro enlazado, en `<campo>_id`. Hace falta
                // para INDEXAR por el enlace (agrupar relaciones por grupo, por
                // ejemplo): con el nombre solo, dos grupos que se llamen igual
                // son indistinguibles, y el nombre no sirve para navegar.
                $idKey = $keyField . '_id';
                $record->name_value_list->$idKey = (object) array(
                    'name' => $idKey,
                    'value' => $found['id'],
                );
                // Y el registro enlazado ENTERO en `<campo>_link`, con la misma
                // forma que el resto (`->campo->value`). Sin esto, quien quiera
                // un campo que no sea el nombre —los apellidos para ordenar, la
                // edad, el móvil— tendría que pedir el contacto otra vez.
                $linkKey = $keyField . '_link';
                $record->name_value_list->$linkKey = $found['record'];
            }
        }

        return $entryList;
    }

    /**
     * El primer registro del enlace que se llame $linkName: su id y su nombre.
     *
     * Devuelve los dos vacíos si el enlace no está o no trae registros — que es
     * un resultado legítimo, no un fallo: es justo lo que dice «este
     * participante no tiene grupo». Si el registro no trae `name`, el nombre se
     * compone con nombre y apellidos, que es lo que pasa con Contacts.
     *
     * @param int $linkIndex Posición del enlace en lo que se pidió, para cuando
     *                        la API no dice de qué enlace es cada bloque.
     * @return array{id: string, name: string, record: object|null}
     */
    private static function firstLinked($links, $linkName, $linkIndex = 0)
    {
        $empty = array('id' => '', 'name' => '', 'record' => null);

        // 1) Por NOMBRE, si la API lo dice. Es lo fiable.
        if ($linkName !== '') {
            foreach ($links as $link) {
                if (!is_object($link) || !isset($link->name) || (string) $link->name !== $linkName) {
                    continue;
                }
                $found = self::firstRecordOf($link);
                if ($found !== null) {
                    return $found;
                }
                return $empty;   // el enlace existe y esta vacio: eso es un dato
            }
        }

        // 2) Si NINGÚN bloque trae nombre, se va POR POSICIÓN: `link_list` llega
        //    en el mismo orden en que se pidieron los enlaces.
        //
        //    AQUÍ ESTABA EL FALLO QUE LO EXPLICA TODO. Antes se recorría la
        //    lista y se cogía el PRIMER bloque con registros — para todos los
        //    campos. Pidiendo dos enlaces («el grupo» y «la persona»), los dos
        //    recibían el primero: `grupo` se quedaba con el id de la persona,
        //    no coincidía con ningún grupo, y la consulta de UNA llamada se
        //    daba por fallida. De ahí que todo cayera a los respaldos de 1+N
        //    llamadas, y de ahí que la pantalla vaya lenta.
        $anyNamed = false;
        foreach ($links as $link) {
            if (is_object($link) && isset($link->name) && (string) $link->name !== '') {
                $anyNamed = true;
                break;
            }
        }
        if ($anyNamed) {
            return $empty;      // hay nombres y el nuestro no está: no es nuestro
        }

        $list = array_values(is_array($links) ? $links : array());
        if (!isset($list[$linkIndex]) || !is_object($list[$linkIndex])) {
            return $empty;
        }
        $found = self::firstRecordOf($list[$linkIndex]);
        return ($found !== null) ? $found : $empty;
    }

    /** El primer registro con datos de un bloque de enlace, o null. */
    private static function firstRecordOf($link)
    {
        if (!is_object($link) || empty($link->records) || !is_array($link->records)) {
            return null;
        }
        foreach ($link->records as $rec) {
            $lv = isset($rec->link_value) ? $rec->link_value : null;
            if (!$lv) {
                continue;
            }
            $id = isset($lv->id->value) ? trim((string) $lv->id->value) : '';
            $name = isset($lv->name->value) ? trim((string) $lv->name->value) : '';
            if ($name === '') {
                $first = isset($lv->first_name->value) ? trim((string) $lv->first_name->value) : '';
                $last = isset($lv->last_name->value) ? trim((string) $lv->last_name->value) : '';
                $name = trim($first . ' ' . $last);
            }
            if ($id !== '' || $name !== '') {
                return array('id' => $id, 'name' => $name, 'record' => $lv);
            }
        }
        return null;
    }

    // Portal login using the permanent access token (custom field ajmcm_pa_token_c).
    // $token must be pre-sanitized to [a-f0-9] by the caller.
    public function PortalLoginByToken($token, $module)
    {
        if ($module === 'Accounts') {
            $selectFields = array('id', 'name', 'stic_pa_username_c', 'assigned_user_id', 'email1', 'ajmcm_pa_token_c');
        } else {
            $selectFields = array('id', 'name', 'stic_pa_username_c', 'account_id', 'assigned_user_id', 'email1', 'ajmcm_pa_token_c');
        }
        $get_entry_list = array(
            'session' => $this->session_id,
            'module_name' => $module,
            'query' => "ajmcm_pa_token_c = '" . self::quoteValue($token) . "'",
            'order_by' => '',
            'offset' => 0,
            'select_fields' => $selectFields,
            'max_results' => 1,
            'deleted' => 0,
        );
        return $this->call("get_entry_list", $get_entry_list, $this->url);
    }

    // Search contacts/accounts by free text: full name (first + last together),
    // first name, last name or private-area username. Returns a list of matches
    // (for the admin search box). $term is sanitized here.
    public function searchContacts($term, $module, $maxResults = 25)
    {
        $term = str_replace(array("'", "\\"), '', trim($term));
        if ($term === '') {
            return array();
        }
        $like = '%' . $term . '%';

        if ($module === 'Accounts') {
            // Accounts only have a single "name" field.
            $query = "(accounts.name LIKE '{$like}' OR accounts_cstm.stic_pa_username_c LIKE '{$like}')";
        } else {
            // Contacts: match the full name (first + last together) as well as
            // each part on its own, plus the private-area username.
            $query = "("
                . "CONCAT(contacts.first_name, ' ', contacts.last_name) LIKE '{$like}' "
                . "OR contacts.last_name LIKE '{$like}' "
                . "OR contacts.first_name LIKE '{$like}' "
                . "OR contacts_cstm.stic_pa_username_c LIKE '{$like}')";
        }

        $get_entry_list = array(
            'session' => $this->session_id,
            'module_name' => $module,
            'query' => $query,
            'order_by' => '',
            'offset' => 0,
            'select_fields' => array('id', 'name', 'stic_pa_username_c', 'ajmcm_pa_token_c', 'email1'),
            'max_results' => (int) $maxResults,
            'deleted' => 0,
        );
        $result = $this->call("get_entry_list", $get_entry_list, $this->url);
        return $result->entry_list ?? array();
    }

    /**
     * TODAS las fichas que llevan ese correo (hasta `$max`).
     *
     * Una familia comparte buzón: la madre y sus hijos tienen el MISMO correo en
     * la ficha. Con `max_results = 1` y sin orden entraba la que el CRM devolviera
     * primero —siempre la misma, y a menudo la de una hija—, y desde ahí la madre
     * no podía pasar a la hermana (el selector de hijos solo existe en la ficha del
     * tutor). Quien llama decide qué hacer si hay varias (`sticpa_handle_send_access`).
     *
     * Devuelve [] si no hay nadie O si el CRM no contesta: mirar `$this->lastError`.
     * Ordenadas por nombre para que el resultado no dependa del orden del CRM.
     */
    public function getContactsByEmail($email, $module, $max = 8)
    {
        $table = strtolower($module); // contacts / accounts
        $email = str_replace(array("'", "\\"), '', $email);
        $query = "{$table}.id IN (SELECT eabr.bean_id FROM email_addr_bean_rel eabr "
            . "INNER JOIN email_addresses ea ON ea.id = eabr.email_address_id "
            . "WHERE eabr.bean_module = '{$module}' AND eabr.deleted = 0 "
            . "AND ea.deleted = 0 AND ea.email_address = '{$email}')";
        $get_entry_list = array(
            'session' => $this->session_id,
            'module_name' => $module,
            'query' => $query,
            'order_by' => '',
            'offset' => 0,
            'select_fields' => array('id', 'name', 'email1'),
            'max_results' => max(1, (int) $max),
            'deleted' => 0,
        );
        $result = $this->call("get_entry_list", $get_entry_list, $this->url);
        $lista = (isset($result->entry_list) && is_array($result->entry_list)) ? array_values(array_filter($result->entry_list)) : array();
        usort($lista, function ($a, $b) {
            return strcmp(
                (string) ($a->name_value_list->name->value ?? '') . (string) ($a->id ?? ''),
                (string) ($b->name_value_list->name->value ?? '') . (string) ($b->id ?? '')
            );
        });
        return $lista;
    }

    /**
     * Las fichas con esos ids (el «¿Quién eres?» solo conoce ids y necesita los
     * nombres para pintarlos). Los ids se limpian a lista blanca: la condición
     * viaja como SQL.
     */
    public function getContactsByIds($ids, $module)
    {
        $limpios = array();
        foreach ((array) $ids as $id) {
            $id = preg_replace('/[^A-Za-z0-9\-]/', '', (string) $id);
            if ($id !== '') {
                $limpios[] = "'" . $id . "'";
            }
        }
        if (!$limpios) {
            return array();
        }
        $table = strtolower($module);
        $get_entry_list = array(
            'session' => $this->session_id,
            'module_name' => $module,
            'query' => "({$table}.id IN (" . implode(',', array_slice($limpios, 0, 8)) . "))",
            'order_by' => '',
            'offset' => 0,
            'select_fields' => array('id', 'name'),
            'max_results' => 8,
            'deleted' => 0,
        );
        $result = $this->call("get_entry_list", $get_entry_list, $this->url);
        return (isset($result->entry_list) && is_array($result->entry_list)) ? array_values(array_filter($result->entry_list)) : array();
    }

    /**
     * Madre, padre o tutor/a VIGENTES de una persona (la ficha del familiar,
     * con su correo). Es lo que hace falta para un hijo sin correo propio: su
     * acceso se manda al buzón de quien lo lleva y se entra en la ficha de ESE
     * familiar, donde está el selector de hijos.
     *
     * El hijo va en el lado A de `stic_personal_environment` y el familiar en el
     * B (docs/comunica/CAMPOS.md). Las columnas de enlace son las de la base de
     * datos, comprobadas contra el CRM real el 20/12/2026.
     */
    public function getTutorsOfContact($childId, $tipos = array('father', 'mother', 'legal', 'carer'), $max = 4)
    {
        $childId = preg_replace('/[^A-Za-z0-9\-]/', '', (string) $childId);
        $comillas = array();
        foreach ((array) $tipos as $t) {
            $comillas[] = "'" . preg_replace('/[^a-z_]/', '', (string) $t) . "'";
        }
        if ($childId === '' || !$comillas) {
            return array();
        }
        $query = "(contacts.id IN (SELECT a.stic_personal_environment_contacts_1contacts_ida "
            . "FROM stic_personal_environment_contacts_1_c a "
            . "INNER JOIN stic_personal_environment pe ON pe.id = a.stic_perso369eonment_idb AND pe.deleted = 0 "
            . "INNER JOIN stic_personal_environment_contacts_c b ON b.stic_perso4499onment_idb = pe.id AND b.deleted = 0 "
            . "WHERE a.deleted = 0 AND b.stic_personal_environment_contactscontacts_ida = '{$childId}' "
            . "AND pe.relationship_type IN (" . implode(',', $comillas) . ") "
            . "AND (pe.end_date IS NULL OR pe.end_date >= CURDATE())))";
        $get_entry_list = array(
            'session' => $this->session_id,
            'module_name' => 'Contacts',
            'query' => $query,
            'order_by' => '',
            'offset' => 0,
            'select_fields' => array('id', 'name', 'email1'),
            'max_results' => max(1, (int) $max),
            'deleted' => 0,
        );
        $result = $this->call("get_entry_list", $get_entry_list, $this->url);
        $lista = (isset($result->entry_list) && is_array($result->entry_list)) ? array_values(array_filter($result->entry_list)) : array();
        usort($lista, function ($a, $b) {
            return strcmp((string) ($a->id ?? ''), (string) ($b->id ?? ''));
        });
        return $lista;
    }

    /**
     * Busca una persona por su NÚMERO DE DOCUMENTO (DNI/NIE).
     *
     * Es el salvavidas de quien no recuerda con qué correo se dio de alta: no
     * abre sesión ni enseña nada: solo sirve para saber a qué dirección hay que
     * mandarle el acceso (ver `sticpa_handle_send_access_dni`).
     *
     * Se mira `stic_identification_number_c` (el documento de la ficha) y, si
     * ahí no hay nada, `stic_pa_username_c`, que es el usuario del área privada
     * y en esta entidad ES el DNI («Tu usuario es tu DNI», dice el login).
     *
     * SEGURIDAD: `$document` se limpia ANTES de llegar aquí a solo letras y
     * dígitos (`sticpa_dni_normalize`), y aquí se vuelve a limpiar. Esta API
     * recibe la condición como SQL, así que un valor sin filtrar es una
     * inyección; el filtro es una lista blanca, no un escapado.
     */
    public function getContactByDocument($document, $module)
    {
        $document = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $document));
        if ($document === '') {
            return null;
        }
        // SIN prefijo de tabla, y no es un descuido: es exactamente la forma que
        // ya usa `getUserInformationByUsername()` —el login por contraseña— y
        // que por tanto sabemos que funciona en producción. El JOIN con la
        // tabla `_cstm` lo hace SuiteCRM porque `select_fields` pide campos
        // custom (abajo); sin eso, la condición apuntaría a una tabla que no
        // está en la consulta.
        //
        // No se ha podido comprobar por MCP: la herramienta `get_entry_list`
        // del MCP no admite SQL, solo filtros estructurados. Por eso se copia
        // una consulta que ya corre, en vez de inventar una.
        $query = "(stic_identification_number_c = '{$document}'"
            . " OR stic_pa_username_c = '{$document}')";
        $get_entry_list = array(
            'session' => $this->session_id,
            'module_name' => $module,
            'query' => $query,
            'order_by' => '',
            'offset' => 0,
            // Los DOS campos custom van en select_fields a propósito: SuiteCRM
            // solo hace el JOIN con `contacts_cstm` cuando la consulta pide
            // algún campo custom. Sin ellos, el WHERE de arriba se refiere a
            // una tabla que no está en la consulta y el CRM devuelve error.
            'select_fields' => array('id', 'name', 'email1', 'stic_identification_number_c', 'stic_pa_username_c'),
            'max_results' => 2,   // 2 para poder DETECTAR un duplicado, no para usarlo
            'deleted' => 0,
        );
        $result = $this->call("get_entry_list", $get_entry_list, $this->url);
        return (isset($result->entry_list[0]) && $result->entry_list[0] != null) ? $result->entry_list[0] : null;
    }

    protected function parseRelationshipFields($relationshipFields = array()) {
        $link_name_to_fields_array = array();
        if (is_array($relationshipFields)) {
            foreach ($relationshipFields as $relationshipField) {
                $link_name_to_fields_array[] = array(
                    'name' => $relationshipField['relationshipName'],
                    'value' => $relationshipField['fields']
                );
            }
        }
        return $link_name_to_fields_array;
    }

}
