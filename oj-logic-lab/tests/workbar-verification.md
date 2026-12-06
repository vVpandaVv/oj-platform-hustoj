# 세 실습 작업줄 격리 검증

대상: 논리회로 1.0.10, 운영체제 1.0.0-rc.28, 네트워크 2.0.0-rc.11의 소스. 제품 ZIP을 만들거나 기존 WordPress를 사용하지 않는다.

## 재현

저장소 루트에서 실행한다. 로컬 검사 키트의 WordPress 7.1, PHP 8.3, MariaDB, 정식 코어 2.13.4 ZIP과 체크섬, Node의 Playwright 모듈, Chrome이 필요하다. 번들 모듈을 쓰면 `NODE_PATH`를 Playwright가 있는 `node_modules`로 지정한다.

```powershell
python -B oj-logic-lab/tests/workbar-wp.py
node --test --test-concurrency=2 oj-os-lab/tests/*.test.mjs
node --test oj-logic-lab/tests/*.mjs oj-network-lab/tests/curriculum.mjs oj-network-lab/tests/engine.mjs oj-network-lab/tests/goals.mjs oj-network-lab/tests/topology.mjs
D:/php/php.exe -d extension=pdo_sqlite oj-logic-lab/tests/integration.php
D:/php/php.exe -d extension=pdo_sqlite oj-os-lab/tests/backend.php
D:/php/php.exe -d extension=pdo_sqlite oj-network-lab/tests/backend.php
_release-kit\release.cmd check
```

별도 임시 DB와 WordPress에 실제 애드온과 공식 코어를 설치한 후, 권한이 서로 다른 가상 구독자 세 명으로 접속한다. 사이트 주소는 loopback뿐이다. 워드프레스 세션은 브라우저 프로세스의 표준 입력으로만 전달하며 결과 파일에 기록하지 않는다.

| 역할 | 논리회로 | 운영체제·네트워크 |
|---|---|---|
| 교사 | 학생과 같은 학습 경로. 프로젝트 도구에 수업 자료 저장 표시 | 각 실제 교사 콘솔. 프로젝트 창에 공유 자료 표시 |
| 학생 | 모드 전환·클록·로컬 저장. 교사 도구 없음 | 학습 경로에서 단계 또는 장비 조작·서버 저장. 공유 자료 없음. 교사 콘솔은 403 |
| 무권한 | 학습 경로 403, 작업줄 없음 | 두 학습 경로 403, 작업줄 없음 |

브라우저 결과는 `_notes/tmp/three-lab-workbars/core-2.13.4/results.json`과 같은 폴더의 역할별 캡처에 쓴다. 한 화면마다 작업줄 수, 작업줄에서 본문·조작 대상까지의 거리, 문서와 작업줄의 가로 넘침, 1440·768·390·320px와 768px에서의 CSS 200% 확대를 측정한다. 이는 실제 모바일 기기나 운영 브라우저의 사용자 확대 설정을 측정한 것은 아니다.

기본 저장은 실제 브라우저 저장소(회로)나 WordPress REST(운영체제·네트워크)를 쓴다. 오류 회귀만 해당 탭의 브라우저 쓰기를 거절하거나 프로젝트 쓰기 요청에 합성 503을 반환한다. 서버 사본, 브라우저 초안, 저장 실패 뒤 남은 편집 내용은 서로 다른 조건이다. 과제 제출·평가 UI를 추가하거나 시험하지 않는다.

## 2026-11-29 결과

정식 코어 2.13.4 + 세 애드온 소스, 종료 코드 0. 교사·학생 6개 화면에서 저장본 재진입, 강제 쓰기 실패 후 편집 유지, 미확정 초안 복구가 모두 통과했다. 무권한 학습 경로 3건과 학생의 교사 콘솔 2건은 모두 HTTP 403이었다. 6개 화면 × 5개 조합에서 문서 가로 넘침은 0px였다.

| 제품 | 1440px 작업줄 높이 | 첫 진입: 사이트 헤더 하단 → 본문 / 캔버스·시뮬레이터 (교사, 학생) |
|---|---:|---|
| 논리회로 | 48px | 78 / 153px, 78 / 153px |
| 운영체제 | 50.6px | 113.1 / 173.3px, 80.6 / 140.8px |
| 네트워크 | 48px | 116.5 / 259.1px, 84 / 226.6px |

교사 콘솔의 코어 탐색 경로와 작업면 자체 도구는 이 거리에 포함한다. 48px는 목표로, OS의 내용을 잘라 높이를 맞추지 않았다. 공유 도구는 교사·학생 표시 차이를 검증했다. 공유 설계의 신규 생성·이동과 별도 설치 사이의 파일 교환은 위 결과의 합격 항목이 아니다. 운영 설치·배포 ZIP 자체 및 실제 모바일 OS는 측정하지 않았다.
