const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const assert = require('node:assert/strict');
const {execFileSync, spawn} = require('node:child_process');
const {chromium} = require('playwright');

(async () => {
  const root = path.resolve(__dirname, '../..');
  const output = path.resolve(root, '../../_notes/verification/learning-chat-stream-2026-11-21');
  fs.mkdirSync(output, {recursive:true});
  const html = execFileSync('D:/php/php.exe',['tests/Visual/render-learning-chat.php','home'],{cwd:root,encoding:'utf8'});
  const sid = 'a'.repeat(32);
  let state, operations, timers = [], mode = 'stream', checks = 0;
  const emitted = [];
  const emitter = spawn('D:/php/php.exe',['tests/Visual/render-learning-chat-emitter.php'],{cwd:root,stdio:['ignore','pipe','pipe']});
  let emitterError='';
  emitter.stdout.on('data',data=>emitted.push({text:data.toString(),at:performance.now()}));
  emitter.stderr.on('data',data=>{emitterError+=data;});
  await new Promise((resolve,reject)=>{emitter.on('error',reject);emitter.on('exit',code=>code===0?resolve():reject(new Error(emitterError)));});
  assert.equal(emitted.map(item=>item.text).join(''),'{"event":"first"}\n{"event":"second"}\n'); checks++;
  assert(emitted.length>=2 && emitted.at(-1).at-emitted[0].at>=350); checks++;
  assert.equal(emitterError,''); checks++;
  const reset = () => {
    timers.forEach(clearTimeout); timers = [];
    state = {scope:'site',session_id:sid,messages:[],active:null}; operations = [];
  };
  reset();
  const frame = (event,value) => JSON.stringify({event,value})+'\n';
  const server = http.createServer(async (req,res) => {
    try {
      const url = new URL(req.url,'http://localhost');
      if (url.pathname === '/empty.js') { res.writeHead(200,{'Content-Type':'text/javascript'}); return res.end(''); }
      if (url.pathname.startsWith('/resources/')) {
        const file = path.resolve(root,'.'+url.pathname);
        assert(file.startsWith(root+path.sep));
        res.writeHead(200,{'Content-Type':file.endsWith('.css')?'text/css':file.endsWith('.svg')?'image/svg+xml':'text/javascript'});
        return res.end(fs.readFileSync(file));
      }
      if (url.pathname !== '/ajax') { res.writeHead(200,{'Content-Type':'text/html; charset=utf-8'}); return res.end(html); }
      const chunks = []; for await (const chunk of req) { chunks.push(chunk); }
      const data = await new Response(Buffer.concat(chunks),{headers:{'Content-Type':req.headers['content-type']}}).formData();
      const operation = data.get('operation'); operations.push(operation);
      if (operation === 'send') {
        assert.equal(data.get('draft_source'),'');
        state.active = {scope:'site',request_id:data.get('request_id'),question:data.get('question'),status:'running'};
        const current = state.active;
        timers.push(setTimeout(()=>{current.partial='리스트는';},350));
        timers.push(setTimeout(()=>{current.partial='리스트는 수정할 수 있고,';},800));
        timers.push(setTimeout(()=>{
          current.status='completed'; delete current.partial;
          state.messages=[{role:'user',text:current.question},{role:'assistant',text:'리스트는 수정할 수 있고, 튜플은 변경할 수 없습니다.'}];
        },1400));
        await new Promise(resolve=>setTimeout(resolve,150));
      }
      if (operation === 'stream') {
        assert.equal(data.get('session_id'),sid);
        assert.equal(data.get('request_id'),state.active.request_id);
        assert.equal(data.get('question'),null);
        if (mode === 'fallback') { res.writeHead(503,{'Content-Type':'application/json'}); return res.end('{"ok":false}'); }
        if (mode === 'empty') { res.writeHead(200,{'Content-Type':'application/x-ndjson'}); return res.end(); }
        res.writeHead(200,{'Content-Type':'application/x-ndjson; charset=utf-8','Cache-Control':'no-store','X-Accel-Buffering':'no'});
        res.write(frame('state',{...state}));
        if (mode === 'reconnect' && operations.filter(item=>item==='stream').length===1) {
          return setTimeout(()=>res.end(frame('reconnect',{})),500);
        }
        let signature = '';
        const interval = setInterval(()=>{
          const current = JSON.stringify(state.active);
          if (current !== signature) {
            signature=current;
            if (state.active.status==='completed') { res.end(frame('state',{...state})); return; }
            const bytes=Buffer.from(frame('progress',{session_id:sid,active:state.active}));
            const split=bytes.indexOf(Buffer.from('리'))+1;
            if (split>0) { res.write(bytes.subarray(0,split)); setTimeout(()=>{if(!res.destroyed){res.write(bytes.subarray(split));}},15); }
            else { res.write(bytes); }
          }
        },100);
        res.on('close',()=>clearInterval(interval));
        return;
      }
      res.writeHead(200,{'Content-Type':'application/json'});
      res.end(JSON.stringify({ok:true,...state,...(operation==='bootstrap'?{chat_enabled:true,model_ready:true,stream_available:true,display_name:'김학생'}:{})}));
    } catch(error) { res.writeHead(500); res.end(String(error)); }
  });
  await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
  const base = 'http://127.0.0.1:'+server.address().port;
  const browser = await chromium.launch({channel:'chrome',headless:true});
  try {
    for (const viewport of [{width:1440,height:900},{width:390,height:844}]) {
      for (const theme of ['light','dark']) {
        reset(); mode='stream';
        const context = await browser.newContext({viewport,colorScheme:theme});
        const page=await context.newPage(); const errors=[];
        page.on('pageerror',e=>errors.push(e.message));
        await page.goto(base);
        await page.getByRole('button',{name:'AI 챗봇 열기',exact:true}).click();
        await page.waitForFunction(()=>!document.querySelector('form.ojp-learning-chat__form [type=submit]').disabled);
        await page.getByRole('textbox',{name:'질문',exact:true}).fill('리스트와 튜플의 차이가 뭐예요?');
        await page.getByRole('textbox',{name:'질문',exact:true}).press('Enter');
        await page.locator('[data-chat-role=user]').waitFor();
        assert.match(await page.locator('[data-chat-role=user] .ojp-learning-chat__sender').innerText(),/김학생 · 나/); checks++;
        assert.equal(await page.locator('[data-chat-role=user] .ojp-learning-chat__avatar').innerText(),'김'); checks++;
        assert.equal(await page.locator('[data-chat-role=assistant] .ojp-learning-chat__avatar svg').count(),1); checks++;
        await page.waitForFunction(()=>document.querySelector('[data-chat-role=assistant] p')?.textContent==='리스트는');
        assert.equal(state.active.status,'running'); checks++;
        await page.locator('[data-chat-role=assistant]').evaluate(el=>{window.testChatBubble=el;});
        await page.waitForFunction(()=>document.querySelector('[data-chat-role=assistant] p')?.textContent==='리스트는 수정할 수 있고,');
        assert(await page.locator('[data-chat-role=assistant]').evaluate(el=>el===window.testChatBubble)); checks++;
        await page.waitForFunction(()=>document.querySelector('[data-chat-role=assistant] p')?.textContent.endsWith('튜플은 변경할 수 없습니다.'));
        assert.equal(operations.filter(x=>x==='send').length,1); checks++;
        assert.equal(operations.filter(x=>x==='status').length,0); checks++;
        assert.equal(operations.filter(x=>x==='stream').length,1); checks++;
        const bounds=await page.locator('dialog').evaluate(el=>({x:el.getBoundingClientRect().x,right:el.getBoundingClientRect().right,width:el.clientWidth,scroll:el.scrollWidth}));
        assert(bounds.x>=0 && bounds.right<=viewport.width && bounds.scroll<=bounds.width+1); checks++;
        const overflow=await page.locator('.ojp-learning-chat__bubble').evaluateAll(els=>els.some(el=>el.scrollWidth>el.clientWidth+1));
        assert.equal(overflow,false); checks++;
        await page.screenshot({path:path.join(output,`chat-${viewport.width}-${theme}.png`)});
        assert.deepEqual(errors,[]); checks++;
        await context.close();
      }
    }
    for (const failureMode of ['fallback','empty']) {
    reset(); mode=failureMode;
    const page=await browser.newPage();
    await page.goto(base); await page.getByRole('button',{name:'AI 챗봇 열기',exact:true}).click();
    await page.waitForFunction(()=>!document.querySelector('form.ojp-learning-chat__form [type=submit]').disabled);
    await page.getByRole('textbox',{name:'질문',exact:true}).fill('전송 복구 확인');
    await page.getByRole('textbox',{name:'질문',exact:true}).press('Enter');
    await page.waitForFunction(()=>document.querySelector('[data-chat-role=assistant] p')?.textContent.endsWith('튜플은 변경할 수 없습니다.'));
    assert(operations.includes('stream') && operations.includes('status')); checks++;
    assert.equal(operations.filter(x=>x==='send').length,1); checks++;
    await page.close();
    }
    reset(); mode='reconnect';
    const reconnectPage=await browser.newPage();
    await reconnectPage.goto(base); await reconnectPage.getByRole('button',{name:'AI 챗봇 열기',exact:true}).click();
    await reconnectPage.waitForFunction(()=>!document.querySelector('form.ojp-learning-chat__form [type=submit]').disabled);
    await reconnectPage.getByRole('textbox',{name:'질문',exact:true}).fill('연결이 바뀌어도 계속 답해주세요');
    await reconnectPage.getByRole('textbox',{name:'질문',exact:true}).press('Enter');
    await reconnectPage.waitForFunction(()=>document.querySelector('[data-chat-role=assistant] p')?.textContent.endsWith('튜플은 변경할 수 없습니다.'));
    assert(operations.filter(x=>x==='stream').length>=2); checks++;
    assert.equal(operations.filter(x=>x==='send').length,1); checks++;
    console.log(`Learning chat browser stream: ${checks} checks passed (real incremental HTTP, fragmented UTF-8, profiles, stable messages, fallback, desktop/mobile, light/dark).`);
  } finally {
    timers.forEach(clearTimeout);
    await browser.close(); server.closeAllConnections(); await new Promise(resolve=>server.close(resolve));
  }
})().catch(error=>{console.error(error);process.exit(1);});
