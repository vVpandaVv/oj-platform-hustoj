'use strict';
const fs=require('node:fs'),path=require('node:path'),{execFileSync}=require('node:child_process');
const {measure}=require('./observe.cjs');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const root=path.resolve(__dirname,'../..'),pkg=path.join(root,'oj-integration-rebuild/oj-research');
const after=process.argv.includes('--review');
const ext=process.env.PHP_EXTENSION_DIR?['-d','extension_dir='+process.env.PHP_EXTENSION_DIR,'-d','extension=mbstring','-d','extension=pdo_sqlite']:[];
const views=JSON.parse(execFileSync(process.env.PHP_BINARY||'php',[...ext,'-r',"ob_start();require 'tests/E2E/research-ui.php';ob_end_clean();echo json_encode($snapshots,JSON_THROW_ON_ERROR);"],{cwd:pkg,encoding:'utf8'}));
(async()=>{
    const b=await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
    try{
        const rows=[];
        for(const [name,html] of Object.entries(views)){
            const page=await b.newPage({viewport:{width:1280,height:860}});
            await page.route('**/*',r=>r.abort());
            await page.setContent('<!doctype html><html lang="ko"><meta charset="utf-8"><body class="ojp-app"><main class="ojp-public-main"><div class="ojp-shell">'+html+'</div></main>');
            for(const css of ['../oj-platform/resources/ui/css/oj-ui-system.css','assets/research.css'])await page.addStyleTag({path:path.resolve(pkg,css)});
            const row={slug:'oj-research',role:name==='student'?'student':'teacher',url:'fixture:'+name,variant:'실제 PHP 뷰 / 모의 저장소',...await page.evaluate(measure,after)};
            await page.setViewportSize({width:390,height:844});
            row.mobile={controls:(await page.evaluate(measure,after)).controls};rows.push(row);await page.close();
        }
        fs.writeFileSync(path.join(root,'_notes/documents/control-appearance-20261129',after?'after':'','controls-research.json'),JSON.stringify({unbound:{},rows},null,2));console.log(rows.map(r=>[r.url,r.controls.length]));
    }finally{await b.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
