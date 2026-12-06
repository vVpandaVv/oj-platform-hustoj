(() => {
    'use strict';
    for (const form of document.querySelectorAll('form[data-class-rubric]')) {
        if (form.dataset.ready) continue;
        form.dataset.ready = '1';
        const config = JSON.parse(form.dataset.classRubric);
        const {definition,rubricSources = {}} = config;
        let {problems, bundles = [], courseCount, visibleCount} = config;
        const mode = form.querySelector('[data-mode]');
        const feedback = form.querySelector('[data-feedback]');
        const newLevel = () => ({min:'', max:'', score:'', label:''});
        const newCriterion = (name = '') => ({name, problems:[], levels:[newLevel()]});
        const plans = {whole:[newCriterion('전체 문제')], grouped:[newCriterion()]};
        let assignments = new Map();
        if (definition) {
            mode.value = definition.mode;
            plans[mode.value] = definition.criteria;
            if (mode.value === 'grouped') {
                definition.criteria.forEach((c, i) => c.problems.forEach(p => assignments.set(p, String(i))));
                definition.practice.forEach(p => assignments.set(p, 'practice'));
            }
        }
        function make(tag, text) {
            const node = document.createElement(tag);
            if (tag === 'label') node.className = 'ojp-field';
            if (tag === 'input') node.className = 'ojp-input';
            if (tag === 'select') node.className = 'ojp-select';
            if (text !== undefined) node.textContent = text;
            return node;
        }
        function button(parent, title, click) {
            const b = make('button', title);
            b.className = 'ojp-button';
            b.type = 'button';
            b.addEventListener('click', click);
            parent.append(' ', b);
            return b;
        }
        function field(parent, title, number, value, change, required = true) {
            const label = make('label', title + ' ');
            const input = make('input');
            input.type = number ? 'number' : 'text';
            if (number) { input.step = '1'; input.min = '0'; input.required = required; }
            input.value = value;
            input.addEventListener('input', () => change(input.value));
            label.append(input);
            parent.append(label, ' ');
        }
        function select(parent, title) {
            const label = make('label', title + ' ');
            const input = make('select');
            label.append(input);
            parent.append(label, ' ');
            return input;
        }
        const library = form.querySelector('[data-library]');
        const source = select(library, '루브릭 보관함');
        Object.entries(rubricSources).forEach(([key,title]) => source.add(new Option(title,key)));
        const templates = [];
        const libraryStatus = make('span');
        libraryStatus.setAttribute('aria-live','polite');
        let next = 0;
        let lookup = 0;
        const load = button(library, '보관한 루브릭 보기', async () => {
            const page = new URL(location.href);
            page.searchParams.set('rubric_library', source.value);
            page.searchParams.set('before', String(next));
            const request = ++lookup;
            load.disabled = true;
            libraryStatus.textContent = ' 불러오는 중…';
            try {
                const response = await fetch(page, {credentials:'same-origin', headers:{Accept:'application/json'}});
                if (!response.ok) throw new Error();
                const data = await response.json();
                if (request !== lookup) return;
                for (const item of data.items) {
                    for (const criterion of item.criteria) templates.push({title:item.title, criterion});
                }
                next = data.next;
                load.textContent = '다음 루브릭 더 보기';
                load.disabled = next === null;
                libraryStatus.textContent = templates.length ? ' 불러온 항목 '+templates.length+'개' : ' 이 보관함에 등록한 루브릭이 없습니다.';
                render();
            } catch {
                if (request !== lookup) return;
                load.disabled = false;
                libraryStatus.textContent = ' 루브릭을 불러오지 못했습니다. 다시 시도하세요.';
            }
        });
        library.append(libraryStatus);
        source.addEventListener('change', () => {
            ++lookup;
            next = 0;
            templates.length = 0;
            load.disabled = false;
            load.textContent = '보관한 루브릭 보기';
            libraryStatus.textContent = '';
            render();
        });
        function eligible() {
            const from = form.elements.start.value ? form.elements.start.value.padEnd(19, ':00') : '';
            const until = form.elements.end.value ? form.elements.end.value.padEnd(19, ':00') : '';
            return problems.filter(p => (!from || !p.until || p.until >= from) && (!until || !p.from || p.from <= until));
        }
        let refreshPreview = () => {};
        const examples = new WeakMap();
        function preview(groups) {
            const box = form.querySelector('[data-preview]');
            box.replaceChildren();
            const lines = groups.map(group => {
                const row = make('p');
                const label = make('label');
                const heading = make('span');
                const solved = make('input');
                solved.inputMode = 'numeric';
                solved.size = 4;
                solved.value = examples.get(group) ?? '0';
                solved.addEventListener('input', () => { examples.set(group,solved.value); });
                const result = make('span');
                label.append(heading,solved);
                row.append(label,' ',result);
                box.append(row);
                return {heading,solved,result};
            });
            const total = make('p');
            box.append(total);
            refreshPreview = () => {
                let sum = 0;
                let maximum = 0;
                let complete = true;
                const included = eligible();
                groups.forEach((c,i) => {
                    const {heading,solved,result} = lines[i];
                    heading.textContent = (c.name || '기준 '+(i+1))+' 예시 해결 수 ';
                    const count = mode.value === 'whole' ? included.length : included.filter(p => assignments.get(p.id) === String(i)).length;
                    const sample = Number(solved.value);
                    let next = 0;
                    let top = 0;
                    let valid = count > 0 && /^\d+$/.test(solved.value) && Number.isSafeInteger(sample) && sample <= count;
                    let match = null;
                    for (const l of c.levels) {
                        const [min,max,score] = [l.min,l.max,l.score].map(Number);
                        if ([l.min,l.max,l.score].some(v => String(v).trim() === '') || min !== next || !Number.isSafeInteger(max)
                            || max < min || !Number.isSafeInteger(score) || score < top) valid = false;
                        if (min <= sample && sample <= max) match = l;
                        next = max + 1;
                        top = score;
                    }
                    if (valid && match && next === count+1 && (c.maximum == null || c.maximum === '' || Number(c.maximum) === top)) {
                        result.textContent = match.min+'~'+match.max+'개 · '+(match.label ? match.label+' · ' : '')+match.score+'점';
                        sum += Number(match.score);
                        maximum += top;
                    } else {
                        result.textContent = '대상 문제 '+count+'개 · 구간과 예시 해결 수를 확인하세요.';
                        complete = false;
                    }
                });
                const declared = form.querySelector('[data-maximum]').value;
                total.textContent = complete ? '예시 합계 '+sum+' / '+maximum+'점'
                    +(declared !== '' && Number(declared) !== maximum ? ' · 지정 만점과 다릅니다.' : '') : '모든 기준의 구간을 확인하면 예시 합계가 표시됩니다.';
            };
            refreshPreview();
        }
        form.addEventListener('input', () => refreshPreview());
        form.addEventListener('change', () => refreshPreview());
        function render() {
            const groups = plans[mode.value];
            const byGroup = mode.value === 'grouped';
            const host = form.querySelector('[data-criteria]');
            host.replaceChildren();
            const problemBox = form.querySelector('[data-problems]');
            problemBox.replaceChildren();
            form.querySelector('[data-add]').hidden = !byGroup;
            groups.forEach((group, index) => {
                const section = make('fieldset');
                section.append(make('legend', '평가 기준 ' + (index + 1)));
                const heading = make('div');
                heading.className = 'ojp-rubric-fields';
                section.append(heading);
                field(heading, '기준 이름', false, group.name, value => {
                    group.name = value;
                    for (const option of form.querySelectorAll('[data-problems] option, [data-bundle-target] option')) {
                        if (option.value === String(index)) option.textContent = value || '기준 ' + (index + 1);
                    }
                });
                field(heading, '항목 만점 (선택)', true, group.maximum ?? '', value => { group.maximum = value; }, false);
                if (templates.length) {
                    const picker = select(section, '보관한 루브릭 항목');
                    picker.add(new Option('항목 선택',''));
                    templates.forEach(({title,criterion},i) => picker.add(new Option(title+' · '+criterion.name, String(i))));
                    button(section, '이 기준에 적용', () => {
                        if (picker.value === '') return;
                        const original = templates[Number(picker.value)].criterion;
                        group.name = original.name;
                        group.levels = original.levels.map(l => ({label:l.label, score:l.score, min:'', max:''}));
                        group.maximum = group.levels[group.levels.length - 1].score;
                        feedback.textContent = '점수와 수준 설명을 복사했습니다. '+group.name+'의 해결 개수 구간을 입력하세요.';
                        render();
                    });
                }
                if (byGroup && groups.length > 1) button(section, '기준 삭제', () => {
                    groups.splice(index, 1);
                    for (const [pid, value] of assignments) {
                        if (value === String(index)) assignments.delete(pid);
                        else if (value !== 'practice' && Number(value) > index) assignments.set(pid, String(Number(value) - 1));
                    }
                    render();
                });
                group.levels.forEach((level, levelIndex) => {
                    const row = make('div');
                    row.className = 'ojp-rubric-level';
                    field(row, '최소 해결 수', true, level.min, value => { level.min = value; });
                    field(row, '최대 해결 수', true, level.max, value => { level.max = value; });
                    field(row, '점수', true, level.score, value => { level.score = value; });
                    field(row, '수준 설명', false, level.label, value => { level.label = value; });
                    if (group.levels.length > 1) button(row, '구간 삭제', () => { group.levels.splice(levelIndex, 1); render(); });
                    section.append(row);
                });
                button(section, '구간 추가', () => {
                    const last = group.levels[group.levels.length - 1];
                    const level = newLevel();
                    if (String(last.max) !== '') level.min = Number(last.max) + 1;
                    group.levels.push(level);
                    render();
                });
                host.append(section);
            });
            const included=eligible();
            const count = () => {
                const practice = byGroup ? included.filter(p => assignments.get(p.id) === 'practice').length : 0;
                const graded = byGroup ? included.filter(p => /^\d+$/.test(assignments.get(p.id) ?? '')).length : included.length;
                form.querySelector('[data-inventory]').textContent = '수업 문제 '+courseCount+'개 · 비공개 '+(courseCount-visibleCount)
                    +'개 · 기간 외 '+(visibleCount-included.length)+'개 · 인정 기간 대상 '+included.length+'개';
                form.querySelector('[data-count]').textContent = '평가 '+graded+'개 · 연습 '+practice+'개 · 미배정 '+(included.length-graded-practice)+'개';
            };
            count();
            const bulk = form.querySelector('[data-bundles]');
            bulk.replaceChildren();
            if (byGroup && included.length) {
                const available = new Set(included.map(p => p.id));
                const choices = [{title:'인정 기간의 전체 문제', problems:[...available]}, ...bundles]
                    .map(b => ({title:b.title, problems:b.problems.filter(id => available.has(id))})).filter(b => b.problems.length);
                const bundle = select(bulk,'문제 묶음');
                choices.forEach((b,i) => bundle.add(new Option(b.title+' ('+b.problems.length+'개)',String(i))));
                const target = select(bulk, '일괄 배정 대상');
                target.dataset.bundleTarget = '1';
                groups.forEach((g,i) => target.add(new Option(g.name || '기준 '+(i+1),String(i))));
                target.add(new Option('연습 문제','practice'));
                button(bulk,'묶음 일괄 배정', () => {
                    choices[Number(bundle.value)].problems.forEach(id => assignments.set(id,target.value));
                    render();
                });
            }
            for (const p of included) {
                const label = make('p', '#' + p.id + ' ' + p.title);
                if (byGroup) {
                    const select = make('select');
                    select.setAttribute('aria-label', p.title + ' 평가 기준');
                    select.add(new Option('기준 선택', ''));
                    groups.forEach((group, i) => select.add(new Option(group.name || '기준 ' + (i + 1), String(i))));
                    select.add(new Option('연습 문제', 'practice'));
                    select.value = assignments.get(p.id) ?? '';
                    select.addEventListener('change', () => { assignments.set(p.id, select.value); count(); });
                    label.append(' ', select);
                }
                problemBox.append(label);
            }
            preview(groups);
        }
        const refresh = form.querySelector('[data-refresh]');
        refresh.addEventListener('click', async () => {
            refresh.disabled = true;
            try {
                const url = new URL(location.href);
                url.searchParams.set('rubric_library','problems');
                const response = await fetch(url,{credentials:'same-origin',headers:{Accept:'application/json'}});
                if (!response.ok) throw new Error();
                const data = await response.json();
                if (!Array.isArray(data.problems) || !Array.isArray(data.bundles) || !Number.isInteger(data.courseCount)
                    || !Number.isInteger(data.visibleCount)) throw new Error();
                ({problems,bundles,courseCount,visibleCount} = data);
                render();
                feedback.textContent = '작업본에 최신 문제 목록을 불러왔습니다. 문제 배정과 구간을 확인하세요.';
            } catch {
                feedback.textContent = '목록을 갱신하지 못했습니다. 현재 문제 배정을 유지합니다.';
            } finally { refresh.disabled = false; }
        });
        mode.addEventListener('change', render);
        form.elements.start.addEventListener('change', render);
        form.elements.end.addEventListener('change', render);
        form.querySelector('[data-add]').addEventListener('click', () => { plans.grouped.push(newCriterion()); render(); });
        form.addEventListener('submit', event => {
            const grouped = mode.value === 'grouped';
            const criteria = plans[mode.value].map(group => ({name:group.name.trim(), problems:[],
                ...(group.maximum == null || group.maximum === '' ? {} : {maximum:Number(group.maximum)}),
                levels:group.levels.map(level => ({min:Number(level.min), max:Number(level.max), score:Number(level.score), label:level.label}))}));
            const practice = [];
            let reason = '';
            for (const problem of eligible()) {
                const target = grouped ? assignments.get(problem.id) : '0';
                if (target === 'practice') practice.push(problem.id);
                else if (target == null || target === '' || !criteria[Number(target)]) reason = '각 문제에 기준을 지정하거나 연습 문제로 표시하세요.';
                else criteria[Number(target)].problems.push(problem.id);
            }
            for (const criterion of criteria) {
                let next = 0;
                let previous = 0;
                if (!criterion.name || !criterion.problems.length) reason ||= '각 기준에 이름과 문제를 지정하세요.';
                for (const level of criterion.levels) {
                    if (level.min !== next || !Number.isSafeInteger(level.max) || level.max < next
                        || !Number.isSafeInteger(level.score) || level.score < previous) {
                        reason ||= criterion.name + '의 구간과 정수 점수를 확인하세요.';
                    }
                    next = level.max + 1;
                    previous = level.score;
                }
                if (next !== criterion.problems.length + 1) reason ||= criterion.name + '의 마지막 구간은 ' + criterion.problems.length + '개까지입니다.';
                if (criterion.maximum != null && criterion.maximum !== previous) reason ||= criterion.name + '의 지정 만점은 마지막 구간 점수 '+previous+'점과 같아야 합니다.';
            }
            const config={mode:mode.value, criteria, practice};
            const maximum = form.querySelector('[data-maximum]').value;
            if (maximum !== '') {
                config.maximum = Number(maximum);
                const sum = criteria.reduce((total,c) => total + c.levels[c.levels.length-1].score,0);
                if (config.maximum !== sum) reason ||= '지정한 평가 만점과 항목별 최고점 합계 '+sum+'점이 다릅니다.';
            }
            if (reason) { feedback.textContent = reason; event.preventDefault(); return; }
            if(form.elements.absence.value!=='')config.absenceScore=Number(form.elements.absence.value);
            form.elements.definition.value = JSON.stringify(config);
        });
        for (const submit of form.querySelectorAll('[data-submit]')) submit.disabled = false;
        render();
    }
})();
