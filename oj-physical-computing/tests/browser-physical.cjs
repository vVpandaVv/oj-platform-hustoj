'use strict';
const fs=require('node:fs'),path=require('node:path'),http=require('node:http'),assert=require('node:assert/strict'),{execFileSync}=require('node:child_process');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'C:/Users/user/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const plugin=path.resolve(__dirname,'..'),workspace=path.resolve(plugin,'..'),output=path.resolve(process.env.PHYSICAL_UI_TEST_OUTPUT||path.join(workspace,'_notes/tmp/physical-flow-20261120/browser'));
assert(output.startsWith(path.join(workspace,'_notes')+path.sep),'Browser evidence must remain in the workspace notes directory.');const artifacts=!process.argv.includes('--no-artifacts');if(artifacts)fs.mkdirSync(output,{recursive:true});
const writeEvidence=(...args)=>{if(artifacts)fs.writeFileSync(...args);};
const verifiedFirmwareCache=process.env.PHYSICAL_UI_FIRMWARE_CACHE||path.join(workspace,'_notes/verification/oj-physical-computing-1.0.0-rc.3/browser/compiled-uno.json');
const ui=require('../resources/js/physical-computing.js'),exercise={...ui.unoExercise(),id:3,revision:1,ownerId:10,status:'published'},source='int n=0;void setup(){pinMode(13,OUTPUT);pinMode(5,OUTPUT);}void loop(){n++;digitalWrite(13,analogRead(A0)>=512);analogWrite(5,n%256);delay(20);}';
let sheet=null,deployment=null,submission=null,aiRequested=false,compiles=0,assessmentListGate=null,studentAIResultMode='partial',nextAssessmentId=1;const errors=[],checks=[],requests=[],appearances=[],screenChecks=[],firmwareProvenance=[],aiRequests=new Set(),aiResults=new Map(),assessmentRows=new Map(),navigationCache=new Map();
// D-011: the platform shell draws the physical computing local nav; the addon body no longer repeats it.
// Stand-in for the platform local nav that the shell inserts right after the addon page header (teacher console only).
function hubNavigation(mode,curriculum){if(mode!=='teacher')return '';const link=(href,label,active)=>'<a class="ojp-local-nav-link" href="'+href+'"'+(active?' aria-current="page"':'')+'>'+label+'</a>';return '<div class="ojp-local-nav-bar"><nav class="ojp-local-nav" aria-label="피지컬 컴퓨팅">'+link('/oj-console/addons/oj-physical-computing/lab','실습실',curriculum)+link('/','평가',!curriculum)+'</nav></div>';}
function holdAssessmentList(failure=false){assert.equal(assessmentListGate,null);let reached,release;const gate={failure,started:new Promise(resolve=>{reached=resolve;}),wait:new Promise(resolve=>{release=resolve;}),reached:()=>reached(),release:()=>{if(assessmentListGate===gate)assessmentListGate=null;release();}};assessmentListGate=gate;return gate;}
const scripts=['vendor/microbit-usb.js','js/physical-tools.bundle.js','js/live-session.js','js/i2c-registers.js','js/signal-lab.js','js/physical-computing.js','js/physical-assessment.bundle.js'];
const server=http.createServer(async(req,res)=>{try{const url=new URL(req.url,'http://localhost'),p=url.pathname;function send(v,status=200,type='application/json'){res.writeHead(status,{'Content-Type':type+'; charset=utf-8','Cache-Control':'no-store'});res.end(type==='application/json'?JSON.stringify(v):v);}if(p==='/oj-console/addons/oj-physical-computing/settings'){const config={mode:'teacher',restUrl:'/api/',nonce:'fixture-only'};return send('<!doctype html><html class="ojp-app" lang="ko"><meta charset="utf-8"><link rel="stylesheet" href="/resources/css/physical-computing.css"><link rel="stylesheet" href="/resources/css/physical.css"><div class="ojphysical ojpc-settings" data-pc-settings data-config="'+JSON.stringify(config).replaceAll('"','&quot;')+'"><header class="ojp-page-header"><div><p class="ojp-eyebrow">피지컬 컴퓨팅</p><h1>설정</h1></div></header>'+hubNavigation('teacher',false)+'<section><strong data-pc-runner-state></strong><span data-pc-runner-message></span><span data-pc-runner-version></span><span data-pc-database></span><div data-pc-runner-boards></div><button type="button" class="ojp-button" data-pc-runner-refresh>상태 새로고침</button><button type="button" class="ojp-button" data-pc-diagnostic>두 보드 실행 점검</button><div data-pc-diagnostic-results></div></section><form data-pc-settings-form><label for="u">실행 서비스 주소</label><input id="u" type="url" data-pc-field="runnerUrl" value="http://127.0.0.1:3038"><label for="t">실행 서비스 인증키</label><input id="t" type="password" data-pc-field="runnerToken"><label for="d">학생 기록 보관 기간(일)</label><input id="d" type="number" min="0" max="3650" required data-pc-field="retentionDays" value="365"><label><input type="checkbox" data-pc-field="deleteOnUninstall"> 삭제</label><p data-pc-settings-error role="alert"></p><button type="submit" class="ojp-button ojp-button--primary">저장</button></form><label for="c">설치·자동 연결 명령</label><input id="c" type="text" readonly data-pc-copy-source value="sudo bash /srv/plugin/runner/install.sh"></div>'+scripts.map(f=>'<script src="/resources/'+f+'"></script>').join('')+'</html>',200,'text/html');}if(p==='/'||/^\/(?:oj-console\/addons|oj-addons)\/oj-physical-computing(?:\/lab)?$/.test(p)){const mode=url.searchParams.get('mode')||(p.startsWith('/oj-addons/')?'student':'teacher'),curriculum=url.searchParams.has('lab')||p.endsWith('/lab'),config={mode,isAdmin:mode==='teacher',restUrl:'/api/',nonce:'fixture-only',userId:mode==='teacher'?10:20,compactEditor:true,shellNavigation:true,runnerReady:true,editorUrl:'/editor',simulatorHostUrl:'/resources/simulator/host.html',curriculumUrl:'/resources/curriculum/catalog.json'};return send('<!doctype html><html class="ojp-app" lang="ko"><meta charset="utf-8"><title>Physical computing fixture</title><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/platform-ui.css"><style>body{margin:16px;font:16px var(--ojp-font-sans);background:var(--ojp-color-surface);color:var(--ojp-color-ink)}*{box-sizing:border-box}</style><link rel="stylesheet" href="/resources/css/physical-computing.css"><link rel="stylesheet" href="/resources/css/physical.css"><div class="ojphysical ojpc-assessment" '+(curriculum?'data-ojpc-curriculum':mode==='teacher'?'data-oj-physical-assessment data-ojp-teacher-workspace="compact"':'data-oj-physical-assessment')+' data-config="'+JSON.stringify(config).replaceAll('"','&quot;')+'"><header class="ojp-page-header"><div><p class="ojp-eyebrow">피지컬 컴퓨팅</p><h1>'+(curriculum?'실습실':'평가')+'</h1></div></header>'+hubNavigation(mode,curriculum)+'<p data-pc-status role="status"></p><main data-pc-content></main></div>'+scripts.map(f=>'<script src="/resources/'+f+'"></script>').join('')+'</html>',200,'text/html');}
 if(p==='/platform-ui.css')return send(fs.readFileSync(path.resolve(plugin,'../oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css'),'utf8'),200,'text/css');
 if(/^\/fonts\/pretendard\/PretendardVariable\.subset\.\d+\.woff2$/.test(p)){res.writeHead(200,{'Content-Type':'font/woff2'});res.end(fs.readFileSync(path.resolve(plugin,'../oj-integration-rebuild/oj-platform/resources/ui/fonts/pretendard',path.basename(p))));return;}
 if(p.startsWith('/resources/')){const file=path.resolve(plugin,'.'+p);if(!file.startsWith(plugin+path.sep+'resources'+path.sep))return send({},403);const type=p.endsWith('.js')?'text/javascript':p.endsWith('.css')?'text/css':p.endsWith('.html')?'text/html':'application/json';return send(type==='application/json'?JSON.parse(fs.readFileSync(file,'utf8')):fs.readFileSync(file,'utf8'),200,type);}
 if(!p.startsWith('/api/'))return send('',204,'text/plain');let body='';for await(const chunk of req)body+=chunk;const input=body?JSON.parse(body):null,key=p.slice(5);requests.push({key,method:req.method,body:input});const assessmentMatch=/^teacher\/assessments\/(\d+)(?:\/(validate|distribution-preview|distribute|ai))?$/.exec(key),assessmentRow=assessmentMatch?assessmentRows.get(Number(assessmentMatch[1])):null;
 const publicDeployment=()=>({...deployment,data:{...deployment.data,sheet:{...deployment.data.sheet,referenceProject:undefined,exercise:{...deployment.data.sheet.exercise,scenarios:[]}}}});
 const studentSubmission=()=>({...submission,score:submission.state==='released'?submission.score:null,state:submission.state==='released'?'released':'submitted',data:submission.state==='released'?submission.data:{project:submission.data.project,explanation:submission.data.explanation}});
 if(key==='admin/settings')return send({runnerUrl:'http://127.0.0.1:3038',tokenConfigured:true,retentionDays:365,deleteOnUninstall:false,locked:{url:false,token:false},commands:{install:'sudo bash /canonical/oj-physical-computing/runner/install.sh --wp-root /srv/site',check:'sudo bash /canonical/oj-physical-computing/runner/install.sh --check'}});if(key==='admin/runner-status')return send({ready:true,boards:['microbit','arduino-uno']});if(key==='admin/diagnostic')return send({passed:true,durationMs:123,serverCpuPercent:10,availableMemoryBytes:1073741824});if(key==='status')return send({ready:true});if(key==='teacher/exercises')return send({items:[exercise],nextBeforeId:null});if(key==='teacher/exercises/3')return send(exercise);
 if(key==='teacher/classes')return send({items:[{id:7,title:'피지컬 컴퓨팅 수업'}],nextCursor:null});
 if(key==='teacher/groups')return send({available:true,items:[{id:5,title:'1학년 1반'}],nextCursor:null});
 if(key==='teacher/assessments'&&input){input.sheet.explanationPrompt??='입력에 따라 출력이 바뀌는 원리와 테스트한 내용을 설명하세요.';input.sheet.starterMode??='blank';const previous=input.id?assessmentRows.get(input.id):null;if(input.id)assert.equal(input.revision,previous.revision);sheet={id:input.id||nextAssessmentId++,revision:previous?previous.revision+1:1,title:input.sheet.exercise.title,board:input.sheet.exercise.board||'microbit',state:'draft',data:input.sheet};assessmentRows.set(sheet.id,sheet);return send(sheet);}
 if(key==='teacher/assessments'){const gate=assessmentListGate;if(gate){gate.reached();await gate.wait;if(gate.failure)return send({message:'목록 점검용 일시 오류'},503);}const rows=[...assessmentRows.values()].sort((a,b)=>b.id-a.id).map(({id,revision,title,board,state})=>({id,revision,title,board,state}));return send({items:rows,nextBeforeId:null});}if(assessmentMatch&&!assessmentMatch[2])return send(assessmentRow);
 if(assessmentMatch&&assessmentMatch[2]==='validate'){assert.equal(input.revision,assessmentRow.revision);sheet=assessmentRow;sheet.state='validated';sheet.revision++;sheet.data.validation={referenceChecked:false};return send(sheet);}
 if(key.endsWith('/design-review')){assert.equal(input.revision,sheet.revision);return send(input.action==='status'?{fingerprint:'fixture-route'}:{items:[{title:'원리 설명',alignment:'partial',evidence:'센서 값에 따라 LED를 켜세요.',suggestion:'설명할 조건을 보완하세요.'}]});}
 if(assessmentMatch&&assessmentMatch[2]==='distribution-preview')return send({groupId:5,title:'1학년 1반',students:1,contextRevision:'c1',rosterRevision:'r1',confirmationKey:'a'.repeat(32)});
 if(key.endsWith('/receipts/context')){const {id,parent_id,revision,class_id,group_id,title,board,state}=deployment;return send({id,parent_id,revision,class_id,group_id,title,board,state});}
 if(key.endsWith('/receipts/roster'))return send({items:[{displayName:'실습생',latest:submission&&{id:submission.id,created_at:submission.created_at}}],nextCursor:null});
 if(key.endsWith('/receipts'))return send({items:submission?[{id:submission.id,owner_id:submission.owner_id,created_at:submission.created_at}]:[],nextBeforeId:null});
 if(key.endsWith('/roster'))return send({items:[{displayName:'실습생',latest:submission&&{id:submission.id,state:submission.state}}],nextCursor:null});
 if(key.endsWith('/results'))return send({items:[{userId:20,displayName:'실습생',submission:submission&&{id:submission.id,revision:submission.revision,state:submission.state,review:submission.data.review||null}}],nextCursor:null,contextRevision:'c1',rosterRevision:'r1',title:deployment.title,target:'1학년 1반',criteria:deployment.data.sheet.rubric});
 if(/^teacher\/assessments\/deployments\/11\/students\/\d+\/workflow$/.test(key))return send({code:'workflow_unavailable',message:'공통 평가 서비스를 제공하지 않는 원본 화면 격리 시험입니다.'},503);
 if(key.endsWith('/ai')){
   if(input){assert.equal(input.approved,true);assert.equal(input.routingFingerprint,'fixture-route');aiRequested=true;aiRequests.add(key);
     const partial=key.includes('/submissions/')&&studentAIResultMode==='partial';
     aiResults.set(key,{state:'ready',summary:partial?'일부 평가 항목의 피드백 초안':'피드백 초안',criteria:partial?[{id:'reasoning',score:21,feedback:'센서 원리를 설명했습니다.'}]:[{id:'reasoning',score:21,feedback:'센서 원리를 설명했습니다.'},{id:'testing',score:13,feedback:'경계값도 확인해 보세요.'}],limitations:['교사 검토용 초안']});
   }
   return send({available:true,consent_fingerprint:'fixture-route',result:aiResults.get(key)||null});
 }
 if(assessmentMatch&&assessmentMatch[2]==='distribute'){assert.equal(input.revision,assessmentRow.revision);assert.equal(input.groupId,5);assert.equal('classId' in input,false);sheet=assessmentRow;deployment={id:11,parent_id:sheet.id,revision:1,class_id:0,group_id:5,title:sheet.title,board:sheet.board,state:'open',data:{sheet:JSON.parse(JSON.stringify(sheet.data)),sheetRevision:sheet.revision}};return send(deployment);}
 if(key==='teacher/assessments/deployments'||key==='assessments/deployments')return send({items:deployment?[deployment]:[],nextBeforeId:null});
 if(key==='teacher/assessments/deployments/11/close'){deployment.state='closed';deployment.revision++;return send(deployment);}
 if(key==='teacher/assessments/deployments/11')return send(deployment);if(key==='assessments/deployments/11')return send(publicDeployment());
 if(key.endsWith('/11/submissions'))return send({items:submission?[key.startsWith('teacher/')?submission:studentSubmission()]:[],nextBeforeId:null});
 if(key==='assessments/deployments/11/compile'||key==='lab/compile'){
   compiles++;const hash=require('node:crypto').createHash('sha256').update(JSON.stringify(input.project)).digest('hex');let result,cachePath;
   for(const candidate of [path.join(output,'compiled-uno.json'),verifiedFirmwareCache]){try{const cached=JSON.parse(fs.readFileSync(candidate,'utf8'));if(cached.projectHash===hash){result=cached;cachePath=candidate;break;}}catch{}}
   if(!result){const {compileLive}=await import('../runner/src/live-compile.mjs');result=await compileLive(input);}
   firmwareProvenance.push({projectHash:hash,source:cachePath?'exact-source verified firmware cache':'actual compiler',cachePath:cachePath||null,boardRuntime:result.boardRuntime});
   writeEvidence(path.join(output,'compiled-uno.json'),JSON.stringify(result));writeEvidence(path.join(output,'firmware-provenance.json'),JSON.stringify(firmwareProvenance,null,2));return send(result);
 }
 if(key==='assessments/deployments/11/submit'){assert.equal(input.project.board,'arduino-uno');assert(input.project.files['sketch.ino'].includes('analogRead'));assert(!Object.hasOwn(input,'score'));submission={id:51,parent_id:11,revision:1,title:deployment.title,owner_id:20,state:'submitted',score:null,data:{project:input.project,explanation:input.explanation,objective:{status:'graded',score:100,passed:true}}};return send(studentSubmission());}
 if(key==='teacher/assessments/submissions/51')return send(submission);if(key==='assessments/submissions/51')return send(studentSubmission());
 if(key==='teacher/assessments/submissions/51/review'){assert.equal(input.revision,submission.revision);assert.equal(input.approveFeedback,false);submission.state='confirmed';submission.revision++;submission.score=60+input.scores.reasoning+input.scores.testing;submission.data.review={...(submission.data.review||{}),totalScore:submission.score,feedback:submission.data.review?.feedback||'',feedbackApproved:!!submission.data.review?.feedbackApproved,criteria:sheet.data.rubric.map(r=>({...r,score:r.type==='execution'?60:input.scores[r.id],...(r.type==='execution'?{}:{evidence:input.criteriaEvidence[r.id]})}))};return send(submission);}
 if(key==='teacher/assessments/submissions/51/feedback'){assert.equal(input.revision,submission.revision);assert(['confirmed','reconfirmed','released'].includes(submission.state));assert.equal(typeof input.approve,'boolean');const old=submission.data.review,fields={};for(const field of ['feedback','strengths','next','overall'])fields[field]=input[field]??old[field]??'';if(input.approve)assert(fields.feedback.trim());submission.data.review={...old,...fields,feedbackApproved:input.approve};submission.revision++;return send(submission);}
 if(key==='teacher/assessments/submissions/51/release'){assert.equal(input.revision,submission.revision);assert.equal(submission.state,'confirmed');assert.equal(input.confirmed,true);submission.state='released';submission.revision++;return send(submission);}return send({message:'Missing fixture '+key},404);
 }catch(e){res.writeHead(500,{'Content-Type':'application/json'});res.end(JSON.stringify({message:e.message}));}});
(async()=>{await new Promise(r=>server.listen(0,'127.0.0.1',r));const origin='http://127.0.0.1:'+server.address().port,browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE||'C:/Users/user/AppData/Local/ms-playwright/chromium-1223/chrome-win64/chrome.exe'}),page=await browser.newPage({viewport:{width:1280,height:900}});page.on('pageerror',e=>errors.push(e.message));page.on('console',message=>{if(/invalid form control.*not focusable/i.test(message.text()))errors.push(message.text());});page.on('dialog',d=>d.accept());
 const inputEmulation=await page.context().newCDPSession(page);
 try{
  const click=async(name)=>{if(['평가 목록','제출 현황','내 과제','내 제출','보고서'].includes(name)&&!(await page.getByRole('button',{name,exact:true}).count())){await page.getByRole('link',{name,exact:true}).click();return;}if(['작업본','배포본','보관'].includes(name)){await page.getByRole('combobox',{name:'상태',exact:true}).selectOption({label:name});return;}await page.getByRole('button',{name,exact:true}).click();};const check=text=>{checks.push(text);console.log('PASS '+text);};
  await page.addInitScript(()=>{
    window.legacyAssessmentLabels=[];
    new MutationObserver(()=>document.querySelectorAll('[data-oj-physical-assessment] [data-pc-content] button').forEach(button=>{
      const text=button.textContent.trim();
      if(['평가지','평가지 만들기','배포·결과'].includes(text))window.legacyAssessmentLabels.push(text);
    })).observe(document,{childList:true,characterData:true,subtree:true});
  });
  async function assertHomeLabels(selected='작업본'){
    // D-015 T1: one list with 상태·그룹 filters (no list tabs).
    const root=page.locator('[data-oj-physical-assessment]'),view=root.getByRole('combobox',{name:'상태',exact:true});
    await view.waitFor();
    assert.equal(await view.count(),1,'Home must expose one named status filter');
    assert.equal(await root.getByRole('tablist').count(),0,'The former list tabs must be gone');
    assert.deepEqual(await view.locator('option').allTextContents(),['작업본','배포본','보관']);
    assert.equal(await view.evaluate(n=>n.options[n.selectedIndex].textContent),selected);
    assert.equal(await root.getByRole('combobox',{name:'그룹',exact:true}).count(),selected==='배포본'?1:0,'The group filter belongs to deployments');
    assert.equal(await root.getByRole('button',{name:'새 평가',exact:true}).count(),selected==='작업본'?1:0);
    assert.deepEqual(await page.evaluate(()=>window.legacyAssessmentLabels),[],'Legacy labels must never appear, including while the list request is pending');
  }
  async function assertPendingHome(navigate,failure=false){
    const gate=holdAssessmentList(failure);let timeout;
    try{
      await navigate();
      await Promise.race([gate.started,new Promise((resolve,reject)=>{timeout=setTimeout(()=>reject(Error('Assessment-list request did not reach the fixture')),10000);})]);
      await assertHomeLabels();
    }finally{clearTimeout(timeout);gate.release();}
    await page.waitForFunction(()=>{const root=document.querySelector('[data-oj-physical-assessment]');return root&&!root.hasAttribute('aria-busy');});
    await assertHomeLabels();
  }
  async function settleAppearance(){
    await page.evaluate(async()=>{
      await document.fonts.ready;
      await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
      await Promise.all(document.getAnimations().filter(animation=>Number.isFinite(animation.effect?.getComputedTiming().iterations)).map(animation=>animation.finished.catch(()=>{})));
    });
  }
  const viewportFor=width=>({width,height:width===320?568:width===390?844:900});
  const stageLabels=['평가 기준','활동 설계','검토','배포','제출 현황','평가','보고서'];
  async function idle(){await page.waitForFunction(()=>!document.querySelector('[data-oj-physical-assessment]')?.hasAttribute('aria-busy'));}
  async function stage(key){
    const nav=page.locator('nav[aria-label="평가 단계"]');
    await nav.locator('[data-stage="'+key+'"]').click();await idle();
    assert.equal(await nav.locator('[aria-current="step"]').getAttribute('data-stage'),key,'Workflow stage selection must reflect the visible screen.');
    assert(await nav.locator('[aria-current="step"]').evaluate(b=>b===document.activeElement),'Stage button must regain focus.');
  }
  async function rubricPane(){
    const pane=page.locator('[data-grade-pane="rubric"]');await pane.waitFor({state:'attached'});
    if(!await pane.isVisible())await page.getByRole('button',{name:'루브릭',exact:true}).click();
    await pane.waitFor();
  }
  async function legacyReport(){
    await stage('report');
    const summary=page.getByText('기존 보고서·특기사항 기록',{exact:true});await summary.click();
    assert.equal(await summary.locator('..').getAttribute('open'),'');
    await page.locator('[data-pc-feedback]').waitFor();
  }
  async function captureScreen(name,options={}){
    await idle();
    if(options.stage){
      const nav=page.locator('nav[data-ojp-teacher-phases="v1"][aria-label="평가 단계"]');await nav.waitFor({state:'attached'});
      assert.equal(await nav.locator('[aria-current="step"]').getAttribute('data-stage'),options.stage,name+' active stage');
      const labels=await nav.locator('[data-stage]').allTextContents();
      assert.equal(labels.length,stageLabels.length,name+' must show one complete workflow');
      labels.forEach((label,index)=>assert(label.includes(stageLabels[index]),name+' stage label '+index));
    }
    const originalSize=page.viewportSize(),originalScheme=await page.evaluate(()=>document.documentElement.getAttribute('data-ojp-scheme')),originalTouch=await page.evaluate(()=>navigator.maxTouchPoints);
    try{
      for(const scheme of ['light','dark']){
        await page.evaluate(value=>document.documentElement.setAttribute('data-ojp-scheme',value),scheme);
        for(const width of [320,390,768,1280]){
          // Compact controls follow pointer type. A narrow fine-pointer desktop is
          // not a touch device; exercise actual coarse-pointer media on mobile.
          await inputEmulation.send('Emulation.setTouchEmulationEnabled',{enabled:width<=390,maxTouchPoints:1});
          await page.setViewportSize(viewportFor(width));await settleAppearance();
          const geometry=await page.evaluate(()=>{
            const modal=[...document.querySelectorAll('dialog:modal')].at(-1)||document.querySelector('dialog[open]'),scope=modal||document,box=modal?.getBoundingClientRect(),footer=modal?.querySelector(':scope > .ojpc-dialog-footer')?.getBoundingClientRect(),body=modal?.querySelector(':scope > .ojpc-dialog-body'),headerClose=modal?.querySelector(':scope > .ojpc-dialog-header button')?.getBoundingClientRect();
            const actions=[...scope.querySelectorAll('.ojpc-actions .ojp-button,.ojpc-dialog-footer .ojp-button')].map(button=>{const r=button.getBoundingClientRect(),style=getComputedStyle(button);return{text:button.textContent.trim(),width:r.width,height:r.height,radius:parseFloat(style.borderTopLeftRadius),visible:button.checkVisibility({visibilityProperty:true})&&button.getClientRects().length>0&&!button.closest('[inert]')&&r.width>0&&r.height>0};}).filter(button=>button.visible);
            return{coarsePointer:matchMedia('(pointer:coarse)').matches,actionScope:modal?'active dialog':'visible page controls',overflow:document.documentElement.scrollWidth>innerWidth+1,viewportHeight:innerHeight,modal:modal?{x:box.x,y:box.y,width:box.width,height:box.height,bottom:box.bottom,scrollWidth:modal.scrollWidth,clientWidth:modal.clientWidth,footer:footer?{top:footer.top,bottom:footer.bottom,height:footer.height}:null,body:body?{scrollHeight:body.scrollHeight,clientHeight:body.clientHeight}:null,headerClose:headerClose?{top:headerClose.top,bottom:headerClose.bottom,height:headerClose.height}:null}:null,actions};
          });
          assert.equal(geometry.overflow,false,name+' page overflow at '+scheme+'/'+width);
          if(geometry.modal){assert(geometry.modal.x>=-1&&geometry.modal.width<=width+1,name+' modal escaped viewport');assert(geometry.modal.y>=-1&&geometry.modal.bottom<=geometry.viewportHeight+1,name+' modal escaped compact viewport vertically');if(geometry.modal.scrollWidth>geometry.modal.clientWidth+1)console.error('Modal overflow geometry',name,scheme,width,geometry.modal,await page.locator('dialog:modal').last().evaluate(d=>[...d.querySelectorAll('*')].filter(n=>n.getClientRects().length&&n.getBoundingClientRect().right>d.getBoundingClientRect().right+1).slice(0,12).map(n=>({tag:n.tagName,cls:n.className,right:n.getBoundingClientRect().right,width:n.getBoundingClientRect().width,scroll:n.scrollWidth,client:n.clientWidth}))));assert(geometry.modal.scrollWidth<=geometry.modal.clientWidth+1,name+' modal horizontal overflow');if(geometry.modal.footer)assert(geometry.modal.footer.top>=-1&&geometry.modal.footer.bottom<=geometry.viewportHeight+1,name+' modal footer must stay visible.');}
          if(options.requireHeaderClose){assert(geometry.modal?.headerClose,name+' must expose a fixed header close action.');assert(geometry.modal.headerClose.top>=-1&&geometry.modal.headerClose.bottom<=geometry.viewportHeight+1,name+' header close action must remain in the viewport.');if(width<=390)assert(geometry.modal.headerClose.height>=43.5,name+' header close touch target');}
          assert(geometry.actions.every(button=>button.radius<=8),name+' inconsistent command corners');
          if(width<=390){assert.equal(geometry.coarsePointer,true,name+' must measure real coarse-pointer controls');assert(geometry.actions.every(button=>button.height>=43.5),name+' mobile command touch target: '+JSON.stringify(geometry.actions));}
          screenChecks.push({name,stage:options.stage||null,scheme,width,...geometry});
          if(artifacts)await page.screenshot({path:path.join(output,name+'-'+scheme+'-'+width+'.png'),fullPage:!geometry.modal});
        }
      }
    }finally{
      await inputEmulation.send('Emulation.setTouchEmulationEnabled',{enabled:originalTouch>0,maxTouchPoints:Math.max(1,originalTouch)});
      await page.evaluate(value=>{if(value===null)document.documentElement.removeAttribute('data-ojp-scheme');else document.documentElement.setAttribute('data-ojp-scheme',value);},originalScheme);
      await page.setViewportSize(originalSize);await settleAppearance();
    }
    writeEvidence(path.join(output,'workflow-screens.json'),JSON.stringify(screenChecks,null,2));
  }
  async function assertAssessmentTaskContext(dialog){
    assert.equal(await dialog.locator('[data-mb-audience]').count(),0,'Assessment tasks must not include standalone problem audience controls.');
    const visibleText=await dialog.innerText();
    for(const legacy of ['문제 공개','전체 공개 문제','공개 전 점검'])assert(!visibleText.includes(legacy),'Assessment task must not expose standalone publication wording: '+legacy);
  }
  async function assertDialogKeyboard(dialog){
    await dialog.waitFor();
    for(let count=0;count<8;count++){
      await page.keyboard.press('Tab');
      const focus=await dialog.evaluate(node=>({inside:node.contains(document.activeElement),tag:document.activeElement?.tagName,text:document.activeElement?.textContent?.slice(0,80)}));
      assert(focus.inside,'Dialog must trap keyboard focus after Tab '+(count+1)+': '+JSON.stringify(focus));
    }
  }
  if(process.argv.includes('--compact-native')){
    await page.goto(origin);await click('새 평가');const create=page.getByRole('dialog',{name:'새 평가'});
    await create.getByLabel('평가 이름',{exact:true}).fill('센서의 두 경계값과 입력 변화에 따른 출력을 비교하고 실험 결과로 선택한 조건을 설명하는 활동');
    await create.getByLabel('보드',{exact:true}).selectOption('arduino-uno');
    await create.getByRole('button',{name:'만들기',exact:true}).click();await idle();
    await page.setViewportSize({width:390,height:844});await stage('author');
    const title=page.locator('h1');assert(await title.evaluate(e=>e.scrollWidth<=e.clientWidth+1&&e.scrollHeight<=e.clientHeight+1));
    await click('과제 편집');const edit=page.getByRole('dialog',{name:'과제 작성'});await edit.waitFor();
    const proof=await edit.evaluate(d=>{
      const root=d.closest('[data-ojp-teacher-workspace]'),host=d.querySelector('.ojpc-dialog-body > .ojphysical');
      const controls=Array.from(host.querySelectorAll('button,select,textarea,canvas')).filter(n=>n.offsetWidth&&n.offsetHeight);
      function read(){return controls.map(n=>{const s=getComputedStyle(n);return [n.tagName,n.offsetWidth,n.offsetHeight,s.padding,s.borderRadius];});}
      root.removeAttribute('data-ojp-teacher-workspace');const before=read();root.dataset.ojpTeacherWorkspace='compact';return {before,after:read()};
    });assert(proof.after.length>=3);assert.deepEqual(proof.after,proof.before,'Native editor controls must not shrink with the teacher assessment');
    console.log('Native Arduino author: '+proof.after.length+' visible controls unchanged, long mobile title fits.');return;
  }
  await assertPendingHome(()=>page.goto(origin));
  for(let round=0;round<3;round++){
    await click('배포본');
    await page.waitForFunction(()=>!document.querySelector('[data-oj-physical-assessment]').hasAttribute('aria-busy'));
    await assertHomeLabels('배포본');
    await assertPendingHome(()=>click('작업본'));
  }
  await assertPendingHome(()=>page.reload());
  await page.getByRole('link',{name:'실습실',exact:true}).click();
  await page.getByLabel('실습할 보드').waitFor();
  const desktopSize=page.viewportSize();await page.setViewportSize({width:390,height:844});
  const boardPicker=page.getByLabel('실습할 보드'),chapterPicker=page.getByLabel('읽기자료 단원');
  const boardBox=await boardPicker.boundingBox(),chapterBox=await chapterPicker.boundingBox();
  assert(boardBox.height>=44&&chapterBox.height>=44&&chapterBox.y>=boardBox.y+boardBox.height,'Chapter titles need their own touch-sized row');
  await boardPicker.focus();await boardPicker.press('ArrowDown');
  await page.waitForFunction(()=>document.querySelector('[aria-label="실습할 보드"]').value==='arduino-uno' && document.querySelector('[aria-label="읽기자료 단원"]').options.length>0);
  if(artifacts)await chapterPicker.locator('..').screenshot({path:path.join(output,'physical-toolbar-390.png')});
  await page.setViewportSize(desktopSize);
  assert.equal(await page.getByRole('link',{name:'실습실',exact:true}).getAttribute('aria-current'),'page');
  await assertPendingHome(()=>page.getByRole('link',{name:'평가',exact:true}).click());
  check('Canonical assessment labels and the selected status filter stay stable during delayed requests, repeated filter changes, full reload and lab return');
  if(process.argv.includes('--controls-only'))return;
  for(const selected of ['배포본','작업본','보관','작업본']){
    await click(selected);
    await page.waitForFunction(()=>!document.querySelector('[data-oj-physical-assessment]').hasAttribute('aria-busy'));
    await assertHomeLabels(selected);
    assert.equal(await page.evaluate(()=>document.activeElement?.getAttribute('aria-label')),'상태','Changing the status filter must return focus to the filter');
  }
  await assertPendingHome(()=>click('새로고침'),true);
  assert.equal(await page.locator('[data-pc-status]').textContent(),'목록 점검용 일시 오류');
  await assertPendingHome(()=>click('새로고침'));
  assert.equal(await page.locator('[data-pc-status]').textContent(),'');
  check('Status filter changes keep focus on the filter and list errors keep canonical labels through retry');
  for(const scheme of ['light','dark']){
    await page.evaluate(value=>document.documentElement.setAttribute('data-ojp-scheme',value),scheme);
    for(const width of [320,390,768,1280]){
      await page.setViewportSize(viewportFor(width));
      await settleAppearance();
      await assertHomeLabels();
      assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Home overflow at '+scheme+'/'+width);
      const geometry=await page.evaluate(()=>{
        const root=document.querySelector('[data-oj-physical-assessment]'),view=root.querySelector('[data-pc-list-view]');
        const actions=[...root.querySelectorAll('.ojpc-list-actions button,.ojp-workspace__actions[data-pc-item] button')];
        const viewBox=view.getBoundingClientRect();
        return{actions:actions.map(button=>{const style=getComputedStyle(button);return{text:button.textContent.trim(),radius:parseFloat(style.borderTopLeftRadius),color:style.color,background:style.backgroundColor};}),filter:{width:viewBox.width,height:viewBox.height,right:viewBox.right},surface:getComputedStyle(root).getPropertyValue('--ojp-color-surface').trim()};
      });
      assert(geometry.actions.length>=2,'Home actions must be present');
      assert(geometry.actions.every(button=>Number.isFinite(button.radius)&&button.radius<=8),'Home commands must use compact corners: '+JSON.stringify(geometry.actions));
      assert(geometry.filter.height>=30&&geometry.filter.right<=width+1,'The status filter must stay visible and inside the viewport');
      appearances.push({scheme,width,...geometry});
      writeEvidence(path.join(output,'home-appearance.json'),JSON.stringify(appearances,null,2));
      if(artifacts)await page.screenshot({path:path.join(output,'home-'+scheme+'-'+width+'.png')});
    }
  }
  await page.evaluate(()=>document.documentElement.setAttribute('data-ojp-scheme','light'));
  await page.setViewportSize({width:1280,height:900});
  check('Actual PHP hub navigation and compact assessment commands fit 320/390/768/1280 pixels in light and dark themes');
  // D-011: settings are the console page 실습 › 피지컬 컴퓨팅 › 설정, not a dialog opened from an in-body nav.
  await page.goto(origin+'/oj-console/addons/oj-physical-computing/settings');
  await page.getByRole('textbox',{name:'설치·자동 연결 명령',exact:true}).waitFor();
  assert.equal(await page.locator('[data-pc-settings] button',{hasText:'복사'}).count(),1);
  await click('두 보드 실행 점검');await page.getByText(/최대 순차 4회/).waitFor();
  assert.equal(requests.filter(r=>r.key==='admin/diagnostic').length,4);
  await click('저장');await page.waitForFunction(()=>!document.querySelector('[data-pc-settings-form] [type=submit]').disabled);
  assert(requests.some(r=>r.key==='admin/settings'&&r.method==='POST'),'Settings page saves through the admin REST route');
  await page.goto(origin);
  check('Console settings page keeps canonical install commands, bounded diagnostics and REST save');

  await click('새 평가');
  const creation=page.getByRole('dialog',{name:'새 평가',exact:true});
  await captureScreen('01-create');await assertDialogKeyboard(creation);
  await page.keyboard.press('Escape');
  assert.equal(await page.evaluate(()=>document.activeElement?.textContent.trim()),'새 평가');
  assert.equal(sheet,null,'Cancelling creation must not save a record.');
  await click('새 평가');
  await creation.getByLabel('평가 이름',{exact:true}).fill('직접 작성하는 피지컬 컴퓨팅 평가');
  await creation.getByLabel('보드',{exact:true}).selectOption('arduino-uno');
  await creation.getByRole('button',{name:'만들기',exact:true}).click();await idle();
  await captureScreen('02-criteria',{stage:'criteria'});
  assert.equal(sheet.state,'draft');assert.equal(deployment,null);
  check('New assessment uses the AI-style creation dialog and starts at evaluation criteria');

  await click('기준 수정');
  const rubricDialog=page.getByRole('dialog',{name:'평가 기준',exact:true});
  await captureScreen('03-criteria-dialog');await assertDialogKeyboard(rubricDialog);
  const originalCriterion=sheet.data.rubric[0].description;
  await rubricDialog.getByLabel('평가 방법',{exact:true}).first().fill('취소할 임시 평가 내용');
  await page.keyboard.press('Escape');
  assert.equal(sheet.data.rubric[0].description,originalCriterion,'Cancelling criteria edits cannot modify the stored assessment.');
  assert.equal(await page.evaluate(()=>document.activeElement?.textContent.trim()),'기준 수정');
  await stage('author');
  await captureScreen('04-author',{stage:'author'});
  await click('과제 편집');
  const task=page.getByRole('dialog',{name:'과제 작성',exact:true});await task.waitFor();
  assert.equal(await task.locator('[data-mb-board]').isDisabled(),true);
  await assertAssessmentTaskContext(task);
  assert.equal(await task.getByRole('heading',{name:'문제 만들기',exact:true}).count(),0,'Assessment task editor must not call the task a standalone problem.');
  await task.locator('[data-mb-field="description"]').fill('센서 값에 따라 LED를 켜세요. 입력을 바꿔도 카운터는 이어져야 합니다.');
  await task.getByRole('button',{name:/^과제 작성 단계:/}).click();await task.getByRole('button',{name:'입력·기대 동작',exact:true}).click();
  await task.locator('[data-mb-code-section] summary').click();
  const taskCode=task.getByRole('textbox',{name:'Arduino C++ 코드'});
  await page.setViewportSize(viewportFor(320));await settleAppearance();
  const taskClose=task.locator(':scope > .ojpc-dialog-header').getByRole('button',{name:'닫기',exact:true});
  let taskCloseBox=await taskClose.boundingBox();assert(taskCloseBox&&taskCloseBox.y>=0&&taskCloseBox.y+taskCloseBox.height<=568,'The task close action must be visible before editing on compact mobile.');
  await assertDialogKeyboard(task);
  await taskCode.fill('int n=42;void setup(){}void loop(){n++;}');
  taskCloseBox=await taskClose.boundingBox();assert(taskCloseBox&&taskCloseBox.y>=0&&taskCloseBox.y+taskCloseBox.height<=568,'The task close action must remain visible while the code editor has focus.');
  await task.locator(':scope > .ojpc-dialog-body').evaluate(node=>{node.scrollTop=node.scrollHeight;});
  for(const label of ['이전','과제 저장']){const bounds=await task.getByRole('button',{name:label,exact:true}).boundingBox();assert(bounds&&bounds.y>=0&&bounds.y+bounds.height<=568,'Task navigation must remain visible at the end of the compact mobile editor: '+label);}
  await page.evaluate(()=>{const editor=document.querySelector('[data-oj-physical-assessment]').ojPhysicalAssessment.taskEditor;window.savedTaskApp=editor.app;window.savedTaskDriver=editor.app.driver;window.savedTaskCode=editor.dialog.querySelector('[aria-label="Arduino C++ 코드"]');window.savedTaskFrames=[...editor.dialog.querySelectorAll('iframe')];});
  await captureScreen('05-task-dialog',{requireHeaderClose:true});
  await page.keyboard.press('Escape');
  await page.locator('nav[aria-label="평가 단계"]').locator('[data-stage="criteria"]').click();await idle();
  await task.waitFor();
  assert.equal(await taskCode.inputValue(),'int n=42;void setup(){}void loop(){n++;}','A dirty task must survive a stage switch attempt.');
  assert(await page.evaluate(()=>{const editor=document.querySelector('[data-oj-physical-assessment]').ojPhysicalAssessment.taskEditor,frames=[...editor.dialog.querySelectorAll('iframe')];return editor.app===savedTaskApp&&editor.app.driver===savedTaskDriver&&editor.dialog.querySelector('[aria-label="Arduino C++ 코드"]')===savedTaskCode&&frames.length===savedTaskFrames.length&&frames.every((frame,index)=>frame===savedTaskFrames[index]);}),'Closing and reopening the task must retain the same app, editor and any existing frames.');
  await task.getByRole('button',{name:'과제 저장',exact:true}).click();await idle();
  assert.equal(sheet.data.exercise.scenarios.length,0);
  await stage('review');await captureScreen('06-review-incomplete',{stage:'review'});
  assert.equal(await page.getByRole('button',{name:'동작 조건 검사',exact:true}).isDisabled(),true);
  await stage('assignment');assert.equal(await page.getByRole('button',{name:'새 배포',exact:true}).count(),0,'An unreviewed task can inspect existing deployments but cannot create one.');
  assert.equal(requests.filter(r=>r.key.endsWith('/distribute')).length,0);
  check('Task wording, persistent code, board lock and incomplete-task review stay consistent across all mobile screens');

  await assertPendingHome(()=>click('평가 목록'));
  await click('새 평가');await click('문제 은행에서 가져오기');await click('가져오기');await idle();
  await stage('author');await click('과제 편집');await task.waitFor();await assertAssessmentTaskContext(task);
  await task.getByRole('button',{name:/^과제 작성 단계:/}).click();await task.getByRole('button',{name:'입력·기대 동작',exact:true}).click();
  await task.getByRole('button',{name:'과제 저장',exact:true}).click();await idle();
  assert.equal(sheet.data.exercise.status,'draft','Importing a published problem must save an assessment draft without public-problem constraints.');
  await stage('criteria');await captureScreen('07-imported-criteria',{stage:'criteria'});
  await assertPendingHome(()=>click('평가 목록'));await page.getByRole('link',{name:exercise.title,exact:true}).click();await idle();
  assert.equal(await page.getByRole('button',{name:'배포하기',exact:true}).count(),0);
  check('Returning from task writing and problem-bank import keeps canonical list terminology');
  await stage('review');await captureScreen('08-review-before-validation',{stage:'review'});
  await click('동작 조건 검사');await idle();
  assert.equal(sheet.state,'validated');assert.equal(deployment,null);
  await captureScreen('09-review-validated',{stage:'review'});
  assert(!requests.some(r=>r.key.endsWith('/design-review')));
  await click('AI 검토 요청');await page.getByText('1개 기준 검토 완료',{exact:true}).waitFor();
  assert.equal(deployment,null);assert.equal(aiRequested,false);
  check('Task review validates conditions separately from AI consent and never distributes automatically');

  await stage('assignment');await captureScreen('11-distribution',{stage:'assignment'});
  await click('새 배포');
  const distribution=page.getByRole('dialog',{name:'평가 배포',exact:true});await distribution.waitFor();
  await captureScreen('12-distribution-dialog');await assertDialogKeyboard(distribution);
  assert.equal(deployment,null,'Selecting a group must require the explicit distribution action.');
  await distribution.getByRole('checkbox',{name:'1학년 1반',exact:true}).check();
  await distribution.getByRole('button',{name:'다음',exact:true}).click();await idle();
  assert.equal(deployment,null);await distribution.getByRole('button',{name:'이전',exact:true}).click();
  assert.ok(await distribution.getByRole('checkbox',{name:'1학년 1반',exact:true}).isChecked());
  await distribution.getByRole('button',{name:'다음',exact:true}).click();await idle();
  await distribution.getByRole('button',{name:'배포',exact:true}).click();await idle();
  assert.equal(deployment.state,'open');
  await captureScreen('13-deployment-detail',{stage:'submissions'});
  check('Distribution and submission screens use the shared workflow and preserve the chosen group');

  await page.goto(origin+'/?mode=student');await page.getByRole('link',{name:'열기',exact:true}).click();await idle();
  await captureScreen('14-student-task');
  await click('과제 작성');
  const code=page.getByRole('textbox',{name:'Arduino C++ 코드'});await code.fill(source);
  await page.getByLabel(deployment.data.sheet.explanationPrompt,{exact:true}).fill('A0 값과 기준값을 비교해 LED를 제어하고 PWM을 출력했습니다.');
  await click('실행 결과 열기');
  await page.waitForFunction(()=>document.querySelector('[data-mb-live-lab]')?.getAttribute('data-live-state')==='running',null,{timeout:90000});
  await page.locator('[data-mb-live-input="14"] input[type=number]').fill('900');
  await page.waitForFunction(()=>document.querySelector('[data-mb-actual-output="13"]')?.getAttribute('data-value')==='1');
  const compileCount=compiles;
  await page.evaluate(()=>{const app=document.querySelector('[data-oj-physical-assessment]').ojPhysicalAssessment.app;window.savedDriver=app.driver;window.savedLab=app.liveLab;window.savedHost=document.querySelector('[data-mb-live-lab] iframe');});
  await page.locator('[data-mb-close-results]').click();
  await click('내보내기 · USB');
  await page.getByRole('dialog',{name:'파일·기기 전송',exact:true}).getByRole('button',{name:'닫기',exact:true}).click();
  await click('실행 결과 열기');
  assert(await page.evaluate(()=>{const app=document.querySelector('[data-oj-physical-assessment]').ojPhysicalAssessment.app;return app.driver===savedDriver&&app.liveLab===savedLab&&document.querySelector('[data-mb-live-lab] iframe')===savedHost;}));
  assert.equal(compiles,compileCount);
  await page.locator('[data-mb-live-input="14"] input[type=number]').fill('100');
  await page.waitForFunction(()=>document.querySelector('[data-mb-actual-output="13"]')?.getAttribute('data-value')==='0');
  await captureScreen('15-student-code-results');
  await page.locator('[data-mb-close-results]').click();
  assert.equal(await code.inputValue(),source);assert.equal(compiles,compileCount,'Responsive and theme changes must not compile the same code again.');
  check('Actual AVR execution responds to sensor changes and preserves editor, worker and code through result-panel toggles in every viewport');

  await click('코드와 설명 제출');await idle();
  assert.equal(submission.state,'submitted');
  assert.equal(await page.getByRole('heading',{name:'94점',exact:true}).count(),0);
  await captureScreen('16-student-waiting');
  check('Student submission stays private until explicit teacher publication');

  await page.goto(origin);await click('배포본');await idle();await page.getByRole('link',{name:'제출 현황',exact:true}).click();await idle();await stage('assessment');
  await click('평가 열기');await idle();
  await captureScreen('17-teacher-assessment',{stage:'assessment'});
  assert.equal(await page.locator('[data-pc-score="execution"]').isDisabled(),true);
  await rubricPane();
  await page.locator('[data-pc-score="reasoning"]').fill('20');await page.locator('[data-pc-score="testing"]').fill('12');
  await click('AI 평가');
  const aiGrading=page.getByRole('dialog',{name:'AI 평가',exact:true});await aiGrading.waitFor();
  await captureScreen('18-ai-assessment-dialog');
  assert.equal(requests.filter(r=>r.key==='teacher/assessments/submissions/51/ai'&&r.body).length,0,'Student AI evaluation requires its own consent.');
  await click('자료 전송에 동의하고 AI 평가 요청');await idle();await page.getByRole('heading',{name:'초안 준비됨',exact:true}).waitFor();
  await captureScreen('18b-ai-assessment-ready');
  await click('점수에 적용');await idle();
  await stage('assessment');
  assert.equal(await page.locator('[data-pc-score="reasoning"]').inputValue(),'21');
  assert.equal(await page.locator('[data-pc-score="testing"]').inputValue(),'12','Partial AI output must retain omitted manual criteria.');
  assert.equal(await page.locator('[data-pc-score="execution"]').inputValue(),'60');
  studentAIResultMode='full';await click('AI 평가');await click('자료 전송에 동의하고 AI 평가 요청');await idle();
  await page.getByRole('heading',{name:'초안 준비됨',exact:true}).waitFor();await click('점수에 적용');await idle();await stage('assessment');
  assert.equal(await page.locator('[data-pc-score="reasoning"]').inputValue(),'21');
  assert.equal(await page.locator('[data-pc-score="testing"]').inputValue(),'13');
  await rubricPane();await page.locator('[data-pc-score="reasoning"]').fill('26');
  const invalidReviewCount=requests.filter(r=>r.key.endsWith('/review')).length;await click('점수 확정');await idle();
  assert.equal(await page.locator('nav[aria-label="평가 단계"]').locator('[aria-current="step"]').getAttribute('data-stage'),'assessment');
  assert.equal(await page.locator('[data-pc-score="reasoning"]').inputValue(),'26');
  assert.equal(await page.locator('[data-pc-score="reasoning"]').isVisible(),true);
  assert.equal(requests.filter(r=>r.key.endsWith('/review')).length,invalidReviewCount,'Invalid scores must not be submitted.');
  await page.locator('[data-pc-score="reasoning"]').fill('21');
  check('Partial AI scores preserve omitted manual criteria; out-of-range input stays visible and is rejected without a write');
  const beforeNavigation=requests.filter(r=>r.key.endsWith('/review')).length;
  await stage('submissions');await stage('assessment');await rubricPane();
  assert.equal(await page.locator('[data-pc-score="reasoning"]').inputValue(),'21');
  assert.equal(await page.locator('[data-pc-score="testing"]').inputValue(),'13');
  assert.equal(requests.filter(r=>r.key.endsWith('/review')).length,beforeNavigation,'Stage navigation cannot confirm a teacher review.');
  for(const name of ['원리 설명 판단 근거','테스트와 개선 판단 근거']){
    const reason=page.getByRole('textbox',{name,exact:true});if(await reason.count())await reason.fill('센서 변화와 제출 코드의 경계값 검사를 대조했습니다.');
  }
  for(const reason of await page.locator('[data-grade-pane="rubric"] textarea').all())if(!(await reason.inputValue()).trim())await reason.fill('제출 코드와 설명을 대조했습니다.');
  await click('점수 확정');await idle();assert.equal(submission.state,'confirmed');assert.equal(submission.score,94);
  assert.equal(submission.data.review.feedbackApproved,false,'Confirming points does not approve feedback.');
  await captureScreen('20-teacher-confirmed',{stage:'assessment'});
  await legacyReport();
  const feedback=page.locator('[data-pc-feedback]');
  await feedback.fill('센서 임계값과 실제 출력의 관계를 잘 설명했습니다.\n다음에는 경계값도 함께 확인해 보세요.');
  const reviewsBeforeStageSwitch=requests.filter(r=>r.key.endsWith('/review')).length;
  await stage('assessment');
  await rubricPane();
  assert.equal(await page.locator('[data-pc-score="reasoning"]').inputValue(),'21');
  await legacyReport();
  assert.equal(requests.filter(r=>r.key.endsWith('/review')).length,reviewsBeforeStageSwitch,'Stage navigation cannot confirm a teacher review.');
  assert((await feedback.inputValue()).includes('경계값'));
  await captureScreen('19-teacher-feedback',{stage:'report'});
  await click('피드백 저장');await idle();
  assert.equal(submission.data.review.feedbackApproved,false,'A saved feedback draft is not approved.');
  await click('피드백 승인');await idle();
  assert.equal(submission.state,'confirmed');assert.equal(submission.score,94);
  assert.equal(submission.data.review.feedbackApproved,true);
  await feedback.fill((await feedback.inputValue())+'\n보완한 피드백을 다시 확정했습니다.');
  await click('피드백 저장');await idle();assert.equal(submission.data.review.feedbackApproved,false,'Edited feedback must be reapproved before it is included in publication.');
  await click('피드백 승인');await idle();assert.equal(submission.state,'confirmed');assert.equal(submission.data.review.feedbackApproved,true);
  check('Evaluation and feedback stages preserve entered scores and comments, lock objective scores, and require teacher confirmation');

  await page.goto(origin+'/?mode=student');await page.getByRole('link',{name:'열기',exact:true}).click();await idle();await click('보기');await idle();
  assert.equal(await page.getByRole('heading',{name:'94점',exact:true}).count(),0);
  assert(!await page.locator('[data-pc-content]').innerText().then(text=>text.includes('센서 임계값과 실제 출력의 관계를 잘 설명했습니다.')));
  await captureScreen('21-student-confirmed-private');
  await page.goto(origin);await click('배포본');await idle();await page.getByRole('link',{name:'제출 현황',exact:true}).click();await idle();await stage('assessment');await click('평가 열기');await idle();
  await legacyReport();await page.locator('.ojpc-release-one').getByRole('button',{name:'결과 공개',exact:true}).click();
  const publication=page.getByRole('dialog',{name:'결과 공개',exact:true});await publication.waitFor();
  await captureScreen('22-publication-dialog');await assertDialogKeyboard(publication);
  assert.equal(requests.filter(r=>r.key.endsWith('/release')).length,0,'Opening confirmation cannot publish results.');
  await page.keyboard.press('Escape');
  assert.equal(submission.state,'confirmed');
  await page.locator('.ojpc-release-one').getByRole('button',{name:'결과 공개',exact:true}).click();await publication.getByRole('button',{name:'공개',exact:true}).click();await idle();
  assert.equal(submission.state,'released');
  await page.getByRole('dialog',{name:'결과 공개 결과',exact:true}).getByRole('button',{name:'닫기',exact:true}).click();
  await captureScreen('23-teacher-released',{stage:'report'});
  await page.goto(origin+'/?mode=student');await page.getByRole('link',{name:'열기',exact:true}).click();await idle();await click('보기');await idle();
  await page.getByRole('heading',{name:'94점',exact:true}).waitFor();
  assert((await page.locator('[data-pc-content]').innerText()).includes('경계값'));
  await captureScreen('24-student-released');
  check('Only explicit student-publication confirmation reveals the final score and feedback, with one consistent result design on mobile');

  await page.goto(origin+'/?mode=student&lab=1');
  await page.getByLabel('실습할 보드').selectOption('arduino-uno');await page.getByLabel('읽기자료 단원').selectOption('22');
  assert.equal(await page.getByRole('button',{name:'실습 열기',exact:true}).count(),4);
  await page.getByRole('button',{name:'실습 열기',exact:true}).nth(2).click();await page.getByRole('textbox',{name:'Arduino C++ 코드'}).waitFor();
  await page.setViewportSize({width:320,height:844});await page.evaluate(()=>scrollTo(0,0));
  const summary=page.locator('.ojphysical-immersive-summary > span');
  assert(Array.from(await summary.textContent()).length<=141);assert((await summary.boundingBox()).height<=70);
  assert((await page.getByRole('textbox',{name:'Arduino C++ 코드'}).boundingBox()).y<844);
  assert((await page.locator('.ojphysical-workspace-problem .ojphysical-description').textContent()).length>500);
  assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
  if(artifacts)await page.screenshot({path:path.join(output,'curriculum-sd-320.png')});
  check('The reading lab remains separate and keeps the code editor within the first mobile screen');

  assert.deepEqual(errors,[]);writeEvidence(path.join(output,'verification.json'),JSON.stringify({ok:true,checks,compiles,screenChecks:screenChecks.length,firmwareProvenance,pageErrors:errors,scope:'Shipped browser UI with actual OJ Platform stylesheet, actual AVR firmware compilation/execution, memory-only assessment API fixture; PHP SQL authority tests run separately.'},null,2));console.log(JSON.stringify({ok:true,flows:checks.length,compiles,output}));
 }catch(e){if(artifacts)await page.screenshot({path:path.join(output,'failure.png')}).catch(()=>{});console.error('PAGE ERRORS',errors);throw e;}finally{await page.close({runBeforeUnload:false});await browser.close();await new Promise(r=>server.close(r));}
})().catch(e=>{console.error(e);process.exitCode=1;server.close();});
