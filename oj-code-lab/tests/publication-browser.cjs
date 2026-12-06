'use strict';
const assert=require('node:assert/strict'),{spawn}=require('node:child_process'),{once}=require('node:events'),path=require('node:path');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
(async()=>{
 const port='33481',origin='http://127.0.0.1:'+port,id='00000000-0000-4000-8000-000000000002',api='/api/projects/'+id;
 const server=spawn(process.execPath,[path.join(__dirname,'projects-browser-server.cjs')],{env:{...process.env,OCL_PROJECTS_PORT:port,OCL_FIXTURE_GROUP_REPORT:'1'},windowsHide:true,stdio:['ignore','pipe','inherit']});let browser;
 try{
  await Promise.race([once(server.stdout,'data'),once(server,'exit').then(()=>{throw Error('Fixture startup failed');})]);
  browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
  const context=await browser.newContext({viewport:{width:1366,height:900}}),page=await context.newPage(),errors=[],releases=[];
  page.on('pageerror',e=>errors.push(e.message));page.on('request',r=>{if(r.method()==='POST'&&r.url().endsWith('/bulk')&&r.postDataJSON().action==='release')releases.push(r.postDataJSON());});
  const bar=()=>page.getByRole('toolbar',{name:'일괄 처리'}),dialog=()=>page.locator('dialog.ocl-confirm'),publish=()=>bar().getByRole('button',{name:'결과 일괄 공개'});
  const scope=()=>bar().getByRole('combobox',{name:'점수 공개 범위'}),notes=()=>bar().getByRole('checkbox',{name:'특기사항도 공개 (승인된 학생만)'});
  const student=async uid=>(await page.request.get(origin+api+'/learners/'+uid)).json();
  const shown=async()=>((await student(10)).submissions.find(s=>s.id===3)).published;
  async function open(){await page.goto(origin+'/teacher?view=assignment&id='+id+'&stage=publish');await page.getByRole('alert').filter({hasText:'공통 평가 서비스가 없는 격리 시험입니다.'}).waitFor();const legacy=page.locator('details.ocl-legacy-publication');await legacy.locator(':scope > summary').click();assert.equal(await legacy.getAttribute('open'),'');await bar().getByText('선택 0명 / 전체 3명').waitFor();await page.locator('.ocl-workbench-item').filter({hasText:'김하늘'}).locator('input[type=checkbox]').check();}
  async function confirm(){await dialog().getByRole('button',{name:'결과 일괄 공개',exact:true}).click();await page.getByText('성공 1명 · 건너뜀 0명',{exact:true}).waitFor();await page.keyboard.press('Escape');await bar().getByText('선택 0명 / 전체 3명').waitFor();await page.locator('.ocl-workbench-item').filter({hasText:'김하늘'}).locator('input[type=checkbox]').check();}
  async function skip(){const before=releases.length;await publish().click();await page.getByText('성공 0명 · 건너뜀 1명',{exact:true}).waitFor();await page.getByText(/이미 공개했습니다\. 바뀐 내용이 없습니다/).waitFor();assert.equal(releases.length,before);assert.equal(await dialog().count(),0);await page.keyboard.press('Escape');}
  await open();assert.equal(await notes().isChecked(),false);assert.equal(await scope().inputValue(),'criteria');
  // New publication still requires confirmation; cancelling is read-only.
  await publish().click();await dialog().getByText(/대상 1명, 건너뜀 0명/).waitFor();assert.equal(releases.length,0);assert.equal(await shown(),undefined);
  await dialog().getByRole('button',{name:'취소'}).click();assert.equal(releases.length,0);assert.equal(await shown(),undefined);
  await publish().click();await confirm();assert.deepEqual(releases[0],{action:'release',submissionIds:[3],scoreScope:'criteria',includeNote:false});
  const scoreOnly=await shown();assert.equal(scoreOnly.feedbackApproved,false);assert.equal(scoreOnly.note,null);await skip();
  // Approval changes the current result, not the published snapshot.
  const approved=await page.request.post(origin+api+'/bulk',{data:{action:'approve_feedback',submissionIds:[3]}});assert.equal((await approved.json()).done,1);
  assert.deepEqual(await shown(),scoreOnly);await open();
  await publish().click();await dialog().getByText(/이미 공개한 1명은.*다시 공개/).waitFor();assert.equal(releases.length,1);await dialog().getByRole('button',{name:'취소'}).click();assert.deepEqual(await shown(),scoreOnly);
  await publish().click();await confirm();assert.equal(releases.length,2);assert.equal((await shown()).feedbackApproved,true);await skip();
  // A changed score-scope option is selectable even when the result is unchanged.
  await scope().selectOption('total');await publish().click();await dialog().getByText(/점수 범위: 총점\./).waitFor();await confirm();assert.equal((await shown()).scope,'total');await skip();
  // An approved note stays hidden until explicitly opted in and confirmed.
  const noteApproval=await page.request.post(origin+api+'/bulk',{data:{action:'approve_note',submissionIds:[3],notes:{3:{revision:2,token:'t10'}},verified:true,projectRevision:1}});assert.equal((await noteApproval.json()).done,1);
  assert.equal((await shown()).note,null);await skip();
  await notes().check();await publish().click();await dialog().getByText(/승인된 특기사항을 포함합니다/).waitFor();const beforeNote=releases.length;await dialog().getByRole('button',{name:'취소'}).click();assert.equal(releases.length,beforeNote);assert.equal((await shown()).note,null);
  await publish().click();await confirm();assert.equal(releases.at(-1).includeNote,true);assert.equal((await shown()).note,'반복문으로 문제를 확장함.');await skip();
  await notes().uncheck();await publish().click();await dialog().getByText(/특기사항은 공개하지 않습니다/).waitFor();await confirm();assert.equal((await shown()).note,null);
  assert.equal((await student(11)).submissions.find(s=>s.id===4).releasedAt,null,'another student is never published');
  // The individual attempt control uses the same preview and confirmation.
  await page.locator('.ocl-workbench-row').filter({hasText:'김하늘'}).click();
  const side=page.locator('.ocl-grading-side');await side.getByRole('button',{name:'이 제출 결과 다시 공개'}).waitFor();
  const beforeSingle=releases.length;await side.getByRole('button',{name:'이 제출 결과 다시 공개'}).click();await dialog().getByText(/다시 공개/).waitFor();assert.equal(releases.length,beforeSingle);await dialog().getByRole('button',{name:'취소'}).click();
  await side.getByRole('button',{name:'이 제출 결과 다시 공개'}).click();await dialog().getByRole('button',{name:'결과 일괄 공개',exact:true}).click();await page.getByText('성공 1명 · 건너뜀 0명',{exact:true}).waitFor();assert.equal(releases.length,beforeSingle+1);assert.equal((await shown()).scope,'criteria');await page.keyboard.press('Escape');
  await page.setViewportSize({width:390,height:844});await open();assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
  assert.deepEqual(errors,[]);console.log('[publication-browser] passed: new publish, unchanged skip, stale result/manual republish, cancel/no automatic publish, scope and note opt-in/out, exact student, individual attempt, 390px');
 }finally{if(browser)await browser.close();server.kill();await once(server,'exit');}
})().catch(e=>{console.error(e);process.exitCode=1;});
