// Real PHP handlers + registered styles + shipped tool scripts. WordPress escape,
// account and REST boundaries are fixture-owned; no production account/server is used.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),crypto=require('node:crypto');
const {execFileSync}=require('node:child_process');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const root=path.resolve(__dirname,'../..'),base=path.join(root,'teaching-tools');
const before=process.env.HTT_CONTROLS_BEFORE==='1';
const out=path.resolve(process.env.HTT_CONTROLS_OUTPUT||path.join(root,'_notes/verification/plugin-controls-layout-20261207/teaching-tools/browser'));
fs.mkdirSync(out,{recursive:true});
let checks=0;const errors=[],cases=[],gaps=[];
const check=(v,s)=>{assert(v,s);checks++;};
const data={title:'저장 평가 A',mode:'solo',responseType:'choice',question:'저장된 질문',options:['첫째','둘째'],blockedWords:[],moderationRequired:false,correctIndex:null,scaleMax:5,scaleLowLabel:'낮음',scaleHighLabel:'높음'};
async function main(){
 const browser=await chromium.launch({headless:true,executablePath:process.env.BROWSER_EXECUTABLE||'C:/Program Files/Google/Chrome/Application/chrome.exe'});
 try{
 for(const theme of (process.env.HTT_CONTROLS_THEME?[process.env.HTT_CONTROLS_THEME]:before?['light']:['light','dark']))for(const width of (process.env.HTT_CONTROLS_WIDTH?[Number(process.env.HTT_CONTROLS_WIDTH)]:before?[1440,390]:[1440,768,390,320]))for(const tool of (process.env.HTT_CONTROLS_TOOLS?process.env.HTT_CONTROLS_TOOLS.split(','):['hub','quiz','timeattack','seating','operations','classroom'])){
  const context=await browser.newContext({viewport:{width,height:1000},colorScheme:theme});const page=await context.newPage();const requests=[];let saved;
  page.on('pageerror',e=>errors.push(tool+': '+e.message));
  await page.route('http://tools-controls.test/**',async route=>{
   const req=route.request(),u=new URL(req.url());
   if(u.pathname==='/page'){
    const html=execFileSync(process.env.PHP_BINARY||'D:/php/php.exe',[path.join(base,'tests/render-fixture.php'),tool],{encoding:'utf8',env:process.env}).replace('<html lang="ko">',`<html lang="ko" data-ojp-scheme="${theme}">`);
    return route.fulfill({contentType:'text/html; charset=utf-8',body:html});
   }
   if(u.pathname.startsWith('/api')){
    const body=req.postData()?JSON.parse(req.postData()):null;requests.push({path:u.pathname,search:u.search,method:req.method(),body,nonce:req.headers()['x-wp-nonce']});
    let result={};
    if(u.pathname==='/api/contexts')result={items:[{type:'group',id:'5',revision:'r1',label:'중학교 정보 1반'}]};
    else if(u.pathname.includes('/roster'))result={students:[{id:11,name:'학생 A',displayName:'학생 A',managementName:'학생 A',anonymousName:'1번'},{id:12,name:'학생 B',displayName:'학생 B'}]};
    else if(u.pathname==='/api/seating-layouts')result={items:[]};
    else if(u.pathname.startsWith('/api/assessment-designs/')){
     if(req.method()==='POST'){saved=body;result={ref:'b'.repeat(32)};}else result=[{ref:'a'.repeat(32),data},...(saved?[{ref:'b'.repeat(32),data:saved}]:[])];
    }else if(u.pathname==='/api/lesson-templates')result={items:[]};
    else if(u.pathname==='/api/sessions'&&req.method()==='POST')result={joinCode:'TEST12',mode:'live',toolType:'classroom',hostRole:'owner',state:{activity:null}};
    else if(u.pathname.endsWith('/participants'))result={participants:[],state:{}};
    else if(u.pathname.endsWith('/hosts'))result={hosts:[]};
    else if(u.pathname==='/api/integrations/activities')result={items:[{title:'수업 자료 A',url:'/materials/37',description:'자료 안내',source:'읽기자료'}]};
    return route.fulfill({json:result});
   }
   if(/^\/(teaching-tools|oj-integration-rebuild\/oj-platform)\/resources\/[\w./-]+\.(css|js)$/.test(u.pathname)){
    const file=path.join(root,u.pathname.slice(1));if(fs.existsSync(file))return route.fulfill({contentType:u.pathname.endsWith('.css')?'text/css':'text/javascript',body:fs.readFileSync(file)});
   }
   if(u.pathname==='/share.js')return route.fulfill({contentType:'text/javascript',body:'window.OJAssessmentShare={download:function(){}};'});
   return route.fulfill({status:404,body:''});
  });
  await page.goto('http://tools-controls.test/page');
  if(tool==='hub'){
   const search=page.locator('[data-htt-tool-search]');await search.fill('없는 도구');check(await page.locator('.htt-app-tile:visible').count()===0,'hub empty search');await search.fill('타이머');check(await page.locator('.htt-app-tile:visible').count()===2,'hub matching search');await search.fill('');check(await page.locator('.htt-app-tile:visible').count()===11,'hub reset');
   check((await search.boundingBox()).width<=480,'hub search is bounded');
  }
  if(tool==='quiz'){
   await page.locator('[data-assessment-designs] select option').nth(1).waitFor({state:'attached'});
   await page.locator('[data-assessment-designs] select').selectOption('a'.repeat(32));
   check(await page.locator('[data-field=question]').inputValue()==='저장된 질문','stored assessment opens unchanged');
   await page.locator('[data-field=question]').fill('수정한 질문');await page.locator('[data-assessment-designs] input').fill('새 평가 이름');await page.locator('[data-design-save]').click();
   await page.waitForFunction(()=>document.querySelector('[data-assessment-designs] select').value==='b'.repeat(32));
   check(saved?.title==='새 평가 이름'&&saved?.question==='수정한 질문'&&saved?.options.length===2,'new assessment preserves real save payload');
   check(await page.locator('[data-design-download]').isEnabled(),'saved assessment download remains available');
  }
  if(tool==='seating'){
   await page.locator('[data-action=load-contexts]').click();await page.waitForLoadState('networkidle');await page.locator('[data-field=context-select] option').nth(1).waitFor({state:'attached'});await page.locator('[data-field=context-select]').selectOption({index:1});await page.locator('[data-action=load-roster]').click();
   await page.waitForFunction(()=>document.querySelector('[data-field=students]').value.includes('학생 A'),null,{timeout:5000}).catch(async e=>{throw Error(e.message+' '+JSON.stringify({requests,value:await page.locator('[data-field=students]').inputValue(),text:await page.locator('[data-field=messages]').textContent().catch(()=>'?')}));});
   check((await page.locator('[data-field=students]').inputValue()).includes('학생 B'),'roster import preserves both original students');
   check(requests.some(r=>r.path.includes('/roster')&&r.search.includes('revision=r1')),'roster revision request preserved');
  }
  if(tool==='classroom'){
   await page.locator('[data-action=start]').click();await page.locator('.htt-classroom-activity-search').waitFor({state:'visible'});
   await page.locator('[data-field=activity-search]').fill('자료 검색');await page.locator('[data-action=search-activities]').click();await page.locator('[data-field=presets] button').first().click();
   check(await page.locator('[data-field=activity-title]').inputValue()==='수업 자료 A'&&await page.locator('[data-field=activity-url]').inputValue()==='/materials/37','search result fills original activity fields');
   check(requests.some(r=>r.path==='/api/integrations/activities'&&new URLSearchParams(r.search).get('search')==='자료 검색'),'original activity search query preserved');
   check(requests.some(r=>r.method==='POST'&&r.body?.toolType==='classroom'&&r.nonce==='fixture'),'host start payload and nonce preserved');
  }
  if(!before&&['quiz','timeattack','seating'].includes(tool)){
   const mode=page.locator('[data-field=audience-mode]');await mode.selectOption('context');
   check(await page.locator('[data-field=audience-target]').isVisible()&&await page.locator('[data-action=audience-refresh]').isVisible(),'group mode reveals its original controls');
   check(await page.locator('.htt-auto-open-choice').evaluate(e=>getComputedStyle(e).display)==='flex','inline recommendation choice is not overridden by field labels');
   await mode.selectOption('code');
  }
  const geo=await page.evaluate(()=>{
   const b=e=>{const x=e.getBoundingClientRect();return{x:x.x,y:x.y,width:x.width,height:x.height,bottom:x.bottom,right:x.right}};
   const ds=document.querySelector('[data-assessment-designs]');const row=document.querySelector('.htt-classroom-activity-search');
   return {overflow:document.documentElement.scrollWidth-innerWidth,offenders:[...document.querySelectorAll('.htt-workspace *')].filter(e=>e.getBoundingClientRect().right>innerWidth+1&&getComputedStyle(e).display!=='none').slice(-12).map(e=>({tag:e.tagName,class:e.className,field:e.dataset.field,box:b(e)})),design:ds?{box:b(ds),controls:[...ds.querySelectorAll('select,input,button')].filter(e=>!e.hidden).map(b)}:null,search:row?{input:b(row.querySelector('input')),button:b(row.querySelector('button'))}:null,rows:[...document.querySelectorAll('.htt-control-row')].map(e=>({box:b(e),controls:[...e.children].map(b)}))};
  });
  const name=`${tool}-${width}-${theme}`;await page.screenshot({path:path.join(out,name+'.png'),fullPage:true});cases.push({name,...geo});
  check(geo.overflow<=1,`${tool}/${width}/${theme}: no outer overflow `+JSON.stringify(geo.offenders));
  if(!before)check(await page.locator('.htt-page-header .ojp-workspace__identity > div').evaluateAll(nodes=>nodes.every(e=>e.getBoundingClientRect().right<=innerWidth+1)),'mobile title/description fits beside the return button without clipping');
  if(!before)check(await page.locator('.htt-tool-description').evaluateAll(nodes=>nodes.every(e=>e.scrollWidth<=e.clientWidth+1)),'tool description text wraps inside its available width');
  const gap=[];
  if(geo.design&&width>=1440&&geo.design.controls.some(b=>Math.abs(b.bottom-geo.design.controls[0].bottom)>2))gap.push('assessment actions stacked');
  if(geo.search&&Math.abs(geo.search.button.bottom-geo.search.input.bottom)>2)gap.push('activity search button on separate row');
  if(before)gaps.push(...gap.map(label=>({tool,width,theme,label})));else check(gap.length===0,`${tool}/${width}: compact action alignment`);
  if(!before&&width<=768){
   for(const e of await page.locator('.htt-control-row button,[data-assessment-designs] button,.htt-classroom-activity-search button').all()){
    if(await e.isVisible())check((await e.boundingBox()).height>=44,'action touch target >=44');
   }
  }
  if(!before)for(const row of geo.rows){
   check(row.controls.every(c=>c.right<=row.box.right+1),'select/search and its buttons stay inside their authored row');
   if(row.controls.length===3)check(Math.abs(row.controls[1].bottom-row.controls[2].bottom)<=2,'paired roster/layout buttons align in one row');
  }
  // Hidden grouping remains semantic. No CSS row is allowed to reveal a hidden target.
  const hiddenTargetVisible=await page.locator('[data-field=audience-target]:visible').count()>0;
  if(before){if(hiddenTargetVisible)gaps.push({tool,width,theme,label:'hidden audience target overridden'});}else check(!hiddenTargetVisible,'hidden audience target remains hidden');
  await context.close();
 }
 check(errors.length===0,'no runtime JavaScript errors');
 }finally{await browser.close();}
 const sha=f=>crypto.createHash('sha256').update(fs.readFileSync(f)).digest('hex');
 fs.writeFileSync(path.join(out,'result.json'),JSON.stringify({status:'passed',before,checks,errors,gaps,cases,assets:['resources/css/workspace.css','resources/css/classroom.css','src/Sessions/Assessment_Designs.php'].map(f=>({path:f,sha256:sha(path.join(base,f))})),boundary:'Real PHP markup/registered CSS/shipped scripts; explicit WordPress account/translation and REST fixture. No production data or authentication claims.'},null,2)+'\n');console.log(`${checks} controls checks passed; ${cases.length} rendered pages; ${gaps.length} baseline layout gaps`);
}
main().catch(e=>{fs.writeFileSync(path.join(out,'failure.json'),JSON.stringify({status:'failed',checks,errors,error:e.stack,cases},null,2)+'\n');console.error(e);process.exitCode=1;});
