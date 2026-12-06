const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const origin = 'http://codelab.test', base = '/oj-console/addons/oj-code-lab/projects';
(async () => {
    const browser = await chromium.launch({executablePath: process.env.PLAYWRIGHT_EXECUTABLE_PATH, channel: 'chrome'});
    try {
        for (const templates of [false, true]) {
            const start = base + (templates ? '/templates' : ''), end = base + (templates ? '' : '/templates');
            const view = templates ? 'assignments' : 'templates';
            for (const [query, expected] of [['', ''], ['&archived=1&id=54&stage=old#fragment','?archived=1'], ['&archived=1&archived=1',''], ['&archived=true','']]) {
                const ctx = await browser.newContext(), p = await ctx.newPage(), requests = [];
                await ctx.route('**/*', r => {
                    const u = new URL(r.request().url());
                    if (u.origin !== origin) return r.abort();
                    if (u.pathname.startsWith('/api/')) { requests.push(u); return r.fulfill({json:{items:[],contexts:[],groups:[]}}); }
                    if (u.pathname.startsWith('/js/')) return r.fulfill({path:path.join(__dirname,'../resources/js',path.basename(u.pathname)),contentType:'text/javascript'});
                    const config = {restUrl:origin+'/api',templatesUrl:base+'/templates',assignmentsUrl:base,listView:u.pathname.endsWith('/templates')?'templates':'assignments'};
                    const body = u.pathname === '/before' ? '<a href="'+start+'?view='+view+query+'">Open</a>' : '<main data-ocl-projects-admin data-config=\''+JSON.stringify(config)+'\'><h1 data-field="heading"></h1><div data-field="messages"></div><div data-field="app"></div><dialog data-sheet="admin"></dialog></main><script src="/js/project-common.js"></script><script src="/js/projects-admin.js"></script>';
                    return r.fulfill({contentType:'text/html; charset=utf-8',body});
                });
                await p.goto(origin+'/before');
                await p.getByText('Open').click();
                await p.waitForURL(origin+end+expected);
                await p.locator('.ocl-empty').filter({hasText:templates?'배포한 프로젝트가 없습니다':'템플릿이 없습니다'}).waitFor();
                assert.equal(await p.getByLabel('보관한 항목 포함').count(), expected?1:0);
                if(expected)assert.ok(await p.getByLabel('보관한 항목 포함').isChecked());
                assert.equal(requests.at(-1).searchParams.get('archived'), expected?'1':null);
                await p.goBack(); assert.equal(p.url(), origin+'/before');
                await ctx.close();
            }
        }
        console.log('PASS 8 legacy console list navigations: both directions, checked filter + request, discard unknown/duplicate/invalid, Back.');
    } finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exitCode=1;});
