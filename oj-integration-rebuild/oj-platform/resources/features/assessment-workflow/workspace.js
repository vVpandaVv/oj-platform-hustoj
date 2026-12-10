(function () {
  'use strict';
  function activate(root, configured) {
    var initial = configured || JSON.parse(root.querySelector('[data-af-initial]').textContent);
    var state = initial.state, actor = initial.actor, step = initial.step || (state.context.student ? 'grading' : 'definition');
    var transport = root.querySelector('[data-af-transport]'), selected = new Set(), students = new Map();
    var busy = false, plan = null, failed = [], pending = null, pane = ['roster','evidence','review'].includes(initial.initialPane) ? initial.initialPane : 'review', reportReading = false, reportVersion = 'approved', batchKind = null;
    var requestLocks = 0, lockedControls = [], previousBusy = null;
    var studentReadTicket = 0, studentReads = new Set(), disposed = false;
    var draftKey = 'ojp-assessment-draft:' + actor + ':' + JSON.stringify(state.context) + ':' + state.source.sourceRevision + ':' + state.source.rubricRevision;
    var pendingKey = 'ojp-assessment-pending:' + actor + ':' + JSON.stringify(state.context), draft = {};
    var batchKey = 'ojp-assessment-batch:' + actor + ':' + state.context.source + ':' + state.context.evaluation + ':' + state.context.assignment;
    try { draft = JSON.parse(localStorage.getItem(draftKey) || '{}'); pending = JSON.parse(sessionStorage.getItem(pendingKey) || 'null'); } catch (error) {}
    try { failed = JSON.parse(sessionStorage.getItem(batchKey) || '[]'); failed.forEach(function (operation) { selected.add(Number(operation.context.student)); }); } catch (error) { failed = []; }
    function saveBatch(operations) { try { if (operations.length) { sessionStorage.setItem(batchKey, JSON.stringify(operations)); } else { sessionStorage.removeItem(batchKey); } } catch (error) {} }
    function node(tag, attrs) {
      var element = document.createElement(tag);
      if (tag === 'select') { element.className = 'ojp-select'; }
      if (tag === 'textarea') { element.className = 'ojp-textarea'; }
      Object.entries(attrs || {}).forEach(function (entry) {
        if (entry[0] === 'text') { element.textContent = entry[1]; }
        else if (entry[0] === 'class') { element.className += (element.className ? ' ' : '') + entry[1]; }
        else { element.setAttribute(entry[0], entry[1]); }
      });
      Array.prototype.slice.call(arguments, 2).flat().forEach(function (child) { if (child) { element.append(typeof child === 'string' ? document.createTextNode(child) : child); } });
      return element;
    }
    function text(tag, value, cls) { return node(tag, { text: String(value == null ? '' : value), class: cls || '' }); }
    function status(message, error) { var target = root.querySelector('[data-af-status]'); target.textContent = message; target.className = 'ojp-notice' + (error ? ' ojp-notice--danger' : ''); }
    function button(label, handler, primary) {
      var element = node('button', { type: 'button', class: 'ojp-button' + (primary ? ' ojp-button--primary' : ''), text: label });
      element.disabled = busy;
      element.addEventListener('click', function () { Promise.resolve().then(handler).catch(function (error) { status(error.message, true); }); });
      return element;
    }
    function field(label, control) { return node('label', { class: 'ojp-af__field' }, text('span', label), control); }
    function input(type, value) { var element = node('input', { type: type }); if (type !== 'checkbox') { element.className = 'ojp-input'; } element.value = value == null ? '' : value; return element; }
    function preserve() { try { localStorage.setItem(draftKey, JSON.stringify(draft)); } catch (error) { status('이 브라우저에서 초안 자동 보관을 사용할 수 없습니다. 이동 전에 서버에 저장하세요.', true); } }
    function rememberPending(command) { pending = command; try { sessionStorage.setItem(pendingKey, JSON.stringify(command)); } catch (error) {} }
    function forgetPending() { pending = null; try { sessionStorage.removeItem(pendingKey); } catch (error) {} }
    function contextFor(student, scope) {
      var context = Object.assign({}, scope || state.context, { student: Number(student) });
      if (typeof initial.contextForStudent !== 'function') { return context; }
      var resolved = initial.contextForStudent(context.student, Object.assign({}, context));
      if (!Number.isInteger(context.student) || context.student < 0 || !resolved || typeof resolved !== 'object' || Array.isArray(resolved)
        || resolved.source !== context.source || resolved.assignment !== context.assignment || resolved.student !== context.student
        || typeof resolved.evaluation !== 'string' || !resolved.evaluation.trim() || resolved.evaluation.length > 191) {
        throw new Error('선택한 학생의 평가 배포 정보를 확인하지 못했습니다. 명단을 다시 불러와 주세요.');
      }
      return Object.assign({}, context, { evaluation: resolved.evaluation });
    }
    function linkFor(student, teacher) {
      var url = new URL(teacher === false ? initial.resultUrl : initial.workbenchUrl, location.origin);
      Object.entries(contextFor(student)).forEach(function (entry) { url.searchParams.set(entry[0], entry[1]); });
      return url.pathname + url.search;
    }
    function safeSourceUrl(value) { return typeof value === 'string' && value.startsWith('/') && !value.startsWith('//') && !/[\\\x00-\x1f]/.test(value) ? value : null; }
    async function request(command) {
      if (requestLocks++ === 0) {
        previousBusy = root.getAttribute('aria-busy'); root.setAttribute('aria-busy', 'true');
        lockedControls = Array.from(root.querySelectorAll('button,input:not([type=hidden]),select,textarea')).map(function (control) {
          var saved = { control: control, disabled: control.disabled }; control.disabled = true; return saved;
        });
      }
      try {
      if (typeof initial.transport === 'function') { return await initial.transport(command); }
      var body = new URLSearchParams(new FormData(transport)); body.set('command', JSON.stringify(command));
      var response;
      try { response = await fetch(transport.getAttribute('action'), { method: 'POST', body: body, credentials: 'same-origin', headers: { Accept: 'application/json' } }); }
      catch (error) { var unavailable = new Error('서버 응답을 확인하지 못했습니다. 같은 요청으로 저장 상태를 확인하세요.'); unavailable.uncertain = true; throw unavailable; }
      var result;
      try { result = await response.json(); } catch (error) { var unknown = new Error('응답을 확인하지 못했습니다. 같은 요청으로 재시도하세요.'); unknown.uncertain = true; throw unknown; }
      if (!response.ok || !result.ok) { var rejected = new Error(result.message || '평가 요청을 처리하지 못했습니다.'); rejected.uncertain = response.status >= 500; rejected.conflict = response.status === 409; throw rejected; }
      return result.data;
      } finally {
        if (--requestLocks === 0) {
          lockedControls.forEach(function (saved) { saved.control.disabled = saved.disabled; }); lockedControls = [];
          if (previousBusy === null) { root.removeAttribute('aria-busy'); } else { root.setAttribute('aria-busy', previousBusy); }
        }
      }
    }
    function command(action, payload, view, id) {
      view = view || state;
      return { context: view.context, action: action, payload: payload || {}, expectedRevision: view.revision,
        sourceRevision: view.source.sourceRevision, rubricRevision: view.source.rubricRevision,
        commandId: id || ('aw:' + crypto.randomUUID()) };
    }
    async function execute(action, payload, savedDraft) {
      if (busy) { throw new Error('현재 작업의 저장 결과를 기다려 주세요.'); }
      if (pending) { throw new Error('결과가 불확실한 이전 요청을 먼저 확인하세요.'); }
      payload=payload||{};
      var aiTask=action==='task.review'?'assessment_task_review':action==='grade.ai'?'assessment_rubric_suggest':action==='output.generate'?'assessment_'+payload.kind:null;
      if(aiTask&&!payload.aiConsent){payload.aiConsent=await aiConsent(aiTask,[state.context]);}
      var operation = command(action, payload); rememberPending(operation); busy = true; root.setAttribute('aria-busy', 'true');
      status('서버에서 처리하고 있습니다.');
      try {
        state = await request(operation); forgetPending(); plan = null;
        if (savedDraft) { delete draft[savedDraft]; preserve(); }
        status('서버에 저장했습니다. 승인과 학생 공개 상태를 확인하세요.');
      } catch (error) { if (!error.uncertain) { forgetPending(); } throw error; }
      finally { busy = false; root.removeAttribute('aria-busy'); render(); }
    }
    async function retryPending() {
      if (!pending || busy) { return; } busy = true;
      try { state = await request(pending); forgetPending(); plan = null; status('같은 요청 ID로 저장 결과를 확인했습니다.'); }
      catch (error) { if (!error.uncertain) { forgetPending(); } status(error.message, true); }
      finally { busy = false; render(); }
    }
    function addStudents(metadata) {
      (metadata.students || []).forEach(function (student) {
        var id = Number(student.id == null ? student.studentId : student.id);
        if (Number.isSafeInteger(id) && id > 0) { students.set(id, String(student.name || student.label || ('학생 #' + id))); }
      });
      if (state.context.student > 0 && !students.has(state.context.student)) { students.set(state.context.student, metadata.studentName || ('학생 #' + state.context.student)); }
    }
    async function moreStudents(all) {
      var cursor = state.source.metadata.nextRosterCursor, seen = new Set();
      while (cursor) {
        if (seen.has(cursor)) { throw new Error('학생 명단의 다음 페이지가 진행되지 않습니다.'); }
        seen.add(cursor);
        var next = await request({ action: 'read', context: state.context, rosterCursor: cursor, rosterRevision: state.source.metadata.rosterRevision || null });
        addStudents(next.source.metadata || {}); cursor = next.source.metadata.nextRosterCursor;
        state.source.metadata.nextRosterCursor = cursor;
        if (!all) { break; }
      }
      renderRoster();
    }
    function renderRoster() {
      var target = root.querySelector('[data-af-roster]');
      target.replaceChildren(node('header',{class:'ojp-af__roster-heading'},text('h2', '학생 명단'),text('span',students.size+'명','ojp-badge')));
      var all = input('checkbox'); all.checked = students.size > 0 && selected.size === students.size;
      all.addEventListener('change', function () { students.forEach(function (_, id) { if (all.checked) { selected.add(id); } else { selected.delete(id); } }); plan = null; renderRoster(); renderBatch(); });
      target.append(field('표시된 학생 선택', all));
      var list = node('ul', {class:'ojp-af__students'}); target.append(list);
      students.forEach(function (name, id) {
        var check = input('checkbox'); check.checked = selected.has(id); check.setAttribute('aria-label', name + ' 일괄 대상');
        check.addEventListener('change', function () { if (check.checked) { selected.add(id); } else { selected.delete(id); } plan = null; renderBatch(); });
        var link = node('a', { href: linkFor(id), text: name }); if (id === state.context.student) { link.setAttribute('aria-current', 'page'); }
        link.addEventListener('click', function (event) { preserve(); if (typeof initial.transport === 'function') { event.preventDefault(); switchStudent(id).catch(function(error){ status(error.message,true); }); } }); list.append(node('li', { class: 'ojp-af__student' }, check, link));
      });
      if (state.source.metadata.nextRosterCursor) {
        target.append(button('명단 더 보기', function () { return moreStudents(false); }), button('전체 명단 불러와 선택', async function () { await moreStudents(true); students.forEach(function (_, id) { selected.add(id); }); renderRoster(); renderBatch(); }));
      }
      if (!students.size) { target.append(text('p', '평가 대상 학생이 없습니다. 원래 도구에서 배포 대상과 명단을 확인하세요.')); }
    }
    function renderEvidence() {
      var target = root.querySelector('[data-af-evidence]'); target.replaceChildren(text('h2', students.get(state.context.student) || '과제와 평가 근거'));
      if (state.source.summaryMetrics && state.source.summaryMetrics.length) {
        var metrics=node('dl',{class:'ojp-measurement-summary','aria-label':'활동 측정값'});
        state.source.summaryMetrics.forEach(function(metric){
          var value=metric.value===null?'미측정':Number(metric.value).toLocaleString('ko-KR',{minimumFractionDigits:metric.precision,maximumFractionDigits:metric.precision})+' '+metric.unit;
          var detail=metric.state==='provisional'?'잠정 측정':metric.state==='unmeasured'?'완료된 측정값 없음':'저장된 측정값';
          if(metric.attempt!==null){detail+=' · '+metric.attempt+'회';}if(metric.version!==null){detail+=' · '+metric.version;}
          metrics.append(node('div',{'data-measurement-key':metric.key},text('dt',metric.label),node('dd',{},text('strong',value),text('small',detail))));
        });
        target.append(metrics);
      }
      var sourceUrl = safeSourceUrl(state.source.metadata.sourceUrl);
      if (sourceUrl) { target.append(node('a', { href: sourceUrl, class: 'ojp-button', text: '원래 도구에서 근거 확인' })); }
      Object.entries(state.source.evidence || {}).forEach(function (entry) {
        var section=node('section',{class:'ojp-af__evidence-item'});section.append(text('h3',evidenceLabel(entry[0])));
        evidenceValue(section,entry[1],entry[0],0);target.append(section);
      });
      target.append(text('p', '제출·관측 원본 판: ' + state.source.sourceRevision, 'ojp-help'), text('p', '루브릭 판: ' + state.source.rubricRevision, 'ojp-help'));
    }
    function evidenceLabel(key) {
      return ({assignment:'과제',attempts:'응시 기록',interpretation:'측정 기준 안내',samples:'타이핑 과제',sampleIndex:'과제 위치',
        language:'언어',durationSeconds:'검정 시간 (초)',minAccuracy:'최소 정확도 (%)',lineEnding:'줄바꿈 규칙',version:'측정 규칙',
        rubric:'평가 기준',title:'제목',content:'내용',state:'입력 기록',input:'학생 입력 내용',metrics:'수행 측정값',
        effectiveCpm:'타수 (유효 CPM)',inputAccuracy:'입력 정확도 (%)',validCharacters:'유효 글자 수',mistakes:'오타 수',
        attempted:'입력 글자 수',verificationIssue:'입력 이력 확인',qualified:'정확도 기준 충족',attempt:'응시 회차',
        status:'응시 상태',checkpoint:'입력 기록',journal:'입력 이력',source:'코드',code:'코드',answer:'학생 답안',
        completedAt:'완료 시각',completed:'완료 기록',completedCode:'완성 코드',completedCharacters:'완료 글자 수'})[key] || key;
    }
    function evidenceText(value,key) {
      if(key==='verificationIssue'&&value===null){return '문제 없음';}
      if(value===null||value===undefined){return '기록 없음';}
      if(typeof value==='boolean'){return value?'예':'아니요';}
      if(key==='status'){return ({finished:'완료',running:'진행 중',abandoned:'중단',expired:'종료'})[value]||String(value);}
      return String(value);
    }
    function evidenceValue(target,value,key,depth) {
      if(depth>20){target.append(text('p','원래 도구에서 상세 기록을 확인하세요.'));return;}
      if(value===null||typeof value!=='object'){
        target.append(text(['input','source','code','answer','content','completedCode'].includes(key)||String(value).includes('\n')?'pre':'p',evidenceText(value,key)));return;
      }
      if(Array.isArray(value)){
        if(!value.length){target.append(text('p','기록이 없습니다.','ojp-help'));return;}
        value.forEach(function(item,index){
          if(key==='attempts'&&item&&typeof item==='object'){
            var record=node('details',{class:'ojp-af__record'}),attempt=item.attempt||index+1;
            record.append(text('summary',attempt+'회 · '+evidenceText(item.status,'status')+(item.version?' · '+item.version:'')));
            var rendered=false;record.addEventListener('toggle',function(){if(record.open&&!rendered){rendered=true;evidenceValue(record,item,'attempt',depth+1);}});
            var representative=(state.source.summaryMetrics||[]).find(function(metric){return metric.attempt!==null;});
            if(representative&&representative.attempt===attempt){record.open=true;}
            target.append(record);
          }else{var section=node('section',{class:'ojp-af__evidence-record'});if(value.length>1){section.append(text('h4',evidenceLabel(key)+' '+(index+1)));}evidenceValue(section,item,key,depth+1);target.append(section);}
        });return;
      }
      var facts=node('dl',{class:'ojp-definition-list'}),nested=[];
      Object.entries(value).forEach(function(entry){
        if(entry[1]!==null&&typeof entry[1]==='object'||['input','source','code','answer','content','completedCode'].includes(entry[0])){nested.push(entry);}
        else {facts.append(text('dt',evidenceLabel(entry[0])),text('dd',evidenceText(entry[1],entry[0])));}
      });
      if(facts.children.length){target.append(facts);}
      nested.forEach(function(entry){
        var section=node('section',{class:'ojp-af__evidence-record'});section.append(text('h4',evidenceLabel(entry[0])));
        if(entry[0]==='journal'&&Array.isArray(entry[1])&&entry[1].length){
          section.append(button('입력 이력 '+entry[1].length+'건 보기',function(){
            var dialog=node('dialog',{class:'ojp-dialog','aria-label':'입력 이력 원문'}),close=button('닫기',function(){dialog.close();});
            dialog.append(node('header',{class:'ojp-dialog__header'},text('h2','입력 이력 원문'),close),node('div',{class:'ojp-dialog__body'},text('pre',JSON.stringify(entry[1],null,2))));
            dialog.addEventListener('close',function(){dialog.remove();});document.body.append(dialog);dialog.showModal();
          }));
        }else{evidenceValue(section,entry[1],entry[0],depth+1);}target.append(section);
      });
    }
    function gradeDraft() { return draft.grade || state.gradeDraft && { items: state.gradeDraft.items, mode: 'teacher' } || { items: {}, mode: 'teacher' }; }
    function renderGrading(target) {
      var native = state.source.gradingMode === 'native', grade = state.confirmedGrade && state.confirmedGrade.grade;
      target.append(text('h2', '루브릭 채점'), text('p', grade ? '확정 ' + grade.total + ' / ' + grade.maximum : '아직 확정하지 않았습니다.', 'ojp-af__score'));
      if (native) {
        target.append(text('p', '이 도구의 채점 화면에서 확정한 결과를 사용합니다. 문서 생성·승인·공개는 이 평가에서 이어집니다.'));
        var original = safeSourceUrl(state.source.metadata.sourceUrl);
        if (original) { target.append(node('a', { href: original, class: 'ojp-button ojp-button--primary', text: '원래 루브릭으로 채점' })); }
        return;
      }
      var current = gradeDraft(), criteria = state.source.rubric.criteria || [];
      if (!criteria.length) { target.append(text('p', '과제·기준에서 루브릭을 먼저 작성하세요. 관측값이나 완료율을 임의로 점수로 환산하지 않습니다.')); return; }
      criteria.forEach(function (criterion) {
        var fixed = state.source.fixedScores && state.source.fixedScores[criterion.id], item = current.items[criterion.id] || {};
        var group = node('fieldset', { class: 'ojp-af__criterion' }, text('legend', criterion.title + ' · ' + criterion.maximum + '점'));
        var control;
        if (criterion.rule === 'range') { control = input('number', fixed ? fixed.score : item.score); control.min = '0'; control.max = criterion.maximum; control.step = criterion.step; }
        else {
          // Every level is listed with its criterion so the teacher compares them without opening a menu.
          // Choosing the selected level again returns the item to 미채점.
          control = node('div', { class: 'ojp-af__levels', role: 'radiogroup', 'aria-label': criterion.title + ' 수행 등급' });
          control.value = item.level || '';
          if (fixed) { var match = criterion.levels.find(function (level) { return level.score === fixed.score; }); control.value = match ? match.id : ''; }
          (criterion.levels || []).forEach(function (level) {
            var choice = node('button', { type: 'button', class: 'ojp-af__level', role: 'radio', 'data-af-level': level.id },
              text('strong', level.score + '점' + (level.label ? ' · ' + level.label : ''), 'ojp-af__level-score'),
              level.description ? text('span', level.description, 'ojp-af__level-text') : null);
            choice.addEventListener('click', function () {
              if (control.disabled) { return; }
              control.value = control.value === level.id ? '' : level.id; paintLevels(); changed();
            });
            choice.addEventListener('keydown', function (event) {
              var step = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 }[event.key];
              if (!step) { return; }
              event.preventDefault();
              var all = Array.prototype.slice.call(control.children), next = all[(all.indexOf(choice) + step + all.length) % all.length];
              next.focus({ preventScroll: true });
            });
            control.append(choice);
          });
        }
        function paintLevels() {
          if (criterion.rule === 'range') { return; }
          var choices = Array.prototype.slice.call(control.children);
          choices.forEach(function (choice, index) {
            var on = choice.dataset.afLevel === control.value;
            choice.setAttribute('aria-checked', String(on)); choice.disabled = busy || control.disabled === true;
            choice.tabIndex = on || (control.value === '' && index === 0) ? 0 : -1;
          });
          levelState.textContent = control.value === '' ? '미채점 · 등급을 고르세요. 고른 등급을 다시 누르면 미채점으로 돌아갑니다.' : '';
          levelState.hidden = levelState.textContent === '';
        }
        var levelState = text('p', '', 'ojp-help');
        var evidence = node('textarea', { rows: '3' }); evidence.value = fixed ? fixed.evidence : (item.evidence || '');
        if (fixed) { control.disabled = true; evidence.readOnly = true; group.append(text('p', '엔진 측정값 · 원본 규칙에 따라 고정', 'ojp-help')); }
        paintLevels();
        function changed() {
          var value = criterion.rule === 'range' ? { score: control.value === '' ? null : Number(control.value) } : { level: control.value };
          value.evidence = evidence.value; current.items[criterion.id] = control.value === '' ? {} : value; current.mode = 'teacher'; draft.grade = current; preserve();
        }
        control.addEventListener('change', changed); evidence.addEventListener('input', changed);
        group.append(criterion.rule === 'range' ? field('허용 범위 점수', control) : node('div', { class: 'ojp-af__field' }, text('span', '수행 등급'), control, levelState),
          field('채점 근거' + (criterion.evidenceRequired ? ' (필수)' : ''), evidence)); target.append(group);
      });
      var reason = node('textarea', { class: 'ojp-af__reason', rows: '2' }); reason.value = draft.gradeReason || '';
      reason.addEventListener('input', function () { draft.gradeReason = reason.value; preserve(); }); target.append(field('확정 점수 변경 사유', reason));
      target.append(node('div', { class: 'ojp-af__actions' }, button('교사 초안 저장', saveGrade, true), button('점수 확정', function () { return execute('grade.confirm', { reason: reason.value }); }), button('AI 채점 제안', function () { return execute('grade.ai'); })));
      var proposal = state.gradeProposal && state.gradeProposal.result && (state.gradeProposal.result.output || state.gradeProposal.result);
      if (proposal) {
        target.append(text('h3', 'AI 제안 · 검토 전'), text('pre', JSON.stringify(proposal, null, 2)));
        if (proposal.criteria && proposal.criteria.length) { target.append(button('제안을 교사 초안에 적용', function () {
          var items = {}; proposal.criteria.forEach(function (suggestion) {
            var definition = criteria.find(function (criterion) { return criterion.id === suggestion.id; });
            if (!definition || state.source.fixedScores && state.source.fixedScores[suggestion.id]) { return; }
            var item = { score: suggestion.score, evidence: suggestion.reason + '\n' + suggestion.evidence };
            if (definition.rule !== 'range') { var level = definition.levels.find(function (option) { return option.score === suggestion.score; }); if (!level) { return; } item.level = level.id; }
            items[suggestion.id] = item;
          }); draft.grade = { items: items, mode: 'ai-adopted' }; preserve(); renderReview(); status('AI 제안을 초안에 적용했습니다. 근거를 검토한 뒤 저장·확정하세요.');
        })); }
      }
    }
    function saveGrade() { var grade = gradeDraft(); return execute('grade.save', { items: grade.items, mode: grade.mode, reason: draft.gradeReason || '' }, 'grade'); }
    function validOutput(kind) {
      var approved = state.outputs && state.outputs[kind] && state.outputs[kind].approved;
      return !!(approved && state.confirmedGrade && approved.gradeRevision === state.confirmedGrade.revision && approved.basis.sourceRevision === state.source.sourceRevision && approved.basis.rubricRevision === state.source.rubricRevision);
    }
    async function switchStudent(id) {
      if (disposed) { return false; }
      if (busy || pending) { throw new Error('현재 학생의 저장 결과를 먼저 확인하세요.'); }
      preserve();
      if (typeof initial.transport !== 'function') { location.assign(linkFor(id)); return; }
      var selection = ++studentReadTicket;
      var reading = request({ action: 'read', context: contextFor(id) });
      studentReads.add(reading);
      try {
        var next = await reading;
        if (selection !== studentReadTicket || disposed) { return false; }
        // Keep the old controls locked until earlier student reads have settled.
        await Promise.allSettled(Array.from(studentReads));
        if (selection !== studentReadTicket || disposed) { return false; }
        state = next;
        draftKey = 'ojp-assessment-draft:' + actor + ':' + JSON.stringify(state.context) + ':' + state.source.sourceRevision + ':' + state.source.rubricRevision;
        pendingKey = 'ojp-assessment-pending:' + actor + ':' + JSON.stringify(state.context);
        draft = {}; pending = null; plan = null; reportVersion = 'approved';
        try { draft = JSON.parse(localStorage.getItem(draftKey) || '{}'); pending = JSON.parse(sessionStorage.getItem(pendingKey) || 'null'); } catch (error) {}
        render();
        if (typeof initial.onStudentChange === 'function') { initial.onStudentChange(Number(id),state); }
        root.dispatchEvent(new CustomEvent('ojp:assessment-student-change',{bubbles:true,detail:{student:Number(id),context:state.context}}));
        return true;
      } catch (error) {
        if (selection !== studentReadTicket || disposed) { return false; }
        throw error;
      } finally { studentReads.delete(reading); }
    }
    function allowedKinds() { return state.source.metadata.allowedOutputKinds || ['feedback','note','report']; }
    async function aiConsent(task, contexts) {
      var preview=await request({action:'ai.routing',context:contexts[0],task:task});
      var keys=['task_key','provider_key','model_key','profile_fingerprint','profile_key','routing_revision','role'];
      function destination(value){var out={};keys.forEach(function(key){out[key]=value[key];});return out;}
      var destinations=[destination(preview)];if(preview.fallback_destination){destinations.push(destination(preview.fallback_destination));}
      var labels={assessment_task_review:'과제 검토',assessment_rubric_suggest:'루브릭 채점 제안',assessment_feedback:'피드백 초안',assessment_note:'특기사항 초안',assessment_report:'보고서 초안'};
      var people=contexts.filter(function(context){return context.student>0;}).length;
      var message=(labels[task]||task)+' 생성을 위해 '+(people?'선택한 학생 '+people+'명의 제출·평가 근거와 루브릭':'과제 원문과 루브릭')+'을 전송합니다.\n'+destinations.map(function(route){return(route.role==='fallback'?'대체 연결: ':'주 연결: ')+route.provider_key+' / '+route.model_key+' / '+route.profile_key;}).join('\n')+'\n계정·이름·명단은 전송하지 않습니다. AI 결과는 교사 승인 전 초안입니다.';
      if(!window.OJP||typeof window.OJP.confirm!=='function'){throw new Error('AI 전송 확인 화면을 불러오지 못했습니다. 다시 열어 주세요.');}
      var accepted=await window.OJP.confirm({title:'AI 전송 범위 확인',message:message,confirmLabel:'동의하고 초안 생성'});
      if(!accepted){throw new Error('AI 전송을 취소했습니다. 기존 초안은 유지됩니다.');}
      var consent={approved:true,destinations:destinations,contexts:contexts.map(function(context){return Object.assign({},context);})};
      if(typeof initial.onAiConsent==='function'&&await initial.onAiConsent(consent)!==true){throw new Error('원본의 AI 전송 동의 저장을 확인하세요.');}
      return consent;
    }
    function submissionText(snapshot) { return snapshot && snapshot.payload ? JSON.stringify(snapshot.payload,null,2) : ''; }
    function reportDocuments() { var output=state.outputs && state.outputs.report || {};return {draft:output.draft,approved:output.approved,published:state.publication && state.publication.report}; }
    async function pdfExport(doc, version) {
      if (!doc) { throw new Error('선택한 보고서가 없습니다.'); }
      var result=await exportReport({transport:request,context:state.context,version:version,reportRevision:doc.revision,assets:initial.assets});
      status('선택한 보고서 PDF를 다운로드했습니다. '+result.pageCount+'페이지');
    }
    function renderReport(target) {
      var docs=reportDocuments(),labels={draft:'초안',approved:'승인본',published:'공개본'};
      if (!docs[reportVersion]) { reportVersion=docs.approved?'approved':docs.draft?'draft':'published'; }
      var doc=docs[reportVersion],select=node('select',{'aria-label':'확인할 보고서 버전'});
      Object.entries(labels).forEach(function(entry){var option=node('option',{value:entry[0],text:entry[1]+(docs[entry[0]]?'':' · 없음')});option.disabled=!docs[entry[0]];select.append(option);});select.value=reportVersion;
      select.addEventListener('change',function(){reportVersion=select.value;renderReview();});
      target.append(text('h2',(students.get(state.context.student)||'학생')+' 보고서'),field('확인할 보고서',select),button('문서 작성·승인으로',function(){reportReading=false;renderReview();}));
      if (!doc) { target.append(text('p','아직 생성된 보고서가 없습니다.'));return; }
      var pdfButton=button('PDF 다운로드',function(){return pdfExport(doc,reportVersion);});pdfButton.disabled=busy||doc.attachmentRestricted===true;target.append(pdfButton,text('p',labels[reportVersion]+' · 문서 '+doc.revision+'판'));if(doc.attachmentRestricted){target.append(text('p','이 보고서의 학생 제출물과 PDF에는 원문 열람 권한이 필요합니다.','ojp-help'));}
      var article=node('article',{class:'ojp-af__report-sheet','aria-label':'학생별 보고서'},text('div',doc.body,'ojp-af__report-text'));
      if (doc.includeSubmission && doc.submissionSnapshot) { article.append(text('h3','학생 제출물'),text('pre',submissionText(doc.submissionSnapshot),'ojp-af__submission')); }
      target.append(article);
    }
    function renderOutput(target, kind) {
      if (kind === 'report' && reportReading) { renderReport(target); return; }
      var labels = { feedback: '피드백', note: '특기사항', report: '보고서' }, output = state.outputs && state.outputs[kind] || {};
      if (kind === 'report') { target.append(button('학생별 보고서 보기',function(){reportReading=true;renderReview();})); }
      target.append(text('h2', labels[kind]), text('p', validOutput(kind) ? '현재 근거의 승인판이 있습니다.' : '검토 전 · 생성과 승인은 별도입니다.'));
      var baseDocument=output.draft || output.approved || {};
      var documentDraft = draft[kind] || { body: baseDocument.body || '', reason: '', includes: Object.keys(baseDocument.includes || {}), includeSubmission: baseDocument.includeSubmission === true };
      var body = node('textarea', { rows: '14', class: 'ojp-af__document', 'aria-label': labels[kind] + ' 초안' }); body.value = documentDraft.body;
      body.addEventListener('input', function () { documentDraft.body = body.value; draft[kind] = documentDraft; preserve(); }); target.append(field(labels[kind] + ' 초안', body));
      var reason = node('textarea', { class: 'ojp-af__reason', rows: '2' }); reason.value = documentDraft.reason || '';
      reason.addEventListener('input', function () { documentDraft.reason = reason.value; draft[kind] = documentDraft; preserve(); }); target.append(field('다시 생성하거나 수정하는 사유', reason));
      var replace = input('checkbox'); target.append(field('AI 재생성 시 현재 서버 초안을 교체', replace));
      if (kind === 'report') {
        var includeWork=input('checkbox');includeWork.checked=documentDraft.includeSubmission===true;includeWork.disabled=!state.source.hasSubmission&&!includeWork.checked;includeWork.addEventListener('change',function(){documentDraft.includeSubmission=includeWork.checked;includeWork.disabled=!state.source.hasSubmission&&!includeWork.checked;draft[kind]=documentDraft;preserve();plan=null;renderBatch();});target.append(field('학생 제출물 함께 표시',includeWork));if(!state.source.hasSubmission){target.append(text('p',state.source.metadata.canReadSubmission===false?'원문 열람 권한이 없어 새 제출물을 첨부할 수 없습니다.':'이 활동에는 보고서에 포함할 학생 제출물이 없습니다.','ojp-help'));}
        target.append(text('h3', '보고서에 포함할 승인 자료'));
        target.append(text('p', '확정 점수를 근거로 사용합니다. 피드백과 특기사항은 각각 선택할 수 있습니다.'));
        ['feedback', 'note'].forEach(function (name) {
          var box = input('checkbox'); box.checked = documentDraft.includes.includes(name);
          box.addEventListener('change', function () { documentDraft.includes = documentDraft.includes.filter(function (field) { return field !== name; }); if (box.checked) { documentDraft.includes.push(name); } draft[kind] = documentDraft; preserve(); plan = null; renderBatch(); });
          target.append(field({ score: '점수', feedback: '승인 피드백', note: '승인 특기사항' }[name], box));
        });
      }
      target.append(node('div', { class: 'ojp-af__actions' }, button('초안 저장', function () { return execute('output.save', { kind: kind, body: body.value, reason: reason.value, include: documentDraft.includes.filter(function (name) { return name !== 'score'; }), includeSubmission: documentDraft.includeSubmission === true }, kind); }, true),
        button(labels[kind] + ' AI 초안 생성', function () { return execute('output.generate', { kind: kind, replaceDraft: replace.checked, reason: reason.value, include: documentDraft.includes.filter(function (name) { return name !== 'score'; }), includeSubmission: documentDraft.includeSubmission === true }, kind); }),
        button('이 초안 승인', function () { if (draft[kind]) { throw new Error('화면에서 수정한 초안을 먼저 저장하세요.'); } return execute('output.approve', { kind: kind, outputRevision: output.draft && output.draft.revision }); })));
      if (output.approved) { target.append(text('h3', '현재 승인판'), text('p', output.approved.body), text('small', '승인 ' + output.approved.approvedAt)); }
    }
    function renderPublication(target) {
      target.append(text('h2', '학생 공개'), text('p', '선택한 승인판만 학생에게 공개합니다. 새 초안은 이전 공개판을 바꾸지 않습니다.'));
      var fields = new Set(state.publication && state.publication.fields || ['score']);
      ['score', 'rubric', 'feedback', 'note', 'report'].forEach(function (name) {
        var box = input('checkbox'); box.checked = fields.has(name);
        box.addEventListener('change', function () { if (box.checked) { fields.add(name); } else { fields.delete(name); } });
        target.append(field({ score: '확정 점수', rubric: '루브릭과 채점 근거', feedback: '승인 피드백', note: '승인 특기사항', report: '승인 보고서' }[name], box));
      });
      target.append(node('div', { class: 'ojp-af__actions' }, button('선택한 승인판 공개', function () { return execute('publication.save', { fields: Array.from(fields) }); }, true),
        button('공개 회수', function () { return execute('publication.save', { revoke: true, reason: '교사 공개 회수' }); })));
      target.append(text('p', state.publication ? '현재 공개일 ' + state.publication.at : '학생에게 공개한 결과가 없습니다.'));
    }
    function renderDefinition(target) {
      target.append(text('h2', '과제·평가 기준'));
      if (state.context.student !== 0) { target.append(typeof initial.transport==='function'?button('평가 공통 기준 열기',function(){return switchStudent(0);}):node('a', { href: linkFor(0), class: 'ojp-button', text: '평가 공통 기준 열기' })); return; }
      var native = state.source.gradingMode === 'native';
      var definition = draft.definition && typeof draft.definition === 'object' ? draft.definition : JSON.parse(JSON.stringify(state.source.rubric));
      if (!Array.isArray(definition.criteria)) { definition = { version: '1', criteria: [] }; }
      function keepDefinition() { delete definition.maximum; draft.definition = definition; preserve(); }
      target.append(text('p', native ? '배포한 기준은 원래 도구에서 관리합니다. 여기서는 과제와 기준의 AI 검토를 이어갑니다.' : '항목별 만점과 수행 등급을 작성하세요. 연속 점수는 허용 간격을 명시합니다.'));
      definition.criteria.forEach(function (criterion, index) {
        var locked = native || state.source.rubricLocked === true || (state.source.protectedCriteria || []).includes(criterion.id);
        var group = node('fieldset', { class: 'ojp-af__criterion' }, text('legend', '평가 항목 ' + (index + 1)));
        var title = input('text', criterion.title), maximum = input('number', criterion.maximum), rule = node('select');
        maximum.min = '0.0001'; maximum.step = '0.0001';
        [['fixed', '수행 등급별 고정 점수'], ['range', '허용 범위와 간격']].forEach(function (item) { rule.append(node('option', { value: item[0], text: item[1] })); }); rule.value = criterion.rule || 'fixed';
        [title, maximum, rule].forEach(function (control) { control.disabled = locked; });
        title.addEventListener('input', function () { criterion.title = title.value; keepDefinition(); });
        maximum.addEventListener('input', function () { criterion.maximum = Number(maximum.value); keepDefinition(); });
        rule.addEventListener('change', function () { criterion.rule = rule.value; criterion.levels = rule.value === 'fixed' ? [{ id: 'level1', label: '미도달', score: 0, description: '' }] : []; criterion.step = rule.value === 'range' ? 1 : 0.0001; keepDefinition(); renderReview(); });
        group.append(field('항목 이름', title), field('항목 만점', maximum), field('점수 부여 방식', rule));
        if (criterion.rule === 'range') {
          var interval = input('number', criterion.step || 1); interval.min = '0.0001'; interval.step = '0.0001'; interval.disabled = locked;
          interval.addEventListener('input', function () { criterion.step = Number(interval.value); keepDefinition(); }); group.append(field('허용 점수 간격', interval));
        } else {
          (criterion.levels || []).forEach(function (level) {
            var name = input('text', level.label), score = input('number', level.score), description = node('textarea', { rows: '2', class: 'ojp-af__reason' });
            description.value = level.description || ''; score.min = '0'; score.step = '0.0001';
            [name, score, description].forEach(function (control) { control.disabled = locked; });
            name.addEventListener('input', function () { level.label = name.value; keepDefinition(); });
            score.addEventListener('input', function () { level.score = Number(score.value); keepDefinition(); });
            description.addEventListener('input', function () { level.description = description.value; keepDefinition(); });
            group.append(field('수행 등급', name), field('이 등급의 점수', score), field('수행 수준 설명', description));
            if (!locked) { group.append(button('이 등급 삭제', function () { criterion.levels = criterion.levels.filter(function (item) { return item.id !== level.id; }); keepDefinition(); renderReview(); })); }
          });
          if (!locked) { group.append(button('수행 등급 추가', function () { criterion.levels.push({ id: 'level-' + crypto.randomUUID(), label: '', score: 0, description: '' }); keepDefinition(); renderReview(); })); }
        }
        ['required', 'evidenceRequired'].forEach(function (key) {
          var box = input('checkbox'); box.checked = criterion[key] !== false; box.disabled = locked;
          box.addEventListener('change', function () { criterion[key] = box.checked; keepDefinition(); }); group.append(field(key === 'required' ? '필수 채점 항목' : '채점 근거 필수', box));
        });
        if (!locked) { group.append(button('평가 항목 삭제', function () { definition.criteria.splice(index, 1); keepDefinition(); renderReview(); })); }
        else if (!native) { group.append(text('p', '원본 측정 기준 · 수정과 삭제가 제한됩니다.', 'ojp-help')); }
        target.append(group);
      });
      if (!native && state.source.rubricLocked !== true) { target.append(button('평가 항목 추가', function () { definition.criteria.push({ id: 'criterion-' + crypto.randomUUID(), title: '', maximum: 10, rule: 'fixed', required: true, evidenceRequired: true, levels: [{ id: 'zero', label: '미도달', score: 0, description: '' }, { id: 'met', label: '도달', score: 10, description: '' }] }); keepDefinition(); renderReview(); })); }
      var actions = node('div', { class: 'ojp-af__actions' });
      if (!native && state.source.rubricLocked !== true) { actions.append(button('공통 루브릭 저장', function () { return execute('rubric.save', { rubric: definition }, 'definition'); }, true)); }
      actions.append(button('과제 AI 검토', function () { return execute('task.review'); }), button('교사 검토 완료', function () { return execute('task.confirm', { note: '교사가 과제와 루브릭을 검토했습니다.' }); })); target.append(actions);
      if (state.taskReview) { target.append(text('h3', state.taskReview.confirmed ? '교사 검토 완료' : 'AI 검토 초안'), text('pre', JSON.stringify(state.taskReview.proposal && (state.taskReview.proposal.output || state.taskReview.proposal) || {}, null, 2))); }
    }
    function renderReview() {
      root.querySelector('[data-af-save-next]').hidden = !['grading','feedback','note','report'].includes(step);
      var target = root.querySelector('[data-af-review]'); target.replaceChildren(); target.classList.toggle('ojp-af__definition', step === 'definition');
      root.querySelectorAll('[data-af-step]').forEach(function (tab) { if (tab.dataset.afStep === step) { tab.setAttribute('aria-current', 'step'); } else { tab.removeAttribute('aria-current'); } });
      if (pending) { target.append(text('p', '저장 결과가 불확실한 요청이 남아 있습니다. 초안과 요청 ID를 보존했습니다.'), button('같은 요청으로 저장 결과 확인', retryPending, true)); }
      if (state.stale) { target.append(text('p', '원본 또는 루브릭이 변경되었습니다. 이전 승인·공개판을 보존하고 현재 근거를 다시 검토하세요.', 'ojp-af__status-failed')); }
      if (step === 'grading') { renderGrading(target); }
      else if (step === 'definition') { target.classList.add('ojp-af__definition'); renderDefinition(target); }
      else if (step === 'publication') { renderPublication(target); }
      else { renderOutput(target, step); }
    }
    function renderBatch() {
      var target = root.querySelector('[data-af-batch]'); target.replaceChildren();
      var kinds = allowedKinds(), labels = { feedback: '피드백', note: '특기사항', report: '보고서' };
      if (!kinds.length) { return; }
      target.append(text('h2', '선택 학생 일괄 작업 · ' + selected.size + '명'));
      var kind = node('select', { 'aria-label': '일괄 문서 종류' });
      kinds.forEach(function (name) { kind.append(node('option', { value: name, text: labels[name] })); });
      kind.value = plan ? plan.kind : kinds.includes(batchKind) ? batchKind : kinds.includes(step) ? step : kinds[0];
      kind.disabled = busy;
      kind.addEventListener('change', function () { batchKind = kind.value; plan = null; renderBatch(); target.querySelector('[aria-label="일괄 문서 종류"]').focus({preventScroll:true}); });
      async function prepare(action) {
        if (busy || !selected.size) { return; }
        if (pending) { throw new Error('결과가 불확실한 이전 요청을 먼저 확인하세요.'); }
        var selectedKind = kind.value, ids = Array.from(selected), scope = Object.assign({}, state.context);
        var reportDraft=draft.report || state.outputs && state.outputs.report && (state.outputs.report.draft || state.outputs.report.approved) || {};
        var includes=(Array.isArray(reportDraft.includes)?reportDraft.includes:Object.keys(reportDraft.includes||{})).filter(function(name){return name!=='score';});
        var includeSubmission=reportDraft.includeSubmission===true;
        var prepared = { kind: selectedKind, action: action, commands: [], summary: [], id: 'batch:' + crypto.randomUUID() };
        plan = prepared; busy = true; kind.disabled = generate.disabled = approve.disabled = true;
        var summary = [];
        try {
        for (var id of ids) {
          var view = await request({ action: 'read', context: contextFor(id,scope) });
          if (plan !== prepared) { throw new Error('평가 대상이나 자료가 변경되었습니다. 일괄 대상을 다시 확인하세요.'); }
          var output = view.outputs && view.outputs[selectedKind];
          var payload = { kind: selectedKind, include:selectedKind==='report'?includes.slice():[], includeSubmission:selectedKind==='report' && includeSubmission };
          if (action === 'output.approve') { payload.outputRevision = output && output.draft && output.draft.revision; }
          prepared.commands.push(command(action, payload, view, prepared.id + ':' + id));
          summary.push((students.get(id) || '#' + id) + ' · ' + (view.confirmedGrade ? '점수 확정' : '점수 미확정') + ' · ' + (output && output.draft ? '초안 ' + output.draft.revision + '판' : '초안 없음'));
        }
        prepared.summary = summary;
        } catch (error) {
          batchKind = selectedKind; if(plan === prepared){plan = null;}
          throw error;
        } finally {
          busy = false; renderBatch();
          target.querySelector('[data-af-batch-action="'+action+'"]')?.focus({preventScroll:true});
        }
      }
      var generate = button(labels[kind.value] + ' 일괄 생성', function () { return prepare('output.generate'); });
      var approve = button(labels[kind.value] + ' 일괄 승인', function () { return prepare('output.approve'); });
      generate.setAttribute('data-af-batch-action','output.generate'); approve.setAttribute('data-af-batch-action','output.approve');
      generate.disabled = approve.disabled = busy || !!pending || !selected.size;
      target.append(node('div', { class: 'ojp-af__batch-tools' }, field('문서 종류', kind), generate, approve));
      if (!selected.size) { target.append(text('p', '명단에서 일괄 처리할 학생을 선택하세요.', 'ojp-help')); }
      if (pending) { target.append(text('p', '저장 결과가 불확실한 요청을 확인한 뒤 일괄 작업을 실행할 수 있습니다.', 'ojp-help')); }
      if (plan) { var run=button('확인한 ' + plan.commands.length + '명 실행', async function () { var operations = plan.commands; plan = null; await runBatch(operations); }, true);run.disabled=busy||!!pending;target.append(text('h3', labels[plan.kind] + (plan.action === 'output.approve' ? ' 일괄 승인 대상 확인' : ' 일괄 생성 대상 확인')), text('pre', plan.summary.join('\n'), 'ojp-af__batch-result'), run); }
      if (failed.length) {
        target.append(text('p', '실패 또는 응답 미확인 ' + failed.length + '명'), button('실패 항목만 같은 요청으로 재시도', function () { return runBatch(failed.slice()); }),
          button('실패 대상의 최신 판 다시 확인', function () { selected = new Set(failed.map(function (operation) { return Number(operation.context.student); })); failed = []; plan = null; saveBatch([]); renderRoster(); renderBatch(); status('실패 대상을 선택했습니다. 최신 초안과 판을 확인한 뒤 새 작업을 실행하세요.'); }));
      }
    }
    async function runBatch(operations) {
      if (busy) { throw new Error('현재 작업이 끝난 뒤 다시 실행하세요.'); }
      if (pending) { throw new Error('결과가 불확실한 이전 요청을 먼저 확인하세요.'); }
      var aiOperations=operations.filter(function(operation){return operation.action==='output.generate'&&!operation.payload.aiConsent;});
      if(aiOperations.length){var consent=await aiConsent('assessment_'+aiOperations[0].payload.kind,aiOperations.map(function(operation){return operation.context;}));aiOperations.forEach(function(operation){operation.payload.aiConsent=consent;});}
      busy = true; failed = []; var results = [], done = 0;
      for (var index = 0; index < operations.length; index++) {
        var operation = operations[index]; saveBatch(operations.slice(index).concat(failed));
        try { var result = await request(operation); if (operation.context.student === state.context.student) { state = result; } ++done; results.push((students.get(operation.context.student) || operation.context.student) + ' · 성공'); }
        catch (error) { failed.push(operation); results.push((students.get(operation.context.student) || operation.context.student) + ' · ' + error.message); }
        status('일괄 처리 ' + results.length + '/' + operations.length + ' · 성공 ' + done + ' · 실패/미확인 ' + failed.length);
        saveBatch(operations.slice(index + 1).concat(failed));
      }
      busy = false; render(); root.querySelector('[data-af-batch]').append(text('pre', results.join('\n'), 'ojp-af__batch-result'));
    }
    function render() {
      if ((['feedback','note','report'].includes(step)&&!allowedKinds().includes(step)) || (step==='publication'&&state.source.metadata.canPublish===false)) { step=allowedKinds()[0] || 'grading'; }
      root.dataset.afMode = ['feedback','note','report','publication'].includes(step) ? 'documents' : 'grading';
      root.querySelectorAll('[data-af-step]').forEach(function(tab){var key=tab.dataset.afStep;tab.hidden=['feedback','note','report'].includes(key)?!allowedKinds().includes(key):key==='publication'&&state.source.metadata.canPublish===false;});
      addStudents(state.source.metadata || {}); renderRoster(); renderEvidence(); renderReview(); renderBatch();
      root.dataset.pane = pane;
      root.querySelectorAll('[data-af-pane]').forEach(function(tab){tab.setAttribute('aria-pressed',String(tab.dataset.afPane===pane));});
      root.querySelector('[data-af-summary]').textContent = '학생 ' + (students.get(state.context.student) || '공통 기준') + ' · 저장 ' + state.revision + '판 · ' + (state.publication ? '공개판 있음' : '비공개');
      root.querySelector('[data-af-save-next]').disabled = busy || state.context.student === 0;
    }
    root.querySelectorAll('[data-af-step]').forEach(function (tab) { tab.addEventListener('click', function () { step = tab.dataset.afStep; if(allowedKinds().includes(step)){batchKind=step;plan=null;} root.dataset.afMode=['feedback','note','report','publication'].includes(step)?'documents':'grading';pane = 'review'; root.dataset.pane = pane; render(); }); });
    root.querySelectorAll('[data-af-pane]').forEach(function (tab) { tab.addEventListener('click', function () { pane = tab.dataset.afPane; root.dataset.pane = pane; root.querySelectorAll('[data-af-pane]').forEach(function(control){control.setAttribute('aria-pressed',String(control===tab));}); }); });
    root.querySelector('[data-af-roster-toggle]').addEventListener('click', function (event) {
      var collapsed = root.dataset.rosterCollapsed !== 'true'; root.dataset.rosterCollapsed = String(collapsed);
      event.currentTarget.setAttribute('aria-expanded', String(!collapsed)); event.currentTarget.textContent = collapsed ? '학생 명단 펼치기' : '학생 명단 접기';
    });
    root.querySelector('[data-af-save-next]').addEventListener('click', async function () {
      try {
        if (state.source.gradingMode !== 'native' && state.source.metadata.canGrade !== false) { await saveGrade(); }
        for (var kind of ['feedback', 'note', 'report']) { if (draft[kind]) { await execute('output.save', { kind: kind, body: draft[kind].body, reason: draft[kind].reason || '', include: (draft[kind].includes || []).filter(function (name) { return name !== 'score'; }), includeSubmission:draft[kind].includeSubmission===true }, kind); } }
        var ids = Array.from(students.keys()), next = ids[ids.indexOf(state.context.student) + 1];
        if (!next && state.source.metadata.nextRosterCursor) { await moreStudents(false); ids = Array.from(students.keys()); next = ids[ids.indexOf(state.context.student) + 1]; }
        if (next) { await switchStudent(next); } else { status('저장했습니다. 명단의 마지막 학생입니다.'); }
      } catch (error) { status(error.message + ' 현재 학생 화면과 초안을 유지합니다.', true); }
    });
    function unloading(event) { preserve(); if (busy || pending) { event.preventDefault(); event.returnValue = ''; } }
    window.addEventListener('beforeunload',unloading);
    root.querySelector('.ojp-af__body').before(root.querySelector('[data-af-batch]'));
    render(); if (Object.keys(draft).length) { status('이 학생·제출·루브릭 판에 보관한 브라우저 초안을 복원했습니다. 서버에 저장한 내용과 확인하세요.'); }
    return {getState:function(){return state;},setState:function(next){preserve();state=next;plan=null;render();},selectStudent:switchStudent,destroy:function(){preserve();disposed=true;++studentReadTicket;window.removeEventListener('beforeunload',unloading);root.replaceChildren();}};
  }
  var pdfLoading=null;
  async function exportReport(config) {
    var context=Object.assign({},config.context);
    if(config.reportRevision!==undefined){context.reportRevision=config.reportRevision;}
    var result=await config.transport({action:'report.read',context:context,version:config.version||'published'});
    if(!window.OJP||!window.OJP.assessmentReportPDF){
      var url=config.assets&&config.assets.pdfScript;if(!url){throw new Error('보고서 PDF 도구를 연결하세요.');}
      if(!pdfLoading){pdfLoading=new Promise(function(resolve,reject){var script=document.createElement('script');script.src=url;script.onload=resolve;script.onerror=function(){script.remove();pdfLoading=null;reject(new Error('PDF 도구를 불러오지 못했습니다. 다시 시도하세요.'));};document.head.append(script);});}
      await pdfLoading;
    }
    return window.OJP.assessmentReportPDF.download({studentName:result.studentName,evaluationTitle:result.title,worksheetTitle:result.worksheetTitle,versionKind:result.version,document:result.report});
  }
  var mounts=new WeakMap();window.OJP=window.OJP||{};
  window.OJP.assessmentWorkflow={contextForStudentVersion:1,exportReport:exportReport,mount:function(host,config){
    if(!host||!config||!config.state||typeof config.transport!=='function'){throw new Error('평가 화면의 상태와 저장 연결을 확인하세요.');}
    if(mounts.has(host)){mounts.get(host).destroy();}
    if(config.assets&&config.assets.style&&!document.querySelector('link[data-ojp-assessment-style]')){var style=document.createElement('link');style.rel='stylesheet';style.href=config.assets.style;style.dataset.ojpAssessmentStyle='true';document.head.append(style);}
    host.classList.add('ojp-af','ojp-workspace','ojp-workspace--review');host.setAttribute('data-af-root','');host.setAttribute('data-ojp-density','compact');
    host.innerHTML='<header class="ojp-af__heading ojp-workspace__header"><div class="ojp-af__identity ojp-workspace__identity"><h2 data-af-title></h2><p data-af-summary></p></div><div class="ojp-workspace__actions"><button type="button" class="ojp-button" data-af-save-next>저장 후 다음 학생</button></div></header><div class="ojp-af__toolbar"><button type="button" class="ojp-button ojp-button--plain" data-af-roster-toggle aria-expanded="true">학생 명단 접기</button><nav class="ojp-tabs" aria-label="평가 작업"></nav></div><p data-af-status role="status" aria-live="polite"></p><div class="ojp-af__mobile" role="group" aria-label="평가 영역"><button type="button" class="ojp-button" data-af-pane="roster">학생</button><button type="button" class="ojp-button" data-af-pane="evidence">제출·근거</button><button type="button" class="ojp-button" data-af-pane="review">루브릭·문서</button></div><div class="ojp-af__body"><aside class="ojp-af__roster" data-af-roster aria-label="학생 명단"></aside><section class="ojp-af__evidence" data-af-evidence aria-label="학생 제출·근거"></section><section class="ojp-af__review" data-af-review aria-label="평가 문서"></section></div><section class="ojp-af__batch" data-af-batch aria-label="선택 학생 일괄 작업"></section>';
    host.querySelector('[data-af-title]').textContent=config.title||config.state.source.metadata.title||'평가';
    var labels={grading:'평가',feedback:'피드백',note:'특기사항',report:'보고서',publication:'공개',definition:'과제·기준'};
    (config.steps||['feedback','note','report','publication']).forEach(function(key){if(!labels[key])return;var button=document.createElement('button');button.type='button';button.dataset.afStep=key;button.textContent=labels[key];host.querySelector('.ojp-tabs').append(button);});
    config=Object.assign({step:'report',workbenchUrl:location.pathname,resultUrl:location.pathname},config);
    var controller=activate(host,config);mounts.set(host,controller);return controller;
  }};
  document.querySelectorAll('[data-af-root]').forEach(function(root){if(root.querySelector('[data-af-initial]')){activate(root);}});
  document.querySelectorAll('[data-af-public-root]').forEach(function(root){
    var config=JSON.parse(root.querySelector('[data-af-public-initial]').textContent),form=root.querySelector('[data-af-transport]'),button=root.querySelector('[data-af-public-pdf]'),status=root.querySelector('[data-af-status]');
    config.transport=async function(command){var body=new URLSearchParams(new FormData(form));body.set('command',JSON.stringify(command));var response=await fetch(form.action,{method:'POST',body:body,credentials:'same-origin',headers:{Accept:'application/json'}}),result=await response.json();if(!response.ok||!result.ok){throw new Error(result.message||'공개 보고서를 확인할 수 없습니다.');}return result.data;};
    button.addEventListener('click',async function(){if(button.disabled)return;button.disabled=true;status.textContent='PDF를 만들고 있습니다.';try{var result=await exportReport(config);status.textContent='보고서 PDF를 다운로드했습니다. '+result.pageCount+'페이지';}catch(error){status.textContent=error.message;}finally{button.disabled=false;}});
  });
})();
