<?php

namespace App\Controller;

use App\Repository\EmpresaRepository;
use App\Repository\ModuloPerRepository;
use App\Service\SoporteTicket;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Tickets a la mesa de ayuda de Codifica (api-soporte.codifica.cl).
 *
 * No hay entidad local: la api de soporte es la fuente de verdad. Los tickets se
 * crean y consultan con el correo general de soporte de la empresa (empresa.soporte_correo),
 * el mismo para todos sus usuarios. Para saber quien lo creo, el mensaje lleva un
 * encabezado con el usuario y el correo (del usuario logueado) al cual responder.
 */
#[Route(path: '/soporte')]
class SoporteController extends AbstractController
{
    //limites de las imagenes que se insertan en el editor del mensaje (validados
    //tambien en el navegador, pero no hay que confiar solo en eso)
    const TAMANO_MAX_IMAGEN = 3 * 1024 * 1024;
    const TAMANO_MAX_TOTAL_ADJUNTOS = 10 * 1024 * 1024;

    const MENSAJE_SIN_CORREO = 'La empresa no tiene configurado el correo general de soporte. Solicite al administrador que lo configure en la mantención de empresas.';

    /**
     * Correo general de soporte de la empresa del usuario logueado, o null si no esta
     * configurado (o no es un correo valido).
     */
    private function correoEmpresa(EmpresaRepository $empresaRepository): ?string
    {
        $empresaId = $this->getUser()->getEmpresaActual();
        $empresa = $empresaId ? $empresaRepository->find($empresaId) : null;
        $correo = $empresa ? trim((string) $empresa->getSoporteCorreo()) : '';

        return filter_var($correo, FILTER_VALIDATE_EMAIL) !== false ? $correo : null;
    }

    /**
     * Encabezado que identifica quien creo el ticket o la respuesta, ya que el correo
     * del ticket es el general de la empresa y no distingue a los usuarios.
     */
    private function encabezadoUsuario($user): string
    {
        $esc = fn($t) => htmlspecialchars((string) $t, ENT_QUOTES, 'UTF-8');

        return '<p><strong>Usuario:</strong> '.$esc($user->getNombre()).' ('.$esc($user->getUsername()).')<br>'
            .'<strong>Responder a:</strong> '.$esc($user->getCorreo()).'</p><hr>';
    }

    #[Route(path: '/', name: 'soporte_index', methods: ['GET'])]
    public function index(Request $request, SoporteTicket $soporteTicket, ModuloPerRepository $moduloPerRepository, EmpresaRepository $empresaRepository): Response
    {
        $this->denyAccessUnlessGranted('view', 'soporte');
        $user = $this->getUser();
        $correoEmpresa = $this->correoEmpresa($empresaRepository);
        if($correoEmpresa === null){
            $this->addFlash('error', self::MENSAJE_SIN_CORREO);

            return $this->render('soporte/index.html.twig', [
                'pagina' => $this->nombrePagina($moduloPerRepository),
                'tickets' => [],
                'total' => 0,
                'paginaActual' => 1,
                'totalPaginas' => 1,
                'filtros' => ['estado' => 'Pendiente', 'desde' => '', 'hasta' => ''],
            ]);
        }

        $filtros = [
            'estado' => $request->query->get('estado', 'Pendiente'),
            'desde' => $request->query->get('desde', ''),
            'hasta' => $request->query->get('hasta', ''),
            'pagina' => $request->query->getInt('page', 1),
        ];

        $respuesta = $soporteTicket->listarTickets($correoEmpresa, $filtros, $user);

        $tickets = [];
        $total = 0;
        $tamano = SoporteTicket::TAMANO_PAGINA;
        if($respuesta['exito']){
            $tickets = isset($respuesta['datos']['tickets']) ? $respuesta['datos']['tickets'] : [];
            $total = isset($respuesta['datos']['total']) ? $respuesta['datos']['total'] : 0;
            $tamano = isset($respuesta['datos']['tamano']) ? $respuesta['datos']['tamano'] : $tamano;
        }else{
            $this->addFlash('error', $respuesta['mensaje']);
        }

        return $this->render('soporte/index.html.twig', [
            'pagina' => $this->nombrePagina($moduloPerRepository),
            'tickets' => $tickets,
            'total' => $total,
            'paginaActual' => $filtros['pagina'],
            'totalPaginas' => $tamano > 0 ? (int) ceil($total / $tamano) : 1,
            'filtros' => $filtros,
        ]);
    }

    /**
     * Se declara antes de la ruta con {numero} para que "new" no se interprete
     * como el numero de un ticket.
     */
    #[Route(path: '/new', name: 'soporte_new', methods: ['GET', 'POST'])]
    public function new(Request $request, SoporteTicket $soporteTicket, ModuloPerRepository $moduloPerRepository, EmpresaRepository $empresaRepository): Response
    {
        $this->denyAccessUnlessGranted('create', 'soporte');
        $user = $this->getUser();
        $correoEmpresa = $this->correoEmpresa($empresaRepository);
        if($correoEmpresa === null){
            $this->addFlash('error', self::MENSAJE_SIN_CORREO);

            return $this->redirectToRoute('soporte_index');
        }
        $prioridades = $soporteTicket->catalogoItems('prioridades', $user);

        //se conservan para repoblar el formulario si la creacion falla. La prioridad
        //no se le pide al usuario: siempre se crea en "Normal" (ver soporte/new.html.twig)
        $datos = [
            'asunto' => '',
            'mensaje' => '',
            'topic_id' => '',
            'prioridad_id' => $this->prioridadIdPorDefecto($prioridades),
        ];

        if($request->isMethod('POST')){
            $datos['asunto'] = trim($request->request->get('asunto', ''));
            //el mensaje llega como html armado por summernote, con las imagenes ya
            //reemplazadas por una marca de texto (ver templates/soporte/new.html.twig)
            $datos['mensaje'] = trim($request->request->get('mensaje_html', ''));
            $datos['topic_id'] = $request->request->get('topic_id', 13);
            $datos['prioridad_id'] = $request->request->get('prioridad_id', '');

            $adjuntos = json_decode($request->request->get('adjuntos_json', '[]'), true);
            if(!is_array($adjuntos)){
                $adjuntos = [];
            }

            $errorAdjuntos = $this->validarAdjuntos($adjuntos);

            if($datos['asunto'] == "" || $datos['mensaje'] == ""){
                $this->addFlash('error', 'El asunto y el mensaje son obligatorios.');
            }elseif($errorAdjuntos !== null){
                $this->addFlash('error', $errorAdjuntos);
            }else{
                $envio = [
                    'email' => $correoEmpresa,
                    'nombre' => $user->getNombre(),
                    'asunto' => $datos['asunto'],
                    //osTicket solo interpreta el mensaje como html si viene en formato
                    //RFC2397 con charset explicito; sin eso guarda las etiquetas literales
                    //o corrompe los acentos (ver Format::parseRfc2397 en osTicket)
                    'mensaje' => 'data:text/html;charset=utf-8,'.$this->encabezadoUsuario($user).$datos['mensaje'],
                    'reply_to' => $user->getCorreo(),
                ];
                if($user->getTelefono() != null && $user->getTelefono() != ""){
                    $envio['telefono'] = $user->getTelefono();
                }
                if($datos['topic_id'] != ""){
                    $envio['topic_id'] = intval($datos['topic_id']);
                }
                if($datos['prioridad_id'] != ""){
                    $envio['prioridad_id'] = intval($datos['prioridad_id']);
                }
                if(count($adjuntos) > 0){
                    $envio['adjuntos'] = $adjuntos;
                }

                $respuesta = $soporteTicket->crearTicket($envio, $user);
                if($respuesta['exito']){
                    $numero = isset($respuesta['datos']['numero']) ? $respuesta['datos']['numero'] : '';
                    $origen = isset($respuesta['datos']['origen']) ? $respuesta['datos']['origen'] : 'nativa';

                    //si la api nativa de osTicket no respondio, el servicio crea el ticket
                    //directo por sql como respaldo: en ese modo no aplica formato html, no
                    //guarda los adjuntos y no envia notificaciones. Hay que avisarlo en vez
                    //de decir "creado correctamente" como si nada.
                    if($origen === 'fallback_sql'){
                        $aviso = isset($respuesta['datos']['mensaje']) ? $respuesta['datos']['mensaje'] : '';
                        $this->addFlash('error', 'Ticket N° '.$numero.' creado, pero en modo degradado (sin formato ni adjuntos): '.$aviso.' Informe a soporte técnico para revisar la conexión con osTicket.');
                    }else{
                        $this->addFlash('success', 'Ticket N° '.$numero.' creado correctamente.');
                    }

                    return $this->redirectToRoute('soporte_show', ['numero' => $numero]);
                }

                //timeout: el ticket pudo haberse creado igual (la api sigue procesando
                //correos y otros procesos), no mostrar el error y mandar al listado
                if(!empty($respuesta['timeout'])){
                    $this->addFlash('warning', 'La operación demoró más de lo normal. Revise sus tickets para verificar si el ticket se creó correctamente antes de volver a intentarlo.');

                    return $this->redirectToRoute('soporte_index');
                }

                $this->addFlash('error', $respuesta['mensaje']);
            }
        }

        return $this->render('soporte/new.html.twig', [
            'pagina' => $this->nombrePagina($moduloPerRepository),
            'datos' => $datos,
            'correo' => $correoEmpresa,
            'correoRespuesta' => $user->getCorreo(),
            'temas' => $soporteTicket->catalogoItems('temas', $user),
        ]);
    }

    /**
     * Id de la prioridad "Normal" del catalogo. Si no existe o el catalogo no cargo
     * queda vacio: el ticket se crea sin prioridad_id y la api usa la que tenga
     * configurada por defecto.
     */
    private function prioridadIdPorDefecto($prioridades)
    {
        foreach($prioridades as $prioridad){
            if(isset($prioridad['nombre']) && strcasecmp(trim($prioridad['nombre']), 'Normal') === 0){
                return isset($prioridad['id']) ? $prioridad['id'] : '';
            }
        }

        return '';
    }

    #[Route(path: '/{numero}', name: 'soporte_show', methods: ['GET'], requirements: ['numero' => '\d+'])]
    public function show($numero, SoporteTicket $soporteTicket, ModuloPerRepository $moduloPerRepository, EmpresaRepository $empresaRepository): Response
    {
        $this->denyAccessUnlessGranted('view', 'soporte');
        $user = $this->getUser();
        $correoEmpresa = $this->correoEmpresa($empresaRepository);
        if($correoEmpresa === null){
            $this->addFlash('error', self::MENSAJE_SIN_CORREO);

            return $this->redirectToRoute('soporte_index');
        }

        $respuesta = $soporteTicket->detalleTicket($numero, $user);
        if(!$respuesta['exito']){
            $this->addFlash('error', $respuesta['mensaje']);

            return $this->redirectToRoute('soporte_index');
        }

        $ticket = $respuesta['datos'];
        if(!empty($ticket['mensajes']) && is_array($ticket['mensajes'])){
            $this->reemplazarImagenesCid($ticket['mensajes']);
        }

        //la api no filtra el detalle por dueño: el control de quien puede verlo va aca
        $correoTicket = isset($ticket['usuario']['email']) ? $ticket['usuario']['email'] : null;
        if($correoTicket === null || strcasecmp($correoTicket, $correoEmpresa) !== 0){
            $this->addFlash('error', 'El ticket N° '.$numero.' no está asociado a su empresa.');

            return $this->redirectToRoute('soporte_index');
        }

        return $this->render('soporte/show.html.twig', [
            'pagina' => $this->nombrePagina($moduloPerRepository),
            'ticket' => $ticket,
        ]);
    }

    #[Route(path: '/{numero}/responder', name: 'soporte_responder', methods: ['POST'], requirements: ['numero' => '\d+'])]
    public function responder($numero, Request $request, SoporteTicket $soporteTicket, EmpresaRepository $empresaRepository): Response
    {
        $this->denyAccessUnlessGranted('create', 'soporte');
        $user = $this->getUser();
        $correoEmpresa = $this->correoEmpresa($empresaRepository);
        if($correoEmpresa === null){
            $this->addFlash('error', self::MENSAJE_SIN_CORREO);

            return $this->redirectToRoute('soporte_show', ['numero' => $numero]);
        }

        $mensajeHtml = trim($request->request->get('mensaje_html', ''));

        $adjuntos = json_decode($request->request->get('adjuntos_json', '[]'), true);
        if(!is_array($adjuntos)){
            $adjuntos = [];
        }
        $errorAdjuntos = $this->validarAdjuntos($adjuntos);

        if($mensajeHtml == ''){
            $this->addFlash('error', 'El mensaje no puede estar vacío.');

            return $this->redirectToRoute('soporte_show', ['numero' => $numero]);
        }
        if($errorAdjuntos !== null){
            $this->addFlash('error', $errorAdjuntos);

            return $this->redirectToRoute('soporte_show', ['numero' => $numero]);
        }

        //mismo formato RFC2397 que crearTicket: sin el charset explicito osTicket guarda
        //las etiquetas html literales o corrompe los acentos (ver Format::parseRfc2397 en osTicket)
        $mensaje = 'data:text/html;charset=utf-8,'.$this->encabezadoUsuario($user).$mensajeHtml;

        $respuesta = $soporteTicket->responderTicket($numero, $correoEmpresa, $mensaje, $adjuntos, $user);
        if($respuesta['exito']){
            $this->addFlash('success', 'Respuesta enviada correctamente.');
        }else{
            $this->addFlash('error', $respuesta['mensaje']);
        }

        return $this->redirectToRoute('soporte_show', ['numero' => $numero]);
    }

    /**
     * Revalida en servidor los limites de tamaño de las imagenes que ya se validaron
     * en el navegador (ver templates/soporte/new.html.twig): no hay que confiar solo
     * en el JS, alguien podria mandar el POST directo saltandose esa validacion.
     * Devuelve null si esta todo bien, o el mensaje de error a mostrar.
     */
    private function validarAdjuntos($adjuntos)
    {
        $totalBytes = 0;
        foreach($adjuntos as $adjunto){
            if(!isset($adjunto['contenido_base64']) || !isset($adjunto['nombre']) || !isset($adjunto['tipo_mime'])){
                return 'Uno de los adjuntos llegó incompleto. Intente nuevamente.';
            }

            //solo imagenes o pdf; el pdf se verifica por su firma, no solo por el mime declarado
            $mime = strtolower($adjunto['tipo_mime']);
            if($mime === 'application/pdf'){
                $inicio = base64_decode(substr($adjunto['contenido_base64'], 0, 16), true);
                if($inicio === false || strpos($inicio, '%PDF') !== 0){
                    return 'El archivo "'.$adjunto['nombre'].'" no es un PDF válido.';
                }
            }elseif(strpos($mime, 'image/') !== 0){
                return 'El archivo "'.$adjunto['nombre'].'" no es una imagen ni un PDF.';
            }

            $bytes = strlen($adjunto['contenido_base64']) * 0.75;
            if($bytes > self::TAMANO_MAX_IMAGEN){
                return 'El archivo "'.$adjunto['nombre'].'" supera el límite de 3 MB por archivo.';
            }

            $totalBytes += $bytes;
            if($totalBytes > self::TAMANO_MAX_TOTAL_ADJUNTOS){
                return 'El total de archivos adjuntos supera el límite de 10 MB.';
            }
        }

        return null;
    }

    /**
     * El cuerpo html de mensajes y respuestas referencia las imagenes incrustadas
     * como <img src="cid:XXXX">: el cid solo tiene sentido dentro del correo original,
     * el navegador no puede resolverlo. Se reemplaza cada referencia cid: por el
     * data URI del adjunto que comparte ese mismo cid para que la imagen se muestre.
     * Los adjuntos que son imagen pero no vienen con cid (no estan referenciados en el
     * cuerpo) se dejan en $mensaje['adjuntos_imagenes'] para mostrarlos aparte.
     */
    private function reemplazarImagenesCid(array &$mensajes)
    {
        foreach($mensajes as &$mensaje){
            $mensaje['adjuntos_imagenes'] = [];
            if(empty($mensaje['adjuntos'])){
                continue;
            }

            //la api puede devolver un solo adjunto como objeto o varios como lista
            $adjuntos = $mensaje['adjuntos'];
            if(isset($adjuntos['cid']) || isset($adjuntos['contenido_base64'])){
                $adjuntos = [$adjuntos];
            }

            $dataUriPorCid = [];
            foreach($adjuntos as $adjunto){
                if(empty($adjunto['contenido_base64'])){
                    continue;
                }

                $mime = $this->mimeAdjunto($adjunto['contenido_base64'], isset($adjunto['tipo_mime']) ? $adjunto['tipo_mime'] : null);
                $dataUri = 'data:'.$mime.';base64,'.$adjunto['contenido_base64'];

                if(!empty($adjunto['cid'])){
                    //algunos editores guardan el src en minusculas: se compara sin
                    //distinguir mayusculas para no depender de que coincida el case exacto
                    $cid = strtolower(trim($adjunto['cid'], "<> \t\n\r\0\x0B"));
                    $dataUriPorCid[$cid] = $dataUri;
                    continue;
                }

                //sin cid no hay como referenciarlo en el cuerpo: se muestra aparte
                if(strpos($mime, 'image/') === 0){
                    $mensaje['adjuntos_imagenes'][] = [
                        'nombre' => isset($adjunto['nombre']) ? $adjunto['nombre'] : '',
                        'data_uri' => $dataUri,
                    ];
                }
            }

            if(count($dataUriPorCid) > 0 && !empty($mensaje['cuerpo'])){
                $mensaje['cuerpo'] = preg_replace_callback(
                    '/(src\s*=\s*["\'])cid:([^"\']+)(["\'])/i',
                    function($coincidencia) use ($dataUriPorCid) {
                        $cid = strtolower(trim($coincidencia[2], "<> \t\n\r\0\x0B"));

                        return isset($dataUriPorCid[$cid]) ? $coincidencia[1].$dataUriPorCid[$cid].$coincidencia[3] : $coincidencia[0];
                    },
                    $mensaje['cuerpo']
                );
            }
        }
        unset($mensaje);
    }

    /**
     * Tipo mime del adjunto. Si la api no lo informo, se detecta a partir de los
     * bytes decodificados.
     */
    private function mimeAdjunto($contenidoBase64, $mimeInformado)
    {
        if(!empty($mimeInformado)){
            return $mimeInformado;
        }

        $binario = base64_decode($contenidoBase64, true);
        if($binario !== false){
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detectado = $finfo->buffer($binario);
            if($detectado){
                return $detectado;
            }
        }

        return 'application/octet-stream';
    }

    /**
     * Nombre del modulo para el titulo. Si todavia no se sincronizo el modulo_per
     * de la empresa se cae a un nombre por defecto en vez de reventar la pantalla.
     */
    private function nombrePagina(ModuloPerRepository $moduloPerRepository)
    {
        $moduloPer = $moduloPerRepository->findOneByName('soporte', $this->getUser()->getEmpresaActual());

        return $moduloPer ? $moduloPer->getNombre() : 'Soporte';
    }
}
