import assert from 'node:assert/strict';
import {readFile,writeFile,mkdir} from 'node:fs/promises';
import {createHash} from 'node:crypto';
import {execFileSync} from 'node:child_process';
import {createServer} from 'node:http';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {platformUiHead,servePlatformUi} from './lib/platform-ui-fixture.mjs';
import {loadPlaywright,browserLaunchOptions} from './lib/playwright-runtime.mjs';

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
const out=process.env.OJAI_ARTIFACT_DIR||path.join(root,'tests/artifacts/native-review-toolbar');
await mkdir(out,{recursive:true});
const worksheet='01K5A00000000000000000000W';
const markup=execFileSync(process.env.OJAI_PHP||'D:/php/php.exe',['tests/fixtures/render-workflow-page.php','assessment',JSON.stringify({type:'submission',stage:'report',worksheet_id:worksheet})],{cwd:root,encoding:'utf8',env:{...process.env,OJAI_PLATFORM_LOCAL_NAV:'1'}});
const fixture=await readFile(path.join(root,'tests/fixtures/submission-evaluation-review-workbench-visual.html'),'utf8');
const dataScript=fixture.match(/<script>([\s\S]*?)<\/script>/)[1];
// Transport DTOs exercise production SSR/JS only. The existing native-document
// browser suite independently executes mutations against the real PHP service.
const transport=`(()=>{
 const previous=window.fetch;
 let samples;
 async function evaluations(){if(!samples){const response=await previous('/submission-evaluations?limit=100'),value=await response.json(),base=value.data.items[0];samples=Array.from({length:31},(_,i)=>({...structuredClone(base),id:i?'toolbar-evaluation-'+i:base.id,state:'reviewed',learner:i?{user_id:100+i,display_name:'배정 학생 '+(i+1)}:base.learner}));}return samples;}
 window.fetch=async(url,options={})=>{
  const target=new URL(url,location.href);
  if(target.pathname.endsWith('/assessment-workflow/commands')){
   const command=JSON.parse(options.body);if(command.action!=='read')throw Error('Layout fixture permits read only');
   return new Response(JSON.stringify({data:{revision:0,source:{sourceRevision:'source-1',rubricRevision:'rubric-1',hasSubmission:true,metadata:{studentName:'검증 학생',title:'우리 동네 생태 관찰',submissionAvailable:true}},confirmedGrade:{revision:'a'.repeat(64),grade:{total:14,maximum:20}},outputs:{feedback:{},note:{},report:{}},publication:null}}),{headers:{'Content-Type':'application/json'}});
  }
  if(target.pathname.endsWith('/submission-evaluations'))return new Response(JSON.stringify({data:{items:await evaluations()},meta:{next_cursor:''}}),{headers:{'Content-Type':'application/json'}});
  if(target.pathname.endsWith('/submission-evaluation-roster')){
   const data={data:{items:(await evaluations()).map((item,i)=>({id:'layout-target-'+i,learner:item.learner,assigned:true,current_member:true,status:'submitted',submission:{id:item.submission.id,official_revision_id:item.submission.source_revision_id}}))},meta:{next_cursor:''}};
   return new Response(JSON.stringify(data),{headers:{'Content-Type':'application/json'}});
  }
  if(target.pathname.endsWith('/submission-evaluation-candidates'))return new Response(JSON.stringify({data:{items:[]},meta:{next_cursor:''}}),{headers:{'Content-Type':'application/json'}});
  if(target.pathname.includes('/submission-evaluations/')){const response=await previous(url,options),value=await response.json();if(value.data?.evaluation)value.data.evaluation.state='reviewed';return new Response(JSON.stringify(value),{headers:{'Content-Type':'application/json'}});}
  return previous(url,options);
 };
})();`;
const html=`<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">${platformUiHead()}${['admin-shell','worksheet-workflow','worksheet-evaluation-workbench','submission-evaluation-review-workbench','submission-document'].map(name=>`<link rel="stylesheet" href="/resources/css/${name}.css">`).join('')}</head><body class="ojp-app"><main style="margin:auto;max-width:1440px;padding:16px">${markup}</main><script>${dataScript}</script><script>${transport}</script>${['worksheet-workflow','learner-labels','submission-document','native-assessment-documents','submission-evaluation-review-workbench'].map(name=>`<script src="/resources/js/${name}.js"></script>`).join('')}</body></html>`;
const server=createServer(async(req,res)=>{
 try{const url=new URL(req.url,'http://fixture.local');if(await servePlatformUi(url,res))return;
  if(!url.pathname.startsWith('/resources/')){res.setHeader('Content-Type','text/html; charset=utf-8');res.end(html);return;}
  const file=path.resolve(root,'.'+decodeURIComponent(url.pathname));if(!file.startsWith(root+path.sep))throw Error('Path rejected');
  res.setHeader('Content-Type',file.endsWith('.js')?'text/javascript':'text/css');res.end(await readFile(file));
 }catch(error){res.writeHead(500).end(error.message);}
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const pw=await loadPlaywright(),browser=await pw.chromium.launch(browserLaunchOptions());
const records=[],errors=[];
try{
 for(const width of[1440,1024,768,390,320])for(const theme of['light','dark']){
  const context=await browser.newContext({viewport:{width,height:1000},hasTouch:true,colorScheme:theme});
  const page=await context.newPage();page.on('pageerror',error=>errors.push(error.message));
  await page.goto('http://127.0.0.1:'+server.address().port+'/?worksheet_id='+worksheet+'&stage=report');
  await page.waitForFunction(()=>!!window.OJP?.theme);await page.evaluate(value=>window.OJP.theme.setScheme(value),theme);
  try{await page.locator('[data-review-action="select"]').nth(30).waitFor();}catch(error){await writeFile(path.join(out,'failed-body.txt'),await page.locator('body').innerText());await page.screenshot({path:path.join(out,'failed-layout.png'),fullPage:true});errors.push(error.message);throw error;}
  await page.locator('[data-native-document-bulk] [data-native-bulk-kind]').waitFor();
  await page.evaluate(()=>document.fonts.ready);
  const rootEl=page.locator('#oj-ai-submission-review-app');
  const bulk=rootEl.locator(':scope > [data-native-document-bulk]');assert.equal(await bulk.count(),1,'Bulk toolbar is a full-width sibling, not a filter/navigation child');
  assert.equal(await page.locator('[data-review-action="select"]').count(),31);
  assert.match(await bulk.innerText(),/현재 명단 31건/);
  const geometry=await page.evaluate(()=>{
   const root=document.querySelector('#oj-ai-submission-review-app'),bulk=root.querySelector('[data-native-document-bulk]');
   const rect=el=>{const r=el.getBoundingClientRect();return {x:r.x,y:r.y,width:r.width,height:r.height,bottom:r.bottom,right:r.right};};
   const styles=selector=>{const el=bulk.querySelector(selector),s=getComputedStyle(el);return {rect:rect(el),display:s.display,flex:s.flex,flexBasis:s.flexBasis,align:s.alignItems,container:s.container,width:s.width};};
   return {root:rect(root),bulk:rect(bulk),select:rect(bulk.querySelector('select')),tools:styles('.oj-ai-native-documents__tools'),field:styles('label'),buttons:[...bulk.querySelectorAll('button')].map(rect),nav:rect(root.querySelector('[data-review-action="toggle-roster"]')),summary:rect(root.querySelector('[data-participant-filters]>summary')),overflow:document.documentElement.scrollWidth-innerWidth};
  });
  await writeFile(path.join(out,`geometry-${width}-${theme}.json`),JSON.stringify(geometry,null,2));await page.screenshot({path:path.join(out,`probe-${width}-${theme}.png`)});
  assert.equal(geometry.overflow,0);assert(Math.abs(geometry.root.width-geometry.bulk.width)<2,'Bulk actions use the available assessment width');
  assert(geometry.buttons.every(r=>r.height>=44),'Bulk buttons keep 44px touch targets');
  assert(geometry.nav.height>=44&&geometry.summary.height>=44,'Roster toggle and scope summary keep 44px touch targets');
  if(width>=768){assert(Math.abs(geometry.select.bottom-geometry.buttons[0].bottom)<2,'Kind and buttons align at their lower edge');assert(Math.abs(geometry.buttons[0].bottom-geometry.buttons[1].bottom)<2);}
  if(width===1440)assert(geometry.summary.x-geometry.nav.right<25,'Navigation and scope summary stay adjacent');
  for(const kind of['feedback','note','report']){
   await bulk.locator('select').selectOption(kind);
   assert(await bulk.getByRole('button',{name:({feedback:'피드백',note:'특기사항',report:'보고서'})[kind]+' 일괄 생성',exact:true}).isVisible());
   assert(await bulk.getByRole('button',{name:({feedback:'피드백',note:'특기사항',report:'보고서'})[kind]+' 일괄 승인',exact:true}).isVisible());
  }
  await bulk.locator('[data-native-bulk-include="feedback"]').check();await bulk.locator('[data-native-bulk-include="note"]').check();await bulk.locator('[data-native-bulk-submission]').check();
  assert(await bulk.locator('[data-native-bulk-submission]').isChecked());
  assert(await bulk.locator('.oj-ai-native-documents__option-items label').evaluateAll(nodes=>nodes.every(el=>el.getBoundingClientRect().height>=44)),'Report option labels retain 44px hit areas');
  const filter=page.locator('[data-participant-filters]');await filter.locator('summary').click();assert(await filter.evaluate(el=>el.open));
  assert(await page.locator('[data-review-field="context"]').isVisible());assert(await page.locator('[data-review-field="assignment"]').isVisible());
  assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
  await filter.locator('summary').click();
  const toggle=page.locator('[data-review-action="toggle-roster"]');await toggle.click();assert.equal(await toggle.getAttribute('aria-expanded'),'false');await toggle.click();assert.equal(await toggle.getAttribute('aria-expanded'),'true');
  await page.locator('[data-review-field="search"]').fill('존재하지 않는 학생');assert.equal(await page.locator('[data-review-action="select"]:visible').count(),0);
  assert(await bulk.locator('[data-native-document-action="bulk-generate"]').isDisabled());assert(await bulk.locator('[data-native-document-action="bulk-approve"]').isDisabled());assert.match(await bulk.innerText(),/현재 명단 0건/);
  await page.locator('[data-review-field="search"]').fill('');await page.locator('[data-review-action="select"]').nth(30).waitFor();
  await bulk.locator('select').selectOption('feedback');
  const generate=bulk.getByRole('button',{name:'피드백 일괄 생성',exact:true});await generate.click();
  const dialog=page.locator('dialog.oj-ai-native-documents__bulk-dialog[open]');await dialog.locator('[data-target]').nth(30).waitFor();
  assert(!/[a-f0-9]{64}/.test(await dialog.innerText()),'CAS hashes are preserved in payload/data, not the primary teacher text');
  assert.match(await dialog.innerText(),/확정 14 \/ 20점/);assert.equal(await dialog.locator('[data-grade-revision="'+'a'.repeat(64)+'"]').count(),31);
  const modal=await dialog.evaluate(el=>{const header=el.querySelector('header'),body=el.querySelector('.ojp-dialog__body'),footer=el.querySelector('footer'),r=el.getBoundingClientRect(),f=footer.getBoundingClientRect();return {headerPad:parseFloat(getComputedStyle(header).paddingLeft),bodyPad:parseFloat(getComputedStyle(body).paddingLeft),footerPad:parseFloat(getComputedStyle(footer).paddingLeft),height:r.height,bodyScroll:body.scrollHeight,bodyHeight:body.clientHeight,footerBottom:f.bottom,viewport:innerHeight,scheme:window.OJP.theme.get().resolvedScheme,background:getComputedStyle(el).backgroundColor,color:getComputedStyle(el).color};});
  assert.equal(modal.scheme,theme);const channel=Number(modal.background.match(/\d+/)[0]);assert(theme==='dark'?channel<100:channel>200,'The actual modal surface changes with the shared light/dark palette');
  assert(modal.headerPad>=(width<=390?16:20));assert(modal.bodyPad>=(width<=390?16:20));assert(modal.footerPad>=(width<=390?16:20));assert(modal.bodyScroll>modal.bodyHeight,'Long target list scrolls while its action footer stays visible');assert(modal.footerBottom<=modal.viewport);
  await dialog.locator('[data-target="0"]').uncheck();assert.equal(await dialog.locator('[data-target]:checked').count(),30);
  if((width===1440&&theme==='light')||(width===390&&theme==='dark'))await page.screenshot({path:path.join(out,`bulk-dialog-${width}-${theme}.png`)});
  await page.keyboard.press('Escape');await dialog.waitFor({state:'detached'});await page.waitForFunction(()=>document.activeElement===document.querySelector('[data-native-document-bulk] [data-native-document-action="bulk-generate"]'),null,{timeout:3000});
  const focus=await generate.evaluate(el=>({matches:el===document.activeElement,actual:document.activeElement?.outerHTML,expected:el.outerHTML}));await writeFile(path.join(out,'focus-last.json'),JSON.stringify(focus,null,2));assert(focus.matches,'Escape returns keyboard focus to the exact bulk action');
  await page.screenshot({path:path.join(out,`toolbar-${width}-${theme}.png`),fullPage:false});
  const cdp=await context.newCDPSession(page);await cdp.send('DOM.enable');await cdp.send('CSS.enable');const doc=await cdp.send('DOM.getDocument');const {nodeId}=await cdp.send('DOM.querySelector',{nodeId:doc.root.nodeId,selector:'[data-native-document-bulk] button'});const fonts=await cdp.send('CSS.getPlatformFontsForNode',{nodeId});assert(fonts.fonts.some(font=>font.isCustomFont&&font.glyphCount>0),'Actual toolbar glyphs use the loaded canonical custom font');
  records.push({width,theme,geometry,modal,fonts:fonts.fonts,rosterCount:31,checks:['full-width bulk sibling','kind/actions aligned','adjacent scope summary','all 3 kinds visible','include feedback/note/submission controls','filter opens','roster collapse/reopen','empty search/recovery','44px touch','actual custom glyph','no page overflow','modal padding and independent scroll/footer','readable score and status without primary hashes','31 exact revision data preserved','target selection','Escape/focus return']});
  await context.close();
 }
 assert.deepEqual(errors,[]);
}finally{
 await browser.close();await new Promise(resolve=>server.close(resolve));
 const sourcePaths=['src/Platform/Worksheet_Evaluation_Workbench_Page_Handler.php','resources/js/native-assessment-documents.js','resources/js/submission-evaluation-review-workbench.js','resources/css/submission-evaluation-review-workbench.css'];
 const sources=await Promise.all(sourcePaths.map(async p=>({path:p,sha256:createHash('sha256').update(await readFile(path.join(root,p))).digest('hex')})));
 await writeFile(path.join(out,'toolbar-layout.json'),JSON.stringify({status:records.length===10&&!errors.length?'passed':'failed',scope:'Actual production Page SSR and JS/CSS with 31 synthetic assigned-target read DTOs; no live WP DB and no fake mutation success. Real service mutation coverage is recorded separately.',sources,records,errors},null,2)+'\n');
}
console.log('PASS native assessment toolbar 31 targets × 5 widths × light/dark:',records.length);
