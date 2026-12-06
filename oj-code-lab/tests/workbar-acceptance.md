# 코드 실습실 · ML 실습 작업줄 인수 기록

후보: 코드 실습실 1.12.0-rc.9, ML 실습 1.21.4. 제품 ZIP 생성 전 소스 검사이며, 운영 설치나 최종 ZIP 인수 결과가 아니다.

## 실제 로그인·HTTP

플러그인 루트에서 `python -B oj-code-lab/tests/workbar-wp.py`. WordPress 7.1, PHP 8.3, MariaDB 11.4, Chromium을 사용한다. 실행기는 SHA-256을 확인한 코어 2.13.2와 직전 두 제품 ZIP에 후보 소스·자산을 덮은 임시 사이트를 만든다. DB·포트·계정은 실행별로 격리된다. 실제 WP 쿠키·REST를 쓰고 외부 요청은 차단하며 계정 값과 응답 본문은 출력하지 않는다. 통과 6, 실패 0, 종료 코드 0.

| 역할 | 통과한 시나리오 |
| --- | --- |
| 학생 | 코드 자유 노트북에 텍스트 셀 추가 → 저장 PUT 200 → 새로고침 뒤 셀 보존. 제출 버튼 없음. |
| 학생 | ML 교사 과제 관리 접근 거부, 교사 작업 버튼 없음. |
| 학생 | 코드랩 교사 템플릿 관리 접근 거부. |
| 학생 | 현 그룹에 배정된 ML 과제에서 직접 시작 → 실제 작업대 iframe 열림 → 화면 메뉴 Esc·초점 복귀. |
| 교사 | 코드 템플릿 생성 → 평가 기준 단계 전환 → 작업줄 저장 PUT 200. |
| 교사 | ML 과제 작성의 기준 ↔ 활동 설계 단계 전환, 현재 단계 표시, 메뉴 Esc·초점 복귀. |

학생 코드 노트북과 교사 ML 작업줄은 1440/768/390/320 CSS px에서 내부 가로 넘침을 검사했다. 이 두 화면과 학생 ML 작업줄은 데스크톱 1280px에서 문서 CSS 확대 200%도 검사했다. 이는 모바일 실기·보조기기나 브라우저 자체 확대 시험을 대체하지 않는다.

## 별도 증거와 한계

- 코드랩: `scripts/verify.py` 통과(PHP 91파일·JS 38파일). `tests/wordpress-integration.php`는 별도 임시 WP·MariaDB에서 99개 통과. `node oj-code-lab/tests/deployment-review-browser.cjs`는 실제 제품 화면과 모의 REST로 모바일 교사의 배포 뒤로가기·취소·단일 확정 및 검토 설정을 확인했다.
- ML: `scripts/verify.ps1 -Php D:/php/php.exe -ExtensionDirectory D:/php/ext -UpstreamFrontend <로컬 frontend> -RequirePlatform` 통과(PHP 149파일·회귀 96개·Addon API). `tests/browser-integrated-playground-smoke.cjs`는 배포용 실습 앱과 모의 서버로 과제 자료·키보드·모델 비교·보고서·자동 저장 복원·제출 응답 유실 복구 등 15개를 확인했다. 실제 WP 학생 시험은 과제 시작과 작업대 진입까지이며, 실서버 제출·성적 공개 시험으로 집계하지 않았다.
- 별도 ML 구형 독립형 CLI 통합 시나리오(`tests/Integration/wordpress.php`, OJ 런타임 없이 관리자 상태 조회 200을 기대)는 해당 단언을 통과하지 않았다. 로그인 역할 시험이나 Addon API 필수 검증기 결과에 포함하지 않았다. 이 시험을 위해 설정 권한을 완화하지 않았다.
- 루트 `_release-kit/release.cmd check`: OK, 당시 미패키징·안내서 경고 13개. 운영·실사용 학생 자료·최종 ZIP에는 접근하지 않았다.
