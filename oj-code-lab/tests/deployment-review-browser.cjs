'use strict';
const assert = require('node:assert/strict');
const {spawn, execFileSync} = require('node:child_process');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');

(async () => {
    const port = process.env.OCL_PROJECTS_PORT || '33462';
    const origin = 'http://127.0.0.1:' + port;
    const server = spawn(process.execPath, [path.join(__dirname,'projects-browser-server.cjs')], {
        env: {...process.env, OCL_PROJECTS_PORT:port}, windowsHide:true, stdio:['ignore','pipe','inherit']
    });
    let browser;
    try {
        await new Promise((yes,no) => { server.stdout.once('data',yes); server.once('error',no); server.once('exit',no); });
        const shell = await (await fetch(origin+'/teacher')).text();
        const {pages} = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',[path.join(__dirname,'project-pages-render.php')],{encoding:'utf8'}));
        assert.ok(shell.includes(pages.console));
        for(const html of [pages.console,pages.consoleTemplates,pages.consoleEditor,pages.consoleAssignment])
            assert.match(html,/data-ojp-teacher-workspace="compact"/);
        for(const html of [pages.list,pages.workspace,pages.verify])
            assert.doesNotMatch(html,/data-ojp-teacher-workspace/);
        browser = await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH, headless:true});
        const page = await browser.newPage({viewport:{width:390,height:844},colorScheme:'dark'});
        const writes = [], errors = [];
        page.on('pageerror',error=>errors.push(error.message));
        page.on('request',req=>{ if(req.method()==='POST' && req.url().endsWith('/assign')) writes.push(req.postDataJSON()); });
        await page.route('**/oj-console/addons/oj-code-lab/projects/templates*',route=>route.fulfill({
            contentType:'text/html; charset=utf-8',body:shell.replace(pages.console,()=>new URL(route.request().url()).searchParams.get('view')==='editor'?pages.consoleEditor:pages.consoleTemplates)
        }));
        await page.goto(origin+'/oj-console/addons/oj-code-lab/projects/templates');
        const open = page.getByRole('button',{name:'배포',exact:true}).first();
        const dialog = page.getByRole('dialog');
        await page.goto(origin+'/oj-console/addons/oj-code-lab/projects/templates?view=editor&id=00000000-0000-4000-8000-000000000100');
        const phases=page.locator('nav[data-ojp-teacher-phases="v1"]');
        await phases.getByRole('button',{name:'활동 설계',exact:true}).click();
        await page.getByRole('heading',{name:'노트북 설계',exact:true}).waitFor();
        await page.setViewportSize({width:1280,height:900});
        const measure=await page.locator('[data-ojp-teacher-workspace="compact"]').evaluate(root=>{
            const form=root.querySelector('form.ocl-editor');
            const sections=[...form.children].filter(e=>e.matches('section')&&!e.hidden);
            return {sections:sections.length,headings:sections.map(e=>e.querySelector('h3')?.textContent),
                formWidth:form.getBoundingClientRect().width,overflow:document.documentElement.scrollWidth-innerWidth};
        });
        console.log('CodeLab original notebook editor:',JSON.stringify(measure));
        for(const heading of ['기본 정보','미션','단계와 힌트','체크리스트','참고 링크','스타터 노트북','예시 답안','제출 기본값','회고 문항']) assert.ok(measure.headings.includes(heading),heading+' remains directly available in the original editor');
        assert.ok(measure.sections>=9&&measure.formWidth>400,'The original editor keeps all authoring sections at desktop width');
        assert.equal(measure.overflow,0);
        const touch=await page.context().newCDPSession(page);
        await touch.send('Emulation.setTouchEmulationEnabled',{enabled:true,maxTouchPoints:1});
        await page.setViewportSize({width:320,height:844});
        assert.ok(await page.evaluate(()=>matchMedia('(pointer: coarse)').matches));
        const fits=await page.locator('.ocl-row-tools button:visible').first().evaluate(b=>{
            const title=document.querySelector('[data-field=heading]'),old=title.textContent;
            title.textContent=old.repeat(12);
            const fits=b.offsetHeight>=44 && b.scrollHeight<=b.clientHeight+1 && document.documentElement.scrollWidth<=innerWidth+1;
            const data={fits,height:b.offsetHeight,scroll:b.scrollHeight,client:b.clientHeight,width:innerWidth,document:document.documentElement.scrollWidth,outliers:[...document.querySelectorAll('body *')].filter(n=>{const r=n.getBoundingClientRect();return r.width&&r.right>innerWidth+1&&!n.closest('[hidden],dialog:not([open])')}).slice(0,8).map(n=>({tag:n.tagName,cls:n.className,right:n.getBoundingClientRect().right}))};title.textContent=old;return data;
        });
        assert.ok(fits.fits,'long title and coarse-pointer action fit at 320px: '+JSON.stringify(fits));
        await touch.send('Emulation.setTouchEmulationEnabled',{enabled:false});await touch.detach();
        await page.setViewportSize({width:390,height:844});
        await page.getByRole('navigation',{name:'평가 단계'}).getByRole('button',{name:/배포/}).click();
        await page.getByRole('button',{name:'새 배포',exact:true}).click();
        await dialog.getByRole('checkbox',{name:'2학년 3반 그룹',exact:true}).check();
        await dialog.getByRole('button',{name:'다음',exact:true}).click();
        assert.match(await dialog.locator('dl').innerText(),/2학년 3반 그룹/);
        assert.equal(writes.length,0,'Previewing a deployment does not write');
        await page.keyboard.press('Escape');
        await page.getByRole('navigation',{name:'평가 단계'}).getByRole('button',{name:'검토',exact:true}).click();
        assert.equal(writes.length,0);
        await page.goto(origin+'/oj-console/addons/oj-code-lab/projects/templates');
        await open.click(); await dialog.getByRole('checkbox',{name:'2학년 3반 그룹',exact:true}).check();
        await dialog.getByRole('button',{name:'다음'}).click();
        assert.match(await dialog.locator('dl').innerText(),/2학년 3반 그룹/);
        assert.equal(await dialog.locator('input[type=checkbox]:visible').count(),0);
        const box=await dialog.boundingBox(); assert.ok(box.x>=0 && box.x+box.width<=391);
        await dialog.getByRole('button',{name:'이전'}).click();
        assert.equal(await dialog.getByRole('checkbox',{name:'2학년 3반 그룹',exact:true}).isChecked(),true);
        await page.keyboard.press('Escape'); assert.equal(writes.length,0);
        await open.click(); await dialog.getByRole('checkbox',{name:'2학년 3반 그룹',exact:true}).check();
        await dialog.getByRole('button',{name:'다음'}).click(); await dialog.getByRole('button',{name:'1개 그룹에 배포',exact:true}).click();
        await page.waitForURL(/view=assignment/);
        assert.equal(writes.length,1); assert.equal(writes[0].contextId,'7'); assert.deepEqual(errors,[]);
        await require('./deployed-rubric-layout.cjs')(page,origin,shell,pages);
        await page.goto(origin+'/oj-console/addons/oj-code-lab/projects/templates?view=editor&id=00000000-0000-4000-8000-000000000100');
        const review=page.getByRole('navigation',{name:'평가 단계'}).getByRole('button',{name:/검토/});
        await review.click();
        await page.getByRole('heading',{name:'활동 설계 AI 검토'}).waitFor();
        assert.ok(await page.getByRole('button',{name:'AI 검토 요청'}).isVisible());
        await page.locator('.ocl-utilities summary').click();
        try { await page.getByRole('button',{name:'세부 설정'}).click(); } catch(error) {
            console.error('Utilities geometry',JSON.stringify(await page.locator('.ocl-utilities').evaluate(e=>({viewport:{width:innerWidth,height:innerHeight},scrollY,chain:[e,e.parentElement,e.parentElement.parentElement].map(n=>({tag:n.tagName,cls:n.className,rect:n.getBoundingClientRect().toJSON(),position:getComputedStyle(n).position,overflow:getComputedStyle(n).overflow})),menu:e.querySelector('div').getBoundingClientRect().toJSON()}))));
            throw error;
        }
        assert.ok(await dialog.getByLabel('활동 설계 검토 예시 사용').isDisabled());
        await page.keyboard.press('Escape');
        await page.goto(origin+'/oj-console/addons/oj-code-lab/projects/templates');
        await page.getByRole('button',{name:'복제해서 편집'}).first().click();
        await page.locator('.ocl-utilities summary').click();
        await page.getByRole('button',{name:'세부 설정'}).click();
        await dialog.getByLabel('활동 설계 검토 예시 사용').uncheck();
        await page.keyboard.press('Escape');
        await review.click();
        await page.getByText('먼저 작업본을 저장하세요.').waitFor();
        await page.getByRole('button',{name:'저장',exact:true}).click();
        await page.getByRole('heading',{name:/작업본 v2/}).waitFor();
        await review.click();
        await page.getByText('세부 설정에서 활동 설계 검토가 꺼져 있습니다.').waitFor();
        assert.equal(await page.getByRole('button',{name:'AI 검토 요청'}).count(),0);
        assert.deepEqual(errors,[]);
        console.log('PASS review settings, back, cancel and single group deployment on the mobile teacher screen.');
    } finally { if(browser) await browser.close(); server.kill(); }
})().catch(error=>{ console.error(error); process.exitCode=1; });
