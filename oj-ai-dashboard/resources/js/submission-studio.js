(() => {
  'use strict';
  const flow = window.OJAIWorkflow;
  const scope = context => new URLSearchParams({context_type:context.type, context_id:context.id, context_revision:context.revision});
  // Fetch the frozen deployments through the existing, context-authorized list.
  async function deployments(request, worksheetId) {
    const contexts = await flow.allPages(request, '/contexts?limit=100');
    const items = [];
    for (const context of contexts.filter(item => item.selectable)) {
      const page = await flow.allPages(request, '/assignments?' + scope(context) + '&view=receipt_directory&limit=100');
      for (const row of page) if (!worksheetId || row.worksheet_id === worksheetId) items.push({...row, context});
    }
    return items;
  }
  function selection(row) {
    return {assignmentId:row.id, assignmentTitle:row.title, worksheetId:row.worksheet_id,
      publicationId:row.worksheet_publication_id, publicationHash:row.publication_hash, context:row.context};
  }
  window.OJAIReceiptStudio = {deployments, selection};
  const root = document.querySelector('[data-receipt-studio]');
  if (!root) return;
  const field = key => root.querySelector('[data-receipt-' + key + ']');
  const node = (tag, text) => { const element = document.createElement(tag); element.textContent = text; return element; };
  const status = text => { field('status').textContent = text; };
  const api = async (path, signal) => {
    const response = await fetch(root.dataset.apiBase + path, {signal, credentials:'same-origin', headers:{'X-WP-Nonce':root.dataset.nonce}});
    if (!response.ok) throw Error('접근 권한 또는 배포 상태를 확인해 주세요.');
    return response.json();
  };
  let rows = [], choices = [], active = null, epoch = 0, expanded = null;
  const initial = flow.read();
  const picker = field('assignment');
  const date = value => value ? new Date(value.replace(' ', 'T').replace(/Z?$/, 'Z')).toLocaleString() : '–';
  const participation = row => row.submission_id ? 'submitted' : row.participation === 'in_progress' ? 'in_progress' : 'missing';
  const stateLabel = {submitted:'제출',in_progress:'진행 중',missing:'미제출'};
  function render() {
    collapse();
    const needle = field('search').value.trim().toLocaleLowerCase(), kind = field('filter').value;
    const filtered = rows.filter(row => row.student.toLocaleLowerCase().includes(needle) && (!kind || participation(row) === kind));
    field('rows').replaceChildren();
    for (const item of filtered) {
      const tr = document.createElement('tr'), cell = node('th', item.student);
      cell.scope = 'row'; cell.setAttribute('aria-label', item.student);
      if (item.submission_id) {
        const button = node('button', item.student); button.type = 'button'; button.className = 'ojp-button ojp-button--plain oj-ai-assignment__receipt-open';
        const answers = document.createElement('div');
        answers.hidden = true; answers.id = 'oj-ai-receipt-' + item.submission_id;
        answers.dataset.receiptDetail = ''; answers.dataset.receiptAnswers = '';
        button.setAttribute('aria-label', item.student + ' 제출 원문');
        button.setAttribute('aria-expanded', 'false'); button.setAttribute('aria-controls', answers.id);
        button.addEventListener('click', () => openDetail(item, button, answers)); cell.replaceChildren(button, answers);
      }
      const statusCell = node('td', ''), timeCell = node('td', '');
      const statusLine = node('span', stateLabel[participation(item)]), timeLine = node('span', date(item.submitted_at_utc));
      statusLine.className = timeLine.className = 'oj-ai-assignment__receipt-line';
      statusCell.append(statusLine); timeCell.append(timeLine);
      tr.append(cell, statusCell, timeCell);
      field('rows').append(tr);
    }
    if (active) {
      const counts = {submitted:0,in_progress:0,missing:0};
      rows.forEach(row => ++counts[participation(row)]);
      status('전체 ' + rows.length + '명 · 제출 ' + counts.submitted + '명 · 진행 중 ' + counts.in_progress + '명 · 미제출 ' + counts.missing + '명 · 표시 ' + filtered.length + '명');
    }
  }
  function answerText(value, files) {
    if (Array.isArray(value)) return value.map(v => answerText(v, files)).join(', ');
    if (value && typeof value === 'object') return Object.values(value).map(v => answerText(v, files)).join('\n');
    return files.get(value) || String(value ?? '');
  }
  function collapse() {
    if (!expanded) return;
    const {controller, button, answers} = expanded;
    expanded = null; controller.abort();
    answers.replaceChildren(); answers.hidden = true; button.setAttribute('aria-expanded', 'false');
  }
  async function openDetail(row, button, answers) {
    const closing = expanded?.button === button;
    collapse();
    if (closing || !active) return;
    const selected = active, controller = new AbortController();
    expanded = {controller, button, answers};
    const current = () => expanded?.controller === controller && selected === active && answers.isConnected;
    button.setAttribute('aria-expanded', 'true'); answers.hidden = false;
    const loading = node('p', '원문을 불러오는 중입니다.'); loading.setAttribute('role','status'); answers.replaceChildren(loading);
    try {
      const data = (await api('/submissions/' + encodeURIComponent(row.submission_id) + '?' + scope(selected.context) + '&projection=receipt', controller.signal)).data.submission;
      if (!current()) return;
      if (data.assignment_id !== selected.id || data.submission_id !== row.submission_id) throw Error('배포본이 일치하지 않습니다.');
      const files = new Map(data.files.map(file => [file.id, file.name]));
      answers.replaceChildren(node('p', data.student + ' · ' + date(data.submitted_at_utc)));
      const list = document.createElement('dl');
      Object.values(data.answers).forEach((value, i) => list.append(node('dt', '응답 ' + (i + 1)), node('dd', answerText(value, files))));
      answers.append(list.children.length ? list : node('p', '기록된 답안이 없습니다.'));
      for (const file of data.files) {
        const button = node('button', file.name); button.type = 'button'; button.className = 'ojp-button';
        button.addEventListener('click', async () => {
          button.disabled = true;
          try {
            const response = await fetch(root.dataset.apiBase + '/submissions/' + encodeURIComponent(row.submission_id) + '/attachments/' + encodeURIComponent(file.id) + '/content?' + scope(selected.context), {signal:controller.signal,credentials:'same-origin',headers:{'X-WP-Nonce':root.dataset.nonce}});
            if (!response.ok) throw Error();
            const blob = await response.blob(); if (!current()) return;
            const url = URL.createObjectURL(blob), link = document.createElement('a');
            link.href = url; link.download = file.name; link.click(); setTimeout(() => URL.revokeObjectURL(url), 1000);
          } catch { if (current()) answers.append(node('p', '첨부를 불러오지 못했습니다.')); }
          finally { button.disabled = false; }
        });
        answers.append(button);
      }
    } catch (e) { if (current()) { loading.textContent = e.message; answers.replaceChildren(loading); } }
  }
  async function load(row) {
    const ticket = ++epoch; active = null; rows = []; field('scope').textContent = ''; render();
    if (!row) { flow.setSelection({assignmentId:''}); status('배포본을 선택해 주세요.'); return; }
    status('명단을 불러오는 중입니다.');
    try {
      let title;
      const readPage = async path => {
        const page = await api(path), identity = page.data.assignment;
        if (identity.id !== row.id || (row.worksheet_publication_id && identity.publication_id !== row.worksheet_publication_id)) throw Error('배포본이 일치하지 않습니다.');
        title = identity.title; return page;
      };
      const result = await flow.allPages(readPage, '/assignments/' + encodeURIComponent(row.id) + '/submissions?' + scope(row.context) + '&projection=receipt&limit=100');
      if (ticket !== epoch) return;
      active = row; rows = result; flow.setSelection(selection({...row,title}));
      field('scope').textContent = [row.context.label, title].filter(Boolean).join(' · ');
      const option = picker.selectedOptions[0]; if (option) option.textContent = field('scope').textContent;
      render();
    } catch (e) { if (ticket === epoch) status(e.message); }
  }
  function options(selected) {
    picker.replaceChildren(new Option('배포본 선택', ''));
    choices.forEach(row => picker.add(new Option([row.context.label, row.title].filter(Boolean).join(' · ') || '선택한 배포본',row.id)));
    picker.value = selected || '';
  }
  async function discover() {
    const ticket = epoch;
    try {
      const found = await deployments(api, initial.worksheetId);
      if (ticket !== epoch) return;
      choices = found; options(active?.id);
      if (!active) { if (choices.length === 1) { picker.value = choices[0].id; await load(choices[0]); } else status(choices.length ? '배포본을 선택해 주세요.' : '조회할 배포본이 없습니다.'); }
      return true;
    } catch (e) { if (ticket === epoch) status(e.message); return false; }
  }
  picker.addEventListener('change', () => load(choices.find(row => row.id === picker.value)));
  field('refresh')?.addEventListener('click', () => { const row = choices.find(item => item.id === picker.value); if (row) load(row); else discover(); });
  field('search').addEventListener('input', render); field('filter').addEventListener('change', render);
  root.addEventListener('keydown', event => {
    if (event.key === 'Escape' && expanded) { const button = expanded.button; collapse(); button.focus(); }
  });
  if (initial.assignmentId && initial.context?.revision) {
    choices = [{id:initial.assignmentId, title:initial.assignmentTitle, worksheet_id:initial.worksheetId, worksheet_publication_id:initial.publicationId, publication_hash:initial.publicationHash, context:initial.context}];
    options(initial.assignmentId); picker.disabled = true; picker.closest('label').hidden = true;
    if (flow.canNavigate('assignment')) {
      const change = node('button', '다른 배포본 선택'); change.type = 'button'; change.className = 'ojp-button';
      picker.closest('label').after(change);
      change.addEventListener('click', async () => {
        change.disabled = true;
        if (await discover()) { picker.closest('label').hidden = false; picker.disabled = false; change.remove(); picker.focus(); }
        else change.disabled = false;
      });
    }
    load(choices[0]);
  } else discover();
})();
