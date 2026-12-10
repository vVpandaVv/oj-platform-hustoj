<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Assessment;

use RuntimeException;
use OjPhysicalComputing\Support\OperationError;

/** One indexed projection for three bounded record types. Detail JSON is never read by a list. */
final class Store
{
    public function __construct(private readonly object $db) {}
    private function table(): string { return '`' . str_replace('`', '``', $this->db->prefix . 'oj_physical_computing_pc_records') . '`'; }
    private function encode(array $v): string { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR); }
    private function rows(mixed $v): array { if (!is_array($v) || $this->db->last_error !== '') { throw new RuntimeException('Physical assessment storage failed.'); } return $v; }
    private function summary(array $r): array
    {
        foreach (['id', 'owner_id', 'teacher_id', 'parent_id', 'class_id', 'group_id', 'revision'] as $k) { $r[$k] = (int) $r[$k]; }
        $r['score'] = $r['score'] === null ? null : (float) $r['score']; return $r;
    }
    public function get(int $id, string $kind): array
    {
        $rows = $this->rows($this->db->get_results($this->db->prepare('SELECT * FROM ' . $this->table() . ' WHERE id=%d AND kind=%s LIMIT 1', $id, $kind), ARRAY_A));
        if (!$rows) { throw new OperationError('not_found', 404, '평가 자료가 없거나 접근할 수 없습니다.'); }
        $row = $rows[0]; $data = json_decode($row['data_json'], true, 64, JSON_THROW_ON_ERROR); unset($row['data_json']);
        return $this->summary($row) + ['data' => $data];
    }
    public function metadata(int $id,string $kind): array
    {
        $rows=$this->rows($this->db->get_results($this->db->prepare('SELECT id,kind,owner_id,teacher_id,parent_id,class_id,group_id,revision,state,board,title,score,created_at,updated_at FROM '.$this->table().' WHERE id=%d AND kind=%s LIMIT 1',$id,$kind),ARRAY_A));
        if(!$rows)throw new OperationError('not_found',404,'평가 자료가 없거나 접근할 수 없습니다.');return $this->summary($rows[0]);
    }
    /** Bounded publication authorization projection: no project, rubric, trace or result JSON. */
    public function publicationScopes(array $ids): array
    {
        if(!$ids||count($ids)>100)throw new \InvalidArgumentException('공개 목록 범위를 확인하세요.');
        $slots=implode(',',array_fill(0,count($ids),'%d'));
        return $this->rows($this->db->get_results($this->db->prepare("SELECT id,group_id,class_id FROM ".$this->table()." WHERE kind='deployment' AND state IN ('open','closed') AND id IN ($slots) LIMIT 100",...$ids),ARRAY_A));
    }
    public function list(string $kind, array $filters, int $before = 0, int $limit = 20): array
    {
        if ($before < 0 || $limit < 1 || $limit > 50) { throw new \InvalidArgumentException('목록 범위를 확인하세요.'); }
        if (isset($filters['scope'])) {
            // Learner view: current groups plus legacy class targets, merged from bounded per-scope key pages.
            if (count($filters) !== 1 || !is_array($filters['scope']) || array_diff(array_keys($filters['scope']), ['group_id','class_id']) !== []) { throw new \InvalidArgumentException('평가 대상 범위 필터를 확인하세요.'); }
            $pairs = [];
            foreach ($filters['scope'] as $column => $ids) { if (!is_array($ids) || count($ids) > 100) { continue; } foreach ($ids as $id) { $pairs[] = [$column, $id]; } }
            if (!$pairs) { return ['items'=>[], 'nextBeforeId'=>null]; }
            $rows = $this->rows($this->db->get_results($this->scopeQuery($kind, $pairs, $before, $limit+1), ARRAY_A));
            $more = count($rows)>$limit; $rows=array_slice($rows,0,$limit);
            $cursor=$more?(int)end($rows)['id']:null;
            if($kind==='deployment')$rows=array_values(array_filter($rows,static fn(array $row):bool=>$row['state']!=='archived'));
            return ['items'=>array_map($this->summary(...),$rows), 'nextBeforeId'=>$cursor];
        }
        $where = ['kind=%s']; $args = [$kind];
        foreach ($filters as $k => $v) {
            if (!in_array($k, ['teacher_id','owner_id','parent_id','class_id','group_id','state'], true)) { throw new \InvalidArgumentException('Invalid assessment filter.'); }
            if (is_array($v)) { if (!$v || count($v)>100) { return ['items'=>[], 'nextBeforeId'=>null]; } $where[]=$k.' IN ('.implode(',',array_fill(0,count($v),$k==='state'?'%s':'%d')).')'; array_push($args,...$v); }
            else { $where[] = $k . ($k === 'state' ? '=%s' : '=%d'); $args[] = $v; }
        }
        if ($before) { $where[] = 'id<%d'; $args[] = $before; } $args[] = $limit+1;
        $query=$this->db->prepare('SELECT id,kind,owner_id,teacher_id,parent_id,class_id,group_id,revision,state,board,title,score,created_at,updated_at FROM ' . $this->table() . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT %d', ...$args);
        if(isset($filters['class_id'])&&is_array($filters['class_id'])){
            if(count($filters)!==1)throw new \InvalidArgumentException('수업 범위 목록 필터를 확인하세요.');
            $query=$this->scopeQuery($kind,array_map(fn($id)=>['class_id',$id],$filters['class_id']),$before,$limit+1);
        }
        $rows = $this->rows($this->db->get_results($query, ARRAY_A));
        $more = count($rows)>$limit; $rows=array_slice($rows,0,$limit);
        return ['items'=>array_map($this->summary(...),$rows), 'nextBeforeId'=>$more?(int)end($rows)['id']:null];
    }
    /** @param list<array{0:'class_id'|'group_id',1:mixed}> $pairs */
    private function scopeQuery(string $kind,array $pairs,int $before,int $limit): string
    {
        $seen=[];$parts=[];
        foreach($pairs as $i=>[$column,$id]){
            if(!in_array($column,['class_id','group_id'],true)||!is_int($id)||$id<1)throw new \InvalidArgumentException('평가 대상 범위를 확인하세요.');
            if(isset($seen[$column.':'.$id]))throw new \InvalidArgumentException('중복 평가 대상 범위를 확인하세요.');$seen[$column.':'.$id]=true;
            $args=[$kind,$id];if($before)$args[]=$before;$args[]=$limit;
            $parts[]='SELECT id FROM ('.$this->db->prepare('SELECT id FROM '.$this->table().' WHERE kind=%s AND '.$column.'=%d'.($before?' AND id<%d':'').' ORDER BY id DESC LIMIT %d',...$args).') AS pc_scope_'.$i;
        }
        $columns=implode(',',array_map(fn($c)=>'r.'.$c,['id','kind','owner_id','teacher_id','parent_id','class_id','group_id','revision','state','board','title','score','created_at','updated_at']));
        // At most 100*(limit+1) covering keys per scope type enter the merge, even with a long history.
        return 'SELECT '.$columns.' FROM '.$this->table().' r INNER JOIN (SELECT id FROM ('.implode(' UNION ALL ',$parts).') pc_candidates ORDER BY id DESC LIMIT '.$limit.') pc_visible ON r.id=pc_visible.id ORDER BY r.id DESC';
    }
    public function findSubmission(int $deployment, int $user, string $token): ?array
    {
        $rows=$this->rows($this->db->get_results($this->db->prepare("SELECT id FROM " . $this->table() . " WHERE kind='submission' AND parent_id=%d AND owner_id=%d AND token=%s LIMIT 1",$deployment,$user,$token),ARRAY_A));
        return $rows ? $this->get((int)$rows[0]['id'],'submission') : null;
    }
    public function deployedRevision(int $sheet, int $owner, string $token): ?array
    {
        $rows=$this->rows($this->db->get_results($this->db->prepare("SELECT id FROM ".$this->table()." WHERE kind='deployment' AND parent_id=%d AND owner_id=%d AND token=%s LIMIT 1",$sheet,$owner,$token),ARRAY_A));
        return $rows ? $this->get((int)$rows[0]['id'],'deployment') : null;
    }
    /** A single aggregate for one teacher page, with the same provenance as individual receipts. */
    public function receiptCounts(bool $bySheet, array $ids, int $teacher, array $groups, array $classes): array
    {
        if (!$ids || (!$groups && !$classes)) return [];
        if (count($ids)>50 || count($groups)>500 || count($classes)>500) throw new \InvalidArgumentException('제출 집계 범위를 확인하세요.');
        $slots=static fn(array $values):string=>implode(',',array_fill(0,count($values),'%d'));
        $column=$bySheet?'d.parent_id':'d.id';$table=$this->table();
        $where=[];$args=[$teacher,...$ids];
        if ($groups) { $where[]='d.group_id IN ('.$slots($groups).')';array_push($args,...$groups); }
        if ($classes) { $where[]='(d.group_id=0 AND d.class_id IN ('.$slots($classes).'))';array_push($args,...$classes); }
        // Count receipt records (including resubmissions), not learners or a page of roster rows.
        $sql="SELECT $column AS item_id,COUNT(s.id) AS receipts,MIN(d.id) AS first_id,MAX(d.id) AS last_id
            FROM $table d LEFT JOIN $table s ON s.kind='submission' AND s.parent_id=d.id AND s.teacher_id=d.teacher_id
            AND s.class_id=d.class_id AND s.group_id=d.group_id
            WHERE d.kind='deployment' AND d.teacher_id=%d AND $column IN (".$slots($ids).') AND ('.implode(' OR ',$where).") GROUP BY $column";
        return array_column($this->rows($this->db->get_results($this->db->prepare($sql,...$args),ARRAY_A)),null,'item_id');
    }
    public function receipts(array $deployment, int $before, int $limit): array
    {
        if ($before < 0 || $limit < 1 || $limit > 50) { throw new \InvalidArgumentException('목록 범위를 확인하세요.'); }
        $sql = "SELECT id,owner_id,created_at FROM ".$this->table()." WHERE kind='submission' AND parent_id=%d AND teacher_id=%d AND group_id=%d AND class_id=%d";
        $args = [$deployment['id'], $deployment['teacher_id'], $deployment['group_id'], $deployment['class_id']];
        if ($before) { $sql .= ' AND id<%d'; $args[] = $before; }
        $args[] = $limit+1;
        $rows = $this->rows($this->db->get_results($this->db->prepare($sql.' ORDER BY id DESC LIMIT %d', ...$args), ARRAY_A));
        return ['items'=>array_slice($rows,0,$limit), 'nextBeforeId'=>count($rows)>$limit ? (int)$rows[$limit-1]['id'] : null];
    }
    public function receipt(array $deployment, int $id): array
    {
        $sql = "SELECT id,board,created_at,JSON_EXTRACT(data_json,'$.project.files') AS files,
            JSON_OBJECT('text',JSON_EXTRACT(data_json,'$.explanation')) AS explanation,
            JSON_EXTRACT(data_json,'$.objective.scenarios') AS scenarios,JSON_EXTRACT(data_json,'$.objective._visibility') AS visibility
            FROM ".$this->table()." WHERE kind='submission' AND id=%d AND parent_id=%d AND teacher_id=%d AND group_id=%d AND class_id=%d";
        $rows = $this->rows($this->db->get_results($this->db->prepare($sql,$id,$deployment['id'],$deployment['teacher_id'],$deployment['group_id'],$deployment['class_id']),ARRAY_A));
        if (!$rows) { throw new OperationError('not_found',404,'이 배포의 제출을 찾을 수 없습니다.'); }
        $r = $rows[0];
        $decode = static fn ($json) => json_decode($json ?? 'null',true,64,JSON_THROW_ON_ERROR);
        return ['id'=>(int)$r['id'],'board'=>$r['board'],'created_at'=>$r['created_at'],'data'=>[
            'project'=>['files'=>$decode($r['files'])], 'explanation'=>$decode($r['explanation'])['text'],
            'objective'=>['scenarios'=>DeploymentReport::publicChecks(['scenarios'=>$decode($r['scenarios']),'_visibility'=>$decode($r['visibility'])])]]];
    }
    public function latestForRoster(int $deployment,array $users,?array $receiptScope=null): array
    {
        if (!$users) return [];
        if (count($users)>50) throw new \InvalidArgumentException('학생 명단 범위를 확인하세요.');
        $slots=implode(',',array_fill(0,count($users),'%d'));
        $column=$receiptScope?'r.created_at':'r.state';
        $sql="SELECT r.id,r.owner_id,$column FROM ".$this->table()." r INNER JOIN (SELECT MAX(id) id FROM ".$this->table()." WHERE kind='submission' AND parent_id=%d AND owner_id IN ($slots)";
        $args=[$deployment,...$users];
        if($receiptScope){
            $sql.=' AND teacher_id=%d AND group_id=%d AND class_id=%d';
            array_push($args,$receiptScope['teacher_id'],$receiptScope['group_id'],$receiptScope['class_id']);
        }
        $sql.=' GROUP BY owner_id) picked ON picked.id=r.id';
        return array_column($this->rows($this->db->get_results($this->db->prepare($sql,...$args),ARRAY_A)),null,'owner_id');
    }
    /**
     * D-016 result rows for one authorized roster page (at most 50 learners): the latest in-scope submission and only its
     * review and automatic score. Project files, explanations and traces are never read here.
     */
    public function resultsForRoster(array $deployment,array $users): array
    {
        if (!$users) return [];
        if (count($users)>50) throw new \InvalidArgumentException('학생 명단 범위를 확인하세요.');
        $slots=implode(',',array_fill(0,count($users),'%d'));$table=$this->table();
        // D-017: the publication choices and review version are small scalars wrapped in one object so MySQL and SQLite agree.
        $sql="SELECT r.id,r.owner_id,r.revision,r.state,r.created_at,r.updated_at,JSON_EXTRACT(r.data_json,'$.review') AS review,JSON_EXTRACT(r.data_json,'$.objective.score') AS objective_score,
            JSON_OBJECT('reviewVersion',JSON_EXTRACT(r.data_json,'$.reviewVersion'),'scope',JSON_EXTRACT(r.data_json,'$.releaseScope'),'feedback',JSON_EXTRACT(r.data_json,'$.releaseFeedback'),
            'notes',JSON_EXTRACT(r.data_json,'$.releaseIncludesNotes'),'note',JSON_EXTRACT(r.data_json,'$.publishedNote'),'published',CASE WHEN JSON_EXTRACT(r.data_json,'$.publishedReview') IS NULL THEN 0 ELSE 1 END) AS publication
            FROM $table r INNER JOIN (SELECT MAX(id) id FROM $table WHERE kind='submission' AND parent_id=%d AND teacher_id=%d AND group_id=%d AND class_id=%d AND owner_id IN ($slots) GROUP BY owner_id) picked ON picked.id=r.id";
        return array_column($this->rows($this->db->get_results($this->db->prepare($sql,$deployment['id'],$deployment['teacher_id'],$deployment['group_id'],$deployment['class_id'],...$users),ARRAY_A)),null,'owner_id');
    }
    /**
     * D-017: the teacher's note row per learner of one roster page (at most 50), in one query. Only the saved sentence and the
     * small keys that decide whether its evidence still matches are read; proof text stays in the per-student request.
     */
    public function notesForRoster(array $deployment,array $users): array
    {
        if (!$users) return [];
        if (count($users)>50) throw new \InvalidArgumentException('학생 명단 범위를 확인하세요.');
        $slots=implode(',',array_fill(0,count($users),'%d'));
        $sql="SELECT id,owner_id,teacher_id,parent_id,group_id,class_id,state,revision,JSON_OBJECT('text',JSON_EXTRACT(data_json,'$.text'),'submissionId',JSON_EXTRACT(data_json,'$.submissionId'),
            'reviewVersion',JSON_EXTRACT(data_json,'$.reviewVersion'),'sourceVersion',JSON_EXTRACT(data_json,'$.sourceVersion')) AS note
            FROM ".$this->table()." WHERE kind='pupilnote' AND parent_id=%d AND owner_id IN ($slots) ORDER BY id DESC";
        $notes=[];
        foreach ($this->rows($this->db->get_results($this->db->prepare($sql,$deployment['id'],...$users),ARRAY_A)) as $row) {
            $owner=(int)$row['owner_id'];if (isset($notes[$owner])) continue;
            $notes[$owner]=['id'=>(int)$row['id'],'teacher_id'=>(int)$row['teacher_id'],'parent_id'=>(int)$row['parent_id'],'group_id'=>(int)$row['group_id'],'class_id'=>(int)$row['class_id'],
                'state'=>$row['state'],'revision'=>(int)$row['revision']]+json_decode($row['note'],true,8,JSON_THROW_ON_ERROR);
        }
        return $notes;
    }
    /** Latest submission metadata for exact (deployment, student) page keys, before checking ownership. */
    public function workspaceLatest(array $keys, bool $teacher): array
    {
        if (!$keys) { return []; }
        if (count($keys) > 200) { throw new \InvalidArgumentException('Invalid workspace page size.'); }
        $users = [];
        foreach ($keys as [$deployment, $student]) { $users[$deployment][$student] = $student; }
        $table = $this->table();
        $parts = $args = [];
        foreach ($users as $deployment => $members) {
            $slots = implode(',', array_fill(0, count($members), '%d'));
            $parts[] = "SELECT MAX(id) AS id FROM $table WHERE kind='submission' AND parent_id=%d AND owner_id IN ($slots) GROUP BY owner_id";
            array_push($args, $deployment, ...array_values($members));
        }
        $sql = 'SELECT r.id,r.owner_id,r.parent_id,r.teacher_id,r.group_id,r.class_id,r.state,r.revision,r.source_hash,r.created_at,r.updated_at'
            . ($teacher ? '' : ',d.id AS deployment_id,d.group_id AS deployment_group,d.class_id AS deployment_class')
            . " FROM $table r INNER JOIN (" . implode(' UNION ALL ', $parts) . ') picked ON picked.id=r.id'
            . ($teacher ? '' : " LEFT JOIN $table d ON d.id=r.parent_id AND d.kind='deployment'");
        $latest = [];
        foreach ($this->rows($this->db->get_results($this->db->prepare($sql, ...$args), ARRAY_A)) as $row) {
            $latest[$row['parent_id']][$row['owner_id']] = $row;
        }
        return $latest;
    }

    /** Read only the authorized revision and review fields, never the project, trace or feedback. */
    public function workspaceReviews(array $revisions, bool $previousPublic, bool $teacher = false): array
    {
        if (!$revisions) { return []; }
        if (count($revisions) > 200) { throw new \InvalidArgumentException('Invalid workspace page size.'); }
        $path = $previousPublic ? '$.publishedReview' : '$.review';
        $args = [$path,$path.'.feedbackApproved',$path.'.feedbackApproved',$path.'.feedback'];
        foreach ($revisions as $id => $revision) { array_push($args, $id, $revision); }
        $slots = implode(',', array_fill(0, count($revisions), '(%d,%d)'));
        $noteVisible=$teacher?"state='released'":'1=1';
        $feedbackVisible=$teacher?'1=1':"(JSON_EXTRACT(data_json,'$.releaseFeedback') IS NULL OR JSON_EXTRACT(data_json,'$.releaseFeedback')<>FALSE)";
        $sql = "SELECT id, JSON_REMOVE(JSON_EXTRACT(data_json,%s),'$.feedback','$.feedbackApproved','$.feedbackApprovedAt','$.feedbackApprovedBy','$.reviewerId','$.confirmedAt') AS grade_review,CASE WHEN JSON_EXTRACT(data_json,%s) IS NULL OR JSON_EXTRACT(data_json,CONCAT(%s,'.feedbackApproved'))=TRUE THEN JSON_UNQUOTE(JSON_EXTRACT(data_json,%s)) END AS approved_feedback,CASE WHEN ($noteVisible) AND JSON_EXTRACT(data_json,'$.releaseIncludesNotes')=TRUE THEN JSON_UNQUOTE(JSON_EXTRACT(data_json,'$.publishedNote')) END AS approved_note,JSON_OBJECT('scope',JSON_EXTRACT(data_json,'$.releaseScope')) AS release_scope FROM " . $this->table()
            . " WHERE kind='submission' AND (id,revision) IN ($slots)";
        $rows = $this->rows($this->db->get_results($this->db->prepare($sql, ...$args), ARRAY_A));
        if (count($rows) !== count($revisions)) { throw new RuntimeException('Workspace review changed.'); }
        $reviews = [];
        foreach ($rows as $row) {
            $reviews[$row['id']] = $row['grade_review'] === null ? null : json_decode($row['grade_review'], true, 64, JSON_THROW_ON_ERROR);
            if (is_array($reviews[$row['id']]) && is_string($row['approved_feedback']??null)) $reviews[$row['id']]['_approvedFeedback']=$row['approved_feedback'];
            if (is_array($reviews[$row['id']]) && is_string($row['approved_note']??null)) $reviews[$row['id']]['_approvedNote']=$row['approved_note'];
            // D-017: a result released as 총점 only carries that choice so the learner gradebook omits the criteria.
            if (is_array($reviews[$row['id']]) && (json_decode((string) ($row['release_scope'] ?? '{}'), true)['scope'] ?? null) === 'total') { $reviews[$row['id']]['_scopeTotal'] = true; }
        }
        return $reviews;
    }
    /** The indexed native generation ledger contains no project or student answer JSON. */
    public function participation(int $deployment,int $actor,?string $generation=null): ?array
    {
        $where="kind='participation' AND parent_id=%d AND owner_id=%d";$args=[$deployment,$actor];
        if($generation!==null){$where.=' AND token=%s';$args[]=$generation;}
        $rows=$this->rows($this->db->get_results($this->db->prepare('SELECT id,kind,owner_id,teacher_id,parent_id,class_id,group_id,revision,state,board,title,score,token,created_at,updated_at FROM '.$this->table().' WHERE '.$where.' ORDER BY id DESC LIMIT 1',...$args),ARRAY_A));
        return $rows?$this->summary($rows[0])+['data'=>[]]:null;
    }
    public function insert(string $kind, array $meta, array $data): array
    {
        $now=gmdate('Y-m-d H:i:s');
        $row=array_merge(['kind'=>$kind,'owner_id'=>0,'teacher_id'=>0,'parent_id'=>0,'class_id'=>0,'group_id'=>0,'revision'=>1,'state'=>'draft','board'=>'microbit','title'=>'','score'=>null,'token'=>bin2hex(random_bytes(16)),'source_hash'=>Schema::hash($data),'created_at'=>$now,'updated_at'=>$now],$meta,['data_json'=>$this->encode($data)]);
        if($this->db->insert($this->db->prefix.'oj_physical_computing_pc_records',$row)!==1) { throw new RuntimeException('Physical assessment insert failed.'); }
        return $this->get((int)$this->db->insert_id,$kind);
    }
    public function update(array $record, string $state, array $data, ?float $score = null): array
    {
        $changed=$this->db->query($this->db->prepare('UPDATE '.$this->table().' SET state=%s,data_json=%s,source_hash=%s,title=%s,score='.($score===null?'NULL':'%f').',revision=revision+1,updated_at=%s WHERE id=%d AND kind=%s AND revision=%d', ...array_merge([$state,$this->encode($data),Schema::hash($data),$data['exercise']['title']??$record['title']],$score===null?[]:[$score],[gmdate('Y-m-d H:i:s'),$record['id'],$record['kind'],$record['revision']])));
        if($changed===false) { throw new RuntimeException('Physical assessment update failed.'); }
        if($changed!==1) { throw new OperationError('conflict',409,'다른 창에서 변경되었습니다. 최신 내용을 다시 불러오세요.'); }
        return $this->get($record['id'],$record['kind']);
    }
    public function transaction(callable $work): mixed
    {
        $engine=$this->rows($this->db->get_results($this->db->prepare('SHOW TABLE STATUS WHERE Name=%s',$this->db->prefix.'oj_physical_computing_pc_records'),ARRAY_A));
        if(count($engine)!==1||strcasecmp((string)($engine[0]['Engine']??''),'InnoDB')!==0)throw new OperationError('storage_unavailable',503,'평가 기록의 InnoDB 저장소 상태를 확인해 주세요.');
        if($this->db->query('START TRANSACTION')===false)throw new RuntimeException('Transaction failed.');
        try{$v=$work();if($this->db->query('COMMIT')===false)throw new RuntimeException('Commit failed.');return $v;}
        catch(\Throwable $e){$this->db->query('ROLLBACK');throw $e;}
    }
    public function lock(array $record): void
    {
        $rows=$this->rows($this->db->get_results($this->db->prepare('SELECT revision FROM '.$this->table().' WHERE id=%d AND revision=%d FOR UPDATE',$record['id'],$record['revision']),ARRAY_A));
        if(!$rows)throw new OperationError('conflict',409,'평가지가 변경되었습니다. 다시 검증해 주세요.');
    }
}
