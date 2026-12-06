<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application;

use DomainException;

/** Loaders authorize the current actor and student against the original source on every call. */
final class SourceRegistry
{
    private array $loaders = [];
    private ?\Closure $resolver = null;

    public function __construct(?callable $resolver = null)
    {
        if ($resolver !== null) { $this->setResolver($resolver); }
    }

    public function register(string $source, callable $loader): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_.-]{0,99}$/D', $source) || isset($this->loaders[$source])) {
            throw new DomainException('평가 원본 등록을 확인하세요.');
        }
        $this->loaders[$source] = \Closure::fromCallable($loader);
    }

    public function setResolver(callable $resolver): void
    {
        if ($this->resolver !== null) { throw new DomainException('평가 원본 resolver는 한 번만 연결할 수 있습니다.'); }
        $this->resolver = \Closure::fromCallable($resolver);
    }

    public function load(int $actor, array $context, string $operation): array
    {
        if ($actor < 1) { throw new DomainException('로그인이 필요합니다.', 403); }
        $source = $context['source'];
        $loader = $this->loaders[$source] ?? null;
        $result = $loader !== null ? $loader($actor, $context, $operation)
            : ($this->resolver !== null ? ($this->resolver)($source, $actor, $context, $operation) : null);
        if (!is_array($result) || !is_bool($result['teacher'] ?? null)
            || !is_string($result['sourceRevision'] ?? null) || $result['sourceRevision'] === ''
            || !is_string($result['rubricRevision'] ?? null) || $result['rubricRevision'] === ''
            || !is_array($result['evidence'] ?? null) || !is_array($result['rubric'] ?? null)) {
            throw new DomainException('평가 원본·권한·판을 확인할 수 없습니다.', 403);
        }
        if ($operation !== 'read' && !$result['teacher']) { throw new DomainException('교사 평가 권한이 필요합니다.', 403); }
        if(isset($result['authorizeAi'])&&!is_callable($result['authorizeAi'])){throw new DomainException('원본의 AI 전송 동의 검사를 확인하세요.',403);}
        if(isset($result['aiEvidence'])&&!is_array($result['aiEvidence'])){throw new DomainException('원본의 AI 전송 근거 범위를 확인하세요.',403);}
        foreach(['aiRubric','aiFixedScores'] as $field){if(isset($result[$field])&&!is_array($result[$field])){throw new DomainException('원본의 AI 기준 범위를 확인하세요.',403);}}
        foreach(['canGrade','canReadGrading','canReadSubmission'] as $flag){if(isset($result['metadata'][$flag])&&!is_bool($result['metadata'][$flag])){throw new DomainException('원본의 세부 열람 권한을 확인하세요.',403);}}
        foreach (['summaryMetrics','learnerSummaryMetrics'] as $field) {
            if (array_key_exists($field,$result)) { $result[$field]=self::summaryMetrics($result[$field]); }
        }
        return $result;
    }

    /** Only explicit numeric measurements may leave the source; no source payload or teacher notes. */
    private static function summaryMetrics(mixed $metrics): array
    {
        if (!is_array($metrics)||!array_is_list($metrics)||count($metrics)>20) { throw new DomainException('원본 측정 지표의 형식을 확인하세요.'); }
        $out=[];$seen=[];
        foreach($metrics as $metric){
            if(!is_array($metric)||array_diff(array_keys($metric),['key','label','value','unit','precision','state','attempt','version'])
                ||!is_string($metric['key']??null)||!preg_match('/^[a-z][a-zA-Z0-9_.-]{0,63}$/D',$metric['key'])||isset($seen[$metric['key']])
                ||!is_string($metric['label']??null)||trim($metric['label'])===''||strlen($metric['label'])>240
                ||!array_key_exists('value',$metric)||!in_array($metric['state']??null,['measured','provisional','unmeasured'],true)
                ||!is_string($metric['unit']??null)||strlen($metric['unit'])>24
                ||!is_int($metric['precision']??null)||$metric['precision']<0||$metric['precision']>4) { throw new DomainException('원본 측정 지표를 확인하세요.'); }
            $value=$metric['value'];
            if($metric['state']==='unmeasured'?$value!==null:(!(is_int($value)||is_float($value))||!is_finite((float)$value))) { throw new DomainException('측정값과 미측정 상태를 확인하세요.'); }
            $attempt=$metric['attempt']??null;$version=$metric['version']??null;
            if(($attempt!==null&&(!is_int($attempt)||$attempt<1))||($version!==null&&(!is_string($version)||strlen($version)>100))) { throw new DomainException('측정 회차와 규칙 판을 확인하세요.'); }
            foreach(['label','unit'] as $text){if(str_contains($metric[$text],"\0")||preg_match('//u',$metric[$text])!==1){throw new DomainException('측정 지표의 표시 문자를 확인하세요.');}}
            $seen[$metric['key']]=true;
            $out[]=['key'=>$metric['key'],'label'=>$metric['label'],'value'=>$value,'unit'=>$metric['unit'],
                'precision'=>$metric['precision'],'state'=>$metric['state'],'attempt'=>$attempt,'version'=>$version];
        }
        return $out;
    }

    public function authorizePublicBatch(int $actor,array $contexts): void
    {
        $context=$contexts[0];$context['publicationContexts']=$contexts;$source=$context['source'];
        $loader=$this->loaders[$source]??null;
        $result=$loader!==null?$loader($actor,$context,'publication.read.batch'):
            ($this->resolver!==null?($this->resolver)($source,$actor,$context,'publication.read.batch'):null);
        if(!is_array($result)||!is_bool($result['teacher']??null)||!is_array($result['authorizedContexts']??null)||!array_is_list($result['authorizedContexts'])){throw new DomainException('공개 결과의 일괄 권한을 확인할 수 없습니다.',403);}
        $expected=[];foreach($contexts as $item){$expected[WorkflowService::key($item)]=true;}
        $allowed=[];foreach($result['authorizedContexts'] as $item){if(!is_array($item)){throw new DomainException('공개 결과 권한 범위를 확인하세요.',403);}$key=WorkflowService::key($item);if(!isset($expected[$key])){throw new DomainException('요청 범위를 벗어난 공개 결과입니다.',403);}$allowed[$key]=true;}
        if(count($allowed)!==count($expected)){throw new DomainException('현재 배정과 공개 결과의 권한을 다시 확인하세요.',403);}
    }
}
