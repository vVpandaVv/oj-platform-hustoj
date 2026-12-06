const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright');

(async () => {
  const root = path.resolve(__dirname, '../..');
  const output = path.resolve(root, '../../_notes/verification/learning-chat-continuity-2026-11-21');
  fs.mkdirSync(output,{recursive:true});
  const html = {};
  for (const view of ['home','problem','problems','console','contest']) {
    html[view] = execFileSync('D:/php/php.exe',['tests/Visual/render-learning-chat.php',view],{cwd:root,encoding:'utf8'});
  }
  const browser = await chromium.launch({channel:'chrome',headless:true});
  let checks = 0;
  try {
    for (const viewport of [{width:1440,height:900},{width:390,height:844}]) {
      for (const theme of ['light','dark']) {
        const context = await browser.newContext({viewport,colorScheme:theme});
        const page = await context.newPage();
        const errors = [];
        const states = {2:{messages:[],active:null,session_id:'2'.repeat(32),archives:[]},3:{messages:[],active:null,session_id:'3'.repeat(32),archives:[]}};
        let owner = 2, sends = 0, bootstraps = 0;
        page.on('pageerror',error=>errors.push(error.message));
        await page.route('**/*',async route=>{
          const request = route.request();
          const url = new URL(request.url());
          assert.equal(url.hostname,'chat.test');
          if (url.pathname==='/empty.js') { return route.fulfill({body:'',contentType:'text/javascript'}); }
          if (url.pathname.startsWith('/resources/')) {
            return route.fulfill({body:fs.readFileSync(path.join(root,url.pathname)),contentType:url.pathname.endsWith('.css')?'text/css':url.pathname.endsWith('.svg')?'image/svg+xml':'text/javascript'});
          }
          if (url.pathname==='/ajax') {
            const fields = await new Response(request.postDataBuffer(),{headers:{'Content-Type':request.headers()['content-type']}}).formData();
            const operation = fields.get('operation');
            const state = states[owner];
            const problem = Number(fields.get('problem_id'))===1101;
            const contextScope = problem?'problem-1101':'general';
            const label = problem?'문제 1101':'일반 학습 질문';
            if (operation==='archives') {
              return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,archives:state.archives.map(item=>({id:item.id,ended_label:item.ended_label}))})});
            }
            if (operation==='archived') {
              return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,archive:state.archives.find(item=>item.id===fields.get('archive_id'))})});
            }
            if (operation==='new_session') {
              state.archives.push({id:state.session_id,ended_label:'2026-11-21 11:00',messages:state.messages.slice()});
              state.session_id='e'.repeat(32); state.messages=[]; state.active=null;
            }
            if (operation==='bootstrap') { bootstraps++; }
            if (operation==='send') {
              sends++;
              assert.equal(fields.get('draft_source'),'');
              assert.equal(Number(fields.get('problem_id')),sends===2?1101:0);
              state.active = {scope:'site',context_scope:contextScope,context_label:label,status:'running',
                question:fields.get('question'),request_id:fields.get('request_id'),partial:'생성 중인 실제 조각'};
              if (sends>1) {
                state.messages.push({role:'user',text:state.active.question,context_label:label},
                  {role:'assistant',text:'이어진 두 번째 답변'});
                state.active.status='completed'; delete state.active.partial;
              }
            }
            if (operation==='clear') { state.messages=[]; state.active=null; }
            return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,enabled:true,chat_enabled:true,model_ready:true,
              scope:'site',context_scope:contextScope,context_label:label,history_minutes:60,
              context_selection:{problem_id:problem?1101:0,submission_id:0,class_id:0,contest_id:0},...state})});
          }
          const view = url.pathname==='/problems/1101'?'problem':url.pathname==='/oj-console'?'console':url.pathname==='/contests/4'?'contest':url.pathname==='/problems'?'problems':'home';
          return route.fulfill({contentType:'text/html',body:html[view].replace('data-ojp-actor-id="2"',`data-ojp-actor-id="${owner}"`)});
        });
        await page.goto('https://chat.test/');
        await page.locator('[data-chat-open]').click();
        await page.waitForFunction(()=>!document.querySelector('.ojp-learning-chat__form [type="submit"]').disabled);
        await page.locator('[name="question"]').fill('첫 공통 질문');
        await page.locator('[name="question"]').press('Enter');
        await page.getByText('생성 중인 실제 조각',{exact:true}).waitFor();
        await page.locator('[name="question"]').fill('페이지를 옮겨도 남을\n입력 중인 질문');
        await page.goto('https://chat.test/problems/1101');
        await page.locator('dialog[open]').waitFor();
        await page.locator('[data-chat-context]').getByText('문제 1101',{exact:true}).waitFor();
        assert.equal(await page.locator('[data-chat-clear]').evaluate(el=>el===document.activeElement),false); checks++;
        assert.equal(await page.locator('[name="question"]').inputValue(),'페이지를 옮겨도 남을\n입력 중인 질문'); checks++;
        await page.getByText('첫 공통 질문',{exact:true}).waitFor();
        await page.getByText('생성 중인 실제 조각',{exact:true}).waitFor();
        assert.equal(sends,1); assert.equal(await page.locator('[data-chat-retry]').isVisible(),false); checks+=2;
        assert.equal(await page.locator('[name="include_draft"]').isChecked(),false); checks++;
        states[2].messages.push({role:'user',text:'첫 공통 질문',context_label:'일반 학습 질문'},
          {role:'assistant',text:'첫 번째 완성 답변'});
        states[2].active.status='completed'; delete states[2].active.partial;
        await page.getByText('첫 번째 완성 답변',{exact:true}).waitFor();
        await page.locator('[name="question"]').fill('현재 문제의 두 번째 질문');
        await page.locator('[name="question"]').press('Enter');
        await page.getByText('이어진 두 번째 답변',{exact:true}).waitFor();
        assert.equal(sends,2); checks++;
        await page.goto('https://chat.test/oj-console');
        await page.locator('dialog[open]').waitFor();
        await page.locator('[data-chat-context]').getByText('일반 학습 질문',{exact:true}).waitFor();
        await page.getByText('첫 번째 완성 답변',{exact:true}).waitFor();
        await page.getByText('이어진 두 번째 답변',{exact:true}).waitFor();
        assert.equal(await page.locator('[data-chat-messages] section').count(),4); checks++;
        assert.equal(await page.locator('[name="include_draft"]').isVisible(),false); checks++;
        const before = bootstraps;
        await page.evaluate(()=>window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true})));
        await page.waitForFunction(()=>!document.querySelector('.ojp-learning-chat__form [type="submit"]').disabled);
        await page.waitForTimeout(100);
        assert.equal(bootstraps,before+1); assert.equal(sends,2); checks+=2;
        await page.locator('[name="question"]').fill('현재 문제의 두 번째 질문');
        await page.evaluate(()=>document.dispatchEvent(new Event('visibilitychange')));
        await page.waitForTimeout(100);
        assert.equal(await page.locator('[name="question"]').inputValue(),'현재 문제의 두 번째 질문'); checks++;
        await page.locator('[name="question"]').fill('');
        await page.goto('https://chat.test/contests/4');
        await page.locator('dialog[open]').waitFor();
        await page.getByText('이어진 두 번째 답변',{exact:true}).waitFor();
        assert.equal(await page.locator('[data-chat-context]').textContent(),'일반 학습 질문'); checks++;
        await page.screenshot({path:path.join(output,`continued-${viewport.width}-${theme}.png`)});
        owner=3;
        await page.goto('https://chat.test/');
        assert.equal(await page.locator('dialog[open]').count(),0); checks++;
        await page.locator('[data-chat-open]').click();
        await page.waitForFunction(()=>!document.querySelector('.ojp-learning-chat__form [type="submit"]').disabled);
        assert.equal(await page.locator('[data-chat-messages] section').count(),0); checks++;
        await page.locator('[name="question"]').fill('다른 계정의 미전송 질문');
        owner=2;
        await page.goto('https://chat.test/problems');
        await page.locator('dialog[open]').waitFor();
        await page.getByText('이어진 두 번째 답변',{exact:true}).waitFor();
        assert.equal(await page.locator('[name="question"]').inputValue(),''); checks++;
        await page.locator('[data-chat-close]').click();
        await page.goto('https://chat.test/');
        assert.equal(await page.locator('dialog[open]').count(),0); checks++;
        await page.locator('[data-chat-open]').click();
        await page.getByText('이어진 두 번째 답변',{exact:true}).waitFor();
        await page.locator('[data-chat-new]').click();
        await page.waitForFunction(()=>document.querySelector('[data-chat-messages]').children.length===0);
        assert.equal(states[2].archives.length,1); checks++;
        await page.locator('[data-chat-history]').click();
        await page.getByRole('button',{name:'2026-11-21 11:00',exact:true}).click();
        await page.getByText('이어진 두 번째 답변',{exact:true}).waitFor();
        assert.equal(await page.locator('form.ojp-learning-chat__form').isVisible(),false); checks++;
        assert.equal(await page.locator('[data-chat-clear]').isVisible(),false); checks++;
        await page.locator('[data-chat-current]').click();
        await page.waitForFunction(()=>document.querySelector('[data-chat-messages]').children.length===0);
        assert.equal(await page.locator('form.ojp-learning-chat__form').isVisible(),true); assert.equal(sends,2); checks+=2;
        await page.locator('[data-chat-clear]').click();
        await page.waitForFunction(()=>document.querySelector('[data-chat-messages]').children.length===0);
        await page.reload();
        await page.locator('dialog[open]').waitFor();
        await page.waitForFunction(()=>!document.querySelector('.ojp-learning-chat__form [type="submit"]').disabled);
        assert.equal(await page.locator('[data-chat-messages] section').count(),0); checks++;
        await page.locator('[name="question"]').fill('이전 로그인 세션의 미전송 질문');
        states[2].session_id='f'.repeat(32);
        await page.reload();
        await page.locator('dialog[open]').waitFor();
        await page.waitForFunction(()=>!document.querySelector('.ojp-learning-chat__form [type="submit"]').disabled);
        assert.equal(await page.locator('[name="question"]').inputValue(),''); checks++;
        const saved = await page.evaluate(()=>Object.entries(sessionStorage).filter(([key])=>key.startsWith('ojp-learning-chat-ui:')));
        assert.equal(saved.length,2); assert(!JSON.stringify(saved).includes('이어진 두 번째 답변')); checks+=2;
        await page.addInitScript(()=>{ for(const [key,value] of Object.entries(sessionStorage)){if(key.endsWith(':2')){const saved=JSON.parse(value);saved.at=Date.now()-86400001;sessionStorage.setItem(key,JSON.stringify(saved));}} });
        await page.reload();
        assert.equal(await page.locator('dialog[open]').count(),0); assert.equal(await page.locator('[name="question"]').inputValue(),''); checks+=2;
        assert.deepEqual(errors,[]); checks++;
        await context.close();
      }
    }
    console.log(`Learning chat continuity: ${checks} checks passed (navigation, drafts, in-flight answers, account isolation, expiry, desktop/mobile and light/dark).`);
  } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exit(1);});
