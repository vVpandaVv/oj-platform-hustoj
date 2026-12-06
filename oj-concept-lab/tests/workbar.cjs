const assert=require('node:assert/strict');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright'),{createServer}=require('./preview.cjs');
(async()=>{
 const server=createServer();await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
 const origin='http://127.0.0.1:'+server.address().port;
 let browser;
 try{
  browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE});const page=await browser.newPage();
  const errors=[];page.on('pageerror',e=>errors.push(e.message));await page.goto(origin+'/manage');
  const box=page.locator('[data-setting]').first(),status=page.locator('[data-cl-settings-status]');
  const activities=await page.locator('[data-concept-lab]').evaluate(n=>JSON.parse(n.dataset.config).activities);
  const key=await box.getAttribute('data-setting');let calls=0;
  await page.route('**/settings',route=>{const request=route.request();assert.equal(request.method(),'POST');assert(request.postDataJSON().closed.includes(key));activities[key].open=false;
   return ++calls===1?route.fulfill({status:409,json:{message:'다시 확인하세요.'}}):route.fulfill({json:{activities}});});
  await box.uncheck();assert.match(await status.innerText(),/저장 필요/);await page.locator('[data-cl-save-settings]').click();await status.getByText(/다시 저장/).waitFor();assert.equal(await box.isChecked(),false);
  await page.locator('[data-cl-save-settings]').click();await status.getByText(/저장 완료/).waitFor();assert.equal(calls,2);
  await page.goto(origin+'/?activity=outlier-detection');
  assert.equal(await page.locator('[data-cl-save-settings],[data-concept-save]').count(),0);
  for(const width of [1440,768,390,320]){
   await page.setViewportSize({width,height:800});const trigger=page.getByRole('button',{name:'체험 메뉴'});
   await trigger.focus();await page.keyboard.press('Enter');await page.getByRole('button',{name:'개념과 가정'}).click();await page.getByRole('dialog').waitFor();await page.keyboard.press('Escape');
   assert(await trigger.evaluate(n=>n===document.activeElement));assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
   const value=page.locator('[data-cl=mark]').first(),before=await value.getAttribute('aria-pressed');await value.click();assert.notEqual(await value.getAttribute('aria-pressed'),before);
   const dims=await page.locator('.cl-workbar').evaluate(n=>({height:n.offsetHeight,boardY:n.parentNode.querySelector('[data-cl-board]').getBoundingClientRect().top-n.getBoundingClientRect().top}));console.log(width,dims);
  }
  assert.deepEqual(errors,[]);console.log('PASS teacher failed save/retry, student observations, keyboard focus and responsive workbar.');
 }finally{if(browser)await browser.close();await new Promise(resolve=>server.close(resolve));}
})().catch(e=>{console.error(e);process.exitCode=1;});
