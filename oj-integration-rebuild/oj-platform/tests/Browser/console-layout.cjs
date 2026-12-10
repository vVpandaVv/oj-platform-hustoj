'use strict';
// Shared console desktop layout: real page HTML from isolated regressions, production shell, CSS and JS.
// Usage: node tests/Browser/console-layout.cjs [outDir]   (PLAYWRIGHT_PATH may point at a playwright install)
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),{spawnSync}=require('node:child_process');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const root=path.resolve(__dirname,'../..'),out=path.resolve(process.argv[2]||path.join(root,'tests/.artifacts/console-layout'));
fs.mkdirSync(out,{recursive:true});
const sources=(process.env.OJ_LAYOUT_SOURCES||'login-security,ai-provider-controls,ai-usage,d014-custom-roles,user-names,addon-permission-levels,account-management-boundaries,class-management,d014-role-migration,d014-user-permissions,agreements,feedback-review,contest-lifecycle-ui,group-lifecycle-ui,class-invitations,backup-pages').split(',');
const pages={};
for(const source of sources){
 const rendered=spawnSync(process.env.PHP_BINARY||'D:/php/php.exe',[path.join(root,'tests/Support/render-console-layout.php'),source],{encoding:'utf8',maxBuffer:64e6});
 const marker=rendered.stdout.indexOf('OJ_CONSOLE_LAYOUT:');if(marker<0){console.warn('skip '+source);continue;}
 Object.assign(pages,JSON.parse(rendered.stdout.slice(marker+18)));
}
assert.ok(Object.keys(pages).length>=8,'enough real console screens');
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'}),results=[],errors=[];
try{
 const context=await browser.newContext({viewport:{width:1440,height:1000},locale:'ko-KR'});
 await context.route('**/*',route=>{
  const url=new URL(route.request().url());
  if(url.pathname.startsWith('/resources/')){const file=path.resolve(root,'.'+decodeURIComponent(url.pathname));if(!file.startsWith(root+path.sep)||!fs.existsSync(file))return route.fulfill({status:404,body:''});const ext=path.extname(file);return route.fulfill({path:file,contentType:{'.js':'text/javascript','.css':'text/css','.svg':'image/svg+xml','.woff2':'font/woff2'}[ext]||'application/octet-stream'});}
  const html=pages[url.pathname.slice(1)];return route.fulfill({status:html?200:404,contentType:'text/html',body:html||''});
 });
 const page=await context.newPage();page.on('pageerror',e=>errors.push(e.message));
 for(const name of Object.keys(pages)){
  await page.goto('https://layout.test/'+name);await page.evaluate(()=>document.fonts.ready);
  for(const width of [1440,1024,390]){
   await page.setViewportSize({width,height:1000});
   const state=await page.evaluate(()=>{
    const main=document.querySelector('.ojp-console-main');const box=main.getBoundingClientRect();
    const controls=[...main.querySelectorAll('.ojp-input,.ojp-select,.ojp-textarea,input[type=text],input[type=number],input[type=url],input[type=email],input[type=password],select,textarea')].filter(n=>n.getBoundingClientRect().width>0);
    const widest=Math.max(0,...controls.filter(n=>!(n.tagName==='TEXTAREA'||n.classList.contains('ojp-textarea'))).map(n=>n.getBoundingClientRect().width));
    const buttons=[...main.querySelectorAll('.ojp-button')].filter(n=>n.getBoundingClientRect().width>0).map(n=>n.getBoundingClientRect().width);
    const sections=[...main.querySelectorAll('.ojp-section')].filter(n=>n.getBoundingClientRect().width>0).map(n=>{const r=n.getBoundingClientRect();return{left:Math.round(r.left),width:Math.round(r.width),display:getComputedStyle(n).display};});
    return{overflow:document.documentElement.scrollWidth-innerWidth,mainWidth:Math.round(box.width),widestControl:Math.round(widest),widestButton:Math.round(Math.max(0,...buttons)),sections,height:document.documentElement.scrollHeight};
   });
   results.push({name,width,...state});
   assert.ok(state.overflow<=1,name+'@'+width+' horizontal overflow '+state.overflow);
   if(width===1440&&!process.env.OJ_LAYOUT_OBSERVE){assert.ok(state.widestControl<=560,name+' text controls stay readable on desktop: '+state.widestControl);assert.ok(state.widestButton<=480,name+' buttons do not stretch: '+state.widestButton);}
   await page.screenshot({path:path.join(out,`${name}-${width}.png`),fullPage:true});
  }
  // Dark mode uses the same shared rules; capture the desktop state for review.
  await page.setViewportSize({width:1440,height:1000});await page.emulateMedia({colorScheme:'dark'});
  await page.screenshot({path:path.join(out,`${name}-1440-dark.png`),fullPage:true});await page.emulateMedia({colorScheme:'light'});
 }
 assert.deepEqual(errors,[],'page errors');
 fs.writeFileSync(path.join(out,'results.json'),JSON.stringify({status:'passed',pages:Object.keys(pages),results},null,2)+'\n');
 console.log('PASS console layout '+results.length+' states');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
