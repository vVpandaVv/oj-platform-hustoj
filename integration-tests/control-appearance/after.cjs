'use strict';
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const dir=path.resolve(__dirname,'../../_notes/documents/control-appearance-20261129/after');
const read=file=>JSON.parse(fs.readFileSync(path.join(dir,file),'utf8'));
const registry=read('packages.json'), selected=new Map(), excluded=new Map();
const key=r=>[r.slug,r.role,r.url,r.variant||''].join('|');
for(const mode of ['review','judge0-review','standalone','ml','research','target']){
    for(const r of read('controls-'+mode+'.json').rows){
        if(Array.isArray(r.controls)){selected.set(key(r),r);excluded.delete(key(r));}
        else if(!selected.has(key(r)))excluded.set(key(r),r);
    }
}
const target=read('controls-target.json').rows;
assert.equal(new Set(target.filter(r=>r.checked).map(r=>r.url)).size,7,'All seven targeted routes must pass');
const summary=['# 플러그인 폼 개선 · 격리 검증','',
    '20개 배포 제품을 대상으로 검사했다. 일반 WordPress 사이트는 기존 배포 ZIP에 수정한 파일만 넣은 격리 설치본을 사용했다. 독립형은 설치 화면, Judge0는 대체 코어 화면, ML과 연구는 제품 코드와 모의 데이터를 사용했다. 운영 사이트·학생 데이터·성적에는 변경이 없다.','',
    '| 제품 | 계측한 화면·상태 | 기본 외형 또는 부분 적용 의심 |','|---|---:|---:|'];
const issues=[];let count=0;
for(const slug of Object.keys(registry).sort()){
    const rows=[...selected.values()].filter(r=>r.slug===slug);
    let near=0;
    for(const r of rows){
        for(const [screen,controls] of [['desktop',r.controls],['mobile',r.variant==='새 평가'?[]:r.mobile?.controls||[]]]){
            for(const c of controls){
                if(c.disabled||c.kind==='a')continue;
                if(screen==='desktop')count+=c.count;
                if(c.diff.filter(p=>p!=='minHeight').length<=2){
                    near++;issues.push([slug,r.url,screen,c.kind,c.title,c.height].join(' · '));
                }
            }
        }
    }
    summary.push('| '+slug+' | '+rows.length+' | '+near+' |');
}
summary.push('','계측 '+selected.size+'개 화면·상태, 데스크톱 컨트롤 '+count+'개. 모바일은 중복 합산하지 않았다. 실측하지 못한 경로·역할 '+excluded.size+'개는 정상으로 판정하지 않았다.',
    '의심 기준: 활성 컨트롤의 계산된 배경·테두리·패딩·그림자 등이 같은 종류의 무스타일 요소와 거의 동일(최소 높이 외 차이가 최대 두 속성). 이는 접근성 전체에 대한 합격 판정이 아니다. 로그인 뒤 별도 데이터가 있어야 열리는 화면과 모든 게임·모달 상태를 포괄하지 않는다.','',
    '## 수정한 화면','',
    '- 수업 루브릭: 고정·동적 필드, 점수 구간, 문제 묶음, 개별 배정, 미리보기, 정정 양식. [모바일 캡처](rubric-390.png) · [필드 측정](rubric.json)',
    '- 그룹 성적표: 학생 수 선택과 적용 버튼 높이 정렬, 키보드 포커스와 40명 선택. [캡처](gradebook-390.png)',
    '- 피지컬 컴퓨팅: 학생·교사 보드/단원 선택과 평가 검색창, 평가 목록의 실습실 이동 메뉴. [모바일 단원 선택기](physical-toolbar-390.png)',
    '- 코드타이핑: 평가 제목 버튼의 클릭 영역과 포커스.',
    '- 집중도 관찰: 권한별 단계에 공통 평가 탭 스타일 적용. [모바일 캡처](focus-390.png)',
    '- OJ Platform 및 Judge0: 강제 색상 모드에서 공통 입력 요소의 포커스 테두리 유지.','',
    '## 재검증 기록','','[전체 격리 검사](controls-review.json) · [마지막 수정 뒤 7개 경로 재검증](controls-target.json). 같은 경로는 마지막 계측으로 대체했다.',
    '',...issues.map(i=>'- '+i),'','## 미계측 경로','',...[...excluded.values()].map(r=>'- '+r.role+' '+r.url+' · '+(r.error?.split('\n')[0]||r.status+' '+r.final)));
fs.writeFileSync(path.join(dir,'results.md'),summary.join('\n')+'\n');
console.log({products:new Set([...selected.values()].map(r=>r.slug)).size,states:selected.size,controls:count,unmeasured:excluded.size,candidates:issues});
