# Changelog

## 2.23.0 · 전체 AI 업무 자동 등록·분류 (2026-12-10, 2.22.1 → 2.23.0)

- 승인된 코어·활성 애드온의 AI 업무를 공통 목록에서 자동 발견하고 고유 업무 ID·세부 동작·입력 계약 해시와 별도 정책 분류로 AI Manager에 등록합니다. 문제 정보·문제 생성·테스트데이터·설계 검토·채점·피드백·특기사항·보고서·웹진·논술 문답을 구분하며 알 수 없는 확장 업무는 등록만 하고 실행 권한은 자동 부여하지 않습니다.
- 기존 연결 프로필·작업별 AI 배정·전송 동의·출력 JSON 계약은 유지합니다. 동일한 6개 선택지를 반복하던 수동 업무 매핑 대신 자동 분류 목록과 연결 켜기·끄기를 제공합니다. 기존 비밀키·가명·명시적 차단 설정은 보존합니다.
- 서명 v2가 실제 업무 ID·분류·계약·현재 등록 목록·정확한 HTTP 본문을 함께 결합합니다. 자동 등록 영수증은 변경 지문과 5분 TTL로 재사용하고 후보 연결 검사는 새 등록을 확인합니다. 서버 미지원·미등록·계약/분류 불일치·권한 거부를 구분하며 오류를 엉뚱한 분류나 다른 제공자로 우회하지 않습니다.

### 챗봇 백그라운드 요청자 검증

- 로그인한 사용자의 학습 챗봇 작업을 쿠키 없는 서버 작업자가 실행할 때 브라우저 본인 계정 검사가 적용되어 “사용 가능한 본인 계정으로 로그인하세요.”로 실패하던 경로를 수정했습니다.
- AI 실행은 큐에 보존된 원래 요청자의 실제 사용자·프로필 ID와 현재 활성 상태로 검사합니다. 일반 화면·참여 설정·자료 열기는 현재 로그인 계정 검사를 그대로 사용합니다. 서버에 학생 로그인 세션을 만들지 않습니다.
- 평가 중 AI 금지, 원래 제공자의 필수 AI 작업·모드·권한 검사, 삭제·정지·프로필 불일치 계정 차단을 유지합니다. 기존 제공자와 AI Manager 모두에 적용되며 업무 매핑이나 모델 배정·DB·점수·공개 정책은 바꾸지 않습니다.

## 2.22.1 · 웹진 WordPress DB 연결 (2026-12-10, 2.22.0 → 2.22.1)

- 웹진 업로드 브리지 표시를 2로 올리고, 웹진 1.0.0-rc.9가 제공하는 WordPress DB·실행 잠금·작업·영수증 연결을 사용합니다. 새 웹진의 일반 실행에는 SQLite 확장이나 비공개 저장 폴더가 필요하지 않습니다.
- 기존 작업 파일의 원문 해시를 유지해 가져온 완료 영수증을 재사용하고, 결과가 불명확한 AI 요청을 자동으로 반복하지 않습니다. 구형 웹진과 개발 번들의 SQLite 경로는 호환용으로 유지합니다.
- WordPress 함수는 전용 어댑터에 두고 기존 학교·사용자·AI 목적지·승인·발행 권한을 유지합니다. 공개 Addon API는 1.17.0이며 코어 테이블·기존 데이터는 변경하지 않습니다.
- 확장을 로드하지 않은 PHP의 웹진 경계 검사 68개와 커널 구조 검사를 통과했습니다. 실제 운영 사이트·원격 AI 검증은 별도입니다.

## 2.22.0 · AI Manager 공통 연결과 웹진 경계 정리 (2026-12-10, 2.21.0 → 2.22.0)

- 공통 AI 전송과 후보 검사에 현재 요청자·업무·정확한 본문 바이트의 Ed25519 서명을 통합했습니다. JSON·스트림과 요청자 메타데이터가 있는 백그라운드 작업을 같은 경로로 처리합니다.
- 공통 AI 연결 안에 비밀 저장소 기반 서명 설정·공개키·업무 매핑·이전 파일 가져오기를 추가했습니다. 서명 진단과 실제 생성을 구분하고 서버 역할별 출력 상한을 협상합니다.
- 이미지의 문항·첨부·용도·원본 해시·순서를 공통 요청과 멱등 지문에 보존합니다. 기존 제공자·평가 확정·학생 공개 정책과 DB 테이블은 유지합니다. 운영 설치는 별도입니다.

- 기본 비활성 웹진 등록 및 원격 AI 집필·근거 점검 작업을 포함합니다. WordPress 훅·예약 실행은 전용 어댑터로 분리하고, 작업 목록 검사는 기존 11개와 웹진 2개를 정확히 대조합니다. 기존 AI 사용자 권한·학교 범위·공개 역할 부여는 변경하지 않습니다.
- AI Manager 서버 1.0 전체 완료나 실제 Mac/비전 모델의 품질 검증을 의미하지 않습니다. 학습 수집 패치를 사용 중인 사이트는 설치 안내서의 이관 제한을 먼저 확인해야 합니다.

## 2.21.0 — 2026-12-08 (2.20.1 → 2.21.0)

- 콘솔 화면이 데스크톱에서도 세로 한 줄로만 늘어서던 배치를 시스템 공통 규칙으로 바꿨습니다. 넓은 화면에서 일반 설정 구역은 제목·설명을 왼쪽, 내용을 오른쪽에 두는 2열로 놓고, 구역 사이에 구분선과 여백을 둡니다. 한 줄 입력란은 최대 560px, 버튼은 자기 폭을 유지합니다. 화면별 전용 스타일 없이 모든 콘솔 화면에 같은 규칙이 적용되며, 좁은 화면은 기존 1열을 유지합니다.
- 자료 백업 화면 전용 스타일을 공통 규칙으로 대신했습니다.
- 아래 2.20.1의 논술 문답 재응시 수정(참여 규칙 판 충돌)도 함께 담았습니다. 2.20.1은 설치 ZIP으로 따로 배포하지 않았습니다.
- DB 구조·권한·Addon API 1.17.0은 바뀌지 않습니다.

## 2.20.1 — 2026-12-08 (2.20.0 → 2.20.1)

- 논술 문답에서 **재응시 허용**을 누르면 "참여 규칙 판이 변경되었습니다."가 나오고 재응시가 열리지 않던 문제를 고쳤습니다. 공통 응시 설정을 처음 저장할 때 DB 결과를 잘못 비교해 항상 충돌로 판단하던 오류입니다.
- 같은 원인으로 실패하던 공통 응시 설정 첫 저장, 평가 참여 배포 첫 고정, 원본 응시 연결, 자료 열기 연결, 퀴즈 시작 안내 저장도 함께 고쳤습니다.
- DB 구조·권한·Addon API 1.17.0은 바뀌지 않습니다.

## 2.20.0 — 2026-12-08 (2.19.1 → 2.20.0)

- **자료 백업**에 **백업 파일로 복구**를 추가했습니다. 사이트 운영자가 이 사이트에서 받은 암호화 `.ojbackup`을 올리면 읽기자료·코드랩·교실 도구 등 애드온 자료를 백업 시점 값으로 되돌립니다. 기존 개별 백업의 8 MiB 한도 없이 2 GiB까지 다룹니다.
- 큰 파일은 서버 업로드 한도에 맞춰 나누어 올리고, 먼저 되돌려 보는 미리보기(실제 변경 없이 트랜잭션을 되돌림)로 다시 만들 행·되돌릴 행·그대로인 행을 표마다 보여 줍니다. 적용은 한 트랜잭션으로 처리하며 미리보기 이후 자료가 바뀌거나 중간에 실패하면 아무것도 바꾸지 않습니다.
- 접속 토큰·입장 코드·작업 예약 같은 비밀값은 현재 값을 유지하고, 백업 이후 새로 만든 자료는 지우지 않습니다. OJ Platform 핵심 자료(학급·문제·제출), 채점 원문, AI 활동지, 첨부파일 원본은 이 복구에서 다루지 않고 미리보기에 따로 표시합니다.
- 새 처리 `oj_scoped_backup_restore`를 등록했습니다. Addon API 1.17.0과 기존 테이블·권한은 유지합니다.

## 2.19.1 — 2026-12-08 (2.19.0 → 2.19.1)

- 데이터 백업·복구의 **확인한 설치 원장 승인**이 항상 "백업·복구 실패"로 끝나던 문제를 고쳤습니다. 승인 기록(설치 지문)을 비밀값 전용 설정으로 등록해 저장할 수 없었습니다. 이제 일반 설정으로 저장하고 다시 읽어 AI 활동지 백업에 사용합니다.
- **자료 백업**에서 파일 형식을 고를 수 있습니다. 기본은 이 설치에서만 여는 암호화 `.ojbackup`이며, **암호화 안 함**을 고르면 다른 서버 이전·외부 보관용 일반 ZIP(`manifest.json`, 표별 `data/*.jsonl`, 첨부파일, 각 파일의 SHA-256)으로 받습니다. 두 형식 모두 비밀값은 넣지 않으며 자동 가져오기는 아직 제공하지 않습니다.
- 데이터 백업·복구와 자료 백업 화면의 버튼·체크 항목이 데스크톱에서 화면 너비만큼 늘어나지 않도록 읽기 폭과 버튼 배치를 정리했습니다.
- 범위 백업·AI 백업 승인 검사를 릴리스 자동 검사 목록에 포함했습니다. Addon API 1.17.0과 기존 테이블·권한은 유지합니다.

## 2.19.0 — 2026-12-08 (2.18.7 → 2.19.0)

- **자료 백업**(`/oj-console/backups`)을 추가했습니다. 권한이 있는 내 자료·학교·사이트 전체 범위의 수업·평가·제출·성적·첨부파일과 애드온 자료를 서버 디스크에 나누어 기록한 뒤 암호화 `.ojbackup` 파일로 전송하므로, 읽기자료·코드랩처럼 기존 개별 백업 한도(8 MiB·2만 행)를 넘는 자료도 메모리 한도 없이 내려받습니다. 보관용 파일이며 자동 복구는 제공하지 않습니다.
- 데이터 백업·복구 화면에서 사이트 운영자가 **AI 대시보드 백업 소유권**을 한 번 승인하면 AI 활동지 백업·복구와 자료 백업을 사용할 수 있습니다. `wp-config.php`의 `OJ_AI_DASHBOARD_BACKUP_PIN`은 더 이상 필요하지 않으며, 이미 지정한 값은 계속 우선 적용됩니다.
- 학교 범위 백업에서 공유 자료 소유자(`platform`, `addon:<이름공간>`)를 코어 공유 표와 애드온 ID로 정확히 나눕니다. 기존 개별 백업의 한도 초과 안내는 자료 백업으로 연결합니다.
- 공통 평가 작업 공간의 루브릭 채점에서 수행 등급마다 점수·등급 이름·판단 기준을 펼쳐 보여 주며, 고른 등급을 다시 누르면 미채점으로 돌아갑니다. 저장·확정 계약과 고정 점수 잠금은 유지합니다.
- Addon API 1.17.0과 기존 테이블·권한·점수·공개 상태는 유지합니다. 일반 코어만 해당하며 Judge0 코어와 함께 설치하지 않습니다.

## 2.18.7 — 2026-12-07 (2.18.6 → 2.18.7)

- 공통 평가의 계정·프로필·이용 상태·비밀번호 변경 요구·기능·자료 권한 거부를 구분합니다. 필수 비밀번호 변경은 계정 설정으로 안내하며 보호 조건을 유지합니다.
- 사용자 상세에 비밀번호 변경 요구 여부를 표시합니다. 논술 평가의 학생 목록·개별 응시·종료 경로에서 고정 오류 사유를 전달합니다.
- 기존 서버 준비 진입점에 공통 실시간 서버의 애드온별 설치 위임을 추가합니다. 기존 캡처 설치와 세 모듈의 비밀값·포트·경기 기록을 유지합니다.
- 미완성 범위별 백업 구현은 이 긴급 릴리스에 포함하지 않습니다.

## 2.18.6 — 2026-12-07 (2.18.5 → 2.18.6)

- 고정 학생 역할 슬러그가 없는 사용자 정의 역할도 등록된 learner 애드온 메뉴의 필요 참여 권한을 실제로 보유하면 표시 범위를 통과하도록 실제 목적지와 판정을 일치시킵니다. 논술 문답 평가 등 등록 메뉴에 적용하며 일반/native 메뉴의 범위를 전체로 넓히지 않습니다.
- 운영자가 저장한 메뉴 숨김·범위·분류·순서·모바일 위치와 원래 목적지·계정·학교·대상 권한 검사를 유지합니다. 다른 애드온 권한을 대신 인정하거나 권한을 자동 부여하지 않습니다.
- Addon API 1.17.0·DB·평가 점수·승인·공개와 채점 엔진 설정을 유지합니다. 특정 운영 계정의 역할·설정을 확인하거나 운영에 설치한 것으로 표현하지 않으며 검증·발행 상태는 별도 근거에서 확인합니다.


## 2.18.5 — 2026-12-06 (2.18.4 → 2.18.5)

- 문제 편집의 AI 초안·저장 도구·설정 패널 사이 간격을 정리하고 왼쪽 작성 구역에서 현재 위치를 표시합니다. 공개 작업 화면의 넓게 보기와 기본 폭 복귀를 공통 레이아웃에서 처리합니다.
- 공개 Addon API 1.17.0·DB·REST와 기존 권한·점수·공개 상태는 유지합니다.
- 기존 릴리스 ZIP과 이력은 보존합니다. 공식 검증·패키징·운영 설치 결과는 별도 기록에서 확인합니다.

## 2.18.4 — 2026-12-06 (2.18.3 → 2.18.4)

- 보관한 평가는 학생 목록뿐 아니라 직접 주소·API·제출물·공개 결과·보고서·PDF에서도 숨깁니다. 교사의 기존 원문·점수·루브릭·승인과 저장된 공개 설정은 보존합니다. 보관 해제는 현재 권한을 다시 확인하며, 이전에 공개한 결과만 복원하고 미공개 결과를 새로 공개하지 않습니다.
- 수업 평가·그룹 연결 대회·수기 평가와 각 도구의 보관 상태를 학생 열람 권한에 반영합니다. 보관 평가가 하나라도 포함된 통합 보고서는 학생용 보고서와 PDF 전체를 숨기며, 교사의 원본 조회는 유지합니다.
- 현재 사용하는 일반 또는 Judge0 코어 2.18.4를 먼저 업데이트하고 변경 대상 애드온을 설치합니다. 두 코어를 함께 설치하지 않습니다. 공개 SDK·기존 스키마와 이전 ZIP은 유지합니다.
- 로컬 릴리스 준비 기록입니다. 전체 검증·공식 패키징과 운영 설치 결과는 별도 작업 기록에서 확인합니다.

## 2.18.3 — 2026-12-06 (2.18.2 → 2.18.3)

- 그룹에 배포된 평가 후보를 학생 결과와 분리하여 도구·제목 검색, 선택·제외·순서와 학생 기록 없는 후보 열을 지원합니다. 수업 문제 풀이 평가·그룹 연결 대회·수기 평가도 포함하며 그룹 없는 공개 퀴즈·일반 문제은행은 임의로 노출하지 않습니다.
- 활동지 writing/auto의 기본 자동 분류는 유지하고 명시 선택만 추가합니다. 일부 원본 실패 시 구성 저장·CSV를 중단합니다.
- 그룹 연결 대회는 기본 자동 표시에서 제외하며 명시적으로 선택해 원본을 열 수 있지만, 연결된 확정 평가 기록이 없으면 빈 상태로 표시하고 순위·정답 수를 루브릭 점수로 자동 변환하지 않습니다. 수기 평가는 기존 확정 점수를 그대로 조회합니다.
- 그룹 성적표 연결에서도 원본 점수·실제 0점·루브릭·승인·학생 공개와 원래 실습·게임 진행을 유지합니다. 평가로 배포하지 않은 자유 자료를 일괄 포함하지 않습니다.
- 이 기능은 현재 사용하는 일반 또는 Judge0 코어 2.18.3을 먼저 업데이트한 뒤 함께 사용합니다. Addon API 1.17.0·기존 스키마는 유지하며 두 코어를 함께 설치하지 않습니다.
- 로컬 릴리스 준비 기록입니다. 전체 검증·공식 패키징과 운영 설치 결과는 별도 작업 기록에서 확인합니다.

## 2.18.2 — 2026-12-06 (2.18.1 → 2.18.2)

- 문제 관리 등 목록 화면의 공통 명령 그룹을 내용에 맞는 너비로 가로 배치하고, 검색·필터의 내부 묶음도 같은 조작부 안에서 정렬합니다. 화면이 좁아지면 필요한 만큼 줄을 나누어 버튼과 입력이 불필요하게 한 줄씩 길게 쌓이지 않도록 정리합니다. 좁은 화면의 문제 관리표는 제목과 작업의 읽기 폭을 유지하고 표 안에서 좌우로 이동합니다.
- 라벨을 포함한 주 검색 그리드와 원래 세로 편집폼의 역할, 권한·선택에 따른 숨김 상태를 유지합니다. 공통 조작부의 중복 스타일을 정리하며 검색 조건·제출·저장 동작은 이어 사용합니다.
- 2.18.1의 그룹별 **성적표 구성**과 평가 선택·제외·순서 저장, 표·상세·CSV 연결을 함께 제공합니다. 테이블·Addon API 1.17.0·최소 PHP 버전과 원본 평가·학생 기록·점수는 유지합니다.

## 2.18.1 — 2026-12-06 (2.18.0 → 2.18.1)

- 그룹 성적표의 **평가 열로 이동**을 제거하고 **성적표 구성**에서 해당 그룹의 평가를 검색·선택·제외하고 표시 순서를 저장합니다. 구성을 처음 저장하기 전에는 기존 전체 자동 표시를 사용하며, 선택 모드에서는 새 평가를 교사가 직접 포함합니다.
- 현재 표시할 평가를 모두 제외해도 구성 화면을 다시 열 수 있고, **전체 자동 표시**로 되돌리면 현재와 이후의 조회 가능한 평가를 자동으로 표시합니다. 선택한 평가와 순서는 표·평가 상세·CSV에 함께 적용하며, CSV의 원래 학생 기록 범위는 페이지당 표시 인원과 별개로 유지합니다.
- 구성은 그룹에 공유하며 기존 그룹 관리 권한·CSRF 검사·그룹 잠금·저장 판 비교·중복 요청 보호·변경 이력을 사용합니다. 원본 조회가 불완전하면 저장을 거부하고, 현재 조회되지 않는 기존 선택은 이름이나 기록을 노출하지 않고 보존합니다.
- 성적표에서 제외해도 원본 평가·배포·학생 답안·점수·승인·공개는 유지합니다. 기존 평가 변경 이력에 구성을 저장하며 테이블·Addon API 1.17.0·최소 PHP 버전은 그대로입니다.

## 2.18.0 — 2026-12-05 (2.17.7 → 2.18.0)

- 평가 참여 중 이탈 관찰과 플랫폼 접근 범위를 독립적으로 설정하는 공통 참여 모듈을 추가했습니다. 원본 권한과 고정한 평가·배포·학생·응시 회차를 함께 검사하며 기존 배포와 진행 중인 응시는 자동 전환하지 않습니다.
- 실제 학생 시작과 최종 종료를 연결하고, 허용 자료·도구의 원래 권한·판·작업 범위를 확인합니다. 고정 적용 기한 만료나 교사 통제 해제는 답안·원래 응시 시간·점수·승인·공개를 바꾸지 않습니다.
- 일반문제 퀴즈는 기존 응시 원장을 재사용하고 수업 문제 평가와 명시적으로 규칙을 적용한 대회는 학생의 평가 시작·마치기를 제공합니다. 자유 문제·게임·관찰·읽기 활동 전체를 일괄 통제하지 않습니다.
- 교사 현황에서 연속 이탈 신호를 한 관측으로 묶고 복귀·허용 자료 이용·도구 포커스 확인 필요·연결 지연을 구분합니다. 관측만으로 감점·시험 종료·부정행위를 확정하지 않습니다.
- Addon API 1.17.0에 선택적 참여 인터페이스 3개를 추가했습니다. 기존 공개 120개 파일과 필수 런타임 계약은 유지하며, ResearchHost의 원래 생성자 인자 뒤에 선택적 연결만 추가했습니다. 전용 테이블은 기존 설치 재개 절차에서 추가합니다.
- 참여 모듈의 소유 테이블 11개와 설치 wave 12를 기반 계약에 등록했습니다. 기존 설치에는 원래 설치 재개 절차를 사용하며 부팅만으로 테이블을 쓰지 않습니다.
- 퀴즈 관리의 파일 가져오기·내보내기를 한곳에 모으고 퀴즈마다 다운로드 한 진입에서 초안·게시 판을 선택합니다. OJ 평가파일은 실제 문항·선택지·정답·배점·해설과 기반 문제 정보를 보존하며 학생 응시 기록을 포함하지 않습니다. 기존 XML 호환 도구는 같은 파일 메뉴에서 열고, 게시·삭제 확인과 불변 게시 판·학생 응시를 유지합니다.

## 2.17.7 — 2026-12-05 (2.17.6 → 2.17.7)

- 공통 작업 헤더에서 애드온의 명시적인 보조 도구 슬롯을 사용합니다. 도구 슬롯이 없는 기존 헤더도 유지하며, 중첩 헤더의 바깥 여백과 모바일의 불필요한 도구 행을 정리합니다.
- 애드온이 공통 복귀 링크를 이미 제공하면 콘솔 복귀 화살표를 중복 추가하지 않습니다. 복귀 링크·주 작업·보조 도구와 단계 메뉴의 접근성·키보드 동작을 유지합니다.
- 논술 2.14.2는 이 작업줄 연결을 사용합니다. 공개 PHP·애드온 API와 저장 구조·권한·평가·학생 기록은 바꾸지 않습니다.

## 2.17.6 — 2026-12-05 (2.17.5 → 2.17.6)

- 공통 평가 문서 클라이언트에 선택적인 `contextForStudent(student, baseContext)` 연결을 추가했습니다. 한 평가에서 여러 배포의 학생을 보여 줄 때 문서 링크·학생 읽기·일괄 준비가 학생의 실제 배포 컨텍스트를 사용합니다.
- 옵션을 제공하지 않은 기존 화면은 원래 동작을 유지합니다. source·assignment와 선택 학생을 엄격하게 확인하고 evaluation만 반영합니다. 이미 준비한 쓰기·AI 동의·PDF·재시도 명령은 바꾸지 않습니다.
- 기존 기본 흐름 43조건과 선택 옵션·조회 경합 36조건을 격리된 실제 클라이언트·서버 fixture로 검증했습니다. 공개 PHP API 120개·Addon API 1.16·저장 구조·채점 권한은 유지합니다. 외부 AI·운영 학교 서버의 인수 검증을 뜻하지 않습니다.
- 학생을 빠르게 바꿀 때 이전의 늦은 조회가 마지막 선택을 덮어쓰던 경쟁 상태를 수정했습니다. 최신 선택의 성공만 학생 상태·초안 키·콜백에 반영하고, 오래된 성공·오류와 화면 종료 후 응답은 반영하지 않습니다. 겹친 조회가 정리될 때까지 조작 잠금을 유지합니다.
- 논술 2.13.2와 함께 사용할 때는 현재 사용하는 일반 또는 Judge0 코어를 먼저 업데이트합니다.

## 2.17.5 — 2026-12-05 (2.17.4 → 2.17.5)

- 문제·제출 목록 안의 링크에 행 전체용 스타일이 중복 적용되어 생기던 선과 과한 안쪽 여백을 정리합니다. 링크·키보드 포커스와 행 경계는 유지합니다.
- 문제 목록의 주제 열 폭을 제한하고 모바일에서는 핵심 열을 우선 표시해 제목에 충분한 공간을 제공합니다. 제출 목록도 문제와 채점 결과를 중심으로 읽을 수 있게 배치합니다. 조회·정렬·접근 권한·채점·API·DB는 유지합니다.

## 2.17.4 — 2026-12-05 (2.17.3 → 2.17.4)

- 학생 평가 목록의 할 일·제출함·결과·전체에서 공통 필터 컴포넌트의 버튼·선택 상태 스타일 누락을 수정합니다. 기존 필터·건수·접근 권한을 유지하며 연결된 애드온에도 같은 공통 스타일을 적용합니다.
- 게시판의 공지·글쓰기·검색·필터·문제 번호를 실제 용도에 맞는 너비와 행동 묶음으로 배치했습니다. 챗봇은 질문과 AI 답변을 구분한 메시지와 입력줄로 표시하며 원래 대화·전송·권한 동작을 유지합니다.
- 챗봇에서 새 질문 전송 실패 뒤 상태 조회가 이전 완료 질문으로 재시도 대상을 덮어쓰던 오류를 수정합니다. 실패한 현재 질문과 이전 대화를 보존하고 실제 재전송 내용을 회귀 검사합니다.
- 읽기 전용 코드 블록의 본문이 테두리에 붙지 않도록 공통 안쪽 여백을 적용하고 Blockly의 확대·축소 그림과 소리를 정확한 정식 버전의 로컬 자산으로 제공합니다.
- 수업 채점 카드의 제출 근거·직접 채점·최근 확정·승인·문서 작업 사이에 일정한 간격을 확보했습니다. 점수·초안·확정·공개 동작은 유지합니다.
- 블록 편집은 블록 작업 공간을 우선 사용하고 생성 코드를 접고 펼치는 보조 영역으로 정리했습니다. 코드 영역의 경계와 안쪽 여백, 프로필·불러오기·내보내기 조작부의 정렬을 맞춥니다. 블록 상태와 가져오기·내보내기·코드 전환은 보존합니다.
- 문제의 관리 조작부·입출력 예시·복사 버튼을 정렬하고, 출처와 질문 영역을 구분합니다. 질문 제목·행동·목록을 가까이 배치하며 원래 링크와 조회·작성 권한은 유지합니다.
- 공통 AI 라우터 등록 계층이 실제 공급자의 전송 대상 조회·동의 검증 기능을 전달하지 않아 평가 피드백·특기사항·보고서 생성이 막히던 연결 누락을 수정했습니다.
- 실제 등록 계층을 경유해 주·대체 공급자를 확인하며 전송 직전·직후 동의, 학생 범위·원본 권한과 초안 보존을 유지합니다. 확인 기능이 없는 라우터를 일반 실행으로 우회하지 않습니다.
- 실제 Stored 라우터와 등록 계층으로 동의 없는 생성·미승인 대체 전송·처리 중 동의 철회·개인정보 제외·정상 생성을 회귀 검사합니다. 외부 AI 서버 호출 대신 격리된 전송 대역을 사용합니다.

## 2.17.3 — 2026-12-04 (2.17.2 → 2.17.3)

- AI 연결 프로필의 입력 양식에 잘못 사용된 240px 탐색 열을 제거했습니다. 입력 양식은 본문 전체 너비로 표시하고 Provider 예시는 아래에 배치합니다. 예시의 두 코드 영역은 같은 너비를 사용하며 좁은 화면에서는 세로로 표시합니다.
- Provider 변경에 따른 주소·인증·모델·예시 연동은 전용 양식 레이아웃 안에서 유지합니다. 연결 검사·저장·비밀값 처리와 다른 화면의 탐색 열은 변경하지 않습니다.
- 같은 탐색 열을 잘못 사용하던 메일 발송·운영 설정·저지 데이터베이스 설정도 입력 양식 전체 너비를 사용합니다. 원래 검사·적용·권한 흐름은 보존합니다.

## 2.17.2 — 2026-12-04 (2.17.1 → 2.17.2)

- 그룹 순위처럼 이름만 필요한 화면을 위해 `oj_platform_visible_group_labels` 읽기 필터를 추가했습니다. 현재 활성 사용자에게 그룹 목록에서 보이는 이름만 후보 200개 이내로 제공하며, 학습·참여·관리 권한과 원장·집계는 변경하지 않습니다.
- 사용자 상단 하위 메뉴의 공통 팝오버 클래스 누락을 복구했습니다. 메뉴를 열어도 헤더 높이가 늘어나지 않으며 화면 오른쪽 경계에서 위치를 보정합니다.
- 모바일 하위 메뉴와 더보기를 하단 탐색 위의 고정 패널로 배치하고 긴 목록의 내부 스크롤과 반응형 전환 시 닫기를 연결했습니다. 계정 메뉴의 터치 항목도 44px 이상을 보장합니다.
- 실제 PublicShell·메뉴 해석기·동적 애드온 메뉴로 교사/학생, 다섯 화면폭·양 테마, 키보드·포커스·창 크기 변경과 링크·권한 보존을 검사합니다. Addon API 1.16과 채점·제출 계약은 유지합니다.

## 2.17.1 — 2026-12-04 (2.17.0 → 2.17.1)

- 번들 Pretendard를 공통 글꼴 토큰에 연결하고 메뉴·탭·보조 이동·목록 제목의 명시적인 구성요소 역할을 보완했습니다. 코드·문서·게임의 고유 서체와 표현은 유지합니다.
- 공통 기본 규칙의 특이성을 낮추고, 편집기 밖으로 번지는 reset과 제품별 중복 스타일을 정리했습니다. 선택·키보드 포커스·터치 영역은 공통 원본에서 관리합니다.
- 지원하는 WordPress 블록·쇼트코드의 공통 자산 등록 경로를 추가했습니다. native 문서가 제공한 코어 자산은 다시 출력하지 않고 의존성과 실행 순서를 유지합니다.
- WordPress 일반 본문에서도 확인창·알림·인쇄가 로컬 UI 범위를 유지합니다. 실제 사용 글리프, 메뉴 표현, 좁은 화면, 중복 자산과 인쇄 격리를 검증했습니다.

## 2.17.0 — 2026-12-04 (2.16.3 → 2.17.0)

- 클린 워크스페이스 기준으로 실제 공통 셸·탐색·조작부와 홈·문제·제작·평가 작업면을 새로 구성했습니다. 이전 UI 원본을 덧붙여 가리는 방식 대신 공통 토큰·구성요소·화면 원본을 새 빌드에 연결합니다.
- 240/72px 탐색과 모바일 메뉴, 역할별 홈의 할 일·진행 작업·알림, 문제 읽기/코드 작성, 문제·퀴즈 제작 구역을 분리합니다. 평가 명단·제출·루브릭, 문서별 개별·일괄 생성/승인과 공개/PDF 흐름을 유지합니다.
- 한 토큰 원본에서 PHP·브라우저·CSS의 테마를 생성합니다. 기본 보라색과 라이트·다크를 적용하고 저장한 테마는 보존합니다. 애드온 iframe은 공식 `OJP.uiAssets`와 `OJP.theme`로 공통 자산을 사용합니다.
- native POST 폼의 실제 변경 비교, 전송 후 입력 잠금, 이동 취소·뒤로가기 복원을 연결합니다. 학생 초안·권한·원점수·게임/채점 엔진의 소유 경계는 유지합니다.
- 도구가 제공한 수행 지표를 교사 근거와 허용된 본인 화면에 표시하며 0과 미측정을 구분합니다. 코드타이핑의 타수·정확도는 원래 기록값으로 표시합니다.
- 학생별 A4 보고서는 제출 원문의 줄바꿈을 유지하고 학생별 페이지를 구분합니다. 편집기 안 확인창의 실제 클릭·Escape·포커스 복귀와 긴 문서 출력도 검증했습니다.

## 2.16.3 — 2026-12-04

- 평가의 피드백·특기사항·보고서 일괄 생성과 승인을 명단 선택 전에도 상단에서 확인할 수 있도록 복원했습니다. 선택한 학생과 현재 문서 종류를 표시하고 대상 확인 후 실행합니다.
- 개별 생성 버튼에 문서 종류를 표시하고, 문서 탭과 일괄 종류를 동기화합니다. 좁은 화면에서 명단으로 바로 시작할 수 있으며 학생·문서 화면 전환 상태를 표시합니다.
- 기존 학생별 초안, AI 전송 동의, 버전 충돌, 실패 항목 재시도, 승인·공개 분리와 PDF를 유지합니다. 게임·학습·채점 엔진은 변경하지 않습니다.

## 2.16.2 — 2026-12-04

- 선택한 강조색을 유지하면서 밝은·어두운 카드 표면에서 4.5:1 이상 대비를 갖는 공통 링크 텍스트 토큰을 추가했습니다. 기존 버튼·상태·차트·게임 색과 게임 진행은 유지합니다.
- PHP와 브라우저의 테마 결과, 사용자 지정 색상, 다섯 표면의 링크 대비를 회귀 검사하고 정식 전체 검사에 테마 검사를 포함했습니다.

## 2.16.1 — 2026-12-03

- 요청 중 필드를 잠그고 원래 상태를 복원합니다. 일괄 미리보기 실패 시 실행 계획을 취소하고 학생별 초안을 보존합니다.

- 이전 배포: 2.15.1.
- 고유 화면·도구·게임 진행을 보존하며 학생별 초안, 루브릭 채점, 독립 문서 생성·승인, 선택 공개와 학생별 보고서 PDF를 공통 평가 흐름에 연결했습니다.
- 원본 범위·세부 권한·제출판·AI 전송 동의 및 공개 회수 검사를 보강했습니다.
- 설치·검증 범위는 중앙 설치 안내서와 `_notes/verification/assessment-native-rollout-20261203/` 기록을 따릅니다.

All notable changes to the OJ Platform WordPress plugin are recorded here.
Format loosely follows [Keep a Changelog](https://keepachangelog.com/).

## [2.15.1] - 2026-12-02

- 보고서 출력에 기본 해제된 학생 작성 내용 포함 옵션을 추가했습니다. 해당 학생·배포판·제출본을 확인한 원문만 학생별 평가 요약 뒤의 부록으로 인쇄하며, 긴 답안은 자르지 않고 다음 쪽으로 이어집니다.
- 수업 문제 풀이 평가와 퀴즈의 원문은 선택했을 때만 기존 열람 권한으로 조회합니다. 오래된 점수만 남아 원문 대응을 검증할 수 없는 기록은 요약만 출력할 수 있습니다.
- 수업 평가의 점수·피드백·특기사항 승인과 결과 공개를 분리하고 명시적으로 선택한 승인 특기사항만 학생 공개본에 포함합니다. 기존 공개본은 다시 공개하기 전까지 유지합니다.
- 학생별 보고서 선택·편집과 배포판별 목록을 정리하고, 원문 출력 옵션 때문에 학생 화면·채점·성적 공개 상태가 바뀌지 않도록 회귀 검사를 추가했습니다. 이번 버전의 원문 출력 옵션 자체는 DB 구조를 변경하지 않습니다.

## [2.15.0] - 2026-12-01

- D-016 학생별 보고서 출력: 공통 보고서 한 장(`article.ojp-report-sheet`: 점수·기준표·피드백·잘한 점·다음에 해볼 것·종합 의견·상태)과 `OJP.printReports`를 추가했습니다. 인쇄하면 A4 한 장에 학생 한 명씩 나옵니다. 애드온도 같은 부품을 씁니다.
- 일괄 처리 막대(`ojp-bulk-approve`): 점수 일괄 승인, 피드백 일괄 승인, 결과 일괄 공개를 따로 실행합니다. 피드백 승인과 공개는 점수가 승인된 학생만 되고, 피드백을 고치면 승인이 풀립니다.
- 수업 문제 풀이 평가: 학생별 피드백 네 칸과 피드백 승인, 일괄 처리 세 가지, 보고서 단계(결과 일괄 공개·학생별 보고서 출력)를 추가했습니다. 업데이트 후 설치 화면의 "설치 재개"로 저장 형식(`class_assessment_results.feedback`)을 맞춰야 합니다. 기존 확정·공개 기록은 그대로 읽힙니다.
- 퀴즈 보고서(결과 통계)에서 학생별 보고서를 출력할 수 있습니다(자동 채점이라 승인 단계는 없음).

## [2.14.0] - 2026-11-30

- D-015 화면 통일 1단계(플랫폼 공통 부품). 수업·퀴즈 평가 단계 줄을 애드온과 같은 번호 단계 모양으로 바꾸고 표준 이름(개요, 평가 기준·배포, 활동 설계, 제출 현황, 평가, 보고서)을 씁니다. 평가 화면 위쪽 경로 표시는 "← 목록" 돌아가기 링크 하나로 바꿨습니다.
- 학생 내 학습의 오늘 할 일과 내 평가 활동을 공통 할 일 카드로 표시하고, 내 평가 활동에 할 일·제출함·결과·전체 구분을 추가했습니다. 스크립트가 없으면 전체 목록이 그대로 보입니다.
- 애드온이 함께 쓸 배포 시트(`dialog.ojp-side-sheet`)를 추가했습니다. 넓은 화면은 오른쪽, 휴대폰은 아래에서 열립니다.
- 권한, 조회 범위, 점수 공개 기준, 저장 데이터는 바뀌지 않습니다.

## [2.13.4] - 2026-11-29

- 그룹 성적표에서 모든 평가 열을 한 표에 표시하고 좁은 화면에서는 학생 열을 고정한 채 표만 가로 스크롤합니다.

## [2.13.3] - 2026-11-29

- 수업에 자료를 새로 연결할 때 저장 직전에 선택 가능 여부를 다시 확인합니다. 보관된 AI 활동지는 새로 추가할 수 없으며 기존 연결과 학생 기록은 유지합니다.

## [2.13.2] - 2026-11-29

- 사용자 메뉴의 수업은 교사가 구성한 차시와 활동 순서를 보여 줍니다. 학생의 활동 링크와 교사용 관리 링크를 구분하며, 순서에 넣지 않은 문제는 활동 단계로 표시하지 않습니다. 기존 수업에 저장된 문제, 공개 시간 및 제출 기록은 그대로 둡니다.
- 수업 활동 선택기에서 종류 목록으로 돌아갈 수 있습니다. 계층형 탐색을 제공하는 읽기자료 버전과 함께 사용하면 주제부터 필요한 자료를 찾아 연결할 수 있습니다.

## [2.13.1] - 2026-11-28

- 로그인하기 전 보던 성적표·레슨·실습의 허용된 조회 조건을 복원하고, 하위 경로 설치에서도 복귀 주소가 두 번 변환되지 않도록 했습니다. 접근 권한은 도착 화면에서 다시 검사합니다.
- 커뮤니티 메뉴는 쪽지 전담 역할을 포함해 실제로 허용된 화면으로 연결합니다. 채점 DB가 설정되지 않으면 내 학습과 문제 목록에 안내를 표시하며, 제출 결과만 볼 수 있는 역할에는 판정만 표시합니다.

## [2.13.0] - 2026-11-28

- 2.12.2 대비: 시스템 콘솔에서 플러그인 데이터를 선택해 암호화 파일로 내려받고, 같은 사이트에서 미리보기와 확인을 거쳐 복구할 수 있습니다. 서버용 전체 백업·복구 절차는 별도입니다.
- 수업 자료 선택기에서 접근 가능한 뒤쪽 후보를 계속 찾을 수 있고, 자료 없음·선택 권한 없음·조회 실패를 구분합니다. 기존 자료 참조와 정렬 순서는 유지합니다.
- Judge DB 미설정 시 공통 메뉴를 표시하다 그룹 성적표 전체가 중단되던 오류를 수정했습니다. 그룹별 권한과 성적 공개 기준은 바뀌지 않습니다.
- 홈·수업·그룹 요청에서도 미리 만들던 문제 화면 및 명령 처리기를 실제 해당 경로를 실행할 때 생성합니다. 다른 사용자의 화면이나 성적을 공유 캐시에 저장하지 않습니다.
- 자료 종류·페이지를 바꿀 때 키보드 초점을 유지하고 동명 자료와 권한 안내를 구분합니다. 모바일 제출 현황에서 날짜 필터 때문에 문서 전체가 가로로 넘치던 문제를 수정했습니다.

## [2.11.2] - 2026-11-28

- 그룹 성적표에서 페이지당 학생 수를 10·20·30·40·50·100명 중 선택할 수 있습니다. 기본값은 20명이며, CSV 범위와 성적 공개 기준은 유지합니다.

## [2.11.1] - 2026-11-27

- 그룹 성적표에서 배포별로 학생 결과를 모아 뒤쪽 평가가 누락되지 않게 하고, 교사에게 저장·확정 점수를 표시합니다. 학생 점수 공개 기준과 제출 현황의 점수 비공개 정책은 유지합니다.

## [2.11.0] - 2026-11-27

- 수업 수정 화면에서 차시 구분·문제 묶음·활동·결과 확인을 배열해 한 번에 저장합니다. 기존 문제 공개 기간, 제출 이력, 비활성 애드온의 연결 순서는 유지합니다.
- 그룹 제출 현황은 성적을 제외한 응답만 사용합니다. 교사용 성적표와 Excel 내려받기는 담당 그룹의 별도 탭에서 엽니다.
- 학생 홈에 본인의 평가·제출 일정을 표시하고, 교사 홈에서는 같은 그룹·배포의 학생별 할 일을 마감별로 묶습니다.

## [2.10.1] - 2026-11-27

- 설치 검사에서 이전 테이블 후보의 키·소유 표식을 일괄 조회한다. 미완료 상태는 정상으로 캐시하지 않으며, WordPress 사이트 건강 정보에서 설치 모드를 실시간 확인할 수 있다.
- 학생 홈은 선택형 `view=today`로 상태와 마감만 요청한다. 기존 제공자, 과제 표본, 성적표, 공개·권한 정책은 그대로이며 DB 스키마와 Addon API 버전은 바뀌지 않는다.

## [2.10.0] - 2026-11-27

- 기존 수업 문제와 일정에 선택형 자료 구성을 추가합니다. 수업에는 원본 참조와 순서만 저장합니다.
- 그룹별 평가와 마감을 학생과 담당 교사의 화면에서 확인할 수 있습니다. 학생 점수 공개는 평가 원본의 정책을 따릅니다.
- 애드온 API 1.15에 선택형 수업 활동·평가 조회 인터페이스를 추가했습니다. 다른 애드온 설치를 요구하지 않습니다.

## [2.9.2] - 2026-11-26

- 교사용 평가 목록, 단계 메뉴와 배포 확인 창에 공통 스타일을 추가했다. 배포 권한과 학생 결과 공개 정책은 그대로 유지한다.

## [2.9.1] - 2026-11-26

Assignments target groups. Addon API version unchanged.

- `RealAddonContextGateway::listTeachingContexts()` and `listLearningContexts()` now return groups (student cohorts, `group`) first, then classes (`class`), each by ascending ID. Cursors are still looked up by context ID, so paging stays consistent in the new order.
- `class` stays accepted everywhere in the API only so assignments, evaluations and activities created earlier keep working; new ones should target `group`. A 수업 is a lesson problem bundle, not a cohort.
- Docs: `docs/addon-api-1.4.md` and `docs/addon-api-1.6.md` examples use `group` / `group:12`; `docs/addon-api-1.14.md` adds the "배정 대상은 그룹" note.
- Tests: groups-first order and paging in `tests/Contract/addon-i05-runtime.php`; learning-context paging expectations updated in `tests/Contract/addon-i06-context.php`.

## [2.9.0] - 2026-11-26

D-014 phase 3 (`docs/d-014-roles.html` screen 4, "한 번에 정리해 옮기기"). Addon API version unchanged.

- New site-operator-only wizard 사용자 › 역할과 권한 › 한 번에 정리해 옮기기 (`/oj-console/roles/migrate`, route `console.roles.migrate`, `oj_manage_schools`), opened from the 운영 역할 tab and from the built-in role leftover notice. Upgrades change nothing; the operator starts it, and nothing changes until the final 적용.
- Step 1 추천 역할 확인: shows whether a role made from the 교사 / 학교 운영 담당 template exists (template origin; the most recently updated one when several). 견본으로 만들기 creates it with the template's name and capabilities through `CustomRoleService` (change-logged); the editor opens in a new tab for adjustments. Proceeding needs both roles or an explicit skip.
- Step 2 사람별 미리보기 (50 per page): everyone holding a built-in job role, an operator role or a school teacher/admin membership; plain learners are not listed and administrators/site operators are shown apart as 그대로 유지. Recommendation: 학교 운영 담당 for school admins, else 교사 for school teachers or holders of the class/group/contest/problem/test-data job roles, else 변경 없음 (a skipped template is never recommended). Per person: 추천대로 / another operator role / 변경 없음, with the capability diff of the plan — lost in red, gained in green — computed from roles, the school admin appointment and single-user grants after the built-in role addon cleanup, so it matches the real effective result.
- Plan per person: add the chosen role, remove the built-in job roles whose defined capabilities it fully covers, keep the others. Step 3 확인 필요 lists the uncovered built-in roles (남기기 or 빼기) and every lost capability; addon levels held only through built-in roles can be kept only by adding them to the target operator role (editor link) or accepted as lost, with a required confirmation. No transition roles are created.
- Step 4 적용: counts of people changed, roles added/removed, capabilities lost/gained and built-in roles to clean. Applying recomputes everything; when any person's plan differs from what was confirmed (roles, memberships, role capabilities, new or removed people) nothing is applied and the page lists who changed and asks for 다시 확인. Otherwise roles are updated through `UserRoleService::assign` (same assignment policy; refused people are reported), then `BuiltInRoleAddonCleanup::strip` runs for all built-in roles. One change-log row per changed person (before/after roles, lost and gained capabilities, no individual notices; new `ChangeLogService::recordSiteQuietly()`) plus one summary row that notifies the other site operators. A result page shows the counts with links back; running the wizard again shows nothing pending for people already moved.
- Plan state lives server-side in an owner-bound encrypted form draft (`FormDraftStore`, 6 hours, a new reference per saved step, the old one discarded). Posted data are only choices; capability lists are never read from the request. Actions `oj_role_migration_template`, `oj_role_migration_save`, `oj_role_migration_apply` check the nonce and `oj_manage_schools`.
- Narrow screens stack the preview table rows (`.ojp-role-addon-table`); step indicator, diff colours and decision cards use the console tokens in light and dark mode.
- Tests: `tests/Unit/d014-role-migration.php`; route count 178, action count 165.
- WordPress capabilities the platform never checks (`read`, `upload_files`, carried by some built-in job roles) do not keep a built-in role from being covered and are not listed as lost.

## [2.8.0] - 2026-11-26

D-014 phase 2 (`docs/d-014-roles.html` screen 3 and decision 2). Addon API version unchanged.

- 학교 운영 담당 template now includes school-scoped submission management, detail/code viewing and rejudge (not delete), matching the design. Roles already created from it in 2.7.0 are not changed automatically.

- 사용자 › 권한 (`/oj-console/users/{user_id}/permissions`, new route `console.users.permissions`; a 권한 button on the user detail page and 실제 권한 보기 on the role page): every OJ capability and addon level the person actually has, grouped like the role editor. Each row lists where it comes from — every role that grants it (custom roles, built-in job roles, 관리자/학습자), "학교 관리자 지정 (학교명)" for what `SchoolAdminCapabilities` implies, "개별 지정" for single-user grants — and where it applies: the person's school names for school-scoped capabilities (모든 학교 for site operators), 사이트 전체 for site-wide ones. The person's roles and school memberships (학교명 + 관리자/교사/학생) are shown at the top; turned-off features and addons are marked 꺼짐. Read-only, open to `oj_manage_users`, `oj_manage_roles` and `oj_manage_schools` holders for people within their reach (same rule as the user detail page). Rows stack on narrow screens.
- School page: when assigning members as 교사 or 학교 관리자, "역할도 함께 부여" (checked by default) adds an operator-made role in the same step — by default the role made from the 교사 / 학교 운영 담당 template (template origin; the most recently updated one when several). Without such a role the checkbox is disabled with a 견본으로 역할 만들기 link. The role is added next to the person's other roles (`UserRoleService::addRole`, same school-scoped assignment policy); site operators may grant with any assignment, others only for teachers with `oj_manage_roles`. The request is refused before anyone is assigned when the role or the actor is not allowed. Grants are written to the school's change log (`school-role:<role>`). Students get no role; removing someone from a school keeps their roles (the page and message say so).
- Decision 2 — submissions are school-scoped: 제출 관리 (list and view), 재채점, 삭제 and the global path of 제출 상세·코드 보기 apply only to submissions of the actor's schools; site operators (`oj_manage_schools`) keep every submission. A submission's school is its contest's (contest_settings), else its class's when made in a class (submission_contexts → classes), else its problem's (problem_ownerships; no row = default school). Class/contest staff access and own submissions are unchanged. The global list filters in the judge query itself (`SubmissionSearch::schools()` → `SubmissionSchoolFilter::sqlCondition()`: contest ids, problem ids and class-context submission ids resolved from the platform DB in one query each and written into the SQL as integers), so counts and pages stay exact; single view, rejudge and delete (including selected-many rejudge on class/contest pages) check each submission's school in one batched lookup per kind. Someone who belongs to every school in use — every user of a site with only the default school — is not limited, so such sites behave as before. The 제출 관리 page says when the list is limited.
- Role editor: the 제출 group's scope is now 학교 (제출 설정 관리 stays 사이트 전체).
- Tests: `tests/Unit/d014-user-permissions.php`, `tests/Unit/d014-submission-school-scope.php`; route count 177.

## [2.7.0] - 2026-11-25

D-014 phase 1 — "역할은 직무, 권한은 기능" (`docs/d-014-roles.html`). Addon API version unchanged.

- Operator-made roles: site operators (`oj_manage_schools`) create, edit and delete roles at 사용자 › 역할과 권한 (`/oj-console/roles`, editor `/oj-console/roles/edit?role=<key>` or `?template=<key>`). A role has a name, a short description, chosen OJ capabilities and, per addon, 참여 plus a teacher level (없음/운영/관리). Each is a real WordPress role `ojr_<slug>`; description, template origin and created/updated by and at are kept in the option `oj_platform_custom_roles`. The role's capabilities are `read` + the chosen OJ capabilities + the addon capabilities of the chosen levels, and `oj_access_console` is added automatically when the role has any OJ capability or any 운영/관리 level. `oj_manage_schools` cannot be put in a role (site operators stay administrators). A role that people still hold cannot be deleted; the message gives the count.
- Templates (config `config/role-templates.php`, reused by later phases): 교사 (console, classes, own groups, contests, problem authoring with test data, problem books and quizzes, hidden problems; 운영 for every addon with a teacher level) and 학교 운영 담당 (교사 + school-scoped user management and registration approval). A template only pre-fills the editor; nothing is created until the operator saves. 학생 (subscriber) and 사이트 운영자 (administrator) are shown as fixed entries.
- Scope labels: every OJ capability group and addon level shows 학교 or 사이트 전체 (submissions stay 사이트 전체 in this phase; addon 참여/운영 = 학교, 관리 = 사이트 전체). Sensitive and irreversible capabilities are marked. Capability groups whose platform feature is turned off and addons that are turned off are shown greyed as 꺼짐.
- Built-in job roles are locked to their meaning: the addon permission table offers only administrator, subscriber and custom roles, and the custom role save refuses the 17 built-in roles. Addon capabilities left on built-in roles are removed: on the first boot of 2.7.0 from every built-in role nobody holds (one change-log row each, recorded as 플랫폼 (자동)); built-in roles that people still hold are listed in a notice on the roles page (addon levels, holders with login and school) with an operator-only 정리 button (`oj_cleanup_builtin_role_addons`) after those people get a proper role. 역할 동기화 applies the same rule and never touches custom roles, administrator or subscriber. No transition roles are created.
- Decision 3: defining roles and saving addon levels (`oj_save_custom_role`, `oj_delete_custom_role`, `oj_save_addon_capability_assignments`, `oj_cleanup_addon_capability_grants`) now require `oj_manage_schools`. `oj_manage_roles` holders keep assigning roles — now including custom roles — to users of their own schools.
- Addon lifecycle: when an addon plugin is deleted (WordPress `deleted_plugin`, successful deletions only), the platform removes that addon's capabilities from every role and single user once and records it; a reinstall starts with no grants. The plugin file → addon → capability mapping is remembered while the addon is registered (option `oj_platform_addon_capability_ledger`). A deactivated addon keeps its grants (turning it on restores them); saving a role keeps them, and the "화면 밖 애드온 권한" cleanup no longer counts them.
- Role create/edit/delete, addon level saves and built-in role cleanups are written to the change log with before/after capability lists and notify the other site operators. `ChangeLogService::recordSiteBySystem()` records platform-made changes.
- The 교사 template does not include submission detail/code viewing: a teacher sees the submissions of the classes and contests they staff through that assignment, and those two capabilities only add access together with site-wide 제출 관리.
- On narrow screens the addon level tables stack each addon's 학생 기능 and 교사 기능 vertically instead of scrolling sideways.
- The user role page and user detail list custom roles. The school page no longer says school admins manage classes, groups and contests by designation alone.

## [2.6.0] - 2026-11-24

D-013 phase 1 — several schools on one site (`docs/d-013-multi-school.html`).

- New tables `schools` and `school_members` (auth module). A user without a school row belongs to the default school, so existing sites need no backfill; the default school appears as "기본 학교" until a site operator saves its name.
- New capability `oj_manage_schools` (site operator) and console pages 사용자 › 학교 (`/oj-console/schools`, `/oj-console/schools/{school_id}`) to add, rename and close schools and assign school admins, teachers and students by login.
- Rules: a student belongs to one school (assigning moves them); teachers and school admins may belong to several schools with a role per school; the default school cannot be closed; closed schools take no new members.

D-013 phase 2 — school-scoped permissions.

- `SchoolScope` (auth contract, `AccountShellBundle::schoolScope()`): school keys per user (0 = default school, stored as NULL), school admins, site operators, shared schools, home school, and placement of newly created accounts.
- `school_id` (NULL = default school) on `learning_groups`, `classes` and `contest_settings`; set on create from the creator's school (a "학교" select appears when the creator belongs to several schools) and never changed by edits.
- Global manage capabilities (`oj_manage_groups`, `oj_manage_classes`, `oj_manage_contests`) now cover only the holder's schools; site operators cover all schools; a school admin manages everything in their school without the WordPress capability.
- Cross-school leaks closed: public/code groups, public/password classes and public contests are visible and joinable only within their school; group managers, class co-instructors, contest staff, class↔group and contest↔group links must be in the same school; school-wide group managers see submissions only from their schools.
- User management (list, search, detail, edit, roles, password reset, approval, activation) is limited to users who share a school with the actor; accounts created by non-operators (single, CSV import, group bulk import) are placed in that school.
- School admins manage the users of their own school (list, add, CSV import, edit, deactivate, password reset, approval) without a WordPress role: `SchoolAdminCapabilities` implies those core capabilities through the new `CapabilityImplication` hook in `PermissionService` (never addon capabilities), and `SchoolScope::userManagementSchoolKeysOf` limits them to their admin schools. Role, school and deleted-user management stay with site roles. Accounts a school admin creates go to the school they administer.
- Slugs stay globally unique for now (dbDelta cannot drop the old unique index; per-school slugs need a migration step).
- Problems, sharing scopes and addon settings are not school-scoped yet (phases 4–6).

D-013 phase 3 — change log and admin notices.

- New tables `change_log` (scope site/school, source, item, before/after JSON, actor, reverted change) and `admin_notifications` (recipient, change, read time).
- `SettingsService::addObserver()`: every save of an admin-facing platform setting (site, menus, home, judge DB, SMTP, AI, registration, login security, submissions, blockly, AI feedback, board, messaging, system, feature flags) is recorded by `PlatformSettingsChangeRecorder`; internal state, unchanged values and non-user saves are not. Secret settings record only that they changed.
- Admins do not block each other: other site admins (`oj_manage_schools` or `oj_manage_settings`) get a notice for site changes; `ChangeLogService::recordSchool()` notifies the school's other admins (and extra recipients such as forking teachers, phase 4).
- 운영 › 변경 기록 (`/oj-console/changes`): my notices (mark all read) and the log with a short before → after diff; site admins can revert a non-secret platform setting to its previous value, and the revert is recorded. The console header shows "변경 알림 N" when there are unread notices.
- Addon settings join the log through the addon API in phase 6.

D-013 phase 4 — school-common defaults with teacher forks.

- New tables `school_defaults` (owner, item, school, revision, value) and `teacher_variants` (owner, item, school, teacher, base revision, value, active).
- `SchoolDefaultsService` (`AccountShellBundle::schoolDefaults()`): school admins save the school default (new revision, recorded in the change log, notices to the school's other admins and every teacher using their own version); a teacher's save creates their own version forked from the current school revision and leaves the school default alone; "학교 기본값으로 돌아가기" follows the school again while keeping the teacher's version, which "이전 내 버전 다시 쓰기" restores; nothing is overwritten automatically; school admins see who forked and which keys differ.
- School admins can open 운영 › 변경 기록 for their school's changes and their notices.
- `.ojp-fork-banner` and `docs/addon-ui-kit.md` section 8 describe the status line; addons get the API in phase 6 (Addon API 1.14).

D-013 phase 5 — sharing scope, co-editors and ownership.

- New tables `content_shares` (owner, item type/id, school, creator, scope) and `content_editors`. `ContentSharingService` (`AccountShellBundle::contentSharing()`): scopes 나만 / 학교 내부 / 사이트 공개 (new items: 학교 내부); only the creator and co-editors they name (same school) edit; site-shared items can be opened and copied by every school; school admins transfer ownership (one item or all of a leaving teacher's items), recorded in the change log with notices to both teachers. `ContentSharingPanel` renders the "공개 범위 · 편집 권한" section and posts to `oj_content_sharing_save`.
- Problems: `problem_ownerships` gains `school_id`, `share_scope`, `is_published` (NULL scope = legacy: published → 사이트 공개, hidden → 나만; no backfill). `ProblemAccessPolicy` applies scope for viewing and limits global problem capabilities to the holder's schools; collaborators and new owners must be in the problem's school; school admins may transfer ownership. `ScopedProblemGateway` is the one writer of the judge `defunct` flag: N only for published, site-shared problems, so school-internal and private problems are judged but hidden from legacy HUSTOJ pages and the site ranking. Lists filter in SQL. The edit form has a 공개 범위 select.
- Problem books and quiz bank questions: edit/delete by creator and co-editors only, visibility by scope (legacy books: members → 사이트 공개, private → 나만; legacy questions → 사이트 공개); the sharing panel appears on their edit screens. The book's members/private setting is now "문제집 페이지 게시".
- Not yet: per-school ranking.

D-013 follow-up — problems in classes and contests, copying shared materials.

- Adding a problem to a class or contest now follows the sharing scope: the teacher must be able to view it, and a problem that is not 사이트 공개 must belong to the class's or contest's school (new optional port `ContextProblemLinking`, implemented by `ProblemSubmissionProvider`; `ProblemAccessPolicy::canLinkInSchool()`). Only newly added problems are checked, so problems already linked stay linked and learners still reach them through the class or contest. A default-school-only site behaves as before.
- Class and contest editors take problem numbers (there is no picker list), so the save check above is the gate; the problem book picker already lists only problems the teacher may view.
- "복제해서 내 문제집으로" / "복제해서 내 문항으로" on the read-only problem book and quiz bank screens (actions `oj_problem_book_copy`, `oj_quiz_bank_copy`): the copy belongs to the actor, is registered 학교 내부 in their home school and opens for editing with a success notice. A book copy keeps the problem list (problems the actor cannot open are left out) and starts unpublished; a question copy duplicates the question and its choices with new keys.

D-013 phase 6a — Addon API 1.14 (`docs/addon-api-1.14.md`): school features for addons.

- `OJ_PLATFORM_ADDON_API_VERSION` is 1.14.0 (platform stays 2.6.0). New optional extension `AddonSchoolRuntimeContextV1::schools(): AddonSchoolGatewayV1`; addons check `instanceof`, older addons are unaffected.
- The gateway is bound to the calling addon: the platform sets owner `addon:<namespace>` from the accepted manifest, so an addon reads and writes only its own school defaults, change records and shared items. Rejected or unknown addons get a fallback (default school, built-in values, `null` for shared items, writes refused).
- School facts (schools of a user, home school, school admin, site operator, school name, membership); `recordSiteChange()` for addon site-policy settings (notices to site admins, sensitive values kept out) and `recordSchoolChange()`.
- School defaults with teacher forks (`schoolDefault`, `teacherDefault`, save, return, restore, fork status) and `teacherDefaultBannerHtml()` rendering the `.ojp-fork-banner` with a 차이 보기 list. Its buttons post to the new action `oj_school_default_switch`, which checks the nonce, the signed-in account and school membership, toggles only the actor's own version and returns to a same-site path.
- Shared materials (`registerShared`, `sharedItem`, `canViewShared`/`canEditShared` with `null` = unregistered → the addon keeps its legacy rule, `visibleSharedIds`, `sharingPanelHtml`, `forgetShared`, `transferShared`). Signed-out visitors see only site-shared items.
- DTOs `AddonSchoolDefaultV1`, `AddonTeacherDefaultV1`, `AddonSharedItemV1`; malformed arguments throw `InvalidArgumentException`, platform refusals and failures throw `AddonSchoolExceptionV1` (`addon_access_denied` / `addon_runtime_unavailable`).
- `AddonLearnerTeachersV1::learnerTeacherIds()` (optional, implemented by the school gateway): teachers of a learner's active groups and of the classes they are enrolled in or linked to, so a teacher's own version of a school default can reach that teacher's students.

D-011 menu and navigation unification (Addon API 1.13.0, `docs/addon-api-1.13.md`).

- Remove the hidden namespace table that moved addon menus between sidebar groups. Console and public menus now appear exactly under the group the addon declares. Saved public-menu settings that still hold an addon under 에듀플레이 move to the declared group once (activity menu version 2), keeping visibility, audience, order and labels.
- Addons that require Addon API 1.13 may register only one console menu; more is rejected as `addon_console_menu_count`. Addons that accept 1.12 or older keep loading.
- Addon local navigation now goes right under the first `ojp-page-header`, the same place and markup (`ojp-local-nav-bar`) as platform pages; the current segment uses `aria-current="page"` on both.
- Pages inside one item mark their tabs or steps with `data-ojp-item-nav`; the shell then omits the list segments, so a page never stacks two navigation rows. Class, group, contest and test-data tabs use it.
- Platform task buttons (추가, 글쓰기) join the page header's action area instead of the segment row.
- The narrow-screen admin drawer opens from the left. Immersive pages fold the sidebar into a 60px icon rail instead of hiding it; it can be expanded for that page only. `wide` pages now really widen the console.
- An addon with one console menu keeps it highlighted on every console page, including item pages that are not local-nav segments (edit, new).
- Add `.ojp-back-link` for the link back to a list above an item's title.
- `docs/addon-ui-kit.md` section 3 states the sidebar groups, local navigation, item navigation and side panel rules.

D-012 addon permissions: granted only on the addon permission screen.

- Super admins no longer bypass addon capabilities (`oj_addon_*`); core capabilities are unchanged. Platform pages and an addon's own checks now agree for administrators.
- The addon permission screen works per role: for each addon choose 참여 (learner capabilities) and a teacher level, 운영 (educator capabilities) or 관리 (operator capabilities, includes 운영). Every declared capability belongs to exactly one level by its audience, so every addon capability can be granted there. The learner role (subscriber) can only get 참여. A role holding a set that matches no level is marked 일부만 부여됨; saving normalises it.
- Addon capabilities held outside the screen (unlisted roles, single users, addons no longer accepted) are listed with a 모두 회수 action (`oj_cleanup_addon_capability_grants`).
- One-time conversion on the first boot after upgrading: the administrator role gets every capability of the addons that were already installed, replacing the old bypass with a visible grant. Fresh installs and addons installed later get nothing; a boot without addons writes nothing.

## [2.5.31] - 2026-11-24

- Addon API 1.12.0: `AddonAiTaskRequestV1` accepts optional images (`mime`, base64 `data`; at most 4, 6 MB each, 12 MB total, validated without regex on large payloads). Existing callers and 1.11 addons are unchanged.
- `AiTaskRequest` carries the images and the runtime gateway includes their hash in the request fingerprint. The prompt factory attaches them to the last user message.
- Provider clients send images as Ollama `images`, OpenAI-compatible `image_url` content parts and Gemini `inline_data`.
- Contract tests cover the new parameter, limits and invalid data.

## [2.5.30] - 2026-11-23

- Typeset LaTeX in completed learning chat answers with the bundled MathJax and its existing safe configuration (`$...$`, `$$...$$`, `\(...\)`, `\[...\]`). Math is kept out of Markdown parsing; code, streamed partial text and learner messages are not typeset.
- The MathJax loader exposes `ojpTypesetLatex` and `ojpClearLatex` for content added after page load.
- Learning chat instructions ask for LaTeX math in the same notation as problem statements.

## [2.5.29] - 2026-11-23

- Render learning chat answers as Markdown: headings, emphasis, inline and fenced code, nested lists, quotes, rules, tables and http(s) links. Rendering builds DOM nodes only, so raw HTML and non-http links stay literal text; learner messages stay plain text.
- Add browser regression checks for the rendered elements, unsafe links and layout in light, dark and mobile views.

## [2.5.28] - 2026-11-22

- Normalize learner display labels to the Addon API's length and single-line limits so a long or decorated name cannot block the entire assignment roster.
- Preserve original user names, group membership and permission checks; add regression coverage for long Unicode labels and roster pagination.

## [2.5.27] - 2026-11-22

- Keep screen-connection diagnostics and the student preview shortcut out of the floating chat. The authorized preview remains in AI feedback settings.
- Streamline the message composer and completed replies without changing screen access rules or consent for sending drafts.

## [2.5.26] - 2026-11-22

- Resolve add-on learning chat context with the requesting student's identity and restore the original user after lookup.
- Apply the administrator's list-field exclusions to add-on catalog context.

## [2.5.25] - 2026-11-22

- Connect authenticated learning chat to site navigation, public home notices and visible problem lists.
- Resolve public class problems against class admission and assessment rules, including public I/O examples.
- Add administrator page exclusions, field exclusions and a student-perspective screen preview.

## [2.5.24] - 2026-11-21

- Add optional Addon API 1.11 workspace snapshots without changing existing V1 signatures.
  Read only declared fields after explicit learner selection; recheck access and evidence
  hashes for queued work. Keep image data, secrets and hidden assessment material excluded.
- Connect learning addon documents and selected workspaces through the public API;
  preserve stage visibility, actor ownership and unavailable-screen notices.
- Cancel a delayed workspace capture if consent changes, the selected provider changes,
  the chat closes or the request has already been superseded.
- Bind addon screen evidence to its URL and keep old page conversations out of new
  model requests on unsupported screens, without deleting the learner's transcript.

## [2.5.23] - 2026-11-21

- Add optional Addon API 1.10 current-page chat providers without changing any
  1.9 interface signatures. Validate accepted addon/page ownership, page capability,
  resource and actor ownership before bounded text/code evidence is used; bind
  queued requests to evidence hashes and recheck access at execution.
- Add a declarative browser context marker and debounced context-change event.
  Send identifiers only through the existing authenticated chat action; never
  scrape whole DOMs or infer addon resource IDs as native judge problem IDs.
- State explicitly when current-page evidence is not connected. Keep that notice
  visible independently of old request status, ignore problem/submission query IDs
  on unconnected addon screens, and never substitute another problem's history for
  current evidence. Return a local notice for common missing-screen questions;
  preserve general syntax help, pasted code and explicitly requested past dialogue.
  Keep visible conversation history and existing public Addon API signatures unchanged.
- Bound learning-chat prompts before inference, reserving the full configured
  response allowance and 512 sizing units in Ollama's context window. Keep only
  whole recent turns that fit, up to six turns and an 8,192-unit input estimate;
  preserve current questions, authorized evidence and visible/archived history.
  Reject oversized mandatory input safely without inference or summarization
  calls. The local sizing heuristic is not a tokenizer or billable usage count.
  Do not automatically increase provider context allocation or alter addon APIs.
- Classify Ollama context-overflow errors consistently in streaming and ordinary
  chat requests, including nested errors. Keep raw provider bodies private and
  include HTTP 400 in otherwise unclassified bad-request guidance.
- If Ollama reports a length stop below the configured output allowance, direct
  operators to the combined input/history/output context window rather than
  incorrectly claiming that the output allowance alone was exhausted.
- Retry a confirmed context overflow once before any text arrives, omitting
  all previous turns after the proactive selection. Preserve the
  current question, authorized evidence, policy and visible conversation history;
  show a notice when older model context was omitted. Never retry unrelated
  rejections or a request that already produced a text fragment.

## [2.5.22] - 2026-11-21

- Deliver generated chat content to the browser over authenticated, nonce-protected
  NDJSON streams instead of relying on half-second AJAX polling. Bound each connection
  to fifteen seconds and one current request/session; preserve jobs across disconnects
  and fall back to status polling without resending the AI question.
- Add distinct bot and display-name initial profiles, sender labels, chat bubbles and
  an immediate outgoing message with a typing indicator. Keep existing message rows
  stable during generation and retain navigation, archives and keyboard behavior.
- Avoid unchanged private-state file rewrites and repeated job queries for progress
  frames. Keep the public Addon API, model assignments and source approval unchanged.

## [2.5.21] - 2026-11-21

- Continue one private per-user learning-chat conversation across site pages,
  including in-progress replies, instead of replacing problem-scoped history.
- Keep current authorized page evidence separate from historical question labels;
  preserve original queued-job context and avoid retrying on an unrelated problem.
  Keep automatic repeated-error feedback history within its own problem/class.
- Restore open state, unsent question and scroll in tab-local, account-scoped state.
  Do not store responses or page/source evidence there or carry code-inclusion consent.
- Migrate remaining old history, retain up to sixty visible turns within the private
  byte limit, and send only six recent turns to the model. Preserve account isolation
  and document additive internal metadata without changing Addon API 1.9.
- Use an uninterrupted bubble conversation without per-message problem headings.
  Archive on logout, a new authentication session or inactivity; never replay archives
  as model context. Preserve a session on renewal of the same authentication cookie.
- Add read-only history and a new-chat command. Bound archives to ten sessions,
  thirty days and 2MB per user, and erase them with the account. Passive polling does
  not extend inactivity; browser drafts restore only after server session validation.

## [2.5.20] - 2026-11-21

- Send learning-chat questions with Enter and insert a newline with Shift+Enter.
  Keep IME composition, held keys, empty input and pending requests from sending.
- Suppress known inline thought tags and internal system-review tails before live
  chat state or conversation history is exposed. Preserve fenced code examples,
  sanitize older assistant messages on read and report review-only responses.
- Reinforce final-answer-only chat guidance without applying feedback JSON rules.
  Preserve Addon API 1.9, source authorization and existing task assignments.

## [2.5.19] - 2026-11-21

- Add opt-in learning chat and configurable repeated-incorrect-attempt assistance.
  Use an independently candidate-tested `learning_chat` AI profile assignment.
- Keep authorized problem/own-source context separate from private tests and other
  students. Bound recent code samples and reuse saved learner-level snapshots.
- Dispatch a FIFO interactive job lane immediately with cron recovery; deduplicate
  per-user questions, support cancellation/retry and expire private conversation data.
- Separate free-text chat from structured feedback validation. Stream native Ollama,
  OpenAI-compatible and Gemini text to private live state during transfer, and show
  actual in-progress content in the browser without waiting for answer completion.
- Add an administrator-controlled current-problem solution policy (default on).
  Apply it as a trusted system instruction; allow ordinary syntax/code examples.
  The policy is not a guarantee that a model will never disclose a solution.
- Keep automatic repeated-error feedback on the existing submission-feedback model
  assignment and structured validation. Do not switch providers after text is visible.
- Ground chat diagnostics in authorized problem/source/error evidence. Teach syntax,
  functions and algorithms with relevant standalone examples and explained behavior;
  request missing evidence instead of inventing precision or formatting requirements.
- Adapt explanation depth only to classified/reliable learner levels. Keep ordinary
  concept teaching available with the solution restriction on; separate clean learning
  examples from adversarial browser fixtures and test prompt instructions explicitly.
- Expose a persistent circular chat launcher across authenticated public and console
  shells independently of repeated-error notices. Fall back to labeled general chat
  when page evidence is unavailable; never import contest or administrative sources.
  Wait for context resolution before enabling send and retain server authorization.
- Preserve Addon API 1.9 and existing task assignments, output contracts and defaults.

## [2.5.18] - 2026-11-20

- Split activity navigation into Eduplay (games and concept experiences) and
  Practice (coding, ML, PRIMM, network, logic and OS labs) in public and console
  menus. Put reading materials under Classes and retain Physical Computing.
- Adapt known legacy addon menu declarations without requiring addon updates.
  Preserve visibility, permissions and customized item settings; retain manual
  placement after the new menu settings are saved. Group mobile More entries.
- Close mobile console navigation with Escape and restore focus to its opener.
- Add the optional `practice` menu anchor without changing Addon API 1.9
  signatures, routes or database schema.

## [2.5.17] - 2026-11-20

- Mark only the most specific matching child as the current public menu item.
  Keep nested problem/detail routes associated with the closest matching menu,
  including mobile navigation, without marking its base sibling as current too.
- Preserve external-link handling, segment boundaries, query normalization,
  public Addon API 1.9 and the database schema.

## [2.5.16] - 2026-11-20

- Add a dedicated Physical Computing primary category in public and console
  navigation. Hide the category when no accessible addon child exists.
- Move only the physical computing addon's legacy problem/class entries into
  that category, preserving configured visibility, order and custom labels.
  Correct its legacy assessment landing route to the objective problem list.
- Preserve the existing custom primary entry allowance. Public Addon API 1.9
  and database schema are unchanged.

## [2.5.15] - 2026-11-19

- Review and publish all manageable quiz drafts across list pages with one
  confirmation, an owner-bound snapshot, queued per-item progress and stale-state
  checks. Preserve existing revisions, attempts and problem data.
- Keep the public Addon API and database schema unchanged.
- Support dollar-delimited inline LaTeX alongside existing delimiters, preserve
  escaped dollars and code examples, and contain long formulas on small screens.

## [2.5.14] - 2026-11-19

- Render rich-text choices with the common sanitized content renderer in quiz
  attempts and single-choice results, instead of displaying HTML tags literally.
- Preserve plain-text choices, escaped code examples, result visibility policies,
  published question content and existing learner attempts.

## [2.5.13] - 2026-11-19

- Add selected draft publication with per-item review, explicit confirmation,
  distinct nonce checks, item-specific outcomes and publication audit events.
- Publish stored drafts atomically under revision and problem-number locks;
  reject stale selections and skip content already published, including checks
  for short-answer changes not represented by legacy content hashes.
- Preserve previous revisions, learner attempts, programming problems, samples
  and judge data. Keep the public Addon API and database schema unchanged.

## [2.5.12] - 2026-11-19

- Add selected quiz deletion with a separate review/confirmation step, safe
  draft-only default, per-problem authorization and concurrent-edit protection.
- Allow whole-quiz removal only without any attempts; retain programming
  problems, samples, judge data, question banks and protected attempt history.
- Record deletion audit events and show item-specific outcomes. Preserve the
  public Addon API and database schema.

## [2.5.11] - 2026-11-19

- Add quiz XML upload, owner-bound preview, item selection, draft-only import,
  sample download and manager-only export for all three existing question types.
- Validate permissions, answer schemas, UTF-8 and resource limits; reject DTDs,
  stale previews and concurrent edits with an atomic repository state check.
- Preserve published revisions, learner attempts, existing problem XML and the
  public Addon API. Document the versioned OJquizzes XML format.

## [2.5.10] - 2026-11-19

- Add a two-level problem category console with start-derived number ranges,
  revision-checked editing, range validation and number-based classification.
- Support multiple start-derived ranges in one category. Merge adjacent ranges,
  preserve gaps, and share their exact union across allocation, filters and XML.
  Preserve single-range storage and XML compatibility.
- Allocate new problems after the last number in the selected category under
  the existing creation locks. Reserve child ranges and reject exhausted ranges.
- Add public/console category filters and retain their scope for bulk metadata
  generation. Keep existing problem numbers and judge references unchanged.
- Round-trip optional category paths in XML metadata; preserve imports without
  categories and the existing public Addon API and judge schema.

## [2.5.9] - 2026-11-03

- Add optional Addon API 1.9 typed providers to native problem lists and class
  pages. Keep addon IDs, grading, source and database ownership separate from
  programming judge data.
- Add accessible problem type navigation and bounded provider cursors; selecting
  an addon type skips native programming COUNT/OFFSET/metadata queries.
- Associate addon detail pages with native problem/class navigation, retaining
  permission-aware fallback menus for addon-only console teachers.
- Preserve class authorization and existing performance-mode visibility on new
  sections. Validate own registered routes, escape metadata, isolate failures
  and cap synchronous providers at four.

## [2.5.8] - 2026-11-02

- Add read-only account protection diagnostics to authorized user detail views
  and rejected user/group password resets, showing blocked capability keys,
  lookup/filter/catalog failures, safe exception categories and source locations.
- Preserve account protection, actor permissions, group scope and nonce checks.
  Do not expose passwords, raw exception messages, absolute paths or call stacks.
- Keep existing result codes and public Addon API methods unchanged; add an
  optional diagnostic snapshot to the internal authorized-reset result contract.
- Verify read-only behavior, sensitive-data redaction, module boundaries and
  responsive diagnostic details on desktop and mobile layouts.

## [2.5.7] - 2026-11-02

- Classify learner capabilities from accepted addon manifests consistently in
  user management and password resets, including combined grants from multiple
  addons, without requiring a separate exception filter from every addon.
- Preserve administrator, superadmin, educator/operator, unknown capability,
  registration validation, actor permission, group scope and nonce protections.
  Keep existing explicit learner filters compatible and actual grants unchanged.
- Add user-list and group reset regressions for the twelve combined learner
  grants observed in production, mixed privileged grants and result privacy.

## [2.5.6] - 2026-11-02

- Let OJ user managers reset ordinary learner passwords without requiring
  WordPress-wide user editing permission. Keep privileged targets protected.
- Distinguish missing accounts or profiles, pending or suspended accounts,
  protected targets, insufficient actor permissions and password write failures
  in user/group reset results and audit records without storing passwords.
- Add action-level authorization, session revocation, password-change and
  hidden-result regressions plus Code Arena learner grant integration checks.

## [2.5.5] - 2026-10-28

- Serialize request limit counters, transient expiry and reset indexes with a
  short database-scoped named lock to avoid concurrent WordPress option writes.
  Keep login, submission and messaging limits unchanged; fail closed on storage
  or lock errors and always release the lock.
- Repair missing database transient expiry without resetting existing counts,
  including counters already at their limit. Preserve fixed-window reset times.
  Verify both the stored count and expiry after writes.
- Add concurrency, missing-expiry, full-budget and storage-failure regressions;
  validate the change in a separate Oracle MySQL 8.0.46 WordPress instance.

## [2.5.4] - 2026-10-27

- Show published, enabled quizzes in problem headers and a linked quiz section.
  Hide draft, disabled and feature-disabled quizzes without exposing answers.
- Preserve class and contest access context through quiz details, attempts,
  submissions, results and statistics, with links back to the original problem.
  Recheck context permissions and retain existing per-problem attempt limits.
- Keep mobile submission buttons on their own row when quiz links are present.
  Defer quiz feature checks until problem loading so boot remains read-free.

## [2.5.3] - 2026-10-27

- Replace the completion language key input with a supported-language selector.
  Preserve existing aliases and schema hashes when the selection is unchanged.
- Separate quiz draft saves from question-bank import and export forms so
  create, save and publish buttons retain their correct form and nonce.
- Disable inactive question inputs during validation and submission, honor
  hidden quiz panels in CSS, and keep question type headings synchronized.
  Preserve choice contents when switching between choice and short answers.

## [2.5.2] - 2026-10-27

- Allow empty input descriptions and sample inputs in AI-generated problems
  that require no input, while rejecting missing keys and non-string values.
- Send a shared mode-specific authoring output schema with generation and
  title probe requests without changing queued input hashes or Addon API 1.8.
- Identify the rejected draft field and distinguish missing values, incorrect
  types, empty required content, invalid encoding and excessive byte lengths
  without exposing raw model output. Preserve sample whitespace and explicit
  review before saving any problem.

## [2.5.1] - 2026-10-26

- Add independent, enabled-by-default code copy/cut and paste settings for
  submission editors, including Ace, completion inputs and native fallbacks.
  These are browser editing restrictions, not a source-origin security check.
- Use fixed per-user messaging rate windows without extending expiry on
  retries. Validate recipients and message contents before counting attempts,
  and keep expected input or quota rejections out of system failure records.
- Explain known failures with curated operation, cause, next action and error
  codes in system status and logs. Restrict technical locations to system
  managers, preserve tracking IDs and omit credentials, raw exception messages
  and submitted source. Mark unknown causes without guessing.

## [2.5.0] - 2026-10-26

- Cache successful runtime setup inspections for up to five minutes, bound to
  the platform version, installation state and complete schema definitions.
  Keep setup actions and environment readiness checks live.
- Read learner class and group membership in batches and aggregate first
  accepted submission times in SQL instead of repeatedly paging submissions.
- Add optional Addon API 1.8 problem-only and latest-submission projections;
  preserve existing default behavior and source visibility checks.
- Keep addons independently deployable through the public Platform API.

## [2.4.4] - 2026-10-26

- Hide the reverse dependency notice only in OJ Platform's WordPress plugin
  list row. Keep addon dependency declarations and activation, deactivation
  and deletion protections unchanged.

## [2.4.3] - 2026-10-25

- Add optional Addon API 1.7 submission draft handoffs. Authorized addons can
  prepare the learner's source and language in the existing submission form
  without putting source in the URL or creating an official submission.
- Keep draft handoffs encrypted on the server with a short lifetime and bind
  them to the current learner, problem and class or group. Recheck access and
  submission policies when opening the form; the learner submits explicitly.

## [2.4.2] - 2026-10-25

- Include an optional current-learner summary ID baseline in learning-check
  lookups so PRIMM can connect a new submission without asking students to copy
  its number. Keep hidden source, feedback and contest policies intact, and
  distinguish a first submission from an older source-hidden result.

## [2.4.1] - 2026-10-25

- Add a separate AI profile from an existing connection without exposing its
  stored credential or changing the original profile and task assignments.
  Probe only the new profile's selected tasks to avoid the combined interactive
  test budget when adding PRIMM to a connection with many existing tasks.
- Preserve candidate proof, revision and credential destination checks and
  reject copying over an existing profile key.

## [2.4.0] - 2026-10-25

- Add optional Addon API 1.6 learner practice contracts. Recheck membership and
  bind private execution tickets to the current addon, learner and immutable
  material, keeping staff execution permissions and official scores separate.
- Persist AI request results and uncertain outcomes so retries cannot silently
  repeat a potentially billed provider call.
- Admit only configured languages with a successful fixed native judge probe.
  Add execution limits, probe controls and stalled-job diagnostics to submission
  settings, with independent scheduled cleanup of native execution records.
- Emit public problem-save and class problem-assignment events for authorized
  addons to prepare learning materials after content becomes accessible.

## [2.3.25] - 2026-10-24

- Add an optional Addon API 1.5 gateway for private example code execution using
  the existing judge custom-input queue. Bind idempotent tickets to the addon and
  teacher, keep runs separate from learner scores, and require verified normal
  completion before returning an executed verdict.
- Expose bounded output and diagnostics for PRIMM example validation and repair,
  without exposing judge database access to addons.

## [2.3.24] - 2026-10-24

- Compact code ordering fragments into a single row containing the position,
  drag handle, code and movement controls. Remove display-only trailing newlines
  without changing the registered source or submitted block IDs.
- Keep multiline fragments at their natural height. Add insertion indicators
  and touch handle dragging while preserving keyboard movement and drafts.

## [2.3.23] - 2026-10-24

- Add code ordering as a native problem entry mode. Teachers provide complete
  code; learners reorder all fragments once while their contents and indentation
  remain fixed. Reconstruct the registered fragments on the server and submit
  through the existing judge service, accepting equivalent working orders.
- Preserve puzzle revisions, duplicate code fragments and multiline constructs.
  Provide drag controls, keyboard-accessible movement and scoped draft recovery.
- Expose an optional Addon API runtime gateway for authorized puzzle retrieval
  and source assembly so PRIMM and other learning addons can reuse the activity.
- Add a matching optional code-completion gateway that exposes only the public
  blank template and reconstructs learner answers through the existing source
  validation policy, without treating reconstruction as a judge verdict.

## [2.3.21] - 2026-10-24

- Mask temporary passwords in group reset results using the shared password
  result component, with private no-store responses.
- Apply consistent show/hide controls to password inputs across public and
  console pages. Re-mask on page transitions, submission and regeneration
  without changing submitted values or password generation and validation.
- Include the optional learning-check gateway changes documented below.

## [2.3.20] - 2026-10-24

- Add an optional learning-check runtime gateway for authenticated learners'
  visible problem content and their own recent submission source. Preserve
  problem, class, group, contest feedback and submission source access rules.
  Exclude hidden tests, judge wrappers, execution logs and other learners' code.
- Keep existing Addon API 1.4 runtime interfaces and constructors compatible;
  consumers detect the additional learning-check interface before using it.

## [2.3.19] - 2026-10-23

- Close native WordPress comment submission for OJ board and notice posts;
  retain comments authorized through the OJ service and ordinary WordPress posts.
- Protect administrator-managed learner names at the WordPress metadata
  boundary, including native profiles and REST. Keep authorized OJ management,
  group name updates and account anonymization in target-specific write scopes.
- Canonicalize IPv6 and mapped IPv4 AI endpoint identities, and pin approved
  addresses to the cURL connection while retaining HTTPS hostname verification.
  Require direct cURL AI connections and reject proxy paths that bypass the pin.
- Bound combined subprocess output through the final pipe drain, stage test
  data ZIPs in private temporary directories, and reject NUL-containing XML
  and non-UTF-8 XML declarations that could bypass DOCTYPE checks through
  alternate encodings.

## [2.3.18] - 2026-10-23

- Require target-specific WordPress authority when delegated user operators
  change an operational account's profile or access status. Protect every
  account with effective operational capabilities from delegated password
  resets, including through group membership.
- Keep pending accounts in the registration approval flow so access toggles
  cannot bypass approval authority, required agreements or guardian consent.
- Bind submission request reuse and background job deduplication to the actor
  so one account cannot receive another account's submission or job reference.
- Prevent caching of dynamic HTML pages, including personalized account and
  console screens. Retain existing HTML safety headers and file policies.

## [2.3.17] - 2026-10-23

- Send the native WordPress login entry to the OJ login flow before core
  authentication, including direct POST requests and reauthentication flags.
  Route recovery and registration links to their OJ screens without forwarding
  submitted credentials, and preserve valid legacy password reset links.
- Keep native login available during setup, unavailable runtime prerequisites,
  disabled OJ authentication, verified recovery mode and explicit server-side
  emergency recovery. Preserve core logout and non-login confirmation actions.
- Use a new-tab reauthentication prompt in the WordPress editor and retain
  cache and referrer policies on redirect responses. Document deployment and
  emergency access without blocking admin-post.php or the WordPress admin.

## [2.3.16] - 2026-10-23

- Add same-origin frame protection, MIME sniffing protection and a referrer
  policy to platform HTML responses, including error pages. Keep the CSP
  limited to frame ancestors so existing scripts and editors continue working.
- Prevent caching and referrer disclosure on login, password recovery, password
  reset and account transition pages while preserving their response headers.
- Document server-managed HSTS, PHP package verification, service restarts and
  the deployment checks required after a security update.

## [2.3.6] - 2026-10-15

- License OJ Platform's own code under GPL-3.0-or-later with the owner's
  authorization. Include the complete GPLv3 text and retain third-party terms.
- Add a public open-source license page and shared footer link, covering ten
  bundled components, full license texts and separately installed systems.
- Restore Feather and Babel-helper MIT notices, supplement MathJax attribution,
  and expose existing Dracula and LodePNG notices. Require the aggregate notice
  and platform license in every release ZIP.

## [2.3.5] - 2026-10-15

- Match public policy typography to the common editor: line height, paragraph,
  heading and list spacing. Ignore HTML source whitespace while preserving
  explicit line breaks and preformatted code.
- Verify editor/public computed styles in browser regression coverage.

## [2.3.4] - 2026-10-15

- Add edit links to published agreement documents. Load the latest title,
  formatted HTML body and required-consent setting into the common editor.
- Suggest a new version and publish edits without overwriting previous
  documents or consent records. Add regression coverage for safe loading.

## [2.3.3] - 2026-10-15

- Replace the handwritten rich text engine with locally bundled Jodit 4.18.1
  and DOMPurify 3.4.17. Problem fields, board/notice bodies and agreement
  documents share an icon toolbar, contextual table tools and HTML source mode.
- Preserve existing HTML, merged cells, plain-text line breaks, problem image
  upload and LaTeX insertion. Keep WordPress sanitization and existing field
  names; synchronize source-mode edits before submitting a form.
- Add browser regression coverage for responsive editing, table operations,
  undo/redo, unsafe HTML, image upload and LaTeX; pin local vendor hashes.

## [2.3.2] - 2026-10-15

- Compact agreement table tools and add direct HTML source editing.

## [2.3.1] - 2026-10-15

- The login card now contains account actions only. Legal documents remain in
  the shared site footer, removing the duplicate terms link while keeping all
  five policy documents available to guests and signed-in users.
- Administrators can configure footer copyright text, an administrator contact
  email, the existing operations notice, and up to six additional links from
  Operations > Site. Duplicate URLs are collapsed, and custom links accept only
  site-relative paths or HTTP(S) URLs.

## [2.3.0] - 2026-10-15

- Addon API 1.4.0 adds one authorized `AddonIntegrationGatewayV1` channel for
  cross-addon activities, public problems, roster-scoped accepted submissions,
  and the central privacy-management path. Addons no longer need direct access
  to another plugin's classes, routes, options, or tables.
- Addons can contribute permission-aware activity providers, authenticated
  site-wide assets, and privacy-data inventory entries. The platform validates
  missing bundles and duplicate configuration element IDs before accepting a
  manifest.
- Assignment rosters now expose separate display and management names while
  retaining numeric learner IDs. Roster revisions include authorized name
  changes without exposing email addresses or login names.
- The agreement administration screen collects addon data categories and
  retention notes for administrator review. Addons do not generate or publish
  privacy-policy wording; the site document remains centrally authored in OJ
  Platform.

## [2.2.1] - 2026-10-13

D-010 색 복원. v2 배지 규칙이 앞쪽의 톤 규칙과 같은 우선순위로 뒤에 놓여
상태 색을 모두 회색으로 덮어쓰던 문제를 고쳤습니다.

- Badges: success, danger, warning and info colours are back on
  `ojp-badge` and `ojp-status-badge`, and difficulty 1-5 have their colours
  again. The success button no longer shows white text on grey.
- Judge results get their own colours on top of the tone: 맞았습니다 green,
  틀렸습니다 red, 출력 형식 오류 ochre, 시간·메모리·출력 초과 orange, 런타임 오류
  violet, 컴파일 오류 slate, 채점 중 blue, 수동 확인 대기 amber. Final verdicts
  also carry a small dot so they do not rely on colour alone. New tokens
  `--ojp-verdict-*` exist for light and both dark schemes, and every pair
  meets 4.5:1. `JudgeResult::verdict()` and `badgeClass()` build the classes;
  submissions, judge reports, class, contest and group results, problem
  statistics and live polling all use them.
- Scoreboard: solved and attempted cells keep their colour while the row is
  hovered.

## [2.2.0] - 2026-10-13

D-010 통합 UX/UI 2단계(메뉴 재구성). 주소(Route)와 권한은 바꾸지 않았습니다.

- Console: 8 top-level groups in teacher order, with users and operations
  below a divider: 홈, 수업, 문제, 제출, 학습 활동, 커뮤니티 | 사용자, 운영.
  대회·평가 moves under 수업; 쪽지 moves under 커뮤니티; 학습지원 is renamed
  학습 활동.
- New config/console-local-nav.php folds pages that do one job into a
  single sidebar entry. The other pages show as segments under the page
  header (for example 전체 사용자 | 삭제됨). Create pages show as buttons,
  unless the page already links to them. Each page keeps its own feature
  and permission check, so the sidebar shrinks from 55 core items to 28.
- Section headings: 수업 운영 / 수업 도구 under 수업; 일반 / 연결 / 시스템 /
  애드온 under 운영. Addon menus anchored to 수업 or 운영 get the 수업 도구 or
  애드온 heading.
- Labels follow D-010: 역할과 권한, 가입과 약관, 문항 은행, 문제 도구, 주제 사전,
  채점 환경, 메일, AI, 시스템 설정, and so on. Dashboard shortcuts use the
  same names.
- Public menu: 대회·평가 is under 수업, 수업 › 수업 becomes 내 수업, 쪽지 is
  added to 커뮤니티, and 학습지원 is renamed 학습 활동. Saved menus that still
  carry an old default name follow the new one. Obsolete default roots
  (학습, 대회·평가) are dropped.

## [2.1.0] - 2026-10-13

D-010 통합 UX/UI 1단계(플랫폼 기반). Addon API 1.3.0.

- Design tokens v2 with Apple-style neutrals, type, radius, shadow and
  motion scales. The teal accent is unchanged.
- Dark mode that follows the OS, plus a light/dark/system picker in both
  account menus. Addon pages stay light unless they opt in.
- Bundle Pretendard Variable 1.3.9 (SIL OFL) as dynamic subsets.
- Console shell: breadcrumb, Ctrl/Cmd+K menu search, and sidebar section
  headings and dividers (menus gain an optional `section`).
- `data-ojp-confirm` opens an in-page sheet instead of `window.confirm`.
  Success flash notices become toasts. `window.OJP.confirm/toast` are
  available to addons.
- Public mobile tab bar no longer looks for the removed `learning` key.
- Addon API 1.3.0: `AddonConsoleLocalNavBuilderV1::consoleLocalNav()` (a separate
  interface, so existing `AddonManifestBuilderV1` test doubles keep working)
  and `AddonConsoleLocalNavItemV1`
  for in-page navigation under one menu, and
  `AddonPageResponseV1::page()` with `layout` (standard, wide, immersive)
  and `supportsDarkMode`. Pages without a menu entry keep their parent
  menu highlighted. 1.2 manifests are accepted unchanged.
- New docs: `docs/addon-ui-kit.md`.

## [2.0.26] - 2026-10-06

- Reload the submission result page once automatic polling sees a final
  result, so compile messages, judge reports and AI feedback appear without a
  manual refresh. Previously only the badge, time and memory were updated.

## [2.0.25] - 2026-10-06

- Fix runtime errors after setting a color tolerance: the settings file was
  stored 0640 for the web server group only, so the judge account could not
  read it and the SPJ failed every submission. The settings file is now stored
  0644, and the SPJ falls back to the strict default (recording
  `settings=unreadable` in the verdict, which the tab explains) instead of
  failing when it cannot read the file. Invalid content still fails loudly.
- Show "새 버전 있음" when the installed `spj.cc` differs from the grader
  bundled with the plugin, and pre-check the overwrite box so an upgrade does
  not silently keep compiling the old source.

## [2.0.24] - 2026-10-06

- Add a per-problem comparison setting for image grading. A new "비교 기준"
  step in the image grading tab stores a color tolerance (0-96, default 16)
  in `image-spj-settings.txt` next to the reference images; the SPJ reads it
  at judging time and treats an invalid file as a checker error. A rejected
  submission whose largest color difference fits the cap offers a one-click
  suggestion on an 8 step grid. Spatial radius and unmatched pixel counts stay
  fixed.

## [2.0.23] - 2026-10-06

- Explain pixel rejections in more detail: the SPJ verdict now carries the test
  case, the bounding box of differing pixels and the largest color difference,
  and keeps the latest rejected image in `_capture/<problem>.actual.png`
  (removed again when a submission is accepted). The image grading tab shows
  the reference, the last submission and a blended overlay (black means equal).

- Add image insertion to the problem editor (description, input, output and
  hint): an "이미지" toolbar button plus paste and drag-and-drop. Images
  (PNG, JPEG, GIF, WebP up to 5MB and 6000px per side, type decided from the
  bytes) are uploaded through the new `oj_problem_upload_image` AJAX action,
  limited to users who can create or edit the problem, and stored under
  `uploads/oj-platform/problem-images/` with random names. The editor asks for
  an optional alt text; problem pages scale images to the content width.

## [2.0.22] - 2026-10-05

- Make image grading rejections explainable: the SPJ records its latest verdict
  (AC, WA with reason and image sizes or unmatched pixel counts, checker error)
  in `_capture/<problem>.last.txt`, and the image grading tab shows it in plain
  words with the raw line. Recording is best effort and never changes a verdict.

## [2.0.21] - 2026-10-05

- Rework the test data screen into tabs (files, image grading, special judge,
  AI draft). The image grading tab is a guided three-step flow: install the
  grader, make the reference image (automatic capture or PNG upload), review
  registered images. Actions return to the tab they were started from.
- Answer capture no longer needs write access to the problem folder: the SPJ
  writes the candidate to a separate `_capture` folder (created once on the
  server) with readable permissions, and the platform reads, previews and
  applies it into the problem folder. The panel shows the setup commands when
  the folder is missing.

## [2.0.20] - 2026-10-05

- Add Matplotlib/turtle image grading to problem settings: forces the special
  judge and a single Python 3 language, appends hidden output wrappers, and
  installs the embedded image comparison SPJ as `spj.cc` from the test data
  screen (compile job is queued; the panel explains the pending state).
- Add reference PNG upload (stored as Base64 `.out`) and a one-shot
  "answer capture" mode: arm it, submit the model answer normally, and the SPJ
  stores the judged output PNG as a candidate to preview and apply. The SPJ
  process needs write permission on the problem data folder for this.
- Merge the submission list and rejudge pages, add an optional inline
  submission panel and a sticky submit button on problem pages, and compact
  problem list rows.

## [2.0.18] - 2026-09-23

- Omit prefix/suffix lines ending in #hidden from problem and submission pages
  on the server. Keep marked originals in the administrator editor and strip
  only the marker when composing judge source. Do not interpret markers in
  student source or completion templates; this is display control, not a
  secrecy guarantee for judge diagnostics.

## [2.0.17] - 2026-09-22

- Parse slash-separated forbidden words once for problem details and server-side
  submission checks, retaining newline compatibility. Support escaped slash
  and backslash words, ignore empty/duplicate entries, and show individual words.
  Reject overlapping matches at editable code-completion boundaries as well.
- Expose spaces, tabs and non-breaking spaces in judged output comparisons while
  preserving copied text, escaped HTML and difference highlighting. Preserve
  leading whitespace in comparison rows without an opening table pipe.

## [2.0.16] - 2026-09-20

- Show a detailed metadata bulk-approval result when any problem fails, including
  problem numbers, individual reasons, editor/draft links and approval counts.
  Preserve the full failure list even when no draft is approved; successful
  batches retain the existing redirect. Reuse the console table/notice styles.
- Log per-problem approval errors and keep unexpected infrastructure details out
  of the user-facing report. Add mixed/all-failed, expired/stale, permission,
  nonce, escaping and responsive report regressions.

## [2.0.15] - 2026-09-19

- Fix problem create/update validation counting disabled language bits as enabled
  languages. Prefix/suffix and code-completion problems now use the shared Judge
  language catalog to require exactly one allowed language, matching the editor
  checkboxes and submission handling. Multi-language plain-code problems remain
  supported; invalid selections are rejected before any write.
- Add checkbox-request save/update regressions for all supported wrapper
  languages, Python code completion, and zero/multiple-language masks. Correct
  old test fixtures that treated a single disabled bit as a single allowed language.

## [2.0.14] - 2026-09-19

- Compact metadata prompts to an allowed topic key/label map followed by the
  complete problem. Do not repeat category records and the response schema after
  the source; native schemas and persisted job snapshots are unchanged. Reject
  missing or text-empty statements before calling a provider.
- Send `truncate: false` and `shift: false` for native Ollama structured requests
  so supported servers reject context exhaustion rather than dropping evidence.
  Recognized context-limit errors produce a bounded, non-retriable `num_ctx`
  diagnostic without raw source or credentials. Legacy JSON-mode requests and
  other provider adapters retain their existing context behavior.
- Add full-taxonomy prompt and transport regressions. The Hello fixture user
  message shrinks from 11,438 to 3,313 UTF-8 bytes with all source fields and
  allowed topic choices preserved; this is not a model token-count estimate.
  The actual AI endpoint timed out from the local machine, so live context loss
  remains a hypothesis until server settings and inference are checked.

## [2.0.13] - 2026-09-19

- Ground metadata analysis in the current saved statement, input/output,
  samples and hints. Require a Korean rationale tied to source evidence; prohibit
  inventing a harder problem or substituting a remembered task. Image-only or
  contradictory evidence must be identified as uncertain, not invented.
- Exclude existing difficulty/topics and acceptance statistics from metadata
  provider requests to avoid reinforcing incorrect prior classifications. Keep
  the full snapshot for conflict checks and explicit draft review. Add a Hello
  statement with incorrect DP metadata as an input-isolation regression case.
  Tests verify request construction, not the factual accuracy of live model output.
- Reported case: problem 1101 analyzed by `gemma4:26b` described a tree independent
  set and proposed adding bitmasks despite a statement requiring only `Hello`
  output. This is not a valid analysis; live regeneration remains to be verified.
- Share one metadata output schema between candidate inspection and queued
  generation; candidate inspection now sends native structured-output requests.
- Ground Ollama's native schema in the platform system message while preserving
  addon instruction order. Detect ignored top-level required fields at the
  provider boundary instead of repeating malformed responses through the queue.
- Report missing schema fields without exposing raw output, unknown response
  keys, prompts or credentials. Never invent confidence or save partial drafts.
- Add wire-payload, metering, probe/runtime parity and missing-confidence
  regression checks. Public Addon API 1.2.0 and database contracts are unchanged;
  ignored required fields now return the existing non-retriable failure result.
- Live server verification is pending; the local connection attempt timed out.
- Upstream issue #15260 (`think=false` bypassing Gemma 4 format constraints)
  was fixed in Ollama 0.21.1. The user clarified that 0.20.5 is the CLI version
  and the running server reports 0.34.2. The old-server hypothesis is therefore
  not established for the current endpoint; an outdated CLI is not used by the
  plugin's HTTP requests. Verify the configured endpoint and its actual response
  before attributing missing confidence to that historical bug.

## [2.0.12] - 2026-09-19

- Retry malformed problem-metadata AI output within the existing Jobs attempt
  budget instead of stopping at the first missing confidence field. Keep the
  result code and original diagnosis, use a five-second queue delay and require
  review when attempts are exhausted. Never fabricate confidence or store partial
  drafts; invalid topics, changed inputs and access failures still require review.
- Reinforce complete-object instructions on repeated attempts without changing
  queued input hashes. Require confidence and rationale in metadata connection
  probes as well. No database or public Addon API changes.
- Explain that changed AI routing or profile snapshots require a newly registered
  job, not retries of the old snapshot. Preserve revision and fingerprint guards
  and block provider calls for stale jobs.
- Build from the clean `v2.0.12` source tag; server deployment remains separate.

## [2.0.11] - 2026-09-18

- Compare site-local class and problem schedules with UTC Judge submission times
  as timezone-aware instants. Fix accepted class submissions disappearing from
  personal submissions and participant/staff progress reports.
- Keep inclusive schedule boundaries, permission checks, performance-mode
  restrictions and distinct solved counts unchanged. Existing class-linked
  records are read directly without rewriting timestamps or resubmission.
- Add regression coverage for UTC, positive/negative/fractional offsets, DST
  changes and open-ended schedules. No schema or public Addon API changes.
- Build from the clean `v2.0.11` source tag; server deployment remains separate.

## [2.0.10] - 2026-09-18

- Give connected-group multiselects a shared minimum height of 240px.
- Add class copy controls to management lists and edit pages. Prepare a new,
  private, stopped class with reusable problem configuration and allowed groups;
  exclude enrollments, submissions, staff grants, passwords and old schedules.
- Reuse the existing class save transaction and revalidate creation permission,
  problem access and group selection before saving a copy.
- Make class progress matrices scroll independently in both directions with
  sticky participant names and headings. Show distinct accepted problems beside
  each participant, preserving validity, enrollment and availability rules.
- Add 40 focused regression checks and responsive browser coverage at five widths.
  Preserve the public Addon API 1.2.0 and database schemas.
- Build from the clean `v2.0.10` source tag; server deployment remains separate.

## [2.0.9] - 2026-09-18

- Accept unambiguous quoted JSON numbers for AI metadata confidence while
  distinguishing missing fields, wrong types, percentages and out-of-range values.
- Reject invalid confidence instead of silently clamping it to 0% or 100%.
  Reinforce the existing response contract in the metadata prompt.
- Normalize a leading UTF-8 BOM around generated JSON and code fences. Distinguish
  empty, reasoning-only, incomplete and malformed Ollama responses without
  exposing generated content or changing provider exception codes.
- Extend regression coverage for response parsing, job results and responsive
  diagnostics. Preserve the public Addon API 1.2.0 and database schemas.
- Build from the clean `v2.0.9` source tag; server deployment remains separate.

## [2.0.8] - 2026-09-18

- Keep the console sidebar within the viewport and scroll its navigation
  independently of the main page. Prevent scroll chaining at menu boundaries.
- Add accessible submenu toggles without changing root navigation links or
  permissions. Open the current section automatically and remember other open
  sections for the browser tab; share state with the mobile drawer.
- Keep desktop sidebar collapse separate from mobile layout and navigation.
- Constrain AI metadata topic selection to active, selectable topic keys and
  expose invalid keys and rejection reasons in authorized job details. Reject
  invalid drafts without storing the provider response or changing the Addon API.
- Add PHP and responsive browser regression checks for navigation and AI topics.
- Build from the clean `v2.0.8` source tag; server deployment remains separate.

## [2.0.7] - 2026-09-17

- Fix group managed-name bulk saves posting to an invalid URL when WordPress's
  hidden `action` field shadows the form's action property.
- Apply the same action-attribute handling to AI job creation and status polling.
- Verify exact POST endpoints, partial failures, retries, invalid server responses,
  and multi-user saves in browser regression tests. Preserve permissions, naming
  policy, database schemas, and the public Addon API 1.2.0 contract.
- Build from the clean `v2.0.7` source tag; server deployment remains separate.

## [2.0.5] - 2026-09-17

- Keep research in the separate OJ Research 1.0.0 WordPress plugin and
  integrate its contracts into the common Addon API 1.2.0.
- Add an optional early `oj_platform_register_extensions` phase for research
  configuration and policies. Preserve existing addon hooks, registration timing,
  runtime callbacks, Context/AI/editor interfaces and 1.1-compatible manifests.
- Replace the dev.1 research-only API namespace, version constant and hook;
  update both packages together. Existing research data and the
  learner-level evaluation algorithm remain unchanged.
- Add API compatibility, dependency-range and combined plugin lifecycle checks.
  See [Addon API 1.2](docs/addon-api-1.2.md) for contracts and upgrade order.
- Finalize stable versions with shared release-commit provenance: platform tag
  `v2.0.5` and research tag `oj-research-v1.0.0`. Require clean sources for both
  release builders and keep existing development packages immutable.

## [2.0.1] - 2026-09-12

### C-30 Judge Result Parsing

- Parse HUSTOJ runtimeinfo test summaries and Expected/Yours comparisons before
  invoking the shared language-specific runtime error parser.
- Associate repeated tracebacks and non-zero exit codes with the correct input
  file; preserve all seven cases from the reported Python AttributeError log.
- Render AC/WA/RE using the existing result catalog, and show output differences
  as escaped two-column tables with preserved whitespace, markers and empty cells.
- Keep result-only access restrictions, metric visibility settings and admin-only
  raw diagnostics unchanged. No Judge schema or public Addon API changes.
- Add the reported RE/WA fixtures and parser, rendering and responsive regression
  coverage. The published 2.0.0 archive and v2.0.0 tag remain unchanged.
- Package this fix as 2.0.1 with a matching source tag and SHA-256 manifest;
  server deployment remains a separate operation.

## [2.0.0] - 2026-09-11

- Approved by the user as the first stable release of the rebuilt platform.
- Promoted the reviewed dev.107 baseline with C-29 release hardening. The stable
  package is identified by the matching v2.0.0 Git tag and SHA-256 manifest.
- Production deployment and environment-specific acceptance remain separate.

### C-29 Release Hardening

- Replaced duplicated version literals in tests with header/runtime consistency checks.
- Required full tests and PHP syntax/extension checks before packaging; stable versions
  require a clean Git commit and the matching version tag, even with AllowDirty.
- Unified spreadsheet CSV escaping, preserved timestamp seconds and historical offsets,
  and made private report downloads non-cacheable with nosniff headers.
- Added explicit UTC storage confirmation to Judge connection candidates. Existing
  settings without this confirmation cannot open runtime Judge connections; administrators
  must verify historical solution.in_date values before applying the candidate. No rows
  are converted automatically. WordPress display timezone remains independent of storage.
- Preserved the last retry error when a job exhausts its attempts.
- Bounded feedback validation pages to ten summaries and one selected response; full
  evidence is loaded only for explicit downloads. Split research actions and report output.
- Fixed mobile test-data form overflow in the shared stylesheet and added browser checks.
- Addon API 1.1.0 public signatures are unchanged.

## [2.0.0-dev.107] - 2026-09-11

- Kept database and background-job timestamps in UTC while displaying them in
  the WordPress site timezone across user, administrator, and export views.
- Applied the WordPress timezone to contest, class, quiz, account, dashboard,
  recommendation, and migration decisions, including local calendar filters.
- Fixed Judge DB session time consistency and added timezone boundary coverage.

## [2.0.0-dev.106] - 2026-09-11

- Added a dedicated `feedback_prompt_validation` AI task for repository-owned
  synthetic fixtures. It shares the feedback system prompt and output contract
  while preserving the existing student-source approval policy.
- Added opt-in classroom prompts for four learner states and a guide preview
  workflow for real baseline/candidate responses, immutable private records,
  structural checks, and teacher-review exports (introduced in dev.105).
- The learner-level calculation and existing built-in guides are unchanged.
- Production evidence, failed requests, missing conditions, and the outstanding
  Gemini profile restoration are documented in
  `docs/research-feedback-validation-20260911/index.html`.

## [2.0.0-dev.104] - 2026-09-10

- Added the optional `AddonEditorRuntimeContextV1` interface so addons can read
  the current account's submission editor theme and font size, along with the
  same locally hosted Ace assets. Existing runtime contracts remain compatible.
- The read-only gateway takes no user ID, exposes no account details or code
  template, and falls back to default appearance or plain text input on failure.
- No database, permission, submission workflow, or external asset changes.
## [Unreleased]

### C28-I06 release candidate (2.0.0-dev.33)

- Bumped the additive Addon API from 1.0.0 to 1.1.0. The public surface now
  contains 8 interfaces, 28 DTOs, and 1 capability utility (37 symbols).
- Added learning-context listing, exact assignment roster pagination, and
  versioned per-task AI instructions while retaining all 1.0 call shapes.
- Added separate runtime readiness diagnostics for accepted addons. Callback
  failures remain isolated and do not retract the accepted catalog entry.
- Enforced both oj_access_console and the declared addon capability for addon
  Console menus and routes, and retained the declared capability on PublicUI
  menu resolution.
- No platform database migration or addon-owned table change is included.

_No version has been tagged or released yet (`git tag --list` is empty).
The work below is committed on branch `rebuild/oj-platform-v2` on top of
`af444f0` (`feat: complete platform rebuild and release safeguards`), across
commits `a1ca5e3` (C-28 addon API, I01-I05 + AM-01 + namespace-reuse fix) and
`b719cba` (unrelated live-site UserSettingsPageHandler TypeError fix).
`OJ_PLATFORM_VERSION` in `oj-platform.php` was bumped from `2.0.0-dev.28` to
`2.0.0-dev.29` for this packaged build._

### Added

- 문제 추가·수정 화면의 문제 설명, 입력, 출력, 힌트에 공통 서식 편집기를
  적용했다. 문단, 제목, 강조, 목록, 코드 블록, 인용, 링크, LaTeX 입력을
  지원하고, AI 초안과 저장 원문을 같은 필드 계약으로 동기화한다.

- **C-28 애드온 확장 API v1** (`src/AddonApi/V1/`, C28-I01~I05) — 외부 WordPress
  플러그인("애드온")이 플랫폼 파일을 건드리지 않고 OJ Console/PublicUI에
  Console·Public 페이지, 메뉴, capability, AI task를 등록할 수 있는 공개 계약.
  등록 창(`oj_platform_register_addons`), manifest 검증·원자 승인
  (`AcceptedAddonCatalog`), 실제 Route/Menu/Capability/AI Task Registry
  연동, 학사 Context 인가(`AddonContextGatewayV1`)와 AI Task 실행 게이트웨이
  (`AddonAiTaskGatewayV1`)의 fail-closed 구현을 포함한다.
  자세한 계약은 [development-c-28-addon-api-v1-contract.html](docs/development-c-28-addon-api-v1-contract.html),
  설계 배경은 [development-c-28-addon-extension-api.html](docs/development-c-28-addon-extension-api.html)을 참고.

### Changed

- 대회 화면의 현재 서버 시각을 WordPress 사이트 시간대 기준으로 매초
  갱신한다. 사용자 장치 시계와 무관하게 서버 시각을 기준점으로 사용하며,
  대회 시작·종료 경계에 도달하면 화면을 다시 불러와 단계와 제출 가능
  상태를 현행화한다.

- **[Breaking, Addon API] AM-01 (2026-08-11)** — `oj_platform_loaded` action과
  `AddonRuntimeGatewayV1`/`forAddon()`을 완전히 제거하고
  `AddonManifestBuilderV1::onReady(callable): void`로 대체했다. 이전 설계는
  모든 애드온 callback에 같은 전역 Gateway를 방송해, 임의의 addon ID로
  `forAddon()`을 호출하면 **다른 애드온의 Runtime Context를 그대로 받을 수
  있는 애드온 간 impersonation 결함**이 있었다. 이 결함은 애드온 코드
  품질과 무관한 API 설계 자체의 문제였다. 새 설계는 각 애드온이 등록 시
  직접 넘긴 callback을, 그 애드온만을 위해 생성한 `AddonRuntimeContextV1`
  하나와 함께 plain PHP 함수 호출로 정확히 한 번 실행한다 — WordPress
  action이 아니므로 다른 코드가 가로챌 수 없고, 조회형 API가 없으므로
  임의 addon ID로 다른 애드온에 접근할 방법이 없다.
  이 변경은 SemVer상 major(공개 interface·action 삭제)에 해당하지만, 발견
  당시 Addon API가 아직 정식 릴리스(C28-I06) 전이었고 **실제로 배포된
  소비자가 없었기 때문에** — 즉 이 결함으로 실제 피해를 입은 애드온은
  없었다 — 병행 지원 없이 즉시 교체하는 예외를 사용자 승인으로 적용했다.
  API가 정식 릴리스된 뒤에는 이 예외가 적용되지 않으며, breaking 변경은
  반드시 major bump와 병행 지원 계획을 동반해야 한다.
  전환 절차는 [development-c-28-addon-onready-migration.html](docs/development-c-28-addon-onready-migration.html),
  판정 기록은 계약 이관서의 [계약 개정 기록(AM-01)](docs/development-c-28-addon-api-v1-contract.html#amendments)을 참고.

### Fixed

- **[Addon API, medium] namespace 재사용을 통한 AI routing 상속 방지
  (2026-08-12)** — `AddonManifestValidator`가 namespace/AI task key 중복
  검사를 부팅 라운드 안에서만 수행해, 애드온이 제거된 뒤 다른 애드온이 같은
  namespace를 재사용하면 옛 애드온에 배정돼 있던 AI task routing(운영자가
  승인한 provider·model)을 승인 없이 그대로 이어받을 수 있었다(routing
  배정은 task-type 문자열로만 식별되고 addon 신원과 묶여 있지 않았기
  때문). 새 `AddonNamespaceLedger`(`src/Kernel/Addon/AddonNamespaceLedger.php`,
  WordPress 옵션 구현 `src/Kernel/WordPress/WordPressAddonNamespaceLedger.php`)가
  namespace를 처음 승인된 addonId에 영구 귀속시키고, 다른 addonId가 같은
  namespace로 등록을 시도하면 새 오류 코드 `addon_namespace_reserved`로
  거부한다(minor API 추가). 같은 addonId가 재부팅 뒤 자신의 namespace를
  다시 쓰는 정상 흐름은 영향받지 않는다.
  회귀 테스트: `tests/Contract/addon-runtime-dispatch.php`.

- **[Auth, live-site crash, unrelated to C-28] 사용자 설정 화면 TypeError
  (2026-08-12)** — `UserSettingsPageHandler::select()`가 옵션 배열을
  `foreach`로 순회할 때 배열 key를 그대로 `escape(string $value)`에
  넘겼는데, PHP는 `'14'`처럼 숫자로만 된 문자열 key를 배열 생성 시점에
  자동으로 `int`로 바꾸기 때문에(`editor_font_size` 옵션 `['14' =>
  '14px', ...]`가 실제로는 `[14 => '14px', ...]`가 됨), `strict_types=1`
  아래에서 `escape(14)` 호출이 `TypeError`로 즉시 터졌다. 프로필 완성이
  필요한 계정은 모든 요청이 `/user-settings?mode=profile-completion`으로
  강제 이동되므로, 실제 운영 사이트에서는 **로그인한 뒤 모든 페이지가
  500 오류로 보였다**. 옵션 순회 시 key를 `(string)`으로 명시적으로
  맞춰 수정. 회귀 테스트: `tests/Unit/auth.php`(수정 전 코드로 되돌리면
  운영 로그와 동일한 `TypeError`가 그대로 재현됨을 확인).

이번 라운드의 보안 재검토(원본 발견 12건 중 8건 수정, 위 항목으로 9건째)
이후에도 우선순위가 낮아 이번에 다루지 않은 항목:

- `RealAddonContextGateway::classRevision()`/`groupRevision()`의 revision
  해시가 담당 교사·관리자 명단 변경을 반영하지 않음(low — 실제 인가는
  revision과 무관하게 매번 다시 검사하므로 현재 악용 불가).
- `AddonContextAccessRequestV1::operation()`이 선언만 되고 실제로 강제되지
  않음(low — 과도하게 엄격한 방향의 안전한 실패이며 우회로가 아님).
- `tests/Contract/addon-i05-runtime.php`의 `FakeAiTaskRouter`가 실제
  `AiTaskRoutingService`/`StoredAiTaskRouter` 스택을 우회해, 유사한 라우팅
  회귀를 이 스위트가 잡아내지 못함(테스트 공백, 프로덕션 결함 아님).

### Known gaps (C28-I06, not yet done)

이번 라운드는 `oj-platform` 저장소 내부 준비로 범위를 한정했다. 아래는
C28-I06(릴리스) 완료를 위해 아직 남아 있는 항목이며, 의도적으로 이번에
다루지 않았다:

- 플랫폼 제품 최종 버전 확정 및 실제 commit·tag를 통한 릴리스.
- 별도 저장소인 `oj-ai-dashboard` 애드온의 실제 소비자 인수(고정 기여
  17개 승인 등) 및 그 저장소의 소비자 프로필 문서
  (`docs/ai-assessment/a-ds-02-addon-api-profile.html`)에 남아 있는 동일한
  `@C28_PLATFORM_MIN@` placeholder 동기화.
- 애드온 설치·업데이트 전후 플랫폼 source/config/migration hash 동일성
  검증(실제 설치 환경 필요).
- Addon API 전용 upgrade·rollback 절차와 증거 문서화.
