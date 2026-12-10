(() => {
    'use strict';
    let scriptPromise;
    window.HttAssessmentWorkspace = {
        close(host) {
            if(!host)return;
            host.__workflowTicket=(host.__workflowTicket||0)+1;
            if(host.__workflowController)host.__workflowController.destroy();
            host.__workflowController=null;host.__workflowKey='';host.hidden=true;
        },
        async open(host,options) {
            const key=JSON.stringify([options.context.source,options.context.evaluation,options.context.assignment,options.step]);
            host.hidden=false;
            if(host.__workflowKey===key&&host.__workflowController)return;
            this.close(host);host.hidden=false;
            const ticket=host.__workflowTicket;
            host.textContent='평가를 불러오는 중…';host.setAttribute('aria-busy','true');
            const context={...options.context,student:options.step==='definition'?0:Math.max(0,Number(new URL(location.href).searchParams.get('student')||new URL(location.href).searchParams.get('gradingStudent'))||0)};
            try {
                const view=await options.transport({action:'read',context});
                const assets=view.clientAssets;
                if(!assets?.script)throw Error('공통 평가 도구를 연결하세요.');
                if(!window.OJP?.assessmentWorkflow){
                    if(!scriptPromise)scriptPromise=new Promise((resolve,reject)=>{
                        const script=document.createElement('script');script.src=assets.script;
                        script.onload=resolve;script.onerror=()=>{scriptPromise=null;reject(Error('평가 도구를 불러오지 못했습니다. 다시 시도하세요.'));};document.head.append(script);
                    });
                    await scriptPromise;
                }
                if(ticket!==host.__workflowTicket||!host.isConnected)return;
                host.__workflowController=window.OJP.assessmentWorkflow.mount(host,{
                    actor:view.actor,state:view,assets,step:options.step||'grading',
                    steps:['definition','grading','feedback','note','report','publication'],
                    workbenchUrl:location.pathname+location.search,resultUrl:options.resultUrl,
                    transport:options.transport,
                    onStudentChange(student){const url=new URL(location.href);url.searchParams.set('gradingStudent',String(student));url.searchParams.set('student',String(student));history.replaceState(null,'',url);}
                });host.__workflowKey=key;
            }catch(error){
                if(ticket!==host.__workflowTicket)return;
                host.replaceChildren();const message=document.createElement('p');message.setAttribute('role','alert');message.textContent=error.message;
                const retry=document.createElement('button');retry.type='button';retry.className='ojp-button';retry.textContent='평가 다시 불러오기';retry.addEventListener('click',()=>this.open(host,options));host.append(message,retry);
            }finally{if(ticket===host.__workflowTicket)host.removeAttribute('aria-busy');}
        }
    };
})();

// The same original evaluation owns its records whether visible or archived.
(() => {
    'use strict';
    const labels={quiz:'빠른 응답',quickboard:'학생 미니 판서',timeattack:'타임어택',classroom:'수업 신호'};
    const node=(tag,text,css)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;if(css)n.className=css;return n;};
    document.querySelectorAll('[data-htt-assessment-history]').forEach(trigger=>trigger.addEventListener('click',()=>{
        const root=trigger.closest('[data-config]');let config;try{config=JSON.parse(root.dataset.config);}catch{return;}
        if(trigger.__archiveDialog?.open)return;
        const dialog=node('dialog',undefined,'ojp-dialog htt-assessment-archive'),header=node('header',undefined,'ojp-dialog__header'),title=node('h2','평가 현황·보관함'),close=node('button','닫기','ojp-button'),body=node('div',undefined,'ojp-dialog__body'),bar=node('div',undefined,'ojp-workspace__toolbar'),filter=node('select',undefined,'ojp-select'),list=node('div'),status=node('p',undefined,'ojp-notice'),workflow=node('section'),back=node('button','평가 목록','ojp-button');
        title.id='htt-assessment-archive-'+Math.random().toString(36).slice(2);dialog.setAttribute('aria-labelledby',title.id);close.type='button';close.onclick=()=>dialog.close();header.append(title,close);filter.setAttribute('aria-label','평가 표시');[['false','현재 평가'],['true','보관함']].forEach(([value,label])=>{const o=node('option',label);o.value=value;filter.append(o);});bar.append(filter);status.setAttribute('role','status');back.type='button';back.hidden=true;workflow.hidden=true;body.append(bar,back,status,list,workflow);dialog.append(header,body);root.append(dialog);trigger.__archiveDialog=dialog;
        let ticket=0;
        async function api(route,data){const response=await fetch(config.restUrl.replace(/\/$/,'')+'/'+route,{method:data?'POST':'GET',credentials:'same-origin',cache:'no-store',headers:{'X-WP-Nonce':config.nonce,'Content-Type':'application/json'},...(data?{body:JSON.stringify(data)}:{})});const result=await response.json();if(!response.ok)throw Error(result?.message||'평가 연결을 확인하세요.');return result;}
        function message(text,error=false){status.textContent=text||'';status.hidden=!text;status.classList.toggle('ojp-notice--danger',error);}
        async function load(before=0){const request=++ticket;window.HttAssessmentWorkspace.close(workflow);workflow.hidden=true;back.hidden=true;bar.hidden=false;list.hidden=false;list.replaceChildren();message('평가 목록을 불러오는 중…');try{const data=await api('sessions/assessments?archived='+filter.value+'&beforeId='+before);if(request!==ticket||!dialog.open)return;message(data.items.length?'보관한 평가는 학생의 목록·원문·공개 결과에서 숨깁니다. 원래 제출·점수·공개 설정은 유지합니다.':'이 페이지에 표시할 평가가 없습니다.');
            for(const item of data.items){const card=node('article',undefined,'ojp-workspace__section'),heading=node('div',undefined,'ojp-workspace__section-heading'),content=node('div',undefined,'ojp-workspace__section-body'),actions=node('div',undefined,'ojp-workspace__actions'),open=node('button','평가 열기','ojp-button'),change=node('button',item.archived?'보관 해제':'보관','ojp-button');
                heading.append(node('h3',(labels[item.tool]||'수업 평가')+' #'+item.id),node('p',(item.archived?'보관 · 원래 ':'')+(item.status==='ended'?'진행 마감':'진행 중')+' · '+(item.groupLabel||item.group)));open.type=change.type='button';
                open.onclick=async()=>{bar.hidden=true;list.hidden=true;back.hidden=false;message('');await window.HttAssessmentWorkspace.open(workflow,{context:{source:'teaching-tools',evaluation:item.ref,assignment:item.ref,student:0},step:'grading',resultUrl:config.workflowResultUrl,transport:command=>api('workflow/'+encodeURIComponent(item.ref),{command})});};
                change.onclick=async()=>{change.disabled=true;message(item.archived?'같은 평가를 복원하면 원래 공개된 결과만 다시 표시됩니다.':'이 평가를 학생 목록·원문·공개 결과에서 숨깁니다.');const confirm=node('button',item.archived?'보관 해제 확인':'보관 확인','ojp-button ojp-button--primary'),cancel=node('button','취소','ojp-button');confirm.type=cancel.type='button';actions.replaceChildren(confirm,cancel);cancel.onclick=()=>{actions.replaceChildren(open,change);change.disabled=false;message('');};confirm.onclick=async()=>{confirm.disabled=true;cancel.disabled=true;try{await api('sessions/assessments/'+item.id+'/archive',{revision:item.revision,archived:!item.archived});await load(before);}catch(error){message(error.message,true);confirm.disabled=false;cancel.disabled=false;}};};
                actions.append(open,change);content.append(actions);card.append(heading,content);list.append(card);
            }
            if(before){const first=node('button','처음 목록','ojp-button');first.type='button';first.onclick=()=>load(0);list.append(first);}if(data.nextBeforeId){const next=node('button','다음 평가','ojp-button');next.type='button';next.onclick=()=>load(data.nextBeforeId);list.append(next);}
        }catch(error){if(request===ticket)message(error.message,true);}}
        filter.onchange=()=>load(0);back.onclick=()=>load(0);
        dialog.addEventListener('keydown',event=>{if(event.key!=='Tab')return;const all=[...dialog.querySelectorAll('button,select,input,a[href],[tabindex]')].filter(n=>!n.disabled&&!n.closest('[hidden]')&&n.getClientRects().length&&n.tabIndex>=0);const first=all[0],last=all.at(-1);if(event.shiftKey&&document.activeElement===first){event.preventDefault();last.focus();}else if(!event.shiftKey&&document.activeElement===last){event.preventDefault();first.focus();}});
        dialog.addEventListener('close',()=>{++ticket;window.HttAssessmentWorkspace.close(workflow);dialog.remove();trigger.__archiveDialog=null;trigger.focus({preventScroll:true});});dialog.showModal();load(0);
    }));
})();
