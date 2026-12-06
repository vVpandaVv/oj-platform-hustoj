"""Join packaged template inventory with observed computed styles; never infer a defect from a classless tag."""
import json
import re
import zipfile
from collections import Counter, defaultdict
from html import escape
from pathlib import Path

root=Path(__file__).resolve().parents[2]
out=root/'_notes/documents/control-appearance-20261129'
latest=root/'_releases/latest'
registry=json.loads((latest/'release-set.json').read_text(encoding='utf8'))['plugins']
packages=json.loads((out/'packages.json').read_text(encoding='utf8'))
def h(x): return escape(str(x))
def td(*cells): return '<tr>'+''.join('<td>'+c+'</td>' for c in cells)+'</tr>'
def table(head, rows):
    return '<div class="scroll"><table><thead><tr>'+''.join('<th>'+h(c)+'</th>' for c in head)+'</tr></thead><tbody>'+''.join(rows)+'</tbody></table></div>'
rows={}; unbound=defaultdict(set)
for mode in ['standalone','judge0','sample','wp','core','ml','research']:
    candidates=[p for p in [out/('partial-'+mode+'.json'),out/('controls-'+mode+'.json')] if p.exists()]
    for f in sorted(candidates,key=lambda p:p.stat().st_mtime):
        data=json.loads(f.read_text(encoding='utf8'))
        for slug,urls in (data['unbound'] or {}).items(): unbound[slug].update(urls)
        for r in data['rows']:
            key=(r['slug'],r['role'],r['url'],r.get('variant',''))
            if key not in rows or 'controls' in r or 'controls' not in rows[key]: rows[key]=r
tpl=re.compile(r'<(button|select)\b([^<>]{0,500})>',re.I)
inventory={};sections=[]; overview=[]; allmiss=0;allmeasured=0;allcontrols=0
for p in registry:
    slug=p['id']; files=Counter(); classless=Counter(); examples=[]
    with zipfile.ZipFile(latest/'packages'/p['files'][0]) as z:
        for name in z.namelist():
            if not name.endswith(('.php','.js','.html')) or any(x in name for x in ['/vendor/','/node_modules/','.min.','/third-party/','/third_party/']): continue
            src=z.read(name).decode('utf8','replace')
            for m in tpl.finditer(src):
                kind=m[1].lower(); files[kind]+=1
                if not re.search(r'\bclass\s*=',m[2],re.I):
                    classless[kind]+=1
                    if len(examples)<5:examples.append(name+':'+str(src.count('\n',0,m.start())+1))
    inventory[slug]=dict(tags=files,without_inline_class=classless,examples=examples)
    group=[r for k,r in rows.items() if k[0]==slug]
    valid=[r for r in group if 'controls' in r]
    allmeasured+=len(valid)
    missing=[]; cssfails=[]; details=[]; buttons=0; small=[]; mobileonly=[]; partial=[]
    for r in group:
        where=r['url']+(' · '+r['variant'] if r.get('variant') else '')
        role='학생' if r['role']=='student' else '관리자'
        if 'controls' not in r:
            reason=r.get('error') or (str(r.get('status',''))+' '+r.get('final',''))
            details.append(td(h(role),h(where),h(reason),'미측정','')); continue
        source=[c for c in r['controls'] if c['kind']!='a']
        counts=sum(c['count'] for c in source);buttons+=counts
        bad=[c for c in source if c.get('native') and not c['disabled']]
        mob=[c for c in r.get('mobile',{}).get('controls',[]) if c['kind']!='a' and not c['disabled'] and c.get('native')] if r.get('variant')!='새 평가' else []
        fmt=lambda c: (c['title'] or '(무표기)')+' ['+c['kind']+' '+str(c['height'])+'px]'
        for c in bad: missing.append((where,fmt(c),c['wrap']))
        for c in mob:
            if not any((x['kind'],x['title'],x['cls'])==(c['kind'],c['title'],c['cls']) for x in bad):
                mobileonly.append((where,fmt(c)))
        for c in source:
            if c['height']<24 and not c.get('native') and not c['disabled']: small.append((where,fmt(c)))
            if not c['disabled'] and c['height']<24 and c['diff']==['minHeight']: partial.append((where,fmt(c)))
        if r.get('failed'): cssfails.extend(r['failed'])
        details.append(td(h(role),h(where),h(r.get('h','')),str(counts),h(' · '.join(fmt(c) for c in bad[:10]))))
    allmiss+=len(missing);allcontrols+=buttons
    counts=f"{len(valid)}/{len(group)}"
    verdict=('기본 외형 관측' if missing or mobileonly else '측정 표본에서 기본 외형 미검출' if buttons else '버튼·선택기 실측 자료 부족')
    if partial: verdict='외형 유지 · 최소 높이 속성만 다름'
    if slug=='oj-platform': verdict='성적표·루브릭 재현'
    overview.append(td('<a href="#'+h(slug)+'">'+h(slug)+'</a>',h(p['version']),str(packages[slug]['css_files']),counts,str(buttons),str(len(missing)),h(verdict)))
    notes=''
    for title,items in [('브라우저 기본 외형 일치 · 활성 컨트롤',[(a,b) for a,b,c in missing]),('24px 미만 · min-height만 기본값과 다름',partial),('모바일에서만 기본 외형',mobileonly),('24px 미만 · 스타일은 달라 자동 결함 판정 제외',small)]:
        if items:notes+='<details><summary>'+h(title)+' ('+str(len(items))+')</summary><ul>'+''.join('<li>'+h(a)+' · '+h(b)+'</li>' for a,b in items)+'</ul></details>'
    sections.append('<section id="'+h(slug)+'"><h2>'+h(slug)+'</h2><p>'+h(verdict)+'. 동적 ID 등으로 자동 열기에서 제외한 경로 패턴: '+str(len(unbound[slug]))+'개. 스타일시트 HTTP 오류 응답: '+h(', '.join(sorted(set(cssfails))) or '관측 없음')+'.</p><p>ZIP 자체 템플릿의 정적 태그 위치(버튼/선택기): '+str(files['button'])+' / '+str(files['select'])+'개. 직접 class 속성이 없는 위치: '+str(classless['button'])+' / '+str(classless['select'])+'개. 부모 선택자로 꾸밀 수 있으므로 결함 수가 아닙니다.</p>'+notes+table(['역할','경로·상태','표시 제목 또는 제외 사유','컨트롤 수','기본 외형 예시'],details)+'</section>')
style='body{font:16px/1.55 system-ui,sans-serif;color:#182b32;max-width:1100px;margin:auto;padding:24px}a{color:#065970}section{border-top:1px solid #a8b5b9;margin-top:32px}.scroll{overflow:auto}table{border-collapse:collapse;width:100%}th,td{padding:6px 9px;text-align:left;border-bottom:1px solid #d6dfe2;overflow-wrap:anywhere}th{background:#eff3f4}img{max-width:100%}details{margin:10px 0}summary{cursor:pointer;font-weight:bold}figure{margin:10px 0}'
doc='<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>배포 플러그인 CSS 점검</title><style>'+style+'</style><h1>배포 플러그인 CSS 점검 · 2026-11-29</h1><p>20개 배포 ZIP의 무결성을 확인하고, 운영 데이터 없이 격리된 환경에서 렌더링했다. 아래 표는 페이지가 아니라 경로·역할·열림 상태 기준이다. 200 응답이며 최종 주소가 일치하는 화면만 측정했다. 한 화면의 여러 컨트롤은 개별 집계하지만 동일 화면의 모바일 결과는 데스크톱에 더하지 않는다.</p><h2>직접 확인한 편집 화면</h2><p>그룹 성적표 인원 선택 19px / 적용 40px. 수업 문제 풀이 루브릭의 범위·보관함 선택 19px / 점수 입력 21px / 버튼 40px. 해당 두 사례는 실제 뷰와 JS를 테스트 데이터로 렌더링하고 공통 CSS를 적용한 추가 측정으로, 아래 경로 통계와 별개다.</p><figure><img src="gradebook-390.png" alt="인원 선택과 적용 버튼"></figure><details><summary>수업 루브릭 편집기 캡처</summary><img src="rubric-390.png" alt="모바일 루브릭 편집 화면"></details><h2>플러그인별 결과</h2><p>확인/시도는 역할별 화면과 펼침 상태. 컨트롤은 보이는 네이티브 버튼·선택기·제출 버튼 등이며 링크는 제외. 기본 외형은 동일 브라우저의 무스타일 요소와 배경·테두리·패딩 등 13개 속성이 모두 같은 활성 컨트롤의 관측 유형 수다. 0은 모든 CSS 또는 모든 상태가 정상이라는 뜻이 아니다.</p>'+table(['플러그인','버전','CSS 파일','확인/시도','컨트롤','기본 외형','판정'],overview)+'<p>제외·한계: 외부 네트워크, 운영 테마·캐시, 실제 수업 및 비공개 기록, 동적 경로 일부, 드롭다운을 펼쳤을 때 OS가 그리는 옵션 창, 개별 게임 내부 상태. 키보드 포커스, 대비, 오버플로 및 접근성 전체에 대한 합격 판정은 하지 않았다. 화면을 열지 못한 경우 스타일 정상으로 처리하지 않았다.</p>'+''.join(sections)+'</html>'
fixtures=sum(r['url'].startswith('fixture:') for r in rows.values())
excluded=Counter(str(r.get('status','브라우저 오류')) for r in rows.values() if 'controls' not in r)
intro=f'<p><strong>실측: 격리 웹 화면·상태 {allmeasured-fixtures}개, 모의 데이터로 렌더링한 ML·연구 화면 {fixtures}개.</strong> 측정한 데스크톱 버튼·선택기 {allcontrols}개. 미측정 상태별 최종 HTTP 응답(200은 리다이렉트 등): '+h(dict(excluded))+'.</p>'
intro+='<p><strong>우선순위:</strong> ① 수업 학습 현황의 루브릭 편집기에서 서버가 출력한 필드와 JS가 추가하는 필드를 함께 수정. ② 피지컬 컴퓨팅 학생·관리자 실습실의 실습할 보드·읽기자료 단원 선택기(모두 19px, 13개 속성 중 min-height만 다름) 두 곳을 함께 수정. ③ 그룹 성적표에서 인원 선택기에 한 줄 필터용 크기를 적용. 그 외 작은 컨트롤은 작업대용 도구인지 일반 폼인지 확인한 뒤 개별 판단. 공통 button/select 전체를 덮어쓰지 않는다.</p>'
intro+='<p>성적표 <a href="sample-core-oj-platform.png">전체 화면 원본</a> · <a href="rubric-1280.png">루브릭 데스크톱</a> · <a href="rubric.json">루브릭 개별 필드 측정값</a>. 연구 기능의 격리 URL은 404로 직접 계측되지 않았으며, 별도의 실제 뷰·합성 저장소 측정과 구분한다. ML의 별도 표본은 실제 JS·CSS와 모의 REST 응답을 사용했다.</p>'
doc=doc.replace('<h2>직접 확인한 편집 화면</h2>',intro+'<h2>직접 확인한 편집 화면</h2>')
(out/'index.html').write_text(doc,encoding='utf8')
(out/'templates.json').write_text(json.dumps(inventory,ensure_ascii=False,indent=2),encoding='utf8')
print('Measured',allmeasured,'of',len(rows),'route/states;',allcontrols,'controls;',allmiss,'desktop native observations.')
for slug in packages:
    sel=[v for k,v in rows.items() if k[0]==slug and 'controls' in v]
    found=[(r['url'],c['title'],c['height']) for r in sel for c in r['controls'] if c.get('native') and not c['disabled'] and c['kind']!='a']
    print(slug,len(sel),len(found),repr(found[:2]))
