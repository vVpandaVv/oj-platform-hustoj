import {compileExpression,expressionVariables,expressionArithmetic,ExpressionFault,EXPRESSION_OPERATIONS,initialRamDescription} from './expression-plan.js?v=1.1.0-rc.2';
import {structuredLesson} from './intro-structured.js?v=1.1.0-rc.2';
import {proceduralLesson} from './intro-procedural.js?v=1.1.0-rc.2';
// Concept-learning stages are independent of hardware microticks and OS ticks.
const clone=value=>structuredClone(value);
export const INTRO_VALUE_MIN=-999;
export const INTRO_VALUE_MAX=999;
const defaultValues=Object.freeze([5,3,10]);
const defaultOperations=Object.freeze(['multiply','multiply']);
export const INTRO_OPERATIONS=Object.freeze({
    add:Object.freeze({label:'더하기',symbol:'+'}),
    subtract:Object.freeze({label:'빼기',symbol:'−'}),
    multiply:Object.freeze({label:'곱하기',symbol:'×'}),
    divide:Object.freeze({label:'나누기',symbol:'÷'}),
});
export const INTRO_SUM_PROGRAMS=Object.freeze({while:'while(i<values.length){sum=sum+values[i]; i=i+1;}',for:'for(i=0;i<values.length;i=i+1){sum=sum+values[i];}'});
const exampleInfo=[
    {id:'flow',title:'컴퓨터의 전체 흐름',focus:'system',goal:'수식의 값을 RAM에 준비하고 CPU가 계산해 출력하는 과정을 봅니다.'},
    {id:'cpu',title:'CPU의 두 역할',focus:'cpu',goal:'제어 부분이 명령과 자료를 준비하고 연산 부분이 두 번 계산하는 과정을 봅니다.'},
    {id:'memory',title:'주기억은 작업대',focus:'memory',goal:'RAM의 값을 읽고 중간 결과를 보관하며, 전원을 끄면 값이 사라지는 것을 봅니다.'},
    {id:'disk',title:'저장은 따로',focus:'storage',goal:'RAM의 문서를 따로 저장해야 디스크에 남고, 전원을 다시 켠 뒤 불러올 수 있음을 봅니다.'},
];
export const INTRO_EXAMPLES=Object.freeze(exampleInfo.map(info=>Object.freeze(info)));

const labels={a:'첫 수',b:'둘째 수',c:'셋째 수',intermediate:'중간값',result:'결과',document:'작업 중인 문서',program:'실행할 명령'};
const idleCpu=()=>({role:'idle',instruction:null,operation:null,left:null,right:null,result:null});
const idleExactCpu=()=>({left:null,right:null,result:null});
const stageFocus=(phase='idle',operationIndex=null,operandSlots=[],resultSlot=null)=>({phase,operationIndex,operandSlots:[...operandSlots],resultSlot});
const stage=(title,reason,from,to,operation,apply,token=()=>null,exact=()=>null,focus=stageFocus())=>({title,reason,from,to,operation,apply,token,exact,focus});
const number=value=>{if(typeof value!=='number'||!Number.isFinite(value))throw new Error('계산할 RAM 값이 준비되지 않았습니다.');return value;};
function rational(numerator,denominator=1){
    if(!Number.isSafeInteger(numerator)||!Number.isSafeInteger(denominator)||denominator===0)throw new Error('정확한 계산 범위를 벗어났습니다.');
    if(numerator===0)return {numerator:0,denominator:1};
    if(denominator<0){numerator=-numerator;denominator=-denominator;}
    let left=Math.abs(numerator),right=denominator;while(right){const rest=left%right;left=right;right=rest;}
    return {numerator:numerator/left,denominator:denominator/left};
}
function arithmetic(operation,left,right){
    const a=left.numerator,b=left.denominator,c=right.numerator,d=right.denominator;
    if(operation==='add')return rational(a*d+c*b,b*d);
    if(operation==='subtract')return rational(a*d-c*b,b*d);
    if(operation==='multiply')return rational(a*c,b*d);
    return rational(a*d,b*c);
}
export function introNumber(value,exact){
    if(value===null||value===undefined)return '비어 있음';
    if(typeof value!=='number')return String(value);
    if(!Number.isFinite(value))return '계산할 수 없음';
    if(!exact||!Number.isSafeInteger(exact.numerator)||!Number.isSafeInteger(exact.denominator)||exact.denominator===0)return Number.isInteger(value)?String(value):String(Number(value.toFixed(8)));
    const normalized=rational(exact.numerator,exact.denominator),n=BigInt(normalized.numerator),d=BigInt(normalized.denominator);
    if(d===1n)return n.toString();
    let rest=d;while(rest%2n===0n)rest/=2n;while(rest%5n===0n)rest/=5n;
    if(rest===1n){
        const absolute=n<0n?-n:n;let remainder=absolute%d,digits='';
        while(remainder){remainder*=10n;digits+=(remainder/d).toString();remainder%=d;}
        return `${n<0n?'-':''}${absolute/d}.${digits}`;
    }
    const approximate=Number((normalized.numerator/normalized.denominator).toFixed(8));
    return `${normalized.numerator}/${normalized.denominator} ≈ ${approximate}`;
}

function input(slot){
    return stage(`${labels[slot]}를 RAM에 보관`,`입력장치가 받은 ${labels[slot]}를 지금 사용할 수 있도록 RAM에 보관합니다.`,'input','memory','input',s=>{
        if(s.input.next>=s.input.values.length)throw new Error('준비된 입력이 없습니다.');
        s.ram[slot]=s.input.values[s.input.next++];s.exact.ram[slot]=rational(s.ram[slot]);
    },(_,after)=>after.ram[slot],(_,after)=>after.exact.ram[slot],stageFocus('input',null,[slot]));
}
function control(index,operation,focus=stageFocus('control')){
    return stage('제어 부분이 명령을 확인','CPU의 제어 부분이 RAM의 다음 명령을 읽고 할 일을 정합니다.','memory','cpu','control',s=>{
        const instruction=s.ram.program?.[index];if(typeof instruction!=='string')throw new Error('RAM의 명령이 준비되지 않았습니다.');
        s.cpu={...idleCpu(),role:'control',instruction,operation};s.exact.cpu=idleExactCpu();
    },(_,after)=>after.cpu.instruction,()=>null,focus);
}
function read(left,right,focus=stageFocus('read',null,[left,right])){
    return stage('계산할 값을 CPU로 전달','제어 부분이 RAM에서 필요한 두 값을 읽어 연산 부분에 준비합니다.','memory','cpu','read',s=>{
        s.cpu.left=number(s.ram[left]);s.cpu.right=number(s.ram[right]);s.cpu.role='control';s.exact.cpu.left=clone(s.exact.ram[left]);s.exact.cpu.right=clone(s.exact.ram[right]);
    },(_,after)=>`${introNumber(after.cpu.left,after.exact.cpu.left)} · ${introNumber(after.cpu.right,after.exact.cpu.right)}`,()=>null,focus);
}
function calculate(operation,focus=stageFocus('compute')){
    const {symbol,label}=INTRO_OPERATIONS[operation];
    return stage(`연산 부분의 ${label}`,`CPU의 연산 부분이 준비된 두 값으로 ${label}를 수행합니다.`,'cpu','cpu',operation,s=>{
        number(s.cpu.left);number(s.cpu.right);
        if(s.cpu.operation!==operation)throw new Error('제어 부분이 정한 연산과 다릅니다.');
        s.cpu.role='compute';s.cpu.result=null;s.exact.cpu.result=null;
        if(operation==='divide'&&s.exact.cpu.right.numerator===0){
            s.status='fault';s.fault={message:'0으로 나눌 수 없어 계산을 멈췄습니다. 계산 결과를 RAM에 쓰거나 출력하지 않았습니다.',operation,left:s.cpu.left,right:s.cpu.right};return;
        }
        const result=arithmetic(operation,s.exact.cpu.left,s.exact.cpu.right);s.exact.cpu.result=result;s.cpu.result=result.numerator/result.denominator;
    },(_,after)=>`${introNumber(after.cpu.left,after.exact.cpu.left)} ${symbol} ${introNumber(after.cpu.right,after.exact.cpu.right)} = ${introNumber(after.cpu.result,after.exact.cpu.result)}`,()=>null,focus);
}
function write(slot,focus=stageFocus('write',null,[],slot)){
    return stage(`${labels[slot]}${slot==='intermediate'?'을':'를'} RAM에 보관`,'CPU의 결과를 RAM에 돌려놓아 다음 명령에서 사용할 수 있게 합니다.','cpu','memory','write',s=>{
        s.ram[slot]=number(s.cpu.result);s.exact.ram[slot]=clone(s.exact.cpu.result);s.cpu.role='control';
    },(_,after)=>after.ram[slot],(_,after)=>after.exact.ram[slot],focus);
}
function cycle(index,operation,left,right,destination,operationIndex=index){
    const focus=phase=>stageFocus(phase,operationIndex,[left,right],destination);
    return [control(index,operation,focus('control')),read(left,right,focus('read')),calculate(operation,focus('compute')),write(destination,focus('write'))];
}
function output(slot){
    return stage('결과를 출력장치로 전달','RAM에 보관한 결과를 출력장치로 보내 사람이 확인합니다.','memory','output','output',s=>{
        if(s.ram[slot]===null)throw new Error('출력할 RAM 값이 없습니다.');
        s.output={on:true,value:clone(s.ram[slot])};s.exact.output=clone(s.exact.ram[slot]??null);s.cpu={...s.cpu,role:'control',instruction:s.cpu.operation==='output'?s.cpu.instruction:'RAM의 값을 출력',operation:'output'};
    },(_,after)=>after.output.value,(_,after)=>after.exact.output,stageFocus('output',null,[slot],slot==='result'?'result':null));
}
const powerOff=()=>stage('전원을 끄기','RAM의 값과 CPU의 작업 내용, 화면의 출력은 사라지고 디스크의 저장 내용은 남습니다.','power','memory','power-off',s=>{
    s.power=false;for(const key of Object.keys(s.ram))s.ram[key]=null;for(const key of Object.keys(s.exact.ram))s.exact.ram[key]=null;s.cpu=idleCpu();s.exact.cpu=idleExactCpu();s.output={on:false,value:null};s.exact.output=null;
},()=> '전원 꺼짐');

function expressionLesson(source,variables,hasVariables=false){
    const compiled=compileExpression(source,hasVariables?expressionVariables(variables):{}),info=INTRO_EXAMPLES.find(item=>item.id==='flow'),slotById=new Map(compiled.slots.map(slot=>[slot.id,slot]));
    if(compiled.procedural)return proceduralLesson(compiled,{hasVariables,format:introNumber});
    if(compiled.extended)return structuredLesson(compiled,{hasVariables,format:introNumber});
    const statements=compiled.statements??[{index:0,assignment:compiled.assignment??null,planStart:0,planEnd:compiled.plan.length,rhsSlot:compiled.rhsSlot}],multi=!!compiled.statements;
    const ramLabels={...labels,...Object.fromEntries(compiled.slots.map(slot=>[slot.id,slot.label]))},cpu=()=>({...idleCpu(),arity:0,equation:null});
    const focus=(phase,node=null,statement=null)=>({...stageFocus(phase,node?compiled.plan.indexOf(node):null,node?.operandSlots??[],node?.resultSlot??null),nodeId:node?.id??null,activeRanges:node?[[node.start,node.end]]:[],reusedRanges:node?node.operandSlots.flatMap((id,index)=>slotById.get(id).kind==='input'?[]:[clone(node.operandRanges[index])]):[],...(multi?{statementIndex:node?.statementIndex??statement?.index??null}:{})});
    const writeBack=(node,statement,writeFocus=focus('write',node,statement))=>{
        const assignment=statement.assignment,slot=node?.resultSlot??assignment.targetSlot,assigned=assignment?.targetSlot===slot;
        if(assigned)writeFocus={...writeFocus,assignment:true,activeRanges:[...writeFocus.activeRanges,clone(assignment.targetRange),clone(assignment.operatorRange)]};
        return stage(assigned?`${ramLabels[slot]}의 같은 RAM 자리에 다시 저장`:`${ramLabels[slot]}를 RAM에 보관`,assigned?'CPU가 준비한 값을 대상 변수의 기존 RAM 자리에 덮어씁니다. 입력 설정은 바뀌지 않고 실행 중 RAM 값만 바뀝니다.':'계산한 값을 RAM에 기록해 다음 연산이나 출력에서 다시 사용합니다.','cpu','memory','write',s=>{
            s.ram[slot]=number(s.cpu.result);s.exact.ram[slot]=clone(s.exact.cpu.result);s.cpu.role='control';
        },(_,after)=>after.ram[slot],(_,after)=>after.exact.ram[slot],writeFocus);
    };
    const primary=(value,exact)=>introNumber(value,exact).split(' ≈ ')[0];
    const equation=(node,s)=>{
        const values=node.operandSlots.map(id=>primary(s.ram[id],s.exact.ram[id])),symbol=EXPRESSION_OPERATIONS[node.operation].symbol;
        const atom=value=>value.startsWith('-')||value.includes('/')?`(${value})`:value;
        return node.arity===1?`${symbol}(${values[0]})`:`${atom(values[0])} ${symbol} ${atom(values[1])}`;
    };
    const program=[];
    for(const statement of statements){
        for(const node of compiled.plan.slice(statement.planStart,statement.planEnd))program.push(`${EXPRESSION_OPERATIONS[node.operation].label}: ${node.operandSlots.map(id=>ramLabels[id]).join(' · ')} → ${ramLabels[node.resultSlot]}`);
        if(statement.assignment&&statement.planStart===statement.planEnd)program.push(`대입: ${ramLabels[statement.rhsSlot]} → ${ramLabels[statement.assignment.targetSlot]}`);
    }
    const observesRam=multi||Boolean(compiled.assignment);
    if(!observesRam)program.push(`출력: ${ramLabels[compiled.resultSlot]}`);
    const calculatorKeys=!observesRam&&compiled.inputs.every(input=>!input.name);
    const steps=compiled.inputs.map(input=>{
        const slot=slotById.get(input.id);
        const preparation=calculatorKeys?`계산기에 입력한 ${input.value} → RAM[${slot.address}]`:initialRamDescription(input,slot);
        return stage(preparation,preparation,calculatorKeys?'input':null,'memory',calculatorKeys?'input':'prepare',s=>{
        s.ram[input.id]=input.value;s.exact.ram[input.id]=clone(input.exact);s.input.next++;
        },(_,after)=>calculatorKeys?after.ram[input.id]:null,(_,after)=>calculatorKeys?after.exact.ram[input.id]:null,{...focus('input'),nodeId:input.id,operandSlots:[input.id],activeRanges:clone(input.ranges??[input.range])});
    });
    let instructionIndex=0;
    for(const statement of statements){
    for(const node of compiled.plan.slice(statement.planStart,statement.planEnd)){
        const commandIndex=instructionIndex++;
        const spec=EXPRESSION_OPERATIONS[node.operation];
        steps.push(stage('제어 부분이 명령을 확인','계산할 다음 명령을 RAM에서 읽어 제어 부분이 할 일을 정합니다.','memory','cpu','control',s=>{
            s.cpu={...cpu(),role:'control',instruction:s.ram.program[commandIndex],operation:node.operation,arity:node.arity};s.exact.cpu=idleExactCpu();
        },(_,after)=>after.cpu.instruction,()=>null,focus('control',node)));
        steps.push(stage('계산할 값을 CPU로 전달','이미 준비된 RAM의 값을 읽습니다. 중간값은 앞에서 계산한 하위 수식의 결과입니다.','memory','cpu','read',s=>{
            s.cpu.left=number(s.ram[node.operandSlots[0]]);s.exact.cpu.left=clone(s.exact.ram[node.operandSlots[0]]);
            s.cpu.right=node.arity===2?number(s.ram[node.operandSlots[1]]):null;s.exact.cpu.right=node.arity===2?clone(s.exact.ram[node.operandSlots[1]]):null;
            s.cpu.equation=equation(node,s);
        },(_,after)=>node.operandSlots.map(id=>primary(after.ram[id],after.exact.ram[id])).join(' · '),()=>null,focus('read',node)));
        steps.push(stage(`연산 부분의 ${spec.label}`,`CPU의 연산 부분이 준비된 값으로 ${spec.label}를 수행합니다.`,'cpu','cpu',node.operation,s=>{
            s.cpu.role='compute';s.cpu.result=null;s.exact.cpu.result=null;
            try{
                const exact=expressionArithmetic(node.operation,node.operandSlots.map(id=>s.exact.ram[id]));
                s.exact.cpu.result=exact;s.cpu.result=exact.numerator/exact.denominator;s.cpu.equation=`${s.cpu.equation} = ${primary(s.cpu.result,exact)}`;
            }catch(error){
                if(!(error instanceof ExpressionFault))throw error;
                s.status='fault';s.fault={code:error.code,message:`${error.message} 이 계산 결과는 RAM에 기록하거나 출력하지 않았습니다.`,operation:node.operation,nodeId:node.id,...(multi?{statementIndex:statement.index}:{})};
            }
        },(_,after)=>after.cpu.equation,()=>null,focus('compute',node)));
        steps.push(writeBack(node,statement));
    }
    if(statement.assignment&&statement.planStart===statement.planEnd){
        const commandIndex=instructionIndex++,sourceSlot=statement.rhsSlot,targetSlot=statement.assignment.targetSlot,copyFocus=phase=>({...focus(phase,null,statement),operandSlots:[sourceSlot],resultSlot:targetSlot,activeRanges:[clone(statement.assignment.rhsRange)]});
        steps.push(stage('제어 부분이 대입 명령을 확인','오른쪽 값을 계산 없이 읽어 대상 변수의 같은 RAM 자리에 저장할 명령을 확인합니다.','memory','cpu','control',s=>{
            s.cpu={...cpu(),role:'control',instruction:s.ram.program[commandIndex],operation:'copy',arity:1};s.exact.cpu=idleExactCpu();
        },(_,after)=>after.cpu.instruction,()=>null,copyFocus('control')));
        steps.push(stage('대입할 값을 CPU로 전달','오른쪽 RAM 값을 그대로 CPU로 읽습니다. 사칙연산을 수행하지 않습니다.','memory','cpu','read',s=>{
            s.cpu.left=number(s.ram[sourceSlot]);s.cpu.result=s.cpu.left;s.exact.cpu.left=clone(s.exact.ram[sourceSlot]);s.exact.cpu.result=clone(s.exact.cpu.left);s.cpu.equation=`값 ${primary(s.cpu.left,s.exact.cpu.left)} 복사`;
        },(_,after)=>after.cpu.left,(_,after)=>after.exact.cpu.left,copyFocus('read')));
        steps.push(writeBack(null,statement,copyFocus('write')));
    }
    }
    const lastStatement=statements.at(-1),lastNode=compiled.plan.slice(lastStatement.planStart,lastStatement.planEnd).at(-1);
    const outputFocus={...focus('output',null,multi?lastStatement:null),nodeId:lastNode?.id??compiled.resultSlot,operandSlots:[compiled.resultSlot],resultSlot:compiled.resultSlot,activeRanges:[clone(compiled.resultRange)],reusedRanges:lastNode?[clone(compiled.resultRange)]:[]};
    if(observesRam){
        steps.push(stage('문장 실행 완료','모든 문장을 실행했습니다.',null,null,'finish',()=>{},()=>null,()=>null,outputFocus));
        steps.push(stage('실습기가 RAM 값을 확인','마지막 대입 결과를 RAM에서 확인합니다.','memory',null,'observe',s=>{
            s.output.value=number(s.ram[compiled.resultSlot]);s.exact.output=clone(s.exact.ram[compiled.resultSlot]);
        },()=>null,()=>null,outputFocus));
    }else{
        steps.push(stage('제어 부분이 출력 명령을 확인','계산기가 결과를 화면에 표시할 차례입니다.','memory','cpu','control',s=>{
            s.cpu={...cpu(),role:'control',instruction:s.ram.program.at(-1),operation:'output'};s.exact.cpu=idleExactCpu();
        },(_,after)=>after.cpu.instruction,()=>null,outputFocus));
        steps.push(stage('결과를 출력장치로 전달','최종 값을 보관한 RAM 자리에서 출력장치로 값을 전달합니다.','memory','output','output',s=>{
            s.output={on:true,value:number(s.ram[compiled.resultSlot])};s.exact.output=clone(s.exact.ram[compiled.resultSlot]);
        },(_,after)=>after.output.value,(_,after)=>after.exact.output,outputFocus));
    }
    if(steps.length>(multi?239:compiled.assignment?164:163))throw new Error('자유 수식의 학습 단계 범위를 넘었습니다.');
    const ram={a:null,b:null,c:null,intermediate:null,result:null,document:null,program:clone(program)},exactRam={a:null,b:null,c:null,intermediate:null,result:null};
    for(const slot of compiled.slots){ram[slot.id]=null;exactRam[slot.id]=null;}
    const state={power:true,input:{values:compiled.inputs.map(input=>input.value),next:0},ram,cpu:cpu(),output:{on:true,value:null},disk:{document:null},exact:{ram:exactRam,cpu:idleExactCpu(),output:null},fault:null,status:'ready'};
    state.input.origin=calculatorKeys?'calculator':'setup';
    if(observesRam)state.output.origin='observation';
    const definition={...info,expressionMode:true,expression:source,...(hasVariables?{variables:clone(compiled.variables)}:{}),...(compiled.assignment?{assignment:clone(compiled.assignment)}:{}),...(multi?{statements:clone(compiled.statements)}:{}),stageCount:compiled.stageCount,expressionTokens:clone(compiled.tokens),slots:clone(compiled.slots),plan:clone(compiled.plan),resultSlot:compiled.resultSlot,ramLabels,program,goal:multi?'초기값을 준비하고 문장마다 같은 RAM 칸을 다시 읽습니다.':compiled.assignment?'CPU에서 계산한 값을 같은 RAM 칸에 다시 저장합니다.':'수식의 값과 명령을 RAM에 준비하고 CPU에서 계산해 출력하는 과정을 봅니다.',orderReason:'괄호와 단항 부호, 연산 우선순위에 따라 계산하며 같은 우선순위는 왼쪽부터 계산합니다.',clock:'학습 단계',notice:'자유 수식을 개념 학습 단계로 나눈 모델이며 실제 CPU 마이크로 틱이나 운영체제 틱이 아닙니다.',steps:steps.map(({title,reason,from,to,operation,focus},index)=>({index:index+1,title,reason,from,to,operation,token:null,focus:clone(focus)}))};
    return {definition,state,steps,initialFocus:focus('idle')};
}

function lesson(example,flowValues,operations,grouping){
    const info=INTRO_EXAMPLES.find(item=>item.id===example);if(!info)throw new Error('알 수 없는 처음 배우기 예제입니다.');
    const priority=operation=>['multiply','divide'].includes(operation)?2:1;
    const order=example==='flow'&&(grouping==='right'||grouping==='none'&&priority(operations[1])>priority(operations[0]))?[1,0]:[0,1];
    const orderReason=grouping==='none'?(priority(operations[0])===priority(operations[1])?'우선순위가 같으므로 왼쪽부터 계산합니다.':'곱셈·나눗셈을 덧셈·뺄셈보다 먼저 계산합니다.'):grouping==='right'?'오른쪽 괄호 안을 먼저 계산합니다.':'왼쪽 괄호 안을 먼저 계산합니다.';
    let values,program,steps;
    if(example==='flow'||example==='cpu'){
        const [first,second]=example==='flow'?operations:['add','multiply'];values=example==='flow'?clone(flowValues):[2,4,3];
        if(example==='flow'&&order[0]===1){
            program=[`둘째 수 ${INTRO_OPERATIONS[second].symbol} 셋째 수 → 중간값`,`첫 수 ${INTRO_OPERATIONS[first].symbol} 중간값 → 결과`,'결과를 출력'];
            steps=[input('a'),input('b'),input('c'),...cycle(0,second,'b','c','intermediate',1),...cycle(1,first,'a','intermediate','result',0),control(2,'output',stageFocus('output',null,['result'],'result')),output('result')];
        }else{
            program=[`첫 수 ${INTRO_OPERATIONS[first].symbol} 둘째 수 → 중간값`,`중간값 ${INTRO_OPERATIONS[second].symbol} 셋째 수 → 결과`,'결과를 출력'];
            steps=[input('a'),input('b'),input('c'),...cycle(0,first,'a','b','intermediate'),...cycle(1,second,'intermediate','c','result'),control(2,'output',stageFocus('output',null,['result'],'result')),output('result')];
        }
    }else if(example==='memory'){
        values=[8,5];program=['첫 수 + 둘째 수 → 중간값','중간값을 결과 자리에 복사','결과를 출력'];
        const readIntermediate=stage('RAM의 중간값을 다시 읽기','앞선 계산의 중간값은 RAM에 남아 있으므로 다음 명령에서 다시 읽을 수 있습니다.','memory','cpu','read',s=>{
            s.cpu.left=number(s.ram.intermediate);s.cpu.result=s.cpu.left;s.cpu.role='control';s.exact.cpu.left=clone(s.exact.ram.intermediate);s.exact.cpu.result=clone(s.exact.cpu.left);
        },(_,after)=>after.cpu.left,(_,after)=>after.exact.cpu.left,stageFocus('read',null,['intermediate'],'result'));
        steps=[input('a'),input('b'),...cycle(0,'add','a','b','intermediate'),control(1,'copy',stageFocus('control',null,['intermediate'],'result')),readIntermediate,write('result',stageFocus('write',null,['intermediate'],'result')),control(2,'output',stageFocus('output',null,['result'],'result')),output('result'),powerOff()];
    }else{
        values=['나의 첫 문서','수정한 문서'];program=null;
        const edit=title=>stage(title,'입력한 문서는 우선 RAM에서 작업하며, 이것만으로 디스크의 저장 내용은 바뀌지 않습니다.','input','memory','edit',s=>{
            s.ram.document=s.input.values[s.input.next++];s.cpu={...idleCpu(),role:'control',instruction:'작업 문서 수정',operation:'edit'};s.exact.cpu=idleExactCpu();
        },(_,after)=>after.ram.document,()=>null,stageFocus('input',null,['document']));
        steps=[edit('RAM에서 문서 작성'),stage('문서를 디스크에 저장','저장을 실행해야 RAM의 현재 문서가 보조기억장치에 복사됩니다.','memory','storage','save',s=>{
            s.disk.document=s.ram.document;s.cpu={...idleCpu(),role:'control',instruction:'문서 저장',operation:'save'};s.exact.cpu=idleExactCpu();
        },(_,after)=>after.disk.document),edit('RAM의 문서를 다시 수정'),stage('저장된 문서는 그대로','RAM에서 문서를 수정했어도 다시 저장하지 않았으므로 디스크에는 이전 문서가 남아 있습니다.','storage','storage','observe',()=>{},(_,after)=>after.disk.document),powerOff(),stage('전원을 다시 켜기','RAM과 화면은 비어 있습니다. 디스크의 저장 내용은 전원이 꺼져도 유지됩니다.','power','memory','power-on',s=>{
            s.power=true;s.output={on:true,value:null};
        },()=> '전원 켜짐'),stage('저장한 문서를 RAM으로 불러오기','디스크에 남아 있는 문서를 RAM으로 읽어 다시 사용할 수 있게 합니다.','storage','memory','load',s=>{
            s.ram.document=s.disk.document;s.cpu={...idleCpu(),role:'control',instruction:'저장한 문서 불러오기',operation:'load'};s.exact.cpu=idleExactCpu();
        },(_,after)=>after.ram.document),output('document')];
    }
    if(steps.length>64)throw new Error('학습 단계가 너무 많습니다.');
    const state={power:true,input:{values:clone(values),next:0},ram:{a:null,b:null,c:null,intermediate:null,result:null,document:null,program:clone(program)},cpu:idleCpu(),output:{on:true,value:null},disk:{document:null},exact:{ram:{a:null,b:null,c:null,intermediate:null,result:null},cpu:idleExactCpu(),output:null},fault:null,status:'ready'};
    const expression=example==='flow'?introExpression(values,operations,grouping):null;
    const definition={...info,...(example==='flow'?{values:clone(values),operations:clone(operations),grouping,expression,order:clone(order),orderReason,goal:`입력값 ${values.join('·')}: RAM에 보관하고 ${expression} 순서로 CPU에서 계산해 출력합니다.`}:{}),clock:'학습 단계',notice:'개념을 나눈 학습 단계이며 실제 CPU 마이크로 틱이나 운영체제 틱이 아닙니다.',ramLabels:clone(labels),program:clone(program),steps:steps.map(({title,reason,from,to,operation,focus},index)=>({index:index+1,title,reason,from,to,operation,token:null,focus:clone(focus)}))};
    return {definition,state,steps};
}

const integer=(value,max,name)=>{if(!Number.isSafeInteger(value)||value<0||value>max)throw new Error(`${name} 범위가 올바르지 않습니다.`);return value;};
const flowValues=value=>{
    if(!Array.isArray(value)||value.length!==3)throw new Error('전체 흐름의 입력은 정수 3개입니다.');
    const result=[];
    for(let index=0;index<3;index++){
        if(!Object.hasOwn(value,index)||!Number.isSafeInteger(value[index])||value[index]<INTRO_VALUE_MIN||value[index]>INTRO_VALUE_MAX)throw new Error(`입력값은 ${INTRO_VALUE_MIN}부터 ${INTRO_VALUE_MAX}까지의 정수입니다.`);
        result.push(value[index]===0?0:value[index]);
    }
    return result;
};
const flowOperations=value=>{
    if(!Array.isArray(value)||value.length!==2)throw new Error('전체 흐름의 연산은 두 개를 선택하세요.');
    const result=[];
    for(let index=0;index<2;index++){
        if(!Object.hasOwn(value,index)||typeof value[index]!=='string'||!Object.hasOwn(INTRO_OPERATIONS,value[index]))throw new Error('지원하는 더하기·빼기·곱하기·나누기를 선택하세요.');
        result.push(value[index]);
    }
    return result;
};
const flowGrouping=value=>{if(!['left','right','none'].includes(value))throw new Error('괄호 없음·왼쪽 괄호·오른쪽 괄호 중에서 선택하세요.');return value;};
export function introExpression(values,operations=defaultOperations,grouping='left'){
    const [a,b,c]=flowValues(values),[first,second]=flowOperations(operations),position=flowGrouping(grouping),operand=value=>value<0?`(${value})`:String(value);
    if(position==='none')return `${a} ${INTRO_OPERATIONS[first].symbol} ${operand(b)} ${INTRO_OPERATIONS[second].symbol} ${operand(c)}`;
    return position==='right'?`${a} ${INTRO_OPERATIONS[first].symbol} (${b} ${INTRO_OPERATIONS[second].symbol} ${operand(c)})`:`(${a} ${INTRO_OPERATIONS[first].symbol} ${operand(b)}) ${INTRO_OPERATIONS[second].symbol} ${operand(c)}`;
}
const options=value=>{
    if(!value||typeof value!=='object'||Array.isArray(value)||Object.keys(value).some(key=>!['example','cursor','values','operations','grouping','expression','variables'].includes(key)))throw new Error('처음 배우기 저장 형식이 올바르지 않습니다.');
    return value;
};

export class IntroSession {
    #example;#definition;#states;#steps;#cursor;
    constructor(value={}){
        const settings=options(value),{example='flow',cursor=0}=settings,provided=Object.hasOwn(settings,'values'),hasOperations=Object.hasOwn(settings,'operations'),hasGrouping=Object.hasOwn(settings,'grouping'),hasExpression=Object.hasOwn(settings,'expression'),hasVariables=Object.hasOwn(settings,'variables');
        if((provided||hasOperations||hasGrouping||hasExpression||hasVariables)&&example!=='flow')throw new Error('입력값·연산·괄호·자유 수식·변수 설정은 전체 흐름 예제에서만 사용할 수 있습니다.');
        if(hasVariables&&!hasExpression)throw new Error('변수 설정은 자유 수식과 함께 입력하세요.');
        if(hasExpression&&(provided||hasOperations||hasGrouping))throw new Error('자유 수식과 세 수·연산·괄호 설정을 함께 저장할 수 없습니다.');
        const model=hasExpression?expressionLesson(settings.expression,settings.variables,hasVariables):lesson(example,example==='flow'?flowValues(provided?settings.values:defaultValues):undefined,example==='flow'?flowOperations(hasOperations?settings.operations:defaultOperations):undefined,example==='flow'?flowGrouping(hasGrouping?settings.grouping:'left'):undefined);
        if(hasExpression&&Object.values(INTRO_SUM_PROGRAMS).some(source=>source.replace(/\s+/g,'')===settings.expression.replace(/\s+/g,'')))model.definition.watchVariable='sum';
        this.#example=example;this.#definition=model.definition;this.#states=[clone(model.state)];this.#steps=[];
        if(model.preparedStates){this.#states=model.preparedStates;this.#steps=model.preparedSteps;this.#cursor=integer(cursor,this.#states.length-1,'학습 단계');return;}
        const initial=clone(model.state);
        this.#steps.push({index:0,title:'학습할 준비',reason:model.definition.goal,from:null,to:null,operation:'observe',token:null,exact:null,focus:clone(model.initialFocus??stageFocus()),before:clone(initial),after:clone(initial)});
        for(let index=0;index<model.steps.length;index++){
            const action=model.steps[index],before=clone(model.state);action.apply(model.state);
            const failed=model.state.status==='fault';model.state.status=failed?'fault':index===model.steps.length-1?'complete':'running';
            const after=clone(model.state);this.#states.push(after);
            this.#steps.push({index:index+1,title:action.title,reason:failed?after.fault.message:action.reason,from:action.from,to:action.to,operation:action.operation,token:failed?null:clone(action.token(before,after)),exact:failed?null:clone(action.exact(before,after)),focus:clone(action.focus),before,after:clone(after)});
            if(failed)break;
        }
        this.#definition.steps=this.#definition.steps.slice(0,this.#states.length-1);this.#cursor=integer(cursor,this.#states.length-1,'학습 단계');
    }
    view(){return clone({example:this.#example,definition:this.#definition,cursor:this.#cursor,end:this.#states.length-1,state:this.#states[this.#cursor],step:this.#steps[this.#cursor]});}
    step(count=1){integer(count,this.#definition.extendedMode?2048:256,'진행 횟수');this.#cursor=Math.min(this.#states.length-1,this.#cursor+count);return this.view();}
    previous(){return this.goto(Math.max(0,this.#cursor-1));}
    goto(cursor){this.#cursor=integer(cursor,this.#states.length-1,'학습 단계');return this.view();}
    export(){return this.#definition.expressionMode?{example:this.#example,expression:this.#definition.expression,...(Object.hasOwn(this.#definition,'variables')?{variables:clone(this.#definition.variables)}:{}),cursor:this.#cursor}:{example:this.#example,cursor:this.#cursor,...(this.#example==='flow'?{values:clone(this.#definition.values),operations:clone(this.#definition.operations),grouping:this.#definition.grouping}:{})};}
    static load(value){options(value);if(typeof value.example!=='string'||!Object.hasOwn(value,'cursor'))throw new Error('처음 배우기 저장 형식이 올바르지 않습니다.');return new IntroSession(value);}
}
