(function(g){
 'use strict';
 var states={draft:'작성 중',validated:'검토 완료',open:'제출 중',closed:'제출 마감',archived:'보관',submitted:'평가 대기',confirmed:'평가 확정 · 비공개',released:'학생 공개'},pageSequence=0;
 // D-015: the standard seven teacher phases. The list is not a phase; 결과 공개 is the 보고서 phase's primary command.
 var workflow=[['criteria','평가 기준'],['author','활동 설계'],['review','검토'],['assignment','배포'],['submissions','제출 현황'],['assessment','평가'],['report','보고서']];
 var listViews=[['sheets','작업본'],['deployments','배포본'],['archive','보관']];
 var stateBadges={draft:'',validated:'info',open:'success',closed:'',submitted:'warning',confirmed:'info',released:'success',archived:''};
 function trapFocus(d){
  d.addEventListener('keydown',function(event){
   if(event.key!=='Tab'||event.target.closest('dialog')!==d)return;
   var focusable=Array.from(d.querySelectorAll('button,a[href],input,select,textarea,[tabindex],iframe,summary')).filter(function(n){return n.tabIndex>=0&&!n.matches(':disabled')&&!n.closest('[hidden],[inert]')&&n.getClientRects().length;});
   if(!focusable.length){event.preventDefault();d.tabIndex=-1;d.focus({preventScroll:true});return;}
   var first=focusable[0],last=focusable[focusable.length-1];
   if(event.shiftKey&&document.activeElement===first){event.preventDefault();last.focus({preventScroll:true});}
   else if(!event.shiftKey&&document.activeElement===last){event.preventDefault();first.focus({preventScroll:true});}
  });
 }
 function badge(text,tone){return el('span',text,'ojp-badge'+(tone?' ojp-badge--'+tone:''));}
 // D-016: the feedback bundle, in the standard order and with the standard titles.
 var bundleFields=[['feedback','피드백'],['strengths','잘한 점'],['next','다음에 해볼 것'],['overall','종합 의견']];
 function joinText(list){return (list||[]).map(function(v){return typeof v==='string'?v:'';}).filter(Boolean).join('\n');}
 /** AI drafts fill the four fields; criterion notes are summarized into 피드백 as before. */
 function aiBundle(r){
  var criteria=r.criteria||[];
  return {feedback:joinText([r.summary||''].concat(criteria.map(function(c){return c.feedback||'';}))),
   strengths:joinText(Array.isArray(r.strengths)?r.strengths:criteria.map(function(c){return c.strength||c.strengths||'';})),
   next:joinText(Array.isArray(r.next_steps)?r.next_steps:criteria.map(function(c){return c.next||c.next_step||'';})),
   overall:typeof r.overall_feedback==='string'?r.overall_feedback:typeof r.overall==='string'?r.overall:''};
 }
 function feedbackApproved(review){return !!review&&review.feedbackApproved!==false;}
 // Same behaviour as the platform S1 filter, which only initialises markup present at page load.
 function taskFilter(bar){
  var list=bar.nextElementSibling;if(!list||!list.hasAttribute('data-ojp-task-list'))return;
  var empty=list.nextElementSibling&&list.nextElementSibling.hasAttribute('data-ojp-task-empty')?list.nextElementSibling:null,cards=Array.from(list.querySelectorAll('[data-ojp-task-state]')),chips=Array.from(bar.querySelectorAll('[data-ojp-task-filter]'));
  function count(key){return cards.filter(function(c){return key==='all'||c.dataset.ojpTaskState===key;}).length;}
  function select(key){var shown=0;cards.forEach(function(c){var on=key==='all'||c.dataset.ojpTaskState===key;c.hidden=!on;if(on)shown++;});chips.forEach(function(chip){chip.setAttribute('aria-pressed',String(chip.dataset.ojpTaskFilter===key));});if(empty)empty.hidden=shown>0;}
  chips.forEach(function(chip){var n=chip.querySelector('[data-ojp-task-count]');if(n)n.textContent=String(count(chip.dataset.ojpTaskFilter));chip.addEventListener('click',function(){select(chip.dataset.ojpTaskFilter);});});
  bar.hidden=false;select(['todo','submitted','result'].filter(function(k){return count(k)>0;})[0]||'all');
 }
 function el(tag,text,cls){var n=document.createElement(tag);if(text!==undefined)n.textContent=text;if(cls)n.className=cls;var role={button:'ojp-button',input:'ojp-input',select:'ojp-select',textarea:'ojp-textarea'}[tag];if(role)n.classList.add(role);return n;}
 function field(name,control){var n=el('label',undefined,'ojpc-field');n.append(el('span',name),control);return n;}
 function input(value,type){var n=el(type==='textarea'?'textarea':'input');if(type!=='textarea')n.type=type||'text';else n.rows=4;if(/^(checkbox|radio|range|file|hidden)$/.test(n.type))n.classList.remove('ojp-input');n.value=value===undefined?'':value;return n;}
 function board(row){return row.board==='arduino-uno'?'Arduino Uno R3':'micro:bit';}
 function teacherLink(text,scope,id,view){
  var link=el('a',text),url=new URL(location.href);
  ['sheet_id','deployment_id','view'].forEach(function(key){url.searchParams.delete(key);});
  url.searchParams.set(scope+'_id',String(id));url.searchParams.set('view',view);link.href=url.href;return link;
 }
 function Page(root){this.root=root;this.config=JSON.parse(root.dataset.config);this.teacher=this.config.mode==='teacher';this.content=root.querySelector('[data-pc-content]');this.status=root.querySelector('[data-pc-status]');this.busy=false;this.app=null;this.dialog=null;this.tab='sheets';this.before=0;this.pageId=++pageSequence;}
 Page.prototype.api=async function(path,body){var controller=new AbortController(),timer=setTimeout(function(){controller.abort();},/\/(submit|compile|validate)$/.test(path)?90000:20000);try{var r=await fetch(this.config.restUrl+path,{method:body?'POST':'GET',credentials:'same-origin',headers:{'X-WP-Nonce':this.config.nonce,'Content-Type':'application/json'},body:body?JSON.stringify(body):undefined,cache:'no-store',signal:controller.signal}),j=await r.json();if(!r.ok){var failure=Error(j.message||'요청을 처리하지 못했습니다.');failure.status=r.status;throw failure;}return j;}catch(e){if(controller.signal.aborted)throw Error('서버 응답 시간이 초과되었습니다. 제출 내역을 확인한 뒤 같은 내용으로 다시 시도하세요.');throw e;}finally{clearTimeout(timer);}};
 Page.prototype.run=async function(fn){if(this.busy)return;this.busy=true;this.root.setAttribute('aria-busy','true');try{await fn();}catch(e){this.status.textContent=e.message;if(this.dialog){var msg=this.dialog.querySelector('[data-pc-error]');msg.textContent=e.message;msg.focus();}}finally{this.busy=false;this.root.removeAttribute('aria-busy');}};
 Page.prototype.button=function(text,fn,primary){var self=this,n=el('button',text,'ojp-button'+(primary?' ojp-button--primary':''));n.type='button';n.addEventListener('click',function(){self.run(fn);});return n;};
 Page.prototype.reset=function(){if(this.participationController){this.participationController.destroy();this.participationController=null;}if(this.app){this.app.destroy();this.app=null;}this.clearItem();this.content.replaceChildren();this.status.textContent='';};
 // D-011: the page header stays visible. Inside one item it gets a back link and the item's stage bar (data-ojp-item-nav)
 // sits right after it, replacing the list segments the platform drew there; reset() restores the list header.
 Page.prototype.pageHeader=function(){return this.root.querySelector(':scope > .ojp-page-header,:scope > .ojp-addon-workbench > .ojp-page-header');};
 Page.prototype.clearItem=function(){
  var header=this.pageHeader();if(!header)return;header.hidden=false;
  var trail=header.querySelector('[data-pc-trail]');if(trail){var name=trail.querySelector('h1');name.removeAttribute('aria-current');trail.replaceWith(name);}
  header.querySelectorAll('[data-pc-item]').forEach(function(n){n.remove();});
  var h1=header.querySelector('h1');if(h1&&this.baseTitle!==undefined)h1.textContent=this.baseTitle;
  this.root.querySelectorAll(':scope > [data-pc-item-nav]').forEach(function(n){n.remove();});
  var bar=this.root.querySelector(':scope > .ojp-local-nav-bar');if(bar)bar.hidden=false;
 };
 Page.prototype.headerActions=function(nodes){var header=this.pageHeader();if(!header||!nodes||!nodes.length)return false;var box=el('div',undefined,'ojp-workspace__actions');box.dataset.pcItem='';box.append.apply(box,nodes);header.append(box);return true;};
 Page.prototype.stateLabel=function(state){return states[state]||state;};
 Page.prototype.remember=function(id,stage){
  if(!this.teacher)return;var url=new URL(location.href);url.searchParams.delete('sheet_id');url.searchParams.delete('deployment_id');url.searchParams.delete('view');
  if(id){url.searchParams.set('deployment_id',id);url.searchParams.set('view',stage);}
  history.replaceState(history.state,'',url);
 };
 Page.prototype.section=function(title,description){
  var section=el('section',undefined,'ojpc-section ojp-workspace__section'),heading=el('div',undefined,'ojpc-section-heading ojp-workspace__section-heading'),body=el('div',undefined,'ojpc-section-body ojp-workspace__section-body');
  heading.append(el('h2',title));if(description)heading.append(el('p',description,'ojpc-state'));section.append(heading,body);section.heading=heading;section.body=body;return section;
 };
 Page.prototype.workflowHeader=function(options){
  options=options||{};var itemView=options.stage!=='list';this.root.classList.toggle('ojpc-project-open',itemView);
  var self=this,header=this.pageHeader(),meta=el('div',undefined,'ojpc-workflow-meta');
  if(!header){header=el('header',undefined,'ojp-page-header');header.append(el('div'));this.content.append(header);}
  var heading=header.querySelector(':scope > div')||header,h1=heading.querySelector('h1');
  if(!h1){h1=el('h1');heading.append(h1);}if(this.baseTitle===undefined)this.baseTitle=h1.textContent;h1.textContent=options.title||'피지컬 컴퓨팅 평가';
  // D-015: one back link naming the list above the title; no breadcrumb trail.
  var backLabel=options.backLabel||'평가 목록',back=el('a',undefined,'ojp-back-link'),arrow=el('span','←');arrow.setAttribute('aria-hidden','true');back.append(arrow,' '+backLabel);back.href=location.pathname+location.search;back.dataset.pcItem='';
  if(this.teacher){
   header.dataset.pcTeacherHeading='';
   var backUrl=new URL(location.href);['sheet_id','deployment_id','view'].forEach(key=>backUrl.searchParams.delete(key));
   if(this.selectedDeployment&&/제출 현황$/.test(backLabel)){backUrl.searchParams.set('deployment_id',this.selectedDeployment.id);backUrl.searchParams.set('view','receipts');}
   else if(this.selectedDeployment&&backLabel==='보고서'){backUrl.searchParams.set('deployment_id',this.selectedDeployment.id);backUrl.searchParams.set('view','report');}
   else if(this.tab==='deployments'||this.tab==='archive')backUrl.searchParams.set('view',this.tab);
   back.href=backUrl.href;
  }
  back.addEventListener('click',function(event){if(event.button||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;event.preventDefault();self.run(options.onBack||function(){return self.home();});});
  var trail=null;
  if(options.stage!=='list')heading.insertBefore(back,h1.parentNode===heading?h1:heading.firstChild);
  if(options.state){var badge=el('span',options.state,'ojpc-status-badge'),stateKey=Object.keys(states).find(function(key){return states[key]===options.state;});if(stateKey)badge.dataset.state=stateKey;meta.append(badge);}
  if(options.subtitle)meta.append(el('span',options.subtitle,'ojpc-state'));
  if(meta.childNodes.length){meta.dataset.pcItem='';(trail||h1).after(meta);}
  if(this.teacher){
   this.root.classList.add('ojpc-teacher-assessment');
   var controls=(options.actions||[]).slice();
   if(!this.root.querySelector('[data-ojp-assessment-width]')){
    var width=this.button('넓게 보기',function(){var wide=self.root.dataset.ojpLayout!=='wide';if(wide)self.root.dataset.ojpLayout='wide';else delete self.root.dataset.ojpLayout;width.setAttribute('aria-pressed',String(wide));});
    width.classList.add('ojp-assessment-width');width.setAttribute('aria-pressed',String(this.root.dataset.ojpLayout==='wide'));controls.push(width);
   }
   this.headerActions(controls);
  }else if(options.actions&&options.actions.length)this.headerActions(options.actions);
  var stages=el('nav',undefined,'ojp-tabs ojp-assessment-steps'),destinations=options.destinations||{},completed=options.complete||[];
  if(this.teacher)stages.dataset.ojpTeacherPhases='v1';else stages.classList.add('ojpc-workflow-stages');
  var selected=this.teacher&&this.selectedDeployment;
  if(!selected&&options.sheetId){
   ['submissions','assessment','report'].forEach(function(key){destinations[key]=()=>self.sheet(options.sheetId,'assignment',key);});
  }
  if(itemView&&selected){
   function go(fn){return options.guard?options.guard(fn):fn();}
   if(selected.sheet)for(var key of ['criteria','author','review','assignment']){if(!destinations[key])destinations[key]=((k)=>()=>go(()=>self.sheet(selected.sheet,k)))(key);}
   if(!destinations.submissions)destinations.submissions=()=>go(()=>self.deployment(selected.id));
   if(!destinations.assessment)destinations.assessment=()=>go(()=>self.deployment(selected.id,0,'assessment'));
   if(!destinations.report)destinations.report=()=>go(()=>self.report(selected.id));
  }
  stages.setAttribute('aria-label','평가 단계');stages.dataset.assessmentSteps='';
  function setStage(key){Array.from(stages.children).forEach(function(item){var current=item.dataset.stage===key;item.toggleAttribute('data-current',current);if(current)item.setAttribute('aria-current','step');else item.removeAttribute('aria-current');});}
  if(itemView&&!options.hideStages){stages.id='pc-assessment-stages-'+this.pageId;workflow.forEach(function(step,index){
   var navigate=destinations[step[0]],item=navigate?self.button(step[1],async function(){await navigate();if(!self.dialog?.open){var current=self.root.querySelector('[data-assessment-steps] [aria-current="step"]');if(current)current.focus({preventScroll:true});}}):el('button');
   item.dataset.stage=step[0];
   if(self.teacher){item.className='ojp-tab';item.textContent=step[1];}
   else{var number=el('span',String(index+1),'ojpc-stage-index ojp-step-index');number.setAttribute('aria-hidden','true');item.classList.add('ojpc-workflow-stage','ojp-tab');item.replaceChildren(number,el('span',step[1],'ojpc-stage-label'));}
   item.type='button';item.setAttribute('aria-label',step[1]);if(!navigate&&step[0]!==options.stage){item.disabled=true;item.dataset.disabled='';item.setAttribute('aria-disabled','true');var reason=el('small',step[0]==='assignment'&&destinations.author?'검토 완료 후':index<=4?'평가 작업본에서':'해당 배포·제출에서','ojphysical-visually-hidden');item.title=reason.textContent;reason.id=stages.id+'-'+step[0];item.setAttribute('aria-describedby',reason.id);item.append(reason);}
   if(completed.includes(step[0]))item.dataset.complete='';stages.append(item);
  });setStage(options.stage||'criteria');
   stages.dataset.pcItemNav='';stages.setAttribute('data-ojp-item-nav','');(header.closest('.ojp-addon-workbench')||header).after(stages);
   var current=stages.querySelector('[aria-current="step"]');
   if(this.teacher&&current&&stages.scrollWidth>stages.clientWidth)stages.scrollLeft+=current.getBoundingClientRect().left-stages.getBoundingClientRect().left-(stages.clientWidth-current.offsetWidth)/2;
  }
  var bar=this.root.querySelector(':scope > .ojp-local-nav-bar');if(bar)bar.hidden=itemView;
  return{header:header,stages:stages,setStage:setStage};
 };
 Page.prototype.confirmLeave=async function(){
  var self=this;if(!this.app||!this.app.dirty)return true;
  return new Promise(function(resolve){var body=el('div'),leave=el('button','초안은 이 브라우저에 보관하고 나가기'),stay=el('button','계속 작성');body.append(el('p','아직 제출하지 않은 코드와 설명이 있습니다. 이 브라우저의 초안을 보관한 채 나갈 수 있습니다.'),leave,stay);[leave,stay].forEach(function(b){b.type='button';b.className='ojp-button';});var decided=false,d=self.modal('작성 중인 과제',body);leave.onclick=function(){decided=true;self.app.dirty=false;d.close();resolve(true);};stay.onclick=function(){d.close();};d.addEventListener('close',function(){if(!decided)resolve(false);});});
 };
 Page.prototype.readReference=async function(file,sheet){
  if(file.size>262144)throw Error('기준 코드는 256 KiB 이하 파일로 가져오세요.');var text=await file.text(),project;
  if(/\.ino$/i.test(file.name)){if(sheet.exercise.board!=='arduino-uno')throw Error('micro:bit 기준 코드는 .ts 또는 프로젝트 JSON을 사용하세요.');project={name:'기준 코드',board:'arduino-uno',files:{'sketch.ino':text}};}
  else if(/\.ts$/i.test(file.name)){if(sheet.exercise.board==='arduino-uno')throw Error('Uno 기준 코드는 .ino 또는 프로젝트 JSON을 사용하세요.');project=JSON.parse(JSON.stringify(sheet.exercise.starterProject));project.files['main.ts']=text;}
  else project=JSON.parse(text);return g.OJPhysicalComputing.canonicalProject(project);
 };
 Page.prototype.modal=function(title,body,options){options=options||{};
  var self=this,previous=document.activeElement,d=el('dialog',undefined,'ojpc-dialog'),heading=el('h2',title),error=el('p',undefined,'ojpc-dialog-error'),close=el('button','닫기');close.type='button';close.className='ojp-button';close.onclick=function(){d.close();};this.modalSequence=(this.modalSequence||0)+1;heading.id='ojpc-modal-heading-'+this.modalSequence;d.setAttribute('aria-labelledby',heading.id);error.dataset.pcError='';error.setAttribute('role','alert');error.tabIndex=-1;
  if(options.persistent){var header=el('header',undefined,'ojpc-dialog-header'),content=el('div',undefined,'ojpc-dialog-body');header.append(heading,close);content.append(body,error);d.classList.add('ojpc-dialog--structured');d.append(header,content);}
  else if(options.structured===false)d.append(heading,body,error,close);
  else{var header=el('header',undefined,'ojpc-dialog-header'),content=el('div',undefined,'ojpc-dialog-body'),footer=el('footer',undefined,'ojpc-dialog-footer'),actions=Array.from(body.children).find(function(n){return n.classList.contains('ojpc-actions');});header.append(heading);content.append(body,error);footer.append(close);if(actions)footer.append(actions);d.classList.add('ojpc-dialog--structured');d.append(header,content,footer);}
  this.root.append(d);this.dialog=d;
  trapFocus(d);
  d.addEventListener('close',function(){if(!options.persistent)d.remove();if(self.dialog===d)self.dialog=null;if(previous&&previous.isConnected)previous.focus();});d.showModal();return d;
 };
 Page.prototype.row=function(title,detail,action){var r=el('div',undefined,'ojpc-row'),text=el('div',undefined,'ojpc-row-title');text.append(el('strong',title),el('div',detail,'ojpc-state'));r.append(text);if(action)r.append(action);return r;};
 Page.prototype.pager=function(page,load){var self=this,bar=el('div',undefined,'ojpc-toolbar');if(this.before)bar.append(this.button('처음 목록',function(){self.before=0;return load();}));if(page.nextBeforeId)bar.append(this.button('다음 20개',function(){self.before=page.nextBeforeId;return load();}));return bar;};
 Page.prototype.home=async function(){
  if(!await this.confirmLeave())return;
  this.reset();
  var self=this,teacher=this.teacher,panel=el('section',undefined,'ojpc-assessment-list');
  panel.id='ojpc-assessment-list-'+this.pageId;
  if(!teacher)return this.taskCards(panel);
  this.selectedDeployment=null;var address=new URL(location.href);
  ['sheet_id','deployment_id','view'].forEach(key=>address.searchParams.delete(key));
  if(this.tab!=='sheets')address.searchParams.set('view',this.sheetFilter&&this.tab==='deployments'?'receipts':this.tab);
  if(this.sheetFilter&&this.tab==='deployments')address.searchParams.set('sheet_id',this.sheetFilter);
  history.replaceState(history.state,'',address);
  this.workflowHeader({title:'평가',stage:'list'});
  // D-015 T1: one list with 상태·그룹 filters instead of the former 작업본/배포·제출/보관 tabs (same REST views).
  var deployments=this.tab==='deployments',toolbar=el('div',undefined,'ojp-filter-bar ojpc-list-toolbar'),filters=el('div',undefined,'ojpc-list-filters'),actions=el('div',undefined,'ojpc-list-actions');
  toolbar.dataset.assessmentToolbar='';filters.setAttribute('role','group');filters.setAttribute('aria-label','평가 목록 필터');
  var search=input(this.listSearch||'','search');search.classList.add('ojp-input');search.placeholder='제목 또는 그룹';search.setAttribute('aria-label','평가 검색');
  var view=el('select',undefined,'ojp-select'),group=el('select',undefined,'ojp-select'),anyGroup=el('option','모든 그룹');
  view.setAttribute('aria-label','상태');view.dataset.pcListView='';listViews.forEach(function(p){var o=el('option',p[1]);o.value=p[0];view.append(o);});view.value=this.tab;
  group.setAttribute('aria-label','그룹');group.dataset.pcListGroup='';anyGroup.value='';group.append(anyGroup);group.hidden=!deployments;
  view.addEventListener('change',function(){
   var next=view.value;if(self.busy){view.value=self.tab;return;}
   self.run(async function(){self.tab=next;self.before=0;self.sheetFilter=null;self.listGroup='';await self.home();var again=self.content.querySelector('[data-pc-list-view]');if(again)again.focus({preventScroll:true});});
  });
  function filterList(){
   self.listSearch=search.value;self.listGroup=group.value;var term=search.value.trim().toLocaleLowerCase();
   panel.querySelectorAll('[data-pc-list-key]').forEach(function(item){item.hidden=!item.dataset.pcListKey.includes(term)||!!group.value&&item.dataset.pcListGroup!==group.value;});
  }
  search.addEventListener('input',filterList);group.addEventListener('change',filterList);
  if(this.tab==='sheets'){var create=this.button('새 평가',function(){return self.create();},true);if(!this.headerActions([create]))actions.append(create);}
  actions.append(this.button('새로고침',function(){return self.home();}));
  if(this.tab==='sheets'&&window.OJAssessmentShare)actions.append(this.button('평가 업로드',function(){return window.OJAssessmentShare.upload('oj-physical-sheet');}));
  filters.append(search,view,group);toolbar.append(filters,actions);this.content.append(toolbar,panel);
  if(this.sheetFilter&&deployments)panel.append(el('h2','평가지 #'+this.sheetFilter+' · 배포별 제출'));
  var page=await this.api((deployments?'teacher/assessments/deployments':'teacher/assessments')+'?beforeId='+this.before+(this.sheetFilter&&deployments?'&sheet_id='+this.sheetFilter:'')+(this.tab==='archive'?'&view=archive':''));
  if(!page.items.length){panel.append(el('p',this.tab==='archive'?'보관된 평가가 없습니다.':this.tab==='sheets'?'새 평가를 만들어 과제와 기준을 설정하세요.':'이 페이지에 표시할 배포가 없습니다.','ojpc-empty-state'));panel.append(this.pager(page,function(){return self.home();}));return;}
  var wrap=el('div',undefined,'ojp-table-wrap ojpc-list-table'),table=el('table',undefined,'ojp-table'),head=table.createTHead().insertRow(),rows=table.createTBody(),groups=new Map();
  (deployments?['평가','그룹','상태','진행','제출','관리']:['평가','보드','상태','제출','관리']).forEach(function(t){var th=el('th',t);th.scope='col';head.append(th);});
  page.items.forEach(function(row){
   var tr=rows.insertRow(),title=tr.insertCell(),counts=row.receiptSummary,stateKey=row.state==='archived'?'archived':row.state,manage;
   title.append(teacherLink(row.title,deployments?'deployment':'sheet',row.id,'overview'));
   if(deployments){
    var target=tr.insertCell(),group_id=Number(row.group_id),class_id=Number(row.class_id),key=group_id>0?'g'+group_id:'c'+class_id,name=self.groupName(row);
    title.append(el('small',board(row),'ojpc-state'));
    if(group_id>0)target.textContent=name;else if(class_id>0)target.append(badge('이전 수업 대상'),' '+name);else target.textContent='-';
    if(group_id>0||class_id>0)groups.set(key,group_id>0?name:'이전 수업 대상 · '+name);
    tr.dataset.pcListGroup=key;tr.dataset.pcListKey=(row.title+' '+name).toLocaleLowerCase();
   }else{tr.insertCell().textContent=board(row);tr.dataset.pcListKey=row.title.toLocaleLowerCase();}
   tr.insertCell().append(badge(stateKey==='archived'?'보관':states[row.state]||row.state,stateBadges[stateKey]));
   if(deployments)tr.insertCell().textContent=self.schedule(row);
   var receipts=tr.insertCell();
   if(counts)receipts.append(teacherLink('제출 '+counts.count+'건',counts.deployment?'deployment':'sheet',counts.deployment||row.id,'receipts'));
   else receipts.append(deployments?teacherLink('제출 현황','deployment',row.id,'receipts'):teacherLink('배포별 제출 보기','sheet',row.id,'receipts'));
   manage=el('div',undefined,'ojpc-row-actions');tr.insertCell().append(manage);
   if(!deployments&&window.OJAssessmentShare)manage.append(self.button('평가 다운로드',function(){return window.OJAssessmentShare.download('oj-physical-sheet',String(row.id));}));
   if(!deployments)manage.append(self.button(row.state==='archived'?'복원':'보관',function(){return self.archiveSheet(row);}));
   if(deployments)manage.append(self.button(row.state==='archived'?'보관 해제':'평가 보관',function(){return self.archiveDeployment(row);}));
   if(deployments&&row.state==='open')manage.append(self.stopControl(row,function(){return self.home();}));
  });
  groups.forEach(function(label,key){var o=el('option',label);o.value=key;group.append(o);});
  if(this.listGroup&&groups.has(this.listGroup))group.value=this.listGroup;
  wrap.append(table);panel.append(wrap);filterList();panel.append(this.pager(page,function(){return self.home();}));
 };
 /** D-015 S1: learner task cards (할 일 · 제출함 · 결과 · 전체). The learner list API exposes only the deployment state. */
 Page.prototype.taskCards=async function(panel){
  var self=this;this.content.append(panel);
  var page=await this.api('assessments/deployments?beforeId='+this.before);
  if(!page.items.length){panel.append(el('p',page.nextBeforeId?'이 페이지에 표시할 평가가 없습니다. 다음 페이지를 확인하세요.':'배포된 평가가 없습니다. 그룹 참여 상태를 확인하세요.','ojpc-empty-state'));panel.append(this.pager(page,function(){return self.home();}));return;}
  var filter=el('div',undefined,'ojp-task-filter'),list=el('ul',undefined,'ojp-task-cards'),empty=el('p','이 구분에 해당하는 활동이 없습니다.','ojp-task-empty');
  filter.setAttribute('role','group');filter.setAttribute('aria-label','활동 구분');filter.hidden=true;filter.dataset.ojpTaskFilters='';
  list.setAttribute('aria-label','내 평가');list.dataset.ojpTaskList='';empty.hidden=true;empty.dataset.ojpTaskEmpty='';
  [['todo','할 일'],['submitted','제출함'],['result','결과'],['all','전체']].forEach(function(p){var chip=el('button',p[1]+' ','ojp-task-filter__chip'),count=el('span');chip.type='button';chip.dataset.ojpTaskFilter=p[0];chip.setAttribute('aria-pressed','false');count.dataset.ojpTaskCount='';chip.append(count);filter.append(chip);});
  page.items.forEach(function(row){
   var open=row.state==='open',card=el('li',undefined,'ojp-task-card'),foot=el('div',undefined,'ojp-task-card__foot'),link=el('a',open?'열기':'내 결과 보기','ojp-button ojp-button--small ojp-button--primary'),url=new URL(location.href);
   card.dataset.ojpTaskState=open?'todo':'result';url.searchParams.set('deployment_id',row.id);link.href=url.href;
   link.addEventListener('click',function(event){if(event.button||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;event.preventDefault();self.run(function(){return self.deployment(row.id);});});
   foot.append(link);card.append(badge(open?'제출 중':'제출 마감',open?'info':'success'),el('h3',row.title),el('p',board(row)+' · '+(open?'교사가 마감할 때까지 제출':'제출 마감')),foot);list.append(card);
  });
  panel.append(filter,list,empty,this.pager(page,function(){return self.home();}));taskFilter(filter);
 };
 Page.prototype.archiveSheet=function(row){
  var self=this,archive=row.state!=='archived',verb=archive?'보관':'복원',body=el('div'),actions=el('div',undefined,'ojpc-actions');
  body.append(el('p',row.title+' · 작업본을 '+verb+'합니다. 기존 배포와 학생 제출은 변경하지 않습니다.'),actions);
  actions.append(this.button(verb+' 확인',async function(){await self.api('teacher/assessments/'+row.id+'/archive',{revision:row.revision,archived:archive});d.close();await self.home();},true));
  var d=this.modal('작업본 '+verb,body);
 };
 Page.prototype.archiveDeployment=function(row,refresh){
  var self=this,archive=row.state!=='archived',verb=archive?'보관':'보관 해제',body=el('div'),actions=el('div',undefined,'ojpc-actions');
  body.append(el('p',row.title+' · 배포 #'+row.id+(archive?'를 학생 목록·원문·공개 결과에서 숨깁니다. 교사 제출·채점 기록은 유지합니다.':'의 원래 제출 상태와 학생 공개 설정을 복원합니다. 미공개 결과는 계속 숨겨집니다.')),actions);
  actions.append(this.button(verb+' 확인',async function(){await self.api('teacher/assessments/deployments/'+row.id+'/archive',{revision:row.revision,archived:archive});d.close();await(refresh?refresh():self.home());},true));
  var d=this.modal('배포 평가 '+verb,body);
 };
 Page.prototype.schedule=function(row){return (row.created_at?'시작 '+row.created_at+' UTC · ':'')+(row.state==='archived'?'학생에게 숨김':row.state==='closed'?'제출 마감':'즉시 시작 · 교사 마감');};
 Page.prototype.stopControl=function(row,refresh){
  var self=this;return this.button('제출 마감',function(){
   var body=el('div'),actions=el('div',undefined,'ojpc-actions');body.append(el('p',(self.targetLabel(row)||row.title)+' · 배포 #'+row.id+'의 제출을 마감합니다. 기존 제출의 평가와 공개는 계속할 수 있습니다.'),actions);
   actions.append(self.button('마감',async function(){await self.api('teacher/assessments/deployments/'+row.id+'/close',{revision:row.revision});d.close();await refresh();},true));var d=self.modal('제출 마감',body);
  });
 };
 Page.prototype.deploymentList=async function(sheet,body,before,intent){
  var self=this,page=await this.api('teacher/assessments/deployments?sheet_id='+sheet+'&beforeId='+(before||0));
  body.replaceChildren();body.append(this.button('새로고침',function(){return self.deploymentList(sheet,body,before,intent);}));
  page.items.forEach(function(r){var item=self.row(self.targetLabel(r)+' · 배포 #'+r.id,self.schedule(r));
   item.append(teacherLink(r.receiptSummary?'제출 '+r.receiptSummary.count+'건':'제출 현황','deployment',r.id,'receipts'));
   if(intent&&intent!=='submissions')item.append(teacherLink(({assessment:'평가 열기',report:'보고서 열기',release:'결과 공개 열기'})[intent],'deployment',r.id,intent));
   if(r.state==='open')item.append(self.stopControl(r,function(){return self.deploymentList(sheet,body,before,intent);}));
   body.append(item);
  });
  if(!page.items.length)body.append(el('p','이 페이지에 표시할 배포가 없습니다.','ojpc-empty-state'));
  if(before)body.append(this.button('처음 배포',function(){return self.deploymentList(sheet,body,0,intent);}));
  if(page.nextBeforeId)body.append(this.button('다음 배포',function(){return self.deploymentList(sheet,body,page.nextBeforeId,intent);}));
 };
 Page.prototype.overview=async function(id,deployed){
  var self=this,row=await this.api('teacher/assessments/'+(deployed?'deployments/':'')+id),sheet=deployed?row.data.sheet:row.data,ex=sheet.exercise;
  this.reset();this.tab=deployed?'deployments':'sheets';
  var dest={};
  if(!deployed)this.selectedDeployment=null;
  if(deployed){
   this.selectedDeployment={id:id,sheet:Number(row.parent_id),title:row.title};
   dest.submissions=function(){return self.deployment(id);};dest.assessment=function(){return self.deployment(id,0,'assessment');};
   dest.report=function(){return self.report(id);};
  }else if(row.state!=='archived'){
   ['criteria','author','review'].forEach(function(key){dest[key]=function(){return self.sheet(id,key);};});
   dest.assignment=function(){return self.sheet(id,'assignment');};
  }
  this.workflowHeader({title:row.title,sheetId:!deployed&&row.state!=='archived'?id:null,stage:'overview',state:row.state==='archived'?'보관':this.stateLabel(row.state),subtitle:board(row)+' · '+(deployed?'배포본 v'+row.data.sheetRevision:'작업본 v'+row.revision),destinations:dest});
  var section=this.section('활동 개요');
  section.body.append(el('p',g.OJPhysicalComputing.shortProblemSummary(ex.description)||'등록한 활동 설명이 없습니다.','ojpc-task-summary'));
  var examples=(ex.scenarios||[]).filter(function(s){return s.visible;});
  section.body.append(this.row('공개 동작 검사',examples.length?examples.slice(0,3).map(function(s){return s.name;}).join(' · ')+(examples.length>3?' 외 '+(examples.length-3)+'개':''):'등록된 공개 예시 없음'),
   this.row('평가 기준',(sheet.rubric||[]).map(function(r){return r.label+' '+r.maxScore+'점';}).join(' · ')));
  if(sheet.explanationPrompt)section.body.append(this.row('학생 설명',sheet.explanationPrompt));
  if(deployed)section.body.append(teacherLink('제출 현황','deployment',id,'receipts'));
  else section.body.append(teacherLink('배포별 제출 보기','sheet',id,'receipts'));
  this.content.append(section);
 };
 Page.prototype.create=async function(before){
  var self=this,page=await this.api('teacher/exercises?beforeId='+(before||0)),body=el('div');body.append(el('p','작성해 둔 피지컬 컴퓨팅 문제를 평가 과제로 선택하세요. 비공개 문제도 사용할 수 있습니다.'));
  page.items.forEach(function(row){body.append(self.row(row.title,board(row),self.button('가져오기',async function(){var exercise=await self.api('teacher/exercises/'+row.id);var rubric=[{id:'execution',label:'동작 구현',description:'실제 코드 실행으로 입력·출력·시간 조건을 검사합니다.',maxScore:60,type:'execution'},{id:'reasoning',label:'원리 설명',description:'센서 입력과 출력 제어의 관계를 설명합니다.',maxScore:25,type:'teacher'},{id:'testing',label:'테스트와 개선',description:'테스트한 사례와 개선 이유를 설명합니다.',maxScore:15,type:'teacher'}];var saved=await self.api('teacher/assessments',{sheet:{exercise:exercise,rubric:rubric}});d.close();await self.sheet(saved.id);},true)));});
  if(page.nextBeforeId)body.append(this.button('다음 문제',function(){d.close();return self.create(page.nextBeforeId);}));if(this.config.createPageUrl){var a=el('a','새 피지컬 컴퓨팅 문제 만들기','ojp-button');a.href=this.config.createPageUrl;body.append(a);}var d=this.modal('과제 가져오기',body);
 };
 Page.prototype.sheet=async function(id){
  var self=this,row=await this.api('teacher/assessments/'+id);this.reset();var sheet=row.data,header=el('div',undefined,'ojpc-toolbar');header.append(this.button('평가 목록',function(){return self.home();}),el('span',states[row.state],'ojpc-state'));this.content.append(header,el('h2',row.title),el('p',board(row)+' · '+sheet.exercise.scenarios.length+'개 검사 조건'),el('p',sheet.exercise.description,'ojpc-feedback'));
  var grid=el('div',undefined,'ojpc-grid'),rubric=el('section',undefined,'ojpc-panel'),validation=el('section',undefined,'ojpc-panel');rubric.append(el('h2','평가 기준 · 100점'));
  sheet.rubric.forEach(function(r){rubric.append(self.row(r.label,r.description,el('span',r.maxScore+'점'+(r.type==='execution'?' · 자동 동작 검사':' · 교사/AI 검토'))));});rubric.append(this.button('기준 수정',function(){self.editRubric(row);}));
  validation.append(el('h2','과제 검토'),el('p',row.state==='validated'?(sheet.validation.referenceChecked?'기준 코드가 모든 조건을 통과했습니다.':'핀·시간·배점 조건을 검사했습니다. 기준 코드의 통과 검증은 하지 않았습니다.'):'핀·시간·배점 조건과 과제의 명료성을 확인하세요.'));
  validation.append(this.button('검토 실행',async function(){await self.api('teacher/assessments/'+id+'/validate',{revision:row.revision});await self.sheet(id);},true),this.button('AI 검토',function(){return self.ai('sheet',row,async function(){await self.sheet(id);});}));
  if(row.state==='validated')validation.append(this.button('배포',function(){return self.distribute(row);},true));
  if(sheet.validation)validation.append(el('p','과제나 기준을 수정하면 다시 검토해야 합니다. 배포본은 해당 그룹의 평가 내용으로 고정됩니다.','ojpc-state'));grid.append(rubric,validation);this.content.append(grid);if(g.OJP&&g.OJP.participation){var policy=this.section('평가 참여 · 허용 자료');this.content.append(policy);this.participationController=g.OJP.participation.mountSettings(policy.body,{scope:{source:'oj-physical-computing',assignment:String(row.id),deployment:'draft'}});}
 };
 Page.prototype.editRubric=function(row,returnStage){
  var self=this,sheet=JSON.parse(JSON.stringify(row.data)),body=el('div'),fields=[];delete sheet.validation;
  sheet.rubric.forEach(function(r){
   var section=self.section(r.label),name=input(r.label),description=input(r.description,'textarea'),score=input(r.maxScore,'number'),grid=el('div',undefined,'ojpc-form-grid');
   name.required=true;name.maxLength=100;score.min=1;score.max=100;score.required=true;
   grid.append(field('평가 항목',name),field('배점',score));section.body.append(grid,field('평가 방법',description));body.append(section);fields.push({r:r,name:name,description:description,score:score});
  });
  var explanation=self.section('설명 문항'),prompt=input(sheet.explanationPrompt,'textarea'),reference=input('', 'file');reference.accept='.json,.ojphysical,.ino,.ts';
  explanation.body.append(field('학생에게 요청할 설명',prompt),field('기준 코드 가져오기',reference),el('p','기준 코드는 학생에게 공개하지 않습니다.','ojpc-state'));body.append(explanation);
  var actions=el('div',undefined,'ojpc-actions');actions.append(this.button('저장',async function(){
   if(fields.some(function(f){return !f.name.reportValidity()||!f.score.reportValidity();}))return;
   fields.forEach(function(f){f.r.label=f.name.value;f.r.description=f.description.value;f.r.maxScore=Number(f.score.value);});sheet.explanationPrompt=prompt.value;
   sheet.referenceProject=reference.files&&reference.files.length?await self.readReference(reference.files[0],sheet):sheet.referenceProject;
   await self.api('teacher/assessments',{id:row.id,revision:row.revision,sheet:sheet});d.close();await self.sheet(row.id,returnStage||'criteria');
  },true));body.append(actions);var d=this.modal('평가 기준',body);
 };
 /** New deployments name their group; records made before groups are marked as old class targets. */
 Page.prototype.targetLabel=function(row){
  var group=Number(row.group_id),lesson=Number(row.class_id);
  if(group>0)return '그룹: '+this.groupName(row);
  return lesson>0?'이전 수업 대상 ('+this.groupName(row)+')':'';
 };
 Page.prototype.groupName=function(row){
  var group=Number(row.group_id),lesson=Number(row.class_id),titles=this.groupTitles||{};
  if(group>0)return row.targetTitle||titles[group]||'그룹 #'+group;
  return lesson>0?row.targetTitle||'수업 #'+lesson:'';
 };
 Page.prototype.loadGroupTitles=async function(id){
  var titles=this.groupTitles||(this.groupTitles={}),seen=new Set(),cursor='';if(titles[id])return;
  try{do{if(seen.has(cursor))break;seen.add(cursor);var page=await this.api('teacher/groups?limit=50'+(cursor?'&cursor='+encodeURIComponent(cursor):''));(page.items||[]).forEach(function(c){titles[Number(c.id)]=c.title||'';});cursor=page.nextCursor;}while(cursor&&!titles[id]);}catch(e){/* Unavailable group labels fall back to the authorized group number. */}
 };
 /** D-015 T3: the shared deploy side sheet (platform markup; Esc, backdrop and focus return come from <dialog>). */
 Page.prototype.sideSheet=function(title,body,actions){
  var self=this,previous=document.activeElement,d=el('dialog',undefined,'ojp-side-sheet ojpc-side-sheet'),head=el('div',undefined,'ojp-side-sheet__head'),heading=el('h2',title),close=el('button','✕','ojp-icon-button'),main=el('div',undefined,'ojp-side-sheet__body'),foot=el('div',undefined,'ojp-side-sheet__foot'),cancel=el('button','취소','ojp-button'),error=el('p',undefined,'ojpc-dialog-error');
  this.modalSequence=(this.modalSequence||0)+1;d.id='ojpc-side-sheet-'+this.pageId+'-'+this.modalSequence;heading.id=d.id+'-title';d.setAttribute('aria-labelledby',heading.id);
  close.type=cancel.type='button';close.setAttribute('aria-label','닫기');close.dataset.ojpDialogClose='';cancel.dataset.ojpDialogClose='';
  [close,cancel].forEach(function(b){b.addEventListener('click',function(){if(d.open&&!('ojpcBusy' in d.dataset))d.close();});});
  // A sheet that is saving stays open: Esc, the close buttons and the backdrop wait for the requests in flight.
  d.addEventListener('cancel',function(event){if('ojpcBusy' in d.dataset)event.preventDefault();});
  d.addEventListener('click',function(event){if('ojpcBusy' in d.dataset&&(event.target===d||event.target.closest('[data-ojp-dialog-close]')))event.stopImmediatePropagation();},true);
  error.dataset.pcError='';error.setAttribute('role','alert');error.tabIndex=-1;
  head.append(heading,close);main.append(body,error);foot.append(cancel);(actions||[]).forEach(function(n){foot.append(n);});
  d.append(head,main,foot);this.root.append(d);this.dialog=d;
  trapFocus(d);
  d.addEventListener('close',function(){d.remove();if(self.dialog===d)self.dialog=null;if(previous&&previous.isConnected)previous.focus();});
  d.showModal();return d;
 };
 /** D-015: several groups can be checked. The server still takes one group per request, so each group gets its own preview and confirmation key, sent one after another. */
 Page.prototype.distribute=async function(row,cursor,selection){
  var self=this,page=await this.api('teacher/groups?cursor='+encodeURIComponent(cursor||'')),body=el('div',undefined,'ojpc-deploy-sheet'),inputs=el('div'),choices=el('div',undefined,'ojpc-class-choices'),selected=selection instanceof Map?selection:new Map(),summary=el('p',undefined,'ojpc-state'),outcome=el('ul',undefined,'ojpc-deploy-results');
  var groups=el('section',undefined,'ojpc-sheet-step'),period=el('section',undefined,'ojpc-sheet-step'),review=el('section',undefined,'ojpc-sheet-step');
  groups.append(el('h3','그룹'),el('p','평가를 배포할 그룹을 모두 선택하세요. 여러 그룹을 고르면 그룹마다 차례로 배포합니다. 배포한 과제와 평가 기준은 각 그룹의 평가 내용으로 고정됩니다.','ojpc-state'));
  choices.setAttribute('role','group');choices.setAttribute('aria-label','배포할 그룹');outcome.hidden=true;outcome.setAttribute('aria-label','그룹별 배포');
  function groupName(c){return c.title||c.name||'그룹 #'+c.id;}
  function updateSelection(){var names=Array.from(selected.values()).map(groupName);summary.textContent=names.length?'선택한 그룹 '+names.length+'개: '+names.join(', '):'그룹을 선택하면 배포할 수 있습니다.';publish.disabled=!names.length;}
  self.groupTitles=self.groupTitles||{};
  page.items.forEach(function(c){
   self.groupTitles[Number(c.id)]=c.title||'';
   var choice=el('label',undefined,'ojpc-row ojpc-class-choice'),box=input(c.id,'checkbox'),text=el('div',undefined,'ojpc-row-title');box.checked=selected.has(Number(c.id));
   text.append(el('strong',groupName(c)));choice.append(box,text);box.addEventListener('change',function(){if(box.checked)selected.set(Number(c.id),c);else selected.delete(Number(c.id));updateSelection();});choices.append(choice);
  });
  if(!page.items.length)groups.append(el('p','배포할 그룹이 없습니다. 그룹 관리에서 그룹을 만들거나 담당 그룹을 확인한 뒤 다시 선택하세요.','ojpc-empty-state'));else groups.append(choices);
  if(page.nextCursor)groups.append(this.button('다음 그룹',function(){d.close();return self.distribute(row,page.nextCursor,selected);}));
  period.append(el('h3','기간'),el('p','배포하면 바로 시작하고, 교사가 제출 마감을 누를 때까지 제출할 수 있습니다.','ojpc-state'));
  review.append(el('h3','확인'),summary,outcome);inputs.append(groups,period);body.append(inputs,review);
  // Per-group state lives while the sheet is open: a group that was sent keeps its confirmation key, so a retry is idempotent and a saved group is never sent again.
  var reviewing=false,plans=new Map(),navigated=false;
  function eligible(){return Array.from(selected.keys()).map(function(id){return plans.get(id);}).filter(function(p){return p&&p.preview&&!p.saved;});}
  function render(){
   outcome.replaceChildren();outcome.hidden=!reviewing;
   selected.forEach(function(c,id){var p=plans.get(id)||{},item=el('li',undefined,'ojpc-deploy-result'),state;
    if(p.saved)state=['배포 완료','success'];else if(p.error&&p.preview)state=['배포 실패','danger'];else if(p.error)state=['미리보기 실패 · 제외','danger'];else state=['배포 대기',''];
    item.dataset.pcDeployGroup=String(id);item.append(el('strong',p.preview?p.preview.title||groupName(c):groupName(c)),el('span',p.preview?p.preview.students+'명':'','ojpc-state'),badge(state[0],state[1]));
    if(p.error)item.append(el('p',p.error,'ojpc-feedback-text'));outcome.append(item);});
   var waiting=eligible().length,saved=Array.from(plans.values()).filter(function(p){return p.saved;}).length,failed=Array.from(selected.keys()).filter(function(id){var p=plans.get(id);return p&&p.error&&!p.preview;}).length;
   summary.textContent=(row.title||'평가 #'+row.id)+' · 작업본 v'+row.revision+' · 그룹 '+selected.size+'개 · 즉시 시작 / 교사 마감'+(failed&&waiting?' · 미리보기에 실패한 '+failed+'개 그룹을 빼고 배포합니다.':'');
   publish.disabled=!waiting;publish.textContent=saved||Array.from(plans.values()).some(function(p){return p.sent;})?'실패한 그룹 다시 배포':'배포';back.hidden=!!saved;
  }
  function busy(on){if(on)d.dataset.ojpcBusy='';else delete d.dataset.ojpcBusy;}
  var back=this.button('이전',function(){
   reviewing=false;inputs.hidden=false;back.hidden=true;outcome.hidden=true;publish.textContent='다음';updateSelection();(choices.querySelector(':checked')||publish).focus();
  }),publish=this.button('다음',async function(){
   if(!selected.size)return;
   if(!reviewing){
    for(var [id] of selected){var p=plans.get(id);if(p&&(p.saved||p.sent))continue;p={};plans.set(id,p);
     try{p.preview=await self.api('teacher/assessments/'+row.id+'/distribution-preview',{revision:row.revision,groupId:id});}catch(e){p.error=e.message;}
     if(!d.open)return;}
    reviewing=true;inputs.hidden=true;back.hidden=false;render();summary.tabIndex=-1;summary.focus();return;}
   busy(true);try{
    for(var plan of eligible()){var preview=plan.preview;plan.sent=true;plan.error='';
     try{plan.saved=await self.api('teacher/assessments/'+row.id+'/distribute',{revision:row.revision,groupId:preview.groupId,contextRevision:preview.contextRevision,rosterRevision:preview.rosterRevision,confirmationKey:preview.confirmationKey,confirmed:true});}catch(e){plan.error=e.message;}
     render();}
   }finally{busy(false);}
   var all=Array.from(selected.keys()).map(function(id){return plans.get(id);}),done=all.filter(function(p){return p&&p.saved;}),skipped=all.filter(function(p){return p&&!p.preview;}).length;
   if(done.length&&!eligible().length){navigated=true;d.close();self.tab='deployments';await self.deployment(done[0].saved.id);if(selected.size>1)self.status.textContent=done.length+'개 그룹에 배포했습니다.'+(skipped?' 미리보기에 실패한 '+skipped+'개 그룹은 배포하지 않았습니다.':'')+' 첫 그룹의 제출 현황을 엽니다.';return;}
   render();throw Error(done.length+'개 그룹 배포 완료, '+eligible().length+'개 그룹 실패. 실패한 그룹만 다시 배포하거나 닫으세요.');
  },true);back.hidden=true;updateSelection();var d=this.sideSheet('평가 배포',body,[back,publish]);d.dataset.assessmentDialog='';
  d.addEventListener('close',function(){if(navigated||!Array.from(plans.values()).some(function(p){return p.saved;}))return;self.tab='deployments';self.run(function(){return self.home();});});
 };
 Page.prototype.ai=async function(kind,row,refresh,apply){
  var self=this,path='teacher/assessments/'+(kind==='submission'?'submissions/':'')+row.id+'/ai',status=await this.api(path),body=el('div'),consent=self.section(kind==='sheet'?'과제 검토':'평가·피드백 초안');
  consent.body.append(el('p',kind==='sheet'?'과제 설명·비공개 채점 조건을 포함한 입출력 조건·평가 기준을 AI에 보내 검토합니다.':'학생 코드·설명·자동 검사 점수 요약·평가 기준을 AI에 보내 피드백 초안을 만듭니다.'),el('p','AI 초안은 교사가 확정하고 학생 공개를 선택해야 학생에게 보입니다.','ojpc-state'));body.append(consent);
  var actions=el('div',undefined,'ojpc-actions');
  if(!status.available)body.append(el('p','AI 연결이 필요합니다. AI평가 설정에서 연결을 확인하세요. 자동 검사와 교사 평가는 계속 사용할 수 있습니다.','ojpc-empty-state'));
  else actions.append(this.button('자료 전송에 동의하고 AI 평가 요청',async function(){await self.api(path,{revision:row.revision,approved:true,routingFingerprint:status.consent_fingerprint});d.close();await self.ai(kind,row,refresh,apply);},true));
  var r=status.result,labels={queued:'처리 대기',running:'검토 중',ready:'초안 준비됨',needs_review:'검토 필요',failed:'검토 실패',error:'검토 실패'};
  if(r){var result=self.section(labels[r.state]||'AI 상태 확인');if(['ready','needs_review'].includes(r.state)){
   result.body.append(el('p',r.summary||'','ojpc-feedback-text'));var rubric=kind==='sheet'?row.data.rubric:(self.reviewRubric||[]);
   (r.criteria||[]).forEach(function(c,index){var criterion=rubric.find(function(item){return item.id===c.id;});result.body.append(self.row(criterion?criterion.label:(c.label||'평가 항목 '+(index+1)),String(c.score)+'점 · '+(c.feedback||'')));});
   // D-017: the AI draft fills the scores in 평가 and the feedback fields in 보고서; the teacher still saves and approves.
   if(kind==='submission'&&apply)result.body.append(self.button(apply.label,function(){apply.run(r);d.close();self.status.textContent='AI 초안을 반영했습니다. 확인한 뒤 저장·승인하세요.';},true));
   (r.limitations||[]).forEach(function(v){result.body.append(el('p',v,'ojpc-state'));});
  }body.append(result);}
  actions.append(this.button('새로고침',async function(){d.close();await self.ai(kind,row,refresh,apply);}));body.append(actions);var d=this.modal(kind==='sheet'?'AI 검토':'AI 평가',body);
 };
 Page.prototype.deployment=async function(id,before,stage){
  if(!await this.confirmLeave())return;
  var self=this,prefix=this.teacher?'teacher/':'',row=await this.api(prefix+'assessments/deployments/'+id+(this.teacher&&stage!=='assessment'?'/receipts/context':''));this.reset();
  var destinations={},headerActions=[],parent=Number(row.parent_id);if(this.teacher&&Number.isInteger(parent)&&parent>0)headerActions.push(this.button('원본 평가',function(){return self.sheet(parent,'criteria');}));
  if(this.teacher)headerActions.push(this.button('세부 설정',function(){return self.pupilSettings(id,function(){return self.deployment(id,before,stage);});}));
  stage=stage==='assessment'?'assessment':'submissions';
  var grading=this.teacher&&stage==='assessment';
  if(this.teacher){destinations.submissions=function(){return self.deployment(id);};destinations.assessment=function(){return self.deployment(id,0,'assessment');};destinations.report=function(){return self.report(id);};}
  if(this.teacher){
   this.tab='deployments';this.selectedDeployment={id:id,sheet:parent,title:row.title};this.remember(id,grading?'assessment':'receipts');
   headerActions.push(this.button('새로고침',function(){return self.deployment(id,0,stage);}));
   headerActions.push(this.button(row.state==='archived'?'보관 해제':'평가 보관',function(){return self.archiveDeployment(row,function(){return self.deployment(id,before,stage);});}));
  }
  if(this.teacher&&Number(row.group_id)>0)await this.loadGroupTitles(Number(row.group_id));var target=this.targetLabel(row);
  this.workflowHeader({title:row.title,subtitle:(target?target+' · ':'')+board(row)+' · 배포 #'+id,state:this.stateLabel(row.state),stage:stage,backLabel:this.teacher?'평가 목록':'내 과제',onBack:function(){self.tab='deployments';return self.home();},destinations:destinations,actions:headerActions,complete:['criteria','author','review','assignment'],hideStages:!this.teacher});
  if(this.teacher&&g.OJP&&g.OJP.participation&&parent>0){var monitor=this.section('참여 현황 · 이탈/연결 확인');this.content.append(monitor);this.participationController=g.OJP.participation.mountMonitor(monitor.body,{scope:{source:'oj-physical-computing',assignment:String(parent),deployment:String(id)}});}
  var task=this.section('배포한 과제'),summary=el('div',undefined,'ojpc-deployment-summary');summary.append(el('strong',row.title),el('span',board(row)+' · '+this.stateLabel(row.state),'ojpc-state'));task.body.append(summary);if(row.data)task.body.append(el('p',g.OJPhysicalComputing.shortProblemSummary(row.data.sheet.exercise.description),'ojpc-feedback-text'));
  if(this.teacher&&grading){
   // D-016: the 평가 phase table carries the approval states and the 점수/피드백 일괄 승인 bar.
   var results;try{results=await this.loadResults(id);}catch(e){results=null;var failed=this.section('학생별 평가');failed.body.append(el('p',e.message||'학생별 결과를 불러오지 못했습니다.'));this.content.append(failed);}
   if(results)this.content.append(this.resultsPanel(id,results,'assessment'));
  }else if(this.teacher){
   var roster=this.section('학생별 제출 현황',!grading&&Number.isInteger(row.receiptCount)?'제출 '+row.receiptCount+'건 · 재제출 포함':''),table=el('table',undefined,'ojp-table ojpc-roster-table'),head=table.createTHead().insertRow(),records=table.createTBody();
   ['학생','상태','최근 제출'].forEach(function(t){var th=el('th',t);th.scope='col';head.append(th);});
   var filters=this.rosterFilters||(this.rosterFilters={}),saved=filters[id]||(filters[id]={name:'',status:''}),search=input(saved.name,'search'),filter=el('select');
   [['','전체'],['yes','제출'],['no','미제출']].forEach(function(p){var o=el('option',p[1]);o.value=p[0];filter.append(o);});filter.value=saved.status;
   if(!grading){records=el('ul',undefined,'ojpc-receipt-roster');records.setAttribute('aria-label','학생별 제출 현황');records.setAttribute('data-ojp-teacher-receipts','');}
   function applyFilter(){saved.name=search.value;saved.status=filter.value;Array.from(records.children).forEach(function(tr){tr.hidden=!tr.dataset.name.includes(saved.name.trim())||!!saved.status&&tr.dataset.submitted!==saved.status;});}
   search.oninput=filter.onchange=applyFilter;roster.body.append(field('학생 이름 검색',search),field('제출 상태',filter),grading?table:records);this.content.append(roster);
   async function rosterPage(query){
    var page=await self.api('teacher/assessments/deployments/'+id+(grading?'/roster':'/receipts/roster')+query);
    page.items.forEach(function(s){
     var tr,cell;
     if(grading){tr=records.insertRow();tr.insertCell().textContent=s.displayName;tr.insertCell().textContent=s.latest?self.stateLabel(s.latest.state==='reconfirmed'?'confirmed':s.latest.state):'미제출';cell=tr.insertCell();
      if(s.latest)cell.append(self.button('제출 #'+s.latest.id,function(){return self.submission(s.latest.id,id,'assessment');}));else cell.textContent='-';
     }else{tr=self.receiptRow('li',s.displayName,id,s.latest);records.append(tr);}
     tr.dataset.name=s.displayName;tr.dataset.submitted=s.latest?'yes':'no';
    });applyFilter();
    if(!records.children.length)roster.body.append(el('p','현재 대상에 학생이 없습니다.'));
    if(page.nextCursor){var next=self.button('학생 더 보기',async function(){next.disabled=true;try{await rosterPage('?'+new URLSearchParams({cursor:page.nextCursor,contextRevision:page.contextRevision,rosterRevision:page.rosterRevision}));next.remove();}finally{next.disabled=false;}});roster.body.append(next);}
   }
   try{await rosterPage('');}catch(e){roster.body.append(el('p',e.message||'현재 명단을 불러오지 못했습니다. 아래 제출 내역을 확인하세요.'));}
  }
  var actions=el('div',undefined,'ojpc-actions');
  if(this.teacher){if(row.state==='open')actions.append(this.stopControl(row,function(){return self.deployment(id,0,stage);}));}
  else if(row.state==='open')actions.append(this.button('과제 작성',function(){return self.solve(row);},true));
  if(actions.childNodes.length)task.body.append(actions);this.content.append(task);
  if(this.teacher&&!grading){
   var history=el('details',undefined,'ojpc-review-line'),entries=el('div'),more=el('div'),started=false;
   history.append(el('summary','제출 이력'),entries,more);this.content.append(history);
   async function loadHistory(cursor){
    more.replaceChildren(el('span','제출 이력을 불러오는 중…'));more.setAttribute('aria-busy','true');
    try{
     var result=await self.api('teacher/assessments/deployments/'+id+'/receipts?beforeId='+cursor);
     if(!history.isConnected)return;
     result.items.forEach(function(s){entries.append(self.receiptRow('article','학생 #'+s.owner_id,id,s));});
     if(!cursor&&!result.items.length)entries.append(el('p','제출 이력이 없습니다.','ojpc-empty-state'));
     more.replaceChildren();
     if(result.nextBeforeId)more.append(self.button('다음 제출',function(){return loadHistory(result.nextBeforeId);}));
    }catch(e){more.replaceChildren(el('span',e.message||'제출 이력을 불러오지 못했습니다.'),self.button('다시 시도',function(){return loadHistory(cursor);}));}
    finally{more.removeAttribute('aria-busy');}
   }
   history.addEventListener('toggle',function(){if(history.open&&!started){started=true;loadHistory(0);}});
   return;
  }
  var page=await this.api(prefix+'assessments/deployments/'+id+'/submissions?beforeId='+(before||0)),submissions=this.section(this.teacher?'제출 현황':'내 제출');
  page.items.forEach(function(s){
   var result=self.stateLabel(s.state);if(s.score!==null&&s.score!==undefined&&(grading||!self.teacher&&s.state==='released'))result+=' · '+s.score+'점';
   var line=self.row((self.teacher?'학생 #'+s.owner_id+' · ':'')+'제출 #'+s.id,result);
   line.append(self.button(self.teacher?'평가 열기':'보기',function(){return self.submission(s.id,id,grading?'assessment':'submissions');}));submissions.body.append(line);
  });
  if(!page.items.length)submissions.body.append(el('p',this.teacher?'아직 제출한 학생이 없습니다.':'아직 제출한 과제가 없습니다.','ojpc-empty-state'));
  if(page.nextBeforeId)submissions.body.append(this.button('다음 제출',function(){return self.deployment(id,page.nextBeforeId,stage);}));this.content.append(submissions);
 };
 Page.prototype.receiptRow=function(tag,student,deployment,receipt){
  var item=el(tag,undefined,'ojpc-receipt-item'),fields=el('dl',undefined,'ojpc-receipt-fields');item.append(fields);
  function value(label,text){var pair=el('div'),v=el('dd',text);pair.append(el('dt',label),v);fields.append(pair);return v;}
  value('학생',student);value('상태',receipt?'제출':'미제출');
  value('제출 시각 (UTC)',receipt?(receipt.created_at||'기록 없음'):'해당 없음');
  var source=value('원문',receipt?undefined:'없음');
  if(receipt){
   if(tag==='article')source.append(el('small','제출 #'+receipt.id));
   this.receiptToggle(item,source,deployment,receipt.id,tag==='article'?'제출 원문':'제출 #'+receipt.id);
  }
  return item;
 };
 Page.prototype.receiptToggle=function(item,line,deployment,id,label){
  var self=this,region=el('section',undefined,'ojpc-original'),toggle=el('button',label,'ojp-button');
  region.hidden=true;region.id='pc-original-'+this.pageId+'-'+(this.receiptSerial=(this.receiptSerial||0)+1);
  region.setAttribute('aria-label','제출 #'+id+' 원문');toggle.type='button';toggle.setAttribute('aria-controls',region.id);toggle.setAttribute('aria-expanded','false');
  function close(){region.hidden=true;region.replaceChildren();toggle.setAttribute('aria-expanded','false');}
  var request=0;
  toggle.onclick=async function(){
   var ticket=++request;if(!region.hidden){close();return;}
   region.hidden=false;toggle.setAttribute('aria-expanded','true');region.replaceChildren(el('p','원문을 불러오는 중…'));region.firstChild.setAttribute('role','status');
   try{var row=await self.api('teacher/assessments/deployments/'+deployment+'/receipts/'+id);
    if(ticket!==request||!item.isConnected)return;
    region.replaceChildren();self.appendEvidence(region,row,true);
   }catch(error){if(ticket===request&&item.isConnected){region.replaceChildren(el('p',error.message+' 닫고 다시 열어 주세요.'));region.firstChild.setAttribute('role','alert');}}
  };
  line.append(toggle);item.append(region);
 };
 Page.prototype.appendEvidence=function(body,row,original){
  var code=this.section('제출 코드'),explanation=this.section('학생 설명'),execution=this.section('공개 동작 검사'),self=this;
  Object.entries(row.data.project.files).forEach(function(p){
   if(/\.(ts|ino)$/.test(p[0]))code.body.append(el('pre',p[0]+'\n'+p[1],'ojpc-feedback-text'));
   else if(original){var file=el('details');file.append(el('summary',p[0]),el('pre',p[1],'ojpc-feedback-text'));code.body.append(file);}
  });
  explanation.body.append(el('p',row.data.explanation,'ojpc-feedback-text'));var checks=row.data.objective.scenarios||[];
  if(!checks.length)execution.body.append(el('p','공개 검사 기록 없음'));checks.forEach(function(c){execution.body.append(self.row(c.name,c.passed===true?'통과':c.passed===false?'미통과':'판정 없음'));});body.append(code,execution,explanation);
 };
 // D-016: 결과 공개 is the 보고서 phase's 결과 일괄 공개; the former release list address opens that phase.
 Page.prototype.releaseQueue=function(deployment){return this.report(deployment.id);};
 Page.prototype.solve=async function(row){
  if(!this.teacher&&row.participationRequired){var options=!row.participationStarted&&g.OJP&&g.OJP.participation?await g.OJP.participation.preflight(row.participationScope):{};var participationStart=await this.api('assessments/deployments/'+row.id+'/start',{participation:options});if(g.OJP&&g.OJP.participation)await g.OJP.participation.refreshCurrent();}
  var self=this;this.reset();var lab=el('div');lab.dataset.config=JSON.stringify(Object.assign({},this.config,{assessmentTask:true,participation:typeof participationStart!=='undefined'?participationStart.participation:null}));this.content.append(lab);var app=new g.OJPhysicalComputing.App(lab);this.app=app;
  app.practicePath=function(){return 'assessments/deployments/'+row.id;};app.backupKey=function(){return 'oj_pc_'+self.config.userId+'_'+row.id;};app.navigate=function(){return self.run(function(){return self.deployment(row.id);});};
  var exercise=JSON.parse(JSON.stringify(row.data.sheet.exercise));exercise.id=row.id;exercise.revision=row.data.sheetRevision;await app.learn(exercise,true);app.previewTeacher=false;app.refreshWorkspaceSaveState();lab.querySelectorAll('.ojp-notice--info').forEach(function(n){n.remove();});
  var workbar=lab.querySelector('.ojphysical-immersive-heading');if(workbar&&this.pageHeader()){this.pageHeader().hidden=true;var bar=this.root.querySelector(':scope > .ojp-local-nav-bar');if(bar)bar.hidden=true;}
  var explanation=input('', 'textarea'),draftKey=app.backupKey()+'_explanation';try{explanation.value=sessionStorage.getItem(draftKey)||'';}catch(ignore){}explanation.addEventListener('input',function(){app.dirty=true;try{sessionStorage.setItem(draftKey,explanation.value);}catch(ignore){}});
   var submissionKey=g.crypto.randomUUID(),submission=el('section',undefined,'ojpc-panel ojpc-section');submission.append(el('h2','과제 제출'),field(row.data.sheet.explanationPrompt,explanation),el('p','코드와 설명을 제출하세요. 평가 결과는 교사가 학생 공개를 선택한 뒤 확인할 수 있습니다.','ojpc-state'),this.button('코드와 설명 제출',async function(){var project=await app.captureProject(),saved=await self.api('assessments/deployments/'+row.id+'/submit',{project:project,explanation:explanation.value,submissionKey:submissionKey});app.dirty=false;if(g.OJP&&g.OJP.participation)g.OJP.participation.refreshCurrent().catch(function(){});try{sessionStorage.removeItem(draftKey);}catch(ignore){}await self.submission(saved.id,row.id);},true));this.content.append(submission);
 };
 var publicScript;
 Page.prototype.publicDocuments=async function(host,deployment){
  var self=this,path='assessments/deployments/'+deployment+'/workflow';host.replaceChildren(el('p','공개 결과를 확인하는 중…','ojpc-state'));
  try{var current=await this.api(path),pub=current.publication;if(!host.isConnected)return;host.replaceChildren();
   if(!pub){host.append(el('p','현재 공개된 교사 평가 문서가 없습니다.','ojpc-state'));return;}
   if(pub.score)host.append(el('p',pub.score.total+' / '+pub.score.maximum+'점','ojpc-score-value'));
   (pub.rubric||[]).forEach(function(c){host.append(self.row(c.title,c.score+' / '+c.maximum+'점'));});
   [['feedback','피드백'],['note','특기사항'],['report','보고서']].forEach(function(pair){var doc=pub[pair[0]];if(!doc)return;var section=self.section(pair[1]);section.body.append(el('p',doc.body,'ojpc-feedback-text'));host.append(section);
    if(pair[0]==='report'){
     if(doc.includeSubmission&&doc.submissionSnapshot?.payload){var original=el('pre',JSON.stringify(doc.submissionSnapshot.payload,null,2),'ojpc-feedback-text');original.tabIndex=0;original.setAttribute('aria-label','공개 보고서에 포함한 학생 원문');section.body.append(original);}
     var status=el('p',undefined,'ojpc-state');status.setAttribute('role','status');section.body.append(self.button('공개 보고서 PDF 다운로드',async function(){try{var assets=current.clientAssets;if(!assets?.script)throw Error('공개 보고서 도구를 지원하는 플랫폼으로 업데이트하세요.');
      if(!g.OJP?.assessmentWorkflow){if(!publicScript)publicScript=new Promise(function(resolve,reject){var script=document.createElement('script');script.src=assets.script;script.onload=resolve;script.onerror=function(){publicScript=null;reject(Error('PDF 도구를 불러오지 못했습니다.'));};document.head.append(script);});await publicScript;}
      await g.OJP.assessmentWorkflow.exportReport({context:current.context,version:'published',reportRevision:doc.revision,assets:assets,transport:function(command){return self.api(path,{command:command});}});status.textContent='선택한 공개 보고서를 내려받았습니다.';
     }catch(error){status.textContent=error.message;if([403,404,409].includes(error.status))section.body.replaceChildren(el('p','공개 상태 또는 보고서 판이 바뀌었습니다. 다시 확인하세요.','ojpc-dialog-error'));}}),status);
    }
   });
  }catch(error){if(host.isConnected)host.replaceChildren(el('p',error.message,'ojpc-dialog-error'),this.button('다시 확인',function(){return self.publicDocuments(host,deployment);}));}
 };
 Page.prototype.submission=async function(id,deployment,stage){
  if(this.teacher&&stage!=='submissions')return stage==='feedback'||stage==='release'?this.report(deployment,id):this.deployment(deployment,0,'assessment',id);
  var self=this,prefix=this.teacher?'teacher/':'',path=this.teacher?'teacher/assessments/deployments/'+deployment+'/receipts/'+id:prefix+'assessments/submissions/'+id,row=await this.api(path);this.reset();
  if(!this.teacher){
   this.workflowHeader({title:'제출 #'+id,subtitle:'내 과제',state:this.stateLabel(row.state),hideStages:true,backLabel:'내 제출',onBack:function(){return self.deployment(deployment);}});
   if(row.data.commonPublication&&row.data.commonPublication.publicationManaged){
    var current=this.section('교사가 공개한 평가 결과'),publication=row.data.commonPublication;
    current.body.append(el('p',publication.unavailable?'공개 여부를 확인하지 못했습니다. 연결된 공개 결과에서 다시 확인하세요.':publication.published?'승인된 공개 결과를 아래에서 확인할 수 있습니다.':'현재 공개된 교사 평가 결과가 없습니다.','ojpc-state'));this.content.append(current);
   }else if(row.state==='released'){
    var result=this.section('내 결과'),score=el('div',undefined,'ojpc-score-summary');score.append(el('h2',row.score+'점','ojpc-score-value'),el('span','교사가 확정한 평가 결과','ojpc-state'));result.body.append(score);
    (row.data.review.criteria||[]).forEach(function(c){result.body.append(self.row(c.label,c.score+' / '+c.maxScore+'점'));});this.content.append(result);
    if(feedbackApproved(row.data.review))bundleFields.forEach(function(f){var part=self.section(f[1]),text=String(row.data.review[f[0]]||'').trim();part.body.append(el('p',text||'작성하지 않음',text?'ojpc-feedback-text':'ojpc-state'));self.content.append(part);});
    else{var waiting=this.section('피드백');waiting.body.append(el('p','피드백은 교사가 승인한 뒤 공개됩니다.','ojpc-state'));this.content.append(waiting);}
    // D-017: 특기사항 appears only when the teacher approved it and chose "특기사항도 공개" for this release.
    if(row.data.note){var note=this.section('특기사항');note.dataset.pcStudentNote='';note.body.append(el('p',row.data.note,'ojpc-feedback-text'));this.content.append(note);}
   }else{var pending=this.section('내 결과');pending.body.append(el('p','교사가 결과를 공개하면 점수와 피드백을 확인할 수 있습니다.','ojpc-empty-state'));this.content.append(pending);}
   var documents=this.section('공개된 피드백·보고서');this.content.append(documents);this.publicDocuments(documents.body,deployment);
   var explanation=this.section('내 설명');explanation.body.append(el('p',row.data.explanation,'ojpc-feedback-text'));this.content.append(explanation);return;
  }
  if(stage==='submissions'){
   this.workflowHeader({title:'제출 #'+id,subtitle:board(row)+' · '+row.created_at+' UTC',stage:'submissions',backLabel:'학생 제출 현황',onBack:function(){return self.deployment(deployment);},destinations:{submissions:function(){return self.deployment(deployment);},assessment:function(){return self.submission(id,deployment,'assessment');},report:function(){return self.report(deployment);}}});
   this.appendEvidence(this.content,row,true);return;
  }
  // D-017: scores are given in the 평가 workbench and feedback/특기사항 in the 보고서 workbench, with this student selected.
  return stage==='feedback'||stage==='release'?this.report(deployment,id):this.deployment(deployment,0,'assessment',id);
 };
 function mount(){document.querySelectorAll('[data-oj-physical-assessment]').forEach(function(root){
  if(root.ojPhysicalAssessment)return;
  var page=new Page(root),params=new URL(location.href).searchParams;
  root.ojPhysicalAssessment=page;
  page.run(function(){
   var sheet=params.get('sheet_id'),deployment=params.get('deployment_id');
   if(page.teacher && /^[1-9][0-9]*$/.test(sheet)){
    if(params.get('view')==='overview')return page.overview(Number(sheet),false);
    if(params.get('view')==='receipts'){page.tab='deployments';page.sheetFilter=Number(sheet);return page.home();}
    var active=params.get('view');
    if(/^[1-9][0-9]*$/.test(deployment))return page.api('teacher/assessments/deployments/'+deployment+'/receipts/context').then(function(r){
     if(Number(r.parent_id)!==Number(sheet))throw Error('선택한 배포가 이 평가에 속하지 않습니다.');
     page.selectedDeployment={id:Number(deployment),sheet:Number(sheet),title:r.title};return page.sheet(Number(sheet),active);
    });
    return page.sheet(Number(sheet),active);
   }
   if(page.teacher && /^[1-9][0-9]*$/.test(deployment)&&params.get('view')==='overview')return page.overview(Number(deployment),true);
   if(page.teacher && /^[1-9][0-9]*$/.test(deployment)){
    var id=Number(deployment),view=params.get('view');
    if(view==='report'||view==='release')return page.api('teacher/assessments/deployments/'+id+'/receipts/context').then(function(r){page.selectedDeployment={id:id,title:r.title,sheet:r.parent_id};return view==='report'?page.report(id):page.releaseQueue(r);});
    return page.deployment(id,0,view==='assessment'?'assessment':'submissions');
   }
   if(page.teacher&&['deployments','archive'].includes(params.get('view')))page.tab=params.get('view');
   return /^[1-9][0-9]*$/.test(deployment)?page.deployment(Number(deployment)):page.home();
  });
 });}
 if(g.OJPhysicalHubEnhance)g.OJPhysicalHubEnhance(Page);if(g.OJPhysicalPupilRecords)g.OJPhysicalPupilRecords(Page);if(g.OJPhysicalReport)g.OJPhysicalReport(Page);Page.aiBundle=aiBundle;Page.feedbackFields=bundleFields;if(g.OJPhysicalResults)g.OJPhysicalResults(Page);g.OJPhysicalAssessment={Page:Page};if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',mount);else mount();
})(window);
