# 애드온별 SQL 백업 범위

[허용 목록](../config/backup-addons.php)은 복원 스크립트가 아니다. 이름은 현재 소스에서 확인한 것만 수록했다. 어떤 설치에서 실제로 활성인지, 테이블이 존재하는지는 실행할 때 확인해야 한다. 기준은 플러그인 루트의 `_release-kit/plugins.json`, 대상은 WordPress 애드온 17개다. 플랫폼 본체, 대체 플랫폼인 Judge0판 및 독립 실행판은 애드온이 아니다.

## 스냅샷 작성 계약

| 필드 | 허용하는 범위 |
| --- | --- |
| `entry` | 설치된 WordPress 플러그인 basename. 사이트에서 유효한 활성 상태를 판별하는 데 사용한다. 소스 체크아웃 경로가 아니다. |
| `tables` | 현재 사이트의 `$wpdb->prefix`를 **한 번만** 붙이는 정확한 접미사. |
| `table_columns` | `[사이트 접두어 상대 테이블 접미사 => 허용 열 이름 목록]`. 이 테이블은 `tables`에 중복 등록하지 않는다. 명시한 열만 크기 계산·읽기·비교·삽입·갱신한다. 기본 키는 행 식별용이며 갱신하지 않는다. 등록 열이 없거나 필수 열을 생략해 삽입할 수 없는 구조면 중단한다. 빈 목록이나 불일치에서 전체 열로 전환하지 않는다. |
| `absolute_tables` | 현재 WordPress DB 안의 **정확한 물리 이름**. 접두어를 붙이거나 다른 DB를 열지 않는다. 이름만으로 사이트 소유권을 판단할 수 없으므로 다중 사이트·여러 설치가 공유하는 DB에서 소유권을 확인하지 못하면 제외한다. 특히 ML은 `Database/SchemaUpgrade.php`에서 단일 사이트 및 설치 바인딩을 검사한다. |
| `options` | 현재 사이트 options 중 명시한 이름의 행만. 사이트 전체 옵션, 네트워크 옵션, 동적 이름, 설치·스키마·마이그레이션 플래그, 작업 잠금·인증 옵션은 허용하지 않는다. |
| `post_types`, `meta_keys` | 전용 타입의 글 및 **선택한 글 ID에 속하면서 이름도 일치하는** 메타만. 어느 한 조건만으로 postmeta를 읽지 않는다. 기본은 메타 없음. 글 비밀번호·임의 확장 메타·편집 잠금·첨부·리비전·휴지통 파생 자료에 대한 권한이 아니다. |
| `design_kind` | `null`이면 읽지 않는다. 문자열이면 현재 사이트 posts에서 **post_type = oj_lab_design AND post_status = private AND BINARY post_excerpt = 지정값**인 행만. 다른 설계·임의 메타·학교 공유 권한은 포함하지 않는다. 실제 판별식은 `src/Kernel/WordPress/WordPressPracticeTemplate.php::designTitles`에 있다. |
| `label`, `limits` | 각각 플러그인 헤더의 표시명, 선택 시 사용자에게 알릴 부분 백업 경계다. 빈 목록은 전체 선택이나 이름 패턴이 아니다. |

공통 제외: WordPress users/usermeta 원문, 역할·권한·학교 명단, 쿠키·세션·nonce·토큰, 자격 증명, 공유 테이블 전체, 미디어 첨부 행과 파일 시스템. ID는 참조일 뿐 연결된 다른 자료를 읽으라는 지시가 아니다. 고정 이름·옵션·타입·메타를 접두어 검색으로 확장하지 않는다. 자료가 빠진 스냅샷으로 운영 중인 학급, 배정 권한, 인증 상태나 실행 작업을 복원할 수 있다고 표시하지 않는다.

범위는 애드온이 의도적으로 저장하는 필드를 기준으로 한다. 교사가 직접 입력한 자유문, 학습자 제출 코드, 파일 안에 사람이 넣은 비밀까지 정적 목록으로 검출할 수는 없다. 이 자료와 성적·동의·관찰 기록은 민감한 교육 데이터다. SQL 바이너리와 직렬화된 값은 바이트를 보존해야 하며 파일 경로·저장소 식별자에서는 파일을 따라가지 않는다.

범위를 줄이기 전에 내려받은 파일은 소급해 정리되지 않는다. 예전 연구 명단이 담긴 파일은 접근을 제한하고 기관의 보관·철회 절차에 따라 처리한다. 현재 복구 범위와 다른 예전 파일에서 참여자 행만 꺼내 되살리지 않는다.

## AI 대시보드의 설치 소유권

AI 대시보드의 고정 이름 29개는 **자료 위치 목록이지 현재 사이트의 접근 허가가 아니다**. 다른 WordPress 설치를 제거한 뒤 options 테이블이 하나만 남아도 동일한 스키마와 예전 학생의 자료가 그대로 있을 수 있다. 단일 사이트·공유 DB 검사 외에, DB 소유자가 독립적인 기록과 대조한 설치를 wp-config.php에서 명시적으로 승인해야 한다.

- 애드온의 `Database/Foundation/Infrastructure/WordPress_Schema_Ledger.php::find_installation`은 `oj_ai_installations`에서 `addon_id = 'oj-ai-dashboard'`인 행을 읽는다. 사이트 접두어·블로그 ID·플랫폼 설치 ID로 조회하지 않는다.
- `Schema_Preflight::inspect`에서 READY가 되려면 현재 카탈로그의 물리 테이블이 전부 있고 알 수 없는 `oj_ai_` 테이블이 없어야 한다. 행의 addon_id, owner_marker, schema_version, schema_fingerprint가 카탈로그와 같아야 한다. `Schema_Catalog::owner_marker`는 고정 문자열 `oj-ai-dashboard|literal-oj-ai-schema-owner|v1`의 SHA-256, fingerprint는 정규화된 테이블 정의 목록의 SHA-256이다. 어느 값도 설치마다 다르지 않다(같은 스키마 기준).
- `Schema_Runtime_Readiness_Verifier`는 상태(registration_pending 또는 runtime_ready), 마이그레이션 원장, 전체 검사 시 실제 스키마까지 검증한다. 이 검사와 사이트 옵션 `oj_ai_dashboard_version` 모두 현재 사이트와 해당 행의 연결 증거는 아니다. WordPress 인증 salt로 만든 백업 파일 인증도 기존 SQL 행의 출처를 증명하지 않는다.
- `WordPress_Assessment_Configuration_Repository::seed_defaults`는 최초 기본 설정 생성 시 `assessment_configuration.seeded` 감사 이벤트를 남긴다. 해당 이벤트의 public_id는 `Public_Id_Generator`의 무작위 128비트 값이다. 스키마 고유 표식과 달리 설치를 구별하는 단서이지만, **어느 학교의 자료인지 스스로 증명하지는 않는다**.
- 호출: `CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\AiDashboardBackupBinding::assertBound($db, $installationId, $sitePrefix, $lock = false): string`. 신뢰된 현재 OJ 설치 ID와 실제 WordPress mysqli 연결·사이트 접두어를 넘긴다. 다운로드에서는 검증된 선택, 복구에서는 인증된 파일의 선택에 AI가 있을 때만 호출한다. 자료를 읽기 전 매 트랜잭션에서 다시 검사하고 실제 적용에서는 `$lock = true`로 두 원장 행을 잠근다. 반환값은 검증된 승인 지문이다. 새 승인값으로 교체한 후 예전 파일·확인을 재사용하지 않도록 호출 측에서 아카이브와 복구 확인 토큰에도 이 값을 결합할 수 있다.
- 승인값이 없거나 형식이 틀리면 SQL을 실행하지 않는다. 형식이 맞으면 `oj_ai_installations`의 설치 표식과 `oj_ai_audit_events`의 최초 seed public_id를 현재 연결로 읽는다. 둘은 백업 대상이 아닌 **검사용 메타데이터 테이블**이다. 전체 감사 행, 이벤트 본문, 학생 자료, 다른 애드온, 옵션을 조회하지 않는다. DB 이름, 스키마 지문·상태, 원장 행 또는 설정 기록을 검증하지 못하면 중단한다.
- 승인값은 OJ 설치 ID, DB_HOST·실제 DATABASE()·사이트 접두어, 원장 ID·생성 시각·스키마 표식과 지문, seed public_id를 묶는다. 설정 자체를 DB에서 쓰거나 최초 접근 시 자동 승인하지 않는다. 소유권을 확인한 관리자의 승인을 고정하는 방식이므로, 두 원장까지 복제한 DB나 같은 원장 아래 일부 데이터만 교체한 경우까지 판별하는 위변조 검사는 아니다. 물리 스키마·공유 DB·권한 검사는 호출 측에서 별도로 유지한다.

## AI 채점 자료 복구

학습지와 제출 각각의 채점 결과·항목·검토, 제출 피드백·공개 이력·학생 기록을 백업한다. 원래 평가와 실행 행에는 권한 정보나 임대 토큰이 있어 백업하지 않는다. 같은 설치에서 원래 부모 행이 남아 있는 경우에만 채점 행을 추가·변경할 수 있다.

AI를 선택했을 때만 두 경로가 실행된다. `PluginDataArchive::download`는 채점 행과 같은 REPEATABLE READ 트랜잭션에서 모든 참조의 증명을 수집해 AES-GCM 인증 범위 안에 넣는다. `PluginDataArchive::recover`는 설치 바인딩 및 적용 확인 토큰 검사 후 **첫 쓰기 전**에 호출한다.

```php
$snapshot['ai_grade_parents'] = AiDashboardGradeParents::capture($this->db, $tables); // download
AiDashboardGradeParents::assertRestorable($this->db, $data['tables'], $live, $apply, $data['ai_grade_parents'] ?? null); // preview/apply
```

부모 테이블은 `oj_ai_worksheet_evaluations`, `oj_ai_submission_evaluations`, `oj_ai_evaluation_runs` 세 개뿐이다. 참조된 기본 키를 중복 없이 200개씩 묶어 인덱스로 `id, public_id`만 조회한다. 스키마에서 public_id는 각 테이블의 고유한 CHAR(26) 공개 식별자다. 파일에는 `{version: 1, anchors: {<parent table>: {"id:<decimal>": <sha256>}}}`만 남긴다. SHA-256 입력은 버전 태그·테이블·정규화한 숫자 ID·public_id를 NUL로 구분한다. 부모의 공개 식별자 원문·본문·실행 권한·임대 토큰을 증명에 담지 않는다.

미리보기·적용에서는 추가·변경할 행에서 출발해 아카이브 안의 채점 결과·검토·이력까지 따라간다. 예를 들어 항목만 변경되었더라도 결과가 참조하는 평가와 실행의 지문을 모두 비교한다. 관련 없는 동일 행이나 대상에만 있는 행은 조회를 유발하지 않는다. 적용 시 같은 연결에서 다시 비교하고 커밋까지 부모 행에 공유 잠금을 건다. 같은 ID에 다른 public_id가 있거나 원래 부모가 없으면 전체 요청을 중단한다. 이는 DB 소유자가 두 식별자까지 복제한 경우나 동일 부모의 본문 변경을 검출하는 검사는 아니다.

부모 증명이 없는 예전 AI 파일은 현재 DB를 보고 증명을 추정하지 않는다. 검증한 원본 DB에서 새로 백업하거나 해당 시점의 신뢰할 수 있는 전체 DB 백업을 격리 환경에 오프라인 복구한다. FK 검사를 끄거나 누락된 부모를 임의로 만들지 않는다.

재현: 플랫폼 폴더에서 `php -d extension=mysqli tests/Integration/ai-dashboard-grade-parents.php`. 정상 채점 항목·학생 기록, 3종 부모 ID 재사용, 미리보기 후 교체·삭제, 구형 파일, 최대 unsigned BIGINT 및 201개 참조의 두 배치(200+1)를 검사한다.

## 소스 대조표

경로는 각 애드온 원본 폴더 기준이다. 포함하는 테이블·옵션의 정확한 이름은 PHP 목록을 기준으로 한다.

| 애드온 | 확인한 저장소와 제외 이유 |
| --- | --- |
| edu-games | `src/Database/Installer.php`, `src/{Typing,Arcade}/Repository.php`, `src/Learning/Installer.php`, `src/Progress/Store.php`. 점수·진행·AI 시도·타자 평가와 대상·팀원 ID를 포함한다. 팀 초대 코드, 실행 토큰, 이에 딸린 시드·배치 및 레거시 백업은 제외한다. `src/Multiplayer/Room_Lobby.php::summary`는 종료 결과에도 방 코드를 넣는다. `Realtime_Settings.php`의 공개 주소 옵션과 릴레이 서명 키는 별개다. `src/Addon/Game_Assessment_Share.php`의 전용 설계만 선택한다. |
| focus-tracker | `src/Database/Installer.php`, `src/Support/Settings.php`. 활동·집계·교사 일지는 포함하지만 참여 행에 session_uid가 있어 참여·원시 이벤트·연결·확인 요청/제한 상태는 제외한다. 점수만으로 이벤트를 재현할 수 없다. |
| learning-materials | `src/Database/Installer.php`, `src/Materials/{Google_Link,Material_Storage}.php`. 자료 제목·설명·분류·태그·게시 상태/날짜·파일 참조·작성자·시간과 그룹 연결을 포함한다. Google resourcekey가 보존될 수 있는 nullable source_url은 비교·갱신에도 쓰지 않는다. 기존 URL은 유지하고 신규 행은 NULL이다. 실제 파일은 `WP_CONTENT_DIR/learning-materials-private`, Google 원본은 외부에 있다. |
| oj-ai-dashboard | 별도 소유권 확인과 승인값이 있는 단일 사이트만 대상이다. `src/Database/Foundation/Schema_Catalog.php`의 외래 키와 복구 검사를 대조한다. 교육과정·학습지·배정·제출·채점·교사 검토·피드백·보고서를 포함한다. 외부 부모 세 테이블의 행과 실행 권한·임대 토큰·설치/감사 원장·작업은 내보내지 않는다. 첨부 파일 원본은 `src/Storage/Infrastructure/Local_Private_Storage_Root.php`가 다룬다. |
| oj-code-arena | `src/Database/{Installer,Tables,Round_Repository}.php`, `src/Support/{Game_Bank,Settings}.php`. 문제·완료 라운드·선수 기록 및 은행 공유/변경 번호만. 은행 번호는 설치 플래그가 아니다. 수업 세션, 실시간·폴링 상태, 비밀키를 포함하는 설정과 Node 서버는 제외한다. |
| oj-code-lab | `src/Database/{Installer,Dataset_Repository}.php`, `src/Datasets/{Url_Source,Kaggle_Settings,Upload_Store}.php`. 노트북·프로젝트·작업·제출, 교사 업로드의 DB BLOB과 목록을 포함한다. kaggle_owner/slug는 데이터셋 경로, upload_key는 DB 파일 참조, sample_key는 샘플 식별자다. 인증 옵션과는 별개다. serviceKey가 있을 수 있는 nullable source_url은 기존 값 유지·신규 NULL이며 링크 자료는 다시 연결해야 한다. 인증 정보, TTL 다운로드 캐시와 외부 원본은 제외한다. |
| oj-concept-lab | `src/Activities/Catalog.php`, `src/Addon/PracticeTemplates.php`, `resources/js/lab.js`. 사이트 비공개 목록과 이 kind의 실습 설계만. 다른 설계·학교별 기본값과 브라우저 상태는 제외한다. |
| oj-essay-interview | `src/Store.php::install`, `src/Figures.php`. 설계·대상·자료함·도판은 전용 DB 행이다. sessions/help는 lease_token을 담고 events는 세션 부속 기록이므로 제외한다. 따라서 대화·성적·도움 내역은 포함하지 않는다. |
| oj-logic-lab | `src/Addon/PracticeTemplates.php`, `resources/js/{app,tools-ui}.js`. private 설계 글만. 브라우저에 저장한 회로·부품 라이브러리는 SQL이 아니다. |
| oj-ml-playgrounds | `src/Database/{Tables,Installer,SchemaUpgrade}.php`, `src/Application/{AssignmentService,TeachingDatasetService}.php`, `src/Ops/Options.php`. 과제·학습자/대상·시도·제출물 색인·평가/검토/노트/보고서는 같은 WP DB의 고정 이름이다. 시도의 중복 방지 키는 저장 전 SHA-256 해시한다. events는 설치 소유권 행을 섞어 보관하므로 제외한다. 비공개 파일, 교재 파일과 사용자별 동적 양식 옵션은 제외한다. |
| oj-network-lab | `src/Storage/{Installer,OperationsValidator}.php`, `src/Addon/PracticeTemplates.php`. 사이트 정책만. 전용 프로젝트의 JSON은 장비 계정 secret, SNMP secret, 무선 키를 허용한다. 같은 JSON이 설계 글에도 들어가므로 **kind로 필터해도** 안전하지 않다. IndexedDB 사본도 제외한다. |
| oj-os-lab | `src/Storage/Installer.php`, `src/Support/Settings.php`, `src/Addon/PracticeTemplates.php`, `resources/js/storage.js`. 서버 프로젝트·보관/용량 정책·이 kind의 설계는 포함한다. 브라우저 사본은 제외한다. |
| oj-physical-computing | `src/Storage/Installer.php`, `src/Support/{Settings,ExerciseSharing}.php`, `src/Samples/Catalog.php`. 실습·대상 연결·프로젝트·시도·수업 결과·샘플 색인을 포함한다. pc_records의 요청 토큰, limits 카운터, runnerToken과 같은 옵션에 저장된 설정, 외부 실행기는 제외한다. |
| oj-primm | `src/Storage/Installer.php`, `src/Application/ClassSettingsService.php`, `src/Support/{GenerationPolicy,Settings}.php`. 활동·응답·이벤트·보고서와 수업/보관 정책을 포함한다. generations/practices에는 lease_token이 있어 제외하며 generation_control, AI·채점기 작업과 진단 로그도 제외한다. |
| oj-research | `src/Application/ResearchService.php::withdraw`는 참여자의 consent를 withdrawn으로 바꾸고 active_user_id를 지운 뒤 철회 이벤트를 남긴다. 철회 전 행을 되살리거나 가명과 사용자를 다시 연결하지 않도록 `config/schema.php`의 세 테이블(research_studies, research_participants, research_records)은 모든 선택에서 제외한다. 연구 배정·기초 관찰·수집 이벤트·동의 이력·사유는 복구하지 않는다. `ResearchAssessmentShare::import`가 정규화한 가져오기 설계 글(ojr_share_design)만 선택하며, 참여자·메타·연결 파일은 따라가지 않는다. |
| readcontents-library | `contents-editor.php`와 `src/Core/Plugin.php`가 연결하는 실제 트리만. `src/ReadContents/Library/Editor/Storage/ContentRepository.php`의 노드 메타 6개와 `Addon/ReadingAssessmentShare.php`의 확인 범위 메타 1개, `Content/LessonRepository.php`의 재정의 옵션을 포함한다. 문서별 schema_version은 콘텐츠 형식 메타이지 사이트 설치 플래그가 아니다. 연결되지 않은 ce_content_node, import 작업, 첨부 글/이미지/업로드, 학교 공유 권한은 제외한다. |
| teaching-tools | `src/Database/Installer.php`, `src/Support/Realtime_Settings.php`, `src/Addon/Whiteboard/Whiteboard_Image_Repository.php`. 좌석 배치·이력·양식과 보관 정책만. 참가 코드·세션·진행자/참가자·릴레이 비밀키 및 `uploads/teaching-tools-whiteboard/<session-id>`는 제외한다. |

검증: 플랫폼 폴더에서 `php tests/Contract/backup-addon-inventory.php`. 릴리스 레지스트리, 실제 플러그인 헤더, 선택 필드, 비밀값이 섞인 저장소의 제외, AI·ML·Research의 고정 테이블을 라이브 DB 없이 대조한다. 이 검사는 실데이터 백업/복원 또는 암호화 검사가 아니다.
