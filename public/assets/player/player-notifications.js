(function () {
    const page = document.body;
    if (!page || page.dataset.playerNotifications !== 'true') return;

    const menu = document.querySelector('[data-notification-menu]');
    const toggle = menu && menu.querySelector('[data-notification-toggle]');
    const dropdown = menu && menu.querySelector('[data-notification-dropdown]');
    const soundToggle = menu && menu.querySelector('[data-notification-sound-toggle]');
    const toast = document.querySelector('[data-notification-toast]');
    const baseUrl = page.dataset.playerBaseUrl || window.location.origin;
    const endpoint = `${baseUrl}/app/notificaciones/nuevas`;
    const csrfName = page.dataset.csrfName || 'csrf_token';
    let csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const currentMatch = (window.location.pathname.match(/\/app\/partidos\/detalle\/(\d+)/) || [])[1] || '';
    const currentPlayerId = Number(page.dataset.playerId || 0);
    const chatEmojis = ['\u{1F600}', '\u{1F602}', '\u{1F60D}', '\u{1F970}', '\u{1F60E}', '\u{1F64C}', '\u{1F44F}', '\u{1F44D}', '\u{1F4AA}', '\u{1F525}', '\u{26BD}', '\u{1F3BE}', '\u{1F3D3}', '\u{1F3C6}', '\u{2705}', '\u{1F64F}', '\u{1F609}', '\u{1F605}', '\u{1F91D}', '\u{1F49A}'];
    const useNativeAppleEmoji = /iPhone|iPad|Macintosh/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    let lastId = Number(page.dataset.notificationLastId || 0);
    let audioContext = null;
    let audioUnlocked = false;

    const escapeHtml = (value) => String(value ?? '').replace(/[&<>'"]/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;' }[character]));
    const emojiAssetCode = (emoji) => Array.from(emoji).map((character) => character.codePointAt(0).toString(16)).join('-');
    const formatChatMessages = (messages) => (messages || []).map((message) => `<div class="player-chat-pop-message${Number(message.sender_player_id || 0) === currentPlayerId ? ' is-mine' : ''}${message.sender_type === 'admin' ? ' is-admin' : ''}"><strong>${escapeHtml(message.sender_type === 'admin' ? 'Administración' : `${message.sender_first_name || ''} ${message.sender_last_name || ''}`.trim())}</strong><small>${new Date(String(message.created_at || '').replace(' ', 'T')).toLocaleString('es-AR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })}</small><p>${escapeHtml(message.message).replace(/\n/g, '<br>')}</p></div>`).join('');
    const bindEmojiPicker = (form) => {
        const wrapper = form?.querySelector('[data-emoji-picker-wrap]');
        const toggle = wrapper?.querySelector('[data-emoji-toggle]');
        const picker = wrapper?.querySelector('[data-emoji-picker]');
        const textarea = form?.querySelector('textarea');
        if (!wrapper || !toggle || !picker || !textarea || wrapper.dataset.bound) return;
        wrapper.dataset.bound = 'true';
        picker.innerHTML = chatEmojis.map((emoji) => `<button type="button" data-emoji="${emoji}" aria-label="${emoji}">${useNativeAppleEmoji ? emoji : `<img src="${baseUrl}/assets/player/emoji/${emojiAssetCode(emoji)}.svg" alt="${emoji}" loading="lazy">`}</button>`).join('');
        toggle.addEventListener('click', (event) => { event.stopPropagation(); picker.hidden = !picker.hidden; });
        picker.addEventListener('click', (event) => {
            const button = event.target.closest('[data-emoji]');
            if (!button) return;
            const start = textarea.selectionStart ?? textarea.value.length;
            const end = textarea.selectionEnd ?? textarea.value.length;
            textarea.value = `${textarea.value.slice(0, start)}${button.dataset.emoji}${textarea.value.slice(end)}`;
            textarea.focus();
            textarea.selectionStart = textarea.selectionEnd = start + button.dataset.emoji.length;
            picker.hidden = true;
        });
        document.addEventListener('click', (event) => { if (!wrapper.contains(event.target)) picker.hidden = true; });
    };
    const fetchChat = (matchId) => fetch(`${baseUrl}/app/partidos/${Number(matchId)}/chat`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then((response) => response.ok ? response.json() : null);
    const refreshInlineChat = (matchId) => fetchChat(matchId).then((data) => { const box = document.querySelector('.match-chat-messages'); if (box && data && Array.isArray(data.messages)) box.innerHTML = formatChatMessages(data.messages) || '<p class="booking-muted">Todavía no hay mensajes.</p>'; }).catch(() => {});
    const openChatBubble = (matchId, notification = null) => {
        if (String(matchId) === String(currentMatch)) return refreshInlineChat(matchId);
        let bubble = document.querySelector(`[data-player-chat-bubble][data-match-id="${Number(matchId)}"]`);
        if (!bubble) {
            bubble = document.createElement('section'); bubble.className = 'player-chat-bubble is-collapsed'; bubble.dataset.playerChatBubble = 'true'; bubble.dataset.unread = '0';
            bubble.innerHTML = '<header role="button" tabindex="0" aria-expanded="false"><span class="player-chat-bubble-icon"><i class="fa-regular fa-comments" aria-hidden="true"></i></span><span><strong>Chat del partido</strong><small class="player-chat-match-info"></small></span><span class="chat-unread-badge chat-unread-badge-top" hidden>0</span><i class="fa-solid fa-chevron-down player-chat-collapse-icon" aria-hidden="true"></i></header><div class="player-chat-preview" hidden><strong></strong><span></span></div><div class="player-chat-pop-messages"></div><form><textarea rows="2" maxlength="1000" placeholder="Escribí un mensaje..."></textarea><div class="chat-emoji-picker-wrap" data-emoji-picker-wrap><button class="chat-emoji-toggle" type="button" data-emoji-toggle aria-label="Elegir emoji" title="Elegir emoji"><i class="fa-regular fa-face-smile" aria-hidden="true"></i></button><div class="chat-emoji-picker" data-emoji-picker hidden></div></div><button class="chat-send-button" type="submit" aria-label="Enviar mensaje" title="Enviar mensaje"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i></button></form>';
            document.body.appendChild(bubble);
            const bubbleHeader = bubble.querySelector('header');
            const toggleBubble = () => { const collapsed = bubble.classList.toggle('is-collapsed'); bubbleHeader.setAttribute('aria-expanded', collapsed ? 'false' : 'true'); if (!collapsed) { document.querySelectorAll('[data-player-chat-bubble]').forEach((otherBubble) => { otherBubble.classList.remove('is-active'); otherBubble.querySelector('.player-chat-preview')?.setAttribute('hidden', ''); }); bubble.classList.add('is-active'); bubble.dataset.unread = '0'; bubble.querySelectorAll('.chat-unread-badge').forEach((badge) => { badge.hidden = true; badge.textContent = '0'; }); bubble.querySelector('.player-chat-preview')?.setAttribute('hidden', ''); } else { bubble.classList.remove('is-active'); } };
            bubbleHeader.addEventListener('click', toggleBubble);
            bubbleHeader.addEventListener('keydown', (event) => { if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); toggleBubble(); } });
            bindEmojiPicker(bubble.querySelector('form'));
        }
        bubble.dataset.matchId = String(matchId);
        if (notification) {
            const unread = Math.min(99, (Number(bubble.dataset.unread) || 0) + 1);
            bubble.dataset.unread = String(unread);
            bubble.querySelectorAll('.chat-unread-badge').forEach((badge) => { badge.hidden = false; badge.textContent = unread > 99 ? '99+' : String(unread); });
            const preview = bubble.querySelector('.player-chat-preview');
            if (preview) { preview.querySelector('strong').textContent = notification.title || 'Nuevo mensaje'; preview.querySelector('span').textContent = notification.message || ''; preview.hidden = false; window.clearTimeout(bubble.previewTimer); bubble.previewTimer = window.setTimeout(() => { preview.hidden = true; }, 5200); }
        }
        const bubbleIndex = Array.from(document.querySelectorAll('[data-player-chat-bubble]')).indexOf(bubble);
        bubble.style.bottom = `${(window.innerWidth <= 760 ? 86 : 28) + (bubbleIndex * 72)}px`;
        const form = bubble.querySelector('form');
        const textarea = bubble.querySelector('textarea');
        const messagesBox = bubble.querySelector('.player-chat-pop-messages');
        if (messagesBox && !messagesBox.dataset.scrollBound) {
            messagesBox.dataset.scrollBound = 'true';
            new MutationObserver(() => { messagesBox.scrollTop = messagesBox.scrollHeight; }).observe(messagesBox, { childList: true });
        }
        fetchChat(matchId).then((data) => { if (data && data.match) { const title = bubble.querySelector('header strong'); const info = bubble.querySelector('.player-chat-match-info'); const matchDate = new Date(`${data.match.date}T${data.match.time_from}`).toLocaleDateString('es-AR'); const matchInfo = `${matchDate} · ${String(data.match.time_from).slice(0, 5)} a ${String(data.match.time_until).slice(0, 5)}`; if (title) title.textContent = `${data.match.service_name} · Chat`; if (info) info.textContent = matchInfo; bubble.dataset.chatTooltip = `${data.match.service_name} · ${matchInfo}`; bubble.setAttribute('title', bubble.dataset.chatTooltip); } if (data && Array.isArray(data.messages)) bubble.querySelector('.player-chat-pop-messages').innerHTML = formatChatMessages(data.messages) || '<p class="player-chat-pop-empty">Todavía no hay mensajes.</p>'; }).catch(() => {});
        if (!form.dataset.bound) {
            form.dataset.bound = 'true';
            textarea.addEventListener('keydown', (event) => { if (event.key === 'Enter' && !event.shiftKey && window.matchMedia('(min-width: 601px)').matches) { event.preventDefault(); form.requestSubmit(); } });
            form.addEventListener('submit', (event) => {
                event.preventDefault(); const currentId = Number(bubble.dataset.matchId); const message = textarea.value.trim(); if (!currentId || !message) return;
                const payload = new FormData(); payload.append(csrfName, csrfToken); payload.append('message', message); const submit = form.querySelector('button'); submit.disabled = true;
                fetch(`${baseUrl}/app/partidos/${currentId}/chat`, { method: 'POST', body: payload, headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }, credentials: 'same-origin' }).then((response) => response.json()).then((result) => { if (result.csrfToken) { csrfToken = result.csrfToken; document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', csrfToken); document.querySelectorAll(`[name="${csrfName}"]`).forEach((field) => { field.value = csrfToken; }); } if (result.ok) { textarea.value = ''; return fetchChat(currentId); } throw new Error(result.message || 'No se pudo enviar el mensaje.'); }).then((data) => { if (data) bubble.querySelector('.player-chat-pop-messages').innerHTML = formatChatMessages(data.messages); }).catch(() => {}).finally(() => { submit.disabled = false; });
            });
        }
    };

    document.querySelectorAll('.match-chat-form').forEach(bindEmojiPicker);

    const close = () => {
        if (!dropdown || !toggle) return;
        dropdown.hidden = true;
        toggle.setAttribute('aria-expanded', 'false');
    };

    if (toggle && dropdown) {
        toggle.addEventListener('click', function (event) {
            event.stopPropagation();
            dropdown.hidden = !dropdown.hidden;
            toggle.setAttribute('aria-expanded', dropdown.hidden ? 'false' : 'true');
        });
        document.addEventListener('click', function (event) {
            if (!menu.contains(event.target)) close();
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') close();
        });
    }

    const unlockAudio = () => {
        if (audioUnlocked || (!window.AudioContext && !window.webkitAudioContext)) return;
        const AudioCtor = window.AudioContext || window.webkitAudioContext;
        audioContext = audioContext || new AudioCtor();
        if (audioContext.state === 'suspended') audioContext.resume();
        audioUnlocked = true;
        updateSoundToggle();
    };
    document.addEventListener('pointerdown', unlockAudio, { once: true, passive: true });
    document.addEventListener('keydown', unlockAudio, { once: true });

    const updateSoundToggle = () => {
        if (!soundToggle) return;
        soundToggle.innerHTML = audioUnlocked
            ? '<i class="fa-solid fa-volume-high" aria-hidden="true"></i> Sonidos activados'
            : '<i class="fa-solid fa-volume-xmark" aria-hidden="true"></i> Activar sonidos';
        soundToggle.setAttribute('aria-pressed', audioUnlocked ? 'true' : 'false');
    };
    updateSoundToggle();
    window.playPlayerChatSound = () => {
        unlockAudio();
        if (!audioContext) return;
        const oscillator = audioContext.createOscillator();
        const gain = audioContext.createGain();
        const now = audioContext.currentTime;
        oscillator.type = 'sine';
        oscillator.frequency.setValueAtTime(680, now);
        gain.gain.setValueAtTime(.0001, now);
        gain.gain.exponentialRampToValueAtTime(.12, now + .01);
        gain.gain.exponentialRampToValueAtTime(.0001, now + .18);
        oscillator.connect(gain).connect(audioContext.destination);
        oscillator.start(now);
        oscillator.stop(now + .2);
    };
    if (soundToggle) {
        soundToggle.addEventListener('click', function (event) {
            event.stopPropagation();
            unlockAudio();
            if (audioContext) {
                const oscillator = audioContext.createOscillator();
                const gain = audioContext.createGain();
                const now = audioContext.currentTime;
                oscillator.frequency.value = 660;
                gain.gain.setValueAtTime(.0001, now);
                gain.gain.exponentialRampToValueAtTime(.08, now + .01);
                gain.gain.exponentialRampToValueAtTime(.0001, now + .16);
                oscillator.connect(gain).connect(audioContext.destination);
                oscillator.start(now);
                oscillator.stop(now + .18);
            }
        });
    }

    const playTone = (notification) => {
        if (!audioUnlocked || !audioContext) return;
        const message = `${notification.title || ''} ${notification.message || ''}`.toLowerCase();
        const now = audioContext.currentTime;
        if (message.includes('pádel') || message.includes('padel')) {
            const oscillator = audioContext.createOscillator();
            const gain = audioContext.createGain();
            oscillator.type = 'triangle';
            oscillator.frequency.setValueAtTime(720, now);
            oscillator.frequency.exponentialRampToValueAtTime(260, now + .12);
            gain.gain.setValueAtTime(.0001, now);
            gain.gain.exponentialRampToValueAtTime(.16, now + .008);
            gain.gain.exponentialRampToValueAtTime(.0001, now + .18);
            oscillator.connect(gain).connect(audioContext.destination);
            oscillator.start(now);
            oscillator.stop(now + .2);
            return;
        }
        const isFootball = message.includes('fútbol') || message.includes('futbol');
        if (isFootball) {
            const notes = [392, 523, 659, 784];
            notes.forEach((frequency, index) => {
                const oscillator = audioContext.createOscillator();
                const gain = audioContext.createGain();
                const start = now + index * .105;
                oscillator.type = index === 0 ? 'sawtooth' : 'triangle';
                oscillator.frequency.setValueAtTime(frequency, start);
                gain.gain.setValueAtTime(.0001, start);
                gain.gain.exponentialRampToValueAtTime(index === 0 ? .18 : .22, start + .018);
                gain.gain.exponentialRampToValueAtTime(.0001, start + .42);
                oscillator.connect(gain).connect(audioContext.destination);
                oscillator.start(start);
                oscillator.stop(start + .45);
            });
            return;
        }
        const oscillator = audioContext.createOscillator();
        const gain = audioContext.createGain();
        oscillator.type = 'sine';
        oscillator.frequency.setValueAtTime(520, now);
        gain.gain.setValueAtTime(.0001, now);
        gain.gain.exponentialRampToValueAtTime(.12, now + .02);
        gain.gain.exponentialRampToValueAtTime(.0001, now + .32);
        oscillator.connect(gain).connect(audioContext.destination);
        oscillator.start(now);
        oscillator.stop(now + .35);
    };

    const addNotification = (notification) => {
        if (!dropdown || !notification || !notification.id) return;
        const empty = dropdown.querySelector('.notification-empty');
        if (empty) empty.remove();
        let list = dropdown.querySelector('.notification-list');
        if (!list) { list = document.createElement('div'); list.className = 'notification-list'; dropdown.appendChild(list); }
        const link = document.createElement('a');
        link.className = 'notification-item is-unread';
        link.href = `${window.location.origin}/app/notificaciones/leer/${Number(notification.id)}`;
        link.innerHTML = '<span class="notification-item-icon"><i class="fa-solid fa-bell" aria-hidden="true"></i></span><span class="notification-item-content"><strong></strong><span></span><small></small></span>';
        link.querySelector('strong').textContent = notification.title || 'Nueva notificación';
        link.querySelector('.notification-item-content span').textContent = notification.message || '';
        link.querySelector('small').textContent = new Date(String(notification.created_at).replace(' ', 'T')).toLocaleString('es-AR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
        list.prepend(link);
        const headerCount = dropdown.querySelector('.notification-dropdown-head span');
        if (headerCount) headerCount.textContent = 'Nuevas notificaciones';
        if (toggle) {
            let badge = toggle.querySelector('.notification-badge');
            if (!badge) { badge = document.createElement('span'); badge.className = 'notification-badge'; toggle.appendChild(badge); }
            const current = Number(badge.textContent.replace('+', '')) || 0;
            badge.textContent = current + 1 > 99 ? '99+' : String(current + 1);
        }
    };

    const showToast = (notification) => {
        if (!toast) return;
        toast.innerHTML = '<i class="fa-solid fa-bell" aria-hidden="true"></i><span><strong></strong><small></small></span>';
        toast.querySelector('strong').textContent = notification.title || 'Nueva notificación';
        toast.querySelector('small').textContent = notification.message || '';
        toast.hidden = false;
        window.clearTimeout(showToast.timer);
        showToast.timer = window.setTimeout(() => { toast.hidden = true; }, 5200);
    };

    const poll = () => {
        fetch(`${endpoint}?desde=${lastId}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then((response) => response.ok ? response.json() : null)
            .then((data) => {
                if (!data || !Array.isArray(data.notifications)) return;
                data.notifications.forEach((notification) => {
                    lastId = Math.max(lastId, Number(notification.id) || 0);
                    addNotification(notification); if (notification.type !== 'match_chat') { showToast(notification); playTone(notification); }
                    if (notification.type === 'match_chat') {
                        const matchId = (String(notification.url || '').match(/partidos\/detalle\/(\d+)/) || [])[1];
                        window.playPlayerChatSound?.();
                        if (matchId) openChatBubble(matchId, notification);
                    }
                });
            }).catch(() => {});
    };
    window.setInterval(poll, 12000);
}());
