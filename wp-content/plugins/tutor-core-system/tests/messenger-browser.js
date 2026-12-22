/** Browser contract test with simulated transport; real DB access is tested separately in messenger-integration.php. */
const {chromium}=require('playwright'),fs=require('fs'),path=require('path'),assert=require('assert/strict');
const plugin=path.resolve(__dirname,'..'),theme=path.resolve(plugin,'../../themes/tutor-market-theme');
const php=fs.readFileSync(path.join(plugin,'includes/Messenger.php'),'utf8');
const markup=php.split("return '<div class=\"mv-messenger\"")[1].split("</noscript></div>';")[0];
const source=fs.readFileSync(path.join(plugin,'assets/messenger.js'),'utf8');
const css=['assets/tutor-dashboard.css','assets/messenger.css'].map(p=>fs.readFileSync(path.join(plugin,p),'utf8')).join('\n');
const themeCss=fs.readFileSync(path.join(theme,'style.css'),'utf8')+'\n'+fs.readFileSync(path.join(theme,'assets/tutor-workspace.css'),'utf8');
const state=[],events=[{id:1,key:'0:1',kind:0,event:true,title:'Забронировано занятие',created_at:'2026-01-01T10:00:00Z',price:'45.00 BYN',start_at:'2026-01-02T10:00:00Z',end_at:'2026-01-02T11:00:00Z'}],people={1:{id:1,name:'Алина Ветрова',role:'student',photo:''},2:{id:2,name:'Елена Соколова',role:'tutor',photo:'',profile_url:'/tutor/elena/',languages:['Английский']}};
const now=()=>new Date().toISOString();
let failFirst=false,extraContacts=[];
async function main(){
 const b=await chromium.launch({executablePath:process.env.MV_CHROMIUM_PATH||'/usr/bin/chromium',headless:true,args:['--no-sandbox']});
 try{
  async function page(user,width,peer){
   const context=await b.newContext({viewport:{width,height:800}});
   const p=await context.newPage();p.on('pageerror',e=>{throw e;});
   await p.route('https://mv.test/**',async route=>{
    const req=route.request();
    if(req.url().endsWith('/api')){
     const x=req.postDataJSON(),other=user===1?2:1;
     const unread=()=>state.filter(m=>m.recipient===user&&!m.read).length;
     const msg=m=>({id:m.id,key:'4:'+m.id,kind:4,mine:m.sender===user,body:m.body,created_at:m.at,read:m.read});
     let result;
     if(x.action==='contacts') {
      const current={...people[other],group:unread()?'unread':state.length?'dialog':events.length?'contact':'catalog',last_id:state.at(-1)?.id||0,preview:state.at(-1)?.body||'',mine:state.at(-1)?.sender===user,created_at:state.at(-1)?.at||events.at(-1)?.created_at||'',unread:unread()};
      const visible=state.length||events.length;
      const match=p=>!x.search||[p.name,...(p.languages||[])].join(' ').toLowerCase().includes(x.search.toLowerCase());
      result={contacts:[...(visible?[current]:[]),...(user===1?extraContacts:[])].filter(match),next:0,unread:unread()};
     }
     if(x.action==='timeline') result={person:people[other],can_send:true,entries:[...events,...state.map(msg)],next:null,read_through:Math.max(0,...state.filter(m=>m.sender===user&&m.read).map(m=>m.id))};
     if(x.action==='read'){state.filter(m=>m.recipient===user&&m.id<=x.through).forEach(m=>m.read=true);result={unread:unread()};}
     if(x.action==='send'){
      let m=state.find(m=>m.sender===user&&m.key===x.key);
      if(!m){m={id:state.length+1,sender:user,recipient:other,key:x.key,body:x.body,at:now(),read:false};state.push(m);}
      if(failFirst){failFirst=false;await route.fulfill({status:503,contentType:'application/json',body:JSON.stringify({message:'Нет связи'})});return;}
      result={message:msg(m)};
     }
     if(x.action==='unread')result={unread:unread()};
     await route.fulfill({contentType:'application/json',body:JSON.stringify(result)});return;
    }
    const html='<div class="mv-messenger"'+markup.replace("'.$peer.'",String(peer)).replace("'.self::role($user).'",user===1?'student':'tutor').replace(/placeholder="[^"]*"/,'placeholder="Поиск"')+'</noscript></div>';
    await route.fulfill({contentType:'text/html',body:'<!DOCTYPE html><html lang="ru"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'+themeCss+'\n'+css+'</style><body><main class="container tm-tutor-workspace"><div class="tcs-tutor-shell"><aside class="tcs-tutor-sidebar"><nav><a>Обзор</a><a>Сообщения <span class="mv-msg-count" data-mv-unread hidden></span></a></nav></aside><div class="tcs-tutor-content"><h1>Сообщения</h1>'+html+'</div></div></main><span hidden data-mv-message-config=\'{"url":"/api","nonce":"test"}\'></span><script>'+source+'</script></body></html>'});
   });
   await p.goto('https://mv.test/dashboard/');return p;
  }
  const bookingEvent=events.pop();
  const direct=await page(1,1280,2);
  await direct.locator('[data-msg-form]').waitFor({state:'visible'});
  await direct.locator('.mv-msg-list-empty').waitFor();
  assert.equal(await direct.locator('.mv-msg-dialog').count(),0);
  await direct.context().close();
  events.push(bookingEvent);
  const student=await page(1,1280,0);
  await student.locator('.mv-msg-dialog').waitFor();
  assert.equal(await student.locator('.mv-msg-group').count(),0);
  extraContacts=[{id:3,name:'Новая запись',group:'contact',last_id:0,created_at:'2026-04-04T10:00:00Z',unread:0},{id:4,name:'Старый диалог',group:'unread',last_id:4,created_at:'2026-02-02T10:00:00Z',unread:1},{id:5,name:'Каталог',group:'catalog',last_id:0,created_at:'',unread:0}];
  await student.locator('[data-msg-search]').fill(' ');
  await student.waitForFunction(()=>document.querySelectorAll('.mv-msg-dialog').length===3);
  assert.deepEqual(await student.locator('.mv-msg-dialog').evaluateAll(nodes=>nodes.map(n=>n.dataset.peer)),['3','4','2']);
  assert.equal(await student.locator('.mv-msg-group').count(),0);
  assert.equal(await student.getByText('Каталог',{exact:true}).count(),0);
  extraContacts=[];
  await student.locator('[data-msg-search]').fill('не существует');
  await student.getByText('Ничего не найдено.').waitFor();
  await student.locator('[data-msg-search]').fill('Английский');
  await student.locator('.mv-msg-dialog').waitFor();
  assert.equal(await student.locator('.mv-msg-entry a').getAttribute('href'),'/tutor/elena/');
  await student.locator('.mv-msg-dialog').click();
  const chip=student.locator('.mv-msg-event-chip');
  await chip.waitFor({state:'visible'});
  assert.match(await chip.innerText(),/Запись.*45 Br/);
  assert.equal(await student.locator('.mv-msg-event-info').isVisible(),false);
  assert.ok((await chip.boundingBox()).height<=28);
  assert.ok(await chip.evaluate(el=>Math.abs(el.getBoundingClientRect().left-el.closest('[data-msg-items]').getBoundingClientRect().left)<2));
  await chip.click();
  await student.getByText('Забронировано занятие',{exact:true}).waitFor({state:'visible'});
  await chip.click();
  assert.equal(await student.locator('.mv-msg-event-info').isVisible(),false);
  await student.locator('[data-msg-form]').waitFor({state:'visible'});
  failFirst=true;
  const text='Привет! <img src=x onerror=alert(1)>\nКогда урок?';
  await student.locator('textarea').fill(text);
  await student.getByRole('button',{name:'Отправить'}).click();
  await student.locator('[data-msg-status]').filter({hasText:'Текст сохранён'}).waitFor();
  assert.equal(await student.locator('textarea').inputValue(),text);
  await student.getByRole('button',{name:'Отправить'}).click();
  await student.locator('.mv-msg-bubble').filter({hasText:'Когда урок?'}).waitFor();
  assert.equal(state.length,1);assert.equal(await student.locator('.mv-msg-body img').count(),0);
  console.log('PASS browser: retry is idempotent and HTML remains literal text');
  const tutor=await page(2,390,0);
  await tutor.locator('.mv-msg-dialog').waitFor();
  const badge=tutor.locator('[data-mv-unread]');
  await badge.waitFor({state:'visible'});
  assert.equal(await badge.innerText(),'1');
  assert.equal(await badge.evaluate(e=>getComputedStyle(e).backgroundColor),'rgb(255, 219, 89)');
  assert.equal(await badge.evaluate(e=>e.closest('a').classList.contains('mv-msg-has-unread')),true);
  assert.equal(await tutor.locator('[data-msg-thread]').isVisible(),false);
  await tutor.locator('.mv-msg-dialog').click();
  await tutor.locator('[data-msg-form]').waitFor({state:'visible'});
  await tutor.locator('.mv-msg-body').filter({hasText:'Когда урок?'}).waitFor();
  await badge.waitFor({state:'hidden'});
  assert.equal(await badge.evaluate(e=>e.closest('a').classList.contains('mv-msg-has-unread')),false);
  await tutor.locator('textarea').fill('Завтра в 17:00.');
  await tutor.getByRole('button',{name:'Отправить'}).click();
  await student.locator('.mv-msg-body').filter({hasText:'Завтра в 17:00.'}).waitFor({timeout:15000});
  await student.locator('.mv-msg-receipt').filter({hasText:'✓✓'}).waitFor({timeout:15000});
  assert.equal(await tutor.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
  await tutor.locator('[data-msg-back]').click();
  await tutor.locator('[data-msg-list]').waitFor({state:'visible'});
  assert.equal(await tutor.locator('[data-msg-thread]').isVisible(),false);
  console.log('PASS browser: two-way messaging, read receipt and mobile navigation');
  if(process.env.MV_MESSAGE_SCREENSHOT)await student.screenshot({path:process.env.MV_MESSAGE_SCREENSHOT,fullPage:true});
 }finally{await b.close();}
}
main().catch(e=>{console.error(e);process.exit(1);});
