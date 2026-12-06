'use strict';
const assert=require('node:assert/strict'), fs=require('node:fs'), path=require('node:path'), os=require('node:os'),http=require('node:http');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||path.join(os.homedir(),'.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright'));
const origin='http://'+process.env.UX_HOST, accounts=JSON.parse(fs.readFileSync(0,'utf8'));
const types={'.css':'text/css','.js':'text/javascript','.svg':'image/svg+xml','.woff2':'font/woff2','.png':'image/png','.webp':'image/webp'};
async function forward(route){
    const req=route.request(),url=new URL(req.url());if(url.origin!==origin)return route.abort();
    const site=path.resolve(process.env.UX_SITE),file=path.resolve(site,'.'+decodeURIComponent(url.pathname)),type=types[path.extname(file)];
    if(type && file.startsWith(site+path.sep)&&fs.existsSync(file))return route.fulfill({path:file,contentType:type});
    const headers=await req.allHeaders();delete headers['accept-encoding'];headers.connection='close';
    const reply=await new Promise((ok,no)=>{const request=http.request(url,{agent:false,method:req.method(),headers},res=>{
        const bytes=[];res.on('data',b=>bytes.push(b));res.on('end',()=>ok({status:res.statusCode,body:Buffer.concat(bytes),headers:Object.fromEntries(Object.entries(res.headers).filter(([k])=>!['connection','transfer-encoding','set-cookie'].includes(k)))}));
    });request.on('error',no);request.end(req.postDataBuffer());});await route.fulfill(reply);
}
(async()=>{
    const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH||path.join(process.env.LOCALAPPDATA,'ms-playwright/chromium-1223/chrome-win64/chrome.exe'),headless:true});
    let failures=0;
    try{
        for(const role of ['student','teacher']){
            const ctx=await browser.newContext();await ctx.addCookies([{...accounts[role],url:origin}]);await ctx.route('**/*',forward);
            const p=await ctx.newPage();p.setDefaultTimeout(30000);
            if (accounts.receiptProject) {
                p.setDefaultTimeout(60000);
                try {
                    const list='/oj-console/addons/oj-code-lab/projects', base='/projects/'+accounts.receiptProject;
                    if(role==='student'){
                        assert.equal((await p.goto(origin+list)).status(),403);
                        assert.equal((await p.goto(origin+'/oj-addons/oj-code-lab/projects')).status(),200);
                        const cfg=JSON.parse(await p.locator('[data-ocl-projects]').getAttribute('data-config'));
                        for(const path of [base+'?view=overview',base+'?view=deployments',base+'/learners/'+accounts.receiptStudent+'?view=submissions']){
                            const res=await ctx.request.get(cfg.restUrl+path,{headers:{'X-WP-Nonce':cfg.nonce}});
                            assert.equal(res.status(),403);
                        }
                        const own=await ctx.request.get(cfg.restUrl+'/my-projects/'+accounts.receiptProject,{headers:{'X-WP-Nonce':cfg.nonce}});
                        assert.equal(own.status(),200);assert(!(await own.text()).includes('PRIVATE_FEEDBACK'));
                        await p.setViewportSize({width:1800,height:900});
                        const marker=p.locator('[data-ojp-layout="wide"],[data-ojp-layout="immersive"]');
                        const shell=p.locator('.ojp-shell').filter({has:p.locator('[data-ocl-projects],[data-ocl-lab]')}).first();
                        const baseline=(await shell.boundingBox()).width;
                        for(const project of [true,false]){
                            if(project)await p.locator('a[href*="'+accounts.receiptProject+'"]').first().click();
                            else await p.goto(origin+'/oj-addons/oj-code-lab/lab');
                            const lab=p.locator('[data-ocl-lab]');await lab.locator('.ocl-cell').first().waitFor();
                            assert.equal(await marker.count(),0);assert.equal((await shell.boundingBox()).width,baseline);
                            const initialLab=(await lab.boundingBox()).width;
                            const toggle=lab.locator('[data-action=notebook-width]'),summary=lab.locator('.ocl-workbar-menu summary');
                            const cell=lab.locator('.ocl-cell').first(),handle=await cell.elementHandle(),url=p.url();
                            if(!project){
                                await lab.locator('[data-action=add-text-cell]').click();
                                await lab.locator('textarea.ocl-text').last().fill('폭을 바꿔도 남는 노트');
                            }
                            await summary.click();await toggle.click();assert.equal(await toggle.getAttribute('aria-pressed'),'true');
                            const wide=(await shell.boundingBox()).width,wideLab=(await lab.boundingBox()).width;
                            console.log((project?'Assigned':'Free')+' notebook: shell '+baseline+' -> '+wide+'px; editor '+initialLab+' -> '+wideLab+'px');
                            assert.ok(wide>baseline && wideLab>initialLab);
                            assert.equal(await p.locator('[data-ojp-layout=immersive]').count(),0);
                            await toggle.click();assert.equal(await marker.count(),0);assert.equal((await shell.boundingBox()).width,baseline);
                            assert.equal(p.url(),url);assert.ok(await handle.evaluate(el=>el.isConnected));
                            await summary.click();
                            if(!project){
                                assert.equal(await lab.locator('textarea.ocl-text').last().inputValue(),'폭을 바꿔도 남는 노트');
                                const saving=p.waitForResponse(r=>r.request().method()==='PUT' && r.url().includes('/notebook'));
                                await lab.locator('[data-action=save]').click();assert.equal((await saving).status(),200);
                            }
                            console.log((project?'Assigned':'Free')+' notebook: default '+baseline+'px, explicit '+wide+'px, restored without navigation or cell replacement');
                        }
                    } else {
                        assert.equal((await p.goto(origin+list)).status(),200);
                        const link=p.getByRole('link',{name:'제출 1명 · 2건'}),row=p.getByRole('row').filter({has:link});
                        await row.locator('td').first().getByRole('link').click();await p.getByRole('region',{name:'활동 개요'}).waitFor();
                        const family=p.getByRole('region',{name:'활동별 배포 현황'}), target=family.getByRole('listitem').filter({hasText:'다른 실습반'});
                        await target.waitFor();assert.equal(await family.getByRole('listitem').count(),2);
                        assert.ok((await target.innerText()).includes('보관됨'));
                        assert.equal(await p.locator('.ocl-assessment-body [aria-label="평가 단계"]').count(),1);
                        assert.equal(await p.locator('header [aria-label="평가 단계"]').count(),0);
                        for(const width of [1440,390]){
                            await p.setViewportSize({width,height:900});
                            const bounds=await target.evaluate(el=>({right:el.getBoundingClientRect().right,display:getComputedStyle(el).display}));
                            assert.equal(bounds.display,'grid');assert.ok(bounds.right<=width+1);
                            const bar=await p.locator('.ocl-project-workbar').boundingBox();
                            assert.ok(bar.height<=96,'Compact workbar at '+width+'px: '+bar.height);
                            console.log('Installed teacher header '+width+'px: '+bar.height+'px high');
                            if(process.env.OCL_RECEIPT_LAYOUT_OUTPUT){
                                fs.mkdirSync(process.env.OCL_RECEIPT_LAYOUT_OUTPUT,{recursive:true});
                                await p.locator('[data-ocl-projects-admin]').screenshot({path:path.join(process.env.OCL_RECEIPT_LAYOUT_OUTPUT,'activity-overview-'+width+'.png')});
                            }
                        }
                        const reload=p.waitForResponse(r=>r.url().includes(base+'?view=deployments'));
                        await family.getByRole('button',{name:'새로고침'}).click();assert.equal((await reload).status(),200);
                        for(const [label,key] of [['제출 0명 · 0건','submissions'],['평가','grade'],['보고서','report']]){
                            await target.getByRole('link',{name:label,exact:true}).click();
                            const url=new URL(p.url());assert.equal(url.searchParams.get('id'),accounts.archivedProject);assert.equal(url.searchParams.get('stage'),key);
                            await p.locator('[aria-current=step]').waitFor();assert.ok((await p.locator('.ocl-project-meta').first().innerText()).includes('다른 실습반'));
                            await p.getByRole('heading',{name:{submissions:'학생별 제출 현황',grade:'학생별 평가',report:'배포 보고서 · 교사 전용'}[key],exact:true}).waitFor();
                            await p.goBack();await target.waitFor();
                        }
                        const root=p.locator('[data-ocl-projects-admin]');
                        await p.setViewportSize({width:1800,height:900});
                        const normal=(await root.boundingBox()).width;
                        await root.locator('.ocl-utilities summary').click();await root.getByRole('button',{name:'넓게 보기'}).click();
                        await p.locator('.ocl-console--wide').waitFor();
                        const wide=(await root.boundingBox()).width;assert.ok(wide>normal);
                        await target.getByRole('link',{name:'평가',exact:true}).click();await p.locator('.ocl-console--wide [aria-current=step]').waitFor();
                        assert.equal(new URL(p.url()).searchParams.get('id'),accounts.archivedProject);
                        await root.locator('.ocl-utilities summary').click();await root.getByRole('button',{name:'기본 폭으로 보기'}).click();
                        await p.locator('.ocl-assessment-body [aria-current=step]').waitFor();assert.equal(await p.locator('.ocl-console--wide').count(),0);
                        await p.goto(origin+list);
                        await p.getByRole('link',{name:'보관함',exact:true}).click();
                        await p.getByRole('heading',{name:'보관한 배포본'}).waitFor();
                        assert.equal(await p.locator('tbody tr').count(),1);assert.ok((await p.locator('tbody tr').innerText()).includes('다른 실습반'));
                        await p.getByRole('link',{name:'작업본·템플릿'}).click();
                        await p.locator('a[href*="'+accounts.template+'"][href*="overview"]').click();await target.waitFor();
                        assert.equal(await family.getByRole('listitem').count(),2);
                        console.log('Installed activity family: 2 contexts, exact scoped links, archived only, template twin view, manual width '+normal+' -> '+wide+'px');
                        await p.goto(origin+list);
                        const roster=p.waitForResponse(r=>r.url().includes(base+'/learners?view=submissions'));await link.click();
                        const records=(await (await roster).json()).rows;
                        await p.locator('.ocl-receipt-row').first().waitFor();
                        const refreshed=p.waitForResponse(r=>r.url().includes(base+'/learners?view=submissions'));
                        await p.getByRole('region',{name:'제출 명단'}).getByRole('button',{name:'새로고침'}).click();
                        assert.deepEqual((await (await refreshed).json()).rows,records);
                        for(const width of [1440,390,320]){
                            await p.setViewportSize({width,height:900});await require('./receipt-layout.cjs')(p,records,width<700,'wordpress');
                        }
                        const student=p.locator('.ocl-receipt-row').filter({has:p.locator('#ocl-original-'+accounts.receiptStudent)});
                        await student.getByRole('button').click();await student.getByText('UNGRADED_ORIGINAL',{exact:true}).waitFor();
                        await student.getByRole('combobox').selectOption({index:1});await student.getByText('EARLIER_ORIGINAL',{exact:true}).waitFor();
                        assert(!(await student.innerText()).includes('PRIVATE_FEEDBACK'));
                        await p.setViewportSize({width:320,height:800});assert.equal(await p.locator('[data-ocl-stage-slot] [data-stage]:visible').count(),6);
                    }
                        console.log('Code Lab receipts '+role+' PASS');
                } finally { await ctx.close(); }
                continue;
            }
            p.on('response',async r=>{
                if(r.status()<400||!new URL(r.url()).pathname.includes('/oj-ml/v1/'))return;
                const data=await r.json().catch(()=>null),code=data&&String(data.code||'');
                console.log(role,'ML REST',r.status(),/^[A-Za-z_]{1,75}$/.test(code)?code:'');
            });
            async function zoomFit(bar){
                await p.setViewportSize({width:1280,height:900});
                await p.evaluate(()=>document.documentElement.style.zoom='2');
                try{assert.ok(await bar.evaluate(el=>el.scrollWidth<=el.clientWidth+1));}
                finally{await p.evaluate(()=>document.documentElement.style.zoom='');}
            }
            async function test(name,fn){try{await fn();console.log(role,name,'PASS');}catch(e){failures++;const line=String(e.stack).match(/workbar-live\.cjs:(\d+):/);console.log(role,name,e.name==='TimeoutError'?'TIMEOUT':'FAIL','line',line?.[1]||'?',Number.isInteger(e.actual)?e.actual:'');}}
            const lab='/oj-addons/oj-code-lab/lab',author='/oj-console/addons/oj-ml-playgrounds/assignments?new_assignment=1';
            if(role==='student'){
                await test('free notebook',async()=>{
                    assert.equal((await p.goto(origin+lab)).status(),200);const bar=p.locator('[data-ojp-workbar].ocl-workbar');
                    await bar.getByText('내 노트북',{exact:true}).waitFor();await p.locator('.ocl-cell').first().waitFor();
                    assert.equal(await bar.locator('[data-sheet-open=submit]').count(),0);
                    const cells=p.locator('.ocl-cell'),before=await cells.count();
                    await p.locator('[data-action=add-text-cell]').click();assert.equal(await cells.count(),before+1);
                    const put=p.waitForResponse(r=>r.request().method()==='PUT'&&r.url().includes('/notebook'));
                    await bar.locator('[data-action=save]').click();assert.equal((await put).status(),200);
                    await p.reload();await cells.nth(before).waitFor();
                    for(const w of [1440,768,390,320]){
                        await p.setViewportSize({width:w,height:900});const fits=await bar.evaluate(el=>el.scrollWidth<=el.clientWidth+1);
                        assert.ok(fits);const toggle=bar.locator('summary');await toggle.click();await p.keyboard.press('Escape');
                        assert.ok(await toggle.evaluate(el=>el===document.activeElement&&!el.parentNode.open));
                    }
                    await zoomFit(bar);
                });
                await test('teacher access denied',async()=>{const status=(await p.goto(origin+author)).status();assert.ok([403,404].includes(status));assert.equal(await p.locator('[data-oj-ml-workbar-actions]').count(),0);});
                await test('code teacher access denied',async()=>{const status=(await p.goto(origin+'/oj-console/addons/oj-code-lab/projects/templates')).status();assert.ok([403,404].includes(status));});
                await test('ML assigned workbench',async()=>{
                    assert.equal((await p.goto(origin+'/oj-addons/oj-ml-playgrounds/lab/'+accounts.assignment)).status(),200);
                    const start=p.locator('[data-oj-ml-start]');await start.waitFor();
                    await start.click();
                    const bar=p.locator('[data-oj-ml-display-toolbar]');await bar.waitFor();
                    await p.locator('iframe.oj-ml-playground-frame').waitFor();
                    await zoomFit(bar);
                    const menu=bar.locator('summary');await menu.click();await p.keyboard.press('Escape');
                    assert.ok(await menu.evaluate(el=>!el.parentElement.open&&el===document.activeElement));
                });
            }else{
                await test('code template author and save',async()=>{
                    assert.equal((await p.goto(origin+'/oj-console/addons/oj-code-lab/projects/templates')).status(),200);
                    await p.locator('[data-action=new-template]').click();
                    const nav=p.getByRole('navigation',{name:'평가 단계'});
                    await nav.getByRole('button',{name:'평가 기준'}).click();
                    assert.equal(await nav.locator('[aria-current=step]').textContent(),'평가 기준');
                    const save=p.locator('.ocl-project-workbar button[form]');await save.waitFor();
                    const put=p.waitForResponse(r=>r.request().method()==='PUT'&&r.url().includes('/projects/'));
                    await save.click();assert.equal((await put).status(),200);
                });
                await test('ML author steps',async()=>{
                    assert.equal((await p.goto(origin+author)).status(),200);
                    const bar=p.locator('.oj-ml-workbar'),nav=bar.getByRole('navigation',{name:'평가 단계'});
                    await nav.locator('[data-process-step=criteria][aria-current=step]').waitFor();
                    await bar.locator('button[type=submit]').waitFor();
                    for(const w of [1440,768,390,320]){
                        await p.setViewportSize({width:w,height:900});assert.ok(await bar.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
                        assert.ok(await nav.locator('[data-process-step]').evaluateAll(steps=>steps.length>0&&steps.every(el=>{
                            const rect=el.getBoundingClientRect();return rect.width>0&&rect.left>=0&&rect.right<=innerWidth+1;
                        })));
                    }
                    await nav.getByRole('button',{name:'활동 설계',exact:true}).click();assert.equal(await nav.locator('[aria-current=step]').textContent(),'활동 설계');
                    await nav.getByRole('button',{name:'평가 기준',exact:true}).click();assert.equal(await nav.locator('[aria-current=step]').textContent(),'평가 기준');
                    await zoomFit(bar);
                });
            }
            await ctx.close();
        }
    }finally{await browser.close();}
    if(failures)process.exitCode=1;
})().catch(e=>{console.error(e.name,String(e.stack).match(/workbar-live\.cjs:\d+:\d+/)?.[0]||'');process.exitCode=1;});
