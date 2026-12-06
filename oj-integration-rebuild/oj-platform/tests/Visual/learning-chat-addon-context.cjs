const fs=require('node:fs');
const path=require('node:path');
const assert=require('node:assert/strict');
const {execFileSync}=require('node:child_process');
const {chromium}=require('playwright');

(async()=>{
  const root=path.resolve(__dirname,'../..');
  const output=process.env.OJ_CHAT_TEST_OUTPUT || path.resolve(root,'../../_notes/verification/addon-chat-context-2026-11-21');
  fs.mkdirSync(output,{recursive:true});
  const html=execFileSync('D:/php/php.exe',['tests/Visual/render-learning-chat.php','physical-connected'],{cwd:root,encoding:'utf8'});
  const browser=await chromium.launch({channel:'chrome',headless:true});
  let checks=0;
  try{
    for(const width of [1440,390])for(const theme of ['light','dark']){
      const context=await browser.newContext({viewport:{width,height:900},colorScheme:theme});
      const page=await context.newPage();let calls=0,active=null,messages=[],sent=0,longTitle=false,lastSendSelector;const errors=[];
      page.on('pageerror',e=>errors.push(e.message));
      await page.route('**/*',async route=>{
        const url=new URL(route.request().url());assert.equal(url.hostname,'chat.test');
        if(url.pathname==='/empty.js')return route.fulfill({contentType:'text/javascript',body:''});
        if(url.pathname.startsWith('/resources/'))return route.fulfill({contentType:url.pathname.endsWith('.css')?'text/css':url.pathname.endsWith('.svg')?'image/svg+xml':'text/javascript',body:fs.readFileSync(path.join(root,url.pathname))});
        if(url.pathname==='/ajax'){
          ++calls;const body=route.request().postData()||'';
          const field=name=>new RegExp('name="'+name+'"\\r\\n\\r\\n([^\\r]*)').exec(body)?.[1]||'';
          const operation=field('operation');const selector=field('addon_context')?JSON.parse(field('addon_context')):null;
          for(const key of ['problem_id','submission_id','class_id','contest_id'])assert.equal(Number(field(key)),0);
          assert(!body.includes('PRIVATE_ADDON_DRAFT')&&!body.includes('basic.showNumber'));
          if(selector){assert.equal(selector.provider_key,'addon.oj_physical_computing.chat');assert.equal(Object.keys(selector).length,4);}
          if(operation==='send'){
            lastSendSelector=selector;
            ++sent;active={request_id:field('request_id'),scope:'site',context_scope:selector?'addon:'+selector.resource_id:'general',status:'completed',message:'답변이 도착했습니다.'};
            messages.push({role:'user',text:field('question')},{role:'assistant',text:'공개 시작 코드에 대한 설명입니다.'});
          }
          const result={ok:true,enabled:true,chat_enabled:true,model_ready:true,scope:'site',session_id:'a'.repeat(32),active,messages};
          if(operation==='bootstrap')Object.assign(result,{context_scope:selector?'addon:'+selector.resource_id:'general',context_label:selector?'애드온 자료 '+selector.resource_id:'일반 학습 질문',context_selection:{problem_id:0,submission_id:0,class_id:0,contest_id:0,...(selector?{addon_context:selector}:{})},context_notice:selector?'연결된 자료: '+(longTitle?'X'.repeat(240):'LED 문제 '+selector.resource_id):'현재 화면 자료 미연결 · 본문과 예시코드를 확인할 수 없습니다.'});
          return route.fulfill({contentType:'application/json',body:JSON.stringify(result)});
        }
        return route.fulfill({contentType:'text/html',body:html});
      });
      await page.goto('https://chat.test/oj-addons/oj-physical-computing?exerciseId=7&problem_id=1101');
      assert.equal(calls,0);checks++;
      await page.locator('[data-chat-open]').click();
      const contextLabel=page.locator('[data-chat-context]');
      await contextLabel.getByText('애드온 자료 7',{exact:true}).waitFor({state:'attached'});
      assert.equal(await page.getByText('연결된 자료: LED 문제 7',{exact:true}).count(),0);
      assert.equal(await page.locator('[name="include_draft"]').isVisible(),false);checks++;
      await page.locator('[name="question"]').fill('예시코드를 설명해 줘');await page.locator('.ojp-learning-chat__form [type="submit"]').click();
      await page.getByText('공개 시작 코드에 대한 설명입니다.',{exact:true}).waitFor();assert.equal(sent,1);checks++;
      assert.equal(await page.locator('[data-chat-status]').textContent(),'');checks++;
      await page.evaluate(()=>{const marker=document.querySelector('[data-ojp-chat-context]');const value=JSON.parse(marker.getAttribute('data-ojp-chat-context'));value.resource_id='8';marker.setAttribute('data-ojp-chat-context',JSON.stringify(value));document.dispatchEvent(new Event('ojp:chat-context-changed'));});
      await contextLabel.getByText('애드온 자료 8',{exact:true}).waitFor({state:'attached'});checks++;
      await page.screenshot({path:path.join(output,`connected-${width}-${theme}.png`)});
      longTitle=true;const beforeReopen=calls;
      await page.getByRole('button',{name:'닫기',exact:true}).click();await page.locator('[data-chat-open]').click();
      await page.waitForFunction(()=>!document.querySelector('.ojp-learning-chat__form [type="submit"]').disabled);
      assert(calls>beforeReopen);assert.equal(await page.getByText('연결된 자료: '+'X'.repeat(240),{exact:true}).count(),0);checks++;
      // An SPA can leave its old DOM marker behind without notifying the chat.
      await page.evaluate(()=>{history.pushState(null,'','?mbView=list');});
      await contextLabel.getByText('일반 학습 질문',{exact:true}).waitFor({state:'attached'});
      assert.equal(await page.getByText(/현재 화면 자료 미연결/).count(),0);
      assert.equal(await page.getByText('공개 시작 코드에 대한 설명입니다.',{exact:true}).count(),1);checks++;
      await page.locator('[name="question"]').fill('이 화면을 설명해 줘');await page.locator('.ojp-learning-chat__form [type="submit"]').click();
      await page.waitForFunction(()=>!document.querySelector('.ojp-learning-chat__form [type="submit"]').disabled);
      assert.equal(sent,2);assert.equal(lastSendSelector,null);checks+=2;
      const bounds=await page.locator('dialog').boundingBox();assert(bounds.x>=0&&bounds.x+bounds.width<=width+1);checks++;
      assert.deepEqual(errors,[]);checks++;
      await context.close();
    }
    fs.writeFileSync(path.join(output,'browser-result.json'),JSON.stringify({status:'passed',checks,scope:'mock backend; desktop/mobile; light/dark; source changes and erasure',time:new Date().toISOString()},null,2));
    console.log(`Addon chat browser: ${checks} checks passed (mock backend; desktop/mobile; light/dark; source changes and erasure).`);
    fs.writeFileSync(path.join(output,'browser-result.json'),JSON.stringify({status:'passed',checks,viewports:[1440,390],themes:['light','dark'],scope:'mock backend; no live AI calls'},null,2));
  }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exit(1);});
