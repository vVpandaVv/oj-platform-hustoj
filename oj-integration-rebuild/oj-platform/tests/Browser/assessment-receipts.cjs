const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const {execFileSync}=require('node:child_process');
const {chromium}=require(process.env.PLAYWRIGHT_PATH || path.join(require('node:os').homedir(),
    '.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright'));
const s=JSON.parse(fs.readFileSync(0,'utf8'));
assert.match(s.origin,/^http:\/\/127\.0\.0\.1:\d+$/);
const root=s.origin+'/school', proof=path.join(__dirname,'assessment-receipts-proof');
const cls='/oj-console/classes/'+s.class+'/progress',quiz='/oj-console/quizzes/101/statistics';
const checks=[];
(async()=>{
 const browser=await chromium.launch({executablePath:process.env.OJ_CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe'});
 try {
    const pages={};
    for(const role of ['teacher','learner','outside']){
        const ctx=await browser.newContext({viewport:{width:1440,height:900},hasTouch:true,locale:'ko-KR',serviceWorkers:'block'});
        await ctx.route('**/*',r=>{
            const u=new URL(r.request().url());
            if(u.origin!==s.origin)return r.abort();
            if(u.pathname.startsWith('/school/') && /\.(css|js|svg|png|woff2?)$/i.test(u.pathname)){
                const f=path.resolve(s.site,'.'+decodeURIComponent(u.pathname.slice(7)));
                if(f.startsWith(path.resolve(s.site)+path.sep)&&fs.existsSync(f))return r.fulfill({path:f});
            }
            return r.continue();
        });
        await ctx.addCookies(Object.entries(s.auth[role]).map(([name,value])=>({name,value,url:s.origin})));
        pages[role]=await ctx.newPage();pages[role].setDefaultNavigationTimeout(120000);
    }
    const {teacher:t,learner:l,outside:o}=pages;
    const go=async(p,url,status=200)=>{const r=await p.goto(root+url,{waitUntil:'domcontentloaded'});assert.equal(r.status(),status,url);console.log('GET',status,url);};
    const field=t.locator('form[data-class-rubric]');
    await go(t,cls);
    const definition={mode:'whole',criteria:[{name:'범위',problems:Array.from({length:10},(_,i)=>101+i),
        levels:[{min:0,max:10,score:1}]}],practice:[]};
    for(const operation of ['save','deploy']){
        const payload=await field.evaluate(f=>Object.fromEntries(new FormData(f)));
        const action=new URL(await field.getAttribute('action'),t.url());
        assert.equal(action.origin,s.origin);
        const r=await t.request.post(action.href,{form:{...payload,definition:JSON.stringify(definition),operation},maxRedirects:0});
        assert.ok([302,303].includes(r.status()));await go(t,cls);
    }
    execFileSync(s.php[0],[...s.php.slice(1),path.resolve(__dirname,'../../../../_notes/documents/class-rubric-e2e/fixture.php'),'verdicts'],{windowsHide:true,env:process.env});
    fs.mkdirSync(proof,{recursive:true});
    async function measured(label){
        const values={};
        for(const width of [1440,320]) {
            await t.setViewportSize({width,height:900});
            values[width]=await t.locator('nav[aria-label="평가 단계"]').evaluate(nav=>({
                lines:new Set([...nav.children].map(a=>Math.round(a.getBoundingClientRect().top))).size,
                overflow:document.documentElement.scrollWidth>innerWidth,links:nav.children.length
            }));
            assert.equal(values[width].overflow,false);if(width===1440)assert.equal(values[width].lines,1);
            await t.screenshot({path:path.join(proof,label+'-'+width+'.png')});
        }
        assert.ok(await t.locator('nav[aria-label="평가 단계"]').evaluate(nav=>{
            nav.style.maxWidth='150px';const lines=new Set([...nav.children].map(a=>a.offsetTop)).size;nav.style.maxWidth='';return lines>1;
        }));
        checks.push({label,values});await t.setViewportSize({width:1440,height:900});
    }
    await go(t,'/oj-console/classes');assert.match(await t.getByRole('link',{name:'배정 2명'}).getAttribute('href'),/assessment=receipts$/);
    await t.getByRole('link',{name:'Rubric rehearsal',exact:true}).click();
    assert.ok(t.url().endsWith('assessment=overview'));await measured('class-overview');
    const widthButton=t.getByRole('button',{name:'넓게 보기',exact:true});
    const layoutWidth=()=>t.locator('.ojp-console-layout').evaluate(el=>Math.round(el.getBoundingClientRect().width));
    await t.setViewportSize({width:1920,height:900});
    assert.equal(await widthButton.getAttribute('aria-pressed'),'false');
    const normal=await layoutWidth();
    await t.getByRole('link',{name:'제출 현황',exact:true}).click();
    assert.equal(await layoutWidth(),normal);
    await widthButton.focus();await t.keyboard.press('Space');
    assert.equal(await widthButton.getAttribute('aria-pressed'),'true');
    const wide=await layoutWidth();assert.ok(wide>normal,JSON.stringify({normal,wide}));
    await go(t,'/oj-console/addons/oj-primm');
    assert.equal(await widthButton.getAttribute('aria-pressed'),'true');
    assert.equal(await t.locator('[data-ojp-layout="wide"]').count(),0);
    assert.equal(await layoutWidth(),wide);
    await t.screenshot({path:path.join(proof,'primm-teacher-wide-1920.png')});
    await go(t,'/oj-console/addons/oj-primm/settings');assert.equal(await widthButton.count(),0);
    await l.setViewportSize({width:1920,height:900});
    const publicBox=()=>l.locator('.ojp-public-main > .ojp-shell').evaluate(el=>({
        width:Math.round(el.getBoundingClientRect().width),widthRule:getComputedStyle(el).maxWidth
    }));
    await go(l,'/classes');const studentNormal=await publicBox();
    for (const route of ['/oj-addons/oj-primm/learn','/oj-addons/oj-essay-interview/learn']) {
        await go(l,route);
        assert.equal(await l.locator('[data-ojp-assessment-width]').count(),0);
        assert.equal(await l.locator('[data-ojp-layout="wide"][data-ojp-content-layout]').count(),1);
        const box=await publicBox();assert.deepEqual(box,studentNormal);
        await l.screenshot({path:path.join(proof,(route.includes('primm')?'primm':'essay')+'-student-normal-1920.png')});
        checks.push({label:'legacy student content layout',route,box});
    }
    await go(t,cls+'?assessment=overview');await t.setViewportSize({width:320,height:900});
    assert.equal(await widthButton.getAttribute('aria-pressed'),'true');await widthButton.tap();
    assert.equal(await widthButton.getAttribute('aria-pressed'),'false');
    await go(t,'/oj-console/addons/oj-primm');assert.equal(await widthButton.getAttribute('aria-pressed'),'false');
    await t.setViewportSize({width:1920,height:900});assert.equal(await layoutWidth(),normal);
    await go(t,cls+'?assessment=overview');checks.push({label:'width: native, PRIMM teacher/settings/student',normal,wide});
    await t.getByRole('link',{name:'제출 확인 2명'}).click();
    const table=t.locator('.ojp-assessment-receipt');
    assert.equal(await table.locator('tbody tr').count(),2);
    assert.doesNotMatch(await table.innerText(),/점수|정답|오답|채점 가능/);
    await go(t,cls+'?assessment=receipts&submission=801');
    const sourceVisible=(await t.locator('#assessment-learner-'+s.users.learner).innerText()).includes('SYNTHETIC-LEARNER-CODE');
    const original=await t.request.get(root+'/submissions/801?class_id='+s.class);
    assert.equal(sourceVisible,(await original.text()).includes('SYNTHETIC-LEARNER-CODE'));
    await go(t,cls+'?assessment=receipts&submission=809');assert.ok(!(await t.content()).includes('OFF-SCOPE-809'));
    await go(t,'/oj-console/quizzes');await t.getByRole('link',{name:'Receipt quiz',exact:true}).click();
    await t.getByRole('link',{name:'전체 버전 제출 3회 · 2명'}).click();
    assert.equal(await table.locator('tbody tr').count(),3);
    await table.locator('#quiz-receipt-'+s.quiz[1]).getByRole('link').click();
    assert.ok((await table.locator('#quiz-receipt-'+s.quiz[1]).innerText()).includes('submitted <sample> 1'));
    assert.doesNotMatch(await table.innerText(),/PRIVATE-KEY|정답|점수|submitted <sample> [023]/);
    await measured('quiz-receipts');
    await go(t,quiz+'?assessment=receipts&attempt='+s.quiz[3]);assert.ok(!(await table.innerText()).includes('submitted <sample>'));
    for(const p of [l,o]){
        for(const dest of [cls+'?assessment=receipts&submission=801',quiz+'?assessment=receipts&attempt='+s.quiz[1]]){
            const r=await p.goto(root+dest,{waitUntil:'domcontentloaded'});assert.ok([403,404].includes(r.status()));
            assert.doesNotMatch(await p.content(),/SYNTHETIC-LEARNER-CODE|submitted &lt;sample&gt;/);
        }
    }
    fs.writeFileSync(path.join(proof,'result.json'),JSON.stringify({core:s.core,wp:s.wp,db:s.db,sourceVisible,
        classSubmittedPeople:2,quizAttempts:3,quizPeople:2,checks},null,2));
    console.log('PASS: scoped class and quiz receipts, source parity, unauthorized GETs, count links and responsive phases.');
 } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
