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
  const browser=await chromium.launch({channel:'chrome',headless:true});let checks=0;
  try{
    for(const width of [1440,390])for(const theme of ['light','dark']){
      const context=await browser.newContext({viewport:{width,height:900},colorScheme:theme});
      const page=await context.newPage();let sent=[],messages=[];const errors=[];
      page.on('pageerror',error=>errors.push(error.message));
      await page.route('**/*',async route=>{
        const url=new URL(route.request().url());assert.equal(url.hostname,'chat.test');
        if(url.pathname==='/empty.js')return route.fulfill({contentType:'text/javascript',body:''});
        if(url.pathname.startsWith('/resources/'))return route.fulfill({contentType:url.pathname.endsWith('.css')?'text/css':url.pathname.endsWith('.svg')?'image/svg+xml':'text/javascript',body:fs.readFileSync(path.join(root,url.pathname))});
        if(url.pathname==='/ajax'){
          const body=route.request().postData()||'',field=name=>new RegExp('name="'+name+'"\\r\\n\\r\\n([^\\r]*)').exec(body)?.[1]||'';
          const operation=field('operation'),selector=field('addon_context')?JSON.parse(field('addon_context')):null;
          assert(!body.includes('PRIVATE_SERVER_TEST')&&!body.includes('API_SECRET'));
          if(operation!=='send')assert(!field('addon_snapshot'));
          if(operation==='send'){sent.push(field('addon_snapshot')?JSON.parse(field('addon_snapshot')):null);messages.push({role:'user',text:field('question')},{role:'assistant',text:'선택한 자료에 대한 답변 '+sent.length});}
          return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,enabled:true,chat_enabled:true,model_ready:true,scope:'site',session_id:'a'.repeat(32),messages,
            active:sent.length?{status:'completed',request_id:field('request_id'),scope:'site'}:null,
            context_scope:selector?'resource:'+selector.resource_id:'general',context_notice:selector?'연결된 자료: 실습':'현재 화면 자료 미연결',
            context_selection:{problem_id:0,submission_id:0,class_id:0,contest_id:0,...(selector?{addon_context:selector}:{})}})});
        }
        return route.fulfill({contentType:'text/html',body:html});
      });
      await page.goto('https://chat.test/oj-addons/oj-physical-computing');
      await page.evaluate(()=>{window.captures=0;window.ownCode='FIRST_CODE';const node=document.querySelector('[data-ojp-chat-context]');
        window.OJP.chatContext.connect(node,JSON.parse(node.getAttribute('data-ojp-chat-context')),()=>{window.captures++;return {code:window.ownCode};});});
      await page.locator('[data-chat-open]').click();
      const ready=()=>page.waitForFunction(()=>!document.querySelector('.ojp-learning-chat__form [type="submit"]').disabled);
      await ready();
      assert.equal(await page.getByText('연결된 자료: 실습',{exact:true}).count(),0);
      assert.equal(await page.locator('[name="include_draft"]').isChecked(),false);checks++;
      assert.equal(await page.locator('[name="include_draft"]').isVisible(),true);checks++;
      await page.locator('[name="question"]').fill('문법을 설명해 주세요');await page.locator('.ojp-learning-chat__form [type="submit"]').click();
      await page.getByText('선택한 자료에 대한 답변 1',{exact:true}).waitFor();assert.equal(sent[0],null);assert.equal(await page.evaluate(()=>window.captures),0);checks+=2;
      await page.locator('[name="include_draft"]').check();await page.evaluate(()=>{window.ownCode='LATEST_SELECTED_CODE';});
      await page.locator('[name="question"]').fill('현재 코드를 설명해 주세요');await page.locator('.ojp-learning-chat__form [type="submit"]').click();
      await page.getByText('선택한 자료에 대한 답변 2',{exact:true}).waitFor();assert.deepEqual(sent[1],{code:'LATEST_SELECTED_CODE'});assert.equal(await page.evaluate(()=>window.captures),1);checks+=2;
      await page.screenshot({path:path.join(output,`workspace-${width}-${theme}.png`)});
      await page.evaluate(()=>{window.ownCode='x'.repeat(24001);});
      await page.locator('[name="question"]').fill('너무 큰 자료');await page.locator('.ojp-learning-chat__form [type="submit"]').click();
      await page.getByText('실습 상태가 24KB를 초과합니다. 선택 범위를 줄여 주세요.',{exact:true}).waitFor();assert.equal(sent.length,2);checks++;
      for(const change of ['uncheck','recheck','replace','close']){
        await page.evaluate(()=>{
          const node=document.querySelector('[data-ojp-chat-context]');
          window.finishCapture=null;
          window.OJP.chatContext.connect(node,JSON.parse(node.dataset.ojpChatContext),()=>new Promise(resolve=>{
            window.finishCapture=()=>resolve({code:'STALE_CODE'});
          }));
        });
        const choice=page.locator('[name="include_draft"]');
        await choice.check();
        await page.locator('[name="question"]').fill('자료 확인 중 변경: '+change);
        await page.locator('.ojp-learning-chat__form [type="submit"]').click();
        await page.waitForFunction(()=>typeof window.finishCapture==='function');
        if(change==='uncheck'||change==='recheck'){await choice.uncheck();if(change==='recheck')await choice.check();}
        if(change==='replace')await page.evaluate(()=>{
          const node=document.querySelector('[data-ojp-chat-context]');
          window.OJP.chatContext.connect(node,JSON.parse(node.dataset.ojpChatContext),()=>({code:'NEW_CODE'}));
        });
        if(change==='close'){
          await page.locator('[data-chat-close]').click();
          await page.waitForFunction(()=>!document.querySelector('[data-chat-close]').closest('dialog').open);
        }
        await page.evaluate(()=>window.finishCapture());
        await page.waitForFunction(()=>!document.querySelector('.ojp-learning-chat__form [type="submit"]').disabled);
        if(change!=='close')await page.getByText(change==='replace'?'자료를 확인하는 동안 화면이 바뀌었습니다. 현재 화면에서 다시 질문하세요.':'실습 상태 포함 선택이 변경되어 질문을 보내지 않았습니다. 다시 전송하세요.',{exact:true}).waitFor();
        else {await page.locator('[data-chat-open]').click();await ready();}
        assert.equal(sent.length,2,change+' must not send the previously captured code');checks++;
      }
      await page.evaluate(()=>{window.OJP.chatContext.disconnect(document.querySelector('[data-ojp-chat-context]'));});
      await page.locator('[name="include_draft"]').waitFor({state:'hidden'});
      assert.equal(await page.getByText('현재 화면 자료 미연결',{exact:true}).count(),0);
      assert.equal(await page.locator('[name="include_draft"]').isVisible(),false);assert.deepEqual(errors,[]);checks+=2;
      await context.close();
    }
  }finally{await browser.close();}
  fs.writeFileSync(path.join(output,'workspace-browser.json'),JSON.stringify({passed:true,checks,scope:'Mock backend; explicit selection; latest state; no bootstrap capture; size failure; delayed capture canceled on deselect, reselect, callback replacement or close; desktop/mobile and light/dark'},null,2));
  console.log(`Workspace chat browser: ${checks} checks passed.`);
})().catch(error=>{console.error(error);process.exit(1);});
