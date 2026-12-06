# 수업 자료와 그룹 평가 검증

이 검사는 운영 사이트의 플러그인을 전환하지 않는다. WordPress용 플랫폼과 선택형 애드온을 대상으로 하며 Standalone, Judge0 배포판과 연구 참여 기록은 평가 자료 공급자가 아니다.

## 확인 순서

1. 플랫폼의 `tools/run-tests.php`를 실행한다. PHP 테스트 환경에는 플랫폼 필수 확장과 회귀 테스트용 PDO SQLite가 있어야 한다. 수업 설정 변경 충돌, 기존 문제 공개·제출 정책, 그룹 범위, 학생 결과 공개 경계, Excel용 CSV와 API 호환성을 검사한다.
2. 이 폴더의 `providers.php`는 읽기자료·수업자료·교실 도구·개념 체험의 실제 제공자와 테스트용 WordPress 데이터를 대조한다.
3. `oj-integration-rebuild/oj-platform/tests/Integration/workspace-wordpress.py --matrix`는 로컬 WordPress, PHP 8.3과 Windows용 MariaDB로 임시 사이트를 만든다. 설치 경로가 다르면 `--wp`, `--php`, `--db-bin`을 지정한다. 외부 DB·운영 자격 증명을 사용하지 않는다.
4. 실데이터 경로 검사: 같은 수업에 레슨과 네트워크 실습실을 넣고 WordPress에서 하나씩 비활성화·재활성화한다. 각 단계는 별도 PHP 프로세스다. 비활성 중 편집 후에도 DB에 원래 참조와 순서가 남는지, 활성 도구만 선택하고 열 수 있는지 검사한다.
5. 단독 활성화 검사: 16개 활동 공급자를 각각 **코어와 해당 플러그인만** 활성화한 상태에서 부팅하고 실제 등록 여부를 확인한다. 이 검사는 개별 콘텐츠 작성·채점 전 과정을 대신하지 않는다. 원본 도구별 결과와 공개 정책은 각 플러그인의 평가 연동 테스트로 확인한다.
6. `workspace-wordpress.py --gradebook`은 격리 사이트의 두 그룹에 타자 평가를 배포하고 한 학생만 실제 시험을 종료한다. 교사 성적표·학생 할 일·다른 그룹 격리를 확인하며 시험 시간 때문에 1분 이상 걸린다.

단독 활성화 대상은 AI 활동지, ML 실습, 코드랩, PRIMM, 피지컬 컴퓨팅, 논술 문답, 에듀게임, 교실 도구, 읽기자료, 수업자료, 개념 체험, 코드 아레나, 집중도 관찰, 네트워크·논리회로·운영체제 실습이다. 연구 확장은 학생 배포·평가 원본이 아니므로 이 목록에 넣지 않는다.

## 제출 현황과 성적표 브라우저 검증

`node group-workflow-browser.cjs`는 실제 PHP 그룹 경로 핸들러가 합성 계정에 반환한 HTML과 코어 CSS를 Chromium에서 연다. 데스크톱·모바일 너비에서 제출 현황 → 담당 성적표 → 상세 미리보기로 이동하고, 학생에게 비공개 점수·기준이 전송되지 않는지 검사한다. PHP와 Playwright 설치가 별도 경로인 경우 `PHP_BINARY`, `PLAYWRIGHT_PATH`, `PLAYWRIGHT_EXECUTABLE_PATH`로 지정한다. 운영 사이트 로그인이나 실제 애드온 응시를 대신하는 검사는 아니다.

## 활동별 교사 화면

- 활동지 배포 회귀: 이 디렉터리에서 `node worksheet-deployment-browser.mjs`를 실행한다. PHP(pdo_sqlite)와 Playwright Chromium이 필요하며 별도 설치는 `PHP_BINARY`, `PLAYWRIGHT_PATH`, `PLAYWRIGHT_EXECUTABLE_PATH`로 지정한다. 운영 사이트나 외부 AI 없이 합성 그룹 40명의 배포, 제출 현황, 공식 답안, 응답 필드와 데스크톱·모바일 폭을 제품 CSS 그대로 검사한다. 선택적으로 `WORKSHEET_BROWSER_EVIDENCE` 디렉터리에 화면 캡처를 남긴다.
- `class-block-form.cjs`: 기본 수업 편집 폼의 블록 선택·재정렬·한 번 저장·재개방과 학생 화면.
- `ml-deployment-browser.cjs`: 그룹 한 번 선택, 배포 확인, 제출 원문, 교사 확정과 학생 공개 분리.
- `addon-teacher-status-browser.cjs`: 코드랩·PRIMM의 이전 선택 복구, 원문 열람, 비공개 필드 검사.
- 피지컬 컴퓨팅과 논술 문답: [두 도구의 Chromium 통합 검사](../assessment-studio/README.md). 개별 도구의 단위 검사는 독립적으로 실행한다.
- 집중도 관찰: [일회용 WordPress·MySQL 업그레이드 검사](../../focus-tracker/tests/real-wordpress/workspace-native.py). 실제 사용자 대신 합성 관찰 기록을 사용한다.
- 전체 패키지 대조: `python verify-performance-packages.py --assessment-studio`. 버전별 원본과 최신 ZIP의 SHA-256, ZIP CRC, 배포한 화면·서버 코드와 작업본 일치를 확인한다.

## 확인해야 할 경계

그룹 성적표 회귀는 이 폴더에서 실행한다. `php worksheet-matrix-fixture.php 40`은 실제 활동지 제공자와 코어 조회를 연결해 40명 × 2개 활동지의 기록 및 SELECT 수를 검사한다(PDO SQLite 필요). `node worksheet-matrix-browser.cjs`는 31명 × 2개 활동지를 데스크톱·모바일 너비에서 열어 모든 학생 페이지, 상세 링크, 미공개 점수의 학생 비노출을 검사한다. `python worksheet-matrix-mariadb.py --php <PHP 실행파일> --db-bin <MariaDB bin 폴더>`로 일회용 로컬 MariaDB에서도 쿼리 수를 대조할 수 있다.

- 수업 편집에서 자료를 배치해도 원본의 배포 대상, 학생 권한, 채점 결과는 바뀌지 않는다.
- 도구가 없거나 원본이 비공개인 경우 담당자는 누락 위치를 확인할 수 있지만 학생은 제목·주소를 받지 않는다.
- 비활성화와 영구 삭제는 다르다. 같은 원본 ID의 자료가 살아 있고 접근 권한이 돌아와야 연결이 복원된다.
- 조회 실패는 미응시나 0점으로 바꾸지 않는다. 교사 화면의 점수·루브릭과 학생이 볼 수 있는 공개 결과를 구분한다.
- 실습실 입장·일반 게임 이용·자기 집중도 확인은 평가 배포나 성적이 아니다.
