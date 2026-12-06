'use strict';
// PHP renders the teacher pages and captures real SQLite-backed status projections.
// Chromium replays the resulting JSON on an intercepted loopback origin; no live HTTP, AI or deployment.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const {createHash} = require('node:crypto');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(__dirname, '../..'), origin = 'http://127.0.0.1:41713';
const core = 'oj-integration-rebuild/oj-platform/resources/ui/';
const codePath = '/oj-console/addons/oj-code-lab/projects', primmPath = '/oj-console/addons/oj-primm';
const php = (...args) => execFileSync(process.env.PHP_BINARY || 'php', args, {cwd:root, encoding:'utf8', maxBuffer:8*1024*1024});
const load = type => JSON.parse(php(path.join(__dirname,'addon-teacher-status-fixture.php'),type));
const codeOnly = process.argv[2] === 'code';
const code = load('code'), primm = codeOnly ? null : load('primm');
const {pages} = JSON.parse(php('oj-code-lab/tests/project-pages-render.php'));
const primmPage = codeOnly ? null : load('primm-console');
const asset = p => readFileSync(path.join(root,p),'utf8');
const shell = (html,styles,scripts) => '<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'+[core+'css/oj-ui-system.css',...styles].map(asset).join('\n')+'</style><body class="ojp-app"><main class="ojp-shell">'+html+'</main>'+[core+'js/oj-ui.js',...scripts].map(p=>'<script src="/asset/'+p+'"></script>').join('')+'</body></html>';
const btn = (host,name) => host.getByRole('button',{name,exact:true});
const nav = page => page.getByRole('navigation',{name:'평가 단계',exact:true});
async function atStep(page,name) {
    await nav(page).locator('[aria-current="step"]').filter({hasText:name}).waitFor();
    assert.equal(await nav(page).count(),1);
    assert.equal(await nav(page).locator('[aria-current="step"]').count(),1);
}
const privateKeys = new Set(['grade','grades','score','maxScore','rubric','solution','feedback','checkResult','aiDraft','teacherNote','publicResult','gradedAt','releasedAt','management_name','make_submission_watch','make_submission_recent','make_submission_linked','last_request_hash','request_key_hash','previous_public','work']);
const markers = ['PRIVATE_FEEDBACK_83','PRIVATE_MANAGEMENT_NAME',createHash('sha256').update('PRIVATE_PRIMM_REQUEST').digest('hex')];
function clean(value){
    if (!value || typeof value!=='object') return;
    for (const [key,v] of Object.entries(value)) {assert.ok(!privateKeys.has(key),'Unexpected status field: '+key);clean(v);}
    for(const marker of markers)assert.ok(!JSON.stringify(value).includes(marker));
}
function keys(row,expected){assert.deepEqual(Object.keys(row).sort(),expected.split(' ').sort());}
async function run(browser,kind,width){
    const context=await browser.newContext({viewport:{width,height:880},serviceWorkers:'block'});
    try{
        const page=await context.newPage();page.setDefaultTimeout(7000);
        let published=false;const writes=[],responses=[],unexpected=[],errors=[];
        page.on('pageerror',e=>errors.push(e.message));
        page.on('response',r=>{if(new URL(r.url()).pathname.startsWith('/api/'))responses.push(r);});
        const cid=code.header.id,tid=code.index.items[0].id,pid=primm?.review.activity.id;
        const groupLabel='방과후 그룹';
        await context.route('**/*',async route=>{
            const req=route.request(),u=new URL(req.url()),p=u.pathname, view=u.searchParams.get('view');
            const json=v=>route.fulfill({json:v}),html=v=>route.fulfill({contentType:'text/html; charset=utf-8',body:v});
            if(u.origin===origin){
                if(p==='/before')return html('<title>Local previous page</title>');
                const font=p.match(/\/fonts\/pretendard\/(PretendardVariable\.subset\.\d+\.woff2)$/);
                if(font)return route.fulfill({contentType:'font/woff2',body:readFileSync(path.join(root,core,'fonts/pretendard',font[1]))});
                if(p.startsWith('/asset/') && [core+'js/oj-ui.js','oj-code-lab/resources/js/project-common.js','oj-code-lab/resources/js/projects-admin.js','oj-primm/resources/js/primm.js'].includes(p.slice(7)))
                    return route.fulfill({contentType:'text/javascript; charset=utf-8',body:asset(p.slice(7))});
                if(kind==='code'){
                    if([codePath,codePath+'/templates'].includes(p))return html(shell(p===codePath?(view==='assignment'?pages.consoleAssignment:pages.console):pages.consoleTemplates,['oj-code-lab/resources/css/projects.css','oj-code-lab/resources/css/console.css'],['oj-code-lab/resources/js/project-common.js','oj-code-lab/resources/js/projects-admin.js']));
                    if(req.method()==='GET'){
                        if(p==='/api/projects'&&view==='templates')return json(code.index);
                        if(p==='/api/projects'&&view==='assignments')return json(code.assignments);
                        if(p==='/api/projects/'+cid&&view==='overview')return json(code.overview);
                        if(p==='/api/projects/'+cid&&view==='deployments')return json(code.family);
                        if(p==='/api/projects/'+cid&&view==='submissions')return json(code.header);
                        if(p==='/api/projects/'+cid+'/learners'&&view==='submissions')return json(code.roster);
                        if(p==='/api/projects/'+cid+'/learners/10'&&view==='submissions')return json(code.source);
                        if(!view && p==='/api/projects/'+cid)return json(code.gradeHeader);
                        if(!view && p==='/api/projects/'+cid+'/learners')return json(code.gradeRoster);
                        if(!view && p==='/api/projects/'+cid+'/learners/10')return json(code.grading);
                    }
                    if(req.method()==='POST'&&p==='/api/projects/'+tid+'/assign'){writes.push(req.postDataJSON());return json(code.deployment);}
                }else{
                    if(p===primmPath)return html(primmPage.console);
                    if(p==='/test/primm-without-console')return html(shell(primmPage.fragment,['oj-primm/resources/css/primm.css'],['oj-primm/resources/js/primm.js']));
                    const localAssets={
                        [core+'css/oj-ui-system.css']:'text/css',[core+'icons/lucide.svg']:'image/svg+xml',[core+'icons/favicon.svg']:'image/svg+xml',
                        'oj-integration-rebuild/oj-platform/resources/features/mathjax/js/loader.js':'text/javascript','oj-primm/resources/css/primm.css':'text/css'
                    };
                    if(p.startsWith('/asset/')&&Object.hasOwn(localAssets,p.slice(7)))return route.fulfill({contentType:localAssets[p.slice(7)],body:asset(p.slice(7))});
                    if(req.method()==='GET'){
                        if(p==='/api/teacher/groups')return json([{type:'group',id:'group:7',label:'기본 그룹'},{type:'group',id:'group:8',label:groupLabel}]);
                        if(p==='/api/teacher/contexts')return json([]);
                        if(p==='/api/teacher/generation-status')return json({available:false,execution_available:false});
                        if(p==='/api/teacher/settings')return json({});
                        if(p==='/api/teacher/activities'&&view==='catalog')return json(u.searchParams.get('context_id')==='group:8'?(published?primm.catalog:primm.drafts):{activities:[],attempts:[]});
                        if(p==='/api/teacher/activities/'+pid+'/manage')return json(published?primm.publishedView:primm.review);
                        if(p==='/api/teacher/activities/'+pid+'/overview'&&u.searchParams.get('context_id')==='group:8')return json(published?primm.overview:primm.draftOverview);
                        if(p==='/api/teacher/report'&&published&&u.searchParams.get('context_type')==='group'&&u.searchParams.get('context_id')==='group:7'&&u.searchParams.get('activity_id')===String(primm.otherStatus.activity_id))
                            return json(view==='submissions'?primm.otherStatus:primm.otherReport);
                        if(published&&u.searchParams.get('context_type')==='group'&&u.searchParams.get('context_id')==='group:8'){
                            if(p==='/api/teacher/report'&&view==='submissions'&&u.searchParams.get('activity_id')===String(pid)){
                                if(u.searchParams.get('status')==='')return json(primm.status);
                                if(u.searchParams.get('status')==='process_complete')return json(primm.complete);
                            }
                            for(const student of [20,21])if(p==='/api/teacher/activities/'+pid+'/originals/'+student)return json(primm.originals[student]);
                        }
                    }
                    if(req.method()==='POST'&&p==='/api/teacher/activities/'+pid+'/publish'){writes.push(req.postDataJSON());published=true;return json(primm.deployed);}
                }
            }
            unexpected.push(req.method()+' '+u.href);return route.abort('blockedbyclient');
        });
        await page.goto(origin+'/before');
        if(kind==='code'){
            await page.goto(origin+codePath+'/templates');await page.getByRole('heading',{name:'과제 템플릿',exact:true}).waitFor();
            await btn(page,'배정').first().click();const modal=page.getByRole('dialog'),group=modal.getByLabel('배정할 그룹',{exact:true});
            assert.equal(await group.inputValue(),'group|7');await group.selectOption('group|8');await btn(modal,'다음').click();assert.match(await modal.locator('dl').innerText(),/방과후 그룹/);
            assert.equal(await modal.getByRole('combobox').count(),0);await btn(modal,'이전').click();assert.equal(await group.inputValue(),'group|8');
            await btn(modal,'다음').click();assert.equal(writes.length,0);await btn(modal,'배포').click();
            await page.waitForURL('**/*view=assignment*');await atStep(page,'제출 현황');
            const submitted=page.locator('.ocl-receipt-row').filter({hasText:code.roster.rows[0].displayName});
            assert.equal(await page.locator('.ocl-receipt-row').filter({hasText:'미제출'}).getByRole('button').count(),0);
            await submitted.getByRole('button',{name:/원문 열기$/}).click();await submitted.getByText('UNGRADED_ORIGINAL',{exact:true}).waitFor();
            assert.equal(await submitted.locator('form,input[type=radio],input[type=number]').count(),0);
            await submitted.getByRole('combobox').selectOption({index:1});await submitted.getByText('print("NOTEBOOK_SOURCE_OK")',{exact:true}).waitFor();
            assert.equal(writes.length,1);assert.equal(writes[0].contextId,'8');assert.equal(writes[0].templateRevision,code.index.items[0].revision);
            const reads=responses.filter(r=>r.request().method()==='GET' && new URL(r.url()).pathname.startsWith('/api/projects/'+cid));
            assert.equal(reads.length,3);const [header,roster,source]=await Promise.all(reads.map(r=>r.json()));[header,roster,source].forEach(clean);
            keys(roster.rows[0],'userId displayName submissionId submittedAt');keys(source,'submissions');keys(source.submissions[0],'id attemptNo submittedAt snapshot checklist reflection');
            assert.equal(header.context.label,groupLabel);assert.equal(roster.rows[1].submissionId,null);
            assert.deepEqual(responses.slice(responses.indexOf(reads[0])).map(r=>new URL(r.url()).pathname),reads.map(r=>new URL(r.url()).pathname));
            assert.ok(reads.every(r=>new URL(r.url()).searchParams.get('view')==='submissions'));
            await page.goBack();await page.getByRole('heading',{name:'과제 템플릿',exact:true}).waitFor();
            await page.goto(origin+codePath);
            const title=page.getByRole('link',{name:code.overview.title,exact:true}), count=page.getByRole('link',{name:'제출 1명 · 2건',exact:true});
            assert.notEqual(await title.getAttribute('href'),await count.getAttribute('href'));
            await title.click();await atStep(page,'활동 개요');
            assert.ok((await page.getByRole('region',{name:'활동 개요'}).innerText()).includes(code.overview.brief.steps[0]));
            await page.getByRole('region',{name:'활동별 배포 현황'}).getByRole('listitem').filter({hasText:groupLabel}).first().waitFor();
            await page.goBack();await count.click();await atStep(page,'제출 현황');
            assert.deepEqual(await nav(page).locator('[data-stage]:visible').allTextContents(),['목록','활동 개요','제출 현황','평가','보고서','공개']);
            assert.ok(!responses.some(r=>new URL(r.url()).pathname.startsWith('/api/projects/'+cid) && !new URL(r.url()).searchParams.has('view')),'No private grading read before opening evaluation');
            await nav(page).getByRole('link',{name:'평가',exact:true}).click();await atStep(page,'평가');
            await page.locator('.ocl-workbench-row').filter({hasText:code.roster.rows[0].displayName}).click();
            const grade=page.locator('.ocl-grade-form');
            await grade.waitFor();assert.equal(await grade.locator('input:checked').count(),0);
            assert.equal(await grade.locator('.ocl-project-score').textContent(),'평가 미입력');
            assert.ok(!(await grade.innerText()).includes('PRIVATE_FEEDBACK_83'));
            await nav(page).getByRole('link',{name:'제출 현황',exact:true}).click();await atStep(page,'제출 현황');
            await submitted.getByRole('button',{name:/원문 열기$/}).waitFor();assert.equal(await grade.count(),0);
            assert.equal(writes.length,1,'Opening receipts, originals, overview and grading never writes a score');
        }else{
            const off=await context.newPage();
            await off.goto(origin+'/test/primm-without-console');await btn(off,'새 활동').waitFor();
            assert.equal(await off.locator('[data-ojp-assessment-width][hidden]').count(),1);
            assert.equal(await btn(off,'넓게 보기').count(),0,'The core must not activate width outside the console.');
            await off.close();
            await page.goto(origin+primmPath);await btn(page,'새 활동').waitFor();assert.equal(await nav(page).count(),0);
            const wide=btn(page,'넓게 보기'),layout=page.locator('.ojp-console-layout');
            const widths=()=>layout.evaluate(el=>[el,el.querySelector('main .ojprimm')].map(n=>n.getBoundingClientRect().width));
            await wide.waitFor();assert.equal(await wide.count(),1);assert.equal(await layout.locator('[data-ojp-assessment-width]').count(),1);
            assert.equal(await wide.getAttribute('aria-pressed'),'false');const normal=await widths();
            await wide.click();assert.equal(await wide.getAttribute('aria-pressed'),'true');const expanded=await widths();
            if(width>1200)assert.ok(expanded.every((w,i)=>w>normal[i]),'Both console and activity must widen on desktop.');
            await wide.click();assert.equal(await wide.getAttribute('aria-pressed'),'false');assert.deepEqual(await widths(),normal);
            console.log('PRIMM '+width+'px: off-console hidden; one console width button, console/activity '+normal.join('/')+' -> '+expanded.join('/')+' -> '+normal.join('/')+'px.');
            const group=page.getByRole('combobox',{name:/대상 그룹/});
            assert.equal(await group.inputValue(),'0');await group.selectOption('1');const row=page.getByRole('article').filter({hasText:'작업본 · v2'});
            await btn(row,'검토·수정·배포 관리').click();await atStep(page,'평가 기준');await btn(nav(page),'검토').click();await atStep(page,'검토');
            const manage=page.locator('[data-primm-management]');await manage.getByText('변경 이유 설명',{exact:true}).filter({visible:true}).first().waitFor();
            await btn(nav(page),'배포').click();await btn(manage,'활동 공개').click();const confirm=page.getByRole('alertdialog');
            assert.match(await confirm.innerText(),/방과후 그룹/);assert.equal(await confirm.getByRole('combobox').count(),0);
            await btn(confirm,'취소').click();await btn(manage,'활동 공개').click();await confirm.waitFor();
            async function checkStage(stage,label){
                await atStep(page,label);
                const params=new URL(page.url()).searchParams;
                assert.equal(params.get('primm_scope'),'group:8');assert.equal(params.get('primm_item'),String(pid));assert.equal(params.get('primm_stage'),stage);
                const storedGroup=page.locator('[name=context]');
                assert.equal(await storedGroup.inputValue(),'1');assert(await storedGroup.isHidden());assert.equal(await confirm.count(),0);
                if(stage==='submissions'){
                    await page.getByRole('heading',{name:'제출 현황 · '+primm.review.activity.title+' · '+groupLabel,exact:true}).waitFor();
                    await page.getByText('합성 학생',{exact:true}).waitFor();
                    clean(await responses.filter(r=>new URL(r.url()).pathname==='/api/teacher/report').at(-1).json());
                }else{
                    const info=manage.locator('.ojprimm-activity-info');
                    if(!await info.evaluate(el=>el.open))await info.locator('summary').click();
                    await manage.getByRole('heading',{name:'수업 자료 관리 · '+primm.review.activity.title,exact:true}).waitFor();
                    assert.match(await manage.innerText(),/대상 · 방과후 그룹/);
                }
            }
            await page.goBack();await checkStage('review','검토');assert.equal(writes.length,0);
            await page.goForward();await checkStage('deploy','배포');assert.equal(writes.length,0);
            await page.reload();await checkStage('deploy','배포');assert.equal(writes.length,0);
            await btn(manage,'활동 공개').click();await btn(confirm,'배포').click();
            await atStep(page,'제출 현황');
            const roster=page.getByRole('list',{name:'학생별 제출 현황'}),rosterRow=name=>roster.getByRole('listitem').filter({has:page.getByText(name,{exact:true})});
            const first=rosterRow('합성 학생'),second=rosterRow('완료 학생');
            await first.waitFor();await second.waitFor();
            assert.equal(await roster.getByRole('listitem').count(),30);
            assert.equal(await first.locator('time').getAttribute('datetime'),'2026-11-28T23:57:13Z');
            assert.equal(await second.locator('time').innerText(),'2026-11-29 00:04:56');
            const unstarted=rosterRow('미시작 학생 22');await unstarted.getByText('기록 없음',{exact:true}).waitFor();
            assert.equal(await unstarted.locator('time,summary').count(),0);
            for(const w of width===390?[320,390]:[width]){
                await page.setViewportSize({width:w,height:880});
                const box=await roster.evaluate(ul=>{
                    const head=ul.previousElementSibling,lines=[...ul.querySelectorAll('.ojprimm-receipt-line')];
                    const pos=e=>[...e.children].map(c=>c.getBoundingClientRect());
                    const cols=pos(head);
                    return {labels:[...head.children].map(c=>c.textContent),grid:getComputedStyle(head).display,
                        aligned:lines.every(l=>getComputedStyle(l).display==='grid'&&pos(l).every((r,i)=>Math.abs(r.x-cols[i].x)<1&&r.width>0&&r.right<=innerWidth+1)),
                        maxHeight:Math.max(...lines.map(l=>l.getBoundingClientRect().height)),overflow:document.documentElement.scrollWidth-innerWidth};
                });
                assert.deepEqual(box.labels,['학생','진행 상태','마지막 저장 (UTC)','단계별 원문']);assert.equal(box.grid,'grid');
                assert.ok(box.aligned);assert.ok(box.maxHeight<=(w<500?76:52));assert.ok(box.overflow<=1);
                console.log('PRIMM '+w+'px: 30 aligned rows, four columns; tallest '+box.maxHeight+'px, overflow '+box.overflow+'px.');
            }
            const apiPath=r=>new URL(r.url()).pathname,originalPath='/api/teacher/activities/'+pid+'/originals/';
            assert.equal(responses.filter(r=>apiPath(r).startsWith(originalPath)).length,0);
            assert.doesNotMatch(await page.content(),/PREDICT_SOURCE_OK|MODIFY_SOURCE_OK|LEARNER21_/);
            await first.locator('summary').focus();await page.keyboard.press('Enter');
            await first.getByText('PREDICT_SOURCE_OK',{exact:true}).waitFor();
            await first.getByText('print("MODIFY_SOURCE_OK")',{exact:true}).waitFor();
            assert.ok(await first.locator('details > div').evaluate(el=>el.getBoundingClientRect().width>=el.closest('li').clientWidth-2));
            assert.equal(await second.locator('details[open]').count(),0);
            assert.equal(writes.length,1);assert.equal(writes[0].expected_revision,primm.review.revision);
            assert.equal(await btn(page,'그룹 활동 보고서').count(),0);
            const reads=responses.filter(r=>new URL(r.url()).pathname==='/api/teacher/report');assert.equal(reads.length,1);const result=await reads[0].json();clean(result);
            assert.deepEqual(responses.slice(responses.indexOf(reads[0])).map(apiPath),['/api/teacher/report',originalPath+'20']);
            keys(result.counts,'not_started in_progress process_complete');
            for(const item of result.items)keys(item,'user_id display_name status current_stage process_complete has_original last_saved_at');
            assert.deepEqual(result.items.slice(0,2).map(r=>[r.user_id,r.has_original,r.process_complete]),[[20,true,false],[21,true,true]]);
            assert.equal(result.items.length,30);assert.ok(result.items.slice(2).every(r=>r.last_saved_at===null&&!r.has_original));
            assert.doesNotMatch(JSON.stringify(result),/PREDICT_SOURCE_OK|MODIFY_SOURCE_OK|LEARNER21_/);
            const raw=await responses.at(-1).json();clean(raw);keys(raw,'responses draft_code');keys(raw.responses,'predict');
            assert.equal(raw.responses.predict,'PREDICT_SOURCE_OK');assert.equal(raw.draft_code,'print("MODIFY_SOURCE_OK")');
            const bookmark=page.url();
            await page.goBack();await checkStage('deploy','배포');
            await page.goBack();await checkStage('review','검토');
            await page.goForward();await checkStage('deploy','배포');
            const before=responses.length;
            await page.goForward();await checkStage('submissions','제출 현황');
            await page.reload();await checkStage('submissions','제출 현황');
            await page.goto(origin+'/before');await page.goto(bookmark);await checkStage('submissions','제출 현황');
            const restored=responses.slice(before);
            assert.equal(restored.filter(r=>new URL(r.url()).pathname.endsWith('/manage')).length,0,'Status re-entry must not fetch private editor data.');
            const statusReads=restored.filter(r=>new URL(r.url()).pathname==='/api/teacher/report');
            assert.equal(statusReads.length,3);
            assert.equal(restored.filter(r=>apiPath(r).startsWith(originalPath)).length,0);
            assert.equal(writes.length,1,'Back, Forward, reload and direct re-entry never repeat the publish command.');
            await btn(nav(page),'목록').click();await btn(page,'새 활동').waitFor();assert.equal(await nav(page).count(),0);
            const publishedRow=page.getByRole('article').filter({hasText:'배포본 · v2'});
            const title=publishedRow.getByRole('link',{name:primm.review.activity.title,exact:true});
            const fromList=responses.length;await title.click();
            await manage.getByRole('heading',{name:'활동 개요'}).waitFor();
            await manage.getByText('변경 이유 설명',{exact:true}).waitFor();
            assert.deepEqual(responses.slice(fromList).map(apiPath),['/api/teacher/activities/'+pid+'/overview']);
            const deployments=page.getByRole('region',{name:'활동 배포본'}),other=deployments.locator('.ojprimm-deployment').filter({hasText:'기본 그룹'});
            assert.equal(await deployments.locator('.ojprimm-deployment').count(),2);await deployments.getByText('예약 시작·마감 일정 없음').waitFor();
            assert.equal(new URL(await other.getByRole('link',{name:'과정 완료 0명'}).getAttribute('href')).searchParams.get('primm_status'),'process_complete');
            const otherReceipts=other.getByRole('link',{name:'제출 현황'}),otherReport=other.getByRole('link',{name:'보고서'});
            const backToOverview=page.url();
            await otherReceipts.click();await atStep(page,'제출 현황');await rosterRow('미시작 학생 22').waitFor();
            assert.equal(new URL(page.url()).searchParams.get('primm_scope'),'group:7');assert.equal(await roster.locator('summary').count(),0);
            assert.equal(responses.filter(r=>apiPath(r)==='/api/teacher/report'&&new URL(r.url()).searchParams.get('view')==='report').length,0);
            await page.goto(backToOverview);await otherReport.click();await atStep(page,'보고서');await btn(page,'그룹 활동 보고서').waitFor();
            await page.waitForFunction(()=>Array.from(document.querySelectorAll('button')).some(b=>b.textContent==='그룹 활동 보고서'&&!b.disabled));
            assert.equal(new URL(page.url()).searchParams.get('primm_item'),String(primm.otherStatus.activity_id));
            await page.goto(backToOverview);await deployments.waitFor();
            const refreshed=page.waitForResponse(r=>apiPath(r)==='/api/teacher/activities/'+pid+'/overview');
            await btn(page,'개요 새로고침').click();assert.equal((await (await refreshed).json()).deployments.length,2);await deployments.waitFor();
            await btn(nav(page),'목록').click();
            await publishedRow.getByRole('link',{name:'제출 1명 (과정 완료)',exact:true}).click();
            await second.waitFor();assert.equal(await first.count(),0);
            assert.equal(await page.locator('[name=report_status]').inputValue(),'process_complete');
            const last=responses.at(-1),filtered=await last.json();clean(filtered);
            assert.equal(apiPath(last),'/api/teacher/report');assert.equal(new URL(last.url()).searchParams.get('status'),'process_complete');
            assert.equal(filtered.total,1);assert.equal(filtered.items[0].user_id,21);
            await second.locator('summary').click();await second.getByText('LEARNER21_make',{exact:true}).waitFor();
            assert.equal(apiPath(responses.at(-1)),originalPath+'21');
            assert.doesNotMatch(await page.content(),/PREDICT_SOURCE_OK|MODIFY_SOURCE_OK/);assert.equal(writes.length,1);
            console.log('PRIMM '+width+'px: native Back/Forward, reload and direct status URL preserve activity/group; stale confirmation canceled; publish POSTs: 1.');
            assert.ok(expanded.every((w,i)=>w>=normal[i]),
                'Manual wide mode must not narrow the console or PRIMM content: '+normal.join('/')+' -> '+expanded.join('/')+'px at '+width+'px.');
        }
        for(const marker of markers)assert.ok(!(await page.content()).includes(marker),'Private marker in DOM');
        assert.deepEqual(unexpected,[]);assert.deepEqual(errors,[]);console.log('PASS '+kind+' '+width+'px: second group selected once; back/cancel preserved target; one confirmed write; clean status responses and source DOM.');
    }finally{await context.close();}
}
(async()=>{
    const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
    try{console.log('Chromium '+browser.version());for(const width of [1366,390])for(const kind of ['code','primm'])if(!process.argv[2]||process.argv[2]===kind)await run(browser,kind,width);}
    finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
