<?php
declare(strict_types=1);
// Only the disposable acceptance runner may dispatch requests from this pipe.
if (PHP_SAPI !== 'cli' || !isset($stage, $teacherA, $vPid) || $stage !== 'deployment-report') { exit(1); }
$proc = proc_open(['node', __DIR__.'/report-browser.cjs', $vPid], [0=>['pipe','r'],1=>['pipe','w'],2=>STDERR], $pipes);
if (!is_resource($proc)) { throw new RuntimeException('Cannot launch browser acceptance'); }
try {
    while (($line = fgets($pipes[1])) !== false) {
        $rpc = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $route = parse_url($rpc['path']);
        parse_str($route['query'] ?? '', $query);
        if (!preg_match('~^/projects/'.preg_quote($vPid,'~').'(/|$)~', $route['path'])) { throw new RuntimeException('Unexpected fixture route'); }
        $reply = api($rpc['method'], $route['path'], $rpc['params'] ?? $query);
        fwrite($pipes[0], json_encode(['status'=>$reply->get_status(),'data'=>$reply->get_data()], JSON_THROW_ON_ERROR)."\n");
        fflush($pipes[0]);
    }
} finally { fclose($pipes[0]); fclose($pipes[1]); }
accept(proc_close($proc) === 0, 'Chromium teacher console edited, saved, conflicted, downloaded and reopened the actual MariaDB report');
