// Run: node class-block-form.cjs <evidence-dir>. Uses a loopback server and disposable SQLite for each viewport.
const assert=require('node:assert/strict');
const path=require('node:path');
const fs=require('node:fs/promises');
const http=require('node:http');
const {spawn}=require('node:child_process');
const {createInterface}=require('node:readline');
const {chromium}=require('playwright');

async function exercise({ctx,page,site,out,profile,act}) {
  const edit=site+'/oj-console/classes/205/edit', student=site+'/classes/205';
  await page.goto(edit,{waitUntil:'domcontentloaded'});
  await page.locator('[data-block-tools]:visible').waitFor();
  console.log(profile.name+': editor loaded');
  const root=page.locator('[data-class-blocks]'), dialog=root.locator('dialog');
  const btn=(node,name)=>node.getByRole('button',{name,exact:true});
  const blocks=root.locator('[data-block-list] > li');
  const click=async(node,name)=>act(btn(node,name));
  assert.equal(await blocks.count(),0);
  const add=root.locator('[data-block-add]');
  const pickerOnly=process.argv.includes('--picker-only');
  const outer=page.locator('[name="name"]');
  if(pickerOnly){
    await act(page.locator('summary').filter({hasText:'기본 정보 · 연결 그룹'}));
    await outer.fill('저장 전 수업 이름');
  }
  await act(add);
  const kinds=await dialog.locator('button[data-kind]').evaluateAll(items=>items.map(b=>[b.dataset.kind,b.textContent]));
  for(const [kind,label] of kinds){
    await click(dialog,label);
    const draft=dialog.locator('input.ojp-input').first();
    await draft.fill('초안 '+label);
    let choice;
    if(kind==='problems')choice=dialog.getByRole('checkbox',{name:/문제 301/});
    if(kind==='provider:studio')choice=dialog.locator('[data-ref=r1]');
    if(kind==='provider:third')choice=dialog.locator('[data-ref=r2]');
    if(choice)await choice.check();
    await click(dialog,'활동 종류로 돌아가기');
    assert(await btn(dialog,label).evaluate(e=>e===document.activeElement),'return to '+kind);
    await click(dialog,label);assert.equal(await draft.inputValue(),'초안 '+label);
    if(choice){await choice.waitFor();assert(await choice.isChecked());}
    await page.keyboard.press('Escape');
    assert(await btn(dialog,label).evaluate(e=>e===document.activeElement),'Escape to '+kind);
  }
  await page.keyboard.press('Escape');assert(await add.evaluate(e=>e===document.activeElement));
  assert.equal(await blocks.count(),0,'back and cancel never apply drafts');
  if(pickerOnly){
    await act(add);
    await click(dialog,'활동 실습실');
    await page.goBack();await btn(dialog,'활동 실습실').waitFor();
    assert(await btn(dialog,'활동 실습실').evaluate(e=>e===document.activeElement));
    await page.goBack();await dialog.waitFor({state:'hidden'});
    assert.equal(page.url(),edit);assert.equal(await outer.inputValue(),'저장 전 수업 이름');
    return {...profile,kinds:kinds.map(k=>k[0]),draftsPreserved:true,outerFormPreserved:true};
  }
  await click(root,'차시 구분 추가');
  await dialog.getByLabel('차시 제목').fill('1차시 · 관측');
  await click(dialog,'구성에 반영');
  await click(root,'문제 묶음 만들기');
  await dialog.getByLabel('묶음 이름').fill('조건 읽기');
  await act(dialog.getByRole('checkbox',{name:/문제 301/}));
  await act(dialog.getByRole('checkbox',{name:/문제 303/}));
  await click(dialog,'구성에 반영');
  await click(root,'활동 추가');
  await click(dialog,'활동 실습실');
  await act(dialog.locator('input[data-ref="r1"]'));
  await act(dialog.locator('input[data-ref="r2"]'));
  await dialog.getByLabel('활동 제목 (선택)').fill('그룹별 관측');
  await click(dialog,'선택한 원본 연결');
  await click(root,'활동 추가');
  await click(dialog,'결과 확인');
  await click(dialog,'구성에 반영');
  await act(blocks.nth(2).getByRole('button',{name:/위로 이동$/}));
  const expected=['1차시 · 관측','그룹별 관측','조건 읽기','영역별 풀이 결과'];
  const ordered=p=>p.locator('[data-block-list] > li .ojp-block-main > strong').allTextContents();
  assert.deepEqual(await ordered(page),expected);
  const before=JSON.parse(await root.locator('[name=class_blocks]').inputValue());
  assert.deepEqual(before.map(b=>b.type),['unit','activity','problems','results']);
  const posts=[];
  page.on('request',r=>{if(r.method()==='POST') posts.push(r.url());});
  const [reply]=await Promise.all([
    page.waitForResponse(r=>r.url()===site+'/action' && r.request().method()==='POST'),
    click(page,'수업 저장')
  ]);
  assert.equal(reply.status(),303); assert.deepEqual(posts,[site+'/action']);
  console.log(profile.name+': POST 303');
  const fields=new URLSearchParams(reply.request().postData());
  assert.equal(fields.get('workspace_revision'),'0'); assert.deepEqual(JSON.parse(fields.get('class_blocks')),before);
  await page.locator('input[name="workspace_revision"][value="1"]').waitFor({state:'attached'});
  assert.equal(page.url(),edit);

  const reopened=await ctx.newPage();
  const errors=[];
  reopened.on('pageerror',e=>errors.push(e.message));
  try {
    await reopened.goto(edit,{waitUntil:'domcontentloaded'});
    await reopened.locator('[data-block-tools]:visible').waitFor();
    assert.deepEqual(await ordered(reopened),expected);
    assert.deepEqual(JSON.parse(await reopened.locator('[name=class_blocks]').inputValue()),before);
    assert.equal(await reopened.locator('[name=workspace_revision]').inputValue(),'1');
    const measure=()=>reopened.evaluate(()=>({viewport:innerWidth,content:document.documentElement.scrollWidth}));
    const editorDimensions=await measure();
    assert(editorDimensions.content<=editorDimensions.viewport+1,JSON.stringify(editorDimensions));
    await reopened.locator('[data-class-blocks]').screenshot({path:path.join(out,profile.name+'-reopened.png'),animations:'disabled'});
    await reopened.goto(student,{waitUntil:'domcontentloaded'});
    const main=reopened.locator('.ojp-class-workspace');
    assert.deepEqual(await main.locator('a[href^="/one/"]').evaluateAll(a=>a.map(n=>n.pathname)),['/one/studio/r1']);
    assert.equal(await main.getByText('나반 전용 실험 기록').count(),0);
    await act(main.locator('summary').filter({hasText:'조건 읽기'}));
    assert(await main.locator('a[href="/submit/301?class_id=205"]').isVisible());
    assert.equal(await main.locator('a[href="/submit/303?class_id=205"]').count(),0);
    assert.equal(await main.getByRole('heading',{name:'그 밖의 수업 문제'}).count(),0);
    assert.equal(await main.locator('a[href="/submit/304?class_id=205"]').count(),0,'unplaced problem has no student submission link');
    await act(main.locator('summary').filter({hasText:'내 풀이 결과'}));
    assert.match(await main.innerText(),/조건 읽기 · \d+\/1 해결/);
    const studentDimensions=await measure();
    assert(studentDimensions.content<=studentDimensions.viewport+1,JSON.stringify(studentDimensions));
    await reopened.screenshot({path:path.join(out,profile.name+'-student.png'),fullPage:true,animations:'disabled'});
    assert.deepEqual(errors,[]);
    return {...profile,postStatus:reply.status(),postCount:posts.length,revision:1,order:expected,
      studentRefs:['/one/studio/r1'],editorDimensions,studentDimensions};
  } finally {await reopened.close();}
}

async function run(browser,out,profile) {
  const root=path.resolve(__dirname,'../../oj-integration-rebuild/oj-platform');
  const php=spawn(process.env.OJ_PHP || 'php',['-d','extension=pdo_sqlite',path.join(root,'tests/Visual/class-workspace-render.php')],
    {env:{...process.env,OJ_CLASS_BLOCK_DOM:'1'},stdio:['pipe','pipe','inherit'],windowsHide:true});
  const done=new Promise((resolve,reject)=>{php.on('error',reject);php.on('close',resolve);});
  const reader=createInterface({input:php.stdout})[Symbol.asyncIterator]();
  const errors=[];let site;
  const server=http.createServer(async(req,res)=>{
    try {
      const url=new URL(req.url,site);
      if(url.pathname.startsWith('/resources/')){
        const file=path.resolve(root,'.'+url.pathname);
        assert(file.startsWith(path.join(root,'resources')+path.sep));
        const mime={'.css':'text/css','.js':'application/javascript','.svg':'image/svg+xml','.woff2':'font/woff2'}[path.extname(file)];
        assert(mime);
        const bytes=await fs.readFile(file);
        res.writeHead(200,{'Content-Type':mime});res.end(bytes);return;
      }
      if(url.pathname==='/favicon.ico'){res.writeHead(204);res.end();return;}
      assert(['/oj-console/classes/205/edit','/classes/205','/action'].includes(url.pathname),url.pathname);
      console.log(profile.name+': '+req.method+' '+url.pathname+(url.search?' (picker)':''));
      let body='';for await(const chunk of req) body+=chunk;
      php.stdin.write(JSON.stringify({url:url.href,body})+'\n');
      const line=await reader.next();assert(!line.done,'PHP fixture exited');
      const result=JSON.parse(line.value);
      if(result.location)res.writeHead(303,{Location:result.location});
      else res.writeHead(200,{'Content-Type':url.searchParams.has('class_picker')?'application/json; charset=utf-8':'text/html; charset=utf-8','Cache-Control':'no-store'});
      res.end(result.body);
    }catch(e){errors.push(String(e));console.error(e);res.writeHead(500);res.end('Fixture error');}
  });
  const touch=profile.name!=='desktop';
  const ctx=await browser.newContext({viewport:{width:profile.width,height:profile.height},hasTouch:touch,isMobile:touch,
    locale:'ko-KR',colorScheme:profile.theme,serviceWorkers:'block'});
  ctx.setDefaultTimeout(30000);ctx.setDefaultNavigationTimeout(90000);
  try {
    await new Promise((resolve,reject)=>server.once('error',reject).listen(0,'127.0.0.1',resolve));
    site='http://127.0.0.1:'+server.address().port;
    const ready=await fetch(site+'/oj-console/classes/205/edit',{signal:AbortSignal.timeout(60000)});
    assert.equal(ready.status,200);assert((await ready.text()).includes('data-class-blocks'));
    console.log(profile.name+': local PHP fixture ready');
    await ctx.route('**/*',route=>{
      if(new URL(route.request().url()).origin===site)return route.continue();
      errors.push('Non-local request');return route.abort();
    });
    ctx.on('page',p=>p.on('pageerror',e=>errors.push(e.message)));
    const page=await ctx.newPage();
    const result=await exercise({ctx,page,site,out,profile,act:loc=>touch?loc.tap():loc.click()});
    assert.deepEqual(errors,[]);return result;
  }finally{
    php.stdin.end();const timer=setTimeout(()=>php.kill(),5000);
    try {await done;}finally{clearTimeout(timer);}
    server.closeAllConnections();await new Promise(r=>server.close(r));await ctx.close();
  }
}

(async()=>{
  assert(process.argv[2],'Provide an evidence directory.');
  const out=path.resolve(process.argv[2]);await fs.mkdir(out,{recursive:true});
  const browser=await chromium.launch(process.env.OJ_CHROME?{executablePath:process.env.OJ_CHROME}:{});
  try {
    const results=[];
    for(const profile of [{name:'desktop',width:1440,height:900,theme:'light'},{name:'mobile',width:390,height:844,theme:'dark'},
      {name:'narrow',width:320,height:740,theme:'light'}]){
      results.push(await run(browser,out,profile));console.log(profile.name+': PASS');
    }
    await fs.writeFile(path.join(out,'result.json'),JSON.stringify({browser:browser.version(),results},null,2)+'\n');
  }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
