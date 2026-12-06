'use strict';

const assert=require('node:assert/strict');
const fs=require('node:fs'),path=require('node:path');

// Measure the actual rendered fields, including rows without a button or timestamp.
module.exports=async function checkReceiptLayout(page, records, mobile, run){
    const section=page.getByRole('region',{name:'제출 명단'});
    await section.locator('.ocl-receipt-fields').first().waitFor();
    const measured=await section.evaluate(root=>{
        const rect=e=>{const r=e.getBoundingClientRect();return {x:r.x,y:r.y,w:r.width,h:r.height};};
        const head=root.querySelector('.ocl-receipt-head');
        return {
            width:root.clientWidth,viewport:innerWidth,overflow:root.scrollWidth-root.clientWidth,
            header:getComputedStyle(head).display,headers:[...head.children].map(e=>({text:e.textContent,...rect(e)})),
            rows:[...root.querySelectorAll('li.ocl-receipt-row')].map(row=>{
                const dl=row.querySelector('dl'), style=getComputedStyle(row), grid=getComputedStyle(dl);
                return {border:parseFloat(style.borderBottomWidth),radius:parseFloat(style.borderRadius),
                    grid:grid.display,columns:grid.gridTemplateColumns.split(' ').length,
                    cells:[...dl.children].map(group=>{
                        const label=group.querySelector('dt'),value=group.querySelector('dd'),date=value.querySelector('time');
                        return {...rect(group),label:label.textContent,labelWidth:rect(label).w,labelHeight:rect(label).h,
                            clip:getComputedStyle(label).clipPath,value:value.textContent,button:!!value.querySelector('button'),time:date?.dateTime||null};
                    })
                };
            })
        };
    });
    const labels=['학생','제출 상태','최근 제출 시각','제출 원문'];
    assert.equal(measured.header,mobile?'none':'grid');
    assert.deepEqual(measured.headers.map(h=>h.text),labels);
    assert(measured.overflow<=1,'Receipt content overflows');
    assert.equal(measured.rows.length,records.length);
    assert(records.some(r=>r.submissionId)&&records.some(r=>!r.submissionId),'Both status cases required');
    const near=(a,b)=>Math.abs(a-b)<=1;
    for(const [i,r] of measured.rows.entries()){
        const c=r.cells, expected=records[i];
        assert.equal(r.grid,'grid');assert.equal(r.columns,mobile?2:4);assert(r.border>=1);
        assert.deepEqual(c.map(x=>x.label),labels);
        assert.equal(c[0].value,expected.displayName);
        assert.equal(c[1].value,expected.submissionId?'제출':'미제출');
        assert.equal(c[2].time,expected.submittedAt?.replace(' ','T')||null);
        assert.equal(c[2].value,expected.submittedAt?.slice(0,16).replace('T',' ')||'기록 없음');
        assert.equal(c[3].button,!!expected.submissionId);
        assert.equal(c[3].value,expected.submissionId?'원문 열기':'제출본 없음');
        assert(c.every(f=>f.w>0&&f.x>=-1&&f.x+f.w<=measured.viewport+1));
        if(mobile){
            assert.equal(r.radius,0,'The redesigned receipt list keeps flat rows, including on mobile');assert(c.every(f=>f.clip==='none' && f.labelWidth>10 && f.labelHeight>10));
            assert(near(c[0].x,c[2].x)&&near(c[1].x,c[3].x)&&c[2].y>=c[0].y+c[0].h);
        }else{
            c.forEach((f,j)=>assert(near(f.x,measured.headers[j].x),'Header and data columns must align: '+labels[j]));
        }
    }
    const dir=process.env.OCL_RECEIPT_LAYOUT_OUTPUT;
    if(dir){
        fs.mkdirSync(dir,{recursive:true});const prefix=path.join(dir,run+'-'+measured.viewport);
        fs.writeFileSync(prefix+'.json',JSON.stringify(measured,null,2)+'\n');
        await section.screenshot({path:prefix+'.png'});
    }
    console.log('PASS rendered '+run+': '+measured.viewport+'px, '+measured.rows.length+' rows, '+measured.rows[0].columns+' columns, overflow '+measured.overflow+'px');
};
