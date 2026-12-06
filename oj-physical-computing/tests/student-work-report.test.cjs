'use strict';
const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const {studio}=require('./lib/studio-dom.cjs');

test('student originals are opt-in, scoped to the printed submission, escaped and interleaved',async t=>{
 const {w,d,click}=studio(t,path.resolve(__dirname,'../resources/js/assessment-results.js'),'<div id="root"></div>');
 function Page(){this.status=d.createElement('p');this.root=d.querySelector('#root');this.content=this.root;}
 Page.prototype.button=function(text,run){const b=d.createElement('button');b.textContent=text;b.onclick=()=>this.run(run);return b;};
 Page.prototype.run=function(run){return this.pending=Promise.resolve().then(run);};
 w.OJPhysicalResults(Page);Page.prototype.reportPane=async()=>{};const page=new Page(),calls=[];
 const review={criteria:[],totalScore:12,feedback:'Approved feedback',feedbackApproved:true};
 const items=[{displayName:'A <student>',submission:{id:101,state:'confirmed',review}},{displayName:'B student',submission:{id:202,state:'confirmed',review}},{displayName:'No submission',submission:null}];
 const state={id:42,meta:{title:'Activity',criteria:[]},items,selected:new Set([0])};
 const original='let x = "<img src=x onerror=alert(1)>";\n'+'long-line-'.repeat(2000);
 page.api=async(route)=>{calls.push(route);return {id:101,data:{project:{files:{'main.ts':original,'pxt.json':'PRIVATE METADATA','main.blocks':'<xml>BLOCKS</xml>'}},explanation:'Student explanation <script>bad()</script>',objective:{secret:'HIDDEN TEST'},ai:{secret:'AI META'}}};};
 let printed;w.OJP={printReports:(sheets,options)=>{printed={sheets,options};}};
 const panel=page.resultsPanel(42,{meta:state.meta,items},'report');page.root.append(panel);
 const option=[...panel.querySelectorAll('label')].find(l=>l.textContent==='학생 작성 내용 포함').querySelector('input');
 assert.equal(option.checked,false,'default is off');
 await page.printResults(state,false);assert.deepEqual(calls,[]);assert.equal(printed.sheets.length,1);
 await page.printResults(state,true);assert.deepEqual(calls,['teacher/assessments/deployments/42/receipts/101']);
 assert.equal(printed.sheets.length,2);const appendix=printed.sheets[1];
 assert(appendix.matches('article.ojp-report-sheet.ojp-report-sheet--student-work'));
 assert.equal(appendix.querySelector('.ojp-report-sheet__student').textContent,'A <student>');
 assert.equal(appendix.querySelector('pre').textContent,original);assert.equal(appendix.querySelector('img,script'),null);
 assert(!/PRIVATE METADATA|BLOCKS|HIDDEN TEST|AI META|B student/.test(appendix.textContent));
 assert.equal(appendix.style.overflow,'visible');
 // Shared renderer receives only explicit strings, once per selected student.
 const payloads=[];w.eval(fs.readFileSync(path.resolve(__dirname,'../../oj-integration-rebuild/oj-platform/resources/ui/js/oj-ui.js'),'utf8'));
 const render=w.OJP.reportStudentWork;w.OJP.reportStudentWork=data=>{payloads.push(data);return render(data);};
 w.OJP.printReports=(sheets,options)=>{printed={sheets,options};};
 await page.printResults(state,true);
 assert.equal(payloads.length,1);assert.deepEqual(Object.keys(payloads[0]).sort(),['activity','sections','student']);
 assert.equal(printed.sheets[1].querySelector('pre').textContent,original);assert.equal(printed.sheets[1].querySelector('img,script'),null);
 page.api=async route=>{calls.push(route);const id=Number(route.split('/').pop());return {id,data:{project:{files:{}},explanation:''}};};
 await page.printResults({...state,selected:new Set()},true);
 assert.deepEqual(Array.from(printed.sheets,n=>n.querySelector('.ojp-report-sheet__student').textContent),['A <student>','A <student>','B student','B student']);
 assert.match(printed.sheets[1].textContent,/저장된 학생 작성 내용이 없습니다/);
 page.api=async()=>({id:202,data:{project:{files:{'main.ts':'WRONG STUDENT'}}}});
 await assert.rejects(page.printResults(state,true),/새로고침 후 다시 출력/);
 page.api=async()=>({id:101,created_at:'changed',data:{project:{files:{'main.ts':'CHANGED SNAPSHOT'}}}});
 await assert.rejects(page.printResults({...state,items:[{...items[0],submission:{...items[0].submission,createdAt:'original'}}]},true),/새로고침 후 다시 출력/);
 page.api=async()=>{throw Error('Forbidden');};await page.printResults(state,true);assert.match(printed.sheets[1].textContent,/권한 또는 제출 기록/);
 // The compact control passes its current value to the print command.
 let checked;page.printResults=async(s,on)=>{checked=on;};option.click();await click('학생별 보고서 출력',panel);await page.pending;assert.equal(checked,true);
});
