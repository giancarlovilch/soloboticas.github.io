<?php
/** @var array|null $cert */ /** @var string $basePath */
$nombreCompleto = $cert ? trim(($cert['nombres'] ?? '') . ' ' . ($cert['apellidos'] ?? '')) : '';
$dniParcial     = $cert ? (substr($cert['num_documento'], 0, -3) . '***') : '';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verificación de certificado | Solo Boticas</title>
    <link rel="icon" type="image/x-icon" href="<?= $basePath ?>/assets/img/logo.ico">
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
            background: #f8fafc; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            padding: 2rem 1rem;
        }
        .vc-card {
            background: #fff; border: 1px solid #e2e8f0; border-radius: 14px;
            max-width: 480px; width: 100%; padding: 2rem 1.75rem; box-shadow: 0 2px 10px rgba(0,0,0,.06);
        }
        .vc-brand { display: flex; align-items: center; gap: .6rem; margin-bottom: 1.5rem; }
        .vc-logo {
            width: 38px; height: 38px; border-radius: 9px; background: #0097A7; color: #fff;
            display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: .9rem;
        }
        .vc-brand p { margin: 0; }
        .vc-brand .vc-co   { font-size: .85rem; font-weight: 700; color: #1e293b; }
        .vc-brand .vc-sub  { font-size: .72rem; color: #94a3b8; }

        .vc-status { display: flex; align-items: center; gap: .5rem; padding: .75rem 1rem; border-radius: 10px; margin-bottom: 1.25rem; }
        .vc-status--ok  { background: #d1fae5; color: #065f46; }
        .vc-status--err { background: #fee2e2; color: #991b1b; }
        .vc-status strong { font-size: .88rem; }
        .vc-icon { font-size: 1.3rem; }

        .vc-row { display: flex; justify-content: space-between; gap: 1rem; padding: .55rem 0; border-bottom: 1px solid #f1f5f9; }
        .vc-row:last-child { border-bottom: none; }
        .vc-row span:first-child { font-size: .78rem; color: #64748b; }
        .vc-row span:last-child  { font-size: .85rem; font-weight: 700; color: #1e293b; text-align: right; }

        .vc-pdf {
            display: block; text-align: center; margin-top: 1.25rem; padding: .65rem 1rem;
            background: #0097A7; color: #fff; border-radius: 8px; text-decoration: none; font-weight: 700; font-size: .85rem;
        }
        .vc-pdf:hover { background: #007b8a; }

        .vc-footer { margin-top: 1.5rem; font-size: .7rem; color: #94a3b8; text-align: center; line-height: 1.5; }
    </style>
</head>
<body>

<div class="vc-card">
    <div class="vc-brand">
        <div class="vc-logo">SB</div>
        <div>
            <p class="vc-co">Grupo KGyR S.A.C.</p>
            <p class="vc-sub">Verificación de certificado de trabajo</p>
        </div>
    </div>

    <?php if ($cert): ?>
    <div class="vc-status vc-status--ok">
        <span class="vc-icon">✓</span>
        <strong>Certificado válido</strong>
    </div>

    <div class="vc-row"><span>Colaborador</span><span><?= htmlspecialchars($nombreCompleto) ?></span></div>
    <div class="vc-row"><span>DNI</span><span><?= htmlspecialchars($dniParcial) ?></span></div>
    <div class="vc-row"><span>Cargo</span><span><?= htmlspecialchars($cert['cargo']) ?></span></div>
    <div class="vc-row">
        <span>Periodo laborado</span>
        <span>
            <?= date('d/m/Y', strtotime($cert['fecha_inicio'])) ?> —
            <?= $cert['fecha_fin'] ? date('d/m/Y', strtotime($cert['fecha_fin'])) : 'actualidad' ?>
        </span>
    </div>
    <div class="vc-row"><span>Fecha de emisión</span><span><?= date('d/m/Y', strtotime($cert['fecha_emision'])) ?></span></div>
    <div class="vc-row"><span>Código</span><span><?= htmlspecialchars($cert['codigo']) ?></span></div>

    <?php if (!empty($cert['archivo'])): ?>
    <a class="vc-pdf" href="<?= $basePath . '/' . htmlspecialchars($cert['archivo']) ?>" target="_blank">Ver documento (PDF)</a>
    <?php endif; ?>

    <?php else: ?>
    <div class="vc-status vc-status--err">
        <span class="vc-icon">✕</span>
        <strong>Código no encontrado</strong>
    </div>
    <p style="font-size:.82rem;color:#64748b;line-height:1.5;margin:0;">
        Este código no corresponde a ningún certificado emitido por Grupo KGyR S.A.C.
        Si recibiste este documento y crees que debería ser válido, comunícate directamente
        con la empresa para confirmarlo.
    </p>
    <?php endif; ?>

    <p class="vc-footer">
        Grupo KGyR S.A.C. — Solo Boticas<br>
        Esta página confirma únicamente la existencia y los datos del certificado emitido.
    </p>
</div>

</body>
</html>
