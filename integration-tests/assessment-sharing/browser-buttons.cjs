'use strict';
const assert = require('node:assert/strict');
const {spawn, execFileSync} = require('node:child_process');
const {once} = require('node:events');
const {mkdtemp, readFile, rm} = require('node:fs/promises');
const {tmpdir} = require('node:os');
const net = require('node:net');
const http = require('node:http');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const {createAdapter} = require('../../oj-code-arena/game-server/src/realtime-adapter');
const root = path.resolve(__dirname,'../..');
const php = process.env.PHP_BINARY || (process.platform==='win32' ? 'D:/php/php.exe' : 'php');
const tt = '/oj-console/addons/teaching-tools/';
const arena = '/oj-console/addons/oj-code-arena';

async function main() {
    const dir = await mkdtemp(path.join(tmpdir(),'sharing-ui-'));
    const socket = net.createServer().listen(0,'127.0.0.1');
    await once(socket,'listening');
    const address = '127.0.0.1:'+socket.address().port;
    await new Promise(resolve=>socket.close(resolve));
    const base = 'http://'+address;
    const rooms=new Map();
    const adapter=createAdapter({app:{id:'oj-code-arena',path:'/arena',secret:'a'.repeat(48),env:{}},rooms:{channel:()=>rooms}});
    const engine=http.createServer((req,res)=>adapter.http(req,res,req.url,adapter.status));
    engine.listen(0,'127.0.0.1');await once(engine,'listening');
    const server = spawn(php,['-d','extension=zip','-d','extension=openssl','-d','extension=pdo_sqlite','-S',address,path.join(__dirname,'http-fixture.php')],{
        windowsHide:true,env:{...process.env,OJ_SHARE_TEST_DIR:dir,OJ_SHARE_BROWSER_QA:'1',OJ_SHARE_ENGINE_URL:'http://127.0.0.1:'+engine.address().port},stdio:['ignore','ignore','pipe'],
    });
    let browser,logs='';
    const diagnostics=[];
    server.stderr.on('data',s=>{logs+=s;});
    try {
        for(let i=0;i<60;i++) {try {await fetch(base+'/count');break;}catch {await new Promise(r=>setTimeout(r,50));}}
        const seed = await fetch(base+'/seed-browser',{headers:{'X-Teacher':'1'}});
        assert.equal(seed.status,200,await seed.text());
        browser = await chromium.launch({headless:true,executablePath:process.env.CHROME_PATH || undefined});
        async function teacher(id) {
            const page = await browser.newPage({extraHTTPHeaders:{'X-Teacher':String(id)}});
            page.on('pageerror',e=>diagnostics.push(e.message));
            page.on('response',async r=>{
                if (r.status()>=400 || r.url().includes('/assessment-designs/') || r.url().endsWith('/action') && r.headers()['content-type']?.includes('json')) {
                    diagnostics.push([r.url(),r.status(),(await r.text().catch(()=>'' )).slice(0,1100)]);
                }
            });
            page.setDefaultTimeout(6500);
            await page.route('**/*', async route=>{
                const pathname=new URL(route.request().url()).pathname.replace(/^\/primary\//,'/');
                if (pathname.startsWith(tt)) {
                    const tool=pathname.slice(tt.length);
                    const body=execFileSync(php,[path.join(root,'teaching-tools/tests/render-fixture.php'),tool],{encoding:'utf8'});
                    return route.fulfill({contentType:'text/html; charset=utf-8',body});
                }
                if (pathname===arena) {
                    const scripts=['arena-net','arena-look','teacher'].map(name=>'<script src="/oj-code-arena/resources/js/'+name+'.js"></script>').join('');
                    const body='<meta charset="utf-8"><script src="/share.js" data-endpoint="/action" data-nonce="fixture-nonce"></script><main data-oca-teacher data-config=\'{"restUrl":"/arena","nonce":"test"}\'></main>'+scripts;
                    return route.fulfill({contentType:'text/html',body});
                }
                if (pathname==='/share.js' || /^\/(?:teaching-tools|oj-code-arena)\/resources\/js\/[\w-]+\.js$/.test(pathname)) {
                    const file=pathname==='/share.js'?'oj-integration-rebuild/oj-platform/resources/ui/js/assessment-share.js':pathname.slice(1);
                    return route.fulfill({contentType:'application/javascript',body:await readFile(path.join(root,file))});
                }
                if (pathname.endsWith('.css')) return route.fulfill({contentType:'text/css',body:''});
                await route.continue();
            });
            return page;
        }
        const a=await teacher(1), b=await teacher(2);
        async function saveDesign(page) {
            await page.locator('[data-design-save]').click();
            await page.waitForSelector('[data-design-download]:enabled');
            return page.locator('[data-assessment-designs] select').inputValue();
        }
        async function download(page,button) {
            const [file] = await Promise.all([page.waitForEvent('download'),page.locator(button).click()]);
            const target=path.join(dir,Math.random().toString(36).slice(2)+'.zip');
            await file.saveAs(target);
            assert.equal((await readFile(target)).subarray(0,2).toString(),'PK');
            return target;
        }
        async function upload(page,kind,file) {
            const [chooser]=await Promise.all([page.waitForEvent('filechooser'),page.locator('[data-oj-share-kind="'+kind+'"]:not([data-oj-share-ref])').click()]);
            await Promise.all([page.waitForURL(u=>u.searchParams.has('design')),chooser.setFiles(file)]);
            return new URL(page.url()).searchParams.get('design');
        }
        await a.goto(base+tt+'quiz');
        await a.locator('[data-field=question]').fill('공개 전에 확인할 대상은 누구인가요?');
        await a.locator('[data-action=add-option]').click();
        await a.locator('.htt-quiz-option-input').nth(1).fill('당사자');
        await a.locator('.htt-quiz-option-input').nth(2).fill('모든 사람');
        await a.locator('[data-field=graded]').check();
        await a.locator('.htt-quiz-correct-radio').nth(1).check();
        await a.locator('[name=htt-quiz-mode][value=live]').check();
        const quiz=await saveDesign(a);
        const quizFile=await download(a,'[data-design-download]');
        await b.goto(base+tt+'quiz');
        const quizCopy=await upload(b,'teaching-tools-quiz',quizFile);
        assert.notEqual(quizCopy,quiz);
        await b.waitForSelector('[data-design-download]:enabled');
        assert.equal(await b.locator('.htt-quiz-option-input').first().inputValue(),'당사자');
        assert.equal(await b.locator('.htt-quiz-correct-radio').first().isChecked(),true);
        assert.equal(await b.locator('[name=htt-quiz-mode][value=live]').isChecked(),true);
        await a.goto(base+tt+'timeattack');
        await a.locator('[data-action=search-problem]').click();
        await a.locator('[data-field=problem-results] button').click();
        await a.locator('[data-field=minutes]').fill('17');
        await a.locator('[name=htt-timeattack-mode][value=live]').check();
        const timed=await saveDesign(a);
        const timedFile=await download(a,'[data-design-download]');
        await b.goto(base+tt+'timeattack');
        await upload(b,'teaching-tools-timeattack',timedFile);
        await b.waitForSelector('[data-design-download]:enabled');
        assert.equal(await b.locator('[data-field=minutes]').inputValue(),'17');
        assert.equal(await b.locator('[name=htt-timeattack-mode][value=live]').isChecked(),true);
        assert.match(await b.locator('[data-field=selected-problems]').innerText(),/2[. ]+합/);
        await a.goto(base+tt+'operations');
        for (const [text,ref] of [['동의 확인','quiz:'+quiz],['값 계산','timeattack:'+timed]]) {
            await a.locator('[data-field=agenda-input]').fill(text);
            await a.locator('[data-field=agenda-input]').press('Enter');
            await a.getByLabel(text+'에 사용할 평가').selectOption(ref);
        }
        await a.locator('[data-field=template-name]').fill('전체 수업안');
        await a.locator('[data-action=template-save]').click();
        const planFile=await download(a,'[data-action=template-download]');
        await b.goto(base+tt+'operations');
        await upload(b,'teaching-tools-lesson',planFile);
        await b.waitForSelector('[data-field=agenda-list] a');
        assert.equal(await b.locator('[data-field=template-name]').inputValue(),'전체 수업안');
        const links=await b.getByText('평가 열기',{exact:true}).evaluateAll(es=>es.map(e=>e.href));
        assert.equal(links.length,2);
        assert.notEqual(new URL(links[0]).searchParams.get('design'),quiz);
        assert.notEqual(new URL(links[1]).searchParams.get('design'),timed);
        await b.getByText('평가 열기',{exact:true}).nth(1).click();
        await b.waitForSelector('[data-design-download]:enabled');
        assert.match(await b.locator('[data-field=selected-problems]').innerText(),/3[. ]+합/);
        await a.goto(base+arena);
        const arenaFile=await download(a,'[data-oj-share-ref="session:1"]');
        await b.goto(base+arena);
        const design=await upload(b,'oj-code-arena',arenaFile);
        await b.waitForSelector('option:checked[value="'+design+'"]',{state:'attached'});
        assert.equal(await b.locator('.oca-session').count(),0);
        assert.equal(await b.locator('[name=title]').inputValue(),'선택 단원');
        assert.match(await b.locator('[data-oca-new]').innerText(),/일반 1문제 · 보스 1문제/);
        const delivered=b.waitForResponse(r=>r.url().endsWith('/ticket'));
        await b.getByRole('button',{name:'만들기',exact:true}).click();
        assert.equal((await delivered).status(),200);
        const game=rooms.get('c2');
        assert.ok(game);
        assert.deepEqual(game.problems.normal.map(p=>p.code),['print(1)']);
        assert.equal(game.addBot(1).ok,true);
        assert.equal(game.start().ok,true);
        assert.deepEqual(game.round.codes,['print(1)']);
        assert.deepEqual(game.round.bossQueue[0].answers,['3']);
        console.log('Chrome UI: quiz grading and live mode, timed problem remapping, both nested lesson activities, and private Arena draft -> session -> game engine passed.');
    } catch (e) {
        console.error(logs.split('\n').filter(s=>s.includes('Fatal') || s.includes('Warning')).slice(-7), diagnostics.slice(-12));
        for (const c of browser?.contexts() || []) for (const p of c.pages()) console.error(p.url(),await p.locator('body').innerText().then(s=>s.slice(0,250)).catch(()=>''),await p.evaluate(()=>[document.readyState,typeof window.HttAssessmentDesign,typeof window.OJAssessmentShare]).catch(()=>[]));
        throw e;
    }
    finally {if (browser) await browser.close();const done=once(server,'close');server.kill();await done;adapter.close();await new Promise(resolve=>engine.close(resolve));await rm(dir,{recursive:true,force:true});}
}
main().catch(e=>{console.error(e);process.exitCode=1;});
