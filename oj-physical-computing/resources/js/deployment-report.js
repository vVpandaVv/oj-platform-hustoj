(function(g){
 'use strict';
 var labels={evidence:'활동 결과와 근거',observations:'관찰한 점',nextLesson:'다음 수업에서 보완할 점'};
 function node(tag,text){var n=document.createElement(tag);if(text!==undefined)n.textContent=text;return n;}
 function score(n){return String(Math.round(n*100)/100);}
 async function draft(page,path,title){
  var query='',seen=new Set(),first,counts={all:0,pending:0,missing:0,confirmed:0},marks=new Map(),examples=[];
  do{
   var part=await page.api(path+'/evidence'+query);
   if(!first)first=part;
   if(first.rosterRevision!==part.rosterRevision||first.contextRevision!==part.contextRevision)throw Error('명단이 변경되었습니다. 초안을 다시 채우세요.');
   for(var learner of part.items){
    counts.all++;var s=learner.submission;if(!s){counts.missing++;continue;}
    if(s.scores===null)counts.pending++;else{
     counts.confirmed++;
     for(var c of first.criteria){var v=s.scores[c.id];if(Number.isFinite(v)){var m=marks.get(c.id)||[0,0];m[0]++;m[1]+=v;marks.set(c.id,m);}}
    }
    if(examples.length<24){
     var checks=s.checks.map(function(check){return check.name+': '+(check.passed===true?'통과':check.passed===false?'미통과':'판정 없음');});
     examples.push([learner.name+' · 제출 #'+s.id+' · '+(s.scores===null?'평가 미확정':'평가 확정'),
      '제출 코드 ('+s.file+', 발췌): '+(s.code||'기록 없음'),'공개 동작 검사: '+(checks.slice(0,8).join(', ')||'기록 없음')+(checks.length>8?' 외 '+(checks.length-8)+'개':''),
      '학생 설명 (발췌): '+(s.explanation||'기록 없음')].join('\n'));
    }
   }
   if(!part.nextCursor)break;
   if(seen.has(part.nextCursor))throw Error('명단의 다음 페이지를 확인할 수 없습니다.');
   seen.add(part.nextCursor);query='?'+new URLSearchParams({cursor:part.nextCursor,contextRevision:first.contextRevision,rosterRevision:first.rosterRevision});
  }while(true);
  var rows=[title+' · '+first.target+' · 배포 원본 v'+first.sheetRevision,
   '보드: '+(first.board==='arduino-uno'?'Arduino Uno R3':'micro:bit'),
   '설계 회로: '+(first.connections.map(function(c){return c.label+' (핀 '+c.pin+')';}).join(', ')||'핀 연결 없음'),
   '현재 대상 '+counts.all+'명 · 미제출 '+counts.missing+'명 · 제출 후 미확정 '+counts.pending+'명 · 확정 '+counts.confirmed+'명'];
  for(var criterion of first.criteria){var mark=marks.get(criterion.id);rows.push(criterion.label+' · 확정 '+(mark?mark[0]:0)+'명 · 평균 '+(mark?score(mark[1]/mark[0])+' / '+criterion.maxScore+'점':'없음'));}
  rows.push('학생별 최신 제출 근거 ('+examples.length+' / '+(counts.pending+counts.confirmed)+'명 발췌)');
  return rows.join('\n')+(examples.length?'\n\n'+examples.join('\n\n'):'');
 }
 g.OJPhysicalReport=function(Page){
  function selectedSubmission(page){var v=page.resultsView,item=v&&v.state.items[v.state.current];return item&&item.submission?item.submission.id:undefined;}
  /** D-017 보고서 phase: 배포본 selector, then the student workbench (피드백 · 특기사항 · 공개 · 출력). The group report is a secondary dialog. */
  Page.prototype.report=async function(id,selectedId){
   var self=this,context=await this.api('teacher/assessments/deployments/'+id+'/receipts/context');
   this.reset();this.remember(id,'report');this.tab='deployments';
   var parent=Number(context.parent_id);this.selectedDeployment={id:id,sheet:parent>0?parent:(this.selectedDeployment&&this.selectedDeployment.sheet),title:context.title,group_id:context.group_id};
   if(Number(context.group_id)>0)await this.loadGroupTitles(Number(context.group_id));
   var results=null,resultError='';try{results=await this.loadResults(id);}catch(e){resultError=e.message||'학생별 결과를 불러오지 못했습니다.';}
   var target=this.targetLabel(context);
   this.workflowHeader({title:context.title,subtitle:(target?target+' · ':'')+'배포 #'+id+' · '+(context.state==='closed'?'제출 마감':'제출 중'),state:this.stateLabel(context.state),stage:'report',backLabel:'평가 목록',
    onBack:function(){self.tab='deployments';return self.home();},
    actions:[this.button('세부 설정',function(){return self.pupilSettings(id,function(){return self.report(id,selectedSubmission(self));});})],
    complete:['criteria','author','review','assignment','submissions','assessment'],
    destinations:{submissions:function(){return self.deployment(id);},assessment:function(){return self.deployment(id,0,'assessment');},report:function(){}}});
   var picker=await this.deploymentPicker(id,'report');
   this.content.append(this.stepFilters(picker,[],function(){return self.report(id,selectedSubmission(self));}));
   var shared=node('section',undefined,'ojpc-common-documents');shared.setAttribute('aria-label','피드백·특기사항·보고서');this.content.append(shared);
   var chosen=results&&results.items.find(function(item){return item.submission&&item.submission.id===Number(selectedId);});this.mountCommonDocuments(shared,id,chosen?chosen.userId:Number(new URL(location.href).searchParams.get('student_id'))||0,'report');
   var legacy=node('details',undefined,'ojpc-legacy-report');legacy.append(node('summary','기존 보고서·특기사항 기록'));this.content.append(legacy);
   if(results){var panel=this.resultsPanel(id,results,'report',selectedId);legacy.append(panel);await panel.ready;}
   else{var failed=this.section('학생별 보고서');failed.body.append(node('p',resultError));this.content.append(failed);}
  };
  /** 배포 보고서 (교사 전용, 그룹 단위): 활동 결과와 근거 · 관찰한 점 · 다음 수업에서 보완할 점, plus the 특기사항 marked 보고서에 포함. */
  Page.prototype.deploymentReport=async function(id){
   var self=this,path='teacher/assessments/deployments/'+id+'/report',saved=await this.api(path),fields={},buttons=node('div'),body=node('div'),drafts=this.reportDrafts||(this.reportDrafts={});
   var section=this.section('배포 보고서','교사 전용 · '+(saved.board==='arduino-uno'?'Arduino Uno R3':'micro:bit')+' · 학생에게 보이지 않습니다.');
   section.setAttribute('data-ojp-teacher-report','');buttons.className='ojpc-actions';body.append(section);
   function dirty(){return Object.keys(labels).some(function(k){return fields[k].value!==saved.fields[k];});}
   function guard(title,action,needed){
    if(!needed)return action();
    var box=node('div'),actions=node('div');actions.className='ojpc-actions';box.append(node('p',title),actions);
    actions.append(self.button('계속 진행',async function(){dialog.close();await action();}));var dialog=self.modal('입력 내용 확인',box);
   }
   var status=node('p');status.className='ojpc-state';status.setAttribute('role','status');
   function refresh(){status.textContent=(saved.revision?'서버 저장본 v'+saved.revision+' · '+saved.savedAt+' UTC':'아직 저장된 보고서가 없습니다.')+(dirty()?' · 저장하지 않은 변경':'');
    drafts[id]=dirty()?{revision:saved.revision,values:Object.fromEntries(Object.keys(fields).map(function(k){return [k,fields[k].value];}))}:null;}
   var fill=this.button('활동 근거로 초안 채우기',function(){return guard('현재 활동 결과와 근거를 최신 제출 근거로 바꿀까요?',async function(){
    var old=fields.evidence.value,next=await draft(self,path,saved.title);
    if(old!==fields.evidence.value)throw Error('초안을 만드는 동안 내용이 바뀌었습니다. 다시 시도하세요.');
    fields.evidence.value=next;refresh();
   },!!fields.evidence.value);});
   section.body.append(fill);
   // Unsaved text survives closing the dialog in this window while the server copy is unchanged.
   var kept=drafts[id]&&drafts[id].revision===saved.revision?drafts[id].values:null;
   Object.keys(labels).forEach(function(k){var label=node('label'),area=node('textarea');label.className='ojpc-field';area.rows=k==='evidence'?10:3;area.value=kept?kept[k]:saved.fields[k];fields[k]=area;area.oninput=refresh;label.append(node('span',labels[k]),area);section.body.append(label);});
   var save=this.button('보고서 저장',async function(){
    var values=Object.fromEntries(Object.keys(fields).map(function(k){return [k,fields[k].value];}));
    saved=await self.api(path,{revision:saved.revision,fields:values});
    Object.keys(fields).forEach(function(k){if(fields[k].value===values[k])fields[k].value=saved.fields[k];});download.disabled=false;refresh();self.status.textContent='배포 보고서를 저장했습니다.';
   },true),download=this.button('저장본 내려받기',async function(){
    var record=await self.api(path),notes=await self.includedPupilRecords(id);
    if(!record.revision&&!notes.length)throw Error('내려받을 저장본이 없습니다.');
    var text=[record.title+' · 배포 #'+id+' · 교사 전용'+(record.revision?' · v'+record.revision:'')].concat(record.revision?Object.keys(labels).map(function(k){return labels[k]+'\n'+record.fields[k];}):[]).join('\n\n');
    if(notes.length)text+='\n\n교사 보고서에 포함한 세특\n'+notes.map(function(n){return n.name+' (#'+n.studentId+')\n'+n.text;}).join('\n\n');
    var url=URL.createObjectURL(new Blob([text+'\n'],{type:'text/plain;charset=utf-8'})),a=node('a');a.href=url;a.download='physical-report-'+id+'-v'+record.revision+'.txt';document.body.append(a);a.click();a.remove();setTimeout(function(){URL.revokeObjectURL(url);},1000);
   });
   download.disabled=!saved.revision;
   buttons.append(save,download,this.button('저장본 다시 열기',function(){return guard('입력 내용을 버리고 서버 저장본을 다시 열까요?',async function(){drafts[id]=null;saved=await self.api(path);Object.keys(fields).forEach(function(k){fields[k].value=saved.fields[k];});refresh();},dirty());}));
   refresh();section.body.append(status,buttons);
   var appendix=this.section('보고서에 포함한 특기사항','교사 전용 · 학생별 특기사항을 승인한 뒤 "보고서에 포함"을 고른 문장만 내려받기에 넣습니다.'),contents=node('div');
   appendix.body.append(contents);body.append(appendix);
   try{var included=await self.includedPupilRecords(id);download.disabled=!saved.revision&&!included.length;
    if(!included.length)contents.append(node('p','현재 근거로 승인하고 보고서에 포함한 특기사항이 없습니다.'));
    included.forEach(function(r){contents.append(node('h3',r.name+' (#'+r.studentId+')'),node('p',r.text));});
   }catch(e){contents.append(node('p',e.message));}
   var d=this.modal('배포 보고서',body);d.classList.add('ojpc-report-dialog');return d;
  };
 };
})(window);
