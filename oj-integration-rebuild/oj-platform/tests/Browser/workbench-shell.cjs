const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || path.join(require('node:os').homedir(),
    '.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright'));
const [kind, origin, ids, cookies, out, site] = JSON.parse(fs.readFileSync(0, 'utf8'));
assert.match(origin, /^http:\/\/127\.0\.0\.1:\d+$/);
(async () => {
    const browser = await chromium.launch({executablePath: process.env.PLAYWRIGHT_EXECUTABLE_PATH ||
        'C:/Program Files/Google/Chrome/Application/chrome.exe', headless:true});
    const results = [];
    const save = () => fs.writeFileSync(path.join(out,'observations.json'),JSON.stringify({kind,wp:ids.version,db:ids.db,results},null,2));
    try {
        for (const role of ['teacher','outside','student']) {
            const ctx = await browser.newContext({locale:'ko-KR', serviceWorkers:'block'});
            await ctx.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.origin !== origin) return route.abort();
                // Serve the installed static bytes as a web server would; leave WP documents and REST on real HTTP.
                if (site && url.pathname.startsWith('/school/') && /\.(?:css|js|svg|png|woff2?)$/i.test(url.pathname)) {
                    const file = path.resolve(site,'.'+decodeURIComponent(url.pathname.slice(7)));
                    if (file.startsWith(path.resolve(site)+path.sep) && fs.existsSync(file)) return route.fulfill({path:file});
                }
                return route.continue();
            });
            await ctx.addCookies(Object.entries(cookies[role]).map(([name,value])=>({name,value,url:origin})));
            const p = await ctx.newPage();
            p.setDefaultNavigationTimeout(120000);
            const go = async dest => {
                const response = await p.goto(origin+'/school'+dest,{waitUntil:'domcontentloaded'});
                console.log(kind,role,dest,response.status());
                return response.status();
            };
            const cls = '/classes/'+ids.cid, group = '/oj-console/groups/'+ids.gid+'/'+(kind==='normal'?'gradebook':'ranking');
            if (kind==='normal' && (role==='teacher' || role==='outside')) {
                const dest = '/oj-console/addons/oj-primm';
                await p.setViewportSize({width:1440,height:900});
                assert.equal(await go(dest),200);
                const merged = p.locator('.ojp-addon-workbench');
                await merged.locator('[data-primm-header] .ojprimm-stage-picker').waitFor();
                assert.equal(await p.locator('.ojp-console-breadcrumb').count(),0);
                assert.equal(await p.locator('nav[aria-label="이 기능의 화면"]:visible').count(),0);
                assert.equal(await merged.locator('a[data-ojp-return]').count(),1);
                const settings = merged.getByRole('link',{name:'설정',exact:true});
                if (role==='teacher') {
                    const menu=merged.locator('.ojp-addon-views');
                    assert.equal(await menu.evaluate(e=>e.open),false);
                    const aligned=await merged.evaluate(el=>{
                        const rect=x=>x.getBoundingClientRect(), header=rect(el.querySelector('header'));
                        return [...el.children].every(x=>rect(x).top<header.bottom && rect(x).bottom>header.top);
                    });
                    assert.ok(aligned,'desktop addon bar wraps');
                    await p.screenshot({path:path.join(out,'primm-137-teacher-desktop.png')});
                    await menu.locator('summary').click();
                    assert.equal(await settings.count(),1);
                    await p.screenshot({path:path.join(out,'primm-137-settings.png')});
                    const [pageResponse] = await Promise.all([p.waitForNavigation({waitUntil:'domcontentloaded'}), settings.click()]);
                    assert.equal(pageResponse.status(),200);
                    assert.ok(p.url().endsWith('/oj-console/addons/oj-primm/settings'));
                    assert.equal(await p.locator('form input[name=oj_primm_retention_days]').count(),1);
                } else {
                    assert.equal(await merged.locator('a[href$="/settings"]').count(),0);
                    assert.equal(await go(dest+'/settings'),403);
                }
                results.push({role,path:dest,visibleBreadcrumbs:0,visibleSeparateLocalNavs:0,settings:role==='teacher'});
                save();
            }
            if (role !== 'teacher') {
                const status = await go(group);
                assert.ok(status === 403 || status === 404, 'teacher report: '+status);
                assert.equal(await p.locator('#assessment-matrix, [data-ojp-workbar]').count(),0);
                results.push({role,path:group,status});
            }
            if (role === 'outside') {
                const status = await go(cls);
                assert.ok([403,404].includes(status), 'private class: '+status);
                results.push({role,path:cls,status});
            } else {
                for (const dest of (role === 'teacher' ? [group, '/oj-console/classes/'+ids.cid+'/edit'] : [cls, cls+'/submissions'])) {
                    assert.equal(await go(dest),200, role+' '+dest);
                    for (const width of [320,390,768,1440,720]) {
                        await p.setViewportSize({width,height:900});
                        const bar = p.locator('[data-ojp-workbar]'), menu = bar.locator('details'), summary = menu.locator('summary');
                        assert.equal(await bar.count(),1, role+' '+dest+': '+(await p.title()));
                        const heading = await bar.locator('h1').innerText();
                        assert.match(heading,/작업줄 (수업|그룹)/);
                        const back = new URL(await bar.locator('[data-ojp-return]').evaluate(a=>a.href)).pathname;
                        assert.equal(back, '/school'+(role==='student'?'/classes':dest===group?'/oj-console/groups':'/oj-console/classes'));
                        assert.equal(await menu.evaluate(e=>e.open),false);
                        await summary.focus(); await summary.press('Enter');
                        const current = menu.locator('nav [aria-current=page]');
                        assert.equal(await current.count(),1);
                        const links = menu.getByRole('link');
                        assert.ok(await links.count()>1);
                        await links.first().focus(); await p.keyboard.press('Escape');
                        assert.equal(await menu.evaluate(e=>e.open),false);
                        assert.ok(await summary.evaluate(e=>document.activeElement===e));
                        const layout = await p.evaluate(()=>({document:document.documentElement.scrollWidth,
                            viewport:innerWidth,barHeight:Math.round(document.querySelector('[data-ojp-workbar]').getBoundingClientRect().height)}));
                        assert.ok(layout.document<=width+1, JSON.stringify({role,dest,width,layout}));
                        if (role==='student' && dest===cls) {
                            assert.equal(await p.locator('[data-ojp-workbar] a[href*="oj-console"]').count(),0);
                            assert.ok((await p.locator('body').innerText()).includes(kind==='normal'?'합성 문제 활동':'701'));
                        }
                        if ([320,1440].includes(width)) await p.screenshot({path:path.join(out,role+'-'+dest.split('/').pop()+'-'+width+'.png')});
                        results.push({role,path:dest,width,heading,back,view:await summary.innerText(),...layout});
                    }
                    await barReturn(p,go,dest);
                }
                assert.equal(await go('/board'),200);
                assert.ok(await p.locator('form[method=get] input').count());
                results.push({role,path:'/board',status:200});
            }
            await ctx.close();
        }
        save();
        const proof = path.join(__dirname,'workbench-proof',kind);
        fs.mkdirSync(proof,{recursive:true});
        const samples = kind === 'normal' ? ['primm-137-teacher-desktop.png','primm-137-settings.png','teacher-gradebook-1440.png'] :
            ['teacher-ranking-1440.png'];
        for (const name of ['observations.json','student-'+ids.cid+'-320.png',...samples]) {
            fs.copyFileSync(path.join(out,name),path.join(proof,name));
        }
        console.log(kind, 'PASS', results.length,'role/route/viewport observations');
    } finally {
        save();
        await browser.close();
    }
})().catch(e=>{console.error(e);process.exitCode=1});
async function barReturn(p,go,dest) {
    const back = p.locator('[data-ojp-return]');
    const target = await back.evaluate(a=>a.href);
    await back.click(); assert.equal(p.url(),target);
    await p.goBack(); assert.equal(new URL(p.url()).pathname,'/school'+dest);
}
