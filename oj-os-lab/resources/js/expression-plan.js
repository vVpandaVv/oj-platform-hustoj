import {compileStructured,parseStructured,isStructuredSource} from './structured-plan.js?v=1.1.0-rc.2';
import {compileProcedural,parseProcedural,isProceduralSource} from './procedural-plan.js?v=1.1.0-rc.2';
export const EXPRESSION_LIMITS=Object.freeze({sourceLength:256,operations:32,depth:16,statements:16,literal:999999,decimalPlaces:6,variables:16,variableLength:16,safeInteger:Number.MAX_SAFE_INTEGER});
export const EXPRESSION_OPERATIONS=Object.freeze({
    add:Object.freeze({label:'더하기',symbol:'+',arity:2}),subtract:Object.freeze({label:'빼기',symbol:'−',arity:2}),
    multiply:Object.freeze({label:'곱하기',symbol:'×',arity:2}),divide:Object.freeze({label:'나누기',symbol:'÷',arity:2}),
    negate:Object.freeze({label:'부호 바꾸기',symbol:'−',arity:1}),positive:Object.freeze({label:'값 유지 (+)',symbol:'+',arity:1}),
});
const cap=BigInt(EXPRESSION_LIMITS.safeInteger),copy=value=>structuredClone(value);
export class ExpressionFault extends Error {
    constructor(code,message){super(message);this.name='ExpressionFault';this.code=code;}
}
const rangeFault=()=>new ExpressionFault('NUMBER_RANGE','정확하게 계산할 수 있는 정수 범위를 넘어 계산을 멈췄습니다.');
const bounded=value=>{if(value>cap||value< -cap)throw rangeFault();return value;};
function ratio(numerator,denominator=1n){
    bounded(numerator);bounded(denominator);if(denominator===0n)throw new ExpressionFault('DIVISION_BY_ZERO','0으로 나눌 수 없어 계산을 멈췄습니다.');
    if(numerator===0n)return {numerator:0,denominator:1};
    if(denominator<0n){numerator=-numerator;denominator=-denominator;}
    let a=numerator<0n?-numerator:numerator,b=denominator;while(b){const rest=a%b;a=b;b=rest;}
    return {numerator:Number(numerator/a),denominator:Number(denominator/a)};
}
function operand(value){
    if(!value||!Number.isSafeInteger(value.numerator)||!Number.isSafeInteger(value.denominator)||value.denominator<=0)throw rangeFault();
    return [BigInt(value.numerator),BigInt(value.denominator)];
}
/** Every intermediate product and sum must fit before reduction, matching the server gate. */
export function expressionArithmetic(operation,operands){
    const spec=EXPRESSION_OPERATIONS[operation];if(!spec||!Array.isArray(operands)||operands.length!==spec.arity)throw new Error('수식의 연산과 피연산자 수가 맞지 않습니다.');
    const [a,b]=operand(operands[0]);
    if(operation==='positive')return ratio(a,b);
    if(operation==='negate')return ratio(-a,b);
    const [c,d]=operand(operands[1]);
    if(operation==='divide'&&c===0n)throw new ExpressionFault('DIVISION_BY_ZERO','0으로 나눌 수 없어 계산을 멈췄습니다.');
    if(operation==='multiply')return ratio(bounded(a*c),bounded(b*d));
    if(operation==='divide')return ratio(bounded(a*d),bounded(b*c));
    const left=bounded(a*d),right=bounded(c*b),numerator=bounded(operation==='add'?left+right:left-right),denominator=bounded(b*d);
    return ratio(numerator,denominator);
}

const syntax=(message,position=0)=>new Error(`${position+1}번째 글자: ${message}`);
export function initialRamDescription(input,slot){
    if(slot.header)return `RAM[${slot.address}]에 ${slot.list}의 원소 수 ${input.value} 기록`;
    const source=slot.variable?`초기값 ${slot.variable}=${input.value}`:slot.list?`초기값 ${slot.list}[${slot.index}]=${input.value}`:`식에 적힌 수 ${input.value}`;
    return `RAM[${slot.address}]에 ${source} 준비`;
}
const binary={'+':'add','-':'subtract','−':'subtract','*':'multiply','×':'multiply','/':'divide','÷':'divide'};
const forbiddenVariables=new Set(['__proto__','prototype','constructor']);
const variableName=name=>/^[A-Za-z_][A-Za-z0-9_]{0,15}$/.test(name)&&!forbiddenVariables.has(name);
/** Normalize JSON-safe bindings without reading getters or accepting class instances. */
export function expressionVariables(value){
    const prototype=value&&typeof value==='object'?Object.getPrototypeOf(value):undefined;
    const constructor=prototype&&Object.getOwnPropertyDescriptor(prototype,'constructor');
    const plain=prototype===null||prototype&&Object.getPrototypeOf(prototype)===null&&constructor&&typeof constructor.value==='function'&&Function.prototype.toString.call(constructor.value)===Function.prototype.toString.call(Object);
    if(!value||typeof value!=='object'||Array.isArray(value)||!plain)throw new Error('변수는 이름과 숫자 값을 가진 객체로 입력하세요.');
    const keys=Reflect.ownKeys(value);if(keys.length>EXPRESSION_LIMITS.variables)throw new Error('변수는 최대 16개까지 설정할 수 있습니다.');
    const normalized={};let reserved=0;
    for(const name of keys){
        if(typeof name!=='string'||!variableName(name))throw new Error('변수 이름은 영문자·밑줄로 시작하는 16자 이내의 영문자·숫자·밑줄을 사용하세요. 예약된 이름은 사용할 수 없습니다.');
        const descriptor=Object.getOwnPropertyDescriptor(value,name),number=descriptor?.value;
        if(!descriptor?.enumerable||!Object.hasOwn(descriptor,'value'))throw new Error('변수는 직접 설정한 값만 사용할 수 있습니다.');
        const numeric=number=>{if(typeof number!=='number'||!Number.isFinite(number)||Math.abs(number)>EXPRESSION_LIMITS.literal)throw new Error(`변수 ${name}의 값은 -999999부터 999999까지의 유한한 숫자여야 합니다.`);if(!/^-?\d+(?:\.\d{1,6})?$/.test(String(number)))throw new Error(`변수 ${name}의 값은 소수 6자리 이내로 입력하세요.`);return Object.is(number,-0)?0:number;};
        if(Array.isArray(number)){
            if(number.length>16||Reflect.ownKeys(number).some(key=>key!=='length'&&(!/^(0|[1-9][0-9]*)$/.test(String(key))||Number(key)>=number.length))||!Array.from({length:number.length},(_,index)=>Object.hasOwn(number,index)).every(Boolean))throw new Error('리스트는 빈칸 없이 숫자를 최대 16개까지 설정하세요.');
            normalized[name]=Array.from({length:number.length},(_,index)=>{const item=Object.getOwnPropertyDescriptor(number,index);if(!item||!Object.hasOwn(item,'value'))throw new Error('리스트는 직접 설정한 숫자만 사용할 수 있습니다.');return numeric(item.value);});reserved+=17;
        }else{normalized[name]=numeric(number);reserved++;}
        if(reserved>64)throw new Error('초기 변수와 리스트의 예약 RAM은 최대 64칸입니다.');
    }
    return normalized;
}
function literal(text,start){
    const [whole='',fraction='']=text.split('.');if(fraction.length>EXPRESSION_LIMITS.decimalPlaces)throw syntax('소수는 최대 6자리까지 입력하세요.',start);
    const denominator=10n**BigInt(fraction.length),numerator=BigInt((whole||'0')+fraction);
    if(numerator>BigInt(EXPRESSION_LIMITS.literal)*denominator)throw syntax('숫자는 0부터 999999까지 입력하세요.',start);
    const exact=ratio(numerator,denominator);return {value:exact.numerator/exact.denominator,exact};
}
function binding(value){
    const negative=value<0,parsed=literal(String(Math.abs(value)),0);
    return {value,exact:negative?ratio(-BigInt(parsed.exact.numerator),BigInt(parsed.exact.denominator)):parsed.exact};
}
function lex(source,variables){
    const tokens=[];let index=0;
    while(index<source.length){
        const char=source[index];if(/[ \t\r\n\f\v]/.test(char)){index++;continue;}
        if(/[0-9.]/.test(char)){
            const start=index;while(/[0-9]/.test(source[index]??''))index++;
            if(source[index]==='.'){
                index++;const decimalStart=index;while(/[0-9]/.test(source[index]??''))index++;
                if(index===decimalStart)throw syntax('소수점 뒤에 숫자가 필요합니다.',index);
            }
            const text=source.slice(start,index);if(!/[0-9]/.test(text))throw syntax('숫자가 필요합니다.',start);
            tokens.push({start,end:index,text,kind:'number',...literal(text,start)});continue;
        }
        if(/[A-Za-z_]/.test(char)){
            const start=index++;while(/[A-Za-z0-9_]/.test(source[index]??''))index++;
            const text=source.slice(start,index);if(!variableName(text))throw syntax('사용할 수 없는 변수 이름입니다. 변수 이름은 최대 16자입니다.',start);
            if(!Object.hasOwn(variables,text))throw syntax(`변수 ${text}의 값을 먼저 설정하세요.`,start);
            tokens.push({start,end:index,text,kind:'identifier',...binding(variables[text])});continue;
        }
        if(char==='='){tokens.push({start:index,end:index+1,text:char,kind:'assignment'});index++;continue;}
        if(Object.hasOwn(binary,char)){tokens.push({start:index,end:index+1,text:char,kind:'operator'});index++;continue;}
        if(char==='('||char===')'){tokens.push({start:index,end:index+1,text:char,kind:'parenthesis'});index++;continue;}
        throw syntax('숫자·변수와 사칙연산, 괄호만 사용할 수 있습니다.',index);
    }
    return tokens;
}

/** Recursive descent; only a unary sign or an opening parenthesis increases depth. */
function parseSingleExpression(source,variables={}){
    if(typeof source!=='string')throw new Error('계산할 수식을 문자열로 입력하세요.');
    if(source.length>EXPRESSION_LIMITS.sourceLength)throw new Error('수식은 최대 256자입니다.');
    const bindings=expressionVariables(variables),tokens=lex(source,bindings);if(!tokens.length)throw new Error('계산할 수식을 입력하세요.');
    let cursor=0,operationCount=0;
    const assignments=tokens.filter(token=>token.kind==='assignment');let target=null,assignmentToken=null;
    if(assignments.length){
        if(assignments.length!==1||tokens[0].kind!=='identifier'||tokens[1]!==assignments[0])throw syntax('대입은 수식 전체에서 변수 = 오른쪽 식 형태로 한 번만 사용할 수 있습니다.',assignments[0].start);
        const token=tokens[0];target={type:'variable',name:token.text,value:token.value,exact:copy(token.exact),start:token.start,end:token.end};assignmentToken=assignments[0];cursor=2;
    }
    const peek=()=>tokens[cursor],take=()=>tokens[cursor++];
    const operation=token=>{if(++operationCount>EXPRESSION_LIMITS.operations)throw syntax('연산은 단항 부호를 포함해 최대 32개입니다.',token.start);};
    const deeper=token=>depth=>{if(depth>=EXPRESSION_LIMITS.depth)throw syntax('괄호와 단항 부호의 중첩은 최대 16단계입니다.',token.start);return depth+1;};
    function unary(depth){
        const token=peek();if(!token)throw syntax('숫자·변수나 괄호가 필요합니다.',source.length);
        if(['+','-','−'].includes(token.text)){
            take();operation(token);const child=unary(deeper(token)(depth));return {type:'unary',operation:token.text==='+'?'positive':'negate',operand:child,start:token.start,end:child.end,operatorStart:token.start,operatorEnd:token.end};
        }
        if(token.text==='('){
            take();const child=add(deeper(token)(depth)),close=take();if(close?.text!==')')throw syntax('닫는 괄호가 필요합니다.',close?.start??source.length);
            return {type:'group',expression:child,start:token.start,end:close.end};
        }
        if(!['number','identifier'].includes(token.kind))throw syntax('숫자·변수나 여는 괄호가 필요합니다.',token.start);
        take();return {type:token.kind==='identifier'?'variable':'literal',...(token.kind==='identifier'?{name:token.text}:{}),value:token.value,exact:copy(token.exact),start:token.start,end:token.end};
    }
    function product(depth){
        let node=unary(depth);
        while(peek()&&['multiply','divide'].includes(binary[peek().text])){
            const token=take();operation(token);const right=unary(depth);node={type:'binary',operation:binary[token.text],left:node,right,start:node.start,end:right.end,operatorStart:token.start,operatorEnd:token.end};
        }
        return node;
    }
    function add(depth){
        let node=product(depth);
        while(peek()&&['add','subtract'].includes(binary[peek().text])){
            const token=take();operation(token);const right=product(depth);node={type:'binary',operation:binary[token.text],left:node,right,start:node.start,end:right.end,operatorStart:token.start,operatorEnd:token.end};
        }
        return node;
    }
    const expression=add(0);if(cursor!==tokens.length)throw syntax('숫자나 괄호 사이에 연산자를 명시하세요.',peek().start);
    const ast=target?{type:'assignment',target,expression,start:target.start,end:expression.end,operatorStart:assignmentToken.start,operatorEnd:assignmentToken.end}:expression;
    return {source,variables:bindings,tokens:tokens.map(({start,end,text,kind})=>({start,end,text,kind})),ast,operationCount};
}

function statementRanges(source){
    const ranges=[];let start=0,depth=0;
    const append=end=>{let left=start,right=end;while(left<right&&/[ \t\r\n\f\v]/.test(source[left]))left++;while(right>left&&/[ \t\r\n\f\v]/.test(source[right-1]))right--;if(left===right)throw syntax('빈 문장은 사용할 수 없습니다.',start);ranges.push([left,right]);};
    for(let index=0;index<source.length;index++){
        const char=source[index];if(char==='(')depth++;else if(char===')')depth--;
        if(char===';'){
            if(depth!==0)throw syntax('세미콜론은 괄호 밖에서 문장을 나눌 때만 사용하세요.',index);
            append(index);start=index+1;
        }else if((char==='\n'||char==='\r')&&depth===0&&/^[ \t\r\n\f\v]*[A-Za-z_][A-Za-z0-9_]*[ \t\r\n\f\v]*=/.test(source.slice(index+1))){
            if(/[^ \t\r\n\f\v]/.test(source.slice(start,index)))append(index);start=index+1;
        }
    }
    if(/[^ \t\r\n\f\v]/.test(source.slice(start)))append(source.length);
    if(ranges.length>EXPRESSION_LIMITS.statements)throw new Error('문장은 최대 16개까지 실행할 수 있습니다.');
    return ranges;
}
function offsetParsed(parsed,offset){
    const shift=node=>{
        node.start+=offset;node.end+=offset;if(Object.hasOwn(node,'operatorStart')){node.operatorStart+=offset;node.operatorEnd+=offset;}
        if(node.type==='assignment'){shift(node.target);shift(node.expression);}else if(node.type==='group')shift(node.expression);else if(node.type==='unary')shift(node.operand);else if(node.type==='binary'){shift(node.left);shift(node.right);}
    };
    shift(parsed.ast);for(const token of parsed.tokens){token.start+=offset;token.end+=offset;}return parsed;
}
/** Newline continuations stay valid; a following assignment starts a new top-level statement. */
export function parseExpression(source,variables={}){
    if(typeof source!=='string')throw new Error('계산할 수식을 문자열로 입력하세요.');
    if(source.length>EXPRESSION_LIMITS.sourceLength)throw new Error('수식은 최대 256자입니다.');
    const normalized=expressionVariables(variables);if(isProceduralSource(source))return parseProcedural(source,normalized);if(isStructuredSource(source,normalized))return parseStructured(source,normalized);
    const ranges=statementRanges(source);if(!ranges.length)return parseSingleExpression(source,variables);
    if(ranges.length===1&&ranges[0][0]===0&&ranges[0][1]===source.length)return parseSingleExpression(source,variables);
    const parts=ranges.map(([start,end])=>{
        try{return offsetParsed(parseSingleExpression(source.slice(start,end),variables),start);}
        catch(error){const position=/^(\d+)번째 글자: (.*)$/.exec(error.message);if(position)throw syntax(position[2],start+Number(position[1])-1);throw error;}
    });
    if(parts.length===1)return {...parts[0],source};
    if(parts.some(part=>part.ast.type!=='assignment'))throw new Error('여러 문장을 실행할 때는 각 문장을 변수 = 오른쪽 식으로 작성하세요.');
    const operationCount=parts.reduce((count,part)=>count+part.operationCount,0);if(operationCount>EXPRESSION_LIMITS.operations)throw new Error('전체 문장의 연산은 단항 부호를 포함해 최대 32개입니다.');
    return {source,variables:parts[0].variables,tokens:parts.flatMap(part=>part.tokens),ast:{type:'program',statements:parts.map(part=>part.ast),start:parts[0].ast.start,end:parts.at(-1).ast.end},operationCount};
}

/** A bounded postorder plan, with no precomputed arithmetic results. */
function compileParsedExpression(parsed){
    const slots=[],inputs=[],plan=[],variableInputs=new Map();let assignment=null;
    function visit(node,outerRange){
        if(node.type==='group')return visit(node.expression,outerRange??[node.start,node.end]);
        const range=outerRange??[node.start,node.end];
        if(node.type==='literal'||node.type==='variable'){
            const occurrence=[node.start,node.end];
            if(node.type==='variable'&&variableInputs.has(node.name)){
                const input=variableInputs.get(node.name);input.ranges.push(occurrence);return {id:input.id,range};
            }
            const id=`v${inputs.length}`,label=node.type==='variable'?`변수 ${node.name}`:`상수 ${node.value}`;
            slots.push({id,label,kind:'input',range:occurrence,...(node.type==='variable'?{variable:node.name}:{})});
            const input={id,value:node.value,exact:copy(node.exact),range:occurrence,...(node.type==='variable'?{name:node.name,ranges:[copy(occurrence)]}:{})};inputs.push(input);
            if(node.type==='variable')variableInputs.set(node.name,input);
            return {id,range};
        }
        const children=node.type==='unary'?[visit(node.operand)]:[visit(node.left),visit(node.right)],index=plan.length,id=`n${index}`,final=index===parsed.operationCount-1,resultSlot=final?(assignment?.targetSlot??'result'):`t${index+1}`;
        if(!assignment||!final)slots.push({id:resultSlot,label:final?'결과':`중간값 ${index+1}`,kind:final?'result':'intermediate',range:copy(range)});
        plan.push({id,operation:node.operation,arity:children.length,operandSlots:children.map(child=>child.id),resultSlot,start:range[0],end:range[1],operatorStart:node.operatorStart,operatorEnd:node.operatorEnd,operandRanges:children.map(child=>copy(child.range))});
        return {id:resultSlot,range};
    }
    if(parsed.ast.type==='assignment'){
        const target=visit(parsed.ast.target);assignment={variable:parsed.ast.target.name,targetSlot:target.id,targetRange:[parsed.ast.target.start,parsed.ast.target.end],operatorRange:[parsed.ast.operatorStart,parsed.ast.operatorEnd],rhsRange:[parsed.ast.expression.start,parsed.ast.expression.end]};
    }
    const result=visit(assignment?parsed.ast.expression:parsed.ast);
    const addresses=new Map([...inputs.map((input,index)=>[input.id,index]),...slots.filter(slot=>slot.kind!=='input').map((slot,index)=>[slot.id,inputs.length+index])]);
    for(const slot of slots)slot.address=addresses.get(slot.id);
    const stageCount=inputs.length+plan.length*4+(assignment&&!plan.length?3:0)+2;
    return {source:parsed.source,variables:parsed.variables,tokens:parsed.tokens,slots,inputs,plan,resultSlot:assignment?.targetSlot??result.id,resultRange:copy(assignment?.targetRange??result.range),stageCount,...(assignment?{assignment,rhsSlot:result.id}:{})};
}
export function compileExpression(source,variables={}){
    const normalized=expressionVariables(variables);if(isProceduralSource(source))return compileProcedural(source,normalized);if(isStructuredSource(source,normalized))return compileStructured(source,normalized);
    const parsed=parseExpression(source,normalized);if(parsed.ast.type!=='program')return compileParsedExpression(parsed);
    const count=node=>node.type==='binary'?1+count(node.left)+count(node.right):node.type==='unary'?1+count(node.operand):node.type==='group'?count(node.expression):0;
    const parts=parsed.ast.statements.map(ast=>compileParsedExpression({...parsed,ast,operationCount:count(ast.expression)}));
    const inputs=[],slots=[],plan=[],statements=[],variableInputs=new Map(),remaps=parts.map(()=>new Map());
    for(const [index,part] of parts.entries())for(const input of part.inputs.filter(input=>input.name)){
        let global=variableInputs.get(input.name);
        if(!global){global={...copy(input),id:`v${inputs.length}`};inputs.push(global);variableInputs.set(input.name,global);slots.push({id:global.id,label:`변수 ${input.name}`,kind:'input',variable:input.name,range:copy(input.range)});}
        else global.ranges.push(...copy(input.ranges));
        remaps[index].set(input.id,global.id);
    }
    for(const [index,part] of parts.entries())for(const input of part.inputs.filter(input=>!input.name)){
        const id=`v${inputs.length}`;inputs.push({...copy(input),id});slots.push({id,label:`상수 ${input.value}`,kind:'input',range:copy(input.range)});remaps[index].set(input.id,id);
    }
    let intermediate=0;
    for(const [index,part] of parts.entries()){
        const remap=remaps[index],planStart=plan.length;
        for(const slot of part.slots.filter(slot=>slot.kind!=='input')){const id=`t${++intermediate}`;remap.set(slot.id,id);slots.push({...copy(slot),id,label:`중간값 ${intermediate}`});}
        for(const node of part.plan)plan.push({...copy(node),id:`n${plan.length}`,operandSlots:node.operandSlots.map(id=>remap.get(id)),resultSlot:remap.get(node.resultSlot),statementIndex:index});
        statements.push({index,range:[parsed.ast.statements[index].start,parsed.ast.statements[index].end],assignment:{...copy(part.assignment),targetSlot:remap.get(part.assignment.targetSlot)},planStart,planEnd:plan.length,rhsSlot:remap.get(part.rhsSlot),stageCount:part.stageCount-part.inputs.length-2});
    }
    for(const [address,slot] of slots.entries())slot.address=address;
    const last=statements.at(-1),stageCount=inputs.length+statements.reduce((total,statement)=>total+statement.stageCount,0)+2;
    return {source:parsed.source,variables:parsed.variables,tokens:parsed.tokens,slots,inputs,plan,statements,resultSlot:last.assignment.targetSlot,resultRange:copy(last.assignment.targetRange),stageCount};
}
