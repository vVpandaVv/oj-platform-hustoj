'use strict';
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),{spawnSync}=require('node:child_process');
const {createHash}=require('node:crypto');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const root=path.resolve(__dirname,'../..'),out=path.resolve(process.argv[2]||path.join(root,'tests/.artifacts/clean-workspace'));
fs.mkdirSync(out,{recursive:true});
const assets=Object.fromEntries(['resources/ui/css/oj-ui-system.css','resources/ui/js/oj-ui.js'].map(file=>[file,createHash('sha256').update(fs.readFileSync(path.join(root,file))).digest('hex')]));
const rendered=spawnSync(process.env.PHP_BINARY||'D:/php/php.exe',[path.join(root,'tests/Support/render-clean-workspace.php')],{encoding:'utf8'});
assert.equal(rendered.status,0,rendered.stderr);const marker=rendered.stdout.indexOf('OJ_UI_FIXTURE:');assert.ok(marker>=0,'fixture data marker');const pages=JSON.parse(rendered.stdout.slice(marker+14));
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'}),observations=[],glyphs=[],errors=[];
try {
 const context=await browser.newContext({viewport:{width:1440,height:1000},locale:'ko-KR'});
 await context.route('**/*',route=>{
  const url=new URL(route.request().url());
  if(url.pathname.startsWith('/resources/')){const file=path.resolve(root,'.'+decodeURIComponent(url.pathname));if(!file.startsWith(root+path.sep)||!fs.existsSync(file))return route.fulfill({status:404,body:''});const ext=path.extname(file);return route.fulfill({path:file,contentType:ext==='.js'?'text/javascript':ext==='.css'?'text/css':ext==='.svg'?'image/svg+xml':ext==='.woff2'?'font/woff2':'application/octet-stream'});}
  const html=pages[url.pathname.slice(1)];return route.fulfill({status:html?200:404,contentType:'text/html',body:html||''});
 });
 const page=await context.newPage();page.on('pageerror',e=>errors.push(e.message));
 const cdp=await context.newCDPSession(page);await cdp.send('DOM.enable');await cdp.send('CSS.enable');
 for(const name of Object.keys(pages)) {
  await page.goto('https://workspace.test/'+name);await page.waitForFunction(()=>window.OJP?.formGuard&&OJP.uiAssets?.stylesheet);
  assert.equal(await page.locator('html').getAttribute('data-ojp-design'),'clean-v2');
  assert.equal(await page.locator('h1').count(),1,name+' one page title');
  await page.evaluate(()=>document.fonts.ready);
  const doc=await cdp.send('DOM.getDocument'),title=await cdp.send('DOM.querySelector',{nodeId:doc.root.nodeId,selector:'h1'}),actual=await cdp.send('CSS.getPlatformFontsForNode',{nodeId:title.nodeId});
  assert.ok(actual.fonts.some(font=>font.isCustomFont&&font.familyName.includes('Pretendard')&&font.glyphCount>0),name+' actual bundled glyphs');glyphs.push({name,...actual});
  for(const scheme of ['light','dark'])for(const width of [1440,1024,768,390,320]) {
   await page.setViewportSize({width,height:1000});await page.evaluate(value=>OJP.theme.setScheme(value),scheme);
   const state=await page.evaluate(()=>({overflow:document.documentElement.scrollWidth-innerWidth,background:getComputedStyle(document.body).backgroundColor,sidebar:document.querySelector('.ojp-console-sidebar')?.getBoundingClientRect().width||0,main:document.querySelector('main').getBoundingClientRect().width}));
   if(state.overflow>1){await page.screenshot({path:path.join(out,name+'-overflow.png'),fullPage:true});fs.writeFileSync(path.join(out,name+'-overflow.json'),JSON.stringify(await page.evaluate(()=>Array.from(document.querySelectorAll('body *')).map(el=>({tag:el.tagName,cls:el.className,left:el.getBoundingClientRect().left,right:el.getBoundingClientRect().right,minWidth:getComputedStyle(el).minWidth})).filter(x=>x.right>innerWidth+1)),null,2));}
   assert.ok(state.overflow<=1,name+'/'+scheme+'/'+width+' body overflow '+state.overflow);assert.ok(state.main>250,name+' usable main');
   const unstyled=await page.evaluate(()=>Array.from(document.querySelectorAll('a,button')).filter(el=>{
    if(el.closest('[hidden],[inert]'))return false;
    for(let parent=el.parentElement;parent;parent=parent.parentElement){if(parent.tagName==='DETAILS'&&!parent.open&&!parent.querySelector(':scope > summary')?.contains(el))return false;}
    const style=getComputedStyle(el),rect=el.getBoundingClientRect();
    if(style.display==='none'||style.visibility==='hidden'||!rect.width||!rect.height)return false;
    return (el.tagName==='BUTTON'&&style.borderTopStyle==='outset')||(el.closest('nav,[role="tablist"],.ojp-popover-menu')&&style.textDecorationLine.includes('underline'));
   }).map(el=>({tag:el.tagName,class:el.className,text:el.textContent.trim(),href:el.getAttribute('href')})));
   assert.deepEqual(unstyled,[],name+'/'+scheme+'/'+width+' explicit control styles');
   observations.push({name,scheme,width,...state});
   if([1440,390].includes(width))await page.screenshot({path:path.join(out,name+'-'+scheme+'-'+width+'.png'),fullPage:true});
  }
  if(name==='console-home'){
   await page.setViewportSize({width:1024,height:900});await page.evaluate(()=>{localStorage.removeItem('ojp-console-sidebar');document.documentElement.removeAttribute('data-ojp-sidebar');});
   await page.waitForFunction(()=>document.querySelector('[data-ojp-sidebar-toggle]').getAttribute('aria-expanded')==='false');
   const toggle=page.locator('[data-ojp-sidebar-toggle]');assert.equal(await toggle.getAttribute('aria-expanded'),'false');
   assert.equal(await page.locator('.ojp-console-sidebar').evaluate(el=>el.getBoundingClientRect().width),72);
   await toggle.click();assert.equal(await page.locator('.ojp-console-sidebar').evaluate(el=>el.getBoundingClientRect().width),240);assert.equal(await toggle.getAttribute('aria-expanded'),'true');
   await toggle.click();assert.equal(await page.locator('.ojp-console-sidebar').evaluate(el=>el.getBoundingClientRect().width),72);
   await page.setViewportSize({width:390,height:844});await page.locator('.ojp-console-menu-button').click();
   const drawer=page.locator('#ojp-console-drawer');assert.equal(await drawer.getAttribute('data-open'),'true');assert.equal(await drawer.evaluate(el=>el.inert),false);
   await page.keyboard.press('Escape');assert.equal(await drawer.getAttribute('data-open'),'false');assert.equal(await drawer.evaluate(el=>el.inert),true);assert.equal(await page.locator('.ojp-console-menu-button').evaluate(el=>el===document.activeElement),true);
   await page.setViewportSize({width:1440,height:900});
   const opener=page.locator('[data-ojp-command-open]');await opener.click();
   const palette=page.getByRole('dialog',{name:'메뉴와 화면 찾기'}),search=palette.getByRole('combobox');
   assert.equal(await palette.isVisible(),true);assert.equal(await search.evaluate(el=>el===document.activeElement),true);
   assert.equal(await page.locator('.ojp-console-layout').evaluate(el=>el.closest('[inert]')!==null),true);
   await search.fill('존재하지않는메뉴');assert.equal(await palette.getByText('맞는 메뉴가 없습니다.',{exact:true}).isVisible(),true);
   await search.fill('');assert.ok(await palette.getByRole('option').count()>0);
   await page.keyboard.press('Tab');assert.equal(await search.evaluate(el=>el===document.activeElement),true);
   await page.keyboard.press('Escape');assert.equal(await palette.count(),0);
   assert.equal(await opener.evaluate(el=>el===document.activeElement),true);
   assert.equal(await page.locator('.ojp-console-layout').evaluate(el=>el.closest('[inert]')!==null),false);
  }
  if(name==='problem-editor') {
   assert.equal(await page.locator('[data-ojp-native-form]').count(),1);assert.equal(await page.locator('[name=forbidden_code]').count(),1);assert.equal(await page.locator('[name=prefix_code]').count(),1);
   const form=page.locator('form[data-ojp-native-form]');assert.equal(await form.evaluate(el=>OJP.formGuard.watch(el).isDirty()),false);
  }
  if(name==='quiz-editor') {await page.getByRole('button',{name:'문항 추가',exact:true}).click();assert.ok(await page.locator('[data-oj-quiz-question]').count()>1);}
  if(name==='class-grading') {
   const selection=page.locator('[form="native-grade-bulk"][name="students[]"]').first();
   assert.ok(await selection.count());await selection.check();
   const posted=await page.locator('#native-grade-bulk').evaluate(el=>Array.from(new FormData(el).entries()));
   const student=await selection.inputValue();assert.ok(posted.some(([key,value])=>key==='students[]'&&value===student));
   assert.ok(posted.some(([key,value])=>key==='expect['+student+']'&&value.length>0));
   assert.ok(posted.some(([key,value])=>key==='nonce'&&value==='fixture-only'));
   assert.equal(await page.locator('#native-grade-bulk [name="students[]"]').count(),0);
  }
 }
 assert.deepEqual(errors,[]);fs.writeFileSync(path.join(out,'results.json'),JSON.stringify({passed:true,assets,observations,glyphs,errors,scope:'Actual PHP shell/home/problem/authoring renderers and loaded platform assets with isolated regression data; explicit control styles and actual CDP-used bundled glyphs; no production WP or AI.'},null,2)+'\n');console.log('Clean workspace: '+observations.length+' rendered combinations and sidebar/drawer/authoring/control/glyph checks passed.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
