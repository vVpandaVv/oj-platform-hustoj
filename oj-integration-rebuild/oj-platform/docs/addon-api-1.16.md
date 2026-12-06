# Addon API 1.16: 기존 평가 화면에서 공통 기능 사용

## WordPress 표시 메타데이터 확장: 보이는 그룹 이름

코어 2.17.2의 Groups 모듈은 `apply_filters('oj_platform_visible_group_labels', [], $actorId, $candidateContextIds)`를 제공합니다. Addon API 인터페이스나 학습·관리 Context 권한을 변경하는 메서드가 아닌 WordPress UI 표시용 읽기 필터입니다.

- 현재 로그인한 **활성 플랫폼 계정**과 `$actorId`가 같아야 합니다. 게스트, 미완성·정지 계정, 비밀번호 변경 필요 상태, 다른 사용자 요청은 빈 배열입니다.
- 후보는 정규형 `group:양의정수` 문자열의 목록이며 한 번에 최대 **200개**입니다. 잘못된 후보 또는 수량 초과는 요청 전체를 빈 배열로 반환합니다. 더 많은 후보는 소비자가 200개 이하로 나눠 조회합니다. 임의 전체 그룹 탐색용으로 사용하지 않습니다.
- 결과는 요청한 후보 중 현재 `GroupService::visibleFor($actorId)`에 있는 활성·미삭제 그룹의 `group:N => 이름` 맵뿐입니다. 같은 학교의 공개·코드 그룹과 원래 소유·가입·운영 관계를 그대로 따릅니다. 관리 권한만으로 `visibleFor`에 없는 그룹을 추가하지 않습니다.
- 원장 이름에서 HTML·제어문자·불필요한 공백만 정규화합니다. 원장의 200자 이름을 SDK Context 표시의 80자 제한으로 축약하지 않습니다. 빈 이름은 제외하며 ID·슬러그·참여 코드를 대체 이름으로 반환하지 않습니다.
- 첫 번째 입력 맵은 신뢰하지 않습니다. 조회 오류는 빈 결과이며 캐시된 이름으로 대체하지 않습니다. 이 필터로 명단·참여 코드·학습 접근·평가·관리 권한을 얻을 수 없습니다.
- 소비자는 기존 본인/담당 Context의 이름을 우선 유지하고, 집계에 실제 등장한 후보의 허용 이름만 보충합니다. 반환되지 않은 그룹의 이름을 ID나 코드에서 추정하지 않습니다.

Groups 모듈의 `connect()`에서 공식 WordPress 어댑터를 등록합니다. 모듈이 연결되지 않았다면 기본 빈 맵을 그대로 사용하며, 필터 등록·이름 조회 자체는 DB를 쓰지 않습니다. 교사·학생 원문과 공식 점수·집계 데이터는 이 표시 필터의 범위가 아닙니다.

## 네이티브 평가 Gateway

`AddonAssessmentWorkflowCommandGatewayV1`은 API 1.15의 배포·공개 조회 계약을 그대로 확장하는 선택형 인터페이스다. 기존 `AddonRuntimeContextV1`이나 `AddonAssessmentWorkflowGatewayV1`에 필수 메서드를 추가하지 않는다. 애드온은 `instanceof AddonAssessmentWorkflowCommandGatewayV1`로 지원 여부를 확인한다.

- `read(actor, context)`: 호출 애드온의 원본 권한으로 평가 상태를 조회한다.
- `execute(actor, command)`: 같은 원본 범위에서 초안·독립 문서 생성·승인·공개 명령을 처리한다. 원본/루브릭 버전, 저장 판 번호와 요청 ID를 검증한다. 일괄 명령은 모든 항목의 원본 범위를 먼저 검증한다.
- `reportSnapshot(actor, context, version)`: 초안·승인·공개 중 지정한 보고서의 저장된 자료를 반환한다. 학생은 자신의 공개 보고서만 조회한다. `context.reportRevision`을 지정하면 선택한 판이 달라진 요청은 충돌로 거부한다. 공개 회수 후 학생 조회와 PDF 생성은 허용하지 않는다.
- `assets()`: 코어가 소유한 `style`, `script`, `pdfScript` URL을 반환한다. CDN 없이 제공하며 애드온이 공통 코드를 복제하지 않는다.
- `aiRouting(actor, context, task)`: 원본 교사 권한을 검증하고 해당 평가 AI 작업의 현재 전송 대상만 미리 확인한다. 학생 자료를 전송하지 않는다.

네이티브 채점 원본은 `grade.save`로 교사 초안을 보관할 수 있다. 이 명령은 원래 성적표를 수정하지 않는다. 공식 점수 확정과 루브릭 수정은 기존 애드온의 권한·저장 경로를 사용한다. 공통 문서에 포함할 학생 제출 원본은 source의 `submission` 필드에 명시적으로 지정한다. 전체 평가 근거에서 교사 메모나 정답을 추정해 복사하지 않는다. `metadata.allowedOutputKinds`와 `metadata.canPublish`로 원본의 세부 권한을 유지한다.

기존 화면에는 `OJP.assessmentWorkflow.mount(host, {actor,state,transport,step,steps,assets})`를 사용할 수 있다. 전송 함수는 애드온의 기존 인증·CSRF·권한 검증을 거쳐 위 게이트웨이를 호출하고 처리된 상태를 반환한다. `report.read`는 `reportSnapshot`으로 연결한다. 페이지 셸, 기존 편집기와 게임 진행 방식은 애드온이 유지한다.

`OJP.assessmentWorkflow.exportReport({transport,context,version,reportRevision,assets})`는 다운로드 시 다시 조회 권한을 검증하고 선택한 저장판을 PDF로 만든다. 승인본과 공개본은 당시 제출물과 학생 표시 정보를 사용한다. PDF는 번들된 Noto Sans KR와 라이선스 고지를 포함하며 외부 폰트 요청을 하지 않는다.

원본에 별도 외부 AI 전송 동의가 있으면 source의 최상위 `authorizeAi`에 서버 전용 콜백을 지정한다. 이 함수는 메타데이터·학생 응답·프롬프트에 포함되지 않는다. 실제 주 공급자와 대체 공급자 각각의 호출 직전·직후에 `{task_key,provider_key,model_key,profile_fingerprint,profile_key,routing_revision,role}`을 받아 현재 원본 권한·동의를 재조회하고 엄격한 `true`를 반환해야 한다. 이전 원본 작업에 대한 동의의 task key나 fingerprint를 새 공통 작업에 맞춰 임의로 바꾸지 않는다. 새 작업·실제 목적지에 대한 명시적 동의를 받는다. 전송 전 거부는 같은 요청을 다시 검토할 수 있고, 전송 후 철회는 결과 저장을 막는다. 직접 문서 작성·승인·PDF에는 이 콜백을 호출하지 않는다.

AI 명령의 `payload.aiConsent`는 `{approved:true,destinations:[실제 전송 대상],contexts:[source/evaluation/assignment/student]}`로 구성한다. 전송 대상의 위 일곱 필드를 현재 라우팅과 정확하게 비교한다. 일괄 작업은 명시 선택한 학생만 포함하며 다른 작업·모델·대체 공급자에 동의를 재사용하지 않는다. `aiEvidence`, `aiRubric`, `aiFixedScores`는 원본이 허용한 AI 전용 자료이고 브라우저 상태에 반환되지 않는다. 이름·명단·표시 메타데이터와 전체 원본 DTO를 AI 입력으로 사용하지 않는다.

`metadata.canGrade`, `canReadGrading`, `canReadSubmission`은 별도 불리언 권한이다. 보고서 전용 역할에는 확정 총점·만점만 반환하고 채점 초안·AI 제안·교사 근거를 숨긴다. 원문 권한 없는 교사는 기존 첨부 보고서의 원문/PDF를 열 수 없지만 첨부를 제거한 새 초안을 만들 수 있다. 피드백·특기사항을 참조한 보고서 본문은 그 자료의 열람 권한도 요구한다. 이미 명시 공개된 본인 보고서는 학생의 공개 권한으로 읽는다. UI에서만 숨기지 않고 저장·승인·공개·PDF 경로마다 다시 검사한다.
