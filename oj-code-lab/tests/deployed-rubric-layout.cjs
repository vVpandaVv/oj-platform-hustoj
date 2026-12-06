'use strict';
const assert = require('node:assert/strict');

module.exports = async function checkDeployedRubric(page, origin, shell, pages) {
    const url = new URL(page.url()), id = url.searchParams.get('id');
    assert.equal(url.origin,origin);
    url.searchParams.set('stage','criteria');
    await page.route(url.href,r=>r.fulfill({contentType:'text/html; charset=utf-8',body:shell.replace(pages.console,()=>pages.consoleAssignment)}));
    const api=origin+'/api/projects/'+encodeURIComponent(id), project=await (await page.request.get(api)).json();
    await page.goto(url.href);
    const box=page.locator('.ocl-deployed-rubric'), table=box.getByRole('table',{name:'평가 기준 · 배포본'});
    await box.getByRole('heading',{name:'평가 기준 · 배포본'}).waitFor();
    if (project.rubric.mode==='levels') {
        assert.deepEqual(await table.locator('tbody td').allTextContents(),project.rubric.criteria.flatMap(c=>c.levels.map(l=>l.points+'점')));
    } else assert.equal(await box.locator('dd').textContent(),project.maxScore+'점');

    const long='측정환경이다른두자료를동일한기준으로비교하는과정'.repeat(2);
    const description='같은 입력값과 서로 다른 입력값을 비교하여 결과를 설명한다. '.repeat(5).trim();
    let rubric={mode:'levels',criteria:[
        {id:'sum',title:'합계 계산',levels:[{label:'정확한 합계',points:5,description:''},{label:'미완성',points:0,description:''}]},
        {id:'comparison',title:long,levels:[{label:long,points:999.75,description},{label:'미완성',points:0,description:''}]}
    ]};
    await page.route(api,r=>{
        assert.equal(r.request().method(),'GET');
        return r.fulfill({json:{...project,rubric,maxScore:rubric.mode==='levels'?1004.75:23}});
    });
    await page.reload();await table.waitFor();
    assert.deepEqual(await table.locator('thead th').allTextContents(),['수행 수준','점수']);
    assert.deepEqual(await table.locator('th[scope=rowgroup]').allTextContents(),['합계 계산',long]);
    assert.deepEqual(await table.locator('tbody td').allTextContents(),['5점','0점','999.75점','0점']);
    assert.equal(await table.locator('.ocl-rubric-description').textContent(),description);
    assert.equal(await box.locator('input,button,select,textarea,[contenteditable=true]').count(),0);
    for (const [width,scheme] of [[1440,'light'],[390,'dark'],[320,'light']]) {
        await page.emulateMedia({colorScheme:scheme});await page.setViewportSize({width,height:844});
        const result=await table.evaluate(t=>{
            const rows=[...t.querySelectorAll('tbody tr')].filter(r=>r.cells.length===2),rect=e=>e.getBoundingClientRect();
            const right=rect(rows[0].cells[1]).right;
            return {
                aligned:rows.every(r=>{const [label,score]=r.cells;
                    const txt=document.createRange();txt.selectNodeContents(score);
                    return label.scope==='row' && rect(label).right<=rect(score).left+1 && Math.abs(rect(score).right-right)<1
                        && txt.getClientRects().length===1 && Math.abs(txt.getBoundingClientRect().right-(right-parseFloat(getComputedStyle(score).paddingRight)))<2
                        && getComputedStyle(score).borderBottomStyle==='solid';
                }),
                overflow:Math.max(0,t.scrollWidth-t.clientWidth,document.documentElement.scrollWidth-innerWidth),
                wrapped:rect(rows[2]).height>rect(rows[0]).height
            };
        });
        if(!result.aligned)console.log('Rubric row geometry',JSON.stringify(await table.locator('tbody tr').evaluateAll(rows=>rows.filter(r=>r.cells.length===2).map(r=>{let [l,c]=r.cells,range=document.createRange();range.selectNodeContents(c);return {scope:l.scope,labelRight:l.getBoundingClientRect().right,scoreLeft:c.getBoundingClientRect().left,scoreRight:c.getBoundingClientRect().right,textRight:range.getBoundingClientRect().right,rects:range.getClientRects().length,align:getComputedStyle(c).textAlign,padding:getComputedStyle(c).paddingRight,border:getComputedStyle(c).borderBottomStyle}}))));
        assert.deepEqual(result,{aligned:true,overflow:0,wrapped:true},width+'px rubric');
        console.log('PASS deployed rubric '+width+'px '+scheme+': 4 level rows, aligned scores, overflow 0');
    }
    rubric={mode:'points',maxPoints:23};
    await page.reload();await box.locator('dd').waitFor();
    assert.equal(await box.locator('dt').textContent(),'총점');assert.equal(await box.locator('dd').textContent(),'23점');
    assert.equal(await table.count(),0);
    await page.unroute(api);await page.unroute(url.href);
    await page.setViewportSize({width:390,height:844});await page.emulateMedia({colorScheme:'dark'});
};
