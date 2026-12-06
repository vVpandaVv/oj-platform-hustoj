const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright');

(async () => {
  const root = path.resolve(__dirname, '../..');
  const output = path.resolve(root, '../../_notes/verification/learning-chat-global-2026-11-21');
  fs.mkdirSync(output, {recursive:true});
  const html = execFileSync('D:/php/php.exe', ['tests/Visual/render-learning-chat.php'], {cwd:root, encoding:'utf8'});
  const browser = await chromium.launch({channel:'chrome', headless:true});
  let checks = 0;
  try {
    for (const viewport of [{width:1440,height:900}, {width:390,height:844}]) {
      for (const theme of ['light','dark']) {
        const context = await browser.newContext({viewport, colorScheme:theme});
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        let active = null;
        let messages = [];
        let sent = 0;
        let polls = 0;
        await page.route('**/*', async route => {
          const url = new URL(route.request().url());
          assert.equal(url.hostname, 'chat.test');
          if (url.pathname === '/empty.js') { return route.fulfill({contentType:'text/javascript',body:''}); }
          if (url.pathname.startsWith('/resources/')) {
            const asset = path.join(root, url.pathname);
            return route.fulfill({contentType:url.pathname.endsWith('.css')?'text/css':url.pathname.endsWith('.svg')?'image/svg+xml':'text/javascript', body:fs.readFileSync(asset)});
          }
          if (url.pathname === '/ajax') {
            const body = route.request().postData() || '';
            const field = name => new RegExp('name="' + name + '"\\r\\n\\r\\n([^\\r]*)').exec(body)?.[1] || '';
            assert.equal(field('nonce'), 'fixture-only');
            assert.equal(field('submission_id'), '503');
            const operation = field('operation');
            if (operation === 'send') {
              sent++;
              assert.equal(field('draft_source'), 'print("초안")');
              assert.match(field('request_id'), /^[a-f0-9]{64}$/);
              active = {request_id:field('request_id'), status:'queued', scope:'fixture', question:field('question')};
            }
            if (operation === 'status' && active?.status === 'queued') {
              polls++;
              active.status = 'running'; active.partial = 'end는 print()가 출력 끝에 붙이는 문자열입니다.';
            } else if (operation === 'status' && active?.status === 'running') {
              polls++;
              if (polls === 2) { active.partial += '\n기본값은 줄바꿈(\\n)입니다.\n\n    print("A", end=" ")\n    print("B")'; }
              else {
                active.status = 'completed'; active.message = '답변이 도착했습니다.'; delete active.partial;
                messages = [{role:'user',text:active.question}, {role:'assistant',text:'end는 print()가 출력 끝에 붙이는 문자열입니다. 기본값은 줄바꿈(\\n)입니다.\n\n예를 들어 다음 두 줄을 실행하면:\n    print("A", end=" ")\n    print("B")\n\n출력은 A B가 됩니다. 첫 번째 print()는 줄바꿈 대신 공백을 붙입니다. 여러 값을 같은 줄에 출력할 때 사용합니다.'}];
              }
            }
            if (operation === 'clear') { active = null; messages = []; }
            return route.fulfill({contentType:'application/json', body:JSON.stringify({ok:true,enabled:true,chat_enabled:true,model_ready:true,scope:'fixture',active,messages,context_label:'문제 1101',...(operation==='bootstrap'?{notice:'같은 문제에서 최근 3회 연속 오답·오류가 발생했습니다.'}:{})})});
          }
          return route.fulfill({contentType:'text/html',body:html});
        });
        await page.goto('https://chat.test/submissions/503');
        await page.locator('[data-learning-repeat-notice]').waitFor({timeout:5000}).catch(async error => {
          console.error({errors, status:await page.locator('[data-chat-status]').textContent(), html:await page.locator('[data-ojp-learning-assistant]').getAttribute('data-submission-id')});
          throw error;
        });
        await page.locator('[data-chat-open]').click();
        await page.locator('dialog[open]').waitFor();
        await page.locator('[name="include_draft"]').check();
        await page.locator('[name="question"]').fill('print()의 end는 무슨 뜻이고 언제 사용하나요?');
        await page.locator('.ojp-learning-chat__form [type="submit"]').click();
        await page.getByText('end는 print()가 출력 끝에 붙이는 문자열입니다.', {exact:true}).waitFor();
        assert.equal(active.status,'running'); assert.equal(messages.length,0); checks += 2;
        await page.locator('[data-chat-messages]').getByText(/print\("A", end=" "\)/).waitFor();
        assert.equal(active.status,'running'); checks++;
        await page.getByText(/여러 값을 같은 줄에 출력할 때 사용합니다/).waitFor();
        assert.equal(sent,1); assert.equal(polls,3); checks += 2;
        assert.equal(await page.locator('[data-chat-messages] img').count(),0); checks++;
        const rect = await page.locator('dialog').boundingBox();
        const background = await page.locator('dialog').evaluate(el=>getComputedStyle(el).backgroundColor);
        assert.equal(background, theme==='dark'?'rgb(44, 44, 46)':'rgb(255, 255, 255)'); checks++;
        assert(rect.x>=0 && rect.y>=0 && rect.x+rect.width<=viewport.width+1 && rect.y+rect.height<=viewport.height+1); checks++;
        for (const selector of ['[data-chat-close]','.ojp-learning-chat__form [type="submit"]']) {
          const bounds = await page.locator(selector).boundingBox();
          assert(bounds && bounds.x>=rect.x && bounds.x+bounds.width<=rect.x+rect.width+1); checks++;
        }
        await page.screenshot({path:path.join(output,`chat-${viewport.width}-${theme}.png`),fullPage:true});
        await page.keyboard.press('Escape');
        await page.waitForFunction(()=>document.querySelector('[data-chat-open]')===document.activeElement);
        assert.equal(await page.locator('dialog').evaluate(el=>el.open),false); checks++;
        assert.equal(await page.locator('[data-chat-open]').evaluate(el=>el===document.activeElement),true); checks++;
        await page.waitForTimeout(2200);
        assert.equal(polls,3); checks++;
        // 2.5.29: assistant Markdown renders as DOM; raw HTML and unsafe links stay literal.
        messages[1].text = '## 핵심 정리\n**굵게** 쓰고 `print()`를 *기울여* 봅니다.\n\n- 첫째 항목\n  - 안쪽 항목\n- 둘째 항목\n\n1. 하나\n2. 둘\n\n```python\nprint("A", end=" ")\n```\n\n| 인자 | 뜻 |\n|---|---|\n| end | 끝에 붙는 문자열 |\n\n> 기본값은 줄바꿈입니다.\n\n[파이썬 문서](https://docs.python.org/3/) [위험](javascript:alert(1))';
        await page.locator('[data-chat-open]').click();
        const bubble = page.locator('[data-chat-messages] [data-chat-role="assistant"] .ojp-learning-chat__bubble').last();
        await bubble.locator('strong', {hasText:'굵게'}).waitFor();
        const md = await bubble.evaluate(el => ({
          heading: el.querySelector('.ojp-learning-chat__heading')?.textContent,
          code: el.querySelector('p code')?.textContent, em: el.querySelector('em')?.textContent,
          nested: el.querySelectorAll('ul > li > ul > li').length, ordered: el.querySelectorAll('ol > li').length,
          pre: el.querySelector('pre code')?.textContent, lang: el.querySelector('pre code')?.dataset.language,
          th: el.querySelectorAll('table th').length, td: el.querySelector('table td')?.textContent,
          quote: el.querySelector('blockquote')?.textContent.trim(),
          links: [...el.querySelectorAll('a')].map(a => [a.getAttribute('href'), a.target, a.rel]),
          raw: /\*\*|```|^##/m.test(el.textContent), bubbleWidth: el.getBoundingClientRect().width, scrollWidth: el.scrollWidth,
        }));
        assert.equal(md.heading, '핵심 정리'); assert.equal(md.code, 'print()'); assert.equal(md.em, '기울여');
        assert.equal(md.nested, 1); assert.equal(md.ordered, 2); assert.equal(md.pre, 'print("A", end=" ")'); assert.equal(md.lang, 'python');
        assert.equal(md.th, 2); assert.equal(md.td, 'end'); assert.equal(md.quote, '기본값은 줄바꿈입니다.');
        assert.deepEqual(md.links, [['https://docs.python.org/3/', '_blank', 'noopener noreferrer nofollow']]);
        assert.equal(md.raw, false); assert(md.scrollWidth <= Math.ceil(md.bubbleWidth) + 1); checks += 14;
        // 2.5.30: LaTeX in a completed answer is typeset by the bundled MathJax; code stays literal.
        await page.keyboard.press('Escape');
        await page.waitForFunction(()=>document.querySelector('[data-chat-open]')===document.activeElement);
        messages[1].text = '넓이는 $S = \\frac{1}{2}ah$ 이고 $a*b*c$ 처럼 곱도 씁니다.\n\n$$\\sum_{i=1}^{n} i = \\frac{n(n+1)}{2}$$\n\n코드 `print("$x$")` 와 금액 \\$10 은 그대로입니다.';
        await page.locator('[data-chat-open]').click();
        await bubble.locator('mjx-container').first().waitFor({timeout:15000});
        const tex = await bubble.evaluate(el => ({
          math: el.querySelectorAll('mjx-container').length, display: el.querySelectorAll('mjx-container[display="true"]').length,
          errors: el.querySelectorAll('mjx-merror').length, em: el.querySelectorAll('em').length,
          code: el.querySelector('code')?.textContent, text: el.innerText,
          bubbleWidth: el.getBoundingClientRect().width, scrollWidth: el.scrollWidth,
        }));
        assert.equal(tex.math, 3); assert.equal(tex.display, 1); assert.equal(tex.errors, 0); assert.equal(tex.em, 0);
        assert.equal(tex.code, 'print("$x$")'); assert(tex.text.includes('$10')); assert(!tex.text.includes('\\frac'));
        assert(tex.scrollWidth <= Math.ceil(tex.bubbleWidth) + 1); checks += 8;
        await page.screenshot({path:path.join(output,`chat-latex-${viewport.width}-${theme}.png`),fullPage:true});
        await page.keyboard.press('Escape');
        await page.waitForFunction(()=>document.querySelector('[data-chat-open]')===document.activeElement);
        messages[1].text += '\n<img src=x onerror=alert(1)>';
        await page.locator('[data-chat-open]').click();
        await page.getByText(/<img src=x onerror=alert\(1\)>/).waitFor();
        assert.equal(await page.locator('[data-chat-messages] img').count(),0); checks++;
        await page.locator('[data-chat-clear]').click();
        await page.waitForFunction(()=>document.querySelector('[data-chat-messages]').children.length===0);
        assert.deepEqual(errors,[]); checks++;
        await context.close();
      }
    }
    console.log(`Learning chat browser: ${checks} checks passed across desktop/mobile and light/dark.`);
  } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exit(1);});
