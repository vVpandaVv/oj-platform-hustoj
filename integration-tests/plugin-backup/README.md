# 플러그인 선택 백업 통합 시험

외부 사이트나 기존 DB에 연결하지 않는다. `roundtrip.py`는 로컬 WordPress 원본을 새 임시 폴더에 복사하고 루프백 MariaDB와 PHP 서버를 띄운다. 합성 관리자·학생만 사용하며 종료할 때 시험 인스턴스를 정리한다.

```powershell
$env:OJ_MARIADB_BIN = '<MariaDB Windows bin 폴더>'
$env:OJ_WORDPRESS_ROOT = '<테스트용 WordPress 원본>'
$env:OJ_BACKUP_PHP = '<PHP 8.3 이상 php.exe>'
python integration-tests/plugin-backup/roundtrip.py
```

실제 브라우저도 사용하려면 `OJ_BACKUP_BROWSER=1`과 Playwright·Chrome 경로를 설정한다. 1366px와 390px에서 다운로드·파일 선택·미리보기와 확인 전 상태를 검사한다.

| 검증 | 결과를 판단하는 기준 |
| --- | --- |
| 선택 범위 | 개념 실습만 복구했을 때 같은 글 유형을 쓰는 다른 애드온 설계와 대소문자가 다른 식별자의 설계는 변하지 않는다. |
| 학습자료 | 삭제된 자료와 수정된 제목을 복원한다. 원본 URL은 기존 행에서 유지되며 다시 만들어진 행에서는 NULL이다. |
| 복수 플러그인 | 수업 행과 실습 설정을 같은 파일에서 복구한다. 백업 후 추가된 수업·선택 밖의 설정은 보존한다. |
| 접근과 무결성 | 학생은 자신의 유효한 nonce로도 내려받을 수 없다. 파일 변조·미리보기 후 자료 변경은 거절된다. |
| 원자성 | 두 번째 플러그인의 고유값 충돌 시 첫 번째 플러그인의 변경도 남지 않는다. |

전체 애드온의 백업 목록 검증은 코어의 `tests/Contract/backup-addon-inventory.php`가 담당한다. 목록 검사는 각 제품의 과거 모든 버전·데이터를 실제 복구했다는 의미가 아니다. 전체 WordPress 루트와 DB를 복원하는 별도 서버 시험 절차는 코어의 `docs/wordpress-site-backup.md`에 있다.
