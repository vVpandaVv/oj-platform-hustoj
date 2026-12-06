$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Drawing
$out = Join-Path (Get-Location) '_shared/reading-media'
$ink = '#17252E'; $muted = '#53636D'; $blue = '#007E91'; $red = '#C43E50'
$green = '#21805A'; $gold = '#B77B00'; $pale = '#E8F4F6'; $grid = '#D8E1E5'
$script:bitmap = $null; $script:g = $null; $script:height = 1100
function Brush($c) { [Drawing.SolidBrush]::new([Drawing.ColorTranslator]::FromHtml($c)) }
function Pen($c, $w=4) { [Drawing.Pen]::new([Drawing.ColorTranslator]::FromHtml($c),[single]$w) }
function NewCanvas($name,$title,$subtitle,$h=1100) {
  $script:name=$name; $script:height=$h
  $script:bitmap=[Drawing.Bitmap]::new(1800,$h)
  $script:g=[Drawing.Graphics]::FromImage($script:bitmap)
  $script:g.SmoothingMode=[Drawing.Drawing2D.SmoothingMode]::AntiAlias
  $script:g.TextRenderingHint=[Drawing.Text.TextRenderingHint]::AntiAliasGridFit
  $script:g.Clear([Drawing.Color]::White)
  T 70 35 $title 42 $ink 1660
  T 72 100 $subtitle 25 $muted 1650
}
function T($x,$y,$s,$size=28,$c=$ink,$w=1600) {
  $f=[Drawing.Font]::new('맑은 고딕',[single]$size,[Drawing.FontStyle]::Regular,[Drawing.GraphicsUnit]::Pixel)
  $b=Brush $c
  $r=[Drawing.RectangleF]::new([single]$x,[single]$y,[single]$w,220)
  $script:g.DrawString([string]$s,$f,$b,$r)
  $f.Dispose();$b.Dispose()
}
function L($x1,$y1,$x2,$y2,$c=$ink,$w=4) {
  $p=Pen $c $w; $script:g.DrawLine($p,[single]$x1,[single]$y1,[single]$x2,[single]$y2);$p.Dispose()
}
function A($x1,$y1,$x2,$y2,$c=$blue,$w=5) {
  $p=Pen $c $w; $p.CustomEndCap=[Drawing.Drawing2D.AdjustableArrowCap]::new(5,6)
  $script:g.DrawLine($p,[single]$x1,[single]$y1,[single]$x2,[single]$y2);$p.Dispose()
}
function Box($x,$y,$w,$h,$fill='#FFFFFF',$stroke=$ink) {
  $b=Brush $fill;$p=Pen $stroke 3
  $script:g.FillRectangle($b,[single]$x,[single]$y,[single]$w,[single]$h)
  $script:g.DrawRectangle($p,[single]$x,[single]$y,[single]$w,[single]$h);$b.Dispose();$p.Dispose()
}
function Dot($x,$y,$c=$ink,$r=7) {
  $b=Brush $c;$script:g.FillEllipse($b,[single]($x-$r),[single]($y-$r),[single](2*$r),[single](2*$r));$b.Dispose()
}
function Circle($x,$y,$r,$label='',$c=$ink) {
  $b=Brush '#FFFFFF';$script:g.FillEllipse($b,[single]($x-$r),[single]($y-$r),[single](2*$r),[single](2*$r));$b.Dispose()
  $p=Pen $c 4;$script:g.DrawEllipse($p,[single]($x-$r),[single]($y-$r),[single](2*$r),[single](2*$r));$p.Dispose()
  if($label){T ($x-([Math]::Min($r-10,($label.Length*9)))) ($y-22) $label 30 $c (2*$r)}
  if($label -match '^[0-9.]+V$'){T ($x-10) ($y-$r+6) '+' 21 $c 40;T ($x-9) ($y+$r-31) '-' 21 $c 40}
}
function HR($x1,$x2,$y,$label) {
  $m=($x1+$x2)/2;L $x1 $y ($m-55) $y;Box ($m-55) ($y-22) 110 44;L ($m+55) $y $x2 $y
  T ($m-100) ($y-72) $label 27 $ink 240
}
function VR($x,$y1,$y2,$label) {
  $m=($y1+$y2)/2;L $x $y1 $x ($m-50);Box ($x-22) ($m-50) 44 100;L $x ($m+50) $x $y2
  T ($x+38) ($m-25) $label 27 $ink 270
}
function Cap($x,$y1,$y2,$label) {
  $m=($y1+$y2)/2;L $x $y1 $x ($m-12);L ($x-38) ($m-12) ($x+38) ($m-12)
  L ($x-38) ($m+12) ($x+38) ($m+12);L $x ($m+12) $x $y2
  T ($x+50) ($m-23) $label 26 $ink 280
}
function Ground($x,$y) {L $x $y $x ($y+18);L ($x-28) ($y+18) ($x+28) ($y+18);L ($x-18) ($y+30) ($x+18) ($y+30);L ($x-8) ($y+42) ($x+8) ($y+42)}
function Poly($points,$c=$blue,$w=5) {
  for($i=1;$i -lt $points.Count;$i++){L $points[$i-1][0] $points[$i-1][1] $points[$i][0] $points[$i][1] $c $w}
}
function Note($s) {T 72 ($script:height-75) $s 24 $muted 1650}
function Frame($x,$y,$w,$h,$xtitle,$ytitle) {
  for($i=0;$i -le 4;$i++){L $x ($y+$h*$i/4) ($x+$w) ($y+$h*$i/4) $grid 2}
  A $x ($y+$h) ($x+$w+20) ($y+$h) $ink 3;A $x ($y+$h) $x ($y-20) $ink 3
  T ($x+$w-200) ($y+$h+35) $xtitle 26 $ink 300;T $x ($y-65) $ytitle 27 $ink $w
}
function Curve($x,$y,$w,$h,$xmin,$xmax,$ymin,$ymax,$points,$c=$blue,$weight=5) {
  $screen=@($points | ForEach-Object {,@(($x+($_[0]-$xmin)/($xmax-$xmin)*$w),($y+$h-($_[1]-$ymin)/($ymax-$ymin)*$h))})
  Poly $screen $c $weight
}
function Ticks($x,$y,$w,$h,$xmin,$xmax,$ymin,$ymax,$xs,$ys) {
  foreach($v in $xs){$px=$x+($v-$xmin)/($xmax-$xmin)*$w;L $px ($y+$h) $px ($y+$h+8) $ink 2;T ($px-27) ($y+$h+4) ([string]$v) 24 $ink 120}
  foreach($v in $ys){$py=$y+$h-($v-$ymin)/($ymax-$ymin)*$h;T ($x-78) ($py-16) ([string]$v) 24 $ink 75}
}
function Coil($x,$y1,$y2) {
  $p=Pen $ink 4;$step=($y2-$y1)/6
  for($i=0;$i -lt 6;$i++){$script:g.DrawArc($p,[single]($x-30),[single]($y1+$i*$step),60,[single]$step,270,180)}
  $p.Dispose()
}
function DrawSwitch($x,$y1,$y2,$closed,$c=$ink) {
  $m=($y1+$y2)/2;L $x $y1 $x ($m-35) $c;L $x ($m+35) $x $y2 $c;Dot $x ($m-35) $c 6;Dot $x ($m+35) $c 6
  if($closed){L $x ($m-35) $x ($m+35) $c 6}else{L $x ($m-35) ($x+40) ($m+15) $muted 4}
}
function Save {
  $path=Join-Path $out ('ard01-16-'+$script:name+'.png')
  $script:bitmap.Save($path,[Drawing.Imaging.ImageFormat]::Png)
  $script:g.Dispose();$script:bitmap.Dispose();Write-Output $path
}

NewCanvas 'r3-photo' 'UNO R3 실물의 부품과 단자' 'USB-B와 두 MCU, 디지털·전원·아날로그 단자가 보이는 부품면.' 1250
$photo=[Drawing.Image]::FromFile((Join-Path $out 'uno-r3-honcode-2025.jpg'))
$g.DrawImage($photo,[Drawing.Rectangle]::new(340,190,1120,840));$photo.Dispose()
T 70 245 'USB-B' 32 $blue 250;T 70 290 'PC 통신·전원' 25 $ink 260;A 270 300 488 415;Dot 488 415 $blue
T 65 480 'ATmega16U2' 28 $blue 265;T 65 525 'USB ↔ 직렬' 25 $ink 260;A 285 555 765 483;Dot 765 483 $blue
T 65 865 '외부 전원 잭' 28 $ink 270;A 285 910 520 840 $muted;Dot 520 840 $muted
T 1470 220 '디지털 단자' 29 $blue 280;T 1470 263 'D0 RX · D1 TX' 25 $ink 285;A 1490 315 1302 249;Dot 1302 249 $blue
T 1470 560 'ATmega328P' 29 $red 285;T 1470 605 '사용자 코드 실행' 25 $ink 280;A 1480 655 1127 716 $red;Dot 1127 716 $red
T 1470 875 '아날로그 입력' 28 $blue 280;T 1470 920 'A0~A5' 27 $ink 270;A 1470 960 1285 917;Dot 1285 917 $blue
T 600 1065 '전원 단자: 3.3V · 5V · GND · VIN' 31 $ink 980;A 1030 1060 1000 917 $blue
Note '왼쪽은 USB와 외부 전원 잭, 위쪽은 디지털 단자, 아래쪽은 전원·아날로그 입력 단자다.'
Save

NewCanvas 'r3-pins-power' 'R3의 핀 이름과 서로 다른 전원 경로' 'ATmega328P 기반 R3의 기능별 핀 지도. GPIO·타이머·ADC·통신 주변장치가 단자를 공유한다.'
Box 90 205 750 510 '#F4F9FA' $blue
T 125 225 'ATmega328P / UNO R3' 34 $ink 680
T 125 295 'D0 RX  ·  D1 TX     UART / 업로드 경로 공유' 27 $ink 680
T 125 355 'D2 · D3     외부 인터럽트' 28 $ink 680
T 125 415 'D3 · D5 · D6 · D9 · D10 · D11     PWM' 27 $blue 690
T 125 475 'D8 ICP1      Timer1 입력 캡처' 28 $ink 680
T 125 535 'D10 SS · D11 COPI · D12 CIPO · D13 SCK' 26 $ink 690
T 125 595 'A0~A5 ADC    A4 SDA · A5 SCL' 29 $blue 680
T 125 650 '별도 SDA/SCL 표시는 A4/A5와 같은 신호' 26 $red 690
Box 970 205 690 115 '#E8F4F6' $blue;T 1000 235 'USB 5V → 보드 전원 선택 경로' 30 $ink 620
A 1315 320 1315 410 $blue
Box 970 410 690 120 '#FFFFFF' $blue;T 1000 445 '보드 5V / 3.3V / GND 단자' 31 $ink 620
Box 970 650 690 125 '#FFF4E0' $gold;T 1000 675 '외부 저전압 모터 전원' 31 $ink 620;T 1000 720 '전력은 드라이버·부하 쪽으로 별도 공급' 25 $ink 620
L 1315 530 1315 650 $red 5;L 1285 572 1345 607 $red 7;L 1345 572 1285 607 $red 7
T 990 555 '전원 양극 분리' 26 $red 300
T 110 815 'GPIO는 드라이버에 명령을 전달하는 제어 신호 경로다.' 32 $ink 1510
T 110 880 'GND는 제어 신호의 공통 기준이며 큰 부하 전류는 별도 귀환 경로를 쓴다.' 29 $ink 1510
Note '외부 전원 양극과 USB 5V를 직결하면 역급전과 전압 충돌 경로가 생길 수 있다.'
Save

NewCanvas 'series-parallel' '모양 대신 노드로 구분하는 직렬·병렬' '이상 5V와 1kΩ 저항 두 개를 비교한다. 점으로 표시한 접속이 같은 노드다.'
T 180 190 '직렬: 분기 없는 한 경로' 34 $blue 670
L 160 325 160 735;Circle 160 525 58 '5V';HR 160 520 325 '1kΩ';HR 520 875 325 '1kΩ';L 875 325 875 735;L 160 735 875 735
Dot 520 325 $blue;T 390 405 '중간 노드 2.5V' 29 $blue 390;A 520 395 520 340
T 200 795 'R합=2kΩ, I=5/2000=2.5mA' 29 $ink 700
T 1080 190 '병렬: 두 끝 노드 공유' 34 $red 640
L 1070 325 1070 735;Circle 1070 525 58 '5V';L 1070 325 1640 325;L 1070 735 1640 735
VR 1320 325 735 '1kΩ';VR 1640 325 735 '1kΩ'
Dot 1320 325 $red;Dot 1320 735 $red;Dot 1640 325 $red;Dot 1640 735 $red
T 1120 420 '각 가지 5mA' 28 $red 300
T 1120 795 'R합=500Ω, 총 I=10mA' 30 $ink 600
Note '직렬 저항에는 같은 전류가 흐르고, 병렬 저항에는 같은 양단 전압이 걸린다.'
Save

NewCanvas 'divider-load' '분압 노드에 부하가 붙을 때의 변화' '같은 저항비라도 입력을 연결하면 회로의 합성 저항이 바뀔 수 있다.'
T 170 190 '무부하' 34 $blue 500;T 1040 190 '10kΩ 부하 추가' 34 $red 650
L 310 275 310 330;T 155 260 '+5V' 31 $ink 200
VR 310 330 550 '위 10kΩ';Dot 310 550 $blue;VR 310 550 815 '아래 10kΩ';Ground 310 815
A 315 550 670 550;T 420 475 'Vout=2.5V' 32 $blue 380
L 1150 275 1150 330;T 995 260 '+5V' 31 $ink 200
VR 1150 330 550 '위 10kΩ';Dot 1150 550 $red;VR 1150 550 815 '아래 10kΩ';Ground 1150 815
L 1150 550 1510 550;VR 1510 550 815 '부하 10kΩ';L 1150 815 1510 815;Dot 1510 550 $red
T 1260 475 'Vout≈1.667V' 31 $red 430
T 1070 880 '아래 합성=10kΩ || 10kΩ=5kΩ' 27 $ink 650
T 130 880 '출력 저항=10kΩ || 10kΩ=5kΩ' 27 $ink 740
Note '부하 10kΩ이 아래 저항과 병렬인 5kΩ을 만든다. 출력은 2.5V에서 약 1.667V로 내려간다.'
Save

NewCanvas 'meters' '전압계는 병렬, 전류계는 경로를 끊어 직렬' '전원·저항성 부하의 이상 개념도. 단자·모드 변경과 연결은 전원 OFF에서 확인한다.'
T 175 190 '전압: 두 점 사이' 34 $blue 650
L 180 330 180 760;Circle 180 545 58 '5V';L 180 330 670 330;L 180 760 670 760;L 670 330 670 760;VR 430 330 760 '1kΩ'
Circle 670 545 65 'V' $blue;Dot 430 330 $blue;Dot 430 760 $blue
T 555 425 'V 잭' 27 $blue 220;T 550 670 'COM' 27 $blue 220
T 180 850 '전압계의 높은 입력 저항도 유한한 부하다.' 28 $ink 690
T 1050 190 '전류: 같은 전류가 통과' 34 $red 660
L 1050 330 1050 760;Circle 1050 545 58 '5V';L 1050 760 1550 760;VR 1550 330 760 '1kΩ'
L 1050 330 1200 330;Circle 1270 330 70 'A' $red;L 1340 330 1550 330
A 1410 265 1510 265 $red;T 1150 430 'A/mA 잭과 퓨즈 확인' 28 $red 490
T 1050 850 '전원 양단에 A 모드로 병렬 연결하지 않음' 28 $red 690
Note '실제 전류계는 부담 전압, 전압계는 입력 저항 때문에 회로를 바꾼다. 저항·연속성 측정은 무전원에서 한다.'
Save

NewCanvas 'memory' '값의 표현과 R3 SRAM의 수명·예산' 'ATmega328P의 SRAM 2048바이트를 전역·힙·스택의 개념 영역으로 나눈 지도다.'
Box 130 210 580 130 '#E8F4F6' $blue;T 160 240 'uint16_t samples[100] → 200B' 29 $ink 530
Box 130 390 580 130 '#FFF4E0' $gold;T 160 420 'char text[32] → 32B (NUL 포함)' 29 $ink 530
Box 130 570 580 130 '#F4ECEE' $red;T 160 600 '상태 자료 24B → 합계 256B' 29 $ink 530
T 135 780 '남은 1792B 전체가 새 배열의 몫은 아니다.' 29 $red 670
Box 930 205 610 705 '#FFFFFF' $ink
Box 930 205 610 155 '#E8F4F6' $blue;T 960 225 '전역·static / 코어·통신 버퍼' 29 $ink 550;T 960 275 '프로그램 실행 중 지속' 27 $ink 540
Box 930 360 610 105 '#FFF4E0' $gold;T 960 385 '힙: 동적 요청과 해제' 29 $ink 540
A 1240 475 1240 555 $gold;T 1350 490 '여유 감소' 25 $muted 340
T 1030 590 '공유 여유 영역' 31 $muted 480
A 1240 710 1240 635 $red
Box 930 735 610 175 '#F9EBEE' $red;T 960 755 '스택: 호출 정보·지역 배열·ISR' 29 $ink 560;T 960 810 '최악의 동시 호출 깊이를 검토' 27 $ink 560
T 940 945 'Flash·EEPROM 여유로 SRAM을 대신하지 못한다.' 26 $ink 720
Note '지역 배열과 함수 호출 정보도 SRAM을 차지한다. 코어 버퍼와 스택은 왼쪽에 센 256B 밖의 추가 사용량이다.'
Save

NewCanvas 'bytes' '같은 수의 비트·바이트·문자 표현' '색은 자리의 역할을 구분한다. 비트·다중 바이트 수·문자열의 저장 및 전송 형식을 비교한다.'
T 110 200 '0x19 = 25' 38 $blue 600
$bits=@(0,0,0,1,1,0,0,1)
for($i=0;$i -lt 8;$i++){Box (150+130*$i) 310 120 100 '#E8F4F6' $blue;T (195+130*$i) 333 ([string]$bits[$i]) 42 $ink 80;T (165+130*$i) 440 ('bit'+(7-$i)) 25 $muted 120}
T 110 550 '바이트 두 개: 상위 0x19 + 하위 0x00' 32 $ink 1450
Box 150 625 430 115 '#E8F4F6' $blue;T 220 653 '0x19 × 256' 36 $ink 360
Box 630 625 430 115 '#FFF4E0' $gold;T 700 653 '0x00' 36 $ink 350
T 1130 650 '= 6400' 38 $blue 500
T 110 835 '문자열 "25" → ASCII 0x32, 0x35 (+ 저장 시 NUL)' 32 $red 1550
Note '이진 정수의 바이트열과 ASCII 문자열은 저장 값과 바이트 수가 다르다.'
Save

NewCanvas 'cooperative-time' '같은 loop에서 두 주기를 나누는 시간선' 'LED 판단은 500ms, 보고 판단은 1000ms마다 수행하는 이상 예다. 한 CPU에서 짧은 일을 차례로 처리한다.'
Frame 240 260 1350 530 '' '사건 / 상태'
T 1360 890 '시간 (ms)' 27 $ink 260
T 85 330 'LED' 30 $blue 130;T 85 545 '보고' 30 $red 130
for($i=0;$i -le 4;$i++){ $x=240+337.5*$i;T ($x-25) 825 ([string](500*$i)) 26 $ink 160;L $x 265 $x 790 $grid 2 }
Curve 240 280 1350 160 0 2000 0 1 @(@(0,0),@(500,0),@(500,1),@(1000,1),@(1000,0),@(1500,0),@(1500,1),@(2000,1),@(2000,0)) $blue
foreach($t in @(1000,2000)){ $x=240+$t/2000*1350;Box ($x-12) 550 24 90 '#C43E50' $red }
T 550 675 '1000ms: LED 처리 → 보고 처리' 31 $ink 900
T 300 920 '대기 함수가 loop를 길게 막으면 두 판단 모두 늦어질 수 있다.' 30 $red 1400
Note '파란 선은 LED의 논리 상태, 붉은 막대는 보고 작업 시점이다. 1000ms에서는 두 작업을 차례로 수행한다.'
Save

NewCanvas 'logic-thresholds' '5V 일반 GPIO 입력의 보장 구간과 미정 구간' 'ATmega328P 일반 입력의 Vcc=5V 조건. RESET·XTAL에는 별도 임계값이 있다.'
Box 250 330 390 190 '#E8F4F6' $blue;Box 640 330 390 190 '#FFF4E0' $gold;Box 1030 330 520 190 '#EAF5EE' $green
T 340 385 'LOW 보장' 36 $blue 300;T 710 385 '미정' 36 $gold 300;T 1145 385 'HIGH 보장' 36 $green 360
A 250 550 1580 550 $ink 4
foreach($p in @(@(250,'0'),@(640,'1.5'),@(1030,'3.0'),@(1550,'5.0'))){L $p[0] 540 $p[0] 565;T ($p[0]-28) 585 $p[1] 28 $ink 160}
T 1450 640 '입력 V' 28 $ink 220
T 480 245 'VIL(max)=0.3Vcc' 28 $blue 450;T 990 245 'VIH(min)=0.6Vcc' 28 $green 480
A 822 740 822 535 $gold;T 675 755 '2.2V: 어느 논리인지 보장하지 못함' 30 $gold 900
T 300 900 '미정 구간은 새로운 세 번째 논리값이 아니다.' 32 $ink 1370
Note 'LOW 상한 1.5V와 HIGH 하한 3.0V 사이에는 논리 판정 보장이 없는 입력 전압 구간이 있다.'
Save

NewCanvas 'pullup-bounce' '풀업 스위치의 전압과 디바운스의 두 시간선' '왼쪽은 스위치를 놓은 상태다. 오른쪽은 가정한 접점 바운스를 읽는 교육용 시간 자료다.'
T 200 210 '+5V' 32 $ink 200;VR 350 270 490 '내부 풀업 20~50kΩ';Dot 350 490 $blue;L 350 490 650 490;T 545 435 'D2' 32 $blue 180
L 350 490 350 625;Dot 350 625;Dot 350 755;L 350 625 405 715;L 350 755 350 820;Ground 350 820
T 120 690 '누르면 닫힘' 28 $ink 210;T 100 910 '놓음 HIGH / 누름 LOW' 30 $blue 600
Frame 880 300 740 210 '' 'D2 대 GND, 이상 0/5V'
T 1430 235 '시간 (ms)' 25 $muted 240
Curve 880 300 740 210 0 50 0 5 @(@(0,5),@(10,5),@(10,0),@(13,0),@(13,5),@(17,5),@(17,0),@(50,0)) $blue
Frame 880 710 740 110 '시간 (ms)' '안정 논리 (0/1)'
Curve 880 710 740 110 0 50 0 1 @(@(0,1),@(47,1),@(47,0),@(50,0)) $red
L 1131.6 530 1131.6 880 $gold 3;L 1575.6 530 1575.6 880 $red 3
T 1090 535 '17' 28 $gold 130;T 1530 535 '47' 28 $red 130;A 1140 625 1565 625 $gold;T 1190 580 '30ms 안정 확인' 27 $ink 390
Note '원시 D2는 17ms부터 LOW를 유지하고, 프로그램의 안정 논리는 30ms 뒤인 47ms에 LOW로 바뀐다.'
Save

NewCanvas 'ntc' '서미스터 분압과 비선형 온도 환산' 'NTC를 아래쪽에 둔 10kΩ 분압과 R0=10kΩ, T0=298.15K, B=3950K의 교육용 모델이다.'
T 160 205 '+5V' 32 $ink 200;VR 320 275 490 '고정 10kΩ';Dot 320 490 $blue;L 320 490 680 490;T 520 430 'A0 노드' 30 $blue 300
VR 320 490 800 'NTC R(T)';L 275 690 365 580 $red 4;Ground 320 800
T 110 885 '25°C: 10kΩ → 2.5V' 29 $ink 650;T 110 935 '약 41.46°C: 5kΩ → 1.667V' 28 $red 700
Frame 960 285 640 530 '온도 (°C)' '저항 (kΩ)'
Ticks 960 285 640 530 10 60 0 22 @(10,30,60) @(0,10,20)
$pts=@();for($v=10;$v -le 60;$v+=.5){$pts+=,@($v,(10*[Math]::Exp(3950*(1/($v+273.15)-1/298.15))))}
Curve 960 285 640 530 10 60 0 22 $pts $blue
Dot 1152 574.1 $blue 9;Dot 1362.7 694.5 $red 9
T 1180 525 '25°C, 10kΩ' 27 $blue 400;T 1200 720 '41.46°C, 5kΩ' 27 $red 430
Note '이 B 모델에서 저항이 10kΩ에서 5kΩ으로 줄면 역산 온도는 25°C에서 약 41.46°C로 오른다.'
Save

NewCanvas 'photodiode' '빛이 전하를 만들고 접합이 전류로 모으는 과정' '접합 부근의 전하 생성과 분리를 단순화한 원리도다. 감응도는 파장과 부품의 동작 조건에 따른다.'
Box 220 330 450 400 '#F7E7EB' $red;Box 670 330 180 400 '#F1F3F4' $muted;Box 850 330 450 400 '#E8F4F6' $blue
T 300 350 'P 영역' 36 $red 320;T 950 350 'N 영역' 36 $blue 320;T 680 750 '접합 부근' 27 $ink 250
A 740 215 740 440 $gold 7;T 820 220 '입사 빛' 30 $gold 400
Circle 735 515 24 '+' $red;Circle 790 560 24 '-' $blue
A 700 515 460 515 $red;A 825 560 1100 560 $blue
T 300 590 '정공 이동' 29 $red 310;T 990 620 '전자 이동' 29 $blue 310
T 360 850 '가정 감응도 0.5A/W × 광전력 10µW = 광전류 5µA' 32 $ink 1330
T 360 920 '광전류 → 전단의 전압 → ADC 코드 → 조건부 단위 환산' 28 $ink 1360
Note '빛의 파장별 전하 생성 효율이 감응도를 정한다. 광전력 W와 사람의 시감도를 반영한 조도 lux는 서로 다른 양이다.'
Save

NewCanvas 'mems' 'MEMS 질량의 변위를 차동 정전용량으로 읽는 원리' '이동 질량과 두 고정 전극의 개념 단면이다. 전극 간격 변화가 두 정전용량에 반대 효과를 만든다.'
foreach($offset in @(0,850)) {
  L (210+$offset) 330 (210+$offset) 720 $ink 8;L (760+$offset) 330 (760+$offset) 720 $ink 8
  $shift=0;if($offset -gt 0){$shift=90}
  Box (405+$offset+$shift) 360 150 330 '#E8F4F6' $blue
  Poly @(@((220+$offset),500),@((250+$offset),500),@((270+$offset),470),@((290+$offset),530),@((310+$offset),470),@((330+$offset),530),@((350+$offset),500),@((405+$offset+$shift),500)) $ink 3
  T (410+$offset+$shift) 600 '질량' 28 $blue 150
  T (245+$offset) 760 '왼쪽 C' 29 $ink 210;T (600+$offset) 760 '오른쪽 C' 29 $ink 220
}
T 280 220 '중앙 위치: 두 간격이 같음' 31 $ink 650;T 1100 220 '오른쪽으로 이동한 예' 31 $ink 600
A 1350 300 1510 300 $red;T 1140 850 '왼쪽 간격↑ → C↓' 29 $red 550;T 1140 900 '오른쪽 간격↓ → C↑' 29 $blue 560
Note '질량의 이동으로 두 전극 간격과 정전용량이 반대로 바뀐다. 세 축 출력은 센서에 고정된 좌표로 표현된다.'
Save

NewCanvas 'amplifier' '비반전 증폭기의 저항비와 출력 포화' '이득 3, 선형 출력 범위 0.1~4.8V를 가정한 이상 모델. 저항비가 기울기를, 출력 범위가 포화를 정한다.'
Poly @(@(400,300),@(400,700),@(720,500),@(400,300)) $ink 4
T 420 380 '+' 34 $ink 100;T 420 575 '-' 34 $ink 100
L 150 400 400 400;T 110 325 'Vin' 31 $blue 220
L 720 500 850 500;Dot 850 500 $red;T 745 420 'Vout' 30 $red 230
L 850 500 850 740;HR 340 850 740 'Rf 20kΩ';L 340 740 340 600;L 340 600 400 600;Dot 340 740
VR 340 740 940 'Rg 10kΩ';Ground 340 940
Frame 1040 325 620 490 'Vin (V)' 'Vout (V)'
Ticks 1040 325 620 490 0 2 0 6 @(0,1,2) @(0,3,4.8,6)
Curve 1040 325 620 490 0 2 0 6 @(@(0,0),@(2,6)) $blue 3
Curve 1040 325 620 490 0 2 0 6 @(@(0,.1),@(.033333,.1),@(1.6,4.8),@(2,4.8)) $red 6
T 1180 220 '파랑: 요구값 3Vin / 빨강: 제한 모델' 25 $ink 590
T 1060 930 '1.8V → 요구 5.4V → 상한 포화' 29 $red 650
T 110 215 '이득 = 1+Rf/Rg = 3' 31 $ink 740
Note '이 모델에서는 입력 1.6V 이상에서 출력 4.8V의 상한 포화가 이어진다.'
Save

NewCanvas 'bridge' '브리지의 두 큰 전압 사이에 생긴 작은 차이' '3.3V 여기, 왼쪽 350Ω/350Ω, 오른쪽 350Ω/350.7Ω인 무부하 계산이다.'
L 400 290 930 290;L 400 850 930 850;VR 400 290 545 '350Ω';VR 400 545 850 '350Ω';VR 930 290 545 '350Ω';VR 930 545 850 '350.7Ω'
Dot 400 545 $blue;Dot 930 545 $red;T 410 220 '+3.3V' 31 $ink 300;Ground 665 850;L 400 850 665 850
L 400 545 590 545;L 740 545 930 545;Circle 665 545 75 'ΔV' $green
T 175 565 'VL=1.650V' 29 $blue 300;T 980 550 'VR≈1.651648V' 29 $red 580
T 1120 300 'VR - VL ≈ 1.648mV' 32 $green 610
T 1110 390 '가정 이득 100 / 기준 2.5V' 29 $ink 600
T 1110 455 '출력 ≈ 2.6648V' 34 $green 600
T 1090 710 '작은 차동 전압 ≠ 낮은 공통모드 전압' 28 $ink 610
Note '350.7Ω이 있는 오른쪽 노드가 왼쪽보다 약 1.648mV 높다. 증폭 모델은 이 차이에 100을 곱하고 2.5V를 더한다.'
Save

NewCanvas 'rc-settling' 'RC의 관측 노드와 계단 입력 뒤 정착' '신호원→저항→출력 노드, 커패시터는 출력 노드와 GND 사이에 연결된다. 이상 1차 회로다.'
L 120 470 280 470;HR 280 640 470 '10kΩ';L 640 470 800 470;Dot 640 470 $blue;Cap 640 470 780 '100nF';Ground 640 780
T 110 390 '입력 0→3.3V' 29 $ink 330;T 670 390 'ADC 노드' 30 $blue 280;T 165 860 'τ=RC=1ms' 32 $ink 600
Frame 1000 300 650 520 '시간 (ms)' '노드 전압 (V)'
Ticks 1000 300 650 520 0 8 0 3.3 @(0,5,8) @(0,1.65,3.3)
$pts=@();for($v=0;$v -le 8;$v+=.05){$pts+=,@($v,(3.3*(1-[Math]::Exp(-$v))))}
Curve 1000 300 650 520 0 8 0 3.3 $pts $blue
Curve 1000 300 650 520 0 8 0 3.3 @(@(0,3.3),@(8,3.3)) $muted 2
Dot 1406.25 303.5 $red 8;T 1170 480 '5τ: 잔차 약 22.2mV' 29 $red 530
T 1050 930 '반 LSB 목표: 약 7.62τ 초과' 29 $ink 620
Note '커패시터가 저항을 통해 충전되어 출력 노드가 3.3V에 점차 접근한다. 같은 RC가 저역통과 특성과 정착 시간을 정한다.'
Save

NewCanvas 'calibration' '두 점으로 만든 직선과 독립 검증점의 잔차' '합성 자료: (100,0), (900,100)으로 y=0.125x-12.5를 만들고 새 기준 50에서 x=520을 얻었다.'
Frame 210 280 1040 590 '' '환산 단위 y'
T 1320 895 '원시 코드 x' 26 $ink 300
Ticks 210 280 1040 590 100 900 0 100 @() @(0,50,100)
Curve 210 280 1040 590 100 900 0 100 @(@(100,0),@(900,100)) $blue
Dot 210 870 $blue 11;Dot 1250 280 $blue 11
Dot 756 560.25 $red 10;Dot 756 575 $green 10
T 235 890 '100' 27 $ink 150;T 1140 890 '900' 27 $ink 150
T 250 790 '(100,0)' 28 $blue 300;T 1050 215 '(900,100)' 28 $blue 350
A 790 565 1330 565 $red
T 1340 430 'x=520' 34 $ink 360
T 1340 500 '예측 52.5' 32 $red 370;T 1340 570 '독립 기준 50.0' 29 $green 390
T 1340 685 '잔차 +2.5' 35 $red 370
T 350 950 '직선을 만든 두 점의 잔차 0은 독립 정확도 증거가 아니다.' 29 $ink 1380
Note 'x=520의 직선 예측 52.5와 새 기준 50.0 사이의 차이가 +2.5 잔차다.'
Save

NewCanvas 'average-window' '평균값에 섞인 네 표본의 나이' 'Ts=20ms, 최근 네 코드가 20·20·20·40인 균일 표본의 예다. 첫 새 값 40을 현재 0ms에 넣었다.'
Frame 260 300 1200 450 '상대 시각 (ms)' '원시 코드'
Ticks 260 300 1200 450 -60 0 0 40 @(-60,-40,-20,0) @(0,20,40)
foreach($v in @(@(-60,20),@(-40,20),@(-20,20),@(0,40))){$px=260+($v[0]+60)/60*1200;$py=750-$v[1]/40*450;L $px 750 $px $py $blue 4;Dot $px $py $blue 11}
L 860 315 860 750 $red 3;T 725 200 '창의 중심: 현재보다 30ms 전' 31 $red 900
T 365 875 '합 100 / 4 = 평균 25' 37 $blue 900
T 360 940 '끝점 사이 60ms, 중심 지연 30ms는 서로 다른 양이다.' 29 $ink 1300
Note '최근 네 표본의 평균 25에는 이전 값 20 세 개가 포함된다. 현재점부터 가장 오래된 점까지의 폭은 60ms다.'
Save

NewCanvas 'adc-stair' '10비트 ADC 내림 모델의 한 구간 확대' 'Vref=5000mV, q=5000/1024=4.8828125mV. 실제 R3 전이점에는 오프셋·이득·비선형 오차가 더해진다.'
Frame 240 280 1350 580 '입력 (mV)' '출력 코드'
$q=5000/1024;$pts=@()
for($k=202;$k -le 206;$k++){$pts+=,@(($k*$q),$k);$pts+=,@((($k+1)*$q),$k)}
Curve 240 280 1350 580 (202*$q) (207*$q) 201.5 207 $pts $blue 6
Ticks 240 280 1350 580 (202*$q) (207*$q) 201.5 207 @(986.328,996.094,1000.977,1010.742) @(202,204,206)
$left=240+2/5*1350;$right=240+3/5*1350;$level=860-(204-201.5)/5.5*580
Dot $left $level $blue 9;Circle $right $level 9 '' $blue
$vx=240+(1000-202*$q)/(5*$q)*1350
A $vx 380 $vx ($level-15) $red;T 1000 320 '1000mV → 코드 204' 33 $red 650
T 375 950 '코드 204의 구간: 996.094mV ≤ Vin < 1000.977mV' 30 $ink 1300
Note '닫힌 점은 왼쪽 경계를 포함하고 빈 점은 오른쪽 경계를 제외한다. 같은 구간의 입력은 같은 정수 코드로 묶인다.'
Save

NewCanvas 'sample-hold' '샘플·홀드의 스위치와 전하 이동' '100kΩ·14pF 외부 저항만의 모델, τ=1.4µs. 12µs에 스위치를 여는 시각은 교육용 가정이다.'
L 130 330 210 330;HR 210 560 330 '신호원 100kΩ';L 560 330 700 330;Dot 700 330;Dot 860 330;L 700 330 840 275
L 860 330 1180 330;Dot 1050 330 $red;Cap 1050 330 500 'S/H 14pF';Ground 1050 500
T 115 235 'Vin 0→5V' 30 $blue 430;T 690 220 '획득: 닫힘 / 유지: 열림' 30 $ink 750;T 1300 350 '붙잡은 전압으로' 28 $red 400;T 1300 400 'SAR 비교 진행' 28 $red 400
Frame 240 660 1350 240 '시간 (µs)' '커패시터 전압 (V)'
Ticks 240 660 1350 240 0 18 0 5 @(0,6,12,18) @(0,2.5,5)
$pts=@();for($t=0;$t -le 18;$t+=.1){$effective=[Math]::Min($t,12);$pts+=,@($t,(5*(1-[Math]::Exp(-$effective/1.4))))}
Curve 240 660 1350 240 0 18 0 5 $pts $red
L 1140 645 1140 900 $muted 3;T 1170 590 '12µs: 스위치 열림 → 유지' 28 $ink 530
Note '스위치가 닫힌 동안 전하가 이동하고 열린 뒤에는 붙잡은 전압으로 비교를 이어간다. 곡선은 외부 저항만의 RC 모델이다.'
Save

NewCanvas 'alias' '다른 두 원파형이 같은 표본을 만드는 순간' 'V(t)=1.5+cos(2πft)V. f=20Hz·100Hz를 fs=80Hz, Ts=12.5ms로 관찰한 이상 사례다.'
Frame 220 300 1350 530 '시간 (ms)' '입력 전압 (V)'
Ticks 220 300 1350 530 0 50 .5 2.5 @(0,12.5,25,37.5,50) @(.5,1.5,2.5)
$slow=@();$fast=@();for($ms=0;$ms -le 50;$ms+=.1){$slow+=,@($ms,(1.5+[Math]::Cos(2*[Math]::PI*20*$ms/1000)));$fast+=,@($ms,(1.5+[Math]::Cos(2*[Math]::PI*100*$ms/1000)))}
Curve 220 300 1350 530 0 50 .5 2.5 $fast $gold 3;Curve 220 300 1350 530 0 50 .5 2.5 $slow $blue 5
foreach($ms in @(0,12.5,25,37.5,50)){$value=1.5+[Math]::Cos(2*[Math]::PI*20*$ms/1000);$px=220+$ms/50*1350;$py=830-($value-.5)/2*530;Dot $px $py $ink 10;L $px 300 $px 830 $muted 1}
T 260 200 '파랑 20Hz   황토색 100Hz   검은 점 공통 표본' 29 $ink 1300
T 295 940 '표본만으로는 둘을 구별하지 못한다. 사후 평균은 잃은 정보를 만들지 못한다.' 29 $red 1440
Note '두 연속 곡선이 같은 표본 다섯 점을 통과한다. 입력 대역 제한과 표본 주파수는 ADC 앞에서 구별 정보를 보존하는 조건이다.'
Save

NewCanvas 'timer' '1ms 비교 사건에서 2ms 출력 주기로' '16MHz/64=250kHz, 틱 4µs. CTC에서 0~249의 250틱마다 비교 사건이 생긴다는 교육용 예다.'
Frame 260 280 1300 260 '' '카운터 (0~249)'
$pts=@();for($us=0;$us -le 4000;$us+=4){$count=([Math]::Floor($us/4))%250;$pts+=,@($us,$count);if($us -lt 4000){$pts+=,@(($us+4),$count)}}
Curve 260 280 1300 260 0 4000 0 249 $pts $blue 2
foreach($ms in @(1,2,3,4)){$px=260+$ms/4*1300;L $px 570 $px 635 $red 5;Dot $px 570 $red 8}
T 95 575 '비교' 29 $red 145
Frame 260 730 1300 125 '시간 (ms)' '핀 상태 (이상 0/1)'
Curve 260 730 1300 125 0 4 0 1 @(@(0,0),@(1,0),@(1,1),@(2,1),@(2,0),@(3,0),@(3,1),@(4,1),@(4,0)) $red
Ticks 260 730 1300 125 0 4 0 1 @(0,1,2,3,4) @(0,1)
T 600 195 '비교 사건 간격 1ms (1000회/초)' 31 $blue 1100
T 430 940 '상승 1ms → 다음 상승 3ms: 출력 주기 2ms = 500Hz' 30 $red 1310
Note '카운터가 250틱마다 0으로 돌아가 비교 사건을 만든다. 핀을 매번 반전하면 상승과 하강 두 사건이 한 주기를 이룬다.'
Save

NewCanvas 'capture' '입력 에지에서 저장되는 Timer1 캡처값' 'R3 D8=ICP1, 분주 8, 틱 0.5µs의 한 순환 미만 사례다. 파형은 0/5V의 독립 교육용 입력이다.'
Frame 260 285 1300 220 '' 'D8 대 GND (V)'
Curve 260 285 1300 220 0 1200 0 5 @(@(0,0),@(0,5),@(1000,5),@(1000,0),@(1200,0)) $blue
T 600 195 '상승 캡처 65000' 31 $blue 500;T 1120 195 '하강 캡처 1464' 31 $red 620
L 260 550 260 800 $blue 3;L 1343.33 575 1343.33 800 $red 3
T 450 610 '268µs 뒤: 65535 → 0 순환' 29 $gold 800
A 260 835 1343.33 835 $green;T 480 865 '2000틱 × 0.5µs = HIGH 1000µs' 34 $green 1080
T 450 715 '65536 - 65000 + 1464 = 2000틱' 32 $ink 1100
Ticks 260 285 1300 220 0 1200 0 5 @(0,1000,1200) @(0,5)
T 1360 540 '시간 (µs)' 26 $ink 300
Note 'ICR1은 최근 캡처값 하나를 저장한다. 새 캡처가 발생하면 이전 저장값을 덮는다.'
Save

NewCanvas 'pwm-rc-dac' 'PWM 핀·RC 노드·DAC 출력에서 보는 다른 파형' '교육용 해석값이다. R3 PWM D9는 0/5V, D=128/255, T=2.04ms. RC는 4.7kΩ·10µF 정상 반복 상태다.' 1430
Frame 230 270 980 190 '' 'D9 PWM 전압 (V)'
$duty=128/255;$period=2.04;$tau=47;$pwm=@()
for($i=0;$i -lt 2;$i++){$t=$i*$period;$pwm+=,@($t,0);$pwm+=,@($t,5);$pwm+=,@(($t+$period*$duty),5);$pwm+=,@(($t+$period*$duty),0);$pwm+=,@(($t+$period),0)}
Curve 230 270 980 190 0 4.08 0 5 $pwm $blue;Ticks 230 270 980 190 0 4.08 0 5 @(0,2.04,4.08) @(0,5)
T 1320 300 '핀은 두 레벨을 오간다.' 28 $blue 420
Frame 230 635 980 170 '' '저항 뒤 RC 노드 (V)'
$aa=[Math]::Exp(-$duty*$period/$tau);$bb=[Math]::Exp(-(1-$duty)*$period/$tau);$vmax=5*(1-$aa)/(1-$aa*$bb);$vmin=$bb*$vmax
$rc=@();for($t=0;$t -le 4.08;$t+=.01){$phase=$t%$period;if($phase -le $duty*$period){$v=5+($vmin-5)*[Math]::Exp(-$phase/$tau)}else{$v=$vmax*[Math]::Exp(-($phase-$duty*$period)/$tau)};$rc+=,@($t,$v)}
Curve 230 635 980 170 0 4.08 0 5 $rc $red;Ticks 230 635 980 170 0 4.08 0 5 @(0,2.04,4.08) @(0,5)
Frame 1360 655 330 150 '' 'RC 세로 확대'
Curve 1360 655 330 150 0 4.08 2.48 2.54 $rc $red
T 1315 845 'Vmax≈2.536929V' 25 $red 430;T 1315 890 'Vmin≈2.482677V' 25 $red 430
Frame 230 1010 980 180 '시간 (ms)' '이상 12비트 DAC 출력 (V)'
Curve 230 1010 980 180 0 4.08 0 3.3 @(@(0,0),@(1.02,0),@(1.02,.825),@(2.04,.825),@(2.04,1.65),@(3.06,1.65),@(3.06,2.475),@(4.08,2.475)) $green
Ticks 230 1010 980 180 0 4.08 0 3.3 @(0,2.04,4.08) @(0,1.65,3.3)
T 1320 1040 '코드 0→1024→2048→3072' 25 $green 430;T 1320 1100 '기준 3.3V, 분모 4096' 26 $ink 430
T 1315 1220 'R3에는 외부 출력 DAC가 없다.' 26 $red 440
Note 'RC 정상 반복에서 평균 약 2.509804V 주위에 약 54.252mV 리플이 남는다. DAC는 코드 갱신 사이에 레벨을 유지한다.'
Save

NewCanvas 'flyback' '저측 코일의 ON 경로와 OFF 재순환 고리' '다이오드 캐소드는 코일 높은 쪽, 애노드는 드레인 쪽이다. 스위치는 MOSFET 동작을 이상화한 기호다.'
foreach($off in @(0,850)){
  $x=360+$off;$right=690+$off
  L (150+$off) 300 $right 300;L (150+$off) 300 (150+$off) 850;L (150+$off) 850 $x 850;Circle (150+$off) 595 58 '5V'
  Coil $x 300 565;Dot $x 565;L $x 565 $right 565;L $right 300 $right 410;L $right 480 $right 565
  Poly @(@(($right-28),480),@(($right+28),480),@($right,410),@(($right-28),480)) $ink 4;L ($right-38) 410 ($right+38) 410
  T ($right+50) 375 'K' 28 $ink 90;T ($right+50) 480 'A' 28 $ink 90
  DrawSwitch $x 565 850 ($off -eq 0) $ink;Ground $x 850
  T (220+$off) 900 'K: 캐소드 / A: 애노드' 28 $ink 520
}
T 185 190 'ON: 전원 → 코일 → 스위치' 31 $blue 690
T 1030 190 'OFF: 코일 → 다이오드 → 코일' 30 $red 690
A 275 340 275 510 $blue;A 420 730 420 810 $blue
A 1260 565 1490 565 $red;A 1560 540 1560 340 $red;A 1460 270 1260 270 $red
A 1125 340 1125 510 $red
T 1280 650 "코일 전류는`n기존 방향을 유지" 28 $red 430
Note 'K를 전원 쪽에 두어 ON 때 역바이어스가 걸리고 OFF 뒤 전류는 다이오드 고리로 이어진다. 역접속은 ON 때 단락 위험을 만든다.'
Save

NewCanvas 'hbridge' 'H브리지의 대각 구동과 제동 전류 경로' 'DRV8833의 한 채널 정상 입력 관계를 이상 스위치로 나타냈다. IN1/IN2=10, 01, 11을 비교한다.'
foreach($i in 0..2){
  $off=$i*560;$left=180+$off;$right=500+$off;$mid=340+$off
  $lu=$i -eq 0;$ru=$i -eq 1;$ll=$i -ge 1;$rl=($i -eq 0 -or $i -eq 2)
  L $left 300 $right 300;L $left 830 $right 830
  DrawSwitch $left 300 500 $lu $(if($lu){$green}else{$ink});DrawSwitch $right 300 500 $ru $(if($ru){$green}else{$ink})
  L $left 500 $left 620;L $right 500 $right 620;L $left 560 $right 560;Circle $mid 560 52 'M'
  DrawSwitch $left 620 830 $ll $(if($ll){$green}else{$ink});DrawSwitch $right 620 830 $rl $(if($rl){$green}else{$ink})
  T ($left-40) 245 'VM' 27 $ink 200;Ground $mid 830;L $left 830 $mid 830
  T ($left-65) 360 'Q1' 25 $ink 95;T ($right+45) 360 'Q3' 25 $ink 100
  T ($left-65) 680 'Q2' 25 $ink 95;T ($right+45) 680 'Q4' 25 $ink 100
}
T 170 180 '10 정방향' 32 $blue 450;T 730 180 '01 역방향' 32 $red 450;T 1290 180 '11 제동' 32 $green 450
A 90 350 90 470 $blue;A 270 490 430 490 $blue;A 530 675 530 780 $blue
A 1090 350 1090 470 $red;A 1010 490 850 490 $red;A 650 675 650 780 $red
A 1390 490 1550 490 $green;A 1650 675 1650 780 $green;A 1590 875 1350 875 $green;A 1220 780 1220 675 $green
T 170 930 'Q1+Q4 닫힘' 28 $blue 430;T 730 930 'Q3+Q2 닫힘' 28 $red 430;T 1290 930 'Q2+Q4 닫힘, VM 차단' 27 $green 470
Note 'Q1·Q2 또는 Q3·Q4가 동시에 도통하면 전원과 GND 사이에 관통 경로가 생긴다. 각 그림은 이상 스위치 상태를 나타낸다.'
Save

NewCanvas 'power-budget' 'USB 제어 전원과 외부 모터 전원의 예산' '전원 양극은 합치지 않는다. GND 기준을 공유하더라도 모터 전류의 귀환은 제어기 쪽을 통과시키지 않는다.'
L 150 300 700 300 $blue 5;L 150 300 150 850;Circle 150 580 60 '5V' $blue;T 80 210 'USB 쪽' 32 $blue 350
Box 400 420 300 250 '#E8F4F6' $blue;T 435 485 'R3 제어기' 32 $ink 270;T 435 545 '가정 0.06A' 29 $blue 270
L 550 300 550 420 $blue;L 550 670 550 850 $blue;L 150 850 550 850 $blue 5
L 960 300 1280 300 $gold 7;L 960 300 960 850;Circle 960 580 60 '5V' $gold;T 1010 210 '외부 전원' 32 $gold 550
Box 1130 420 300 280 '#FFF4E0' $gold;T 1160 455 '2채널 드라이버' 29 $ink 260;T 1160 510 '논리 입력 / VM' 26 $ink 260
L 1280 300 1280 420 $gold 7;L 1280 700 1280 850 $gold 7;L 960 850 1280 850 $gold 7
L 550 850 960 850 $muted 3;Dot 550 850 $muted;Dot 960 850 $muted;Ground 745 850;T 610 895 '공통 기준 GND' 29 $ink 430
$p=Pen $blue 4;$p.DashStyle=[Drawing.Drawing2D.DashStyle]::Dash;$p.CustomEndCap=[Drawing.Drawing2D.AdjustableArrowCap]::new(5,6);$g.DrawLine($p,700,500,1130,500);$p.Dispose()
T 710 665 '저전력 제어 신호' 25 $blue 400
L 1430 460 1470 460;L 1470 460 1470 330;L 1470 330 1610 330;L 1610 330 1610 355
L 1610 445 1610 470;L 1610 470 1540 470;L 1540 470 1540 520;L 1540 520 1430 520;Circle 1610 400 45 'M1'
L 1430 580 1500 580;L 1500 580 1500 605;L 1500 605 1610 605;L 1610 695 1500 695;L 1500 695 1500 640;L 1500 640 1430 640;Circle 1610 650 45 'M2'
T 1480 780 '각 모터: 정상 0.18A' 24 $ink 310;T 1480 825 '기동·고착 가정 0.8A' 24 $red 310
T 1050 885 '드라이버·기타 부하 가정 0.04A' 25 $ink 700
T 1050 935 '외부 합: 정상 0.40A / 동시 기동 1.64A' 29 $red 700
L 775 275 835 335 $red 6;L 835 275 775 335 $red 6;T 700 345 '양극 미병합' 25 $red 280
Note '점선은 신호, 굵은 선은 외부 전력 경로다. 교차선에 점이 없으면 미접속이며 모든 전류는 교육용 가정이다.'
Save

NewCanvas 'servo' '위치 서보 안의 모터·기어·센서와 외부 명령' '내부 위치 피드백은 서보 안에서 닫힌다. 일반적인 세 선 신호만으로 실제 축 위치를 받는 것은 아니다.'
Box 470 240 1050 620 '#F5F9FA' $muted
Circle 665 480 75 'M' $blue;T 560 610 '작은 모터' 29 $blue 320
Circle 860 445 90 '' $ink;Circle 1010 490 65 '' $ink;Circle 1140 445 90 '' $ink
foreach($p in @(@(860,445,90),@(1010,490,65),@(1140,445,90))){for($a=0;$a -lt 360;$a+=45){$rad=$a*[Math]::PI/180;L ($p[0]+($p[2]-12)*[Math]::Cos($rad)) ($p[1]+($p[2]-12)*[Math]::Sin($rad)) ($p[0]+($p[2]+12)*[Math]::Cos($rad)) ($p[1]+($p[2]+12)*[Math]::Sin($rad)) $ink 5}}
L 740 480 780 480;L 1140 445 1140 300 $ink 8;L 1070 300 1310 300 $ink 15;T 1300 255 '출력 축·혼' 28 $ink 250
T 860 620 '감속 기어' 29 $ink 340
Box 1030 720 300 80 '#FFF4E0' $gold;T 1060 735 '위치 센서' 28 $ink 250;L 1140 535 1380 535 $gold 4;L 1380 535 1380 760 $gold 4;L 1380 760 1330 760 $gold 4
Box 510 725 320 80 '#E8F4F6' $blue;T 540 740 '내부 제어 회로' 27 $ink 280;A 1030 760 830 760 $gold;A 665 725 665 565 $blue
L 130 430 485 430 $red;L 485 430 485 760 $red;A 485 760 510 760 $red
T 90 350 '외부 신호선' 29 $red 370;T 90 510 '목표 폭 1500µs 등' 27 $red 380
T 520 910 '명령 폭 ≠ 실제 위치 ≠ 모터 전원 전류' 34 $red 1120
Note '위치형 서보의 개념 구조다. readMicroseconds는 저장한 명령 폭을 반환하며 실제 축 위치는 별도 센서로 관측한다.'
Save

NewCanvas 'feedback' '속도 피드백에서 돌아오는 양과 제어 항의 단위' '목표·측정은 rpm, 출력은 0~255 명령 단위다. 모터·엔코더는 전력·기계·관측 경로가 서로 다르다.'
T 90 260 '목표 r' 31 $blue 300;A 210 340 340 340 $blue;Circle 400 340 60 'Σ' $ink;T 350 255 '+' 30 $blue 100;T 350 405 '-' 30 $red 100
A 460 340 625 340 $blue;T 465 270 'e=r-y' 28 $blue 270
Box 625 270 350 150 '#E8F4F6' $blue;T 650 295 'P + I + D' 33 $ink 300;T 650 350 '0~255 제한' 27 $red 290
A 975 340 1110 340 $blue;T 1000 270 'u' 31 $blue 100
Box 1110 265 285 165 '#FFF4E0' $gold;T 1135 295 '전력 드라이버' 29 $ink 250;T 1135 350 '별도 전원' 27 $gold 250
A 1395 340 1495 340 $gold;Circle 1560 340 65 'M' $ink
L 1560 405 1560 650;A 1560 650 1150 650 $red;T 1260 690 '엔코더·시간 창' 28 $red 410
Box 800 590 350 120 '#F9EBEE' $red;T 825 610 '20상승/회전' 28 $ink 310;T 825 655 '계수 → rpm' 28 $red 300
L 800 650 400 650 $red;A 400 650 400 400 $red;T 475 580 '측정 y (유효성·시각 포함)' 27 $red 600
T 190 835 'P = Kp·e       I 증분 = Ki·e·dt       D = -Kd·Δy/dt' 32 $ink 1460
T 190 915 '측정이 무효이면 큰 오차로 처리하지 말고 정지 경로를 우선한다.' 29 $red 1440
Note '엔코더 계수가 rpm으로 환산되어 목표와 비교된다. 제어 명령은 전력 드라이버를 거쳐 모터에 전달된다.'
Save

NewCanvas 'stepper' '두 상 전류 벡터와 명령 위치의 한계' '이상 전단계 순서는 (+,+)→(-,+)→(-,-)→(+,-). 화살표는 각 단계의 두 상 전류 조합을 나타낸다.'
L 230 520 900 520 $muted 3;L 565 230 565 840 $muted 3
T 870 555 'A 전류' 28 $ink 250;T 585 230 'B 전류' 28 $ink 250
A 565 520 760 325 $blue 7;A 565 520 370 325 $red 7;A 565 520 370 715 $green 7;A 565 520 760 715 $gold 7
T 735 270 '1 (+,+)' 30 $blue 300;T 200 270 '2 (-,+)' 30 $red 300;T 200 745 '3 (-,-)' 30 $green 300;T 735 745 '4 (+,-)' 30 $gold 300
T 1090 270 '가정: 200전단계/회전' 32 $ink 620
T 1090 365 '1단계 = 1.8°' 34 $blue 600
T 1090 475 '16분할 → 3200명령/회전' 31 $ink 620
T 1090 575 '명령 분해능 ≠ 실제 각도 정확도' 29 $red 620
T 1090 715 '단계 누락·유격·원점 미확인 때' 28 $ink 620
T 1090 770 '누적 명령을 실측 위치로 쓰지 않음' 28 $red 630
Note '두 상 드라이버가 권선 전류의 부호·크기를 정한다. 권선은 별도 전력 경로로 구동하며 GPIO 직결에는 과전류 위험이 있다.'
Save

NewCanvas 'uart' '0x53을 보내는 UART 8N1 프레임과 관측 중앙' 'R3 D1 TX 대 GND의 이상 0/5V, 9600baud. 한 비트 Tb≈104.167µs이며 유휴는 HIGH다.'
Frame 200 380 1400 230 '' 'TX 전압 (V)'
$bits=@(0,1,1,0,0,1,0,1,0,1);$pts=@(@(-1,5),@(0,5))
for($i=0;$i -lt 10;$i++){$pts+=,@($i,($bits[$i]*5));$pts+=,@(($i+1),($bits[$i]*5))}
Curve 200 380 1400 230 -1 10 0 5 $pts $blue
T 125 365 '5' 27 $ink 70;T 125 595 '0' 27 $ink 70
for($i=0;$i -lt 10;$i++){
  $px=200+($i+1.5)/11*1400
  $label=if($i -eq 0){'시작'}elseif($i -eq 9){'정지'}else{'d'+($i-1)}
  T ($px-35) 240 $label 28 $ink 120;T ($px-12) 300 ([string]$bits[$i]) 34 $ink 80
  Dot $px (610-$bits[$i]*230) $red 7
}
T 200 240 '유휴' 28 $muted 100
L 327.27 625 327.27 680 $ink 2;T 305 640 '0' 25 $ink 100
T 1455 645 '1041.667µs' 25 $ink 260
A 327.27 730 1600 730 $green;T 690 755 '10비트 시간 ≈1.041667ms' 34 $green 820
T 235 880 '데이터 d0 중앙 1.5Tb≈156.25µs / 정지 중앙 9.5Tb≈989.583µs' 30 $red 1450
T 235 945 '0x53: 메모리 표기 01010011 → 전송 데이터 1,1,0,0,1,0,1,0' 29 $ink 1450
Note '붉은 점은 비트 중앙의 관측 위치다. 시작 LOW 뒤 LSB부터 데이터 8비트, 마지막 HIGH 정지 비트가 이어진다.'
Save

NewCanvas 'rx-buffer' 'UART 코어의 원형 버퍼와 앱의 줄 버퍼는 별개다' 'R3 AVR 코어 1.8.6의 RX 배열 64B 중 순환 경계 부근을 확대했다. 아래는 15-02의 line[8] 예다.'
T 130 205 '코어 RX: 다음 읽기 tail=60 / 다음 쓰기 head=2' 32 $blue 1500
$indices=@(60,61,62,63,0,1,2,3);$values=@('U','=','1','2','8','LF','','')
for($i=0;$i -lt 8;$i++){
  $x=150+185*$i;$fill=if($i -lt 6){'#E8F4F6'}else{'#FFFFFF'}
  Box $x 340 170 110 $fill $blue;T ($x+55) 365 $values[$i] 34 $ink 110;T ($x+65) 470 ([string]$indices[$i]) 27 $muted 110
}
A 190 275 230 330 $red;T 125 270 'tail' 25 $red 130
A 1340 275 1340 330 $gold;T 1295 230 'head' 27 $gold 170
T 300 560 '(2 - 60 + 64) mod 64 = 미처리 6바이트' 32 $ink 1300
T 130 660 '앱 line[8]: LF를 만나 파싱, NUL은 문자열 끝 저장 규칙' 31 $red 1530
$app=@('U','=','1','2','8','NUL','','')
for($i=0;$i -lt 8;$i++){$x=150+185*$i;Box $x 750 170 105 '#FFF4E0' $gold;T ($x+45) 775 $app[$i] 31 $ink 125;T ($x+65) 875 ([string]$i) 26 $muted 110}
Note '코어 링 버퍼는 한 칸을 남겨 가득 참/빈 상태를 구별한다. LF는 선로 메시지 경계이며 NUL은 별도의 메모리 종결자다.'
Save

NewCanvas 'i2c-open-drain' '오픈드레인의 공유 LOW와 풀업의 RC 상승' '왼쪽은 target만 LOW를 유지한 상태, 오른쪽은 모두 놓은 뒤의 상승이다. 3.3V·4.7kΩ·200pF 가정이다.'
T 250 195 '+3.3V' 31 $ink 300;VR 400 255 450 'Rp 4.7kΩ';L 200 450 800 450;Dot 400 450 $blue
L 200 450 200 570;DrawSwitch 200 570 820 $false;Ground 200 820
L 590 450 590 570;DrawSwitch 590 570 820 $true;Ground 590 820
Cap 800 450 820 'Cb';Ground 800 820
T 100 900 'controller 해제' 27 $ink 330;T 510 900 'target LOW' 28 $red 330
T 250 510 "하나라도 당기면`nSDA LOW" 28 $red 320
Frame 1100 340 570 460 '해제 뒤 시간 (ns)' 'SDA 전압 (V)'
Ticks 1100 340 570 460 0 2000 0 3.3 @(0,1000,2000) @(0,.99,2.31,3.3)
$pts=@();for($ns=0;$ns -le 2000;$ns+=10){$pts+=,@($ns,(3.3*(1-[Math]::Exp(-$ns/940))))}
Curve 1100 340 570 460 0 2000 0 3.3 $pts $blue
T 1110 230 'τ=RpCb=940ns' 31 $ink 600
T 1090 920 '30→70% 상승 ≈796.46ns' 30 $red 650
Note '모든 장치가 놓으면 풀업이 배선 용량을 충전한다. 하나라도 LOW를 유지하면 선 전압은 LOW에 머문다.'
Save

NewCanvas 'i2c-transaction' '반복 START로 이어지는 TMP102 설정 읽기' '주소는 7비트 0x48, 선로 쓰기/읽기 바이트는 0x90/0x91이다. 아래 확대는 R3 쪽 이상 0/5V 시간도다.' 1370
$names=@('주소 + W','포인터','주소 + R','상위 데이터','하위 데이터');$vals=@('0x90','0x01','0x91','0x60','0xA0');$responses=@('target ACK','target ACK','target ACK','controller ACK','controller NACK')
for($i=0;$i -lt 5;$i++){
  $x=125+320*$i;$fill=if($i -lt 3){'#E8F4F6'}else{'#FFF4E0'}
  Box $x 260 280 115 $fill $ink;T ($x+25) 205 $names[$i] 28 $ink 270;T ($x+65) 285 $vals[$i] 35 $ink 240
  T ($x+10) 400 $responses[$i] 24 $red 290
}
T 75 445 'S' 37 $blue 100;T 735 440 'Sr' 30 $blue 120;T 1730 445 'P' 37 $blue 100
T 220 485 '9클록 + 9클록 + 9클록 + 9클록 + 9클록 = 45클록' 31 $ink 1470
Frame 230 665 1390 140 '' 'SCL (이상 0/5V)'
$clock=@(@(-.8,5),@(0,5),@(0,0))
for($i=0;$i -lt 9;$i++){$clock+=,@(($i+.5),0);$clock+=,@(($i+.5),5);$clock+=,@(($i+1),5);$clock+=,@(($i+1),0)}
Curve 230 665 1390 140 -.8 9 0 5 $clock $blue
Frame 230 970 1390 140 '' 'SDA: 주소 10010000 + ACK 0'
$data=@(1,0,0,1,0,0,0,0,0);$sda=@(@(-.8,5),@(-.5,5),@(-.5,0),@(.1,0))
$previous=0
for($i=0;$i -lt 9;$i++){$sda+=,@(($i+.1),$previous);$sda+=,@(($i+.1),($data[$i]*5));$sda+=,@(($i+1),($data[$i]*5));$previous=$data[$i]*5;$cx=230+($i+.75+.8)/9.8*1390;T ($cx-13) 850 ([string]$data[$i]) 30 $(if($i -eq 8){$red}else{$ink}) 80}
Curve 230 970 1390 140 -.8 9 0 5 $sda $red
T 700 580 'START: SCL HIGH 중 SDA 하강' 27 $blue 900
T 1300 1145 '슬롯 (10µs/칸)' 26 $ink 450
T 1260 1200 '9번째: 송신 해제 / 수신 LOW' 27 $red 480
T 320 1240 '일반 데이터는 SCL HIGH 동안 안정, 변경은 LOW 구간에 둔다.' 30 $ink 1400
Note '0x60A0는 교육용 설정 바이트다. 각 ACK는 다음 단계 수락을 나타내며 마지막 controller NACK는 읽기의 정상 종료다.'
Save

NewCanvas 'tmp102-bits' 'TMP102의 두 바이트에서 부호 있는 온도까지' '일반 EM0의 E7 00을 상위 바이트부터 결합한다. 파랑 12비트가 온도 코드, 회색 4비트는 이 모드의 하위 자리다.'
T 230 205 '상위 바이트 0xE7' 33 $blue 600;T 1010 205 '하위 바이트 0x00' 33 $blue 600
$bits=@(1,1,1,0,0,1,1,1,0,0,0,0,0,0,0,0)
for($i=0;$i -lt 16;$i++){
  $x=130+95*$i;$fill=if($i -eq 0){'#F9EBEE'}elseif($i -lt 12){'#E8F4F6'}else{'#F0F2F3'}
  Box $x 330 88 100 $fill $ink;T ($x+29) 355 ([string]$bits[$i]) 37 $ink 70;T ($x+24) 455 ([string](15-$i)) 24 $muted 85
}
T 130 535 'bit15: 부호' 30 $red 460
T 300 650 '0xE700 >> 4 = 0xE70 = 3696' 36 $blue 1400
T 300 735 '3696 ≥ 2048 → 3696 - 4096 = -400' 34 $red 1400
T 300 820 '-400 × 0.0625°C = -25°C' 37 $green 1400
T 300 930 'EM1은 3비트 이동·13비트 부호 해석: 같은 이동량을 복사하지 않음' 29 $ink 1400
Note '일반 모드 12비트의 음수 패턴은 4096을 빼 부호 있는 수로 환산한다. 코드 간격은 0.0625°C다.'
Save
