const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright');

(async () => {
  const root = path.resolve(__dirname, '../..');
  const output = process.env.OJ_CHAT_TEST_OUTPUT || path.resolve(root, '../../_notes/verification/learning-chat-global-2026-11-21');
  fs.mkdirSync(output, {recursive:true});
  const views = {home:'/',problems:'/problems',problem:'/problems/1101',submission:'/submissions/503',
    other:'/submissions/999',classes:'/classes/7','class-problem':'/problems/1101?class_id=7',groups:'/groups/3',
    board:'/boards/1',profile:'/profile',addon:'/addons/learning-materials/1',console:'/oj-console/problems/1101',
    physical:'/oj-addons/oj-physical-computing?exerciseId=7&problem_id=1101&submission_id=503&class_id=7',
    contest:'/contests/4/problems/1101',guest:'/login'};
  const browser = await chromium.launch({channel:'chrome',headless:true});
  let checks = 0;
  try {
    for (const viewport of [{width:1440,height:900},{width:390,height:844}]) {
      for (const theme of ['light','dark']) {
        for (const [view,urlPath] of Object.entries(views)) {
          const html = execFileSync('D:/php/php.exe',['tests/Visual/render-learning-chat.php',view],{cwd:root,encoding:'utf8'});
          const context = await browser.newContext({viewport,colorScheme:theme});
          const page = await context.newPage();
          const errors = [];
          page.on('pageerror',error=>errors.push(error.message));
          let requests = 0, sent = 0, active = null, messages = [];
          const scope = `fixture-${view}`;
          const problemContext = view==='problem'||view==='submission';
          const selected = {problem_id:problemContext?1101:0,submission_id:view==='submission'?503:0,class_id:0,contest_id:0};
          await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            assert.equal(url.hostname,'chat.test');
            if (url.pathname==='/empty.js') { return route.fulfill({contentType:'text/javascript',body:''}); }
            if (url.pathname.startsWith('/resources/')) {
              return route.fulfill({contentType:url.pathname.endsWith('.css')?'text/css':url.pathname.endsWith('.svg')?'image/svg+xml':'text/javascript',body:fs.readFileSync(path.join(root,url.pathname))});
            }
            if (url.pathname==='/ajax') {
              requests++;
              const body=route.request().postData()||'';
              const field=name=>new RegExp('name="'+name+'"\\r\\n\\r\\n([^\\r]*)').exec(body)?.[1]||'';
              assert.equal(field('nonce'),'fixture-only');
              const operation=field('operation');
              if (operation==='send') {
                sent++;
                for (const [key,value] of Object.entries(selected)) { assert.equal(Number(field(key)),value,`${view}: authorized selection ${key}`); }
                assert.equal(field('draft_source'),'');
                assert.match(field('request_id'),/^[a-f0-9]{64}$/);
                active={request_id:field('request_id'),scope,status:'completed',message:'답변이 도착했습니다.'};
                messages=[{role:'user',text:field('question')},{role:'assistant',text:'함수는 여러 명령에 이름을 붙여 다시 사용할 수 있게 합니다.'}];
              }
              if (view==='contest'||view==='console') {
                for (const key of Object.keys(selected)) { assert.equal(Number(field(key)),0,`${view}: no page evidence is sent`); }
              }
              return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,enabled:true,chat_enabled:true,model_ready:true,
                scope,active,messages,context_selection:selected,context_label:problemContext?'문제 1101':'일반 학습 질문',
                context_notice:operation==='bootstrap'&&!problemContext?'현재 화면 자료 미연결 · 본문과 예시코드를 확인할 수 없습니다.':undefined})});
            }
            return route.fulfill({contentType:'text/html',body:html});
          });
          await page.goto('https://chat.test'+urlPath);
          const launcher=page.locator('[data-chat-open]');
          if (view==='guest') {
            assert.equal(await launcher.count(),0);assert.equal(requests,0);checks+=2;
            await context.close();continue;
          }
          await launcher.waitFor();assert.equal(await launcher.count(),1);checks++;
          if (view!=='submission') { assert.equal(requests,0);checks++; }
          const before=await launcher.boundingBox();
          assert.equal(Math.round(before.width),52);assert.equal(Math.round(before.height),52);checks+=2;
          assert(before.x>=0&&before.y>=0&&before.x+before.width<=viewport.width&&before.y+before.height<=viewport.height);checks++;
          if (view==='home') { await page.screenshot({path:path.join(output,`floating-home-${viewport.width}-${theme}.png`)}); }
          await page.evaluate(()=>{
            const content=document.createElement('section');content.className='ojp-section';
            for(let i=0;i<45;i++){const paragraph=document.createElement('p');paragraph.textContent='학습 기록 '+(i+1);content.append(paragraph);}
            document.querySelector('main').append(content);
          });
          await page.evaluate(()=>window.scrollTo(0,document.body.scrollHeight));
          assert(await page.evaluate(()=>window.scrollY)>100);checks++;
          const after=await launcher.boundingBox();assert.equal(after.y,before.y);assert.equal(after.x,before.x);checks++;
          await page.evaluate(()=>window.scrollTo(0,0));
          await launcher.click();await page.locator('dialog[open]').waitFor();
          await page.locator('dialog').getByText(problemContext?'문제 1101':'일반 학습 질문',{exact:true}).waitFor();
          await page.waitForFunction(()=>!document.querySelector('.ojp-learning-chat__form [type="submit"]').disabled);
          const draft=page.locator('[name="include_draft"]').locator('..');
          assert.equal(await draft.isVisible(),problemContext);checks++;
          assert.equal(await page.locator('dialog').getByText(/현재 화면 자료 미연결|학생 기준 전송 미리보기/).count(),0); checks++;
          await page.locator('[name="question"]').fill('함수는 무엇인가요?');
          await page.locator('.ojp-learning-chat__form [type="submit"]').click();
          await page.getByText('함수는 여러 명령에 이름을 붙여 다시 사용할 수 있게 합니다.',{exact:true}).waitFor();
          assert.equal(sent,1);checks++;
          assert.equal(await page.locator('dialog [data-chat-context-notice],dialog [data-chat-screen-preview]').count(),0);checks++;
          const rect=await page.locator('dialog').boundingBox();
          assert(rect.x>=0&&rect.y>=0&&rect.x+rect.width<=viewport.width+1&&rect.y+rect.height<=viewport.height+1);checks++;
          const sendBounds=await page.locator('.ojp-learning-chat__form [type="submit"]').boundingBox();
          assert(sendBounds.x+sendBounds.width>rect.x+rect.width-30);checks++;
          if (['home','console','contest','physical'].includes(view)) { await page.screenshot({path:path.join(output,`global-${view}-${viewport.width}-${theme}.png`)}); }
          await page.keyboard.press('Escape');await page.waitForFunction(()=>document.querySelector('[data-chat-open]')===document.activeElement);
          assert.equal(await page.locator('dialog').evaluate(el=>el.open),false);assert.deepEqual(errors,[]);checks+=2;
          await context.close();
        }
      }
    }
    fs.writeFileSync(path.join(output,'surface-result.json'),JSON.stringify({status:'passed',checks,routes:15,scope:'desktop/mobile, light/dark, mock backend',time:new Date().toISOString()},null,2));
    console.log(`Learning chat global surfaces: ${checks} checks passed (15 routes; desktop/mobile; light/dark; mock replies).`);
    fs.writeFileSync(path.join(output,'surface-result.json'),JSON.stringify({status:'passed',checks,routes:15,scope:'mock backend; desktop/mobile; light/dark'},null,2));
  } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exit(1);});
