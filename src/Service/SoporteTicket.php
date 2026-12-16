<?php

namespace App\Service;

use App\Entity\SoporteLog;
use App\Entity\Usuario;
use App\Repository\ConfiguracionRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Cliente de la api de soporte (api-soporte.codifica.cl), fachada REST sobre osTicket.
 *
 * Todos los metodos devuelven un arreglo con la misma forma:
 *   ['exito' => bool, 'datos' => array, 'mensaje' => string]
 * asi el controlador nunca tiene que atrapar excepciones de la libreria http.
 *
 * Cada llamado queda registrado en SoporteLog (tabla soporte_log) con lo que se
 * envio y lo que respondio, para poder hacer traza sin depender del panel de
 * osTicket ni de reproducir el problema en vivo.
 */
class SoporteTicket
{
    const RUTA_TICKETS = "/api/v1/tickets";
    const RUTA_CATALOGOS = "/api/v1/catalogos";

    //la api rechaza tamanos mayores a 200
    const TAMANO_PAGINA = 25;

    const TIMEOUT = 15;
    const CONNECT_TIMEOUT = 5;
    const TIMEOUT_CREAR = 60;
    const CONNECT_TIMEOUT_CREAR = 15;

    private $container;
    private $configuracionRepository;
    private $configuracion;

    //cache de catalogos para no repetir la llamada dentro de un mismo request
    private $catalogos = [];

    public function __construct(ContainerInterface $container, ConfiguracionRepository $configuracionRepository)
    {
        $this->container = $container;
        $this->configuracionRepository = $configuracionRepository;
    }

    private function getConfiguracion()
    {
        if($this->configuracion === null){
            $this->configuracion = $this->configuracionRepository->find(1);
        }

        return $this->configuracion;
    }

    /**
     * Crea un ticket a nombre del email indicado. Si el email no existe en osTicket,
     * la api crea el usuario con el nombre que se le pase.
     * $usuario es quien lo esta creando desde el crm, solo para el log de traza.
     */
    public function crearTicket($datos, ?Usuario $usuario = null)
    {
        //al crear, la api dispara otros procesos (correos, etc.) que pueden tardar mas
        //de lo normal, por eso se da mas margen que en el resto de los llamados
        return $this->request('POST', self::RUTA_TICKETS, [
            'json' => $datos,
            'timeout' => self::TIMEOUT_CREAR,
            'connect_timeout' => self::CONNECT_TIMEOUT_CREAR,
        ], $usuario);
    }

    /**
     * Tickets del usuario, del mas nuevo al mas antiguo.
     * $filtros acepta: estado (abiertos|cerrados|todos), desde, hasta (Y-m-d), pagina, tamano
     */
    public function listarTickets($email, $filtros = [], ?Usuario $usuario = null)
    {
        $query = [
            'email' => $email,
            'estado' => isset($filtros['estado']) && $filtros['estado'] != "" ? $filtros['estado'] : 'todos',
            'pagina' => isset($filtros['pagina']) && intval($filtros['pagina']) > 0 ? intval($filtros['pagina']) : 1,
            'tamano' => isset($filtros['tamano']) ? intval($filtros['tamano']) : self::TAMANO_PAGINA,
        ];
        if(isset($filtros['desde']) && $filtros['desde'] != ""){
            $query['desde'] = $filtros['desde'];
        }
        if(isset($filtros['hasta']) && $filtros['hasta'] != ""){
            $query['hasta'] = $filtros['hasta'];
        }

        return $this->request('GET', self::RUTA_TICKETS, ['query' => $query], $usuario);
    }

    /**
     * Cabecera del ticket mas el hilo de mensajes. No se piden las notas internas
     * de los agentes: no son visibles para el cliente en el portal.
     */
    public function detalleTicket($numero, ?Usuario $usuario = null)
    {
        return $this->request('GET', self::RUTA_TICKETS.'/'.rawurlencode($numero), [
            'query' => ['incluir_notas' => 'false','incluir_contenido'=>'true'],
        ], $usuario);
    }

    /**
     * Agrega un mensaje al hilo del ticket a nombre del email indicado.
     */
    public function responderTicket($numero, $email, $mensaje, $adjuntos = [], ?Usuario $usuario = null)
    {
        $datos = [
            'email' => $email,
            'mensaje' => $mensaje,
        ];
        if(count($adjuntos) > 0){
            $datos['adjuntos'] = $adjuntos;
        }

        return $this->request('POST', self::RUTA_TICKETS.'/'.rawurlencode($numero).'/mensajes', [
            'json' => $datos,
        ], $usuario);
    }

    /**
     * Catalogo de la api: temas, prioridades o estados. Los ids son configurables
     * en cada helpdesk, por eso se consultan en vez de hardcodearlos.
     */
    public function catalogo($tipo, ?Usuario $usuario = null)
    {
        if(!array_key_exists($tipo, $this->catalogos)){
            $this->catalogos[$tipo] = $this->request('GET', self::RUTA_CATALOGOS.'/'.$tipo, [], $usuario);
        }

        return $this->catalogos[$tipo];
    }

    /**
     * Igual que catalogo() pero devuelve directamente el listado, vacio si fallo.
     * Sirve para poblar los select del formulario sin cortar la pantalla.
     */
    public function catalogoItems($tipo, ?Usuario $usuario = null)
    {
        $respuesta = $this->catalogo($tipo, $usuario);

        return $respuesta['exito'] ? $respuesta['datos'] : [];
    }

    private function request($metodo, $ruta, $opciones = [], ?Usuario $usuario = null)
    {
        $configuracion = $this->getConfiguracion();
        $url = $configuracion ? $configuracion->getSoporteUrl() : null;
        $apiKey = $configuracion ? $configuracion->getSoporteApiKey() : null;

        if($url == null || trim($url) == "" || $apiKey == null || trim($apiKey) == ""){
            $mensaje = "Falta configurar la url y la api key del servicio de soporte.";
            $this->registrarLog($usuario, $metodo, $ruta, $opciones, null, $mensaje, false);

            return $this->error($mensaje);
        }

        try {
            $client = new \GuzzleHttp\Client();
            //http_errors en false: los 4xx/5xx traen el detalle en el cuerpo y
            //queremos mostrarlo, no que Guzzle lance una excepcion
            $response = $client->request($metodo, rtrim(trim($url), '/').$ruta, array_merge([
                'headers' => [
                    'X-API-Key' => $apiKey,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
                'timeout' => self::TIMEOUT,
                'connect_timeout' => self::CONNECT_TIMEOUT,
                'http_errors' => false,
            ], $opciones));

            $codigo = $response->getStatusCode();
            $cuerpoRespuesta = (string) $response->getBody();
            $datos = json_decode($cuerpoRespuesta, true);
            $exito = $codigo >= 200 && $codigo < 300;

            $this->registrarLog($usuario, $metodo, $ruta, $opciones, $codigo, $cuerpoRespuesta, $exito);

            if($exito){
                return [
                    'exito' => true,
                    'datos' => is_array($datos) ? $datos : [],
                    'mensaje' => "",
                ];
            }

            $mensaje = $this->extraerMensajeError($datos, $codigo);

            //403 es el caso mas comun al instalar: api key mala o ip no autorizada
            if($codigo == 403){
                $mensaje = $mensaje." (revisar la api key y que la ip del servidor este autorizada)";
            }

            return $this->error($mensaje);
        } catch (\Exception $e) {
            $this->registrarLog($usuario, $metodo, $ruta, $opciones, null, $e->getMessage(), false);

            $respuesta = $this->error("No se pudo conectar con el servicio de soporte: ".$e->getMessage());
            //curl error 28 = timeout. En un POST no se sabe si la api alcanzo a procesarlo,
            //asi que el llamador decide como avisarlo en vez de mostrar el error crudo
            $respuesta['timeout'] = strpos($e->getMessage(), 'cURL error 28') !== false;

            return $respuesta;
        }
    }

    /**
     * Extrae un mensaje legible del error de la api: usa "mensaje" si viene, o arma
     * uno con los "detail" de validacion (formato FastAPI, se usa en los 422).
     */
    private function extraerMensajeError($datos, $codigo)
    {
        if(is_array($datos) && isset($datos['mensaje'])){
            return $datos['mensaje'];
        }

        if(is_array($datos) && isset($datos['detail']) && is_array($datos['detail'])){
            $errores = [];
            foreach($datos['detail'] as $detalle){
                if(is_array($detalle) && isset($detalle['msg'])){
                    $errores[] = $detalle['msg'];
                }
            }
            if(count($errores) > 0){
                return implode(' ', $errores);
            }
        }

        return "El servicio de soporte respondio con el codigo ".$codigo;
    }

    /**
     * Deja registro en soporte_log de lo que se envio y lo que respondio, para poder
     * hacer traza sin depender del panel de osTicket. Los campos "contenido_base64"
     * (los del request al crear/responder un ticket, y los que trae detalleTicket()
     * con las imagenes de cada adjunto) se reemplazan por su tamaño antes de guardar:
     * si no, un ticket con varias imagenes puede superar el max_allowed_packet de
     * mysql y tumbar el EntityManager para el resto del request. La traza es solo
     * para depurar: si igual falla al guardar, no debe cortar la llamada real a la
     * api de soporte.
     */
    private function registrarLog(?Usuario $usuario, $metodo, $ruta, $opciones, $codigoHttp, $cuerpoRespuesta, $exito)
    {
        $cuerpoEnviado = null;
        if(isset($opciones['json'])){
            $cuerpoEnviado = $this->ocultarBase64Largo($opciones['json']);
        }elseif(isset($opciones['query'])){
            $cuerpoEnviado = $opciones['query'];
        }

        $datosRespuesta = json_decode($cuerpoRespuesta, true);
        $respuestaParaGuardar = is_array($datosRespuesta)
            ? json_encode($this->ocultarBase64Largo($datosRespuesta), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : $cuerpoRespuesta;

        $log = new SoporteLog();
        $log->setUsuario($usuario);
        $log->setFechaRegistro(new \DateTime(date("Y-m-d H:i:s")));
        $log->setMetodo($metodo);
        $log->setRuta($ruta);
        $log->setRequest($cuerpoEnviado !== null ? $this->truncar(json_encode($cuerpoEnviado, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) : null);
        $log->setResponse($this->truncar($respuestaParaGuardar));
        $log->setCodigoHttp($codigoHttp);
        $log->setExito($exito);

        $doctrine = $this->container->get('doctrine');

        try {
            $entityManager = $doctrine->getManager();
            if(!$entityManager->isOpen()){
                $doctrine->resetManager();
                $entityManager = $doctrine->getManager();
            }

            $entityManager->persist($log);
            $entityManager->flush();
        } catch (\Throwable $e) {
            $doctrine->resetManager();
        }
    }

    /**
     * Corta un texto largo para que no reviente el limite de paquete de mysql
     * (max_allowed_packet) ni infle la tabla de logs sin necesidad.
     */
    private function truncar($texto, $limite = 200000)
    {
        if($texto === null || strlen($texto) <= $limite){
            return $texto;
        }

        return substr($texto, 0, $limite).' ...(truncado, '.strlen($texto).' caracteres en total)';
    }

    /**
     * Recorre el array recursivamente y reemplaza cualquier "contenido_base64" largo
     * por su tamaño, sin importar en que nivel de anidamiento este (los adjuntos del
     * request salen en $datos['adjuntos'], pero los de la respuesta de detalleTicket()
     * vienen anidados en $datos['mensajes'][n]['adjuntos']).
     */
    private function ocultarBase64Largo($valor)
    {
        if(!is_array($valor)){
            return $valor;
        }

        foreach($valor as $clave => $item){
            if($clave === 'contenido_base64' && is_string($item) && strlen($item) > 200){
                $valor[$clave] = '(base64, ~'.strlen($item).' caracteres)';
            }else{
                $valor[$clave] = $this->ocultarBase64Largo($item);
            }
        }

        return $valor;
    }

    private function error($mensaje)
    {
        return [
            'exito' => false,
            'datos' => [],
            'mensaje' => $mensaje,
        ];
    }
}
