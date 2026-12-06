'use strict';
const {chromium}=require('playwright'),fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const actors=JSON.parse(fs.readFileSync(0,'utf8')),origin='http://127.0.0.1:'+process.env.AUDIT_HTTP,out=process.env.BAR_EVIDENCE;
const products={logic:['[data-logic-lab]','.ll-workspace','[data-canvas]'],os:['[data-os-lab]','.osv-instrument','[data-workspace]'],network:['[data-network-lab]','.nl-workspace','[data-map]']};
(async()=>{
 const browser=await chromium.launch({channel:'chrome',headless:true}),evidence={};
 try{for(const [role,cookies] of Object.entries(actors)){
  const ctx=await browser.newContext({viewport:{width:1440,height:900}});
  try{
   await ctx.addCookies(Object.entries(cookies).map(([name,value])=>({url:origin,name,value})));
   await ctx.route('**/*',route=>new URL(route.request().url()).origin===origin?route.continue():route.abort());
   for(const [product,[selector,body,target]] of Object.entries(products)){
    const p=await ctx.newPage();p.setDefaultTimeout(60000);p.setDefaultNavigationTimeout(90000);
    try{
     const slug='oj-'+product+'-lab',consoleMode=product!=='logic'&&role==='teacher';
     const url=origin+(consoleMode?'/oj-console/addons/'+slug:'/oj-addons/'+slug+'/learn');
     const resp=await p.goto(url,{waitUntil:'domcontentloaded'});const root=p.locator(selector),bar=root.locator('[data-workbench-bar]');
     const result=evidence[role+'-'+product]={status:resp.status()};console.log(role,product,result.status);
     if(role==='restricted'){assert.equal(resp.status(),403);assert.equal(await bar.count(),0);continue;}
     assert.equal(resp.status(),200);await root.locator(target).waitFor();await bar.waitFor();assert.equal(await bar.count(),1);
     const title=bar.locator('[data-title]');await p.waitForFunction(sel=>!!document.querySelector(sel+' [data-title]')?.value,selector);
     result.firstVisit=await root.evaluate((el,[body,target])=>{
      const bar=el.querySelector('[data-workbench-bar]').getBoundingClientRect(),headers=[...document.querySelectorAll('header')].filter(h=>!el.contains(h)).map(h=>h.getBoundingClientRect()).filter(r=>r.height>0&&r.bottom<=bar.top+1);
      const origin=Math.max(0,...headers.map(r=>r.bottom));
      return {siteHeaderBottom:origin,workbarCount:el.querySelectorAll('[data-workbench-bar]').length,barFromHeader:bar.top-origin,bodyFromHeader:el.querySelector(body).getBoundingClientRect().top-origin,targetFromHeader:el.querySelector(target).getBoundingClientRect().top-origin};
     },[body,target]);
     await title.fill('한글로 길게 지은 실습 프로젝트 이름 '.repeat(4));await title.press('Tab');
     if(product==='logic'){
      await bar.locator('[data-mode-choice=advanced]').click();await root.locator('[data-action=step]').click();
      assert.equal(await root.locator('[data-action=step]').evaluate(e=>!!e.closest('.ll-center')),true);
      await bar.locator('[data-action=files]').click();assert.equal(await root.locator('dialog[open] [data-save-logic-design]').count(),role==='teacher'?1:0);
      await p.keyboard.press('Escape');assert.equal(await bar.locator('[data-action=files]').evaluate(e=>e===document.activeElement),true);
      await bar.locator('[data-action=save]').click();await p.waitForFunction(()=>document.querySelector('[data-save-status]').textContent.includes('저장됨'));
     }else if(product==='os'){
      await bar.locator('[data-mode-menu] summary').click();await p.keyboard.press('Escape');
      assert.equal(await bar.locator('[data-mode-menu] summary').evaluate(e=>e===document.activeElement),true);
      const before=await root.locator('[data-clock]').textContent();await root.locator('[data-action=next]').click();await p.waitForFunction(t=>document.querySelector('[data-clock]').textContent!==t,before);
      await bar.locator('[data-action=projects]').click();await root.locator('dialog[open]').waitFor();
      await root.locator('dialog[open] [data-action=checkpoint]').waitFor();
      assert.equal(await root.locator('dialog[open] [data-lab-sharing]').count(),role==='teacher'?1:0);await p.keyboard.press('Escape');
      await bar.locator('[data-action=save-server]').click();await p.waitForFunction(()=>document.querySelector('[data-save-state]').textContent.includes('서버 저장'));
     }else{
      await root.locator('[data-map] [data-node]').first().waitFor();await bar.locator('[data-ui-view=project]').click();
      assert.equal(await root.locator('dialog[open] [data-lab-sharing]').count(),role==='teacher'?1:0);await p.keyboard.press('Escape');
      assert.equal(await bar.locator('[data-ui-view=project]').evaluate(e=>e===document.activeElement),true);
      await root.locator('[data-ui-view=add]').click();await root.locator('[data-add-choice=pc]').click();
      assert.equal(await root.locator('[data-action=add-node]').isVisible(),true);await p.keyboard.press('Escape');
      await bar.locator('[data-action=save]').click();await p.waitForFunction(()=>/^서버 저장됨 · 버전 [1-9]/.test(document.querySelector('[data-remote]').textContent));
     }
     result.layouts=[];
     for(const [w,z] of [[1440,1],[768,1],[390,1],[320,1],[768,2]]){
      await p.setViewportSize({width:w,height:900});await p.evaluate(z=>document.documentElement.style.zoom=String(z),z);
      const sizes=await root.evaluate((el,[body,target])=>{const b=el.querySelector('[data-workbench-bar]'),rect=e=>e.getBoundingClientRect(),r=rect(b),t=rect(el.querySelector(target));return {barHeight:r.height,bodyOffset:rect(el.querySelector(body)).top-r.bottom,targetOffset:t.top-r.bottom,targetWidth:t.width,barOverflows:b.scrollWidth>b.clientWidth+2,docOverflow:document.documentElement.scrollWidth-document.documentElement.clientWidth};},[body,target]);
      result.layouts.push({width:w,zoom:z,...sizes});assert(!sizes.barOverflows&&sizes.docOverflow<=1&&sizes.targetWidth>0,JSON.stringify(sizes));
      if(w===390||w===1440)await p.screenshot({path:path.join(out,role+'-'+product+'-'+w+'.png')});
     }
     await p.evaluate(()=>document.documentElement.style.zoom='1');await p.setViewportSize({width:1440,height:900});
     const savedTitle=await title.inputValue();
     await p.reload({waitUntil:'domcontentloaded'});
     await p.waitForFunction(([s,t])=>document.querySelector(s+' [data-title]')?.value===t,[selector,savedTitle]);
     result.reopenedSavedProject=true;
     const changedTitle='저장 실패 뒤에도 남는 초안';await title.fill(changedTitle);await title.press('Tab');
     if(product==='logic'){
      await p.evaluate(()=>{window.workbarOriginalSet=Storage.prototype.setItem;Storage.prototype.setItem=()=>{throw new DOMException('Fixture quota','QuotaExceededError');};});
      try{await bar.locator('[data-action=save]').click();await root.locator('[data-message].ll-error').filter({hasText:'JSON'}).waitFor();}
      finally{await p.evaluate(()=>{Storage.prototype.setItem=window.workbarOriginalSet;delete window.workbarOriginalSet;});}
     }else{
      const filter=u=>u.origin===origin&&u.pathname.includes('/'+slug+'/v1/projects');
      await p.route(filter,route=>route.request().method()==='GET'?route.continue():route.fulfill({status:503,json:{message:'합성 저장 거절'}}));
      await bar.locator(product==='os'?'[data-action=save-server]':'[data-action=save]').click();
      await root.locator(product==='os'?'[data-notice]':'[data-status]').filter({hasText:'합성 저장 거절'}).waitFor();await p.unroute(filter);
     }
     assert.equal(await title.inputValue(),changedTitle);result.controlledSaveFailureKeptEdit=true;
     const draft='서버에 보내지 않은 복구 연습';await title.fill(draft);await title.press('Tab');
     // All three editors debounce draft writes (500-600 ms); do not close mid-write.
     await p.waitForTimeout(950);
     await p.reload({waitUntil:'domcontentloaded'});
     if(product==='logic')await root.locator('[data-action=recover]').click();
     await p.waitForFunction(([s,t])=>document.querySelector(s+' [data-title]')?.value===t,[selector,draft]);
     result.recoveredUnsubmittedDraft=true;
     if(role==='teacher'&&product==='logic'){
      await bar.locator('[data-action=files]').click();
      const response=p.waitForResponse(r=>new URL(r.url()).pathname.endsWith('/wp-admin/admin-ajax.php')&&r.request().method()==='POST');
      await root.locator('dialog[open] [data-save-logic-design]').click();
      const created=await (await response).json();assert.equal(created.success,true);
      const destination=new URL(created.data.url,origin);assert.equal(destination.origin,origin);
      await p.waitForURL(destination.href,{waitUntil:'domcontentloaded'});result.teacherSavedLessonDesign=true;
     }
     if(role==='student'&&product!=='logic'){
      const denied=await p.goto(origin+'/oj-console/addons/'+slug,{waitUntil:'domcontentloaded'});result.consoleDenial=denied.status();assert.equal(result.consoleDenial,403);assert.equal(await p.locator('[data-workbench-bar]').count(),0);
     }
    }catch(err){const result=evidence[role+'-'+product]||={};result.error=String(err.message);console.error(role,product,result.error);process.exitCode=1;
    }finally{await p.close();fs.writeFileSync(path.join(out,'results.json'),JSON.stringify(evidence,null,2)+'\n');}
   }
  }finally{await ctx.close();}
 }}finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
