import {Session,meaningful} from './replay.js?v=1.1.0-rc.2';
import {scenario} from './scenarios.js?v=1.1.0-rc.2';
let a=null,b=null;
const sessionView=s=>s?{...s.view(),inputAtBoundary:s.inputs.filter(x=>x.at===s.cursor).map(x=>({type:x.command.type}))}:null;
const view=()=>({a:sessionView(a),b:sessionView(b),definition:a.definition});
self.onmessage=({data})=>{
    const {id,type,payload={}}=data;
    try{
        let result;
        if(type==='init'){const next=payload.project?Session.load(payload.project):new Session(payload.definition??scenario(payload.scenario??'l02'),payload.overrides??{}),other=payload.project?.comparison?Session.load(payload.project.comparison):null;a=next;b=other;result=view();}
        else if(!a)throw new Error('실습을 먼저 열어 주세요.');
        else if(type==='step'){const count=Math.max(0,Math.min(500,Math.floor(payload.count??1)));if(payload.breakpoint){for(let i=0;i<count;i++){const before=Math.max(a.cursor,b?.cursor??0);a.step();if(b)b.step();if([a,b].filter(Boolean).some(s=>s.kernel.s.events.some(e=>e.type===payload.breakpoint))||Math.max(a.cursor,b?.cursor??0)===before)break;}}else{a.step(count);if(b)b.step(count);}result=view();}
        else if(type==='goto'){a.goto(payload.tick);if(b)b.goto(payload.tick);result=view();}
        else if(type==='previous'){const tick=Math.max(0,Math.max(a.cursor,b?.cursor??0)-1);a.goto(tick);if(b)b.goto(tick);result=view();}
        else if(type==='compare'){b=payload.enabled===false?null:new Session(a.definition,{...a.overrides,...payload.overrides});if(b){a=new Session(a.definition,a.overrides);}result=view();}
        else if(type==='difference'){let found=false;for(let i=0;i<500&&b;i++){const before=Math.max(a.cursor,b.cursor);a.step();b.step();if(meaningful(a.view())!==meaningful(b.view())){found=true;break;}if(Math.max(a.cursor,b.cursor)===before)break;}result={...view(),difference:found};}
        else if(type==='event'){const before=JSON.stringify(a.kernel.s.decisions);for(let i=0;i<200;i++){const tick=a.cursor;a.step();if(b)b.step();if(a.cursor===tick||JSON.stringify(a.kernel.s.decisions)!==before)break;}result=view();}
        else if(type==='command'){(payload.branch==='b'&&b?b:a).command(payload.command);result=view();}
        else if(type==='export'){result=a.export(payload.title);if(b)result.comparison=b.export(payload.title);}
        else throw new Error('알 수 없는 실행 요청입니다.');
        self.postMessage({id,result});
    }catch(error){self.postMessage({id,error:error.message});}
};
