import {OPERATIONS_COURSES,courseProject} from './operations-course.js?ver=2.0.0-rc.5';
const esc=x=>String(x??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
export function installOperationsCourse(root,api){
    const dialog=document.createElement('dialog');dialog.className='nl-sheet';dialog.dataset.courseDialog='';dialog.setAttribute('aria-label','단계별 운영 학습');
    dialog.innerHTML='<header class="nl-sheet-header"><button class="ojp-button" type="button" data-course-back>‹ 과정 목록</button><h2 data-course-title>단계별 운영 학습</h2><button class="ojp-button" type="button" data-course-close>완료</button></header><p class="nl-sheet-notice" data-course-notice role="status" hidden></p><div class="nl-sheet-body" data-course-body></div>';
    root.append(dialog);const $=s=>dialog.querySelector(s),body=$('[data-course-body]');let chosen=null,active=null,index=0,opener=null,loading=false,renderedValid=false;
    for(const view of ['lesson','goal'])root.querySelector(`[data-view="${view}"]`).insertAdjacentHTML('beforeend','<button class="ojp-button" type="button" data-course-open>단계별 운영 학습 · SSH부터 장애 복구까지</button>');
    const valid=()=>!!active&&active.id===chosen?.id&&active.context===api.context();
    function notice(message=''){const el=$('[data-course-notice]');el.textContent=message;el.hidden=!message;}
    function close(focus=true){dialog.close();if(focus&&opener?.isConnected)opener.focus({preventScroll:true});}
    async function open(pending=false){if(!api.ready()&&!pending)return;const invoker=document.activeElement,fromSheet=!!invoker?.closest('dialog');if(!await api.closeWorkspace())return;opener=fromSheet?document.activeElement:invoker;notice();render();dialog.showModal();update();$('[data-course-close]').focus({preventScroll:true});}
    async function launch(id){
        const course=OPERATIONS_COURSES.find(c=>c.id===id);if(!course)throw Error('알 수 없는 운영 학습입니다.');
        await api.load(courseProject(course.id),course);chosen=course;active={id:course.id,context:api.context()};index=0;
        await open(true);
    }
    function render(){
        renderedValid=valid();
        $('[data-course-back]').hidden=!chosen;$('[data-course-title]').textContent=chosen?.title||'단계별 운영 학습';
        if(!chosen){body.innerHTML='<p>SSH 접속부터 장애 복구까지 12개 과정을 순서대로 익힙니다. 과정마다 독립된 구성을 열고 한 단계씩 진행합니다.</p><div class="nl-settings-list">'+OPERATIONS_COURSES.map(c=>`<button class="ojp-button" type="button" data-course-id="${c.id}"><span><strong>${esc(c.title)}</strong><small>${c.steps.length}단계 · ${esc(c.goal)}</small></span><span>›</span></button>`).join('')+'</div><p class="nl-muted">가상 계정만 사용하세요. 단계 이동은 열람 위치이며 자동 채점·수료 기록이 아닙니다. 새로고침하면 열람 위치가 초기화됩니다.</p>';return;}
        if(!valid()){
            body.innerHTML=`<p>${esc(chosen.goal)}</p><p class="nl-muted">${chosen.steps.length}단계 · ${chosen.steps.reduce((sum,s)=>sum+s.commands.length,0)}개 명령 예제</p><button type="button" class="ojp-button nl-primary ojp-button--primary" data-course-load>실습 구성 열기</button><p>현재 변경한 작업은 복구 사본으로 보관합니다. 이 버튼은 새 구성·시간·세션으로 시작합니다.</p><p class="nl-muted">다른 예제·저장 파일·실행 초기화를 열었다면 이 과정의 구성을 다시 열어 주세요. 명령 예제는 아래 버튼으로 준비한 후 직접 Enter로 실행합니다.</p>`;return;
        }
        const step=chosen.steps[index],project=api.snapshot()?.project;
        body.innerHTML=`<p class="nl-course-progress" aria-live="polite">${index+1} / ${chosen.steps.length}단계 · 열람 위치</p><h3 data-course-step-title>${esc(step.title)}</h3><p>${esc(step.goal)}</p><ol class="nl-course-commands">${step.commands.map((c,i)=>{const n=project?.nodes.find(n=>n.id===c.node),target=c.remote?project?.nodes.find(n=>n.id===c.remote):null;return `<li><p>${esc(n?.name||c.node)} · ${esc(c.node)}${target?' → 원격 '+esc(target.name):c.secret?' · Password: 응답':c.reply?' · login: 응답':' · 직접 콘솔'}</p><code>${esc(c.line)}</code><button class="ojp-button" type="button" data-course-command="${i}">터미널에 넣기</button></li>`;}).join('')}</ol><div class="nl-course-check"><strong>확인할 결과</strong><p>${esc(step.check)}</p></div><details><summary>결과가 다를 때</summary><p>${esc(step.hint)}</p></details><nav class="nl-course-nav" aria-label="실습 단계"><button class="ojp-button" type="button" data-course-prev ${index?'':'disabled'}>이전 단계</button><button type="button" class="ojp-button nl-primary ojp-button--primary" data-course-next>${index===chosen.steps.length-1?'다음 과정':'다음 단계'}</button></nav><button class="ojp-button" type="button" data-course-load>초기 구성 다시 열기</button><p class="nl-muted">명령을 넣어도 자동 실행하지 않습니다. 결과를 직접 확인한 뒤 다음 단계로 이동하세요. 단계 이동·완료 버튼은 설정을 되돌리거나 원격 접속을 종료하지 않습니다.</p>`;
        update();
    }
    function update(){if(!dialog.open)return;if(chosen&&renderedValid!==valid()){render();return;}dialog.querySelectorAll('[data-course-command]').forEach(b=>b.disabled=!api.ready()||!valid());const prev=$('[data-course-prev]');if(prev)prev.disabled=index===0;}
    root.addEventListener('click',event=>{if(event.target.closest('[data-course-open]'))open().catch(error=>api.status(error.message,true));});
    dialog.addEventListener('click',async event=>{
        const b=event.target.closest('button');if(!b)return;
        try{
            if(b.hasAttribute('data-course-close')){close();return;}
            if(b.hasAttribute('data-course-back')){chosen=null;notice();render();return;}
            if(b.dataset.courseId){chosen=OPERATIONS_COURSES.find(c=>c.id===b.dataset.courseId);if(!valid())index=0;notice();render();body.scrollTop=0;return;}
            if(b.hasAttribute('data-course-load')){
                if(loading)return;loading=true;b.disabled=true;
                try{await api.load(courseProject(chosen.id),chosen);active={id:chosen.id,context:api.context()};index=0;notice('실습 구성을 열었습니다. 명령은 한 줄씩 직접 실행하세요.');render();}finally{loading=false;}return;
            }
            if(b.hasAttribute('data-course-command')){
                if(!valid())throw Error('다른 구성이 열렸습니다. 과정 목록에서 실습 구성을 다시 여세요.');
                await api.prepare(chosen.steps[index].commands[Number(b.dataset.courseCommand)]);close(false);await api.focus();return;
            }
            if(b.hasAttribute('data-course-prev')){index=Math.max(0,index-1);notice();render();body.scrollTop=0;return;}
            if(b.hasAttribute('data-course-next')){
                if(index<chosen.steps.length-1)index++;
                else{const i=OPERATIONS_COURSES.indexOf(chosen);chosen=OPERATIONS_COURSES[i+1]||null;index=0;}
                notice();render();body.scrollTop=0;
            }
        }catch(error){notice(error.message);}
    });
    dialog.addEventListener('cancel',event=>{event.preventDefault();close();});
    let backdrop=false;const outside=e=>{const r=dialog.getBoundingClientRect();return e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom;};
    dialog.addEventListener('pointerdown',e=>{backdrop=e.target===dialog&&outside(e);});dialog.addEventListener('pointerup',e=>{if(backdrop&&e.target===dialog&&outside(e))close();backdrop=false;});
    return {open,update,launch};
}
