# 이달의 발견 · 서버 PHP 준비

이 폴더의 `install.sh`는 기존 WordPress 서버의 **PHP 확장 준비**를 묶어 실행합니다. 플러그인 ZIP을 WordPress에 업로드해 이 파일을 준비한 다음, 서버에 SSH로 접속해 실행합니다. 활성화와 학교·AI·RSS 설정은 준비가 끝난 뒤 WordPress와 OJ 콘솔 화면에서 진행합니다.

## 실행 전 확인

- Ubuntu/Debian Linux와 systemd에서 이미 실행 중인 PHP-FPM을 사용합니다. 이 스크립트는 새 WordPress·FPM 서버를 설치하지 않습니다.
- PHP는 **8.3 이상의 8.x**를 지정합니다. 예시의 `8.3`은 실제 WordPress 웹 요청을 처리하는 FPM 버전으로 바꿉니다. CLI 기본 `php` 버전만 보고 선택하지 않습니다.
- 예시 WordPress 경로는 `/home/judge/src/web`입니다. 다른 서버라면 `wp-settings.php`·`wp-load.php`·`wp-config.php`가 있는 실제 WordPress 루트 및 플러그인 파일 경로를 맞춥니다. 이 준비 도구는 루트 안의 `wp-config.php`가 심볼릭 링크가 아닌 일반 파일이어야 합니다.
- 지정한 버전의 FPM 서비스가 loaded·active여야 합니다. 예를 들어 PHP 8.3은 `php8.3-fpm`입니다. 웹 서버가 다른 PHP 소켓을 사용하는 문제를 이 스크립트가 고치지는 않습니다.

WordPress **도구 → 사이트 건강 → 정보 → 서버**에서 웹 PHP 버전을 확인하고, nginx PHP 처리 소켓과 FPM 서비스가 같은 버전인지 공통 서버 준비 7단계에서 확인합니다. 기존 서버 백업은 공통 20단계를 따릅니다.

## 명령

먼저 도움말을 읽습니다. 이 명령은 시스템을 바꾸지 않습니다.

```bash
bash '/home/judge/src/web/wp-content/plugins/oj-science-webzine/resources/server/install.sh' --help
```

준비 상태를 무변경 점검합니다. `--check`는 root를 강제하지 않지만, FPM 설정을 읽을 권한이 필요하므로 다음처럼 `sudo` 실행을 권장합니다.

```bash
sudo bash '/home/judge/src/web/wp-content/plugins/oj-science-webzine/resources/server/install.sh' \
  webzine '/home/judge/src/web' '8.3' --check
```

확장이 빠져 있으면 SSH에서 다음을 실행합니다. **패키지 설치와 FPM 재시작이 있으므로 점검 시간에 실행합니다.**

```bash
sudo bash '/home/judge/src/web/wp-content/plugins/oj-science-webzine/resources/server/install.sh' \
  webzine '/home/judge/src/web' '8.3' --apply
```

마지막으로 같은 `--check`를 다시 실행해 준비 완료를 확인합니다. `webzine`, WordPress 절대경로, PHP 주·부 버전, `--check` 또는 `--apply`를 모두 지정합니다. 모드를 생략하면 적용하지 않고 사용법 오류로 끝납니다. 전체 인수 뒤의 `--help`도 무변경 도움말입니다.

## 적용 범위

`--apply`만 root 권한이 필요합니다. 실행 잠금 뒤 다음 순서로 처리합니다.

1. 지원 OS·WordPress 파일·지정 PHP 버전과 기존 FPM 서비스를 확인하고, 기존 FPM 설정의 `-t` 검사도 먼저 통과해야 패키지 작업을 시작합니다.
2. `apt-get update` 후 같은 버전의 `php8.3-cli`, `php8.3-mbstring`, `php8.3-xml`을 설치합니다. PHP 버전을 바꾸면 패키지 이름도 해당 버전으로 맞춥니다. 별도 저장소를 추가하지 않고 검사 명령은 `php8.3`처럼 버전을 지정해 실행합니다.
3. `phpenmod -v 8.3 -s cli mbstring simplexml`과 `-s fpm`을 각각 실행합니다.
4. CLI·FPM에서 mbstring과 SimpleXML을 확인하고 해당 FPM의 `-t` 설정 검사를 실행합니다.
5. 지정한 FPM 서비스를 다시 시작하고 `is-active`로 상태를 확인합니다.

`mbstring`은 한글 글자 수·자르기와 UTF-8 검사, `SimpleXML`은 RSS·Atom 해석에 사용합니다. SimpleXML은 Ubuntu/Debian의 PHP XML 패키지에 포함됩니다. SQLite 확장은 설치하지 않습니다.

패키지 명령에는 `NEEDRESTART_MODE=l`을 사용해 needrestart가 재시작 대상을 목록으로만 제시하게 합니다. 패키지 자체 설치 스크립트의 서비스 재시작까지 막는 보장은 아닙니다. 스크립트가 명시적으로 다시 시작하는 대상은 지정한 PHP-FPM 서비스입니다.

DB·`wp-config.php`·nginx·기존 SQLite·원고·WordPress 자료의 소유권·권한·예약 작업은 자동 변경하지 않습니다. 플러그인 활성화·OJ 설정 저장·데이터 이관·스케줄 등록도 실행하지 않습니다. 이전 SQLite 자료는 설치 안내의 **23-4 명시 이관**을 따릅니다.

## 결과와 실패 처리

| 종료 코드 | 의미 |
| --- | --- |
| 0 | 도움말 출력 또는 준비 점검·적용 완료 |
| 1 | 미준비, 읽기 권한 부족, 지원 환경 불일치 또는 단계 실행 실패 |
| 2 | 인수 누락·잘못된 모드·PHP 버전 형식 등 사용법 오류 |

첫 실패에서 후속 단계를 중단합니다. 이미 설치된 패키지는 남으며 자동으로 제거하거나 이전 상태로 되돌리지 않습니다. 로그의 실패 항목을 해결한 뒤 같은 버전·경로로 `--check`와 필요한 `--apply`를 다시 실행합니다. 패키지 저장소 연결이나 지정 버전 패키지 제공 여부도 서버에서 확인합니다.

준비 완료 후 WordPress에서 웹진을 활성화하고 OJ의 애드온 승인·명시 권한과 콘솔 설정을 확인합니다. 설정의 **서버 준비** 창은 같은 SSH 명령을 선택·복사하는 안내이며 브라우저에서 서버 셸을 실행하지 않습니다.
