<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

use DomainException;
use mysqli;
use Throwable;

/** Same-installation, authenticated snapshots of explicitly registered data sets, never uploaded SQL. */
final class PluginDataArchive
{
    public const MAX_BYTES = \CodingPanda\OjPlatform\Modules\Migration\Contract\PluginBackups::MAX_BYTES;
    private const MAGIC = "OJDATA1\n";
    private const MAX_ROWS = 20000;

    /** @param array<string,array<string,array{table:string,where:string}>> $catalog Trusted server-side definitions only. */
    public function __construct(private mysqli $db, private array $catalog, private string $key, private \Closure $versions)
    {
        if (strlen($key) !== 32) { throw new DomainException('백업 암호화 키를 확인하세요.'); }
    }

    private function statement(string $sql, array $values = []): \mysqli_stmt
    {
        try {
            $stmt = $this->db->prepare($sql);
            if ($stmt && $stmt->execute($values)) { return $stmt; }
            $error = $stmt ? $stmt->errno : $this->db->errno;
        } catch (\mysqli_sql_exception $exception) { $error = (int)$exception->getCode(); }
        // DB error text can contain row values, including student records.
        throw new DomainException(match ($error) {
            1062 => '같은 고유값을 가진 다른 행이 있어 복구를 중단했습니다. 원본과 현재 자료의 번호·고유 식별자를 확인하세요.',
            1451,1452 => '연결된 원본 자료가 없거나 참조가 충돌합니다. 관련 원본을 확인하세요.',
            1205,1213 => '다른 작업이 자료를 변경 중입니다. 잠시 후 미리보기부터 다시 시도하세요.',
            default => '백업 데이터베이스 작업에 실패했습니다. DB 상태와 권한을 확인하세요. 오류 번호: '.$error,
        });
    }

    private static function name(string $name): string
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $name)) { throw new DomainException('지원하지 않는 테이블 구조입니다.'); }
        return "`".$name."`";
    }

    private function scopes(array $plugins): array
    {
        if (!$plugins || !array_is_list($plugins) || count($plugins) > count($this->catalog)) {
            throw new DomainException('백업할 플러그인을 선택하세요.');
        }
        $scopes = []; $seen = [];
        foreach ($plugins as $id) {
            if (!is_string($id) || empty($this->catalog[$id])) { throw new DomainException('설치 상태 또는 지원 범위가 다른 플러그인입니다.'); }
            if (isset($seen[$id])) { throw new DomainException('플러그인을 중복 선택할 수 없습니다.'); }
            $seen[$id] = true;
            foreach ($this->catalog[$id] as $part => $scope) { $scopes[$id.':'.$part] = $scope; }
        }
        return $scopes;
    }

    private function transaction(callable $run): mixed
    {
        $this->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        if (!$this->db->begin_transaction()) { throw new DomainException('트랜잭션을 시작하지 못했습니다.'); }
        try {
            $value = $run();
            if (!$this->db->commit()) { throw new DomainException('변경을 확정하지 못했습니다.'); }
            return $value;
        } catch (Throwable $e) { $this->db->rollback(); throw $e; }
    }

    private function snapshot(array $scopes, bool $lock): array
    {
        $output = []; $bytes = 0; $count = 0; $cells = 0; $bindings = []; $siteChecked = $mlChecked = false;
        foreach ($scopes as $key => $scope) {
            if (isset($scope['site_prefix']) && !$siteChecked) {
                $other = $this->statement("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE '%options' AND TABLE_NAME<>? AND COLUMN_NAME IN ('option_name','option_value','autoload') GROUP BY TABLE_NAME HAVING COUNT(*)=3 LIMIT 1",
                    [$scope['site_prefix'].'options'])->get_result()->fetch_row();
                if ($other) { throw new DomainException('여러 WordPress 설치에서 공유하는 DB의 고정 이름 테이블은 개별 복구할 수 없습니다.'); }
                $siteChecked = true;
            }
            if (!empty($scope['ml_bound']) && !$mlChecked) {
                $row = $this->statement("SELECT payload_json FROM oj_ml_events WHERE event_type='installation.bound' ORDER BY id LIMIT 1")->get_result()->fetch_row();
                if ((json_decode((string)($row[0] ?? ''),true)['prefix'] ?? null) !== $scope['site_prefix']) {
                    throw new DomainException('ML 실습 데이터가 이 사이트의 설치에 속하는지 확인할 수 없습니다.');
                }
                $mlChecked = true;
            }
            $table = self::name($scope['table']);
            $binding = null;
            if (isset($scope['binding'])) {
                [$plugin] = explode(':',$key,2);
                $binding = $bindings[$plugin] ??= ($scope['binding'])($lock);
            }
            $meta = $this->statement('SELECT ENGINE,TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$scope['table']])->get_result()->fetch_row();
            if (($meta[0] ?? '') !== 'InnoDB' || (isset($scope['owner']) && !hash_equals($scope['owner'], (string)$meta[1]))) {
                throw new DomainException('테이블 소유권·설치 상태 또는 InnoDB 사용 여부를 확인하세요: '.$key);
            }
            $fields = $this->statement("SHOW FULL COLUMNS FROM $table")->get_result()->fetch_all(MYSQLI_ASSOC);
            $columns = array_values(array_diff(array_column($fields,'Field'),[$scope['omit'] ?? '']));
            if (isset($scope['projection'])) {
                if (array_diff($scope['projection'],$columns)) { throw new DomainException('선택한 플러그인의 데이터 열을 확인할 수 없습니다: '.$key); }
                $columns = array_values(array_intersect($columns,$scope['projection']));
            }
            $names = implode(',', array_map(self::name(...), $columns));
            $pk = isset($scope['natural_key']) ? [$scope['natural_key']] : array_column(array_filter($fields, static fn($f) => $f['Key'] === 'PRI'), 'Field');
            if (!$pk || array_diff($pk,$columns)) { throw new DomainException('기본 키가 없는 테이블은 복구할 수 없습니다: '.$key); }
            $order = implode(',', array_map(self::name(...), $pk));
            $where = $scope['where']; // Built exclusively from the local catalog, never from the archive.
            $length = implode('+',array_map(static fn($c) => 'COALESCE(OCTET_LENGTH('.self::name($c).'),0)', $columns));
            $rows = [];
            for ($offset = 0; ; $offset += 100) {
                // Never materialize a batch of large media or document blobs just to reject it afterwards.
                $sizes = $this->statement("SELECT $length FROM $table WHERE $where ORDER BY $order LIMIT 100 OFFSET $offset".($lock ? ' FOR UPDATE' : ''))->get_result()->fetch_all();
                $cells += count($sizes)*count($columns);
                if ($cells > 120000 || $bytes + array_sum(array_column($sizes,0))*4/3 > self::MAX_BYTES - 65536) {
                    throw new DomainException('데이터가 개별 복구의 메모리 한도를 넘습니다. 콘솔의 자료 백업(/oj-console/backups)에서 범위별로 내려받거나 전체 사이트 백업을 사용하세요.');
                }
                $result = $this->statement("SELECT $names FROM $table WHERE $where ORDER BY $order LIMIT 100 OFFSET $offset".($lock ? ' FOR UPDATE' : ''))->get_result();
                while ($raw = $result->fetch_row()) {
                    $row = array_map(static fn($v) => $v === null ? null : base64_encode((string)$v), $raw);
                    $bytes += strlen(json_encode($row, JSON_THROW_ON_ERROR));
                    if (++$count > self::MAX_ROWS || $bytes > self::MAX_BYTES - 65536) {
                        throw new DomainException('선택 범위가 개별 백업 한도(파일 8 MiB·2만 행)를 넘습니다. 콘솔의 자료 백업(/oj-console/backups)에서 범위별로 내려받거나 전체 사이트 백업을 사용하세요.');
                    }
                    $rows[] = $row;
                }
                if ($result->num_rows < 100) { break; }
            }
            $shape = array_map(static fn($f) => [$f['Field'],$f['Type'],$f['Null'],$f['Key'],$f['Extra'],$f['Collation']], $fields);
            $output[$key] = ['schema'=>hash('sha256',serialize($shape)), 'columns'=>$columns,'pk'=>$pk,'rows'=>$rows];
            if ($binding !== null) { $output[$key]['binding'] = $binding; }
        }
        return $output;
    }

    public function download(array $plugins): string
    {
        $scopes = $this->scopes($plugins);
        $snapshot = $this->transaction(function () use ($scopes, $plugins) {
            $tables = $this->snapshot($scopes, false);
            $snapshot = ['tables' => $tables];
            if (in_array('oj-ai-dashboard', $plugins, true)) {
                $snapshot['ai_grade_parents'] = AiDashboardGradeParents::capture($this->db, $tables);
            }
            return $snapshot;
        });
        $plain = json_encode(['created'=>gmdate(DATE_ATOM),'plugins'=>$plugins,'versions'=>($this->versions)($plugins)] + $snapshot, JSON_THROW_ON_ERROR);
        $iv = random_bytes(12);
        $cipher = openssl_encrypt($plain,'aes-256-gcm',$this->key,OPENSSL_RAW_DATA,$iv,$tag,self::MAGIC);
        if ($cipher === false || strlen($cipher) + 36 > self::MAX_BYTES) { throw new DomainException('암호화 파일을 생성하지 못했거나 한도를 넘었습니다.'); }
        return self::MAGIC.$iv.$tag.$cipher;
    }

    /** Plan tokens bind the operator, file, and current DB rows. No temporary archive is retained. */
    public function recover(string $file, int $actor, ?string $confirmation = null): array
    {
        if (strlen($file) <= 36 || strlen($file) > self::MAX_BYTES || !str_starts_with($file,self::MAGIC)) {
            throw new DomainException('OJ 데이터 백업 파일(.ojbak, 8 MiB 이하)을 선택하세요.');
        }
        $plain = openssl_decrypt(substr($file,36),'aes-256-gcm',$this->key,OPENSSL_RAW_DATA,substr($file,8,12),substr($file,20,16),self::MAGIC);
        if ($plain === false) { throw new DomainException('다른 사이트의 백업이거나 파일 또는 사이트 암호화 키가 변경되었습니다.'); }
        $data = json_decode($plain,true,32,JSON_THROW_ON_ERROR);
        $scopes = $this->scopes($data['plugins']);
        if (($data['versions'] ?? null) !== ($this->versions)($data['plugins'])) {
            throw new DomainException('플러그인 버전이 백업과 다릅니다. 백업 당시 버전에서 복구한 뒤 업데이트하세요.');
        }
        if (array_keys($data['tables']) !== array_keys($scopes)) { throw new DomainException('백업 범위가 현재 플러그인과 다릅니다.'); }
        $apply = $confirmation !== null;
        return $this->transaction(function () use ($data,$scopes,$actor,$file,$confirmation,$apply) {
            $live = $this->snapshot($scopes,$apply);
            $until = $apply ? (int)strtok($confirmation, '.') : time()+600;
            $token = $until.'.'.hash_hmac('sha256',implode(':',[$until,$actor,hash('sha256',$file),hash('sha256',serialize($live))]),$this->key);
            if ($apply && ($until < time() || !hash_equals($token,$confirmation))) {
                throw new DomainException('파일 또는 대상 데이터가 변경되었거나 미리보기가 만료됐습니다. 다시 검사하세요.');
            }
            if (in_array('oj-ai-dashboard',$data['plugins'],true)) {
                AiDashboardGradeParents::assertRestorable($this->db,$data['tables'],$live,$apply,$data['ai_grade_parents'] ?? null);
            }
            $totals = []; $changed = [];
            foreach ($live as $part => $current) {
                $stored = $data['tables'][$part];
                if (($stored['binding'] ?? null) !== ($current['binding'] ?? null)) {
                    throw new DomainException('현재 플러그인의 설치 원장이 백업과 다릅니다: '.$part);
                }
                if ($stored['schema'] !== $current['schema'] || $stored['columns'] !== $current['columns'] || $stored['pk'] !== $current['pk']) {
                    throw new DomainException('테이블 구조가 백업과 다릅니다: '.$part);
                }
                $columns = $current['columns'];
                $pkIndexes = array_map(static fn($key)=>array_search($key,$columns,true),$current['pk']);
                $index = static fn($row)=>json_encode(array_map(static fn($i)=>$row[$i],$pkIndexes),JSON_THROW_ON_ERROR);
                $existing = [];
                foreach ($current['rows'] as $row) { $existing[$index($row)] = $row; }
                $stats = ['insert'=>0,'update'=>0,'unchanged'=>0,'keep'=>0];
                foreach ($stored['rows'] as $row) {
                    $id = $index($row); $old = $existing[$id] ?? null; unset($existing[$id]);
                    if ($row === $old) { ++$stats['unchanged']; continue; }
                    if ($old !== null) { ArchiveRowIdentity::assertUpdate($part,$columns,$current['pk'],$row,$old); }
                    $op = $old === null ? 'insert' : 'update'; ++$stats[$op];
                    if (!$apply) { continue; }
                    $scope = $scopes[$part];
                    $table = self::name($scope['table']);
                    $decoded = array_map(static fn($v)=>$v === null ? null : base64_decode($v,true),$row);
                    if ($old === null) {
                        $sql = "INSERT INTO $table (".implode(',',array_map(self::name(...),$columns)).') VALUES ('.implode(',',array_fill(0,count($columns),'?')).')';
                        $this->statement($sql,$decoded);
                    } else {
                        $set = []; $keys = []; $values = []; $ids = [];
                        foreach ($columns as $i=>$col) {
                            if (in_array($i,$pkIndexes,true)) { $keys[]=self::name($col).'=?'; $ids[]=$decoded[$i]; }
                            else { $set[]=self::name($col).'=?'; $values[]=$decoded[$i]; }
                        }
                        $this->statement("UPDATE $table SET ".implode(',',$set).' WHERE '.implode(' AND ',$keys).' AND ('.$scope['where'].')',array_merge($values,$ids));
                    }
                    $whereKey = implode(' AND ',array_map(static fn($col)=>self::name($col).'=?',$current['pk']));
                    $actual = $this->statement('SELECT '.implode(',',array_map(self::name(...),$columns))." FROM $table WHERE $whereKey AND (".$scope['where'].')',
                        array_map(static fn($i)=>$decoded[$i],$pkIndexes))->get_result()->fetch_row();
                    if (!$actual || array_map(static fn($v)=>$v === null ? null : (string)$v,$actual) !== $decoded) {
                        throw new DomainException('저장값이 원본과 달라 전체 복구를 취소했습니다: '.$part);
                    }
                    if ($scope['cache'] ?? false) { $changed[$scope['cache']][] = $decoded[array_search($scope['cache_key'],$columns,true)]; }
                }
                $stats['keep'] = count($existing);
                $totals[$part] = $stats;
            }
            return ['created'=>$data['created'],'plugins'=>$data['plugins'],'versions'=>$data['versions'],'counts'=>$totals,'token'=>$token,'cache'=>$changed];
        });
    }
}
