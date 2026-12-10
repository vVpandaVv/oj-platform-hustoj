const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');

(async () => {
  const root = path.resolve(__dirname, '..');
  const receipts=process.argv.includes('--receipts');
  const studentWork=process.argv.includes('--student-work');
  const journalDir=receipts||studentWork||process.argv.includes('--observation-report')?fs.mkdtempSync(path.join(require('node:os').tmpdir(),'primm-report-')):null;
  function journal(op,student,body){
    return JSON.parse(execFileSync(process.env.PHP_BINARY||'D:/php/php.exe',['-d','extension=pdo_sqlite','tests/Support/report-request.php',path.join(journalDir,'records.sqlite'),op,String(student||0)],{cwd:root,encoding:'utf8',input:JSON.stringify(body||{})}));
  }
  const platform = path.resolve(root, '../oj-integration-rebuild/oj-platform');
  const output = process.env.PRIMM_SCREENSHOT_DIR || path.resolve(root, '../_notes/verification/2026-10-25/oj-primm-1.0');
  fs.mkdirSync(output, {recursive:true});
  const html = {};
  for (const mode of ['student','teacher']) html[mode] = execFileSync(process.env.PHP_BINARY || 'D:/php/php.exe', ['tests/render-ui.php',mode],{cwd:root,encoding:'utf8'});
  const keys = ['predict','run','investigate','modify','make'];
  const activities = [
    {id:1,title:'조건을 읽고 합계 만들기',target_problem_id:100,target_title:'합계',context_type:'class',context_id:'class:7',support_kind:'code_ordering',support_problem_id:101,support_title:'도입 코드 배열',demo_code:'sum'},
    {id:2,title:'빈칸으로 조건문 연습',target_problem_id:100,target_title:'합계',context_type:'class',context_id:'class:7',support_kind:'code_completion',support_problem_id:102,support_title:'도입 빈칸 완성',demo_code:'condition'},
    {id:3,title:'도입 자료 준비 확인',target_problem_id:100,target_title:'합계',context_type:'class',context_id:'class:7',support_kind:'none',support_problem_id:null,demo_code:'none'},
    {id:4,title:'AI가 만든 합계 수업',target_problem_id:100,target_title:'합계',context_type:'class',context_id:'class:7',support_kind:'none',support_problem_id:null,demo_code:'generated',generation_kind:'ai'}
  ];
  activities.forEach(a=>{a.status='active';});
  const attempts = {};
  const emptyAttempt = () => ({version:0,current_stage:'predict',responses:{},draft_code:'',support_state:'',completed_stages:[],submission_id:null,result_code:null,is_accepted:false,status:'in_progress',verified_at:null});
  const copy = value => JSON.parse(JSON.stringify(value));
  const attemptFor = id => attempts[id] || emptyAttempt();
  const oldSubmission={id:501,result_code:4,processing:false,label:'맞았습니다',submitted_at:'2026-10-24 12:00:00',verified_at:'2026-10-24 12:00:00',language:'python',draft_matches:false,detail_url:'/submissions/501?class_id=7'};
  const submissionRecords={},makeStates={};
  let submissionDelay=0,submissionFailure=0,watchFailure=0,disabledMake=false,progressDelay=0,launchTtl=300,unsafeLaunch=false;
  const handoffs={};let nextHandoff=1;
  function makeProjection(id,attempt){
    const available=!readOnlyPreview&&!disabledMake&&attempt.current_stage==='make';
    const saved=makeStates[id]||{status:'idle',watch:{active:false,started_at:null},submission:null,recent:null};
    return {available,status:available?saved.status:'unavailable',watch:copy(saved.watch),submission:saved.submission?copy(saved.submission):null,recent:saved.recent?copy(saved.recent):null};
  }
  function view(id,reviewStage) {
    const activity=activities.find(a=>a.id===id), originalAttempt=readOnlyPreview?emptyAttempt():attemptFor(id),attempt=reviewStage?{...originalAttempt,current_stage:reviewStage}:originalAttempt;
    const demo={key:activity.demo_code,code:activity.demo_code==='none'?'':'numbers = [1, 2, 3]\ntotal = 0\nfor number in numbers:\n    total += number\nprint(total)',input:''};
    if(attempt.current_stage!=='predict')demo.expected_output='6\n';
    const projected={activity,attempt:{...attempt,practice_passed:practicePassSource[id]!==undefined&&practicePassSource[id]===attempt.draft_code},practice_required:id===4&&practiceRequired,stages:keys.map(key=>({key,label:key,prompt:'단계별 생각을 기록하세요.'})),target:{id:100,title:'합계',description:'<p>입력한 수의 합을 출력하세요.</p>'},support:null,target_url:'/problems/100?class_id=7',support_url:'/problems/'+activity.support_problem_id+'?class_id=7',read_only:false,stale:false,demo};
    if(id===1&&releasedResult)projected.teacher_result=releasedResult;
    if(id===4){
      const verification_note=verifiedLesson?'OJ에서 코드와 예상 출력의 일치를 확인했습니다.':'AI 예상 출력은 실제 실행으로 검증되지 않았습니다.';
      const verification=verifiedLesson?{status:'verified',engine:'oj',case_count:2,checked_at:'2026-10-24 15:00:00',repair_attempts:1,note:verification_note,actual_output:'DO_NOT_RENDER_PRIVATE_STDOUT'}:{status:'not_executed',note:verification_note};
      projected.lesson_summary={title:activity.title,language:'python',objectives:['변수와 출력의 관계를 설명한다.'],verification_note,verification};
      projected.demo={code:'value = 2\nprint(value)',input:'',language:'python',verification_note,verification};
      if(attempt.current_stage!=='predict'||readOnlyPreview){projected.demo.expected_output='2\n';projected.demo.explanation='변수의 값을 출력합니다.';}
      projected.stages=(readOnlyPreview?keys:[attempt.current_stage]).map(key=>({key,label:key,prompt:key==='predict'?'<img src=x onerror="window.primmInjected=1"> 설명을 읽어 보세요.':'변수의 값을 바꾸고 출력이 어떻게 달라지는지 확인하세요.',questions:[key==='make'?'제작한 프로그램을 어떤 입력으로 확인하나요?':'값은 어디서 바뀌나요?'],task:key==='modify'?'값을 3으로 바꾸세요.':'',starter_code:key==='modify'?'value = 2\nprint(value)':'',tests:key==='modify'?[{input:'',expected_output:'3\n'}]:[],hints:key==='modify'?['변수 대입문을 살펴보세요.']:[]}));
      if(readOnlyPreview){projected.read_only=true;projected.activity={...activity,support_kind:'code_completion'};}
    }
    projected.make_submission=makeProjection(id,attempt);
    if(reviewStage){projected.attempt=originalAttempt;projected.display_stage=reviewStage;projected.review_only=true;projected.make_submission.available=false;projected.make_submission.status='unavailable';}
    return copy(projected);
  }
  const settings={language:'python',default_language:'python',level:'beginner',prerequisites:[],minutes:45,support_kind:'none',auto_prepare:true,auto_publish:true};
  const managed={};
  function manager(id){if(!managed[id]){const activity=activities.find(item=>item.id===id);managed[id]={activity,revision:'r1',state:'active',versions:[{id,version:1,state:'active'}],lesson:{title:activity.title,language:'python',objectives:['변수 값을 설명한다.'],demo:{code:'value = 2\nprint(value)\n',input:'',expected_output:'2\n',explanation:'변수를 출력합니다.'},stages:keys.map(key=>({key,label:key,prompt:key+' 안내',questions:[key+' 질문'],...(key==='modify'?{task:'3으로 수정하세요.',starter_code:'value = 3\nprint(value)\n',tests:[{input:'',expected_output:'3\n'}]}:{})})),support:{kind:'none'},verification:{status:'verified',engine:'oj'}}};}return managed[id];}
  const ids=['a'.repeat(32),'b'.repeat(32),'c'.repeat(32),'d'.repeat(32),'e'.repeat(32)];
  const ordering={problem_id:101,language:'python',template_hash:'1'.repeat(64),blocks:[{id:ids[1],code:'b = 2\n'},{id:ids[2],code:'total = a + b\n'},{id:ids[0],code:'a = 1\n'},{id:ids[4],code:'print(total)\n'},{id:ids[3],code:'total += 1\n'}]};
  const completion={problem_id:102,language:'python',template_hash:'2'.repeat(64),starter_code:'score = {{OJ_BLANK:value}}\nlabel = {{OJ_BLANK:__proto__}}\nif score >= 60:\n    print("통과")\n',blanks:[{id:'value',label:'점수',kind:'inline',max_bytes:10},{id:'__proto__',label:'안내 문자열',kind:'inline',max_bytes:100}]};
  const calls=[];
  const workText='<img src=x onerror="window.workInjected=1">\n'+('student-authored-code '.repeat(8)+'\n').repeat(180)+'STUDENT_WORK_END';
  let denyOriginals=false,staleOriginals=false,lateStaleOriginals=false,sheetReads=0;
  if(studentWork){activities[0].context_type='group';activities[0].context_id='group:7';}
  let releasedResult=null;
  let emptyList=false, denyTeacher=false, reportAtLimit=false, aiAvailable=true, generationShouldFail=false, recoverLease=false, readOnlyPreview=false,verifiedLesson=false,validatePipeline=false,practiceRequired=false,executionAvailable=true,executionLanguages=['python','c','cpp','java'];
  const practicePassSource={};
  const jobs={},recoverAfterRunning={};let nextJob=1;
  const browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_EXECUTABLE_PATH ? {executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH} : {channel:'chrome'}),ignoreDefaultArgs:['--disable-back-forward-cache']});
  try {
    const context=await browser.newContext({viewport:{width:1280,height:920}});
    await context.addInitScript(()=>{window.primmBfcacheRestores=0;window.addEventListener('pageshow',event=>{if(event.persisted)window.primmBfcacheRestores++;});});
    const page=await context.newPage();
    const errors=[];page.on('pageerror',e=>errors.push(e.message));
    await context.route('**/*',async route=>{
      const req=route.request(),url=new URL(req.url());assert.equal(url.hostname,'primm.test');
      const json=(data,status=200)=>route.fulfill({status,contentType:'application/json',body:JSON.stringify(data)});
      if(url.pathname.startsWith('/api/')) {
        assert.equal(req.headers()['x-wp-nonce'],'ui-nonce');
        const endpoint=url.pathname.slice(4);let body=req.method()==='POST'?JSON.parse(req.postData()):null;
        calls.push({endpoint,body,query:Object.fromEntries(url.searchParams)});
        const workOriginal=studentWork&&endpoint.match(/^\/teacher\/activities\/1\/originals\/(\d+)$/);
        if(workOriginal){
          if(denyOriginals)return json({message:'원문 조회 권한이 없습니다.'},403);
          const data=journal('original',workOriginal[1],Object.fromEntries(url.searchParams));
          return json({...data,source_token:staleOriginals?'changed-source':data.source_token,draft_code:workText,responses:{...data.responses,teacher_answer:'PRIVATE_TEACHER_ANSWER'},tests:[{input:'PRIVATE_TEST'}],reference_code:'PRIVATE_REFERENCE'});
        }
        if(receipts){
          const op={'/teacher/activities':'catalog','/teacher/activities/1/overview':'overview','/teacher/report':'receipts','/teacher/activities/1/originals/20':'original'}[endpoint];
          if(op)return json(journal(op,20,Object.fromEntries(url.searchParams)));
        }
        if(journalDir&&endpoint==='/teacher/report')return json(journal('roster',0,Object.fromEntries(url.searchParams)));
        if(journalDir&&endpoint.endsWith('/1/report-settings'))return json(journal(body?'config':'settings',0,body));
        const bulkMatch=journalDir&&endpoint.match(/^\/teacher\/activities\/1\/(report-states|report-sheets|reports\/bulk)$/);
        if(bulkMatch){const data=journal({'report-states':'states','report-sheets':'sheets','reports/bulk':'bulk'}[bulkMatch[1]],0,body||Object.fromEntries(url.searchParams));if(studentWork&&bulkMatch[1]==='report-sheets'&&++sheetReads>1&&lateStaleOriginals)data.items[0].source_token='changed-after-original-load';return json(data);}
        const journalMatch=journalDir&&endpoint.match(/^\/teacher\/activities\/1\/reports\/(\d+)$/);
        if(journalMatch)return json(journal(body?'save':url.searchParams.has('draft')?'draft':'read',journalMatch[1],body));
        if(/^\/teacher\/activities\/\d+\/report-states$/.test(endpoint))return json({title:'',group:'',items:[]});
        if(endpoint==='/teacher/contexts')return denyTeacher?json({message:'담당 수업 권한이 없습니다.'},403):json([{type:'group',id:'group:7',label:'내 담당 그룹'},{type:'class',id:'class:7',label:'내 담당 수업'}]);
        if(endpoint==='/teacher/groups')return denyTeacher?json({message:'담당 수업 권한이 없습니다.'},403):json([{type:'group',id:'group:7',label:'내 담당 그룹'}]);
        if(endpoint==='/teacher/settings'){if(body){Object.assign(settings,body);settings.default_language=body.language;}return json(copy(settings));}
        if(endpoint==='/teacher/report.csv')return route.fulfill({status:200,contentType:'text/csv',headers:{'Content-Disposition':'attachment; filename=primm-progress.csv'},body:'student,status\n학생1,not_started\n학생2,in_progress\n'});
        if(endpoint==='/teacher/report')return json({activity_id:Number(url.searchParams.get('activity_id')),total:2,counts:{not_started:1,in_progress:1,process_complete:0,accepted:0},items:url.searchParams.get('cursor')?[{user_id:21,display_name:'학생 둘',attempt:{...emptyAttempt(),responses:{predict:'두 번째 학생의 생각'}},current_stage:'predict'}]:[{user_id:20,display_name:'학생 하나',attempt:null}],next_cursor:url.searchParams.get('cursor')?'':'cursor-page-2'});
        if(endpoint==='/teacher/generations-summary')return json({jobs:Object.values(jobs),usage:{ai_calls:3,execution_count:6},sample_limit:100,statuses:{queued:2,failed:1},daily_usage:{date:'2026-10-25',ai_calls:9},automatic_preparation:{last_code:'auto_prepare_context_unavailable',last_at:'2026-10-25 10:00:00',counts:{auto_prepare_enqueued:3,auto_prepare_context_unavailable:2}},background_error:{code:'background_storage_or_runtime',type:'PRIVATE_CLASS_NAME',at:'2026-10-25 10:01:00'}});
        const managementMatch=endpoint.match(/^\/teacher\/activities\/(\d+)\/(manage|edit|publish|withdraw|restore|clone|validate|regenerate)$/);
        if(/^\/teacher\/activities\/\d+\/overview$/.test(endpoint))return json({deployments:[]});
        if(managementMatch){const id=Number(managementMatch[1]),operation=managementMatch[2],current=manager(id);if(operation==='manage')return json(copy(current));
          if(operation==='edit'||operation==='clone'){const newId=activities.length+1,activity={...current.activity,...(operation==='clone'?{context_type:body.context_type,context_id:body.context_id}:{}),id:newId,title:body.patch?body.patch.title:current.activity.title,version:2};activities.push(activity);managed[newId]={activity,revision:'r2',state:'draft',versions:[...current.versions,{id:newId,version:2,state:'draft'}],lesson:body.patch?copy(body.patch.lesson):copy(current.lesson)};if(operation==='edit'){managed[newId].lesson.verification={status:'not_executed'};}return json(copy(managed[newId]));}
          if(operation==='publish'||operation==='withdraw'||operation==='restore'){current.state=operation==='withdraw'?'withdrawn':'active';return json(copy(current));}
          const jobId=nextJob++;jobs[jobId]={id:jobId,status:'queued',phase:'verifying',target_problem_id:100,language:'python',activity_id:null,target_activity_id:id,can_cancel:true};return json(copy(jobs[jobId]));
        }
        if(endpoint==='/teacher/generation-status')return json({available:aiAvailable&&executionAvailable,languages:executionLanguages,execution_available:executionAvailable,execution_languages:executionLanguages,message:aiAvailable?'AI 생성 준비 완료':'플랫폼 AI 작업 설정이 필요합니다.'});
        if(endpoint==='/teacher/generations'&&body){const id=nextJob++;jobs[id]={id,status:'queued',phase:'generating',repair_attempt:0,max_repairs:2,step:0,activity_id:null,error:'',templateOnly:body.use_template===true,updated_at:'2026-10-24 13:00:00',language:body.language,support_kind:body.support_kind,target_problem_id:body.target_problem_id};return json(copy(jobs[id]));}
        const generationMatch=endpoint.match(/^\/teacher\/generations\/(\d+)(.*)$/);
        if(generationMatch){
          const job=jobs[Number(generationMatch[1])],suffix=generationMatch[2];if(!job)return json({message:'본인의 생성 작업이 아닙니다.'},403);
          if(suffix==='/cancel'){job.status='canceled';job.can_cancel=false;job.can_resume=true;return json(copy(job));}
          if(suffix==='/resume'){job.status='queued';job.can_cancel=true;job.can_resume=false;return json(copy(job));}
          if(suffix==='/stop'){job.status='stopped';return json(copy(job));}
          if(suffix==='/retry'){job.status='queued';job.phase='generating';job.step=0;job.repair_attempt=0;job.error='';return json(copy(job));}
          if(suffix==='/process'){
            job.status='running';
            if(recoverLease&&!recoverAfterRunning[job.id]){recoverAfterRunning[job.id]='running';return json(copy(job));}
            await new Promise(resolve=>setTimeout(resolve,700));
            if(generationShouldFail){job.status='failed';job.phase='verifying';job.error='자동 수정 한도 안에 코드와 예상 출력의 일치를 확인하지 못했습니다.';return json(copy(job));}
            if(validatePipeline&&job.step<3){job.status='queued';job.phase=job.step===1?'repairing':'verifying';job.repair_attempt=job.step===0?0:1;job.message=job.phase==='repairing'?'출력 불일치를 수정하고 있습니다.':'생성한 도입 예제와 수정 기준 코드를 확인합니다.';job.step++;return json(copy(job));}
            job.status='ready';job.phase='ready';job.activity_id=job.target_activity_id||4;job.error='';job.message='';job.verification={status:'verified',engine:'oj',case_count:2,checked_at:'2026-10-24 15:00:00',repair_attempts:job.repair_attempt};if(job.templateOnly){job.activity_state='review';job.quality_summary={status:'needs_review',reasons:['기본 예제와 목표 문제의 연관성을 확인하세요.']};}if(job.target_activity_id){managed[job.target_activity_id].lesson.verification=copy(job.verification);}return json(copy(job));
          }
          if(recoverAfterRunning[job.id]==='running'){job.status='queued';recoverAfterRunning[job.id]='recovered';}
          return json(copy(job));
        }
        if(endpoint==='/teacher/activities'&&body){const a={...activities[0],...body,id:8,status:'draft'};activities.push(a);managed[8]={activity:a,revision:1,state:'draft',versions:[],lesson:null,assessment_criteria:[],manual_stages:keys.map(key=>({key,prompt:key}))};return json(a);}
        if(endpoint==='/teacher/activities')return json(reportAtLimit
          ? {activities:Array.from({length:100},(_,index)=>({...activities[0],id:1000+index})),attempts:Array.from({length:200},(_,index)=>({...emptyAttempt(),activity_id:1000,user_id:2000+index})),report_limit:200}
          : {activities:url.searchParams.get('cursor')?[{...activities[0],id:90,title:'이전 학기 활동'}]:activities,attempts:Object.entries(attempts).map(([id,a])=>({...a,activity_id:Number(id),user_id:19})),report_limit:200,next_cursor:url.searchParams.get('cursor')?'':'activity-page-2'});
        if(endpoint==='/problems')return json([{id:100,title:'합계'},{id:101,title:'도입 코드 배열'}]);
        if(endpoint==='/activities')return json(emptyList?[]:activities.map(a=>({...a,attempt:attemptFor(a.id)})));
        const match=endpoint.match(/^\/activities\/(\d+)(.*)$/);if(!match)return json({message:'없음'},404);
        const id=Number(match[1]),suffix=match[2];
        if(!suffix){const reviewStage=url.searchParams.get('stage');if(reviewStage&&!attemptFor(id).completed_stages.includes(reviewStage))return json({message:'완료한 단계만 다시 읽을 수 있습니다.'},403);return json(view(id,reviewStage));}
        if(suffix==='/practice'){if(!body.ticket)return json({ticket:'1',status:'pending',results:[],all_passed:false});if(body.source.includes('3')){practicePassSource[id]=body.source;}return json({ticket:body.ticket,status:'completed',results:[{index:1,verdict:body.source.includes('3')?'accepted':'wrong_answer',actual_output:body.source.includes('3')?'3\n':'2\n'}],all_passed:body.source.includes('3'),checked_at:'2026-10-25 10:00:00'});}
        if(suffix==='/submission-watch'||suffix==='/submission-launch'||suffix==='/submission-check'){
          const current=attemptFor(id);
          if(disabledMake||readOnlyPreview)return json({message:'현재 제작 활동에서 제출을 확인할 권한이 없습니다.'},403);
          if(body.expected_version!==current.version)return json({message:'기록 버전이 바뀌었습니다.'},409);
          if(suffix!=='/submission-check'&&watchFailure)return json({message:'제출 확인을 준비하지 못했습니다.'},watchFailure);
          if(suffix==='/submission-check'&&submissionFailure)return json({message:'제출 결과 조회 권한이 없습니다.'},submissionFailure);
          if(submissionDelay)await new Promise(resolve=>setTimeout(resolve,submissionDelay));
          const next=copy(current),records=submissionRecords[id]||[oldSubmission],saved=makeStates[id]||{status:'idle',watch:{active:false,started_at:null},submission:null,recent:null};
          next.version++;
          if(suffix!=='/submission-check'){
            if(suffix==='/submission-launch'&&!String(current.draft_code||'').trim())return json({message:'채점 화면에 채울 프로그램 초안을 먼저 작성해 주세요.'},400);
            if(!saved.watch.active){makeStates[id]={status:'watching',watch:{active:true,started_at:new Date().toISOString()},submission:null,recent:null,baseline:Math.max(0,...records.map(item=>item.id))};next.submission_id=null;next.is_accepted=false;next.result_code=null;}
          }else{
            let selected=null;
            if(body.mode==='latest')selected=records.at(-1)||null;
            else if(next.submission_id)selected=records.find(item=>item.id===next.submission_id)||null;
            else if(saved.watch.active)selected=records.find(item=>item.id>(saved.baseline||0))||null;
            if(selected){saved.submission=copy(selected);saved.recent=copy(selected);saved.status=selected.processing?'processing':selected.result_code===4?'accepted':'judged';saved.watch.active=selected.processing;next.submission_id=selected.id;next.result_code=selected.result_code;next.is_accepted=!selected.processing&&selected.result_code===4;next.verified_at=selected.verified_at;}
            makeStates[id]=saved;
          }
          attempts[id]=next;const launched=view(id);
          if(suffix==='/submission-launch'){
            const token='opaque-ticket-'+nextHandoff++,expires_at=Math.floor(Date.now()/1000)+launchTtl;
            handoffs[token]={source:current.draft_code,language:'python',expires_at};
            launched.submission_launch={url:unsafeLaunch?'https://unsafe.test/submit/100?draft='+token:'/submit/100?class_id=7&draft='+token,language:'python',expires_at};
          }
          return json(launched);
        }
        if(suffix==='/progress') {
          if(progressDelay)await new Promise(resolve=>setTimeout(resolve,progressDelay));
          if(body.advance)await new Promise(resolve=>setTimeout(resolve,250));
          const current=attemptFor(id);
          if(body.expected_version!==current.version||body.stage!==current.current_stage)return json({message:'기록 버전이 바뀌었습니다.'},409);
          if(body.advance&&!String(body.responses[body.stage]||'').trim())return json({message:'응답을 기록해 주세요.'},400);
          if(body.submission_id===999)return json({message:'목표 문제에 대한 본인의 실제 제출 번호를 입력해 주세요.'},403);
          const next=copy(current);next.version++;next.responses={...next.responses,...body.responses};
          if(body.draft_code!==undefined)next.draft_code=body.draft_code;
          if(body.support_state!==undefined)next.support_state=body.support_state;
          if(body.advance){next.completed_stages=[...new Set([...next.completed_stages,body.stage])];if(body.stage==='make')next.status='process_complete';else next.current_stage=keys[keys.indexOf(body.stage)+1];}
          if(body.submission_id===501){next.submission_id=501;next.result_code=4;next.is_accepted=true;next.verified_at='2026-10-24 12:00:00';}
          attempts[id]=next;return json(view(id));
        }
        if(suffix==='/support')return json(id===1?ordering:completion);
        if(suffix==='/support/assemble'){
          if(body.template_hash!==(id===1?ordering:completion).template_hash)return json({message:'도움 문제 버전이 변경되었습니다.'},409);
          return json({problem_id:id===1?101:102,template_hash:body.template_hash,language:'python',source:id===1?body.block_ids.map(blockId=>ordering.blocks.find(b=>b.id===blockId).code).join(''):'score = '+body.answers.value+'\nlabel = '+body.answers.__proto__+'\nif score >= 60:\n    print("통과")\n'});
        }
        return json({message:'없음'},404);
      }
      if(url.pathname==='/primm.js')return route.fulfill({contentType:'text/javascript',body:fs.readFileSync(path.join(root,'resources/js/primm.js'))});
      if(url.pathname==='/design-review.js')return route.fulfill({contentType:'text/javascript',body:fs.readFileSync(path.join(root,'resources/js/design-review.js'))});
      if(url.pathname==='/primm.css'){
        const registration=fs.readFileSync(path.join(root,'src/Addon/Registration.php'),'utf8');
        const match=registration.match(/'addon\.oj_primm\.ui',\s*'oj-primm-ui',\s*\['([^']+)'\]/);
        assert(match,'Use the actual registered PRIMM stylesheet');
        return route.fulfill({contentType:'text/css',body:fs.readFileSync(path.join(root,match[1]))});
      }
      if(url.pathname==='/platform.css')return route.fulfill({contentType:'text/css',body:fs.readFileSync(path.join(platform,'resources/ui/css/oj-ui-system.css'))});
      if(url.pathname==='/submit/100'){
        const delivery=handoffs[url.searchParams.get('draft')],valid=delivery&&delivery.expires_at*1000>Date.now()&&url.searchParams.get('class_id')==='7';
        if(!valid)return route.fulfill({status:410,contentType:'text/html',body:'<!doctype html><meta charset=UTF-8><h1>초안 전달 시간이 지났습니다. PRIMM에서 다시 준비하세요.</h1>'});
        const payload=JSON.stringify(delivery).replace(/</g,'\\u003c');
        return route.fulfill({contentType:'text/html',body:'<!doctype html><meta charset=UTF-8><title>기존 OJ 제출 화면</title><h1>초안과 언어를 확인한 뒤 직접 제출하세요</h1><form><textarea name=source></textarea><select name=language><option value=c>C</option><option value=python>Python</option></select><button type=submit>직접 제출</button></form><script>const delivery='+payload+';document.querySelector("[name=source]").value=delivery.source;document.querySelector("[name=language]").value=delivery.language;window.nativeSubmitCount=0;document.querySelector("form").addEventListener("submit",event=>{event.preventDefault();window.nativeSubmitCount++;});</script>'});
      }
      const mode=['/teacher','/school/oj-console/addons/oj-primm'].includes(url.pathname)?'teacher':'student';
      return route.fulfill({contentType:'text/html',body:'<!doctype html><html lang="ko"><meta charset=UTF-8><meta name=viewport content="width=device-width,initial-scale=1"><link rel=stylesheet href=/platform.css><link rel=stylesheet href=/primm.css><body class=ojp-app><main class=ojp-shell>'+html[mode]+'</main><script defer src=/design-review.js></script><script defer src=/primm.js></script></body></html>'});
    });
    const steps=page.getByRole('navigation',{name:'평가 단계'});
    async function stepTo(name){await steps.getByRole('button',{name,exact:typeof name==='string'}).click();}
    async function listView(){
      const params=new URL(page.url()).searchParams;
      if(params.has('primm_item'))await page.getByRole('link',{name:'PRIMM 목록',exact:true}).click();
      else if(params.get('primm_stage')==='new')await page.getByRole('link',{name:'PRIMM 목록',exact:true}).click();
      await page.getByRole('button',{name:'새 활동',exact:true}).waitFor();
    }
    async function createView(){await listView();await page.getByRole('button',{name:'새 활동',exact:true}).click();}
    async function reportView(){await listView();await page.getByRole('row').filter({hasText:activities[0].title}).getByRole('button',{name:'보고서',exact:true}).first().click();}
    async function response(text){await page.locator('[name=stage_response]').fill(text);}
    async function next(stage){await page.getByRole('button',{name:'저장하고 다음 단계',exact:true}).click();assert(await page.locator('[name=stage_response]').isDisabled(),'pending stage advance locks editing');await page.waitForSelector('[data-primm-stage='+stage+']');}
    async function bfcacheReturn(id){
      await page.locator('[name=draft_code]').fill('print("BFCACHE_DRAFT")');await response('뒤로 돌아와도 보존할 제작 응답');await page.getByRole('button',{name:'지금 저장',exact:true}).click();await page.waitForFunction(()=>document.querySelector('[data-primm-status]').textContent.includes('저장되었습니다'));
      await page.evaluate(()=>{window.open=()=>null;});await page.getByRole('button',{name:'채점 화면에서 제출하기',exact:true}).click();await page.getByRole('link',{name:'이 탭에서 채점 화면 열기',exact:true}).waitFor();
      await page.evaluate(()=>{window.primmBfcacheEditor=document.querySelector('[name=draft_code]');});
      const watches=calls.filter(call=>call.endpoint==='/activities/'+id+'/submission-launch').length;
      await page.getByRole('link',{name:'이 탭에서 채점 화면 열기',exact:true}).click();await page.waitForURL(/\/submit\/100\?class_id=7&draft=/);
      assert.equal(await page.locator('[name=source]').inputValue(),'print("BFCACHE_DRAFT")');assert.equal(await page.evaluate(()=>window.nativeSubmitCount),0,'same-tab fallback only fills the native editor; it never submits');
      submissionRecords[id]=[copy(oldSubmission),{...copy(oldSubmission),id:504,result_code:2,processing:true,label:'컴파일 중',detail_url:'/submissions/504?class_id=7'}];
      await page.goBack({waitUntil:'commit'});await page.waitForSelector('[data-primm-make-submission]');
      assert.equal(await page.evaluate(()=>window.primmBfcacheRestores),1,'the native same-tab fallback actually restores Chrome BFCache (pageshow.persisted), not a reload');
      assert(await page.evaluate(()=>window.primmBfcacheEditor===document.querySelector('[name=draft_code]')),'BFCache keeps the exact editor DOM instance');
      await page.getByText('채점 중입니다. 결과가 나오면 확인합니다.',{exact:true}).waitFor();
      assert.equal(attempts[id].submission_id,504,'pageshow resumes the existing watch and links a new submission');
      assert.equal(calls.filter(call=>call.endpoint==='/activities/'+id+'/submission-launch').length,watches,'BFCache return does not prepare another draft or reset the watch');
      assert.equal(await page.locator('[name=draft_code]').inputValue(),'print("BFCACHE_DRAFT")');assert.equal(await page.locator('[name=stage_response]').inputValue(),'뒤로 돌아와도 보존할 제작 응답');
      const before=calls.filter(call=>call.endpoint==='/activities/'+id+'/submission-check').length;
      await page.getByRole('button',{name:'채점 결과 다시 확인',exact:true}).click();await page.waitForTimeout(100);
      assert.equal(calls.filter(call=>call.endpoint==='/activities/'+id+'/submission-check').length,before+1,'manual result controls remain alive after BFCache restoration');
      await page.screenshot({path:path.join(output,'make-submission-bfcache.png'),fullPage:true});
    }
    if(process.argv.includes('--criteria-layout')){
      const teacher=execFileSync(process.env.PHP_BINARY||'D:/php/php.exe',['tests/render-ui.php','teacher','--shell'],{cwd:root,encoding:'utf8'});
      html.teacher='<div class="ojp-console-main">'+teacher+'</div>';
      Object.assign(activities[0],{context_type:'group',context_id:'group:7'});
      manager(1).assessment_criteria=['조건별 출력 예측'];
      await page.goto('http://primm.test/school/oj-console/addons/oj-primm?primm_scope=group%3A7&primm_item=1&primm_stage=criteria');
      const text=page.getByRole('textbox',{name:'관찰 기준',exact:true});await text.waitFor();
      const layout=[];
      for(const width of [1440,390,320]){
        await page.setViewportSize({width,height:860});
        layout.push(await text.evaluate(input=>{
          const box=input.closest('section'),rect=n=>n.getBoundingClientRect(),field=rect(input),del=rect(input.parentNode.querySelector('button')),add=rect(box.querySelector('button:last-of-type:not([aria-label])')||box.lastElementChild);
          return {width:innerWidth,headingGap:Math.round(rect(box.querySelector('h3')).top-rect(document.querySelector('[data-ojp-teacher-phases]')).bottom),input:Math.round(field.width),removeGap:Math.round(del.left-field.right),centers:Math.round((del.top+del.bottom-field.top-field.bottom)/2),addGap:Math.round(add.top-Math.max(field.bottom,del.bottom)),overflow:document.documentElement.scrollWidth>innerWidth+1};
        }));
      }
      console.log('PRIMM criterion geometry:',layout);
      for(const m of layout){assert(m.headingGap>=0&&m.headingGap<=18&&!m.overflow&&m.input>=155&&m.removeGap>=4&&m.removeGap<=12&&Math.abs(m.centers)<=2&&m.addGap>=4&&m.addGap<=12,JSON.stringify(m));}
      await page.getByRole('button',{name:'기준 추가',exact:true}).click();assert.equal(await text.count(),2);
      await text.last().fill('두 번째 기준');await text.last().press('Tab');
      await page.getByRole('button',{name:'두 번째 기준 삭제'}).click();assert.equal(await text.count(),1);
      assert.equal(await text.inputValue(),'조건별 출력 예측');assert.deepEqual(errors,[]);return;
    }
    if(process.argv.includes('--criteria-entry')){
      const url='http://primm.test/school/oj-console/addons/oj-primm?primm_scope=group%3A1&primm_item=1&primm_stage=criteria';
      Object.assign(activities[0],{context_type:'group',context_id:'group:1'});
      await page.route('**/api/teacher/groups',route=>route.fulfill({json:[{type:'group',id:'group:1',label:'합성 담당 그룹'}]}));
      for(const mode of ['compact','legacy','pending-settings']){
        if(mode==='legacy')html.teacher=html.teacher.replace(' data-ojp-teacher-workspace="compact"','');
        let unblock,entered;
        const blocked=new Promise(r=>{entered=r;}),release=new Promise(r=>{unblock=r;});
        if(mode==='pending-settings')await page.route('**/api/teacher/settings?*',async route=>{entered();await release;await route.fallback();});
        const start=Date.now(),offset=calls.length;
        try{
          await page.goto(url);
          if(mode==='pending-settings'){
            await blocked;await new Promise(r=>setTimeout(r,7100));
            const observed=await page.evaluate(()=>({status:document.querySelector('[data-primm-status]').textContent,mounted:!!document.querySelector('[data-oj-primm]').ojPrimm,stages:document.querySelectorAll('[data-assessment-steps] button').length,list:!!document.querySelector('.ojprimm-catalog:not([hidden])')}));
            console.log('Controlled pending settings (>7s)',observed);unblock();
          }
          await steps.locator('[aria-current=step][aria-label="평가 기준"]').waitFor();
          assert.equal(await steps.getByRole('button').count(),7);assert.equal(page.url(),url);
          assert(await page.getByRole('button',{name:'기준 추가',exact:true}).isVisible());
          assert(!calls.slice(offset).some(c=>c.body));assert.deepEqual(errors,[]);
          console.log(mode,Date.now()-start+'ms',calls.slice(offset).map(c=>c.endpoint));
        }finally{unblock();html.teacher=execFileSync(process.env.PHP_BINARY||'D:/php/php.exe',['tests/render-ui.php','teacher'],{cwd:root,encoding:'utf8'});}
      }return;
    }
    if(process.argv.includes('--d015-layout')){
      // D-015 (the 7-step rail scrolls sideways by design, so its own buttons are excluded from the clip check): list table + group filter, work bar back link, deploy side sheet, assessment/report panes and learner task cards.
      const consoleErrors=[];page.on('console',m=>{if(m.type()==='error')consoleErrors.push(m.text());});
      Object.assign(activities[0],{context_type:'group',context_id:'group:7'});
      async function frame(name,width,dark){
        await page.setViewportSize({width,height:dark?844:900});
        await page.emulateMedia({colorScheme:dark?'dark':'light'});
        await page.evaluate(()=>{document.documentElement.dataset.ojpScheme='auto';});
        const m=await page.evaluate(()=>({overflow:document.documentElement.scrollWidth>innerWidth+1,clipped:[...document.querySelectorAll('.ojprimm h1,.ojprimm button,.ojprimm a.ojp-button,.ojprimm .ojp-task-card')].filter(n=>n.offsetParent&&!n.closest('[data-assessment-steps]')&&n.getBoundingClientRect().right>innerWidth+1).map(n=>n.textContent.slice(0,30))}));
        assert(!m.overflow&&!m.clipped.length,name+' '+width+' '+JSON.stringify(m));
        await page.screenshot({path:path.join(output,'d015-'+name+'-'+width+(dark?'-dark':'')+'.png'),fullPage:true});
      }
      const matrix = process.argv.includes('--workspace-matrix') ? [1440,1024,768,390,320].flatMap(width=>[[width,false],[width,true]]) : [[1366,false],[390,true]];
      async function frames(name){for(const [width,dark] of matrix)await frame(name,width,dark);}
      await page.goto('http://primm.test/teacher');
      await page.addScriptTag({path:path.join(platform,'resources/ui/js/oj-ui.js')});
      const table=page.getByRole('table',{name:'PRIMM 활동 목록'});await table.waitFor();
      assert.deepEqual(await table.locator('thead th').allInnerTexts(),['활동','그룹','상태','제출','작업']);
      assert.equal(await page.locator('[data-primm-header] [name=context]').count(),0,'group filter left the header');
      assert(await page.locator('[data-primm-group-filter] [name=context]').isVisible());
      assert(await page.getByRole('link',{name:'PRIMM 목록',exact:true}).isHidden(),'no back link on the list itself');
      await frames('list');
      assert(await table.locator('tbody tr').first().evaluate(r=>getComputedStyle(r).display==='grid'),'phone rows stack as cards');
      await page.setViewportSize({width:1366,height:900});await page.emulateMedia({colorScheme:'light'});
      await page.getByRole('row').filter({hasText:activities[0].title}).getByRole('button',{name:'검토·수정·배포 관리'}).click();
      const back=page.locator('[data-primm-header]').getByRole('link',{name:'PRIMM 목록',exact:true});await back.waitFor();
      await stepTo('배포');
      const opener=page.getByRole('button',{name:'새로 배포',exact:true}),sheet=page.getByRole('dialog',{name:'배포'});
      for(const [width,dark] of matrix){
        await page.setViewportSize({width,height:dark?844:900});await page.emulateMedia({colorScheme:dark?'dark':'light'});
        await opener.click();await sheet.waitFor();await page.waitForTimeout(300);
        const box=await sheet.boundingBox();
        if(width>767)assert(box.x>=0&&box.x+box.width>=width-2&&box.width<=720+1,'wide: sheet docks right within its 720px maximum '+JSON.stringify(box));
        else {
          assert(box.x>=0&&box.y>=0&&box.y+box.height<=page.viewportSize().height+1&&box.width>=width-2,'phone: full-height sheet stays inside the viewport '+JSON.stringify(box));
          const footer=await sheet.locator('.ojp-side-sheet__foot').boundingBox();
          assert(footer.y>=0&&footer.y+footer.height<=page.viewportSize().height+1,'phone: deployment actions stay visible while its body scrolls');
        }
        assert(await sheet.evaluate(d=>d.scrollWidth<=d.clientWidth+1),'sheet has no horizontal overflow');
        await page.screenshot({path:path.join(output,'d015-deploy-sheet-'+width+(dark?'-dark':'')+'.png')});
        await page.keyboard.press('Escape');await sheet.waitFor({state:'hidden'});
        assert(await opener.evaluate(b=>document.activeElement===b),'Esc returns focus to the opener');
      }
      await page.setViewportSize({width:1366,height:900});await page.emulateMedia({colorScheme:'light'});
      await opener.click();await sheet.waitFor();await page.mouse.click(10,10);await sheet.waitFor({state:'hidden'});
      assert.equal(calls.filter(c=>c.endpoint.endsWith('/publish')||c.endpoint.endsWith('/clone')).length,0,'closing the sheet sends nothing');
      await stepTo('평가');await page.locator('[data-primm-report]:not([hidden])').waitFor();await page.getByText('학생 하나',{exact:true}).waitFor();
      await frames('assessment');
      await page.setViewportSize({width:1366,height:900});await stepTo('보고서');await page.locator('[data-ojp-teacher-report]').waitFor();
      await frames('report');
      await back.click();await table.waitFor();
      attempts[2]={...emptyAttempt(),id:9,current_stage:'run',completed_stages:['predict']};
      attempts[3]={...emptyAttempt(),id:10,status:'process_complete',completed_stages:keys};
      await page.goto('http://primm.test/student');
      const filter=page.getByRole('group',{name:'활동 구분'});await filter.waitFor();
      assert.deepEqual((await filter.getByRole('button').allInnerTexts()).map(text=>text.replace(/\s+/g,' ').trim()),['할 일 3','제출함 1','결과 0','전체 4']);
      assert.equal(await filter.getByRole('button',{name:/할 일/}).getAttribute('aria-pressed'),'true');
      assert.equal(await page.locator('.ojp-task-card:visible').count(),3);
      assert(await page.locator('.ojp-task-card:visible').filter({hasText:activities[1].title}).getByRole('link',{name:'이어서 하기'}).isVisible());
      await filter.getByRole('button',{name:/제출함/}).click();assert.equal(await page.locator('.ojp-task-card:visible').count(),1);
      assert(await page.locator('.ojp-task-card:visible').getByRole('link',{name:'열기'}).isVisible());
      await filter.getByRole('button',{name:/결과/}).click();assert(await page.locator('[data-ojp-task-empty]').isVisible());
      await filter.getByRole('button',{name:/전체/}).click();assert.equal(await page.locator('.ojp-task-card:visible').count(),4);
      await frames('student');
      assert.deepEqual(errors,[]);assert.deepEqual(consoleErrors,[]);
      console.log('PASS D-015 layout: table/filter, back link, deploy sheet (dock, Esc, backdrop, focus), assessment/report and learner task cards: '+matrix.length+' viewport/theme combinations');return;
    }
    if(process.argv.includes('--workspace')){
      readOnlyPreview=true;await page.goto('http://primm.test/teacher?activity=4');await page.waitForSelector('[data-primm-stage=predict]');
      await page.getByText('교사 확인 화면 · 읽기 전용',{exact:true}).waitFor();
      readOnlyPreview=false;await page.goto('http://primm.test/student?activity=4');await page.waitForSelector('[data-primm-stage=predict]');
      assert.equal(await page.getByText('교사 확인 화면 · 읽기 전용',{exact:true}).count(),0);
      assert.deepEqual(errors,[]);console.log('PRIMM workspace: teacher preview and student deep links OK');return;
    }
    if(receipts){
      await page.goto('http://primm.test/teacher');
      await page.getByRole('link',{name:'합계 수업',exact:true}).click();
      await page.getByRole('heading',{name:'활동 개요'}).waitFor();
      await page.getByText('두 정수의 합을 출력하세요.',{exact:true}).waitFor();
      assert.equal(calls.filter(c=>c.endpoint==='/teacher/report').length,0);
      const overviewUrl=page.url();await page.reload();await page.getByRole('heading',{name:'활동 개요'}).waitFor();
      await listView();await page.getByRole('link',{name:'제출 1명 (과정 완료)'}).click();
      const row=page.getByRole('listitem').filter({has:page.getByText('테스트 가',{exact:true})});
      await row.waitFor();assert.equal(await page.getByText('테스트 나',{exact:true}).count(),0);
      assert.equal(await page.locator('[data-ojp-teacher-receipts]').count(),1);
      assert(await page.locator('[data-ojp-teacher-receipts]').getByText('테스트 가',{exact:true}).isVisible());
      assert.equal(await page.locator('[data-ojp-teacher-report]').count(),0);
      assert.equal(calls.findLast(c=>c.endpoint==='/teacher/report').query.status,'process_complete');
      await page.reload();await row.waitFor();assert.equal(await page.locator('[name=report_status]').inputValue(),'process_complete');
      assert.equal(await row.getByText('두 수를 더하므로 3이 출력된다.').count(),0);
      await page.locator('[name=report_status]').selectOption('');
      const other=page.getByRole('listitem').filter({has:page.getByText('테스트 나',{exact:true})});await other.waitFor();
      assert.equal(new URL(page.url()).searchParams.has('primm_status'),false);
      assert.equal(await other.locator('summary').count(),0);
      await row.locator('summary').focus();await page.keyboard.press('Enter');
      await row.getByText('두 수를 더하므로 3이 출력된다.',{exact:true}).waitFor();
      assert.equal(calls.filter(c=>c.endpoint.endsWith('/originals/20')).length,1);
      assert(!calls.some(c=>c.body||c.endpoint.includes('/reports/')||c.endpoint.endsWith('/manage')));
      await page.goto(overviewUrl);await page.getByRole('heading',{name:'활동 개요'}).waitFor();
      assert.deepEqual(errors,[]);console.log('PASS SQL-backed overview, scoped count, filtered receipt reload, keyboard row original; no grade, AI or write requests');return;
    }
    if(studentWork){
      journal('learner',21);await page.goto('http://primm.test/teacher');await reportView();
      const bar=page.getByRole('toolbar',{name:'일괄 처리'}),option=bar.getByRole('checkbox',{name:'학생 작성 내용 포함'}),print=bar.getByRole('button',{name:'학생별 보고서 출력'});
      await bar.getByText(/전체 2명/).waitFor();assert(!await option.isChecked(),'student originals default off');
      const originalCalls=()=>calls.filter(c=>c.endpoint.includes('/originals/'));
      await page.addScriptTag({path:path.join(platform,'resources/ui/js/oj-ui.js')});
      await page.evaluate(()=>{window.print=()=>{};window.workCalls=[];const helper=OJP.reportStudentWork;OJP.reportStudentWork=data=>{window.workCalls.push(data);return helper(data);};});
      const sheets=page.locator('[data-ojp-print-root] .ojp-report-sheet');
      const clearPrint=()=>page.evaluate(()=>window.dispatchEvent(new Event('afterprint')));
      await print.click();await sheets.first().waitFor({state:'attached'});
      assert.equal(await sheets.count(),2);assert.equal(originalCalls().length,0);assert.equal(await page.evaluate(()=>workCalls.length),0);
      await clearPrint();await page.getByRole('checkbox',{name:'테스트 가 선택'}).check();await option.check();
      await print.click();await sheets.first().waitFor({state:'attached'});
      assert.equal(await sheets.count(),2,'one selected report followed by its appendix');
      assert(await sheets.nth(1).evaluate(el=>el.classList.contains('ojp-report-sheet--student-work')));
      const data=await page.evaluate(()=>workCalls[0]);assert.equal(data.student,'테스트 가');assert.equal(data.sections.at(-1).text,workText);
      assert.deepEqual(data.sections.map(s=>s.label),['예측','실행 비교','탐구','수정','제작','저장한 코드']);
      assert.equal(originalCalls().length,1);assert.deepEqual(originalCalls()[0].query,{context_type:'group',context_id:'group:7'});
      assert.equal(await sheets.locator('img,script').count(),0);assert(!(await sheets.allTextContents()).join('').includes('PRIVATE_'));
      assert((await sheets.nth(1).innerText()).endsWith('STUDENT_WORK_END'),'long originals not truncated');
      await page.emulateMedia({media:'print'});const pdf=(await page.pdf({format:'A4'})).toString('latin1');await page.emulateMedia({media:'screen'});
      assert((pdf.match(/\/Type\s*\/Page[^s]/g)||[]).length>2,'long original continues over multiple pages');
      await clearPrint();
      await page.getByRole('checkbox',{name:'테스트 가 선택'}).uncheck();await print.click();await sheets.first().waitFor({state:'attached'});
      assert.deepEqual(await sheets.evaluateAll(nodes=>nodes.map(n=>[n.classList.contains('ojp-report-sheet--student-work'),n.querySelector('.ojp-report-sheet__student').textContent])),[[false,'테스트 가'],[true,'테스트 가'],[false,'테스트 나'],[true,'테스트 나']]);await clearPrint();
      await page.evaluate(()=>{delete OJP.reportStudentWork;});await print.click();await sheets.first().waitFor({state:'attached'});
      assert.equal(await sheets.nth(1).locator('pre').last().textContent(),workText,'older core helper fallback preserves and escapes full text');await clearPrint();
      await page.evaluate(()=>{delete OJP.printReports;const open=window.open;window.open=function(){const popup=open.apply(window,arguments);popup.print=()=>{};return popup;};});
      const pending=page.waitForEvent('popup');await print.click();const popup=await pending;await popup.waitForSelector('.ojp-report-sheet--student-work');
      assert.equal(await popup.locator('.ojp-report-sheet').count(),4);assert.equal(await popup.locator('img,script').count(),0);assert.equal(await popup.locator('pre').first().textContent(),'두 수를 더하므로 3이 출력된다.');await popup.close();
      await page.addScriptTag({path:path.join(platform,'resources/ui/js/oj-ui.js')});await page.evaluate(()=>{window.print=()=>{};});denyOriginals=true;
      await print.click();await page.waitForFunction(()=>document.querySelector('[data-primm-status]').textContent.includes('원문 조회 권한'));
      assert.equal(await sheets.count(),0,'permission failure never prints partial or substituted originals');denyOriginals=false;
      staleOriginals=true;await print.click();await page.waitForFunction(()=>document.querySelector('[data-primm-status]').textContent.includes('저장 원문이 변경'));
      assert.equal(await sheets.count(),0,'changed source snapshot never mixes old result with new originals');staleOriginals=false;
      sheetReads=0;lateStaleOriginals=true;await print.click();await page.waitForFunction(()=>document.querySelector('[data-primm-status]').textContent.includes('저장 원문이 변경'));
      assert.equal(await sheets.count(),0,'a source changed after its original loaded is rechecked before print');lateStaleOriginals=false;
      for(const width of [1366,390]){await page.setViewportSize({width,height:844});assert(await option.isVisible());assert(await option.evaluate(el=>el.closest('label').getBoundingClientRect().right<=innerWidth));assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));await page.screenshot({path:path.join(output,'student-work-'+width+'.png'),fullPage:true});}
      assert(!calls.some(c=>c.body),'printing performs no writes');assert.deepEqual(errors,[]);
      console.log('PASS PRIMM student-work print: default off/no original fetch, selected/all scope and interleave, actual teacher endpoint, helper/fallback/popup, long escaped appendix, permission refusal, desktop/mobile, no writes.');return;
    }
    if(journalDir){
      await page.goto('http://primm.test/teacher');
      await reportView();
      assert.equal(await page.locator('[data-ojp-teacher-report]').count(),1);
      assert(await page.locator('[data-ojp-teacher-report]').getByRole('button',{name:'그룹 활동 보고서',exact:true}).isVisible());
      assert.equal(await page.locator('[data-ojp-teacher-receipts]').count(),0);
      const touch=await page.context().newCDPSession(page);
      for(const [label,id,width] of [['그룹 활동 보고서',0,1280],['학생 활동 보고서',20,390]]){
        await page.setViewportSize({width,height:900});
        await touch.send('Emulation.setTouchEmulationEnabled',{enabled:width===390});
        await page.evaluate(mobile=>document.documentElement.dataset.ojpScheme=mobile?'dark':'light',width===390);
        const open=page.getByRole('button',{name:label,exact:true}).first();
        await open.click();const dialog=page.getByRole('dialog');
        await dialog.getByRole('button',{name:'활동 근거로 초안 채우기'}).click();
        await dialog.getByText('근거 초안을 채웠습니다. 저장 전입니다.').waitFor();
        const basis=await dialog.locator('[name=basis]').inputValue();assert.match(basis,/두 수를 더하므로 3이 출력된다/);
        const metrics=await dialog.evaluate(d=>{
          const root=d.closest('[data-ojp-teacher-workspace]'),row=root.querySelector('.ojprimm-report-rows > article'),b=d.querySelector('button');
          function read(){const st=getComputedStyle(d);return {row:row.offsetHeight,padding:parseFloat(st.paddingTop),radius:parseFloat(st.borderRadius),action:b.offsetHeight,clipped:d.scrollWidth>d.clientWidth+1||b.scrollWidth>b.clientWidth+1};}
          root.removeAttribute('data-ojp-teacher-workspace');const before=read();root.dataset.ojpTeacherWorkspace='compact';return {before,after:read(),coarse:matchMedia('(pointer:coarse)').matches};
        });
        assert(metrics.after.row<metrics.before.row&&metrics.after.padding<=12&&metrics.after.radius<=4,JSON.stringify(metrics));
        assert(!metrics.after.clipped&&metrics.after.action>=(metrics.coarse?44:32),JSON.stringify(metrics));console.log('PRIMM populated report',width,metrics);
        if(id){assert.match(await dialog.getByLabel('학생별 특기사항 초안').inputValue(),/3이 출력된다/);assert.match(await dialog.getByLabel('피드백',{exact:true}).inputValue(),/경계값/);}
        await dialog.locator('[name=observation]').fill('교사 메모 '+id);
        if(id){await dialog.getByLabel('특기사항 승인',{exact:true}).check();await dialog.getByLabel('그룹 보고서에 포함',{exact:true}).check();}
        await dialog.getByRole('button',{name:'저장',exact:true}).click();
        await dialog.getByText(/저장본 v1/).waitFor();
        await dialog.getByRole('button',{name:'닫기'}).click();
        await page.reload();await reportView();await open.click();await dialog.getByText(/저장본 v1/).waitFor();
        assert.equal(await dialog.locator('[name=basis]').inputValue(),basis);
        const download=page.waitForEvent('download');await dialog.getByRole('button',{name:'저장본 내려받기'}).click();
        const file=await download;assert.equal(file.suggestedFilename(),'PRIMM-1-'+id+'-v1.txt');
        const contents=fs.readFileSync(await file.path(),'utf8');assert(contents.includes(basis)&&contents.includes('교사 메모 '+id));
        assert(await dialog.evaluate(e=>e.scrollWidth<=e.clientWidth+1));await dialog.getByRole('button',{name:'닫기'}).click();
      }
      await touch.send('Emulation.setTouchEmulationEnabled',{enabled:false});await touch.detach();
      await page.getByRole('button',{name:'그룹 활동 보고서',exact:true}).click();
      const group=page.getByRole('dialog');await group.getByText('교사 메모 20',{exact:true}).waitFor();
      await group.getByRole('button',{name:'닫기'}).click();
      await listView();
      await page.getByRole('row').filter({hasText:activities[0].title}).getByRole('button',{name:'검토·수정·배포 관리'}).click();
      await page.locator('.ojprimm-activity-info > summary').click();await page.getByRole('button',{name:'세부 설정',exact:true}).click();const prefs=page.getByRole('dialog');
      await prefs.getByLabel('과정 완료자의 보고서를 열 때 특기사항 초안 준비').check();await prefs.getByRole('button',{name:'저장',exact:true}).click();
      await prefs.waitFor({state:'detached'});await page.getByRole('button',{name:'세부 설정',exact:true}).click();await prefs.getByRole('button',{name:'저장',exact:true}).waitFor();
      await page.waitForFunction(()=>document.querySelector('dialog [name=prepare_record]')?.checked===true);
      // D-016: separate bulk approvals, feedback re-approval after edits, release, one printed page per student.
      await page.getByRole('dialog',{name:'PRIMM 보고서 세부 설정'}).getByRole('button',{name:'닫기'}).click();
      journal('learner',21);
      await page.setViewportSize({width:1366,height:900});await page.evaluate(()=>document.documentElement.dataset.ojpScheme='light');
      await reportView();await stepTo('평가');
      const bar=page.getByRole('toolbar',{name:'일괄 처리'});await bar.getByText('선택 0명 / 전체 2명').waitFor();
      assert(await bar.getByRole('button',{name:'점수 일괄 승인'}).isVisible()&&await bar.getByRole('button',{name:'피드백 일괄 승인'}).isVisible());
      assert(!await bar.getByRole('button',{name:'결과 일괄 공개'}).isVisible());
      const bulkCalls=()=>calls.filter(c=>c.endpoint.endsWith('/reports/bulk')).length;
      const log=page.locator('.ojprimm-bulk-result');
      async function confirmIn(title,expect){const d=page.getByRole('dialog',{name:title});await d.waitFor();if(expect)assert.match(await d.innerText(),expect);await d.getByRole('button',{name:title}).click();await d.waitFor({state:'detached'});}
      await bar.getByRole('button',{name:'피드백 일괄 승인'}).click();await log.getByText(/건너뜀 2명/).waitFor();assert.equal(bulkCalls(),0,'feedback before score approval sends nothing');
      await page.getByRole('checkbox',{name:'테스트 나 선택'}).check();await bar.getByText('선택 1명 / 전체 2명').waitFor();
      await bar.getByRole('button',{name:'점수 일괄 승인'}).click();await confirmIn('점수 일괄 승인',/대상 1명, 건너뜀 0명/);
      await log.getByText(/점수 일괄 승인 결과 · 성공 1명/).waitFor();
      const card=name=>page.locator('.ojprimm-report-rows > article').filter({hasText:name});
      await card('테스트 나').getByText('점수(완료 결과) 승인').waitFor();assert(await card('테스트 가').getByText('점수 미승인').isVisible());
      await bar.getByRole('button',{name:'점수 일괄 승인'}).click();await confirmIn('점수 일괄 승인',/대상 1명, 건너뜀 1명 \(이미 승인됨 1명\)/);
      await log.getByText(/성공 1명 · 건너뜀 1명/).waitFor();
      await bar.getByRole('button',{name:'피드백 일괄 승인'}).click();await confirmIn('피드백 일괄 승인',/저장한 피드백 없음 1명/);
      await card('테스트 가').getByText('피드백 승인',{exact:true}).waitFor();assert(await card('테스트 가').getByText('비공개').isVisible(),'feedback approval does not release');
      await card('테스트 가').getByRole('button',{name:'학생 활동 보고서'}).click();let dialog=page.getByRole('dialog');
      await dialog.locator('[data-primm-report-states]').getByText(/· 피드백 승인 ·/).waitFor();
      for(const label of ['피드백','잘한 점','다음에 해볼 것','종합 의견'])assert(await dialog.getByLabel(label,{exact:true}).isVisible(),label);
      await dialog.getByLabel('종합 의견',{exact:true}).fill('<b>종합</b> 의견 문장');await dialog.getByRole('button',{name:'저장',exact:true}).click();
      await dialog.locator('[data-primm-report-states]').getByText(/점수\(완료 결과\) 승인 · 피드백 미승인/).waitFor();
      await dialog.getByRole('button',{name:'닫기'}).click();await page.reload();await page.getByRole('toolbar',{name:'일괄 처리'}).getByText(/전체 2명/).waitFor();
      await card('테스트 가').getByText('피드백 미승인').waitFor();
      await bar.getByRole('button',{name:'피드백 일괄 승인'}).click();await confirmIn('피드백 일괄 승인');await card('테스트 가').getByText('피드백 승인',{exact:true}).waitFor();
      await page.screenshot({path:path.join(output,'primm-d016-assessment-1366-light.png'),fullPage:true});
      await stepTo('보고서');await bar.getByRole('button',{name:'결과 일괄 공개'}).waitFor();
      assert(!await bar.getByRole('button',{name:'점수 일괄 승인'}).isVisible());
      await bar.getByRole('button',{name:'결과 일괄 공개'}).click();await confirmIn('결과 일괄 공개',/피드백 승인 1명은 피드백까지, 1명은 단계 완료 결과만/);
      await log.getByText(/결과 일괄 공개 결과 · 성공 2명/).waitFor();await card('테스트 나').getByText('공개됨').waitFor();
      const states=journal('states');assert(states.items.every(i=>i.result_approved&&i.released)&&states.items.find(i=>i.user_id===21).feedback_approved===false,'bulk states stay separate');
      // 1.5.1 특기사항 일괄 승인: saved 특기사항 only, cancel sends nothing, other states unchanged.
      assert(await bar.getByRole('button',{name:'특기사항 일괄 승인'}).isVisible());await card('테스트 가').getByText('특기사항 승인',{exact:true}).waitFor();assert(await card('테스트 나').getByText('특기사항 미승인').isVisible());
      let sent=bulkCalls();await bar.getByRole('button',{name:'특기사항 일괄 승인'}).click();await log.getByText(/특기사항 일괄 승인 결과 · 성공 0명 · 건너뜀 2명/).waitFor();
      assert(await log.getByText(/이미 승인됨/).isVisible()&&await log.getByText(/저장한 특기사항 없음/).isVisible());assert.equal(bulkCalls(),sent,'nothing to approve sends nothing');
      await card('테스트 가').getByRole('button',{name:'학생 활동 보고서'}).click();dialog=page.getByRole('dialog');await dialog.getByText(/^저장본 v/).waitFor();
      await dialog.getByLabel('특기사항 승인',{exact:true}).uncheck();await dialog.getByRole('button',{name:'저장',exact:true}).click();await dialog.locator('[data-primm-report-states]').getByText(/공개됨/).waitFor();
      await dialog.getByRole('button',{name:'닫기'}).click();await page.reload();await page.getByRole('toolbar',{name:'일괄 처리'}).getByText(/전체 2명/).waitFor();
      await card('테스트 가').getByText('특기사항 미승인').waitFor();const beforeNote=journal('states').items;
      await bar.getByRole('button',{name:'특기사항 일괄 승인'}).click();let noteDialog=page.getByRole('dialog',{name:'특기사항 일괄 승인'});
      assert.match(await noteDialog.innerText(),/대상 1명, 건너뜀 1명 \(저장한 특기사항 없음 1명\)/);await noteDialog.getByRole('button',{name:'취소'}).click();await noteDialog.waitFor({state:'detached'});
      assert.equal(bulkCalls(),sent,'cancel sends nothing');
      await bar.getByRole('button',{name:'특기사항 일괄 승인'}).click();await confirmIn('특기사항 일괄 승인',/점수·피드백 승인과 공개 상태는 바뀌지 않으며/);
      await log.getByText(/특기사항 일괄 승인 결과 · 성공 1명 · 건너뜀 1명/).waitFor();await card('테스트 가').getByText('특기사항 승인',{exact:true}).waitFor();assert.equal(bulkCalls(),sent+1);
      const pick=i=>({r:i.result_approved,f:i.feedback_approved,p:i.released});
      assert.deepEqual(journal('states').items.map(pick),beforeNote.map(pick),'note approval keeps other states');
      // Fallback print window when the platform has no OJP.printReports.
      await page.evaluate(()=>{const open=window.open;window.open=function(){const w=open.apply(window,arguments);if(w)w.print=()=>{window.primmPrinted=(window.primmPrinted||0)+1;};return w;};});
      const popupPromise=page.waitForEvent('popup');await bar.getByRole('button',{name:'학생별 보고서 출력'}).click();const popup=await popupPromise;
      await popup.waitForSelector('.ojp-report-sheet');assert.equal(await popup.locator('.ojp-report-sheet').count(),2);
      assert.equal(await popup.locator('.ojp-report-sheet b').count(),0,'sheet text is escaped');assert(await popup.getByText('<b>종합</b> 의견 문장').isVisible());
      assert.deepEqual(await popup.locator('.ojp-report-sheet__section h3').evaluateAll(n=>n.slice(0,4).map(x=>x.textContent)),['피드백','잘한 점','다음에 해볼 것','종합 의견']);
      await popup.emulateMedia({media:'print'});const fallbackPdf=(await popup.pdf({format:'A4'})).toString('latin1');
      assert.equal((fallbackPdf.match(/\/Type\s*\/Page[^s]/g)||[]).length,2,'fallback prints one page per student');assert.equal(await page.evaluate(()=>window.primmPrinted),1);await popup.close();
      // Platform 2.15 print root.
      await page.addScriptTag({path:path.join(platform,'resources/ui/js/oj-ui.js')});await page.evaluate(()=>{window.print=()=>{};});
      await bar.getByRole('button',{name:'학생별 보고서 출력'}).click();await page.locator('[data-ojp-print-root] .ojp-report-sheet').first().waitFor({state:'attached'});
      assert.equal(await page.locator('[data-ojp-print-root] .ojp-report-sheet').count(),2);
      await page.emulateMedia({media:'print'});const platformPdf=(await page.pdf({format:'A4'})).toString('latin1');await page.emulateMedia({media:'screen'});
      assert.equal((platformPdf.match(/\/Type\s*\/Page[^s]/g)||[]).length,2,'platform print root prints one page per student');
      await page.evaluate(()=>window.dispatchEvent(new Event('afterprint')));
      assert(await page.evaluate(()=>document.documentElement.scrollWidth<=document.documentElement.clientWidth+1),'no horizontal overflow at 1366');
      await page.screenshot({path:path.join(output,'primm-d016-report-1366-light.png'),fullPage:true});
      await page.setViewportSize({width:390,height:844});await page.evaluate(()=>document.documentElement.dataset.ojpScheme='dark');
      assert(await page.evaluate(()=>document.documentElement.scrollWidth<=document.documentElement.clientWidth+1),'no horizontal overflow at 390 teacher');
      assert(await bar.evaluate(b=>[...b.querySelectorAll('button')].filter(x=>x.offsetParent).every(x=>x.scrollWidth<=x.clientWidth+1&&x.getBoundingClientRect().right<=innerWidth)),'bulk buttons fit at 390');
      await page.screenshot({path:path.join(output,'primm-d016-report-390-dark.png')});
      // Learner: released result with approved feedback only; 특기사항 stays private.
      releasedResult=journal('released',20);assert.equal(releasedResult.feedback.summary,'<b>종합</b> 의견 문장');
      assert.equal(journal('released',21).feedback,null);
      await page.setViewportSize({width:390,height:844});await page.goto('http://primm.test/learn?activity=1');
      await page.evaluate(()=>document.documentElement.dataset.ojpScheme='dark');
      const mine=page.locator('[data-primm-teacher-result]');await mine.waitFor();
      for(const h of ['피드백','잘한 점','다음에 해볼 것','종합 의견'])assert(await mine.getByRole('heading',{name:h,exact:true}).isVisible(),h);
      assert(await mine.getByText('<b>종합</b> 의견 문장').isVisible());assert(!(await mine.innerText()).includes('교사 메모'),'observation stays teacher-only');
      assert(await page.evaluate(()=>document.documentElement.scrollWidth<=document.documentElement.clientWidth+1),'no horizontal overflow at 390');
      await mine.screenshot({path:path.join(output,'primm-d016-learner-390-dark.png')});
      assert.deepEqual(errors,[]);console.log('PASS: SQL-backed individual/group reports: preparation settings, approved inclusion, edit, save, reload and download.');
      console.log('PASS: D-016 separate score(stage completion)/feedback/release bulk actions, edit re-approval, escaped one-page-per-student print (fallback and platform), learner released result.');return;
    }
    if(process.argv.includes('--workbar')){
      activities[3].title='온도와 습도 경계에서 조건문이 선택한 출력의 근거를 설명하고 다른 입력으로 다시 확인하는 활동';
      activities[3].context_type='group';activities[3].context_id='group:7';
      await page.goto('http://primm.test/teacher');
      await page.getByRole('row').filter({hasText:activities[3].title}).getByRole('button',{name:'검토·수정·배포 관리'}).click();
      const bar=page.locator('[data-primm-header]');
      await page.getByRole('button',{name:'기준 추가',exact:true}).waitFor();
      assert(await page.locator('[name=context]').isHidden());
      assert(await bar.getByRole('button',{name:'저장',exact:true}).isVisible());
      assert(await bar.getByRole('link',{name:'PRIMM 목록',exact:true}).isVisible(),'the back link sits inside the work bar');
      assert.equal(await page.locator('.ojprimm-crumb').count(),0,'no breadcrumb above the work bar');
      assert(await page.locator('[data-primm-management]').evaluate(panel=>panel.firstElementChild.matches('form[data-primm-editor]')));
      for(const width of [1280,768,390,320]){
        await page.setViewportSize({width,height:850});
        assert(await bar.evaluate(el=>el.getBoundingClientRect().right<=innerWidth+1));
        assert(await bar.locator('h1').evaluate(el=>el.scrollWidth<=el.clientWidth+1&&el.scrollHeight<=el.clientHeight+1),'Long teacher title remains fully readable');
        const tops=await steps.getByRole('button').evaluateAll(nodes=>nodes.map(n=>n.offsetTop));
        assert.equal(tops.length,7);assert.equal(new Set(tops).size,1);
        assert(await steps.evaluate(n=>n.clientWidth<=innerWidth&&document.documentElement.scrollWidth<=innerWidth+1));
        await steps.getByRole('button',{name:'활동 설계',exact:true}).focus();await page.keyboard.press('Enter');
        await stepTo('평가 기준');
      }
      await page.getByRole('button',{name:'기준 추가',exact:true}).click();
      await page.getByRole('textbox',{name:'관찰 기준',exact:true}).fill('프로그램의 실제 출력과 예측 비교');
      await stepTo('활동 설계');await stepTo('평가 기준');
      assert.equal(await page.getByRole('textbox',{name:'관찰 기준',exact:true}).inputValue(),'프로그램의 실제 출력과 예측 비교');
      await bar.getByRole('button',{name:'저장',exact:true}).click();await page.getByRole('status').filter({hasText:'저장됨'}).waitFor();
      assert.equal(calls.filter(c=>c.endpoint.endsWith('/edit')).length,1);
      assert.deepEqual(errors,[]);console.log('PASS compact teacher workbar: four widths, focus return, scope, retained criteria and one save');return;
    }
    if(process.argv.includes('--deployment-review')){
      activities[3].context_type='group'; activities[3].context_id='group:7';
      await page.goto('http://primm.test/teacher');
      await page.addScriptTag({path:path.join(platform,'resources/ui/js/oj-ui.js')});
      await page.getByRole('row').filter({hasText:activities[3].title}).getByRole('button',{name:'검토·수정·배포 관리'}).click();
      const nav=page.locator('[data-assessment-steps]');await nav.waitFor({state:'attached'});
      assert.equal(await page.locator('[data-ojp-teacher-phases="v1"]').count(),1);
      assert.equal(await nav.getAttribute('data-ojp-teacher-phases'),'v1');
      assert.deepEqual(await nav.getByRole('button').evaluateAll(nodes=>nodes.map(n=>n.getAttribute('aria-label'))),['평가 기준','활동 설계','검토','배포','제출 현황','평가','보고서']);
      assert.equal(await nav.locator('.ojp-step-index').count(),0);
      assert(await nav.evaluate(n=>n.previousElementSibling.matches('.ojp-addon-workbench,[data-primm-header]')&&n.getBoundingClientRect().top>=n.previousElementSibling.getBoundingClientRect().bottom-1));
      await page.getByRole('button',{name:'기준 추가',exact:true}).click();
      await page.getByRole('textbox',{name:'관찰 기준',exact:true}).fill('입출력 관계 설명');
      await stepTo(/활동 설계/);
      const stage=page.locator('details').filter({has:page.locator('[name=edit_prompt_predict]')}).first();
      await stage.locator('summary').first().click();
      const criterion=stage.getByRole('checkbox',{name:'입출력 관계 설명'});
      for(const width of [1440,390]){
        await page.setViewportSize({width,height:900});
        const geometry=await criterion.evaluate(box=>{
          const label=box.labels[0],range=document.createRange();range.selectNodeContents(label.lastChild);
          const text=range.getClientRects()[0],input=box.getBoundingClientRect();
          return {width:input.width,height:input.height,gap:text.left-input.right,centerDelta:Math.abs((input.top+input.bottom-text.top-text.bottom)/2)};
        });
        assert(geometry.width>=16&&geometry.width<=18&&geometry.height>=16&&geometry.height<=18,JSON.stringify(geometry));
        assert(geometry.gap>=4&&geometry.gap<=16&&geometry.centerDelta<=3,JSON.stringify(geometry));
        await stage.getByText('입출력 관계 설명',{exact:true}).click();
        assert.equal(await criterion.isChecked(),width===1440);
        console.log('Teacher criterion',width,geometry);
      }
      await criterion.check();
      const stable=await criterion.getAttribute('value');await stepTo(/평가 기준/);
      await page.getByRole('textbox',{name:'관찰 기준',exact:true}).fill('출력 근거 설명');
      await stepTo(/활동 설계/);
      const renamed=stage.getByRole('checkbox',{name:'출력 근거 설명'});assert(await renamed.isChecked());assert.equal(await renamed.getAttribute('value'),stable);
      await stepTo(/배포/);
      const publish=page.getByRole('button',{name:'새로 배포',exact:true});
      await publish.click();await page.getByText('먼저 변경 내용을 새 버전 작업본으로 저장하세요.',{exact:true}).waitFor();
      assert.equal(await page.locator('dialog[open]').count(),0,'unsaved design never opens the deploy sheet');
      await listView();await page.getByRole('row').filter({hasText:activities[3].title}).getByRole('button',{name:'검토·수정·배포 관리'}).click();await stepTo('배포');
      const confirm=page.getByRole('dialog',{name:'배포'});
      await publish.click();await confirm.waitFor();
      assert.match(await confirm.innerText(),/내 담당 그룹/);assert.match(await confirm.innerText(),/기간/);
      assert(await confirm.evaluate(d=>d.matches('dialog.ojp-side-sheet')&&d.querySelector('.ojp-side-sheet__head h2')&&d.querySelector('.ojp-side-sheet__foot .ojp-button--primary')));
      await page.keyboard.press('Escape');await confirm.waitFor({state:'hidden'});
      assert(await publish.evaluate(b=>document.activeElement===b),'Esc closes the sheet and returns focus to the opener');
      await publish.click();await confirm.getByRole('button',{name:'취소'}).click();await confirm.waitFor({state:'hidden'});
      assert.equal(calls.filter(c=>c.endpoint.endsWith('/publish')).length,0);
      await publish.click();await confirm.getByRole('checkbox',{name:/내 담당 그룹/}).check();await confirm.getByRole('button',{name:'배포',exact:true}).click();
      await page.getByText('활동을 배포했습니다.',{exact:true}).waitFor();
      assert.equal(calls.filter(c=>c.endpoint.endsWith('/publish')).length,1);assert.deepEqual(errors,[]);
      console.log('PASS PRIMM workflow ordinals, current group, cancelled and confirmed manual distribution');return;
    }
    if(process.argv.includes('--chat-route-only')){
      activities[0].status='active';
      await page.goto('http://primm.test/student');
      await page.addScriptTag({path:path.join(platform,'resources/ui/js/oj-ui.js')});
      await page.evaluate(()=>document.addEventListener('ojp:chat-context-changed',()=>{
        if(document.querySelector('[data-ojp-chat-context]')) window.primmConnectedUrl=location.href;
      }));
      assert.deepEqual(await page.getByRole('group',{name:'활동 구분'}).getByRole('button').allInnerTexts(),['할 일 4','제출함 0','결과 0','전체 4']);
      await page.getByRole('listitem').filter({hasText:activities[0].title}).getByRole('link',{name:'시작하기'}).click();
      await page.waitForSelector('[data-primm-stage=predict]');
      assert.equal(await page.evaluate(()=>window.primmConnectedUrl),'http://primm.test/student?activity=1');
      assert.equal(await page.locator('[data-ojp-chat-context]').count(),1);
      await page.getByRole('button',{name:'활동 목록',exact:true}).click();
      await page.getByRole('link',{name:'시작하기'}).first().waitFor();
      assert.equal(page.url(),'http://primm.test/student');
      assert.equal(await page.locator('[data-ojp-chat-context]').count(),0);
      assert.deepEqual(errors,[]);
      console.log('PRIMM list -> activity -> list: actual SDK route ownership and disconnection passed.');return;
    }
    if(process.argv.includes('--bfcache-only')){
      attempts[2]={...emptyAttempt(),current_stage:'make',completed_stages:['predict','run','investigate','modify']};
      await page.goto('http://primm.test/student?activity=2');await page.waitForSelector('[data-primm-make-submission]');await page.evaluate(()=>{window.open=()=>null;});
      await bfcacheReturn(2);
      assert.equal(errors.length,0,errors.join('\n'));console.log('PRIMM actual Chrome BFCache: same-tab native fallback, persisted DOM/response/draft, pageshow watch resume and live manual controls passed.');return;
    }
    await page.goto('http://primm.test/student?activity=1');await page.waitForSelector('[data-primm-stage=predict]');
    assert(!await page.getByText('6',{exact:true}).count(),'predict must not reveal expected output');
    await response('6이 출력될 것 같습니다. 반복하면서 더합니다.');
    await page.getByRole('button',{name:'지금 저장',exact:true}).click();await page.waitForFunction(()=>document.querySelector('[data-primm-status]').textContent.includes('저장되었습니다'));
    await page.reload();await page.waitForSelector('[data-primm-stage=predict]');assert.equal(await page.locator('[name=stage_response]').inputValue(),'6이 출력될 것 같습니다. 반복하면서 더합니다.');
    await next('run');assert.equal(await page.getByRole('button',{name:'검증된 예제 결과 확인'}).count(),1);
    assert.equal(await page.getByRole('link',{name:'코드 실습실 열기'}).count(),0,'optional Code Lab must not create a broken dependency link');
    await page.getByRole('button',{name:'검증된 예제 결과 확인'}).click();assert(await page.locator('.ojprimm-stage pre').last().textContent().then(t=>t.includes('6')));
    await response('실행 기록은 6이고 예측과 같습니다.');await next('investigate');await response('total은 반복할 때마다 증가합니다.');await next('modify');
    await page.waitForSelector('[data-primm-ordering]');assert.equal(await page.locator('[data-primm-ordering] li').count(),5);
    assert((await page.locator('[data-primm-ordering]').boundingBox()).height<=217,'five single-line pieces remain compact on desktop');
    const compactCode=await page.locator('[data-primm-ordering] pre').first().evaluate(item=>({margin:getComputedStyle(item).margin,padding:getComputedStyle(item).padding,text:item.textContent}));
    assert.equal(compactCode.margin,'0px');assert.equal(compactCode.padding,'0px');assert(!compactCode.text.endsWith('\n'),'display removes only terminal code newline');
    const original=await page.locator('[data-primm-ordering] li').evaluateAll(items=>items.map(i=>i.dataset.blockId));
    await page.locator('[data-primm-ordering] li').first().getByRole('button',{name:'아래로'}).click();
    assert.notDeepEqual(await page.locator('[data-primm-ordering] li').evaluateAll(items=>items.map(i=>i.dataset.blockId)),original);
    await page.getByRole('button',{name:'배열·빈칸 코드 복원 확인'}).click();await page.waitForSelector('[data-primm-restored-code]');
    assert((await page.locator('[data-primm-judge-status]').textContent()).includes('정답 제출 미확인'));
    await response('변수 대입 순서를 바꾸어 확인했습니다.');await page.getByRole('button',{name:'지금 저장',exact:true}).click();await page.waitForTimeout(200);
    const restored=await page.locator('[data-primm-ordering] li').evaluateAll(items=>items.map(i=>i.dataset.blockId));
    await page.reload();await page.waitForSelector('[data-primm-ordering]');assert.deepEqual(await page.locator('[data-primm-ordering] li').evaluateAll(items=>items.map(i=>i.dataset.blockId)),restored);
    await page.screenshot({path:path.join(output,'ordering-desktop.png'),fullPage:true});
    await page.setViewportSize({width:390,height:844});assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false);
    assert((await page.locator('[data-primm-ordering]').boundingBox()).height<=237,'five single-line pieces remain compact on mobile');
    await page.locator('[data-primm-ordering]').scrollIntoViewIfNeeded();
    const touchBefore=await page.locator('[data-primm-ordering] li').evaluateAll(items=>items.map(item=>item.dataset.blockId));
    const fromHandle=await page.locator('.ojprimm-piece-handle').first().boundingBox(),toPiece=await page.locator('[data-primm-ordering] li').last().boundingBox();
    const touchSession=await context.newCDPSession(page),touchX=fromHandle.x+fromHandle.width/2,touchY=fromHandle.y+fromHandle.height/2;
    await touchSession.send('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[{x:touchX,y:touchY}]});
    for(let step=1;step<=6;step++)await touchSession.send('Input.dispatchTouchEvent',{type:'touchMove',touchPoints:[{x:touchX,y:touchY+(toPiece.y+toPiece.height-6-touchY)*step/6}]});
    await touchSession.send('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});
    assert.notDeepEqual(await page.locator('[data-primm-ordering] li').evaluateAll(items=>items.map(item=>item.dataset.blockId)),touchBefore,'touch handle drag reorders code pieces');
    await touchSession.detach();
    await page.screenshot({path:path.join(output,'ordering-mobile.png'),fullPage:true});
    await next('make');assert.equal(await page.locator('[name=submission_id]').count(),0,'Make no longer asks learners to discover a submission number');
    assert.equal(calls.filter(call=>call.endpoint==='/activities/1/submission-check').length,0,'entering Make never auto-links an old AC');
    const finalDraft='if True:\n    print("한글 😀 </script><img src=x onerror=window.nativeInjected=1>")\n';
    progressDelay=600;await response('여러 입력을 시험해서 해결했습니다.');
    const savingBeforeLaunch=page.waitForRequest(request=>request.url().endsWith('/activities/1/progress'));
    await page.locator('[name=draft_code]').fill('print("earlier autosave")');await savingBeforeLaunch;
    await page.locator('[name=draft_code]').fill(finalDraft);
    const launchCallsBefore=calls.filter(call=>call.endpoint==='/activities/1/submission-launch').length;
    await page.evaluate(()=>{const open=window.open;window.open=function(){const w=open.apply(window,arguments);if(w)w.print=()=>{window.primmPrinted=(window.primmPrinted||0)+1;};return w;};});
      const popupPromise=page.waitForEvent('popup');await page.getByRole('button',{name:'채점 화면에서 제출하기',exact:true}).click();const nativeTab=await popupPromise;
    assert(await page.locator('[name=draft_code]').isDisabled(),'preparing a handoff freezes the exact current code while prior autosave finishes');
    assert(await page.getByRole('button',{name:'학습 과정 마치기',exact:true}).isDisabled());assert(await page.getByRole('button',{name:'활동 목록',exact:true}).isDisabled());
    await nativeTab.waitForURL(/\/submit\/100\?class_id=7&draft=/);assert.equal(await nativeTab.evaluate(()=>window.opener),null,'the pre-opened native tab has no opener');
    progressDelay=0;assert(await page.locator('[name=draft_code]').isEnabled(),'preparation restores editing controls');
    const watchCall=calls.findLast(call=>call.endpoint==='/activities/1/submission-launch');assert.deepEqual(Object.keys(watchCall.body),['expected_version']);
    assert.equal(calls.filter(call=>call.endpoint==='/activities/1/submission-launch').length,launchCallsBefore+1,'one click prepares exactly one native handoff');
    assert.equal(attempts[1].draft_code,finalDraft,'the current draft is saved before establishing the watch baseline');
    assert.equal(calls.findLast(call=>call.endpoint==='/activities/1/progress').body.draft_code,finalDraft);
    assert.equal(await nativeTab.locator('[name=source]').inputValue(),finalDraft,'Unicode, HTML-like text, indentation and final newline reach the native editor exactly');
    assert.equal(await nativeTab.locator('[name=language]').inputValue(),'python');assert.equal(await nativeTab.evaluate(()=>window.nativeInjected),undefined);
    assert(!nativeTab.url().includes('print')&&!nativeTab.url().includes(encodeURIComponent('한글')),'code never appears in the native URL');
    assert.equal(await nativeTab.evaluate(()=>window.nativeSubmitCount),0,'opening a prepared native editor never submits code');
    await nativeTab.getByRole('button',{name:'직접 제출',exact:true}).click();assert.equal(await nativeTab.evaluate(()=>window.nativeSubmitCount),1,'the final native submit remains the learner’s explicit action');
    assert(await page.getByRole('button',{name:'채점 화면에서 제출하기',exact:true}).isEnabled(),'an unlinked watch permits explicit preparation again without resetting its baseline');
    assert.equal(await page.getByText('맞았습니다',{exact:true}).count(),0,'an existing AC before the watch baseline is not linked');
    submissionRecords[1]=[copy(oldSubmission),{...copy(oldSubmission),id:502,result_code:2,processing:true,label:'컴파일 중',draft_matches:true,detail_url:'/submissions/502?class_id=7'}];
    await nativeTab.close();await page.bringToFront();await page.evaluate(()=>window.dispatchEvent(new Event('focus')));await page.getByText('채점 중입니다. 결과가 나오면 확인합니다.',{exact:true}).waitFor();
    assert.equal(attempts[1].submission_id,502);assert.equal(calls.findLast(call=>call.endpoint==='/activities/1/submission-check').body.mode,'watch');
    const periodicChecks=calls.filter(call=>call.endpoint==='/activities/1/submission-check').length;await page.waitForTimeout(4200);assert.equal(calls.filter(call=>call.endpoint==='/activities/1/submission-check').length,periodicChecks+1,'visible pending results poll once per interval without overlap');
    submissionDelay=600;submissionRecords[1][1]={...submissionRecords[1][1],result_code:4,processing:false,label:'맞았습니다',draft_matches:false};
    const concurrentChecks=calls.filter(call=>call.endpoint==='/activities/1/submission-check').length;
    await page.evaluate(()=>{window.primmMakeCode=document.querySelector('[name=draft_code]');for(let index=0;index<4;index++)window.dispatchEvent(new Event('focus'));});await page.waitForTimeout(80);
    await page.locator('[name=draft_code]').fill('print("typing while polling")');await response('결과를 기다리는 동안 작성한 성찰');
    await page.locator('[name=draft_code]').evaluate(input=>{input.focus();input.setSelectionRange(4,4);});
    await page.getByText('맞았습니다',{exact:true}).waitFor();
    assert.equal(calls.findLast(call=>call.endpoint==='/activities/1/submission-check').body.mode,'linked','once linked, polling remains fixed to that ID');
    assert.equal(calls.filter(call=>call.endpoint==='/activities/1/submission-check').length,concurrentChecks+1,'repeated return/focus events share one in-flight request');
    assert(await page.evaluate(()=>window.primmMakeCode===document.querySelector('[name=draft_code]')),'polling keeps the editor DOM');
    assert.equal(await page.locator('[name=draft_code]').inputValue(),'print("typing while polling")');assert.equal(await page.locator('[name=stage_response]').inputValue(),'결과를 기다리는 동안 작성한 성찰');
    assert.equal(await page.locator('[name=draft_code]').evaluate(input=>input.selectionStart),4,'polling preserves the editing cursor');
    assert((await page.locator('[data-primm-make-submission]').textContent()).includes('현재 초안'),'polling reports a changed or differing current draft without replacing it');
    submissionDelay=0;await page.getByRole('button',{name:'지금 저장',exact:true}).click();await page.waitForTimeout(100);
    submissionRecords[1][1].draft_matches=false;await page.getByRole('button',{name:'채점 결과 다시 확인',exact:true}).click();await page.getByText('현재 초안과 다른 코드의 제출 결과입니다.',{exact:true}).waitFor();
    submissionRecords[1][1].draft_matches=null;await page.getByRole('button',{name:'채점 결과 다시 확인',exact:true}).click();await page.getByText('제출 원문을 확인할 수 없어 현재 초안과 비교할 수 없습니다.',{exact:true}).waitFor();
    assert.equal(await page.getByRole('link',{name:'OJ에서 제출 결과 보기'}).getAttribute('href'),'http://primm.test/submissions/502?class_id=7');
    const completedChecks=calls.filter(call=>call.endpoint==='/activities/1/submission-check').length;await page.waitForTimeout(4200);assert.equal(calls.filter(call=>call.endpoint==='/activities/1/submission-check').length,completedChecks,'final judgements stop the timer');
    submissionRecords[1][1].result_code=6;await page.getByRole('button',{name:'채점 결과 다시 확인',exact:true}).click();await page.getByText('오답입니다',{exact:true}).waitFor();assert((await page.locator('[data-primm-judge-status]').textContent()).includes('정답 제출 미확인'));
    submissionRecords[1][1].result_code=11;await page.getByRole('button',{name:'채점 결과 다시 확인',exact:true}).click();await page.getByText('컴파일 오류가 있습니다',{exact:true}).waitFor();
    submissionRecords[1][1].result_code=4;await page.getByRole('button',{name:'채점 결과 다시 확인',exact:true}).click();await page.getByText('맞았습니다',{exact:true}).waitFor();
    await page.screenshot({path:path.join(output,'make-submission-mobile.png'),fullPage:true});
    await page.getByRole('button',{name:'학습 과정 마치기'}).click();
    await page.waitForFunction(()=>document.body.textContent.includes('학습 과정을 마쳤습니다.'));
    assert((await page.locator('[data-primm-judge-status]').textContent()).includes('정답 제출을 확인'),'actual own AC survives separate process completion');
    await page.getByRole('button',{name:'5 · 제작',exact:true}).click();await page.waitForFunction(()=>document.body.textContent.includes('완료한 단계를 읽고 있습니다'));
    assert(await page.getByRole('button',{name:'채점 화면에서 제출하기',exact:true}).isDisabled(),'completed-stage review cannot launch submission watch');
    attempts[2]={...emptyAttempt(),current_stage:'make',completed_stages:['predict','run','investigate','modify']};
    await page.goto('http://primm.test/student?activity=2');await page.waitForSelector('[data-primm-make-submission]');
    assert.equal(await page.getByText('맞았습니다',{exact:true}).count(),0);assert.equal(calls.filter(call=>call.endpoint==='/activities/2/submission-check').length,0);
    await page.getByRole('button',{name:'이전 내 제출 결과 사용',exact:true}).click();await page.getByText('맞았습니다',{exact:true}).waitFor();assert.equal(calls.findLast(call=>call.endpoint==='/activities/2/submission-check').body.mode,'latest');
    makeStates[2].status='unavailable';await page.reload();await page.getByText('저장된 결과가 있다면 마지막 확인 기록입니다.',{exact:false}).waitFor();assert(await page.getByRole('button',{name:'채점 화면에서 제출하기',exact:true}).isEnabled(),'lookup policy failures preserve a safe native submission path');
    await page.locator('[name=draft_code]').fill('print("fallback")');await page.evaluate(()=>{window.open=()=>null;});await page.getByRole('button',{name:'채점 화면에서 제출하기',exact:true}).click();await page.getByRole('link',{name:'채점 화면 새 탭으로 열기',exact:true}).waitFor();
    assert.match(await page.getByRole('link',{name:'채점 화면 새 탭으로 열기',exact:true}).getAttribute('href'),/^http:\/\/primm\.test\/submit\/100\?class_id=7&draft=opaque-ticket-/);
    assert.equal(await page.getByRole('link',{name:'이 탭에서 채점 화면 열기',exact:true}).getAttribute('target'),null,'blocked popups have a deliberate same-tab fallback');
    const fallbackPopup=page.waitForEvent('popup');await page.getByRole('link',{name:'채점 화면 새 탭으로 열기',exact:true}).click();const fallbackTab=await fallbackPopup;await fallbackTab.waitForURL(/\/submit\/100\?class_id=7&draft=/);
    assert.equal(await fallbackTab.locator('[name=source]').inputValue(),'print("fallback")');assert.equal(await fallbackTab.evaluate(()=>window.nativeSubmitCount),0);
    await fallbackTab.reload();assert.equal(await fallbackTab.locator('[name=source]').inputValue(),'print("fallback")','owner-bound short-lived handoffs support native refresh');await fallbackTab.close();
    await response('대체 링크 준비 뒤 응답 변경');assert.equal(await page.getByRole('link',{name:'채점 화면 새 탭으로 열기',exact:true}).count(),0,'dirty changes discard the old prepared fallback URL');
    const unchangedBaseline=makeStates[2].baseline;launchTtl=3;await page.getByRole('button',{name:'채점 화면에서 제출하기',exact:true}).click();await page.getByRole('link',{name:'채점 화면 새 탭으로 열기',exact:true}).waitFor();await page.waitForTimeout(3200);
    assert.equal(await page.getByRole('link',{name:'채점 화면 새 탭으로 열기',exact:true}).count(),0,'expired fallback URLs are removed without a server request');
    assert.equal(makeStates[2].baseline,unchangedBaseline,'explicit draft re-preparation keeps the active watch baseline');launchTtl=300;
    await bfcacheReturn(2);
    const crlfDraft='if True:\r\n    print("CRLF 한글 </script>")\r\n';
    makeStates[2]={status:'idle',watch:{active:false,started_at:null},submission:null,recent:null};attempts[2]={...attempts[2],draft_code:crlfDraft,submission_id:null};
    await page.reload();await page.waitForSelector('[data-primm-make-submission]');const crlfPopup=page.waitForEvent('popup');await page.getByRole('button',{name:'채점 화면에서 제출하기',exact:true}).click();const crlfTab=await crlfPopup;await crlfTab.waitForURL(/\/submit\/100\?class_id=7&draft=/);
    assert.equal(handoffs[new URL(crlfTab.url()).searchParams.get('draft')].source,crlfDraft,'server handoff keeps CRLF bytes before browser textarea newline normalization');
    assert.equal(await crlfTab.locator('[name=source]').inputValue(),crlfDraft.replace(/\r\n/g,'\n'));await crlfTab.close();
    makeStates[2]={status:'idle',watch:{active:false,started_at:null},submission:null,recent:null};attempts[2]={...attempts[2],draft_code:'',submission_id:null};
    await page.reload();await page.waitForSelector('[data-primm-make-submission]');const emptyPopup=page.waitForEvent('popup');await page.getByRole('button',{name:'채점 화면에서 제출하기',exact:true}).click();const emptyTab=await emptyPopup;
    await page.waitForFunction(()=>document.querySelector('[data-primm-status]').textContent.includes('초안을 먼저'));await page.waitForTimeout(100);assert(emptyTab.isClosed(),'empty code preparation closes the blank tab');assert.equal(makeStates[2].watch.active,false);
    await page.locator('[name=draft_code]').fill('print("safe code")');unsafeLaunch=true;const unsafePopup=page.waitForEvent('popup');await page.getByRole('button',{name:'채점 화면에서 제출하기',exact:true}).click();const unsafeTab=await unsafePopup;
    await page.waitForFunction(()=>document.querySelector('[data-primm-status]').textContent.includes('현재 수업과 문제 상태'));await page.waitForTimeout(100);assert(unsafeTab.isClosed(),'cross-origin returned handoff URLs are rejected');unsafeLaunch=false;
    makeStates[2]={status:'idle',watch:{active:false,started_at:null},submission:null,recent:null};attempts[2].submission_id=null;attempts[2].is_accepted=false;watchFailure=403;
    await page.reload();await page.waitForSelector('[data-primm-make-submission]');const failedPopupPromise=page.waitForEvent('popup');await page.getByRole('button',{name:'채점 화면에서 제출하기',exact:true}).click();const failedPopup=await failedPopupPromise;
    await page.waitForFunction(()=>document.querySelector('[data-primm-status]').textContent.includes('준비하지 못했습니다'));await page.waitForTimeout(100);assert(failedPopup.isClosed(),'failed preparation closes the temporary blank tab');watchFailure=0;
    makeStates[2]={status:'watching',watch:{active:true,started_at:new Date(Date.now()-13*60*1000).toISOString()},submission:null,recent:null,baseline:501};
    await page.reload();await page.waitForSelector('[data-primm-make-submission]');await page.getByText('자동 확인을 멈췄습니다.',{exact:false}).waitFor();const expiredChecks=calls.filter(call=>call.endpoint==='/activities/2/submission-check').length;await page.waitForTimeout(4200);assert.equal(calls.filter(call=>call.endpoint==='/activities/2/submission-check').length,expiredChecks,'an expired watch does not poll indefinitely');
    assert(await page.getByRole('button',{name:'채점 화면에서 제출하기',exact:true}).isEnabled(),'an expired unlinked watch permits a deliberate new submission attempt');
    makeStates[2]={status:'watching',watch:{active:true,started_at:new Date().toISOString()},submission:null,recent:null,baseline:501};submissionRecords[2]=[copy(oldSubmission),{...copy(oldSubmission),id:503,result_code:2,processing:true,detail_url:'/submissions/503?class_id=7'}];
    await page.reload();await page.waitForSelector('[data-primm-make-submission]');await page.evaluate(()=>window.dispatchEvent(new Event('focus')));await page.getByText('채점 중입니다. 결과가 나오면 확인합니다.',{exact:true}).waitFor();assert.equal(attempts[2].submission_id,503,'refresh restores a server-owned active watch');
    submissionFailure=403;await page.evaluate(()=>window.dispatchEvent(new Event('focus')));await page.waitForFunction(()=>document.querySelector('[data-primm-status]').textContent.includes('조회 권한이 없습니다'));const forbiddenChecks=calls.filter(call=>call.endpoint==='/activities/2/submission-check').length;await page.waitForTimeout(4200);assert.equal(calls.filter(call=>call.endpoint==='/activities/2/submission-check').length,forbiddenChecks,'permission failures stop polling');submissionFailure=0;
    disabledMake=true;await page.reload();await page.waitForSelector('[data-primm-make-submission]');assert(await page.getByRole('button',{name:'채점 화면에서 제출하기',exact:true}).isDisabled());disabledMake=false;
    await page.reload();await page.waitForSelector('[data-primm-make-submission]');attempts[2].version++;await response('POLL_CONFLICT_DRAFT');await page.evaluate(()=>window.dispatchEvent(new Event('focus')));await page.waitForFunction(()=>document.querySelector('[data-primm-status]').textContent.includes('내 초안을 별도로 보관'));
    assert.equal(await page.locator('[name=stage_response]').inputValue(),'POLL_CONFLICT_DRAFT','a stale poll/save version preserves the current response');await page.getByRole('button',{name:'서버 기록 다시 불러오기',exact:true}).click();await page.waitForSelector('[data-primm-conflict]');assert((await page.locator('[name=local_response_0]').inputValue()).includes('POLL_CONFLICT_DRAFT'));
    delete makeStates[2];delete submissionRecords[2];
    if(process.argv.includes('--make-only')){assert.equal(errors.length,0,errors.join('\n'));console.log('PRIMM Make Chrome fixture passed: latest saved Unicode/CRLF draft and language prefill, manual-only native submit, safe popup/blocked fallback, stale/expired re-preparation, BFCache return, baseline/fixed-ID polling, draft/cursor preservation and forbidden/conflict recovery.');return;}
    attempts[2]={...emptyAttempt(),current_stage:'modify',completed_stages:['predict','run','investigate']};
    await page.goto('http://primm.test/student?activity=2');await page.waitForSelector('[data-primm-completion]');
    await page.locator('[data-blank-id=value]').fill('70');await page.locator('[data-blank-id=__proto__]').fill('"안내"');await response('기준보다 큰 점수로 바꾸었습니다.');await page.getByRole('button',{name:'배열·빈칸 코드 복원 확인'}).click();await page.waitForSelector('[data-primm-restored-code]');
    assert((await page.locator('[data-primm-restored-code]').textContent()).includes('score = 70'));
    const specialAnswer=calls.findLast(call=>call.endpoint==='/activities/2/support/assemble').body.answers;
    assert(Object.prototype.hasOwnProperty.call(specialAnswer,'__proto__'),'valid prototype-named blank IDs must survive JSON submission');
    assert.equal(specialAnswer.__proto__,'"안내"');
    await page.getByRole('button',{name:'지금 저장',exact:true}).click();await page.waitForTimeout(200);await page.reload();await page.waitForSelector('[data-blank-id=value]');assert.equal(await page.locator('[data-blank-id=value]').inputValue(),'70');
    assert.equal(await page.locator('[data-blank-id=__proto__]').inputValue(),'"안내"','prototype-named blank draft must restore after reconnect');
    await page.screenshot({path:path.join(output,'completion-mobile.png'),fullPage:true});
    await page.goto('http://primm.test/student?activity=3');await page.waitForSelector('[data-primm-stage=predict]');assert(await page.getByRole('button',{name:'저장하고 다음 단계',exact:true}).isDisabled());assert(await page.getByText('코드를 읽을 도입 자료가 아직 준비되지 않았습니다.',{exact:false}).count());
    emptyList=true;await page.goto('http://primm.test/student');await page.getByRole('heading',{name:'참여할 PRIMM 활동이 없습니다.'}).waitFor();emptyList=false;
    await page.goto('http://primm.test/student?activity=4');await page.waitForSelector('[data-primm-stage=predict]');
    assert.equal(await page.locator('.ojprimm-stage img').count(),0,'generated prompts must be rendered as text');assert.equal(await page.evaluate(()=>window.primmInjected),undefined);
    assert.equal(await page.getByRole('button',{name:'AI 예상 출력 확인'}).count(),0,'AI output stays hidden during Predict');
    await response('변수에 저장한 2가 출력됩니다.');await next('run');
    await page.getByRole('button',{name:'AI 예상 출력 확인'}).click();assert(await page.getByText('실제 실행으로 검증되지 않았습니다.',{exact:false}).count());
    await response('직접 실행 결과와 비교했습니다.');await next('investigate');await response('대입한 값을 출력합니다.');await next('modify');
    assert.equal(await page.locator('[name=draft_code]').inputValue(),'value = 2\nprint(value)');
    await page.getByText('확인할 예제 · AI 예상 출력',{exact:true}).click();assert(await page.getByText('값을 3으로 바꾸세요.',{exact:true}).count());
    assert(await page.getByText('아래 예상 출력은 AI가 생성했으며 실제 실행으로 검증되지 않았습니다.',{exact:true}).count());
    await page.screenshot({path:path.join(output,'generated-student-mobile.png'),fullPage:true});
    verifiedLesson=true;practiceRequired=true;attempts[4]={...emptyAttempt()};
    await page.goto('http://primm.test/student?activity=4');await page.waitForSelector('[data-primm-stage=predict]');
    const exampleStatus=await page.locator('[data-primm-example-verification=verified]').textContent();
    assert(exampleStatus.includes('OJ 자동 검증 완료')&&exampleStatus.includes('2개')&&exampleStatus.includes('2026-10-24 15:00:00 UTC'));
    assert.equal(await page.getByText('DO_NOT_RENDER_PRIVATE_STDOUT',{exact:false}).count(),0,'verification metadata must not render execution details');
    assert.equal(await page.getByRole('button',{name:'OJ 검증 출력 확인'}).count(),0,'verified output also stays hidden during Predict');
    assert.equal(await page.getByText('2',{exact:true}).count(),0);
    await response('2가 출력될 것으로 예상합니다.');await next('run');
    assert.equal(await page.getByRole('button',{name:'AI 예상 출력 확인'}).count(),0);
    await page.getByRole('button',{name:'OJ 검증 출력 확인'}).click();assert(await page.getByText('2',{exact:true}).isVisible());
    await response('OJ에서 확인한 출력과 예측이 같습니다.');await next('investigate');await response('저장한 값이 출력됩니다.');await next('modify');
    assert.equal(await page.evaluate(()=>document.activeElement?.tagName),'H3','stage advance focuses its heading');
    await page.getByText('확인할 예제 · OJ 검증 완료',{exact:true}).click();
    assert(await page.getByText('수정 활동의 기준 코드를 기존 OJ에서 실행하여 아래 예상 출력과 일치하는지 확인했습니다. 내 수정 코드의 정답 판정은 별도로 확인해야 합니다.',{exact:true}).count());
    assert((await page.locator('[data-primm-judge-status]').textContent()).includes('정답 제출 미확인'),'validated reference code never implies learner AC');
    assert(await page.getByRole('button',{name:'저장하고 다음 단계',exact:true}).isDisabled(),'new lesson Modify waits for a passing execution of the current code');
    await page.getByRole('button',{name:'수정 코드 실행·확인',exact:true}).click();await page.getByText('수정 사례와 다른 결과가 있습니다. 오류와 출력 결과를 살펴보세요.',{exact:true}).waitFor();
    await page.locator('[name=draft_code]').fill('value = 3\nprint(value)');await page.getByRole('button',{name:'수정 코드 실행·확인',exact:true}).click();await page.getByText('모든 수정 사례를 통과했습니다. 제작 문제의 공식 정답 판정과 별개입니다.',{exact:true}).waitFor();
    assert(await page.getByRole('button',{name:'저장하고 다음 단계',exact:true}).isEnabled());await page.locator('[name=draft_code]').fill('value = 4\nprint(value)');assert(await page.getByRole('button',{name:'저장하고 다음 단계',exact:true}).isDisabled(),'editing invalidates the current-code gate');await page.locator('[name=draft_code]').fill('value = 3\nprint(value)');
    assert((await page.locator('[data-primm-judge-status]').textContent()).includes('정답 제출 미확인'),'practice pass never claims Make AC');
    await page.getByRole('button',{name:'지금 저장',exact:true}).click();await page.waitForFunction(()=>document.querySelector('[data-primm-status]').textContent.includes('저장되었습니다'));
    const reviewSaves=calls.filter(call=>call.endpoint==='/activities/4/progress').length;
    await page.getByRole('button',{name:'1 · 예측',exact:true}).click();await page.waitForSelector('[data-primm-stage=predict]');
    assert(await page.locator('[name=stage_response]').evaluate(input=>input.readOnly));assert.equal(await page.getByRole('button',{name:'OJ 검증 출력 확인'}).count(),0,'read-only Predict preserves hidden expected output');
    await page.getByRole('button',{name:'현재 학습 단계로 돌아가기',exact:true}).click();await page.waitForSelector('[data-primm-stage=modify]');assert.equal(calls.filter(call=>call.endpoint==='/activities/4/progress').length,reviewSaves,'completed-stage review never writes progress');
    await page.screenshot({path:path.join(output,'verified-student-mobile.png'),fullPage:true});
    await page.goto('http://primm.test/student?activity=3');await page.waitForSelector('[data-primm-stage=predict]');
    await response('LOCAL_CONFLICT_RESPONSE');attempts[3]={...emptyAttempt(),version:1,responses:{predict:'SERVER_NEW_RESPONSE'}};
    await page.getByRole('button',{name:'지금 저장',exact:true}).click();await page.waitForFunction(()=>document.querySelector('[data-primm-status]').textContent.includes('내 초안을 별도로 보관'));
    await page.reload();await page.waitForSelector('[data-primm-conflict]');assert.equal(await page.locator('[name=server_response]').inputValue(),'SERVER_NEW_RESPONSE');assert.equal(await page.locator('[name=local_response_0]').inputValue(),'LOCAL_CONFLICT_RESPONSE');
    await page.getByRole('button',{name:'이 초안으로 이어쓰기',exact:true}).click();assert.equal(await page.locator('[name=stage_response]').inputValue(),'LOCAL_CONFLICT_RESPONSE');
    assert.equal(await page.evaluate(()=>JSON.parse(sessionStorage.getItem('oj_primm_19_3_conflicts')).length),1,'explicit restore keeps protected copy until explicit cleanup');
    await page.screenshot({path:path.join(output,'conflict-recovery-mobile.png'),fullPage:true});
    const previewProgressBefore=calls.filter(call=>call.endpoint==='/activities/4/progress').length;
    const previewSupportBefore=calls.filter(call=>call.endpoint==='/activities/4/support').length;
    readOnlyPreview=true;await page.goto('http://primm.test/student?activity=4');await page.waitForSelector('[data-primm-stage=predict]');
    assert.equal(await page.locator('.ojprimm-step-preview').count(),5,'teacher preview offers all five stages');
    await page.getByRole('button',{name:'4 · 수정',exact:true}).click();await page.waitForSelector('[data-primm-stage=modify]');
    assert(await page.getByText('값을 3으로 바꾸세요.',{exact:true}).count());assert(await page.getByText('교사용 수정 활동 전체 코드',{exact:true}).count());
    assert((await page.locator('.ojprimm-stage pre').first().textContent()).includes('value = 2'));
    await page.getByRole('button',{name:'5 · 제작',exact:true}).click();await page.waitForSelector('[data-primm-stage=make]');
    assert(await page.getByText('제작한 프로그램을 어떤 입력으로 확인하나요?',{exact:true}).count());
    await page.getByRole('button',{name:'2 · 실행 비교',exact:true}).click();await page.waitForSelector('[data-primm-stage=run]');
    assert(await page.locator('.ojprimm-stage pre').last().isVisible(),'teacher can inspect expected output without a disabled reveal button');
    assert.equal(calls.filter(call=>call.endpoint==='/activities/4/progress').length,previewProgressBefore,'teacher stage preview never saves learner progress');
    assert.equal(calls.filter(call=>call.endpoint==='/activities/4/support').length,previewSupportBefore,'teacher preview shows server-projected source without student support API calls');
    activities[3].generation_kind='template';
    await page.reload();await page.waitForSelector('[data-primm-stage=predict]');
    assert.equal(await page.getByText('기본 예제를 바탕으로 준비한 도입 자료입니다.',{exact:true}).count(),1,'OJ-verified templates retain their basic-example origin label');
    assert.equal(await page.getByText('목표 문제의 개념을 연습하는 AI 생성 도입 예제입니다.',{exact:true}).count(),0,'OJ verification never turns a template into an AI-generated example');
    assert.equal(await page.locator('[data-primm-example-verification=verified]').count(),1,'template origin does not hide independent OJ execution proof');
    await page.getByRole('button',{name:'2 · 실행 비교',exact:true}).click();await page.waitForSelector('[data-primm-stage=run]');
    assert.equal(await page.getByText('기존 OJ가 예제 코드를 실행하여 예상 출력과 일치하는지 확인했습니다. 저장한 예측과 비교하세요.',{exact:true}).count(),1);
    verifiedLesson=false;await page.reload();await page.waitForSelector('[data-primm-stage=predict]');
    assert.equal(await page.getByText('OJ 자동 실행 검증 전인 기본 예제 기반 수업 자료입니다.',{exact:true}).count(),1,'legacy AI-worded verification notes must not relabel an unverified template');
    assert.equal(await page.getByText('AI 예상 출력은 실제 실행으로 검증되지 않았습니다.',{exact:true}).count(),0);
    await page.getByRole('button',{name:'2 · 실행 비교',exact:true}).click();await page.waitForSelector('[data-primm-stage=run]');
    assert.equal(await page.getByText('기본 예제의 예상 출력입니다. 실제 실행으로 검증되지 않았습니다. 실행 환경에서 직접 확인하고 예측과 비교하세요.',{exact:true}).count(),1);
    await page.getByRole('button',{name:'4 · 수정',exact:true}).click();await page.waitForSelector('[data-primm-stage=modify]');
    await page.getByText('확인할 예제 · 예상 출력',{exact:true}).click();
    assert.equal(await page.getByText('아래 예상 출력은 기본 예제의 예상 결과이며 실제 실행으로 검증되지 않았습니다.',{exact:true}).count(),1);
    assert.equal(await page.getByText('아래 예상 출력은 AI가 생성했으며 실제 실행으로 검증되지 않았습니다.',{exact:true}).count(),0);
    activities[3].generation_kind='ai';verifiedLesson=true;await page.reload();await page.waitForSelector('[data-primm-stage=predict]');
    assert.equal(await page.getByText('목표 문제의 개념을 연습하는 AI 생성 도입 예제입니다.',{exact:true}).count(),1,'an explicit complete-AI boundary retains the AI origin label');
    readOnlyPreview=false;
    await page.setViewportSize({width:1280,height:920});await page.goto('http://primm.test/teacher');await listView();assert.equal(await steps.count(),0);
    assert.equal(await page.locator('[name=context] option').count(),2,'teacher sees only authorized contexts: the group and the older class');
    assert.deepEqual(await page.locator('[name=language] option').evaluateAll(options=>options.map(option=>option.value)),['python','c','cpp','java']);
    assert.equal(await page.locator('[name=language]').inputValue(),'python');
    assert.equal(await page.locator('.ojprimm-manual').getAttribute('open'),null,'manual example selection is optional and collapsed');
    await page.getByRole('button',{name:'활동 더 보기',exact:true}).click();await page.getByRole('row').filter({has:page.getByRole('link',{name:'이전 학기 활동',exact:true})}).waitFor();assert.equal(calls.findLast(call=>call.endpoint==='/teacher/activities').query.cursor,'activity-page-2');
    // 1.2.0: groups first (default), older class listed after them, view-only for new activities.
    assert.deepEqual(await page.locator('[name=context] option').allInnerTexts(),['내 담당 그룹','이전 수업 대상 · 내 담당 수업']);assert.equal(await page.locator('[name=context]').inputValue(),'0');assert(await page.locator('[data-primm-legacy-context]').isHidden(),'no legacy note for a group');
    await page.locator('[name=context]').selectOption('1');await createView();await page.locator('[data-primm-legacy-context]').waitFor();assert(await page.getByRole('button',{name:'AI로 PRIMM 자동 생성',exact:true}).isDisabled(),'an older class cannot receive new activities');
    await page.waitForFunction(()=>true);assert.equal(calls.findLast(call=>call.endpoint==='/teacher/activities').query.context_id,'class:7','older class activities stay viewable');
    await page.locator('[name=context]').selectOption('0');await page.locator('[data-primm-legacy-context]').waitFor({state:'hidden'});await createView();
    await page.locator('.ojprimm-class-settings summary').click();assert(await page.locator('[name=setting_auto_publish]').isChecked(),'default keeps problem-only automatic publication');
    await page.locator('[name=setting_level]').selectOption('intermediate');await page.locator('[name=setting_minutes]').fill('60');await page.locator('[name=setting_prerequisites]').fill('변수\n조건문');await page.getByRole('button',{name:'저장',exact:true}).click();
    await page.waitForFunction(()=>document.querySelector('[data-primm-status]').textContent.includes('그룹 기본 설정을 저장'));assert.deepEqual(settings.prerequisites,['변수','조건문']);assert.equal(settings.minutes,60);await page.locator('.ojprimm-class-settings summary').click();
    await reportView();
    await page.getByText('학생 하나',{exact:true}).waitFor();assert(await page.getByText('미시작',{exact:true}).count());await page.getByRole('button',{name:'다음 학생 더 보기',exact:true}).click();await page.getByText('학생 둘',{exact:true}).waitFor();
    await page.locator('[name=report_search]').fill('학생');await page.getByRole('button',{name:'진행 조회',exact:true}).click();await page.waitForTimeout(100);assert.equal(calls.findLast(call=>call.endpoint==='/teacher/report').query.search,'학생');
    const downloadPromise=page.waitForEvent('download');await page.getByRole('button',{name:'전체 보고서 CSV 내려받기',exact:true}).click();assert.equal((await downloadPromise).suggestedFilename(),'primm-progress.csv');
    const management=page.locator('[data-primm-management]');
    const managementSteps=page.getByRole('navigation',{name:'평가 단계'});
    const deployStep=managementSteps.getByRole('button',{name:/배포$/});
    async function openManagement(title){
      await listView();
      await page.getByRole('row').filter({has:page.getByRole('link',{name:title,exact:true})}).getByRole('button',{name:'검토·수정·배포 관리',exact:true}).click();
      await page.getByRole('heading',{name:title,level:1,exact:true}).waitFor();
    }
    async function openGeneratedDeployment(){
      await page.getByRole('button',{name:'활동 검토·배포 관리',exact:true}).click();
      await steps.locator('[aria-current=step]').filter({hasText:'평가 기준'}).waitFor();
      await stepTo('배포');
    }
    const deploySheet=page.getByRole('dialog',{name:'배포'});
    async function publishActivity(id){
      if(!await deploySheet.isVisible())await management.getByRole('button',{name:/^(새로 배포|배포 대상 바꾸기)$/}).click();
      await deploySheet.locator('[name=deploy_group][value=own]').check();
      await deploySheet.getByRole('button',{name:'배포',exact:true}).click();
      await page.getByText('활동을 배포했습니다.',{exact:true}).waitFor();
      assert(await management.isHidden());
      await steps.locator('[aria-current=step]').filter({hasText:'제출 현황'}).waitFor();
      assert.equal(calls.findLast(call=>call.endpoint==='/teacher/report').query.activity_id,String(id));
      assert.equal(managed[id].state,'active');
    }
    await openManagement('AI가 만든 합계 수업');
    await stepTo(/활동 설계$/);
    await page.locator('[name=edit_title]').fill('교사가 검토한 새 버전');await page.locator('[name=edit_demo_explanation]').fill('새 버전에서 다듬은 설명입니다.');await page.getByRole('button',{name:'저장',exact:true}).click();await page.getByRole('heading',{name:'교사가 검토한 새 버전',level:1,exact:true}).waitFor();
    assert.equal(managed[5].state,'draft');assert.equal(managed[4].lesson.demo.explanation,'변수를 출력합니다.','existing lesson remains immutable');assert(await page.getByText('새 버전 변경 내용 확인',{exact:true}).count());
    await stepTo('배포');await management.getByRole('button',{name:'배포 대상 바꾸기',exact:true}).click();assert(await deploySheet.locator('[name=deploy_group][value=own]').isDisabled(),'edited code remains unpublished before fresh execution');await deploySheet.getByRole('button',{name:'취소',exact:true}).click();
    await management.getByRole('button',{name:'검증 후 배포 준비',exact:true}).click();await page.waitForSelector('[data-generation-status=ready]');
    await openGeneratedDeployment();await publishActivity(5);
    await openManagement('교사가 검토한 새 버전');await stepTo('배포');
    await management.getByRole('button',{name:'배포 회수',exact:true}).click();await page.getByText('학생 목록·원문·공개 결과에서 숨기고 교사 기록을 보존했습니다.',{exact:true}).waitFor();assert.equal(managed[5].state,'withdrawn');
    await management.getByRole('button',{name:'회수 해제',exact:true}).click();await page.getByText('같은 활동을 복원했습니다. 기존 학생 기록과 공개 설정을 유지합니다.',{exact:true}).waitFor();assert.equal(managed[5].state,'active');assert.equal(calls.findLast(call=>call.endpoint.endsWith('/restore')).endpoint,'/teacher/activities/5/restore');
    await management.getByRole('button',{name:'배포 회수',exact:true}).click();await page.getByText('학생 목록·원문·공개 결과에서 숨기고 교사 기록을 보존했습니다.',{exact:true}).waitFor();
    await stepTo('배포');await management.getByRole('button',{name:'배포 대상 바꾸기',exact:true}).click();await deploySheet.locator('[name=deploy_group][value=own]').uncheck();await deploySheet.getByRole('checkbox',{name:/내 담당 그룹/}).check();await deploySheet.getByRole('button',{name:'배포',exact:true}).click();await page.getByText('선택한 그룹에 배포할 새 활동을 준비했습니다.',{exact:true}).waitFor();assert.equal(managed[6].state,'draft');await management.screenshot({path:path.join(output,'management-desktop.png')});
    await createView();
    await page.locator('[name=target_problem_id]').fill('100');await page.locator('[name=support_kind]').selectOption('code_completion');
    const initialGeneratedJob=nextJob;generationShouldFail=true;page.once('dialog',d=>d.accept());await page.getByRole('button',{name:'AI로 PRIMM 자동 생성',exact:true}).click();
    await page.waitForSelector('[data-generation-status=queued]');assert(await page.getByRole('button',{name:'AI로 PRIMM 자동 생성',exact:true}).isDisabled(),'pending generation prevents duplicate starts');
    await page.waitForTimeout(100);await page.reload();await page.waitForSelector('[data-generation-status=failed]');
    assert.equal(calls.filter(call=>call.endpoint==='/teacher/generations'&&call.body).length,1,'reload resumes the existing job without creating a new one');
    const generationCall=calls.find(call=>call.endpoint==='/teacher/generations'&&call.body);
    assert.equal(generationCall.body.context_type,'group');assert.equal(generationCall.body.context_id,'group:7');assert.equal(generationCall.body.support_kind,'code_completion');assert.equal(generationCall.body.language,'python');
    assert.match(generationCall.body.request_key,/^[a-f0-9-]{36}$/);assert(!('support_problem_id'in generationCall.body));assert(!('actor_user_id'in generationCall.body));
    assert.equal(await page.getByRole('link',{name:'생성된 활동 확인'}).count(),0,'failed lesson must not expose an activity link');
    assert(await page.getByText('이 작업의 자료는 학생에게 배포되지 않았습니다. 원인을 확인한 뒤 다시 시도하세요.',{exact:true}).count());
    generationShouldFail=false;validatePipeline=true;await page.getByRole('button',{name:'생성 다시 시도',exact:true}).click();
    await page.waitForSelector('[data-generation-phase=verifying][data-generation-status=queued]');assert(await page.getByText('기존 OJ로 코드와 예상 출력을 검증하고 있습니다',{exact:true}).count());
    assert.equal(await page.getByRole('link',{name:'생성된 활동 확인'}).count(),0,'unverified checkpoint must not expose an activity link');
    await page.screenshot({path:path.join(output,'generation-verifying-desktop.png'),fullPage:true});
    await page.waitForSelector('[data-generation-phase=repairing]');assert(await page.getByText('검증 오류를 AI가 수정하고 있습니다',{exact:true}).count());
    assert(await page.getByText('자동 수정 1 / 2회 · 수정 뒤 전체 예제를 다시 검증합니다.',{exact:true}).count());
    await page.screenshot({path:path.join(output,'generation-repairing-desktop.png'),fullPage:true});
    await page.waitForSelector('[data-generation-status=ready]');validatePipeline=false;
    assert.equal(calls.filter(call=>call.endpoint==='/teacher/generations/'+initialGeneratedJob+'/process').length,5,'checkpoint processing continues through generation, validation, repair and revalidation');
    assert(await page.getByText('OJ 자동 검증을 통과한 자료가 그룹에 배포되었습니다. 생성된 자료를 학생 화면에서 확인하세요.',{exact:true}).count());
    assert.equal(await page.getByRole('link',{name:'생성된 활동 확인'}).getAttribute('href'),'http://primm.test/oj-addons/oj-primm/learn?activity=4');
    const receipt=jobs[initialGeneratedJob].verification;delete jobs[initialGeneratedJob].verification;await page.reload();await page.waitForSelector('[data-generation-status=ready]');
    assert(await page.getByText('이전 버전에서 생성한 활동입니다. 코드와 예상 출력은 실제 실행으로 검증되지 않았습니다.',{exact:true}).count());
    assert.equal(await page.getByText('OJ 자동 검증을 통과한 자료가 그룹에 배포되었습니다.',{exact:false}).count(),0,'legacy ready job must not claim OJ validation');jobs[initialGeneratedJob].verification=receipt;
    await createView();
    const recoveredJobId=nextJob;recoverLease=true;await page.locator('[name=target_problem_id]').fill('100');page.once('dialog',d=>d.accept());await page.getByRole('button',{name:'AI로 PRIMM 자동 생성',exact:true}).click();
    await page.waitForSelector('[data-generation-status=running]');await page.waitForSelector('[data-generation-status=ready]');recoverLease=false;
    assert.equal(calls.filter(call=>call.endpoint==='/teacher/generations/'+recoveredJobId+'/process').length,2,'a running lease returning to queued triggers one recovery process');
    await page.locator('[name=target_problem_id]').fill('100');await page.locator('.ojprimm-manual summary').click();
    assert.deepEqual(await page.locator('[name=demo_code] option').evaluateAll(options=>options.map(option=>option.value)),['sum','condition']);
    await page.locator('[name=manual_support_kind]').selectOption('code_completion');assert(await page.locator('[name=support_problem_id]').isEnabled());await page.locator('[name=support_problem_id]').fill('102');
    page.once('dialog',d=>d.accept());await page.getByRole('button',{name:'기초 예제로 활동 만들기',exact:true}).click();await page.waitForFunction(()=>document.querySelector('.ojprimm-save-state').textContent==='저장됨');
    const createCall=calls.findLast(c=>c.endpoint==='/teacher/activities'&&c.body);assert.equal(createCall.body.context_type,'group');assert.equal(createCall.body.context_id,'group:7');assert.equal(createCall.body.support_kind,'code_completion');assert.equal(createCall.body.support_problem_id,102);assert(!('actor_user_id'in createCall.body));
    await page.screenshot({path:path.join(output,'teacher-desktop.png'),fullPage:true});
    await openManagement('AI가 만든 합계 수업');await stepTo('배포');
    await page.locator('[data-primm-management] > details').filter({has:page.getByText('부분 재생성',{exact:true})}).locator('summary').click();await page.locator('[name=regenerate_scope]').selectOption('modify');await page.getByRole('button',{name:'선택한 부분 재생성',exact:true}).click();await page.waitForSelector('[data-generation-status=ready]');assert.equal(calls.findLast(call=>call.endpoint==='/teacher/activities/4/regenerate').body.scope,'modify');
    const stalledId=nextJob++;jobs[stalledId]={id:stalledId,status:'running',phase:'verifying',can_cancel:true,can_resume:false,is_stalled:true,target_problem_id:100,language:'python',usage:{ai_calls:1,execution_count:2}};
    await createView();
    const history=page.locator('details').filter({has:page.locator('summary').getByText('생성 작업과 사용량',{exact:true})}).first();await history.locator('summary').first().click();await history.getByText('작업 #'+stalledId+' · running · 장기 대기',{exact:true}).waitFor();await history.locator('.ojprimm-card').filter({hasText:'작업 #'+stalledId+' · running'}).getByRole('button',{name:'작업 확인·재개',exact:true}).click();await page.waitForSelector('[data-generation-status=running]');
    assert(await history.getByText('2026-10-25 UTC 일일 AI 호출 9회',{exact:true}).count());assert(await history.getByText('최근 최대 100건 합계 · AI 호출 3회 · 코드 실행 6회',{exact:true}).count());assert(await history.getByText('자동 준비 최근 진단 · auto_prepare_context_unavailable · 2026-10-25 10:00:00 UTC',{exact:true}).count());assert(await history.getByText('자동 준비 누적 건수 · auto_prepare_enqueued 3건 · auto_prepare_context_unavailable 2건',{exact:true}).count());assert(await history.getByText('백그라운드 최근 진단 · background_storage_or_runtime · 2026-10-25 10:01:00 UTC',{exact:true}).count());assert.equal(await page.getByText('PRIVATE_CLASS_NAME',{exact:false}).count(),0,'administrator diagnostics render only safe code, date and counts');
    await page.evaluate(()=>{window.primmStableGenerationHeading=document.querySelector('[data-primm-generation] h3');});await page.waitForTimeout(2000);assert(await page.evaluate(()=>window.primmStableGenerationHeading===document.querySelector('[data-primm-generation] h3')),'unchanged status polling preserves DOM and avoids repeated live announcements');
    await page.getByRole('button',{name:'생성 취소',exact:true}).click();await page.waitForSelector('[data-generation-status=canceled]');await page.getByRole('button',{name:'작업 재개',exact:true}).click();await page.waitForSelector('[data-generation-status=ready]');
    const stopId=nextJob++;jobs[stopId]={id:stopId,status:'running',phase:'verifying',can_cancel:true,target_problem_id:100,language:'python'};await history.locator('summary').first().click();await history.locator('summary').first().click();await history.getByText('작업 #'+stopId+' · running',{exact:true}).waitFor();await history.locator('.ojprimm-card').filter({hasText:'작업 #'+stopId+' · running'}).getByRole('button',{name:'작업 확인·재개',exact:true}).click();await page.waitForSelector('[data-generation-status=running]');await page.getByRole('button',{name:'관리자 중단',exact:true}).click();await page.waitForSelector('[data-generation-status=stopped]');
    const foreignId=nextJob++;jobs[foreignId]={id:foreignId,status:'queued',phase:'verifying',can_process:false,can_cancel:false,can_resume:false,target_problem_id:100,language:'python'};await history.locator('summary').first().click();await history.locator('summary').first().click();await history.getByText('작업 #'+foreignId+' · queued',{exact:true}).waitFor();await history.locator('.ojprimm-card').filter({hasText:'작업 #'+foreignId+' · queued'}).getByRole('button',{name:'작업 확인·재개',exact:true}).click();await page.waitForSelector('[data-generation-status=queued]');await page.waitForTimeout(1900);assert.equal(calls.filter(call=>call.endpoint==='/teacher/generations/'+foreignId+'/process').length,0,'administrator overview never processes another creator request');assert.equal(await page.getByRole('button',{name:'생성 취소',exact:true}).count(),0);assert(await page.getByRole('button',{name:'관리자 현황 새로고침',exact:true}).count());
    jobs[foreignId]={...jobs[foreignId],status:'ready',activity_id:4,activity_state:'review',verification:{status:'verified',engine:'oj'},quality_summary:{status:'needs_review',reasons:['수정 과제 의미를 확인해 주세요.']}};managed[4].state='review';managed[4].activity.quality={status:'needs_review',reasons:['수정 과제 의미를 확인해 주세요.']};await page.getByRole('button',{name:'관리자 현황 새로고침',exact:true}).click();await page.waitForSelector('[data-generation-status=ready]');assert(await page.getByText('OJ 자동 검증을 통과한 자료를 보관했습니다. 교사 검토·배포 관리에서 공개 여부를 확인하세요.',{exact:true}).count());
    await openGeneratedDeployment();await management.getByRole('button',{name:/^(새로 배포|배포 대상 바꾸기)$/}).click();await deploySheet.locator('[name=deploy_group][value=own]').check();assert(await deploySheet.getByRole('button',{name:'배포',exact:true}).isDisabled(),'quality review blocks deployment until acknowledged');await deploySheet.locator('[name=acknowledge_review]').check();await management.screenshot({path:path.join(output,'quality-review-desktop.png')});
    await publishActivity(4);assert.equal(calls.findLast(call=>call.endpoint==='/teacher/activities/4/publish').body.acknowledge_review,true);await createView();
    for(const kind of ['create','validate','regenerate']){
      const expiredId=nextJob++;jobs[expiredId]={id:expiredId,status:'failed',phase:'verifying',can_process:true,can_retry:false,is_expired:true,can_resume:false,target_problem_id:100,language:'python',error:'24시간 작업 유효 기간이 지났습니다.',new_request:{kind,context_type:'class',context_id:'class:7',target_problem_id:100,language:'python',support_kind:'none',title:'만료 후 새 요청',activity_id:5,scope:'modify'}};
      await history.locator('summary').first().click();await history.locator('summary').first().click();await history.getByText('작업 #'+expiredId+' · failed',{exact:true}).waitFor();await history.locator('.ojprimm-card').filter({hasText:'작업 #'+expiredId+' · failed'}).getByRole('button',{name:'작업 확인·재개',exact:true}).click();await page.waitForSelector('[data-generation-status=failed]');assert.equal(await page.getByRole('button',{name:'생성 다시 시도',exact:true}).count(),0);assert.equal(calls.filter(call=>call.endpoint==='/teacher/generations/'+expiredId+'/process').length,0,'an expired job never automatically redispatches');
      const requestsBefore=calls.filter(call=>call.endpoint==='/teacher/generations'&&call.body).length;await page.getByRole('button',{name:'새 생성 시작',exact:true}).click();await page.waitForSelector('[data-generation-status=ready]');const expected=kind==='create'?'/teacher/generations':'/teacher/activities/5/'+kind,replacement=calls.findLast(call=>call.endpoint===expected&&call.body);assert.equal(replacement.body.force,true);assert(replacement.body.request_key);assert.equal(calls.filter(call=>call.endpoint==='/teacher/generations/'+expiredId+'/retry').length,0);if(kind!=='create'){assert.equal(calls.filter(call=>call.endpoint==='/teacher/generations'&&call.body).length,requestsBefore,'expired validation or regeneration preserves its operation');}if(kind==='regenerate'){assert.equal(replacement.body.scope,'modify');}
    }
    reportAtLimit=true;await page.reload();await listView();await page.waitForSelector('[data-primm-report-limit]');
    const limitText=await page.locator('[data-primm-report-limit]').textContent();
    assert(limitText.includes('활동 최근 100개 표시')&&limitText.includes('학생 진행 최근 200개 표시')&&limitText.includes('전체 기록이 아닙니다.'));
    reportAtLimit=false;
    executionLanguages=['python'];settings.language='java';settings.default_language='java';await page.goto('http://primm.test/teacher');await page.locator('[name=context]').selectOption('0');await createView();await page.waitForFunction(()=>document.querySelector('[name=language]').value==='java');assert(await page.locator('[name=language] option[value=java]').evaluate(option=>option.disabled));assert(await page.getByRole('button',{name:'AI로 PRIMM 자동 생성',exact:true}).isDisabled());assert((await page.locator('[data-primm-language-availability]').textContent()).includes('그룹 기본 설정은 그대로 보존'));
    await page.locator('.ojprimm-class-settings summary').click();assert.equal(await page.locator('[name=setting_language]').inputValue(),'java');assert(await page.locator('[name=setting_language] option[value=java]').evaluate(option=>!option.disabled),'an unsupported class default remains editable and preserved');await page.getByRole('button',{name:'저장',exact:true}).click();await page.waitForFunction(()=>document.querySelector('[data-primm-status]').textContent.includes('그룹 기본 설정을 저장했습니다'));assert.equal(calls.findLast(call=>call.endpoint==='/teacher/settings'&&call.body).body.language,'java');await page.locator('.ojprimm-class-settings summary').click();await page.locator('[name=language]').selectOption('python');assert(await page.getByRole('button',{name:'AI로 PRIMM 자동 생성',exact:true}).isEnabled());await page.screenshot({path:path.join(output,'execution-language-availability.png'),fullPage:true});settings.language='python';settings.default_language='python';
    aiAvailable=false;await page.reload();await createView();assert(await page.getByRole('button',{name:'AI로 PRIMM 자동 생성',exact:true}).isDisabled());assert(await page.getByText('플랫폼 AI 작업 설정이 필요합니다.',{exact:true}).count());
    await page.locator('[name=use_template]').check();assert(await page.getByRole('button',{name:'기본 예제로 PRIMM 준비',exact:true}).isEnabled());await page.locator('[name=target_problem_id]').fill('100');const templateJobId=nextJob;page.once('dialog',d=>d.accept());await page.getByRole('button',{name:'기본 예제로 PRIMM 준비',exact:true}).click();await page.waitForFunction(id=>document.querySelector('[data-primm-generation]').textContent.includes('작업 #'+id+' ·'),templateJobId);await page.waitForSelector('[data-generation-status=ready]');assert.equal(calls.findLast(call=>call.endpoint==='/teacher/generations'&&call.body).body.use_template,true);assert(await page.getByText('기본 예제와 목표 문제의 연관성을 확인하세요.',{exact:true}).count());
    executionAvailable=false;executionLanguages=[];await page.reload();await createView();await page.locator('[name=use_template]').check();assert(await page.getByRole('button',{name:'기본 예제로 PRIMM 준비',exact:true}).isDisabled(),'template fallback also requires actual OJ execution support');assert(await page.locator('[name=language] option[value=python]').evaluate(option=>option.disabled));
    denyTeacher=true;await page.reload();await page.waitForFunction(()=>document.querySelector('[data-primm-status]').textContent.includes('권한이 없습니다'));assert.equal(await page.locator('[data-primm-create]').count(),0);
    assert.equal(errors.length,0,errors.join('\n'));
    console.log('PRIMM Chrome UI: saved Make draft/language handoff, manual-only native submit, safe popup/fallback/expiry/BFCache return/watch/fixed-ID polling and old-result consent; conflict recovery, immutable versions/edit/validate/publish/withdraw/reuse, paginated roster/CSV/settings, practice gating, completed-stage review/focus, job controls/polling/quality/template fallback and compact touch ordering passed.');
    console.log('Screenshots: '+output);
  } finally {await browser.close();if(journalDir){const db=path.join(journalDir,'records.sqlite');if(fs.existsSync(db))fs.unlinkSync(db);fs.rmdirSync(journalDir);}}
})().catch(error=>{console.error(error);process.exit(1)});
