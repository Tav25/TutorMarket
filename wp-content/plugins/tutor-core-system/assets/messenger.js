(() => {
    'use strict';
    const configNode = document.querySelector('[data-mv-message-config]');
    if (!configNode) return;
    let config;
    try { config = JSON.parse(configNode.dataset.mvMessageConfig); } catch { return; }
    const root = document.querySelector('[data-mv-messenger]');
    const badges = [...document.querySelectorAll('[data-mv-unread]')];
    let previousUnread = 0;
    const setBadge = number => {
        if (!Number.isSafeInteger(number) || number < 0) return;
        const increased = number > previousUnread;
        previousUnread = number;
        badges.forEach(b => {
            const active = number > 0;
            b.hidden = !active;
            b.textContent = number > 99 ? '99+' : String(number);
            b.setAttribute('aria-label', 'Непрочитанных сообщений: ' + number);
            b.closest('a')?.classList.toggle('mv-msg-has-unread',active);
            if (!active || increased) b.classList.remove('mv-msg-pulse');
            if (increased) {
                void b.offsetWidth; // restart even when another message arrives during the animation
                b.classList.add('mv-msg-pulse');
            }
        });
    };
    badges.forEach(b => b.addEventListener('animationend',e=>{
        if(e.animationName==='mv-msg-notify') b.classList.remove('mv-msg-pulse');
    }));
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
    const search=find('msg-search'), student=root.dataset.role==='student';
    const thread = find('msg-thread'), personNode = find('msg-person'), history = find('msg-history');
    const items = find('msg-items'), empty = find('msg-empty'), olderButton = find('msg-older');
    const status = find('msg-status'), form = find('msg-form'), input = form.querySelector('textarea');
    const sendButton = form.querySelector('button'), back = find('msg-back');
    const dialogs = new Map(), messages = new Map(), drafts = new Map(), pendingKeys = new Map();
    let peer = 0, generation = 0, listCursor = 0, listBusy = false, threadBusy = false, sending = false;
    let lastList = 0, lastMarked = 0, marking = false, readThrough = 0, canSend = false, canLoadOlder = false;
    let loadedThread = false, loadedPages=1, searchRevision=0, listRefreshQueued=false, historyCursor=null;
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
        if (safePath(p.photo) && p.portrait && Number.isFinite(p.portrait.x) && Number.isFinite(p.portrait.y)) {
            el.textContent='';el.style.backgroundImage='url('+JSON.stringify(p.photo)+')';el.style.backgroundSize='400% 300%';el.style.backgroundPosition=p.portrait.x+'% '+p.portrait.y+'%';
        } else if (safePath(p.photo)) {
            const img = make('img'); img.src = p.photo; img.alt = '';
            img.addEventListener('error', () => img.remove()); el.append(img);
        }
        return el;
    };
    const nearBottom = () => history.scrollHeight - history.scrollTop - history.clientHeight < 60;
    const visibleThread = () => !document.hidden && peer > 0 && root.classList.contains('mv-msg-open') && thread.getClientRects().length > 0;
    const sortedMessages = () => [...messages.values()].sort((a,b) => a.created_at.localeCompare(b.created_at) || a.kind-b.kind || a.id-b.id);
    const latest = () => { let max = 0; for (const m of messages.values()) if (!m.event) max = Math.max(max,m.id); return max; };
    const groupLabels = {unread:'Непрочитанные',dialog:'Диалоги',contact:'Мои ученики'};
    const groupOrder = ['unread','dialog','contact'];
    const safePath = url => typeof url==='string' && url.startsWith('/') && !url.startsWith('//') && !url.includes('\\');
    const profileLink = p => {
        if (!safePath(p.profile_url)) return null;
        const link=make('a','mv-msg-profile','Анкета ↗');link.href=p.profile_url;
        link.target='_blank';link.rel='noopener noreferrer';link.setAttribute('aria-label','Открыть анкету: '+p.name);
        return link;
    };
    const renderList = () => {
        const recentFirst = (a,b) => String(b.created_at).localeCompare(String(a.created_at));
        const data = [...dialogs.values()].filter(p=>!student||p.group!=='catalog').sort((a,b) => student
            ? recentFirst(a,b) || a.id-b.id
            : groupOrder.indexOf(a.group)-groupOrder.indexOf(b.group) || recentFirst(a,b) || b.last_id-a.last_id || a.id-b.id);
        const signature = JSON.stringify([peer,data,search.value]);
        if (signature === listSignature) return;
        listSignature = signature;
        const focusedPeer = document.activeElement?.dataset?.peer;
        list.replaceChildren();
        if (!data.length) list.append(make('p','mv-msg-list-empty',search.value.trim()?'Ничего не найдено.':student?'Преподаватели появятся после первого сообщения, записи на занятие или покупки абонемента.':'Ученики появятся после сообщения, записи на занятие или покупки абонемента.'));
        let group='';
        data.forEach(p => {
            if (!student && group!==p.group) {group=p.group;list.append(make('h3','mv-msg-group',groupLabels[group]||'Контакты'));}
            const entry=make('div','mv-msg-entry');
            const btn = make('button','mv-msg-dialog');
            btn.type = 'button'; btn.dataset.peer = String(p.id);
            btn.setAttribute('aria-current',p.id === peer ? 'true' : 'false');
            const main = make('div','mv-msg-dialog-main');
            const line = make('div','mv-msg-dialog-title');
            line.append(make('strong','',p.name));
            if (p.created_at) line.append(make('time','',student && dateLabel(p.created_at)!==dateLabel(new Date().toISOString())?shortDateLabel(p.created_at):timeLabel(p.created_at)));
            const snippet = make('div','mv-msg-dialog-preview');
            const languages = (p.languages||[]).join(' · ');
            if (languages) main.append(line,make('div','mv-msg-language',languages));else main.append(line);
            if (p.preview || p.unread) {
                snippet.append(make('span','',(p.mine?'Вы: ':'') + (p.preview||'')));
                if (p.unread) snippet.append(make('span','mv-msg-count',p.unread > 99?'99+':String(p.unread)));
                main.append(snippet);
            }
            btn.append(avatar(p),main);
            btn.addEventListener('click',() => open(p.id));
            entry.append(btn);
            const link=profileLink(p);if(link)entry.append(link);
            list.append(entry);
        });
        if (focusedPeer) [...list.querySelectorAll('button[data-peer]')].find(b => b.dataset.peer === focusedPeer)?.focus({preventScroll:true});
    };
    const loadList = async (older = false) => {
        if (expired || (older && (!listCursor || listBusy))) return;
        if (listBusy) {listRefreshQueued=true;return;}
        listBusy = true; moreButton.disabled = true;
        const query=search.value.trim(), revision=searchRevision;
        try {
            const fresh=new Map();let next=0,pages=older?1:loadedPages;
            for(let i=0;i<pages;i++) {
                const data=await api('contacts',{search:query,offset:older?listCursor:next});
                if(revision!==searchRevision)return;
                data.contacts.forEach(p=>fresh.set(p.id,p));
                next=data.next;setBadge(data.unread);
                if(!next)break;
            }
            if(!older)dialogs.clear();else loadedPages++;
            fresh.forEach((v,k)=>dialogs.set(k,v));listCursor=next;
            moreButton.hidden=!next;renderList();
            listStatus.textContent='';lastList=Date.now();
        } catch(e) {if(revision===searchRevision)listStatus.textContent=e.message;}
        finally {
            listBusy=false;moreButton.disabled=false;
            if(listRefreshQueued){listRefreshQueued=false;loadList();}
        }
    };
    let searchTimer;
    search.addEventListener('input',()=>{
        searchRevision++;loadedPages=1;listCursor=0;moreButton.hidden=true;
        dialogs.clear(); listSignature='';list.replaceChildren();listStatus.textContent='Поиск…';
        clearTimeout(searchTimer);
        searchTimer=setTimeout(()=>loadList(),250);
    });
    const renderPerson = p => {
        if (currentPerson && JSON.stringify(currentPerson) === JSON.stringify(p)) return;
        currentPerson = p;
        const info = make('div','mv-msg-person-info');
        const name=make('strong','',p.name), link=profileLink(p);
        if (link) {link.textContent=p.name+' ↗';name.replaceChildren(link);}
        info.append(name,make('small','',(p.languages||[]).join(' · ') || (p.role === 'tutor'?'Преподаватель':'Ученик')));
        personNode.replaceChildren(avatar(p),info);
    };
    const shortDateLabel = value => {
        const date=new Date(value);
        return Number.isNaN(date.getTime())?'':date.toLocaleDateString('ru-RU',{day:'2-digit',month:'2-digit'});
    };
    const compactPrice = value => String(value||'').replace(/\.00 BYN$/,' Br').replace(/(\d)\.(\d{2}) BYN$/,'$1,$2 Br').replace(/ BYN$/,' Br');
    const renderEvent = (m,expanded=false) => {
        const styles=[
            {cls:'booking',icon:'＋',label:'Запись'},
            {cls:'package',icon:'▤',label:'Абонемент'},
            {cls:'completed',icon:'✓',label:'Занятие завершено'},
            {cls:'cancelled',icon:'×',label:'Отмена'}
        ];
        const style=styles[m.kind]||{cls:'booking',icon:'•',label:m.title||'Событие'};
        const label=[style.label];
        if(m.start_at && m.kind!==2)label.push(shortDateLabel(m.start_at)+', '+timeLabel(m.start_at));
        if(m.quantity)label.push(m.quantity+' зан.');
        if(m.price)label.push(compactPrice(m.price));
        const event=make('details','mv-msg-event is-'+style.cls);
        event.dataset.eventKey=m.key;event.open=expanded;
        const summary=make('summary','mv-msg-event-chip');
        const icon=make('span','mv-msg-event-icon',style.icon);icon.setAttribute('aria-hidden','true');
        const chevron=make('span','mv-msg-event-chevron','⌄');chevron.setAttribute('aria-hidden','true');
        summary.append(icon,make('span','mv-msg-event-label',label.join(' · ')),chevron);
        const info=make('div','mv-msg-event-info');
        info.append(make('strong','',m.title));
        if(m.start_at)info.append(make('div','',dateLabel(m.start_at)+' · '+timeLabel(m.start_at)+(m.end_at?'–'+timeLabel(m.end_at):'')));
        if(m.body)info.append(make('div','',m.body));
        if(m.quantity)info.append(make('div','','Количество занятий: '+m.quantity));
        if(m.price)info.append(make('div','','Стоимость: '+compactPrice(m.price)));
        info.append(make('small','','Событие: '+dateLabel(m.created_at)+', '+timeLabel(m.created_at)));
        event.append(summary,info);
        return event;
    };
    const renderMessages = (mode = 'auto') => {
        const data = sortedMessages();
        const signature = JSON.stringify([data,readThrough]);
        if (signature === messageSignature) return;
        messageSignature = signature;
        const atBottom = nearBottom(), height = history.scrollHeight, top = history.scrollTop;
        const expanded=new Set([...items.querySelectorAll('details.mv-msg-event[open]')].map(e=>e.dataset.eventKey));
        const focused=document.activeElement?.closest('summary.mv-msg-event-chip')?.parentElement?.dataset.eventKey;
        items.replaceChildren();
        let day = '';
        for (const m of data) {
            const nextDay = dateLabel(m.created_at);
            if (nextDay !== day) { day = nextDay; items.append(make('div','mv-msg-day',day)); }
            if (m.event) {
                items.append(renderEvent(m,expanded.has(m.key)));continue;
            }
            const bubble = make('div','mv-msg-bubble'+(m.mine?' is-mine':''));
            const body = make('div','mv-msg-body',m.body);
            const meta = make('div','mv-msg-meta',timeLabel(m.created_at));
            if (m.mine) {
                const seen = m.read;
                const mark = make('span','mv-msg-receipt',seen?'✓✓':'✓');
                mark.title = seen?'Прочитано':'Отправлено'; mark.setAttribute('aria-label',mark.title);
                meta.append(mark);
            }
            bubble.append(body,meta); items.append(bubble);
        }
        if(focused) [...items.querySelectorAll('details.mv-msg-event')].find(e=>e.dataset.eventKey===focused)?.querySelector('summary')?.focus({preventScroll:true});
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
                if (dialogs.has(id)) { const d=dialogs.get(id);d.unread=0;if(d.group==='unread')d.group='dialog';renderList(); }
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
            const data = await api('timeline',{peer:id,...(mode==='older'&&historyCursor?{cursor:historyCursor}:{})});
            if (g !== generation) return;
            loadedThread = true; renderPerson(data.person); canSend = data.can_send; form.hidden = !canSend;
            // After a long pause, reset a non-overlapping window to avoid a history gap.
            if (mode==='poll' && messages.size && data.entries.length && !data.entries.some(m=>messages.has(m.key))) {
                messages.clear();mode='initial';
            }
            data.entries.forEach(m => messages.set(m.key,m)); readThrough = data.read_through;
            if (mode === 'initial' || mode === 'older') {historyCursor=data.next;canLoadOlder=!!historyCursor;}
            else if (!historyCursor && data.next && messages.size<=data.entries.length) {historyCursor=data.next;canLoadOlder=true;}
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
        currentPerson = null; historyCursor=null; loadedThread = false; canSend = false; canLoadOlder = false; messageSignature = '';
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
    olderButton.addEventListener('click',() => {if(historyCursor)loadThread('older');});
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
