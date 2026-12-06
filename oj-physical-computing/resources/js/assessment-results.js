(function(g){
 'use strict';
 // D-017: the 평가 and 보고서 phases share one student workbench (list on the left, the selected student on the right) and one
 // deployment selector. 평가 holds scores only; 보고서 holds feedback, 특기사항, release and printing. Each command calls the
 // existing single-student endpoint, so the server checks scope, revision and evidence exactly as before.
 var sections=[['feedback','피드백'],['strengths','잘한 점'],['next','다음에 해볼 것'],['overall','종합 의견']];
 var noteStates={empty:'없음',draft:'초안',approved:'승인',included:'승인',stale:'재확인 필요'};
 function node(tag,text,cls){var n=document.createElement(tag);if(text!==undefined&&text!==null)n.textContent=text;if(cls)n.className=cls;return n;}
 function number(n){return String(Math.round(Number(n)*100)/100);}
 function scored(s){return !!(s&&s.review&&['confirmed','reconfirmed','released'].includes(s.state));}
 function feedbackApproved(s){return scored(s)&&s.review.feedbackApproved!==false;}
 function written(review){return !!review&&String(review.feedback||'').trim()!=='';}
 function noteOf(item){return item.note||{state:'empty',text:''};}
 function noteApproved(item){return ['approved','included'].includes(noteOf(item).state);}
 function pub(item){return (item.submission&&item.submission.publication)||{scope:'criteria',feedback:true,notes:false,note:null};}
 /** What a release with these options would publish differs from what the learner reads now. */
 function changedFor(item,options){
  var p=pub(item),note=options.notes&&noteApproved(item)?noteOf(item).text:null;
  return p.scope!==options.scope||p.feedback!==options.feedback||p.notes!==options.notes||(p.note||null)!==note;
 }
 /** 공개 · 미공개 · 공개 후 수정 (a changed score/feedback, or a 특기사항 that differs from the published one). */
 function publication(item){
  var s=item.submission;if(!s)return '';if(s.state==='reconfirmed')return '공개 후 수정';if(s.state!=='released')return '미공개';
  var p=pub(item);return p.notes&&(p.note||null)!==(noteApproved(item)?noteOf(item).text:null)?'공개 후 수정':'공개';
 }
 function feedbackLabel(s){return !scored(s)?'없음':feedbackApproved(s)?'승인':written(s.review)?'초안':'없음';}
 function maxScore(criteria){return criteria.reduce(function(t,c){return t+Number(c.maxScore||0);},0);}
 function today(){var d=new Date();return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0');}
 function reasons(list){var counts=new Map();list.forEach(function(p){counts.set(p.skip,(counts.get(p.skip)||0)+1);});return Array.from(counts,function(e){return e[0]+' '+e[1]+'명';}).join(', ');}
 function badge(text,tone){return node('span',text,'ojp-badge'+(tone?' ojp-badge--'+tone:''));}
 var printStyle='@page{size:A4;margin:14mm}body{margin:0;font-family:sans-serif;color:black;background:white}.ojp-report-sheet{break-after:page;page-break-after:always;overflow-wrap:anywhere}.ojp-report-sheet:last-child{break-after:auto;page-break-after:auto}'+
  '.ojp-report-sheet__head{display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px;padding-bottom:10px;border-bottom:2px solid black}.ojp-report-sheet__head h2{margin:0;font-size:20px}.ojp-report-sheet__meta{margin:0;color:dimgray;font-size:13px}.ojp-report-sheet__student{font-weight:700;font-size:17px}'+
  '.ojp-report-sheet__score{display:flex;align-items:baseline;gap:8px;margin:16px 0 8px}.ojp-report-sheet__score strong{font-size:28px}.ojp-report-sheet table{width:100%;border-collapse:collapse;font-size:14px}.ojp-report-sheet th,.ojp-report-sheet td{padding:6px 8px;border:1px solid gray;text-align:start;vertical-align:top}'+
  '.ojp-report-sheet__section{margin-top:16px}.ojp-report-sheet__section h3{margin:0 0 4px;font-size:15px}.ojp-report-sheet__section p{margin:0;white-space:pre-wrap}.ojp-report-sheet__empty{color:dimgray}.ojp-report-sheet__foot{display:flex;flex-wrap:wrap;justify-content:space-between;gap:12px;margin-top:20px;padding-top:8px;border-top:1px solid gray;color:dimgray;font-size:12px}';
 g.OJPhysicalResults=function(Page){
  var workflowScript;
  Page.prototype.mountCommonDocuments=async function(host,deployment,student,step){
   var self=this;host.textContent='평가 문서를 불러오는 중…';function path(id){return 'teacher/assessments/deployments/'+deployment+'/students/'+Math.max(0,Number(id)||0)+'/workflow';}
   try{var state=await this.api(path(student)),assets=state.clientAssets;if(!assets||!assets.script)throw Error('공통 평가 화면 자산을 확인하세요.');
    if(!g.OJP||!g.OJP.assessmentWorkflow){if(!workflowScript)workflowScript=new Promise(function(resolve,reject){var script=document.createElement('script');script.src=assets.script;script.onload=resolve;script.onerror=function(){workflowScript=null;reject(Error('평가 문서 도구를 불러오지 못했습니다.'));};document.head.appendChild(script);});await workflowScript;}
    if(!host.isConnected)return;host.__workflowController=g.OJP.assessmentWorkflow.mount(host,{actor:state.actor,state:state,assets:assets,step:step||'report',steps:['feedback','note','report','publication'],transport:function(command){return self.api(path(command.context.student),{command:command});},onStudentChange:function(id){var url=new URL(location.href);url.searchParams.set('student_id',id);history.replaceState(null,'',url);}});
   }catch(error){host.replaceChildren(node('p',error.message,'ojpc-dialog-error'),self.button('문서 다시 불러오기',function(){return self.mountCommonDocuments(host,deployment,student,step);}));}
  };
  /** Every roster page of the deployment, read with the first page's revisions so a changed roster is reported, not mixed. */
  Page.prototype.loadResults=async function(id){
   var items=[],query='',first,seen=new Set();
   do{
    var part=await this.api('teacher/assessments/deployments/'+id+'/results'+query);if(!first)first=part;
    if(first.rosterRevision!==part.rosterRevision||first.contextRevision!==part.contextRevision)throw Error('명단이 변경되었습니다. 다시 불러오세요.');
    items.push.apply(items,part.items);if(!part.nextCursor)break;
    if(seen.has(part.nextCursor))throw Error('명단의 다음 페이지를 확인할 수 없습니다.');seen.add(part.nextCursor);
    query='?'+new URLSearchParams({cursor:part.nextCursor,contextRevision:first.contextRevision,rosterRevision:first.rosterRevision});
   }while(true);
   return {meta:first,items:items};
  };
  /** Deployments of one activity (newest first, at most five pages) for the shared 배포본 selector and the deploy sheet. */
  Page.prototype.deploymentChoices=async function(sheet){
   var cache=this.deploymentChoiceCache||(this.deploymentChoiceCache={});if(cache[sheet])return cache[sheet];
   var items=[],before=0;
   for(var i=0;i<5;i++){var page=await this.api('teacher/assessments/deployments?sheet_id='+sheet+'&beforeId='+before);items.push.apply(items,page.items||[]);if(!page.nextBeforeId)break;before=page.nextBeforeId;}
   return cache[sheet]=items;
  };
  /** D-017: "그룹 · 활동 제목" options for every deployment of this activity. The choice stays in the address for the next phase. */
  Page.prototype.deploymentPicker=async function(id,stage){
   var self=this,selected=this.selectedDeployment||{},select=node('select',undefined,'ojp-select'),label=node('label',undefined,'ojpc-picker'),items=[];
   select.setAttribute('aria-label','배포본');select.dataset.pcDeploymentPicker='';
   if(selected.sheet){try{items=await this.deploymentChoices(selected.sheet);}catch(e){items=[];}}
   if(!items.some(function(r){return Number(r.id)===Number(id);}))items=[{id:id,title:selected.title||'',group_id:selected.group_id||0,class_id:0,targetTitle:selected.target||''}].concat(items);
   items.forEach(function(r){var o=node('option',(self.groupName(r)||'대상 없음')+' · '+(r.title||'평가')+' (배포 #'+r.id+')');o.value=String(r.id);select.append(o);});
   select.value=String(id);select.disabled=items.length<2;
   select.addEventListener('change',function(){var next=Number(select.value);if(self.busy){select.value=String(id);return;}
    self.run(function(){return stage==='report'?self.report(next):self.deployment(next,0,stage==='assessment'?'assessment':undefined);});});
   label.append(node('span','배포본','ojpc-picker__label'),select);return label;
  };
  /** The filter row every phase after 배포 starts with: 배포본 selector, phase filters, 새로고침. */
  Page.prototype.stepFilters=function(picker,extras,refresh){
   var bar=node('div',undefined,'ojp-filter-bar ojpc-step-filters');bar.setAttribute('role','group');bar.setAttribute('aria-label','배포본과 학생 필터');
   bar.append(picker);(extras||[]).forEach(function(n){bar.append(n);});if(refresh)bar.append(this.button('새로고침',refresh));return bar;
  };
  Page.prototype.deploymentSheet=async function(id){var cache=this.deploymentSheets||(this.deploymentSheets={});if(!cache[id])cache[id]=await this.api('teacher/assessments/deployments/'+id);return cache[id];};
  /** Mode 'assessment' (scores) or 'report' (feedback, 특기사항, release, print). selectedId is a submission to open. */
  Page.prototype.resultsPanel=function(id,data,mode,selectedId){
   var self=this,report=mode==='report',section=node('section',undefined,'ojpc-section ojpc-workbench'),head=node('div',undefined,'ojpc-workbench-head'),titleBox=node('div',undefined,'ojpc-workbench-title');
   var state={id:id,meta:data.meta,items:data.items,selected:new Set(),mode:mode,current:-1},view=this.resultsView={state:state,section:section};
   section.dataset.pcWorkbench=mode;
   var total=state.items.length,submitted=state.items.filter(function(i){return i.submission;}).length;
   titleBox.append(node('h2',report?'학생별 보고서':'학생 제출 평가'),node('p',[data.meta.target||'대상 그룹','전체 '+total+'명','제출 '+submitted+'명'].join(' · '),'ojpc-state'));
   var bar=node('div',undefined,'ojp-bulk-approve'),count=node('span',undefined,'ojp-bulk-approve__count');
   bar.setAttribute('role','toolbar');bar.setAttribute('aria-label','일괄 처리');count.setAttribute('aria-live','polite');
   if(report){
    var printWork=node('input'),printOption=node('label',undefined,'ojpc-choice');printWork.type='checkbox';printWork.checked=!!this.includeStudentWork;
    printWork.addEventListener('change',function(){self.includeStudentWork=printWork.checked;});printOption.append(printWork,node('span','학생 작성 내용 포함'));
    var printActions=node('span',undefined,'ojpc-actions');printActions.append(printOption,this.button('학생별 보고서 출력',function(){return self.printResults(view.state,printWork.checked);}));
    bar.append(this.button('피드백 일괄 승인',function(){return self.bulkFeedback(view.state);}),this.button('특기사항 일괄 승인',function(){return self.bulkPupilNotes(view.state);}),
     this.button('결과 일괄 공개',function(){return self.releaseDialog(view.state,targets(view.state));},true),printActions,
     this.button('배포 보고서',function(){return self.deploymentReport(id);}));
   }else bar.append(this.button('점수 일괄 승인',function(){return self.bulkScores(view.state);},true),this.button('점수 다운로드(CSV)',function(){return self.scoreCsv(view.state);}),this.button('새로고침',function(){return state.refresh(currentId());}));
   var clear=this.button('선택 해제',function(){state.selected.clear();boxes.forEach(function(b){b.checked=false;});sync();});bar.append(clear,count);
   head.append(titleBox,bar);section.append(head);
   var filters=this.rosterFilters||(this.rosterFilters={}),saved=filters[id+':'+mode]||(filters[id+':'+mode]={name:'',status:''});
   var body=node('div',undefined,'ojpc-workbench-body'),aside=node('div',undefined,'ojpc-roster'),detail=node('div',undefined,'ojpc-detail'),tools=node('div',undefined,'ojpc-results-filters'),search=node('input',undefined,'ojp-input'),filter=node('select',undefined,'ojp-select'),all=node('input'),allLabel=node('label',undefined,'ojpc-roster-all'),list=node('ul',undefined,'ojpc-roster-list'),boxes=[];
   search.type='search';search.value=saved.name;search.placeholder='학생 이름';search.setAttribute('aria-label','학생 이름 검색');
   var options=report?[['','전체'],['open','작성 중'],['released','공개'],['unscored','점수 미승인'],['missing','미제출']]:[['','전체'],['pending','평가 전'],['scored','점수 승인'],['missing','미제출']];
   filter.setAttribute('aria-label','상태');options.forEach(function(p){var o=node('option',p[1]);o.value=p[0];filter.append(o);});filter.value=saved.status;
   all.type='checkbox';allLabel.append(all,node('span','표시된 학생 모두 선택'));list.setAttribute('aria-label',report?'학생별 보고서 목록':'학생 제출 목록');
   tools.append(search,filter);aside.append(tools,allLabel,list);detail.setAttribute('aria-label','선택한 학생');detail.setAttribute('role','region');
   if(!report){var collapsed=!!(self.gradingRosterCollapsed&&self.gradingRosterCollapsed[id]),fold=self.button(collapsed?'학생 명단 펼치기':'학생 명단 접기',function(){collapsed=!collapsed;self.gradingRosterCollapsed=self.gradingRosterCollapsed||{};self.gradingRosterCollapsed[id]=collapsed;aside.hidden=collapsed;section.classList.toggle('is-roster-collapsed',collapsed);fold.textContent=collapsed?'학생 명단 펼치기':'학생 명단 접기';fold.setAttribute('aria-expanded',String(!collapsed));});fold.setAttribute('aria-expanded',String(!collapsed));aside.hidden=collapsed;section.classList.toggle('is-roster-collapsed',collapsed);head.append(fold);section.dataset.nativeGrading='';}

   function key(item){var s=item.submission;if(!s)return 'missing';if(!report)return scored(s)?'scored':'pending';if(!scored(s))return 'unscored';return s.state==='released'&&publication(item)==='공개'?'released':'open';}
   state.items.forEach(function(item,index){
    var s=item.submission,li=node('li',undefined,'ojpc-roster-card'),pick=node('input'),open=node('button',undefined,'ojpc-roster-card__open'),line=node('span',undefined,'ojpc-roster-card__badges');
    pick.type='checkbox';pick.disabled=!s;pick.setAttribute('aria-label',item.displayName+' 선택');pick.dataset.pcResultPick=String(index);boxes.push(pick);
    pick.addEventListener('change',function(){if(pick.checked)state.selected.add(index);else state.selected.delete(index);sync();});
    open.type='button';open.append(node('strong',item.displayName));
    if(!report){
     var max=maxScore(state.meta.criteria||[]);open.append(node('span',s?'제출 · '+(scored(s)?number(s.review.totalScore):'-')+' / '+number(max)+'점':'미제출','ojpc-state'));
     line.append(!s?badge('미제출'):scored(s)?badge('점수 승인','success'):badge('평가 전','warning'));
    }else if(!s)line.append(badge('미제출'));
    else{
     var fb=feedbackLabel(s),ns=noteOf(item).state,pl=publication(item);
     line.append(badge(scored(s)?'점수 승인':'점수 미승인',scored(s)?'success':'warning'),badge('피드백 '+fb,fb==='승인'?'success':fb==='초안'?'info':''),
      badge('특기사항 '+noteStates[ns],ns==='stale'?'warning':noteApproved(item)?'success':ns==='draft'?'info':''),badge(pl,pl==='공개'?'success':pl==='공개 후 수정'?'warning':''));
    }
    open.append(line);open.addEventListener('click',function(){self.run(function(){return select(index,true);});});
    li.append(pick,open);li.dataset.name=item.displayName;li.dataset.key=key(item);li.dataset.pcResult=s?String(s.id):'';list.append(li);
   });
   function visible(){return boxes.filter(function(b){return !b.disabled&&!b.closest('li').hidden;});}
   function apply(){saved.name=search.value;saved.status=filter.value;Array.from(list.children).forEach(function(li){li.hidden=!li.dataset.name.includes(saved.name.trim())||!!saved.status&&li.dataset.key!==saved.status;});sync();}
   function sync(){var shown=visible();all.checked=shown.length>0&&shown.every(function(b){return b.checked;});all.indeterminate=!all.checked&&shown.some(function(b){return b.checked;});count.textContent='선택 '+state.selected.size+'명 / 전체 '+state.items.length+'명';clear.disabled=!state.selected.size;}
   all.addEventListener('change',function(){visible().forEach(function(b){b.checked=all.checked;b.dispatchEvent(new Event('change'));});});
   search.addEventListener('input',apply);filter.addEventListener('change',apply);
   function currentId(){var item=state.items[state.current];return item&&item.submission?item.submission.id:null;}
   async function select(index,focus){
    if(index!==state.current&&detail.__gradeHasDirty&&detail.__gradeHasDirty()){
     var allowed=await new Promise(function(resolve){var done=false,body=node('div'),actions=node('div',undefined,'ojpc-actions'),dialog;body.append(node('p',report?'저장 전 피드백 초안이 있습니다. 저장하지 않고 이동해도 이 브라우저에 보관하며 승인·공개는 실행하지 않습니다.':'저장 전 교사 초안이 있습니다. 점수 확정과 학생 공개는 실행하지 않습니다.'),actions);
      function finish(ok){if(done)return;done=true;dialog.close();resolve(ok);}
      [['계속 편집',function(){finish(false);}],['저장하지 않고 이동',function(){detail.__discardGradeDraft();finish(true);}],['초안 저장 후 이동',async function(){try{await detail.__saveGradeDraft();if(detail.__gradeHasDirty())throw Error('저장 중 바뀐 입력이 있습니다. 다시 저장하세요.');finish(true);}catch(error){self.status.textContent=error.message;}}]].forEach(function(pair){var b=node('button',pair[0],'ojp-button');b.type='button';b.onclick=pair[1];actions.append(b);});dialog=self.modal(report?'피드백 초안을 저장할까요?':'채점 초안을 저장할까요?',body,{structured:false});dialog.addEventListener('cancel',function(){finish(false);});dialog.addEventListener('close',function(){if(!done){done=true;resolve(false);}});
     });if(!allowed)return;
     // Saving feedback refreshes its workbench. Continue in that live instance
     // instead of rendering the requested pupil into the detached old detail.
     if(!section.isConnected&&self.resultsView&&self.resultsView.state!==state){var fresh=self.resultsView.state,target=fresh.items.findIndex(function(item){return item.userId===state.items[index].userId;});if(target<0)throw Error('학생 명단이 바뀌었습니다. 현재 명단에서 다시 선택하세요.');return fresh.select(target,focus);}
    }
    detail.inert=true;
    detail.replaceChildren(node('p','선택한 학생의 자료를 확인하는 중입니다.','ojpc-state'));
    detail.__gradeHasDirty=null;detail.__saveGradeDraft=null;detail.__discardGradeDraft=null;
    state.current=index;if(!report){var currentUrl=new URL(location.href);currentUrl.searchParams.set('student_id',state.items[index].userId);history.replaceState(history.state,'',currentUrl);}Array.from(list.children).forEach(function(li,i){if(i===index)li.setAttribute('aria-current','true');else li.removeAttribute('aria-current');});
    try{await (report?self.reportPane(detail,state,index):self.scorePane(detail,state,index));}
    catch(error){detail.replaceChildren(node('p',error.message,'ojpc-dialog-error'));throw error;}
    finally{detail.inert=false;}
    if(focus){var h=detail.querySelector('h3');if(h)h.focus({preventScroll:true});}
   }
   state.select=select;state.step=function(delta){var order=state.items.map(function(_,i){return i;}).filter(function(i){return state.items[i].submission;}),at=order.indexOf(state.current),next=order[at+delta];if(next!==undefined)return select(next,true);};
   if(!state.items.length)section.append(node('p','현재 대상에 학생이 없습니다.','ojpc-empty-state'));
   else{body.append(aside,detail);section.append(body);}
   apply();
   state.refresh=async function(keep){var fresh=await self.loadResults(id),next=self.resultsPanel(id,fresh,mode,keep===undefined?currentId():keep);if(section.isConnected)section.replaceWith(next);await next.ready;};
   var fromUrl=Number(new URL(location.href).searchParams.get('student_id'));var start=selectedId?state.items.findIndex(function(i){return i.submission&&i.submission.id===Number(selectedId);}):state.items.findIndex(function(i){return i.userId===fromUrl;});if(start<0)start=state.items.findIndex(function(i){return i.submission;});
   section.ready=start>=0?select(start,false).catch(function(e){detail.replaceChildren(node('p',e.message,'ojpc-dialog-error'));}):Promise.resolve();
   if(start<0&&state.items.length)detail.append(node('p','제출한 학생이 없습니다.','ojpc-empty-state'));
   return section;
  };
  function targets(state){var chosen=state.items.filter(function(item,index){return state.selected.has(index);});return chosen.length?chosen:state.items;}
  function detailHead(item,host,deployment){var head=node('div',undefined,'ojpc-detail-head'),h=node('h3',item.displayName);h.tabIndex=-1;head.append(h);if(item.userId&&deployment){var link=node('a','피드백·특기사항·보고서','ojp-button ojp-button--tinted');link.href='/oj-console/addons/oj-physical-computing/assessments?view=report&deployment_id='+deployment+'&student_id='+item.userId;head.append(link);}host.append(head);return head;}
  function ticket(host){host.dataset.pcTicket=String(Number(host.dataset.pcTicket||0)+1);var t=host.dataset.pcTicket;return function(){return host.dataset.pcTicket===t;};}
  /** 평가: evidence, AI suggestion, criterion scores and 점수 승인 only. Feedback and 특기사항 are written in 보고서. */
  Page.prototype.scorePane=async function(host,state,index){
   var self=this,item=state.items[index],sub=item.submission,live=ticket(host);
   if(!sub){host.replaceChildren();detailHead(item,host,state.id);host.append(node('p','제출하지 않았습니다.','ojpc-empty-state'));return;}
   var row=await this.api('teacher/assessments/submissions/'+sub.id),dep=await this.deploymentSheet(state.id);if(!live())return;
   var path='teacher/assessments/deployments/'+state.id+'/students/'+item.userId+'/workflow',workflow=null,workflowError='';
   try{workflow=await this.api(path);}catch(error){workflowError=error.message;}if(!live())return;
   var sheet=dep.data.sheet,objective=row.data.objective,review=row.data.review,confirmed=['confirmed','reconfirmed','released'].includes(row.state);
   this.reviewDrafts=this.reviewDrafts||Object.create(null);var previous=this.reviewDrafts[sub.id],draft=previous;
   if(!draft||draft.revision!==row.revision){draft={revision:row.revision,scores:{},evidence:{},dirty:false,previous:previous&&previous.dirty?previous:null};sheet.rubric.forEach(function(r){var old=review&&(review.criteria||[]).find(function(c){return c.id===r.id;});draft.scores[r.id]=r.type==='execution'?Math.round((objective.score??0)*r.maxScore)/100:old?old.score:'';draft.evidence[r.id]=old&&old.evidence||'';});this.reviewDrafts[sub.id]=draft;}
   draft.evidence=draft.evidence||{};
   var stored=workflow&&workflow.gradeDraft,current=workflow&&String(workflow.source.metadata.submissionVersion)===String(sub.id),same=stored&&stored.basis.sourceRevision===workflow.source.sourceRevision&&stored.basis.rubricRevision===workflow.source.rubricRevision;
   if(current&&same&&!draft.dirty){sheet.rubric.forEach(function(r){if(r.type==='execution')return;var saved=stored.items[r.id]||{};draft.scores[r.id]=typeof saved.score==='number'?saved.score:'';draft.evidence[r.id]=saved.evidence||'';});}
   host.replaceChildren();var head=detailHead(item,host,state.id),approval=node('p',(confirmed?'교사 점수 확정':'점수 미확정')+' · 제출 #'+sub.id,'ojpc-state');approval.dataset.pcApproval='';head.append(approval);
   var layout=node('div',undefined,'ojpc-native-grading'),evidence=node('section',undefined,'ojpc-evidence'),rubric=node('section',undefined,'ojpc-native-rubric'),tabs=node('div',undefined,'ojpc-native-pane-tabs');
   layout.dataset.nativePane=this.gradingPane||'evidence';evidence.dataset.gradePane='evidence';rubric.dataset.gradePane='rubric';evidence.setAttribute('aria-label','제출 원문과 실행 근거');rubric.setAttribute('aria-label','루브릭 교사 채점');
   ['evidence','rubric'].forEach(function(k){var b=node('button',k==='evidence'?'제출물':'루브릭','ojp-button');b.type='button';b.setAttribute('aria-pressed',String(layout.dataset.nativePane===k));b.onclick=function(){self.gradingPane=k;layout.dataset.nativePane=k;tabs.querySelectorAll('button').forEach(function(t){t.setAttribute('aria-pressed',String(t===b));});};tabs.append(b);});host.append(tabs,layout);layout.append(evidence,rubric);
   evidence.append(node('h4','학생 제출·실행 근거'));this.appendEvidence(evidence,row,false);
   var summary=node('div',undefined,'ojpc-score-summary'),value=node('strong'),note=node('span'),fields=node('div',undefined,'ojpc-score-fields'),scores={},reasons={},status=node('p',undefined,'ojpc-state'),busy=false,pending=null;
   status.setAttribute('role','status');summary.append(value,note);rubric.append(summary,node('p',objective.status==='graded'?(objective.passed?'자동 동작 검사 통과':'자동 동작 조건을 확인하세요.'):'자동 검사 결과 확인이 필요합니다.','ojpc-state'));
   sheet.rubric.forEach(function(r){var automatic=r.type==='execution',control=node('input'),entry=node('div',undefined,'ojpc-score-field'),label=node('label',r.label+' / '+r.maxScore+'점'+(automatic?' · 엔진 고정':''));control.type='number';control.value=draft.scores[r.id];control.min=0;control.max=r.maxScore;control.step='.01';control.disabled=automatic;control.dataset.pcScore=r.id;control.setAttribute('aria-label',r.label+' 점수');label.append(control);entry.append(label,node('small',r.description,'ojpc-state'));scores[r.id]=control;
    if(!automatic){var reason=node('textarea',undefined,'ojp-textarea');reason.rows=2;reason.maxLength=2000;reason.value=draft.evidence[r.id]||'';reason.setAttribute('aria-label',r.label+' 판단 근거');reasons[r.id]=reason;entry.append(reason);reason.addEventListener('input',function(){draft.evidence[r.id]=reason.value;draft.dirty=true;refresh();});}
    control.addEventListener('input',function(){draft.dirty=true;refresh();});fields.append(entry);
   });rubric.append(fields,status);
   function refresh(){var complete=true,sum=0;sheet.rubric.forEach(function(r){var raw=scores[r.id].value,n=Number(raw);draft.scores[r.id]=raw;if(raw===''||!Number.isFinite(n)||n<0||n>r.maxScore)complete=false;else sum+=n;});value.textContent=complete?number(sum)+'점':'미채점 항목 있음';note.textContent=' / '+maxScore(sheet.rubric)+'점 · 자동 검사 '+(objective.score??0)+' / 100점';if(draft.dirty)status.textContent='저장 전 초안 · 확정 점수는 그대로입니다.';}
   function payloadItems(){var items={};sheet.rubric.forEach(function(r){if(r.type==='execution')return;items[r.id]=scores[r.id].value===''?{ungraded:true}:{score:Number(scores[r.id].value),evidence:reasons[r.id].value};});return items;}
   function controls(){save.disabled=busy||!current;next.disabled=save.disabled;confirm.disabled=busy;}
   async function saveDraft(){if(!current)throw Error(workflowError||'최신 제출판과 공통 평가 연결을 확인하세요.');if(!pending)pending={action:'grade.save',context:workflow.context,expectedRevision:workflow.revision,sourceRevision:workflow.source.sourceRevision,rubricRevision:workflow.source.rubricRevision,commandId:'physical-draft-'+Date.now()+'-'+Math.random().toString(36).slice(2),payload:{mode:'teacher',items:payloadItems()}};busy=true;controls();try{var sent=pending;workflow=await self.api(path,{command:sent});pending=null;draft.dirty=JSON.stringify(payloadItems())!==JSON.stringify(sent.payload.items);status.textContent='교사 초안을 저장했습니다. 점수 확정·문서 승인·학생 공개는 별도입니다.';return workflow;}catch(error){if([400,403,409].includes(error.status))pending=null;throw error;}finally{busy=false;controls();}}
   var actions=node('div',undefined,'ojpc-actions'),save=this.button('초안 저장',saveDraft),next=this.button('저장 후 다음 학생',async function(){await saveDraft();if(draft.dirty)throw Error('저장 중 바뀐 입력이 있습니다. 다시 저장하세요.');return state.step(1);}),confirm=this.button('점수 확정',async function(){if(pending)throw Error('이전 초안 저장 결과를 먼저 확인하세요.');var values={},criteriaEvidence={};for(var r of sheet.rubric){var raw=scores[r.id].value;if(raw===''||!scores[r.id].checkValidity())throw Error('미채점 항목과 허용 점수 범위를 확인하세요.');values[r.id]=Number(raw);if(r.type!=='execution'){if(!reasons[r.id].value.trim()){reasons[r.id].focus({preventScroll:true});throw Error('각 항목의 판단 근거를 입력하세요.');}criteriaEvidence[r.id]=reasons[r.id].value;}}await self.api('teacher/assessments/submissions/'+sub.id+'/review',{revision:row.revision,scores:values,criteriaEvidence:criteriaEvidence,approveFeedback:false});delete self.reviewDrafts[sub.id];await state.refresh(sub.id);self.status.textContent=item.displayName+' 점수를 확정했습니다. 문서 승인·학생 공개는 실행하지 않았습니다.';},true);
   save.dataset.nativeGradeAction='save';next.dataset.nativeGradeAction='save-next';confirm.dataset.nativeGradeAction='confirm';actions.append(save,next,confirm,this.button('AI 평가',function(){return self.ai('submission',row,null,{label:'점수에 적용',run:function(result){sheet.rubric.forEach(function(c){if(c.type==='execution')return;var hit=(result.criteria||[]).find(function(x){return x.id===c.id;});if(hit&&Number.isFinite(hit.score)&&hit.score>=0&&hit.score<=c.maxScore){scores[c.id].value=hit.score;reasons[c.id].value=hit.evidence||hit.feedback||reasons[c.id].value;draft.evidence[c.id]=reasons[c.id].value;}});draft.dirty=true;refresh();}});}),this.button('이전 학생',function(){return state.step(-1);}),this.button('다음 학생',function(){return state.step(1);}));rubric.append(actions);
   if(stored&&!same||draft.previous){status.textContent='제출·기준판이 다른 보관 초안이 있습니다. 현재 입력을 자동으로 덮지 않았습니다.';var view=this.button('보관 초안 확인',function(){var body=node('div');body.append(node('p','이전 초안은 현재 점수에 자동 반영하지 않습니다.'),node('pre',JSON.stringify(stored&&!same?stored:draft.previous,null,2)));self.modal('보관 초안',body);});rubric.append(view);}
   if(workflowError)status.textContent=workflowError+' 현재 입력과 원본 점수 확정 기능은 유지됩니다.';
   host.__gradeHasDirty=function(){return draft.dirty;};host.__saveGradeDraft=saveDraft;host.__discardGradeDraft=function(){delete self.reviewDrafts[sub.id];draft.dirty=false;};controls();refresh();
  };
  /** 보고서: 피드백 and 특기사항 are saved and approved separately; 결과 공개 for this student only. */
  Page.prototype.reportPane=async function(host,state,index){
   var self=this,item=state.items[index],s=item.submission,live=ticket(host);
   if(!s){host.replaceChildren();detailHead(item,host,state.id);host.append(node('p','제출하지 않았습니다.','ojpc-empty-state'));return;}
   var row=await this.api('teacher/assessments/submissions/'+s.id),dep=await this.api('teacher/assessments/deployments/'+state.id);if(!live())return;
   var review=row.data.review,canEdit=scored(s),approved=canEdit&&review.feedbackApproved!==false;
   var drafts=this.nativeFeedbackDrafts||(this.nativeFeedbackDrafts=Object.create(null)),studentBase=JSON.stringify([this.config.userId||0,dep.parent_id,state.id,item.userId]),base=JSON.stringify([studentBase,s.id]),basis=JSON.stringify([base,row.revision,dep.data.sheetRevision,dep.data.sheet.rubric,state.meta.criteria]),seed={};
   sections.forEach(function(f){seed[f[0]]=review&&review[f[0]]||'';});
   var draft=drafts[basis]||(drafts[basis]={base:base,studentBase:studentBase,basis:basis,revision:row.revision,fields:Object.assign({},seed),dirty:false}),older=Object.values(drafts).filter(function(d){return d.studentBase===studentBase&&d.basis!==basis&&d.dirty;}).at(-1);
   // Permission and current versions were re-read above. A former version is
   // retained for explicit inspection, never rebound to the current submission.
   draft.denied=false;
   if(!this.nativeFeedbackUnload){this.nativeFeedbackUnload=true;g.addEventListener('beforeunload',function(event){if(self.root.isConnected&&Object.values(drafts).some(function(d){return d.dirty;})){event.preventDefault();event.returnValue='';}});}
   host.replaceChildren();var head=detailHead(item,host,state.id),line=node('p',undefined,'ojpc-roster-card__badges');
   line.append(badge(canEdit?'점수 승인 · '+number(review.totalScore)+'점':'점수 미승인',canEdit?'success':'warning'),badge(publication(item)||'미공개'));head.append(line);
   var fb=this.section('피드백',!canEdit?'점수를 먼저 승인하세요.':approved?'승인됨 · 고치면 다시 승인해야 합니다.':written(review)?'초안 · 승인 전':'작성 전'),inputs={};
   fb.classList.add('ojpc-feedback-panel');fb.body.append(node('p','학생이 읽는 내용입니다. 학생에게 직접 말하듯 씁니다.','ojpc-state'));
   var draftStatus=node('p',undefined,'ojpc-state');draftStatus.setAttribute('role','status');fb.body.append(draftStatus);
   sections.forEach(function(f){var area=node('textarea');area.rows=f[0]==='feedback'?4:3;area.value=draft.fields[f[0]];area.disabled=!canEdit;area.dataset['pc'+f[0][0].toUpperCase()+f[0].slice(1)]='';inputs[f[0]]=area;area.addEventListener('input',remember);
    var label=node('label',undefined,'ojpc-field');label.append(node('span',f[1]),area);fb.body.append(label);});
   function bundle(){var out={};sections.forEach(function(f){out[f[0]]=inputs[f[0]].value;});return out;}
   function remember(){draft.fields=bundle();draft.dirty=JSON.stringify(draft.fields)!==JSON.stringify(seed);draftStatus.textContent=draft.dirty?'저장 전 피드백 · 이 학생과 제출·기준판의 초안을 이 브라우저에 보관 중입니다.':'저장된 피드백';}
   async function saveFeedback(approve){
    if(draft.denied)throw Error('권한을 다시 확인한 뒤 이 학생의 피드백을 여세요. 보관 초안은 유지됩니다.');
    remember();var captured=bundle(),disabled=Object.values(inputs).map(function(area){var was=area.disabled;area.disabled=true;return [area,was];});
    try{await self.api('teacher/assessments/submissions/'+s.id+'/feedback',Object.assign({revision:row.revision,approve:approve},captured));draft.dirty=false;delete drafts[basis];await state.refresh(s.id);self.status.textContent=approve?item.displayName+' 피드백을 승인했습니다.'+(s.state==='released'?' 다시 공개해야 학생 화면에 반영됩니다.':''):item.displayName+' 피드백을 저장했습니다. 승인 전까지 공개되지 않습니다.';}
    catch(error){if(error.status===401||error.status===403)draft.denied=true;throw error;}
    finally{disabled.forEach(function(pair){pair[0].disabled=draft.denied||pair[1];});}
   }
   host.__gradeHasDirty=function(){return draft.dirty;};host.__saveGradeDraft=function(){return saveFeedback(false);};host.__discardGradeDraft=function(){/* Explicit move keeps this version's local feedback draft. */};remember();
   if(older){var prior=this.button('보관 피드백 초안 보기',function(){var body=node('div'),text=node('textarea');text.readOnly=true;text.rows=12;text.setAttribute('aria-label','이전 판의 피드백 초안');text.value=sections.map(function(f){return f[1]+'\n'+(older.fields[f[0]]||'');}).join('\n\n');body.append(node('p','제출 또는 평가 기준판이 다른 초안입니다. 현재 입력·저장본·승인본을 바꾸지 않습니다.'),text);self.modal('이전 판의 피드백 초안',body);});fb.body.append(node('p','이전 판의 미저장 피드백은 현재 입력에 자동 반영하지 않았습니다.','ojpc-state'),prior);}
   if(canEdit){
    var fa=node('div',undefined,'ojpc-actions');
    fa.append(this.button('AI 초안 요청',function(){return self.ai('submission',row,null,{label:'피드백에 적용',run:function(r){var p=Page.aiBundle(r);sections.forEach(function(f){if(p[f[0]])inputs[f[0]].value=p[f[0]];});remember();}});}),
     this.button('피드백 저장',function(){return saveFeedback(false);}),this.button('피드백 승인',function(){return saveFeedback(true);}));
    fb.body.append(fa);
   }
   var notes=this.section('특기사항','교사 관찰·평가 근거로 작성합니다. 결과 공개 때 "특기사항도 공개"를 고른 경우에만 학생에게 보입니다.');notes.classList.add('ojpc-note-panel');
   host.append(fb,notes);
   try{await this.pupilNotePanel(notes.body,state.id,s.id,function(){return state.refresh(s.id);});}catch(e){notes.body.append(node('p',e.message,'ojpc-state'));}
   var release=node('div',undefined,'ojpc-actions ojpc-release-one'),one=this.button('결과 공개',function(){return self.releaseDialog(state,[item]);},true);one.disabled=!canEdit;
   release.append(one,this.button('이전 학생',function(){return state.step(-1);}),this.button('다음 학생',function(){return state.step(1);}));host.append(release);
  };
  /** OJP.confirm when the platform provides it; otherwise this add-on's own dialog (never window.confirm). */
  Page.prototype.confirmBulk=function(title,lines,label){
   if(g.OJP&&typeof g.OJP.confirm==='function')return g.OJP.confirm({title:title,message:lines.join(' '),confirmLabel:label});
   var self=this;return new Promise(function(resolve){
    var body=node('div'),actions=node('div',undefined,'ojpc-actions'),ok=node('button',label,'ojp-button ojp-button--primary'),accepted=false;ok.type='button';
    lines.forEach(function(line){body.append(node('p',line));});actions.append(ok);body.append(actions);
    var d=self.modal(title,body);d.dataset.pcBulkConfirm='';ok.addEventListener('click',function(){accepted=true;d.close();});d.addEventListener('close',function(){resolve(accepted);});
   });
  };
  /** Sends the existing single-student request for each ready student in order, then shows each student's outcome. */
  Page.prototype.executeBulk=async function(state,title,plan,send){
   var ready=plan.filter(function(p){return !p.skip;});
   for(var p of ready){try{await send(p);p.outcome='성공';}catch(e){p.outcome='실패';p.reason=e.message;}}
   try{await state.refresh();}catch(e){this.status.textContent=e.message;}
   this.bulkOutcome(title,plan.map(function(p){return {name:p.name,outcome:p.skip?'건너뜀':p.outcome,reason:p.skip||p.reason||''};}));
  };
  Page.prototype.runBulk=async function(state,title,label,plan,send,note){
   var ready=plan.filter(function(p){return !p.skip;}),skipped=plan.filter(function(p){return p.skip;});
   if(!ready.length){this.bulkOutcome(title,plan.map(function(p){return {name:p.name,outcome:'건너뜀',reason:p.skip};}));return;}
   var lines=['대상 '+ready.length+'명, 건너뜀 '+skipped.length+'명'+(skipped.length?' ('+reasons(skipped)+')':'')+'.'].concat(note?[note]:[]);
   if(!await this.confirmBulk(title,lines,label))return;
   return this.executeBulk(state,title,plan,send);
  };
  Page.prototype.bulkOutcome=function(title,rows){
   var body=node('div'),list=node('ul',undefined,'ojpc-bulk-results'),tally={};
   rows.forEach(function(r){tally[r.outcome]=(tally[r.outcome]||0)+1;var li=node('li');li.dataset.outcome=r.outcome;li.append(node('strong',r.name),node('span',' '+r.outcome+(r.reason?' · '+r.reason:'')));list.append(li);});
   var summary=['성공','건너뜀','실패'].map(function(k){return k+' '+(tally[k]||0)+'명';}).join(' · ');
   body.append(node('p',summary),list);this.status.textContent=title+': '+summary;var d=this.modal(title+' 결과',body);d.dataset.pcBulkResult='';
  };
  /** A proposal is the unsaved score draft in this window or a ready AI draft; the automatic criterion always comes from the server. */
  Page.prototype.scoreProposal=async function(item,criteria){
   var s=item.submission,manual=criteria.filter(function(c){return c.type!=='execution';}),scores={},draft=this.reviewDrafts&&this.reviewDrafts[s.id];
   function valid(c,v){return v!==''&&v!==null&&v!==undefined&&Number.isFinite(Number(v))&&Number(v)>=0&&Number(v)<=c.maxScore;}
   if(draft&&draft.revision===s.revision&&manual.every(function(c){return valid(c,draft.scores[c.id]);})){manual.forEach(function(c){scores[c.id]=Number(draft.scores[c.id]);});return {scores:scores};}
   if(!manual.length)return {scores:scores};
   var status=await this.api('teacher/assessments/submissions/'+s.id+'/ai'),r=status&&status.result;
   if(!r||!['ready','needs_review'].includes(r.state))return null;
   if(!manual.every(function(c){var hit=(r.criteria||[]).find(function(x){return x.id===c.id;});if(hit&&valid(c,hit.score))scores[c.id]=Number(hit.score);return hit&&valid(c,hit.score);}))return null;
   return {scores:scores};
  };
  Page.prototype.bulkScores=async function(state){
   var self=this,plan=[],criteria=state.meta.criteria||[];
   this.status.textContent='점수 제안을 확인하는 중…';
   try{
    for(var item of targets(state)){
     var s=item.submission,p={name:item.displayName,item:item};plan.push(p);
     if(!s){p.skip='미제출';continue;}if(scored(s)){p.skip='이미 점수 승인';continue;}
     try{p.proposal=await this.scoreProposal(item,criteria);}catch(e){p.skip='점수 제안 확인 실패';continue;}
     if(!p.proposal)p.skip='점수 제안 없음';
    }
   }finally{this.status.textContent='';}
   return this.runBulk(state,'점수 일괄 승인','점수 승인',plan,function(p){
    return self.api('teacher/assessments/submissions/'+p.item.submission.id+'/review',{revision:p.item.submission.revision,scores:p.proposal.scores,approveFeedback:false});
   },'피드백과 특기사항은 바꾸지 않습니다.');
  };
  /** 점수 다운로드(CSV): the loaded roster with each criterion; unapproved scores are left blank. */
  Page.prototype.scoreCsv=function(state){
   var criteria=state.meta.criteria||[],rows=[['학생','제출','점수 승인','총점'].concat(criteria.map(function(c){return c.label+' ('+c.maxScore+')';}))];
   state.items.forEach(function(item){var s=item.submission,ok=scored(s);rows.push([item.displayName,s?'제출':'미제출',ok?'승인':'미승인',ok?number(s.review.totalScore):''].concat(criteria.map(function(c){var hit=ok&&(s.review.criteria||[]).find(function(x){return x.id===c.id;});return hit?number(hit.score):'';})));});
   var text=rows.map(function(r){return r.map(function(v){v=String(v);return /[",\n]/.test(v)?'"'+v.replace(/"/g,'""')+'"':v;}).join(',');}).join('\r\n');
   var url=URL.createObjectURL(new Blob(['﻿'+text+'\r\n'],{type:'text/csv;charset=utf-8'})),a=node('a');a.href=url;a.download='physical-scores-'+state.id+'.csv';document.body.append(a);a.click();a.remove();setTimeout(function(){URL.revokeObjectURL(url);},1000);
   this.status.textContent=state.items.length+'명의 점수를 내려받았습니다.';
  };
  Page.prototype.bulkFeedback=function(state){
   var self=this,plan=targets(state).map(function(item){var s=item.submission,p={name:item.displayName,item:item};
    p.skip=!s?'미제출':!scored(s)?'점수 미승인':feedbackApproved(s)?'이미 피드백 승인':!written(s.review)?'피드백 미작성':'';return p;});
   return this.runBulk(state,'피드백 일괄 승인','피드백 승인',plan,function(p){
    return self.api('teacher/assessments/submissions/'+p.item.submission.id+'/feedback',{revision:p.item.submission.revision,approve:true});
   },'점수·특기사항과 공개 상태는 바꾸지 않습니다. 이미 공개한 학생은 다시 공개해야 반영됩니다.');
  };
  /** 결과 공개 확인 창: scope, approved feedback and the optional approved 특기사항 (off by default), for the given students. */
  Page.prototype.releaseDialog=function(state,items){
   var self=this,body=node('div',undefined,'ojpc-release-options'),summary=node('p',undefined,'ojpc-state'),detail=node('p',undefined,'ojpc-state'),actions=node('div',undefined,'ojpc-actions'),title=items.length===1?'결과 공개':'결과 일괄 공개';
   summary.setAttribute('aria-live','polite');
   var scope=node('fieldset',undefined,'ojpc-choice-group'),scopeInputs={};scope.append(node('legend','점수 공개 범위'));
   [['total','총점'],['criteria','총점과 기준별 점수']].forEach(function(p){var r=node('input'),l=node('label',undefined,'ojpc-choice');r.type='radio';r.name='pc-release-scope-'+self.pageId;r.value=p[0];r.checked=p[0]==='criteria';l.append(r,node('span',p[1]));scope.append(l);scopeInputs[p[0]]=r;});
   function check(text,on){var box=node('input'),l=node('label',undefined,'ojpc-choice');box.type='checkbox';box.checked=on;l.append(box,node('span',text));body.append(l);return box;}
   body.append(scope);var feedback=check('피드백 공개 (승인된 학생만)',true),notes=check('특기사항도 공개 (승인된 학생만)',false);notes.dataset.pcReleaseNotes='';
   body.append(summary,detail,actions);
   function options(){return {scope:scopeInputs.total.checked?'total':'criteria',feedback:feedback.checked,notes:notes.checked};}
   function plan(){var o=options();return items.map(function(item){var s=item.submission,p={name:item.displayName,item:item};
    p.skip=!s?'미제출':!scored(s)?'점수 미승인':s.state==='released'&&!changedFor(item,o)?'이미 공개':'';return p;});}
   function render(){var list=plan(),ready=list.filter(function(p){return !p.skip;}),skipped=list.filter(function(p){return p.skip;}),o=options();
    summary.textContent='대상 '+ready.length+'명, 건너뜀 '+skipped.length+'명'+(skipped.length?' ('+reasons(skipped)+')':'')+'.';
    var noFeedback=ready.filter(function(p){return !feedbackApproved(p.item.submission);}).length,noNote=ready.filter(function(p){return !noteApproved(p.item);}).length;
    detail.textContent=[o.feedback?(noFeedback?'피드백이 승인되지 않은 '+noFeedback+'명은 피드백 없이 공개됩니다.':'승인한 피드백을 함께 공개합니다.'):'피드백은 공개하지 않습니다.',
     o.notes?(noNote?'특기사항이 승인되지 않은 '+noNote+'명은 특기사항 없이 공개됩니다.':'승인한 특기사항을 함께 공개합니다.'):'특기사항은 공개하지 않습니다.'].join(' ');
    send.disabled=!ready.length;}
   var send=this.button('공개',async function(){var o=options(),list=plan();d.close();
    await self.executeBulk(state,title,list,function(p){return self.api('teacher/assessments/submissions/'+p.item.submission.id+'/release',{revision:p.item.submission.revision,confirmed:true,scope:o.scope,feedback:o.feedback,includeNotes:o.notes});});
   },true);actions.append(send);
   body.addEventListener('change',render);render();var d=this.modal(title,body);d.dataset.pcReleaseDialog='';
  };
  /** 특기사항 일괄 승인: only a teacher-saved draft whose evidence still matches. The existing per-student
   *  records endpoint rechecks scope, latest submission, revision and sourceHash for each approval. */
  Page.prototype.bulkPupilNotes=async function(state){
   var self=this,plan=[],base='teacher/assessments/deployments/'+state.id+'/records/',open=false;
   var skips={empty:'특기사항 미작성',approved:'이미 승인',included:'이미 승인',stale:'근거 변경 · 재확인 필요'};
   this.status.textContent='특기사항 상태를 확인하는 중…';
   try{
    for(var item of targets(state)){
     var s=item.submission,p={name:item.displayName,item:item};plan.push(p);
     if(!s){p.skip='미제출';continue;}if(open){p.skip='활동 마감 전';continue;}if(!scored(s)){p.skip='교사 평가 미확정';continue;}
     try{p.note=await this.api(base+s.id);}catch(e){p.skip='특기사항 확인 실패';continue;}
     if(!p.note.closed)open=true;
     p.skip=p.note.reason||(p.note.state==='draft'?'':skips[p.note.state]||'승인할 수 없는 상태');
    }
   }finally{this.status.textContent='';}
   return this.runBulk(state,'특기사항 일괄 승인','특기사항 승인',plan,function(p){
    return self.api(base+p.item.submission.id,{action:'approve',revision:p.note.revision,sourceHash:p.note.sourceHash});
   },'저장한 초안만 승인합니다. 점수·피드백 승인과 공개 상태는 바꾸지 않습니다. 학생에게는 결과 공개 때 "특기사항도 공개"를 고른 경우에만 보입니다.');
  };
  /** One sheet per student. Teacher output includes unpublished content; the footer states what is approved and public. */
  Page.prototype.reportSheet=function(meta,item,date){
   var s=item.submission,review=s&&s.review,sheet=node('article',undefined,'ojp-report-sheet'),head=node('header',undefined,'ojp-report-sheet__head'),title=node('div');
   title.append(node('p','피지컬 컴퓨팅'+(meta.target?' · '+meta.target:''),'ojp-report-sheet__meta'),node('h2',meta.title||''));head.append(title,node('div',item.displayName,'ojp-report-sheet__student'));sheet.append(head);
   var criteria=review&&Array.isArray(review.criteria)?review.criteria:(meta.criteria||[]),score=node('div',undefined,'ojp-report-sheet__score');
   score.append(node('span','점수'),node('strong',scored(s)?number(review.totalScore)+' / '+number(maxScore(criteria)):'승인 전'));sheet.append(score);
   if(criteria.length){
    var table=node('table'),row=table.createTHead().insertRow(),body=table.createTBody();
    ['평가 기준','수준','점수'].forEach(function(t){var th=node('th',t);th.scope='col';row.append(th);});
    criteria.forEach(function(c){var tr=body.insertRow();tr.insertCell().textContent=c.label;tr.insertCell().textContent='-';tr.insertCell().textContent=(scored(s)&&c.score!==undefined?number(c.score):'-')+' / '+number(c.maxScore);});
    sheet.append(table);
   }
   sections.forEach(function(p){var part=node('section',undefined,'ojp-report-sheet__section'),text=review?String(review[p[0]]||'').trim():'';part.append(node('h3',p[1]),text?node('p',text):node('p','작성하지 않음','ojp-report-sheet__empty'));sheet.append(part);});
   var n=noteOf(item),notePart=node('section',undefined,'ojp-report-sheet__section'),noteText=String(n.text||'').trim();
   notePart.append(node('h3','특기사항'),noteText?node('p',noteText):node('p','작성하지 않음','ojp-report-sheet__empty'));sheet.append(notePart);
   var p=pub(item),foot=node('footer',undefined,'ojp-report-sheet__foot'),noteLine='특기사항 '+(noteApproved(item)?'승인':'미승인')+(n.state==='stale'?'(재확인 필요)':'')+' · '+(s&&s.state==='released'&&p.notes&&p.note?'공개 포함':'공개 미포함');
   foot.append(node('span','작성일 '+date),node('span',s?[scored(s)?'점수 승인':'점수 미승인',feedbackApproved(s)?'피드백 승인':'피드백 미승인',publication(item)].join(' · '):'미제출'),node('span',noteLine));sheet.append(foot);
   return sheet;
  };
  Page.prototype.studentWorkSections=async function(state,item){
   try{
    var source=await this.api('teacher/assessments/deployments/'+state.id+'/receipts/'+item.submission.id);
    if(!source||Number(source.id)!==Number(item.submission.id)||(item.submission.createdAt!==undefined&&source.created_at!==item.submission.createdAt)
     ||(source.parent_id!==undefined&&Number(source.parent_id)!==Number(state.id))||(source.revision!==undefined&&source.revision!==item.submission.revision)){
     var changed=Error('보고서와 제출 원문이 달라 출력하지 않았습니다. 새로고침 후 다시 출력하세요.');changed.sourceChanged=true;throw changed;
    }
    var data=source.data||{},files=data.project&&data.project.files,sections=[];
    Object.keys(files||{}).forEach(function(name){if(/\.(ts|py|ino|cpp|c|h)$/.test(name)&&typeof files[name]==='string'&&files[name].trim())sections.push({label:'코드 · '+name,text:files[name]});});
    if(typeof data.explanation==='string'&&data.explanation.trim())sections.push({label:'학생 설명',text:data.explanation});
    return sections.length?sections:[{label:'학생 작성 내용',text:'이 제출에 저장된 학생 작성 내용이 없습니다.'}];
   }catch(e){if(e.sourceChanged)throw e;return [{label:'학생 작성 내용',text:'학생 작성 원문을 불러오지 못했습니다. 권한 또는 제출 기록을 다시 확인하세요.'}];}
  };
  Page.prototype.studentWorkSheet=function(meta,item,sections){
   var data={student:item.displayName,activity:meta.title||'평가',sections:sections};
   if(g.OJP&&typeof g.OJP.reportStudentWork==='function')return g.OJP.reportStudentWork(data);
   var sheet=node('article',undefined,'ojp-report-sheet ojp-report-sheet--student-work'),head=node('header',undefined,'ojp-report-sheet__head'),title=node('div');
   sheet.style.cssText='height:auto;max-height:none;overflow:visible;break-before:page;break-inside:auto';
   title.append(node('p',data.activity,'ojp-report-sheet__meta'),node('h2','학생 작성 내용'));head.append(title,node('div',data.student,'ojp-report-sheet__student'));sheet.append(head);
   sections.forEach(function(part){var section=node('section',undefined,'ojp-report-sheet__section'),text=node('pre',part.text);text.style.cssText='white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-word;max-height:none;overflow:visible';section.append(node('h3',part.label),text);sheet.append(section);});
   return sheet;
  };
  Page.prototype.printResults=async function(state,includeStudentWork){
   var self=this,date=today(),chosen=targets(state).filter(function(item){return item.submission;});
   if(!chosen.length)throw Error('출력할 학생이 없습니다. 제출한 학생이 있는지 확인하세요.');
   var sheets=[],title=(state.meta.title||'평가')+' 학생별 보고서';
   for(var item of chosen){sheets.push(self.reportSheet(state.meta,item,date));if(includeStudentWork)sheets.push(self.studentWorkSheet(state.meta,item,await self.studentWorkSections(state,item)));}
   if(g.OJP&&typeof g.OJP.printReports==='function'){g.OJP.printReports(sheets,{title:title});this.status.textContent=sheets.length+'명의 보고서를 출력합니다.';return;}
   // Platforms before D-016: a separate window with the same sheet classes and a minimal print style.
   var w=g.open('','_blank');if(!w)throw Error('새 창을 열 수 없습니다. 팝업 차단을 해제한 뒤 다시 시도하세요.');
   var doc=w.document;doc.open();doc.write('<!doctype html><html lang="ko"><head><meta charset="utf-8"><title></title><style>'+printStyle+'</style></head><body></body></html>');doc.close();
   doc.title=title;sheets.forEach(function(sheet){doc.body.append(doc.importNode(sheet,true));});w.focus();w.print();
   this.status.textContent=sheets.length+'명의 보고서를 출력합니다.';
  };
 };
})(window);
