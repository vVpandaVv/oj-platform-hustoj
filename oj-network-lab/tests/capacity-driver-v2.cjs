const fs=require('node:fs'),path=require('node:path'),ui=require('./workspace-driver.cjs');
module.exports=async function capacityChecksV2(page,options){
    await require('./capacity-driver.cjs')(page,options);
    const $=s=>page.locator(s),{check,cmd,saved,evidence}=options;
    async function command(id,line,expected){await ui.terminal(page);await $('[data-terminal-node]').selectOption(id);await $('[data-action="clear-terminal"]').click();await cmd(line,expected);await page.waitForFunction(line=>document.querySelector('[data-terminal]').textContent.includes(line),line);await page.waitForFunction(()=>document.querySelector('[data-clock]').textContent.includes('대기 0'));}
    for(const line of ['nft add chain ip nat prere { type nat hook prerouting priority -100 ; policy accept ; }','nft add rule ip nat prere ip daddr 203.0.113.1 udp dport 9000 dnat to 203.0.113.10:9000','nft add rule inet filter forward ip saddr 192.168.10.0/24 udp dport 9000 accept'])await command('n3',line);
    await command('n1','lab load 203.0.113.1 8 512 10000 1','가상 부하 결과:');
    await command('n1','lab cat /state/load-tests.json');await page.waitForFunction(()=>/\n\[/.test(document.querySelector('[data-terminal]').textContent));const text=await $('[data-terminal]').textContent(),data=JSON.parse(text.slice(text.indexOf('\n[')+1).trim()),j=data.at(-1);
    check(j.received===8&&j.target==='203.0.113.1'&&j.receivers.some(r=>r.node==='n4'&&r.ip==='203.0.113.10'),'DNAT load reaches the translated endpoint and reports both requested and received addresses');
    fs.writeFileSync(path.join(evidence,'dnat-measurement.json'),JSON.stringify(j,null,2));
    await $('[data-action="save"]').click();await $('[data-action="save"]:not(:disabled)').waitFor({state:'attached'});await page.waitForFunction(()=>document.querySelector('[data-remote]').textContent.startsWith('서버 저장됨'));await ui.openView(page,'project');const next=page.waitForEvent('download');await $('[data-action="export"]').click();const download=await next,p=JSON.parse(fs.readFileSync(await download.path(),'utf8'));await ui.closeSheet(page);await saved(p);
};
