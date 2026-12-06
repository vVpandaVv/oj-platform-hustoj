import {platformUiHead,servePlatformUi} from './lib/platform-ui-fixture.mjs';
import assert from 'node:assert/strict';
import { readFile, writeFile, mkdir } from 'node:fs/promises';
import { execFileSync } from 'node:child_process';
import { createServer } from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadPlaywright, browserLaunchOptions } from './lib/playwright-runtime.mjs';

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
const out=process.env.OJAI_PARTICIPANT_ARTIFACT_DIR||path.join(root,'tests/artifacts/assessment-participants');
await mkdir(out,{recursive:true});
const worksheet='01K5A00000000000000000000W';
const markup=execFileSync(process.env.OJAI_PHP||'D:/php/php.exe',['tests/fixtures/render-workflow-page.php','assessment',JSON.stringify({type:'submission',stage:'assessment',worksheet_id:worksheet})],{cwd:root,encoding:'utf8'});
const fixture=await readFile(path.join(root,'tests/fixtures/submission-evaluation-review-workbench-visual.html'),'utf8');
const dataScript=fixture.match(/<script>([\s\S]*?)<\/script>/)[1];
// Production SSR/JS consumes synthetic paged list DTOs. Real workflow mutations have their own PHP-service browser gate.
const listScript=`(() => {
 const original=window.fetch, ws=${JSON.stringify(worksheet)};
 const groups=[{type:'group',id:'group:5',revision:'r5',label:'1반',selectable:true},{type:'group',id:'group:6',revision:'r6',label:'2반',selectable:true}];
 const scopes=[0,1,2].map(i=>({context:groups[i===2?1:0],assignment:{id:String(i+1).padStart(26,'0'),worksheet_id:ws,title:'같은 평가 · 배포 '+(i+1),state:i===1?'closed':'open'}}));
 window.__entryReads=[];window.__entryFail=false;
 const json=(data,status=200)=>new Response(JSON.stringify(data),{status,headers:{'Content-Type':'application/json'}});
 const envelope=items=>({data:{items},meta:{next_cursor:''}});
 async function evaluation(scope){const response=await original('/submission-evaluations?limit=100'),value=await response.json(),e=structuredClone(value.data.items[0]);e.id='fixture-evaluation-'+scope.assignment.id;e.assignment=scope.assignment;e.context=scope.context;e.learner={user_id:1,display_name:'반복 학생'};return e;}
 window.fetch=async(url,options={})=>{
  const target=new URL(url,location.href),query=target.searchParams;window.__entryReads.push({path:target.pathname,query:Object.fromEntries(query)});
  if(target.pathname.endsWith('/contexts'))return json(envelope(groups));
  if(target.pathname.endsWith('/assignments'))return json(envelope([...scopes.filter(s=>s.context.id===query.get('context_id')).map(s=>s.assignment),{id:'other',worksheet_id:'other-worksheet',title:'다른 평가'}]));
  const scope=scopes.find(s=>s.assignment.id===query.get('assignment_id'));
  if(target.pathname.endsWith('/submission-evaluation-roster')){
   if(window.__entryFail&&scope?.assignment.id===scopes[2].assignment.id)return json({message:'2반 명단 조회 실패'},503);
   assertScope(scope,query);const e=await evaluation(scope);
   const rows=[{id:'target-'+scope.assignment.id,assigned:true,current_member:true,status:'submitted',learner:e.learner,submission:{id:e.submission.id,official_revision_id:e.submission.source_revision_id}}];
   if(scope===scopes[0])rows.push({id:'target-missing',assigned:true,current_member:true,status:'not_started',learner:{user_id:17,display_name:'하나 미제출'},submission:null});
   return json(envelope(rows));
  }
  if(target.pathname.endsWith('/submission-evaluations')){assertScope(scope,query);return json(envelope([await evaluation(scope)]));}
  if(target.pathname.endsWith('/submission-evaluation-candidates')){assertScope(scope,query);return json(envelope([]));}
  if(target.pathname.includes('/submission-evaluations/fixture-evaluation-')){
   const id=target.pathname.split('fixture-evaluation-')[1],selected=scopes.find(s=>s.assignment.id===id);assertScope(selected,query);
   const response=await original('/submission-evaluations/01K5A000000000000000000001?context_id=class-5-2'),value=await response.json();value.data.evaluation=await evaluation(selected);return json(value);
  }
  return original(url,options);
 };
 function assertScope(scope,query){if(!scope||query.get('context_id')!==scope.context.id||query.get('context_revision')!==scope.context.revision)throw Error('Wrong deployment/context read');}
})();`;
const html=body=>`<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">${platformUiHead()}<link rel="stylesheet" href="/resources/css/admin-shell.css"><link rel="stylesheet" href="/resources/css/submission-evaluation-review-workbench.css"><link rel="stylesheet" href="/resources/css/submission-document.css"><body class="ojp-app"><main style="margin:auto;max-width:1440px;padding:16px">${body}</main><script>${dataScript}</script><script>${listScript}</script>${['worksheet-workflow','learner-labels','submission-document','submission-evaluation-review-workbench'].map(name=>`<script src="/resources/js/${name}.js"></script>`).join('')}</body></html>`;
const server=createServer(async (req, res) => {
  if(await servePlatformUi(new URL(req.url,'http://fixture.local'),res))return;try{const url=new URL(req.url,'http://local');if(!url.pathname.startsWith('/resources/')){const body=url.searchParams.has('worksheet_id')?markup:execFileSync(process.env.OJAI_PHP||'D:/php/php.exe',['tests/fixtures/render-workflow-page.php','assessment',JSON.stringify({type:'submission',stage:'assessment'})],{cwd:root,encoding:'utf8'});res.setHeader('Content-Type','text/html; charset=utf-8');res.end(html(body));return;}const file=path.resolve(root,'.'+url.pathname);if(!file.startsWith(root+path.sep))throw Error('Invalid path');res.setHeader('Content-Type',file.endsWith('.js')?'text/javascript':'text/css');res.end(await readFile(file));}catch(error){res.statusCode=500;res.end(error.message);}});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const origin='http://127.0.0.1:'+server.address().port;
const pw=await loadPlaywright(),browser=await pw.chromium.launch(browserLaunchOptions());
const checks=[],errors=[];
try{
 const page=await browser.newPage({viewport:{width:1440,height:1000}});page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>d.accept());
 await page.goto(origin+'/assessment?worksheet_id='+worksheet+'&stage=assessment');
 const rows=page.locator('[data-review-action="select"]');await rows.nth(3).waitFor();
 assert.equal(await rows.count(),4);checks.push('Assessment entry immediately renders all 3 permitted deployments in 2 groups, including the unsubmitted target.');
 assert.equal(await page.locator('[data-review-field="context"]').inputValue(),'');assert.equal(await page.locator('[data-review-field="assignment"]').inputValue(),'');
 assert.equal(await rows.filter({hasText:'반복 학생'}).count(),3);checks.push('Repeated student identity remains separate per deployment.');
 assert.equal(new URL(page.url()).searchParams.get('assignment_id'),null);assert.equal(new URL(page.url()).searchParams.get('context_id'),null);
 checks.push('Automatic student detail selection does not silently narrow the next native stage to one deployment.');
 await rows.filter({hasText:'2반'}).click();await page.waitForFunction(()=>document.querySelector('[data-review-role="detail"] h2')?.textContent==='같은 평가 · 배포 3');
 checks.push('Selecting another group reads that exact deployment/context revision, never the first group.');
 assert(!(await page.locator('[data-participant-filters]').evaluate(el=>el.open)));checks.push('Optional filters are collapsed initially so they do not displace the participant list.');
 await page.locator('[data-participant-filters]>summary').click();
 await page.locator('[data-review-field="context"]').selectOption('1');await page.waitForFunction(()=>document.querySelectorAll('[data-review-action="select"]').length===1);
 assert((await rows.first().innerText()).includes('2반'));checks.push('Group is an optional narrowing filter.');
 await page.locator('[data-review-field="context"]').selectOption('');await rows.nth(3).waitFor();
 await page.locator('[data-review-field="assignment"]').selectOption('1');await page.waitForFunction(()=>document.querySelectorAll('[data-review-action="select"]').length===1);
 assert((await rows.first().innerText()).includes('배포 2'));checks.push('Deployment is an optional narrowing filter, including closed deployments.');
 await page.locator('[data-review-field="assignment"]').selectOption('');await rows.nth(3).waitFor();
 await page.locator('[data-participant-filters]>summary').click();
 for(const width of [1440,768,390,320]){await page.setViewportSize({width,height:1000});assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));await page.screenshot({path:path.join(out,'participants-'+width+'.png')});}
  const tabs=page.locator('[data-grade-mobile-tab]');assert.equal(await tabs.count(),2);
  const presentation=await tabs.evaluateAll(nodes=>nodes.map(el=>{const s=getComputedStyle(el);return [s.color,s.backgroundColor,s.borderBottomColor,s.fontWeight];}));
  assert.notDeepEqual(presentation[0],presentation[1],'The selected mobile task tab needs a visible state beyond aria-selected');checks.push('Selected mobile evidence/rubric tabs have distinct visual states');
 checks.push('All roster controls remain usable without page overflow at 1440, 768, 390 and 320.');
 await page.evaluate(()=>{window.__entryFail=true;});await page.locator('[data-review-action="refresh"]').click();await page.waitForFunction(()=>document.querySelector('[data-role="submission-summary"]')?.textContent==='배정 목록 확인 불가');
 assert(await page.locator('[data-review-role="content"]').isHidden());checks.push('A failed deployment read never masquerades as a successful partial/empty participant list.');
 await page.goto(origin+'/assessment?stage=assessment');await page.locator('[data-assessment-entry]').first().waitFor();
  const entryStyle=await page.locator('[data-assessment-entry]').first().evaluate(el=>{const s=getComputedStyle(el);return {height:el.getBoundingClientRect().height,padding:Number.parseFloat(s.paddingLeft),decoration:s.textDecorationLine};});
  assert(entryStyle.height>=76&&entryStyle.padding>=12&&entryStyle.decoration==='none','Assessment anchor rows receive the same intentional list treatment as button rows');checks.push('Assessment anchor entries keep full row styling instead of body-link fallback');
 assert.equal(await page.locator('[data-review-action="select"]').count(),0);checks.push('A global entry offers assessment selection instead of mixing unrelated assessment rosters or requiring a group.');
 await page.locator('[data-assessment-entry="'+worksheet+'"]').click();await rows.nth(3).waitFor();assert.equal(await rows.count(),4);
 checks.push('The real assessment entry link opens its whole assigned participant list without another group/deployment selection.');
 assert.equal(errors.length,0);checks.push('No JavaScript errors.');
}finally{await browser.close();await new Promise(resolve=>server.close(resolve));await writeFile(path.join(out,'participant-entry.json'),JSON.stringify({scope:'Actual Worksheet_Evaluation_Workbench_Page_Handler SSR and production UI; synthetic list DTOs, not a live WordPress database test',checks,errors},null,2));}
console.log('Participant entry UI checks passed:',checks.length);
