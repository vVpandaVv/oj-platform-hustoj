// Usage: node wordpress-live.cjs <fresh WordPress core> <MariaDB bin> <php.exe> <php.ini> <platform.zip> <teaching-tools.zip>
'use strict';
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const net = require('node:net');
const {spawn, execFile} = require('node:child_process');
const {promisify} = require('node:util');
const {randomUUID, createHash} = require('node:crypto');
const assert = require('node:assert/strict');
const run = promisify(execFile);
const pause = ms => new Promise(resolve => setTimeout(resolve, ms));

async function port() {
    const listener = net.createServer();
    await new Promise((resolve, reject) => listener.once('error', reject).listen(0, '127.0.0.1', resolve));
    const chosen = listener.address().port;
    await new Promise(resolve => listener.close(resolve));
    return chosen;
}
async function main() {
    const args = process.argv.slice(2).map(p => path.resolve(p));
    if (![6,7].includes(args.length)) throw Error('Specify WordPress core, MariaDB bin, PHP, php.ini and both official ZIPs.');
    const [source, dbBin, php, ini, platform, teaching, stagingSource] = args;
    const tmp = await fs.mkdtemp(path.join(os.tmpdir(), 'oj-share-site-'));
    const site = path.join(tmp, 'wordpress');
    const data = path.join(tmp, 'mariadb');
    const dbPort = await port();
    const httpPort = await port();
    const dbPass = randomUUID();
    const env = {...process.env, OJ_SHARE_WP_DIR:site, OJ_SHARE_WP_HOST:'127.0.0.1:'+httpPort, OJ_SHARE_DB_PORT:String(dbPort),
        OJ_SHARE_DB_SECRET:dbPass, OJ_SHARE_ACCOUNT_SECRET:randomUUID(), MYSQL_PWD:dbPass};
    const common = {env, cwd:tmp, windowsHide:true, maxBuffer:1024*1024*4, encoding:'utf8'};
    const p = ['-c', ini, '-d', 'extension=mbstring','-d','display_errors=0','-d','log_errors=1','-d','error_log='+path.join(tmp,'php.log'),'-d','zend.exception_ignore_args=1','-d','error_reporting=22527','-d','memory_limit=512M'];
    const helper = path.join(__dirname, 'wordpress-fixture.php');
    const pre = 'http://'+env.OJ_SHARE_WP_HOST;
    const api = pre+'/index.php?rest_route=/teaching-tools/v1/assessment-designs/quiz';
    const endpoint = pre+'/wp-admin/admin-post.php';
    const services = [];
    let completed = false;
    const exe = name => path.join(dbBin, name + (process.platform === 'win32' ? '.exe' : ''));
    const db = ['--no-defaults','--protocol=tcp','--skip-ssl','--host=127.0.0.1','--port='+dbPort,'--user=root'];
    const digest = async zip => createHash('sha256').update(await fs.readFile(zip)).digest('hex');
    async function start(file, argv, label) {
        const fd = await fs.open(path.join(tmp, label+'.log'), 'w');
        const child = spawn(file, argv, {...common, stdio:['ignore',fd.fd,fd.fd]});
        services.push(child);
        await new Promise((resolve,reject) => child.once('spawn', resolve).once('error', reject));
        await fd.close();
        return child;
    }
    async function acting(name) {
        const r = await run(php, [...p, helper,'auth',name], common);
        return JSON.parse(r.stdout);
    }
    async function request(url, who, options={}) {
        const response = await fetch(url,{...options,redirect:'manual',headers:{cookie:who.cookie,'X-WP-Nonce':who.restNonce,...options.headers}});
        if (response.status>=400) throw Error(response.status+' '+(await response.text()).slice(0,450));
        return response;
    }
    try {
        await fs.writeFile(path.join(tmp,'.oj-share-fixture'),'disposable');
        for (const item of await fs.readdir(source, {withFileTypes:true})) {
            if (['wp-config.php','wp-content','.htaccess'].includes(item.name) || item.name.startsWith('.')) continue;
            await fs.cp(path.join(source,item.name), path.join(site,item.name), {recursive:item.isDirectory()});
        }
        const plugins = path.join(site,'wp-content','plugins');
        await fs.mkdir(plugins,{recursive:true});
        const archives = [platform,teaching];
        if (process.env.OJ_SHARE_ESSAY_ZIP) archives.push(path.resolve(process.env.OJ_SHARE_ESSAY_ZIP));
        for (const zip of archives) {
            const recorded = (await fs.readFile(zip+'.sha256','utf8')).trim().split(/\s+/)[0].toLowerCase();
            assert.equal(await digest(zip),recorded);
            await run(php,[...p,'-r',"$z=new ZipArchive(); if($z->open($argv[1])!==true || !$z->extractTo($argv[2]))exit(1);",zip,plugins],common);
        }
        if (stagingSource) {
            const stagingName = path.basename(stagingSource);
            if (!['oj-platform','oj-platform-judge0'].includes(stagingName)) throw Error('Expected a platform source directory.');
            for (const entry of ['src','config','modules','resources','templates','oj-platform.php']) {
                await fs.cp(path.join(stagingSource,entry),path.join(plugins,'oj-platform',entry),{recursive:true});
            }
        }
        await fs.writeFile(path.join(site,'wp-config.php'), `<?php
define('DB_NAME','oj_share_fixture');
define('DB_USER','root');
define('DB_PASSWORD',getenv('OJ_SHARE_DB_SECRET'));
define('DB_HOST','127.0.0.1:'.getenv('OJ_SHARE_DB_PORT'));
define('DB_CHARSET','utf8mb4');
define('DB_COLLATE','');
define('WP_HOME','http://'.getenv('OJ_SHARE_WP_HOST'));
define('WP_SITEURL',WP_HOME);
define('WP_HTTP_BLOCK_EXTERNAL',true);
define('DISABLE_WP_CRON',true);
define('AUTOMATIC_UPDATER_DISABLED',true);
define('WP_DEBUG',false);
$table_prefix='wptest_';
if (!defined('ABSPATH')) define('ABSPATH',__DIR__.'/');
require_once ABSPATH.'wp-settings.php';
`);
        await run(exe('mariadb-install-db'),['--datadir='+data,'--password='+dbPass,'--port='+dbPort], common);
        await start(exe('mariadbd'),['--no-defaults','--basedir='+path.dirname(dbBin),'--datadir='+data,'--port='+dbPort,'--bind-address=127.0.0.1','--console'],'db');
        for(let i=0;i<70;i++) {
            try { await run(exe('mariadb-admin'),[...db,'--connect-timeout=1','ping'],common); break; }
            catch(e) { if(i===69) throw Error('Disposable MariaDB did not become ready: '+e.stderr); await pause(250); }
        }
        await run(exe('mariadb'),[...db,'-e','CREATE DATABASE oj_share_fixture CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'],common);
        if (process.env.OJ_SHARE_LOCAL_SQL_FIXTURE) {
            const fixture = path.resolve(process.env.OJ_SHARE_LOCAL_SQL_FIXTURE);
            const child = await run(php,[...p,fixture],{...common,env:{...env,OJ_SHARE_PHP_BIN:php,OJ_SHARE_PHP_INI:ini}});
            process.stdout.write(child.stdout);
        }
        const install = await run(php,[...p,helper,'install'],common).catch(async e => {
            const logs = await fs.readFile(path.join(tmp,'php.log'),'utf8').catch(()=> '');
            throw Error('WordPress install failed '+String(e.stdout||'').replace(/<[^>]+>/g,' ').replace(/\s+/g,' ').slice(-500)+' '+logs.slice(-1800));
        });
        assert.match(install.stdout,/WordPress installed/);
        await start(php,[...p,'-S',env.OJ_SHARE_WP_HOST,'-t',site],'http');
        for(let i=0;i<50;i++) {
            try {const r=await fetch(pre+'/wp-login.php',{redirect:'manual'});if(r.status<500)break;} catch{}
            await pause(200);
        }
        const admin = await acting('testadmin');
        const setup = await request(endpoint,admin,{method:'POST',body:new URLSearchParams({action:'oj_platform_setup',_wpnonce:admin.setupNonce})});
        if (![301,302,303].includes(setup.status)) throw Error('Initial platform setup did not return its normal redirect: '+setup.status);
        const first = await acting('teacherone');
        const second = await acting('teachertwo');
        if (!first.shareNonce || !second.shareNonce) throw Error('Completed OJ runtime did not register the signed share head. Setup redirect '+setup.headers.get('location'));
        const settings={title:'공개 범위 빠른 응답',mode:'solo',question:'학급 안에서만 보도록 허락받은 자료는 어디에 올릴까요?',
            responseType:'choice', options:['학급 게시판','공개 누리집','공개 SNS'],correctIndex:0,moderationRequired:true,blockedWords:['금지어']};
        const saved=await (await request(api,first,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(settings)})).json();
        assert.match(saved.ref,/^[a-f0-9]{32}$/);
        const list=async who=>await (await request(api,who)).json();
        assert.equal((await list(first)).length,1);assert.equal((await list(second)).length,0);
        const action=async(who,operation,extra={})=>{
            const body=new FormData();
            for(const [key,value] of Object.entries({action:'oj_assessment_share_v2',operation,kind:'teaching-tools-quiz',nonce:who.shareNonce,...extra})) {
                if(value instanceof Blob) body.append(key,value,'evaluation.ojeval.zip'); else body.append(key,value);
            }
            return request(endpoint,who,{method:'POST',body});
        };
        const downloaded=await action(first,'export',{ref:saved.ref});
        assert.match(downloaded.headers.get('content-type'),/application\/zip/);
        const bytes=await downloaded.arrayBuffer();
        assert.equal(Buffer.from(bytes).subarray(0,2).toString(),'PK');
        const replay={assessment:new Blob([bytes],{type:'application/zip'}),request_id:randomUUID()};
        const imported=await (await action(second,'import',replay)).json();
        assert.equal(imported.success,true);
        assert.notEqual(imported.data.ref,saved.ref);
        const retry=await (await action(second,'import',replay)).json();
        assert.equal(retry.data.ref,imported.data.ref);
        const receiver=await list(second);
        assert.equal(receiver.length,1);
        assert.deepEqual(receiver[0].data,(await list(first))[0].data);
        assert.equal(receiver[0].data.correctIndex,0);
        assert.equal(receiver[0].data.question,settings.question);
        const again=await action(second,'export',{ref:imported.data.ref});
        assert.match(again.headers.get('content-type'),/application\/zip/);
        const lessons = pre+'/index.php?rest_route=/teaching-tools/v1/lesson-templates';
        const make = {name:'디지털 문화 수업안',steps:[{text:'공개 범위 판단',mode:'solo',minutes:7,activity:'quiz:'+saved.ref},
            {text:'판단 이유 나누기',mode:'pair',minutes:5,activity:'quiz:'+saved.ref}]};
        const lesson = await (await request(lessons,first,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(make)})).json();
        assert.deepEqual(lesson.steps.map(s=>s.activity),make.steps.map(s=>s.activity));
        const workshop = await action(first,'export',{kind:'teaching-tools-lesson',ref:String(lesson.id)});
        const lessonUpload = await (await action(second,'import',{kind:'teaching-tools-lesson',request_id:randomUUID(),
            assessment:new Blob([await workshop.arrayBuffer()],{type:'application/zip'})})).json();
        assert.equal(lessonUpload.success,true);
        const copiedLesson = await (await request(lessons+'/'+lessonUpload.data.ref,second)).json();
        assert.equal(copiedLesson.name, lesson.name);
        assert.deepEqual(copiedLesson.steps.map(s=>s.minutes),[7,5]);
        const linked = copiedLesson.steps[0].activity;
        assert.equal(copiedLesson.steps[1].activity,linked);
        assert.notEqual(linked,make.steps[0].activity);
        const copiedQuizzes = await list(second);
        assert.deepEqual(copiedQuizzes.find(q=>'quiz:'+q.ref===linked)?.data,receiver[0].data);
        assert.equal(copiedQuizzes.length,2);
        let oral = null;
        if (process.env.OJ_SHARE_ESSAY_ZIP) {
            const originalFile = path.resolve(__dirname,'../../_notes/designs/assessment-share/digital-culture.ojeval.zip');
            const kind='oj-essay-interview';
            const send = async (owner,body) => (await (await action(owner,'import',{kind,request_id:randomUUID(),assessment:new Blob([body],{type:'application/zip'})})).json()).data.ref;
            if (process.env.OJ_SHARE_EXPECT_PLATFORM_REJECTION === '1') {
                const catalog = await run(php,[...p,helper,'catalog'],common);
                assert.deepEqual(JSON.parse(catalog.stdout),{status:'incompatible',code:'addon_platform_incompatible',runtime:false});
                const bytes = await fs.readFile(originalFile);
                await assert.rejects(()=>send(first,bytes), /422/);
                console.log('Published Judge0 baseline reports oj-essay-interview addon_platform_incompatible and denies the first upload.');
                completed = true;
                return;
            }
            const sourceRef = await send(first,await fs.readFile(originalFile));
            const details = async (owner,ref) => (await (await request(pre+'/index.php?rest_route=/oj-essay-interview/v1/assignments/'+ref+'/detail',owner)).json());
            const original = await details(first,sourceRef);
            const file = await action(first,'export',{kind,ref:sourceRef});
            const newRef = await send(second,await file.arrayBuffer());
            const received = await details(second,newRef);
            assert.notEqual(sourceRef,newRef);
            assert.deepEqual(received.oralTasks,original.oralTasks);
            assert.deepEqual(received.rubric,original.rubric);
            assert.equal(received.status,'design_approved');
            assert.equal(received.targets.length,0);
            assert.equal(received.oralTasks.problems.length,6);
            assert.equal(received.oralTasks.problems.flatMap(q=>q.followUps).length,12);
            assert.equal(received.oralTasks.materials.filter(m=>m.visibility==='student').length,6);
            assert.equal(received.oralTasks.materials.filter(m=>m.visibility==='teacher').length,1);
            assert.equal(received.durationMinutes,50);
            assert.equal(received.limit,32);
            const roster = await run(php,[...p,helper,'group'],common);
            const groupId = roster.stdout.trim();
            assert.match(groupId,/^group:[1-9][0-9]*$/);
            const restAction = async (who,id,op,body) => (await (await request(pre+'/index.php?rest_route=/oj-essay-interview/v1/assignments/'+id+'/'+op,who,
                {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)})).json());
            await restAction(second,newRef,'deploy',{targets:[{type:'group',id:groupId}]});
            const learner = await acting('oralstudent');
            const opening = await restAction(learner,newRef,'advance',{turn:0,answer:null});
            assert.equal(opening.messages[0].text, received.oralTasks.problems[0].prompt);
            assert.equal(opening.readings.instructions,received.oralTasks.instructions);
            assert.deepEqual(Object.keys(opening.readings.materials),['m1']);
            const readings = Object.values(opening.readings.materials)[0];
            assert.equal(readings.text,received.materials.find(m=>m.name===readings.title).text);
            const privateText = received.materials.find(m=>m.name===received.oralTasks.materials.find(m=>m.visibility==='teacher').title).text;
            assert.ok(!JSON.stringify(opening).includes(privateText));
            assert.ok(!JSON.stringify(opening).includes(received.oralTasks.answerPolicy));
            const helpQuery = {turn:1,question:'정답을 알려 주세요.', requestId:randomUUID()};
            const helped = await restAction(learner,newRef,'help',helpQuery);
            const reply = helped.help.find(item=>item.question===helpQuery.question);
            assert.ok(reply?.reply && reply.reply.length > 5);
            assert.ok(!reply.reply.includes(privateText) && !reply.reply.includes(received.oralTasks.answerPolicy));
            const resumed = await (await request(pre+'/index.php?rest_route=/oj-essay-interview/v1/assignments/'+newRef+'/session',learner)).json();
            assert.deepEqual(resumed.help,helped.help);
            assert.equal(resumed.turn,1);
            oral={helpRecorded:true,firstStudentQuestion:true,firstReading:true,teacherMemoHidden:true,common:6,probes:12,public:6,private:1,questions:32,minutes:50,floors:received.rubric.reduce((v,c)=>v+c.unobservedScore,0),
                maximum:received.rubric.reduce((v,c)=>v+c.max,0),unassigned:true};
        }
        console.log(JSON.stringify({oral,linkedLessonSteps:2,distinctLinkedActivity:true,wordpress:'7.1',stagingSource:stagingSource || null,platform:first.platform,teachingTools:first.teaching,platformSHA256:await digest(platform),teachingSHA256:await digest(teaching),
            senderCount:1,recipientCount:receiver.length,answers:receiver[0].data.options.length,correct:receiver[0].data.correctIndex,distinctIds:true,idempotentRetry:true,
            roundTripStatus:[downloaded.status,again.status],isolatedLoopback:true}));
        completed = true;
    } finally {
        // Only shut down child processes owned by this invocation. On failure retain the isolated logs.
        for (const child of services.reverse()) {
            if(child.exitCode!==null) continue;
            const done=new Promise(r=>child.once('exit',r));
            child.kill();
            await Promise.race([done,pause(1500)]);
        }
        if (completed && process.env.OJ_SHARE_KEEP_FIXTURE !== '1') {
            const real = await fs.realpath(tmp);
            if (path.dirname(real) !== await fs.realpath(os.tmpdir()) || !path.basename(real).startsWith('oj-share-site-')
                || await fs.readFile(path.join(real,'.oj-share-fixture'),'utf8') !== 'disposable') throw Error('Unexpected test cleanup path.');
            await fs.rm(real,{recursive:true,force:true,maxRetries:5,retryDelay:200});
        }
    }
}
main().catch(e=>{console.error(String(e.message).replace(/--password=[^\s]+/g,'--password=<temporary>'));process.exitCode=1;});

