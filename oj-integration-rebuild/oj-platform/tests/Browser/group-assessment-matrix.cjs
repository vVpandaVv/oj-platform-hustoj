'use strict';

// Native group handlers, isolated PHP fixtures and the platform stylesheet; no production login.
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(__dirname, '../..');
const html = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php', ['-r',
    "require 'tests/Unit/group-workspace-matrix.php'; echo json_encode(compact('first','next','last','learner'),JSON_THROW_ON_ERROR);"
], {cwd:root, encoding:'utf8'}).trimEnd().split(/\r?\n/).pop());
const css = readFileSync(path.join(root,'resources/ui/css/oj-ui-system.css'),'utf8');

(async () => {
    const browser = await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
    try {
        for (const width of [320,390,768,1440]) {
            const page = await browser.newPage({viewport:{width,height:850}});
            await page.route('http://group.test/**', route => {
                const url = new URL(route.request().url());
                const body = url.pathname === '/learner' ? html.learner :
                    Number(url.searchParams.get('matrix_students')) > 0 ? html.last :
                    Number(url.searchParams.get('matrix_activities')) > 0 ? html.next : html.first;
                return route.fulfill({contentType:'text/html; charset=utf-8',body:
                    '<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1"><style>'+css+'</style><main class="ojp-app">'+body+'</main>'});
            });
            await page.goto('http://group.test/oj-console/groups/7/submissions');
            await page.addScriptTag({path:path.join(root,'resources/ui/js/oj-ui.js')});
            const matrix = page.getByRole('table',{name:'학생별 평가 상태와 점수'});
            assert.equal(await matrix.getByRole('columnheader').count(),6);
            assert.equal(await matrix.getByRole('rowheader').count(),20);
            const columns = page.locator('.ojp-matrix-tools details');
            await columns.locator('summary').click();
            const choices = columns.getByRole('link');
            assert.equal(await choices.count(),5);
            const target = await choices.last().getAttribute('href');
            await choices.last().click();
            assert.equal(await page.locator(target).evaluate(el=>el.tagName), 'TH');
            assert.equal(await columns.evaluate(el=>el.open),false);
            assert.ok(await matrix.getByText('평가 대상 기록 없음',{exact:true}).count()>0);
            assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
            if (width===390) assert.ok(await matrix.evaluate(el=>el.parentElement.scrollWidth>el.parentElement.clientWidth));
            await matrix.getByRole('link',{name:'평가 상세'}).first().click();
            assert.match(await page.locator(':target').innerText(),/구현: 0\/5/);
            assert.equal(await page.getByRole('link',{name:'다음 평가 열'}).count(),0);
            await matrix.getByRole('columnheader').last().scrollIntoViewIfNeeded();
            if (width===390) assert.ok(await matrix.evaluate(t=>t.parentElement.scrollLeft>0 && Math.abs(t.rows[1].cells[0].getBoundingClientRect().left-t.parentElement.getBoundingClientRect().left)<3));
            await matrix.getByText('공개 · 7/10점',{exact:false}).waitFor();
            await page.goto('http://group.test/oj-console/groups/7/submissions');
            await page.getByRole('link',{name:'다음 학생'}).click();
            await matrix.getByRole('rowheader',{name:'학생45'}).waitFor();
            await page.goto('http://group.test/learner');
            assert.equal(await matrix.count(),0);
            assert.equal(await page.getByRole('list',{name:'내 평가 기록'}).count(),1);
            await page.close();
        }
        console.log('Group matrix: five column destinations, teacher navigation, detail, width and student isolation passed (320/390/768/1440px).');
    } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exitCode=1; });
