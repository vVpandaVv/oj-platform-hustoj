'use strict';
const {spawn} = require('node:child_process');
const {once} = require('node:events');
const {mkdtemp, rm} = require('node:fs/promises');
const {tmpdir} = require('node:os');
const path = require('node:path');
const net = require('node:net');
const assert = require('node:assert/strict');

(async () => {
    const dir = await mkdtemp(path.join(tmpdir(), 'oj-sharing-'));
    const socket = net.createServer();
    socket.listen(0,'127.0.0.1'); await once(socket,'listening');
    const address = '127.0.0.1:'+socket.address().port;
    await new Promise(resolve=>socket.close(resolve));
    const server = spawn(process.env.PHP_BINARY || (process.platform==='win32'?'D:/php/php.exe':'php'),
        ['-d','extension=zip','-d','extension=openssl','-d','extension=pdo_sqlite','-S',address,path.join(__dirname,'http-fixture.php')],
        {windowsHide:true,env:{...process.env,OJ_SHARE_TEST_DIR:dir},stdio:['ignore','ignore','pipe']});
    const base = 'http://'+address;
    let logs=''; server.stderr.on('data',s=>{logs+=String(s);});
    const call=(edition,resource,actor,body)=>fetch(base+'/'+edition+'/'+resource,{method:body?'POST':'GET',headers:{'X-Teacher':String(actor)},body});
    function form(data) {const f=new FormData(); for(const [key,value] of Object.entries({nonce:'fixture-nonce',...data}))f.set(key,value); return f;}
    try {
        for(let i=0;i<80;i++){try{await call('primary','count',1); break;}catch{await new Promise(r=>setTimeout(r,50));}}
        const source=await(await call('primary','seed',1)).json();
        const download=await call('primary','action',1,form({operation:'export',kind:'teaching-tools-lesson',ref:source.data.lesson}));
        assert.equal(download.headers.get('Content-Type'),'application/zip');
        const file=new Blob([await download.arrayBuffer()],{type:'application/zip'});
        const upload=(actor,key,blob=file)=>call('judge','action',actor,form({operation:'import',kind:'teaching-tools-timeattack',request_id:key,assessment:blob}));
        const id=crypto.randomUUID();
        const blockedUpload=(name,kind,blob)=>call('judge','action?'+name,2,form({operation:'import',kind,request_id:crypto.randomUUID(),assessment:blob}));
        for (const option of ['omit_quiz','new_quiz']) {
            const blocked=await blockedUpload(option,'teaching-tools-lesson',file);
            assert.equal(blocked.status,422);
            assert.match((await blocked.json()).data.message,/teaching-tools-quiz/);
        }
        const extension=await call('primary','action?third_party',1,form({operation:'export',kind:'test-extension',ref:source.data.quiz}));
        assert.equal(extension.headers.get('Content-Type'),'application/zip');
        const blocked=await blockedUpload('third_party&omit_quiz','test-extension',new Blob([await extension.arrayBuffer()]));
        assert.equal(blocked.status,422); assert.match((await blocked.json()).data.message,/teaching-tools-quiz/);
        assert.deepEqual((await(await call('judge','count',2)).json()).data,{lessons:0,quizzes:0});
        const result=await(await upload(2,id)).json();
        assert.equal(result.data.kind,'teaching-tools-lesson');
        assert.deepEqual((await(await upload(2,id)).json()).data,result.data);
        assert.deepEqual((await(await call('judge','count',2)).json()).data,{lessons:1,quizzes:1});
        assert.equal((await upload(3,crypto.randomUUID())).status,422);
        assert.equal((await upload(2,crypto.randomUUID(),new Blob(['damaged']))).status,422);
        const re=await call('judge','action',2,form({operation:'export',kind:'teaching-tools-lesson',ref:result.data.ref}));
        assert.equal(re.headers.get('Content-Type'),'application/zip');
        assert.ok((await re.arrayBuffer()).byteLength>0);
        assert.equal((await upload(2,crypto.randomUUID())).status,200);
        assert.deepEqual((await(await call('judge','count',2)).json()).data,{lessons:2,quizzes:2});
        const reverse=await call('judge','action',2,form({operation:'export',kind:'teaching-tools-lesson',ref:result.data.ref}));
        assert.equal(reverse.status,200);
        const reverseBody=form({operation:'import',kind:'teaching-tools-quiz',request_id:crypto.randomUUID(),
            assessment:new Blob([await reverse.arrayBuffer()],{type:'application/zip'})});
        const back=await (await call('primary','action',1,reverseBody)).json();
        assert.equal(back.data.kind,'teaching-tools-lesson');
        assert.deepEqual((await (await call('primary','count',1)).json()).data,{lessons:2,quizzes:2});
        console.log('HTTP multipart in both directions across separate primary and Judge0 databases: nested lesson, binary download, retry, independent copies and rejection checks passed.');
        if (process.argv.includes('--browser')) {
            const {chromium} = require('playwright');
            const browser = await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH});
            try {
                const source = await browser.newPage({extraHTTPHeaders:{'X-Teacher':'1'}});
                await source.goto(base+'/primary/ui');
                const downloadEvent = source.waitForEvent('download');
                await source.getByRole('button',{name:'평가 다운로드'}).click();
                const downloaded = await downloadEvent;
                assert.equal(downloaded.suggestedFilename(),'디지털 문화.ojeval.zip');
                const recipient = await browser.newPage({extraHTTPHeaders:{'X-Teacher':'2'}});
                await recipient.goto(base+'/judge/ui');
                const choose = recipient.waitForEvent('filechooser');
                await recipient.getByRole('button',{name:'평가 업로드'}).click();
                await (await choose).setFiles(await downloaded.path());
                await recipient.waitForURL('**/judge/oj-console/addons/teaching-tools/operations?design=*');
                await recipient.getByRole('status').getByText('평가를 새 사본으로 가져왔습니다.').waitFor();
                console.log('Chromium: actual download button, filename, file picker, recipient native location and confirmation passed.');
            } finally { await browser.close(); }
        }
    } catch(error) { console.error(logs); throw error; }
    finally {const closed=once(server,'close'); server.kill(); await closed; await rm(dir,{recursive:true,force:true});}
})().catch(e=>{console.error(e);process.exitCode=1;});
