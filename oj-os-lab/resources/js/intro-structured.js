import {expressionArithmetic,ExpressionFault,EXPRESSION_OPERATIONS,initialRamDescription} from './expression-plan.js?v=1.1.0-rc.2';
const clone=value=>structuredClone(value),STOP=Symbol('fault');
const idle=()=>({role:'idle',instruction:null,operation:null,left:null,right:null,result:null,arity:0,equation:null});
const idleExact=()=>({left:null,right:null,result:null});
const ratio=value=>({numerator:value,denominator:1});
const compare=(op,a,b)=>{const left=BigInt(a.numerator)*BigInt(b.denominator),right=BigInt(b.numerator)*BigInt(a.denominator);return op==='>'?left>right:op==='>='?left>=right:op==='<'?left<right:op==='<='?left<=right:op==='=='?left===right:left!==right;};
export function structuredLesson(compiled,{hasVariables,format}){
    const slots=new Map(compiled.slots.map(slot=>[slot.id,slot])),ramLabels=Object.fromEntries(compiled.slots.map(slot=>[slot.id,slot.label])),ram={program:compiled.statements.map(statement=>compiled.source.slice(...statement.range))},exactRam={};
    for(const slot of compiled.slots){ram[slot.id]=null;exactRam[slot.id]=null;}
    const s={power:true,input:{origin:'setup',values:compiled.inputs.map(input=>input.value),slots:compiled.inputs.map(input=>input.id),next:0},ram,cpu:idle(),output:{on:true,value:null,origin:'observation'},disk:{document:null},exact:{ram:exactRam,cpu:idleExact(),output:null},fault:null,status:'ready',lists:Object.fromEntries(compiled.lists.map(list=>[list.name,clone(list)])),condition:null,branchHistory:[],index:null,mutation:null};
    const hasLoops=!!compiled.loops?.length;if(hasLoops)Object.assign(s,{loop:null,loopStack:[],loopHistory:[],loopEntries:0,loopActivations:0});
    const definition={id:'flow',title:'컴퓨터의 전체 흐름',focus:'system',goal:'현재 RAM 값으로 조건과 인덱스를 확인하고 선택한 명령만 실행합니다.',clock:'학습 단계',notice:'교육용 학습 단계이며 실제 CPU 마이크로 틱이나 운영체제 틱이 아닙니다.',expressionMode:true,extendedMode:true,expression:compiled.source,...(hasVariables?{variables:clone(compiled.variables)}:{}),expressionTokens:clone(compiled.tokens),slots:clone(compiled.slots),inputSlots:compiled.inputs.map(input=>input.id),lists:clone(compiled.lists),conditions:clone(compiled.conditions),statements:clone(compiled.statements),plan:[],ramLabels,program:ram.program,resultSlot:null,stageCount:null,stageCountRange:clone(compiled.stageCountRange),steps:[]};
    if(hasLoops)definition.loops=clone(compiled.loops);
    const states=[clone(s)],initialFocus={phase:'idle',operationIndex:null,operandSlots:[],resultSlot:null,nodeId:null,statementIndex:null,conditionId:null,activeRanges:[],reusedRanges:[],listAccesses:[]},steps=[{index:0,title:'학습할 준비',reason:definition.goal,from:null,to:null,operation:'observe',token:null,exact:null,focus:clone(initialFocus),before:clone(s),after:clone(s)}];
    const base=(phase,statement=null,extra={})=>{let loop=hasLoops?s.loopStack.at(-1):null;if(!loop&&hasLoops&&s.loop&&statement){const meta=compiled.loops.find(meta=>meta.id===s.loop.id);if(statement.id===s.loop.id||meta&&statement.start>=meta.bodyRange[0]&&statement.end<=meta.bodyRange[1])loop=s.loop;}return {...clone(initialFocus),phase,statementIndex:statement?.index??null,nodeId:statement?.id??null,conditionId:['if','while'].includes(statement?.type)?statement.id:null,activeRanges:statement?[[statement.start,statement.end]]:[],...(hasLoops?{loopId:loop?.id??null,loopIteration:loop?.iteration??null,loopCheck:loop?.check??null,loopActivation:loop?.activation??null}:{}),...extra};};
    const primary=(value,exact)=>format(value,exact).split(' ≈ ')[0],value=ref=>s.ram[ref.slot],exact=ref=>clone(s.exact.ram[ref.slot]);
    const emit=(title,reason,from,to,operation,focus,apply,token=()=>null,exactToken=()=>null)=>{
        const before=clone(s);let failed=false;
        try{
            if(steps.length>=2048)throw new ExpressionFault('STEP_LIMIT','실행 단계 2048개 한도에 도달해 현재 상태에서 멈췄습니다.');
            if(hasLoops&&s.loopStack.length)s.loop=clone(s.loopStack.at(-1));apply();
        }catch(error){if(!(error instanceof ExpressionFault))throw error;failed=true;s.status='fault';const currentFocus=typeof focus==='function'?focus():focus;s.fault={code:error.code,message:error.message,statementIndex:currentFocus.statementIndex,...(hasLoops?{loopId:s.loop?.id??null,iteration:s.loop?.iteration??null,check:s.loop?.check??null}:{})};
            if(['STEP_LIMIT','LOOP_LIMIT'].includes(error.code)){title='반복 실행 한도에서 멈춤';operation=error.code==='STEP_LIMIT'?'step-limit':'loop-limit';focus={...currentFocus,phase:'limit'};if(hasLoops&&s.loopStack.length){s.loopStack.at(-1).phase='limit';s.loop=clone(s.loopStack.at(-1));s.loopHistory.push({...clone(s.loop),tick:steps.length});}}
            else{s.cpu.result=null;s.exact.cpu.result=null;}
        }
        if(!failed)s.status='running';const after=clone(s),recordFocus=typeof focus==='function'?focus():focus,index=steps.length;
        steps.push({index,title,reason:failed?s.fault.message:reason,from,to,operation,token:failed?null:clone(token()),exact:failed?null:clone(exactToken()),focus:clone(recordFocus),before,after});states.push(after);if(failed)throw STOP;
    };
    const getListAccess=(name,refRange,indexRange,mode)=>({...clone(s.index),list:name,referenceRange:clone(refRange),indexRange:clone(indexRange),mode});
    function resolve(name,refRange,indexRange,indexValue,mode,statement,policy='read',prepared=null){
        const list=s.lists[name],f=phase=>base(phase,statement,{mutationId:mode==='write'&&s.mutation?.id===statement?.id?s.mutation.id:null,activeRanges:[clone(indexRange)],listAccesses:[getListAccess(name,refRange,indexRange,mode)]});
        emit('인덱스 값을 읽기','현재 RAM 값이나 계산 결과에서 사용할 원소 번호를 읽습니다.','memory','cpu','index-read',()=>f('index-read'),()=>{
            const e=indexValue();s.index={list:name,value:e.numerator/e.denominator,exact:e,index:e.denominator===1?e.numerator:null,slot:null,address:null,length:list.length};s.cpu.index=clone(s.index);
            if(mode==='write'&&s.mutation?.id===statement?.id){s.mutation.phase='index-read';s.cpu.operation=s.mutation.operation;s.cpu.role='control';}
            if(prepared){s.mutation.value=prepared.value;s.mutation.exactValue=clone(prepared.exact);s.cpu.right=prepared.value;s.exact.cpu.right=clone(prepared.exact);}
        },()=>s.index.value,()=>s.index.exact);
        emit('원소 주소를 확인','0부터 시작하는 정수 인덱스와 현재 리스트 길이를 확인합니다.','cpu','memory','index',()=>f('index'),()=>{
            const e=s.index.exact;if(e.denominator!==1)throw new ExpressionFault('INDEX_NOT_INTEGER','리스트 인덱스는 정수여야 합니다.');const index=e.numerator,upper=policy==='insert'?list.length:list.length-1;
            if(index<0||index>upper)throw new ExpressionFault('INDEX_RANGE','리스트 인덱스가 현재 길이의 범위를 벗어났습니다.');if(policy==='insert'&&list.length>=16)throw new ExpressionFault('LIST_CAPACITY','리스트는 최대 16개까지 저장할 수 있습니다.');
            const slot=list.slots[index];s.index={...s.index,index,slot,address:slots.get(slot).address};s.cpu.index=clone(s.index);
            if(mode==='write'&&s.mutation?.id===statement?.id){s.mutation.phase='index';s.mutation.index=index;}
        },()=>s.index.address);
        return {slot:s.index.slot,accesses:[getListAccess(name,refRange,indexRange,mode)]};
    }
    const target=node=>({slot:compiled.bindings[node.name].slot,accesses:[]});
    // Index expressions must run before emitting their two address stages.
    function element(node,statement,mode='read'){
        const index=expression(node.index,null,statement);return resolve(node.name,[node.start,node.end],node.indexRange,()=>exact(index),mode,statement);
    }
    function writeResult(destination,statement,assignment,node,accesses){
        const f=base('write',statement,{nodeId:node?.id??statement.id,operandSlots:accesses.sourceSlots??[],resultSlot:destination.slot,activeRanges:[[node?.start??statement.rhs.start,node?.end??statement.rhs.end]],listAccesses:[...(accesses.records??[]),...destination.accesses]});
        if(assignment){f.assignment=true;f.activeRanges.push([statement.target.start,statement.target.end],clone(statement.operatorRange));}
        emit(assignment?'같은 RAM 자리에 다시 저장':'중간값을 RAM에 보관','CPU가 준비한 값을 지정된 RAM 칸에 기록합니다.','cpu','memory','write',f,()=>{s.ram[destination.slot]=s.cpu.result;s.exact.ram[destination.slot]=clone(s.exact.cpu.result);s.cpu.role='control';},()=>s.ram[destination.slot],()=>s.exact.ram[destination.slot]);
    }
    function expression(node,destination=null,statement=null){
        if(node.type==='group')return expression(node.expression,destination,statement);
        if(node.type==='literal')return {slot:node.slot,accesses:[]};if(node.type==='ref')return {slot:compiled.bindings[node.name].slot,accesses:[]};if(node.type==='length')return {slot:s.lists[node.name].headerSlot,accesses:[]};if(node.type==='index')return element(node,statement);
        const args=node.type==='unary'?[expression(node.operand,null,statement)]:[expression(node.left,null,statement),expression(node.right,null,statement)],dest=destination??{slot:node.slot,accesses:[]},records=args.flatMap(arg=>arg.accesses),operands=args.map(arg=>arg.slot),f=phase=>base(phase,statement,{nodeId:node.id,operandSlots:operands,resultSlot:dest.slot,activeRanges:[[node.start,node.end]],listAccesses:records});
        const spec=EXPRESSION_OPERATIONS[node.operation];
        emit('제어 부분이 명령을 확인','CPU가 실행할 산술 명령을 확인합니다.','memory','cpu','control',f('control'),()=>{s.cpu={...idle(),role:'control',operation:node.operation,arity:args.length,instruction:spec.label};s.exact.cpu=idleExact();},()=>s.cpu.instruction);
        emit('계산할 값을 CPU로 전달','현재 RAM의 값을 읽습니다. 앞선 문장에서 바뀐 값도 그대로 사용합니다.','memory','cpu','read',f('read'),()=>{
            s.cpu.left=value(args[0]);s.exact.cpu.left=exact(args[0]);s.cpu.right=args[1]?value(args[1]):null;s.exact.cpu.right=args[1]?exact(args[1]):null;
            const text=args.map(arg=>{const text=primary(value(arg),exact(arg));return text.startsWith('-')||text.includes('/')?`(${text})`:text;});s.cpu.equation=args.length===1?`${spec.symbol}(${text[0]})`:`${text[0]} ${spec.symbol} ${text[1]}`;
        },()=>s.cpu.equation);
        emit(`연산 부분의 ${spec.label}`,'준비한 정확한 값으로 계산합니다.','cpu','cpu',node.operation,f('compute'),()=>{s.cpu.role='compute';const result=expressionArithmetic(node.operation,args.map(exact));s.exact.cpu.result=result;s.cpu.result=result.numerator/result.denominator;s.cpu.equation+=' = '+primary(s.cpu.result,result);},()=>s.cpu.equation);
        writeResult(dest,statement,!!destination,node,{sourceSlots:operands,records});return dest;
    }
    let lastOutput=null;
    function assign(statement){
        const dest=statement.target.type==='index'?element(statement.target,statement,'write'):target(statement.target,statement),root=node=>node.type==='group'?root(node.expression):node;
        if(['unary','binary'].includes(root(statement.rhs).type))expression(statement.rhs,dest,statement);
        else{const source=expression(statement.rhs,null,statement),f=phase=>base(phase,statement,{operandSlots:[source.slot],resultSlot:dest.slot,activeRanges:[[statement.rhs.start,statement.rhs.end]],listAccesses:source.accesses});
            emit('제어 부분이 대입 명령을 확인','오른쪽 값을 읽어 대상 RAM 칸에 저장할 준비를 합니다.','memory','cpu','control',f('control'),()=>{s.cpu={...idle(),role:'control',operation:'copy',arity:1,instruction:'값 복사'};s.exact.cpu=idleExact();},()=>s.cpu.instruction);
            emit('대입할 값을 CPU로 전달','RAM의 현재 값을 계산 없이 읽습니다.','memory','cpu','read',f('read'),()=>{s.cpu.left=value(source);s.cpu.result=s.cpu.left;s.exact.cpu.left=exact(source);s.exact.cpu.result=exact(source);s.cpu.equation=`값 ${primary(s.cpu.left,s.exact.cpu.left)} 복사`;},()=>s.cpu.left,()=>s.exact.cpu.left);
            writeResult(dest,statement,true,null,{sourceSlots:[source.slot],records:source.accesses});
        }lastOutput={kind:'slot',...dest,statement};
    }
    const loopEvent=frame=>{s.loop=clone(frame);s.loopHistory.push({...clone(frame),tick:steps.length});if(s.loopHistory.length>512)s.loopHistory.shift();};
    function decide(statement,frame=null){
        const f=phase=>base(phase,statement,{conditionId:statement.id,activeRanges:[clone(statement.conditionRange)],selectedRanges:clone(s.condition?.id===statement.id?s.condition.selectedRanges:[]),skippedRanges:clone(s.condition?.id===statement.id?s.condition.skippedRanges:[]),...(frame?{loopId:frame.id,loopIteration:frame.iteration,loopCheck:frame.check,loopActivation:frame.activation}:{})});
        emit('조건 명령을 확인','조건의 두 값을 비교한 뒤 실행할 분기를 고릅니다.','memory','cpu','control',()=>f('control'),()=>{
            if(frame){if(!frame.activation){frame.activation=++s.loopActivations;s.loopStack.push(frame);}frame.check++;frame.phase='check';const [start,end]=statement.bodyRange;s.branchHistory=s.branchHistory.filter(record=>{const meta=compiled.conditions.find(meta=>meta.id===record.id);return record.id!==statement.id&&(!meta||meta.range[0]<start||meta.range[1]>end);});loopEvent(frame);}
            const active=hasLoops?s.loopStack.at(-1):null;s.condition={id:statement.id,operator:statement.operator,left:null,right:null,exactLeft:null,exactRight:null,result:null,selection:null,selectedRanges:[],skippedRanges:[],...(active?{loopId:active.id,activation:active.activation,check:active.check,iteration:active.iteration,loopPath:s.loopStack.map(entry=>({id:entry.id,activation:entry.activation,check:entry.check,iteration:entry.iteration}))}:{})};s.cpu={...idle(),role:'control',operation:'compare',instruction:'조건 비교'};s.exact.cpu=idleExact();
        });
        const left=expression(statement.left,null,statement),right=expression(statement.right,null,statement);
        emit('조건의 값을 읽기','현재 RAM의 두 값을 읽어 비교를 준비합니다.','memory','cpu','read',()=>({...f('read'),operandSlots:[left.slot,right.slot],listAccesses:[...left.accesses,...right.accesses]}),()=>{Object.assign(s.condition,{left:value(left),right:value(right),exactLeft:exact(left),exactRight:exact(right)});s.cpu={...idle(),role:'control',operation:'compare',left:value(left),right:value(right),instruction:'조건 비교',equation:`${primary(value(left),exact(left))} ${statement.operator} ${primary(value(right),exact(right))}`};s.exact.cpu={left:exact(left),right:exact(right),result:null};},()=>s.cpu.equation);
        emit('조건을 비교','정확한 값으로 참인지 거짓인지 판단합니다.','cpu','cpu','compare',()=>f('compare'),()=>{s.condition.result=compare(statement.operator,s.condition.exactLeft,s.condition.exactRight);s.cpu.role='compute';s.cpu.equation+=' → '+(s.condition.result?'참':'거짓');},()=>s.condition.result);
        emit('실행할 분기를 선택','선택한 블록만 실행하고 다른 블록은 건너뜁니다.','cpu','cpu','branch',()=>f('branch'),()=>{
            const chosen=s.condition.result;s.condition.selection=frame?(chosen?'body':'exit'):(chosen?'then':'else');const bodyRange=frame?statement.bodyRange:statement.thenRange;s.condition.selectedRanges=(chosen?[bodyRange]:statement.elseRange?[statement.elseRange]:[]).map(clone);s.condition.skippedRanges=(chosen?(statement.elseRange?[statement.elseRange]:[]):[bodyRange]).map(clone);
            if(frame){if(chosen){if(s.loopEntries>=128)frame.phase='pending';else{s.loopEntries++;frame.iteration++;frame.phase='pass';}}else{frame.phase='exit';s.loopStack.pop();}s.condition.iteration=frame.iteration;s.condition.loopPath=s.condition.loopPath.map(entry=>entry.id===frame.id&&entry.activation===frame.activation?{...entry,iteration:frame.iteration,check:frame.check}:entry);loopEvent(frame);}s.branchHistory.push(clone(s.condition));
        },()=>s.condition.selection);
        return s.condition.result;
    }
    function condition(statement){execute(decide(statement)?statement.then:statement.otherwise);}
    function loop(statement){
        const frame={id:statement.id,activation:0,iteration:0,completed:0,check:0,phase:'check'};
        while(decide(statement,frame)){
            if(frame.phase==='pending')emit('반복 횟수 한도 확인','전체 반복 본문 진입 128회를 마쳐 다음 본문은 실행하지 않습니다.','cpu','cpu','loop-limit',()=>base('limit',statement),()=>{throw new ExpressionFault('LOOP_LIMIT','전체 반복 본문 진입 128회 한도에 도달해 멈췄습니다.');});
            execute(statement.body);
            emit('반복 조건으로 돌아가기','본문을 마쳤습니다. 현재 RAM 값으로 반복 조건을 다시 확인합니다.','cpu','cpu','loop-back',()=>base('loop-back',statement,{activeRanges:[clone(statement.conditionRange)]}),()=>{frame.completed++;frame.phase='back';loopEvent(frame);s.cpu.role='control';s.cpu.operation='loop-back';s.cpu.instruction='반복 조건으로 돌아가기';});
        }
    }
    function mutate(statement){
        const list=s.lists[statement.name],operation=statement.operation,id=statement.id,f=(phase,extra={})=>base(phase,statement,{mutationId:id,activeRanges:[[statement.start,statement.end]],...extra});
        emit('리스트 변경 명령을 확인','인수와 현재 길이를 확인한 뒤 원소와 길이를 차례로 기록합니다.','memory','cpu','control',f('control'),()=>{s.mutation={id,list:statement.name,operation,index:null,lengthBefore:list.length,lengthAfter:list.length,fromSlot:null,toSlot:null,removed:null,phase:'control'};s.cpu={...idle(),role:'control',operation,instruction:`${statement.name}.${operation}`};s.exact.cpu=idleExact();});
        const args=statement.args.map(arg=>expression(arg,null,statement)),indexArg=operation==='insert'||operation==='pop'&&args.length?args[0]:null,valueArg=operation==='append'?args[0]:operation==='insert'?args[1]:null,prepared=valueArg?{value:value(valueArg),exact:exact(valueArg)}:null;
        const indexRange=indexArg?[statement.args[0].start,statement.args[0].end]:[statement.start,statement.end],resolved=resolve(statement.name,[statement.start,statement.end],indexRange,()=>indexArg?exact(indexArg):ratio(operation==='pop'?list.length-1:list.length),'write',statement,operation==='pop'?'read':'insert',prepared),index=s.index.index,length=list.length;
        s.mutation.index=index;const mutationAccess=(slot,mode)=>({list:statement.name,index:list.slots.indexOf(slot),slot,address:slots.get(slot).address,mode,referenceRange:[statement.start,statement.end],indexRange});
        const transfer=(from,to)=>{const fromSlot=list.slots[from],toSlot=list.slots[to],shift={fromSlot,toSlot,fromIndex:from,toIndex:to},focus=phase=>f(phase,{shift,operandSlots:[fromSlot],resultSlot:toSlot,listAccesses:[mutationAccess(fromSlot,'read'),mutationAccess(toSlot,'write')]});
            emit('이동할 원소를 읽기','원본 RAM 값을 CPU 버퍼로 읽습니다.','memory','cpu','read',focus('read'),()=>{s.mutation={...s.mutation,phase:'read',fromSlot,toSlot};s.cpu.result=s.ram[fromSlot];s.exact.cpu.result=clone(s.exact.ram[fromSlot]);},()=>s.cpu.result,()=>s.exact.cpu.result);
            emit('원소를 이웃 칸에 기록','같은 예약 영역 안에서 원소를 복사합니다. 주소 영역을 재배치하지 않습니다.','cpu','memory','write',focus('write'),()=>{s.mutation.phase='write';s.ram[toSlot]=s.cpu.result;s.exact.ram[toSlot]=clone(s.exact.cpu.result);},()=>s.ram[toSlot],()=>s.exact.ram[toSlot]);
        };
        if(operation==='pop'){
            const removedSlot=resolved.slot;emit('삭제할 원소를 읽기','삭제할 값을 확인한 뒤 뒤 원소를 앞으로 당깁니다.','memory','cpu','read',f('read',{operandSlots:[removedSlot],listAccesses:[mutationAccess(removedSlot,'read')]}),()=>{s.mutation.phase='read';s.mutation.fromSlot=removedSlot;s.mutation.toSlot=null;s.mutation.removed=s.ram[removedSlot];s.mutation.exactRemoved=clone(s.exact.ram[removedSlot]);},()=>s.mutation.removed,()=>s.mutation.exactRemoved);
            for(let at=index;at<length-1;at++)transfer(at+1,at);const tail=list.slots[length-1];emit('마지막 칸을 비우기','당기기가 끝난 마지막 예약 칸을 비웁니다.','cpu','memory','clear',f('clear',{resultSlot:tail,listAccesses:[mutationAccess(tail,'write')]}),()=>{s.mutation.phase='clear';s.mutation.toSlot=tail;s.ram[tail]=null;s.exact.ram[tail]=null;});
        }else{
            for(let at=length;at>index;at--)transfer(at-1,at);const slot=list.slots[index];emit('새 원소를 기록','이동 전에 준비한 인수 값을 지정한 원소 칸에 기록합니다.','cpu','memory','write',f('write',{resultSlot:slot,listAccesses:[mutationAccess(slot,'write')]}),()=>{s.mutation.phase='write';s.mutation.fromSlot=valueArg?.slot??null;s.mutation.toSlot=slot;s.ram[slot]=prepared.value;s.exact.ram[slot]=clone(prepared.exact);},()=>s.ram[slot],()=>s.exact.ram[slot]);
        }
        emit('리스트 길이를 기록','원소 이동과 기록을 마친 뒤 길이 헤더를 바꿉니다.','cpu','memory','length',f('length',{resultSlot:list.headerSlot}),()=>{list.length=length+(operation==='pop'?-1:1);s.ram[list.headerSlot]=list.length;s.exact.ram[list.headerSlot]=ratio(list.length);s.mutation.phase='length';s.mutation.fromSlot=null;s.mutation.toSlot=list.headerSlot;s.mutation.lengthAfter=list.length;},()=>list.length,()=>ratio(list.length));
        lastOutput={kind:'list',name:statement.name,statement};
    }
    function execute(body){for(const statement of body){if(statement.type==='assign')assign(statement);else if(statement.type==='if')condition(statement);else if(statement.type==='while')loop(statement);else if(statement.type==='mutation')mutate(statement);else lastOutput={kind:'slot',...expression(statement.value,null,statement),statement};}}
    try{
        for(const input of compiled.inputs){
            const preparation=initialRamDescription(input,slots.get(input.id));
            emit(preparation,preparation,null,'memory','prepare',base('input',null,{nodeId:input.id,operandSlots:[input.id],activeRanges:clone(input.ranges??[input.range])}),()=>{s.ram[input.id]=input.value;s.exact.ram[input.id]=clone(input.exact);s.input.next++;});
        }
        execute(compiled.ast.body);
        if(lastOutput){const current=lastOutput,outputSlots=()=>current.kind==='list'?s.lists[current.name].slots.slice(0,s.lists[current.name].length):[current.slot],f=phase=>base(phase,current.statement,{operandSlots:outputSlots(),resultSlot:current.kind==='slot'?current.slot:null,activeRanges:[[current.statement.start,current.statement.end]],outputList:current.kind==='list'?current.name:null});
            emit('문장 실행 완료','모든 문장을 실행했습니다.',null,null,'finish',()=>f('output'),()=>{});
            emit('실습기가 RAM 값을 확인','실습기가 실행이 끝난 RAM 값을 보여줍니다.','memory',null,'observe',()=>f('output'),()=>{const ids=outputSlots();s.output.value=current.kind==='list'?ids.map(id=>s.ram[id]):s.ram[current.slot];s.exact.output=current.kind==='list'?ids.map(id=>clone(s.exact.ram[id])):clone(s.exact.ram[current.slot]);});definition.resultSlot=current.kind==='slot'?current.slot:null;
        }
    }catch(error){if(error!==STOP)throw error;}
    if(s.status!=='fault'){s.status='complete';states[states.length-1].status='complete';steps.at(-1).after.status='complete';if(!lastOutput)steps.at(-1).reason='선택한 경로의 문장을 모두 실행했습니다.';}
    definition.steps=steps.slice(1).map(({index,title,reason,from,to,operation,focus})=>({index,title,reason,from,to,operation,token:null,focus:clone(focus)}));
    return {definition,state:states[0],preparedStates:states,preparedSteps:steps};
}
