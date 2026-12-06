"""Summarize observed facts; do not convert an empty provider or a shell 200 into a pass."""
import json,sys
from pathlib import Path
out=Path(__file__).resolve().parents[2]/'_notes/documents/plugin-audit-20261128/class-providers'
out=out/('candidate' if '--candidate' in sys.argv else 'baseline')
read=lambda f:json.loads((out/(f+'.json')).read_text(encoding='utf8'))
pkgs=read('packages'); browser=read('browser'); resolution=read('resolution')
candidate=(out/'arena-overlay.json').is_file()
rows=['# '+('코어 2.13.2 ZIP + 아레나 1.7.3 소스 후보' if candidate else '전달 ZIP별 수업 실측'),'',
    '각 셀은 수업 → 공급자 원본이다. 주소는 코어가 공급자에 실제로 요청해 반환받은 값이며, HTTP는 Chrome에서 수업 DOM의 일치 링크를 따라 열어 얻은 값이다. ‘없음’은 이 역할·원본 한 건의 결과이지 제품 전체가 비활성이라는 뜻이 아니다.','',
    '| 공급자 / 설치 기준 | 고른 원본(ref) | 공개 수업 담당 교사 | 그룹·개별 배정 | 같은 그룹·개별 미배정 | 수업만 가입 | 그룹만 가입 | 모두 미가입 |','|---|---|---|---|---|---|---|---|']
def display(slug,v,role):
    if candidate and role=='teacher':
        block=browser[role]['publicBlocks'].get(slug)
        if not block:return '블록 없음'
        return ('`'+block['url']+'` HTTP '+str(block.get('http','?'))) if block['url'] else '제목만 표시'
    item=(v.get('actors') or {}).get(role)
    if not item:return '없음'
    link=browser[role]['targets'].get(slug,{})
    return '`'+item['url'].replace('|','%7C')+'` '+('HTTP '+str(link['http']) if 'http' in link else ('링크 없음' if not link.get('shown') else '미검증'))
for slug,p in pkgs.items():
    if slug=='oj-platform':continue
    v=resolution['providers'].get(slug,{})
    selected=('설치/등록 실패' if not v else ('`'+v['ref']+'`' if v['ref'] else '선택 없음: '+v['status']))
    label='oj-code-arena-1.7.3 (소스 덮개)' if candidate and slug=='oj-code-arena' else p['file'][:-4]
    rows.append('| '+' | '.join([label,selected]+[display(slug,v,r) for r in ['teacher','member','group_peer','class_only','linked_only','outsider']])+' |')
rows+=['','## 미배정 원본 GET','',
       '그룹 학생에게 실제 표시된 학습 주소 중 고유한 F 제목을 가진 그룹별 원본만 사용한다. 인증된 GET의 HTML에서 해당 문자열을 찾은 값이며, 이 값만으로 API/첨부·학생 답안까지 열람했다고 단정하지 않는다.','',
       '| 역할 | 공급자 | 수업 본문에 제목 | 원본 HTTP | 응답 HTML에 제목 |','|---|---|---|---:|---|']
for role,b in browser.items():
    for slug,v in b.get('unassigned',{}).items():
        rows.append(f"| {role} | {slug} | {v['classShowsTitle']} | {v['http']} | {v['originalTitleInDocument']} |")
rows+=['','## 실험 범위','',
       '* 원본·등록 [패키지 SHA-256](packages.json), [실제 활성화](activation.json), [선택·역할별 resolve·자료 준비 결과](resolution.json).',
       '* [브라우저 원자료](browser.json): URL 외 최종 주소·제목·응답·링크 가시성을 포함한다. [교사](teacher.png), [그룹 학생](member.png), [수업만 가입](class_only.png), [미가입](outsider.png).',
       '* 그룹 전용 수업의 두 미가입 역할은 browser.json의 groupOnly에 별도로 기록한다.']
if candidate: rows+=['* 코어는 정식 ZIP. 아레나만 격리 설치에서 [세 파일](arena-overlay.json)을 대체했다. [구판](arena-before.json)과 [후보](arena-after.json)는 같은 DB·같은 세션이다. AI/읽기 자료는 이 조합에서 각각 1.7.3/3.4.6이다.']
(out/'matrix.md').write_text('\n'.join(rows)+'\n',encoding='utf8')
