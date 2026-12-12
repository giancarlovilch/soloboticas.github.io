<?php
if (!isset($_SESSION['user_rol'])) exit('Acceso denegado');
extract($certificadosDatos ?? []);
$certificados = $certificados ?? [];
$trabajadores = $trabajadores ?? [];
$hoy = date('Y-m-d');

$basePathCert = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
$origen = (!empty($_SERVER['HTTPS']) ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '');
?>
<style>
.ct-section  { margin-bottom: 2rem; }
.ct-title    { font-size:.72rem;font-weight:800;text-transform:uppercase;letter-spacing:.08em;color:#0097A7;margin-bottom:.75rem; }
.ct-card     { background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:1rem 1.25rem;margin-bottom:.75rem; }
.ct-form     { display:flex;gap:.6rem;flex-wrap:wrap;align-items:flex-end; }
.ct-form label { font-size:.65rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#64748b;display:block;margin-bottom:2px; }
.ct-form input, .ct-form select {
    padding:.38rem .65rem;border:1.5px solid #e2e8f0;border-radius:7px;font-size:.82rem;outline:none;width:100%;box-sizing:border-box;
}
.ct-form input:focus, .ct-form select:focus { border-color:#0097A7; }
.ct-table    { width:100%;border-collapse:collapse;font-size:.8rem; }
.ct-table th { background:#f8fafc;padding:.4rem .6rem;font-size:.62rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#64748b;border-bottom:1.5px solid #e2e8f0;text-align:left; }
.ct-table td { padding:.45rem .6rem;border-bottom:1px solid #f1f5f9;vertical-align:middle; }
.ct-table tr:last-child td { border-bottom:none; }
.ct-badge    { font-size:.68rem;font-weight:700;padding:2px 9px;border-radius:20px;white-space:nowrap; }
.ct-badge--ok   { background:#d1fae5;color:#065f46; }
.ct-badge--pend { background:#fef3c7;color:#92400e; }
.ct-msg { font-size:.78rem;padding:.4rem .75rem;border-radius:7px;margin-top:.5rem;display:none; }
.ct-msg--ok  { background:#d1fae5;color:#065f46; }
.ct-msg--err { background:#fee2e2;color:#991b1b; }
.ct-result   { display:none;margin-top:.9rem;padding:1rem;background:#f0f9ff;border:1px solid #bae6fd;border-radius:10px; }
.ct-result__cols { display:flex;gap:1.25rem;align-items:flex-start;flex-wrap:wrap; }
.ct-result img { border:1px solid #e2e8f0;border-radius:8px; }
.ct-link     { font-size:.8rem;color:#0097A7;word-break:break-all; }
</style>

<div class="postulantes-container">
    <div class="section-header">
        <div class="header-info">
            <p class="section-kicker">Colaboradores</p>
            <h2>Certificados de Trabajo</h2>
        </div>
    </div>

    <!-- ── Paso 1: crear el registro y generar el código/QR ──── -->
    <div class="ct-section">
        <p class="ct-title">1. Generar certificado</p>
        <div class="ct-card">
            <p style="font-size:.78rem;color:#475569;margin:0 0 .75rem;">
                Primero se genera el código y el QR de verificación. Imprime/pega el QR en
                el PDF del certificado, y luego sube ese mismo PDF ya timbrado abajo
                (paso 2) — así el código que se escanea siempre corresponde al documento real.
            </p>
            <div class="ct-form">
                <div style="min-width:220px;flex:2;">
                    <label>Colaborador</label>
                    <select id="ctPostulante">
                        <option value="">— Selecciona —</option>
                        <?php foreach ($trabajadores as $t): ?>
                        <option value="<?= $t['id'] ?>"><?= htmlspecialchars($t['nombre_completo']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="min-width:180px;flex:2;">
                    <label>Cargo</label>
                    <input type="text" id="ctCargo" placeholder="Ej. Cajera">
                </div>
                <div style="min-width:140px;flex:1;">
                    <label>Fecha de inicio</label>
                    <input type="date" id="ctFechaInicio">
                </div>
                <div style="min-width:140px;flex:1;">
                    <label>Fecha de fin</label>
                    <input type="date" id="ctFechaFin">
                </div>
                <div style="min-width:140px;flex:1;">
                    <label>Fecha de emisión</label>
                    <input type="date" id="ctFechaEmision" value="<?= $hoy ?>">
                </div>
                <div style="display:flex;align-items:center;gap:.35rem;padding-bottom:.4rem;">
                    <input type="checkbox" id="ctSigueLaborando" checked onchange="ctToggleFechaFin()" style="width:auto;">
                    <label style="margin:0;white-space:nowrap;">Sigue laborando</label>
                </div>
                <div>
                    <button class="asist-btn asist-btn--primary" onclick="ctGenerar()" style="white-space:nowrap;">+ Generar código y QR</button>
                </div>
            </div>
            <div id="ctMsgCrear" class="ct-msg"></div>

            <div id="ctResultado" class="ct-result">
                <div class="ct-result__cols">
                    <img id="ctQrImg" src="" alt="QR" width="220" height="220">
                    <div style="flex:1;min-width:240px;">
                        <p style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#0369a1;margin:0 0 .3rem;">Código generado</p>
                        <p style="font-size:1rem;font-weight:800;color:#1e293b;margin:0 0 .5rem;" id="ctCodigoTxt"></p>
                        <p style="font-size:.72rem;color:#64748b;margin:0 0 .25rem;">URL de verificación (pégala también como texto, por si el QR no escanea):</p>
                        <p class="ct-link" id="ctUrlTxt"></p>

                        <p style="font-size:.78rem;font-weight:700;color:#475569;margin:1rem 0 .4rem;">2. Subir el PDF ya timbrado con el QR</p>
                        <input type="file" id="ctArchivoInput" accept=".pdf,.jpg,.jpeg,.png">
                        <button class="asist-btn asist-btn--primary" onclick="ctSubirArchivo()" style="margin-left:.4rem;">Subir</button>
                        <div id="ctMsgArchivo" class="ct-msg"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ── Listado de certificados emitidos ───────────────────── -->
    <div class="ct-section">
        <p class="ct-title">Certificados emitidos</p>
        <div class="ct-card" style="padding:.5rem 0;">
            <?php if (empty($certificados)): ?>
            <p style="font-size:.8rem;color:#94a3b8;margin:.5rem 1rem;">Todavía no se emitió ningún certificado.</p>
            <?php else: ?>
            <div style="overflow-x:auto;">
            <table class="ct-table">
                <thead>
                    <tr>
                        <th>Colaborador</th><th>Cargo</th><th>Periodo</th><th>Código</th>
                        <th>Emitido</th><th>PDF</th><th>Verificar</th><th></th>
                    </tr>
                </thead>
                <tbody id="ctTbody">
                <?php foreach ($certificados as $c):
                    $url = $origen . $basePathCert . '/certificados/' . $c['codigo'];
                ?>
                <tr id="cert-<?= $c['id'] ?>">
                    <td style="font-weight:600;"><?= htmlspecialchars($c['nombres'] . ' ' . $c['apellidos']) ?></td>
                    <td><?= htmlspecialchars($c['cargo']) ?></td>
                    <td style="white-space:nowrap;font-size:.76rem;color:#64748b;">
                        <?= date('d/m/Y', strtotime($c['fecha_inicio'])) ?> —
                        <?= $c['fecha_fin'] ? date('d/m/Y', strtotime($c['fecha_fin'])) : 'actualidad' ?>
                    </td>
                    <td><code style="font-size:.74rem;"><?= htmlspecialchars($c['codigo']) ?></code></td>
                    <td style="font-size:.76rem;color:#64748b;white-space:nowrap;"><?= date('d/m/Y', strtotime($c['fecha_emision'])) ?></td>
                    <td>
                        <?php if ($c['archivo']): ?>
                        <a href="<?= $basePathCert . '/' . htmlspecialchars($c['archivo']) ?>" target="_blank" class="ct-badge ct-badge--ok" style="text-decoration:none;">Ver PDF</a>
                        <?php else: ?>
                        <span class="ct-badge ct-badge--pend">Sin subir</span>
                        <?php endif; ?>
                    </td>
                    <td><a href="<?= htmlspecialchars($url) ?>" target="_blank" class="ct-link" style="font-size:.74rem;">Abrir ↗</a></td>
                    <td><button onclick="ctEliminar(<?= $c['id'] ?>)" style="background:none;border:none;color:#dc2626;cursor:pointer;font-size:.75rem;">✕</button></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
const CT_BASE = window.location.pathname.split('/admin/')[0];
const ctApiUrl = (p) => `${window.location.origin}${CT_BASE}${p}`;
let ctUltimoId = null;

function ctToggleFechaFin() {
    const chk = document.getElementById('ctSigueLaborando');
    const inp = document.getElementById('ctFechaFin');
    inp.disabled = chk.checked;
    if (chk.checked) inp.value = '';
}
ctToggleFechaFin();

function ctShowMsg(id, msg, ok) {
    const el = document.getElementById(id);
    el.textContent = msg;
    el.className = 'ct-msg ' + (ok ? 'ct-msg--ok' : 'ct-msg--err');
    el.style.display = 'block';
}

async function ctGenerar() {
    const data = {
        postulante_id:  document.getElementById('ctPostulante').value,
        cargo:          document.getElementById('ctCargo').value.trim(),
        fecha_inicio:   document.getElementById('ctFechaInicio').value,
        fecha_fin:      document.getElementById('ctFechaFin').value,
        fecha_emision:  document.getElementById('ctFechaEmision').value,
    };
    const r   = await fetch(ctApiUrl('/admin/api/certificado/crear'), {
        method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify(data)
    });
    const res = await r.json();
    if (!res.success) { ctShowMsg('ctMsgCrear', res.message || 'Error.', false); return; }

    document.getElementById('ctMsgCrear').style.display = 'none';
    ctUltimoId = res.data.id;
    document.getElementById('ctCodigoTxt').textContent = res.data.codigo;
    document.getElementById('ctUrlTxt').textContent     = res.data.url;
    document.getElementById('ctQrImg').src = 'https://api.qrserver.com/v1/create-qr-code/?size=220x220&data=' + encodeURIComponent(res.data.url);
    document.getElementById('ctResultado').style.display = 'block';
}

async function ctSubirArchivo() {
    if (!ctUltimoId) return;
    const input = document.getElementById('ctArchivoInput');
    if (!input.files.length) { ctShowMsg('ctMsgArchivo', 'Selecciona un archivo primero.', false); return; }

    const fd = new FormData();
    fd.append('archivo', input.files[0]);

    const r   = await fetch(ctApiUrl(`/admin/api/certificado/${ctUltimoId}/archivo`), { method:'POST', body: fd });
    const res = await r.json();
    if (res.success) { ctShowMsg('ctMsgArchivo', res.message, true); setTimeout(() => location.reload(), 1200); }
    else ctShowMsg('ctMsgArchivo', res.message || 'Error.', false);
}

async function ctEliminar(id) {
    if (!confirm('¿Eliminar este certificado? Esto también borra el PDF subido.')) return;
    const r   = await fetch(ctApiUrl(`/admin/api/certificado/${id}/eliminar`), { method:'POST' });
    const res = await r.json();
    if (res.success) document.getElementById(`cert-${id}`)?.remove();
    else alert(res.message || 'Error.');
}
</script>
