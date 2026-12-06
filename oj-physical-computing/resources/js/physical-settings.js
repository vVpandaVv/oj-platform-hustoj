(function(g){
 'use strict';
 // D-011: settings are one console page (실습 › 피지컬 컴퓨팅 › 설정). The server renders the form; this script saves and checks the runner.
 function node(tag,text,cls){var n=document.createElement(tag);if(text!==undefined)n.textContent=text;if(cls)n.className=cls;return n;}
 async function request(root,path,body){var config=JSON.parse(root.dataset.config||'{}'),controller=new AbortController(),timer=setTimeout(function(){controller.abort();},path==='admin/diagnostic'?90000:15000);try{var response=await fetch(config.restUrl+path,{method:body?'POST':'GET',credentials:'same-origin',cache:'no-store',headers:{'X-WP-Nonce':config.nonce,'Content-Type':'application/json'},body:body?JSON.stringify(body):undefined,signal:controller.signal}),data=await response.json();if(!response.ok)throw Error(data.message||'요청을 완료하지 못했습니다.');return data;}finally{clearTimeout(timer);}}
 function failure(e){return e&&e.name==='AbortError'?'서버 응답이 늦습니다. 잠시 뒤 다시 조회하세요.':e.message;}
 function toast(text,tone){if(g.OJP&&typeof g.OJP.toast==='function')g.OJP.toast(text,tone);}
 function guard(control,fn){control.addEventListener('click',async function(){if(control.disabled)return;control.disabled=true;try{await fn();}finally{control.disabled=false;}});}
 function showStatus(root,status){
  var state=root.querySelector('[data-pc-runner-state]'),message=root.querySelector('[data-pc-runner-message]'),version=root.querySelector('[data-pc-runner-version]'),database=root.querySelector('[data-pc-database]'),boards=root.querySelector('[data-pc-runner-boards]');
  if(state)state.textContent=status.ready?'연결됨':'연결 필요';if(message)message.textContent=status.message||'';if(version)version.textContent=status.runtimeVersion||'확인되지 않음';
  if(database&&status.databaseReady!==undefined)database.textContent=status.databaseReady?'준비됨':'설치 상태 확인 필요';
  if(boards){boards.replaceChildren();[['microbit','micro:bit'],['arduino-uno','Arduino Uno']].forEach(function(pair){var ready=status.ready&&(status.boards||[]).includes(pair[0]);boards.append(node('span',pair[1]+' · '+(ready?'준비됨':'확인 필요'),'ojpc-state'));});}
 }
 function mount(root){
  if(root.dataset.pcSettingsReady)return;root.dataset.pcSettingsReady='1';
  var form=root.querySelector('[data-pc-settings-form]'),error=root.querySelector('[data-pc-settings-error]'),refresh=root.querySelector('[data-pc-runner-refresh]'),diagnostic=root.querySelector('[data-pc-diagnostic]'),results=root.querySelector('[data-pc-diagnostic-results]');
  async function status(){try{showStatus(root,await request(root,'admin/runner-status'));}catch(e){if(error)error.textContent=failure(e);}}
  if(refresh)guard(refresh,status);
  if(form)form.addEventListener('submit',async function(event){
   event.preventDefault();var field=function(name){return form.querySelector('[data-pc-field="'+name+'"]');},url=field('runnerUrl'),key=field('runnerToken'),days=field('retentionDays'),remove=field('deleteOnUninstall'),submit=form.querySelector('[type=submit]');
   if(url&&!url.disabled&&!url.reportValidity()||days&&!days.reportValidity())return;
   var body={retentionDays:Number(days.value),deleteOnUninstall:remove.checked};if(url&&!url.disabled)body.runnerUrl=url.value;if(key&&!key.disabled&&key.value!=='')body.runnerToken=key.value;
   if(submit)submit.disabled=true;if(error)error.textContent='';
   try{var saved=await request(root,'admin/settings',body);if(key){key.value='';key.placeholder=saved.tokenConfigured?'저장된 인증키 유지':'인증키';}toast('설정을 저장했습니다');await status();}
   catch(e){if(error)error.textContent=failure(e);toast('저장하지 못했습니다','danger');}
   finally{if(submit)submit.disabled=false;}
  });
  if(diagnostic&&results)guard(diagnostic,async function(){
   results.replaceChildren();if(error)error.textContent='';
   try{for(var round=0;round<2;round++)for(var board of ['microbit','arduino-uno']){var result=await request(root,'admin/diagnostic',{board:board}),line=(board==='microbit'?'micro:bit':'Arduino')+' · '+(result.passed?'통과':'확인 필요')+' · '+result.durationMs+'ms';if(result.serverCpuPercent!==null)line+=' · 서버 CPU '+result.serverCpuPercent+'%';if(result.availableMemoryBytes!==null)line+=' · 가용 '+Math.round(result.availableMemoryBytes/1048576)+' MiB';results.append(node('p',line,'ojpc-state'));if(!result.passed)throw Error('실행 결과를 확인한 뒤 다시 점검하세요.');}}
   catch(e){if(error)error.textContent=failure(e);}
   results.append(node('small','최대 순차 4회 소규모 점검 · 학급 동시 부하는 설치 안내서에서 확인하세요.','ojpc-state'));
  });
  root.querySelectorAll('[data-pc-copy-source]').forEach(function(text){var copy=node('button','복사','ojp-button ojp-button--small');copy.type='button';copy.setAttribute('aria-label',(text.labels&&text.labels[0]?text.labels[0].textContent:'명령')+' 복사');copy.addEventListener('click',async function(){try{await navigator.clipboard.writeText(text.value);toast('명령을 복사했습니다');}catch{text.focus();text.select();}});text.after(copy);});
  status();
 }
 function start(){document.querySelectorAll('[data-pc-settings]').forEach(mount);}if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',start);else start();
 g.OJPhysicalSettings={mount:mount};
})(window);
