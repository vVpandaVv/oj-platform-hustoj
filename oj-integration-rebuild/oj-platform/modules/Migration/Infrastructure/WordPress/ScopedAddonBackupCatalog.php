<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

use DomainException;
use stdClass;
use Throwable;

/**
 * Pure selection plan, never an authorization decision. Roots must be computed by the platform.
 * WordPress add-on tables and the platform's unprefixed sharing DB must not be joined by guesswork:
 * sharedItems contains IDs already verified against the platform's fixed school ownership records.
 * Execute every guard, read selected rows/files in one consistent snapshot, and call sanitizeRow().
 */
final class ScopedAddonBackupCatalog
{
    private string $prefix;
    private array $roots;
    private array $columns;
    private array $tables=[];
    private array $guards=[];
    private array $files=[];
    private array $exclusions=[];

    public static function plan(string $prefix,array $rootSets,array $activeAddonIds,array $columnsByTable): array
    {
        $self=new self();
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,59}$/D',$prefix)) { throw new DomainException('WordPress 자료의 테이블 접두어를 확인하세요.'); }
        $self->prefix=$prefix; $self->roots=self::roots($rootSets); $self->columns=[];
        foreach ($columnsByTable as $table=>$columns) {
            if (!is_string($table) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/D',$table)
                || !is_array($columns) || !array_is_list($columns) || !$columns || count($columns)>512
                || count(array_unique($columns,SORT_REGULAR))!==count($columns)) { throw new DomainException('백업 스키마의 테이블·열 목록을 확인하세요.'); }
            foreach ($columns as $column) { if (!is_string($column) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D',$column)) { throw new DomainException('백업 스키마의 열 이름을 확인하세요.'); } }
            $self->columns[$table]=$columns;
        }
        $registry=require dirname(__DIR__,4).'/config/backup-addons.php';
        if (!array_is_list($activeAddonIds) || count($activeAddonIds)>count($registry)
            || count(array_unique($activeAddonIds,SORT_REGULAR))!==count($activeAddonIds)) { throw new DomainException('백업 애드온 선택을 확인하세요.'); }
        foreach ($activeAddonIds as $addon) {
            if (!is_string($addon) || !isset($registry[$addon])) { throw new DomainException('등록되지 않은 백업 애드온입니다.'); }
            if ($addon==='oj-ai-dashboard') { $self->exclude($addon,'all','AI 데이터는 별도 설치 바인딩·소유 관계 선택기를 반드시 사용합니다.'); continue; }
            $self->addon($addon,$registry[$addon]);
        }
        return ['tables'=>$self->tables,'guards'=>$self->guards,'files'=>$self->files,
            'metadata'=>['version'=>1,'mode'=>$self->roots['mode'],'resume_jobs'=>false,
                'exclusions'=>$self->exclusions,'partial'=>$self->exclusions!==[],
                'requires_sanitization'=>true,'requires_current_authority'=>true,
                'file_root_and_hash_validation_required'=>true,'author_school_inference'=>false]];
    }

    /** Secret/token columns and structured columns of one add-on table, shared by export and same-site restore. */
    public static function columnPolicy(string $suffix,array $columns): array
    {
        $replace=[]; $json=[];
        foreach ($columns as $column) {
            if (preg_match('/(?:token|nonce|secret|password|credential|lease|reservation|request|idempotency|dedupe|session_uid|confirmation_key|source_url|join_code|invite_code)/i',$column)) {
                $replace[$column]=str_contains($column,'lease') || str_contains($column,'reservation') || str_contains($column,'idempotency')?null:''; continue;
            }
            if (str_ends_with($column,'_json') || in_array($column,['settings','snapshot','grade','teacher_grade','published_grade','ledger','question_bases','note_record','document','workflow_snapshot','rubric','blueprint','materials','content_map','payload'],true)
                || ($suffix==='teaching_tools_sessions' && $column==='state') || ($suffix==='teaching_tools_session_participants' && $column==='data')) { $json[]=$column; }
        }
        return ['replacements'=>$replace,'jsonColumns'=>$json];
    }

    /** The sanitizeRow() scope of a whole add-on table; restore re-sanitizes live rows with the very same rules. */
    public static function tableScope(string $table,string $suffix,array $columns): array
    {
        ['replacements'=>$replace,'jsonColumns'=>$json]=self::columnPolicy($suffix,$columns);
        return ['table'=>$table,'projection'=>array_values(array_diff($columns,array_keys($replace))),'columns'=>$columns,
            'replacements'=>$replace,'jsonColumns'=>$json,'serializedColumns'=>$suffix==='postmeta'?['meta_value']:[],
            'suspendColumns'=>array_values(array_intersect($columns,['status','state']))];
    }

    /** SELECT only projection, then sanitize. Excluded secrets never leave MySQL. */
    public static function sanitizeRow(array $scope,array $row): array
    {
        if (array_diff(array_keys($row),$scope['projection']) || array_diff($scope['projection'],array_keys($row))) {
            throw new DomainException('안전한 백업 조회 열과 실제 행이 다릅니다.');
        }
        foreach ($scope['jsonColumns'] as $column) {
            if (!isset($row[$column]) || $row[$column]==='') { continue; }
            if (!is_string($row[$column]) || strlen($row[$column])>16777216) { throw new DomainException('백업 JSON 자료의 크기를 확인하세요.'); }
            try {
                self::jsonComplexity($row[$column]);
                $value=json_decode($row[$column],false,64,JSON_THROW_ON_ERROR); $count=0;
                $value=self::redact($value,$count);
                $row[$column]=json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
            } catch (Throwable $error) { throw new DomainException('백업 구조화 자료의 비밀값 제거를 완료하지 못했습니다.',0,$error); }
        }
        foreach ($scope['serializedColumns']??[] as $column) {
            $text=$row[$column]??null;
            if (!is_string($text) || !preg_match('/^a:[0-9]+:/D',$text)) { continue; }
            if (strlen($text)>16777216 || substr_count($text,';')+substr_count($text,'{')>100000) { throw new DomainException('직렬화된 백업 자료의 한도를 확인하세요.'); }
            $value=@unserialize($text,['allowed_classes'=>false,'max_depth'=>64]);
            if (!is_array($value)) { throw new DomainException('직렬화된 백업 자료를 확인하세요.'); }
            $count=0; $row[$column]=serialize(self::redact($value,$count));
        }
        $row=array_replace($row,$scope['replacements']);
        $identity=json_encode(array_intersect_key($row,array_flip(['id','run_id','revision','evaluation_id','user_id','session_id'])),JSON_THROW_ON_ERROR);
        foreach ($scope['replacements'] as $column=>$replacement) {
            if ($column==='join_code') {
                $id=$row['id']??0;
                if (!is_numeric($id) || (int)$id<1 || strlen($encoded=base_convert((string)$id,10,36))>7) { throw new DomainException('교실 도구의 복구 전용 방 표식을 만들지 못했습니다.'); }
                $row[$column]='!'.str_pad($encoded,7,'0',STR_PAD_LEFT);
            } elseif ($column==='invite_code') {
                $row[$column]='!backup-'.base_convert((string)($row['id']??0),10,36);
            } elseif ($column==='token' || in_array($column,['request_id','request_key','request_key_hash'],true)) {
                $row[$column]='!backup-'.substr(hash('sha256',$scope['table'].':'.$column.':'.$identity),0,56);
            }
        }
        // Restored snapshots never revive an executing interview, room, typing run or worker.
        foreach ($scope['suspendColumns'] as $column) {
            if (isset($row[$column]) && in_array($row[$column],['processing','running','leased','active','in_progress','pending','queued','starting'],true)) {
                $row[$column]='interrupted';
            }
        }
        $ordered=[];
        foreach ($scope['columns'] as $column) { $ordered[$column]=$row[$column]; }
        return $ordered;
    }

    private static function redact(mixed $value,int &$count,int $depth=0): mixed
    {
        if (++$count>100000 || $depth>64 || is_object($value) && !$value instanceof stdClass) { throw new DomainException('백업 구조화 자료의 항목 수·깊이·객체 종류를 확인하세요.'); }
        if ($value instanceof stdClass) {
            foreach (get_object_vars($value) as $key=>$child) {
                $keyPlain=strtolower(preg_replace('/[^a-z0-9]/i','',$key));
                if (preg_match('/(?:token|nonce|secret|password|credential|authorization|apikey|privatekey|joincode|invitecode|reservation|lease|idempotency|requestkey|requestid|sessionuid|snmpcommunity|communitystring|presharedkey|wifiPassword)/i',$keyPlain)) { unset($value->{$key}); }
                else { $value->{$key}=self::urlValue($key,self::redact($child,$count,$depth+1)); }
            }
        } elseif (is_array($value)) {
            foreach ($value as $key=>&$child) {
                if (is_string($key) && preg_match('/(?:token|nonce|secret|password|credential|authorization|apikey|privatekey|joincode|invitecode|reservation|lease|idempotency|requestkey|requestid|sessionuid|snmpcommunity|communitystring|presharedkey)/i',preg_replace('/[^a-z0-9]/i','',$key))) { unset($value[$key]); }
                else { $child=self::urlValue((string)$key,self::redact($child,$count,$depth+1)); }
            }
            unset($child);
        }
        return $value;
    }
    private static function urlValue(string $key,mixed $value): mixed
    {
        if (!is_string($value) || !in_array(strtolower($key),['url','src','href','poster','thumbnail','imageurl','backgroundurl'],true)) { return $value; }
        $at=strpos($value,'?');
        if ($at===false) { return $value; }
        $query=substr($value,$at+1); $tail='';
        if (($fragment=strpos($query,'#'))!==false) { $tail=substr($query,$fragment); $query=substr($query,0,$fragment); }
        $parts=explode('&',$query); $safe=[];
        foreach ($parts as $part) {
            $name=strtolower(rawurldecode(explode('=',$part,2)[0]));
            if (preg_match('/(?:token|nonce|signature|secret|password|apikey|auth|credential)/i',$name)
                || ($name==='code' && str_contains($query,'teaching_tools_whiteboard_image'))) { continue; }
            $safe[]=$part;
        }
        return substr($value,0,$at).($safe?'?'.implode('&',$safe):'').$tail;
    }
    private static function jsonComplexity(string $json): void
    {
        $quoted=false; $escaped=false; $count=0;
        for ($i=0,$length=strlen($json);$i<$length;++$i) {
            $c=$json[$i];
            if ($quoted) { if ($escaped) { $escaped=false; } elseif ($c==='\\') { $escaped=true; } elseif ($c==='"') { $quoted=false; } continue; }
            if ($c==='"') { $quoted=true; }
            if (($c===',' || $c===':' || $c==='[' || $c==='{') && ++$count>100000) { throw new DomainException('백업 JSON 구조의 항목 수가 너무 많습니다.'); }
        }
    }

    private function addon(string $addon,array $config): void
    {
        switch ($addon) {
            case 'edu-games': $this->games($addon); break;
            case 'focus-tracker':
                $r=$this->root($addon,'focus_tracker_activities','owner_user_id',['context_type','context_id']);
                $this->add($addon,'focus_tracker_activities',$r,['id','owner_user_id','context_type','context_id']);
                foreach (['focus_tracker_scores','focus_tracker_teacher_journal'] as $table) { $this->add($addon,$table,$this->child($table,'activity_id','focus_tracker_activities',$r),['activity_id']); }
                $this->add($addon,'focus_tracker_daily_statistics',$this->context('focus_tracker_daily_statistics','scope_type','scope_id'),['scope_type','scope_id']);
                $this->exclude($addon,'raw_sessions_events','원시 브라우저 세션·추적 이벤트·확인 요청은 관찰 요약과 교사 기록과 분리하며 실행 상태를 복구하지 않습니다.'); break;
            case 'learning-materials':
                $r=$this->root($addon,'learning_materials','uploaded_by_user_id',null,'material');
                $groupRefs=array_map(static fn($id)=>str_starts_with((string)$id,'group:')?(string)$id:'group:'.$id,$this->roots['groups']);
                $r=self::any($r,$this->via('learning_materials','id','learning_material_groups','material_id',$this->set('learning_material_groups','group_id',$groupRefs)));
                if ($this->add($addon,'learning_materials',$r,['id','uploaded_by_user_id','storage_filename'])) {
                    $this->file($addon,'learning_materials','id','storage_filename','learning-materials-private','LearningMaterials\\Materials\\Material_Storage::open',null,'file_size');
                }
                $links=$this->child('learning_material_groups','material_id','learning_materials',$r);
                if (!$this->global()) {
                    $author=$this->roots['mode']==='own'?$this->set('learning_materials','uploaded_by_user_id',[$this->roots['actor']]):self::none();
                    $links=self::all($links,self::any($this->set('learning_material_groups','group_id',$groupRefs),$this->child('learning_material_groups','material_id','learning_materials',$author)));
                }
                $this->add($addon,'learning_material_groups',$links,['material_id','group_id']); break;
            case 'oj-code-arena':
                $r=$this->root($addon,'oj_code_arena_sessions','owner_id',['context_type','context_id']);
                $this->add($addon,'oj_code_arena_sessions',$r,['id','owner_id','context_type','context_id']);
                $rounds=$this->child('oj_code_arena_rounds','session_id','oj_code_arena_sessions',$r);
                $this->add($addon,'oj_code_arena_rounds',$rounds,['id','session_id']);
                $this->add($addon,'oj_code_arena_round_players',$this->child('oj_code_arena_round_players','round_id','oj_code_arena_rounds',$rounds),['round_id','user_id']);
                $this->add($addon,'oj_code_arena_problems',$this->root($addon,'oj_code_arena_problems','created_by',null,'bank_problem'),['id','created_by']);
                $this->exclude($addon,'live_rooms_presence','진행 중인 실시간 엔진·접속·일회성 이벤트·서버 키는 복구하지 않습니다.'); break;
            case 'oj-code-lab':
                $r=$this->root($addon,'oj_code_lab_projects','owner_user_id',['context_type','context_id'],'template');
                $this->add($addon,'oj_code_lab_projects',$r,['id','owner_user_id','context_type','context_id']);
                foreach (['oj_code_lab_project_work','oj_code_lab_project_submissions'] as $table) { $this->add($addon,$table,$this->child($table,'project_id','oj_code_lab_projects',$r),['project_id','user_id']); }
                $this->add($addon,'oj_code_lab_notebooks',$this->personal('oj_code_lab_notebooks','user_id'),['id','user_id']);
                $datasets=$this->root($addon,'oj_code_lab_datasets','created_by',null,'dataset');
                $this->add($addon,'oj_code_lab_datasets',$datasets,['id','created_by','upload_key']);
                $this->add($addon,'oj_code_lab_uploads',$this->child('oj_code_lab_uploads','upload_key','oj_code_lab_datasets',$datasets,'upload_key'),['upload_key','content']);
                $this->exclude($addon,'download_cache','URL·Kaggle 인증 정보와 외부 원본·재다운로드 가능한 캐시는 포함하지 않습니다.'); break;
            case 'oj-essay-interview': $this->essay($addon); break;
            case 'oj-ml-playgrounds': $this->ml($addon); break;
            case 'oj-os-lab':
                $this->add($addon,'oj_os_lab_projects',$this->personal('oj_os_lab_projects','user_id'),['id','user_id']); break;
            case 'oj-network-lab':
                $this->add($addon,'oj_network_lab_projects',$this->personal('oj_network_lab_projects','user_id'),['id','user_id','project_json']);
                $this->exclude($addon,'credentials','장비·무선·SNMP·VPN 비밀값은 구조화 프로젝트에서 제거하며 인증 정보는 복구 후 다시 입력합니다.'); break;
            case 'oj-physical-computing': $this->physical($addon); break;
            case 'oj-primm':
                $r=$this->root($addon,'oj_primm_activities','creator_user_id',['context_type','context_id']);
                $this->add($addon,'oj_primm_activities',$r,['id','creator_user_id','context_type','context_id']);
                $attempts=$this->child('oj_primm_attempts','activity_id','oj_primm_activities',$r);
                $this->add($addon,'oj_primm_attempts',$attempts,['id','activity_id','user_id']);
                $this->add($addon,'oj_primm_events',$this->child('oj_primm_events','attempt_id','oj_primm_attempts',$attempts),['attempt_id','user_id']);
                $this->add($addon,'oj_primm_reports',$this->child('oj_primm_reports','activity_id','oj_primm_activities',$r),['activity_id']);
                $this->exclude($addon,'worker_leases','생성·연습 작업의 임대·재시도·제어 상태는 복구하지 않습니다.'); break;
            case 'teaching-tools': $this->teaching($addon); break;
            case 'readcontents-library': $this->reading($addon,$config); break;
            case 'oj-research':
                $this->posts($addon,['ojr_share_design'],null,[]);
                $this->exclude($addon,'research_participation','철회·동의·가명 연결·연구 참가자 원장을 복구해 철회된 참여를 부활시키지 않습니다. 연구 설계 글만 포함합니다.'); break;
            case 'oj-concept-lab': case 'oj-logic-lab': break;
            default: throw new DomainException('백업 애드온의 범위 선택기를 확인하세요.');
        }
        if (!empty($config['design_kind'])) { $this->posts($addon,[],$config['design_kind'],[]); }
        if ($config['options']) { $this->exclude($addon,'options','혼합된 사이트·학교 설정과 자격 증명은 개별 애드온 자료에 섞지 않습니다. 플랫폼 설정 백업에서 별도로 처리합니다.'); }
        if (in_array($addon,['oj-concept-lab','oj-logic-lab','oj-network-lab','oj-os-lab'],true)) { $this->exclude($addon,'browser_local_drafts','학생 기기에만 있는 localStorage·브라우저 초안은 서버가 수집할 수 없습니다.'); }
    }

    private function games(string $addon): void
    {
        foreach (['edu_games_scores','edu_games_progress','edu_games_ai_model_lab_attempts'] as $table) { $this->add($addon,$table,$this->personal($table,'user_id'),['user_id']); }
        $e='edu_games_typing_evaluations'; $t='edu_games_typing_targets'; $runs='edu_games_typing_runs';
        $target=$this->jsonGroupKeys($t,'groups_json');
        $own=$this->roots['mode']==='own'?$this->set($e,'owner_id',[$this->roots['actor']]):self::none();
        $root=$this->global()?self::yes():self::any($own,$this->via($e,'id',$t,'evaluation_id',$target));
        $targets=$this->global()?self::yes():self::any($target,$this->child($t,'evaluation_id',$e,$own));
        $this->add($addon,$e,$root,['id','owner_id']); $this->add($addon,$t,self::all($targets,$this->child($t,'evaluation_id',$e,$root)),['evaluation_id','user_id','groups_json']);
        $run=$this->global()?self::yes():self::any($this->child($runs,'evaluation_id',$e,$own),$this->learnerPair($runs,'evaluation_id','user_id',$t,'evaluation_id','user_id',$target));
        $this->add($addon,$runs,$run,['id','evaluation_id','user_id']);
        foreach (['edu_games_typing_seeds','edu_games_typing_batches'] as $table) { $this->add($addon,$table,$this->child($table,'run_id',$runs,$run),['run_id']); }
        $reviews='edu_games_typing_reviews';
        $review=$this->global()?self::yes():self::any($this->child($reviews,'evaluation_id',$e,$own),$this->learnerPair($reviews,'evaluation_id','user_id',$t,'evaluation_id','user_id',$target));
        $this->add($addon,$reviews,$review,['evaluation_id','user_id']);
        $teams=$this->root($addon,'edu_games_teams','created_by');
        $this->add($addon,'edu_games_teams',$teams,['id','created_by']);
        $this->add($addon,'edu_games_team_members',$this->child('edu_games_team_members','team_id','edu_games_teams',$teams),['team_id','user_id']);
        $this->exclude($addon,'unbound_game_history','개인 게임 기록·자유 팀은 고정 학교·과제 연결이 없으므로 학교·담당 학급을 사용자 현재 학교로 추정하지 않습니다.');
        $this->exclude($addon,'ephemeral_rooms_tokens','초대·진행·실시간·입장 토큰과 자유 게임 세션은 실행 가능한 상태로 복구하지 않습니다.');
        if (!$this->global()) { $this->exclude($addon,'legacy_typing_rosters','그룹 이름만 저장된 예전 타이핑 명단은 다른 학교로 잘못 묶지 않도록 명확한 그룹 ID 연결이 있는 대상만 선택합니다.'); }
    }

    private function essay(string $addon): void
    {
        $a='oj_essay_assignments'; $t='oj_essay_targets'; $s='oj_essay_sessions';
        $owned=$this->roots['mode']==='own'?$this->set($a,'teacher_id',[$this->roots['actor']]):self::none();
        $targets=self::any($this->context($t),$this->child($t,'assignment_id',$a,$owned));
        $root=$this->global()?self::yes():self::any($owned,$this->via($a,'id',$t,'assignment_id',$targets));
        $this->add($addon,$a,$root,['id','teacher_id']); $this->add($addon,$t,$targets,['id','assignment_id','context_type','context_id']);
        $sessions=$this->global()?self::yes():self::any($this->child($s,'assignment_id',$a,$owned),$this->learnerPair($s,'assignment_id','target_id',$t,'assignment_id','id',$targets));
        $this->add($addon,$s,$sessions,['id','assignment_id','student_id','target_id','transcript']);
        foreach (['oj_essay_events','oj_essay_help'] as $table) { $this->add($addon,$table,$this->child($table,'session_id',$s,$sessions),['session_id']); }
        $this->add($addon,'oj_essay_figures',$this->child('oj_essay_figures','assignment_id',$a,$root),['assignment_id','data']);
        $this->add($addon,'oj_essay_library',$this->root($addon,'oj_essay_library','owner_id',null,'library_item'),['id','owner_id']);
        if (!$this->global()) { $this->exclude($addon,'unbound_legacy_attempts','배포 target_id가 없는 예전 응시는 본인 작성 평가일 때만 포함하며 현재 학생 소속으로 학교를 추정하지 않습니다.'); }
    }

    private function ml(string $addon): void
    {
        $a='oj_ml_assignments'; $r=$this->root($addon,$a,'created_by',['context_type','context_id'],null,true);
        $this->add($addon,$a,$r,['id','created_by','context_type','context_id'],true);
        foreach (['oj_ml_assignment_targets','oj_ml_assignment_learners','oj_ml_learner_reviews','oj_ml_learner_notes'] as $table) { $this->add($addon,$table,$this->child($table,'assignment_id',$a,$r,'id',true),['assignment_id'],true); }
        $attempt=$this->child('oj_ml_attempts','assignment_id',$a,$r,'id',true);
        $this->add($addon,'oj_ml_attempts',$attempt,['id','assignment_id','user_id'],true);
        foreach (['oj_ml_artifacts','oj_ml_evaluations','oj_ml_reviews'] as $table) { $this->add($addon,$table,$this->child($table,'attempt_id','oj_ml_attempts',$attempt,'id',true),['attempt_id'],true); }
        $this->add($addon,'oj_ml_deployment_reports',$this->child('oj_ml_deployment_reports','id',$a,$r,'id',true),['id'],true);
        $this->file($addon,'oj_ml_artifacts','id','storage_key','ml-private-artifact','OJML\\Playgrounds\\Storage\\PrivateArtifactStore::pathFor','sha256','bytes',true);
        $this->guards[]=['addon'=>$addon,'type'=>'ml-installation-binding','required'=>true,'source'=>'OJML\\Playgrounds\\Database\\SchemaUpgrade::assertRuntimeOwnership'];
        $this->exclude($addon,'events_and_shared_dataset_options','설치 바인딩 원장·진행 이벤트는 실행하지 않으며 소유자가 없는 공용 데이터셋 옵션은 개인·학교 자료로 추정하지 않습니다.');
    }

    private function physical(string $addon): void
    {
        $e='oj_physical_computing_exercises'; $a='oj_physical_computing_assignments';
        $root=$this->root($addon,$e,'owner_id');
        foreach (['classes'=>'class_id','groups'=>'group_id'] as $set=>$column) {
            $link='oj_physical_computing_exercise_'.$set;
            $root=self::any($root,$this->via($e,'id',$link,'exercise_id',$this->set($link,$column,$this->numeric($this->roots[$set]))));
        }
        $assignment=$this->root($addon,$a,'owner_id');
        $assignment=self::any($assignment,$this->set($a,'class_id',$this->numeric($this->roots['classes'])));
        $root=self::any($root,$this->via($e,'id',$a,'exercise_id',$assignment));
        $this->add($addon,$e,$root,['id','owner_id']); $this->add($addon,$a,$assignment,['id','class_id','exercise_id','owner_id']);
        foreach (['classes'=>'class_id','groups'=>'group_id'] as $set=>$column) {
            $link='oj_physical_computing_exercise_'.$set;
            $scope=$this->child($link,'exercise_id',$e,$root);
            if ($this->roots['mode']==='school') { $scope=self::all($scope,$this->set($link,$column,$this->numeric($this->roots[$set]))); }
            $this->add($addon,$link,$scope,['exercise_id',$column]);
        }
        $attempts='oj_physical_computing_attempts'; $attemptScope=$this->child($attempts,'assignment_id',$a,$assignment);
        $personalProjects=$this->global()?self::yes():self::any(
            $this->child('oj_physical_computing_projects','exercise_id',$e,$this->roots['mode']==='own'?$this->set($e,'owner_id',[$this->roots['actor']]):self::none()),
            $this->learnerPair('oj_physical_computing_projects','exercise_id','user_id',$attempts,'exercise_id','user_id',$attemptScope));
        $this->add($addon,'oj_physical_computing_projects',$personalProjects,['exercise_id','user_id']);
        $this->add($addon,$attempts,$attemptScope,['id','exercise_id','assignment_id','user_id']);
        foreach (['oj_physical_computing_lesson_projects','oj_physical_computing_lesson_results'] as $table) { $this->add($addon,$table,$this->child($table,'assignment_id',$a,$assignment),['assignment_id','user_id']); }
        $records='oj_physical_computing_pc_records'; $r=$this->root($addon,$records,'teacher_id');
        $r=self::any($r,$this->set($records,'class_id',$this->numeric($this->roots['classes'])),$this->set($records,'group_id',$this->numeric($this->roots['groups'])));
        $dep=self::all($r,self::literal(self::col($this->table($records),'kind')."='deployment'"));
        $selected=self::any($r,$this->via($records,'id',$records,'parent_id',$dep));
        $selected=self::all($selected,self::literal(self::col($this->table($records),'kind')." IN ('sheet','deployment','submission','pupilnote','report')"));
        $this->add($addon,$records,$selected,['id','kind','teacher_id','owner_id','parent_id','class_id','group_id','data_json']);
        $this->exclude($addon,'participation_and_rate_limits','진행 참여 세대·입장 예약·실행기 인증·호출 제한 상태는 복구하지 않습니다.');
    }

    private function teaching(string $addon): void
    {
        $sessions='teaching_tools_sessions'; $r=$this->root($addon,$sessions,'owner_user_id',['context_type','context_id']);
        if ($this->add($addon,$sessions,$r,['id','owner_user_id','context_type','context_id','state'])) {
            $this->file($addon,$sessions,'id','state','teaching-whiteboard-session','TeachingTools\\Addon\\Whiteboard\\Whiteboard_Image_Repository::find');
        }
        foreach (['teaching_tools_session_participants','teaching_tools_session_hosts'] as $table) { $this->add($addon,$table,$this->child($table,'session_id',$sessions,$r),['session_id','user_id']); }
        foreach (['teaching_tools_seating_layouts','teaching_tools_seating_history','teaching_tools_lesson_templates'] as $table) { $this->add($addon,$table,$this->root($addon,$table,'owner_user_id'),['id','owner_user_id']); }
        $this->exclude($addon,'live_room_capabilities','실시간 접속·입장 코드·진행자 인증과 참여 예약을 복구하지 않으며 진행 중 세션은 중단 사본으로 보존합니다.');
    }

    private function reading(string $addon,array $config): void
    {
        $this->posts($addon,$config['post_types'],null,$config['meta_keys']);
        foreach (['posts'=>'post_content','postmeta'=>'meta_value'] as $part=>$column) {
            $this->file($addon,$part,$part==='posts'?'ID':'meta_id',$column,'wordpress-media-references','ReadContents\\Library\\Addon\\ReadingShareMedia::transfer');
        }
    }

    private function posts(string $addon,array $types,?string $design,array $metaKeys): void
    {
        $p=$this->table('posts'); $base=[];
        if ($types) { $base[]=self::in(self::col($p,'post_type'),$types); }
        if ($design!==null) { $base[]=self::all(self::literal(self::col($p,'post_type')."='oj_lab_design'"),self::in(self::col($p,'post_excerpt'),[$design])); }
        $r=self::all(self::any(...$base),self::literal(self::col($p,'post_password')."='' AND ".self::col($p,'post_status')." NOT IN ('trash','auto-draft')"));
        if (!$this->global()) {
            $owned=$this->roots['mode']==='own'?$this->set('posts','post_author',[$this->roots['actor']]):self::none();
            $shared=$this->set('posts','ID',$this->shared($addon,$design!==null?'design':'topic'));
            // Reading books have four fixed node levels. Walk only this registered type, never arbitrary children.
            $seed=self::all(self::any($owned,$shared),$r); $levels=[$seed]; $prior=$seed;
            for ($i=0;$i<3 && $addon==='readcontents-library';++$i) { $prior=self::all($r,$this->child('posts','post_parent','posts',$prior,'ID')); $levels[]=$prior; }
            $r=self::all($r,self::any(...$levels));
        }
        $part=$design!==null?'design_posts':'posts';
        $this->add($addon,'posts',$r,['ID','post_author','post_parent','post_type','post_status','post_password'],false,$part);
        $this->exclude($addon,$part.':lifecycle','휴지통·자동 초안·글 비밀번호가 있는 비표준 자료는 기존 공개·삭제 경계를 유지하도록 포함하지 않습니다.');
        if ($metaKeys) {
            $m=self::all($this->child('postmeta','post_id','posts',$r,'ID'),$this->set('postmeta','meta_key',$metaKeys));
            $this->add($addon,'postmeta',$m,['meta_id','post_id','meta_key','meta_value']);
        }
        if ($this->roots['mode']==='school' && !$this->shared($addon,$design!==null?'design':'topic')) {
            $this->exclude($addon,$part,'고정 학교 공유 원장이 없는 글은 작성자의 현재 학교로 추정하지 않습니다.');
        }
    }

    private function root(string $addon,string $suffix,string $owner,?array $context=null,?string $sharedType=null,bool $absolute=false): array
    {
        if ($this->global()) { return self::yes(); }
        $conditions=[];
        if ($this->roots['mode']==='own') { $conditions[]=$this->set($suffix,$owner,[$this->roots['actor']],$absolute); }
        if ($context) { $conditions[]=$this->context($suffix,$context[0],$context[1],$absolute); }
        if ($sharedType) { $conditions[]=$this->set($suffix,'id',$this->shared($addon,$sharedType),$absolute); }
        return self::any(...$conditions);
    }
    private function personal(string $suffix,string $owner): array
    {
        if ($this->global()) { return self::yes(); }
        return $this->roots['mode']==='own'?$this->set($suffix,$owner,[$this->roots['actor']]):self::none();
    }
    private function context(string $suffix,string $type='context_type',string $id='context_id',bool $absolute=false): array
    {
        if ($this->global()) { return self::yes(); }
        $parts=[]; $table=$this->table($suffix,$absolute);
        if (!$this->has($table,[$type,$id])) { return self::none(); }
        foreach (['class'=>'classes','group'=>'groups','school'=>'schoolKeys'] as $kind=>$set) {
            if ($kind==='school' && $this->roots['mode']!=='school') { continue; }
            $ids=[];
            foreach ($this->roots[$set] as $root) {
                $raw=(string)$root; $ids[]=str_starts_with($raw,$kind.':')?$raw:$kind.':'.$raw;
                // The focus observer explicitly supports pre-gateway bare IDs in its source.
                if (str_starts_with($suffix,'focus_tracker_') && preg_match('/^[1-9][0-9]*$/D',$raw)) { $ids[]=$raw; }
            }
            $parts[]=self::all(self::in(self::col($table,$type),[$kind]),$this->set($suffix,$id,array_values(array_unique($ids)),$absolute));
        }
        return self::any(...$parts);
    }
    private function jsonGroupKeys(string $suffix,string $column): array
    {
        $table=$this->table($suffix); $col=self::col($table,$column); $conditions=[];
        if (!$this->has($table,[$column])) { return self::none(); }
        foreach ($this->roots['groups'] as $group) {
            $key=str_starts_with((string)$group,'group:')?(string)$group:'group:'.$group;
            $conditions[]=self::literal('JSON_CONTAINS_PATH(CASE WHEN JSON_VALID('.$col.') AND JSON_TYPE('.$col.")='OBJECT' THEN ".$col." ELSE JSON_OBJECT() END,'one',?)=1",['$."'.$key.'"']);
        }
        return self::any(...$conditions);
    }
    private function learnerPair(string $suffix,string $a,string $u,string $parent,string $pa,string $pu,array $scope): array
    {
        $t=$this->table($suffix); $p=$this->table($parent);
        if (!$this->has($t,[$a,$u]) || !$this->has($p,[$pa,$pu])) { return self::none(); }
        return self::literal('EXISTS (SELECT 1 FROM '.self::q($p).' WHERE '.self::col($p,$pa).'='.self::col($t,$a).' AND '.self::col($p,$pu).'='.self::col($t,$u).' AND ('.$scope['sql'].'))',$scope['params']);
    }
    private function child(string $suffix,string $column,string $parent,array $scope,string $key='id',bool $absolute=false): array
    { return $this->via($suffix,$column,$parent,$key,$scope,$absolute); }
    private function via(string $suffix,string $column,string $parent,string $key,array $scope,bool $absolute=false): array
    {
        $table=$this->table($suffix,$absolute); $p=$this->table($parent,$absolute);
        if (!$this->has($table,[$column]) || !$this->has($p,[$key]) || $scope['sql']==='0=1') { return self::none(); }
        return self::literal(self::col($table,$column).' IN (SELECT '.self::col($p,$key).' FROM '.self::q($p).' WHERE '.$scope['sql'].')',$scope['params']);
    }
    private function set(string $suffix,string $column,array $values,bool $absolute=false): array
    { return $this->has($this->table($suffix,$absolute),[$column])?self::in(self::col($this->table($suffix,$absolute),$column),$values):self::none(); }
    private function add(string $addon,string $suffix,array $scope,array $required,bool $absolute=false,?string $part=null): bool
    {
        $table=$this->table($suffix,$absolute); $part??=$suffix;
        if (!$this->has($table,$required)) { $this->exclude($addon,$part,'테이블 또는 필수 소유·관계 열을 확인하지 못했습니다. 설치·DB 업데이트 상태를 확인하세요.'); return false; }
        if ($scope['sql']==='0=1') { $this->exclude($addon,$part,'이 자료에는 검증된 소유자·담당 학급·학교 고정 연결이 없습니다. 다른 학교 자료를 추정해 포함하지 않습니다.'); }
        $this->tables[$addon.':'.$part]=['addon'=>$addon,'part'=>$part,'where'=>$scope['sql'],'params'=>$scope['params']]
            +self::tableScope($table,$suffix,$this->columns[$table])+['restore_requires_parent_and_row_authority'=>true];
        return true;
    }
    private function file(string $addon,string $part,string $id,string $column,string $kind,string $getter,?string $hash=null,?string $size=null,bool $absolute=false): void
    {
        $scope=$this->tables[$addon.':'.$part]??null;
        if ($scope===null || !$this->has($scope['table'],[$id,$column])) { $this->exclude($addon,$part.':files','원본 자료의 검증된 파일 참조 열을 확인하지 못해 첨부를 수집하지 않았습니다.'); return; }
        $this->files[]=['addon'=>$addon,'part'=>$part,'table'=>$scope['table'],'where'=>$scope['where'],'params'=>$scope['params'],
            'id_column'=>$id,'path_column'=>$column,'hash_column'=>$hash,'size_column'=>$size,'path_kind'=>$kind,
            'getter'=>$getter,'reference_only'=>true,'root_realpath_required'=>true,'symlinks_forbidden'=>true];
    }
    private function has(string $table,array $columns): bool { return isset($this->columns[$table]) && !array_diff($columns,$this->columns[$table]); }
    private function shared(string $addon,string $type): array { return $this->roots['sharedItems'][$addon][$type]??[]; }
    private function global(): bool { return $this->roots['mode']==='global'; }
    private function table(string $suffix,bool $absolute=false): string { return $absolute?$suffix:$this->prefix.$suffix; }
    private function numeric(array $values): array { return array_values(array_map('intval',array_filter($values,static fn($v)=>is_int($v) || (is_string($v) && ctype_digit($v) && (int)$v>0)))); }
    private function exclude(string $addon,string $part,string $reason): void { $this->exclusions[]=['addon'=>$addon,'part'=>$part,'reason'=>$reason]; }
    private static function q(string $name): string { return '`'.$name.'`'; }
    private static function col(string $table,string $column): string { return self::q($table).'.'.self::q($column); }
    private static function literal(string $sql,array $params=[]): array { return ['sql'=>$sql,'params'=>$params]; }
    private static function yes(): array { return self::literal('1=1'); }
    private static function none(): array { return self::literal('0=1'); }
    private static function in(string $column,array $values): array { return $values?self::literal($column.' IN ('.implode(',',array_fill(0,count($values),'?')).')',array_values($values)):self::none(); }
    private static function all(array ...$values): array { return self::combine(' AND ',$values); }
    private static function any(array ...$values): array { return self::combine(' OR ',$values); }
    private static function combine(string $operator,array $values): array
    {
        $zero=$operator===' AND '?'0=1':'1=1'; $identity=$operator===' AND '?'1=1':'0=1'; $out=[]; $params=[];
        foreach ($values as $value) {
            if ($value['sql']===$zero) { return self::literal($zero); }
            if ($value['sql']===$identity) { continue; }
            $out[]='('.$value['sql'].')'; array_push($params,...$value['params']);
        }
        return $out?self::literal(implode($operator,$out),$params):self::literal($identity);
    }
    private static function roots(array $input): array
    {
        if (array_diff(array_keys($input),['mode','global','actor','actorId','classes','classIds','groups','groupIds','schoolKeys','sharedItems','contestIds','ownedProblemIds','workflowContextKeys','participationScopeKeys','submissionIds','quizAttemptIds','mediaIds','defaultSchoolId'])) { throw new DomainException('지원하지 않는 애드온 백업 범위 입력입니다.'); }
        foreach (['actor'=>'actorId','classes'=>'classIds','groups'=>'groupIds'] as $canonical=>$alias) {
            if (isset($input[$canonical],$input[$alias]) && $input[$canonical]!==$input[$alias]) { throw new DomainException('애드온 백업 범위 식별자가 서로 다릅니다.'); }
            if (!isset($input[$canonical]) && isset($input[$alias])) { $input[$canonical]=$input[$alias]; }
        }
        $mode=$input['mode']??(($input['global']??false)?'global':'own'); $actor=$input['actor']??0;
        if (!in_array($mode,['own','school','global'],true) || !is_int($actor) || $actor<1
            || (isset($input['global']) && (!is_bool($input['global']) || $input['global']!==($mode==='global')))) { throw new DomainException('애드온 백업 권한 범위와 행위자를 확인하세요.'); }
        $out=['mode'=>$mode,'actor'=>$actor,'sharedItems'=>[]];
        foreach (['classes','groups','schoolKeys'] as $key) {
            $list=$input[$key]??[];
            if (!is_array($list) || !array_is_list($list) || count($list)>5000) { throw new DomainException('검증된 학급·그룹·학교 목록을 확인하세요.'); }
            $out[$key]=[];
            foreach ($list as $id) {
                if (!(($key==='schoolKeys' && ($id===0 || $id==='0')) || (is_int($id) && $id>0) || (is_string($id) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,159}$/D',$id)
                    && (!ctype_digit($id) || (int)$id>0)))) { throw new DomainException('검증된 학급·그룹·학교 식별자를 확인하세요.'); }
                $out[$key][(string)$id]=$id;
            }
            $out[$key]=array_values($out[$key]);
        }
        $shared=$input['sharedItems']??[];
        if (!is_array($shared) || count($shared)>17) { throw new DomainException('고정 학교 공유 자료 목록을 확인하세요.'); }
        foreach ($shared as $addon=>$types) {
            if (!is_string($addon) || !preg_match('/^[a-z0-9-]{1,80}$/D',$addon) || !is_array($types) || count($types)>10) { throw new DomainException('고정 학교 공유 자료 종류를 확인하세요.'); }
            foreach ($types as $type=>$ids) {
                if (!is_string($type) || !preg_match('/^[a-z0-9_-]{1,60}$/D',$type) || !is_array($ids) || !array_is_list($ids) || count($ids)>10000) { throw new DomainException('고정 학교 공유 자료 식별자를 확인하세요.'); }
                foreach ($ids as $id) { if (!((is_int($id) && $id>0) || (is_string($id) && preg_match('/^[1-9][0-9]{0,17}$/D',$id)))) { throw new DomainException('고정 학교 공유 자료 식별자를 확인하세요.'); } }
                $out['sharedItems'][$addon][$type]=array_values(array_unique(array_map('intval',$ids)));
            }
        }
        if ($mode==='school' && !$out['schoolKeys']) { throw new DomainException('학교 백업의 고정 학교 범위를 지정하세요.'); }
        return $out;
    }
}
