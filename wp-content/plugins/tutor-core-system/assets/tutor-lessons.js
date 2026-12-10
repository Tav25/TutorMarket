(() => {
    const mounted=window.marlevoxTutorAgendas ||= new WeakSet();
    const dayKey=date=>[date.getFullYear(),date.getMonth(),date.getDate()].join('-');
    const dateText=date=>new Intl.DateTimeFormat('ru-RU',{weekday:'long',day:'numeric',month:'long',year:date.getFullYear()===new Date().getFullYear()?undefined:'numeric'}).format(date);
    const clock=date=>new Intl.DateTimeFormat('ru-RU',{hour:'2-digit',minute:'2-digit'}).format(date);
    function render(root) {
        if(mounted.has(root))return;mounted.add(root);
        const now=new Date(),tomorrow=new Date(now.getFullYear(),now.getMonth(),now.getDate()+1),groups=new Map();
        for(const card of root.querySelectorAll('[data-lesson-start]')) {
            const start=new Date(card.dataset.lessonStart),end=new Date(card.dataset.lessonEnd);if(Number.isNaN(+start)||Number.isNaN(+end))continue;
            for(const node of card.querySelectorAll('[data-lesson-clock]'))node.textContent=clock(new Date(node.dateTime));
            const endDay=card.querySelector('[data-lesson-end-day]');
            if(dayKey(start)!==dayKey(end)){endDay.hidden=false;endDay.textContent='до '+new Intl.DateTimeFormat('ru-RU',{day:'numeric',month:'short'}).format(end);}
            const key=dayKey(start);if(!groups.has(key))groups.set(key,{date:start,cards:[]});groups.get(key).cards.push(card);
        }
        const fragment=document.createDocumentFragment();
        for(const {date,cards} of groups.values()) {
            const group=document.createElement('section');group.className='mv-agenda-day';
            const title=document.createElement('h3');title.className='mv-agenda-day-title';
            const label=(dayKey(date)===dayKey(now)?'Сегодня · ':dayKey(date)===dayKey(tomorrow)?'Завтра · ':'')+dateText(date);
            title.textContent=label.charAt(0).toLocaleUpperCase('ru-RU')+label.slice(1);
            const count=document.createElement('span');count.textContent=cards.length+' '+({one:'занятие',few:'занятия',many:'занятий',other:'занятия'}[new Intl.PluralRules('ru-RU').select(cards.length)]);title.append(count);
            const list=document.createElement('div');list.className='mv-agenda-cards';list.append(...cards);group.append(title,list);fragment.append(group);
        }
        root.replaceChildren(fragment);
        // Calendar deep links keep the requested card visible after local-day regrouping.
        if(location.hash.startsWith('#mv-lesson-'))document.getElementById(location.hash.slice(1))?.scrollIntoView({block:'start'});
    }
    const init=()=>document.querySelectorAll('[data-tutor-agenda]').forEach(render);
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
})();
