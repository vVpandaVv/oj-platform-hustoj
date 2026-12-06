'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(__dirname,'../..');
const phpArgs = process.env.PHP_EXTENSION_DIR ? ['-d','extension_dir='+process.env.PHP_EXTENSION_DIR,'-d','extension=pdo_sqlite'] : [];
const output = execFileSync(process.env.PHP_BINARY || 'php',
    [...phpArgs,'tests/Integration/class-rubric-library.php','--browser'],{cwd:root,encoding:'utf8'}).trimEnd().split(/\r?\n/);
const fixture = JSON.parse(output.pop());

(async () => {
    const browser = await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
    try {
        const page = await browser.newPage();
        let posted;
        await page.route('http://classes.test/**', route => {
            const url = new URL(route.request().url());
            if (url.pathname === '/editor.js') return route.fulfill({contentType:'application/javascript',body:readFileSync(path.join(root,'resources/features/class-problem-assessment/editor.js'),'utf8')});
            if (url.searchParams.get('rubric_library') === 'problems') return route.fulfill({json:{
                problems:[101,102,103,104].map(id=>({id,title:'#'+id,from:id===104?'2099-01-01T00:00:00':null,until:null})),
                courseCount:5,visibleCount:4,bundles:fixture.bundles?[{title:'알고리즘 묶음',problems:[101,102]}]:[]
            }});
            if (url.searchParams.has('rubric_library')) return route.fulfill({json:fixture.page});
            if (url.pathname === '/save') {
                posted = JSON.parse(new URLSearchParams(route.request().postData()).get('definition'));
                return route.fulfill({body:'saved'});
            }
            return route.fulfill({contentType:'text/html; charset=utf-8',body:fixture.html});
        });
        await page.goto('http://classes.test/oj-console/classes/1/progress');
        await page.getByText('평가 기준과 문제 배정',{exact:true}).click();
        const form = page.locator('[data-class-rubric]');
        await form.getByLabel('평가 범위').selectOption('grouped');
        await form.getByRole('button',{name:'보관한 루브릭 보기'}).click();
        await form.getByLabel('보관한 루브릭 항목').selectOption('0');
        await form.getByRole('button',{name:'이 기준에 적용'}).click();
        assert.equal(await form.getByLabel('기준 이름').inputValue(),'문제해결');
        assert.equal(await form.getByLabel('최소 해결 수').first().inputValue(),'');
        assert.deepEqual(await form.getByLabel('점수',{exact:true}).evaluateAll(nodes=>nodes.map(n=>n.value)),['2','5']);
        await form.getByLabel('문제 묶음').selectOption(fixture.bundles?'1':'0');
        await form.getByRole('button',{name:'묶음 일괄 배정'}).click();
        const assignments=form.locator('[data-problems] select');
        assert.equal(await assignments.nth(0).inputValue(),'0');
        assert.equal(await assignments.nth(2).inputValue(),fixture.bundles?'':'0');
        await assignments.nth(2).selectOption('practice');
        assert.match(await form.locator('[data-count]').textContent(),/평가 2개 · 연습 1개 · 미배정 0개/);
        await form.getByLabel('인정 마감').fill('2028-12-31T23:59');
        await form.getByRole('button',{name:'작업본 문제 목록 새로고침'}).click();
        await form.getByText('수업 문제 5개 · 비공개 1개 · 기간 외 1개 · 인정 기간 대상 3개',{exact:true}).waitFor();
        assert.equal(await form.locator('[data-problems] select').nth(2).inputValue(),'practice');
        for (const [i,min,max] of [[0,'0','1'],[1,'2','2']]) {
            await form.getByLabel('최소 해결 수').nth(i).fill(min);
            await form.getByLabel('최대 해결 수').nth(i).fill(max);
        }
        await form.getByText('해결 수별 점수 미리보기',{exact:true}).click();
        await form.getByLabel('문제해결 예시 해결 수').fill('1');
        assert.match(await form.locator('[data-preview]').textContent(),/예시 합계 2 \/ 5점/);
        await form.getByLabel('문제해결 예시 해결 수').fill('2');
        assert.match(await form.locator('[data-preview]').textContent(),/예시 합계 5 \/ 5점/);
        await form.getByLabel('평가 만점 (선택)').fill('30');
        await form.getByRole('button',{name:'작업본 저장'}).click();
        assert.equal(posted,undefined);
        assert.match(await form.locator('[data-feedback]').textContent(),/최고점 합계 5점/);
        await form.getByLabel('평가 만점 (선택)').fill('5');
        await Promise.all([page.waitForURL('**/save'),form.getByRole('button',{name:'작업본 저장'}).click()]);
        assert.deepEqual(posted,{mode:'grouped',criteria:[{name:'문제해결',problems:[101,102],maximum:5,levels:[
            {min:0,max:1,score:2,label:'일부 수행'},{min:2,max:2,score:5,label:'독립 수행'}]}],practice:[103],maximum:5});
        console.log('Browser passed: personal rubric selection, assignment, manual intervals, 2/5 score preview, mismatch rejection and post.');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
