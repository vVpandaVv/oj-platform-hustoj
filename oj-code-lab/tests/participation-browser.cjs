'use strict';
// Real student markup/assets, native PHP controllers and native/common SQLite on one connection.
// WordPress account/nonce, original SDK context and MySQL locking/dialect are explicit fixture boundaries.
const fs=require('node:fs'),path=require('node:path'),http=require('node:http'),readline=require('node:readline'),assert=require('node:assert/strict');
const {spawn,execFileSync}=require('node:child_process');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const root=path.resolve(__dirname,'..'),workspace=path.dirname(root),core=path.join(workspace,'oj-integration-rebuild/oj-platform');
const out=process.env.OCL_PARTICIPATION_OUTPUT||path.join(workspace,'_notes/tmp/codelab-participation-browser');fs.mkdirSync(out,{recursive:true});
const report={boundary:'Actual student renderer/JS -> actual native controller + core SQL service; original SDK/identity/nonce/MySQL dialect fixtures. No Python/AI execution or operating records.',checks:[],requests:[],pageErrors:[]};
const check=(name,value)=>{assert.ok(value,name);report.checks.push(name);};
const worker=spawn(process.env.PHP_BINARY||'D:/php/php.exe',['-d','extension=pdo_sqlite',path.join(__dirname,'fixtures/participation-browser.php')],{cwd:root,stdio:['pipe','pipe','pipe']});
let stderr='';worker.stderr.on('data',c=>stderr+=c);
const waiting=[];let readyResolve;const ready=new Promise(r=>readyResolve=r);let seed;
readline.createInterface({input:worker.stdout}).on('line',line=>{try{const json=JSON.parse(line);if(json.ready){seed=json;readyResolve(json);}else{const task=waiting.shift();if(task)task(json);}}catch(e){stderr+=line+'\n';}});
let chain=Promise.resolve();const rpc=(action,payload={},teacher=false)=>chain=chain.then(()=>new Promise(resolve=>{waiting.push(resolve);worker.stdin.write(JSON.stringify({action,payload,teacher})+'\n');}));
worker.on('exit',code=>{if(code&&waiting.length)waiting.splice(0).forEach(r=>r({status:500,data:{message:stderr||'PHP fixture exited '+code}}));});
const rendered=JSON.parse(execFileSync(process.env.PHP_BINARY||'D:/php/php.exe',[path.join(__dirname,'project-pages-render.php')],{encoding:'utf8'}));
const server=http.createServer(async(req,res)=>{
 try{
  const url=new URL(req.url,'http://fixture');let result;
  if(url.pathname==='/project'){
   const body=rendered.pages.workspace.replaceAll('00000000-0000-4000-8000-000000000001',seed.id);
   const css=['/platform.css','/participation.css','/console.css','/lab.css','/markdown.css','/projects.css'].map(p=>'<link rel="stylesheet" href="'+p+'">').join('');
   const js=['/participation.js','/project-common.js','/worker-runtime.js','/markdown-it.js','/markdown.js','/text-cell.js','/cell-editor.js','/lab.js','/project-lab.js'].map(p=>'<script defer src="'+p+'"></script>').join('');
   res.setHeader('content-type','text/html; charset=utf-8');res.end('<!doctype html><html lang="ko" data-ojp-scheme="'+(url.searchParams.get('scheme')||'light')+'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'+css+js+'</head><body class="ojp-app"><main>'+body+'</main></body></html>');return;
  }
  const assets={'/platform.css':core+'/resources/ui/css/oj-ui-system.css','/participation.css':core+'/resources/features/assessment-participation/workspace.css','/participation.js':core+'/resources/features/assessment-participation/workspace.js','/markdown-it.js':root+'/resources/vendor/markdown-it/markdown-it.js'};
  for(const name of ['console.css','lab.css','markdown.css','projects.css'])assets['/'+name]=root+'/resources/css/'+name;
  for(const name of ['project-common.js','worker-runtime.js','markdown.js','text-cell.js','cell-editor.js','lab.js','project-lab.js'])assets['/'+name]=root+'/resources/js/'+name;
  if(assets[url.pathname]){res.setHeader('content-type',url.pathname.endsWith('.css')?'text/css':'text/javascript');res.end(fs.readFileSync(assets[url.pathname]));return;}
  const font=url.pathname.match(/\/fonts\/pretendard\/(PretendardVariable\.subset\.\d+\.woff2)$/);if(font){res.setHeader('content-type','font/woff2');res.end(fs.readFileSync(core+'/resources/ui/fonts/pretendard/'+font[1]));return;}
  let text='';for await(const chunk of req)text+=chunk;const data=text?JSON.parse(text):{};
  if(url.pathname==='/wp-json/oj-platform/v1/participation')result=await rpc(data.action,data.payload);
  else if(url.pathname==='/api/my-projects/'+seed.id){result=await rpc(req.method==='PUT'?'save':'show',data);}
  else if(url.pathname==='/api/my-projects/'+seed.id+'/start')result=await rpc('start',data);
  else if(url.pathname==='/api/my-projects/'+seed.id+'/submissions')result=await rpc('submit',data);
  else if(url.pathname==='/favicon.ico'){res.writeHead(204);res.end();return;}
  else throw Error('Unexpected request '+req.method+' '+url.pathname);
  report.requests.push({path:url.pathname,method:req.method,status:result.status});res.writeHead(result.status,{'content-type':'application/json; charset=utf-8'});res.end(JSON.stringify(result.data));
 }catch(e){stderr+=e.stack+'\n';res.writeHead(500,{'content-type':'application/json'});res.end(JSON.stringify({message:e.message}));}
});
(async()=>{
 await Promise.race([ready,new Promise((_,reject)=>setTimeout(()=>reject(Error('PHP startup failed: '+stderr)),15000))]);
 await new Promise(r=>server.listen(0,'127.0.0.1',r));const origin='http://127.0.0.1:'+server.address().port;
 const browser=await chromium.launch({executablePath:process.env.CHROMIUM_PATH,headless:true});
 try{
  const before=await rpc('inspect');check('GET/renderer has no native generation, participation or receipt',before.data.native===null&&before.data.lease.participation===null&&before.data.submissions===0);
  for(const width of [320,390,768,1440])for(const scheme of ['light','dark']){
   const page=await browser.newPage({viewport:{width,height:900}});page.on('pageerror',e=>report.pageErrors.push(e.message));
   await page.goto(origin+'/project?scheme='+scheme);const begin=page.getByRole('button',{name:'평가 시작 · 이어하기',exact:true});await begin.waitFor();
   check('Explicit start fits '+width+' '+scheme,await begin.evaluate(n=>n.getBoundingClientRect().right<=innerWidth+1));
   check('No native cells are editable before explicit start '+width+' '+scheme,await page.locator('[data-field="cells"] textarea').count()===0);
   await begin.click();await page.locator('[data-field="cells"] [data-cell-id]').first().waitFor();
   const native=await rpc('inspect');check('Actual native generation bound at '+width+' '+scheme,native.data.native.participation.generation===native.data.lease.participation.context.attempt);
   check('One active lease resumes at '+width+' '+scheme,native.data.lease.participation.status==='active');
   await page.screenshot({path:path.join(out,'started-'+width+'-'+scheme+'.png'),fullPage:true});await page.close();
  }
  const first=await rpc('inspect'),generation=first.data.native.participation.generation;
  const current=await rpc('show');const saved=await rpc('save',{formatVersion:current.data.formatVersion,revision:current.data.revision,cells:current.data.cells,checklist:current.data.checklist});check('Original save CAS succeeds under exact native lease',saved.status===200);
  const reflection={};for(const q of current.data.project.settings.reflection)reflection[q.id]='직접 작성한 회고';
  const receipt=await rpc('submit',{revision:saved.data.revision,reflection});check('Native receipt succeeds',receipt.status===200);
  const ended=await rpc('inspect');check('Durable receipt ends common lease',ended.data.submissions===1&&ended.data.lease.participation===null);
  const next=await rpc('start');check('Explicit next generation differs',next.data.participation.context.attempt!==generation);
  const released=await rpc('command',{operation:'release',participationId:next.data.participation.id,requestId:'browser-release',reason:'교사 확인'},true);check('Teacher releases only controls',released.status===200&&released.data.participation.status==='released');
  const reopened=await rpc('start');check('Released generation is editable without reapplying controls',reopened.status===200&&reopened.data.managed===false);
  check('No page errors',report.pageErrors.length===0);check('No fixture errors',stderr==='');
  report.passed=true;
 }finally{await browser.close();}
})().catch(e=>{report.passed=false;report.error=e.stack;process.exitCode=1;}).finally(()=>{
 worker.stdin.end();worker.kill();server.close();fs.writeFileSync(path.join(out,'results.json'),JSON.stringify(report,null,2)+'\n');console.log(JSON.stringify({passed:report.passed,checks:report.checks.length,pageErrors:report.pageErrors,error:report.error,stderr}));
});
