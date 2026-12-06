const assert=require('node:assert/strict'),path=require('node:path'),fs=require('node:fs');
const {chromium}=require(process.argv[2]||'playwright'),{createServer}=require('./preview.cjs');
const bank=require('../resources/data/examples.json'),ids=[...Object.keys(bank),'binary-search','privacy','network-routing','run-length-encoding','multicore-scheduling'];
const output=process.env.OJ_CONCEPT_BROWSER_OUTPUT||path.resolve(__dirname,'../../_notes/tmp/concept-experiments');fs.mkdirSync(output,{recursive:true});
(async()=>{
 const server=createServer();await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));const base='http://127.0.0.1:'+server.address().port;
 const browser=await chromium.launch({headless:true,...(process.argv[3]?{executablePath:process.argv[3]}:{})});let checks=0;
 try{
  const page=await browser.newPage(),errors=[];page.on('pageerror',e=>errors.push(e.message));
  const open=async(id,theme='light')=>{await page.goto(`${base}/?activity=${id}&theme=${theme}`);await page.waitForFunction(()=>!!document.querySelector('[data-concept-lab]')?.__ConceptLab);};
  const act=a=>page.locator(`[data-cl=${a}]`).click();
  const state=()=>page.evaluate(()=>document.querySelector('[data-concept-lab]').__ConceptLab.s);
  for(const viewport of [{width:1366,height:900},{width:768,height:1024},{width:390,height:844},{width:320,height:844}]){
   await page.setViewportSize(viewport);
   for(const theme of ['light','dark'])for(const id of ids){
    await open(id,theme);
    assert(await page.locator('h1').textContent(),id+' title');
    assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),id+' page overflow '+viewport.width);checks++;
    const canvas=page.locator('canvas');if(await canvas.count()){
     assert(await canvas.evaluate(el=>{const {data}=el.getContext('2d').getImageData(0,0,el.width,el.height);let filled=0;for(let i=3;i<data.length;i+=4)if(data[i]>0)filled++;return filled>100;}),id+' chart nonblank');checks++;
    }
    assert.equal(await page.locator('[data-cl-board]').getByText(/남은 예산|마감 내|지각|최고점|정답 제출/).count(),0,id+' no game mechanics');checks++;
    assert.equal(await page.locator('[data-cl-board] table').count(),id==='data-extraction'?1:0,id+' visual board, supplemental tables in menu');checks++;
    if(bank[id]||['binary-search','privacy','run-length-encoding'].includes(id)){assert.equal(await page.getByRole('button',{name:'이전 예제',exact:true}).count(),1);assert.equal(await page.getByRole('button',{name:'다음 예제',exact:true}).count(),1);checks++;}
    await page.getByRole('button',{name:'체험 메뉴',exact:true}).click();await page.getByRole('button',{name:'개념과 가정',exact:true}).click();assert(await page.getByRole('dialog').isVisible());await page.keyboard.press('Escape');assert(await page.getByRole('button',{name:'체험 메뉴',exact:true}).evaluate(el=>el===document.activeElement));checks++;
    if(viewport.width===1366&&theme==='light'&&['outlier-detection','multicore-scheduling','data-extraction'].includes(id))await page.screenshot({path:path.join(output,id+'.png'),fullPage:true});
    if(viewport.width===390&&theme==='dark'&&id==='network-routing')await page.screenshot({path:path.join(output,'network-mobile-dark.png'),fullPage:true});
   }
  }
  await page.setViewportSize({width:1366,height:900});
  await open('outlier-detection');await page.locator('[data-field=example]').selectOption('0');
  assert.equal(await page.locator('[data-field=exclude]').count(),0,'no second-step checkbox');
  const mean=await page.evaluate(()=>document.querySelector('[data-concept-lab]').__ConceptLab.chart.data.datasets[2].data[0].y);
  await page.locator('[data-cl=mark][data-index="4"]').click();assert.deepEqual((await state()).marked,[4]);
  assert.equal(await page.evaluate(()=>document.querySelector('[data-concept-lab]').__ConceptLab.chart.data.datasets[2].data[0].y),22.5,'mean changes with one click');
  assert((await page.locator('.cl-metrics').innerText()).includes('21 ~ 24'),'included min/max update immediately');
  await page.screenshot({path:path.join(output,'outlier-one-click.png'),fullPage:true});
  await page.locator('[data-cl=mark][data-index="4"]').click();assert.equal((await state()).marked.length,0,'excluded tile can be restored');
  assert.equal(await page.evaluate(()=>document.querySelector('[data-concept-lab]').__ConceptLab.chart.data.datasets[2].data[0].y),mean);
  const point=async dataset=>page.evaluate(dataset=>{const p=document.querySelector('[data-concept-lab]').__ConceptLab.chart.getDatasetMeta(dataset).data[dataset===0?4:0];return {x:p.x,y:p.y};},dataset);
  await page.locator('canvas').click({position:await point(0)});await page.waitForFunction(()=>document.querySelector('[data-concept-lab]').__ConceptLab.s.marked.includes(4));
  await page.locator('canvas').click({position:await point(1)});await page.waitForFunction(()=>!document.querySelector('[data-concept-lab]').__ConceptLab.s.marked.includes(4));
  for(let i=0;i<7;i++)await page.locator(`[data-cl=mark][data-index="${i}"]`).click();assert.equal((await state()).marked.length,7);
  assert.equal(await page.evaluate(()=>document.querySelector('[data-concept-lab]').__ConceptLab.chart.data.datasets[2].data.length),0,'empty selection has no invented mean');
  await page.locator('[data-cl=mark][data-index="4"]').click();assert.equal((await state()).marked.length,6);await act('include-all');assert.equal((await state()).marked.length,0);checks++;
  await page.getByRole('button',{name:'다음 예제',exact:true}).click();assert.equal((await state()).example,1);await page.getByRole('button',{name:'이전 예제',exact:true}).click();assert.equal((await state()).example,0);assert(await page.getByRole('button',{name:'이전 예제',exact:true}).isDisabled());
  await page.locator('[data-field=example]').selectOption('28');await page.getByRole('button',{name:'다음 예제',exact:true}).click();assert.equal((await state()).example,29);assert(await page.getByRole('button',{name:'다음 예제',exact:true}).isDisabled());assert(await page.locator('[data-field=example]').evaluate(el=>el===document.activeElement));checks++;
  await open('missing-values');await page.locator('[data-field=example]').selectOption('0');await page.locator('[data-field=method]').selectOption('mean');assert.equal(await page.locator('.cl-missing-values .is-missing b').textContent(),'7.33');await page.screenshot({path:path.join(output,'missing-visual.png'),fullPage:true});await page.locator('[data-field=method]').selectOption('median');assert.equal(await page.locator('.cl-missing-values .is-missing b').textContent(),'7');await page.locator('[data-field=example]').selectOption('2');assert.equal(await page.locator('[data-field=method] option[value=mean]').count(),0);checks++;
  await open('data-extraction');await page.locator('[data-filter="0"][data-prop=key]').selectOption('weekly_exercise_min');await page.locator('[data-filter="0"][data-prop=op]').selectOption('lte');await page.locator('[data-filter="0"][data-prop=value]').fill('60');await page.locator('[data-filter="0"][data-prop=value]').press('Tab');assert.equal(await page.evaluate(()=>document.querySelector('[data-concept-lab]').__ConceptLab.filterRows().filter(r=>r.keep).length),4);checks++;
  await open('data-structure-lab');await act('operation');await act('operation');await page.locator('[data-field=structure]').selectOption('queue');assert.equal((await state()).items.length,2);await act('peek');assert.equal((await state()).items.length,2);await act('pop');assert.equal((await state()).output.at(-1),'A');checks++;
  await open('data-visualization');await page.locator('[data-datum="0:value"]').fill('18');await page.locator('[data-datum="0:value"]').press('Tab');assert.equal(await page.evaluate(()=>document.querySelector('[data-concept-lab]').__ConceptLab.chart.data.datasets[0].data[0]),18);await page.reload();assert.equal((await state()).edits['0:value'],18);checks++;
  await open('binary-search');await page.locator('[data-field=searchExample]').selectOption('2');while(!(await state()).search.finished)await act('search-step');assert.equal((await state()).search.found,null);await page.reload();assert((await state()).search.finished);checks++;
  await open('privacy');await page.locator('[data-scope=phone]').selectOption('self');assert(!(await page.locator('.cl-post').nth(1).innerText()).includes('010-'));await page.locator('[data-field=viewer]').selectOption('self');assert((await page.locator('.cl-post').nth(1).innerText()).includes('010-'));checks++;
  await open('network-routing');await page.locator('[data-cl=route][data-id=X]').click();await page.locator('[data-cl=route][data-id=A]').click();await act('send');assert.equal((await state()).receipts.length,1);assert(await page.locator('[data-cl=undo]').isDisabled());checks++;
  await open('run-length-encoding');await page.locator('[data-field=rleExample]').selectOption('alternating');await act('run-all');assert.equal((await state()).runCount,12);assert((await page.locator('.cl-metrics').innerText()).includes('200%'));checks++;
  await open('multicore-scheduling');await page.locator('[data-job=A][data-prop=ticks]').fill('20');await page.locator('[data-job=A][data-prop=ticks]').press('Tab');await act('finish');assert((await state()).time>8);await page.locator('[data-field=coreCount]').selectOption('4');assert.equal((await state()).time,0);checks++;
  for(const [id,examples] of Object.entries(bank)){
   await open(id);for(let i=0;i<examples.length;i++){await page.locator('[data-field=example]').selectOption(String(i));assert.equal((await state()).example,i);assert(await page.locator('[data-cl-board]').innerText());checks++;}
  }
  assert.deepEqual(errors,[],'browser exceptions');console.log(`PASS: ${checks} browser layout, light/dark, direct operation, modal, persistence and 156 example checks.`);console.log('Screenshots: '+output);
 }finally{await browser.close();await new Promise(resolve=>server.close(resolve));}
})().catch(error=>{console.error(error);process.exitCode=1;});
