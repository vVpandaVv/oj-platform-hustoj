const {test} = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');

// Execute the complete shipped lab.js; emulate only the DOM and transport.
class Element {
  constructor(tag='div') { this.tag=tag; this.children=[]; this.events={}; this.fields={}; this.style={}; this.dataset={}; this.value=''; this.disabled=false; this.hidden=false; this._html=''; this._text=''; }
  set innerHTML(value) { this._html=value; this.children=[]; }
  get innerHTML() { return this._html; }
  set textContent(value) { this._text=value; this._html=''; this.children=[]; }
  get textContent() { return this._text; }
  appendChild(child) { return this.insertBefore(child,null); }
  replaceChildren(...children) { for (const child of [...this.children]) child.remove(); this._text=''; this._html=''; children.forEach(child=>this.appendChild(child)); }
  get parentNode() { return this.parent; }
  get firstChild() { return this.children[0] || null; }
  insertBefore(child,reference) {
    if(reference!==null && !this.children.includes(reference)) throw new Error('Reference is not a child');
    if(child.parent) child.remove();
    const index=reference===null?this.children.length:this.children.indexOf(reference);
    child.parent=this; this.children.splice(index,0,child); return child;
  }
  remove() { if(this.parent) this.parent.children=this.parent.children.filter(x=>x!==this); this.parent=null; }
  get nextElementSibling() { return this.parent?.children[this.parent.children.indexOf(this)+1] || null; }
  get tagName() { return this.tag.toUpperCase(); }
  get lastElementChild() { return this.children.at(-1); }
  get classList() {
    const values=()=>new Set((this.className||'').split(/\s+/).filter(Boolean));
    const write=names=>{this.className=[...names].join(' ');};
    return {contains:name=>values().has(name),add:(...names)=>{const set=values();names.forEach(x=>set.add(x));write(set);},remove:(...names)=>{const set=values();names.forEach(x=>set.delete(x));write(set);},toggle:(name,force)=>{const set=values(),on=force===undefined?!set.has(name):force;if(on)set.add(name);else set.delete(name);write(set);return on;}};
  }
  setAttribute(name,value) { (this.attributes ||= {})[name]=String(value); }
  removeAttribute(name) { if(this.attributes)delete this.attributes[name]; }
  focus(options) { this.focusOptions=options; this.ownerDocument.activeElement=this; }
  scrollIntoView(options) { this.scrollOptions=options; }
  addEventListener(type,fn) { this.events[type]=fn; }
  fire(type,event={}) { this.events[type]?.(event); }
  getAttribute(name) { return name==='data-config'?JSON.stringify(this.config||{restUrl:'/api',nonce:'test-only'}):(this.attributes?.[name] ?? null); }
  querySelector(selector) {
    if(selector.startsWith('.')) {
      return this.descendants().find(x=>(x.className||'').split(' ').includes(selector.slice(1))) || null;
    }
    return this.fields[selector] ||= Object.assign(new Element(),{ownerDocument:this.ownerDocument});
  }
  querySelectorAll(selector) {
    if(selector==='button, input') return Object.values(this.fields);
    if(selector==='[data-cell-id]') return this.descendants().filter(x=>x.dataset.cellId);
    if(selector.startsWith('.')) return this.descendants().filter(x=>(x.className||'').split(' ').includes(selector.slice(1)));
    return [];
  }
  descendants() { return this.children.flatMap(x=>[x,...x.descendants()]); }
}
const flush = () => new Promise(resolve=>setImmediate(resolve));
function app(options={}) {
  const root=new Element(); root.config=options.config; const requests=[]; const timers=[]; const events={}; const workers=[];
  class Worker { constructor(){this.sent=[];workers.push(this);} postMessage(data){this.sent.push(data);if(data.type==='init' && options.autoReady!==false)queueMicrotask(()=>this.emit({type:'ready'}));} terminate(){this.terminated=true;} emit(data){this.onmessage({data});} }
  const document={querySelector:()=>root,createElement:tag=>Object.assign(new Element(tag),{ownerDocument:document}),createTextNode:text=>Object.assign(new Element('text'),{textContent:text,ownerDocument:document}),addEventListener:(_,cb)=>{document.ready=cb;}};
  root.ownerDocument=document;
  for (const [action,label] of [['add-cell','여기에 코드 셀 추가'],['add-text-cell','여기에 텍스트 셀 추가']]) {
    const button=root.querySelector(`[data-action="${action}"]`);button.tag='button';button.type='button';button.setAttribute('aria-label',label);
  }
  const window={crossOriginIsolated:true,addEventListener:(type,fn)=>events[type]=fn,setInterval:fn=>timers.push(fn),setTimeout:()=>0};
  const context={document,window,Worker,SharedArrayBuffer,Atomics,TextEncoder,TextDecoder,setTimeout,clearTimeout,console,fetch:(url,options)=>new Promise((resolve,reject)=>requests.push({url,options,resolve,reject}))};
  vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../resources/js/worker-runtime.js'),'utf8'),context);
  vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../resources/js/lab.js'),'utf8'),context);
  document.ready();
  const field=name=>root.querySelector(`[data-field="${name}"]`);
  const action=name=>root.querySelector(`[data-action="${name}"]`).fire('click');
  // Successful notebook fixtures use the current transport envelope by default.
  const respond=(i,data,ok=true,status=200)=>requests[i].resolve({ok,status,json:()=>Promise.resolve(i===0 && data && Array.isArray(data.cells) ? {formatVersion:2,...data} : data)});
  return {root,document,requests,timers,events,workers,field,action,respond};
}
async function loaded() {
  const a=app(); a.respond(0,{revision:1,cells:[{id:'c1',code:'print(1)',outputs:[]}]}); await flush(); return a;
}
function edit(a,code) { const textarea=a.field('cells').querySelector('.ocl-code'); textarea.value=code; textarea.fire('input'); }
function isDirty(a) { let prevented=false; a.events.beforeunload({preventDefault:()=>prevented=true}); return prevented; }
test('mixed cells retain literal notes and order with formatVersion 2',async()=>{
  const a=await loaded();
  a.field('cells').querySelectorAll('.ocl-btn-insert-text')[0].fire('click');
  const note=cellRows(a)[0].querySelector('.ocl-text');
  note.value='풀이 기록\n  <script>print("메모")</script>\n끝'; note.fire('input');
  a.action('add-text-cell');
  const last=cellRows(a).at(-1).querySelector('.ocl-text'); last.value='다음에 이어서'; last.fire('input');
  a.action('save'); const body=JSON.parse(a.requests[1].options.body);
  assert.equal(body.formatVersion,2);
  assert.deepEqual(body.cells.map(c=>c.type),['text','code','text']);
  assert.equal(body.cells[0].code,note.value); assert.deepEqual(body.cells[0].outputs,[]);
  assert.equal(a.document.activeElement,last);
  assert.equal(cellRows(a)[0].querySelector('.ocl-btn-run'),null);
});
test('run all executes only code cells in mixed notebook order',async()=>{
  const a=app(); a.respond(0,{formatVersion:2,revision:3,cells:[
    {id:'note',type:'text',code:'this is not Python',outputs:[{type:'error',text:'discard'}]},
    {id:'one',type:'code',code:'print(1)',outputs:[]},
    {id:'two',type:'text',code:'설명',outputs:[]},
    {id:'three',type:'code',code:'print(3)',outputs:[]},
  ]}); await flush();
  assert.equal(cellRows(a)[0].querySelector('.ocl-output'),null);
  a.action('run-all'); await flush(); const worker=a.workers[0];
  assert.equal(worker.sent[1].code,'print(1)'); worker.emit({type:'result',id:worker.sent[1].id}); await flush();
  assert.equal(worker.sent[2].code,'print(3)'); worker.emit({type:'result',id:worker.sent[2].id}); await flush();
  assert.equal(worker.sent.length,3); a.action('save');
  assert.deepEqual(JSON.parse(a.requests[1].options.body).cells[0].outputs,[]);
  a.action('stop');
});
test('unsupported cell types block load and writes instead of converting content',async()=>{
  const a=app();a.respond(0,{revision:1,cells:[{id:'future',type:'unknown',code:'keep',outputs:[]}]});await flush();
  a.action('save');assert.equal(a.requests.length,1);assert.match(a.field('status').textContent,/저장/);
});
test('old or unknown server formats never enable edits or writes',async()=>{
  for(const formatVersion of [undefined,1,3]) {
    const a=app();
    a.requests[0].resolve({ok:true,status:200,json:()=>Promise.resolve({formatVersion,revision:1,cells:[{id:'old',code:'keep',outputs:[]}]})});
    await flush();a.action('save');assert.equal(a.requests.length,1);assert.equal(a.field('cells').children.length,0);
  }
});
test('stopping execution preserves the existing editors and note focus',async()=>{
  const a=await loaded();a.action('add-text-cell');const note=cellRows(a)[1].querySelector('.ocl-text');
  note.value='중단 후에도 기록';note.fire('input');const code=cellRows(a)[0].querySelector('.ocl-code');
  a.action('stop');assert.equal(cellRows(a)[1].querySelector('.ocl-text'),note);
  assert.equal(cellRows(a)[0].querySelector('.ocl-code'),code);assert.equal(a.document.activeElement,note);
});
test('manual width preserves the pending run, unsaved code and original editor',async()=>{
  const a=await loaded(), editor=cellRows(a)[0].querySelector('.ocl-code');
  edit(a,'print(42)');a.action('run-all');await flush();
  const worker=a.workers[0],run=worker.sent[1],control=a.root.querySelector('[data-action="notebook-width"]');
  assert.equal(run.code,'print(42)');
  for(const expected of ['wide',null]){
    a.action('notebook-width');
    assert.equal(a.root.getAttribute('data-ojp-layout'),expected);
    assert.equal(a.root.getAttribute('data-ojp-content-layout'),expected?'':null);
    assert.equal(control.getAttribute('aria-pressed'),expected?'true':'false');
    assert.equal(control.textContent,expected?'기본 폭으로':'넓게 보기');
    assert.equal(a.workers.length,1);assert.ok(!worker.terminated);assert.equal(worker.sent.length,2);
    assert.equal(a.requests.length,1);assert.equal(cellRows(a)[0].querySelector('.ocl-code'),editor);assert.ok(isDirty(a));
  }
  worker.emit({type:'result',id:run.id});await flush();a.action('save');
  assert.equal(JSON.parse(a.requests[1].options.body).cells[0].code,'print(42)');a.action('stop');
});
test('in-flight save preserves subsequent edits for autosave',async()=>{
  const a=await loaded(); edit(a,'print(2)'); a.action('save'); edit(a,'print(3)');
  a.respond(1,{updatedAt:'now',revision:2}); await flush();
  assert.equal(isDirty(a),true); assert.match(a.field('status').textContent,/추가 변경/);
  a.timers[0](); assert.equal(a.requests.length,3);
  assert.equal(JSON.parse(a.requests[2].options.body).cells[0].code,'print(3)');
  a.respond(2,{updatedAt:'later',revision:3}); await flush(); assert.equal(isDirty(a),false);
});
test('failed save keeps content and retries on next timer',async()=>{
  const a=await loaded(); edit(a,'unsaved'); a.action('save'); a.respond(1,{message:'DB unavailable'},false,500); await flush();
  assert.equal(isDirty(a),true); assert.equal(a.field('status').textContent,'DB unavailable');
  a.timers[0](); assert.equal(JSON.parse(a.requests[2].options.body).cells[0].code,'unsaved');
});
test('failed initial HTTP read never enables destructive save',async()=>{
  const a=app(); a.respond(0,{message:'Forbidden'},false,403); await flush(); a.action('save'); a.timers[0]();
  assert.equal(a.requests.length,1); assert.equal(a.field('cells').children.length,0);
  assert.equal(a.root.querySelector('[data-action="save"]').disabled,true);
});
test('malformed initial response never becomes a new notebook',async()=>{
  const a=app(); a.respond(0,{}); await flush(); a.action('save'); assert.equal(a.requests.length,1);
});
test('saving is blocked while initial load is pending',async()=>{
  const a=app(); a.action('save'); assert.equal(a.requests.length,1);
});
test('initial network failure protects existing notebook',async()=>{
  const a=app(); a.requests[0].reject(new Error('offline')); await flush(); a.action('save');
  assert.equal(a.requests.length,1); assert.equal(a.field('cells').children.length,0);
});
test('first notebook supports normal edit and save',async()=>{
  const a=app(); a.respond(0,{cells:[],updatedAt:null,revision:0}); await flush(); edit(a,'print("안녕")'); a.action('save');
  assert.equal(JSON.parse(a.requests[1].options.body).cells[0].code,'print("안녕")');
  a.respond(1,{updatedAt:'now',revision:1}); await flush(); assert.equal(isDirty(a),false);
});
test('untrusted API error is rendered as text',async()=>{
  const a=await loaded(); const form=a.field('search-form'); form.querySelector('[data-field="search-input"]').value='data';
  form.fire('submit',{preventDefault(){}}); const message='<img src=x onerror=alert(1)>';
  a.respond(1,{message},false,502); await flush();
  assert.equal(a.field('search-results').textContent,message); assert.equal(a.field('search-results').innerHTML,'');
});

test('malformed successful save response never clears unsaved changes',async()=>{
  const a=await loaded(); edit(a,'not confirmed'); a.action('save'); a.respond(1,null); await flush();
  assert.equal(isDirty(a),true); assert.match(a.field('status').textContent,/저장 결과/);
});

test('conflict keeps local edits and pauses automatic retries',async()=>{
  const a=await loaded(); edit(a,'local copy'); a.action('save');
  assert.equal(JSON.parse(a.requests[1].options.body).revision,1);
  a.respond(1,{message:'conflict'},false,409); await flush(); a.timers[0](); a.action('save');
  assert.equal(a.requests.length,2); assert.equal(isDirty(a),true);
  assert.equal(a.field('cells').querySelector('.ocl-code').value,'local copy');
});

async function waitingForInput() {
  const a=await loaded(); edit(a,'input()'); a.field('cells').querySelector('.ocl-btn-run').fire('click'); await flush();
  const worker=a.workers[0], id=worker.sent[1].id;
  worker.emit({type:'input-request',id});
  return {a,worker,id};
}
test('adding and deleting other cells preserves pending stdin control',async()=>{
  const {a,worker,id}=await waitingForInput();
  const form=a.field('cells').querySelector('.ocl-input-request'); assert.ok(form);
  a.action('add-cell');
  assert.equal(a.field('cells').querySelector('.ocl-input-request'),form);
  a.field('cells').querySelectorAll('[data-cell-id]')[1].querySelector('.ocl-btn-danger').fire('click');
  assert.equal(a.field('cells').querySelector('.ocl-input-request'),form);
  form.querySelector('input').value='still available'; form.fire('submit',{preventDefault(){}});
  assert.equal(Atomics.load(new Int32Array(worker.sent[0].syncBuffer),0),1);
  worker.emit({type:'result',id}); await flush(); a.action('stop');
});
test('deleting a cell awaiting stdin sends EOF so queued work can proceed',async()=>{
  const {a,worker,id}=await waitingForInput();
  a.field('cells').querySelector('.ocl-btn-danger').fire('click');
  assert.equal(Atomics.load(new Int32Array(worker.sent[0].syncBuffer),0),2);
  assert.equal(a.field('cells').querySelector('.ocl-input-request'),null);
  worker.emit({type:'result',id,error:'EOFError'}); await flush(); a.action('stop');
});

test('dataset import generates read_csv using the acknowledged isolated file path',async()=>{
 const a=await loaded();a.field('datasets-panel').hidden=true;a.action('toggle-datasets');
 a.respond(1,[{id:7,label:'sample',source:'upload'}]);await flush();
 a.field('recommended-list').children[0].children[1].fire('click');
 a.respond(2,{fileName:'pandas.py',content:'column\n1\n'});await flush();
 const worker=a.workers[0]; assert.equal(worker.sent[1].type,'writeFile');
 worker.emit({type:'ack',id:worker.sent[1].id,filePath:'/home/pyodide/ocl-datasets/pandas.py'});await flush();
 assert.equal(worker.sent[2].type,'run');
 assert.ok(worker.sent[2].code.includes('pd.read_csv("/home/pyodide/ocl-datasets/pandas.py")'));
 worker.emit({type:'result',id:worker.sent[2].id});await flush();a.action('stop');
});

test('a superseded run cannot remove the newest running indicator or append stale output',async()=>{
 const a=await loaded();edit(a,'old = input()');
 const row=cellRows(a)[0];row.querySelector('.ocl-btn-run').fire('click');await flush();
 const previous=a.workers[0],oldId=previous.sent[1].id;
 edit(a,'print("latest")');row.querySelector('.ocl-btn-run').fire('click');await flush();
 const current=a.workers.at(-1),currentId=current.sent[1].id;
 assert.notEqual(current,previous);assert.equal(previous.terminated,true);
 previous.emit({type:'stream',id:oldId,text:'STALE'});previous.emit({type:'result',id:oldId,error:'old failure'});await flush();
 assert.ok(row.querySelector('.ocl-output-running'),'the latest run keeps its own indicator');
 assert.equal(row.querySelector('.ocl-output-error'),null);assert.equal(row.querySelector('.ocl-output-text'),null);
 current.emit({type:'stream',id:currentId,text:'latest\n'});current.emit({type:'result',id:currentId});await flush();
 assert.equal(row.querySelector('.ocl-output-running'),null);assert.equal(row.querySelector('.ocl-output-text').textContent,'latest\n');a.action('stop');
});


function cellRows(a) { return a.field('cells').querySelectorAll('[data-cell-id]'); }
function insertControls(a) { return [...a.field('cells').querySelectorAll('.ocl-btn-insert'), a.root.querySelector('[data-action="add-cell"]')]; }
function setCode(row,code) { const textarea=row.querySelector('.ocl-code'); textarea.value=code; textarea.fire('input'); }
function assertInsertionLayout(a) {
  const rows=cellRows(a), children=a.field('cells').children;
  assert.equal(children.length,rows.length*2);
  children.forEach((child,index)=>assert.ok(child.classList.contains(index%2?'ocl-cell':'ocl-cell-insert')));
  assert.equal(insertControls(a).length,rows.length+1);
}

test('inline insertion saves first, middle and last cells in the displayed order',async()=>{
  const a=app();
  a.respond(0,{revision:7,cells:[
    {id:'first',code:'original first',outputs:[{type:'stream',text:'saved output'}]},
    {id:'last',code:'original last',outputs:[]},
  ]}); await flush();
  const originals=cellRows(a), savedOutput=originals[0].querySelector('.ocl-output-text');
  insertControls(a)[0].fire('click'); setCode(cellRows(a)[0],'inserted first');
  insertControls(a)[2].fire('click'); setCode(cellRows(a)[2],'inserted middle');
  insertControls(a).at(-1).fire('click'); setCode(cellRows(a).at(-1),'inserted last');
  assertInsertionLayout(a);
  assert.equal(cellRows(a)[1],originals[0]); assert.equal(cellRows(a)[3],originals[1]);
  assert.equal(originals[0].querySelector('.ocl-output-text'),savedOutput);
  a.action('save');
  const payload=JSON.parse(a.requests[1].options.body);
  assert.equal(payload.revision,7);
  assert.deepEqual(payload.cells.map(cell=>cell.code),['inserted first','original first','inserted middle','original last','inserted last']);
  assert.equal(payload.cells[1].id,'first'); assert.equal(payload.cells[3].id,'last');
  assert.deepEqual(payload.cells[1].outputs,[{type:'stream',text:'saved output'}]);
  assert.equal(new Set(payload.cells.map(cell=>cell.id)).size,5);
});

test('a cell inserted during an in-flight save remains dirty and reaches autosave',async()=>{
  const a=await loaded(); a.action('save');
  insertControls(a)[0].fire('click'); setCode(cellRows(a)[0],'inserted while saving');
  assert.equal(JSON.parse(a.requests[1].options.body).cells.length,1);
  a.respond(1,{updatedAt:'first response',revision:2}); await flush();
  assert.equal(isDirty(a),true); assert.match(a.field('status').textContent,/추가 변경/);
  a.timers[0]();
  const payload=JSON.parse(a.requests[2].options.body);
  assert.equal(payload.revision,2);
  assert.deepEqual(payload.cells.map(cell=>cell.code),['inserted while saving','print(1)']);
  a.respond(2,{updatedAt:'second response',revision:3}); await flush();
  assert.equal(isDirty(a),false);
});

test('inserting around active stdin preserves its form, typed input and later output',async()=>{
  const {a,worker,id}=await waitingForInput();
  const runningCell=cellRows(a)[0], form=runningCell.querySelector('.ocl-input-request');
  const input=form.querySelector('input'); input.value='작성 중인 입력';
  insertControls(a)[0].fire('click'); insertControls(a).at(-1).fire('click');
  assert.equal(cellRows(a)[1],runningCell);
  assert.equal(runningCell.querySelector('.ocl-input-request'),form);
  assert.equal(form.querySelector('input'),input); assert.equal(input.value,'작성 중인 입력');
  cellRows(a)[0].querySelector('.ocl-btn-danger').fire('click');
  assert.equal(runningCell.querySelector('.ocl-input-request'),form);
  form.fire('submit',{preventDefault(){}});
  assert.equal(Atomics.load(new Int32Array(worker.sent[0].syncBuffer),0),1);
  worker.emit({type:'stream',id,text:'input received'});
  worker.emit({type:'result',id}); await flush();
  assert.ok(runningCell.querySelectorAll('.ocl-output-text').some(node=>node.textContent==='input received'));
  assert.equal(runningCell.querySelector('.ocl-input-request'),null);
  a.action('stop');
});

test('deleting a middle cell keeps one working insertion control per remaining gap',async()=>{
  const a=app();
  a.respond(0,{revision:1,cells:['first','middle','last'].map(id=>({id,code:id,outputs:[]}))}); await flush();
  const first=cellRows(a)[0], last=cellRows(a)[2];
  cellRows(a)[1].querySelector('.ocl-btn-danger').fire('click');
  assertInsertionLayout(a);
  insertControls(a)[1].fire('click'); setCode(cellRows(a)[1],'replacement');
  assertInsertionLayout(a);
  assert.equal(cellRows(a)[0],first); assert.equal(cellRows(a)[2],last);
  a.action('save');
  assert.deepEqual(JSON.parse(a.requests[1].options.body).cells.map(cell=>cell.code),['first','replacement','last']);
});

test('the remaining insertion control restores an empty notebook and focuses the new editor',async()=>{
  const a=await loaded(); cellRows(a)[0].querySelector('.ocl-btn-danger').fire('click');
  assert.equal(cellRows(a).length,0); assertInsertionLayout(a);
  const button=insertControls(a)[0];
  assert.equal(button.type,'button'); assert.equal(button.getAttribute('aria-label'),'여기에 코드 셀 추가');
  button.fire('click');
  assertInsertionLayout(a);
  const row=cellRows(a)[0], textarea=row.querySelector('.ocl-code');
  assert.equal(a.document.activeElement,textarea);
  assert.equal(textarea.focusOptions.preventScroll,true);
  assert.equal(row.scrollOptions.block,'nearest');
  assert.equal(textarea.getAttribute('aria-label'),'Python 코드');
  setCode(row,'print("다시 시작")'); a.action('save');
  assert.deepEqual(JSON.parse(a.requests[1].options.body).cells.map(cell=>cell.code),['print("다시 시작")']);
});


async function importRecommended(a, result, ok=true, status=200) {
 a.field('datasets-panel').hidden=true;a.action('toggle-datasets');
 a.respond(1,[{id:7,label:'자료',source:'upload'}]);await flush();
 a.field('recommended-list').children[0].children[1].fire('click');
 a.respond(2,result,ok,status);await flush();
}

test('JSONL and NDJSON imports use the acknowledged path with lines=True and run the preview',async()=>{
 for(const result of [
  {fileName:'records.csv',format:'jsonl'},
  {fileName:'nested/records.jsonl'},
  {fileName:'records.NDJSON'},
  {fileName:'records.JSONL',format:'jsonl'},
  {fileName:'safe-"quoted"-records.jsonl',format:'jsonl'},
 ]) {
  const a=await loaded();const content='{"이름":"한글", "value":1}\n{"이름":"둘", "value":2}\n';
  await importRecommended(a,{...result,content});const worker=a.workers[0];
  assert.equal(worker.sent[1].type,'writeFile');
  assert.equal(new TextDecoder().decode(worker.sent[1].bytes),content);
  const actualPath='/home/pyodide/ocl-datasets/'+worker.sent[1].fileName;
  worker.emit({type:'ack',id:worker.sent[1].id,filePath:actualPath});await flush();
  assert.equal(worker.sent[2].type,'run');
  assert.equal(worker.sent[2].code,'import pandas as pd\n\ndf = pd.read_json('+JSON.stringify(actualPath)+', lines=True)\nprint(df.head())');
  worker.emit({type:'result',id:worker.sent[2].id});await flush();a.action('stop');
 }
});

test('the server format takes precedence over a filename extension',async()=>{
 const a=await loaded();await importRecommended(a,{fileName:'records.jsonl',content:'x\n1\n',format:'csv'});
 const worker=a.workers[0];const filePath='/home/pyodide/ocl-datasets/records.jsonl';
 worker.emit({type:'ack',id:worker.sent[1].id,filePath});await flush();
 assert.ok(worker.sent[2].code.includes('pd.read_csv('+JSON.stringify(filePath)+')'));
 worker.emit({type:'result',id:worker.sent[2].id});await flush();a.action('stop');
});

test('importing a JSONL preview preserves existing code, notes, and literal output DOM',async()=>{
 const a=app();a.respond(0,{revision:1,cells:[
  {id:'c1',type:'code',code:'print("keep")',outputs:[{type:'stream',text:'<script>literal output</script>'}]},
  {id:'n1',type:'text',code:'내 기록',outputs:[]}
 ]});await flush();
 const originalCode=cellRows(a)[0].querySelector('.ocl-code');
 const originalOutput=cellRows(a)[0].querySelector('.ocl-output');
 const originalNote=cellRows(a)[1].querySelector('.ocl-text');
 await importRecommended(a,{fileName:'records.jsonl',format:'jsonl',content:'{"n":1}\n'});
 const worker=a.workers[0];worker.emit({type:'ack',id:worker.sent[1].id,filePath:'/home/pyodide/ocl-datasets/records.jsonl'});await flush();
 assert.equal(cellRows(a)[0].querySelector('.ocl-code'),originalCode);
 assert.equal(originalCode.value,'print("keep")');assert.equal(cellRows(a)[0].querySelector('.ocl-output'),originalOutput);
 assert.equal(cellRows(a)[1].querySelector('.ocl-text'),originalNote);assert.equal(originalNote.value,'내 기록');
 assert.equal(cellRows(a).length,3);worker.emit({type:'result',id:worker.sent[2].id});await flush();a.action('stop');
});

test('unsupported and malformed import responses never create a file or code cell',async()=>{
 for(const result of [null,{fileName:'data.csv',content:null},{fileName:'data.zip',content:'binary',format:'zip'}]) {
  const a=await loaded();await importRecommended(a,result);
  assert.equal(a.workers.length,0);assert.equal(cellRows(a).length,1);
  assert.equal(cellRows(a)[0].querySelector('.ocl-code').value,'print(1)');
  assert.match(a.field('status').textContent,/형식/);
 }
});

test('an ambiguous ZIP error remains literal and leaves the notebook unchanged',async()=>{
 const a=await loaded();const error='ZIP에 파일이 여러 개입니다. <img src=x onerror=alert(1)> 원하는 파일을 따로 업로드해 주세요.';
 await importRecommended(a,{message:error},false,422);
 assert.equal(a.field('status').textContent,error);assert.equal(a.field('status').innerHTML,'');
 assert.equal(a.workers.length,0);assert.equal(cellRows(a).length,1);
});

test('Kaggle file selection enables JSONL NDJSON and ZIP while disabling unsupported entries',async()=>{
 const a=await loaded();const form=a.field('search-form');form.querySelector('[data-field="search-input"]').value='records';
 form.fire('submit',{preventDefault(){}});a.respond(1,[{ref:'owner/slug',title:'Records'}]);await flush();
 a.field('search-results').children[0].children[1].fire('click');
 a.respond(2,[{name:'readme.md'},{name:'records.JSONL'},{name:'records.ndjson'},{name:'records.zip'}]);await flush();
 const rows=a.field('files-list').children;assert.equal(rows[0].children[1].disabled,true);
 rows[0].children[1].fire('click');assert.equal(a.requests.length,3);
 assert.equal(rows[1].children[1].disabled,false);assert.equal(rows[2].children[1].disabled,false);
 assert.equal(rows[3].children[1].textContent,'ZIP 가져오기');rows[3].children[1].fire('click');
 assert.equal(JSON.parse(a.requests[3].options.body).file,'records.zip');
 a.respond(3,{message:'여러 파일은 하나를 골라 주세요.'},false,422);await flush();
 assert.equal(a.field('status').textContent,'여러 파일은 하나를 골라 주세요.');
});

test('debugging shows the paused line and variables, marks changes and locks the cell',async()=>{
 const a=await loaded();edit(a,'x = 1\nx = 2\nprint(x)');
 const row=cellRows(a)[0];row.querySelector('.ocl-btn-debug').fire('click');await flush();
 const worker=a.workers[0],id=worker.sent[1].id;assert.equal(worker.sent[1].type,'debug');
 assert.ok(row.querySelector('.ocl-debug-panel'));assert.equal(row.querySelector('.ocl-code').readOnly,true);
 worker.emit({type:'debug-pause',id,snapshot:{line:2,function:'<module>',stack:[{function:'<module>',line:2}],locals:null,globals:[{name:'x',type:'int',value:'1'}]}});
 assert.match(row.querySelector('.ocl-debug-where').textContent,/2번째 줄/);
 assert.equal(row.querySelector('.ocl-debug-code').textContent,'2 │ x = 2');
 assert.equal(row.querySelector('.ocl-debug-value').textContent,'1');
 assert.equal(row.querySelector('.ocl-debug-changed'),null,'first pause has nothing to compare');
 row.querySelector('.ocl-debug-over').fire('click');
 const sync=new Int32Array(worker.sent[0].syncBuffer);assert.equal(Atomics.load(sync,0),1);
 assert.equal(JSON.parse(new TextDecoder().decode(new Uint8Array(sync.buffer,8,Atomics.load(sync,1)).slice())).action,'over');
 assert.equal(row.querySelector('.ocl-debug-over').disabled,true);
 worker.emit({type:'debug-pause',id,snapshot:{line:3,function:'<module>',stack:[],locals:null,globals:[{name:'x',type:'int',value:'<b>2</b>'}]}});
 assert.equal(row.querySelector('.ocl-debug-value').textContent,'<b>2</b>');
 assert.ok(row.querySelector('.ocl-debug-changed'));
 worker.emit({type:'stream',id,text:'2\n'});worker.emit({type:'result',id});await flush();
 assert.ok(row.querySelector('.ocl-debug-panel'),'the step history stays open for review');
 assert.equal(row.querySelector('.ocl-code').readOnly,false);assert.equal(row.querySelector('.ocl-debug-over').hidden,true);
 assert.equal(row.querySelector('.ocl-output-text').textContent,'2\n');
 row.querySelector('.ocl-debug-stop').fire('click');assert.equal(row.querySelector('.ocl-debug-panel'),null);a.action('stop');
});
test('step history moves back and forth, keeps the end snapshot and closes on edit',async()=>{
 const a=await loaded();edit(a,'a = 1\nb = a / 0');
 const row=cellRows(a)[0];row.querySelector('.ocl-btn-debug').fire('click');await flush();
 const worker=a.workers[0],id=worker.sent[1].id;assert.deepEqual([...worker.sent[1].breakpoints],[]);
 worker.emit({type:'debug-pause',id,snapshot:{line:1,function:'<module>',stack:[],locals:null,globals:[]}});
 assert.equal(row.querySelector('.ocl-debug-nav').hidden,true,'one step needs no navigation');
 row.querySelector('.ocl-debug-over').fire('click');
 const sync=new Int32Array(worker.sent[0].syncBuffer);
 assert.deepEqual(JSON.parse(new TextDecoder().decode(new Uint8Array(sync.buffer,8,Atomics.load(sync,1)).slice())),{action:'over',breakpoints:[]});
 worker.emit({type:'debug-pause',id,snapshot:{line:2,function:'<module>',stack:[],locals:null,globals:[{name:'a',type:'int',value:'1'}]}});
 assert.equal(row.querySelector('.ocl-debug-counter').textContent,'단계 2 / 2');
 row.querySelector('.ocl-debug-prev').fire('click');
 assert.equal(row.querySelector('.ocl-debug-counter').textContent,'단계 1 / 2');assert.match(row.querySelector('.ocl-debug-where').textContent,/지난 단계/);
 assert.equal(row.querySelector('.ocl-debug-empty').textContent,'아직 변수가 없습니다.');
 assert.equal(row.querySelector('.ocl-debug-over').disabled,false,'execution can resume while viewing history');
 row.querySelector('.ocl-debug-latest').fire('click');assert.equal(row.querySelector('.ocl-debug-counter').textContent,'단계 2 / 2');
 Atomics.store(sync,0,0);row.querySelector('.ocl-debug-continue').fire('click');assert.equal(Atomics.load(sync,0),1);
 worker.emit({type:'result',id,error:'ZeroDivisionError',debugEnd:{event:'exception',line:2,function:'<module>',stack:[{function:'<module>',line:2}],locals:null,globals:[{name:'a',type:'int',value:'1'}]}});await flush();
 assert.equal(row.querySelector('.ocl-debug-counter').textContent,'단계 3 / 3');
 assert.match(row.querySelector('.ocl-debug-where').textContent,/2번째 줄에서 오류/);
 assert.equal(row.querySelector('.ocl-debug-stop').hidden,false);assert.equal(row.querySelector('.ocl-debug-close'),null);
 row.querySelector('.ocl-debug-prev').fire('click');assert.equal(row.querySelector('.ocl-debug-counter').textContent,'단계 2 / 3');
 edit(a,'a = 1\nb = a / 1');assert.equal(row.querySelector('.ocl-debug-panel'),null,'editing closes the outdated history');
 a.action('stop');
});
test('a debug run that never pauses leaves no panel behind',async()=>{
 const a=await loaded();const row=cellRows(a)[0];row.querySelector('.ocl-btn-debug').fire('click');await flush();
 const worker=a.workers[0];worker.emit({type:'result',id:worker.sent[1].id,error:'SyntaxError'});await flush();
 assert.equal(row.querySelector('.ocl-debug-panel'),null);assert.equal(row.querySelector('.ocl-code').readOnly,false);a.action('stop');
});
test('stopping a paused debug session removes the panel and unlocks the cell',async()=>{
 const a=await loaded();const row=cellRows(a)[0];row.querySelector('.ocl-btn-debug').fire('click');await flush();
 const worker=a.workers[0];worker.emit({type:'debug-pause',id:worker.sent[1].id,snapshot:{line:1,globals:[]}});
 row.querySelector('.ocl-debug-stop').fire('click');await flush();
 assert.equal(worker.terminated,true);assert.equal(row.querySelector('.ocl-debug-panel'),null);
 assert.equal(row.querySelector('.ocl-code').readOnly,false);
 row.querySelector('.ocl-btn-debug').fire('click');await flush();assert.equal(a.workers.length,2,'a new session can start');a.action('stop');
});

async function finishedDebugReview(a,error) {
 const row=cellRows(a)[0];row.querySelector('.ocl-btn-debug').fire('click');await flush();
 const worker=a.workers[0],id=worker.sent[1].id;
 worker.emit({type:'debug-pause',id,snapshot:{line:1,globals:[]}});
 row.querySelector('.ocl-debug-continue').fire('click');
 worker.emit({type:'stream',id,text:'retained output\n'});
 worker.emit({type:'result',id,error,debugEnd:{
  event:error?'exception':'finished',line:error?2:null,function:'<module>',stack:[],locals:null,
  globals:[{name:'value',type:'int',value:'7'}]
 }});await flush();
 return {row,worker,stopButton:row.querySelector('.ocl-debug-stop')};
}

test('stop closes a finished or failed debug review without rerunning, clearing outputs or terminating the Worker',async()=>{
 for(const error of [undefined,'ZeroDivisionError: division by zero']){
  const a=await loaded();edit(a,error?'value = 7\n1 / 0':'value = 7\nprint(value)');
  const {row,worker,stopButton}=await finishedDebugReview(a,error);
  const textarea=row.querySelector('.ocl-code'),output=row.querySelector('.ocl-output-text');
  const errorOutput=row.querySelector('.ocl-output-error'),sentCount=worker.sent.length;
  assert.equal(stopButton.hidden,false);assert.equal(stopButton.disabled,false);
  assert.equal(stopButton.textContent,'디버깅 중단');
  assert.equal(row.querySelector('.ocl-debug-close'),null);
  stopButton.fire('click');await flush();
  assert.equal(row.querySelector('.ocl-debug-panel'),null);
  assert.equal(row.querySelector('.ocl-code'),textarea);assert.equal(textarea.readOnly,false);
  assert.equal(row.querySelector('.ocl-output-text'),output);assert.equal(output.textContent,'retained output\n');
  assert.equal(row.querySelector('.ocl-output-error'),errorOutput);
  if(error){assert.equal(errorOutput.textContent,error);}
  assert.notEqual(worker.terminated,true);assert.equal(a.workers.length,1);
  assert.equal(worker.sent.length,sentCount,'closing the review submits no new execution');
  a.action('save');
  const saved=JSON.parse(a.requests[1].options.body).cells[0];
  assert.equal(saved.code,textarea.value);
  assert.deepEqual(saved.outputs,[{type:'stream',text:'retained output\n'},...(error?[{type:'error',text:error}]:[])]);
  a.respond(1,{updatedAt:'saved',revision:2});await flush();a.action('stop');
 }
});

test('closing a finished review preserves another cell input and its Run All successor',async()=>{
 const a=await loaded();edit(a,'value = 7');
 const {row,worker,stopButton}=await finishedDebugReview(a);
 insertControls(a)[0].fire('click');const inputRow=cellRows(a)[0];setCode(inputRow,'answer = input()');
 insertControls(a)[1].fire('click');const queuedRow=cellRows(a)[1];setCode(queuedRow,'print(answer)');
 a.action('run-all');await flush();
 const inputJob=worker.sent[2];worker.emit({type:'input-request',id:inputJob.id});
 const form=inputRow.querySelector('.ocl-input-request'),input=form.querySelector('input');
 input.value='작성 중인 입력';
 assert.equal(worker.sent.length,3,'Run All successor waits for the active input cell');
 stopButton.fire('click');await flush();
 assert.equal(row.querySelector('.ocl-debug-panel'),null);assert.notEqual(worker.terminated,true);
 assert.equal(inputRow.querySelector('.ocl-input-request'),form);
 assert.equal(form.querySelector('input'),input);assert.equal(input.value,'작성 중인 입력');
 assert.equal(a.document.activeElement,input);
 form.fire('submit',{preventDefault(){}});
 const sync=new Int32Array(worker.sent[0].syncBuffer);
 assert.equal(Atomics.load(sync,0),1);
 assert.equal(new TextDecoder().decode(new Uint8Array(sync.buffer,8,Atomics.load(sync,1))),'작성 중인 입력');
 worker.emit({type:'stream',id:inputJob.id,text:'input accepted\n'});
 worker.emit({type:'result',id:inputJob.id});await flush();
 assert.equal(worker.sent[3].code,'print(answer)');assert.equal(a.workers.length,1);
 worker.emit({type:'stream',id:worker.sent[3].id,text:'queued output\n'});
 worker.emit({type:'result',id:worker.sent[3].id});await flush();
 assert.equal(queuedRow.querySelector('.ocl-output-text').textContent,'queued output\n');
 assert.ok(inputRow.querySelectorAll('.ocl-output-text').some(node=>node.textContent==='input accepted\n'));
 assert.equal(worker.sent[4].code,'value = 7');worker.emit({type:'result',id:worker.sent[4].id});await flush();
 a.action('stop');
});

test('a closed review stop callback cannot stop or unlock a new debug session',async()=>{
 const a=await loaded();const {row,worker,stopButton}=await finishedDebugReview(a);
 stopButton.fire('click');
 row.querySelector('.ocl-btn-debug').fire('click');await flush();
 const nextJob=worker.sent[2];assert.equal(nextJob.type,'debug');
 worker.emit({type:'debug-pause',id:nextJob.id,snapshot:{line:1,globals:[]}});
 const panel=row.querySelector('.ocl-debug-panel');
 stopButton.fire('click');await flush();
 assert.equal(row.querySelector('.ocl-debug-panel'),panel);
 assert.equal(row.querySelector('.ocl-code').readOnly,true);
 assert.notEqual(worker.terminated,true);assert.equal(a.workers.length,1);
 const sync=new Int32Array(worker.sent[0].syncBuffer);Atomics.store(sync,0,0);
 row.querySelector('.ocl-debug-over').fire('click');
 assert.equal(Atomics.load(sync,0),1,'the new pause still accepts its own resume command');
 row.querySelector('.ocl-debug-stop').fire('click');await flush();
 assert.equal(worker.terminated,true,'a resumed, still-live debug run retains force-stop behavior');
 assert.equal(row.querySelector('.ocl-debug-panel'),null);
 assert.equal(row.querySelector('.ocl-code').readOnly,false);
});


async function notebookWith(codes,options={}) {
 const a=app(options);a.respond(0,{revision:1,cells:codes.map((code,index)=>({id:'cell'+index,type:'code',code,outputs:[]}))});await flush();return a;
}
function saveBody(a) { a.action('save');return JSON.parse(a.requests.at(-1).options.body); }
function clearOutput(row) { const button=row.querySelector('.ocl-btn-clear-output');assert.ok(button);button.fire('click'); }
async function beginImport(a) {
 a.field('datasets-panel').hidden=true;a.action('toggle-datasets');
 const listIndex=a.requests.length-1;a.respond(listIndex,[{id:7,label:'자료',source:'upload'}]);await flush();
 a.field('recommended-list').children[0].children[1].fire('click');return a.requests.length-1;
}

test('rapid reruns during initialization execute only the last code snapshot',async()=>{
 const a=await notebookWith(['print("first")'],{autoReady:false}),row=cellRows(a)[0];
 row.querySelector('.ocl-btn-run').fire('click');
 setCode(row,'print("second")');row.querySelector('.ocl-btn-run').fire('click');
 setCode(row,'print("last")');row.querySelector('.ocl-btn-run').fire('click');
 assert.equal(a.workers.length,3);
 for(const old of a.workers.slice(0,-1)){assert.equal(old.terminated,true);old.emit({type:'ready'});}
 const latest=a.workers.at(-1);latest.emit({type:'ready'});await flush();
 assert.equal(latest.sent[1].code,'print("last")');
 assert.ok(a.workers.slice(0,-1).every(worker=>worker.sent.length===1),'superseded initialization never sends Python');
 latest.emit({type:'result',id:latest.sent[1].id});await flush();
 assert.equal(latest.sent.length,2,'no duplicate runs are queued');a.action('stop');
});

test('rerunning the same input cell discards the old form and accepts exactly one latest input',async()=>{
 const {a,worker:previous,id}=await waitingForInput();const row=cellRows(a)[0];
 const oldForm=row.querySelector('.ocl-input-request');oldForm.querySelector('input').value='old answer';
 setCode(row,'latest = input("new")');row.querySelector('.ocl-btn-run').fire('click');await flush();
 assert.equal(previous.terminated,true);assert.equal(row.querySelector('.ocl-input-request'),null);
 const latest=a.workers.at(-1),job=latest.sent[1];latest.emit({type:'input-request',id:job.id});
 const currentForm=row.querySelector('.ocl-input-request');assert.notEqual(currentForm,oldForm);
 oldForm.fire('submit',{preventDefault(){}});await flush();
 assert.equal(row.querySelector('.ocl-input-request'),currentForm);
 const sync=new Int32Array(latest.sent[0].syncBuffer);assert.equal(Atomics.load(sync,0),0);
 currentForm.querySelector('input').value='new answer';currentForm.fire('submit',{preventDefault(){}});
 assert.equal(Atomics.load(sync,0),1);
 previous.emit({type:'result',id,error:'old EOF'});latest.emit({type:'result',id:job.id});await flush();
 assert.equal(row.querySelector('.ocl-output-error'),null);assert.equal(latest.sent.length,2);
 assert.deepEqual(saveBody(a).cells[0].outputs,[{type:'input',text:'> new answer'}]);a.action('stop');
});

test('running another cell immediately replaces pending input and old submit cannot answer the new cell',async()=>{
 const a=await notebookWith(['old = input()','new = input()']);const [first,second]=cellRows(a);
 first.querySelector('.ocl-btn-run').fire('click');await flush();const old=a.workers[0];
 old.emit({type:'input-request',id:old.sent[1].id});const stale=first.querySelector('.ocl-input-request');
 second.querySelector('.ocl-btn-run').fire('click');await flush();const latest=a.workers.at(-1);
 assert.equal(old.terminated,true);assert.equal(first.querySelector('.ocl-input-request'),null);
 assert.equal(latest.sent[1].code,'new = input()');latest.emit({type:'input-request',id:latest.sent[1].id});
 const form=second.querySelector('.ocl-input-request');form.querySelector('input').value='keep this';
 stale.querySelector('input').value='not this';stale.fire('submit',{preventDefault(){}});
 assert.equal(second.querySelector('.ocl-input-request'),form);assert.equal(form.querySelector('input').value,'keep this');
 assert.equal(Atomics.load(new Int32Array(latest.sent[0].syncBuffer),0),0);
 assert.match(first.querySelector('.ocl-execution-notice').textContent,/중단|취소/);
 assert.match(second.querySelector('.ocl-execution-notice').textContent,/실행|초기화|입력/);
 form.fire('submit',{preventDefault(){}});latest.emit({type:'result',id:latest.sent[1].id});await flush();
 assert.deepEqual(saveBody(a).cells[0].outputs,[]);a.action('stop');
});

test('completed manual runs share the existing Worker and later run uses the current code',async()=>{
 const a=await notebookWith(['value = 7','print(value)']);const [first,second]=cellRows(a);
 first.querySelector('.ocl-btn-run').fire('click');await flush();const worker=a.workers[0];
 worker.emit({type:'result',id:worker.sent[1].id});await flush();
 second.querySelector('.ocl-btn-run').fire('click');await flush();
 assert.equal(a.workers.length,1);assert.notEqual(worker.terminated,true);assert.equal(worker.sent[2].code,'print(value)');
 worker.emit({type:'result',id:worker.sent[2].id});await flush();a.action('stop');
});

test('a manual cell request invalidates a Run All chain before its first microtask',async()=>{
 const a=await notebookWith(['first()','second()','latest()']);
 a.action('run-all');cellRows(a)[2].querySelector('.ocl-btn-run').fire('click');await flush();
 assert.equal(a.workers.length,1);const worker=a.workers[0];assert.equal(worker.sent[1].code,'latest()');
 worker.emit({type:'result',id:worker.sent[1].id});await flush();assert.equal(worker.sent.length,2);a.action('stop');
});

test('latest Run All replaces a running batch and a manual run cancels its remaining cells',async()=>{
 const a=await notebookWith(['first()','second()','third()']);a.action('run-all');await flush();
 const old=a.workers[0];setCode(cellRows(a)[0],'new_first()');a.action('run-all');await flush();
 const current=a.workers.at(-1);assert.equal(old.terminated,true);assert.equal(current.sent[1].code,'new_first()');
 current.emit({type:'result',id:current.sent[1].id});await flush();assert.equal(current.sent[2].code,'second()');
 cellRows(a)[0].querySelector('.ocl-btn-run').fire('click');await flush();const newest=a.workers.at(-1);
 assert.equal(current.terminated,true);assert.equal(newest.sent[1].code,'new_first()');
 current.emit({type:'result',id:current.sent[2].id});old.emit({type:'result',id:old.sent[1].id});
 newest.emit({type:'result',id:newest.sent[1].id});await flush();
 assert.equal(newest.sent.length,2,'no cancelled batch successor starts');a.action('stop');
});

test('clearing one saved output keeps code, other cells and the running Worker',async()=>{
 const a=app();a.respond(0,{revision:1,cells:[
  {id:'a',code:'value = 7',outputs:[{type:'stream',text:'old'},{type:'error',text:'error'},{type:'image',image:'AA=='}]},
  {id:'b',code:'print(value)',outputs:[{type:'stream',text:'untouched'}]}
 ]});await flush();const [first,second]=cellRows(a);
 clearOutput(first);assert.equal(first.querySelector('.ocl-output').children.length,0);
 assert.equal(first.querySelector('.ocl-code').value,'value = 7');assert.equal(second.querySelector('.ocl-output-text').textContent,'untouched');
 assert.equal(a.workers.length,0);assert.equal(isDirty(a),true);
 const payload=saveBody(a);assert.deepEqual(payload.cells[0].outputs,[]);assert.deepEqual(payload.cells[1].outputs,[{type:'stream',text:'untouched'}]);
 a.respond(a.requests.length-1,{revision:2,updatedAt:'saved'});await flush();
 first.querySelector('.ocl-btn-run').fire('click');await flush();const worker=a.workers[0];
 worker.emit({type:'stream',id:worker.sent[1].id,text:'before clear'});clearOutput(first);
 assert.notEqual(worker.terminated,true);worker.emit({type:'stream',id:worker.sent[1].id,text:'after clear'});
 worker.emit({type:'result',id:worker.sent[1].id});await flush();
 assert.equal(first.querySelector('.ocl-output-text').textContent,'after clear');
 assert.deepEqual(saveBody(a).cells[0].outputs,[{type:'stream',text:'after clear'}]);a.action('stop');
});

test('clearing inline input output preserves its node, typed value and later stored echo',async()=>{
 const a=await loaded();const row=cellRows(a)[0];setCode(row,'answer = input("name: ")');
 row.querySelector('.ocl-btn-run').fire('click');await flush();const worker=a.workers[0],id=worker.sent[1].id;
 worker.emit({type:'stream',id,text:'earlier output\nname: '});worker.emit({type:'input-request',id});
 const form=row.querySelector('.ocl-input-request'),input=form.querySelector('input');
 input.value='한글 입력';assert.equal(form.className,'ocl-input-request ocl-input-request-inline');
 clearOutput(row);assert.equal(row.querySelector('.ocl-input-request'),form);assert.equal(form.querySelector('input'),input);
 assert.equal(input.value,'한글 입력');assert.equal(a.document.activeElement,input);assert.notEqual(worker.terminated,true);
 assert.equal(row.querySelector('.ocl-output-text'),null);
 form.fire('submit',{preventDefault(){}});
 worker.emit({type:'stream',id,text:'received\n'});worker.emit({type:'result',id});await flush();
 assert.equal(row.querySelector('.ocl-input-request'),null);
 assert.deepEqual(saveBody(a).cells[0].outputs,[{type:'input',text:'> 한글 입력'},{type:'stream',text:'received\n'}]);
 a.action('stop');
});

test('clearing another cell does not remove the active input or pause state',async()=>{
 const a=await notebookWith(['input()','unused']);const [first,second]=cellRows(a);
 first.querySelector('.ocl-btn-run').fire('click');await flush();const worker=a.workers[0];
 worker.emit({type:'input-request',id:worker.sent[1].id});const form=first.querySelector('.ocl-input-request');
 form.querySelector('input').value='still waiting';clearOutput(second);
 assert.equal(first.querySelector('.ocl-input-request'),form);assert.equal(form.querySelector('input').value,'still waiting');
 assert.notEqual(worker.terminated,true);a.action('stop');
});

test('a late dataset HTTP response or error cannot create a preview after a newer manual run',async()=>{
 for(const fail of [false,true]){
  const a=await loaded();const request=await beginImport(a);const row=cellRows(a)[0];
 row.querySelector('.ocl-btn-run').fire('click');await flush();const worker=a.workers[0],notice=a.field('status').textContent;
 if(fail)a.respond(request,{message:'STALE_IMPORT_ERROR'},false,502);
 else a.respond(request,{fileName:'late.csv',format:'csv',content:'x\n1\n'});
 await flush();assert.equal(cellRows(a).length,1);assert.equal(worker.sent.length,2);
 assert.equal(a.field('status').textContent,notice);assert.notEqual(worker.terminated,true);
 worker.emit({type:'result',id:worker.sent[1].id});await flush();a.action('stop');
 }
});

test('a superseded dataset write acknowledgement cannot steal execution or add a cell',async()=>{
 const a=await loaded();await importRecommended(a,{fileName:'late.csv',format:'csv',content:'x\n1\n'});
 const old=a.workers[0],write=old.sent[1];assert.equal(write.type,'writeFile');
 cellRows(a)[0].querySelector('.ocl-btn-run').fire('click');await flush();const current=a.workers.at(-1);
 old.emit({type:'ack',id:write.id,filePath:'/home/pyodide/ocl-datasets/late.csv'});await flush();
 assert.equal(old.terminated,true);assert.equal(cellRows(a).length,1);assert.equal(current.sent[1].code,'print(1)');
 assert.equal(current.sent.length,2);assert.notEqual(current.terminated,true);
 current.emit({type:'result',id:current.sent[1].id});await flush();a.action('stop');
});

test('automatic dataset preview keeps the acknowledged file when another batch cell is queued',async()=>{
 const a=await notebookWith(['first()','second()']);a.action('run-all');await flush();const worker=a.workers[0];
 const request=await beginImport(a);a.respond(request,{fileName:'ok.csv',format:'csv',content:'x\n1\n'});await flush();
 worker.emit({type:'result',id:worker.sent[1].id});await flush();
 const write=worker.sent.find(job=>job.type==='writeFile');assert.ok(write);
 worker.emit({type:'ack',id:write.id,filePath:'/home/pyodide/ocl-datasets/ok.csv'});await flush();
 assert.notEqual(worker.terminated,true);assert.equal(a.workers.length,1);
 const second=worker.sent.find(job=>job.code==='second()');assert.ok(second);
 worker.emit({type:'result',id:second.id});await flush();
 const preview=worker.sent.find(job=>job.code?.includes('pd.read_csv'));assert.ok(preview);
 assert.ok(preview.code.includes('/home/pyodide/ocl-datasets/ok.csv'));
 worker.emit({type:'result',id:preview.id});await flush();assert.equal(a.workers.length,1);a.action('stop');
});

// ---- 1.5.0 project notebook (format 3) ----------------------------------
const projectConfig={restUrl:'/api',nonce:'test-only',notebookPath:'/my-projects/p1',formatVersion:3,chat:false};
async function projectLoaded(revision=0) {
  const a=app({config:projectConfig});
  assert.equal(a.requests[0].url,'/api/my-projects/p1');
  a.respond(0,{formatVersion:3,revision,cells:[
    {id:'guide',type:'text',role:'guide',locked:true,code:'# 안내',outputs:[]},
    {id:'work',type:'code',role:'work',locked:false,code:'x = 1',outputs:[]},
    {id:'check',type:'code',role:'check',locked:true,code:'assert x == 1',outputs:[]},
  ]}); await flush(); return a;
}
test('project notebook keeps locked cells read-only and undeletable',async()=>{
  const a=await projectLoaded(); const rows=cellRows(a);
  assert.equal(rows[0].querySelector('.ocl-text').hidden,true,'locked explanation shows only the rendered text');
  assert.ok(rows[0].querySelector('.ocl-locked-text'));
  assert.equal(rows[0].querySelector('.ocl-btn-danger'),null); assert.equal(rows[2].querySelector('.ocl-btn-danger'),null);
  assert.ok(rows[1].querySelector('.ocl-btn-danger'),'learner cells stay deletable');
  const locked=rows[2].querySelector('.ocl-code'); assert.equal(locked.readOnly,true);
  locked.value='pass'; locked.fire('input'); assert.equal(locked.value,'assert x == 1','typing into a locked cell is reverted');
  assert.match(rows[2].querySelector('.ocl-role-badge').textContent,/점검/);
});
test('project saves send format 3, roles, locks and page extras',async()=>{
  const a=await projectLoaded(4); a.root.oclLabExtras={payload:()=>({checklist:{k1:true}})};
  a.action('add-cell'); a.action('save'); const body=JSON.parse(a.requests[1].options.body);
  assert.equal(a.requests[1].url,'/api/my-projects/p1'); assert.equal(body.formatVersion,3); assert.equal(body.revision,4);
  assert.deepEqual(body.checklist,{k1:true});
  assert.deepEqual(body.cells.map(c=>[c.id.length>0,c.role,c.locked]).slice(0,3),[[true,'guide',true],[true,'work',false],[true,'check',true]]);
  assert.deepEqual([body.cells[3].role,body.cells[3].locked],['work',false],'new learner cells are plain work cells');
});
test('flush saves a fresh starter before submission and resolves the stored revision',async()=>{
  const a=await projectLoaded(0); let resolved=null; a.root.oclLab.flush().then(r=>resolved=r);
  await flush(); assert.equal(a.requests.length,2,'a never-saved starter is saved first');
  a.respond(1,{updatedAt:'now',revision:1}); await flush(); await flush(); assert.equal(resolved,1);
  let again=null; a.root.oclLab.flush().then(r=>again=r); await flush(); assert.equal(again,1); assert.equal(a.requests.length,2,'nothing to save twice');
});
test('flush rejects when the save fails so nothing stale is submitted',async()=>{
  const a=await projectLoaded(2); edit(a,'x = 2'); let failure=null; a.root.oclLab.flush().catch(e=>failure=e);
  await flush(); a.respond(1,{message:'선생님이 고정한 셀은 수정할 수 없습니다.'},false,409); await flush(); await flush();
  assert.ok(failure); assert.match(failure.message,/고정한 셀/);
});
test('free notebook payload keeps format 2 without project fields',async()=>{
  const a=await loaded(); a.action('save'); const body=JSON.parse(a.requests[1].options.body);
  assert.equal(body.formatVersion,2); assert.equal('role' in body.cells[0],false); assert.equal('checklist' in body,false);
});
