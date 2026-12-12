<?php

date_default_timezone_set('America/Lima');

// Timeout de sesión: 3 horas de inactividad.
// OJO: sin fijar esto, PHP borra el archivo de sesión en el servidor según su
// propio valor por defecto (session.gc_maxlifetime, casi siempre ~24 minutos en
// hosting compartido) sin importar el chequeo de abajo — por eso se deslogueaban
// mucho antes de lo que la app pretendía dar.
$sessionLifetime = 3 * 3600; // 10800 segundos
ini_set('session.gc_maxlifetime', (string) $sessionLifetime);
session_set_cookie_params($sessionLifetime);

session_start();
if (isset($_SESSION['user_id'])) {
    if (isset($_SESSION['_last_act']) && (time() - $_SESSION['_last_act']) > $sessionLifetime) {
        session_unset();
        session_destroy();
        session_start();
    } else {
        $_SESSION['_last_act'] = time();
    }
}

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(200);
    exit;
}

// Carga de dependencias del Core y Helpers
require_once __DIR__ . '/../src/Helpers/Response.php';
require_once __DIR__ . '/../src/Core/Controller.php';
require_once __DIR__ . '/../src/Core/Router.php';
require_once __DIR__ . '/../src/Core/Database.php';

// Inclusión de Controladores
require_once __DIR__ . '/../src/Controllers/PostulanteController.php';
require_once __DIR__ . '/../src/Controllers/CaptchaController.php';
require_once __DIR__ . '/../src/Controllers/CatalogoController.php';
require_once __DIR__ . '/../src/Controllers/HomeController.php';
require_once __DIR__ . '/../src/Controllers/AuthController.php';
require_once __DIR__ . '/../src/Controllers/AsistenciaController.php';
require_once __DIR__ . '/../src/Controllers/AdminController.php';
require_once __DIR__ . '/../src/Controllers/StaffController.php';
require_once __DIR__ . '/../src/Controllers/CajaController.php';
require_once __DIR__ . '/../src/Controllers/HorarioController.php';
require_once __DIR__ . '/../src/Controllers/IncidenciaContableController.php';
require_once __DIR__ . '/../src/Controllers/TerminalPosController.php';
require_once __DIR__ . '/../src/Controllers/CertificadoLaboralController.php';

/**
 * Lógica para detección de rutas y Base Path
 */
$scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
$basePath = rtrim(str_replace('/index.php', '', $scriptName), '/');

$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$requestPath = parse_url($requestUri, PHP_URL_PATH) ?? '/';

if ($basePath !== '' && strpos($requestPath, $basePath) === 0) {
    $requestPath = substr($requestPath, strlen($basePath));
}

// --- MEJORA: Normalizar barras finales para evitar errores 404 en el Router ---
$requestPath = ($requestPath !== '/') ? rtrim($requestPath, '/') : '/';
$requestPath = ($requestPath === '') ? '/' : $requestPath;

define('APP_BASE_PATH', $basePath);

// Instancia del Router[cite: 8]
$router = new Router();

// --- RUTAS PÚBLICAS Y VISTAS ---
$router->get('/', [HomeController::class, 'index']);
$router->get('/login', [HomeController::class, 'loginView']);
$router->get('/postulacion/acceso', [PostulanteController::class, 'accessView']);
$router->get('/postulacion/formulario', [PostulanteController::class, 'formView']);
$router->get('/catalogos/postulacion', [CatalogoController::class, 'getAll']);
$router->get('/captcha', [CaptchaController::class, 'generate']);

// --- RUTAS DE PROCESO DE POSTULANTE ---
$router->post('/postulantes/check-dni', [PostulanteController::class, 'checkDni']);
$router->post('/postulantes/validate-access', [PostulanteController::class, 'validateAccess']);
$router->post('/postulaciones',        [PostulanteController::class, 'apply']);
$router->get('/postulaciones/{dni}',   [PostulanteController::class, 'getApplicationView']);
$router->get('/certificados/{codigo}', [CertificadoLaboralController::class, 'verificar']);
$router->post('/postulantes/foto',     [PostulanteController::class, 'uploadFoto']);

// --- AUTENTICACIÓN ---
$router->post('/login',          [AuthController::class, 'login']);
$router->post('/logout',         [AuthController::class, 'logout']);
$router->get('/logout',          [AuthController::class, 'logout']);
$router->get('/api/auth/verify', [AuthController::class, 'verifyToken']);

// --- MÓDULO DE HORARIOS ---
$router->get('/horario',                        [HorarioController::class, 'index']);
$router->get('/horario/log',                    [HorarioController::class, 'log']);
$router->get('/horario/asistencia',             [HorarioController::class, 'asistencia']);
$router->get('/horario/siguiente',              [HorarioController::class, 'siguiente']);
$router->get('/horario/historial',              [HorarioController::class, 'historial']);
$router->get('/horario/solicitudes',            [HorarioController::class, 'solicitudes']);
$router->post('/horario/api/slot/{id}/liberar-admin',   [HorarioController::class, 'liberarSlotAdmin']);
$router->post('/horario/api/slot/{id}/reasignar',       [HorarioController::class, 'reasignarSlot']);
$router->post('/horario/api/solicitud/cubrir',                  [HorarioController::class, 'cubrir']);
$router->post('/horario/api/solicitud/{id}/anular',             [HorarioController::class, 'anularSolicitud']);
$router->post('/horario/api/solicitud/{id}/revertir-propia',    [HorarioController::class, 'revertirCoberturaPropia']);
$router->post('/horario/api/solicitud/{id}/revertir',           [HorarioController::class, 'revertirCobertura']);
$router->get('/horario/informacion',            [HorarioController::class, 'informacion']);
$router->post('/admin/api/penalidad/{id}',      [HorarioController::class, 'actualizarPenalidad']);
$router->get('/horario/api/semana/{id}',        [HorarioController::class, 'getSlots']);
$router->post('/horario/api/semana/crear',      [HorarioController::class, 'crearSemana']);
$router->post('/horario/api/semana/{id}/cerrar',[HorarioController::class, 'cerrarSemana']);
$router->post('/horario/api/slot/intercambiar', [HorarioController::class, 'intercambiarSlots']);
$router->post('/horario/api/slot/asignar',      [HorarioController::class, 'asignarSlot']);
$router->post('/horario/api/slot/liberar',      [HorarioController::class, 'liberarSlot']);
$router->post('/horario/api/slot/mover',        [HorarioController::class, 'moverSlot']);
$router->get('/horario/api/staff-turno',        [HorarioController::class, 'getStaffTurno']);
$router->get('/horario/api/trabajadores',       [HorarioController::class, 'getTrabajadores']);

// --- MÓDULO DE CAJA ---
$router->get('/caja',                          [CajaController::class, 'index']);
$router->get('/caja/sesion/nueva',             [CajaController::class, 'nueva']);
$router->get('/caja/sesion/{id}',              [CajaController::class, 'editarSesion']);
$router->get('/caja/reporte/{id}',             [CajaController::class, 'reporte']);
$router->post('/caja/api/sesion/crear',        [CajaController::class, 'crearSesion']);
$router->post('/caja/api/sesion/guardar',      [CajaController::class, 'guardarSesion']);
$router->post('/caja/api/{id}/actualizar-venta',    [CajaController::class, 'actualizarVenta']);
$router->post('/caja/api/{id}/cerrar-sin-ventas',   [CajaController::class, 'cerrarSinVentas']);
$router->post('/caja/api/reporte/{id}/rectificar',        [CajaController::class, 'rectificar']);
$router->post('/caja/api/rectificacion/{id}/eliminar',    [CajaController::class, 'eliminarRectificacion']);
$router->post('/caja/api/sesion/{id}/conteo',                [CajaController::class, 'apiConteo']);
$router->post('/caja/api/sesion/{id}/num-ops-bcp',           [CajaController::class, 'apiUpdateNumOpsBcp']);
$router->post('/caja/api/sesion/{id}/confirmar-visita',      [CajaController::class, 'confirmarVisita']);
$router->post('/caja/api/sesion/{id}/ajuste-esperado',       [CajaController::class, 'addAjusteEsperado']);
$router->post('/caja/api/ajuste-esperado/{id}/eliminar',     [CajaController::class, 'deleteAjusteEsperado']);
$router->post('/caja/api/gasto/{modo}/{id}/editar',          [CajaController::class, 'editarGasto']);
$router->post('/caja/api/gasto/{modo}/{id}/eliminar',        [CajaController::class, 'eliminarGasto']);
$router->post('/caja/api/sesion/{id}/comentario',            [CajaController::class, 'guardarComentario']);
$router->post('/caja/api/sesion/{id}/respuesta',       [CajaController::class, 'guardarRespuesta']);
$router->post('/caja/api/sesion/{id}/eliminar',        [CajaController::class, 'eliminarSesion']);
$router->post('/caja/api/sesion/{id}/sincronizar-base', [CajaController::class, 'sincronizarBase']);
$router->post('/caja/api/sesion/{id}/editar-fecha-turno', [CajaController::class, 'editarFechaTurno']);
$router->post('/caja/api/sesion/{id}/editar-cajera',      [CajaController::class, 'editarCajeraSesion']);
$router->post('/caja/api/auditar-consistencia',        [CajaController::class, 'auditarConsistencia']);
$router->get('/caja/pagos-digitales',                    [CajaController::class, 'pagosDigitalesView']);
$router->get('/caja/auditoria',                          [CajaController::class, 'auditoriaView']);
$router->post('/caja/api/auditoria/{categoria}/{id}/revisar', [CajaController::class, 'apiRevisarAuditoria']);
$router->post('/caja/api/reporte/{categoria}/{id}/revisar',   [CajaController::class, 'apiRevisarDesdeReporte']);

// --- Conciliación de cobros por POS (terminales de tarjeta) ---
$router->get('/caja/conciliacion',                              [TerminalPosController::class, 'vista']);
$router->post('/caja/api/conciliacion/importar',                [TerminalPosController::class, 'importar']);
$router->post('/caja/api/conciliacion/mapeo',                   [TerminalPosController::class, 'guardarMapeo']);
$router->get('/caja/api/conciliacion/lote/{id}/transacciones',  [TerminalPosController::class, 'transaccionesDeLote']);
$router->post('/caja/api/conciliacion/transaccion/{id}/incluir',[TerminalPosController::class, 'toggleIncluido']);
$router->get('/caja/api/sesion/{id}/pagos-digitales',    [CajaController::class, 'getPagosDigitales']);
$router->post('/caja/api/sesion/{id}/pago-digital',      [CajaController::class, 'addPagoDigital']);
$router->post('/caja/api/pago-digital/{id}/confirmar',   [CajaController::class, 'confirmarPago']);
$router->post('/caja/api/pago-digital/{id}/eliminar',    [CajaController::class, 'deletePagoDigitalRoute']);
$router->post('/caja/api/sesion/{id}/pago-digital/{movId}/eliminar-admin', [CajaController::class, 'eliminarPagoAdmin']);
$router->get('/caja/api/catalogos',                      [CajaController::class, 'apiCatalogos']);
$router->get('/caja/api/cajas/{id}',                     [CajaController::class, 'apiCajasByLocal']);
$router->get('/caja/api/saldo/{id}',                     [CajaController::class, 'apiSaldoBase']);
$router->post('/caja/api/sesion/{id}/corregir-venta',          [CajaController::class, 'corregirVenta']);
$router->get('/caja/transferir',                              [CajaController::class, 'transferirIndex']);
$router->post('/caja/api/transferir/solicitar',               [CajaController::class, 'solicitarTransferencia']);
$router->post('/caja/api/transferir/{id}/confirmar',          [CajaController::class, 'confirmarTransferenciaAction']);
$router->post('/caja/api/transferir/{id}/anular',             [CajaController::class, 'anularTransferenciaAction']);
$router->post('/caja/api/transferir/auditar',                 [CajaController::class, 'auditarTransferenciasAction']);

// --- INCIDENCIAS CONTABLES (staff + admin) ---
// Rutas estáticas ANTES de las dinámicas para evitar que {id} capture 'api'
$router->get('/incidencias',                           [IncidenciaContableController::class, 'index']);
$router->get('/incidencias/api/lista',                 [IncidenciaContableController::class, 'apiListar']);
$router->post('/incidencias/api/{id}/abonar',          [IncidenciaContableController::class, 'apiAbonar']);
$router->post('/incidencias/api/{id}/cerrar',          [IncidenciaContableController::class, 'apiCerrar']);
$router->post('/incidencias/api/{id}/reabrir',         [IncidenciaContableController::class, 'apiReabrir']);
$router->post('/incidencias/api/{id}/descripcion',     [IncidenciaContableController::class, 'apiDescripcion']);
$router->post('/incidencias/api/{id}/editar-cajera',   [IncidenciaContableController::class, 'apiEditarCajera']);
$router->post('/incidencias/api/{id}/editar-vendedora',[IncidenciaContableController::class, 'apiEditarVendedora']);
$router->post('/incidencias/api/{id}/generar-vale',    [IncidenciaContableController::class, 'apiGenerarVale']);
$router->post('/incidencias/api/{id}/usar-vale',       [IncidenciaContableController::class, 'apiUsarVale']);
$router->post('/incidencias/api/{id}/anular-vale',     [IncidenciaContableController::class, 'apiAnularVale']);
$router->post('/incidencias/api/{id}/editar-vale',     [IncidenciaContableController::class, 'apiEditarVale']);
$router->post('/incidencias/api/{id}/revertir-vale',   [IncidenciaContableController::class, 'apiRevertirVale']);
$router->post('/incidencias/api/{id}/eliminar-movimiento', [IncidenciaContableController::class, 'apiEliminarMovimiento']);
$router->post('/incidencias/api/{id}/editar-movimiento',   [IncidenciaContableController::class, 'apiEditarMovimiento']);
$router->post('/incidencias/api/{id}/cobro-electronico',[IncidenciaContableController::class, 'apiAddCobro']);
$router->get('/incidencias/api/vales-disponibles',     [IncidenciaContableController::class, 'apiValesDisponibles']);
$router->post('/incidencias/api/{id}/asignar-lote-visa', [IncidenciaContableController::class, 'apiAsignarLoteVisa']);
$router->post('/incidencias/api/{id}/asignar-venta-erp', [IncidenciaContableController::class, 'apiAsignarVentaErp']);
$router->post('/incidencias/api/venta-erp/{idAsignacion}/quitar', [IncidenciaContableController::class, 'apiQuitarVentaErp']);
$router->post('/incidencias/api/lote-visa/{loteId}/quitar', [IncidenciaContableController::class, 'apiQuitarLoteVisa']);
$router->get('/incidencias/sesion/{id}',               [IncidenciaContableController::class, 'porSesion']);
$router->get('/incidencias/{id}',                      [IncidenciaContableController::class, 'detalle']);

// --- PORTAL STAFF (colaboradores) ---
$router->get('/staff',                    [StaffController::class,       'index']);
$router->get('/staff/mi-horario',              [StaffController::class, 'miHorario']);
$router->post('/staff/api/encuesta/registrar', [StaffController::class, 'registrarEncuesta']);
$router->post('/staff/api/asistencia/{id}/editar',   [StaffController::class, 'editarAsistencia']);
$router->post('/staff/api/asistencia/registrar',         [StaffController::class, 'registrarAsistencia']);
$router->post('/staff/api/asistencia/{id}/revertir',     [StaffController::class, 'revertirFalta']);
$router->get('/staff/encuesta-bcp',                    [StaffController::class, 'encuestaBcpView']);
$router->post('/staff/api/encuesta-bcp/registrar',     [StaffController::class, 'encuestaBcpRegistrar']);
$router->get('/staff/encuesta-bcp/resultados',         [StaffController::class, 'encuestaBcpResultados']);
$router->get('/staff/economia',           [StaffController::class,       'economia']);
$router->get('/staff/limpieza',                 [StaffController::class, 'limpieza']);
$router->post('/staff/api/limpieza/asignar',    [StaffController::class, 'apiLimpiezaAsignar']);
$router->post('/staff/api/limpieza/quitar',     [StaffController::class, 'apiLimpiezaQuitar']);
$router->post('/staff/api/limpieza/eliminar-legado', [StaffController::class, 'apiLimpiezaEliminarLegado']);
$router->get('/staff/info',               [StaffController::class,       'info']);
$router->get('/staff/api/historial',      [StaffController::class,       'historial']);
$router->get('/staff/api/checklist',      [StaffController::class,       'getChecklist']);
$router->post('/staff/asistencia/marcar', [StaffController::class,       'marcar']);

// --- ASISTENCIA (legado + admin) ---
$router->post('/asistencia/marcar',           [AsistenciaController::class, 'marcar']);
$router->get('/admin/api/asistencias',                    [AsistenciaController::class, 'adminListar']);
$router->get('/admin/api/asistencia/checklist',           [AsistenciaController::class, 'adminGetChecklist']);
$router->post('/admin/asistencia/checklist/actualizar',   [AsistenciaController::class, 'adminActualizarChecklist']);
$router->post('/admin/asistencia/actualizar',  [AsistenciaController::class, 'adminActualizar']);
$router->post('/admin/asistencia/crear',       [AsistenciaController::class, 'adminCrear']);
$router->post('/admin/asistencia/eliminar',    [AsistenciaController::class, 'adminEliminar']);

// --- MÓDULO DE BASE DE DATOS ---
require_once __DIR__ . '/../src/Controllers/DatabaseController.php';
$router->get('/admin/database',                  [DatabaseController::class, 'index']);
$router->get('/admin/database/sync-from-download', [DatabaseController::class, 'syncFromDownload']);
$router->get('/admin/database/download-full',    [DatabaseController::class, 'downloadFull']);
$router->get('/admin/database/apply',            [DatabaseController::class, 'applyToLocal']);
$router->post('/admin/database/upload',          [DatabaseController::class, 'uploadMigration']);

// --- GESTIÓN DE LOCALES (documentación, vigencias, firma y presupuesto) ---
// OJO: las rutas estáticas van ANTES de /locales/{id}, si no {id} se come 'logs'.
require_once __DIR__ . '/../src/Controllers/DocumentoLocalController.php';
$router->get('/locales',                     [DocumentoLocalController::class, 'index']);
$router->get('/locales/logs',                [DocumentoLocalController::class, 'logs']);
$router->get('/locales/presupuesto',         [DocumentoLocalController::class, 'presupuesto']);
$router->get('/locales/api/historial',       [DocumentoLocalController::class, 'apiHistorial']);
$router->get('/locales/api/documento/{id}',  [DocumentoLocalController::class, 'apiDocumento']);
$router->post('/locales/api/documento/guardar',              [DocumentoLocalController::class, 'apiGuardar']);
$router->post('/locales/api/documento/{id}/estado',          [DocumentoLocalController::class, 'apiEstado']);
$router->post('/locales/api/documento/{id}/archivo',         [DocumentoLocalController::class, 'apiSubirArchivo']);
$router->post('/locales/api/documento/{id}/quitar-archivo',  [DocumentoLocalController::class, 'apiQuitarArchivo']);
$router->post('/locales/api/documento/{id}/eliminar',        [DocumentoLocalController::class, 'apiEliminar']);
$router->get('/locales/{id}',                [DocumentoLocalController::class, 'detalle']);

// Catálogo de documentos (solo ADMIN, se edita desde admin/dashboard?page=documentos)
$router->post('/admin/api/documento-tipo/guardar',        [DocumentoLocalController::class, 'apiGuardarTipo']);
$router->post('/admin/api/documento-tipo/{id}/toggle',    [DocumentoLocalController::class, 'apiToggleTipo']);
$router->post('/admin/api/documento-tipo/{id}/eliminar',  [DocumentoLocalController::class, 'apiEliminarTipo']);

// --- MÓDULO DE REPORTES ---
require_once __DIR__ . '/../src/Controllers/ReporteController.php';

// --- LECTOR DE PAGOS BBVA/PLIN (app móvil) ---
require_once __DIR__ . '/../src/Controllers/PagoBBVAController.php';
require_once __DIR__ . '/../src/Controllers/ProductoReferenciaController.php';
require_once __DIR__ . '/../src/Controllers/VentaEmergenciaController.php';
require_once __DIR__ . '/../src/Controllers/PlinController.php';
$router->get('/admin/reportes',         [ReporteController::class, 'index']);
$router->get('/admin/reportes/arqueos',    [ReporteController::class, 'arqueos']);
$router->get('/admin/reportes/coberturas',   [ReporteController::class, 'coberturas']);
$router->get('/admin/reportes/asistencias',       [ReporteController::class, 'asistencias']);
$router->get('/admin/reportes/resumen-trabajadores', [ReporteController::class, 'resumenTrabajadores']);
$router->get('/admin/reportes/graficas',             [ReporteController::class, 'graficas']);
$router->get('/admin/reportes/gastos',               [ReporteController::class, 'gastos']);

// --- RUTAS DE ADMINISTRACIÓN (INTRANET) ---
// Registramos las rutas de API antes del dispatch
$router->get('/admin/dashboard', [AdminController::class, 'index']); 
$router->get('/admin/postulantes', [AdminController::class, 'listarPostulantes']);
$router->post('/admin/contratar', [AdminController::class, 'contratar']);
$router->get('/admin/buscar-postulante', [AdminController::class, 'buscar']);
$router->post('/admin/usuario/estado',    [AdminController::class, 'cambiarEstadoUsuario']);
$router->post('/admin/usuario/password',  [AdminController::class, 'cambiarPassword']);
$router->post('/admin/usuario/username',  [AdminController::class, 'cambiarUsername']);
$router->post('/admin/postulante/eliminar',[AdminController::class, 'eliminarPostulante']);

// APIS
$router->get('/admin/api/postulante-detalle', [AdminController::class, 'apiDetallePostulante']);
$router->post('/admin/postulante/actualizar', [AdminController::class, 'actualizarPostulante']);
$router->post('/admin/api/deposito-kgyr',                  [AdminController::class, 'apiDepositoCrear']);
$router->post('/admin/api/deposito-kgyr/{id}/toggle',      [AdminController::class, 'apiDepositoToggle']);
$router->post('/admin/api/retiro-kgyr',                    [AdminController::class, 'apiRetiroKgyrCrear']);
$router->post('/admin/api/retiro-kgyr/{id}/anular',        [AdminController::class, 'apiRetiroKgyrAnular']);
$router->post('/admin/api/retiro-kgyr/{id}/confirmar-directo', [AdminController::class, 'apiRetiroKgyrConfirmarDirecto']);
$router->post('/admin/api/ingreso-kgyr',                      [AdminController::class, 'apiIngresoKgyrCrear']);
$router->post('/admin/api/ingreso-kgyr/{id}/anular',          [AdminController::class, 'apiIngresoKgyrAnular']);
$router->post('/admin/api/ingreso-kgyr/{id}/confirmar-directo', [AdminController::class, 'apiIngresoKgyrConfirmarDirecto']);
$router->post('/admin/api/tarea-limpieza/agregar',        [AdminController::class, 'addTareaLimpieza']);
$router->post('/admin/api/tarea-limpieza/{id}/actualizar',[AdminController::class, 'actualizarTareaLimpieza']);
$router->post('/admin/api/tarea-limpieza/{id}/toggle',    [AdminController::class, 'toggleTareaLimpieza']);
$router->post('/admin/api/valor-local/agregar',            [AdminController::class, 'addValorLocal']);
$router->post('/admin/api/valor-local/{id}/eliminar',      [AdminController::class, 'eliminarValorLocal']);
$router->post('/admin/api/voto-legado/{id}/eliminar',      [AdminController::class, 'eliminarVotoLegado']);
$router->post('/admin/api/tasa-roja/agregar',              [AdminController::class, 'addTasaRoja']);
$router->post('/admin/api/tasa-roja/{id}/eliminar',        [AdminController::class, 'eliminarTasaRoja']);
$router->post('/admin/api/tarifa-base/agregar',      [AdminController::class, 'addTarifaBase']);
$router->post('/admin/api/tarifa-base/{id}/eliminar',[AdminController::class, 'eliminarTarifaBase']);
$router->post('/admin/api/equivalencia-seguro-bcp/actualizar', [AdminController::class, 'actualizarEquivSeguroBcp']);
$router->post('/admin/api/certificado/crear',            [CertificadoLaboralController::class, 'apiCrear']);
$router->post('/admin/api/certificado/{id}/archivo',      [CertificadoLaboralController::class, 'apiSubirArchivo']);
$router->post('/admin/api/certificado/{id}/eliminar',     [CertificadoLaboralController::class, 'apiEliminar']);
$router->post('/admin/api/bono/agregar',                   [AdminController::class, 'addBono']);
$router->post('/admin/api/bono/{id}/eliminar',             [AdminController::class, 'eliminarBono']);
$router->post('/admin/api/bono-estudio/agregar',           [AdminController::class, 'addBonoEstudio']);
$router->post('/admin/api/bono-estudio/{id}/eliminar',     [AdminController::class, 'eliminarBonoEstudio']);
$router->post('/admin/api/softpharma-usuario/guardar',     [AdminController::class, 'apiSoftpharmaUsuarioGuardar']);
$router->post('/admin/api/softpharma-usuario/guardar-masivo', [AdminController::class, 'apiSoftpharmaUsuarioGuardarMasivo']);
$router->post('/admin/api/supervisor/agregar',             [AdminController::class, 'addSupervisor']);
$router->post('/admin/api/supervisor/{id}/eliminar', [AdminController::class, 'eliminarSupervisor']);
$router->post('/admin/api/encuesta-bcp/{id}/editar',    [AdminController::class, 'editarVotoBcp']);
$router->post('/admin/api/encuesta-bcp/{id}/eliminar',  [AdminController::class, 'eliminarVotoBcp']);
$router->post('/admin/api/encuesta-bcp/comentario/{id}/eliminar', [AdminController::class, 'eliminarComentarioBcp']);
$router->post('/admin/api/descuento/crear',            [AdminController::class, 'crearDescuento']);
$router->post('/admin/api/descuento/{id}/editar',      [AdminController::class, 'editarDescuento']);
$router->post('/admin/api/descuento/{id}/eliminar',    [AdminController::class, 'eliminarDescuento']);
// BBVA/PLIN — Vista admin y API recepción (rutas originales intactas para el celular)
$router->get('/admin/bbva-pagos',      [PagoBBVAController::class, 'vista']);
$router->post('/api/bbva/pago',        [PagoBBVAController::class, 'registrar']);
$router->post('/api/bbva/pagos/lote',  [PagoBBVAController::class, 'registrarLote']);
$router->get('/api/bbva/pagos',        [PagoBBVAController::class, 'listar']);

// --- SINCRONIZACIÓN DE PRODUCTOS (Softpharma -> web, referencia offline) ---
$router->post('/api/productos-referencia/sincronizar', [ProductoReferenciaController::class, 'sincronizar']);

// --- VENTAS DE EMERGENCIA (cuando el ERP falla) ---
$router->get('/ventas-emergencia',                     [VentaEmergenciaController::class, 'registrarView']);
$router->get('/ventas-emergencia/historial',           [VentaEmergenciaController::class, 'historialView']);
$router->get('/ventas-emergencia/api/productos',       [VentaEmergenciaController::class, 'apiBuscarProductos']);
$router->post('/ventas-emergencia/api/registrar',      [VentaEmergenciaController::class, 'apiRegistrar']);
$router->post('/ventas-emergencia/api/{id}/marcar-descargada', [VentaEmergenciaController::class, 'apiMarcarDescargada']);
$router->post('/ventas-emergencia/api/{id}/anular',    [VentaEmergenciaController::class, 'apiAnular']);
$router->get('/ventas-emergencia/{id}/imprimir',       [VentaEmergenciaController::class, 'imprimirView']);

// --- RESUMEN ADMIN DE VENTAS DE EMERGENCIA ---
$router->get('/admin/ventas-emergencia',                        [VentaEmergenciaController::class, 'adminResumenView']);
$router->post('/admin/ventas-emergencia/api/{id}/reactivar',    [VentaEmergenciaController::class, 'apiReactivar']);
$router->post('/admin/ventas-emergencia/api/{id}/eliminar',     [VentaEmergenciaController::class, 'apiEliminar']);

// PLIN — Visor público de transacciones
$router->get('/plin',            [PlinController::class, 'index']);
$router->get('/plin/api/visor',  [PlinController::class, 'apiVisor']);

// Puente con soloboticas-softpharma (Django) — server a servidor, API key
require_once __DIR__ . '/../src/Controllers/SoftpharmaBridgeController.php';
$router->get('/api/softpharma-bridge/ventas-dia',        [SoftpharmaBridgeController::class, 'apiVentasDia']);
$router->get('/api/softpharma-bridge/cierres-asignados', [SoftpharmaBridgeController::class, 'apiCierresAsignados']);
$router->get('/api/softpharma-bridge/asignaciones-erp', [SoftpharmaBridgeController::class, 'apiAsignacionesErp']);
$router->post('/api/softpharma-bridge/asignar-venta',     [SoftpharmaBridgeController::class, 'apiAsignarVenta']);
$router->post('/api/softpharma-bridge/marcar-conciliacion', [SoftpharmaBridgeController::class, 'apiMarcarConciliacion']);

// SoloBank — Vales de cierres enviados desde Python
require_once __DIR__ . '/../src/Controllers/SoloBankController.php';
$router->post('/api/solobank/vale',                        [SoloBankController::class, 'recibirVale']);
$router->get('/api/solobank/vales/disponibles',            [SoloBankController::class, 'apiDisponibles']);
$router->post('/caja/api/sesion/{id}/solobank',            [SoloBankController::class, 'usarVale']);
$router->post('/caja/api/solobank-mov/{id}/quitar',        [SoloBankController::class, 'quitarVale']);
$router->get('/admin/solobank-vales',                      [SoloBankController::class, 'vistaAdmin']);
$router->post('/admin/solobank-vales/{id}/toggle',         [SoloBankController::class, 'toggleEstado']);

/**
 * EJECUCIÓN: El dispatch DEBE ir siempre AL FINAL[cite: 3, 8]
 */
$router->dispatch($_SERVER['REQUEST_METHOD'], $requestPath);