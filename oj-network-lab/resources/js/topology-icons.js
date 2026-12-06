// Original SVG symbols following familiar network diagram conventions; no vendor artwork.
const frame = '<path class="nl-symbol-side" d="M10 16 20 7h49v36l-9 9H10Z"/><rect x="10" y="16" width="50" height="36" rx="3"/><path d="M60 16 69 7M30 52v7h14v-7M9 61h51l8 7H4Z"/><rect x="16" y="22" width="38" height="23" rx="1"/>';
export const DEVICE_SYMBOLS = Object.freeze({
    pc: frame,
    server: '<path class="nl-symbol-side" d="M15 15 26 6h40v52L55 68H15Z"/><path d="M15 15h40v53M55 15 66 6M15 33h40M15 50h40"/><rect x="21" y="21" width="24" height="6" rx="1"/><path d="M22 39h21M22 56h21"/><circle cx="47" cy="57" r="1"/>',
    switch: '<path class="nl-symbol-side" d="M7 33 24 14h49v29L56 61H7Z"/><path d="M7 33h49v28M56 33l17-19"/><path class="nl-symbol-solid" d="M7 33 24 14h49L56 33Z"/><path class="nl-symbol-mark" d="M29 20h30m-5-3 5 3-5 3M52 28H23m5-3-5 3 5 3"/><path d="M14 45h7v6h-7Zm11 0h7v6h-7Zm11 0h7v6h-7Z"/>',
    router: '<path class="nl-symbol-side" d="M8 25v23c0 22 64 22 64 0V25Z"/><ellipse class="nl-symbol-solid" cx="40" cy="25" rx="32" ry="17"/><path class="nl-symbol-mark" d="M35 22 24 17m0 5v-5h9M45 22 57 17m-9 0h9v5M35 28 24 34m0-5v5h9M45 28 57 34m-9 0h9v-5"/>',
    hub: '<path class="nl-symbol-side" d="M7 31 22 16h51v28L58 59H7Z"/><path d="M7 31h51v28M58 31l15-15"/><path class="nl-symbol-solid" d="M7 31 22 16h51L58 31Z"/><path class="nl-symbol-mark" d="M27 23h31m-5-3 5 3-5 3M32 20l-5 3 5 3"/><path d="M13 45h4v5h-4Zm7 0h4v5h-4Zm7 0h4v5h-4Zm7 0h4v5h-4Zm7 0h4v5h-4Zm7 0h4v5h-4Z"/>',
    firewall: '<path class="nl-symbol-side" d="M9 20 21 9h50v46L59 66H9Z"/><path d="M9 20h50v46M59 20 71 9M9 35h50M9 50h50M26 20v15M43 20v15M17 35v15M34 35v15M51 35v15M26 50v16M43 50v16"/>'
});
export const ROLE_SYMBOLS=Object.freeze({
    ap:'<path class="nl-symbol-side" d="M12 47v12c0 14 56 14 56 0V47Z"/><ellipse class="nl-symbol-solid" cx="40" cy="47" rx="28" ry="10"/><path d="M40 43V24M30 24a14 14 0 0 1 20 0M22 17a25 25 0 0 1 36 0M15 10a35 35 0 0 1 50 0"/><circle cx="40" cy="27" r="2"/>',
    phone:'<path class="nl-symbol-side" d="M14 24 26 12h36l9 43-13 13H9Z"/><path d="M14 24h35l9 44M49 24l13-12"/><rect x="24" y="30" width="18" height="10" rx="2"/><path d="M20 48h5m7 0h5m-17 8h5m7 0h5M13 20c-7 2-10 12-7 20l7-2V26l5-2Z"/>',
    camera:'<path class="nl-symbol-side" d="M9 25 25 13h29l17 13v27L54 65 9 48Z"/><path d="M9 25h31l14 12v28M40 25l14-12M54 37l17-11"/><ellipse cx="58" cy="44" rx="7" ry="10"/><path d="M27 53v12m-13 5h28M16 32h18"/>'
});
export function symbolType(node){return node.operations?.wireless.mode==='ap'?'ap':ROLE_SYMBOLS[node.operations?.power.deviceRole]?node.operations.power.deviceRole:node.type;}
export function iconMarkup(type) { if(typeof type==='object')type=symbolType(type);return `<svg viewBox="0 0 80 74" aria-hidden="true" class="nl-device-symbol">${DEVICE_SYMBOLS[type] || ROLE_SYMBOLS[type] || frame}</svg>`; }
