<?php

require_once __DIR__ . '/../Core/Database.php';

/**
 * Certificados de trabajo de los colaboradores, verificables públicamente por
 * código/QR (/certificados/{codigo}). El flujo es en dos pasos a propósito:
 *  1) crear() guarda los datos y genera el código -- con eso ya se puede armar
 *     el QR y timbrar el PDF.
 *  2) adjuntarArchivo() sube el PDF ya timbrado al mismo registro.
 */
class CertificadoLaboralRepository
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public function getPorPostulante(int $postulanteId): array
    {
        $stmt = $this->db->prepare(
            "SELECT cl.*, p.nombres AS subido_por_nombre
             FROM certificado_laboral cl
             LEFT JOIN postulante p ON p.id_postulante = cl.subido_por_id
             WHERE cl.postulante_id = :pid
             ORDER BY cl.creado_en DESC"
        );
        $stmt->execute(['pid' => $postulanteId]);
        return $stmt->fetchAll();
    }

    public function getTodos(): array
    {
        return $this->db->query(
            "SELECT cl.*, p.nombres, p.apellidos
             FROM certificado_laboral cl
             INNER JOIN postulante p ON p.id_postulante = cl.postulante_id
             ORDER BY cl.creado_en DESC
             LIMIT 300"
        )->fetchAll();
    }

    public function getById(int $id): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM certificado_laboral WHERE id = :id");
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    /** Para la página pública de verificación -- solo datos del colaborador, nada administrativo. */
    public function getPorCodigo(string $codigo): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT cl.codigo, cl.cargo, cl.fecha_inicio, cl.fecha_fin, cl.fecha_emision,
                    cl.archivo, cl.archivo_nombre,
                    p.nombres, p.apellidos, p.num_documento
             FROM certificado_laboral cl
             INNER JOIN postulante p ON p.id_postulante = cl.postulante_id
             WHERE cl.codigo = :cod"
        );
        $stmt->execute(['cod' => $codigo]);
        return $stmt->fetch() ?: null;
    }

    public function crear(array $d, int $subidoPorId): array
    {
        $postulanteId = (int)($d['postulante_id'] ?? 0);
        $cargo        = trim($d['cargo'] ?? '');
        $fechaInicio  = $d['fecha_inicio'] ?? '';
        $fechaFin     = trim($d['fecha_fin'] ?? '') !== '' ? $d['fecha_fin'] : null;
        $fechaEmision = $d['fecha_emision'] ?? date('Y-m-d');

        if ($postulanteId <= 0)                               return ['ok' => false, 'msg' => 'Selecciona un colaborador.'];
        if ($cargo === '')                                    return ['ok' => false, 'msg' => 'El cargo es obligatorio.'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaInicio)) return ['ok' => false, 'msg' => 'Fecha de inicio inválida.'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaEmision)) return ['ok' => false, 'msg' => 'Fecha de emisión inválida.'];
        if ($fechaFin !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaFin)) {
            return ['ok' => false, 'msg' => 'Fecha de fin inválida.'];
        }

        $codigo = $this->generarCodigo();

        $this->db->prepare(
            "INSERT INTO certificado_laboral
                (postulante_id, codigo, cargo, fecha_inicio, fecha_fin, fecha_emision, subido_por_id)
             VALUES (:pid, :cod, :cargo, :fi, :ff, :fe, :uid)"
        )->execute([
            'pid'   => $postulanteId,
            'cod'   => $codigo,
            'cargo' => $cargo,
            'fi'    => $fechaInicio,
            'ff'    => $fechaFin,
            'fe'    => $fechaEmision,
            'uid'   => $subidoPorId,
        ]);

        return ['ok' => true, 'id' => (int)$this->db->lastInsertId(), 'codigo' => $codigo];
    }

    public function adjuntarArchivo(int $id, string $rutaRelativa, string $nombreOriginal): void
    {
        $this->db->prepare(
            "UPDATE certificado_laboral SET archivo = :arc, archivo_nombre = :nom WHERE id = :id"
        )->execute(['arc' => $rutaRelativa, 'nom' => $nombreOriginal, 'id' => $id]);
    }

    public function eliminar(int $id): string|bool
    {
        $cert = $this->getById($id);
        if (!$cert) return 'Certificado no encontrado.';

        $this->db->prepare("DELETE FROM certificado_laboral WHERE id = :id")->execute(['id' => $id]);
        return $cert['archivo'] ?: true;
    }

    private function generarCodigo(): string
    {
        return 'CT-' . date('ymd') . '-' . strtoupper(substr(uniqid(), -5));
    }
}
