// Local-only acceptance of the debugger's memory picture and full recording
// with the shipped Ace UI and the actual Pyodide Worker (real mouse/keyboard).
const fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto');
const assert=require('node:assert/strict'),{spawn}=require('node:child_process');
const playwright=require(process.env.OCL_PLAYWRIGHT || 'playwright');
const engine=process.env.OCL_BROWSER_ENGINE || 'chromium';
if(!['chromium','firefox','webkit'].includes(engine))throw new Error('Unsupported browser engine');
const root=path.resolve(__dirname,'..');
const port=Number(process.env.OCL_EDITOR_PORT || ({chromium:33444,firefox:33445,webkit:33446})[engine]);
const origin='http://127.0.0.1:'+port,url=origin+'/?real=1';
const shots=process.env.OCL_SCREENSHOTS || '';
const report={status:'running',engine,hostPlatform:process.platform,fixture:url,scope:'debugger memory picture and full recording; no WordPress or Apple Safari acceptance',checks:[],errors:[],warnings:[],sourceSha256:{}};
for(const file of ['resources/js/lab.js','resources/js/worker-runtime.js','resources/js/pyodide-worker.js','resources/css/lab.css'])
 report.sourceSha256[file]=crypto.createHash('sha256').update(fs.readFileSync(path.join(root,file))).digest('hex');
const server=spawn(process.execPath,[path.join(__dirname,'editor-browser-server.cjs')],{cwd:root,env:{...process.env,OCL_EDITOR_PORT:String(port)},windowsHide:true,stdio:['ignore','pipe','pipe']});
let browser;
function pass(label){report.checks.push(label);console.log('PASS ['+engine+'] '+label);}
const CODE=['def total(xs):','    s = 0','    for x in xs:','        s += x','    return s','','a = [1, 2]','b = a','c = a[:]','b.append(3)','print("합", total(a))','d = {"a": a, "n": len(c)}','print("끝")'].join('\n');

// The fixture page has no platform styles; load the platform tokens (light and dark) like the real page.
const platformCss=path.resolve(root,'../oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css');
async function platformTheme(page){
 if(!fs.existsSync(platformCss))throw new Error('Platform tokens not found: '+platformCss);
 await page.evaluate(()=>{document.documentElement.setAttribute('data-ojp-scheme','auto');});
 await page.addStyleTag({content:fs.readFileSync(platformCss,'utf8')});
}
async function setCode(page,cell,code){
 const host=cell.locator('.ocl-ace-host');await cell.scrollIntoViewIfNeeded();await host.locator('.ace_content').waitFor();
 await host.locator('.ace_text-input').focus();await page.keyboard.press('Control+A');await page.keyboard.insertText(code);
}
async function paused(page,pattern){
 await page.waitForFunction(({pattern})=>{const w=document.querySelector('.ocl-debug-where');const b=document.querySelector('.ocl-debug-over');return w&&new RegExp(pattern).test(w.textContent)&&b&&!b.disabled;},{pattern},{timeout:30000});
}
async function finished(page){
 await page.waitForFunction(()=>{const w=document.querySelector('.ocl-debug-where');const b=document.querySelector('.ocl-debug-over');return w&&/실행이 끝났습니다|오류가 났습니다/.test(w.textContent)&&b&&b.hidden;},null,{timeout:60000});
}
// Every drawn arrow starts at its pointer and ends on the edge of the box it names.
function arrowState(cell){
 return cell.evaluate(el=>{
  const wrap=el.querySelector('.ocl-mem');if(!wrap)return null;
  const base=wrap.getBoundingClientRect();
  const pointers=[...wrap.querySelectorAll('.ocl-mem-ptr')];
  const paths=[...wrap.querySelectorAll('.ocl-mem-arrow')];
  const ends=paths.map((p,i)=>{
   const n=p.getAttribute('d').match(/-?\d+(\.\d+)?/g).map(Number);
   const ptr=pointers[i].getBoundingClientRect();
   const box=wrap.querySelector('.ocl-mem-obj[data-mem-id="'+pointers[i].dataset.ref+'"]').getBoundingClientRect();
   const ex=n[n.length-2]+base.left,ey=n[n.length-1]+base.top,sx=n[0]+base.left,sy=n[1]+base.top;
   return {start:Math.abs(sx-ptr.right)<6&&sy>=ptr.top&&sy<=ptr.bottom,end:(Math.abs(ex-box.left)<4||Math.abs(ex-box.right)<4)&&ey>=box.top&&ey<=box.bottom};
  });
  const stroke=paths[0]?getComputedStyle(paths[0]).stroke:'';
  return {pointers:pointers.length,paths:paths.length,ok:ends.every(e=>e.start&&e.end),stroke,width:wrap.scrollWidth,panel:el.querySelector('.ocl-debug-panel').clientWidth};
 });
}
function memoryModel(cell){
 return cell.evaluate(el=>{
  const frames=[...el.querySelectorAll('.ocl-mem-frame')].map(f=>({title:f.querySelector('.ocl-mem-title').textContent,vars:Object.fromEntries([...f.querySelectorAll('tr')].map(r=>[r.children[0].textContent,r.children[1].textContent]))}));
  const objects=Object.fromEntries([...el.querySelectorAll('.ocl-mem-obj')].map(o=>[o.dataset.memId,{type:o.querySelector('.ocl-mem-type').textContent,text:[...o.querySelectorAll('.ocl-mem-val,.ocl-mem-ptr')].map(v=>v.textContent),changed:o.classList.contains('is-changed')}]));
  return {frames,objects};
 });
}

(async()=>{
 try{
  await new Promise((resolve,reject)=>{const timer=setTimeout(()=>reject(new Error('Fixture startup timed out')),15000);server.stdout.once('data',()=>{clearTimeout(timer);resolve();});server.once('error',reject);server.once('exit',code=>{if(code)reject(new Error('Fixture exited '+code));});server.stderr.on('data',data=>process.stderr.write(data));});
  const options={headless:true};if(process.env.OCL_BROWSER_EXECUTABLE)options.executablePath=process.env.OCL_BROWSER_EXECUTABLE;
  browser=await playwright[engine].launch(options);report.browser=browser.version();
  const context=await browser.newContext({viewport:{width:1280,height:900}});
  const page=await context.newPage();
  page.on('pageerror',error=>report.errors.push(error.message));
  page.on('console',message=>{if(['warning','error'].includes(message.type()))report.warnings.push(message.type()+': '+message.text()+' ('+message.location().url+')');});
  await page.goto(url);await platformTheme(page);
  const cell=page.locator('.ocl-cell:has(.ocl-ace-host)').first();
  await setCode(page,cell,CODE);

  // 1. Record the whole run from the first pause.
  await cell.locator('.ocl-btn-debug').click();await paused(page,'1번째 줄');
  assert.equal(await cell.locator('.ocl-debug-record').innerText(),'끝까지 기록');
  assert.equal(await cell.locator('.ocl-debug-mode-table').getAttribute('aria-pressed'),'true');pass('debug panel offers record and the table view by default');
  await cell.locator('.ocl-debug-record').click();await finished(page);
  await cell.locator('.ocl-output').filter({hasText:'끝'}).waitFor();
  const steps=Number(await cell.locator('.ocl-debug-slider').getAttribute('max'))+1;
  assert.match(await cell.locator('.ocl-debug-counter').innerText(),new RegExp('단계 '+steps+' / '+steps));
  // line 1 pause + 7..11 + total() 2,3,4,3,4,3,4,3,5 + 12, 13 + finished
  assert.equal(steps,18,'recorded steps: '+steps);pass('record runs to the end without pausing and keeps every step ('+steps+')');

  // 2. Memory picture of the final state: alias shares a box, the copy has its own.
  await cell.locator('.ocl-debug-mode-memory').click();
  assert.equal(await cell.locator('.ocl-debug-mode-memory').getAttribute('aria-pressed'),'true');
  await cell.locator('.ocl-mem').waitFor();
  let model=await memoryModel(cell);
  const global=model.frames[0].vars;
  assert.equal(model.frames[0].title,'전역');
  assert.equal(global.a,global.b);assert.notEqual(global.a,global.c);assert.match(global.total,/def total\(xs\)/);
  const id=v=>v.replace('→ #','');
  assert.deepEqual(model.objects[id(global.a)].text,['1','2','3']);assert.deepEqual(model.objects[id(global.c)].text,['1','2']);
  assert.ok(model.objects[id(global.d)].text.includes(global.a),'dict value points at the same list');pass('memory picture shows the alias, the copy and the dict reference');
  await page.waitForFunction(()=>document.querySelectorAll('.ocl-mem-arrow').length>0);
  let arrows=await arrowState(cell);
  assert.equal(arrows.paths,arrows.pointers);assert.equal(arrows.ok,true);assert.notEqual(arrows.stroke,'none');pass('one arrow per reference, each from its pointer to its object box');
  if(shots)await cell.locator('.ocl-debug-panel').screenshot({path:path.join(shots,'debugger-memory-1280-light.png')});

  // 3. The slider moves through history with the keyboard; earlier steps show earlier output.
  const slider=cell.locator('.ocl-debug-slider');
  await slider.focus();await page.keyboard.press('Home');
  assert.match(await cell.locator('.ocl-debug-counter').innerText(),new RegExp('단계 1 / '+steps));
  assert.match(await cell.locator('.ocl-debug-where').innerText(),/1번째 줄/);
  assert.equal(await cell.locator('.ocl-debug-printed pre').innerText(),'(아직 출력 없음)');pass('Home on the slider jumps to the first step with no output yet');
  let found=null;
  for(let i=0;i<steps;i++){
   await page.keyboard.press('ArrowRight');
   if(/10번째 줄/.test(await cell.locator('.ocl-debug-where').innerText())){found=i;break;}
  }
  assert.notEqual(found,null,'reached line 10 (b.append)');
  await page.keyboard.press('ArrowRight');assert.match(await cell.locator('.ocl-debug-where').innerText(),/11번째 줄/);
  model=await memoryModel(cell);
  const a11=id(model.frames[0].vars.a);
  assert.deepEqual(model.objects[a11].text,['1','2','3']);assert.equal(model.objects[a11].changed,true);
  assert.equal(model.objects[id(model.frames[0].vars.c)].changed,false);pass('stepping past b.append(3) marks the shared list changed, not the copy');
  for(let i=0;i<4;i++){await page.keyboard.press('ArrowRight');}
  model=await memoryModel(cell);
  const titles=model.frames.map(f=>f.title);
  assert.match(titles[1]||'',/^total\(\) · \d+줄$/,'function frame: '+titles.join(','));
  assert.equal(model.frames[1].vars.xs,model.frames[0].vars.a);pass('inside total() the parameter xs points at the same list as a');
  arrows=await arrowState(cell);assert.equal(arrows.ok,true);
  for(let i=0;i<steps;i++){
   await page.keyboard.press('ArrowRight');
   if(/12번째 줄/.test(await cell.locator('.ocl-debug-where').innerText()))break;
  }
  assert.equal(await cell.locator('.ocl-debug-printed pre').innerText(),'합 6');pass('a middle step shows only the output printed so far');
  await cell.locator('.ocl-debug-latest').click();assert.equal(await cell.locator('.ocl-debug-printed').count(),0);
  await cell.locator('.ocl-debug-mode-table').click();await cell.locator('.ocl-debug-vars').first().waitFor();assert.equal(await cell.locator('.ocl-mem').count(),0);
  await cell.locator('.ocl-debug-mode-memory').click();await cell.locator('.ocl-mem').waitFor();pass('latest step hides the partial output and the view switch goes both ways');

  // 4. Dark theme and phone width: arrows still land on their boxes, no sideways scrolling.
  await page.emulateMedia({colorScheme:'dark'});await page.setViewportSize({width:390,height:844});
  await page.waitForTimeout(300);
  arrows=await arrowState(cell);
  assert.equal(arrows.ok,true);assert.ok(arrows.width<=arrows.panel+1,'memory fits the panel: '+arrows.width+' > '+arrows.panel);
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1),'no horizontal page scroll');
  const colors=await cell.evaluate(el=>({obj:getComputedStyle(el.querySelector('.ocl-mem-obj')).backgroundColor,text:getComputedStyle(el.querySelector('.ocl-mem-val')).color}));
  assert.notEqual(colors.obj,colors.text);pass('dark mode at 390px keeps arrows on their boxes without horizontal scroll');
  if(shots)await cell.locator('.ocl-debug-panel').screenshot({path:path.join(shots,'debugger-memory-390-dark.png')});
  await page.emulateMedia({colorScheme:'light'});await page.setViewportSize({width:1280,height:900});

  // 5. The chosen view is remembered for the next debug session.
  await cell.locator('.ocl-debug-stop').click();await cell.locator('.ocl-debug-panel').waitFor({state:'detached'});
  await page.reload();await platformTheme(page);
  const again=page.locator('.ocl-cell:has(.ocl-ace-host)').first();
  await setCode(page,again,'n = 0\nwhile n < 3000:\n    n += 1\nprint(n)');
  await again.locator('.ocl-btn-debug').click();await paused(page,'1번째 줄');
  assert.equal(await again.locator('.ocl-debug-mode-memory').getAttribute('aria-pressed'),'true');
  await again.locator('.ocl-mem').waitFor();pass('the memory view stays selected after a reload');

  // 6. A long loop stops at the record limit; continuing finishes the run.
  await again.locator('.ocl-debug-record').click();await paused(page,'기록 한도\\(1000단계\\)');
  assert.match(await again.locator('.ocl-debug-counter').innerText(),/단계 1002 \/ 1002/);
  const nValue=(await memoryModel(again)).frames[0].vars.n;assert.ok(Number(nValue)>400,'n at the limit: '+nValue);
  pass('a long loop pauses at the 1000-step record limit');
  await again.locator('.ocl-debug-continue').click();await finished(page);
  await again.locator('.ocl-output').filter({hasText:'3000'}).waitFor();pass('continue after the limit finishes the run');
  await again.locator('.ocl-debug-stop').click();await again.locator('.ocl-debug-panel').waitFor({state:'detached'});

  assert.deepEqual(report.errors,[]);assert.deepEqual(report.warnings,[]);pass('no page errors and no console warnings');
  report.status='passed';
 }catch(error){report.status='failed';report.failure=String(error&&error.stack||error);process.exitCode=1;}
 finally{
  if(browser)await browser.close();server.kill();
  report.checkedAt=new Date().toISOString();console.log(JSON.stringify(report));
 }
})();
