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
