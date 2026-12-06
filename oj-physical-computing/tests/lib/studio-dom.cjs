'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {JSDOM} = require(require.resolve('jsdom', {paths:[path.resolve(__dirname, '../../runner')]}));
const labels = ['평가 기준','활동 설계','검토','배포','제출 현황','평가','보고서'];
function studio(t, script, html, query='') {
    const dom = new JSDOM(html,{url:'https://studio.invalid/'+query,runScripts:'outside-only'});
    const w=dom.window, d=w.document;
    t.after(()=>w.close());
    w.matchMedia=()=>({matches:false,addEventListener(){},removeEventListener(){},addListener(){},removeListener(){}});
    w.fetch=()=>{throw Error('Network disabled');};
    w.HTMLDialogElement.prototype.showModal=function(){this.open=true;};
    w.HTMLDialogElement.prototype.close=function(){this.open=false;this.dispatchEvent(new w.Event('close'));};
    w.eval(fs.readFileSync(path.resolve(__dirname,'../../resources/js/physical-computing.js'),'utf8'));
    w.eval(fs.readFileSync(script,'utf8'));
    const tick=()=>new Promise(resolve=>setImmediate(resolve));
    const click=async (label,where=d)=>{
        const b=[...where.querySelectorAll('button')].find(n=>!n.closest('[hidden]') && (n.textContent===label||n.getAttribute('aria-label')===label));
        assert.ok(b,'missing '+label+': '+where.textContent);assert.equal(b.disabled,false,label);b.click();await tick();
    };
    const nav=(active)=>{
        const bars=d.querySelectorAll('nav[aria-label="평가 단계"]');assert.equal(bars.length,1);
        assert.ok(bars[0].classList.contains('ojp-assessment-steps'));
        assert.equal(bars[0].dataset.ojpTeacherPhases,'v1');assert.equal(bars[0].querySelectorAll('.ojp-step-index,.ojpc-workflow-stage').length,0);
        assert.deepEqual([...bars[0].children].map(n=>n.getAttribute('aria-label')),labels);
        assert.deepEqual([...bars[0].querySelectorAll('[aria-current="step"]')].map(n=>n.getAttribute('aria-label')),[active]);
    };
    return {w,d,click,nav,tick};
}
module.exports={studio};
