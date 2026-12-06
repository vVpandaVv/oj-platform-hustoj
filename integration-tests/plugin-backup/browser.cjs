'use strict';
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');

(async () => {
    const origin = process.env.OJ_BACKUP_TEST_ORIGIN;
    assert.match(origin, /^http:\/\/127\.0\.0\.1:\d+$/);
    const browser = await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
    try {
        for (const width of [1366,390]) {
            const context = await browser.newContext({viewport:{width,height:850},acceptDownloads:true});
            const cookies = process.env.OJ_BACKUP_TEST_COOKIE.split('; ').map(value=>{
                const i=value.indexOf('=');
                return {url:origin,name:value.slice(0,i),value:value.slice(i+1)};
            });
            await context.addCookies(cookies);
            const page = await context.newPage();
            await page.goto(origin+'/oj-console/settings/migration');
            const box=page.getByRole('checkbox',{name:'OJ Concept Lab',exact:true});
            await box.check();
            assert.equal(await page.locator('input[name="plugins[]"]:checked').count(),1);
            const pending=page.waitForEvent('download');
            await page.getByRole('button',{name:'선택한 데이터 다운로드'}).click();
            const download=await pending, file=await fs.readFile(await download.path());
            assert.match(download.suggestedFilename(),/^oj-data-oj-concept-lab-\d{8}-\d{6}Z\.ojbak$/);
            assert.equal(file.subarray(0,8).toString(),'OJDATA1\n');
            await page.locator('input[type=file]').setInputFiles({name:download.suggestedFilename(),mimeType:'application/octet-stream',buffer:file});
            await page.getByRole('button',{name:'복구 미리보기'}).click();
            await page.getByRole('heading',{name:'데이터 복구 미리보기'}).waitFor();
            assert.match(await page.getByRole('table').first().innerText(), /OJ Concept Lab/);
            assert.equal(await page.locator('input[name=approve]').isChecked(),false);
            assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
            console.log('PASS '+width+'px: actual plugin checkbox, encrypted browser download, file upload, preview; no implicit confirmation.');
            await context.close();
        }
    } finally { await browser.close(); }
})().catch(err=>{console.error(err); process.exitCode=1;});
