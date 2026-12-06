// NODE_PATH may point to an existing Playwright installation. Each run owns its loopback server and SQLite fixture.
const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const fs = require('node:fs/promises');
const path = require('node:path');
const readline = require('node:readline');
const http = require('node:http');
const {chromium} = require('playwright');

const root = path.resolve(__dirname, '../..');
const out = path.resolve(process.argv[2] || '.');
const title = '심화 탐구 · ' + 'EnvironmentalMonitoring'.repeat(4);
const profiles = [
  {name:'desktop', width:1440, height:900},
  {name:'mobile', width:390, height:844},
  {name:'narrow', width:320, height:740},
];

async function run(browser, profile) {
  const {name,width,height} = profile;
  const touch = name !== 'desktop';
  const ctx = await browser.newContext({viewport:{width,height}, isMobile:touch, hasTouch:touch, locale:'ko-KR', deviceScaleFactor:1});
  const php = spawn(process.env.OJ_PHP || 'php', ['-d','extension=pdo_sqlite',path.join(__dirname,'class-workspace-render.php')],
    {stdio:['pipe','pipe','inherit'],windowsHide:true});
  const lines = readline.createInterface({input:php.stdout})[Symbol.asyncIterator]();
  const done = new Promise((resolve,reject) => {php.on('error',reject);php.on('close',resolve);});
  const page = await ctx.newPage();
  page.setDefaultTimeout(12000);
  const errors = [], measurements = [];
  let site;
  const server=http.createServer(async (request,response) => {
    try {
      const url=new URL(request.url,site);
      if(url.pathname.startsWith('/resources/')) {
        const file=path.resolve(root,'.'+url.pathname);
        assert(file.startsWith(path.join(root,'resources')+path.sep));
        const mime={'.css':'text/css','.svg':'image/svg+xml','.woff2':'font/woff2','.js':'application/javascript'}[path.extname(file)];
        assert(mime);
        response.writeHead(200,{'Content-Type':mime});
        response.end(await fs.readFile(file)); return;
      }
      assert(['/oj-console/classes/205/edit','/classes/205','/action'].includes(url.pathname),url.pathname);
      let body='';
      for await(const chunk of request) body+=chunk;
      php.stdin.write(JSON.stringify({url:url.href,body})+'\n');
      const result=await lines.next();
      if(result.done) throw Error('PHP renderer exited');
      const reply=JSON.parse(result.value);
      if(reply.location) response.writeHead(303,{Location:reply.location});
      else response.writeHead(200,{'Content-Type':'text/html; charset=utf-8'});
      response.end(reply.body);
    } catch(e) {errors.push(String(e)); response.statusCode=500; response.end('Fixture error');}
  });
  page.on('pageerror',e => errors.push(e.message));
  await ctx.tracing.start({screenshots:true,snapshots:true,sources:true});
  try {
    await new Promise((resolve,reject)=>server.once('error',reject).listen(0,'127.0.0.1',resolve));
    site='http://127.0.0.1:'+server.address().port;
    await ctx.route('**/*',route => {
      if(new URL(route.request().url()).origin===site) return route.continue();
      errors.push('Non-local resource'); return route.abort();
    });
    const act = async loc => touch ? loc.tap() : loc.click();
    const saved = async (loc,revision) => {
      await act(loc);
      await page.locator('input[name="workspace_revision"][value="'+revision+'"]').waitFor({state:'attached'});
    };
    const capture = async (state,focus) => {
      await page.evaluate(()=>document.fonts.ready);
      if (focus && state==='selection') await focus.scrollIntoViewIfNeeded();
      else await page.evaluate(()=>window.scrollTo({top:0,behavior:'instant'}));
      const dimensions = await page.evaluate(()=>{
        const workspace=document.querySelector('.ojp-class-workspace');
        const bad=[];
        for (const el of workspace.querySelectorAll('label, legend, input:not([type=hidden]), button, select, .ojp-ws-tools a, .ojp-ws-meta, h1, h2, .ojp-check strong, .ojp-check small')) {
          const r=el.getBoundingClientRect();
          if (r.width && (r.right > innerWidth+1 || r.left < -1)) bad.push([el.tagName,el.textContent.slice(0,32),r.left,r.right]);
        }
        const tables=[...workspace.querySelectorAll('.ojp-ws-problems')].map(table=>{
          const wrap=table.parentElement;
          return {visible:wrap.clientWidth,content:wrap.scrollWidth};
        });
        return {viewport:innerWidth,document:document.documentElement.scrollWidth,client:document.documentElement.clientWidth,overflowing:bad,tables};
      });
      measurements.push({state,...dimensions});
      await page.screenshot({path:path.join(out,name+'-'+state+'.png'),fullPage:state!=='selection',animations:'disabled'});
      assert.equal(dimensions.client,width,JSON.stringify(dimensions));
      assert(dimensions.document<=width+1 && dimensions.overflowing.length===0,JSON.stringify(dimensions));
      for(const t of dimensions.tables) assert(t.content<=t.visible+1,JSON.stringify(t));
    };
    await page.goto(site+'/oj-console/classes/205/edit?workspace=1');
    const tools = page.getByRole('navigation',{name:'자료 제공 도구'});
    assert.equal(await tools.getByRole('link').count(),3);
    const other=tools.getByRole('link',{name:'함께 읽기'});
    if(touch) await other.tap(); else {await other.focus();await other.press('Enter');}
    await page.locator('nav[aria-label="자료 제공 도구"] a[aria-current="page"]').filter({hasText:'함께 읽기'}).waitFor();
    const choices = page.getByRole('group',{name:'활동 선택'});
    assert.equal(await choices.locator('select').count(),0);
    const first = choices.getByRole('checkbox',{name:/온도 센서 데이터 해석/});
    assert.match(await first.locator('..').innerText(),/환경 관측 \/ 3장 · 대상: 한빛중 2학년 가반 · 마감 2026-12-04 17:00:00/);
    const problem = page.getByRole('checkbox',{name:/문제 301 · 입출력과 조건 분기/});
    assert.match(await problem.locator('..').innerText(), /공개 시작 2026-11-01 09:00:00 · 공개 종료 2026-12-15 18:00:00/);
    await act(problem);
    if(touch) await first.tap(); else {await first.focus();await first.press('Space');}
    await act(choices.getByRole('checkbox',{name:/나반 전용/}));
    await act(choices.getByRole('checkbox',{name:/공통 관찰 일지/}));
    assert.equal(await choices.locator('input:checked').count(),3);
    await page.locator('[name=new_title]').fill(title);
    await capture('selection',choices);
    const saveButton=()=>page.getByRole('button',{name:'자료 구성 저장',exact:true});
    const move=value=>page.locator('button[name=workspace_move][value="'+value+'"]');
    await saved(saveButton(),1);
    assert.equal(await tools.locator('a[aria-current="page"]').innerText(),'함께 읽기');
    assert.equal(await move('i0:0:up').isDisabled(),true);
    await saved(move('i0:3:up'),2);
    await saved(move('i0:2:up'),3);
    await saved(move('i0:1:down'),4);
    await saved(move('i0:2:up'),5);
    await act(page.getByRole('checkbox',{name:/문제 304/}));
    await page.locator('[name=new_title]').fill('시작 문제');
    await saved(saveButton(),6);
    await saved(move('s:1:up'),7);
    const order=page.locator('.ojp-ws-order').nth(1);
    assert.deepEqual(await order.locator('a').evaluateAll(els=>els.map(e=>e.pathname)),['/one/other/generic','/one/other/r1','/one/other/r2']);
    await capture('editor',order);
    await order.scrollIntoViewIfNeeded();
    await page.screenshot({path:path.join(out,name+'-order.png'),animations:'disabled'});
    await page.goto(site+'/classes/205');
    const main=page.locator('.ojp-class-workspace');
    assert.deepEqual(await main.locator('section h2').allTextContents(),['수업 순서','1차시 · '+title]);
    assert.match(await main.locator('summary').first().innerText(),/시작 문제/);
    await main.locator('summary').filter({hasText:'수업 문제'}).first().click();
    assert.deepEqual(await main.locator('a[href^="/one/"]').evaluateAll(els=>els.map(e=>e.pathname)),['/one/other/generic','/one/other/r1']);
    assert.equal(await main.getByText('나반 전용 실험 기록').count(),0);
    assert.equal(await main.locator('a[href="/submit/301?class_id=205"]').count(),1);
    assert.match(await main.innerText(),/문제 301 · 입출력과 조건 분기/);
    await capture('student');
    await main.locator('a[href="/one/other/r1"]').scrollIntoViewIfNeeded();
    await page.screenshot({path:path.join(out,name+'-student-detail.png'),animations:'disabled'});
    assert.deepEqual(errors,[]);
    return {name,width,height,measurements};
  } finally {
    await ctx.tracing.stop({path:path.join(out,name+'-trace.zip')});
    php.stdin.end();
    await done;
    await ctx.close();
    if(server.listening) await new Promise(resolve=>server.close(resolve));
  }
}

(async()=>{
  await fs.mkdir(out,{recursive:true});
  const browser=await chromium.launch(process.env.OJ_CHROME ? {executablePath:process.env.OJ_CHROME} : {});
  try {
    const results=[];
    for (const profile of profiles) {results.push(await run(browser,profile));console.log(profile.name+': PASS');}
    await fs.writeFile(path.join(out,'result.json'),JSON.stringify({browser:browser.version(),results},null,2)+'\n');
  } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
