'use strict';

// Real Chromium + platform-rendered student/teacher pages + production REST
// reports and aggregation. Only WordPress, authentication and roster data use
// the local PHP fixture; statistics responses and charts are never mocked.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const net = require('node:net');
const { spawn } = require('node:child_process');

function playwright() {
    const candidates = [process.env.PLAYWRIGHT_MODULE_PATH, 'playwright'];
    if (process.env.USERPROFILE) candidates.push(path.join(process.env.USERPROFILE, '.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright'));
    for (const candidate of candidates.filter(Boolean)) {
        try { return require(candidate); } catch (error) { if (error.code !== 'MODULE_NOT_FOUND') throw error; }
    }
    throw new Error('Install Playwright or set PLAYWRIGHT_MODULE_PATH.');
}

const root = path.resolve(__dirname, '../..');
const temporary = path.join(root, '_notes/tmp/focus-tracker-tests');
fs.mkdirSync(temporary, { recursive: true });
const db = path.join(temporary, `statistics-browser-${process.pid}-${Date.now()}.sqlite`);
const php = process.env.PHP_BINARY || (process.platform === 'win32' ? 'D:/php/php.exe' : 'php');
const delay = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));
let server;
let browser;
let base;
let serverOutput = '';
let checks = 0;
const errors = [];
function check(condition, message) { assert.ok(condition, message); checks += 1; }
async function api(url, payload, method = 'POST', allowError = false) {
    const response = await fetch(base + url, payload === undefined ? {} : {
        method, headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': 'focus-test-nonce' }, body: JSON.stringify(payload),
    });
    const text = await response.text();
    if (!allowError) assert.ok(response.ok, `${url}: ${response.status} ${text.slice(0, 1200)}`);
    return { status: response.status, body: JSON.parse(text) };
}
async function until(predicate, message, timeout = 12000) {
    const end = Date.now() + timeout;
    do {
        const result = await predicate();
        if (result) return result;
        await delay(50);
    } while (Date.now() < end);
    throw new Error(message);
}
async function pageFor(context, url) {
    const page = await context.newPage();
    const reports = [];
    page.on('pageerror', error => errors.push(error.stack || error.message));
    page.on('response', async response => {
        if (!/\/statistics(?:\?|$)/.test(response.url())) return;
        const report = { url: response.url(), status: response.status(), body: {} };
        reports.push(report);
        try { report.body = await response.json(); } catch (_) { /* Keep rejected HTTP status even when body is unread. */ }
    });
    await page.goto(base + url);
    return { page, reports, context };
}
async function report(app, after = 0, predicate = () => true) {
    return until(() => app.reports.slice(after).find(item => item.status === 200 && item.body.totals && predicate(item)),
        'The actual statistics endpoint did not return the requested report.');
}
async function date(app, value) {
    const prior = app.reports.length;
    await app.page.locator('[data-ftk-statistics] [data-stat="date"]').evaluate((input, value) => {
        input.value = value; input.dispatchEvent(new Event('change', { bubbles: true }));
    }, value);
    return report(app, prior, item => new URL(item.url).searchParams.get('date') === value);
}
function day(data, date) { const value = data.days.find(item => item.date === date); assert.ok(value, date); return value; }
async function renderedDay(app, value) {
    return app.page.locator(`[data-ftk-statistics] [data-stat-day="${value}"]`).textContent();
}

async function studentReports(seed) {
    console.log('Checking student weekly/monthly charts and calendar controls');
    const context = await browser.newContext({ timezoneId: 'America/Los_Angeles' });
    const app = await pageFor(context, '/__test/self');
    const initial = await report(app);
    check(initial.body.timeZone === 'Asia/Seoul' && initial.body.today === seed.today, 'Site calendar dates and timezone remain authoritative in a browser using another timezone.');
    check(await app.page.locator('[data-ftk-statistics] [data-stat="date"]').inputValue() === seed.today,
        'The date picker starts from the server site date.');
    const week = (await date(app, seed.date)).body;
    check(day(week, seed.date).activeSeconds === seed.expectedSelfActiveSeconds,
        'Two overlapping problem tabs contribute their union and the other problem contributes once.');
    check(day(week, seed.date).editCount === 3 && day(week, seed.date).submitCount === 3,
        'Daily totals count the three actual edit/submit signals instead of double-counting linked activities.');
    check(week.totals.activeSeconds === seed.expectedSelfActiveSeconds, 'Weekly totals agree with the seeded observed intervals.');
    check(week.days.length === 7, 'A weekly chart and table cover seven calendar days.');
    const widget = app.page.locator('[data-ftk-statistics]');
    await widget.locator('[data-stat="chart"] svg').waitFor();
    check(await widget.locator('.ftk-stat-bar').count() === 1 && await widget.locator('.ftk-stat-point').count() === 1,
        'Missing days produce neither zero bars nor a line connecting fabricated values.');
    check((await renderedDay(app, seed.date)).includes('8.0분'), 'The accessible table displays the same eight active minutes as the API.');
    const absent = week.days.find(item => item.activeSeconds === null);
    check(!!absent && (await renderedDay(app, absent.date)).includes('—'), 'A day without observations is an explicit dash rather than zero activity.');
    check((await widget.textContent()).includes('이전 주의 같은 경과 구간 대비 화면 활성 시간 +6.0분'),
        'Previous-period comparison uses the same elapsed calendar portion.');
    check((await widget.textContent()).includes('확인 문항의 정답·오답·무응답은 집중 점수와 별개'),
        'Learning-check outcomes are explicitly separate from focus metrics.');
    await widget.getByText('일별 수치 보기', { exact: true }).click();
    check(await widget.locator('[data-stat="table"]').isVisible(), 'An accessible daily table is available beside the SVG.');
    const beforeMonth = app.reports.length;
    await widget.locator('[data-stat="period"]').selectOption('month');
    const month = (await report(app, beforeMonth, item => item.body.period === 'month')).body;
    const expectedDays = new Date(Date.UTC(Number(seed.date.slice(0, 4)), Number(seed.date.slice(5, 7)), 0)).getUTCDate();
    check(month.days.length === expectedDays, 'Monthly reporting uses the actual full calendar month.');
    check(day(month, seed.date).activeSeconds === seed.expectedSelfActiveSeconds, 'Monthly daily series agrees with weekly evidence for the same date.');
    const previousDate = new Date(seed.date + 'T00:00:00Z'); previousDate.setUTCDate(previousDate.getUTCDate() - 7);
    const previousInMonth = previousDate.toISOString().slice(0, 10) >= month.startDate && previousDate.toISOString().slice(0, 10) <= month.endDate;
    check(month.totals.activeSeconds === seed.expectedSelfActiveSeconds + (previousInMonth ? 120 : 0),
        'Monthly accumulation includes only observed sessions within that calendar month.');
    check(await widget.locator('[data-stat="next"]').isDisabled(), 'Future month navigation is disabled for the current site month.');
    const beforePrevious = app.reports.length;
    await widget.locator('[data-stat="previous"]').click();
    await report(app, beforePrevious, item => item.body.period === 'month' && item.body.startDate !== month.startDate);
    check(await widget.locator('[data-stat="next"]').isEnabled(), 'The previous month offers navigation back to the current month.');
    await app.page.setViewportSize({ width: 390, height: 700 });
    const bounds = await widget.evaluate(item => ({ root: item.getBoundingClientRect().width, viewport: innerWidth,
        document: document.documentElement.scrollWidth, client: document.documentElement.clientWidth,
        chart: item.querySelector('[data-stat="chart"]').getBoundingClientRect().width }));
    check(bounds.root <= bounds.viewport && bounds.chart <= bounds.root && bounds.document <= bounds.client + 1,
        'The mobile widget contains its scrollable chart without overflowing the page.');
    await context.close();
}

async function receiptLayout(page, body, width) {
    await page.setViewportSize({width,height:800});
    const layout=await body.evaluate(el=>{
        const table=el.closest('table');
        const cells=row=>Array.from(row.cells,c=>({tag:c.tagName, text:c.innerText.trim(),
            x:Math.round(c.getBoundingClientRect().x),right:Math.round(c.getBoundingClientRect().right),
            display:getComputedStyle(c).display}));
        return {width:innerWidth, table:getComputedStyle(table).display, headers:cells(table.tHead.rows[0]),
            rows:Array.from(el.rows,r=>({display:getComputedStyle(r).display,cells:cells(r)}))};
    });
    console.log('Receipt layout:',JSON.stringify(layout));
    check(layout.table==='table' && layout.headers.every(c=>c.tag==='TH') && layout.rows.length===2 &&
        layout.rows.every(r=>r.display==='table-row' && r.cells.length===layout.headers.length &&
            r.cells.every((c,i)=>c.display==='table-cell' && c.x===layout.headers[i].x &&
                c.x>=0 && c.right<=width+1 && c.right>c.x && c.text)), 'Visible, aligned receipt cells at '+width+'px');
    return layout;
}

async function teacherGroupsAndPermissions(seed) {
    console.log('Checking teacher group scope, current roster and access revocation');
    const context = await browser.newContext();
    const app = await pageFor(context, '/__test/dashboard');
    const filter = app.page.locator('[data-field="activity-context-filter"]');
    await until(async () => await filter.locator('option').count() >= 4, 'Fixture groups must appear in the real context picker.');
    await filter.selectOption('group:group:1');
    const groupOne = app.page.locator(`[data-field="activity-list"] [data-activity-id="${seed.activityIds[1]}"]`);
    await groupOne.waitFor();
    await until(async () => await app.page.locator(`[data-field="activity-list"] [data-activity-id="${seed.activityIds[2]}"]`).count() === 0,
        'The filtered response must replace the initial all-groups activity list.');
    check(await app.page.locator(`[data-field="activity-list"] [data-activity-id="${seed.activityIds[2]}"]`).count() === 0,
        'Selecting a group filters activities using the opaque context identifier.');
    const nav = app.page.getByRole('navigation',{name:'평가 단계'});
    const placement = () => nav.locator('button').evaluateAll(buttons=>buttons.map(b=>({x:b.offsetLeft,y:b.offsetTop,w:b.offsetWidth})));
    const desktop = await placement();
    check(desktop.length===7 && new Set(desktop.map(b=>b.y)).size===1, 'Seven real stages share one desktop line.');
    await app.page.setViewportSize({width:360,height:740});
    const mobile = await placement();
    check(mobile.length===7 && mobile.every(b=>b.w>0),'Seven stages retain their labels and controls on mobile.');
    await nav.locator('button').last().focus();
    check(await nav.locator('button').last().evaluate(e=>{const r=e.getBoundingClientRect();return r.left>=0&&r.right<=innerWidth+1;}),'Keyboard focus scrolls the final stage into the mobile viewport.');
    await app.page.setViewportSize({width:1280,height:800});
    check(await groupOne.locator('[data-action="view-receipts"]').textContent()==='2명','Two overlapping sessions for one learner count only once.');
    await groupOne.locator('[data-action="view-overview"]').click();
    const overview = app.page.locator('[data-field="overview-panel"]');
    check(await overview.isVisible() && (await overview.textContent()).includes('123') && (await overview.textContent()).includes('그룹 하나'),'Title opens deployed scope, not the roster.');
    const receiptPath='/wp-json/focus-tracker/v1/activities/'+seed.activityIds[1]+'/receipts';
    const receives = app.page.waitForResponse(r=>r.url().endsWith(receiptPath));
    await overview.locator('[data-action="overview-receipts"]').click();
    const receipts=await (await receives).json();
    const start=Date.parse(seed.date+'T10:00:00+09:00');
    assert.deepEqual(receipts,{rows:[
        {userId:1,displayName:'학생 1',sessionCount:2,lastSessionRecordMs:start+360000},
        {userId:2,displayName:'학생 2',sessionCount:1,lastSessionRecordMs:start+60000},
    ]});
    const body=app.page.locator('[data-field="receipts-body"]');
    const originals=body.locator('[data-action="view-original"]');
    await originals.nth(1).waitFor();
    for(const width of [1280,360]) {
        const layout=await receiptLayout(app.page,body,width);
        assert.deepEqual(layout.headers.map(c=>c.text),['학생','기록 상태·근거','관찰 원본']);
        check(layout.rows.every((r,i)=>r.cells[0].tag==='TH' && r.cells[0].text===receipts.rows[i].displayName &&
            r.cells[1].text.includes('참여 기록 있음 · 세션 '+receipts.rows[i].sessionCount+'건') &&
            r.cells[1].text.includes('최근 세션 기록:')), 'Rendered status and evidence match each learner at '+width+'px');
        assert.deepEqual(await body.locator('time').evaluateAll(items=>items.map(t=>Date.parse(t.dateTime))),receipts.rows.map(r=>r.lastSessionRecordMs));
    }
    await app.page.setViewportSize({width:1280,height:800});
    await originals.nth(1).click();
    const inline=body.locator('tr:has([data-action="view-original"][aria-expanded="true"]) + tr [data-field="timeline-panel"]');
    await inline.locator('svg').first().waitFor();
    check((await inline.locator('h2').textContent()).includes('학생 2') && await originals.count()===2,'Second learner opens at their own row, preserving the list.');
    await app.page.setViewportSize({width:360,height:740});
    check(await inline.isVisible() && await app.page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Open mobile evidence stays inside the viewport.');
    check(await inline.evaluate(panel=>{
        const detail=panel.closest('tr'), owner=detail.previousElementSibling, bounds=detail.getBoundingClientRect();
        return getComputedStyle(detail).display==='table-row' && detail.cells[0].colSpan===owner.cells.length &&
            bounds.top>=owner.getBoundingClientRect().bottom-1 && bounds.right<=innerWidth+1 && bounds.height>0;
    }), 'Expanded evidence stays underneath its owner and spans the visible table on mobile.');
    await inline.locator('[data-action="close-timeline"]').click();
    await app.page.setViewportSize({width:1280,height:800});
    check(await originals.nth(1).evaluate(b=>document.activeElement===b && b.getAttribute('aria-expanded')==='false'),'Closing the record restores focus.');
    const receiptReads=[];
    const captureReceipt=r=>{ if(r.url().includes('/wp-json/focus-tracker/')) receiptReads.push([r.method(),new URL(r.url()).pathname]); };
    app.page.on('request',captureReceipt);
    const refreshed=app.page.waitForResponse(r=>r.url().endsWith(receiptPath) && r.ok());
    await app.page.locator('[data-action="refresh-status"]').click(); assert.deepEqual(await (await refreshed).json(),receipts);
    app.page.off('request',captureReceipt);
    assert.deepEqual(receiptReads,[['GET',receiptPath]]);
    await nav.locator('[data-stage="roster"]').click();
    const studentOne = app.page.locator('[data-field="scores-body"] tr').filter({ has: app.page.locator('[data-f="name"]', { hasText: '학생 1' }) });
    await studentOne.locator('[data-action="view-statistics"]').click();
    const widget = app.page.locator('#ftk-teacher-statistics');
    let scoped;
    try { scoped = (await report(app)).body; }
    catch (error) {
        console.error('Teacher statistics diagnostics:', JSON.stringify({reports:app.reports,
            widget:await widget.evaluate(node=>({hidden:node.hidden,config:node.dataset.config,text:node.textContent})),errors}));
        throw error;
    }
    check(scoped.scope.type === 'group' && scoped.scope.id === 'group:1' && scoped.userId === 1,
        'A real teacher row opens the selected student and authorized group report.');
    const groupOneDate = (await date(app, seed.date)).body;
    check(day(groupOneDate, seed.date).activeSeconds === seed.expectedGroupOneActiveSeconds,
        'Group one report includes only matching problem and activity time windows.');
    check((await renderedDay(app, seed.date)).includes('6.0분'), 'The teacher graph table displays six minutes for group one, not the student global total.');
    await app.page.locator('[data-action="activity-list"]').click();

    await filter.selectOption('group:group:2');
    const groupTwo = app.page.locator(`[data-field="activity-list"] [data-activity-id="${seed.activityIds[2]}"]`);
    await groupTwo.waitFor();
    check(await widget.isHidden(), 'Changing the context hides the prior group report until a new student is selected.');
    check(await groupTwo.locator('[data-action="view-receipts"]').textContent()==='1명','Group two shows only the learner linked to that activity.');
    await groupTwo.locator('[data-action="view-overview"]').click();
    await app.page.locator('[data-action="view-scores"]').click();
    const secondStudent = app.page.locator('[data-field="scores-body"] tr').filter({ has: app.page.locator('[data-f="name"]', { hasText: '학생 1' }) });
    const beforeTwo = app.reports.length;
    await secondStudent.locator('[data-action="view-statistics"]').click();
    const groupTwoData = (await report(app, beforeTwo, item => item.body.scope.id === 'group:2')).body;
    check(day(groupTwoData, seed.date).activeSeconds === seed.expectedGroupTwoActiveSeconds,
        'Selecting another group changes the source scope rather than reusing the first group cache.');
    check((await widget.locator('[data-stat="title"]').textContent()).includes('그룹 둘'), 'The visible report names the selected group.');

    await api('/__test/statistics-config', { denyContext: true });
    check((await api(receiptPath,undefined,'GET',true)).status===403,'Receipts recheck current group authorization.');
    const beforeDenied = app.reports.length;
    await widget.locator('[data-stat="refresh"]').click();
    await until(() => app.reports.slice(beforeDenied).some(item => item.status === 403), 'Revoked context access must reject the actual report endpoint.');
    await until(async () => (await widget.locator('[data-stat="message"]').textContent()).includes('불러오지 못했습니다'), 'The denied report must clear private results and show its access failure.');
    check(await widget.locator('svg').count() === 0 && (await widget.locator('[data-stat="results"]').textContent()) === '',
        'Revocation removes the old student chart and counts from the page.');
    await api('/__test/statistics-config', { denyContext: false });
    const deniedPeer = await api('/wp-json/focus-tracker/v1/statistics?context_type=group&context_id=group%3A1&user_id=99&period=week&date=' + seed.date,
        undefined, 'GET', true);
    check(deniedPeer.status === 403, 'A student outside the current roster cannot be exposed by changing the query string.');
    await context.close();
}

async function anotherStudentsOwnData(seed) {
    console.log('Checking self identity cannot select a classmate');
    await api('/__test/statistics-config', { userId: 2 });
    const context = await browser.newContext();
    const app = await pageFor(context, '/__test/self'); await report(app);
    const own = (await date(app, seed.date)).body;
    check(own.userId === 2 && day(own, seed.date).activeSeconds === 60,
        'The same self page selects the authenticated second student and shows only that student minute.');
    const denied = await api('/wp-json/focus-tracker/v1/me/statistics?user_id=1&period=week&date=' + seed.date, undefined, 'GET', true);
    check(denied.status === 403, 'Self reporting refuses a peer ID supplied in the query string.');
    await context.close(); await api('/__test/statistics-config', { userId: 1 });
}

async function scheduleUi(seed) {
    console.log('Checking group schedule filtering and time edits');
    const context = await browser.newContext({ timezoneId: 'Asia/Seoul' });
    const app = await pageFor(context, '/__test/dashboard');
    const filter = app.page.locator('[data-field="activity-context-filter"]');
    await until(async () => await filter.locator('option').count() >= 4, 'Groups must load before schedule filtering.');
    await filter.selectOption('group:group:1');
    const activity = app.page.locator(`[data-activity-id="${seed.activityIds[1]}"]`);
    await activity.locator('[data-action="edit-activity"]').click();
    const edit = app.page.locator('[data-field="edit-panel"]');
    await edit.waitFor();
    check((await edit.locator('[data-field="edit-context"]').textContent()).includes('그룹 하나'), 'Time editing identifies the selected group.');
    const initialStart = await edit.locator('[data-field="edit-starts-at"]').inputValue();
    const initialEnd = await edit.locator('[data-field="edit-ends-at"]').inputValue();
    await edit.locator('[data-field="edit-ends-at"]').fill(initialStart);
    await edit.locator('[data-action="save-activity"]').click();
    await until(async () => (await app.page.locator('[data-field="messages"]').textContent()).length > 0, 'Invalid dates must display an actionable error.');
    const before = (await api('/__test/state')).body.activities.find(row => Number(row.id) === Number(seed.activityIds[1]));
    const laterEnd = new Date(initialEnd + (initialEnd.endsWith('Z') ? '' : 'Z'));
    laterEnd.setUTCMinutes(laterEnd.getUTCMinutes() + 1);
    await edit.locator('[data-field="edit-ends-at"]').fill(laterEnd.toISOString().slice(0, 16));
    await edit.locator('[data-field="edit-name"]').fill('그룹 하나 수정 일정');
    const changed = app.page.waitForResponse(response => response.request().method() === 'PATCH'
        && response.url().endsWith('/activities/' + seed.activityIds[1]) && response.ok());
    await edit.locator('[data-action="save-activity"]').click(); await changed;
    await until(async () => (await app.page.locator('[data-field="activity-list"]').textContent()).includes('그룹 하나 수정 일정'), 'A successful edit must reload the filtered list.');
    const after = (await api('/__test/state')).body.activities.find(row => Number(row.id) === Number(seed.activityIds[1]));
    check(after.name === '그룹 하나 수정 일정' && after.starts_at === before.starts_at
        && Date.parse(after.ends_at + 'Z') - Date.parse(before.ends_at + 'Z') === 60000,
        'Saving an edited schedule persists the actual group activity and its one-minute time extension.');
    check(await app.page.locator(`[data-activity-id="${seed.activityIds[2]}"]`).count() === 0, 'Schedule refresh preserves the selected group filter.');

    const active = (await api('/__test/activity', { name: '그룹 하나 진행 중 일정', context_type: 'group', context_id: 'group:1',
        problem_ids: [123], startOffsetMs: -60000, endOffsetMs: 3600000 })).body;
    await app.page.reload();
    await until(async () => await filter.locator('option').count() >= 4, 'Group filtering reloads after an active fixture schedule is created.');
    await filter.selectOption('group:group:1');
    const liveRow = app.page.locator(`[data-activity-id="${active.id}"]`);
    await liveRow.locator('[data-action="end-activity"]').click();
    check(await app.page.locator('[data-field="end-confirmation"]').isVisible(), 'Ending early presents a concrete inline confirmation for the selected activity.');
    await app.page.locator('[data-action="cancel-end"]').click();
    const stillOpen = (await api('/__test/state')).body.activities.find(row => Number(row.id) === active.id);
    check(stillOpen.status !== 'closed', 'Cancelling early-end confirmation keeps the activity open.');
    await liveRow.locator('[data-action="end-activity"]').click();
    const endedResponse = app.page.waitForResponse(response => response.request().method() === 'PATCH' && response.url().endsWith('/activities/' + active.id) && response.ok());
    await app.page.locator('[data-action="confirm-end"]').click(); await endedResponse;
    await until(async () => {
        const state = (await api('/__test/state')).body;
        const row = state.activities.find(row => Number(row.id) === active.id);
        return row && row.status === 'closed';
    }, 'Early end must persist through the actual activity controller.');
    check(true, 'Confirmed early end closes only the selected group activity through the real API.');
    await context.close();
}

async function scopedDesignNavigation(seed) {
    await api('/__test/statistics-config',{userId:1,denyContext:false});
    const rest='/wp-json/focus-tracker/v1', copy='123456789abcdef012345678', title='같은 제목 관찰';
    const payload={name:title,revision:'',problem_ids:[123]};
    const primary=(await api(rest+'/observation-design',payload)).body.design;
    const other=(await api(rest+'/observation-design',{...payload,design_ref:copy})).body.design;
    async function deploy(ref,d,group,hour) {
        return (await api(rest+'/activities',{design_revision:d.revision,design_ref:ref,context_type:'group',context_id:'group:'+group,
            starts_at:'2031-05-01T'+hour+':00:00Z',ends_at:'2031-05-01T'+hour+':45:00Z'})).body;
    }
    const a=await deploy('primary',primary,1,'09'), b=await deploy('primary',primary,2,'09'), c=await deploy('primary',primary,1,'10');
    const d=await deploy(copy,other,1,'09');
    check(d.id!==a.id && (await deploy(copy,other,1,'09')).id===d.id,'Identical deployments from different working copies stay separate; replay of the same copy is idempotent.');
    assert.deepEqual((await api(rest+'/activities?design_ref=primary')).body.map(x=>x.id).sort(),[a.id,b.id,c.id].sort());
    const context=await browser.newContext({viewport:{width:1440,height:900}});
    const {page}=await pageFor(context,'/__test/dashboard');
    const root=page.locator('[data-ftk-dashboard]'), wide=root.locator('[data-field="wide"]');
    await root.locator('[data-field="shared-observations"] a[href*="design=primary"]').click();
    await root.locator('[data-field="review-version"]').getByText(title,{exact:false}).waitFor();
    const nav=root.getByRole('navigation',{name:'평가 단계'}), picker=root.locator('[data-field="assignment"]');
    await until(async()=>await picker.locator('option').count()===4,'Only three actual assignments plus a placeholder.');
    check(await nav.locator('button:visible').count()===7 && await root.locator('h1').textContent()===title,'All applicable design stages and its real title are visible.');
    const normal=(await root.boundingBox()).width;
    await root.locator('header [popovertarget="ftk-view-options"]').click(); await wide.check(); await wide.press('Escape');
    check((await root.boundingBox()).width>normal,'Only explicit wide selection expands the teacher surface on desktop.');
    await nav.locator('[data-stage="roster"]').click();
    check(await root.locator('[data-field="list-panel"]').isHidden() && await root.locator('[data-action="refresh-status"]').isHidden(),'No cross-design fallback roster when a design has no selected assignment.');
    const path=id=>'/activities/'+id+'/scores';
    const read=id=>page.waitForResponse(r=>r.ok() && new URL(r.url()).pathname.endsWith(path(id)));
    const selectAssignment=async id=>{if(!await picker.isVisible())await root.locator('[data-field="assignment-choice"] > summary').click();await picker.selectOption(String(id));};
    let pending=read(b.id); await selectAssignment(b.id); await pending;
    pending=read(c.id); await selectAssignment(c.id); await pending;
    check((await root.locator('[data-field="roster-scope"]').textContent()).includes('그룹 하나'),'Switching assignment updates the real scoped roster.');
    const reads=[], workflowReads=[]; const observe=r=>{
        if(!r.url().includes(rest))return;
        const pathname=new URL(r.url()).pathname;
        if(pathname===rest+'/workflow/'+c.id){
            workflowReads.push({method:r.method(),body:r.postDataJSON()});
        }else reads.push([r.method(),pathname]);
    };
    page.on('request',observe); pending=read(c.id);
    await root.locator('[data-action="refresh-status"]').click(); await pending;
    page.off('request',observe);
    assert.deepEqual(reads,[['GET',rest+path(c.id)]]);
    check(workflowReads.length===1 && workflowReads.every(r=>r.method==='POST' && Object.keys(r.body).join(',')==='command'
        && r.body.command?.action==='read' && r.body.command.context.source==='focus-tracker'
        && String(r.body.command.context.evaluation)===String(c.id)
        && String(r.body.command.context.assignment)===String(c.id) && r.body.command.context.student===0),
        'Refreshing receipts only reads the same evaluation workflow and native scores; no command or cross-assignment access.');
    await nav.locator('[data-stage="report"]').click();
    await selectAssignment(b.id);
    check((await root.locator('[data-field="report-title"]').textContent()).includes('그룹 둘'),'Report stays on the selected group and period.');
    await page.setViewportSize({width:360,height:740});
    check(await nav.locator('button:visible').count()===7 && await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Selected design stages and assignment selection fit mobile.');
    await root.getByRole('navigation',{name:'현재 위치'}).getByRole('link',{name:'관찰 목록'}).click();
    await root.locator('[data-field="shared-observations"] a[href*="'+copy+'"]').click();
    await until(async()=>await picker.locator('option').count()===1 && await picker.inputValue()===String(d.id),'Imported design has only its deployment.');
    check(await wide.isChecked(),'Teacher width choice survives going through the breadcrumb and opening another design.');
    await root.locator('[data-action="activity-list"]').click();
    await root.locator('[data-activity-id="'+seed.activityIds[1]+'"] [data-action="view-overview"]').click();
    await nav.locator('[data-stage="design"]').click();
    check((await root.locator('[data-field="review-version"]').textContent()).includes('원본 작업본 연결이 없는') && await nav.locator('[data-stage="deploy"]').isDisabled(),
        'Legacy schedules show their deployed snapshot and do not open an unrelated editable working copy.');
    await context.close();
}

(async () => {
    const port = await new Promise(resolve => {
        const reservation = net.createServer(); reservation.listen(0, '127.0.0.1', () => { const port = reservation.address().port; reservation.close(() => resolve(port)); });
    });
    base = `http://127.0.0.1:${port}`;
    server = spawn(php, ['-d', 'extension=pdo_sqlite', '-S', `127.0.0.1:${port}`, path.join(__dirname, 'http-fixture.php')], {
        cwd: root, env: { ...process.env, FOCUS_TRACKER_TEST_DB: db }, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'],
    });
    server.stdout.on('data', data => { serverOutput += data; }); server.stderr.on('data', data => { serverOutput += data; });
    await until(async () => { try { return (await fetch(base + '/__test/state')).ok; } catch (_) { return false; } }, 'PHP statistics fixture did not start.');
    const executablePath = [process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE, process.env.CHROME_PATH,
        process.platform === 'win32' && path.join(process.env.ProgramFiles || 'C:/Program Files', 'Google/Chrome/Application/chrome.exe')].find(value => value && fs.existsSync(value));
    browser = await playwright().chromium.launch({ headless: true, ...(executablePath ? { executablePath } : {}) });
    await api('/__test/reset', {}); const seed = (await api('/__test/statistics-seed', {})).body;
    await studentReports(seed);
    await teacherGroupsAndPermissions(seed);
    await anotherStudentsOwnData(seed);
    await scheduleUi(seed);
    await scopedDesignNavigation(seed);
    check(errors.length === 0, 'Real student/teacher pages have no uncaught browser errors: ' + errors.join('; '));
    console.log(`Statistics browser: ${checks} checks passed (real Chromium, weekly/monthly charts, group-scope permissions, schedule UI, REST aggregation).`);
})().catch(error => { console.error(error.stack || error); console.error(serverOutput.slice(-14000)); process.exitCode = 1; })
    .finally(async () => {
        if (browser) await browser.close();
        if (server && server.exitCode === null) { server.kill(); await new Promise(resolve => server.once('exit', resolve)); }
        for (const suffix of ['', '-journal', '-wal', '-shm']) { try { fs.unlinkSync(db + suffix); } catch (error) { if (error.code !== 'ENOENT') throw error; } }
    });
