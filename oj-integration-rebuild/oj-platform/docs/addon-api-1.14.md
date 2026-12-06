# Addon API 1.14: 학교 연결 (D-013 6단계)

OJ Platform 2.6.0 / Addon API 1.14.0부터 `AddonSchoolRuntimeContextV1` 선택형 확장을 제공한다. 여러 학교가 한 사이트를 함께 쓰는 구조(`docs/d-013-multi-school.html`)에서 애드온이 학교 소속, 변경 기록, 학교 기본값과 교사 분기, 공유 자료 규칙을 플랫폼과 같은 방식으로 쓰게 한다. 기존 `AddonRuntimeContextV1`에 필수 메서드를 추가하지 않으므로 1.13 이하 애드온도 그대로 동작한다.

```php
$builder->onReady(static function (AddonRuntimeContextV1 $context): void {
    $schools = $context instanceof AddonSchoolRuntimeContextV1 ? $context->schools() : null;
    // $schools === null 이면 이전 플랫폼: 지금까지의 규칙을 그대로 쓴다.
});
```

## 배정 대상은 그룹 (플랫폼 2.9.1)

과제·평가·활동은 그룹(`group`, 예: `group:12`)에 배정한다. 학생 묶음은 그룹이고, 수업(`class`)은 수업용 문제 묶음일 뿐 학생 묶음이 아니다. API는 `class`를 계속 받지만 이전에 만든 기록이 계속 동작하게 하려는 것뿐이므로 새 배정에는 쓰지 않는다. 담당·학습 Context 목록(`listTeachingContexts`, `listLearningContexts`)은 2.9.1부터 그룹을 먼저, 그다음 수업을 각각 ID 순으로 돌려준다. API 버전은 바뀌지 않는다.

## 애드온 묶기

- 플랫폼은 받아들인 매니페스트의 namespace로 owner `addon:<namespace>`를 정한다. 애드온은 owner를 넘기지 않으며 바꿀 수 없다.
- 학교 기본값, 교사 버전, 변경 기록의 출처, 공유 자료 등록은 모두 이 owner로 저장된다. 다른 애드온의 같은 키·같은 자료 번호는 보이지도 바뀌지도 않는다.
- 학교 키 `0`은 기본 학교다. 학교에 넣지 않은 사용자는 기본 학교에 속한다.
- 매니페스트가 거부됐거나 플랫폼에 학교 장치가 없으면 대체 연결을 준다. 읽기는 기본 학교 하나, `$builtIn` 값, 공유 자료 `null`(기존 규칙)로 답하고, 변경 기록은 아무것도 하지 않으며, 저장은 `addon_runtime_unavailable` 예외를 낸다.

## 오류

- 형식이 틀린 인자는 다른 V1 DTO처럼 `InvalidArgumentException`을 낸다.
  - 설정 키: 소문자로 시작하는 `a-z 0-9 _ . -` 120자 이하. 자료 종류(`itemType`): 같은 형식 60자 이하. 자료 번호·행위자 번호: 1 이상. 학교 키: 0 이상.
  - 값(`$builtIn`, 저장 값, 기록 전후 값): JSON으로 저장할 수 있는 값(null, 참·거짓, 수, UTF-8 문자열, 배열)이며 인코딩 256KiB 이하. 객체·무한대는 거부한다.
  - 라벨: 태그 없는 한 줄 80자 이하. 돌아갈 주소(`$returnPath`): `/`로 시작하는 같은 사이트 경로 512바이트 이하(`//`, `\`, 공백·제어 문자 금지).
- 플랫폼이 거절하면(학교 관리자가 아님, 소속 학교가 아님, 만든 사람이 아님 등) `AddonSchoolExceptionV1`을 낸다. `problem()->code()`는 `addon_access_denied`이고 메시지는 사용자에게 그대로 보여 줘도 된다.
- 저장소 오류 같은 실행 실패는 `AddonSchoolExceptionV1`(`addon_runtime_unavailable`, 다시 시도 가능)이며 내부 정보를 담지 않는다.

## 학교 정보

| 메서드 | 답 |
|---|---|
| `schoolKeysOf($userId)` | 소속 학교 키 목록(비어 있지 않음) |
| `homeSchoolKey($userId)` | 그 사람이 새로 만드는 것이 속할 학교 |
| `isSchoolAdmin($userId, $schoolKey)` | 그 학교의 학교 관리자 또는 사이트 운영자 |
| `isSiteOperator($userId)` | 사이트 운영자(`oj_manage_schools`) |
| `schoolName($schoolKey)` | 학교 이름, 모르는 학교는 `''` |
| `belongsTo($userId, $schoolKey)` | 소속 여부. 로그인하지 않은 사람(0)은 항상 `false` |

## 어디에 저장할까

| 종류 | 예 | 쓰는 것 |
|---|---|---|
| 사이트 정책 (사이트 운영) | 실시간 서버·토큰, AI 연결·동의, 보관 기간, 용량 한도, 점검 모드 | 지금처럼 애드온 설정에 저장하고 `recordSiteChange()`로 기록 |
| 수업 기본값 (학교 관리 · 교사 분기) | 게임 공개 목록, 평가 기준, 점수 가중치, 추천 자료·템플릿 목록, 실습실 기본 화면 | `schoolDefault()` / `teacherDefault()` 와 저장 메서드 |
| 공유 자료 (만든 교사만 수정) | 템플릿, 추천 데이터, 읽기자료, 활동, 문제은행 문항 | `registerShared()` 와 권한 메서드 |
| 본인 기록 | 학생 제출, 교사 개인 메모 | 지금처럼 애드온 표 (학교 장치 불필요) |

사이트 정책을 학교 기본값에 넣지 않는다. 학교마다 다른 서버·보관 기간은 만들지 않는다.

## 변경 기록

- `recordSiteChange($actor, $key, $label, $before, $after, $sensitive = false)`: 애드온 사이트 정책 설정을 저장한 뒤 부른다. 다른 사이트 관리자(`oj_manage_schools`, `oj_manage_settings`)에게 알림이 가고 **운영 › 변경 기록**에 출처 `addon:<namespace>`로 보인다. 토큰·비밀번호는 `$sensitive = true`로 넘기면 값 없이 "바뀜"만 남는다. 값이 같으면 기록하지 않는다.
- `recordSchoolChange($actor, $schoolKey, $key, $label, $before, $after)`: 학교 기본값 밖의 학교 범위 변경(예: 학교에서 쓸 활동 범위)을 기록하고 그 학교의 다른 학교 관리자에게 알린다.
- 기록은 권한 검사를 대신하지 않는다. 애드온이 먼저 자기 권한(사이트 정책은 `operator` 권한)을 확인한다.
- 애드온 설정은 플랫폼의 "이전 값으로 되돌리기" 대상이 아니다. 기록과 알림만 남는다.

## 학교 기본값과 교사 분기

키 하나가 설정 하나다(예: `game_visibility`). 값은 보통 항목별 배열로 둔다. 그래야 "차이 보기"가 바뀐 항목을 보여 준다(배열이 아니면 `*` 하나).

- `schoolDefault($key, $schoolKey, $builtIn)` → `AddonSchoolDefaultV1`(`revision()`, `value()`). 저장한 적이 없으면 판 0과 `$builtIn`.
- `saveSchoolDefault($actor, $key, $label, $schoolKey, $value)`: 학교 관리자만. 새 판 번호를 돌려준다. 변경 기록에 "라벨 학교 기본값 vN"으로 남고 그 학교의 다른 학교 관리자와 자기 버전을 쓰는 교사에게 알림이 간다.
- `teacherDefault($key, $userId, $schoolKey, $builtIn)` → `AddonTeacherDefaultV1`
  - `effectiveValue()`: 지금 적용할 값. 학생 화면에서는 그 학급(그룹)을 맡은 교사의 번호로 부른다.
  - `schoolValue()`, `schoolRevision()`, `ownValue()`, `hasOwn()`, `usingOwn()`, `baseRevision()`(분기한 학교 판), `schoolChangedSinceFork()`, `changedKeys()`, `ownUpdatedAt()`.
- `saveTeacherDefault($actor, $key, $schoolKey, $value)`: 그 학교 소속이면 저장할 수 있고, 교사 자신의 버전이 된다. 학교 기본값은 그대로다. 이미 쓰는 내 버전을 고치면 분기 시점은 유지되고, 돌아갔다가 새로 저장하면 지금 판에서 다시 갈라진다.
- `returnToSchoolDefault()` / `restoreTeacherDefault()`: 학교 기본값을 다시 따르기 / 남겨 둔 내 버전 다시 쓰기. 자동으로 덮어쓰는 일은 없다.
- `defaultForkStatus($actor, $key, $schoolKey)`: 학교 관리자만. `userId`, `baseRevision`, `changedKeys`, `updatedAt` 목록. 학교 관리자는 교사 버전을 고치지 않는다.

### 화면

- 학교 관리자 화면: `isSchoolAdmin()`이면 "학교 기본값" 화면에서 `schoolDefault()` 값을 고치고 `saveSchoolDefault()`로 저장한다. 분기 현황 링크를 함께 둔다.
- 교사 화면: 페이지 머리말 바로 아래에 `teacherDefaultBannerHtml($userId, $key, $schoolKey, $builtIn, $returnPath)`를 그대로 출력한다(`docs/addon-ui-kit.md` 8절의 `.ojp-fork-banner`). 저장 단추는 `saveTeacherDefault()`를 부른다.
  - 내 버전을 쓰면 "내 버전 사용 중 · 학교 기본값 vN에서 분기"와 학교 기본값이 바뀌었는지, "차이 보기"(바뀐 항목 목록)와 "학교 기본값으로 돌아가기" 단추를 보여 준다.
  - 학교 기본값을 따르면 "학교 기본값 vN를 따르는 중"과, 남겨 둔 내 버전이 있을 때만 "이전 내 버전 다시 쓰기" 단추를 보여 준다.
  - 그 학교 소속이 아니면 빈 문자열이다.
- 단추는 플랫폼 Action `oj_school_default_switch`로 보낸다. 플랫폼은 확인 정보(nonce)와 로그인 계정, 학교 소속을 확인하고 **요청한 사람 자신의 버전만** 켜거나 끈다. 끝나면 `$returnPath`로 돌아가며 결과 알림을 보여 준다. 다른 주소는 콘솔 첫 화면으로 돌아간다.

## 공유 자료

애드온 자료 하나를 `(자료 종류, 번호)`로 등록한다(예: `template`, 42). 내용은 애드온 표에 그대로 두고 플랫폼은 소유·학교·공개 범위·공동 편집자만 관리한다.

- `registerShared($creator, $itemType, $itemId, $scope = null, $schoolKey = null)`: 자료를 만들 때 부른다. 학교는 만든 사람의 기본 학교이고 `$schoolKey`를 주면 만든 사람이 속한 학교여야 한다. 공개 범위 기본값은 `school`(학교 내부). 이미 등록된 자료는 바뀌지 않고 그대로 돌려준다.
- 공개 범위: `private`(나만: 만든 사람과 공동 편집자), `school`(학교 내부), `site`(사이트 공개: 모든 학교가 열고 복제). 바꾸기와 공동 편집자 지정은 공유 패널에서 만든 사람만 한다.
- `sharedItem()` → `AddonSharedItemV1`(`itemType`, `itemId`, `schoolKey`, `creatorUserId`, `scope`) 또는 **`null`**.
- `canViewShared()` / `canEditShared()` → `true`·`false` 또는 **`null`**. 고치기는 만든 사람과 공동 편집자만이다. 학교 관리자는 볼 수 있지만 고치지 못한다. 로그인하지 않은 사람은 사이트 공개 자료만 볼 수 있고 아무것도 고치지 못한다.
- `visibleSharedIds($userId, $itemType, $limit = 200, $offset = 0)`: 그 사람이 열 수 있는 등록 자료 번호(최근 번호 먼저, 한 번에 500개 이하). 로그인하지 않으면 빈 목록이다.
- `sharingPanelHtml($viewer, $itemType, $itemId, $returnPath)`: 편집 화면에 넣는 "공개 범위 · 편집 권한" 부분. 플랫폼 Action `oj_content_sharing_save`로 저장한다. 등록되지 않은 자료는 빈 문자열.
- `forgetShared()`: 애드온이 자료를 지울 때 부른다.
- `transferShared($actor, $itemType, $itemId, $newCreator)`: 학교 관리자가 떠나는 교사의 자료를 같은 학교 교사에게 넘긴다. 변경 기록이 남고 두 교사에게 알림이 간다.

### 기존 자료 (`null`)

`null`은 "한 번도 등록되지 않음"이다. 업그레이드 전부터 있던 자료가 여기에 해당한다. 애드온은 이때 **지금까지의 규칙**(예: 작성자 또는 운영 권한)을 그대로 적용하고, 화면에는 공유 패널을 그리지 않는다. 등록은 새로 만든 자료부터 하거나, 만든 사람이 분명한 기존 자료를 애드온 업그레이드 단계에서 한 번에 등록한다. 만든 사람을 알 수 없는 자료를 임의의 교사로 등록하지 않는다.

```php
$shared = $schools?->sharedItem('template', $id);
$canEdit = $shared === null
    ? $legacyCanEdit($userId, $id)          // 등록 전: 지금 규칙
    : $schools->canEditShared($userId, 'template', $id) === true;
```

## 공개 계약 요약

- `AddonSchoolRuntimeContextV1::schools(): AddonSchoolGatewayV1`
- `AddonSchoolGatewayV1`: 위 메서드 24개
- DTO: `AddonSchoolDefaultV1`, `AddonTeacherDefaultV1`, `AddonSharedItemV1`(`SCOPES` 상수)
- 예외: `AddonSchoolExceptionV1::problem(): AddonApiProblemV1`
- 플랫폼 Action: `oj_school_default_switch`(교사 버전 전환), `oj_content_sharing_save`(공유 패널, 2.6.0 5단계에서 추가)

## 학생의 담당 교사 (`AddonLearnerTeachersV1`)

게이트웨이가 `AddonLearnerTeachersV1`도 구현하면 `learnerTeacherIds($learnerUserId)`로 그 학생을 가르치는 교사 목록을 얻습니다. 학생이 속한 활성 그룹(학급)의 담당자·운영자, 그 학생이 참여 중이거나 그 그룹이 연결된 수업의 담당자·공동 강사입니다.

교사 분기를 학생에게 적용할 때 씁니다. 예: 공개 목록이라면 학생의 학교 기본값과, 담당 교사들의 `teacherDefault(...)->effectiveValue()`를 합쳐(하나라도 열면 열림) 학생 화면에 적용합니다. 담당 교사가 없으면 학교 기본값을 씁니다. 수업·세션처럼 맥락이 분명한 화면에서는 그 맥락의 담당 교사 값을 우선합니다.
