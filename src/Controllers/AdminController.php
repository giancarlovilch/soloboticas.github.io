<?php

require_once __DIR__ . '/../Core/Controller.php';
require_once __DIR__ . '/../Services/AdminService.php';
require_once __DIR__ . '/../Services/AuthService.php';
require_once __DIR__ . '/../Repositories/AdminRepository.php';
require_once __DIR__ . '/../Middleware/AuthMiddleware.php';

class AdminController extends Controller
{
    private AdminService $service;

    public function __construct()
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $this->service = new AdminService();
    }

    /**
     * Acepta ADMIN tanto por sesión PHP (browser) como por JWT Bearer (Python/API).
     */
    private function middlewareAdmin(): void
    {
        // Primero intentamos Bearer token (para Python)
        $auth = '';
        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            $auth = $headers['Authorization'] ?? $headers['authorization'] ?? '';
        }
        if (empty($auth)) {
            $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        }

        if (str_starts_with($auth, 'Bearer ')) {
            $payload = AuthMiddleware::requireAdmin();
            return;
        }

        // Fallback: sesión PHP para el browser
        if (!isset($_SESSION['user_rol']) || $_SESSION['user_rol'] !== 'ADMIN') {
            $isApi = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
                  || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

            if ($isApi) {
                $this->error('Sesión expirada o privilegios insuficientes', 401);
            }

            header('Location: ' . APP_BASE_PATH . '/login');
            exit;
        }
    }

    /**
     * Carga la vista principal del Dashboard y gestiona la carga de datos para edición[cite: 18]
     */
    /**
     * Carga la vista principal del Dashboard y gestiona la carga de datos para edición
     */
    public function index(): void
    {
        $this->middlewareAdmin();

        $page = $_GET['page'] ?? 'home';
        $p = null; // Mochila de datos del postulante
        $catalogos = []; // Mochila para los selects de la base de datos

        // Resumen de estrellas del mes (widget del home)
        $homeEstrellas = null;
        // Últimas corridas de sincronización de productos (widget del home)
        $homeSyncLog = [];
        if ($page === 'home') {
            require_once __DIR__ . '/../Repositories/EstrellaRepository.php';
            $rows = (new EstrellaRepository())->getEstrellasTodos(date('Y-m-01'), date('Y-m-t'));
            $totRojas = array_sum(array_column($rows, 'rojas'));
            $totAzules = array_sum(array_column($rows, 'azules'));
            $enRiesgo = array_filter($rows, fn($r) => (float)$r['rojas'] > (float)$r['azules']);
            usort($enRiesgo, fn($a, $b) => ((float)$b['rojas'] - (float)$b['azules']) <=> ((float)$a['rojas'] - (float)$a['azules']));
            $homeEstrellas = [
                'rojas' => $totRojas, 'azules' => $totAzules,
                'en_riesgo' => array_slice($enRiesgo, 0, 5), 'total_personal' => count($rows),
            ];

            require_once __DIR__ . '/../Core/Database.php';
            $homeSyncLog = \Database::getConnection()->query("
                SELECT sl.id, sl.id_local, l.descripcion AS local_nombre,
                       sl.total_productos, sl.productos_nuevos, sl.duracion_ms,
                       sl.estado, sl.mensaje, sl.creado_en
                FROM producto_referencia_sync_log sl
                INNER JOIN local l ON l.id_local = sl.id_local
                ORDER BY sl.creado_en DESC
                LIMIT 3
            ")->fetchAll();
        }

        // Si la página es update, cargamos el detalle y los catálogos reales[cite: 14]
        if ($page === 'update' && isset($_GET['id'])) {
            $id = (int)$_GET['id'];
            $repo = new AdminRepository();

            // 1. Obtenemos la información completa del postulante[cite: 14]
            $p = $repo->obtenerDetalleCompleto($id);

            // 2. Cargamos los catálogos reales para los selects dinámicos[cite: 14]
            $catalogos = [
                'generos'    => $repo->obtenerCatalogo('genero'),
                'viviendas'  => $repo->obtenerCatalogo('situacion_vivienda'),
                'puestos'    => $repo->obtenerCatalogo('puesto'),
                'etapas'     => $repo->obtenerCatalogo('etapa'),
                'skills'     => $repo->obtenerCatalogo('skill'),
                'niveles'    => $repo->obtenerCatalogo('nivel'),
                'tipos_est'  => $repo->obtenerCatalogo('tipo_estudio'),
                'estados_est' => $repo->obtenerCatalogo('estado'),
                'instituciones' => $repo->obtenerCatalogo('institucion'),
                'roles'          => $repo->obtenerCatalogo('rol'),
                'tipos_personal' => $repo->getTiposPersonal(),
            ];

            error_log("DEBUG: Cargando detalle y catálogos para ID: $id.");
        }

        // Datos para la página de economía
        $economiaDatos = null;
        if ($page === 'economia') {
            require_once __DIR__ . '/../Core/Database.php';
            $db = \Database::getConnection();

            $ecoMes  = $_GET['mes']        ?? date('Y-m');
            $ecoPid  = isset($_GET['trabajador']) ? (int)$_GET['trabajador'] : 0;
            $ecoTipo = $_GET['tipo']       ?? '';
            if (!preg_match('/^\d{4}-\d{2}$/', $ecoMes)) $ecoMes = date('Y-m');
            [$ecoAnio, $ecoNmes] = explode('-', $ecoMes);
            $ecoDesde = "{$ecoAnio}-{$ecoNmes}-01";
            $ecoHasta = date('Y-m-t', strtotime($ecoDesde));

            $ecoWhere  = "DATE(pp.fecha_pago) BETWEEN :desde AND :hasta";
            $ecoParams = ['desde' => $ecoDesde, 'hasta' => $ecoHasta];
            if ($ecoPid)  { $ecoWhere .= " AND pp.postulante_beneficiario_id = :pid"; $ecoParams['pid'] = $ecoPid; }
            if ($ecoTipo) { $ecoWhere .= " AND pp.tipo_pago = :tipo"; $ecoParams['tipo'] = $ecoTipo; }

            $stmtPagos = $db->prepare(
                "SELECT pp.id_pago_personal, pp.monto, pp.tipo_pago, pp.estado,
                        pp.fecha_pago, pp.numero_operacion,
                        sc.fecha_operacion, sc.turno_id,
                        l.descripcion  AS local_desc,
                        ca.descripcion AS caja_desc,
                        pb.nombres     AS beneficiario_nombre,
                        pe.nombres     AS emisor_nombre
                 FROM pago_personal pp
                 INNER JOIN sesion_caja sc ON sc.id_sesion     = pp.sesion_id
                 INNER JOIN caja ca        ON ca.id_caja       = sc.caja_id
                 INNER JOIN local l        ON l.id_local       = ca.local_id
                 INNER JOIN postulante pb  ON pb.id_postulante = pp.postulante_beneficiario_id
                 INNER JOIN postulante pe  ON pe.id_postulante = pp.postulante_emisor_id
                 WHERE {$ecoWhere}
                 ORDER BY pp.fecha_pago DESC"
            );
            $stmtPagos->execute($ecoParams);
            $ecoPagos = $stmtPagos->fetchAll();

            // Incluir pagos a personal registrados como corrección en cuadres cerrados
            $ajWhere  = "ae.tipo = 'PERSONAL'
                         AND DATE(sc.fecha_operacion) BETWEEN :desde AND :hasta";
            $ajParams = ['desde' => $ecoDesde, 'hasta' => $ecoHasta];
            if ($ecoPid)  { $ajWhere .= " AND ae.ref_id = :pid";       $ajParams['pid']  = $ecoPid; }
            if ($ecoTipo) { $ajWhere .= " AND ae.tipo_pago = :tipo";   $ajParams['tipo'] = $ecoTipo; }

            $stmtAj = $db->prepare(
                "SELECT ae.id_ajuste AS id_pago_personal,
                        ae.monto,
                        COALESCE(ae.tipo_pago, 'OTROS') AS tipo_pago,
                        'AJUSTE_CUADRE'                 AS estado,
                        ae.accion,
                        sc.fecha_operacion              AS fecha_pago,
                        ae.descripcion                  AS numero_operacion,
                        sc.fecha_operacion, sc.turno_id,
                        l.descripcion  AS local_desc,
                        ca.descripcion AS caja_desc,
                        pb.nombres     AS beneficiario_nombre,
                        pe.nombres     AS emisor_nombre
                 FROM ajuste_esperado ae
                 INNER JOIN sesion_caja sc ON sc.id_sesion     = ae.sesion_id
                 INNER JOIN caja ca        ON ca.id_caja       = sc.caja_id
                 INNER JOIN local l        ON l.id_local       = ca.local_id
                 INNER JOIN postulante pb  ON pb.id_postulante = ae.ref_id
                 INNER JOIN postulante pe  ON pe.id_postulante = ae.postulante_id
                 WHERE {$ajWhere}
                 ORDER BY sc.fecha_operacion DESC"
            );
            $stmtAj->execute($ajParams);
            $ajPagos = $stmtAj->fetchAll();

            // Unir y ordenar por fecha descendente
            $ecoPagos = array_merge($ecoPagos, $ajPagos);
            usort($ecoPagos, fn($a, $b) => strcmp($b['fecha_pago'], $a['fecha_pago']));

            $ecoTrabajadores = $db->query(
                "SELECT p.id_postulante AS id, p.nombres AS nombre
                 FROM postulante p INNER JOIN usuario u ON u.postulante_id = p.id_postulante
                 WHERE u.activo = 1 ORDER BY p.nombres"
            )->fetchAll();

            // ── Ingresos diarios (cálculo en tiempo real) ─────
            $slotsWhere  = "hs.fecha_dia BETWEEN :desde AND :hasta AND rh.codigo IN ('CAJERA','VENDEDORA','ALMACENERA','ABASTECIMIENTO','INVENTARIO','COMPRAS','AUDITORIA')";
            $slotsParams = ['desde' => $ecoDesde, 'hasta' => $ecoHasta];
            if ($ecoPid) { $slotsWhere .= " AND hs.postulante_id = :pid"; $slotsParams['pid'] = $ecoPid; }

            $stmtSlots = $db->prepare(
                "SELECT hs.id_slot, hs.fecha_dia, hs.turno_id, hs.local_id,
                        hs.postulante_id,
                        rh.codigo      AS rol_codigo,
                        rh.descripcion AS rol_desc,
                        l.descripcion  AS local_desc,
                        p.nombres      AS trabajador_nombre
                 FROM horario_slot hs
                 INNER JOIN rol_horario rh ON hs.rol_horario_id = rh.id_rol_horario
                 INNER JOIN local l        ON hs.local_id       = l.id_local
                 INNER JOIN postulante p   ON p.id_postulante   = hs.postulante_id
                 LEFT JOIN asistencia a    ON a.postulante_id   = hs.postulante_id
                                          AND a.fecha           = hs.fecha_dia
                                          AND (a.turno_id = hs.turno_id OR a.turno_id IS NULL)
                                          AND a.estado != 'FALTA'
                 WHERE {$slotsWhere}
                   AND hs.fecha_dia <= CURDATE()
                   AND NOT EXISTS (
                       SELECT 1 FROM asistencia af
                       WHERE af.postulante_id = hs.postulante_id
                         AND af.fecha         = hs.fecha_dia
                         AND (af.turno_id = hs.turno_id OR af.turno_id IS NULL)
                         AND af.estado = 'FALTA'
                   )
                 ORDER BY hs.fecha_dia DESC, p.nombres ASC, hs.turno_id DESC"
            );
            $stmtSlots->execute($slotsParams);
            $ecoSlots = $stmtSlots->fetchAll();

            $getBase = function(string $rol, string $fecha) use ($db): float {
                $s = $db->prepare(
                    "SELECT monto FROM tarifa_base_rol
                     WHERE rol_codigo = :rol AND fecha_vigencia <= :fecha
                     ORDER BY fecha_vigencia DESC LIMIT 1"
                );
                $s->execute(['rol' => $rol, 'fecha' => $fecha]);
                return (float)($s->fetchColumn() ?: 0);
            };

            $getBono = function(string $tipo, float $metrica, string $fecha) use ($db): float {
                if ($metrica <= 0) return 0.0;
                $s = $db->prepare(
                    "SELECT monto_bono FROM configuracion_bono
                     WHERE tipo = :tipo
                       AND fecha_vigencia = (
                           SELECT MAX(fecha_vigencia) FROM configuracion_bono
                           WHERE tipo = :tipo2 AND fecha_vigencia <= :fecha
                       )
                       AND :metrica >= desde
                       AND (:metrica2 <= hasta OR hasta IS NULL)
                     LIMIT 1"
                );
                $s->execute(['tipo'=>$tipo,'tipo2'=>$tipo,'fecha'=>$fecha,'metrica'=>$metrica,'metrica2'=>$metrica]);
                return (float)($s->fetchColumn() ?: 0);
            };

            $getSesionParticipante = function(int $pid, string $rolPart, int $localId, int $turnoId, string $fecha) use ($db): ?array {
                $s = $db->prepare(
                    "SELECT sc.id_sesion, dc.num_operaciones_bcp,
                            ca.descripcion AS caja_desc,
                            COALESCE(rv.monto, 0) + COALESCE((
                                SELECT SUM(cv.monto_nuevo - cv.monto_anterior)
                                FROM correccion_venta cv WHERE cv.sesion_id = sc.id_sesion
                            ), 0) AS ventas
                     FROM sesion_participante sp
                     INNER JOIN sesion_caja sc ON sc.id_sesion   = sp.sesion_id
                     INNER JOIN caja ca        ON ca.id_caja     = sc.caja_id
                     LEFT JOIN detalle_cuadre dc ON dc.sesion_id = sc.id_sesion
                     LEFT JOIN reporte_venta rv  ON rv.sesion_id = sc.id_sesion
                     WHERE sp.postulante_id    = :pid
                       AND sp.rol_participacion = :rol
                       AND ca.local_id         = :lid
                       AND sc.turno_id         = :tid
                       AND sc.fecha_operacion  = :fecha
                     LIMIT 1"
                );
                $s->execute(['pid'=>$pid,'rol'=>$rolPart,'lid'=>$localId,'tid'=>$turnoId,'fecha'=>$fecha]);
                $r = $s->fetch();
                return $r ?: null;
            };

            // ── Bono por tiempo de servicio por trabajador (S/0.20 × meses) ──
            $servicioBonoMap = [];
            $workerIds = array_unique(array_column($ecoSlots, 'postulante_id'));
            if (!empty($workerIds)) {
                $inListS = implode(',', array_map('intval', $workerIds));
                $fiRows  = $db->query(
                    "SELECT id_postulante, fecha_ingreso FROM postulante WHERE id_postulante IN ($inListS)"
                )->fetchAll();
                foreach ($fiRows as $fr) {
                    $fi = $fr['fecha_ingreso'];
                    if (!$fi) continue;
                    $dtI = new DateTime($fi);
                    $dtR = new DateTime($ecoDesde);
                    if ($dtR > $dtI) {
                        $diff = $dtI->diff($dtR);
                        $meses = $diff->y * 12 + $diff->m;
                        $servicioBonoMap[(int)$fr['id_postulante']] = round($meses * 0.20, 2);
                    }
                }
            }

            // ── Bono estudios por trabajador ──────────────────
            $estudioBonoMap  = [];
            $estudioInfoMap  = [];
            // Cargar montos vigentes desde BD (fallback a hardcoded si tabla no existe o vacía)
            $estBonoRef = [3 => [0 => 3.0, 1 => 6.0, 2 => 9.0], 2 => [0 => 2.0, 1 => 4.0, 2 => 6.0]];
            try {
                $estBonoRows = $db->query(
                    "SELECT b1.tipo_id, b1.avanzado, b1.monto
                     FROM bono_estudio_config b1
                     WHERE b1.fecha_vigencia = (
                         SELECT MAX(b2.fecha_vigencia) FROM bono_estudio_config b2
                         WHERE b2.tipo_id = b1.tipo_id AND b2.avanzado = b1.avanzado
                           AND b2.fecha_vigencia <= CURDATE()
                     )"
                )->fetchAll();
                foreach ($estBonoRows as $ebr) {
                    $estBonoRef[(int)$ebr['tipo_id']][(int)$ebr['avanzado']] = (float)$ebr['monto'];
                }
            } catch (\Exception $e) { /* tabla aún no existe, usa fallback */ }
            if (!empty($workerIds)) {
                $inList = implode(',', array_map('intval', $workerIds));
                $estRows = $db->query(
                    "SELECT e.postulante_id, e.tipo_id, e.estado_id,
                            te.descripcion AS tipo_desc, es.descripcion AS estado_desc
                     FROM estudio e
                     INNER JOIN tipo_estudio te ON te.id_tipo   = e.tipo_id
                     INNER JOIN estado es       ON es.id_estado = e.estado_id
                     WHERE e.postulante_id IN ($inList) AND e.tipo_id IN (2,3)
                     ORDER BY e.tipo_id DESC, e.estado_id ASC"
                )->fetchAll();
                $seen = [];
                foreach ($estRows as $r) {
                    $pid = (int)$r['postulante_id'];
                    if (isset($seen[$pid])) continue;
                    $seen[$pid] = true;
                    $estadoId = (int)$r['estado_id'];
                    $avanzado = $estadoId === 3 ? 2 : ($estadoId === 1 ? 1 : 0);
                    $tipo     = (int)$r['tipo_id'];
                    $estudioBonoMap[$pid] = $estBonoRef[$tipo][$avanzado] ?? 0.0;
                    $estudioInfoMap[$pid] = $r;
                }
            }
            $ecoEstudioInfo = $ecoPid ? ($estudioInfoMap[$ecoPid] ?? null) : null;

            // ── Pago por supervisión: S/ monto_dia × turno trabajado dentro del periodo asignado ──
            $supervisorPeriodos = [];
            if (!empty($workerIds)) {
                $inListSup = implode(',', array_map('intval', $workerIds));
                $supRows = $db->query(
                    "SELECT postulante_id, fecha_desde, fecha_hasta, monto_dia
                     FROM supervisor_periodo WHERE postulante_id IN ($inListSup)"
                )->fetchAll();
                foreach ($supRows as $sr) {
                    $supervisorPeriodos[(int)$sr['postulante_id']][] = $sr;
                }
            }
            $getSupervisorPago = function(int $pid, string $fecha) use ($supervisorPeriodos): float {
                foreach ($supervisorPeriodos[$pid] ?? [] as $per) {
                    if ($fecha >= $per['fecha_desde'] && ($per['fecha_hasta'] === null || $fecha <= $per['fecha_hasta'])) {
                        return (float)$per['monto_dia'];
                    }
                }
                return 0.0;
            };
            $ecoSupervisorPeriodos = $ecoPid ? ($supervisorPeriodos[$ecoPid] ?? []) : [];

            $ecoIngresos = [];
            $ecoTotalIngresos = 0.0;
            $ecoTotalBonos    = 0.0;

            foreach ($ecoSlots as $slot) {
                $rol     = $slot['rol_codigo'];
                $fecha   = $slot['fecha_dia'];
                $base    = $getBase($rol, $fecha);
                $bonoV   = 0.0; $bonoO = 0.0;
                $cajaDesc = null;

                if (in_array($rol, ['CAJERA','VENDEDORA'])) {
                    $sesion = $getSesionParticipante($slot['postulante_id'], $rol, $slot['local_id'], $slot['turno_id'], $fecha);
                    if ($sesion) {
                        $cajaDesc = $sesion['caja_desc'] ?? null;
                        if ($rol === 'CAJERA') {
                            $ops   = (float)($sesion['num_operaciones_bcp'] ?? 0);
                            $bonoO = $getBono('OPERACIONES_BCP', $ops, $fecha);
                        } else {
                            $bonoV = $getBono('VENTAS', (float)($sesion['ventas'] ?? 0), $fecha);
                        }
                    }
                }

                $bonoE = $estudioBonoMap[$slot['postulante_id']] ?? 0.0;
                $bonoS = ($servicioBonoMap[$slot['postulante_id']] ?? 0.0) + $getSupervisorPago($slot['postulante_id'], $fecha);
                $total = $base + $bonoV + $bonoO + $bonoE + $bonoS;
                $ecoTotalIngresos += $total;
                $ecoTotalBonos    += $bonoV + $bonoO + $bonoE + $bonoS;
                $ecoIngresos[] = array_merge($slot, ['base'=>$base,'bono_v'=>$bonoV,'bono_o'=>$bonoO,'bono_e'=>$bonoE,'bono_s'=>$bonoS,'total'=>$total,'caja_desc'=>$cajaDesc]);
            }

            // ── Tarifas y bonos vigentes (sección informativa) ──
            $hoyStr = date('Y-m-d');
            $stmtTar = $db->prepare(
                "SELECT t1.* FROM tarifa_base_rol t1
                 WHERE t1.fecha_vigencia = (
                     SELECT MAX(t2.fecha_vigencia) FROM tarifa_base_rol t2
                     WHERE t2.rol_codigo = t1.rol_codigo AND t2.fecha_vigencia <= :hoy
                 )
                 ORDER BY FIELD(t1.rol_codigo,'CAJERA','VENDEDORA','ALMACENERA','ABASTECIMIENTO','INVENTARIO','COMPRAS','AUDITORIA')"
            );
            $stmtTar->execute(['hoy' => $hoyStr]);
            $ecoTarifasInfo = [];
            foreach ($stmtTar->fetchAll() as $t) $ecoTarifasInfo[$t['rol_codigo']] = $t;

            $ecoBonosVInfo = []; $ecoBonosOInfo = [];
            foreach (['VENTAS' => 'ecoBonosVInfo', 'OPERACIONES_BCP' => 'ecoBonosOInfo'] as $tipo => $varName) {
                $vigMax = $db->prepare("SELECT MAX(fecha_vigencia) FROM configuracion_bono WHERE tipo = :tipo AND fecha_vigencia <= :hoy");
                $vigMax->execute(['tipo' => $tipo, 'hoy' => $hoyStr]);
                $fechaVig = $vigMax->fetchColumn();
                if ($fechaVig) {
                    $stmtB = $db->prepare("SELECT * FROM configuracion_bono WHERE tipo = :tipo AND fecha_vigencia = :vig ORDER BY desde ASC");
                    $stmtB->execute(['tipo' => $tipo, 'vig' => $fechaVig]);
                    $$varName = $stmtB->fetchAll();
                }
            }

            $ecoBonoEstudioMonto  = $ecoPid ? ($estudioBonoMap[$ecoPid]  ?? 0.0) : 0.0;
            $ecoBonoServicioMonto = $ecoPid ? ($servicioBonoMap[$ecoPid] ?? 0.0) : 0.0;
            $ecoNombreTrabajador = '';
            if ($ecoPid) {
                foreach ($ecoTrabajadores as $t) {
                    if ((int)$t['id'] === $ecoPid) { $ecoNombreTrabajador = $t['nombre']; break; }
                }
            }
            $ecoMesActual = date('Y-m');

            require_once __DIR__ . '/../Repositories/DescuentoRepository.php';
            $ecoPenalidades = (new DescuentoRepository())->listar($ecoMes, $ecoPid ?: null);

            $economiaDatos = compact(
                'ecoPagos','ecoTrabajadores','ecoMes','ecoMesActual','ecoPid','ecoTipo',
                'ecoIngresos','ecoTotalIngresos','ecoTotalBonos','ecoEstudioInfo',
                'ecoTarifasInfo','ecoBonosVInfo','ecoBonosOInfo','ecoBonoEstudioMonto',
                'ecoBonoServicioMonto','ecoNombreTrabajador','ecoSupervisorPeriodos',
                'estBonoRef','ecoPenalidades'
            );
        }

        // Datos para la página de actividades (estrellas del equipo + catálogo de tareas + tasa roja)
        if ($page === 'actividades') {
            require_once __DIR__ . '/../Core/Database.php';
            require_once __DIR__ . '/../Repositories/EstrellaRepository.php';
            $db = \Database::getConnection();
            $estrellaRepo = new EstrellaRepository();

            $actMes = $_GET['mes'] ?? date('Y-m');
            if (!preg_match('/^\d{4}-\d{2}$/', $actMes)) $actMes = date('Y-m');
            [$actAnio, $actNmes] = explode('-', $actMes);
            $actDesde = "{$actAnio}-{$actNmes}-01";
            $actHasta = date('Y-m-t', strtotime($actDesde));
            $actMesActual = date('Y-m');

            $actEstrellas        = $estrellaRepo->getEstrellasTodos($actDesde, $actHasta);
            $actTareasLimpieza   = $estrellaRepo->getTareasTodas();
            $actTasaRojaHistorial = $estrellaRepo->getTasaRojaHistorial();
            $actTasaRojaVigente   = $estrellaRepo->getTasaRojaVigente();
            $actLocalesLimpieza     = $estrellaRepo->getLocalesLimpieza();
            $actMatrizValores       = $estrellaRepo->getMatrizValores();
            $actValoresLocalHistorial = $estrellaRepo->getValoresLocalHistorial();
            $actVotosLegado         = $estrellaRepo->getSlotsLegado($actDesde, $actHasta);

            // Reporte detallado de un trabajador puntual (equivalente admin de /staff/estrellas/resumen)
            $actTrabajadorId = isset($_GET['trabajador']) ? (int)$_GET['trabajador'] : 0;
            $actTrabajadorNombre = null;
            $actDetalleTareas = [];
            $actDetalleTurnos = [];
            $actDetalleEstrellas = null;
            if ($actTrabajadorId > 0) {
                foreach ($actEstrellas as $e) {
                    if ($e['id'] === $actTrabajadorId) { $actTrabajadorNombre = $e['nombre']; break; }
                }
                if ($actTrabajadorNombre !== null) {
                    $actDetalleEstrellas = $estrellaRepo->getEstrellas($actTrabajadorId, $actDesde, $actHasta);
                    $actDetalleTareas    = $estrellaRepo->getDetalleTareasRecibidas($actTrabajadorId, $actDesde, $actHasta);
                    $actDetalleTurnos    = $estrellaRepo->getDetalleTurnos($actTrabajadorId, $actDesde, $actHasta);
                } else {
                    $actTrabajadorId = 0;
                }
            }

            $actividadesDatos = compact(
                'actMes','actMesActual','actDesde','actHasta',
                'actEstrellas','actTareasLimpieza','actTasaRojaHistorial','actTasaRojaVigente',
                'actLocalesLimpieza','actMatrizValores','actValoresLocalHistorial','actVotosLegado',
                'actTrabajadorId','actTrabajadorNombre','actDetalleEstrellas',
                'actDetalleTareas','actDetalleTurnos'
            );
        }

        // Datos para la página de bancos
        if ($page === 'bancos') {
            require_once __DIR__ . '/../Core/Database.php';
        }

        // Datos para la gestión de horarios admin
        $horarioFecha    = null;
        $horarioSlots    = [];
        $horarioHistorial = [];
        if ($page === 'horario') {
            require_once __DIR__ . '/../Repositories/HorarioRepository.php';
            $horarioRepo  = new HorarioRepository();

            $validaFecha = fn($v, $def) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? $v : $def;

            $horarioFecha       = $validaFecha($_GET['fecha'] ?? date('Y-m-d'), date('Y-m-d'));
            $horarioFechaDesde  = $validaFecha($_GET['fecha_desde'] ?? $horarioFecha, $horarioFecha);
            $horarioFechaHasta  = $validaFecha($_GET['fecha_hasta'] ?? $horarioFecha, $horarioFecha);
            $horarioFiltroLocal = isset($_GET['local'])       ? (int)$_GET['local']       : 0;
            $horarioFiltroTurno = isset($_GET['turno'])       ? (int)$_GET['turno']       : 0;
            $horarioFiltroRol   = isset($_GET['rol'])         ? (int)$_GET['rol']         : 0;
            $horarioFiltroEst   = $_GET['estado']             ?? '';
            $horarioFiltroPost  = isset($_GET['trabajador'])  ? (int)$_GET['trabajador']  : 0;

            $horarioSlots = $horarioRepo->buscarSlots([
                'fecha_desde'    => $horarioFechaDesde,
                'fecha_hasta'    => $horarioFechaHasta,
                'local_id'       => $horarioFiltroLocal,
                'turno_id'       => $horarioFiltroTurno,
                'rol_horario_id' => $horarioFiltroRol,
                'estado'         => $horarioFiltroEst,
                'postulante_id'  => $horarioFiltroPost,
            ]);
            $horarioHistorial   = $horarioRepo->getSolicitudesRecientes(40);
            $horarioLocales     = $horarioRepo->getLocalesActivos();
            $horarioRoles       = $horarioRepo->getRolesHorario();
            $horarioTrabajadores = $horarioRepo->getTrabajadores();
        }

        // Datos para la página de bonos
        $bonosDatos = null;
        if ($page === 'bonos') {
            require_once __DIR__ . '/../Core/Database.php';
            $db = \Database::getConnection();
            $tarifas  = $db->query("SELECT * FROM tarifa_base_rol ORDER BY rol_codigo, fecha_vigencia DESC")->fetchAll();
            $bonosV   = $db->query("SELECT * FROM configuracion_bono WHERE tipo='VENTAS' ORDER BY fecha_vigencia DESC, desde ASC")->fetchAll();
            $bonosOps = $db->query("SELECT * FROM configuracion_bono WHERE tipo='OPERACIONES_BCP' ORDER BY fecha_vigencia DESC, desde ASC")->fetchAll();
            try {
                $bonosEst = $db->query(
                    "SELECT be.*, te.descripcion AS tipo_desc
                     FROM bono_estudio_config be
                     INNER JOIN tipo_estudio te ON te.id_tipo = be.tipo_id
                     ORDER BY be.fecha_vigencia DESC, be.tipo_id, be.avanzado"
                )->fetchAll();
            } catch (\Exception $e) { $bonosEst = []; }
            require_once __DIR__ . '/../Repositories/CajaRepository.php';
            $equivSeguroBcp = (new CajaRepository())->getEquivSeguroBcp();
            $bonosDatos = compact('tarifas','bonosV','bonosOps','bonosEst','equivSeguroBcp');
        }

        // Datos para la página de certificados de trabajo
        $certificadosDatos = null;
        if ($page === 'certificados') {
            require_once __DIR__ . '/../Core/Database.php';
            require_once __DIR__ . '/../Repositories/CertificadoLaboralRepository.php';
            $db = \Database::getConnection();
            $certificados  = (new CertificadoLaboralRepository())->getTodos();
            $trabajadores  = $db->query(
                "SELECT id_postulante AS id, CONCAT(nombres, ' ', apellidos) AS nombre_completo
                 FROM postulante ORDER BY nombres, apellidos"
            )->fetchAll();
            $certificadosDatos = compact('certificados', 'trabajadores');
        }

        // Datos para la página de supervisores
        $supervisoresDatos = null;
        if ($page === 'supervisores') {
            require_once __DIR__ . '/../Core/Database.php';
            $db = \Database::getConnection();
            $supTrabajadores = $db->query(
                "SELECT p.id_postulante AS id, p.nombres AS nombre
                 FROM postulante p INNER JOIN usuario u ON u.postulante_id = p.id_postulante
                 WHERE u.activo = 1 ORDER BY p.nombres"
            )->fetchAll();
            $supPeriodos = $db->query(
                "SELECT sp.*, p.nombres AS trabajador_nombre
                 FROM supervisor_periodo sp
                 INNER JOIN postulante p ON p.id_postulante = sp.postulante_id
                 ORDER BY (sp.fecha_hasta IS NULL) DESC, sp.fecha_desde DESC"
            )->fetchAll();
            $supervisoresDatos = compact('supTrabajadores', 'supPeriodos');
        }

        // Datos para la página de la encuesta BCP de cajeras (CRUD admin)
        $ebcpDatos = null;
        if ($page === 'encuesta-bcp') {
            require_once __DIR__ . '/../Repositories/VotoBcpRepository.php';
            $votoRepo   = new VotoBcpRepository();
            $ebcpMeses  = $votoRepo->getMesesConVotos();
            $ebcpMesSel = $_GET['mes'] ?? ($ebcpMeses[0] ?? date('Y-m'));
            $ebcpVotos  = $votoRepo->getVotosAdmin($ebcpMesSel);

            // El admin también es "personal" y puede votar como cualquier trabajador
            $ebcpMesActivo   = $votoRepo->getMesEncuestado();
            $ebcpYoVote      = $ebcpMesActivo ? $votoRepo->yaVoto((int)($_SESSION['user_id'] ?? 0), $ebcpMesActivo) : false;
            $ebcpComentarios = $votoRepo->getComentariosAdmin($ebcpMesSel);
            $ebcpRanking     = $votoRepo->getRankingAprobacion($ebcpMesSel);

            $ebcpDatos = compact(
                'ebcpMeses', 'ebcpMesSel', 'ebcpVotos', 'ebcpMesActivo', 'ebcpYoVote', 'ebcpComentarios', 'ebcpRanking'
            );
        }

        // Datos para la página de penalidades/descuentos
        $penDatos = null;
        if ($page === 'penalidades') {
            require_once __DIR__ . '/../Repositories/DescuentoRepository.php';
            $db = \Database::getConnection();
            $penRepo = new DescuentoRepository();

            $penTrabajadores = $db->query(
                "SELECT p.id_postulante AS id, p.nombres AS nombre
                 FROM postulante p INNER JOIN usuario u ON u.postulante_id = p.id_postulante
                 WHERE u.activo = 1 ORDER BY p.nombres"
            )->fetchAll();

            $penMesSel = $_GET['mes'] ?? date('Y-m');
            if (!preg_match('/^\d{4}-\d{2}$/', $penMesSel)) $penMesSel = date('Y-m');
            $penLista = $penRepo->listar($penMesSel);

            $penDatos = compact('penTrabajadores', 'penMesSel', 'penLista');
        }

        // Datos para el catálogo de documentación de locales
        require_once __DIR__ . '/../Repositories/DocumentoLocalRepository.php';
        $docDatos = null;
        if ($page === 'documentos') {
            $docRepo = new DocumentoLocalRepository();
            $docDatos = [
                'tipos'      => $docRepo->getTipos(false),
                'locales'    => $docRepo->getLocales(),
                'categorias' => DocumentoLocalRepository::CATEGORIAS,
                'resumen'    => $docRepo->getResumenLocales(),
                'alertas'    => $docRepo->getProximosVencimientos(45),
            ];
        }

        // Campanita 🔔 del header: en TODAS las páginas del admin, no solo en "documentos".
        $alertaLocales = (new DocumentoLocalRepository())->getAlertaResumen();

        require_once __DIR__ . '/../../views/admin/dashboard.php';
    }

    /** POST /admin/api/deposito-kgyr */
    public function apiDepositoCrear(): void
    {
        $this->middlewareAdmin();
        $data  = $this->getAllInput();
        $banco = $data['banco'] ?? 'BCP';
        $monto = round((float)($data['monto'] ?? 0), 2);
        $ref   = trim($data['referencia'] ?? '') ?: null;
        $fecha = $data['fecha'] ?? date('Y-m-d');
        $notas = trim($data['notas'] ?? '') ?: null;

        if (!in_array($banco, ['BCP','BBVA'], true)) { $this->error('Banco inválido', 422); return; }
        if ($monto <= 0) { $this->error('El monto debe ser mayor a 0', 422); return; }

        $uid = (int)$_SESSION['user_id'];
        $db  = \Database::getConnection();
        $db->prepare("
            INSERT INTO deposito_kgyr (banco, monto, referencia, fecha, origen, registrado_por_id, notas)
            VALUES (:banco, :monto, :ref, :fecha, 'MANUAL', :uid, :notas)
        ")->execute(['banco'=>$banco,'monto'=>$monto,'ref'=>$ref,'fecha'=>$fecha,'uid'=>$uid,'notas'=>$notas]);

        $this->success('Depósito registrado', ['id' => (int)$db->lastInsertId()]);
    }

    /** POST /admin/api/deposito-kgyr/{id}/toggle */
    public function apiDepositoToggle(int $id): void
    {
        $this->middlewareAdmin();
        $db = \Database::getConnection();
        $stmt = $db->prepare("SELECT confirmado FROM deposito_kgyr WHERE id = :id");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        if (!$row) { $this->notFound('Depósito no encontrado'); return; }

        $nuevo = $row['confirmado'] ? 0 : 1;
        $db->prepare("UPDATE deposito_kgyr SET confirmado = :c WHERE id = :id")
           ->execute(['c' => $nuevo, 'id' => $id]);

        $this->success($nuevo ? 'Confirmado' : 'Marcado como pendiente', ['confirmado' => $nuevo]);
    }

    /** POST /admin/api/retiro-kgyr */
    public function apiRetiroKgyrCrear(): void
    {
        $this->middlewareAdmin();
        $data = $this->getAllInput();

        $cajaOrigenId = isset($data['caja_origen_id']) ? (int)$data['caja_origen_id'] : 0;
        $monto        = round((float)($data['monto'] ?? 0), 2);
        $banco        = $data['banco'] ?? 'BCP';
        $referencia   = trim($data['referencia'] ?? '') ?: null;
        $notas        = trim($data['notas'] ?? '') ?: null;
        $password     = $data['password'] ?? '';

        if (!$cajaOrigenId) { $this->error('Selecciona la caja de origen', 422); return; }
        if ($monto <= 0) { $this->error('El monto debe ser mayor a 0', 422); return; }
        if (!in_array($banco, ['BCP','BBVA'], true)) { $this->error('Banco inválido', 422); return; }
        if (empty($password)) { $this->error('Ingresa tu contraseña', 422); return; }

        require_once __DIR__ . '/../Repositories/AuthRepository.php';
        $adminUsername = $_SESSION['user_name'] ?? '';
        $authRepo      = new AuthRepository();
        $adminUser     = $authRepo->findByUsername($adminUsername);
        if (!$adminUser || !password_verify($password, $adminUser['password'])) {
            $this->error('Contraseña incorrecta. Operación cancelada.', 403); return;
        }

        require_once __DIR__ . '/../Repositories/CajaRepository.php';
        $repo = new CajaRepository();
        $id   = $repo->registrarRetiroKgyr($cajaOrigenId, $monto, $banco, $referencia, $notas, (int)$_SESSION['user_id']);

        $this->success('Retiro registrado', ['id' => $id]);
    }

    /** POST /admin/api/retiro-kgyr/{id}/anular */
    public function apiRetiroKgyrAnular(int $id): void
    {
        $this->middlewareAdmin();
        $data     = $this->getAllInput();
        $password = $data['password'] ?? '';
        if (empty($password)) { $this->error('Ingresa tu contraseña', 422); return; }

        require_once __DIR__ . '/../Repositories/CajaRepository.php';
        $repo   = new CajaRepository();
        $result = $repo->anularRetiroKgyr($id, (int)$_SESSION['user_id'], $password);

        if ($result !== true) { $this->error($result, 422); return; }
        $this->success('Retiro anulado');
    }

    /** POST /admin/api/retiro-kgyr/{id}/confirmar-directo */
    public function apiRetiroKgyrConfirmarDirecto(int $id): void
    {
        $this->middlewareAdmin();
        $data     = $this->getAllInput();
        $password = $data['password'] ?? '';
        if (empty($password)) { $this->error('Ingresa tu contraseña', 422); return; }

        require_once __DIR__ . '/../Repositories/CajaRepository.php';
        $repo   = new CajaRepository();
        $result = $repo->confirmarRetiroKgyrForzado($id, (int)$_SESSION['user_id'], $password);

        if ($result !== true) { $this->error($result, 422); return; }
        $this->success('Retiro aplicado directamente al saldo base de la caja');
    }

    /** POST /admin/api/ingreso-kgyr */
    public function apiIngresoKgyrCrear(): void
    {
        $this->middlewareAdmin();
        $data = $this->getAllInput();

        $cajaDestinoId = isset($data['caja_destino_id']) ? (int)$data['caja_destino_id'] : 0;
        $monto         = round((float)($data['monto'] ?? 0), 2);
        $banco         = $data['banco'] ?? 'BCP';
        $referencia    = trim($data['referencia'] ?? '') ?: null;
        $notas         = trim($data['notas'] ?? '') ?: null;
        $password      = $data['password'] ?? '';

        if (!$cajaDestinoId) { $this->error('Selecciona la caja destino', 422); return; }
        if ($monto <= 0)      { $this->error('El monto debe ser mayor a 0', 422); return; }
        if (!in_array($banco, ['BCP','BBVA'], true)) { $this->error('Banco inválido', 422); return; }
        if (empty($password)) { $this->error('Ingresa tu contraseña', 422); return; }

        require_once __DIR__ . '/../Repositories/AuthRepository.php';
        $adminUsername = $_SESSION['user_name'] ?? '';
        $authRepo      = new AuthRepository();
        $adminUser     = $authRepo->findByUsername($adminUsername);
        if (!$adminUser || !password_verify($password, $adminUser['password'])) {
            $this->error('Contraseña incorrecta. Operación cancelada.', 403); return;
        }

        require_once __DIR__ . '/../Repositories/CajaRepository.php';
        $repo = new CajaRepository();
        $id   = $repo->registrarIngresoKgyr($cajaDestinoId, $monto, $banco, $referencia, $notas, (int)$_SESSION['user_id']);

        $this->success('Ingreso registrado', ['id' => $id]);
    }

    /** POST /admin/api/ingreso-kgyr/{id}/anular */
    public function apiIngresoKgyrAnular(int $id): void
    {
        $this->middlewareAdmin();
        $data     = $this->getAllInput();
        $password = $data['password'] ?? '';
        if (empty($password)) { $this->error('Ingresa tu contraseña', 422); return; }

        require_once __DIR__ . '/../Repositories/CajaRepository.php';
        $repo   = new CajaRepository();
        $result = $repo->anularIngresoKgyr($id, (int)$_SESSION['user_id'], $password);

        if ($result !== true) { $this->error($result, 422); return; }
        $this->success('Ingreso anulado');
    }

    /** POST /admin/api/ingreso-kgyr/{id}/confirmar-directo */
    public function apiIngresoKgyrConfirmarDirecto(int $id): void
    {
        $this->middlewareAdmin();
        $data     = $this->getAllInput();
        $password = $data['password'] ?? '';
        if (empty($password)) { $this->error('Ingresa tu contraseña', 422); return; }

        require_once __DIR__ . '/../Repositories/CajaRepository.php';
        $repo   = new CajaRepository();
        $result = $repo->confirmarIngresoKgyrForzado($id, (int)$_SESSION['user_id'], $password);

        if ($result !== true) { $this->error($result, 422); return; }
        $this->success('Ingreso aplicado directamente al saldo base de la caja');
    }

    /** POST /admin/api/tarifa-base/agregar */
    public function addTarifaBase(): void
    {
        $this->middlewareAdmin();
        $data = $this->getAllInput();
        $rol    = $data['rol_codigo']     ?? '';
        $monto  = (float)($data['monto'] ?? 0);
        $fecha  = $data['fecha_vigencia'] ?? '';
        if (!in_array($rol, ['CAJERA','VENDEDORA','ALMACENERA','ABASTECIMIENTO','INVENTARIO','COMPRAS','AUDITORIA']) || $monto <= 0 || !$fecha) {
            $this->error('Datos inválidos', 422); return;
        }
        require_once __DIR__ . '/../Core/Database.php';
        \Database::getConnection()->prepare(
            "INSERT INTO tarifa_base_rol (rol_codigo, monto, fecha_vigencia) VALUES (:rol, :monto, :fecha)"
        )->execute(['rol' => $rol, 'monto' => $monto, 'fecha' => $fecha]);
        $this->success('Tarifa agregada.');
    }

    /**
     * POST /admin/api/equivalencia-seguro-bcp/actualizar
     * A diferencia de tarifa_base_rol/configuracion_bono (que tienen fecha_vigencia
     * y no tocan el pasado), esta equivalencia es un único valor global: cambiarla
     * recalcula num_operaciones_bcp de TODO el historial (pasado, presente y futuro).
     */
    public function actualizarEquivSeguroBcp(): void
    {
        $this->middlewareAdmin();
        $data  = $this->getAllInput();
        $valor = (float)($data['valor'] ?? -1);
        if ($valor <= 0) { $this->error('Ingresa un valor mayor a 0', 422); return; }

        require_once __DIR__ . '/../Repositories/CajaRepository.php';
        $repo      = new CajaRepository();
        $repo->setEquivSeguroBcp($valor, (int)($_SESSION['user_id'] ?? 0));

        $this->success("Equivalencia actualizada a {$valor} operaciones por seguro.", [
            'valor' => $valor,
        ]);
    }

    /** POST /admin/api/tarea-limpieza/agregar */
    public function addTareaLimpieza(): void
    {
        $this->middlewareAdmin();
        $data = $this->getAllInput();
        require_once __DIR__ . '/../Repositories/EstrellaRepository.php';
        $result = (new EstrellaRepository())->crearTarea(
            $data['codigo']        ?? '',
            trim($data['descripcion'] ?? ''),
            (int)($data['estrellas_max'] ?? 0)
        );
        if ($result === true) $this->success('Actividad agregada.');
        else $this->error($result, 422);
    }

    /** POST /admin/api/tarea-limpieza/{id}/actualizar */
    public function actualizarTareaLimpieza(int $id): void
    {
        $this->middlewareAdmin();
        $data = $this->getAllInput();
        require_once __DIR__ . '/../Repositories/EstrellaRepository.php';
        $result = (new EstrellaRepository())->actualizarTarea(
            $id,
            trim($data['descripcion'] ?? ''),
            (int)($data['estrellas_max'] ?? 0)
        );
        if ($result === true) $this->success('Actividad actualizada.');
        else $this->error($result, 422);
    }

    /** POST /admin/api/tarea-limpieza/{id}/toggle */
    public function toggleTareaLimpieza(int $id): void
    {
        $this->middlewareAdmin();
        require_once __DIR__ . '/../Repositories/EstrellaRepository.php';
        (new EstrellaRepository())->toggleTarea($id);
        $this->success('Estado actualizado.');
    }

    /** POST /admin/api/valor-local/agregar — valor en estrellas de una actividad en un local puntual */
    public function addValorLocal(): void
    {
        $this->middlewareAdmin();
        $data = $this->getAllInput();
        require_once __DIR__ . '/../Repositories/EstrellaRepository.php';
        $result = (new EstrellaRepository())->agregarValorLocal(
            (int)($data['tarea_id'] ?? 0),
            (int)($data['local_id'] ?? 0),
            (int)($data['estrellas'] ?? -1),
            $data['fecha_vigencia'] ?? ''
        );
        if ($result === true) $this->success('Valor guardado.');
        else $this->error($result, 422);
    }

    /** POST /admin/api/valor-local/{id}/eliminar */
    public function eliminarValorLocal(int $id): void
    {
        $this->middlewareAdmin();
        require_once __DIR__ . '/../Repositories/EstrellaRepository.php';
        $result = (new EstrellaRepository())->eliminarValorLocal($id);
        if ($result === true) $this->success('Valor eliminado.');
        else $this->error($result, 404);
    }

    /** POST /admin/api/voto-legado/{id}/eliminar — borra un voto del sistema anterior (limpieza marcada por error) */
    public function eliminarVotoLegado(int $id): void
    {
        $this->middlewareAdmin();
        require_once __DIR__ . '/../Repositories/EstrellaRepository.php';
        $result = (new EstrellaRepository())->eliminarVoto($id);
        if ($result === true) $this->success('Registro eliminado.');
        else $this->error($result, 404);
    }

    /** POST /admin/api/tasa-roja/agregar */
    public function addTasaRoja(): void
    {
        $this->middlewareAdmin();
        $data = $this->getAllInput();
        require_once __DIR__ . '/../Repositories/EstrellaRepository.php';
        $result = (new EstrellaRepository())->agregarTasaRoja(
            (int)($data['monto'] ?? -1),
            $data['fecha_vigencia'] ?? ''
        );
        if ($result === true) $this->success('Tasa guardada.');
        else $this->error($result, 422);
    }

    /** POST /admin/api/encuesta-bcp/{id}/editar */
    public function editarVotoBcp(int $id): void
    {
        $this->middlewareAdmin();
        $data = $this->getAllInput();

        require_once __DIR__ . '/../Repositories/VotoBcpRepository.php';
        $respuestas = [];
        foreach (array_keys(VotoBcpRepository::PREGUNTAS) as $campo) {
            $respuestas[$campo] = (int)($data[$campo] ?? 0);
        }
        $ok = (new VotoBcpRepository())->actualizarVoto($id, $respuestas);
        if ($ok) $this->success('Voto actualizado.');
        else $this->error('Datos inválidos (deben ser del 1 al 10)', 422);
    }

    /** POST /admin/api/encuesta-bcp/{id}/eliminar */
    public function eliminarVotoBcp(int $id): void
    {
        $this->middlewareAdmin();
        require_once __DIR__ . '/../Repositories/VotoBcpRepository.php';
        $ok = (new VotoBcpRepository())->eliminarVoto($id);
        if ($ok) $this->success('Voto eliminado.');
        else $this->error('No se pudo eliminar', 404);
    }

    /** POST /admin/api/encuesta-bcp/comentario/{id}/eliminar */
    public function eliminarComentarioBcp(int $id): void
    {
        $this->middlewareAdmin();
        require_once __DIR__ . '/../Repositories/VotoBcpRepository.php';
        $ok = (new VotoBcpRepository())->eliminarComentario($id);
        if ($ok) $this->success('Comentario eliminado.');
        else $this->error('No se pudo eliminar', 404);
    }

    /** POST /admin/api/descuento/crear */
    public function crearDescuento(): void
    {
        $this->middlewareAdmin();
        $data = $this->getAllInput();

        require_once __DIR__ . '/../Repositories/DescuentoRepository.php';
        $result = (new DescuentoRepository())->crear(
            (int)($data['postulante_id'] ?? 0),
            trim($data['tipo']        ?? ''),
            trim($data['descripcion'] ?? ''),
            (float)($data['monto']    ?? 0),
            trim($data['mes']         ?? ''),
            (int)($_SESSION['user_id'] ?? 0)
        );
        if ($result === true) $this->success('Penalidad registrada.');
        else $this->error($result, 422);
    }

    /** POST /admin/api/descuento/{id}/editar */
    public function editarDescuento(int $id): void
    {
        $this->middlewareAdmin();
        $data = $this->getAllInput();

        require_once __DIR__ . '/../Repositories/DescuentoRepository.php';
        $result = (new DescuentoRepository())->actualizar(
            $id, trim($data['descripcion'] ?? ''), (float)($data['monto'] ?? 0)
        );
        if ($result === true) $this->success('Penalidad actualizada.');
        else $this->error($result, 422);
    }

    /** POST /admin/api/descuento/{id}/eliminar */
    public function eliminarDescuento(int $id): void
    {
        $this->middlewareAdmin();
        require_once __DIR__ . '/../Repositories/DescuentoRepository.php';
        $ok = (new DescuentoRepository())->eliminar($id);
        if ($ok) $this->success('Penalidad eliminada.');
        else $this->error('No se pudo eliminar', 404);
    }

    /** POST /admin/api/tasa-roja/{id}/eliminar */
    public function eliminarTasaRoja(int $id): void
    {
        $this->middlewareAdmin();
        require_once __DIR__ . '/../Repositories/EstrellaRepository.php';
        $result = (new EstrellaRepository())->eliminarTasaRoja($id);
        if ($result === true) $this->success('Tasa eliminada.');
        else $this->error($result, 404);
    }

    /** POST /admin/api/tarifa-base/{id}/eliminar */
    public function eliminarTarifaBase(int $id): void
    {
        $this->middlewareAdmin();
        require_once __DIR__ . '/../Core/Database.php';
        $db = \Database::getConnection();
        $check = $db->prepare("SELECT rol_codigo, fecha_vigencia FROM tarifa_base_rol WHERE id = :id");
        $check->execute(['id' => $id]);
        $row = $check->fetch();
        if (!$row) { $this->error('No encontrado', 404); return; }
        $count = $db->prepare("SELECT COUNT(*) FROM tarifa_base_rol WHERE rol_codigo = :rol");
        $count->execute(['rol' => $row['rol_codigo']]);
        if ((int)$count->fetchColumn() <= 1) { $this->error('No se puede eliminar la única tarifa de este rol.', 400); return; }
        $db->prepare("DELETE FROM tarifa_base_rol WHERE id = :id")->execute(['id' => $id]);
        $this->success('Tarifa eliminada.');
    }

    /** POST /admin/api/bono/agregar */
    public function addBono(): void
    {
        $this->middlewareAdmin();
        $data  = $this->getAllInput();
        $tipo  = $data['tipo']           ?? '';
        $desde = (float)($data['desde'] ?? 0);
        $hasta = ($data['hasta'] !== '' && $data['hasta'] !== null) ? (float)$data['hasta'] : null;
        $bono  = (float)($data['monto_bono']      ?? 0);
        $fecha = $data['fecha_vigencia'] ?? '';
        if (!in_array($tipo, ['VENTAS','OPERACIONES_BCP']) || $desde < 0 || $bono < 0 || !$fecha) {
            $this->error('Datos inválidos', 422); return;
        }
        require_once __DIR__ . '/../Core/Database.php';
        \Database::getConnection()->prepare(
            "INSERT INTO configuracion_bono (tipo, desde, hasta, monto_bono, fecha_vigencia)
             VALUES (:tipo, :desde, :hasta, :bono, :fecha)"
        )->execute(['tipo'=>$tipo,'desde'=>$desde,'hasta'=>$hasta,'bono'=>$bono,'fecha'=>$fecha]);
        $this->success('Rango de bono agregado.');
    }

    /** POST /admin/api/bono/{id}/eliminar */
    public function eliminarBono(int $id): void
    {
        $this->middlewareAdmin();
        require_once __DIR__ . '/../Core/Database.php';
        $db = \Database::getConnection();
        $check = $db->prepare("SELECT id FROM configuracion_bono WHERE id = :id");
        $check->execute(['id' => $id]);
        if (!$check->fetch()) { $this->error('No encontrado', 404); return; }
        $db->prepare("DELETE FROM configuracion_bono WHERE id = :id")->execute(['id' => $id]);
        $this->success('Rango eliminado.');
    }

    /** POST /admin/api/bono-estudio/agregar */
    public function addBonoEstudio(): void
    {
        $this->middlewareAdmin();
        $data     = $this->getAllInput();
        $tipoId   = (int)($data['tipo_id']        ?? 0);
        $avanzado = (int)($data['avanzado']        ?? 0);
        $monto    = (float)($data['monto']         ?? -1);
        $fecha    = $data['fecha_vigencia']        ?? '';
        if (!in_array($tipoId, [2, 3]) || !in_array($avanzado, [0, 1, 2]) || $monto < 0 || !$fecha) {
            $this->error('Datos inválidos', 422); return;
        }
        require_once __DIR__ . '/../Core/Database.php';
        \Database::getConnection()->prepare(
            "INSERT INTO bono_estudio_config (tipo_id, avanzado, monto, fecha_vigencia)
             VALUES (:tipo, :av, :monto, :fecha)"
        )->execute(['tipo' => $tipoId, 'av' => $avanzado, 'monto' => $monto, 'fecha' => $fecha]);
        $this->success('Bono estudio agregado.');
    }

    /** POST /admin/api/bono-estudio/{id}/eliminar */
    public function eliminarBonoEstudio(int $id): void
    {
        $this->middlewareAdmin();
        require_once __DIR__ . '/../Core/Database.php';
        $db = \Database::getConnection();
        $check = $db->prepare("SELECT tipo_id, avanzado FROM bono_estudio_config WHERE id = :id");
        $check->execute(['id' => $id]);
        $row = $check->fetch();
        if (!$row) { $this->error('No encontrado', 404); return; }
        $count = $db->prepare("SELECT COUNT(*) FROM bono_estudio_config WHERE tipo_id = :t AND avanzado = :av");
        $count->execute(['t' => $row['tipo_id'], 'av' => $row['avanzado']]);
        if ((int)$count->fetchColumn() <= 1) {
            $this->error('No se puede eliminar el único registro de esta combinación.', 400); return;
        }
        $db->prepare("DELETE FROM bono_estudio_config WHERE id = :id")->execute(['id' => $id]);
        $this->success('Registro eliminado.');
    }

    /** POST /admin/api/softpharma-usuario/guardar-masivo — guarda varias de una sola vez (sugerencias por DNI) */
    public function apiSoftpharmaUsuarioGuardarMasivo(): void
    {
        $this->middlewareAdmin();
        $data  = $this->getAllInput();
        $pares = $data['pares'] ?? []; // [{postulante_id, softpharma_usuario}, ...]

        if (!is_array($pares) || empty($pares)) {
            $this->error('No hay nada que guardar', 422); return;
        }

        require_once __DIR__ . '/../Core/Database.php';
        $db = \Database::getConnection();
        $stmt = $db->prepare("UPDATE postulante SET softpharma_usuario = :u WHERE id_postulante = :id AND softpharma_usuario IS NULL");
        $guardados = 0;
        foreach ($pares as $par) {
            $pid = (int)($par['postulante_id'] ?? 0);
            $u   = trim($par['softpharma_usuario'] ?? '');
            if ($pid <= 0 || $u === '') continue;
            $stmt->execute(['u' => $u, 'id' => $pid]);
            $guardados += $stmt->rowCount();
        }

        $this->success("Guardados {$guardados} de " . count($pares), ['guardados' => $guardados]);
    }

    /** POST /admin/api/softpharma-usuario/guardar */
    public function apiSoftpharmaUsuarioGuardar(): void
    {
        $this->middlewareAdmin();
        $data      = $this->getAllInput();
        $pid       = (int)($data['postulante_id'] ?? 0);
        $usuarioErp = trim($data['softpharma_usuario'] ?? '');

        if ($pid <= 0 || $usuarioErp === '') {
            $this->error('postulante_id y softpharma_usuario son requeridos', 422); return;
        }

        require_once __DIR__ . '/../Core/Database.php';
        $db = \Database::getConnection();
        $check = $db->prepare("SELECT id_postulante FROM postulante WHERE id_postulante = :id");
        $check->execute(['id' => $pid]);
        if (!$check->fetch()) { $this->error('Trabajadora no encontrada', 404); return; }

        $db->prepare("UPDATE postulante SET softpharma_usuario = :u WHERE id_postulante = :id")
           ->execute(['u' => $usuarioErp, 'id' => $pid]);

        $this->success('Usuario SOFTPHARMA guardado.');
    }

    /** POST /admin/api/supervisor/agregar */
    public function addSupervisor(): void
    {
        $this->middlewareAdmin();
        $data  = $this->getAllInput();
        $pid    = (int)($data['postulante_id'] ?? 0);
        $desde  = $data['fecha_desde'] ?? '';
        $hasta  = ($data['fecha_hasta'] !== '' && $data['fecha_hasta'] !== null) ? $data['fecha_hasta'] : null;
        $monto  = isset($data['monto_dia']) && $data['monto_dia'] !== '' ? (float)$data['monto_dia'] : 5.00;
        if ($pid <= 0 || !$desde || $monto < 0 || ($hasta !== null && $hasta < $desde)) {
            $this->error('Datos inválidos', 422); return;
        }
        require_once __DIR__ . '/../Core/Database.php';
        \Database::getConnection()->prepare(
            "INSERT INTO supervisor_periodo (postulante_id, fecha_desde, fecha_hasta, monto_dia)
             VALUES (:pid, :desde, :hasta, :monto)"
        )->execute(['pid' => $pid, 'desde' => $desde, 'hasta' => $hasta, 'monto' => $monto]);
        $this->success('Periodo de supervisión agregado.');
    }

    /** POST /admin/api/supervisor/{id}/eliminar */
    public function eliminarSupervisor(int $id): void
    {
        $this->middlewareAdmin();
        require_once __DIR__ . '/../Core/Database.php';
        $db = \Database::getConnection();
        $check = $db->prepare("SELECT id FROM supervisor_periodo WHERE id = :id");
        $check->execute(['id' => $id]);
        if (!$check->fetch()) { $this->error('No encontrado', 404); return; }
        $db->prepare("DELETE FROM supervisor_periodo WHERE id = :id")->execute(['id' => $id]);
        $this->success('Periodo eliminado.');
    }

    /**
     * Lista todos los postulantes registrados (Respuesta JSON)[cite: 18]
     */
    public function listarPostulantes(): void
    {
        $this->middlewareAdmin();

        try {
            $adminRepo = new AdminRepository();
            $data = $adminRepo->obtenerTodos(); // Ahora incluye fechas y alias
            $this->success("Lista completa de postulantes", $data);
        } catch (Exception $e) {
            $this->error("Error al obtener datos: " . $e->getMessage(), 500);
        }
    }

    /**
     * Cambia el estado del usuario (Activo/Inactivo)[cite: 18]
     */
    public function cambiarEstadoUsuario(): void
    {
        $this->middlewareAdmin();
        $data = $this->getAllInput();

        // Ajustado para recibir 'id' desde el fetch de status.js o detalle[cite: 15]
        $id = $data['id'] ?? null;
        $activo = $data['activo'] ?? null;

        if ($id === null || $activo === null) {
            $this->error("ID y estado son requeridos", 400);
        }

        $adminRepo = new AdminRepository();
        $res = $adminRepo->actualizarEstado((int)$id, (int)$activo);

        if (!$res) {
            $this->error("Error al actualizar estado", 500);
        }

        $mensaje = $activo ? "Acceso activado correctamente" : "Acceso bloqueado correctamente";
        $this->success($mensaje);
    }

    /**
     * Busca postulantes por nombre o DNI[cite: 18]
     */
    public function buscar(): void
    {
        $this->middlewareAdmin();
        $params = $this->getQueryParams();
        $termino = $params['q'] ?? '';

        if (empty($termino)) {
            $this->error("Proporcione un término de búsqueda", 400);
        }

        $adminRepo = new AdminRepository();
        $data = $adminRepo->buscarPostulantes($termino);
        $this->success("Resultados", $data);
    }

    /**
     * Procesa la contratación de un postulante[cite: 18]
     */
    public function contratar(): void
    {
        $this->middlewareAdmin();
        $data = $this->getAllInput();
        $result = $this->service->gestionarContratacion($data);

        if (!$result['success']) {
            $this->error($result['message'], 400);
        }
        $this->success($result['message']);
    }

    /**
     * POST /admin/postulante/eliminar
     * Elimina un postulante previa verificación de la contraseña del admin.
     * Body JSON: { "postulante_id": 5, "password": "clave_admin" }
     */
    public function eliminarPostulante(): void
    {
        $this->middlewareAdmin();
        $data = $this->getAllInput();

        $postulanteId = isset($data['postulante_id']) ? (int)$data['postulante_id'] : 0;
        $password     = $data['password'] ?? '';

        if (!$postulanteId || empty($password)) {
            $this->error('Datos incompletos', 400);
        }

        // Verificar contraseña del admin en sesión
        require_once __DIR__ . '/../Repositories/AuthRepository.php';
        $adminUsername = $_SESSION['user_name'] ?? '';
        $authRepo      = new AuthRepository();
        $adminUser     = $authRepo->findByUsername($adminUsername);

        if (!$adminUser || !password_verify($password, $adminUser['password'])) {
            $this->error('Contraseña incorrecta. Operación cancelada.', 403);
        }

        $db   = \Database::getConnection();
        $stmt = $db->prepare('DELETE FROM postulante WHERE id_postulante = :id');
        $stmt->execute(['id' => $postulanteId]);

        if ($stmt->rowCount() === 0) {
            $this->error('No se encontró el postulante', 404);
        }

        $this->success('Postulante eliminado correctamente');
    }

    public function apiDetallePostulante(): void
    {
        // $this->middlewareAdmin();
        $id = $_GET['id'] ?? null;

        if (!$id) {
            $this->error("ID no proporcionado", 400);
        }

        $repo = new AdminRepository();
        $data = $repo->obtenerDetalleCompleto((int)$id);

        if (empty($data)) {
            $this->error("Postulante no encontrado", 404);
        }

        $this->success("Detalle completo obtenido", $data);
    }

    /**
     * POST /admin/usuario/username
     * El admin cambia el nombre de usuario de cualquier cuenta.
     * Body JSON: { "postulante_id": 5, "nuevo_username": "MARIAFL" }
     */
    public function cambiarUsername(): void
    {
        $this->middlewareAdmin();
        $data = $this->getAllInput();

        $postulanteId   = isset($data['postulante_id']) ? (int)$data['postulante_id'] : 0;
        $nuevoUsername  = trim($data['nuevo_username'] ?? '');

        if (!$postulanteId || empty($nuevoUsername)) {
            $this->error('postulante_id y nuevo_username son requeridos', 400);
        }

        if (strlen($nuevoUsername) < 4) {
            $this->error('El username debe tener al menos 4 caracteres', 422);
        }

        $adminRepo = new AdminRepository();
        $result    = $adminRepo->actualizarUsername($postulanteId, $nuevoUsername);

        if ($result !== true) {
            $this->error($result, 409);
        }

        $this->success('Nombre de usuario actualizado correctamente');
    }

    /**
     * POST /admin/usuario/password
     * El admin cambia la contraseña de cualquier usuario.
     * Body JSON: { "postulante_id": 5, "nueva_password": "nuevaclave" }
     */
    public function cambiarPassword(): void
    {
        $this->middlewareAdmin();
        $data = $this->getAllInput();

        $postulante_id  = isset($data['postulante_id']) ? (int)$data['postulante_id'] : null;
        $nueva_password = $data['nueva_password'] ?? '';

        if (!$postulante_id || empty($nueva_password)) {
            $this->error('postulante_id y nueva_password son requeridos', 400);
        }

        $authService = new AuthService();
        $result = $authService->changePassword($postulante_id, $nueva_password);

        if (!$result['success']) {
            $this->error($result['message'], 400);
        }

        $this->success($result['message']);
    }

    /**
     * Procesa la actualización integral de un postulante
     */
    public function actualizarPostulante(): void
    {
        $json = file_get_contents('php://input');
        $data = json_decode($json, true);

        if (!$data || !isset($data['id_postulante'])) {
            echo json_encode(['success' => false, 'message' => 'Datos inválidos']);
            return;
        }

        try {
            $repo = new AdminRepository();
            $res = $repo->actualizarDetalleCompleto((int)$data['id_postulante'], $data);

            echo json_encode([
                'success' => $res,
                'message' => $res ? 'Expediente actualizado' : 'Error interno en el repositorio'
            ]);
        } catch (Exception $e) {
            // Esto te dirá si falta un campo en la DB o si hay un error de FK
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
    }
}
