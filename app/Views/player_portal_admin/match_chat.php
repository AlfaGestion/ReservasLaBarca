<?php echo $this->extend('templates/dashboard_panel') ?>
<?php echo $this->section('title') ?><title>Chat del partido</title><?php echo $this->endSection() ?>
<?php echo $this->section('content') ?>
<div class="container-fluid py-4 portal-admin">
    <a class="btn btn-outline-secondary mb-3" href="<?= base_url('admin/portal?section=partidos') ?>">Volver a partidos abiertos</a>
    <div class="card portal-chat-card">
        <div class="card-body">
            <h1 class="h4">Chat del partido</h1>
            <p class="text-muted"><?= esc(($match['service_name'] ?? 'Partido') . ' · ' . ($match['field_name'] ?? '') . ' · ' . date('d/m/Y', strtotime($match['date'])) . ' · ' . substr($match['time_from'], 0, 5) . ' a ' . substr($match['time_until'], 0, 5)) ?></p>
            <?php if (session('msg')): ?><div class="alert alert-<?= esc(session('msg.type')) ?>"><?= esc(session('msg.body')) ?></div><?php endif; ?>
            <div id="portal-chat-feedback" class="alert" role="status" hidden></div>
            <div id="portal-chat-pinned" class="portal-chat-pinned" hidden></div>
            <div id="portal-chat-history" class="portal-match-chat-history" aria-live="polite"></div>
            <form method="post" action="<?= base_url('admin/portal/partidos/' . (int) $match['id'] . '/chat') ?>" id="portal-chat-form" class="mt-3">
                <?= csrf_field() ?>
                <label class="form-label" for="portal-chat-message">Mensaje para los participantes</label>
                <textarea class="form-control" id="portal-chat-message" name="message" rows="3" maxlength="1000" required placeholder="Escribí un mensaje para el equipo..."></textarea>
                <button class="btn btn-primary mt-2" type="submit">Enviar como Administración</button>
            </form>
        </div>
    </div>
</div>
<style>
.portal-chat-card { --portal-chat-border: var(--app-border, #b1d4f0); }
.portal-match-chat-history { display:grid; gap:.65rem; max-height:520px; overflow:auto; padding:.75rem; background:var(--app-surface-alt, #eef5fb); border:1px solid var(--portal-chat-border); border-radius:12px; }
.portal-match-chat-message { position:relative; padding:.75rem 1rem; background:var(--app-surface, #fff); color:var(--app-text, #17324d); border:1px solid var(--portal-chat-border); border-radius:10px; }
.portal-match-chat-message.is-admin { border-left:4px solid var(--app-primary, #f7941d); }
.portal-match-chat-message.is-pinned { box-shadow:0 0 0 2px var(--app-selection, #198754); }
.portal-match-chat-message.is-deleted { color:var(--app-text-muted, #64788a); font-style:italic; }
.portal-match-chat-message small { margin-left:.6rem; color:var(--app-text-muted, #64788a); }
.portal-match-chat-message p { margin:.35rem 0 0; white-space:pre-wrap; overflow-wrap:anywhere; }
.portal-chat-message-actions { margin-top:.55rem; display:flex; gap:.4rem; flex-wrap:wrap; }
.portal-chat-message-actions button, .portal-chat-pinned button { border:1px solid var(--portal-chat-border); border-radius:7px; background:transparent; color:inherit; padding:.28rem .55rem; cursor:pointer; }
.portal-chat-message-actions button:hover, .portal-chat-pinned button:hover { background:var(--app-selection-bg, #e8f5ec); }
.portal-chat-pinned { display:flex; align-items:center; gap:.65rem; margin-bottom:.7rem; padding:.7rem .85rem; border:1px solid var(--app-selection, #198754); border-radius:10px; background:var(--app-selection-bg, #e8f5ec); color:var(--app-text, #17324d); }
.portal-chat-pinned[hidden] { display:none; }
.portal-chat-pinned-content { min-width:0; flex:1; }
.portal-chat-pinned-content strong, .portal-chat-pinned-content span { display:block; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.portal-chat-pinned-content span { color:var(--app-text-muted, #64788a); font-size:.9rem; }
body.theme-dark .portal-chat-message-actions button:hover, body.theme-dark .portal-chat-pinned button:hover { background:var(--app-surface-alt, #1b3148); }
</style>
<script>
(function () {
    const history = document.getElementById('portal-chat-history');
    const pinnedBox = document.getElementById('portal-chat-pinned');
    const form = document.getElementById('portal-chat-form');
    const feedback = document.getElementById('portal-chat-feedback');
    if (!history || !form) return;
    const matchId = <?= (int) $match['id'] ?>;
    const currentCsrfName = <?= json_encode(csrf_token()) ?>;
    let csrfToken = <?= json_encode(csrf_hash()) ?>;
    const organizerId = <?= (int) ($match['organizer_player_id'] ?? 0) ?>;
    let messages = <?= json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> || [];
    let pinned = <?= json_encode($pinned, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> || null;
    const endpoint = <?= json_encode(base_url('admin/portal/partidos')) ?> + '/' + matchId + '/chat';
    const jsonEndpoint = endpoint + '/json';
    const isAdmin = true;
    const escapeHtml = (value) => String(value ?? '').replace(/[&<>'"]/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;' }[character]));
    const dateLabel = (value) => { const date = new Date(String(value || '').replace(' ', 'T')); return Number.isNaN(date.getTime()) ? '' : date.toLocaleString('es-AR', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }); };
    const authorName = (message) => message.sender_type === 'admin' ? 'Administración' : `${message.sender_first_name || ''} ${message.sender_last_name || ''}`.trim() || 'Jugador';
    const showFeedback = (message, type) => { feedback.textContent = message || ''; feedback.className = `alert alert-${type || 'info'}`; feedback.hidden = !message; if (message) window.setTimeout(() => { feedback.hidden = true; }, 3500); };
    const actionButton = (label, action, messageId, extraClass = '') => `<button type="button" class="${extraClass}" data-chat-action="${action}" data-message-id="${Number(messageId)}">${label}</button>`;
    const renderPinned = () => {
        if (!pinned || pinned.deleted_at) { pinnedBox.hidden = true; pinnedBox.innerHTML = ''; return; }
        pinnedBox.hidden = false;
        pinnedBox.innerHTML = `<span aria-hidden="true">📌</span><span class="portal-chat-pinned-content"><strong>Mensaje fijado · ${escapeHtml(authorName(pinned))}</strong><span>${escapeHtml(pinned.message || '')}</span></span><button type="button" data-chat-go-to="${Number(pinned.id)}">Ver mensaje</button>${actionButton('Desfijar', 'unpin', pinned.id)}`;
    };
    const renderMessages = () => {
        if (!messages.length) { history.innerHTML = '<p class="text-muted">Todavía no hay mensajes.</p>'; renderPinned(); return; }
        const wasNearBottom = history.scrollHeight - history.scrollTop - history.clientHeight < 80;
        history.innerHTML = messages.map((message) => {
            const deleted = Boolean(message.deleted_at);
            const selected = pinned && Number(pinned.id) === Number(message.id);
            const organizer = Number(message.sender_player_id || 0) === organizerId;
            const controls = deleted ? '' : (selected ? actionButton('Desfijar mensaje', 'unpin', message.id) : actionButton('Fijar mensaje', 'pin', message.id)) + actionButton('Eliminar mensaje', 'delete', message.id, 'text-danger');
            return `<article class="portal-match-chat-message${message.sender_type === 'admin' ? ' is-admin' : ''}${selected ? ' is-pinned' : ''}${deleted ? ' is-deleted' : ''}" data-message-id="${Number(message.id)}"><div><strong>${escapeHtml(authorName(message))}${organizer && message.sender_type !== 'admin' ? ' · Organizador' : ''}</strong><small>${escapeHtml(dateLabel(message.created_at))}</small></div>${deleted ? '<p>Mensaje eliminado por la administración.</p>' : `<p>${escapeHtml(message.message || '').replace(/\n/g, '<br>')}</p><div class="portal-chat-message-actions">${controls}</div>`}</article>`;
        }).join('');
        renderPinned();
        if (wasNearBottom) history.scrollTop = history.scrollHeight;
    };
    const updateCsrf = (data) => { if (!data || !data.csrfToken) return; csrfToken = data.csrfToken; document.querySelectorAll(`[name="${currentCsrfName}"]`).forEach((field) => { field.value = csrfToken; }); };
    const refresh = async () => {
        if (document.hidden) return;
        try {
            const response = await fetch(jsonEndpoint, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
            if (!response.ok) return;
            const data = await response.json();
            messages = Array.isArray(data.messages) ? data.messages : [];
            pinned = data.pinned || null;
            renderMessages();
        } catch (error) { showFeedback('No pudimos actualizar el chat.', 'warning'); }
    };
    const postAction = async (url, payload) => {
        payload.append(currentCsrfName, csrfToken);
        const response = await fetch(url, { method: 'POST', body: payload, headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }, credentials: 'same-origin' });
        const data = await response.json();
        updateCsrf(data);
        if (!response.ok || !data.ok) throw new Error(data.message || 'No pudimos actualizar el chat.');
        showFeedback(data.message, 'success');
        await refresh();
    };
    history.addEventListener('click', (event) => {
        const button = event.target.closest('[data-chat-action]');
        if (!button) return;
        const messageId = Number(button.dataset.messageId);
        const action = button.dataset.chatAction;
        if (action === 'pin' && pinned && Number(pinned.id) !== messageId && !window.confirm('Ya hay un mensaje fijado. ¿Querés reemplazarlo?')) return;
        if (action === 'delete' && !window.confirm('¿Querés eliminar este mensaje? Se conservará un registro administrativo.')) return;
        const payload = new FormData();
        if (action === 'delete') { const reason = window.prompt('Motivo de eliminación (opcional):', '') || ''; payload.append('reason', reason); }
        const url = `${endpoint}/${messageId}/${action === 'pin' ? 'fijar' : action === 'unpin' ? 'desfijar' : 'eliminar'}`;
        postAction(url, payload).catch((error) => showFeedback(error.message, 'danger'));
    });
    pinnedBox.addEventListener('click', (event) => {
        const goTo = event.target.closest('[data-chat-go-to]');
        if (goTo) document.querySelector(`[data-message-id="${Number(goTo.dataset.chatGoTo)}"]`)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        const button = event.target.closest('[data-chat-action="unpin"]');
        if (!button) return;
        postAction(`${endpoint}/${Number(button.dataset.messageId)}/desfijar`, new FormData()).catch((error) => showFeedback(error.message, 'danger'));
    });
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = form.querySelector('button[type="submit"]');
        const textarea = form.querySelector('textarea');
        if (!textarea.value.trim() || button.disabled) return;
        button.disabled = true;
        try {
            const response = await fetch(endpoint, { method: 'POST', body: new FormData(form), headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }, credentials: 'same-origin' });
            const data = await response.json(); updateCsrf(data);
            if (!response.ok || !data.ok) throw new Error(data.message || 'No pudimos enviar el mensaje.');
            textarea.value = ''; await refresh(); showFeedback('Mensaje enviado al partido.', 'success');
        } catch (error) { showFeedback(error.message, 'danger'); } finally { button.disabled = false; }
    });
    renderMessages();
    window.setInterval(refresh, 4000);
}());
</script>
<?php echo $this->endSection() ?>
