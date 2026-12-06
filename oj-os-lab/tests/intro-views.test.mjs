import test from 'node:test';
import assert from 'node:assert/strict';
import {IntroSession,INTRO_EXAMPLES,INTRO_OPERATIONS,introNumber} from '../resources/js/intro-model.js';
import {renderIntro as renderCompactIntro,renderIntroComparison as renderCompactComparison,renderIntroSource,renderIntroStack,introRamSlots,introDeviceInfo} from '../resources/js/intro-visuals.js';
import {IntroComparison} from '../resources/js/intro-comparison.js';
const devices=['cpu','memory','storage','input','output'];
// Existing lesson/detail contracts are exercised with the source inspector open.
// Compact work-surface contracts below use the raw renderers directly.
const renderIntro=(view,options)=>renderCompactIntro(view,options)+renderIntroSource(view,{full:true});
const renderIntroComparison=(comparison,options)=>renderCompactComparison(comparison,options).replace(/(<article class="osi-comparison-panel"[^>]*data-branch-name="(left|right)"[^>]*>)/g,(tag,name,branch)=>tag+renderIntroSource(comparison[branch],{full:true}));

const at=(example,cursor)=>new IntroSession({example,cursor}).view();
const count=(html,text)=>html.split(text).length-1;
const freeze=value=>{if(value&&typeof value==='object'){Object.freeze(value);Object.values(value).forEach(freeze);}return value;};

test('initial school diagram offers all four lessons and every device with no invented transfer',()=>{
    const v=at('flow',0),html=renderIntro(v);
    assert.equal(count(html,'data-action="intro-example"'),0);assert.ok(html.includes('data-intro-example="flow"'));assert.equal(count(html,'data-action="intro-source-inspect"'),1);for(const example of INTRO_EXAMPLES)assert.ok(renderCompactIntro(at(example.id,0)).includes(`data-intro-example="${example.id}"`));
    for(const id of devices){assert.ok(html.includes(`class="osi-node osi-node-${id}`));assert.ok(html.includes(`data-action="intro-device" data-device="${id}"`));}
    assert.ok(html.includes('viewBox="0 0 1000 600" preserveAspectRatio="none"'));assert.ok(html.includes('CPU 위, RAM 가운데, 입력 왼쪽, 출력 오른쪽, 디스크 아래'));
    assert.ok(!html.includes('osi-step-count'));assert.ok(html.includes('명령 보관 중'));assert.ok(!html.includes('data-scene-token='));assert.ok(!html.includes('disabled'));
});

test('device information gives a short role and isolated modal help with safe unknown fallback',()=>{
    for(const id of ['system',...devices]){const item=introDeviceInfo(id);assert.ok(item.title);assert.ok(item.role);assert.ok(item.help.length);item.help.push('수정');assert.ok(!introDeviceInfo(id).help.includes('수정'));}
    assert.equal(introDeviceInfo('unknown').title,'컴퓨터 전체');assert.equal(introDeviceInfo('__proto__').title,'컴퓨터 전체');
});

test('input movement carries the reducer’s actual value from before-input to the received RAM token',()=>{
    const v=at('flow',1),html=renderIntro(v);assert.equal(v.step.token,5);assert.equal(v.step.before.ram.a,null);assert.equal(v.state.ram.a,5);
    assert.equal(count(html,'data-scene-token="intro-transfer"'),1);assert.equal(count(html,'data-scene-final="intro-transfer"'),1);
    assert.ok(html.includes('data-scene-source="input"'));assert.ok(html.includes('data-scene-target="memory"'));assert.ok(html.includes('data-from="input" data-to="memory"'));assert.ok(html.includes('<b>5</b>'));
    assert.ok(html.includes('전달 전'));assert.ok(html.includes('받은 내용'));assert.ok(html.indexOf('osi-step-reason')<html.indexOf('osi-map'));
});

test('CPU focus shows only control and calculation, with an actual multi-stage arithmetic result',()=>{
    const v=at('cpu',6),html=renderIntro(v,{selected:'cpu'});assert.equal(v.step.operation,'add');assert.equal(v.state.cpu.result,6);
    assert.ok(html.includes('osi-cpu-parts'));assert.ok(html.includes('제어 부분'));assert.ok(html.includes('연산 부분'));assert.ok(html.includes('2 + 4 = 6'));assert.ok(!html.includes('data-scene-token='));
    assert.ok(html.includes('data-action="intro-device" data-device="system"'));assert.ok(html.includes('전체 구성으로'));
    const second=renderIntro(at('cpu',10),{selected:'cpu'});assert.ok(second.includes('6 × 3 = 18'));
});

test('commands actually stored in RAM are transferred to CPU control and remain visible in memory focus',()=>{
    const v=at('flow',4),cpu=renderIntro(v,{selected:'cpu'}),memory=renderIntro(v,{selected:'memory'});assert.equal(v.step.operation,'control');assert.equal(v.step.token,v.state.ram.program[0]);assert.equal(v.state.cpu.instruction,v.step.token);
    assert.ok(cpu.includes('data-from="memory" data-to="cpu"'));assert.ok(cpu.includes('>명령</span>'));assert.ok(cpu.includes(v.step.token));assert.ok(memory.includes('실행할 명령도 RAM에 있어요'));
    for(const command of v.state.ram.program)assert.ok(memory.includes(command));
});

test('memory focus shows the actual changed working values and intermediate result without raw addresses',()=>{
    const v=at('memory',6),html=renderIntro(v,{selected:'memory'});assert.equal(v.state.ram.intermediate,13);
    assert.ok(html.includes('osi-ram-slots'));assert.ok(html.includes('중간값'));assert.ok(html.includes('<b>13</b>'));assert.ok(html.includes('비어 있음'));assert.ok(html.includes('osi-value-arrow'));
    assert.ok(!/페이지|주소|레지스터|\bPC\b|\bMAR\b/.test(html));
});

test('editing RAM after a save shows a different working document and preserved disk copy',()=>{
    const v=at('disk',3),html=renderIntro(v,{selected:'storage'});assert.equal(v.state.ram.document,'수정한 문서');assert.equal(v.state.disk.document,'나의 첫 문서');
    assert.ok(html.includes('디스크에 저장된 문서'));assert.ok(html.includes('RAM에서 작업 중인 문서'));assert.ok(html.includes('나의 첫 문서'));assert.ok(html.includes('수정한 문서'));
    assert.ok(html.includes('data-from="input" data-to="memory"'));assert.ok(!html.includes('data-to="storage"'));assert.ok(html.includes('osi-focus-transfer'));
});

test('power off clears RAM and output, retains the saved disk copy, and invents no transfer from power',()=>{
    const v=at('disk',5),html=renderIntro(v),storage=renderIntro(v,{selected:'storage'});assert.equal(v.state.power,false);assert.equal(v.state.ram.document,null);assert.equal(v.state.disk.document,'나의 첫 문서');
    assert.ok(html.includes('전원 꺼짐'));assert.ok(html.includes('전원과 관계없이 저장본 유지'));assert.ok(html.includes('나의 첫 문서'));assert.ok(html.includes('비어 있음'));assert.ok(!html.includes('data-scene-token='));
    assert.ok(storage.includes('수정한 문서'));assert.ok(storage.includes('저장한 내용은 전원이 꺼져도 남아요.'));
    const memory=renderIntro(at('memory',12),{selected:'memory'});assert.ok(memory.includes('전원을 꺼서 자료와 명령이 모두 사라졌어요.'));assert.ok(!memory.includes('osi-program-strip'));
});

test('power on still has empty RAM until the separate load stage copies the saved disk document',()=>{
    const powered=at('disk',6),waiting=renderIntro(powered,{selected:'memory'});assert.equal(powered.state.power,true);assert.equal(powered.state.ram.document,null);assert.ok(!waiting.includes('data-scene-token='));assert.ok(waiting.includes('다음: 저장한 문서를 RAM으로 불러오기'));
    const loaded=at('disk',7),html=renderIntro(loaded,{selected:'memory'});assert.equal(loaded.state.ram.document,loaded.state.disk.document);assert.ok(html.includes('data-from="storage" data-to="memory"'));assert.ok(html.includes('>나의 첫 문서</b>'));
});

test('completion displays the true output while saving remains a separate optional operation',()=>{
    const flow=at('flow',13),html=renderIntro(flow,{selected:'output'});assert.equal(flow.state.output.value,150);assert.equal(flow.state.disk.document,null);assert.ok(html.includes('<b>150</b>'));assert.ok(html.includes('끝 · 이 예제를 마쳤어요'));assert.ok(html.includes('화면에 보이는 것과 디스크에 저장하는 것은 달라요.'));
    const disk=at('disk',8);assert.equal(disk.state.output.value,'나의 첫 문서');assert.ok(renderIntro(disk,{selected:'output'}).includes('나의 첫 문서'));
});

test('all selected-device layouts retain exactly one matching source and final for actual device transfers',()=>{
    for(const example of INTRO_EXAMPLES){const session=new IntroSession({example:example.id});for(let cursor=0;cursor<=session.view().end;cursor++){
        const v=session.goto(cursor),transfer=cursor>0&&devices.includes(v.step.from)&&devices.includes(v.step.to)&&v.step.from!==v.step.to&&v.step.token!==null;
        for(const selected of ['system',...devices]){const html=renderIntro(v,{selected});assert.equal(count(html,'data-scene-token="intro-transfer"'),transfer?1:0,`${example.id}/${cursor}/${selected}`);assert.equal(count(html,'data-scene-final="intro-transfer"'),transfer?1:0,`${example.id}/${cursor}/${selected}`);if(transfer){assert.ok(html.includes(`data-scene-source="${v.step.from}"`));assert.ok(html.includes(`data-scene-target="${v.step.to}"`));}assert.ok(!/\bPC\b|\bMAR\b|\bMBR\b|마이크로|페이지|주소|[0-9]틱/.test(html));}
    }}
});

test('renders are deterministic and preserve frozen model views for every example and stage',()=>{
    for(const example of INTRO_EXAMPLES){const session=new IntroSession({example:example.id});for(let cursor=0;cursor<=session.view().end;cursor++){
        const v=freeze(session.goto(cursor)),before=JSON.stringify(v);for(const selected of ['system',...devices]){const first=renderIntro(v,{selected});assert.equal(renderIntro(v,{selected}),first);assert.equal(JSON.stringify(v),before);assert.ok(first.includes(`data-scene-key="intro-${example.id}${example.id==='flow'?'-5_3_10-multiply_multiply-left':''}-${cursor}-${v.step.operation}"`));}
    }}
});

test('authored labels and real transferred values are escaped and unknown device selection returns to the whole diagram',()=>{
    const v=at('disk',1);v.step.reason='<script>reason</script>';v.step.token='<img src=x onerror=alert(1)>';v.state.ram.document='<b>문서</b>';v.state.input.values[0]='<svg onload=alert(1)>';
    for(const selected of ['system',...devices]){const html=renderIntro(v,{selected});assert.ok(!html.includes('<script>'));assert.ok(!html.includes('<img'));assert.ok(!html.includes('<svg onload'));assert.ok(!html.includes('<b>문서</b>'));assert.ok(html.includes('&lt;img'));}
    assert.ok(renderIntro(v,{selected:'<script>bad</script>'}).includes('data-intro-selected="system"'));
});


test('CPU waiting is a state rather than a third part, and power off is labeled consistently',()=>{
    const initial=renderIntro(at('cpu',0),{selected:'cpu'});assert.ok(initial.includes('명령 대기'));assert.ok(!initial.includes('대기 부분'));assert.ok(initial.includes('제어 부분'));assert.ok(initial.includes('연산 부분'));
    const off=renderIntro(at('memory',12),{selected:'cpu'});assert.ok(off.includes('전원 꺼짐'));assert.ok(!off.includes('다음 명령 대기'));assert.ok(!off.includes('계산할 값 대기'));assert.ok(!renderIntro(at('flow',0)).includes('osi-map-caption'));
});


test('diagram wires meet the wider shared card boundaries while keeping the vertical RAM routes fixed',()=>{
    const html=renderIntro(at('flow',0));for(const path of ['M280 300 H330','M670 300 H720','M490 228 V144','M510 144 V228','M510 372 V456','M490 456 V372'])assert.ok(html.includes(`d="${path}"`));
    assert.ok(!html.includes('M240 300 H400'));assert.ok(!html.includes('M600 300 H760'));
});

test('RAM transfer ghosts explicitly retain the actual unchanged original rather than imply removal',()=>{
    for(const [example,cursor] of [['flow',4],['flow',5],['flow',13],['disk',2]]){const v=at(example,cursor);assert.equal(v.step.from,'memory');assert.deepEqual(v.step.before.ram,v.state.ram);assert.ok(renderIntro(v).includes('전달 전 · RAM 원본 유지'));assert.ok(renderIntro(v,{selected:'memory'}).includes('전달 전 · RAM 원본 유지'));}
    assert.ok(!renderIntro(at('flow',1)).includes('RAM 원본 유지'));
});


test('only the full-flow lesson displays editable current inputs without a premature result',()=>{
    const v=new IntroSession({example:'flow',values:[2,4,6]}).view(),html=renderIntro(v),bar=renderIntroSource(v,{full:true});
    assert.ok(html.includes('aria-label="현재 식 (2 × 4) × 6"'));assert.equal(count(html,'data-action="intro-inputs"'),1);for(const [slot,value] of [['a',2],['b',4],['c',6]])assert.ok(new RegExp(`data-expression-slot="${slot}"[^>]*>${value}</b>`).test(bar));assert.ok(!bar.includes('48'));assert.ok(!bar.includes('= 8'));assert.ok(!html.includes('48'));
    for(const example of ['cpu','memory','disk'])assert.ok(!renderIntro(at(example,0)).includes('data-action="intro-inputs"'));
});

test('custom inputs stay truthful through every transfer and selected-device layout without state mutation',()=>{
    const session=new IntroSession({example:'flow',values:[2,4,6]});
    for(let cursor=0;cursor<=session.view().end;cursor++){
        const v=freeze(session.goto(cursor)),before=JSON.stringify(v),transfer=cursor>0&&v.step.from!==v.step.to&&devices.includes(v.step.from)&&devices.includes(v.step.to);
        for(const selected of ['system',...devices]){const html=renderIntro(v,{selected});assert.ok(html.includes('현재 식 (2 × 4) × 6'));assert.ok(html.includes(`data-scene-key="intro-flow-2_4_6-multiply_multiply-left-${cursor}-${v.step.operation}"`));assert.equal(count(html,'data-scene-token="intro-transfer"'),transfer?1:0);
            if(transfer){assert.ok(html.includes(`data-scene-source="${v.step.from}"`));assert.ok(html.includes(`data-scene-target="${v.step.to}"`));assert.ok(html.includes(`<b>${v.step.token}</b>`));}
            if(transfer&&v.step.from==='memory'){assert.deepEqual(v.step.before.ram,v.state.ram);assert.ok(html.includes('전달 전 · RAM 원본 유지'));}
            assert.equal(JSON.stringify(v),before);
        }
    }
});

test('custom flow computes 2×4=8 and then 8×6=48 before writing and outputting the actual result',()=>{
    const session=new IntroSession({example:'flow',values:[2,4,6]}),first=session.goto(6);assert.equal(first.state.cpu.result,8);assert.equal(first.state.ram.intermediate,null);assert.ok(renderIntro(first,{selected:'cpu'}).includes('2 × 4 = 8'));
    const stored=session.goto(7);assert.equal(stored.state.ram.intermediate,8);assert.ok(renderIntro(stored,{selected:'memory'}).includes('<b>8</b>'));
    const second=session.goto(10);assert.equal(second.state.cpu.result,48);assert.equal(second.state.ram.result,null);assert.ok(renderIntro(second,{selected:'cpu'}).includes('8 × 6 = 48'));
    const final=session.goto(13);assert.equal(final.state.ram.result,48);assert.equal(final.state.output.value,48);assert.equal(final.state.disk.document,null);assert.ok(renderIntro(final,{selected:'output'}).includes('<b>48</b>'));
});

test('flow scene keys distinguish changed input values at the same stage and stay deterministic on rewind',()=>{
    const session=new IntroSession({example:'flow',values:[2,4,6]}),first=session.goto(7),html=renderIntro(first),changed=renderIntro(new IntroSession({example:'flow',values:[3,4,6],cursor:7}).view());
    assert.ok(html.includes('data-scene-key="intro-flow-2_4_6-multiply_multiply-left-7-write"'));assert.ok(changed.includes('data-scene-key="intro-flow-3_4_6-multiply_multiply-left-7-write"'));session.goto(13);session.goto(7);assert.equal(renderIntro(session.view()),html);
});

test('legacy views without definition values recover the actual three inputs and keep matching scene identity',()=>{
    for(const values of [[5,3,10],[2,4,6],[-999,0,999]]){const v=new IntroSession({example:'flow',values,cursor:5}).view(),current=renderIntro(v);delete v.definition.values;const legacy=renderIntro(v);assert.equal(legacy,current);assert.ok(legacy.includes(`현재 식 (${values[0]} × ${values[1]}) × ${values[2]}`));}
    const v=new IntroSession({example:'flow',values:[2,4,6]}).view();v.definition.values=['<script>',4,6];const html=renderIntro(v);assert.ok(html.includes('현재 식 (2 × 4) × 6'));assert.ok(!html.includes('<script>'));
});

test('zero and signed input values remain visible and calculations are not replaced by stale defaults',()=>{
    const session=new IntroSession({example:'flow',values:[-999,0,999]}),initial=renderIntro(session.view());assert.ok(new RegExp('data-expression-slot="a"[^>]*>-999</b>').test(initial));assert.ok(new RegExp('data-expression-slot="b"[^>]*>0</b>').test(initial));assert.ok(new RegExp('data-expression-slot="c"[^>]*>999</b>').test(initial));
    const final=session.goto(13);assert.equal(final.state.ram.intermediate,0);assert.equal(final.state.output.value,0);assert.ok(renderIntro(final,{selected:'output'}).includes('<b>0</b>'));assert.ok(!renderIntro(final).includes('현재 식 (5 × 3) × 10'));
});


const primary=(value,exact)=>introNumber(value,exact).split(' ≈ ')[0];
const operationResult=(operation,left,right)=>operation==='add'?left+right:operation==='subtract'?left-right:operation==='multiply'?left*right:left/right;

test('all sixteen operation pairs show ordered configuration, actual CPU arithmetic, RAM, and final output',()=>{
    const keys=new Set();
    for(const first of Object.keys(INTRO_OPERATIONS))for(const second of Object.keys(INTRO_OPERATIONS)){
        const session=new IntroSession({example:'flow',values:[8,2,3],operations:[first,second]}),initial=session.view(),configured=renderIntro(initial),firstSymbol=INTRO_OPERATIONS[first].symbol,secondSymbol=INTRO_OPERATIONS[second].symbol;
        assert.ok(configured.includes(`현재 식 (8 ${firstSymbol} 2) ${secondSymbol} 3`));assert.ok(configured.includes(initial.definition.orderReason));assert.ok(configured.includes('osi-expression-first'));assert.ok(configured.includes('data-action="intro-inputs"'));keys.add(configured.match(/data-scene-key="([^"]+)"/)[1]);
        const firstStep=session.goto(6);assert.equal(firstStep.state.cpu.result,operationResult(first,8,2));assert.ok(renderIntro(firstStep,{selected:'cpu'}).includes(`8 ${firstSymbol} 2 = ${primary(firstStep.state.cpu.result,firstStep.state.exact.cpu.result)}`));
        const stored=session.goto(7);assert.equal(stored.state.ram.intermediate,firstStep.state.cpu.result);assert.ok(renderIntro(stored,{selected:'memory'}).includes(`>${primary(stored.state.ram.intermediate,stored.state.exact.ram.intermediate)}</b>`));
        const computed=session.goto(10),expected=operationResult(second,operationResult(first,8,2),3);assert.equal(computed.state.cpu.result,expected);assert.ok(renderIntro(computed,{selected:'cpu'}).includes(`${primary(computed.state.cpu.left,computed.state.exact.cpu.left)} ${secondSymbol} 3 = ${primary(computed.state.cpu.result,computed.state.exact.cpu.result)}`));
        const result=session.goto(13);assert.equal(result.state.output.value,expected);assert.ok(renderIntro(result,{selected:'output'}).includes(`>${primary(result.state.output.value,result.state.exact.output)}</b>`));assert.equal(result.state.disk.document,null);
    }
    assert.equal(keys.size,16);
});

test('mixed addition then multiplication explicitly evaluates the parenthesized first stage',()=>{
    const session=new IntroSession({example:'flow',values:[2,4,6],operations:['add','multiply']}),initial=renderIntro(session.view());assert.ok(initial.includes('현재 식 (2 + 4) × 6'));assert.ok(!initial.includes('36'));
    const first=session.goto(6);assert.equal(first.state.cpu.result,6);assert.ok(renderIntro(first,{selected:'cpu'}).includes('2 + 4 = 6'));
    const last=session.goto(13);assert.equal(last.state.output.value,36);assert.ok(renderIntro(last,{selected:'output'}).includes('<b>36</b>'));
});

test('repeating fractional values stay exact through RAM, re-reading, CPU arithmetic and output',()=>{
    const session=new IntroSession({example:'flow',values:[1,3,1],operations:['divide','add']});
    const stored=session.goto(7),ram=renderIntro(stored,{selected:'memory'});assert.deepEqual(stored.state.exact.ram.intermediate,{numerator:1,denominator:3});assert.ok(ram.includes('>1/3</b>'));assert.ok(ram.includes('≈ 0.33333333'));
    const read=session.goto(9),readMap=renderIntro(read),readFocus=renderIntro(read,{selected:'cpu'});assert.ok(readMap.includes('<b>1/3 · 1</b>'));assert.ok(readFocus.includes('1/3 ≈ 0.33333333 · 1'));assert.ok(readMap.includes('RAM 원본 유지'));
    const computed=session.goto(10),cpu=renderIntro(computed,{selected:'cpu'});assert.ok(cpu.includes('1/3 + 1 = 4/3'));assert.ok(cpu.includes('≈ 1.33333333'));
    const output=session.goto(13);assert.deepEqual(output.state.exact.output,{numerator:4,denominator:3});assert.ok(renderIntro(output,{selected:'output'}).includes('>4/3</b>'));
    for(let cursor=0;cursor<=session.view().end;cursor++)for(const selected of ['system',...devices]){const html=renderIntro(session.goto(cursor),{selected});assert.ok(!html.includes('0.3333333333333333'));assert.ok(!html.includes('1.3333333333333333'));}
});

test('terminating decimal results are exact decimals rather than binary floating-point artifacts',()=>{
    const session=new IntroSession({example:'flow',values:[1,8,0],operations:['divide','add']}),first=session.goto(6);assert.ok(renderIntro(first,{selected:'cpu'}).includes('1 ÷ 8 = 0.125'));
    const final=session.goto(13),html=renderIntro(final,{selected:'output'});assert.ok(html.includes('<b>0.125</b>'));assert.ok(!html.includes('≈'));
});

test('division by zero at either calculation stops visibly without result, RAM write or invented transfer',()=>{
    for(const [values,operations,end] of [[[1,0,5],['divide','add'],6],[[1,3,0],['divide','divide'],10]]){
        const session=new IntroSession({example:'flow',values,operations}),v=session.goto(end),before=JSON.stringify(v);assert.equal(v.end,end);assert.equal(v.state.status,'fault');assert.equal(v.state.cpu.result,null);assert.equal(v.state.ram.result,null);assert.equal(v.state.output.value,null);
        for(const selected of ['system',...devices]){const html=renderIntro(v,{selected});assert.ok(html.includes('role="alert"'));assert.ok(html.includes('0으로 나눌 수 없어'));assert.ok(html.includes('오류로 멈춤'));assert.ok(!html.includes('끝 · 이 예제를 마쳤어요'));assert.ok(!html.includes('data-scene-token='));assert.ok(!html.includes('= Infinity'));assert.ok(!html.includes('= NaN'));}assert.equal(JSON.stringify(v),before);
        const failed=renderIntro(v,{selected:'cpu'});session.previous();assert.equal(session.view().state.fault,null);session.step();assert.equal(renderIntro(session.view(),{selected:'cpu'}),failed);
    }
});

test('legacy missing operations and exact metadata render safely with original multiplication defaults',()=>{
    const v=at('flow',7),current=renderIntro(v);delete v.definition.operations;delete v.state.exact;delete v.step.before.exact;delete v.step.after.exact;delete v.step.exact;
    assert.equal(renderIntro(v),current);assert.ok(renderIntro(v).includes('현재 식 (5 × 3) × 10'));
    const decimal=at('flow',8);delete decimal.state.exact;delete decimal.step.before.exact;delete decimal.step.after.exact;decimal.state.ram.intermediate=0.30000000000000004;decimal.step.before.ram.intermediate=0.30000000000000004;const html=renderIntro(decimal,{selected:'memory'});assert.ok(html.includes('<b>0.3</b>'));assert.ok(!html.includes('0.30000000000000004'));
});

test('operation-specific scene keys remain distinct and deterministic for the same input and stage',()=>{
    const a=new IntroSession({example:'flow',values:[2,4,6],operations:['add','multiply'],cursor:7}),b=new IntroSession({example:'flow',values:[2,4,6],operations:['multiply','add'],cursor:7}),first=renderIntro(a.view());
    assert.ok(first.includes('intro-flow-2_4_6-add_multiply-left-7-write'));assert.ok(renderIntro(b.view()).includes('intro-flow-2_4_6-multiply_add-left-7-write'));a.goto(0);a.goto(7);assert.equal(renderIntro(a.view()),first);
});


const branchPanel=(html,name)=>html.split('<article class="osi-comparison-panel"').slice(1).map(part=>part.split('</article>')[0]).find(part=>part.includes(`data-branch-name="${name}"`));
const comparedValue=(panel,key)=>panel.match(new RegExp(`data-comparison-value="${key}"[^>]*>[\\s\\S]*?<b[^>]*>([^<]+)</b>`))?.[1];

test('single-flow grouping remains truthful in the inspector with settings and comparison accessible',()=>{
    const left=new IntroSession({example:'flow',values:[2,4,6],operations:['add','multiply'],grouping:'left'}).view(),right=new IntroSession({example:'flow',values:[2,4,6],operations:['add','multiply'],grouping:'right'}).view();
    const a=renderIntro(left),b=renderIntro(right);assert.ok(a.includes('현재 식 (2 + 4) × 6'));assert.ok(b.includes('현재 식 2 + (4 × 6)'));assert.ok(b.includes('osi-expression-first'));assert.ok(b.includes('data-expression-slot="b"'));assert.ok(b.includes('data-expression-operation="1"'));
    for(const html of [a,b]){assert.equal(count(html,'data-action="intro-grouping"'),0);assert.equal(count(html,'data-action="intro-inputs"'),1);assert.equal(count(html,'data-action="intro-compare"'),1);assert.ok(html.includes('aria-label="수식·변수 바꾸기"'));}
    const first=new IntroSession({example:'flow',values:[2,4,6],operations:['add','multiply'],grouping:'right',cursor:6}).view();assert.ok(renderIntro(first,{selected:'cpu'}).includes('4 × 6 = 24'));
    const result=new IntroSession({example:'flow',values:[2,4,6],operations:['add','multiply'],grouping:'right',cursor:13}).view();assert.ok(renderIntro(result,{selected:'output'}).includes('<b>26</b>'));
});

test('grouping distinguishes otherwise identical scene keys and missing legacy grouping remains left',()=>{
    const left=new IntroSession({example:'flow',values:[2,3,4],grouping:'left',cursor:5}).view(),right=new IntroSession({example:'flow',values:[2,3,4],grouping:'right',cursor:5}).view();
    assert.ok(renderIntro(left).includes('intro-flow-2_3_4-multiply_multiply-left-5-read'));assert.ok(renderIntro(right).includes('intro-flow-2_3_4-multiply_multiply-right-5-read'));
    const html=renderIntro(left);delete left.definition.grouping;assert.equal(renderIntro(left),html);
});

test('comparison renders shared controls once, two scoped scenes, and mobile branch selection metadata',()=>{
    const c=new IntroComparison({values:[2,4,6],operations:['add','multiply'],cursor:5}),html=renderIntroComparison(c.view(),{selected:'cpu',branch:'right'});
    assert.equal(count(html,'class="osi-focus-tabs"'),0);assert.equal(count(html,'class="osi-device-nav"'),1);assert.equal(count(html,'data-action="intro-inputs"'),1);assert.equal(count(html,'data-action="intro-compare"'),1);assert.equal(count(html,'data-action="intro-grouping"'),0);assert.equal(count(html,'data-action="intro-branch"'),2);assert.equal(count(html,'data-beginner-scene="intro"'),2);
    assert.ok(html.includes('data-show-branch="right"'));assert.ok(html.includes('data-branch="a" data-branch-name="left"'));assert.ok(html.includes('data-branch="b" data-branch-name="right"'));assert.ok(html.includes('공유 학습 단계 5 / 13'));assert.ok(!html.includes('class="osi-map"'));assert.ok(html.includes('비교 닫기'));
    for(const name of ['left','right']){const panel=branchPanel(html,name);assert.equal(count(panel,'data-scene-token="intro-transfer"'),1);assert.equal(count(panel,'data-scene-final="intro-transfer"'),1);assert.ok(panel.includes('data-scene-source="memory"'));assert.ok(panel.includes('data-scene-target="cpu"'));}
});

test('comparison keeps intermediate values, second operand reads, CPU results and RAM writes visible at their actual stages',()=>{
    const c=new IntroComparison({values:[2,4,6],operations:['add','multiply']});
    let html=renderIntroComparison(c.goto(7));assert.equal(comparedValue(branchPanel(html,'left'),'intermediate'),'6');assert.equal(comparedValue(branchPanel(html,'right'),'intermediate'),'24');assert.equal(comparedValue(branchPanel(html,'left'),'result'),'—');
    html=renderIntroComparison(c.goto(9));assert.ok(branchPanel(html,'left').includes('<b>6 · 6</b>'));assert.ok(branchPanel(html,'right').includes('<b>2 · 24</b>'));
    html=renderIntroComparison(c.goto(10));assert.ok(branchPanel(html,'left').includes('6 × 6 = 36'));assert.ok(branchPanel(html,'right').includes('2 + 24 = 26'));assert.equal(count(html,'data-scene-token='),0);assert.equal(comparedValue(branchPanel(html,'left'),'result'),'—');
    html=renderIntroComparison(c.goto(11));assert.equal(comparedValue(branchPanel(html,'left'),'result'),'36');assert.equal(comparedValue(branchPanel(html,'right'),'result'),'26');assert.equal(comparedValue(branchPanel(html,'left'),'output'),'—');
    html=renderIntroComparison(c.goto(13));assert.equal(comparedValue(branchPanel(html,'left'),'output'),'36');assert.equal(comparedValue(branchPanel(html,'right'),'output'),'26');
});

test('a faulted comparison branch stays at its true stopped stage while the other continues on the shared clock',()=>{
    const c=new IntroComparison({values:[1,0,2],operations:['divide','add']}),v=c.goto(9),html=renderIntroComparison(v);assert.equal(v.left.cursor,6);assert.equal(v.right.cursor,9);
    const stopped=branchPanel(html,'left'),running=branchPanel(html,'right');assert.ok(html.includes('공유 학습 단계 9 / 13'));assert.ok(stopped.includes('6단계에서 계산 중단 · 이후 진행 없음'));assert.ok(stopped.includes('data-scene-time="6"'));assert.equal(count(stopped,'data-scene-token='),0);assert.equal(count(running,'data-scene-token='),1);assert.ok(running.includes('실제 학습 단계 9 / 13'));
    const earlier=branchPanel(renderIntroComparison(c.goto(8)),'left');assert.equal(earlier,stopped);
    const final=renderIntroComparison(c.goto(13));assert.equal(comparedValue(branchPanel(final,'left'),'output'),'—');assert.equal(comparedValue(branchPanel(final,'right'),'output'),'0.5');
    const other=new IntroComparison({values:[1,2,-2],operations:['divide','add']}),reversed=renderIntroComparison(other.goto(11));assert.ok(branchPanel(reversed,'right').includes('10단계에서 계산 중단'));assert.equal(count(branchPanel(reversed,'right'),'data-scene-token='),0);assert.equal(count(branchPanel(reversed,'left'),'data-scene-token='),1);
});

test('comparison preserves exact fractions and terminating decimals across distinct grouping outputs',()=>{
    const c=new IntroComparison({values:[1,3,1],operations:['divide','add']}),html=renderIntroComparison(c.goto(13),{selected:'output'});
    assert.equal(comparedValue(branchPanel(html,'left'),'output'),'4/3');assert.equal(comparedValue(branchPanel(html,'right'),'output'),'0.25');assert.ok(branchPanel(html,'left').includes('≈ 1.33333333'));assert.ok(!html.includes('1.3333333333333333'));
});

test('every operation-pair comparison remains deterministic, read-only and truthful about transfer anchors',()=>{
    for(const a of Object.keys(INTRO_OPERATIONS))for(const b of Object.keys(INTRO_OPERATIONS)){
        const c=new IntroComparison({values:[8,2,3],operations:[a,b]});
        for(const cursor of [0,5,6,7,9,10,11,13]){const v=freeze(c.goto(cursor)),before=JSON.stringify(v);for(const selected of ['system','cpu','memory']){const html=renderIntroComparison(v,{selected,branch:'right'});assert.equal(renderIntroComparison(v,{selected,branch:'right'}),html);for(const name of ['left','right']){const panel=branchPanel(html,name),model=v[name],transfer=model.cursor>0&&!model.state.fault&&model.step.from!==model.step.to&&model.step.token!==null;assert.equal(count(panel,'data-scene-token="intro-transfer"'),transfer?1:0);assert.equal(count(panel,'data-scene-final="intro-transfer"'),transfer?1:0);assert.ok(panel.includes(`data-scene-time="${model.cursor}"`));}assert.equal(JSON.stringify(v),before);}}
    }
});


test('comparison navigation offers only the three mini-board roles while preserving the actual input source',()=>{
    const c=new IntroComparison({values:[2,4,6],operations:['add','multiply'],cursor:1}),html=renderIntroComparison(c.view()),nav=html.split('<nav class="osi-device-nav"')[1].split('</nav>')[0];
    for(const id of ['cpu','memory','output'])assert.ok(nav.includes(`data-device="${id}"`));for(const id of ['input','storage'])assert.ok(!nav.includes(`data-device="${id}"`));assert.ok(html.includes('data-scene-source="input"'));assert.equal(count(html,'data-scene-source="input"'),2);
    const single=renderIntro(c.view().left).split('<nav class="osi-device-nav"')[1].split('</nav>')[0];for(const id of devices)assert.ok(single.includes(`data-device="${id}"`));
});


const originalFormula=html=>html.split('data-expression-phase=')[1]?.split('</div>')[0]??'';
const expressionSlotClass=(html,slot)=>html.match(new RegExp(`data-expression-slot="${slot}" class="([^"]*)"`))?.[1]??'';
const expressionOperationClass=(html,index)=>html.match(new RegExp(`data-expression-operation="${index}" class="([^"]*)"`))?.[1]??'';

test('no-parentheses inspector preserves precedence while grouping configuration is reached through settings',()=>{
    const session=new IntroSession({example:'flow',values:[2,4,6],operations:['add','multiply'],grouping:'none'}),html=renderIntro(session.view()),bar=renderIntroSource(session.view(),{full:true});
    assert.ok(html.includes('현재 식 2 + 4 × 6'));assert.ok(!bar.includes('osi-expression-first'));assert.equal(count(html,'data-action="intro-grouping"'),0);assert.equal(count(html,'data-action="intro-inputs"'),1);assert.ok(bar.includes(session.view().definition.orderReason));assert.ok(html.includes('data-action="intro-compare"'));
    const first=session.goto(6);assert.deepEqual(first.definition.order,[1,0]);assert.ok(renderIntro(first,{selected:'cpu'}).includes('4 × 6 = 24'));const second=session.goto(10);assert.ok(renderIntro(second,{selected:'cpu'}).includes('2 + 24 = 26'));
    assert.ok(renderIntro(at('flow',0)).includes('data-action="intro-inputs"'));
});

test('current expression highlights only the model-selected inputs and operator with accessible phase text',()=>{
    const session=new IntroSession({example:'flow',values:[2,4,6],operations:['add','multiply'],grouping:'none'}),input=renderIntro(session.goto(2));assert.ok(expressionSlotClass(input,'b').includes('is-expression-current'));assert.ok(!expressionSlotClass(input,'a').includes('is-expression-current'));assert.ok(!expressionOperationClass(input,0).includes('is-expression-current'));assert.ok(input.includes('입력 · 둘째 수'));
    for(const [cursor,phase,caption] of [[4,'control','명령 확인'],[5,'read','자료 읽기'],[6,'compute','계산'],[7,'write','RAM 기록']]){const v=session.goto(cursor),html=renderIntro(v);assert.equal(v.step.focus.operationIndex,1);assert.ok(expressionOperationClass(html,1).includes('is-expression-current'));assert.ok(!expressionOperationClass(html,0).includes('is-expression-current'));for(const slot of ['b','c'])assert.ok(expressionSlotClass(html,slot).includes('is-expression-current'));assert.ok(html.includes(`data-expression-phase="${phase}"`));assert.ok(html.includes(caption));assert.ok(html.includes('role="img" aria-label="원식 2 + 4 × 6;'));
    }
    const written=renderIntro(session.goto(7),{selected:'memory'});assert.ok(written.includes('data-focus-result="intermediate"'));assert.ok(written.includes('RAM 중간값에 기록'));assert.ok(written.includes('현재 연산'));
});

test('the second calculation marks reused original terms and the actual intermediate value separately',()=>{
    const session=new IntroSession({example:'flow',values:[2,4,6],operations:['add','multiply'],grouping:'none'}),v=session.goto(9),html=renderIntro(v,{selected:'cpu'});assert.deepEqual(v.step.focus.operandSlots,['a','intermediate']);
    assert.ok(expressionSlotClass(html,'a').includes('is-expression-current'));assert.ok(expressionOperationClass(html,0).includes('is-expression-current'));for(const slot of ['b','c'])assert.ok(expressionSlotClass(html,slot).includes('is-expression-reused'));assert.ok(expressionOperationClass(html,1).includes('is-expression-reused'));
    assert.ok(html.includes('중간값 재사용: <strong title="24">24</strong>'));assert.ok(html.includes('<b>2 · 24</b>'));assert.ok(html.includes('자료 읽기 · 중간값 재사용'));assert.ok(html.includes('RAM 원본 유지'));
    const computed=renderIntro(session.goto(10),{selected:'cpu'});assert.ok(computed.includes('2 + 24 = 26'));assert.ok(!computed.includes('data-expression-result="result"'));
    const written=renderIntro(session.goto(11),{selected:'memory'});assert.ok(written.includes('data-focus-result="result"'));assert.ok(written.includes('RAM 결과에 기록'));
});

test('output preparation and display have distinct focus captions and do not invent another arithmetic target',()=>{
    const session=new IntroSession({example:'flow',values:[2,4,6],operations:['add','multiply'],grouping:'none'}),prepare=renderIntro(session.goto(12));assert.ok(prepare.includes('출력 준비'));assert.ok(prepare.includes('출력할 결과'));for(const index of [0,1])assert.ok(!expressionOperationClass(prepare,index).includes('is-expression-current'));
    const shown=renderIntro(session.goto(13),{selected:'output'});assert.ok(shown.includes('화면 출력'));assert.ok(shown.includes('data-expression-phase="output"'));assert.ok(shown.includes('data-expression-result="result"'));
});

test('equal precedence without parentheses keeps left-to-right computation and focus identity',()=>{
    for(const [operations,expected] of [[['divide','multiply'],4],[['subtract','add'],6]]){const session=new IntroSession({example:'flow',values:[8,4,2],operations,grouping:'none'}),first=session.goto(6);assert.deepEqual(first.definition.order,[0,1]);assert.equal(first.step.focus.operationIndex,0);assert.ok(expressionOperationClass(renderIntro(first),0).includes('is-expression-current'));assert.equal(session.goto(13).state.output.value,expected);}
});

test('comparison titles reflect actual grouping slots with configuration available through shared settings',()=>{
    for(const grouped of ['left','right']){const c=new IntroComparison({values:[2,4,6],operations:['add','multiply'],groupings:['none',grouped],cursor:5}),v=c.view(),html=renderIntroComparison(v,{branch:'right'}),a=branchPanel(html,'left'),b=branchPanel(html,'right');
        assert.ok(a.includes('A · 괄호 없음'));assert.ok(b.includes(grouped==='left'?'B · 왼쪽 괄호':'B · 오른쪽 괄호'));assert.ok(html.includes('data-branch-name="left" aria-pressed="false">A · 괄호 없음'));assert.ok(html.includes('data-show-branch="right"'));assert.equal(count(html,'data-action="intro-comparison-grouping"'),0);assert.equal(count(html,'data-action="intro-inputs"'),1);assert.equal(count(html,'data-action="intro-grouping"'),0);
        assert.equal(v.left.definition.grouping,'none');assert.equal(v.right.definition.grouping,grouped);assert.ok(a.includes(`data-scene-key="intro-flow-2_4_6-add_multiply-none-5-read"`));assert.equal(count(a,'data-scene-token="intro-transfer"'),1);assert.equal(count(b,'data-scene-token="intro-transfer"'),1);
    }
    assert.equal(count(renderIntroComparison(new IntroComparison().view()),'data-action="intro-comparison-grouping"'),0);
});

test('no-parentheses versus left-parentheses comparison shows different highlighted reads and actual middle values',()=>{
    const c=new IntroComparison({values:[2,4,6],operations:['add','multiply'],groupings:['none','left']}),read=renderIntroComparison(c.goto(5));assert.ok(expressionOperationClass(branchPanel(read,'left'),1).includes('is-expression-current'));assert.ok(expressionOperationClass(branchPanel(read,'right'),0).includes('is-expression-current'));assert.ok(branchPanel(read,'left').includes('<b>4 · 6</b>'));assert.ok(branchPanel(read,'right').includes('<b>2 · 4</b>'));
    const middle=renderIntroComparison(c.goto(7));assert.equal(comparedValue(branchPanel(middle,'left'),'intermediate'),'24');assert.equal(comparedValue(branchPanel(middle,'right'),'intermediate'),'6');
    const next=renderIntroComparison(c.goto(9));assert.ok(branchPanel(next,'left').includes('<b>2 · 24</b>'));assert.ok(branchPanel(next,'right').includes('<b>6 · 6</b>'));const result=renderIntroComparison(c.goto(13));assert.equal(comparedValue(branchPanel(result,'left'),'output'),'26');assert.equal(comparedValue(branchPanel(result,'right'),'output'),'36');
});

test('fault focus remains at the failed operation while the other actual grouping continues',()=>{
    const c=new IntroComparison({values:[1,0,2],operations:['divide','add'],groupings:['none','right']}),v=c.goto(9),html=renderIntroComparison(v),failed=branchPanel(html,'left'),other=branchPanel(html,'right');assert.equal(v.left.cursor,6);assert.equal(v.left.step.focus.phase,'compute');assert.ok(failed.includes('data-expression-phase="compute"'));assert.ok(expressionOperationClass(failed,0).includes('is-expression-current'));assert.ok(failed.includes('6단계에서 계산 중단'));assert.equal(count(failed,'data-scene-token='),0);assert.equal(v.right.cursor,9);assert.ok(other.includes('data-expression-phase="read"'));assert.equal(count(other,'data-scene-token='),1);
});

test('legacy views lacking focus and order metadata keep real values without inventing an original-operation highlight',()=>{
    const v=at('flow',9);delete v.step.focus;delete v.definition.order;delete v.definition.orderReason;const before=JSON.stringify(v),html=renderIntro(v,{selected:'cpu'});assert.ok(html.includes('<b>15 · 10</b>'));for(const index of [0,1])assert.ok(!expressionOperationClass(html,index).includes('is-expression-current'));assert.equal(JSON.stringify(v),before);
});

test('all grouping and operation focus projections preserve frozen states and use the recorded operator identity',()=>{
    for(const grouping of ['none','left','right'])for(const first of Object.keys(INTRO_OPERATIONS))for(const second of Object.keys(INTRO_OPERATIONS)){
        const session=new IntroSession({example:'flow',values:[8,4,2],operations:[first,second],grouping});for(const cursor of [1,4,5,6,7,8,9,10,11,12,13]){const v=freeze(session.goto(cursor)),before=JSON.stringify(v),html=renderIntro(v,{selected:'cpu'});assert.equal(renderIntro(v,{selected:'cpu'}),html);assert.equal(JSON.stringify(v),before);for(const index of [0,1])assert.equal(expressionOperationClass(html,index).includes('is-expression-current'),v.step.focus.operationIndex===index);for(const slot of ['a','b','c'])if(v.step.focus.operandSlots.includes(slot))assert.ok(expressionSlotClass(html,slot).includes('is-expression-current'));assert.ok(!html.includes('NaN'));assert.ok(!html.includes('Infinity'));}
    }
});


const expressionView=(source,cursor=0)=>new IntroSession({example:'flow',expression:source,cursor}).view();
const decodeText=text=>text.replace(/<[^>]*>/g,'').replace(/&lt;/g,'<').replace(/&gt;/g,'>').replace(/&quot;/g,'"').replace(/&#39;/g,"'").replace(/&amp;/g,'&');
const sourceCode=html=>html.match(/<code class="osi-source-code" data-source-expression>([\s\S]*?)<\/code>/)?.[1]??'';
const sourceParts=html=>[...sourceCode(html).matchAll(/<span data-source-start="(\d+)" data-source-end="(\d+)" class="([^"]*)">([\s\S]*?)<\/span>/g)].map(match=>({start:Number(match[1]),end:Number(match[2]),className:match[3],text:decodeText(match[4])}));

test('free-expression input preserves the complete original whitespace and hides all legacy grouping controls',()=>{
    const source='  ((2 + 4) *\n (6 - (3 + 1))) / 2  ',v=expressionView(source),html=renderIntro(v);
    assert.equal(v.definition.expressionMode,true);assert.equal(decodeText(sourceCode(html)),source);assert.ok(html.includes('수식·변수 바꾸기'));assert.ok(html.includes('다른 식과 비교'));assert.equal(count(html,'data-action="intro-grouping"'),0);assert.equal(count(html,'data-action="intro-comparison-grouping"'),0);assert.ok(html.includes('data-intro-source-full="true"'));assert.ok(renderCompactIntro(v).includes('data-compact-band'));assert.ok(!html.includes('현재 식 (5 × 3) × 10'));
    assert.deepEqual(sourceParts(html).map(part=>part.text).join(''),source);
});

test('nested expression scenes show the recorded calculation sequence and final value without changing any state',()=>{
    const session=new IntroSession({example:'flow',expression:'((2+4)*(6-(3+1)))/2'}),equations=[];
    assert.equal(session.view().end,28);
    for(let cursor=0;cursor<=session.view().end;cursor++){const v=freeze(session.goto(cursor)),before=JSON.stringify(v);if(v.step.focus.phase==='compute')equations.push(v.state.cpu.equation);for(const selected of ['system',...devices]){const html=renderIntro(v,{selected});assert.equal(decodeText(sourceCode(html)),v.definition.expression);if(selected==='cpu'&&v.state.cpu.equation)assert.ok(html.includes(v.state.cpu.equation));assert.equal(JSON.stringify(v),before);}}
    assert.deepEqual(equations,['2 + 4 = 6','3 + 1 = 4','6 − 4 = 2','6 × 2 = 12','12 ÷ 2 = 6']);assert.equal(session.view().state.output.value,6);
});

test('source ranges highlight reused subexpressions before overlapping active ranges and preserve exact source offsets',()=>{
    const session=new IntroSession({example:'flow',expression:'((2+4)*(6-(3+1)))/2'}),v=session.goto(21),html=renderIntro(v,{selected:'cpu'}),parts=sourceParts(html),reused=v.step.focus.reusedRanges,active=v.step.focus.activeRanges;
    assert.deepEqual(v.step.focus.operandSlots,['t1','t3']);assert.ok(html.includes('중간값 1 재사용'));assert.ok(html.includes('중간값 3 재사용'));assert.ok(html.includes('6 × 2 = 12'));
    for(const part of parts){assert.equal(part.text,v.definition.expression.slice(part.start,part.end));if(reused.some(([a,b])=>a<=part.start&&part.end<=b)){assert.ok(part.className.includes('is-expression-reused'));assert.ok(!part.className.includes('is-expression-current'));}else if(active.some(([a,b])=>a<=part.start&&part.end<=b))assert.ok(part.className.includes('is-expression-current'));}
    const node=v.definition.plan.find(node=>node.id===v.step.focus.nodeId);assert.ok(parts.some(part=>part.start<=node.operatorStart&&node.operatorEnd<=part.end&&part.className.includes('is-expression-current')));
});

test('dynamic RAM shows only current related slots, labels read/write targets and offers the complete RAM separately',()=>{
    const session=new IntroSession({example:'flow',expression:'((2+4)*(6-(3+1)))/2'}),reading=session.goto(20),html=renderIntro(reading,{selected:'memory'});assert.deepEqual(reading.step.focus.operandSlots,['t1','t3']);assert.equal(count(html,'data-ram-slot='),3);for(const id of ['t1','t3','t4'])assert.ok(html.includes(`data-ram-slot="${id}"`));assert.ok(html.includes('is-ram-reading'));assert.ok(html.includes('data-action="intro-ram-inspect"'));assert.ok(!html.includes('osi-program-strip'));
    const written=renderIntro(session.goto(22),{selected:'memory'});assert.ok(written.includes('data-focus-result="t4"'));assert.ok(written.includes('중간값 4'));assert.ok(written.includes('<b>12</b>'));
    const input=renderIntro(session.goto(1),{selected:'memory'});assert.ok(input.includes('data-focus-result="v0"'));assert.ok(input.includes('상수 2'));
});

test('single-literal lessons output their real input slot without a fictitious calculation or result-copy cell',()=>{
    const session=new IntroSession({example:'flow',expression:'42'});assert.equal(session.view().end,3);assert.equal(session.view().definition.resultSlot,'v0');
    for(let cursor=0;cursor<=3;cursor++){const v=session.goto(cursor);assert.ok(!v.definition.plan.length);assert.notEqual(v.step.focus.phase,'compute');const html=renderIntro(v,{selected:'memory'});assert.ok(!html.includes('data-ram-slot="result"'));assert.ok(html.includes('data-ram-slot="v0"'));}
    const v=session.view();assert.equal(v.state.ram.result,null);assert.equal(v.state.ram.v0,42);assert.equal(v.state.output.value,42);assert.ok(renderIntro(v,{selected:'output'}).includes('<b>42</b>'));
});

test('unary signs use the model’s actual one-operand equation and preserve exact fractions',()=>{
    for(const source of ['-(1/3)+2','+5','- -2']){const session=new IntroSession({example:'flow',expression:source});for(let cursor=0;cursor<=session.view().end;cursor++){const v=session.goto(cursor);if(['negate','positive'].includes(v.step.operation)&&v.step.focus.phase==='compute'){assert.equal(v.state.cpu.right,null);assert.equal(v.state.cpu.arity,1);const html=renderIntro(v,{selected:'cpu'});assert.ok(html.includes(v.state.cpu.equation));assert.ok(!html.includes('× 비어 있음'));}}}
    const final=new IntroSession({example:'flow',expression:'-(1/3)+2'});final.goto(final.view().end);assert.deepEqual(final.view().state.exact.output,{numerator:5,denominator:3});assert.ok(renderIntro(final.view(),{selected:'output'}).includes('>5/3</b>'));
});

test('many-input expressions keep the default RAM bounded instead of listing every past intermediate',()=>{
    const tree=values=>values.length===1?values[0]:`(${tree(values.slice(0,Math.floor(values.length/2)))}+${tree(values.slice(Math.floor(values.length/2)))})`,source=tree(Array(33).fill('1')),session=new IntroSession({example:'flow',expression:source});assert.equal(session.view().definition.plan.length,32);assert.equal(session.view().end,163);session.goto(session.view().end);
    const html=renderIntro(session.view(),{selected:'memory'});assert.ok(count(html,'data-ram-slot=')<=3);assert.ok(html.includes('전체 65칸'));assert.ok(html.includes('RAM 전체 보기'));assert.ok(!html.includes('osi-program-strip'));assert.equal(session.view().state.output.value,33);assert.ok(renderIntro(session.view()).includes('65개 값'));
});

test('decimal and fractional free expressions expose exact values without binary floating-point dust',()=>{
    for(const [source,value] of [['0.1+0.2',0.3],['1/3+1',4/3]]){const session=new IntroSession({example:'flow',expression:source});session.goto(session.view().end);assert.equal(session.view().state.output.value,value);const html=renderIntro(session.view(),{selected:'output'});assert.ok(!html.includes('0.30000000000000004'));assert.ok(!html.includes('1.3333333333333333'));}
});

test('expression faults remain at the actual failed node and never animate a nonexistent result',()=>{
    const session=new IntroSession({example:'flow',expression:'1/(2-2)'});session.goto(session.view().end);const v=session.view(),html=renderIntro(v,{selected:'cpu'});assert.equal(v.state.status,'fault');assert.equal(v.state.output.value,null);assert.equal(v.state.ram.result,null);assert.ok(html.includes('1 ÷ 0'));assert.ok(html.includes('role="alert"'));assert.equal(count(html,'data-scene-token='),0);assert.ok(!html.includes('Infinity'));
    const before=html;session.previous();session.step();assert.equal(renderIntro(session.view(),{selected:'cpu'}),before);
});

test('free-expression scene identities distinguish raw source text while retaining deterministic rewind',()=>{
    const a=new IntroSession({example:'flow',expression:'2+4',cursor:4}),b=new IntroSession({example:'flow',expression:'2 + 4',cursor:4}),html=renderIntro(a.view());assert.notEqual(html.match(/data-scene-key="([^"]+)"/)[1],renderIntro(b.view()).match(/data-scene-key="([^"]+)"/)[1]);a.goto(a.view().end);a.goto(4);assert.equal(renderIntro(a.view()),html);
});

test('different free expressions compare with explicit A/B titles and each reducer’s true independent stage',()=>{
    const c=new IntroComparison({expressions:['42','((2+4)*(6-(3+1)))/2'],selected:'right',cursor:9}),v=c.view(),html=renderIntroComparison(v,{selected:'cpu'}),a=branchPanel(html,'left'),b=branchPanel(html,'right');assert.equal(v.left.cursor,3);assert.equal(v.right.cursor,9);assert.ok(a.includes('A · 수식 A'));assert.ok(b.includes('B · 수식 B'));assert.ok(a.includes('3단계 · 출력 완료'));assert.ok(b.includes('실제 학습 단계 9 / 28'));assert.ok(html.includes('공유 학습 단계 9 / 28'));assert.ok(html.includes('data-show-branch="right"'));assert.equal(count(html,'data-action="intro-grouping"'),0);assert.equal(count(html,'data-action="intro-comparison-grouping"'),0);assert.equal(decodeText(sourceCode(a)),'42');assert.equal(decodeText(sourceCode(b)),'((2+4)*(6-(3+1)))/2');assert.equal(comparedValue(a,'result'),'42');assert.equal(comparedValue(a,'output'),'42');assert.ok(b.includes('2 + 4 = 6'));
    const final=renderIntroComparison(c.goto(28));assert.equal(comparedValue(branchPanel(final,'right'),'result'),'6');assert.equal(comparedValue(branchPanel(final,'right'),'output'),'6');
});

test('free-expression comparisons preserve per-scene transfer anchors, frozen states and stopped fault stages',()=>{
    const c=new IntroComparison({expressions:['1/(2-2)','(2+4)*6'],selected:'left'});for(let cursor=0;cursor<=c.view().end;cursor++){const v=freeze(c.goto(cursor)),before=JSON.stringify(v);for(const branch of ['left','right']){const html=renderIntroComparison(v,{selected:'memory',branch});for(const name of ['left','right']){const panel=branchPanel(html,name),model=v[name],transfer=model.cursor>0&&!model.state.fault&&model.step.from!==model.step.to&&model.step.token!==null;assert.equal(count(panel,'data-scene-token="intro-transfer"'),transfer?1:0);assert.equal(count(panel,'data-scene-final="intro-transfer"'),transfer?1:0);assert.ok(count(panel,'data-ram-slot=')<=3);assert.equal(decodeText(sourceCode(panel)),model.definition.expression);}assert.equal(JSON.stringify(v),before);}}
    const last=renderIntroComparison(c.view());assert.ok(branchPanel(last,'left').includes('10단계에서 계산 중단'));assert.equal(comparedValue(branchPanel(last,'left'),'output'),'—');assert.equal(comparedValue(branchPanel(last,'right'),'output'),'36');
});

test('free expression source and dynamic RAM labels are escaped even in malformed display-only fixtures',()=>{
    const v=expressionView('2+4',4);v.definition.expression='<img src=x onerror=alert(1)>';v.definition.ramLabels.v0='<script>label</script>';v.step.focus.activeRanges=[[0,v.definition.expression.length]];v.step.focus.reusedRanges=[[-1,9999]];const html=renderIntro(v,{selected:'memory'});assert.ok(!html.includes('<img'));assert.ok(!html.includes('<script>'));assert.equal(decodeText(sourceCode(html)),v.definition.expression);assert.ok(html.includes('&lt;img'));
});


test('free-expression emphasis merges adjacent tokens into whole same-role source pieces',()=>{
    const session=new IntroSession({example:'flow',expression:'((2+4)*(6-(3+1)))/2'});
    const at17=sourceParts(renderIntro(session.goto(17))).filter(part=>part.className);assert.deepEqual(at17.map(({text,className})=>[text,className]),[['(6-','is-expression-current'],['(3+1)','is-expression-reused'],[')','is-expression-current']]);
    const at20=sourceParts(renderIntro(session.goto(20)));assert.deepEqual(at20.filter(part=>part.className).map(({text,className})=>[text,className]),[['(','is-expression-current'],['(2+4)','is-expression-reused'],['*','is-expression-current'],['(6-(3+1))','is-expression-reused'],[')','is-expression-current']]);
    for(let index=0;index<at20.length;index++){const part=at20[index];assert.equal(part.text,session.view().definition.expression.slice(part.start,part.end));if(index){assert.equal(at20[index-1].end,part.start);assert.notEqual(at20[index-1].className,part.className);}}
    const first=sourceParts(renderIntro(session.goto(9))).filter(part=>part.className==='is-expression-current');assert.equal(first.length,1);assert.equal(first[0].text,'(2+4)');assert.ok(first[0].start<=session.view().definition.plan[0].operatorStart&&session.view().definition.plan[0].operatorEnd<=first[0].end);
});


const variableSession=(expression='(a+b)*(a+c)',variables={a:2,b:4,c:6})=>new IntroSession({example:'flow',expression,variables});
const ramCell=(html,id)=>html.match(new RegExp(`<div class="[^"]*" data-ram-slot="${id}"[^>]*>[\\s\\S]*?<\\/div>`))?.[0]??'';
const bindingChip=(html,name)=>html.match(new RegExp(`<span class="osi-variable-chip [^"]*" data-variable="${name}"[^>]*>[\\s\\S]*?<\\/span>`))?.[0]??'';

test('used variable chips connect each configured name and value to its model RAM cell before and after input',()=>{
    const s=variableSession(),v=s.view(),html=renderIntro(v);assert.equal(v.end,17);assert.equal(count(html,'class="osi-variable-chip '),3);
    for(const slot of v.definition.slots.filter(slot=>slot.variable)){const chip=bindingChip(html,slot.variable);assert.ok(chip.includes(`${slot.variable} = ${v.definition.variables[slot.variable]}`));assert.ok(chip.includes(`RAM[${slot.address}]`));assert.ok(chip.includes('data-value-state="configured"'));assert.ok(chip.includes('RAM 준비 전'));assert.equal(v.state.ram[slot.id],null);}
    const entered=renderIntro(s.goto(1),{selected:'memory'}),a=bindingChip(entered,'a'),b=bindingChip(entered,'b');assert.ok(a.includes('data-value-state="stored"'));assert.ok(a.includes('보관 중'));assert.ok(b.includes('data-value-state="configured"'));assert.ok(ramCell(entered,'v0').includes('RAM[0]'));assert.ok(ramCell(entered,'v0').includes('data-focus-result="v0"'));assert.ok(ramCell(entered,'v0').includes('<b>2</b>'));
    const input=renderIntro(s.view(),{selected:'input'});assert.ok(input.includes('키보드 입력 요청은 없습니다.'));assert.ok(input.includes('RAM[0]'));assert.equal(s.view().state.input.next,1);
});

test('repeated variable occurrences enter RAM once and both actual reads retain the same cell and source ranges',()=>{
    const s=variableSession(),first=s.goto(1),firstSource=sourceParts(renderIntro(first));assert.deepEqual(first.step.focus.activeRanges,[[1,2],[7,8]]);assert.deepEqual(firstSource.filter(part=>part.className==='is-expression-current').map(part=>part.text),['a','a']);
    const inputs=[];for(let cursor=1;cursor<=s.view().end;cursor++){const v=s.goto(cursor);if(v.step.focus.phase==='input')inputs.push(...v.step.focus.operandSlots);}assert.deepEqual(inputs,['v0','v1','v2']);
    for(const cursor of [5,9]){const v=s.goto(cursor),before=JSON.stringify(v),html=renderIntro(freeze(v),{selected:'memory'}),cell=ramCell(html,'v0');assert.equal(v.step.focus.phase,'read');assert.ok(v.step.focus.operandSlots.includes('v0'));assert.ok(cell.includes('is-ram-reading'));assert.ok(cell.includes('data-ram-address="0"'));assert.ok(cell.includes('변수 a'));assert.ok(cell.includes('RAM[0]'));assert.ok(cell.includes('<b>2</b>'));assert.ok(bindingChip(html,'a').includes('읽는 값'));assert.ok(html.includes('RAM 원본 유지'));assert.deepEqual(v.step.before.ram,v.state.ram);assert.equal(JSON.stringify(v),before);}
});

test('variable CPU commands name the operands while actual equations and RAM writes retain their recorded numeric values',()=>{
    const s=variableSession();
    for(const [cursor,equation] of [[6,'2 + 4 = 6'],[10,'2 + 6 = 8'],[14,'6 × 8 = 48']]){const v=s.goto(cursor),html=renderIntro(v,{selected:'cpu'});assert.equal(v.state.cpu.equation,equation);assert.ok(html.includes(equation));assert.ok(html.includes(v.state.cpu.instruction));assert.equal(count(html,'data-scene-token='),0);}
    for(const [cursor,id,address,value] of [[7,'t1',3,6],[11,'t2',4,8],[15,'result',5,48]]){const v=s.goto(cursor),html=renderIntro(v,{selected:'memory'}),cell=ramCell(html,id);assert.equal(v.state.ram[id],value);assert.ok(cell.includes(`data-focus-result="${id}"`));assert.ok(cell.includes(`data-ram-address="${address}"`));assert.ok(cell.includes(`RAM[${address}]`));assert.ok(cell.includes(`<b>${value}</b>`));assert.equal(count(html,'data-scene-token="intro-transfer"'),1);}
    const final=s.goto(17);assert.equal(final.state.output.value,48);assert.ok(renderIntro(final,{selected:'output'}).includes('<b>48</b>'));assert.equal(final.state.ram.v0,2);
});

test('one variable can be read twice in an operation or output directly without adding another input or result cell',()=>{
    const repeated=variableSession('a+a+a',{a:2});assert.equal(repeated.view().definition.slots.filter(slot=>slot.variable).length,1);const read=repeated.goto(3),html=renderIntro(read,{selected:'memory'});assert.deepEqual(read.step.focus.operandSlots,['v0','v0']);assert.equal(count(html,'data-ram-slot="v0"'),1);assert.ok(ramCell(html,'v0').includes('RAM[0]'));repeated.goto(repeated.view().end);assert.equal(repeated.view().state.output.value,6);
    const single=variableSession('a',{a:-0.125});assert.equal(single.view().end,3);assert.equal(single.view().definition.resultSlot,'v0');for(let cursor=0;cursor<=3;cursor++){const v=single.goto(cursor),h=renderIntro(v,{selected:'memory'});assert.ok(h.includes('data-ram-slot="v0"'));assert.ok(!h.includes('data-ram-slot="result"'));assert.notEqual(v.step.focus.phase,'compute');}assert.equal(single.view().state.output.value,-0.125);
});

test('variable chips stay bounded, prioritize the current input and omit bindings unused by the expression',()=>{
    const names=Array.from({length:16},(_,i)=>`value_${i}`),variables=Object.fromEntries(names.map((name,i)=>[name,i+1])),s=variableSession(names.join('+'),variables),v=s.goto(16),html=renderIntro(v,{selected:'memory'});assert.equal(count(html,'class="osi-variable-chip '),3);assert.ok(bindingChip(html,'value_15').includes('data-value-state="stored"'));assert.ok(html.includes('외 13개'));assert.ok(count(html,'data-ram-slot=')<=3);assert.ok(html.includes('RAM 전체 보기'));
    const unused=renderIntro(variableSession('a+1',{a:2,unused:99}).view());assert.equal(count(unused,'class="osi-variable-chip '),1);assert.ok(!unused.includes('unused ='));assert.ok(!unused.includes('99</b>'));
});

test('numeric-only and metadata-free saved views never acquire a variable map or guessed RAM addresses',()=>{
    for(const v of [expressionView('2+4'),new IntroSession({example:'flow',expression:'2+4',variables:{unused:99}}).view(),at('flow',5)]){const html=renderIntro(v,{selected:'memory'});assert.ok(!html.includes('osi-variable-bindings'));assert.ok(!html.includes('data-variable='));}
    const old=expressionView('2+4',4);for(const slot of old.definition.slots)delete slot.address;const before=JSON.stringify(old),html=renderIntro(freeze(old),{selected:'memory'});assert.ok(!html.includes('data-ram-address='));assert.ok(!html.includes('RAM[undefined]'));assert.equal(decodeText(sourceCode(html)),'2+4');assert.equal(JSON.stringify(old),before);
});

test('scene identities include canonical variable settings and remain deterministic through rewind',()=>{
    const a=variableSession(),b=variableSession('(a+b)*(a+c)',{c:6,a:2,b:4}),changed=variableSession('(a+b)*(a+c)',{a:3,b:4,c:6});a.goto(9);b.goto(9);changed.goto(9);const key=v=>renderIntro(v).match(/data-scene-key="([^"]+)"/)[1],expected=renderIntro(a.view());assert.equal(key(a.view()),key(b.view()));assert.notEqual(key(a.view()),key(changed.view()));a.goto(17);a.goto(9);assert.equal(renderIntro(a.view()),expected);
});

test('each compared expression displays its own true RAM addresses for shared variable names',()=>{
    const variables={a:2,b:4,c:6},left=variableSession('(a+b)*(a+c)',variables),right=variableSession('c+a+b',variables),cursor=5,v={left:left.goto(cursor),right:right.goto(cursor),cursor,end:17,selected:'left'},before=JSON.stringify(v),html=renderIntroComparison(freeze(v),{selected:'memory'}),a=branchPanel(html,'left'),b=branchPanel(html,'right');
    const leftA=v.left.definition.slots.find(slot=>slot.variable==='a'),rightA=v.right.definition.slots.find(slot=>slot.variable==='a');assert.equal(leftA.address,0);assert.equal(rightA.address,1);assert.ok(ramCell(a,leftA.id).includes('RAM[0]'));assert.ok(ramCell(b,rightA.id).includes('RAM[1]'));assert.equal(count(a,'data-scene-token="intro-transfer"'),1);assert.equal(count(b,'data-scene-token="intro-transfer"'),1);assert.equal(decodeText(sourceCode(a)),'(a+b)*(a+c)');assert.equal(decodeText(sourceCode(b)),'c+a+b');assert.equal(JSON.stringify(v),before);
});

test('variable scenes preserve every recorded stage, actual transfer and fault boundary in every device layout',()=>{
    for(const [expression,variables] of [['(a+b)*(a+c)',{a:2,b:4,c:6}],['a/(b-b)',{a:2,b:4}],['-(a/3)+a',{a:1}]]){const s=variableSession(expression,variables);for(let cursor=0;cursor<=s.view().end;cursor++){const v=freeze(s.goto(cursor)),before=JSON.stringify(v);for(const selected of ['system',...devices]){const html=renderIntro(v,{selected}),transfer=v.cursor>0&&!v.state.fault&&v.step.from!==v.step.to&&v.step.token!==null;assert.equal(count(html,'data-scene-token="intro-transfer"'),transfer?1:0);assert.equal(count(html,'data-scene-final="intro-transfer"'),transfer?1:0);assert.equal(decodeText(sourceCode(html)),expression);assert.ok(!html.includes('undefined'));assert.ok(!html.includes('NaN'));assert.ok(!html.includes('Infinity'));assert.equal(JSON.stringify(v),before);if(selected==='memory')for(const slot of v.definition.slots){const cell=ramCell(html,slot.id);if(cell)assert.ok(cell.includes(`data-ram-address="${slot.address}"`));}}}const last=renderIntro(s.view(),{selected:'cpu'});s.previous();s.step();assert.equal(renderIntro(s.view(),{selected:'cpu'}),last);}
});


test('assignment source explains storage and highlights its target and equals sign only at the actual final write',()=>{
    const s=variableSession('a = a + 1',{a:2}),initial=renderIntro(s.view());assert.equal(decodeText(sourceCode(initial)),'a = a + 1');assert.ok(initial.includes('data-assignment-target="v0"'));assert.ok(initial.includes('오른쪽 결과를 <strong>a</strong>에 저장'));assert.ok(initial.includes('대입: 오른쪽 결과를 변수 a에 저장'));assert.ok(!initial.includes('data-assignment-write='));
    const read=s.goto(4),readParts=sourceParts(renderIntro(read));for(const [start,end] of [read.definition.assignment.targetRange,read.definition.assignment.operatorRange])assert.ok(!readParts.some(part=>part.className==='is-expression-current'&&part.start<=start&&end<=part.end));
    const write=s.goto(6),parts=sourceParts(renderIntro(write));for(const [start,end] of [write.definition.assignment.targetRange,write.definition.assignment.operatorRange])assert.ok(parts.some(part=>part.className==='is-expression-current'&&part.start<=start&&end<=part.end));assert.ok(renderIntro(write).includes('변수 덮어쓰기 · 변수 a'));assert.ok(!renderIntro(variableSession('a+1',{a:2}).view()).includes('osi-assignment-note'));
});

test('a=a+1 preserves the old RAM value through read and compute and overwrites that same address only in write',()=>{
    const s=variableSession('a=a+1',{a:2}),definition=s.view().definition;assert.equal(s.view().end,8);assert.equal(definition.resultSlot,'v0');assert.equal(definition.slots.filter(slot=>slot.variable==='a').length,1);assert.ok(!definition.slots.some(slot=>slot.id==='result'));
    for(const cursor of [4,5]){const v=s.goto(cursor),memory=renderIntro(v,{selected:'memory'}),cpu=renderIntro(v,{selected:'cpu'}),cell=ramCell(memory,'v0');assert.equal(v.state.ram.v0,2);assert.equal(v.step.before.ram.v0,2);assert.ok(cell.includes('RAM[0]'));assert.ok(cell.includes('<b>2</b>'));assert.ok(bindingChip(memory,'a').includes('a = 2'));assert.ok(!memory.includes('data-assignment-write='));assert.ok(memory.includes(cursor===4?'RAM 원본 유지':'계산에 사용'));assert.ok(cpu.includes(cursor===4?'2 + 1':'2 + 1 = 3'));}
    const v=s.goto(6),html=renderIntro(v,{selected:'memory'}),cell=ramCell(html,'v0');assert.equal(v.step.before.ram.v0,2);assert.equal(v.state.ram.v0,3);assert.ok(cell.includes('data-ram-address="0"'));assert.ok(cell.includes('data-assignment-write="true"'));assert.ok(cell.includes('class="osi-before" title="2">2</span>'));assert.ok(cell.includes('<b>3</b>'));assert.ok(cell.includes('같은 칸에 덮어쓰기'));assert.ok(bindingChip(html,'a').includes('a = 3'));assert.ok(bindingChip(html,'a').includes('덮어씀'));assert.deepEqual(v.definition.variables,{a:2});assert.ok(html.includes('RAM[0] · a 덮어쓰기'));s.goto(8);assert.equal(s.view().state.output.value,3);
});

test('comparison RAM shows assignment before and after while the independent expression retains its input value',()=>{
    const c=new IntroComparison({expressions:['a=a+1','a+1'],variables:{a:2},cursor:6}),v=c.view(),html=renderIntroComparison(v,{selected:'cpu'}),a=branchPanel(html,'left'),b=branchPanel(html,'right'),left=ramCell(a,'v0'),right=ramCell(b,'v0');assert.equal(v.left.state.ram.v0,3);assert.equal(v.right.state.ram.v0,2);assert.ok(left.includes('title="2">2</span>'));assert.ok(left.includes('<b>3</b>'));assert.ok(left.includes('RAM[0]'));assert.ok(left.includes('data-assignment-write="true"'));assert.ok(right.includes('RAM[0]'));assert.ok(right.includes('>2</b>'));assert.ok(!right.includes('data-assignment-write='));assert.equal(comparedValue(a,'result'),'3');assert.equal(comparedValue(b,'result'),'3');assert.equal(count(a,'data-scene-token="intro-transfer"'),1);assert.equal(count(b,'data-scene-token="intro-transfer"'),1);assert.ok(a.includes('오른쪽 결과를 <strong>a</strong>에 저장'));assert.ok(!b.includes('osi-assignment-note'));
});

test('nested assignment stores intermediate values separately and changes the target only after the final calculation',()=>{
    const s=variableSession('a=(a+1)*(a+2)',{a:2});assert.equal(s.view().end,17);
    for(const cursor of [7,11,14]){const v=s.goto(cursor),html=renderIntro(v,{selected:'memory'});assert.equal(v.state.ram.v0,2);assert.ok(bindingChip(html,'a').includes('a = 2'));assert.ok(!html.includes('data-assignment-write='));if(cursor===7)assert.equal(v.state.ram.t1,3);if(cursor===11)assert.equal(v.state.ram.t2,4);if(cursor===14){assert.equal(v.state.cpu.result,12);assert.ok(renderIntro(v,{selected:'cpu'}).includes('3 × 4 = 12'));}}
    const v=s.goto(15),html=renderIntro(v,{selected:'memory'});assert.equal(v.state.ram.v0,12);assert.ok(ramCell(html,'v0').includes('title="2">2</span>'));assert.ok(ramCell(html,'v0').includes('<b>12</b>'));assert.ok(html.includes('data-assignment-write="true"'));assert.equal(count(html,'data-ram-slot="v0"'),1);s.goto(17);assert.equal(s.view().state.output.value,12);
});

test('assignments without arithmetic copy values through control read and write without inventing an ALU calculation',()=>{
    for(const [expression,variables,write,end,value] of [['a=b',{a:2,b:4},5,7,4],['a=7',{a:2},5,7,7],['a=a',{a:2},4,6,2]]){const s=variableSession(expression,variables);assert.equal(s.view().end,end);assert.deepEqual(s.view().definition.plan,[]);const phases=[];for(let cursor=1;cursor<=end;cursor++){const v=s.goto(cursor);phases.push(v.step.focus.phase);assert.notEqual(v.step.focus.phase,'compute');assert.notEqual(v.state.cpu.role,'compute');if(v.step.focus.phase==='read'){assert.equal(v.state.cpu.operation,'copy');assert.equal(v.state.cpu.right,null);const html=renderIntro(v,{selected:'cpu'});assert.ok(html.includes(`값 ${value} 복사`));assert.ok(html.includes('저장할 값'));assert.ok(!html.includes('계산한 값을 보관하고 있어요.'));}}
        const v=s.goto(write),html=renderIntro(v,{selected:'memory'}),cell=ramCell(html,'v0');assert.ok(cell.includes('title="2">2</span>'));assert.ok(cell.includes(`<b>${value}</b>`));assert.ok(cell.includes('data-assignment-write="true"'));assert.ok(cell.includes('RAM[0]'));assert.ok(phases.includes('control')&&phases.includes('read')&&phases.includes('write'));s.goto(end);assert.equal(s.view().state.output.value,value);
    }
});

test('assignment before and after values use exact decimal metadata instead of floating point artifacts',()=>{
    const s=variableSession('a=a+0.2',{a:0.1}),v=s.goto(6),html=renderIntro(v,{selected:'memory'}),cell=ramCell(html,'v0');assert.deepEqual(v.step.before.exact.ram.v0,{numerator:1,denominator:10});assert.deepEqual(v.state.exact.ram.v0,{numerator:3,denominator:10});assert.ok(cell.includes('title="0.1">0.1</span>'));assert.ok(cell.includes('<b>0.3</b>'));assert.ok(bindingChip(html,'a').includes('a = 0.3'));assert.ok(!html.includes('0.30000000000000004'));assert.deepEqual(v.definition.variables,{a:0.1});
});

test('a failed right hand calculation preserves its target and never displays or animates an overwrite',()=>{
    const s=variableSession('a=1/(b-b)',{a:2,b:4});s.goto(s.view().end);const v=s.view(),html=renderIntro(v,{selected:'memory'}),cell=ramCell(html,'v0');assert.equal(v.state.status,'fault');assert.equal(v.state.ram.v0,2);assert.equal(v.state.output.value,null);assert.equal(v.step.focus.assignment,undefined);assert.ok(cell.includes('RAM[0]'));assert.ok(cell.includes('<b>2</b>'));assert.ok(!cell.includes('osi-before'));assert.ok(!html.includes('data-assignment-write='));assert.equal(count(html,'data-scene-token='),0);assert.ok(!html.includes('Infinity'));s.previous();s.step();assert.equal(renderIntro(s.view(),{selected:'memory'}),html);
});

test('assignment projections retain all real transfer anchors and exact rewind states across every device layout',()=>{
    for(const expression of ['a=a+1','a=(a+1)*(a+2)','a=b','a=a','a=1/(b-b)']){const s=variableSession(expression,{a:2,b:4}),stages=[];for(let cursor=0;cursor<=s.view().end;cursor++){const v=freeze(s.goto(cursor)),before=JSON.stringify(v),actualWrite=v.step.focus.assignment===true;stages[cursor]=renderIntro(v,{selected:'memory'});for(const selected of ['system',...devices]){const html=renderIntro(v,{selected}),transfer=v.cursor>0&&!v.state.fault&&v.step.from!==v.step.to&&v.step.token!==null;assert.equal(decodeText(sourceCode(html)),expression);assert.equal(count(html,'data-scene-token="intro-transfer"'),transfer?1:0);assert.equal(count(html,'data-scene-final="intro-transfer"'),transfer?1:0);assert.ok(html.includes('data-assignment-target="v0"'));if(selected==='memory')assert.equal(count(html,'data-assignment-write="true"'),actualWrite?1:0);assert.equal(JSON.stringify(v),before);}}
        for(let cursor=s.view().end;cursor>=0;cursor--)assert.equal(renderIntro(s.goto(cursor),{selected:'memory'}),stages[cursor]);
    }
});

test('overwrite presentation requires recorded assignment metadata and tolerates saved display fixtures without addresses',()=>{
    const s=variableSession('a=a+1',{a:2}),v=s.goto(6);delete v.step.focus.assignment;const html=renderIntro(v,{selected:'memory'});assert.ok(!html.includes('data-assignment-write='));assert.ok(!html.includes('같은 칸에 덮어쓰기'));
    const old=s.goto(6);for(const slot of old.definition.slots)delete slot.address;const before=JSON.stringify(old),shown=renderIntro(freeze(old),{selected:'memory'});assert.ok(!shown.includes('undefined'));assert.ok(!shown.includes('RAM[undefined]'));assert.ok(shown.includes('a 덮어쓰기'));assert.equal(JSON.stringify(old),before);
});


const sequence=(source='a=a+1; b=a*2',variables={a:2,b:0})=>variableSession(source,variables);
const activeStatement=html=>sourceCode(html).match(/class="osi-source-statement is-current-statement" data-statement-index="(\d+)"/)?.[1]??null;

test('sequential source preserves whitespace and delimiters and separates the current statement from its active subexpression',()=>{
    const source='  a = a + 1;\n b = a * 2  ',s=sequence(source);assert.equal(s.view().definition.statements.length,2);
    for(let cursor=0;cursor<=s.view().end;cursor++){const v=s.goto(cursor),html=renderIntro(v),parts=sourceParts(html);assert.equal(decodeText(sourceCode(html)),source);assert.equal(parts.map(part=>part.text).join(''),source);for(let index=0;index<parts.length;index++){assert.equal(parts[index].text,source.slice(parts[index].start,parts[index].end));if(index)assert.equal(parts[index-1].end,parts[index].start);}const current=v.step.focus.statementIndex;assert.equal(activeStatement(html),current===null?null:String(current));if(current!==null){assert.ok(html.includes(`문장 ${current+1}/2`));assert.ok(html.includes(`현재 문장 ${current+1}/2`));}else{assert.ok(!html.includes('data-assignment-target='));assert.equal(count(sourceCode(html),'aria-current="step"'),0);}}
    const read=s.goto(10),html=renderIntro(read),range=read.definition.statements[1].range,highlighted=sourceParts(html).filter(part=>part.className==='is-expression-current');assert.equal(activeStatement(html),'1');assert.ok(highlighted.every(part=>range[0]<=part.start&&part.end<=range[1]));assert.equal(highlighted.map(part=>part.text).join(''),'a * 2');assert.ok(sourceCode(html).includes('is-current-statement'));
});

test('later statements read the updated value from the first variable’s original RAM cell and overwrite their own target',()=>{
    const s=sequence();assert.equal(s.view().end,14);assert.deepEqual(s.view().definition.slots.map(slot=>[slot.id,slot.address]),[['v0',0],['v1',1],['v2',2],['v3',3]]);
    const first=s.goto(8),firstHtml=renderIntro(first,{selected:'memory'});assert.equal(first.step.focus.statementIndex,0);assert.equal(first.state.ram.v0,3);assert.equal(first.state.ram.v1,0);assert.ok(ramCell(firstHtml,'v0').includes('title="2">2</span>'));assert.ok(ramCell(firstHtml,'v0').includes('<b>3</b>'));assert.ok(firstHtml.includes('data-assignment-target="v0"'));assert.ok(firstHtml.includes('RAM[0] · a 덮어쓰기'));
    const read=s.goto(10),readHtml=renderIntro(read,{selected:'memory'});assert.equal(read.step.focus.statementIndex,1);assert.equal(read.state.cpu.left,3);assert.equal(read.state.cpu.right,2);assert.equal(read.state.cpu.equation,'3 × 2');assert.ok(ramCell(readHtml,'v0').includes('is-ram-reading'));assert.ok(ramCell(readHtml,'v0').includes('RAM[0]'));assert.ok(ramCell(readHtml,'v0').includes('<b>3</b>'));assert.ok(ramCell(readHtml,'v1').includes('RAM[1]'));assert.ok(ramCell(readHtml,'v1').includes('<b>0</b>'));assert.ok(readHtml.includes('RAM 원본 유지'));assert.ok(readHtml.includes('data-assignment-target="v1"'));assert.ok(!readHtml.includes('data-assignment-write='));
    const compute=s.goto(11);assert.equal(compute.state.ram.v1,0);assert.equal(compute.state.cpu.result,6);assert.ok(renderIntro(compute,{selected:'cpu'}).includes('3 × 2 = 6'));
    const last=s.goto(12),html=renderIntro(last,{selected:'memory'}),b=ramCell(html,'v1');assert.ok(b.includes('data-assignment-write="true"'));assert.ok(b.includes('data-ram-address="1"'));assert.ok(b.includes('title="0">0</span>'));assert.ok(b.includes('<b>6</b>'));assert.ok(!ramCell(html,'v0').includes('data-assignment-write='));assert.ok(html.includes('RAM[1] · b 덮어쓰기'));assert.ok(bindingChip(html,'a').includes('a = 3'));assert.ok(bindingChip(html,'b').includes('b = 6'));assert.deepEqual(last.definition.variables,{a:2,b:0});s.goto(14);assert.equal(s.view().state.output.value,6);
});

test('repeated assignments keep one target address and expose the true before and after value at each write',()=>{
    const s=sequence('a=a+1; a=a*2; a=a-1',{a:2});assert.equal(s.view().definition.slots.filter(slot=>slot.variable==='a').length,1);assert.equal(s.view().end,18);
    for(const [cursor,index,before,after] of [[8,0,2,3],[12,1,3,6],[16,2,6,5]]){const v=s.goto(cursor),html=renderIntro(v,{selected:'memory'}),cell=ramCell(html,'v0');assert.equal(v.step.focus.statementIndex,index);assert.equal(v.step.before.ram.v0,before);assert.equal(v.state.ram.v0,after);assert.ok(cell.includes('RAM[0]'));assert.ok(cell.includes(`title="${before}">${before}</span>`));assert.ok(cell.includes(`<b>${after}</b>`));assert.ok(html.includes(`문장 ${index+1}/3`));assert.equal(count(html,'data-assignment-write="true"'),1);}
    s.goto(s.view().end);assert.equal(s.view().state.output.value,5);
});

test('copy statements remain non-arithmetic when mixed with arithmetic statements in the same program',()=>{
    const s=sequence('a=b; b=a+1; a=b',{a:2,b:4});assert.equal(s.view().end,15);assert.equal(s.view().definition.plan.length,1);
    for(const [cursor,index,value] of [[5,0,4],[12,2,5]]){const v=s.goto(cursor),html=renderIntro(v,{selected:'cpu'});assert.equal(v.step.focus.statementIndex,index);assert.equal(v.state.cpu.operation,'copy');assert.equal(v.state.cpu.role,'control');assert.equal(v.state.cpu.result,value);assert.ok(html.includes(`값 ${value} 복사`));assert.ok(html.includes('읽은 값을 보관하고 있어요.'));assert.ok(html.includes('저장할 값'));assert.ok(!html.includes('계산한 값을 보관하고 있어요.'));}
    const computed=s.goto(9);assert.equal(computed.state.cpu.equation,'4 + 1 = 5');assert.ok(renderIntro(computed,{selected:'cpu'}).includes('준비된 값으로 계산했어요.'));s.goto(15);assert.equal(s.view().state.output.value,5);
});

test('nested subexpression reuse stays inside the current statement while RAM cards remain bounded',()=>{
    const s=sequence('a=(a+1)*(a+2); b=a/2'),v=s.goto(15),html=renderIntro(v,{selected:'memory'}),parts=sourceParts(html),statement=v.definition.statements[0];assert.equal(v.step.focus.statementIndex,0);assert.equal(activeStatement(html),'0');assert.deepEqual(v.step.focus.operandSlots,['t1','t2']);assert.ok(parts.filter(part=>part.className==='is-expression-reused').every(part=>statement.range[0]<=part.start&&part.end<=statement.range[1]));assert.ok(html.includes('중간값 1 재사용'));assert.ok(html.includes('중간값 2 재사용'));assert.ok(count(html,'data-ram-slot=')<=3);assert.ok(html.includes('data-assignment-target="v0"'));assert.ok(!html.includes('data-assignment-write='));
    const next=s.goto(19),nextHtml=renderIntro(next,{selected:'cpu'});assert.equal(next.step.focus.statementIndex,1);assert.equal(next.state.cpu.equation,'12 ÷ 2');assert.ok(nextHtml.includes('12 ÷ 2'));assert.equal(activeStatement(nextHtml),'1');assert.ok(nextHtml.includes('data-assignment-target="v1"'));s.goto(s.view().end);assert.equal(s.view().state.output.value,6);
});

test('a fault in a later statement retains earlier committed writes and never executes a subsequent statement',()=>{
    const s=sequence('a=a+1; b=1/(a-a); a=99');s.goto(s.view().end);const v=s.view(),html=renderIntro(v,{selected:'memory'});assert.equal(v.state.status,'fault');assert.equal(v.step.focus.statementIndex,1);assert.equal(v.state.ram.v0,3);assert.equal(v.state.ram.v1,0);assert.equal(v.state.output.value,null);assert.ok(bindingChip(html,'a').includes('a = 3'));assert.ok(bindingChip(html,'b').includes('b = 0'));assert.equal(activeStatement(html),'1');assert.ok(html.includes('문장 2/3'));assert.ok(html.includes('data-assignment-target="v1"'));assert.ok(!html.includes('data-assignment-write='));assert.equal(count(html,'data-scene-token='),0);assert.ok(!html.includes('RAM[0] · a 덮어쓰기'));s.previous();s.step();assert.equal(renderIntro(s.view(),{selected:'memory'}),html);
});

test('program comparisons retain each branch’s own statement and clamped completion stage',()=>{
    const c=new IntroComparison({expressions:['a=a+1; b=a*2','a=7; b=a'],variables:{a:2,b:0},selected:'right',cursor:12}),v=c.view(),html=renderIntroComparison(v,{selected:'memory'}),a=branchPanel(html,'left'),b=branchPanel(html,'right');assert.equal(v.left.cursor,12);assert.equal(v.right.cursor,11);assert.ok(html.includes('data-show-branch="right"'));assert.equal(activeStatement(a),'1');assert.equal(activeStatement(b),'1');assert.ok(a.includes('문장 2/2'));assert.ok(b.includes('문장 2/2'));assert.ok(a.includes('data-assignment-target="v1"'));assert.ok(ramCell(a,'v1').includes('title="0">0</span>'));assert.ok(ramCell(a,'v1').includes('<b>6</b>'));assert.ok(!b.includes('data-assignment-write='));assert.equal(comparedValue(a,'output'),'출력문 없음');assert.equal(comparedValue(b,'output'),'출력문 없음');assert.ok(b.includes('11단계 · 실행 완료'));assert.equal(decodeText(sourceCode(a)),v.left.definition.expression);assert.equal(decodeText(sourceCode(b)),v.right.definition.expression);
    const ended=renderIntroComparison(c.goto(14));assert.equal(comparedValue(branchPanel(ended,'left'),'output'),'출력문 없음');assert.equal(comparedValue(branchPanel(ended,'right'),'output'),'출력문 없음');
});

test('sequential projections preserve frozen state transfer anchors source text and rewind in every device layout',()=>{
    for(const source of ['a=a+1; b=a*2','a=7; b=a; a=b+1','a=a+1; a=a*2','a=a+1; b=1/(a-a); a=99']){const s=sequence(source),stages=[];for(let cursor=0;cursor<=s.view().end;cursor++){const v=freeze(s.goto(cursor)),before=JSON.stringify(v);stages[cursor]=renderIntro(v,{selected:'memory'});for(const selected of ['system',...devices]){const html=renderIntro(v,{selected}),transfer=v.cursor>0&&!v.state.fault&&v.step.from!==v.step.to&&v.step.token!==null;assert.equal(decodeText(sourceCode(html)),source);assert.equal(count(html,'data-scene-token="intro-transfer"'),transfer?1:0);assert.equal(count(html,'data-scene-final="intro-transfer"'),transfer?1:0);assert.equal(JSON.stringify(v),before);assert.ok(!html.includes('undefined'));assert.ok(!html.includes('NaN'));if(selected==='memory')assert.equal(count(html,'data-assignment-write="true"'),v.step.focus.assignment===true?1:0);}}
        for(let cursor=s.view().end;cursor>=0;cursor--)assert.equal(renderIntro(s.goto(cursor),{selected:'memory'}),stages[cursor]);
    }
});

test('missing or invalid statement identity does not reuse another statement’s assignment target or overwrite marker',()=>{
    for(const index of [null,-1,99]){const v=sequence().goto(12);v.step.focus.statementIndex=index;const before=JSON.stringify(v),html=renderIntro(freeze(v),{selected:'memory'});assert.equal(activeStatement(html),null);assert.ok(!html.includes('data-assignment-target='));assert.ok(!html.includes('data-assignment-write='));assert.ok(!html.includes('같은 칸에 덮어쓰기'));assert.equal(JSON.stringify(v),before);}
});


test('multi-program RAM overview prioritizes actual variable names and values instead of unexecuted constant tails',()=>{
    const s=sequence('a=a+1; b=1/(a-3); a=9');s.goto(s.view().end);const v=s.view(),before=JSON.stringify(v),html=renderIntro(freeze(v)),node=html.match(/<button[^>]*class="osi-node osi-node-memory[^>]*>[\s\S]*?<\/button>/)?.[0]??'';assert.equal(v.state.status,'fault');assert.equal(v.state.ram.v0,3);assert.equal(v.state.ram.v1,0);assert.equal(v.definition.slots.length,7);assert.ok(node.includes('a=3 · b=0 · 7칸'));assert.ok(!node.includes('9 · 0 · 7개 값'));assert.ok(!node.includes('a=9'));assert.equal(JSON.stringify(v),before);
    const normal=sequence(),read=normal.goto(10),readNode=renderIntro(read).match(/<button[^>]*class="osi-node osi-node-memory[^>]*>[\s\S]*?<\/button>/)?.[0]??'';assert.ok(readNode.includes('data-scene-token="intro-transfer"'));assert.ok(readNode.includes('<b>3 · 2</b>'));assert.ok(readNode.includes('RAM 원본 유지'));normal.goto(14);const done=renderIntro(normal.view()).match(/<button[^>]*class="osi-node osi-node-memory[^>]*>[\s\S]*?<\/button>/)?.[0]??'';assert.ok(done.includes('a=3 · b=6 · 4칸'));assert.ok(!renderIntro(variableSession('a=a+1',{a:2}).goto(5)).includes('a=2 · 2칸'));
});


const structured=(expression,variables)=>new IntroSession({example:'flow',expression,variables});
const views=session=>Array.from({length:session.view().end+1},(_,cursor)=>session.goto(cursor));

test('conditional UI separates comparison from path selection and greys only the recorded skipped block',()=>{
    const source='if(a>2){b=a*2;}else{b=0;}';
    for(const a of [2,3]){const session=structured(source,{a,b:9}),stages=views(session),compared=stages.find(v=>v.step.focus.phase==='compare'),branch=stages.find(v=>v.step.focus.phase==='branch'),before=renderIntro(compared,{selected:'cpu'}),after=renderIntro(branch);assert.equal(compared.state.condition.result,a>2);assert.equal(compared.state.condition.selection,null);assert.ok(before.includes(`data-condition-result="${a>2}"`));assert.ok(before.includes(a>2?'참(true)':'거짓(false)'));assert.ok(before.includes('경로 선택 전'));assert.equal(count(before,'data-condition-id='),1);assert.ok(before.includes(`<strong class="osi-node-value">${a>2?'참':'거짓'}</strong>`));assert.ok(before.includes('<small>연산 부분</small>'));const branchCpu=renderIntro(branch,{selected:'cpu'});assert.equal(count(branchCpu,'data-condition-id='),1);assert.ok(branchCpu.includes(`<b>${a>2?'if 실행':'else 실행'}</b>`));const read=stages.find(v=>v.step.focus.phase==='read'&&v.step.focus.conditionId);assert.ok(renderIntro(read,{selected:'cpu'}).includes(`<b>${a} · 2</b>`));assert.ok(!sourceParts(before).some(part=>part.className.includes('is-expression-skipped')));assert.equal(count(before,'data-scene-token='),0);assert.ok(after.includes(`data-condition-selection="${a>2?'then':'else'}"`));assert.ok(after.includes(a>2?'if 실행':'else 실행'));for(const part of sourceParts(after)){const skipped=branch.state.condition.skippedRanges.some(([start,end])=>start<=part.start&&part.end<=end);assert.equal(part.className.includes('is-expression-skipped'),skipped);}assert.equal(decodeText(sourceCode(after)),source);assert.equal(stages.at(-1).state.output.value,a>2?6:0);assert.equal(stages.at(-1).state.ram.v1,a>2?6:0);}
});

test('conditional comparisons use actual exact operands and show every supported comparison result without a fictitious arithmetic write',()=>{
    for(const [operator,expected] of [['>',false],['>=',true],['<',false],['<=',true],['==',true],['!=',false]]){const s=structured(`if(a+b${operator}0.3){r=1;}else{r=0;}`,{a:0.1,b:0.2,r:9}),v=views(s).find(v=>v.step.focus.phase==='compare'),html=renderIntro(v,{selected:'cpu'});assert.equal(v.state.condition.result,expected);assert.ok(html.includes(`data-condition-result="${expected}"`));assert.ok(html.includes('조건 비교'));assert.ok(!html.includes('0.30000000000000004'));assert.ok(!html.includes('data-assignment-write='));assert.equal(v.state.output.value,null);}
});

test('a false condition without else completes without pretending that a skipped result was output',()=>{
    const c=new IntroComparison({expressions:['if(a>3){b=7;}','if(a>1){b=7;}'],variables:{a:2,b:9}});c.goto(c.view().end);const v=c.view(),html=renderIntroComparison(v),a=branchPanel(html,'left'),b=branchPanel(html,'right');assert.equal(v.left.state.output.value,null);assert.equal(v.left.state.ram.v1,9);assert.ok(a.includes('실행 완료'));assert.ok(a.includes('출력문 없음'));assert.ok(a.includes('실행할 블록 없음'));assert.ok(!a.includes('출력 완료'));assert.equal(count(a,'data-scene-token='),0);assert.equal(v.right.state.output.value,7);assert.ok(b.includes('RAM 관찰'));
});

test('nested conditional history keeps both skipped regions visible after later selected statements execute',()=>{
    const source='if(a>0){if(b>0){r=1;}else{r=2;}}else{r=3;}',s=structured(source,{a:1,b:0,r:9});s.goto(s.view().end);const v=s.view(),html=renderIntro(v,{selected:'memory'});assert.equal(v.state.branchHistory.length,2);assert.equal(v.state.output.value,2);assert.equal(decodeText(sourceCode(html)),source);const skipped=v.state.branchHistory.flatMap(record=>record.skippedRanges);for(const [start,end] of skipped){const parts=sourceParts(html).filter(part=>start<=part.start&&part.end<=end);assert.ok(parts.length);assert.ok(parts.every(part=>part.className.includes('is-expression-skipped')));}assert.ok(sourceParts(html).some(part=>part.text.includes('r=2')&&part.className.includes('is-expression-chosen')));
});

test('list index read and resolution show the real element value address and bounded active RAM cells',()=>{
    const s=structured('values[i]',{values:[2,4,6],i:1}),stages=views(s),pending=stages.find(v=>v.step.focus.phase==='index-read'),resolved=stages.find(v=>v.step.focus.phase==='index'),access=resolved.step.focus.listAccesses[0],html=renderIntro(resolved,{selected:'memory'});assert.equal(access.index,1);assert.equal(access.address,2);assert.ok(html.includes('data-list-index="1"'));assert.ok(html.includes(`data-access-slot="${access.slot}"`));assert.ok(html.includes('values[1]'));assert.ok(html.includes('RAM[2] · <strong>4</strong>'));assert.ok(html.includes('길이 3/16'));assert.ok(html.includes('여유 13칸'));assert.ok(count(html,'data-ram-slot=')<=3);const prepared=renderIntro(pending,{selected:'cpu'});assert.ok(prepared.includes('위치 확인 전'));assert.ok(!prepared.includes('data-access-slot='));assert.ok(!prepared.includes('undefined'));assert.equal(stages.at(-1).state.output.value,4);
});

test('element assignment preserves its old fixed RAM cell through computation and shows the actual overwrite',()=>{
    const s=structured('values[i]=values[i]+1',{values:[2,4,6],i:1}),stages=views(s),compute=stages.find(v=>v.step.focus.phase==='compute'),written=stages.find(v=>v.step.focus.assignment===true),slot=written.step.focus.resultSlot;assert.equal(slot,'v2');assert.equal(compute.state.ram[slot],4);assert.equal(compute.state.cpu.result,5);const html=renderIntro(written,{selected:'memory'}),cell=ramCell(html,slot);assert.ok(cell.includes('data-assignment-write="true"'));assert.ok(cell.includes('data-ram-address="2"'));assert.ok(cell.includes('title="4">4</span>'));assert.ok(cell.includes('<b>5</b>'));assert.ok(html.includes('오른쪽 결과를 <strong>values[1]</strong>에 저장'));assert.ok(html.includes('values[1] = 5'));assert.deepEqual(written.definition.variables.values,[2,4,6]);assert.equal(stages.at(-1).state.output.value,5);
});

test('invalid list indices do not fabricate an element address or a successful read',()=>{
    for(const [values,i] of [[[2,4,6],3],[[2,4,6],0.5],[[],0]]){const s=structured('values[i]',{values,i});s.goto(s.view().end);const v=s.view(),html=renderIntro(v,{selected:'cpu'});assert.equal(v.state.status,'fault');assert.equal(v.state.output.value,null);assert.ok(html.includes('범위 확인 실패'));assert.ok(!html.includes('data-access-slot='));assert.equal(count(html,'data-scene-token='),0);assert.ok(!html.includes('undefined'));assert.ok(!html.includes('NaN'));}
});

test('list reserved cells do not shift the labels of later scalar inputs',()=>{
    const s=structured('values[i]',{values:[2,4,6],i:1}),v=s.goto(5),html=renderIntro(v,{selected:'input'});assert.deepEqual(v.definition.inputSlots,['v0','v1','v2','v3','v17']);assert.equal(v.state.input.values.length,5);assert.ok(html.includes('초기값 i=1'));assert.ok(!html.includes('values[3] · 전달한 값'));assert.ok(html.includes('RAM[17]'));
});

test('append writes an available reserved cell before changing the length header and then outputs the current list',()=>{
    const s=structured('values.append(5)',{values:[2,4,6]}),stages=views(s),written=stages.find(v=>v.step.focus.phase==='write'&&v.step.focus.mutationId),length=stages.find(v=>v.step.focus.phase==='length'),list=written.state.lists.values,slot=written.step.focus.resultSlot;assert.equal(list.length,3);assert.equal(written.state.ram[slot],5);const cell=ramCell(renderIntro(written,{selected:'memory'}),slot);assert.ok(cell.includes('data-mutation-write="true"'));assert.ok(cell.includes('원소 저장'));assert.ok(cell.includes('is-list-spare'));const after=renderIntro(length,{selected:'memory'}),header=ramCell(after,list.headerSlot);assert.equal(length.state.lists.values.length,4);assert.ok(header.includes('data-mutation-write="true"'));assert.ok(header.includes('title="3">3</span>'));assert.ok(header.includes('<b>4</b>'));assert.ok(header.includes('길이 갱신'));assert.deepEqual(stages.at(-1).state.output.value,[2,4,6,5]);assert.ok(renderIntro(stages.at(-1),{selected:'output'}).includes('values = [2, 4, 6, 5]'));
});

test('insert shifts backwards through the fixed cells and clearly marks the temporary duplicate values as moving',()=>{
    const s=structured('values.insert(1,5)',{values:[2,4,6]}),stages=views(s),shifts=stages.filter(v=>v.step.focus.phase==='write'&&v.step.focus.shift);assert.deepEqual(shifts.map(v=>[v.step.focus.shift.fromIndex,v.step.focus.shift.toIndex]),[[2,3],[1,2]]);for(const v of shifts){const html=renderIntro(v,{selected:'memory'}),to=v.step.focus.shift.toSlot;assert.equal(v.state.lists.values.length,3);assert.ok(html.includes('이동 중'));assert.ok(html.includes('넣을 값 5'));assert.ok(html.includes('is-list-moving'));assert.ok(ramCell(html,to).includes('data-mutation-write="true"'));assert.ok(count(html,'data-ram-slot=')<=3);assert.ok(html.includes(`values[${v.step.focus.shift.fromIndex}]`));}assert.deepEqual(stages.at(-1).state.output.value,[2,5,4,6]);
});

test('pop shifts forwards clears the tail and updates length last without resurrecting a removed configured value',()=>{
    const s=structured('values.pop(0)',{values:[2,4,6]}),stages=views(s),shifts=stages.filter(v=>v.step.focus.phase==='write'&&v.step.focus.shift);assert.deepEqual(shifts.map(v=>[v.step.focus.shift.fromIndex,v.step.focus.shift.toIndex]),[[1,0],[2,1]]);const clear=stages.find(v=>v.step.focus.phase==='clear'),slot=clear.step.focus.resultSlot,html=renderIntro(clear,{selected:'memory'}),cell=ramCell(html,slot);assert.equal(clear.state.lists.values.length,3);assert.equal(clear.state.ram[slot],null);assert.ok(cell.includes('data-mutation-write="true"'));assert.ok(cell.includes('title="6">6</span>'));assert.ok(cell.includes('<b>비어 있음</b>'));assert.ok(cell.includes('빈 칸으로 비움'));assert.ok(!html.includes('values[2] = 6'));const length=stages.find(v=>v.step.focus.phase==='length');assert.equal(length.state.lists.values.length,2);assert.ok(renderIntro(length,{selected:'memory'}).includes('길이 갱신'));assert.deepEqual(stages.at(-1).state.output.value,[4,6]);
});


test('empty and full list failures preserve length and never invent a write while an empty append outputs a real one-element list',()=>{
    for(const [source,values] of [['values.pop()',[]],['values.append(5)',Array(16).fill(2)]]){const s=structured(source,{values});s.goto(s.view().end);const v=s.view(),html=renderIntro(v,{selected:'memory'});assert.equal(v.state.status,'fault');assert.equal(v.state.lists.values.length,values.length);assert.equal(v.state.output.value,null);assert.ok(!html.includes('data-mutation-write='));assert.equal(count(html,'data-scene-token='),0);assert.ok(count(html,'data-ram-slot=')<=3);assert.ok(!html.includes('undefined'));}
    const s=structured('values.append(5)',{values:[]});s.goto(s.view().end);const html=renderIntro(s.view(),{selected:'output'});assert.deepEqual(s.view().state.output.value,[5]);assert.ok(html.includes('values = [5]'));assert.equal(s.view().state.lists.values.length,1);
});

test('list outputs preserve exact fractions and later scalar results remain scalar',()=>{
    for(const [source,expected] of [['values.append(1/3)',[2,1/3]],['values.append(0.1+0.2)',[2,0.3]]]){const s=structured(source,{values:[2]});s.goto(s.view().end);const v=s.view(),html=renderIntro(v,{selected:'output'});assert.deepEqual(v.state.output.value,expected);assert.ok(!html.includes('0.30000000000000004'));assert.ok(!html.includes('0.3333333333333333'));if(source.includes('1/3')){assert.deepEqual(v.state.exact.output[1],{numerator:1,denominator:3});assert.ok(html.includes('values = [2, 1/3 ≈ 0.33333333]'));}}
    const s=structured('values.append(5); a=values[0]+1',{values:[2],a:0});s.goto(s.view().end);assert.equal(s.view().state.output.value,3);assert.ok(renderIntro(s.view(),{selected:'output'}).includes('a = 3'));assert.ok(renderIntro(s.view(),{selected:'output'}).includes('출력문 없음'));
});

test('list comparison panels maintain independent arrays addresses true completion stages and selected mobile branch',()=>{
    const c=new IntroComparison({expressions:['values.insert(1,5)','values.pop(0)'],variables:{values:[2,4,6]},selected:'right'});c.goto(c.view().end);const v=c.view(),html=renderIntroComparison(v,{selected:'memory'}),a=branchPanel(html,'left'),b=branchPanel(html,'right');assert.deepEqual(v.left.state.output.value,[2,5,4,6]);assert.deepEqual(v.right.state.output.value,[4,6]);assert.equal(v.left.state.lists.values.baseAddress,0);assert.equal(v.right.state.lists.values.baseAddress,0);assert.ok(html.includes('data-show-branch="right"'));assert.equal(comparedValue(a,'output'),'출력문 없음');assert.equal(comparedValue(b,'output'),'출력문 없음');assert.ok(a.includes(`실제 학습 단계 ${v.left.cursor} / ${v.left.end}`)||a.includes(`${v.left.cursor}단계 · 실행 완료`));assert.ok(b.includes(`${v.right.cursor}단계 · 실행 완료`));assert.deepEqual(v.left.definition.variables.values,[2,4,6]);assert.deepEqual(v.right.definition.variables.values,[2,4,6]);
});

test('extended condition index and mutation scenes preserve frozen state real transfer pairs and deterministic rewind in every device layout',()=>{
    for(const [source,variables] of [['if(a>2){b=a*2;}else{b=0;}',{a:3,b:0}],['if(a>2){b=0;}',{a:1,b:9}],['values[i]=values[i]+1',{values:[2,4,6],i:1}],['values.insert(1,5); values.pop(0)',{values:[2,4,6]}],['values[i]',{values:[2],i:2}]]){const s=structured(source,variables),stages=[];for(let cursor=0;cursor<=s.view().end;cursor++){const v=freeze(s.goto(cursor)),before=JSON.stringify(v);stages[cursor]=renderIntro(v,{selected:'memory'});for(const selected of ['system',...devices]){const html=renderIntro(v,{selected}),transfer=v.cursor>0&&!v.state.fault&&v.step.from!==v.step.to&&v.step.token!==null;assert.equal(decodeText(sourceCode(html)),source);assert.equal(count(html,'data-scene-token="intro-transfer"'),transfer?1:0);assert.equal(count(html,'data-scene-final="intro-transfer"'),transfer?1:0);assert.equal(JSON.stringify(v),before);assert.ok(!html.includes('undefined'));assert.ok(!html.includes('NaN'));assert.ok(!html.includes('Infinity'));if(selected==='memory')assert.ok(count(html,'data-ram-slot=')<=3);}}
        for(let cursor=s.view().end;cursor>=0;cursor--)assert.equal(renderIntro(s.goto(cursor),{selected:'memory'}),stages[cursor]);
    }
});


test('final metadata keeps mutation index resolution visible and conditional operand arithmetic in the arithmetic CPU view',()=>{
    const mutation=structured('values.insert(1,5)',{values:[2,4,6]}),indexed=views(mutation).find(v=>v.step.focus.phase==='index'),html=renderIntro(indexed,{selected:'cpu'});assert.equal(indexed.step.focus.mutationId,indexed.state.mutation.id);assert.ok(html.includes('data-list-index="1"'));assert.ok(html.includes('data-access-slot='));assert.ok(html.includes('values[1]'));
    const conditional=structured('if(a+1>2){b=1;}else{b=0;}',{a:2,b:9}),operand=views(conditional).find(v=>v.step.focus.phase==='read'&&v.state.cpu.operation==='add'),rendered=renderIntro(operand,{selected:'cpu'});assert.ok(operand.step.focus.conditionId);assert.ok(rendered.includes('계산할 값을 준비했어요.'));assert.ok(rendered.includes('<b>2 + 1</b>'));assert.ok(!rendered.includes('비교할 값을 준비해요.'));
});


test('a false condition without an else block shows a skipped CPU path in overview and focus while a real else remains explicit',()=>{
    const empty=structured('if(values.length>0){values.pop();}',{values:[]});empty.goto(empty.view().end);const view=freeze(empty.view()),before=JSON.stringify(view);assert.equal(view.end,6);assert.equal(view.step.focus.phase,'branch');assert.equal(view.state.condition.result,false);assert.equal(view.state.condition.selection,'else');assert.deepEqual(view.state.condition.selectedRanges,[]);
    for(const selected of ['system','cpu']){const html=renderIntro(view,{selected});assert.ok(html.includes('거짓 · 건너뜀'));assert.ok(!html.includes('거짓 · else'));assert.ok(html.includes('실행할 블록 없음'));assert.ok(!html.includes('<b>else 실행</b>'));assert.equal(JSON.stringify(view),before);}
    const otherwise=structured('if(a>2){b=1;}else{b=0;}',{a:1,b:9}),branch=views(otherwise).find(v=>v.step.focus.phase==='branch'),html=renderIntro(branch,{selected:'cpu'});assert.ok(html.includes('거짓 · else'));assert.ok(html.includes('<b>else 실행</b>'));assert.ok(!html.includes('거짓 · 건너뜀'));
});


const loopSource='while(i<values.length){sum=sum+values[i]; i=i+1;}';
const loopSession=()=>structured(loopSource,{values:[2,4,6],i:0,sum:0});
const namedSlot=(view,name)=>view.definition.slots.find(slot=>slot.variable===name).id;

test('while sum and index writes show each real overwrite and retain the original final-output rule',()=>{
    const s=loopSession();assert.equal(s.view().end,58);
    for(const [cursor,name,before,after] of [[17,'sum',0,2],[32,'sum',2,6],[47,'sum',6,12],[21,'i',0,1],[36,'i',1,2],[51,'i',2,3]]){const v=s.goto(cursor),id=namedSlot(v,name),html=renderIntro(v,{selected:'memory'}),cell=ramCell(html,id);assert.equal(v.step.before.ram[id],before);assert.equal(v.state.ram[id],after);assert.ok(cell.includes('data-assignment-write="true"'));assert.ok(cell.includes(`title="${before}">${before}</span>`));assert.ok(cell.includes(`<b>${after}</b>`));assert.ok(html.includes(`data-loop-iteration="${v.step.focus.loopIteration}"`));}
    const final=s.goto(58),html=renderIntro(final,{selected:'cpu'});assert.equal(final.state.ram[namedSlot(final,'sum')],12);assert.equal(final.state.ram[namedSlot(final,'i')],3);assert.equal(final.state.output.value,3);assert.ok(html.includes('sum=12 · i=3 · values 길이 3'));assert.ok(html.includes('반복 종료'));assert.deepEqual(final.definition.variables,{values:[2,4,6],i:0,sum:0});
});

test('while checks read current RAM operands and distinguish the fourth check from the three completed bodies',()=>{
    const s=loopSession(),stages=views(s),reads=stages.filter(v=>v.step.focus.phase==='read'&&v.step.focus.conditionId==='l0'),comparisons=stages.filter(v=>v.step.focus.phase==='compare'),branches=stages.filter(v=>v.step.focus.phase==='branch');assert.deepEqual(reads.map(v=>[v.state.condition.left,v.state.condition.right]),[[0,3],[1,3],[2,3],[3,3]]);assert.deepEqual(comparisons.map(v=>v.state.condition.result),[true,true,true,false]);for(const v of reads)assert.ok(renderIntro(v,{selected:'cpu'}).includes(`<b>${v.state.condition.left} · 3</b>`));for(const v of comparisons){assert.equal(v.state.condition.selection,null);assert.ok(renderIntro(v).includes('경로 선택 전'));}
    assert.deepEqual(branches.map(v=>v.state.condition.selection),['body','body','body','exit']);const exit=branches.at(-1),html=renderIntro(exit,{selected:'cpu'});assert.equal(exit.cursor,56);assert.ok(html.includes('3회 완료 · 4번째 조건'));assert.ok(html.includes('거짓 · 종료'));assert.ok(html.includes('<b>반복 종료</b>'));assert.ok(!html.includes('else 실행'));assert.ok(html.includes('sum=12'));assert.ok(html.includes('i=3'));assert.ok(html.includes('values 길이 3'));const memory=renderIntro(exit,{selected:'memory'});for(const name of ['sum','i'])assert.ok(memory.includes(`data-ram-slot="${namedSlot(exit,name)}"`));const overview=renderIntro(exit);assert.ok(overview.includes('sum=12 · i=3 · 길이3'));
});

test('loop-back is a separate control scene with condition focus and no stale if or arithmetic result display',()=>{
    const s=loopSession();for(const [cursor,iteration] of [[22,1],[37,2],[52,3]]){const v=s.goto(cursor),html=renderIntro(v,{selected:'cpu'});assert.equal(v.step.focus.phase,'loop-back');assert.equal(v.state.loop.completed,iteration);assert.ok(html.includes('다시 조건으로'));assert.ok(html.includes('새 조건 판정 대기'));assert.ok(html.includes(`data-loop-iteration="${iteration}"`));assert.equal(count(html,'data-condition-id='),0);assert.equal(count(html,'data-scene-token='),0);const active=sourceParts(html).filter(part=>part.className.includes('is-expression-current')).map(part=>part.text).join('');assert.equal(active,loopSource.slice(...v.definition.loops[0].conditionRange));}
});

test('loop element indices resolve to the same fixed list addresses while body arithmetic remains arithmetic',()=>{
    const s=loopSession(),stages=views(s),indices=stages.filter(v=>v.step.focus.phase==='index');assert.deepEqual(indices.map(v=>v.step.focus.listAccesses[0].index),[0,1,2]);assert.deepEqual(indices.map(v=>v.step.focus.listAccesses[0].address),[2,3,4]);for(const v of indices){const access=v.step.focus.listAccesses[0],html=renderIntro(v,{selected:'memory'});assert.ok(html.includes(`values[${access.index}]`));assert.ok(html.includes(`RAM[${access.address}] · <strong>${[2,4,6][access.index]}</strong>`));assert.ok(count(html,'data-ram-slot=')<=3);}
    for(const cursor of [16,31,46]){const v=s.goto(cursor),html=renderIntro(v,{selected:'cpu'});assert.equal(v.state.cpu.operation,'add');assert.ok(html.includes(v.state.cpu.equation));assert.ok(html.includes('준비된 값으로 계산했어요.'));assert.ok(!html.includes('비교할 값을 준비해요.'));}
});

test('a new while check clears prior-iteration if skip ranges and loop-back hides the stale inner if pill',()=>{
    const source='while(i<2){if(i==0){s=s+1;}else{s=s+2;}; i=i+1;}',s=structured(source,{i:0,s:0}),stages=views(s),firstIf=stages.find(v=>v.step.focus.phase==='branch'&&v.state.condition.id!=='l0'),nextCheck=stages.find(v=>v.step.focus.phase==='control'&&v.state.loop?.check===2&&v.step.focus.conditionId==='l0');assert.ok(sourceParts(renderIntro(firstIf)).some(part=>part.className.includes('is-expression-skipped')));assert.ok(!sourceParts(renderIntro(nextCheck)).some(part=>part.className.includes('is-expression-skipped')));assert.equal(nextCheck.state.condition.selection,null);
    const back=stages.find(v=>v.step.focus.phase==='loop-back'),html=renderIntro(back,{selected:'cpu'});assert.equal(count(html,'data-condition-id='),0);assert.ok(html.includes('다시 조건으로'));const secondIf=stages.find(v=>v.step.focus.phase==='branch'&&v.state.condition.id!=='l0'&&v.state.loop.iteration===2),parts=sourceParts(renderIntro(secondIf));for(const [a,b] of secondIf.state.condition.selectedRanges)assert.ok(parts.filter(part=>a<=part.start&&part.end<=b).every(part=>!part.className.includes('is-expression-skipped')));assert.equal(s.goto(s.view().end).state.ram[namedSlot(s.view(),'s')],3);
});

test('an initially false while greys its unexecuted body without claiming any iteration or output',()=>{
    const s=structured('while(i<0){sum=sum+1; i=i+1;}',{i:0,sum:9});s.goto(s.view().end);const v=s.view(),html=renderIntro(v,{selected:'memory'});assert.equal(v.state.loop.iteration,0);assert.equal(v.state.loop.completed,0);assert.equal(v.state.loop.check,1);assert.equal(v.state.output.value,null);assert.equal(v.state.ram[namedSlot(v,'sum')],9);assert.ok(html.includes('0회 완료 · 1번째 조건'));assert.ok(html.includes('반복 종료'));assert.ok(!html.includes('else 실행'));for(const part of sourceParts(html).filter(part=>v.definition.loops[0].bodyRange[0]<=part.start&&part.end<=v.definition.loops[0].bodyRange[1]))assert.ok(part.className.includes('is-expression-skipped'));assert.equal(count(html,'data-scene-token='),0);
});

test('nested loops display the current stack and resume the outer loop without the exited inner condition pill',()=>{
    const source='while(i<2){j=0; while(j<2){sum=sum+1; j=j+1;}; i=i+1;}',s=structured(source,{i:0,j:0,sum:0}),stages=views(s),inner=stages.find(v=>v.state.loopStack.length===2&&v.step.focus.phase==='write'),html=renderIntro(inner,{selected:'memory'});assert.equal(s.view().end,99);assert.ok(html.includes('깊이 2'));assert.ok(html.includes('바깥 1회차 → 현재 1회차'));assert.ok(html.includes(`data-loop-id="${inner.step.focus.loopId}"`));const resumed=stages.find(v=>v.step.focus.phase==='write'&&v.state.loopStack.length===1&&v.step.focus.loopId==='l0'&&v.step.focus.resultSlot===namedSlot(v,'i')&&v.state.condition?.id!=='l0');assert.ok(resumed);const resumedHtml=renderIntro(resumed,{selected:'cpu'});assert.ok(resumedHtml.includes('data-loop-id="l0"'));assert.equal(count(resumedHtml,'data-condition-id='),0);const final=stages.at(-1);assert.equal(final.state.loopEntries,6);assert.equal(final.state.ram[namedSlot(final,'sum')],4);
});

test('loop and step limits display the recorded fault and preserve partial RAM state without inventing completion',()=>{
    for(const [source,variables,code,end] of [['while(i<999999){i=i+1;}',{i:0},'LOOP_LIMIT',1160],['while(i<999999){values.insert(0,1);values.pop();i=i+1;}',{i:0,values:Array(15).fill(2)},'STEP_LIMIT',2048]]){const s=structured(source,variables);s.goto(s.view().end);const v=freeze(s.view()),before=JSON.stringify(v),html=renderIntro(v,{selected:'memory'});assert.equal(v.end,end);assert.equal(v.state.fault.code,code);assert.equal(v.step.focus.phase,'limit');assert.ok(html.includes(code==='LOOP_LIMIT'?'반복 한도로 중단':'단계 한도로 중단'));assert.equal(v.state.output.value,null);assert.equal(count(html,'data-scene-token='),0);assert.ok(!html.includes('undefined'));assert.ok(!html.includes('NaN'));assert.equal(JSON.stringify(v),before);if(code==='LOOP_LIMIT'){assert.equal(v.state.loopEntries,128);assert.equal(v.state.ram[namedSlot(v,'i')],128);}else{assert.deepEqual(v.step.before.ram,v.state.ram);assert.deepEqual(v.step.before.cpu,v.state.cpu);}}
});

test('while comparison branches show independent iteration counts and clamped true completion stages',()=>{
    const c=new IntroComparison({expressions:[loopSource,'while(i<2){sum=sum+values[i]; i=i+1;}'],variables:{values:[2,4,6],i:0,sum:0},selected:'right',cursor:58}),v=c.view(),html=renderIntroComparison(v,{selected:'memory'}),a=branchPanel(html,'left'),b=branchPanel(html,'right');assert.equal(v.left.cursor,58);assert.equal(v.right.cursor,44);assert.equal(v.left.state.output.value,3);assert.equal(v.right.state.output.value,2);assert.ok(a.includes('sum=12 · i=3 · values 길이 3'));assert.ok(b.includes('sum=6 · i=2 · values 길이 3'));assert.ok(a.includes('3회 완료 · 4번째 조건'));assert.ok(b.includes('2회 완료 · 3번째 조건'));assert.ok(b.includes('44단계 · 실행 완료'));assert.ok(html.includes('data-show-branch="right"'));assert.equal(comparedValue(a,'output'),'출력문 없음');assert.equal(comparedValue(b,'output'),'출력문 없음');
});

test('while scenes keep frozen state source ranges real transfer anchors and rewind deterministic in every device layout',()=>{
    for(const [source,variables] of [[loopSource,{values:[2,4,6],i:0,sum:0}],['while(i<2){if(i==0){sum=sum+1;}else{sum=sum+2;}; i=i+1;}',{i:0,sum:0}]]){const s=structured(source,variables),stages=[];for(let cursor=0;cursor<=s.view().end;cursor++){const v=freeze(s.goto(cursor)),before=JSON.stringify(v);stages[cursor]=renderIntro(v,{selected:'memory'});for(const selected of ['system',...devices]){const html=renderIntro(v,{selected}),transfer=v.cursor>0&&!v.state.fault&&v.step.from!==v.step.to&&v.step.token!==null;assert.equal(decodeText(sourceCode(html)),source);assert.equal(count(html,'data-scene-token="intro-transfer"'),transfer?1:0);assert.equal(count(html,'data-scene-final="intro-transfer"'),transfer?1:0);assert.equal(JSON.stringify(v),before);assert.ok(!html.includes('undefined'));assert.ok(!html.includes('NaN'));if(selected==='memory')assert.ok(count(html,'data-ram-slot=')<=3);}}
        for(let cursor=s.view().end;cursor>=0;cursor--)assert.equal(renderIntro(s.goto(cursor),{selected:'memory'}),stages[cursor]);
    }
});


const currentCode=html=>html.match(/<code class="osi-current-code"[^>]*>([\s\S]*?)<\/code>/)?.[1]??'';

test('compact main surface contains only the current statement and essential controls before the device board',()=>{
    const v=loopSession().goto(32),html=renderCompactIntro(v,{selected:'memory'});assert.equal(decodeText(currentCode(html)),'sum=sum+values[i]');assert.equal(count(html,'data-compact-band'),1);assert.equal(count(html,'data-action="intro-source-inspect"'),1);assert.equal(count(html,'data-action="intro-inputs"'),1);assert.equal(count(html,'data-action="intro-compare"'),1);assert.ok(!html.includes('data-source-expression'));assert.ok(!html.includes('osi-variable-bindings'));assert.ok(!html.includes('osi-focus-tabs'));assert.ok(!html.includes('osi-step-head'));assert.ok(!html.includes('osi-loop-values'));assert.ok(!html.includes('osi-step-count'));assert.ok(html.includes('while 2회'));assert.ok(html.includes('data-ram-slot="v18"'));assert.equal(count(html,'data-scene-token="intro-transfer"'),1);assert.equal(count(html,'data-scene-final="intro-transfer"'),1);
});

test('full source inspector retains exact original text offsets and explanations without adding another motion scene',()=>{
    const source='  while(i<values.length){\n sum=sum+values[i]; i=i+1;\n} ',v=structured(source,{values:[2,4,6],i:0,sum:0}).goto(32),before=JSON.stringify(v),full=renderIntroSource(freeze(v),{full:true}),parts=sourceParts(full);assert.equal(decodeText(sourceCode(full)),source);assert.equal(parts.map(part=>part.text).join(''),source);for(const part of parts)assert.equal(part.text,source.slice(part.start,part.end));assert.ok(full.includes(v.step.reason));assert.ok(full.includes('osi-variable-bindings'));assert.ok(full.includes('data-intro-source-full="true"'));assert.equal(count(full,'data-beginner-scene='),0);assert.equal(count(full,'data-scene-token='),0);assert.equal(JSON.stringify(v),before);
});

test('compact comparison omits the shared full program and keeps one current line per scoped device scene',()=>{
    const c=new IntroComparison({expressions:[loopSource,'while(i<2){sum=sum+values[i]; i=i+1;}'],variables:{values:[2,4,6],i:0,sum:0},cursor:58}),v=c.view(),html=renderCompactComparison(v,{selected:'memory',branch:'right'});assert.equal(count(html,'data-current-source'),2);assert.equal(count(html,'data-compact-band'),2);assert.equal(count(html,'data-action="intro-inputs"'),1);assert.equal(count(html,'data-action="intro-compare"'),1);assert.equal(count(html,'data-action="intro-source-inspect"'),2);assert.equal(count(html,'data-beginner-scene="intro"'),2);assert.ok(!html.includes('data-source-expression'));assert.ok(!html.includes('osi-variable-bindings'));assert.ok(!html.includes('osi-branch-expression'));assert.ok(html.includes('data-show-branch="right"'));assert.equal(comparedValue(branchPanel(html,'left'),'output'),'출력문 없음');assert.equal(comparedValue(branchPanel(html,'right'),'output'),'출력문 없음');
});

test('compact current code keeps real highlighted source ranges while moving complete programs to the inspector',()=>{
    const s=loopSession();for(const cursor of [0,8,11,15,22,32,53,56]){const v=s.goto(cursor),html=renderCompactIntro(v),code=html.match(/<code class="osi-current-code"[^>]*data-source-window-start="(\d+)" data-source-window-end="(\d+)"[^>]*>([\s\S]*?)<\/code>/);assert.ok(code);assert.equal(decodeText(code[3]),loopSource.slice(Number(code[1]),Number(code[2])));assert.ok(Number(code[2])-Number(code[1])<loopSource.length);if(cursor===22)assert.ok(html.includes('다시 조건으로')||html.includes('복귀'));}
});

test('compact flow keeps editable settings accessible and never shows a future answer or full variable wall',()=>{
    const v=new IntroSession({example:'flow',values:[2,4,6],operations:['add','multiply']}).view(),html=renderCompactIntro(v);assert.ok(html.includes('aria-label="수식·변수 바꾸기"'));assert.ok(html.includes('전체 코드'));assert.ok(html.includes('data-action="intro-compare"'));assert.equal(decodeText(currentCode(html)),'(2 + 4) × 6');assert.ok(!html.includes('48'));assert.ok(!html.includes('36'));assert.ok(!html.includes('osi-variable-bindings'));assert.ok(!html.includes('data-action="intro-grouping"'));
});

test('compact renderers and inspector exports preserve frozen states and isolate returned RAM metadata',()=>{
    const v=freeze(loopSession().goto(32)),before=JSON.stringify(v),slots=introRamSlots(v);slots[0].label='changed';assert.notEqual(introRamSlots(v)[0].label,'changed');assert.ok(renderIntroStack(v).includes('호출 중인 함수가 없습니다.'));for(const selected of ['system',...devices]){const html=renderCompactIntro(v,{selected});assert.equal(count(html,'data-scene-token="intro-transfer"'),1);assert.equal(count(html,'data-scene-final="intro-transfer"'),1);assert.equal(JSON.stringify(v),before);}assert.equal(renderIntroSource(v),renderIntroSource(v));
});


const stackFixture=()=>{
    const v=expressionView('2+4',4),frame={id:'frame1',function:'total',callId:'call1',depth:1,base:3,size:2,returnAddress:0,params:{items:'stack0'},locals:{acc:'stack1'},temps:{},phase:'active'};v.definition.stack={baseAddress:3,capacity:128,maxDepth:8,maxCalls:128};v.state.callStack=[frame];v.state.stackCells=[{index:0,address:3,slot:'stack0',label:'total.items',value:1,exact:{numerator:1,denominator:1},frameId:'frame1',kind:'parameter',alias:{list:'values',headerSlot:'v1'}},{index:1,address:4,slot:'stack1',label:'total.acc',value:6,exact:{numerator:6,denominator:1},frameId:'frame1',kind:'local'}];v.state.ram.stack0=1;v.state.ram.stack1=6;v.state.exact.ram.stack0={numerator:1,denominator:1};v.state.exact.ram.stack1={numerator:6,denominator:1};v.step.before=structuredClone(v.state);v.step.before.ram.stack1=2;v.step.before.exact.ram.stack1={numerator:2,denominator:1};v.step.focus.stackSlots=['stack1'];return v;
};

test('active physical stack RAM metadata exposes the current frame labels and isolates nested alias data',()=>{
    const v=freeze(stackFixture()),before=JSON.stringify(v),slots=introRamSlots(v),parameter=slots.find(slot=>slot.id==='stack0'),local=slots.find(slot=>slot.id==='stack1');assert.equal(parameter.address,3);assert.equal(parameter.variable,'items');assert.equal(local.variable,'acc');assert.equal(local.label,'total.acc');assert.equal(local.active,true);assert.equal(local.physicalStack,true);parameter.alias.list='changed';assert.equal(introRamSlots(v).find(slot=>slot.id==='stack0').alias.list,'values');assert.equal(JSON.stringify(v),before);const full=renderIntroStack(v);assert.ok(full.includes('total · 깊이 1'));assert.ok(full.includes('values 참조'));assert.ok(full.includes('total.acc'));assert.ok(full.includes('RAM[4]'));assert.ok(full.includes('2</span>'));assert.ok(full.includes('<b>6</b>'));
});

test('frame cleanup inspector preserves before labels while showing released cells as empty rather than active locals',()=>{
    const v=stackFixture();v.step.focus.phase='frame-pop';v.step.focus.stackSlots=['stack0','stack1'];v.state.callStack=[];for(const cell of v.state.stackCells){cell.frameId=null;cell.label='여유 칸';cell.kind='free';cell.value=null;cell.alias=null;v.state.ram[cell.slot]=null;v.state.exact.ram[cell.slot]=null;}const before=JSON.stringify(v),slots=introRamSlots(freeze(v)).filter(slot=>slot.physicalStack);assert.equal(slots.length,2);assert.ok(slots.every(slot=>!slot.active&&slot.released));assert.equal(slots[1].label,'total.acc');const full=renderIntroStack(v);assert.ok(full.includes('0개 호출 프레임'));assert.ok(full.includes('반환 완료 · 프레임 해제'));assert.ok(full.includes('total.items'));assert.ok(full.includes('비어 있음'));assert.equal(JSON.stringify(v),before);
});

const forSource='for(i=0;i<values.length;i=i+1){sum=sum+values[i];}';
const proceduralInitial={values:[2,4,6],i:0,sum:0};
const totalSource='function total(items){let acc=0; let j=0; for(j=0;j<items.length;j=j+1){acc=acc+items[j];} return acc;} sum=total(values);';
const totalSession=()=>structured(totalSource,proceduralInitial);

test('for separates real initialization body update and condition-return scenes without expanding the main program',()=>{
    const s=structured(forSource,proceduralInitial),stages=views(s);assert.equal(s.view().end,62);
    const init=s.goto(11),initHtml=renderCompactIntro(init,{selected:'memory'});assert.equal(init.step.focus.loopPart,'init');assert.equal(decodeText(currentCode(initHtml)),'i=0');assert.ok(initHtml.includes('for 초기화'));
    for(const [cursor,after] of [[25,1],[40,2],[55,3]]){const v=s.goto(cursor),html=renderCompactIntro(v,{selected:'memory'});assert.equal(v.step.focus.loopPart,'update');assert.equal(v.state.ram[namedSlot(v,'i')],after);assert.equal(decodeText(currentCode(html)),'i=i+1');assert.ok(html.includes(`for ${after}회 · 갱신`));assert.ok(ramCell(html,namedSlot(v,'i')).includes('data-assignment-write="true"'));}
    for(const v of stages.filter(v=>v.step.focus.phase==='loop-back')){const html=renderCompactIntro(v,{selected:'cpu'});assert.equal(v.step.focus.loopPart,'back');assert.ok(html.includes('복귀'));assert.ok(html.includes('새 조건 판정 대기'));assert.equal(count(html,'data-scene-token='),0);}
    const exit=stages.findLast(v=>v.step.focus.phase==='branch'),html=renderCompactIntro(exit,{selected:'memory'});assert.equal(exit.state.condition.result,false);assert.equal(exit.state.loop.completed,3);assert.ok(html.includes('for 종료 · 3회'));assert.ok(!html.includes('else 실행'));assert.ok(renderIntroSource(exit).includes('for 조건'));assert.ok(renderCompactIntro(stages.at(-1)).includes('합계(sum) 12 · 반복 횟수 3회'));
});

test('for and while comparison keeps independent actual stages and the same sum and index in RAM',()=>{
    const v=new IntroComparison({expressions:[forSource,loopSource],variables:proceduralInitial,cursor:62,selected:'right'}).view(),html=renderCompactComparison(v,{selected:'memory',branch:'right'});assert.equal(v.left.cursor,62);assert.equal(v.right.cursor,58);assert.equal(v.left.state.ram[namedSlot(v.left,'sum')],12);assert.equal(v.right.state.ram[namedSlot(v.right,'sum')],12);assert.equal(v.left.state.output.value,3);assert.equal(v.right.state.output.value,3);assert.ok(html.includes('data-show-branch="right"'));assert.equal(count(html,'data-current-source'),2);assert.equal(count(html,'data-source-expression'),0);assert.ok(html.includes('aria-label="비교할 코드 선택"'));assert.equal(comparedValue(branchPanel(html,'left'),'output'),'출력문 없음');assert.equal(comparedValue(branchPanel(html,'right'),'output'),'출력문 없음');
});

test('function declarations remain complete in the inspector while the main line follows the actual call location',()=>{
    const v=totalSession().view(),main=renderCompactIntro(v),full=renderIntroSource(v);assert.equal(v.end,80);assert.equal(decodeText(currentCode(main)),'sum=total(values)');assert.equal(decodeText(sourceCode(full)),totalSource);assert.ok(full.includes('전체 코드 · 함수 1개'));assert.ok(!full.includes('개 문장 · 순서대로 실행'));assert.equal(count(main,'data-source-expression'),0);assert.equal(count(main,'data-action="intro-stack-inspect"'),0);for(const part of sourceParts(full))assert.equal(part.text,totalSource.slice(part.start,part.end));
    const returned=totalSession().goto(73);assert.equal(decodeText(currentCode(renderCompactIntro(returned))),'return acc');assert.ok(renderIntroSource(returned).includes('코드 위치'));assert.ok(!renderIntroSource(returned).includes('문장 5/'));
});

test('actual parameter transfer links one list reference to its header and keeps return code positions distinct from RAM addresses',()=>{
    const v=totalSession().goto(13),before=JSON.stringify(v),frame=v.state.callStack[0],slots=introRamSlots(freeze(v)),parameter=slots.find(slot=>slot.id===frame.params.items),header=slots.find(slot=>slot.kind==='header'),html=renderCompactIntro(v,{selected:'memory'}),stack=renderIntroStack(v);assert.equal(v.step.focus.phase,'parameter');assert.equal(parameter.address,24);assert.equal(parameter.variable,'items');assert.equal(parameter.reference.list,'values');assert.equal(parameter.reference.address,1);assert.equal(v.state.ram[parameter.id],v.state.lists.values.baseAddress);assert.equal(header.address,23);assert.equal(header.unit,'source-offset');assert.equal(v.state.ram[header.id],121);assert.ok(html.includes('values 참조 · RAM[1]'));assert.ok(html.includes('total · 깊이 1'));assert.ok(stack.includes('복귀 코드 위치'));assert.ok(stack.includes('문자 위치 121'));assert.ok(stack.includes('RAM[23]'));assert.ok(!stack.includes('RAM[121]'));assert.ok(stack.includes('매개변수'));assert.ok(!stack.includes('>body<'));assert.equal(count(html,'data-scene-token="intro-transfer"'),1);assert.equal(JSON.stringify(v),before);
});

test('function local writes reuse the same physical cells and local loop summaries include both accumulator and update variable',()=>{
    const s=totalSession(),frame=s.goto(13).state.callStack[0];
    for(const [cursor,prior,current] of [[32,0,2],[47,2,6],[62,6,12]]){const v=s.goto(cursor),html=renderCompactIntro(v,{selected:'memory'}),cell=ramCell(html,frame.locals.acc);assert.equal(v.step.focus.resultSlot,frame.locals.acc);assert.equal(v.step.before.ram[frame.locals.acc],prior);assert.equal(v.state.ram[frame.locals.acc],current);assert.equal(v.state.ram[namedSlot(v,'sum')],0);assert.ok(cell.includes('data-ram-address="25"'));assert.ok(cell.includes('data-assignment-write="true"'));assert.ok(cell.includes(`title="${prior}">${prior}</span>`));assert.ok(cell.includes(`<b>${current}</b>`));assert.ok(html.includes(`total · 깊이 1`));assert.equal(decodeText(currentCode(html)),'acc=acc+items[j]');}
    const exit=s.goto(71),memory=renderCompactIntro(exit,{selected:'memory'});assert.deepEqual(exit.definition.loops[0].writtenBindings,['acc','j']);assert.ok(memory.includes(`data-ram-slot="${frame.locals.acc}"`));assert.ok(memory.includes(`data-ram-slot="${frame.locals.j}"`));assert.ok(memory.includes('for 종료 · 3회'));assert.ok(renderIntroSource(exit).includes('acc=12 · j=3'));
});

test('return read frame release resume and global store reflect separate real boundaries with no stale function chip',()=>{
    const s=totalSession(),returned=s.goto(73),frame=returned.state.callStack[0];assert.equal(returned.state.cpu.result,12);assert.ok(renderCompactIntro(returned,{selected:'cpu'}).includes('total 반환 · 깊이 1'));
    const pop=s.goto(74),slots=introRamSlots(pop).filter(slot=>slot.physicalStack),html=renderCompactIntro(pop,{selected:'memory'}),full=renderIntroStack(pop);assert.equal(pop.state.stackTop,0);assert.equal(pop.state.callStack.length,0);assert.equal(slots.length,6);assert.ok(slots.every(slot=>slot.released&&!slot.active));assert.ok(frame.slots.every(id=>pop.state.ram[id]===null));assert.ok(full.includes('0개 호출 프레임'));assert.ok(full.includes('반환 완료 · 프레임 해제'));assert.ok(full.includes('문자 위치 121'));assert.ok(full.includes('total · 지역변수 acc'));assert.ok(html.includes('프레임 해제'));assert.ok(html.includes('total 반환'));
    const resume=s.goto(75),resumed=renderCompactIntro(resume,{selected:'cpu'});assert.equal(resume.state.cpu.result,12);assert.ok(resumed.includes('total 반환 완료'));assert.equal(introRamSlots(resume).filter(slot=>slot.physicalStack).length,0);
    const write=s.goto(78),global=ramCell(renderCompactIntro(write,{selected:'memory'}),namedSlot(write,'sum'));assert.equal(write.step.before.ram[namedSlot(write,'sum')],0);assert.equal(write.state.ram[namedSlot(write,'sum')],12);assert.ok(global.includes('data-assignment-write="true"'));assert.equal(count(renderCompactIntro(write),'data-action="intro-stack-inspect"'),0);const end=s.goto(80);assert.equal(end.state.output.value,12);assert.equal(count(renderCompactIntro(end),'data-action="intro-stack-inspect"'),0);
});

test('numeric parameters remain copies while aliased list element writes use the same global RAM address',()=>{
    const source='function change(items,n){items[0]=items[0]+1; n=n+1; return n;} out=change(values,a);',s=structured(source,{values:[2,4],a:4,out:0}),stages=views(s),parameter=stages.find(v=>v.step.focus.phase==='parameter'&&v.step.focus.parameter==='n'),frame=parameter.state.callStack[0],list=parameter.state.lists.values,write=stages.find(v=>v.step.focus.phase==='write'&&v.step.focus.resultSlot===list.slots[0]),html=renderCompactIntro(write,{selected:'memory'}),cell=ramCell(html,list.slots[0]);assert.equal(parameter.state.ram[frame.params.n],4);assert.ok(!parameter.state.stackCells.find(cell=>cell.slot===frame.params.n).alias);assert.equal(write.step.before.ram[list.slots[0]],2);assert.equal(write.state.ram[list.slots[0]],3);assert.ok(cell.includes(`data-ram-address="${write.definition.slots.find(slot=>slot.id===list.slots[0]).address}"`));assert.ok(cell.includes('data-assignment-write="true"'));assert.ok(html.includes('items[0]'));const end=stages.at(-1);assert.equal(end.state.ram[namedSlot(end,'a')],4);assert.equal(end.state.output.value,5);assert.equal(end.state.ram[list.slots[0]],3);
});

test('nested calls show the actual current frame and waiting caller without conflating their parameter cells',()=>{
    const source='function add(n){return n+1;} function twice(n){return add(add(n));} out=twice(2);',stages=views(structured(source,{out:0})),v=stages.find(v=>v.state.callStack.length===2&&v.step.focus.phase==='parameter'),html=renderCompactIntro(v,{selected:'memory'}),stack=renderIntroStack(v);assert.equal(v.state.callStack[0].function,'twice');assert.equal(v.state.callStack[1].function,'add');assert.notEqual(v.state.callStack[0].params.n,v.state.callStack[1].params.n);assert.ok(html.includes('add · 깊이 2'));assert.ok(stack.includes('twice · 깊이 1'));assert.ok(stack.includes('add · 깊이 2'));assert.ok(stack.includes('반환 대기'));assert.equal(stages.at(-1).state.output.value,4);assert.equal(stages.at(-1).state.stackTop,0);
});

test('recursion and exact returned fractions retain physical frame identities and real CPU equations',()=>{
    const source='function fact(n){if(n<=1){return 1;} return n*fact(n-1);} sum=fact(5);',stages=views(structured(source,{sum:0})),v=stages.find(v=>v.state.callStack.length===5&&v.state.ram[v.state.callStack.at(-1).params.n]===1),stack=renderIntroStack(v),main=renderCompactIntro(v,{selected:'memory'});assert.equal(new Set(v.state.callStack.flatMap(frame=>frame.slots)).size,25);assert.deepEqual(v.state.callStack.map(frame=>v.state.ram[frame.params.n]),[5,4,3,2,1]);assert.equal(count(stack,'data-call-frame='),5);assert.ok(main.includes('fact · 깊이 5'));assert.equal(stages.at(-1).end,106);assert.equal(stages.at(-1).state.output.value,120);assert.ok(stages.at(-1).state.stackCells.every(cell=>cell.frameId===null));
    const rational=views(structured('function f(n){let x=n/3;return x+1/3;} sum=f(1);',{sum:0})),ret=rational.find(v=>v.step.focus.phase==='return-read'),html=renderCompactIntro(ret,{selected:'cpu'});assert.deepEqual(ret.state.exact.cpu.result,{numerator:2,denominator:3});assert.ok(html.includes('2/3'));assert.ok(html.includes(ret.state.cpu.equation));assert.ok(!html.includes('0.6666666666666666'));assert.equal(rational.at(-1).state.output.value,2/3);
});

test('call and local initialization faults retain actual live frames and never display a guessed result or output',()=>{
    const locals=Array.from({length:16},(_,i)=>`let x${i}=0;`).join(''),cases=[['function f(n){return f(n+1);} sum=f(0);',{sum:5},'CALL_DEPTH_LIMIT',8],[`function f(n){${locals}return f(n+1);} sum=f(0);`,{sum:0},'STACK_LIMIT',6],['function f(){let x=x;return x;} b=f();',{b:0},'UNINITIALIZED_LOCAL',1]];
    for(const [source,variables,code,depth] of cases){const s=structured(source,variables),v=freeze(s.goto(s.view().end)),before=JSON.stringify(v),html=renderCompactIntro(v,{selected:'memory'}),stack=renderIntroStack(v);assert.equal(v.state.fault.code,code);assert.equal(v.state.callStack.length,depth);assert.equal(v.state.output.value,null);assert.ok(html.includes('role="alert"'));assert.ok(html.includes(v.step.reason));assert.equal(count(html,'data-scene-token='),0);assert.equal(count(stack,'data-call-frame='),depth);assert.ok(html.includes(`깊이 ${depth}`));assert.ok(!html.includes('undefined'));assert.equal(JSON.stringify(v),before);if(code==='UNINITIALIZED_LOCAL'){const local=v.state.callStack[0].locals.x;assert.equal(v.state.ram[local],null);assert.ok(ramCell(html,local).includes('비어 있음'));}else{assert.deepEqual(v.step.before.ram,v.state.ram);assert.deepEqual(v.step.before.cpu,v.state.cpu);}}
});

test('a left operand captured before a side effect remains visibly stored and the later calculation uses that stored value',()=>{
    const source='function inc(){a=a+1;return a;} b=a+inc();',stages=views(structured(source,{a:3,b:0})),capture=stages.find(v=>v.step.focus.phase==='operand-capture'),html=renderCompactIntro(capture,{selected:'memory'}),cell=ramCell(html,capture.step.focus.resultSlot);assert.equal(capture.step.before.ram[capture.step.focus.resultSlot],null);assert.equal(capture.state.ram[capture.step.focus.resultSlot],3);assert.ok(html.includes('data-focus-phase="operand-capture"'));assert.ok(html.includes('앞선 값 보관'));assert.ok(cell.includes(`data-focus-result="${capture.step.focus.resultSlot}"`));assert.ok(cell.includes('<b>3</b>'));assert.equal(count(html,'data-scene-token="intro-transfer"'),1);const final=stages.at(-1);assert.equal(final.state.ram[namedSlot(final,'a')],4);assert.equal(final.state.ram[namedSlot(final,'b')],7);
});

test('all call boundaries keep compact scenes source windows exact frozen states and deterministic rewind across device layouts',()=>{
    const s=totalSession(),snapshots=new Map(),points=[0,9,10,11,12,13,16,19,22,26,30,32,36,47,62,71,72,73,74,75,78,80];
    for(const cursor of points){
        const v=freeze(s.goto(cursor)),before=JSON.stringify(v);
        snapshots.set(cursor,renderCompactIntro(v,{selected:'memory'}));
        for(const selected of ['system',...devices]){
            const html=renderCompactIntro(v,{selected}),transfer=v.cursor>0&&!v.state.fault&&v.step.from!==v.step.to&&v.step.token!==null;
            assert.equal(count(html,'data-scene-token="intro-transfer"'),transfer?1:0);
            assert.equal(count(html,'data-scene-final="intro-transfer"'),transfer?1:0);
            assert.ok(!html.includes('undefined'));assert.ok(!html.includes('NaN'));
            if(selected==='memory')assert.ok(count(html,'data-ram-slot=')<=3);
            const window=html.match(/data-source-window-start="(\d+)" data-source-window-end="(\d+)"/);
            if(v.cursor>0&&['finish','observe'].includes(v.step.operation)){
                assert.equal(window,null);
                assert.match(html,/문장 실행 완료/);
            }else{
                assert.ok(window);
                assert.equal(decodeText(currentCode(html)),totalSource.slice(Number(window[1]),Number(window[2])));
            }
            assert.equal(JSON.stringify(v),before);
        }
        assert.equal(decodeText(sourceCode(renderIntroSource(v))),totalSource);
        assert.equal(JSON.stringify(v),before);
    }
    for(const cursor of [...points].reverse())assert.equal(renderCompactIntro(s.goto(cursor),{selected:'memory'}),snapshots.get(cursor));
});


test('source literals, configured bindings and generated list lengths prepare RAM without simulating keyboard traffic',()=>{
    const assigned=new IntroSession({expression:'a=a+1',variables:{a:2}});
    const variable=assigned.goto(1),constant=assigned.goto(2);
    assert.match(variable.step.title,/초기값 a=2/);
    assert.match(constant.step.title,/식에 적힌 수 1/);
    for(const step of [variable,constant]){
        assert.equal(step.step.from,null);
        assert.equal(step.step.to,'memory');
        assert.doesNotMatch(renderCompactIntro(step),/data-scene-source="input"/);
    }
    const loop=loopSession(),header=loop.view().definition;
    const lengthSlot=header.slots.find(slot=>slot.kind==='list-header');
    const length=loop.goto(header.steps.find(step=>step.focus.operandSlots.includes(lengthSlot.id)).index);
    assert.match(length.step.title,/values의 원소 수 3/);
    assert.doesNotMatch(renderCompactIntro(length,{selected:'input'}),/data-scene-source="input"|다음 입력/);
    const calculator=new IntroSession({expression:'2+3'});
    assert.equal(calculator.goto(1).step.from,'input');
    assert.equal(calculator.goto(2).step.token,3);
    assert.equal(calculator.goto(5).state.cpu.result,5);
    assert.equal(calculator.goto(6).state.ram.result,5);
    assert.equal(calculator.goto(8).step.to,'output');
    assert.equal(calculator.view().state.output.value,5);
});

test('sum lessons show the actual RAM sum and completed loop count without a program output transfer',()=>{
    const settings={values:[2,4,6],i:0,sum:0};
    for(const variables of [settings,{...settings,values:[]},{...settings,values:[3,5],sum:10}]){
        for(const expression of ['while(i<values.length){sum=sum+values[i]; i=i+1;}','for(i=0;i<values.length;i=i+1){sum=sum+values[i];}']){
            const session=new IntroSession({expression,variables}),done=session.goto(session.view().end);
            const actual=variables.values.reduce((a,b)=>a+b,variables.sum);
            const html=renderCompactIntro(done,{selected:'output'});
            assert.ok(html.includes('합계(sum) '+actual+' · 반복 횟수 '+variables.values.length+'회'));
            assert.ok(html.includes('출력문 없음'));
            assert.ok(!done.definition.steps.some(step=>step.to==='output'));
            assert.ok(!html.includes('data-scene-target="output"'));
            assert.deepEqual(IntroSession.load(session.export()).view(),done);
        }
    }
    const assigned=new IntroSession({expression:'a=a+1',variables:{a:2}});
    const done=assigned.goto(assigned.view().end),html=renderCompactIntro(done,{selected:'output'});
    assert.match(html,/a = 3/);assert.match(html,/출력문 없음/);assert.ok(!done.definition.steps.some(step=>step.to==='output'));
});
