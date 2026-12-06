# 호환, 가져오기, 릴리스 구현 기준
문서 상태: 구현 반영  
작성일: 2026-06-14  
대상 플러그인: `oj-ai-dashboard`

<!-- HARNESS: compatibility-import-release -->
<!-- HARNESS: output-import-completion -->

## 1. Shortcode 호환

기존 공개 진입점은 `Compatibility` 모듈에서 새 대시보드 mount로 연결한다. 기본 alias는 중립 이름으로 제공하고, 현장별 기존 shortcode 이름은 `oj_ai_dashboard_legacy_shortcode_map` 필터로 추가한다.

기본 연결:

- `ai_dashboard`
- `ai_teacher_dashboard`
- `ai_student_dashboard`
- `ai_class_dashboard`
- `ai_feedback_dashboard`

호환 기능은 `oj_ai_dashboard_legacy_shortcode_compat_enabled` 필터로 끌 수 있다.

## 2. 기존 데이터 가져오기

기존 데이터 가져오기는 `POST /oj-ai/v1/import/legacy/preview`와 `POST /oj-ai/v1/import/legacy/commit`으로 처리한다. 두 요청 모두 로그인, nonce, `oj_ai_dashboard_import_data` 권한을 요구한다.
가져오기는 자동 실행하지 않는다. 콘솔 또는 독립 관리자 `데이터 가져오기` 화면의 미리보기 버튼으로 중복과 차단 항목을 확인하고, 사용자가 가져오기 버튼을 누른 경우에만 commit을 수행한다.

지원 target:

- `worksheet_template`
- `roster_student`
- `assessment_result`
- `feedback`
- `special_note`
- `report`

중복 기준은 `source_type`, `source_key`, `source_id` 조합이다. preview는 기존 imported item과 payload 내부 중복을 찾아 `duplicate_count`와 `duplicates`로 반환한다. commit은 `overwrite_existing`이 없으면 중복 항목을 `skipped`로 남기고, `overwrite_existing`이 있으면 기존 target id를 재사용한다.

가져오기 상태는 `oj_ai_import_runs`, `oj_ai_import_items`에 기록한다. 항목 상태는 `imported`, `skipped`, `failed` 중 하나로 저장한다.

같은 화면에서 학생 명단 CSV/XLSX는 `/academic/roster/preview`, `/academic/roster/commit`으로 처리하고, 활동지 템플릿은 `/worksheets/template-import/preview`, `/worksheets/template-import/commit`, `/worksheets/{id}/template-export`로 가져오기와 내보내기를 수행한다.

## 3. 검증

주요 흐름 검증은 다음 명령으로 묶어 실행한다.

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\scripts\check-quality.ps1
```

Plate 시각 회귀는 `tests/fixtures/plate-editor-visual.html`와 `npm run check:plate` 기준을 유지한다. 브라우저 기반 확인에서는 toolbar, floating toolbar, slash menu, context menu, portal root가 편집 영역 및 관리자 shell에 가려지지 않는지 본다.

## 4. 릴리스 후보 패키지

릴리스 후보 패키지는 다음 명령으로 생성한다.

```powershell
npm run release:package
```

결과물은 `dist/oj-ai-dashboard-<version>.zip`에 생성한다. 패키지는 플러그인 폴더를 포함하며 `.git`, `.agents`, `.codex`, `node_modules`, `vendor`, `dist`는 제외한다.

### 1.7.0 평가 프로젝트 공유

교사 화면에서 평가 프로젝트를 파일로 옮길 때 플랫폼의 평가 공유 제공자 필터로 프로젝트, 활동지, 첨부와 루브릭을 복원합니다. 공개 API 1.15.0 소스에 `AddonAssessmentProblemsV1`과 `AddonPracticeTemplateV1`이 추가된 조합을 검증했습니다. 대시보드의 등록 진입점과 교사용 화면 변경을 반영해 `scripts/fingerprint-release-boundaries.mjs`로 배포 경계 지문을 다시 산출했습니다. 데이터베이스와 REST 경계의 지문은 이전과 같습니다.

1.7.1에서는 혼합 수업이 가리키는 활동지 한 건을 배포 시점의 원본 및 기준 판과 함께 복원합니다. 작업공간은 교사에게 새 활동지 편집 주소를 반환합니다. 학생에게는 새 활동지와 같은 그룹·대상·일정을 확인한 뒤 해당 그룹 배포 주소를 반환합니다.

