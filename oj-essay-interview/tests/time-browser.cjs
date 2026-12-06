const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');

// Exercise the shipped client with a controlled server clock. Store tests cover DB expiry and grading.
async function attempt(browser, outcome) {
    const context = await browser.newContext();
    const page = await context.newPage();
    if (outcome === 'expire') await page.setViewportSize({width: 390, height: 844});
    page.setDefaultTimeout(6000);
    const errors = [];
    page.on('pageerror', err => errors.push(err.message));
    const epoch = Date.UTC(2026, 0, 1, 12);
    let now = epoch;
    const timed = outcome !== 'unlimited';
    const iso = n => new Date(n).toISOString();
    const item = {id: 1, topic: '공유 범위', durationMinutes: timed ? 1 : 0, limit: 32, rubric: [{label: '공개 범위', max: 2}]};
    const session = {status: 'assigned', attempt: 2, turn: 0, messages: [], canTestWindowed: true, practice: false, helpEnabled: true};
    const regular = epoch + 60000, final = regular + 120000;
    const posts = [];
    function response() {
        const active = timed && session.status === 'active';
        return {...item, ...session, readings: {instructions:'동의 조건을 읽으세요.', materials: {m1:{title:'취재 메모',text:'<사진>은 반 안에서만 공유합니다.'}}, turns:{1:['m1']}},
            window: !active || now < regular ? 'open' : now < final ? 'grace' : 'closed', serverNow: iso(now),
            deadlineAt: active ? iso(regular) : null, finalAnswerUntil: active ? iso(final) : null, finalAnswerTurn: active ? session.turn : null};
    }
    await page.clock.install({time: new Date(epoch - 7 * 3600000)}); // Deliberately different client wall time.
    await page.route('https://clock.test/**', async route => {
        const endpoint = new URL(route.request().url()).pathname;
        if (endpoint === '/') return route.fulfill({contentType: 'text/html; charset=utf-8', body:
            '<meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/resources/ui/css/oj-ui-system.css"><link rel="stylesheet" href="/app.css"><body class="ojp-app"><div class="ojei" data-ojei></div><script>window.ojEssayInterview={api:"/api/",userId:2,student:true};</script><script src="/app.js"></script>'});
        if (endpoint === '/app.js') return route.fulfill({contentType: 'application/javascript', path: path.join(__dirname, '../assets/app.js')});
        if(endpoint.startsWith('/resources/')){const file=path.resolve(__dirname,'../../oj-integration-rebuild/oj-platform','.'+endpoint);return route.fulfill({path:file,contentType:file.endsWith('.css')?'text/css':'application/octet-stream'});}
        if (endpoint === '/app.css') return route.fulfill({contentType: 'text/css', path: path.join(__dirname, '../assets/app.css')});
        if (endpoint === '/api/assignments') return route.fulfill({json: [response()]});
        if (endpoint.endsWith('/session')) return route.fulfill({json: response()});
        if (endpoint.endsWith('/advance')) {
            const body = route.request().postDataJSON();
            posts.push(body);
            if (session.status === 'assigned') {
                session.status = 'active';
                session.turn = 1;
                session.messages.push({role: 'assistant', text: '누가 볼 수 있을까요?', at: iso(now)});
            } else {
                if (body.answer) session.messages.push({role: 'student', text: body.answer, at: iso(now)});
                session.status = 'graded';
                session.closedReason = 'time_limit';
            }
            return route.fulfill({json: response()});
        }
        if (endpoint.endsWith('/events')) return route.fulfill({json: {recorded: true}});
        return route.fulfill({status: 404});
    });
    async function advanceClock(ms) {
        now += ms;
        await page.clock.fastForward(ms);
    }
    try {
        await page.goto('https://clock.test/');
        const enter = async () => {
            await page.getByRole('button', {name: /^전체 \d+$/}).click();
            await page.getByRole('link', {name: /· (시작하기|이어서 하기)$/}).click();
        };
        const start = () => page.getByRole('button', {name: '현재 창에서 교사 테스트'}).click();
        await enter();
        if (timed) await page.getByText(/응시 시작부터 1분/).waitFor();
        else await page.getByText(/응시 시간 제한 없음/).waitFor();
        await start();
        const answer = page.getByRole('textbox', {name: '나의 답변', exact: true});
        await answer.waitFor();
        const reading = page.locator('.ojei-bubble details').filter({hasText:'취재 메모'});
        assert.ok(await reading.getByText('<사진>은 반 안에서만 공유합니다.',{exact:true}).isVisible());
        await reading.locator('summary').click();
        assert.ok(await reading.getByText('<사진>은 반 안에서만 공유합니다.',{exact:true}).isHidden());
        assert.ok(await page.getByText('동의 조건을 읽으세요.',{exact:true}).isVisible());
        const draft = '사진은 친구들에게만 보입니다.';
        await answer.fill(draft);
        if (!timed) {
            await advanceClock(5 * 3600000);
            assert.equal(await page.getByRole('timer').count(), 0);
            assert.equal(await answer.inputValue(), draft);
            assert.equal(posts.length, 1);
            session.attempt++;
            await page.reload();
            await enter();
            await start();
            assert.equal(await answer.inputValue(), '');
            return;
        }
        await advanceClock(61000);
        await page.getByRole('timer').filter({hasText: '마지막 답변'}).waitFor();
        await page.getByText(/문답 마감 .* · 마지막 질문 제출 마감/).waitFor();
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
        assert.equal(await answer.inputValue(), draft);
        assert.ok(await page.getByRole('button', {name: '질문을 다시 말해 주세요'}).isDisabled());
        assert.ok(await page.getByRole('button', {name: '도움 질문'}).isHidden());
        assert.equal(posts.length, 1);
        if (outcome === 'submit') {
            await page.reload();
            await enter();
            await start();
            assert.equal(await answer.inputValue(), draft);
            await page.getByRole('button', {name: '보내기', exact: true}).click();
        } else {
            await advanceClock(120001);
        }
        await page.getByText('선생님이 확인한 뒤 결과가 공개돼요.', {exact: false}).waitFor();
        assert.deepEqual(posts.slice(1), [{turn: outcome === 'submit' ? 1 : 0, answer: outcome === 'submit' ? draft : null, attempt: 2}]);
        assert.equal(await answer.count(), 0);
    } finally {
        await context.close();
        assert.deepEqual(errors, []);
    }
}

(async () => {
    const browser = await chromium.launch({headless: true, executablePath: process.env.PLAYWRIGHT_EXECUTABLE_PATH});
    try {
        for (const outcome of ['submit', 'expire', 'unlimited']) await attempt(browser, outcome);
        console.log('PASS server-clock countdown, final-answer grace across reload, on-time final submission, unsent expiry and unlimited interviews');
    } finally {
        await browser.close();
    }
})().catch(err => { console.error(err); process.exitCode = 1; });
