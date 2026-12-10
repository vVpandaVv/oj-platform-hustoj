# OJ 공통 실시간 허브

코드아레나, 교육게임, 교실도구의 실시간 연결을 하나의 Node.js 서비스에서 처리합니다. 각 플러그인의 설치 스크립트는 별도 서비스를 만드는 대신 공통 허브에 해당 모듈을 등록하는 호환 진입점입니다.

## 설치 진입점

먼저 OJ Platform과 사용할 플러그인의 ZIP을 WordPress에 설치합니다. Ubuntu/Debian 서버에서 **설치된 코어**의 공통 설치 명령을 실행합니다. `<WP_ROOT>`는 `wp-config.php`와 `wp-settings.php`가 있는 절대 경로이며 PHP 버전은 웹 서버와 일치시킵니다.

```bash
sudo bash <WP_ROOT>/wp-content/plugins/oj-platform/resources/server/install.sh realtime <WP_ROOT> 8.3 --apply --addon oj-code-arena
sudo bash <WP_ROOT>/wp-content/plugins/oj-platform/resources/server/install.sh realtime <WP_ROOT> 8.3 --apply --addon edu-games
sudo bash <WP_ROOT>/wp-content/plugins/oj-platform/resources/server/install.sh realtime <WP_ROOT> 8.3 --apply --addon teaching-tools
```

Judge0 코어를 사용한다면 설치된 코어 폴더의 같은 `resources/server/install.sh`를 사용합니다. 실제 WordPress 경로와 설치된 PHP 버전을 지정해야 합니다. `php8.3`처럼 지정한 버전의 PHP CLI가 필요합니다. 전체 서버를 새로 설치하는 저장소 루트의 `install.sh`는 이 명령의 대체 경로가 아닙니다.

처음 등록하거나 연결 설정을 바꿀 때는 각 플러그인의 설정 화면에서 발급한 `ojhub1.` 설정 코드를 숨김 입력으로 붙여 넣습니다. 자동화에서는 표준 입력으로 전달하며 코드 자체를 명령 인자에 넣지 않습니다. 기본 nginx 사이트가 아니라면 명령 끝에 해당 사이트 파일의 절대 경로를 추가합니다. 이미 등록한 모듈의 코드만 갱신하려면 같은 명령 끝에 `--update`를 추가합니다. 이 경우 기존 인증키·포트·경로와 다른 모듈의 설정을 보존하고 새 설정 코드를 요구하지 않습니다. 처음 등록하지 않은 모듈에는 `--update`를 사용할 수 없습니다.

| 대상 모듈 | 기본 연결 경로 | 계속 사용할 수 있는 기존 진입점 | nginx 파일명 |
| --- | --- | --- | --- |
| `oj-code-arena` | `/arena` | `oj-code-arena/game-server/install.sh` | `oj-code-arena.conf` |
| `edu-games` | `/edu-games-live` | `edu-games/realtime-server/install.sh` | `oj-realtime-edu-games.conf` |
| `teaching-tools` | `/classroom-live` | `teaching-tools/realtime-server/install.sh` | `oj-realtime-hub.conf` |

기존 진입점은 플러그인 ZIP에 동봉한 `common-server`를 사용하고, 개발 저장소에서는 `_shared/oj-realtime-hub`로 연결됩니다. 기존 명령과 nginx 파일명은 호환성을 위해 유지합니다. 모듈 설치 순서는 자유롭습니다. 세 모듈을 사용하더라도 실행 서비스는 다음 하나입니다.

- 설치 경로: `/opt/oj-realtime-hub`
- 서비스: `oj-realtime-hub.service`
- 신규 설치 내부 주소: `127.0.0.1:3210`
- 모듈별 설정: `config.json`의 `apps`, 코드·상태: `modules/<app-id>`

nginx는 모듈별 연결 경로를 같은 내부 서비스로 전달합니다. 다른 사이트의 설정, 겹치는 연결 경로, 불명확한 nginx 사이트는 자동으로 합치지 않고 설치를 중단합니다. 변경 전 사본을 남기며 서비스 전환이나 연결 검사에 실패하면 기존 설정과 서비스 상태를 복원합니다. 기존 코드아레나 전용 서버와 교실도구 서버의 이관도 공통 설치 프로그램에서 처리합니다. 운영 설치 절차와 필요한 패키지는 [서버 설치 안내](../../_release-kit/guides/_server.md)를 참고합니다.

## 개발·검증

```bash
npm ci
npm test
```

`realtime-addon.json`의 허용 파일만 모듈에 복사하며 앱별 인증키와 채널을 분리합니다. 회귀 검증은 실제 세 모듈의 등록 순서, 모듈 동봉 파일, WebSocket 연결, 업데이트 보존, nginx 충돌 거부를 확인합니다. 설치 명령 검증은 격리된 파일·명령 fixture를 사용하므로 운영 nginx나 systemd를 변경하지 않습니다.
