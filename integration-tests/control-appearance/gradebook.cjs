'use strict';
const path=require('node:path'), fs=require('node:fs'), {execFileSync}=require('node:child_process');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const assert=require('node:assert/strict');
const root=path.resolve(__dirname,'../..'), pkg=path.join(root,'oj-integration-rebuild/oj-platform');
const out=path.join(root,'_notes/documents/control-appearance-20261129/after');
fs.mkdirSync(out,{recursive:true});
const html=execFileSync(process.env.PHP_BINARY||'php',['-r',"ob_start();require 'tests/Unit/group-workspace-matrix.php';ob_end_clean();echo $first;"],{cwd:pkg,encoding:'utf8'});
const ext=process.env.PHP_EXTENSION_DIR?['-d','extension_dir='+process.env.PHP_EXTENSION_DIR,'-d','extension=pdo_sqlite','-d','extension=mbstring']:[];
const rubric=JSON.parse(execFileSync(process.env.PHP_BINARY||'php',[...ext,'tests/Integration/class-rubric-library.php','--browser'],{cwd:pkg,encoding:'utf8'}).trim().split(/\r?\n/).pop()).html;
(async()=>{
    const b=await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
    const rows=[], rubrics=[];
    try{
        for(const width of [390,1280]){
            const p=await b.newPage({viewport:{width,height:800},reducedMotion:'reduce'});
            await p.setContent('<!doctype html><meta charset=utf-8><body class="ojp-app"><main>'+html+'</main>');
            await p.addStyleTag({path:path.join(pkg,'resources/ui/css/oj-ui-system.css')});
            const form=p.locator('#assessment-matrix form');
            await form.locator('select').focus();
            await p.waitForFunction(()=>getComputedStyle(document.activeElement).boxShadow!=='none');
            await p.emulateMedia({forcedColors:'active'});
            assert.notEqual(await form.locator('select').evaluate(e=>getComputedStyle(e).outlineStyle),'none');
            await p.emulateMedia({forcedColors:'none'});
            await form.locator('select').selectOption('40');
            assert.equal(await form.evaluate(f=>new FormData(f).get('matrix_size')),'40');
            rows.push(await form.evaluate((f,width)=>({width,controls:[...f.querySelectorAll('select,button')].map(e=>{const s=getComputedStyle(e);return {tag:e.tagName,cls:e.className,height:e.getBoundingClientRect().height,border:s.border,padding:s.padding,font:s.fontSize,radius:s.borderRadius};})}),width));
            await form.screenshot({path:path.join(out,'gradebook-'+width+'.png')});await p.close();
            const q=await b.newPage({viewport:{width,height:800},reducedMotion:'reduce'});
            await q.setContent('<!doctype html><meta charset=utf-8><body class="ojp-app"><main>'+rubric+'</main>');
            await q.addStyleTag({path:path.join(pkg,'resources/ui/css/oj-ui-system.css')});
            await q.addScriptTag({path:path.join(pkg,'resources/features/class-problem-assessment/editor.js')});
            await q.locator('summary').first().click();
            assert.equal(await q.locator('[data-add]').isVisible(),false);
            await q.locator('[data-mode]').selectOption('grouped');
            await q.locator('[data-add]').click();
            await q.getByRole('button',{name:'구간 추가',exact:true}).first().click();
            await q.getByRole('button',{name:'구간 삭제',exact:true}).last().click();
            await q.getByRole('button',{name:'기준 삭제',exact:true}).last().click();
            const panel=q.locator('[data-class-rubric]');
            rubrics.push(await panel.evaluate((f,width)=>({width,controls:[...f.querySelectorAll('select,button,input:not([type=hidden])')].filter(e=>e.getBoundingClientRect().width>0).map(e=>{const s=getComputedStyle(e);return {tag:e.tagName,type:e.type,label:e.getAttribute('aria-label')||e.labels?.[0]?.childNodes[0]?.textContent||e.innerText,cls:e.className,height:e.getBoundingClientRect().height,border:s.border,padding:s.padding,font:s.fontSize,radius:s.borderRadius};})}),width));
            assert.ok(rows.at(-1).controls.every(c=>c.height>=40));
            assert.ok(rubrics.at(-1).controls.every(c=>c.height>=40));
            assert.ok(await panel.evaluate(f=>f.scrollWidth<=f.clientWidth+1),'rubric overflow');
            await panel.locator('[data-criteria]').screenshot({path:path.join(out,'rubric-'+width+'.png')});
            await q.evaluate(()=>document.documentElement.dataset.ojpScheme='dark');
            const input=panel.getByLabel('기준 이름');
            await input.focus();
            await q.waitForFunction(()=>{const s=getComputedStyle(document.activeElement);return s.boxShadow!=='none' && s.backgroundColor!==s.color;});
            await q.close();
        }
        fs.writeFileSync(path.join(out,'gradebook.json'),JSON.stringify(rows,null,2));
        fs.writeFileSync(path.join(out,'rubric.json'),JSON.stringify(rubrics,null,2));console.log('Gradebook and expanded rubric sampled at both widths.');
    }finally{await b.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
