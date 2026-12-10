(() => {
    if(window.marlevoxCalendar)return;window.marlevoxCalendar=true;
    const zone=Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC';
    function render(){
        document.querySelectorAll('[data-local-zone]').forEach(x=>x.textContent='Время: '+zone);
        document.querySelectorAll('time[data-local-time]').forEach(x=>{
            const date=new Date(x.dateTime);if(!Number.isNaN(+date))x.textContent=new Intl.DateTimeFormat('ru-RU',{dateStyle:'short',timeStyle:'short',timeZone:zone}).format(date);
        });
        document.querySelectorAll('[data-slot-start]').forEach(x=>{
            const now=new Date();const local=new Date(+now-now.getTimezoneOffset()*60000);x.min=local.toISOString().slice(0,16);
        });
        document.querySelectorAll('[data-package-calculator]').forEach(form=>{
            if(form.dataset.calculatorBound)return;form.dataset.calculatorBound='1';
            const select=form.querySelector('[name="quantity"]'),text=form.querySelector('[data-package-total]');
            const update=()=>{const o=select.selectedOptions[0];form.querySelector('[name="quote_total"]').value=o.dataset.total;text.textContent='За урок: '+(Number(o.dataset.unit)/100).toFixed(2)+' USD · Скидка: '+o.dataset.discount+'% · Всего: '+(Number(o.dataset.total)/100).toFixed(2)+' USD';};
            select.addEventListener('change',update);update();
        });
    }
    document.addEventListener('change',event=>{if(event.target.name==='package'){const form=event.target.form,hidden=form?.querySelector('[name="quote_unit"]');if(hidden)hidden.value=event.target.selectedOptions[0].dataset.unit;}});
    document.addEventListener('submit',event=>{
        const input=event.target.querySelector('[data-slot-start]');if(!input)return;
        const d=new Date(input.value),parts=input.value.split('T');
        const local=!Number.isNaN(+d)?[d.getFullYear(),String(d.getMonth()+1).padStart(2,'0'),String(d.getDate()).padStart(2,'0')].join('-')+'T'+[String(d.getHours()).padStart(2,'0'),String(d.getMinutes()).padStart(2,'0')].join(':'):'';
        if(!parts[1]||local!==input.value){event.preventDefault();event.stopImmediatePropagation();event.target.querySelector('[role="status"]').textContent='Это местное время не существует. Выберите другое время.';return;}
        event.target.querySelector('[name="start_utc"]').value=d.toISOString().replace('.000Z','Z');
    },true);
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',render);else render();
})();
