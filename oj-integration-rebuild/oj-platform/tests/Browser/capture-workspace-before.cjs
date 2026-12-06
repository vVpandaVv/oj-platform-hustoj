'use strict';
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const out=path.resolve(process.argv[2]),meta=JSON.parse(fs.readFileSync(path.join(out,'source.json'),'utf8')),pages=JSON.parse(fs.readFileSync(path.join(out,'pages.json'),'utf8')),root=meta.sourceRoot;
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'}),states=[];
try{
 const context=await browser.newContext({viewport:{width:1440,height:1000},locale:'ko-KR',colorScheme:'light'});
 await context.route('**/*',route=>{const url=new URL(route.request().url());assert.equal(url.hostname,'before.test');
  if(url.pathname.startsWith('/resources/')){const file=path.resolve(root,'.'+decodeURIComponent(url.pathname));if(!file.startsWith(path.join(root,'resources')+path.sep)||!fs.existsSync(file))return route.fulfill({status:404,body:''});const ext=path.extname(file);return route.fulfill({path:file,contentType:ext==='.css'?'text/css':ext==='.js'?'text/javascript':ext==='.woff2'?'font/woff2':ext==='.svg'?'image/svg+xml':'application/octet-stream'});}
  return route.fulfill({contentType:'text/html',body:pages[url.pathname.slice(1)]||''});
 });
 const page=await context.newPage();
 for(const name of Object.keys(pages))for(const width of [1440,390]){
  await page.setViewportSize({width,height:1000});await page.goto('https://before.test/'+name);
  await page.evaluate(async()=>{if(window.OJP?.theme)OJP.theme.setScheme('light');await document.fonts.ready;});
  await page.screenshot({path:path.join(out,name+'-light-'+width+'.png'),fullPage:true});states.push({name,width});
 }
 fs.writeFileSync(path.join(out,'captures.json'),JSON.stringify({passed:true,commit:meta.commit,states,scope:'Read-only pre-redesign production source. Only disposable renderer harness copied from the current tests; no operating site.'},null,2)+'\n');console.log('Baseline captures: '+states.length+'.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
