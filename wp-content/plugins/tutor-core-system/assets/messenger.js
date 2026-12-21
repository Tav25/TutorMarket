(() => {
    'use strict';
    const configNode = document.querySelector('[data-mv-message-config]');
    if (!configNode) return;
    let config;
    try { config = JSON.parse(configNode.dataset.mvMessageConfig); } catch { return; }
    const root = document.querySelector('[data-mv-messenger]');
    const badges = [...document.querySelectorAll('[data-mv-unread]')];
    const setBadge = number => badges.forEach(b => {
        b.hidden = !(number > 0);
        b.textContent = number > 99 ? '99+' : String(number);
        b.setAttribute('aria-label', 'Непрочитанных сообщений: ' + number);
    });
    let expired = false;
    const api = async (action, data = {}) => {
        const response = await fetch(config.url, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: {'Content-Type':'application/json', 'X-WP-Nonce':config.nonce},
            body: JSON.stringify({action,...data})
        });
        let result;
        try { result = await response.json(); } catch { throw new Error('Сервер не ответил. Повторите позже.'); }
        if (!response.ok) {
            if (response.status === 401 || response.status === 403) {
                expired = true;
                throw new Error('Сессия истекла. Обновите страницу.');
            }
            throw new Error(typeof result.message === 'string' ? result.message : 'Сообщения временно недоступны.');
        }
        return result;
    };
    if (!root) {
        let busy = false;
        const check = async () => {
            if (busy || document.hidden || expired) return;
            busy = true;
            try { setBadge((await api('unread')).unread); } catch { /* Do not disturb other cabinet features. */ }
            finally { busy = false; }
        };
        check();
        setInterval(check, 30000);
        document.addEventListener('visibilitychange', check);
        return;
    }
    const find = name => root.querySelector('[data-' + name + ']');
    const list = find('msg-list'), listStatus = find('list-status'), moreButton = find('msg-more');
    const thread = find('msg-thread'), personNode = find('msg-person'), history = find('msg-history');
    const items = find('msg-items'), empty = find('msg-empty'), olderButton = find('msg-older');
    const status = find('msg-status'), form = find('msg-form'), input = form.querySelector('textarea');
    const sendButton = form.querySelector('button'), back = find('msg-back');
    const dialogs = new Map(), messages = new Map(), drafts = new Map(), pendingKeys = new Map();
    let peer = 0, generation = 0, listCursor = 0, listBusy = false, threadBusy = false, sending = false;
    let lastList = 0, lastMarked = 0, marking = false, readThrough = 0, canSend = false, canLoadOlder = false;
    let loadedThread = false, paginated = false;
    let currentPerson = null, listSignature = '', messageSignature = '';
    const make = (tag, cls, text) => {
        const el = document.createElement(tag);
        if (cls) el.className = cls;
        if (text !== undefined) el.textContent = text;
        return el;
    };
    const timeLabel = value => {
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? '' : date.toLocaleTimeString('ru-RU',{hour:'2-digit',minute:'2-digit'});
    };
    const dateLabel = value => {
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString('ru-RU',{day:'numeric',month:'long',year:'numeric'});
    };
    const avatar = p => {
        const el = make('span','mv-msg-avatar', (p.name || '?').trim().slice(0,1).toUpperCase());
        el.setAttribute('aria-hidden','true');
        if (p.photo && p.photo.startsWith('/') && !p.photo.startsWith('//')) {
            const img = make('img'); img.src = p.photo; img.alt = '';
            img.addEventListener('error', () => img.remove()); el.append(img);
        }
        return el;
    };
    const nearBottom = () => history.scrollHeight - history.scrollTop - history.clientHeight < 60;
    const visibleThread = () => !document.hidden && peer > 0 && root.classList.contains('mv-msg-open') && thread.getClientRects().length > 0;
    const sortedMessages = () => [...messages.values()].sort((a,b) => a.id-b.id);
    const latest = () => { let max = 0; for (const id of messages.keys()) max = Math.max(max,id); return max; };
    const renderList = () => {
        const data = [...dialogs.values()].sort((a,b) => b.last_id-a.last_id);
        const signature = JSON.stringify([peer,data]);
        if (signature === listSignature) return;
        listSignature = signature;
        const focusedPeer = document.activeElement?.dataset?.peer;
        list.replaceChildren();
        if (!data.length) list.append(make('p','mv-msg-list-empty','Диалогов пока нет. Откройте анкету преподавателя или своё занятие.'));
        data.forEach(p => {
            const btn = make('button','mv-msg-dialog');
            btn.type = 'button'; btn.dataset.peer = String(p.id);
            btn.setAttribute('aria-current',p.id === peer ? 'true' : 'false');
            const main = make('div','mv-msg-dialog-main');
            const line = make('div','mv-msg-dialog-title');
            line.append(make('strong','',p.name),make('time','',timeLabel(p.created_at)));
            const snippet = make('div','mv-msg-dialog-preview');
            snippet.append(make('span','',(p.mine?'Вы: ':'') + p.preview));
            if (p.unread) snippet.append(make('span','mv-msg-count',p.unread > 99?'99+':String(p.unread)));
            main.append(line,snippet);
            btn.append(avatar(p),main);
            btn.addEventListener('click',() => open(p.id));
            list.append(btn);
        });
        if (focusedPeer) [...list.querySelectorAll('button[data-peer]')].find(b => b.dataset.peer === focusedPeer)?.focus({preventScroll:true});
    };
    const loadList = async (older = false) => {
        if (listBusy || expired || (older && !listCursor)) return;
        listBusy = true; moreButton.disabled = true;
        try {
            const data = await api('list', {before:older?listCursor:0});
            if (!older) {
                // Keep paginated older dialogs, replacing the latest window with fresh data.
                const ids = new Set(data.dialogs.map(d => d.id));
                const cutoff = data.dialogs.at(-1)?.last_id || 0;
                for (const [k,v] of dialogs) if (!ids.has(k) && (v.last_id >= cutoff || !data.next)) dialogs.delete(k);
            }
            data.dialogs.forEach(d => dialogs.set(d.id,d));
            if (older) paginated = true;
            if (older || !paginated) listCursor = data.next;
            if (!older && !data.next) { listCursor = 0; paginated = false; }
            moreButton.hidden = !listCursor; setBadge(data.unread); renderList();
            listStatus.textContent = ''; lastList = Date.now();
        } catch (e) { listStatus.textContent = e.message; }
        finally { listBusy = false; moreButton.disabled = false; }
    };
    const renderPerson = p => {
        if (currentPerson && JSON.stringify(currentPerson) === JSON.stringify(p)) return;
        currentPerson = p;
        const info = make('div','mv-msg-person-info');
        info.append(make('strong','',p.name),make('small','',p.role === 'tutor'?'Преподаватель':'Ученик'));
        personNode.replaceChildren(avatar(p),info);
    };
    const renderMessages = (mode = 'auto') => {
        const data = sortedMessages();
        const signature = JSON.stringify([data,readThrough]);
        if (signature === messageSignature) return;
        messageSignature = signature;
        const atBottom = nearBottom(), height = history.scrollHeight, top = history.scrollTop;
        items.replaceChildren();
        let day = '';
        for (const m of data) {
            const nextDay = dateLabel(m.created_at);
            if (nextDay !== day) { day = nextDay; items.append(make('div','mv-msg-day',day)); }
            const bubble = make('div','mv-msg-bubble'+(m.mine?' is-mine':''));
            const body = make('div','mv-msg-body',m.body);
            const meta = make('div','mv-msg-meta',timeLabel(m.created_at));
            if (m.mine) {
                const seen = m.read || m.id <= readThrough;
                const mark = make('span','mv-msg-receipt',seen?'✓✓':'✓');
                mark.title = seen?'Прочитано':'Отправлено'; mark.setAttribute('aria-label',mark.title);
                meta.append(mark);
            }
            bubble.append(body,meta); items.append(bubble);
        }
        empty.hidden = data.length > 0;
        empty.textContent = 'Начните переписку с первым сообщением.';
        if (mode === 'older') history.scrollTop = top + history.scrollHeight - height;
        else if (mode === 'bottom' || atBottom) history.scrollTop = history.scrollHeight;
    };
    const markRead = async () => {
        if (marking || !visibleThread() || !nearBottom() || expired) return;
        const through = latest();
        if (!through || through <= lastMarked) return;
        const id = peer, g = generation; marking = true;
        try {
            const data = await api('read',{peer:id,through});
            if (g === generation) {
                lastMarked = through; setBadge(data.unread);
                if (dialogs.has(id)) { dialogs.get(id).unread = 0; renderList(); }
            }
        } catch { /* Retry on the next poll. */ }
        finally { marking = false; }
    };
    const loadThread = async (mode = 'poll') => {
        if (!peer || expired || (threadBusy && mode !== 'initial')) return;
        const id = peer, g = generation;
        threadBusy = true; olderButton.disabled = true;
        try {
            if (!loadedThread && mode === 'poll') mode = 'initial';
            const data = await api('thread',{peer:id,
                ...(mode === 'older' ? {before:sortedMessages()[0]?.id || 0} : mode === 'poll' ? {after:latest()} : {})});
            if (g !== generation) return;
            loadedThread = true; renderPerson(data.person); canSend = data.can_send; form.hidden = !canSend;
            data.messages.forEach(m => messages.set(m.id,m)); readThrough = data.read_through;
            if (mode === 'initial' || mode === 'older') canLoadOlder = data.more;
            olderButton.hidden = !canLoadOlder;
            renderMessages(mode === 'initial'?'bottom':mode === 'older'?'older':'auto');
            if (!canSend) status.textContent = 'Отправка этому пользователю сейчас недоступна.';
            else if (!pendingKeys.has(id)) status.textContent = '';
            markRead();
        } catch (e) {
            if (g === generation) status.textContent = e.message;
        } finally {
            if (g === generation) {threadBusy = false; olderButton.disabled = false;}
        }
    };
    function open(id) {
        if (sending || !id) return;
        if (peer === id) { root.classList.add('mv-msg-open'); markRead(); return; }
        if (peer) drafts.set(peer,input.value);
        generation++; peer = id; messages.clear(); lastMarked = 0; readThrough = 0;
        currentPerson = null; loadedThread = false; canSend = false; canLoadOlder = false; messageSignature = '';
        root.classList.add('mv-msg-open');
        personNode.textContent = 'Загрузка диалога…'; items.replaceChildren(); empty.hidden = false;
        empty.textContent = 'Загружаем сообщения…'; status.textContent = ''; form.hidden = true; olderButton.hidden = true;
        input.value = drafts.get(peer) || ''; renderList();
        const url = new URL(location.href); url.searchParams.set('peer',String(id)); window.history.replaceState(null,'',url);
        loadThread('initial');
    }
    back.addEventListener('click',() => {
        if (sending) return;
        root.classList.remove('mv-msg-open');
    });
    olderButton.addEventListener('click',() => loadThread('older'));
    moreButton.addEventListener('click',() => loadList(true));
    history.addEventListener('scroll', markRead, {passive:true});
    input.addEventListener('keydown',e => {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {e.preventDefault(); form.requestSubmit();}
    });
    form.addEventListener('submit',async e => {
        e.preventDefault();
        const body = input.value.trim(), id = peer;
        if (!body || sending || !canSend || expired) return;
        let pending = pendingKeys.get(id);
        if (!pending || pending.body !== body) {
            const bytes = crypto.getRandomValues(new Uint8Array(16));
            pending = {body,key:Array.from(bytes,b=>b.toString(16).padStart(2,'0')).join('')};
            pendingKeys.set(id,pending);
        }
        sending = true; sendButton.disabled = true; input.readOnly = true; status.textContent = 'Отправляем…';
        try {
            await api('send',{peer:id,body,key:pending.key});
            input.value = ''; drafts.delete(id); pendingKeys.delete(id);
            status.textContent = '';
            // Keep the previous cursor so concurrent incoming messages cannot be skipped.
            await loadThread('poll'); history.scrollTop = history.scrollHeight;
            await loadList();
        } catch (error) {status.textContent = error.message + ' Текст сохранён в поле ввода.';}
        finally {sending = false; sendButton.disabled = false; input.readOnly = false; if (visibleThread()) input.focus();}
    });
    let ticking = false;
    const tick = async () => {
        if (ticking || document.hidden || expired) return;
        ticking = true;
        try {
            if (peer && visibleThread() && !sending) await loadThread('poll');
            if (Date.now()-lastList >= 15000) await loadList();
            await markRead();
        } finally {ticking = false;}
    };
    loadList();
    const initial = Number(root.dataset.peer);
    if (initial > 0) open(initial);
    setInterval(tick,5000);
    document.addEventListener('visibilitychange', tick);
})();
