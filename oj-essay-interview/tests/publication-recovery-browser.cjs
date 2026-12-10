const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');

// Test the shipped learner client against independent, controlled publication responses.
// PHP publication-listing.php covers the actual source authorization and gateway failure.
const addon = path.resolve(__dirname, '..');
const core = path.resolve(__dirname, '../../oj-integration-rebuild/oj-platform');
const out = process.env.ESSAY_PUBLICATION_SCREENSHOTS || path.resolve(__dirname, '../../_notes/tmp/essay-publication-recovery-20261207');
fs.mkdirSync(out, {recursive:true});
const results = {status:'running', checks:[], pageErrors:[], scenarios:[]};
const iso = () => new Date().toISOString();
const initial = [
    {id:11, title:'시작 전 평가 · 디지털 학교의 권리와 책임', status:'assigned', turn:0},
    {id:12, title:'진행 중 평가 · 사진 공유와 동의', status:'active', turn:1},
    {id:13, title:'정상 공개 평가 · 디지털 시민', status:'graded', turn:1},
    {id:14, title:'공개 확인 평가 · 미디어 활용', status:'graded', turn:1},
];
function check(label, condition) {
    assert.ok(condition, label);
    results.checks.push(label);
}
async function noOverflow(page, label) {
    const size = await page.evaluate(() => ({width:innerWidth, scroll:document.documentElement.scrollWidth,
        root:document.querySelector('.ojei').scrollWidth, rootWidth:document.querySelector('.ojei').clientWidth}));
    check(label + ' has no page or learner-root horizontal overflow', size.scroll <= size.width + 1 && size.root <= size.rootWidth + 1);
}
async function run(browser, width, theme) {
    const suffix = width + '-' + theme;
    const context = await browser.newContext({viewport:{width,height:width < 600 ? 844 : 1000}, locale:'ko-KR',
        colorScheme:theme, isMobile:width < 600, hasTouch:width < 600});
    const state = {listRecovered:false, sessionRecovered:false, accountError:null, sessionError:null, records:structuredClone(initial), calls:[]};
    const grade = {total:8,max:10,items:[{label:'공유 범위 판단',score:8,max:10,reason:'근거를 설명했습니다.'}],summary:null};
    function record(id) { return state.records.find(item => item.id === id); }
    function item(raw) {
        const available = raw.id === 13 || state.listRecovered;
        return {...raw, topic:'공유할 대상과 목적을 살펴보고 자신의 생각과 이유를 설명합니다.',
            rubric:[{label:'공유 범위 판단',max:10}], limit:6, mode:'socratic', durationMinutes:40,
            attempt:1, window:'open', published:available && raw.status === 'graded',
            publicationStatus:available ? 'available' : 'unavailable', needsRubric:false, needsCoreQuestions:false};
    }
    function session(id) {
        const raw = record(id), available = id === 13 || state.sessionRecovered;
        return {...item(raw), publicationStatus:available ? 'available' : 'unavailable',
            messages:raw.turn ? [{role:'assistant',text:'친구의 사진을 다른 사람에게 보내기 전에 무엇을 확인하겠어요?',at:iso()}] : [],
            grade:available && raw.status === 'graded' ? grade : null, reveal:[], commonPublication:{publicationManaged:true,
                publication:available && raw.status === 'graded' ? {score:{total:8,maximum:10},fields:['score']} : null,
                published:available && raw.status === 'graded'},
            serverNow:iso(), deadlineAt:null, finalAnswerUntil:null, finalAnswerTurn:null, canStop:false,
            participation:{configured:true,managed:true,policy:{monitoring:false,fullscreen:'optional',access:'unrestricted'}},
            practice:false,reflectionEnabled:false,helpEnabled:false,help:[],rephrases:{},figures:[]};
    }
    await context.addInitScript(() => { document.hasFocus = () => true; });
    await context.route('https://publication.test/**', async route => {
        const req = route.request(), url = new URL(req.url());
        if (url.pathname.startsWith('/api/')) {
            const endpoint = url.pathname.slice(4);
            state.calls.push({method:req.method(),endpoint,body:req.postDataJSON()});
            if (endpoint === '/assignments') return state.accountError ? route.fulfill({status:403,json:state.accountError}) : route.fulfill({json:state.records.map(item)});
            const match = endpoint.match(/^\/assignments\/(\d+)\/(session|advance|events|presence)$/);
            if (match) {
                const id = Number(match[1]);
                if (match[2] === 'session' && state.sessionError) return route.fulfill({status:403,json:state.sessionError});
                if (match[2] === 'advance') { record(id).status='active'; record(id).turn=1; }
                return route.fulfill({json:['events','presence'].includes(match[2]) ? {recorded:true} : session(id)});
            }
            return route.fulfill({status:404,json:{message:'검증 경로 없음'}});
        }
        const asset = url.pathname.startsWith('/resources/') ? path.resolve(core, '.' + url.pathname)
            : ['/app.js','/app.css'].includes(url.pathname) ? path.join(addon,'assets',url.pathname.slice(1)) : null;
        if (asset && fs.existsSync(asset)) return route.fulfill({path:asset,contentType:asset.endsWith('.css') ? 'text/css'
            : asset.endsWith('.js') ? 'text/javascript' : asset.endsWith('.woff2') ? 'font/woff2' : 'application/octet-stream'});
        return route.fulfill({contentType:'text/html; charset=utf-8',body:'<!doctype html><html lang="ko" data-ojp-scheme="'+theme+'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/resources/ui/css/oj-ui-system.css"><link rel="stylesheet" href="/app.css"></head><body class="ojp-app"><main class="ojei" data-ojei data-config=\'{"api":"/api/","nonce":"publication-fixture","userId":3,"student":true}\'></main><script>window.essayDocumentCalls=[];window.OJEssayDocuments={studentReport(target,context){window.essayDocumentCalls.push(context.assignment);target.textContent="공개된 보고서";}};</script><script src="/app.js"></script></body></html>'});
    });
    const page = await context.newPage();
    page.setDefaultTimeout(10000);
    page.on('pageerror', error => results.pageErrors.push({scenario:suffix,message:error.message}));
    const retry = () => page.locator('[data-ojei-publication-retry]');
    const warning = () => page.locator('[data-ojei-publication-warning]');
    async function open(id) {
        await page.goto('https://publication.test/student?assignment_id='+id);
        await page.locator('[data-ojei-view="student"]').waitFor({state:'attached'});
        await page.getByRole('heading',{name:record(id).title,exact:true}).waitFor();
    }
    async function shot(name) { await noOverflow(page,name+' '+suffix); await page.screenshot({path:path.join(out,name+'-'+suffix+'.png'),fullPage:true}); }
    try {
        await page.goto('https://publication.test/student');
        await page.getByRole('button',{name:'전체 4',exact:true}).click();
        check('All valid evaluations remain listed during publication failure '+suffix, await page.locator('.ojei-task').count() === 4);
        check('Failure badge is limited to completed failed evaluation '+suffix, await page.locator('.ojei-task .ojp-badge').filter({hasText:/^결과 확인 지연$/}).count() === 1);
        check('Assigned and ongoing entry actions stay available '+suffix,
            await page.getByRole('link',{name:/시작 전 평가 .* · 시작하기$/}).isVisible()
            && await page.getByRole('link',{name:/진행 중 평가 .* · 이어서 하기$/}).isVisible());
        check('Healthy published evaluation remains in results '+suffix,
            await page.getByRole('link',{name:/정상 공개 평가 .* · 내 결과 보기$/}).isVisible());
        await warning().waitFor();
        const retrySize = await retry().boundingBox();
        check('Retry uses content width instead of a page-wide action '+suffix,retrySize.width < width * .65);
        check('List never exposes stale grade or diagnostic text '+suffix,!(await page.locator('body').innerText()).includes('과거비공개점수') && !(await page.locator('body').innerText()).includes('이전 공개 상태로 대체'));
        await shot('list-unavailable');
        state.listRecovered=true;
        await retry().click();
        await page.getByRole('button',{name:'결과 2',exact:true}).waitFor();
        check('A successful list retry removes the warning '+suffix,await warning().count() === 0);
        await page.getByRole('button',{name:'전체 4',exact:true}).click();
        check('Retry restores formerly unavailable result link '+suffix,
            await page.getByRole('link',{name:/공개 확인 평가 .* · 내 결과 보기$/}).isVisible());
        await shot('list-recovered');
        await open(11);
        await page.getByRole('button',{name:'평가 시작',exact:true}).waitFor();
        check('Assigned evaluation can start despite unknown result '+suffix,await page.getByRole('button',{name:'평가 시작',exact:true}).isEnabled());
        await page.getByRole('button',{name:'평가 시작',exact:true}).click();
        const answer = page.getByRole('textbox',{name:'나의 답변',exact:true});
        await answer.waitFor();
        check('Publication failure does not block the actual first question '+suffix,await answer.getAttribute('readonly') === null);
        await answer.fill('사진을 공유할 범위를 먼저 확인하겠습니다.');
        await shot('live-unavailable');
        await open(12);
        await page.getByRole('button',{name:'평가 이어하기',exact:true}).click();
        await answer.waitFor();
        await answer.fill('전송하지 않은 초안은 그대로 보존합니다.');
        check('Ongoing evaluation remains editable during publication failure '+suffix,await answer.getAttribute('readonly') === null);
        await page.reload();
        await page.getByRole('button',{name:'평가 이어하기',exact:true}).click();
        await answer.waitFor();
        check('Opening a delayed result never clears an ongoing learner draft '+suffix,await answer.inputValue() === '전송하지 않은 초안은 그대로 보존합니다.');
        await open(14);
        await warning().waitFor();
        check('Unknown completed result exposes no score '+suffix,await page.locator('.ojei-score').count() === 0);
        check('Unknown publication cannot bypass the gate through the report module '+suffix,
            await page.evaluate(()=>window.essayDocumentCalls.length) === 0 && await page.getByText('공개된 보고서',{exact:true}).count() === 0);
        const top = await page.evaluate(() => scrollY);
        check('Opening a delayed result does not scroll away from its heading '+suffix,top === 0);
        await shot('session-unavailable');
        state.sessionRecovered=true;
        const postsBefore = state.calls.filter(call=>call.method==='POST').length;
        await retry().click();
        await page.locator('.ojei-score').getByText('8 / 10점',{exact:true}).waitFor();
        check('A session retry restores only the current published score '+suffix,await warning().count() === 0);
        check('Report module runs only after a confirmed publication recovery '+suffix,
            JSON.stringify(await page.evaluate(()=>window.essayDocumentCalls)) === '[14]');
        check('Publication retry is read-only and never resends an answer '+suffix,state.calls.filter(call=>call.method==='POST').length===postsBefore);
        await shot('session-recovered');
        const passwordError = {code:'essay_account_password_change_required',message:'비밀번호를 변경한 뒤 평가를 이용해 주세요.',
            data:{status:403,reason:'account_password_change_required',action:{label:'비밀번호 변경',href:'/user-settings#account-password'}}};
        state.accountError=passwordError;
        await page.goto('https://publication.test/student');
        const accountAction=page.locator('[data-ojei-account-action]');
        await accountAction.waitFor();
        check('Account restriction shows the precise password requirement '+suffix,await page.getByText(passwordError.message,{exact:true}).isVisible());
        check('Account restriction links to the actual password section '+suffix,await accountAction.getAttribute('href')==='https://publication.test/user-settings#account-password');
        check('Account restriction does not expose any evaluation or grade '+suffix,await page.locator('.ojei-task,.ojei-score').count()===0);
        check('Account recovery actions use content width '+suffix,(await accountAction.boundingBox()).width<width*.7);
        check('Account actions are separated from the error notice '+suffix,await page.evaluate(()=>{
            const notice=document.querySelector('.ojei-notice').getBoundingClientRect(),actions=document.querySelector('.ojei-notice-actions').getBoundingClientRect();
            return actions.top-notice.bottom>=8;
        }));
        await shot('account-password-required');
        state.accountError=null;
        await page.getByRole('button',{name:'다시 불러오기',exact:true}).click();
        await page.getByRole('button',{name:'전체 4',exact:true}).click();
        check('Clearing the real account requirement restores the list and removes obsolete actions '+suffix,await accountAction.count()===0&&await page.locator('.ojei-task').count()===4);
        state.sessionError=passwordError;
        await open(14);
        await accountAction.waitFor();
        check('Direct evaluation opening gets the same account recovery action '+suffix,await accountAction.getAttribute('href')==='https://publication.test/user-settings#account-password');
        state.sessionError=null;
        await page.getByRole('button',{name:'다시 불러오기',exact:true}).click();
        await page.locator('.ojei-score').waitFor();
        check('A successful direct retry removes account recovery controls '+suffix,await accountAction.count()===0);
        state.accountError={...passwordError,data:{status:403,action:{label:'외부 링크',href:'https://untrusted.test/user-settings'}}};
        await page.goto('https://publication.test/student');
        await page.getByRole('button',{name:'다시 불러오기',exact:true}).waitFor();
        check('An external account action is never rendered '+suffix,await accountAction.count()===0&&await page.getByRole('link',{name:'외부 링크',exact:true}).count()===0);
        results.scenarios.push({width,theme,status:'passed',calls:state.calls});
    } catch (error) {
        results.scenarios.push({width,theme,status:'failed',calls:state.calls});
        await page.screenshot({path:path.join(out,'failure-'+suffix+'.png'),fullPage:true}).catch(()=>{});
        throw error;
    } finally { await context.close(); }
}
let browser;
(async () => {
    browser=await chromium.launch({headless:true,executablePath:process.env.CHROMIUM_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe'});
    for(const width of [1440,390]) for(const theme of ['light','dark']) await run(browser,width,theme);
    check('No uncaught learner application exceptions',results.pageErrors.length === 0);
    results.status='passed';
    console.log('Publication recovery browser: '+results.checks.length+' checks passed.');
})().catch(error => { results.status='failed';results.error=String(error.stack || error);process.exitCode=1;console.error(error);})
    .finally(async () => { if(browser) await browser.close();fs.writeFileSync(path.join(out,'results.json'),JSON.stringify(results,null,2)+'\n'); });
