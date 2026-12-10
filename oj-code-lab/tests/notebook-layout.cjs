'use strict';
// Actual PHP page handlers, platform stylesheet/.ojp-app, and shipped add-on assets.
// Local REST state and fast execution are fixtures; real Python is checked separately.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const {spawn}=require('node:child_process');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const root=path.resolve(__dirname,'..');
const out=process.env.OCL_LAYOUT_OUTPUT||path.resolve(root,'../_notes/verification/notebook-spacing-toolbar-20261206/browser');
const before=process.argv.includes('--before');
const port=Number(process.env.OCL_PROJECTS_PORT||33461),origin='http://127.0.0.1:'+port;
const version=fs.readFileSync(path.join(root,'oj-code-lab.php'),'utf8').match(/^ \* Version: (\S+)/m)[1];
fs.mkdirSync(out,{recursive:true});
const report={status:'running',phase:before?'before':'after',scope:'Actual shipped PHP markup/CSS/JS and platform CSS under .ojp-app; REST and fast execution are fixtures.',version,checks:[],cases:[],errors:[]};
const fixture=spawn(process.execPath,[path.join(__dirname,'projects-browser-server.cjs')],{cwd:root,env:{...process.env,OCL_PROJECTS_PORT:String(port)},stdio:['ignore','pipe','pipe']});
let fixtureLog='';fixture.stdout.on('data',d=>fixtureLog+=d);fixture.stderr.on('data',d=>fixtureLog+=d);
const pass=name=>report.checks.push(name);
const initial=n=>Array.from({length:n},(_,i)=>({id:'layout-'+i,type:i===1?'text':'code',role:'work',locked:false,code:i===1?'노트북 기록':'print("셀 '+i+'")',outputs:[]}));
let browser;
async function ready(){for(let i=0;i<100;i++){if(fixture.exitCode!==null)throw Error(fixtureLog);try{if((await fetch(origin+'/lab')).ok)return;}catch{}await new Promise(r=>setTimeout(r,100));}throw Error('Fixture not ready: '+fixtureLog);}
async function open(mode,width,theme,count,longTitle=false){
  const context=await browser.newContext({viewport:{width,height:900},colorScheme:theme});
  const page=await context.newPage();page.on('pageerror',e=>report.errors.push(String(e)));
  let book={formatVersion:mode==='project'?3:2,revision:0,cells:initial(count)},writes=[];
  await page.route('**/api/**',async route=>{
    const request=route.request(),p=new URL(request.url()).pathname;
    const target=mode==='project'?'/api/my-projects/00000000-0000-4000-8000-000000000001':'/api/notebook';
    if(p!==target)return route.continue();
    if(request.method()==='GET'){
      let payload=mode==='project'?await (await route.fetch()).json():{};
      payload={...payload,...book};
      if(payload.project&&longTitle)payload.project.title='조건과 반복으로 만드는 아주 긴 프로젝트 제목 · 학급 공동 탐구 노트북';
      return route.fulfill({json:payload});
    }
    if(request.method()==='PUT'){
      const body=request.postDataJSON();writes.push(body);
      if(body.revision!==book.revision)return route.fulfill({status:409,json:{message:'다른 탭에서 바뀌었습니다.'}});
      book={...book,...body,revision:book.revision+1};
      return route.fulfill({json:{revision:book.revision,formatVersion:book.formatVersion,updatedAt:'2026-12-06 12:00:00'}});
    }
    return route.continue();
  });
  await page.goto(origin+(mode==='project'?'/project?id=00000000-0000-4000-8000-000000000001&':'/lab?')+'scheme='+theme);
  await page.waitForFunction(()=>document.querySelector('[data-action="save"]')&&!document.querySelector('[data-action="save"]').disabled&&document.querySelectorAll('[data-cell-id]').length>0);
  await page.evaluate(()=>document.fonts.ready);
  return {context,page,writes,getBook:()=>book};
}
async function metrics(page){return page.evaluate(()=>{
  const css=el=>{const s=getComputedStyle(el),r=el.getBoundingClientRect();return {display:s.display,gap:s.gap,padding:s.padding,minHeight:s.minHeight,height:r.height,width:r.width,top:r.top,bottom:r.bottom,left:r.left,right:r.right,border:s.borderTopWidth,background:s.backgroundColor,decoration:s.textDecorationLine};};
  const main=document.querySelector('[data-field="cells"]'),cells=[...main.querySelectorAll('[data-cell-id]')];
  return {viewport:innerWidth,overflow:document.documentElement.scrollWidth-innerWidth,platform:document.body.classList.contains('ojp-app')&&!![...document.styleSheets].find(s=>s.href&&new URL(s.href).pathname==='/platform.css'),theme:document.documentElement.dataset.ojpScheme,controls:[...main.children].filter(e=>e.classList.contains('ocl-cell-insert')).length,footer:document.querySelectorAll('footer.ocl-cell-insert').length,cells:cells.length,trailingInsert:!!main.lastElementChild?.classList.contains('ocl-cell-insert'),gap:cells.length>1?cells[1].getBoundingClientRect().top-cells[0].getBoundingClientRect().bottom:null,header:css(document.querySelector('.ocl-workbar')),identity:css(document.querySelector('.ocl-notebook-identity')),execution:css(document.querySelector('.ocl-execution-line')),actions:[...document.querySelectorAll('.ocl-notebook-actions>:is(a,button),.ocl-workbar-menu>summary')].map(css),targets:[...document.querySelectorAll('.ocl-notebook-actions>:is(a,button),.ocl-workbar-menu>summary,.ocl-cell-insert>button,.ocl-execution-line>button,.ocl-cell-toolbar>button')].filter(e=>e.getBoundingClientRect().width).map(css),assets:[...document.querySelectorAll('link[href*="/assets/"],script[src*="/assets/"]')].map(e=>e.href||e.src)};
});}
(async()=>{try{
  await ready();browser=await chromium.launch({headless:true,...(process.env.OCL_BROWSER_EXECUTABLE?{executablePath:process.env.OCL_BROWSER_EXECUTABLE}:{})});
  const dimensions=before?[[1440,'light'],[390,'dark']]:[320,390,768,1440].flatMap(w=>['light','dark'].map(t=>[w,t]));
  for(const mode of ['lab','project'])for(const [width,theme]of dimensions)for(const count of before?[3]:[0,1,3]){
    const x=await open(mode,width,theme,count,mode==='project'),p=x.page;
    const name=mode+'-'+width+'-'+theme+'-'+count,info=await metrics(p);
    report.cases.push({name,...info});
    assert.equal(info.cells,Math.max(1,count),name+' requested seed count/default empty-cell policy');
    if(mode==='project')assert((await p.locator('[data-field="project-title"]').innerText()).includes('아주 긴 프로젝트 제목'),name+' actual long title missing');
    assert(info.platform,'Actual platform CSS/.ojp-app missing');
    assert(info.assets.every(url=>new URL(url).searchParams.get('ver')===version),'Add-on cache version missing');
    if(!before){
      assert.equal(info.overflow,0,name+' body overflow');assert.equal(info.footer,1,name+' footer');assert(!info.trailingInsert,name+' duplicate bottom insertion');
      assert.equal(info.controls,info.cells,name+' one initial + between-cell controls');
      if(info.gap!==null)assert(info.gap<=76,name+' oversized cell gap: '+info.gap);
      const actions=info.actions;assert(actions.every(s=>s.width<width-32&&s.height>=40),name+' intrinsic buttons');
      for(let i=0;i<actions.length;i++)for(let j=i+1;j<actions.length;j++)if(Math.abs(actions[i].top-actions[j].top)<10)assert(Math.abs(actions[i].height-actions[j].height)<1,name+' uneven action heights');
      if(width<=390){assert(info.targets.every(s=>s.height>=44&&s.width>=44),name+' mobile touch target');assert(actions.every(s=>Math.abs(s.top-actions[0].top)<1),name+' mobile actions must share one row');}
      pass(name+' real styles, compact controls, theme, boundaries and sizing');
      const menu=p.locator('.ocl-workbar-menu');await menu.locator('summary').click();
      assert.equal(await menu.locator('summary').getAttribute('aria-label'),'노트북 도구',name+' full accessible tool name');
      await menu.locator('[data-action="download"]').focus();await p.keyboard.press('Escape');
      assert.equal(await menu.getAttribute('open'),null);assert(await menu.locator('summary').evaluate(el=>document.activeElement===el));
      const link=p.locator('.ocl-project-link');assert.equal(new URL(await link.getAttribute('href'),origin).pathname,'/oj-addons/oj-code-lab/projects');
      await link.focus();assert(await link.evaluate(el=>document.activeElement===el&&getComputedStyle(el).textDecorationLine==='none'));
    }
    await p.screenshot({path:path.join(out,name+'.png'),fullPage:true});await x.context.close();
  }
  if(!before){
    const x=await open('lab',390,'dark',1),p=x.page;
    // Remove the last cell and exercise the genuine empty live state (initial empty responses keep the existing default cell policy).
    await p.locator('.ocl-btn-danger').click();assert.equal(await p.locator('[data-cell-id]').count(),0);assert.equal(await p.locator('[data-field="cells"]>.ocl-cell-insert').count(),0);
    await p.locator('[data-action="add-cell"]').focus();await p.keyboard.press('Enter');assert.equal(await p.locator('[data-cell-id]').count(),1);
    assert(await p.locator('.ocl-code').evaluate(el=>el===document.activeElement),'Empty footer keyboard add must focus the new editor');
    await p.locator('[data-action="add-text-cell"]').click();assert.equal(await p.locator('[data-cell-id]').count(),2);
    await p.locator('[data-field="cells"]>.ocl-cell-insert .ocl-btn-insert').first().click();assert.equal(await p.locator('[data-cell-id]').count(),3);
    await p.locator('.ocl-cell-input').first().fill('print("저장·실행 확인")');await p.locator('.ocl-btn-run').first().click();
    await p.waitForFunction(()=>document.querySelector('.ocl-output').textContent.includes('로컬 UI 실행 확인'));
    const saved=p.waitForResponse(r=>new URL(r.url()).pathname==='/api/notebook'&&r.request().method()==='PUT');await p.locator('[data-action="save"]').click();assert.equal((await saved).status(),200);
    assert(x.writes.some(w=>w.cells.some(c=>c.code==='print("저장·실행 확인")')),'Current code not saved');
    assert.equal((await metrics(p)).trailingInsert,false);pass('Empty/live last-delete, keyboard add, first/interstitial/footer insert, run output and current save');
    await x.context.close();
  }
  assert.deepEqual(report.errors,[]);report.status='passed';console.log('Notebook layout: '+report.checks.length+' checks, '+report.cases.length+' actual styled cases; '+report.phase);
}catch(error){report.status='failed';report.error=error.stack;console.error(error);process.exitCode=1;}finally{fs.writeFileSync(path.join(out,'result.json'),JSON.stringify(report,null,2)+'\n');fs.writeFileSync(path.join(out,'fixture.log'),fixtureLog);if(browser)await browser.close();fixture.kill();}})();
