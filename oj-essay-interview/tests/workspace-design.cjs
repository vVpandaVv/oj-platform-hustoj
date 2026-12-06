'use strict';
// Actual registered addon CSS/JS and actual platform assets. The API is the original isolated workflow fixture.
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),{spawn}=require('node:child_process');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const {createHash}=require('node:crypto');
const out=path.resolve(process.argv[2]||path.join(__dirname,'artifacts/workspace-design'));
const core=process.env.OJ_PLATFORM_PATH||path.resolve(__dirname,'../../oj-integration-rebuild/oj-platform');
const assets=Object.fromEntries([['platformCSS',path.join(core,'resources/ui/css/oj-ui-system.css')],['platformJS',path.join(core,'resources/ui/js/oj-ui.js')],['addonCSS',path.join(__dirname,'../assets/app.css')],['teacherJS',path.join(__dirname,'../assets/teacher.js')],['studentJS',path.join(__dirname,'../assets/app.js')]].map(([name,file])=>[name,createHash('sha256').update(fs.readFileSync(file)).digest('hex')]));
fs.mkdirSync(out,{recursive:true});
const cases=[['teacher-list','/teacher?ojp=1','list'],...['goals','content','design','review','deploy','submissions','progress','grading','report','teacherReport'].map(step=>['teacher-'+step,'/teacher?ojp=1&assignment_id=10&step='+step,step]),['student-list','/student?ojp=1'],['student-result','/student?ojp=1&assignment_id=10'],['student-adaptive','/student?ojp=1&assignment_id=11']];
(async()=>{
 const server=spawn(process.execPath,[path.join(__dirname,'workflow-browser-server.cjs')],{env:{...process.env,OJEI_PORT:'0'},stdio:['ignore','pipe','pipe'],windowsHide:true});
 let browser;const states=[],errors=[];
 try{
  const base=await new Promise((resolve,reject)=>{server.once('error',reject);server.stdout.once('data',data=>resolve(String(data).match(/http:\/\/localhost:\d+/)[0]));});
  browser=await chromium.launch({headless:true,channel:'chrome'});
  const context=await browser.newContext({viewport:{width:1440,height:1000},locale:'ko-KR'});context.setDefaultTimeout(30000);
  const page=await context.newPage();page.on('pageerror',e=>errors.push(e.message));
  const missing=[];page.on('response',response=>{if(response.status()>=400&&!response.url().includes('/api/'))missing.push(response.url());});
  for(const [name,url,phase] of cases){
   await page.goto(base+url);await page.waitForFunction(()=>window.OJP?.theme&&document.querySelector('.ojei-content'));
   if(phase){await page.locator('[data-ojei-view="'+phase+'"]').waitFor();await page.waitForFunction(()=>!document.querySelector('.ojei-notice')?.textContent.includes('불러오는 중'));}
   else await page.waitForFunction(()=>!document.querySelector('.ojei-notice')?.textContent&&document.querySelector('.ojei-content')?.children.length>0);
   const fields=await page.locator('.ojei input,.ojei textarea,.ojei select').count();
   for(const scheme of ['light','dark'])for(const width of [1440,1024,768,390,320]){
    await page.setViewportSize({width,height:1000});await page.evaluate(async value=>{OJP.theme.setScheme(value);await document.fonts.load('16px "Pretendard Variable"','논술 평가');await document.fonts.ready;},scheme);
    const dimensions=await page.evaluate(()=>({overflow:document.documentElement.scrollWidth-innerWidth,content:document.querySelector('.ojei').getBoundingClientRect().width,fonts:Array.from(document.fonts).filter(face=>face.family.includes('Pretendard')&&face.status==='loaded').length}));
    if(dimensions.overflow>1)await page.screenshot({path:path.join(out,name+'-overflow.png'),fullPage:true});
    assert.ok(dimensions.overflow<=1,name+'/'+scheme+'/'+width+' overflow '+dimensions.overflow);assert.ok(dimensions.content>=width-2,name+' usable task width');assert.ok(dimensions.fonts>0,name+' actual platform font');
    assert.equal(await page.locator('.ojei input,.ojei textarea,.ojei select').count(),fields,name+' resizing preserves controls');
    states.push({name,scheme,width,fields,...dimensions});
    if([1440,390].includes(width))await page.screenshot({path:path.join(out,name+'-'+scheme+'-'+width+'.png'),fullPage:true});
   }
  }
  assert.deepEqual(errors,[]);assert.deepEqual(missing,[]);
  fs.writeFileSync(path.join(out,'results.json'),JSON.stringify({passed:true,assets,states,errors,missing,scope:'Actual source and registered platform/addon assets, original in-memory API contract fixture. PHP/SQL, permissions and print gates are verified separately.'},null,2)+'\n');
  console.log('Essay workspace: '+states.length+' actual layout combinations passed.');
 }finally{if(browser)await browser.close();server.kill();}
})().catch(e=>{console.error(e);process.exitCode=1;});
