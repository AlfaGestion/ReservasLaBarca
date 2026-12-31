(function () {
    const page = document.body;
    if (! page || page.dataset.playerNotifications !== 'true') return;

    const menu = document.querySelector('[data-notification-menu]');
    const toggle = menu?.querySelector('[data-notification-toggle]');
    const dropdown = menu?.querySelector('[data-notification-dropdown]');
    const soundToggle = menu?.querySelector('[data-notification-sound-toggle]');
    const toast = document.querySelector('[data-notification-toast]');
    const baseUrl = page.dataset.playerBaseUrl || window.location.origin;
    const endpoint = `${baseUrl}/app/notificaciones/nuevas`;
    let lastId = Number(page.dataset.notificationLastId || 0);
    let audioContext = null;
    let audioUnlocked = false;
    const seenNotifications = new Set();
    const seenStorageKey = `la-barca-player-notifications-seen-${Number(page.dataset.playerId || 0)}`;
    const wasSeenInAnotherTab = (id) => { try { return JSON.parse(localStorage.getItem(seenStorageKey) || '[]').includes(Number(id)); } catch (error) { return false; } };
    const markSeenInAllTabs = (id) => { try { const ids = JSON.parse(localStorage.getItem(seenStorageKey) || '[]').filter((value) => Number(value) > 0); ids.push(Number(id)); localStorage.setItem(seenStorageKey, JSON.stringify(ids.slice(-100))); } catch (error) { /* El contador real se mantiene en el servidor. */ } };

    const dateLabel = (value) => {
        const date = new Date(String(value || '').replace(' ', 'T'));
        return Number.isNaN(date.getTime()) ? '' : date.toLocaleString('es-AR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
    };
    const setUnreadBadge = (count) => {
        if (! toggle) return;
        let badge = toggle.querySelector('.notification-badge');
        if (Number(count) > 0 && ! badge) { badge = document.createElement('span'); badge.className = 'notification-badge'; toggle.appendChild(badge); }
        if (! badge) return;
        badge.textContent = Number(count) > 99 ? '99+' : String(Math.max(0, Number(count) || 0));
        badge.hidden = Number(count) <= 0;
    };
    const addNotification = (notification) => {
        if (! dropdown || ! notification?.id || dropdown.querySelector(`[data-notification-id="${Number(notification.id)}"]`)) return;
        const empty = dropdown.querySelector('.notification-empty');
        empty?.remove();
        let list = dropdown.querySelector('.notification-list');
        if (! list) { list = document.createElement('div'); list.className = 'notification-list'; dropdown.appendChild(list); }
        const link = document.createElement('a');
        link.className = 'notification-item is-unread';
        link.dataset.notificationId = String(notification.id);
        link.href = `${baseUrl}/app/notificaciones/leer/${Number(notification.id)}`;
        link.innerHTML = '<span class="notification-item-icon"><i class="fa-solid fa-bell" aria-hidden="true"></i></span><span class="notification-item-content"><strong></strong><span></span><small></small></span>';
        link.querySelector('strong').textContent = notification.title || 'Nueva notificación';
        link.querySelector('.notification-item-content span').textContent = notification.message || '';
        link.querySelector('small').textContent = dateLabel(notification.created_at);
        list.prepend(link);
    };
    const showToast = (notification) => {
        if (! toast) return;
        toast.innerHTML = '<i class="fa-solid fa-bell" aria-hidden="true"></i><span><strong></strong><small></small></span>';
        toast.querySelector('strong').textContent = notification.title || 'Nueva notificación';
        toast.querySelector('small').textContent = notification.message || '';
        toast.hidden = false;
        window.clearTimeout(showToast.timer);
        showToast.timer = window.setTimeout(() => { toast.hidden = true; }, 5200);
    };
    const unlockAudio = () => {
        if (audioUnlocked || (! window.AudioContext && ! window.webkitAudioContext)) return;
        const AudioCtor = window.AudioContext || window.webkitAudioContext;
        audioContext = audioContext || new AudioCtor();
        if (audioContext.state === 'suspended') audioContext.resume();
        audioUnlocked = true;
        if (soundToggle) { soundToggle.innerHTML = '<i class="fa-solid fa-volume-high" aria-hidden="true"></i> Sonidos activados'; soundToggle.setAttribute('aria-pressed', 'true'); }
    };
    const playTone = (frequency = 620) => {
        if (! audioUnlocked || ! audioContext) return;
        const oscillator = audioContext.createOscillator();
        const gain = audioContext.createGain();
        const now = audioContext.currentTime;
        oscillator.type = 'sine'; oscillator.frequency.setValueAtTime(frequency, now);
        gain.gain.setValueAtTime(.0001, now); gain.gain.exponentialRampToValueAtTime(.12, now + .02); gain.gain.exponentialRampToValueAtTime(.0001, now + .28);
        oscillator.connect(gain).connect(audioContext.destination); oscillator.start(now); oscillator.stop(now + .3);
    };
    window.playPlayerChatSound = () => { unlockAudio(); playTone(680); };
    document.addEventListener('pointerdown', unlockAudio, { once: true, passive: true });
    document.addEventListener('keydown', unlockAudio, { once: true });
    soundToggle?.addEventListener('click', (event) => { event.stopPropagation(); unlockAudio(); playTone(); });

    toggle?.addEventListener('click', (event) => {
        event.stopPropagation();
        if (! dropdown) return;
        dropdown.hidden = ! dropdown.hidden;
        toggle.setAttribute('aria-expanded', dropdown.hidden ? 'false' : 'true');
    });
    document.addEventListener('click', (event) => { if (menu && ! menu.contains(event.target)) { dropdown?.setAttribute('hidden', ''); toggle?.setAttribute('aria-expanded', 'false'); } });
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape') { dropdown?.setAttribute('hidden', ''); toggle?.setAttribute('aria-expanded', 'false'); } });

    const poll = async () => {
        try {
            const response = await fetch(`${endpoint}?desde=${lastId}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
            if (! response.ok) return;
            const data = await response.json();
            if (Array.isArray(data.notifications)) data.notifications.forEach((notification) => {
                lastId = Math.max(lastId, Number(notification.id) || 0);
                if (seenNotifications.has(Number(notification.id)) || wasSeenInAnotherTab(notification.id)) return;
                seenNotifications.add(Number(notification.id));
                markSeenInAllTabs(notification.id);
                addNotification(notification);
                if (notification.type === 'match_chat') {
                    window.LaBarcaChat?.handleNotification(notification);
                    window.playPlayerChatSound?.();
                } else { showToast(notification); playTone(); }
            });
            if (typeof data.unread !== 'undefined') setUnreadBadge(data.unread);
        } catch (error) { /* Se reintenta en el próximo ciclo sin interrumpir la navegación. */ }
    };
    setInterval(() => { if (! document.hidden) poll(); }, 12000);
}());
