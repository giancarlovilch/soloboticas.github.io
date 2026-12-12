<?php

require_once __DIR__ . '/../Core/Controller.php';
require_once __DIR__ . '/../Repositories/CertificadoLaboralRepository.php';

/**
 * Certificados de trabajo de los colaboradores, verificables por QR.
 * Gestión: solo ADMIN (desde admin/dashboard?page=certificados).
 * Verificación: pública, sin login (/certificados/{codigo}).
 */
class CertificadoLaboralController extends Controller
{
    private CertificadoLaboralRepository $repo;

    private const MAX_ARCHIVO    = 8 * 1024 * 1024; // 8 MB
    private const EXT_PERMITIDAS = ['pdf', 'jpg', 'jpeg', 'png'];

    public function __construct()
    {
        if (session_status() === PHP_SESSION_NONE) session_start();
        $this->repo = new CertificadoLaboralRepository();
    }

    private function requireAdmin(): int
    {
        if (empty($_SESSION['user_id'])) { $this->error('Sesión expirada.', 401); exit; }
        if (($_SESSION['user_rol'] ?? '') !== 'ADMIN') {
            $this->error('Solo el administrador puede gestionar certificados.', 403);
            exit;
        }
        return (int)$_SESSION['user_id'];
    }

    // ── GET /certificados/{codigo} — verificación pública ──
    public function verificar(string $codigo): void
    {
        $basePath = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
        $cert     = $this->repo->getPorCodigo(trim($codigo));

        require_once __DIR__ . '/../../views/certificados/verificar.php';
    }

    // ── POST /admin/api/certificado/crear ──────────────────
    public function apiCrear(): void
    {
        $userId = $this->requireAdmin();
        $data   = $this->getAllInput();

        $res = $this->repo->crear($data, $userId);
        if (!$res['ok']) { $this->error($res['msg'], 422); return; }

        $basePath = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
        $url = (!empty($_SERVER['HTTPS']) ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '')
             . $basePath . '/certificados/' . $res['codigo'];

        $this->success('Certificado creado. Ahora genera el QR, timbra el PDF y súbelo.', [
            'id'     => $res['id'],
            'codigo' => $res['codigo'],
            'url'    => $url,
        ]);
    }

    // ── POST /admin/api/certificado/{id}/archivo ───────────
    public function apiSubirArchivo($id): void
    {
        $this->requireAdmin();
        $id   = (int)$id;
        $cert = $this->repo->getById($id);
        if (!$cert) { $this->error('Certificado no encontrado', 404); return; }
        if (empty($_FILES['archivo']['name'])) { $this->error('No se recibió ningún archivo.', 422); return; }

        $res = $this->guardarArchivo($_FILES['archivo'], $id, (int)$cert['postulante_id'], $cert['archivo'] ?: null);
        if ($res !== true) { $this->error($res, 422); return; }

        $this->success('Certificado (PDF) subido correctamente.');
    }

    // ── POST /admin/api/certificado/{id}/eliminar ──────────
    public function apiEliminar($id): void
    {
        $this->requireAdmin();
        $res = $this->repo->eliminar((int)$id);
        if ($res === 'Certificado no encontrado.') { $this->error($res, 404); return; }

        if (is_string($res) && $res !== '') $this->borrarArchivoFisico($res);

        $this->success('Certificado eliminado.');
    }

    /** Guarda el PDF/imagen en public/uploads/certificados/{postulanteId}/. */
    private function guardarArchivo(array $file, int $certId, int $postulanteId, ?string $anterior)
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return 'Error al recibir el archivo (código ' . ($file['error'] ?? '?') . ').';
        }
        if ((int)$file['size'] > self::MAX_ARCHIVO) {
            return 'El archivo supera los 8 MB.';
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, self::EXT_PERMITIDAS, true)) {
            return 'Formato no permitido. Usa PDF, JPG o PNG.';
        }

        $dir = __DIR__ . '/../../public/uploads/certificados/' . $postulanteId;
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return 'No se pudo crear la carpeta de destino.';
        }

        $nombreFisico = 'cert' . $certId . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $nombreFisico)) {
            return 'No se pudo guardar el archivo en el servidor.';
        }

        if (!empty($anterior)) $this->borrarArchivoFisico($anterior);

        $rutaRelativa = 'uploads/certificados/' . $postulanteId . '/' . $nombreFisico;
        $nombreOrig   = mb_substr(basename($file['name']), 0, 180);

        $this->repo->adjuntarArchivo($certId, $rutaRelativa, $nombreOrig);
        return true;
    }

    private function borrarArchivoFisico(string $rutaRelativa): void
    {
        if ($rutaRelativa === '' || !str_starts_with($rutaRelativa, 'uploads/certificados/')) return;
        if (str_contains($rutaRelativa, '..')) return;

        $abs = __DIR__ . '/../../public/' . $rutaRelativa;
        if (is_file($abs)) @unlink($abs);
    }
}
