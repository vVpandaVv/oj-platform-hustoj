'use strict';
window.FocusObservation = (() => {
    const choices = [
        ['/problems', '문제 목록', 'problems'], ['/oj-addons/readcontents-library', '읽기자료 목록', 'readcontents:index'],
        ['/oj-addons/learning-materials', '수업자료 목록', 'learning-materials:index'],
        ['/oj-addons/oj-code-lab/lab', '코드랩 실습실', 'code-lab'], ['/oj-addons/oj-primm/learn', 'PRIMM 학습', 'primm'],
        ['/oj-addons/oj-ml-playgrounds/assignments', 'ML 과제 목록', 'ml:assignments']
    ];
    const labels = {problem:'문제 풀이', submission:'제출·결과', material:'학습자료', practice:'실습·학습도구', game:'교육게임', discussion:'질문·토론', other:'기타 내부 학습', unclassified:'미분류'};
    const esc = value => String(value ?? '').replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch]));
    const duration = ms => { const sec=Math.round(ms/1000); return Math.floor(sec/60)+'분 '+sec%60+'초'; };
    function picker(paths = [], locked = false) {
        const custom = paths.filter(path => !choices.some(([p]) => p === path));
        return '<fieldset class="ojp-fieldset" data-focus-picker '+(locked?'disabled':'')+'><legend>목표 페이지</legend>'+
            choices.map(([path,label]) => '<label class="choice"><input type="checkbox" value="'+path+'" '+(paths.includes(path)?'checked':'')+'> '+label+'</label>').join(' ')+
            '<label class="field ojp-field"><span>특정 자료·문제 페이지 (한 줄에 한 경로)</span><textarea class="ojp-input" rows="2" maxlength="6000" placeholder="/problems/1101&#10;/oj-addons/learning-materials/12">'+esc(custom.join('\n'))+'</textarea></label>'+
            '<small>목록을 선택해도 개별 자료까지 포함되지는 않습니다. 목표 방문 여부는 점수에 반영하지 않습니다.</small></fieldset>';
    }
    function read(el) {
        return [...new Set([...Array.from(el.querySelectorAll(':checked'), x => x.value),
            ...el.querySelector('textarea').value.split(/\r?\n/).map(s=>s.trim()).filter(Boolean)])];
    }
    function numbers(data, targets) {
        const bins=new Map(), pages=new Map(), goal=new Set(targets.map(t=>t.key));
        let observed=0, active=0, onTarget=0;
        for (const span of data.categorySpans || []) {
            const ms=span.endedAt-span.startedAt;
            if (!Number.isFinite(ms)||ms<=0) continue;
            const cat=labels[span.category]||labels.unclassified, key=span.pageKey||'';
            observed+=ms; if(span.active===true)active+=ms;
            if(goal.has(key))onTarget+=ms;
            bins.set(cat,(bins.get(cat)||0)+ms);
            pages.set(key,(pages.get(key)||0)+ms);
        }
        return {observed,active,onTarget,bins,pages};
    }
    function table(heads, rows) {
        return '<div class="ojp-table-wrap tablewrap"><table class="ojp-table"><thead><tr>'+heads.map(h=>'<th scope="col">'+esc(h)+'</th>').join('')+'</tr></thead><tbody>'+
            rows.map(row=>'<tr>'+row.map(cell=>'<td>'+cell+'</td>').join('')+'</tr>').join('')+'</tbody></table></div>';
    }
    function view(data, targets = []) {
        const n=numbers(data,targets), known=new Map(targets.map(t=>[t.key,t.path]));
        const bar=ms=>{if(!n.observed)return '—';const pct=100*ms/n.observed;return '<progress aria-hidden="true" max="100" value="'+pct.toFixed(4)+'"></progress> '+pct.toFixed(1)+'%';};
        const logs=data.pages||[], marks=data.markers||[], counts=new Map();
        logs.forEach(p=>counts.set(p.pageKey,(counts.get(p.pageKey)||0)+1));
        const pages=[...new Set([...known.keys(),...n.pages.keys(),...counts.keys()])];
        const hasData=n.observed>0;
        const incomplete = data.dataStatus==='incomplete'||data.hasDeliveryGaps||data.hasObservationGaps;
        const meaning=k=>counts.has(k)||n.pages.has(k)?'방문 기록 있음':!hasData||incomplete||data.pageRecordsTruncated?'확인 불가':'관측된 방문 없음';
        const events=marks.filter(m=>(m.type==='run'||m.type==='submit') && Number.isFinite(m.occurredAt)).sort((a,b)=>a.occurredAt-b.occurredAt);
        return '<section class="focus-readout"><h3>페이지별 관찰 결과</h3>'+
            '<p>목표: '+(targets.length?targets.map(t=>esc(t.path)).join(', '):'지정하지 않음')+'</p>'+
            (hasData?'<dl class="focus-metrics">'+[['활성',duration(n.active)],['관측된 비활성',duration(n.observed-n.active)],['미관측',duration(Math.max(0,data.windowEndsAtMs-data.windowStartsAtMs-n.observed))],['실행',marks.filter(m=>m.type==='run').length+'회'],['제출',marks.filter(m=>m.type==='submit').length+'회']].map(([k,v])=>'<div><dt>'+k+'</dt><dd>'+v+'</dd></div>').join('')+'</dl>':'<p>상세 관측 자료 없음</p>')+
            (hasData&&targets.length?'<p>목표 페이지 체류: <strong>'+duration(n.onTarget)+'</strong> / 관측된 '+duration(n.observed)+' ('+(100*n.onTarget/n.observed).toFixed(1)+'%)</p>':'')+
            (n.bins.size?table(['기능','관측 시간','관측 시간 비율'],Array.from(n.bins,([cat,ms])=>[esc(cat),duration(ms),bar(ms)])):'')+
            (pages.length?table(['페이지','구분','방문 기록','탭 방문 건수','관측 시간 비율'],pages.map(k=>[esc(known.get(k)||k||'미분류'),known.has(k)?'목표':known.size?'그 외':'미지정',meaning(k),
                data.pageRecordsTruncated?'—':String(counts.get(k)??(hasData&&!incomplete?'0':'—')),bar(n.pages.get(k)||0)])):'')+
            (events.length?'<h4>관측된 실행·제출 이력</h4>'+table(['활동 시작 후','기록된 신호'],events.map(m=>[
                duration(Math.max(0,m.occurredAt-data.windowStartsAtMs)),m.type==='run'?'실행':'제출'])):'')+
            (data.pageRecordsTruncated?'<p>탭별 방문 원본은 일부만 표시하여 건수를 생략합니다. 시간 비율은 전체 관측 구간으로 계산합니다.</p>':'')+
            (incomplete?'<p>일부 기록이 누락되었습니다. 확인된 기록만 표시합니다.</p>':'')+
            '<small>비율의 분모는 탭 중복과 미관측 시간을 제외한 관측 시간입니다. 미관측은 비활성이 아니며 집중 여부를 뜻하지 않습니다.</small></section>';
    }
    return {choices,picker,read,numbers,view,table,duration};
})();
