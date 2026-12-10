# 에이전트 작업 지침 (Codex 등)

이 폴더(`wp-content/plugins` 루트)의 최상위 규칙은 `AGENT.md`이다. 작업 전에 `AGENT.md`와 `_release-kit/README.md`를 읽고 따른다.

개발 작업 전에는 반드시 [개발 문서 관리 규칙](docs/dev-specs/README.md), [전체 문서 색인](docs/dev-specs/index.html), [공통 목차·용어](docs/dev-specs/_build/common.json)와 대상 플러그인의 `docs/dev-specs/<플러그인 ID>/spec.json`을 읽는다. 여러 플러그인에 걸친 변경이면 관련 문서를 모두 확인한다.

핵심 요약:
- 모든 텍스트 파일은 UTF-8(BOM 없음)으로 저장한다.
- 코드·기능·권한·데이터·API·UI/UX·설정·설치·검증 방법을 변경하면 같은 작업에서 해당 개발 문서 원본과 근거·검증 내용을 갱신하고 HTML·Word·색인을 재생성한다. 문서가 미반영된 상태로 완료·릴리스하지 않는다.
- 개발 문서가 없는 기능은 관련 장에 추가한다. 문서 변경이 불필요한 조사·단순 정리는 그 이유를 완료 보고에 명시하며, 버전 숫자만 맞춰 동기화했다고 보고하지 않는다.
- 설치 ZIP과 설치 안내서는 `_release-kit\release.cmd`(package / docs / all / check)로만 만든다.
- 패키지 출력은 `_releases/<플러그인>/<버전>/`에만 둔다. 릴리스된 버전은 덮어쓰지 않는다.
- 설치 안내서 원본은 `_release-kit/guides/`에서 편집한다. `_releases/latest/`는 생성물이다.
- 작업 종료 전에 `_release-kit\release.cmd check`를 통과시킨다.
