import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import {compileExpression,parseExpression,expressionVariables,expressionArithmetic,EXPRESSION_LIMITS} from '../resources/js/expression-plan.js';

const exact=(numerator,denominator=1)=>({numerator,denominator});

test('the parser preserves original tokens and compiles nested parentheses and unary signs in postorder',()=>{
    const source=' 2 + (3 × -4) ',compiled=compileExpression(source);
    assert.equal(compiled.source,source);assert.deepEqual(compiled.inputs.map(input=>input.value),[2,3,4]);
    assert.deepEqual(compiled.plan.map(node=>node.operation),['negate','multiply','add']);
    assert.deepEqual(compiled.plan.map(node=>node.operandSlots),[['v2'],['v1','t1'],['v0','t2']]);
    assert.deepEqual(compiled.plan.map(node=>node.resultSlot),['t1','t2','result']);assert.equal(compiled.resultSlot,'result');
    assert.equal(source.slice(compiled.plan[1].start,compiled.plan[1].end),'(3 × -4)');
    for(const token of compiled.tokens){assert.equal(source.slice(token.start,token.end),token.text);assert.ok(['number','operator','parenthesis'].includes(token.kind));}
    for(const node of compiled.plan)assert.ok(['+','-','×'].includes(source.slice(node.operatorStart,node.operatorEnd)));
    assert.equal(parseExpression(source).operationCount,3);
});

test('multiplication precedence and equal-precedence left associativity are structural, without evaluation',()=>{
    assert.deepEqual(compileExpression('1 + 2 * 3').plan.map(node=>node.operation),['multiply','add']);
    const division=compileExpression('8 / 4 * 2');assert.deepEqual(division.plan.map(node=>node.operandSlots),[['v0','v1'],['t1','v2']]);
    assert.deepEqual(compileExpression('8 − 4 + 2').plan.map(node=>node.operation),['subtract','add']);
    assert.deepEqual(compileExpression('1 - (2 - 3)').plan.map(node=>node.operandSlots),[['v1','v2'],['v0','t1']]);
    assert.deepEqual(compileExpression('1 / (1 / 3)').plan.map(node=>node.operandSlots),[['v1','v2'],['v0','t1']]);
});

test('literal decimals are exact, bounded, and distinct from unary sign operations',()=>{
    for(const [source,expected] of [['.5',exact(1,2)],['0000.250000',exact(1,4)],['999999.000000',exact(999999)],['999998.999999',exact(999998999999,1000000)]]){
        const compiled=compileExpression(source);assert.deepEqual(compiled.inputs[0].exact,expected);assert.equal(compiled.plan.length,0);assert.equal(compiled.resultSlot,'v0');
    }
    const signed=compileExpression('−.5 + +2');assert.deepEqual(signed.inputs.map(input=>input.value),[0.5,2]);assert.deepEqual(signed.plan.map(node=>node.operation),['negate','positive','add']);
    assert.equal(compileExpression('1\t+\r\n2').plan.length,1);
});

test('unsupported numeric forms, implicit multiplication, and executable syntax are rejected',()=>{
    for(const source of ['', ' ','.','5.','1.0000001','999999.1','1000000','1e3','0x10','2(3)','(2)(3)','(2)3','1 2','1..2','1+','()','(1','1)','2**3','2//3','abs(1)','1;2','globalThis.changed=1','1'+String.fromCharCode(160)+'+2'])assert.throws(()=>compileExpression(source),source);
    for(const source of [null,undefined,1,{},new String('1')])assert.throws(()=>parseExpression(source));
});

test('source, operation, and accumulated unary/parenthesis depth limits accept exactly their boundaries',()=>{
    assert.equal(compileExpression('1'.padEnd(EXPRESSION_LIMITS.sourceLength,' ')).inputs[0].value,1);assert.throws(()=>compileExpression('1'.padEnd(EXPRESSION_LIMITS.sourceLength+1,' ')));
    const chain=Array(33).fill('1').join('+');assert.equal(compileExpression(chain).plan.length,32);assert.throws(()=>compileExpression(Array(34).fill('1').join('+')));
    assert.equal(compileExpression('('.repeat(16)+'1'+')'.repeat(16)).plan.length,0);assert.throws(()=>compileExpression('('.repeat(17)+'1'+')'.repeat(17)));
    assert.equal(compileExpression('+'.repeat(16)+'1').plan.length,16);assert.throws(()=>compileExpression('+'.repeat(17)+'1'));
    assert.equal(compileExpression('('.repeat(8)+'-'.repeat(8)+'1'+')'.repeat(8)).plan.length,8);assert.throws(()=>compileExpression('('.repeat(8)+'-'.repeat(9)+'1'+')'.repeat(8)));
});

test('exact arithmetic reduces fractions, handles unary identity and signs, and tests zero before reciprocal products',()=>{
    assert.deepEqual(expressionArithmetic('add',[exact(1,10),exact(2,10)]),exact(3,10));
    assert.deepEqual(expressionArithmetic('subtract',[exact(1,3),exact(1)]),exact(-2,3));
    assert.deepEqual(expressionArithmetic('multiply',[exact(1,3),exact(3)]),exact(1));
    assert.deepEqual(expressionArithmetic('divide',[exact(1),exact(-3)]),exact(-1,3));
    assert.deepEqual(expressionArithmetic('negate',[exact(-1,3)]),exact(1,3));assert.deepEqual(expressionArithmetic('positive',[exact(-1,3)]),exact(-1,3));
    assert.deepEqual(expressionArithmetic('negate',[exact(0)]),exact(0));
    assert.throws(()=>expressionArithmetic('divide',[exact(Number.MAX_SAFE_INTEGER),exact(0)]),{code:'DIVISION_BY_ZERO'});
});

test('every intermediate product and sum is range checked before gcd cancellation',()=>{
    const maximum=EXPRESSION_LIMITS.safeInteger;assert.equal(maximum,9007199254740991);
    assert.deepEqual(expressionArithmetic('add',[exact(maximum-1),exact(1)]),exact(maximum));
    assert.throws(()=>expressionArithmetic('add',[exact(maximum),exact(1)]),{code:'NUMBER_RANGE'});
    assert.throws(()=>expressionArithmetic('subtract',[exact(-maximum),exact(1)]),{code:'NUMBER_RANGE'});
    assert.throws(()=>expressionArithmetic('multiply',[exact(maximum),exact(2)]),{code:'NUMBER_RANGE'});
    assert.throws(()=>expressionArithmetic('divide',[exact(1,maximum),exact(2)]),{code:'NUMBER_RANGE'});
    assert.throws(()=>expressionArithmetic('multiply',[exact(maximum,2),exact(2,maximum)]),{code:'NUMBER_RANGE'});
    assert.throws(()=>expressionArithmetic('add',[exact(maximum,2),exact(maximum,2)]),{code:'NUMBER_RANGE'});
});

test('identifiers are case sensitive and repeated variables share one input while retaining each source range',()=>{
    const source='(a+b)*(a+c)',compiled=compileExpression(source,{a:2,b:4,c:6,unused:999});
    assert.deepEqual(compiled.inputs.map(input=>[input.name,input.value]),[['a',2],['b',4],['c',6]]);
    assert.deepEqual(compiled.plan.map(node=>node.operandSlots),[['v0','v1'],['v0','v2'],['t1','t2']]);
    assert.deepEqual(compiled.inputs[0].ranges,[[1,2],[7,8]]);assert.deepEqual(compiled.plan[0].operandRanges,[[1,2],[3,4]]);assert.deepEqual(compiled.plan[1].operandRanges,[[7,8],[9,10]]);
    assert.deepEqual(compiled.slots.map(slot=>[slot.id,slot.address]),[['v0',0],['v1',1],['t1',3],['v2',2],['t2',4],['result',5]]);
    assert.deepEqual(compiled.slots.filter(slot=>slot.variable).map(slot=>[slot.label,slot.variable]),[['변수 a','a'],['변수 b','b'],['변수 c','c']]);
    assert.equal(compiled.slots.some(slot=>slot.variable==='unused'),false);assert.equal(compiled.variables.unused,999);
    const repeated=compileExpression('a+a',{a:2});assert.deepEqual(repeated.plan[0].operandSlots,['v0','v0']);assert.deepEqual(repeated.plan[0].operandRanges,[[0,1],[2,3]]);
    const caseSensitive=compileExpression('a+A',{a:2,A:4});assert.deepEqual(caseSensitive.inputs.map(input=>input.name),['a','A']);
    assert.deepEqual(caseSensitive.tokens.filter(token=>token.kind==='identifier').map(token=>token.text),['a','A']);
    assert.throws(()=>compileExpression('a+A',{a:2}),/변수 A의 값을 먼저 설정/);
});

test('literal occurrences stay distinct and input order follows first source appearances rather than binding order',()=>{
    const compiled=compileExpression('b+2+a+b+2',{a:7,b:3,z:1});
    assert.deepEqual(compiled.inputs.map(input=>[input.name??null,input.value]),[['b',3],[null,2],['a',7],[null,2]]);
    assert.deepEqual(compiled.inputs.map(input=>input.id),['v0','v1','v2','v3']);
    assert.deepEqual(compiled.inputs[0].ranges,[[0,1],[6,7]]);assert.equal(compiled.plan[2].operandSlots[1],'v0');
    const grouped=compileExpression('(a)+(a)',{a:2});assert.deepEqual(grouped.plan[0].operandRanges,[[0,3],[4,7]]);assert.deepEqual(grouped.inputs[0].ranges,[[1,2],[5,6]]);
});

test('binding numbers use exact bounded decimals and normalize negative zero without coercion',()=>{
    for(const [value,expected] of [[0,exact(0)],[-0,exact(0)],[1e-6,exact(1,1000000)],[-1e-6,exact(-1,1000000)],[1.000001,exact(1000001,1000000)],[-999999,exact(-999999)],[999998.999999,exact(999998999999,1000000)]]){
        const compiled=compileExpression('a',{a:value});assert.deepEqual(compiled.inputs[0].exact,expected);assert.equal(compiled.inputs[0].value,expected.numerator/expected.denominator);assert.equal(Object.is(compiled.variables.a,-0),false);
    }
    for(const value of [NaN,Infinity,-Infinity,999999.000001,-1000000,1e-7,-1e-7,0.30000000000000004,1.0000001,'2',null,undefined,true,{},[],2n])assert.throws(()=>compileExpression('a',{a:value}),String(value));
});

test('binding maps reject unsafe names, nonobjects, class instances, symbols, and accessor execution',()=>{
    for(const variables of [null,[],new Map(),new Date(),new Number(2),new (class Values {constructor(){this.a=2;}})(),1,'a',true])assert.throws(()=>expressionVariables(variables));
    for(const name of ['','1a','a-b','é','a'.repeat(17),'__proto__','prototype','constructor'])assert.throws(()=>compileExpression('1',JSON.parse(JSON.stringify({[name]:2}))));
    for(const name of ['__proto__','prototype','constructor','a'.repeat(17)])assert.throws(()=>compileExpression(name,{a:2}));
    let called=false;const getter={};Object.defineProperty(getter,'a',{enumerable:true,get(){called=true;return 2;}});assert.throws(()=>compileExpression('a',getter));assert.equal(called,false);
    assert.throws(()=>expressionVariables({[Symbol('a')]:2}));
    const bare=Object.create(null);bare.a=2;assert.deepEqual(expressionVariables(bare),{a:2});
    const foreign=vm.runInNewContext('({a:2})');assert.deepEqual(expressionVariables(foreign),{a:2});
    for(const name of ['a','A','_','_value123','a'.repeat(16)])assert.equal(compileExpression(name,{[name]:2}).inputs[0].name,name);
});

test('binding and parser limits count all definitions but deduplicate only used variable inputs',()=>{
    const sixteen=Object.fromEntries(Array.from({length:16},(_,index)=>['x'+index,index]));assert.equal(Object.keys(compileExpression('x15',sixteen).variables).length,16);
    assert.throws(()=>compileExpression('x15',{...sixteen,extra:1}),/최대 16개/);
    const repeated=compileExpression(Array(33).fill('a').join('+'),{a:1});assert.equal(repeated.inputs.length,1);assert.equal(repeated.plan.length,32);assert.equal(repeated.inputs[0].ranges.length,33);
    assert.throws(()=>compileExpression(Array(34).fill('a').join('+'),{a:1}));
    assert.equal(compileExpression('('.repeat(16)+'a'+')'.repeat(16),{a:1}).inputs.length,1);assert.throws(()=>compileExpression('('.repeat(17)+'a'+')'.repeat(17),{a:1}));
    for(const source of ['a.b','a(2)','2a','a b','a[0]','a;2','Math.PI'])assert.throws(()=>compileExpression(source,{a:2,b:3,Math:1}));
});

test('returned binding, input, range, and slot metadata cannot mutate another compilation',()=>{
    const variables={a:0.5,unused:3},compiled=compileExpression('a+a',variables);variables.a=99;compiled.variables.a=88;compiled.inputs[0].exact.numerator=77;compiled.inputs[0].ranges[0][0]=50;compiled.slots[0].address=70;
    const later=compileExpression('a+a',{a:0.5,unused:3});assert.equal(later.variables.a,0.5);assert.deepEqual(later.inputs[0].exact,exact(1,2));assert.deepEqual(later.inputs[0].ranges,[[0,1],[2,3]]);assert.equal(later.slots[0].address,0);
});

test('a top-level assignment redirects only the final arithmetic write to the existing target slot',()=>{
    const parsed=parseExpression('a=a+1',{a:2}),compiled=compileExpression('a=a+1',{a:2});
    assert.equal(parsed.ast.type,'assignment');assert.equal(parsed.ast.target.name,'a');assert.equal(parsed.ast.expression.type,'binary');assert.equal(parsed.operationCount,1);assert.equal(parsed.tokens.find(token=>token.text==='=').kind,'assignment');
    assert.deepEqual(compiled.assignment,{variable:'a',targetSlot:'v0',targetRange:[0,1],operatorRange:[1,2],rhsRange:[2,5]});
    assert.deepEqual(compiled.inputs.map(input=>[input.name??null,input.value]),[['a',2],[null,1]]);assert.deepEqual(compiled.inputs[0].ranges,[[0,1],[2,3]]);
    assert.deepEqual(compiled.plan.map(node=>[node.operation,node.operandSlots,node.resultSlot]),[['add',['v0','v1'],'v0']]);assert.deepEqual(compiled.plan[0].operandRanges,[[2,3],[4,5]]);
    assert.equal(compiled.resultSlot,'v0');assert.deepEqual(compiled.resultRange,[0,1]);assert.equal(compiled.stageCount,8);assert.equal(compiled.slots.length,2);assert.equal(compiled.slots.some(slot=>slot.kind==='result'),false);assert.equal(compiled.slots[0].address,0);
});

test('assignment initializes an otherwise unused target first and keeps nested RHS operand order',()=>{
    const compiled=compileExpression('a=(b+c)*(a-1)',{c:6,b:4,a:2});
    assert.deepEqual(compiled.inputs.map(input=>input.name??null),['a','b','c',null]);assert.deepEqual(compiled.inputs.map(input=>input.value),[2,4,6,1]);
    assert.deepEqual(compiled.plan.map(node=>node.operandSlots),[['v1','v2'],['v0','v3'],['t1','t2']]);assert.deepEqual(compiled.plan.map(node=>node.resultSlot),['t1','t2','v0']);assert.equal(compiled.stageCount,18);
    assert.deepEqual(compiled.slots.map(slot=>[slot.id,slot.address]),[['v0',0],['v1',1],['v2',2],['t1',4],['v3',3],['t2',5]]);
    const independent=compileExpression('a=b*2',{a:99,b:3});assert.deepEqual(independent.inputs.map(input=>input.name??null),['a','b',null]);assert.equal(independent.stageCount,9);assert.equal(independent.resultSlot,'v0');assert.deepEqual(independent.plan[0].operandSlots,['v1','v2']);
});

test('literal and variable assignments have a real copy source and three copy stages without arithmetic nodes',()=>{
    for(const [source,variables,sourceSlot,inputs,stages] of [['a=7',{a:2},'v1',2,7],['a=b',{a:2,b:4},'v1',2,7],['a=a',{a:2},'v0',1,6],[' a = ((a)) ',{a:2},'v0',1,6]]){
        const compiled=compileExpression(source,variables);assert.equal(compiled.inputs.length,inputs);assert.deepEqual(compiled.plan,[]);assert.equal(compiled.rhsSlot,sourceSlot);assert.equal(compiled.resultSlot,'v0');assert.equal(compiled.stageCount,stages);
    }
    for(const source of ['7','a','(a+b)*(a+c)']){const compiled=compileExpression(source,{a:2,b:4,c:6});assert.equal(Object.hasOwn(compiled,'assignment'),false);assert.equal(compiled.stageCount,compiled.inputs.length+compiled.plan.length*4+2);}
});

test('assignments require an existing identifier and reject chaining, nested assignment, and comparison syntax',()=>{
    for(const source of ['a=b=1','a=(b=1)','(a)=1','(a=1)','a==1','a!=1','a<=1','a>=1','1=a','a+=1','a=','=1','a=a=1','a=(1=2)','a=1;a+1'])assert.throws(()=>compileExpression(source,{a:2,b:3}),source);
    assert.throws(()=>compileExpression('a=2',{}),/변수 a의 값을 먼저 설정/);assert.throws(()=>compileExpression('a=b',{a:2}),/변수 b의 값을 먼저 설정/);
    const exactCase=compileExpression('A=a+1',{A:7,a:2});assert.equal(exactCase.assignment.variable,'A');assert.deepEqual(exactCase.inputs.map(input=>input.name??null),['A','a',null]);
});

test('assignment retains the 32 arithmetic operation limit and allows its one additional target input stage',()=>{
    const source='a='+Array(33).fill('1').join('+'),compiled=compileExpression(source,{a:2});assert.equal(compiled.inputs.length,34);assert.equal(compiled.plan.length,32);assert.equal(compiled.stageCount,164);assert.equal(compiled.slots.length,65);assert.equal(compiled.resultSlot,'v0');assert.equal(compiled.slots.find(slot=>slot.variable==='a').address,0);
    assert.throws(()=>compileExpression('a='+Array(34).fill('1').join('+'),{a:2}));
    assert.equal(compileExpression('a='+'('.repeat(16)+'1'+')'.repeat(16),{a:2}).stageCount,7);assert.throws(()=>compileExpression('a='+'('.repeat(17)+'1'+')'.repeat(17),{a:2}));
});

test('multiple assignments have global variable-first inputs and statement-local ranges into the original source',()=>{
    const source='a=a+1; b=a*2',compiled=compileExpression(source,{a:2,b:0});assert.equal(parseExpression(source,{a:2,b:0}).ast.type,'program');
    assert.deepEqual(compiled.inputs.map(input=>[input.name??null,input.value]),[['a',2],['b',0],[null,1],[null,2]]);assert.deepEqual(compiled.slots.map(slot=>[slot.id,slot.address]),[['v0',0],['v1',1],['v2',2],['v3',3]]);assert.deepEqual(compiled.inputs[0].ranges,[[0,1],[2,3],[9,10]]);
    assert.equal(compiled.stageCount,14);assert.equal(compiled.resultSlot,'v1');assert.equal(Object.hasOwn(compiled,'assignment'),false);assert.deepEqual(compiled.plan.map(node=>[node.id,node.statementIndex,node.operandSlots,node.resultSlot]),[['n0',0,['v0','v2'],'v0'],['n1',1,['v0','v3'],'v1']]);
    assert.deepEqual(compiled.statements.map(statement=>[statement.index,statement.range,statement.planStart,statement.planEnd,statement.rhsSlot,statement.stageCount]),[[0,[0,5],0,1,'v0',4],[1,[7,12],1,2,'v1',4]]);
    for(const statement of compiled.statements){assert.equal(Object.keys(statement).length,7);assert.equal(source.slice(...statement.assignment.targetRange),statement.assignment.variable);assert.equal(source.slice(...statement.assignment.operatorRange),'=');assert.equal(source.slice(...statement.range).includes('='),true);}
    for(const token of compiled.tokens)assert.equal(source.slice(token.start,token.end),token.text);
});

test('semicolon and assignment-starting newlines split statements without breaking legacy newline continuations',()=>{
    for(const source of ['a=a+1\nb=a*2','a=a+1\r\n\r\n b=a*2;','\n a=a+1;\n b=a*2; \n','a=a+\n1\n b=a*\n2']){const compiled=compileExpression(source,{a:2,b:0});assert.equal(compiled.statements.length,2);assert.equal(compiled.stageCount,14);for(const token of compiled.tokens)assert.equal(source.slice(token.start,token.end),token.text);}
    for(const source of ['2+\n3','a=a+\n1','a=(a+\n1)','a=\na+1','a=a+1;']){const compiled=compileExpression(source,{a:2});assert.equal(Object.hasOwn(compiled,'statements'),false);assert.equal(compiled.stageCount,8);}
    assert.throws(()=>compileExpression('a=1; b=missing',{a:2,b:0}),/8번째 글자: 변수 missing/);
    assert.throws(()=>compileExpression(String.fromCharCode(160)+'\na=1',{a:2}));
});

test('multi-statement syntax rejects empty, non-assignment, nested, and excessive programs',()=>{
    for(const source of [';a=1','a=1;;b=2','a=1;\n;','a=(1;2)','a=1; a+2','1; a=2','1;2','a=1 b=2','a=1\nb=(a=2)','a=1; b==2'])assert.throws(()=>compileExpression(source,{a:2,b:0}),source);
    const sixteen=Array(16).fill('a=a').join(';');assert.equal(compileExpression(sixteen,{a:2}).statements.length,16);assert.throws(()=>compileExpression(sixteen+';a=a',{a:2}),/최대 16개/);
    const operations='a='+Array(17).fill('1').join('+')+';b='+Array(17).fill('1').join('+');assert.equal(compileExpression(operations,{a:2,b:0}).plan.length,32);assert.throws(()=>compileExpression(operations+'+1',{a:2,b:0}),/최대 32개/);
});

test('mixed copies and nested arithmetic retain global unique intermediates and half-open plan spans',()=>{
    const compiled=compileExpression('a=7; b=(a+2)*3; a=b',{a:2,b:0});assert.deepEqual(compiled.statements.map(statement=>[statement.planStart,statement.planEnd,statement.stageCount]),[[0,0,3],[0,2,8],[2,2,3]]);assert.equal(compiled.stageCount,21);
    assert.deepEqual(compiled.plan.map(node=>[node.id,node.statementIndex,node.resultSlot]),[['n0',1,'t1'],['n1',1,'v1']]);assert.equal(compiled.statements[0].rhsSlot,'v2');assert.equal(compiled.statements[2].rhsSlot,'v1');
    const nested=compileExpression('a=(a+1)*2; b=(a+2)*3',{a:2,b:0});assert.deepEqual(nested.plan.map(node=>node.resultSlot),['t1','v0','t2','v1']);assert.deepEqual(nested.slots.filter(slot=>slot.kind==='intermediate').map(slot=>slot.address),[6,7]);
});

test('the maximum multi-statement program is bounded at 239 stages without changing single-expression bounds',()=>{
    const names=Array.from({length:16},(_,index)=>String.fromCharCode(97+index)),variables=Object.fromEntries(names.map(name=>[name,0])),source='a='+Array(33).fill('1').join('+')+';'+names.slice(1).map(name=>name+'=1').join(';'),compiled=compileExpression(source,variables);
    assert.ok(source.length<=256);assert.equal(compiled.statements.length,16);assert.equal(compiled.inputs.length,64);assert.equal(compiled.plan.length,32);assert.equal(compiled.stageCount,239);assert.equal(compiled.slots.length,95);
    assert.equal(compileExpression(Array(33).fill('1').join('+')).stageCount,163);assert.equal(compileExpression('a='+Array(33).fill('1').join('+'),{a:2}).stageCount,164);
});
