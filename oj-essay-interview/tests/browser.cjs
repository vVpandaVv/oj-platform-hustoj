const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {spawn} = require('node:child_process');
const {createInterface} = require('node:readline');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');

const assets = path.join(__dirname, '..', 'assets');
const examples = {
    concept: {
        topic: '친구가 함께 나온 사진을 반 단체 채팅방에 올리려고 해요.',
        label: '사진 촬영과 공유 동의',
        passages: ['사진 촬영 동의와 사진 공유 동의는 별개이다.', '사진을 보내기 전에 대상과 목적에 대한 당사자의 뜻을 확인한다.'],
        levels: [
            '촬영과 공유 동의를 구분하고, 공유 대상을 바꿀 때 확인해야 하는 이유를 설명했다.',
            '촬영과 공유 동의를 구분했다.',
            '사진 촬영과 공유에 대한 동의를 구분하는 답변 근거가 없다.',
        ],
        questions: [
            '친구가 사진을 찍어도 된다고 했어요. 그 말로 어디까지 허락받았다고 볼 수 있나요?',
            '친구가 괜찮다고 한 일이 정확히 무엇이었나요?',
            '친구가 반 채팅방에는 보내도 된다고 했어요. 학교 게시판에 올리는 일은 어떻게 판단하겠어요?',
        ],
        answers: [
            '괜찮다고 했으니까 그냥 올려도 될 것 같아요.',
            '찍는 거요. 보내도 된다는 건 아직 안 물어봤어요.',
            '게시판도 같은 학교인데… 거기까지는 잘 모르겠어요.',
        ],
        score: 8,
    },
    application: {
        topic: '급식 줄이 길어지는 이유를 알아보고 줄을 줄일 방법을 정해 보세요.',
        label: '문제 정의와 해결 결과 확인',
        passages: ['문제를 구체화할 때 현재 상태와 바라는 상태를 비교한다.', '해결 전후에 같은 기준으로 관찰하여 해결 결과를 평가한다.'],
        levels: [
            '확인할 문제를 관찰 가능하게 정하고 해결 결과를 비교할 방법을 제시했다.',
            '확인할 문제를 관찰 가능하게 정했다.',
            '관찰할 대상과 해결 결과를 확인하는 방법을 제시한 답변 근거가 없다.',
        ],
        questions: [
            '급식 줄에서 어떤 문제를 먼저 확인할지 정해 볼까요?',
            '내일 급식실에서 무엇을 살펴보면 그 문제를 확인할 수 있을까요?',
            '줄 서는 방식을 바꿨어요. 효과가 있었는지 어떻게 확인하겠어요?',
        ],
        answers: [
            '그냥 빨리 먹었으면 좋겠어요.',
            '우리 반이 줄에 선 뒤에 음식을 받을 때까지 얼마나 기다리는지 볼래요.',
            '우리 반이 같은 시간에 가서 줄 서는 방식을 바꾸기 전이랑 바꾼 뒤에 기다린 시간을 비교할래요.',
        ],
        score: 10,
    },
};
const exampleName = process.argv[2] || 'concept';
const example = examples[exampleName];
assert.ok(example, 'Choose concept or application');
const {questions, answers, score, label, topic, levels, passages} = example;
const material = passages.join('\n');
const title = '문답 실습 · ' + label;
const btn = (page, name) => page.getByRole('button', {name, exact:true});
// D-015 S1: learner task cards. Show every card (전체), then use the card's single action link.
const START = '시작하기|이어서 하기';
async function openTask(page, action, scope = page) {
    await page.getByRole('button', {name:/^전체 \d+$/}).click();
    await scope.getByRole('link', {name:new RegExp('· (' + action + ')$')}).click();
}
let advances = 0, rejectOnce = true, helpFailsOnce = true, eventsOffline = false;
let heldAnswer, session, failedHelpId;
const recordedEvents = [];

function database() {
    const child = spawn(process.env.PHP_BINARY || 'php', ['-d','extension=pdo_sqlite',path.join(__dirname,'browser-workflow.php')], {
        stdio:['pipe','pipe','inherit'],windowsHide:true,
    });
    const pending = [];
    child.stdin.write(JSON.stringify(example) + '\n');
    const lines = createInterface({input:child.stdout});
    lines.on('line', line => {
        const reply = pending.shift();
        try { reply.resolve(JSON.parse(line)); } catch (err) { reply.reject(err); }
    });
    let stopped;
    const stop = err => { stopped = err; for (const p of pending.splice(0)) p.reject(err); };
    child.on('error', stop);
    child.on('exit', code => stop(new Error('PHP fixture stopped: ' + code)));
    return {
        call(request) {
            if (stopped) return Promise.reject(stopped);
            return new Promise((resolve,reject) => { pending.push({resolve,reject}); child.stdin.write(JSON.stringify(request) + '\n'); });
        },
        close() { child.stdin.end(); },
    };
}
function fixture(db) {
    return async route => {
        const req = route.request(), url = new URL(req.url());
        if (url.pathname.startsWith('/resources/')) {
            const file=path.resolve(__dirname,'../../oj-integration-rebuild/oj-platform','.'+decodeURIComponent(url.pathname));
            if (!file.startsWith(path.resolve(__dirname,'../../oj-integration-rebuild/oj-platform')+path.sep)||!fs.existsSync(file)) return route.fulfill({status:404,body:''});
            return route.fulfill({path:file,contentType:file.endsWith('.css')?'text/css':file.endsWith('.woff2')?'font/woff2':'application/octet-stream'});
        }
        if (['/teacher.js','/app.js','/app.css'].includes(url.pathname)) {
            return route.fulfill({contentType:url.pathname.endsWith('.js') ? 'text/javascript' : 'text/css',
                body:fs.readFileSync(path.join(assets,url.pathname.slice(1)))});
        }
        const restPath = url.searchParams.get('rest_route') || url.pathname;
        if (!restPath.startsWith('/api/')) {
            const teacher = url.pathname === '/teacher', self = url.pathname === '/self';
            const config = JSON.stringify({api:teacher ? '/api/' : '/?rest_route=/api/',nonce:'test',teacher,student:!teacher,userId:teacher || self ? 1 : 3});
            return route.fulfill({headers:['/embedded','/self'].includes(url.pathname) ? {'Permissions-Policy':'fullscreen=()'} : {},
                contentType:'text/html; charset=utf-8',body:'<!doctype html><html lang="ko"><meta name="viewport" content="width=device-width,initial-scale=1">'
                    + '<link rel="stylesheet" href="/resources/ui/css/oj-ui-system.css"><link rel="stylesheet" href="/app.css"><body class="ojp-app"><div class="ojei" data-ojei data-config=\'' + config + '\'></div>'
                    + (teacher ? '<script src="/teacher.js"></script>' : '') + '<script src="/app.js"></script></html>'});
        }
        assert.equal(req.headers()['x-wp-nonce'],'test');
        const actor = ['/teacher','/self'].includes(new URL(req.frame().url()).pathname) ? 1 : 3;
        const body = req.postDataJSON() || {};
        const fail = message => route.fulfill({status:503,json:{message}});
        if (restPath.endsWith('/advance')) {
            advances++;
            if (body.answer && rejectOnce) { rejectOnce = false; return fail('일시적인 연결 오류'); }
            if (heldAnswer) await heldAnswer;
        }
        if (eventsOffline && restPath.endsWith('/events')) return fail('기록 전송 지연');
        if (restPath.endsWith('/help') && helpFailsOnce) {
            helpFailsOnce = false; failedHelpId = body.requestId; return fail('도움 응답 일시 지연');
        }
        const result = await db.call({actor,method:req.method(),path:restPath.slice(4),query:Object.fromEntries(url.searchParams),body});
        if (result.status >= 400) console.error(req.method(),restPath,result.body);
        if (restPath.endsWith('/events') && result.body.recorded) recordedEvents.push(body);
        if (result.status === 200 && /\/(advance|help|session)$/.test(restPath)) session = result.body;
        if (restPath.endsWith('/help') && result.status === 200) {
            if (failedHelpId) { assert.equal(body.requestId,failedHelpId); failedHelpId = null; }
            // A lost acknowledgement after commit is recovered by rereading the stored reply.
            if (body.question.includes('정답')) return fail('저장 응답 유실');
        }
        return route.fulfill({status:result.status,json:result.body});
    };
}
async function noOverflow(page) {
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
    assert.ok(await page.locator('.ojei').evaluate(root => root.scrollWidth <= root.clientWidth + 1));
}
async function reviewPane(page,name) {
    const switcher=page.getByRole('group',{name:'채점 영역',exact:true});
    if(await switcher.isVisible())await switcher.getByRole('button',{name,exact:true}).click();
}
async function shot(page, name, region = page) {
    await noOverflow(page);
    if (process.env.ESSAY_SCREENSHOTS) await region.screenshot({path:path.join(process.env.ESSAY_SCREENSHOTS, name + '.png')});
    if (name === 'student-chat' && process.env.ESSAY_EXAMPLES) {
        await region.screenshot({path:path.join(process.env.ESSAY_EXAMPLES, exampleName + '.png')});
    }
}
async function archiveWorkflow(teacher, student, db) {
    const seeded = await db.call({path:'/fixture/archive',actor:1,body:{}});
    assert.equal(seeded.status,200);
    const id = seeded.body.id;
    const caption = '지난 학기 정보 평가';
    const row = teacher.locator('.ojei-row').filter({has:teacher.getByRole('link',{name:caption,exact:true})});
    await teacher.goto('http://essay.test/teacher');
    await btn(row,'평가 보관').click();
    await teacher.getByRole('status').filter({hasText:'보관했습니다'}).waitFor();
    assert.equal(await row.count(),0);
    await btn(teacher,'보관된 평가').click();
    await row.getByRole('link',{name:caption,exact:true}).waitFor();
    await teacher.reload();
    await row.getByRole('link',{name:caption,exact:true}).waitFor();
    assert.equal(await btn(teacher,'보관된 평가').getAttribute('aria-pressed'),'true');
    await shot(teacher,'archived-list-desktop-light');
    await row.getByRole('link',{name:caption,exact:true}).click();
    await teacher.getByRole('heading',{name:caption}).waitFor();
    assert.equal(Number(new URL(teacher.url()).searchParams.get('assignment_id')),id);
    await teacher.getByRole('heading',{name:'활동 개요'}).waitFor();
    await teacher.locator('[data-step="submissions"]').click();
    await teacher.getByRole('button',{name:/· 문답 원문$/}).click();
    const history = teacher.locator('.ojei-original:not([hidden])');
    await history.getByText(answers[2],{exact:true}).waitFor();
    await teacher.getByRole('button',{name:/· 문답 원문$/}).click();
    await teacher.locator('[data-step="deploy"]').click();
    assert.ok(await btn(teacher,'추가 배포').isDisabled());
    await teacher.getByRole('link',{name:/평가 목록/}).click();
    await row.getByRole('link',{name:caption,exact:true}).waitFor();
    assert.equal(await btn(teacher,'보관된 평가').getAttribute('aria-pressed'),'true');

    await student.goto('http://essay.test/student');
    await openTask(student,'내 결과 보기');
    await student.getByRole('heading',{name:'내 결과'}).waitFor();
    assert.equal(session.grade.total,score);
    await student.getByText('전체 문답 기록',{exact:true}).click();
    assert.ok(await student.locator('details[open]').getByText(answers[0],{exact:true}).isVisible());
    await teacher.setViewportSize({width:360,height:740});
    await teacher.emulateMedia({colorScheme:'dark'});
    await shot(teacher,'archived-list-mobile-dark');
    await btn(row,'복원').click();
    await teacher.getByRole('status').filter({hasText:'복원했습니다'}).waitFor();
    assert.equal(await row.count(),0);
    await btn(teacher,'현재 평가').click();
    await row.getByRole('link',{name:caption,exact:true}).click();
    await teacher.locator('[data-step="deploy"]').click();
    assert.ok(await btn(teacher,'추가 배포').isEnabled());
    await teacher.getByText('평가 옵션',{exact:true}).click();
    await btn(teacher,'평가 보관').click();
    await btn(teacher,'복원').waitFor();
    assert.ok(await btn(teacher,'추가 배포').isDisabled());
    await btn(teacher,'복원').click();
    await btn(teacher,'평가 보관').waitFor();
    assert.ok(await btn(teacher,'추가 배포').isEnabled());
    console.log('PASS archived legacy assessment: list/detail archive and restore, refresh, return, previously published grade and transcript, desktop/mobile overflow (PHP/SQLite).');
}
async function main() {
    const browser = await chromium.launch({headless: true, executablePath: process.env.CHROMIUM_PATH || undefined});
    const db = database();
    try {
        const context = await browser.newContext({viewport:{width:960,height:890}, colorScheme:'light',locale:'ko-KR',timezoneId:'Asia/Seoul'});
        context.setDefaultTimeout(Number(process.env.OJEI_BROWSER_TIMEOUT_MS) || 9000);
        await context.route('**/*',fixture(db));
        const teacher = await context.newPage(), student = await context.newPage();
        const errors = [];
        for (const page of [teacher,student]) page.on('pageerror', error => errors.push(error.message));
        teacher.on('dialog', dialog => dialog.accept());
        if (process.argv.includes('--archive')) {
            await archiveWorkflow(teacher, student, db);
            assert.deepEqual(errors,[]);
            return;
        }
        await teacher.goto('http://essay.test/teacher');
        await btn(teacher,'새 평가').click();
        const dialog = teacher.getByRole('dialog');
        await dialog.getByLabel('평가 이름').fill(title);
        await btn(dialog,'만들기').click();
        await teacher.getByLabel('학생에게 보일 주제').fill(topic);
        await teacher.getByLabel('파일에서 자료 추가').setInputFiles({name:'학습자료.txt',mimeType:'text/plain',buffer:Buffer.from(material)});
        const materialText = teacher.getByLabel('내용',{exact:true});
        assert.equal(await materialText.inputValue(),material);
        await btn(teacher,'학습 내용 추가').click();
        await teacher.locator('.ojei-unit select').selectOption('term');
        await teacher.getByPlaceholder('짧은 제목').fill('과정');
        await teacher.getByLabel('학생 도움말로 공개').check();
        await teacher.getByLabel('학생에게 보일 설명').fill('어떤 일이 일어나는 순서를 말해요.');
        await teacher.getByLabel(/학생 도움 질문 허용/).check();
        await btn(teacher,'학습 내용 확정 · 목표로').click();
        await teacher.getByLabel('평가 항목 1 (학생에게 공개)',{exact:true}).fill(label);
        await teacher.getByLabel('평가 방법').fill('학생이 근거를 들어 자기 판단을 설명한다.');
        for (const [i,points] of [10,8,2].entries()) {
            await teacher.getByLabel('점수',{exact:true}).nth(i).fill(String(points));
            await teacher.getByLabel('수행 기준',{exact:true}).nth(i).fill(levels[i]);
        }
        await teacher.getByLabel('답변 근거가 없을 때의 점수').selectOption('2');
        await btn(teacher,'기준 확정 · 문답 설계로').click();
        await teacher.getByRole('heading',{name:'문답 설계',exact:true}).waitFor();
        assert.equal(await teacher.locator('nav[data-ojp-teacher-phases="v1"] [aria-current="step"]').innerText(),'활동 설계');
        const core = teacher.getByLabel('공통 질문',{exact:true});
        await core.first().fill(questions[0]);
        await teacher.getByLabel('보충 질문',{exact:true}).first().fill(questions[1]);
        await btn(teacher,'질문 추가').first().click();
        await core.nth(1).fill(questions[2]);
        await teacher.getByLabel('최대 질문 수 (2~32)').fill('3');
        await shot(teacher,'teacher-create');
        await btn(teacher,'저장 후 검토').click();
        await btn(teacher,'검토 확정 · 배포로').click();
        await btn(teacher,'새 배포').click();
        await dialog.getByLabel('동아리').check();
        await btn(dialog,'다음').click();
        await btn(dialog,'2명에게 배포').click();
        const roster = teacher.locator('.ojei-content');
        await roster.getByRole('button',{name:'다라 · 문답 원문'}).waitFor();
        const assignmentId = Number(new URL(teacher.url()).searchParams.get('assignment_id'));
        assert.ok(assignmentId > 0);
        await teacher.reload();
        await roster.getByRole('button',{name:'다라 · 문답 원문'}).waitFor();
        assert.equal(new URL(teacher.url()).searchParams.get('step'),'submissions');
        await student.goto('http://essay.test/student?assignment_id=' + assignmentId);
        assert.equal(await student.locator('[data-ojp-teacher-workspace]').count(),0);
        await student.bringToFront();
        await student.getByRole('button', {name:'전체화면으로 시작'}).waitFor();
        assert.equal(advances,0,'a workspace link opens the assigned interview without starting the clock');
        await student.getByRole('link', {name:'평가 목록'}).click();
        assert.equal(new URL(student.url()).searchParams.has('assignment_id'),false);
        await openTask(student, START);
        const begin = student.getByRole('button', {name:'전체화면으로 시작'});
        await begin.waitFor(); assert.equal(advances,0);
        for (const prompt of questions) assert.equal(await student.getByText(prompt,{exact:true}).count(),0);
        assert.equal(await student.getByRole('button',{name:'현재 창에서 교사 테스트'}).count(),0);
        await begin.click();
        const answer = student.getByLabel('나의 답변');
        const log = student.getByRole('log', {name:'평가 대화'});
        const send = student.getByRole('button',{name:'보내기',exact:true});
        await log.getByText(questions[0],{exact:true}).waitFor();
        await answer.fill('그늘');
        await answer.dispatchEvent('compositionstart');
        await answer.dispatchEvent('keydown',{key:'Enter',code:'Enter',isComposing:true,keyCode:229});
        await answer.dispatchEvent('compositionend');
        await answer.press('Shift+Enter');
        assert.equal(await answer.inputValue(),'그늘\n');
        assert.equal(advances,1);
        await answer.fill(answers[0]);
        await answer.press('Enter');
        await student.getByRole('status').filter({hasText:'일시적인 연결 오류'}).waitFor();
        assert.equal(await answer.inputValue(),answers[0]);
        assert.equal(session.messages.length,1);

        let acceptAnswer;
        heldAnswer = new Promise(resolve => { acceptAnswer = resolve; });
        await send.click();
        try {
            await log.locator('[data-kind="answer"]').getByText(answers[0], {exact:true}).waitFor();
            await log.locator('[data-kind="thinking"]').waitFor();
            assert.ok(await send.isDisabled());
            assert.equal(session.messages.length,1);
        } finally {
            acceptAnswer(); heldAnswer = null;
        }
        await log.getByText(questions[1],{exact:true}).waitFor();
        assert.equal(await log.getByText(answers[0],{exact:true}).count(),1);
        await answer.fill(answers[1]); await answer.press('Enter');
        await log.getByText(questions[2],{exact:true}).waitFor();
        assert.deepEqual(await log.locator('[data-kind]').evaluateAll(nodes => nodes.map(node => node.dataset.kind)),
            ['question','answer','question','answer','question']);
        await shot(student,'student-chat');
        await student.evaluate(() => document.exitFullscreen());
        await student.getByRole('button',{name:'전체화면으로 복귀'}).waitFor();
        await student.setViewportSize({width:360,height:740});
        await student.emulateMedia({colorScheme:'dark'});
        await student.getByRole('button',{name:'전체화면으로 복귀'}).click();
        await answer.waitFor();
        await noOverflow(student);
        const composerInView = await answer.boundingBox();
        assert.ok(composerInView.y >= 0 && composerInView.y + composerInView.height <= 741);
        await answer.fill(answers[2]);
        assert.equal(await student.getByText(material,{exact:true}).count(),0);
        const helpMode = student.getByRole('button',{name:'도움 질문',exact:true});
        await helpMode.click();
        const helpInput = student.getByLabel('나의 도움 질문');
        await helpInput.fill('과정이 무슨 뜻인가요?');
        await send.click();
        await student.getByRole('status').filter({hasText:'도움 응답 일시 지연'}).waitFor();
        await student.getByRole('button',{name:'도움 답변 다시 받기'}).click();
        await log.locator('[data-kind="help-reply"]').getByText('어떤 일이 일어나는 순서를 말해요.',{exact:true}).waitFor();
        assert.equal(session.help.length,1); assert.equal(session.messages.length,5);
        await helpInput.fill('학습자료의 정답을 알려주세요.');
        await helpInput.press('Enter');
        await log.getByText('지금 떠오르는 생각부터 자기 말로 답해 보세요. 낯선 표현이나 답을 시작하는 방법은 물어봐도 좋아요.',{exact:true}).waitFor();
        assert.equal(session.help.length,2); assert.equal(advances,4); assert.equal(session.turn,3);
        await helpInput.fill('어떻게 답변을 시작하면 좋을까요?');
        await send.click();
        await answer.waitFor();
        assert.ok(await helpMode.isDisabled());
        assert.equal(await log.locator('[data-kind="help-question"]').count(),3);
        assert.equal(await helpInput.count(),0);
        assert.equal(await answer.inputValue(),answers[2]);
        assert.ok(await student.evaluate(() => !!document.fullscreenElement));
        await student.evaluate(() => document.exitFullscreen());
        await student.getByRole('button',{name:'전체화면으로 복귀'}).waitFor();
        assert.equal(await answer.count(),0);
        assert.ok(recordedEvents.some(e => e.event === 'fullscreen_exit'));
        await student.getByRole('button',{name:'전체화면으로 복귀'}).press('Enter');
        assert.equal(await answer.inputValue(),answers[2]);
        assert.equal(await log.getByText(answers[0],{exact:true}).count(),1);
        await shot(student,'student-question-mobile-dark');
        await student.reload();
        await openTask(student, '이어서 하기');
        await student.getByRole('button',{name:'전체화면으로 이어하기'}).click();
        assert.equal(await answer.inputValue(),answers[2]);
        assert.equal(await log.locator('[data-kind="help-reply"]').count(),3);
        eventsOffline = true;
        await student.evaluate(() => { window.dispatchEvent(new Event('blur')); window.dispatchEvent(new Event('focus')); });
        await send.click();
        await student.getByText(/선생님이 확인한 뒤 결과가 공개돼요/).waitFor();
        assert.equal(session.grade,null);
        eventsOffline = false;
        const drained = student.waitForResponse(res => new URL(res.url()).searchParams.get('rest_route')?.endsWith('/events') && res.ok());
        await student.evaluate(() => window.dispatchEvent(new Event('online')));
        await drained;
        assert.equal(advances,5);
        await teacher.locator('[data-step="grading"]').click();
        assert.equal(await teacher.locator('.ojp-assessment-steps [aria-current="step"]').getAttribute('data-step'),'grading');
        const side = teacher.locator('.ojei-grade-side');
        await reviewPane(teacher,'루브릭');
        await side.getByText(levels[score === 8 ? 1 : 0],{exact:true}).waitFor();
        assert.ok(await side.getByRole('radio',{name:String(score),exact:true}).getAttribute('aria-checked') === 'true');
        await reviewPane(teacher,'제출·근거');
        await teacher.locator('.ojei-transcript').first().getByText(answers[2],{exact:true}).waitFor();
        await teacher.getByText(/채점 후 수신/).first().waitFor();
        await teacher.getByText(/학습자료의 정답을 알려주세요/).first().waitFor();
        const question = teacher.locator('.ojei-transcript').first().locator('li').filter({hasText:questions[1]});
        await question.getByText('출제 근거',{exact:true}).click();
        await shot(teacher,'teacher-question-basis',question);
        await reviewPane(teacher,'루브릭');
        await btn(side,'점수 승인').click();
        await teacher.getByRole('status').filter({hasText:'비공개로 저장했습니다'}).waitFor();
        await student.reload(); await openTask(student,'열기');
        await student.getByText(/선생님이 확인한 뒤 결과가 공개돼요/).waitFor();
        assert.equal(await student.getByRole('heading',{name:'내 결과'}).count(),0);
        await shot(teacher,'teacher-monitor');
        await teacher.locator('[data-step="report"]').click();
        await teacher.locator('[data-legacy-report] > summary').click();
        const feedbackSection = teacher.locator('.ojei-report-section').filter({has: teacher.getByRole('heading',{name:'피드백',exact:true})});
        await feedbackSection.getByText('기준별 피드백 (학생 결과의 기준 아래에 보임)',{exact:true}).click();
        await feedbackSection.getByLabel('잘 설명한 점',{exact:true}).fill('학생이 직접 근거를 비교했어요.');
        await btn(feedbackSection,'피드백 승인').click();
        await teacher.locator('.ojei-notice').getByText(/피드백을 승인했습니다/).waitFor();
        await btn(teacher,'배포 보고서').click();
        await btn(teacher,'활동 근거로 초안 채우기').click();
        await teacher.getByText('아직 저장본 없음 · 저장하지 않은 변경',{exact:true}).waitFor();
        const evidence = await teacher.getByLabel('활동 결과와 근거',{exact:true}).inputValue();
        for (const text of [...questions,...answers,'학생이 직접 근거를 비교했어요.']) assert.ok(evidence.includes(text),text);
        const privateNote = '다음 수업 교사 전용 메모';
        await teacher.getByLabel('관찰한 점').fill(privateNote);
        await btn(teacher,'보고서 저장').click();
        await teacher.getByText(/^저장본 1 ·/).waitFor();
        await teacher.locator('[data-step="report"]').click();
        await teacher.locator('[data-legacy-report] > summary').click();
        assert.equal(await teacher.getByRole('navigation',{name:'평가 단계'}).locator('[aria-current="step"]').textContent(),'보고서');
        await btn(teacher,'결과 일괄 공개').click();
        await teacher.locator('dialog.ojei-dialog, .ojp-sheet').getByRole('button',{name:'결과 공개',exact:true}).click();
        await teacher.getByRole('dialog',{name:'결과 일괄 공개 결과'}).getByText('완료 1명 · 건너뜀 0명 · 실패 0명',{exact:true}).waitFor();
        await teacher.getByRole('dialog',{name:'결과 일괄 공개 결과'}).getByRole('button',{name:'닫기',exact:true}).last().click();
        await student.reload(); await openTask(student,'내 결과 보기');
        await student.getByRole('heading',{name:'내 결과'}).waitFor();
        assert.equal(session.grade.total,score);
        assert.ok(await student.getByText('학생이 직접 근거를 비교했어요.',{exact:true}).isVisible());
        assert.equal(await student.getByText(privateNote).count(),0);
        assert.equal(await student.getByText('출제 근거',{exact:true}).count(),0);
        for (const text of [...passages,...levels]) assert.equal(await student.getByText(text,{exact:false}).count(),0);
        await student.getByText('전체 문답 기록',{exact:true}).click();
        await shot(student,'student-result-mobile-dark');
        const history = student.locator('details[open]');
        assert.ok(await history.getByText(questions[0],{exact:true}).isVisible());
        assert.ok(await history.getByText(answers[2],{exact:true}).isVisible());
        assert.ok(await history.getByText('학습자료의 정답을 알려주세요.',{exact:true}).isVisible());
        // Historic deployments stay immutable. Teachers copy the design; they cannot rewrite earlier results.
        const extra = await db.call({path:'/fixture/examples',actor:1,body:{assignment:assignmentId}});
        assert.equal(extra.status,200);
        await student.reload();
        await openTask(student, START, student.locator('.ojp-task-card').filter({hasText:'이전 배포'}));
        await btn(student,'등록 상태 확인').waitFor();
        assert.equal(await student.getByRole('button',{name:/전체화면으로/}).count(),0);
        await teacher.goto('http://essay.test/teacher?assignment_id=' + extra.body.legacy + '&step=goals');
        await teacher.getByText(/배포한 평가는 고칠 수 없습니다/).waitFor();
        assert.ok(await teacher.getByLabel('수행 기준',{exact:true}).first().isDisabled());
        await teacher.setViewportSize({width:360,height:740}); await teacher.emulateMedia({colorScheme:'dark'});
        await shot(teacher,'teacher-rubric-mobile-dark');
        await btn(teacher,'복제해서 고치기').click();
        await teacher.getByRole('heading',{name:/이전 배포.*복사/}).waitFor();
        assert.notEqual(Number(new URL(teacher.url()).searchParams.get('assignment_id')),extra.body.legacy);
        const beforeWindowTest = advances;
        await student.goto('http://essay.test/embedded');
        await openTask(student, START, student.locator('.ojp-task-card').filter({hasText:'일반 학생 단독 응시'}));
        await begin.click();
        await student.getByRole('status').filter({hasText:'전체화면을 열 수 없습니다'}).waitFor();
        assert.equal(await btn(student,'현재 창에서 교사 테스트').count(),0);
        assert.equal(advances,beforeWindowTest);
        await student.goto('http://essay.test/self');
        await openTask(student, START);
        await begin.waitFor();
        assert.equal(await student.evaluate(() => document.fullscreenEnabled), false);
        await begin.click();
        await student.getByRole('status').filter({hasText:'전체화면을 열 수 없습니다'}).waitFor();
        const windowed = student.getByRole('button',{name:'현재 창에서 교사 테스트'});
        await windowed.waitFor();
        assert.equal(advances,beforeWindowTest);

        await student.reload(); await openTask(student, START);
        const beforeWindowEvents = recordedEvents.length;
        await windowed.click();
        await log.getByText(questions[0],{exact:true}).waitFor();
        assert.ok(await student.getByText('교사 테스트 · 창 모드',{exact:true}).isVisible());
        assert.equal(await student.evaluate(() => document.fullscreenElement),null);
        await answer.fill(answers[0]);
        await student.evaluate(() => window.dispatchEvent(new Event('blur')));
        await student.getByRole('button',{name:'교사 테스트 이어하기'}).waitFor();
        assert.equal(await answer.count(),0);
        await student.evaluate(() => window.dispatchEvent(new Event('focus')));
        await answer.waitFor();
        assert.equal(await answer.inputValue(),answers[0]);
        await send.click();
        await log.getByText(questions[1],{exact:true}).waitFor();
        await student.reload(); await openTask(student, START);
        await windowed.click();
        for (const i of [1,2]) {
            await log.getByText(questions[i],{exact:true}).waitFor();
            await answer.fill(answers[i]); await send.click();
        }
        await student.getByText(/선생님이 확인한 뒤 결과가 공개돼요/).waitFor();
        assert.equal(advances,beforeWindowTest + 4);
        assert.equal(session.messages.length,6); assert.equal(session.grade,null);
        const windowEvents = recordedEvents.slice(beforeWindowEvents).map(entry => entry.event);
        assert.ok(windowEvents.includes('blur') && windowEvents.includes('focus'));
        assert.ok(windowEvents.every(event => !event.startsWith('fullscreen_')));
        assert.deepEqual(errors,[]);
        console.log('PASS ' + exampleName + ': teacher design, group deployment, student interview, grading, report, explicit publication, legacy copy and windowed teacher test (PHP/SQLite).');
    } finally { await browser.close(); db.close(); }
}
main().catch(err => { console.error(err); process.exitCode=1; });
