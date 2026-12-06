const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright');

(async () => {
  const root = path.resolve(__dirname, '../..');
  const html = execFileSync('D:/php/php.exe', ['tests/Visual/render-learning-chat.php', 'home'], {cwd:root, encoding:'utf8'});
  const browser = await chromium.launch({channel:'chrome', headless:true});
  let checks = 0;
  try {
    for (const viewport of [{width:1440,height:900}, {width:390,height:844}]) {
      for (const theme of ['light','dark']) {
        const context = await browser.newContext({viewport,colorScheme:theme});
        const page = await context.newPage();
        const sent = [];
        const errors = [];
        let active = null;
        let releaseBootstrap;
        const bootstrapGate = new Promise(resolve => { releaseBootstrap = resolve; });
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/*', async route => {
          const request = route.request();
          const url = new URL(request.url());
          assert.equal(url.hostname, 'chat.test');
          if (url.pathname === '/empty.js') { return route.fulfill({body:'',contentType:'text/javascript'}); }
          if (url.pathname.startsWith('/resources/')) {
            return route.fulfill({body:fs.readFileSync(path.join(root,url.pathname)),contentType:url.pathname.endsWith('.css')?'text/css':url.pathname.endsWith('.svg')?'image/svg+xml':'text/javascript'});
          }
          if (url.pathname === '/ajax') {
            const form = await new Response(request.postDataBuffer(), {headers:{'Content-Type':request.headers()['content-type']}}).formData();
            const operation = form.get('operation');
            if (operation === 'bootstrap') { await bootstrapGate; }
            if (operation === 'send') {
              sent.push(Object.fromEntries(form));
              active = {status:'queued',scope:'keyboard',question:form.get('question'),request_id:form.get('request_id')};
            }
            return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,enabled:true,chat_enabled:true,model_ready:true,scope:'keyboard',active,messages:[],context_label:'일반 학습 질문'})});
          }
          return route.fulfill({contentType:'text/html',body:html});
        });
        await page.goto('https://chat.test/');
        await page.locator('[data-chat-open]').click();
        const question = page.locator('[name="question"]');
        await question.fill('맥락 확인 중');
        await question.press('Enter');
        assert.equal(sent.length,0); checks++;
        releaseBootstrap();
        await page.waitForFunction(()=>!document.querySelector('.ojp-learning-chat__form [type="submit"]').disabled);
        for (const event of [{key:'Enter',isComposing:true},{key:'Enter',keyCode:229},{key:'Enter',repeat:true},
          {key:'Enter',ctrlKey:true},{key:'Enter',altKey:true},{key:'Enter',metaKey:true}]) {
          await question.dispatchEvent('keydown',event);
          assert.equal(sent.length,0); checks++;
        }
        await question.dispatchEvent('compositionstart');
        await question.dispatchEvent('keydown',{key:'Enter'});
        assert.equal(sent.length,0); checks++;
        await question.dispatchEvent('compositionend');
        await question.fill('print()의 end는 무엇인가요?');
        await question.press('End');
        await question.press('Shift+Enter');
        await page.keyboard.insertText('짧은 예제도 설명해 주세요.');
        const multiline = 'print()의 end는 무엇인가요?\n짧은 예제도 설명해 주세요.';
        assert.equal(await question.inputValue(),multiline); assert.equal(sent.length,0); checks+=2;
        await question.press('Enter');
        await page.waitForFunction(()=>document.querySelector('[name="question"]').value==='');
        assert.equal(sent.length,1); assert.equal(sent[0].question,multiline.replace(/\n/g,'\r\n')); checks+=2;
        await question.fill('이전 답변 대기 중');
        await question.press('Enter');
        assert.equal(sent.length,1); assert.equal(await question.inputValue(),'이전 답변 대기 중'); checks+=2;
        assert.match(sent[0].request_id,/^[a-f0-9]{64}$/); checks++;
        await question.fill('처리 중인 질문');
        await question.press('Enter');
        assert.equal(sent.length,1); assert.equal(await question.inputValue(),'처리 중인 질문'); checks+=2;
        active = null;
        await page.locator('[data-chat-close]').click();
        await page.locator('[data-chat-open]').click();
        await page.waitForFunction(()=>!document.querySelector('.ojp-learning-chat__form [type="submit"]').disabled);
        await question.fill('   ');
        await question.press('Enter');
        assert.equal(sent.length,1); checks++;
        await question.fill('버튼 전송 확인');
        await page.locator('.ojp-learning-chat__form [type="submit"]').click();
        await page.waitForFunction(()=>document.querySelector('[name="question"]').value==='');
        assert.equal(sent.length,2); assert.equal(sent[1].question,'버튼 전송 확인');
        assert.notEqual(sent[0].request_id,sent[1].request_id); assert.deepEqual(errors,[]); checks+=4;
        await context.close();
      }
    }
    console.log(`Learning chat keyboard: ${checks} checks passed (desktop/mobile, light/dark, IME and multiline multipart).`);
  } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exit(1);});
