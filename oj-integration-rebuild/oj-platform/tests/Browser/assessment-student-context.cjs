'use strict';
// Actual production mount and assets; explicit local transport/state fixture, not server ACL/AI/PDF rendering.
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { createHash } = require('node:crypto');
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(__dirname, '../..');
const out = path.resolve(process.argv[2] || path.join(root, 'tests/.artifacts/assessment-student-context'));
fs.mkdirSync(out, { recursive: true });
const hashes = () => Object.fromEntries(['resources/features/assessment-workflow/workspace.js', 'resources/features/assessment-workflow/workspace.css', 'resources/ui/js/oj-ui.js', 'resources/ui/css/oj-ui-system.css'].map(file => [file, createHash('sha256').update(fs.readFileSync(path.join(root, file))).digest('hex')]));
const before = hashes(), checks = [], errors = [];
function check(value, label) { assert.ok(value, label); checks.push(label); }
let browser;
async function install(page, variant = 'mixed') {
  return page.evaluate(variant => {
    const source = 'oj-essay-interview', assignment = 'essay.design:1';
    const clone = value => JSON.parse(JSON.stringify(value));
    window.calls = []; window.pdfCalls = []; window.transitions = []; window.views = {};
    window.holdReads = false; window.readQueue = [];
    window.bindings = { 20: 'essay.target:65', 21: 'essay.target:67' }; window.fail21 = false;
    const context = student => ({ source, assignment, evaluation: window.bindings[student], student });
    const key = scope => JSON.stringify([scope.source, scope.assignment, scope.evaluation, scope.student]);
    function state(scope) {
      const id = key(scope);
      if (!window.views[id]) {
        window.views[id] = { context: clone(scope), revision: scope.student === 20 ? 5 : 9,
          source: { sourceRevision: 'submission-' + scope.student, rubricRevision: 'rubric-1', gradingMode: 'native',
            rubric: { version: '1', criteria: [] }, hasSubmission: true, evidence: { answer: '검증용 학생 원문 ' + scope.student },
            metadata: { title: '합성 자료 · 서로 다른 재응시 배포', students: [{ id: 20, name: '학생 가' }, { id: 21, name: '학생 나' }] } },
          confirmedGrade: { revision: 2, grade: { total: 8, maximum: 10 } }, outputs: {}, publication: null };
      }
      return window.views[id];
    }
    window.transport = async command => {
      window.calls.push(clone(command));
      if (command.action === 'ai.routing') { return { task_key: command.task, provider_key: 'fixture', model_key: 'fixture-model', profile_fingerprint: 'f'.repeat(64), profile_key: 'fixture-profile', routing_revision: 1, role: 'primary' }; }
      const view = state(command.context);
      if (command.action === 'read') {
        if (window.holdReads) {
          return new Promise((resolve, reject) => window.readQueue.push({ context: clone(command.context),
            resolve: () => resolve(clone(view)), reject: message => reject(new Error(message)) }));
        }
        return clone(view);
      }
      if (command.action === 'report.read') { return { studentName: '학생 ' + command.context.student, title: '합성 평가', version: command.version, report: clone(view.outputs.report.approved) }; }
      if (window.fail21 && command.action === 'output.generate' && command.context.student === 21) {
        window.fail21 = false; const error = new Error('검증용 응답 불확실'); error.uncertain = true; throw error;
      }
      if (command.expectedRevision !== view.revision || command.sourceRevision !== view.source.sourceRevision || command.rubricRevision !== view.source.rubricRevision || !command.commandId) { throw new Error('Fixture CAS or basis mismatch'); }
      const kind = command.payload.kind;
      const output = view.outputs[kind] || (view.outputs[kind] = {});
      if (command.action === 'output.generate' || command.action === 'output.save') {
        output.draft = { body: command.payload.body || '검증용 생성 문서 ' + command.context.student, revision: (output.draft?.revision || 0) + 1,
          gradeRevision: 2, basis: { sourceRevision: view.source.sourceRevision, rubricRevision: view.source.rubricRevision }, includes: {} };
      } else if (command.action === 'output.approve') {
        if (command.payload.outputRevision !== output.draft?.revision) { throw new Error('Fixture output revision mismatch'); }
        output.approved = { ...clone(output.draft), approvedAt: '2026-12-05T12:00:00Z' };
      } else { throw new Error('Unexpected local fixture action ' + command.action); }
      view.revision += 1;
      return clone(view);
    };
    let resolver = (student, scope) => ({ ...scope, evaluation: window.bindings[student] || scope.evaluation });
    if (variant.startsWith('bad-')) {
      resolver = (student, scope) => {
        const result = { ...scope, evaluation: window.bindings[student] || scope.evaluation };
        if (student !== 21) { return result; }
        if (variant === 'bad-source') { result.source = 'other-addon'; }
        if (variant === 'bad-assignment') { result.assignment = 'essay.design:999'; }
        if (variant === 'bad-student') { result.student = 20; }
        if (variant === 'bad-blank') { result.evaluation = ' '; }
        if (variant === 'bad-overflow') { result.evaluation = 'x'.repeat(192); }
        return result;
      };
    }
    const options = { actor: 10, state: clone(state(context(20))), step: 'feedback', steps: ['feedback', 'note', 'report'], transport: window.transport,
      assets: { style: '/resources/features/assessment-workflow/workspace.css' },
      workbenchUrl: '/native', resultUrl: '/student', onStudentChange: (student, view) => window.transitions.push({ student, context: clone(view.context) }) };
    if (variant !== 'legacy') { options.contextForStudent = resolver; }
    try { window.controller = OJP.assessmentWorkflow.mount(document.querySelector('#host'), options); return { ok: true, calls: window.calls.length }; }
    catch (error) { return { ok: false, message: error.message, calls: window.calls.length }; }
  }, variant);
}
(async () => {
  browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL || 'chrome', headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await context.route('**/*', route => {
    const url = new URL(route.request().url());
    if (url.pathname.startsWith('/resources/')) {
      const file = path.resolve(root, '.' + url.pathname);
      if (!file.startsWith(root + path.sep) || !fs.existsSync(file)) { return route.fulfill({ status: 404, body: '' }); }
      return route.fulfill({ contentType: file.endsWith('.js') ? 'text/javascript; charset=utf-8' : file.endsWith('.css') ? 'text/css; charset=utf-8' : 'application/octet-stream', body: fs.readFileSync(file) });
    }
    return route.fulfill({ contentType: 'text/html; charset=utf-8', body: '<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/resources/ui/css/oj-ui-system.css"></head><body class="ojp-app"><p>합성 자료 · client context 검증</p><main id="host"></main><script src="/resources/ui/js/oj-ui.js"></script><script src="/resources/features/assessment-workflow/workspace.js"></script></body></html>' });
  });
  const page = await context.newPage(); page.on('pageerror', error => errors.push(error.message));
  await page.goto('https://assessment-context.test/native');
  check(await page.evaluate(() => OJP.assessmentWorkflow.contextForStudentVersion === 1), 'production optional resolver capability is version1');
  check((await install(page)).ok, 'actual production mount accepts explicit mixed native contexts');
  fs.writeFileSync(path.join(out, 'mounted.html'), await page.content());
  fs.writeFileSync(path.join(out, 'mounted-controls.json'), JSON.stringify(await page.evaluate(() => Array.from(document.querySelectorAll('#host textarea,#host [data-af-step]')).map(node => ({ tag: node.tagName, label: node.getAttribute('aria-label'), text: node.textContent, hidden: node.hidden }))), null, 2));
  const hrefA = new URL(await page.getByRole('link', { name: '학생 가', exact: true }).getAttribute('href'), 'https://assessment-context.test');
  const hrefB = new URL(await page.getByRole('link', { name: '학생 나', exact: true }).getAttribute('href'), 'https://assessment-context.test');
  check(hrefA.searchParams.get('evaluation') === 'essay.target:65' && hrefB.searchParams.get('evaluation') === 'essay.target:67', 'roster links resolve each actual deployment');
  check([hrefA, hrefB].every((url, index) => url.searchParams.get('source') === 'oj-essay-interview' && url.searchParams.get('assignment') === 'essay.design:1' && url.searchParams.get('student') === String(20 + index)), 'roster links preserve source, assignment and selected student');
  await page.getByLabel('피드백 초안', { exact: true }).fill('학생 가의 보관 초안');
  await page.getByRole('link', { name: '학생 나', exact: true }).click();
  await page.waitForFunction(() => controller.getState().context.student === 21);
  check((await page.evaluate(() => calls.at(-1))).context.evaluation === 'essay.target:67', 'student transition reads its resolved deployment');
  check(await page.getByLabel('피드백 초안', { exact: true }).inputValue() === '', 'peer document draft starts isolated');
  await page.getByLabel('피드백 초안', { exact: true }).fill('학생 나의 보관 초안');
  await page.getByRole('link', { name: '학생 가', exact: true }).click();
  await page.waitForFunction(() => controller.getState().context.student === 20);
  check(await page.getByLabel('피드백 초안', { exact: true }).inputValue() === '학생 가의 보관 초안', 'first student draft restores under its own four-axis key');
  await page.getByRole('link', { name: '학생 나', exact: true }).click();
  await page.waitForFunction(() => controller.getState().context.student === 21);
  check(await page.getByLabel('피드백 초안', { exact: true }).inputValue() === '학생 나의 보관 초안', 'second student draft restores under its own four-axis key');
  await page.getByRole('button', { name: '보고서', exact: true }).click();
  await page.getByLabel('학생 가 일괄 대상', { exact: true }).check(); await page.getByLabel('학생 나 일괄 대상', { exact: true }).check();
  await page.evaluate(() => { calls.length = 0; fail21 = true; });
  await page.getByRole('button', { name: '보고서 일괄 생성', exact: true }).click();
  await page.getByRole('button', { name: '확인한 2명 실행', exact: true }).waitFor();
  const prepared = await page.evaluate(() => calls.filter(call => call.action === 'read'));
  check(prepared.length === 2 && prepared[0].context.evaluation === 'essay.target:65' && prepared[1].context.evaluation === 'essay.target:67', 'batch prepare reads both resolved contexts');
  await page.getByRole('button', { name: '확인한 2명 실행', exact: true }).click();
  await page.getByRole('button', { name: '동의하고 초안 생성', exact: true }).click();
  await page.getByRole('button', { name: '실패 항목만 같은 요청으로 재시도', exact: true }).waitFor();
  const failed = await page.evaluate(() => calls.filter(call => call.action === 'output.generate' && call.context.student === 21)[0]);
  await page.evaluate(() => { bindings[21] = 'essay.target:999'; });
  await page.getByRole('button', { name: '실패 항목만 같은 요청으로 재시도', exact: true }).click();
  await page.waitForFunction(() => calls.filter(call => call.action === 'output.generate' && call.context.student === 21).length === 2);
  await page.waitForFunction(() => document.querySelector('[data-af-status]').textContent.includes('실패/미확인 0'));
  const retried = await page.evaluate(() => calls.filter(call => call.action === 'output.generate' && call.context.student === 21).at(-1));
  check(JSON.stringify(retried) === JSON.stringify(failed), 'uncertain batch retry pins exact context, revision, commandID, payload and original consent');
  check(retried.context.evaluation === 'essay.target:67', 'changed resolver cannot redirect a prepared failed operation');
  await page.evaluate(() => { bindings[21] = 'essay.target:67'; });
  await page.getByRole('button', { name: '보고서 일괄 승인', exact: true }).click();
  await page.getByRole('button', { name: '확인한 2명 실행', exact: true }).click();
  await page.waitForFunction(() => calls.filter(call => call.action === 'output.approve').length === 2);
  await page.waitForFunction(() => document.querySelector('[data-af-status]').textContent.includes('실패/미확인 0'));
  const operations = await page.evaluate(() => calls.filter(call => ['output.generate', 'output.approve'].includes(call.action)));
  check(operations.every(call => call.context.source === 'oj-essay-interview' && call.context.assignment === 'essay.design:1' && call.context.evaluation === (call.context.student === 20 ? 'essay.target:65' : 'essay.target:67') && Number.isInteger(call.expectedRevision) && call.commandId && call.sourceRevision === 'submission-' + call.context.student && call.rubricRevision === 'rubric-1'), 'generation and approval preserve all four axes and native source/rubric/CAS basis');
  check(operations.filter(call => call.action === 'output.approve').every(call => call.payload.outputRevision === 1), 'approval targets the prepared document revision');
  check(operations.every(call => call.expectedRevision === (call.context.student === 20 ? 5 : 9) + (call.action === 'output.approve' ? 1 : 0)) && new Set(operations.map(call => call.commandId)).size === 4, 'each new operation keeps its exact CAS revision and unique commandID; retry reuses the original ID');
  await page.evaluate(() => { OJP.assessmentReportPDF = { download: async config => { pdfCalls.push(config); return { pageCount: 1 }; } }; });
  await page.getByRole('link', { name: '학생 나', exact: true }).click();
  await page.waitForFunction(() => controller.getState().context.student === 21);
  await page.getByRole('button', { name: '학생별 보고서 보기', exact: true }).click();
  await page.getByRole('button', { name: 'PDF 다운로드', exact: true }).click();
  await page.waitForFunction(() => pdfCalls.length === 1);
  const pdf = await page.evaluate(() => ({ request: calls.filter(call => call.action === 'report.read').at(-1), document: pdfCalls[0] }));
  check(pdf.request.context.source === 'oj-essay-interview' && pdf.request.context.assignment === 'essay.design:1' && pdf.request.context.evaluation === 'essay.target:67' && pdf.request.context.student === 21 && pdf.request.context.reportRevision === 1 && pdf.request.version === 'approved', 'PDF reauthorization read pins all four selected axes and approved document revision');
  check(pdf.document.document.body === '검증용 생성 문서 21', 'PDF boundary receives the selected approved document only');
  await page.screenshot({ path: path.join(out, 'mixed-approved-report.png'), fullPage: true });
  const trace = await page.evaluate(() => ({ calls, transitions }));
  fs.writeFileSync(path.join(out, 'mixed-trace.json'), JSON.stringify(trace, null, 2));
  // Hold raw transport reads independently: only the latest intent may commit after all prior reads settle.
  await page.reload(); check((await install(page)).ok, 'race fixture mounts the same production client');
  await page.getByLabel('피드백 초안', { exact: true }).fill('경합 학생 가 초안');
  await page.evaluate(() => controller.selectStudent(21));
  await page.getByLabel('피드백 초안', { exact: true }).fill('경합 학생 나 초안');
  await page.evaluate(() => controller.selectStudent(20));
  await page.evaluate(() => {
    holdReads = true; readQueue = []; transitions.length = 0; window.switchResults = [];
    window.originalField = document.querySelector('textarea[aria-label="피드백 초안"]');
    window.raceFirst = controller.selectStudent(21).then(value => switchResults.push({ student: 21, value }));
    window.raceLast = controller.selectStudent(20).then(value => switchResults.push({ student: 20, value }));
  });
  check(await page.getByLabel('피드백 초안', { exact: true }).isDisabled(), 'in-flight student reads lock existing document fields');
  await page.evaluate(async () => { readQueue[1].resolve(); await Promise.resolve(); await Promise.resolve(); });
  check(await page.getByLabel('피드백 초안', { exact: true }).isDisabled() && await page.evaluate(() => originalField === document.querySelector('textarea[aria-label="피드백 초안"]') && transitions.length === 0 && switchResults.length === 0), 'latest raw read arriving first does not unlock or replace fields while an earlier raw read is unsettled');
  await page.evaluate(async () => { readQueue[0].resolve(); await Promise.all([raceFirst, raceLast]); });
  const reverse = await page.evaluate(() => ({ state: controller.getState().context, results: switchResults, transitions: transitions.slice() }));
  check(reverse.state.student === 20 && reverse.state.evaluation === 'essay.target:65' && reverse.results.find(item => item.student === 21)?.value === false && reverse.results.find(item => item.student === 20)?.value === true, 'B then A reversed responses commit only the final A intent and report stale=false/latest=true');
  check(reverse.transitions.length === 1 && reverse.transitions[0].student === 20, 'only latest successful student read emits the owner callback');
  check(!(await page.getByLabel('피드백 초안', { exact: true }).isDisabled()) && await page.getByLabel('피드백 초안', { exact: true }).inputValue() === '경합 학생 가 초안', 'after every raw read settles the correct student draft restores and fields unlock');
  await page.evaluate(() => {
    readQueue = []; transitions.length = 0; switchResults = [];
    document.querySelector('[data-af-status]').textContent = '현재 선택 안내 유지';
    window.errorFirst = controller.selectStudent(21).then(value => switchResults.push({ student: 21, value }), error => switchResults.push({ student: 21, error: error.message }));
    window.errorLast = controller.selectStudent(20).then(value => switchResults.push({ student: 20, value }));
  });
  await page.evaluate(async () => { readQueue[1].resolve(); await Promise.resolve(); await Promise.resolve(); });
  await page.evaluate(async () => { readQueue[0].reject('이전 학생의 늦은 오류'); await Promise.all([errorFirst, errorLast]); });
  const lateError = await page.evaluate(() => ({ student: controller.getState().context.student, status: document.querySelector('[data-af-status]').textContent, results: switchResults, transitions: transitions.slice() }));
  check(lateError.student === 20 && lateError.status === '현재 선택 안내 유지' && lateError.results.find(item => item.student === 21)?.value === false && !lateError.results.some(item => item.error), 'a stale earlier error returns false and cannot overwrite the latest student state or notice');
  check(lateError.transitions.length === 1 && lateError.transitions[0].student === 20, 'stale error emits no owner student-change callback');
  await page.evaluate(() => {
    readQueue = []; window.currentError = null;
    window.failedCurrent = controller.selectStudent(21).catch(error => { currentError = error.message; });
  });
  await page.evaluate(async () => { readQueue[0].reject('현재 학생 읽기 오류'); await failedCurrent; });
  check(await page.evaluate(() => currentError === '현재 학생 읽기 오류' && controller.getState().context.student === 20), 'a current read error still rejects without committing another student');
  await page.screenshot({ path: path.join(out, 'latest-student-draft.png'), fullPage: true });
  await page.evaluate(() => {
    readQueue = []; transitions.length = 0; window.destroyResult = null;
    window.destroyedRead = controller.selectStudent(21).then(value => { destroyResult = value; });
    controller.destroy();
  });
  check(await page.locator('#host').evaluate(node => node.childElementCount === 0), 'destroy immediately clears the old work pane');
  await page.evaluate(async () => { readQueue[0].resolve(); await destroyedRead; });
  check(await page.evaluate(() => destroyResult === false && document.querySelector('#host').childElementCount === 0 && transitions.length === 0 && controller.getState().context.student === 20), 'a read resolving after destroy returns false and cannot restore the pane, state or callback');
  fs.writeFileSync(path.join(out, 'student-read-races.json'), JSON.stringify({ reverse, lateError }, null, 2));
  for (const variant of ['bad-source', 'bad-assignment', 'bad-student', 'bad-blank', 'bad-overflow']) {
    await page.reload(); const result = await install(page, variant);
    check(!result.ok && result.calls === 0 && result.message.includes('배포 정보'), variant + ' fails before any transport');
  }
  await page.reload(); check((await install(page, 'legacy')).ok, 'absent resolver preserves legacy mount');
  const oldHref = new URL(await page.getByRole('link', { name: '학생 나', exact: true }).getAttribute('href'), 'https://assessment-context.test');
  await page.getByRole('link', { name: '학생 나', exact: true }).click();
  await page.waitForFunction(() => controller.getState().context.student === 21);
  check(oldHref.searchParams.get('evaluation') === 'essay.target:65' && (await page.evaluate(() => calls.at(-1))).context.evaluation === 'essay.target:65', 'legacy roster URL/read keeps its unchanged evaluation context');
  check(errors.length === 0, 'no unexpected page errors');
  check(JSON.stringify(before) === JSON.stringify(hashes()), 'production client/assets unchanged during the regression');
  fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify({ status: 'passed', checks, pageErrors: errors, sourceHashes: before,
    limits: ['Actual production workspace.js mount/common assets; explicit local state/transport fixture.', 'No server ACL/CAS implementation, actual AI provider or PDF generation is claimed; backend PHP13/actual-Roster SQL journey is separate.'] }, null, 2));
  console.log(JSON.stringify({ ok: true, checks: checks.length, pageErrors: errors.length }));
})().catch(error => { fs.writeFileSync(path.join(out, 'failure.json'), JSON.stringify({ status: 'failed', message: error.stack, checks, pageErrors: errors, sourceHashes: before }, null, 2)); console.error(error); process.exitCode = 1; }).finally(async () => { await browser?.close(); });
