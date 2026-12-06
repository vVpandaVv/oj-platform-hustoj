(() => {
    'use strict';
    const scripts = new Map();
    const mounts = new WeakMap();
    function node(tag, text, cls) { const n=document.createElement(tag); if(text!==undefined)n.textContent=text;if(cls)n.className=cls;return n; }
    async function load(assets) {
        if(!assets?.script)throw Error('공통 평가 문서 자산 연결을 확인하세요.');
        if(!window.OJP?.assessmentWorkflow){
            if(!scripts.has(assets.script))scripts.set(assets.script,new Promise((resolve,reject)=>{const script=document.createElement('script');script.src=assets.script;script.onload=resolve;script.onerror=()=>{scripts.delete(assets.script);reject(Error('문서 도구를 불러오지 못했습니다. 다시 시도하세요.'));};document.head.append(script);}));
            await scripts.get(assets.script);
        }
        if(!window.OJP?.assessmentWorkflow)throw Error('공통 평가 문서 API를 확인하세요.');
        return window.OJP.assessmentWorkflow;
    }
    async function mount(host,{api,assignment,target=0,student=0,onStudentChange,workbenchUrl,canChangeStudent}) {
        const token={};mounts.set(host,token);
        host.workflowController?.destroy();
        let requests=0,writing=false,pendingWrite=null;
        const live=()=>host.isConnected && mounts.get(host)===token;
        host.workflowCanLeave=()=>requests===0 && !pendingWrite;
        host.textContent='평가 문서를 불러오는 중…';
        try{
            requests++;
            const roster=await api('assignments/'+assignment+'/monitor',undefined,{rosterScope:'current',...(target?{target}:{})});
            if(!live())return;
            const rows=new Map();
            for(const row of roster.students || []){
                if(!Number.isSafeInteger(row.studentId)||row.studentId<1||!Number.isSafeInteger(row.targetId)||row.targetId<1||rows.has(row.studentId))throw Error('참여 학생의 실제 배포 범위를 확인할 수 없습니다. 다시 불러와 주세요.');
                rows.set(row.studentId,{id:row.studentId,name:row.name,targetId:row.targetId,attempt:row.attempt});
            }
            if(!rows.size){host.replaceChildren(node('p','현재 조회 범위에 참여 학생이 없습니다.','ojei-meta'));return;}
            const contextForStudent=(id,base)=>{
                if(id===0)return {...base,student:0};
                const row=rows.get(id);
                if(!row)throw Error('이 학생은 현재 참여 명단에 없습니다. 명단을 다시 확인하세요.');
                return {source:'oj-essay-interview',assignment:'essay.design:'+assignment,evaluation:'essay.target:'+row.targetId,student:id};
            };
            const canonical=(context)=>{
                const match=/^essay\.target:([1-9][0-9]*)$/.exec(context?.evaluation || '');
                const id=context?.student,targetId=match?Number(match[1]):0;
                if(context?.source!=='oj-essay-interview'||context.assignment!=='essay.design:'+assignment||!Number.isSafeInteger(id)||id<0||!Number.isSafeInteger(targetId)||targetId<1)throw Error('평가 문서의 평가·배포·학생 범위가 일치하지 않습니다.');
                if(id>0 && rows.get(id)?.targetId!==targetId)throw Error('학생의 배포가 현재 명단과 다릅니다. 요청을 바꾸지 않았습니다. 다시 확인해 주세요.');
                if(id===0 && ![...rows.values()].some(row=>row.targetId===targetId))throw Error('평가 공통 기준의 실제 배포 범위를 확인하세요.');
                return {id,targetId};
            };
            const path=context=>{const {id,targetId}=canonical(context);return 'assignments/'+assignment+'/targets/'+targetId+'/students/'+id+'/workflow';};
            const checkState=(state,context)=>{
                if(!state?.source||!state.context||['source','evaluation','assignment','student'].some(key=>state.context[key]!==context[key]))throw Error('문서 응답의 평가·배포·학생 범위가 달라 적용하지 않았습니다.');
                state.source.metadata={...state.source.metadata,students:[...rows.values()].map(row=>({id:row.id,name:row.name})),nextRosterCursor:''};
                return state;
            };
            const selected=student>0?Number(student):rows.keys().next().value;
            const selectedContext=contextForStudent(selected,{});
            const state=checkState(await api(path(selectedContext)),selectedContext),assets=state.clientAssets,client=await load(assets);
            if(!live())return;
            if(client.contextForStudentVersion!==1)throw Error('전체 참여 학생의 평가 문서 연결을 지원하는 코어가 필요합니다. 플랫폼을 업데이트해 주세요.');
            try{const saved=JSON.parse(sessionStorage.getItem('ojp-assessment-pending:'+state.actor+':'+JSON.stringify(state.context))||'null');pendingWrite=saved?.commandId || null;}catch(error){pendingWrite=null;}
            const transport=async command=>{
                if(!live())throw Error('문서 화면이 바뀌었습니다. 원래 요청의 결과를 다시 확인하세요.');
                const {id}=canonical(command.context);
                if(command.action==='read' && id!==host.workflowController?.getState().context.student && canChangeStudent && !canChangeStudent())throw Error('기존 보고서 도구에서 바꾼 내용을 먼저 저장하거나 취소하세요.');
                const write=!['read','ai.routing','report.read'].includes(command.action);
                if(write && canChangeStudent && !canChangeStudent())throw Error('기존 보고서 입력이나 학생 연결을 먼저 확인하세요. 문서 쓰기를 실행하지 않았습니다.');
                if(write && (writing || pendingWrite && pendingWrite!==command.commandId))throw Error('결과가 불확실한 이전 문서 요청을 먼저 확인하세요.');
                requests++;if(write)writing=true;
                try{
                    const result=await api(path(command.context),{command});
                    if(!live())throw Error('문서 화면이 바뀌었습니다. 같은 요청으로 저장 결과를 확인하세요.');
                    if(result?.source)checkState(result,command.context);
                    else if(result?.context && ['source','evaluation','assignment','student'].some(key=>result.context[key]!==command.context[key]))throw Error('문서 응답의 평가 범위가 달라 적용하지 않았습니다.');
                    if(write && pendingWrite===command.commandId)pendingWrite=null;
                    return result;
                }catch(error){
                    if(write){
                        const status=error.http||error.status;
                        error.uncertain=!(Number.isInteger(status)&&status>=400&&status<500);
                        if(error.uncertain)pendingWrite=command.commandId;
                        else if(pendingWrite===command.commandId)pendingWrite=null;
                    }
                    throw error;
                }
                finally{requests--;if(write)writing=false;}
            };
            host.workflowController=client.mount(host,{actor:state.actor,state,assets,step:'report',initialPane:student>0?'review':'roster',steps:['feedback','note','report','publication'],
                workbenchUrl,contextForStudent,transport,onStudentChange});
        }catch(error){if(!live())return;const retry=node('button','문서 다시 불러오기','ojp-button');retry.type='button';retry.onclick=()=>mount(host,{api,assignment,target,student,onStudentChange,workbenchUrl,canChangeStudent});host.replaceChildren(node('p',error.message,'ojei-error'),retry);}
        finally{requests--;}
    }
    async function studentReport(host,{api,assignment}) {
        const path='assignments/'+assignment+'/workflow';host.textContent='공개 보고서 판을 확인하는 중…';
        try{
            const current=await api(path),report=current.publication?.report;if(!host.isConnected)return;
            host.replaceChildren();if(!report){host.append(node('p','현재 공개된 보고서가 없습니다.','ojei-meta'));return;}
            host.append(node('h4','공개된 보고서 파일'),node('p','교사가 승인하고 공개한 보고서 판 '+report.revision+'입니다.','ojei-meta'));
            if(report.includeSubmission&&report.submissionSnapshot?.payload){
                const detail=node('details'),summary=node('summary','보고서에 포함된 내 문답 원문'),original=node('div');
                const payload=report.submissionSnapshot.payload;
                for(const message of payload.messages||[]){original.append(node('strong',message.role==='student'?'내 답변':'제시된 질문'),node('p',message.text,'ojei-pre'));}
                if(payload.reflection)original.append(node('h5','마무리 성찰'),node('p',payload.reflection,'ojei-pre'));
                detail.append(summary,original);host.append(detail);
            }
            const download=node('button','공개 보고서 PDF 다운로드','ojp-button'),status=node('p','','ojei-meta');download.type='button';status.setAttribute('role','status');host.append(download,status);
            download.onclick=async()=>{download.disabled=true;try{
                const client=await load(current.clientAssets);
                await client.exportReport({context:current.context,version:'published',reportRevision:report.revision,assets:current.clientAssets,transport:command=>api(path,{command})});
                status.textContent='선택한 공개 보고서를 내려받았습니다.';
            }catch(error){status.textContent=error.message;if([403,404,409,503].includes(error.status||error.http))host.replaceChildren(node('p','공개 상태 또는 보고서 판을 확인할 수 없습니다. 다시 열어 주세요.','ojei-error'));}finally{download.disabled=false;}};
        }catch(error){if(!host.isConnected)return;const retry=node('button','공개 결과 다시 확인','ojp-button');retry.type='button';retry.onclick=()=>studentReport(host,{api,assignment});host.replaceChildren(node('p',error.message,'ojei-error'),retry);}
    }
    window.OJEssayDocuments={mount,studentReport};
})();
