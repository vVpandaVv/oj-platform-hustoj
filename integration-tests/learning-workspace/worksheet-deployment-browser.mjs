import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {spawn,execFileSync} from 'node:child_process';
import {createInterface} from 'node:readline';
import {readFileSync,mkdirSync} from 'node:fs';
import {createRequire} from 'node:module';
import {dirname,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
const require=createRequire(import.meta.url);
const dir=dirname(fileURLToPath(import.meta.url)),root=resolve(dir,'../..'),addon=resolve(root,'oj-ai-dashboard'),php=process.env.PHP_BINARY||'php';
const evidence=process.env.WORKSHEET_BROWSER_EVIDENCE;
if(evidence)mkdirSync(evidence,{recursive:true});
const screenshot=(page,name)=>evidence?page.screenshot({path:resolve(evidence,name+'.png')}):Promise.resolve();
const assets=new Map();
const addonCss=['admin-shell','assignment-workbench','worksheet-authoring-workbench','worksheet-evaluation-workbench','submission-evaluation-review-workbench','report-dashboard','worksheet-workflow','assessment-projects'];
for(const f of addonCss)assets.set(f+'.css',resolve(addon,'resources/css',f+'.css'));
assets.set('shared.css',resolve(root,'oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css'));
for(const f of ['worksheet-workflow','assignment-workbench','learner-labels','submission-studio'])assets.set(f+'.js',resolve(addon,'resources/js',f+'.js'));
function bridge(mode){
  const child=spawn(php,['-d','extension=pdo_sqlite',resolve(dir,'worksheet-deployment-browser-fixture.php'),mode],{windowsHide:true,stdio:['pipe','pipe','inherit']});
  let closed=false;
  const queue=[];const lines=createInterface({input:child.stdout});
  const fail=e=>{closed=true;for(const waiter of queue.splice(0))waiter.bad(e);};
  child.on('error',fail);child.stdin.on('error',fail);
  lines.on('line',line=>{const waiter=queue.shift();try{waiter.ok(JSON.parse(line));}catch(e){waiter.bad(e);}});
  const ended=new Promise(done=>child.once('close',code=>{fail(Error('PHP exit '+code));done(code);}));
  return {call:(path,other={})=>new Promise((ok,bad)=>{if(closed){bad(Error('PHP fixture is not running'));return;}queue.push({ok,bad});child.stdin.write(JSON.stringify({path,method:'GET',query:{},headers:{},...other})+'\n');}),close:async()=>{child.stdin.end();await ended;}};
}
const {chromium}=require(process.env.PLAYWRIGHT_PATH || 'playwright');
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH || undefined,headless:true,args:['--disable-background-networking','--no-first-run']});
console.log('Chromium',browser.version());
try {
  for(const [label,viewport] of [['desktop',{width:1365,height:900}],['mobile',{width:390,height:844}]]){
    const main=bridge('new'), existing=bridge('official'),ctx=await browser.newContext({viewport,timezoneId:'Asia/Seoul',locale:'ko-KR',serviceWorkers:'block'});
    let server;
    try{
      const initial=(await main.call('/init')).body, frozen=(await existing.call('/init')).body;
      const counts={writes:0,counts:0,receipts:0,details:0},errors=[],external=[];
      let postedId='',seenRoster=[];
      server=createServer(async(req,res)=>{
        try{
          const u=new URL(req.url,'http://127.0.0.1'),path=u.pathname,query=Object.fromEntries(u.searchParams);
          if(path==='/favicon.ico'){res.writeHead(204).end();return;}
          if(path.startsWith('/assets/')&&assets.has(path.slice(8))){res.setHeader('Content-Type',path.endsWith('.css')?'text/css':'text/javascript');res.end(readFileSync(assets.get(path.slice(8))));return;}
          if(path==='/oj-console/addons/oj-ai-dashboard/assignments'){
            const body=execFileSync(php,[resolve(addon,'tests/fixtures/render-workflow-page.php'),'assignment',JSON.stringify(query)],{encoding:'utf8'}).replaceAll('workflow-test-nonce','valid-rest-nonce');
            const css=['shared',...addonCss].map(f=>'<link rel="stylesheet" href="/assets/'+f+'.css">').join('');
            const js=['worksheet-workflow','learner-labels','submission-studio','assignment-workbench'].map(f=>'<script src="/assets/'+f+'.js"></script>').join('');
            res.setHeader('Content-Type','text/html; charset=utf-8');res.end('<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'+css+'<body><main class="ojp-console-main">'+body+'</main>'+js+'</body></html>');return;
          }
          if(!path.startsWith('/wp-json/oj-ai/v1/')){res.writeHead(404).end();return;}
          const route=path.slice('/wp-json/oj-ai/v1'.length);
          let answer;
          if(route==='/contexts')answer={status:200,body:{data:{items:['east','west'].map(id=>({type:'group',id,revision:'r1',label:id==='west'?'가상 서쪽 반':'가상 동쪽 반',selectable:true}))},meta:{}}};
          else if(route==='/worksheets')answer={status:200,body:{data:{items:[{id:initial.worksheet,title:'분수 비교 활동지',latest_publication_id:initial.publication,latest_publication_hash:initial.hash}]},meta:{}}};
          else{
            const chunks=[];for await(const chunk of req)chunks.push(chunk);const raw=Buffer.concat(chunks).toString();
            const data=raw?JSON.parse(raw):null;
            assert.ok(!/evaluate|feedback|release|enqueue|model/i.test(route),'Unexpected request '+route);
            answer=await (query.context_id==='class-21'?existing:main).call(route,{method:req.method,body:data,headers:req.headers,query});
            if(answer.status>=400)console.error(route,answer.status,JSON.stringify(answer.body));
            if(req.method==='POST'){counts.writes++;assert.equal(route,'/assignments');assert.equal(data.payload.context.id,'west');assert.equal(req.headers['idempotency-key'],data.command_id);postedId=answer.body.data?.assignment?.id;}
            if(query.view==='roster_count')counts.counts++;
            if(route.endsWith('/submissions')){counts.receipts++;assert.equal(query.projection,'receipt');seenRoster=answer.body.data.items;for(const item of seenRoster)assert.deepEqual(Object.keys(item).sort(),['student','submission_id','submitted_at_utc','target_id']);}
            if(route.startsWith('/submissions/')){counts.details++;assert.equal(query.projection,'receipt');assert.deepEqual(Object.keys(answer.body.data.submission).sort(),['answers','assignment_id','files','student','submission_id','submitted_at_utc']);}
          }
          res.writeHead(answer.status,{'Content-Type':'application/json; charset=utf-8'}).end(JSON.stringify(answer.body));
        }catch(e){errors.push(String(e));console.error(e);res.writeHead(500).end('{}');}
      });
      await new Promise((ok,bad)=>{server.once('error',bad);server.listen(0,'127.0.0.1',ok);});
      const origin='http://127.0.0.1:'+server.address().port, base=origin+'/oj-console/addons/oj-ai-dashboard/assignments';
      await ctx.route('**/*',r=>{if(new URL(r.request().url()).origin===origin)return r.continue();external.push(r.request().url());return r.abort();});
      const p=await ctx.newPage();p.setDefaultTimeout(12000);p.on('pageerror',e=>errors.push(e.message));
      await p.goto(base+'?stage=assignment&worksheet_id='+initial.worksheet);
      await p.getByRole('button',{name:'새 배포',exact:true}).click();const dialog=p.locator('[data-role=wizard]');
      await dialog.locator('[data-field=context]').selectOption({label:'가상 서쪽 반'});
      for(const [key,value] of [['opens-at','2027-02-01T09:00'],['due-at','2027-02-01T08:00'],['closes-at','2027-02-01T12:00']])await dialog.locator('[data-field="'+key+'"]').fill(value);
      await dialog.getByRole('button',{name:'다음'}).click();assert.match(await dialog.locator('[data-role=wizard-notice]').innerText(),/순서/);
      await dialog.locator('[data-field="due-at"]').fill('2027-02-01T10:00');await dialog.getByRole('button',{name:'다음'}).click();
      await p.waitForFunction(()=>document.querySelector('[data-review=count]').textContent==='40명');
      assert.equal(await dialog.locator('select:visible,input:visible').count(),0);assert.match(await dialog.locator('[data-review=context]').innerText(),/가상 서쪽 반/);
      await screenshot(p,label+'-confirm');
      await dialog.getByRole('button',{name:'배포 확정'}).click();await p.waitForURL(/stage=submissions/);
      await p.waitForFunction(()=>document.querySelectorAll('[data-receipt-rows] tr').length===40);
      assert.equal(new URL(p.url()).searchParams.get('assignment_id'),postedId);
      assert.equal(seenRoster.filter(row=>row.submission_id).length,0);
      const sql=(await main.call('/verify')).body;assert.deepEqual(sql,{assignments:1,targets:40,id:postedId});
      const box=await p.evaluate(()=>({width:innerWidth,scroll:document.documentElement.scrollWidth,navs:document.querySelectorAll('nav[aria-label="평가 단계"].ojp-assessment-steps').length,current:document.querySelector('[aria-current="step"][data-workflow-step]')?.dataset.workflowStep}));
      assert.equal(box.navs,1);assert.equal(box.current,'submissions');
      assert.equal(box.width,viewport.width);assert.equal(box.scroll,viewport.width,'Roster overflows at '+viewport.width+'px');
      const controlsFit=await p.locator('[data-receipt-studio] .oj-ai-assignment__filters :is(input,select,button)').evaluateAll(els=>els.length>0 && els.every(e=>{const r=e.getBoundingClientRect();return r.width>0 && r.left>=0 && r.right<=innerWidth+1;}));
      assert.ok(controlsFit,'All roster filters must fit horizontally');
      await screenshot(p,label+'-roster');
      await p.goto(base+'?'+new URLSearchParams({stage:'submissions',worksheet_id:initial.worksheet,context_type:'class',context_id:'class-21',context_revision:'class-r3',publication_id:frozen.publication,publication_hash:frozen.hash,assignment_id:frozen.id}));
      await p.waitForFunction(()=>document.querySelectorAll('[data-receipt-rows] tr').length===3);
      await p.locator('[data-receipt-filter]').selectOption('submitted');assert.equal(await p.locator('[data-receipt-rows] tr').count(),1);
      await p.locator('[data-receipt-rows] button').click();await p.getByText('공식 답안',{exact:true}).waitFor();
      assert.equal(await p.getByRole('button',{name:'풀이.pdf'}).count(),1);
      await screenshot(p,label+'-official');await p.keyboard.press('Escape');assert.equal(await p.locator('[data-receipt-detail]').isVisible(),false);
      assert.equal(await p.locator('[data-receipt-filter]').inputValue(),'submitted');
      assert.deepEqual(errors,[]);assert.deepEqual(external,[]);assert.deepEqual(counts,{writes:1,counts:1,receipts:2,details:1});
      console.log('PASS',label,JSON.stringify({viewport,counts,targets:sql.targets,box,externalRequests:external.length,pageErrors:errors.length}));
    }finally{await ctx.close();if(server?.listening)await new Promise(done=>server.close(done));await main.close();await existing.close();}
  }
}finally{await browser.close();}
