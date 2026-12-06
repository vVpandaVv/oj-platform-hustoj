'use strict';
const fs = require('node:fs');
const assert=require('node:assert/strict');
const path = require('node:path');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const dir=process.env.CONTROL_EVIDENCE, mode=process.env.CONTROL_MODE;
const origin='http://127.0.0.1:'+Number(process.env.AUDIT_HTTP);

function measure(includeFields=false) {
    const root=document.querySelector('main')||document.querySelector('[role=main]')||document.body;
    const frame=document.createElement('iframe');
    frame.style.cssText='position:fixed;left:-4000px;top:0;width:100px;height:40px;visibility:hidden';
    document.body.append(frame);
    const doc=frame.contentDocument;
    doc.documentElement.style.colorScheme=getComputedStyle(root).colorScheme;
    const fields=['appearance','backgroundColor','backgroundImage','borderTopStyle','borderTopWidth','borderTopColor','borderRadius','paddingTop','paddingRight','paddingBottom','paddingLeft','boxShadow','minHeight'];
    const sig=(e,win)=>{const s=win.getComputedStyle(e);return Object.fromEntries(fields.map(k=>[k,s[k]]));};
    const seen=new Map(),base=new Map();
    const css=[...document.styleSheets].map(s=>s.href?new URL(s.href).pathname:'inline');
    const selector='button,select,input[type=button],input[type=submit],input[type=reset],a.ojp-button,a[role=button]'+(includeFields?',textarea,input:not([type]),input:is([type=text],[type=search],[type=number],[type=email],[type=url],[type=password],[type=date],[type=datetime-local])':'');
    for(const [index,el] of [...root.querySelectorAll(selector)].entries()){
        const box=el.getBoundingClientRect(), s=getComputedStyle(el);
        if(box.width<1||box.height<1||s.visibility!=='visible'||s.opacity==='0'||el.closest('[inert]'))continue;
        const tag=el.localName, type=tag==='input'?el.type:'', kind=tag+type+(el.multiple?'multi':'');
        if(!base.has(kind)){const neutral=doc.createElement(tag);if(type)neutral.type=type;if(el.multiple)neutral.multiple=true; doc.body.append(neutral);base.set(kind,sig(neutral,frame.contentWindow));}
        const real=sig(el,window), neutral=base.get(kind);
        const diff=fields.filter(k=>neutral[k]!==real[k]);
        const title=(el.getAttribute('aria-label')||el.getAttribute('title')||(tag==='select'?(el.labels?.[0]?.innerText||el.options?.[el.selectedIndex]?.text):tag==='input'||tag==='textarea'?el.labels?.[0]?.textContent||el.getAttribute('placeholder')||el.name:el.innerText)||'').replace(/\s+/g,' ').trim().slice(0,65);
        const cls=el.getAttribute('class')||'';
        const wrap=[el.parentElement,el.parentElement?.parentElement,el.closest('form,dialog,section')].filter(Boolean).map(p=>p.tagName.toLowerCase()+(p.id?'#'+p.id:'')+'.'+p.className).join(' ');
        const key=JSON.stringify([kind,cls,wrap,title,diff]);
        if(seen.has(key)){seen.get(key).count++;continue;}
        const rec={kind,cls,title,wrap,index,height:Math.round(box.height),width:Math.round(box.width),diff,count:1,disabled:el.matches(':disabled')};
        if(!diff.length){rec.native=true;rec.sample={height:s.height,font:s.fontSize,border:s.borderTop,padding:s.padding};}
        seen.set(key,rec);
    }
    frame.remove();
    return {h:root.querySelector('h1')?.innerText?.slice(0,65)||document.title.slice(0,75),css,controls:[...seen.values()]};
}

module.exports={measure};
if(require.main===module)(async()=>{
    const fixture=JSON.parse(fs.readFileSync(0,'utf8'));
    const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
    const rows=[],contexts={};
    try{
        const inputs=fixture.paths.filter(x=>!/(?:^|\/)(?:logout|download|export|delete|restore|remove)(?:\/|$)/.test(x[2]));
        for(const role of ['teacher','student']){
            const cx=contexts[role]=await browser.newContext({viewport:{width:1280,height:860},locale:'ko-KR',reducedMotion:'reduce'});
            await cx.route('**/*', r=>{const u=r.request().url();return !u.startsWith(origin+'/')&&!/^(blob|data):/.test(u)?r.abort():r.continue();});
            await cx.addCookies(Object.entries(fixture.cookies[role]).map(([name,value])=>({name,value:encodeURIComponent(value),url:origin})));
        }
        let i=0;
        for (const [slug,role,url] of inputs) {
            if(!url.startsWith('/')||url.startsWith('//'))continue;
            const page=await contexts[role].newPage(), failed=new Set();
            page.on('response',r=>{if(r.request().resourceType()==='stylesheet'&&r.status()>=400)failed.add(new URL(r.url()).pathname+' '+r.status());});
            page.setDefaultTimeout(mode==='target'?25000:5000);
            try{
                const resp=await page.goto(origin+url,{waitUntil:'load',timeout:mode==='target'?60000:17000});
                await page.waitForLoadState('networkidle',{timeout:1200}).catch(()=>{});
                const final=new URL(page.url()).pathname;
                const item={slug,role,url,final,status:resp?.status(),failed:[...failed]};
                if(final.replace(/\/$/,'')!==url.split('?')[0].replace(/\/$/,'')||resp?.status()!==200){rows.push(item);continue;}
                const expanded=mode.endsWith('review')||mode==='target';
                Object.assign(item,await page.evaluate(measure,expanded));rows.push(item);
                const native=item.controls.filter(x=>x.native);
                if(!expanded&&native.length&&!rows.slice(0,-1).some(r=>r.slug===slug&&r.shot)){
                    item.shot='sample-'+mode+'-'+slug+'.png';
                    const el=page.locator('main,[role=main]').first();
                    const scope=await el.count()?el:page.locator('body');
                    await scope.locator('button,select,input[type=button],input[type=submit],input[type=reset],a.ojp-button,a[role=button]').nth(native[0].index).scrollIntoViewIfNeeded().catch(()=>{});
                    await page.screenshot({path:path.join(dir,item.shot),timeout:6000}).catch(()=>{delete item.shot;});
                }
                await page.setViewportSize({width:390,height:844});
                const mobile=await page.evaluate(measure,expanded);
                item.mobile={controls:mobile.controls,sum:mobile.controls.reduce((n,c)=>n+c.count,0)};
                if(mode==='judge0-review'){
                    const field=page.locator('main :is(.ojp-input,.ojp-select,.ojp-textarea):enabled:visible').first();
                    if(await field.count()){
                        await page.emulateMedia({forcedColors:'active'});await page.keyboard.press('Tab');await field.focus();
                        item.forcedFocus=await field.evaluate(e=>getComputedStyle(e).outlineStyle!=='none');
                        assert.ok(item.forcedFocus,'Forced-colors keyboard focus is missing');
                    }
                }
                if(mode==='target'){
                    const stage=page.locator('nav.ojp-assessment-steps');
                    const height=async(e,min)=>assert.ok((await e.boundingBox())?.height>=min,url+' '+min+'px');
                    if(slug==='oj-physical-computing'&&url.endsWith('/lab')){
                        const board=page.getByLabel('실습할 보드',{exact:true}), chapter=page.getByLabel('읽기자료 단원',{exact:true});
                        await height(board,44);await height(chapter,44);await board.focus();
                        await board.press('ArrowDown');await page.waitForFunction(()=>document.querySelector('[aria-label="실습할 보드"]').value==='arduino-uno');
                        assert.ok(await chapter.locator('option').count()>0);
                        await board.selectOption('microbit');
                        await page.locator('.ojpc-toolbar').first().screenshot({path:path.join(dir,'physical-'+role+'-390.png')});
                    }else if(slug==='oj-physical-computing'){
                        const search=page.getByRole('searchbox',{name:'현재 목록에서 제목 또는 그룹 검색'});
                        await height(search,44);await search.fill('test');await search.fill('');
                    }else if(slug==='focus-tracker'){
                        const design=stage.locator('[data-stage=design]');
                        await height(design,40);await design.click();await page.waitForFunction(()=>document.querySelector('[data-stage=design]').getAttribute('aria-current')==='step');
                        await stage.locator('[data-stage=list]').click();
                        await stage.screenshot({path:path.join(dir,'focus-390.png')});
                    }else if(slug==='edu-games'){
                        await height(page.locator('.ete-text-button').first(),40);
                    }else if(url.includes('/gradebook')){
                        const select=page.locator('select[name=matrix_size]');await height(select,40);await select.selectOption('40');
                        await select.locator('xpath=ancestor::form').getByRole('button',{name:'적용'}).click();
                        assert.equal(await select.inputValue(),'40');
                    }else if(url.endsWith('/progress')){
                        const form=page.locator('[data-class-rubric]'), modeSelect=form.locator('[data-mode]');
                        if(!await modeSelect.isVisible())await form.locator('xpath=parent::details').locator('summary').first().click();
                        await modeSelect.selectOption('grouped');await form.locator('[data-add]').click();
                        await height(form.getByLabel('기준 이름').last(),40);
                    }
                    item.checked=true;
                }
                await page.setViewportSize({width:1280,height:860});
                if(url==='/oj-console/groups/1/gradebook'||url==='/oj-console/addons/edu-games/typing-evaluations'){
                    const open=page.getByRole('button',{name:'새 평가',exact:true});
                    if(await open.count()===1&&await open.isVisible()){
                        await open.click();rows.push({...item,shot:undefined,variant:'새 평가',...await page.evaluate(measure)});
                    }
                }
            }catch(e){rows.push({slug,role,url,error:e.name+': '+e.message.slice(0,mode==='target'?1400:140)});}
            finally{await page.close();if(++i%5===0){
                fs.writeFileSync(path.join(dir,'partial-'+mode+'.json'),JSON.stringify({unbound:fixture.unbound,rows}));
                if(i%20===0)console.log(mode,i+'/'+inputs.length);
            }}
        }
        fs.writeFileSync(path.join(dir,'controls-'+mode+'.json'),JSON.stringify({unbound:fixture.unbound,rows},null,2));
        if(mode==='target')assert.ok(inputs.every(([slug,role,url])=>rows.some(r=>r.slug===slug&&r.role===role&&r.url===url&&r.checked)),'A targeted interaction failed; see controls-target.json');
        console.log('Saved',rows.length,'route/state observations');
    }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
