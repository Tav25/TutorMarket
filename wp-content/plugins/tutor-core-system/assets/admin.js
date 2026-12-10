(() => {
    const toast=document.getElementById('aw-toast'),confirm=document.getElementById('aw-confirm');
    const flash=sessionStorage.getItem('mv-admin-flash');if(flash){sessionStorage.removeItem('mv-admin-flash');toast.textContent=flash;toast.hidden=false;setTimeout(()=>toast.hidden=true,7000);}
    const zone=Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC';const current=new URL(location.href);if(document.querySelector('[data-teaching-period]')&&current.searchParams.get('tz')!==zone){current.searchParams.set('tz',zone);location.replace(current.href);return;}document.querySelectorAll('[data-teaching-period-select]').forEach(select=>{const update=()=>select.form.querySelectorAll('[data-teaching-custom]').forEach(label=>{label.hidden=select.value!=='custom';label.querySelector('input').disabled=select.value!=='custom';});select.addEventListener('change',update);update();});document.querySelectorAll('.tm-filter [name="tz"]').forEach(input=>input.value=zone);
    const remembered=sessionStorage.getItem('mv-admin-open');if(remembered){sessionStorage.removeItem('mv-admin-open');const record=document.getElementById(remembered);if(record){record.open=true;record.scrollIntoView({block:'center'});}}
    document.querySelectorAll('form[data-refund-text]').forEach(form=>{const select=form.elements.namedItem('decision'),preview=form.querySelector('[data-decision-preview]');const update=()=>{const text=select.value==='refund'?form.dataset.refundText:select.value==='complete'?form.dataset.completeText:'После выбора здесь появится результат перевода.';preview.textContent=text;form.dataset.confirmText=text;};select.addEventListener('change',update);update();});
    document.querySelectorAll('form.tm-admin-form,form.tcs-dispute').forEach(form=>{
        if(form.dataset.awBound)return;form.dataset.awBound='1';let inFlight=false,confirmed=false;
        form.addEventListener('submit',async event=>{
            event.preventDefault();if(inFlight||!form.reportValidity())return;
            const op=form.elements.namedItem('op')?.value,decision=form.elements.namedItem('decision')?.value;
            if(!confirmed && confirm && (['grant_manager','revoke_manager','suspend','restore','reject'].includes(op)||decision)){
                const record=form.closest('.aw-record')||form.closest('.aw-panel'),name=record?.querySelector('summary strong,h2')?.textContent||'Выбранный объект';
                confirm.querySelector('p').textContent=name+'\n'+(form.dataset.confirmText||form.querySelector('button').textContent.trim())+((form.elements.namedItem('reason')?.value||form.elements.namedItem('comment')?.value)?'\nПричина: '+(form.elements.namedItem('reason')?.value||form.elements.namedItem('comment')?.value):'');
                confirm.showModal();confirm.querySelector('[data-confirm-yes]').onclick=()=>{confirmed=true;confirm.close();form.requestSubmit();};confirm.querySelector('[data-confirm-no]').onclick=()=>confirm.close();return;
            }
            inFlight=true;const button=form.querySelector('button'),status=form.querySelector('[role="status"]');button.disabled=true;if(status)status.textContent='Сохраняем…';
            try{const response=await fetch(form.getAttribute('action'),{method:'POST',body:new FormData(form),credentials:'same-origin',headers:{Accept:'application/json'}});const result=await response.json();if(!result?.success)throw Error(result?.data?.message||'Операция не выполнена.');
                const record=form.closest('.aw-record');if(record)sessionStorage.setItem('mv-admin-open',record.id);sessionStorage.setItem('mv-admin-flash',result.data.message||'Изменения сохранены.');location.reload();
            }catch(error){const message=error.message||'Нет ответа сервера. Обновите данные перед повтором.';if(status)status.textContent=message;if(toast){toast.textContent=message;toast.dataset.error='1';toast.hidden=false;}button.disabled=false;inFlight=false;confirmed=false;}
        });
    });
})();
