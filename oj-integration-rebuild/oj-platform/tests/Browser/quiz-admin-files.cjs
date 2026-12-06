'use strict';
const {spawnSync}=require('node:child_process'),fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const root=path.resolve(__dirname,'../..'),out=path.resolve(process.argv[2]||path.join(root,'tests/.artifacts/quiz-admin-files'));
fs.mkdirSync(out,{recursive:true});
const rendered=spawnSync(process.env.PHP_BINARY||'D:/php/php.exe',['tests/Visual/quiz-admin-render.php'],{cwd:root,encoding:'utf8',maxBuffer:8*1024*1024});
assert.equal(rendered.status,0,rendered.stderr);assert.equal(rendered.stderr,'');const html=rendered.stdout.slice(rendered.stdout.indexOf('<!doctype html>'));assert.ok(html.startsWith('<!doctype html>'),'discard original test diagnostics before real document');
const archive=process.env.OJ_TEST_QUIZ_ARCHIVE,errors=[],requests=[],states=[];let checks=0,browser;
const check=(value,label)=>{assert.ok(value,label);++checks;};
(async()=>{browser=await chromium.launch({executablePath:process.env.CHROME_BINARY||'C:/Program Files/Google/Chrome/Application/chrome.exe',headless:true});
 const context=await browser.newContext({viewport:{width:1440,height:1000},hasTouch:true,isMobile:true,acceptDownloads:true});
 await context.route('**/*',async route=>{const req=route.request(),u=new URL(req.url());
  if(u.pathname.startsWith('/resources/')){const p=path.resolve(root,'.'+u.pathname);if(!p.startsWith(root+path.sep)||!fs.existsSync(p))return route.fulfill({status:404});return route.fulfill({contentType:p.endsWith('.css')?'text/css':p.endsWith('.js')?'text/javascript':p.endsWith('.svg')?'image/svg+xml':'application/octet-stream',body:fs.readFileSync(p)});}
  if(u.pathname==='/favicon.ico')return route.fulfill({status:204});
  if(u.pathname==='/share'){const body=req.postData()||'';requests.push(body);if(body.includes('name="operation"\r\n\r\nexport'))return route.fulfill({contentType:'application/zip',headers:{'Content-Disposition':"attachment; filename*=UTF-8''quiz.ojeval.zip"},body:archive?fs.readFileSync(archive):Buffer.from('local transport fixture')});return route.fulfill({contentType:'application/json',body:JSON.stringify({success:true,data:{url:'/oj-console/quizzes'}})});}
  if(u.pathname==='/oj-console/quizzes/xml')return route.fulfill({contentType:'text/html',body:'<h1>기존 XML 도구</h1>'});
  return route.fulfill({contentType:'text/html',body:html});
 });
 const page=await context.newPage();page.on('pageerror',e=>errors.push(e.message));await page.goto('https://quiz.test/oj-console/quizzes');
 const manager=page.locator('.ojp-quiz-manager'),row=manager.locator('tbody tr');
 check(await row.count()===1,'one management row per native quiz');
 check(await row.locator('[data-ojp-dialog-open]').count()===1&&await row.locator('[data-oj-share-kind]').count()===0,'one row download entry hides draft/current published choice until requested');
 check(await manager.locator('.ojp-quiz-manager__actions [data-ojp-dialog-open]').count()===1,'one header file-tools entry');
 check(await manager.getByText('기존 게시 판과 학생 응시는 보존됩니다.',{exact:false}).isVisible(),'published revision and existing attempt preservation explained');
 const cdp=await context.newCDPSession(page);
 for(const width of[1440,1024,768,390,320])for(const theme of['light','dark']){
  await page.setViewportSize({width,height:1000});await page.evaluate(v=>OJP.theme.setScheme(v),theme);await cdp.send('Emulation.setTouchEmulationEnabled',{enabled:true,maxTouchPoints:1});
  const geometry=await page.evaluate(()=>({viewport:innerWidth,scroll:document.documentElement.scrollWidth,coarse:matchMedia('(pointer:coarse)').matches,header:[...document.querySelectorAll('.ojp-quiz-manager__actions .ojp-button')].filter(n=>n.getClientRects().length).map(n=>({text:n.textContent.trim(),height:n.getBoundingClientRect().height,y:n.getBoundingClientRect().y})),ua:[...document.querySelectorAll('.ojp-quiz-manager button')].filter(n=>n.getClientRects().length&&getComputedStyle(n).borderTopStyle==='outset').map(n=>n.textContent),font:getComputedStyle(document.querySelector('.ojp-quiz-manager__actions button')).fontFamily}));
  check(geometry.scroll<=width+1&&geometry.coarse&&geometry.ua.length===0&&geometry.header.every(n=>n.height>=43.5),width+'/'+theme+' bounded layout painted touch44 header');
  check(await row.locator('.ojp-quiz-manager__select').evaluate(n=>n.getBoundingClientRect().width>=44&&n.getBoundingClientRect().height>=44),width+'/'+theme+' native selection checkbox has44px label target');
  if(width<768){const title=await row.locator('td').nth(2).boundingBox();check(title.width>=110&&await row.locator('.ojp-quiz-manager__mobile-meta').first().isVisible(),width+'/'+theme+' mobile title has readable width and preserves native problem metadata');}
  const opener=page.getByRole('button',{name:'파일 가져오기·내보내기',exact:true});await opener.click();const dialog=page.getByRole('dialog',{name:'퀴즈 파일 가져오기·내보내기',exact:true});await dialog.waitFor();
  check(await dialog.getByRole('heading',{name:'OJ 평가파일 (.ojeval.zip)',exact:true}).isVisible()&&await dialog.getByRole('link',{name:'XML 도구 열기'}).isVisible(),width+'/'+theme+' OJ transport and existing XML choices');
  const g=await dialog.evaluate(n=>({width:n.getBoundingClientRect().width,padding:getComputedStyle(n.querySelector('.ojp-dialog__body')).padding,scroll:n.scrollWidth,client:n.clientWidth,buttons:[...n.querySelectorAll('.ojp-button')].map(b=>b.getBoundingClientRect().height)}));
  check(g.width<=width&&g.scroll<=g.client+1&&g.buttons.every(h=>h>=43.5),width+'/'+theme+' bounded padded keyboard dialog');
  states.push({width,theme,geometry,dialog:g});await page.screenshot({path:path.join(out,'files-'+width+'-'+theme+'.png'),fullPage:true});
  await page.keyboard.press('Escape');check(await opener.evaluate(n=>n===document.activeElement),width+'/'+theme+' Escape returns keyboard focus');await page.screenshot({path:path.join(out,'manager-'+width+'-'+theme+'.png'),fullPage:true});
 }
 await page.setViewportSize({width:1440,height:1000});
 await row.getByRole('button',{name:'다운로드',exact:true}).click();const versions=page.getByRole('dialog',{name:'퀴즈 다운로드',exact:true});
 check(await versions.getByRole('heading',{name:'현재 초안',exact:true}).isVisible()&&await versions.getByRole('heading',{name:/게시 v/}).count()===1,'draft and immutable current published version are explicit choices');
 const refs=await versions.locator('[data-oj-share-kind]').evaluateAll(ns=>ns.map(n=>n.dataset.ojShareRef));check(refs.length===2&&/^\d+$/.test(refs[0])&&/^published:\d+:\d+$/.test(refs[1]),'original native export refs preserved');
 for(let i=0;i<2;i++){const download=page.waitForEvent('download');await versions.locator('[data-oj-share-kind]').nth(i).click();const file=await download;check((await file.failure())===null,'actual shared client creates OJ archive download '+i);}
 check(refs.every(ref=>requests.some(body=>body.includes('name="ref"\r\n\r\n'+ref+'\r\n')))&&requests.every(body=>body.includes('name="kind"\r\n\r\noj-quiz\r\n')&&body.includes('name="nonce"\r\n\r\nfixture-nonce\r\n')),'original export kind/ref/nonce transport untouched');
 await page.keyboard.press('Escape');await page.getByRole('checkbox',{name:'현재 페이지 전체 선택',exact:true}).check();
 check(await page.getByRole('button',{name:'선택 게시 검토',exact:true}).isVisible()&&await page.getByRole('button',{name:'선택 삭제 검토',exact:true}).isVisible(),'native bulk publish/delete selection remains available');
 await page.getByRole('button',{name:'파일 가져오기·내보내기',exact:true}).click();await page.getByRole('link',{name:'XML 도구 열기',exact:true}).click();check(page.url().endsWith('/oj-console/quizzes/xml'),'original XML route remains reachable');
 await page.goto('https://quiz.test/oj-console/quizzes');await page.getByRole('button',{name:'파일 가져오기·내보내기',exact:true}).click();const upload=await Promise.all([page.waitForEvent('filechooser'),page.getByRole('button',{name:'평가 업로드',exact:true}).click()]);
 if(archive){const returned=page.waitForNavigation({waitUntil:'domcontentloaded'});await upload[0].setFiles(archive);await returned;check(requests.some(b=>b.includes('name="operation"\r\n\r\nimport')&&b.includes('name="request_id"')),'existing upload request keeps idempotent receipt and original OJ file');}
 await page.evaluate(()=>document.fonts.ready);await cdp.send('DOM.enable');await cdp.send('CSS.enable');const doc=await cdp.send('DOM.getDocument');const found=await cdp.send('DOM.querySelector',{nodeId:doc.root.nodeId,selector:'.ojp-quiz-manager__actions button'});const glyphs=await cdp.send('CSS.getPlatformFontsForNode',{nodeId:found.nodeId});check(glyphs.fonts.some(f=>f.isCustomFont&&f.glyphCount>0),'actual header glyphs use loaded canonical webfont without fonts.load');
 check(errors.length===0,'no browser page errors');fs.writeFileSync(path.join(out,'results.json'),JSON.stringify({status:'passed',checks,states,errors,phpStderr:rendered.stderr,glyphs,limits:['Actual QuizAdminListPageHandler and ConsoleShell/assets; original native service/repository unit fixtures.','Download/upload transport is a local HTTP fixture; actual ZIP/provider roundtrip and ACL are a separate PHP integration test.','No operating WordPress or live student data.']},null,2));
 console.log('PASS '+checks+' quiz manager file UI checks');
})().catch(e=>{console.error(e);process.exitCode=1;}).finally(async()=>{if(browser)await browser.close();});
