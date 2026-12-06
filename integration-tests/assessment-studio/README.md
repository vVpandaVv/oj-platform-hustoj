# 교사 평가 단계 Chromium 통합 검사

두 애드온과 공통 플랫폼 CSS가 있는 워크스페이스에서만 실행하는 선택 검사입니다. 각 애드온의 단독 검사는 이 폴더 또는 다른 애드온을 불러오지 않습니다.

루트에서 `node integration-tests/assessment-studio/chromium.cjs --evidence`를 실행합니다. Playwright 모듈과 Chromium이 기본 경로에 없으면 `PLAYWRIGHT_MODULE` 및 `PLAYWRIGHT_CHROMIUM_EXECUTABLE`을 지정합니다. 화면과 글꼴은 로컬 소스에서 읽고 REST 요청은 합성 응답으로 처리합니다. 미등록 요청은 검사에 실패합니다. 화면 기록은 시스템 임시 폴더에만 남깁니다. 실제 PHP 응답 경계는 각 애드온의 SQLite 검사에서 검증합니다.
