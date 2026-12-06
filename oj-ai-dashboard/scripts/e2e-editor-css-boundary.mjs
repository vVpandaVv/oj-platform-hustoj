import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {readFile,mkdir,writeFile} from 'node:fs/promises';
import path from 'node:path';
import {fileURLToPath,pathToFileURL} from 'node:url';
import {platformUiHead,servePlatformUi} from './lib/platform-ui-fixture.mjs';
import {loadPlaywright,browserLaunchOptions} from './lib/playwright-runtime.mjs';

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
const out=path.join(root,'tests/artifacts/editor-css-boundary');await mkdir(out,{recursive:true});
const server=createServer(async(req,res)=>{
 const url=new URL(req.url,'http://fixture');if(await servePlatformUi(url,res))return;
 if(url.pathname==='/builder.css'){res.setHeader('Content-Type','text/css');res.end(await readFile(path.join(root,'resources/assets/builder/plate-template-builder.css')));return;}
 res.setHeader('Content-Type','text/html;charset=utf-8');res.end(`<!doctype html><html lang="ko"><meta charset="utf-8">${platformUiHead()}<body class="ojp-app"><main style="padding:24px"><nav class="ojp-tabs"><a href="#one" aria-current="page">현재 작업</a><a href="#two">다음 작업</a></nav><button class="ojp-button">저장</button><p style="margin:19px"><a href="#reference">본문 참조</a></p><div class="flex" id="outside-utility">일반 본문</div></main></body></html>`);
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const origin='http://127.0.0.1:'+server.address().port,{chromium}=await loadPlaywright();let browser;
const errors=[],checks=[];
try{
 browser=await chromium.launch({...browserLaunchOptions(),headless:true});const page=await browser.newPage({viewport:{width:1440,height:1000}});page.on('pageerror',e=>errors.push(e.message));
 await page.goto(origin);await page.waitForFunction(()=>window.OJP?.theme);await page.evaluate(()=>document.fonts.ready);
 const snapshot=()=>page.evaluate(()=>[...document.querySelectorAll('main,main nav a,main button,main p,main p a,#outside-utility')].map(el=>{const s=getComputedStyle(el);return {text:el.textContent,style:Object.fromEntries(['fontFamily','fontSize','lineHeight','color','backgroundColor','textDecorationLine','display','boxSizing','margin','padding','border','minHeight'].map(k=>[k,s[k]]))};}));
 const before=await snapshot();await page.addStyleTag({url:origin+'/builder.css'});await page.waitForTimeout(180);assert.deepEqual(await snapshot(),before,'Editor stylesheet must not change any outside host control, reference or utility-like class');checks.push('Compiled editor CSS leaves actual host tabs/buttons/reference/spacing/utility-like classes unchanged');
 await page.goto(pathToFileURL(path.join(root,'tests/fixtures/worksheet-workbench-visual.html')).href);await page.locator('[data-slate-editor]').waitFor();
 assert(await page.locator('#ws-plate-template-builder-root').evaluate(el=>el.classList.contains('hws-editor-scope')));checks.push('Actual editor root has the local style boundary');
 const trigger=page.locator('.hws-response-toolbar-button');await trigger.click();
 const menu=page.locator('.hws-response-menu:visible');await menu.waitFor();assert.equal(await menu.locator('[data-response-kind]').count(),10);
 const state=await menu.evaluate(el=>({scoped:!!el.closest('.hws-editor-scope'),portal:!!el.closest('#ojai-plate-portals'),background:getComputedStyle(el).backgroundColor,border:getComputedStyle(el).borderTopWidth,padding:getComputedStyle(el).padding}));
 assert(state.scoped&&state.portal,'Real Radix menu portal must share the editor boundary');assert.notEqual(state.background,'rgba(0, 0, 0, 0)');assert.notEqual(state.padding,'0px');checks.push('Actual Radix toolbar menu retains editor-local background/padding and portal tokens');
 await menu.getByRole('menuitem').first().focus();
 await page.keyboard.press('Escape');await menu.waitFor({state:'hidden'});await page.waitForFunction(el=>el===document.activeElement,await trigger.elementHandle());checks.push('Escape closes the actual ten-kind response menu and restores its trigger focus');
 await page.screenshot({path:path.join(out,'editor-boundary.png'),fullPage:true});assert.deepEqual(errors,[]);
 await writeFile(path.join(out,'result.json'),JSON.stringify({passed:true,scope:'Actual compiled CSS and actual Plate source runtime in isolated read fixtures; not a live WordPress write test',checks,portal:state,errors},null,2)+'\n');console.log('Editor CSS boundary browser passed:',checks.length);
}finally{if(browser)await browser.close();await new Promise(resolve=>server.close(resolve));}
