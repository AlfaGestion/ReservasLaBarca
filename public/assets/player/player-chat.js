(function () {
    const page = document.body;
    const root = document.querySelector('[data-player-chat-root]');
    if (!page || !root || page.dataset.playerNotifications !== 'true') return;

    const baseUrl = page.dataset.playerBaseUrl || window.location.origin;
    const csrfName = page.dataset.csrfName || 'csrf_token';
    let csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const playerId = Number(page.dataset.playerId || 0);
    const emojiList = ['😀', '😂', '😍', '🥰', '😎', '🙌', '👏', '👍', '💪', '🔥', '⚽', '🎾', '🏓', '🏆', '✅', '🙏', '😉', '😅', '🤝', '💚'];
    const useNativeEmoji = /iPhone|iPad|Macintosh/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const state = {
        conversations: [],
        selectedMatchId: 0,
        selectedConversation: null,
        panelOpen: false,
        lastView: 'conversations',
        conversationsLoading: false,
        threadLoading: false,
        previousUnread: 0,
        conversationsSignature: '',
        drafts: Object.create(null),
    };

    const escapeHtml = (value) => String(value ?? '').replace(/[&<>'"]/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;' }[character]));
    const emojiAssetCode = (emoji) => Array.from(emoji).map((character) => character.codePointAt(0).toString(16)).join('-');
    const dateObject = (value) => {
        const date = new Date(String(value || '').replace(' ', 'T'));
        return Number.isNaN(date.getTime()) ? null : date;
    };
    const timeLabel = (value) => { const date = dateObject(value); return date ? date.toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit' }) : ''; };
    const dateLabel = (value) => { const date = dateObject(value); return date ? date.toLocaleDateString('es-AR', { day: '2-digit', month: '2-digit' }) : ''; };
    const dayLabel = (value) => {
        const date = dateObject(value);
        if (! date) return '';
        const today = new Date();
        const yesterday = new Date(today);
        yesterday.setDate(today.getDate() - 1);
        const key = date.toLocaleDateString('en-CA');
        if (key === today.toLocaleDateString('en-CA')) return 'Hoy';
        if (key === yesterday.toLocaleDateString('en-CA')) return 'Ayer';
        return date.toLocaleDateString('es-AR', { day: 'numeric', month: 'long', year: 'numeric' });
    };
    const authorName = (message) => message?.sender_type === 'admin'
        ? 'Administración'
        : `${message?.sender_first_name || ''} ${message?.sender_last_name || ''}`.trim() || 'Jugador';
    const replyAuthorName = (message) => message?.reply_to_sender_type === 'admin'
        ? 'Administración'
        : `${message?.reply_to_first_name || ''} ${message?.reply_to_last_name || ''}`.trim() || 'Jugador';
    const getJson = async (url, options = {}) => {
        const response = await fetch(url, { ...options, headers: { Accept: 'application/json', ...(options.headers || {}) }, credentials: 'same-origin', cache: 'no-store' });
        if (! response.ok) throw new Error('No se pudo actualizar el chat.');
        try { return await response.json(); } catch (error) { throw new Error('No pudimos leer la respuesta del chat.'); }
    };
    const updateCsrf = (data) => {
        if (! data?.csrfToken) return;
        csrfToken = data.csrfToken;
        document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', csrfToken);
        document.querySelectorAll(`[name="${csrfName}"]`).forEach((field) => { field.value = csrfToken; });
    };
    const syncViewport = () => {
        const height = window.visualViewport?.height || window.innerHeight;
        root.style.setProperty('--player-chat-viewport-height', `${height}px`);
    };
    syncViewport();
    window.visualViewport?.addEventListener('resize', syncViewport);
    window.addEventListener('resize', syncViewport);

    root.innerHTML = `
        <button type="button" class="player-chat-launch" data-chat-launch aria-label="Abrir chats" aria-controls="player-chat-panel" aria-expanded="false">
            <i class="fa-regular fa-comments" aria-hidden="true"></i><span class="player-chat-launch-badge" data-chat-unread hidden>0</span>
        </button>
        <section class="player-chat-panel" id="player-chat-panel" data-chat-panel role="dialog" aria-modal="true" aria-label="Chats de partidos" hidden>
            <header class="player-chat-panel-header">
                <div><span class="player-chat-eyebrow">MENSAJES</span><h2 data-chat-panel-title>Chats</h2></div>
                <button type="button" class="player-chat-icon-button" data-chat-close aria-label="Minimizar chats" title="Minimizar chats"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </header>
            <div class="player-chat-status" data-chat-status role="status" aria-live="polite" hidden></div>
            <div class="player-chat-panel-body">
                <div class="player-chat-screen" data-chat-conversations-screen>
                    <div class="player-chat-screen-heading"><strong>Conversaciones</strong><span data-chat-conversation-count></span></div>
                    <div class="player-chat-conversations" data-chat-conversations aria-live="polite"></div>
                </div>
                <div class="player-chat-screen" data-chat-thread-screen hidden>
                    <div class="player-chat-thread-header">
                        <button type="button" class="player-chat-icon-button" data-chat-back aria-label="Volver a conversaciones"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i></button>
                        <div class="player-chat-thread-title"><strong data-chat-thread-title>Chat del partido</strong><small data-chat-thread-subtitle></small></div>
                    </div>
                    <div class="player-chat-pinned-global" data-chat-pinned hidden></div>
                    <button type="button" class="player-chat-older-button" data-chat-older hidden>Cargar mensajes anteriores</button>
                    <div class="player-chat-thread-messages" data-chat-thread-messages role="log" aria-live="polite" aria-relevant="additions text"></div>
                    <button type="button" class="player-chat-recent-button" data-chat-recent hidden>Ver mensajes recientes</button>
                    <form class="player-chat-composer" data-chat-form>
                        <div class="player-chat-reply-preview" data-chat-reply hidden></div>
                        <div class="player-chat-composer-row">
                            <textarea rows="1" maxlength="1000" data-chat-textarea placeholder="Escribí un mensaje..." aria-label="Mensaje"></textarea>
                            <div class="chat-emoji-picker-wrap" data-chat-emoji-wrap><button class="chat-emoji-toggle" type="button" data-chat-emoji-toggle aria-label="Elegir emoji" title="Elegir emoji"><i class="fa-regular fa-face-smile" aria-hidden="true"></i></button><div class="chat-emoji-picker" data-chat-emoji-picker hidden></div></div>
                            <button class="chat-send-button" type="submit" data-chat-send aria-label="Enviar mensaje" title="Enviar mensaje" disabled><i class="fa-solid fa-paper-plane" aria-hidden="true"></i></button>
                        </div>
                    </form>
                </div>
            </div>
        </section>
        <div class="player-chat-confirm" data-chat-confirm hidden role="dialog" aria-modal="true" aria-labelledby="player-chat-confirm-title">
            <div class="player-chat-confirm-card"><h3 id="player-chat-confirm-title"></h3><p data-chat-confirm-text></p><div><button type="button" class="button button-ghost button-small" data-chat-confirm-cancel>Cancelar</button><button type="button" class="button button-primary button-small" data-chat-confirm-ok>Confirmar</button></div></div>
        </div>`;

    const launch = root.querySelector('[data-chat-launch]');
    const panel = root.querySelector('[data-chat-panel]');
    const conversationsScreen = root.querySelector('[data-chat-conversations-screen]');
    const threadScreen = root.querySelector('[data-chat-thread-screen]');
    const conversationsBox = root.querySelector('[data-chat-conversations]');
    const threadMessages = root.querySelector('[data-chat-thread-messages]');
    const pinnedBox = root.querySelector('[data-chat-pinned]');
    const threadTitle = root.querySelector('[data-chat-thread-title]');
    const threadSubtitle = root.querySelector('[data-chat-thread-subtitle]');
    const olderButton = root.querySelector('[data-chat-older]');
    const threadForm = root.querySelector('[data-chat-form]');
    const threadTextarea = root.querySelector('[data-chat-textarea]');
    const threadReply = root.querySelector('[data-chat-reply]');
    const recentButton = root.querySelector('[data-chat-recent]');
    const statusBox = root.querySelector('[data-chat-status]');
    const unreadBadge = root.querySelector('[data-chat-unread]');
    const confirmBox = root.querySelector('[data-chat-confirm]');

    const showStatus = (message, type = 'warning', context = null) => {
        if (context?.mode === 'global' && Number(context.matchId) !== Number(state.selectedMatchId)) return;
        const box = context?.status || statusBox;
        if (! box) return;
        box.textContent = message || '';
        box.className = `player-chat-status is-${type}`;
        box.hidden = ! message;
        if (message) window.setTimeout(() => { box.hidden = true; }, 4500);
    };
    const askConfirmation = (title, text) => new Promise((resolve) => {
        const titleBox = confirmBox.querySelector('#player-chat-confirm-title');
        const textBox = confirmBox.querySelector('[data-chat-confirm-text]');
        const ok = confirmBox.querySelector('[data-chat-confirm-ok]');
        const cancel = confirmBox.querySelector('[data-chat-confirm-cancel]');
        titleBox.textContent = title;
        textBox.textContent = text;
        confirmBox.hidden = false;
        const finish = (value) => { confirmBox.hidden = true; ok.removeEventListener('click', accept); cancel.removeEventListener('click', reject); resolve(value); };
        const accept = () => finish(true);
        const reject = () => finish(false);
        ok.addEventListener('click', accept);
        cancel.addEventListener('click', reject);
        ok.focus();
    });
    const sameAuthor = (left, right) => left && right && left.sender_type === right.sender_type && Number(left.sender_player_id || 0) === Number(right.sender_player_id || 0);
    const messageSignature = (messages, pinned) => `${messages.map((message) => `${message.id}:${message.deleted_at || ''}:${message.pinned_at || ''}:${message.reply_to_message_id || ''}:${message.reply_to_deleted_at || ''}`).join('|')}|p:${pinned?.id || 0}:${pinned?.pinned_at || ''}`;
    const replyMarkup = (message) => {
        if (! message?.reply_to_message_id) return '';
        const preview = message.reply_to_deleted_at ? 'Mensaje eliminado por la administración.' : (message.reply_to_message || '');
        return `<button type="button" class="player-chat-quoted" data-chat-go-message="${Number(message.reply_to_message_id)}"><strong>${escapeHtml(replyAuthorName(message))}</strong><span>${escapeHtml(preview).slice(0, 140)}</span></button>`;
    };
    const messageMarkup = (message, previous, canModerate, inline = false) => {
        const own = Number(message.sender_player_id || 0) === playerId && message.sender_type !== 'admin';
        const organizer = Number(message.sender_player_id || 0) === Number(message.organizer_player_id || 0);
        const grouped = sameAuthor(message, previous) && dateObject(message.created_at) && dateObject(previous?.created_at) && (dateObject(message.created_at) - dateObject(previous.created_at)) < 300000;
        const deleted = Boolean(message.deleted_at);
        const pinned = Boolean(message.pinned_at);
        const moderation = canModerate && ! deleted ? `<details class="player-chat-message-menu"><summary aria-label="Acciones del mensaje">•••</summary><div><button type="button" data-chat-action="${pinned ? 'unpin' : 'pin'}" data-message-id="${Number(message.id)}">${pinned ? 'Desfijar mensaje' : 'Fijar mensaje'}</button></div></details>` : '';
        const name = ! own && ! grouped ? `<strong class="player-chat-message-author">${escapeHtml(authorName(message))}${message.sender_type !== 'admin' && organizer ? ' · Organizador' : ''}</strong>` : '';
        const body = deleted ? 'Mensaje eliminado por la administración.' : escapeHtml(message.message || '').replace(/\n/g, '<br>');
        const className = `player-chat-message${own ? ' is-own' : ''}${message.sender_type === 'admin' ? ' is-admin' : ''}${grouped ? ' is-grouped' : ''}${deleted ? ' is-deleted' : ''}${pinned ? ' is-pinned' : ''}`;
        return `<article class="${className}" data-message-id="${Number(message.id)}">${replyMarkup(message)}<div class="player-chat-message-top">${name}${moderation}</div><p class="player-chat-message-body">${body}</p><footer><time datetime="${escapeHtml(message.created_at || '')}">${escapeHtml(timeLabel(message.created_at))}</time><button type="button" class="player-chat-reply-action" data-chat-action="reply" data-message-id="${Number(message.id)}" aria-label="Responder este mensaje">Responder</button></footer></article>`;
    };
    const nextFrame = () => new Promise((resolve) => window.requestAnimationFrame(resolve));
    const visibleLastMessageId = (context) => {
        const box = context.messages;
        const viewTop = box.scrollTop;
        const viewBottom = viewTop + box.clientHeight;
        let lastVisibleId = 0;
        box.querySelectorAll('[data-message-id]').forEach((element) => {
            const top = element.offsetTop;
            const bottom = top + element.offsetHeight;
            if (top < viewBottom && bottom > viewTop) lastVisibleId = Math.max(lastVisibleId, Number(element.dataset.messageId || 0));
        });
        return lastVisibleId;
    };
    const renderThreadSkeleton = (context) => {
        threadTitle.textContent = 'Cargando conversación…';
        threadSubtitle.textContent = '';
        if (context.pinned) { context.pinned.hidden = true; context.pinned.innerHTML = ''; }
        if (context.replyBox) { context.reply = null; context.replyBox.hidden = true; context.replyBox.innerHTML = ''; }
        if (context.messages) {
            context.messages.setAttribute('aria-busy', 'true');
            context.messages.innerHTML = '<div class="player-chat-skeleton" aria-hidden="true"><span></span><span></span><span></span><span></span></div>';
            context.messages.scrollTop = 0;
        }
        if (context.send) context.send.disabled = true;
    };
    const renderMessages = (context, messages, pinned, canModerate, forceBottom = false, preserveScroll = false) => {
        const box = context.messages;
        const nearBottom = box.scrollHeight - box.scrollTop - box.clientHeight < 90;
        const previousHeight = box.scrollHeight;
        const previousTop = box.scrollTop;
        let previous = null;
        let lastDay = '';
        const html = [];
        messages.forEach((message) => {
            const currentDay = dayLabel(message.created_at);
            if (currentDay && currentDay !== lastDay) { html.push(`<div class="player-chat-date-separator"><span>${escapeHtml(currentDay)}</span></div>`); lastDay = currentDay; }
            html.push(messageMarkup(message, previous, canModerate, context.inline));
            previous = message;
        });
        box.innerHTML = html.join('') || `<div class="player-chat-empty"><i class="fa-regular fa-comments" aria-hidden="true"></i><strong>Todavía no hay mensajes</strong><span>Escribí el primero para coordinar con el equipo.</span></div>`;
        if (preserveScroll) window.requestAnimationFrame(() => { box.scrollTop = box.scrollHeight - previousHeight + previousTop; });
        else if (forceBottom || nearBottom) window.requestAnimationFrame(() => { box.scrollTop = box.scrollHeight; });
        context.messagesData = messages;
        context.pinnedData = pinned;
        context.canModerate = Boolean(canModerate);
        renderPinned(context, pinned, canModerate);
        renderRecentButton(context, nearBottom);
        if (context.older) context.older.hidden = ! context.hasMore;
    };
    const renderPinned = (context, pinned, canModerate) => {
        const box = context.pinned;
        if (! box) return;
        if (! pinned || pinned.deleted_at) { box.hidden = true; box.innerHTML = ''; return; }
        box.hidden = false;
        box.innerHTML = `<span class="player-chat-pinned-icon" aria-hidden="true"><i class="fa-solid fa-thumbtack"></i></span><span class="player-chat-pinned-copy"><strong>Mensaje fijado · ${escapeHtml(authorName(pinned))}</strong><span>${escapeHtml(pinned.message || '')}</span></span><button type="button" data-chat-go-message="${Number(pinned.id)}">Ver mensaje</button>${canModerate ? `<button type="button" data-chat-action="unpin" data-message-id="${Number(pinned.id)}" aria-label="Desfijar mensaje">Desfijar</button>` : ''}`;
    };
    const renderRecentButton = (context, nearBottom) => {
        if (! context.recent) return;
        context.recent.hidden = nearBottom || ! context.messagesData?.length;
        const newCount = context.messagesData?.filter((message) => Number(message.id) > Number(context.lastVisibleMessageId || 0)).length || 0;
        context.recent.textContent = newCount > 0 ? `Ver ${newCount} mensaje${newCount === 1 ? '' : 's'} nuevos` : 'Ver mensajes recientes';
    };
    const updateConversationBadge = (total, animate = false) => {
        const count = Math.max(0, Number(total) || 0);
        unreadBadge.hidden = count === 0;
        unreadBadge.textContent = count > 99 ? '99+' : String(count);
        launch.classList.toggle('has-unread', count > 0);
        if (animate) { launch.classList.remove('is-attention'); void launch.offsetWidth; launch.classList.add('is-attention'); }
        state.previousUnread = count;
    };
    const conversationMarkup = (conversation) => {
        const sport = conversation.service_name || 'Partido';
        const date = conversation.date ? dateLabel(conversation.date + ' ' + (conversation.time_from || '')) : '';
        const unread = Number(conversation.unread_count || 0);
        const last = conversation.last_message || 'Todavía no hay mensajes.';
        const sender = conversation.last_sender_name ? `${conversation.last_sender_name}: ` : '';
        const lastTime = conversation.last_message_at ? timeLabel(conversation.last_message_at) : '';
        return `<button type="button" class="player-chat-conversation${Number(conversation.match_id) === state.selectedMatchId ? ' is-selected' : ''}" data-chat-conversation="${Number(conversation.match_id)}"><span class="player-chat-conversation-avatar" aria-hidden="true">${escapeHtml(sport.slice(0, 1).toUpperCase())}</span><span class="player-chat-conversation-copy"><strong>${escapeHtml(sport)} · ${escapeHtml(conversation.field_name || '')}</strong><small>${escapeHtml(date)} · ${escapeHtml(String(conversation.time_from || '').slice(0, 5))} a ${escapeHtml(String(conversation.time_until || '').slice(0, 5))}${lastTime ? ` · Último ${escapeHtml(lastTime)}` : ''}</small><span>${escapeHtml(sender + last)}</span></span>${conversation.has_pinned ? '<i class="fa-solid fa-thumbtack player-chat-conversation-pin" aria-label="Tiene un mensaje fijado"></i>' : ''}${unread ? `<b class="player-chat-conversation-unread">${unread > 99 ? '99+' : unread}</b>` : ''}</button>`;
    };
    const renderConversations = () => {
        root.querySelector('[data-chat-conversation-count]').textContent = state.conversations.length ? `${state.conversations.length} partido${state.conversations.length === 1 ? '' : 's'}` : '';
        conversationsBox.innerHTML = state.conversations.map(conversationMarkup).join('') || '<div class="player-chat-empty"><i class="fa-regular fa-comments" aria-hidden="true"></i><strong>No tenés conversaciones</strong><span>Cuando participes de un partido, el chat va a aparecer acá.</span></div>';
    };
    const refreshConversations = async (silent = false) => {
        if (state.conversationsLoading) return;
        state.conversationsLoading = true;
        try {
            const data = await getJson(`${baseUrl}/app/partidos/chat/conversaciones`);
            const previous = state.previousUnread;
            const nextConversations = Array.isArray(data.conversations) ? data.conversations : [];
            const nextSignature = JSON.stringify(nextConversations.map((conversation) => [conversation.match_id, conversation.last_message_id, conversation.last_message_at, conversation.unread_count, conversation.has_pinned]));
            const conversationsChanged = state.conversationsSignature !== nextSignature;
            state.conversations = nextConversations;
            state.conversationsSignature = nextSignature;
            updateConversationBadge(data.unread || 0, ! silent && Number(data.unread || 0) > previous);
            if (conversationsChanged) renderConversations();
            state.selectedConversation = state.conversations.find((conversation) => Number(conversation.match_id) === state.selectedMatchId) || state.selectedConversation;
        } catch (error) {
            if (! silent) showStatus('No pudimos actualizar tus conversaciones. Revisá tu conexión.');
        } finally { state.conversationsLoading = false; }
    };
    const setGlobalView = (view) => {
        const thread = view === 'thread';
        conversationsScreen.hidden = thread;
        threadScreen.hidden = ! thread;
        state.lastView = view;
        if (thread) root.querySelector('[data-chat-thread-title]')?.focus?.();
    };
    const updateThreadHeading = (context, match) => {
        if (! match) return;
        threadTitle.textContent = `${match.service_name || 'Partido'} · Chat`;
        threadSubtitle.textContent = `${dateLabel(match.date + ' ' + match.time_from)} · ${String(match.time_from || '').slice(0, 5)} a ${String(match.time_until || '').slice(0, 5)}`;
    };
    const markRead = async (context) => {
        if (context.reading || ! context.matchId || ! context.messagesData.length || document.hidden || (context.mode === 'global' && (! state.panelOpen || threadScreen.hidden))) return;
        const lastReadMessageId = Number(context.lastVisibleMessageId || 0);
        if (! lastReadMessageId || context.lastReadMessageId >= lastReadMessageId) return;
        const matchId = Number(context.matchId);
        const controller = new AbortController();
        context.readAbortController = controller;
        context.reading = true;
        try {
            const payload = new FormData(); payload.append(csrfName, csrfToken); payload.append('last_read_message_id', String(lastReadMessageId));
            const response = await fetch(`${baseUrl}/app/partidos/${matchId}/chat/leido`, { method: 'POST', body: payload, headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal });
            const data = await response.json().catch(() => ({})); updateCsrf(data);
            if (response.ok && context.matchId === matchId) { context.lastReadMessageId = Math.max(context.lastReadMessageId, lastReadMessageId); updateConversationBadge(data.unread || 0); await refreshConversations(true); }
        } catch (error) { /* La próxima apertura vuelve a marcar la lectura. */ }
        if (context.readAbortController === controller) context.readAbortController = null;
        context.reading = false;
    };
    const abortContextRequest = (context) => {
        context.requestSequence = (context.requestSequence || 0) + 1;
        context.abortController?.abort();
        context.readAbortController?.abort();
        context.sendController?.abort();
        context.sendController = null;
        context.sending = false;
        context.abortController = null;
        context.readAbortController = null;
        context.loading = false;
        context.loadingOlder = false;
    };
    const mergeMessages = (current, incoming) => {
        const byId = new Map(current.map((message) => [Number(message.id), message]));
        incoming.forEach((message) => byId.set(Number(message.id), message));
        return Array.from(byId.values()).sort((left, right) => Number(left.id) - Number(right.id));
    };
    const loadThread = async (context, force = false) => {
        if (! context?.matchId || context.loading || context.loadingOlder) return;
        const matchId = Number(context.matchId);
        const sequence = context.requestSequence || 0;
        const controller = new AbortController();
        context.abortController = controller;
        context.loading = true;
        if (context.mode === 'global') state.threadLoading = true;
        try {
            const afterId = ! force && context.loaded && context.messagesData.length ? Number(context.messagesData[context.messagesData.length - 1].id) : 0;
            const changesSince = afterId && context.serverTime ? `&cambios_desde=${encodeURIComponent(context.serverTime)}` : '';
            const query = afterId ? `?despues=${afterId}&limite=100${changesSince}` : '?limite=50';
            const data = await getJson(`${baseUrl}/app/partidos/${matchId}/chat${query}`, { signal: controller.signal });
            if (context.matchId !== matchId || context.requestSequence !== sequence) return;
            const messages = Array.isArray(data.messages) ? data.messages : [];
            const nextMessages = afterId ? mergeMessages(context.messagesData, messages) : messages;
            const signature = messageSignature(nextMessages, data.pinned);
            updateThreadHeading(context, data.match);
            context.hasMore = afterId ? context.hasMore : Boolean(data.has_more);
            if (! afterId) context.beforeId = Number(data.next_before_id || 0);
            context.loaded = true;
            context.lastServerMessageId = Number(data.last_message_id || context.lastServerMessageId || 0);
            context.serverTime = data.server_time || context.serverTime;
            if (force || context.signature !== signature) {
                context.signature = signature;
                renderMessages(context, nextMessages, data.pinned || null, data.canModerate, force);
            }
            await nextFrame();
            context.lastVisibleMessageId = visibleLastMessageId(context);
            await markRead(context);
        } catch (error) {
            if (error.name !== 'AbortError' && context.matchId === matchId) showStatus('No pudimos cargar esta conversación. Intentá nuevamente.', 'warning', context);
        } finally {
            if (context.matchId === matchId && context.requestSequence === sequence) { context.loading = false; context.switching = false; context.abortController = null; updateSendState(context); context.messages?.removeAttribute('aria-busy'); }
            if (context.mode === 'global') state.threadLoading = false;
        }
    };
    const loadOlder = async (context) => {
        if (! context?.matchId || context.loading || context.loadingOlder || ! context.hasMore || ! context.beforeId) return;
        const matchId = Number(context.matchId);
        const sequence = context.requestSequence || 0;
        const controller = new AbortController();
        context.abortController = controller;
        context.loadingOlder = true;
        olderButton.disabled = true;
        try {
            const data = await getJson(`${baseUrl}/app/partidos/${matchId}/chat?antes=${Number(context.beforeId)}&limite=50`, { signal: controller.signal });
            if (context.matchId !== matchId || context.requestSequence !== sequence) return;
            const messages = Array.isArray(data.messages) ? data.messages : [];
            const merged = mergeMessages(messages, context.messagesData);
            context.beforeId = Number(data.next_before_id || context.beforeId);
            context.hasMore = Boolean(data.has_more);
            context.serverTime = data.server_time || context.serverTime;
            context.signature = messageSignature(merged, data.pinned || context.pinnedData);
            renderMessages(context, merged, data.pinned || context.pinnedData, data.canModerate ?? context.canModerate, false, true);
        } catch (error) {
            if (error.name !== 'AbortError' && context.matchId === matchId) showStatus('No pudimos cargar mensajes anteriores.', 'warning', context);
        } finally {
            if (context.matchId === matchId && context.requestSequence === sequence) context.abortController = null;
            context.loadingOlder = false; olderButton.disabled = false;
        }
    };
    const ensureContextEmoji = (context) => {
        const picker = context.form?.querySelector('[data-chat-emoji-picker]');
        if (! picker || picker.dataset.ready) return;
        picker.dataset.ready = 'true';
        picker.innerHTML = emojiList.map((emoji) => `<button type="button" data-chat-emoji="${emoji}" aria-label="${emoji}">${useNativeEmoji ? emoji : `<img src="${baseUrl}/assets/player/emoji/${emojiAssetCode(emoji)}.svg" alt="${emoji}" loading="lazy">`}</button>`).join('');
        const toggle = context.form.querySelector('[data-chat-emoji-toggle]');
        toggle?.addEventListener('click', (event) => { event.stopPropagation(); picker.hidden = ! picker.hidden; });
        picker.addEventListener('click', (event) => {
            const button = event.target.closest('[data-chat-emoji]');
            if (! button) return;
            const start = context.textarea.selectionStart ?? context.textarea.value.length;
            const end = context.textarea.selectionEnd ?? context.textarea.value.length;
            context.textarea.value = context.textarea.value.slice(0, start) + button.dataset.chatEmoji + context.textarea.value.slice(end);
            context.textarea.focus(); context.textarea.selectionStart = context.textarea.selectionEnd = start + button.dataset.chatEmoji.length;
            picker.hidden = true; context.textarea.dispatchEvent(new Event('input', { bubbles: true }));
        });
        document.addEventListener('click', (event) => { if (! context.form.querySelector('[data-chat-emoji-wrap]')?.contains(event.target)) picker.hidden = true; });
    };
    const updateReplyPreview = (context) => {
        if (! context.replyBox) return;
        const reply = context.reply;
        context.replyBox.hidden = ! reply;
        context.replyBox.innerHTML = reply ? `<span><strong>Respondiendo a ${escapeHtml(authorName(reply))}</strong><small>${escapeHtml(reply.deleted_at ? 'Mensaje eliminado por la administración.' : reply.message || '')}</small></span><button type="button" data-chat-cancel-reply aria-label="Cancelar respuesta"><i class="fa-solid fa-xmark"></i></button>` : '';
    };
    const autoGrow = (textarea) => { textarea.style.height = 'auto'; textarea.style.height = `${Math.min(textarea.scrollHeight, 132)}px`; };
    const updateSendState = (context) => { if (context.send) context.send.disabled = Boolean(context.switching || context.loading || ! context.textarea.value.trim() || context.sending); };
    const sendMessage = async (context) => {
        const text = context.textarea.value.trim();
        if (! text || context.sending || context.switching || context.loading) return;
        const matchId = Number(context.matchId);
        const sequence = context.requestSequence || 0;
        const controller = new AbortController();
        const replyToMessageId = Number(context.reply?.id || 0);
        context.sendController = controller;
        context.sending = true; updateSendState(context);
        const payload = new FormData(); payload.append(csrfName, csrfToken); payload.append('message', text);
        if (replyToMessageId) payload.append('reply_to_message_id', replyToMessageId);
        try {
            const response = await fetch(`${baseUrl}/app/partidos/${matchId}/chat`, { method: 'POST', body: payload, headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal });
            const data = await response.json().catch(() => ({})); updateCsrf(data);
            if (! response.ok || ! data.ok) throw new Error(data.message || 'No pudimos enviar el mensaje.');
            if (context.matchId === matchId && context.requestSequence === sequence) {
                context.textarea.value = ''; state.drafts[matchId] = ''; context.reply = null; updateReplyPreview(context); autoGrow(context.textarea);
                await loadThread(context, true);
                if (context.messages) context.messages.scrollTop = context.messages.scrollHeight;
            }
        } catch (error) { const message = error?.message?.startsWith('No pudimos') ? error.message : 'No pudimos enviar el mensaje. El texto quedó guardado.'; showStatus(message, 'danger', context); state.drafts[matchId] = text; }
        if (context.sendController === controller) { context.sendController = null; context.sending = false; updateSendState(context); }
    };
    const postModeration = async (context, action, messageId) => {
        if (action === 'pin' && context.pinnedData && Number(context.pinnedData.id) !== Number(messageId)) {
            const confirmed = await askConfirmation('Reemplazar mensaje fijado', 'Ya hay un mensaje fijado en este partido. ¿Querés reemplazarlo?');
            if (! confirmed) return;
        }
        try {
            const payload = new FormData(); payload.append(csrfName, csrfToken);
            const response = await fetch(`${baseUrl}/app/partidos/${context.matchId}/chat/${Number(messageId)}/${action === 'pin' ? 'fijar' : 'desfijar'}`, { method: 'POST', body: payload, headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }, credentials: 'same-origin' });
            const data = await response.json().catch(() => ({})); updateCsrf(data);
            if (! response.ok || ! data.ok) { showStatus(data.message || 'No pudimos actualizar el mensaje.', 'danger', context); return; }
            await loadThread(context, true);
        } catch (error) { showStatus('No pudimos actualizar el mensaje. Revisá tu conexión.', 'danger', context); }
    };
    const scrollToMessage = async (context, messageId) => {
        let element = context.messages?.querySelector(`[data-message-id="${Number(messageId)}"]`);
        if (! element && context.matchId) {
            const sequence = context.requestSequence || 0;
            const controller = new AbortController();
            context.abortController = controller;
            try {
                const data = await getJson(`${baseUrl}/app/partidos/${Number(context.matchId)}/chat?alrededor=${Number(messageId)}&limite=50`, { signal: controller.signal });
                if (context.requestSequence !== sequence) return;
                const merged = mergeMessages(context.messagesData, Array.isArray(data.messages) ? data.messages : []);
                context.messagesData = merged;
                context.hasMore = Boolean(data.has_more);
                context.beforeId = Number(data.next_before_id || 0);
                context.signature = messageSignature(merged, data.pinned || null);
                renderMessages(context, merged, data.pinned || null, data.canModerate ?? context.canModerate, false);
                await nextFrame();
                element = context.messages?.querySelector(`[data-message-id="${Number(messageId)}"]`);
            } catch (error) {
                if (error.name !== 'AbortError') showStatus('No pudimos localizar ese mensaje.', 'warning', context);
            } finally {
                if (context.abortController === controller) context.abortController = null;
            }
        }
        if (! element) return;
        element.scrollIntoView({ behavior: 'smooth', block: 'center' });
        element.classList.remove('is-highlighted'); void element.offsetWidth; element.classList.add('is-highlighted');
        window.setTimeout(() => element.classList.remove('is-highlighted'), 1800);
    };
    const bindContextEvents = (context) => {
        ensureContextEmoji(context);
        context.textarea.value = state.drafts[context.matchId] || context.textarea.value || '';
        autoGrow(context.textarea); updateSendState(context);
        context.textarea.addEventListener('input', () => { state.drafts[context.matchId] = context.textarea.value; autoGrow(context.textarea); updateSendState(context); });
        context.textarea.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && ! event.shiftKey && window.matchMedia('(pointer: fine)').matches) { event.preventDefault(); sendMessage(context); }
        });
        context.form.addEventListener('submit', (event) => { event.preventDefault(); sendMessage(context); });
        context.form.addEventListener('click', (event) => {
            if (event.target.closest('[data-chat-cancel-reply]')) { context.reply = null; updateReplyPreview(context); return; }
        });
        let readTimer = 0;
        context.messages.addEventListener('scroll', () => {
            const nearBottom = context.messages.scrollHeight - context.messages.scrollTop - context.messages.clientHeight < 90;
            renderRecentButton(context, nearBottom);
            window.clearTimeout(readTimer);
            readTimer = window.setTimeout(() => {
                context.lastVisibleMessageId = visibleLastMessageId(context);
                markRead(context);
            }, 120);
        });
        context.older?.addEventListener('click', () => loadOlder(context));
        context.messages.addEventListener('click', (event) => {
            const go = event.target.closest('[data-chat-go-message]');
            if (go) { scrollToMessage(context, go.dataset.chatGoMessage); return; }
            const action = event.target.closest('[data-chat-action]');
            if (! action) return;
            const messageId = Number(action.dataset.messageId);
            const message = context.messagesData.find((item) => Number(item.id) === messageId);
            if (action.dataset.chatAction === 'reply') { context.reply = message || null; updateReplyPreview(context); context.textarea.focus(); return; }
            postModeration(context, action.dataset.chatAction, messageId);
        });
        context.pinned?.addEventListener('click', (event) => {
            const go = event.target.closest('[data-chat-go-message]');
            if (go) { scrollToMessage(context, go.dataset.chatGoMessage); return; }
            const action = event.target.closest('[data-chat-action]');
            if (action) postModeration(context, action.dataset.chatAction, Number(action.dataset.messageId));
        });
        context.recent?.addEventListener('click', async () => { context.messages.scrollTop = context.messages.scrollHeight; context.recent.hidden = true; await nextFrame(); context.lastVisibleMessageId = visibleLastMessageId(context); markRead(context); });
    };
    const makeGlobalContext = (matchId) => ({
        mode: 'global', matchId, inline: false, messages: threadMessages, pinned: pinnedBox, form: threadForm, textarea: threadTextarea, send: root.querySelector('[data-chat-send]'),
        replyBox: threadReply, recent: recentButton, older: olderButton, status: statusBox, messagesData: [], pinnedData: null, canModerate: false, signature: '', sending: false, switching: false, reading: false, loaded: false, hasMore: false, beforeId: 0, serverTime: '', lastReadMessageId: 0, lastVisibleMessageId: 0, requestSequence: 0, abortController: null, readAbortController: null, sendController: null,
    });
    const selectConversation = async (matchId) => {
        const conversation = state.conversations.find((item) => Number(item.match_id) === Number(matchId));
        if (! conversation) return;
        state.selectedMatchId = Number(matchId); state.selectedConversation = conversation;
        const context = state.globalContext || makeGlobalContext(state.selectedMatchId);
        if (! state.globalContext) { state.globalContext = context; bindContextEvents(context); }
        abortContextRequest(context);
        context.switching = true;
        context.matchId = state.selectedMatchId;
        context.signature = '';
        context.loaded = false;
        context.hasMore = false;
        context.beforeId = 0;
        context.serverTime = '';
        context.lastReadMessageId = 0;
        context.lastVisibleMessageId = 0;
        context.messagesData = [];
        context.pinnedData = null;
        context.reply = null;
        context.textarea.value = state.drafts[context.matchId] || '';
        autoGrow(context.textarea);
        updateReplyPreview(context);
        if (context.older) context.older.hidden = true;
        renderThreadSkeleton(context);
        updateSendState(context);
        setGlobalView('thread'); await loadThread(context, true); context.messages.scrollTop = context.messages.scrollHeight;
    };
    launch.addEventListener('click', async () => {
        if (! panel.hidden) { closePanel(); return; }
        panel.hidden = false; state.panelOpen = true; page.classList.add('player-chat-open'); launch.setAttribute('aria-expanded', 'true');
        await refreshConversations(false);
        if (state.selectedMatchId && state.conversations.some((conversation) => Number(conversation.match_id) === state.selectedMatchId)) await selectConversation(state.selectedMatchId);
        else setGlobalView('conversations');
    });
    root.querySelector('[data-chat-close]').addEventListener('click', closePanel);
    root.querySelector('[data-chat-back]').addEventListener('click', () => setGlobalView('conversations'));
    conversationsBox.addEventListener('click', (event) => { const row = event.target.closest('[data-chat-conversation]'); if (row) selectConversation(Number(row.dataset.chatConversation)); });
    function closePanel() { panel.hidden = true; state.panelOpen = false; page.classList.remove('player-chat-open'); launch.setAttribute('aria-expanded', 'false'); launch.focus(); }
    window.LaBarcaChat = {
        handleNotification(notification) {
            if (notification?.type === 'match_chat') { refreshConversations(false); launch.classList.add('is-attention'); window.setTimeout(() => launch.classList.remove('is-attention'), 900); }
        },
        async open(matchId) { state.selectedMatchId = Number(matchId); panel.hidden = false; state.panelOpen = true; page.classList.add('player-chat-open'); launch.setAttribute('aria-expanded', 'true'); await refreshConversations(true); await selectConversation(Number(matchId)); },
        refresh: refreshConversations,
    };
    document.querySelectorAll('[data-open-global-chat]').forEach((button) => {
        button.addEventListener('click', () => window.LaBarcaChat.open(Number(button.dataset.matchId || 0)));
    });
    window.setInterval(() => {
        if (document.hidden) return;
        refreshConversations(true);
        if (state.panelOpen && state.globalContext) loadThread(state.globalContext, false);
    }, 7000);
    document.addEventListener('visibilitychange', () => { if (! document.hidden) { refreshConversations(true); if (state.globalContext && state.panelOpen) loadThread(state.globalContext, true); } });
    refreshConversations(true);
}());
