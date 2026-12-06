const fs=require('node:fs'),vm=require('node:vm'),path=require('node:path'),assert=require('node:assert/strict');
const C=require('../resources/js/concepts.js'),source=fs.readFileSync(path.join(__dirname,'../resources/js/lab.js'),'utf8'),storage=new Map();let checks=0;
const {createElement}=require('./render-dom-fixture.cjs');
function check(v,label){assert(v,label);checks++;}
function open(){
 // This state/serialization fixture exposes the work-area boundary now used by
 // the renderer. Actual graph movement and layout are covered by browser.cjs.
 const board={querySelector(){return null;},querySelectorAll(){return[];},classList:{add(){}}};
 const app={innerHTML:'',querySelector(selector){return selector==='[data-cl-board]'?board:null;}},root={classList:{add(){}},dataset:{config:JSON.stringify({activity:'network-routing',activities:{'network-routing':{title:'경로',description:'test'}},data:[],storageKey:'confirmation-test',icons:'/icons.svg',hubIcons:'/hub.svg'})},querySelector(selector){return selector==='[data-cl-app]'?app:null;},addEventListener(){}};
 vm.runInNewContext(source,{window:{OJConcepts:C},document:{createElement,readyState:'complete',querySelectorAll(){return[root];},documentElement:{}},localStorage:{getItem(k){return storage.get(k)||null;},setItem(k,v){storage.set(k,v);}},structuredClone,MutationObserver:class{observe(){}}});
 return {lab:root.__ConceptLab,app,act(action,id){root.__ConceptLab.click({target:{closest(){return {disabled:false,dataset:{cl:action,id}};}}});}};
}
let {lab,app,act}=open();
act('route','A');check(lab.s.path.join(',')==='S','cannot skip a nonadjacent node');
act('route','X');act('route','A');check(lab.route().cost===6,'path cost is edge sum, no budget');
act('undo');check(lab.s.path.join(',')==='S,X','draft undo');act('redo');check(lab.s.path.join(',')==='S,X,A','draft redo');
act('send');check(lab.s.receipts.length===1&&lab.s.receipts[0].cost===6,'confirmation snapshots actual edge costs');
const committed=JSON.stringify(lab.s);act('undo');act('redo');check(JSON.stringify(lab.s)===committed,'cannot undo confirmed transmission');
check(app.innerHTML.includes('수정·취소 불가')&&lab.message.includes('취소 불가'),'immutable receipt shown');
act('route','Y');act('route-cancel');act('undo');check(lab.s.receipts.length===1&&lab.s.receipts[0].cost===6,'new draft cannot change a receipt');
lab.s.costs[2]=9;act('route-cancel');act('route','X');act('route','A');act('send');check(lab.s.receipts[0].cost===6&&lab.s.receipts[1].cost===10,'cost edits do not rewrite history');
({lab,app,act}=open());check(lab.s.receipts.length===2&&lab.s.receipts[1].cost===10,'reload verified receipts');
act('reset');act('undo');check(lab.s.receipts.length===2&&lab.s.path.join(',')==='S','reset conditions retains immutable comparison history');
check(!('budget' in lab.s)&&!('delivered' in lab.s)&&!('packet' in lab.s),'no game resources or automatic rounds');
storage.set(lab.key(),JSON.stringify({version:2,state:{path:['S','A'],costs:[-1],receipts:[{path:['S','A'],cost:0}],jobs:[{}]}}));
({lab}=open());check(lab.s.path.join(',')==='S'&&lab.s.receipts.length===0&&lab.s.costs.every(v=>v>=0),'malformed browser state sanitized');
console.log('PASS: '+checks+' network experiment and immutable confirmation checks.');
