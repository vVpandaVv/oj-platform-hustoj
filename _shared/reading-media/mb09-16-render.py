"""Render textbook explanatory PNGs; never edits manuscript or plugin sources."""
from pathlib import Path
import math
from PIL import Image, ImageDraw, ImageFont

OUT = Path(__file__).resolve().parent
FONT = Path("C:/Windows/Fonts/malgun.ttf")
BOLD = Path("C:/Windows/Fonts/malgunbd.ttf")
INK, GRID = "#192b31", "#d9e1e4"
BLUE, GREEN, RED, GOLD = "#126ba0", "#00866b", "#bd3c43", "#a46a00"
W, H = 1440, 960
text_bounds = []


class Page:
    def __init__(self, title, subtitle):
        self.im = Image.new("RGB", (W, H), "white")
        self.d = ImageDraw.Draw(self.im)
        self.txt(54, 32, title, 42, bold=True)
        self.txt(54, 99, subtitle, 27, color="#465b62")
        self.d.line((54, 150, W-54, 150), fill=GRID, width=2)

    def txt(self, x, y, s, size=28, color=INK, bold=False, anchor="la"):
        s = s.replace("−", "-")
        f = ImageFont.truetype(str(BOLD if bold else FONT), size)
        box = self.d.textbbox((x, y), s, font=f, anchor=anchor)
        assert box[0] >= 0 and box[1] >= 0 and box[2] < W and box[3] < H, (s, box)
        text_bounds.append((s, box))
        self.d.text((x, y), s, font=f, fill=color, anchor=anchor)

    def line(self, points, color=INK, width=4):
        self.d.line(points, fill=color, width=width, joint="curve")

    def arrow(self, a, b, color=INK, width=5):
        self.line([a, b], color, width)
        dx, dy = b[0]-a[0], b[1]-a[1]
        length = math.hypot(dx, dy)
        ux, uy = dx/length, dy/length
        self.d.polygon([b, (b[0]-16*ux+8*uy, b[1]-16*uy-8*ux),
                        (b[0]-16*ux-8*uy, b[1]-16*uy+8*ux)], fill=color)

    def dot(self, x, y, color=INK, r=6):
        self.d.ellipse((x-r, y-r, x+r, y+r), fill=color)

    def save(self, name, note="교재 자체 제작 · 제공 자료와 명시한 이상 조건의 계산"):
        self.txt(54, 900, note, 24, color="#465b62")
        self.im.save(OUT / ("mb09-16-"+name+".png"), optimize=True)


def axes(p, box, xr, yr, xt, yt, xlabel, ylabel):
    l, t, r, b = box
    def xy(x, y):
        return (l+(r-l)*(x-xr[0])/(xr[1]-xr[0]), b-(b-t)*(y-yr[0])/(yr[1]-yr[0]))
    for x in xt:
        xx, _ = xy(x, yr[0])
        p.line([(xx, t), (xx, b)], GRID, 2)
        p.txt(xx, b+9, f"{x:g}", 24, anchor="ma")
    for y in yt:
        _, yy = xy(xr[0], y)
        p.line([(l, yy), (r, yy)], GRID, 2)
        p.txt(l-14, yy-18, f"{y:g}", 24, anchor="ra")
    p.line([(l,t),(l,b),(r,b)], INK, 3)
    p.txt(r, b+47, xlabel, 26, anchor="ra")
    p.txt(l, t-45, ylabel, 27, bold=True)
    return xy


def curve(p, xy, points, color=BLUE, width=5):
    p.line([xy(x,y) for x,y in points], color, width)


def bits(p, x, y, raw, selected, tail, width=70):
    for i in range(16):
        xx = x+i*width
        fill = "#def1eb" if i < selected else "#f2e8d4"
        p.d.rectangle((xx,y,xx+width,y+68), fill=fill, outline="white", width=3)
        p.txt(xx+width/2,y+12,str((raw>>(15-i))&1),30,anchor="ma",bold=True)
        p.txt(xx+width/2,y-36,str(15-i),21,anchor="ma")
    p.txt(x,y+82,f"상위 {selected}비트: 온도 카운트",29,color=GREEN)
    p.txt(x,y+130,tail,27,color=GOLD)


def digital(p, xy, times, levels, color=BLUE):
    pts = []
    for i, value in enumerate(levels):
        pts += [(times[i], value), (times[i+1], value)]
    curve(p,xy,pts,color,5)


def render_pwm():
    p=Page("PWM: 순간값과 평균값", "관측: 부하가 없는 이상 출력 핀 대 GND / LOW 0V, HIGH 3.3V")
    xy=axes(p,(150,245,1350,680),(0,2),(-.2,3.7),[0,.5,1,1.5,2],[0,1.65,3.3],"시간 (ms)","전압 (V)")
    d=512/1023
    digital(p,xy,[0,d,1,1+d,2],[3.3,0,3.3,0])
    curve(p,xy,[(0,3.3*d),(2,3.3*d)],GREEN,4)
    p.txt(170,755,"512 / 1023 = 0.500489    HIGH 0.500489ms / 주기 1ms",30)
    p.txt(170,812,"파란 선: 순간 출력 0/3.3V    초록 선: 한 주기의 시간평균 1.65161V",28)
    p.save("pwm")


def render_rc():
    p=Page("RC 평활: 평균 주변에도 리플이 남는다", "이상 PWM 0/3.3V · 정확한 D=0.5 · R=10kΩ · C=1µF · 무부하 · 정상 주기 상태")
    xy=axes(p,(170,300,1350,700),(0,4),(1.55,1.75),[0,1,2,3,4],[1.55,1.6,1.65,1.7,1.75],"시간 (ms)","커패시터 양단 전압 (V)")
    for period,color in [(1,BLUE),(2,RED)]:
        a=math.exp(-period/2/10)
        hi=3.3/(1+a);lo=hi*a
        pts=[]
        for i in range(1201):
            t=4*i/1200;phase=t%period
            v=3.3-(3.3-lo)*math.exp(-phase/10) if phase<period/2 else hi*math.exp(-(phase-period/2)/10)
            pts.append((t,v))
        curve(p,xy,pts,color)
    p.txt(180,190,"PWM ── R ──● Vout",30,color=BLUE)
    p.txt(650,190,"Vout와 GND 사이 C / τ=RC=10ms",30)
    p.txt(170,780,"1kHz: 1.60876~1.69124V / 리플 0.08248Vpp",31,color=BLUE)
    p.txt(170,835,"500Hz: 1.56757~1.73243V / 리플 0.16486Vpp",31,color=RED)
    p.save("rc")


def render_dac():
    p=Page("이상 DAC 계단과 PWM 펄스는 다르다", "8비트 이상 DAC 끝점 비교 모형 / V=3.3×code/255 / 각 코드 유지 10ms")
    xy=axes(p,(150,255,1350,680),(0,40),(0,3.5),[0,10,20,30,40],[0,.83,1.66,2.48,3.3],"시간 (ms)","이상 DAC 출력 (V)")
    digital(p,xy,[0,10,20,30,40],[0,64/255*3.3,128/255*3.3,192/255*3.3],GREEN)
    for t,c in [(5,0),(15,64),(25,128),(35,192)]:
        x,y=xy(t,c/255*3.3);p.txt(x,y-55,f"코드 {c}",28,anchor="ma")
    p.txt(150,770,"PWM 512: 평균 1.65161V, 순간은 0V 또는 3.3V",31,color=BLUE)
    p.txt(150,824,"DAC 128: 이상 모형에서는 1.65647V 레벨을 유지",31,color=GREEN)
    p.save("dac")


def render_adc():
    p=Page("양자화 구간과 끝점 정규화", "8비트 개념 ADC: floor(256×Vin/3.3), 0~255로 제한 / 기준전압 3.3V")
    xy=axes(p,(160,260,1350,660),(1.61,1.69),(124,132),[1.61,1.63,1.65,1.67,1.69],[124,126,128,130,132],"입력 (V)","ADC 코드")
    points=[]
    for c in range(124,132):
        a=max(1.61,c*3.3/256);b=min(1.69,(c+1)*3.3/256)
        if b>a:points.extend([(a,c),(b,c)])
    curve(p,xy,points,BLUE)
    x,y=xy(1.65,128);p.dot(x,y,RED,9)
    p.txt(160,755,"1구간 = 3.3/256 = 0.012890625V / 1.65V → 128",30)
    p.txt(160,814,"API 전달: round(128×1023/255)=514 / ADC의 128코드와 다른 표현",28,color=RED)
    p.save("adc")


def render_power():
    p=Page("GPIO는 제어, 별도 전원은 부하 에너지", "비절연 저전압의 두 경로 / 실물 설계에는 드라이버·전원·보호 정격을 각각 적용")
    p.d.rectangle((90,300,380,630),outline=INK,width=4)
    p.txt(125,330,"micro:bit",36,bold=True);p.txt(125,420,"GPIO",30);p.txt(125,565,"GND",30)
    p.d.rectangle((650,300,1000,630),outline=INK,width=4)
    p.txt(685,330,"전력 드라이버",34,bold=True);p.txt(685,420,"호환 제어 입력",28)
    p.arrow((380,445),(650,445),BLUE);p.txt(405,385,"논리 신호",27,color=BLUE)
    p.line([(245,630),(245,730),(825,730),(825,630)],INK,5)
    p.txt(330,747,"공통 GND로 신호 기준 일치 / 전원 + 임의 병합 금지",29)
    p.d.ellipse((1130,390,1290,550),outline=INK,width=5);p.txt(1210,437,"M",42,anchor="ma")
    p.arrow((1000,470),(1130,470),RED,7)
    p.arrow((825,205),(825,300),RED,7);p.txt(720,175,"별도 정격 전원 +",29,color=RED)
    p.line([(1290,470),(1335,470),(1335,730),(825,730)],RED,5)
    p.txt(1060,620,"전력 경로",29,color=RED)
    p.txt(90,820,"기동 0.6A > 피크 허용 0.5A → 정상 0.2A만 보고 승인할 수 없음",30,color=RED)
    p.save("power")


def render_bridge():
    p=Page("H브리지의 대각 경로", "이상 스위치의 방향 원리도 / 재순환 다이오드·dead time·보호 회로 생략")
    for offset,reverse in [(70,False),(760,True)]:
        left,right=offset+120,offset+470
        p.line([(left,260),(right,260)],RED,5);p.txt(offset+190,195,"부하 전원 +",29,color=RED)
        p.line([(left,690),(right,690)],INK,5);p.txt(offset+215,715,"GND",29)
        for x,top,on,label in [(left,True,not reverse,"Q1"),(right,True,reverse,"Q2"),(left,False,reverse,"Q3"),(right,False,not reverse,"Q4")]:
            y=330 if top else 570
            p.line([(x,260 if top else 475),(x,y)],INK,4)
            p.line([(x,y+60),(x,475 if top else 690)],INK,4)
            p.dot(x,y);p.dot(x,y+60)
            p.line([(x,y),(x if on else x+40,y+60)],GREEN if on else GRID,7)
            p.txt(x-65,y+7,label,27,anchor="ra")
        p.line([(left,475),(offset+240,475)],INK,4)
        p.d.ellipse((offset+240,420,offset+350,530),outline=INK,width=4)
        p.txt(offset+295,440,"M",36,anchor="ma")
        p.line([(offset+350,475),(right,475)],INK,4)
        p.arrow((offset+(410 if reverse else 170),390),(offset+(170 if reverse else 410),390),GREEN)
        p.txt(offset+105,790,"Q2+Q3: 역방향" if reverse else "Q1+Q4: 정방향",30,color=GREEN)
    p.save("bridge","같은 다리 Q1+Q3 또는 Q2+Q4 동시 ON 금지 / 모터 병렬 다이오드 하나로 일반화 금지")


def render_flyback():
    p=Page("단방향 저측 스위치의 환류 경로", "설명용 유도성 부하 회로 / 스위치 OFF 직후의 전류 방향 / H브리지에 그대로 복사하지 않음")
    p.txt(340,190,"정격 부하 전원 +",32,color=RED)
    p.line([(450,260),(1000,260),(1000,405)],INK,5)
    p.line([(450,260),(450,330)],INK,5)
    coil=[]
    for i in range(201):
        v=i/200*4
        coil.append((450+55*math.sin(math.pi*(v%1)),330+50*v))
    p.line(coil,BLUE,5);p.txt(290,395,"코일",32,color=BLUE)
    p.line([(450,530),(450,650)],INK,5)
    p.line([(450,590),(1000,590),(1000,480)],INK,5)
    p.d.polygon([(970,480),(1030,480),(1000,410)],outline=INK,width=4)
    p.line([(960,405),(1040,405)],INK,5)
    p.txt(1060,360,"K: 캐소드",29);p.txt(1060,465,"A: 애노드",29)
    p.line([(450,650),(495,705)],INK,5);p.dot(450,650);p.dot(450,720)
    p.line([(450,720),(450,790)],INK,5)
    for width,y in [(80,790),(50,805),(20,820)]:p.line([(450-width/2,y),(450+width/2,y)],INK,4)
    p.txt(555,665,"저측 스위치 OFF",30)
    p.arrow((545,350),(545,520),RED,6)
    p.arrow((925,550),(925,315),RED,6)
    p.arrow((870,295),(545,295),RED,6)
    p.txt(690,750,"빨강: OFF 직후 이어 흐르는 전류",29,color=RED)
    p.save("flyback","캐소드는 전원 + 쪽 / 정상 ON 때 다이오드는 역바이어스 / 부품 정격·열·차단 시간 별도 검토")


def render_servo():
    p=Page("서보: 펄스 명령과 실제 각도는 별개", "가상 카드 계산 조건: 주기 20ms, 1200~1800µs / 실물 안전 폭은 모델별 명세 적용")
    xy=axes(p,(150,245,1350,450),(0,40),(-.1,1.2),[0,10,20,30,40],[0,1],"시간 (ms)","명령 논리 (0/1)")
    digital(p,xy,[0,1.5,20,21.5,40],[1,0,1,0])
    p.txt(160,545,"1500µs / 20ms = 7.5% (명령의 시간 비율)",30,color=BLUE)
    p.txt(160,612,"가상 선형 대응: 1500µs → 요청 90° / 제공 실측 자료 88°",29)
    p.txt(160,675,"가상 선형 대응: 1600µs → 요청 110° / 제공 실측 자료 106°",29)
    p.arrow((210,795),(650,795),BLUE);p.txt(220,735,"펄스 폭 기록",30,color=BLUE)
    p.arrow((840,795),(1250,795),GREEN);p.txt(850,735,"독립 각도 관측",30,color=GREEN)
    p.save("servo-command")


def render_budget():
    p=Page("평균 전류만으로는 기동을 판단할 수 없다", "가상 전류 카드: 보드 30mA, 센서 10mA, 부하 정상 200mA·기동 600mA / 같은 공급원 가정")
    xy=axes(p,(150,270,1320,690),(0,700),(0,2.5),[0,100,200,300,400,500,600,700],[1,2],"전류 (mA)","조건 1: 정상 / 2: 기동")
    for row,load in [(1,200),(2,600)]:
        for start,end,col in [(0,30,BLUE),(30,40,GREEN),(40,40+load,RED)]:
            a,b=xy(start,row+.23),xy(end,row-.23)
            p.d.rectangle((a[0],a[1],b[0],b[1]),fill=col)
        x,y=xy(40+load,row);p.txt(x+13,y-20,str(40+load)+"mA",29)
    curve(p,xy,[(300,0),(300,2.5)],GOLD,4)
    p.txt(160,770,"파랑 보드 30mA + 초록 센서 10mA + 빨강 부하",30)
    p.txt(160,825,"300mA 공급 한계: 정상 240mA는 아래 / 기동 640mA는 초과",29,color=GOLD)
    p.save("budget")


def render_uart():
    p=Page("UART 0x53: 8N1 프레임", "수신 RX 대 GND / 비반전 3V 호환 논리의 이상 모형 / 9600baud, idle HIGH")
    tb=1000/9600
    xy=axes(p,(140,300,1340,650),(-tb,11*tb),(-.15,1.3),[0,2*tb,4*tb,6*tb,8*tb,10*tb],[0,1],"시간 (ms)","논리 (0/1)")
    values=[1,0,1,1,0,0,1,0,1,0,1,1]
    digital(p,xy,[(-1+i)*tb for i in range(13)],values)
    labels=["ST","D0","D1","D2","D3","D4","D5","D6","D7","SP"]
    for i,s in enumerate(labels):
        x,_=xy((i+.5)*tb,0);p.txt(x,230,s,26,anchor="ma")
        xx,yy=xy((i+.5)*tb,values[i+1]);p.dot(xx,yy,RED,7)
    p.txt(140,755,"D0→D7 = 1 1 0 0 1 0 1 0 / LSB first",32)
    p.txt(140,820,"1비트 = 104.1667µs / 10비트 = 1.041667ms / 빨간 점: 이상 샘플 중심",27)
    p.save("uart-frame")


def render_baud():
    p=Page("수신 baud가 빠르면 STOP을 너무 일찍 읽는다", "송신 9600baud · 0x53 · 이상 샘플 중심 / 실제 수신기의 오차 허용 규격과는 별개")
    xy=axes(p,(170,280,1340,650),(.75,1.08),(-.1,1.3),[.75,.8,.85,.9,.95,1,1.05],[0,1],"시작 에지 뒤 시간 (ms)","RX 논리")
    digital(p,xy,[.75,8/9.6,9/9.6,1.08],[1,0,1])
    for x,color,label,y in [(9.5/9.6,GREEN,"9600: 989.583µs",210),(9.5/11,RED,"11000: 863.636µs",735)]:
        curve(p,xy,[(x,-.08),(x,1.18)],color,4)
        p.txt(170,y,label+" → "+("정상 STOP" if color==GREEN else "아직 D7 LOW"),30,color=color)
    p.txt(170,805,"실행기의 serial.redirect 거부는 이 프레이밍 오류와 다른 지원 경계다.",29)
    p.save("uart-baud")


def render_receive():
    p=Page("수신 조각과 한 메시지의 경계", "제공 UART 수신 원장 / ASCII 형식 / LF(0A)를 메시지 끝 표식으로 사용")
    for y,time,raw,buf in [(250,"10ms","54 3D","T="),(420,"13ms","32","T=2"),(590,"17ms","35 0A","T=25 + LF → 25 승인")]:
        p.txt(90,y,time,36,bold=True)
        p.d.rectangle((320,y-10,650,y+80),fill="#e0eef5")
        p.txt(360,y+8,raw,36,color=BLUE,bold=True)
        p.arrow((670,y+35),(780,y+35),GREEN)
        p.txt(810,y+7,buf,32,color=GREEN)
    p.line([(215,330),(215,590)],GRID,4)
    p.txt(90,770,"10ms 첫 조각부터 50ms 이내 미완성이면 60ms에 timeout",30,color=RED)
    p.txt(90,825,"LF 없는 조각은 전체 메시지가 아니다 / 최대 본문 8바이트, LF 제외",29)
    p.save("uart-parts")


def render_queue():
    p=Page("생산 속도 > 전송 속도: 큐가 계속 찬다", "9600baud·8N1 → 최대 960B/s / 16B를 10ms마다 생산 → 1600B/s / 평균 유체 모형")
    xy=axes(p,(155,270,1350,680),(0,60),(0,40),[0,10,20,30,40,50,60],[0,8,16,24,32,40],"시간 (ms)","밀린 바이트 수 (B)")
    curve(p,xy,[(0,0),(60,38.4)],RED)
    curve(p,xy,[(0,32),(60,32)],GOLD)
    p.dot(*xy(50,32),RED,8)
    p.txt(170,770,"차이 640B/s × 0.050s = 32B / 실제 도착 묶음에 따라 넘침 시각 달라짐",27)
    p.txt(170,825,"25ms 주기라면 640B/s < 960B/s (평균 조건만 비교)",30,color=GREEN)
    p.save("uart-queue")


def render_i2c():
    p=Page("I²C 온도 읽기: 포인터 선택 뒤 반복 START", "0x48(7비트) → 버스 W=90, R=91 / 두 바이트 제공 거래 / 시간은 본문의 이상 자료")
    rows=[(230,"0~200µs",["START","90 W","ACK","00 포인터","ACK"]),
          (430,"200~490µs",["Sr","91 R","ACK","19 MSB","ACK","00 LSB","NACK","STOP"])]
    for y,label,items in rows:
        p.txt(80,y,label,31,bold=True)
        bw=1250/len(items)
        for i,s in enumerate(items):
            x=80+i*bw
            col=BLUE if s in ["90 W","91 R","00 포인터"] else GREEN if s in ["19 MSB","00 LSB"] else INK
            p.d.rectangle((x,y+65,x+bw-4,y+160),fill="#edf4f6",outline=GRID,width=2)
            p.txt(x+bw/2-2,y+89,s,26,color=col,anchor="ma",bold=True)
    p.txt(80,700,"ACK: 9번째 클록 / 마지막 데이터 뒤 NACK는 컨트롤러가 보낸 정상 종료",28)
    p.txt(80,760,"실물: 워드 포인터 00=온도, 01=config / 교육 어댑터 0·1=온도 두 바이트",27,color=RED)
    p.txt(80,815,"띠는 바이트 순서, 시간 표기는 구간 범위 / ACK·NACK의 송신 주체를 구별",27)
    p.save("i2c-read")


def render_words():
    p=Page("TMP102 일반 12비트: 부호를 포함한 상위 12자리", "16비트 워드 MSB first / 초록 상위 12비트는 온도, 아래 4비트는 분리")
    p.txt(100,200,"25°C: 19 00",33,bold=True);bits(p,120,290,0x1900,12,"6400 >> 4 = 400 → 400×0.0625 = 25°C")
    p.txt(100,515,"−25°C: E7 00",33,bold=True);bits(p,120,605,0xE700,12,"59136 >> 4 = 3696 → 3696−4096 = −400 → −25°C")
    p.save("tmp12")
    p=Page("TMP102 확장 13비트: 온도와 표시 비트 분리", "상위 13비트는 온도 카운트 / bit0은 EM 표시 / 온도 원시 워드의 형식 해석")
    p.txt(100,200,"150°C: 4B 01",33,bold=True);bits(p,120,290,0x4B01,13,"19201 >> 3 = 2400 → 150°C / bit0=1은 분리")
    p.txt(100,515,"−25°C: F3 81",33,bold=True);bits(p,120,605,0xF381,13,"62337 >> 3 = 7792 → 7792−8192 = −400 → −25°C")
    p.save("tmp13")


def render_fresh():
    p=Page("요청·완료·수신·판단은 다른 시각", "가상 카드의 같은 시계 자료 / 완료 시각을 나이의 대리 기준으로 사용")
    xy=axes(p,(160,270,1320,680),(0,250),(0,3),[0,40,100,150,200,240],[1,2],"시간 (ms)","위: 정상 / 아래: 대기 한도 초과")
    for t,label in [(0,"요청"),(40,"완료"),(100,"판단"),(240,"만료")]:
        x,y=xy(t,2);p.dot(x,y,GREEN,9);p.txt(x, y-60,label,27,anchor="ma")
    curve(p,xy,[(40,2),(240,2)],GREEN,7)
    for t,label in [(0,"요청"),(50,"timeout"),(55,"늦은 완료")]:
        x,y=xy(t,1);p.dot(x,y,RED,7)
        p.txt(x,y+(45 if t==55 else -60),label,25,anchor="ma",color=RED)
    p.txt(160,770,"100−40 = 60ms / 240−40 = 200ms → 오래됨 (허용 나이 200ms 미만)",28)
    p.txt(160,825,"42ms 수신은 완료 시각 40ms를 덮지 않음 / 55ms 늦은 응답은 새 요청과 혼합 금지",26)
    p.save("freshness")


def render_spi(mode):
    p=Page(f"SPI Mode {mode}: 에지와 데이터 유효 구간", "100kHz · 3V 호환 이상 논리 / CS LOW 0~82µs / 제공 파형 판독 경로")
    l,r=190,1330
    def xy(t,lev,row):return(l+(r-l)*t/85,row-lev*65)
    for row,label in [(300,"CS"),(450,"SCK"),(620,"MOSI"),(790,"MISO")]:
        p.txt(65,row-50,label,29,bold=True)
        p.line([(l,row),(r,row)],GRID,2)
    cs=[(0,1),(0,0),(82,0),(82,1),(85,1)]
    p.line([xy(t,v,300) for t,v in cs],INK,4)
    if mode==0:
        clock=[(0,0)]
        for i in range(8):clock += [(5+10*i,0),(5+10*i,1),(10+10*i,1),(10+10*i,0)]
        clock += [(85,0)]
        samples=[5+10*i for i in range(8)]
        changes=[0]+[10*i for i in range(1,8)]+[85]
    else:
        clock=[(0,1)]
        for i in range(8):clock += [(5+10*i,1),(5+10*i,0),(10+10*i,0),(10+10*i,1)]
        clock += [(85,1)]
        samples=[10+10*i for i in range(8)]
        changes=[5+10*i for i in range(8)]+[85]
    p.line([xy(t,v,450) for t,v in clock],BLUE,4)
    for row,value in [(620,0xA6),(790,0x3C)]:
        seq=[(value>>(7-i))&1 for i in range(8)]
        points=[(0,seq[0])]
        for i,v in enumerate(seq):points +=[(changes[i],v),(changes[i+1],v)]
        p.line([xy(t,v,row) for t,v in points],GREEN,5)
        for t,v in zip(samples,seq):
            x,y=xy(t,v,row);p.dot(x,y,RED,7);p.txt(x,row-118,str(v),26,anchor="ma")
    for t in [0,20,40,60,80]:
        x,_=xy(t,0,300);p.txt(x,830,str(t),25,anchor="ma")
    p.txt(1270,865,"시간 (µs)",25,anchor="ra")
    p.save("spi-mode"+str(mode),"빨강: 상승 샘플 에지 / 초록: MOSI A6, MISO 3C, MSB first / 수신 핀 대 GND")


def render_spiframe():
    p=Page("SPI: CS가 묶는 명령·더미·유효 데이터", "가상 S 카드 / Mode 0 · 1MHz · 4바이트 전이중 / RX 앞 2바이트 제외, 뒤 2바이트 채택")
    xs=[210,490,770,1050,1330]
    p.txt(65,280,"TX",34,bold=True);p.txt(65,450,"RX",34,bold=True)
    for i,(tx,rx,t) in enumerate(zip(["92 명령","00 더미","00 더미","00 더미"],["FF 무효","00 무효","12 MSB","34 LSB"],["2~10µs","10~18µs","18~26µs","26~34µs"])):
        for y,txt,col in [(260,tx,BLUE),(430,rx,GREEN if i>1 else GOLD)]:
            p.d.rectangle((xs[i],y,xs[i+1]-8,y+110),fill="#edf4f6",outline=GRID,width=2)
            p.txt(xs[i]+133,y+30,txt,29,color=col,anchor="ma",bold=True)
        p.txt(xs[i]+133,590,t,27,anchor="ma")
    p.line([(210,690),(210,730),(1330,730),(1330,690)],INK,4)
    p.txt(400,755,"CS: 0µs LOW → 35µs HIGH / 유효 12 34 → 4660×0.01=46.60",28)
    p.save("spi-transaction")


def render_pulse():
    p=Page("펄스 폭을 읽는 규칙은 장치별로 다르다", "가상 P 카드의 수신 핀 대 GND / 3V 호환 이상 논리 / 이 카드의 HIGH 폭 규칙을 적용")
    xy=axes(p,(160,265,1330,470),(0,200),(-.1,1.3),[0,50,70,100,120,180,200],[0,1],"시간 (µs)","논리 (0/1)")
    digital(p,xy,[0,50,70,120,180,200],[0,1,0,1,0])
    p.txt(180,560,"HIGH 20µs → 0 / HIGH 60µs → 1 (이 카드에서 정한 규칙)",29)
    for t in [0,100,200]:p.dot(*xy(t,0),RED,8)
    p.txt(180,620,"빨간 점 100µs 간격 폴링: 첫 HIGH 전체를 놓친다",30,color=RED)
    p.txt(180,730,"별도 초음파 ECHO: 500~1500µs HIGH → 폭 1000µs",30)
    p.txt(180,790,"343m/s × 0.001s ÷ 2 = 0.1715m = 17.15cm",30,color=GREEN)
    p.save("pulse")


def render_radio():
    p=Page("무선 배치: 센서의 위치와 실행 위치 구별", "설명용 역할 배치 / radio 그룹 23으로 수신 대상을 구분 / 인증은 별도 규칙")
    for x,y,label in [(180,335,"A: 측정 보드"),(950,335,"B: 수신 보드")]:
        p.d.rectangle((x,y,x+300,y+230),outline=INK,width=4)
        for i in range(5):
            for j in range(5):p.d.rectangle((x+105+j*20,y+60+i*20,x+115+j*20,y+70+i*20),fill=RED)
        p.txt(x+150,y+260,label,30,anchor="ma",bold=True)
    p.arrow((500,420),(925,420),BLUE);p.txt(530,335,"패킷: B7,12,250",30,color=BLUE)
    p.txt(550,470,"무선 전달 / 손실 가능",27)
    p.txt(180,735,"A의 센서가 무엇을 관측하는지, 보드가 어디 놓였는지 기록",31)
    p.txt(180,800,"PC·브라우저·서버 분석은 보드 펌웨어 실행과 별도 위치",30,color=GREEN)
    p.save("radio-layout")


def render_arrival():
    p=Page("도착 순서와 측정 순서의 비교", "수신기 시간 기준의 제공 패킷 / A·B는 부팅 세대 / 500ms에 B의 새 시작 확인")
    xy=axes(p,(160,275,1340,670),(100,550),(9,15),[120,220,320,420,500],[10,11,12,13,14],"도착 시각 (ms)","A 부팅 seq")
    for t,s,col in [(120,10,GREEN),(220,11,GREEN),(230,11,GOLD),(420,13,GREEN),(450,12,GOLD),(530,14,RED)]:
        p.dot(*xy(t,s),col,9)
    curve(p,xy,[(120,10),(220,11),(420,13),(499,13)],GREEN,4)
    curve(p,xy,[(500,9),(500,15)],RED,3)
    p.txt(165,748,"230: 중복 / 450: 늦은 12는 이력만, 최신 13 유지",30,color=GOLD)
    p.txt(165,807,"500: 확인된 B 부팅 seq0 시작 / 530: 이전 A14로 최신값 덮기 금지",28,color=RED)
    p.save("radio-order")


def render_calibration(u=False):
    p=Page("교정에 쓴 점과 독립 검증점", "가상 U 위치 자료 / y=0.01×raw−1" if u else "온도 제공 자료 / T=0.1×raw−10 / 교정 두 점과 독립 제3점 비교")
    xr=(0,1200) if u else (0,750);yr=(-2,12) if u else (-10,65)
    xy=axes(p,(170,270,1330,690),xr,yr,[0,100,500,900,1100] if u else [0,100,300,500,700],[-1,0,4,8,10] if u else [0,20,40,60],"원시 카운트","보정 위치 (mm)" if u else "보정 온도 (°C)")
    f=lambda x:.01*x-1 if u else .1*x-10
    a,b=(100,900) if u else (100,500)
    curve(p,xy,[(a,f(a)),(b,f(b))],GREEN)
    curve(p,xy,[(b,f(b)),(xr[1],f(xr[1]))],GOLD,3)
    for x in [a,b]:p.dot(*xy(x,f(x)),GREEN,9)
    x,reference=(500,4.2) if u else (300,20.5)
    p.dot(*xy(x,reference),RED,10);p.dot(*xy(x,f(x)),BLUE,7)
    p.txt(170,770,"초록: 교정 두 점 / 빨강: 별도 기준 / 파랑: 그 점에서 모델 계산",28)
    p.txt(170,827,"독립 오차 −0.2mm / raw1100의 10mm는 외삽" if u else "독립 오차 −0.5°C / raw700의 60°C는 외삽",30,color=GOLD)
    p.save("u-calibration" if u else "calibration")


def render_record():
    p=Page("16바이트 기록의 공간과 전송 시간", "설명용 레코드 형식 / 바이트별 공간을 표시 / bit 순서·byte order는 형식 계약에 기록")
    fields=[("boot",2),("seq",2),("raw",2),("완료 tick",4),("상태",2),("check",2),("예약",2)]
    x=80
    for i,(s,n) in enumerate(fields):
        width=80*n
        p.d.rectangle((x,300,x+width-4,455),fill="#def1eb" if i%2 else "#e1edf5")
        p.txt(x+width/2,330,s,29,anchor="ma",bold=True)
        p.txt(x+width/2,395,str(n)+"B",28,anchor="ma");x+=width
    p.txt(100,550,"32개 × 16B = 512B / 헤더·정렬·런타임 메모리 등 별도",31)
    p.txt(100,630,"UART 9600·8N1: 16×10/9600 = 16.667ms",31,color=BLUE)
    p.txt(100,710,"I²C 100kHz: 5바이트×9클록 = 45클록 = 450µs",31,color=GREEN)
    p.txt(100,790,"I²C 수치는 START/STOP·stretch·변환 대기 제외 / 두 경로의 완료 의미가 다름",26)
    p.save("record")


def render_timeout():
    p=Page("ready 관측과 timeout의 경계", "가상 카드 최대 대기 50ms / 10ms 폴링 / 같은 반복에서는 ready 먼저 검사")
    xy=axes(p,(170,280,1330,670),(0,60),(-.1,1.4),[0,10,20,30,40,50,60],[0,1],"요청 뒤 시간 (ms)","ready (0/1)")
    digital(p,xy,[0,40,60],[0,1],GREEN)
    for t in [10,20,30,40,50]:p.dot(*xy(t,0 if t<40 else 1),GREEN,8)
    curve(p,xy,[(50,-.1),(50,1.4)],RED,4)
    p.txt(170,755,"정상: 40ms에서 ready 확인 → READ / 50ms까지 거짓이면 ERROR",29)
    p.txt(170,815,"55ms의 늦은 완료는 이전 요청 자료 / STOP·취소 뒤 자동 재활성 금지",29,color=RED)
    p.save("timeout")


def render_snapshot():
    p=Page("큐 용량과 자료 나이는 별도 검사", "제공 사건 원장 / 큐 용량 4 / 가득 차면 새 사건 버림 / TTL 30ms")
    xy=axes(p,(160,265,1330,655),(0,60),(0,5),[0,10,20,30,40,50,60],[0,1,2,3,4,5],"시간 (ms)","큐 안 사건 수")
    digital(p,xy,[0,10,20,25,30,40,55,60],[1,2,3,2,3,4,3],BLUE)
    p.dot(*xy(50,4),RED,10);p.txt(970,200,"50ms F 버림",28,color=RED)
    p.txt(160,750,"55ms에 B 소비: 생성 10ms → 나이 45ms > TTL 30ms",30,color=RED)
    p.txt(160,815,"스냅샷 A=(20,100ms), B=(25,200ms) / (20,200ms)는 혼합 오류",28)
    p.save("snapshot")


def render_uword():
    p=Page("가상 U: 전체 16비트의 부호와 단위", "학습용 U 카드 / 16비트 전체가 2의 보수 카운트 / 0.01mm/카운트")
    for y,raw,signed,result in [(245,0x00FA,250,"2.50mm"),(475,0xFF9C,-100,"−1.00mm")]:
        p.txt(90,y,f"{raw>>8:02X} {raw&255:02X}",42,bold=True,color=BLUE)
        seq=f"{raw:016b}"
        p.txt(360,y,seq[:8]+"  "+seq[8:],38)
        p.txt(360,y+85,f"unsigned {raw} → signed {signed} → {result}",31,color=GREEN)
    p.txt(90,730,"상태 00 03: ready=1 + fault=1 → 수치가 계산돼도 거부",29,color=RED)
    p.txt(90,800,"08 34 → 21.00mm / 카드 범위 −20~20mm 밖 → 거부",30,color=RED)
    p.save("u-word")


def render_control():
    p=Page("비례 명령과 출력 포화", "가상 위치 목표 r=10mm / e=r−y / Kp=100코드/mm / 독립 측정 입력만 사용")
    xy=axes(p,(190,270,1340,690),(-20,20),(-1600,1600),[-20,-10,0,10,20],[-1500,-1023,0,1023,1500],"오차 e (mm)","부호 있는 요청 코드")
    curve(p,xy,[(-16,-1600),(16,1600)],GRID,4)
    curve(p,xy,[(-20,-1023),(-10.23,-1023),(10.23,1023),(20,1023)],BLUE)
    p.dot(*xy(15,1023),RED,9)
    p.txt(190,770,"y=−5mm → e=15mm → 계산 1500 → 요청 1023 (포화)",29,color=RED)
    p.txt(190,827,"양수 코드: 위치 증가 방향 / 음수 코드: 위치 감소 방향",29)
    p.save("control")


def render_acceptance():
    p=Page("교정 범위와 프로젝트 목표의 빈틈", "제공 U 교정은 0~8mm / 목표 10mm 부근 승인에는 추가 기준과 독립 검증이 필요")
    xy=axes(p,(160,300,1340,670),(-22,22),(0,3),[-20,-10,0,8,10,20],[1,2],"위치 (mm)","위: 카드 범위 / 아래: 교정 구간")
    curve(p,xy,[(-20,2),(20,2)],GRID,14)
    curve(p,xy,[(0,1),(8,1)],GREEN,14)
    curve(p,xy,[(10,.2),(10,2.8)],RED,5)
    p.txt(770,205,"목표 10mm",32,color=RED,bold=True)
    p.txt(160,758,"카드의 수치 범위 안 ≠ 이번 설치의 정확도 검증 범위 안",31)
    p.txt(160,825,"명령만 기록한 결과 ≠ 독립 피드백 / 모델 통과 ≠ 실물 안전 승인",29,color=RED)
    p.save("acceptance")


if __name__ == "__main__":
    for fn in [render_pwm,render_rc,render_dac,render_adc,render_power,render_bridge,render_flyback,
               render_servo,render_budget,render_uart,render_baud,render_receive,
               render_queue,render_i2c,render_words,render_fresh,lambda:render_spi(0),
               lambda:render_spi(3),render_spiframe,render_pulse,render_radio,
               render_arrival,render_calibration,render_record,render_timeout,
               render_snapshot,render_uword,lambda:render_calibration(True),
               render_control,render_acceptance]:
        fn()
    print("Rendered 31 PNGs;",len(text_bounds),"text bounds checked")
