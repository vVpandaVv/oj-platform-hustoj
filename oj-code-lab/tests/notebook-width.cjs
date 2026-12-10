'use strict';
// Real PHP notebooks + PublicShell parent boundary + actual platform/add-on CSS.
const fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto'),assert=require('node:assert/strict');
const {spawn}=require('node:child_process');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const root=path.resolve(__dirname,'..'),before=process.argv.includes('--before');
const out=process.env.OCL_WIDTH_OUTPUT||path.resolve(root,'../_notes/verification/workspace-navigation-focus-20261206/codelab/browser');
const port=Number(process.env.OCL_PROJECTS_PORT||33563),origin='http://127.0.0.1:'+port;
fs.mkdirSync(out,{recursive:true});
const report={status:'running',phase:before?'before':'after',scope:'Actual PHP notebooks, public main/shell markup and shipped platform/add-on CSS. REST and fast execution are fixtures; real Python checked separately.',checks:[],cases:[],errors:[],sourceSha256:{}};
for(const f of ['src/Addon/Notebook_Shell.php','resources/js/lab.js','resources/css/lab.css'])report.sourceSha256[f]=crypto.createHash('sha256').update(fs.readFileSync(path.join(root,f))).digest('hex');
const fixture=spawn(process.execPath,[path.join(__dirname,'projects-browser-server.cjs')],{cwd:root,env:{...process.env,OCL_PROJECTS_PORT:String(port)},windowsHide:true,stdio:['ignore','pipe','pipe']});
let fixtureLog='',browser;fixture.stdout.on('data',d=>fixtureLog+=d);fixture.stderr.on('data',d=>fixtureLog+=d);
const metric=page=>page.evaluate(()=>{const notebook=document.querySelector('[data-ocl-lab]'),shell=notebook.closest('.ojp-shell'),main=notebook.closest('.ojp-public-main'),r=notebook.getBoundingClientRect(),b=document.querySelector('[data-action="notebook-width"]');return {width:r.width,left:r.left,right:r.right,viewport:innerWidth,overflow:document.documentElement.scrollWidth-innerWidth,rootMax:getComputedStyle(notebook).maxWidth,shellMax:getComputedStyle(shell).maxWidth,mainPadding:getComputedStyle(main).paddingInline,marker:notebook.getAttribute('data-ojp-layout'),contentMarker:notebook.hasAttribute('data-ojp-content-layout'),pressed:b.getAttribute('aria-pressed'),label:b.textContent.trim(),scrollY:scrollY,menuOpen:document.querySelector('.ocl-workbar-menu').open};});
async function ready(){for(let i=0;i<100;i++){try{if((await fetch(origin+'/lab')).ok)return;}catch{}if(fixture.exitCode!==null)throw Error(fixtureLog);await new Promise(r=>setTimeout(r,100));}throw Error('fixture did not start');}
(async()=>{try{
 await ready();browser=await chromium.launch({headless:true,...(process.env.OCL_BROWSER_EXECUTABLE?{executablePath:process.env.OCL_BROWSER_EXECUTABLE}:{})});
 const dimensions=before?[[1440,'light'],[390,'dark'],[1920,'light']]:[320,390,768,1440,1920].flatMap(w=>['light','dark'].map(t=>[w,t]));
 for(const mode of ['lab','project'])for(const [width,theme]of dimensions){
  const context=await browser.newContext({viewport:{width,height:900},colorScheme:theme});const page=await context.newPage();page.on('pageerror',e=>report.errors.push(String(e)));
  const notebookPath=mode==='project'?'/api/my-projects/00000000-0000-4000-8000-000000000001':'/api/notebook';let book={formatVersion:2,revision:1,cells:[{id:'free',type:'code',code:'print("폭 전환")',outputs:[]}]};
  if(mode==='lab')await page.route('**/api/notebook',async route=>{if(route.request().method()==='PUT'){const body=route.request().postDataJSON();assert.equal(body.revision,book.revision);book={...body,revision:book.revision+1};return route.fulfill({json:{revision:book.revision,formatVersion:2,updatedAt:'2026-12-06 18:00:00'}});}return route.fulfill({json:book});});
  await page.goto(origin+(mode==='project'?'/project?id=00000000-0000-4000-8000-000000000001&':'/lab?')+'host=public&scheme='+theme);
  await page.waitForFunction(()=>document.querySelector('.ocl-code:not([readonly])')&&!document.querySelector('[data-action="save"]').disabled);await page.evaluate(()=>document.fonts.ready);
  const notebook=page.locator('[data-ocl-lab]'),editor=await page.locator('.ocl-code:not([readonly])').first().elementHandle();
  await editor.fill('print("폭 전환 중에도 코드 보존")');const menu=page.locator('.ocl-workbar-menu');await menu.locator('summary').scrollIntoViewIfNeeded();const old=await metric(page),name=mode+'-'+width+'-'+theme;
  assert(await notebook.evaluate(el=>!!el.closest('.ojp-public-main .ojp-shell')&&document.body.classList.contains('ojp-app')),'real public parent boundary missing');
  await page.screenshot({path:path.join(out,name+'-normal.png'),fullPage:true});
  const toggle=page.locator('[data-action="notebook-width"]');await menu.locator('summary').click();await toggle.click();const wide=await metric(page);
  await page.screenshot({path:path.join(out,name+'-wide.png'),fullPage:true});
  if(!before){
   assert.equal(wide.pressed,'true');assert.equal(wide.label,'기본 폭으로');assert.equal(wide.marker,'wide');assert(wide.contentMarker);assert.equal(wide.menuOpen,false);
   assert(wide.width>old.width+8,name+' actual width did not increase: '+JSON.stringify({old,wide}));assert.equal(wide.overflow,0);assert.equal(wide.rootMax,'none');assert.equal(wide.shellMax,'none');
   assert(await menu.locator('summary').evaluate(el=>document.activeElement===el),name+' menu focus return');assert.equal(wide.scrollY,old.scrollY,name+' unexpected page jump');
   assert(await editor.evaluate(el=>el.isConnected&&el.value==='print("폭 전환 중에도 코드 보존")'),name+' editor/value lost');
   const gaps=await page.locator('.ocl-cell-toolbar,footer.ocl-cell-insert').evaluateAll(nodes=>nodes.map(el=>parseFloat(getComputedStyle(el).gap)));assert(gaps.every(g=>g>=8),name+' touching cell controls');
   await menu.locator('summary').click();await toggle.click();const restored=await metric(page);
   assert.equal(restored.pressed,'false');assert.equal(restored.label,'넓게 보기');assert.equal(restored.marker,null);assert.equal(restored.contentMarker,false);assert(Math.abs(restored.width-old.width)<1);assert.equal(restored.menuOpen,false);assert.equal(restored.overflow,0);
   const saved=page.waitForResponse(r=>new URL(r.url()).pathname===notebookPath&&r.request().method()==='PUT');await page.locator('[data-action="save"]').click();const response=await saved;assert.equal(response.status(),200);assert(response.request().postDataJSON().cells.some(c=>c.code==='print("폭 전환 중에도 코드 보존")'));
   await page.locator('.ocl-code:not([readonly])').first().locator('xpath=ancestor::*[@data-cell-id]').locator('.ocl-btn-run').click();await page.waitForFunction(()=>[...document.querySelectorAll('.ocl-output')].some(el=>el.textContent.includes('로컬 UI 실행 확인')));
   report.checks.push(name+' real width/restore/menu/focus/editor/save/run');report.cases.push({name,normal:old,wide,restored});
  }else report.cases.push({name,normal:old,wide,observedWidthDelta:wide.width-old.width});
  await context.close();
 }
 assert.deepEqual(report.errors,[]);report.status='passed';console.log('Notebook width: '+report.cases.length+' actual public-shell cases / '+report.checks.length+' checks; '+report.phase);
}catch(error){report.status='failed';report.error=error.stack;console.error(error);process.exitCode=1;}finally{fs.writeFileSync(path.join(out,'result.json'),JSON.stringify(report,null,2)+'\n');fs.writeFileSync(path.join(out,'fixture.log'),fixtureLog);if(browser)await browser.close();fixture.kill();}})();
