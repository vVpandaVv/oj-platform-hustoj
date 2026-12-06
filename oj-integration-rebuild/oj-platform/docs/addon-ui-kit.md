# 애드온 UI 키트 (Addon API 1.13, 플랫폼 2.6.0)

D-010(`docs/d-010-unified-ux-ui.html`) 설계를 애드온에서 쓰는 방법입니다. 애드온 화면은 플랫폼 셸 안에 그려지고, 플랫폼 CSS(`oj-ui-system.css`)와 JS(`oj-ui.js`)는 항상 먼저 로드됩니다. 애드온은 색, 버튼, 표, 알림을 새로 만들지 않고 아래 토큰과 클래스를 씁니다.

## 1. 지켜야 할 규칙

- 색은 `--ojp-*` 토큰만 씁니다. 애드온 CSS에 hex 값을 새로 정의하지 않습니다.
- `:root`나 `html`, `body`, `button` 같은 전역 선택자에 스타일을 걸지 않습니다. 모든 규칙은 애드온 루트 클래스 아래에 둡니다.
- 확인은 `window.confirm`/`alert` 대신 `data-ojp-confirm` 또는 `OJP.confirm()`을 씁니다.
- 아이콘은 이모지 대신 플랫폼 Lucide 스프라이트를 씁니다.
- 메뉴는 애드온당 1개입니다. 하위 화면은 로컬 내비(아래 3절)로 보여 줍니다. Addon API 1.13을 요구하는 애드온이 2개 이상 등록하면 설치 단계에서 거부됩니다.
- 사이드바 위치는 애드온이 선언한 그룹 그대로입니다. 플랫폼이 옮기지 않습니다(3.1절).

## 2. 토큰

| 용도 | 토큰 |
|---|---|
| 글자 | `--ojp-color-ink`, `--ojp-color-ink-2`, `--ojp-color-muted`, `--ojp-color-tertiary` |
| 면 | `--ojp-color-surface`, `--ojp-color-elevated`, `--ojp-color-subtle`, `--ojp-color-bg-grouped` |
| 채움(회색 반투명) | `--ojp-color-fill`, `--ojp-color-fill-2`, `--ojp-color-fill-strong` |
| 선 | `--ojp-color-line`, `--ojp-color-line-strong`, `--ojp-color-separator` |
| 강조 | `--ojp-color-primary`, `--ojp-color-primary-hover`, `--ojp-color-accent-bg`, `--ojp-color-on-accent` |
| 상태 | `--ojp-color-success`, `-warning`, `-caution`, `-danger`, `-info` (각각 `-bg` 있음) |
| 채점 결과 | `--ojp-verdict-pe`, `-limit`(시간·메모리·출력 초과), `-re`, `-ce` (각각 `-bg` 있음). 맞음·틀림은 `success`·`danger` 색을 씁니다 |
| 모서리 | `--ojp-radius-xs` 6 · `-sm` 8 · `-md` 12 · `-lg` 16 · `-xl` 22 · `-pill` |
| 글자 크기 | `--ojp-text-large-title` 32 · `-title1` 26 · `-title2` 21 · `-title3` 18 · `-body` 15 · `-callout` 14 · `-subhead` 13 · `-footnote` 12 · `-caption` 11 |
| 간격 | `--ojp-space-1`~`8` (4 8 12 16 24 32 40 56) |
| 그림자·재질 | `--ojp-shadow-1`, `--ojp-shadow`, `--ojp-shadow-3`, `--ojp-color-material`, `--ojp-color-scrim` |
| 글꼴 | `--ojp-font-sans`(Pretendard), `--ojp-font-mono` |
| 움직임 | `--ojp-duration`, `--ojp-ease`, `--ojp-ease-spring` |

다크 모드에서는 같은 토큰이 어두운 값으로 바뀝니다. 토큰만 쓰면 다크 모드가 저절로 맞습니다.

## 3. 메뉴와 로컬 내비 (D-011)

### 3.1 사이드바 그룹

애드온은 콘솔 메뉴를 하나만 등록하고, 아래 그룹 중 하나를 직접 선언합니다. 플랫폼은 선언한 그룹에 그대로 보여 주며 애드온 이름으로 위치를 바꾸는 표를 두지 않습니다. 학생용 공개 메뉴도 같은 그룹을 씁니다.

| 그룹 키 | 사이드바 이름 | 들어가는 애드온 |
|---|---|---|
| `classes` | 수업 › 수업 도구 | 교사가 수업 중 쓰는 도구·평가: 교실 도구, 학습자료, 읽기자료, 집중도 평가, 활동지 평가, 논술 문답 평가 |
| `learning_support` | 에듀플레이 | 학생이 즐기는 활동: 교육 게임, 코드 아레나, 개념 체험 |
| `practice` | 실습 | 실습실·시뮬레이터: 코드 실습실, ML 실습, PRIMM, 네트워크·운영체제·논리회로 실습, 피지컬 컴퓨팅 |
| `operations` | 운영 › 애드온 | 관리자 전용 도구 |

교사 기능이 없는 애드온은 콘솔 메뉴를 만들지 않고 학생 메뉴만 둡니다.

### 3.2 로컬 내비

```php
$builder->consoleMenu(new AddonConsoleMenuDefinitionV1(
    'addon.oj_code_arena.menu', '코드 아레나', 'learning_support',
    'addon.oj_code_arena.sessions', Capabilities::TEACH, 20
));
// 플랫폼 2.1.0 이상에서만 있는 기능이므로 확인하고 부른다.
if ($builder instanceof AddonConsoleLocalNavBuilderV1) {
    $builder->consoleLocalNav(new AddonConsoleLocalNavItemV1(
        'addon.oj_code_arena.nav-sessions', '수업 게임', 'addon.oj_code_arena.menu', 'addon.oj_code_arena.sessions', 10
    ));
    $builder->consoleLocalNav(new AddonConsoleLocalNavItemV1(
        'addon.oj_code_arena.nav-bank', '문제은행', 'addon.oj_code_arena.menu', 'addon.oj_code_arena.bank', 20
    ));
}
```

`AddonConsoleLocalNavBuilderV1`은 기존 `AddonManifestBuilderV1`과 따로 둔 인터페이스입니다. 테스트용 가짜 빌더나 2.0.x 플랫폼은 이 인터페이스를 구현하지 않으므로, 위처럼 `instanceof`로 확인합니다. `AddonPageResponseV1::page()`도 같은 이유로 `method_exists(AddonPageResponseV1::class, 'page')`로 확인한 뒤 씁니다.

- 플랫폼이 세그먼트를 **페이지 머리말(`ojp-page-header`) 바로 아래**에 그립니다. 플랫폼 화면과 같은 자리, 같은 마크업(`ojp-local-nav-bar > ojp-local-nav`)입니다. 머리말이 없는 화면은 본문 맨 위에 그리므로, 모든 콘솔 화면은 `ojp-page-header`로 시작합니다.
- 하위 화면에서도 사이드바의 부모 메뉴를 강조합니다. 콘솔 화면은 모두 로컬 내비 구획에 넣습니다. 추가·편집처럼 구획이 아닌 화면은 목록 구획의 화면으로 열거나 `navigationMenuKey`를 씁니다.
- 사용자가 권한을 가진 구획만 보입니다. 보이는 구획이 하나뿐이면 내비를 그리지 않습니다.
- 메뉴 자신의 화면이 구획에 포함돼야 합니다. 없는 메뉴·화면을 가리키거나 같은 화면을 두 번 넣으면 매니페스트가 거부됩니다.
- **설정은 마지막 구획 `설정`**입니다. wp-admin 설정 화면(`add_options_page` 등)이나 화면 속 설정 상자를 두지 않습니다.
- 주 행동(만들기·추가)은 머리말 오른쪽 `ojp-heading-actions`에 둡니다. 세그먼트 줄에 버튼을 섞지 않습니다.

### 3.3 항목 안 화면

수업 하나, 평가 하나처럼 한 항목 안으로 들어간 화면은 목록 구획 대신 **그 항목의 탭이나 단계 막대 한 줄**만 보여 줍니다.

```html
<header class="ojp-page-header">
  <div><a class="ojp-back-link" href="…">‹ 평가 목록</a><p class="ojp-eyebrow">논술 문답 평가</p><h1>1학기 논술 평가</h1></div>
  <div class="ojp-heading-actions">…</div>
</header>
<nav class="ojp-tabs" data-ojp-item-nav aria-label="평가 단계">…</nav>
```

- `data-ojp-item-nav`가 있으면 플랫폼은 로컬 내비를 그리지 않습니다. 같은 화면에 내비가 두 줄 생기지 않습니다.
- 항목 막대는 머리말 바로 아래 한 곳에만 둡니다. 화면마다 머리말 위로 옮기거나 숨겼다 보였다 하지 않습니다.
- 목록으로 돌아가는 링크는 제목 위에 둡니다.

### 3.4 측면 패널

- 왼쪽: 고르는 목록(학생 명단, 목차, 예제·부품 목록, 받은 제출).
- 오른쪽: 고른 것을 다루는 패널(속성 검사기, 채점, 도움말, 실행 결과).
- 애드온이 플랫폼 사이드바·셸을 숨기거나 폭을 바꾸지 않습니다. 넓은 화면이 필요하면 아래 레이아웃을 씁니다.

## 4. 페이지 응답: 레이아웃과 다크 모드

```php
return AddonPageResponseV1::page('문제은행', $html);                 // 기본 폭, 밝은 화면
return AddonPageResponseV1::page('노트북', $html, 'immersive');      // 사이드바를 아이콘 막대로 접는 몰입형
return AddonPageResponseV1::page('기록', $html, 'wide', true);       // 넓게 + 다크 모드 지원
```

- `layout`: `standard`(목록·설정), `wide`(표·작업대: 콘솔 최대 폭 해제), `immersive`(편집기·노트북·게임·전광판: 사이드바를 왼쪽 아이콘 막대로 접고 전체 폭 사용).
- 한 애드온 안에서 목록·설정은 `standard`, 작업 화면은 `wide`나 `immersive`처럼 화면 종류에 맞춰 고릅니다.
- `supportsDarkMode`: 애드온 CSS가 토큰만 쓰는 경우에만 `true`로 둡니다. 기본값과 기존 `html()`은 밝은 화면을 유지합니다.

## 5. 부품

| 부품 | 마크업 |
|---|---|
| 페이지 머리말 | `<header class="ojp-page-header"><div><p class="ojp-eyebrow">코드 아레나</p><h1>문제은행</h1><p>설명</p></div><div class="ojp-heading-actions">버튼</div></header>` |
| 버튼 | `ojp-button` + `--primary`(한 화면에 하나) / `--tinted` / `--plain` / `--danger`, 크기 `--small` `--large` |
| 표 | `<div class="ojp-table-wrap"><table class="ojp-table">…` |
| 알림(계속 남는 상태) | `ojp-notice ojp-notice--info|success|warning|danger` |
| 배지 | `ojp-status-badge ojp-status-badge--success|warning|danger|info|neutral` |
| 채점 결과 배지 | 톤 class 뒤에 `ojp-verdict ojp-verdict--ac|wa|pe|tle|mle|ole|re|ce|pending|manual`을 붙입니다(플랫폼 2.2.1). 결과마다 색이 달라 한눈에 구분됩니다. 상태를 색 하나로 뭉치지 마세요 |
| 화면 안 탭 | `<nav class="ojp-tabs"><a class="ojp-tab is-active">…` |
| 빈 상태 | `ojp-empty-state` (한 문장 + 한 가지 행동) |
| 입력 | `ojp-field` > `label` + `ojp-input` / `ojp-select` / `ojp-textarea` |

## 6. JS (`window.OJP`)

```js
// 되돌릴 수 없는 작업 확인: Promise<boolean>
OJP.confirm({ title: '선택한 팀 3개를 삭제할까요?', message: '팀원 소속도 함께 사라집니다.', confirmLabel: '3개 삭제', destructive: true })
  .then(function (ok) { if (ok) { /* 삭제 */ } });

// 완료 알림
OJP.toast('공개 설정을 저장했습니다');
OJP.toast('저장하지 못했습니다', 'danger');
```

폼 버튼은 스크립트 없이 `data-ojp-confirm="질문"`만 붙여도 같은 시트가 열립니다. `ojp-button--danger` 버튼이면 확인 버튼이 빨간색이 됩니다.

## 7. 문구

안내·오류는 합니다체, 버튼은 짧은 동사(저장, 추가, 편집, 삭제, 내보내기, 가져오기, 다운로드)입니다. 복구할 수 있으면 "보관", 복구할 수 없으면 "삭제"라고 씁니다. 자세한 표는 D-010 11장을 따릅니다.

## 8. 학교 기본값과 교사 분기 (D-013)

학교마다 공통으로 맞추는 수업용 설정(게임 공개, 평가 기준, 추천 자료 목록 등)은 플랫폼의 학교 기본값 장치에 저장합니다. 사이트 전체에 하나뿐인 운영 정책(서버, AI, 보관 기간)은 여기에 넣지 않습니다.

- 학교 관리자가 저장하면 학교 기본값의 새 판(v1, v2 …)이 됩니다. 변경 기록에 남고, 그 학교의 다른 학교 관리자와 자기 버전을 쓰는 교사에게 알림이 갑니다.
- 교사가 저장하면 학교 기본값은 그대로 두고 그 교사의 버전이 생깁니다. 어느 판에서 갈라졌는지 기록합니다.
- 교사는 언제든 "학교 기본값으로 돌아가기"를 할 수 있고, 자기 버전은 남아 "이전 내 버전 다시 쓰기"로 되살립니다. 자동으로 덮어쓰지 않습니다.
- 학생에게는 그 학급(그룹)을 맡은 교사의 값이 적용됩니다.

설정 화면 맨 위, 페이지 머리말 바로 아래에 상태를 한 줄로 보여 줍니다.

```html
<div class="ojp-fork-banner ojp-fork-banner--own" role="status">
  <span><strong>내 버전 사용 중</strong> · 학교 기본값 v3에서 11월 20일 분기 · 학교 기본값이 v4로 바뀌었습니다</span>
  <span class="ojp-fork-banner__actions"><button class="ojp-button ojp-button--small ojp-button--tinted">차이 보기</button>
  <button class="ojp-button ojp-button--small ojp-button--plain">학교 기본값으로 돌아가기</button></span>
</div>
<div class="ojp-fork-banner" role="status"><span>학교 기본값 v4를 따르는 중</span>
  <span class="ojp-fork-banner__actions"><button class="ojp-button ojp-button--small ojp-button--plain">이전 내 버전 다시 쓰기</button></span></div>
```

애드온은 Addon API 1.14의 `AddonSchoolGatewayV1`로 씁니다. `teacherDefaultBannerHtml()`이 이 상태 줄을 그리고, 돌아가기·되살리기 단추는 플랫폼이 처리합니다. 학교 기본값과 사이트 설정을 나누는 기준, 공유 자료 규칙은 `docs/addon-api-1.14.md`에 있습니다.
