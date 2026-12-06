# Addon API 1.17 — 평가 참여 정책

코어 2.18.0에서 평가 참여 규칙을 선택적으로 연결한다. 기존 공개 API 120개 파일과 필수 `AddonRuntimeContextV1` 메서드는 유지한다. 추가 인터페이스는 `AddonParticipationManifestBuilderV1`, `AddonParticipationRuntimeContextV1`, `AddonParticipationGatewayV1` 세 개다. 공개 API의 주 버전은 계속 1이다. 기존 채점·문서 승인·학생 공개 API를 참여 정책으로 대체하지 않는다.

## 등록과 인가

일반 애드온은 manifest builder가 `AddonParticipationManifestBuilderV1`인지 확인하고 `registerParticipationSource($authorizer)`와, 자료 제공 시 `registerParticipationResources($resolver)`를 호출한다. 런타임은 `AddonParticipationRuntimeContextV1::participation()`을 사용한다. 두 콜백은 승인된 애드온 ID에 묶인다. 다른 source의 정책·응시를 변경하지 못한다. `state(actor)`는 허용 자료 화면에서도 본인의 현재 부모 참여를 읽을 수 있다.

연구 확장은 기존 `ResearchHostV1` 생성자의 원래 16개 인자를 유지한다. 뒤에 nullable 참여 gateway와 등록 closure 두 개를 선택적으로 추가했다. `participation`과 `registerParticipationSource/Resources()`를 사용하며 별도 일반 애드온 manifest를 만들지 않는다. 등록 연결이 없으면 새 등록 메서드는 503으로 거부한다.

원본 콜백은 `(int $actor, array $context, string $operation, array $payload=[]):array`이다. 서버가 현재 계정·원본 교사/학생 권한·배포·회차를 매번 재확인한다. 최소 반환은 `authorized:true`, `teacher:bool`, `scope`, `revision:string`, `policyRequired:bool`이다. scope는 `{source,assignment,deployment}`이고 assignment/deployment는 원본의 고정된 int 또는 불투명 문자열이다. 작업본은 deployment=`draft`를 쓸 수 있다. native context에는 양의 정수 `student`와 고정된 원본 `attempt`가 추가된다. 저장 CAS·자동 저장 revision·수신 이벤트 ID를 응시 ID로 쓰지 않는다.

원본 작업은 `policy.read/save/freeze`, `prepare/begin/resume/end`, `monitor`, `request`, `prepare.cancel`, `release/extend/ack`, `resource.authorize`, `ai.authorize`이다. 진행 작업은 `native:{student,attempt,state:'not_started'|'active'|'finished',reservationId?}`를 반환한다. 교사 관리 작업도 해당 학생의 실제 과거 회차와 현재 원본 명단 권한을 확인한다. `extend`는 현재 진행 회차만 허용한다. 교사 역할만으로 전체 접근 제한을 우회하지 않는다.

추가 원본 값은 `policyScope`(인가된 같은 source의 작업본), `preparationRevision`(재열기 영수증 등 시작 전 고정 태그), `title`, 플랫폼 내부 `returnUrl`, `restrictionExpiresAt`, `durationSeconds`, `requiredResources`, `toolFrames`이다. `preparationRevision`이 준비 후 달라지면 begin은 409다. 이미 실제 응시가 있던 준비는 그 attempt도 고정한다. 다른 학생·평가·재응시로 준비를 바꿔 끼우지 않는다.

## 정책과 원본 트랜잭션

정책은 `{version:1,monitoring,access,resources,aiHelp,fullscreen,restrictionExpiresAt}`이다. monitoring과 aiHelp는 boolean, access는 `unrestricted|required|selected`, fullscreen은 `off|optional|required`이다. 새 작업본의 권장값은 이탈 관찰 사용, 선택 자료 모드, AI 도움 미허용, 전체화면 선택이다. 설정을 읽기만 한 기존 배포에는 적용되지 않는다. 시간은 시간대가 명시된 RFC3339 문자열을 받고 초 단위 UTC `Z`로 정규화한다. 시간대 없는 로컬 문자열은 거부한다.

- `policy(actor,scope)` → `{managed,scope,revision,policy,pinnedRevision}`. 미저장 작업본은 managed=false/revision=0이다.
- `savePolicy(actor,scope,policy,expectedRevision,requestId)`는 CAS와 같은 요청 ID의 내용 일치를 확인한다.
- `freezePolicy(actor,deploymentScope,expectedRevision,requestId)`는 source의 policyScope에서 읽은 판을 새 배포에 고정한다. 새 원본이 policyRequired=true면 미저장 revision=0의 권장값도 판 1로 고정할 수 있다.

원본 배포 트랜잭션 안에서 pendingRequired 마커를 쓰고 freezePolicy를 호출한 뒤 실제 pinnedRevision으로 바꾸어 커밋한다. 정책 저장·고정은 자체 START/COMMIT를 호출하지 않는다. 실패하면 원본 배포와 마커를 함께 롤백한다. 기존 마커 없는 배포는 policyRequired=false로 유지한다. 게시 성공 뒤 공통 고정만 실패한 새 배포를 관리되지 않는 상태로 노출하지 않는다.

일반 업데이트의 추가 스키마 설치와 선택적인 옛 데이터 이전은 별개다. Legacy migration catalog에는 원본이 없는 참여 원장 11개를 wave12로 등록하며 기존 변환은 유지한다. 정상 AiFeedback/정확7개 완료 기록은 호환하고, 새 마지막 Participation은 Jobs0을 제외한 Auth부터 Participation까지 정확12개 완료 집합을 요구한다. 이전 Workflow11의 유효한 최종 checkpoint는 명시적인 계획 작성에서만 새 TargetSchema 계획으로 재개하며, 옛 승인을 복사하지 않는다. 새 파동의 첫 schema·최종 Judge 검증을 건너뛰지 않고, 정리 계획 재시도는 정확한 완료 집합·동일 canonical hash·서버 상태/승인 영수증이 일치할 때만 허용한다. 원 실행 승인·Jobs worker 권한·7일 관찰·정리 확인은 계속 필요하다.

## 학생 시작·재개·종료

`prepare(actor,scope,requestId,options)`는 원본 인가·고정 판·동일 계정 충돌·고정 적용 기한과 필수 전체화면 준비를 확인하고 예약만 만든다. 원본 시간이나 답안을 시작하지 않는다. options는 `{fullscreenSupported:bool,fullscreenReady:bool}`이며 같은 뜻의 `X-OJP-Fullscreen-Supported/Ready` 헤더도 지원한다. 이는 브라우저의 자기 보고이며 운영체제 통제 증명이 아니다.

원본의 실제 시작을 커밋한 뒤 `begin(actor,context,reservationId,requestId)`을 호출한다. 원본 시작 트랜잭션에는 공통 reservation ID와 실제 native generation의 연결을 보관한다. 서버 콜백 payload.reservation은 `{id,scope,actor,createdAt,preparationRevision,expectedNativeAttempt,policyRevision,restrictionExpiresAt}`이다. 이 정보만으로 원본 인가를 대신하지 못한다.

시작 후 begin 응답을 잃으면 원본 조회와 `resume(actor,exactContext)`로 같은 연결을 복구한다. 만료·교사 해제된 준비를 뒤늦게 연결할 때는 원본에 저장된 `native.reservationId`가 정확히 같아야 하며 새 통제를 재적용하지 않는다. 과거 취소된 예약을 새 응시에 재사용하지 않는다. active지만 원본 연결이 없는 새 회차는 자동 편입하지 않고 409로 거부한다. 원본이 이미 종료되어 공통 준비가 전혀 없었던 읽기 전용 결과는 새 참여 기록 없이 유지할 수 있다.

`end(actor,exactContext,requestId)`는 원본 최종 종료가 확인될 때만 검사·제한을 마친다. 과거 완료 영수증 재시도는 현재의 다른 응시를 종료하지 않는다. 코드 실행·중간 제출 하나를 전체 평가 종료로 취급하지 않는다. 적용 기한 만료나 교사의 `release`는 공통 통제만 해제하고 원본 답안·시간·점수·승인·공개는 바꾸지 않는다. `prepare.cancel`은 원본이 실제 미시작임을 확인할 때만 허용한다.

## 허용 자료와 서버 요청

자료는 `{source,kind,id,revision,operations:[...]}`의 정확한 판과 작업 목록이다. `resources(actor,scope,query)`는 원래 열람 가능한 자료의 이름·목록을 조회한다. resolver는 `(actor,ref,operation,payload)`이며 choices에서 `{authorized:true,items,nextCursor?}`, resolve/request에서 `{authorized:true,resource:exactRef,title,url,requestAllowed?,operation?}`를 반환한다. 선택해도 비공개 자료의 원래 권한을 추가하지 않는다.

`resource.authorize`의 권위 있는 native classId가 있으면 코어가 실제 ClassWorkspace 배정표·동일 provider/ref·원래 ticket URL을 확인하여 `authorizedParentResource`를 만든다. 클라이언트가 보낸 classId나 URL로 private starter ticket을 새로 발급하지 않는다. 원래 수업에 배정하지 않은 private design은 목록/저장 단계에서도 제외·거부한다. source가 실제 제출 문맥을 증명한 경우만 `authorizedSubmissionContext:{classId,contestId,groupId}`를 전달한다. 단순한 대상 그룹을 제출 그룹으로 바꾸지 않는다.

`guard(actor,descriptor)`에는 원래 route/action/REST 인가를 통과한 서버 descriptor를 넣는다. `{kind,key,path,method,parameters,query,body}`이며 REST key/path는 `/addon/v1/...`처럼 namespace를 포함한 get_route 값이다. `/wp-json` 접두사를 추측하거나 클라이언트 purpose만으로 허용하지 않는다. 원본 nonce·권한과 참여 규칙을 모두 통과해야 한다. 감사를 위해 답안·nonce·본문·query를 복사하지 않는다.

일반 AI 지원은 실제 등록된 지원 경로와 서버 AI 실행·캐시 반환 경계에서 확인한다. `aiHelp=true`도 화면 접근 범위나 기존 AI 이용 권한을 늘리지 않는다. 제한된 참여 중 코딩 도우미는 원래 서버가 인가한 문제·제출·수업/대회 문맥과 고정한 자료 판을 다시 대조한다. 이때 대화와 대기 작업은 서버 참여 ID로 구분하여 다른 평가·일반 대화의 이전 답변이나 캐시를 돌려주지 않는다. 기록을 삭제하지 않으며 통제가 끝나면 원래 기록 조회 규칙으로 돌아간다. 백그라운드 작업도 실제 요청 소유자의 현재 정책을 확인한 뒤 AI 실행·캐시 반환을 수행한다. 논술 평가 발문·서버 채점처럼 필수 작업은 source `ai.authorize`가 실제 taskKey/mode와 서버 원본 요청을 검증한 `aiTaskAllowed:true,requestPurpose:'assessment_task'`일 때만 구분한다. `/oj-ai/...` 같은 namespace 문자열 자체는 AI 지원으로 판단하지 않는다.

## 공통 화면·관측

`assets()`의 로컬 script/style/api/nonce를 사용한다. 인가된 공통 document와 WordPress bridge가 본인의 현재 참여 JSON을 내리고 공유 JS를 부른다. 학생의 새 native start/end 성공 뒤 `ojp:participation:changed`를 dispatch하거나 `OJP.participation.refreshCurrent()`를 호출한다. 읽기나 페이지 진입만으로 원본 응시를 만들지 않는다.

- `mountSettings(host,{scope})`, `mountMonitor(host,{scope})` 또는 `{scopes:[{scope,label}]}`. 같은 부모의 여러 배포를 명시할 수 있으며 각 배포를 따로 재인가한다. source monitor는 최대 100명과 nextCursor를 반환하고 `students:[{student,attempt,name,nativeState}]`의 이름도 원본 명단 인가 뒤 서버에서 만든다. 화면이 제거되면 polling을 중단한다.
- `collect({participation,api,nonce})`는 참여 ID/탭별 중복을 막는다. `preflight(scope)`는 지원되지 않는 필수 전체화면을 원본 시간 시작 전에 거부한다. JSON script의 collector/settings/monitor 자동 연결도 지원한다. 일반 element의 settings/monitor는 attribute JSON을 쓴다.
- `observations.subscribe(fn)`는 Focus 같은 별도 관찰 목적과 저수준 listener를 공유한다. 공통 이탈 검사 OFF가 기존 Focus 활동 시간 관찰을 중단하지 않는다. 공통 검사 OFF이면 평가 관측을 전송하지 않는다.
- `registerToolFrame(frame,{participationId,resource,origin,validateMessage})`는 원래 native driver가 검증한 origin·창·프로젝트/발급 응답만 연결한다. 서버가 고정한 toolFrames와도 일치해야 한다. 허용 iframe의 보이는 blur는 도구 포커스·확인 필요로 표시하며 숨김이나 필수 전체화면 해제까지 면제하지 않는다. PXT에 없는 nonce나 응답을 만들어 요구하지 않는다.
- `handoff(resource)`는 본인 참여·정책 판·출발 collector에 묶인 30초 일회용 링크를 만든다. 내부 자료의 실제 인가된 요청에서 토큰을 소비한 때만 허용 이용으로 집계한다. 외부 링크 요청은 실제 방문 완료로 확정하지 않는다.

raw 이벤트와 같은 관측의 전체 snapshot을 함께 반영한다. 같은 ms의 별개 사건은 클라이언트 capture order와 안정적인 저장 ID로 구분하며, 늦은 heartbeat가 최신 상태를 되돌리지 않는다. heartbeat는 연결 최신값을 저장하고 상태 변화가 없으면 이벤트 행을 만들지 않는다. 45초 수신 지연은 연결 확인 지연이며 강제 종료·부정행위 확정이 아니다. 원본 로그·교사 확인과 점수/문서 승인은 별개다.

오프라인 raw 큐는 계정·참여 ID·탭을 고정한 채 보관한다. 재접속이나 다음 인가된 페이지 진입에서 원래 참여로만 다시 보내며 새 응시에 붙이지 않는다. 이미 끝난 참여의 늦은 raw는 서버가 기록한 종료 초 안의 관측까지만 허용한다. 종료 시각이 초 단위이므로 그 마지막 초의 밀리초 순서는 종료 이전이라고 단정하지 않는다. 다음 초 이후 관측은 거부한다. 권한 회수 등으로 업로드하지 못한 큐는 로컬에 남을 수 있으며, 페이지 종료나 브라우저 삭제 이후의 전송 성공을 보장하지 않는다.

참여 데이터는 전용 정책·lease·계정 lock·관측·collector·handoff·명령·감사 및 core native deployment/run·quiz navigation grant 11개 테이블에 저장한다. 답안·제출 코드·점수는 이 원장에 복사하지 않는다. 기존 인가된 계정 익명화 작업에서 본인 관측/lease/연결을 정리하고 타 학생 기록의 교사 행동은 행위만 남겨 익명화한다. 애드온 삭제나 adapter 장애가 학생을 무기한 잠그지 않도록 모든 통제에는 고정된 서버 적용 기한이 필요하다.

## 검증 범위

공개 계약은 `tests/Contract/addon-api-v1.php`, 선택 연구 확장은 `addon-extension-registration.php`로 검사한다. 참여 서비스·실제 SQL·기존 인가/REST·AI 실행 경계, core native 수업/대회와 실제 셸 브라우저 검사는 `tests/Unit/assessment-participation*.php`, `tests/Integration/assessment-participation-native.php`, `tests/Browser/assessment-participation*.cjs`에 있다. `tests/Integration/assessment-participation-parent-resource.php`는 실제 ClassWorkspace 부모 배정·인가·원 URL 경로를 검사하며 child catalog는 로컬 protocol fixture다. 제품별 callback/실제 native 수행은 각 소비 제품의 검사로 별도 확인한다. 로컬 protocol/provider fixture는 실제 외부 AI·운영 WordPress·운영체제 통제의 인수 검증을 뜻하지 않는다.
