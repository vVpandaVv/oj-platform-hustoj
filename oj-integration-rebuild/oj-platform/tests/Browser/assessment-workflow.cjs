'use strict';
const { spawn } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(__dirname, '../..');
const output = process.argv[2] ? path.resolve(process.argv[2]) : path.join(root, 'tests/.artifacts/assessment-workflow');
fs.mkdirSync(output, { recursive: true });
const php = spawn(process.env.PHP_BINARY || 'D:/php/php.exe', [path.join(root, 'tests/Visual/assessment-workflow-render.php')], { cwd: root, stdio: ['pipe', 'pipe', 'pipe'] });
let buffer = '', stderr = '', queue = [], checks = 0;
php.stderr.on('data', chunk => { stderr += chunk; });
php.stdout.on('data', chunk => {
  buffer += chunk;
  while (buffer.includes('\n')) {
    const end = buffer.indexOf('\n'), line = buffer.slice(0, end); buffer = buffer.slice(end + 1);
    const next = queue.shift(); if (next) { try { next.resolve(JSON.parse(line)); } catch (error) { next.reject(error); } }
  }
});
php.on('exit', code => { if (code) { queue.splice(0).forEach(item => item.reject(new Error(stderr || 'Fixture exited'))); } });
function fixture(data) { return new Promise((resolve, reject) => { queue.push({ resolve, reject }); php.stdin.write(JSON.stringify(data) + '\n'); }); }
function check(condition, message) { assert.ok(condition, message); ++checks; }
let browser;
(async () => {
  browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL || 'chrome', headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  let actor = 10, holdResponse = false, releaseResponse = null;
  await context.route('**/*', async route => {
    const request = route.request(), url = new URL(request.url());
    if (url.pathname.startsWith('/resources/')) {
      const file = path.join(root, decodeURIComponent(url.pathname));
      if (!file.startsWith(root + path.sep) || !fs.existsSync(file)) { return route.fulfill({ status: 204, body: '' }); }
      const extension = path.extname(file);
      return route.fulfill({ contentType: extension === '.js' ? 'text/javascript' : extension === '.css' ? 'text/css' : extension === '.svg' ? 'image/svg+xml' : 'application/octet-stream', body: fs.readFileSync(file) });
    }
    const response = await fixture({ url: request.url(), body: request.postData(), actor });
    if (holdResponse && url.pathname === '/action') { holdResponse = false; await new Promise(resolve => { releaseResponse = resolve; }); }
    await route.fulfill({ status: response.status, headers: response.headers, body: response.body });
  });
  const page = await context.newPage(), errors = [];
  page.on('pageerror', error => errors.push(error.message));
  const base = 'https://workflow.test/oj-console/assessments/workbench?source=fixture&evaluation=1&assignment=1&student=';
  await page.goto(base + '20'); await page.locator('[data-af-review] fieldset').first().waitFor();
  check(await page.getByRole('button', { name: '피드백 일괄 생성', exact: true }).isVisible(), 'bulk generation is discoverable before selecting a student');
  check(await page.getByRole('button', { name: '피드백 일괄 승인', exact: true }).isDisabled(), 'bulk approval requires an explicit student selection');
  check(await page.locator('[data-af-batch]').evaluate(node => Boolean(node.compareDocumentPosition(document.querySelector('.ojp-af__body')) & Node.DOCUMENT_POSITION_FOLLOWING)), 'bulk tools precede the long student work area');
  for (const width of [1440, 1024, 768, 390, 320]) {
    await page.setViewportSize({ width, height: 900 });
    for (const scheme of ['light', 'dark']) {
      await page.evaluate(scheme => document.documentElement.dataset.ojpScheme = scheme, scheme);
      check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `${width}/${scheme}: no document horizontal overflow`);
      const pane = await page.locator('[data-af-review]').boundingBox();
      check(pane && pane.width >= 250 && pane.x >= 0 && pane.x + pane.width <= width + 1, `${width}/${scheme}: grading pane readable`);
    }
  }
  await page.setViewportSize({ width: 1440, height: 1000 });
  await page.evaluate(() => document.documentElement.dataset.ojpScheme = 'light');
  await page.getByRole('button', { name: '학생 명단 접기', exact: true }).click();
  check(await page.locator('[data-af-roster]').isHidden(), 'roster can collapse independently');
  await page.getByRole('button', { name: '학생 명단 펼치기', exact: true }).click();
  const criteria = page.locator('[data-af-review] fieldset');
  const zero = criteria.nth(0).locator('[data-af-level="zero"]');
  check((await zero.textContent()).includes('0점 · 미도달') && (await zero.textContent()).includes('설명하지 못한다'), 'every rubric level shows its score, label and criterion text');
  await zero.click();
  check(await zero.getAttribute('aria-checked') === 'true', 'the chosen rubric level is marked as selected');
  await criteria.nth(0).locator('textarea').fill('제출에서 설명을 확인하지 못함');
  await criteria.nth(1).locator('input[type=number]').fill('1.5');
  await criteria.nth(1).locator('textarea').fill('실행 결과 일부 해석');
  holdResponse = true;
  await page.getByRole('button', { name: '교사 초안 저장', exact: true }).click();
  await page.waitForFunction(() => document.querySelector('[data-af-review] textarea').disabled);
  check(await criteria.nth(1).locator('input[type=number]').isDisabled(), 'Pending save locks edits so later input cannot be lost.');
  check(!(await page.locator('[data-af-transport] input[name="_oj_nonce"]').isDisabled()), 'Hidden CSRF transport stays enabled.');
  while (!releaseResponse) { await new Promise(resolve => setTimeout(resolve, 10)); }
  releaseResponse();
  await page.locator('[data-af-summary]').filter({ hasText: '저장 1판' }).waitFor();
  check(!(await criteria.nth(1).locator('input[type=number]').isDisabled()), 'Saved controls become editable again.');
  await page.getByRole('button', { name: '점수 확정', exact: true }).click();
  await page.locator('.ojp-af__score').filter({ hasText: '확정 1.5 / 15' }).waitFor(); ++checks;
  await page.getByRole('button', { name: '특기사항', exact: true }).click();
  await page.getByRole('button', { name: '특기사항 AI 초안 생성', exact: true }).click();
  await page.getByRole('button', { name: '동의하고 초안 생성', exact: true }).click();
  await page.locator('textarea[aria-label="특기사항 초안"]').filter({ visible: true }).waitFor();
  await page.waitForFunction(() => document.querySelector('textarea[aria-label="특기사항 초안"]').value.includes('실행 결과'));
  await page.getByRole('button', { name: '이 초안 승인', exact: true }).click();
  await page.getByText('현재 근거의 승인판이 있습니다.', { exact: true }).waitFor(); ++checks;
  await page.getByRole('button', { name: '보고서', exact: true }).click();
  await page.getByLabel('김가람 일괄 대상', { exact: true }).check();
  await page.getByLabel('이하늘 일괄 대상', { exact: true }).check();
  await page.getByRole('button', { name: '보고서 일괄 생성', exact: true }).click();
  await page.getByRole('button', { name: '확인한 2명 실행', exact: true }).waitFor();
  await page.getByLabel('승인 피드백', { exact: true }).check();
  check(await page.getByRole('button', { name: '확인한 2명 실행', exact: true }).count() === 0, 'changing approved document inclusion cancels the old batch preview');
  await page.getByLabel('승인 피드백', { exact: true }).uncheck();
  await page.getByLabel('승인 특기사항', { exact: true }).check();
  await page.getByRole('button', { name: '보고서 AI 초안 생성', exact: true }).click();
  await page.getByRole('button', { name: '동의하고 초안 생성', exact: true }).click();
  await page.waitForFunction(() => document.querySelector('textarea[aria-label="보고서 초안"]').value.includes('평가 보고서'));
  await page.getByRole('button', { name: '이 초안 승인', exact: true }).click();
  await page.getByText('현재 근거의 승인판이 있습니다.', { exact: true }).waitFor(); ++checks;
  await page.getByRole('button', { name: '공개', exact: true }).click();
  await page.getByLabel('승인 보고서', { exact: true }).check();
  await page.getByRole('button', { name: '선택한 승인판 공개', exact: true }).click();
  await page.getByText(/현재 공개일/).waitFor(); ++checks;
  actor = 20;
  await page.goto('https://workflow.test/assessments/result?source=fixture&evaluation=1&assignment=1&student=21');
  check(await page.locator('.ojp-report-sheet').innerText().then(text => text.includes('1.5') && text.includes('평가 보고서') && !text.includes('채점 근거')), 'student sees only own selected published snapshot even with peer query id');
  check(await page.locator('[data-af-initial]').count() === 0, 'student document contains no private teacher state');
  actor = 10;
  await page.goto(base + '20');
  await page.getByRole('button', { name: '피드백', exact: true }).click();
  await page.getByLabel('피드백 초안', { exact: true }).fill('학생20 브라우저 초안');
  await page.getByRole('link', { name: '이하늘', exact: true }).click();
  await page.getByRole('button', { name: '피드백', exact: true }).click();
  check(await page.getByLabel('피드백 초안', { exact: true }).inputValue() === '', 'draft is isolated by student');
  await page.getByRole('link', { name: '김가람', exact: true }).click();
  await page.getByRole('button', { name: '피드백', exact: true }).click();
  check(await page.getByLabel('피드백 초안', { exact: true }).inputValue() === '학생20 브라우저 초안', 'student draft restores after navigation');
  await fixture({ control: { revision: 'source-2' } });
  await page.getByRole('button', { name: '초안 저장', exact: true }).click();
  await page.locator('[data-af-status]').filter({ hasText: '판이 바뀌었습니다' }).waitFor();
  check(await page.getByLabel('피드백 초안', { exact: true }).inputValue() === '학생20 브라우저 초안', 'revision conflict retains typed draft');
  await fixture({ control: { revision: 'source-1' } });
  await page.reload();
  await page.getByRole('button', { name: '피드백', exact: true }).click();
  await page.getByRole('button', { name: '초안 저장', exact: true }).click();
  await page.locator('[data-af-status]').filter({ hasText: '서버에 저장했습니다' }).waitFor();
  await page.getByRole('button', { name: '저장 후 다음 학생', exact: true }).click();
  await page.waitForURL('**student=21'); ++checks;
  await page.getByLabel('김가람 일괄 대상', { exact: true }).check();
  await page.getByLabel('이하늘 일괄 대상', { exact: true }).check();
  await page.getByLabel('일괄 문서 종류', { exact: true }).selectOption('feedback');
  await page.getByRole('button', { name: '피드백 일괄 승인', exact: true }).click();
  await page.getByRole('button', { name: '확인한 2명 실행', exact: true }).click();
  await page.locator('[data-af-status]').filter({ hasText: '성공 1 · 실패/미확인 1' }).waitFor(); ++checks;
  await page.getByRole('button', { name: '실패 항목만 같은 요청으로 재시도', exact: true }).click();
  await page.locator('[data-af-status]').filter({ hasText: '일괄 처리 1/1' }).waitFor();
  check(await page.locator('[data-af-status]').innerText().then(text => text.includes('실패/미확인 1')), 'retry processes only failed students and retains per-student result');
  await page.screenshot({ path: path.join(output, 'workbench-1440.png'), fullPage: true });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.getByRole('button', { name: '제출·근거', exact: true }).click();
  check(await page.locator('[data-af-evidence]').isVisible() && await page.locator('[data-af-review]').isHidden(), 'narrow viewport switches evidence and review without losing state');
  await page.getByRole('button', { name: '학생', exact: true }).click();
  check(await page.locator('[data-af-roster]').isVisible(), 'narrow roster is reachable');
  await page.getByRole('button', { name: '루브릭·문서', exact: true }).click();
  await page.screenshot({ path: path.join(output, 'workbench-390.png'), fullPage: true });
  check(errors.length === 0, 'no browser runtime exceptions: ' + errors.join('; '));
  fs.writeFileSync(path.join(output, 'results.json'), JSON.stringify({ checks, passed: true, viewportThemes: 10, scope: 'Production PHP service/action/page/shell and JavaScript with isolated test source, memory store and synthetic AI. No live student or external AI calls.' }, null, 2));
  console.log(`Assessment workflow browser: ${checks} checks passed.`);
})().catch(error => { console.error(error.stack); if (stderr) console.error(stderr); process.exitCode = 1; }).finally(async () => { php.kill(); if (browser) await browser.close(); });
