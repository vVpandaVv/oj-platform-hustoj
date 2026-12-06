const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { chromium } = require('playwright');
const plugin = path.resolve(__dirname, '..');
const platform = path.resolve(plugin, '../oj-integration-rebuild/oj-platform/resources/ui/js/oj-ui.js');
const html = spawnSync(process.env.PHP_BINARY || 'D:/php/php.exe', [path.join(__dirname, 'render-fixture.php'), 'student'], {encoding:'utf8'});
assert.equal(html.status, 0, html.stderr);

(async () => {
    const browser = await chromium.launch({channel:'chrome', headless:true});
    try {
        const page = await browser.newPage();
        await page.route('https://board.test/**', async route => {
            const p = new URL(route.request().url()).pathname;
            if (p === '/') { return route.fulfill({contentType:'text/html', body:html.stdout.replace('<head>', '<head><script src="/sdk.js"></script><script src="/observe.js"></script>')}); }
            if (p === '/sdk.js') { return route.fulfill({path:platform,contentType:'text/javascript'}); }
            if (p === '/observe.js') { return route.fulfill({contentType:'text/javascript',body:'const connect=OJP.chatContext.connect; OJP.chatContext.connect=(n,s,c)=>{window.capture=c; return connect(n,s,c);};'}); }
            if (p === '/api/sessions/assigned') { return route.fulfill({json:{items:[]}}); }
            if (/^\/api\/sessions\/ABC123(?:\/join)?$/.test(p)) {
                return route.fulfill({json:{sessionId:19,status:'active',toolType:'whiteboard',role:'participant',
                    state:{revision:1,currentPage:1,pages:[{elements:[{type:'text',text:'OTHER PAGE'}]},
                        {elements:[{type:'text',text:'visible note'},{type:'stroke',text:'PRIVATE STROKE'}]}]}}});
            }
            if (p.startsWith('/teaching-tools/resources/')) { return route.fulfill({path:path.join(plugin,p.slice('/teaching-tools/'.length))}); }
            return route.fulfill({status:404,json:{}});
        });
        await page.goto('https://board.test/');
        await page.locator('[data-field="code"]').fill('ABC123');
        await page.locator('[data-field="code"]').press('Enter');
        await page.waitForSelector('[data-ojp-chat-context]',{state:'attached'});
        const read = await page.evaluate(() => ({
            selection: JSON.parse(document.querySelector('[data-ojp-chat-context]').getAttribute('data-ojp-chat-context')),
            fields: window.capture(),
        }));
        assert.equal(read.selection.resource_id,'19');
        assert.deepEqual(read.fields,{text:'visible note'});
        await page.locator('[data-action="leave-session"]').click();
        assert.equal(await page.locator('[data-ojp-chat-context]').count(),0);
        assert.equal(await page.evaluate(()=>{try {window.capture();return false;}catch{return true;}}),true);
        console.log('Board chat: active student, current page text, no join code, and disconnect verified in Chromium.');
    } finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exitCode=1;});
