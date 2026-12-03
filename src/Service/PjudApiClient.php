<?php

namespace App\Service;

use App\Entity\Empresa;
use App\Repository\CausaRepository;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Promise\Utils;
use Psr\Http\Message\ResponseInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Cliente de la API api-pjud.codifica.cl (detalle procesal de causas en vivo desde el PJUD).
 *
 * Autentica con x-client-key + login (email/password de la Empresa) -> token Bearer, que se cachea.
 * El scrape del proveedor es asíncrono: consultar_<materia> devuelve la causa a medias o 404 mientras
 * sincroniza, y sincronizar_<materia> (que usa el RUT/clave del OJV de la persona) encola el trabajo.
 *
 * detalle() devuelve siempre un arreglo con `estado` = listo | sincronizando | error.
 */
class PjudApiClient
{
    public const MATERIAS = ['civil', 'familia', 'laboral', 'cobranza', 'penal'];

    private const CATALOGO_TTL = 6 * 3600;
    /** Vigencia del estado inicial del botón por causa (segundos). */
    private const ESTADO_TTL = 30;
    private const ESTADOS_SINCRONIZANDO = ['sincronizando', 'pendiente', 'en proceso', 'encolada'];
    private const ESTADOS_ERROR = ['error', 'fallido', 'fallida', 'fallo', 'rechazada'];
    private const TIPOS_PENAL = ['Ordinaria', 'Exhorto', 'Administrativa', 'Extradición', 'Militar'];

    private const MSG_SINCRONIZANDO = 'La primera consulta puede tardar varios minutos.';
    private const MSG_ERROR_SYNC = 'La sincronización de esta causa con el Poder Judicial falló. Puedes reintentarla.';

    /**
     * Por materia: si usa catálogo de tribunales, si expone cuadernos, clave de cuaderno en el request
     * de movimientos y las secciones que devuelve consultar_movimientos_<materia>.
     */
    private const CONFIG = [
        // Corte de Apelaciones: sin catálogo ni cuadernos; la causa se identifica por {rol, anio, corte} (corte = texto).
        'apelaciones' => ['catalogo' => false, 'cuadernos' => false, 'clave_cuaderno' => null,
            'secciones' => ['movimientos', 'liquidantes', 'exhortos', 'incompetencia']],
        'civil' => ['catalogo' => true, 'cuadernos' => true, 'clave_cuaderno' => 'cuadeno',
            'secciones' => ['historia', 'litigantes', 'notificaciones', 'escritos_resolver', 'exhortos', 'piezas_exhorto']],
        'familia' => ['catalogo' => false, 'cuadernos' => false, 'clave_cuaderno' => 'cuadeno',
            'secciones' => ['movimientos', 'litigantes', 'notificaciones', 'materias', 'plazos', 'diligencias']],
        'laboral' => ['catalogo' => true, 'cuadernos' => false, 'clave_cuaderno' => 'cuadeno',
            'secciones' => ['movimiento', 'litigantes', 'notificaciones', 'diligencias', 'liquidacion', 'materias', 'escritos_pendientes']],
        'cobranza' => ['catalogo' => true, 'cuadernos' => true, 'clave_cuaderno' => 'cuadeno',
            'secciones' => ['historia', 'litigantes', 'notificaciones', 'diligencias', 'liquidacion']],
        'penal' => ['catalogo' => true, 'cuadernos' => true, 'clave_cuaderno' => 'cuaderno',
            'secciones' => ['historia', 'litigantes', 'notificaciones', 'relaciones']],
    ];

    private Client $http;
    private string $base;
    private bool $habilitado = false;
    /** true = se consulta el espejo de api-pjud de edapi (X-API-Key) en vez de api-pjud directo. */
    private bool $modoEdapi = false;
    private string $clientKey = '';
    private string $email = '';
    private string $password = '';
    private int $empresaId = 0;

    private readonly string $baseDefecto;

    public function __construct(string $baseUrl, private readonly CacheInterface $cache, private readonly EdApiClient $edapi, bool $verifySsl = true, private readonly ?\Psr\Log\LoggerInterface $logger = null)
    {
        $this->baseDefecto = $this->base = rtrim($baseUrl, '/');
        $this->http = new Client(['timeout' => 25, 'http_errors' => false, 'verify' => $verifySsl]);
    }

    /**
     * Con Lexflow habilitado (y llave privada cargada) la conexión a api-pjud la entrega Lexflow (`api_pjud`) y su
     * `pjud_habilitado` manda; si no, o si Lexflow no responde, se usan los datos guardados en la Empresa.
     * `$flagLexflow` es el `pjud_habilitado` de la causa en Lexflow: false la deshabilita y true la habilita, en ambos
     * casos sin mirar la configuración de la Empresa; null = sin dato, se decide como arriba.
     */
    public function paraEmpresa(?Empresa $empresa, bool $soloEmpresa = false, ?bool $flagLexflow = null): self
    {
        $this->empresaId = (int) $empresa?->getId();
        $this->base = $this->baseDefecto;
        $this->habilitado = $this->modoEdapi = false;
        $this->clientKey = $this->email = $this->password = '';
        $this->logger?->info('PJUD trace: paraEmpresa', ['empresa' => $this->empresaId, 'flagLexflow' => $flagLexflow, 'soloEmpresa' => $soloEmpresa]);
        if ($empresa === null || $flagLexflow === false) {
            return $this;
        }

        // Con Lexflow habilitado todo pasa por el espejo de api-pjud de edapi: solo X-API-Key, sin login ni sello.
        if (!$soloEmpresa && $empresa->isLexflowHabilitado() && $this->edapi->paraEmpresa($empresa)->configurado()) {
            try {
                $this->habilitado = $flagLexflow === true || $this->edapi->pjudHabilitado();
                $this->modoEdapi = true;
                $this->base = $this->edapi->urlPjud();

                return $this;
            } catch (\RuntimeException) {
                // Lexflow no respondió: se prueba con la conexión sellada o lo guardado en la Empresa.
            }
        }

        if (!$soloEmpresa && $empresa->isLexflowHabilitado() && trim((string) $empresa->getEdapiLlavePrivada()) !== '') {
            try {
                $conexion = $this->edapi->paraEmpresa($empresa)->conexionApiPjud($flagLexflow === true);
                if ($conexion !== null) {
                    $this->habilitado = true;
                    $this->base = rtrim($conexion['base_url'], '/');
                    $this->clientKey = trim($conexion['client_key']);
                    $this->email = trim($conexion['email']);
                    $this->password = $conexion['password'];
                }

                if ($flagLexflow !== true || $conexion !== null) {
                    return $this;
                }
            } catch (\RuntimeException) {
                // Lexflow no respondió o no se pudo abrir el sello: se prueba con lo guardado en la Empresa.
            }
        }

        $this->habilitado = $flagLexflow === true || $empresa->isPjudHabilitado();
        $this->logger?->info('PJUD trace: paraEmpresa usa datos de Empresa', ['flagLexflow' => $flagLexflow, 'lexflow_habilitado' => $empresa->isLexflowHabilitado(), 'habilitado' => $this->habilitado]);
        $this->clientKey = trim((string) $empresa->getPjudClientKey());
        $this->email = trim((string) $empresa->getPjudEmail());
        $this->password = (string) $empresa->getPjudPassword();
        return $this;
    }

    /**
     * Causa del CRM (rol "C-1234-2025"): si existe en Lexflow usa la conexión PJUD de Lexflow (y su
     * `pjud_habilitado`); si no, hereda la configuración guardada en la Empresa.
     */
    public function paraCausaCrm(Empresa $empresa, string $rol, string $tribunal): self
    {
        $enLexflow = $this->causasEnLexflow($empresa, [[$rol, $tribunal]]);

        $clave = CausaRepository::claveRol($rol, $tribunal);

        return $this->paraEmpresa($empresa, !array_key_exists($clave, $enLexflow), $enLexflow[$clave] ?? null);
    }

    /**
     * Cuáles de las causas [rol, tribunal] existen en Lexflow y su `pjud_habilitado` (null = Lexflow no lo informa
     * para esa causa). Clave = CausaRepository::claveRol().
     *
     * @param list<array{0:string,1:string}> $causas
     * @return array<string,?bool>
     */
    public function causasEnLexflow(Empresa $empresa, array $causas): array
    {
        if (!$causas || !$empresa->isLexflowHabilitado()) {
            return [];
        }
        try {
            return $this->edapi->paraEmpresa($empresa)->causasExistentes($causas);
        } catch (\RuntimeException) {
            return [];
        }
    }

    /**
     * Causa que viene de una lista de Lexflow (puede no estar en el CRM): su `pjud_habilitado` manda si Lexflow lo
     * informa; si no, se decide como en paraEmpresa().
     */
    public function paraCausaLexflow(Empresa $empresa, string $rol, string $tribunal): self
    {
        $enLexflow = $this->causasEnLexflow($empresa, [[$rol, $tribunal]]);

        return $this->paraEmpresa($empresa, false, $enLexflow[CausaRepository::claveRol($rol, $tribunal)] ?? null);
    }

    public function configurado(): bool
    {
        return $this->habilitado && ($this->modoEdapi || ($this->email !== '' && $this->password !== ''));
    }

    // ───────────────────────── HTTP ─────────────────────────

    private function token(bool $renovar = false): string
    {
        $clave = 'pjud_token_' . $this->empresaId . '_' . md5($this->base . '|' . $this->email);
        if ($renovar) {
            $this->cache->delete($clave);
        }
        return $this->cache->get($clave, function (ItemInterface $item): string {
            $data = $this->peticion('POST', '/auth/login', ['json' => ['email' => $this->email, 'password' => $this->password]], false);
            $token = $data['token'] ?? null;
            if (!$token) {
                throw new PjudApiException('El login contra el PJUD no devolvió un token.');
            }
            $item->expiresAfter($this->segundosHastaVencer($data['expira_en'] ?? null));
            return $token;
        });
    }

    private function segundosHastaVencer(?string $expiraEn): int
    {
        if ($expiraEn) {
            try {
                $restante = (new \DateTimeImmutable($expiraEn))->getTimestamp() - time() - 30;
                if ($restante > 0) {
                    return $restante;
                }
            } catch (\Exception) {
            }
        }
        return 300;
    }

    private function cabeceras(bool $conToken): array
    {
        if ($this->modoEdapi) {
            return $this->edapi->cabecerasApi();
        }
        $h = ['Accept' => 'application/json'];
        if ($this->clientKey !== '') {
            $h['x-client-key'] = $this->clientKey;
        }
        if ($conToken) {
            $h['Authorization'] = 'Bearer ' . $this->token();
        }
        return $h;
    }

    /** @throws PjudApiException|PjudNoEncontrado|PjudConflicto */
    private function peticion(string $metodo, string $ruta, array $opciones = [], bool $conToken = true, bool $reintento = true): array
    {
        if (!$this->configurado()) {
            throw new PjudApiException('La empresa no tiene configurada la API PJUD (configúrela en Empresa).');
        }
        // Prueba: Corte de Apelaciones solo va por el espejo de edapi; nunca directo a api-pjud.
        if (!$this->modoEdapi && str_contains($ruta, '_apelaciones')) {
            $this->logger?->warning('PJUD apelaciones: bloqueado, no hay conexión vía edapi', ['empresa' => $this->empresaId, 'ruta' => $ruta, 'base' => $this->base]);
            throw new PjudApiException('Apelaciones solo se consulta vía edapi (Lexflow): la empresa no tiene Lexflow habilitado con API Key, o edapi no respondió.');
        }
        if ($this->modoEdapi && str_contains($ruta, '_apelaciones')) {
            $this->logger?->info('PJUD apelaciones: vía edapi', ['empresa' => $this->empresaId, 'ruta' => $this->base . $ruta]);
        }
        $opciones['headers'] = $this->cabeceras($conToken);
        try {
            $resp = $this->http->request($metodo, $this->base . $ruta, $opciones);
        } catch (GuzzleException $e) {
            throw new PjudApiException('No se pudo conectar con el servicio de detalle PJUD: ' . mb_substr($e->getMessage(), 0, 220), 0, $e);
        }
        $codigo = $resp->getStatusCode();
        if (str_contains($ruta, '_apelaciones')) {
            $this->logger?->info('PJUD apelaciones: respuesta', [
                'empresa' => $this->empresaId, 'metodo' => $metodo, 'url' => $this->base . $ruta, 'via' => $this->modoEdapi ? 'edapi' : 'api-pjud directo',
                'http' => $codigo, 'cuerpo_peticion' => $opciones['json'] ?? null ? array_diff_key($opciones['json'], ['clave' => 1, 'password' => 1]) : null,
                'cuerpo_respuesta' => mb_substr((string) $resp->getBody(), 0, 500),
            ]);
            $resp->getBody()->rewind();
        }
        if ($this->modoEdapi) {
            match ($codigo) {
                401 => throw new PjudApiException('Lexflow rechazó la API Key (inválida, revocada, vencida o IP del servidor no permitida).'),
                403 => throw new PjudApiException('La API Key de Lexflow no tiene permiso para esta consulta o el cliente no tiene PJUD habilitado.'),
                429 => throw new PjudApiException('Lexflow limitó las consultas; reintente en ' . ((int) $resp->getHeaderLine('Retry-After') ?: 'unos') . ' segundos.'),
                default => null,
            };
        }
        if ($codigo === 401 && $conToken && $reintento) {
            $this->token(true);
            return $this->peticion($metodo, $ruta, $opciones, true, false);
        }
        if ($codigo === 401) {
            throw new PjudApiException('El servicio de detalle PJUD rechazó las credenciales configuradas.');
        }
        if ($codigo === 404) {
            throw new PjudNoEncontrado('El PJUD todavía no tiene registrada esta causa.');
        }
        if ($codigo === 409) {
            throw new PjudConflicto('El PJUD ya está sincronizando esta causa.');
        }
        $cuerpo = json_decode((string) $resp->getBody(), true);
        if ($codigo >= 400) {
            $detalle = is_array($cuerpo) ? ($cuerpo['mensaje'] ?? $cuerpo['detail'] ?? null) : null;
            throw new PjudApiException('api-pjud respondió HTTP ' . $codigo . (is_string($detalle) && $detalle !== '' ? ': ' . $detalle : ''));
        }
        if (!is_array($cuerpo)) {
            throw new PjudApiException('El servicio de detalle PJUD devolvió una respuesta ilegible.');
        }
        return $cuerpo;
    }

    // ───────────────────────── Catálogo ─────────────────────────

    private static function normalizar(string $texto): string
    {
        $texto = mb_strtolower(trim($texto));
        $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', '°' => '', 'º' => '', '.' => '']);
        return implode(' ', preg_split('/\s+/', $texto) ?: []);
    }

    /** @return array{0:int,1:int} [corte_id, tribunal_id] */
    private function resolverTribunal(string $nombre, string $competencia): array
    {
        $cortes = $this->cache->get('pjud_catalogo_' . $competencia . '_' . $this->empresaId, function (ItemInterface $item) use ($competencia) {
            $item->expiresAfter(self::CATALOGO_TTL);
            return $this->peticion('GET', '/catalogo/tribunales', ['query' => ['competencia' => $competencia]])['cortes'] ?? [];
        });
        $objetivo = self::normalizar($nombre);
        foreach ($cortes as $corte) {
            foreach ($corte['tribunales'] ?? [] as $tribunal) {
                if (self::normalizar($tribunal['nombre']) === $objetivo) {
                    return [(int) $corte['id'], (int) $tribunal['id']];
                }
            }
        }
        throw new PjudApiException(sprintf('El tribunal «%s» no está en el catálogo %s del PJUD.', $nombre, $competencia));
    }

    // ───────────────────────── Flujo principal ─────────────────────────

    /**
     * @param array{tipo:string,rol:int,anio:int,tribunal:string,tipo_causa?:?string} $causa
     * @param array{rut?:?string,clave?:?string,metodo_login?:int}|\Closure|null $credenciales OJV; un Closure se
     *        resuelve solo si hay que sincronizar y puede lanzar \RuntimeException con el motivo de que no haya
     * @param bool $soloEstado solo pregunta el estado (consultar_*, con credenciales: una causa privada no responde sin ellas), sin sincronizar_* y sin movimientos;
     *        es lo que usa el botón mientras espera que termine una sincronización
     * @param bool $permitirSync false = nunca encola sincronizar_*: la sincronización la pide edapi y aquí solo se leen datos
     */
    public function detalle(string $materia, array $causa, bool $forzar = false, ?int $cuaderno = null, array|\Closure|null $credenciales = null, bool $soloEstado = false, bool $permitirSync = true): array
    {
        $resuelto = false;
        $obtener = function () use (&$credenciales, &$resuelto): ?array {
            if (!$resuelto) {
                $resuelto = true;
                if ($credenciales instanceof \Closure) {
                    try {
                        $credenciales = $credenciales();
                    } catch (\RuntimeException) {
                        $credenciales = null;
                    }
                }
            }
            return $credenciales;
        };

        $cfg = self::CONFIG[$materia] ?? throw new PjudApiException('Materia no soportada por el detalle PJUD.');
        $this->cache->delete($this->claveEstado($materia, $causa));

        $cuerpo = $this->cuerpoBase($materia, $causa);
        if ($cfg['catalogo']) {
            try {
                [$cuerpo['corte'], $cuerpo['tribunal']] = $this->resolverTribunal($causa['tribunal'], $materia);
            } catch (PjudApiException $e) {
                return [
                    'estado' => 'error', 'mensaje' => self::MSG_ERROR_SYNC, 'detalle_estado' => null,
                    'ultimo_error' => sprintf('No se pudo resolver el tribunal «%s» contra el catálogo %s del PJUD: %s', $causa['tribunal'], ucfirst($materia), $e->getMessage()),
                ];
            }
        }

        if ($forzar && $permitirSync) {
            $this->sincronizar($materia, $cuerpo, $obtener());
        }

        $detalleEstado = $ultimoError = $diagnostico = null;
        try {
            $data = $this->peticion('POST', '/consultar_' . $materia, ['json' => $cuerpo + $this->credencialesCuerpo($obtener())]);
            // Qué devolvió el PJUD (solo claves): para entender un detalle que llega sin causa.
            $diagnostico = 'consultar_' . $materia . ' ' . json_encode($cuerpo, JSON_UNESCAPED_UNICODE) . ' -> claves: ' . implode(', ', array_keys(is_array($data['causa'] ?? null) ? $data['causa'] : $data))
                . (isset($data['mensaje']) && is_string($data['mensaje']) ? ' · mensaje: ' . $data['mensaje'] : '');
            $detalle = $data['causa'] ?? $data;
            $detalleEstado = trim((string) ($detalle['detalle_estado'] ?? '')) ?: null;
            $ultimoError = trim((string) ($detalle['ultimo_error'] ?? '')) ?: null;
        } catch (PjudNoEncontrado) {
            $detalle = null;
        }

        $estadoNorm = $detalle ? mb_strtolower(trim((string) ($detalle['estado'] ?? ''))) : '';
        // En error la última sincronización falló, pero lo ya guardado (días anteriores) se sigue mostrando.
        $enError = in_array($estadoNorm, self::ESTADOS_ERROR, true);
        if ($enError && $soloEstado) {
            return ['estado' => 'error', 'mensaje' => self::MSG_ERROR_SYNC, 'detalle_estado' => $detalleEstado, 'ultimo_error' => $ultimoError];
        }

        $cuadernos = $detalle['cuadernos'] ?? [];
        $sincronizando = !$enError && ($detalle === null
            || in_array($estadoNorm, self::ESTADOS_SINCRONIZANDO, true)
            || ($cfg['cuadernos'] && !$cuadernos));

        if ($soloEstado) {
            // El PJUD aún no la tiene (404): nunca se ha sincronizado, no es "sincronizando".
            return ['estado' => $detalle === null ? 'nuevo' : ($sincronizando ? 'sincronizando' : 'listo'), 'detalle_estado' => $detalleEstado];
        }
        if ($sincronizando) {
            // Sin credenciales (ni del abogado ni del cliente) igual se sincroniza: scrape sin clave.
            if (!$forzar && $permitirSync) {
                $this->sincronizar($materia, $cuerpo, $obtener());
            }
        }

        $identificador = $detalle['identificador'] ?? null;
        $resultado = [
            'estado' => $enError ? 'error' : ($sincronizando ? 'sincronizando' : 'listo'),
            'mensaje' => $enError ? self::MSG_ERROR_SYNC : ($sincronizando ? self::MSG_SINCRONIZANDO : null),
            'detalle_estado' => $detalleEstado,
            'ultimo_error' => $ultimoError,
            'diagnostico' => $diagnostico,
            'causa' => $identificador ? $this->normalizarCabecera($materia, $detalle) : null,
            'cuaderno_consultado_id' => null,
            'secciones' => array_fill_keys($cfg['secciones'], []),
        ];

        if ($identificador && (!$cfg['cuadernos'] || $cuadernos)) {
            $elegido = $cfg['cuadernos'] ? $this->elegirCuaderno($cuadernos, $cuaderno) : ['id' => 1];
            try {
                // Apelaciones no tiene cuadernos: consultar_movimientos_apelaciones recibe solo el identificador.
                $clavesMov = $materia === 'apelaciones' ? ['identificador' => $identificador] : ['identificador' => $identificador, $cfg['clave_cuaderno'] => $elegido['id']];
                $mov = $this->peticion('POST', '/consultar_movimientos_' . $materia, [
                    'json' => $clavesMov + $this->credencialesCuerpo($obtener()),
                ]);
            } catch (PjudApiException $e) {
                // Mientras sincroniza, los movimientos pueden no estar listos: se devuelve la cabecera sola.
                if (!$sincronizando && !$enError) {
                    throw $e;
                }
                return $resultado;
            }
            $resultado['cuaderno_consultado_id'] = $cfg['cuadernos'] ? $elegido['id'] : null;
            $resultado['secciones'] = $this->seccionesDe($materia, $mov, $identificador, (int) $elegido['id']);
        }

        return $resultado;
    }

    /**
     * Pide `sincronizar_<materia>` (con las credenciales OJV si las hay) y falla si el proveedor no lo acepta. Un 409
     * ("ya en curso") no es error. A diferencia del sincronizar interno de detalle(), que es best-effort.
     *
     * @param array{tipo:string,rol:int,anio:int,tribunal:string,tipo_causa?:?string} $causa
     * @param array{rut?:?string,clave?:?string,metodo_login?:int}|\Closure|null $credenciales
     * @throws PjudApiException
     */
    public function sincronizarCausa(string $materia, array $causa, array|\Closure|null $credenciales = null): void
    {
        $cfg = self::CONFIG[$materia] ?? throw new PjudApiException('Materia no soportada por el detalle PJUD.');
        $cuerpo = $this->cuerpoBase($materia, $causa);
        if ($cfg['catalogo']) {
            [$cuerpo['corte'], $cuerpo['tribunal']] = $this->resolverTribunal($causa['tribunal'], $materia);
        }
        if ($credenciales instanceof \Closure) {
            try {
                $credenciales = $credenciales();
            } catch (\RuntimeException) {
                $credenciales = null;
            }
        }
        $cuerpo += $this->credencialesCuerpo($credenciales);
        $this->cache->delete($this->claveEstado($materia, $causa));
        try {
            $this->peticion('POST', '/sincronizar_' . $materia, ['json' => $cuerpo]);
        } catch (PjudConflicto) {
            // Ya hay una sincronización en curso: se espera su resultado.
        }
    }

    /**
     * Estado inicial del botón "Detalle PJUD" de varias causas a la vez: un consultar_<materia> por causa, en
     * paralelo y sin credenciales. Es solo lectura (no sincroniza). Cualquier falla, causa no registrada en el
     * PJUD o tribunal fuera del catálogo = 'nuevo' (sin sincronizar); nunca lanza.
     *
     * @param array<int|string,array{materia:string,causa:array{tipo:string,rol:int,anio:int,tribunal:string,tipo_causa?:?string}}> $causas
     * @return array<int|string,string> misma clave -> nuevo|sincronizando|error|listo
     */
    public function estadosIniciales(array $causas): array
    {
        $estados = array_fill_keys(array_keys($causas), 'nuevo');
        if (!$causas || !$this->configurado()) {
            return $estados;
        }

        // Caché de 30 s por causa: solo se consultan a api-pjud las que no están.
        $pendientes = [];
        foreach ($causas as $k => $c) {
            if (!isset(self::CONFIG[$c['materia']])) {
                continue;
            }
            try {
                $estados[$k] = $this->cache->get($this->claveEstado($c['materia'], $c['causa']), static fn() => throw new \LogicException('sin caché'));
            } catch (\LogicException) {
                $pendientes[$k] = $c;
            }
        }
        if (!$pendientes) {
            return $estados;
        }
        try {
            $cabeceras = $this->cabeceras(true);
        } catch (\Throwable) {
            return $estados;
        }

        $promesas = [];
        foreach ($pendientes as $k => $c) {
            $cfg = self::CONFIG[$c['materia']];
            $causa = $c['causa'];
            $cuerpo = $this->cuerpoBase($c['materia'], $causa);
            if ($cfg['catalogo']) {
                try {
                    [$cuerpo['corte'], $cuerpo['tribunal']] = $this->resolverTribunal($causa['tribunal'], $c['materia']);
                } catch (\Throwable) {
                    continue;
                }
            }
            $promesas[$k] = $this->http->requestAsync('POST', $this->base . '/consultar_' . $c['materia'], [
                'headers' => $cabeceras, 'json' => $cuerpo, 'timeout' => 20,
            ]);
        }

        foreach (Utils::settle($promesas)->wait() as $k => $r) {
            if ($r['state'] !== 'fulfilled') {
                continue;
            }
            $codigo = $r['value']->getStatusCode();
            if ($codigo === 404) {
                // El PJUD aún no la tiene: sin sincronizar (respuesta definitiva, se guarda en caché).
                $this->guardarEstado($causas[$k], 'nuevo');
                continue;
            }
            $data = $codigo === 200 ? json_decode((string) $r['value']->getBody(), true) : null;
            if (!is_array($data)) {
                continue;
            }
            $d = $data['causa'] ?? $data;
            $norm = mb_strtolower(trim((string) ($d['estado'] ?? '')));
            $cfg = self::CONFIG[$causas[$k]['materia']];
            $estados[$k] = match (true) {
                in_array($norm, self::ESTADOS_ERROR, true) => 'error',
                in_array($norm, self::ESTADOS_SINCRONIZANDO, true), $cfg['cuadernos'] && empty($d['cuadernos']) => 'sincronizando',
                default => 'listo',
            };
            $this->guardarEstado($causas[$k], $estados[$k]);
        }

        return $estados;
    }

    /** @param array{materia:string,causa:array<string,mixed>} $c */
    private function guardarEstado(array $c, string $estado): void
    {
        // beta INF fuerza recalcular y guardar aunque ya hubiera un valor.
        $this->cache->get($this->claveEstado($c['materia'], $c['causa']), static function (ItemInterface $item) use ($estado) {
            $item->expiresAfter(self::ESTADO_TTL);
            return $estado;
        }, INF);
    }

    private function claveEstado(string $materia, array $causa): string
    {
        return 'pjud_estado_' . $this->empresaId . '_' . md5(implode('|', [
            $materia, $causa['tipo'], $causa['rol'], $causa['anio'], self::normalizar((string) $causa['tribunal']),
        ]));
    }

    /**
     * Cuerpo base de consultar_/sincronizar_<materia>. Apelaciones: {rol, anio, corte, caratulado}, con la corte como texto en
     * `$causa['tribunal']` ("C.A. de Santiago") y el caratulado en `$causa['caratulado']`; las demás: tipo/rol/anio y corte/tribunal en 0 (se resuelven por catálogo).
     */
    private function cuerpoBase(string $materia, array $causa): array
    {
        if ($materia === 'apelaciones') {
            return [
                'rol' => $causa['rol'],
                'anio' => $causa['anio'],
                'corte' => trim((string) $causa['tribunal']),
                'caratulado' => trim((string) ($causa['caratulado'] ?? '')),
            ];
        }
        $cuerpo = ['corte' => 0, 'tribunal' => 0, 'tipo' => $causa['tipo'], 'rol' => $causa['rol'], 'anio' => $causa['anio']];
        if ($materia === 'penal') {
            $cuerpo['tipo'] = $this->tipoPenal($causa['tipo_causa'] ?? null);
        }

        return $cuerpo;
    }

    private function tipoPenal(?string $tipoCausa): string
    {
        foreach (self::TIPOS_PENAL as $t) {
            if (self::normalizar($t) === self::normalizar((string) $tipoCausa)) {
                return $t;
            }
        }
        return 'Ordinaria';
    }

    /** Campos de credenciales que consultar_* y consultar_movimientos_* aceptan de forma opcional (como sincronizar_*). */
    private function credencialesCuerpo(?array $cred): array
    {
        if (empty($cred['rut']) || empty($cred['clave'])) {
            return [];
        }
        return ['rut' => $cred['rut'], 'clave' => $cred['clave'], 'metodo_login' => $cred['metodo_login'] ?? 1];
    }

    private function sincronizar(string $materia, array $cuerpo, ?array $cred): void
    {
        $cuerpo += $this->credencialesCuerpo($cred);
        try {
            $this->peticion('POST', '/sincronizar_' . $materia, ['json' => $cuerpo]);
        } catch (PjudConflicto) {
            // Ya en curso, o muy pronto desde el último intento: significa "espera".
        } catch (PjudApiException) {
            // Best-effort: una falla acá no corta la pantalla; el estado se ve en la próxima consulta.
        }
    }

    private function elegirCuaderno(array $cuadernos, ?int $id): array
    {
        foreach ($cuadernos as $c) {
            if ($id !== null && ($c['id'] ?? null) === $id) {
                return $c;
            }
        }
        return $cuadernos[0];
    }

    // ───────────────────────── Normalización ─────────────────────────

    private function normalizarCabecera(string $materia, array $d): array
    {
        if ($materia === 'apelaciones') {
            return $this->cabeceraApelaciones($d, (string) ($d['identificador'] ?? ''));
        }
        if (isset($d['Ruc']) && !isset($d['ruc'])) {
            $d['ruc'] = $d['Ruc'];
        }
        if ($materia === 'cobranza' && isset($d['doc_demanda']) && is_array($d['doc_demanda']) && isset($d['doc_demanda']['ruta'])) {
            $d['doc_demanda']['url'] = $d['doc_demanda']['ruta'];
        }
        if ($materia === 'penal') {
            if (empty($d['rol']) && !empty($d['rit'])) {
                $d['rol'] = $d['rit'];
            }
            if (empty($d['estado_adm']) && !empty($d['est_adm'])) {
                $d['estado_adm'] = $d['est_adm'];
            }
            foreach (['acumulada', 'certificado_envio'] as $k) {
                $v = $d[$k] ?? null;
                $d[$k] = is_array($v) ? ($v['url'] ?? $v['ruta'] ?? null) : ($v ?: null);
            }
        }
        // Anexos de la causa: la URL puede venir relativa al identificador.
        $ident = (string) ($d['identificador'] ?? '');
        foreach (['anexos_causa', 'documentos_laboral'] as $k) {
            foreach ($d[$k] ?? [] as $i => $a) {
                $d[$k][$i]['doc'] = $this->urlDocumento($a['doc'] ?? null, $ident, 1);
            }
        }
        if (isset($d['texto_demanda']) && is_array($d['texto_demanda']) && array_is_list($d['texto_demanda'])) {
            foreach ($d['texto_demanda'] as $i => $t) {
                $d['texto_demanda'][$i]['doc'] = $this->urlDocumento($t['doc'] ?? null, $ident, 1);
            }
        }
        foreach ($d['audio_laboral'] ?? [] as $i => $a) {
            $d['audio_laboral'][$i]['audio'] = $this->urlDocumento($a['audio'] ?? null, $ident, 1);
        }
        return $d;
    }

    // ── Corte de Apelaciones ──

    /** Un documento `{doc|url, color}` (o la URL suelta) -> `{url, color}`; null si no hay documento. */
    private function docApelaciones(mixed $valor, string $ident): ?array
    {
        if (is_array($valor)) {
            $url = $this->urlDocumento($valor['doc'] ?? $valor['url'] ?? null, $ident, 1);

            return $url ? ['url' => $url, 'color' => $valor['color'] ?? null] : null;
        }
        $url = is_string($valor) ? $this->urlDocumento($valor, $ident, 1) : null;

        return $url ? ['url' => $url, 'color' => null] : null;
    }

    /**
     * `doc_principal` llega como par ícono/color (`fa-check`, `#AD5454`) y la forma exacta no está confirmada: se acepta
     * objeto (`icono`/`color`), lista o texto. Queda `{icono, color}`.
     */
    private static function iconoApelaciones(mixed $valor): ?array
    {
        if (is_array($valor) && array_is_list($valor)) {
            $textos = array_values(array_filter($valor, 'is_string'));
            if (!$textos) {
                return null;
            }
            $icono = current(array_filter($textos, static fn ($t) => !str_starts_with($t, '#')));
            $color = current(array_filter($textos, static fn ($t) => str_starts_with($t, '#')));

            return ['icono' => $icono ?: null, 'color' => $color ?: null];
        }
        if (is_array($valor)) {
            $icono = $valor['icono'] ?? $valor['icon'] ?? $valor['clase'] ?? null;
            $icono ??= current(array_filter($valor, static fn ($v) => is_string($v) && str_starts_with($v, 'fa'))) ?: null;
            $icono ??= current(array_filter(array_keys($valor), static fn ($k) => is_string($k) && str_starts_with($k, 'fa'))) ?: null;
            $color = $valor['color'] ?? (current(array_filter($valor, static fn ($v) => is_string($v) && str_starts_with($v, '#'))) ?: null);

            return $icono || $color ? ['icono' => $icono, 'color' => $color] : null;
        }
        if (is_string($valor) && $valor !== '') {
            $esColor = str_starts_with($valor, '#');

            return ['icono' => $esColor ? null : $valor, 'color' => $esColor ? $valor : null];
        }

        return null;
    }

    private function cabeceraApelaciones(array $d, string $ident): array
    {
        foreach (['certificado_envio', 'ebook'] as $k) {
            $d[$k] = $this->docApelaciones($d[$k] ?? null, $ident);
        }
        $d['texto'] = array_values(array_map(fn ($t) => [
            'id' => $t['id'] ?? null,
            'doc_principal' => self::iconoApelaciones($t['doc_principal'] ?? null),
            'doc' => $this->docApelaciones($t['doc'] ?? null, $ident),
            'fecha' => $t['fecha'] ?? null,
            'referencia' => $t['referencia'] ?? null,
        ], array_filter($d['texto'] ?? [], 'is_array')));
        $d['anexo'] = array_values(array_map(fn ($a) => [
            'id' => $a['id'] ?? null,
            'doc' => $this->docApelaciones($a['doc'] ?? null, $ident),
            'codigo' => isset($a['codigo']) ? (string) $a['codigo'] : null,
            'tipo_documento' => trim((string) ($a['tipo_documento'] ?? '')) ?: null,
            'cantidad' => isset($a['cantidad']) ? (string) $a['cantidad'] : null,
            'observacion_documento' => $a['observacion_documento'] ?? null,
        ], array_filter($d['anexo'] ?? [], 'is_array')));
        $primera = $d['expediente_primera'] ?? null;
        $d['expediente_primera'] = is_array($primera) && $primera ? $primera : null;

        return $d;
    }

    /** consultar_movimientos_apelaciones: `doc` pasa a `documentos` y el `doc` de cada anexo del movimiento queda como URL absoluta. */
    private function seccionesApelaciones(array $mov, string $ident): array
    {
        $movimientos = [];
        foreach ($mov['movimientos'] ?? [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $crudos = $item['doc'] ?? [];
            unset($item['doc']);
            if (is_string($crudos) || (is_array($crudos) && !array_is_list($crudos))) {
                $crudos = [$crudos];
            }
            $item['documentos'] = array_values(array_filter(array_map(fn ($c) => $this->docApelaciones($c, $ident), (array) $crudos)));
            $anexos = [];
            foreach ($item['anexo'] ?? [] as $a) {
                if (is_array($a)) {
                    $doc = $this->docApelaciones($a['doc'] ?? null, $ident);
                    $anexos[] = ['doc' => $doc['url'] ?? null, 'color' => $a['color'] ?? ($doc['color'] ?? null)] + $a;
                }
            }
            $item['anexo'] = $anexos;
            $geo = $item['georeferencia'] ?? null;
            $item['georeferencia'] = is_array($geo) && $geo ? $geo : null;
            $movimientos[] = $item;
        }

        return [
            'movimientos' => $movimientos,
            'liquidantes' => array_values(array_filter($mov['liquidantes'] ?? [], 'is_array')),
            'exhortos' => array_values(array_filter($mov['exhortos'] ?? [])),
            // El proveedor lo escribió con la errata `incompentencia`.
            'incompetencia' => array_values(array_filter($mov['incompetencia'] ?? $mov['incompentencia'] ?? [])),
        ];
    }

    private function seccionesDe(string $materia, array $mov, string $ident, int $cuaderno): array
    {
        if ($materia === 'apelaciones') {
            return $this->seccionesApelaciones($mov, $ident);
        }
        $cfg = self::CONFIG[$materia];
        $s = [];
        foreach ($cfg['secciones'] as $k) {
            $s[$k] = $mov[$k] ?? ($k === 'relaciones' ? ($mov['Relaciones'] ?? []) : []);
            $s[$k] = is_array($s[$k]) ? $s[$k] : [];
        }

        // Trámites: `doc` pasa a `documentos` con url/tipo/color, y los anexos resuelven su URL.
        $clave = ['civil' => 'historia', 'cobranza' => 'historia', 'familia' => 'movimientos', 'laboral' => 'movimiento', 'penal' => 'historia'][$materia];
        foreach ($s[$clave] as $i => $item) {
            $docs = $item['doc'] ?? null;
            unset($item['doc']);
            $item['documentos'] = $materia === 'penal'
                ? $this->documentosPenal($docs, $ident)
                : $this->documentosTramite($docs, $ident, $cuaderno);
            foreach ($item['anexo'] ?? [] as $j => $a) {
                $item['anexo'][$j]['doc'] = $this->urlDocumento($a['doc'] ?? null, $ident, $cuaderno);
            }
            if ($materia === 'cobranza') {
                $desc = $item['descripcion_tramite'] ?? null;
                $item['descripcion_tramite_doc'] = null;
                if (is_array($desc)) {
                    $item['descripcion_tramite_doc'] = $this->urlDocumento($desc['doc']['ruta'] ?? null, $ident, $cuaderno);
                    $item['descripcion_tramite'] = $desc['descripcion'] ?? null;
                }
                $georref = $item['georref'] ?? null;
                unset($item['georref']);
                $item['georeferencia'] = is_array($georref) && $georref ? $georref : null;
            }
            $s[$clave][$i] = $item;
        }

        if ($materia === 'civil') {
            foreach ($s['escritos_resolver'] as $i => $e) {
                $s['escritos_resolver'][$i]['doc'] = $this->urlDocumento($e['doc'] ?? null, $ident, $cuaderno);
                foreach ($e['anexo'] ?? [] as $j => $a) {
                    $s['escritos_resolver'][$i]['anexo'][$j]['doc'] = $this->urlDocumento($a['doc'] ?? null, $ident, $cuaderno);
                }
            }
            foreach ($s['piezas_exhorto'] as $i => $p) {
                $s['piezas_exhorto'][$i]['doc'] = $this->urlDocumento($p['doc'] ?? null, $ident, $cuaderno);
            }
            foreach ($s['exhortos'] as $i => $x) {
                foreach ($x['rol_destino'] ?? [] as $j => $rd) {
                    foreach ($rd['roles'] ?? [] as $k => $r) {
                        $s['exhortos'][$i]['rol_destino'][$j]['roles'][$k]['doc'] = $this->urlDocumento($r['doc'] ?? null, $ident, $cuaderno);
                    }
                }
            }
        }
        if ($materia === 'cobranza') {
            foreach ($s['liquidacion'] as $i => $l) {
                $s['liquidacion'][$i]['liquidacion'] = $this->urlDocumento($l['liquidacion'] ?? null, $ident, $cuaderno);
            }
        }
        return $s;
    }

    /** `doc` llega como string, lista de strings o lista de {doc|doc2, color}. @return list<array{url:string,tipo:string,color:?string}> */
    private function documentosTramite(mixed $doc, string $ident, int $cuaderno): array
    {
        if (!$doc) {
            return [];
        }
        $crudos = [];
        if (is_string($doc)) {
            $crudos[] = [$doc, 'principal', null];
        } else {
            foreach ($doc as $i => $e) {
                if (is_string($e) && $e !== '') {
                    $crudos[] = [$e, $i === 0 ? 'principal' : 'certificado', null];
                } elseif (is_array($e)) {
                    $color = $e['color'] ?? null;
                    if (!empty($e['doc'])) {
                        $crudos[] = [$e['doc'], 'principal', $color];
                    }
                    if (!empty($e['doc2'])) {
                        $crudos[] = [$e['doc2'], 'certificado', $color];
                    }
                }
            }
        }
        $out = [];
        foreach ($crudos as [$crudo, $tipo, $color]) {
            if ($url = $this->urlDocumento($crudo, $ident, $cuaderno)) {
                $out[] = ['url' => $url, 'tipo' => $tipo, 'color' => $color];
            }
        }
        return $out;
    }

    private function documentosPenal(mixed $doc, string $ident): array
    {
        if (is_string($doc)) {
            $doc = [['doc' => $doc]];
        }
        $out = [];
        foreach ($doc ?: [] as $e) {
            if (is_array($e) && ($url = $this->urlDocumento($e['doc'] ?? null, $ident, 1))) {
                $out[] = ['url' => $url, 'tipo' => 'principal', 'color' => $e['color'] ?? null];
            }
        }
        return $out;
    }

    private function urlDocumento(?string $doc, string $ident, int $cuaderno): ?string
    {
        if (!$doc) {
            return null;
        }
        if (preg_match('#^https?://#i', $doc)) {
            return $doc;
        }
        return sprintf('%s/public/%s/%d/%s', $this->base, rawurlencode($ident), $cuaderno, rawurlencode($doc));
    }

    // ───────────────────────── Documentos ─────────────────────────

    /**
     * Abre en streaming un PDF de /public/... del proveedor. Solo acepta URLs del mismo host que la
     * API y de la ruta /public/ (evita que sirva de proxy abierto), y rehace la petición contra la base.
     */
    public function abrirDocumento(string $url): ResponseInterface
    {
        $base = parse_url($this->base);
        $pedido = parse_url(trim($url));
        $ruta = $pedido['path'] ?? '';
        // El espejo de edapi sirve los documentos bajo su propio prefijo (/api/v1/pjud/public/...).
        $prefijo = rtrim($base['path'] ?? '', '/') . '/public/';
        if (
            !in_array($pedido['scheme'] ?? '', ['http', 'https'], true)
            || ($pedido['host'] ?? null) !== ($base['host'] ?? '')
            || ($pedido['port'] ?? null) !== ($base['port'] ?? null)
            || !str_starts_with($ruta, $prefijo)
            || str_contains($ruta, '..')
        ) {
            throw new PjudApiException('La URL no corresponde a un documento del PJUD.');
        }
        $destino = $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '') . $ruta . (isset($pedido['query']) ? '?' . $pedido['query'] : '');
        try {
            $cabeceras = $this->modoEdapi ? $this->edapi->cabecerasApi() : ($this->clientKey !== '' ? ['x-client-key' => $this->clientKey] : []);
            $resp = $this->http->get($destino, ['headers' => $cabeceras, 'stream' => true]);
        } catch (GuzzleException $e) {
            throw new PjudApiException('No se pudo conectar con el PJUD para traer el documento.', 0, $e);
        }
        if ($resp->getStatusCode() === 404) {
            throw new PjudNoEncontrado('El PJUD no tiene este documento.');
        }
        if ($resp->getStatusCode() >= 400) {
            throw new PjudApiException('El PJUD respondió HTTP ' . $resp->getStatusCode() . ' al pedir el documento.');
        }
        return $resp;
    }
}
