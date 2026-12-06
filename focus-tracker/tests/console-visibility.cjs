const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require('playwright');

(async () => {
    const browser = await chromium.launch({channel: 'chrome', headless: true});
    try {
        const page = await browser.newPage();
        await page.setContent('<main class="ftk-console" data-ftk-dashboard><section class="ftk-section ojp-card" hidden></section><section class="ftk-statistics"><div class="ftk-statistics-toolbar" hidden></div></section><button class="ojp-button" hidden>취소</button></main>');
        const common = path.resolve(__dirname, '../../oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css');
        const local = ['console','statistics'].map(name => path.resolve(__dirname,'../resources/css/'+name+'.css'));
        for (const order of [[common,...local],[...local,common]]) {
            await page.locator('style').evaluateAll(styles => styles.forEach(style => style.remove()));
            for (const file of order) await page.addStyleTag({path:file});
            const states = await page.locator('[hidden]').evaluateAll(elements => elements.map(el => {
                const before = getComputedStyle(el).display;
                el.hidden = false;
                const after = getComputedStyle(el).display;
                el.hidden = true;
                return [before,after,getComputedStyle(el).display];
            }));
            assert.equal(states.length,3);
            for (const [before,after,again] of states) {
                assert.equal(before,'none'); assert.notEqual(after,'none'); assert.equal(again,'none');
            }
        }
        console.log('Focus console: card, toolbar and button toggle in both stylesheet orders.');
    } finally { await browser.close(); }
})().catch(err => { console.error(err); process.exitCode = 1; });
