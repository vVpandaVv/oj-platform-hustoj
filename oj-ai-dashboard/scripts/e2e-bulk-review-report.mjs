import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFile, mkdir } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { join } from 'node:path';
import { browserLaunchOptions, loadPlaywright } from './lib/playwright-runtime.mjs';
import { installBulkFixture } from '../tests/fixtures/submission-bulk-review-report.mjs';
import { platformUiHead } from './lib/platform-ui-fixture.mjs';

const root = new URL('../', import.meta.url);
const markup = execFileSync(process.env.OJAI_PHP || 'php', ['tests/Contract/submission-bulk-review-report.php'], {
  cwd: fileURLToPath(root), env: { ...process.env, OJAI_BULK_FIXTURE: '1' }, encoding: 'utf8', maxBuffer: 1024 * 1024,
});
const html = `<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
${platformUiHead()}
<link rel="stylesheet" href="/resources/css/admin-shell.css"><link rel="stylesheet" href="/resources/css/submission-evaluation-review-workbench.css"><link rel="stylesheet" href="/resources/css/worksheet-workflow.css"><style>body{margin:0;font:14px Arial,"Malgun Gothic",sans-serif;background:#fff}main{max-width:1280px;margin:auto;padding:20px}.oj-ai-icon{width:18px;height:18px;display:inline-block;vertical-align:middle;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round;pointer-events:none}@media(max-width:600px){main{padding:8px}}</style></head>
<body class="ojp-app"><main id="fixture" class="oj-ai-assessment-surface">${markup}</main><script>const app=document.querySelector('#oj-ai-submission-review-app');document.querySelector('#fixture').replaceChildren(app);app.dataset.iconSprite='/resources/icons/lucide.svg';</script>
<script src="/resources/js/worksheet-workflow.js"></script><script src="/resources/js/learner-labels.js"></script><script src="/resources/js/submission-evaluation-review-workbench.js"></script></body></html>`;
const { chromium } = await loadPlaywright();
const browser = await chromium.launch(browserLaunchOptions());
const artifacts = new URL('../tests/artifacts/', import.meta.url);
await mkdir(artifacts, { recursive: true });
async function pageFor(stage, viewport, mode = 'normal', teacher = false, drafts = false) {
  const page = await browser.newPage({ viewport });
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.route('https://example.test/**', async route => {
    const path = new URL(route.request().url()).pathname;
    if (path.startsWith('/__platform_ui/')) {
      const contentType = path.endsWith('.js') ? 'text/javascript' : path.endsWith('.css') ? 'text/css' : path.endsWith('.woff2') ? 'font/woff2' : 'application/octet-stream';
      return route.fulfill({ contentType, body: await readFile(new URL('../oj-integration-rebuild/oj-platform/resources/ui/' + path.slice('/__platform_ui/'.length), root)) });
    }
    if (path.startsWith('/resources/')) {
      const contentType = path.endsWith('.js') ? 'text/javascript' : path.endsWith('.css') ? 'text/css' : 'image/svg+xml';
      return route.fulfill({ contentType, body: await readFile(new URL('.' + path, root)) });
    }
    return route.fulfill({ contentType: 'text/html', body: html });
  });
  await page.addInitScript(installBulkFixture, { stage, mode, teacher, drafts });
  await page.goto(`https://example.test/bulk?stage=${stage}&assignment_id=assignment-1&context_type=group&context_id=group%3A10&context_revision=membership-4`);
  await page.waitForFunction(() => document.querySelector('[data-review-field="assignment"] option[value="0"]') && !document.querySelector('[data-review-field="assignment"]').disabled);
  if (await page.locator('[data-review-field="assignment"]').inputValue() !== '0') {
    assert.equal(await page.locator('[data-workflow-bulk="feedback"]').isDisabled(), true);
    await page.locator('[data-review-field="assignment"]').selectOption('0');
  }
  try {
    await page.waitForFunction(() => document.querySelector('[data-review-field="assignment"]')?.value === '0' && !document.querySelector('[data-review-role="content"]')?.hidden);
  } catch (error) {
    console.error(stage, errors, await page.locator('[data-review-role="notice"]').textContent(), await page.evaluate(() => window.__bulkReads));
    throw error;
  }
  return { page, errors };
}
async function preview(page, action, count) {
  await page.locator(`[data-workflow-bulk="${action}"]`).click();
  await page.waitForFunction(() => !document.querySelector('[data-review-role="workflow-preview-status"]').textContent.includes('중'));
  assert.equal(await page.locator('[data-review-role="workflow-targets"] input').count(), count, await page.locator('[data-review-role="workflow-exclusions"]').textContent());
  assert.equal(await page.locator('[data-review-role="workflow-scope"]').textContent().then(t => t.includes('검색·상태 필터와 무관')), true);
}
try {
  for (const [name, viewport] of [['desktop', { width: 1440, height: 1000 }], ['mobile', { width: 390, height: 844 }]]) {
    // D-016: one standard "점수 일괄 승인" covers AI scores and saved teacher grades.
    for (const [action, teacherGrade] of [['score', false], ['score', true], ['feedback', false], ['note', false], ['release', false]]) {
      const approval = action === 'score';
      const releasing = action === 'release';
      const { page, errors } = await pageFor(releasing ? 'release' : approval ? 'assessment' : 'report', viewport, 'normal', teacherGrade);
      await page.locator('[data-review-field="search"]').fill('없는 학생');
      await preview(page, action, 2);
      const confirm = page.locator('[data-workflow-control="confirm"]');
      assert.equal(await confirm.isDisabled(), approval || releasing);
      if (approval || releasing) await page.locator('[data-review-role="workflow-reviewed"]').check();
      if (releasing) {
        assert.match(await page.locator('[data-review-role="workflow-targets"]').textContent(), /0점/);
        assert.equal(await page.locator('[data-review-role="workflow-feedback-visibility"]').inputValue(), 'auto');
        assert.match(await page.locator('[data-review-role="workflow-preview-status"]').textContent(), /피드백 포함 1명 · 점수만 1명/);
        assert.match(await page.locator('[data-review-role="workflow-exclusions"]').textContent(), /공개·회수 이력/);
      }
      if (teacherGrade) {
        assert.match(await page.locator('[data-review-role="workflow-targets"]').textContent(), /12점/);
        assert.match(await page.locator('[data-review-role="workflow-targets"]').textContent(), /0점/);
        assert.doesNotMatch(await page.locator('[data-review-role="workflow-attestation"]').textContent(), /AI 점수/);
      }
      await page.locator('[data-review-role="workflow-select-all"]').uncheck();
      assert.equal(await confirm.isDisabled(), true);
      await page.locator('[data-review-role="workflow-select-all"]').check();
      await page.screenshot({ path: fileURLToPath(new URL(`bulk-${action}${teacherGrade ? '-teacher' : ''}-${name}.png`, artifacts)) });
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1), false);
      const dialog = page.locator('[data-review-role="workflow-dialog"]');
      assert.equal(await dialog.evaluate(e => e.scrollWidth > e.clientWidth + 1), false);
      await confirm.click();
      await page.waitForFunction(() => document.querySelector('[data-review-role="workflow-progress-status"]').textContent.includes('처리 완료'));
      const posts = await page.evaluate(() => window.__bulkPosts);
      assert.equal(posts.length, 2);
      assert.ok(posts.every(post => post.key === post.body.command_id));
      if (releasing) {
        assert.ok(posts.every(post => post.path.endsWith('/release') && post.body.payload.mode === 'release'));
        assert.deepEqual(posts.map(post => post.body.expected.expected_feedback_revision_id), [null, 'feedback-2'], 'Only approved feedback is released with the score.');
      }
      else assert.ok(posts.every(post => !/approve-feedback|student-notes.*approve|release/.test(post.path)));
      if (teacherGrade) {
        assert.ok(posts.every(post => post.body.payload.decision === 'adjusted'));
        assert.deepEqual(posts.map(post => post.body.payload.item_decisions[0].official_points), ['12.0000', '0.0000']);
        assert.ok(posts.every(post => post.body.payload.item_decisions[0].reason_note === '답안을 확인함.'));
      }
      assert.ok((await page.evaluate(() => window.__bulkReads)).some(path => path.includes('cursor=page2')));
      assert.deepEqual(errors, []);
      await page.close();
    }
  }
  for (const action of ['score', 'release']) for (const mode of ['lost', 'conflict', 'denied', 'slow']) {
    const { page, errors } = await pageFor(action === 'release' ? 'release' : 'assessment', { width: 1280, height: 900 }, mode);
    await preview(page, action, 2);
    await page.locator('[data-review-role="workflow-reviewed"]').check();
    await page.locator('[data-workflow-control="confirm"]').click();
    if (mode === 'slow') {
      await page.waitForFunction(() => Boolean(window.__bulkResolve));
      assert.equal(await page.locator('[data-review-field="context"]').isDisabled(), true);
      await page.locator('[data-workflow-control="stop"]').click();
      await page.evaluate(() => { window.__bulkMode = 'normal'; window.__bulkResolve(); });
    }
    if (mode === 'lost' || mode === 'slow') {
      await page.locator('[data-workflow-control="resume"]:visible').waitFor();
      await page.locator('[data-workflow-control="resume"]').click();
    }
    if (mode === 'denied') {
      await page.locator('[data-workflow-control="dismiss"]:visible').waitFor();
      assert.equal(await page.locator('[data-workflow-control="resume"]').isHidden(), true);
      assert.equal(await page.evaluate(() => window.__bulkPosts.length), 1);
    } else {
      await page.waitForFunction(() => document.querySelector('[data-review-role="workflow-progress-status"]').textContent.includes('처리 완료'));
      const posts = await page.evaluate(() => window.__bulkPosts);
      assert.equal(posts.length, mode === 'lost' ? 3 : 2);
      if (mode === 'lost') assert.deepEqual(posts[0], posts[1]);
      if (mode === 'conflict') assert.match(await page.locator('[data-review-role="workflow-progress-status"]').textContent(), /실패 1명/);
    }
    assert.deepEqual(errors, []);
    await page.close();
  }
  {
    const { page, errors } = await pageFor('release', { width: 1280, height: 900 });
    await preview(page, 'release', 2);
    const confirm = page.locator('[data-workflow-control="confirm"]');
    const checked = page.locator('[data-review-role="workflow-reviewed"]');
    const score = page.locator('[data-review-role="workflow-score-visibility"]');
    const feedback = page.locator('[data-review-role="workflow-feedback-visibility"]');
    await checked.check();
    await feedback.selectOption('shown');
    assert.equal(await page.locator('[data-review-role="workflow-targets"] input').count(), 1);
    assert.equal(await checked.isChecked(), false);
    assert.equal(await confirm.isDisabled(), true);
    await score.selectOption('hidden');
    await feedback.selectOption('hidden');
    assert.equal(await page.locator('[data-review-role="workflow-targets"] input').count(), 0);
    assert.equal(await confirm.isDisabled(), true);
    await score.selectOption('total');
    const boxes = page.locator('[data-review-role="workflow-targets"] input');
    assert.equal(await boxes.count(), 2);
    assert.equal(await boxes.nth(0).isChecked(), false, 'Newly eligible students must not be silently selected.');
    await boxes.nth(1).check();
    await feedback.selectOption('shown');
    await checked.check();
    await confirm.click();
    await page.waitForFunction(() => document.querySelector('[data-review-role="workflow-progress-status"]').textContent.includes('처리 완료'));
    const posts = await page.evaluate(() => window.__bulkPosts);
    assert.equal(posts.length, 1);
    assert.equal(posts[0].body.expected.expected_feedback_revision_id, 'feedback-2');
    assert.equal(posts[0].body.payload.score_visibility, 'total');
    assert.equal(posts[0].body.payload.feedback_visibility, 'shown');
    assert.deepEqual(errors, []);
    await page.close();
  }
  {
    const { page, errors } = await pageFor('release', { width: 1280, height: 900 });
    await preview(page, 'release', 2);
    await page.locator('[data-review-role="workflow-reviewed"]').check();
    await page.locator('[data-review-role="workflow-targets"] input').nth(1).uncheck();
    await page.evaluate(() => window.__bulkMutate('evaluation-1'));
    await page.locator('[data-workflow-control="confirm"]').click();
    await page.waitForFunction(() => document.querySelector('[data-review-role="workflow-progress-status"]').textContent.includes('처리 완료'));
    assert.equal(await page.evaluate(() => window.__bulkPosts.length), 0);
    assert.match(await page.locator('[data-review-role="workflow-progress-status"]').textContent(), /제외 1명/);
    assert.deepEqual(errors, []);
    await page.close();
  }
  {
    const { page, errors } = await pageFor('assessment', { width: 1280, height: 900 });
    await preview(page, 'score', 2);
    await page.locator('[data-review-role="workflow-reviewed"]').check();
    await page.locator('[data-review-role="workflow-targets"] input').nth(1).uncheck();
    await page.evaluate(() => window.__bulkMutate('evaluation-1'));
    await page.locator('[data-workflow-control="confirm"]').click();
    await page.waitForFunction(() => document.querySelector('[data-review-role="workflow-progress-status"]').textContent.includes('처리 완료'));
    assert.equal(await page.evaluate(() => window.__bulkPosts.length), 0, 'Changed score result cannot be approved from an old preview.');
    assert.match(await page.locator('[data-review-role="workflow-progress-status"]').textContent(), /제외 1명/);
    assert.deepEqual(errors, []);
    await page.close();
  }
  {
    const { page, errors } = await pageFor('report', { width: 1280, height: 900 });
    const editor = page.locator('[data-feedback-field="overall"]');
    await editor.waitFor();
    // Report drafting and publication remain separate native stages.
    const publish = page.locator('[data-workflow-bulk="release"]');
    assert.equal(await publish.isVisible(), false);
    assert.equal(await page.locator('a[data-workflow-step="release"]').count(), 0, 'The embedded review body does not duplicate the parent project phase navigation.');
    await editor.fill('교사가 작성 중인 문장임.');
    await page.locator('[data-workflow-bulk="feedback"]').click();
    assert.equal(await page.locator('[data-review-role="workflow-dialog"]').evaluate(e => e.open), false);
    assert.match(await page.locator('[data-review-role="notice"]').textContent(), /먼저 저장/);
    assert.equal(await editor.inputValue(), '교사가 작성 중인 문장임.');
    assert.equal(await page.evaluate(() => window.__bulkPosts.length), 0);
    assert.deepEqual(errors, []);
    await page.close();
  }
  // D-016: feedback approval is its own bulk action (AI drafts are saved unchanged, then approved).
  for (const [name, viewport, scheme] of [['1366-light', { width: 1366, height: 900 }, 'light'], ['390-dark', { width: 390, height: 844 }, 'dark']]) {
    const { page, errors } = await pageFor('report', viewport, 'normal', false, true);
    await page.emulateMedia({ colorScheme: scheme });
    const toolbar = page.locator('.ojp-bulk-approve');
    assert.equal(await toolbar.isVisible(), true);
    assert.equal(await toolbar.getAttribute('role'), 'toolbar');
    assert.match(await page.locator('[data-review-role="bulk-count"]').textContent(), /^(전체 \d+명|목록 \d+건)$/);
    const labels = await page.locator('[data-review-role="workflow-actions"] [data-workflow-bulk]:visible').allInnerTexts();
    assert.deepEqual(labels.map(label => label.trim()), ['피드백 일괄 요청', '피드백 일괄 승인', '특기사항 일괄 요청', '특기사항 일괄 승인', '학생별 보고서 출력']);
    assert.equal(await page.locator('[data-workflow-bulk="score"]').isHidden(), true);
    await page.screenshot({ path: fileURLToPath(new URL(`bulk-d016-report-${name}.png`, artifacts)) });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1), false);
    await preview(page, 'approve-feedback', 2);
    assert.match(await page.locator('[data-review-role="workflow-exclusions"]').textContent(), /이미 피드백 승인됨/);
    const confirm = page.locator('[data-workflow-control="confirm"]');
    assert.equal(await confirm.isDisabled(), true, 'Feedback approval needs the review attestation.');
    await page.locator('[data-review-role="workflow-reviewed"]').check();
    assert.equal(await page.locator('[data-review-role="workflow-dialog"]').evaluate(e => e.scrollWidth > e.clientWidth + 1), false);
    await confirm.click();
    await page.waitForFunction(() => document.querySelector('[data-review-role="workflow-progress-status"]').textContent.includes('처리 완료'));
    const posts = await page.evaluate(() => window.__bulkPosts);
    assert.deepEqual(posts.map(post => post.path.replace(/^\/submission-evaluations\//, '')), [
      'evaluation-1/commands/approve-feedback', 'evaluation-3/commands/review-feedback', 'evaluation-3/commands/approve-feedback']);
    assert.ok(posts.every(post => post.key === post.body.command_id));
    assert.match(await page.locator('[data-review-role="workflow-progress-status"]').textContent(), /승인 2명/);
    assert.deepEqual(errors, []);
    await page.close();
  }
  // D-016 follow-up: special-note approval sits next to the note request; AI drafts are saved unchanged, then approved.
  for (const [name, viewport, scheme] of [['1366-light', { width: 1366, height: 900 }, 'light'], ['390-dark', { width: 390, height: 844 }, 'dark']]) {
    const { page, errors } = await pageFor('report', viewport, 'normal', false, true);
    await page.emulateMedia({ colorScheme: scheme });
    const header = await page.locator('.oj-ai-submission-review__header').evaluate(element => {
      const heading = element.querySelector('h1, h2');
      const block = heading.parentElement;
      return { overflow: element.scrollWidth > element.clientWidth + 1, titleHeight: block.getBoundingClientRect().height,
        headingLines: Math.round(heading.getBoundingClientRect().height / parseFloat(getComputedStyle(heading).lineHeight)),
        headingClipped: heading.scrollWidth > heading.clientWidth + 1 };
    });
    assert.equal(header.overflow, false, 'The header wraps instead of overflowing.');
    assert.equal(header.headingLines, 1, 'The title is not squeezed into several lines by the toolbar.');
    assert.equal(header.headingClipped, false);
    assert.ok(header.titleHeight < 120, `The title block keeps its content height (${header.titleHeight}px).`);
    const toolbar = await page.locator('.ojp-bulk-approve').evaluate(element => element.scrollWidth > element.clientWidth + 1);
    assert.equal(toolbar, false, 'The bulk toolbar wraps without overflow.');
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1), false);
    await page.screenshot({ path: fileURLToPath(new URL(`bulk-d016-note-approval-${name}.png`, artifacts)) });
    // Cancelling the confirmation sends nothing.
    await preview(page, 'approve-note', 2);
    await page.locator('[data-review-role="workflow-dialog"] footer button[value="cancel"]').click();
    assert.equal(await page.locator('[data-review-role="workflow-dialog"]').evaluate(e => e.open), false);
    assert.equal(await page.evaluate(() => window.__bulkPosts.length), 0, 'Cancel issues no request.');
    await preview(page, 'approve-note', 2);
    const exclusions = await page.locator('[data-review-role="workflow-exclusions"]').textContent();
    assert.match(exclusions, /이미 특기사항 승인됨/);
    assert.match(exclusions, /특기사항 생성 중/);
    const confirm = page.locator('[data-workflow-control="confirm"]');
    assert.equal(await confirm.isDisabled(), true, 'Special-note approval needs the review attestation.');
    await page.locator('[data-review-role="workflow-reviewed"]').check();
    assert.equal(await confirm.textContent(), '2명 승인');
    assert.equal(await page.locator('[data-review-role="workflow-dialog"]').evaluate(e => e.scrollWidth > e.clientWidth + 1), false);
    await confirm.click();
    await page.waitForFunction(() => document.querySelector('[data-review-role="workflow-progress-status"]').textContent.includes('처리 완료'));
    const posts = await page.evaluate(() => window.__bulkPosts);
    assert.deepEqual(posts.map(post => post.path), [
      '/student-notes/note-evaluation-1/commands/approve', '/student-notes/note-evaluation-3/commands/review', '/student-notes/note-evaluation-3/commands/approve']);
    assert.ok(posts.every(post => post.key === post.body.command_id));
    assert.equal(posts[1].body.payload.decision, 'teacher_draft');
    assert.match(await page.locator('[data-review-role="workflow-progress-status"]').textContent(), /승인 2명/);
    assert.match(await page.locator('[data-review-role="workflow-results"]').textContent(), /특기사항 승인 완료/);
    assert.deepEqual(errors, []);
    await page.close();
  }
  // D-016: one printed A4 page per selected learner, via OJP.printReports or the window fallback.
  {
    const { page, errors } = await pageFor('report', { width: 1366, height: 900 }, 'normal', false, true);
    await page.evaluate(() => { window.OJP = { printReports(sheets, options) { window.__printed = { title: options.title, sheets: sheets.map(sheet => sheet.outerHTML) }; return true; } }; });
    await preview(page, 'print', 4);
    assert.equal(await page.locator('[data-review-role="workflow-attestation"]').isHidden(), true);
    assert.equal(await page.getByLabel('학생 작성 내용 포함', { exact: true }).isChecked(), false);
    await page.locator('[data-review-role="workflow-targets"] input').nth(3).uncheck();
    await page.locator('[data-workflow-control="confirm"]').click();
    const printed = await page.evaluate(() => window.__printed);
    assert.equal(printed.sheets.length, 3);
    assert.match(printed.title, /학생별 보고서/);
    const first = printed.sheets[0];
    assert.ok(first.startsWith('<article class="ojp-report-sheet">'));
    assert.deepEqual(await page.evaluate(html => [...new DOMParser().parseFromString(html, 'text/html').querySelectorAll('h3')].map(node => node.textContent), first), ['피드백', '잘한 점', '다음에 해볼 것', '종합 의견', '특기사항']);
    assert.match(first, /ojp-report-sheet__foot.*점수 승인 · 피드백 미승인 · 미공개 · 특기사항 미승인/);
    assert.equal(await page.evaluate(() => window.__bulkPosts.length), 0, 'Printing never changes evaluation state.');
    assert.equal(await page.evaluate(() => window.__bulkReads.filter(path => path.startsWith('/submission-revisions/')).length), 0, 'Unchecked printing never requests student originals.');
    await page.evaluate(() => {
      delete window.OJP;
      // Headless Chrome cannot run a print dialog and page.pdf() at once; record the call instead.
      const open = window.open.bind(window);
      window.open = (...args) => { const popup = open(...args); if (popup) popup.print = () => { window.__popupPrinted = true; }; return popup; };
    });
    await preview(page, 'print', 4);
    const [popup] = await Promise.all([page.waitForEvent('popup'), page.locator('[data-workflow-control="confirm"]').click()]);
    await popup.waitForFunction(() => document.querySelectorAll('.ojp-report-sheet').length === 4);
    assert.equal(await page.evaluate(() => window.__popupPrinted), true);
    await popup.screenshot({ path: fileURLToPath(new URL('bulk-d016-print-fallback.png', artifacts)) });
    await popup.emulateMedia({ media: 'print' });
    const pdf = await popup.pdf({ format: 'A4' });
    assert.equal(pdf.toString('latin1').match(/\/Type\s*\/Page[^s]/g)?.length, 4, 'Each learner prints on exactly one page.');
    assert.deepEqual(errors, []);
    await popup.close();
    await page.close();
  }
  // Optional originals use the actual authorized snapshot viewer, not AI input excerpts or worksheet text.
  for (const api of ['core', 'print-only', 'fallback']) {
    const mobile = api === 'print-only';
    const { page, errors } = await pageFor('report', mobile ? { width: 390, height: 844 } : { width: 1366, height: 900 }, 'normal', false, true);
    const mediaRequests = [];
    page.on('request', request => { if (request.url().includes('untrusted.test')) mediaRequests.push(request.url()); });
    if (api === 'core') {
      const platform = process.env.OJ_PLATFORM_SOURCE || fileURLToPath(new URL('../../oj-integration-rebuild/oj-platform/', import.meta.url));
      await page.addScriptTag({ content: await readFile(join(platform, 'resources/ui/js/oj-ui.js'), 'utf8') });
      assert.equal(await page.evaluate(() => typeof window.OJP.reportStudentWork), 'function');
    }
    await page.evaluate(api => {
      if (api !== 'fallback') {
        window.OJP ||= {};
        window.OJP.printReports = (sheets, options) => { window.__printed = { title: options.title, sheets: sheets.map(sheet => sheet.outerHTML),
          texts: sheets.map(sheet => [...sheet.querySelectorAll('pre')].map(pre => pre.textContent)) }; return true; };
      } else {
        delete window.OJP;
        const open = window.open.bind(window);
        window.open = (...args) => { const popup = open(...args); if (popup) popup.print = () => { window.__popupPrinted = true; }; return popup; };
      }
    }, api);
    await page.emulateMedia({ colorScheme: mobile ? 'dark' : 'light' });
    await preview(page, 'print', 4);
    const option = page.getByLabel('학생 작성 내용 포함', { exact: true });
    assert.equal(await option.isChecked(), false);
    assert.equal(await option.isVisible(), true);
    assert.equal(await page.evaluate(() => window.__bulkReads.some(path => path.startsWith('/submission-revisions/'))), false);
    await page.locator('[data-review-role="workflow-targets"] input').nth(3).uncheck();
    await option.check();
    await page.screenshot({ path: fileURLToPath(new URL(`bulk-student-work-${api}.png`, artifacts)) });
    assert.equal(await page.locator('[data-review-role="workflow-dialog"]').evaluate(e => e.scrollWidth > e.clientWidth + 1), false);
    const popupReady = api === 'fallback' ? page.waitForEvent('popup') : null;
    await page.locator('[data-workflow-control="confirm"]').click();
    const popup = popupReady ? await popupReady : null;
    let sheets, originalTextNodes;
    if (popup) {
      await popup.waitForFunction(() => document.querySelectorAll('.ojp-report-sheet').length === 6);
      sheets = await popup.locator('.ojp-report-sheet').evaluateAll(items => items.map(item => item.outerHTML));
      originalTextNodes = await popup.locator('.ojp-report-sheet').evaluateAll(items => items.map(item => [...item.querySelectorAll('pre')].map(pre => pre.textContent)));
      await popup.emulateMedia({ media: 'print' });
      assert.equal(await popup.locator('.ojp-report-sheet--student-work').nth(1).evaluate(e => getComputedStyle(e).breakInside), 'auto');
      const pdf = await popup.pdf({ format: 'A4' });
      assert.ok((pdf.toString('latin1').match(/\/Type\s*\/Page[^s]/g)?.length || 0) > 6, 'Long originals flow onto additional pages.');
      await popup.screenshot({ path: fileURLToPath(new URL('bulk-student-work-fallback-content.png', artifacts)) });
    } else {
      await page.waitForFunction(() => Boolean(window.__printed));
      const printed = await page.evaluate(() => window.__printed);
      sheets = printed.sheets;
      originalTextNodes = printed.texts;
    }
    assert.equal(sheets.length, 6, 'A normal sheet is followed by each selected student\'s own appendix.');
    const contents = await page.evaluate(sheets => sheets.map(html => {
      const template = document.createElement('template'); template.innerHTML = html;
      return { text: template.content.textContent, appendix: template.content.firstElementChild.classList.contains('ojp-report-sheet--student-work'),
        active: template.content.querySelectorAll('script,img,iframe,object').length,
        originals: [...template.content.querySelectorAll('pre')].map(pre => pre.textContent) };
    }), sheets);
    assert.deepEqual(contents.map(item => item.appendix), [false, true, false, true, false, true]);
    assert.equal(originalTextNodes[1][0], await page.evaluate(() => window.__bulkOriginalText(1)), 'Escaped hostile text, authored boundary newlines and indentation are preserved literally in print DOM.');
    assert.equal(originalTextNodes[3][0], await page.evaluate(() => window.__bulkOriginalText(2)), 'No excerpt limit or cutoff applies to the original.');
    assert.match(contents[1].text, /자료\t학생 의견\n자료 A\t학생 1 표 내용\n자료 B\t반대 근거/);
    assert.match(contents[1].text, /선택한 보기 1\n추가 선택 1/);
    assert.ok(contents[1].originals.includes('if (a < b) {\n  return "학생 1";\n}'), 'Code keeps newlines and indentation.');
    assert.match(contents[1].text, /첨부 파일·이미지·그림은 텍스트 부록에 포함하지 않습니다/);
    assert.doesNotMatch(contents[1].text, /학생 2 원문|학생 4 원문|TEACHER-REFERENCE|MODEL-ANSWER|PRIVATE-RUBRIC|AI-PROMPT/);
    assert.match(contents[5].text, /저장된 학생 작성 내용이 없습니다/);
    assert.ok(contents.every(item => item.active === 0));
    assert.equal(await page.evaluate(() => window.__originalAttack), undefined);
    assert.deepEqual(mediaRequests, [], 'Inert parsing must not load original media.');
    assert.deepEqual(await page.evaluate(() => window.__bulkReads.filter(path => path.startsWith('/submission-revisions/')).map(path => path.split('?')[0])),
      ['/submission-revisions/revision-1/view', '/submission-revisions/revision-2/view', '/submission-revisions/revision-3/view']);
    assert.equal(await page.evaluate(() => window.__bulkPosts.length), 0, 'Opt-in printing is read-only.');
    await popup?.close();
    await preview(page, 'print', 4);
    assert.equal(await option.isChecked(), false, 'Every print dialog starts unchecked.');
    if (api === 'core') {
      await page.evaluate(() => { delete window.__printed; window.__bulkReads = []; });
      await page.locator('[data-review-role="workflow-select-all"]').uncheck();
      await page.locator('[data-review-role="workflow-targets"] input').nth(1).check();
      await option.check();
      await page.locator('[data-workflow-control="confirm"]').click();
      await page.waitForFunction(() => Boolean(window.__printed));
      const single = await page.evaluate(() => window.__printed);
      assert.equal(single.sheets.length, 2, 'The same print path supports an individual selected student.');
      assert.match(single.sheets[1], /학생 2 원문 마지막 줄 END-ORIGINAL-2/);
      assert.doesNotMatch(single.sheets[1], /학생 1 원문/);
      assert.equal(await page.evaluate(() => window.__bulkReads.filter(path => path.startsWith('/submission-revisions/')).length), 1);
      await preview(page, 'print', 4);
      assert.equal(await option.isChecked(), false);
    }
    await page.locator('[data-review-role="workflow-dialog"] footer button[value="cancel"]').click();
    await preview(page, 'approve-feedback', 2);
    assert.equal(await option.isHidden(), true, 'The option is not part of grading, approval or publication.');
    assert.deepEqual(errors, []);
    await page.close();
  }
  for (const mode of ['denied', 'missing', 'wrong-student', 'wrong-revision', 'invalid', 'changed-source', 'changed-hash', 'changed-publication']) {
    const { page, errors } = await pageFor('report', { width: 1280, height: 900 });
    await page.evaluate(mode => {
      window.__bulkOriginalMode = mode;
      window.OJP = { printReports() { window.__printed = true; } };
    }, mode);
    await preview(page, 'print', 4);
    await page.getByLabel('학생 작성 내용 포함', { exact: true }).check();
    await page.locator('[data-workflow-control="confirm"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-workflow-control="confirm"]').disabled);
    assert.equal(await page.evaluate(() => window.__printed), undefined, 'Missing, forbidden or mismatched originals must not print as empty answers.');
    assert.equal(await page.locator('[data-review-role="workflow-dialog"]').evaluate(e => e.open), true);
    assert.doesNotMatch(await page.locator('[data-review-role="workflow-preview-status"]').textContent(), /저장된 학생 작성 내용이 없습니다/);
    assert.equal(await page.evaluate(() => window.__bulkPosts.length), 0);
    assert.deepEqual(errors, []);
    await page.close();
  }
  {
    const { page, errors } = await pageFor('report', { width: 1280, height: 900 });
    await page.evaluate(() => {
      window.__bulkOriginalMode = 'slow';
      window.OJP = { printReports() { window.__printed = true; } };
    });
    await preview(page, 'print', 4);
    await page.getByLabel('학생 작성 내용 포함', { exact: true }).check();
    await page.locator('[data-workflow-control="confirm"]').click();
    await page.waitForFunction(() => Boolean(window.__bulkOriginalResolve));
    assert.equal(await page.getByLabel('학생 작성 내용 포함', { exact: true }).isDisabled(), true);
    await page.locator('[data-review-role="workflow-dialog"] footer button[value="cancel"]').click();
    await page.evaluate(() => { window.__bulkOriginalMode = 'normal'; window.__bulkOriginalResolve(); });
    await preview(page, 'print', 4);
    assert.equal(await page.getByLabel('학생 작성 내용 포함', { exact: true }).isChecked(), false);
    assert.equal(await page.evaluate(() => window.__printed), undefined, 'A cancelled in-flight original load must never print.');
    assert.equal(await page.evaluate(() => window.__bulkReads.filter(path => path.startsWith('/submission-revisions/')).length), 1);
    assert.deepEqual(errors, []);
    await page.close();
  }
  console.log('PASS bulk review/report/release browser: desktop/mobile, unchanged D-016/D-017 workflows; optional originals default off/no fetch, individual/bulk scope, snapshot recheck, escaped text, tables/code/choices, no cutoff, true empty vs denied/missing, cancellation, core helper and old-core print fallbacks.');
} finally { await browser.close(); }
