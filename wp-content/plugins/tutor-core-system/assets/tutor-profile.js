(() => {
    const form=document.getElementById('tcs-profile-form');
    if(!form||form.dataset.bound)return;
    form.dataset.bound='1';
    const status=form.querySelector('[data-profile-status]');
    const unsaved=form.querySelector('[data-unsaved]');
    const photoId=form.elements.namedItem('photo_id');
    const photo=form.querySelector('[data-photo-preview]');
    const placeholder=form.querySelector('[data-photo-placeholder]');
    const remove=form.querySelector('[data-remove-photo]');
    const file=form.querySelector('#tcs-photo-file');
    const dialog=document.getElementById('tcs-profile-preview');
    let uploading=false,saving=false;
    const excluded=new Set(['action','intent','revision','_wpnonce','_wp_http_referer','photo_nonce']);
    function signature(){return JSON.stringify(Array.from(new FormData(form)).filter(([key])=>!excluded.has(key)));}
    function syncLanguages(){
        const selected=new Set(Array.from(form.querySelectorAll('[name="subjects[]"]:checked')).map(node=>node.value));
        form.querySelectorAll('[data-language-settings]').forEach(group=>{group.hidden=!selected.has(group.dataset.languageSettings);group.disabled=group.hidden;});
    }
    syncLanguages();
    let baseline=signature();
    function changed(){
        const dirty=signature()!==baseline;
        unsaved.textContent=uploading?'Фото загружается…':dirty?'Есть несохранённые изменения':'Нет несохранённых изменений';
        form.querySelectorAll('[data-count-for]').forEach(node=>{
            const input=form.elements.namedItem(node.dataset.countFor);
            node.textContent=Array.from(input.value).length+' / '+input.maxLength;
        });
    }
    function busy(){form.querySelectorAll('button[type="submit"],[data-preview-profile], [data-remove-photo]').forEach(button=>button.disabled=uploading||saving);file.disabled=uploading||saving;}
    function clearErrors(){
        form.querySelectorAll('[data-error]').forEach(node=>node.textContent='');
        form.querySelectorAll('[aria-invalid]').forEach(node=>node.removeAttribute('aria-invalid'));
    }
    function showErrors(errors){
        let first;
        Object.entries(errors).forEach(([key,message])=>{
            const input=form.elements.namedItem(['subjects','levels','goals'].includes(key)?key+'[]':key);
            let field=input instanceof RadioNodeList?input[0]:input;
            if(key.startsWith('language_settings.'))field=Array.from(form.querySelectorAll('[data-language-settings]')).find(group=>'language_settings.'+group.dataset.languageSettings===key)?.querySelector('input');
            const node=Array.from(form.querySelectorAll('[data-error]')).find(el=>el.dataset.error===key);
            if(node)node.textContent=message;
            if(field){field.setAttribute('aria-invalid','true');if(field.type!=='hidden')first??=field;}
        });
        first?.focus();
    }
    function paintPhoto(url,id){
        photoId.value=String(id);photo.hidden=!url;placeholder.hidden=!!url;remove.hidden=!id;
        if(url)photo.src=url;else photo.removeAttribute('src');
        changed();
    }
    async function readResponse(response){
        let value;
        try{value=await response.json();}catch{
            throw new Error(response.status===403?'Сессия истекла. Обновите страницу перед повторным сохранением.':'Сервер вернул неожиданный ответ (HTTP '+response.status+'). Данные остались в форме.');
        }
        if(!value||typeof value.success!=='boolean')throw new Error('Не удалось прочитать ответ сервера. Данные остались в форме.');
        return value;
    }
    file.addEventListener('change',async()=>{
        const selected=file.files[0];if(!selected)return;
        const error=form.querySelector('[data-error="photo_id"]');
        error.textContent='';
        if(!['image/jpeg','image/png','image/webp'].includes(selected.type)||selected.size>2097152||selected.size===0){
            error.textContent='Выберите JPG, PNG или WebP до 2 МБ.';file.value='';return;
        }
        uploading=true;busy();changed();error.textContent='Обрабатываем фотографию…';
        try{
            const payload=new FormData();payload.set('action','tcs_profile_photo');payload.set('nonce',form.elements.namedItem('photo_nonce').value);payload.set('photo',selected);
            const response=await readResponse(await fetch(form.dataset.uploadUrl,{method:'POST',body:payload,credentials:'same-origin',headers:{Accept:'application/json'}}));
            if(!response.success)throw new Error(response.data.message||'Не удалось загрузить фото.');
            paintPhoto(response.data.url,response.data.id);error.textContent='';
            status.dataset.kind='success';status.textContent=response.data.message;
        }catch(exception){error.textContent=exception.message||'Не удалось загрузить фотографию. Попробуйте ещё раз.';}
        finally{uploading=false;file.value='';busy();changed();}
    });
    remove.addEventListener('click',()=>{paintPhoto('',0);status.textContent='Фото убрано из редактируемой анкеты. Сохраните изменения.';status.dataset.kind='success';});
    form.addEventListener('input',event=>{
        if(event.target.name==='subjects[]')syncLanguages();
        const language=event.target.closest('[data-language-settings]');
        const key=language?'language_settings.'+language.dataset.languageSettings:event.target.name.replace(/\[\]$/,'');
        const node=Array.from(form.querySelectorAll('[data-error]')).find(el=>el.dataset.error===key);
        if(node)node.textContent='';
        event.target.removeAttribute('aria-invalid');changed();
    });
    window.addEventListener('beforeunload',event=>{if(uploading||signature()!==baseline){event.preventDefault();event.returnValue='';}});
    form.addEventListener('submit',async event=>{
        event.preventDefault();if(uploading||saving)return;
        clearErrors();const intent=['draft','hide'].includes(event.submitter?.value)?event.submitter.value:'submit';
        status.dataset.kind='';status.textContent='';
        const errors={};
        if(intent==='submit'){
            for(const field of form.querySelectorAll('input:not([type="hidden"]):not([type="file"]),textarea')){
                if(!field.checkValidity())errors[field.name]=field.validationMessage;
            }
            if(!form.querySelector('[name="subjects[]"]:checked'))errors.subjects='Выберите хотя бы один язык.';
            if(!form.querySelector('[name="goals[]"]:checked'))errors.goals='Выберите хотя бы одну цель обучения.';
            form.querySelectorAll('[data-language-settings]:not([disabled])').forEach(group=>{
                if(!group.querySelector('.mv-language-levels input:checked'))errors['language_settings.'+group.dataset.languageSettings]='Выберите хотя бы один уровень для этого языка.';
            });
        }
        if(Object.keys(errors).length){showErrors(errors);status.dataset.kind='error';status.textContent='Исправьте отмеченные поля.';return;}
        const payload=new FormData(form);payload.set('intent',intent);
        saving=true;busy();status.textContent=intent==='hide'?'Скрываем анкету…':intent==='draft'?'Сохраняем черновик…':'Отправляем анкету…';
        try{
            const response=await readResponse(await fetch(form.getAttribute('action'),{method:'POST',body:payload,credentials:'same-origin',headers:{Accept:'application/json'}}));
            if(!response.success){showErrors(response.data.errors||{});throw new Error(response.data.message||'Проверьте данные анкеты.');}
            form.elements.namedItem('revision').value=response.data.revision;
            baseline=signature();changed();
            document.querySelectorAll('[data-profile-state]').forEach(node=>node.textContent=response.data.state_label);
            status.dataset.kind='success';status.textContent=response.data.message;
            if(intent==='submit'||intent==='hide'){
                document.querySelector('[data-moderation-reason]')?.remove();
                const link=document.querySelector('[data-public-profile]');if(link)link.hidden=true;
            }
        }catch(exception){status.dataset.kind='error';status.textContent=exception.message||'Не удалось сохранить анкету. Данные остались в форме.';}
        finally{saving=false;busy();}
    });
    form.querySelector('[data-preview-profile]').addEventListener('click',()=>{
        const body=dialog.querySelector('[data-preview-body]');body.replaceChildren();
        const make=(tag,text,className)=>{const node=document.createElement(tag);node.textContent=text;if(className)node.className=className;return node;};
        if(photoId.value!=='0'&&photo.getAttribute('src')){
            const image=document.createElement('img');image.src=photo.src;image.alt='Фотография преподавателя';image.className='tcs-preview-photo';body.append(image);
        }
        const title=make('h2',form.elements.namedItem('title').value||'Имя преподавателя');title.id='tcs-preview-title';body.append(title);
        const names=Array.from(form.querySelectorAll('[name="subjects[]"]:checked')).map(node=>node.closest('label').textContent.trim());
        body.append(make('p',names.join(' · ')||'Языки пока не выбраны','tcs-help'));
        body.append(make('p',(form.elements.namedItem('rate').value||'—')+' BYN / час','tcs-preview-price'));
        const about=form.elements.namedItem('about').value.trim();
        if(about){body.append(make('h3','О себе'));body.append(make('p',about,'tcs-preview-text'));}
        body.append(make('h3','Формат занятий'));
        body.append(make('p',form.elements.namedItem('description').value||'Формат занятий пока не заполнен','tcs-preview-text'));
        const education=form.elements.namedItem('education').value;
        if(education){body.append(make('h3','Образование'));body.append(make('p',education,'tcs-preview-text'));}
        const experience=form.elements.namedItem('experience').value;
        if(experience!==''){body.append(make('h3','Опыт преподавания'));body.append(make('p',experience==='0'?'Менее года':experience+' полных лет'));}
        form.querySelectorAll('[data-language-settings]:not([disabled])').forEach(group=>{
            body.append(make('h3',group.querySelector('legend').textContent));
            const levels=Array.from(group.querySelectorAll('.mv-language-levels input:checked')).map(input=>input.value);
            body.append(make('p','Уровни: '+(levels.join(' · ')||'Пока не выбраны')));
            if(group.querySelector('.mv-native input').checked)body.append(make('p','Носитель языка'));
        });
        const goals=Array.from(form.querySelectorAll('[name="goals[]"]:checked')).map(x=>x.closest('label').textContent.trim());
        if(goals.length)body.append(make('p','Цели: '+goals.join(', ')));
        const certificates=form.elements.namedItem('certificates').value;
        if(certificates){body.append(make('h3','Сертификаты'));body.append(make('p',certificates,'tcs-preview-text'));}
        for(const key of ['certificate_url','video']){
            const value=form.elements.namedItem(key).value;
            if(value)body.append(make('p',(key==='video'?'Видеовизитка: ':'Сертификат: ')+value));
        }
        dialog.showModal();
    });
    dialog.querySelector('[data-close-preview]').addEventListener('click',()=>dialog.close());
    changed();
})();
