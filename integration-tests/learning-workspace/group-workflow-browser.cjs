'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const {readFileSync} = require('node:fs');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const screens = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php', [
    path.join(__dirname, 'group-workflow-browser-fixture.php')
], {encoding:'utf8'}).trimEnd().split('\n').at(-1));
const base = 'http://fixture.invalid';
const css = readFileSync(path.join(__dirname, '../../oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css'), 'utf8');

(async () => {
    const browser = await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
    try {
        assert.equal(screens.denied, 403);
        for (const width of [1366, 390]) {
            const page = await browser.newPage({viewport:{width, height:820}});
            await page.route('**/*', route => {
                const p = new URL(route.request().url()).pathname;
                const content = {'/oj-console/groups/7/submissions':screens.status,
                    '/oj-console/groups/7/gradebook':screens.gradebook, '/groups/7':screens.student}[p];
                const body = content ? '<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'+css+'</style><main>'+content+'</main></html>' : '';
                return route.fulfill({status:content ? 200 : 404, contentType:'text/html; charset=utf-8', body});
            });
            await page.goto(base+'/oj-console/groups/7/submissions');
            assert.ok(await page.getByRole('heading', {name:'평가 활동 제출 현황'}).isVisible());
            const dimensions=await page.evaluate(()=>({
                viewport:document.documentElement.clientWidth, page:document.documentElement.scrollWidth,
                dates:[...document.querySelectorAll('.ojp-filter-bar input[type=date]')].map(e=>e.getBoundingClientRect().right)
            }));
            assert.ok(dimensions.dates.length===2 && dimensions.page<=dimensions.viewport+1
                && dimensions.dates.every(right=>right<=dimensions.viewport+1),JSON.stringify(dimensions));
            assert.ok(!/비공개-루브릭-검사|assessment_excel|17\/20/.test(await page.content()));
            const groupMenu = page.locator('.ojp-workbar-switch').filter({
                has: page.locator('nav[aria-label="그룹 메뉴"]')
            });
            await groupMenu.locator('summary').click();
            await page.getByRole('link', {name:'그룹 성적표',exact:true}).click();
            assert.ok(await page.getByRole('heading',{name:'학생별 평가 현황'}).isVisible());
            assert.ok((await page.content()).includes('비공개-루브릭-검사'));
            const details = page.locator('details.ojp-assessment-export');
            assert.equal(await details.getAttribute('open'), null);
            await page.getByRole('link',{name:'평가 상세',exact:true}).first().click();
            await page.getByRole('cell',{name:/비공개-루브릭-검사/}).waitFor({state:'visible'});
            await page.goto(base+'/groups/7');
            assert.ok(await page.getByRole('list',{name:'내 평가 기록'}).getByText('결과 미공개').isVisible());
            assert.ok(!(await page.content()).includes('비공개-루브릭-검사'));
            await page.close();
        }
        console.log('Teacher status -> gradebook and student private results: desktop and mobile OK.');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
