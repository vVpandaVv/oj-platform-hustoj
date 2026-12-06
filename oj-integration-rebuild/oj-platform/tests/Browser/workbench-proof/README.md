# 코어 작업줄 브라우저 검증

루트에서 기존 로컬 WordPress/MariaDB 감사 하네스와 Playwright/Chrome을 사용한다. 실행 대상 URL 입력은 받지 않는다. 직전 공식 ZIP과 동봉 SHA-256을 대조한 뒤 새 임시 사이트에만 소스 파일을 덮어쓴다. 일반 코어에서 사용하는 PRIMM 1.3.7은 공식 ZIP 그대로다. 사이트와 DB는 종료 시 정리한다.

```powershell
python -B oj-integration-rebuild/oj-platform/tests/Browser/workbench-shell.py normal
python -B oj-integration-rebuild/oj-platform/tests/Browser/workbench-shell.py judge0
```

- 일반: 2.13.4 기반 2.13.5 소스. Judge0: 2.6.0-judge0.7 기반 2.6.0-judge0.8 소스. 최종 설치 ZIP이나 운영 사이트 시험은 아니다.
- 독립 WordPress 세션에서 비관리자 담당교사, 참여 학생, 해당 수업·그룹에 미배정된 계정을 검사한다. PRIMM의 두 교사는 별도 그룹을 담당하며 설정 권한이 다르다.
- 수업·그룹 화면에서 320, 390, 768, 1440 및 720 CSS px로 실제 링크, 메뉴 열기, Esc 초점 복귀, 수평 넘침을 검사한다. 720px은 좁아진 레이아웃 시험이지 브라우저 자체의 확대율 측정은 아니다.
- 일반 성적표의 실제 데이터가 있는 표는 별도 `tests/Browser/group-assessment-matrix.cjs`로 검사한다. PHP 그룹 핸들러가 합성 결과를 렌더하고 브라우저에서 5개 평가 열, 20개 학생 행, 표 내부 이동, 세부 점수 및 학생 격리를 확인한다. WordPress 시험의 빈 성적표와 구분한다.
- `normal/`, `judge0/`에는 성공한 시험의 선택된 화면과 관찰값만 보존한다. 쿠키, 비밀번호, DB 덤프, 학생 원본 데이터는 보존하지 않는다. 실제 판정 서버 실행·PRIMM 평가 생성·관리 설정 저장은 범위 밖이다.

## 관찰 결과

WordPress 7.1 / MariaDB 11.4.10에서 일반 27건, Judge0 25건이 통과했다. 일반 코어는 기존 격리 루브릭 하네스의 별도 합성 판정 DB를 연결했다. 연결하지 않은 초기 시험에서는 참여 학생의 `/classes/{id}/submissions`가 500이었다. 연결한 시험에서는 같은 학생 경로가 200이었다. 미설정 환경의 오류 처리를 이 작업에서 고치거나, 직전 ZIP에서도 같은 HTTP 응답이었다고 검증한 것은 아니다.

일반판 PRIMM 목록은 1440px에서 열린 별도 로컬 내비 0개, breadcrumb 0개였다. 두 교사는 서로 다른 그룹을 담당했다. 설정 권한 보유자는 작업줄의 `기능 화면 → 설정` 링크로 200 응답과 보관기간 입력란을 확인했고, 설정 권한이 없는 교사는 목록 200, 설정 링크 0개, 설정 직접 접근 403이었다. 캡처는 내비게이션 증거이며 PRIMM 활동 데이터 로딩 완료나 저장 검증을 뜻하지 않는다.
