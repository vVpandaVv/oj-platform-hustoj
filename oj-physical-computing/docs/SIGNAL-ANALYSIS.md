# 신호·통신 분석 실습

피지컬 컴퓨팅 1.0.0-rc.4의 교육용 분석 모델입니다. DB·REST 채점 계약과 oj-live/1을 사용합니다.

## 진입과 경계

기존 문제 목록 또는 풀이 작업공간의 **실행 결과 → 내 코드 실행 → 신호·통신 분석 실습**에서 엽니다. 작업공간에서는 편집기·실행 세션을 교체하거나 정지하지 않습니다. 분석 닫기는 여는 버튼으로 초점을 돌립니다.

분석은 계산·논리 거래 관측이며 학생 코드 실행·성적이 아닙니다. Arduino UNO R3/R4 펌웨어 전체 실행이나 CPU·명령어·주변장치 전체 에뮬레이션이 아닙니다. 기존 MakeCode/PXT micro:bit 실행을 이 개념 모델로 대체하지 않습니다. 분석만 열면 서버·DB·MakeCode 연결이 필요하지 않습니다. 사이트의 기존 로그인·학생 참여 또는 교사 권한은 그대로 적용됩니다. 조절값은 메모리에만 있고 새로고침하면 초기화됩니다. 프로젝트·수업 배정·제출·기록을 생성하지 않습니다.

## 교재 링크 계약

학생용 기준 URL은 플랫폼의 `addon.oj_physical_computing.learn`입니다. 기본 설치 경로는 `/oj-addons/oj-physical-computing/learn`이며 하위 디렉터리 설치는 실제 플랫폼 URL을 사용합니다.

| 예제 ID | URL 쿼리 |
|---|---|
| `adc-sampling-v1` | `?mbView=signals&mbExample=adc-sampling-v1` |
| `tmp102-v1` | `?mbView=signals&mbExample=tmp102-v1` |
| `pwm-dac-v1` | `?mbView=signals&mbExample=pwm-dac-v1` |

교사용 문제 페이지도 같은 쿼리를 받습니다. `mbView=signals`에 `mbExample`이 없으면 ADC입니다. 미등록 ID 및 `exerciseId`·`assignmentId`·`classId`와 혼합한 링크는 오류로 거부합니다. `mbTemplate`은 사용하지 않습니다. 실습 선택은 쿼리를 replace하고 **실습 바로열기** 링크를 갱신합니다. 링크에는 예제 종류만 있고 조절값·프로젝트·성적은 없습니다. 문제/수업으로 이동하면 분석 쿼리를 제거합니다.

## ADC 계산

- 1초의 정현·삼각·사각 파형, 균일 샘플링 4~128Hz, 기준전압 0.5~5V, 2~12비트를 비교합니다. 최대 129개 샘플입니다.
- 선택한 전압은 계산 조건이며 micro:bit의 허용 핀 전압이 아닙니다. 실제 핀에 5V나 음전압을 인가하라는 안내로 사용하지 않습니다.
- 이상적 변환은 `LSB = Vref / 2^N`, `code = clamp(floor(Vin / LSB), 0, 2^N - 1)`입니다. 복원값은 구간 하단 `code × LSB`입니다. 비포화 구간의 오차는 `(-LSB, 0]`입니다. 범위 밖 입력에는 이 오차 경계를 주장하지 않습니다.
- `Vin < 0`은 하한, `Vin >= Vref`는 상한 포화입니다. 점선은 계산한 샘플·홀드이며 실제 아날로그 출력이 아닙니다.
- 샘플링이 기본 주파수의 2배 이하이면 경고합니다. 경고가 없어도 위상·고조파·비대역제한 신호를 완전 복원한다는 뜻은 아닙니다.
- 작업공간에 아날로그 입력이 있으면 연결 목록의 첫 아날로그 핀으로 선택 샘플을 수동 전달합니다. 값은 `round(code / (2^N - 1) × 1023)`이며 기존 슬라이더 입력 경로를 사용합니다. 재컴파일·실행 초기화는 하지 않습니다. 연속 파형 자동 주입·실제 ADC 기준전압 변경은 지원하지 않습니다.

## TMP102 계산

기준: [TI TMP102 SBOS397I 데이터시트](https://www.ti.com/lit/ds/symlink/tmp102.pdf), 6.3.1·6.3.4·6.5.2 및 표 6-8/6-9.

- 장치 7비트 주소 `0x48~0x4B`와 호스트 주소를 따로 조절합니다. 표시한 W/R 주소 바이트는 7비트 주소에 방향 비트를 붙인 값이며 API 주소와 구별합니다.
- 일반 형식은 상위 12비트의 2의 보수와 하위 4비트 0입니다. 확장은 상위 13비트와 하위 EM 표시 비트 1입니다. 두 형식 모두 1 LSB = 0.0625°C입니다. EM 선택은 온도 데이터 형식만 바꾸며 센서 구성 레지스터 전체를 모사하지 않습니다.
- MSB→LSB, 원시 바이트 직접 수정, 부호 비트·부호 확장 정수·°C/K/°F를 관측합니다. 일반 -25°C는 `E7 00`, 확장 -25°C는 `F3 81`, 확장 150°C는 `4B 01`입니다.
- 온도 입력 한도는 일반 -55~127.9375°C, 확장 -55~150°C입니다. 이는 관측용 한도이지 정확도·센서 동작 범위 보증이 아닙니다.
- 오류는 주소 불일치, 수신 바이트 교환, 부호 무시, 12/13비트 오해석, 수신 부호 비트 반전, 읽기 전용 쓰기입니다. 복구는 호스트 주소·오류 선택·바이트를 현재 센서 온도/형식에 맞추고 다시 읽습니다. 실제 버스의 자동 오류 검출·복구를 보증하지 않습니다.
- 각 관측은 공용 레지스터 엔진에서 포인터 `[0]` 쓰기(repeated=true)와 2바이트 읽기를 수행합니다. 내부 저장 인덱스 0/1은 온도 레지스터 `0x00`의 두 바이트이며 실제 구성 레지스터 `0x01` 구현이 아닙니다. 읽기마다 관측 모델을 새로 준비하고 학생 런타임과 섞지 않습니다.
- 수신 바이트 교환·비트 반전은 버스 거래 후 주입하므로 원래 거래와 수신 해석이 다릅니다. 주소 오류는 미선언 주소 예외이지 전기적 NACK 파형이 아닙니다. ACK 클록·변환 지연·ALERT·온도 센싱은 구현하지 않습니다.

## PWM·DAC

PWM 0~1023, HIGH 전압, 주파수, 비교용 이상 DAC 2~12비트를 조절합니다. 순간 사각파·`duty × HIGH` 시간평균과 같은 비율을 DAC 코드로 반올림한 일정 전압을 비교합니다. 실제 마이크로비트 DAC가 추가되는 기능이 아니며 RC 필터·리플·부하·주파수 응답은 모델링하지 않습니다.

## 구현·검증

공용 원본 `runner/src/i2c-registers.cjs`를 기존 PXT 계측 코드와 브라우저 분석에서 재사용합니다. Docker의 `src` 복사 범위 안에 있으므로 이미지가 외부 플러그인 경로를 참조하지 않습니다. 원본 변경 또는 통합 버전 변경 후 `resources/tools/build-live.mjs`로 브라우저 사본과 격리 호스트를 재생성합니다.

```powershell
node --test oj-physical-computing/resources/tools/frontend.test.cjs oj-physical-computing/resources/tools/signal-lab.test.cjs
node --test oj-physical-computing/runner/tests/signal-lab.integration.test.mjs oj-physical-computing/runner/tests/peripherals.integration.test.mjs oj-physical-computing/runner/tests/live-compile.test.mjs oj-physical-computing/runner/tests/isolation-contract.test.mjs
node oj-physical-computing/resources/tools/build-live.mjs --check
```

공용 레지스터 모델과 분석 도구의 후보별 해시는 [기능 동결 목록](FEATURE-FREEZE.md)에서 확인합니다. 이전 출시 기록은 별도 보관합니다.

부모가 제공한 `browser-signal-check.json`과 JPG 4개는 내부 브라우저의 메모리 전용 로컬 fixture 검증입니다. TMP102 25/-25°C·부호 무시·복구, ADC 8비트·낮은 샘플링 경고·비어 있지 않은 파형, PWM 기본값·콘솔 오류 없음·좁은 화면 컨트롤을 확인했습니다. 요청 viewport는 390×844, 관측 문서 폭은 375px이며 수평 넘침·시각적 겹침이 없었습니다. 직접 Canvas 픽셀 읽기는 도구 DOM 범위에서 지원하지 않아 파형은 스크린샷 시각 검수입니다. 다크 모드는 미검수입니다. 이 근거가 실제 WordPress·운영 서버 검증을 대신하지 않습니다.

UART/SPI 논리파형은 제외했습니다. 전류·발열·전원·배선·기계 안전 및 실제 WordPress/MySQL/Docker 운영·USB 보드 검증을 주장하지 않습니다. 외부 브라우저는 사용하지 않았습니다.
