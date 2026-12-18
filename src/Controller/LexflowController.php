<?php

namespace App\Controller;

use App\Entity\Empresa;
use App\Repository\CausaRepository;
use App\Repository\EmpresaRepository;
use App\Service\EdApiClient;
use App\Service\PjudApiClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Integración Lexflow: consulta (solo lectura) de Estado Diario, Movimientos y
 * Audiencias expuestos por la API edapi.temposoft.cl.
 */
#[Route('/lexflow')]
class LexflowController extends AbstractController
{
    private const TABS_ESTADO = ['no-leidos' => 'No Leídos', 'leidos' => 'Resueltos', 'pendientes' => 'Pendientes'];
    private const TIPOS_CORTE = ['' => 'Todas', 'suprema' => 'Corte Suprema', 'apelaciones' => 'Corte de Apelaciones'];
    private const VIGENCIAS = ['vigentes' => 'Vigentes', 'finalizadas' => 'No vigentes'];
    // Mis causas agrega "Todos" (sin filtrar por vigencia) y es el valor por defecto.
    private const VIGENCIAS_CAUSAS = ['todas' => 'Todos'] + self::VIGENCIAS;

    public function __construct(
        private readonly EdApiClient $api,
        private readonly PjudApiClient $pjud,
        private readonly EmpresaRepository $empresas,
        private readonly CausaRepository $causas,
        private readonly \Psr\Log\LoggerInterface $logger,
    ) {
    }

    /** Apunta el cliente a las credenciales de la empresa del usuario. */
    private function usarEmpresa(): Empresa
    {
        $empresa = $this->empresas->find($this->getUser()->getEmpresaActual());
        if (!$empresa?->isLexflowHabilitado()) {
            throw $this->createAccessDeniedException('Lexflow no está habilitado para esta empresa');
        }
        $this->api->paraEmpresa($empresa);
        return $empresa;
    }

    // ───────────────────────── Estado diario ─────────────────────────

    #[Route('/estado-diario', name: 'ed_estado_diario_index', methods: ['GET'])]
    public function estadoDiario(Request $request): Response
    {
        $this->denyAccessUnlessGranted('view','ed_estado_diario');
        $empresa = $this->usarEmpresa();
        $tab = $request->query->get('tab') === 'cortes' ? 'cortes' : 'materias';
        // Por defecto "Fecha desde" = ayer; si el usuario la vacía explícitamente (llega como ''), se respeta.
        if ($tab === 'materias' && !$request->query->has('fecha_desde')) {
            $request->query->set('fecha_desde', date('Y-m-d', strtotime('-1 day')));
        }
        $page = max(1, $request->query->getInt('page', 1));
        $error = null;
        $datos = ['total' => 0, 'total_pages' => 1, 'page' => 1];
        $jurisdicciones = [];
        $filtros = [];
        $conteos = [];
        $estado = array_key_exists((string) $request->query->get('estado'), self::TABS_ESTADO)
            ? $request->query->get('estado') : 'no-leidos';

        try {
            if ($tab === 'cortes') {
                $filtros = $this->filtros($request, ['busqueda', 'tipo', 'corte']);
                $restriccion = $this->rolesCortes($empresa);
                if ($restriccion !== []) {
                    $datos = $this->api->consultar('estado-diario/cortes', $filtros + ($restriccion ?? []) + ['page' => $page, 'limit' => 50]);
                }
            } else {
                $filtros = $this->filtros($request, ['jurisdiccion', 'fecha_desde', 'fecha_hasta', 'rut']);
                $jurisdicciones = $this->api->get('jurisdicciones', ['excluir_corte' => 'true'])['jurisdicciones'] ?? [];
                // "Solo causas del CRM": se envían los roles a edapi; sin roles no se consulta (edapi devolvería todo).
                $roles = $this->rolesCrm($empresa);
                if ($roles === '') {
                    $conteos = array_fill_keys(array_keys(self::TABS_ESTADO), 0);
                } else {
                    $consulta = $filtros + ($roles !== null ? ['roles' => $roles] : []);
                    $datos = $this->api->consultar('estado-diario/' . $estado, $consulta + ['page' => $page, 'limit' => 20]);
                    foreach (array_keys(self::TABS_ESTADO) as $t) {
                        $conteos[$t] = $t === $estado
                            ? ($datos['total'] ?? 0)
                            : ($this->api->consultar('estado-diario/' . $t, $consulta + ['page' => 1, 'limit' => 1])['total'] ?? 0);
                    }
                }
            }
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }

        // Botón "Detalle PJUD": solo para filas que calzan con una Causa del CRM de materia soportada.
        // El `pjud_habilitado` de cada fila (Lexflow) manda sobre la configuración de la Empresa: true muestra el botón, false lo oculta.
        $this->aplicarFlagPjud($datos, 'movimientos');
        $this->aplicarFlagPjud($datos, 'cortes');
        $pjudEmpresa = $this->pjud->paraEmpresa($empresa)->configurado();
        $pjudInfo = ['configurado' => $pjudEmpresa || $this->algunaHabilitada($datos['movimientos'] ?? []) || $this->algunaHabilitada($datos['cortes'] ?? []), 'crm' => 0, 'coinciden' => 0, 'externas' => 0, 'sin_soporte' => 0];
        if ($tab === 'cortes' && $pjudInfo['configurado'] && !empty($datos['cortes'])) {
            $this->botonesCortes($empresa, $datos['cortes'], $pjudEmpresa);
        }
        if ($tab === 'materias' && $pjudInfo['configurado'] && !empty($datos['movimientos'])) {
            $mapa = $this->causas->mapaPorRol($empresa->getId());
            $pjudInfo['crm'] = count($mapa);
            foreach ($datos['movimientos'] as &$fila) {
                if (!$this->botonPjudVisible($fila, $pjudEmpresa)) {
                    continue;
                }
                $causa = $mapa[CausaRepository::claveRol((string) ($fila['rol'] ?? ''), (string) ($fila['tribunal'] ?? ''))] ?? null;
                if ($causa && PjudController::competencia($causa['materia'])) {
                    $fila['crm_causa_id'] = $causa['id'];
                    $pjudInfo['coinciden']++;
                } elseif ($token = PjudController::tokenExterno($fila)) {
                    // No está en el CRM: el detalle se consulta con las credenciales del usuario del sistema.
                    $fila['pjud_token'] = $token;
                    $pjudInfo['externas']++;
                } else {
                    $pjudInfo['sin_soporte']++;
                }
            }
            unset($fila);
            $this->estadosPjud($empresa, $datos['movimientos']);
        }

        return $this->render('lexflow/estado_diario.html.twig', [
            'tab' => $tab,
            'estado' => $estado,
            'tabs_estado' => self::TABS_ESTADO,
            'tipos_corte' => self::TIPOS_CORTE,
            'conteos' => $conteos,
            'pjud_info' => $pjudInfo,
            'datos' => $datos,
            'jurisdicciones' => $jurisdicciones,
            'filtros' => $filtros,
            'error' => $error,
            'chips' => $this->chips($request, $filtros, $jurisdicciones),
        ]);
    }

    #[Route('/estado-diario/{id}/leido', name: 'ed_estado_diario_leido', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function marcarLeido(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('edit','ed_estado_diario');
        return $this->cambiarLectura($id, $request, 'leido', 'Registro marcado como leído');
    }

    #[Route('/estado-diario/{id}/no-leido', name: 'ed_estado_diario_no_leido', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function marcarNoLeido(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('edit','ed_estado_diario');
        return $this->cambiarLectura($id, $request, 'no-leido', 'Registro marcado como no leído');
    }

    /** Marca el registro como pendiente y agenda el recordatorio (mismo popup que Estado Diario de Lexflow). */
    #[Route('/estado-diario/{id}/pendiente', name: 'ed_estado_diario_pendiente', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function marcarPendiente(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('edit', 'ed_estado_diario');
        $volver = $this->redirectToRoute('ed_estado_diario_index', $request->request->all('query'));
        if (!$this->isCsrfTokenValid('ed_pendiente' . $id, (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token inválido, intente nuevamente');
            return $volver;
        }

        $nivel = (string) $request->request->get('nivel');
        $detalle = trim((string) $request->request->get('detalle'));
        $fecha = (string) $request->request->get('fecha');
        if (!in_array($nivel, ['bajo', 'medio', 'alto'], true) || $detalle === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
            $this->addFlash('error', 'Complete el nivel, el detalle y la fecha del recordatorio');
            return $volver;
        }

        $payload = [
            'nivel' => $nivel,
            'username' => $this->getUser()->getUsername(),
            'mensaje' => $detalle,
            'fecha_hora' => $fecha . ' 00:00:00',
        ];
        // El WhatsApp solo existe en los pendientes de nivel alto (lo exige la API).
        if ($nivel === 'alto' && $request->request->getBoolean('notificar_whatsapp')) {
            $telefono = trim((string) $request->request->get('whatsapp_telefono'));
            $hora = (string) $request->request->get('whatsapp_hora');
            if ($telefono === '' || !preg_match('/^\d{2}:\d{2}$/', $hora)) {
                $this->addFlash('error', 'Para notificar por WhatsApp indique teléfono y hora de envío');
                return $volver;
            }
            $payload += [
                'notificar_whatsapp' => true,
                'whatsapp_telefono' => $telefono,
                'fecha_hora_whatsapp' => $fecha . ' ' . $hora . ':00',
            ];
        }

        $this->usarEmpresa();
        try {
            $this->api->post('estado-diario/' . $id . '/pendiente', $payload);
            $this->addFlash('success', 'Registro marcado como pendiente');
        } catch (\RuntimeException $e) {
            $this->addFlash('error', $e->getMessage());
        }
        return $volver;
    }

    private function cambiarLectura(int $id, Request $request, string $accion, string $mensaje): Response
    {
        $volver = $this->redirectToRoute('ed_estado_diario_index', $request->request->all('query'));
        if (!$this->isCsrfTokenValid('ed_' . $accion . $id, (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token inválido, intente nuevamente');
            return $volver;
        }
        $this->usarEmpresa();
        try {
            $this->api->post('estado-diario/' . $id . '/' . $accion);
            $this->addFlash('success', $mensaje);
        } catch (\RuntimeException $e) {
            $this->addFlash('error', $e->getMessage());
        }
        return $volver;
    }

    // ───────────────────────── Movimientos ─────────────────────────

    #[Route('/movimientos', name: 'ed_movimientos_index', methods: ['GET'])]
    public function movimientos(Request $request): Response
    {
        $this->denyAccessUnlessGranted('view','ed_movimientos');
        $empresa = $this->usarEmpresa();
        $tab = $request->query->get('tab') === 'cortes' ? 'cortes' : 'materias';
        $page = max(1, $request->query->getInt('page', 1));
        $vigencia = array_key_exists((string) $request->query->get('vigencia'), self::VIGENCIAS)
            ? $request->query->get('vigencia') : 'vigentes';
        $error = null;
        $datos = ['total' => 0, 'total_pages' => 1, 'page' => 1];
        $resumen = ['total' => 0, 'por_materia' => [], 'estados_causa' => []];
        $materia = $request->query->get('materia');
        $filtros = [];

        try {
            if ($tab === 'cortes') {
                $filtros = $this->filtros($request, ['busqueda', 'tipo', 'corte']);
                $datos = $this->api->consultar('movimientos/cortes', $filtros + ['vigencia' => $vigencia, 'page' => $page, 'limit' => 50]);
            } else {
                $filtros = $this->filtros($request, ['busqueda', 'estado_causa', 'tribunal']);
                $roles = $this->rolesCrm($empresa);
                if ($roles !== '') {
                    $consulta = $filtros + ($roles !== null ? ['roles' => $roles] : []);
                    $datos = $this->api->consultar('movimientos', $consulta + [
                        'materia' => $materia, 'vigencia' => $vigencia, 'page' => $page, 'limit' => 20,
                    ]);
                    $resumen = $this->api->consultar('movimientos/resumen', $consulta);
                }
            }
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }

        return $this->render('lexflow/movimientos.html.twig', [
            'tab' => $tab,
            'vigencia' => $vigencia,
            'vigencias' => self::VIGENCIAS,
            'tipos_corte' => self::TIPOS_CORTE,
            'materia' => $materia,
            'resumen' => $resumen,
            'datos' => $datos,
            'filtros' => $filtros,
            'error' => $error,
            'chips' => $this->chips($request, $filtros + ($vigencia === 'finalizadas' ? ['vigencia' => 'No vigentes'] : [])),
        ]);
    }

    // ───────────────────────── Mis causas ─────────────────────────

    #[Route('/causas', name: 'ed_causas_index', methods: ['GET'])]
    public function causasLexflow(Request $request): Response
    {
        $this->denyAccessUnlessGranted('view', 'ed_causas');
        $empresa = $this->usarEmpresa();
        $page = max(1, $request->query->getInt('page', 1));
        $vigencia = array_key_exists((string) $request->query->get('vigencia'), self::VIGENCIAS_CAUSAS)
            ? $request->query->get('vigencia') : 'todas';
        // "Todos" = vigencia vacía en edapi (si se omite, asume vigentes).
        $vigenciaApi = $vigencia === 'todas' ? '' : $vigencia;
        $materia = $request->query->get('materia');
        $tab = $request->query->get('tab') === 'cortes' ? 'cortes' : 'materias';
        $filtros = $tab === 'cortes'
            ? $this->filtros($request, ['busqueda', 'tipo', 'corte'])
            : $this->filtros($request, ['busqueda', 'estado_causa', 'tribunal', 'sin_actividad_meses', 'con_audiencia_dias', 'orden']);
        $error = null;
        $datos = ['total' => 0, 'total_pages' => 1, 'page' => 1, 'causas' => []];
        $resumen = ['total' => 0, 'por_materia' => [], 'estados_causa' => []];

        try {
            $roles = $this->rolesCrm($empresa);
            if ($tab === 'cortes') {
                // Cortes de Mis causas, limitado a las causas del CRM si corresponde.
                $restriccion = $this->rolesCortes($empresa);
                if ($restriccion !== []) {
                    $datos = $this->api->consultar('causas/cortes', $filtros + ($restriccion ?? []) + ['vigencia' => $vigenciaApi, 'page' => $page, 'limit' => 50]);
                }
            } elseif ($roles !== '') {
                $restriccion = $roles !== null ? ['roles' => $roles] : [];
                $datos = $this->api->consultar('causas', $filtros + $restriccion + [
                    'materia' => $materia, 'vigencia' => $vigenciaApi, 'page' => $page, 'limit' => 20,
                ]);
                $resumen = $this->api->consultar('causas/resumen', array_intersect_key($filtros, array_flip(['busqueda', 'estado_causa', 'tribunal'])) + $restriccion + ['vigencia' => $vigenciaApi]);
            }
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }

        // Botón "Detalle PJUD": igual que en Estado Diario, por causa del CRM o por token externo.
        $this->aplicarFlagPjud($datos, 'causas');
        $this->aplicarFlagPjud($datos, 'cortes');
        $pjudEmpresa = $this->pjud->paraEmpresa($empresa)->configurado();
        $pjudInfo = ['configurado' => $pjudEmpresa || $this->algunaHabilitada($datos['causas'] ?? []) || $this->algunaHabilitada($datos['cortes'] ?? [])];
        if ($tab === 'cortes' && $pjudInfo['configurado'] && !empty($datos['cortes'])) {
            $this->botonesCortes($empresa, $datos['cortes'], $pjudEmpresa);
        }
        if ($tab === 'materias' && $pjudInfo['configurado'] && !empty($datos['causas'])) {
            $mapa = $this->causas->mapaPorRol($empresa->getId());
            foreach ($datos['causas'] as &$fila) {
                if (!$this->botonPjudVisible($fila, $pjudEmpresa)) {
                    continue;
                }
                $crm = $mapa[CausaRepository::claveRol((string) ($fila['rol'] ?? ''), (string) ($fila['tribunal'] ?? ''))] ?? null;
                if ($crm && PjudController::competencia($crm['materia'])) {
                    $fila['crm_causa_id'] = $crm['id'];
                } else {
                    $fila['jurisdiccion'] = $fila['materia'] ?? '';
                    if ($token = PjudController::tokenExterno($fila)) {
                        $fila['pjud_token'] = $token;
                    }
                }
            }
            unset($fila);
            $this->estadosPjud($empresa, $datos['causas']);
        }

        return $this->render('lexflow/causas.html.twig', [
            'pjud_info' => $pjudInfo,
            'tab' => $tab,
            'tipos_corte' => self::TIPOS_CORTE,
            'vigencia' => $vigencia,
            'vigencias' => self::VIGENCIAS_CAUSAS,
            'materia' => $materia,
            'resumen' => $resumen,
            'datos' => $datos,
            'filtros' => $filtros,
            'hoy' => date('Y-m-d'),
            'error' => $error,
            'chips' => $this->chips($request, $filtros + ($vigencia === 'finalizadas' ? ['vigencia' => 'No vigentes'] : [])),
        ]);
    }

    // ───────────────────────── Audiencias ─────────────────────────

    #[Route('/audiencias', name: 'ed_audiencias_index', methods: ['GET'])]
    public function audiencias(Request $request): Response
    {
         $this->denyAccessUnlessGranted('view','ed_audiencias');
        $empresa = $this->usarEmpresa();
        $page = max(1, $request->query->getInt('page', 1));
        $materia = $request->query->get('materia');
        $pasadas = $request->query->getBoolean('incluir_pasadas');
        $filtros = $this->filtros($request, ['busqueda', 'tipo_audiencia', 'tribunal', 'desde', 'hasta']);
        $error = null;
        $datos = ['total' => 0, 'total_pages' => 1, 'page' => 1, 'audiencias' => []];
        $resumen = ['total' => 0, 'por_materia' => [], 'tipos_audiencia' => []];

        try {
            $roles = $this->rolesCrm($empresa);
            if ($roles !== '') {
                $base = $filtros + ($pasadas ? ['incluir_pasadas' => 'true'] : []) + ($roles !== null ? ['roles' => $roles] : []);
                $datos = $this->api->consultar('audiencias', $base + ['materia' => $materia, 'page' => $page, 'limit' => 50]);
                $resumen = $this->api->consultar('audiencias/resumen', $base);
            }
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }

        // Agrupa por día (la API ya entrega ordenado por fecha y hora).
        $grupos = [];
        foreach ($datos['audiencias'] ?? [] as $a) {
            $grupos[$a['fecha_audiencia']][] = $a;
        }

        return $this->render('lexflow/audiencias.html.twig', [
            'grupos' => $grupos,
            'hoy' => date('Y-m-d'),
            'datos' => $datos,
            'resumen' => $resumen,
            'materia' => $materia,
            'pasadas' => $pasadas,
            'filtros' => $filtros,
            'error' => $error,
            'chips' => $this->chips($request, $filtros),
        ]);
    }

    // ───────────────────────── helpers ─────────────────────────

    /**
     * Roles del CRM para limitar la consulta a edapi. null = sin restricción (interruptor
     * apagado); '' = restringido pero sin causas cruzables, y no hay que consultar
     * (edapi devolvería todo).
     */
    private function rolesCrm(Empresa $empresa): ?string
    {
        return $empresa->isLexflowSoloCrm() ? $this->causas->rolesParaEdapi($empresa->getId()) : null;
    }

    /**
     * `roles` / `roles_origen` para los cortes cuando "solo causas del CRM" está activo. null = sin
     * restricción; [] = restringido pero sin causas cruzables (no hay que consultar, edapi devolvería todo).
     *
     * @return array<string,string>|null
     */
    private function rolesCortes(Empresa $empresa): ?array
    {
        if (!$empresa->isLexflowSoloCrm()) {
            return null;
        }

        return array_filter($this->causas->rolesCortesParaEdapi($empresa->getId()), static fn (string $v) => $v !== '');
    }

    /**
     * Estado inicial del botón "Detalle PJUD" de cada fila (`pjud_estado`): se consulta consultar_* de api-pjud
     * una vez por causa de la página, en paralelo. Solo filas con botón (crm_causa_id o pjud_token).
     *
     * @param list<array<string,mixed>> $filas
     */
    private function estadosPjud(Empresa $empresa, array &$filas): void
    {
        $specs = [];
        foreach ($filas as $i => $fila) {
            if (empty($fila['crm_causa_id']) && empty($fila['pjud_token'])) {
                continue;
            }
            // En Mis causas la materia viene en `materia`; en Estado diario, en `jurisdiccion`.
            if ($spec = PjudController::especDeFila($fila + ['jurisdiccion' => (string) ($fila['materia'] ?? '')])) {
                $specs[$i] = $spec;
            }
        }
        // Filas con `pjud_habilitado` true van por la conexión de Lexflow; el resto, por la configuración habitual.
        $porFlag = [true => [], false => []];
        foreach ($specs as $i => $spec) {
            $porFlag[($filas[$i]['pjud_habilitado'] ?? null) === true][$i] = $spec;
        }
        foreach ($porFlag as $habilitadaLexflow => $grupo) {
            if (!$grupo) {
                continue;
            }
            foreach ($this->pjud->paraEmpresa($empresa, false, $habilitadaLexflow ? true : null)->estadosIniciales($grupo) as $i => $estado) {
                $filas[$i]['pjud_estado'] = $estado;
            }
        }
    }

    /**
     * Botón "Detalle PJUD" de la pestaña Cortes: solo las filas de Corte de Apelaciones con rol, era y corte
     * (Suprema no tiene detalle PJUD). El detalle se pide con un token `rol-era|corte`, igual que las causas fuera del CRM.
     *
     * @param list<array<string,mixed>> $filas
     */
    private function botonesCortes(Empresa $empresa, array &$filas, bool $pjudEmpresa): void
    {
        foreach ($filas as &$fila) {
            if ($this->botonPjudVisible($fila, $pjudEmpresa) && ($token = PjudController::tokenExterno($fila))) {
                $fila['pjud_token'] = $token;
            }
        }
        unset($fila);
        $this->estadosPjud($empresa, $filas);
    }

    /** `pjud_habilitado` que Lexflow informa para la fila: true/false, o null si no viene. */
    private function flagPjud(array $fila): ?bool
    {
        return is_bool($fila['pjud_habilitado'] ?? null) ? $fila['pjud_habilitado'] : null;
    }

    /** Lexflow manda sobre la Empresa: true muestra el botón, false lo oculta; sin dato, decide la Empresa. */
    private function botonPjudVisible(array $fila, bool $configuradoEmpresa): bool
    {
        return $this->flagPjud($fila) ?? $configuradoEmpresa;
    }

    /**
     * edapi informa `pjud_habilitado` una sola vez por respuesta (del cliente), no en cada fila: se copia a las filas
     * que no lo traen para que el botón "Detalle PJUD" lo respete (true lo muestra, false lo oculta).
     *
     * @param array<string,mixed> $datos
     */
    private function aplicarFlagPjud(array &$datos, string $clave): void
    {
        $flag = is_bool($datos['pjud_habilitado'] ?? null) ? $datos['pjud_habilitado'] : null;
        if ($flag === null) {
            return;
        }
        foreach ($datos[$clave] ?? [] as $i => $fila) {
            if (is_array($fila) && !is_bool($fila['pjud_habilitado'] ?? null)) {
                $datos[$clave][$i]['pjud_habilitado'] = $flag;
            }
        }
    }

    /** @param list<array<string,mixed>> $filas */
    private function algunaHabilitada(array $filas): bool
    {
        foreach ($filas as $fila) {
            $this->logger->info('PJUD trace: fila Lexflow', ['rol' => $fila['rol'] ?? null, 'pjud_habilitado' => $fila['pjud_habilitado'] ?? '(ausente)', 'claves_fila' => array_keys($fila)]);
            if (is_array($fila) && $this->flagPjud($fila) === true) {
                return true;
            }
        }

        return false;
    }

    /** Toma del querystring solo los filtros permitidos y no vacíos. */
    private function filtros(Request $request, array $permitidos): array
    {
        $out = [];
        foreach ($permitidos as $k) {
            $v = trim((string) $request->query->get($k, ''));
            if ($v !== '') {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /**
     * Badges de filtros aplicados; cada uno trae la query sin ese filtro
     * para poder quitarlo con un clic.
     */
    private function chips(Request $request, array $filtros, array $jurisdicciones = []): array
    {
        $etiquetas = [
            'busqueda' => 'Búsqueda', 'rut' => 'RUT', 'tribunal' => 'Tribunal', 'estado_causa' => 'Estado',
            'tipo' => 'Tipo', 'corte' => 'Corte', 'fecha_desde' => 'Desde', 'fecha_hasta' => 'Hasta',
            'desde' => 'Desde', 'hasta' => 'Hasta', 'tipo_audiencia' => 'Tipo', 'jurisdiccion' => 'Jurisdicción',
            'vigencia' => 'Vigencia', 'sin_actividad_meses' => 'Sin novedades (meses)',
            'con_audiencia_dias' => 'Audiencia (días)', 'orden' => 'Orden',
        ];
        $query = $request->query->all();
        unset($query['page']);
        $chips = [];
        foreach ($filtros as $k => $v) {
            if ($k === 'jurisdiccion') {
                foreach ($jurisdicciones as $j) {
                    if ((string) $j['id'] === (string) $v) {
                        $v = $j['nombre'];
                    }
                }
            } elseif ($k === 'tipo') {
                $v = self::TIPOS_CORTE[$v] ?? $v;
            }
            $sin = $query;
            unset($sin[$k]);
            if ($k === 'fecha_desde') {
                $sin[$k] = ''; // vacío explícito, para que no vuelva a aplicarse el valor por defecto
            }
            $chips[] = ['etiqueta' => $etiquetas[$k] ?? $k, 'valor' => $v, 'query' => $sin];
        }
        return $chips;
    }
}
