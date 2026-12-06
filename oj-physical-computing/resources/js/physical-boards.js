(function(g){
  'use strict';
  function node(tag,text){var n=g.document.createElement(tag);if(text)n.textContent=text;return n;}
  function button(text,fn){var n=node('button',text);n.type='button';n.className='ojp-button';n.addEventListener('click',fn);return n;}
  function download(content,name){var url=URL.createObjectURL(new Blob([content],{type:'application/octet-stream'})),a=node('a');a.href=url;a.download=name;a.click();setTimeout(function(){URL.revokeObjectURL(url);},1000);}
  function mount(app,parent,starter){
    var heading=parent.querySelector('h2');if(heading)heading.textContent='Arduino Uno · C++ 편집기';var note=parent.querySelector('p');if(note)note.textContent='Uno R3용 C++ 코드를 작성하고 실행 결과에서 센서 반응을 확인하세요.';
    var tools=node('div'),label=node('label','Arduino Uno R3 · sketch.ino'),code=node('textarea');tools.className='ojphysical-toolbar';label.className='ojpc-code-label';code.className='ojpc-code';code.spellcheck=false;code.setAttribute('aria-label','Arduino C++ 코드');code.value=app.project.files['sketch.ino'];
    function changed(){app.project.files['sketch.ino']=code.value;app.dirty=true;app.backup();app.refreshWorkspaceSaveState();if(app.liveLab)app.liveLab.changed('code');}
    code.addEventListener('input',changed);code.addEventListener('keydown',function(e){if(e.key==='Tab'){e.preventDefault();code.setRangeText('  ',code.selectionStart,code.selectionEnd,'end');changed();}});
    async function compile(){var result=await app.api((app.teacher?'lab':app.practicePath(app.exercise.id,app.assignment))+'/compile',{project:await app.captureProject()});if(result.status!=='compiled')throw Error((result.diagnostics||[]).map(function(d){return d.message;}).join('\n')||'컴파일 오류');return {hex:result.js,name:app.project.name};}
    tools.append(button('스케치 다운로드',function(){download(code.value,'sketch.ino');}),button('HEX 다운로드',function(){app.action(async function(){var r=await compile();download(r.hex,'arduino-uno.hex');});}));
    var port=null,connection=button('Uno 연결',function(){if(!g.isSecureContext||!g.navigator.serial){app.message('Uno 연결은 HTTPS의 Chrome·Edge에서 사용할 수 있습니다. 스케치를 내려받아 Arduino IDE로 업로드할 수도 있습니다.',true);return;}var promise=g.navigator.serial.requestPort();app.action(async function(){port=await promise;app.message('Uno 포트를 선택했습니다. 업로드할 때 다른 프로그램의 시리얼 모니터를 닫으세요.');});});
    tools.append(connection,button('Uno USB 업로드',function(){app.action(async function(){if(!port)throw Error('먼저 Uno 연결에서 사용할 보드를 선택하세요.');var r=await compile();await g.OJUnoUpload.flash(port,r.hex);app.message('Uno 업로드와 플래시 검증을 완료했습니다.');});}));
    if(!starter&&app.workspaceView){if(!app.workspaceView.toggle){var toggle=button('실행 결과 열기',function(){app.setWorkspaceResults(app.workspaceView.panel.hidden,true);});toggle.setAttribute('data-mb-toggle-results','');toggle.setAttribute('aria-controls',app.workspaceView.panel.id);tools.append(toggle);app.workspaceView.toggle=toggle;}app.setWorkspaceResults(!app.workspaceView.panel.hidden);}
    label.append(code);parent.append(tools,label);app.driver={loaded:true,capture:async function(){return JSON.parse(JSON.stringify(app.project));},request:async function(){},compileHex:compile,dispose:function(){code.removeEventListener('input',changed);}};
    if(app.liveLab)app.liveLab.wake();
  }
  g.OJPhysicalBoards={mount:mount};
})(window);
