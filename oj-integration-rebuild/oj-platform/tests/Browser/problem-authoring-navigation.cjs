const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(__dirname, '../..');
const output = process.env.OJ_AUTHORING_ARTIFACTS;
let checks = 0;
const cases = [];
function check(value, message) { assert.ok(value, message); checks++; }
const rendered = execFileSync(process.env.PHP_BINARY || 'php', [path.join(root, 'tests/Support/render-problem-authoring.php')], {encoding:'utf8'});
const start = rendered.indexOf('<!doctype html>');
assert.ok(start >= 0);
const html = rendered.slice(start, rendered.indexOf('</html>') + 7);

(async () => {
  const browser = await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH || process.env.CHROME_PATH});
  try {
    if (output) fs.mkdirSync(output,{recursive:true});
    for (const width of [320,390,768,1440]) for (const scheme of ['light','dark']) {
      const page = await browser.newPage({viewport:{width,height:900}});
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.route('**/*', route => route.request().url() === 'http://authoring.test/oj-console/problems/edit'
        ? route.fulfill({contentType:'text/html; charset=utf-8',body:html}) : route.abort());
      await page.goto('http://authoring.test/oj-console/problems/edit');
      await page.locator('html').evaluate((element,value) => element.dataset.ojpScheme=value,scheme);
      await page.waitForFunction(() => document.querySelectorAll('[data-ojp-authoring-nav] [aria-current="location"]').length === 1);
      const nav = page.locator('[data-ojp-authoring-nav]');
      const sections = ['basic','content','classification','code'];
      check(await nav.locator('a').count()===4,'all original section links remain');
      const boundary = await page.evaluate(() => {
        const panel=document.querySelector('.ojp-problem-ai-draft');
        const bar=document.querySelector('.ojp-authoring-savebar');
        const ai=panel.querySelector('button[type=submit]').getBoundingClientRect();
        const cancel=bar.querySelector('a').getBoundingClientRect();
        const save=bar.querySelector('button').getBoundingClientRect();
        return {gap:bar.getBoundingClientRect().top-panel.getBoundingClientRect().bottom,
          inset:panel.getBoundingClientRect().bottom-ai.bottom,buttonGap:save.left-cancel.right,
          padding:getComputedStyle(bar.querySelector('.ojp-command-group')).padding,
          singleSelectHeight:document.querySelector('[data-ojp-problem-editor] select[name=difficulty_score]').getBoundingClientRect().height,
          choiceGap:(()=>{const choice=document.querySelector('.ojp-segmented-field__options label');return choice.querySelector('span').getBoundingClientRect().left-choice.querySelector('input').getBoundingClientRect().right;})(),
          bottom:getComputedStyle(bar).bottom,overflow:document.documentElement.scrollWidth-innerWidth};
      });
      check(boundary.gap>=16,'AI and problem forms are visibly separated');
      check(boundary.inset>=16,'AI action has internal bottom padding');
      check(boundary.buttonGap>=7,'cancel and save have a gap');
      check(boundary.padding==='0px','savebar does not compound command-group padding');
      check(boundary.bottom==='auto','top sticky savebar has no conflicting bottom constraint');
      check(boundary.overflow<=1,'actual console and editor have no page overflow');
      check(boundary.singleSelectHeight<=60,'single-choice select does not stretch to the neighboring topic list height');
      check(boundary.choiceGap>=7,'radio and option text have space inside the shared choice control');
      if (output) {
        await page.evaluate(()=>{const panel=document.querySelector('.ojp-problem-ai-draft');window.scrollTo(0,panel.getBoundingClientRect().bottom+scrollY-innerHeight/2);});
        await page.screenshot({path:path.join(output,`boundary-${width}-${scheme}.png`)});
      }
      const title = page.locator('[data-ojp-problem-editor] input[name=title]');
      await title.fill('간격과 현재 위치 검증');
      for (const id of sections) {
        await page.evaluate(key => {
          const section=document.getElementById('ojp-authoring-'+key);
          const offset=parseFloat(getComputedStyle(section).scrollMarginTop)||0;
          window.scrollTo(0,section.getBoundingClientRect().top+scrollY-offset+2);
        },id);
        await page.waitForFunction(key => document.querySelector('[data-ojp-authoring-nav] [aria-current="location"]').hash==='#ojp-authoring-'+key,id);
        check(await nav.locator('[aria-current="location"]').count()===1,'scroll marks exactly one actual section');
        check(await title.inputValue()==='간격과 현재 위치 검증','navigation preserves the author draft');
        check(await title.evaluate(element=>document.activeElement===element),'automatic tracking never moves the editing focus');
      }
      await page.evaluate(() => window.scrollTo(0,document.documentElement.scrollHeight));
      await page.waitForFunction(() => document.querySelector('[data-ojp-authoring-nav] [aria-current="location"]').hash==='#ojp-authoring-code');
      check(await page.evaluate(() => location.hash)==='','automatic tracking leaves URL history alone');
      await page.evaluate(() => document.querySelector('[data-ojp-authoring-nav] a[href="#ojp-authoring-content"]').click());
      await page.waitForFunction(() => document.querySelector('[data-ojp-authoring-nav] [aria-current="location"]').hash==='#ojp-authoring-content');
      check(await page.evaluate(() => location.hash)==='#ojp-authoring-content','native hash navigation works');
      check(await page.evaluate(()=>document.getElementById('ojp-authoring-content').getBoundingClientRect().top>=document.querySelector('.ojp-authoring-savebar').getBoundingClientRect().bottom+8),'native section target clears the resized sticky savebar');
      check(await page.locator('[data-ojp-problem-editor]').evaluate(form => new FormData(form).get('problem_id'))==='1100','save still targets the original problem');
      await page.locator('#ojp-authoring-content').evaluate(section => {section.style.minHeight='1400px';});
      await page.evaluate(() => window.scrollTo(0,document.getElementById('ojp-authoring-classification').getBoundingClientRect().top+scrollY-142));
      await page.waitForFunction(() => document.querySelector('[data-ojp-authoring-nav] [aria-current="location"]').hash==='#ojp-authoring-classification');
      check(true,'tracking follows dynamic rich-editor height changes');
      const barTop=await page.locator('.ojp-authoring-savebar').evaluate(element=>element.getBoundingClientRect().top);
      check(Math.abs(barTop-(width<=767?56:64))<2,'savebar stays below the actual console header');
      check(errors.length===0,'UI initializes without uncaught script errors');
      if(output)await page.screenshot({path:path.join(output,`problem-${width}-${scheme}.png`)});
      cases.push({width,scheme,boundary,barTop});
      await page.close();
    }
    const result={status:'passed',checks,cases,limits:'Production PHP, stylesheet and JS; isolated console/identity, no live saves or AI.'};
    if(output)fs.writeFileSync(path.join(output,'result.json'),JSON.stringify(result,null,2)+'\n');
    console.log(JSON.stringify({status:result.status,checks,cases:cases.length}));
  } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
