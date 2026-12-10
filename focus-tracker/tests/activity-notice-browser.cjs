'use strict';
// Actual PHP controllers, signed page context, SQLite activity/archive storage,
// platform CSS and shipped tracker; WordPress/context SDK are local doubles.
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),net=require('node:net');
const {spawn}=require('node:child_process');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE_PATH||'playwright');
const root=path.resolve(__dirname,'../..'),out=process.env.FOCUS_NOTICE_OUTPUT||path.join(root,'_notes/verification/workspace-navigation-focus-20261206/focus/browser-attempt01');
fs.mkdirSync(out,{recursive:true});
const db=path.join(out,'fixture.sqlite'),report={status:'running',checks:[],cases:[],errors:[],boundary:'Real controllers/SQLite/signed context/platform CSS; local WordPress/context SDK doubles, no operating site data.'};
let server,browser,base,serverLog='';
const pass=x=>report.checks.push(x),delay=ms=>new Promise(r=>setTimeout(r,ms));
async function until(fn,msg){for(let i=0;i<120;i++){if(await fn())return;await delay(100);}throw Error(msg);}
async function api(route,body,method='POST'){
 const r=await fetch(base+route,{method,headers:{'Content-Type':'application/json','X-WP-Nonce':'focus-test-nonce'},...(body===undefined?{}:{body:JSON.stringify(body)})});
 const text=await r.text();assert(r.ok,route+' '+r.status+' '+text.slice(0,400));return JSON.parse(text);
}
async function active(page,value){await until(()=>page.evaluate(v=>window.FocusTrackerActivityGate&&window.FocusTrackerActivityGate.state().active===v,value),'Gate active='+value);}
async function invisible(page){assert(await page.locator('[data-ftk-activity-status]').isHidden());assert.equal(await page.locator('[data-ftk-notice]').count(),0);}
(async()=>{try{
 const port=await new Promise(resolve=>{const s=net.createServer();s.listen(0,'127.0.0.1',()=>{const p=s.address().port;s.close(()=>resolve(p));});});base='http://127.0.0.1:'+port;
 server=spawn(process.env.PHP_BINARY||'D:/php/php.exe',['-S','127.0.0.1:'+port,path.join(__dirname,'http-fixture.php')],{cwd:root,windowsHide:true,env:{...process.env,FOCUS_TRACKER_TEST_DB:db},stdio:['ignore','pipe','pipe']});
 server.stdout.on('data',x=>serverLog+=x);server.stderr.on('data',x=>serverLog+=x);
 await until(async()=>{try{return(await fetch(base+'/__test/state')).ok;}catch{return false;}},'PHP fixture start');
 await api('/__test/reset',{});await api('/__test/check-config',{reset:true,scenario:'problem',initialDelayMs:60000,gatePollMs:500,userId:1});
 await api('/__test/statistics-config',{userId:1,denyContext:false});
 browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE}:{})});
 const context=await browser.newContext({viewport:{width:390,height:844}}),p=await context.newPage();p.on('pageerror',e=>report.errors.push(String(e)));
 await p.goto(base+'/problems/123?class_id=1');
 await until(()=>p.evaluate(()=>window.FocusTrackerActivityGate?.state().reason==='no_activity'),'No activity');await invisible(p);pass('No enabled observation: no status or second privacy notice');
 const item=await api('/__test/activity',{name:'안내 검증 관찰',context_type:'class',context_id:'class:1',problem_ids:[123],startOffsetMs:20000,endOffsetMs:300000});
 await until(()=>p.evaluate(()=>window.FocusTrackerActivityGate.state().reason==='scheduled'),'Scheduled activity');await invisible(p);pass('Future observation stays hidden before its authorized start');
 await api('/wp-json/focus-tracker/v1/activities/'+item.id,{starts_at:new Date(Date.now()-3000).toISOString()},'PATCH');await active(p,true);
 assert(await p.locator('[data-ftk-activity-status]').isVisible());assert.equal(await p.locator('[data-ftk-notice]').count(),0);
 pass('Current authorized class starts one compact observation status');
 const wrong=await context.newPage();await wrong.goto(base+'/problems/123?class_id=2');await until(()=>wrong.evaluate(()=>window.FocusTrackerActivityGate?.state().reason==='no_activity'),'Other class');await invisible(wrong);await wrong.close();pass('An active observation in class1 never appears on unrelated class2');
 for(const width of [320,390,1440])for(const theme of ['light','dark']){
  await p.setViewportSize({width,height:844});await p.emulateMedia({colorScheme:theme});await active(p,true);
  const status=p.locator('[data-ftk-activity-status]');const m=await status.evaluate(el=>{const r=el.getBoundingClientRect(),s=getComputedStyle(el),summary=el.querySelector('summary').getBoundingClientRect();return {left:r.left,right:r.right,height:r.height,position:s.position,summaryHeight:summary.height,overflow:document.documentElement.scrollWidth-innerWidth,platform:[...document.styleSheets].some(s=>s.href&&s.href.includes('oj-ui-system.css')),text:s.color,background:s.backgroundColor};});
  assert(m.platform&&m.overflow===0&&m.left>=0&&m.right<=width+1&&m.height<=120&&m.position!=='sticky'&&m.text!==m.background);
  if(width<600)assert(m.summaryHeight>=44);
  await p.screenshot({path:path.join(out,'active-'+width+'-'+theme+'.png')});
  const disclosure=status.locator('details');await disclosure.locator('summary').focus();await p.keyboard.press('Enter');assert(await disclosure.getAttribute('open')!==null);
  assert((await status.textContent()).includes('초안'));assert((await status.textContent()).includes('감점하지 않습니다'));
  await p.screenshot({path:path.join(out,'rights-'+width+'-'+theme+'.png')});await disclosure.locator('summary').press('Enter');
  report.cases.push({width,theme,...m});pass(width+' '+theme+': real compact CSS, rights disclosure, keyboard and fitting targets');
 }
 const before=await api('/__test/state',undefined,'GET');
 await api('/wp-json/focus-tracker/v1/activities/'+item.id+'/archive',{archived:true,revision:0,commandId:'notice-archive-test-00001'});await active(p,false);await invisible(p);
 const archived=await api('/__test/state',undefined,'GET');assert.deepEqual(archived.activities,before.activities);pass('Archive hides the notice without rewriting the source activity');
 await api('/wp-json/focus-tracker/v1/activities/'+item.id+'/archive',{archived:false,revision:1,commandId:'notice-restore-test-00001'});await active(p,true);assert(await p.locator('[data-ftk-activity-status]').isVisible());pass('Same-ID unarchive restores only the currently authorized observation');
 await api('/wp-json/focus-tracker/v1/activities/'+item.id,{status:'closed'},'PATCH');await active(p,false);await invisible(p);pass('Teacher stopping observation immediately hides it on the next server lease');
 const late=await api('/__test/activity',{name:'만료 관찰',context_type:'class',context_id:'class:1',problem_ids:[123],startOffsetMs:-1000,endOffsetMs:2500});await active(p,true);await active(p,false);await invisible(p);pass('An expired observation disappears without a permanent ended panel');
 await api('/__test/activity',{name:'현재 참가 검증',context_type:'class',context_id:'class:1',problem_ids:[123],startOffsetMs:-1000,endOffsetMs:300000});await active(p,true);
 await api('/__test/statistics-config',{userId:2,denyContext:false});await until(()=>p.evaluate(()=>window.FocusTrackerActivityGate.state().reason==='account_changed'),'Changed actor');await invisible(p);pass('Actor/participation reauthorization failure cannot leave an active banner');
 assert.deepEqual(report.errors,[]);report.status='passed';console.log('Activity notice: '+report.checks.length+' checks, '+report.cases.length+' actual styled cases passed.');
}catch(error){report.status='failed';report.error=error.stack;console.error(error.stack);process.exitCode=1;}finally{
 fs.writeFileSync(path.join(out,'result.json'),JSON.stringify(report,null,2)+'\n');fs.writeFileSync(path.join(out,'fixture.log'),serverLog);
 if(browser)await browser.close();if(server&&server.exitCode===null){server.kill();await new Promise(r=>server.once('exit',r));}
 for(const suffix of ['','-wal','-shm','-journal']){try{fs.unlinkSync(db+suffix);}catch(error){if(error.code!=='ENOENT')throw error;}}
}})();
