import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFile, mkdir } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { browserLaunchOptions, loadPlaywright } from './lib/playwright-runtime.mjs';
import { installBulkFixture } from '../tests/fixtures/submission-bulk-review-report.mjs';

const root = new URL('../', import.meta.url);
const markup = execFileSync(process.env.OJAI_PHP || 'php', ['tests/Contract/submission-bulk-review-report.php'], {
  cwd: fileURLToPath(root), env: { ...process.env, OJAI_BULK_FIXTURE: '1' }, encoding: 'utf8', maxBuffer: 1024 * 1024,
});
const html = `<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/resources/css/admin-shell.css"><link rel="stylesheet" href="/resources/css/submission-evaluation-review-workbench.css"><link rel="stylesheet" href="/resources/css/worksheet-workflow.css">
<style>body{margin:0;font:14px Arial,"Malgun Gothic",sans-serif;background:#fff}main{max-width:1280px;margin:auto;padding:20px}.oj-ai-icon{width:18px;height:18px;display:inline-block;vertical-align:middle;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round;pointer-events:none}@media(max-width:600px){main{padding:8px}}</style></head>
<body><main id="fixture" class="oj-ai-assessment-surface">${markup}</main><script>const app=document.querySelector('#oj-ai-submission-review-app');document.querySelector('#fixture').replaceChildren(app);app.dataset.iconSprite='/resources/icons/lucide.svg';</script>
<script src="/resources/js/worksheet-workflow.js"></script><script src="/resources/js/learner-labels.js"></script><script src="/resources/js/submission-evaluation-review-workbench.js"></script></body></html>`;
const { chromium } = await loadPlaywright();
const browser = await chromium.launch(browserLaunchOptions());
const artifacts = new URL('../tests/artifacts/', import.meta.url);
await mkdir(artifacts, { recursive: true });
const button = '[data-review-action="download-scores"]';
const dialog = '[data-review-role="score-download-dialog"]';
const confirm = '[data-review-action="confirm-score-download"]';
const modeSelect = '[data-review-field="score-download-mode"]';
const status = '[data-review-role="score-download-status"]';
async function pageFor(viewport, stage = 'assessment', contextType = 'group') {
  const page = await browser.newPage({ viewport, acceptDownloads: true });
  const errors = [];
  const downloads = [];
  page.on('pageerror', error => errors.push(error.message));
  page.on('download', download => downloads.push(download));
  await page.route('https://example.test/**', async route => {
    const path = new URL(route.request().url()).pathname;
    if (path.startsWith('/resources/')) return route.fulfill({ body: await readFile(new URL('.' + path, root)),
      contentType: path.endsWith('.js') ? 'text/javascript' : path.endsWith('.css') ? 'text/css' : 'image/svg+xml' });
    return route.fulfill({ contentType: 'text/html', body: html });
  });
  await page.addInitScript(installBulkFixture, { stage });
  await page.addInitScript(contextType => {
    const base = window.fetch;
    window.__downloadMode = 'normal';
    window.__downloadResolvers = [];
    window.__scoreRequests = [];
    window.fetch = async (url, options = {}) => {
      const path = new URL(url).pathname;
      window.__scoreRequests.push({ method: options.method || 'GET', path });
      if (window.__downloadMode === 'bad-page' && new URL(url).searchParams.has('cursor')) {
        return { ok: true, status: 200, json: async () => ({ data: {} }) };
      }
      if (path.includes('/submission-evaluations/')) {
        if (window.__downloadMode === 'denied') return { ok: false, status: 403, json: async () => ({ message: '권한이 변경되었습니다.', data: { status: 403 } }) };
        if (window.__downloadMode === 'slow') await new Promise(resolve => window.__downloadResolvers.push(resolve));
      }
      const result = await base(url, options);
      const payload = await result.json();
      const identities = payload.data?.items || [];
      if (payload.data?.evaluation) identities.push(payload.data.evaluation);
      for (const row of identities) {
        if (row.learner) row.learner.labels = { management_name: `관리 ${row.learner.user_id}`, login: `0010${row.learner.user_id}`, display_name: row.learner.display_name };
        if (contextType === 'class') {
          if (row.context) row.context = { ...row.context, type: 'class', id: 'class:10', label: '이전 수업 대상' };
          if (row.type === 'group') Object.assign(row, { type: 'class', id: 'class:10', label: '이전 수업 대상' });
        }
      }
      const detail = payload.data;
      if (path.endsWith('/submission-evaluation-roster') && window.__downloadMode !== 'empty') {
        for (const n of [7, 8]) payload.data.items.push({ id: `target-${n}`, assigned: true, status: 'not_submitted',
          learner: { user_id: n, display_name: `학생 ${n}`, labels: { management_name: `관리 ${n}`, login: `0010${n}`, display_name: `학생 ${n}` } },
          grading: { publication_hash: 'c'.repeat(64) },
          non_submission_grade: { target_id: `target-${n}`, assignment_id: 'assignment-1', publication_hash: 'c'.repeat(64),
            status: 'confirmed', score: n === 7 ? '0' : '2', maximum_score: '20', reason_code: n === 7 ? 'not_submitted' : 'long_absence' } });
      }
      if (detail?.evaluation) {
        const bindings = [{ binding_key: 'a'.repeat(64), criterion_id: 'criterion-1', label: '사례 분석', position: 0, maximum_points: '10' },
          { binding_key: 'b'.repeat(64), criterion_id: 'criterion-2', label: '근거 설명', position: 1, maximum_points: '10' }];
        detail.source.bindings = bindings;
        detail.source.responses = [{ response_id: 'response-1', label: '논술', value: 'NEVER_EXPORT_ANSWER' }];
        detail.selected_result.items = bindings.map(binding => ({ ...binding, candidate_points: detail.evaluation.id === 'evaluation-1' ? 0 : binding.position ? '10' : '6', decision: 'score', flags: [] })).reverse();
        if (detail.evaluation.id === 'evaluation-2') detail.selected_result.items = [];
      }
      if (detail?.evaluation?.id === 'evaluation-4') {
        detail.evaluation.review = { official_scope: 'this_evaluation', official_id: 'official-4' };
        detail.reviews = [{ id: 'official-4', is_official: true, decision: 'adjusted', official_score: '18', review_no: 1, result_id: 'result-4',
          score_decisions: { value: { items: [{ binding_key: 'b'.repeat(64), official_points: '10', reason_note: 'NEVER_EXPORT_REASON' },
            { binding_key: 'a'.repeat(64), official_points: '8' }] } } }];
        if (window.__downloadMode === 'manual') {
          Object.assign(detail.evaluation.candidate, { score: null, abstained: true });
          detail.selected_result.provider_status = 'not_requested';
          detail.reviews[0].official_score = '0';
          detail.reviews[0].score_decisions.value.items.forEach(item => { item.official_points = 0; });
        }
      }
      if (detail?.evaluation?.id === 'evaluation-1') detail.evaluation.candidate.score = '0';
      if (detail?.evaluation && window.__downloadMode === 'empty') detail.evaluation.state = 'failed';
      return { ...result, json: async () => payload };
    };
  }, contextType);
  await page.goto(`https://example.test/scores?stage=${stage}&assignment_id=assignment-1&context_type=${contextType}&context_id=${contextType}%3A10&context_revision=membership-4`);
  await page.waitForFunction(() => document.querySelector('[data-review-field="assignment"] option[value="0"]') && !document.querySelector('[data-review-field="assignment"]').disabled);
  if (await page.locator('[data-review-field="assignment"]').inputValue() !== '0') await page.locator('[data-review-field="assignment"]').selectOption('0');
  if (stage === 'assessment') await page.waitForFunction(() => !document.querySelector('[data-review-action="download-scores"]').disabled);
  return { page, errors, downloads };
}
async function downloadCsv(page, onlyOfficial = false) {
  await page.locator(button).click();
  await page.locator(modeSelect).selectOption(onlyOfficial ? 'official' : 'all');
  const pending = page.waitForEvent('download');
  await page.locator(confirm).click();
  const download = await pending;
  const bytes = await readFile(await download.path());
  assert.notEqual(bytes.subarray(0, 3).toString('hex'), 'efbbbf');
  assert.match(download.suggestedFilename(), /^점수_.*\.csv$/);
  return bytes.toString('utf8');
}
try {
  for (const [name, viewport] of [['desktop', { width: 1440, height: 1000 }], ['mobile', { width: 390, height: 844 }]]) {
    const { page, errors } = await pageFor(viewport);
    await page.locator('[data-review-field="search"]').fill('검색에 없는 학생');
    await page.locator(button).click();
    await page.screenshot({ path: fileURLToPath(new URL(`score-download-${name}.png`, artifacts)) });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1), false);
    assert.equal(await page.locator(dialog).evaluate(e => e.scrollWidth > e.clientWidth + 1), false);
    const bounds = await page.locator(confirm).boundingBox();
    assert.ok(bounds.x >= 0 && bounds.x + bounds.width <= viewport.width && bounds.y + bounds.height <= viewport.height);
    await page.locator(dialog + ' button[value="cancel"]').last().click();
    const csv = await downloadCsv(page);
    const lines = csv.split('\r\n').filter(Boolean);
    assert.equal(lines.length, 6, 'Three eligible submission scores and two confirmed exception scores, despite the empty search.');
    assert.ok(lines[0].startsWith('"그룹/수업","배포","학생","관리용 이름","아이디","표시이름","AI 점수","교사 확정 점수","배점","검토 상태","확인 필요","제출 일시(UTC)",'));
    assert.ok(lines[0].endsWith('"항목 1 · 사례 분석 · AI 제안 점수","항목 1 · 사례 분석 · 교사 확정 점수","항목 2 · 근거 설명 · AI 제안 점수","항목 2 · 근거 설명 · 교사 확정 점수"'));
    assert.ok(csv.includes('"0.0000","","20.0000","검토 대기"'));
    assert.ok(csv.includes('"16.0000","18.0000","20.0000","확정"'));
    assert.ok(csv.includes('"관리 1","00101","학생 1"'));
    assert.ok(lines.find(row => row.includes('"학생 1"')).endsWith('"0.0000","","0.0000",""'));
    assert.ok(lines.find(row => row.includes('"학생 2"')).endsWith('"","","",""'));
    assert.ok(lines.find(row => row.includes('"학생 4"')).endsWith('"6.0000","8.0000","10.0000","10.0000"'));
    for (const n of [7, 8]) assert.ok(lines.find(row => row.includes(`"학생 ${n}"`)).endsWith('"","","",""'));
    assert.ok(!csv.includes('NEVER_EXPORT_'));
    assert.ok(!csv.includes('학생 3') && !csv.includes('학생 5') && !csv.includes('학생 6'));
    const official = await downloadCsv(page, true);
    assert.equal(official.split('\r\n').filter(Boolean).length, 4);
    assert.ok(official.includes('학생 4'));
    assert.ok(official.split('\r\n').find(row => row.includes('"학생 4"')).endsWith('"6.0000","8.0000","10.0000","10.0000"'));
    assert.equal(await page.evaluate(() => window.__scoreRequests.every(request => request.method === 'GET')), true);
    assert.equal(await page.evaluate(() => window.__bulkPosts.length), 0);
    assert.deepEqual(errors, []);
    await page.close();
  }
  for (const mode of ['denied', 'bad-page', 'empty', 'cancel', 'pagehide']) {
    const { page, errors, downloads } = await pageFor({ width: 1280, height: 900 });
    await page.locator(button).click();
    await page.evaluate(mode => { window.__downloadMode = ['cancel', 'pagehide'].includes(mode) ? 'slow' : mode; }, mode);
    await page.locator(confirm).click();
    if (['cancel', 'pagehide'].includes(mode)) {
      await page.waitForFunction(() => window.__downloadResolvers.length > 0);
      assert.equal(await page.locator(confirm).isDisabled(), true);
      if (mode === 'cancel') await page.keyboard.press('Escape');
      else await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true })));
      await page.waitForFunction(() => !document.querySelector('[data-review-action="download-scores"]').disabled);
      await page.evaluate(() => { window.__downloadMode = 'normal'; window.__downloadResolvers.forEach(resolve => resolve()); window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })); });
    } else {
      await page.waitForFunction(() => !document.querySelector('[data-review-action="confirm-score-download"]').disabled);
      assert.ok(await page.locator(status).textContent());
      await page.locator(dialog + ' button[value="cancel"]').last().click();
      await page.evaluate(() => { window.__downloadMode = 'normal'; });
    }
    assert.equal(downloads.length, 0, 'No partial or cancelled file may be downloaded.');
    const csv = await downloadCsv(page);
    assert.equal(downloads.length, 1);
    assert.equal(csv.split('\r\n').filter(Boolean).length, 6);
    assert.equal(await page.evaluate(() => window.__bulkPosts.length), 0);
    assert.deepEqual(errors, []);
    await page.close();
  }
  for (const contextType of ['group', 'class']) {
    const { page, errors } = await pageFor({ width: 1280, height: 900 }, 'assessment', contextType);
    await page.evaluate(() => { window.__downloadMode = 'manual'; });
    const csv = await downloadCsv(page, true);
    const manual = csv.split('\r\n').find(row => row.includes('"학생 4"'));
    assert.ok(manual.includes('"","0.0000","20.0000","확정"'));
    assert.ok(manual.endsWith('"","0.0000","","0.0000"'));
    if (contextType === 'class') assert.ok(csv.includes('이전 수업 대상'));
    assert.equal(await page.evaluate(() => window.__scoreRequests.every(request => request.method === 'GET')), true);
    assert.deepEqual(errors, []);
    await page.close();
  }
  const { page, errors } = await pageFor({ width: 1280, height: 900 }, 'report');
  assert.equal(await page.locator(button).isHidden(), true);
  assert.deepEqual(errors, []);
  await page.close();
  console.log('PASS score download browser: production entrypoint, desktop/mobile, stable 12 columns and totals, ordered AI/official rubric pairs, zero, legacy blanks, exception/manual scores, group/legacy class, whole assignment, errors, cancel/retry and BFCache; GET only.');
} finally { await browser.close(); }
