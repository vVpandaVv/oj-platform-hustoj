'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const php = process.env.PHP_BINARY || 'php';
const args = process.env.PHP_EXTENSION_DIR ? ['-d', 'extension_dir='+process.env.PHP_EXTENSION_DIR, '-d', 'extension=pdo_sqlite'] : [];
const screens = JSON.parse(execFileSync(php, [...args, path.join(__dirname,'worksheet-matrix-fixture.php'),'31','--html'],
    {encoding:'utf8', maxBuffer:4*1024*1024}).trimEnd().split('\n').at(-1));
const css = readFileSync(path.join(__dirname,'../../oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css'),'utf8');
const origin = 'http://fixture.invalid';
const gradebook = '/oj-console/groups/7/gradebook';

(async () => {
    const browser = await chromium.launch({headless:true, executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
    try {
        for (const width of [1366,390]) {
            const context = await browser.newContext({viewport:{width,height:840},serviceWorkers:'block'});
            const page = await context.newPage();
            const external = [];
            await context.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.origin !== origin) { external.push(url.origin); return route.abort(); }
                const part = url.pathname === gradebook ? (url.searchParams.get('matrix_size')==='40' ? screens.size40 : screens.pages[Number(url.searchParams.get('matrix_students') || 0)])
                    : url.pathname === '/groups/7' ? screens.student : url.pathname === '/oj-console/groups/7/submissions' ? screens.status : null;
                return route.fulfill({status:part ? 200 : 404, contentType:'text/html; charset=utf-8',
                    body:part ? '<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'
                        +css+'</style><main>'+part+'</main></html>' : ''});
            });
            await page.goto(origin+gradebook);
            const matrix = page.locator('#assessment-matrix');
            const seen = new Set();
            for (let p=0;p<2;++p) {
                const actual = await matrix.locator('table').evaluate(table => ({
                    titles:[...table.tHead.rows[0].cells].slice(1).map(cell => cell.querySelector('p').firstChild.textContent),
                    rows:[...table.tBodies[0].rows].map(tr => [tr.cells[0].textContent,...[...tr.cells].slice(1).map(cell => {
                        const [source, detail] = cell.querySelectorAll('a');
                        const record = detail && document.getElementById(detail.hash.slice(1));
                        return {score:cell.firstChild.textContent, id:source && new URL(source.href).searchParams.get('assignment_id'),
                            detail:record && [...record.cells].map(td => td.textContent)};
                    })])
                }));
                assert.deepEqual(actual.titles,['활동지 1','활동지 2']);
                assert.equal(actual.rows.length,p===0?20:11);
                for (const [j,[name,...cells]] of actual.rows.entries()) {
                    const i = p*20+j;
                    assert.equal(name,'학생'+(1001+i));
                    assert.equal(cells.length,2);
                    for (const [a,cell] of cells.entries()) {
                        const score = i+37*a;
                        assert.equal(cell.score,'확정 · 비공개 · '+score+'/100점');
                        assert.equal(cell.id,String(a+1).padStart(26,'0'));
                        assert.ok(cell.detail.includes(name) && cell.detail.includes(actual.titles[a])
                            && cell.detail.includes('교사 전용 기준: '+score+'/100'), 'Wrong detail target for '+name+'/'+a);
                        seen.add(name+'/'+cell.id);
                    }
                }
                if (p===0) { await matrix.getByRole('link',{name:'다음 학생'}).click(); }
            }
            assert.equal(seen.size,62);
            assert.equal(await matrix.getByRole('link',{name:'다음 학생'}).count(),0);
            await matrix.getByLabel('페이지당 학생 수').selectOption('40');
            await matrix.getByRole('button',{name:'적용',exact:true}).click();
            assert.equal(new URL(page.url()).searchParams.has('matrix_students'),false);
            assert.equal(await matrix.getByLabel('페이지당 학생 수').inputValue(),'40');
            assert.equal(await matrix.locator('tbody tr').count(),31);
            assert.equal(await matrix.getByRole('link',{name:'다음 학생'}).count(),0);
            assert.equal(await matrix.locator('th[scope=row]').first().textContent(),'학생1001');
            assert.equal(await matrix.locator('th[scope=row]').last().textContent(),'학생1031');
            await page.goto(origin+'/oj-console/groups/7/submissions');
            assert.equal(await page.locator('#group-submission-status tbody tr').count(),25);
            assert.doesNotMatch(await page.content(),/교사 전용 기준|assessment_excel|확정 · 비공개|\/100점/);
            await page.goto(origin+'/groups/7');
            const student = page.getByRole('list',{name:'내 평가 기록'});
            assert.deepEqual(await student.getByRole('link').allTextContents(), ['활동지 1','활동지 2']);
            assert.equal(await student.getByText('결과 미공개',{exact:true}).count(),2);
            assert.doesNotMatch(await page.content(),/교사 전용 기준|assessment_excel|확정 · 비공개|\/100점|oj-console|학생10\d\d/);
            assert.deepEqual(external,[]);
            console.log('Headless Chromium '+browser.version()+' '+width+'px: 20+11 students, 62 scores and detail targets; status and student privacy passed.');
            await context.close();
        }
    } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exitCode=1; });
