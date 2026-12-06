'use strict';
const fs=require('node:fs'),path=require('node:path');
const {measure}=require('./observe.cjs');
process.env.OJ_ML_PLAYWRIGHT=process.env.PLAYWRIGHT_PATH;
const {chromium,makePage,assets}=require('../../oj-ml-playgrounds/tests/browser-workflow-smoke.cjs');
const after=process.argv.includes('--review');
const root=path.resolve(__dirname,'../..'),out=path.join(root,'_notes/documents/control-appearance-20261129',after?'after':'');
assets['/addon.css'][1]=fs.readFileSync(path.join(root,'oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css'),'utf8')+'\n'+assets['/addon.css'][1];
(async()=>{
    const b=await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
    try{
        const rows=[];
        for(const type of ['console-assignments','console-results','lab']){
            const {page,context}=await makePage(b,'css-audit',{width:1280,height:860},type);
            try{
                if(type==='console-assignments')await page.locator('[data-oj-ml-assignment-form]').first().waitFor({state:'attached'});
                await page.waitForLoadState('networkidle',{timeout:1500}).catch(()=>{});
                const item={slug:'oj-ml-playgrounds',role:type==='lab'?'student':'teacher',url:'fixture:'+type,variant:'실제 JS·CSS / 모의 REST',...await page.evaluate(measure,after)};
                await page.setViewportSize({width:390,height:844});
                item.mobile={controls:(await page.evaluate(measure,after)).controls};
                rows.push(item);
            }finally{await context.close();}
        }
        fs.writeFileSync(path.join(out,'controls-ml.json'),JSON.stringify({unbound:{},rows},null,2));
        console.log(rows.map(r=>[r.url,r.controls.length]));
    }finally{await b.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
