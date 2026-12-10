<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Presentation\Action;

use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionHandler,HttpRequest,HttpResponse};
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionAccessGuard;
use CodingPanda\OjPlatform\Modules\Groups\Application\{ManualAssessmentService,IntegratedReportService};
use DomainException;
use Throwable;

/** Every AJAX/form operation crosses the normal account and CSRF action guard. */
final class AssessmentWorkspaceAction implements ActionHandler
{
    public const NAME='oj_group_assessment';
    public function __construct(private readonly ManualAssessmentService $manual,private readonly IntegratedReportService $reports,
        private readonly ActionAccessGuard $guard,private readonly ErrorReporter $errors,
        private readonly ?\CodingPanda\OjPlatform\Modules\Groups\Application\GradebookLayoutService $gradebook = null) {}

    private static function integer(array $data,string $key,int $default=0):int
    {
        $value=$data[$key]??$default;
        if(!is_int($value)||$value<0){throw new DomainException('대상 번호와 판을 확인하세요.');}return $value;
    }
    private static function array(array $data,string $key):array
    {
        $value=$data[$key]??[];if(!is_array($value)){throw new DomainException('요청 자료의 목록 형식을 확인하세요.');}return $value;
    }
    private static function text(array $data,string $key):string
    {
        $value=$data[$key]??'';if(!is_string($value)){throw new DomainException('요청 자료의 문장 형식을 확인하세요.');}return $value;
    }

    public function handle(HttpRequest $request):HttpResponse
    {
        try{
            $actor=$this->guard->authenticatedActor(self::NAME,$request)->userId();
            $payload=$request->bodyString('payload');
            if(strlen($payload)>1500000){throw new DomainException('요청 자료가 너무 큽니다. 범위를 나누세요.');}
            $p=json_decode($payload,true,64,JSON_THROW_ON_ERROR);
            if(!is_array($p)){throw new DomainException('요청 자료를 확인하세요.');}
            $op=$request->bodyString('operation');$command=self::text($p,'commandId');$group=self::integer($p,'group');
            $id=self::integer($p,'id');$student=self::integer($p,'student');$revision=self::integer($p,'revision');
            $definitionRevision=self::integer($p,'definitionRevision');$input=self::array($p,'input');$selection=self::array($p,'selection');
            $result=match($op){
                'gradebook.save'=>$this->gradebook?->save($actor,$group,$revision,$input,$command)
                    ?? throw new DomainException('성적표 구성 연결을 확인할 수 없습니다.'),
                'manual.definition'=>$this->manual->saveActivity($actor,$group,$id,$revision,$input,$command),
                'manual.archive'=>$this->manual->setArchived($actor,$id,$revision,true,$command),
                'manual.restore'=>$this->manual->setArchived($actor,$id,$revision,false,$command),
                'manual.save'=>$this->manual->saveMark($actor,$id,$student,$definitionRevision,$revision,$input,$command),
                'manual.confirm'=>$this->manual->confirmMark($actor,$id,$student,$revision,self::text($p,'draftHash'),$command),
                'manual.csv.preview'=>$this->manual->previewCsv($actor,$id,self::text($p,'csv')),
                'manual.csv.import'=>$this->manual->importCsv($actor,$id,$definitionRevision,self::text($p,'csv'),self::array($p,'students'),$command),
                'report.preview'=>$this->reports->prepare($actor,$group,self::text($p,'scope'),$student,$selection),
                'report.generate'=>$this->reports->generate($actor,$group,self::text($p,'scope'),$student,$selection,self::text($p,'sourceHash'),$command),
                'report.save'=>$this->reports->save($actor,$id,$revision,self::text($p,'body'),$command),
                'report.approve'=>$this->reports->approve($actor,$id,$revision,self::text($p,'draftHash'),$command),
                'report.publish'=>$this->reports->publish($actor,$id,$revision,self::array($p,'fields'),$command),
                'report.revoke'=>$this->reports->publish($actor,$id,$revision,[],$command,true),
                'report.bulk.preview'=>$this->preview($actor,self::array($p,'targets'),$selection),
                'report.bulk'=>$this->reports->bulk($actor,self::text($p,'kind'),self::array($p,'targets'),$selection,$command),
                default=>throw new DomainException('지원하지 않는 평가 작업입니다.'),
            };
            $body=['ok'=>true,'operation'=>$op,'result'=>$result];$status=200;
        }catch(Throwable $error){
            if(!$error instanceof DomainException&&!$error instanceof \JsonException){$this->errors->report($error);}
            $status=$error instanceof DomainException&&$error->getCode()===409?409:400;
            $body=['ok'=>false,'message'=>$error instanceof DomainException?$error->getMessage():'자료를 처리하지 못했습니다. 작성 내용을 유지하고 다시 확인하세요.'];
        }
        return new HttpResponse($status,['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff'],json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }

    private function preview(int $actor,array $targets,array $selection):array
    {
        if(!array_is_list($targets)||!$targets||count($targets)>100){throw new DomainException('보고서 대상을 1~100개 선택하세요.');}
        $results=[];
        foreach($targets as $target){
            if(!is_array($target)){throw new DomainException('보고서 대상 형식을 확인하세요.');}
            try{$prepared=$this->reports->prepare($actor,self::integer($target,'group'),self::text($target,'scope'),self::integer($target,'student'),$selection);
                $results[]=['target'=>$target,'outcome'=>'ready','sourceHash'=>$prepared['sourceHash'],'groupName'=>$prepared['groupName'],
                    'students'=>count($prepared['basis']['roster']),'records'=>count($prepared['basis']['records'])];
            }catch(DomainException $error){$results[]=['target'=>$target,'outcome'=>'failed','reason'=>$error->getMessage()];}
        }
        return $results;
    }
}
