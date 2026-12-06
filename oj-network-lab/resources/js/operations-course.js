import {scenario} from './scenarios.js?ver=2.0.0-rc.5';
import {validateProject} from './model.js?ver=2.0.0-rc.5';
import {configSnapshot} from './device-config.js?ver=2.0.0-rc.5';

// Learning content only. Commands use the existing engine and are never auto-run.
export const OPERATIONS_COURSES = [
  {
    "id": "ssh",
    "title": "01 · SSH로 라우터 관리",
    "scenario": "remote-ops",
    "goal": "관리 IP 도달성, 인증 프롬프트, 대상 CLI와 직접 콘솔의 차이를 익힙니다.",
    "steps": [
      {
        "title": "관리 IP까지 도달하기",
        "goal": "WIN-PC(n1)에서 R1의 관리 IP 192.0.2.1을 확인합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "ipconfig",
            "expect": "192.0.2.10"
          },
          {
            "node": "n1",
            "line": "ping 192.0.2.1",
            "expect": "Reply from"
          }
        ],
        "check": "PC는 192.0.2.10/24이고 R1에서 응답합니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "SSH 인증하기",
        "goal": "첫 명령 뒤 Password:가 나오면 가상 비밀번호를 입력합니다. 각 줄을 따로 실행하세요.",
        "commands": [
          {
            "node": "n1",
            "line": "ssh admin@192.0.2.1",
            "expect": "비밀번호 입력"
          },
          {
            "node": "n1",
            "line": "demo-network",
            "expect": "로그인 성공",
            "secret": true
          }
        ],
        "check": "관리자 admin의 프롬프트는 R1#입니다. 관찰자 observer는 R1>로 표시됩니다. 비밀번호는 출력·명령 이력에 남지 않습니다.",
        "hint": "Password:가 없으면 비밀번호를 입력하지 말고 서비스·주소·경로를 점검하세요."
      },
      {
        "title": "대상 라우터 조회하기",
        "goal": "선택 장비는 WIN-PC 그대로 두고 원격 R1의 IOS 명령을 실행합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "show ip interface brief",
            "expect": "192.0.2.1",
            "remote": "n3"
          },
          {
            "node": "n1",
            "line": "show ip route",
            "expect": "192.0.2.0",
            "remote": "n3"
          }
        ],
        "check": "R1의 인터페이스와 연결 경로가 나옵니다. Windows ipconfig 대신 대상의 IOS 명령을 사용합니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "연결 종료와 직접 콘솔 비교",
        "goal": "exit 후 PC 명령을 다시 실행합니다. R1을 직접 선택하면 네트워크가 필요 없는 콘솔입니다.",
        "commands": [
          {
            "node": "n1",
            "line": "exit",
            "expect": "세션을 종료",
            "remote": "n3"
          },
          {
            "node": "n1",
            "line": "ipconfig",
            "expect": "192.0.2.10"
          }
        ],
        "check": "프롬프트가 WIN-PC의 CMD로 돌아옵니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      }
    ]
  },
  {
    "id": "access",
    "title": "02 · 권한과 접속 제한",
    "scenario": "remote-ops",
    "goal": "조회 전용·관리자 권한과 허용 출발 주소, Telnet의 인증 순서를 비교합니다.",
    "steps": [
      {
        "title": "조회 전용 계정 접속",
        "goal": "observer / demo-read로 접속합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "ssh observer@192.0.2.1",
            "expect": "비밀번호 입력"
          },
          {
            "node": "n1",
            "line": "demo-read",
            "expect": "로그인 성공",
            "secret": true
          },
          {
            "node": "n1",
            "line": "show ip route",
            "expect": "192.0.2.0",
            "remote": "n3"
          }
        ],
        "check": "조회는 성공합니다. 이 계정은 WordPress 계정과 별개입니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "설정 변경 거부 확인",
        "goal": "읽기 계정으로 변경을 시도하고 종료합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "configure terminal",
            "expect": "읽기 전용",
            "remote": "n3"
          },
          {
            "node": "n1",
            "line": "exit",
            "expect": "세션을 종료",
            "remote": "n3"
          }
        ],
        "check": "읽기 전용 오류가 나오고 R1 설정은 바뀌지 않습니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "허용 출발 주소 복구",
        "goal": "R1 직접 콘솔에서 다른 망만 허용해 접속을 막은 뒤 현재 PC의 망을 허용합니다.",
        "commands": [
          {
            "node": "n3",
            "line": "lab management allow 198.51.100.0/24"
          },
          {
            "node": "n1",
            "line": "ssh admin@192.0.2.1",
            "expect": "접속 거부"
          },
          {
            "node": "n3",
            "line": "lab management allow 192.0.2.0/24"
          },
          {
            "node": "n1",
            "line": "ssh admin@192.0.2.1",
            "expect": "비밀번호 입력"
          },
          {
            "node": "n1",
            "line": "demo-network",
            "expect": "로그인 성공",
            "secret": true
          },
          {
            "node": "n1",
            "line": "exit",
            "expect": "세션을 종료",
            "remote": "n3"
          }
        ],
        "check": "처음에는 접속 거부, 허용 범위 수정 후에는 인증 성공입니다. 원격으로 잠겼을 때 직접 콘솔로 복구합니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "Telnet과 비교",
        "goal": "실습용 Telnet을 켜고 login: → Password: 순서로 입력한 뒤 다시 끕니다.",
        "commands": [
          {
            "node": "n3",
            "line": "lab management telnet on"
          },
          {
            "node": "n1",
            "line": "telnet 192.0.2.1",
            "expect": "사용자"
          },
          {
            "node": "n1",
            "line": "admin",
            "expect": "비밀번호",
            "reply": "username"
          },
          {
            "node": "n1",
            "line": "demo-network",
            "expect": "로그인 성공",
            "secret": true
          },
          {
            "node": "n1",
            "line": "exit",
            "expect": "세션을 종료",
            "remote": "n3"
          },
          {
            "node": "n3",
            "line": "lab management telnet off"
          }
        ],
        "check": "Telnet 인증 순서를 경험하고 SSH만 사용하는 상태로 마칩니다. 실제 비밀번호를 사용하지 않습니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      }
    ]
  },
  {
    "id": "backup",
    "title": "03 · 백업·비교·원격 복원",
    "scenario": "remote-ops",
    "goal": "변경 전 백업을 만들고 SSH 변경, SCP 왕복 전송, diff와 검증 복원을 수행합니다.",
    "steps": [
      {
        "title": "변경 전 설정 백업",
        "goal": "R1 직접 콘솔에서 관리자 모드로 들어가 백업합니다.",
        "commands": [
          {
            "node": "n3",
            "line": "enable"
          },
          {
            "node": "n3",
            "line": "lab file backup /backup/r1.json",
            "expect": "백업 저장"
          }
        ],
        "check": "R1에 /backup/r1.json이 생깁니다. 하드웨어 재고·패킷 실행 상태의 스냅샷은 아닙니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "SSH로 호스트 이름 변경",
        "goal": "WIN-PC에서 접속해 IOS 모드 순서대로 변경합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "ssh admin@192.0.2.1",
            "expect": "비밀번호 입력"
          },
          {
            "node": "n1",
            "line": "demo-network",
            "expect": "로그인 성공",
            "secret": true
          },
          {
            "node": "n1",
            "line": "enable",
            "remote": "n3"
          },
          {
            "node": "n1",
            "line": "configure terminal",
            "remote": "n3"
          },
          {
            "node": "n1",
            "line": "hostname R1-CHANGED",
            "remote": "n3"
          },
          {
            "node": "n1",
            "line": "end",
            "remote": "n3"
          },
          {
            "node": "n1",
            "line": "exit",
            "expect": "세션을 종료",
            "remote": "n3"
          }
        ],
        "check": "R1-CHANGED 이름을 확인합니다. PC의 이름은 바뀌지 않습니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "백업을 PC로 가져오기",
        "goal": "SCP 전송도 인증이 필요합니다. 전송이 끝나면 PC 프롬프트로 돌아옵니다.",
        "commands": [
          {
            "node": "n1",
            "line": "scp admin@192.0.2.1:/backup/r1.json /backup/r1.json",
            "expect": "비밀번호 입력"
          },
          {
            "node": "n1",
            "line": "demo-network",
            "expect": "전송 완료",
            "secret": true
          }
        ],
        "check": "PC 가상 파일에 라우터 백업을 보관합니다. 실제 PC 디스크나 서버 파일을 읽지 않습니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "복구용 파일 보내고 차이 보기",
        "goal": "PC의 백업을 R1의 다른 경로로 보내고 R1 직접 콘솔에서 현재 설정과 비교합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "scp /backup/r1.json admin@192.0.2.1:/backup/recovery.json",
            "expect": "비밀번호 입력"
          },
          {
            "node": "n1",
            "line": "demo-network",
            "expect": "전송 완료",
            "secret": true
          },
          {
            "node": "n3",
            "line": "lab diff /backup/recovery.json /config/running.json",
            "expect": "R1-CHANGED"
          }
        ],
        "check": "diff의 -/+ 줄에 이름 변경이 나타납니다. 라우터 백업을 PC 실행 설정과 비교하지 않습니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "검증 후 복원",
        "goal": "R1에서 백업을 복원하고 이름·통신을 다시 확인합니다.",
        "commands": [
          {
            "node": "n3",
            "line": "lab file restore /backup/recovery.json",
            "expect": "검증하고 적용"
          },
          {
            "node": "n3",
            "line": "lab diff /backup/recovery.json /config/running.json"
          },
          {
            "node": "n1",
            "line": "ping 192.0.2.1",
            "expect": "Reply from"
          }
        ],
        "check": "R1 이름으로 돌아오고 diff 차이가 사라집니다. 필요하면 copy running-config startup-config로 시작 설정에도 저장합니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "SFTP로 백업 목록과 개별 파일 확인",
        "goal": "SCP와 달리 SFTP는 인증 후 파일용 프롬프트에서 여러 동작을 이어서 수행합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "sftp admin@192.0.2.1",
            "expect": "비밀번호 입력"
          },
          {
            "node": "n1",
            "line": "demo-network",
            "secret": true,
            "expect": "로그인 성공"
          },
          {
            "node": "n1",
            "line": "ls",
            "remote": "n3",
            "expect": "/backup/r1.json"
          },
          {
            "node": "n1",
            "line": "get /backup/r1.json /backup/sftp-r1.json",
            "remote": "n3",
            "expect": "전송 완료"
          },
          {
            "node": "n1",
            "line": "bye",
            "remote": "n3",
            "expect": "세션을 종료"
          }
        ],
        "check": "sftp>에서 목록을 보고 백업을 가져온 뒤 PC 프롬프트로 돌아옵니다. 파일은 장비당 8개·각 24KB의 가상 저장소를 사용합니다.",
        "hint": "SFTP 세션 안에서는 IOS/Linux 명령 대신 ls/get/put/bye를 사용하세요."
      }
    ]
  },
  {
    "id": "windows",
    "title": "04 · Windows 원격 관리",
    "scenario": "remote-ops",
    "goal": "PowerShell 원격 세션과 단일 명령, RDP 관리 화면에서 대상 네트워크를 조회합니다.",
    "steps": [
      {
        "title": "PowerShell과 WinRM 접속",
        "goal": "WIN-PC를 PowerShell로 전환합니다. WIN-SERVER의 5985 서비스·허용 규칙은 예제에 준비돼 있습니다.",
        "commands": [
          {
            "node": "n1",
            "line": "powershell"
          },
          {
            "node": "n1",
            "line": "Enter-PSSession -ComputerName 192.0.2.20 -Credential admin",
            "expect": "비밀번호 입력"
          },
          {
            "node": "n1",
            "line": "demo-network",
            "expect": "로그인 성공",
            "secret": true
          }
        ],
        "check": "대상이 WIN-SERVER(n5)인 PowerShell 원격 프롬프트를 확인합니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "대상의 IP와 방화벽 조회",
        "goal": "대상 서버의 PowerShell 조회 명령을 실행한 뒤 세션을 종료합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "Get-NetIPAddress",
            "expect": "192.0.2.20",
            "remote": "n5"
          },
          {
            "node": "n1",
            "line": "Get-NetFirewallProfile",
            "expect": "Enabled",
            "remote": "n5"
          },
          {
            "node": "n1",
            "line": "Exit-PSSession",
            "expect": "세션을 종료",
            "remote": "n5"
          }
        ],
        "check": "PC가 아닌 192.0.2.20의 주소와 방화벽 프로필을 확인합니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "단일 원격 명령",
        "goal": "ScriptBlock에는 지원하는 명령 하나만 넣습니다.",
        "commands": [
          {
            "node": "n1",
            "line": "Invoke-Command -ComputerName 192.0.2.20 -Credential admin -ScriptBlock { Get-NetIPAddress }",
            "expect": "비밀번호 입력"
          },
          {
            "node": "n1",
            "line": "demo-network",
            "expect": "192.0.2.20",
            "secret": true
          }
        ],
        "check": "결과를 반환하고 자동 종료합니다. 일반 PowerShell 스크립트 실행기는 아닙니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "RDP 관리 모달",
        "goal": "mstsc 접속 후 login:에 사용자, Password:에 비밀번호를 입력합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "mstsc /v:192.0.2.20",
            "expect": "사용자"
          },
          {
            "node": "n1",
            "line": "admin",
            "expect": "비밀번호",
            "reply": "username"
          },
          {
            "node": "n1",
            "line": "demo-network",
            "expect": "로그인 성공",
            "secret": true
          }
        ],
        "check": "인증 후 모달에서 네트워크·방화벽을 조회하고 DNS를 192.0.2.53으로 변경해 보세요. 완료로 연결을 종료합니다. 전체 Windows 바탕화면은 제공하지 않습니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      }
    ]
  },
  {
    "id": "monitoring",
    "title": "05 · 이웃·로그·시각 점검",
    "scenario": "remote-ops",
    "goal": "LLDP, 가상 SNMP 인증, syslog 수신과 NTP로 관리 관측을 구성합니다.",
    "steps": [
      {
        "title": "직접 연결 이웃 확인",
        "goal": "스위치와 R1 양쪽의 LLDP를 켭니다.",
        "commands": [
          {
            "node": "n2",
            "line": "lab monitor lldp on"
          },
          {
            "node": "n3",
            "line": "lab monitor lldp on"
          },
          {
            "node": "n2",
            "line": "show lldp neighbors",
            "expect": "R1"
          }
        ],
        "check": "스위치에서 직접 연결된 R1이 보입니다. 라우터 너머 전체 장비 목록은 아닙니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "SNMP 인증 비교",
        "goal": "이 과정의 R1에는 SNMP observer / demo-monitor를 준비했습니다. 먼저 틀린 인증 값을 사용합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "snmpwalk -v3 -u observer -A wrong 192.0.2.1",
            "expect": "인증"
          },
          {
            "node": "n1",
            "line": "snmpwalk -v3 -u observer -A demo-monitor 192.0.2.1",
            "expect": "1.3.6.1.2.1.1.5.0"
          }
        ],
        "check": "잘못된 인증은 거부하고 올바른 인증에서는 장비 이름 OID를 반환합니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "중앙 로그 수집",
        "goal": "WIN-SERVER에는 syslog 수신과 UDP 514·123 방화벽 허용을 준비했습니다. R1의 경로 오류를 발생시킵니다.",
        "commands": [
          {
            "node": "n3",
            "line": "lab monitor syslog 192.0.2.20"
          },
          {
            "node": "n3",
            "line": "ping 203.0.113.99"
          },
          {
            "node": "n5",
            "line": "lab cat /var/log/syslog.txt",
            "expect": "192.0.2.1"
          }
        ],
        "check": "서버 로그에 R1이 전송한 오류가 쌓입니다. 수신은 최근 100개만 유지합니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "로그 시각 보정",
        "goal": "WIN-SERVER의 시각 서버는 가상 5초 오프셋으로 준비했습니다.",
        "commands": [
          {
            "node": "n1",
            "line": "ntpdate 192.0.2.20",
            "expect": "시계 보정"
          },
          {
            "node": "n1",
            "line": "lab ops status"
          }
        ],
        "check": "로그 시각 보정 결과를 확인합니다. 네트워크 사건의 가상 시계 자체를 되돌리지는 않습니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      }
    ]
  },
  {
    "id": "switching",
    "title": "06 · RSTP·LACP 장애 복구",
    "scenario": "switching-ops",
    "goal": "루프 차단과 흐름별 링크 묶음을 확인하고 한 멤버·전체 묶음 단절을 복구합니다.",
    "steps": [
      {
        "title": "정상 경로와 루프 차단",
        "goal": "PC(n4)에서 PC(n5)로 통신하고 SW3의 차단 포트를 조회합니다. 이 과정은 도착 PC를 SW2에 연결해 정상 통신이 LACP 구간을 지나게 준비했습니다.",
        "commands": [
          {
            "node": "n4",
            "line": "ping 192.0.2.20",
            "expect": "1 transmitted, 1 received"
          },
          {
            "node": "n3",
            "line": "show spanning-tree",
            "expect": "Alternate"
          }
        ],
        "check": "PC 통신은 성공하면서 일부 중복 경로는 discarding입니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "묶음과 이웃 조회",
        "goal": "SW1의 eth0·eth1이 SW2와 bundle1을 이룹니다.",
        "commands": [
          {
            "node": "n1",
            "line": "show etherchannel summary",
            "expect": "bundle1"
          },
          {
            "node": "n1",
            "line": "show lldp neighbors",
            "expect": "SW2"
          }
        ],
        "check": "묶음은 한 흐름의 속도를 합산하지 않고 흐름별로 멤버를 선택합니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "멤버 하나 단절",
        "goal": "PC 직접 콘솔에서 l1을 끄고 수렴 시간을 진행합니다.",
        "commands": [
          {
            "node": "n4",
            "line": "lab fault link l1 off"
          },
          {
            "node": "n4",
            "line": "lab wait 400"
          },
          {
            "node": "n1",
            "line": "show etherchannel summary"
          },
          {
            "node": "n4",
            "line": "ping 192.0.2.20",
            "expect": "1 transmitted, 1 received"
          }
        ],
        "check": "나머지 멤버 l2로 통신이 유지됩니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "전체 묶음 단절과 우회",
        "goal": "l2도 중지한 뒤 SW3을 지나는 대체 경로를 확인합니다.",
        "commands": [
          {
            "node": "n4",
            "line": "lab fault link l2 off"
          },
          {
            "node": "n4",
            "line": "lab wait 400"
          },
          {
            "node": "n3",
            "line": "show spanning-tree"
          },
          {
            "node": "n4",
            "line": "ping 192.0.2.20",
            "expect": "1 transmitted, 1 received"
          }
        ],
        "check": "RSTP 대체 경로로 통신합니다. 수렴 중 한 번의 손실과 수렴 후 결과를 구분합니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "원래 구성 복구",
        "goal": "두 링크를 켜고 포트 역할과 통신을 다시 확인합니다.",
        "commands": [
          {
            "node": "n4",
            "line": "lab fault link l1 on"
          },
          {
            "node": "n4",
            "line": "lab fault link l2 on"
          },
          {
            "node": "n4",
            "line": "lab wait 400"
          },
          {
            "node": "n1",
            "line": "show etherchannel summary",
            "expect": "bundle1"
          },
          {
            "node": "n4",
            "line": "ping 192.0.2.20",
            "expect": "1 transmitted, 1 received"
          }
        ],
        "check": "두 멤버와 정상 루프 차단 상태로 복구됩니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      }
    ]
  },
  {
    "id": "qos",
    "title": "07 · QoS와 병목 관측",
    "scenario": "qos-ops",
    "goal": "같은 1Mbps 출구에서 TCP 완료, DSCP 분류와 가중치·policing을 비교합니다.",
    "steps": [
      {
        "title": "TCP 기준 결과",
        "goal": "PC(n1)에서 준비된 서버(n3)로 32KiB를 보냅니다.",
        "commands": [
          {
            "node": "n1",
            "line": "iperf3 -c 192.0.2.20 -n 32K",
            "expect": "32768/32768B"
          },
          {
            "node": "n2",
            "line": "show policy-map interface",
            "expect": "default"
          }
        ],
        "check": "ACK된 바이트가 전체 크기와 일치하고 기본 클래스의 전송 통계를 확인합니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "음성 DSCP로 분류",
        "goal": "DSCP 46 부하를 보내 voice 클래스의 변화와 큐·드롭을 봅니다.",
        "commands": [
          {
            "node": "n1",
            "line": "lab traffic 192.0.2.20 64 1000 1000 4 46"
          },
          {
            "node": "n2",
            "line": "show policy-map interface",
            "expect": "voice"
          }
        ],
        "check": "음성 클래스와 다른 클래스의 카운터를 구분합니다. 부하 통계·패킷 타임라인도 함께 확인합니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "가중 큐와 속도 제한 설정",
        "goal": "SW 출구 스케줄러와 voice 가중치·policing을 바꿉니다.",
        "commands": [
          {
            "node": "n2",
            "line": "lab qos weighted"
          },
          {
            "node": "n2",
            "line": "lab qos class voice weight 6"
          },
          {
            "node": "n2",
            "line": "lab qos class voice police 1"
          },
          {
            "node": "n1",
            "line": "lab traffic 192.0.2.20 128 1000 1000 4 46"
          },
          {
            "node": "n2",
            "line": "show policy-map interface",
            "expect": "drops"
          }
        ],
        "check": "토큰을 초과하면 policing 드롭이 발생합니다. 가중치는 동시에 대기하는 클래스가 있을 때 의미가 있습니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "정책 해제와 복구 확인",
        "goal": "속도 제한을 해제하고 기본 우선순위 정책으로 돌아갑니다.",
        "commands": [
          {
            "node": "n2",
            "line": "lab qos class voice police 0"
          },
          {
            "node": "n2",
            "line": "lab qos priority"
          },
          {
            "node": "n1",
            "line": "iperf3 -c 192.0.2.20 -n 16K",
            "expect": "16384/16384B"
          }
        ],
        "check": "TCP 전송이 다시 완료됩니다. 실물 ASIC 성능 측정값으로 해석하지 않습니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      }
    ]
  },
  {
    "id": "addressing",
    "title": "08 · DHCP·DNS·IPv6·스위치 보안",
    "scenario": "address-ops",
    "goal": "주소 취득부터 이름·IPv6 서비스, DHCP 신뢰 포트·ARP 검사와 임대 만료를 순서대로 확인합니다.",
    "steps": [
      {
        "title": "중계로 IPv4 취득",
        "goal": "PC(n1)는 다른 서브넷의 서버(n4)에서 라우터(n3)를 거쳐 주소를 받습니다.",
        "commands": [
          {
            "node": "n1",
            "line": "dhclient eth0",
            "expect": "DHCPACK: 192.0.2.100"
          },
          {
            "node": "n1",
            "line": "ip route",
            "expect": "192.0.2.1"
          }
        ],
        "check": "주소·기본 경로·DNS가 구성됩니다. 중계 인터페이스는 라우터 eth0입니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "DNS와 서비스 구분",
        "goal": "이름 확인과 실제 HTTP 연결을 나눠 점검합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "dig -t AAAA web.ops @198.51.100.20",
            "expect": "AAAA 2001:db8:20::20"
          },
          {
            "node": "n1",
            "line": "curl http://web.ops",
            "expect": "200 OK"
          },
          {
            "node": "n1",
            "line": "curl -6 http://web.ops",
            "expect": "200 OK"
          }
        ],
        "check": "A/AAAA 결과와 IPv4/IPv6 HTTP가 성공합니다. AAAA의 TTL은 10초입니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "SLAAC와 DHCPv6 비교",
        "goal": "RA로 얻은 /64 주소·기본 경로를 조회합니다. 이 과정은 직접 연결 라우터에 DHCPv6 풀도 준비했습니다.",
        "commands": [
          {
            "node": "n1",
            "line": "ip -6 addr",
            "expect": "2001:db8:10:"
          },
          {
            "node": "n1",
            "line": "ip -6 route",
            "expect": "default via"
          },
          {
            "node": "n1",
            "line": "dhclient -6 eth0",
            "expect": "DHCP6:"
          }
        ],
        "check": "DHCPv6는 주소/DNS를 주고 기본 경로는 RA에서 얻습니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "DHCP Snooping과 ARP 검사",
        "goal": "SW의 서버 방향 eth1을 신뢰하고 보안 정책을 적용한 뒤 임대를 다시 받아 바인딩을 학습합니다.",
        "commands": [
          {
            "node": "n2",
            "line": "lab security trusted eth1"
          },
          {
            "node": "n2",
            "line": "lab security snooping on"
          },
          {
            "node": "n2",
            "line": "lab security arp-inspection on"
          },
          {
            "node": "n2",
            "line": "lab security max-mac 2"
          },
          {
            "node": "n1",
            "line": "dhclient eth0",
            "expect": "DHCPACK"
          },
          {
            "node": "n1",
            "line": "ping 192.0.2.1",
            "expect": "1 transmitted, 1 received"
          }
        ],
        "check": "정상 DHCP 바인딩에 맞는 ARP와 통신을 허용합니다. 서버 방향 포트를 잘못 신뢰하면 주소 취득이 실패할 수 있습니다.",
        "hint": "보안 정책을 바꾸면 실행 중 학습 상태가 초기화됩니다. 모든 정책 적용 뒤 dhclient로 새 바인딩을 받으세요."
      },
      {
        "title": "DHCP 중지와 임대 만료",
        "goal": "서버 서비스를 중지하고 가상 61초를 진행합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "lab fault dhcp n4 off"
          },
          {
            "node": "n1",
            "line": "lab wait 61000"
          },
          {
            "node": "n1",
            "line": "ip addr"
          }
        ],
        "check": "PC의 DHCP IPv4가 만료됩니다. 자동 갱신 실패와 물리 링크 단절은 다른 원인입니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "주소 서비스 복구",
        "goal": "서버 서비스를 켠 뒤 주소·이름·서비스를 재확인합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "lab fault dhcp n4 on"
          },
          {
            "node": "n1",
            "line": "dhclient eth0",
            "expect": "DHCPACK"
          },
          {
            "node": "n1",
            "line": "curl http://web.ops",
            "expect": "200 OK"
          }
        ],
        "check": "DHCP 복구 후 HTTP까지 확인해야 복구 완료입니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      }
    ]
  },
  {
    "id": "transport",
    "title": "09 · MTU·PMTU·TCP 손실 진단",
    "scenario": "qos-ops",
    "goal": "큰 패킷의 단편화와 DF 오류, 방향별 손실이 TCP 재전송에 미치는 차이를 확인합니다.",
    "steps": [
      {
        "title": "IPv4 단편화와 재조립",
        "goal": "PC에서 4000바이트 Echo 데이터를 보냅니다.",
        "commands": [
          {
            "node": "n1",
            "line": "ping -s 4000 192.0.2.20",
            "expect": "1 transmitted, 1 received"
          }
        ],
        "check": "MTU 1500에 맞게 단편화한 뒤 목적지에서 재조립합니다. 타임라인에서 fragment/reassemble을 찾습니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "DF와 경로 MTU",
        "goal": "같은 크기에 DF를 켜고 PMTU 진단을 비교합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "ping -M do -s 4000 192.0.2.20",
            "expect": "MTU 1500"
          },
          {
            "node": "n1",
            "line": "tracepath 192.0.2.20",
            "expect": "MTU"
          }
        ],
        "check": "DF에서는 큰 패킷을 전달하지 않고 MTU 근거를 알립니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "한 방향 손실과 재전송",
        "goal": "l2의 SW→서버 방향에만 추가 손실 10%를 적용합니다. 값 순서는 aLoss bLoss jitter duplicate reorder입니다.",
        "commands": [
          {
            "node": "n1",
            "line": "lab link l2 quality 10 0 0 0 0"
          },
          {
            "node": "n1",
            "line": "iperf3 -c 192.0.2.20 -n 16K",
            "expect": "16384/16384B"
          },
          {
            "node": "n1",
            "line": "lab transport status",
            "expect": "retransmissions"
          }
        ],
        "check": "해당 seed에서 TCP가 재전송하며 바이트를 완료합니다. ACK 없이 성공을 만들어 내지 않습니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "품질 복구와 비교",
        "goal": "추가 손실을 0으로 복구하고 동일 전송을 반복합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "lab link l2 quality 0 0 0 0 0"
          },
          {
            "node": "n1",
            "line": "iperf3 -c 192.0.2.20 -n 16K",
            "expect": "16384/16384B"
          }
        ],
        "check": "두 실험의 재전송·완료 시간 차이를 비교합니다. 지터·중복·재정렬은 운영 실습의 방향별 회선 품질에서 추가 시험할 수 있습니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      }
    ]
  },
  {
    "id": "wireless",
    "title": "10 · PoE·무선 접속 복구",
    "scenario": "wireless-ops",
    "goal": "전원 예산과 무선 인증을 서로 다른 장애 원인으로 구분합니다.",
    "steps": [
      {
        "title": "전원 부족 진단",
        "goal": "PC(n1)에서 카메라(n4)에 접속을 시도하고 공급 SW(n3)를 확인합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "ping 192.0.2.20",
            "expect": "0 received"
          },
          {
            "node": "n3",
            "line": "lab cat /config/running.json | grep -F poeBudget",
            "expect": "10"
          }
        ],
        "check": "초기 10W 예산은 AP 15W·카메라 12W·전화 7W의 합계 34W보다 작습니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "전력 예산 복구",
        "goal": "SW의 전체 예산을 40W로 높입니다.",
        "commands": [
          {
            "node": "n3",
            "line": "lab poe budget 40"
          },
          {
            "node": "n1",
            "line": "ping 192.0.2.20",
            "expect": "1 transmitted, 1 received"
          },
          {
            "node": "n1",
            "line": "curl http://192.0.2.20",
            "expect": "200 OK"
          }
        ],
        "check": "AP·카메라·전화가 켜지고 PC↔AP 점선이 활성화됩니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "가상 공유 키 불일치",
        "goal": "PC만 잘못된 키로 바꿔 전원이 정상이어도 접속이 실패하는지 확인합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "lab wifi client n2 Lab wpa2 wrong-key eth0 1"
          },
          {
            "node": "n1",
            "line": "ping 192.0.2.20",
            "expect": "0 received"
          }
        ],
        "check": "무선 연관이 끊어집니다. 유선 구간과 PoE를 다시 켤 필요는 없습니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "인증과 AP 장애 복구",
        "goal": "올바른 키로 복구하고 AP 전원 장애도 비교합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "lab wifi client n2 Lab wpa2 demo-network eth0 1"
          },
          {
            "node": "n1",
            "line": "lab fault power n2 off"
          },
          {
            "node": "n1",
            "line": "ping 192.0.2.20",
            "expect": "0 received"
          },
          {
            "node": "n1",
            "line": "lab fault power n2 on"
          },
          {
            "node": "n1",
            "line": "ping 192.0.2.20",
            "expect": "1 transmitted, 1 received"
          }
        ],
        "check": "SSID/키/VLAN/전원 조건을 모두 만족하면 다시 통신합니다. 실제 RF·WPA 암호화 시험은 아닙니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      }
    ]
  },
  {
    "id": "ha",
    "title": "11 · 방화벽 이중화와 복귀",
    "scenario": "ha-ops",
    "goal": "가상 게이트웨이와 NAT 상태 인계를 확인하고 두 장비 장애까지 복구합니다.",
    "steps": [
      {
        "title": "정상 게이트웨이와 연결",
        "goal": "PC(n1)는 가상 게이트웨이 192.0.2.1을 사용합니다. 주 장비 n3, 보조 n4입니다.",
        "commands": [
          {
            "node": "n1",
            "line": "curl http://198.51.100.20",
            "expect": "200 OK"
          },
          {
            "node": "n3",
            "line": "show vrrp",
            "expect": "MASTER"
          },
          {
            "node": "n4",
            "line": "show vrrp",
            "expect": "BACKUP"
          }
        ],
        "check": "HTTP와 주/보조 역할이 정상입니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "주 장비 장애와 인계",
        "goal": "주 장비 전원을 끄고 새 HTTP 연결을 확인합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "lab fault power n3 off"
          },
          {
            "node": "n4",
            "line": "show vrrp",
            "expect": "MASTER"
          },
          {
            "node": "n1",
            "line": "curl http://198.51.100.20",
            "expect": "200 OK"
          }
        ],
        "check": "보조가 MASTER가 되고 새 연결도 성공합니다. NAT/추적 상태 인계는 새 장비의 용량까지 적용됩니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "두 장비 장애 진단",
        "goal": "보조도 중지하면 중복 경로가 모두 사라집니다.",
        "commands": [
          {
            "node": "n1",
            "line": "lab fault power n4 off"
          },
          {
            "node": "n1",
            "line": "curl http://198.51.100.20"
          },
          {
            "node": "n4",
            "line": "show vrrp"
          }
        ],
        "check": "HTTP가 실패합니다. 직접 콘솔은 전원/경로 장애 진단과 복구를 위한 교육 도구로 계속 사용할 수 있습니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "장비 복귀와 선점",
        "goal": "두 전원을 복구하고 주 장비 선점과 최종 서비스를 확인합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "lab fault power n4 on"
          },
          {
            "node": "n1",
            "line": "lab fault power n3 on"
          },
          {
            "node": "n3",
            "line": "show vrrp",
            "expect": "MASTER"
          },
          {
            "node": "n1",
            "line": "curl http://198.51.100.20",
            "expect": "200 OK"
          }
        ],
        "check": "우선순위가 높은 주 장비로 돌아오고 서비스가 정상입니다. 실제 VRRP 광고 타이머와 동일한 측정은 아닙니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      }
    ]
  },
  {
    "id": "recovery",
    "title": "12 · 종합 장애 복구와 재현",
    "scenario": "ha-ops",
    "goal": "체크포인트, 서비스 장애, 근거 분석과 통신 검증, 결정적 재현을 한 흐름으로 수행합니다.",
    "steps": [
      {
        "title": "기준 상태 검증·기록 시작",
        "goal": "이 과정은 recovery 문제에 HTTP·양쪽 전원·PC 링크 조건을 준비했습니다.",
        "commands": [
          {
            "node": "n1",
            "line": "lab exercise check recovery",
            "expect": "\"passed\": true"
          },
          {
            "node": "n1",
            "line": "lab checkpoint before-change",
            "expect": "기록 시작"
          }
        ],
        "check": "문제가 통과하고 설정 스냅샷을 저장합니다. 기록 시작은 시간·캐시·세션을 초기화합니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "서비스 장애 주입",
        "goal": "서버 HTTP만 중지합니다. 게이트웨이와 서버 IP 도달성을 서비스 장애와 구분합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "lab fault http n6 off"
          },
          {
            "node": "n1",
            "line": "ping 198.51.100.20",
            "expect": "1 transmitted, 1 received"
          },
          {
            "node": "n1",
            "line": "curl http://198.51.100.20"
          },
          {
            "node": "n1",
            "line": "lab exercise check recovery",
            "expect": "\"passed\": false"
          }
        ],
        "check": "ping과 달리 HTTP가 실패하고 문제 조건도 실패합니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "근거와 패킷 확인",
        "goal": "타임라인에서 HTTP 패킷을 선택하고 처리 경로를 확인합니다. 운영 실습 → 패킷 분석에서 PCAP도 내려받습니다.",
        "commands": [
          {
            "node": "n6",
            "line": "lab logs | grep -E \"TCP|HTTP|drop\""
          }
        ],
        "check": "네트워크 도달과 서비스 미응답/거부를 구분합니다. PCAP은 지원 헤더를 합성한 교육 자료입니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "서비스 복구와 검증",
        "goal": "HTTP를 켜고 개별 서비스와 문제 전체를 재검사합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "lab fault http n6 on"
          },
          {
            "node": "n1",
            "line": "curl http://198.51.100.20",
            "expect": "200 OK"
          },
          {
            "node": "n1",
            "line": "lab exercise check recovery",
            "expect": "\"passed\": true"
          }
        ],
        "check": "HTTP와 전원·링크 조건 모두 통과해야 복구 완료입니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "같은 장애 기록 재현",
        "goal": "기록한 장애·진단·복구 명령을 동일 seed·가상 시간으로 재실행합니다.",
        "commands": [
          {
            "node": "n1",
            "line": "lab replay",
            "expect": "결정적 재현"
          },
          {
            "node": "n1",
            "line": "lab exercise check recovery",
            "expect": "\"passed\": true"
          }
        ],
        "check": "중간 실패와 최종 성공을 다시 관찰합니다. 임의 OS 상태의 전체 되감기는 아닙니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      },
      {
        "title": "체크포인트 복원과 예약 장애 확장",
        "goal": "기준 설정으로 복원한 뒤 서비스를 확인합니다. 다음에는 운영 실습 → 예약 장애에서 HTTP n6 중지/복구를 1000/2000ms에 추가하고 실행 초기화 후 계획 시작을 선택해 보세요.",
        "commands": [
          {
            "node": "n1",
            "line": "lab restore before-change",
            "expect": "스냅샷 복원"
          },
          {
            "node": "n1",
            "line": "curl http://198.51.100.20",
            "expect": "200 OK"
          }
        ],
        "check": "구성 복원 후 서비스가 정상입니다. 예약은 가상 시각이며 실시간 타이머가 아닙니다. 서버 저장/내보내기로 구성을 보관하고, 단계 열람 위치는 새로고침 시 초기화됩니다.",
        "hint": "기대 결과와 다르면 장비 선택·CLI 모드·왕복 경로부터 확인하세요."
      }
    ]
  }
];

export function courseProject(id) {
    const course=OPERATIONS_COURSES.find(c=>c.id===id);
    if(!course)throw Error('운영 학습 과정을 선택하세요.');
    const project=scenario(course.scenario);
    project.title=course.title;
    if(id==='switching'){project.links.find(l=>l.id==='l6').b={node:'n2',port:'eth3'};}
    if(id==='monitoring'){
        Object.assign(project.nodes[2].operations.monitoring,{snmp:true,snmpUser:'observer',snmpSecret:'demo-monitor'});
        Object.assign(project.nodes[4].operations.monitoring,{syslogReceiver:true,ntpServer:true,clockOffset:5000});
        project.nodes[4].windows.rules.push({name:'CourseMonitor',displayName:'Course syslog and NTP',enabled:true,direction:'Inbound',action:'Allow',profiles:['Any'],protocol:'UDP',localAddress:['Any'],remoteAddress:['Any'],localPort:['123','514'],remotePort:['Any'],icmpType:['Any'],interfaces:['Any']});
    }
    if(id==='addressing')Object.assign(project.nodes[2].operations.addressing,{dhcp6Pool:'2001:db8:10::/64',dhcp6Dns:'2001:db8:20::20'});
    if(id==='recovery')project.lab={faults:[],tasks:[{id:'recovery',title:'서비스와 경로 복구',hints:['IP 도달과 HTTP 서비스를 구분하세요.','양쪽 방화벽 전원과 PC 케이블도 확인하세요.'],conditions:[{kind:'http',node:'n1',target:'198.51.100.20',expected:true},{kind:'power',node:'n3',target:'',expected:true},{kind:'power',node:'n4',target:'',expected:true},{kind:'link',node:'l1',target:'',expected:true}]}]};
    for(const n of project.nodes)if(['ios','fortios'].includes(n.profile))n.startup=configSnapshot(n);
    return validateProject(project);
}
