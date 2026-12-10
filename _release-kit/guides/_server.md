# 서버 준비 (순서대로)

Ubuntu 24.04 LTS에 HUSTOJ와 OJ 플러그인을 설치하기 위한 서버 작업입니다. 위에서부터 **명령을 한 줄씩** 입력하고 `Enter`를 누릅니다.

## 새 서버 자동 설치

### 실행

새 Ubuntu 24.04 amd64 서버에서 실행합니다.

```bash
curl -fLO https://github.com/vVpandaVv/oj-platform-hustoj/raw/main/install.sh && bash install.sh
```

기본 주소는 서버 IPv4의 HTTP 주소이며, 관리자 이메일은 테스트용 `admin@example.test`입니다. 공개 저장소의 `main` 브랜치를 `~/oj-platform-hustoj`에 내려받아 설치합니다.

도메인으로 운영할 때는 주소와 이메일을 지정합니다. 도메인의 DNS를 서버 IP에 연결하고 외부에서 80·443 포트에 접속할 수 있게 준비합니다.

```bash
bash install.sh \
  --site-url https://oj.school.kr \
  --admin-email admin@school.kr
```

### 옵션

| 옵션 | 기본값 | 하는 일 |
| --- | --- | --- |
| `--site-url URL` | 서버 IPv4의 `http://` 주소 | WordPress 주소와 nginx 호스트 이름. `https://` 주소이면 인증서 발급·적용과 HTTP → HTTPS 이동을 설정합니다. |
| `--admin-email EMAIL` | HTTP 테스트는 `admin@example.test` | WordPress 관리자 연락처와 인증서 연락처. HTTPS에서 생략하면 실제 이메일을 한 번 입력받습니다. |
| `--admin-user NAME` | 설치 중 입력 | 처음 만들 WordPress 관리자 로그인 아이디. 지정하면 아이디 질문을 생략합니다. |
| `--title "이름"` | `OJ Platform` | WordPress 사이트 이름 |
| `--plugin-zip PATH` | 저장소에 동봉된 최신 OJ Platform ZIP | 사용할 설치 ZIP. 같은 폴더에 해당 `.zip.sha256` 파일을 둡니다. |
| `--help`, `-h` | — | 도움말을 표시합니다. |

`Set new administrator username`에서 새 사이트 관리자 아이디를 정합니다. 비밀번호(앞뒤 공백 없이 8~128자)는 화면에 표시되지 않으며 확인을 위해 두 번 입력합니다. 설치 후 다음 명령으로 접속 주소·아이디·비밀번호·DB 정보를 확인합니다.

```bash
sudo cat /var/lib/oj-platform-installer/credentials.txt
```

### 설치되는 프로그램과 설정

| 구분 | 설치·설정 내용 | 적용 조건 |
| --- | --- | --- |
| HUSTOJ | 공식 저장소의 최신 소스, `judged`·`judge_client`, `jol` DB, 공식 설치기의 Docker 채점 환경 | 항상 |
| 공식 설치기 보조 서비스 | Redis, fail2ban, PHP 캐시 확장; memcached는 공식 설치기의 메모리 조건에 따라 설치 | 공식 HUSTOJ 설치 단계 |
| 웹 서버·DB | nginx, MariaDB, PHP 8.3 CLI·FPM | 항상 |
| PHP 확장 | MySQL, XML·DOM·XMLWriter, mbstring, intl, zip, curl, GD, bcmath, SQLite3, OPcache, OpenSSL·fileinfo 확인 | 항상 |
| WordPress | 최신 한국어판, WP-CLI, 관리자 계정, 서울 시간대, 고유주소 | 항상 |
| OJ Platform | 동봉 ZIP 설치·활성화, 플랫폼 스키마·권한 설치, 채점 DB 연결, 테스트데이터 설정 | 항상 |
| 컴파일·실행 도구 | GCC·G++, make, 기본 JDK, Python 3·venv·pip, Node.js·npm | 호스트에 설치 |
| Python 패키지 | NumPy, pandas, Matplotlib | 호스트에 설치 |
| SPJ·저장소 권한 | bubblewrap, prlimit, AppArmor 프로필, ACL, `www-data`·`judge`의 테스트데이터 접근 권한 | 항상 |
| 설치·검사 도구 | Git, curl, wget, ca-certificates, OpenSSL, tar, rsync, unzip, util-linux, iproute2, hostname, libfcgi-bin | 항상 |
| 예약 작업 | cron과 1분 주기의 `oj-wordpress-cron.timer` | 항상 |
| HTTPS | Certbot·nginx 플러그인 설치, 인증서 발급·nginx 적용·`certbot.timer` 자동갱신 등록 | 프로그램은 항상 설치, 인증서 설정은 HTTPS 주소일 때 |

`/home/judge/src/web`을 백업한 뒤 내용을 모두 삭제하고 WordPress로 교체합니다. 채점기·테스트데이터와 `jol` DB는 유지합니다. WordPress DB는 `oj_wordpress`로 분리하고, `/home/judge/etc/judge.conf`의 아이디·비밀번호를 그대로 사용합니다. WordPress 비공개 작업 폴더는 웹 루트 밖 `/home/judge/oj-platform-private`에 만듭니다.

### 설치 화면과 로그

HUSTOJ 단계는 설치 출력을 화면에도 표시하고, 10초마다 경과시간·마지막 출력 이후 시간·실행 PID·프로세스 이름·상태를 표시합니다. 공식 설치 단계에는 3시간 실행 제한이 적용됩니다. 공식 설치 프로세스가 끝나면 종료 코드를 표시하고 DB·채점기 상태를 검사합니다. 출력 없는 시간이 길어지면 표시된 프로세스 상태와 로그를 함께 확인합니다.

표시는 다음과 같습니다. `tasks`는 인수를 제외한 프로세스 이름입니다.

```text
[HUSTOJ] elapsed=120s pid=2140 silent=10s state=S tasks=timeout,bash,make,g++
[HUSTOJ] finished exit_code=0 elapsed=840s
```

| 로그 | 용도 |
| --- | --- |
| `/var/lib/oj-platform-installer/hustoj-progress.log` | 비밀번호를 가린 화면 표시용 로그 |
| `/var/lib/oj-platform-installer/hustoj-install.log` | 공식 설치기의 전체 원본 출력. root 전용 `600` 권한 |

새 설치의 화면 표시용 로그를 다른 터미널에서 볼 수 있습니다. `Ctrl+C`는 이 로그 보기만 끝냅니다.

```bash
sudo tail -n 40 -f /var/lib/oj-platform-installer/hustoj-progress.log
```

기존 버전으로 이미 실행 중이면 원본 로그에서 현재 출력되는 내용을 확인합니다.

```bash
sudo tail -n 40 -f /var/lib/oj-platform-installer/hustoj-install.log
```

### 오류 해결 후 이어서 실행

다운로드 오류로 중단된 경우에도 내려받은 저장소의 **내부 설치기**에 `--resume`을 지정합니다. 저장된 주소·계정·HUSTOJ 버전과 완료 단계에서 이어서 확인하며 실행합니다.

```bash
cd ~/oj-platform-hustoj
git pull --ff-only
sudo bash _release-kit/install/ubuntu24.sh --resume
```

설치 잠금 오류가 나면 잠금을 보유한 프로세스를 확인합니다.

```bash
sudo fuser -v /run/oj-platform-installer.lock
```

이전 버전의 설치가 끝났는데 `judged`만 잠금을 보유한 경우, Ubuntu 서버를 재부팅한 후 위 명령으로 설치를 이어갑니다.

### 플랫폼 업데이트

설치가 완료된 사이트에서 실행합니다.

```bash
cd ~/oj-platform-hustoj && git pull --ff-only && sudo bash update.sh
```

최신 OJ Platform 배포 ZIP의 체크섬과 요구 버전을 확인합니다. 같은 버전이면 변경 없이 끝납니다. 새 버전이 있으면 DB·기존 플랫폼·설정 파일을 `/var/backups/oj-platform/updates/`에 백업하고, 잠시 점검 모드에서 코드와 스키마를 갱신합니다. 사이트 계정·자료·설정은 유지합니다.

중단된 업데이트는 같은 명령을 다시 실행하면 백업해 둔 패키지로 이어갑니다. 완료 후 점검 모드를 해제하고 기존 예약 작업을 복원합니다. 설치 ZIP을 직접 지정할 때는 `sudo bash update.sh --plugin-zip /경로/oj-platform.zip`을 사용하며, 같은 폴더에 `.zip.sha256` 파일을 둡니다.

아래는 수동 설치 절차입니다.

- 웹 루트: `/home/judge/src/web` (WordPress가 설치된 곳)
- PHP 버전: 8.3
- 명령 안의 `oj.school.kr`은 예시입니다. **반드시 내 도메인으로 바꿔서** 입력합니다. 보안 업데이트·헤더 확인 예시는 운영 대상 `judge.codingpanda.kr`을 사용하며, 다른 사이트에서는 해당 주소도 내 도메인으로 바꿉니다.
- `[sudo] password`가 나오면 서버 비밀번호를 입력합니다(화면에 보이지 않는 것이 정상).
- 한 번 입력한 명령은 방향키(↑)로 다시 불러와 고쳐 쓸 수 있습니다.

## vi 편집기 사용법

| 하고 싶은 일 | 키 |
|---|---|
| 글자 찾기 | `/찾을글자` 입력 후 `Enter` (다음 찾기 `n`) |
| 커서 위치에서 입력 시작 | `i` |
| 커서 아래에 새 줄을 만들고 입력 | `o` |
| 커서 위에 새 줄을 만들고 입력 | `O` (대문자) |
| 한 글자 지우기 | 입력 중이 아닐 때 `x` |
| 입력 끝내기 | `Esc` |
| 저장하고 나가기 | `Esc` → `:wq` → `Enter` |
| 저장하지 않고 나가기 | `Esc` → `:q!` → `Enter` |

입력 중에 마우스 오른쪽 버튼을 누르면 복사한 내용이 붙여 넣어집니다. 줄 맨 앞에 `#`을 넣으면 그 줄은 주석(사용 안 함)이 됩니다.

---

# A. 공통 필수

## 1. Ubuntu 24.04 LTS에 HUSTOJ 설치 (이미 설치된 서버는 건너뜀)

```
wget -O install-hustoj-ubuntu24.04.sh https://raw.githubusercontent.com/zhblue/hustoj/master/trunk/install/install-ubuntu24.04.sh
```

```
sudo bash install-hustoj-ubuntu24.04.sh
```

[공식 HUSTOJ 저장소](https://github.com/zhblue/hustoj)의 현재 Ubuntu 24.04 설치 스크립트를 내려받아 실행합니다. 설치가 끝나면 다음 단계로 진행합니다.

## 2. 시스템·PHP 보안 업데이트

모든 플러그인의 공통 작업입니다. 운영 중인 서버는 수업·채점·실시간 활동이 없는 시간에 **20단계의 DB·웹 파일·서버 설정 백업부터 완료**합니다. 새 서버에서 아직 보관할 자료가 없을 때만 백업을 건너뜁니다. 이 단계는 설치된 OS와 PHP 8.3 계열의 패키지를 갱신하며, OS 배포판이나 PHP 주 버전을 바꾸는 절차는 아닙니다.

먼저 OS, CLI·FPM 버전과 설치 패키지 전체 버전을 확인합니다.

```bash
cat /etc/os-release
```

```bash
php8.3 -v
```

```bash
sudo php-fpm8.3 -v
```

```bash
dpkg-query -W -f='${binary:Package} ${Version}\n' php8.3-common php8.3-cli php8.3-fpm nginx zlib1g
```

```bash
sudo systemctl status php8.3-fpm --no-pager
```

PHP 8.3-FPM이 실제 웹 요청을 처리하는지 WordPress **도구 → 사이트 건강 → 정보 → 서버**의 PHP 버전과 대조합니다. CLI 결과만으로 웹 PHP의 패치 적용을 판정하지 않습니다. FPM 버전이나 서비스가 다르면 이 문서의 8.3 명령을 그대로 실행하지 말고 실제 서비스와 설치 경로에 맞춥니다.

```
sudo apt update
```

패키지 목록 갱신이 성공한 뒤 설치 버전(`Installed`), 제공 버전(`Candidate`), 저장소 주소를 확인합니다.

```bash
apt-cache policy php8.3-common php8.3-cli php8.3-fpm nginx zlib1g
```

Ubuntu 공식 패키지는 [Ubuntu 보안 공지](https://ubuntu.com/security/notices)에서 **실제 OS 릴리스와 해당 PHP 패키지의 수정 버전**을 확인합니다. 배포판은 보안 수정을 기존 버전에 반영할 수 있으므로 `PHP 8.3.x` 숫자만 비교하지 않고 `dpkg-query`의 배포판 수정 번호까지 대조합니다. 별도 PHP 저장소를 사용한다면 그 공급자의 공지와 패키지 상태를 확인합니다. [PHP 지원 기간](https://www.php.net/supported-versions.php)도 함께 확인하며, 저장소 오류·지원 종료·보류 패키지가 있으면 이를 먼저 해결합니다.

예를 들어 [2026-10-21 PHP 보안 공지](https://www.php.net/archive/2026.php#2026-10-21-5)의 CVE-2026-109618·CVE-2026-109619는 업스트림 PHP 8.3.36에서 수정됐습니다. 같은 결함의 [Ubuntu USN-8948-1](https://ubuntu.com/security/notices/USN-8948-1)은 **Ubuntu 24.04 공식 PHP 8.3 CLI·FPM 패키지의 수정 버전을 `8.3.6-0ubuntu0.24.04.13`**으로 안내합니다. 숫자 표기가 달라도 배포판이 수정을 반영한 것입니다. 이 값은 해당 공지의 수정 기준이며, 앞으로도 최신 버전이라는 뜻은 아닙니다. 실제 OS·저장소에서 이 수정이 포함된 버전 또는 이후 보안 업데이트가 설치됐는지 확인합니다.

[2026-10-22 Ubuntu USN-8954-1](https://ubuntu.com/security/notices/USN-8954-1)의 zlib CVE-2026-85091은 특정 비차단 쓰기 처리의 메모리 오류로 서비스 중단이나 임의 코드 실행을 일으킬 수 있는 결함입니다. **Ubuntu 24.04의 수정 버전은 `zlib1g`와 `zlib1g-dev`의 `1:1.3.dfsg-3.1ubuntu2.3`**입니다. 개발 패키지가 이미 설치돼 있으면 함께 갱신하고, 이후 업데이트가 제공되면 그 버전을 사용합니다. 라이브러리 파일의 교체와 실행 중인 서비스에 대한 반영을 모두 확인해야 합니다.

```bash
sudo apt upgrade --simulate
```

변경 예정 패키지와 재시작 영향을 확인한 뒤 적용합니다.

```
sudo env NEEDRESTART_MODE=l apt upgrade
```

계속할지 물으면 `y`를 누릅니다. 기존 설정 파일을 바꿀지 묻는 경우에는 현재 설정을 보존하고 차이를 검토합니다. PHP 확장도 같은 8.3 저장소의 업데이트가 적용되는지 확인합니다. `NEEDRESTART_MODE=l`은 needrestart가 재시작 대상을 목록으로만 제시하게 합니다. 패키지 자체 설치 스크립트의 재시작까지 막는 설정은 아니므로, 시뮬레이션에서 containerd 등 사용 중인 서비스의 갱신이 보이면 해당 작업의 중단 영향을 먼저 확인합니다.

업데이트 후 재시작이 필요한 프로세스와 커널 상태를 읽기 전용으로 확인합니다. needrestart가 없으면 `sudo apt install needrestart`로 설치한 뒤 실행합니다.

```bash
sudo needrestart -r l
```

```bash
sudo php-fpm8.3 -t
```

검사가 성공하면 실행 중인 FPM을 새 패키지로 다시 시작합니다. 진행 중인 웹 요청은 중단될 수 있습니다.

```bash
sudo systemctl restart php8.3-fpm
```

```bash
sudo systemctl is-active php8.3-fpm
```

```bash
sudo nginx -t
```

nginx 검사까지 성공한 뒤 다시 불러옵니다. 검사 실패 시 reload하지 않고 오류 위치와 20단계 백업을 확인합니다.

```bash
sudo systemctl reload nginx
```

위 reload는 설정 변경을 적용하는 절차입니다. nginx나 zlib·OpenSSL 같은 공유 라이브러리를 갱신했다면 **nginx master도 새 라이브러리로 실행해야 하므로 reload만으로 마치지 않습니다.** 진행 중인 요청과 수업·채점 작업이 없는 유지보수 시간에 다음을 실행합니다. 이 재시작은 짧은 서비스 중단을 일으킬 수 있습니다.

```bash
sudo nginx -t
```

```bash
sudo systemctl restart nginx
```

```bash
sudo systemctl is-active nginx
```

```bash
sudo needrestart -r l
```

다른 재시작 대상도 실제 사용 중인 작업을 확인한 뒤 처리합니다. 중단을 피하려고 보류한 서비스는 이름과 유지보수 예정 시각을 기록하고, 재시작 전까지 해당 프로세스에는 수정된 라이브러리가 반영되지 않았다고 표시합니다.

`dpkg-query`, FPM 버전 및 사이트 건강의 PHP 버전을 다시 대조합니다. `Installed`와 `Candidate`가 같다는 사실만으로 모든 취약점이 해결됐다고 판정하지 않습니다. WordPress **대시보드 → 업데이트**에서 코어·테마·외부 플러그인의 업데이트도 확인하고, OJ 플러그인은 해당 설치 안내서에 따라 ZIP 교체와 필요한 스키마 갱신을 완료합니다.

기존 운영 서버는 5단계의 **GET 응답 헤더 확인**을 이어서 수행합니다. 브라우저에서 로그인·로그아웃, 비밀번호 복구 화면, 문제 조회, 시험 계정의 제출·결과, 관리자 화면을 확인합니다. 사용하는 애드온의 첨부파일·읽기자료와 실시간 교실도 확인합니다. 기능 오류가 발생하면 오류 로그와 변경 패키지·설정을 대조하고 백업 복구 또는 수정 절차를 진행합니다. 서비스가 정상이고 필요한 커널 업데이트의 재부팅 여부까지 확인한 뒤 점검을 마칩니다.

### 실행 중인 커널 확인

패키지 설치와 실행 중인 커널은 별개입니다. 다음 결과가 다르거나 재부팅 필요 파일이 있으면 새 커널이 아직 사용되지 않을 수 있습니다.

```bash
uname -r
```

```bash
dpkg-query -W -f='${binary:Package} ${Version}\n' linux-generic linux-image-generic
```

```bash
test ! -f /var/run/reboot-required || cat /var/run/reboot-required
```

재부팅을 보류하면 **새 커널 설치 완료·실행 중인 커널은 이전 버전·재부팅 예정 시각**을 기록합니다. 설치 완료를 커널 보안 수정의 활성화 완료로 표시하지 않습니다. 수업·채점·실시간 경기가 없는 유지보수 시간을 정하고 20단계 백업과 콘솔 복구 수단을 확인한 뒤에만 다음을 실행합니다. 패키지 설치 직후 자동으로 재부팅하지 않습니다.

```bash
sudo systemctl reboot
```

SSH 연결이 끊긴 뒤 서버가 돌아오면 다시 접속해 확인합니다.

```bash
uname -r
```

```bash
sudo systemctl is-active nginx php8.3-fpm
```

```bash
sudo systemctl --failed --no-pager
```

```bash
sudo needrestart -r l
```

새 커널 실행과 nginx·PHP-FPM·채점기·사용 중인 실시간 서비스의 정상 상태, 실제 로그인·문제 조회·시험 제출 결과를 확인한 뒤 재부팅 점검을 마칩니다.

### 실패 서비스의 사용 여부와 부팅 대기

실패 표시만으로 서비스를 미사용으로 판단하지 않습니다. 해당 부팅의 시작 오류와 실제 앱 설정·클라이언트·소켓·역의존성을 먼저 확인하고, 결과를 기록한 뒤 필요한 항목만 수정합니다. 인증정보·캐시 키와 값·설정 원문은 점검 기록에 복사하지 않습니다.

**memcached:** 현재 `judge.codingpanda.kr` 서버에서는 IPv6가 꺼져 있는데 `::1`에 바인딩하려다 실패한 것으로 확인했습니다. WordPress는 기본 캐시를 사용하고 `object-cache.php`·외부 객체 캐시가 없으며 PHP 세션은 `files`입니다. 앱·설정 파일, 다른 가상 호스트·컨테이너, 연결 소켓과 역의존성까지 확인해 사용처가 없다는 근거를 모았습니다. 다른 서버는 같은 결과가 확인될 때만 아래 정리를 선택합니다. PHP 확장이 설치됐다는 사실이나 잠깐 연결이 없다는 사실만으로 판단하지 않습니다.

```bash
sudo systemctl disable memcached.service
sudo systemctl reset-failed memcached.service
sudo systemctl is-enabled memcached.service
```

`disabled`를 확인하고 패키지와 `/etc/memcached.conf`는 보존합니다. 나중에 사용하는 앱이 생기면 `sudo vi /etc/memcached.conf`로 열어 `/-l`로 수신 주소를 찾고 실제 클라이언트의 IPv4·UNIX 소켓 접속 방식에 맞춥니다. 현재처럼 IPv6가 꺼져 있고 IPv4로 연결할 때는 `-l 127.0.0.1`로 제한한 뒤 `sudo systemctl enable --now memcached.service`와 상태·앱 연결을 확인합니다. 외부 전체 주소에 수신하도록 바꾸지 않습니다.

**networkd 부팅 대기:** 현재 서버는 networkd가 실제 네트워크를 관리하며 Docker·HUSTOJ·nginx가 `network-online.target`에 의존하므로 대기 서비스를 유지합니다. `eth0`은 유일한 기본 경로이고 정상 연결됐지만, 연결되지 않은 `eth1`·`eth2`·`eth3`도 필수 DHCP 대상으로 대기하여 120초 뒤 실패했습니다. 다른 서버에서는 인터페이스·기본 경로·역의존성을 먼저 확인합니다.

```bash
networkctl list --no-pager
ip route show default
sudo systemctl list-dependencies --reverse network-online.target --all --no-pager
```

20단계로 Netplan 원본을 백업하고, 현재 `eth0` 생성 파일의 SHA-256을 메모한 뒤 엽니다. 아래 파일명은 현재 서버 기준이므로 다른 서버에서는 실제 인터페이스와 원본 파일을 확인합니다. Netplan 원본은 연결 설정을 담으므로 root 소유를 확인하고 `600`으로 제한해 다른 사용자의 접근과 과도한 권한 경고를 방지합니다. 대상은 이 네트워크 설정 파일 하나입니다.

```bash
sudo sha256sum /run/systemd/network/10-netplan-eth0.network
stat -c '%a %U:%G %n' /etc/netplan/00-installer-config.yaml
sudo chmod 600 /etc/netplan/00-installer-config.yaml
sudo vi /etc/netplan/00-installer-config.yaml
```

`/eth1:`로 해당 블록을 찾고 `dhcp4`·`dhcp6`와 같은 들여쓰기로 `optional: true`를 한 줄 추가합니다. `/eth2:`와 `/eth3:`에도 각각 추가하되 **eth0의 주소·DHCP·기본 경로 설정은 유지**합니다. 기존 `optional`이 있으면 중복하지 않고 값을 맞춥니다. 저장 후 설정 파일만 생성합니다.

```bash
sudo netplan generate
sudo sha256sum /run/systemd/network/10-netplan-eth0.network
sudo systemctl cat systemd-networkd-wait-online.service
```

생성이 성공하고 eth0 파일 해시가 이전과 같으며, 생성된 wait-online의 **두 ExecStart 모두 eth0만 기다리는지** 확인합니다. 결과가 다르면 원인을 확인하기 전 다음으로 진행하지 않습니다.

```bash
sudo systemctl daemon-reload
sudo systemctl show systemd-networkd-wait-online.service -p ExecStart
sudo systemctl reset-failed systemd-networkd-wait-online.service
sudo systemctl start systemd-networkd-wait-online.service
sudo systemctl status systemd-networkd-wait-online.service --no-pager
```

`show`의 실제 로드 명령도 eth0만 포함하는지 확인한 뒤 `start`를 실행합니다. 성공한 oneshot은 `active (exited)`일 수 있습니다. 이 절차는 현재 대기 unit을 복구하고 다음 부팅용 설정을 준비하며, 실행 중인 네트워크 전체를 다시 적용하지 않습니다. `netplan apply`·networkd 재시작·`networkctl reload`는 이 복구에 필요하지 않습니다. SSH·사이트·채점기 상태를 확인하고 실제 시험 제출로 정상 판정을 확인한 뒤 마칩니다.

## 3. 도메인 연결 (nginx)

도메인 관리 사이트(가비아 등)에서 내 도메인의 **A 레코드**를 이 서버 IP로 먼저 등록해 둡니다.

```
sudo vi /etc/nginx/sites-enabled/default
```

- `/server_name` 으로 `server_name _;` 줄을 찾습니다.
- `_` 자리에 도메인을 적어 `server_name oj.school.kr;`로 바꾸고 저장합니다.

```
sudo nginx -t
```

`syntax is ok`, `test is successful`이 나와야 합니다.

```
sudo systemctl reload nginx
```

### 수업 시간대 HTTP·PHP·DB 대기 확인 (선택)

아래는 PHP 8.3 FPM과 nginx를 쓰는 사이트의 예입니다. 이미 같은 지표를 수집한다면 설정 변경 없이 그 기록을 사용합니다. 사이트 버전, 활성 FPM 풀과 nginx 가상 호스트를 먼저 확인하세요. 패키지 설치만으로 서버 설정이 변경되지는 않습니다.

1. 수업 전 점검 시간에 `sudo vi /etc/php/8.3/fpm/pool.d/www.conf`에서 실제 사이트 풀의 `[www]`를 찾아 `pm.status_path = /oj-fpm-status`, `pm.status_listen = /run/php/oj-class-status.sock`을 별도 줄에 지정합니다. 웹 요청용 소켓과 다른 경로입니다. 여러 사이트가 같은 풀을 쓰면 지표는 풀 전체 합계입니다.
2. `sudo nginx -T`에서 **해당 도메인의 실제 server 블록 파일**을 확인하고 `sudo vi`로 엽니다. 그 블록 안에 `location = /oj-fpm-status { return 404; }`를 추가합니다. 상태 소켓은 nginx에 연결하지 않습니다. 기존 FastCGI 상태 경로가 따로 있다면 그것도 외부에 공개하지 않습니다.
3. 웹 요청 시간이 기존 로그에 없다면 `sudo vi /etc/nginx/nginx.conf`의 `http {` 아래에 `log_format oj_class_timing '$msec $status $request_time $upstream_response_time';`를 넣고 해당 사이트의 server 블록에 `access_log /var/log/nginx/oj-class-timing.log oj_class_timing;`를 추가합니다. 기존 access_log 설정을 유지하고, 상속 중이었다면 원래 로그도 같은 레벨에 명시합니다. 이 추가 로그에는 URL·쿼리 문자열·IP·사용자명이 없습니다. 진단 후 추가 설정을 제거하거나 로그 순환을 설정합니다.
4. `sudo php-fpm8.3 -t`와 `sudo nginx -t`가 모두 성공한 뒤 nginx, PHP 순으로 `sudo systemctl reload nginx`, `sudo systemctl reload php8.3-fpm`을 실행합니다. 외부 주소의 상태 경로가 404인지 확인합니다. 로컬 조회용 `cgi-fcgi`가 없으면 Ubuntu에서 `sudo apt install libfcgi-bin`으로 설치합니다.
5. 수업 직전과 수업 중에 서버에서 아래를 실행합니다. 전체 요청 URL을 보여주는 `full` 출력은 필요하지 않습니다. 사이트의 기존 DB 관리 접속 방법으로 `SHOW GLOBAL STATUS LIKE 'Slow_queries';`도 수업 전후 같은 구간에서 비교합니다. 이 카운터는 DB 전체 합계로, 특정 플러그인의 원인을 단독으로 증명하지 않습니다.

```bash
for i in $(seq 1 60); do
  date -Iseconds
  sudo env REQUEST_METHOD=GET SCRIPT_NAME=/oj-fpm-status SCRIPT_FILENAME=/oj-fpm-status REQUEST_URI=/oj-fpm-status QUERY_STRING=json cgi-fcgi -bind -connect /run/php/oj-class-status.sock
  echo
  sleep 1
done
```

6. 같은 시각의 웹 요청 시간(p95·p99), `listen queue`, `idle processes`, `max children reached`의 변화와 CPU·메모리를 대조합니다. 대기가 반복되고 유휴 워커가 없으며 CPU·메모리와 DB 연결 수에 여유가 있을 때만 검증 서버에서 `pm.max_children`을 소폭 변경해 비교합니다. 채점 워커의 메모리도 남겨야 합니다. 대기가 줄지 않거나 오류가 늘면 원래 값으로 복구합니다. [PHP-FPM 상태 지표](https://www.php.net/manual/en/fpm.status.php)

7. 검증 서버에서는 가상 학생 40명으로 동시 입장, 문제 열기, 저장, 제출 **접수**를 각각 분리해 재시험합니다. 목표는 각 경로 오류 0건, p95 250ms 이하, p99 500ms 이하입니다. HUSTOJ의 채점 완료 시간과 AI 추론 시간은 이 접수 시간과 별도로 기록합니다. 실제 학생 제출이나 운영 DB에 모의 제출을 만들지 않습니다.

## 4. 방화벽

```
sudo ufw allow 'OpenSSH'
```

```
sudo ufw allow 'Nginx Full'
```

```
sudo ufw enable
```

질문에 `y`를 누릅니다. OpenSSH를 먼저 허용했으므로 접속이 끊기지 않습니다.

```
sudo ufw status
```

`OpenSSH`, `Nginx Full`이 `ALLOW`로 보이면 됩니다.

## 5. HTTPS 인증서

```
sudo apt install certbot python3-certbot-nginx
```

```
sudo certbot --nginx -d oj.school.kr
```

질문에 답합니다: 이메일 입력 → 약관 `Y` → 이메일 정보 제공 `N`. `Successfully deployed certificate`가 나오면 성공입니다.

```
sudo systemctl status certbot.timer
```

`active (waiting)`이면 인증서가 **자동 갱신**됩니다. `q`를 눌러 나옵니다.

```
sudo certbot renew --dry-run
```

`Congratulations, all simulated renewals succeeded`가 나오면 갱신 시험 성공입니다.

관리자 화면 **설정 → 일반**에서 "WordPress 주소"와 "사이트 주소"를 `https://oj.school.kr`로 바꾸고 저장합니다.

### HTTPS 응답 보안 헤더

모든 플러그인의 공통 작업입니다. 기존 운영 서버는 20단계에서 설정을 백업한 뒤 진행합니다. 아래 예시는 `judge.codingpanda.kr`의 HTTPS 인증서와 HTTP→HTTPS 이동이 정상인 상태를 전제로 합니다. 앱은 HTML의 프레임 제한·참조자 정책과 인증 화면의 캐시 금지를, nginx는 HTTPS의 HSTS와 전체 응답의 콘텐츠 형식 보호를 담당합니다.

```bash
sudo vi /etc/nginx/snippets/oj-security-headers.conf
```

새 파일에 `i`를 누르고 아래 내용을 넣습니다. 이미 파일이 있으면 `/Strict-Transport-Security`와 `/X-Content-Type-Options`로 찾아 같은 지시문을 중복 추가하지 않고 값을 맞춥니다.

```nginx
add_header Strict-Transport-Security "max-age=86400" always;
add_header X-Content-Type-Options "nosniff" always;
fastcgi_hide_header X-Content-Type-Options;
```

HSTS는 먼저 **하루(86400초)**로 시작합니다. HTTPS와 인증서 자동 갱신을 계속 확인한 뒤 기간을 늘리며, 별도 검토 없이 `includeSubDomains`나 `preload`를 추가하지 않습니다. 마지막 줄은 PHP-FPM이 보내는 같은 `nosniff` 헤더를 숨겨 nginx에서 한 번만 내보내기 위한 것입니다. CSP·`X-Frame-Options`·`Referrer-Policy`·`Cache-Control`은 이 스니펫에 넣지 않습니다. 앱의 화면별 정책을 그대로 전달해야 합니다.

```bash
sudo vi /etc/nginx/sites-enabled/default
```

1. `/server_name`으로 `judge.codingpanda.kr`이 포함된 서버를 찾고, `/listen`으로 **443 HTTPS `server { ... }` 블록**인지 확인합니다. 다른 파일을 사용하는 서버라면 실제 활성 사이트 파일을 엽니다.
2. 해당 HTTPS `server` 블록 안에 다음 한 줄을 추가합니다. 같은 include가 이미 있으면 추가하지 않습니다.

```nginx
include /etc/nginx/snippets/oj-security-headers.conf;
```

3. `/add_header`로 같은 블록과 포함된 설정을 살펴봅니다. HSTS·nosniff의 기존 중복 설정은 한 곳으로 합칩니다. 하위 `location`에 별도 `add_header`가 있으면 상위 헤더를 상속하지 않을 수 있으므로 **그 location에도 위 include를 한 번 추가**합니다. 기존 CSP 등을 무조건 지우지 말고 적용 대상을 확인합니다.
4. `/fastcgi_pass`로 PHP 처리 위치를 찾아 앱의 `Content-Security-Policy`, `X-Frame-Options`, `Referrer-Policy`, `Cache-Control`을 숨기거나 다른 값으로 바꾸는 설정이 없는지 확인합니다. CSP는 여러 번 보내면 정책들이 함께 적용되므로 서버에 같은 프레임 정책을 덧붙이지 않습니다. 기존 별도 정책이 필요하면 앱 정책과 함께 동작하는지 먼저 검토합니다.

`add_header`의 상속과 `always` 동작은 [nginx 공식 문서](https://nginx.org/en/docs/http/ngx_http_headers_module.html)를 참고합니다. 현재 nginx가 지원하는 지시문만 사용하며, 새 버전에만 있는 상속 지시문을 그대로 복사하지 않습니다.

```bash
sudo nginx -t
```

`syntax is ok`, `test is successful`일 때만 다시 불러옵니다.

```bash
sudo systemctl reload nginx
```

### GET 응답 헤더 확인

아래 명령은 페이지 본문을 버리는 **일반 GET**입니다. `curl -I`의 HEAD 결과만으로 판정하지 않습니다. 앱 ZIP을 교체하고 2단계의 PHP-FPM 재시작까지 마친 뒤 실행합니다.

```bash
curl --silent --show-error --max-time 20 --dump-header - --output /dev/null https://judge.codingpanda.kr/login
```

```bash
curl --silent --show-error --max-time 20 --dump-header - --output /dev/null 'https://judge.codingpanda.kr/login?mode=forgot'
```

```bash
curl --silent --show-error --max-time 20 --dump-header - --output /dev/null https://judge.codingpanda.kr/wp-login.php
```

```bash
curl --silent --show-error --max-time 20 --dump-header - --output /dev/null http://judge.codingpanda.kr/login
```

- HTTPS 응답: `Strict-Transport-Security: max-age=86400`, `X-Content-Type-Options: nosniff`가 각각 한 번씩 보이는지 확인합니다.
- OJ 로그인·복구 HTML: `X-Frame-Options: SAMEORIGIN`, CSP의 `frame-ancestors 'self'` 지시문, `Referrer-Policy: no-referrer`, `Cache-Control: private, no-store`, `X-Robots-Tag: noindex,nofollow`를 확인합니다. 헤더 이름의 대소문자와 쉼표 뒤 공백은 달라도 됩니다. 같은 로그인 화면의 비밀번호 재설정·계정 전환 mode에도 적용됩니다. 실제 복구 키가 포함된 URL이나 헤더 기록은 공유하지 않습니다.
- 일반 OJ HTML은 기본 `Referrer-Policy: strict-origin-when-cross-origin`과 `Cache-Control: private, no-store`를 사용합니다. 로그인 후 계정 설정·쪽지·제출·운영 화면도 저장하지 않습니다. 파일 응답·애드온 미리보기는 용도에 따라 별도 정책을 사용할 수 있습니다. 정적 자산까지 앱의 캐시 정책이나 CSP로 일괄 덮어쓰지 않습니다.
- HTTP 응답은 같은 주소의 HTTPS로 이동하는지 `Location`을 확인합니다. 별도 보안 플러그인·WAF를 사용한다면 실제 로그인 경로까지 속도 제한과 관리자 2단계 인증이 적용되는지 확인합니다.

헤더가 빠지거나 중복되면 실제 사이트 블록·하위 location 상속·PHP 전달 헤더·보안 플러그인·프록시/CDN 캐시 순서로 확인합니다. 보안 플러그인이나 nginx가 앱의 CSP·`X-Frame-Options`·`Referrer-Policy`를 제거하지 않도록 합니다. 변경 후 로그인과 관리자 화면, 파일·미리보기, 실시간 기능이 정상인지 브라우저에서도 확인합니다.

외부 캐시를 사용한다면 업데이트 전에 저장된 개인화 응답도 제거합니다. 캐시 플러그인·프록시·CDN의 관리 화면에서 페이지 캐시를 비우고, WordPress 로그인 쿠키가 있는 요청과 `/login`, `/user-settings`, `/messages`, `/submissions`, `/oj-console/` 경로를 캐시에서 제외합니다. `Cache-Control`과 `Set-Cookie`를 무시하고 HTML을 저장하도록 설정하지 않습니다. nginx에서 캐시를 직접 설정했다면 `sudo vi /etc/nginx/sites-enabled/default`로 열어 `/fastcgi_ignore_headers`와 `/proxy_ignore_headers`를 찾습니다. 해당 지시문의 값에 `Cache-Control` 또는 `Set-Cookie`가 있으면 그 항목을 제거하고, 값이 남지 않으면 해당 지시문 줄을 삭제합니다. 이 지시문이 없으면 추가하지 않습니다. 수정한 뒤 위의 `sudo nginx -t`와 `sudo systemctl reload nginx`를 실행합니다. 브라우저 개발자 도구의 네트워크 탭에서 본인 계정 페이지의 `private, no-store`를 확인하며 로그인 쿠키와 응답 본문은 공유하지 않습니다.

### 업로드 실행과 민감 파일 접근 차단

20단계로 nginx 설정을 백업한 뒤 실제 사이트 설정을 엽니다. 현재 서버는 `sites-enabled/default`가 실제 설정 파일이므로 다른 예제 파일을 수정하지 않습니다.

```bash
sudo vi /etc/nginx/sites-enabled/default
```

`/location ~`로 PHP 처리 블록을 찾고, **그 블록보다 위의 같은 HTTPS server 블록 안에** 다음을 추가합니다. 기존 보안 location이 있으면 중복하지 않고 같은 제한이 적용되는지 확인합니다.

```nginx
location ~* ^/wp-content/uploads/.*\.(?:php[0-9]*|phtml|phar)(?:/|$) {
    deny all;
}
location ~ /\.(?!well-known(?:/|$)) {
    deny all;
}
location ~* ^/wp-config\.php(?:[.~].*)?$ {
    deny all;
}
location = /wp-content/debug.log {
    deny all;
}
```

업로드 자료의 정적 열람과 인증서의 `.well-known` 경로는 유지하고, PHP로 실행될 수 있는 업로드·숨김 파일·설정 백업·디버그 로그의 직접 요청만 차단합니다. `sudo nginx -t` 성공 후 `sudo systemctl reload nginx`로 적용합니다. `/login`과 업로드된 정상 이미지, 사용하는 실시간 교실을 확인합니다. 제한을 확인하려고 실제 웹셸을 업로드하지 않습니다.

WordPress 설정 파일의 내용은 화면이나 채팅에 출력하지 않습니다. 웹 PHP가 `www-data:www-data`로 실행되고 현재 파일도 해당 소유자·그룹인 것을 먼저 확인한 경우 다음 권한으로 다른 로컬 사용자의 읽기를 제한합니다.

```bash
stat -c '%a %U:%G %n' /home/judge/src/web/wp-config.php
sudo chmod 640 /home/judge/src/web/wp-config.php
```

소유자·그룹이 다르면 PHP가 읽을 수 있는 그룹인지 먼저 확인합니다. 디버그 로그가 이미 있으면 내용은 출력하지 않고 크기·소유자·그룹만 확인한 뒤, 웹 PHP가 계속 기록할 수 있는 소유 관계일 때 권한을 제한합니다.

```bash
stat -c '%a %U:%G %s %n' /home/judge/src/web/wp-content/debug.log
```

```bash
sudo chmod 640 /home/judge/src/web/wp-content/debug.log
```

대용량 `debug.log`도 **삭제·비우기·덮어쓰기하지 않고 그대로 보존**합니다. 위 nginx의 직접 접근 차단과 파일 권한 제한을 함께 적용하고, 20단계 백업에 포함합니다. 파일 내용을 브라우저·채팅에 게시하지 않습니다.

```bash
sudo vi /home/judge/src/web/wp-config.php
```

`/DISALLOW_FILE_EDIT`로 기존 선언을 먼저 찾습니다. 있으면 값을 `true`로 바꾸고, 없으면 `/wp-settings.php`로 `require_once ABSPATH . 'wp-settings.php';`를 찾아 그 줄 **위에** 다음을 한 번 추가합니다.

```php
define('DISALLOW_FILE_EDIT', true);
```

이 설정은 WordPress 내장 테마·플러그인 코드 편집기를 제한하며 ZIP 교체 업데이트는 유지합니다. 저장 후 문법과 로그인·관리자 화면을 확인합니다.

```bash
php8.3 -l /home/judge/src/web/wp-config.php
```

### 기본 WordPress 로그인 입구 확인

OJ 로그인 런타임을 사용할 수 있는 설치 상태에서 환경 준비 검사를 통과하고 **로그인과 계정** 기능이 켜져 있으면, 위 `wp-login.php`의 일반 GET 응답은 **302**, `Location`은 `/login`이어야 합니다. 하위 폴더 설치는 해당 설치 경로가 앞에 붙습니다. 이동된 OJ 화면의 보안 헤더는 앞의 `/login` GET으로 확인합니다. 기본 로그인에 보낸 **POST는 303**으로 이동하며 입력한 아이디·비밀번호는 전달하지 않습니다. HEAD는 302를 사용하지만 GET 확인을 함께 진행합니다.

복구 입구도 자격증명 없이 일반 GET으로 확인합니다.

```bash
curl --silent --show-error --max-time 20 --dump-header - --output /dev/null 'https://judge.codingpanda.kr/wp-login.php?action=lostpassword'
```

`302`와 `/login?mode=forgot`로의 `Location`을 확인합니다. `retrievepassword`도 같은 화면으로 연결합니다. 기존 복구 메일의 `rp`·`resetpass` GET 링크는 `key`와 `login`만 OJ 비밀번호 재설정 화면으로 옮깁니다. 실제 복구 링크로 공개 점검을 수행하거나 키를 기록·공유하지 않습니다. 기본 회원가입 입구는 OJ `/register`로 연결하며, 데이터 이전용 제한 런타임에서는 `/login`으로 연결합니다.

초기 설치·업그레이드 대기처럼 OJ 로그인이 아직 가동되지 않는 상태, 환경 준비 오류 또는 **WordPress가 검증한 복구 모드**에서는 기본 로그인을 유지합니다. `interim-login`·`reauth` 같은 query 값만으로 예외가 열리지는 않습니다. 로그아웃(`logout`), 암호로 보호된 글(`postpass`), 요청 확인(`confirmaction`), 로그인된 관리자의 관리자 이메일 확인(`confirm_admin_email`)은 WordPress가 처리합니다. `/wp-admin/`, `admin-post.php`, `admin-ajax.php` 전체를 nginx에서 막지 않습니다.

업데이트 후 브라우저에서 `/login`으로 로그인한 뒤 `/wp-admin/`을 직접 열어 관리자 화면 접근을 확인합니다. 관리자 화면으로 자동 복귀하는지는 별도 동작이므로 기본 로그인 주소의 이동만으로 판정하지 않습니다. 관리자 세션 만료 시 재로그인 안내의 링크를 눌러 새 탭에서 OJ 로그인 화면이 열리는지도 확인합니다. 이 설정은 XML-RPC·REST·다른 플러그인의 인증까지 일괄 차단하지 않습니다.

### 로그인 장애 시 서버에서 비상 해제

OJ 로그인 장애로 관리자 화면에 들어갈 수 없을 때만 서버 관리자가 설정합니다. 20단계의 설정 백업을 확인한 뒤 다음 파일을 엽니다.

```bash
sudo vi /home/judge/src/web/wp-config.php
```

`/require_once`로 찾고 `n`으로 `require_once ABSPATH . 'wp-settings.php';` 줄까지 이동합니다. `O`를 눌러 **그 줄 위에** 다음 한 줄을 추가하고 저장합니다. 같은 상수가 이미 있으면 중복 선언하지 않고 값을 `true`로 바꿉니다.

```php
define('OJ_PLATFORM_ALLOW_WORDPRESS_LOGIN', true);
```

이 상수는 OJ가 등록하는 기본 로그인 입구 차단과 관리자 재인증 화면 설정을 함께 해제합니다. `https://judge.codingpanda.kr/wp-login.php`에서 기본 WordPress 로그인이 열리는지 확인하고 로그인 장애의 원인을 해결합니다. 저장한 설정이 바로 반영되지 않으면 2단계의 PHP-FPM 재시작 절차를 따라 다시 확인합니다.

복구를 마치면 같은 파일을 열어 `/OJ_PLATFORM_ALLOW_WORDPRESS_LOGIN`으로 찾고 추가했던 줄을 삭제합니다. 원래부터 선언돼 있던 설정이라면 기존 값으로 복원합니다. OJ `/login` 로그인과 `/wp-admin/` 접근, 기본 `wp-login.php` GET의 302 이동을 다시 확인합니다. 비상 해제 상수를 켠 채 점검을 마치지 않습니다.

## 6. phpMyAdmin (DB 관리 도구)

```
sudo apt install phpmyadmin
```

- 웹서버 선택 화면: **아무것도 선택하지 않고** `Tab`으로 `<Ok>`에 가서 `Enter` (HUSTOJ는 nginx 사용)
- dbconfig-common 설정: `<Yes>`
- phpMyAdmin 암호: 원하는 암호 입력 후 `<Ok>`

```
sudo ln -s /usr/share/phpmyadmin /home/judge/src/web/dpma
```

웹 주소 `/dpma`로 phpMyAdmin이 열리게 연결합니다. 이름(`dpma`)은 남이 추측하기 어려운 다른 이름으로 바꿔도 됩니다.

브라우저에서 `https://oj.school.kr/dpma`를 열어 로그인 화면이 나오면 성공입니다.

## 7. 짧은 주소 사용과 업로드 크기 (nginx)

WordPress와 OJ 화면 주소(`/oj-console/...`)가 열리도록 nginx 주소 규칙을 바꿉니다. 두 파일을 같은 방법으로 고칩니다.

```
sudo vi /etc/nginx/sites-enabled/default
```

1. `/try_files` 로 찾아 `try_files $uri $uri/ =404;` 줄을 `try_files $uri $uri/ /index.php?$args;`로 고칩니다. (`n`으로 다음 것도 찾아 모두 고침)
2. `/server_name` 으로 `server_name oj.school.kr;` 줄을 찾고 `o`를 눌러 아래에 다음 줄을 추가합니다(이미 `client_max_body_size` 줄이 있으면 값만 `136m`으로 고침).

```
client_max_body_size 136m;
```

3. 저장하고 나갑니다.

```
sudo vi /etc/nginx/sites-available/default
```

같은 파일이 아니라면 위 1~3번을 똑같이 고칩니다(같은 내용이 이미 보이면 그대로 나갑니다).

```
sudo nginx -t
```

```
sudo systemctl reload nginx
```

## 8. PHP 확장과 업로드 한도

**필요한 플러그인:** 모든 WordPress 플러그인. **바꾸는 파일:** PHP 패키지가 제공하는 `/etc/php/8.3/mods-available/`의 확장 설정과 CLI·FPM의 `conf.d/` 연결, `/etc/php/8.3/fpm/conf.d/99-oj.ini`. **다시 불러오기:** `php8.3-fpm`. **확인:** CLI·FPM의 mbstring·SimpleXML과 업로드 한도.

```
sudo apt update
sudo apt install php8.3-xml php8.3-mysql php8.3-intl php8.3-mbstring php8.3-zip php8.3-curl
sudo phpenmod -v 8.3 -s cli mbstring simplexml
sudo phpenmod -v 8.3 -s fpm mbstring simplexml
```

OJ 플러그인에 필요한 PHP 기능을 설치합니다. `mbstring`은 한글 글자 수·자르기·UTF-8 검사를, `SimpleXML`은 RSS·Atom XML 읽기를 담당합니다. Ubuntu의 [php8.3-mbstring](https://packages.ubuntu.com/noble/php/)과 `php8.3-xml` 패키지가 각 기능을 제공합니다. `phpenmod`는 설치된 모듈의 설정을 CLI와 FPM에 각각 연결합니다. PHP 버전과 SAPI를 명시했으므로 다른 버전의 PHP 설정을 바꾸지 않습니다. 웹진의 새 WordPress DB 저장에는 `pdo_sqlite`나 별도 SQLite 확장이 필요하지 않습니다.

AI의 실제 연결 주소 고정에는 `php8.3-curl`이 필요합니다. AI 제공자는 직접 HTTPS로 연결해야 하고 WordPress HTTP 프록시를 통한 AI 요청은 거부합니다. 직접 빌드한 PHP는 패키지 설정과 다를 수 있으므로 [PHP mbstring 설치](https://www.php.net/manual/en/mbstring.installation.php)와 [SimpleXML 설치](https://www.php.net/manual/en/simplexml.installation.php)를 확인합니다.

```
sudo vi /etc/php/8.3/fpm/conf.d/99-oj.ini
```

새 파일에 `i`를 누르고 아래 4줄을 입력한 뒤 저장합니다.

```
upload_max_filesize = 128M
post_max_size = 136M
max_execution_time = 120
max_input_time = 120
```

```
sudo systemctl restart php8.3-fpm
```

다음으로 CLI와 FPM을 각각 확인합니다. CLI 성공만으로 웹 PHP에도 적용됐다고 판단하지 않습니다.

```bash
php8.3 -r 'printf("mbstring=%s SimpleXML=%s\n", function_exists("mb_check_encoding") ? "on" : "off", function_exists("simplexml_load_string") ? "on" : "off");'
sudo php-fpm8.3 -i | grep -E 'Loaded Configuration File|Multibyte Support|SimpleXML support'
sudo systemctl is-active php8.3-fpm
```

CLI는 두 항목이 `on`, FPM 정보는 두 확장이 활성화되고 서비스는 `active`여야 합니다. WordPress **도구 → 사이트 건강 → 정보 → 서버**의 PHP 버전도 8.3인지 확인합니다. 설치 오류가 계속되면 7단계의 nginx PHP 처리 소켓이 실제 `php8.3-fpm`을 가리키는지와 해당 FPM의 설정 파일을 확인합니다. 공개 `phpinfo()` 페이지를 만들 필요는 없습니다.

## 9. 플러그인 업로드 권한

```
sudo chown -R www-data:www-data /home/judge/src/web/wp-content
```

관리자 화면에서 플러그인 ZIP을 올릴 수 있게 합니다. 하지 않으면 업로드할 때 FTP 정보를 묻습니다.

## 10. 웹에서 SPJ 컴파일 환경 설정

OJ Platform이 특수 채점기(SPJ)를 웹에서 컴파일할 수 있게 합니다.

```
sudo apt install -y bubblewrap gcc g++
```

```
sudo vi /etc/apparmor.d/bwrap
```

새 파일에 아래 내용을 입력하고 저장합니다.

```
abi <abi/4.0>,

include <tunables/global>

profile bwrap /usr/bin/bwrap flags=(unconfined) {
  userns,

  include if exists <local/bwrap>
}
```

```
sudo apparmor_parser -r /etc/apparmor.d/bwrap
```

```
sudo systemctl reload apparmor
```

```
sudo aa-status | grep bwrap
```

결과에 `bwrap`이 보이면 등록된 것입니다.

```
sudo -u www-data /usr/bin/bwrap --ro-bind / / --dev /dev --proc /proc --unshare-all /bin/true
```

```
echo $?
```

**`0`이 나와야 합니다.** 다른 숫자나 오류가 나오면 위 파일 내용을 다시 확인합니다.

## 11. 예약 작업 (1분마다)

```
sudo vi /etc/cron.d/oj-wp-cron
```

새 파일에 아래 한 줄을 입력하고 저장합니다.

```
* * * * * www-data curl -s -o /dev/null https://oj.school.kr/wp-cron.php
```

## 12. 채점 DB 정보 확인

```
sudo cat /home/judge/etc/judge.conf
```

`OJ_HOST_NAME`, `OJ_USER_NAME`, `OJ_PASSWORD`, `OJ_DB_NAME`(`jol`), `OJ_PORT_NUMBER` 값을 메모합니다. OJ Platform 설정 화면에 넣습니다.

```
timedatectl
```

`Time zone`이 `Etc/UTC`이면 OJ Platform DB 설정의 "기존 제출 일시가 UTC" 칸을 체크합니다.

**여기까지 마치면 관리자 화면에서 OJ Platform을 업로드합니다.** 아래는 해당 플러그인을 쓸 때 진행합니다.

---

# B. 플러그인별 설정

## 13. AI 활동지 (OJ AI Dashboard)

```
sudo mkdir /home/judge/oj-ai-private
```

```
sudo chown -R www-data:judge /home/judge/oj-ai-private
```

```
sudo vi /home/judge/src/web/wp-config.php
```

`/wp-settings` 로 `require_once ABSPATH . 'wp-settings.php';` 줄을 찾고, `O`를 눌러 **그 위에** 아래 줄을 넣은 뒤 저장합니다.

```
define('OJ_AI_PRIVATE_STORAGE_DIR', '/home/judge/oj-ai-private');
```

13단계를 마쳤으면 PHP를 다시 시작합니다.

```
sudo systemctl restart php8.3-fpm
```

## 15. 읽기자료 파일 업로드 (ReadContents)

```
sudo mkdir /home/judge/src/readcontents-imports
```

```
sudo chown -R www-data:www-data /home/judge/src/readcontents-imports
```

콘텐츠 ZIP을 서버의 `/tmp/`에 업로드한 뒤 아래 명령으로 웹 루트 밖 저장 폴더로 옮깁니다.

```
sudo mv /tmp/{{content_package}} /home/judge/src/readcontents-imports/
```

```
sudo chown www-data:www-data /home/judge/src/readcontents-imports/{{content_package}}
```

## 16. 채점기 설정 — 파이썬 실행 허용과 추가 모듈

HUSTOJ 채점기는 학생 프로그램이 쓰는 **시스템 콜**(운영체제 기능 호출)을 허용 목록으로 검사합니다. matplotlib·pandas 같은 모듈을 쓰는 파이썬 코드는 기본 목록에 없는 시스템 콜을 써서 "런타임 오류"로 채점될 수 있습니다. 채점기 소스를 고치고 다시 만들어 적용합니다.

### 16-1. 현재 채점 방식 확인

```
uname -m
```

CPU 종류를 확인합니다. 고칠 허용 목록 파일이 정해집니다(모두 `/home/judge/src/core/judge_client/` 폴더).

| 결과 | 허용 목록 파일 |
|---|---|
| `x86_64` | `okcalls64.h` |
| `aarch64` (ARM) | `okcalls_aarch64.h` |

```
sudo grep -E "^OJ_USE_DOCKER|^OJ_INTERNAL_CLIENT|^OJ_PYTHON_FREE" /home/judge/etc/judge.conf
```

채점 설정을 확인합니다. `OJ_USE_DOCKER` 값에 따라 적용 방법이 다릅니다.

| `OJ_USE_DOCKER` | 채점 방식 | 진행할 단계 |
|---|---|---|
| `1` | Docker 안에서 채점 | 16-3 → 16-4 → 16-5 → 16-6 |
| `0` | Docker 없이 서버에서 직접 채점 | 16-3 → 16-4 → 16-7 |

ARM 서버처럼 Docker 채점이 동작하지 않는 서버는 16-2단계에서 `OJ_USE_DOCKER=0`으로 바꿉니다.

### 16-2. Docker 사용 여부 바꾸기 (필요할 때만)

```
sudo vi /home/judge/etc/judge.conf
```

- `/OJ_USE_DOCKER` 로 찾아 값을 고칩니다. Docker 없이 채점하려면 `OJ_USE_DOCKER=0`, Docker로 채점하려면 `OJ_USE_DOCKER=1`입니다.
- 저장하고 나갑니다.

```
sudo pkill judged
```

```
sudo judged
```

채점 프로그램을 다시 시작해야 설정이 적용됩니다.

### 16-3. 파이썬의 execve 허용 횟수 늘리기 (x86_64)

파이썬 모듈은 실행 중에 다른 프로그램을 여러 번 실행(execve)합니다. 기본 설정은 R 언어만 여러 번 허용하므로 파이썬도 16회까지 허용합니다.

```
sudo vi /home/judge/src/core/judge_client/judge_client.cc
```

1. `/SYS_execve %` 로 찾습니다. 아래와 비슷한 두 줄이 나옵니다.

```
call_counter[SYS_execve %  call_array_size ]= 1;
if(lang == LANG_R ) call_counter[SYS_execve %  call_array_size ]= 8;
```

2. 둘째 줄을 다음처럼 고칩니다. `LANG_PYTHON` 조건을 넣고 숫자를 `16`으로 바꿉니다.

```
if(lang == LANG_R || lang == LANG_PYTHON ) call_counter[SYS_execve %  call_array_size ]= 16;
```

3. 저장하고 나갑니다.

> ARM(`aarch64`)은 이 줄을 쓰지 않습니다(바로 위 `#ifdef __aarch64__` 부분이 대신 쓰임). ARM의 파이썬 허용 목록(`okcalls_aarch64.h`의 `LANG_YV`)에는 execve(221번)가 이미 횟수 제한 없이 들어 있으므로 고치지 않아도 됩니다.

### 16-4. 파이썬 시스템 콜 허용 목록 추가

어떤 번호를 추가할지는 **채점 결과의 오류 메시지**로 확인합니다.

1. 관리자 계정으로 matplotlib 등을 쓰는 파이썬 정답 코드를 제출합니다.
2. 결과가 "런타임 오류"이면 제출 상세의 오류 내용에서 다음 문장을 찾습니다.

```
called a Forbidden system call:번호
```

3. 16-1단계에서 정한 파일을 엽니다(아래는 `x86_64` 예).

```
sudo vi /home/judge/src/core/judge_client/okcalls64.h
```

4. `/LANG_YV` 로 찾습니다. 이것이 파이썬 허용 목록입니다. `LANG_PV`는 Pascal 목록이므로 고치지 않습니다.
5. `{` 다음의 숫자 목록 끝(마지막 쉼표 뒤)에 커서를 두고 `i`를 눌러 오류에 나온 번호와 쉼표를 입력합니다. 예: 오류 번호가 `293`이면 `293,`
6. 저장하고 나갑니다.

이어서 Docker 채점은 16-6, 직접 채점은 16-7단계로 적용하고 같은 코드를 재채점합니다. 다른 번호로 또 오류가 나면 이 단계를 반복합니다.

### 16-5. Docker 이미지 설정 (Docker 채점, 처음 한 번)

Docker 이미지에 파이썬 모듈을 넣고, 이 서버에서 고친 채점기 소스를 쓰도록 설정합니다.

```
sudo vi /home/judge/src/install/Dockerfile
```

1. `/apt-get -y upgrade` 로 아래 줄을 찾습니다.

```
RUN rm -rf /var/lib/apt/list/* && apt-get clean && apt-get update && apt-get -y upgrade
```

그 줄에서 `o`를 눌러 아래에 다음 4줄을 추가합니다.

```
RUN DEBIAN_FRONTEND=noninteractive apt-get -y install --no-install-recommends python3-numpy
RUN DEBIAN_FRONTEND=noninteractive apt-get -y install --no-install-recommends python3-pandas
RUN DEBIAN_FRONTEND=noninteractive apt-get -y install --no-install-recommends python3-matplotlib
RUN DEBIAN_FRONTEND=noninteractive apt-get -y install --no-install-recommends python3-seaborn
```

2. `/hustoj.tar.gz` 로 아래 4줄을 찾습니다.

```
RUN \
    cd /home/judge/ && \
    wget dl.hustoj.com/hustoj.tar.gz && \
    tar xzf hustoj.tar.gz
```

4줄 모두 맨 앞에 `#`을 넣어 주석 처리하고, 그 아래에 다음 줄을 추가합니다. 인터넷에서 원본을 새로 받지 않고, 이 서버에서 고친 소스(16-3·16-4)를 이미지에 넣습니다.

```
COPY . /home/judge/src/
```

3. `/COPY testlib` 로 찾아 두 줄을 고칩니다.

| 원래 줄 | 고친 줄 |
|---|---|
| `COPY testlib.h /usr/include` | `COPY install/testlib.h /usr/include` |
| `COPY makeout.sh /usr/bin` | `COPY install/makeout.sh /usr/bin` |

4. 저장하고 나갑니다.

```
sudo vi /home/judge/src/install/docker.sh
```

`/docker build` 로 `docker build -t hustoj .` 줄을 찾아 다음처럼 고치고 저장합니다.

```
docker build -t hustoj -f /home/judge/src/install/Dockerfile /home/judge/src
```

### 16-6. 적용 — Docker 이미지 다시 만들기 (Docker 채점)

`OJ_INTERNAL_CLIENT=1`(기본값)이면 Docker 이미지 **안에 들어 있는 채점기**로 채점합니다. 그래서 **`judge_client.cc`나 `okcalls` 파일을 고칠 때마다 이미지를 다시 만들어야** 고친 내용이 적용됩니다.

```
cd /home/judge/src/install
```

```
sudo bash docker.sh
```

Docker 이미지를 다시 만듭니다. 시간이 오래 걸립니다.

```
sudo pkill judged
```

```
sudo judged
```

### 16-7. 적용 — 직접 채점 (`OJ_USE_DOCKER=0`)

Docker 없이 채점하므로 파이썬 모듈을 채점하는 서버에 직접 설치합니다(처음 한 번).

```
sudo apt install python3-numpy python3-pandas python3-matplotlib python3-seaborn
```

허용 목록을 고칠 때마다 채점기를 다시 컴파일합니다.

```
cd /home/judge/src/core
```

```
sudo bash make.sh
```

`done!`이 나오면 됩니다. 컴파일 오류가 나면 16-4에서 쉼표를 빠뜨리지 않았는지 확인합니다.

```
sudo pkill judged
```

```
sudo judged
```

> 직접 채점에서는 파이썬이 격리 폴더(chroot) 안에서 실행됩니다. 이때 설치한 모듈을 찾지 못해 `ModuleNotFoundError`가 나면, `judge.conf`에서 `OJ_PYTHON_FREE=1`로 바꾸고 채점 프로그램을 다시 시작합니다. 파이썬을 격리 없이 실행해 서버의 모듈을 그대로 쓰게 하는 설정입니다. 시스템 콜 허용 목록 검사는 그대로 적용됩니다.

**확인**: 16-4단계의 파이썬 정답 코드를 재채점해 "정답"이 나오면 완료입니다.

## 17. matplotlib 채점 환경 (그림 채점)

```
sudo mkdir /home/judge/data/_capture
```

```
sudo chown www-data:judge /home/judge/data/_capture
```

```
sudo chmod 2775 /home/judge/data/_capture
```

정답 그림을 캡처해 두는 폴더입니다.

---

# C. 선택

## 18. 공통 실시간 서버 (선택)

티칭툴의 판서·수업 신호 및 에듀게임 이진수·장치 카드 팀전을 전달하는 공용 서버입니다. 앱별 등록을 추가하므로 플러그인 간 설치 순서는 없습니다. Node.js 24 이상, Ubuntu/Debian, systemd, 기존 nginx 사이트가 필요합니다. Node가 없거나 오래되었으면 설치기가 24를 설치합니다.

**변경 파일**

- `/opt/oj-realtime-hub/config.json`: 앱 등록·비밀키·허용 출처. 웹에서 공개하지 않습니다.
- `/opt/oj-realtime-hub/modules/teaching-tools/`: 판서 중계 모듈.
- `/etc/systemd/system/oj-realtime-hub.service`: 공통 서비스, 내부 `127.0.0.1:3210`.
- `/etc/nginx/snippets/oj-realtime-hub.conf`: `/classroom-live` 및 상태 경로 전달.
- `/etc/nginx/sites-enabled/default`: 해당 사이트 블록에 스니펫 연결.

설치기는 `/opt/.oj-realtime-backup.*`에 기존 서버·설정을 백업합니다. nginx 검사나 인증 확인이 실패하면 이전 설치로 복구를 시도하고 백업 경로를 표시합니다. 충돌하는 경로나 다른 프로그램이 사용하는 포트는 덮어쓰지 않습니다. 설치된 공통 런타임이 더 최신이면 낮추지 않습니다.

**서버 갱신은 실시간 연결을 재시작합니다.** 수업이 없는 시간에 실행합니다. 플러그인 업데이트·주소·비밀키 변경 후에는 설정 화면의 새 명령을 사용합니다.

### 18-2. Teaching Tools 설치·업데이트

티칭툴 ZIP을 업로드·활성화하고 **교실 도구 → 설정**에서 실시간 전송을 켜 `wss://oj.school.kr/classroom-live` 주소를 저장합니다. **서버 원클릭 설치** 칸의 실제 명령을 SSH에서 실행합니다. 설치기가 요청하면 설정 화면의 `ojhub1...` 코드를 붙여 넣습니다. 코드는 숨김 입력으로 읽어 명령줄 인수나 셸 기록에 남기지 않습니다.

```bash
sudo bash /home/judge/src/web/wp-content/plugins/teaching-tools/realtime-server/install.sh
```

다른 nginx 사이트 파일을 쓰면 명령 끝에 실제 경로를 붙입니다.

```bash
sudo bash /home/judge/src/web/wp-content/plugins/teaching-tools/realtime-server/install.sh /etc/nginx/sites-enabled/oj.school.kr
```

설치된 서버를 **기존 설정 그대로 업데이트**하려면 새 티칭툴 ZIP을 먼저 업로드하고 아래 명령을 실행합니다. 설정 코드를 다시 입력하지 않습니다. 설정 화면의 **기존 설정 유지 업데이트 → 업데이트 명령 복사**에서도 서버의 실제 경로가 들어간 명령을 확인할 수 있습니다.

```bash
sudo bash /home/judge/src/web/wp-content/plugins/teaching-tools/realtime-server/install.sh --update
```

주소·인증키·사용자 지정 포트·환경값과 저장된 데이터는 유지합니다. nginx·systemd 유닛·자동 시작 설정은 변경하지 않고 모듈 코드를 갱신합니다. 기존 서버를 백업하고 서비스를 재시작한 뒤 인증을 확인하며, 실패하면 이전 서버를 복구합니다. 최초 설치나 주소·비밀키를 의도적으로 변경할 때는 `--update` 없이 일반 설치 명령과 새 설정 코드를 사용합니다. 기존 티칭툴 단독 `.env` 허브도 이전합니다.

```bash
sudo systemctl status oj-realtime-hub --no-pager
```

```bash
curl http://127.0.0.1:3210/classroom-live/healthz
```

**확인**: 설정 화면의 **버전·연결 다시 확인**에서 앱 등록·비밀키 인증까지 성공하고, 설치된 티칭툴 모듈·공통 서버가 동봉 버전보다 낮지 않은지 확인합니다. 업데이트 필요 안내가 남으면 `--update` 명령을 실행합니다. 참여 코드로 학생을 연결해 교사 판서가 전달되는지도 확인합니다. 서버가 없거나 연결이 끊기면 REST 폴링으로 대체되며, 실시간 연결 중에도 저장본 복구 조회를 유지합니다.

### 18-3. Edu Games 실시간 팀전 등록·업데이트

필요 플러그인은 Edu Games뿐입니다. 사이트 관리자로 **학습 활동 → 교육 게임 → 실시간 팀전 WebSocket**에서 연결을 켜고 `wss://oj.school.kr/edu-games-live`를 저장합니다. 실제 사이트 도메인을 사용하고, HTTP 사이트는 `ws://`를 사용합니다. **공용 서버에 에듀게임 등록**의 설정 코드를 준비한 뒤 SSH에서 실행합니다.

```bash
sudo bash /home/judge/src/web/wp-content/plugins/edu-games/realtime-server/install.sh
```

설치기가 요청하면 `ojhub1...` 설정 코드를 숨김 입력으로 붙여 넣습니다. 다른 nginx 사이트 파일이면 명령 끝에 `/etc/nginx/sites-enabled/oj.school.kr`처럼 실제 파일 경로를 붙입니다. 기존 공용 서버가 있으면 다른 앱의 등록·인증키·데이터를 보존하면서 `edu-games`를 추가하고, 없으면 동일한 공용 서비스를 설치합니다. Code Arena·Teaching Tools 플러그인을 먼저 설치할 필요는 없습니다.

변경 대상은 `/opt/oj-realtime-hub/config.json`, `/opt/oj-realtime-hub/modules/edu-games/`, `/etc/nginx/snippets/oj-realtime-edu-games.conf`, `/etc/nginx/sites-enabled/default`(또는 인자로 전달한 사이트 파일)입니다. `/edu-games-live` 경로를 추가하고 공용 `oj-realtime-hub` 서비스를 재시작한 뒤 nginx를 다시 불러옵니다. 수업·경기가 없는 시간에 실행하세요. 기존 등록 후 주소·인증키 변경 없이 코드만 갱신할 때는 새 ZIP을 올리고 다음을 실행합니다.

```bash
sudo bash /home/judge/src/web/wp-content/plugins/edu-games/realtime-server/install.sh --update
```

```bash
sudo systemctl status oj-realtime-hub --no-pager
curl http://127.0.0.1:3210/edu-games-live/healthz
```

**확인**: 에듀게임의 **연결 상태 확인**이 앱·인증키까지 정상인지 확인하고 기존 게임 탭을 새로 고침합니다. 학생 두 계정으로 같은 팀 게임판을 열어 연결이 **WebSocket**으로 표시되고 한쪽 비트·담당 변경이 다른 쪽에 반영되는지 확인합니다. 다른 팀에는 상대 게임판을 표시하지 않습니다. 연결 실패 시 **REST**로 전환하며 경기·기록은 유지합니다. 실제 동시 접속 처리량은 운영 서버에서 별도 확인합니다.

### nginx 충돌 시

사이트 파일에 직접 작성한 `location /classroom-live`가 있으면 설치기가 중단합니다. 아래 명령으로 파일을 열고 해당 경로를 검색해 **충돌한 location 블록만** 제거한 후 다시 설치합니다. 다른 경로는 유지합니다. 기존 `include snippets/oj-realtime-hub.conf;`는 자동 재사용합니다.

```bash
sudo vi /etc/nginx/sites-enabled/default
```

### 서버 등록을 제거할 때

WordPress 플러그인 비활성화·삭제는 서버를 중지하지 않습니다. 등록까지 제거하려면 수업이 없는 시간에 다음 순서로 진행합니다.

```bash
sudo cp -p /opt/oj-realtime-hub/config.json /opt/oj-realtime-hub/config.json.before-remove
```

```bash
sudo vi /opt/oj-realtime-hub/config.json
```

`/"id": "teaching-tools"`로 찾아 `apps` 배열에서 해당 앱 객체를 삭제합니다. 다른 앱 객체·인증키는 유지하고, 남은 배열의 마지막 객체 뒤 쉼표를 제거합니다. 모두 제거했다면 `"apps": []`로 남깁니다.

```bash
sudo node -e 'require("/opt/oj-realtime-hub/src/registration").validateConfig(require("/opt/oj-realtime-hub/config.json")); console.log("OK")'
```

검사가 실패하면 재시작하지 말고 백업을 복구합니다.

```bash
sudo cp -p /opt/oj-realtime-hub/config.json.before-remove /opt/oj-realtime-hub/config.json
```

검사에 성공한 경우 사이트 파일에서 `include snippets/oj-realtime-hub.conf;` 줄을 찾아 제거합니다. 다른 모듈이 사용 중이면 해당 include를 유지합니다.

```bash
sudo vi /etc/nginx/sites-enabled/default
```

```bash
sudo nginx -t
```

nginx 검사에 성공한 뒤 서버와 nginx를 다시 불러옵니다.

```bash
sudo systemctl restart oj-realtime-hub
```

```bash
sudo systemctl reload nginx
```

`apps`가 비어 있고 더 이상 사용하는 모듈이 없을 때만 `sudo systemctl disable --now oj-realtime-hub`로 서비스를 중지합니다. 모듈 폴더·백업은 자동 삭제하지 않습니다.

## 19. 첨부파일 바이러스 검사 ClamAV — OJ AI Dashboard

```
sudo apt install clamav clamav-daemon
```

```
sudo systemctl enable --now clamav-daemon
```

```
sudo vi /home/judge/src/web/wp-config.php
```

`/wp-settings` 로 찾고 `O`를 눌러 그 위에 아래 줄을 넣은 뒤 저장합니다.

```
define('OJ_AI_CLAMD_SOCKET', 'unix:///var/run/clamav/clamd.ctl');
```

```
sudo systemctl restart php8.3-fpm
```

## 20. 백업 — 업데이트 전에

운영 중인 서버의 PHP·nginx·WordPress·플러그인을 바꾸기 전에 진행합니다. DB, 웹 파일과 서버 설정을 같은 시점에 보관합니다. 아래 폴더 이름의 날짜는 작업일로 바꾸고, 이전 백업 폴더가 있으면 새 이름을 사용합니다. 백업은 웹 루트 안에 두지 않습니다.

```bash
umask 077
```

```bash
mkdir -m 700 ~/oj-security-backup-20261023
```

```
sudo grep DB_NAME /home/judge/src/web/wp-config.php
```

WordPress DB 이름을 확인합니다(두 번째 따옴표 안의 값, 예: `wordpress`).

```
sudo mysqldump --single-transaction --routines --triggers --events wordpress > ~/oj-security-backup-20261023/wordpress.sql
```

`wordpress` 자리에 확인한 DB 이름을 넣습니다.

```
sudo mysqldump --single-transaction --routines --triggers --events jol > ~/oj-security-backup-20261023/jol.sql
```

```
sudo tar -czf ~/oj-security-backup-20261023/web.tar.gz -C /home/judge/src web
```

```bash
sudo tar -czf ~/oj-security-backup-20261023/server-config.tar.gz -C / etc/nginx etc/php/8.3
```

별도 플랫폼 DB나 웹 루트 밖 AI 저장소를 쓰면 해당 DB·폴더도 같은 백업에 포함합니다. 백업 중 쓰기가 계속되면 DB와 파일 시점이 어긋날 수 있으므로 점검 시간에 수행합니다. `--single-transaction`은 트랜잭션을 지원하는 테이블에 적용되며, 그 밖의 테이블이 있으면 쓰기를 중지한 상태에서 백업합니다.

```bash
sudo gzip -t ~/oj-security-backup-20261023/web.tar.gz ~/oj-security-backup-20261023/server-config.tar.gz
```

```bash
ls -lh ~/oj-security-backup-20261023
```

모든 명령이 오류 없이 끝났는지, SQL 파일이 비어 있지 않은지 확인합니다. 백업에는 DB 비밀번호·개인정보가 포함될 수 있으므로 관리자만 접근할 수 있는 별도 저장소에도 복사하고 시험 환경에서 복원을 확인합니다. 운영 사이트에서 복원 시험을 하지 않습니다. phpMyAdmin(`/dpma`)의 **내보내기**로 DB를 백업해도 웹 파일·서버 설정 백업은 따로 필요합니다. 백업을 마쳤으면 2단계 또는 진행 중이던 업데이트 단계로 돌아갑니다.

## 21. 서버 준비 명령 복사

플러그인 목록의 **서버 준비 필요** 안내 또는 각 플러그인 설정의 **서버 설치·복구**에서 AI 저장소(13), 읽기자료 폴더(15), 그림 캡처 폴더(17), ClamAV(19)의 명령을 복사합니다. AI 활동지는 업로드 후 활성화 전에 준비합니다. 실시간 서버(18)는 각 플러그인 설정의 **서버 설치·복구** 창을 사용합니다.

명령은 WordPress와 같은 Ubuntu/Debian 서버의 SSH에서 실행합니다. Bash 진입점이 필요한 PHP CLI를 자동 준비하고, AI·ClamAV 설정 후 해당 PHP-FPM 서비스를 재시작합니다. 기존 값이 다른 설정은 덮어쓰지 않습니다. `wp-config.php` 백업은 웹 루트 밖 `../.oj-server-backups/`에 관리자 전용으로 보관합니다. 기존 데이터의 소유권은 재귀 변경하지 않습니다.

실행 후 화면을 새로고침해 저장소 준비 상태를 확인하고 활성화합니다. AI 필수 확장과 ClamAV 상태는 해당 플러그인의 시스템 상태에서도 확인합니다. 실패하면 SSH에 표시된 원인을 해결하고 같은 명령을 다시 실행합니다. 도메인·HTTPS·방화벽·채점기 허용 목록은 기존 단계대로 진행합니다.

AI 활동지 준비 명령 예시(기본 서버 경로):

```bash
sudo bash /home/judge/src/web/wp-content/plugins/oj-ai-dashboard/resources/server/install.sh ai /home/judge/src/web 8.3 --apply
```

AI 설치기는 `oj-ai-dashboard`에 있으며 `ai`·`clamav`를 제공합니다. 읽기자료는 `readcontents-library`의 `readcontents`, 그림 채점은 `oj-platform`의 `capture`를 사용합니다. 공통 화면에는 업로드된 플러그인만 표시합니다. 실제 서버 경로·PHP 버전은 설치 화면에서 생성한 명령을 우선합니다.

설치·폴더 권한·서비스 재시작은 `install.sh`가 담당하고, `wp-config-helper.php`는 WordPress 설정 파일 검사·백업·수정만 담당합니다. 서버 작업에는 웹 PHP 버전과 같은 CLI를 사용하며 웹 PHP 버전을 자동 변경하지 않습니다.

OJ 서버 설치는 상시 메뉴에 두지 않습니다. 필수 준비가 빠진 업로드된 플러그인에만 설치 안내를 표시합니다. 활성화 전에는 플러그인 목록의 안내를 사용하고, 활성화 후에는 OJ 콘솔 첫 화면의 안내에서 해당 플러그인 설정으로 이동합니다. 필수 저장소·확장을 준비하면 안내는 자동으로 사라집니다. 선택 기능 설치는 사용 여부를 확인한 뒤 진행합니다.

## 22. 피지컬 컴퓨팅 실행기 — micro:bit·Arduino

**필요한 플러그인:** 피지컬 컴퓨팅. Uno R3 컴파일·채점과 교재 실습도 같은 실행기를 사용합니다. 이미지를 만들 때 Arduino CLI·AVR 코어·Servo·SD를 고정 버전으로 설치하며, 새 Uno 채점 검사까지 통과해야 연결을 확정합니다. 스키마 6 갱신 전에 DB·설정을 백업하세요.  MakeCode 편집·HEX 다운로드·USB 업로드는 학생 브라우저에서 처리하며, 센서 입력 실험과 자동 채점을 사용하려면 이 실행기가 필요합니다. 아래는 WordPress와 같은 Ubuntu 24.04 amd64 서버에 설치하는 순서입니다. 실행 서비스는 loopback에만 연결하고 학생 코드는 네트워크 없는 일회성 Docker 작업에서 실행합니다. Docker daemon 접근 권한이 필요한 서비스이므로 중요한 다른 애플리케이션과 분리한 실행기 호스트 배치도 지원합니다. 별도 호스트 연결은 HTTPS와 WordPress 서버만 허용하는 방화벽을 사용합니다.

**바꾸는 파일:** `/opt/oj-physical-computing/1.0.0-rc.2/runner/`, `/etc/oj-physical-computing/runner.env`, `/etc/systemd/system/oj-physical-computing-runner.service`. 업데이트 때는 새 버전 폴더에 배치하고 서비스의 `WorkingDirectory`와 이미지 이름을 바꿉니다. 기존 버전 폴더·인증키는 덮어쓰지 않습니다.

### 22-0. 한 명령 자동 설치 — 권장

WordPress에 현재 ZIP을 설치·활성화한 뒤 SSH에서 다음 명령을 실행합니다. Ubuntu 24.04 amd64·systemd·기존 PHP 8.3 CLI·같은 호스트의 단일 WordPress를 지원합니다. 웹 관리자에서 관리자 권한 명령을 실행하지 않으며 **설정 → 피지컬 컴퓨팅**에서도 사이트의 실제 경로에 맞는 명령을 복사할 수 있습니다.

```bash
sudo bash /home/judge/src/web/wp-content/plugins/oj-physical-computing/runner/install.sh
```

동봉 `runner/install.sh`가 전용 Node 24.22.1 준비, Docker가 완전히 없을 때만 공식 저장소·필요 패키지 설치, 실행기 배치·이미지 빌드, 인증키 재사용/생성, 전용 systemd 등록·재시작, 정확한 릴리스/oj-live/1·GPIO high/low 채점·실제 PXT 컴파일 검사, WordPress 연결 설정까지 진행합니다. 실행기는 `127.0.0.1:3038`만 사용하며 외부 포트를 열지 않습니다. 기존 HUSTOJ Docker가 있으면 APT·저장소·Docker 시작/재시작 없이 재사용하고 필요한 curl·tar·xz·sha256sum·ss·CA가 없으면 중단합니다. 중단된 Docker와 충돌 패키지는 자동 수리·제거하지 않습니다. 사이트의 전역 Node는 교체하지 않습니다.

포트가 다른 프로세스 소유이면 종료하지 않고 중단하므로 `--port 4040`처럼 실행기 포트만 바꿉니다. 활성화 직전에도 소유권을 재검사합니다. npm·이미지 빌드 전에 설치 경로·Docker 데이터 파일시스템의 여유가 각각 4GiB 이상이어야 합니다. 이미지 빌드·채점은 HUSTOJ와 CPU·메모리·디스크 I/O를 공유하므로 최초 빌드는 점검 시간에 진행하고 동봉 `docs/HUSTOJ-COEXISTENCE.md`의 전후 자원·병행 부하를 확인합니다. 유닛은 Docker를 암묵적으로 시작하는 Requires 의존성을 넣지 않습니다.

사전 포트 검사에 쓰는 `ss`(iproute2)는 신규 Docker 호스트에도 먼저 필요합니다. 기본 Ubuntu 서버와 다른 최소 설치에서 없다면 설치기가 패키지 변경 전에 중단합니다. 아래 명령으로 확인하고, 없을 때만 별도 점검 시간에 준비합니다. 기존 Docker 서버의 다른 도구 누락도 자동 패키지 갱신으로 해결하지 않습니다.

```bash
command -v ss
sudo apt install -y iproute2
```

WordPress가 다른 위치이면 `--wp-root`를 지정합니다. 소유 계정을 자동 판별하지 못하면 `--wp-user`도 지정합니다. WordPress 부트스트랩은 해당 일반 계정으로 실행하며 root로 실행하지 않습니다.

```bash
sudo bash /home/judge/src/web/wp-content/plugins/oj-physical-computing/runner/install.sh --wp-root /home/judge/src/web --wp-user www-data
```

최신 ZIP을 설치한 뒤 위의 같은 명령을 다시 실행하면 현재 ZIP의 실행기 버전으로 업데이트합니다. 이전 버전과 백업은 보존합니다. --check는 서비스 경로·이미지·health releaseVersion이 현재 ZIP과 맞는지도 확인하므로 이전 버전 복원을 새 업데이트 성공으로 보고하지 않습니다. 변경 계획만 확인하거나 설치 후 상태를 진단할 수 있습니다. `--dry-run`은 설치·네트워크·잠금 파일을 만들지 않고, `--check`는 설정을 바꾸거나 학습 코드를 실행하지 않습니다.

```bash
sudo bash /home/judge/src/web/wp-content/plugins/oj-physical-computing/runner/install.sh --dry-run
sudo bash /home/judge/src/web/wp-content/plugins/oj-physical-computing/runner/install.sh --check
```

기존 인증키는 명령행에 넣지 않습니다. 환경 파일·서비스 파일·WordPress 옵션의 기존 값은 `/opt/oj-physical-computing/backups/` 아래 root 전용 디렉터리에 보존합니다. 같은 소스의 동일 버전은 재사용하고, 다른 소스가 같은 버전/이미지에 있으면 덮어쓰지 않습니다. 설치 중 관리자가 WordPress 설정을 바꾸면 그 변경을 덮어쓰지 않고 중단합니다. 연결 확정 전 검증 실패·INT/TERM은 이전 서비스 설정·활성/사용 상태와 이전 포트·키를 복구하고 인증 health GET으로 확인합니다. 복구 명령이나 health가 실패하면 수동 확인 필요를 표시합니다. 연결 확정 뒤 오류는 새 실행기와 WordPress 연결의 일관성을 유지하고 --check를 안내합니다. 플러그인 ZIP·DB 전체는 자동 다운그레이드하지 않습니다. 설치 중 Docker가 중단되면 이를 다시 시작하지 않도록 이전 파일을 복원하고 마이크로비트 서비스만 중지하며 수동 복구를 안내합니다. 새로 준비한 OS 패키지·Node·이미지와 버전 폴더는 보존합니다. 강제 전원 종료나 DB 응답 유실 때는 백업과 현재 상태를 대조해야 합니다.

**다시 불러오기:** 자동 설치기가 systemd 재시작과 연결 설정까지 처리합니다. **확인:** 마지막 릴리스·GPIO·컴파일 점검·WordPress 연결 성공 후 설정 화면의 준비 상태와 학생 채점을 확인합니다. 현재 개발 PC에서는 실제 Ubuntu/systemd/Docker 설치를 검증하지 않았으므로 운영 전 시험 서버에서 실행합니다. 상세 동작·오류 코드는 동봉 `docs/INSTALLER.md`를 참고합니다.

아래 22-1~22-4는 수동 설치·검토용 대안입니다. 자동 설치와 같은 버전 디렉터리에 수동 파일을 섞지 않습니다.

### 22-1. Docker와 Node.js 준비

이미 운영 중인 Docker가 있으면 설치 부분을 건너뛰고 `sudo docker version`을 확인합니다. 새 서버는 [Docker 공식 Ubuntu 설치 안내](https://docs.docker.com/engine/install/ubuntu/)에 따라 다음 저장소를 추가합니다. 기존 Docker·containerd 패키지와 충돌하면 먼저 공식 안내의 충돌 패키지 항목을 확인하고 운영 중인 컨테이너의 점검 시간에 처리합니다.

```bash
sudo apt update
sudo apt install -y ca-certificates curl xz-utils
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
sudo chmod a+r /etc/apt/keyrings/docker.asc
sudo vi /etc/apt/sources.list.d/docker.sources
```

새 파일에 다음 내용을 넣습니다. 기존 파일이면 `/URIs:`로 Docker 저장소를 찾아 같은 항목이 이미 있는지 확인합니다.

```text
Types: deb
URIs: https://download.docker.com/linux/ubuntu
Suites: noble
Components: stable
Architectures: amd64
Signed-By: /etc/apt/keyrings/docker.asc
```

```bash
sudo apt update
sudo apt install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
sudo systemctl enable --now docker
sudo docker version
```

Node.js는 실행기 전용 경로에 [고정 검증 버전 24.22.1](https://nodejs.org/en/blog/release/v24.22.1)을 설치합니다. 이는 최신 보안 버전이라는 뜻이 아니며, 운영 업데이트 시 현재 보안 패치와 실행기 검증을 함께 진행합니다. 사이트의 다른 Node 설치는 바꾸지 않습니다.

```bash
mkdir -p ~/oj-physical-computing-node-download
cd ~/oj-physical-computing-node-download
curl -fLO https://nodejs.org/dist/v24.22.1/node-v24.22.1-linux-x64.tar.xz
curl -fLO https://nodejs.org/dist/v24.22.1/SHASUMS256.txt
sha256sum --ignore-missing -c SHASUMS256.txt
```

다운로드한 tar 파일의 검사가 `OK`인 경우에만 다음 명령을 실행합니다.

```bash
sudo install -d -m 0755 /opt/oj-physical-computing-node-24.22.1
sudo tar -xJf node-v24.22.1-linux-x64.tar.xz --strip-components=1 -C /opt/oj-physical-computing-node-24.22.1
/opt/oj-physical-computing-node-24.22.1/bin/node --version
```

### 22-2. 실행기 배치와 이미지 빌드

WordPress 관리자에서 피지컬 컴퓨팅 ZIP을 설치한 뒤 SSH에서 진행합니다. 아래 전용 계정이 이미 있으면 `useradd` 줄은 건너뜁니다.

```bash
getent passwd oj-physical-computing
sudo useradd --system --user-group --home-dir /opt/oj-physical-computing --shell /usr/sbin/nologin oj-physical-computing
sudo usermod -aG docker oj-physical-computing
sudo install -d -m 0755 /opt/oj-physical-computing/1.0.0-rc.2
sudo cp -a /home/judge/src/web/wp-content/plugins/oj-physical-computing/runner /opt/oj-physical-computing/1.0.0-rc.2/runner
sudo chown -R root:root /opt/oj-physical-computing/1.0.0-rc.2
cd /opt/oj-physical-computing/1.0.0-rc.2/runner
sudo env PATH=/opt/oj-physical-computing-node-24.22.1/bin:/usr/bin:/bin /opt/oj-physical-computing-node-24.22.1/bin/npm ci --omit=dev --ignore-scripts --no-audit --no-fund
sudo chmod -R go-w /opt/oj-physical-computing/1.0.0-rc.2
sudo docker build -t oj-physical-computing-worker:1.0.0-rc.2 .
```

플러그인 ZIP은 실행기 소스와 lockfile을 포함하며 node_modules는 포함하지 않습니다. 운영 서버의 코드 실행 모드는 `docker`를 유지합니다. 개발용 `process` 모드는 운영 요청에 사용하지 않습니다.

### 22-3. 인증키와 systemd 서비스

```bash
sudo install -d -m 0750 -o root -g oj-physical-computing /etc/oj-physical-computing
openssl rand -hex 32
sudo vi /etc/oj-physical-computing/runner.env
```

새 파일에 아래 내용을 넣고 `인증키를_여기에_입력` 부분을 바로 앞에서 생성한 값으로 바꿉니다. 기존 설정을 갱신할 때는 `/PHYSICAL_COMPUTING_RUNNER_TOKEN`으로 찾아 의도한 키만 변경합니다. 실제 키를 채팅·이슈·소스 저장소에 붙이지 않습니다.

```text
PHYSICAL_COMPUTING_RUNNER_TOKEN=인증키를_여기에_입력
PHYSICAL_COMPUTING_RUNNER_HOST=127.0.0.1
PHYSICAL_COMPUTING_RUNNER_PORT=3038
PHYSICAL_COMPUTING_RUNNER_MODE=docker
PHYSICAL_COMPUTING_WORKER_IMAGE=oj-physical-computing-worker:1.0.0-rc.2
NODE_ENV=production
```

```bash
sudo chown root:oj-physical-computing /etc/oj-physical-computing/runner.env
sudo chmod 0640 /etc/oj-physical-computing/runner.env
sudo vi /etc/systemd/system/oj-physical-computing-runner.service
```

새 파일에 다음 내용을 넣습니다. 업데이트할 때는 `/WorkingDirectory`와 `/MICROBIT` 환경 파일 안의 이미지 버전을 함께 확인합니다.

```ini
[Unit]
Description=피지컬 컴퓨팅 isolated grading service
After=network.target docker.service

[Service]
Type=simple
User=oj-physical-computing
Group=oj-physical-computing
SupplementaryGroups=docker
WorkingDirectory=/opt/oj-physical-computing/1.0.0-rc.2/runner
EnvironmentFile=/etc/oj-physical-computing/runner.env
Environment=PATH=/opt/oj-physical-computing-node-24.22.1/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:/snap/bin
Environment=DOCKER_HOST=unix:///var/run/docker.sock
ExecStart=/opt/oj-physical-computing-node-24.22.1/bin/node src/server.mjs
Restart=on-failure
RestartSec=3
TimeoutStopSec=10
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ProtectHome=true
UMask=0077

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now oj-physical-computing-runner
sudo systemctl status oj-physical-computing-runner --no-pager
```

**다시 불러오기:** 서비스 파일 또는 환경값을 바꿨으면 `sudo systemctl daemon-reload` 후 `sudo systemctl restart oj-physical-computing-runner`를 실행합니다. 실행기 이미지를 바꿀 때도 서비스를 재시작합니다. WordPress 설정만 변경한 경우 PHP-FPM 재시작은 필요하지 않습니다.

### 22-4. WordPress 연결과 확인

OJ 관리자 **수업 → 피지컬 컴퓨팅 평가 → 설정·실행기**에서 `http://127.0.0.1:3038`과 같은 인증키를 저장합니다. 실행 서비스 상태가 준비됨이고 `pxt-microbit/9.1.1;pxt-core/13.0.1;oj-gpio/3`이 표시되어야 합니다. 인증키를 브라우저 설정에 넣거나 실행기 포트를 인터넷에 공개하지 않습니다.

같은 릴리스의 실행기와 이미지를 함께 갱신합니다. WordPress는 상태·채점 응답 모두 `sandbox=docker-no-network`인 경우만 수용하며 개발용 `test-process`는 거부합니다. 준비 상태는 이미지 존재를 5초간 캐시한 값으로 실제 컴파일·실행 성공을 대신하지 않습니다. 반드시 아래 예제 채점을 실제로 실행합니다. 작업 이미지 내부에도 40초 제한이 있고 원격 이미지 pull은 금지하지만, 서비스 강제 재시작·OOM·시간 초과 후 잔여 컨테이너가 없는지 운영 호스트에서 확인해야 합니다.

**확인 항목:** 교사 계정으로 예제 과제를 공개하고 학생 계정에서 센서 실험·자동 채점을 실행합니다. Docker 작업이 네트워크 없음·읽기 전용·비루트·메모리/CPU/PID 제한으로 시작되는지, 시간 초과 시 회수되는지 확인합니다. 이미지를 삭제하거나 실행 서비스를 중지한 경우에는 성공 점수가 저장되지 않아야 합니다. 운영 데이터베이스에서 본인 프로젝트 복원과 교사별 관리 권한도 확인합니다.

실제 기기는 플러그인의 `docs/VALIDATION.md`에 있는 목록대로 별도 확인합니다. HEX 드라이브 복사, USB 장치 선택·전송·취소·재연결, V1/V2 보드, 실제 핀 배선·PWM 동작이 대상입니다.

서비스를 더 이상 사용하지 않으면 다음 명령으로 자동 시작과 실행을 중지합니다. WordPress 플러그인 삭제만으로 서비스와 이미지는 제거되지 않습니다. 학습 기록·인증키·기존 버전 폴더를 먼저 백업하고, 서버 파일과 이미지의 영구 삭제는 별도로 결정합니다.

```bash
sudo systemctl disable --now oj-physical-computing-runner
```

### 22-5. RC 시험 서버 검증 — 기능 동결 후

**필요한 플러그인:** 피지컬 컴퓨팅 출시 후보와 OJ Platform. **실행 환경:** 운영과 분리한 Ubuntu 24.04 amd64 시험 서버/VM·호스트 직접 설치 WordPress·PHP 8.3/POSIX·Python 3·활성 rootful `docker.service`·기존 HUSTOJ입니다. **변경 범위:** 표식 파일, 웹 루트 밖 비공개 시험 설정·결과, 명시적으로 허용한 마이크로비트 설치/서비스와 자기 시험 자료입니다. HUSTOJ 컨테이너·daemon·DB를 변경하는 도구가 아닙니다.

일반 기능은 0.5.1에서 동결했습니다. 코드 결함은 새 rc 번호로 수정하고 ZIP을 덮어쓰지 않습니다. 동봉 `docs/ACCEPTANCE-CHECKLIST.md`와 `docs/ACCEPTANCE-REPORT-TEMPLATE.md`에 각 근거를 채웁니다. `PENDING`, `SKIP`, `manual_approval_pending`과 명령 종료 코드 0은 정식 1.0 승인과 다릅니다.

먼저 **20단계의 DB·웹·서버 설정 백업**과 별도 시험 환경의 복원 수단을 확보하고, 설치 ZIP과 동봉 체크섬을 같은 폴더에서 확인합니다. WordPress ZIP은 설치·활성화하되 실패 복원 시험 전에 기존 실행기를 유지합니다. 신규 서버에 기존 실행기가 없으면 롤백 시험은 별도 이전 버전 기준 환경에서 수행합니다.

```bash
sha256sum --check oj-physical-computing-1.0.0-rc.2.zip.sha256
sudo install -d -m 0700 /root/oj-physical-computing-acceptance
sudo install -d -m 0700 -o www-data -g www-data /var/lib/oj-physical-computing-acceptance
sudo vi /home/judge/src/web/wp-content/oj-physical-computing-acceptance.json
```

파일에 다음 내용을 넣고 주소를 실제 시험 WordPress 주소로 바꿉니다. `https://microbit-trial.example.org/`는 예시입니다. 마지막 `/`까지 비공개 설정의 `baseUrl`과 같아야 하며 표식에는 비밀값을 넣지 않습니다.

```json
{"testServer":true,"marker":"oj-physical-computing-acceptance-v1","baseUrl":"https://microbit-trial.example.org/"}
```

```bash
sudo chmod 0644 /home/judge/src/web/wp-content/oj-physical-computing-acceptance.json
sudo docker ps --no-trunc --format 'table {{.ID}}\t{{.Names}}\t{{.Status}}'
```

아래 `hustoj-judge`도 예시이므로 위에서 확인한 정확한 이름 또는 전체 64자리 ID로 바꿉니다. 여러 컨테이너면 `--hustoj-container`를 반복합니다(최대 8개). 보고서는 새 파일/디렉터리로 만들며 덮어쓰지 않습니다.

```bash
sudo bash /home/judge/src/web/wp-content/plugins/oj-physical-computing/scripts/acceptance/host-check.sh snapshot --label before --wp-root /home/judge/src/web --hustoj-container hustoj-judge --output /root/oj-physical-computing-acceptance/before.json
bash /home/judge/src/web/wp-content/plugins/oj-physical-computing/scripts/acceptance/install-cycle.sh plan
```

**다음 두 명령은 시험 서버의 마이크로비트 서비스·설치를 실제로 변경합니다.** `rollback`은 새 서비스 활성화 후 canary를 의도적으로 실패시켜 기존 env/unit·활성/자동 시작 상태·인증 health·WordPress 연결 복원을 확인합니다. 기존 실행기가 활성이고 파일이 root로 보호돼 있어야 합니다. `install`은 실제 설치·재실행·진단을 수행합니다. 각각 원래 설치기의 OS/Node/이미지 보존 정책을 따르며 DB/웹 백업 복구·전원 차단 복원을 대신하지 않습니다.

```bash
sudo bash /home/judge/src/web/wp-content/plugins/oj-physical-computing/scripts/acceptance/install-cycle.sh rollback --wp-root /home/judge/src/web --wp-user www-data --output-dir /root/oj-physical-computing-acceptance/rollback-rc6 --allow-test-service-changes
sudo bash /home/judge/src/web/wp-content/plugins/oj-physical-computing/scripts/acceptance/install-cycle.sh install --wp-root /home/judge/src/web --wp-user www-data --output-dir /root/oj-physical-computing-acceptance/install-rc6 --allow-test-service-changes
sudo bash /home/judge/src/web/wp-content/plugins/oj-physical-computing/scripts/acceptance/host-check.sh snapshot --label after --wp-root /home/judge/src/web --hustoj-container hustoj-judge --output /root/oj-physical-computing-acceptance/after-install.json
sudo bash /home/judge/src/web/wp-content/plugins/oj-physical-computing/scripts/acceptance/host-check.sh compare --before /root/oj-physical-computing-acceptance/before.json --after /root/oj-physical-computing-acceptance/after-install.json --output /root/oj-physical-computing-acceptance/compare-install.json
```

**다시 불러오기:** 위 설치 시험이 마이크로비트 서비스를 재시작합니다. 읽기 전용 도구는 HUSTOJ·Docker·nginx·PHP-FPM을 재시작하지 않습니다. 재부팅·VM 복원·DB 복구는 별도 시험 복제 환경에서 수동 확인하며, 전체 VM 복원은 HUSTOJ도 되돌릴 수 있어 무변경 비교와 분리합니다.

DB 도구는 일반 WordPress OS 계정으로 실행합니다. 도구의 쿼리는 읽기 전용이며 SHORTINIT을 사용합니다. 실제 SQL의 EXPLAIN과 쿼리/Repository p50/p95를 구분해 출력하고 자료 원문·DB 오류·키를 덤프하지 않습니다.

```bash
sudo -u www-data /usr/bin/php8.3 /home/judge/src/web/wp-content/plugins/oj-physical-computing/scripts/acceptance/wp-db-check.php --wp-root /home/judge/src/web --iterations 5
```

최종 측정은 실제 대표 교사·과제·학생·중간 커서·그룹·기존 수업 번호로 반복합니다. 아래 숫자는 예시입니다. --class-id는 수업 번호(기존 배포와 새 수업 목록), --assignment-id는 새 수업 배정 번호, --group-id는 기존 그룹 제한 배포 번호입니다. 실제 존재하는 범위를 지정하고 없는 범위 옵션은 뺍니다. 첫/중간/끝 페이지와 편중 자료를 기록하고, 빈 결과의 빠른 측정만으로 승인하지 않습니다. 새 파일 리다이렉션은 `set -C`로 덮어쓰기를 거부합니다.

```bash
sudo sh -c 'umask 077; set -C; runuser -u www-data -- /usr/bin/php8.3 /home/judge/src/web/wp-content/plugins/oj-physical-computing/scripts/acceptance/wp-db-check.php --wp-root /home/judge/src/web --owner-id 10 --exercise-id 25 --learner-id 20 --before-id 5000 --group-id 7 --class-id 9 --assignment-id 12 --iterations 5 > /root/oj-physical-computing-acceptance/db-middle.json'
```

REST 시험에는 서로 다른 비관리자 시험 계정 4명을 준비합니다. 교사 A/B는 실습 교사 권한, 학생 A/B는 실습 참여 권한만 부여합니다. 교사 A가 관리하는 실제 수업(class)에 학생 A만 참여시키고 학생 B는 그 수업 밖에 둡니다. 두 수업 격리를 확인하려면 교사 A가 관리하는 수업을 두 개 준비합니다. 그룹은 실제 학급 구성원이며 수업이 연결한 그룹의 참여 규칙은 플랫폼이 적용합니다. 각 계정 프로필에서 시험용 Application Password를 만들고 아래 비공개 파일에만 적습니다. root는 WordPress를 부트스트랩하지 않습니다.

```bash
sudo -u www-data sh -c 'umask 077; set -C; cat /home/judge/src/web/wp-content/plugins/oj-physical-computing/scripts/acceptance/config.example.json > /var/lib/oj-physical-computing-acceptance/accounts.json'
sudo -u www-data vi /var/lib/oj-physical-computing-acceptance/accounts.json
```

`baseUrl`, 시험 사용자명·앱 암호, 실제 `classIds.teacherA/studentA/studentB`, HUSTOJ 읽기 주소를 채웁니다. 예시 암호는 실제 자격이 아닙니다. HUSTOJ probe는 같은 호스트의 `/` 또는 `status.php/problemset.php/index.php` GET만 허용하고 실제 제출은 하지 않습니다. 생성 도구는 표식·실제 siteurl·4명 권한을 확인하고 세션 없는 nonce를 새 0600 파일에 넣습니다. 이 과정은 명시적 허용 후 정상 WordPress를 부트스트랩하므로 일반 플러그인/사용자 hooks는 쓸 수 있습니다. 실제 앱 암호 인증은 REST 도구에서 검사합니다.

```bash
sudo -u www-data /usr/bin/php8.3 /home/judge/src/web/wp-content/plugins/oj-physical-computing/scripts/acceptance/wp-nonce.php --wp-root /home/judge/src/web --config /var/lib/oj-physical-computing-acceptance/accounts.json --output /var/lib/oj-physical-computing-acceptance/accounts-with-nonces.json --allow-wordpress-bootstrap
sudo -u www-data /opt/oj-physical-computing-node-24.22.1/bin/node /home/judge/src/web/wp-content/plugins/oj-physical-computing/scripts/acceptance/rest-check.mjs --config /var/lib/oj-physical-computing-acceptance/accounts-with-nonces.json --report /var/lib/oj-physical-computing-acceptance/rest-readonly.json
sudo -u www-data /opt/oj-physical-computing-node-24.22.1/bin/node /home/judge/src/web/wp-content/plugins/oj-physical-computing/scripts/acceptance/rest-check.mjs --config /var/lib/oj-physical-computing-acceptance/accounts-with-nonces.json --report /var/lib/oj-physical-computing-acceptance/rest-writes.json --allow-test-writes
sudo -u www-data /opt/oj-physical-computing-node-24.22.1/bin/node /home/judge/src/web/wp-content/plugins/oj-physical-computing/scripts/acceptance/rest-check.mjs --config /var/lib/oj-physical-computing-acceptance/accounts-with-nonces.json --report /var/lib/oj-physical-computing-acceptance/rest-load.json --allow-test-writes --load
```

REST 기본 읽기 전용은 GET만 보내고 도구가 시험 자료를 바꾸지 않는다는 뜻이며 WordPress/캐시 hooks의 내부 쓰기까지 막는 것은 아닙니다. 쓰기 시험은 실행 중 만든 과제의 ID·소유자를 재확인한 자료만 수정·회수합니다. 부하는 기본 동시 2·초당 2·20건, 상한 전체 200요청·동시 4·초당 5·부하 60건·5분입니다. 네 계정의 제한된 시험이므로 예상 학급 전체 동시 세션 검증은 별도로 수행합니다.

**스키마 5 복구:** 실행기 `install-cycle rollback`은 서비스·환경·연결의 실패 복원을 시험하며 WordPress 플러그인/DB를 이전 버전으로 되돌리지 않습니다. 별도 복제 환경에서 코드·DB를 같은 시점 백업으로 복원해 일반/수업 프로젝트·배정·점수 분리를 대조합니다. rc.2 이하 코드를 새 수업 기록이 있는 DB에 그대로 적용하면 수업 식별자 필터를 적용하지 못하므로 코드만 낮추지 않습니다.

**HUSTOJ 병행 부하 확인:** 도구가 실행되는 동안 별도 시험 계정으로 HUSTOJ의 알려진 정답·오답·시간 초과 문제를 실제 제출하고 제출 번호·기대/실제 판정·대기/완료 시간·CPU/RAM/I/O·디스크를 기록합니다. HTTP GET 지연을 judged 처리량으로 승인하지 않습니다. 그룹 탈퇴·기존 수업 접근·공개 회수·실제 MySQL 동시 행 잠금·DB/웹 백업 복원·Docker OOM/시간 제한·잔여 작업·재부팅도 동봉 체크리스트에서 수동 근거를 채웁니다.

REST cleanup은 **archive만** 수행합니다. 관련 프로젝트·시도는 보관되므로 보고서의 `cleanupPending/creationOutcomeUncertain`을 확인하고 시험 VM 복원 또는 시험 계정 개인정보 삭제의 배치 완료를 따로 검증합니다. 종료 후 시험용 Application Password를 폐기하고 표식·자격 파일만 개별 제거합니다. 비밀 없는 결과는 보관합니다.

```bash
sudo rm -- /home/judge/src/web/wp-content/oj-physical-computing-acceptance.json
sudo -u www-data rm -- /var/lib/oj-physical-computing-acceptance/accounts.json /var/lib/oj-physical-computing-acceptance/accounts-with-nonces.json
```

**확인·판정:** 현장 보고서와 `docs/ACCEPTANCE-REPORT-TEMPLATE.md`를 대조해 필수 항목·지원 규모·검수자를 채웁니다. USB를 정식 지원에 포함하면 V1/V2·Chrome/Edge의 실제 전송/실행/취소/분리/재연결도 기록합니다. 현재 동봉된 로컬 모의 시험 결과는 실제 서버 승인을 대신하지 않습니다.

### 22-6. 두 보드의 제한 부하 측정

**필요한 플러그인:** Arduino를 포함한 최신 피지컬 컴퓨팅와 22-0 설치를 완료한 실행기. **바꾸는 파일:** 없음. **다시 불러오기:** 없음. 아래 검사는 루프백 실행기에 micro:bit·Uno 실제 컴파일/채점을 각각 6회, 최대 동시 2건으로 요청합니다. 전체 학급 부하 승인이 아닌 초기 측정입니다. 첫 실패·혼잡 응답에서 추가 요청을 멈추며, 새 요청을 시작하는 시간은 4분 이내·이미 시작한 요청의 제한은 60초입니다. WordPress DB·수업·학생 제출·HUSTOJ 자료를 만들거나 바꾸지 않습니다.

먼저 22-0 설치·진단을 완료하고, HUSTOJ 기준 지연·처리량과 22-5 호스트 스냅샷을 확보합니다. 다른 SSH 창에서 다음 명령으로 두 채점 작업과 HUSTOJ의 CPU·메모리를 관찰할 수 있습니다. 마칠 때 Ctrl+C를 누릅니다. Docker를 재시작하거나 정리하는 명령이 아닙니다.

```bash
sudo docker stats --format 'table {{.Name}}\t{{.CPUPerc}}\t{{.MemUsage}}'
```

다음 블록 전체를 SSH에 붙여 넣습니다. 보호된 실행기 설정은 데이터로만 읽고 인증키는 명령 인자·출력·환경변수에 넣지 않습니다. JSON의 passed가 true이고 두 보드가 각각 requests 6·passed 6인지 확인합니다. p50/p95는 컴파일과 실제 채점을 합한 응답 시간이며, CPU 수치는 같은 시간대의 호스트 전체 사용률입니다. freeMemoryBytes는 시점의 여유 메모리로 캐시를 포함한 가용 메모리나 최고 사용량과 다릅니다. 호스트 결과에는 다른 서비스의 부하도 함께 반영됩니다.

```bash
sudo /opt/oj-physical-computing-node-24.22.1/bin/node --input-type=module <<'NODE'
import {readFileSync,lstatSync} from 'node:fs';
import {cpus,freemem,totalmem,loadavg} from 'node:os';
import {pathToFileURL} from 'node:url';
const root='/home/judge/src/web/wp-content/plugins/oj-physical-computing';
try {
  const file='/etc/oj-physical-computing/runner.env',stat=lstatSync(file);
  if(!stat.isFile()||stat.isSymbolicLink()||stat.uid!==0||(stat.mode&0o027)!==0||stat.size>65536)throw Error();
  const lines=readFileSync(file,'utf8').split(/\r?\n/);
  function setting(key){const rows=lines.filter(line=>line.startsWith(key+'='));if(rows.length!==1)throw Error();const raw=rows[0].slice(key.length+1);return raw.startsWith('"')?JSON.parse(raw):raw;}
  const host=setting('PHYSICAL_COMPUTING_RUNNER_HOST'),port=setting('PHYSICAL_COMPUTING_RUNNER_PORT'),token=setting('PHYSICAL_COMPUTING_RUNNER_TOKEN');
  if(host!=='127.0.0.1'||!/^\d{4,5}$/.test(port)||Number(port)>65535||Number(port)<1024)throw Error();
  const url='http://127.0.0.1:'+port,runtime='pxt-microbit/9.1.1;pxt-core/13.0.1;oj-gpio/3';
  const release=JSON.parse(readFileSync(root+'/runner/package.json','utf8')).version;
  const {checkRunner}=await import(pathToFileURL(root+'/runner/install-tools/runner-check.mjs').href);
  await checkRunner('health',url,token,runtime,fetch,release);
  const cpu=()=>cpus().reduce((a,c)=>({idle:a.idle+c.times.idle,total:a.total+Object.values(c.times).reduce((x,y)=>x+y,0)}),{idle:0,total:0});
  const start=Date.now(),before=cpu(),samples=[];
  for(let round=0;round<6&&Date.now()-start<240000;round++){
    const rows=await Promise.all(['canary','uno'].map(async mode=>{const at=Date.now();try{await checkRunner(mode,url,token,runtime,fetch,release);return{board:mode==='uno'?'arduino-uno':'microbit',passed:true,ms:Date.now()-at};}catch{return{board:mode==='uno'?'arduino-uno':'microbit',passed:false,ms:Date.now()-at};}}));
    samples.push(...rows);if(rows.some(row=>!row.passed))break;
  }
  const after=cpu(),byBoard={};
  for(const board of ['microbit','arduino-uno']){const rows=samples.filter(s=>s.board===board),times=rows.map(s=>s.ms).sort((a,b)=>a-b),p=q=>times[Math.max(0,Math.ceil(times.length*q)-1)]??null;byBoard[board]={requests:rows.length,passed:rows.filter(s=>s.passed).length,p50Ms:p(.5),p95Ms:p(.95),maxMs:times.at(-1)??null};}
  const passed=samples.length===12&&samples.every(row=>row.passed);
  console.log(JSON.stringify({passed,release,requests:samples.length,maxConcurrency:2,durationMs:Date.now()-start,byBoard,host:{cpuBusyPercent:Math.round(1000*(1-(after.idle-before.idle)/Math.max(1,after.total-before.total)))/10,freeMemoryBytes:freemem(),totalMemoryBytes:totalmem(),loadAverage:loadavg()},scope:'Loopback compiler/grader load only; no WordPress DB writes or HUSTOJ submissions.'},null,2));
  if(!passed)process.exitCode=1;
}catch{console.error('Load check stopped. Check installation/readiness and protected configuration; no credentials were printed.');process.exitCode=1;}
NODE
```

전후 HUSTOJ 판정 시간·정확성·컨테이너 재시작 횟수와 비교합니다. 이 스크립트는 HUSTOJ 문제를 자동 제출하지 않으므로 HUSTOJ의 실제 처리량은 별도 시험 계정의 알려진 문제로 측정합니다. 실행기 혼잡·실패가 나면 먼저 --check 진단과 서비스 상태를 확인하며 같은 부하를 자동 반복하지 않습니다. WordPress·새 평가 테이블의 실제 DB 계획은 동봉 PHYSICAL-DB-CHECK.sql과 22-5의 DB 도구로 별도 확인합니다.

## 23. 웹진 WordPress DB와 PHP 확인

**필요한 플러그인:** 이달의 발견 웹진과 웹진 업로드 브리지 v2가 포함된 OJ Platform. **바꾸는 대상:** 현재 WordPress DB의 사이트 접두사 웹진 테이블 11개와 웹진 옵션, 필요한 경우 PHP 8.3 확장 설정. **다시 불러오기:** 확장 설정을 바꿨을 때 `php8.3-fpm`. **확인:** 실제 코어 연동, CLI·FPM 확장, WordPress DB 연결, 활성화와 이전 자료의 명시 이관.

아래는 WordPress가 `/home/judge/src/web`, PHP-FPM 서비스 계정이 `www-data`인 예시입니다. 먼저 20단계 백업을 완료합니다. WordPress가 다른 위치이거나 FPM 풀이 다른 계정이면 실제 경로·계정으로 명령을 맞춥니다. 웹진은 WordPress가 사용하는 MySQL/MariaDB 연결과 `$wpdb->prefix`를 사용합니다. 새 DB·비공개 폴더·`OJ_WEBZINE_STORAGE` 상수를 만들 필요가 없고 `pdo_sqlite`도 필요하지 않습니다. 웹진 설치를 위해 `wp-config.php`나 nginx를 편집하거나 추가 포트를 열지 않습니다.

이전 SQLite 판을 사용했다면 23-4를 먼저 읽습니다. 기존 자료는 자동 이관하거나 삭제하지 않으며, 이관 대기가 확인된 사이트는 이관이 끝날 때까지 조회·수정·예약 작업·AI를 보류합니다. WordPress DB가 비었다는 이유로 이전 자료를 버리고 새 웹진으로 운영하지 않습니다.

### 23-1. WordPress와 코어 연동 확인

7단계의 nginx 웹 루트와 다음 WordPress 파일이 같은 사이트를 가리키는지 확인합니다.

```bash
test -f /home/judge/src/web/wp-load.php
test -f /home/judge/src/web/wp-config.php
```

웹진은 코어의 버전 문자열만으로 설치 가능 여부를 판단하지 않습니다. OJ Platform 2.22.1 이상·3.0.0 미만과 웹진 업로드 브리지 v2를 먼저 설치·활성화한 뒤, 다음 명령으로 실제 로드되는 코어를 확인합니다.

```bash
sudo -u www-data php8.3 -r 'require "/home/judge/src/web/wp-load.php"; if (!defined("OJ_PLATFORM_VERSION") || version_compare(OJ_PLATFORM_VERSION, "2.22.1", "<") || version_compare(OJ_PLATFORM_VERSION, "3.0.0", ">=") || !defined("OJ_PLATFORM_WEBZINE_UPLOAD_BRIDGE") || OJ_PLATFORM_WEBZINE_UPLOAD_BRIDGE < 2 || !class_exists("CodingPanda\\OjPlatform\\Kernel\\Addon\\WebzineHost")) { fwrite(STDERR, "Webzine bridge v2 is missing.\n"); exit(1); } echo "Webzine bridge v2 ready.\n";'
```

검사가 실패하면 WordPress DB 연동이 포함된 새 코어 패키지를 먼저 설치합니다. 브리지 v1 이하 코어는 이 웹진의 WordPress DB 계약을 제공하지 않습니다. `wp-config.php`에 버전이나 브리지 상수만 수동 추가하는 방법은 실제 연동을 제공하지 않습니다.

### 23-2. PHP 확장과 서비스 계정 확인

mbstring은 한글·UTF-8 처리에, SimpleXML은 RSS·Atom 읽기에 사용합니다. 공통 8단계에서 수동 준비했거나 이미 확장이 켜져 있으면 아래 `--check`로 확인합니다. 새 일괄 준비는 웹진 ZIP을 업로드해 플러그인 폴더를 먼저 만든 뒤, **활성화 전에 SSH에서** 동봉 `resources/server/install.sh`를 실행합니다.

지원 환경은 Ubuntu/Debian Linux, systemd에서 이미 loaded·active인 PHP-FPM, PHP 8.3 이상의 8.x입니다. WordPress 루트에는 `wp-settings.php`·`wp-load.php`와 심볼릭 링크가 아닌 일반 `wp-config.php`가 있어야 합니다. 아래 `8.3`은 WordPress 웹 요청을 실제 처리하는 FPM 버전이어야 합니다. 다른 버전이면 명령의 PHP 값과 확인 명령도 실제 값으로 맞춥니다. 스크립트가 새 FPM이나 PHP 저장소·WordPress를 설치하거나 nginx 소켓을 바꾸지는 않습니다.

```bash
bash '/home/judge/src/web/wp-content/plugins/oj-science-webzine/resources/server/install.sh' --help
sudo bash '/home/judge/src/web/wp-content/plugins/oj-science-webzine/resources/server/install.sh' \
  webzine '/home/judge/src/web' '8.3' --check
```

`--help`·`--check`는 무변경입니다. `--check`는 root를 강제하지 않지만 FPM 설정 읽기 권한이 필요해 예시처럼 `sudo`를 사용합니다. 미준비이면 다음을 점검 시간에 실행합니다.

```bash
sudo bash '/home/judge/src/web/wp-content/plugins/oj-science-webzine/resources/server/install.sh' \
  webzine '/home/judge/src/web' '8.3' --apply
sudo bash '/home/judge/src/web/wp-content/plugins/oj-science-webzine/resources/server/install.sh' \
  webzine '/home/judge/src/web' '8.3' --check
```

`--apply`만 root가 필요하며 기존 FPM 설정의 `-t` 선검사 후 실행 잠금, 같은 버전의 CLI·mbstring·XML 패키지 설치, CLI/FPM 각각 `phpenmod`, 두 SAPI 확장 검사와 FPM `-t`, 해당 FPM 재시작·활성 상태 확인을 수행합니다. PHP 8.3 예시는 `php8.3-cli`·`php8.3-mbstring`·`php8.3-xml`, `phpenmod -v 8.3 -s cli mbstring simplexml`과 `-s fpm`, `php8.3-fpm`에 대응합니다. 첫 실패에서 후속 단계를 중단하며 설치된 패키지는 유지합니다. 원인을 해결한 뒤 같은 경로·버전으로 재실행할 수 있습니다. 종료 코드는 준비 완료 0, 미준비·환경/단계 실패 1, 인수·모드/버전 형식 오류 2입니다. 모드를 생략해도 적용하지 않습니다.

패키지 명령의 `NEEDRESTART_MODE=l`은 needrestart가 재시작 대상을 목록으로만 제시하게 하며 패키지 자체 설치 스크립트의 서비스 재시작까지 막지는 않습니다. 동봉 스크립트는 DB·wp-config.php·nginx·기존 SQLite·원고·권한·예약 작업을 바꾸지 않고 플러그인도 활성화하지 않습니다. 이전 SQLite 이관은 **23-4**로 별도 진행합니다. 자세한 인수·실패 안내는 플러그인의 `resources/server/README.md`에 있습니다.

다음 수동 확인으로 CLI·FPM과 서비스 계정을 대조할 수도 있습니다.

```bash
php8.3 -r 'if (!function_exists("mb_check_encoding") || !function_exists("simplexml_load_string")) { fwrite(STDERR, "Required PHP extensions are missing.\n"); exit(1); } echo "CLI extensions ready.\n";'
sudo php-fpm8.3 -i | grep -E 'Loaded Configuration File|Multibyte Support|SimpleXML support'
sudo grep -nE '^[[:space:]]*(user|group)[[:space:]]*=' /etc/php/8.3/fpm/pool.d/www.conf
```

FPM 정보의 mbstring·SimpleXML이 활성화되고 풀의 `user`·`group`이 실제 웹 서비스 계정인지 확인합니다. CLI 성공만으로 FPM 준비가 끝났다고 판단하지 않습니다. 다른 풀은 해당 풀 파일을 확인합니다. WordPress **도구 → 사이트 건강 → 정보 → 서버**에서도 웹 PHP 버전을 대조합니다. 활성화 오류의 경로 안내나 콘솔 설정의 **서버 준비 안내** 창은 명령을 선택·복사할 뿐이며, 웹 요청으로 서버 셸을 실행하지 않습니다.

### 23-3. WordPress DB 연결과 활성화

다음 명령은 기존 WordPress DB 연결만 확인하며 비밀번호를 출력하지 않습니다.

```bash
sudo -u www-data php8.3 -r 'require "/home/judge/src/web/wp-load.php"; global $wpdb; if (!is_object($wpdb) || (string)$wpdb->get_var("SELECT 1") !== "1") { fwrite(STDERR, "WordPress DB is not ready.\n"); exit(1); } echo "WordPress DB ready.\n";'
```

성공하면 WordPress 관리자에서 이미 업로드한 웹진을 활성화합니다. 활성화는 현재 WordPress DB에 사이트 접두사를 붙인 다음 11개 InnoDB 테이블을 준비합니다. WordPress DB 계정에 해당 테이블을 만들고 읽고 쓸 권한이 있어야 합니다. 예를 들어 접두사가 `wp_`라면 `wp_ojwz_issue_state`가 됩니다.

- 월호·판·추천: `ojwz_issue_state`, `ojwz_issue_revision`, `ojwz_suggestion`
- RSS·실행·작업 초안: `webzine_feed_preferences`, `webzine_feed_health`, `webzine_feed_items`, `webzine_pulse_slots`, `webzine_working_drafts`, `webzine_month_jobs`
- 수동 원고 입력·중복 집필 방지 기록: `webzine_job_inputs`, `webzine_job_receipts`

새 설치는 콘솔 **이달의 발견 → 설정**에서 학교·AI·RSS와 권한을 설정한 뒤 읽기·추천·편집·별도 승인을 점검합니다. 기존 SQLite 자료가 있으면 다음 이관을 마친 뒤 사용을 재개합니다. 비활성화·일반 삭제에서 이 테이블과 웹진 옵션을 지우지 않습니다.

### 23-4. 이전 SQLite 자료를 WordPress DB로 명시 이관

SQLite 판을 사용했던 사이트에만 적용합니다. 먼저 웹진 설정의 정기 실행을 끄고 외부 `pulse/monthly` 예약도 중단합니다. 20단계에 따라 WordPress DB·웹진 옵션·이전 비공개 폴더를 같은 시점으로 백업하고 복제 환경에서 먼저 시험합니다. 기존 `OJ_WEBZINE_STORAGE` 상수·환경 변수·웹진 옵션은 이전 폴더를 확인하는 단서이며 새 저장 경로로 사용하지 않습니다. 이관 전에는 기존 선언·옵션·원본 파일을 지우지 않습니다.

다음 예시의 `/srv/oj-platform/science-webzine`은 **실제 이전 저장 경로**로, `123`은 OJ의 웹진 **설정** 권한과 플랫폼 사이트 운영자 자격을 모두 가진 WordPress 사용자 ID로 바꿉니다. WordPress 관리자 역할만으로 이관 권한을 얻지 않습니다. 내보내기 JSON에는 추천·원고 등 비공개 자료가 포함되므로 웹 루트 밖 기존 비공개 폴더에 두고 공개 URL로 배포하지 않습니다.

```bash
python3 --version
test -f /usr/local/bin/wp
sudo -u www-data python3 /home/judge/src/web/wp-content/plugins/oj-science-webzine/resources/migration/export_sqlite.py /srv/oj-platform/science-webzine /srv/oj-platform/science-webzine/legacy-export.json
stat -c '%a %U:%G %n' /srv/oj-platform/science-webzine/legacy-export.json
sudo -u www-data php8.3 /usr/local/bin/wp --path=/home/judge/src/web --user=123 oj-webzine import-legacy /srv/oj-platform/science-webzine/legacy-export.json
```

내보내기는 Python 표준 라이브러리의 SQLite 읽기를 사용하는 **별도 오프라인 도구**입니다. 웹진 PHP에 SQLite 확장을 켜지 않습니다. JSON 형식은 `format: oj-webzine-sqlite-export`, `version: 1`이며 기존 DB 자료·수동 작업 입력·집필 실행 기록을 포함합니다. 파일 권한은 `600`, 소유자는 실행한 서비스 계정이어야 합니다. 기존 내보내기 파일을 덮어쓰지 말고 새 파일명을 사용합니다.

가져오기는 대상 웹진 11개 테이블이 모두 비어 있을 때만 진행합니다. 검증 후 한 트랜잭션으로 저장하고 이관 대기를 해제합니다. 완료 표시도 같은 트랜잭션에 저장해야 하므로 현재 WordPress 옵션 테이블(예: `wp_options`) 역시 InnoDB여야 합니다. 다른 엔진이면 `legacy_options_requires_innodb`로 이관을 멈추며 자동으로 테이블 엔진을 바꾸지 않습니다. DB 관리자가 백업·복구와 기존 플러그인 영향을 확인한 뒤 별도 절차로 전환하고 다시 시도합니다. 다른 자료가 있거나 충돌·형식 오류가 나면 중단하며 기존 WordPress 자료를 덮어쓰지 않습니다. 같은 JSON 파일을 다시 실행하면 SHA-256 확인 후 완료된 이관을 그대로 유지합니다. 다른 JSON으로 재시도하려고 대상 테이블이나 이관 상태를 임의로 지우지 않습니다.

이관 후 월호 수·공개판·원고 판·추천과 철회·RSS 선택·보관 근거·승인·작업 실행 기록을 이전 자료와 대조합니다. 기존 작업 원문의 digest와 실행 기록 키를 보존하므로 같은 원고를 다시 AI에 보내지 않아야 합니다. 복제 환경에서 승인판 1회 발행과 학교별 접근을 확인한 뒤 예약 실행을 재개합니다. 이관 도구는 원본 SQLite·작업 JSON·실행 기록 파일을 삭제하지 않습니다. 복구가 필요하면 예약 작업을 멈춘 상태에서 같은 시점의 WordPress DB·옵션·이전 폴더와 호환 플러그인 패키지를 함께 복구하고 복제 환경에서 검증합니다.

### 23-5. 예약 작업과 CLI 계정

권장 경로는 웹진 설정에서 정기 작업을 켜고 11단계의 WordPress 예약 실행을 사용하는 것입니다. 설정된 학교·AI·RSS와 첫 월간 회차를 시험 환경에서 확인합니다. WordPress 정기 실행과 별도 `pulse/monthly` 예약을 함께 등록하지 않습니다.

기존 운영 절차에서 WP-CLI를 사용한다면 같은 WordPress의 `/usr/local/bin/wp`와 PHP 8.3을 확인하고, 웹 서버와 같은 `www-data` 계정으로 실행합니다. 다음은 WP-CLI가 이미 설치된 시험 서버에서 허용된 월중·월간 작업을 수동 점검하는 명령입니다. 원고 수집·AI 실행·승인판 발행이 발생할 수 있으므로 운영 첫 회차는 스테이징 검증 후 진행합니다.

```bash
test -f /usr/local/bin/wp
sudo -u www-data php8.3 /usr/local/bin/wp cli version
sudo -u www-data php8.3 /usr/local/bin/wp oj-webzine pulse --path=/home/judge/src/web
sudo -u www-data php8.3 /usr/local/bin/wp oj-webzine monthly --path=/home/judge/src/web
```

CLI는 `--path`로 같은 WordPress를 불러와 같은 DB·접두사를 사용합니다. 잠금과 집필 실행 기록도 DB에 저장합니다. 별도 SQLite·파일 잠금 경로를 설정하지 않습니다.

기존 수동 `job-YYYY-MM.json` 흐름을 계속 쓰려면 먼저 허용된 공개 출처·근거 발췌와 기사 배열로 만든 입력 JSON을 DB에 등록합니다. 다음 `2026-12`와 파일 경로·사용자 ID는 실제 값으로 바꿉니다. `import-job`도 웹진 설정 권한과 플랫폼 사이트 운영자 자격을 모두 확인합니다. 학생 추천 원문·계정 정보·개인 입력은 작업 JSON에 넣지 않습니다.

```bash
sudo -u www-data php8.3 /usr/local/bin/wp --path=/home/judge/src/web --user=123 oj-webzine import-job 2026-12 /srv/oj-platform/science-webzine/job-2026-12.json
sudo -u www-data php8.3 /usr/local/bin/wp --path=/home/judge/src/web oj-webzine draft 2026-12
```

`import-job` 이후 집필은 DB에 등록한 입력을 사용하며 파일을 자동 탐색하지 않습니다. 승인·발행은 별도 검토 흐름을 거칩니다. 새 수동 입력 파일을 보관할 위치가 필요하면 공개 URL로 노출하지 않는 운영자 전용 위치를 사용하며, 웹진의 상시 저장 폴더로 설정하지 않습니다.
