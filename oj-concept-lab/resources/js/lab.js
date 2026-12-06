(()=>{'use strict';
const C=window.OJConcepts;
const h=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const fmt=v=>v===null||v===undefined?'—':typeof v==='number'?String(Math.round(v*100)/100):String(v);
const methods={hold:'미확인 유지',mean:'평균',median:'중앙값',mode:'최빈값',previous:'앞 관측값',next:'뒤 관측값',interpolate:'선형 보간',pattern:'주기 위치별 평균',constant:'상수 대체',exclude:'결측 행 제외'};
const pos={S:[10,50],X:[40,18],Y:[40,82],A:[86,18],B:[86,82]};
const searchExamples=[['서로 다른 값',[3,7,11,15,19,23,27,31,35,39,43,47,51,55,59],31],['중복된 값',[2,4,4,4,7,10,13,13,18],4],['없는 값',[5,10,15,20,25,30,35,40],22]];
const posts=[{title:'학교 행사 안내',purpose:'행사 이름·시간·장소를 알림',fields:[['title','코딩 전시회','행사 식별'],['time','금요일 15:00','참가 시간'],['place','학교 시청각실','참가 장소'],['phone','개인 전화: 010-0000-0000','다른 연락 수단으로 대체 가능'],['home','집 주소: 예시동 123번지','행사 안내에 불필요']]},{title:'학급 과제 안내',purpose:'팀과 마감일을 학급에 안내',fields:[['team','초록팀','과제 담당 팀'],['due','목요일까지 제출','마감 안내'],['password','비밀번호: EXAMPLE-ONLY','게시할 필요 없음'],['private','가상의 개인 상담 메모','과제 안내에 불필요']]}];
const notes={
 'outlier-detection':['다른 값과 멀리 떨어진 관측은 검토 대상이지 곧바로 오류가 아닙니다. 비교에서 제외해도 원본 관측은 남아 있습니다.','평균선과 초록 IQR 참고 구간은 현재 포함된 관측에서 다시 계산합니다. 초록 구간 밖을 정답으로 고르는 활동이 아닙니다. 참고 경계는 Q1 − 1.5×IQR, Q3 + 1.5×IQR이며 사분위수는 정렬 위치 (n−1)p를 선형 보간합니다.'],
 'missing-values':['대체값은 관측 사실이 아니라 선택한 가정에 따른 추정입니다. 평균·중앙값은 분포를 바꾸며, 행 제외도 편향을 만들 수 있습니다.','선형 보간은 양쪽 관측 사이에서만 계산합니다. 기본 좌표는 같은 간격의 행 위치입니다. 주기 위치별 평균은 실제 반복 주기가 있다는 근거가 있을 때만 사용합니다.'],
 'data-visualization':['범주 비교는 막대, 순서에 따른 변화는 꺾은선, 전체의 부분은 원, 두 수치의 관계는 산점도로 봅니다. 관계가 보여도 인과관계가 증명되지는 않습니다.','구간 폭이 같고 양쪽 경계가 정해진 빈도 자료만 히스토그램으로 표시합니다. 폭이 다르거나 끝이 열린 기존 구간 자료는 간격을 둔 빈도 막대로 표시합니다.'],
 'data-extraction':['필터링은 조건에 맞는 행을 고르는 것이고, 열 선택은 출력할 속성을 고르는 것입니다. 원본은 바뀌지 않습니다.','AND는 모든 조건, OR는 한 개 이상의 조건이 참인 행을 남깁니다. 이 체험에서 미확인 값은 비교 조건을 만족하지 않는 것으로 처리합니다.'],
 'data-structure-lab':['스택은 LIFO, 큐는 FIFO입니다. 우선순위 큐는 선택한 우선순위 순으로 꺼내며 동점이면 먼저 넣은 항목을 꺼내는 모형입니다.','조회는 값을 제거하지 않습니다. 자료구조를 바꿔도 입력 순서는 유지됩니다. 작은 수·큰 수 중 무엇을 먼저 처리할지는 구현 규약이며 예제의 기본은 큰 수 우선입니다.'],
 'ai-classifier-lab':['사용자가 정한 규칙으로 분류하는 체험입니다. 파란 영역은 예측 A, 붉은 영역은 예측 B이며 점의 색은 주어진 자료 라벨입니다.','비교표는 이 예제에서의 라벨과 예측을 대조합니다. 모델을 훈련한 결과나 별도의 시험 자료로 검증한 일반화 성능이 아닙니다.'],
 'binary-search':['오름차순 배열에서 mid=floor((lo+hi)/2)를 비교하고, 목표가 있을 수 없는 절반을 제외합니다. 인덱스는 0부터 시작합니다.','lo>hi가 되면 목표가 없습니다. 중복값이 있는 경우 일치하는 인덱스 하나를 반환하며 첫 번째 위치를 보장하지 않습니다.'],
 'privacy':['같은 정보도 공개 목적과 수신자에 따라 필요한 범위가 다릅니다. 게시 범위를 줄이는 것과 원본을 삭제하는 것은 다릅니다.','가상 자료의 수신자별 미리보기입니다. 실제 공개·전송·보안 처리를 하지 않으며 필드별 메모는 목적과 필요성을 검토하기 위한 예시이지 법적 적법성 판정이 아닙니다.'],
 'network-routing':['양방향 연결의 비용을 합해 경로를 비교합니다. 비용은 추상 단위이며 실제 전송 지연·속도·대역폭을 측정하는 값이 아닙니다.','이 작은 그래프의 반복 노드 없는 모든 경로를 비교합니다. 최소 비용과 최소 연결 수는 다를 수 있습니다. 확정 기록은 수정·취소할 수 없고 새 실험에서도 비교용으로 남습니다.'],
 'run-length-encoding':['같은 문자가 연속하는 구간을 개수+문자로 부호화합니다. 한 글자 구간도 1A처럼 저장하며 복호화하면 원문이 그대로 나옵니다.','대문자 A~Z와 10진수 개수를 ASCII로 저장하는 학습용 형식입니다. 문자·숫자 각각 1바이트, 헤더 비용은 제외합니다. 반복이 짧으면 오히려 커질 수 있고 실제 파일 형식의 압축률과는 다릅니다.'],
 'multicore-scheduling':['동일한 속도의 코어가 서로 독립적인 작업을 중단 없이 실행하는 모형입니다. 각 작업은 한 코어에서 순서대로 실행합니다.','1코어 시간은 작업 시간의 합입니다. 병렬 완료 시간은 가장 오래 걸린 코어의 시간이며 가속비=T1/Tp입니다. 통신·전환 비용, 의존성, 공유 자원 경쟁은 포함하지 않습니다.']
};
let panelSerial=0;
function anchorMenu(trigger,menu){
 menu.addEventListener('toggle',()=>{const open=menu.matches(':popover-open');trigger.setAttribute('aria-expanded',String(open));if(open){const r=trigger.getBoundingClientRect();menu.style.left=Math.max(4,Math.min(r.right-menu.offsetWidth,innerWidth-menu.offsetWidth-4))+'px';menu.style.top=Math.max(4,Math.min(r.bottom+4,innerHeight-menu.offsetHeight-4))+'px';}});
}
class Lab {
 constructor(root){
  this.root=root;root.classList.add('ojp-workspace','ojp-workspace--lab');root.dataset.uiRebuild='20261204';this.cfg=JSON.parse(root.dataset.config||'{}');this.app=root.querySelector('[data-cl-app]');this.id=this.cfg.activity;this.bank=this.cfg.data||[];this.undo=[];this.redo=[];this.chart=null;this.message='';this.s=this.initial();
  if(this.id)this.restore();
  const capture=this.capture=this.id?root.querySelector('[data-concept-save]'):null;
  capture?.addEventListener('click',async()=>{
   capture.disabled=true;
   try{
    const form=new FormData();form.set('action','oj_concept_save_design');form.set('nonce',capture.dataset.nonce);form.set('concept',this.id);form.set('initial',JSON.stringify(this.s));
    const response=await fetch(capture.dataset.endpoint,{method:'POST',body:form,credentials:'same-origin'}),result=await response.json();
    if(!result.success)throw new Error(result.data?.message||'저장 실패');window.location.assign(result.data.url);
   }catch(error){this.message=error.message;this.render();}finally{capture.disabled=false;}
  });
  if(this.id&&!this.cfg.manage&&window.OJP?.chatContext)window.OJP.chatContext.connect(root,{provider_key:this.cfg.chatProvider,page_key:'addon.oj_concept_lab.activity.'+this.id.replace(/-/g,'_'),resource_type:'activity',resource_id:this.id},()=>{
   const keys=['example','marked','exclude','method','period','constant','coordinates','structure','priorityOrder','items','output','operation','axis','threshold','comparison','filters','logic','columns','chartType','edits','searchExample','search','scopes','viewer','costs','source','target','path','receipts','raw','runCount','decodeInput','coreCount','jobs','time'];
   const state=Object.fromEntries(keys.filter(k=>this.s[k]!==undefined).map(k=>[k,this.s[k]]));
   const example=this.bank[this.s.example]||{},data=Object.fromEntries(['title','values','rows','columns','points','tasks'].filter(k=>example[k]!==undefined).map(k=>[k,example[k]]));
   if(this.id==='binary-search')data.example=searchExamples[this.s.searchExample];
   if(this.id==='privacy')data.example=posts[this.s.example];
   return {state:JSON.stringify(state),data:JSON.stringify(data)};
  });
  root.addEventListener('click',e=>this.click(e));root.addEventListener('change',e=>this.change(e));
  if(this.cfg.manage){
   this.settingsStatus=root.querySelector('[data-cl-settings-status]');this.settingsSave=root.querySelector('[data-cl-save-settings]');
   this.settingsSave.addEventListener('click',()=>this.saveSettings());
   const trigger=root.querySelector('.cl-workbar [popovertarget]');if(trigger)anchorMenu(trigger,trigger.popoverTargetElement);
   root.addEventListener('change',e=>{if(e.target.matches('[data-setting]')){this.settingsDirty=[...this.app.querySelectorAll('[data-setting]')].some(n=>n.checked!==this.cfg.activities[n.dataset.setting].open);this.settingsStatus.textContent=this.settingsDirty?'저장 필요':'';}});
   window.addEventListener('beforeunload',e=>{if(this.settingsDirty){e.preventDefault();e.returnValue='';}});
  }
  this.render();
  this.theme=new MutationObserver(()=>{if(this.chart)this.renderChart();});this.theme.observe(document.documentElement,{attributes:true,attributeFilter:['data-theme','data-ojp-scheme','class','style']});root.__ConceptLab=this;
 }
 initial(example=0){
  const d=this.bank[example]||{},r=d.rules?.[0];
  return {example,marked:[],exclude:true,method:'hold',period:3,constant:0,coordinates:'',reveal:false,
   structure:d.structure==='priority-queue'?'priority':d.structure==='queue'?'queue':'stack',priorityOrder:'higher',items:[],output:[],serial:0,operation:0,
   axis:({horizontal:'y',vertical:'x','diagonal-neg':'sum','diagonal-pos':'difference'})[r?.lineType]||'y',threshold:r?.threshold??3,comparison:r?.comparison??'gte',
   filters:[{key:'',op:'gte',value:''},{key:'',op:'gte',value:''}],logic:'and',columns:null,chartType:null,edits:{},
   searchExample:0,search:C.searchState(searchExamples[0][1],searchExamples[0][2]),scopes:{},viewer:'public',
   costs:[1,3,5,1,1,2],source:'S',target:'A',path:['S'],receipts:[],raw:'AAAABBBCCCCD',runCount:0,decodeInput:'4A3B4C1D',
   coreCount:2,jobs:[{id:'A',ticks:6,core:0},{id:'B',ticks:2,core:1},{id:'C',ticks:3,core:0},{id:'D',ticks:1,core:1}],time:0};
 }
 key(version=2){return `oj-concept-lab:v${version}:${this.cfg.storageKey}:${this.id}`;}
 restore(){
  try{
   const saved=this.cfg.shared?{version:2,state:this.cfg.shared.initial}:JSON.parse(localStorage.getItem(this.key())||'null'),legacy=!saved?JSON.parse(localStorage.getItem(this.key(1))||'null'):null,old=saved?.version===2?saved.state:legacy?.version===1?legacy.state:null;
   if(!old)return;const limit=this.id==='privacy'?posts.length:Math.max(1,this.bank.length),example=Number.isInteger(old.example)&&old.example>=0&&old.example<limit?old.example:0,clean=this.initial(example);
   for(const k of ['exclude','reveal'])if(typeof old[k]==='boolean')clean[k]=old[k];
   for(const [k,allowed] of Object.entries({method:Object.keys(methods),structure:['stack','queue','priority'],priorityOrder:['higher','lower'],axis:['x','y','sum','difference'],comparison:['gte','lte'],logic:['and','or'],viewer:['public','class','self'],source:Object.keys(pos),target:Object.keys(pos)}))if(allowed.includes(old[k]))clean[k]=old[k];
   for(const k of ['threshold','constant'])if(Number.isFinite(old[k]))clean[k]=old[k];
   if(old.method==='zero')clean.method='constant';
   if(typeof old.constant==='string'&&old.constant.length<=100)clean.constant=old.constant;
   if(this.id==='missing-values'&&this.bank[example]?.values.some(v=>typeof v==='string')&&['mean','median','interpolate','pattern'].includes(clean.method))clean.method='hold';
   if(Number.isInteger(old.period)&&old.period>=1&&old.period<=12)clean.period=old.period;
   if(Array.isArray(old.marked))clean.marked=[...new Set(old.marked.filter(i=>Number.isInteger(i)&&i>=0&&i<(this.bank[example]?.values?.length||0)))];
   if(this.id==='outlier-detection'){if(old.exclude===false)clean.marked=[];clean.exclude=true;}
   if(Array.isArray(old.filters)&&old.filters.length===2)clean.filters=old.filters.map(f=>({key:typeof f.key==='string'?f.key:'',op:['gte','lte','eq','neq','contains','gt','lt'].includes(f.op)?f.op:'eq',value:typeof f.value==='string'?f.value:''}));
   if(Array.isArray(old.columns))clean.columns=old.columns.filter(k=>this.bank[example]?.columns?.some(c=>c.key===k));
   if(saved?.version===2){
    if(typeof old.coordinates==='string')clean.coordinates=old.coordinates.slice(0,500);
    if(typeof old.raw==='string'&&/^[A-Z]{1,64}$/.test(old.raw)){clean.raw=old.raw;clean.runCount=Math.max(0,Math.min(C.runs(old.raw).length,Math.trunc(old.runCount)||0));}
    if(typeof old.decodeInput==='string')clean.decodeInput=old.decodeInput.slice(0,256);
    if(Array.isArray(old.costs)&&old.costs.length===6&&old.costs.every(x=>Number.isFinite(x)&&x>=0&&x<=99))clean.costs=old.costs;
    clean.path=[clean.source];if(Array.isArray(old.path)&&old.path[0]===clean.source&&old.path.length<=5&&new Set(old.path).size===old.path.length&&C.route(old.path,clean.costs).valid)clean.path=old.path;
    if(Array.isArray(old.receipts))clean.receipts=old.receipts.filter(r=>Array.isArray(r.path)&&r.path.length>1&&r.path.length<=5&&C.route(r.path,clean.costs).valid&&Number.isFinite(r.cost)&&r.cost>=0&&Array.isArray(r.costs)&&r.costs.length===6&&r.costs.every(c=>Number.isFinite(c)&&c>=0&&c<=99)&&r.cost===C.route(r.path,r.costs).cost).slice(-30);
    if(Array.isArray(old.items))clean.items=old.items.filter(v=>v&&typeof v.value==='string'&&Number.isFinite(v.priority)&&Number.isInteger(v.serial)).slice(0,24);
    clean.serial=Math.max(0,...clean.items.map(v=>v.serial));if(Array.isArray(old.output))clean.output=old.output.filter(v=>typeof v==='string').slice(-40);
    if(Number.isInteger(old.operation))clean.operation=Math.max(0,Math.min(this.operations(example).length,old.operation));
    if([1,2,4].includes(old.coreCount))clean.coreCount=old.coreCount;
    if(Array.isArray(old.jobs)&&old.jobs.length===4&&old.jobs.every((j,i)=>j.id===String.fromCharCode(65+i)&&Number.isInteger(j.ticks)&&j.ticks>=1&&j.ticks<=20&&Number.isInteger(j.core)&&j.core>=0&&j.core<clean.coreCount))clean.jobs=old.jobs;
    else clean.jobs=clean.jobs.map(j=>({...j,core:j.core%clean.coreCount}));
    clean.time=Math.max(0,Math.min(C.schedule(clean.jobs,clean.coreCount).duration,Math.trunc(old.time)||0));
    if(old.scopes&&typeof old.scopes==='object')for(const [k,v] of Object.entries(old.scopes))if(['public','class','self'].includes(v))clean.scopes[k]=v;
    if(Number.isInteger(old.searchExample)&&searchExamples[old.searchExample])clean.searchExample=old.searchExample;
    const search=old.search;if(search&&Array.isArray(search.values)&&search.values.length<=32&&search.values.length>0&&search.values.every((v,i)=>Number.isFinite(v)&&(i===0||v>=search.values[i-1]))&&Number.isFinite(search.target)){
     clean.search=C.searchState(search.values,search.target);for(let i=0;i<Math.min(32,search.trace?.length||0);i++)clean.search=C.searchStep(clean.search);
    }
    if(['bar','line','pie','scatter','histogram'].includes(old.chartType))clean.chartType=old.chartType;
    if(this.id==='data-visualization'&&old.edits&&typeof old.edits==='object'){
     const d=this.bank[example];for(const [key,v] of Object.entries(old.edits)){const [index,prop]=key.split(':');if(Number.isInteger(Number(index))&&Number(index)>=0&&Number(index)<(d.points?.length||d.values?.length||0)&&['x','y','value'].includes(prop)&&Number.isFinite(v)&&Math.abs(v)<=1e6&&(d.chartType==='line'||d.dataKind==='relationship'||v>=0))clean.edits[key]=v;}
    }
   }else this.message='이전 예제와 비교 설정을 가져왔습니다. 이전 작업 데이터는 보존됩니다.';
   this.s=clean;
  }catch{this.message='저장 상태를 읽지 못해 기본 예제를 표시합니다.';}
 }
 icon(n){n=({'undo-2':'arrow-left','redo-2':'arrow-right',network:'puzzle',inbox:'mail',package:'database',cpu:'memory-stick'})[n]||n;return `<svg class="cl-icon" aria-hidden="true"><use href="${h(this.cfg.icons)}#${h(n)}"></use></svg>`;}
 hubIcon(n){return `<svg class="cl-hub-icon" aria-hidden="true" focusable="false"><use href="${h(this.cfg.hubIcons)}#${h(n)}"></use></svg>`;}
 button(label,action,extra='',icon=''){
  const native=['node','mark','assign','scope','remove-job'].includes(action),role=extra.includes('cl-primary')?'ojp-button ojp-button--primary':'ojp-button';
  if(!native)extra=/class="/.test(extra)?extra.replace('class="','class="'+role+' '):'class="'+role+'" '+extra;
  return `<button type="button" data-cl="${action}" ${extra}>${icon?this.icon(icon):''}${label}</button>`;
 }
 select(field,items,value){return `<select class="ojp-select" data-field="${field}">${items.map(([k,v])=>`<option value="${h(k)}" ${String(k)===String(value)?'selected':''}>${h(v)}</option>`).join('')}</select>`;}
 examples(field,items,value,label='예제'){
  const index=Math.max(0,items.findIndex(([k])=>String(k)===String(value)));
  return `<div class="cl-example-nav"><label>${h(label)} ${this.select(field,items,value)}</label><div class="cl-example-arrows">${this.button('','example-prev',`data-example-field="${field}" ${index===0?'disabled':''} aria-label="이전 예제" title="이전 예제"`,'arrow-left')}<span aria-live="polite">${index+1} / ${items.length}</span>${this.button('','example-next',`data-example-field="${field}" ${index===items.length-1?'disabled':''} aria-label="다음 예제" title="다음 예제"`,'arrow-right')}</div></div>`;
 }
 commit(fn,text='',checkpoint=false){
  const active=document.activeElement,focus=active&&this.root.contains(active)?{data:{...active.dataset},start:active.selectionStart,end:active.selectionEnd}:null;
  if(checkpoint)this.undo=[];else{this.undo.push(structuredClone(this.s));this.undo=this.undo.slice(-40);}this.redo=[];this.message=text;fn();this.save();this.render();
  if(focus){let element=[...this.app.querySelectorAll('button,input,select')].find(el=>Object.keys(focus.data).length&&Object.entries(focus.data).every(([k,v])=>el.dataset[k]===v));if(element?.disabled&&focus.data.exampleField)element=this.app.querySelector(`select[data-field="${focus.data.exampleField}"]`);if(element&&!element.disabled){element.focus({preventScroll:true});if(focus.start!==null&&element.setSelectionRange&&element.type==='text')element.setSelectionRange(focus.start,focus.end);}}
 }
 save(){if(this.cfg.shared)return;try{localStorage.setItem(this.key(),JSON.stringify({version:2,state:this.s}));}catch{this.message='브라우저 저장 공간을 사용할 수 없습니다. 현재 화면에서 계속 체험할 수 있습니다.';}}
 sample(){
  const d=this.bank[this.s.example]||{};if(this.id!=='data-visualization')return d;
  return {...d,...(d.points?{points:d.points.map((p,i)=>({...p,x:this.s.edits[i+':x']??p.x,y:this.s.edits[i+':y']??p.y}))}:{values:d.values?.map((v,i)=>this.s.edits[i+':value']??v)})};
 }
 metrics(items){return `<div class="cl-metrics">${items.map(([k,v])=>`<span>${h(k)}<b>${h(fmt(v))}</b></span>`).join('')}</div>`;}
 table(rows,columns,caption=''){return `<div class="cl-table-wrap"><table>${caption?`<caption>${h(caption)}</caption>`:''}<thead><tr>${columns.map(c=>`<th scope="col">${h(c.label)}</th>`).join('')}</tr></thead><tbody>${rows.map(r=>`<tr>${columns.map(c=>`<td>${h(fmt(r[c.key]))}</td>`).join('')}</tr>`).join('')||`<tr><td colspan="${Math.max(1,columns.length)}">표시할 행 없음</td></tr>`}</tbody></table></div>`;}
 render(){
  this.closePanel(false);this.chart?.destroy();this.chart=null;if(this.cfg.manage){this.manage();return;}
  if(!this.id){const activities=Object.values(this.cfg.activities);this.app.innerHTML=`<header class="cl-header cl-hub-header ojp-workspace__header"><div class="ojp-workspace__identity"><h1>정보 개념 체험</h1><p>자료를 바꾸고, 결과를 비교하며 개념을 확인합니다.</p></div><span class="cl-hub-count">${activities.length}개 체험</span></header><nav class="cl-index ojp-workspace__body" aria-label="정보 개념 체험">${activities.map((a,i)=>`<a class="cl-activity" data-tone="${h(a.tone)}" href="${h(a.url)}" aria-label="${h(a.title)}"><span class="cl-hub-number">${String(i+1).padStart(2,'0')}</span><span class="cl-hub-art">${this.hubIcon(a.hubIcon)}</span><div class="cl-hub-copy"><small>${h(a.category||'정보 개념')}</small><h2 title="${h(a.title)}">${h(a.hubTitle)}</h2><p>${h(a.hubDescription)}</p></div><span class="cl-hub-arrow" title="체험 열기">${this.hubIcon('arrow-up-right')}</span></a>`).join('')}</nav>`;return;}
  const item=this.cfg.activities[this.id];if(!item){this.app.innerHTML='<p>현재 공개되지 않은 체험입니다.</p>';return;}
  const views={'outlier-detection':'outlier','missing-values':'missing','data-visualization':'visualization','data-extraction':'extraction','data-structure-lab':'structure','ai-classifier-lab':'classifier','binary-search':'search','privacy':'privacy','network-routing':'network','run-length-encoding':'compression','multicore-scheduling':'cores'};
  this.app.innerHTML=`<header class="cl-header ojp-workspace__header"><div class="ojp-workspace__identity"><a class="ojp-icon-button" href="${h(this.cfg.homeUrl)}" aria-label="체험 목록">${this.icon('arrow-left')}</a><div><small>${h(item.category||'정보 개념')}</small><h1>${h(item.title)}</h1></div></div><div class="cl-toolbar ojp-workspace__actions">${this.button('','undo',`${this.undo.length?'':'disabled'} aria-label="되돌리기" title="되돌리기"`,'undo-2')}${this.button('','redo',`${this.redo.length?'':'disabled'} aria-label="다시 실행" title="다시 실행"`,'redo-2')}${this.button('','reset','aria-label="실험 초기화" title="실험 초기화"','refresh-cw')}</div></header>${this.bank.length?`<div class="cl-example-bar ojp-workspace__toolbar">${this.examples('example',this.bank.map((d,i)=>[i,d.title]),this.s.example)}</div>`:''}<main class="cl-experiment cl-experiment--${h(views[this.id])} ojp-workspace__body" data-cl-board aria-label="${h(item.title)} 작업 영역">${this[views[this.id]]()}</main><output class="cl-status ojp-workspace__footer" role="status" aria-live="polite">${h(this.message)}</output><details class="cl-note"><summary>개념과 가정</summary><p>${h(item.description)}</p>${(notes[this.id]||[]).map(n=>`<p>${h(n)}</p>`).join('')}<p>점수·순위·시간 제한 없이 조작 결과를 비교합니다. 이 기기의 작업 상태만 보관합니다.</p></details>`;
  this.layoutExperiment();
  this.mountPanels();if(this.app.querySelector('canvas'))this.renderChart();
 }
 layoutExperiment(){
  const board=this.app.querySelector('[data-cl-board]');
  const move=(selector,section)=>{for(const node of [...board.querySelectorAll(':scope>'+selector)])section.append(node);};
  // Measurements and observation tiles form one experiment; source tables remain separate evidence.
  if(['outlier-detection','missing-values','data-visualization','ai-classifier-lab'].includes(this.id)){
   const controls=document.createElement('section');controls.className='cl-experiment-conditions';controls.setAttribute('aria-label','실험 조건');
   move('.cl-controls',controls);move('.cl-formula',controls);if(controls.childElementCount)board.prepend(controls);
   const observed=document.createElement('div');observed.className='cl-observation-layout';
   const plot=document.createElement('section');plot.className='cl-observation-plot';plot.setAttribute('aria-label','관측 결과');move('.cl-metrics',plot);move('.cl-chart',plot);
   const inputs=document.createElement('section');inputs.className='cl-observation-inputs';inputs.setAttribute('aria-label','관측값과 자료');move('.cl-rows',inputs);
   observed.append(plot);if(inputs.childElementCount)observed.append(inputs);board.insertBefore(observed,controls.isConnected?controls.nextSibling:board.firstChild);
  }
  if(this.id==='network-routing'){
   const graph=board.querySelector('.cl-network');if(graph){const plane=document.createElement('section');plane.className='cl-routing-plane';plane.setAttribute('aria-label','연결 비용과 경로');graph.before(plane);plane.append(graph);}
  }
  if(this.id==='multicore-scheduling')board.classList.add('cl-scheduling-workbench');
  if(this.id==='run-length-encoding')board.classList.add('cl-stream-workbench');
 }
 closePanel(restore=true){if(!this.modal)return;const {dialog,button,overflow}=this.modal;this.modal=null;dialog.close();document.documentElement.style.overflow=overflow;button.setAttribute('aria-expanded','false');if(restore&&button.isConnected)button.focus({preventScroll:true});}
 mountPanels(){
  const toolbar=this.app.querySelector('.cl-toolbar');if(!toolbar)return;
  toolbar.closest('header').classList.add('cl-workbar');
  const selectors={searchExample:'배열',privacyExample:'상황',rleExample:'예제'};
  for(const [field,label] of Object.entries(selectors)){const select=this.app.querySelector(`select[data-field="${field}"]`);if(select)select.closest('label').outerHTML=this.examples(field,[...select.options].map(o=>[o.value,o.textContent]),select.value,label);}
  const secondary={
   'data-extraction':['.cl-compare .cl-table-wrap','원본과 조건 판정'],
   'ai-classifier-lab':['.cl-compare','라벨 대조표'],
   'binary-search':['[data-cl-board] .cl-table-wrap','탐색 과정'],
   'network-routing':['.cl-compare','경로 비교와 확정 내역'],
   'run-length-encoding':['[data-cl-board] .cl-table-wrap','부호화 과정']
  }[this.id];
  if(secondary){const node=this.app.querySelector(secondary[0]);if(node)node.dataset.clPanel=secondary[1];}
  if(this.id==='data-extraction')this.app.querySelector('.cl-compare')?.classList.remove('cl-compare');
  if(this.id==='network-routing'&&this.s.receipts.length){const r=this.s.receipts.at(-1),receipt=document.createElement('div');receipt.className='cl-transmission';receipt.textContent=`최근 확정: ${r.path.join(' → ')} · 비용 ${fmt(r.cost)} · 수정·취소 불가`;this.app.querySelector('[data-cl-board]').append(receipt);}
  const menu=document.createElement('nav');menu.className='cl-more-menu';menu.id='cl-menu-'+(++panelSerial);menu.setAttribute('popover','auto');menu.setAttribute('aria-label','체험 메뉴');
  const trigger=Object.assign(document.createElement('button'),{className:'ojp-button'});trigger.type='button';trigger.title='체험 메뉴';trigger.setAttribute('aria-label',trigger.title);trigger.setAttribute('popovertarget',menu.id);trigger.setAttribute('aria-expanded','false');trigger.innerHTML=this.icon('ellipsis');toolbar.append(trigger,menu);
  anchorMenu(trigger,menu);
  if(this.capture)menu.append(this.capture);
  const reset=toolbar.querySelector('[data-cl="reset"]');reset.append(document.createTextNode('실험 초기화'));menu.append(reset);
  const add=(node,title,icon)=>{
   const dialog=document.createElement('dialog');dialog.className='cl-dialog';dialog.setAttribute('aria-label',title);
   const bar=document.createElement('header');bar.className='cl-dialog-head';const label=document.createElement('h2');label.textContent=title;
   const exit=Object.assign(document.createElement('button'),{className:'ojp-button'});exit.type='button';exit.title='닫기';exit.setAttribute('aria-label',exit.title);exit.innerHTML=this.icon('x');bar.append(label,exit);
   const body=document.createElement('div');body.className='cl-dialog-body';if(node.matches('details'))node.open=true;body.append(node);dialog.append(bar,body);this.app.append(dialog);
   const button=Object.assign(document.createElement('button'),{className:'ojp-button'});button.type='button';button.setAttribute('aria-haspopup','dialog');button.innerHTML=this.icon(icon);button.append(document.createTextNode(title));menu.append(button);
   button.onclick=()=>{this.closePanel();menu.hidePopover();this.modal={dialog,button:trigger,overflow:document.documentElement.style.overflow};document.documentElement.style.overflow='hidden';dialog.showModal();trigger.setAttribute('aria-expanded','true');exit.focus({preventScroll:true});};
   exit.onclick=()=>this.closePanel();dialog.addEventListener('cancel',e=>{e.preventDefault();this.closePanel();});dialog.addEventListener('click',e=>{if(e.target===dialog)this.closePanel();});
  };
  for(const node of this.app.querySelectorAll('[data-cl-panel]'))add(node,node.dataset.clPanel,node.dataset.panelIcon||'database');
  add(this.app.querySelector('details.cl-note'),'개념과 가정','info');
 }
 /* Activity views below share only shell controls; each operates on its actual concept. */
 outlier(){
  const d=this.sample(),a=d.values||[],base=C.summary(a),included=a.filter((_,i)=>!this.s.marked.includes(i)),after=C.summary(included);
  return this.metrics([['원래 평균',base.mean],['현재 평균',after.mean],['현재 범위',after.n?`${fmt(after.min)} ~ ${fmt(after.max)}`:'—'],['포함',`${after.n}/${a.length}`]])+`<div class="cl-chart"><canvas aria-label="관측값과 즉시 바뀌는 평균·IQR 참고 구간" role="img"></canvas></div><div class="cl-rows cl-observations">${a.map((v,i)=>{const excluded=this.s.marked.includes(i);return `<button class="cl-value ${excluded?'is-excluded':''}" data-index="${i}" data-cl="mark" aria-pressed="${excluded}" aria-label="관측 ${i+1}: ${h(v)} ${h(d.unit)} · ${excluded?'다시 포함하기':'제외하기'}"><small>관측 ${i+1}</small><b>${h(v)}</b><small>${excluded?'제외':'포함'}</small></button>`;}).join('')}</div><div class="cl-controls">${this.button('전체 포함','include-all',this.s.marked.length?'':'disabled','refresh-cw')}<span class="cl-range-readout">현재 IQR 참고 구간 ${fmt(after.low)} ~ ${fmt(after.high)}</span></div><section data-cl-panel="대표값 비교">${this.table([{label:'원본 전체',...base},{label:'현재 포함',...after}],[{key:'label',label:'자료'},{key:'n',label:'개수'},{key:'mean',label:'평균'},{key:'median',label:'중앙값'},{key:'min',label:'최솟값'},{key:'max',label:'최댓값'}])}</section>`;
 }
 estimated(method=this.s.method){const d=this.sample(),coordinates=this.s.coordinates.trim()?this.s.coordinates.split(',').map(x=>x.trim()===''?NaN:Number(x)):undefined;return C.impute(d.values||[],method,{period:this.s.period,constant:this.s.constant,coordinates});}
 missing(){
  const d=this.sample(),categorical=d.values.some(v=>typeof v==='string'),a=this.estimated(),missing=d.values.map((v,i)=>v===null?i:-1).filter(i=>i>=0),available=Object.entries(methods).filter(([k])=>!categorical||!['mean','median','interpolate','pattern'].includes(k));
  const rows=d.values.map((v,i)=>({position:d.labels?.[i]??i+1,before:v,after:this.s.method==='exclude'&&v===null?'행 제외':a.values[i],reason:a.reasons[i],...(this.s.reveal?{reference:v===null?d.answers?.[i]:v}:{})}));
  return `<div class="cl-controls"><label>처리 방법 ${this.select('method',available,this.s.method)}</label>${this.s.method==='pattern'?`<label>주기 <input class="ojp-input" type="number" min="1" max="12" data-field="period" value="${this.s.period}"></label>`:''}${this.s.method==='constant'?`<label>대체값 <input class="ojp-input" type="${categorical?'text':'number'}" data-field="constant" value="${h(this.s.constant)}"></label>`:''}${this.s.method==='interpolate'?`<label>좌표 <input class="ojp-input" type="text" data-field="coordinates" value="${h(this.s.coordinates)}" placeholder="${d.values.map((_,i)=>i).join(',')}" aria-label="쉼표로 구분한 오름차순 좌표"></label>`:''}<label><input type="checkbox" data-field="reveal" ${this.s.reveal?'checked':''}>가림 전 값 비교</label></div>`+this.metrics([['빈칸',missing.length],['채운 값',missing.filter(i=>a.values[i]!==null).length],['아직 빈칸',this.s.method==='exclude'?0:missing.filter(i=>a.values[i]===null).length]])+`<div class="cl-chart"><canvas aria-label="관측값과 색으로 구분한 결측 대체값" role="img"></canvas></div><div class="cl-rows cl-missing-values">${d.values.map((v,i)=>{const blank=v===null,estimated=a.values[i];return `<div class="cl-value ${blank?'is-missing':''} ${blank&&this.s.method==='exclude'?'is-excluded':''}" title="${h(a.reasons[i])}"><small>${h(d.labels?.[i]??i+1)}</small>${blank?`<div class="cl-value-change"><span class="cl-blank">?</span>${estimated!==null?`${this.icon('arrow-right')}<b>${h(fmt(estimated))}</b>`:''}</div>`:`<b>${h(fmt(v))}</b>`}<small>${blank?(this.s.method==='exclude'?'행 제외':estimated===null?'빈칸':'추정값'):'관측값'}</small>${this.s.reveal&&blank?`<small class="cl-reference">가림 전 ${h(fmt(d.answers?.[i]))}</small>`:''}</div>`;}).join('')}</div><section data-cl-panel="대체 근거와 원자료">${this.table(rows,[{key:'position',label:'위치'},{key:'before',label:'관측 원본'},{key:'after',label:'처리 후'},{key:'reason',label:'대체 근거'},...(this.s.reveal?[{key:'reference',label:'가림 전 합성값'}]:[])])}<p class="cl-note">추정값은 실제 관측이 아닙니다. 보간 기본 좌표는 같은 간격의 행 위치이며 최빈값 동률·양쪽 관측 없는 보간은 보류합니다.</p></section>`;
 }
 equalBins(){const ranges=(this.sample().labels||[]).map(x=>{let m=/^(\d+)점대$/.exec(x);if(m)return [Number(m[1]),Number(m[1])+10];m=/^(\d+)\s*[-~]\s*(\d+)/.exec(x);return m?[Number(m[1]),Number(m[2])+1]:null;});return ranges.length>0&&ranges.every((r,i)=>r&&r[1]-r[0]===ranges[0][1]-ranges[0][0]&&(i===0||r[0]===ranges[i-1][1]));}
 visualOptions(){const d=this.sample();return d.dataKind==='relationship'?['scatter']:d.dataKind==='distribution'?[this.equalBins()?'histogram':'bar']:d.chartType==='line'?['line','bar']:d.chartType==='pie'?['pie','bar']:['bar'];}
 visualType(){const options=this.visualOptions();return options.includes(this.s.chartType)?this.s.chartType:options[0];}
 visualization(){
  const d=this.sample(),type=this.visualType(),relationship=d.dataKind==='relationship',labels={bar:d.dataKind==='distribution'?'구간별 빈도 막대':'막대',line:'꺾은선',pie:'원',histogram:'히스토그램',scatter:'산점도'};
  const input=(v,i,prop,label)=>`<input class="ojp-input" type="number" step="any" data-datum="${i}:${prop}" aria-label="${h(label)}" value="${v}" ${!relationship&&d.chartType!=='line'?'min="0"':''}>`;
  const cells=relationship?d.points.map((p,i)=>`<div class="cl-value cl-point-input"><small>점 ${i}</small><label>x ${input(p.x,i,'x',i+'번 '+d.xLabel)}</label><label>y ${input(p.y,i,'y',i+'번 '+d.yLabel)}</label></div>`).join(''):d.labels.map((label,i)=>`<label class="cl-value"><small>${h(label)}</small>${input(d.values[i],i,'value',label+' 값')}<small>${h(d.unit)}</small></label>`).join('');
  const table=this.table(relationship?d.points:d.labels.map((label,i)=>({label,value:d.values[i]})),relationship?[{key:'x',label:d.xLabel},{key:'y',label:d.yLabel}]:[{key:'label',label:'항목'},{key:'value',label:d.unit||'값'}]);
  return `<div class="cl-controls"><label>표현 ${this.select('chartType',this.visualOptions().map(t=>[t,labels[t]]),type)}</label><strong>${relationship?'두 수치의 관계':d.dataKind==='distribution'?'구간별 빈도':d.chartType==='line'?'순서에 따른 변화':d.chartType==='pie'?'전체와 부분':'범주별 크기'}</strong></div><div class="cl-chart"><canvas aria-label="${h(d.title)}" role="img"></canvas></div><div class="cl-rows cl-data-cells">${cells}</div><section data-cl-panel="원자료 보기">${table}</section>`+(d.dataKind==='distribution'&&!this.equalBins()?'<small>구간별 빈도 막대</small>':'');
 }
 filterRows(){return C.filter(this.sample().rows||[],this.s.filters,this.s.logic);}
 extraction(){
  const d=this.sample(),results=this.filterRows(),columns=d.columns||[],selected=this.s.columns??columns.map(c=>c.key),input=results.map((r,i)=>({...r.row,_row:i+1,_tests:r.tests.map((v,j)=>`${j+1}:${v?'참':'거짓'}`).join(' / ')||'조건 없음',_keep:r.keep?'남김':'제외'}));
  return `<div class="cl-controls">${this.s.filters.map((f,i)=>`<div class="cl-filter"><select class="ojp-select" data-filter="${i}" data-prop="key" aria-label="조건 ${i+1} 열"><option value="">조건 없음</option>${columns.map(c=>`<option value="${h(c.key)}" ${f.key===c.key?'selected':''}>${h(c.label)}</option>`).join('')}</select><select class="ojp-select" data-filter="${i}" data-prop="op" aria-label="조건 ${i+1} 비교">${[['gte','≥ 이상'],['lte','≤ 이하'],['gt','> 초과'],['lt','< 미만'],['eq','= 같음'],['neq','≠ 다름'],['contains','문자 포함']].filter(([k])=>['eq','neq','contains'].includes(k)||!f.key||(d.rows||[]).some(r=>typeof r[f.key]==='number')).map(([k,v])=>`<option value="${k}" ${f.op===k?'selected':''}>${v}</option>`).join('')}</select><input class="ojp-input" data-filter="${i}" data-prop="value" aria-label="조건 ${i+1} 값" value="${h(f.value)}"></div>`).join('')}<label>결합 ${this.select('logic',[['and','AND · 모두 참'],['or','OR · 하나 이상 참']],this.s.logic)}</label></div><div class="cl-columns"><strong>출력 열</strong>${columns.map(c=>`<label><input type="checkbox" data-column="${h(c.key)}" ${selected.includes(c.key)?'checked':''}>${h(c.label)}</label>`).join('')}</div>`+this.metrics([['원본 행',results.length],['출력 행',results.filter(r=>r.keep).length],['출력 열',selected.length]])+`<div class="cl-compare">${this.table(input,[{key:'_row',label:'행'},...columns,{key:'_tests',label:'조건 판정'},{key:'_keep',label:'결과'}],'원본과 조건 판정')}${selected.length?this.table(results.filter(r=>r.keep).map(r=>r.row),columns.filter(c=>selected.includes(c.key)),'추출 결과'):'<p class="cl-empty">출력할 열을 선택하세요. 행 조건은 유지됩니다.</p>'}</div>`;
 }
 operations(example=this.s.example){return this.bank[example]?.operations||this.bank[example]?.commands||[];}
 structure(){const next=C.nextIndex(this.s.items,this.s.structure,this.s.priorityOrder),operations=this.operations();return `<div class="cl-controls"><label>자료구조 ${this.select('structure',[['stack','스택 · LIFO'],['queue','큐 · FIFO'],['priority','우선순위 큐']],this.s.structure)}</label>${this.s.structure==='priority'?`<label>우선순위 ${this.select('priorityOrder',[['higher','큰 수 먼저'],['lower','작은 수 먼저']],this.s.priorityOrder)}</label>`:''}<input class="ojp-input" data-entry="value" aria-label="넣을 값" maxlength="20" placeholder="값"><label>우선순위 <input class="ojp-input" type="number" data-entry="priority" value="1"></label>${this.button('넣기','push','','plus')}${this.button('꺼내기','pop','','arrow-right')}${this.button('조회','peek','','eye')}</div><div class="cl-structure"><strong>입력 순서 →</strong>${this.s.items.map((v,i)=>`<span class="cl-token ${i===next?'is-next':''}">${h(v.value)}<small>우선 ${v.priority}</small>${i===next?'<small>다음 출력</small>':''}</span>`).join('')||'<small>비어 있음</small>'}</div><div class="cl-log"><strong>출력 순서 →</strong>${this.s.output.map(v=>`<span>${h(v)}</span>`).join('')||'<small>아직 꺼낸 값 없음</small>'}</div><div class="cl-controls"><strong>예제 연산</strong>${this.button('다음 연산','operation',this.s.operation>=operations.length?'disabled':'','arrow-right')}<span>${this.s.operation}/${operations.length}</span></div><div class="cl-program">${operations.map((v,i)=>`<code class="${i===this.s.operation?'is-next':''}">${h(v)}</code>`).join(' → ')}</div><small>자료구조 변경 시 입력 항목은 유지됩니다. 우선순위 동점은 입력 순서로 처리합니다.</small>`;}
 rule(){return {axis:this.s.axis,threshold:this.s.threshold,comparison:this.s.comparison};}
 classifier(){const d=this.sample(),points=d.points||[],r=this.rule(),matrix={AA:0,AB:0,BA:0,BB:0};for(const p of points)matrix[p.label+C.predict(p,r)]++;const feature={x:d.xLabel,y:d.yLabel,sum:'x + y',difference:'y − x'}[r.axis];return `<div class="cl-controls"><label>특성 ${this.select('axis',[['x',d.xLabel],['y',d.yLabel],['sum','x + y'],['difference','y − x']],r.axis)}</label><label>방향 ${this.select('comparison',[['gte','이상 → B'],['lte','이하 → B']],r.comparison)}</label><label>경계 <input class="ojp-input" type="number" step="any" data-field="threshold" value="${r.threshold}"></label></div><div class="cl-formula">${h(feature)} ${r.comparison==='gte'?'≥':'≤'} ${h(r.threshold)} → B · 나머지 → A</div><div class="cl-chart"><canvas aria-label="예측 영역과 자료 라벨" role="img"></canvas></div><div class="cl-compare">${this.table([{label:'자료 A',A:matrix.AA,B:matrix.AB},{label:'자료 B',A:matrix.BA,B:matrix.BB}],[{key:'label',label:'자료 라벨'},{key:'A',label:'예측 A'},{key:'B',label:'예측 B'}],'라벨과 예측 대조')}${this.table(points.map((p,i)=>({id:i,x:p.x,y:p.y,label:p.label,pred:C.predict(p,r)})),[{key:'id',label:'번호'},{key:'x',label:d.xLabel},{key:'y',label:d.yLabel},{key:'label',label:'자료'},{key:'pred',label:'예측'}],'개별 분류')}</div><small>A: ${h(d.labels?.A)} · B: ${h(d.labels?.B)} · 학습된 모델이나 일반화 성능이 아닌 수동 규칙 비교입니다.</small>`;}
 search(){const d=this.s.search,mid=d.finished?null:Math.floor((d.lo+d.hi)/2);return `<div class="cl-controls"><label>배열 ${this.select('searchExample',searchExamples.map((x,i)=>[i,x[0]]),this.s.searchExample)}</label><label>목표 <input class="ojp-input" type="number" data-field="searchTarget" value="${d.target}"></label>${this.button('중간값 비교','search-step',d.finished?'disabled class="cl-primary"':'class="cl-primary"','arrow-right')}${this.button('같은 자료로 재시작','restart-search','','refresh-cw')}</div>`+this.metrics([['후보',d.finished?d.found===null?0:1:Math.max(0,d.hi-d.lo+1)],['비교 횟수',d.trace.length],['탐색 상태',d.finished?d.found===null?'없음':`인덱스 ${d.found}`:`mid = ${mid}`]])+`<div class="cl-books">${d.values.map((v,i)=>`<div class="cl-book ${i<d.lo||i>d.hi?'out':''} ${i===mid?'is-next':''} ${d.found===i?'found':''}"><b>${v}</b><small>인덱스 ${i}</small></div>`).join('')}</div><div class="cl-formula">${d.finished?(d.found===null?'lo > hi · 후보가 없어 종료':'비교한 중간값이 목표와 같아 종료'):`mid = floor((${d.lo} + ${d.hi}) / 2) = ${mid}`}</div>`+this.table(d.trace,[{key:'lo',label:'lo'},{key:'hi',label:'hi'},{key:'mid',label:'mid'},{key:'value',label:'중간값'},{key:'relation',label:'목표와 비교'},{key:'next',label:'다음 후보'}],'비교 과정 · 중간값과 목표의 대소 비교');}
 privacy(){const p=posts[this.s.example%posts.length],visible=scope=>this.s.viewer==='self'||scope==='public'||this.s.viewer==='class'&&scope==='class';return `<div class="cl-controls"><label>상황 ${this.select('privacyExample',posts.map((p,i)=>[i,p.title]),this.s.example)}</label><strong>${p.purpose}</strong><label>수신자 ${this.select('viewer',[['public','외부 방문자'],['class','학급 구성원'],['self','작성자 본인']],this.s.viewer)}</label></div><div class="cl-posts"><section class="cl-post"><h2>필드별 공개 범위</h2><div class="cl-post-list">${p.fields.map(([id,text,why])=>`<label class="cl-scope"><span>${h(text)}<small>${h(why)}</small></span><select class="ojp-select" data-scope="${id}" aria-label="${h(text)} 공개 범위">${[['public','전체 공개'],['class','학급만'],['self','본인만']].map(([v,label])=>`<option value="${v}" ${(this.s.scopes[id]||'public')===v?'selected':''}>${label}</option>`).join('')}</select></label>`).join('')}</div></section><section class="cl-post"><h2>수신자 미리보기</h2><div class="cl-post-list">${p.fields.filter(([id])=>visible(this.s.scopes[id]||'public')).map(([,text])=>`<div class="cl-field">${h(text)}</div>`).join('')||'<p>이 수신자에게 보이는 정보 없음</p>'}</div></section></div><small>모두 가상 자료이며 실제 게시되지 않습니다. 공개 범위를 줄여도 작성자의 원본은 남습니다.</small>`;}
 route(){return C.route(this.s.path,this.s.costs);}
 network(){const {cost,ids}=this.route(),head=this.s.path.at(-1),arrived=head===this.s.target,paths=C.paths(this.s.source,this.s.target,this.s.costs);return `<div class="cl-controls"><label>출발 ${this.select('source',Object.keys(pos).map(x=>[x,x]),this.s.source)}</label><label>도착 ${this.select('target',Object.keys(pos).map(x=>[x,x]),this.s.target)}</label><small>양방향 연결 · 비용 합 비교</small></div>`+this.metrics([['선택 비용',cost],['최소 가능 비용',paths[0]?.cost??0],['선택 연결 수',ids.length]])+`<div class="cl-network"><svg viewBox="0 0 100 100" preserveAspectRatio="none" role="img" aria-label="양방향 연결과 선택 경로">${C.edges.map(([a,b],i)=>`<line class="${ids.includes(i)?'chosen':''}" x1="${pos[a][0]}" y1="${pos[a][1]}" x2="${pos[b][0]}" y2="${pos[b][1]}"><title>${a}–${b} 비용 ${this.s.costs[i]}</title></line>`).join('')}</svg>${C.edges.map(([a,b],i)=>`<span class="cl-cost" style="left:${(pos[a][0]+pos[b][0])/2}%;top:${(pos[a][1]+pos[b][1])/2}%">${a}–${b}: ${this.s.costs[i]}</span>`).join('')}${Object.entries(pos).map(([n,[x,y]])=>`<button class="cl-node ${n===head?'here':''}" data-cl="route" data-id="${n}" style="left:${x}%;top:${y}%" ${arrived||this.s.path.includes(n)||!C.edges.some(e=>e.includes(head)&&e.includes(n))?'disabled':''} aria-label="노드 ${n}">${n}${n===this.s.target?'<small>도착</small>':''}</button>`).join('')}</div><div class="cl-controls"><strong>${this.s.path.join(' → ')}</strong>${this.button('한 연결 취소','route-back',this.s.path.length<2?'disabled':'','undo-2')}${this.button('선택 취소','route-cancel',this.s.path.length<2?'disabled':'','x')}${this.button('전송 확정','send',!arrived||this.s.path.length<2?'disabled':'class="cl-primary"','send')}</div><div class="cl-controls">${C.edges.map(([a,b],i)=>`<label>${a}–${b}<input class="ojp-input" type="number" data-cost="${i}" min="0" max="99" step="any" value="${this.s.costs[i]}" aria-label="${a}–${b} 비용"></label>`).join('')}</div><div class="cl-compare">${this.table(paths.map(p=>({path:p.path.join(' → '),cost:p.cost,hops:p.ids.length})),[{key:'path',label:'경로'},{key:'cost',label:'비용 합'},{key:'hops',label:'연결 수'}],'반복 노드 없는 경로 비교')}${this.table(this.s.receipts.map((r,i)=>({number:i+1,path:r.path.join(' → '),cost:r.cost})),[{key:'number',label:'전송'},{key:'path',label:'확정 경로'},{key:'cost',label:'확정 당시 비용'}],'확정 내역 · 수정·취소 불가')}</div>`;}
 compression(){const runs=C.runs(this.s.raw),processed=runs.slice(0,this.s.runCount),encoded=processed.map(r=>r.count+r.value).join(''),full=C.encode(this.s.raw),decoded=C.decode(this.s.decodeInput);return `<div class="cl-controls"><label>원문 <input class="ojp-input" data-entry="raw" maxlength="64" value="${h(this.s.raw)}"></label>${this.button('원문 적용','raw')}<label>예제 ${this.select('rleExample',[['repeated','긴 반복'],['alternating','반복 없음'],['mixed','혼합']],this.s.raw==='AAAAAAAAAAAABBBB'?'repeated':this.s.raw==='ABABABABABAB'?'alternating':'mixed')}</label></div>`+this.metrics([['원문',this.s.raw.length+' B'],['전체 부호화',full.length+' B'],['크기 비율',fmt(full.length/this.s.raw.length*100)+'%']])+`<div class="cl-controls">${this.button('다음 연속 구간 처리','run-step',this.s.runCount>=runs.length?'disabled':'class="cl-primary"','arrow-right')}${this.button('전체 처리','run-all',this.s.runCount>=runs.length?'disabled':'')}${this.button('처음부터','run-reset','','refresh-cw')}</div><div class="cl-rows">${[...this.s.raw].map((v,i)=>`<span class="cl-value ${runs[this.s.runCount]?.start<=i&&runs[this.s.runCount]?.end>=i?'is-selected':''}"><b>${v}</b><small>${i}</small></span>`).join('')}</div><div class="cl-code" aria-label="처리된 부호">${h(encoded)||'—'}</div>`+this.table(processed.map(r=>({span:`${r.start}…${r.end}`,value:r.value,count:r.count,code:r.count+r.value})),[{key:'span',label:'원문 인덱스'},{key:'value',label:'문자'},{key:'count',label:'연속 개수'},{key:'code',label:'부호'}],'부호화 과정')+`<div class="cl-controls"><label>복호화 입력 <input class="ojp-input" type="text" data-field="decodeInput" value="${h(this.s.decodeInput)}" maxlength="256"></label></div><div class="cl-code" aria-label="복호화 결과">${h(decoded??'형식: 개수+대문자 · 예: 4A3B')}</div><small>ASCII 개수+문자 형식 · 헤더 제외 · ${decoded===this.s.raw?'복호화 결과가 원문과 일치':decoded===null?'올바른 부호를 입력하면 복원됩니다.':'복호화 결과가 현재 원문과 다름'}</small>`;}
 cores(){const p=C.schedule(this.s.jobs,this.s.coreCount),finished=p.tracks.flat().filter(j=>j.end<=this.s.time).length;return `<div class="cl-controls"><label>코어 수 ${this.select('coreCount',[[1,'1개'],[2,'2개'],[4,'4개']],this.s.coreCount)}</label>${this.button('순서대로 분산','distribute')}${this.button('1틱 진행','tick',this.s.time>=p.duration?'disabled':'class="cl-primary"','arrow-right')}${this.button('완료까지 진행','finish',this.s.time>=p.duration?'disabled':'')}${this.button('실행 시각 초기화','rewind','','refresh-cw')}</div>`+this.metrics([['1코어 시간',p.total+'틱'],['현재 배치 완료 시간',p.duration+'틱'],['배치 가속비',fmt(p.speedup)+'배'],['유휴 시간 합',p.idle+'코어·틱']])+`<div class="cl-job-settings">${this.s.jobs.map(j=>`<label>작업 ${j.id}<input class="ojp-input" type="number" min="1" max="20" value="${j.ticks}" data-job="${j.id}" data-prop="ticks" aria-label="작업 ${j.id} 시간"><select class="ojp-select" data-job="${j.id}" data-prop="core" aria-label="작업 ${j.id} 코어">${Array.from({length:this.s.coreCount},(_,i)=>`<option value="${i}" ${j.core===i?'selected':''}>코어 ${i+1}</option>`).join('')}</select></label>`).join('')}</div><div class="cl-timeline" role="img" aria-label="코어별 작업의 시작과 완료 시각">${p.tracks.map((jobs,i)=>`<div class="cl-track"><strong>코어 ${i+1}</strong><div class="cl-track-bar" style="--duration:${p.duration}">${jobs.map(j=>`<span data-task="${j.id}" style="--start:${j.start};--length:${j.ticks}" title="${j.id}: ${j.start}~${j.end}틱">${j.id}<small>${j.start}–${j.end}</small></span>`).join('')}<i style="--at:${this.s.time}"></i></div><span>${p.loads[i]}틱</span></div>`).join('')}</div><div class="cl-formula">현재 ${this.s.time}틱 / ${p.duration}틱 · 완료 ${finished}/${this.s.jobs.length} · 코어 이용률 ${fmt(p.utilization*100)}%</div><small>독립 작업·같은 코어 속도·추가 비용 없음. 작업 시간이나 배치를 바꾸면 실행 시각만 0으로 돌아갑니다.</small>`;}
 renderChart(){
  const canvas=this.app.querySelector('canvas');if(!canvas||!window.Chart)return;this.chart?.destroy();
  const css=getComputedStyle(this.root),color=k=>css.getPropertyValue(k).trim(),blue=color('--cl-blue'),green=color('--cl-green'),red=color('--cl-red'),ink=color('--cl-ink'),muted=color('--cl-muted'),d=this.sample();
  let type='line',data={},plugins=[],options={responsive:true,maintainAspectRatio:false,animation:false,plugins:{legend:{display:true,labels:{color:ink}}},scales:{x:{ticks:{color:ink}},y:{ticks:{color:ink},title:{display:!!d.unit,text:d.unit,color:ink}}}};
  if(this.id==='outlier-detection'){
   type='scatter';const base=C.summary(d.values),current=C.summary(d.values.filter((_,i)=>!this.s.marked.includes(i))),size=d.values.length,span=Math.max(1,base.max-base.min);
   const line=(y,label,color)=>({type:'line',label,data:y===null?[]:[{x:1,y},{x:size,y}],borderColor:color,borderWidth:2,pointRadius:0,pointHitRadius:0});
   data={datasets:[{label:'포함',data:d.values.map((y,i)=>({x:i+1,y})).filter((_,i)=>!this.s.marked.includes(i)),pointRadius:7,pointHitRadius:10,backgroundColor:blue},{label:'제외',data:d.values.map((y,i)=>({x:i+1,y})).filter((_,i)=>this.s.marked.includes(i)),pointStyle:'crossRot',pointRadius:8,pointHitRadius:10,borderColor:muted,backgroundColor:muted},line(current.mean,'현재 평균',blue),{...line(current.low,'IQR 참고 구간',green),borderDash:[4,4]},{...line(current.high,'IQR 상한',green),borderDash:[4,4]}]};
   options.plugins.legend.labels.filter=item=>item.datasetIndex!==4;
   options.scales.x={min:0,max:size+1,ticks:{color:ink,stepSize:1,callback:v=>v>=1&&v<=size?String(v):''},title:{display:true,text:'관측 순서',color:ink}};
   options.scales.y.min=Math.min(base.min,base.low)-span*.1;options.scales.y.max=Math.max(base.max,base.high)+span*.1;
   options.onClick=(_,elements)=>{const point=elements.find(e=>e.datasetIndex===0||e.datasetIndex===1);if(!point)return;const index=data.datasets[point.datasetIndex].data[point.index].x-1;this.commit(()=>this.mark(index));};
   plugins=[{id:'liveReferenceRange',beforeDatasetsDraw(chart){if(current.low===null)return;const {ctx,chartArea:a,scales:s}=chart,top=Math.max(a.top,s.y.getPixelForValue(current.high)),bottom=Math.min(a.bottom,s.y.getPixelForValue(current.low));if(bottom<=top)return;ctx.save();ctx.globalAlpha=.1;ctx.fillStyle=green;ctx.fillRect(a.left,top,a.width,bottom-top);ctx.restore();}}];
  }
  if(this.id==='missing-values'){
   const categorical=d.values.some(v=>typeof v==='string'),estimated=this.estimated().values;
   if(categorical){type='bar';const labels=[...new Set([...d.values,...estimated].filter(v=>v!==null))];data={labels,datasets:[{label:'관측 원본',data:labels.map(v=>d.values.filter(x=>x===v).length),backgroundColor:green},{label:'처리 후',data:labels.map(v=>estimated.filter(x=>x===v).length),backgroundColor:blue}]};options.scales.y={beginAtZero:true,ticks:{color:ink,precision:0},title:{display:true,text:'빈도',color:ink}};}
   else{
    const explicit=this.s.coordinates.trim()&&this.s.method==='interpolate'&&this.estimated().ordered?this.s.coordinates.split(',').map(Number):null;type=explicit?'scatter':'line';
    const values=explicit?estimated.map((y,i)=>({x:explicit[i],y})):estimated,filled=estimated.map((y,i)=>d.values[i]===null?y:null);
    data={...(explicit?{}:{labels:d.labels||d.values.map((_,i)=>i+1)}),datasets:[{label:'관측값',data:values,showLine:true,borderColor:blue,backgroundColor:blue,pointRadius:d.values.map(v=>v===null?0:5),spanGaps:false,segment:{borderDash:ctx=>d.values[ctx.p0DataIndex]===null||d.values[ctx.p1DataIndex]===null?[5,4]:undefined}},{label:'추정값',data:explicit?filled.map((y,i)=>({x:explicit[i],y})):filled,showLine:false,backgroundColor:red,borderColor:red,pointRadius:7}]};
    options.plugins.tooltip={filter:context=>context.datasetIndex!==0||d.values[context.dataIndex]!==null};
    if(this.s.reveal)data.datasets.push({label:'가림 전 합성값',data:d.values.map((v,i)=>{const y=v===null?d.answers?.[i]??null:v;return explicit?{x:explicit[i],y}:y;}),showLine:true,borderColor:green,backgroundColor:green,borderDash:[4,4],pointRadius:3});
    options.scales.x.title={display:!!explicit,text:explicit?'지정 좌표':'',color:ink};
   }
  }
  if(this.id==='data-visualization'){
   const selected=this.visualType();type=selected==='histogram'?'bar':selected;
   data=d.dataKind==='relationship'?{datasets:[{label:d.title,data:d.points,backgroundColor:blue,pointRadius:5}]}:{labels:d.labels,datasets:[{label:d.unit||d.title,data:d.values,borderColor:blue,backgroundColor:type==='pie'?[blue,green,red,muted,ink]:blue,borderWidth:type==='line'?2:0,barPercentage:selected==='histogram'?1:.8,categoryPercentage:selected==='histogram'?1:.8}]};
   if(type==='pie'){delete options.scales;}else{options.scales.y.beginAtZero=type==='bar';options.scales.x.title={display:true,text:d.xLabel||(d.dataKind==='distribution'?'구간':'항목'),color:ink};options.scales.y.title={display:true,text:d.yLabel||d.unit||'값',color:ink};}
  }
  if(this.id==='ai-classifier-lab'){
   type='scatter';const points=d.points||[],r=this.rule(),xlo=Math.min(0,...points.map(p=>p.x))-1,xhi=Math.max(...points.map(p=>p.x))+1,ylo=Math.min(0,...points.map(p=>p.y))-1,yhi=Math.max(...points.map(p=>p.y))+1;
   data={datasets:['A','B'].map((label,i)=>({label:`자료 ${label} · ${d.labels[label]}`,data:points.filter(p=>p.label===label),backgroundColor:i?red:blue,pointRadius:6}))};
   const t=r.threshold,line=r.axis==='x'?[{x:t,y:ylo},{x:t,y:yhi}]:r.axis==='y'?[{x:xlo,y:t},{x:xhi,y:t}]:r.axis==='sum'?[{x:xlo,y:t-xlo},{x:xhi,y:t-xhi}]:[{x:xlo,y:t+xlo},{x:xhi,y:t+xhi}];
   data.datasets.push({type:'line',label:'분류 경계',data:line,borderColor:green,pointRadius:0});
   options.scales.x={min:xlo,max:xhi,title:{display:true,text:d.xLabel,color:ink},ticks:{color:ink}};options.scales.y={min:ylo,max:yhi,title:{display:true,text:d.yLabel,color:ink},ticks:{color:ink}};
   plugins=[{id:'conceptRegions',beforeDatasetsDraw(chart){const {ctx,chartArea:a,scales:s}=chart;ctx.save();ctx.beginPath();ctx.rect(a.left,a.top,a.width,a.height);ctx.clip();ctx.globalAlpha=.09;for(let x=a.left;x<a.right;x+=8)for(let y=a.top;y<a.bottom;y+=8){ctx.fillStyle=C.predict({x:s.x.getValueForPixel(x+4),y:s.y.getValueForPixel(y+4)},r)==='B'?red:blue;ctx.fillRect(x,y,8,8);}ctx.restore();}}];
  }
  this.chart=new Chart(canvas,{type,data,options,plugins});
 }
 mark(i){this.s.marked=this.s.marked.includes(i)?this.s.marked.filter(n=>n!==i):[...this.s.marked,i];this.s.exclude=true;this.message=`관측 ${i+1} ${this.s.marked.includes(i)?'제외':'다시 포함'} · 평균과 범위 반영` ;}
 change(e){
  const t=e.target;if(t.matches('[data-setting]'))return;
  if(t.dataset.datum){const v=Number(t.value),d=this.sample();if(t.value===''||!Number.isFinite(v)||Math.abs(v)>1e6||d.chartType!=='line'&&d.dataKind!=='relationship'&&v<0){this.message='이 자료에 사용할 수 있는 유한 수치를 입력하세요.';this.render();return;}this.commit(()=>this.s.edits[t.dataset.datum]=v,'입력 수치 변경 · 그래프 다시 표현');return;}
  if(t.dataset.column){this.commit(()=>{const selected=this.s.columns??this.sample().columns.map(c=>c.key);this.s.columns=t.checked?[...selected,t.dataset.column]:selected.filter(c=>c!==t.dataset.column);},'출력 열 변경 · 원본 유지');return;}
  if(t.dataset.filter!==undefined){this.commit(()=>{const f=this.s.filters[Number(t.dataset.filter)];f[t.dataset.prop]=t.value;if(t.dataset.prop==='key'&&!this.sample().rows.some(r=>typeof r[f.key]==='number')&&!['eq','neq','contains'].includes(f.op))f.op='eq';},'조건에 맞는 행을 다시 추출했습니다.');return;}
  if(t.dataset.scope){this.commit(()=>{this.s.scopes[t.dataset.scope]=t.value;},'수신자에게 보이는 정보 변경 · 원본 유지');return;}
  if(t.dataset.cost!==undefined){const value=Number(t.value);if(t.value===''||!Number.isFinite(value)||value<0||value>99){this.message='비용은 0~99의 수치입니다.';this.render();return;}this.commit(()=>this.s.costs[Number(t.dataset.cost)]=value,'현재 경로 비용 재계산 · 이전 확정 내역 유지');return;}
  if(t.dataset.job){const value=Number(t.value),prop=t.dataset.prop;if(!Number.isInteger(value)||(prop==='ticks'&&(value<1||value>20)))return;this.commit(()=>{this.s.jobs.find(j=>j.id===t.dataset.job)[prop]=value;this.s.time=0;},'배치 변경 · 실행 시각 0');return;}
  const field=t.dataset.field;if(!field)return;
  const value=t.type==='checkbox'?t.checked:t.type==='number'?Number(t.value):t.value;
  if(t.type==='number'&&(t.value===''||!Number.isFinite(value)))return;
  this.commit(()=>{
   if(field==='example'){this.s=this.initial(Number(value));this.message='예제 변경';return;}
   if(field==='privacyExample'){this.s=this.initial(Number(value));return;}
   if(field==='searchExample'){this.s.searchExample=Number(value);const ex=searchExamples[this.s.searchExample];this.s.search=C.searchState(ex[1],ex[2]);return;}
   if(field==='searchTarget'){this.s.search=C.searchState(this.s.search.values,value);return;}
   if(field==='rleExample'){this.s.raw={repeated:'AAAAAAAAAAAABBBB',alternating:'ABABABABABAB',mixed:'AAAABBBCCCCD'}[value];this.s.runCount=0;this.s.decodeInput=C.encode(this.s.raw);return;}
   this.s[field]=value;
   if(field==='coreCount'){this.s.coreCount=Number(value);this.s.jobs=this.s.jobs.map(j=>({...j,core:j.core%this.s.coreCount}));this.s.time=0;}
   if(field==='source')this.s.path=[value];if(field==='target')this.s.path=[this.s.source];
   if(field==='period')this.s.period=Math.max(1,Math.min(12,Math.trunc(value)||1));
  },'조건 변경 · 결과 반영');
 }
 operate(action,value,priority){
  if(action==='push'){if(!value?.trim()||!Number.isFinite(priority)||this.s.items.length>=24){this.message='값과 수치 우선순위를 입력하세요. 표시 한도는 24개입니다.';return;}this.s.items.push({value:value.trim().slice(0,20),priority,serial:++this.s.serial});this.message=`${value} 삽입`;return;}
  const index=C.nextIndex(this.s.items,this.s.structure,this.s.priorityOrder),item=this.s.items[index];this.message=item?`${action==='peek'?'조회 · 제거하지 않음':'꺼내기'}: ${item.value}`:'비어 있어 꺼내거나 조회할 항목이 없습니다.';
  if(item&&action==='pop'){this.s.output.push(item.value);this.s.output=this.s.output.slice(-40);this.s.items.splice(index,1);}
 }
 click(e){
  const b=e.target.closest('[data-cl]');if(!b||b.disabled)return;const action=b.dataset.cl,i=Number(b.dataset.index);
  if(action==='example-prev'||action==='example-next'){const select=this.app.querySelector(`select[data-field="${b.dataset.exampleField}"]`);if(!select)return;const index=select.selectedIndex+(action==='example-prev'?-1:1);if(index<0||index>=select.options.length)return;select.selectedIndex=index;this.change({target:select});return;}
  if(action==='save-settings'){this.saveSettings();return;}
  if(action==='undo'||action==='redo'){const from=action==='undo'?this.undo:this.redo,to=action==='undo'?this.redo:this.undo;if(from.length){to.push(structuredClone(this.s));this.s=from.pop();this.message=action==='undo'?'직전 조작 되돌림':'조작 다시 실행';this.save();this.render();}return;}
  if(action==='send'){
   const result=this.route();if(this.s.path.at(-1)!==this.s.target||this.s.path.length<2||!result.valid)return;
   this.commit(()=>{this.s.receipts.push({path:this.s.path.slice(),cost:result.cost,costs:this.s.costs.slice()});this.s.receipts=this.s.receipts.slice(-30);this.s.path=[this.s.source];},`전송 기록 확정 · 비용 ${fmt(result.cost)} · 수정·취소 불가`,true);return;
  }
  if(action==='raw'){
   const raw=this.app.querySelector('[data-entry=raw]').value.toUpperCase();if(!/^[A-Z]{1,64}$/.test(raw)){this.message='원문은 A~Z 대문자 1~64개입니다.';this.render();return;}
   this.commit(()=>{this.s.raw=raw;this.s.runCount=0;this.s.decodeInput=C.encode(raw);},'원문 변경');return;
  }
  const value=this.app.querySelector('[data-entry=value]')?.value,priority=Number(this.app.querySelector('[data-entry=priority]')?.value||0);
  this.commit(()=>{
   if(action==='reset'){const receipts=this.s.receipts;this.s=this.initial(this.s.example);if(this.id==='network-routing')this.s.receipts=receipts;this.message='실험 조건 초기화';}
   if(action==='mark'&&i>=0&&i<this.sample().values.length)this.mark(i);
   if(action==='include-all'){this.s.marked=[];this.s.exclude=true;this.message='모든 관측을 다시 포함했습니다.';}
   if(['push','pop','peek'].includes(action))this.operate(action,value,priority);
   if(action==='operation'){const op=C.parseOperation(this.operations()[this.s.operation]||'');if(op){this.operate(op.action,op.value,op.priority);this.s.operation++;}}
   if(action==='search-step'){this.s.search=C.searchStep(this.s.search);const d=this.s.search,last=d.trace.at(-1);this.message=last?`${last.value} ${last.relation} ${d.target} · ${last.next}`:'';}
   if(action==='restart-search')this.s.search=C.searchState(this.s.search.values,this.s.search.target);
   if(action==='route'){const head=this.s.path.at(-1),node=b.dataset.id;if(head!==this.s.target&&!this.s.path.includes(node)&&C.edges.some(edge=>edge.includes(head)&&edge.includes(node)))this.s.path.push(node);}
   if(action==='route-back'&&this.s.path.length>1)this.s.path.pop();if(action==='route-cancel')this.s.path=[this.s.source];
   if(action==='run-step')this.s.runCount=Math.min(C.runs(this.s.raw).length,this.s.runCount+1);
   if(action==='run-all')this.s.runCount=C.runs(this.s.raw).length;if(action==='run-reset')this.s.runCount=0;
   if(action==='distribute'){this.s.jobs=this.s.jobs.map((j,i)=>({...j,core:i%this.s.coreCount}));this.s.time=0;}
   if(action==='rewind')this.s.time=0;
   if(action==='tick')this.s.time=Math.min(C.schedule(this.s.jobs,this.s.coreCount).duration,this.s.time+1);
   if(action==='finish')this.s.time=C.schedule(this.s.jobs,this.s.coreCount).duration;
  },'',this.id==='network-routing'&&action==='reset');
 }
 manage(){this.app.innerHTML=`<div class="cl-settings ojp-workspace__section">${Object.values(this.cfg.activities).map(a=>`<label><span><strong>${h(a.title)}</strong><small> · ${h(a.category)}</small></span><input type="checkbox" data-setting="${h(a.id)}" ${a.open?'checked':''} aria-label="${h(a.title)} 공개"></label>`).join('')}</div>`;}
 async saveSettings(){
  if(this.settingsSave.disabled)return;
  const closed=[...this.app.querySelectorAll('[data-setting]')].filter(e=>!e.checked).map(e=>e.dataset.setting);
  this.settingsSave.disabled=true;this.app.inert=true;this.settingsStatus.textContent='저장 중';
  try{
   const response=await fetch(this.cfg.restUrl+'/settings',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-WP-Nonce':this.cfg.nonce},body:JSON.stringify(Number.isInteger(this.cfg.school)?{closed,school:this.cfg.school}:{closed})}),data=await response.json();
   if(!response.ok)throw Error(data.message||'설정을 저장하지 못했습니다.');
   this.cfg.activities=data.activities;this.settingsDirty=false;this.manage();
   const banner=this.root.querySelector('[data-cl-fork-banner]');if(banner&&typeof data.bannerHtml==='string')banner.innerHTML=data.bannerHtml;
   this.settingsStatus.textContent=data.target==='teacher'?'내 버전으로 저장 완료':(data.target==='school'?'학교 기본값으로 저장 완료':'공개 설정 저장 완료');
  }catch(e){this.settingsStatus.textContent=e.message+' 선택을 확인하고 다시 저장하세요.';}
  finally{this.settingsSave.disabled=false;this.app.inert=false;}
 }
}
const init=()=>document.querySelectorAll('[data-concept-lab]').forEach(root=>{if(!root.__ConceptLab){if(!C){root.querySelector('[data-cl-app]').textContent='체험 자료를 불러오지 못했습니다. 페이지를 새로 고쳐 주세요.';return;}new Lab(root);}});
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
})();
