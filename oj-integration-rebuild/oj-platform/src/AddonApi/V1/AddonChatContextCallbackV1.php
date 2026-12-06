<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\AddonApi\V1;

/** Shares bounded snapshot validation while each addon owns its access checks. */
final class AddonChatContextCallbackV1 implements AddonChatSnapshotProviderV1
{
    private readonly \Closure $read;

    /** @param array<string,array{label:string,kind:string}> $fields */
    public function __construct(callable $read, private readonly array $fields = [])
    {
        $this->read = \Closure::fromCallable($read);
        if (count($fields) > 6) { throw new \InvalidArgumentException('At most six snapshot fields are allowed.'); }
        foreach ($fields as $key => $field) {
            if (!is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $key) !== 1
                || !is_array($field) || array_diff(array_keys($field), ['label','kind']) !== []
                || !is_string($field['label'] ?? null) || !in_array($field['kind'] ?? null, ['text','code'], true)) {
                throw new \InvalidArgumentException('Invalid snapshot field declaration.');
            }
            \CodingPanda\OjPlatform\AddonApi\V1\Internal\ValueValidator::label($field['label']);
        }
    }

    public function context(AddonChatContextQueryV1 $query): ?AddonChatContextV1
    {
        $context = ($this->read)($query);
        if ($context !== null && !$context instanceof AddonChatContextV1) { throw new \UnexpectedValueException('Invalid chat context callback.'); }
        return $context;
    }

    public static function workspace(string $title, string $description, array $fields): self
    {
        return new self(static fn (AddonChatContextQueryV1 $query): ?AddonChatContextV1 =>
            $query->resourceType() === 'workspace' && $query->resourceId() === 'current'
                ? new AddonChatContextV1('workspace', 'current', $title, '1', [[
                    'label'=>'학습 자료','kind'=>'text','content'=>$description . "\n현재 실습 상태는 포함되지 않았습니다. 사용자가 명시적으로 포함한 경우에만 해당 상태를 참고하세요."
                ]]) : null, $fields);
    }

    public function snapshot(AddonChatContextQueryV1 $query, array $fields): ?AddonChatContextV1
    {
        $context = $this->context($query);
        if ($context === null) { return null; }
        if ($fields === [] || array_is_list($fields) || array_diff(array_keys($fields), array_keys($this->fields)) !== []) {
            throw new \InvalidArgumentException('Unknown workspace fields.');
        }
        $sections = $context->sections();
        // Preserve all source text while reserving the DTO's eight slots for selected state.
        while(count($sections)>7-count($fields)){
            $merged=false;
            for($i=0;$i<count($sections)-1;$i++){
                $left=$sections[$i];$right=$sections[$i+1];
                $content=$left['label'].' ('.$left['kind'].")\n".$left['content']."\n\n".$right['label'].' ('.$right['kind'].")\n".$right['content'];
                if(strlen($content)>12000)continue;
                array_splice($sections,$i,2,[['label'=>'학습 자료 원문 항목','kind'=>'text','content'=>$content]]);
                $merged=true;break;
            }
            if(!$merged)throw new \InvalidArgumentException('Source and selected state exceed section limits.');
        }
        $sections[] = ['label'=>'현재 실습 상태의 출처','kind'=>'text',
            'content'=>'아래 자료는 사용자가 이번 질문에 포함한 브라우저 실습 상태입니다. 서버가 검증한 실행·채점 결과나 전체 화면 이미지가 아닙니다. 포함하지 않은 상태·이미지·비공개 답안을 보았다고 추측하지 마세요.'];
        foreach ($fields as $key => $value) {
            if (!is_string($value) || trim($value) === '') { throw new \InvalidArgumentException('Invalid workspace value.'); }
            $sections[] = $this->fields[$key] + ['content'=>$value];
        }
        return new AddonChatContextV1($context->resourceType(), $context->resourceId(), $context->title(), $context->version(),
            $sections, 'actor_owned', $query->actorUserId());
    }
}
