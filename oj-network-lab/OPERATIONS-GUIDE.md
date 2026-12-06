# 운영·원격 관리·장애 실습

이 버전은 브라우저 Worker에서 실행하는 교육용 네트워크 모델입니다. 아래 기능은 설정에 따라 실제 모델의 전달·접속·손실 결과를 바꿉니다. 실제 제조사 펌웨어·운영체제·암호화·무선 전파를 실행하거나 실제 장비와 통신하지 않습니다.

## 시작하기

**예제**의 15~20번에서 원격 관리, RSTP/LACP, QoS/TCP, DHCP relay/IPv6, 방화벽 이중화, PoE/무선을 엽니다. 기존 14개 예제와 교재 L01~L23은 유지합니다. 15번 예제의 관리자 가상 계정은 `admin / demo-network`, 조회 전용은 `observer / demo-read`입니다.

장비 선택 → **설정 → 운영과 서비스 → 운영 기능 설정**에서 원격 접속·스위치·QoS·주소·보안·이중화·감시·전원·무선·TCP 서버·백업을 하나씩 조정합니다. 상단 **운영 실습**은 선택 장비 설정과 예약 장애·방향별 링크 품질·설정 스냅샷·문제 제작·패킷 분석으로 연결합니다. 모바일에서는 모달 본문만 스크롤하며 Esc·완료로 닫습니다.

`lab ops help`는 지원 문법을, `lab ops status`는 현재 상태를 표시합니다. `lab cat /state/operations.json`, `lab cat /state/transport.json`, `lab cat /var/log/syslog.txt`도 사용할 수 있습니다. 새 `show` 명령은 모델 상태의 JSON 요약이며 제조사 출력 전체의 복제는 아닙니다.

## 단계별 실습

**예제/실습 안내 → 단계별 운영 학습** 또는 **운영 실습 → 단계별 운영 학습**에서 12개 과정·55개 단계를 순서대로 엽니다. 각 과정의 **실습 구성 열기**는 독립된 초기 구성을 만들고, 단계 이전/다음은 안내만 바꿉니다. 각 명령의 장비·원격 대상·기대 결과·힌트를 확인하고 **터미널에 넣기** 후 Enter로 직접 실행합니다. 현재 인증 프롬프트와 원격 대상을 확인하며, 열람 위치는 새로고침 시 초기화됩니다. 명령 전체와 준비된 조건은 [OPERATIONS-COURSE.md](OPERATIONS-COURSE.md)에 있습니다.

## 원격 접속

출발 PC와 대상 장비의 관리 IP·왕복 경로·서비스·방화벽 허용·가상 계정이 필요합니다. 기존 장비 선택은 직접 콘솔이며 원격 접속에는 네트워크가 필요합니다. 허브는 관리 서비스가 없습니다.

```text
ssh admin@192.0.2.1
ssh -p 2222 admin@192.0.2.1
telnet 192.0.2.1
```

SSH는 사용자@IPv4로 시작하고 Telnet은 login·Password 순서로 입력합니다. 비밀번호 입력은 터미널·명령 이력에서 숨깁니다. 접속 후 대상 프로필의 명령을 사용하며 `exit`/`logout` 또는 Ctrl+C로 종료합니다. 단절·차단으로 응답이 없으면 시간 초과로 출발 PC로 돌아갑니다. 관리 서비스의 허용 출발 CIDR·인터페이스·관리 접속 수(1~16)·유휴 만료(가상 10~3600초)를 적용합니다. 만료는 다음 접속/명령/상태 조회에서 정리합니다. TCP/IP 추적 슬롯과 관리 로그인 슬롯은 별개입니다.

SSH의 첫 가상 호스트 키는 자동 기록합니다. 키가 바뀌면 접속을 거부하며 확인 후 `lab known-hosts clear IPv4`로 초기화합니다. 키는 식별자이고 RSA·키 교환·암호문·서명·공개키 로그인·실제 SSH 와이어 프로토콜은 구현하지 않습니다. 중첩 SSH·포트 포워딩·에이전트 전달도 범위 밖입니다. Telnet은 평문 접속 방식의 교육 모델이며 캡처에 실제 비밀번호를 내보내지 않습니다.

가상 관리 계정은 장비당 8개, 권한은 admin/read입니다. read는 상태 조회만 가능하며 설정·백업·설정 파일 조회를 거부합니다. 이 계정은 WordPress 계정과 분리됩니다. **실제 비밀번호·SSH 키를 입력하지 마세요.** 가상 인증 값은 프로젝트 JSON·브라우저 초안·소유자 전용 서버 저장/개인정보 내보내기에 포함되며 암호화 보관 서비스가 아닙니다.

```text
lab user admin demo-network admin
lab management ssh on
lab management allow 192.0.2.0/24
lab management limit 4 300
```

IOS 학습 프로필은 `username 이름 privilege 15 secret 값`, `ip ssh version 2`, `crypto key generate rsa modulus 2048|3072|4096`, `line vty 시작 끝`, `login local`, `transport input ssh|telnet|none`, `exec-timeout 분 [초]`, `show ssh`, `show users`와 클라이언트 `ssh -l 사용자 IPv4`를 지원합니다. VTY 범위는 장비 전체 관리 세션 수로 단순화하며 라인별 별도 정책·AAA/RADIUS/TACACS+·실제 RSA 생성을 제공하지 않습니다.

## Windows 원격 관리

대상 Windows 호스트에 가상 계정을 만들고 WinRM 또는 RDP 모델을 켭니다. TCP 5985·3389 허용도 필요합니다. `Enable-PSRemoting`은 가상 WinRM과 5985 허용 규칙을 함께 켭니다.

```text
powershell
Enter-PSSession -ComputerName 192.0.2.20 -Credential admin
Get-NetIPAddress
Exit-PSSession
Invoke-Command -ComputerName 192.0.2.20 -Credential admin -ScriptBlock { Get-NetIPAddress }
Enter-PSSession -HostName 192.0.2.20 -UserName admin
```

ComputerName은 WinRM 모델, HostName은 SSH 모델입니다. ScriptBlock은 기존 지원 명령 하나만 허용하며 일반 PowerShell 코드·eval·중첩 블록·원격 임의 스크립트를 실행하지 않습니다. 대상의 PowerShell 명령이 반환한 조회 결과를 출발 터미널에 전달합니다. 실제 PSRP 객체 직렬화·Kerberos/NTLM·AD·HTTPS/인증서는 모델링하지 않습니다.

Windows에서 `mstsc /v:192.0.2.20`으로 RDP 교육 모델에 접속합니다. 가상 계정으로 인증하면 **원격 네트워크 관리** 모달에서 대상의 네트워크·방화벽을 조회하고 DNS를 변경합니다. 각 동작은 연결된 TCP 경로와 대상 권한을 사용합니다. 연결 종료 뒤에는 출발 PC의 설정으로 잘못 적용하지 않습니다. 전체 Windows 바탕화면·비트맵 전송·실제 RDP/NLA/TLS 구현은 아닙니다.

## 가상 파일 백업

```text
lab file backup /backup/before.json
lab file cat /backup/before.json
lab diff /backup/before.json /config/running.json
lab file delete /backup/old.json
lab file restore /backup/before.json
scp admin@192.0.2.1:/config/running.json /backup/router.json
scp /backup/router.json admin@192.0.2.1:/backup/router.json
sftp admin@192.0.2.1
```

백업 모달에서 현재 설정과 차이를 비교하고 필요 없는 가상 파일을 삭제할 수 있습니다. `lab cat`·`lab diff`와 기존 출력 도구도 저장된 백업 경로를 읽습니다.

SFTP에서는 `ls`, `get 원격경로 [로컬경로]`, `put 로컬경로 [원격경로]`, `bye`를 지원합니다. 관리자 인증이 필요하며 장비당 8개·파일당 UTF-8 24KB, 전체 프로젝트 250KB 한도를 적용합니다. 상위 경로 탐색과 예약 진단/설정 경로 쓰기는 거부합니다. 복원은 허용된 설정 키와 전체 프로젝트를 검증한 뒤 원자적으로 적용합니다. 하드웨어 재고는 복원 파일의 대상이 아니며 포트·참조가 맞아야 합니다. 파일은 재부팅 때 유지하고 시작 설정의 변경 여부와 분리합니다. 전송은 크기에 따른 모델 패킷을 사용하지만 실제 SCP/SFTP 바이너리·SSH 암호화·전체 TCP 재시도 스택은 아닙니다.

## 스위치와 QoS

- **RSTP**: VLAN별 루트·포트 역할·전달/차단을 계산해 데이터 경로에 적용합니다. 브리지 우선순위는 4096의 배수이며 변경 후 가상 300ms 수렴 구간을 둡니다. Edge 호스트 포트는 빠르게 전달하고 BPDU Guard 포트에 다른 브리지가 연결되면 차단합니다. `lab wait 400` 후와 수렴 중을 비교할 수 있습니다. 실제 BPDU 인코딩·Hello/MaxAge·proposal/agreement·MST·제조사별 타이머 전체는 제공하지 않습니다.
- **LACP**: 최대 4개 묶음, 번호 1~16, active/passive/on을 지원합니다. 상대 묶음·방식·VLAN/포트 구성·유효 속도가 맞는 구성원만 사용합니다. 흐름 해시로 한 구성원을 선택하며 한 흐름의 속도를 단순 합산하지 않습니다. 구성원 단절은 다른 구성원으로 바뀝니다. 제어 상태는 토폴로지로 계산하며 실제 LACPDU·주기 협상은 생략합니다.
- **QoS**: DSCP·TCP/UDP 포트 분류, priority/weighted/FIFO, 클래스별 큐·토큰 버킷 policing·shaping을 출구 포트에 적용합니다. 수신/송신 공유 버퍼 한도와 함께 동작합니다. 클래스 최대 4개, 포트당 대기 256프레임, 클래스당 버퍼 최대 1MiB입니다. 서비스·직렬화는 부분 ms를 누적하고 1ms 이내 작업을 묶어 높은 회선 속도를 불필요하게 1000pps로 제한하지 않습니다. 정밀 ASIC 큐·WRED/ECN·계층 QoS는 범위 밖입니다.

```text
lab stp rstp 32768
lab bundle 1 active eth0,eth1
lab qos priority
lab qos class voice shape 1
lab qos class default police 10
show spanning-tree
show etherchannel summary
show policy-map interface
```

STP/LACP는 스위치에서 지원합니다. IOS `spanning-tree mode rapid-pvst`, 인터페이스의 `channel-group 번호 mode active|passive|on`도 제공합니다. 실제 프로토콜 전체 호환이나 혼합 제조사 상호운용을 인증하지 않습니다.

## 주소·MTU·TCP

DHCP는 기존 DORA에 relay·풀 고갈·임대 수명·T1/T2·만료를 추가합니다. relay는 라우팅 가능한 Ethernet 포트의 서버 주소를 사용합니다. 서버의 임대 시간은 30~86400초입니다. 운영 설정이 있는 클라이언트는 만료 때 주소·해당 기본 경로를 해제하며 자동 갱신을 켜면 T1 유니캐스트·T2 브로드캐스트로 요청합니다. 기존 운영 설정 없는 프로젝트는 이전 임대 동작을 유지합니다. 모든 타이머는 가상 시간이며 유휴 예약만 남으면 자동 실행을 멈춥니다. `lab wait 가상ms`로 시간을 진행합니다. 전체 DHCP 옵션·중계 선택 정책·충돌 검사·재전송 타이머의 RFC 전체 구현은 아닙니다.

DNS는 A/AAAA/CNAME/MX/TXT·TTL(0~86400초)·NXDOMAIN/NODATA를 제공합니다. 이름 별칭은 같은 서버 내 최대 5단계만 따라가며 캐시 만료를 적용합니다. 기본 전송은 UDP이고 `dig +tcp [-t 유형] 이름 [@서버]`는 IPv4/IPv6 TCP 53의 SYN·SYN/ACK·질의·응답·FIN을 모델 패킷으로 실행합니다. 동일 DNS 서비스와 레코드를 사용하지만 방화벽은 UDP/TCP를 따로 판단합니다. 직접 dig는 기존 캐시만 보여 주지 않고 매번 지정 서버에 질의합니다. TCP 서버 소켓은 기존 세션 용량·기본 40개 안전 한도와 60초 수명을 공유하고, 클라이언트는 최대 3회 재시도·가상 9초 관측을 사용합니다. PCAP에 두 바이트 DNS 메시지 길이와 합성 헤더·체크섬을 넣습니다. 단일 질의의 부분 전송 모델이며 일반 TCP 스트림 분할/병합·연결 재사용·파이프라이닝·TC 자동 재질의·재귀 DNS·위임·DNSSEC·영역 전송은 제공하지 않습니다.

`?course=addressing`을 열고 모달을 닫아 아래를 한 줄씩 실행합니다. n1의 `dhclient eth0` 후 `dig +tcp web.ops @198.51.100.20`은 `web.ops. 60 IN A 198.51.100.20`을 반환합니다. n4에서 다음처럼 TCP 53만 차단하면 n1의 기본 UDP dig는 여전히 성공하지만 `+tcp`는 `DNS TCP 응답 시간 초과`입니다.

```text
nft add table inet filter
nft add chain inet filter input { type filter hook input priority 0; policy accept; }
nft add rule inet filter input tcp dport 53 drop
```

n4에서 `nft delete rule inet filter input handle 1`로 복구한 뒤 n1에서 동일 TCP 질의의 성공을 확인합니다. `lab fault dns n4 off`는 서비스 중지이며 새 TCP 연결은 `DNS Connection refused (TCP RST)`를 반환합니다. `lab fault dns n4 on`으로 복구합니다. 단순 응답 실패와 없는 이름의 `DNS NXDOMAIN`을 혼동하지 않습니다. IPv6 서버 전송은 `dig +tcp -t AAAA web.ops @2001:db8:20::20`으로 비교합니다.

IPv4는 출구 MTU에 따른 단편화, 목적지 재조립, DF/fragmentation-needed와 PMTU 캐시를 처리합니다. 재조립은 최대 32개 데이터그램·30초 수명이며 중복은 무시하고 겹치는 단편은 거부합니다. `ping -s 4000 IPv4`, `ping -M do -s 4000 IPv4`, `tracepath IPv4`로 비교합니다. 기존 HTTP TCP는 단순 모델이며 추가 `iperf3` TCP 부하에서는 바이트 오프셋·누적 ACK·수신 윈도·Reno 형태의 slow start/혼잡 회피·중복 ACK·RTO 재전송을 처리합니다.

```text
iperf3 -s
iperf3 -c 192.0.2.20 -n 32K
iperf3 -c 192.0.2.20 -n 16K -M 1460
iperf3 -c 192.0.2.20 -u -n 16K -l 512 -b 1M
lab traffic 192.0.2.20 32 200 1000 4 46
```

TCP 실험은 1~131072바이트, MSS 256~8960, 포트 1~65535, 재시도 최대 5회·가상 60초 관측입니다. UDP는 기존 512패킷 한도를 사용하며 iperf3 서버를 켜야 받습니다. `-n`의 K/M은 1024배, 이 모델의 `-b`도 같은 접미 배율입니다. TCP MSS는 `-M`, UDP 데이터그램 크기는 `-l`입니다. 미지원 옵션은 거부합니다. 실험 도구의 명령 부분집합이며 실제 iperf3 실행·커널 TCP 성능 측정이 아닙니다. SACK·CUBIC·정밀 RTT 알고리즘·모든 TCP 종료 예외·전체 애플리케이션 스트림은 구현하지 않습니다.

IPv6는 Linux PC·서버·라우터에서 Ethernet RA/RS·/64 SLAAC·간단한 DAD·주소/기본 경로 수명·직접 연결된 DHCPv6 주소/DNS 배포·input/output/forward 필터·TCP/HTTP·AAAA 조회를 지원합니다. `lab ipv6 slaac eth0`, `dhclient -6 eth0`, `curl -6 http://web.ops`를 사용합니다. DHCPv6만으로 기본 경로를 만들지 않습니다. 프리픽스 위임·DHCPv6 relay·완전한 메시지 상태 머신·Windows IPv6·nft IPv6 전체 문법은 범위 밖입니다. IPv6 필터 항목도 정책 설치 용량에 합산합니다.

## 이중화·스위치 보안·감시

VRRP 교육 모델은 장비당 IPv4 그룹 하나와 LAN Ethernet 인터페이스·가상 주소·우선순위·선점·업링크 감시를 제공합니다. 현재 연결 상태로 MASTER/BACKUP을 선정하며 장애 때 ARP를 갱신합니다. 고정된 실제 VRRP 광고/다운 타이머·전체 패킷 형식은 생략합니다. 상대 장비의 상태 인계를 켜면 활성 추적·NAT 항목을 새 장비의 용량까지 복사하고 기존 변환 주소의 응답도 수용합니다. 대기 패킷·TCP 종단 소켓·VPN 암호 상태는 인계하지 않습니다. 주·보조 정적 경로는 연결된 인터페이스 단절에 따라 선택하며 별도 IP SLA 탐침·클러스터/스택은 제공하지 않습니다.

Port Security는 포트별 새 MAC 제한·실행 중 sticky 학습을, DHCP Snooping은 신뢰 서버 포트와 임대 바인딩을, ARP 검사는 IP/MAC/포트/VLAN 일치를 적용합니다. 보안 바인딩은 최대 64개이며 실제 802.1X·RADIUS·모든 공격 방어를 재현하지 않습니다.

LLDP/CDP는 양쪽에서 기능을 켠 직접 연결 이웃을 계산합니다. SNMP는 UDP 161 경로·서비스·가상 사용자/인증 값을 검사하고 장비 이름·가상 uptime·포트 상태·큐/드롭 OID를 제공합니다. 실제 ASN.1·USM·authPriv 암호화·전체 MIB는 아닙니다. syslog는 UDP 514로 장애/드롭 등을 전달하고 수신 장비의 최근 100개만 유지합니다. 수신 장비에서 syslog 수신·NTP 시각 서버를 켜야 응답합니다. NTP 클라이언트 주소를 적용하면 한 번 동기화를 요청하며 이후 ntpdate로 재요청합니다. NTP는 UDP 123 질의로 로그 시계를 보정하며 사건 시계 자체를 바꾸지 않습니다.

## PoE와 무선

PoE 공급 포트별 한도(최대 100W)와 장비 전체 예산(최대 2000W)을 연결 순서가 아닌 설정된 공급 포트 순서로 할당합니다. 소비 역할은 AP·전화·카메라·일반 장비이며 입력 포트와 요구 전력을 지정합니다. 공급 부족·공급 장비/케이블 장애는 소비 장비의 전원·링크·실제 통신을 중지합니다. 전력 규격 협상·전압·선로 손실·SIP/RTSP·실제 전화/카메라 OS를 구현하지 않습니다.

AP는 스위치 역할과 무선 전용 Ethernet 모델 포트를 사용합니다. 클라이언트는 AP ID 또는 SSID, open/wpa2/wpa3 표시·가상 공유 키·VLAN이 맞아야 연결됩니다. 무선 전용 포트에 유선 케이블은 연결할 수 없습니다. 구성도에는 연관 관계를 점선으로 표시하고 전원 꺼진 장비를 흐리게 표시합니다. 가상 무선은 고정 54Mbps·2ms 전달 모델이며 802.11 프레임·RF·거리·채널 간섭·CSMA/CA·실제 WPA 암호화를 계산하지 않습니다.

## 장애·스냅샷·실습 제작·패킷 분석

예약 장애는 최대 32개·가상 1시간 안의 케이블/전원/HTTP/DNS/DHCP 중지·복구입니다. 저장 후 **실행 초기화 후 계획 시작**으로 적용합니다. 런타임 즉시 장애는 `lab fault power n3 off`처럼 실행합니다. 링크의 방향별 손실·지터·중복·재정렬 사양은 프로젝트 링크의 impairment로 저장하고 seed에 따라 재현합니다.

`lab checkpoint before`, `lab restore before`, `lab replay`는 설정 스냅샷을 저장할 때 실행 시간·캐시를 초기화한 뒤 기록을 시작하고, 기록된 명령/GUI 설정을 같은 seed·가상 시간으로 반복 재실행합니다. 스냅샷 8개·기록 50회/200KB이며 현재 실행에서만 보관합니다. 로그인 비밀번호 응답은 재현 기록에 넣지 않고 원격 대상에서 실행한 지원 명령을 기록합니다. 계정 생성 명령의 인수는 일반 명령 기록에 포함될 수 있습니다. 실시간 프로세스·암호화 세션·임의 시점의 전체 OS 상태를 되감는 기능은 아닙니다.

실습 문제는 최대 16개, 문제당 힌트 5개·검증 조건 12개입니다. 같은 ID로 조건을 추가합니다. ping/HTTP는 현재 구성과 장애 상태를 복제한 엔진에서 실제 패킷을 실행하며 링크·전원·STP 차단·활성 세션도 검사합니다. 본인 프로젝트에서 제작·저장·내보내며 공식 성적·학급 배정·변조 방지 채점은 제공하지 않습니다. 조건/예약이 참조하는 장비·링크를 삭제하려면 해당 계획을 먼저 정리합니다.

타임라인의 패킷 버튼은 최근 1000개 사건에서 같은 ID의 수신·전달·필터·주소 변환·QoS·드롭 근거를 순서대로 엽니다. PCAP은 최근 256개 프레임·snaplen 256바이트의 Ethernet 캡처 컨테이너를 생성합니다. Ethernet/VLAN/ARP/IPv4/IPv6/TCP/UDP/ICMP·일부 DNS/ND/RA 헤더와 체크섬을 합성합니다. SSH/VPN 등 암호화가 필요한 응용은 불투명한 합성 데이터이며 내부 비밀번호·VPN 평문을 외부 프레임에 싣지 않습니다. 모델 설명용 파일이므로 모든 응용을 Wireshark에서 실제 세션처럼 복호화·재조립할 수 있다는 뜻은 아닙니다.

## 자원과 호환성

서버는 로그인·권한·프로젝트 저장을 담당합니다. 패킷별 PHP 요청, OS 셸, 실제 SSH/RDP/SNMP 연결을 만들지 않습니다. 장비 20개·링크 40개·프로젝트 250KB·전체 사건 100000개·대기 사건 20000개와 기존 출력 예산을 유지합니다. 유휴 임대/주소 만료만 남으면 Worker 자동 진행을 멈춥니다. 선택 용량을 끈 일반 링크의 기본 송신 안전 대기는 서로 다른 패킷 크기를 일관되게 처리하도록 48KB 직렬화 작업량을 사용합니다. 선택 용량·QoS를 켜면 해당 버퍼·큐 한도를 적용합니다.

operations/lab가 없는 파일은 이전 기능을 유지하며 현재 엔진 버전으로 읽습니다. DB schema 1·프로젝트 schema 2를 유지합니다. 운영 설정·가상 파일·문제·예약 계획은 저장하지만 로그인 세션·호스트 키 기억·진행 중 패킷·측정·재현 기록은 저장하지 않습니다.

## 동작 기준 자료

- [Cisco SSH 설정](https://www.cisco.com/c/en/us/support/docs/security-vpn/secure-shell-ssh/4145-ssh.html), [OpenSSH 명령](https://man.openbsd.org/ssh.1), [PowerShell 원격 관리](https://learn.microsoft.com/en-us/powershell/module/microsoft.powershell.core/about/about_remote), [mstsc](https://learn.microsoft.com/en-us/windows-server/administration/windows-commands/mstsc)
- [Cisco STP 설명](https://www.cisco.com/c/en/us/td/docs/switches/lan/c9000/lyr2-fwd/stp/stp-configuration-guide/m-stp.html), [DHCP RFC 2131](https://www.rfc-editor.org/rfc/rfc2131.html), [IPv4 RFC 791](https://www.rfc-editor.org/rfc/rfc791.html), [TCP RFC 9293](https://www.rfc-editor.org/rfc/rfc9293.html)
- [SLAAC RFC 4862](https://www.rfc-editor.org/rfc/rfc4862.html), [DHCPv6 RFC 8415](https://www.rfc-editor.org/rfc/rfc8415.html), [IPv6 PMTU RFC 8201](https://www.rfc-editor.org/rfc/rfc8201.html), [VRRP RFC 5798](https://www.rfc-editor.org/rfc/rfc5798.html), [Wireshark 파일 안내](https://www.wireshark.org/docs/wsug_html/)

이는 명시한 부분 모델의 설계 참고 자료이며 RFC 전체 준수·상용 제품 성능·프로토콜 상호운용 인증을 주장하지 않습니다.
