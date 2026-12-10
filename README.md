# OJ Platform · HUSTOJ

이 브랜치는 시스템 상태 화면의 후속 작업을 보관합니다. 설치용 배포본은 [main](https://github.com/vVpandaVv/oj-platform-hustoj/tree/main)에서 확인합니다.


WordPress 기반 프로그래밍 수업 플랫폼입니다.

## 폴더

| 경로 | 용도 |
| --- | --- |
| [source/](source/) | 플랫폼·애드온별 코드 |
| [_releases/](_releases/) | 플러그인별 배포 ZIP |
| [_release-kit/guides/](_release-kit/guides/) | 설치 안내 |
| [developer-kit/](developer-kit/) | 공개 API 명세·애드온 개발 예제 |
| [docs/](docs/) | 개발 문서 |

## 개발 시 필수 참조

[개발 문서 관리 규칙](docs/dev-specs/README.md)과 [제품별 개발 문서 색인](docs/dev-specs/index.html)을 먼저 확인합니다. 대상 제품의 `spec.json`과 공통 기준을 읽고 개발하며, 구현 변경은 같은 작업에서 개발 문서와 HTML·Word·색인에 반영해야 합니다. 이 의무는 [AGENTS.md](AGENTS.md), [AGENT.md](AGENT.md)와 개발 하네스에 적용되어 있습니다.

## 설치 환경

Ubuntu 24.04 LTS · HUSTOJ 공식 최신 배포 · WordPress 6.6 이상 · PHP 8.3 이상

새 Ubuntu 24.04 서버에서 [설치 스크립트](install.sh)를 실행합니다.

```bash
curl -fL https://github.com/vVpandaVv/oj-platform-hustoj/raw/main/install.sh -o install.sh && bash install.sh
```

기본값은 서버 IP의 HTTP 주소와 테스트 이메일입니다. 관리자 아이디와 비밀번호(앞뒤 공백 없이 8~128자)는 설치 중 직접 입력합니다. 비밀번호는 화면에 표시되지 않으며 확인을 위해 두 번 입력합니다.

| 주요 옵션 | 기본값 |
| --- | --- |
| `--site-url URL` | 서버 IP의 HTTP 주소 |
| `--admin-email EMAIL` | `admin@example.test` (HTTPS는 실제 연락처 입력) |
| `--admin-user NAME` | 설치 중 입력. 지정하면 아이디 질문 생략 |
| `--title "이름"` | `OJ Platform` |
| `--plugin-zip PATH` | 동봉된 최신 OJ Platform ZIP |

HUSTOJ·Docker 채점 환경, nginx·MariaDB·PHP 8.3 확장, 한국어 WordPress·WP-CLI·OJ Platform, 컴파일·실행·SPJ 도구를 설치합니다. HTTPS 주소를 지정하면 인증서와 자동갱신을 설정합니다.

HUSTOJ 설치 출력과 주기적인 실행 상태를 화면에서 확인할 수 있습니다. [서버 준비](_release-kit/guides/_server.md)에 전체 설치 목록, 옵션, 로그 확인과 재개 명령이 있습니다.

1. [Ubuntu 서버 준비](_release-kit/guides/_server.md)
2. [OJ Platform 설치](_release-kit/guides/oj-platform.md)
3. 플러그인별 ZIP을 WordPress 관리자에서 설치합니다.

## 업데이트

[업데이트 기록](CHANGELOG.md)에서 플러그인별 버전과 주요 변경 사항을 확인할 수 있습니다.

설치된 OJ Platform에 최신 배포 ZIP을 적용합니다.

```bash
cd ~/oj-platform-hustoj && git pull --ff-only && sudo bash update.sh
```

계정·자료·설정을 유지하며, 변경 전에 DB·기존 플랫폼·설정 파일을 `/var/backups/oj-platform/updates/`에 백업합니다. 같은 버전이면 변경 없이 끝납니다.

배포 ZIP 경로: `_releases/<플러그인>/<버전>/<파일>.zip`
