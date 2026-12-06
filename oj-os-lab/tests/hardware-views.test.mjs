import test from 'node:test';
import assert from 'node:assert/strict';
import {HardwareSession} from '../resources/js/hardware.js';
import {renderHardware,hardwareBasicPhase} from '../resources/js/hardware-visuals.js';

for(const [mode,address,row,split,formula] of [
    ['paging',35,'P2','35 = 2 × 16 + 3','1 × 16 + 3 = 19'],
    ['segmentation',67,'S1','67 = 1 × 64 + 3','기준 16 + 변위 3 = 19']
]){
    test(`${mode} traces the requested row, pending I/O, retry and the resolved word in both levels`,()=>{
        const h=new HardwareSession({memoryMode:mode,source:`LDA ${address}\nHLT\n.org ${address}\n.word 42`});
        h.step(10);
        for(const [tick,status] of [[1,'request'],[2,'resolved'],[5,'request'],[6,'loading'],[8,'loading'],[9,'retry'],[10,'resolved']]){
            h.goto(tick);
            for(const level of ['basic','advanced']){
                const hardware=HardwareSession.load(h.export()).view();
                const html=renderHardware(hardware,'memory',{mode:level,selected:15});
                assert.ok(html.includes(`data-translation-status="${status}"`));
                if(tick>=5){assert.ok(html.includes(row+' 행 자세히'));assert.ok(html.includes(split));}
                const summary=renderHardware(hardware,'system',{mode:level});
                if(status==='resolved'&&tick===10){
                    assert.ok(html.includes(formula));assert.ok(html.includes('물리 주소 19'));assert.ok(summary.includes('→ 물리 19'));
                    if(level==='advanced'){
                        assert.match(html,/<table aria-label="(페이지 표|세그먼트 표)">/);
                        assert.match(html,new RegExp('data-current-row="true"><th scope="row"><button[^>]+aria-label="'+row+' 매핑 자세히"'));
                    }
                }else if(status!=='resolved'){
                    assert.doesNotMatch(summary,/논리 (0|35|67) → 물리 0/);
                    assert.doesNotMatch(html,/<strong>물리 주소 \d+/);
                    if(level==='advanced')assert.match(renderHardware(hardware,'cpu',{mode:level}),/class="osh-mano-memory" disabled/);
                }
            }
        }
        h.previous();assert.match(renderHardware(h.view(),'memory'),/재조회 대기/);
    });
}

test('faulting protection checks never produce the latched address, even for a resident page at physical zero',()=>{
    for(const mode of ['paging','segmentation']){
        const h=new HardwareSession({memoryMode:mode,source:'STA 0\nHLT'});h.step(50);
        assert.equal(h.state.fault.code,'PROTECTION');
        for(const level of ['basic','advanced']){
            const html=renderHardware(h.view(),'memory',{mode:level});
            assert.match(html,/쓰기 불가/);assert.match(html,/data-translation-status="fault"/);assert.doesNotMatch(html,/<strong>물리 주소 0/);
        }
    }
});

test('beginner CPU shows this transfer first, and output agrees with arithmetic for a negative word',()=>{
    const h=new HardwareSession({source:'LDI 0\nSUB 32\nOUT\nHLT\n.org 32\n.word 1'});h.step();
    const [visible,other]=renderHardware(h.view(),'cpu').split('<details class="osh-register-details">');
    assert.match(visible,/PC에서 MAR로 복사/);assert.match(visible,/data-register="PC"/);assert.match(visible,/data-register="MAR"/);
    assert.doesNotMatch(visible,/data-register="AC"/);assert.match(other,/data-register="AC"/);
    h.step(16);
    assert.match(renderHardware(h.view(),'cpu'),/0 − 1 = -1/);assert.match(renderHardware(h.view(),'cpu'),/AC ← -1/);
    assert.match(renderHardware(h.view(),'cpu',{mode:'advanced'}),/부호 있음 -1 · 부호 없음 65535/);
    h.step(30);assert.match(renderHardware(h.view(),'output'),/<pre>-1<\/pre>/);
    assert.match(renderHardware(h.view(),'output',{mode:'advanced'}),/부호 있음 -1 · 부호 없음 65535 \(0xFFFF\)/);
});

test('write-back headings and arrows agree during and after a disk transfer',()=>{
    const h=new HardwareSession();h.step(100);h.flush();h.step();
    assert.equal(h.state.io.kind,'writeback');
    assert.match(renderHardware(h.view(),'storage'),/변경한 내용을 디스크에 기록합니다/);
    assert.match(renderHardware(h.view(),'system'),/>기록 중</);
    h.step(h.state.io.remaining);const html=renderHardware(h.view(),'storage');
    assert.match(html,/변경한 내용을 디스크에 기록합니다/);assert.match(html,/RAM → 디스크/);
});

test('the instruction fetch checks execute permission even when the backing unit can be read',()=>{
    for(const [mode,address] of [['paging',32],['segmentation',64]]){
        const h=new HardwareSession({memoryMode:mode,source:`JMP ${address}\nHLT\n.org ${address}\n.word 0`});
        h.step(50);assert.equal(h.state.fault.code,'PROTECTION');assert.equal(h.state.metrics.diskReads,0);
        for(const level of ['basic','advanced']){
            const html=renderHardware(h.view(),'memory',{mode:level});
            assert.match(html,/논리 주소 · 명령 인출/);assert.match(html,/실행 불가/);assert.match(html,/접근 불가/);
            assert.doesNotMatch(html,/<strong>물리 주소 \d+/);
        }
    }
});

test('segment limits and backing extents agree at the last valid and first invalid offset',()=>{
    const valid=new HardwareSession({memoryMode:'segmentation',source:'LDA 111\nHLT\n.org 111\n.word 5'});valid.step(6);
    for(const level of ['basic','advanced']){
        const disk=renderHardware(valid.view(),'storage',{mode:level});
        assert.match(disk,/디스크 S1<\/b><small>워드 64–111/);
        assert.match(disk,/RAM 기준 16<\/b><small>워드 16–63/);
    }
    valid.step(4);assert.match(renderHardware(valid.view(),'memory'),/변위 47 &lt; 길이 48/);
    assert.match(renderHardware(valid.view(),'memory'),/기준 16 \+ 변위 47 = 63/);
    const invalid=new HardwareSession({memoryMode:'segmentation',source:'LDA 112\nHLT'});
    invalid.step(50);assert.equal(invalid.state.metrics.diskReads,0);
    assert.match(renderHardware(invalid.view(),'memory',{mode:'advanced'}),/변위 48 ≥ 길이 48 · 범위 밖/);
});

test('hardware view defaults to a concise basic CPU while advanced preserves the full common bus',()=>{
    const h=new HardwareSession();h.step();
    const basic=renderHardware(h.view(),'cpu'),advanced=renderHardware(h.view(),'cpu',{mode:'advanced'});
    assert.match(basic,/data-hardware-detail="basic"/);assert.match(basic,/osh-basic-flow/);assert.doesNotMatch(basic,/osh-mano-canvas/);
    assert.match(advanced,/data-hardware-detail="advanced"/);assert.match(advanced,/osh-mano-canvas/);assert.match(advanced,/data-bus-source="PC"/);assert.match(advanced,/S2/);assert.match(advanced,/S1/);assert.match(advanced,/S0/);
    for(const register of ['PC','AC','IR','MAR','MDR'])assert.match(basic,new RegExp(`data-register="${register}"`));
    assert.equal(renderHardware(h.view(),'cpu',{mode:'unknown'}),basic);
});

test('basic CPU phase uses the executed SC boundary rather than the next controller stage',()=>{
    const h=new HardwareSession();assert.equal(hardwareBasicPhase(h.state),null);
    h.step();assert.equal(h.state.stage,'fetch-translate');assert.equal(hardwareBasicPhase(h.state),'fetch');
    h.step(3);assert.equal(h.state.stage,'operand-address');assert.equal(hardwareBasicPhase(h.state),'decode');
    h.step();assert.equal(h.state.stage,'operand-translate');assert.equal(hardwareBasicPhase(h.state),'move');
    h.step(2);assert.equal(h.state.stage,'io-wait');assert.equal(hardwareBasicPhase(h.state),'move');
    h.step(5);assert.equal(h.state.regs.AC,7);assert.equal(hardwareBasicPhase(h.state),'execute');
    assert.match(renderHardware(h.view(),'cpu'),/data-active-step="execute"/);
});

test('basic core register cards report exact machine values after the first load',()=>{
    const h=new HardwareSession();h.step(12);const html=renderHardware(h.view(),'cpu');
    for(const register of ['PC','AC','IR','MAR','MDR'])assert.match(html,new RegExp(`data-register="${register}" data-register-value="${h.state.regs[register]}"`));
    assert.match(html,/7 값을 AC에 담았습니다/);assert.match(html,/>MBR</);assert.doesNotMatch(html,/S2/);
});

test('an instruction-page transfer remains in the real fetch group while waiting for disk',()=>{
    const h=new HardwareSession({source:'JMP other\n.org 16\nother: LDI 9\nOUT\nHLT'});
    for(let i=0;i<30&&!h.state.io;i++)h.step();assert.equal(h.state.io.resumeStage,'fetch-translate');h.step();
    assert.equal(h.state.regs.SC,10);assert.equal(hardwareBasicPhase(h.state),'fetch');assert.match(renderHardware(h.view(),'cpu'),/data-active-step="fetch"/);
});

test('both detail levels and every device are read-only at fetch, decode, IO, ALU and halt boundaries',()=>{
    for(const memoryMode of ['paging','segmentation'])for(const tick of [0,4,6,12,38]){
        const h=new HardwareSession({memoryMode});h.step(tick);const state=JSON.stringify(h.export());
        for(const mode of ['basic','advanced'])for(const device of ['system','cpu','memory','storage','input','output','bus']){
            const html=renderHardware(h.view(),device,{mode});assert.match(html,new RegExp(`data-hardware-detail="${mode}"`));assert.ok(!html.includes('undefined'));
        }
        assert.equal(JSON.stringify(h.export()),state);
    }
});

test('basic paging preserves the real miss and fixed-sized disk units without exposing full tables',()=>{
    const h=new HardwareSession();h.step(6);assert.equal(h.state.io.index,2);assert.equal(h.state.io.length,16);
    const memory=renderHardware(h.view(),'memory'),disk=renderHardware(h.view(),'storage');
    assert.match(memory,/디스크에 있음/);assert.match(memory,/16워드/);assert.match(memory,/반입 중/);assert.doesNotMatch(memory,/osh-unit-table/);
    assert.equal((disk.match(/data-unit-length="16"/g)??[]).length,16);assert.match(disk,/페이지는 모두 같은 크기/);
    assert.match(renderHardware(h.view(),'memory',{mode:'advanced'}),/osh-unit-table/);
});

test('basic segmentation shows actual variable lengths and physical base after loading',()=>{
    const h=new HardwareSession({memoryMode:'segmentation'});h.step(10);
    assert.equal(h.state.segments[1].length,48);assert.equal(h.state.segments[1].base,16);
    const memory=renderHardware(h.view(),'memory'),disk=renderHardware(h.view(),'storage');
    assert.match(memory,/물리 주소 16/);assert.match(memory,/S1/);assert.match(memory,/48워드/);assert.match(disk,/세그먼트는 내용마다 다른 크기/);
    for(const length of [16,48,32])assert.match(disk,new RegExp(`data-unit-length="${length}"`));
});

test('inspection selection cannot rewrite the logical address used by the basic CPU request',()=>{
    const h=new HardwareSession();h.step(10);assert.equal(h.state.regs.MAR,32);
    const html=renderHardware(h.view(),'memory',{selected:7});assert.match(html,/data-kind="page" data-id="2"/);assert.match(html,/물리 주소 16/);assert.equal(h.state.regs.MAR,32);
});

test('basic segment faults do not invent a transfer or a successful physical mapping',()=>{
    const h=new HardwareSession({memoryMode:'segmentation',source:'LDA 112\nHLT'});h.step(100);assert.equal(h.state.fault.code,'SEGMENT_LIMIT');assert.equal(h.state.io,null);
    const html=renderHardware(h.view(),'memory');assert.match(html,/접근 불가/);assert.match(html,new RegExp(h.state.fault.message));assert.ok(!html.includes('<progress'));
});

test('basic input and output retain the actual queue and numeric output with advanced detail available',()=>{
    const h=new HardwareSession({source:'IN\nOUT\nHLT',input:[17]});
    assert.match(renderHardware(h.view(),'input'),/>17</);h.step(100);assert.deepEqual(h.state.output,[17]);
    const basic=renderHardware(h.view(),'output'),advanced=renderHardware(h.view(),'output',{mode:'advanced'});
    assert.match(basic,/<pre>17<\/pre>/);assert.match(basic,/실행 결과/);assert.doesNotMatch(basic,/OUT · 출력 버퍼/);assert.match(advanced,/OUT · 출력 버퍼/);
});
