<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\Shared\Ai\{AiTaskRequest, DestinationGuardedAiTaskRouter, WebzineTasks};
use CodingPanda\ScienceWebzine\{Issue, Issues};
use DomainException;

/** Only the operator CLI receives this worker; it cannot approve or publish an issue. */
final class WebzineWorker
{
    public function __construct(
        private readonly DestinationGuardedAiTaskRouter $ai,
        private readonly Issues $issues,
        private readonly string $profile,
        private readonly string $provider
    ) {}

    public function draft(int $school, string $issue, array $job, int $now): array
    {
        $prepared=$this->prepare($school,$issue,$job);
        return $this->issues->stage($school,$issue,$prepared['articles'],$prepared['sources'],$now);
    }

    public function preview(int $school,string $issue,array $job,int $now):array
    {
        $prepared=$this->prepare($school,$issue,$job);
        return Issue::revision($issue,$prepared['articles'],$prepared['sources'],$now);
    }

    public function studentPreview(int $school,string $issue,array $job,int $now):array
    {
        $prepared=$this->prepare($school,$issue,['articles'=>[$job['article']??[]],'sources'=>$job['sources']??[]],true);
        return Issue::revision($issue,$prepared['articles'],$prepared['sources'],$now,true)['articles'][0];
    }

    public function rewriteArticle(int $school,string $issue,array $job,string $feedback,int $now):array
    {
        $prepared=$this->prepare($school,$issue,['articles'=>[$job['article']??[]],'sources'=>$job['sources']??[]],true,$feedback);
        return Issue::revision($issue,$prepared['articles'],$prepared['sources'],$now,true)['articles'][0];
    }

    private function prepare(int $school,string $issue,array $job,bool $singleArticle=false,?string $feedback=null):array
    {
        Issue::month($issue);
        $specs=$job['articles']??null; $rawEvidence=$job['sources']??null;
        if($school<0||!is_array($specs)||!array_is_list($specs)||($singleArticle?count($specs)!==1:(count($specs)<2||count($specs)>5))
            ||!is_array($rawEvidence)||count($rawEvidence)<1||count($rawEvidence)>16)throw new DomainException('invalid_editorial_job');
        $sources=[];$evidence=[];
        foreach($rawEvidence as $id=>$src){
            $title=$src['title']??null;$excerpt=$src['excerpt']??null;$url=$src['url']??null;
            $p=is_string($url)?parse_url($url):false;
            if(!is_string($id)||!preg_match('/^[a-z][a-z0-9-]{0,47}$/D',$id)||!$p||($p['scheme']??null)!=='https'||!isset($p['host'])
                ||isset($p['user'])||isset($p['pass'])||!filter_var($url,FILTER_VALIDATE_URL)
                ||!$this->plain($title,180)||!$this->plain($excerpt,1600))throw new DomainException('invalid_editorial_source');
            $sources[$id]=['title'=>$title,'url'=>$url,'digest'=>hash('sha256',json_encode([$url,$title,$excerpt],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))];
            // Keep URLs, scope ids and operator fields out of the outbound model input.
            $evidence[$id]=['title'=>$title,'excerpt'=>$excerpt];
        }
        $all=[];$counts=['cover'=>0,'brief'=>0,'student'=>0];$ids=[];
        foreach($specs as $spec){
            $kind=$spec['kind']??null;$id=$spec['id']??null;$category=$spec['category']??null;$date=$spec['event_date']??null;
            $refs=$spec['source_ids']??null;
            if(!is_string($kind)||!isset($counts[$kind])||!is_string($id)||!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D',$id)||isset($ids[$id])
                ||!$this->plain($category,40)||!is_array($refs)||!array_is_list($refs)||count($refs)<1||count($refs)>5)throw new DomainException('invalid_editorial_article');
            if($kind==='student'?$date!==null:(!is_string($date)||($date!==$issue&&(!preg_match('/^'.preg_quote($issue,'/').'-([0-9]{2})$/D',$date,$m)||!checkdate((int)substr($issue,5),(int)$m[1],(int)substr($issue,0,4))))))throw new DomainException('invalid_event_month');
            $subset=[];foreach($refs as $ref){if(!is_string($ref)||!isset($evidence[$ref]))throw new DomainException('unknown_editorial_source'); $subset[$ref]=$evidence[$ref];}
            $ids[$id]=true;++$counts[$kind];
            $all[]=[['id'=>$id,'slug'=>$id,'event_key'=>$id,'kind'=>$kind,'category'=>$category,'event_date'=>$date],$subset];
        }
        if($singleArticle?array_sum($counts)!==1:
            ($counts['cover']!==1||$counts['brief']<1||$counts['brief']>2||$counts['student']>2))throw new DomainException('invalid_issue_mix');
        $articles=[];
        foreach($all as [$metadata,$subset]){
            $input=['kind'=>$metadata['kind'],'category'=>$metadata['category'],'event_date'=>$metadata['event_date'],'evidence'=>$subset,
                'body_characters'=>match($metadata['kind']){'cover'=>[450,650],'brief'=>[180,300],default=>[350,550]}];
            if($feedback!==null)$input['editorial_feedback']=$feedback;
            $generated=$this->request(WebzineTasks::DRAFT,$input);
            $next=array_intersect_key($generated,array_flip(['title','summary','sections','visual']));
            if(count($next)!==4||!is_array($next['sections']))throw new DomainException('invalid_editorial_output');
            foreach($next['sections'] as $section){
                $refs=is_array($section)?($section['source_ids']??null):null;
                if(!is_array($refs)||$refs===[])throw new DomainException('unsupported_editorial_source');
                foreach($refs as $ref)if(!is_string($ref)||!isset($subset[$ref]))throw new DomainException('unsupported_editorial_source');
            }
            $checked=$this->request(WebzineTasks::CHECK,['article'=>$next,'evidence'=>$subset]);
            if(($checked['supported']??null)!==true||($checked['concerns']??null)!==[])throw new DomainException('editorial_factcheck_failed');
            $articles[]=$metadata+$next;
        }
        return ['articles'=>$articles,'sources'=>$sources];
    }

    private function plain(mixed $value,int $max): bool
    {
        return is_string($value)&&mb_check_encoding($value,'UTF-8')&&trim($value)!==''&&mb_strlen($value,'UTF-8')<=$max
            &&preg_match('/[<>]|[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u',$value)===0;
    }

    private function request(string $task,array $input): array
    {
        $assignment=$this->ai->snapshot($task,false);
        if($assignment->primaryProfileKey()!==$this->profile || $assignment->fallbackProfileKey()!==null)throw new DomainException('editorial_ai_profile_mismatch');
        $input['output_contract']=['json_schema'=>WebzineTasks::schema($task)];
        $response=$this->ai->executeGuarded($assignment,new AiTaskRequest($task,WebzineTasks::VERSION,$input),
            fn(array $destination):bool=>($destination['task_key']??null)===$task
                &&($destination['profile_key']??null)===$this->profile&&($destination['provider_key']??null)===$this->provider
                &&($destination['role']??null)==='primary');
        return $response->output();
    }
}
