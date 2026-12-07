<?php

require_once __DIR__ . '/../Core/Database.php';
require_once __DIR__ . '/TerminalPosRepository.php';

class CajaRepository
{
    // Equivalencia de venta de seguros en "operaciones" para el bono del agente
    // BCP. Se guarda en configuracion_caja (editable desde Admin → Bonos) porque
    // aplica retroactivamente a TODA la base, no solo a sesiones nuevas -- por
    // eso no tiene fecha_vigencia como tarifa_base_rol/configuracion_bono. La
    // venta de tarjetas dejó de contar como operaciones (antes 1 tarjeta = 200).
    private const DEFAULT_EQUIV_SEGURO_BCP = 30;

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public function getEquivSeguroBcp(): float
    {
        try {
            $v = $this->db->query(
                "SELECT valor FROM configuracion_caja WHERE clave = 'EQUIV_SEGURO_BCP'"
            )->fetchColumn();
            return $v !== false ? (float)$v : self::DEFAULT_EQUIV_SEGURO_BCP;
        } catch (\PDOException) {
            return self::DEFAULT_EQUIV_SEGURO_BCP;
        }
    }

    /** Cambia la equivalencia y recalcula TODO el historial (pasado y futuro) con el valor nuevo. */
    public function setEquivSeguroBcp(float $valor, int $postulanteId): void
    {
        $this->db->prepare(
            "INSERT INTO configuracion_caja (clave, valor, actualizado_por)
                 VALUES ('EQUIV_SEGURO_BCP', :v, :p)
             ON DUPLICATE KEY UPDATE valor = :v2, actualizado_por = :p2, actualizado_en = NOW()"
        )->execute(['v' => $valor, 'p' => $postulanteId, 'v2' => $valor, 'p2' => $postulanteId]);

        $this->recomputarOperacionesBcpHistoricas();
    }

    /** Recalcula num_operaciones_bcp de TODAS las sesiones con la equivalencia vigente. */
    public function recomputarOperacionesBcpHistoricas(): int
    {
        $equiv = $this->getEquivSeguroBcp();
        $stmt  = $this->db->prepare(
            "UPDATE detalle_cuadre SET num_operaciones_bcp =
                COALESCE(oper_ingresos_bcp, 0) + COALESCE(oper_salida_bcp, 0)
                + COALESCE(oper_seguros_bcp, 0) * :eq
             WHERE num_operaciones_bcp IS NOT NULL"
        );
        $stmt->execute(['eq' => $equiv]);
        $afectadas = $stmt->rowCount();

        // horario_rendimiento.operaciones_bcp es una copia (ver registrarRendimientoCajera) --
        // hay que resincronizarla o el ranking/bono de /horario/asistencia quedaría desfasado.
        $this->db->exec(
            "UPDATE horario_rendimiento hr
             INNER JOIN detalle_cuadre dc ON dc.sesion_id = hr.sesion_caja_id
             SET hr.operaciones_bcp = dc.num_operaciones_bcp
             WHERE hr.rol_codigo = 'CAJERA'"
        );

        return $afectadas;
    }

    // ── Catálogos ──────────────────────────────────────────
    public function getLocales(): array
    {
        return $this->db->query(
            "SELECT id_local AS id, descripcion FROM local WHERE activo = 1 ORDER BY descripcion"
        )->fetchAll();
    }

    public function getCajasByLocal(int $localId): array
    {
        $stmt = $this->db->prepare(
            "SELECT id_caja AS id, descripcion, requiere_vendedora
             FROM caja WHERE local_id = :lid AND activo = 1 ORDER BY descripcion"
        );
        $stmt->execute(['lid' => $localId]);
        return $stmt->fetchAll();
    }

    public function getTurnos(): array
    {
        return $this->db->query(
            "SELECT id_turno AS id, descripcion FROM turno WHERE activo = 1 ORDER BY id_turno"
        )->fetchAll();
    }

    public function getConceptosGasto(): array
    {
        return $this->db->query(
            "SELECT id_concepto AS id, descripcion FROM concepto_gastos_local WHERE activo = 1 ORDER BY descripcion"
        )->fetchAll();
    }

    public function getModosPago(): array
    {
        // id_modo = 1 es EFECTIVO; SoloBank tiene su propio UI — ambos excluidos
        return $this->db->query(
            "SELECT id_modo, descripcion FROM modo
              WHERE activo = 1 AND id_modo != 1 AND descripcion != 'SoloBank'
              ORDER BY id_modo"
        )->fetchAll();
    }

    public function getSoloBankModoId(): int
    {
        $row = $this->db->query(
            "SELECT id_modo FROM modo WHERE descripcion = 'SoloBank' LIMIT 1"
        )->fetch();
        if ($row) return (int) $row['id_modo'];
        $this->db->exec("INSERT INTO modo (descripcion, activo) VALUES ('SoloBank', 1)");
        return (int) $this->db->lastInsertId();
    }

    public function addPagoSoloBank(int $sesionId, int $registradorId, string $codigoVale, float $monto): int
    {
        $modoId = $this->getSoloBankModoId();
        $this->db->prepare("
            INSERT INTO movimiento_sesion
                (sesion_id, tipo_movimiento_id, modo_id, postulante_registro_id,
                 monto, numero_operacion, estado)
            VALUES (:sid, 1, :modo, :reg, :mon, :num, 'PENDIENTE')
        ")->execute([
            'sid'  => $sesionId,
            'modo' => $modoId,
            'reg'  => $registradorId,
            'mon'  => $monto,
            'num'  => $codigoVale,
        ]);
        return (int) $this->db->lastInsertId();
    }

    public function getTiposEgreso(): array
    {
        try {
            return $this->db->query(
                "SELECT id_tipo_egreso, etiqueta, modo_ref FROM tipo_egreso WHERE activo = 1 ORDER BY orden"
            )->fetchAll();
        } catch (\PDOException) {
            // Fallback mientras no se ejecute la migración tipo_egreso
            return [
                ['id_tipo_egreso' => 1, 'etiqueta' => 'Pago de Personal', 'modo_ref' => 'PERSONAL'],
                ['id_tipo_egreso' => 2, 'etiqueta' => 'Pago de Local',    'modo_ref' => 'CONCEPTO'],
                ['id_tipo_egreso' => 3, 'etiqueta' => 'Pago de Facturas', 'modo_ref' => 'CONCEPTO'],
                ['id_tipo_egreso' => 4, 'etiqueta' => 'Otro',             'modo_ref' => 'LIBRE'],
            ];
        }
    }

    public function getStaffActivo(): array
    {
        return $this->db->query(
            "SELECT p.id_postulante AS id, p.nombres AS nombre_completo
             FROM postulante p INNER JOIN usuario u ON p.id_postulante = u.postulante_id
             WHERE u.activo = 1 ORDER BY p.nombres"
        )->fetchAll();
    }

    // ── Saldo base del día anterior para una caja ──────────
    // Toma el saldo_proximo_dia del último arqueo cerrado o aprobado que tenga detalle.
    // Un ajuste de cierre (rectificación) ya modifica saldo_proximo_dia directamente.
    public function getSaldoBase(int $cajaId, int $excluirSesionId = 0): float
    {
        // excluirSesionId es la sesion que se esta (re)calculando -- su
        // predecesor real es el ultimo cierre con id MENOR al suyo, nunca
        // "la ultima caja cerrada hoy". Si solo se excluyera por != (sin
        // tope de id), recalcular una sesion vieja mucho despues de su fecha
        // (ej. el boton "Actualizar" emparejando una venta atrasada, o una
        // correccion de admin semanas despues) le haria heredar el saldo de
        // sesiones que en su momento ni existian -- esto corrompio la
        // sesion 1903 el 29/11/2026 cuando una venta de SOFTPHARMA del
        // 09/11/2026 se emparejo tarde y recalculo el cuadre.
        $params = ['cid' => $cajaId];
        $tope   = '';
        if ($excluirSesionId > 0) {
            $tope = 'AND sc.id_sesion < :excluir';
            $params['excluir'] = $excluirSesionId;
        }
        $stmt = $this->db->prepare(
            "SELECT dc.saldo_proximo_dia
             FROM sesion_caja sc
             INNER JOIN detalle_cuadre dc ON sc.id_sesion = dc.sesion_id
             WHERE sc.caja_id = :cid
               AND sc.estado IN ('APROBADA','CERRADA')
               {$tope}
             ORDER BY sc.id_sesion DESC
             LIMIT 1"
        );
        $stmt->execute($params);
        return (float)($stmt->fetchColumn() ?? 0);
    }

    // ── Sesiones ───────────────────────────────────────────
    public function crearSesion(array $data): int
    {
        $saldo = $this->getSaldoBase((int)$data['caja_id']);
        $fecha = $data['fecha_operacion'] ?? date('Y-m-d');

        $stmt = $this->db->prepare(
            "INSERT INTO sesion_caja
                (caja_id, turno_id, postulante_apertura_id, estado, saldo_inicial, fecha_operacion)
             VALUES (:caja, :turno, :apertura, 'ABIERTA', :saldo, :fecha)"
        );
        $stmt->execute([
            'caja'     => $data['caja_id'],
            'turno'    => $data['turno_id'],
            'apertura' => $data['postulante_id'],
            'saldo'    => $saldo,
            'fecha'    => $fecha,
        ]);
        $id = (int)$this->db->lastInsertId();

        // Cajera responsable
        $this->db->prepare(
            "INSERT INTO sesion_participante (sesion_id, postulante_id, rol_participacion, responsable_faltante)
             VALUES (:sid, :pid, 'CAJERA', 1)"
        )->execute(['sid' => $id, 'pid' => $data['postulante_id']]);

        // Vendedor/a si se indicó
        if (!empty($data['vendedor_id'])) {
            $this->db->prepare(
                "INSERT INTO sesion_participante (sesion_id, postulante_id, rol_participacion, responsable_faltante)
                 VALUES (:sid, :pid, 'VENDEDORA', 0)"
            )->execute(['sid' => $id, 'pid' => $data['vendedor_id']]);
        }

        return $id;
    }

    public function getSesionById(int $id): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT sc.*,
                    c.descripcion  AS caja_desc,
                    l.id_local, l.descripcion AS local_desc,
                    t.descripcion  AS turno_desc,
                    p.nombres AS cajera_nombre
             FROM sesion_caja sc
             INNER JOIN caja c ON sc.caja_id = c.id_caja
             INNER JOIN local l ON c.local_id = l.id_local
             INNER JOIN turno t ON sc.turno_id = t.id_turno
             INNER JOIN postulante p ON sc.postulante_apertura_id = p.id_postulante
             WHERE sc.id_sesion = :id"
        );
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Corrige manualmente la fecha de operación y/o el turno de un cuadre ya creado.
     * Solo para ADMIN: sirve para regularizar cuadres que se reabrieron un día distinto
     * al que realmente corresponden (siempre se crean con fecha de hoy). Bloquea el
     * cambio si ya existe otra sesión para la misma caja+fecha+turno, para no chocar
     * con un cuadre real de ese día.
     */
    public function editarFechaTurno(int $sesionId, string $fecha, int $turnoId): bool|string
    {
        $sesion = $this->getSesionById($sesionId);
        if (!$sesion) return 'Sesión no encontrada';

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || !strtotime($fecha)) {
            return 'Fecha inválida';
        }

        $turnoStmt = $this->db->prepare("SELECT 1 FROM turno WHERE id_turno = :tid AND activo = 1");
        $turnoStmt->execute(['tid' => $turnoId]);
        if (!$turnoStmt->fetchColumn()) return 'Turno inválido';

        $dupStmt = $this->db->prepare(
            "SELECT id_sesion FROM sesion_caja
              WHERE caja_id = :cid AND fecha_operacion = :fecha AND turno_id = :tid
                AND id_sesion != :sid"
        );
        $dupStmt->execute([
            'cid' => $sesion['caja_id'], 'fecha' => $fecha, 'tid' => $turnoId, 'sid' => $sesionId,
        ]);
        if ($dupStmt->fetchColumn()) {
            return 'Ya existe otro cuadre de esta caja para esa fecha y turno';
        }

        $this->db->prepare(
            "UPDATE sesion_caja SET fecha_operacion = :fecha, turno_id = :tid WHERE id_sesion = :sid"
        )->execute(['fecha' => $fecha, 'tid' => $turnoId, 'sid' => $sesionId]);

        return true;
    }

    /**
     * Corrige la cajera real de un cuadre ya creado (solo admin). Actualiza tanto
     * sesion_caja.postulante_apertura_id (fuente usada en listados, reportes y
     * rendimiento) como la fila CAJERA de sesion_participante, para que quede
     * consistente en toda la app.
     */
    public function editarCajera(int $sesionId, int $postulanteId): bool|string
    {
        $sesion = $this->getSesionById($sesionId);
        if (!$sesion) return 'Sesión no encontrada';

        $chk = $this->db->prepare("SELECT 1 FROM postulante WHERE id_postulante = :pid");
        $chk->execute(['pid' => $postulanteId]);
        if (!$chk->fetchColumn()) return 'Trabajador no encontrado';

        $this->db->prepare(
            "UPDATE sesion_caja SET postulante_apertura_id = :pid WHERE id_sesion = :sid"
        )->execute(['pid' => $postulanteId, 'sid' => $sesionId]);

        $upd = $this->db->prepare(
            "UPDATE sesion_participante SET postulante_id = :pid
              WHERE sesion_id = :sid AND rol_participacion = 'CAJERA'"
        );
        $upd->execute(['pid' => $postulanteId, 'sid' => $sesionId]);
        if ($upd->rowCount() === 0) {
            $this->db->prepare(
                "INSERT INTO sesion_participante (sesion_id, postulante_id, rol_participacion, responsable_faltante)
                 VALUES (:sid, :pid, 'CAJERA', 1)"
            )->execute(['sid' => $sesionId, 'pid' => $postulanteId]);
        }

        return true;
    }

    /** Lista de sesiones con filtro de estado */
    public function getSesionesByEstado(string $estado): array
    {
        $stmt = $this->db->prepare(
            "SELECT sc.id_sesion, sc.estado, sc.saldo_inicial, sc.fecha_operacion,
                    l.id_local, c.descripcion AS caja_desc, l.descripcion AS local_desc,
                    t.descripcion AS turno_desc,
                    p.nombres AS cajera_nombre,
                    pv.nombres AS vendedora_nombre, pv.softpharma_usuario
             FROM sesion_caja sc
             INNER JOIN caja c ON sc.caja_id = c.id_caja
             INNER JOIN local l ON c.local_id = l.id_local
             INNER JOIN turno t ON sc.turno_id = t.id_turno
             INNER JOIN postulante p ON sc.postulante_apertura_id = p.id_postulante
             LEFT JOIN sesion_participante sp ON sp.sesion_id = sc.id_sesion AND sp.rol_participacion = 'VENDEDORA'
             LEFT JOIN postulante pv ON pv.id_postulante = sp.postulante_id
             WHERE sc.estado = :estado
             ORDER BY sc.fecha_operacion DESC, sc.fecha_apertura DESC"
        );
        $stmt->execute(['estado' => $estado]);
        return $stmt->fetchAll();
    }

    /** Sesiones recientes con filtros de caja, cajera y mes */
    public function getSesionesRecientes(int $cajaId = 0, int $cajeraId = 0, string $mes = ''): array
    {
        if (!$mes) $mes = date('Y-m');
        [$anio, $nmes] = explode('-', $mes);
        $desdeFecha = "{$anio}-{$nmes}-01";
        $hastaFecha = date('Y-m-t', strtotime($desdeFecha));

        $where  = "sc.fecha_operacion BETWEEN :desde AND :hasta";
        $params = ['desde' => $desdeFecha, 'hasta' => $hastaFecha];

        if ($cajaId > 0) {
            $where .= " AND sc.caja_id = :cid";
            $params['cid'] = $cajaId;
        }
        if ($cajeraId > 0) {
            $where .= " AND sc.postulante_apertura_id = :cajera";
            $params['cajera'] = $cajeraId;
        }

        $sql = "SELECT sc.id_sesion, sc.estado, sc.saldo_inicial,
                       sc.fecha_operacion, sc.fecha_apertura, sc.fecha_cierre,
                       sc.conciliacion_estado, sc.conciliacion_fecha,
                       (SELECT COUNT(*) FROM venta_erp_asignada vea
                         WHERE vea.sesion_id = sc.id_sesion) AS tiene_erp,
                       (SELECT COUNT(*) FROM auditoria_cuadre auc
                         WHERE auc.sesion_id = sc.id_sesion) AS num_auditoria,
                       c.id_caja, c.descripcion AS caja_desc, l.id_local,
                       l.descripcion AS local_desc,
                       t.descripcion AS turno_desc,
                       p.id_postulante AS cajera_id,
                       p.nombres AS cajera_nombre,
                       pv.nombres AS vendedor_nombre,
                       dc.num_operaciones_bcp,
                       (SELECT prev.id_sesion
                        FROM sesion_caja prev
                        INNER JOIN caja pc ON prev.caja_id = pc.id_caja
                        WHERE pc.id_caja = sc.caja_id
                          AND prev.id_sesion < sc.id_sesion
                        ORDER BY prev.id_sesion DESC LIMIT 1
                       ) AS sesion_anterior_id,
                       (
                           -- Si el cuadre ya se calculó (CERRADA), usar el valor guardado por
                           -- calcularYGuardarCuadre(), que ya incluye transferencias de saldo
                           -- aplicadas, ajustes, etc. Solo recalcular en vivo como vista previa
                           -- para sesiones aún no cuadradas.
                           COALESCE(dc.diferencia,
                               COALESCE(dc.total_efectivo_contado, 0) - (
                                   COALESCE(sc.saldo_inicial, 0)
                                   + COALESCE(dc.total_ventas_sistema, 0)
                                   - COALESCE(dc.total_gastos_sistema, 0)
                                   - COALESCE((
                                       SELECT SUM(ms.monto)
                                       FROM movimiento_sesion ms
                                       WHERE ms.sesion_id = sc.id_sesion
                                         AND ms.tipo_movimiento_id = 1
                                         AND ms.estado IN ('PENDIENTE','APROBADO')
                                   ), 0)
                               )
                           )
                       ) AS diferencia,
                       ic.id_incidencia   AS inc_id,
                       ic.tipo            AS inc_tipo,
                       ic.estado          AS inc_estado,
                       ic.monto_pendiente AS inc_pendiente,
                       (
                           (SELECT COUNT(*) FROM movimiento_sesion m1
                             INNER JOIN modo mo ON mo.id_modo = m1.modo_id
                             WHERE m1.sesion_id = sc.id_sesion AND m1.tipo_movimiento_id = 1 AND mo.descripcion != 'SoloBank')
                         + (SELECT COUNT(*) FROM movimiento_sesion m2
                             WHERE m2.sesion_id = sc.id_sesion AND m2.tipo_movimiento_id = 2 AND m2.modo_id = 1)
                         + (SELECT COUNT(*) FROM pago_personal  WHERE sesion_id = sc.id_sesion)
                         + (SELECT COUNT(*) FROM pago_local     WHERE sesion_id = sc.id_sesion)
                         + (SELECT COUNT(*) FROM pago_factura   WHERE sesion_id = sc.id_sesion)
                         + (SELECT COUNT(*) FROM pago_deposito  WHERE sesion_id = sc.id_sesion)
                       ) AS aud_total,
                       (
                           (SELECT COUNT(*) FROM movimiento_sesion m1
                             INNER JOIN modo mo ON mo.id_modo = m1.modo_id
                             WHERE m1.sesion_id = sc.id_sesion AND m1.tipo_movimiento_id = 1 AND mo.descripcion != 'SoloBank' AND m1.fecha_revision IS NOT NULL)
                         + (SELECT COUNT(*) FROM movimiento_sesion m2
                             WHERE m2.sesion_id = sc.id_sesion AND m2.tipo_movimiento_id = 2 AND m2.modo_id = 1 AND m2.fecha_revision IS NOT NULL)
                         + (SELECT COUNT(*) FROM pago_personal  WHERE sesion_id = sc.id_sesion AND fecha_revision IS NOT NULL)
                         + (SELECT COUNT(*) FROM pago_local     WHERE sesion_id = sc.id_sesion AND fecha_revision IS NOT NULL)
                         + (SELECT COUNT(*) FROM pago_factura   WHERE sesion_id = sc.id_sesion AND fecha_revision IS NOT NULL)
                         + (SELECT COUNT(*) FROM pago_deposito  WHERE sesion_id = sc.id_sesion AND fecha_revision IS NOT NULL)
                       ) AS aud_revisado
                FROM sesion_caja sc
                INNER JOIN caja c ON sc.caja_id = c.id_caja
                INNER JOIN local l ON c.local_id = l.id_local
                INNER JOIN turno t ON sc.turno_id = t.id_turno
                INNER JOIN postulante p ON sc.postulante_apertura_id = p.id_postulante
                LEFT JOIN sesion_participante sp ON sp.sesion_id = sc.id_sesion
                    AND sp.rol_participacion = 'VENDEDORA'
                LEFT JOIN postulante pv ON sp.postulante_id = pv.id_postulante
                LEFT JOIN detalle_cuadre dc ON dc.sesion_id = sc.id_sesion
                LEFT JOIN incidencia_contable ic ON ic.sesion_origen_id = sc.id_sesion
                WHERE {$where}
                ORDER BY sc.fecha_operacion DESC, sc.fecha_apertura DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function getCajasActivas(): array
    {
        return $this->db->query(
            "SELECT c.id_caja AS id, c.descripcion, l.descripcion AS local_desc
             FROM caja c INNER JOIN local l ON l.id_local = c.local_id
             WHERE c.activo = 1 ORDER BY l.descripcion, c.descripcion"
        )->fetchAll();
    }

    public function getCajerasActivas(): array
    {
        return $this->db->query(
            "SELECT DISTINCT p.id_postulante AS id, p.nombres
             FROM sesion_caja sc
             INNER JOIN postulante p ON p.id_postulante = sc.postulante_apertura_id
             ORDER BY p.nombres"
        )->fetchAll();
    }

    /**
     * Neto ya aplicado DIRECTAMENTE (fuera del conteo) al saldo base de esta sesión vía
     * confirmarRetiroKgyrForzado()/confirmarIngresoKgyrForzado() -- esas funciones restan/suman
     * el monto a saldo_proximo_dia/saldo_proxima_efectivo sin tocar el conteo físico. Si después
     * se recalcula el saldo base desde el conteo (corrección de conteo, reintento de guardado),
     * hay que volver a sumar este neto o ese ajuste directo queda borrado -- esto fue justo lo
     * que pasó con la sesión 2121 (caja 7): un retiro de S/10,000 aplicado directo el 05/12/2026
     * desapareció del saldo base al corregir el conteo el 07/12/2026, generando un faltante
     * fantasma de ~S/10,000 en la sesión siguiente (2166).
     */
    private function getAjusteDirectoAplicado(int $sesionId): float
    {
        $ret = $this->db->prepare(
            "SELECT COALESCE(SUM(monto),0) FROM retiro_kgyr
             WHERE sesion_base_ajustada_id = :sid AND estado = 'APLICADO_DIRECTO'"
        );
        $ret->execute(['sid' => $sesionId]);

        $ing = $this->db->prepare(
            "SELECT COALESCE(SUM(monto),0) FROM ingreso_kgyr
             WHERE sesion_base_ajustada_id = :sid AND estado = 'APLICADO_DIRECTO'"
        );
        $ing->execute(['sid' => $sesionId]);

        return round((float)$ing->fetchColumn() - (float)$ret->fetchColumn(), 2);
    }

    // ── Detalle cuadre — activos físicos (LO QUE ES) ──────
    // LO QUE ES = efectivo físico + saldo agente BCP.
    // Este total se convierte en la base del día siguiente.
    // Los pagos digitales (yape/visa/etc.) van en movimiento_sesion y
    // RESTAN de "LO QUE SE DICE" (no de lo físico).
    public function upsertDetalleCuadre(int $sesionId, array $activos): void
    {
        $d   = fn($v) => ($v === '' || $v === null) ? 0.00 : round((float)$v, 2);
        $int = fn($v) => ($v === '' || $v === null) ? 0 : (int)$v;

        // LO QUE ES = suma de todo el efectivo físico + saldo agente BCP
        $loQueEs = $d($activos['caja_exterior']) + $d($activos['monedas'])
                 + $d($activos['billetes'])      + $d($activos['caja_fuerte'])
                 + $d($activos['agente_bcp']);

        // La base que se propaga al día siguiente debe conservar cualquier ajuste
        // directo (retiro/ingreso KGyR) ya aplicado a esta sesión -- no solo el conteo.
        $baseProximoDia = round($loQueEs + $this->getAjusteDirectoAplicado($sesionId), 2);

        // Operaciones BCP divididas: solo ingresos + salida cuentan para el bono/ranking
        // (num_operaciones_bcp se sigue derivando de estas dos, "otros" queda solo como registro).
        // Venta de seguros suma su equivalencia en operaciones (así lo exige BBVA para el
        // cálculo del bono del agente). La venta de tarjetas ya NO suma (ver getEquivSeguroBcp).
        $opIngresos = $int($activos['oper_ingresos_bcp'] ?? null);
        $opSalida   = $int($activos['oper_salida_bcp']   ?? null);
        $opOtros    = $int($activos['oper_otros_bcp']    ?? null);
        $opSeguros  = $int($activos['oper_seguros_bcp']  ?? null);
        $opTarjetas = $int($activos['oper_tarjetas_bcp'] ?? null);
        $numOps     = $opIngresos + $opSalida + ($opSeguros * $this->getEquivSeguroBcp());

        $sql = "INSERT INTO detalle_cuadre
                    (sesion_id, monto_caja_exterior, monto_monedas, monto_billetes_caja,
                     monto_billetes_caja_fuerte, monto_agente_bcp,
                     total_efectivo_contado, saldo_proxima_efectivo, saldo_proximo_dia)
                VALUES
                    (:sid, :ext, :mon, :bil, :fut, :agb, :tef, :spef, :spd)
                ON DUPLICATE KEY UPDATE
                    monto_caja_exterior        = VALUES(monto_caja_exterior),
                    monto_monedas              = VALUES(monto_monedas),
                    monto_billetes_caja        = VALUES(monto_billetes_caja),
                    monto_billetes_caja_fuerte = VALUES(monto_billetes_caja_fuerte),
                    monto_agente_bcp           = VALUES(monto_agente_bcp),
                    total_efectivo_contado     = VALUES(total_efectivo_contado),
                    saldo_proxima_efectivo     = VALUES(saldo_proxima_efectivo),
                    saldo_proximo_dia          = VALUES(saldo_proximo_dia)";

        $this->db->prepare($sql)->execute([
            'sid'  => $sesionId,
            'ext'  => $d($activos['caja_exterior']),
            'mon'  => $d($activos['monedas']),
            'bil'  => $d($activos['billetes']),
            'fut'  => $d($activos['caja_fuerte']),
            'agb'  => $d($activos['agente_bcp']),
            'tef'  => $loQueEs,
            'spef' => $baseProximoDia,
            'spd'  => $baseProximoDia, // base día siguiente = LO QUE ES + ajuste directo ya aplicado
        ]);

        // Guardar número de operaciones BCP (columnas opcionales)
        try {
            $this->db->prepare(
                "UPDATE detalle_cuadre SET
                    num_operaciones_bcp = :ops,
                    oper_ingresos_bcp   = :ing,
                    oper_salida_bcp     = :sal,
                    oper_otros_bcp      = :otr,
                    oper_seguros_bcp    = :seg,
                    oper_tarjetas_bcp   = :tar
                 WHERE sesion_id = :sid"
            )->execute([
                'ops' => $numOps, 'ing' => $opIngresos, 'sal' => $opSalida, 'otr' => $opOtros,
                'seg' => $opSeguros, 'tar' => $opTarjetas,
                'sid' => $sesionId,
            ]);
        } catch (\PDOException) { /* columnas aún no existen en BD antigua */ }
    }

    // ── Pagos digitales individuales (movimiento_sesion INGRESO) ──
    public function addPagoDigital(int $sesionId, int $registradorId, int $modoId, float $monto, ?string $numOp): int
    {
        $this->db->prepare(
            "INSERT INTO movimiento_sesion
                (sesion_id, tipo_movimiento_id, modo_id, postulante_registro_id, monto, numero_operacion, estado)
             VALUES (:sid, 1, :modo, :reg, :mon, :num, 'PENDIENTE')"
        )->execute(['sid' => $sesionId, 'modo' => $modoId, 'reg' => $registradorId, 'mon' => $monto, 'num' => $numOp]);
        return (int)$this->db->lastInsertId();
    }

    public function getPagosDigitalesBySesion(int $sesionId): array
    {
        $stmt = $this->db->prepare(
            "SELECT ms.id_movimiento, ms.monto, ms.numero_operacion, ms.estado,
                    ms.fecha_movimiento, ms.fecha_revision, ms.observacion_revision,
                    pr.nombres AS revisor_nombre,
                    m.descripcion AS modo_desc, m.id_modo
             FROM movimiento_sesion ms
             INNER JOIN modo m ON ms.modo_id = m.id_modo
             LEFT JOIN postulante pr ON pr.id_postulante = ms.postulante_revision_id
             WHERE ms.sesion_id = :sid AND ms.tipo_movimiento_id = 1
             ORDER BY ms.fecha_movimiento DESC"
        );
        $stmt->execute(['sid' => $sesionId]);
        return $stmt->fetchAll();
    }

    public function deletePagoDigital(int $movId): bool
    {
        // Leer sesion_id antes de borrar para poder recalcular si la sesión ya está cerrada
        $rowStmt = $this->db->prepare(
            "SELECT sesion_id FROM movimiento_sesion
             WHERE id_movimiento = :id AND tipo_movimiento_id = 1 AND estado = 'PENDIENTE'"
        );
        $rowStmt->execute(['id' => $movId]);
        $sesionId = (int)($rowStmt->fetchColumn() ?: 0);

        $stmt = $this->db->prepare(
            "DELETE FROM movimiento_sesion
             WHERE id_movimiento = :id AND tipo_movimiento_id = 1 AND estado = 'PENDIENTE'"
        );
        $stmt->execute(['id' => $movId]);
        if ($stmt->rowCount() === 0) return false;

        // Si la sesión ya tiene cuadre guardado (está cerrada/observada/rechazada),
        // recalcular diferencia para que dc.diferencia refleje el pago eliminado.
        if ($sesionId > 0) {
            $estadoStmt = $this->db->prepare(
                "SELECT estado FROM sesion_caja WHERE id_sesion = :sid"
            );
            $estadoStmt->execute(['sid' => $sesionId]);
            $estado = $estadoStmt->fetchColumn();
            if (in_array($estado, ['CERRADA', 'APROBADA', 'OBSERVADA', 'RECHAZADA'], true)) {
                $this->recalcularDiferenciaCompleta($sesionId);
            }
        }

        return true;
    }

    public function getMovimientoById(int $movId, int $sesionId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT ms.id_movimiento, ms.sesion_id, ms.estado, ms.monto,
                    ms.numero_operacion, m.descripcion AS modo_desc
             FROM movimiento_sesion ms
             INNER JOIN modo m ON ms.modo_id = m.id_modo
             WHERE ms.id_movimiento = :mid AND ms.sesion_id = :sid
               AND ms.tipo_movimiento_id = 1"
        );
        $stmt->execute(['mid' => $movId, 'sid' => $sesionId]);
        return $stmt->fetch() ?: null;
    }

    public function adminDeleteMovimiento(int $movId): void
    {
        $this->db->prepare(
            "DELETE FROM movimiento_sesion
             WHERE id_movimiento = :id AND tipo_movimiento_id = 1"
        )->execute(['id' => $movId]);
    }

    public function confirmarPagoDigital(int $movId, int $revisorId, string $estado, ?string $observacion = null): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE movimiento_sesion
             SET estado = :est, postulante_revision_id = :rev, fecha_revision = NOW(),
                 observacion_revision = :obs
             WHERE id_movimiento = :id AND tipo_movimiento_id = 1"
        );
        $stmt->execute(['est' => $estado, 'rev' => $revisorId, 'obs' => $observacion, 'id' => $movId]);
        return $stmt->rowCount() > 0;
    }

    /** Todos los pagos digitales para la vista del supervisor */
    public function getAllPagosDigitales(
        string $estado    = '',
        int    $cajaId    = 0,
        int    $cajeraId  = 0,
        string $modo      = '',
        string $mes       = ''
    ): array {
        // SoloBank ya se verifica por su propio cruce de vales (código único
        // disponible/usado); no necesita pasar por esta cola de aprobación.
        $where  = "ms.tipo_movimiento_id = 1 AND m.descripcion != 'SoloBank'";
        $params = [];
        if ($estado) {
            $where .= " AND ms.estado = :est";
            $params['est'] = $estado;
        }
        if ($cajaId > 0) {
            $where .= " AND sc.caja_id = :cid";
            $params['cid'] = $cajaId;
        }
        if ($cajeraId > 0) {
            $where .= " AND sc.postulante_apertura_id = :cajera";
            $params['cajera'] = $cajeraId;
        }
        if ($modo) {
            $where .= " AND m.descripcion = :modo";
            $params['modo'] = $modo;
        }
        if ($mes) {
            [$anio, $nmes] = explode('-', $mes);
            $desdeFecha = "{$anio}-{$nmes}-01";
            $hastaFecha = date('Y-m-t', strtotime($desdeFecha));
            $where .= " AND sc.fecha_operacion BETWEEN :desde AND :hasta";
            $params['desde'] = $desdeFecha;
            $params['hasta'] = $hastaFecha;
        }
        $sql = "SELECT ms.id_movimiento, ms.monto, ms.numero_operacion, ms.estado,
                       ms.fecha_movimiento, m.descripcion AS modo_desc,
                       sc.id_sesion, sc.fecha_operacion,
                       c.descripcion AS caja_desc, l.descripcion AS local_desc,
                       p.nombres AS cajera_nombre,
                       pv.nombres AS vendedor_nombre
                FROM movimiento_sesion ms
                INNER JOIN modo m ON ms.modo_id = m.id_modo
                INNER JOIN sesion_caja sc ON ms.sesion_id = sc.id_sesion
                INNER JOIN caja c ON sc.caja_id = c.id_caja
                INNER JOIN local l ON c.local_id = l.id_local
                INNER JOIN postulante p ON sc.postulante_apertura_id = p.id_postulante
                LEFT JOIN sesion_participante sp ON sp.sesion_id = sc.id_sesion
                    AND sp.rol_participacion = 'VENDEDORA'
                LEFT JOIN postulante pv ON sp.postulante_id = pv.id_postulante
                WHERE {$where}
                ORDER BY ms.fecha_movimiento DESC
                LIMIT 500";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** Tabla, columna de id y columna de revisor por categoría de auditoría. */
    private const AUDITORIA_TABLAS = [
        'COBROS'   => ['movimiento_sesion', 'id_movimiento',     'postulante_revision_id'],
        'OTROS'    => ['movimiento_sesion', 'id_movimiento',     'postulante_revision_id'],
        'PERSONAL' => ['pago_personal',     'id_pago_personal',  'postulante_revisor_id'],
        'LOCAL'    => ['pago_local',        'id_pago_local',     'revisado_por_id'],
        'COMPRAS'  => ['pago_factura',      'id_pago_factura',   'revisado_por_id'],
        'DEPOSITO' => ['pago_deposito',     'id_pago_deposito',  'revisado_por_id'],
    ];

    /**
     * Auditoría unificada: junta cobros electrónicos (Yape/Plin, Visa/POS),
     * otros pagos, pago de personal, pago de local, compras y depósitos a KGyR
     * en un solo listado normalizado, con "revisado" como bandera independiente
     * de estado (fecha_revision IS NOT NULL) para no afectar reportes ni totales
     * que ya dependen del estado de cada tabla.
     */
    public function getAuditoriaMovimientos(
        string $categoria       = '',
        int    $cajaId          = 0,
        int    $cajeraId        = 0,
        string $estadoAuditoria = '',
        string $mes             = ''
    ): array {
        $params = [];
        $desdeFecha = $hastaFecha = null;
        if ($mes) {
            [$anio, $nmes] = explode('-', $mes);
            $desdeFecha = "{$anio}-{$nmes}-01";
            $hastaFecha = date('Y-m-t', strtotime($desdeFecha));
        }

        // COBROS usa su propio `estado` como fuente de verdad (alimenta el cálculo de caja),
        // así que su estado de auditoría se deriva de ahí. Las demás categorías usan la columna
        // independiente `resultado_revision`, que nunca toca el `estado` propio de cada tabla.
        $estadoCobros = "CASE ms.estado WHEN 'APROBADO' THEN 'REVISADO' WHEN 'RECHAZADO' THEN 'RECHAZADO' ELSE 'PENDIENTE' END";
        $estadoResto  = fn(string $alias) => "CASE WHEN {$alias}.fecha_revision IS NULL THEN 'PENDIENTE'
                                                    WHEN {$alias}.resultado_revision = 'RECHAZADO' THEN 'RECHAZADO'
                                                    ELSE 'REVISADO' END";

        $sql = "
            SELECT * FROM (
                SELECT ms.id_movimiento AS id, 'COBROS' AS categoria,
                       ms.monto, CONCAT(m.descripcion, ' — ', COALESCE(ms.numero_operacion,'—')) AS referencia,
                       ms.estado AS estado_original, {$estadoCobros} AS estado_auditoria,
                       ms.observacion_revision,
                       ms.fecha_movimiento AS fecha_mov,
                       sc.id_sesion, sc.fecha_operacion,
                       c.id_caja, c.descripcion AS caja_desc, l.descripcion AS local_desc,
                       p.id_postulante AS cajera_id, p.nombres AS cajera_nombre
                FROM movimiento_sesion ms
                INNER JOIN modo m ON m.id_modo = ms.modo_id
                INNER JOIN sesion_caja sc ON sc.id_sesion = ms.sesion_id
                INNER JOIN caja c ON c.id_caja = sc.caja_id
                INNER JOIN local l ON l.id_local = c.local_id
                INNER JOIN postulante p ON p.id_postulante = sc.postulante_apertura_id
                WHERE ms.tipo_movimiento_id = 1 AND m.descripcion != 'SoloBank'

                UNION ALL

                SELECT ms.id_movimiento, 'OTROS',
                       ms.monto, COALESCE(ms.descripcion,'—'),
                       ms.estado, {$estadoResto('ms')},
                       ms.observacion_revision,
                       ms.fecha_movimiento,
                       sc.id_sesion, sc.fecha_operacion,
                       c.id_caja, c.descripcion, l.descripcion,
                       p.id_postulante, p.nombres
                FROM movimiento_sesion ms
                INNER JOIN sesion_caja sc ON sc.id_sesion = ms.sesion_id
                INNER JOIN caja c ON c.id_caja = sc.caja_id
                INNER JOIN local l ON l.id_local = c.local_id
                INNER JOIN postulante p ON p.id_postulante = sc.postulante_apertura_id
                WHERE ms.tipo_movimiento_id = 2 AND ms.modo_id = 1

                UNION ALL

                SELECT pp.id_pago_personal, 'PERSONAL',
                       pp.monto, pb.nombres,
                       pp.estado, {$estadoResto('pp')},
                       pp.observacion_revision,
                       pp.fecha_pago,
                       sc.id_sesion, sc.fecha_operacion,
                       c.id_caja, c.descripcion, l.descripcion,
                       p.id_postulante, p.nombres
                FROM pago_personal pp
                INNER JOIN sesion_caja sc ON sc.id_sesion = pp.sesion_id
                INNER JOIN caja c ON c.id_caja = sc.caja_id
                INNER JOIN local l ON l.id_local = c.local_id
                INNER JOIN postulante p ON p.id_postulante = sc.postulante_apertura_id
                INNER JOIN postulante pb ON pb.id_postulante = pp.postulante_beneficiario_id

                UNION ALL

                SELECT pl.id_pago_local, 'LOCAL',
                       pl.monto, COALESCE(cg.descripcion, pl.numero_operacion, '—'),
                       pl.estado, {$estadoResto('pl')},
                       pl.observacion_revision,
                       pl.fecha_pago,
                       sc.id_sesion, sc.fecha_operacion,
                       c.id_caja, c.descripcion, l.descripcion,
                       p.id_postulante, p.nombres
                FROM pago_local pl
                INNER JOIN sesion_caja sc ON sc.id_sesion = pl.sesion_id
                INNER JOIN caja c ON c.id_caja = sc.caja_id
                INNER JOIN local l ON l.id_local = c.local_id
                INNER JOIN postulante p ON p.id_postulante = sc.postulante_apertura_id
                LEFT JOIN concepto_gastos_local cg ON cg.id_concepto = pl.concepto_id

                UNION ALL

                SELECT pf.id_pago_factura, 'COMPRAS',
                       pf.monto, COALESCE(pf.numero_comprobante, pf.tipo_documento, '—'),
                       pf.estado, {$estadoResto('pf')},
                       pf.observacion_revision,
                       pf.fecha_registro,
                       sc.id_sesion, sc.fecha_operacion,
                       c.id_caja, c.descripcion, l.descripcion,
                       p.id_postulante, p.nombres
                FROM pago_factura pf
                INNER JOIN sesion_caja sc ON sc.id_sesion = pf.sesion_id
                INNER JOIN caja c ON c.id_caja = sc.caja_id
                INNER JOIN local l ON l.id_local = c.local_id
                INNER JOIN postulante p ON p.id_postulante = sc.postulante_apertura_id

                UNION ALL

                SELECT pd.id_pago_deposito, 'DEPOSITO',
                       pd.monto, COALESCE(pd.numero_comprobante, '—'),
                       pd.estado, {$estadoResto('pd')},
                       pd.observacion_revision,
                       pd.fecha_registro,
                       sc.id_sesion, sc.fecha_operacion,
                       c.id_caja, c.descripcion, l.descripcion,
                       p.id_postulante, p.nombres
                FROM pago_deposito pd
                INNER JOIN sesion_caja sc ON sc.id_sesion = pd.sesion_id
                INNER JOIN caja c ON c.id_caja = sc.caja_id
                INNER JOIN local l ON l.id_local = c.local_id
                INNER JOIN postulante p ON p.id_postulante = sc.postulante_apertura_id
            ) aud
            WHERE 1=1";

        if ($categoria) {
            $sql .= " AND aud.categoria = :cat";
            $params['cat'] = $categoria;
        }
        if ($cajaId > 0) {
            $sql .= " AND aud.id_caja = :cid";
            $params['cid'] = $cajaId;
        }
        if ($cajeraId > 0) {
            $sql .= " AND aud.cajera_id = :cajera";
            $params['cajera'] = $cajeraId;
        }
        if (in_array($estadoAuditoria, ['PENDIENTE', 'REVISADO', 'RECHAZADO'], true)) {
            $sql .= " AND aud.estado_auditoria = :ea";
            $params['ea'] = $estadoAuditoria;
        }
        if ($desdeFecha) {
            $sql .= " AND aud.fecha_operacion BETWEEN :desde AND :hasta";
            $params['desde'] = $desdeFecha;
            $params['hasta'] = $hastaFecha;
        }
        $sql .= " ORDER BY aud.fecha_mov DESC LIMIT 500";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Aprueba, rechaza o vuelve a pendiente un registro de auditoría, sin tocar su `estado`
     * de negocio (usa `resultado_revision`, independiente). COBROS no pasa por aquí: su
     * `estado` ya alimenta el cálculo de caja, así que usa confirmarPagoDigital() en su lugar.
     */
    public function revisarAuditoria(string $categoria, int $id, int $revisorId, string $accion, ?string $observacion): bool
    {
        if (!isset(self::AUDITORIA_TABLAS[$categoria]) || $categoria === 'COBROS') return false;
        [$tabla, $pk, $colRevisor] = self::AUDITORIA_TABLAS[$categoria];

        $where = "{$pk} = :id";
        if ($tabla === 'movimiento_sesion') $where .= " AND tipo_movimiento_id = 2";

        if ($accion === 'PENDIENTE') {
            $sql = "UPDATE {$tabla} SET {$colRevisor} = NULL, fecha_revision = NULL,
                           resultado_revision = NULL, observacion_revision = NULL
                    WHERE {$where}";
            $stmt = $this->db->prepare($sql);
            $stmt->execute(['id' => $id]);
        } else {
            $resultado = $accion === 'APROBAR' ? 'APROBADO' : 'RECHAZADO';
            $sql = "UPDATE {$tabla} SET {$colRevisor} = :rev, fecha_revision = NOW(),
                           resultado_revision = :res, observacion_revision = :obs
                    WHERE {$where}";
            $stmt = $this->db->prepare($sql);
            $stmt->execute(['rev' => $revisorId, 'res' => $resultado, 'obs' => $observacion, 'id' => $id]);
        }
        return $stmt->rowCount() > 0;
    }

    /** Total de pagos digitales aprobados para la sesión (se usa en el cuadre) */
    public function sumDigitalAprobado(int $sesionId): float
    {
        $stmt = $this->db->prepare(
            "SELECT COALESCE(SUM(monto),0) FROM movimiento_sesion
             WHERE sesion_id = :sid AND tipo_movimiento_id = 1 AND estado = 'APROBADO'"
        );
        $stmt->execute(['sid' => $sesionId]);
        return (float)$stmt->fetchColumn();
    }

    /** Suma todos los digitales declarados (PENDIENTE + APROBADO).
     *  Los RECHAZADO no cuentan: se probó que eran falsos y no restan del efectivo esperado. */
    public function sumDigitalDeclarado(int $sesionId): float
    {
        $stmt = $this->db->prepare(
            "SELECT COALESCE(SUM(monto),0) FROM movimiento_sesion
             WHERE sesion_id = :sid AND tipo_movimiento_id = 1
               AND estado IN ('PENDIENTE','APROBADO')"
        );
        $stmt->execute(['sid' => $sesionId]);
        return (float)$stmt->fetchColumn();
    }

    /**
     * Fuente de verdad única para diferencia/resultado.
     * Usa la misma fórmula que reporte.php:
     *   loQueEs     = efectivo físico + rectificaciones post-cierre
     *   loQueSeDice = saldo_inicial + ventas + correcciones_venta
     *                 - gastos - digital_declarado + ajustes_esperado
     *                 + transferencias_netas - retiros + ingresos
     * Se llama tras cualquier cambio post-cierre para mantener dc.diferencia
     * siempre actualizado y consistente entre el índice, el reporte y las incidencias.
     */
    public function recalcularDiferenciaCompleta(int $sesionId): void
    {
        $sesion = $this->getSesionById($sesionId);
        if (!$sesion) return;

        $dcStmt = $this->db->prepare("SELECT * FROM detalle_cuadre WHERE sesion_id = :sid");
        $dcStmt->execute(['sid' => $sesionId]);
        $dc = $dcStmt->fetch();
        if (!$dc) return;

        // LO QUE ES: efectivo físico + rectificaciones (dinero encontrado / devuelto)
        $efectivoFisico = (float)($dc['total_efectivo_contado'] ?? 0);
        $rectStmt = $this->db->prepare(
            "SELECT COALESCE(SUM(monto),0) FROM rectificacion_cuadre WHERE sesion_id = :sid"
        );
        $rectStmt->execute(['sid' => $sesionId]);
        $sumRectifs = (float)$rectStmt->fetchColumn();
        $loQueEs = round($efectivoFisico + $sumRectifs, 2);

        // LO QUE SE DICE
        $saldoInicial = (float)($sesion['saldo_inicial'] ?? 0);
        $ventas       = (float)($dc['total_ventas_sistema'] ?? 0);
        $gastos       = (float)($dc['total_gastos_sistema'] ?? 0);

        $cvStmt = $this->db->prepare(
            "SELECT COALESCE(SUM(monto_nuevo - monto_anterior),0) FROM correccion_venta WHERE sesion_id = :sid"
        );
        $cvStmt->execute(['sid' => $sesionId]);
        $sumCorrVentas = (float)$cvStmt->fetchColumn();

        $digitalDeclarado = $this->sumDigitalDeclarado($sesionId);

        // AGREGAR → -monto (reduce lo esperado, disminuye el faltante)
        // QUITAR  → +monto (aumenta lo esperado)
        $ajStmt = $this->db->prepare(
            "SELECT COALESCE(SUM(CASE WHEN accion = 'AGREGAR' THEN -monto ELSE monto END),0)
             FROM ajuste_esperado WHERE sesion_id = :sid"
        );
        $ajStmt->execute(['sid' => $sesionId]);
        $sumAjustesEsp = (float)$ajStmt->fetchColumn();

        $trStmt = $this->db->prepare(
            "SELECT COALESCE(SUM(CASE
                WHEN sesion_aplicada_origen_id = :s1 THEN -monto
                WHEN sesion_aplicada_destino_id = :s2 THEN monto
                ELSE 0 END), 0)
             FROM transferencia_saldo
             WHERE sesion_aplicada_origen_id = :s3 OR sesion_aplicada_destino_id = :s4"
        );
        $trStmt->execute(['s1'=>$sesionId,'s2'=>$sesionId,'s3'=>$sesionId,'s4'=>$sesionId]);
        $transferenciasNetas = (float)$trStmt->fetchColumn();

        $rtStmt = $this->db->prepare("SELECT COALESCE(SUM(monto),0) FROM retiro_kgyr WHERE sesion_aplicada_id = :sid");
        $rtStmt->execute(['sid' => $sesionId]);
        $retirosNetos = (float)$rtStmt->fetchColumn();

        $igStmt = $this->db->prepare("SELECT COALESCE(SUM(monto),0) FROM ingreso_kgyr WHERE sesion_aplicada_id = :sid");
        $igStmt->execute(['sid' => $sesionId]);
        $ingresosNetos = (float)$igStmt->fetchColumn();

        $loQueSeDice = round(
            $saldoInicial + $ventas + $sumCorrVentas - $gastos - $digitalDeclarado
            + $sumAjustesEsp + $transferenciasNetas - $retirosNetos + $ingresosNetos,
            2
        );

        $diferencia = round($loQueEs - $loQueSeDice, 2);
        $resultado  = abs($diferencia) < 0.01 ? 'CONSISTENTE'
                    : ($diferencia > 0 ? 'SOBRANTE' : 'FALTANTE');

        $this->db->prepare(
            "UPDATE detalle_cuadre SET
                total_esperado_sistema = :esp,
                diferencia             = :dif,
                resultado_cuadre       = :res
             WHERE sesion_id = :sid"
        )->execute([
            'esp' => $loQueSeDice,
            'dif' => $diferencia,
            'res' => $resultado,
            'sid' => $sesionId,
        ]);

        $this->db->prepare(
            "UPDATE sesion_caja SET
                saldo_final_sistema = :esp,
                diferencia_final    = :dif
             WHERE id_sesion = :sid"
        )->execute([
            'esp' => $loQueSeDice,
            'dif' => $diferencia,
            'sid' => $sesionId,
        ]);
    }

    /** @deprecated Usar recalcularDiferenciaCompleta() */
    public function recalcularDiferencia(int $sesionId): void
    {
        $this->recalcularDiferenciaCompleta($sesionId);
    }

    /**
     * Auditoría de consistencia: compara dc.diferencia (lo que muestra /caja)
     * contra la fórmula live (lo que calculan /caja/reporte/{id} e /incidencias/{id})
     * en todas las sesiones con cuadre. Registra cada desviación encontrada en
     * log_consistencia_cuadre. Si $fix=true, corrige dc.diferencia de inmediato.
     */
    public function auditarConsistencia(bool $fix = false): array
    {
        $sesiones = $this->db->query(
            "SELECT sc.id_sesion, sc.saldo_inicial, sc.fecha_operacion,
                    p.nombres AS cajera,
                    dc.total_efectivo_contado, dc.total_ventas_sistema, dc.total_gastos_sistema,
                    dc.diferencia AS dif_guardada
             FROM sesion_caja sc
             INNER JOIN detalle_cuadre dc ON dc.sesion_id = sc.id_sesion
             INNER JOIN postulante p ON p.id_postulante = sc.postulante_apertura_id
             WHERE sc.estado IN ('CERRADA','APROBADA','OBSERVADA','RECHAZADA')
             ORDER BY sc.id_sesion ASC"
        )->fetchAll();

        $resultado = ['revisadas' => count($sesiones), 'ok' => 0, 'fallidas' => []];

        foreach ($sesiones as $s) {
            $sid = (int)$s['id_sesion'];

            $rectStmt = $this->db->prepare("SELECT COALESCE(SUM(monto),0) FROM rectificacion_cuadre WHERE sesion_id=:sid");
            $rectStmt->execute(['sid' => $sid]);
            $loQueEs = round((float)$s['total_efectivo_contado'] + (float)$rectStmt->fetchColumn(), 2);

            $cvStmt = $this->db->prepare("SELECT COALESCE(SUM(monto_nuevo - monto_anterior),0) FROM correccion_venta WHERE sesion_id=:sid");
            $cvStmt->execute(['sid' => $sid]);

            $digStmt = $this->db->prepare("SELECT COALESCE(SUM(monto),0) FROM movimiento_sesion WHERE sesion_id=:sid AND tipo_movimiento_id=1 AND estado IN ('PENDIENTE','APROBADO')");
            $digStmt->execute(['sid' => $sid]);

            $ajStmt = $this->db->prepare("SELECT COALESCE(SUM(CASE WHEN accion='AGREGAR' THEN -monto ELSE monto END),0) FROM ajuste_esperado WHERE sesion_id=:sid");
            $ajStmt->execute(['sid' => $sid]);

            $trStmt = $this->db->prepare(
                "SELECT COALESCE(SUM(CASE
                    WHEN sesion_aplicada_origen_id=:s1 THEN -monto
                    WHEN sesion_aplicada_destino_id=:s2 THEN monto
                    ELSE 0 END),0)
                 FROM transferencia_saldo
                 WHERE sesion_aplicada_origen_id=:s3 OR sesion_aplicada_destino_id=:s4"
            );
            $trStmt->execute(['s1'=>$sid,'s2'=>$sid,'s3'=>$sid,'s4'=>$sid]);

            $rtStmt = $this->db->prepare("SELECT COALESCE(SUM(monto),0) FROM retiro_kgyr WHERE sesion_aplicada_id=:sid");
            $rtStmt->execute(['sid' => $sid]);

            $igStmt = $this->db->prepare("SELECT COALESCE(SUM(monto),0) FROM ingreso_kgyr WHERE sesion_aplicada_id=:sid");
            $igStmt->execute(['sid' => $sid]);

            $loQueSeDice = round(
                (float)$s['saldo_inicial']
                + (float)$s['total_ventas_sistema']
                + (float)$cvStmt->fetchColumn()
                - (float)$s['total_gastos_sistema']
                - (float)$digStmt->fetchColumn()
                + (float)$ajStmt->fetchColumn()
                + (float)$trStmt->fetchColumn()
                - (float)$rtStmt->fetchColumn()
                + (float)$igStmt->fetchColumn(),
                2
            );

            $difLive     = round($loQueEs - $loQueSeDice, 2);
            $difGuardada = round((float)$s['dif_guardada'], 2);

            if (abs($difLive - $difGuardada) < 0.01) {
                $resultado['ok']++;
                // Si había un log pendiente de una desviación previa que ya quedó
                // resuelta (por un fix anterior u otra corrección), cerrarlo.
                try {
                    $this->db->prepare(
                        "UPDATE log_consistencia_cuadre
                            SET resuelto = 1, resuelto_en = NOW()
                          WHERE sesion_id = :sid AND resuelto = 0"
                    )->execute(['sid' => $sid]);
                } catch (\PDOException) { /* tabla log_consistencia_cuadre aún no existe */ }
                continue;
            }

            if ($fix) $this->recalcularDiferenciaCompleta($sid);

            try {
                $pendStmt = $this->db->prepare(
                    "SELECT id FROM log_consistencia_cuadre WHERE sesion_id = :sid AND resuelto = 0"
                );
                $pendStmt->execute(['sid' => $sid]);
                $pendId = $pendStmt->fetchColumn();

                $params = [
                    'sid'   => $sid,
                    'dg'    => $difGuardada,
                    'dl'    => $difLive,
                    'delta' => round($difLive - $difGuardada, 2),
                    'res'   => $fix ? 1 : 0,
                    'resen' => $fix ? date('Y-m-d H:i:s') : null,
                ];

                if ($pendId) {
                    $this->db->prepare(
                        "UPDATE log_consistencia_cuadre SET
                            diferencia_guardada = :dg, diferencia_calculada = :dl, delta = :delta,
                            detectado_en = NOW(), resuelto = :res, resuelto_en = :resen
                         WHERE id = :id"
                    )->execute([
                        'dg'    => $params['dg'],
                        'dl'    => $params['dl'],
                        'delta' => $params['delta'],
                        'res'   => $params['res'],
                        'resen' => $params['resen'],
                        'id'    => $pendId,
                    ]);
                } else {
                    $this->db->prepare(
                        "INSERT INTO log_consistencia_cuadre
                            (sesion_id, diferencia_guardada, diferencia_calculada, delta, resuelto, resuelto_en)
                         VALUES (:sid, :dg, :dl, :delta, :res, :resen)"
                    )->execute($params);
                }
            } catch (\PDOException) { /* tabla log_consistencia_cuadre aún no existe */ }

            $resultado['fallidas'][] = [
                'id_sesion'    => $sid,
                'cajera'       => $s['cajera'],
                'fecha'        => $s['fecha_operacion'],
                'dif_guardada' => $difGuardada,
                'dif_live'     => $difLive,
                'delta'        => round($difLive - $difGuardada, 2),
            ];
        }

        return $resultado;
    }

    // ── Gastos ─────────────────────────────────────────────
    /** Borra todos los gastos variables de la sesión (para re-insertar en update) */
    public function clearGastosSesion(int $sesionId): void
    {
        $this->db->prepare("DELETE FROM movimiento_sesion WHERE sesion_id = :sid AND tipo_movimiento_id = 2")
                 ->execute(['sid' => $sesionId]);
        $this->db->prepare("DELETE FROM pago_personal WHERE sesion_id = :sid")
                 ->execute(['sid' => $sesionId]);
        $this->db->prepare("DELETE FROM pago_local WHERE sesion_id = :sid")
                 ->execute(['sid' => $sesionId]);
        $this->db->prepare("DELETE FROM pago_factura  WHERE sesion_id = :sid")
                 ->execute(['sid' => $sesionId]);
        $this->db->prepare("DELETE FROM pago_deposito WHERE sesion_id = :sid")
                 ->execute(['sid' => $sesionId]);
    }

    public function insertGastoPersonal(int $sesionId, int $emisorId, int $beneficiarioId, float $monto, ?string $tipoPago): void
    {
        $this->db->prepare(
            "INSERT INTO pago_personal (sesion_id, postulante_emisor_id, postulante_beneficiario_id, monto, tipo_pago, estado)
             VALUES (:sid, :emi, :ben, :mon, :tp, 'PAGADO')"
        )->execute(['sid' => $sesionId, 'emi' => $emisorId, 'ben' => $beneficiarioId, 'mon' => $monto, 'tp' => $tipoPago ?? 'PAGO_TOTAL']);
    }

    public function insertGastoLocal(int $sesionId, int $localId, int $emisorId, float $monto, ?string $comprobante, int $tipoEgresoId = 0, ?int $conceptoId = null): void
    {
        $this->db->prepare(
            "INSERT INTO pago_local (sesion_id, tipo_egreso_id, local_id, postulante_emisor_id, concepto_id, monto, numero_operacion, estado)
             VALUES (:sid, :teid, :loc, :emi, :con, :mon, :comp, 'APROBADO')"
        )->execute(['sid' => $sesionId, 'teid' => $tipoEgresoId ?: null, 'loc' => $localId, 'emi' => $emisorId, 'con' => $conceptoId, 'mon' => $monto, 'comp' => $comprobante]);
    }

    public function insertGastoOtro(int $sesionId, int $registradorId, string $descripcion, float $monto): void
    {
        $this->db->prepare(
            "INSERT INTO movimiento_sesion (sesion_id, tipo_movimiento_id, modo_id, postulante_registro_id, descripcion, monto, estado)
             VALUES (:sid, 2, 1, :reg, :desc, :mon, 'APROBADO')"
        )->execute(['sid' => $sesionId, 'reg' => $registradorId, 'desc' => $descripcion, 'mon' => $monto]);
    }

    public function insertGastoDeposito(int $sesionId, int $emisorId, float $monto, ?string $comprobante): void
    {
        $this->db->prepare(
            "INSERT INTO pago_deposito (sesion_id, postulante_emisor_id, monto, numero_comprobante)
             VALUES (:sid, :emi, :mon, :comp)"
        )->execute(['sid' => $sesionId, 'emi' => $emisorId, 'mon' => $monto, 'comp' => $comprobante]);
    }

    public function insertGastoFactura(int $sesionId, int $emisorId, string $tipoDoc, float $monto, ?string $comprobante): void
    {
        $this->db->prepare(
            "INSERT INTO pago_factura (sesion_id, postulante_emisor_id, tipo_documento, monto, numero_comprobante)
             VALUES (:sid, :emi, :tdoc, :mon, :comp)"
        )->execute(['sid' => $sesionId, 'emi' => $emisorId, 'tdoc' => $tipoDoc, 'mon' => $monto, 'comp' => $comprobante]);
    }

    // ── Resumen de gastos de la sesión ─────────────────────
    public function getGastosSesion(int $sesionId): array
    {
        // Cargar catálogo de tipos para enriquecer cada fila
        $teByMode = [];
        $teById   = [];
        try {
            foreach ($this->db->query("SELECT * FROM tipo_egreso ORDER BY orden")->fetchAll() as $te) {
                $teById[$te['id_tipo_egreso']] = $te;
                if ($te['activo'] && !isset($teByMode[$te['modo_ref']])) {
                    $teByMode[$te['modo_ref']] = $te;
                }
            }
        } catch (\PDOException) { /* tabla aún no migrada */ }

        $fallback = fn(string $modo, string $label) => [
            'id_tipo_egreso' => 0, 'etiqueta' => $label, 'modo_ref' => $modo,
        ];

        $gastos = [];

        // Pagos personal
        $stmt = $this->db->prepare(
            "SELECT pp.id_pago_personal AS id, pp.monto,
                    pp.tipo_pago, NULL AS comprobante,
                    pb.nombres AS descripcion, pp.postulante_beneficiario_id AS ref_id,
                    pp.fecha_revision, pp.resultado_revision, pp.observacion_revision,
                    prev.nombres AS revisor_nombre
             FROM pago_personal pp
             INNER JOIN postulante pb ON pp.postulante_beneficiario_id = pb.id_postulante
             LEFT JOIN postulante prev ON prev.id_postulante = pp.postulante_revisor_id
             WHERE pp.sesion_id = :sid"
        );
        $stmt->execute(['sid' => $sesionId]);
        $te = $teByMode['PERSONAL'] ?? $fallback('PERSONAL', 'Pago de Personal');
        foreach ($stmt->fetchAll() as $row) {
            $gastos[] = $row + [
                'tipo_egreso_id'    => $te['id_tipo_egreso'],
                'etiqueta'          => $te['etiqueta'],
                'modo_ref'          => 'PERSONAL',
                'categoria_auditoria' => 'PERSONAL',
                'tipo_css'          => 'personal',
            ];
        }

        // Pagos local
        $stmt = $this->db->prepare(
            "SELECT pl.id_pago_local AS id, pl.monto, pl.numero_operacion AS comprobante,
                    l.descripcion, pl.local_id AS ref_id, pl.tipo_egreso_id,
                    pl.concepto_id, cg.descripcion AS concepto_desc,
                    pl.fecha_revision, pl.resultado_revision, pl.observacion_revision,
                    prev.nombres AS revisor_nombre
             FROM pago_local pl
             INNER JOIN local l ON pl.local_id = l.id_local
             LEFT JOIN concepto_gastos_local cg ON pl.concepto_id = cg.id_concepto
             LEFT JOIN postulante prev ON prev.id_postulante = pl.revisado_por_id
             WHERE pl.sesion_id = :sid"
        );
        $stmt->execute(['sid' => $sesionId]);
        $teLocal = $teByMode['LOCAL'] ?? $teByMode['CONCEPTO'] ?? $fallback('LOCAL', 'Pago de Local');
        foreach ($stmt->fetchAll() as $row) {
            $gastos[] = array_merge($row, [
                'tipo_egreso_id'    => $teLocal['id_tipo_egreso'],
                'etiqueta'          => $teLocal['etiqueta'],
                'modo_ref'          => 'LOCAL',
                'categoria_auditoria' => 'LOCAL',
                'tipo_css'          => 'concepto',
                'tipo_pago'         => null,
            ]);
        }

        // Otros pagos (movimiento_sesion EGRESO libre)
        $stmt = $this->db->prepare(
            "SELECT ms.id_movimiento AS id, ms.monto, NULL AS comprobante,
                    ms.descripcion, NULL AS ref_id, NULL AS tipo_pago,
                    NULL AS concepto_id, NULL AS concepto_desc, NULL AS tipo_documento,
                    ms.fecha_revision, ms.resultado_revision, ms.observacion_revision,
                    prev.nombres AS revisor_nombre
             FROM movimiento_sesion ms
             LEFT JOIN postulante prev ON prev.id_postulante = ms.postulante_revision_id
             WHERE ms.sesion_id = :sid AND ms.tipo_movimiento_id = 2"
        );
        $stmt->execute(['sid' => $sesionId]);
        $teLibre = $teByMode['LIBRE'] ?? $fallback('LIBRE', 'Otros pagos');
        foreach ($stmt->fetchAll() as $row) {
            $gastos[] = $row + [
                'tipo_egreso_id'    => $teLibre['id_tipo_egreso'],
                'etiqueta'          => $teLibre['etiqueta'],
                'modo_ref'          => 'LIBRE',
                'categoria_auditoria' => 'OTROS',
                'tipo_css'          => 'libre',
            ];
        }

        // Depósitos a KGyR
        $stmt = $this->db->prepare(
            "SELECT pd.id_pago_deposito AS id, pd.monto, pd.numero_comprobante AS comprobante,
                    NULL AS descripcion, NULL AS ref_id, NULL AS tipo_pago,
                    NULL AS concepto_id, NULL AS concepto_desc, NULL AS tipo_documento,
                    pd.fecha_revision, pd.resultado_revision, pd.observacion_revision,
                    prev.nombres AS revisor_nombre
             FROM pago_deposito pd
             LEFT JOIN postulante prev ON prev.id_postulante = pd.revisado_por_id
             WHERE pd.sesion_id = :sid"
        );
        $stmt->execute(['sid' => $sesionId]);
        $teDeposito = $teByMode['DEPOSITO'] ?? $fallback('DEPOSITO', 'Depósito a KGyR');
        foreach ($stmt->fetchAll() as $row) {
            $gastos[] = $row + [
                'tipo_egreso_id'    => $teDeposito['id_tipo_egreso'],
                'etiqueta'          => $teDeposito['etiqueta'],
                'modo_ref'          => 'DEPOSITO',
                'categoria_auditoria' => 'DEPOSITO',
                'tipo_css'          => 'personal',
            ];
        }

        // Pagos factura/compras
        $stmt = $this->db->prepare(
            "SELECT pf.id_pago_factura AS id, pf.monto, pf.numero_comprobante AS comprobante,
                    pf.tipo_documento, pf.tipo_documento AS descripcion, NULL AS ref_id,
                    pf.fecha_revision, pf.resultado_revision, pf.observacion_revision,
                    prev.nombres AS revisor_nombre
             FROM pago_factura pf
             LEFT JOIN postulante prev ON prev.id_postulante = pf.revisado_por_id
             WHERE pf.sesion_id = :sid"
        );
        $stmt->execute(['sid' => $sesionId]);
        $teFactura = $teByMode['FACTURA'] ?? $fallback('FACTURA', 'Pago de Facturas');
        foreach ($stmt->fetchAll() as $row) {
            $gastos[] = $row + [
                'tipo_egreso_id'    => $teFactura['id_tipo_egreso'],
                'etiqueta'          => $teFactura['etiqueta'],
                'modo_ref'          => 'FACTURA',
                'categoria_auditoria' => 'COMPRAS',
                'tipo_css'          => 'concepto',
                'tipo_pago'         => null,
            ];
        }

        foreach ($gastos as &$g) {
            $g['estado_auditoria'] = is_null($g['fecha_revision'])
                ? 'PENDIENTE'
                : ($g['resultado_revision'] === 'RECHAZADO' ? 'RECHAZADO' : 'REVISADO');
        }

        return $gastos;
    }

    public function sumGastosSesion(int $sesionId): float
    {
        $gastos = $this->getGastosSesion($sesionId);
        return array_sum(array_column($gastos, 'monto'));
    }

    private const GASTO_TABLAS = [
        'PERSONAL' => ['pago_personal',    'id_pago_personal'],
        'LOCAL'    => ['pago_local',       'id_pago_local'],
        'FACTURA'  => ['pago_factura',     'id_pago_factura'],
        'DEPOSITO' => ['pago_deposito',    'id_pago_deposito'],
        'LIBRE'    => ['movimiento_sesion','id_movimiento'],
    ];

    private function getGastoRow(string $modoRef, int $id): ?array
    {
        if (!isset(self::GASTO_TABLAS[$modoRef])) return null;
        [$tabla, $pk] = self::GASTO_TABLAS[$modoRef];
        $sql = "SELECT * FROM {$tabla} WHERE {$pk} = :id";
        if ($modoRef === 'LIBRE') $sql .= " AND tipo_movimiento_id = 2";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Recalcula total_gastos_sistema desde las tablas de gasto vivas y propaga la diferencia. */
    private function actualizarTotalGastos(int $sesionId): void
    {
        $this->db->prepare("UPDATE detalle_cuadre SET total_gastos_sistema = :g WHERE sesion_id = :sid")
            ->execute(['g' => $this->sumGastosSesion($sesionId), 'sid' => $sesionId]);
        $this->recalcularDiferenciaCompleta($sesionId);
    }

    /**
     * Edita el monto (y texto de referencia: N° operación/comprobante/descripción según el tipo)
     * de un egreso ya registrado. Requiere contraseña admin porque afecta sesiones cerradas.
     */
    public function editarGasto(string $modoRef, int $id, float $monto, ?string $texto, int $adminId, string $password): bool|string
    {
        if (!$this->verificarPasswordAdmin($adminId, $password)) return 'Contraseña incorrecta';
        if ($monto <= 0) return 'El monto debe ser mayor a 0';

        $gasto = $this->getGastoRow($modoRef, $id);
        if (!$gasto) return 'Egreso no encontrado';
        $sesionId = (int)$gasto['sesion_id'];

        switch ($modoRef) {
            case 'PERSONAL':
                $this->db->prepare("UPDATE pago_personal SET monto = :m WHERE id_pago_personal = :id")
                    ->execute(['m' => $monto, 'id' => $id]);
                break;
            case 'LOCAL':
                $this->db->prepare("UPDATE pago_local SET monto = :m, numero_operacion = :t WHERE id_pago_local = :id")
                    ->execute(['m' => $monto, 't' => $texto, 'id' => $id]);
                break;
            case 'FACTURA':
                $this->db->prepare("UPDATE pago_factura SET monto = :m, numero_comprobante = :t WHERE id_pago_factura = :id")
                    ->execute(['m' => $monto, 't' => $texto, 'id' => $id]);
                break;
            case 'DEPOSITO':
                $this->db->prepare("UPDATE pago_deposito SET monto = :m, numero_comprobante = :t WHERE id_pago_deposito = :id")
                    ->execute(['m' => $monto, 't' => $texto, 'id' => $id]);
                break;
            case 'LIBRE':
                $this->db->prepare("UPDATE movimiento_sesion SET monto = :m, descripcion = :t WHERE id_movimiento = :id")
                    ->execute(['m' => $monto, 't' => $texto ?: 'Otros pagos', 'id' => $id]);
                break;
            default:
                return 'Tipo de egreso inválido';
        }

        $this->audit(
            $sesionId, $adminId, 'GASTO_MODIFICADO', "{$modoRef} #{$id}",
            'S/ ' . number_format((float)$gasto['monto'], 2),
            'S/ ' . number_format($monto, 2)
        );

        $this->actualizarTotalGastos($sesionId);
        return true;
    }

    /** Elimina un egreso ya registrado. Requiere contraseña admin porque afecta sesiones cerradas. */
    public function eliminarGasto(string $modoRef, int $id, int $adminId, string $password): bool|string
    {
        if (!$this->verificarPasswordAdmin($adminId, $password)) return 'Contraseña incorrecta';
        if (!isset(self::GASTO_TABLAS[$modoRef])) return 'Tipo de egreso inválido';

        $gasto = $this->getGastoRow($modoRef, $id);
        if (!$gasto) return 'Egreso no encontrado';
        $sesionId = (int)$gasto['sesion_id'];

        [$tabla, $pk] = self::GASTO_TABLAS[$modoRef];
        $this->db->prepare("DELETE FROM {$tabla} WHERE {$pk} = :id")->execute(['id' => $id]);

        $this->audit(
            $sesionId, $adminId, 'GASTO_ELIMINADO', "{$modoRef} #{$id}",
            'S/ ' . number_format((float)$gasto['monto'], 2), '—'
        );

        $this->actualizarTotalGastos($sesionId);
        return true;
    }

    // ── Cerrar sesión (→ PENDIENTE_VENTA) ──────────────────
    public function cerrarSesion(int $sesionId, int $postulanteId): void
    {
        $this->db->prepare(
            "UPDATE sesion_caja SET
                estado = 'PENDIENTE_VENTA',
                bloqueado = 1,
                postulante_cierre_id = :pid,
                fecha_cierre = NOW()
             WHERE id_sesion = :sid"
        )->execute(['pid' => $postulanteId, 'sid' => $sesionId]);
    }

    // ── Ventas y cuadre ────────────────────────────────────
    public function insertVenta(int $sesionId, int $vendedorId, float $monto, bool $pendienteAsignar = false): void
    {
        // Borrar venta previa si existe (evitar duplicados en re-submit)
        $this->db->prepare("DELETE FROM reporte_venta WHERE sesion_id = :sid")->execute(['sid' => $sesionId]);
        $this->db->prepare(
            "INSERT INTO reporte_venta (sesion_id, postulante_vendedor_id, monto, venta_pendiente_asignar)
             VALUES (:sid, :vid, :mon, :pend)"
        )->execute(['sid' => $sesionId, 'vid' => $vendedorId, 'mon' => $monto, 'pend' => $pendienteAsignar ? 1 : 0]);
    }

    /**
     * Registra que un cierre de SOFTPHARMA quedó asignado a esta sesión
     * (bookkeeping + exclusividad). Una sesión puede tener más de una fila
     * aquí -- ej. dos vendedoras distintas vendieron en el mismo turno por
     * una cobertura a medio día.
     */
    /**
     * Para la PRIMERA venta de una sesion (todavia sin monto -- recien
     * cerrada por auto-match o por "cerrar sin ventas"). Bookkeeping puro,
     * la suma la hace quien llama (calcularYGuardarCuadre ya recibe el
     * monto final). Para una asignacion RETROACTIVA (cuadre ya cerrado,
     * via incidencia o el panel de conciliacion) usar
     * asignarVentaErpVerificando(), que decide solo si hace falta sumar.
     */
    public function registrarAsignacionErp(int $sesionId, array $cierre, ?int $adminId): void
    {
        $monto = (float)$cierre['venta_neta'];
        $this->db->prepare(
            "INSERT INTO venta_erp_asignada
                (sesion_id, id_caja_erp, usuario_erp, nombre_erp, venta_neta, monto_aplicado, fecha_cierre_erp, asignado_por_admin_id)
             VALUES (:sid, :idc, :uerp, :nerp, :mon, :map, :fcierre, :adminid)"
        )->execute([
            'sid' => $sesionId, 'idc' => (int)$cierre['id_caja'], 'uerp' => $cierre['usuario'],
            'nerp' => $cierre['nombre'] ?? null, 'mon' => $monto, 'map' => $monto,
            'fcierre' => $cierre['cierre'] ?? null, 'adminid' => $adminId,
        ]);
    }

    /**
     * Asigna un cierre de SOFTPHARMA a un cuadre YA CERRADO (retroactivo).
     * Si el monto actual del cuadre ya coincide con el del cierre (ej.
     * alguien lo tipeo a mano antes de que existiera este sistema), solo
     * queda marcado como verificado -- igual que Culqi "Conforme con lo
     * declarado" -- sin tocar el monto. Si no coincide, el monto real de
     * SOFTPHARMA REEMPLAZA lo que hubiera (sea S/0 de "cerrar sin ventas" o
     * un numero equivocado) -- nunca se suma, para no duplicar. Solo se
     * suma cuando ya existe otra venta ERP asignada a la misma sesion (dos
     * vendedoras cubriendo el mismo turno). Devuelve si hubo cambio de
     * monto o solo verificacion.
     */
    public function asignarVentaErpVerificando(int $sesionId, array $cierre, ?int $adminId): array
    {
        $ventaNeta     = (float)$cierre['venta_neta'];
        $actual        = $this->getTotalVentaActual($sesionId);
        $yaAsignadas   = $this->getAsignacionesErp($sesionId);
        $montoAplicado = 0.0;

        if (abs($actual - $ventaNeta) >= 0.50) {
            if (empty($yaAsignadas)) {
                // Primera venta ERP de esta sesion: lo que hubiera (0, o un
                // numero tipeado a mano antes de que existiera este sistema
                // y que no coincide) se REEMPLAZA por el monto real de
                // SOFTPHARMA -- nunca se suma, para no duplicar dinero.
                $nuevoTotal = round($ventaNeta, 2);
            } else {
                // Segunda vendedora en el mismo turno (cobertura a medio
                // dia): esto si es venta adicional de verdad, se suma a lo
                // que ya quedo correctamente asignado.
                $nuevoTotal = round($actual + $ventaNeta, 2);
            }
            $this->addCorreccionVenta(
                $sesionId, $nuevoTotal,
                "Venta SOFTPHARMA asignada: {$cierre['usuario']} (S/ " . number_format($ventaNeta, 2) . ")",
                $adminId
            );
            $montoAplicado = round($nuevoTotal - $actual, 2);
        }

        $this->db->prepare(
            "INSERT INTO venta_erp_asignada
                (sesion_id, id_caja_erp, usuario_erp, nombre_erp, venta_neta, monto_aplicado, fecha_cierre_erp, asignado_por_admin_id)
             VALUES (:sid, :idc, :uerp, :nerp, :mon, :map, :fcierre, :adminid)"
        )->execute([
            'sid' => $sesionId, 'idc' => (int)$cierre['id_caja'], 'uerp' => $cierre['usuario'],
            'nerp' => $cierre['nombre'] ?? null, 'mon' => $ventaNeta, 'map' => $montoAplicado,
            'fcierre' => $cierre['cierre'] ?? null, 'adminid' => $adminId,
        ]);

        $this->marcarVentaResueltaEnSesion($sesionId);

        return ['monto_aplicado' => $montoAplicado, 'verificado_sin_cambio' => $montoAplicado == 0.0];
    }

    /**
     * Quita una venta ERP asignada por error. Si habia sumado dinero al
     * cuadre, lo revierte con otra correccion (nunca se borra el rastro,
     * igual que el resto de correcciones). Si no queda ninguna venta ERP
     * asignada despues de quitarla, vuelve a marcar la sesion como
     * pendiente de asignar.
     */
    public function quitarAsignacionErp(int $idAsignacion, ?int $adminId): bool
    {
        $stmt = $this->db->prepare("SELECT * FROM venta_erp_asignada WHERE id_asignacion = :id");
        $stmt->execute(['id' => $idAsignacion]);
        $row = $stmt->fetch();
        if (!$row) return false;

        $sesionId      = (int)$row['sesion_id'];
        $montoAplicado = (float)$row['monto_aplicado'];

        if ($montoAplicado != 0.0) {
            $actual     = $this->getTotalVentaActual($sesionId);
            $nuevoTotal = round($actual - $montoAplicado, 2);
            $signo = $montoAplicado > 0 ? '-' : '+';
            $this->addCorreccionVenta(
                $sesionId, $nuevoTotal,
                "Venta SOFTPHARMA retirada: {$row['usuario_erp']} ({$signo}S/ " . number_format(abs($montoAplicado), 2) . ")",
                $adminId
            );
        }

        $this->db->prepare("DELETE FROM venta_erp_asignada WHERE id_asignacion = :id")->execute(['id' => $idAsignacion]);

        $cnt = $this->db->prepare("SELECT COUNT(*) FROM venta_erp_asignada WHERE sesion_id = :sid");
        $cnt->execute(['sid' => $sesionId]);
        if ((int)$cnt->fetchColumn() === 0) {
            $this->db->prepare("UPDATE reporte_venta SET venta_pendiente_asignar = 1 WHERE sesion_id = :sid")
                     ->execute(['sid' => $sesionId]);
        }

        return true;
    }

    public function getAsignacionesErp(int $sesionId): array
    {
        $stmt = $this->db->prepare(
            "SELECT vea.*, p.nombres AS asignado_por_nombre
             FROM venta_erp_asignada vea
             LEFT JOIN postulante p ON p.id_postulante = vea.asignado_por_admin_id
             WHERE vea.sesion_id = :sid ORDER BY vea.fecha_asignacion ASC"
        );
        $stmt->execute(['sid' => $sesionId]);
        return $stmt->fetchAll();
    }

    /**
     * Total de ventas vigente del cuadre: la base original (detalle_cuadre)
     * más cualquier corrección registrada después. Mismo cálculo que usa
     * addCorreccionVenta para su "monto_anterior" -- se expone acá para que
     * el que agrega una nueva corrección sepa sobre qué base está sumando.
     */
    public function getTotalVentaActual(int $sesionId): float
    {
        $baseStmt = $this->db->prepare("SELECT total_ventas_sistema FROM detalle_cuadre WHERE sesion_id = :sid");
        $baseStmt->execute(['sid' => $sesionId]);
        $totalOriginal = (float)($baseStmt->fetchColumn() ?? 0);

        $deltaStmt = $this->db->prepare(
            "SELECT COALESCE(SUM(monto_nuevo - monto_anterior), 0) FROM correccion_venta WHERE sesion_id = :sid"
        );
        $deltaStmt->execute(['sid' => $sesionId]);
        $sumDelta = (float)$deltaStmt->fetchColumn();

        return round($totalOriginal + $sumDelta, 2);
    }

    /**
     * Mapeo local_id (soloboticas.com) -> codigo de establecimiento en
     * SOFTPHARMA. Verificado contra datos reales (ver notas del proyecto).
     * Los locales que no estan aqui (ej. SB7) no tienen integracion con el
     * ERP todavia -- su cuadre se cierra siempre con "cerrar sin ventas".
     */
    public function getLocalSoftpharmaCodigo(int $localId): ?string
    {
        $mapa = [2 => 'SB2', 3 => 'SB3', 4 => 'SB4'];
        return $mapa[$localId] ?? null;
    }

    public function getLocalIdPorSoftpharmaCodigo(string $codigo): ?int
    {
        $mapa = ['SB2' => 2, 'SB3' => 3, 'SB4' => 4];
        return $mapa[strtoupper($codigo)] ?? null;
    }

    /**
     * Cuadres de un local/fecha para el puente con soloboticas-softpharma
     * (panel de conciliación en Django): cada uno con su venta actual
     * (base + correcciones) y el usuario SOFTPHARMA de la vendedora, para
     * que el panel pueda emparejar y, si hace falta, corregir desde ahí.
     */
    public function getSesionesParaBridge(string $fecha, int $localId): array
    {
        $stmt = $this->db->prepare(
            "SELECT sc.id_sesion, sc.estado, sc.turno_id, t.descripcion AS turno_desc,
                    sc.fecha_cierre AS cajera_fecha_cierre,
                    pc.nombres AS cajera_nombre,
                    pv.id_postulante AS vendedora_id, pv.nombres AS vendedora_nombre,
                    pv.softpharma_usuario
             FROM sesion_caja sc
             INNER JOIN caja ca ON ca.id_caja = sc.caja_id
             INNER JOIN turno t ON t.id_turno = sc.turno_id
             INNER JOIN postulante pc ON pc.id_postulante = sc.postulante_apertura_id
             LEFT JOIN sesion_participante sp ON sp.sesion_id = sc.id_sesion AND sp.rol_participacion = 'VENDEDORA'
             LEFT JOIN postulante pv ON pv.id_postulante = sp.postulante_id
             WHERE ca.local_id = :lid AND sc.fecha_operacion = :fecha AND sc.estado != 'ABIERTA'
             ORDER BY sc.turno_id"
        );
        $stmt->execute(['lid' => $localId, 'fecha' => $fecha]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['venta_actual'] = $this->getTotalVentaActual((int)$r['id_sesion']);
        }
        return $rows;
    }

    public function getVendedoraAsignada(int $sesionId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT p.id_postulante, p.nombres, p.apellidos, p.softpharma_usuario
             FROM sesion_participante sp
             INNER JOIN postulante p ON p.id_postulante = sp.postulante_id
             WHERE sp.sesion_id = :sid AND sp.rol_participacion = 'VENDEDORA'
             LIMIT 1"
        );
        $stmt->execute(['sid' => $sesionId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * IdCaja de SOFTPHARMA ya emparejados con algun cuadre de soloboticas.com
     * ese dia -- exclusividad: un cierre no puede asignarse a dos cuadres.
     * Acotado por fecha (los IdCaja de SOFTPHARMA son unicos globalmente,
     * pero esto reduce el tamano de la consulta).
     */
    public function getIdsCajaErpAsignados(string $fecha): array
    {
        $stmt = $this->db->prepare(
            "SELECT vea.id_caja_erp
             FROM venta_erp_asignada vea
             INNER JOIN sesion_caja sc ON sc.id_sesion = vea.sesion_id
             WHERE sc.fecha_operacion = :fecha"
        );
        $stmt->execute(['fecha' => $fecha]);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Para cada id_caja_erp asignado ese día, devuelve a qué sesión/caja/turno
     * quedó, para que el admin vea la lista COMPLETA de cierres de SOFTPHARMA
     * (incluidos los ya ocupados) y sepa de dónde quitarlo si está mal puesto.
     */
    public function getAsignacionesErpPorFecha(string $fecha): array
    {
        $stmt = $this->db->prepare(
            "SELECT vea.id_caja_erp, vea.sesion_id, c.descripcion AS caja_desc,
                    t.descripcion AS turno_desc, vea.usuario_erp
             FROM venta_erp_asignada vea
             INNER JOIN sesion_caja sc ON sc.id_sesion = vea.sesion_id
             INNER JOIN caja c ON c.id_caja = sc.caja_id
             INNER JOIN turno t ON t.id_turno = sc.turno_id
             WHERE sc.fecha_operacion = :fecha"
        );
        $stmt->execute(['fecha' => $fecha]);
        $map = [];
        foreach ($stmt->fetchAll() as $r) {
            $map[(int)$r['id_caja_erp']] = $r;
        }
        return $map;
    }

    public function marcarVentaResueltaEnSesion(int $sesionId): void
    {
        $this->db->prepare("UPDATE reporte_venta SET venta_pendiente_asignar = 0 WHERE sesion_id = :sid")
                 ->execute(['sid' => $sesionId]);
    }

    /**
     * Guarda la conclusión que el panel de conciliación (Django) reportó
     * para este turno -- solo informativo, alimenta el semáforo de /caja.
     * Se sobreescribe cada vez que el admin vuelve a mirar ese día allá, no
     * hay historial de esto.
     */
    public function marcarConciliacion(int $sesionId, string $estado): void
    {
        $this->db->prepare(
            "UPDATE sesion_caja SET conciliacion_estado = :est, conciliacion_fecha = NOW()
             WHERE id_sesion = :sid"
        )->execute(['est' => $estado, 'sid' => $sesionId]);
    }

    public function calcularYGuardarCuadre(int $sesionId, float $ventas): array
    {
        $sesion = $this->getSesionById($sesionId);
        if (!$sesion) return [];

        // Siempre usar la base real del predecesor (no el saldo_inicial almacenado,
        // que puede estar desactualizado si el arqueo anterior tuvo ajustes posteriores).
        // excluirSesionId=$sesionId: si esta funcion se llama dos veces para la
        // misma sesion (reintento), que no se tome a si misma como predecesor.
        $saldo_inicial = $this->getSaldoBase((int)$sesion['caja_id'], $sesionId);

        // Actualizar saldo_inicial en la sesión para que quede consistente
        $this->db->prepare("UPDATE sesion_caja SET saldo_inicial = :sal WHERE id_sesion = :sid")
                 ->execute(['sal' => $saldo_inicial, 'sid' => $sesionId]);

        $total_gastos  = $this->sumGastosSesion($sesionId);

        // LO QUE ES: activos físicos (caja exterior + monedas + billetes + caja fuerte + agente BCP)
        $dc = $this->db->prepare("SELECT * FROM detalle_cuadre WHERE sesion_id = :sid");
        $dc->execute(['sid' => $sesionId]);
        $detalle = $dc->fetch() ?? [];

        $efectivo_fisico  = (float)($detalle['total_efectivo_contado'] ?? 0); // = LO QUE ES

        // LO QUE SE DICE: base + ventas - gastos - digitales aprobados
        // Los pagos digitales (yape/plin/visa/pos/trans) restan porque no son efectivo físico.
        $digital_aprobado = $this->sumDigitalDeclarado($sesionId);

        // Transferencias de saldo CONFIRMADAS aún no aplicadas a ningún cuadre de esta caja:
        // el efectivo que sale hacia otra caja resta de "lo que se dice" (caja origen) y el
        // que entra suma (caja destino). El efectivo físico ya refleja el traslado, así que
        // esto evita un FALTANTE/SOBRANTE falso por el monto transferido. Cada una se aplica
        // al primer cuadre que se calcule para esta caja después de confirmarse (hoy o
        // cualquier día futuro), y queda marcada para no aplicarse dos veces.
        $transferenciasPendientes = $this->getTransferenciasPendientesAplicar((int)$sesion['caja_id'], $sesionId);
        $transferenciasNetas = array_sum(array_column($transferenciasPendientes, 'efecto'));

        // Retiros de efectivo registrados por el admin para depósito a Grupo KGyR,
        // pendientes de aplicar al cuadre de esta caja: restan de "lo que se dice"
        // porque el efectivo físico ya salió de la caja. Se marcan como aplicados
        // al primer cuadre que se calcule para esta caja después de registrarse.
        $retirosPendientes = $this->getRetirosPendientesAplicar((int)$sesion['caja_id'], $sesionId);
        $retirosNetos = array_sum(array_column($retirosPendientes, 'monto'));

        $ingresosPendientes = $this->getIngresosPendientesAplicar((int)$sesion['caja_id'], $sesionId);
        $ingresosNetos = array_sum(array_column($ingresosPendientes, 'monto'));

        $total_esperado   = round($saldo_inicial + $ventas - $total_gastos - $digital_aprobado + $transferenciasNetas - $retirosNetos + $ingresosNetos, 2);

        // Diferencia: LO QUE ES − LO QUE SE DICE
        $total_contado = $efectivo_fisico;
        $diferencia    = round($total_contado - $total_esperado, 2);

        $resultado = abs($diferencia) < 0.01 ? 'CONSISTENTE'
                   : ($diferencia > 0 ? 'SOBRANTE' : 'FALTANTE');

        // Actualizar detalle_cuadre
        $this->db->prepare(
            "UPDATE detalle_cuadre SET
                total_contado_general  = :tco,
                total_ventas_sistema   = :ven,
                total_gastos_sistema   = :gas,
                total_esperado_sistema = :esp,
                diferencia             = :dif,
                resultado_cuadre       = :res
             WHERE sesion_id = :sid"
        )->execute([
            'tco' => $total_contado,
            'ven' => $ventas,
            'gas' => $total_gastos,
            'esp' => $total_esperado,
            'dif' => $diferencia,
            'res' => $resultado,
            'sid' => $sesionId,
        ]);

        // Cambiar estado → CERRADA
        $this->db->prepare(
            "UPDATE sesion_caja SET
                estado = 'CERRADA',
                saldo_final_sistema = :esp,
                saldo_final_contado = :con,
                diferencia_final    = :dif
             WHERE id_sesion = :sid"
        )->execute([
            'esp' => $total_esperado,
            'con' => $total_contado,
            'dif' => $diferencia,
            'sid' => $sesionId,
        ]);

        // Marcar las transferencias como aplicadas en este lado, para que no se vuelvan
        // a contar en el siguiente cuadre de esta caja.
        foreach ($transferenciasPendientes as $tr) {
            $columna = $tr['lado'] === 'ORIGEN' ? 'sesion_aplicada_origen_id' : 'sesion_aplicada_destino_id';
            $this->db->prepare("UPDATE transferencia_saldo SET {$columna} = :sid WHERE id = :tid")
                     ->execute(['sid' => $sesionId, 'tid' => $tr['id']]);
        }

        // Marcar los retiros KGyR como aplicados en este cuadre, para que no se
        // vuelvan a contar en el siguiente cuadre de esta caja.
        foreach ($retirosPendientes as $rt) {
            $this->db->prepare("UPDATE retiro_kgyr SET sesion_aplicada_id = :sid WHERE id = :rid")
                     ->execute(['sid' => $sesionId, 'rid' => $rt['id']]);
        }

        foreach ($ingresosPendientes as $ig) {
            $this->db->prepare("UPDATE ingreso_kgyr SET sesion_aplicada_id = :sid WHERE id = :iid")
                     ->execute(['sid' => $sesionId, 'iid' => $ig['id']]);
        }

        return [
            'saldo_inicial'      => $saldo_inicial,
            'total_ventas'       => $ventas,
            'total_gastos'       => $total_gastos,
            'total_esperado'     => $total_esperado,
            'efectivo_fisico'    => $efectivo_fisico,
            'digital_aprobado'   => $digital_aprobado,
            'transferencias_netas' => $transferenciasNetas,
            'retiros_netos'      => $retirosNetos,
            'ingresos_netos'     => $ingresosNetos,
            'total_contado'      => $total_contado,
            'diferencia'         => $diferencia,
            'resultado'          => $resultado,
            'saldo_proximo_dia'  => (float)($detalle['saldo_proximo_dia'] ?? 0),
        ];
    }

    // ── Reporte completo ───────────────────────────────────
    public function getReporte(int $sesionId): array
    {
        $sesion  = $this->getSesionById($sesionId);
        $dc      = $this->db->prepare("SELECT * FROM detalle_cuadre WHERE sesion_id = :sid");
        $dc->execute(['sid' => $sesionId]);
        $detalle = $dc->fetch() ?? [];

        $rv = $this->db->prepare("SELECT monto, postulante_vendedor_id FROM reporte_venta WHERE sesion_id = :sid LIMIT 1");
        $rv->execute(['sid' => $sesionId]);
        $venta = $rv->fetch();

        $gastos  = $this->getGastosSesion($sesionId);
        $rectifs = $this->getRectificaciones($sesionId);

        // Pagos digitales detallados para el reporte (LO QUE SE DICE)
        $digitales        = $this->getPagosDigitalesBySesion($sesionId);
        $digital_aprobado = $this->sumDigitalDeclarado($sesionId);

        // Cobros por POS (Culqi) asignados a este cuadre como sustento — detalle transacción
        // por transacción (incluye banco) y también agregado por lote (para el badge de conformidad)
        $tpRepo             = new TerminalPosRepository();
        $lotesVisa          = $tpRepo->getLotesAsignados($sesionId);
        $transaccionesVisa  = $tpRepo->getTransaccionesAsignadasBySesion($sesionId);

        // Vendedor (si existe)
        $vStmt = $this->db->prepare(
            "SELECT pv.nombres AS vendedor_nombre
             FROM sesion_participante sp
             INNER JOIN postulante pv ON sp.postulante_id = pv.id_postulante
             WHERE sp.sesion_id = :sid AND sp.rol_participacion = 'VENDEDORA' LIMIT 1"
        );
        $vStmt->execute(['sid' => $sesionId]);
        $vendedor = $vStmt->fetchColumn() ?: null;

        $tiposRect       = $this->getTiposRectificacion();
        $ajustesEsperado = $this->getAjustesEsperado($sesionId);
        $modos           = $this->getModosPago();
        $staff           = $this->getStaffActivo();
        $locales         = $this->getLocales();
        $conceptos       = $this->getConceptosGasto();

        $correccionesVenta = $this->getCorreccionesVenta($sesionId);
        $sumCorrDelta = array_sum(array_map(
            fn($c) => (float)$c['monto_nuevo'] - (float)$c['monto_anterior'],
            $correccionesVenta
        ));

        return compact('sesion', 'detalle', 'venta', 'gastos', 'rectifs', 'tiposRect', 'digitales', 'digital_aprobado', 'lotesVisa', 'transaccionesVisa', 'vendedor', 'ajustesEsperado', 'modos', 'staff', 'locales', 'conceptos', 'correccionesVenta', 'sumCorrDelta');
    }

    // ── Eliminar sesión y todos sus hijos ──────────────────
    public function eliminarSesion(int $sesionId): void
    {
        // Obtener cajera, vendedora, fecha y turno antes de borrar
        $stmtInfo = $this->db->prepare(
            "SELECT sc.postulante_apertura_id AS cajera_id,
                    sc.fecha_operacion, sc.turno_id,
                    sp.postulante_id AS vendedora_id
             FROM sesion_caja sc
             LEFT JOIN sesion_participante sp
                    ON sp.sesion_id = sc.id_sesion AND sp.rol_participacion = 'VENDEDORA'
             WHERE sc.id_sesion = :sid LIMIT 1"
        );
        $stmtInfo->execute(['sid' => $sesionId]);
        $info = $stmtInfo->fetch();

        // Eliminar encuestas (asistencia) registradas mutuamente para esta sesión:
        //   vendedora registrada por cajera, y cajera registrada por vendedora
        if ($info && $info['cajera_id'] && $info['vendedora_id']) {
            $cid   = (int)$info['cajera_id'];
            $vid   = (int)$info['vendedora_id'];
            $fecha = $info['fecha_operacion'];
            $tid   = (int)$info['turno_id'];

            $cond = "(postulante_id = :vid  AND registrado_por_id = :cid  AND fecha = :fecha  AND turno_id = :tid)
                  OR (postulante_id = :cid2 AND registrado_por_id = :vid2 AND fecha = :fecha2 AND turno_id = :tid2)";
            $p    = ['vid'=>$vid,'cid'=>$cid,'fecha'=>$fecha,'tid'=>$tid,
                     'cid2'=>$cid,'vid2'=>$vid,'fecha2'=>$fecha,'tid2'=>$tid];

            $this->db->prepare(
                "DELETE ac FROM asistencia_checklist ac
                 INNER JOIN asistencia a ON ac.asistencia_id = a.id_asistencia
                 WHERE {$cond}"
            )->execute($p);
            $this->db->prepare("DELETE FROM asistencia WHERE {$cond}")->execute($p);
        }

        // Liberar vales SoloBank vinculados antes de borrar los movimientos
        $this->db->prepare(
            "UPDATE solobank_vales
                SET estado = 'DISPONIBLE', sesion_id = NULL, movimiento_id = NULL
              WHERE sesion_id = :sid"
        )->execute(['sid' => $sesionId]);

        // Liberar transferencias/retiros/ingresos KGyR que ya habían quedado aplicados
        // a esta sesión: el dinero ya se movió físicamente aunque este cuadre esté mal
        // y se borre, así que deben volver a quedar pendientes para aplicarse en el
        // siguiente cuadre real de la caja, en vez de perderse apuntando a una sesión
        // que ya no existe.
        $this->db->prepare(
            "UPDATE transferencia_saldo SET sesion_aplicada_origen_id = NULL WHERE sesion_aplicada_origen_id = :sid"
        )->execute(['sid' => $sesionId]);
        $this->db->prepare(
            "UPDATE transferencia_saldo SET sesion_aplicada_destino_id = NULL WHERE sesion_aplicada_destino_id = :sid"
        )->execute(['sid' => $sesionId]);
        $this->db->prepare(
            "UPDATE retiro_kgyr SET sesion_aplicada_id = NULL WHERE sesion_aplicada_id = :sid"
        )->execute(['sid' => $sesionId]);
        $this->db->prepare(
            "UPDATE ingreso_kgyr SET sesion_aplicada_id = NULL WHERE sesion_aplicada_id = :sid"
        )->execute(['sid' => $sesionId]);

        // Orden de borrado respetando FKs
        $tablas = [
            "DELETE FROM deposito_kgyr         WHERE sesion_id = :sid",
            "DELETE FROM auditoria_cuadre      WHERE sesion_id = :sid",
            "DELETE FROM transferencia_caja    WHERE sesion_origen_id  = :sid",
            "DELETE FROM transferencia_caja    WHERE sesion_destino_id = :sid",
            "DELETE FROM incidencia            WHERE sesion_id = :sid",
            "DELETE FROM vale_regularizacion   WHERE sesion_origen_id  = :sid",
            "DELETE FROM vale_regularizacion   WHERE sesion_destino_id = :sid",
            "DELETE FROM rectificacion_cuadre  WHERE sesion_id = :sid",
            "DELETE FROM ajuste_esperado       WHERE sesion_id = :sid",
            "DELETE FROM correccion_venta      WHERE sesion_id = :sid",
            "DELETE FROM detalle_cuadre        WHERE sesion_id = :sid",
            "DELETE FROM movimiento_sesion     WHERE sesion_id = :sid",
            "DELETE FROM pago_personal         WHERE sesion_id = :sid",
            "DELETE FROM pago_local            WHERE sesion_id = :sid",
            "DELETE FROM pago_factura          WHERE sesion_id = :sid",
            "DELETE FROM pago_deposito         WHERE sesion_id = :sid",
            "DELETE FROM reporte_venta          WHERE sesion_id = :sid",
            "DELETE FROM horario_rendimiento    WHERE sesion_caja_id = :sid",
            "DELETE FROM sesion_participante    WHERE sesion_id = :sid",
            // Incidencias: movimientos → vales → incidencia
            "DELETE mic FROM movimiento_incidencia_contable mic
               INNER JOIN incidencia_contable ic ON mic.incidencia_id = ic.id_incidencia
               WHERE ic.sesion_origen_id = :sid",
            "DELETE vr FROM vale_regularizacion vr
               INNER JOIN incidencia_contable ic ON ic.id_incidencia = vr.incidencia_origen_id
               WHERE ic.sesion_origen_id = :sid",
            "DELETE FROM incidencia_contable   WHERE sesion_origen_id = :sid",
            "DELETE FROM sesion_caja           WHERE id_sesion = :sid",
        ];
        foreach ($tablas as $sql) {
            $this->db->prepare($sql)->execute(['sid' => $sesionId]);
        }
    }

    // ── Rendimiento ────────────────────────────────────────

    /**
     * Registra operaciones BCP de la cajera al cerrar el arqueo.
     * Falla silenciosamente si no hay horario_slot coincidente.
     */
    public function registrarRendimientoCajera(int $sesionId): void
    {
        try {
            // Datos de la sesión
            $stmt = $this->db->prepare(
                "SELECT sc.postulante_apertura_id, sc.turno_id, sc.fecha_operacion,
                        ca.local_id, dc.num_operaciones_bcp,
                        dc.oper_ingresos_bcp, dc.oper_salida_bcp, dc.oper_otros_bcp,
                        dc.oper_seguros_bcp, dc.oper_tarjetas_bcp
                 FROM sesion_caja sc
                 INNER JOIN caja ca ON ca.id_caja = sc.caja_id
                 LEFT  JOIN detalle_cuadre dc ON dc.sesion_id = sc.id_sesion
                 WHERE sc.id_sesion = :sid LIMIT 1"
            );
            $stmt->execute(['sid' => $sesionId]);
            $s = $stmt->fetch();
            if (!$s) return;

            // Buscar el slot de la cajera en esa fecha+turno+local
            $stmtSlot = $this->db->prepare(
                "SELECT hs.id_slot FROM horario_slot hs
                 INNER JOIN rol_horario rh ON hs.rol_horario_id = rh.id_rol_horario
                 WHERE hs.postulante_id = :pid
                   AND hs.fecha_dia     = :fecha
                   AND hs.turno_id      = :tid
                   AND hs.local_id      = :lid
                   AND rh.codigo        = 'CAJERA'
                 LIMIT 1"
            );
            $stmtSlot->execute([
                'pid'   => $s['postulante_apertura_id'],
                'fecha' => $s['fecha_operacion'],
                'tid'   => $s['turno_id'],
                'lid'   => $s['local_id'],
            ]);
            $slotId = $stmtSlot->fetchColumn();
            if (!$slotId) return;

            $this->db->prepare(
                "INSERT INTO horario_rendimiento
                    (horario_slot_id, postulante_id, sesion_caja_id, fecha, local_id, turno_id, rol_codigo,
                     operaciones_bcp, oper_ingresos_bcp, oper_salida_bcp, oper_otros_bcp,
                     oper_seguros_bcp, oper_tarjetas_bcp)
                 VALUES (:slot, :pid, :sid, :fecha, :lid, :tid, 'CAJERA', :ops, :ing, :sal, :otr, :seg, :tar)
                 ON DUPLICATE KEY UPDATE
                    postulante_id      = VALUES(postulante_id),
                    operaciones_bcp    = VALUES(operaciones_bcp),
                    oper_ingresos_bcp  = VALUES(oper_ingresos_bcp),
                    oper_salida_bcp    = VALUES(oper_salida_bcp),
                    oper_otros_bcp     = VALUES(oper_otros_bcp),
                    oper_seguros_bcp   = VALUES(oper_seguros_bcp),
                    oper_tarjetas_bcp  = VALUES(oper_tarjetas_bcp),
                    sesion_caja_id     = VALUES(sesion_caja_id)"
            )->execute([
                'slot'  => $slotId,
                'pid'   => $s['postulante_apertura_id'],
                'sid'   => $sesionId,
                'fecha' => $s['fecha_operacion'],
                'lid'   => $s['local_id'],
                'tid'   => $s['turno_id'],
                'ops'   => $s['num_operaciones_bcp'] ?? 0,
                'ing'   => $s['oper_ingresos_bcp'],
                'sal'   => $s['oper_salida_bcp'],
                'otr'   => $s['oper_otros_bcp'],
                'seg'   => $s['oper_seguros_bcp']  ?? 0,
                'tar'   => $s['oper_tarjetas_bcp'] ?? 0,
            ]);
        } catch (\Throwable) { /* no bloquear el flujo de caja */ }
    }

    /**
     * Registra las ventas de la vendedora al enviar el monto de ventas.
     * Falla silenciosamente si no hay horario_slot coincidente.
     */
    public function registrarRendimientoVendedora(int $sesionId, float $monto): void
    {
        try {
            // Datos de la sesión + vendedora desde sesion_participante
            $stmt = $this->db->prepare(
                "SELECT sc.turno_id, sc.fecha_operacion, ca.local_id,
                        sp.postulante_id AS vendedora_id
                 FROM sesion_caja sc
                 INNER JOIN caja ca ON ca.id_caja = sc.caja_id
                 INNER JOIN sesion_participante sp
                        ON sp.sesion_id = sc.id_sesion AND sp.rol_participacion = 'VENDEDORA'
                 WHERE sc.id_sesion = :sid LIMIT 1"
            );
            $stmt->execute(['sid' => $sesionId]);
            $s = $stmt->fetch();
            if (!$s) return;

            // Buscar el slot de la vendedora
            $stmtSlot = $this->db->prepare(
                "SELECT hs.id_slot FROM horario_slot hs
                 INNER JOIN rol_horario rh ON hs.rol_horario_id = rh.id_rol_horario
                 WHERE hs.postulante_id = :pid
                   AND hs.fecha_dia     = :fecha
                   AND hs.turno_id      = :tid
                   AND hs.local_id      = :lid
                   AND rh.codigo        = 'VENDEDORA'
                 LIMIT 1"
            );
            $stmtSlot->execute([
                'pid'   => $s['vendedora_id'],
                'fecha' => $s['fecha_operacion'],
                'tid'   => $s['turno_id'],
                'lid'   => $s['local_id'],
            ]);
            $slotId = $stmtSlot->fetchColumn();
            if (!$slotId) return;

            $this->db->prepare(
                "INSERT INTO horario_rendimiento
                    (horario_slot_id, postulante_id, sesion_caja_id, fecha, local_id, turno_id, rol_codigo, ventas_monto)
                 VALUES (:slot, :pid, :sid, :fecha, :lid, :tid, 'VENDEDORA', :monto)
                 ON DUPLICATE KEY UPDATE
                    postulante_id  = VALUES(postulante_id),
                    ventas_monto   = VALUES(ventas_monto),
                    sesion_caja_id = VALUES(sesion_caja_id)"
            )->execute([
                'slot'  => $slotId,
                'pid'   => $s['vendedora_id'],
                'sid'   => $sesionId,
                'fecha' => $s['fecha_operacion'],
                'lid'   => $s['local_id'],
                'tid'   => $s['turno_id'],
                'monto' => $monto,
            ]);
        } catch (\Throwable) { /* no bloquear el flujo de ventas */ }
    }

    public function verificarPasswordAdmin(int $postulanteId, string $password): bool
    {
        $stmt = $this->db->prepare(
            "SELECT password FROM usuario WHERE postulante_id = :pid LIMIT 1"
        );
        $stmt->execute(['pid' => $postulanteId]);
        $hash = $stmt->fetchColumn();
        return $hash && password_verify($password, $hash);
    }

    // ── Registro de accesos a cuadres cerrados ("empadronamiento") ──

    public function registrarVisita(int $sesionId, int $postulanteId, string $origen): void
    {
        $this->db->prepare(
            "INSERT INTO visita_cuadre (sesion_id, postulante_id, origen) VALUES (:sid, :pid, :org)"
        )->execute(['sid' => $sesionId, 'pid' => $postulanteId, 'org' => $origen]);
    }

    /** Una fila por persona: cuántas veces entró a este cuadre y cuándo fue la última vez. */
    public function getVisitas(int $sesionId): array
    {
        $stmt = $this->db->prepare(
            "SELECT TRIM(CONCAT(p.nombres, ' ', COALESCE(p.apellidos, ''))) AS visitante,
                    COUNT(*)     AS veces,
                    MAX(vc.fecha) AS ultima_visita
             FROM visita_cuadre vc
             INNER JOIN postulante p ON p.id_postulante = vc.postulante_id
             WHERE vc.sesion_id = :sid
             GROUP BY vc.postulante_id, visitante
             ORDER BY ultima_visita DESC"
        );
        $stmt->execute(['sid' => $sesionId]);
        return $stmt->fetchAll();
    }

    public function getNombreCompleto(int $postulanteId): string
    {
        $stmt = $this->db->prepare(
            "SELECT TRIM(CONCAT(nombres, ' ', COALESCE(apellidos, ''))) AS nombre_completo
             FROM postulante WHERE id_postulante = :pid LIMIT 1"
        );
        $stmt->execute(['pid' => $postulanteId]);
        return (string)($stmt->fetchColumn() ?: '');
    }

    // ── Rectificaciones ────────────────────────────────────
    public function getTiposRectificacion(): array
    {
        try {
            return $this->db->query(
                "SELECT id_tipo_rect, etiqueta, signo FROM tipo_rectificacion WHERE activo = 1 ORDER BY orden"
            )->fetchAll();
        } catch (\PDOException) {
            return [
                ['id_tipo_rect' => 1, 'etiqueta' => 'Efectivo encontrado',    'signo' =>  1],
                ['id_tipo_rect' => 2, 'etiqueta' => 'Devolución de efectivo', 'signo' => -1],
            ];
        }
    }

    // ── Auditoría de cambios post-cierre ──────────────────

    private function audit(int $sesionId, int $postulanteId, string $accion, string $campo, string $anterior, string $nuevo): void
    {
        $this->db->prepare(
            "INSERT INTO auditoria_cuadre
                (sesion_id, postulante_id, accion, campo_modificado, valor_anterior, valor_nuevo)
             VALUES (:sid, :pid, :acc, :campo, :ant, :nue)"
        )->execute([
            'sid'   => $sesionId,
            'pid'   => $postulanteId,
            'acc'   => $accion,
            'campo' => $campo,
            'ant'   => $anterior,
            'nue'   => $nuevo,
        ]);
    }

    public function getAuditoria(int $sesionId): array
    {
        $stmt = $this->db->prepare(
            "SELECT ac.*, p.nombres AS registrado_por
             FROM auditoria_cuadre ac
             LEFT JOIN postulante p ON ac.postulante_id = p.id_postulante
             WHERE ac.sesion_id = :sid
             ORDER BY ac.fecha ASC"
        );
        $stmt->execute(['sid' => $sesionId]);
        return $stmt->fetchAll();
    }

    // ── Actualizar conteo de efectivo ─────────────────────

    public function updateConteo(int $sesionId, float $exterior, float $monedas, float $billetesCaja, float $billetesFuerte, float $agenteBcp, int $postulanteId): void
    {
        $old = $this->db->prepare("SELECT * FROM detalle_cuadre WHERE sesion_id = :sid");
        $old->execute(['sid' => $sesionId]);
        $prev = $old->fetch();
        if (!$prev) return;

        $mapa = [
            'monto_caja_exterior'        => $exterior,
            'monto_monedas'              => $monedas,
            'monto_billetes_caja'        => $billetesCaja,
            'monto_billetes_caja_fuerte' => $billetesFuerte,
            'monto_agente_bcp'           => $agenteBcp,
        ];
        foreach ($mapa as $col => $nuevo) {
            $anterior = round((float)$prev[$col], 2);
            if (abs($anterior - round($nuevo, 2)) >= 0.01) {
                $this->audit($sesionId, $postulanteId, 'CONTEO_MODIFICADO', $col,
                    'S/ ' . number_format($anterior, 2),
                    'S/ ' . number_format($nuevo, 2));
            }
        }

        $nuevoEfectivo = round($exterior + $monedas + $billetesCaja + $billetesFuerte + $agenteBcp, 2);

        // La base que se propaga al día siguiente debe conservar cualquier retiro/ingreso KGyR
        // ya aplicado DIRECTAMENTE a esta sesión (ver getAjusteDirectoAplicado) -- si no, corregir
        // el conteo después de ese ajuste lo borra sin querer.
        $ajusteDirecto = $this->getAjusteDirectoAplicado($sesionId);
        $proxEfectivo  = round($exterior + $monedas + $billetesCaja + $billetesFuerte + $ajusteDirecto, 2);
        $proximo       = round($nuevoEfectivo + $ajusteDirecto, 2);

        // Fetch expected to compute diferencia and resultado here (avoids repeating :efe in SQL)
        // (el ajuste directo no participa acá: no afecta lo contado ni lo esperado de ESTA sesión,
        // solo la base que hereda la siguiente -- igual que recalcularDiferenciaCompleta()).
        $esperado  = round((float)($prev['total_esperado_sistema'] ?? 0), 2);
        $diferencia = round($nuevoEfectivo - $esperado, 2);
        $resultado  = abs($diferencia) < 0.01 ? 'CONSISTENTE' : ($diferencia > 0 ? 'SOBRANTE' : 'FALTANTE');

        $this->db->prepare(
            "UPDATE detalle_cuadre SET
                monto_caja_exterior        = :ext,
                monto_monedas              = :mon,
                monto_billetes_caja        = :bil,
                monto_billetes_caja_fuerte = :fue,
                monto_agente_bcp           = :age,
                total_efectivo_contado     = :efe,
                total_contado_general      = :efe2,
                saldo_proxima_efectivo     = :prox_ef,
                saldo_proxima_agente_bcp   = :prox_age,
                saldo_proximo_dia          = :proximo,
                diferencia                 = :dif,
                resultado_cuadre           = :res
             WHERE sesion_id = :sid"
        )->execute([
            'ext'      => $exterior,
            'mon'      => $monedas,
            'bil'      => $billetesCaja,
            'fue'      => $billetesFuerte,
            'age'      => $agenteBcp,
            'efe'      => $nuevoEfectivo,
            'efe2'     => $nuevoEfectivo,
            'prox_ef'  => $proxEfectivo,
            'prox_age' => $agenteBcp,
            'proximo'  => $proximo,
            'dif'      => $diferencia,
            'res'      => $resultado,
            'sid'      => $sesionId,
        ]);

        // Mantener sesion_caja en sincronía con el conteo corregido
        $this->db->prepare(
            "UPDATE sesion_caja SET
                saldo_final_contado = :con,
                diferencia_final    = :dif
             WHERE id_sesion = :sid"
        )->execute([
            'con' => $nuevoEfectivo,
            'dif' => $diferencia,
            'sid' => $sesionId,
        ]);

        $this->propagarBase($sesionId);
    }

    public function updateNumOperacionesBcp(int $sesionId, int $opIngresos, int $opSalida, int $opOtros, int $postulanteId, int $opSeguros = 0, int $opTarjetas = 0): void
    {
        $old = $this->db->prepare(
            "SELECT num_operaciones_bcp, oper_ingresos_bcp, oper_salida_bcp, oper_otros_bcp,
                    oper_seguros_bcp, oper_tarjetas_bcp
             FROM detalle_cuadre WHERE sesion_id = :sid"
        );
        $old->execute(['sid' => $sesionId]);
        $prev = $old->fetch();
        if (!$prev) return;

        $numOps = $opIngresos + $opSalida + ($opSeguros * $this->getEquivSeguroBcp());

        $this->audit($sesionId, $postulanteId, 'CONTEO_MODIFICADO', 'operaciones_bcp',
            sprintf('ingresos %d, salida %d, otros %d, seguros %d, tarjetas %d (total %d)',
                (int)$prev['oper_ingresos_bcp'], (int)$prev['oper_salida_bcp'], (int)$prev['oper_otros_bcp'],
                (int)($prev['oper_seguros_bcp'] ?? 0), (int)($prev['oper_tarjetas_bcp'] ?? 0),
                (int)$prev['num_operaciones_bcp']),
            sprintf('ingresos %d, salida %d, otros %d, seguros %d, tarjetas %d (total %d)',
                $opIngresos, $opSalida, $opOtros, $opSeguros, $opTarjetas, $numOps));

        $this->db->prepare(
            "UPDATE detalle_cuadre SET
                num_operaciones_bcp = :ops,
                oper_ingresos_bcp   = :ing,
                oper_salida_bcp     = :sal,
                oper_otros_bcp      = :otr,
                oper_seguros_bcp    = :seg,
                oper_tarjetas_bcp   = :tar
             WHERE sesion_id = :sid"
        )->execute([
            'ops' => $numOps, 'ing' => $opIngresos, 'sal' => $opSalida, 'otr' => $opOtros,
            'seg' => $opSeguros, 'tar' => $opTarjetas,
            'sid' => $sesionId,
        ]);

        // Resincronizar horario_rendimiento, que se llenó al cerrar el cuadre
        // y quedaría desactualizado si el conteo se corrige después.
        $this->registrarRendimientoCajera($sesionId);
    }

    // ── Rectificaciones ────────────────────────────────────

    public function addRectificacion(int $sesionId, int $registraId, int $tipoRectId, float $monto, string $descripcion): void
    {
        $signoStmt = $this->db->prepare("SELECT signo FROM tipo_rectificacion WHERE id_tipo_rect = :id");
        $signoStmt->execute(['id' => $tipoRectId]);
        $signo = (int)($signoStmt->fetchColumn() ?? 1);
        $montoFirmado = abs($monto) * $signo;

        $tipoEnum = match($tipoRectId) {
            1 => 'DINERO_ENCONTRADO',
            2 => 'DEVOLUCION_DINERO',
            default => null,
        };

        // Leer saldo antes
        $antStmt = $this->db->prepare("SELECT saldo_proximo_dia FROM detalle_cuadre WHERE sesion_id = :sid");
        $antStmt->execute(['sid' => $sesionId]);
        $saldoAntes = (float)$antStmt->fetchColumn();

        $this->db->prepare(
            "INSERT INTO rectificacion_cuadre
                (sesion_id, postulante_registra_id, tipo_rectificacion, tipo_rect_id, monto, descripcion_contexto, estado)
             VALUES (:sid, :reg, :tipo, :trid, :mon, :desc, 'APROBADA')"
        )->execute(['sid' => $sesionId, 'reg' => $registraId, 'tipo' => $tipoEnum, 'trid' => $tipoRectId, 'mon' => $montoFirmado, 'desc' => $descripcion]);

        $this->db->prepare(
            "UPDATE detalle_cuadre
             SET saldo_proximo_dia      = saldo_proximo_dia + :mon,
                 saldo_proxima_efectivo = saldo_proxima_efectivo + :mon2
             WHERE sesion_id = :sid"
        )->execute(['mon' => $montoFirmado, 'mon2' => $montoFirmado, 'sid' => $sesionId]);

        $this->audit(
            $sesionId, $registraId,
            'RECTIFICACION_AGREGADA',
            'saldo_proximo_dia',
            'S/ ' . number_format($saldoAntes, 2),
            'S/ ' . number_format($saldoAntes + $montoFirmado, 2) . ' — ' . $descripcion
        );

        $this->recalcularDiferenciaCompleta($sesionId);
        $this->propagarBase($sesionId);
    }

    public function deleteRectificacion(int $rectId, int $adminId, string $password): bool|string
    {
        if (!$this->verificarPasswordAdmin($adminId, $password)) {
            return 'Contraseña incorrecta';
        }

        $stmt = $this->db->prepare("SELECT * FROM rectificacion_cuadre WHERE id_rectificacion = :id");
        $stmt->execute(['id' => $rectId]);
        $rect = $stmt->fetch();
        if (!$rect) return 'Rectificación no encontrada';

        $sesionId     = (int)$rect['sesion_id'];
        $montoInverso = -(float)$rect['monto'];

        // Leer saldo antes
        $antStmt = $this->db->prepare("SELECT saldo_proximo_dia FROM detalle_cuadre WHERE sesion_id = :sid");
        $antStmt->execute(['sid' => $sesionId]);
        $saldoAntes = (float)$antStmt->fetchColumn();

        $this->db->prepare(
            "UPDATE detalle_cuadre
             SET saldo_proximo_dia      = saldo_proximo_dia + :mon,
                 saldo_proxima_efectivo = saldo_proxima_efectivo + :mon2
             WHERE sesion_id = :sid"
        )->execute(['mon' => $montoInverso, 'mon2' => $montoInverso, 'sid' => $sesionId]);

        $this->db->prepare("DELETE FROM rectificacion_cuadre WHERE id_rectificacion = :id")
            ->execute(['id' => $rectId]);

        $this->audit(
            $sesionId, $adminId,
            'RECTIFICACION_ELIMINADA',
            'saldo_proximo_dia',
            'S/ ' . number_format($saldoAntes, 2),
            'S/ ' . number_format($saldoAntes + $montoInverso, 2) . ' — eliminada: ' . $rect['descripcion_contexto']
        );

        $this->recalcularDiferenciaCompleta($sesionId);
        $this->propagarBase($sesionId);

        return true;
    }

    /**
     * Propaga saldo_proximo_dia en cascada por todos los turnos siguientes de la misma caja.
     * Para sesiones cerradas: recalcula total_esperado, diferencia y resultado_cuadre.
     * La cadena se detiene en la primera sesión ABIERTA o PENDIENTE_VENTA (aún sin cuadre),
     * ya que su saldo_proximo_dia todavía no existe y la siguiente sesión no puede existir aún.
     */
    public function propagarBase(int $sesionId): float
    {
        $cajaStmt = $this->db->prepare("SELECT caja_id FROM sesion_caja WHERE id_sesion = :sid");
        $cajaStmt->execute(['sid' => $sesionId]);
        $cajaId = $cajaStmt->fetchColumn();

        // Si la sesión origen no existe o no tiene cuadre, no hay nada que propagar
        $saldoStmt = $this->db->prepare(
            "SELECT saldo_proximo_dia FROM detalle_cuadre WHERE sesion_id = :sid"
        );
        $saldoStmt->execute(['sid' => $sesionId]);
        $raw = $saldoStmt->fetchColumn();
        if ($raw === false) return 0.0;
        $saldo = (float)$raw;

        // Siguiente sesión de la misma caja que no sea APROBADA (inmutable)
        $nextStmt = $this->db->prepare(
            "SELECT id_sesion, estado FROM sesion_caja
             WHERE caja_id   = :cid
               AND id_sesion > :sid
               AND estado   != 'APROBADA'
             ORDER BY id_sesion ASC
             LIMIT 1"
        );
        $nextStmt->execute(['cid' => $cajaId, 'sid' => $sesionId]);
        $next = $nextStmt->fetch();

        if (!$next) return $saldo;

        $nextId     = (int)$next['id_sesion'];
        $nextEstado = $next['estado'];

        // Actualizar saldo de apertura de la siguiente sesión
        $this->db->prepare("UPDATE sesion_caja SET saldo_inicial = :sal WHERE id_sesion = :sid")
                 ->execute(['sal' => $saldo, 'sid' => $nextId]);

        // Si ya tiene cuadre guardado, recalcular con la nueva base y continuar la cadena
        if (in_array($nextEstado, ['CERRADA', 'EN_REVISION', 'OBSERVADA', 'RECHAZADA'])) {
            $this->recalcularDiferenciaCompleta($nextId);
            $this->propagarBase($nextId);
        }
        // Si nextEstado es ABIERTA o PENDIENTE_VENTA: solo se actualizó saldo_inicial
        // y la cadena se detiene — esa sesión aún no tiene saldo_proximo_dia real.

        return $saldo;
    }

    // ── Ajustes al saldo esperado ──────────────────────────
    public function getAjustesEsperado(int $sesionId): array
    {
        $stmt = $this->db->prepare(
            "SELECT ae.*,
                    m.descripcion  AS modo_desc,
                    p.nombres      AS staff_desc,
                    l.descripcion  AS local_desc,
                    cg.descripcion AS concepto_desc
             FROM ajuste_esperado ae
             LEFT JOIN modo m                ON ae.modo_id = m.id_modo
             LEFT JOIN postulante p          ON ae.ref_id  = p.id_postulante  AND ae.tipo = 'PERSONAL'
             LEFT JOIN local l               ON ae.ref_id  = l.id_local        AND ae.tipo = 'LOCAL'
             LEFT JOIN concepto_gastos_local cg ON ae.ref2_id = cg.id_concepto AND ae.tipo = 'LOCAL'
             WHERE ae.sesion_id = :sid ORDER BY ae.fecha ASC"
        );
        $stmt->execute(['sid' => $sesionId]);
        return $stmt->fetchAll();
    }

    public function addAjusteEsperado(int $sesionId, string $tipo, string $accion, string $desc, float $monto, int $userId, array $extra = []): void
    {
        $this->db->prepare(
            "INSERT INTO ajuste_esperado
                (sesion_id, tipo, modo_id, ref_id, ref2_id, tipo_documento, tipo_pago, accion, descripcion, monto, postulante_id)
             VALUES (:sid, :tipo, :mid, :rid, :r2id, :tdoc, :tp, :acc, :desc, :mon, :uid)"
        )->execute([
            'sid'  => $sesionId,
            'tipo' => $tipo,
            'mid'  => $extra['modo_id']        ?? null,
            'rid'  => $extra['ref_id']         ?? null,
            'r2id' => $extra['ref2_id']        ?? null,
            'tdoc' => $extra['tipo_documento'] ?? null,
            'tp'   => $extra['tipo_pago']      ?? null,
            'acc'  => $accion,
            'desc' => $desc,
            'mon'  => abs($monto),
            'uid'  => $userId,
        ]);

        $this->audit(
            $sesionId, $userId,
            'AJUSTE_ESPERADO_AGREGADO',
            'total_esperado',
            '—',
            "{$accion} S/ " . number_format(abs($monto), 2) . " ({$tipo}) — {$desc}"
        );

        $this->recalcularDiferenciaCompleta($sesionId);

        // Auto-registrar en deposito_kgyr cuando es un depósito a KGyR
        if ($tipo === 'DEPOSITO') {
            $ajusteId = (int)$this->db->lastInsertId();
            $banco    = $extra['banco'] ?? 'BCP';
            $sesion   = $this->getSesionById($sesionId);
            $fecha    = $sesion ? date('Y-m-d', strtotime($sesion['fecha_operacion'])) : date('Y-m-d');
            $this->db->prepare("
                INSERT INTO deposito_kgyr
                    (banco, monto, referencia, fecha, sesion_id, origen, origen_id, registrado_por_id)
                VALUES (:banco, :monto, :ref, :fecha, :sid, 'AJUSTE_ESPERADO', :oid, :uid)
            ")->execute([
                'banco' => $banco,
                'monto' => abs($monto),
                'ref'   => $desc ?: null,
                'fecha' => $fecha,
                'sid'   => $sesionId,
                'oid'   => $ajusteId,
                'uid'   => $userId,
            ]);
        }
    }

    public function deleteAjusteEsperado(int $ajusteId, int $adminId, string $password): bool|string
    {
        if (!$this->verificarPasswordAdmin($adminId, $password)) return 'Contraseña incorrecta';

        $stmt = $this->db->prepare("SELECT * FROM ajuste_esperado WHERE id_ajuste = :id");
        $stmt->execute(['id' => $ajusteId]);
        $ajuste = $stmt->fetch();
        if (!$ajuste) return 'Ajuste no encontrado';

        $this->db->prepare("DELETE FROM ajuste_esperado WHERE id_ajuste = :id")->execute(['id' => $ajusteId]);

        $this->audit(
            (int)$ajuste['sesion_id'], $adminId,
            'AJUSTE_ESPERADO_ELIMINADO',
            'total_esperado',
            "{$ajuste['accion']} S/ " . number_format((float)$ajuste['monto'], 2) . " ({$ajuste['tipo']}) — {$ajuste['descripcion']}",
            '—'
        );

        $this->recalcularDiferenciaCompleta((int)$ajuste['sesion_id']);

        return true;
    }

    public function getRectificaciones(int $sesionId): array
    {
        $stmt = $this->db->prepare(
            "SELECT rc.*,
                    p.nombres AS registrado_por,
                    COALESCE(tr.etiqueta, rc.tipo_rectificacion) AS etiqueta,
                    COALESCE(tr.signo, IF(rc.monto >= 0, 1, -1)) AS signo
             FROM rectificacion_cuadre rc
             INNER JOIN postulante p ON rc.postulante_registra_id = p.id_postulante
             LEFT JOIN tipo_rectificacion tr ON rc.tipo_rect_id = tr.id_tipo_rect
             WHERE rc.sesion_id = :sid ORDER BY rc.fecha_rectificacion DESC"
        );
        $stmt->execute(['sid' => $sesionId]);
        return $stmt->fetchAll();
    }

    // ── Transferencias de saldo entre locales ──────────────

    public function getSaldosBaseCajas(): array
    {
        return $this->db->query(
            "SELECT c.id_caja, c.descripcion AS caja_desc, l.descripcion AS local_desc,
                    sc.id_sesion, dc.saldo_proximo_dia, sc.fecha_operacion, sc.estado AS sesion_estado
             FROM caja c
             INNER JOIN local l ON l.id_local = c.local_id
             LEFT JOIN sesion_caja sc ON sc.id_sesion = (
                 SELECT sc2.id_sesion
                 FROM sesion_caja sc2
                 INNER JOIN detalle_cuadre dc2 ON dc2.sesion_id = sc2.id_sesion
                 WHERE sc2.caja_id = c.id_caja
                 ORDER BY sc2.id_sesion DESC LIMIT 1
             )
             LEFT JOIN detalle_cuadre dc ON dc.sesion_id = sc.id_sesion
             WHERE c.activo = 1
             ORDER BY l.descripcion ASC, c.descripcion ASC"
        )->fetchAll();
    }

    // Transferencias CONFIRMADAS aún no aplicadas a ningún cuadre de esta caja en el lado
    // correspondiente. Cada fila trae 'lado' ('ORIGEN'|'DESTINO') y 'efecto' (monto con
    // signo: negativo si esta caja es origen, positivo si es destino).
    /**
     * $sesionIdActual: si calcularYGuardarCuadre() se llama dos veces para la
     * misma sesion (reintento), la primera llamada ya marco estas
     * transferencias como aplicadas A ESA MISMA SESION -- sin esto, la
     * segunda llamada las veria como "no pendientes" (ya no NULL) y las
     * perderia del calculo en vez de volver a incluirlas.
     *
     * El "<> 0" es necesario porque algunas filas antiguas (de antes de que
     * esta columna usara NULL como "sin aplicar") tienen literalmente 0
     * guardado en sesion_aplicada_*_id. Sin ese guard, cualquier llamada de
     * solo-lectura (que no pasa $sesionIdActual, default 0) las confundiría
     * con "aplicadas a la sesión 0" y las volvería a mostrar como pendientes.
     */
    public function getTransferenciasPendientesAplicar(int $cajaId, int $sesionIdActual = 0): array
    {
        $stmt = $this->db->prepare(
            "SELECT t.*,
                    CONCAT(co.descripcion, ' (', lo.descripcion, ')') AS caja_origen_desc,
                    CONCAT(cd.descripcion, ' (', ld.descripcion, ')') AS caja_destino_desc,
                    CASE WHEN t.caja_origen_id = :cid1 THEN 'ORIGEN' ELSE 'DESTINO' END AS lado,
                    CASE WHEN t.caja_origen_id = :cid2 THEN -t.monto ELSE t.monto END AS efecto
             FROM transferencia_saldo t
             INNER JOIN caja co ON co.id_caja  = t.caja_origen_id
             INNER JOIN caja cd ON cd.id_caja  = t.caja_destino_id
             INNER JOIN local lo ON lo.id_local = co.local_id
             INNER JOIN local ld ON ld.id_local = cd.local_id
             WHERE t.estado = 'CONFIRMADA'
               AND (
                    (t.caja_origen_id = :cid3 AND (t.sesion_aplicada_origen_id IS NULL OR (:sido <> 0 AND t.sesion_aplicada_origen_id = :sido2)))
                 OR (t.caja_destino_id = :cid4 AND (t.sesion_aplicada_destino_id IS NULL OR (:sidd <> 0 AND t.sesion_aplicada_destino_id = :sidd2)))
               )
             ORDER BY t.confirmed_at ASC"
        );
        $stmt->execute([
            'cid1' => $cajaId, 'cid2' => $cajaId, 'cid3' => $cajaId, 'cid4' => $cajaId,
            'sido' => $sesionIdActual, 'sido2' => $sesionIdActual,
            'sidd' => $sesionIdActual, 'sidd2' => $sesionIdActual,
        ]);
        return $stmt->fetchAll();
    }

    public function crearTransferencia(int $cajaOrigen, int $cajaDestino, float $monto, ?string $notas, int $solicitanteId): int
    {
        $this->db->prepare(
            "INSERT INTO transferencia_saldo (caja_origen_id, caja_destino_id, monto, notas, solicitante_id)
             VALUES (:ori, :des, :monto, :notas, :sol)"
        )->execute(['ori' => $cajaOrigen, 'des' => $cajaDestino, 'monto' => $monto, 'notas' => $notas, 'sol' => $solicitanteId]);
        return (int)$this->db->lastInsertId();
    }

    public function confirmarTransferencia(int $id, int $confirmadorId, string $password, string $comprobante): bool|string
    {
        $stmt = $this->db->prepare("SELECT password FROM usuario WHERE postulante_id = :pid LIMIT 1");
        $stmt->execute(['pid' => $confirmadorId]);
        $hash = $stmt->fetchColumn();
        if (!$hash || !password_verify($password, $hash)) return 'Contraseña incorrecta';

        $t = $this->db->prepare("SELECT * FROM transferencia_saldo WHERE id = :id AND estado = 'PENDIENTE'");
        $t->execute(['id' => $id]);
        $transfer = $t->fetch();
        if (!$transfer) return 'Transferencia no encontrada o ya procesada';

        // El efecto sobre el cuadre (lo que se dice) se aplica en calcularYGuardarCuadre()
        // vía getTransferenciasPendientesAplicar(), al primer cierre de cada caja involucrada
        // después de confirmarse. No se modifica detalle_cuadre aquí.
        $this->db->prepare(
            "UPDATE transferencia_saldo SET estado = 'CONFIRMADA', confirmador_id = :cid,
             numero_comprobante = :comp, confirmed_at = NOW() WHERE id = :id"
        )->execute(['cid' => $confirmadorId, 'comp' => $comprobante, 'id' => $id]);

        return true;
    }

    public function anularTransferencia(int $id, int $anuladorId, string $password): bool|string
    {
        $stmt = $this->db->prepare("SELECT password FROM usuario WHERE postulante_id = :pid LIMIT 1");
        $stmt->execute(['pid' => $anuladorId]);
        $hash = $stmt->fetchColumn();
        if (!$hash || !password_verify($password, $hash)) return 'Contraseña incorrecta';

        $t = $this->db->prepare("SELECT * FROM transferencia_saldo WHERE id = :id AND estado IN ('PENDIENTE','CONFIRMADA')");
        $t->execute(['id' => $id]);
        $transfer = $t->fetch();
        if (!$transfer) return 'Transferencia no encontrada o ya anulada';

        if ($transfer['sesion_aplicada_origen_id'] !== null || $transfer['sesion_aplicada_destino_id'] !== null) {
            return 'Esta transferencia ya se aplicó en un cuadre y no puede anularse. Registra una transferencia en sentido inverso si fue un error.';
        }

        // Al pasar a ANULADA, getTransferenciasPendientesAplicar() deja de contarla
        // automáticamente en cualquier cuadre futuro. No se modifica detalle_cuadre aquí.
        $this->db->prepare(
            "UPDATE transferencia_saldo SET estado = 'ANULADA', anulador_id = :aid, anulada_at = NOW()
             WHERE id = :id"
        )->execute(['aid' => $anuladorId, 'id' => $id]);

        return true;
    }

    public function getTransferencias(): array
    {
        return $this->db->query(
            "SELECT t.*,
                    CONCAT(co.descripcion, ' · ', lo.descripcion) AS caja_origen_desc,
                    CONCAT(cd.descripcion, ' · ', ld.descripcion) AS caja_destino_desc,
                    ps.nombres AS solicitante_nombre,
                    pc.nombres AS confirmador_nombre,
                    pa.nombres AS anulador_nombre,
                    sco.id_sesion     AS origen_sesion_existe,
                    sco.fecha_operacion AS origen_sesion_fecha,
                    scd.id_sesion     AS destino_sesion_existe,
                    scd.fecha_operacion AS destino_sesion_fecha
             FROM transferencia_saldo t
             INNER JOIN caja co ON co.id_caja  = t.caja_origen_id
             INNER JOIN caja cd ON cd.id_caja  = t.caja_destino_id
             INNER JOIN local lo ON lo.id_local = co.local_id
             INNER JOIN local ld ON ld.id_local = cd.local_id
             INNER JOIN postulante ps ON ps.id_postulante = t.solicitante_id
             LEFT JOIN postulante pc  ON pc.id_postulante = t.confirmador_id
             LEFT JOIN postulante pa  ON pa.id_postulante = t.anulador_id
             LEFT JOIN sesion_caja sco ON sco.id_sesion = t.sesion_aplicada_origen_id
             LEFT JOIN sesion_caja scd ON scd.id_sesion = t.sesion_aplicada_destino_id
             ORDER BY t.created_at DESC LIMIT 100"
        )->fetchAll();
    }

    // Transferencias CONFIRMADAS cuyo efecto ya quedó incorporado en el cuadre de esta sesión
    // (lado origen o destino), independientemente de la fecha en que se confirmaron.
    public function getTransferenciasAplicadas(int $sesionId): array
    {
        $stmt = $this->db->prepare(
            "SELECT t.*,
                    CONCAT(co.descripcion, ' (', lo.descripcion, ')') AS caja_origen_desc,
                    CONCAT(cd.descripcion, ' (', ld.descripcion, ')') AS caja_destino_desc,
                    ps.nombres AS solicitante_nombre,
                    pc.nombres AS confirmador_nombre
             FROM transferencia_saldo t
             INNER JOIN caja co ON co.id_caja  = t.caja_origen_id
             INNER JOIN caja cd ON cd.id_caja  = t.caja_destino_id
             INNER JOIN local lo ON lo.id_local = co.local_id
             INNER JOIN local ld ON ld.id_local = cd.local_id
             INNER JOIN postulante ps ON ps.id_postulante = t.solicitante_id
             LEFT JOIN postulante pc  ON pc.id_postulante = t.confirmador_id
             WHERE t.sesion_aplicada_origen_id = :sid OR t.sesion_aplicada_destino_id = :sid2
             ORDER BY t.confirmed_at ASC"
        );
        $stmt->execute(['sid' => $sesionId, 'sid2' => $sesionId]);
        return $stmt->fetchAll();
    }

    /**
     * Detecta transferencias CONFIRMADAS cuyo sesion_aplicada_origen_id/destino_id
     * apunta a una sesión que ya no existe (el cuadre fue eliminado después de que
     * la transferencia quedó aplicada a él).
     *
     * Se distinguen dos casos:
     *  - 'riesgo': SOLO un lado quedó huérfano (el otro sigue existiendo). Aquí el
     *    efecto SÍ quedó desbalanceado en los libros actuales (dinero que salió de
     *    un lado sin haber llegado a ningún lado, o que llegó a un lado sin haber
     *    salido de ninguno) — requiere reparación.
     *  - 'sin_efecto': AMBOS lados quedaron huérfanos. Como ninguna sesión viva
     *    refleja la transferencia, no hay ningún número actual desbalanceado por
     *    su causa; es solo informativo y no se repara automáticamente.
     *
     * Si $fix=true, solo repara los casos de 'riesgo': libera el lado huérfano
     * (lo pone en NULL) para que vuelva a contarse como pendiente y se aplique
     * automáticamente en el siguiente cierre real de esa caja. Los casos
     * 'sin_efecto' nunca se tocan aquí porque podrían ya estar compensados
     * manualmente (ajustes hechos a mano) y repararlos duplicaría el monto.
     */
    public function auditarTransferenciasHuerfanas(bool $fix = false): array
    {
        $rows = $this->db->query(
            "SELECT t.id, t.caja_origen_id, t.caja_destino_id, t.monto,
                    t.sesion_aplicada_origen_id, t.sesion_aplicada_destino_id,
                    CONCAT(co.descripcion, ' · ', lo.descripcion) AS caja_origen_desc,
                    CONCAT(cd.descripcion, ' · ', ld.descripcion) AS caja_destino_desc,
                    (t.sesion_aplicada_origen_id  IS NOT NULL AND sco.id_sesion IS NULL) AS origen_huerfana,
                    (t.sesion_aplicada_destino_id IS NOT NULL AND scd.id_sesion IS NULL) AS destino_huerfana
             FROM transferencia_saldo t
             INNER JOIN caja co ON co.id_caja = t.caja_origen_id
             INNER JOIN caja cd ON cd.id_caja = t.caja_destino_id
             INNER JOIN local lo ON lo.id_local = co.local_id
             INNER JOIN local ld ON ld.id_local = cd.local_id
             LEFT JOIN sesion_caja sco ON sco.id_sesion = t.sesion_aplicada_origen_id
             LEFT JOIN sesion_caja scd ON scd.id_sesion = t.sesion_aplicada_destino_id
             WHERE t.estado = 'CONFIRMADA'
               AND (t.sesion_aplicada_origen_id IS NOT NULL OR t.sesion_aplicada_destino_id IS NOT NULL)
            HAVING origen_huerfana = 1 OR destino_huerfana = 1"
        )->fetchAll();

        $riesgo    = [];
        $sinEfecto = [];
        foreach ($rows as $r) {
            $ambos = $r['origen_huerfana'] && $r['destino_huerfana'];
            if ($ambos) {
                $sinEfecto[] = $r;
            } else {
                $riesgo[] = $r;
            }
        }

        if ($fix) {
            foreach ($riesgo as $r) {
                if ($r['origen_huerfana']) {
                    $this->db->prepare(
                        "UPDATE transferencia_saldo SET sesion_aplicada_origen_id = NULL WHERE id = :id"
                    )->execute(['id' => $r['id']]);
                }
                if ($r['destino_huerfana']) {
                    $this->db->prepare(
                        "UPDATE transferencia_saldo SET sesion_aplicada_destino_id = NULL WHERE id = :id"
                    )->execute(['id' => $r['id']]);
                }
            }
        }

        return ['riesgo' => $riesgo, 'sin_efecto' => $sinEfecto];
    }

    // ── Retiros de caja para depósito a Grupo KGyR ─────────

    // Retiros ACTIVOS aún no aplicados a ningún cuadre de esta caja.
    // $sesionIdActual: ver nota en getTransferenciasPendientesAplicar() -- misma razon.
    public function getRetirosPendientesAplicar(int $cajaId, int $sesionIdActual = 0): array
    {
        $stmt = $this->db->prepare(
            "SELECT rk.*, p.nombres AS registrado_por_nombre
             FROM retiro_kgyr rk
             INNER JOIN postulante p ON p.id_postulante = rk.registrado_por_id
             WHERE rk.caja_origen_id = :cid AND rk.estado = 'ACTIVO'
               AND (rk.sesion_aplicada_id IS NULL OR (:sid <> 0 AND rk.sesion_aplicada_id = :sid2))
             ORDER BY rk.registrado_en ASC"
        );
        $stmt->execute(['cid' => $cajaId, 'sid' => $sesionIdActual, 'sid2' => $sesionIdActual]);
        return $stmt->fetchAll();
    }

    // Retiros cuyo efecto ya quedó incorporado en el cuadre de esta sesión.
    public function getRetirosAplicados(int $sesionId): array
    {
        $stmt = $this->db->prepare(
            "SELECT rk.*, p.nombres AS registrado_por_nombre
             FROM retiro_kgyr rk
             INNER JOIN postulante p ON p.id_postulante = rk.registrado_por_id
             WHERE rk.sesion_aplicada_id = :sid
             ORDER BY rk.registrado_en ASC"
        );
        $stmt->execute(['sid' => $sesionId]);
        return $stmt->fetchAll();
    }

    public function registrarRetiroKgyr(int $cajaOrigenId, float $monto, string $banco, ?string $referencia, ?string $notas, int $userId): int
    {
        $this->db->prepare(
            "INSERT INTO retiro_kgyr (caja_origen_id, monto, banco, referencia, notas, registrado_por_id)
             VALUES (:cid, :monto, :banco, :ref, :notas, :uid)"
        )->execute([
            'cid'   => $cajaOrigenId,
            'monto' => $monto,
            'banco' => $banco,
            'ref'   => $referencia,
            'notas' => $notas,
            'uid'   => $userId,
        ]);
        return (int)$this->db->lastInsertId();
    }

    public function anularRetiroKgyr(int $id, int $adminId, string $password): bool|string
    {
        if (!$this->verificarPasswordAdmin($adminId, $password)) return 'Contraseña incorrecta';

        $stmt = $this->db->prepare("SELECT * FROM retiro_kgyr WHERE id = :id AND estado = 'ACTIVO'");
        $stmt->execute(['id' => $id]);
        $retiro = $stmt->fetch();
        if (!$retiro) return 'Retiro no encontrado o ya anulado';

        if ($retiro['sesion_aplicada_id'] !== null) {
            return 'Este retiro ya se aplicó en un cuadre y no puede anularse. Registra un ajuste en sentido inverso si fue un error.';
        }

        $this->db->prepare(
            "UPDATE retiro_kgyr SET estado = 'ANULADO', anulador_id = :aid, anulada_at = NOW()
             WHERE id = :id"
        )->execute(['aid' => $adminId, 'id' => $id]);

        return true;
    }

    public function getRetirosKgyr(): array
    {
        return $this->db->query(
            "SELECT rk.*,
                    CONCAT(c.descripcion, ' (', l.descripcion, ')') AS caja_origen_desc,
                    p.nombres AS registrado_por_nombre,
                    pa.nombres AS anulador_nombre,
                    pcd.nombres AS confirmador_directo_nombre
             FROM retiro_kgyr rk
             INNER JOIN caja c ON c.id_caja = rk.caja_origen_id
             INNER JOIN local l ON l.id_local = c.local_id
             INNER JOIN postulante p ON p.id_postulante = rk.registrado_por_id
             LEFT JOIN postulante pa  ON pa.id_postulante  = rk.anulador_id
             LEFT JOIN postulante pcd ON pcd.id_postulante = rk.confirmado_directo_por_id
             ORDER BY rk.registrado_en DESC LIMIT 100"
        )->fetchAll();
    }

    // Confirma de inmediato (sin esperar al próximo cuadre) un retiro POR APLICAR,
    // ajustando directamente el saldo base (saldo_proximo_dia) del último cuadre
    // cerrado de la caja origen. Solo permitido si la caja no tiene una sesión
    // ABIERTA/PENDIENTE_VENTA en este momento, para no pisar un cuadre en curso.
    public function confirmarRetiroKgyrForzado(int $id, int $adminId, string $password): bool|string
    {
        if (!$this->verificarPasswordAdmin($adminId, $password)) return 'Contraseña incorrecta';

        $stmt = $this->db->prepare("SELECT * FROM retiro_kgyr WHERE id = :id AND estado = 'ACTIVO' AND sesion_aplicada_id IS NULL");
        $stmt->execute(['id' => $id]);
        $retiro = $stmt->fetch();
        if (!$retiro) return 'Retiro no encontrado, ya anulado o ya aplicado';

        $cajaId = (int)$retiro['caja_origen_id'];

        $abiertaStmt = $this->db->prepare(
            "SELECT id_sesion FROM sesion_caja
             WHERE caja_id = :cid AND estado IN ('ABIERTA','PENDIENTE_VENTA') LIMIT 1"
        );
        $abiertaStmt->execute(['cid' => $cajaId]);
        if ($abiertaStmt->fetch()) {
            return 'Esta caja tiene una sesión abierta actualmente; el retiro se aplicará automáticamente en su cuadre de cierre.';
        }

        $ultimaStmt = $this->db->prepare(
            "SELECT sc.id_sesion
             FROM sesion_caja sc
             INNER JOIN detalle_cuadre dc ON dc.sesion_id = sc.id_sesion
             WHERE sc.caja_id = :cid AND sc.estado IN ('APROBADA','CERRADA')
             ORDER BY sc.id_sesion DESC LIMIT 1"
        );
        $ultimaStmt->execute(['cid' => $cajaId]);
        $ultimaSesionId = $ultimaStmt->fetchColumn();
        if (!$ultimaSesionId) {
            return 'No hay un cuadre previo de esta caja sobre el cual aplicar el ajuste.';
        }
        $ultimaSesionId = (int)$ultimaSesionId;

        $monto = (float)$retiro['monto'];

        $antStmt = $this->db->prepare("SELECT saldo_proximo_dia FROM detalle_cuadre WHERE sesion_id = :sid");
        $antStmt->execute(['sid' => $ultimaSesionId]);
        $saldoAntes = (float)$antStmt->fetchColumn();

        $this->db->prepare(
            "UPDATE detalle_cuadre
             SET saldo_proximo_dia      = saldo_proximo_dia - :mon,
                 saldo_proxima_efectivo = saldo_proxima_efectivo - :mon2
             WHERE sesion_id = :sid"
        )->execute(['mon' => $monto, 'mon2' => $monto, 'sid' => $ultimaSesionId]);

        $this->propagarBase($ultimaSesionId);

        $this->db->prepare(
            "UPDATE retiro_kgyr SET estado = 'APLICADO_DIRECTO',
                confirmado_directo_por_id = :aid, confirmado_directo_en = NOW(),
                sesion_base_ajustada_id = :sid
             WHERE id = :id"
        )->execute(['aid' => $adminId, 'sid' => $ultimaSesionId, 'id' => $id]);

        $this->audit(
            $ultimaSesionId, $adminId,
            'RETIRO_KGYR_APLICADO_DIRECTO',
            'saldo_proximo_dia',
            'S/ ' . number_format($saldoAntes, 2),
            'S/ ' . number_format($saldoAntes - $monto, 2) . ' — retiro KGyR de S/ ' . number_format($monto, 2) . ' aplicado directamente al saldo base'
        );

        return true;
    }

    // ── Ingresos bancarios a caja ─────────────────────────

    // $sesionIdActual: ver nota en getTransferenciasPendientesAplicar() -- misma razon.
    public function getIngresosPendientesAplicar(int $cajaId, int $sesionIdActual = 0): array
    {
        $stmt = $this->db->prepare(
            "SELECT ig.*, p.nombres AS registrado_por_nombre
             FROM ingreso_kgyr ig
             INNER JOIN postulante p ON p.id_postulante = ig.registrado_por_id
             WHERE ig.caja_destino_id = :cid AND ig.estado = 'ACTIVO'
               AND (ig.sesion_aplicada_id IS NULL OR (:sid <> 0 AND ig.sesion_aplicada_id = :sid2))
             ORDER BY ig.registrado_en ASC"
        );
        $stmt->execute(['cid' => $cajaId, 'sid' => $sesionIdActual, 'sid2' => $sesionIdActual]);
        return $stmt->fetchAll();
    }

    public function getIngresosAplicados(int $sesionId): array
    {
        $stmt = $this->db->prepare(
            "SELECT ig.*, p.nombres AS registrado_por_nombre
             FROM ingreso_kgyr ig
             INNER JOIN postulante p ON p.id_postulante = ig.registrado_por_id
             WHERE ig.sesion_aplicada_id = :sid
             ORDER BY ig.registrado_en ASC"
        );
        $stmt->execute(['sid' => $sesionId]);
        return $stmt->fetchAll();
    }

    public function registrarIngresoKgyr(int $cajaDestinoId, float $monto, string $banco, ?string $referencia, ?string $notas, int $userId): int
    {
        $this->db->prepare(
            "INSERT INTO ingreso_kgyr (caja_destino_id, monto, banco, referencia, notas, registrado_por_id)
             VALUES (:cid, :monto, :banco, :ref, :notas, :uid)"
        )->execute([
            'cid'   => $cajaDestinoId,
            'monto' => $monto,
            'banco' => $banco,
            'ref'   => $referencia,
            'notas' => $notas,
            'uid'   => $userId,
        ]);
        return (int)$this->db->lastInsertId();
    }

    public function anularIngresoKgyr(int $id, int $adminId, string $password): bool|string
    {
        if (!$this->verificarPasswordAdmin($adminId, $password)) return 'Contraseña incorrecta';

        $stmt = $this->db->prepare("SELECT * FROM ingreso_kgyr WHERE id = :id AND estado = 'ACTIVO'");
        $stmt->execute(['id' => $id]);
        $ingreso = $stmt->fetch();
        if (!$ingreso) return 'Ingreso no encontrado o ya anulado';

        if ($ingreso['sesion_aplicada_id'] !== null) {
            return 'Este ingreso ya se aplicó en un cuadre y no puede anularse. Registra un retiro equivalente si fue un error.';
        }

        $this->db->prepare(
            "UPDATE ingreso_kgyr SET estado = 'ANULADO', anulador_id = :aid, anulada_at = NOW()
             WHERE id = :id"
        )->execute(['aid' => $adminId, 'id' => $id]);

        return true;
    }

    public function confirmarIngresoKgyrForzado(int $id, int $adminId, string $password): bool|string
    {
        if (!$this->verificarPasswordAdmin($adminId, $password)) return 'Contraseña incorrecta';

        $stmt = $this->db->prepare("SELECT * FROM ingreso_kgyr WHERE id = :id AND estado = 'ACTIVO' AND sesion_aplicada_id IS NULL");
        $stmt->execute(['id' => $id]);
        $ingreso = $stmt->fetch();
        if (!$ingreso) return 'Ingreso no encontrado, ya anulado o ya aplicado';

        $cajaId = (int)$ingreso['caja_destino_id'];

        $abiertaStmt = $this->db->prepare(
            "SELECT id_sesion FROM sesion_caja
             WHERE caja_id = :cid AND estado IN ('ABIERTA','PENDIENTE_VENTA') LIMIT 1"
        );
        $abiertaStmt->execute(['cid' => $cajaId]);
        if ($abiertaStmt->fetch()) {
            return 'Esta caja tiene una sesión abierta actualmente; el ingreso se aplicará automáticamente en su cuadre de cierre.';
        }

        $ultimaStmt = $this->db->prepare(
            "SELECT sc.id_sesion
             FROM sesion_caja sc
             INNER JOIN detalle_cuadre dc ON dc.sesion_id = sc.id_sesion
             WHERE sc.caja_id = :cid AND sc.estado IN ('APROBADA','CERRADA')
             ORDER BY sc.id_sesion DESC LIMIT 1"
        );
        $ultimaStmt->execute(['cid' => $cajaId]);
        $ultimaSesionId = $ultimaStmt->fetchColumn();
        if (!$ultimaSesionId) {
            return 'No hay un cuadre previo de esta caja sobre el cual aplicar el ajuste.';
        }
        $ultimaSesionId = (int)$ultimaSesionId;

        $monto = (float)$ingreso['monto'];

        $antStmt = $this->db->prepare("SELECT saldo_proximo_dia FROM detalle_cuadre WHERE sesion_id = :sid");
        $antStmt->execute(['sid' => $ultimaSesionId]);
        $saldoAntes = (float)$antStmt->fetchColumn();

        $this->db->prepare(
            "UPDATE detalle_cuadre
             SET saldo_proximo_dia      = saldo_proximo_dia + :mon,
                 saldo_proxima_efectivo = saldo_proxima_efectivo + :mon2
             WHERE sesion_id = :sid"
        )->execute(['mon' => $monto, 'mon2' => $monto, 'sid' => $ultimaSesionId]);

        $this->propagarBase($ultimaSesionId);

        $this->db->prepare(
            "UPDATE ingreso_kgyr SET estado = 'APLICADO_DIRECTO',
                confirmado_directo_por_id = :aid, confirmado_directo_en = NOW(),
                sesion_base_ajustada_id = :sid
             WHERE id = :id"
        )->execute(['aid' => $adminId, 'sid' => $ultimaSesionId, 'id' => $id]);

        $this->audit(
            $ultimaSesionId, $adminId,
            'INGRESO_KGYR_APLICADO_DIRECTO',
            'saldo_proximo_dia',
            'S/ ' . number_format($saldoAntes, 2),
            'S/ ' . number_format($saldoAntes + $monto, 2) . ' — ingreso bancario de S/ ' . number_format($monto, 2) . ' aplicado directamente al saldo base'
        );

        return true;
    }

    // ── Correcciones de venta ──────────────────────────────
    public function getCorreccionesVenta(int $sesionId): array
    {
        $stmt = $this->db->prepare(
            "SELECT cv.id_correccion, cv.monto_anterior, cv.monto_nuevo, cv.motivo,
                    cv.fecha_registro, p.nombres AS registrado_por
             FROM correccion_venta cv
             LEFT JOIN postulante p ON cv.usuario_id = p.id_postulante
             WHERE cv.sesion_id = :sid
             ORDER BY cv.fecha_registro ASC"
        );
        $stmt->execute(['sid' => $sesionId]);
        return $stmt->fetchAll();
    }

    public function addCorreccionVenta(int $sesionId, float $montoNuevo, string $motivo, ?int $usuarioId): void
    {
        $baseStmt = $this->db->prepare(
            "SELECT total_ventas_sistema FROM detalle_cuadre WHERE sesion_id = :sid"
        );
        $baseStmt->execute(['sid' => $sesionId]);
        $totalOriginal = (float)($baseStmt->fetchColumn() ?? 0);

        $deltaStmt = $this->db->prepare(
            "SELECT COALESCE(SUM(monto_nuevo - monto_anterior), 0) FROM correccion_venta WHERE sesion_id = :sid"
        );
        $deltaStmt->execute(['sid' => $sesionId]);
        $sumDelta = (float)$deltaStmt->fetchColumn();

        $montoAnterior = round($totalOriginal + $sumDelta, 2);

        $this->db->prepare(
            "INSERT INTO correccion_venta (sesion_id, monto_anterior, monto_nuevo, motivo, usuario_id)
             VALUES (:sid, :ant, :nuevo, :mot, :uid)"
        )->execute([
            'sid'   => $sesionId,
            'ant'   => $montoAnterior,
            'nuevo' => round($montoNuevo, 2),
            'mot'   => $motivo !== '' ? $motivo : null,
            'uid'   => $usuarioId,
        ]);

        $this->audit(
            $sesionId, $usuarioId,
            'CORRECCION_VENTA',
            'total_ventas_sistema',
            'S/ ' . number_format($montoAnterior, 2),
            'S/ ' . number_format(round($montoNuevo, 2), 2) . ($motivo !== '' ? " — {$motivo}" : '')
        );

        $this->recalcularDiferenciaCompleta($sesionId);

        // Resincronizar horario_rendimiento, que se llenó al cerrar el cuadre
        // y quedaría desactualizado si la venta se corrige después (ver reportes de asistencia).
        $this->registrarRendimientoVendedora($sesionId, round($montoNuevo, 2));
    }
}
