'use strict';
// Actual Page, WorkbenchBar and ConsoleShell SSR, canonical assets and native REST/SQLite.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),crypto=require('node:crypto');
const {spawn,spawnSync}=require('node:child_process'),{createInterface}=require('node:readline');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const project=path.resolve(__dirname,'../..'),addon=path.dirname(__dirname),core=path.join(project,'oj-integration-rebuild/oj-platform');
const out=process.env.OJEI_OUTPUT||path.join(project,'_notes/verification/essay-mobile-header-20261205/ui/after');
const before=process.env.OJEI_HEADER_BEFORE||'',baseline=!!before;
fs.mkdirSync(out,{recursive:true});
const sha=f=>crypto.createHash('sha256').update(fs.readFileSync(f)).digest('hex');
const files=['assets/teacher.js','assets/app.css','assets/app.js','tests/teacher-header-browser.cjs','tests/fixtures/teacher-console-shell.php'].map(p=>path.join(addon,p)).concat(['src/Page.php','src/Ui/View/WorkbenchBar.php','resources/ui/css/oj-ui-system.css','resources/ui/js/oj-ui.js'].map(p=>path.join(core,p)));
// Page.php belongs to the addon, not the core.
files[5]=path.join(addon,'src/Page.php');
const hashes=()=>Object.fromEntries(files.map(f=>[path.relative(project,f).replaceAll('\\','/'),sha(f)]));
const result={status:'running',baseline,sourceBefore:hashes(),checks:[],states:[],calls:[],setup:[],pageErrors:[],limits:['Actual production Page -> WorkbenchBar -> ConsoleShell with fixture account/navigation providers. Browser intercepts URLs; no operational site or database is used.','Native REST callbacks, actual Roster and SQLite string-ID fixture. Group gateway/account/AI are explicit fixtures; no external model calls.','Before snapshots preserve the complete matching addon header, workbar and bundled CSS. This is a header/layout regression, not a repeat of the complete grading/engine acceptance.']};
const phpBinary=process.env.PHP_BINARY||'D:/php/php.exe';
const render=spawnSync(phpBinary,[path.join(__dirname,'fixtures/teacher-console-shell.php')],{env:{...process.env,PHP_INI_SCAN_DIR:''},encoding:'utf8',windowsHide:true});
assert.equal(render.status,0,render.stderr);const html=render.stdout;fs.writeFileSync(path.join(out,'actual-console-shell.html'),html);
const php=spawn(phpBinary,['-d','extension=pdo_sqlite',path.join(__dirname,'fixtures/socratic-rpc.php')],{env:{...process.env,PHP_INI_SCAN_DIR:''},windowsHide:true,stdio:['pipe','pipe','pipe']});
const queue=[],stderr=[];php.stderr.on('data',b=>stderr.push(b.toString()));
createInterface({input:php.stdout}).on('line',line=>{const pending=queue.shift();if(pending){try{pending.resolve(JSON.parse(line));}catch(e){pending.reject(e);}}});
php.on('exit',code=>queue.splice(0).forEach(q=>q.reject(Error('PHP exited '+code))));
const rpc=(method,p,body={},query={})=>new Promise((resolve,reject)=>{queue.push({resolve,reject});php.stdin.write(JSON.stringify({actor:1,method,path:p,body,query})+'\n');});
const check=(label,value)=>{assert.ok(value,label);result.checks.push(label);};
let browser,page,context;
const title='중학교 정보 5단원 전체 성취기준과 성취수준에 맞춘 40분 소크라테스 논술 문답 평가';
async function setup(p,body){const r=await rpc('POST',p,body);result.setup.push({p,status:r.status});assert.equal(r.status,200,JSON.stringify(r));return r.body;}
async function create(){
 let s=await setup('/assignments',{title,persona:{subject:'정보',name:'교사',tone:'calm'}});
 s=await setup('/assignments/'+s.id+'/content',{revision:s.revision,title,topic:'생활 속 디지털 참여를 생각하며 자신의 판단과 까닭을 설명하세요.',materials:[{name:'교사용 개념',text:'디지털 환경에서 공동체의 참여 조건을 살펴본다.'}],units:[{id:'u1',kind:'concept',title:'디지털 참여',statement:'참여 조건과 대안을 탐구한다.',public:false,core:true,checked:true}],outOfScope:'',persona:s.persona,confirm:true});
 s=await setup('/assignments/'+s.id+'/criteria',{revision:s.revision,learningGoals:['상황에 맞는 판단을 근거로 설명한다.'],standards:[{code:'9정05-01',text:'디지털 사회의 특성과 변화를 탐구한다.'}],rubric:[{label:'참여 대안',goal:'참여 조건과 실행 가능한 대안을 연결한다.',units:['u1'],standardCodes:['9정05-01'],unobservedScore:2,levels:[{score:0,achievementLevel:'추가 확인',description:'관련 판단을 확인하기 어렵다.'},{score:2,achievementLevel:'기초',description:'관련 조건을 일부 구별한다.'},{score:10,achievementLevel:'충분',description:'참여의 제약과 대안을 근거로 연결한다.'}]}],confirm:true});
 s=await setup('/assignments/'+s.id+'/design',{revision:s.revision,mode:'socratic',limit:null,durationMinutes:40,blueprint:{kind:'socratic',version:1,pacing:{kind:'topic_time',version:1,reviewPercent:10},criteria:[{evidence:'학생의 판단과 실행 가능한 참여 대안을 연결해 확인한다.',publicContext:'학급 작품을 온라인 전시한다. 기기가 없는 친구도 함께 참여하려 한다.'}]},approve:true});
 await setup('/assignments/'+s.id+'/deploy',{revision:s.revision,targets:[{type:'group',id:'group:31'}],opensAt:null,closesAt:'2030-12-31T23:00:00Z'});
 result.assignment=s.id;return s.id;
}
async function open(width,scheme){
 context=await browser.newContext({viewport:{width,height:width<500?844:1000},locale:'ko-KR',isMobile:width<500,hasTouch:width<500,deviceScaleFactor:1,colorScheme:scheme});
 await context.addInitScript(s=>localStorage.setItem('ojp-color-scheme',s),scheme);
 await context.route('**/*',async route=>{
  const req=route.request(),u=new URL(req.url());if(u.hostname!=='header.test')return route.abort('blockedbyclient');
  if(u.pathname.startsWith('/api/')){const call={method:req.method(),p:u.pathname.slice(4),query:Object.fromEntries(u.searchParams),body:req.postDataJSON()||{}};result.calls.push(call);const r=await rpc(call.method,call.p,call.body,call.query);call.status=r.status;return route.fulfill({status:r.status,json:r.body});}
  let f;if(u.pathname.startsWith('/resources/'))f=path.join(core,u.pathname);else if(u.pathname.startsWith('/assets/'))f=path.join(addon,u.pathname);else if(u.pathname.startsWith('/core/'))f=path.join(core,'resources/features/assessment-workflow',u.pathname.slice(6));
  if(baseline&&f){const relative=path.relative(project,f);const old=path.join(before,relative);if(fs.existsSync(old))f=old;}
  if(f&&fs.existsSync(f))return route.fulfill({path:f,contentType:f.endsWith('.css')?'text/css':f.endsWith('.js')?'text/javascript':f.endsWith('.svg')?'image/svg+xml':f.endsWith('.woff2')?'font/woff2':'application/octet-stream'});
  if(u.pathname==='/teacher')return route.fulfill({contentType:'text/html; charset=utf-8',body:html});
  return route.fulfill({status:404,body:''});
 });
 page=await context.newPage();page.setDefaultTimeout(15000);page.on('pageerror',e=>result.pageErrors.push(e.message));
}
async function visit(id,step){
 await page.goto('https://header.test/teacher'+(id?'?assignment_id='+id+'&step='+step:''));
 await page.waitForFunction(()=>document.querySelector('[data-ojei-title]')?.textContent!=='평가를 여는 중'&&document.querySelector('.ojei-content')?.childElementCount>0);
 await page.locator('[data-ojp-assessment-width]').waitFor();
 await page.evaluate(()=>document.fonts.ready);await page.waitForTimeout(60);
}
async function metrics(){return page.evaluate(()=>{
 const q=s=>document.querySelector(s),r=n=>{if(!n)return null;const x=n.getBoundingClientRect(),c=getComputedStyle(n);return{x:x.x,y:x.y,width:x.width,height:x.height,bottom:x.bottom,right:x.right,display:c.display,marginBottom:c.marginBottom,fontSize:c.fontSize,lineHeight:c.lineHeight,textDecoration:c.textDecorationLine,padding:c.padding,minHeight:c.minHeight,hidden:n.hidden};};
 const h=q('[data-ojei-header]'),controls=[...h.querySelectorAll('a,button,summary')].filter(n=>n.getClientRects().length&&!n.closest('[hidden]')&&(!n.closest('details:not([open])')||(n.tagName==='SUMMARY'&&n.parentElement===n.closest('details:not([open])'))));
 return{viewport:innerWidth,documentWidth:document.documentElement.scrollWidth,scheme:document.documentElement.dataset.ojpScheme,coarse:matchMedia('(pointer:coarse)').matches,console:!!q('.ojp-console-main'),header:r(h),outer:r(q('.ojp-addon-heading')),title:r(q('[data-ojei-title]')),titleText:q('[data-ojei-title]').textContent,back:r(q('[data-ojei-back]')),returnRow:r(q('[data-ojei-return-row]')||q('.ojei-header-return')),tools:r(q('.ojei-header-tools')),nav:r(q('[data-ojp-teacher-phases]')),orphan:[...q('.ojp-console-main').querySelectorAll('.ojp-workbar-back')].length,widthCount:q('.ojp-console-main').querySelectorAll('[data-ojp-assessment-width]').length,controls:controls.map(n=>({text:n.textContent.trim(),role:n.tagName,rect:r(n)})),widthInSlot:!!q('[data-ojp-workbar-secondary] [data-ojp-assessment-width]')};
 });}
async function inspect(width,scheme,step,id){
 await visit(id,step);const m=await metrics();result.states.push({width,scheme,step,...m});
 const name=width+' '+scheme+' '+step;
 check(name+' uses actual ConsoleShell, theme and one width control',m.console&&m.scheme===scheme&&m.widthCount===1);
 if(baseline)return;
 check(name+' has no orphan console arrow and immutable width slot',m.orphan===0&&m.widthInSlot);
 check(name+' title fills its own header row',Math.abs(m.title.x-m.header.x)<1&&Math.abs(m.title.width-m.header.width)<1);
 check(name+' hidden return remains absent on lists',id?!m.back.hidden&&m.back.bottom<=m.title.y+1:m.returnRow.hidden&&m.returnRow.display==='none'&&m.back.hidden);
 check(name+' title and controls stay inside viewport',m.title.right<=width+1&&m.controls.every(c=>c.rect.x>=-1&&c.rect.right<=width+1));
 check(name+' own header has no duplicate bottom margin',m.header.marginBottom==='0px');
 check(name+' controls preserve density/touch targets',m.controls.every(c=>c.rect.height>=(m.coarse?44:32)-.5));
 check(name+' return is a painted button, without underline',!id||(m.back.textDecoration==='none'&&await page.locator('[data-ojei-back]').evaluate(n=>n.classList.contains('ojp-button')&&getComputedStyle(n).borderTopStyle==='solid')));
 check(name+' long assessment title remains exact',id?m.titleText===title:m.titleText==='논술 문답 평가');
 if(width<500)check(name+' mobile title uses 20px',m.title.fontSize==='20px');
 check(name+' no horizontal document overflow',m.documentWidth<=width+1);
 if(id)check(name+' seven original phase controls remain',await page.locator('[data-ojp-teacher-phases] > [data-step]').count()===7);
 if(step==='overview'){
  const options=page.locator('[data-ojei-actions] summary');await options.focus();await page.keyboard.press('Enter');check(name+' options open with keyboard',await options.evaluate(n=>n.parentElement.open));check(name+' opened options remain inside viewport',await page.locator('[data-ojei-actions] .ojei-more-items').evaluate(n=>{const r=n.getBoundingClientRect();return r.x>=0&&r.right<=innerWidth;}));await page.keyboard.press('Escape');check(name+' Escape restores option trigger',await options.evaluate(n=>!n.parentElement.open&&document.activeElement===n));
  const ys=m.controls.filter(c=>['평가 옵션','새로고침','↔'].includes(c.text)).map(c=>c.rect.y+c.rect.height/2);check(name+' common option refresh and width stay in one centered tool row',ys.length===3&&Math.max(...ys)-Math.min(...ys)<1);
 }
}
async function main(){
 const id=await create();browser=await chromium.launch({headless:true,executablePath:process.env.CHROMIUM_PATH||'C:/Program Files/Google/Chrome/Application/chrome.exe'});
 const widths=baseline?[390,1440]:[320,390,768,1440],schemes=baseline?['light']:['light','dark'];
 for(const width of widths)for(const scheme of schemes){
  await open(width,scheme);
  for(const step of baseline?['overview']:['overview','goals','design','review','deploy','submissions','grading','report']){
   console.log('Header '+width+' '+scheme+' '+step);await inspect(width,scheme,step,id);
   if(step==='overview')await page.screenshot({path:path.join(out,'assessment-'+width+'-'+scheme+'.png'),fullPage:true});
  }
  if(!baseline){
   // Same-page step rendering replaces dynamic actions, never the platform-owned width control.
   await page.evaluate(()=>{window.headerWidthNode=document.querySelector('[data-ojp-assessment-width]');});
   await page.locator('[data-ojp-teacher-phases] [data-step=design]').click();await page.waitForFunction(()=>document.querySelector('[data-ojei-view]')?.dataset.ojeiView==='design');
   check(width+' '+scheme+' step change preserves exact width-button node',await page.evaluate(()=>headerWidthNode===document.querySelector('[data-ojp-assessment-width]')));
   const widthButton=page.locator('[data-ojp-assessment-width]');await widthButton.focus();await page.keyboard.press('Enter');check(width+' '+scheme+' width Enter still activates original core behavior',await widthButton.getAttribute('aria-pressed')==='true');await page.keyboard.press('Space');check(width+' '+scheme+' width Space restores standard mode',await widthButton.getAttribute('aria-pressed')==='false');
   await inspect(width,scheme,'list',0);await page.screenshot({path:path.join(out,'list-'+width+'-'+scheme+'.png'),fullPage:true});
   const library=page.getByRole('button',{name:'자료·루브릭 보관함',exact:true});await library.click();await page.getByRole('dialog',{name:'자료·루브릭 보관함',exact:true}).waitFor();await page.keyboard.press('Escape');check(width+' '+scheme+' library closes and returns focus',await library.evaluate(n=>document.activeElement===n));
   await page.getByRole('button',{name:'보관된 평가',exact:true}).click();await page.getByRole('table',{name:'보관된 평가 목록',exact:true}).waitFor();
   const archived=await metrics();result.states.push({width,scheme,step:'archived',...archived});check(width+' '+scheme+' archive keeps hidden return and width control',archived.returnRow.hidden&&archived.returnRow.display==='none'&&archived.widthInSlot&&archived.widthCount===1);
  }
  await context.close();
 }
 check('No page script errors',result.pageErrors.length===0);
 const mutations=result.calls.filter(c=>c.method!=='GET'&&!['report.read','read','ai.routing'].includes(c.body.action));check('Header navigation, menus and width switching produce no mutations',mutations.length===0);
 result.status='passed';
}
main().catch(async e=>{result.status='failed';result.error=e.stack;process.exitCode=1;if(page&&!page.isClosed())await page.screenshot({path:path.join(out,'failure.png'),fullPage:true}).catch(()=>{});}).finally(async()=>{await browser?.close();php.stdin.end();php.kill();result.stderr=stderr;result.sourceAfter=hashes();result.sourceStable=JSON.stringify(result.sourceBefore)===JSON.stringify(result.sourceAfter);fs.writeFileSync(path.join(out,'results.json'),JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({status:result.status,checks:result.checks.length,states:result.states.length,error:result.error,sourceStable:result.sourceStable}));});
