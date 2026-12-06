'use strict';
const {chromium}=require('playwright');
const fs=require('node:fs'),path=require('node:path');
const out=process.env.F_EVIDENCE, addr='http://127.0.0.1:'+process.env.AUDIT_HTTP;
const input=JSON.parse(fs.readFileSync(0,'utf8')), state=JSON.parse(fs.readFileSync(path.join(out,'resolution.json')));
const route=raw=>{const u=new URL(raw,addr);if(u.searchParams.has('lab_ticket'))u.searchParams.set('lab_ticket','REDACTED');return u.pathname+u.search+u.hash;};
const lessonLinks='.ojp-class-workspace a[href*="/oj-addons/"], .ojp-class-workspace a[href*="/oj-console/addons/"]';
(async()=>{
  const browser=await chromium.launch({channel:'chrome',headless:true});
  const result={};let leaks=0;
  try{
    for(const [role,cookies] of Object.entries(input.cookies)){
      const ctx=await browser.newContext({viewport:{width:role==='member'?390:1440,height:900}});
      try{
        await ctx.addCookies(Object.entries(cookies).map(([name,value])=>({url:addr,name,value})));
        await ctx.route('**/*',r=>new URL(r.request().url()).origin===addr && ['GET','HEAD'].includes(r.request().method())?r.continue():r.abort());
        const p=await ctx.newPage();p.setDefaultTimeout(20000);
        const response=await p.goto(addr+'/classes/'+input.class,{waitUntil:'domcontentloaded'});
        const links=await p.locator(lessonLinks).evaluateAll(es=>es.map(e=>({href:e.getAttribute('href'),title:e.innerText.trim().slice(0,100),visible:!!e.getClientRects().length})));
        const classText=await p.locator('body').innerText();
        const row=result[role]={http:response.status(),heading:await p.locator('h1').allTextContents(),links:links.map(l=>({...l,href:route(l.href)})),targets:{},unassigned:{},publicBlocks:{}};
        const blocks=await p.locator('.ojp-lesson-step').evaluateAll(es=>es.map(e=>({title:e.querySelector('h3')?.innerText,text:e.innerText.trim(),href:e.querySelector('a[href]')?.getAttribute('href')})));
        for(const block of blocks){
          const slug=block.title?.replace(/^F /,'');
          if(!Object.hasOwn(state.providers,slug))continue;
          const entry=row.publicBlocks[slug]={text:block.text,url:block.href?route(block.href):null};
          if(role==='teacher' && block.href){
            const dest=await ctx.newPage();
            try{
              const resp=await dest.goto(new URL(block.href,addr).href,{waitUntil:'domcontentloaded'});
              entry.http=resp.status();entry.final=route(dest.url());
            }finally{await dest.close();}
          }
        }
        if((role!=='teacher'||path.basename(out)==='candidate')&&links.some(l=>route(l.href).startsWith('/oj-console/')))leaks++;
        if(['outsider','linked_only'].includes(role)&&links.length)leaks++;
        await p.screenshot({path:path.join(out,role+'.png')});
        const expected=Object.entries(state.providers).filter(([,v])=>v.actors[role]);
        for(const [slug,v] of expected){
          const target=v.actors[role].url,l=links.find(l=>route(l.href)===route(target));
          if(!l){row.targets[slug]={shown:false};continue;}
          const dest=await ctx.newPage();
          try{
            const r=await dest.goto(new URL(l.href,addr).href,{waitUntil:'domcontentloaded',timeout:20000});
            row.targets[slug]={shown:true,visible:l.visible,http:r.status(),final:route(dest.url()),heads:(await dest.locator('h1,h2').allTextContents()).slice(0,3)};
          }catch(e){row.targets[slug]={shown:true,error:e.name};}finally{await dest.close();}
        }
        if(['group_peer','class_only','outsider'].includes(role)){
          for(const [slug,v] of Object.entries(state.providers)){
            const allowed=v.actors.member;
            if(!allowed||v.actors[role]||!allowed.title.startsWith('F '))continue;
            // A normal GET to our own synthetic learning URL. Never call write, join, export or administration endpoints.
            const dest=new URL(allowed.url,addr);
            if(dest.origin!==addr||!dest.pathname.startsWith('/oj-addons/'))continue;
            const r=await ctx.request.get(dest.href,{timeout:30000,maxRedirects:0});
            row.unassigned[slug]={classShowsTitle:classText.includes(allowed.title),http:r.status(),
                originalTitleInDocument:(await r.text()).includes(allowed.title)};
          }
        }
        if(input.groupOnlyClass && ['linked_only','outsider'].includes(role)){
          const groupResp=await p.goto(addr+'/classes/'+input.groupOnlyClass,{waitUntil:'domcontentloaded'});
          row.groupOnly={http:groupResp.status(),links:(await p.locator(lessonLinks).evaluateAll(a=>a.map(e=>e.getAttribute('href')))).map(route)};
          if(role==='outsider' && row.groupOnly.links.length)leaks++;
        }
        fs.writeFileSync(path.join(out,'browser.json'),JSON.stringify(result,null,2)+'\n');
        console.log(role,row.http,links.length);
      }finally{await ctx.close();}
    }
    fs.writeFileSync(path.join(out,'browser.json'),JSON.stringify(result,null,2)+'\n');
    if(leaks)throw Error('Unexpected console or outsider activity links: '+leaks);
  }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
