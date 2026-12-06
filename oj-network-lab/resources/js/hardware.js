// Physical inventory is independent of a device's running/startup configuration.
import {normalizeCapacity} from './capacity-config.js?ver=2.0.0-rc.5';
export const PHYSICAL_PORT_LIMIT = 52;
export const INTERFACE_LIMIT = 64;
export const PORT_SPEEDS = [10, 100, 1000, 2500, 5000, 10000];
export const MEDIA = {copper: '구리 (RJ45)', fiber: '광 (고정 속도)'};
export const ROLES = {pc: 'host', server: 'host', hub: 'hub', switch: 'l3', router: 'router', firewall: 'firewall'};
const copy = value => JSON.parse(JSON.stringify(value));
function need(ok, message) { if (!ok) throw new Error(message); }
export function normalizeHardware(raw, node) {
    const physical = node.interfaces.filter(f => f.kind === 'ethernet');
    const h = raw === undefined ? {role: ROLES[node.type], ports: physical.map(f => ({name: f.name, speed: 10000, media: 'copper'}))} : raw;
    need(h && typeof h === 'object' && !Array.isArray(h) && (node.type === 'switch' ? ['l2', 'l3'].includes(h.role) : h.role === ROLES[node.type]), '장비 종류와 L2/L3 지원 역할을 확인하세요.');
    need(Array.isArray(h.ports) && h.ports.length === physical.length && h.ports.length <= PHYSICAL_PORT_LIMIT, '물리 포트 목록·개수를 확인하세요 (최대 52개).');
    const names = new Set();
    const ports = h.ports.map(p => {
        need(p && physical.some(f => f.name === p.name) && !names.has(p.name), '하드웨어 포트와 Ethernet 인터페이스가 일치해야 합니다.'); names.add(p.name);
        need(PORT_SPEEDS.includes(p.speed) && Object.hasOwn(MEDIA, p.media) && (p.media !== 'fiber' || [100, 1000, 10000].includes(p.speed)), '포트 속도·매체 조합을 확인하세요. 광 포트는 100/1000/10000Mbps입니다.');
        return {name: p.name, speed: p.speed, media: p.media};
    });
    if (node.type === 'switch' && h.role === 'l2') need(!node.forwarding && !node.forwarding6 && !physical.some(f => f.switchport === false), 'L2 스위치는 IP 라우팅·routed 포트를 지원하지 않습니다. L3 지원 역할을 선택하세요.');
    return {role: h.role, ports, capacity:normalizeCapacity(h.capacity)};
}
export const portHardware = (node, name) => node.hardware?.ports.find(p => p.name === name);
export function linkState(project, link) {
    const a = project.nodes.find(n => n.id === link.a.node), b = project.nodes.find(n => n.id === link.b.node);
    const af = a?.interfaces.find(f => f.name === link.a.port), bf = b?.interfaces.find(f => f.name === link.b.port);
    const ap = a && portHardware(a, link.a.port), bp = b && portHardware(b, link.b.port);
    const down = reason => ({up: false, rate: 0, negotiatedRate: 0, reason});
    if (!link.up) return down('케이블 연결이 끊겨 있습니다.');
    if (!af?.up || !bf?.up) return down('한쪽 포트의 관리 상태가 DOWN입니다.');
    if (!ap || !bp) return down('물리 포트가 없습니다.');
    if (ap.media !== bp.media) return down('포트 매체 불일치: 구리와 광은 직접 연결할 수 없습니다.');
    if (ap.media === 'fiber' && ap.speed !== bp.speed) return down('광 포트 고정 속도가 서로 다릅니다.');
    const negotiatedRate = Math.min(ap.speed, bp.speed);
    return {up: true, media: ap.media, negotiatedRate, rate: Math.min(negotiatedRate, link.rate || 100), reason: ''};
}
function physicalPort(node, index) {
    let hash = 2166136261; for (const c of node.id) hash = Math.imul(hash ^ c.charCodeAt(0), 16777619) >>> 0;
    return {name: `eth${index}`, kind: 'ethernet', address: '', mac: [2, 206, hash >>> 16 & 255, hash >>> 8 & 255, hash & 255, index].map(n => n.toString(16).padStart(2, '0')).join(':'), up: !(node.profile === 'ios' && node.type === 'router'), vlan: 1, mode: 'access', allowedVlans: [1], ...(node.type === 'switch' ? {switchport: true, trunkAll: true} : {})};
}
function referenced(value, removed) { return typeof value === 'string' ? removed.has(value) : Array.isArray(value) ? value.some(v => referenced(v, removed)) : value && typeof value === 'object' ? Object.values(value).some(v => referenced(v, removed)) : false; }
function removable(config, removed) {
    const ports = config.interfaces.filter(f => removed.has(f.name));
    need(!ports.some(f => f.address || f.ipv6?.length || f.description || f.vlan !== 1 || f.mode !== 'access' || f.switchport === false || f.allowedVlans.some(v => v !== 1)), '설정된 포트는 주소·VLAN·설명을 먼저 해제하세요.');
    if (config.windows) need(!config.windows.adapters.filter(a => removed.has(a.name)).some(a => a.dns || a.leaseDns || a.category !== 'Public' || a.metric !== 25 || !a.dhcp), '제거할 Windows 포트의 설정을 먼저 해제하세요.');
    const rest = {...config, interfaces: config.interfaces.filter(f => !removed.has(f.name))}; delete rest.hardware; delete rest.startup;
    if (rest.windows) rest.windows = {...rest.windows, adapters: rest.windows.adapters.filter(a => !removed.has(a.name))};
    need(!referenced(rest, removed), '경로·정책·논리 인터페이스에서 사용 중인 포트를 먼저 해제하세요.');
}
export function configureHardware(node, links, {count, role, speed = 1000, media = 'copper'}) {
    need(Number.isInteger(count) && count >= 1 && count <= PHYSICAL_PORT_LIMIT, '물리 포트는 1~52개로 지정하세요.');
    const physical = node.interfaces.filter(f => f.kind === 'ethernet'), removing = new Set(physical.slice(count).map(f => f.name));
    need(!links.some(l => [l.a, l.b].some(e => e.node === node.id && removing.has(e.port))), '연결된 포트는 케이블을 먼저 삭제하세요.');
    if (removing.size) { removable(node, removing); if (node.startup) removable(node.startup, removing); }
    node.interfaces = node.interfaces.filter(f => !removing.has(f.name));
    if (node.startup) node.startup.interfaces = node.startup.interfaces.filter(f => !removing.has(f.name));
    const hardware = node.hardware || normalizeHardware(undefined, node);
    hardware.ports = hardware.ports.filter(p => !removing.has(p.name)); hardware.role = role;
    while (node.interfaces.filter(f => f.kind === 'ethernet').length < count) {
        let index = 0; while (node.interfaces.some(f => f.name === `eth${index}`)) index++;
        const f = physicalPort(node, index); node.interfaces.push(f); hardware.ports.push({name: f.name, speed, media});
        if (node.startup) node.startup.interfaces.push(copy(f));
        if (node.windows) node.windows.adapters.push({name: f.name, dhcp: true, category: 'Public', metric: 25, dns: '', dnsAutomatic: true, leaseDns: ''});
    }
    need(node.interfaces.length <= INTERFACE_LIMIT, '물리·논리 인터페이스 합계는 64개까지 지원합니다.');
    node.hardware = normalizeHardware(hardware, node);
    if (node.startup) normalizeHardware(hardware, {...node, ...node.startup});
    return node;
}
