'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const {execFileSync}=require('node:child_process');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const addon=path.resolve(__dirname,'..'),repo=path.dirname(addon),core=path.join(repo,'oj-integration-rebuild/oj-platform');
const native=JSON.parse(execFileSync(process.env.PHP_BINARY||'D:/php/php.exe',['-d','extension=pdo_sqlite',path.join(__dirname,'completion-state.php'),'--json'],{encoding:'utf8'}));
const out=process.env.ESSAY_COMPLETION_SCREENSHOTS||path.join(repo,'_notes/verification/essay-account-policy-20261207/completion-browser');
fs.mkdirSync(out,{recursive:true});
const results={status:'running',nativeChecks:native.checks,checks:[],pageErrors:[]};
function check(value,label){assert.ok(value,label);results.checks.push(label);}
async function run(browser,width,theme,scenario){
    const label=`${scenario}-${width}-${theme}`;
    const context=await browser.newContext({viewport:{width,height:width<600?844:1000},locale:'ko-KR',isMobile:width<600,hasTouch:width<600,colorScheme:theme});
    const state={value:'active',posts:[],reads:0,unavailable:false};
    const dress=value=>({...structuredClone(native[value]),participation:{configured:true,managed:true,policy:{monitoring:false,fullscreen:'optional',access:'unrestricted'}}});
    await context.addInitScript(()=>{
        document.hasFocus=()=>true;
        const original=setTimeout;
        window.setTimeout=(fn,delay,...args)=>original(fn,delay===45000?150:delay===3500?60:delay===1000?300:delay,...args);
    });
    await context.route('https://completion.test/**',async route=>{
        const request=route.request(),url=new URL(request.url());
        if(url.pathname.startsWith('/api/')){
            if(url.pathname==='/api/assignments')return route.fulfill({json:[{...native.item,status:'active',published:false,publicationStatus:'available'}]});
            if(url.pathname.endsWith('/session')){
                state.reads++;
                if(state.unavailable)return route.fulfill({status:503,json:{message:'서버 저장 상태를 확인할 수 없습니다.'}});
                return route.fulfill({json:dress(state.value)});
            }
            if(url.pathname.endsWith('/advance')){
                const body=request.postDataJSON();state.posts.push(body);
                if(body.answer!==null){
                    check(body.turn===6&&body.answer==='모르겠어'&&body.attempt===1,'Exact final answer is sent once '+label);
                    if(scenario==='no-proof'){state.unavailable=true;return;}
                    if(scenario==='timeout-saved'){state.value='failed';return;}
                    state.value='queued';return route.fulfill({json:dress('queued')});
                }
                check(body.turn===0&&body.attempt===1,'Continuation sends no answer and preserves the attempt '+label);
                state.value='completed';return route.fulfill({json:dress('completed')});
            }
            return route.fulfill({json:{recorded:true}});
        }
        const file=url.pathname==='/app.js'||url.pathname==='/app.css'?path.join(addon,'assets',url.pathname.slice(1))
            :url.pathname.startsWith('/resources/')?path.resolve(core,'.'+url.pathname):null;
        if(file&&fs.existsSync(file))return route.fulfill({path:file,contentType:file.endsWith('.css')?'text/css':file.endsWith('.js')?'text/javascript':'application/octet-stream'});
        return route.fulfill({contentType:'text/html; charset=utf-8',body:`<!doctype html><html lang="ko" data-ojp-scheme="${theme}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/resources/ui/css/oj-ui-system.css"><link rel="stylesheet" href="/app.css"></head><body class="ojp-app"><main style="margin:16px" class="ojei" data-ojei data-config='{"api":"/api/","nonce":"fixture","userId":6,"student":true}'></main><script src="/app.js"></script></body></html>`});
    });
    const page=await context.newPage();page.setDefaultTimeout(8000);
    page.on('pageerror',error=>results.pageErrors.push({scenario:label,message:error.message}));
    try{
        await page.goto('https://completion.test/learn?assignment_id='+native.id);
        await page.getByRole('button',{name:'평가 이어하기',exact:true}).click();
        const answer=page.getByRole('textbox',{name:'나의 답변',exact:true});
        await answer.fill('모르겠어');await page.getByRole('button',{name:'보내기',exact:true}).click();
        if(scenario==='no-proof'){
            await page.getByRole('button',{name:'저장 상태 다시 확인',exact:true}).waitFor();
            check(await page.locator('[data-ojei-completion]').count()===0,'An unanswered HTTP request and failed GET never become submission success '+label);
            check(await page.evaluate(()=>Object.keys(sessionStorage).some(key=>key.endsWith(':draft')&&sessionStorage.getItem(key).includes('모르겠어'))),'Unconfirmed final answer remains in the tab draft '+label);
            check(state.posts.length===1,'Recovery does not resend an unconfirmed answer '+label);
        }else{
            if(scenario==='queued'){
                await page.getByRole('heading',{name:'답변 제출 완료',exact:true}).waitFor();
                await page.reload();
            }
            await page.getByRole('heading',{name:scenario==='queued'?'평가 응시 완료':'답변 제출 완료',exact:true}).waitFor();
            check(await page.getByText('AI가 답변을 살펴보고 있어요…',{exact:true}).count()===0,'Terminal display cannot leave a generic thinking bubble '+label);
            if(scenario==='timeout-saved'){
                check(await page.getByText('예정된 마지막 질문의 답변까지 서버에 저장했습니다.',{exact:true}).isVisible(),'Server-confirmed final submission includes its reason '+label);
                check(await page.getByText(/답변은 저장됐지만 AI 채점을 완료하지 못했습니다/).isVisible(),'AI grading failure stays distinct from answer submission '+label);
                check(await page.getByRole('button',{name:'채점 처리 이어가기',exact:true}).count()===0,'Uncertain grading errors do not offer a new AI dispatch '+label);
                await page.reload();await page.getByRole('heading',{name:'답변 제출 완료',exact:true}).waitFor();
                check(state.posts.length===1,'Reload reads the same saved completion without resending '+label);
                await page.getByText('저장된 전체 문답',{exact:true}).click();
                check(await page.getByText('모르겠어',{exact:true}).isVisible(),'Saved last answer is visible in its transcript '+label);
                await page.screenshot({path:path.join(out,label+'-submitted.png'),fullPage:true});
                state.value='completed';await page.getByRole('button',{name:'채점 상태 확인',exact:true}).click();
                await page.getByRole('heading',{name:'평가 응시 완료',exact:true}).waitFor();
                check(state.posts.length===1,'Manual grading-status read cannot dispatch or resend an answer '+label);
            }else{
                check(state.posts.length===2&&state.posts[1].answer===null,'Queued final grading resumes once with a null answer '+label);
            }
            check(await page.getByText('제출은 끝났습니다. 선생님이 점수와 피드백을 확인한 뒤 결과를 공개합니다.',{exact:true}).isVisible(),'Completion makes teacher review and publication explicit '+label);
            check(await page.locator('.ojei-score').count()===0,'Unapproved native AI grade remains hidden '+label);
            check(await page.getByRole('link',{name:'평가 목록',exact:true}).isVisible(),'Completed assessment provides the evaluation list action '+label);
        }
        check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'No mobile or desktop horizontal overflow '+label);
        await page.screenshot({path:path.join(out,label+'.png'),fullPage:true});
    }finally{await context.close();}
}
let browser;
(async()=>{
    browser=await chromium.launch({headless:true,executablePath:process.env.CHROMIUM_PATH||'C:/Program Files/Google/Chrome/Application/chrome.exe'});
    for(const width of [1440,390])for(const theme of ['light','dark'])for(const scenario of ['timeout-saved','queued','no-proof'])await run(browser,width,theme,scenario);
    check(results.pageErrors.length===0,'No uncaught browser exceptions');results.status='passed';console.log('Final-answer completion browser: '+results.checks.length+' checks passed.');
})().catch(error=>{results.status='failed';results.error=String(error.stack||error);console.error(error);process.exitCode=1;})
    .finally(async()=>{if(browser)await browser.close();fs.writeFileSync(path.join(out,'results.json'),JSON.stringify(results,null,2)+'\n');});
