'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),http=require('node:http'),path=require('node:path');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const root=path.resolve(__dirname,'../..'),out=path.resolve(process.argv[2]||path.join(root,'tests/.artifacts/native-form-guard'));
fs.mkdirSync(out,{recursive:true});
const posts=[],responses=[];
const html=`<!doctype html><html lang="ko"><head><meta charset="utf-8"><link rel="stylesheet" href="/ui.css"><script defer src="/ui.js"></script></head><body class="ojp-app"><main class="ojp-shell"><h1>학생 기록 저장</h1>
<form method="post" action="/save" data-ojp-native-form id="record"><input type="hidden" name="csrf" value="test-nonce"><label>학생<input class="ojp-input" name="student" value="학생 가"></label><label>근거<textarea class="ojp-textarea" name="evidence">초기 근거</textarea></label><label>배점<select class="ojp-select" name="score"><option value="4">4점</option><option value="8">8점</option></select></label><label><input name="scope" value="a" type="checkbox" checked>A</label><label><input name="scope" value="b" type="checkbox" checked>B</label><input name="attachment" type="file"><input name="excluded" value="보내지 않음" disabled><button type="submit" class="ojp-button ojp-button--primary" name="operation" value="save">저장</button><p data-ojp-form-status>저장됨</p></form><a href="/away" id="leave">다른 화면</a></main></body></html>`;
const server=http.createServer((req,res)=>{
  if(req.url==='/ui.js'){res.setHeader('Content-Type','text/javascript');return res.end(fs.readFileSync(path.join(root,'resources/ui/js/oj-ui.js')));}
  if(req.url==='/ui.css'){res.setHeader('Content-Type','text/css');return res.end(fs.readFileSync(path.join(root,'resources/ui/css/oj-ui-system.css')));}
  if(req.method==='POST'){let body='';req.on('data',x=>body+=x);req.on('end',()=>{posts.push(Array.from(new URLSearchParams(body).entries()));responses.push(res);});return;}
  res.setHeader('Content-Type','text/html;charset=utf-8');res.end(req.url==='/away'?'<title>다른 화면</title><p>이동됨</p>':html);
});
(async()=>{
 await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));const base='http://127.0.0.1:'+server.address().port;
 const browser=await chromium.launch({headless:true,channel:'chrome'}),checks=[],errors=[];
 try{
  const page=await browser.newPage({viewport:{width:1024,height:900}});page.on('pageerror',e=>errors.push(e.message));
  await page.goto(base);await page.waitForFunction(()=>OJP.formGuard);
  const dirty=()=>page.evaluate(()=>OJP.formGuard.watch(document.querySelector('form')).isDirty());
  assert.equal(await dirty(),false,'An empty file input is stable across snapshots');checks.push('stable-empty-file');
  await page.locator('[name=student]').fill('변경한 학생');assert.equal(await dirty(),true);
  await page.locator('[name=student]').fill('학생 가');assert.equal(await dirty(),false,'Undo returns to the exact payload baseline');checks.push('payload-based-undo');
  await page.evaluate(()=>{document.querySelector('[name=csrf]').value='refreshed-test-nonce';});assert.equal(await dirty(),false);checks.push('security-field-refresh');
  await page.locator('[name=attachment]').setInputFiles({name:'학생.txt',mimeType:'text/plain',buffer:Buffer.from('학생 제출')});assert.equal(await dirty(),true);
  await page.locator('[name=attachment]').setInputFiles([]);assert.equal(await dirty(),false);checks.push('file-payload-change-and-clear');
  await page.locator('[name=evidence]').fill('새 근거');
  await page.evaluate(()=>{window.leavePromise=OJP.formGuard.watch(document.querySelector('form')).confirmLeave();});
  await page.getByRole('button',{name:'계속 작성',exact:true}).click();assert.equal(await page.evaluate(()=>leavePromise),false);assert.equal(await dirty(),true);
  assert.equal(await page.locator('[inert]').count(),0);checks.push('confirm-cancel-preserves-input-and-restores-inert');
  await page.evaluate(()=>{document.querySelector('form').addEventListener('submit',e=>e.preventDefault(),{once:true});});
  await page.getByRole('button',{name:'저장',exact:true}).click();await page.waitForFunction(()=>!document.querySelector('form').hasAttribute('aria-busy'));
  assert.equal(await page.locator('[name=evidence]').isEnabled(),true);assert.equal(posts.length,0);checks.push('later-submit-cancellation-restores-form');
  await page.locator('[name=score]').selectOption('8');
  const pending=await page.evaluate(()=>{
    const form=document.querySelector('form');document.querySelector('button[type=submit]').click();
    const result={busy:form.getAttribute('aria-busy'),evidence:form.elements.evidence.disabled,score:form.elements.score.disabled,csrf:form.elements.csrf.disabled};
    form.requestSubmit();return result;
  });
  assert.deepEqual(pending,{busy:'true',evidence:true,score:true,csrf:false});
  await new Promise((resolve,reject)=>{const until=Date.now()+5000;const check=()=>responses.length?resolve():Date.now()>until?reject(new Error('Native POST did not reach server')):setTimeout(check,10);check();});
  responses[0].setHeader('Content-Type','text/html;charset=utf-8');responses[0].end('<!doctype html><title>저장 결과</title><p id="saved">저장 성공</p>');
  await page.waitForURL('**/save');assert.equal(await page.locator('#saved').textContent(),'저장 성공');assert.equal(posts.length,1);
  const sent=posts[0];assert.ok(sent.some(x=>x[0]==='csrf'&&x[1]==='refreshed-test-nonce'));
  assert.ok(sent.some(x=>x[0]==='operation'&&x[1]==='save'),'The clicked submitter remains in the actual native POST');
  assert.ok(sent.some(x=>x[0]==='evidence'&&x[1]==='새 근거'));assert.ok(sent.some(x=>x[0]==='score'&&x[1]==='8'));
  assert.deepEqual(sent.filter(x=>x[0]==='scope').map(x=>x[1]),['a','b']);assert.equal(sent.some(x=>x[0]==='excluded'),false);
  checks.push('real-post-preserves-csrf-submitter-fields-and-multivalue','pending-input-lock-and-duplicate-submit');
  await page.goBack();await page.waitForFunction(()=>OJP.formGuard&&document.querySelector('form'));
  assert.equal(await page.locator('[name=evidence]').isEnabled(),true);assert.equal(await page.getByRole('button',{name:'저장',exact:true}).isEnabled(),true);checks.push('back-navigation-restores-disabled-state');
  await page.evaluate(()=>OJP.formGuard.watch(document.querySelector('form')).markSaved());assert.equal(await dirty(),false);checks.push('explicit-server-save-baseline');
  await page.evaluate(()=>{
   const parent=document.createElement('dialog');parent.id='native-parent';parent.setAttribute('aria-label','보관함');parent.style.cssText='width:320px;height:180px;overflow:hidden;transform:translateY(0)';
   const trigger=document.createElement('button');trigger.type='button';trigger.id='native-confirm-trigger';trigger.textContent='항목 삭제';
   trigger.addEventListener('click',async()=>{window.nestedResult=await OJP.confirm({title:'삭제 확인',confirmLabel:'삭제',cancelLabel:'그대로 두기',destructive:true});});
   parent.append(trigger);document.body.append(parent);parent.showModal();
  });
  const parent=page.getByRole('dialog',{name:'보관함'}),trigger=page.locator('#native-confirm-trigger');
  await trigger.click();const nested=page.getByRole('alertdialog',{name:'삭제 확인'});
  assert.equal(await nested.isVisible(),true);assert.equal(await page.locator('dialog:modal').count(),2);
  await nested.getByRole('button',{name:'삭제',exact:true}).click();assert.equal(await page.evaluate(()=>nestedResult),true);
  assert.equal(await parent.evaluate(el=>el.open&&!el.inert),true);assert.equal(await trigger.evaluate(el=>el===document.activeElement),true);
  assert.equal(await page.locator('.ojp-sheet-native-host').count(),0);checks.push('confirmation-above-transformed-native-modal-and-focus-return');
  await trigger.click();await page.keyboard.press('Escape');assert.equal(await page.evaluate(()=>nestedResult),false);
  assert.equal(await parent.evaluate(el=>el.open&&!el.inert),true);assert.equal(await trigger.evaluate(el=>el===document.activeElement),true);checks.push('nested-escape-keeps-parent-modal-open');
  await trigger.click();await page.locator('.ojp-sheet-native-host').evaluate(el=>el.dispatchEvent(new Event('cancel',{cancelable:true})));
  assert.equal(await page.evaluate(()=>nestedResult),false);assert.equal(await page.locator('.ojp-sheet-native-host').count(),0);
  await parent.evaluate(el=>{el.close();el.remove();});assert.equal(await page.locator('[inert]').count(),0);checks.push('native-cancel-settles-promise-and-restores-page');
  assert.deepEqual(errors,[]);fs.writeFileSync(path.join(out,'results.json'),JSON.stringify({passed:true,checks,errors,scope:'Actual bundled UI and browser-native POST against an isolated loopback server; no production student data.'},null,2)+'\n');
  console.log('Native form guard: '+checks.length+' browser checks passed.');
 }finally{await browser.close();server.closeAllConnections();await new Promise(resolve=>server.close(resolve));}
})().catch(e=>{console.error(e);process.exitCode=1;server.close();});
