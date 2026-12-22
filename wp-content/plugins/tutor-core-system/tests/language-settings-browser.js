const {chromium}=require('playwright'),fs=require('fs'),assert=require('assert');
(async()=>{
    const f=JSON.parse(fs.readFileSync(process.env.MV_LANGUAGE_FIXTURE)),base=f.baseURL.replace(/\/$/,'');
    const browser=await chromium.launch({headless:true,executablePath:process.env.MV_CHROMIUM_PATH||undefined,args:['--no-sandbox']});
    try{
        const context=await browser.newContext({viewport:{width:1440,height:1000}});await context.addCookies([f.cookie]);
        const page=await context.newPage(),errors=[];page.on('pageerror',error=>errors.push(error.message));
        await page.goto(base+'/dashboard/?tutor_tab=profile');const form=page.locator('#tcs-profile-form');await form.waitFor();
        const about=form.locator('#tcs-about'), education=form.locator('#tcs-education'), experience=form.locator('#tcs-experience');
        assert.equal(await about.getAttribute('maxlength'),'1500');
        assert.equal(await education.getAttribute('rows'),'2');
        assert.equal(await experience.getAttribute('type'),'number');
        const experienceWidth=(await experience.boundingBox()).width;
        assert(experienceWidth>=150&&experienceWidth<=200);
        const rate=form.locator('#tcs-rate'),telegram=form.locator('#tcs-telegram');
        assert.equal(await rate.getAttribute('type'),'number');
        const rateWidth=(await rate.boundingBox()).width;
        assert(rateWidth>=150&&rateWidth<=200);
        assert.equal(await education.getAttribute('placeholder'),'Вуз, специальность, год окончания');
        assert(await form.locator('[data-field="subjects"] .tcs-subject-options + .tcs-help').innerText().then(v=>v.startsWith('Для каждого выбранного языка')));
        assert.equal(await form.locator('label[for="tcs-certificates"]').innerText(),'Сертификаты и квалификация — необязательно');
        assert.equal(await form.locator('[data-field="google_meet"] small,[data-field="zoom"] small,[data-field="telegram"] small').count(),0);
        const handle='profile_fixture_'+f.tutor;
        assert.equal(await telegram.getAttribute('type'),'text');await telegram.fill('@'+handle);
        assert(await telegram.evaluate(e=>e.checkValidity()));

        const bio='Учебная биография для проверки сохранения.';
        await about.fill(bio);
        assert.equal(await form.locator('[data-count-for="about"]').innerText(),Array.from(bio).length+' / 1500');
        const group=id=>form.locator('[data-language-settings="'+id+'"]');
        const levels=id=>group(id).locator('.mv-language-levels input:checked').evaluateAll(nodes=>nodes.map(node=>node.value));
        assert.deepEqual(await levels(f.english),['C1','C2']);assert.deepEqual(await levels(f.spanish),['A1','A2']);
        assert.equal(await form.locator('[data-language-settings]:visible').count(),2);
        assert.equal(await form.locator('[name="levels[]"]').count(),0);
        assert(await group(f.english).locator('.mv-native input').isChecked());assert.equal(await group(f.spanish).locator('.mv-native input').isChecked(),false);
        if(process.env.MV_LANGUAGE_SCREENSHOT)await page.screenshot({path:process.env.MV_LANGUAGE_SCREENSHOT,fullPage:true});
        console.log('PASS browser: each language restores its own levels and native setting');
        await form.locator('[name="subjects[]"][value="'+f.spanish+'"]').uncheck();assert.equal(await group(f.spanish).isVisible(),false);
        assert(await group(f.spanish).evaluate(node=>node.disabled));
        await form.locator('[name="subjects[]"][value="'+f.spanish+'"]').check();assert.deepEqual(await levels(f.spanish),['A1','A2']);
        await group(f.spanish).locator('.mv-language-levels input[value="B1"]').check();
        await form.locator('[data-preview-profile]').click();const preview=page.locator('#tcs-profile-preview');
        const text=await preview.innerText();assert(text.includes(bio)&&text.includes('Формат занятий'));assert(text.includes('C1 · C2'));assert(text.includes('A1 · A2 · B1'));
        await preview.locator('[data-close-preview]').click();
        async function save(label){
            const response=page.waitForResponse(r=>r.request().method()==='POST'&&r.url().includes('admin-post.php'));
            await form.getByRole('button',{name:label,exact:true}).click();const data=await (await response).json();assert(data.success,JSON.stringify(data));
            await page.waitForFunction(()=>document.querySelector('[data-profile-status]').dataset.kind==='success');
        }
        await save('Сохранить черновик');await page.reload();assert.equal(await about.inputValue(),bio);assert.equal(await telegram.inputValue(),'https://t.me/'+handle);assert.deepEqual(await levels(f.spanish),['A1','A2','B1']);assert.deepEqual(await levels(f.english),['C1','C2']);
        console.log('PASS browser: language toggle, preview, draft save and reload retain separate choices');
        const publicPage=await browser.newPage();await publicPage.goto(f.profile);const publicText=await publicPage.locator('.mv-profile-details').innerText();
        assert(!publicText.includes('B1'));assert(!(await publicPage.locator('.profile-panel').innerText()).includes(bio));await publicPage.close();
        for(const input of await group(f.spanish).locator('.mv-language-levels input').all())await input.uncheck();
        await form.getByRole('button',{name:'Отправить на модерацию',exact:true}).click();
        assert((await group(f.spanish).locator('[data-error]').innerText()).includes('Выберите хотя бы один уровень'));
        assert.equal(await group(f.english).locator('[data-error]').innerText(),'');
        await group(f.spanish).locator('.mv-language-levels input[value="B1"]').check();await save('Отправить на модерацию');await page.reload();
        assert.deepEqual(await levels(f.spanish),['B1']);assert.deepEqual(await levels(f.english),['C1','C2']);assert.equal(await telegram.inputValue(),'https://t.me/'+handle);
        console.log('PASS browser: draft is private; per-language validation and moderation submission work');
        await page.setViewportSize({width:390,height:844});
        assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'mobile profile overflows');
        assert(await group(f.spanish).isVisible());assert.deepEqual(errors,[]);
        console.log('PASS browser: mobile language controls fit screen; no JavaScript errors');
    }finally{await browser.close();}
    console.log('ALL LANGUAGE SETTINGS BROWSER CHECKS PASSED');
})().catch(error=>{console.error(error);process.exit(1)});
