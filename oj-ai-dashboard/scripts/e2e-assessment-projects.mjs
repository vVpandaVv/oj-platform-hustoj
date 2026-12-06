import assert from 'node:assert/strict';
import {readFile,mkdir} from 'node:fs/promises';
import {execFileSync} from 'node:child_process';
import {createServer} from 'node:http';
import {setTimeout as delay} from 'node:timers/promises';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {loadPlaywright,browserLaunchOptions} from './lib/playwright-runtime.mjs';
import {platformUiHead,servePlatformUi} from './lib/platform-ui-fixture.mjs';

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
const serveOnly=process.argv.includes('--serve');
let deployOnly=false;
const html=(query,project,type)=>{
  const markup=execFileSync(process.env.OJAI_PHP||'php',['tests/fixtures/render-workflow-page.php',type,JSON.stringify(query),JSON.stringify(project||{})],{cwd:root,encoding:'utf8',env:{...process.env,OJAI_DEPLOY_ONLY:deployOnly?'1':'0'}});
  const scripts=['worksheet-workflow','submission-studio',...(type==='assignment'?['learner-labels','assignment-workbench']:['assessment-projects','worksheet-evaluation-workbench'])];
  // The real console bundle loads these family styles together, including receipt CSS inside a project.
  const css=['admin-shell','assignment-workbench','worksheet-authoring-workbench','worksheet-evaluation-workbench','submission-evaluation-review-workbench','report-dashboard','worksheet-workflow','assessment-projects'];
  return `<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Assessment projects</title>${platformUiHead()}${css.map(name=>`<link rel="stylesheet" href="/resources/css/${name}.css">`).join('')}<body class="ojp-app">${markup}${scripts.map(name=>`<script src="/resources/js/${name}.js"></script>`).join('')}</body></html>`;
};
const projects=new Map(),worksheets=new Map(),requests=[];let sequence=100;
const id=()=> '01K'+String(sequence++).padStart(23,'0');
const empty=()=>({learning_goals:[],achievement_standards:[],criteria:[],total_points:'0'});
const legacy={id:id(),current_revision_id:id(),title:'Existing worksheet',state:'draft'};worksheets.set(legacy.id,legacy);
const group={type:'group',id:'west',revision:'r1',label:'West',selectable:true};
const deployment={id:id(),worksheet_id:legacy.id,worksheet_publication_id:id(),publication_hash:'c'.repeat(64),title:'Frozen task',target_count:2,progress:{submitted:1,roster:2},state:'closed',schedule:{due_at_utc:'2026-10-01 12:00:00'}};
const receipt={student:'Submitted',submission_id:id(),submitted_at_utc:'2026-10-01 10:15:00'};
let failSave=false, holdSave=false, releaseSave=null, failCommittedSave=false;
let failLoad=true, holdCreate=true, releaseCreate=null;
if(serveOnly){failLoad=false;holdCreate=false;}
const held=async getRelease=>{
  const deadline=Date.now()+10000;
  while(!getRelease()&&Date.now()<deadline)await delay(10);
  assert.equal(typeof getRelease(),'function','Expected the server to hold a command');
};
const saveReceipts=new Map();
const checks=new Map();let consent=false,wrongDetail=false;
function addCheck(w,state){
  const item={id:id(),worksheet:{id:w.id},revision:{id:w.current_revision_id,revision_no:1},is_stale:false,state,updated_at_utc:'2026-10-12 09:00:00'};
  checks.set(item.id,item);return item;
}
const server=createServer(async(req,res)=>{
  try{
    const url=new URL(req.url,'http://localhost');
    if(await servePlatformUi(url,res))return;
    if(url.pathname.startsWith('/wp-json/oj-ai/v1/')){
      const route=url.pathname.replace('/wp-json/oj-ai/v1','');let input=null;
      if(req.method==='POST'){let text='';for await(const chunk of req)text+=chunk;input=JSON.parse(text);assert.equal(req.headers['x-wp-nonce'],'workflow-test-nonce');assert.equal(req.headers['idempotency-key'],input.command_id);}
      requests.push({route,method:req.method,input});
      if(failLoad&&route==='/assessment-projects'&&req.method==='GET'){
        failLoad=false;res.writeHead(503,{'Content-Type':'application/json'}).end(JSON.stringify({message:'평가 목록을 불러오지 못했습니다.'}));return;
      }
      if(route.endsWith('/revisions')&&saveReceipts.has(input?.command_id)){
        res.writeHead(200,{'Content-Type':'application/json'}).end(JSON.stringify({ok:true,data:saveReceipts.get(input.command_id)}));return;
      }
      let data={},status=200;
      if(route==='/assessment-projects'&&req.method==='GET')data={projects:[...projects.values()].filter(p=>p.archived===(url.searchParams.get('archived')==='1')).map(p=>({...p,worksheet_count:p.worksheets.length}))};
      else if(route==='/assessment-projects'){
        if(holdCreate){holdCreate=false;await new Promise(resolve=>{releaseCreate=resolve;});releaseCreate=null;}
        const source=projects.get(input.payload.copy_from);const configuration=source?structuredClone(source.configuration):empty();
        if(source){for(const g of configuration.learning_goals)g.goal_id=id();for(const s of configuration.achievement_standards)s.standard_id=id();for(const c of configuration.criteria){c.criterion_id=id();for(const l of c.levels)l.level_key=id();}}
        const p={project_id:id(),title:input.payload.title,revision_id:id(),revision_no:1,state:'draft',archived:false,lock_version:0,content_hash:'a'.repeat(64),rubric_content_hash:'b'.repeat(64),configuration,worksheets:[],history:[]};p.current_revision_id=p.revision_id;projects.set(p.project_id,p);data={project:p};status=201;
      }else if(route==='/contexts')data={items:deployOnly?[{...group,id:'east',label:'East'},group]:[group]};
      else if(route==='/assignments' || route.startsWith('/assignments/')){
        if(deployOnly && route==='/assignments' && url.searchParams.get('context_id')==='east'){
          res.writeHead(200,{'Content-Type':'application/json'}).end(JSON.stringify({ok:true,data:{items:[{...deployment,id:'01K00000000000000000000022',title:'East task'}]},meta:{}}));return;
        }
        for(const key of ['id','type','revision'])assert.equal(url.searchParams.get('context_'+key),group[key]);
        if(route==='/assignments')data={items:[deployment]};
        else if(route==='/assignments/'+deployment.id)data={assignment:deployment,targets:[]};
        else if(route==='/assignments/'+deployment.id+'/submissions'){assert.equal(url.searchParams.get('projection'),'receipt');data={assignment:{id:deployment.id,publication_id:deployment.worksheet_publication_id,title:deployment.title},items:[receipt,{student:'Missing',submission_id:null}]};}
        else throw Error('Unexpected deployment request');
      }else if(route==='/submissions/'+receipt.submission_id){
        assert.equal(url.searchParams.get('projection'),'receipt');for(const key of ['id','type','revision'])assert.equal(url.searchParams.get('context_'+key),group[key]);
        data={submission:{...receipt,assignment_id:deployment.id,answers:{q1:'First line\nSecond line\nLast line'},files:[]}};
      }else if(route==='/worksheets'){
        if(deployOnly){res.writeHead(403,{'Content-Type':'application/json'}).end(JSON.stringify({message:'Worksheet catalog denied'}));return;}
        data={items:[...worksheets.values()]};
      }
      else if(route==='/worksheet-evaluations'){
        const worksheet=url.searchParams.get('worksheet_id');assert.ok(worksheets.has(worksheet));
        const items=[...checks.values()].reverse().filter(item=>item.worksheet.id===worksheet);
        data={items:url.searchParams.get('view')==='latest'?items.filter(item=>item.revision.id===url.searchParams.get('revision_id')).slice(0,1):items};
      }else if(route.startsWith('/worksheet-evaluations/')){
        const item=checks.get(route.split('/')[2]);assert.ok(item);
        data={evaluation:wrongDetail?{...item,worksheet:{id:legacy.id}}:item,result:item.state==='reviewed'?{findings:[{title:'Evidence needed',rationale:'Support the second claim.',recommendation:'Add a source.',evidence:[]}]}:null,reviews:[]};
      }else if(route==='/settings/external-ai-consent')data={external_ai_consent:{consent:{effective:consent,state:consent?'approved':'missing'}}};
      else if(route.startsWith('/worksheet-revisions/')){
        const rev=route.split('/')[2],w=[...worksheets.values()].find(s=>s.current_revision_id===rev);assert.ok(w);
        const revision={id:rev,document_hash:'c'.repeat(64),revision_no:1};
        if(route.endsWith('/commands/evaluate')){
          assert.ok(consent);assert.deepEqual(input.expected,{expected_revision_id:rev,expected_source_hash:revision.document_hash});data={evaluation:addCheck(w,'queued')};
        }else if(route.endsWith('/preview')){
          assert.equal(url.searchParams.get('projection'),'student');
          data={worksheet_id:w.id,revision,preview:{projection:{kind:'student',student_document:{schema_id:'oj_ai.student_document',payload:{nodes:['Question A','Question B'].map(label=>({type:'oj_ai_response',label,help_text:'Prompt for '+label}))}}}}};
        }else data={revision};
      }else if(route.startsWith('/worksheets/') && route.endsWith('/assessment-project')){
        const w=worksheets.get(route.split('/')[2]);assert.ok(w?.pin);data={project:w.pin};
      }else if(route.endsWith('/gradebook-mode')){
        const sheet=worksheets.get(route.split('/')[2]);assert.ok(sheet);
        if(input){assert.equal(input.expected.mode,sheet.mode||'auto');sheet.mode=input.payload.mode;}
        data={mode:sheet.mode||'auto'};
      }
      else if(/^\/worksheets\/[^/]+$/.test(route))data={worksheet:worksheets.get(route.split('/')[2])};
      else {
        const p=projects.get(route.split('/')[2]);if(!p){res.writeHead(404,{'Content-Type':'application/json'}).end(JSON.stringify({message:'Not found'}));return;}
        if(route.endsWith('/archive')){
          assert.equal(input.expected.lock_version,p.lock_version);assert.equal(typeof input.payload.archived,'boolean');
          p.archived=input.payload.archived;p.lock_version++;
        }else if(route.endsWith('/revisions')){
          if(failSave){res.writeHead(409,{'Content-Type':'application/json'}).end(JSON.stringify({message:'다른 창에서 평가 기준이 변경되었습니다.'}));return;}
          assert.equal(input.expected.revision_id,p.current_revision_id);Object.assign(p,input.payload,{revision_id:id(),revision_no:p.revision_no+1,lock_version:p.lock_version+1});p.current_revision_id=p.revision_id;p.history.unshift({revision_id:p.revision_id,revision_no:p.revision_no,state:p.state,created_at_utc:'2026-09-07 12:00:00'});
        }else if(route.includes('/worksheets')){
          assert.equal(p.state,'confirmed');assert.equal(input.expected.revision_id,p.revision_id);
          const source=worksheets.get(input.payload.worksheet_id);const w={id:id(),current_revision_id:id(),title:source?source.title+' copy':input.payload.title,state:'draft'};
          w.pin={project_id:p.project_id,revision_id:p.revision_id,revision_no:p.revision_no,configuration:structuredClone(p.configuration)};
          worksheets.set(w.id,w);p.worksheets.push({worksheet_id:w.id,title:w.title,state:w.state,revision_id:w.current_revision_id,criteria_revision_no:p.revision_no,project_revision_id:p.revision_id});data={worksheet_id:w.id,project_id:p.project_id};
        }
        if(!data.worksheet_id)data={project:p};
      }
      if(route.endsWith('/revisions')){
        data=structuredClone(data);saveReceipts.set(input.command_id,data);
        if(holdSave){holdSave=false;await new Promise(resolve=>{releaseSave=resolve;});releaseSave=null;}
        if(failCommittedSave){failCommittedSave=false;res.writeHead(503,{'Content-Type':'application/json'}).end(JSON.stringify({message:'저장 응답을 확인하지 못했습니다. 다시 시도해 주세요.'}));return;}
      }
      res.writeHead(status,{'Content-Type':'application/json'}).end(JSON.stringify({ok:true,data,meta:{next_cursor:null}}));return;
    }
    if(url.pathname.includes('/oj-console/')){res.setHeader('Content-Type','text/html; charset=utf-8');res.end(html(Object.fromEntries(url.searchParams),projects.get(url.searchParams.get('project_id')),url.pathname.endsWith('/assignments')?'assignment':'projects'));return;}
    const file=path.resolve(root,'.'+decodeURIComponent(url.pathname));if(!file.startsWith(root+path.sep)){res.writeHead(403).end();return;}
    res.setHeader('Content-Type',({'.js':'text/javascript','.css':'text/css','.svg':'image/svg+xml'}[path.extname(file)]||'application/octet-stream'));res.end(await readFile(file));
  }catch(error){res.writeHead(500).end(String(error.stack));}
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
if(serveOnly){
  console.log(`Local in-memory project fixture: http://127.0.0.1:${server.address().port}/oj-console/addons/oj-ai-dashboard/projects`);
  await new Promise(()=>{});
}
const {chromium}=await loadPlaywright();const browser=await chromium.launch({...browserLaunchOptions(),headless:true});const page=await browser.newPage({viewport:{width:1440,height:1000}});
const errors=[];page.on('pageerror',e=>errors.push(e.message));
const base=`http://127.0.0.1:${server.address().port}/oj-console/addons/oj-ai-dashboard/projects`;
const artifacts=process.env.OJAI_ARTIFACT_DIR||path.join(root,'tests/artifacts/assessment-projects');await mkdir(artifacts,{recursive:true});
const action=name=>page.locator(`[data-action="${name}"]`);
const fit=async()=>{assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth+1),false,'Page overflow');assert.deepEqual(await page.evaluate(()=>[...document.querySelectorAll('input,textarea,select,button')].filter(e=>e.getClientRects().length).filter(e=>{
  if(e.getBoundingClientRect().right<=innerWidth+1)return false;
  const scroll=e.closest('[data-internal-scroll]');
  return !(scroll&&scroll.getAttribute('role')==='region'&&scroll.tabIndex===0&&/auto|scroll/.test(getComputedStyle(scroll).overflowX)&&scroll.scrollWidth>scroll.clientWidth&&scroll.getBoundingClientRect().right<=innerWidth+1);
}).map(e=>({tag:e.tagName,action:e.dataset.action,name:e.getAttribute('aria-label')||e.textContent}))),[],'Controls must fit, or belong to a named keyboard-accessible actual internal scroll region');};
try{
  await page.goto(base);
  await page.getByText('평가 목록을 불러오지 못했습니다.',{exact:true}).waitFor();
  await action('reload').click();await action('new').click();
  await page.locator('dialog input').fill('Evidence assessment');await page.locator('dialog [type=submit]').click();
  await held(()=>releaseCreate);
  assert.equal(await page.locator('dialog').getAttribute('aria-busy'),'true');
  assert.equal(await page.locator('dialog button:enabled,dialog input:enabled').count(),0,'Pending commands disable dialog controls');
  await page.keyboard.press('Escape');assert.equal(await page.locator('dialog').evaluate(node=>node.open),true,'Escape must not abandon a pending command');
  releaseCreate();
  await page.waitForURL(/project_id=/);const projectId=new URL(page.url()).searchParams.get('project_id');
  await action('add-goal').waitFor();
  assert.equal(await page.locator('[data-workspace-navigation]').count(),0,'No duplicate global track inside an evaluation');
  assert.equal(await page.locator('[data-project-worksheet-select], [data-action="new-worksheet"], [data-action="copy-worksheet"]').count(),0,'Criteria must not expose worksheet creation or selection');
  await action('add-goal').click();await page.locator('[data-kind=goal]').fill('Explain a claim using evidence.');
  await action('add-standard').click();await page.locator('[data-kind=standard][data-prop=text]').fill('Compare sources and support a reasoned conclusion.');
  await action('add-criterion').click();await page.locator('[data-kind=criterion][data-prop=label]').fill('Evidence use');await page.locator('[data-kind=criterion][data-prop=description]').fill('Evaluate the connection between observations and claims.');
  await page.locator('[data-kind=level][data-prop=label]').nth(0).fill('Supports the claim with relevant evidence.');await page.locator('[data-kind=level][data-prop=label]').nth(1).fill('No supporting evidence.');
  const longDescription='가'.repeat(249)+'\n'+'나'.repeat(250);
  assert.equal(await page.locator('[data-kind=level][data-prop=label]').first().getAttribute('maxlength'),'500');
  for(let i=0;i<5;i++)await action('add-level').click();
  for(let i=0;i<7;i++){
    await page.locator('[data-kind=level][data-prop=label]').nth(i).fill(i===0?longDescription:`Observable performance ${i+1}`);
    await page.locator('[data-kind=level][data-prop=points]').nth(i).fill(String(20-i*2));
  }
  await page.locator('[data-kind="exception"][data-prop="not_submitted"]').fill('0');
  const absenceScore=page.locator('[data-kind="exception"][data-prop="long_absence"]');
  assert.equal(await absenceScore.getAttribute('max'),'20');
  await absenceScore.fill('21');
  assert.equal(await absenceScore.evaluate(input=>input.validity.rangeOverflow),true);
  await page.locator('[data-kind="exception"][data-prop="long_absence"]').fill('5');
  await page.screenshot({path:path.join(artifacts,'criteria-desktop.png'),fullPage:true});await fit();
  await page.setViewportSize({width:390,height:844});await fit();await page.screenshot({path:path.join(artifacts,'criteria-mobile.png'),fullPage:true});
  assert.deepEqual(await page.locator('[data-criteria-form] :invalid').evaluateAll(inputs=>inputs.map(i=>[i.dataset.kind,i.dataset.prop,i.validationMessage])),[]);
  // Restore the form's focus and scroll position after the full-page mobile capture.
  await action('confirm').focus();
  await action('confirm').scrollIntoViewIfNeeded();
  await action('confirm').click();
  await page.waitForURL(u=>u.searchParams.get('stage')==='author').catch(async error=>{
    throw new Error('Confirm did not open author stage: '+await page.locator('[role="status"]').allTextContents()+'; URL '+page.url(),{cause:error});
  });
  const savedLevels=projects.get(projectId).configuration.criteria[0].levels;
  assert.deepEqual(projects.get(projectId).configuration.exception_scores,{not_submitted:'0',long_absence:'5'});
  assert.equal(savedLevels.length,7);assert.equal(savedLevels[0].label,longDescription);
  assert.deepEqual(savedLevels.map(l=>Number(l.points)),[20,18,16,14,12,10,8]);
  const openDesign=async()=>{await page.locator('a[data-workflow-step="author"]').click();await page.locator('[data-author-list="1"] [data-design-library]').waitFor();};
  const chooseSheet=async(sheetId)=>{await openDesign();await page.locator('[data-design-library]').getByRole('link',{name:worksheets.get(sheetId).title,exact:true}).first().click();await page.waitForURL(u=>u.searchParams.get('worksheet_id')===sheetId&&!u.searchParams.has('author_view'));};
  for(const title of ['Source analysis','Written conclusion']){
    if(await page.locator('[data-design-library]').count()===0)await openDesign();
    const previous=new URL(page.url()).searchParams.get('worksheet_id');
    await action('new-worksheet').click();await page.locator('[data-project-dialog] input').fill(title);await page.locator('[data-project-dialog] [type=submit]').click();await page.waitForURL(u=>u.pathname.endsWith('/projects')&&u.searchParams.get('worksheet_id')!==previous);
    await page.locator('#oj-ai-worksheet-authoring-app').waitFor({state:'attached'});
  }
  const beforeCopy=new URL(page.url()).searchParams.get('worksheet_id');
  await openDesign();
  const gradebook=page.locator(`[data-action="gradebook-mode"][data-worksheet="${beforeCopy}"]`);
  for(const mode of ['writing','graded']){
    await gradebook.click();const modeSelect=page.getByRole('combobox',{name:'활동지 구분'});
    const modeDialog=page.locator('[data-project-dialog]');
    await modeSelect.selectOption(mode);await modeDialog.getByRole('button',{name:'저장',exact:true}).click();await modeDialog.waitFor({state:'hidden'});
    await gradebook.click();await modeSelect.waitFor();assert.equal(await modeSelect.inputValue(),mode);
    await modeDialog.getByRole('button',{name:'취소'}).click();
  }
  await action('copy-worksheet').click();await page.locator('[data-project-dialog] select').selectOption('0');await page.locator('[data-project-dialog] [type=submit]').click();await page.waitForURL(u=>u.pathname.endsWith('/projects')&&u.searchParams.get('worksheet_id')!==beforeCopy);
  assert.equal(projects.get(projectId).worksheets.length,3);assert.equal(worksheets.get(legacy.id).title,'Existing worksheet');
  await page.locator('#oj-ai-worksheet-authoring-app').waitFor({state:'attached'});
  assert.equal(await page.locator('[data-project-content] .table').count(),0,'No second worksheet-selection track');
  const selectedId=new URL(page.url()).searchParams.get('worksheet_id');
  const scopeContext={type:'class',id:'class:30',revision:'test-context-revision'};
  await page.evaluate(({context,assignmentId,publicationId})=>window.OJAIWorkflow.setSelection({context,assignmentId,publicationId,publicationHash:'a'.repeat(64)}),{context:scopeContext,assignmentId:id(),publicationId:id()});
  const nextWorksheet=projects.get(projectId).worksheets.find(w=>w.worksheet_id!==selectedId).worksheet_id;
  await chooseSheet(nextWorksheet);
  await page.waitForURL(u=>u.searchParams.get('worksheet_id')===nextWorksheet);
  let changedUrl=new URL(page.url());
  assert.equal(changedUrl.searchParams.get('context_id'),scopeContext.id,'Switching worksheets retains the selected class');
  assert.equal(changedUrl.searchParams.get('context_revision'),scopeContext.revision);
  for(const key of ['assignment_id','publication_id','publication_hash'])assert.equal(changedUrl.searchParams.has(key),false,'Changing worksheets clears stale deployment identifiers');
  await chooseSheet(selectedId);
  await page.waitForURL(u=>u.searchParams.get('worksheet_id')===selectedId);
  projects.get(projectId).current_checks=[{worksheet_id:selectedId,revision_id:worksheets.get(selectedId).current_revision_id,state:'reviewed',updated_at_utc:'2026-10-12 09:00:00'}];
  addCheck(worksheets.get(selectedId),'reviewed');
  // Native project keeps its separate eighth publication step.
  assert.deepEqual(await page.locator('nav[aria-label="평가 단계"] [data-workflow-step]').evaluateAll(nodes=>nodes.map(n=>n.dataset.workflowStep)),['criteria','author','review','assignment','submissions','assessment','report','release']);
  assert.equal(await page.locator('[data-project-header] .ojp-assessment-steps').count(),0,'The stage bar sits under the work bar, not inside it');
  assert.equal(await page.locator('[data-project-header] .ojp-back-link').innerText(),'← 평가 목록');
  assert.equal(await page.locator('.oj-ai-project-menu, .oj-ai-project-crumbs').count(),0,'No breadcrumb or overflow menu in the work bar');
  for(const stage of ['review','assignment','assessment','report']){
    await page.locator(`a[data-workflow-step="${stage}"]`).click();await page.waitForURL(u=>u.searchParams.get('stage')===stage);
    if(stage==='review'){
      const table=page.locator('[data-project-review-list] table');await table.waitFor();
      for(const width of [1440,390]){
        await page.setViewportSize({width,height:900});await fit();
        assert.equal(await table.locator('tbody tr').first().evaluate(n=>getComputedStyle(n).display),'table-row','Review keeps all data columns in a semantic table');
        if(width===390)assert.equal(await table.evaluate(n=>{const region=n.closest('[data-internal-scroll]');return region?.tabIndex===0&&region.getAttribute('role')==='region'&&region.scrollWidth>region.clientWidth;}),true,'Narrow review exposes an actual named keyboard-scrollable table region');
        await page.screenshot({path:path.join(artifacts,'project-review-'+width+'.png'),fullPage:true});
      }
      assert.equal(await table.locator('tbody tr:visible').count(),3);
      assert.equal(await page.locator('#oj-ai-worksheet-authoring-app').count(),0);
      const row=table.locator(`[data-review-worksheet="${selectedId}"]`);
      assert.match(await row.innerText(),/점검 완료/);assert.match(await row.innerText(),/09:00:00 UTC/);
      const unreviewed=table.locator(`[data-review-worksheet="${nextWorksheet}"]`);
      const start=unreviewed.getByRole('button',{name:'점검 실행',exact:true}),result=row.getByRole('button',{name:'점검 결과'});
      const reviewDialog=page.locator('[data-project-dialog]'),urlBefore=page.url(),sent=()=>requests.filter(r=>r.route.endsWith('/commands/evaluate')&&r.method==='POST').length;
      const close=async()=>{await reviewDialog.getByRole('button',{name:'닫기'}).click();assert.equal(page.url(),urlBefore);};
      assert.equal(await table.getByRole('button',{name:'점검 결과'}).count(),1);
      await row.getByRole('button',{name:/차 기준/}).click();
      const modal=page.getByRole('dialog',{name:/활동지 연결 기준/});await modal.waitFor();assert.match(await modal.innerText(),/Observable performance 7 · 8점/);
      await modal.getByRole('button',{name:'닫기'}).click();
      await result.click();await reviewDialog.getByRole('button',{name:'Evidence needed'}).click();
      await reviewDialog.getByText('Support the second claim.').waitFor();await close();assert.ok(await result.evaluate(n=>n===document.activeElement));
      wrongDetail=true;await result.click();await reviewDialog.getByRole('alert').waitFor();assert.doesNotMatch(await reviewDialog.innerText(),/Support the second claim/);await close();wrongDetail=false;
      await row.getByRole('button',{name:'이력'}).click();await reviewDialog.getByRole('button',{name:/버전 1/}).click();await reviewDialog.getByRole('button',{name:'Evidence needed'}).waitFor();await close();
      await row.locator('[data-mode="questions"]').click();await reviewDialog.getByRole('button',{name:'Question B',exact:true}).click();
      await reviewDialog.getByText('Prompt for Question B').waitFor();assert.doesNotMatch(await reviewDialog.innerText(),/Question A/);await close();
      const inline=page.locator('[data-review-confirmation]'),closeInline=async()=>{await inline.getByRole('button',{name:'닫기'}).click();assert.equal(page.url(),urlBefore);};
      await start.click();await inline.getByRole('alert').waitFor();assert.equal(await inline.getByRole('checkbox').count(),0);await closeInline();
      consent=true;await start.click();const ack=inline.getByRole('checkbox'),submit=inline.getByRole('button',{name:'확인 후 점검 시작'});
      await ack.waitFor();assert.ok(await submit.isDisabled());assert.equal(await page.locator('dialog[open]').count(),0);assert.equal(await inline.evaluate(e=>e.previousElementSibling.dataset.reviewWorksheet),nextWorksheet);
      await ack.check();await closeInline();assert.equal(sent(),0);
      await start.click();await ack.waitFor();assert.ok(await submit.isDisabled());await ack.check();await submit.click();
      await inline.getByRole('status').filter({hasText:'요청이 접수되었습니다. 점검 대기'}).waitFor();assert.equal(sent(),1);await closeInline();
      assert.ok(await unreviewed.getByRole('button',{name:'점검 결과'}).evaluate(n=>n===document.activeElement));
      await row.getByRole('link',{name:'개별 화면'}).click();await page.waitForURL(u=>!u.searchParams.has('review_view'));
    }
    await page.getByRole('combobox',{name:'현재 평가의 활동지'}).waitFor();
    assert.equal(new URL(page.url()).pathname,new URL(base).pathname);
    assert.equal(new URL(page.url()).searchParams.get('worksheet_id'),selectedId);
    assert.equal(new URL(page.url()).searchParams.get('context_id'),scopeContext.id,'Seven workflow stages retain the selected class');
    assert.equal(await page.locator('[data-oj-ai-workflow]').count(),1);
    assert.equal(await page.locator('[data-workspace-navigation], [data-action="new-worksheet"], [data-action="copy-worksheet"]').count(),0,'Later stages must contain neither duplicate navigation nor authoring commands');
    assert.equal(await page.locator('[data-project-stage-body] > *').count(),1);
    assert.equal(await page.locator(stage==='review'?'#oj-ai-worksheet-authoring-app':stage==='assignment'?'#oj-ai-assignment-app':'#oj-ai-submission-review-app').count(),1);
  }
  await page.goto(base);await page.getByRole('link',{name:'Evidence assessment',exact:true}).click();
  const overview=page.locator('[data-project-overview]');await overview.waitFor();
  assert.match(await overview.innerText(),/Explain a claim using evidence\./);assert.match(await overview.innerText(),/Evidence use/);
  assert.equal(await overview.getByRole('link',{name:'Source analysis',exact:true}).count(),1);
  assert.equal(await page.locator('[data-criteria-form],[data-project-worksheet-select],nav select').count(),0);
  const links=page.locator('nav.ojp-assessment-steps a');
  const lineCount=async()=>new Set(await links.evaluateAll(nodes=>nodes.map(n=>Math.round(n.getBoundingClientRect().top)))).size;
  await page.setViewportSize({width:390,height:844});assert.equal(await page.locator('nav.ojp-assessment-steps a:visible').count(),8);assert.equal(await lineCount(),1);await fit();
  await page.setViewportSize({width:1440,height:1000});assert.equal(await lineCount(),1);await page.getByText('평가 관리',{exact:true}).click();
  await action('copy').click();await page.locator('[data-project-dialog] input').fill('Independent assessment');await page.locator('[data-project-dialog] [type=submit]').click();await page.waitForURL(u=>u.searchParams.get('project_id')!==projectId);
  const copiedId=new URL(page.url()).searchParams.get('project_id');await page.locator('[data-kind=goal]').fill('Different goal.');await action('save').click();await page.getByText('평가 기준 작업본을 저장했습니다.',{exact:true}).waitFor();
  assert.equal(new URL(page.url()).searchParams.has('context_id'),false,'A copied independent evaluation does not inherit a class selection');
  assert.notEqual(projects.get(copiedId).configuration.learning_goals[0].goal_id,projects.get(projectId).configuration.learning_goals[0].goal_id);assert.equal(projects.get(projectId).configuration.learning_goals[0].text,'Explain a claim using evidence.');assert.equal(projects.get(copiedId).worksheets.length,0);
  const copiedUrl=page.url(), criteriaBeforeArchive=projects.get(copiedId).revision_no;
  await page.locator('[data-project-title]').click();await page.getByText('평가 관리',{exact:true}).click();
  await action('archive').click();await page.getByRole('button',{name:'취소',exact:true}).click();
  assert.equal(projects.get(copiedId).archived,false,'Cancelling archival changed the project');
  await action('archive').click();await page.locator('[data-project-dialog] [type=submit]').click();
  await page.getByText('평가를 보관했습니다.',{exact:true}).waitFor();
  assert.equal(projects.get(copiedId).revision_no,criteriaBeforeArchive,'Archive must not create a criteria revision');
  await page.locator('[data-project-header] .ojp-back-link').click();
  await page.locator('[data-action=restore]').waitFor();
  assert.equal(await page.getByRole('link',{name:'Independent assessment',exact:true}).count(),1);
  await page.getByRole('radio',{name:'작업본',exact:true}).check();
  await page.getByText('작업본 1개',{exact:true}).waitFor();
  assert.equal(await page.getByRole('link',{name:'Independent assessment',exact:true}).count(),0);
  await page.getByRole('radio',{name:'보관함',exact:true}).check();
  await page.getByText('보관된 평가 1개',{exact:true}).waitFor();
  await action('restore').click();await page.locator('[data-project-dialog] [type=submit]').click();
  await page.getByText('평가를 활성 목록으로 복원했습니다.',{exact:true}).waitFor();
  assert.equal(projects.get(copiedId).archived,false);
  assert.equal(projects.get(copiedId).revision_no,criteriaBeforeArchive);
  await page.goto(copiedUrl);await action('save').waitFor();
  holdSave=true;
  await page.locator('[data-kind=goal]').fill('Goal at save time.');await action('save').click();
  await page.waitForFunction(()=>document.querySelector('[data-action=save]').disabled);
  await page.locator('[data-kind=goal]').fill('Goal typed during save.');
  await page.locator('[data-field=title]').fill('Title typed during save.');
  await held(()=>releaseSave);releaseSave();
  await page.getByText('저장했습니다. 이후 추가한 변경 내용은 아직 저장되지 않았습니다.',{exact:true}).waitFor();
  assert.equal(await page.locator('[data-kind=goal]').inputValue(),'Goal typed during save.');
  assert.equal(await page.locator('[data-field=title]').inputValue(),'Title typed during save.');
  assert.equal(await page.locator('[data-save-state]').textContent(),'저장하지 않은 변경');
  assert.equal(projects.get(copiedId).configuration.learning_goals[0].text,'Goal at save time.');
  await action('save').click();await page.getByText('평가 기준 작업본을 저장했습니다.',{exact:true}).waitFor();
  assert.equal(projects.get(copiedId).configuration.learning_goals[0].text,'Goal typed during save.');
  assert.equal(projects.get(copiedId).title,'Title typed during save.');
  holdSave=true;await action('confirm').click();
  await page.waitForFunction(()=>document.querySelector('[data-action=confirm]').disabled);
  await page.locator('[data-kind=goal]').fill('Another change during confirmation.');
  await held(()=>releaseSave);releaseSave();
  await page.getByText('저장했습니다. 이후 추가한 변경 내용은 아직 저장되지 않았습니다.',{exact:true}).waitFor();
  assert.equal(new URL(page.url()).searchParams.get('stage'),'criteria','A late confirmation must not navigate away from new input');
  assert.equal(await page.locator('[data-kind=goal]').inputValue(),'Another change during confirmation.');
  const beforeRetry=projects.get(copiedId).revision_no;
  failCommittedSave=true;await page.locator('[data-kind=goal]').fill('Recover an uncertain save.');await action('save').click();
  await page.getByText('저장 응답을 확인하지 못했습니다. 다시 시도해 주세요.',{exact:true}).waitFor();
  const uncertain=requests.filter(r=>r.route.endsWith('/revisions')).at(-1);
  await action('save').click();await page.getByText('평가 기준 작업본을 저장했습니다.',{exact:true}).waitFor();
  const replay=requests.filter(r=>r.route.endsWith('/revisions')).at(-1);
  assert.deepEqual(replay.input,uncertain.input,'Retry must replay the same command and payload');
  assert.equal(projects.get(copiedId).revision_no,beforeRetry+1,'Uncertain retry must not add another revision');
  failSave=true;await page.locator('[data-kind=goal]').fill('Unsaved change.');await action('save').click();await page.getByText('다른 창에서 평가 기준이 변경되었습니다.',{exact:true}).waitFor();assert.equal(await page.locator('[data-kind=goal]').inputValue(),'Unsaved change.');
  assert.equal(requests.some(r=>r.route.includes('/settings/')&&r.method==='POST'),false,'Project criteria must never write global settings');assert.deepEqual(errors,[]);
  await page.goto(base+'?list=deployed');const frozen=page.getByRole('row').filter({hasText:deployment.title});
  await frozen.getByRole('link',{name:deployment.title,exact:true}).click();await page.locator('[data-role="assignment-detail"]:visible').waitFor();
  assert.equal(await page.locator('[data-detail="title"]').innerText(),deployment.title);assert.equal(await page.locator('[data-detail="progress"]').innerText(),'1 / 2');
  await page.goto(base+'?list=deployed');await frozen.getByRole('link',{name:/제출 현황/}).click();
  await page.locator('[data-receipt-rows] tr').nth(1).waitFor();const receiptUrl=new URL(page.url());
  for(const [key,value] of Object.entries({assignment_id:deployment.id,publication_id:deployment.worksheet_publication_id,context_id:group.id,context_revision:group.revision}))assert.equal(receiptUrl.searchParams.get(key),value);
  const roster=page.locator('[data-receipt-rows]'),trigger=roster.getByRole('button',{name:'Submitted 제출 원문'});
  await trigger.click();await roster.getByText('First line Second line Last line',{exact:true}).waitFor();
  for(const width of [1365,390,320]){
    await page.setViewportSize({width,height:900});
    const layout=await roster.evaluate((body,timestamp)=>{
      const row=body.querySelector('tr:has([aria-expanded="true"])'),table=body.closest('table'),headers=Array.from(table.tHead.rows[0].cells);
      const textTop=e=>{const range=document.createRange();range.selectNodeContents(e.firstChild);return range.getClientRects()[0].top;};
      return {headers:headers.map(h=>[h.innerText,h.scope]),displays:[table,row,...row.cells].map(e=>getComputedStyle(e).display),
        aligned:[...body.rows].every(r=>[...r.cells].every((c,i)=>Math.abs(c.getBoundingClientRect().left-headers[i].getBoundingClientRect().left)<1)),
        tops:[row.querySelector('button[aria-controls]'),row.cells[1],row.cells[2]].map(textTop),border:parseFloat(getComputedStyle(row.cells[1]).borderBottomWidth),
        typography:[row.querySelector('button[aria-controls]'),...row.cells].map(element=>{const style=getComputedStyle(element);return{tag:element.tagName,classes:element.className,font:style.font,padding:style.padding,verticalAlign:style.verticalAlign,minHeight:style.minHeight,top:element.getBoundingClientRect().top,height:element.getBoundingClientRect().height,html:element.innerHTML.slice(0,100)};}),
        sameRow:row.querySelector('[data-receipt-detail]').innerText.includes('Last line'),timestamp:row.cells[2].innerText===new Date(timestamp.replace(' ','T')+'Z').toLocaleString(),
        missing:body.rows[1].cells[2].innerText,fits:document.documentElement.scrollWidth<=innerWidth && table.getBoundingClientRect().right<=innerWidth+1};
    },receipt.submitted_at_utc);
    assert.deepEqual(layout.headers,[['학생','col'],['제출 여부','col'],['제출 시각','col']]);assert.deepEqual(layout.displays,['table','table-row','table-cell','table-cell','table-cell']);
    assert.equal(layout.missing,'–');assert.ok(layout.aligned&&layout.sameRow&&layout.timestamp&&layout.fits&&layout.border>=1,JSON.stringify(layout));assert.ok(Math.max(...layout.tops)-Math.min(...layout.tops)<=3,JSON.stringify(layout));
  }
  deployOnly=true;await page.goto(base);await page.getByRole('link',{name:'East task',exact:true}).waitFor();
  assert.equal(await page.getByRole('radio').count(),1);assert.equal(await page.getByRole('radio',{name:'배포본'}).isChecked(),true);
  assert.equal(await action('new').count(),0);assert.equal(await page.locator('a[href*="stage=submissions"]').count(),0);
  assert.equal(await page.locator('.oj-ai-project-menu').count(),0);assert.equal(await page.locator('[data-project-header][data-ojp-item-nav]').count(),0,'The list keeps the platform local navigation');
  await page.getByRole('link',{name:deployment.title,exact:true}).click();await page.locator('[data-role="assignment-detail"]:visible').waitFor();
  assert.equal(await page.locator('[data-detail="context"]').innerText(),'West');assert.equal(await page.locator('[data-action="view-submissions"]').count(),0);
  assert.deepEqual(errors,[]);console.log('PASS: scoped project overview, worksheet editing, criteria, archive and recovery, deployment-only real page entry, both groups, denied worksheet catalog, no receipt actions.');
}finally{releaseSave?.();releaseCreate?.();await browser.close();await new Promise(resolve=>server.close(resolve));}
