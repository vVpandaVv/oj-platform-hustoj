(function(g){
 'use strict';
 function el(tag,text,cls){var n=document.createElement(tag);if(text!==undefined)n.textContent=text;if(cls)n.className=cls;var role={button:'ojp-button',select:'ojp-select',textarea:'ojp-textarea',input:'ojp-input'}[tag];if(role)n.classList.add(role);return n;}
 function field(label,control){var n=el('label',undefined,'ojpc-field');n.append(el('span',label),control);return n;}
 function input(type,value){var n=el('input');n.type=type;if(['checkbox','radio','range','file','hidden'].includes(type))n.classList.remove('ojp-input');n.value=value||'';return n;}
 function copy(value){return JSON.parse(JSON.stringify(value));}
 function rubric(){return[{id:'execution',label:'동작 구현',description:'입출력과 시간 조건을 실제 코드로 검사합니다.',maxScore:60,type:'execution'},{id:'reasoning',label:'원리 설명',description:'입력과 출력의 관계를 설명합니다.',maxScore:25,type:'teacher'},{id:'testing',label:'테스트와 개선',description:'테스트한 사례와 개선 이유를 설명합니다.',maxScore:15,type:'teacher'}];}
 function checks(exercise){return(exercise.scenarios||[]).reduce(function(n,s){return n+(s.assertions||[]).length+(s.i2cAssertions||[]).length+(s.labAssertions||[]).length+(s.outputSequences||[]).reduce(function(m,q){return m+q.steps.length;},0);},0);}
 function blank(board,title){var api=g.OJPhysicalComputing,x=board==='arduino-uno'?api.unoExercise():api.blankExercise();x.title=title;x.description='';x.connections=[];x.i2cDevices=[];x.scenarios=[];x.status='draft';return x;}
 g.OJPhysicalHubEnhance=function(Page){
  var originalHome=Page.prototype.home,originalCreate=Page.prototype.create,originalSolve=Page.prototype.solve;
  Page.prototype.taskDraftReady=function(){
   if(!this.taskEditor||!this.taskEditor.app.dirty)return true;
   this.status.textContent='과제의 변경 내용을 먼저 저장하세요.';
   if(!this.taskEditor.dialog.open)this.taskEditor.dialog.showModal();this.dialog=this.taskEditor.dialog;return false;
  };
  Page.prototype.home=async function(){if(!this.taskDraftReady())return;try{return await originalHome.call(this);}finally{if(!this.app)this.root.classList.remove('ojpc-project-open');}};
  Page.prototype.create=async function(before){if(before)return originalCreate.call(this,before);
   var self=this,body=el('div'),title=input('text',''),board=el('select');title.required=true;title.maxLength=200;title.placeholder='평가 이름';board.setAttribute('aria-label','보드');[['microbit','micro:bit'],['arduino-uno','Arduino Uno']].forEach(function(p){var o=el('option',p[1]);o.value=p[0];board.append(o);});body.append(field('평가 이름',title),field('보드',board));
   body.append(this.button('문제 은행에서 가져오기',function(){d.close();return originalCreate.call(self);}));var actions=el('div',undefined,'ojpc-actions');actions.append(this.button('만들기',async function(){if(!title.reportValidity())return;var saved=await self.api('teacher/assessments',{sheet:{exercise:blank(board.value,title.value),rubric:rubric()}});d.close();await self.sheet(saved.id,'criteria');},true));body.append(actions);var d=this.modal('새 평가',body);title.focus();
  };
  Page.prototype.editTask=async function(row){
   var self=this,key=String(row.id);
   if(this.taskEditor&&this.taskEditor.key===key&&this.taskEditor.revision===row.revision){this.taskEditor.dialog.showModal();this.dialog=this.taskEditor.dialog;return;}
   if(this.taskEditor){if(this.taskEditor.app.dirty){this.status.textContent='작성 중인 과제를 먼저 저장하세요.';this.taskEditor.dialog.showModal();this.dialog=this.taskEditor.dialog;return;}this.taskEditor.app.destroy();this.taskEditor.dialog.remove();this.taskEditor=null;}
   var host=el('div',undefined,'ojphysical'),config=Object.assign({},this.config,{mode:'teacher',compactEditor:true,shellNavigation:true,nativeNavigation:true,assessmentTask:true,fixedBoard:row.board});host.dataset.config=JSON.stringify(config);
   var d=this.modal('과제 작성',host,{persistent:true});d.classList.add('ojpc-task-dialog');var app=new g.OJPhysicalComputing.App(host);app.practicePath=function(){return 'lab';};this.taskEditor={key:key,revision:row.revision,dialog:d,app:app};
   var starter=input('checkbox','');starter.checked=row.data.starterMode==='provided';
   app.saveExercise=async function(){
    var sheet=copy(row.data);delete sheet.validation;sheet.exercise=await app.exercisePayload();sheet.exercise.starterProject=await app.captureProject();sheet.exercise.status='draft';sheet.starterMode=starter.checked?'provided':'blank';
    var saved=await self.api('teacher/assessments',{id:row.id,revision:row.revision,sheet:sheet});row=saved;self.taskEditor.revision=saved.revision;app.dirty=false;d.close();await self.sheet(saved.id,'author');
   };
   app.edit(copy(row.data.exercise));var startCode=host.querySelector('[data-mb-code-section]');if(startCode)startCode.insertBefore(field('작성한 시작 코드를 학생에게 제공',starter),startCode.children[1]||null);starter.addEventListener('change',function(){app.dirty=true;});
  };
  Page.prototype.sheet=async function(id,stage,intent,loaded){
   if(!this.taskDraftReady())return;
   this.sheetStages=this.sheetStages||{};stage=stage||this.sheetStages[id]||'criteria';
   if(!['criteria','author','review','assignment'].includes(stage))stage='criteria';
   var self=this,row=loaded||await this.api('teacher/assessments/'+id),sheet=row.data,count=checks(sheet.exercise),validated=row.state==='validated';
   if(row.state==='archived')return self.overview(id,false);
   if(this.selectedDeployment&&this.selectedDeployment.sheet!==Number(id))this.selectedDeployment=null;
   var address=new URL(location.href);address.searchParams.set('sheet_id',id);address.searchParams.set('view',stage);
   if(this.selectedDeployment)address.searchParams.set('deployment_id',this.selectedDeployment.id);else address.searchParams.delete('deployment_id');
   history.replaceState(history.state,'',address);
   this.tab='sheets';this.sheetFilter=null;this.sheetStages[id]=stage;
   this.reset();this.root.classList.add('ojpc-project-open');
   var destinations={};
   ['criteria','author','review','assignment'].forEach(function(next){destinations[next]=function(){return self.sheet(id,next,null,row);};});
   this.workflowHeader({title:row.title,sheetId:id,subtitle:'작업본 v'+row.revision+' · '+(row.board==='arduino-uno'?'Arduino Uno':'micro:bit')+' · 동작 검사 '+count+'개',state:this.stateLabel(row.state),stage:stage,backLabel:'평가 목록',onBack:function(){return self.home();},destinations:destinations,complete:validated?['criteria','author','review']:[]});
   var section,actions=el('div',undefined,'ojpc-actions');
   if(stage==='criteria'){
    section=this.section('평가 기준','총점 100점');
    sheet.rubric.forEach(function(r){section.body.append(self.row(r.label,r.description,el('span',r.maxScore+'점','ojpc-score-chip')));});
    actions.append(this.button('기준 수정',function(){return self.editRubric(row,'criteria');},true));
   }else if(stage==='author'){
    section=this.section('과제 작성');
    section.body.append(el('p',g.OJPhysicalComputing.shortProblemSummary(sheet.exercise.description)||'학생이 만들 동작을 설명하고 입력·기대 동작을 설정하세요.','ojpc-task-summary'));
    var publicCount=sheet.exercise.scenarios.filter(function(s){return s.visible;}).length;
    section.body.append(el('p','공개 예시 '+publicCount+'개 · 비공개 채점 '+(sheet.exercise.scenarios.length-publicCount)+'개','ojpc-state'));
    actions.append(this.button('과제 편집',function(){return self.editTask(row);},true),this.button('기대 동작 미리보기',function(){
     var body=el('div',undefined,'ojphysical'),dialog=self.modal('기대 동작 미리보기',body);
     if(!publicCount){body.append(el('p',sheet.exercise.scenarios.length?'학생에게 공개한 예시가 없습니다.':'아직 동작 검사가 없습니다.'),self.button('동작 검사 편집',function(){dialog.close();return self.editTask(row);}));return;}
     var preview=new g.OJPhysicalComputing.App(body);preview.exercise=copy(sheet.exercise);
     preview.exercise.scenarios=preview.exercise.scenarios.filter(function(s){return s.visible===true;});
     dialog.addEventListener('close',function(){preview.destroy();},{once:true});preview.renderStudentExamples(preview.content);
    }));
   }else if(stage==='review'){
    section=this.section('과제 검토',validated?'검토 완료':'입출력·시간 조건과 평가 기준을 확인하세요.');
    var validation=sheet.validation;
    sheet.rubric.forEach(function(r){var evidence=r.type==='execution'?sheet.exercise.scenarios.map(function(s){return (s.visible?'공개':'비공개')+' · '+s.name;}).join(', '):sheet.explanationPrompt;
     var line=el('details',undefined,'ojpc-review-line'),heading=el('summary',r.label+' · '+r.maxScore+'점');
     line.append(heading,el('p',r.description),el('p',evidence||'연결된 근거 없음'));section.body.append(line);});
    section.body.append(el('p',validation?(validation.referenceChecked?'기준 코드가 모든 동작 조건을 통과했습니다.':'조건·배점 검토 완료 · 기준 코드 미등록'):(count?'동작 검사 '+count+'개 · 총점 100점':'과제 작성에서 입력·기대 동작을 추가하세요.'),'ojpc-state'));
    var validate=this.button('동작 조건 검사',async function(){await self.api('teacher/assessments/'+id+'/validate',{revision:row.revision});await self.sheet(id,'review');});validate.disabled=!count;
    g.OJActivityDesignReviewV1(section.body,{revision:row.revision,post:function(input){return self.api('teacher/assessments/'+id+'/design-review',input);}});
    actions.append(validate);
   }else{
    section=this.section('배포 목록',validated?'작업본 v'+row.revision+' · 검토 완료':'새 배포는 작업본 검토 후 가능합니다.');
    var list=el('div');section.body.append(list);await this.deploymentList(id,list,0,intent);
    if(validated)actions.append(this.button('새 배포',function(){return self.distribute(row);},true));
   }
   this.content.append(section,actions);
  };
  Page.prototype.solve=async function(){this.root.classList.add('ojpc-project-open');return originalSolve.apply(this,arguments);};
 };
 var api=g.OJPhysicalComputing;
 if(api){
  var mount=api.App.prototype.mountEditor,destroy=api.App.prototype.destroy;
  api.App.prototype.mountEditor=function(parent,starter){
   if(this.hardwareExportDialog){this.hardwareExportDialog.remove();this.hardwareExportDialog=null;}
   var result=mount.call(this,parent,starter),self=this,buttons=Array.from(parent.querySelectorAll('button')).filter(function(b){return /^(스케치 다운로드|HEX 다운로드|Uno 연결|Uno USB 업로드|기기 연결|마이크로비트 연결|USB 업로드|micro:bit 연결)$/.test(b.textContent);});
   if(buttons.length){var d=el('dialog',undefined,'ojpc-dialog ojpc-export-dialog'),heading=el('h2','파일·기기 전송'),body=el('div',undefined,'ojpc-export-actions'),close=el('button','닫기','ojp-button'),trigger=el('button','내보내기 · USB','ojp-button');trigger.type=close.type='button';d.setAttribute('aria-label','파일·기기 전송');body.append(...buttons);d.append(heading,body,close);this.root.append(d);parent.insertBefore(trigger,parent.firstChild);trigger.onclick=function(){d.showModal();};close.onclick=function(){d.close();};d.addEventListener('close',function(){if(trigger.isConnected)trigger.focus();});this.hardwareExportDialog=d;}
   return result;
  };
  api.App.prototype.destroy=function(){if(this.hardwareExportDialog){this.hardwareExportDialog.close();this.hardwareExportDialog.remove();this.hardwareExportDialog=null;}return destroy.call(this);};
 }
})(window);
