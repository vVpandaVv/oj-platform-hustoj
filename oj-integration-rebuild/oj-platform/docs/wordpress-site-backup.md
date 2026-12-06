# WordPress 사이트 백업·복원

| 원하는 복구 범위 | 진입점 |
| --- | --- |
| **이름을 지정한 WordPress DB 전체 + WordPress 루트 전체** (접두사 없는 테이블, `wp-config.php` 포함) | 아래 **전체 복구: 로컬 운영 CLI**. WordPress, 콘솔, WPvivid가 실행되지 않아도 된다. |
| WordPress 관리 화면에서 DB·파일 ZIP 다운로드/업로드 | OJ 콘솔 → WPvivid Backup & Restore. 접두사가 다른 테이블과 구성 파일 자동 복원은 지원하지 않는다. |
| 선택한 플러그인의 데이터만 | 콘솔의 별도 플러그인 선택 모드. WPvivid나 운영 CLI가 필요하지 않다. |

세 형식은 서로 교환할 수 없다. 운영 CLI는 웹 메뉴나 SQL 업로드 API가 아니며 **운영 서버에 직접 덮어쓰는 복원은 제공하지 않는다.**

## 전체 복구: 로컬 운영 CLI

소스 트리의 [wordpress_site_snapshot.py](../tools/i00/wordpress_site_snapshot.py)를 운영자 터미널에서 실행한다. 아래는 PowerShell 예제이며 배포 ZIP에 도구가 있다고 가정하지 않는다. 공식 [WordPress 백업 기준](https://developer.wordpress.org/advanced-administration/security/backup/)에 따라 DB와 파일을 함께 보관한다. DB는 [mariadb-dump](https://mariadb.com/docs/server/clients-and-utilities/backup-restore-and-import-clients/mariadb-dump)와 같은 버전의 `mariadb` 클라이언트로 논리 덤프·복원한다. Python 3.12, MariaDB 11.4 계열 기준이다. Oracle MySQL이나 임의 SQL 파일 가져오기 도구가 아니다.

### 1. 범위와 격리 준비

- 대상은 **DB 한 개의 모든 일반 테이블·데이터**(접두사 필터 없음), 뷰·트리거·루틴·이벤트, 그리고 **루트 아래 모든 일반 파일의 내용과 디렉터리 이름**이다. 덤프/복원 계정에는 모든 해당 객체를 읽거나 만드는 권한이 있어야 한다. 권한으로 숨긴 객체는 자동으로 발견할 수 없다. InnoDB, MyISAM, Aria 외 저장 엔진은 진행하지 않는다. `wp-config.php`가 루트 안에 있고 표준 `wp-admin`, `wp-includes`, `wp-content`가 있는 설치를 대상으로 한다.
- 원본 DB 이름과 루트가 서로 맞는지 관리자가 확인한다. 도구는 설정 PHP를 실행하지 않는다. 유지보수 시간에 웹 쓰기, 업로드, 큐·채점 워커, 예약 작업, 외부 DB 쓰기 및 배포를 모두 멈춘다. DB와 파일을 같은 순간에 찍는 스토리지 스냅숏은 아니므로 **덤프와 파일 복사가 끝날 때까지** 정지 상태를 유지한다.
- 도구·MariaDB 실행 파일은 신뢰할 수 있는 관리 머신의 것을 사용한다. 예제의 `$ops`는 소스 체크아웃에서의 경로다. DB 연결은 로컬 `127.0.0.1`의 실제 포트만 사용한다. 경로는 절대 경로로 지정하고 모든 상위 디렉터리를 미리 만든다. 백업·복원 폴더는 Git, 웹 루트, 자동 PHP 실행·동기화·공유 폴더 밖의 **암호화된 관리 전용 로컬 볼륨**에 둔다. Windows ACL도 관리 계정 전용으로 설정한다. `--encrypted-storage`는 운영자의 확인이지 도구가 암호화한다는 뜻이 아니다.
- 심볼릭 링크·정션·재분석 지점·하드링크·특수 파일, 모호한 파일명은 거부한다. 원본/백업/복원 상위 경로를 신뢰하고 다른 프로세스가 파일을 교체할 수 없게 한다. 바인드 마운트, 루트 밖 업로드·상위 디렉터리의 설정 파일, 오브젝트 스토리지, 별도 Judge DB, 사용자·GRANT, OS 서비스·ACL·소유권·실행 비트·NTFS 대체 스트림은 복제하지 않는다. 이런 요소가 있으면 볼륨/호스트 스냅숏과 별도 DB·저장소 복구를 병행한다. 기존 [I-00 백업](../tools/i00/backup-databases.ps1)과 [I-00 DB 리허설](../tools/i00/restore-rehearsal.ps1)은 WordPress + **별도 Judge DB**를 함께 다루는 다른 워크플로이며 파일/manifest 형식이 다르다.

### 2. 스냅숏 생성

```powershell
$ops = '.\tools\i00\wordpress_site_snapshot.py'
$bin = 'C:\Program Files\MariaDB 11.4\bin'
$bundle = 'E:\Encrypted-Recovery\wp-20261128-01'
python -B $ops snapshot --bin-dir $bin --port 3306 --user backup_operator --database school_wp --root C:\Sites\school --bundle $bundle --operator ops01 --encrypted-storage --writers-stopped
```

암호는 터미널 프롬프트에 입력한다. 자동화에서만 단기 프로세스 환경 `MYSQL_PWD`를 쓰고 끝나면 해제한다. 번들은 새 폴더여야 한다. 성공하면 `wordpress.sql`, `root/`, 마지막으로 `manifest.json`이 생성된다. **성공 출력에 나온 manifest SHA-256을 번들과 다른 신뢰 경로**(예: 쓰기 권한이 분리된 변경 기록)에 보관한다. 복원 때 번들과 함께 받은 체크섬을 신뢰해서는 안 된다. 부분 결과나 출처 불명 폴더, 이메일·웹 업로드로 받은 SQL/ZIP은 사용하지 않는다.

### 3. 새 DB와 새 디렉터리로 복원

네트워크와 서비스가 격리된 새 MariaDB 인스턴스를 시작한다. 원본 DB에 연결할 수 없어야 하며 복제·외부 연결·이벤트 스케줄러를 끈다. 응용 DB가 없어야 한다(기본 빈 `test` 스키마만 예외). 관리 계정에는 전체 DB 목록을 확인할 직접 `SHOW DATABASES` 권한이 필요하다. 대상은 **원본과 다른 실제 포트**, **원본과 다른 `_test`로 끝나는 이름**이어야 한다. 빈 DB나 빈 디렉터리라도 미리 만들지 않는다. 아래 경로는 오프라인 검수용이며 웹 서버 문서 루트로 설정하지 않는다.

```powershell
$pin = Read-Host '독립 보관된 manifest SHA-256'
python -B $ops restore --bin-dir $bin --port 3307 --user rehearsal_operator --database school_wp_test --bundle $bundle --new-root E:\Isolated\school-restored --operator ops01 --manifest-sha256 $pin --confirmed-isolated-target
```

도구는 manifest·덤프 크기/해시·파일 트리를 검증하고, 없는 디렉터리에만 복사한 뒤 복원된 파일을 다시 읽어 대조한다. 빈 새 DB를 생성해 덤프를 이진 스트림으로 입력하고 테이블/뷰·트리거·루틴·이벤트 이름 목록을 비교한다. 구성 파일의 운영 연결 정보를 임의로 바꾸지 않는다. **복원 직후 그대로 웹 서버를 켜지 않는다.** 실패한 경우 이미 만들어진 디렉터리나 DB는 자동으로 삭제하지 않는다. 원인을 확인하고 새로운 일회용 인스턴스·경로에서 다시 시작한다.

### 4. 인수 및 전환

1. 먼저 복원된 `wp-config.php`, 업로드, 비공개 자료의 해시와 접두사가 없는 OJ 테이블의 대표 레코드·행 수를 원본 기록과 대조한다. DB 객체 목록 일치만으로 데이터 내용이나 모든 애드온 동작이 증명되는 것은 아니다.
2. 파일 검증 **후** 복원본의 `DB_HOST`, `DB_NAME`, 계정·키, `WP_HOME`/플러그인 엔드포인트를 격리 환경용으로 교체한다. 운영 비밀값·DB를 재사용하지 않는다. DB 이름이 박힌 뷰/루틴, DEFINER, 외부 경로, 파일 권한과 실행 비트도 검토한다.
3. 외부 메일·웹훅·채점·결제·예약 작업을 차단한 채 WordPress 로그인, 글/옵션, 미디어와 OJ 조회·제출을 확인한다. 운영 전환은 별도 승인과 롤백 계획으로 진행한다. 이 CLI는 DNS, 운영 설정, 실제 서비스 시작을 변경하지 않는다.

### 실제 전체 복원 시험

2026-11-28, Windows / Python 3.12.14 / MariaDB 11.4.10 / WordPress 7.1 / PHP 8.5.5. 비어 있는 데이터 디렉터리 두 개에서 서로 다른 루프백 포트로 MariaDB를 시작했다. 원본에 WordPress를 설치하고 DB와 파일에 합성 표식을 넣었다. 스냅숏은 **테이블 13개, 루트 파일 3,785개, 하위 디렉터리 469개**였다. 백업 후 원본 DB·설정·업로드 표식을 바꿨다.

| 새 대상에서 확인한 항목 | 결과 |
| --- | --- |
| 원본에 있던 접두사 없는 `oj_unprefixed` 바이너리 행 | `00FF010A` 그대로 복구 |
| `trial_options` WordPress 옵션 | 원본의 변경 후 값이 아닌 백업 시점 값 `snapshot` |
| `wp-config.php` | 대상 설정으로 바꾸기 **전** SHA-256이 백업 시점 원본과 일치 |
| 일반 업로드, 루트 `.htaccess`, 빈 디렉터리 | 업로드 256바이트와 숨김 파일 내용 일치, 빈 디렉터리 유지 |
| 복원본 기동 | 대상 DB 이름·포트만 변경한 뒤 PHP CLI로 WordPress 기동, 대상 옵션과 구성 상수 확인 |

변조된 SQL/파일과 틀린 manifest 핀은 대상 DB·디렉터리를 만들기 전에 실패했다. 동일 원본 포트, 잘못된 DB 이름, 누락된 격리 확인, 기존 대상, 하드링크와 정션도 거부했다. **합성 데이터로 논리 복원과 파일 복원을 시험한 것이며**, 디스크 암호화 여부, 다른 운영체제의 메타데이터, 외부 Judge/채점 워커, 운영 OJ의 모든 업무 흐름을 인증한 것이 아니다.

재현 스크립트: [wordpress_site_snapshot_test.py](../tests/Integration/wordpress_site_snapshot_test.py). 인수 없이 실행하면 경로 보호 검사를 한다. 실제 왕복 시험은 Windows에서 신뢰하는 **설정 전의 깨끗한 WordPress 배포본**과 로컬 도구 경로를 지정한다. 기존 서버를 사용하지 않고 임시 DB 둘과 사이트를 생성·종료·정리한다.

```powershell
python -B .\tests\Integration\wordpress_site_snapshot_test.py --live --bin-dir $bin --wordpress-dist E:\TestInputs\wordpress --php D:\php\php.exe --php-extensions D:\php\ext
```

## WPvivid: 관리자 화면

다음은 편의를 위한 **부분 범위**다. 백업 생성, 다운로드, 업로드, 복원 확인은 WPvivid에서 수행한다.

## 백업 전 범위 확인

| 대상 | 무료판 DB + 파일의 범위 | 관리자가 별도로 할 일 |
| --- | --- | --- |
| WordPress DB | 현재 DB에서 실제 WordPress 접두사가 붙은 일반 테이블. 글, 사용자, 옵션, 같은 접두사의 플러그인 테이블을 포함한다. 공급자 내부 제외 테이블과 뷰 등이 있어 전체 DB 덤프와는 다르다. | 접두사를 `wp_`로 가정하지 말고 원본 테이블명·행 수·대표 레코드를 기록한다. |
| 다른 접두사·접두사 없는 OJ 테이블, 외부 DB | 기본 덤프에서 제외된다. 같은 DB에 있다고 해서 포함되지 않는다. | 필요한 테이블과 채점 DB를 식별하고 호스팅/DB 관리 도구로 일관된 별도 백업을 만든다. 복원 후 제출·문제 참조 관계를 대조한다. |
| 미디어·플러그인·테마·코어 | 일반 WordPress 업로드 파일은 포함된다. 공급자 자신의 플러그인, 백업 디렉터리 등은 예외다. 심볼릭 링크 대상, 파일 크기 제한, 사용자가 지정한 제외 설정도 확인한다. | 업로드 실제 경로와 파일 해시를 기록한다. 외부 오브젝트 스토리지, 웹 루트 밖의 채점 데이터·비공개 파일은 각각 백업한다. |
| 구성과 비밀정보 | `wp-config.php`는 아카이브에 들어갈 수 있지만 자동 복원되지 않는다. 공급자 문서상 `.htaccess`도 자동 복원하지 않는다. | 구성·키를 별도 암호화 보관한다. 대상 DB 접속 정보, 경로, 호스트별 설정을 검토해 필요한 값만 적용한다. |
| 서버 환경 | PHP 확장, 웹 서버 설정, 시스템 cron, 채점 워커, 큐, DNS 등은 사이트 ZIP으로 재구축되지 않는다. | 설정·버전·시작 순서를 따로 보관하고 격리된 대상에서 재구성한다. |

쓰기 중인 제출·파일과 DB가 같은 시점을 가리켜야 한다. 필요하면 유지보수 시간에 쓰기와 워커를 멈추고 WPvivid 및 보조 백업을 같은 시점에 만든다. 사이트 ZIP에는 계정·학생 자료와 DB 비밀번호가 들어갈 수 있다. 공개 웹 경로·공유 게시판에 두지 말고 접근을 제한한 암호화 저장소에 보관한다.

## 백업과 다운로드

1. 단일 사이트의 WordPress 관리자로 로그인한다. 미설치면 **플러그인 추가**에서 [WPvivid Backup](https://wordpress.org/plugins/wpvivid-backuprestore/) 무료판을 확인해 설치하고 활성화한다. OJ가 자동으로 설치하거나 권한을 주지는 않는다.
2. OJ의 사이트 백업 링크 또는 **WPvivid Backup → Backup & Restore**를 연다. **Database + Files (WordPress Files)** 및 로컬 저장을 선택한다. DB만·파일만 선택한 백업은 두 항목을 모두 복원하지 못한다.
3. **Backup Now**를 누르고 성공 로그와 백업 목록을 확인한다. **Download**에서 같은 세트의 모든 ZIP을 내려받는다. 분할된 경우 파일명을 바꾸거나 ZIP을 풀어 재압축하지 않는다. 파일 수, 크기, SHA-256, 생성 시각, WP/WPvivid 버전, 별도 백업 목록을 함께 기록한다.

## 업로드와 복원

1. 먼저 격리된 WordPress 대상과 **전용 DB**를 준비한다. 메일·결제·웹훅·외부 채점 전송 및 예약 작업을 끈다. 원본 운영 DB를 가리키지 않는지 확인한다. WordPress와 WPvivid가 시작되지 않는 빈 서버에서는 관리 화면 링크로 복구할 수 없다.
2. 대상의 현재 DB·파일을 독립적으로 백업하고 관리자/호스팅 접근 수단을 확보한다. 로그인이 백업 시점 계정으로 바뀔 수 있다. 소스 ZIP 전체의 해시를 대조한다.
3. 대상의 **WPvivid Backup → Backup & Restore → Upload**에서 같은 세트의 파일을 모두 선택해 업로드한다. 완료 후 백업 목록에 없으면 업로드한 백업 검색(Scan)을 실행한다. *업로드만으로 복원되지는 않는다.*
4. 목록에서 시각·이름·범위를 확인하고 **Restore**를 선택한 뒤 공급자 화면에서 최종 확인한다. 이 작업은 대상의 현재 파일과 DB 내용을 덮어쓴다. 실패하면 반복 실행하기 전에 로그와 대상 상태를 보존하고, 필요하면 2단계의 독립 백업으로 되돌린다.
5. 다시 로그인해 글·옵션, 플러그인, 첨부파일 해시, OJ 테이블·파일 표식을 원본과 대조한다. 빠진 OJ DB·저장소는 같은 시점의 별도 백업에서 복구한다. 핵심 제출·조회까지 확인하기 전에는 전체 OJ 서비스가 복구됐다고 판단하지 않는다.

## 검증 기록

2026-11-28, 루프백 전용 WordPress 7.1 / MariaDB 11.4.10 / PHP 8.5.5 / [공식 WPvivid Free 0.9.140 ZIP](https://downloads.wordpress.org/plugin/wpvivid-backuprestore.0.9.140.zip). 새 DB와 합성 데이터만 사용했다. 로그인한 관리자 세션에서 공급자 자체 DB + 파일 백업을 생성하고, 36,532,876바이트 ZIP을 내려받아 원본과 바이트 단위로 대조했다. 서버의 원본 ZIP을 백업 폴더 밖으로 옮긴 뒤 모든 표식을 변경했다. 다운로드 사본을 공급자 업로더로 다시 전송(18청크)하고 업로드본 일치·검색 성공을 확인한 뒤 같은 사이트에 복원했다.

| 표식 | 백업 시 | 복원 직전 | 복원 후 |
| --- | --- | --- | --- |
| WordPress 옵션 | before | after | **before** |
| 같은 접두사의 `trial_oj_fixture` 행 | before | after | **before** |
| 접두사 없는 `oj_fixture` 행 | before | after | **after** (덤프에서 제외) |
| `uploads/oj-provider-marker.txt` | before | after | **before** |
| `wp-config.php`의 테스트 상수 | before | after | **after** (ZIP에는 있었으나 복원되지 않음) |

공급자 완료 응답뿐 아니라 복원 뒤 새 WordPress 프로세스에서 값들을 다시 읽었다. 같은 사이트에서의 실제 왕복 결과이며, 다른 도메인·접두사로 이전, 원격 스토리지, 다중 ZIP 세트, 멀티사이트, Pro, 운영 OJ 데이터의 복원은 이 시험의 대상이 아니다.

## 렌더링 계약

이 계약은 **WPvivid 관리자 화면**에만 적용한다. 운영 문서 진입점은 이 파일의 **전체 복구: 로컬 운영 CLI** 절이다. 배포 문서/렌더러에서 해당 절을 “전체 사이트 복구(운영자)”로 안내할 수 있다. 공급자가 미설치·비활성이라도 CLI에는 영향이 없다. 웹에서 로컬 경로·셸 명령·SQL 파일을 입력받는 기능으로 연결하지 않는다.

`CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\WordPressSiteBackupProvider::status(): array`를 기존 OJ 관리자 접근 검사 **뒤**, 사이트 모드에서만 호출한다. 이 클래스는 경로·작업을 등록하지 않으며 공급자 API나 DB 복원을 호출하지 않는다.

| `state` | 표시할 동작 |
| --- | --- |
| `ready` | `backup_url`과 `restore_url`은 같은 공급자 화면을 연다. 라벨은 “백업 화면 열기”·“업로드 및 복원 화면 열기”로 쓴다. 백업 완료 또는 범위 검증 상태가 아니다. |
| `missing`, `inactive`, `unavailable` | `message` 표시. `setup_url`이 있을 때만 설치 검색/플러그인 관리 링크를 표시한다. 로드 실패·검증 기준보다 오래된 버전도 작업 링크를 주지 않는다. |
| `forbidden`, `unsupported` | 동작 URL 없음. OJ 권한만으로 WP 관리자 권한을 대신하지 않는다. 무료 단일 사이트 외 경로는 이 어댑터에서 열지 않는다. |

모든 응답에 `state`, `message`, `backup_url`, `restore_url`, `setup_url` 키가 있다. 사용 불가능한 URL은 `null`이다. 화면에서 URL은 `esc_url()`, 메시지는 `esc_html()`로 출력한다. 최소 확인 버전은 0.9.140이며 이후 버전의 동작을 보증하지 않는다. 공급자 업데이트 후 복원 표식 시험을 반복한다.

공급자 근거: [무료판 수동 백업](https://docs.wpvivid.com/create-a-manual-backup-free.html), [다운로드·수동 업로드](https://docs.wpvivid.com/get-started-transfer-site.html), [무료판 복원](https://docs.wpvivid.com/restore-site-from-a-backup-free.html), [설정 파일 복원 예외](https://docs.wpvivid.com/wpvivid-backup-pro-wordpress-core-backup.html). 배포 소스의 `admin/class-wpvivid-admin.php`에서 메뉴 권한과 무료 멀티사이트 분기를, `includes/new_backup/class-wpvivid-mysqldump2.php::list_tables()`에서 접두사 필터를 확인했다.
