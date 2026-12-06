import {PORT_SPEEDS, MEDIA, ROLES, configureHardware, portHardware} from './hardware.js?ver=2.0.0-rc.5';
const options = (entries, current) => entries.map(([value, label]) => `<option value="${value}" ${String(value) === String(current) ? 'selected' : ''}>${label}</option>`).join('');
export const speedOptions = current => options(PORT_SPEEDS.map(n => [n, `${n} Mbps`]), current);
export const mediaOptions = current => options(Object.entries(MEDIA), current);
export function hardwareDetails(n) {
    return `<details data-hardware><summary>하드웨어와 포트 수</summary><label>물리 포트 수<input class="ojp-input" name="hardware-count" type="number" min="1" max="52" required value="${n.hardware.ports.length}"></label>${n.type === 'switch' ? `<label>스위치 지원 역할<select class="ojp-select" name="hardware-role">${options([['l2', 'L2 · Ethernet/VLAN 전달'], ['l3', 'L3 · IPv4 라우팅 지원']], n.hardware.role)}</select></label>` : `<input type="hidden" name="hardware-role" value="${n.hardware.role}">`}<label>추가할 포트의 최대 속도<select class="ojp-select" name="hardware-speed">${speedOptions(1000)}</select></label><label>추가할 포트의 매체<select class="ojp-select" name="hardware-media">${mediaOptions('copper')}</select></label><p class="nl-muted">기존 포트의 속도·매체는 개별 포트 설정에서 바꿉니다. 축소는 뒤쪽 포트부터 적용하며 연결·설정을 먼저 해제해야 합니다.</p></details><details data-capabilities><summary>지원 기능</summary><p>${n.type === 'switch' ? n.hardware.role === 'l2' ? 'L2 전달 · VLAN/access/trunk · IOS 관리 SVI. IP 라우팅과 routed 포트는 L3 지원 역할이 필요합니다.' : 'L2 전달 · VLAN/access/trunk · IPv4 정적 라우팅 · routed 포트. IOS는 SVI 간 라우팅도 지원합니다. IP 라우팅은 별도로 켜세요.' : n.type === 'hub' ? 'Ethernet 프레임 전파. 관리 CLI·반이중 충돌 모델은 제공하지 않습니다.' : '장비 종류와 CLI 프로필에서 제공하는 네트워크 설정을 사용합니다.'}</p><p class="nl-muted">처리 용량·테이블·세션 한도는 별도 메뉴에서 적용합니다. STP/LACP·PoE·HA는 후속 단계입니다.</p></details>`;
}
export function physicalFields(n, f, index) {
    const p = portHardware(n, f.name); if (!p) return '';
    return `<label>포트 최대 속도<select class="ojp-select" name="speed-${index}">${speedOptions(p.speed)}</select></label><label>포트 매체<select class="ojp-select" name="media-${index}">${mediaOptions(p.media)}</select></label>${n.type === 'switch' && n.hardware.role === 'l3' ? `<label>전달 역할<select class="ojp-select" name="switchport-${index}">${options([['true', 'L2 · switchport'], ['false', 'L3 · routed 포트']], f.switchport !== false)}</select></label>` : ''}`;
}
export function applyHardwareFields(data, n, links) {
    n.interfaces.forEach((f, i) => {
        const p = portHardware(n, f.name); if (!p) return;
        if (data.has(`speed-${i}`)) p.speed = Number(data.get(`speed-${i}`));
        if (data.has(`media-${i}`)) p.media = data.get(`media-${i}`);
        if (data.has(`switchport-${i}`)) { const bridge = data.get(`switchport-${i}`) === 'true'; if (bridge && f.switchport === false) f.address = ''; f.switchport = bridge; }
    });
    configureHardware(n, links, {count: Number(data.get('hardware-count')), role: n.type === 'switch' && ['l2', 'l3'].includes(data.get('hardware-role')) ? data.get('hardware-role') : ROLES[n.type], speed: Number(data.get('hardware-speed')), media: data.get('hardware-media')});
}
