const assert=require('node:assert/strict'),path=require('node:path'),{execFileSync}=require('node:child_process');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const root=path.resolve(__dirname,'..'),origin='http://127.0.0.1';
(async()=>{
 const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE});
 try{
  for(const role of ['teacher','student']){
   const page=await browser.newPage(),errors=[];page.on('pageerror',e=>errors.push(e.message));page.setDefaultTimeout(10000);
   const body=execFileSync(process.env.PHP_BINARY||'php',[path.join(__dirname,'fixtures/workbar.php'),role],{encoding:'utf8'});
   await page.route('**/*',route=>{
    const u=new URL(route.request().url());if(u.origin!==origin)return route.abort();
    if(u.pathname==='/')return route.fulfill({contentType:'text/html; charset=utf-8',body:'<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><link rel="stylesheet" href="/resources/css/physical-computing.css"><link rel="stylesheet" href="/resources/css/physical.css">'+body+['physical-tools.bundle.js','physical-computing.js','physical-assessment.bundle.js'].map(f=>'<script src="/resources/js/'+f+'"></script>').join('')});
    if(u.pathname.startsWith('/resources/'))return route.fulfill({path:path.join(root,u.pathname)});
    if(u.pathname==='/api/status')return route.fulfill({json:{ready:false}});
    return route.fulfill({status:404,body:''});
   });
   await page.goto(origin);
   if(role==='teacher'){
    const input=page.locator('[data-mb-field="title"]');await input.fill('긴 과제 이름을 보존하는 센서 실험');
    for(const width of [1440,768,390,320]){
     await page.setViewportSize({width,height:800});const picker=page.getByRole('button',{name:/^문제 작성 단계:/});
     await picker.focus();await page.keyboard.press('Enter');await page.getByRole('button',{name:'장치·동작',exact:true}).waitFor();
     await page.keyboard.press('Escape');assert(await picker.evaluate(n=>n===document.activeElement));
     await picker.click();await page.getByRole('button',{name:'장치·동작',exact:true}).click();await page.locator('[data-mb-author-panel="2"]').waitFor();
     await picker.click();await page.getByRole('button',{name:'문제 설명',exact:true}).click();assert.match(await input.inputValue(),/센서 실험/);
     assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
    }
   }else{
    await page.setViewportSize({width:320,height:800});await page.getByLabel('실습할 보드').selectOption('arduino-uno');
    await page.getByRole('button',{name:'실습 열기'}).first().click();
    const code=page.getByLabel('Arduino C++ 코드');await code.waitFor();assert.match(await code.inputValue(),/void/);
    assert.match(await page.locator('.ojphysical-immersive-heading').innerText(),/Arduino Uno/);
    assert.equal(await page.getByRole('button',{name:/제출하여 채점|채점하기|임시 저장/}).count(),0);
    assert.equal(await page.locator('[data-mb-live-run]').count(),1);
    assert(await page.getByLabel('입력 핀').isVisible());await page.getByRole('button',{name:'단원 목록'}).click();await page.getByLabel('실습할 보드').waitFor();assert.equal(await page.getByLabel('실습할 보드').inputValue(),'arduino-uno');
   }
   assert.deepEqual(errors,[]);await page.close();console.log('PASS physical '+role+' workbar');
  }
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
