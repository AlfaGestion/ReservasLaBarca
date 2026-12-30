<?= $this->extend('templates/dashboard_panel') ?>
<?= $this->section('title') ?><title>Reputación del jugador</title><?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="container-fluid py-4 portal-admin">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div><span class="text-uppercase small text-warning fw-bold">Jugadores</span><h1 class="mb-1">Reputación de <?= esc(trim($player['first_name'] . ' ' . $player['last_name'])) ?></h1><p class="text-muted mb-0"><?= esc($player['email']) ?></p></div>
        <a class="btn btn-outline-secondary" href="<?= base_url('admin/portal?section=jugadores') ?>">Volver a jugadores</a>
    </div>
    <?php if (session('msg')): ?><div class="alert alert-<?= esc(session('msg.type')) ?>" role="alert"><?= esc(session('msg.body')) ?></div><?php endif; ?>
    <div class="row g-4">
        <div class="col-lg-4">
            <div class="card"><div class="card-body"><h2 class="h5">Resumen</h2><p class="display-6 mb-1"><?= (int) $reputation['score'] ?> puntos</p><p class="mb-1"><strong><?= esc($reputation['level']['name']) ?></strong></p><p class="text-muted mb-0"><?= (int) $reputation['matches_played'] ?> partidos asistidos · <?= $reputation['attendance_percentage'] === null ? 'sin porcentaje' : esc((string) $reputation['attendance_percentage']) . '% de asistencia' ?></p><?php if ($reputation['restriction']['suspended']): ?><div class="alert alert-warning mt-3 mb-0">Restricción hasta <?= esc(date('d/m/Y H:i', strtotime($reputation['restriction']['suspended_until']))) ?></div><?php endif; ?></div></div>
            <div class="card mt-4"><div class="card-body"><h2 class="h5">Ajuste manual</h2><p class="text-muted small">El motivo es obligatorio y el ajuste queda auditado.</p><form method="post" action="<?= base_url('admin/portal/jugadores/' . (int) $player['id'] . '/reputacion/ajustar') ?>"><?= csrf_field() ?><label class="form-label">Puntos<input class="form-control" type="number" name="points" required></label><label class="form-label">Motivo<textarea class="form-control" name="reason" rows="4" required></textarea></label><button class="btn btn-primary">Registrar ajuste</button></form></div></div>
        </div>
        <div class="col-lg-8"><div class="card"><div class="card-body"><h2 class="h5">Historial auditable</h2><div class="table-responsive"><table class="table"><thead><tr><th>Fecha</th><th>Partido</th><th>Motivo</th><th>Anterior</th><th>Puntos</th><th>Resultado</th><th>Origen</th><th>Administrador</th></tr></thead><tbody><?php foreach ($reputation['movements'] as $movement): ?><tr><td><?= esc(date('d/m/Y H:i', strtotime($movement['created_at']))) ?></td><td><?= ! empty($movement['match_id']) ? '#' . (int) $movement['match_id'] : '—' ?></td><td><?= esc($movement['reason']) ?></td><td><?= (int) $movement['previous_score'] ?></td><td><?= (int) $movement['points'] > 0 ? '+' : '' ?><?= (int) $movement['points'] ?></td><td><?= (int) $movement['resulting_score'] ?></td><td><?= $movement['source'] === 'manual' ? 'Manual' : 'Automático' ?></td><td><?= ! empty($movement['admin_id']) ? '#' . (int) $movement['admin_id'] : 'Sistema' ?></td></tr><?php endforeach; ?><?php if ($reputation['movements'] === []): ?><tr><td colspan="8" class="text-muted">Todavía no hay movimientos registrados.</td></tr><?php endif; ?></tbody></table></div></div></div></div>
    </div>
</div>
<?= $this->endSection() ?>
