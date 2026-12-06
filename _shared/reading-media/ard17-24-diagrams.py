"""Source for the book's original explanatory PNGs, not experiment photographs."""
from pathlib import Path
import math
from PIL import Image, ImageDraw, ImageFont

ROOT = Path(__file__).resolve().parent
W, H = 1600, 1000
INK, BLUE, GREEN, RED, GREY = '#202C32', '#1764A0', '#087F68', '#B63348', '#66747A'
PALE, MINT, PINK, GRID = '#E8F2FA', '#E2F4ED', '#FBE9ED', '#CED9DE'
FONT = 'C:/Windows/Fonts/malgun.ttf'
BOLD = 'C:/Windows/Fonts/malgunbd.ttf'
BOUNDS = []


def text(x, y, s, size=30, color=INK, bold=False, anchor=None):
    s = s.replace('−', '-')
    f = ImageFont.truetype(BOLD if bold else FONT, size)
    box = d.textbbox((x, y), s, font=f, anchor=anchor)
    if box[0] < 0 or box[2] > W or box[1] < 0 or box[3] > H:
        BOUNDS.append((name, s, box))
    d.text((x, y), s, fill=color, font=f, anchor=anchor)


def line(points, color=INK, width=4):
    d.line(points, fill=color, width=width)


def arrow(a, b, color=BLUE, width=5):
    line([a, b], color, width)
    ang = math.atan2(b[1]-a[1], b[0]-a[0])
    pts = [b] + [(b[0]-18*math.cos(ang+t), b[1]-18*math.sin(ang+t)) for t in [-.45, .45]]
    d.polygon(pts, fill=color)


def dot(x, y, color=INK, r=6):
    d.ellipse((x-r, y-r, x+r, y+r), fill=color)


def rect(x, y, w, h, fill='white', outline=GRID):
    d.rectangle((x, y, x+w, y+h), fill=fill, outline=outline, width=3)


def begin(key, title, sub):
    global im, d, name
    name = 'ard17-24-' + key
    im = Image.new('RGB', (W, H), 'white')
    d = ImageDraw.Draw(im)
    text(55, 30, title, 44, bold=True)
    text(55, 100, sub, 28, GREY)
    line([(55, 153), (1545, 153)], GRID, 2)


def save(note='교재 자체 제작 · 학습용 도식'):
    line([(55, 922), (1545, 922)], GRID, 2)
    text(55, 943, note, 25, GREY)
    im.save(ROOT / (name + '.png'))


def wave(label, events, y, end, color=BLUE, x0=350, x1=1480, amp=54):
    text(55, y+3, label, 29, color, True)
    pts, prev = [], events[0][1]
    for t, val in events:
        x = x0+(x1-x0)*t/end
        if pts:
            pts.append((x, y+amp*(1-prev)))
        pts.append((x, y+amp*(1-val)))
        prev = val
    pts.append((x1, y+amp*(1-prev)))
    line(pts, color, 5)
    line([(x0, y+amp+20), (x1, y+amp+20)], GRID, 2)


def cells(values, x, y, cw=110, ch=72, fills=None, size=31):
    for i, v in enumerate(values):
        rect(x+i*cw, y, cw, ch, (fills[i] if fills else PALE))
        text(x+(i+.5)*cw, y+ch/2, str(v), size, anchor='mm')


def resistor(x, y, vertical=False, label=''):
    if vertical:
        line([(x, y), (x, y+20)])
        rect(x-12, y+20, 24, 70, 'white', INK)
        line([(x, y+90), (x, y+110)])
        text(x+25, y+36, label, 27)
    else:
        line([(x, y), (x+20, y)])
        rect(x+20, y-12, 90, 24, 'white', INK)
        line([(x+110, y), (x+130, y)])
        if label:
            text(x+12, y-60, label, 28)


def ground(x, y):
    line([(x, y), (x, y+15)])
    for dy, wid in [(15, 22), (25, 14), (35, 6)]:
        line([(x-wid, y+dy), (x+wid, y+dy)])


def axes(x, y, w, h, xlabel, ylabel):
    arrow((x, y), (x+w, y), GREY, 3)
    arrow((x, y), (x, y-h), GREY, 3)
    text(x+w-80, y+22, xlabel, 27)
    text(x-5, y-h-45, ylabel, 27)


def chapter17():
    begin('17-01', 'SPI: 클록의 주인과 데이터 방향', 'UNO R3 하드웨어 SPI · 상대 단자의 이름은 주변장치 기준')
    rect(80, 225, 380, 470, PALE)
    rect(1120, 225, 380, 470, MINT)
    text(125, 250, 'UNO R3 / 제어기', 34, bold=True)
    text(1160, 250, '주변장치', 34, bold=True)
    for y, left, right, reverse, color in [(360, 'D11 MOSI', 'SDI / DIN', False, BLUE), (455, 'D12 MISO', 'SDO / DOUT', True, GREEN), (550, 'D13 SCK', 'SCK 입력', False, INK), (645, 'D10 SS/CS', 'CS (LOW 선택)', False, RED)]:
        text(115, y-28, left, 30)
        text(1160, y-28, right, 30)
        arrow((1120 if reverse else 460, y), (460 if reverse else 1120, y), color)
    text(635, 295, '전압 호환성 확인', 31, RED, True)
    text(590, 720, '공통 GND: 신호의 전압 기준', 30)
    line([(200, 695), (200, 790), (1380, 790), (1380, 695)], GREY)
    text(100, 835, '5V R3 ↔ 3.3V 전용 센서: 방향별 레벨 변환 없이 직결하지 않음', 31, RED)
    save()

    begin('17-02', 'SPI 네 모드: 읽는 에지와 바꾸는 에지', '● 샘플링   × 데이터 변경 가능 에지 · 논리 파형, 시간 간격은 설명용')
    for mode, cpol, cpha in [(0, 0, 0), (1, 0, 1), (2, 1, 0), (3, 1, 1)]:
        y = 210+mode*160
        text(55, y-18, f'MODE{mode}', 33, bold=True)
        text(55, y+37, f'CPOL={cpol}  CPHA={cpha}', 26)
        x0, step = 540, 110
        events = [(0, cpol)]
        for e in range(8):
            events.append((1+e, 1-cpol if e % 2 == 0 else cpol))
        wave('', events, y, 9, x0=430, x1=1420, amp=40)
        for e in range(8):
            x = x0+e*step
            val = 1-cpol if e % 2 == 0 else cpol
            sy = y+40*(1-val)
            sample = e % 2 == cpha
            if sample:
                dot(x, sy, RED, 9)
            else:
                text(x, sy, '×', 36, GREEN, True, 'mm')
        text(430, y+75, '먼저 온 에지에서 읽음' if not cpha else '두 번째 에지에서 읽음', 28, RED)
    text(80, 875, 'CPHA=0: 첫 비트를 첫 에지 전에 준비 · 실제 setup/hold는 장치 정격으로 확인', 28)
    save()

    begin('17-03', '가상 센서 S: 비트 순서와 바이트 순서', '본문의 가상 명령 규약 · MSB first는 한 바이트 안의 전송 순서')
    text(55, 230, 'MOSI', 33, BLUE, True)
    cells(['B0', '02', '00', '00', '00'], 350, 220, 215)
    text(55, 350, 'MISO', 33, GREEN, True)
    cells(['A5', '5A', '00', 'FF', '9C'], 350, 340, 215, fills=[PALE]*3+[MINT]*2)
    text(385, 435, '선행 3바이트는 결과에서 제외', 29, GREY)
    text(1005, 435, '상위 → 하위', 29, GREEN)
    wave('CS', [(0, 0)], 510, 5, RED, x0=350, x1=1425)
    line([(260, 510), (350, 510), (350, 564)], RED, 5)
    line([(1425, 564), (1425, 510), (1500, 510)], RED, 5)
    text(410, 600, '40클록 = 40µs (1MHz) · CS 전후 대기 포함 최소 43µs', 29)
    cells(list('11111111'), 360, 685, 70, 65)
    text(55, 690, '첫 결과 FF', 30)
    arrow((365, 780), (915, 780), BLUE)
    text(1010, 700, 'FF 9C = 65436', 31, bold=True)
    text(1010, 760, '65436 − 65536 = −100', 28)
    text(1010, 820, '−100 × 0.01 = −1°C', 29, GREEN)
    text(360, 820, 'bit7 → bit0 / 다음 바이트는 9C', 28)
    save('자체 설명도 · CS는 거래 전체에서 LOW · 전후 대기는 비비례 간격으로 표시')

    begin('17-04', 'SPI 버스 인계: 모두 비선택인 구간', '본문 제공 시각(µs) · A: MODE0, 1MHz / B: MODE3, 0.5MHz')
    wave('CS_A / D8', [(0, 1), (2, 0), (28, 1)], 240, 112, BLUE)
    wave('CS_B / D9', [(0, 1), (40, 0), (108, 1)], 390, 112, GREEN)
    wave('SCK 휴지 수준', [(0, 0), (30, 1)], 540, 112, INK)
    for a, b, label, col in [(3, 27, 'A 클록 24개', BLUE), (42, 106, 'B 클록 32개', GREEN)]:
        xa, xb = 350+1130*a/112, 350+1130*b/112
        rect(xa, 680, xb-xa, 65, PALE if col == BLUE else MINT)
        text((xa+xb)/2, 713, label, 27, col, anchor='mm')
    for t in [0, 28, 30, 40, 108]:
        x = 350+1130*t/112
        text(x, 825 if t == 30 else 785, str(t), 26, anchor='mm')
    text(90, 850, '28→40µs: 두 CS는 HIGH · 30µs에 모드 변경 → B 선택 뒤 전송', 29)
    save()


def chapter18():
    begin('18-01', '단일선: LOW 구동과 상승 지연', '오픈 드레인 개념 회로 · HIGH는 풀업 저항, LOW는 어느 한 장치의 스위치')
    text(140, 200, 'VDD = 5V', 30)
    line([(250, 245), (250, 270)])
    resistor(250, 270, True, '4.7kΩ')
    line([(250, 380), (250, 440), (690, 440)], BLUE)
    dot(250, 440, BLUE)
    text(500, 390, '공유 DATA', 30, BLUE)
    for x, lab in [(250, '제어기'), (590, '센서')]:
        line([(x, 440), (x, 515)])
        dot(x, 515)
        line([(x, 565), (x-28, 522)], GREEN)
        line([(x, 565), (x, 615)])
        ground(x, 615)
        text(x-75, 680, lab, 30)
    text(105, 775, '닫힘: LOW / 열림: 선을 놓음', 30)
    text(105, 830, 'LOW 전류 ≈ 5 / 4700 = 1.06mA', 28)
    axes(850, 710, 620, 400, '', 'V / VDD')
    text(1300, 870, '시간(µs)', 27)
    for c, color in [(1, BLUE), (10, RED)]:
        pts = [(850+600*t/70, 710-380*(1-math.exp(-t/(4.7*c)))) for t in range(71)]
        line(pts, color, 5)
    line([(850, 444), (1450, 444)], GREY, 2)
    for t in [0, 15, 70]:
        text(850+600*t/70, 735, str(t), 24, anchor='mm')
    text(1000, 395, '가정 임계값 70%', 28)
    text(890, 760, '1nF: 5.66µs / 10nF: 56.6µs', 28)
    text(890, 820, '임계값은 MCU마다 별도 확인', 28, RED)
    save()

    begin('18-02', 'DHT22: 펄스 폭에서 프레임으로', 'AM2302 자체 단일선 규약 · 본문 가상 프레임')
    wave('응답', [(0, 1), (10, 0), (90, 1), (170, 0)], 235, 190, BLUE)
    text(400, 335, '센서 응답 LOW 약 80µs / HIGH 약 80µs', 30)
    wave('비트 0', [(0, 0), (50, 1), (77, 0)], 420, 130, BLUE, x0=380, x1=1450)
    wave('비트 1', [(0, 0), (50, 1), (120, 0)], 550, 130, GREEN, x0=380, x1=1450)
    text(420, 650, '공통 LOW 50µs', 29)
    text(1000, 650, 'HIGH: 26~28 / 70µs', 29)
    cells(['02', '2B', '80', '7B', '28'], 300, 740, 210)
    text(300, 840, '55.5% RH', 31, BLUE)
    text(755, 840, '−12.3°C', 31, GREEN)
    text(1140, 840, '합 mod 256', 28)
    save('자체 설명도 · 응답과 비트 구간은 서로 다른 확대율 · 시작 LOW ≥1ms는 생략')

    begin('18-03', 'DS18B20: 선을 LOW로 유지하는 주체', '외부 전원 방식 · 본문 제공 reset/presence 시각 · 논리 파형')
    wave('호스트 구동', [(0, 0), (480, 1)], 240, 1000, BLUE)
    wave('센서 구동', [(0, 1), (510, 0), (630, 1)], 390, 1000, GREEN)
    wave('실제 DATA', [(0, 0), (480, 1), (510, 0), (630, 1)], 540, 1000, INK)
    for t in [0, 480, 630, 1000]:
        text(350+1130*t/1000, 655, str(t), 26, anchor='mm')
    text(55, 700, '각 구동 행의 HIGH = 강한 HIGH 출력이 아니라 선을 놓은 상태', 29, RED)
    cells(['91', '01', '4B', '46', '7F', 'FF', '0C', '10', '70'], 300, 765, 120, 65)
    text(55, 775, 'scratchpad', 28)
    text(300, 850, '하위 91 → 상위 01: 0x0191 / 16 = 25.0625°C', 29)
    text(1160, 850, 'CRC8 = 70', 27, GREEN)
    save('자체 설명도 · 외부 전원 방식 · 시간 단위 µs · 바이트 안에서는 LSB부터 전송')

    begin('18-04', '초음파 거리: 시작 지연이 아닌 ECHO 폭', 'HC-SR04 · 본문 제공 시각 · 음속 340m/s를 가정한 계산')
    d.ellipse((100, 240, 220, 360), outline=BLUE, width=5)
    text(80, 390, '모듈', 30)
    rect(1380, 225, 30, 210, MINT, GREEN)
    text(1340, 460, '반사면', 30)
    arrow((250, 270), (1350, 270), BLUE)
    arrow((1350, 365), (250, 365), GREEN)
    text(580, 205, '왕복 거리 = 2d', 33, bold=True)
    wave('TRIG', [(0, 0), (1, 1), (11, 0)], 535, 1600, BLUE)
    text(390, 490, '10µs (이 축에서 매우 짧음)', 27, BLUE)
    wave('ECHO', [(0, 0), (500, 1), (1500, 0)], 685, 1600, GREEN)
    xa, xb = 350+1130*500/1600, 350+1130*1500/1600
    arrow((xa, 805), (xb, 805), GREEN)
    text(720, 840, '1000µs × 340m/s ÷ 2 = 0.17m = 17cm', 31, anchor='mm')
    save('본문 가상 시간선 · 측정 간격 >60ms · timeout 0은 거리 결측 상태')


def chapter19():
    begin('19-01', 'RS-485: 트랜시버와 양 끝 종단', 'P/N은 이 그림의 임시 이름 · 제조사별 A/B 극성을 이름만으로 단정하지 않음')
    for x, lab in [(250, '노드 1'), (800, '노드 2'), (1350, '노드 3')]:
        rect(x-120, 205, 240, 100, PALE)
        text(x, 255, lab+' UART', 27, anchor='mm')
        rect(x-120, 370, 240, 110, MINT)
        text(x, 425, 'RS-485 송수신기', 25, anchor='mm')
        arrow((x-35, 305), (x-35, 370), BLUE)
        arrow((x+35, 370), (x+35, 305), GREEN)
        line([(x-25, 480), (x-25, 570)], BLUE)
        line([(x+25, 480), (x+25, 670)], GREEN)
        dot(x-25, 570, BLUE)
        dot(x+25, 670, GREEN)
    line([(130, 570), (1480, 570)], BLUE, 6)
    line([(130, 670), (1480, 670)], GREEN, 6)
    for x in [140, 1470]:
        rect(x-10, 592, 20, 54, 'white', INK)
        line([(x, 570), (x, 592)])
        line([(x, 646), (x, 670)])
        text(x, 710, '120Ω', 28, anchor='mm')
    text(370, 715, '하나의 간선 · 중간 노드의 가지는 짧게', 30)
    text(85, 800, 'Vdiff = P − N: (3,1)V → 2V / (4,2)V → 같은 2V', 31)
    text(85, 855, '공통 모드는 2V→3V로 변화 · 차동도 허용 범위와 기준 전위가 필요', 29)
    save('자체 개념 회로 · UART 핀을 차동 쌍에 직결하지 않음 · DE/수신 제어·보호 회로는 별도 설계')

    begin('19-02', 'Modbus RTU: 레지스터와 CRC의 바이트 방향', '본문 요청 프레임 · 9600bit/s, 8E1: 한 문자 = 11bit')
    cells(['01', '03', '00', '00', '00', '02', 'C4', '0B'], 250, 240, 145, 90, [PALE]*6+[MINT]*2)
    text(250, 370, '주소  기능', 28)
    text(540, 370, '시작 주소', 28)
    text(830, 370, '레지스터 수', 28)
    text(1130, 370, 'CRC 하위→상위', 28, GREEN)
    text(250, 470, '00 02 = 2 (상위 바이트 먼저)', 34, BLUE)
    text(250, 535, 'CRC 계산값 0x0BC4 → 전송 C4 0B', 34, GREEN)
    for x, width, color, label in [(260, 145, BLUE, '문자'), (405, 510, GREY, '무전송 ≥3.5문자'), (915, 145, GREEN, '다음 문자')]:
        rect(x, 680, width, 85, PALE if color != GREEN else MINT)
        text(x+width/2, 723, label, 27, color, anchor='mm')
    text(260, 815, '11 / 9600 = 1.145833ms', 30)
    text(815, 815, '3.5 × 1.145833 = 4.010417ms', 29)
    save('자체 설명도 · 본문 계산 프레임 · CRC의 역할은 전송 오류 검출')

    begin('19-03', 'CAN: 0을 보낸 노드가 버스를 유지하는 중재', '같은 형식의 11비트 데이터 프레임 · dominant 0 / recessive 1')
    a, b = '00100100000', '00100101000'
    x, cw = 350, 100
    cells(list(range(10, -1, -1)), x, 200, cw, 60, ['white']*11, 27)
    for y, lab, seq in [(320, 'A: ID 0x120', a), (445, 'B: ID 0x128', b), (570, '버스', a)]:
        text(55, y+20, lab, 29, bold=True)
        vals = list(seq) if lab != 'B: ID 0x128' else list(seq[:8])+['—']*3
        fills = [PALE]*11
        fills[7] = PINK if lab.startswith('B') else MINT
        cells(vals, x, y, cw, 75, fills)
    line([(1100, 285), (1100, 700)], RED, 3)
    text(720, 735, 'bit3: A는 0, B는 1 → 버스는 0', 33, RED)
    text(140, 825, 'B는 보낸 1과 읽은 0의 불일치를 감지하고 양보 · A 프레임은 계속됨', 30)
    save('자체 비트 설명도 · CAN 컨트롤러+차동 트랜시버 사용 · GPIO 출력끼리 직결 금지')

    begin('19-04', 'CAN 회복과 응용 출력 재허가는 별개', 'MCP2515 오류 카운터 경계 · 하단은 응용 정책의 가상 시간선')
    axes(170, 420, 1280, 200, 'TEC', '상태 영역')
    for x, w, fill, label in [(180, 470, MINT, '오류 능동'), (650, 470, PALE, '오류 수동'), (1120, 300, PINK, 'bus-off')]:
        rect(x, 275, w, 100, fill)
        text(x+w/2, 325, label, 33, anchor='mm')
    text(570, 460, 'TEC 또는 REC ≥128', 28)
    text(1090, 460, 'TEC >255', 28, RED)
    text(130, 565, '버스 회복 조건: 11개 recessive 비트의 열을 128회 관측', 32)
    wave('통신 가능', [(0, 1), (2, 0), (6, 1)], 680, 10, BLUE)
    wave('응용 출력 허가', [(0, 1), (2, 0), (9, 1)], 800, 10, GREEN)
    text(780, 625, '회복 후에도 안전 검증·재무장 전에는 출력 금지', 28, RED)
    save('자체 설명도 · 시간축은 설명용 순서 · 오류 종류별 카운터 증감 규칙 적용')


def chapter20():
    begin('20-01', '16비트 공유값: 두 바이트 사이의 인터럽트', '본문의 가능한 실행 순서 예 · 바이트 접근 사이에 ISR이 실행되는 경우')
    for y, lab, col in [(270, 'main', BLUE), (470, 'ISR', GREEN)]:
        text(70, y-20, lab, 34, col, True)
        arrow((250, y), (1490, y), col)
    text(260, 195, 'LOW 읽기: FF', 31, BLUE)
    text(750, 520, '00FF → 0100', 34, GREEN)
    text(1120, 195, 'HIGH 읽기: 01', 31, BLUE)
    arrow((620, 270), (750, 470), RED)
    arrow((1020, 470), (1150, 270), RED)
    cells(['읽은 HIGH 01', '읽은 LOW FF'], 455, 635, 350, 85, [MINT, PALE], 30)
    text(480, 755, '조립 결과 01FF = 511 (실제 카운터 255나 256이 아님)', 31, RED)
    text(110, 850, '원자 구간에서 두 바이트 복사 → 이전 인터럽트 상태 복원 → 구간 밖에서 출력', 29)
    save('자체 실행 시간선 · volatile은 접근 생략을 막을 뿐 다중 바이트 접근을 원자적으로 만들지 않음')

    begin('20-02', '순환 큐: 네 칸 중 한 칸을 비우는 규칙', '본문 N=4 · full: (head+1)%4 == tail · 유효 저장량 3개')
    stages = [(['10', '11', '12', '빈칸'], 3, 0, '13 거절 / drop=1'), (['빈칸', '11', '12', '빈칸'], 3, 1, '10 꺼냄'), (['빈칸', '11', '12', '14'], 0, 1, '14를 칸3에 쓴 뒤 head=0')]
    for k, (vals, head, tail, label) in enumerate(stages):
        y = 230+k*215
        text(65, y+15, str(k+1), 42, bold=True)
        cells(vals, 250, y, 190, 78, [MINT if v != '빈칸' else 'white' for v in vals])
        for i in range(4):
            text(345+i*190, y-35, str(i), 26, GREY, anchor='mm')
        text(1080, y+5, f'head={head}, tail={tail}', 29, BLUE)
        text(250, y+105, label, 29, GREEN)
    text(90, 875, '100개/s 입력 − 60개/s 처리 = 40개/s 누적 → 큐 확장은 과부하를 지연할 뿐', 29, RED)
    save('자체 상태도 · 빈칸은 논리적 비사용 범위 · 자료 기록 뒤 head 공개')

    begin('20-03', '타이머 넘침: 절대값 대신 모듈러 차이', '32비트 unsigned millis() 모형 · 본문 시작값 0xFFFFFFF0')
    arrow((160, 350), (1470, 350), INK)
    ticks = [(200, 'FFFFFFF0', '시작'), (400, 'FFFFFFF5', '+5ms'), (750, '00000000', '+16ms'), (1250, '00000020', '+48ms')]
    for x, val, lab in ticks:
        line([(x, 330), (x, 370)], BLUE)
        text(x, 255, val, 30, BLUE, anchor='mm')
        text(x, 420, lab, 29, anchor='mm')
    d.arc((600, 185, 900, 480), 195, 345, fill=RED, width=5)
    text(650, 510, '2³²−1 → 0', 32, RED)
    text(170, 615, 'uint32_t(0x20 − 0xFFFFFFF0) = 0x30 = 48ms', 36, GREEN, True)
    text(170, 710, '시작 + 40ms = 0x18: 넘치기 전 now ≥ deadline 비교는 잘못됨', 30, RED)
    text(170, 805, '16ms (0까지) + 32ms = 48ms ≥ 40ms → 시간 초과', 32)
    save('자체 비비례 수직선 · 본문의 관측 간격/반주기 제한 안에서 적용')

    begin('20-04', 'watchdog: 리셋 뒤에도 자동 출력 금지', '본문의 가상 안전 정책 · 입력 회복, 리셋 판정, 재무장 시각의 비교')
    wave('센서/통신 건강', [(0, 1), (250, 0), (350, 1)], 250, 500, BLUE)
    wave('안전 래치', [(0, 1), (250, 0), (450, 1)], 400, 500, RED)
    wave('출력 허가', [(0, 1), (250, 0), (450, 1)], 550, 500, GREEN)
    for t in [100, 250, 350, 400, 450]:
        text(350+1130*t/500, 680, str(t), 26, anchor='mm')
    text(400, 745, '100: 마지막 feed → 400: 300ms 경과, 리셋 모형', 30)
    text(400, 805, '350: 건강 회복만으로 미허가 / 450: 확인 후 재무장', 30)
    text(100, 865, '리셋·부트로더·setup 전 구간: 외부 하드웨어 기본 비활성으로 안전 출력 유지', 28, RED)
    save('자체 논리 파형 · 시간 단위 ms · 소프트웨어 초기화만으로 부팅 전 핀 상태를 보장하지 않음')


def chapter21():
    begin('21-01', 'TMP102: 전원 정격과 I2C 전압 영역', 'UNO R3의 5V 논리와 TMP102의 3.3V 전원을 분리한 기능 연결도')
    rect(70, 240, 350, 470, PALE)
    rect(620, 290, 330, 365, 'white')
    rect(1160, 240, 355, 470, MINT)
    text(115, 260, 'UNO R3', 35, bold=True)
    text(1210, 260, 'TMP102', 35, bold=True)
    text(670, 315, '양방향 I2C', 31, bold=True)
    text(670, 370, '레벨 변환기', 31, bold=True)
    for y, left, right in [(465, 'A4 SDA', 'SDA'), (565, 'A5 SCL', 'SCL')]:
        text(110, y-30, left, 30)
        text(1210, y-30, right, 30)
        line([(420, y), (620, y)], BLUE)
        line([(950, y), (1160, y)], GREEN)
    text(460, 210, '5V 쪽 풀업', 28, BLUE)
    text(935, 210, '3.3V 쪽 풀업', 28, GREEN)
    resistor(520, 305, True)
    line([(520, 285), (520, 305)])
    line([(520, 415), (520, 465)], BLUE)
    dot(520, 465, BLUE)
    resistor(1050, 305, True)
    line([(1050, 285), (1050, 305)])
    line([(1050, 415), (1050, 465)], GREEN)
    dot(1050, 465, GREEN)
    text(620, 700, 'SCL에도 각 영역의 풀업 필요', 28)
    text(1205, 630, 'V+ = 3.3V', 30, GREEN)
    text(1205, 680, 'ADD0 = GND', 27)
    line([(230, 710), (230, 785), (1330, 785), (1330, 710)], GREY)
    text(560, 810, '공통 GND · 변환기 전원/디커플링은 제품 회로로 확인', 28)
    text(100, 865, 'TMP102 권장 전원 1.4~3.6V · 절대 최대 정격을 동작 목표로 사용하지 않음', 28, RED)
    save('자체 기능 연결도 · 상세 풀업/바이패스/변환기 회로와 모듈 핀 배열은 제품별 확인')

    begin('21-02', '변환 완료와 폴링이 만나는 시각', '본문 가상 응답: 2ms마다 확인 · 20ms에는 시간 초과 판정이 우선')
    for y, ready, label, color in [(300, 12, '사례 A: 12ms 준비', BLUE), (590, 19, '사례 B: 19ms 준비', RED)]:
        text(70, y-90, label, 32, color, True)
        wave('', [(0, 0), (ready, 1)], y, 20, color, x0=350, x1=1450)
        for t in range(0, 21, 2):
            x = 350+1100*t/20
            dot(x, y+115, GREY, 7)
            text(x, y+157, str(t), 25, anchor='mm')
        x = 350+1100*ready/20
        line([(x, y-40), (x, y+75)], color, 3)
    text(80, 865, 'A는 12ms에 채택 / B는 다음 관측이 20ms이므로 채택 전에 시간 초과', 30)
    save('본문 가상 시간선 · 준비 시각과 관측 시각의 차이')

    begin('21-03', 'I2C 두 바이트를 부호 있는 온도로 해석', 'TMP102 기본 12비트 모드 · API 주소 0x48 ≠ 선 위의 주소 바이트 0x90/0x91')
    cells(['S', '90', 'A', '00', 'A', 'Sr', '91', 'A', 'E7', 'A', '00', 'N', 'P'], 80, 230, 110, 75, size=28)
    text(200, 345, '쓰기 + 포인터 00', 28, BLUE)
    text(840, 345, '읽기: MSB 먼저', 28, GREEN)
    text(1040, 410, '마지막 NACK는 정상 종료', 29, RED)
    cells(list('111001110000'), 120, 530, 90, 75, [MINT]*12, 31)
    cells(['0']*4, 1200, 530, 75, 75, [PALE]*4, 31)
    text(120, 645, '0xE700 >> 4 = 0xE70 = 3696', 33)
    text(120, 720, '12비트 부호 확장: 3696 − 4096 = −400', 33, GREEN)
    text(120, 800, '−400 × 0.0625°C = −25°C', 36, GREEN, True)
    save('자체 비트 설명도 · A=ACK, N=NACK, Sr=반복 시작 · 온도는 상위 12비트')

    begin('21-04', '오류 주입: 형식 검사와 물리 범위 검사', '본문 드라이버의 교육용 채택 범위: −40~125°C (−640~2000 count)')
    axes(220, 490, 1240, 180, 'count', '범위')
    rect(360, 365, 770, 100, MINT)
    text(740, 415, '형식이 맞는 값만 범위 검사', 32, GREEN, anchor='mm')
    for x, val, temp, col in [(310, '−641', '범위 밖', RED), (380, '−640', '−40°C', BLUE), (720, '0', '0°C', BLUE), (1100, '2000', '125°C', BLUE), (1200, '2001', '범위 밖', RED)]:
        dot(x, 490, col, 9)
        text(x, 545, val, 27, col, anchor='mm')
        text(x, 610 if val in ['−641', '2001'] else 660, temp, 27, col, anchor='mm')
    text(100, 230, '길이 1바이트 → 해석 금지 / EM=1(확장 모드) → 이 드라이버는 거부', 30, RED)
    text(160, 785, '0xE700 → −25°C 채택 / 0x7F00 → 127°C 형식 정상이어도 범위 밖', 30)
    text(160, 850, '경계 양옆을 따로 시험: 정상값 하나의 성공으로 오류 처리를 입증할 수 없음', 29)
    save('자체 비비례 수직선 · 센서 정격과 응용 채택 범위는 별도 계약')


def chapter22():
    begin('22-01', 'EEPROM: 바이트별 쓰기 수명과 기록 간격', '본문 계산 모형: 한 셀 100,000회 · 기록 간격으로 환산한 누적 시간')
    cells(['0', '1', '2', '3', '…', '1023'], 160, 250, 205, 80, [PINK]+[PALE]*5)
    text(160, 385, '매번 같은 주소에 저장 → 같은 셀에 쓰기 집중', 32, RED)
    for y, seconds, days, col in [(520, '1초마다', '약 27.8시간', RED), (680, '60초마다', '약 69.4일', GREEN)]:
        text(150, y, seconds, 34, col, True)
        arrow((450, y+25), (1040, y+25), col)
        text(1100, y, days, 32, col)
    text(150, 820, 'update: 같으면 쓰기 생략 / put: 여러 바이트의 저장 전체가 원자적이지는 않음', 30)
    save('자체 메모리 설명도 · UNO R3 EEPROM 1024바이트, 유효 주소 0~1023 · 전원 조건도 수명에 영향')

    begin('22-02', '두 슬롯 기록: commit을 마지막에', '본문 가상 12바이트 레코드 · 이전 유효 슬롯을 그대로 둔 채 반대 슬롯 갱신')
    for k, (label, old, new, newcol, choice) in enumerate([
        ('① 새 슬롯 무효화', 'seq7 / commit5A', 'seq8 / commit00', PINK, 'seq7'),
        ('② 본문·검사값 기록', 'seq7 / commit5A', 'seq8 / commit00', PINK, 'seq7'),
        ('③ 확인 뒤 commit 기록', 'seq7 / commit5A', 'seq8 / commit5A', MINT, 'seq8')]):
        y = 230+k*205
        text(60, y-30, label, 30, bold=True)
        cells([old, new], 480, y, 385, 80, [MINT, newcol], 28)
        text(1310, y+22, '선택 '+choice, 27, GREEN)
        text(480, y+105, '이 시점 전원 중단 → 유효성 검사 후 선택', 28, GREY)
    text(90, 865, '버전·길이·검사값·commit 확인이 먼저 / 무효 레코드의 seq만 비교하지 않음', 30, RED)
    save('자체 전원 장애 모형 · 실제 저전압 쓰기 내구성은 전원 조건/부품별 검증 필요')

    begin('22-03', 'SD: write 반환과 비휘발 기록 사이', '응용 버퍼·파일시스템·카드 내부 기록의 완료 경계')
    for x, label, fill in [(90, '응용 자료', PALE), (610, '파일/섹터 버퍼', MINT), (1130, '카드 내부', PINK)]:
        text(x, 220, label, 33, bold=True)
        for r in range(4):
            cells(['']*5, x, 300+r*60, 65, 60, [fill]*5)
    arrow((440, 420), (580, 420), BLUE)
    arrow((960, 420), (1100, 420), GREEN)
    text(100, 600, 'write가 수락한 길이', 29, BLUE)
    text(620, 600, 'flush / close', 29, GREEN)
    text(1130, 600, '내부 관리·기록', 29, RED)
    arrow((120, 720), (1480, 720), INK)
    for x, lab in [(200, 'write 반환'), (650, 'close 반환'), (1120, '다시 열어 읽기')]:
        dot(x, 720, BLUE, 8)
        text(x, 785, lab, 29, anchor='mm')
    text(140, 865, '읽어 맞았다는 증거 ≠ 그 직후 전원 중단에도 남는다는 보증', 32, RED)
    save('자체 저장 계층 그림 · 격자는 바이트/섹터의 상징 · SD 회로의 5V 호환도 별도 확인')

    begin('22-04', '기록에서 빈칸은 0이 아니다', '본문 제공 CSV: boot7, seq1~3 · 측정 실패의 상태와 시각을 함께 보존')
    cells(['boot', 'seq', 't(ms)', 'raw', 'status'], 150, 230, 250, 70, ['white']*5)
    for i, row in enumerate([['7', '1', '1000', '512', 'ok'], ['7', '2', '2000', '빈칸', 'timeout'], ['7', '3', '3000', '빈칸', 'stale']]):
        cells(row, 150, 330+i*105, 250, 75, [PALE]*3+[MINT if i == 0 else PINK, PALE], 29)
    axes(220, 790, 1220, 100, 't(ms)', '값')
    dot(450, 690, GREEN, 10)
    text(430, 635, '512', 29, GREEN)
    for x in [850, 1250]:
        text(x, 700, '×', 48, RED, True, 'mm')
    for x, t in [(450, '1000'), (850, '2000'), (1250, '3000')]:
        text(x, 840, t, 29, anchor='mm')
    save('본문 가상 자료 시각화 · ×는 결측 상태 · 측정·수신·저장·표시 시각을 각각 구별')


def chapter23():
    begin('23-01', '전압 측정의 두 접점과 파형의 시간 정보', '저전압 LED 신호의 개념 회로 · 전압계는 병렬 · 전류 단자를 전원 양단에 대지 않음')
    text(100, 240, 'R3 D8', 31, BLUE, True)
    line([(260, 265), (400, 265)], BLUE)
    resistor(400, 265, label='1kΩ')
    line([(530, 265), (700, 265)])
    d.polygon([(700, 240), (700, 290), (745, 265)], outline=INK, width=4)
    line([(750, 238), (750, 292)])
    line([(750, 265), (850, 265), (850, 475), (260, 475)])
    text(100, 450, 'R3 GND', 30)
    dot(340, 265, BLUE)
    dot(340, 475)
    line([(340, 265), (340, 330)], RED)
    d.ellipse((290, 330, 390, 420), outline=INK, width=4)
    text(340, 375, 'V', 36, anchor='mm')
    line([(340, 420), (340, 475)])
    text(500, 370, '프로브 팁 → D8', 29, RED)
    text(500, 425, '기준/접지 → GND만', 29)
    wave('논리 파형', [(0, 1), (100, 0)], 610, 400, BLUE)
    line([(350, 650.5), (1480, 650.5)], RED, 2)
    text(500, 730, 'HIGH 100ms / 주기 400ms = 25%', 32)
    text(500, 805, '이상 평균 1.25V ≠ 계속 1.25V인 신호', 32, RED)
    save('자체 저전압 회로 · 접지형 오실로스코프의 접지 클립을 임의 신호에 연결하거나 보호접지를 제거하지 않음')

    begin('23-02', '부하 전류 증가와 전원 경로의 전압 강하', '본문 가상 등가 모형: 공급 5V, 왕복 경로 저항 합계 1Ω')
    text(100, 240, '5V 공급', 32, BLUE, True)
    line([(280, 265), (440, 265)])
    resistor(440, 265, label='왕복 합계 1Ω')
    line([(570, 265), (1060, 265)])
    rect(1060, 225, 280, 170, MINT)
    text(1200, 310, '부하 / 보드', 31, anchor='mm')
    line([(1200, 395), (1200, 455), (280, 455)])
    arrow((720, 290), (1000, 290), BLUE)
    text(730, 330, '전류 I', 29, BLUE)
    text(100, 555, 'I = 0.2A', 32, BLUE)
    text(600, 555, 'V = 5 − 0.2×1 = 4.8V', 33)
    text(100, 650, 'I = 0.5A', 32, RED)
    text(600, 650, 'V = 5 − 0.5×1 = 4.5V', 33, RED)
    text(100, 770, '경로 손실 I²R: 0.04W → 0.25W', 34)
    text(100, 850, '부하 전류·보드 접점 전압·리셋 시각을 함께 관측해야 실제 원인을 좁힐 수 있음', 29)
    save('자체 등가 회로 · 전류/전압은 계산값 · 공급기·배선·접점의 실제 저항/과도 응답은 별도 계측')

    begin('23-03', '동일한 비트가 다른 온도로 바뀌는 지점', '본문 제공 원시값 0xE700 · 전송이 맞아도 부호 해석이 틀릴 수 있음')
    cells(['E7', '00'], 520, 225, 260, 95, [MINT, MINT], 40)
    text(450, 365, '12비트 필드: 0xE70 = 3696', 34, bold=True)
    arrow((670, 445), (400, 570), RED)
    arrow((930, 445), (1190, 570), GREEN)
    text(130, 600, '부호 없이 그대로 계산', 32, RED, True)
    text(130, 670, '3696 × 0.0625 = 231°C', 31, RED)
    text(880, 600, '최상위 부호 비트 = 1', 32, GREEN, True)
    text(880, 670, '3696 − 4096 = −400', 31)
    text(880, 740, '−400 × 0.0625 = −25°C', 31, GREEN)
    text(140, 850, '처음 달라진 경계: 부호 해석 · 전기 고장은 전압/버스의 별도 증거로 판정', 28)
    save('자체 해석 비교도 · 바이트와 주소·ACK 증거가 확보되었다는 본문 조건 안의 판독')

    begin('23-04', '로그의 빈 구간과 사건이 없었던 구간', '본문 가상 큐: 여섯 사건 발생, 네 칸만 기록 · drop=2도 증거의 일부')
    for y, label, n in [(300, '발생한 사건', 6), (535, '남은 기록', 4)]:
        text(60, y-25, label, 32, bold=True)
        arrow((350, y), (1490, y), GREY)
        for i in range(n):
            x = 420+i*185
            dot(x, y, BLUE if n == 6 else GREEN, 11)
            text(x, y+70, str(i*10)+'ms', 28, anchor='mm')
    rect(1120, 475, 370, 130, PINK)
    text(1305, 540, '두 사건의 상세 없음', 27, RED, anchor='mm')
    text(140, 735, '보존한 코드·입력·환경·해시 + drop 수를 함께 대조', 34)
    text(140, 825, '컴파일 증거: 소스의 빌드 / 실물 시험 증거: 배선·관측·복구 결과', 31, RED)
    save('자체 사건 시간선 · 40/50ms 위치는 누락을 설명하기 위한 가상 배치')


def chapter24():
    begin('24-01', 'OPT3001: 지수와 가수에서 lux로', '본문 제공 레지스터 예 · VDD 정격과 신호 입력 허용 전압은 별개')
    cells(list('0010'), 120, 250, 85, 85, [PALE]*4, 33)
    cells(list('001111101000'), 460, 250, 85, 85, [MINT]*12, 33)
    text(140, 380, '지수 E=2', 33, BLUE)
    text(650, 380, '가수 R=1000', 33, GREEN)
    text(160, 495, '0x23E8 → 0.01 × 2² × 1000 = 40lux', 38, bold=True)
    text(160, 590, '0x33E8 → 0.01 × 2³ × 1000 = 80lux', 36)
    text(160, 705, '같은 가수라도 지수가 1 증가하면 값은 2배', 33, GREEN)
    line([(150, 780), (1450, 780)], GRID, 2)
    text(160, 825, 'VDD 1.6~3.6V / I/O 5.5V 허용 ≠ VDD에 5V 공급 가능', 32, RED)
    save('자체 레지스터 설명도 · E>11은 이 드라이버에서 거부 · 부품과 완성 모듈의 회로를 구분')

    begin('24-02', '교정점과 검증점: 맞춘 자료 밖의 오차', '본문 가상 자료 · 두 교정점으로 y=1.1x 적합, 60lux는 별도 검증점')
    axes(200, 750, 1180, 500, '기준값 x(lux)', '보고값 y(lux)')
    line([(240, 725), (1320, 249.8)], BLUE, 5)
    for x, y, lab in [(20, 22, '교정 (20,22)'), (100, 110, '교정 (100,110)')]:
        px, py = 240+x*10, 725-y*4
        dot(px, py, BLUE, 10)
        text(px-110, py-65, lab, 28, BLUE)
    dot(840, 465, GREEN, 11)
    dot(840, 461, RED, 5)
    text(900, 480, '검증: 가상 제공값 65', 29, GREEN)
    text(900, 540, '예측 66 / 잔차 +1lux', 29, RED)
    text(120, 840, '유효 44, 88, 22의 평균=51.333… / 실패를 0으로 넣으면 38.5로 왜곡', 30)
    save('자체 가상 자료 그래프 · 검증 범위: 제공한 검증점과 주어진 조건')

    begin('24-wiring', '데이터 로거의 통합 연결 후보', 'UNO R3 + OPT3001 + 5V 호환 SD 모듈 + 표시 LED · 기능 배선 후보')
    rect(70, 240, 350, 580, PALE)
    text(120, 270, 'UNO R3', 36, bold=True)
    rect(680, 210, 280, 210, 'white')
    text(700, 235, '양방향 I2C 변환기', 26, bold=True)
    text(700, 285, '5V 쪽 / 3.3V 쪽', 27)
    rect(1180, 210, 345, 210, MINT)
    text(1210, 230, 'OPT3001', 33, bold=True)
    for y, left, right in [(330, 'A4 SDA', 'SDA'), (385, 'A5 SCL', 'SCL')]:
        text(100, y-25, left, 29)
        line([(420, y), (680, y)], BLUE)
        line([(960, y), (1180, y)], GREEN)
        text(1220, y-25, right, 27)
    text(470, 180, '각 영역 풀업·전원·공통 GND 확인', 27)
    rect(1020, 490, 505, 250, MINT)
    text(1050, 510, '5V 전원·신호 호환 SD 모듈', 29, bold=True)
    for y, left, right, reverse in [(565, 'D11 MOSI', 'DI', False), (615, 'D12 MISO', 'DO', True), (665, 'D13 SCK', 'CLK', False), (715, 'D10 CS', 'CS', False)]:
        text(100, y-27, left, 28)
        arrow((1020 if reverse else 420, y), (420 if reverse else 1020, y), GREEN if reverse else BLUE, 3)
        text(1060, y-24, right, 26)
    text(100, 455, 'D8', 28)
    line([(420, 475), (560, 475)], BLUE)
    resistor(560, 475)
    text(570, 430, '1kΩ', 25)
    line([(690, 475), (800, 475)])
    d.polygon([(800, 455), (800, 495), (840, 475)], outline=INK, width=3)
    line([(845, 452), (845, 498)])
    line([(845, 475), (930, 475), (930, 490)])
    ground(930, 490)
    text(815, 425, 'LED', 25)
    text(1210, 425, 'VDD→3V3 / GND·ADDR→GND', 22, GREEN)
    text(700, 335, 'HV→5V / LV→3V3', 23, GREY)
    text(700, 375, 'GND→공통 GND', 23, GREY)
    text(1060, 765, 'VCC→5V / GND→GND', 27, GREEN)
    text(105, 785, '5V · 3V3 · GND', 25)
    text(100, 860, '센서 VDD=3.3V / SD는 명시적으로 5V 호환인 제품만 · 전류 예산과 모듈 회로 확인', 28, RED)
    save('동일 전원/GND 라벨은 같은 망 · 풀업/바이패스/핀 배열은 제품 회로 확인 · 외부 전원 양극 병합 금지')

    begin('24-03', '피드백 제어: 목표·상태·출력은 다른 값', '본문의 이산 가상 모형 · 목표 60, K=4 · 단계별 상태와 명령의 계산값')
    xs = [20, 36, 42.4, 44.92, 39.936]
    us = [160, 96, 70, 0]
    axes(220, 600, 1180, 350, '단계', '상태 x')
    line([(220, 300), (1400, 300)], RED, 3)
    text(1250, 245, '목표 60', 29, RED)
    pts = [(250+i*270, 600-x*5) for i, x in enumerate(xs)]
    line(pts, BLUE, 5)
    for i, (px, py) in enumerate(pts):
        dot(px, py, BLUE, 9)
        text(px, py+50, str(xs[i]), 28, BLUE, anchor='mm')
    text(70, 725, '출력 u', 31, GREEN, True)
    for i, u in enumerate(us):
        x = 250+i*270
        rect(x-65, 850-u*.6, 130, u*.6 if u else 4, MINT, GREEN)
        text(x, 705, str(u), 29, GREEN, anchor='mm')
    text(1130, 780, '단계3 입력 무효', 29, RED)
    text(1130, 835, 'u=0 → 상태 하강', 29, RED)
    save('자체 수치 모형 · 각 점은 한 단계 상태 · 비례 제어의 정상 오차와 무효 입력의 출력을 구별')

    begin('24-04', '입력 회복과 재무장: 새 요청만 다시 허가', '본문 가상 인수 시험 · 센서가 돌아온 것만으로 출력 재개하지 않음')
    rows = [('요청', [0, 1, 1, 1, 0, 1], BLUE), ('입력 유효', [1, 1, 0, 1, 1, 1], GREEN), ('출력 허가', [0, 1, 0, 0, 0, 1], RED)]
    cells(list(range(6)), 350, 210, 185, 65, ['white']*6, 29)
    for y, (label, vals, col) in zip([340, 500, 660], rows):
        text(65, y+8, label, 31, col, True)
        cells(vals, 350, y, 185, 75, [MINT if v else PALE for v in vals], 33)
    text(370, 800, '2: 무효로 잠금 / 3: 회복해도 잠금 유지 / 4: 요청 해제 / 5: 새 요청', 29)
    text(140, 865, 'DRV8833 nSLEEP=LOW의 Hi-Z는 모터의 즉시 기계 정지를 뜻하지 않음', 30, RED)
    save('자체 논리 상태 표 · 각 칸은 시험 단계 · 전원/기계 안전은 독립적인 인수 항목')


def detail_views():
    begin('17-02-window', '샘플 시각 앞뒤의 데이터 유효 구간', '본문 가상 조건: MODE0, 샘플 5µs / setup 2µs / hold 1µs')
    x = lambda t: 300+t*120
    rect(x(3), 235, x(6)-x(3), 470, MINT)
    wave('SCK', [(0, 0), (5, 1)], 300, 10, BLUE, x0=300, x1=1500)
    wave('DATA 예', [(0, 0), (2, 1), (8, 0)], 515, 10, GREEN, x0=300, x1=1500)
    for t in [0, 2, 3, 5, 6, 8, 10]:
        text(x(t), 765, str(t), 28, anchor='mm')
    dot(x(5), 300, RED, 11)
    arrow((x(3), 215), (x(5), 215), BLUE)
    arrow((x(5), 215), (x(6), 215), GREEN)
    text(340, 835, '3µs까지 확정 → 5µs에 샘플 → 6µs까지 유지', 34, bold=True)
    save('본문 가상 조건의 논리 파형 · 시간 단위 µs · 녹색 구간에서 DATA 유지')

    begin('18-03-slot', '1-Wire 읽기 슬롯: 호스트 시작, 센서 응답', 'DS18B20 외부 전원 방식 · 설명용 시간: 시작 LOW 3µs, 샘플 12µs')
    wave('호스트 구동', [(0, 0), (3, 1)], 250, 70, BLUE)
    wave('DATA: 읽기 1', [(0, 0), (3, 1)], 440, 70, GREEN)
    wave('DATA: 읽기 0', [(0, 0), (60, 1)], 630, 70, RED)
    px = 350+1130*12/70
    line([(px, 210), (px, 755)], GREY, 3)
    dot(px, 440, GREEN, 9)
    dot(px, 684, RED, 9)
    for t in [0, 3, 12, 60, 70]:
        text(350+1130*t/70, 770, str(t), 25, anchor='mm')
    text(650, 350, '호스트가 놓고 센서도 놓으면 HIGH', 31, GREEN)
    text(650, 550, '센서가 LOW를 유지하면 0', 31, RED)
    text(200, 825, '슬롯 시작 후 15µs 이내 읽기 · 슬롯 길이 60~120µs · 실제 상승 시간도 고려', 29)
    save('자체 타이밍 예 · 구동 행의 HIGH는 선 해제 · 시간 단위 µs')

    begin('19-01-differential', '차동 전압과 공통 모드 전압의 분리', '본문 가상 전압 쌍 · P/N은 임시 기호 · 전압 임계값은 수신기 정격으로 판단')
    axes(250, 620, 1120, 370, '사례', '전압(V)')
    for y, val in [(620, 0), (540, 1), (460, 2), (380, 3), (300, 4)]:
        line([(250, y), (1370, y)], GRID, 2)
        text(180, y-20, str(val), 27)
    for i, (p, n) in enumerate([(3, 1), (4, 2)]):
        px = 600+i*500
        dot(px, 620-p*80, BLUE, 13)
        dot(px, 620-n*80, GREEN, 13)
        arrow((px+70, 620-n*80), (px+70, 620-p*80), RED)
        text(px-150, 685, f'P={p}V / N={n}V', 30)
        text(px-150, 755, f'차동 {p-n}V / 공통 {(p+n)/2:g}V', 30)
    text(80, 850, '두 선이 함께 +1V: 차이는 2V 그대로, 평균은 2→3V · 공통 모드 한계는 여전히 적용', 28)
    save('본문 가상 전압 그림 · 파랑 P, 초록 N · 차동=(P−N), 공통=(P+N)/2')


if __name__ == '__main__':
    chapter17()
    chapter18()
    chapter19()
    chapter20()
    chapter21()
    chapter22()
    chapter23()
    chapter24()
    detail_views()
    if BOUNDS:
        raise RuntimeError(BOUNDS)
    pages = sorted(p for p in ROOT.glob('ard17-24-*.png') if '-review-' not in p.name)
    for offset in range(0, len(pages), 4):
        sheet = Image.new('RGB', (1600, 1060), '#CED9DE')
        sd = ImageDraw.Draw(sheet)
        for j, path in enumerate(pages[offset:offset+4]):
            thumb = Image.open(path).resize((800, 500))
            x, y = (j % 2)*800, (j // 2)*530
            sheet.paste(thumb, (x, y))
            sd.text((x+10, y+500), path.stem, fill=INK, font=ImageFont.truetype(FONT, 22))
        sheet.save(ROOT / f'ard17-24-review-sheet-{offset//4+1:02}.png')
    print('Rendered original explanatory PNGs; no text outside canvas.')
