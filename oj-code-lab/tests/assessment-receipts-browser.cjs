'use strict';
// Render the product shells and replay only real, score-free PHP/SQLite projections.
const {chromium}=require(process.env.PLAYWRIGHT_PATH || 'playwright');
const assert=require('node:assert/strict'), fs=require('node:fs'), path=require('node:path');
const {execFileSync}=require('node:child_process');
const checkReceiptLayout=require('./receipt-layout.cjs');
const root=path.resolve(__dirname,'..'), core=process.env.OJ_PLATFORM_PATH || path.resolve(root,'../oj-integration-rebuild/oj-platform');
const phpBinary=process.env.PHP_BINARY || 'php';
const phpModules=execFileSync(phpBinary,['-m'],{encoding:'utf8'}).split(/\r?\n/).map(module=>module.trim().toLowerCase());
const phpArgs=phpModules.includes('pdo_sqlite')?[]:['-d','extension=pdo_sqlite'];
const php=(file,...args)=>JSON.parse(execFileSync(phpBinary,[...phpArgs,path.join(__dirname,file),...args],{encoding:'utf8',maxBuffer:8*1024*1024}));
const data=php('assessment-receipts.php','json'), {pages}=php('project-pages-render.php');
const origin='http://127.0.0.1:41053', list='/oj-console/addons/oj-code-lab/projects', id=data.overview.id;
const sheets=[core+'/resources/ui/css/oj-ui-system.css',root+'/resources/css/console.css',root+'/resources/css/projects.css'];
const css=sheets.map(f=>fs.readFileSync(f,'utf8')).join('\n');
const files=['project-common.js','projects-admin.js'];
(async()=>{
 const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
 try{
  for(const width of [1440,390,320]){
   const page=await browser.newPage({viewport:{width,height:900}});
   const errors=[],reads=[];
   page.on('pageerror',e=>errors.push(e.message));
   await page.route('**/*',r=>{
    const u=new URL(r.request().url());
    if(u.origin===origin && r.request().method()==='GET'){
     const font=u.pathname.match(/\/fonts\/pretendard\/(PretendardVariable\.subset\.\d+\.woff2)$/);
     if(font)return r.fulfill({path:path.join(core,'resources/ui/fonts/pretendard',font[1]),contentType:'font/woff2'});
     if(u.pathname===list || u.pathname===list+'/templates'){
      const shell=u.pathname===list?(u.searchParams.has('view')?pages.consoleAssignment:pages.console):(u.searchParams.has('view')?pages.consoleEditor:pages.consoleTemplates);
      return r.fulfill({contentType:'text/html; charset=utf-8',body:'<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'+css+'</style><body class="ojp-app"><main>'+shell+'</main>'+files.map(f=>'<script src="/'+f+'"></script>').join('')+'</body></html>'});
     }
     if(files.includes(u.pathname.slice(1)))return r.fulfill({contentType:'text/javascript',path:path.join(root,'resources/js',u.pathname.slice(1))});
     reads.push(u.pathname+u.search);
     if(u.pathname==='/api/projects'&&u.search==='?view=assignments')return r.fulfill({json:data.list});
     if(u.pathname==='/api/projects'&&u.search==='?view=templates')return r.fulfill({json:data.templates});
     if(u.pathname==='/api/projects/'+data.templateOverview.id&&u.search==='?view=overview')return r.fulfill({json:data.templateOverview});
     if([id,data.templateOverview.id].some(key=>u.pathname==='/api/projects/'+key)&&u.search==='?view=deployments')return r.fulfill({json:data.deployments});
     const base='/api/projects/'+id;
     if(u.pathname===base&&u.search==='?view=overview')return r.fulfill({json:data.overview});
     if(u.search==='?view=submissions'){
      if(u.pathname===base)return r.fulfill({json:data.header});
      if(u.pathname===base+'/learners')return r.fulfill({json:data.roster});
      for(const [uid,source] of Object.entries(data.sources))if(u.pathname===base+'/learners/'+uid)return r.fulfill({json:source});
     }
    }
    errors.push('Unexpected request '+u.pathname);return r.abort();
   });
   await page.goto(origin+list);
   const title=page.getByRole('link',{name:data.overview.title,exact:true}), count=page.getByRole('link',{name:'제출 2명 · 3건'});
   assert.notEqual(await title.getAttribute('href'),await count.getAttribute('href'));
   await title.click();
   const overview=page.getByRole('region',{name:'활동 개요'});
   await overview.waitFor();
   assert.ok((await overview.innerText()).includes(data.overview.brief.steps[0]));
   assert(!reads.some(r=>r.includes('/learners')));
   const family=page.getByRole('region',{name:'활동별 배포 현황'});
   await family.getByRole('listitem').first().waitFor();
   assert.equal(await family.getByRole('listitem').count(),14);
   assert.ok(await family.locator('li').evaluateAll(rows=>rows.every(el=>el.getBoundingClientRect().right<=innerWidth+1&&getComputedStyle(el).display==='grid')));
   const nav=page.getByRole('navigation',{name:'평가 단계'});
   const header=await page.locator('.ocl-project-workbar').boundingBox();
   assert.ok(header.height<=96,'Compact teacher header at '+width+'px: '+header.height);
   const stages=['평가 기준','활동 설계','검토','배포','제출 현황','평가','보고서'];
   assert.equal(await page.locator('nav[data-ojp-teacher-phases="v1"]').count(),1);
   assert.ok(await nav.evaluate(n=>n.parentElement.matches('[data-ocl-stage-slot]') && n.parentElement.childElementCount===1
    && !n.closest('header,.ojp-addon-workbench') && n.getBoundingClientRect().top>=document.querySelector('.ocl-project-workbar').getBoundingClientRect().bottom-1));
   assert.deepEqual(await nav.locator('[data-stage]').allTextContents(),stages);
   const rects=await nav.locator('[data-stage]').evaluateAll(items=>items.map(item=>{const r=item.getBoundingClientRect();return [r.left,r.right,r.top,r.height];}));
   assert(rects.every(([l,r,t,h])=>r>l&&h>0));
   assert.equal(new Set(rects.map(r=>Math.round(r[2]))).size,1);
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
   await page.goBack();await count.click();
   await page.getByRole('heading',{name:'학생별 제출 현황'}).waitFor();
   const rows=page.locator('.ocl-receipt-row');await rows.first().waitFor();assert.equal(await rows.count(),3);
   assert.equal(await page.locator('[data-ojp-teacher-receipts]').count(),1);
   assert.equal(await page.locator('[data-ojp-teacher-receipts] .ocl-receipt-row').count(),3);
   assert.equal(await page.locator('[data-ojp-teacher-report]').count(),0);
   await checkReceiptLayout(page,data.roster.rows,width<700,'fixture');
   assert.equal(await rows.nth(2).getByRole('button').count(),0);
   assert.equal(await page.getByRole('navigation',{name:'평가 단계'}).locator('[aria-current=step]').textContent(),'제출 현황');
   for(const [i,marker] of [[0,'LATEST_NOTEBOOK'],[1,'SECOND_STUDENT']]){
    const row=rows.nth(i),button=row.getByRole('button',{name:/원문 열기$/});
    await button.focus();await page.keyboard.press('Enter');
    await row.getByText(marker,{exact:true}).waitFor();
    const fits=await row.evaluate(li=>{
     const field=li.querySelector('dl').getBoundingClientRect(), opened=li.querySelector('.ocl-receipt-original').getBoundingClientRect(), r=li.getBoundingClientRect();
     return opened.height>0 && opened.top>=field.bottom-1 && opened.bottom<=r.bottom+1 && opened.right<=r.right+1;
    });assert(fits,'Expanded original belongs below the same row, inside its bounds');
    assert.equal(await row.locator('[aria-expanded=true]').count(),1);
    if(!i){await row.getByRole('combobox').selectOption({index:1});await row.getByText('FIRST_NOTEBOOK',{exact:true}).waitFor();}
    assert(!(await row.innerText()).includes('PRIVATE_COMMENT'));
    await row.getByRole('button',{name:/원문 닫기$/}).click();
    assert.equal(await row.getByRole('region').count(),0);
   }
   assert.equal(await page.locator('.ocl-workbench-detail, .ocl-grading-form').count(),0);
   await page.goto(origin+list+'/templates');
   await page.getByRole('link',{name:data.templateOverview.title,exact:true}).click();
   await page.getByRole('region',{name:'활동 개요'}).waitFor();
   assert.deepEqual(await nav.locator('[data-stage]').allTextContents(),stages);
   assert.equal(await page.locator('form.ocl-editor').count(),0);
   assert.deepEqual(errors,[]);
   await page.close();
   console.log('PASS '+width+'px: overview, visible stages, scoped receipts, inline attempt selection, missing submission');
  }
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
