'use strict';

// Real production PHP views, generated common CSS/JS and explicit local transport failures.
// Persistence, authorization and CAS are independently exercised by the service/SQL tests.
const {execFileSync} = require('node:child_process');
const {readFileSync, mkdirSync, writeFileSync} = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(__dirname, '../..');
const fixture = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/gradebook-layout-view.php'], {cwd:root,encoding:'utf8'}));
const css = readFileSync(path.join(root,'resources/ui/css/oj-ui-system.css'),'utf8');
const js = readFileSync(path.join(root,'resources/ui/js/oj-ui.js'),'utf8');
const output = process.env.GRADEBOOK_BROWSER_OUTPUT;
let checks = 0;
function check(value, message) { assert.ok(value,message); checks++; }

(async () => {
    const browser = await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
    const errors = [];
    try {
        for (const width of [320,390,768,1440]) {
            for (const scheme of ['light','dark']) {
                const context = await browser.newContext({viewport:{width,height:900},colorScheme:scheme});
                const page = await context.newPage();
                page.on('pageerror', error => errors.push(error.message));
                let state = 'automatic';
                let failure = '';
                const calls = [];
                await page.route('http://gradebook.test/**', async route => {
                    const request = route.request();
                    if (new URL(request.url()).pathname === '/action') {
                        const raw = request.postData() || '';
                        const payload = JSON.parse(/name="payload"\r\n\r\n([\s\S]*?)\r\n--/.exec(raw)[1]);
                        calls.push(payload);
                        assert.match(raw,/name="action"\r\n\r\noj_group_assessment/);
                        assert.match(raw,/name="operation"\r\n\r\ngradebook.save/);
                        assert.match(raw,/name="nonce"\r\n\r\nfixture-csrf/);
                        if (failure === 'html') { failure = ''; return route.fulfill({status:500,contentType:'text/html',body:'<!doctype html><title>Login required</title>'}); }
                        if (failure === 'network') { failure = ''; return route.abort('failed'); }
                        if (failure === 'conflict') { return route.fulfill({status:409,contentType:'application/json',body:JSON.stringify({ok:false,message:'다른 교사가 구성을 변경했습니다. 선택 내용을 보관하고 최신 구성을 확인하세요.'})}); }
                        state = state.startsWith('candidate')
                            ? (payload.input.mode === 'all' ? 'candidateAutomatic' : (payload.input.columns.length ? 'candidateSelected' : 'candidateEmpty'))
                            : (payload.input.mode === 'all' ? 'automatic' : (payload.input.columns.length ? 'selected' : 'empty'));
                        return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,result:{revision:4}})});
                    }
                    await route.fulfill({contentType:'text/html; charset=utf-8',body:'<!doctype html><html data-ojp-scheme="'+scheme+'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'+css+'</style></head><body><main class="ojp-app" style="padding:16px">'+fixture[state]+'</main><script>'+js+'</script></body></html>'});
                });
                await page.goto('http://gradebook.test/oj-console/groups/7/gradebook?matrix_size=20');
                const open = page.getByRole('button',{name:'성적표 구성',exact:true});
                const dialog = page.getByRole('dialog',{name:'성적표 구성',exact:true});
                const items = dialog.locator('[data-layout-item]');
                check(await page.getByText('평가 열로 이동',{exact:true}).count() === 0,'old jump removed');
                await open.click();
                await dialog.waitFor();
                check(await dialog.getByRole('searchbox').evaluate(el=>el===document.activeElement),'search receives contained focus');
                check(await items.count()===3 && await dialog.locator('input[type=checkbox]:checked').count()===3,'automatic original selection');
                check(await dialog.getByText(/구분 /).count()===2,'duplicate provider/title distinguished');
                check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'no document horizontal overflow');
                check(await dialog.evaluate(el=>el.getBoundingClientRect().left>=0 && el.getBoundingClientRect().right<=innerWidth),'modal fits viewport');
                check(await dialog.locator('button').evaluateAll(list=>list.filter(el=>el.getClientRects().length).every(el=>el.getBoundingClientRect().height>=44)),'visible controls have touch height');
                check(await items.first().evaluate(el=>{const row=el.getBoundingClientRect(),body=el.closest('.ojp-dialog__body').getBoundingClientRect();return row.top>=body.top && row.bottom<=body.bottom;}),'initial modal exposes an actionable evaluation row without scrolling past guidance');
                await dialog.getByRole('searchbox').fill('프로젝트');
                check(await items.filter({visible:true}).count()===1,'search filters titles/providers');
                await dialog.getByRole('searchbox').press('Enter');
                check(calls.length===0 && await dialog.isVisible() && await dialog.locator('form').getAttribute('aria-busy')===null,'search Enter never implicitly saves configuration');
                check(await items.filter({visible:true}).locator('[data-layout-move]').evaluateAll(list=>list.every(el=>el.disabled)),'search cannot reorder hidden rows');
                await dialog.getByRole('searchbox').fill('없는 평가');
                check(await dialog.getByText('검색 조건에 맞는 평가가 없습니다.',{exact:true}).isVisible(),'search empty result');
                await dialog.getByRole('searchbox').fill('');
                await items.nth(1).getByRole('checkbox').uncheck();
                check(await dialog.locator('[data-layout-mode]').inputValue()==='selected','manual selection changes mode');
                await dialog.getByRole('button',{name:'취소',exact:true}).click();
                check(await open.evaluate(el=>el===document.activeElement),'cancel restores opener focus');
                await open.click();
                check(await dialog.locator('input[type=checkbox]:checked').count()===3,'cancel does not commit local draft');
                await dialog.getByRole('button',{name:'표시된 평가 모두 해제',exact:true}).click();
                check(await dialog.locator('input[type=checkbox]:checked').count()===0,'all clear permits explicit empty');
                await dialog.getByRole('button',{name:'표시된 평가 모두 선택',exact:true}).click();
                await items.nth(1).getByRole('checkbox').uncheck();
                await items.nth(2).getByRole('button',{name:/ 위로$/}).click();
                await items.nth(1).getByRole('button',{name:/ 위로$/}).click();
                check((await items.first().getAttribute('data-key'))===fixture.keys[2],'up controls set ordered selected keys');
                check(await items.first().evaluate(row=>{
                    const focus=document.activeElement, bounds=row.parentElement.getBoundingClientRect(), target=focus.getBoundingClientRect();
                    return row.contains(focus) && target.top>=bounds.top-1 && target.bottom<=bounds.bottom+1;
                }),'reordering keeps an enabled control in the list viewport');
                if (output && width===390) {
                    mkdirSync(output,{recursive:true});
                    await page.screenshot({path:path.join(output,'layout-390-'+scheme+'.png')});
                }
                failure = 'html';
                await dialog.getByRole('button',{name:'구성 저장',exact:true}).click();
                await dialog.getByText('저장 결과를 확인하지 못했습니다. 선택 내용은 유지됩니다. 로그인 상태를 확인하고 다시 저장하세요.',{exact:true}).waitFor();
                check(await dialog.locator('input[type=checkbox]:checked').count()===2,'HTML response preserves draft and shows a fixed Korean recovery message');
                failure = 'network';
                await dialog.getByRole('button',{name:'구성 저장',exact:true}).click();
                await dialog.getByText(/다시 저장하면 같은 요청의 결과를 확인합니다/).waitFor();
                check(await dialog.locator('input[type=checkbox]:checked').count()===2,'network failure preserves selection');
                await Promise.all([page.waitForEvent('load'),dialog.getByRole('button',{name:'구성 저장',exact:true}).click()]);
                check(calls.length===3 && calls.every(call=>call.commandId===calls[0].commandId),'uncertain retry uses exact original command');
                check(JSON.stringify(calls[2].input.columns)===JSON.stringify([fixture.keys[2],fixture.keys[0]]),'save preserves selected order');
                const heads = page.getByRole('table',{name:'학생별 평가 상태와 점수'}).getByRole('columnheader');
                check(await heads.count()===3,'reload renders saved two columns');
                check((await heads.nth(1).getAttribute('id'))==='assessment-column-'+fixture.keys[2],'matrix obeys saved order');
                await open.click();
                await dialog.getByRole('button',{name:'표시된 평가 모두 해제',exact:true}).click();
                failure = 'conflict';
                await dialog.getByRole('button',{name:'구성 저장',exact:true}).click();
                await dialog.getByText(/다른 교사가 구성을 변경했습니다/).waitFor();
                check(await dialog.isVisible() && await dialog.locator('input[type=checkbox]:checked').count()===0,'CAS conflict retains empty draft');
                failure = '';
                await Promise.all([page.waitForEvent('load'),dialog.getByRole('button',{name:'구성 저장',exact:true}).click()]);
                check(await page.getByRole('table',{name:'학생별 평가 상태와 점수'}).count()===0 && await open.isVisible(),'empty gradebook keeps configuration entry');
                await open.click();
                await dialog.locator('[data-layout-mode]').selectOption('all');
                await Promise.all([page.waitForEvent('load'),dialog.getByRole('button',{name:'구성 저장',exact:true}).click()]);
                check(calls.at(-1).input.mode==='all' && calls.at(-1).input.columns.length===0,'restore automatic is explicit and canonical');
                check(await page.getByRole('table',{name:'학생별 평가 상태와 점수'}).getByRole('columnheader').count()===4,'automatic restores all columns');
                state = 'incomplete';
                await page.reload();
                await open.click();
                check(!await dialog.getByRole('button',{name:'구성 저장',exact:true}).isEnabled(),'partial source read blocks destructive reconfiguration');
                check(await dialog.getByText('현재 조회할 수 없는 기존 선택 1개는 보존됩니다.',{exact:true}).isVisible(),'missing selections preservation explained');
                await page.keyboard.press('Escape');
                check(!await dialog.isVisible() && await open.evaluate(el=>el===document.activeElement),'Escape closes and restores focus');
                state='noStudents';
                await page.reload();
                check(await open.isVisible(),'zero active students still allow configuration');
                state='noStudentsEmpty';
                await page.reload();
                check(await open.isVisible() && await page.getByText('현재 표시할 활성 학생이 없습니다.',{exact:true}).isVisible(),'zero students and columns use the correct empty state');

                state='candidateAutomatic';
                await page.reload();
                await open.click();
                const provider = dialog.locator('[data-layout-provider]');
                const checked = dialog.locator('input[type=checkbox]:checked');
                const visibleItems = items.filter({visible:true});
                check(await items.count()===5 && await checked.count()===3,'recordless worksheet candidates are available without changing the original automatic selection');
                check(await dialog.getByText('직접 선택해서 추가',{exact:true}).count()===2,'explicit worksheet candidates explain their inclusion rule');
                await provider.selectOption('worksheets');
                check(await visibleItems.count()===2 && await visibleItems.getByRole('checkbox').evaluateAll(list=>list.every(el=>!el.checked)),'plugin filter reveals both unselected worksheet candidates');
                check(await visibleItems.locator('[data-layout-move]').evaluateAll(list=>list.every(el=>el.disabled)),'plugin filter prevents hidden-row reordering');
                if (output && width===390) { await page.screenshot({path:path.join(output,'candidates-390-'+scheme+'.png')}); }
                await dialog.getByRole('searchbox').fill('자료');
                check(await visibleItems.count()===1 && await visibleItems.first().getAttribute('data-key')===fixture.worksheetKeys[1],'search and plugin filter combine');
                await dialog.getByRole('button',{name:'표시된 평가 모두 선택',exact:true}).click();
                check(await checked.count()===4 && !await items.filter({hasText:'정보 윤리 활동지'}).locator('input[type="checkbox"]').isChecked(),'filtered bulk selection changes only the displayed candidate');
                check(await dialog.locator('[data-layout-count]').innerText()==='선택 4 / 전체 5개 · 현재 목록 1개','counter distinguishes selected, total and filtered scope');
                await dialog.getByRole('searchbox').fill('');
                await provider.selectOption('lab');
                check(await visibleItems.count()===3 && await checked.count()===4,'changing plugin preserves hidden selections');
                await dialog.getByRole('button',{name:'표시된 평가 모두 해제',exact:true}).click();
                check(await checked.count()===1 && await items.filter({hasText:'자료 분석 활동지'}).locator('input[type="checkbox"]').isChecked(),'filtered clear preserves the selected worksheet outside the current plugin');
                await dialog.getByRole('button',{name:'취소',exact:true}).click();
                await open.click();
                check(await provider.inputValue()==='' && await dialog.getByRole('searchbox').inputValue()==='' && await checked.count()===3,'reopening resets plugin/search and restores the saved automatic inclusion rules');
                await provider.selectOption('lab');
                await dialog.getByRole('button',{name:'표시된 평가 모두 해제',exact:true}).click();
                await provider.selectOption('worksheets');
                await dialog.getByRole('button',{name:'표시된 평가 모두 선택',exact:true}).click();
                await provider.selectOption('');
                await items.filter({hasText:'자료 분석 활동지'}).getByRole('button',{name:/ 위로$/}).click();
                await Promise.all([page.waitForEvent('load'),dialog.getByRole('button',{name:'구성 저장',exact:true}).click()]);
                check(JSON.stringify(calls.at(-1).input.columns)===JSON.stringify([fixture.worksheetKeys[1],fixture.worksheetKeys[0]]),'candidate-only save preserves explicit worksheet order');
                const candidateMatrix = page.getByRole('table',{name:'학생별 평가 상태와 점수'});
                check(await candidateMatrix.getByRole('columnheader').count()===3 && await candidateMatrix.getByRole('rowheader').count()===1,'recordless candidates render two columns for the active roster');
                check(await candidateMatrix.getByRole('columnheader').nth(1).getAttribute('id')==='assessment-column-'+fixture.worksheetKeys[1],'candidate headers obey selected order without student result rows');
                check(await candidateMatrix.getByRole('cell').allTextContents().then(texts=>texts.length===2 && texts.every(text=>text==='평가 기록 없음')),'recordless cells state missing evidence rather than zero or non-submission');
                check(await candidateMatrix.getByRole('cell').getByRole('link').count()===0 && !(await candidateMatrix.innerText()).includes('0점'),'candidate-only matrix creates no student source links or invented scores');
                check(await candidateMatrix.getByRole('columnheader').getByRole('link',{name:/ 원본 평가$/}).count()===2,'authorized candidate source links occur once per column header');
                check(await candidateMatrix.getByRole('columnheader').nth(1).evaluate(el=>el.querySelector('.ojp-table-subvalue').getBoundingClientRect().top>el.querySelector('p').getBoundingClientRect().top),'column title and provider metadata occupy separate readable lines');
                if (output && width===390) { await page.screenshot({path:path.join(output,'candidates-matrix-390-'+scheme+'.png')}); }
                await open.click();
                await dialog.locator('[data-layout-mode]').selectOption('all');
                check(await checked.count()===3 && await items.filter({hasText:'활동지'}).getByRole('checkbox').evaluateAll(list=>list.every(el=>!el.checked)),'restoring automatic mode honors defaultIncluded rather than checking every candidate');
                await Promise.all([page.waitForEvent('load'),dialog.getByRole('button',{name:'구성 저장',exact:true}).click()]);
                check(calls.at(-1).input.mode==='all' && calls.at(-1).input.columns.length===0,'candidate-aware automatic save remains canonical');
                await open.click();
                await dialog.getByRole('button',{name:'표시된 평가 모두 해제',exact:true}).click();
                await Promise.all([page.waitForEvent('load'),dialog.getByRole('button',{name:'구성 저장',exact:true}).click()]);
                check(await candidateMatrix.count()===0 && await open.isVisible(),'explicit empty candidate projection retains configuration access');
                await open.click();
                await provider.selectOption('worksheets');
                await dialog.getByRole('button',{name:'표시된 평가 모두 선택',exact:true}).click();
                await provider.selectOption('');
                await items.filter({hasText:'자료 분석 활동지'}).getByRole('button',{name:/ 위로$/}).click();
                await Promise.all([page.waitForEvent('load'),dialog.getByRole('button',{name:'구성 저장',exact:true}).click()]);
                check(await candidateMatrix.getByRole('columnheader').count()===3,'previously empty gradebook can add recordless candidates again');
                state='candidatePageEmpty';
                await page.reload();
                check(await candidateMatrix.getByRole('rowheader',{name:'학생 2',exact:true}).count()===1
                    && await candidateMatrix.getByRole('cell').innerText()==='평가 기록 없음','current roster page does not borrow a later student result');
                check(await candidateMatrix.getByRole('cell').getByRole('link').count()===0 && !(await candidateMatrix.innerText()).includes('9/10'),'later student score and source link stay out of empty current-page cells');
                state='candidateAutomatic';
                await page.reload();
                await open.click();
                await provider.selectOption('ml');
                check(await visibleItems.count()===0 && await dialog.getByText('선택한 도구에서 추가할 수 있는 평가가 없습니다.',{exact:true}).isVisible(),'authorized empty plugin differs from a failed lookup');
                check(await dialog.getByRole('button',{name:'구성 저장',exact:true}).isEnabled()
                    && !await dialog.getByRole('button',{name:'표시된 평가 모두 선택',exact:true}).isEnabled(),'empty plugin leaves valid saves available while zero-scope bulk actions are disabled');
                state='candidateUnavailable';
                await page.reload();
                await open.click();
                await provider.selectOption('worksheets');
                check(await visibleItems.count()===0 && await dialog.getByText('선택한 도구의 평가 목록을 확인하지 못했습니다. 기존 선택은 유지됩니다.',{exact:true}).isVisible(),'failed plugin lookup has an explicit status');
                check(!await dialog.getByRole('button',{name:'구성 저장',exact:true}).isEnabled()
                    && await dialog.getByText('현재 조회할 수 없는 기존 선택 2개는 보존됩니다.',{exact:true}).isVisible(),'candidate lookup failure preserves saved keys and blocks reconfiguration');
                check(await dialog.getByText('정보 윤리 활동지',{exact:true}).count()===0,'failed provider does not expose previous candidate titles');
                state='candidateNote';
                await page.reload();
                check(await candidateMatrix.getByRole('cell').innerText()==='평가 기록 없음' && await candidateMatrix.getByRole('cell').getByRole('link').count()===0,'metadata-only competition does not invent a grade or learner source');
                await open.click();
                await provider.selectOption('contests');
                check(await visibleItems.count()===1 && await visibleItems.getByText('대회 결과는 원본에서 확인하세요. 확정 평가 기록이 없으면 점수를 표시하지 않습니다. <검증>',{exact:true}).isVisible(),'optional source limitations are escaped and visible on the candidate row');
                check(await visibleItems.locator('검증').count()===0,'optional note cannot create HTML elements');
                if (output && width===390) { await visibleItems.first().scrollIntoViewIfNeeded(); await page.screenshot({path:path.join(output,'competition-note-390-'+scheme+'.png')}); }
                await context.close();
            }
        }
        check(errors.length===0,'no page errors');
        if (output) { writeFileSync(path.join(output,'results.json'),JSON.stringify({status:'passed',checks,fixtureStates:Object.keys(fixture).filter(key=>typeof fixture[key]==='string'),pageErrors:errors,scope:'Production PHP views/common CSS/JS with explicit local transport; backend persistence/ACL/CAS are a separate test boundary.'},null,2)+'\n'); }
        console.log('Gradebook layout: '+checks+' checks passed (320/390/768/1440, light/dark).');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
