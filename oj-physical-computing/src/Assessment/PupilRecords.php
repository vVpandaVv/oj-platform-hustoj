<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Assessment;

use OjPhysicalComputing\Domain\SchemaValue;
use OjPhysicalComputing\Support\OperationError;

/** Private, per-deployment teacher records. Never a submission review or a student feedback field. */
final class PupilRecords
{
    private const SOURCES = ['code','checks','explanation'];
    public function __construct(private readonly Service $service, private readonly Store $store) {}

    private static function options(array $dep): array
    {
        return $dep['data']['recordSettings'] ?? ['onClose'=>true,'writeDraft'=>true,'sources'=>self::SOURCES,'sourceVersion'=>1];
    }

    public function settings(int $id, ?array $input=null): array
    {
        $dep=$this->service->owned($id,'deployment');
        $settings=self::options($dep);
        if ($input!==null) {
            if (($input['revision']??null)!==$dep['revision']) throw self::conflict();
            $sources=SchemaValue::list($input['sources']??null,3,'record.sources');
            foreach ($sources as $s) SchemaValue::oneOf($s,self::SOURCES,'record.source');
            $sources=array_values(array_intersect(self::SOURCES,$sources));
            $settings=['onClose'=>SchemaValue::boolean($input['onClose']??null,'record.onClose'),
                'writeDraft'=>SchemaValue::boolean($input['writeDraft']??null,'record.writeDraft'),'sources'=>$sources,
                'sourceVersion'=>$settings['sourceVersion']+(int)($sources!==$settings['sources'])];
            $data=$dep['data'];$data['recordSettings']=$settings;
            $dep=$this->store->update($dep,$dep['state'],$data);
        }
        return ['revision'=>$dep['revision'],'closed'=>$dep['state']==='closed','settings'=>$settings];
    }

    private static function conflict(): OperationError
    {
        return new OperationError('conflict',409,'설정·제출 근거 또는 저장본이 변경되었습니다. 입력을 보관하고 다시 여세요.');
    }

    private static function inScope(array $dep,array $row): bool
    {
        return $row['parent_id']===$dep['id'] && $row['teacher_id']===$dep['teacher_id']
            && $row['group_id']===$dep['group_id'] && $row['class_id']===$dep['class_id'];
    }

    private function note(array $dep,int $student): ?array
    {
        $rows=$this->store->list('pupilnote',['parent_id'=>$dep['id'],'owner_id'=>$student],0,1)['items'];
        if (!$rows) return null;
        if (!self::inScope($dep,$rows[0])) throw new OperationError('access_denied',403,'학생 기록 범위가 다릅니다.');
        return $this->store->get($rows[0]['id'],'pupilnote');
    }

    private static function source(array $dep,array $sub): array
    {
        $settings=self::options($dep);$d=$sub['data'];$file=$sub['board']==='arduino-uno'?'sketch.ino':'main.ts';
        $proof=[];$sentences=[];
        foreach ($settings['sources'] as $key) {
            if ($key==='code' && trim($code=$d['project']['files'][$file]??'')!=='') {
                $proof[$key]=$code;
                $lines=count(preg_split('/\R/u',trim($code),-1,PREG_SPLIT_NO_EMPTY));
                $sentences[]=$file.'에 코드 '.$lines.'줄을 제출함.';
            } elseif ($key==='checks') {
                $results=DeploymentReport::publicChecks($d['objective']);
                if ($results) {
                    $proof[$key]=implode("\n",array_map(static fn($r)=>$r['name'].': '.match($r['passed']){true=>'통과',false=>'미통과',default=>'판정 없음'},$results));
                    $sentences[]='공개 동작 검사 '.count($results).'건 중 '.count(array_filter($results,fn($r)=>$r['passed']===true)).'건에서 통과가 기록됨.';
                }
            } elseif ($key==='explanation' && trim($ex=$d['explanation']??'')!=='') {
                $proof[$key]=$ex;$sentences[]='학생 설명에 “'.mb_strcut($ex,0,360,'UTF-8').(strlen($ex)>360?'…':'').'”라고 기록함.';
            }
        }
        $confirmed=in_array($sub['state'],['confirmed','released','reconfirmed'],true) && is_array($d['review']??null);
        $criteria=$confirmed?array_map(static fn($c)=>['label'=>$c['label'],'score'=>$c['score'],'maxScore'=>$c['maxScore']],$d['review']['criteria']):[];
        $reason=$dep['state']!=='closed'?'활동 마감 전':(!$confirmed?'교사 평가 미확정':(!$proof?'선택한 근거 없음':''));
        $hash=Schema::hash([$dep['id'],$dep['data']['sheetRevision'],$sub['id'],$sub['owner_id'],$settings['sourceVersion'],
            $d['reviewVersion']??0,$proof,$criteria,$d['review']['feedback']??null]);
        if ($criteria) $sentences[]='이 활동의 교사 확정 평가: '.implode(', ',array_map(static fn($c)=>$c['label'].' '.$c['score'].'/'.$c['maxScore'].'점',$criteria)).'.';
        return ['sourceHash'=>$hash,'reason'=>$reason,'proof'=>$proof,'criteria'=>$criteria,'file'=>$file,
            'suggestion'=>$reason===''&&$settings['writeDraft']?implode(' ',$sentences):''];
    }

    private static function view(array $dep,array $sub,array $source,?array $note): array
    {
        $stale=$note && ($source['reason']!=='' || !hash_equals($note['data']['sourceHash'],$source['sourceHash']));
        return $source+['submissionId'=>$sub['id'],'studentId'=>$sub['owner_id'],'closed'=>$dep['state']==='closed',
            'title'=>$dep['title'],'board'=>$dep['board'],'sheetRevision'=>$dep['data']['sheetRevision'],
            'autoPrepare'=>self::options($dep)['onClose'],'revision'=>$note['revision']??0,
            'state'=>$stale?'stale':($note['state']??'empty'),'text'=>$note['data']['text']??'',
            'observation'=>$note['data']['observation']??'','approvedAt'=>$note['data']['approvedAt']??null];
    }

    public function pupil(int $id,int $submission,?array $input=null): array
    {
        $dep=$this->service->owned($id,'deployment');$sub=$this->service->owned($submission,'submission');
        if (!self::inScope($dep,$sub)) throw new OperationError('access_denied',403,'이 배포의 제출이 아닙니다.');
        $work=function() use ($dep,$sub,$input): array {
            // The deployment also serializes close/settings/first insert; the submission serializes regrading.
            if ($input!==null) {$this->store->lock($dep);$this->store->lock($sub);}
            $latest=$this->store->latestForRoster($dep['id'],[$sub['owner_id']]);
            if ((int)($latest[$sub['owner_id']]['id']??0)!==$sub['id']) throw new OperationError('conflict',409,'이 학생의 최신 제출에서 특기사항을 여세요.');
            $source=self::source($dep,$sub);$note=$this->note($dep,$sub['owner_id']);
            $view=self::view($dep,$sub,$source,$note);
            if ($input===null) return $view;
            if ($view['reason']!=='') throw new OperationError('not_ready',409,$view['reason'].' 상태에서는 특기사항을 기록할 수 없습니다.');
            if (($input['revision']??null)!==$view['revision'] || ($input['sourceHash']??null)!==$source['sourceHash']) throw self::conflict();
            $action=SchemaValue::oneOf($input['action']??null,['save','approve','include','exclude'],'record.action');
            $data=$note['data']??[];
            if ($action==='save') {
                // D-017: reviewVersion/sourceVersion let the roster list mark a changed evidence base without reading proof text.
                $data=['sourceHash'=>$source['sourceHash'],'submissionId'=>$sub['id'],'sources'=>self::options($dep)['sources'],
                    'reviewVersion'=>(int)($sub['data']['reviewVersion']??0),'sourceVersion'=>(int)self::options($dep)['sourceVersion'],
                    'text'=>SchemaValue::string($input['text']??null,12000,'record.text'),
                    'observation'=>SchemaValue::string($input['observation']??'',6000,'record.observation',true)];
                $state='draft';
            } else {
                $required=['approve'=>'draft','include'=>'approved','exclude'=>'included'];
                if ($view['state']!==$required[$action]) throw self::conflict();
                $state=$action==='include'?'included':'approved';
                if ($action==='approve') $data['approvedAt']=gmdate('c');
            }
            $note=$note?$this->store->update($note,$state,$data):$this->store->insert('pupilnote',[
                'owner_id'=>$sub['owner_id'],'teacher_id'=>$dep['teacher_id'],'parent_id'=>$dep['id'],'class_id'=>$dep['class_id'],
                'group_id'=>$dep['group_id'],'board'=>$dep['board'],'state'=>$state,'token'=>'pupil-note','created_at'=>$sub['created_at']],$data);
            return self::view($dep,$sub,$source,$note);
        };
        return $input===null?$work():$this->store->transaction($work);
    }

    /**
     * D-017 list states for one roster page. $latest holds resultsForRoster rows (owner => row with id, state, publication).
     * A note saved before rc.27 has no stored versions; its saved state is shown and the student panel rechecks it in full.
     * @return array<int,array{state:string,text:string}>
     */
    public function rosterNotes(array $dep,array $latest): array
    {
        $notes=$this->store->notesForRoster($dep,array_keys($latest));$version=(int)self::options($dep)['sourceVersion'];$out=[];
        foreach ($notes as $owner=>$n) {
            if (!self::inScope($dep,$n)) continue;
            $sub=$latest[$owner];$publication=json_decode((string)($sub['publication']??'{}'),true,8,JSON_THROW_ON_ERROR)?:[];
            $ready=$dep['state']==='closed'&&in_array($sub['state'],['confirmed','released','reconfirmed'],true);
            $stale=!$ready||(int)($n['submissionId']??0)!==(int)$sub['id']
                ||(isset($n['reviewVersion'])&&(int)$n['reviewVersion']!==(int)($publication['reviewVersion']??0))
                ||(isset($n['sourceVersion'])&&(int)$n['sourceVersion']!==$version);
            $out[$owner]=['state'=>$stale?'stale':$n['state'],'text'=>(string)($n['text']??'')];
        }
        return $out;
    }

    /** D-017: the approved sentence that a release may include, rechecked against the live evidence; otherwise null. */
    public function publishable(array $sub): ?string
    {
        $dep=$this->service->owned($sub['parent_id'],'deployment');
        if (!self::inScope($dep,$sub)) return null;
        $note=$this->note($dep,$sub['owner_id']);
        if (!$note||(int)($note['data']['submissionId']??0)!==$sub['id']) return null;
        $view=self::view($dep,$sub,self::source($dep,$sub),$note);
        return in_array($view['state'],['approved','included'],true)?$view['text']:null;
    }

    /** Export only current roster members, rechecking live proof rather than copying notes into report fields. */
    public function included(int $id,callable $roster): array
    {
        $dep=$this->service->owned($id,'deployment');
        if ($dep['state']!=='closed'||!$this->store->list('pupilnote',['parent_id'=>$id,'state'=>'included'],0,1)['items']) {
            return ['items'=>[],'nextCursor'=>null];
        }
        $page=$roster($dep,DeploymentReport::PAGE_SIZE);$users=array_column($page['items'],'userId');
        $candidates=$this->store->list('pupilnote',['parent_id'=>$id,'state'=>'included','owner_id'=>$users],0,DeploymentReport::PAGE_SIZE)['items'];
        $latest=$this->store->latestForRoster($id,$users);$names=array_column($page['items'],'displayName','userId');$items=[];
        foreach ($candidates as $meta) {
            $owner=$meta['owner_id'];if (!isset($latest[$owner])||!self::inScope($dep,$meta)) continue;
            $note=$this->store->get($meta['id'],'pupilnote');$subId=(int)$latest[$owner]['id'];
            if ($note['state']!=='included'||$note['data']['submissionId']!==$subId) continue;
            try {$sub=$this->store->get($subId,'submission');} catch (OperationError $e) {if($e->httpStatus===404)continue;throw $e;}
            if (!self::inScope($dep,$sub)||$sub['owner_id']!==$owner) continue;
            $source=self::source($dep,$sub);
            if ($source['reason']===''&&hash_equals($source['sourceHash'],$note['data']['sourceHash'])) {
                $items[]=['studentId'=>$owner,'name'=>$names[$owner],'text'=>$note['data']['text']];
            }
        }
        return ['items'=>$items]+array_intersect_key($page,array_flip(['nextCursor','contextRevision','rosterRevision']));
    }
}
