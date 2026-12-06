export const CAPACITY_FIELDS = Object.freeze({
    mbps: {label:'수신 처리량 (Mbps)', min:1, max:1000000, value:1000},
    pps: {label:'수신 처리량 (pps)', min:1, max:1000000, value:100000},
    bufferBytes: {label:'공유 대기 버퍼 (바이트)', min:0, max:16777216, value:262144},
    mac: {label:'MAC 학습 항목', min:1, max:4096, value:1024},
    neighbors: {label:'ARP·IPv6 이웃 합계', min:1, max:4096, value:1024},
    routes: {label:'IPv4·IPv6 FIB 접두사 합계', min:1, max:2048, value:256},
    policies: {label:'정책·ACL 규칙 설치 항목', min:1, max:2048, value:256},
    sessions: {label:'동시 양방향 세션', min:1, max:2048, value:256},
    newSessions: {label:'신규 세션 할당 시도/초', min:1, max:10000, value:1000},
    nat: {label:'NAT 변환 항목', min:1, max:2048, value:128}
});
export function capacityDefaults() { return {enabled:false, ...Object.fromEntries(Object.entries(CAPACITY_FIELDS).map(([k,v])=>[k,v.value]))}; }
export function normalizeCapacity(raw) {
    const input = raw === undefined ? capacityDefaults() : raw;
    if (!input || Array.isArray(input) || typeof input !== 'object' || typeof input.enabled !== 'boolean') throw new Error('장비 용량 적용 상태를 확인하세요.');
    const out = {enabled:input.enabled};
    for (const [key,f] of Object.entries(CAPACITY_FIELDS)) { const v=input[key]; if (!Number.isInteger(v) || v<f.min || v>f.max) throw new Error(`${f.label}: 정수 ${f.min}~${f.max} 범위입니다.`); out[key]=v; }
    return out;
}
export const CAPACITY_PRESETS = Object.freeze({
    basic: {name:'기존 동작 · 추가 한도 미적용', values:capacityDefaults()},
    small: {name:'소형 실습 장비', values:{enabled:true,mbps:100,pps:1000,bufferBytes:16384,mac:32,neighbors:32,routes:16,policies:16,sessions:16,newSessions:10,nat:16}},
    standard: {name:'일반 실습 장비', values:{...capacityDefaults(),enabled:true}},
    large: {name:'대용량 실습 장비', values:{enabled:true,mbps:10000,pps:1000000,bufferBytes:1048576,mac:4096,neighbors:4096,routes:2048,policies:2048,sessions:2048,newSessions:10000,nat:2048}}
});
export const policyCount = n => (n.rules?.length||0)+(n.device?.policies.length||0)+(n.device?.acls.reduce((v,a)=>v+a.entries.length,0)||0)+(n.windows?.rules.length||0)+(n.operations?.addressing.filter6.length||0);
export function validatePolicyCapacity(n) { if(n.hardware.capacity.enabled&&policyCount(n)>n.hardware.capacity.policies)throw new Error(`정책·ACL 규칙 ${policyCount(n)}개가 설치 한도 ${n.hardware.capacity.policies}개를 초과합니다. 규칙 또는 시작 설정을 먼저 정리하세요.`); }
