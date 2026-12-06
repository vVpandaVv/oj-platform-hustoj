'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');

(async () => {
    const browser = await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
    try {
        for (const width of [375, 768, 1280]) {
            const page = await browser.newPage({viewport:{width,height:800}});
            await page.setContent('<main class="ojp-app"><div class="ojp-table-wrap"><table class="ojp-table"><thead><tr>'
                + Array.from({length:7}, (_,i) => '<th>'+(i===6?'<span class="ojp-visually-hidden">관리</span>':'자료')+'</th>').join('')
                + '</tr></thead><tbody><tr>'+ '<td>자료</td>'.repeat(6)+'<td><button>수정</button></td></tr></tbody></table></div></main>');
            await page.addStyleTag({path:path.resolve(__dirname,'../../oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css')});
            assert.equal(await page.getByRole('columnheader',{name:'관리'}).count(),1);
            await page.getByRole('button',{name:'수정'}).focus();
            assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth), 'only the table should scroll at '+width);
            if(width===375) assert.ok(await page.locator('.ojp-table-wrap').evaluate(e=>e.scrollLeft>0));
            await page.close();
        }
        console.log('Table scroll, keyboard access and screen-reader column label passed at 375/768/1280px.');
    } finally { await browser.close(); }
})().catch(error=>{ console.error(error); process.exitCode=1; });
