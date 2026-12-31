<?php
$title = 'Perfil de jugador';
helper('url');
$publicPlayer = $publicPlayer ?? [];
$favoriteSports = $favoriteSports ?? [];
$sportProfiles = $sportProfiles ?? [];
$name = trim(($publicPlayer['first_name'] ?? '') . ' ' . ($publicPlayer['last_name'] ?? ''));
$initials = strtoupper(substr((string) ($publicPlayer['first_name'] ?? ''), 0, 1) . substr((string) ($publicPlayer['last_name'] ?? ''), 0, 1));
$reputation = $reputationSummary ?? ['enabled' => false, 'score' => null, 'level' => [], 'ranking_enabled' => false];
$stats = $publicStats ?? $reputation;
$levelColor = in_array((string) ($reputation['level']['color'] ?? 'secondary'), ['success', 'info', 'warning', 'orange', 'danger', 'secondary'], true) ? (string) $reputation['level']['color'] : 'secondary';
$formatStat = static function ($value, string $suffix = ''): string {
    if ($value === null || $value === '') return 'Sin datos';
    return esc((string) $value . $suffix);
};
$backUrl = ! empty($matchId) ? base_url('app/partidos/detalle/' . (int) $matchId) : base_url('app/perfil');
?>
<section class="public-player-page">
    <a class="back-link" href="<?= $backUrl ?>">← <?= ! empty($matchId) ? 'Volver al partido' : 'Volver a mi perfil' ?></a>
    <article class="profile-card public-player-card">
        <header class="public-player-hero">
            <div class="avatar-large public-player-avatar" aria-hidden="true"><?= esc($initials) ?></div>
            <div class="public-player-identity">
                <span class="eyebrow orange">PERFIL DE JUGADOR<?= ! empty($isOwnPreview) ? ' · VISTA PREVIA' : '' ?></span>
                <h1><?= esc($name) ?></h1>
                <p class="public-player-meta">
                    <?php if ($publicPlayer['age'] !== null): ?><?= (int) $publicPlayer['age'] ?> años<?php endif; ?>
                    <?php if ($publicPlayer['age'] !== null && $publicPlayer['locality'] !== ''): ?> · <?php endif; ?>
                    <?php if ($publicPlayer['locality'] !== ''): ?><?= esc($publicPlayer['locality']) ?><?php endif; ?>
                    <?php if ($publicPlayer['age'] === null && $publicPlayer['locality'] === ''): ?>Jugador de la comunidad La Barca<?php endif; ?>
                </p>
                <p class="public-player-member">Miembro desde <?= esc($publicPlayer['member_since'] ?? 'fecha no disponible') ?></p>
                <?php if (! empty($reputation['enabled'])): ?><span class="reputation-level reputation-level-<?= esc($levelColor) ?>"><i class="fa-solid fa-shield-heart" aria-hidden="true"></i> <?= esc($reputation['level']['name'] ?? 'Nivel de reputación') ?></span><?php endif; ?>
            </div>
        </header>

        <section class="public-player-stats" aria-labelledby="public-player-stats-title">
                <div class="public-player-section-heading"><span class="eyebrow orange">RESPONSABILIDAD</span><h2 id="public-player-stats-title">Reputación y participación</h2></div>
                <div class="public-player-stat-grid">
                    <div><strong><?= ! empty($reputation['enabled']) ? (int) $reputation['score'] . ' pts' : 'Sin datos' ?></strong><span>Reputación</span></div>
                    <div><strong><?= $formatStat($stats['matches_played'] ?? null) ?></strong><span>Partidos jugados</span></div>
                    <div><strong><?= $formatStat($stats['attendance_percentage'] ?? null, '%') ?></strong><span>Asistencia</span></div>
                    <div><strong><?= $formatStat($stats['organized_matches'] ?? null) ?></strong><span>Partidos organizados</span></div>
                    <div><strong><?= $formatStat($stats['completed_matches'] ?? null) ?></strong><span>Partidos completados</span></div>
                </div>
        </section>

        <?php if ($favoriteSports !== [] || $sportProfiles !== []): ?>
            <section class="public-player-sports" aria-labelledby="public-player-sports-title">
                <div class="public-player-section-heading"><span class="eyebrow orange">PERFIL DEPORTIVO</span><h2 id="public-player-sports-title">Cómo juega</h2></div>
                <div class="public-sport-profile-grid">
                    <?php foreach ($sportProfiles as $sport): ?>
                        <article class="public-sport-profile-card">
                            <div class="public-sport-profile-icon" aria-hidden="true"><i class="fa-solid <?= $sport['code'] === 'padel' ? 'fa-table-tennis-paddle-ball' : 'fa-futbol' ?>"></i></div>
                            <div><span class="eyebrow orange"><?= esc(strtoupper($sport['name'])) ?></span><?php if ($sport['details'] === []): ?><p>Sin datos deportivos cargados.</p><?php else: ?><ul><?php foreach ($sport['details'] as $detail): ?><li><?= esc($detail) ?></li><?php endforeach; ?></ul><?php endif; ?></div>
                        </article>
                    <?php endforeach; ?>
                    <?php if ($sportProfiles === []): ?><p class="booking-muted">Todavía no completó información deportiva.</p><?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <p class="public-profile-note"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Los datos de contacto y la fecha de nacimiento de este jugador son privados.</p>
    </article>
</section>
