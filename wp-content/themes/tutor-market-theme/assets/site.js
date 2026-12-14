(() => {
    document.querySelectorAll('.tm-catalog').forEach(catalog=>{
        const links=Array.from(catalog.children).filter(node=>node.classList.contains('page-numbers'));
        if(!links.length)return;
        const nav=document.createElement('nav');
        nav.className='pagination';nav.setAttribute('aria-label','Страницы каталога');
        links.forEach(link=>nav.append(link));
        catalog.append(nav);
    });
    const toggle=document.querySelector('.nav-toggle');
    const nav=document.getElementById('main-navigation');
    if(toggle&&nav){
        function close(){toggle.setAttribute('aria-expanded','false');toggle.setAttribute('aria-label','Открыть меню');nav.classList.remove('is-open');}
        toggle.addEventListener('click',()=>{
            const open=toggle.getAttribute('aria-expanded')!=='true';
            toggle.setAttribute('aria-expanded',String(open));toggle.setAttribute('aria-label',open?'Закрыть меню':'Открыть меню');nav.classList.toggle('is-open',open);
        });
        document.addEventListener('keydown',event=>{if(event.key==='Escape'&&toggle.getAttribute('aria-expanded')==='true'){close();toggle.focus();}});
        document.addEventListener('click',event=>{if(!nav.contains(event.target)&&!toggle.contains(event.target))close();});
        nav.querySelectorAll('a').forEach(link=>link.addEventListener('click',close));
        window.matchMedia('(min-width: 761px)').addEventListener('change',event=>{if(event.matches)close();});
    }
})();

(() => {
    const login = document.getElementById('tcs-login-form');
    for (const form of [login, document.getElementById('tcs-register-form')]) {
        if (!form) continue;
        const input = form.elements.namedItem('password');
        const label = input.closest('label');
        const wrapper = document.createElement('span');
        wrapper.className = 'tm-password';
        input.id = form.id + '-password';
        label.htmlFor = input.id;
        label.after(wrapper);
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.innerHTML = '<svg aria-hidden="true" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M2 12Q12 -3 22 12Q12 27 2 12Z"/><circle cx="12" cy="12" r="3"/><path class="slash" d="M3 3L21 21"/></svg>';
        const show = visible => {
            input.type = visible ? 'text' : 'password';
            toggle.setAttribute('aria-label', visible ? 'Скрыть пароль' : 'Показать пароль');
            toggle.querySelector('.slash').style.display = visible ? '' : 'none';
        };
        show(false);
        toggle.addEventListener('click', () => show(input.type === 'password'));
        form.addEventListener('submit', () => show(false));
        wrapper.append(input, toggle);
    }

    if (!login || !window.fetch) return;
    const notice = document.querySelector("[data-login-notice]");
    if (!notice) return;
    const submit = login.querySelector('button[type="submit"]');
    login.addEventListener('submit', async event => {
        event.preventDefault();
        if (submit.disabled) return;
        const data = new FormData(login);
        data.set('inline_login', '1');
        submit.disabled = true;
        notice.textContent = '';
        try {
            const response = await fetch(login.getAttribute('action'), {method: 'POST', body: data, mode: 'same-origin'});
            const result = await response.json();
            if (typeof result.data !== 'string') throw new Error();
            if (result.success) {
                location.assign(result.data);
                return;
            }
            notice.textContent = result.data;
        } catch {
            notice.textContent = 'Не удалось выполнить вход. Проверьте соединение и обновите страницу.';
        }
        submit.disabled = false;
    });
})();
