<?php
$title = 'Detalle del partido';
helper('url');
$isOrganizer = (int) $match['organizer_player_id'] === (int) $player['id'];
$chatService = new \App\Libraries\PlayerMatchChatService();
$canChat = $chatService->canPlayerAccess((int) $match['id'], (int) ($player['id'] ?? 0));
$leaveAllowed = ! empty($settings['allow_leave']) && ! empty($participant) && ($participant['status'] ?? '') === 'confirmed' && ($participant['role'] ?? '') !== 'organizer';
if ($leaveAllowed && $settings['leave_hours_limit'] !== null && $settings['leave_hours_limit'] !== '') $leaveAllowed = strtotime($match['date'] . ' ' . $match['time_from']) - time() >= ((int) $settings['leave_hours_limit'] * 3600);
$profileUrl = static function (int $playerId) use ($match): string {
    return base_url('app/jugadores/' . $playerId . '?partido=' . (int) $match['id']);
};
$categoryLabel = static function ($value): string {
    $labels = ['principiante' => 'Principiante', 'sin_categoria' => 'Sin categoría / No sé'];
    $value = (string) $value;
    return $labels[$value] ?? ($value !== '' ? $value . '.ª categoría' : 'Cualquier categoría');
};
$leaveWarning = '¿Querés salir del partido? El cupo quedará disponible para otro jugador.';
if (! empty($cancellationPreview)) $leaveWarning = (int) ($cancellationPreview['points'] ?? 0) < 0 ? 'Si salís ahora perderías ' . abs((int) $cancellationPreview['points']) . ' puntos de reputación (' . ($cancellationPreview['label'] ?? 'cancelación') . '). ¿Querés continuar?' : 'Si salís ahora no perderías puntos de reputación (' . ($cancellationPreview['label'] ?? 'cancelación') . '). ¿Querés continuar?';
$leaveNote = ! empty($cancellationPreview) && (int) ($cancellationPreview['points'] ?? 0) < 0 ? 'Si te retirás ahora: -' . abs((int) $cancellationPreview['points']) . ' puntos de reputación.' : 'Si te retirás ahora no perderías puntos de reputación.';
$leaveWarningJson = (string) json_encode($leaveWarning, JSON_UNESCAPED_UNICODE);
?>
<?php if ($leaveAllowed && ! empty($cancellationPreview)): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.querySelector('form[action$="/retirarse"]');
    if (!form) return;
    form.removeAttribute('onsubmit');
    const note = document.createElement('p');
    note.className = 'field-help reputation-warning';
    note.textContent = <?= json_encode($leaveNote, JSON_UNESCAPED_UNICODE) ?>;
    const input = form.querySelector('#leave-reason');
    if (input) form.insertBefore(note, input);
    form.addEventListener('submit', function (event) {
        if (! window.confirm(<?= $leaveWarningJson ?>)) event.preventDefault();
    });
});
</script>
<?php endif; ?>
<section class="match-detail-page">
    <a class="back-link" href="<?= base_url('app/partidos') ?>">← Volver a partidos</a>
    <article class="match-detail-card profile-card">
        <?php if (! empty($autoManagement['settings']['auto_cancel_enabled'])): $autoState = (string) ($match['auto_cancel_state'] ?? 'pending'); $autoDeadline = $autoManagement['cancel_at'] instanceof DateTimeInterface ? $autoManagement['cancel_at']->format('d/m/Y H:i') : ''; ?>
            <section class="match-auto-status<?= $autoState === 'cancelled' ? ' is-danger' : ($autoState === 'complete' || $autoState === 'confirmed_manual' ? ' is-success' : '') ?>" data-auto-cancel-at="<?= $autoManagement['cancel_at'] instanceof DateTimeInterface ? $autoManagement['cancel_at']->getTimestamp() : '' ?>">
                <div><strong><?= $autoState === 'cancelled' ? 'Partido cancelado' : ($autoState === 'confirmed_manual' ? 'Reserva confirmada manualmente' : ($autoState === 'complete' ? 'Partido completo' : 'Seguimiento del partido')) ?></strong><span><?= (int) $autoManagement['confirmed_count'] ?> de <?= (int) $autoManagement['minimum_players'] ?> jugadores necesarios · <?= (int) $autoManagement['missing_players'] ?> faltantes</span></div>
                <?php if ($autoState !== 'complete' && $autoState !== 'confirmed_manual' && $autoState !== 'cancelled'): ?><p>Si el grupo no llega a la cantidad mínima antes del <?= esc($autoDeadline) ?> hs, el partido podrá cancelarse automáticamente.</p><strong class="match-auto-countdown" data-auto-countdown>Calculando plazo…</strong><?php endif; ?>
                <?php if ($isOrganizer && $autoState !== 'complete' && $autoState !== 'confirmed_manual' && $autoState !== 'cancelled' && ! empty($autoManagement['settings']['auto_cancel_allow_organizer_confirmation'])): ?><form method="post" action="<?= base_url('app/partidos/' . (int) $match['id'] . '/confirmar-completitud') ?>" onsubmit="return confirm('Vas a asumir el compromiso de mantener la reserva y cubrir el importe pendiente según la modalidad de pago. ¿Querés confirmar?')"><input type="hidden" name="<?= csrf_token() ?>" value="<?= csrf_hash() ?>"><button class="button button-ghost button-small" type="submit">Confirmar que mantengo la reserva</button></form><?php endif; ?>
                <button class="button button-ghost button-small" type="button" data-share-match>Compartir partido</button>
            </section>
        <?php endif; ?>
        <span class="booking-service"><?= esc($match['service_name']) ?></span>
        <h1><?= esc($match['field_name']) ?></h1>
        <p class="match-date"><strong><?= esc(date('d/m/Y', strtotime($match['date']))) ?></strong> · <?= esc(substr($match['time_from'], 0, 5)) ?> a <?= esc(substr($match['time_until'], 0, 5)) ?></p>
        <p class="match-organizer"><i class="fa-solid fa-user" aria-hidden="true"></i> Organiza <?= esc(trim($match['organizer_first_name'] . ' ' . $match['organizer_last_name'])) ?></p>
        <div class="match-capacity detail-capacity"><strong><?= (int) $match['confirmed_players'] + (int) ($match['reserved_players'] ?? 0) ?>/<?= (int) $match['max_players'] ?></strong><span>lugares ocupados · <?= max(0, (int) $match['max_players'] - (int) $match['confirmed_players'] - (int) ($match['reserved_players'] ?? 0)) ?> lugares libres</span></div>
        <?php if (! empty($match['description'])): ?><p class="match-description"><?= esc($match['description']) ?></p><?php endif; ?>
        <p class="match-join-note"><?= $match['join_mode'] === 'auto' ? 'Podés incorporarte directamente si hay lugar.' : 'Tu solicitud será revisada por el organizador.' ?></p>
        <?php if (! empty($match['padel_category_min']) || ! empty($match['padel_category_max'])): ?><p class="match-join-note"><strong>Categoría de pádel:</strong> <?= esc($categoryLabel($match['padel_category_min'] ?? '')) ?> a <?= esc($categoryLabel($match['padel_category_max'] ?? '')) ?></p><?php endif; ?>
        <?php if (($match['payment_mode'] ?? '') === 'organizer_deposit'): ?><p class="match-join-note">La seña de la reserva la abona el organizador. Los participantes no pagan online.</p><?php elseif (($match['payment_mode'] ?? '') === 'venue'): ?><p class="match-join-note">Cada jugador debe abonar $<?= number_format((float) ($match['participant_share'] ?? 0), 2, ',', '.') ?> en la cancha. El administrador registrará el pago.</p><?php elseif (($match['payment_mode'] ?? '') === 'split'): ?><p class="match-join-note">Tu parte estimada es de $<?= number_format((float) ($participant['amount_due'] ?? $match['participant_share'] ?? 0), 2, ',', '.') ?>. Los pagos se confirman únicamente con Mercado Pago.</p><?php endif; ?>
        <?php if (!empty($participant) && ($participant['payment_status'] ?? '') === 'pending' && ($match['payment_mode'] ?? '') === 'split'): ?><form method="post" action="<?= base_url('app/partidos/' . $match['id'] . '/pago/crear') ?>"><input type="hidden" name="<?= csrf_token() ?>" value="<?= csrf_hash() ?>"><button class="button button-primary button-full" type="submit">Pagar mi parte con Mercado Pago</button></form><?php elseif (!empty($participant) && ($participant['payment_status'] ?? '') === 'paid'): ?><div class="match-success">Tu pago está registrado.</div><?php endif; ?>
        <?php if (($match['payment_mode'] ?? '') !== 'organizer_deposit' && (float) ($match['payment_total'] ?? 0) > 0): ?>
            <?php
            $matchTotal = (float) $match['payment_total'];
            $matchCapacity = max(1, (int) ($match['max_players'] ?? 0));
            $matchStarters = min($matchCapacity, max(1, (int) ($match['max_starters'] ?? $matchCapacity)));
            ?>
            <section class="reservation-payment-scenarios" aria-labelledby="match-payment-scenarios-title">
                <strong id="match-payment-scenarios-title">Importe según cantidad de jugadores</strong>
                <p>El total se reparte entre los participantes. Cuantos más jugadores se sumen, menor es el importe individual.</p>
                <div class="payment-scenario-list">
                    <?php for ($playersCount = $matchStarters; $playersCount <= $matchCapacity; $playersCount++): ?>
                        <div><span><?= $playersCount ?> <?= $playersCount === 1 ? 'jugador' : 'jugadores' ?></span><strong>$ <?= esc(number_format(round($matchTotal / $playersCount, 2), 2, ',', '.')) ?> por jugador</strong></div>
                    <?php endfor; ?>
                </div>
            </section>
        <?php endif; ?>
        <?php if (! $isOrganizer && $match['status'] === 'open'): ?>
            <?php if (! empty($request) && $request['status'] === 'pending'): ?><form method="post" action="<?= base_url('app/partidos/' . $match['id'] . '/solicitud/cancelar') ?>"><input type="hidden" name="<?= csrf_token() ?>" value="<?= csrf_hash() ?>"><button class="button button-ghost button-full" type="submit">Cancelar solicitud</button></form>
            <?php elseif (! empty($request) && $request['status'] === 'accepted'): ?><div class="match-success">Ya estás incorporado a este partido.</div>
            <?php else: ?><form method="post" action="<?= base_url('app/partidos/' . $match['id'] . '/unirse') ?>"><input type="hidden" name="<?= csrf_token() ?>" value="<?= csrf_hash() ?>"><button class="button button-primary button-full" type="submit"><?= $match['join_mode'] === 'auto' ? 'Sumarme al partido' : 'Solicitar unirme' ?> <span>→</span></button></form><?php endif; ?>
        <?php endif; ?>

        <section class="match-people-section">
            <div class="match-section-heading"><div><span class="eyebrow orange">EQUIPO</span><h2>Jugadores confirmados</h2></div><span class="people-count"><?= count($participants) ?>/<?= (int) $match['max_players'] ?></span></div>
            <div class="participant-list">
                <?php foreach ($participants as $participant): ?>
                    <?php $participantName = trim($participant['first_name'] . ' ' . $participant['last_name']); ?>
                    <div class="participant-row"><span class="avatar-mini"><?= esc(strtoupper(substr($participant['first_name'], 0, 1) . substr($participant['last_name'], 0, 1))) ?></span><span class="participant-info"><strong><?= esc($participantName) ?><?= $participant['role'] === 'organizer' ? ' · Organizador' : '' ?></strong><small><span class="presence-dot<?= $chatService->isOnline($participant['last_seen_at'] ?? null) ? ' is-online' : '' ?>" aria-hidden="true"></span><?= $chatService->isOnline($participant['last_seen_at'] ?? null) ? 'En línea' : 'Desconectado' ?></small></span><a class="button button-ghost button-small participant-profile-link" href="<?= $profileUrl((int) $participant['player_id']) ?>">Ver perfil</a></div>
                <?php endforeach; ?>
            </div>
        </section>

        <?php if ($canChat): ?>
            <section class="match-chat-entry" aria-label="Chat del partido">
                <button class="match-chat-global-trigger" type="button" data-open-global-chat data-match-id="<?= (int) $match['id'] ?>">
                    <span class="match-chat-launch-icon"><i class="fa-regular fa-comments" aria-hidden="true"></i></span>
                    <span><strong><?= esc($match['service_name']) ?> · Chat del partido</strong><small>Coordiná con el equipo desde Chats</small></span>
                    <i class="fa-solid fa-chevron-right" aria-hidden="true"></i>
                </button>
            </section>
        <?php endif; ?>

        <?php if ($isOrganizer): ?>
            <section class="match-requests"><div class="match-section-heading"><div><span class="eyebrow orange">PARA REVISAR</span><h2>Solicitudes pendientes</h2></div><span class="people-count"><?= count($pendingRequests) ?></span></div>
                <?php if ($pendingRequests === []): ?><p class="booking-muted">No hay solicitudes pendientes.</p><?php else: ?>
                    <?php foreach ($pendingRequests as $pending): ?><div class="match-request-row"><span class="avatar-mini"><?= esc(strtoupper(substr($pending['first_name'], 0, 1) . substr($pending['last_name'], 0, 1))) ?></span><strong><?= esc(trim($pending['first_name'] . ' ' . $pending['last_name'])) ?></strong><a class="button button-ghost button-small" href="<?= $profileUrl((int) $pending['player_id']) ?>">Ver perfil</a><div class="match-request-actions"><form method="post" action="<?= base_url('app/partidos/solicitudes/' . $pending['id'] . '/accept') ?>"><input type="hidden" name="<?= csrf_token() ?>" value="<?= csrf_hash() ?>"><button class="button button-primary button-small" type="submit">Aceptar</button></form><form method="post" action="<?= base_url('app/partidos/solicitudes/' . $pending['id'] . '/reject') ?>"><input type="hidden" name="<?= csrf_token() ?>" value="<?= csrf_hash() ?>"><button class="button button-ghost button-small" type="submit">Rechazar</button></form></div></div><?php endforeach; ?>
                <?php endif; ?>
            </section>
            <div class="match-organizer-actions"><form method="post" action="<?= base_url('app/partidos/' . $match['id'] . ($match['status'] === 'open' ? '/close' : '/reopen')) ?>"><input type="hidden" name="<?= csrf_token() ?>" value="<?= csrf_hash() ?>"><button class="button button-ghost" type="submit"><?= $match['status'] === 'open' ? 'Cerrar búsqueda' : 'Reabrir búsqueda' ?></button></form></div>
        <?php elseif ($leaveAllowed): ?><form method="post" action="<?= base_url('app/partidos/' . $match['id'] . '/retirarse') ?>" onsubmit="return confirm('¿Querés salir del partido? El cupo quedará disponible para otro jugador.')"><input type="hidden" name="<?= csrf_token() ?>" value="<?= csrf_hash() ?>"><label class="field-help" for="leave-reason">Motivo (opcional)</label><input id="leave-reason" name="reason" maxlength="500" placeholder="Podés contarnos el motivo"><button class="button button-ghost" type="submit">Salir del partido</button></form><?php endif; ?>
    </article>
</section>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const status = document.querySelector('[data-auto-cancel-at]');
    const countdown = status?.querySelector('[data-auto-countdown]');
    const deadline = Number(status?.dataset.autoCancelAt || 0) * 1000;
    const updateCountdown = () => {
        if (!countdown || !deadline) return;
        const remaining = Math.max(0, deadline - Date.now());
        const totalMinutes = Math.floor(remaining / 60000);
        const days = Math.floor(totalMinutes / 1440);
        const hours = Math.floor((totalMinutes % 1440) / 60);
        const minutes = totalMinutes % 60;
        countdown.textContent = remaining > 0 ? `Faltan ${days ? `${days} d ` : ''}${hours} h ${minutes} min para el vencimiento` : 'El plazo ya venció; la administración debe revisar el partido.';
    };
    updateCountdown();
    if (countdown) window.setInterval(updateCountdown, 60000);
    document.querySelector('[data-share-match]')?.addEventListener('click', async function () {
        const shareData = { title: document.title, text: 'Sumate a mi partido en La Barca', url: window.location.href };
        try { if (navigator.share) await navigator.share(shareData); else { await navigator.clipboard.writeText(window.location.href); this.textContent = 'Enlace copiado'; } } catch (error) { /* El usuario puede cancelar el diálogo de compartir. */ }
    });
});
</script>
