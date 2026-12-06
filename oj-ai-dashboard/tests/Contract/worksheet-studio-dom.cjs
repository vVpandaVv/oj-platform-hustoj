// Offline DOM only. PHP renders the page; production scripts handle every interaction.
'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const {JSDOM} = require('jsdom');
const root = resolve(__dirname,'../..');
const worksheet = '01K00000000000000000000001', publication = '01K00000000000000000000002';
const assignment = '01K00000000000000000000003', hash = 'a'.repeat(64);
const groups = ['east','west'].map(id => ({type:'group',id,revision:'r1',selectable:true,label:id}));
const tick = () => new Promise(done => setImmediate(done));
function setup(query) {
  const html = execFileSync(process.env.PHP_BINARY || 'php',[resolve(root,'tests/fixtures/render-workflow-page.php'),'assignment',JSON.stringify(query)],{encoding:'utf8'});
  const dom = new JSDOM(html,{url:'https://fixture.invalid/oj-console/addons/oj-ai-dashboard/assignments?' + new URLSearchParams(query),runScripts:'outside-only'});
  const w = dom.window;
  w.HTMLDialogElement.prototype.showModal = function(){this.setAttribute('open','');};
  w.HTMLDialogElement.prototype.close = function(){this.removeAttribute('open'); this.dispatchEvent(new w.Event('close'));};
  const run = file => w.eval(readFileSync(resolve(root,'resources/js/'+file+'.js'),'utf8'));
  return {dom,w,run,q:selector=>w.document.querySelector(selector)};
}
async function wizard(preselect) {
  const {dom,w,run,q} = setup({worksheet_id:worksheet,...(preselect?{context_type:'group',context_id:'west',context_revision:'r1'}:{})});
  const requests = [];
  w.fetch = async (url,opts) => {
    const u = new URL(url,w.location.href); requests.push(u);
    assert.notEqual(opts.method,'POST');
    const data = u.pathname.endsWith('/contexts') ? {items:groups} : u.pathname.endsWith('/worksheets') ?
      {items:[{id:worksheet,title:'Fixture worksheet',latest_publication_id:publication,latest_publication_hash:hash}]} :
      u.searchParams.get('view')==='roster_count' ? {target_count:40} : {items:[{id:u.searchParams.get('context_id')==='west'?assignment:publication,title:'Frozen title',worksheet_id:worksheet,worksheet_publication_id:publication,publication_hash:hash,state:'open',target_count:40,progress:{submitted:1,roster:40},actions:['assignment.close']}]};
    return {ok:true,json:async()=>({data,meta:{}})};
  };
  run('worksheet-workflow'); run('learner-labels'); run('assignment-workbench'); await tick();
  const list=q('[data-role=assignment-list]');
  assert.equal(list.rows.length,2);
  assert.equal(list.rows[0].cells[1].textContent,'east');assert.equal(list.rows[1].cells[1].textContent,'west');
  const receipt=new URL(list.rows[1].cells[4].querySelector('a').href);
  assert.equal(receipt.searchParams.get('context_id'),'west');assert.equal(receipt.searchParams.get('assignment_id'),assignment);
  assert.ok(list.rows[1].querySelector('[data-command=close]'));
  q('[data-action=new]').click();
  const modal=q('[data-role=wizard]'), group=q('[data-group-index="1"]');
  assert.ok(modal.open); assert.equal(q('[data-step="2"]').hidden,preselect);
  if(!preselect){group.checked=true;group.dispatchEvent(new w.Event('change',{bubbles:true}));}
  assert.equal(group.checked,true);
  assert.equal(q('[data-step="3"]').hidden,false,'The native sheet combines targets and period before read-only confirmation.');
  q('[data-field="opens-at"]').value='2027-02-05T09:00';
  q('[data-field="due-at"]').value='2027-02-04T10:00';
  q('[data-field="closes-at"]').value='2027-02-05T12:00';
  q('[data-action=next]').click(); assert.equal(q('[data-step="4"]').hidden,true);
  q('[data-field="due-at"]').value='2027-02-05T10:00';
  q('[data-action=next]').click(); await tick();
  assert.equal(q('[data-step="4"]').hidden,false); assert.equal(q('[data-step="2"]').hidden,true);
  assert.equal(q('[data-step="4"]').querySelector('select,input'),null);
  assert.match(q('[data-review=context]').textContent,/west/); assert.equal(q('[data-review=count]').textContent,'40명');
  assert.equal(q('[data-action=create]').disabled,false);
  assert.equal(requests.find(url=>url.searchParams.has('view')).searchParams.get('context_id'),'west');
  q('[data-action=previous]').click(); assert.equal(group.checked,true);
  q('[data-action=cancel]').click(); assert.equal(modal.open,false); assert.equal(w.document.activeElement,q('[data-action=new]'));
  dom.window.close();
}
async function roster() {
  const {dom,w,run,q} = setup({stage:'submissions',assignment_id:assignment,worksheet_id:worksheet,publication_id:publication,publication_hash:hash,context_type:'group',context_id:'west',context_revision:'r1'});
  const rows = Array.from({length:40},(_,i)=>({student:'Student '+(i+1),participation:i===0?'submitted':i===1?'in_progress':'missing',submission_id:i===0?'s1':null,submitted_at_utc:i===0?'2027-02-05 09:30:00':null}));
  const paths=[];
  w.fetch = async url => {
    const u=new URL(url,w.location.href);
    paths.push(u.pathname);
    const scoped=u.pathname.includes('/submissions');
    if(scoped) assert.equal(u.searchParams.get('projection'),'receipt');
    return {ok:true,json:async()=>({data:u.pathname.endsWith('/s1')?{submission:{assignment_id:assignment,submission_id:'s1',student:'Student 1',submitted_at_utc:null,answers:{q1:'Original answer'},files:[]}}:
      scoped?{assignment:{id:assignment,publication_id:publication,title:'Fixture worksheet'},items:rows}:{items:[]},meta:{}})};
  };
  run('worksheet-workflow');run('submission-studio');await tick();
  assert.deepEqual(paths,['/wp-json/oj-ai/v1/assignments/'+assignment+'/submissions']);
  assert.equal(q('[data-receipt-rows]').children.length,40);
  assert.match(q('[data-receipt-status]').textContent,/전체 40명 · 제출 1명 · 진행 중 1명 · 미제출 38명/);
  q('[data-receipt-filter]').value='in_progress';q('[data-receipt-filter]').dispatchEvent(new w.Event('change'));
  assert.equal(q('[data-receipt-rows]').children.length,1);assert.equal(q('[data-receipt-rows] button'),null);
  q('[data-receipt-refresh]').click();await tick();assert.equal(paths.length,2);
  q('[data-receipt-filter]').value='submitted';q('[data-receipt-filter]').dispatchEvent(new w.Event('change'));
  assert.equal(q('[data-receipt-rows]').children.length,1);q('[data-receipt-rows] button').click();await tick();
  const trigger=q('[data-receipt-rows] button'), detail=q('[data-receipt-detail]');
  assert.equal(detail.closest('tr'),trigger.closest('tr'));assert.equal(trigger.getAttribute('aria-controls'),detail.id);
  assert.match(detail.textContent,/Original answer/);assert.equal(trigger.getAttribute('aria-expanded'),'true');assert.equal(q('dialog'),null);
  trigger.click();assert.equal(detail.hidden,true);assert.equal(detail.textContent,'');assert.equal(trigger.getAttribute('aria-expanded'),'false');
  let finish;w.fetch=()=>new Promise(resolve=>{finish=resolve;});trigger.click();
  q('[data-receipt-filter]').value='missing';q('[data-receipt-filter]').dispatchEvent(new w.Event('change'));
  finish({ok:true,json:async()=>({data:{submission:{assignment_id:assignment,submission_id:'s1',answers:{q1:'STALE ORIGINAL'},files:[]}}})});
  await tick();assert.equal(q('[data-receipt-rows]').children.length,38);assert.equal(q('[data-receipt-rows] button'),null);
  assert.doesNotMatch(q('[data-receipt-rows]').textContent,/STALE ORIGINAL/);
  assert.equal(q('[data-role="submission-actions"]'),null);
  dom.window.close();
}
async function partialRead() {
  const {dom,w,run,q}=setup({worksheet_id:worksheet});
  w.fetch=async url=>{
    const u=new URL(url,w.location.href);
    const deny=u.pathname.endsWith('/worksheets')||u.searchParams.get('context_id')==='west';
    const items=u.pathname.endsWith('/contexts')?groups:[{id:assignment,title:'Frozen',worksheet_id:worksheet,state:'closed',progress:{submitted:0,roster:2}}];
    return {ok:!deny,status:deny?403:200,json:async()=>deny?{message:'forbidden'}:{data:{items},meta:{}}};
  };
  run('worksheet-workflow');run('learner-labels');run('assignment-workbench');await tick();
  assert.equal(q('[data-role=assignment-list]').rows.length,1);
  assert.match(q('[data-role=notice]').textContent,/west/);assert.match(q('[data-role=publication-notice]').textContent,/권한/);
  assert.ok(q('[data-action=new]').disabled);dom.window.close();
}
(async()=>{await wizard(false);await wizard(true);await roster();await partialRead();console.log('PASS: cross-group deployments, partial authorization, single group selection, receipt counts, filters and official answers only.');})().catch(e=>{console.error(e);process.exitCode=1;});
