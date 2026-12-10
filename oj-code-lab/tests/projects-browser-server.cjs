// Disposable localhost fixture for the project pages (1.5.0). Never packaged.
// Serves the real page markup (rendered by tests/project-pages-render.php),
// the shipped assets and the platform UI stylesheet, with an in-memory API
// that mirrors the REST contract closely enough for UI checks. Business rules
// are verified by tests/projects.php, not here.
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');

const root = path.resolve(__dirname, '..');
const platform = process.env.OJ_PLATFORM_PATH || path.resolve(root, '../oj-integration-rebuild/oj-platform');
const php = process.env.PHP_BINARY || 'D:/php/php.exe';
const assetVersion = fs.readFileSync(path.join(root, 'oj-code-lab.php'), 'utf8').match(/^ \* Version: (\S+)/m)[1];
const port = Number(process.env.OCL_PROJECTS_PORT || 33431);
const rendered = JSON.parse(execFileSync(php, [path.join(__dirname, 'project-pages-render.php')], {encoding: 'utf8'}));

const now = () => new Date().toISOString().slice(0, 19).replace('T', ' ');
const learners = [{userId: 10, displayName: '김하늘'}, {userId: 11, displayName: '이서준'}, {userId: 12, displayName: '박지우 (아주 긴 이름의 학생 표시 확인용)'}];
// 1.11.0: the fixture assignment was made for a 수업 earlier (legacy); new ones go to groups.
const context = {type: 'class', id: '5', label: '1학년 5반'};
const groups = [{type: 'group', id: '9', label: '방과후 파이썬반'}, {type: 'group', id: '7', label: '2학년 3반 그룹'}];
let seq = 100; // ids below 100 are reserved for fixed fixture ids
const uuid = () => '00000000-0000-4000-8000-' + String(seq++).padStart(12, '0');
const projects = new Map();
rendered.samples.forEach(sample => {
  const id = uuid();
  projects.set(id, {id, kind: 'template', visibility: 'sample', status: 'active', title: sample.title, summary: sample.summary, brief: sample.brief, rubric: sample.rubric, settings: sample.settings, starter: sample.starter, solution: sample.solution, revision: 1, isOwner: false, canEdit: false, context: null});
});
const quizId = [...projects.values()].find(p => p.title === '퀴즈 프로그램').id;
// One assignment from the quiz with a submission waiting for grading.
const assignmentId = '00000000-0000-4000-8000-000000000001';
const quiz = projects.get(quizId);
// 1.7.0: the fixture assignment has the teacher-browser execution check on.
const fixtureChecks = "expect('문제 3개 이상', lambda: len(quiz) >= 3)\nexpect('공백·대소문자 무시', lambda: check('  Print ', 'print'))\nexpect('다른 답 거부', lambda: not check('input', 'print'))";
projects.set(assignmentId, {...JSON.parse(JSON.stringify(quiz)), id: assignmentId, kind: 'assignment', status: 'published', visibility: 'private', isOwner: true, canEdit: true, context, settings: {...quiz.settings, dueAt: '2026-12-05 18:00:00', maxSubmissions: 3, verification: {mode: 'browser', datasets: [], setup: '', checks: fixtureChecks, correctness: {criterionId: 'r-logic', thresholds: [100, 50, 0]}}}});
const work = new Map();
const submissions = [];
const firstCells = JSON.parse(JSON.stringify(quiz.starter));
firstCells[1].code = "quiz = [\n    {'question': '출력 함수는?', 'answer': 'print'},\n    {'question': '입력 함수는?', 'answer': 'input'},\n    {'question': '길이 함수는?', 'answer': 'len'},\n]\n\ndef check(user, answer):\n    return user.strip().lower() == answer\n";
firstCells[2].outputs = [{type: 'stream', text: '점검 통과!\n'}];
work.set('11', {cells: firstCells, revision: 3, checklist: {k1: true, k2: true}, state: 'submitted', savedAt: '2026-11-23 09:40:00'});
// A second learner whose check() forgets strip(): the re-run must catch it.
const secondCells = JSON.parse(JSON.stringify(firstCells));
secondCells[1].code = secondCells[1].code.replace('user.strip().lower()', 'user.lower()');
work.set('10', {cells: secondCells, revision: 2, checklist: {}, state: 'submitted', savedAt: '2026-11-23 09:50:00'});
submissions.push({id: 2, userId: 10, projectId: assignmentId, attemptNo: 1, snapshot: secondCells, checklist: {}, reflection: {'q-hard': '어려웠어요.', 'q-solve': '찾아봤어요.'}, submittedAt: '2026-11-23 09:51:00', grade: null, feedback: '', score: null, gradedAt: null, releasedAt: null, checkStatus: 'off', checkResult: null});
submissions.push({id: 1, userId: 11, projectId: assignmentId, attemptNo: 1, snapshot: firstCells, checkStatus: 'off', checkResult: null, checklist: {k1: true, k2: true}, reflection: {'q-hard': '대소문자 비교가 헷갈렸어요.', 'q-solve': 'lower()를 써서 해결했습니다.'}, submittedAt: '2026-11-23 09:41:00', grade: null, feedback: '', score: null, gradedAt: null, releasedAt: null});

// D-016 (1.12.0-rc.13), only with OCL_FIXTURE_GROUP_REPORT=1: a group assignment past its deadline whose
// report stage has the bulk bar, and per-learner special notes in the states Special_Notes::inspect() reports.
const groupReportId = '00000000-0000-4000-8000-000000000002';
const specialNotes = {};
if (process.env.OCL_FIXTURE_GROUP_REPORT === '1') {
  projects.set(groupReportId, {...JSON.parse(JSON.stringify(projects.get(assignmentId))), id: groupReportId, title: '퀴즈 프로그램 (그룹)', context: {...groups[1]}, settings: {...projects.get(assignmentId).settings, dueAt: '2026-11-01 18:00:00'}});
  submissions.push({id: 3, userId: 10, projectId: groupReportId, attemptNo: 1, snapshot: secondCells, checklist: {}, reflection: {}, submittedAt: '2026-10-30 09:00:00', grade: {levels: {}}, feedback: '확정', score: 10, gradedAt: '2026-11-02 09:00:00', releasedAt: null, feedbackApproved: false, checkStatus: 'off', checkResult: null});
  submissions.push({id: 4, userId: 11, projectId: groupReportId, attemptNo: 1, snapshot: firstCells, checklist: {}, reflection: {}, submittedAt: '2026-10-30 09:10:00', grade: {levels: {}}, feedback: '확정', score: 12, gradedAt: '2026-11-02 09:10:00', releasedAt: null, feedbackApproved: false, checkStatus: 'off', checkResult: null});
  specialNotes[10] = {status: 'saved', approved: false, text: '반복문으로 문제를 확장함.', revision: 2, token: 't10'};
  specialNotes[11] = {status: 'stale', approved: false, text: '', revision: 1, token: ''};
}
submissions.forEach(s => { s.gradeRevision = 0; });
// Mirrors Special_Notes::approval_block().
const NOTE_SKIP = {missing: '제출한 노트북이 없습니다.', open: '활동이 아직 마감되지 않았습니다.', ungraded: '최근 제출의 평가가 확정되지 않았습니다.', noEvidence: '선택한 종류의 학생 근거가 없습니다.', waiting: '저장된 특기사항이 없습니다.', draft: '저장하지 않은 초안입니다. 학생별 특기사항에서 저장하세요.', stale: '근거나 평가가 바뀌었습니다. 다시 대조해 저장하세요.'};
const noteBlock = n => n.status !== 'saved' ? (NOTE_SKIP[n.status] || '승인할 수 없는 상태입니다.') : (n.approved ? '이미 승인했습니다.' : (n.text.trim() ? '' : '특기사항 본문이 비어 있습니다.'));
function releaseView(x, s, includeNote = false, scoreScope = 'criteria') {
  const approved = !!s.feedbackApproved, details = s.feedbackDetails || {};
  const n = x.context.type === 'group' ? specialNotes[s.userId] : null;
  return {scope: scoreScope, feedbackApproved: approved, feedback: approved ? s.feedback : '',
    strengths: approved ? details.strengths || '' : '', next: approved ? details.next || '' : '', overall: approved ? details.overall || '' : '',
    note: includeNote && n && n.status === 'saved' && n.approved ? n.text : null};
}
function releasePlan(x, s, includeNote, scoreScope) {
  if (!s || s.projectId !== x.id) return {outcome: 'skipped', reason: '제출을 찾을 수 없습니다.'};
  if (!s.gradedAt) return {outcome: 'skipped', reason: '아직 평가하지 않은 제출입니다.'};
  const view = releaseView(x, s, includeNote, scoreScope);
  if (s.releasedAt && JSON.stringify(s.published || releaseView(x, s)) === JSON.stringify(view)) return {outcome: 'skipped', reason: '이미 공개했습니다. 바뀐 내용이 없습니다.'};
  return {outcome: 'ready', reason: '', republish: !!s.releasedAt, feedbackApproved: view.feedbackApproved, noteIncluded: view.note !== null, view};
}
const maxScore = r => r.mode === 'levels' ? r.criteria.reduce((t, c) => t + c.levels[0].points, 0) : r.maxPoints;
const present = p => ({...p, maxScore: maxScore(p.rubric), legacyClassTarget: p.kind === 'assignment' && !!p.context && p.context.type === 'class'});
// Mirrors Verification::present() closely enough for UI checks.
function checkView(x, s) {
  const v = x.settings.verification;
  if (!v || v.mode !== 'browser') return {enabled: false};
  if (!s.checkResult || s.checkStatus === 'off') return {enabled: true, status: s.checkStatus === 'off' ? 'pending' : s.checkStatus, summary: null, tests: [], error: '', suggestion: null};
  const tests = s.checkResult.tests; const max = tests.reduce((t, k) => t + Number(k.points), 0); const pts = tests.filter(k => k.passed).reduce((t, k) => t + Number(k.points), 0);
  const rate = max ? Math.round(pts / max * 1000) / 10 : null;
  let suggestion = null;
  if (s.checkStatus === 'done' && rate !== null && v.correctness.criterionId) { const i = v.correctness.thresholds.findIndex(m => rate >= m); suggestion = {criterionId: v.correctness.criterionId, level: i < 0 ? v.correctness.thresholds.length - 1 : i, rate}; }
  return {enabled: true, status: s.checkStatus, summary: {passed: tests.filter(k => k.passed).length, total: tests.length, points: pts, maxPoints: max, rate}, tests, error: s.checkResult.error || '', suggestion};
}
const studentId = 10;

function send(res, status, body, type = 'application/json') {
  res.writeHead(status, {'Content-Type': type + '; charset=utf-8', 'Cache-Control': 'no-store', 'Cross-Origin-Opener-Policy': 'same-origin', 'Cross-Origin-Embedder-Policy': 'require-corp', 'Cross-Origin-Resource-Policy': 'same-origin'});
  res.end(type === 'application/json' ? JSON.stringify(body) : body);
}
function page(title, body, bundles, real = false, publicHost = false) {
  const css = ['/platform.css', ...bundles.css].map(href => `<link rel="stylesheet" href="${href}${href.startsWith('/assets/') ? '?ver=' + assetVersion : ''}">`).join('');
  const js = bundles.js.map(src => `<script src="${src}${src.startsWith('/assets/') ? '?ver=' + assetVersion : ''}"></script>`).join('');
  const scheme = '<script>document.documentElement.dataset.ojpScheme=new URLSearchParams(location.search).get("scheme")==="dark"?"dark":"auto";</script>';
  const stub = real ? '<script src="/assets/worker-runtime.js"></script>' : "<script>window.OclWorkerRuntime=function(){this.stop=function(){};this.isBusy=function(){return false;};this.run=function(id,code,output,begin){begin();output('로컬 UI 실행 확인\\n');return Promise.resolve({});};};</script>";
  // Match PublicShell.php's real parent boundary for width tests, without an artificial body cap.
  const shell = publicHost ? `<main class="ojp-public-main" id="ojp-main"><div class="ojp-shell">${body}</div></main>` : body;
  const fixtureSizing = publicHost ? '' : '<style>@media screen{.ojp-app{padding:16px;max-width:1200px;margin:0 auto}}</style>';
  return `<!doctype html><html lang="ko" data-ojp-scheme="auto"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>${title}</title>${css}${scheme}${fixtureSizing}</head><body class="ojp-app">${shell}${stub}${js}</body></html>`;
}
const libs = ['/vendor/markdown-it.js', '/assets/markdown.js'];

function readBody(req) {
  return new Promise(resolve => { let data = ''; req.on('data', c => data += c); req.on('end', () => resolve(data ? JSON.parse(data) : {})); });
}

const server = http.createServer(async (req, res) => {
  const url = new URL(req.url, 'http://127.0.0.1:' + port);
  const p = url.pathname;
  if (p === '/favicon.ico') return send(res, 204, '', 'image/x-icon');
  if (p === '/platform.css') return send(res, 200, fs.readFileSync(path.join(platform, 'resources/ui/css/oj-ui-system.css')), 'text/css');
  if (/^\/fonts\/pretendard\/PretendardVariable\.subset\.\d+\.woff2$/.test(p)) return send(res, 200, fs.readFileSync(path.join(platform, 'resources/ui/fonts/pretendard', path.basename(p))), 'font/woff2');
  if (p === '/vendor/markdown-it.js') return send(res, 200, fs.readFileSync(path.join(root, 'resources/vendor/markdown-it/markdown-it.js')), 'application/javascript');
  if (p.startsWith('/assets/')) {
    const name = path.basename(p);
    const file = path.join(root, 'resources', name.endsWith('.css') ? 'css' : 'js', name);
    if (fs.existsSync(file)) return send(res, 200, fs.readFileSync(file), name.endsWith('.css') ? 'text/css' : 'application/javascript');
  }
  if (p === '/student') return send(res, 200, page('프로젝트', rendered.pages.list, {css: ['/assets/learner-nav.css', '/assets/projects.css'], js: ['/assets/project-common.js', '/assets/projects-student.js']}), 'text/html');
  // The rendered workerUrl is '?oj_code_lab_worker=1&v=…' (Worker_Script_Route); serve the shipped worker there.
  if (url.searchParams.get('oj_code_lab_worker') === '1') return send(res, 200, fs.readFileSync(path.join(root, 'resources/js/pyodide-worker.js')), 'application/javascript');
  if (p === '/project') return send(res, 200, page('프로젝트', rendered.pages.workspace, {css: ['/assets/lab.css', '/assets/markdown.css', '/assets/learner-nav.css', '/assets/projects.css'], js: [...libs, '/assets/text-cell.js', '/assets/cell-editor.js', '/assets/lab.js', '/assets/project-common.js', '/assets/project-lab.js']}, url.searchParams.get('real') === '1', url.searchParams.get('host') === 'public'), 'text/html');
  if (p === '/lab') return send(res, 200, page('코드 실습실', rendered.pages.lab, {css: ['/assets/lab.css', '/assets/markdown.css', '/assets/learner-nav.css'], js: [...libs, '/assets/text-cell.js', '/assets/cell-editor.js', '/assets/lab.js']}, url.searchParams.get('real') === '1', url.searchParams.get('host') === 'public'), 'text/html');
  if (p === '/api/notebook' && req.method === 'GET') return send(res, 200, {formatVersion: 2, revision: 1, cells: [{id: 'a', type: 'code', code: 'x=input()  # 2,4,6,8,10 => 30\nx=int(x)\nsum=0\n', outputs: []}]});
  if (p === '/verify') return send(res, 200, page('제출물 확인 실행', rendered.pages.verify, {css: ['/assets/projects.css'], js: ['/assets/worker-runtime.js', '/assets/project-common.js', '/assets/project-verify.js']}, false).replace(/<script>window\.OclWorkerRuntime=.*?<\/script>/, ''), 'text/html');
  if (p === '/api/projects/datasets') return send(res, 200, [{id: 1, label: '팔머펭귄', fileName: 'penguins.csv'}]);
  // The shipped phase links use the registered console paths, not /teacher.
  // Select the existing real SSR variant while retaining the same API state/assets.
  if (p === '/oj-console/addons/oj-code-lab/projects' || p === '/oj-console/addons/oj-code-lab/projects/templates') {
    const view = url.searchParams.get('view');
    const body = view === 'assignment' ? rendered.pages.consoleAssignment
      : view === 'editor' ? rendered.pages.consoleEditor
      : p.endsWith('/templates') ? rendered.pages.consoleTemplates : rendered.pages.console;
    return send(res, 200, page('프로젝트 과제', body, {css: ['/assets/console.css', '/assets/markdown.css', '/assets/projects.css'], js: [...libs, '/assets/project-common.js', '/assets/design-review.js', '/assets/projects-admin.js']}), 'text/html');
  }
  if (p === '/teacher') return send(res, 200, page('프로젝트 과제', rendered.pages.console, {css: ['/assets/console.css', '/assets/markdown.css', '/assets/projects.css'], js: [...libs, '/assets/project-common.js', '/assets/design-review.js', '/assets/projects-admin.js']}), 'text/html');

  // ---- Learner API (current learner: 10) ----
  let m;
  if (p === '/api/my-projects') {
    const items = [...projects.values()].filter(x => x.kind === 'assignment' && x.status === 'published').map(x => {
      const mine = work.get(String(studentId)); const subs = submissions.filter(s => s.userId === studentId && s.projectId === x.id);
      return {id: x.id, title: x.title, summary: x.summary, context: x.context, difficulty: x.brief.difficulty, estimatedMinutes: x.brief.estimatedMinutes, dueAt: x.settings.dueAt, pastDue: false, maxSubmissions: x.settings.maxSubmissions, state: mine ? mine.state : 'not_started', submissionCount: subs.length, score: null, maxScore: maxScore(x.rubric), savedAt: mine ? mine.savedAt : null};
    });
    return send(res, 200, {items});
  }
  if ((m = p.match(/^\/api\/my-projects\/([0-9a-f-]{36})(\/submissions)?$/))) {
    const x = projects.get(m[1]); if (!x) return send(res, 404, {message: '프로젝트를 찾을 수 없습니다.'});
    const mine = work.get(String(studentId));
    const subs = submissions.filter(s => s.userId === studentId && s.projectId === x.id).sort((a, b) => b.attemptNo - a.attemptNo);
    if (!m[2] && req.method === 'GET') {
      return send(res, 200, {project: {id: x.id, title: x.title, summary: x.summary, context: x.context, brief: x.brief, rubric: x.rubric, maxScore: maxScore(x.rubric), settings: x.settings, pastDue: false, solution: null}, formatVersion: 3, cells: mine ? mine.cells : x.starter, revision: mine ? mine.revision : 0, checklist: mine ? mine.checklist : {}, state: mine ? mine.state : 'not_started', submissions: subs.map(s => ({id: s.id, attemptNo: s.attemptNo, submittedAt: s.submittedAt, reflection: s.reflection, checklist: s.checklist, status: s.releasedAt ? 'released' : 'submitted', grade: s.releasedAt ? s.grade : null, score: s.releasedAt ? s.score : null, feedback: s.releasedAt && s.feedbackApproved ? s.feedback : '', feedbackApproved: !!(s.releasedAt && s.feedbackApproved), strengths: s.releasedAt && s.feedbackApproved ? s.feedbackDetails.strengths : '', next: s.releasedAt && s.feedbackApproved ? s.feedbackDetails.next : '', overall: s.releasedAt && s.feedbackApproved ? s.feedbackDetails.overall : '', releasedAt: s.releasedAt}))});
    }
    const body = await readBody(req);
    if (!m[2]) {
      const revision = mine ? mine.revision : 0;
      if (body.revision !== revision) return send(res, 409, {message: '다른 탭에서 바뀌었습니다.'});
      work.set(String(studentId), {cells: body.cells, revision: revision + 1, checklist: body.checklist || {}, state: mine ? mine.state : 'in_progress', savedAt: now()});
      return send(res, 200, {revision: revision + 1, updatedAt: now(), formatVersion: 3});
    }
    if (!mine || body.revision !== mine.revision) return send(res, 409, {message: '저장한 뒤 다시 제출해 주세요.'});
    if (!body.reflection['q-hard'] || !body.reflection['q-solve']) return send(res, 400, {message: '「어려웠던 점은 무엇이었나요?」에 답해 주세요.'});
    const s = {id: submissions.length + 1, userId: studentId, projectId: x.id, attemptNo: subs.length + 1, snapshot: mine.cells, checklist: body.checklist, reflection: body.reflection, submittedAt: now(), grade: null, feedback: '', score: null, gradedAt: null, releasedAt: null, checkStatus: 'off', checkResult: null};
    submissions.push(s); mine.state = 'submitted';
    return send(res, 200, {submission: {id: s.id, attemptNo: s.attemptNo, submittedAt: s.submittedAt, reflection: s.reflection, checklist: s.checklist, status: 'submitted', grade: null, score: null, feedback: '', releasedAt: null}, submissionCount: s.attemptNo});
  }

  // ---- Teacher API ----
  // This native-UI fixture does not implement the shared workflow repository.
  // Fail explicitly instead of pretending that a missing service is unmanaged.
  if (/^\/api\/projects\/[0-9a-f-]{36}\/learners\/\d+\/workflow$/.test(p)) {
    return send(res, 503, {code: 'oj_code_lab_workflow_unavailable', message: '공통 평가 서비스가 없는 격리 시험입니다. 기존 점수·보고서 도구만 검증합니다.'});
  }
  if ((m = p.match(/^\/api\/projects\/([0-9a-f-]{36})\/submissions\/(\d+)\/feedback$/)) && req.method === 'PUT') {
    const s = submissions.find(item => item.id === Number(m[2]) && item.projectId === m[1]);
    if (!s) return send(res, 404, {message: '제출을 찾을 수 없습니다.'});
    const body = await readBody(req);
    if (!s.gradedAt) return send(res, 409, {message: '점수를 먼저 승인해야 피드백을 저장할 수 있습니다.'});
    if (body.gradeRevision != null && body.gradeRevision !== s.gradeRevision) return send(res, 409, {message: '점수가 바뀌었습니다. 다시 불러온 뒤 저장하세요.'});
    const details = {strengths: body.strengths || '', next: body.next || '', overall: body.overall || ''};
    const same = body.feedback === s.feedback && JSON.stringify(details) === JSON.stringify(s.feedbackDetails || {strengths: '', next: '', overall: ''});
    Object.assign(s, {feedback: body.feedback, feedbackDetails: details, feedbackApproved: !!s.feedbackApproved && same});
    return send(res, 200, s);
  }
  if (p === '/api/projects' && req.method === 'GET') {
    const view = url.searchParams.get('view');
    const items = [...projects.values()].filter(x => view === 'assignments' ? x.kind === 'assignment' : x.kind === 'template').map(x => {
      const item = present(x); delete item.starter; delete item.solution;
      if (x.kind === 'assignment') {
        const attempts=submissions.filter(s=>s.projectId===x.id && learners.some(l=>l.userId===s.userId));
        const latest=new Map(attempts.slice().sort((a,b)=>a.attemptNo-b.attemptNo).map(s=>[s.userId,s]));
        item.counts={attempts:attempts.length};
        for(const s of latest.values()){const state=s.releasedAt?'released':s.gradedAt?'graded':'submitted';item.counts[state]=(item.counts[state]||0)+1;}
      }
      return item;
    });
    return send(res, 200, {items, contexts: [context, ...groups], groups});
  }
  if (p === '/api/projects' && req.method === 'POST') {
    const body = await readBody(req); const source = body.sourceId ? projects.get(body.sourceId) : null; const id = uuid();
    const base = source ? JSON.parse(JSON.stringify(source)) : {brief: {description: '', goals: [], difficulty: 'beginner', estimatedMinutes: 0, steps: [], checklist: [], links: []}, rubric: {mode: 'points', maxPoints: 100}, settings: {dueAt: null, maxSubmissions: 3, solutionRelease: 'never', solutionReleased: false, reflection: rendered.samples[0].settings.reflection}, starter: [{id: 'work-main', type: 'code', role: 'work', locked: false, code: '# 여기에 코드를 작성하세요.\n', outputs: []}], solution: [], summary: ''};
    const created = {...base, id, kind: 'template', status: 'active', visibility: 'private', isOwner: true, canEdit: true, context: null, revision: 1, title: source ? source.title + ' (복사본)' : (body.title || '새 프로젝트')};
    projects.set(id, created); return send(res, 200, present(created));
  }
  if ((m = p.match(/^\/api\/projects\/([0-9a-f-]{36})(\/status|\/assign|\/learners(?:\/(\d+))?|\/submissions\/(\d+)\/grade|\/submissions\/(\d+)\/ai|\/verification|\/submissions\/(\d+)\/(snapshot|check)|\/bulk|\/report-sheets|\/report|\/report\/summary|\/special-notes|\/publication-preview)?$/))) {
    const x = projects.get(m[1]); if (!x) return send(res, 404, {message: '프로젝트를 찾을 수 없습니다.'});
    const action = m[2] || '';
    if(!action && req.method==='GET' && url.searchParams.get('view')==='overview'){
      const {id,kind,title,summary,status,context,revision,legacyClassTarget,maxScore}=present(x);
      return send(res,200,{id,kind,title,summary,status,context,revision,legacyClassTarget,maxScore,
        brief:{description:x.brief.description,goals:x.brief.goals,estimatedMinutes:x.brief.estimatedMinutes,steps:x.brief.steps.map(s=>s.title)},
        criteria:(x.rubric.criteria||[]).map(c=>c.title),settings:{dueAt:x.settings.dueAt,maxSubmissions:x.settings.maxSubmissions}});
    }
    if (!action && req.method === 'GET') { const item = present(x); if (item.kind === 'template' || item.legacyClassTarget) item.assignableGroups = groups; return send(res, 200, item); }
    const body = req.method === 'GET' ? {} : await readBody(req);
    if (!action) {
      if (body.revision !== x.revision) return send(res, 409, {message: '다른 화면에서 프로젝트가 바뀌었습니다.'});
      if (!body.title) return send(res, 400, {message: '제목을 입력해 주세요.'});
      if (x.kind === 'assignment' && body.contextId) {
        const g = groups.find(item => item.id === body.contextId);
        if (body.contextType !== 'group' || !g) return send(res, 400, {message: '프로젝트 과제는 그룹에만 배정할 수 있습니다. 그룹을 선택해 주세요.'});
        x.context = {...g};
      }
      Object.assign(x, x.kind === 'template' ? {title: body.title, summary: body.summary, brief: body.brief, starter: body.starter, solution: body.solution, rubric: body.rubric, settings: body.settings, visibility: body.visibility || x.visibility} : {title: body.title, summary: body.summary, settings: body.settings});
      x.revision += 1; return send(res, 200, present(x));
    }
    if (action === '/status') { x.status = body.archived ? 'archived' : (x.kind === 'assignment' ? 'published' : 'active'); x.revision += 1; return send(res, 200, present(x)); }
    if (action === '/assign') {
      if (body.contextType !== 'group') return send(res, 400, {message: '프로젝트 과제는 그룹에만 배정할 수 있습니다. 그룹을 선택해 주세요.'});
      const id = uuid(); const label = (groups.find(g => g.id === body.contextId) || {label: body.contextId}).label;
      const created = {...JSON.parse(JSON.stringify(x)), id, kind: 'assignment', status: 'published', visibility: 'private', canEdit: true, isOwner: true, context: {type: body.contextType, id: body.contextId, label}, settings: {...x.settings, ...body.settings, dueAt: body.settings.dueAt ? body.settings.dueAt.replace('T', ' ') + ':00' : null}, revision: 1};
      projects.set(id, created); return send(res, 200, present(created));
    }
    if (action === '/verification') {
      const v = x.settings.verification;
      const retry = url.searchParams.get('retry') === '1';
      const queue = submissions.filter(s => s.projectId === x.id && (s.checkStatus === 'off' || (retry && s.checkStatus === 'failed'))).map(s => ({id: s.id, userId: s.userId, attemptNo: s.attemptNo, contentHash: 'h' + s.id, displayName: learners.find(l => l.userId === s.userId).displayName}));
      return send(res, 200, {project: {id: x.id, title: x.title, context: x.context}, verification: {setup: v.setup, checks: v.checks, datasets: [], configHash: 'c'}, queue, counts: {}});
    }
    if (m[6]) {
      const s = submissions.find(item => item.id === Number(m[6]));
      if (m[7] === 'snapshot') return send(res, 200, {id: s.id, contentHash: 'h' + s.id, cells: s.snapshot});
      if (body.contentHash !== 'h' + s.id) return send(res, 409, {message: '실행한 제출 내용이 서버의 제출과 다릅니다.'});
      s.checkStatus = body.status === 'done' ? 'done' : 'failed'; s.checkResult = body.result;
      return send(res, 200, checkView(x, s));
    }
    if (action === '/report') return send(res, 200, {revision: 0, document: null, canEdit: true, includedNotes: []});
    if (action === '/report/summary') return send(res, 200, {summary: ['제출 ' + submissions.filter(s => s.projectId === x.id).length + '명']});
    if (action === '/publication-preview') {
      const ids = String(url.searchParams.get('submissionIds') || '').split(',').map(Number).filter(Boolean);
      return send(res, 200, {items: ids.map(id => {
        const plan = releasePlan(x, submissions.find(s => s.id === id), url.searchParams.get('includeNote') === '1', url.searchParams.get('scoreScope') || 'criteria');
        delete plan.view; return {id, ...plan};
      })});
    }
    if (action === '/special-notes') {
      const ids = String(url.searchParams.get('submissionIds') || '').split(',').map(Number).filter(Boolean);
      return send(res, 200, {projectRevision: x.revision, items: ids.map(id => {
        const s = submissions.find(item => item.id === id && item.projectId === x.id);
        if (!s) return {id, outcome: 'skipped', reason: '제출을 찾을 수 없습니다.'};
        const n = specialNotes[s.userId] || {status: 'waiting'}; const why = noteBlock(n);
        return why ? {id, outcome: 'skipped', reason: why} : {id, outcome: 'ready', reason: '', revision: n.revision, token: n.token};
      })});
    }
    if (action === '/bulk' && body.action === 'approve_note') {
      if (body.verified !== true || body.projectRevision !== x.revision) return send(res, 400, {message: '저장된 초안을 원문·확정 평가와 대조했다는 확인이 필요합니다.'});
      const results = body.submissionIds.map(id => {
        const s = submissions.find(item => item.id === id && item.projectId === x.id);
        if (!s) return {id, outcome: 'skipped', reason: '제출을 찾을 수 없습니다.'};
        const n = specialNotes[s.userId] || {status: 'waiting'}; const why = noteBlock(n); const seen = (body.notes || {})[id] || {};
        if (why) return {id, outcome: 'skipped', reason: why};
        if (seen.revision !== n.revision || seen.token !== n.token) return {id, outcome: 'skipped', reason: '확인한 뒤 특기사항이 바뀌었습니다. 다시 확인하세요.'};
        n.approved = true; n.revision += 1; return {id, outcome: 'done', reason: ''};
      });
      const done = results.filter(r => r.outcome === 'done').length;
      return send(res, 200, {action: body.action, done, skipped: results.length - done, results});
    }
    if (action === '/bulk') {
      const results = body.submissionIds.map(id => {
        const s = submissions.find(item => item.id === id);
        if (!s) return {id, outcome: 'skipped', reason: '제출을 찾을 수 없습니다.'};
        if (body.action === 'release') {
          const plan = releasePlan(x, s, body.includeNote === true, body.scoreScope || 'criteria');
          if (plan.outcome !== 'ready') return {id, outcome: 'skipped', reason: plan.reason};
          s.published = plan.view; s.releasedAt = now();
          return {id, outcome: 'done', reason: [plan.republish ? '다시 공개' : '', s.feedbackApproved ? '' : '피드백 미승인 · 점수만 공개', plan.noteIncluded ? '특기사항 포함' : ''].filter(Boolean).join(' · ')};
        }
        // D-016: feedback approval mirrors bulk_feedback(); it never changes score or release.
        if (body.action === 'approve_feedback') {
          if (!s.gradedAt) return {id, outcome: 'skipped', reason: '점수를 먼저 승인해야 합니다.'};
          if (s.feedbackApproved) return {id, outcome: 'skipped', reason: '이미 피드백을 승인했습니다.'};
          s.feedbackApproved = true; return {id, outcome: 'done', reason: ''};
        }
        if (body.action === 'ai_request') { (globalThis.aiRuns ||= {})[id] = {state: 'queued', reads: 0}; return {id, outcome: 'done', reason: ''}; }
        if (s.gradedAt) return {id, outcome: 'skipped', reason: '이미 평가한 제출입니다. 바꾸려면 개별로 수정하세요.'};
        const view = checkView(x, s); const run = (globalThis.aiRuns || {})[id];
        if (!view.suggestion || !run || run.state !== 'ready') return {id, outcome: 'skipped', reason: '제안이 없는 항목: ' + x.rubric.criteria.filter(c => c.id !== (view.suggestion || {}).criterionId).map(c => c.title).join(', ')};
        const levels = {}; x.rubric.criteria.forEach(c => { levels[c.id] = c.id === view.suggestion.criterionId ? view.suggestion.level : 0; });
        Object.assign(s, {grade: {levels}, score: x.rubric.criteria.reduce((t, c) => t + c.levels[levels[c.id]].points, 0), gradedAt: now(), feedback: 'AI 종합 의견', feedbackApproved: false, feedbackDetails: {strengths: '자료 구조', next: '점수 출력', overall: ''}});
        return {id, outcome: 'done', reason: ''};
      });
      const done = results.filter(r => r.outcome === 'done').length;
      return send(res, 200, {action: body.action, done, skipped: results.length - done, results});
    }
    if (action === '/report-sheets') {
      const ids = String(url.searchParams.get('submissionIds') || '').split(',').map(Number).filter(Boolean);
      const found = ids.map(id => submissions.find(s => s.id === id && s.projectId === x.id)).filter(Boolean);
      return send(res, 200, {title: x.title, contextLabel: x.context.label, maxScore: maxScore(x.rubric), skipped: ids.length - found.length,
        criteria: x.rubric.mode === 'levels' ? x.rubric.criteria.map(c => ({id: c.id, title: c.title, levels: c.levels.map(l => ({label: l.label, points: l.points}))})) : [],
        sheets: found.map(s => ({submissionId: s.id, userId: s.userId, displayName: learners.find(l => l.userId === s.userId).displayName, attemptNo: s.attemptNo, submittedAt: s.submittedAt,
          gradedAt: s.gradedAt, score: s.gradedAt ? s.score : null, grade: s.gradedAt ? s.grade : null, feedback: s.feedback, feedbackApproved: !!(s.gradedAt && s.feedbackApproved), releasedAt: s.releasedAt, ...(s.feedbackDetails || {strengths: '', next: '', overall: ''})}))});
    }
    if (action.startsWith('/learners') && !m[3]) {
      return send(res, 200, {rows: learners.map(l => {
        const subs = submissions.filter(s => s.userId === l.userId && s.projectId === x.id).sort((a, b) => b.attemptNo - a.attemptNo);
        const w = work.get(String(l.userId)); const latest = subs[0];
        const state = latest ? (latest.releasedAt ? 'released' : (latest.gradedAt ? 'graded' : 'submitted')) : (w ? 'in_progress' : 'not_started');
        return {...l, state, savedAt: w ? w.savedAt : null, submissionCount: subs.length, submittedAt: latest ? latest.submittedAt : null, score: latest ? latest.score : null, released: !!(latest && latest.releasedAt), hasError: false, checkStatus: latest ? latest.checkStatus : null, submissionId: latest ? latest.id : null, feedbackApproved: latest && latest.gradedAt ? !!latest.feedbackApproved : null};
      }), nextCursor: '', rosterRevision: 'r1', maxScore: maxScore(x.rubric), aiAvailable: true});
    }
    if (m[3]) {
      const uid = Number(m[3]); const w = work.get(String(uid));
      return send(res, 200, {userId: uid, displayName: learners.find(l => l.userId === uid).displayName, work: w ? {cells: w.cells, revision: w.revision, savedAt: w.savedAt, state: w.state} : null, submissions: submissions.filter(s => s.userId === uid && s.projectId === x.id).sort((a, b) => b.attemptNo - a.attemptNo).map(s => ({...s, check: checkView(x, s)})), canEvaluate: true, aiAvailable: true});
    }
    if (m[5]) {
      // Fixture of the P3 AI draft: consent -> queued -> ready on the next read.
      const sid = Number(m[5]); const runs = (globalThis.aiRuns ||= {});
      if (req.method === 'POST') { runs[sid] = {state: 'queued', reads: 0}; }
      const run = runs[sid];
      if (run && req.method === 'GET' && run.state === 'queued' && ++run.reads >= 1) { run.state = 'ready'; }
      const draft = run && run.state === 'ready' ? {needsReview: true, summary: '자료 구조와 채점 함수는 잘 작성했으나 점수 출력이 빠졌습니다.', limitations: [], criteria: x.rubric.criteria.map((c, i) => ({id: c.id, title: c.title, score: i === 1 ? 32 : c.levels[0].points, maxScore: c.levels[0].points, level: i === 1 ? null : 0, levelLabel: i === 1 ? null : c.levels[0].label, needsReview: i === 1, feedback: i === 1 ? '점수 계산 코드가 없습니다.' : '요구사항을 충족했습니다.', evidence: '코드 셀 2'}))} : null;
      return send(res, 200, {installed: true, reason: '', routingReady: true, code: '', consentFingerprint: 'fp-local', run: run ? {state: run.state, errorCode: '', createdAt: now()} : null, draft, sent: {cells: 3, reflections: 2, answers_trimmed: false, outputs_trimmed: false}});
    }
    if (m[4]) {
      const s = submissions.find(item => item.id === Number(m[4]));
      if (!s || s.projectId !== x.id) return send(res, 404, {message: '제출을 찾을 수 없습니다.'});
      if (body.gradeRevision != null && body.gradeRevision !== (s.gradeRevision || 0)) return send(res, 409, {message: '다른 교사가 점수를 변경했습니다. 입력을 보존하고 현재 판을 확인하세요.'});
      let score = 0;
      if (x.rubric.mode === 'levels') {
        for (const c of x.rubric.criteria) { const i = body.grade.levels[c.id]; if (i === undefined) return send(res, 400, {message: '「' + c.title + '」의 등급을 골라 주세요.'}); score += c.levels[i].points; }
      } else { score = Number(body.grade.points); }
      const scoreOnly = ['feedback', 'strengths', 'next', 'overall'].every(key => body[key] == null);
      Object.assign(s, {grade: body.grade, score, gradedAt: now(), gradeRevision: (s.gradeRevision || 0) + 1, releasedAt: body.release ? now() : null,
        feedback: scoreOnly ? s.feedback : body.feedback,
        feedbackApproved: scoreOnly ? !!s.feedbackApproved : (typeof body.feedbackApproved === 'boolean' ? body.feedbackApproved : true),
        feedbackDetails: scoreOnly ? (s.feedbackDetails || {strengths: '', next: '', overall: ''}) : {strengths: body.strengths || '', next: body.next || '', overall: body.overall || ''}});
      return send(res, 200, s);
    }
  }
  send(res, 404, {message: 'not found'});
});
server.listen(port, '127.0.0.1', () => console.log('Projects browser fixture: http://127.0.0.1:' + port + ' (/student, /project?id=' + assignmentId + ', /teacher; add &scheme=dark)'));
