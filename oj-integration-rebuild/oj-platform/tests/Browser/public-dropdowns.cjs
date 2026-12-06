'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { createHash } = require('node:crypto');
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(process.env.OJ_PLATFORM_ROOT || path.join(__dirname, '../..'));
const out = path.resolve(process.argv[2] || path.join(root, 'tests/.artifacts/public-dropdowns'));
const observeOnly = process.argv.includes('--observe-before');
fs.mkdirSync(out, {recursive:true});
const sources = ['modules/PublicUi/Shell/PublicShell.php', 'modules/PublicUi/Navigation/PublicMenuResolver.php', 'modules/PublicUi/Application/PublicMenuSettingsService.php', 'src/Kernel/Addon/AddonMenuContributor.php', 'config/routes.php', 'resources/ui/css/oj-ui-system.css', 'resources/ui/js/oj-ui.js'];
const hashes = () => Object.fromEntries(sources.map(file => [file, createHash('sha256').update(fs.readFileSync(path.join(root,file))).digest('hex')]));
const before = hashes();
const rendered = spawnSync(process.env.PHP_BINARY || 'D:/php/php.exe', [path.join(__dirname,'../Support/render-public-dropdowns.php')], {encoding:'utf8',env:{...process.env,OJ_PUBLIC_DROPDOWNS_ROOT:root}});
assert.equal(rendered.status,0,rendered.stderr);
const marker = 'OJ_PUBLIC_DROPDOWNS:';
assert.ok(rendered.stdout.includes(marker),'production fixture output');
const fixtures = JSON.parse(rendered.stdout.slice(rendered.stdout.indexOf(marker)+marker.length));
const observations = [], resizeObservations = [], errors = [], failures = [];
let completed = false;
let checks = 0;
function check(value,message) { assert.ok(value,message); ++checks; }
function same(actual,expected,message) { assert.deepEqual(actual,expected,message); ++checks; }

async function geometry(page,toggle) {
  const id = await toggle.getAttribute('aria-controls');
  return page.evaluate(id => {
    const menu=document.getElementById(id),trigger=document.querySelector(`[aria-controls="${id}"]`);
    const rect=el => {const r=el.getBoundingClientRect();return {x:r.x,y:r.y,width:r.width,height:r.height,right:r.right,bottom:r.bottom};};
    return {id,header:rect(document.querySelector('.ojp-public-header')),trigger:rect(trigger),menu:rect(menu),class:menu.className,position:getComputedStyle(menu).position,overflow:document.documentElement.scrollWidth-innerWidth};
  },id);
}
function assertGeometry(closed,opened,width,height,mobile,label) {
  check(Math.abs(opened.header.height-closed.header.height)<=1,label+': opening must not change header height');
  same(opened.position,mobile?'fixed':'absolute',label+': menu remains outside document flow');
  check(opened.menu.width>100&&opened.menu.height>30,label+': real menu surface visible');
  check(opened.menu.x>=-1&&opened.menu.right<=width+1,label+': menu fits horizontal viewport');
  check(opened.menu.y>=-1&&opened.menu.bottom<=height+1,label+': menu fits vertical viewport');
  check(opened.overflow<=1,label+': document has no horizontal overflow');
  if(mobile)check(opened.menu.bottom<=opened.trigger.y+1,label+': bottom menu appears above trigger');
  else check(opened.menu.y>=opened.trigger.bottom-1,label+': dropdown appears below trigger');
}
async function checkLinks(panel,expected,label) {
  const actual=await panel.locator('a').evaluateAll(nodes=>nodes.map(node=>({label:node.querySelector('strong')?.textContent.trim()||node.querySelector('span')?.textContent.trim()||node.textContent.trim(),href:node.getAttribute('href')})));
  const ordered=rows=>rows.map(row=>row.label+'|'+row.href).sort();
  same(ordered(actual),ordered(expected),label+': resolver links/labels/permission membership intact');
}
async function interact(page,toggle,next,expected,context) {
  const {width,height,mobile,label}=context,closed=await geometry(page,toggle);
  same(await toggle.getAttribute('aria-expanded'),'false',label+': initially closed');
  await toggle.focus();await page.keyboard.press('Enter');
  const panel=page.locator(`[id="${await toggle.getAttribute('aria-controls')}"]`);
  check(await panel.isVisible(),label+': keyboard opens menu');
  same(await toggle.getAttribute('aria-expanded'),'true',label+': ARIA expanded');
  const opened=await geometry(page,toggle);observations.push({...context,closed,opened});
  assertGeometry(closed,opened,width,height,mobile,label);
  await checkLinks(panel,expected,label);
  await page.keyboard.press('Escape');check(await panel.isHidden(),label+': Escape closes');
  check(await toggle.evaluate(el=>el===document.activeElement),label+': Escape trigger focus');
  await toggle.click();await page.mouse.click(2,2);check(await panel.isHidden(),label+': outside pointer closes');
  same(await toggle.getAttribute('aria-expanded'),'false',label+': outside ARIA reset');
  await toggle.click();await next.click();check(await panel.isHidden(),label+': next menu closes previous');
  same(await page.locator('[data-ojp-menu]:visible').count(),1,label+': only one open');
  await page.keyboard.press('Escape');check(await next.evaluate(el=>el===document.activeElement),label+': other trigger focus');
  await toggle.click();const last=panel.locator('a').last();await last.scrollIntoViewIfNeeded();
  check(await last.isVisible(),label+': last link reachable in scrollable surface');await last.click();
  check(await panel.isHidden(),label+': real link click closes');
}

async function regression(page,role,width,scheme) {
  const height=1000,mobile=width<1024,fixture=fixtures[role];
  await page.setViewportSize({width,height});await page.emulateMedia({colorScheme:scheme});
  await page.goto('https://public-dropdown.test/'+role);await page.waitForFunction(()=>window.OJP?.theme);
  await page.evaluate(value=>OJP.theme.setScheme(value),scheme);await page.evaluate(()=>document.fonts.ready);
  same(await page.locator('html').getAttribute('data-ojp-scheme'),scheme,'official theme scheme');
  check((await page.locator('html').evaluate(el=>getComputedStyle(el).colorScheme)).includes(scheme),'computed theme active');
  // Retain the fixture while allowing the real menu click/close handler to run.
  // Destinations themselves are not implemented by this rendering regression.
  await page.evaluate(()=>document.addEventListener('click',event=>{if(event.target.closest('[data-ojp-menu] a'))event.preventDefault();},true));
  const desktop=page.getByRole('navigation',{name:'사용자 메뉴',exact:true}),bottom=page.getByRole('navigation',{name:'모바일 사용자 메뉴',exact:true});
  same(await desktop.isVisible(),!mobile,'desktop breakpoint');same(await bottom.isVisible(),mobile,'narrow breakpoint');
  const allLabels=fixture.menu.flatMap(item=>item.children.map(child=>child.label));
  check(!allLabels.includes('허가하지 않은 메뉴'),role+': denied addon filtered by actual resolver');
  same(allLabels.includes('교사용 동적 메뉴'),role==='teacher',role+': staff scope');
  same(allLabels.includes('학습자 전용 메뉴'),role==='student',role+': learner scope');
  const ids=await page.locator('[id]').evaluateAll(nodes=>nodes.map(node=>node.id));same(ids.length,new Set(ids).size,'unique surface IDs');
  const classMenu=fixture.menu.find(item=>item.key==='classes');
  for(const [label,href]of[['내 수업','/classes'],['그룹','/groups'],['대회·평가','/contests']])check(classMenu.children.some(item=>item.label===label&&item.href===href),label+': actual config route preserved');
  const nav=mobile?bottom:desktop,toggles=await nav.locator('[data-ojp-menu-toggle]').all(),tested=[];
  check(toggles.length>=(mobile?4:7),'full menu fixture has real dropdowns');
  for(let index=0;index<toggles.length;index++) {
    const toggle=toggles[index],label=(await toggle.innerText()).trim();let expected;
    if(mobile&&label==='더보기') {
      const preferred=new Set(['home','problems','classes','learning_support']);
      expected=fixture.menu.filter(item=>!preferred.has(item.key)).flatMap(item=>item.children.length?item.children:[item]);
      if(role==='teacher')expected.push({label:'관리자 화면',href:'/oj-console'});
    }else expected=fixture.menu.find(item=>item.label===label)?.children;
    check(Array.isArray(expected)&&expected.length>0,'real children for '+label);
    await interact(page,toggle,toggles[(index+1)%toggles.length],expected,{role,width,height,scheme,mobile,label});tested.push(label);
  }
  const account=page.getByRole('button',{name:'내 정보 메뉴',exact:true}),closed=await geometry(page,account);
  await account.click();const accountPanel=page.locator('#ojp-account-popover'),opened=await geometry(page,account);
  assertGeometry(closed,opened,width,height,false,'account/'+role+'/'+width+'/'+scheme);
  same(await accountPanel.locator('a[href="/oj-console"]').count(),role==='teacher'?1:0,'console link permission');
  await page.keyboard.press('Escape');check(await account.evaluate(el=>el===document.activeElement),'account Escape focus');
  same(await page.locator('[data-ojp-menu]:visible').count(),0,'all closed at completion');
  if(width===1440&&scheme==='light') {
    const edge=desktop.getByRole('button',{name:'커뮤니티',exact:true});
    const edgeId=await edge.getAttribute('aria-controls'),edgePanel=page.locator(`[id="${edgeId}"]`);
    await edge.click();
    for(const resizedWidth of[1280,1024]) {
      await page.setViewportSize({width:resizedWidth,height});
      await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
      const state=await geometry(page,edge);resizeObservations.push({role,width:resizedWidth,surface:'desktop',state});
      check(await edgePanel.isVisible(),'same-mode resize preserves opened desktop menu');
      same(state.position,'absolute','resized desktop position');
      check(state.menu.x>=-1&&state.menu.right<=resizedWidth+1,'resized rightmost dropdown stays inside viewport');
      check(state.menu.y>=state.trigger.bottom-1&&state.menu.bottom<=height+1,'resized dropdown below trigger and vertically bounded');
    }
    await page.setViewportSize({width:390,height});
    await page.waitForFunction(()=>Array.from(document.querySelectorAll('[data-ojp-menu]')).every(el=>el.hidden));
    same(await page.locator(`[data-ojp-menu-toggle="${edgeId}"]`).getAttribute('aria-expanded'),'false','desktop-to-mobile boundary clears ARIA');
    const more=bottom.getByRole('button',{name:'더보기',exact:true});await more.click();
    const moreId=await more.getAttribute('aria-controls');
    for(const resizedWidth of[390,320]) {
      await page.setViewportSize({width:resizedWidth,height});
      await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
      const state=await geometry(page,more);resizeObservations.push({role,width:resizedWidth,surface:'mobile',state});
      same(state.position,'fixed','resized narrow menu remains fixed');
      check(state.menu.x>=-1&&state.menu.right<=resizedWidth+1&&state.menu.bottom<=height+1,'resized mobile menu stays inside viewport');
    }
    await page.setViewportSize({width:1024,height});
    await page.waitForFunction(()=>Array.from(document.querySelectorAll('[data-ojp-menu]')).every(el=>el.hidden));
    same(await page.locator(`[data-ojp-menu-toggle="${moreId}"]`).getAttribute('aria-expanded'),'false','mobile-to-desktop boundary clears ARIA');
    await page.setViewportSize({width,height});
  }
  if([1440,390,320].includes(width)) {
    const captureToggle=nav.getByRole('button',{name:mobile?'더보기':'실습',exact:true});await captureToggle.click();
    const capturePanel=page.locator(`[id="${await captureToggle.getAttribute('aria-controls')}"]`);
    await capturePanel.locator('a').first().focus();
    await page.screenshot({path:path.join(out,`${role}-${width}-${scheme}.png`),fullPage:true});await page.keyboard.press('Escape');
    if(role==='teacher'&&width===1440&&scheme==='light') {
      await desktop.getByRole('button',{name:'수업',exact:true}).click();
      await page.screenshot({path:path.join(out,'teacher-1440-classes.png'),fullPage:true});await page.keyboard.press('Escape');
    }
  }
  console.log(`${role}/${width}/${scheme}: ${tested.join(', ')} PASS`);
}

(async()=>{
  const browser=await chromium.launch({headless:true,channel:'chrome'});
  try {
    const context=await browser.newContext({locale:'ko-KR'});
    await context.route('https://public-dropdown.test/**',route=>{
      const url=new URL(route.request().url());
      if(url.pathname.startsWith('/resources/')) {
        const file=path.resolve(root,'.'+decodeURIComponent(url.pathname));if(!file.startsWith(root+path.sep)||!fs.existsSync(file))return route.fulfill({status:404,body:''});
        const ext=path.extname(file);return route.fulfill({path:file,contentType:ext==='.js'?'text/javascript':ext==='.css'?'text/css':ext==='.svg'?'image/svg+xml':ext==='.woff2'?'font/woff2':'application/octet-stream'});
      }
      const fixture=fixtures[url.pathname.slice(1)];return route.fulfill({status:fixture?200:404,contentType:'text/html',body:fixture?.html||''});
    });
    const page=await context.newPage();page.setDefaultTimeout(7000);page.on('pageerror',error=>errors.push(error.message));
    if(observeOnly) {
      for(const [role,width]of[['teacher',1440],['student',390],['student',320]]) {
        await page.setViewportSize({width,height:1000});await page.goto('https://public-dropdown.test/'+role);await page.waitForFunction(()=>window.OJP?.theme);await page.evaluate(()=>document.fonts.ready);
        const nav=page.getByRole('navigation',{name:width>=768?'사용자 메뉴':'모바일 사용자 메뉴',exact:true}),toggle=nav.getByRole('button',{name:'수업',exact:true}),closed=await geometry(page,toggle);await toggle.click();
        observations.push({role,width,closed,opened:await geometry(page,toggle)});await page.screenshot({path:path.join(out,`${role}-${width}-classes.png`),fullPage:true});
      }
    } else {
      for(const role of['teacher','student'])for(const width of[1440,1280,1024,390,320])for(const scheme of['light','dark']) {
        try{await regression(page,role,width,scheme);}catch(error){failures.push({role,width,scheme,message:error.message});await page.screenshot({path:path.join(out,`failed-${role}-${width}-${scheme}.png`),fullPage:true});console.error(`${role}/${width}/${scheme}: ${error.message}`);}
      }
      same(failures,[],'all menu geometry and interaction combinations');
    }
    same(errors,[],'no production script errors');same(hashes(),before,'production source/assets unchanged during execution');completed=true;
  } finally {
    await browser.close();fs.writeFileSync(path.join(out,'results.json'),JSON.stringify({mode:observeOnly?'before-observation':'regression',passed:!observeOnly&&completed,root,before,after:hashes(),checks,observations,resizeObservations,failures,errors,matrix:{roles:['teacher','student'],widths:[1440,1280,1024,390,320],schemes:['light','dark']},limits:'Production PublicShell/PublicMenuResolver/SettingsService/AddonMenuContributor and real config routes/assets; isolated handlers, permissions, saved menu and addon registrations. Submission dropdown is a supported customization of the default leaf. Mobile secondary groups use More. No operating WP, installed-addon boot or destination operation. Anchor dispatch alone is prevented while production close handlers run.'},null,2)+'\n');
  }
})().catch(error=>{console.error(error);process.exitCode=1;});
