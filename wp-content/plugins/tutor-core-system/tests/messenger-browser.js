/** Browser contract test with simulated transport; real DB access is tested separately in messenger-integration.php. */
const {chromium}=require('playwright'),fs=require('fs'),path=require('path'),assert=require('assert/strict');
const plugin=path.resolve(__dirname,'..'),theme=path.resolve(plugin,'../../themes/tutor-market-theme');
const php=fs.readFileSync(path.join(plugin,'includes/Messenger.php'),'utf8');
const markup=php.split("return '<div class=\"mv-messenger\"")[1].split("</noscript></div>';")[0];
const source=fs.readFileSync(path.join(plugin,'assets/messenger.js'),'utf8');
const css=['assets/tutor-dashboard.css','assets/messenger.css'].map(p=>fs.readFileSync(path.join(plugin,p),'utf8')).join('\n');
const themeCss=fs.readFileSync(path.join(theme,'style.css'),'utf8');
const state=[],people={1:{id:1,name:'Алина Ветрова',role:'student',photo:''},2:{id:2,name:'Елена Соколова',role:'tutor',photo:''}};
const now=()=>new Date().toISOString();
let failFirst=false;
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
     const msg=m=>({id:m.id,mine:m.sender===user,body:m.body,created_at:m.at,read:m.read});
     let result;
     if(x.action==='list') result={dialogs:state.length?[{...people[other],last_id:state.at(-1).id,preview:state.at(-1).body,mine:state.at(-1).sender===user,created_at:state.at(-1).at,unread:unread()}]:[],next:0,unread:unread()};
     if(x.action==='thread') result={person:people[other],can_send:true,messages:state.filter(m=>!x.after||m.id>x.after).map(msg),more:false,read_through:Math.max(0,...state.filter(m=>m.sender===user&&m.read).map(m=>m.id))};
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
    const html='<div class="mv-messenger"'+markup.replace("'.$peer.'",String(peer))+'</noscript></div>';
    await route.fulfill({contentType:'text/html',body:'<!DOCTYPE html><html lang="ru"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'+themeCss+'\n'+css+'</style><body><main class="container"><div class="tcs-tutor-shell"><aside class="tcs-tutor-sidebar"><nav><a>Обзор</a><a aria-current="page">Сообщения <span class="mv-msg-count" data-mv-unread hidden></span></a></nav></aside><div class="tcs-tutor-content"><h1>Сообщения</h1>'+html+'</div></div></main><span hidden data-mv-message-config=\'{"url":"/api","nonce":"test"}\'></span><script>'+source+'</script></body></html>'});
   });
   await p.goto('https://mv.test/dashboard/');return p;
  }
  const student=await page(1,1280,2);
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
  assert.equal(await tutor.locator('[data-msg-thread]').isVisible(),false);
  await tutor.locator('.mv-msg-dialog').click();
  await tutor.locator('[data-msg-form]').waitFor({state:'visible'});
  await tutor.locator('.mv-msg-body').filter({hasText:'Когда урок?'}).waitFor();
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
