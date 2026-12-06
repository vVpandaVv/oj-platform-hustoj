// Disposable localhost fixture for the 1.8.0 teacher workflow and student pages. Never packaged.
// Serves the shipped assets and the platform UI stylesheet with an in-memory API that follows the
// REST contract closely enough for screen checks. Business rules are verified by tests/store.php.
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');

const root = path.resolve(__dirname, '..');
const platform = process.env.OJ_PLATFORM_PATH || path.resolve(root, '../oj-integration-rebuild/oj-platform');
const port = Number(process.env.OJEI_PORT || 33441);
const iso = offset => new Date(Date.now() + offset).toISOString().replace(/\.\d+Z$/, 'Z');
const LEVEL = {draft: 0, content_confirmed: 1, criteria_confirmed: 2, design_approved: 3, deployed: 4};
function displayedQuestions(persona, questions) {
    const php = 'require $argv[1]; [$tone, $questions] = json_decode(stream_get_contents(STDIN), true); '
        + 'echo json_encode(array_map(fn($q) => OJ\\EssayInterview\\TeacherPersona::question($q, $tone), $questions));';
    const result = execFileSync(process.env.PHP_BINARY || 'php', ['-r', php, path.join(root, 'src', 'TeacherPersona.php')], {
        input: JSON.stringify([persona?.tone || 'calm', questions]), encoding: 'utf8', windowsHide: true,
    });
    return JSON.parse(result);
}

const people = {2: ['김하늘', 'sky'], 3: ['이서준', 'seojun'], 5: ['박지우', 'jiwoo'], 6: ['최민서', 'minseo'], 8: ['정도윤', 'doyun']};
const contexts = [{type: 'group', id: 'g2', label: '5학년 1반', learners: [2, 3, 5]}, {type: 'group', id: 'g1', label: '과학 동아리', learners: [5, 6]}];
const rubric = [{label: '열의 이동 설명', max: 10, goal: '그늘과 양지의 온도 차이가 생기는 까닭을 설명한다.', units: ['u1', 'u2'], unobservedScore: 0,
    levels: [{score: 0, description: '설명할 근거가 없다.'}, {score: 5, description: '온도 차이만 말했다.'}, {score: 10, description: '햇빛을 받는 정도와 땅의 온도를 연결해 설명했다.'}],
    coreQuestions: [{question: '체육 시간이 끝나고 쉴 곳을 고른다면 어디를 고르겠어요? 왜 그런가요?', followUp: '그곳이 더 시원한 까닭은 무엇일까요?'}]}];
const assessments = new Map();
const library = [{id: 1, kind: 'content', title: '열의 이동 학습 내용', shared: true, builtin: false, owner: true, summary: '자료 1개 · 학습 내용 4개', payload: null}];
let nextLibrary = 2;
let nextFigure = 1;
const builtins = [{id: 'builtin-1', kind: 'rubric', title: '설명·근거·적용 3항목', shared: true, builtin: true, owner: false, summary: '3개 항목 · 30점',
    payload: {rubric: ['원리 설명', '근거 제시', '생활 적용'].map(label => ({label, goal: label + '을 한다.', unobservedScore: 0,
        levels: [{score: 0, description: '근거가 없다.'}, {score: 4, description: '일부만 했다.'}, {score: 7, description: '대체로 했다.'}, {score: 10, description: '정확히 했다.'}]}))}}];
const libraryList = () => [...library, ...builtins].map(({payload, ...item}) => item);
let nextId = 10;
function make(fields) {
    const id = nextId++;
    const item = {id, title: '', topic: '', status: 'draft', mode: 'fixed', archived: false, revision: 0, limit: 8, durationMinutes: 0, helpEnabled: true, rubric: [],
        materials: [], units: [], outOfScope: '', settings: {practice: true, reflection: true, publishImmediately: false, revealAfterClose: false, signalThreshold: 3},
        blueprint: null, summary: null, targets: [], figures: [], learningGoals: [], standards: [], sessions: new Map(), createdAt: iso(-86400000), updatedAt: iso(0), ...fields};
    assessments.set(id, item);
    return item;
}
const transcript = [
    {role: 'assistant', text: rubric[0].coreQuestions[0].question, at: iso(-600000), basis: {kind: 'core', criterion: '열의 이동 설명', coreId: 1}},
    {role: 'student', text: '나무 그늘이요. 햇빛이 안 닿아서 땅이 덜 뜨거워요.', at: iso(-560000)},
    {role: 'assistant', text: rubric[0].coreQuestions[0].followUp, at: iso(-540000), basis: {kind: 'followUp', criterion: '열의 이동 설명', coreId: 1}},
    {role: 'student', text: '땅이 덜 뜨거우면 그 위 공기도 덜 데워져서 시원해요.', at: iso(-500000)},
];
const aiGrade = {rubricVersion: 2, items: [{label: '열의 이동 설명', score: 10, max: 10, reason: '2번 답변의 아래 발언을 근거로 루브릭의 10점 단계를 선택했습니다.',
    evidence: '2번 답변 · 땅이 덜 뜨거우면 그 위 공기도 덜 데워져서 시원해요.', observed: true}], total: 10, max: 10,
    feedback: '땅과 공기의 온도를 연결해 설명했어요.', strengths: '비교의 근거를 찾았어요.', nextSteps: '같은 조건에서 측정해 보세요.', overall: '원리를 근거로 설명했어요.'};
function session(student, target, fields = {}) {
    return {student, target, attempt: 1, status: 'assigned', turn: 0, messages: [], grade: null, teacherGrade: null, publishedGrade: null,
        reviewedAt: null, publishedAt: null, closedReason: null, events: [], ...fields};
}
const live = make({title: '열의 이동 구술 평가', topic: '그늘과 양지의 온도 차이를 생각해 보세요.', status: 'deployed', limit: 4, rubric,
    materials: [{name: '교과서 3단원', text: '햇빛이 닿는 곳의 땅은 햇빛을 받아 데워지고, 그늘진 곳은 덜 데워진다. 데워진 땅은 주변 공기를 데운다.'}],
    units: [{id: 'u1', kind: 'principle', title: '그늘과 양지의 온도 차이', statement: '햇빛을 받는 땅은 데워지고 그늘진 땅은 덜 데워진다.', core: true, public: false},
        {id: 'u2', kind: 'process', title: '데워진 땅이 공기를 데움', statement: '데워진 땅은 주변 공기를 데운다.', core: true, public: false},
        {id: 'u3', kind: 'misconception', title: '그늘이 찬 기운을 낸다', statement: '그늘은 받는 열이 적을 뿐 찬 기운을 내지 않는다.', core: false, public: false},
        {id: 'u4', kind: 'term', title: '복사', statement: '빛으로 에너지가 전해지는 방식이에요.', core: false, public: true}],
    targets: [{id: 1, type: 'class', contextId: 'c1', label: '5학년 1반', opensAt: null, closesAt: iso(86400000)},
        {id: 2, type: 'group', contextId: 'g1', label: '과학 동아리', opensAt: null, closesAt: iso(-3600000)}]});
library[0].payload = {topic: live.topic, materials: live.materials, units: live.units};
live.sessions.set(2, session(2, 1, {status: 'graded', turn: 2, messages: transcript, grade: aiGrade}));
live.sessions.set(3, session(3, 1, {status: 'active', turn: 1, messages: transcript.slice(0, 1), events: [{event: 'blur', turn: 1, at: iso(-300000), occurredAt: iso(-300000)}, {event: 'paste', detail: 84, turn: 1, at: iso(-200000), occurredAt: iso(-200000)}]}));
live.sessions.set(5, session(5, 1, {status: 'graded', turn: 2, messages: transcript, grade: aiGrade, teacherGrade: aiGrade, reviewedAt: iso(-100000)}));
live.sessions.set(6, session(6, 2, {status: 'active', turn: 1, messages: transcript.slice(0, 2)}));
const blueprint = {criteria: [{targets: [{id: 'c1t1', aim: 'explain', units: ['u1'], evidence: '햇빛을 받는 정도와 땅의 온도를 연결'},
    {id: 'c1t2', aim: 'transfer', units: ['u2'], evidence: '다른 장소에 적용'}], openers: ['체육 시간이 끝나고 쉴 곳을 고른다면 어디를 고르겠어요?'], misconceptions: ['u3']}]};
const adaptive = make({title: '그늘 적응형 문답', topic: live.topic, status: 'deployed', mode: 'adaptive', limit: 6, rubric: rubric.map(c => ({...c, coreQuestions: []})),
    materials: live.materials, units: live.units, blueprint, targets: [{id: 1, type: 'class', contextId: 'c1', label: '5학년 1반', opensAt: null, closesAt: iso(86400000)}]});
const ledgerOf = (verdicts, mis) => ({targets: {c1t1: {status: 'sufficient', probes: 2, quotes: []}, c1t2: {status: 'partial', probes: 1, quotes: []}}, current: 'c1t2',
    units: Object.fromEntries(Object.entries(verdicts).map(([id, verdict]) => [id, {verdict, answer: 1}])), misconceptions: mis ? {u3: {challenged: true, quotes: [{answer: 1, quote: '그늘은 차가운 기운이 나와요'}]}} : {},
    newMisconceptions: [{text: '바람이 그늘로 모인다', answer: 2}]});
const adaptiveBasis = {kind: 'adaptive', action: 'open', criterion: '열의 이동 설명', target: 'c1t1', aim: 'explain', units: ['u1']};
const graded = (verdicts, mis, total) => ({status: 'graded', turn: 3, messages: transcript.map((m, i) => m.role === 'assistant' ? {...m, basis: adaptiveBasis} : m),
    grade: {...aiGrade, total, items: [{...aiGrade.items[0], score: total, strength: '“땅이 덜 뜨거우면”이라고 잘 연결했어요.', rethink: '공기는 어떻게 데워질까요?', next: '교과서 3단원의 그늘 실험을 다시 보세요.'}]},
    teacherGrade: {...aiGrade, total, items: [{...aiGrade.items[0], score: total}]}, reviewedAt: iso(-1000), ledger: ledgerOf(verdicts, mis), reflection: '처음엔 그늘이 차갑다고 생각했어요.'});
adaptive.sessions.set(2, session(2, 1, graded({u1: 'correct', u2: 'partial'}, false, 10)));
adaptive.sessions.set(3, session(3, 1, graded({u1: 'misconception', u2: 'none'}, true, 5)));
const needsReview = graded({u1: 'partial'}, true, 5);
needsReview.grade.items[0].teacherReview = true;
needsReview.grade.items[0].evidenceReview = {previousScore: 0, finalScore: 5, confirmedLower: 5, pendingMaximum: 10, levels: [{score: 5, checks: [{
    requirement: '온도 차이를 관찰한다.', search: 'absent', secondSearch: 'shown', verification: 'shown',
    answer: 2, quote: '땅이 덜 뜨거우면 공기도 덜 데워져요.', additionalEvidence: [{answer: 1, quote: '나무 그늘이요.'}]
}]}], maximumCheck: {status: 'missing', roles: [{question: '온도가 바뀌는 과정에서 무엇을 설명했나요?', answers: [
    {answer: 2, quote: '공기도 덜 데워져요.'}
]}]}};
needsReview.ledger.scoreReviewTargets = {0: ['c1t1']};
needsReview.ledger.targets.c1t1.completionEvidence = [{answer: 1, quote: '햇빛이 안 닿아서 땅이 덜 뜨거워요.'}];
adaptive.sessions.set(5, session(5, 1, {...needsReview, teacherGrade: null, reviewedAt: null}));
make({title: '물의 순환 문답', topic: '비가 내린 뒤 운동장의 물은 어디로 갈까요?', status: 'content_confirmed', materials: [{name: '수업 활동지', text: '증발, 응결, 강수'}],
    units: [{id: 'u1', kind: 'process', title: '증발', statement: '물은 데워지면 수증기가 되어 공기 중으로 간다.', core: true, public: false}]});

function window(target) {
    const now = Date.now();
    if (target?.opensAt && Date.parse(target.opensAt) > now) return 'upcoming';
    return target?.closesAt && Date.parse(target.closesAt) <= now ? 'closed' : 'open';
}
function release(s) {
    if (s.publishedAt) return s.reviewedAt && s.reviewedAt > s.publishedAt ? 'stale' : 'published';
    return s.teacherGrade ? 'saved' : s.grade ? 'proposed' : 'none';
}
function counts(a) {
    const rows = [...a.sessions.values()];
    return {students: rows.length, notStarted: rows.filter(s => s.status === 'assigned').length,
        active: rows.filter(s => ['active', 'pending', 'processing'].includes(s.status)).length,
        toGrade: rows.filter(s => s.status === 'graded' && !s.teacherGrade).length,
        toPublish: rows.filter(s => s.teacherGrade && (!s.publishedAt || s.reviewedAt > s.publishedAt)).length,
        published: rows.filter(s => s.publishedAt).length};
}
function detail(a) {
    const {sessions, ...rest} = a;
    return {...rest, figures: a.figures.map(({data, ...f}) => f), imageAi: true, counts: counts(a), needsRubric: false, aiAvailable: true, hasQuestions: a.rubric.every(c => c.coreQuestions?.length),
        targets: a.targets.map(t => ({...t, window: window(t), students: [...sessions.values()].filter(s => s.target === t.id).length}))};
}
function nextStep(a) {
    const c = counts(a);
    if (a.status !== 'deployed') return {draft: 'content', content_confirmed: 'goals', criteria_confirmed: 'design', design_approved: 'deploy'}[a.status];
    return c.toGrade ? 'grading' : c.active ? 'progress' : c.toPublish ? 'release' : 'progress';
}
function student(a, s) {
    const target = a.targets.find(t => t.id === s.target);
    const w = window(target);
    const departures = s.events.filter(e => ['hidden', 'blur', 'fullscreen_exit'].includes(e.event)).length;
    const pastes = s.events.filter(e => e.event === 'paste');
    const flags = [];
    const feedback = s.teacherGrade || s.grade;
    const hasFeedback = ['feedback', 'strengths', 'nextSteps', 'overall'].some(k => feedback?.[k])
        || (feedback?.items || []).some(i => ['strength', 'rethink', 'next'].some(k => i[k]));
    if (s.grade?.items.some(item => item.teacherReview) || s.ledger?.scoreReviewTargets) flags.push('grade_review');
    if (s.closedReason === 'deadline') flags.push('deadline');
    if (departures >= 3 || pastes.length) flags.push('signals');
    return {studentId: s.student, name: people[s.student][0], login: people[s.student][1], attempt: s.attempt, targetId: s.target, target: target?.label || '',
        status: s.status === 'assigned' && w === 'closed' ? 'missed' : s.status, window: w, turn: s.turn,
        answers: s.messages.filter(m => m.role === 'student').length, departures, pastes: pastes.length, pastedChars: pastes.reduce((n, e) => n + (e.detail || 0), 0),
        aiTotal: s.grade?.total ?? null, teacherTotal: s.teacherGrade?.total ?? null, max: (s.grade || s.teacherGrade)?.max ?? null, release: release(s),
        scoreApproved: Boolean(s.teacherGrade), feedbackApproved: Boolean(s.teacherGrade) && s.teacherGrade.feedbackApproved !== false,
        feedbackState: s.teacherGrade && s.teacherGrade.feedbackApproved !== false ? 'approved' : hasFeedback ? 'draft' : 'none',
        publishedFeedback: Boolean(s.publishedGrade) && s.publishedGrade.feedbackApproved !== false,
        closedReason: s.closedReason, needsFinalize: w === 'closed' && ['active', 'pending', 'processing'].includes(s.status), flags};
}
function fail(res, status, message) { send(res, status, JSON.stringify({code: 'essay_invalid', message}), 'application/json'); }
function send(res, status, body, type) { res.writeHead(status, {'Content-Type': type + '; charset=utf-8', 'Cache-Control': 'no-store'}); res.end(body); }
function json(res, value) { send(res, 200, JSON.stringify(value), 'application/json'); }

function teacherApi(res, method, parts, query, body) {
    if (parts[0] === 'contexts') return json(res, contexts.map(({learners, ...c}) => c));
    if (parts[0] === 'library') {
        if (parts[2] === 'remove') { library.splice(library.findIndex(i => i.id === Number(parts[1])), 1); return json(res, libraryList()); }
        if (method === 'POST') { const a = assessments.get(body.assignment); library.unshift({id: nextLibrary++, kind: body.kind, title: body.title, shared: body.shared, builtin: false, owner: true,
            summary: body.kind === 'content' ? '자료 ' + a.materials.length + '개 · 학습 내용 ' + a.units.length + '개' : a.rubric.length + '개 항목', payload: body.kind === 'content'
                ? {topic: a.topic, materials: a.materials, units: a.units} : {rubric: a.rubric.map(({coreQuestions, ...c}) => c)}}); return json(res, libraryList()); }
        return json(res, libraryList());
    }
    if (parts[0] === 'roster') return json(res, Object.entries(people).filter(([, [n, l]]) => n.includes(query.get('search')) || l.includes(query.get('search'))).map(([, [name, login]]) => ({name, login})));
    if (parts.length === 1 && method === 'GET') {
        const archived = query.get('archived') === '1';
        return json(res, [...assessments.values()].filter(a => a.archived === archived).reverse().map(a => ({id: a.id, title: a.title, status: a.status,
            archived: a.archived, targets: a.targets.map(t => t.label), counts: counts(a), nextStep: nextStep(a), updatedAt: a.updatedAt})));
    }
    if (parts.length === 1) {
        const item = body.library ? library.find(i => String(i.id) === String(body.library)) : null;
        return json(res, detail(make({title: body.title || item?.title || '새 평가', ...(item?.kind === 'content' ? item.payload : {}), persona: body.persona})));
    }
    const a = assessments.get(Number(parts[1]));
    if (!a) return fail(res, 404, '배정된 평가를 찾을 수 없습니다.');
    const action = parts[2];
    const save = (changes, minimum) => {
        if (a.status === 'deployed') return fail(res, 409, '배포한 평가는 고칠 수 없습니다. 복제해서 새 평가로 고쳐 주세요.');
        if (LEVEL[a.status] < LEVEL[minimum]) return fail(res, 409, '앞 단계를 먼저 확정해 주세요.');
        if (body.revision !== a.revision) return fail(res, 409, '다른 창에서 이 평가가 먼저 저장되었습니다.');
        Object.assign(a, changes, {revision: a.revision + 1, updatedAt: iso(0)});
        return json(res, detail(a));
    };
    if (action === 'detail') return json(res, detail(a));
    if (action === 'persona-preview') return json(res, {questions: displayedQuestions(a.persona, body.questions)});
    if (action === 'settings') { Object.assign(a.settings, body.settings); return json(res, detail(a)); }
    if (action === 'figures') {
        const list = () => a.figures.map(({data, ...f}) => f);
        if (!parts[3]) { const f = {id: nextFigure++, kind: body.kind, page: body.page, title: body.title, description: '', public: false, width: body.width, height: body.height, data: body.data};
            a.figures.push(f); return json(res, {id: f.id, figures: list()}); }
        const f = a.figures.find(x => x.id === Number(parts[3]));
        if (method === 'GET') return json(res, {id: f.id, title: f.title, dataUrl: f.data});
        if (parts[4] === 'remove') { a.figures.splice(a.figures.indexOf(f), 1); return json(res, {figures: list(), status: a.status}); }
        if (parts[4] === 'describe') return json(res, {title: f.page + '쪽 자료', description: '표에는 두 화분의 키가 날짜별로 정리되어 있다. 창가 화분은 7일 뒤 12cm, 옷장 화분은 3cm이다.',
            units: [{kind: 'example', title: f.page + '쪽 성장 비교', statement: '빛을 받은 화분이 더 많이 자란다.', core: true, public: false, checked: false, source: null, sourceMissing: false}]});
        if (body.public && !body.description) return fail(res, 400, '학생에게 보일 그림에는 AI가 읽을 설명이 필요합니다.');
        Object.assign(f, {title: body.title, description: body.description, public: body.public});
        if (a.status !== 'deployed') a.status = 'draft';
        return json(res, {figures: list(), status: a.status});
    }
    if (action === 'import') {
        const item = library.find(i => String(i.id) === String(body.library));
        if (item.kind === 'rubric') Object.assign(a, {rubric: item.payload.rubric.map(c => ({...c, max: Math.max(...c.levels.map(l => l.score))})), status: 'content_confirmed', revision: a.revision + 1});
        else Object.assign(a, item.payload, {revision: a.revision + 1});
        return json(res, detail(a));
    }
    if (action === 'ai' && parts[3] === 'units') return json(res, {units: [
        {kind: 'principle', title: '햇빛과 땅의 온도', statement: '햇빛을 받는 땅은 데워진다.', core: true, public: false, checked: false, source: {material: a.materials[0]?.name || '', quote: (a.materials[0]?.text || '').slice(0, 20)}, sourceMissing: false},
        {kind: 'concept', title: '확인이 필요한 내용', statement: '그늘은 언제나 10도 낮다.', core: false, public: false, checked: false, source: null, sourceMissing: true}]});
    if (action === 'ai' && parts[3] === 'rubric') return json(res, {rubric: [{label: '원리 설명', goal: '까닭을 원리로 설명한다.', units: a.units.slice(0, 1).map(u => u.id), max: 10, unobservedScore: 0,
        levels: [{score: 0, description: '근거가 없다.'}, {score: 5, description: '일부만 설명했다.'}, {score: 10, description: '원리로 설명했다.'}]}]});
    if (action === 'ai' && parts[3] === 'blueprint') return json(res, {blueprint: {criteria: a.rubric.map(c => ({targets: [{aim: 'explain', units: c.units || [], evidence: '자기 말로 설명'}, {aim: 'transfer', units: [], evidence: '다른 상황에 적용'}],
        openers: ['체육 시간이 끝나고 쉴 곳을 고른다면 어디를 고르겠어요?'], misconceptions: a.units.filter(u => u.kind === 'misconception').map(u => u.id)}))}});
    if (action === 'rehearse') {
        const asked = body.messages.filter(m => m.role === 'assistant').length;
        const ledger = {targets: {c1t1: {status: asked > 1 ? 'sufficient' : 'partial'}, c1t2: {status: 'open'}}, current: asked > 1 ? 'c1t2' : 'c1t1', units: asked ? {u1: {verdict: 'partial'}} : {}};
        if (asked >= 3) return json(res, {finish: true, ledger});
        const opener = body.mode === 'adaptive' ? body.blueprint?.criteria[0]?.openers[0] : body.questions?.[0]?.[0]?.question;
        const canonicalQuestion = [opener || '체육 시간이 끝나고 쉴 곳을 고른다면 어디를 고르겠어요?', '그곳이 더 시원한 까닭을 한 단계 더 설명해 줄래요?', '다른 장소라면 어떻게 될까요?'][asked];
        return json(res, {canonicalQuestion, question: displayedQuestions(a.persona, [canonicalQuestion])[0],
            basis: {kind: 'adaptive', action: ['open', 'deepen', 'next'][asked], criterion: a.rubric[0]?.label, target: 'c1t1', aim: ['explain', 'explain', 'transfer'][asked], units: ['u1']}, ledger});
    }
    if (action === 'analysis' || action === 'summary') {
        if (action === 'summary') a.summary = {lines: ['절반이 "데워진 땅이 공기를 데움"을 설명하지 못했습니다.', '그늘 실험을 다시 보여 주세요.'], at: iso(0), students: 2};
        const rows = [...a.sessions.values()].filter(s => s.status === 'graded');
        const confirmed = rows.filter(s => s.teacherGrade);
        const units = a.units.filter(u => !u.public).map(u => {
            const counts = {correct: 0, partial: 0, misconception: 0, out_of_scope: 0, none: 0};
            for (const s of confirmed) counts[s.ledger?.units?.[u.id]?.verdict || 'none']++;
            return {id: u.id, title: u.title, kind: u.kind, core: u.core, counts, pending: rows.filter(s => !s.teacherGrade && s.ledger?.units?.[u.id]).length};
        });
        return json(res, {students: {total: a.sessions.size, graded: rows.length, confirmed: confirmed.length}, units,
            misconceptions: [{id: 'u3', title: '그늘이 찬 기운을 낸다', students: confirmed.filter(s => s.ledger?.misconceptions?.u3).length, samples: ['그늘은 차가운 기운이 나와요']}],
            candidates: [{text: '바람이 그늘로 모인다', students: 2}], criteria: a.rubric.map(c => ({label: c.label, max: c.max, average: 7.5, distribution: c.levels.map(l => ({score: l.score, count: 1}))})),
            groups: [{label: '5학년 1반', students: confirmed.length, average: 7.5}], max: 10, reflections: rows.map(s => s.reflection).filter(Boolean), summary: a.summary});
    }
    if (action === 'content') {
        if (body.confirm && (!body.topic || (!body.materials.length && !body.units.length))) return fail(res, 400, '학생에게 보일 주제와 함께 학습 자료나 학습 내용을 하나 이상 넣은 뒤 확정해 주세요.');
        return save({title: body.title, topic: body.topic, persona: body.persona, materials: body.materials, units: body.units, outOfScope: body.outOfScope, helpEnabled: body.helpEnabled,
            status: body.confirm ? 'content_confirmed' : 'draft'}, 'draft');
    }
    if (action === 'criteria') {
        if (body.confirm && body.rubric.some(c => !c.goal)) return fail(res, 400, body.rubric.find(c => !c.goal).label + ' 항목의 학습 목표를 입력한 뒤 확정해 주세요.');
        const old = Object.fromEntries(a.rubric.map(c => [c.label, c.coreQuestions]));
        const next = body.rubric.map(c => ({...c, max: Math.max(...c.levels.map(l => l.score)), ...(old[c.label] ? {coreQuestions: old[c.label]} : {})}));
        return save({rubric: next, status: body.confirm ? 'criteria_confirmed' : 'content_confirmed'}, 'content_confirmed');
    }
    if (action === 'design') {
        if (body.approve && body.questions.some(list => !list.some(q => q.question))) return fail(res, 400, '항목마다 모든 학생에게 물을 질문을 하나 이상 입력해 주세요.');
        const next = a.rubric.map((c, i) => ({...c, coreQuestions: body.questions[i].filter(q => q.question || q.followUp)}));
        return save({rubric: next, limit: body.limit, durationMinutes: body.durationMinutes, status: body.approve ? 'design_approved' : 'criteria_confirmed'}, 'criteria_confirmed');
    }
    if (action === 'copy') {
        const copy = make({...JSON.parse(JSON.stringify({...a, sessions: undefined, targets: []})), id: undefined, title: a.title + ' 복사본',
            status: a.status === 'deployed' ? 'design_approved' : a.status, sessions: new Map(), targets: [], revision: 0, archived: false});
        copy.id = [...assessments.entries()].find(([, v]) => v === copy)[0];
        return json(res, detail(copy));
    }
    if (action === 'archive') { a.archived = body.archived; return json(res, detail(a)); }
    if (action === 'preview' || action === 'deploy') {
        const chosen = (body.targets || []).map(t => contexts.find(c => c.type === t.type && c.id === t.id));
        if (!chosen.length || chosen.some(c => c?.type !== 'group') || body.students?.length) return fail(res, 400, '담당 그룹을 선택해 주세요.');
        const all = new Set(chosen.flatMap(c => c.learners));
        const fresh = [...all].filter(id => !a.sessions.has(id));
        if (action === 'preview') return json(res, {total: all.size, new: fresh.length, already: all.size - fresh.length,
            targets: chosen.map(c => ({label: c.label, students: c.learners.length})), individuals: 0});
        if (body.closesAt && Date.parse(body.closesAt) <= Date.now()) return fail(res, 400, '마감 시각은 시작 시각과 현재 시각보다 뒤여야 합니다.');
        let id = Math.max(0, ...a.targets.map(t => t.id));
        for (const group of chosen) {
            const target = {id: ++id, type: group.type, contextId: group.id, label: group.label, opensAt: body.opensAt, closesAt: body.closesAt};
            a.targets.push(target);
            for (const learner of group.learners) if (!a.sessions.has(learner)) a.sessions.set(learner, session(learner, target.id));
        }
        a.status = 'deployed';
        return json(res, detail(a));
    }
    if (action === 'targets') {
        const target = a.targets.find(t => t.id === Number(parts[3]));
        if (body.close) target.closesAt = iso(-1000); else Object.assign(target, {opensAt: body.opensAt, closesAt: body.closesAt});
        return json(res, detail(a));
    }
    if (action === 'monitor') {
        const result = {assignment: detail(a), students: [...a.sessions.values()].map(s => student(a, s)), roster: 'current', checkedAt: iso(0)};
        const pick = Number(query.get('student'));
        if (pick && a.sessions.has(pick)) {
            const s = a.sessions.get(pick);
            result.detail = {status: s.status, turn: s.turn, messages: s.messages, grade: s.grade, studentId: pick, attempt: s.attempt,
                attempts: Array.from({length: s.attempt}, (_, i) => i + 1), help: [], teacherGrade: s.teacherGrade, publishedGrade: s.publishedGrade,
                publishedAt: s.publishedAt, reviewedAt: s.reviewedAt, closedReason: s.closedReason, latest: true, events: s.events, ledger: s.ledger || null, reflection: s.reflection || null,
                feedbackApproved: Boolean(s.teacherGrade) && s.teacherGrade.feedbackApproved !== false,
                feedbackDraft: Object.fromEntries(['feedback', 'strengths', 'nextSteps', 'overall'].map(key => [key, (s.teacherGrade || s.grade)?.[key] ?? '']))};
        }
        return json(res, result);
    }
    if (action === 'grades') {
        const s = a.sessions.get(body.student);
        const items = a.rubric.map((c, i) => ({label: c.label, score: body.items[i].score, max: c.max, reason: body.items[i].reason,
            evidence: s.grade?.items?.[i]?.evidence || '', observed: Boolean(s.grade)}));
        s.teacherGrade = {rubricVersion: 2, items, total: items.reduce((n, i) => n + i.score, 0), max: items.reduce((n, i) => n + i.max, 0), by: 'teacher',
            ...(body.summary || {}), feedbackApproved: body.approveFeedback !== false};
        s.reviewedAt = iso(0);
        if (s.status !== 'graded') Object.assign(s, {status: 'graded', closedReason: 'deadline'});
        return json(res, {saved: true, grade: s.teacherGrade});
    }
    if (action === 'confirm') {
        let confirmed = 0; const skipped = [];
        for (const id of body.students) {
            const s = a.sessions.get(id);
            if (release(s) !== 'proposed' || student(a, s).flags.length) { skipped.push(id); continue; }
            s.teacherGrade = {...s.grade, feedbackApproved: false}; s.reviewedAt = iso(0); confirmed++;
        }
        const results = body.students.map(id => ({studentId: id, result: skipped.includes(id) ? 'skipped' : 'done', reason: skipped.includes(id) ? '확인 필요' : ''}));
        return json(res, {confirmed, skipped, results});
    }
    if (action === 'feedback-approval') {
        const results = body.students.map(id => {
            const s = a.sessions.get(id);
            if (!s?.teacherGrade) return {studentId: id, result: 'skipped', reason: '점수 미승인'};
            if (s.teacherGrade.feedbackApproved !== false) return {studentId: id, result: 'skipped', reason: '이미 피드백 승인됨'};
            s.teacherGrade = {...s.teacherGrade, feedbackApproved: true}; s.reviewedAt = iso(2000);
            return {studentId: id, result: 'done', reason: ''};
        });
        return json(res, {approved: results.filter(r => r.result === 'done').length, results});
    }
    if (action === 'report-sheets') {
        const wanted = query.get('students') ? query.get('students').split(',').map(Number) : null;
        const sheets = [...a.sessions.values()].filter(s => wanted ? wanted.includes(s.student) : (s.grade || s.teacherGrade || s.status === 'graded')).map(s => {
            const g = s.teacherGrade || s.grade, row = student(a, s);
            const join = key => (g?.items || []).filter(i => i[key]).map(i => i.label + ': ' + i[key]).join(String.fromCharCode(10));
            return {studentId: s.student, name: row.name, target: row.target, attempt: s.attempt, status: row.status, total: g?.total ?? null, max: g?.max ?? null,
                items: (g?.items || []).map(i => ({label: i.label, score: i.score, max: i.max})),
                summary: {feedback: g?.feedback ?? join('rethink'), strengths: g?.strengths ?? join('strength'), nextSteps: g?.nextSteps ?? join('next'), overall: g?.overall ?? ''},
                scoreApproved: row.scoreApproved, feedbackApproved: row.feedbackApproved, release: row.release, publishedFeedback: row.publishedFeedback};
        });
        return json(res, {title: a.title, sheets});
    }
    if (action === 'publish') {
        let published = 0;
        for (const id of body.students) {
            const s = a.sessions.get(id);
            if (s.teacherGrade) { s.publishedGrade = s.teacherGrade; s.publishedAt = iso(3000); published++; }
        }
        const results = body.students.map(id => a.sessions.get(id)?.teacherGrade ? {studentId: id, result: 'done', reason: '', feedback: a.sessions.get(id).teacherGrade.feedbackApproved !== false}
            : {studentId: id, result: 'skipped', reason: '점수 미승인'});
        return json(res, {published, results});
    }
    if (action === 'finalize') {
        const results = body.students.slice(0, 5).map(id => {
            const s = a.sessions.get(id);
            Object.assign(s, {status: 'graded', grade: {...aiGrade, items: aiGrade.items.map(i => ({...i, score: 5, observed: true}) ), total: 5}, closedReason: 'deadline'});
            return {studentId: id, result: 'graded'};
        });
        return json(res, {results, remaining: body.students.slice(5)});
    }
    if (action === 'retake') {
        const s = a.sessions.get(body.student);
        const target = {id: Math.max(...a.targets.map(t => t.id)) + 1, type: 'individual', contextId: '', label: '재응시', opensAt: null, closesAt: body.closesAt};
        a.targets.push(target);
        a.sessions.set(body.student, session(body.student, target.id, {attempt: s.attempt + 1}));
        return json(res, {attempt: s.attempt + 1});
    }
    if (action === 'scores') return json(res, {filename: a.title + '_점수.csv', content: '"이름","아이디"\r\n'});
    return fail(res, 404, '없는 경로');
}

function studentApi(res, method, parts, body, me) {
    if (parts.length === 1) {
        return json(res, [...assessments.values()].filter(a => a.status === 'deployed' && a.sessions.has(me)).map(a => {
            const s = a.sessions.get(me);
            const target = a.targets.find(t => t.id === s.target);
            return {id: a.id, title: a.title, topic: a.topic, rubric: a.rubric.map(c => ({label: c.label, max: c.max})), limit: a.limit, helpEnabled: a.helpEnabled,
                status: s.status, turn: s.turn, attempt: s.attempt, published: Boolean(s.publishedAt), window: window(target), closesAt: target?.closesAt || null,
                closedReason: s.closedReason, needsRubric: false, needsCoreQuestions: false};
        }));
    }
    const a = assessments.get(Number(parts[1]));
    const s = a?.sessions.get(me);
    if (!s) return fail(res, 404, '배정된 평가를 찾을 수 없습니다.');
    const target = a.targets.find(t => t.id === s.target);
    const state = () => ({status: s.status, turn: s.turn, messages: s.messages.map(({basis, ...m}) => m), grade: s.publishedGrade, help: [], helpEnabled: a.helpEnabled,
        canTestWindowed: true, window: window(target), opensAt: target?.opensAt || null, closesAt: target?.closesAt || null, attempt: s.attempt,
        closedReason: s.closedReason, needsCoreQuestions: false, needsRubric: false, rephrases: s.rephrases || {}, practice: a.settings.practice,
        reflectionEnabled: a.settings.reflection, reflection: s.reflection || null, reveal: a.settings.revealAfterClose ? a.units.filter(u => u.core).map(u => ({title: u.title, statement: u.statement})) : []});
    if (parts[2] === 'session') return json(res, state());
    if (parts[2] === 'rephrase') { s.rephrases = {...(s.rephrases || {}), [s.turn]: '쉬는 곳을 하나 고르면 어디인가요?'}; return json(res, state()); }
    if (parts[2] === 'reflection') { s.reflection = body.text; return json(res, state()); }
    if (parts[2] === 'events') { s.events.push({event: body.event, detail: body.detail ?? null, turn: s.turn, at: iso(0), occurredAt: body.occurredAt}); return json(res, {recorded: true}); }
    if (parts[2] === 'advance') {
        if (window(target) === 'closed') return fail(res, 409, '마감된 평가입니다. 마감 전까지 나눈 대화로 채점합니다.');
        if (body.answer) s.messages.push({role: 'student', text: body.answer, at: iso(0)});
        const questions = a.rubric.flatMap(c => c.coreQuestions.flatMap(q => [q.question, q.followUp].filter(Boolean)));
        if (s.turn >= Math.min(a.limit, questions.length)) Object.assign(s, {status: 'graded', grade: aiGrade});
        else { s.messages.push({role: 'assistant', text: questions[s.turn], at: iso(0)}); s.turn++; s.status = 'active'; }
        return json(res, state());
    }
    return fail(res, 404, '없는 경로');
}

function page(teacher, platformScript = false) {
    const config = JSON.stringify({api: '/api/', nonce: 'test', userId: teacher ? 1 : 2, teacher, student: !teacher}).replace(/"/g, '&quot;');
    return `<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>논술 문답 평가</title><link rel="icon" href="/resources/ui/icons/favicon.svg"><link rel="stylesheet" href="/resources/ui/css/oj-ui-system.css"><link rel="stylesheet" href="/assets/app.css">
<style>body{margin:0;background:var(--ojp-surface,#fff)}</style></head><body class="ojp-app">
<div class="ojei" data-ojei data-config="${config}"><p role="status">평가를 불러오는 중입니다.</p></div>
${platformScript ? '<script src="/resources/ui/js/oj-ui.js"></script>' : ''}<script src="/assets/teacher.js"></script><script src="/assets/app.js"></script></body></html>`;
}

http.createServer((req, res) => {
    const url = new URL(req.url, 'http://localhost');
    const p = url.pathname;
    if (p.startsWith('/resources/')) {
        const resources = path.resolve(platform, 'resources');
        const file = path.resolve(platform, '.' + decodeURIComponent(p));
        if (!file.startsWith(resources + path.sep) || !fs.existsSync(file) || !fs.statSync(file).isFile()) return send(res,404,'','text/plain');
        const type = {'.css':'text/css','.js':'application/javascript','.woff2':'font/woff2','.ttf':'font/ttf','.svg':'image/svg+xml'}[path.extname(file)] || 'application/octet-stream';
        return send(res,200,fs.readFileSync(file),type);
    }
    if (p === '/' || p === '/teacher') return send(res, 200, page(true, url.searchParams.get('ojp') === '1'), 'text/html');
    if (p === '/platform.js') {
        // Optional: the platform UI script (OJP.confirm, OJP.printReports) for D-016 checks.
        const file = path.join(platform, 'resources/ui/js/oj-ui.js');
        return send(res, 200, fs.existsSync(file) ? fs.readFileSync(file) : '', 'application/javascript');
    }
    if (p === '/student') return send(res, 200, page(false, url.searchParams.get('ojp') === '1'), 'text/html');
    if (p === '/sample-ko.pdf' || p === '/sample-image.pdf') {
        const file = path.resolve(root, '../oj-ai-dashboard/tests/artifacts', p === '/sample-ko.pdf' ? 'submission-pdf-s01-g/teacher-submission-ko.pdf' : 'teacher-submission-image.pdf');
        return send(res, 200, fs.readFileSync(file), 'application/pdf');
    }
    if (p === '/platform.css') {
        const file = path.join(platform, 'resources/ui/css/oj-ui-system.css');
        return send(res, 200, fs.existsSync(file) ? fs.readFileSync(file) : '', 'text/css');
    }
    if (p.startsWith('/assets/')) {
        const file = path.join(root, 'assets', path.basename(p));
        if (fs.existsSync(file)) return send(res, 200, fs.readFileSync(file), p.endsWith('.css') ? 'text/css' : 'application/javascript');
        const nested = path.join(root, 'assets', ...p.slice('/assets/'.length).split('/').filter(x => x && x !== '..'));
        if (nested.startsWith(path.join(root, 'assets')) && fs.existsSync(nested) && fs.statSync(nested).isFile()) {
            const type = nested.endsWith('.js') || nested.endsWith('.mjs') ? 'application/javascript' : nested.endsWith('.wasm') ? 'application/wasm' : 'application/octet-stream';
            return send(res, 200, fs.readFileSync(nested), type);
        }
        return send(res, 404, '', 'text/plain');
    }
    if (p.startsWith('/api/')) {
        let raw = '';
        req.on('data', chunk => { raw += chunk; });
        req.on('end', () => {
            const body = raw ? JSON.parse(raw) : {};
            const parts = p.slice(5).split('/').filter(Boolean);
            const teacherCall = req.headers.referer?.includes('/student') !== true;
            try {
                if (teacherCall) teacherApi(res, req.method, parts, url.searchParams, body);
                else studentApi(res, req.method, parts, body, 2);
            } catch (error) { fail(res, 500, String(error)); }
        });
        return;
    }
    send(res, 404, '', 'text/plain');
}).listen(port, function () { console.log('essay workflow fixture on http://localhost:' + this.address().port); });
