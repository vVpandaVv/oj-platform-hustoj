// Typed syntax for conditions and fixed-capacity educational lists. No evaluation occurs here.
const clone=value=>structuredClone(value),space=/[ \t\r\n\f\v]/;
const fail=(message,start=0)=>new Error(`${start+1}번째 글자: ${message}`);
export const isStructuredSource=(source,variables={})=>typeof source==='string'&&(/\b(?:if|while)\s*\(|[\[\]{}<>!]|==|\.(?:append|insert|pop)\s*\(/.test(source)||Object.keys(variables).some(name=>Array.isArray(variables[name])&&new RegExp('\\b'+name+'\\b').test(source)));
function tokenize(source){
    const tokens=[];let i=0;
    while(i<source.length){
        if(space.test(source[i])){i++;continue;}const start=i,char=source[i];
        if(/[0-9]/.test(char)||char==='.'&&/[0-9]/.test(source[i+1]??'')){
            while(/[0-9]/.test(source[i]??''))i++;if(source[i]==='.'){
                i++;const decimal=i;while(/[0-9]/.test(source[i]??''))i++;if(i===decimal)throw fail('소수점 뒤에 숫자가 필요합니다.',i);
            }
            const text=source.slice(start,i),[whole='',fraction='']=text.split('.');if(fraction.length>6)throw fail('소수는 최대 6자리입니다.',start);
            let n=BigInt((whole||'0')+fraction),d=10n**BigInt(fraction.length);if(n>999999n*d)throw fail('숫자는 0부터 999999까지 입력하세요.',start);
            let a=n,b=d;while(b){const r=a%b;a=b;b=r;}if(a){n/=a;d/=a;}tokens.push({text,start,end:i,kind:'number',exact:{numerator:Number(n),denominator:Number(d)}});continue;
        }
        if(/[A-Za-z_]/.test(char)){i++;while(/[A-Za-z0-9_]/.test(source[i]??''))i++;const text=source.slice(start,i);if(text.length>16||['__proto__','prototype','constructor'].includes(text))throw fail('사용할 수 없는 이름입니다.',start);tokens.push({text,start,end:i,kind:'identifier'});continue;}
        const pair=source.slice(i,i+2);if(['>=','<=','==','!='].includes(pair)){tokens.push({text:pair,start,end:i+2,kind:'comparison'});i+=2;continue;}
        if('+-−*×/÷=><()[]{};,.'.includes(char)){tokens.push({text:char,start,end:++i,kind:'+-−*×/÷'.includes(char)?'operator':char==='='?'assignment':'punctuation'});continue;}
        throw fail('지원하는 수식·조건·리스트 문법만 사용하세요.',i);
    }return tokens;
}
export function parseStructured(source,variables){
    if(source.length>256)throw new Error('수식은 최대 256자입니다.');const tokens=tokenize(source);let cursor=0,ops=0,statementCount=0,serial=0;
    const peek=()=>tokens[cursor],take=()=>tokens[cursor++],expect=text=>{const token=take();if(token?.text!==text)throw fail(`${text} 기호가 필요합니다.`,token?.start??source.length);return token;};
    const operation=token=>{if(++ops>32)throw fail('전체 연산은 최대 32개입니다.',token.start);};
    const known=token=>{if(!token||token.kind!=='identifier'||!Object.hasOwn(variables,token.text))throw fail(`변수 ${token?.text??''}의 값을 먼저 설정하세요.`,token?.start??source.length);return token.text;};
    const node=(type,fields)=>({type,id:`e${serial++}`,...fields});
    function reference(depth){
        const token=take(),name=known(token);if(peek()?.text==='.'&&tokens[cursor+1]?.text==='length'){if(!Array.isArray(variables[name]))throw fail(`${name}은 리스트가 아닙니다.`,token.start);take();return node('length',{name,start:token.start,end:take().end});}if(peek()?.text==='['){if(!Array.isArray(variables[name]))throw fail(`${name}은 리스트가 아닙니다.`,token.start);if(depth>=16)throw fail('중첩은 최대 16단계입니다.',token.start);take();const index=expression(depth+1),end=expect(']').end;return node('index',{name,index,start:token.start,end,indexRange:[index.start,index.end]});}
        if(Array.isArray(variables[name]))throw fail(`리스트는 ${name}[0]처럼 원소를 지정하세요.`,token.start);return node('ref',{name,start:token.start,end:token.end});
    }
    function unary(depth){
        const token=peek();if(!token)throw fail('계산할 값이 필요합니다.',source.length);
        if(['+','-','−'].includes(token.text)){take();operation(token);if(depth>=16)throw fail('중첩은 최대 16단계입니다.',token.start);const operand=unary(depth+1);return node('unary',{operation:token.text==='+'?'positive':'negate',operand,start:token.start,end:operand.end,operatorStart:token.start,operatorEnd:token.end});}
        if(token.text==='('){take();if(depth>=16)throw fail('중첩은 최대 16단계입니다.',token.start);const child=expression(depth+1),close=expect(')');return node('group',{expression:child,start:token.start,end:close.end});}
        if(token.kind==='number'){take();return node('literal',{exact:clone(token.exact),start:token.start,end:token.end});}
        return reference(depth);
    }
    const binary={'+':'add','-':'subtract','−':'subtract','*':'multiply','×':'multiply','/':'divide','÷':'divide'};
    function product(depth){let left=unary(depth);while(['*','×','/','÷'].includes(peek()?.text)){const token=take();operation(token);const right=unary(depth);left=node('binary',{operation:binary[token.text],left,right,start:left.start,end:right.end,operatorStart:token.start,operatorEnd:token.end});}return left;}
    function expression(depth=0){let left=product(depth);while(['+','-','−'].includes(peek()?.text)){const token=take();operation(token);const right=product(depth);left=node('binary',{operation:binary[token.text],left,right,start:left.start,end:right.end,operatorStart:token.start,operatorEnd:token.end});}return left;}
    function block(depth){const open=expect('{'),body=sequence(depth,true),close=expect('}');return {body,range:[open.start,close.end]};}
    function statement(depth){
        const token=peek();if(++statementCount>16)throw fail('문장은 조건문과 모든 분기를 합해 최대 16개입니다.',token?.start);const index=statementCount-1;
        if(['if','while'].includes(token?.text)&&tokens[cursor+1]?.text==='('){
            if(depth>=4)throw fail('조건·반복 블록의 중첩은 최대 4단계입니다.',token.start);const loop=token.text==='while';take();expect('(');const left=expression(),operator=take();if(!['>','>=','<','<=','==','!='].includes(operator?.text))throw fail('조건에는 비교 연산 하나가 필요합니다.',operator?.start);const right=expression(),close=expect(')'),then=block(depth+1);if(loop)return {type:'while',id:`l${index}`,index,start:token.start,end:then.range[1],left,right,operator:operator.text,operatorRange:[operator.start,operator.end],conditionRange:[left.start,close.start],body:then.body,bodyRange:then.range};let otherwise=null;if(peek()?.text==='else'){take();otherwise=block(depth+1);}
            return {type:'if',id:`c${index}`,index,start:token.start,end:otherwise?.range[1]??then.range[1],left,right,operator:operator.text,operatorRange:[operator.start,operator.end],conditionRange:[left.start,close.start],then:then.body,otherwise:otherwise?.body??[],thenRange:then.range,elseRange:otherwise?.range??null};
        }
        if(token?.kind==='identifier'&&tokens[cursor+1]?.text==='.'&&tokens[cursor+2]?.text!=='length'){
            const name=known(take());if(!Array.isArray(variables[name]))throw fail(`${name}은 리스트가 아닙니다.`,token.start);take();const method=take();if(!['append','insert','pop'].includes(method?.text))throw fail('append·insert·pop만 사용할 수 있습니다.',method?.start);expect('(');const args=[];if(peek()?.text!==')'){args.push(expression());if(peek()?.text===','){take();args.push(expression());}}const end=expect(')').end;
            if(method.text==='append'&&args.length!==1||method.text==='insert'&&args.length!==2||method.text==='pop'&&args.length>1)throw fail('리스트 명령의 인수 개수가 맞지 않습니다.',method.start);
            return {type:'mutation',id:`m${index}`,index,name,operation:method.text,args,start:token.start,end};
        }
        const begin=cursor,previousOps=ops,previousSerial=serial;let target=null;
        if(token?.kind==='identifier'){target=reference(0);if(peek()?.text==='='){if(target.type==='length')throw fail('리스트 길이는 직접 대입할 수 없습니다.',target.start);const equal=take(),rhs=expression();return {type:'assign',id:`s${index}`,index,target,rhs,start:target.start,end:rhs.end,operatorRange:[equal.start,equal.end]};}cursor=begin;ops=previousOps;serial=previousSerial;}
        const value=expression();return {type:'expression',id:`s${index}`,index,value,start:value.start,end:value.end};
    }
    function sequence(depth,inBlock=false){
        const body=[];while(peek()&&(!inBlock||peek().text!=='}')){
            if(peek().text===';')throw fail('빈 문장은 사용할 수 없습니다.',peek().start);const current=statement(depth);body.push(current);
            if(peek()?.text===';'){take();if(peek()?.text===';')throw fail('빈 문장은 사용할 수 없습니다.',peek().start);continue;}
            if(!peek()||inBlock&&peek().text==='}')break;
            const gap=source.slice(current.end,peek().start);if(!/[\r\n]/.test(gap))throw fail('문장 사이에 세미콜론이나 줄바꿈이 필요합니다.',peek().start);
        }return body;
    }
    const body=sequence(0);if(!body.length)throw new Error('실행할 문장을 입력하세요.');if(peek())throw fail('예상하지 않은 기호입니다.',peek().start);
    const all=[];const inspect=body=>{for(const s of body){all.push(s);if(s.type==='if'){inspect(s.then);inspect(s.otherwise);}if(s.type==='while')inspect(s.body);}};inspect(body);
    if(all.some(s=>s.type==='expression')&&(body.length!==1||body[0].type!=='expression'))throw new Error('여러 문장과 조건문 안에서는 대입이나 리스트 변경 명령을 사용하세요.');
    return {source,variables:clone(variables),tokens:tokens.map(({text,start,end,kind})=>({text,start,end,kind})),ast:{type:'structured',body},operationCount:ops,statementCount};
}
export function compileStructured(source,variables){
    const parsed=parseStructured(source,variables),nodes=[],statements=[];
    const expr=node=>{if(!node)return;nodes.push(node);if(node.type==='group')expr(node.expression);if(node.type==='index')expr(node.index);if(node.type==='unary')expr(node.operand);if(node.type==='binary'){expr(node.left);expr(node.right);}};
    const walk=body=>{for(const s of body){statements.push(s);if(s.type==='if'){expr(s.left);expr(s.right);walk(s.then);walk(s.otherwise);}if(s.type==='while'){expr(s.left);expr(s.right);walk(s.body);}if(s.type==='assign'){expr(s.target);expr(s.rhs);}if(s.type==='mutation')s.args.forEach(expr);if(s.type==='expression')expr(s.value);}};walk(parsed.ast.body);
    const names=[];const refs=[...nodes.filter(node=>['ref','index','length'].includes(node.type)).map(node=>({name:node.name,start:node.start,end:node.start+node.name.length})),...statements.filter(s=>s.type==='mutation').map(s=>({name:s.name,start:s.start,end:s.start+s.name.length}))].sort((a,b)=>a.start-b.start);
    for(const ref of refs)if(!names.includes(ref.name))names.push(ref.name);
    const slots=[],inputs=[],lists=[],bindings={},allocate=(label,fields={})=>{const id=`v${slots.length}`,slot={id,label,kind:'input',range:fields.range??[0,0],address:slots.length,...fields};slots.push(slot);return id;};
    const initial=(slot,value,range,name)=>{const text=String(Math.abs(value)),fraction=text.split('.')[1]??'',denominator=10**fraction.length,numerator=Math.round(Math.abs(value)*denominator)*(value<0?-1:1);let a=Math.abs(numerator),b=denominator;while(b){const rest=a%b;a=b;b=rest;}inputs.push({id:slot,value,exact:{numerator:numerator/(a||1),denominator:denominator/(a||1)},range:clone(range),name,ranges:refs.filter(ref=>ref.name===name).map(ref=>[ref.start,ref.end])});};
    for(const name of names){const range=[refs.find(ref=>ref.name===name).start,refs.find(ref=>ref.name===name).end],value=variables[name];
        if(Array.isArray(value)){const baseAddress=slots.length,headerSlot=allocate(`${name} 길이`,{kind:'list-header',list:name,header:true,range}),elements=[];initial(headerSlot,value.length,range,name);for(let i=0;i<16;i++){const id=allocate(`${name}[${i}]`,{kind:'list-element',list:name,index:i,range});elements.push(id);if(i<value.length)initial(id,value[i],range,name);}const list={name,length:value.length,capacity:16,headerSlot,slots:elements,baseAddress};lists.push(list);bindings[name]={kind:'list',...list};}
        else{const id=allocate(`변수 ${name}`,{variable:name,range});bindings[name]={kind:'scalar',slot:id};initial(id,value,range,name);}
    }
    for(const node of nodes.filter(node=>node.type==='literal').sort((a,b)=>a.start-b.start)){node.slot=allocate(`상수 ${node.exact.numerator/node.exact.denominator}`,{range:[node.start,node.end]});inputs.push({id:node.slot,value:node.exact.numerator/node.exact.denominator,exact:clone(node.exact),range:[node.start,node.end]});}
    let temp=0;for(const node of nodes.filter(node=>['unary','binary'].includes(node.type)).sort((a,b)=>a.start-b.start||a.end-b.end)){node.slot=allocate(`중간값 ${++temp}`,{kind:'intermediate',range:[node.start,node.end]});}
    const cost=node=>!node?0:node.type==='group'?cost(node.expression):node.type==='index'?cost(node.index)+2:node.type==='unary'?cost(node.operand)+4:node.type==='binary'?cost(node.left)+cost(node.right)+4:0;
    const root=node=>node.type==='group'?root(node.expression):node;
    const blockCost=body=>body.reduce((sum,s)=>{let min,max,guaranteed=true,may=true;
        if(s.type==='if'){const a=blockCost(s.then),b=blockCost(s.otherwise),base=4+cost(s.left)+cost(s.right);min=base+Math.min(a.min,b.min);max=base+Math.max(a.max,b.max);guaranteed=a.guaranteed&&b.guaranteed;may=a.may||b.may;}
        else if(s.type==='while'){const body=blockCost(s.body);min=4+cost(s.left)+cost(s.right);max=2048;guaranteed=false;may=body.may;}
        else if(s.type==='assign')min=max=cost(s.target)+cost(s.rhs)+(['unary','binary'].includes(root(s.rhs).type)?0:3);
        else if(s.type==='mutation'){const args=s.args.reduce((total,arg)=>total+cost(arg),0);min=args+(s.operation==='pop'?6:5);max=args+(s.operation==='append'?5:s.operation==='pop'?36:35);}
        else min=max=cost(s.value);
        return {min:sum.min+min,max:sum.max+max,guaranteed:sum.guaranteed||guaranteed,may:sum.may||may};
    },{min:0,max:0,guaranteed:false,may:false});
    const loopStatements=statements.filter(s=>s.type==='while'),bounds=blockCost(parsed.ast.body),stageCountRange={min:inputs.length+bounds.min+(bounds.guaranteed?2:0),max:inputs.length+bounds.max+(bounds.may?2:0)};if(loopStatements.length)stageCountRange.max=2048;else if(stageCountRange.max>2048)throw new Error('가능한 실행 단계가 2048단계를 넘습니다.');
    const conditions=statements.filter(s=>['if','while'].includes(s.type)).map(s=>({id:s.id,range:[s.start,s.end],conditionRange:s.conditionRange,leftRange:[s.left.start,s.left.end],rightRange:[s.right.start,s.right.end],operator:s.operator,thenRange:s.thenRange??s.bodyRange,elseRange:s.elseRange??null,...(s.type==='while'?{kind:'while'}:{})}));
    const written=body=>{const ids=[];for(const s of body){if(s.type==='assign')ids.push(...(s.target.type==='ref'?[bindings[s.target.name].slot]:bindings[s.target.name].slots));if(s.type==='mutation')ids.push(bindings[s.name].headerSlot,...bindings[s.name].slots);if(s.type==='if')ids.push(...written(s.then),...written(s.otherwise));if(s.type==='while')ids.push(...written(s.body));}return [...new Set(ids)];};
    const loops=loopStatements.map(s=>({id:s.id,range:[s.start,s.end],conditionRange:clone(s.conditionRange),bodyRange:clone(s.bodyRange),leftRange:[s.left.start,s.left.end],rightRange:[s.right.start,s.right.end],operator:s.operator,statementIndex:s.index,writtenSlots:written(s.body)}));
    return {...parsed,extended:true,stageCount:null,stageCountRange,slots,inputs,lists,bindings,plan:[],...(loops.length?{loops}:{}),statements:statements.map(s=>({index:s.index,id:s.id,kind:s.type,range:[s.start,s.end],assignment:s.type==='assign'?{variable:s.target.name,targetSlot:s.target.type==='ref'?bindings[s.target.name].slot:null,targetRef:s.target.type==='index'?{kind:'element',list:s.target.name,indexRange:s.target.indexRange}:null,targetRange:[s.target.start,s.target.end],operatorRange:s.operatorRange,rhsRange:[s.rhs.start,s.rhs.end]}:null})),conditions};
}
