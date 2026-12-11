(() => {
    'use strict';
    const mounted = window.marlevoxPlanners ||= new WeakSet();
    const HOUR = 3600000;
    const labels = {free:'Свободно',busy:'Занято',mine:'Ваш урок',scheduled:'Забронировано',completed:'Проведено',cancelled:'Отменено',disputed:'Спор'};
    const iso = date => date.toISOString().replace('.000Z','Z');
    const localDay = date => new Date(date.getFullYear(),date.getMonth(),date.getDate());
    const plusDay = (date,n) => new Date(date.getFullYear(),date.getMonth(),date.getDate()+n);
    const sameDay = (a,b) => localDay(a).getTime() === localDay(b).getTime();
    const monday = date => plusDay(localDay(date),-(date.getDay()+6)%7);
    const fmt = (date,options) => new Intl.DateTimeFormat('ru-RU',options).format(date);
    const clock = date => fmt(date,{hour:'2-digit',minute:'2-digit'});
    const money = cents => (cents/100).toFixed(2)+' USD';
    const overlaps = (a,b) => +a.start < +b.end && +a.end > +b.start;
    const uuid = () => crypto.randomUUID ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g,c=>{const r=crypto.getRandomValues(new Uint8Array(1))[0]%16;return (c==='x'?r:(r&3|8)).toString(16);});
    function el(tag,className,text) {
        const node=document.createElement(tag); if(className)node.className=className;
        if(text!==undefined)node.textContent=text; return node;
    }
    function button(text,className,action) {
        const node=el('button',className,text);node.type='button';if(action)node.addEventListener('click',action);return node;
    }
    async function post(endpoint,values,signal) {
        const body=new FormData();Object.entries(values).forEach(([key,value])=>body.set(key,value));
        const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',body,signal,headers:{Accept:'application/json'}});
        let result;try{result=await response.json();}catch{throw Error('Сервер не ответил. Повторите действие.');}
        if(!result || !result.success)throw Error(result?.data?.message||'Операция не выполнена. Обновите календарь.');
        return result.data;
    }
    class Planner {
        constructor(root) {
            this.root=root;this.config=JSON.parse(root.dataset.planner);this.anchor=localDay(new Date());
            this.view=matchMedia('(max-width: 650px)').matches?'day':'week';this.tool='add';this.events=[];this.sources=[];this.busy=false;this.serial=0;
            this.build();this.load();
        }
        build() {
            const r=this.root;r.replaceChildren();r.dataset.mode=this.config.mode;
            const head=el('div','mv-cal-head'),heading=el('div');
            heading.append(el('p','mv-cal-eyebrow',this.config.mode==='tutor'?'ВАШЕ РАСПИСАНИЕ':this.config.mode==='student'?'ВАШ УЧЕБНЫЙ КАЛЕНДАРЬ':this.config.mode==='admin'?'РАСПИСАНИЕ ПРЕПОДАВАТЕЛЯ':'ВЫБЕРИТЕ ВРЕМЯ'));
            this.title=el('h3','mv-cal-title');heading.append(this.title);head.append(heading);
            const views=el('div','mv-cal-segment');views.setAttribute('aria-label','Вид календаря');this.views={};
            for(const [key,text] of Object.entries({day:'День',week:'Неделя',month:'Месяц'})) {
                const b=button(text,'',()=>{this.view=key;this.load();});views.append(b);this.views[key]=b;
            }
            head.append(views);r.append(head);
            const tools=el('div','mv-cal-toolbar'),nav=el('div','mv-cal-nav');
            const prev=button('‹','mv-cal-arrow',()=>this.navigate(-1));prev.setAttribute('aria-label','Предыдущий период');
            const next=button('›','mv-cal-arrow',()=>this.navigate(1));next.setAttribute('aria-label','Следующий период');
            nav.append(prev,button('Сегодня','mv-cal-today',()=>{this.anchor=localDay(new Date());this.load();}),next);
            const picker=el('input','mv-cal-date');picker.type='date';picker.setAttribute('aria-label','Перейти к дате');
            picker.addEventListener('change',()=>{const [y,m,d]=picker.value.split('-').map(Number);if(y>1900&&m&&d){this.anchor=new Date(y,m-1,d);this.load();}});this.picker=picker;nav.append(picker);
            tools.append(nav);
            if(this.config.mode==='tutor') {
                const edit=el('div','mv-cal-segment mv-cal-edit');edit.setAttribute('aria-label','Редактирование свободного времени');this.editButtons={};
                for(const [key,text] of Object.entries({add:'Добавить время',remove:'Убрать время'})) {const b=button(text,'',()=>{this.tool=key;this.renderTools();});this.editButtons[key]=b;edit.append(b);}tools.append(edit);
            } else tools.append(button('Обновить','mv-cal-refresh',()=>this.load()));
            r.append(tools);
            const meta=el('div','mv-cal-meta');meta.append(el('span','mv-cal-zone','Время: '+(Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC')));
            const legend=el('div','mv-cal-legend');
            for(const state of this.config.mode==='public'?['free','busy','mine']:['free','scheduled','completed','disputed']) {
                if(this.config.mode==='public'&&state==='mine'&&!this.config.canBook)continue;
                if(this.config.mode==='student'&&state==='free')continue;
                legend.append(el('span','mv-legend-'+state,labels[state]));
            }
            meta.append(legend);r.append(meta);
            this.days=el('div','mv-cal-day-strip');r.append(this.days);
            this.stage=el('div','mv-cal-stage');r.append(this.stage);
            this.status=el('p','mv-cal-status');this.status.setAttribute('role','status');this.status.setAttribute('aria-live','polite');r.append(this.status);
            this.hint=el('p','mv-cal-hint',this.config.mode==='tutor'?'Выделите часы мышью и подтвердите. На телефоне нажмите на час и задайте длительность. Занятые уроки открываются для просмотра.':this.config.mode==='public'?'Нажмите на свободный час или протяните через два соседних. Запись и списание выполняются после подтверждения.':'Нажмите на занятие, чтобы посмотреть тему и перейти к его действиям.');r.append(this.hint);
            this.dialog=el('dialog','mv-cal-dialog');this.dialog.setAttribute('aria-label','Выбранное время');r.append(this.dialog);
            this.dialog.addEventListener('close',()=>{this.clearSelection();if(this.returnFocus?.isConnected)this.returnFocus.focus();else this.views[this.view].focus({preventScroll:true});});
            this.dialog.addEventListener('click',event=>{if(event.target===this.dialog&&event.offsetX>=0&&(event.offsetX>this.dialog.clientWidth||event.offsetY>this.dialog.clientHeight))this.dialog.close();});
            this.stage.addEventListener('pointerdown',event=>this.pointerDown(event));
            this.stage.addEventListener('click',event=>{
                if(event.detail>0 && Date.now()<(this.suppressClick||0))return;
                const target=event.target.closest('[data-event],[data-cell]');if(!target||this.busy)return;
                if(target.dataset.event!==undefined)this.chooseEvent(this.events[Number(target.dataset.event)]);
                else if(this.config.mode==='tutor')this.selectRange(this.cellPoint(target),this.cellPoint(target));
            });
        }
        renderTools() {
            for(const [key,b] of Object.entries(this.views)){b.setAttribute('aria-pressed',String(key===this.view));b.disabled=this.busy;}
            for(const [key,b] of Object.entries(this.editButtons||{}))b.setAttribute('aria-pressed',String(key===this.tool));
            this.root.dataset.tool=this.tool;this.root.dataset.view=this.view;
        }
        navigate(n) {
            this.anchor=this.view==='month'?new Date(this.anchor.getFullYear(),this.anchor.getMonth()+n,1):plusDay(this.anchor,n*(this.view==='week'?7:1));this.load();
        }
        period() {
            if(this.view==='month') {const first=monday(new Date(this.anchor.getFullYear(),this.anchor.getMonth(),1));return [first,plusDay(first,42)];}
            const first=monday(this.anchor);return [first,plusDay(first,7)];
        }
        async load() {
            const sequence=++this.serial;this.abort?.abort();this.abort=new AbortController();this.busy=true;this.clearSelection();this.renderTools();
            this.status.textContent='Загружаем расписание…';this.root.setAttribute('aria-busy','true');
            const [from,until]=this.period();
            this.title.textContent=this.view==='month'?fmt(this.anchor,{month:'long',year:'numeric'}):this.view==='day'?fmt(this.anchor,{day:'numeric',month:'long',year:'numeric'}):fmt(from,{day:'numeric',month:'short'})+' — '+fmt(plusDay(until,-1),{day:'numeric',month:'short',year:'numeric'});
            this.picker.value=[this.anchor.getFullYear(),String(this.anchor.getMonth()+1).padStart(2,'0'),String(this.anchor.getDate()).padStart(2,'0')].join('-');
            try {
                const data=await post(this.config.endpoint,{action:'mv_calendar',op:'feed',mode:this.config.mode,tutor:this.config.tutor,nonce:this.config.nonce,from:iso(from),until:iso(until)},this.abort.signal);
                if(sequence!==this.serial)return;
                this.events=data.events.map(e=>({...e,start:new Date(e.start),end:new Date(e.end)}));this.sources=data.sources;this.serverNow=new Date(data.now);
                this.render();this.status.textContent=this.events.length?'Расписание обновлено.':this.config.mode==='tutor'?'В этом периоде пока нет слотов. Выделите время, когда готовы преподавать.':this.config.mode==='public'?'В этом периоде нет доступного времени. Переключите неделю или месяц.':'В этом периоде пока нет занятий.';
            } catch(error) {
                if(error.name==='AbortError'||sequence!==this.serial)return;
                this.events=[];this.sources=[];this.stage.replaceChildren(button('Повторить загрузку','mv-cal-primary',()=>this.load()));this.status.textContent=error.message;
            } finally {if(sequence===this.serial){this.busy=false;this.renderTools();this.root.setAttribute('aria-busy','false');}}
        }
        eventTitle(event) {return labels[event.status]+(['free','busy','mine'].includes(event.status)||event.title===labels[event.status]?'':' · '+event.title);}
        dayEvents(date) {const next=plusDay(date,1);return this.events.filter(e=>+e.start<+next&&+e.end>+date);}
        isFree(event) {return event.status==='free' && !event.conflict && +event.start>Date.now()&&!this.events.some(e=>['mine','busy','scheduled','disputed'].includes(e.status)&&overlaps(e,event));}
        render() {
            this.days.replaceChildren();
            if(this.view==='day')for(let n=0;n<7;n++) {
                const date=plusDay(monday(this.anchor),n),b=button(fmt(date,{weekday:'short',day:'numeric'}),'',()=>{this.anchor=date;this.load();});b.setAttribute('aria-pressed',String(sameDay(date,this.anchor)));this.days.append(b);
            }
            this.view==='month'?this.renderMonth():this.renderGrid();
            this.hint.textContent=this.view==='month'?'Нажмите на дату, чтобы открыть подробное расписание дня.':this.config.mode==='tutor'?'Выделите часы мышью и подтвердите. На телефоне нажмите на час и задайте длительность. Занятые уроки открываются для просмотра.':this.config.mode==='public'?'Нажмите на свободный час или протяните через два соседних. Запись и списание выполняются после подтверждения.':'Нажмите на занятие, чтобы посмотреть тему и перейти к его действиям.';
        }
        renderMonth() {
            const grid=el('div','mv-cal-month');const [first]=this.period();
            for(let n=0;n<7;n++)grid.append(el('div','mv-month-weekday',fmt(plusDay(first,n),{weekday:'short'})));
            for(let n=0;n<42;n++) {
                const date=plusDay(first,n),events=this.dayEvents(date),free=events.filter(e=>this.isFree(e)).length;
                const cell=button('','mv-month-day'+(date.getMonth()!==this.anchor.getMonth()?' mv-other-month':'')+(sameDay(date,new Date())?' mv-is-today':''),()=>{this.anchor=date;this.view='day';this.load();});
                cell.setAttribute('aria-label',fmt(date,{day:'numeric',month:'long'})+', свободных часов: '+free+', событий: '+events.length);
                cell.append(el('strong','',String(date.getDate())));
                if(free)cell.append(el('span','mv-month-free','Свободно: '+free));
                for(const event of events.filter(e=>e.status!=='free').slice(0,2)) {
                    const item=el('span','mv-month-event mv-event-'+event.status,this.config.mode==='public'?labels[event.status]:clock(event.start)+' '+labels[event.status]);
                    item.title=clock(event.start)+'–'+clock(event.end)+' · '+this.eventTitle(event);cell.append(item);
                }
                if(events.filter(e=>e.status!=='free').length>2)cell.append(el('small','','Ещё '+(events.filter(e=>e.status!=='free').length-2)));
                grid.append(cell);
            }
            this.stage.replaceChildren(grid);
        }
        renderGrid() {
            const dates=Array.from({length:this.view==='week'?7:1},(_,n)=>this.view==='week'?plusDay(monday(this.anchor),n):this.anchor);this.gridDates=dates;
            const wrap=el('div','mv-cal-scroll'),grid=el('div','mv-cal-grid');grid.style.setProperty('--days',dates.length);
            const gutter=el('div','mv-cal-gutter');gutter.append(el('div','mv-cal-corner','ЧАС'));
            for(let h=0;h<24;h++)gutter.append(el('span','mv-cal-hour',String(h).padStart(2,'0')+':00'));
            grid.append(gutter);
            dates.forEach((date,index)=>{
                const column=el('div','mv-cal-column'+(sameDay(date,new Date())?' mv-is-today':''));column.dataset.column=index;
                const head=el('div','mv-cal-day-head');head.append(el('span','',fmt(date,{weekday:'short'})),el('strong','',fmt(date,{day:'numeric',month:'short'})));column.append(head);
                const body=el('div','mv-cal-day-body');
                for(let hour=0;hour<24;hour++) {
                    const start=new Date(date.getFullYear(),date.getMonth(),date.getDate(),hour),cell=button('','mv-cal-cell');cell.dataset.cell='1';cell.dataset.day=index;cell.dataset.hour=hour;
                    cell.setAttribute('aria-label',fmt(date,{day:'numeric',month:'long'})+', '+String(hour).padStart(2,'0')+':00');
                    const unavailable=start.getHours()!==hour || +start<=Date.now();cell.disabled=this.config.mode!=='tutor'||unavailable;
                    if(unavailable)cell.classList.add('mv-cell-past');body.append(cell);
                }
                const dayEvents=this.dayEvents(date);
                const pieces=dayEvents.map(event=>{
                    const start=new Date(Math.max(+event.start,+date)),end=new Date(Math.min(+event.end,+plusDay(date,1)));
                    const top=start.getHours()*60+start.getMinutes();let bottom=+end===+plusDay(date,1)?1440:end.getHours()*60+end.getMinutes();
                    if(bottom<=top)bottom=Math.min(1440,top+(+end-+start)/60000);
                    return {event,top,bottom,lane:0,lanes:1};
                }).sort((a,b)=>a.top-b.top||b.bottom-a.bottom);
                // A small local overlap layout also keeps DST repeated-hour cards separately visible.
                let group=[];let groupEnd=-1;
                const layout=()=>{const ends=[];for(const p of group){let lane=ends.findIndex(end=>end<=p.top);if(lane<0)lane=ends.length;ends[lane]=p.bottom;p.lane=lane;}for(const p of group)p.lanes=ends.length;};
                for(const p of pieces){if(p.top>=groupEnd){layout();group=[];groupEnd=-1;}group.push(p);groupEnd=Math.max(groupEnd,p.bottom);}layout();
                for(const p of pieces) {
                    const event=p.event,b=button('','mv-cal-event mv-event-'+event.status);b.dataset.event=this.events.indexOf(event);
                    b.style.top='calc('+p.top+'/60 * var(--hour-height) + 2px)';b.style.height='calc('+(p.bottom-p.top)+'/60 * var(--hour-height) - 4px)';
                    b.style.left='calc('+p.lane+' * (100% - 8px) / '+p.lanes+' + 4px)';b.style.width='calc((100% - 8px) / '+p.lanes+' - 2px)';
                    const blocked=event.status==='free'&&!this.isFree(event);
                    const text=blocked?'Недоступно':this.eventTitle(event),time=clock(event.start)+'–'+clock(event.end);
                    const detail=blocked?(this.config.mode==='public'?'В это время у вас уже есть урок у другого преподавателя':'На это время уже назначено занятие'):text;
                    b.setAttribute('aria-label',detail+', '+fmt(event.start,{day:'numeric',month:'long'})+', '+time);
                    b.title=time+' · '+detail;b.append(el('strong','',time),el('span','',text));
                    if(blocked)b.classList.add('mv-free-blocked');body.append(b);
                }
                if(sameDay(date,new Date())){const now=new Date(),line=el('div','mv-cal-now');line.style.top='calc('+(now.getHours()*60+now.getMinutes())+'/60 * var(--hour-height))';line.setAttribute('aria-label','Текущее время '+clock(now));body.append(line);}
                column.append(body);grid.append(column);
            });
            wrap.append(grid);this.stage.replaceChildren(wrap);
            // Keep the typical working day in view while allowing every hour to be reached.
            const relevant=this.events.filter(e=>dates.some(d=>sameDay(e.start,d))&&e.status!=='cancelled');
            const hour=relevant.length?Math.min(9,...relevant.map(e=>e.start.getHours())):8;
            wrap.scrollTop=Math.max(0,hour*56-10);
        }
        cellPoint(node) {return {day:Number(node.dataset.day),hour:Number(node.dataset.hour)};}
        pointAt(event) {
            const column=document.elementFromPoint(event.clientX,event.clientY)?.closest('.mv-cal-column');
            if(!column||!this.stage.contains(column))return null;
            const body=column.querySelector('.mv-cal-day-body'),rect=body.getBoundingClientRect();
            return {day:Number(column.dataset.column),hour:Math.max(0,Math.min(23,Math.floor((event.clientY-rect.top)/(rect.height/24))))};
        }
        pointerDown(event) {
            if(event.pointerType!=='mouse'||event.button!==0||this.busy)return;
            const target=event.target.closest('[data-cell],[data-event]');if(!target)return;
            if(this.config.mode==='tutor') {
                const e=target.dataset.event!==undefined?this.events[Number(target.dataset.event)]:null;
                if(e&&(e.status!=='free'||this.tool==='add'))return;
                if(target.disabled)return;
                const start=this.pointAt(event);if(!start)return;event.preventDefault();let finish=start;
                const move=e=>{const point=this.pointAt(e);if(point){finish=point;this.highlightRange(start,finish);}};
                this.highlightRange(start,finish);
                const end=()=>{cleanup();this.suppressClick=Date.now()+300;this.selectRange(start,finish);};
                const cancel=()=>{cleanup();this.clearSelection();};
                const cleanup=()=>{document.removeEventListener('pointermove',move);document.removeEventListener('pointerup',end);document.removeEventListener('pointercancel',cancel);};
                document.addEventListener('pointermove',move);document.addEventListener('pointerup',end,{once:true});document.addEventListener('pointercancel',cancel,{once:true});
            } else if(this.config.mode==='public'&&target.dataset.event!==undefined) {
                const first=this.events[Number(target.dataset.event)];if(!this.isFree(first))return;
                event.preventDefault();let selected=[first],invalid=false;this.highlightEvents(selected);
                const move=e=>{const node=document.elementFromPoint(e.clientX,e.clientY)?.closest('[data-event]');if(!node||!this.stage.contains(node))return;
                    const last=this.events[Number(node.dataset.event)];if(first===last){selected=[first];invalid=false;}else {
                        const pair=[first,last].sort((a,b)=>a.start-b.start);invalid=!this.isFree(last)||+pair[0].end!==+pair[1].start||!sameDay(pair[0].start,pair[1].start);if(!invalid)selected=pair;
                    }this.highlightEvents(invalid?[]:selected);
                };
                const cleanup=()=>{document.removeEventListener('pointermove',move);document.removeEventListener('pointerup',end);document.removeEventListener('pointercancel',cancel);};
                const end=()=>{cleanup();this.suppressClick=Date.now()+300;if(invalid){this.status.textContent='Выберите один час или два свободных последовательных часа в одном дне.';this.clearSelection();}else this.bookDialog(selected);};
                const cancel=()=>{cleanup();this.clearSelection();};document.addEventListener('pointermove',move);document.addEventListener('pointerup',end,{once:true});document.addEventListener('pointercancel',cancel,{once:true});
            }
        }
        rangeCells(a,b) {
            const cells=[];for(let day=Math.min(a.day,b.day);day<=Math.max(a.day,b.day);day++)for(let hour=Math.min(a.hour,b.hour);hour<=Math.max(a.hour,b.hour);hour++)cells.push({day,hour});return cells;
        }
        highlightRange(a,b) {this.clearSelection();for(const c of this.rangeCells(a,b))this.stage.querySelector('[data-day="'+c.day+'"][data-hour="'+c.hour+'"]')?.classList.add('mv-selected');}
        highlightEvents(events) {this.clearSelection();for(const event of events)this.stage.querySelectorAll('[data-event="'+this.events.indexOf(event)+'"]').forEach(n=>n.classList.add('mv-selected'));}
        clearSelection() {this.root.querySelectorAll('.mv-selected').forEach(n=>n.classList.remove('mv-selected'));}
        selectRange(a,b) {
            if(!a||!b)return;
            const cells=this.rangeCells(a,b),starts=cells.map(c=>new Date(this.gridDates[c.day].getFullYear(),this.gridDates[c.day].getMonth(),this.gridDates[c.day].getDate(),c.hour));
            if(this.tool==='remove') {
                const slots=this.events.filter(e=>e.status==='free'&&starts.some(start=>+e.start<+start+HOUR&&+e.end>+start));
                if(!slots.length){this.status.textContent='В выделении нет свободных часов для удаления. Занятые уроки защищены.';this.clearSelection();return;}
                this.editDialog('remove',slots.map(e=>e.slot),slots);
            } else {
                if(cells.some((c,i)=>starts[i].getHours()!==c.hour||+starts[i]<=Date.now())){this.status.textContent='Выберите будущие часы. Несуществующее местное время недоступно.';this.clearSelection();return;}
                const conflict=starts.some(start=>this.events.some(e=>e.status!=='cancelled'&&overlaps(e,{start,end:new Date(+start+HOUR)})));
                if(conflict){this.status.textContent='В выделении есть занятое время. Выделите свободные часы.';this.clearSelection();return;}
                this.editDialog('add',starts.map(iso),starts.map(start=>({start,end:new Date(+start+HOUR)})));
            }
        }
        open(title) {
            this.returnFocus=document.activeElement;this.dialog.replaceChildren();
            const head=el('div','mv-dialog-head');head.append(el('h3','',title),button('×','mv-dialog-close',()=>this.dialog.close()));head.lastChild.setAttribute('aria-label','Закрыть');this.dialog.append(head);this.dialog.showModal();
        }
        selectedTimes(events) {
            const list=el('div','mv-selected-times'),ranges=[];
            for(const event of [...events].sort((a,b)=>a.start-b.start)) {
                const previous=ranges.at(-1);
                if(previous && +previous.end===+event.start)previous.end=event.end;
                else ranges.push({start:event.start,end:event.end});
            }
            const hours=new Intl.NumberFormat('ru-RU',{style:'unit',unit:'hour',unitDisplay:'long',maximumFractionDigits:2});
            const offset=date=>new Intl.DateTimeFormat('ru-RU',{timeZoneName:'shortOffset'}).formatToParts(date).find(part=>part.type==='timeZoneName').value;
            for(const {start,end} of ranges) {
                const dateOptions={day:'numeric',month:'long'};
                if(start.getFullYear()!==end.getFullYear() || start.getFullYear()!==new Date().getFullYear())dateOptions.year='numeric';
                const interval=sameDay(start,end)?fmt(start,dateOptions)+', с '+clock(start)+' до '+clock(end):'с '+clock(start)+' '+fmt(start,dateOptions)+' до '+clock(end)+' '+fmt(end,dateOptions);
                const zone=offset(start)+(offset(start)===offset(end)?'':' → '+offset(end));
                list.append(el('p','',hours.format((end-start)/HOUR)+' · '+interval+' ('+zone+')'));
            }
            return list;
        }
        editDialog(op,values,events) {
            this.open(op==='add'?'Добавить свободное время':'Убрать свободное время');
            const intro=el('p','',op==='add'?'Эти часы станут доступны ученикам после сохранения.':'Будут удалены только выбранные свободные слоты. Записи учеников сохраняются.');this.dialog.append(intro);
            let times=this.selectedTimes(events);this.dialog.append(times);
            const feedback=el('p','mv-dialog-feedback');feedback.setAttribute('role','status');
            const form=el('form','mv-cal-form');let countInput=null;
            if(op==='add'&&events.length===1) {
                const label=el('label','','Часов подряд');countInput=el('input');countInput.type='number';countInput.min='1';countInput.max='24';countInput.value='1';countInput.required=true;label.append(countInput);form.append(label);
                countInput.addEventListener('input',()=>{const n=Number(countInput.value);if(!Number.isInteger(n)||n<1||n>24)return;values=Array.from({length:n},(_,i)=>iso(new Date(+events[0].start+i*HOUR)));const replacement=this.selectedTimes(values.map(value=>({start:new Date(value),end:new Date(+new Date(value)+HOUR)})));times.replaceWith(replacement);times=replacement;});
            }
            const submit=el('button','mv-cal-primary',op==='add'?'Сохранить свободные часы':'Удалить свободные часы');submit.type='submit';form.append(feedback,submit);this.dialog.append(form);
            const request=uuid();let inFlight=false;
            form.addEventListener('submit',async event=>{event.preventDefault();if(inFlight)return;inFlight=true;submit.disabled=true;if(countInput)countInput.disabled=true;feedback.textContent='Сохраняем…';
                try {const result=await post(this.config.endpoint,{action:'mv_calendar',op,nonce:this.config.nonce,request,values:JSON.stringify(values)});this.dialog.close();await this.load();this.status.textContent=(op==='add'?'Добавлено часов: ':'Удалено свободных часов: ')+result.count+'.';}
                catch(error){feedback.textContent=error.message;if(!form.querySelector('.mv-cal-secondary'))form.append(button('Обновить расписание','mv-cal-secondary',()=>{this.dialog.close();this.load();}));}
                finally{inFlight=false;submit.disabled=false;}
            });
        }
        lessonLink(id) {const url=new URL(this.config.lessons,location.href);url.searchParams.set(this.config.lessonParam||'lesson_id',id);url.hash=(this.config.lessonHash||'mv-lesson-')+id;return url.href;}
        chooseEvent(event) {
            if(event.status==='free') {
                if(this.config.mode==='admin'){this.open('Свободный час');this.dialog.append(this.selectedTimes([event]),el('p','','Время доступно для записи учеников.'));return;}
                if(this.config.mode==='tutor')this.editDialog('remove',[event.slot],[event]);
                else if(this.isFree(event))this.bookDialog([event]);else {this.open('Время недоступно');this.dialog.append(this.selectedTimes([event]),el('p','','В это время у вас уже есть урок. Выберите другой час.'));}
                return;
            }
            this.open(labels[event.status]);this.dialog.append(this.selectedTimes([event]));if(event.title!==labels[event.status])this.dialog.append(el('p','',event.title));
            if(event.topic)this.dialog.append(el('p','','Тема: '+event.topic));if(event.price)this.dialog.append(el('p','','Стоимость: '+event.price));
            if(event.booking){const link=el('a','mv-cal-primary','Открыть занятие');link.href=this.lessonLink(event.booking);this.dialog.append(link);}
            else if(event.status==='mine'){const link=el('a','mv-cal-primary','Мои занятия');link.href=this.config.lessons;this.dialog.append(link);}
        }
        bookDialog(selected) {
            this.open('Запись на занятие');const first=selected[0];
            if(!this.config.canBook){this.dialog.append(this.selectedTimes(selected));const link=el('a','mv-cal-primary','Войти учеником');link.href=this.config.login;this.dialog.append(link);return;}
            const second=this.events.find(e=>this.isFree(e)&&+e.start===+first.end);
            const form=el('form','mv-cal-form');let times=this.selectedTimes(selected);form.append(times);
            const durationLabel=el('label','','Продолжительность'),duration=el('select');duration.name='hours';duration.append(new Option('1 час','1'));if(second)duration.append(new Option('2 последовательных часа','2'));duration.value=String(selected.length);durationLabel.append(duration);
            const sourceLabel=el('label','','Источник оплаты'),source=el('select');source.name='package';
            for(const s of this.sources)source.append(new Option(s.label,String(s.id)));sourceLabel.append(source);
            const total=el('p','mv-cal-total'),topicLabel=el('label','','Тема урока'),topic=el('textarea');topic.name='topic';topic.required=true;topic.maxLength=500;topic.rows=3;topic.placeholder='Например: разговорная практика для путешествий';topicLabel.append(topic);
            const feedback=el('p','mv-dialog-feedback');feedback.setAttribute('role','status');const submit=el('button','mv-cal-primary','Подтвердить запись');submit.type='submit';
            const update=()=>{const n=Number(duration.value),s=this.sources.find(s=>s.id===Number(source.value));total.textContent='В резерв: '+money((s?.unit||0)*n);const replacement=this.selectedTimes([{start:first.start,end:new Date(+first.start+n*HOUR)}]);times.replaceWith(replacement);times=replacement;submit.disabled=!s||s.remaining!==null&&s.remaining<n;if(submit.disabled)feedback.textContent='В выбранном абонементе недостаточно уроков.';else feedback.textContent='';};
            duration.addEventListener('change',update);source.addEventListener('change',update);update();
            form.append(durationLabel,sourceLabel,total,topicLabel,el('p','mv-cal-hint','Оплата переносится в резерв после подтверждения. Время указано в вашем часовом поясе.'),feedback,submit);this.dialog.append(form);
            const request=uuid();let inFlight=false;
            form.addEventListener('submit',async event=>{event.preventDefault();if(inFlight)return;const s=this.sources.find(s=>s.id===Number(source.value));if(!s)return;inFlight=true;submit.disabled=true;duration.disabled=true;source.disabled=true;topic.readOnly=true;feedback.textContent='Бронируем выбранное время…';
                try {
                    const result=await post(this.config.endpoint,{action:'tcs_schedule',op:'book',nonce:this.config.bookingNonce,request,slot:first.slot,hours:duration.value,package:source.value,quote_unit:s.unit,topic:topic.value});
                    form.replaceChildren(el('p','mv-cal-success','Занятие забронировано. Оплата в резерве.'));const link=el('a','mv-cal-primary','Открыть мои занятия');link.href=this.lessonLink(result.result.booking);form.append(link,button('Вернуться к календарю','mv-cal-secondary',()=>this.dialog.close()));await this.load();
                } catch(error){feedback.textContent=error.message;if(!form.querySelector('.mv-cal-secondary'))form.append(button('Обновить расписание','mv-cal-secondary',()=>{this.dialog.close();this.load();}));submit.disabled=false;/* Keep payload fixed on an uncertain network retry. */}
                finally{inFlight=false;}
            });
        }
    }
    function init(){document.querySelectorAll('[data-planner]').forEach(root=>{if(mounted.has(root))return;const closed=root.closest('details:not([open])');if(closed){if(root.dataset.awaitingOpen)return;root.dataset.awaitingOpen='1';const open=()=>{if(closed.open){closed.removeEventListener('toggle',open);delete root.dataset.awaitingOpen;init();}};closed.addEventListener('toggle',open);return;}mounted.add(root);new Planner(root);});}
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
})();
