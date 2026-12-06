(function(g){
 'use strict';
 const labels={code:'제출 코드',checks:'공개 동작 검사',explanation:'학생 설명'};
 const states={empty:'미작성',draft:'저장한 초안 · 승인 전',approved:'승인 · 보고서 미포함',included:'승인 · 보고서 포함',stale:'근거 변경 · 재확인 필요'};
 // D-017: the ML practice guide for 과목별 세부능력 및 특기사항, shown as written.
 const guide=['학생참여형 수업과 수업 연계 수행평가에서 교사가 관찰·평가한 내용만 기록합니다.','성취기준에 따른 성취 특성, 참여 정도, 자기주도적 학습의 변화와 성장을 근거가 있는 범위에서 서술합니다.',
  '실제로 이해·수행한 내용과 학습 특성을 적습니다. 보고서의 자기 진술만으로 참여 태도나 성장을 단정하지 않습니다.','명사형으로 종결합니다. 예: 설명함. 비교하여 분석함. 오류를 찾아 수정함. 문제 해결 과정이 체계적임.',
  '‘하였음’, ‘할 수 있음’을 일괄 금지하지 않습니다. 실제 관찰·평가 근거가 있어야 합니다.','한글 표기를 원칙으로 하고 아라비아 숫자를 사용합니다. 총 500자 안에서 이 활동의 분량만 배정합니다.'],limit=500;
 const base=id=>'teacher/assessments/deployments/'+id;
 function node(tag,text,cls){const n=document.createElement(tag);if(text!==undefined)n.textContent=text;if(cls)n.className=cls;return n;}
 function label(text,field){const l=node('label',undefined,'ojpc-field');l.append(node('span',text),field);return l;}
 function next(page){return '?'+new URLSearchParams({cursor:page.nextCursor,contextRevision:page.contextRevision,rosterRevision:page.rosterRevision});}
 g.OJPhysicalPupilRecords=function(Page){
  Page.prototype.pupilSettings=async function(id,changed){
   const path=base(id)+'/records/settings',saved=await this.api(path),opts=saved.settings,body=node('div');
   body.append(node('p','배포 #'+id+' · '+(saved.closed?'제출 마감':'제출 중'),'ojpc-state'));
   function check(text,on){const field=node('input');field.type='checkbox';field.checked=on;body.append(label(text,field));return field;}
   const prepare=check('활동 마감 시 학생별 기록 준비',opts.onClose),write=check('수행 근거로 초안 문장 작성',opts.writeDraft);
   body.append(node('h3','사용할 근거'));const boxes=Object.fromEntries(Object.keys(labels).map(k=>[k,check(labels[k],opts.sources.includes(k))]));
   const actions=node('div',undefined,'ojpc-actions');actions.append(this.button('설정 저장',async()=>{
    await this.api(path,{revision:saved.revision,onClose:prepare.checked,writeDraft:write.checked,sources:Object.keys(boxes).filter(k=>boxes[k].checked)});
    d.close();if(changed)await changed();
   },true));body.append(actions);const d=this.modal('세부 설정',body);
  };
  /** D-017: the 보고서 phase's 특기사항 section. The teacher's observation is the evidence; the sentence follows the ML guide. */
  Page.prototype.pupilNotePanel=async function(host,dep,id,changed){
   const path=base(dep)+'/records/'+id;let record=await this.api(path);
   const draw=()=>{
    host.replaceChildren();
    const status=node('p',record.reason?record.reason+' · 특기사항을 기록할 수 없습니다.':'상태: '+states[record.state],'ojpc-state');status.setAttribute('role','status');status.dataset.pcNoteState=record.state;host.append(status);
    const help=node('details',undefined,'ojpc-note-help'),list=node('ul');help.append(node('summary','특기사항 작성 방법'),list);guide.forEach(t=>list.append(node('li',t)));
    const source=node('details',undefined,'ojpc-note-source');source.append(node('summary','선택한 근거 원문'));
    Object.keys(record.proof).forEach(k=>source.append(node('h4',labels[k]+(k==='code'?' · '+record.file:'')),node('pre',record.proof[k],'ojpc-feedback-text')));
    if(!Object.keys(record.proof).length)source.append(node('p','선택한 자료에 기록된 근거가 없습니다.'));
    if(record.criteria.length)source.append(node('h4','교사 확정 평가'),node('p',record.criteria.map(c=>c.label+' '+c.score+' / '+c.maxScore+'점').join(' · ')));
    if(record.reason){host.append(source);if(record.text)host.append(node('h4','이전 저장 문장'),node('p',record.text,'ojpc-feedback-text'));return;}
    const text=node('textarea'),memo=node('textarea'),count=node('small',undefined,'ojpc-state'),actions=node('div',undefined,'ojpc-actions');
    text.rows=5;memo.rows=3;text.value=record.text||(!record.revision&&record.autoPrepare?record.suggestion:'');memo.value=record.observation;count.setAttribute('aria-live','polite');
    host.append(label('교사 관찰·평가 근거',memo),label('특기사항 문장',text),count,help,source);
    const dirty=()=>text.value!==record.text||memo.value!==record.observation;
    let saving=false;
    const act=async action=>{
     if(saving)return;saving=true;text.readOnly=memo.readOnly=true;update();
     try{const input={action,sourceHash:record.sourceHash,revision:record.revision};
      if(action==='save')Object.assign(input,{text:text.value,observation:memo.value});
      record=await this.api(path,input);draw();if(changed)await changed();
     }finally{saving=false;text.readOnly=memo.readOnly=false;update();}
    };
    const save=this.button('초안 저장',()=>act('save'),true),approve=this.button('특기사항 승인',()=>act('approve'));
    const included=record.state==='included',include=this.button(included?'보고서에서 제외':'보고서에 포함',()=>act(included?'exclude':'include'));
    include.title='배포 보고서(교사 전용) 내려받기에 이 문장을 넣습니다. 학생 공개와는 별개입니다.';
    if(record.suggestion)actions.append(this.button('근거로 초안 보기',()=>{
     const preview=node('div',undefined,'ojpc-release-summary');preview.append(node('p',record.suggestion,'ojpc-feedback-text'),this.button('문장에 반영',()=>{text.value=record.suggestion;preview.remove();update();}));
     host.querySelector('[data-pc-draft-preview]')?.remove();preview.dataset.pcDraftPreview='';actions.before(preview);
    }));
    function update(){const n=Array.from(text.value).length,over=n>limit;count.textContent=n+' / '+limit+'자'+(over?' · 이 활동의 분량을 '+limit+'자 안으로 줄이세요.':'');
     save.disabled=saving||over||!text.value.trim()||(!dirty()&&record.state!=='stale');approve.disabled=saving||dirty()||record.state!=='draft';
     include.disabled=saving||dirty()||!['approved','included'].includes(record.state);}
    text.oninput=memo.oninput=update;actions.append(save,approve,include);host.append(actions);update();
   };
   draw();return record;
  };
  /** The same panel in a dialog, for callers outside the 보고서 workbench. */
  Page.prototype.pupilRecord=async function(dep,id,changed,beforeOpen){
   const body=node('div');await this.pupilNotePanel(body,dep,id,changed);if(beforeOpen)beforeOpen();return this.modal('학생별 특기사항',body);
  };
  Page.prototype.pupilRoster=async function(id,closed,changed){
   const path=base(id)+'/roster',first=await this.api(path),body=node('div'),rows=node('div'),opener=document.activeElement;
   body.append(node('p','배포 #'+id+' · '+(closed?'제출 마감':'마감 전'),'ojpc-state'),rows);const d=this.modal('세특 · 교사 전용',body);
   const append=page=>{
    page.items.forEach(s=>{
     const ready=closed&&s.latest&&['confirmed','released','reconfirmed'].includes(s.latest.state);
     const state=!s.latest?'미제출':!closed?'활동 마감 전':!ready?'교사 평가 미확정':'교사 평가 확정';
     const open=this.button('학생별 특기사항',()=>this.pupilRecord(id,s.latest.id,changed,()=>{d.close();opener?.focus({preventScroll:true});}));
     open.disabled=!ready;rows.append(this.row(s.displayName,state,open));
    });
    if(!page.items.length)rows.append(node('p','대상 학생이 없습니다.'));
    if(page.nextCursor){const more=this.button('학생 더 보기',async()=>{const part=await this.api(path+next(page));more.remove();append(part);});rows.append(more);}
   };append(first);
  };
  Page.prototype.includedPupilRecords=async function(id){
   const path=base(id)+'/records/included',rows=[],seen=new Set();let query='',first;
   do{const page=await this.api(path+query);if(!first)first=page;
    if(query&&(first.contextRevision!==page.contextRevision||first.rosterRevision!==page.rosterRevision))throw Error('명단이 변경되었습니다. 다시 확인하세요.');
    rows.push(...page.items);if(!page.nextCursor)break;
    if(seen.has(page.nextCursor))throw Error('명단 페이지를 확인할 수 없습니다.');seen.add(page.nextCursor);query=next(page);
   }while(true);return rows;
  };
 };
})(window);
