<?php
declare(strict_types=1);
namespace OjNetworkLab\Storage;
final class OperationsValidator
{
    private static array $ports = [];
    public static function validate(array $node): void
    {
        if (!array_key_exists('operations', $node)) { return; }
        self::$ports = array_column($node['interfaces'], 'name');
        $o = $node['operations'];
        self::object($o, ['management','switching','qos','security','addressing','ha','monitoring','power','wireless','transport','files']);
        self::fields($o['management'], ['ssh'=>'b','telnet'=>'b','winrm'=>'b','rdp'=>'b','port'=>'i:1:65535','maxSessions'=>'i:1:16','idleSeconds'=>'i:10:3600','hostKey'=>'s:80','allow'=>'networks','interfaces'=>'ports','users'=>'rows:8']);
        self::unique($o['management']['users'], 'name');
        foreach ($o['management']['users'] as $u) { self::fields($u, ['name'=>'token','secret'=>'s:80','role'=>'e:read,admin']);if($u['secret']===''){self::fail();} }
        self::fields($o['switching'], ['stp'=>'e:off,rstp','priority'=>'i:0:61440','edge'=>'ports','bpduGuard'=>'ports','bundles'=>'rows:4']);
        if (($node['profile']??'linux')!=='windows' && ($o['management']['winrm']||$o['management']['rdp'])) { self::fail(); }
        if ($node['type'] === 'hub' && ($o['management']['ssh'] || $o['management']['telnet'] || $o['management']['winrm'] || $o['management']['rdp'])) { self::fail(); }
        if ($o['switching']['priority'] % 4096 !== 0) { self::fail(); }
        if ($node['type'] !== 'switch' && ($o['switching']['stp'] !== 'off' || $o['switching']['bundles'])) { self::fail(); }
        self::unique($o['switching']['bundles'], 'id'); $used = [];
        foreach ($o['switching']['bundles'] as $b) { self::fields($b, ['id'=>'i:1:16','mode'=>'e:active,passive,on','ports'=>'ports']); if (count($b['ports']) < 1) { self::fail(); } foreach ($b['ports'] as $p) { if (isset($used[$p])) { self::fail(); } $used[$p] = true; } }
        self::fields($o['qos'], ['enabled'=>'b','mode'=>'e:priority,weighted,fifo','classes'=>'rows:4']); if (!$o['qos']['classes']) { self::fail(); } self::unique($o['qos']['classes'], 'name');
        foreach ($o['qos']['classes'] as $c) { self::fields($c, ['name'=>'token','dscp'=>'rows:16','ports'=>'rows:16','priority'=>'i:0:7','weight'=>'i:1:16','shapeMbps'=>'i:0:10000','policeMbps'=>'i:0:10000','burstBytes'=>'i:64:1048576','queueBytes'=>'i:0:1048576']); foreach ($c['dscp'] as $v) { self::scalar($v, 'i:0:63'); } foreach ($c['ports'] as $v) { self::scalar($v, 'i:1:65535'); } }
        self::fields($o['security'], ['maxMac'=>'i:0:256','sticky'=>'b','dhcpSnooping'=>'b','trusted'=>'ports','arpInspection'=>'b','bindings'=>'rows:64']);
        foreach ($o['security']['bindings'] as $b) { self::fields($b, ['port'=>'port','ip'=>'ip','mac'=>'mac','vlan'=>'i:1:4094']); }
        self::fields($o['addressing'], ['leaseSeconds'=>'i:30:86400','autoRenew'=>'b','relay'=>'rows:8','dns'=>'rows:40','ra'=>'rows:8','slaac'=>'ports','dhcp6Server'=>'ip6optional','dhcp6Pool'=>'net6optional','dhcp6Dns'=>'ip6optional','filter6'=>'rows:64']);
        if (($o['addressing']['ra'] || $o['addressing']['slaac'] || $o['addressing']['dhcp6Pool'] || $o['addressing']['filter6']) && (($node['profile']??'linux') !== 'linux' || !in_array($node['type'], ['pc','server','router'], true))) { self::fail(); }
        foreach ($o['addressing']['relay'] as $r) { self::fields($r, ['port'=>'port','server'=>'ip']); }
        foreach ($o['addressing']['dns'] as $r) { self::fields($r, ['name'=>'dns','type'=>'e:A,AAAA,CNAME,MX,TXT','value'=>'s:256','ttl'=>'i:0:86400']); if ($r['type'] === 'A') { self::scalar($r['value'], 'ip'); } if ($r['type'] === 'AAAA') { self::scalar($r['value'], 'ip6'); } }
        foreach ($o['addressing']['ra'] as $r) { self::fields($r, ['port'=>'port','prefix'=>'net6','lifetime'=>'i:30:86400']); if (!str_ends_with($r['prefix'], '/64')) { self::fail(); } }
        foreach ($o['addressing']['filter6'] as $r) { self::fields($r, ['direction'=>'e:input,output,forward','src'=>'net6','dst'=>'net6','protocol'=>'e:any,TCP,UDP,ICMPv6','port'=>'i:0:65535','action'=>'e:accept,drop']); }
        self::fields($o['ha'], ['group'=>'i:0:255','interface'=>'portoptional','address'=>'ipoptional','priority'=>'i:1:254','preempt'=>'b','track'=>'ports','syncPeer'=>'tokenoptional','syncSessions'=>'b']);
        if ($o['ha']['group'] && (!$o['ha']['interface'] || !$o['ha']['address'] || empty($node['forwarding']))) { self::fail(); }
        self::fields($o['monitoring'], ['lldp'=>'b','cdp'=>'b','snmp'=>'b','syslogReceiver'=>'b','ntpServer'=>'b','snmpUser'=>'token','snmpSecret'=>'s:80','syslog'=>'ipoptional','ntp'=>'ipoptional','clockOffset'=>'i:-86400000:86400000']);
        self::fields($o['power'], ['deviceRole'=>'e:generic,ap,phone,camera','on'=>'b','poeBudget'=>'i:0:2000','poePorts'=>'rows:52','consumer'=>'b','drawWatts'=>'i:0:100','input'=>'portoptional']); self::unique($o['power']['poePorts'], 'port');
        foreach ($o['power']['poePorts'] as $p) { self::fields($p, ['port'=>'port','watts'=>'i:0:100']); }
        self::fields($o['wireless'], ['mode'=>'e:off,ap,client','ssid'=>'s:32','security'=>'e:open,wpa2,wpa3','key'=>'s:64','vlan'=>'i:1:4094','port'=>'portoptional','ap'=>'tokenoptional']);
        $w = $o['wireless']; if ($w['mode'] !== 'off' && (!$w['port'] || !$w['ssid'] || ($w['security'] !== 'open' && mb_strlen($w['key'], 'UTF-8') < 8) || ($w['mode'] === 'ap' && $node['type'] !== 'switch'))) { self::fail(); }
        self::fields($o['transport'], ['server'=>'b','port'=>'i:1:65535','windowBytes'=>'i:256:1048576','mss'=>'i:256:8960']);
        self::scalar($o['files'], 'rows:8'); self::unique($o['files'], 'path');
        foreach ($o['files'] as $f) { self::fields($f, ['path'=>'path','content'=>'s:24000']); if (strlen($f['content']) > 24000) { self::fail(); } }
        if (isset($node['startup']['operations'])) { $saved = $node; $saved['operations'] = $node['startup']['operations']; unset($saved['startup']); self::validate($saved); }
    }
    public static function lab(mixed $lab, array $nodeIds, array $linkIds): void
    {
        if ($lab === null) { self::fail(); } self::object($lab, ['faults','tasks']); self::scalar($lab['faults'], 'rows:32'); self::scalar($lab['tasks'], 'rows:16'); self::unique($lab['faults'], 'id'); self::unique($lab['tasks'], 'id');
        foreach ($lab['faults'] as $f) { self::fields($f, ['id'=>'token','atMs'=>'i:0:3600000','kind'=>'e:link,power,http,dns,dhcp','target'=>'token','on'=>'b']); if (!in_array($f['target'], $f['kind'] === 'link' ? $linkIds : $nodeIds, true)) { self::fail(); } }
        foreach ($lab['tasks'] as $t) { self::fields($t, ['id'=>'token','title'=>'s:80','hints'=>'rows:5','conditions'=>'rows:12']); foreach ($t['hints'] as $h) { self::scalar($h, 's:300'); } if (!$t['conditions']) { self::fail(); } foreach ($t['conditions'] as $c) { self::fields($c, ['kind'=>'e:ping,http,link,power,stp,sessions','node'=>'token','target'=>'s:100','expected'=>'b']); if (!in_array($c['node'], $c['kind'] === 'link' ? $linkIds : $nodeIds, true)) { self::fail(); } if (in_array($c['kind'], ['ping','http'], true)) { self::scalar($c['target'], 'ip'); } } }
    }
    private static function object(mixed $v, array $keys): void { if (!is_array($v) || array_diff($keys, array_keys($v)) || array_diff(array_keys($v), $keys)) { self::fail(); } }
    private static function fields(mixed $v, array $schema): void { self::object($v, array_keys($schema)); foreach ($schema as $key => $type) { self::scalar($v[$key], $type); } }
    private static function unique(array $rows, string $key): void { $values = []; foreach ($rows as $r) { if (!is_array($r) || !array_key_exists($key, $r) || in_array($r[$key], $values, true)) { self::fail(); } $values[] = $r[$key]; } }
    private static function scalar(mixed $v, string $spec): void
    {
        [$type, $a, $b] = array_pad(explode(':', $spec), 3, '');
        if (str_ends_with($type, 'optional') && $v === '') { return; } $type = str_replace('optional', '', $type);
        $ok = match ($type) {
            'b' => is_bool($v), 'i' => is_int($v) && $v >= (int)$a && $v <= (int)$b,
            's' => is_string($v) && mb_strlen($v, 'UTF-8') <= (int)$a && preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $v) !== 1,
            'e' => is_string($v) && in_array($v, explode(',', $a), true),
            'token' => is_string($v) && preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,23}\z/D', $v) === 1,
            'port' => is_string($v) && in_array($v, self::$ports, true),
            'ip' => is_string($v) && filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
            'ip6' => is_string($v) && filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false,
            'net6' => is_string($v) && preg_match('/\A(.+)\/(\d{1,3})\z/D', $v, $m) === 1 && filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && (int)$m[2] <= 128,
            'dns' => is_string($v) && preg_match('/\A[a-z0-9][a-z0-9.-]{0,100}\z/Di', $v) === 1 && !in_array($v, ['__proto__','constructor','prototype'], true),
            'mac' => is_string($v) && preg_match('/\A([0-9a-f]{2}:){5}[0-9a-f]{2}\z/Di', $v) === 1,
            'path' => is_string($v) && preg_match('~\A/[A-Za-z0-9_./-]{1,100}\z~D', $v) === 1 && !in_array('..', explode('/', $v), true),
            'rows' => is_array($v) && array_is_list($v) && count($v) <= (int)$a,
            'ports' => is_array($v) && array_is_list($v) && count($v) <= 64 && count(array_unique($v)) === count($v) && !array_diff($v, self::$ports),
            'networks' => self::networks($v), default => false
        };
        if (!$ok) { self::fail(); }
    }
    private static function networks(mixed $v): bool { if (!is_array($v) || !array_is_list($v) || count($v) > 16) { return false; } foreach ($v as $n) { if (!is_string($n) || preg_match('~\A(.+)/(\d{1,2})\z~D', $n, $m) !== 1 || filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || (int)$m[2] > 32) { return false; } } return true; }
    private static function fail(): never { throw new \InvalidArgumentException('운영·실습 설정의 형식·타입·범위·대상을 확인하세요.'); }
}
