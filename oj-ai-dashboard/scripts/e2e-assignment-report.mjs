import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {once} from 'node:events';
import {createInterface} from 'node:readline';
import {readFile} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';
import {loadPlaywright, browserLaunchOptions} from './lib/playwright-runtime.mjs';

const file = relative => fileURLToPath(new URL('../' + relative, import.meta.url));
const child = spawn(process.env.OJAI_PHP || 'php', ['-d','extension=pdo_sqlite',file('tests/integration/assignment-report.php'),'--bridge'],
  {stdio:['pipe','pipe','inherit'], windowsHide:true});
const exited = once(child, 'close');
const lines = createInterface({input:child.stdout})[Symbol.asyncIterator]();
async function read() {
  for (;;) {
    const {value,done} = await lines.next();
    if (done) throw Error('SQL fixture closed');
    if (value.startsWith('{')) return JSON.parse(value);
  }
}
let browser;
try {
  const {markup} = await read();
  const {chromium} = await loadPlaywright();
  browser = await chromium.launch(browserLaunchOptions());
  const html = (await readFile(file('tests/fixtures/report-dashboard-visual.html'),'utf8'))
    .replace('assignment-report-1','A'.repeat(26)).replace('visual-rest-nonce','valid-g4-note-revision-nonce')
    .replace('<div class="oj-ai-report__list"', '<button data-action="assignment-record" hidden>배포 보고서 열기</button>' + markup + '<div class="oj-ai-report__list"')
    .replace('<script src="../../resources/js/report-dashboard.js">', `<script>
      const readDashboard=window.fetch;
      window.fetch=async (url, options={})=>{
        if (!url.includes('/reports/assignments/')) return readDashboard(url,options);
        const u=new URL(url,location.href), parts=u.pathname.split('/');
        const out=await window.callRecord([parts.pop(),JSON.parse(options.body||'{}'),42,Object.fromEntries(u.searchParams),parts.pop(),options.headers['X-WP-Nonce']]);
        return {ok:out.status===200,status:out.status,json:async()=>out};
      };
    </script><script src="../../resources/js/report-dashboard.js">`);
  const page = await browser.newPage({viewport:{width:1100,height:800}});
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.exposeFunction('callRecord', async args => {child.stdin.write(JSON.stringify(args)+'\n'); return read();});
  await page.route('**/*', async route => {
    const url = new URL(route.request().url());
    if (url.hostname !== 'report.test') return route.abort();
    if (url.pathname === '/') return route.fulfill({contentType:'text/html;charset=utf-8',body:html});
    if (!/^\/resources\/(js|css|icons)\/[a-z0-9.-]+$/.test(url.pathname)) return route.abort();
    await route.fulfill({path:file(url.pathname.slice(1))});
  });
  await page.goto('https://report.test/');
  const button = name=>page.getByRole('button',{name,exact:true});
  await button('분수 비교 활동지').click();
  await button('2학년 1반 8월 배포').click();
  await button('배포 보고서 열기').click();
  const auto = page.locator('[data-record-setting]');
  await auto.locator('summary').click();
  assert.match(await auto.locator('summary').innerText(), /꺼짐/);
  await button('이 배포에서 켜기').click();
  await button('계속 편집').click();
  assert.match(await auto.locator('summary').innerText(), /꺼짐/);
  await button('이 배포에서 켜기').click();
  await button('자동 준비 켜기').click();
  await page.waitForFunction(()=>document.querySelector('[data-auto-state]').textContent==='켜짐');
  await button('활동 근거로 초안 채우기').click();
  const field = name=>page.getByLabel(name,{exact:true});
  await page.waitForFunction(()=>document.querySelector('textarea[name=evidence]').value.includes('실제 답안 3'));
  const evidence = await field('활동 결과와 근거').inputValue();
  assert.match(evidence,/미제출 1명/); assert.doesNotMatch(evidence,/PENDING-FEEDBACK|EXCLUDED-NOTE/);
  await field('관찰한 점').fill('저장한 교사 관찰');
  await field('다음 수업에서 보완할 점').fill('근거 비교');
  await button('보고서 저장').click();
  await page.waitForFunction(()=>document.querySelector('[data-record-status]').textContent.includes('교사용 저장본'));
  await button('닫기').click();
  await page.reload();
  await button('배포 보고서 열기').click();
  await page.waitForFunction(()=>document.querySelector('textarea[name=observations]').value==='저장한 교사 관찰');
  await auto.locator('summary').click();
  assert.match(await auto.locator('summary').innerText(), /켜짐/);
  await button('실패한 초안 다시 요청').click();
  await button('재시도 확인').click();
  await button('자동 준비 끄기').click();
  await page.waitForFunction(()=>document.querySelector('[data-auto-state]').textContent==='꺼짐');
  await page.setViewportSize({width:390,height:844});
  assert.ok(await page.locator('dialog[open]').evaluate(el=>el.scrollWidth<=el.clientWidth+1));
  await field('관찰한 점').fill('아직 저장하지 않은 관찰');
  const download = page.waitForEvent('download');
  await button('저장본 내려받기').click();
  const stream = await (await download).createReadStream(), chunks=[];
  for await (const chunk of stream) chunks.push(chunk);
  const text = Buffer.concat(chunks).toString('utf8');
  assert.match(text,/저장한 교사 관찰/); assert.doesNotMatch(text,/아직 저장하지 않은 관찰/);
  await page.keyboard.press('Escape');
  await button('계속 편집').waitFor();
  assert.equal(await button('계속 편집').evaluate(el=>el===document.activeElement),true);
  await page.keyboard.press('Escape');
  assert.equal(await field('관찰한 점').inputValue(),'아직 저장하지 않은 관찰');
  await button('닫기').click();
  await button('변경 내용 버리고 닫기').click();
  assert.equal(await page.locator('dialog[open]').count(),0);
  assert.deepEqual(errors,[]);
  console.log('Assignment report browser/REST/SQLite: draft, edit, save, reopen, saved TXT and mobile layout passed.');
} finally {
  if (browser) await browser.close();
  child.stdin.end();
  await exited;
}
