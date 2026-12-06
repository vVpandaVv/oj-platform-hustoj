<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Settings\Contract\{AiHttpTransport, StreamingAiHttpTransport, AiHttpResponse};
use CodingPanda\OjPlatform\Modules\Settings\Infrastructure\Ai\{AiHttpJson, OllamaClient, OpenAiCompatibleClient, GeminiClient, MeteredAiProviderClient};
use CodingPanda\OjPlatform\Modules\Settings\Application\AiUsageRecorder;
use CodingPanda\OjPlatform\Modules\Settings\Domain\AiProviderProfile;

require __DIR__ . '/ai-usage.php';
$beforeTextChat = $assertions;
$wire = new class implements AiHttpTransport, StreamingAiHttpTransport {
    public string $body = '';
    public array $sent = [];
    public bool $returned = false;
    public int $calls = 0;
    public int $failBefore = 0;
    public int $failAfterBytes = 0;
    public ?Closure $beforeReturn = null;
    public function request(string $method, string $url, array $headers, ?string $body, int $connectTimeoutSeconds, int $timeoutSeconds, array $expectedResolvedIps): AiHttpResponse {
        $this->sent = ['url'=>$url,'body'=>json_decode($body ?? '{}',true),'headers'=>$headers];
        return new AiHttpResponse(200,[], $this->body,10);
    }
    public function requestStream(string $method, string $url, array $headers, ?string $body, int $connectTimeoutSeconds, int $timeoutSeconds, array $expectedResolvedIps, callable $onChunk): AiHttpResponse {
        ++$this->calls;
        if ($this->failBefore > 0) { --$this->failBefore; throw new \CodingPanda\OjPlatform\Modules\Settings\Contract\AiProviderException('provider_unavailable', '연결 오류', true); }
        $this->sent = ['url'=>$url,'body'=>json_decode($body ?? '{}',true),'headers'=>$headers];
        $this->returned = false;
        // Split every UTF-8 sequence and every JSON/SSE delimiter across transfers.
        $bytes = 0;
        foreach (str_split($this->body, 1) as $byte) {
            $onChunk($byte);
            if ($this->failAfterBytes > 0 && ++$bytes >= $this->failAfterBytes) {
                $this->failAfterBytes = 0;
                throw new \CodingPanda\OjPlatform\Modules\Settings\Contract\AiProviderException('provider_unavailable', '전송 중단', true);
            }
        }
        if ($this->beforeReturn !== null) { ($this->beforeReturn)(); }
        $this->returned = true;
        return new AiHttpResponse(200,[], '',10);
    }
};
$store = new UsageStore();
$usage = new AiUsageRecorder($store, new UsageClock(), new UsageErrors());
$json = static fn (array $v): string => json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
$answer = "한글 문법 예제\n```python\nprint(type(1))\n```\n<img src=x onerror=alert(1)>";
foreach (['ollama','openai_compatible','gemini'] as $adapter) {
    $provider = $adapter === 'openai_compatible' ? 'openai_compatible_gateway' : $adapter;
    $profile = AiProviderProfile::tested('text', 'Text', $provider, 'https://ai.example.test', 'x_api_key', 'test-only', 'model', 'r1', ['learning_chat'], true, 30, ['8.8.8.8']);
    $http = new AiHttpJson($wire, $usage);
    $raw = match ($adapter) { 'ollama'=>new OllamaClient($http), 'gemini'=>new GeminiClient($http,$wire), default=>new OpenAiCompatibleClient($http) };
    $client = new MeteredAiProviderClient($raw, $usage);
    $wire->body = match ($adapter) {
        'ollama' => $json(['message'=>['content'=>$answer,'thinking'=>'PRIVATE_THOUGHT'], 'done'=>false]) . "\n"
            . $json(['done'=>true,'done_reason'=>'stop','prompt_eval_count'=>10,'eval_count'=>20]) . "\n",
        'gemini' => 'data: ' . $json(['candidates'=>[['content'=>['parts'=>[['text'=>'PRIVATE_THOUGHT','thought'=>true],['text'=>$answer]]]]]]) . "\r\n\r\n"
            . 'data: ' . $json(['candidates'=>[['finishReason'=>'STOP']], 'usageMetadata'=>['promptTokenCount'=>10,'candidatesTokenCount'=>20,'totalTokenCount'=>30]]) . "\r\n\r\n",
        default => ': keepalive' . "\n\n" . 'data: ' . $json(['choices'=>[['delta'=>['content'=>$answer,'reasoning_content'=>'PRIVATE_THOUGHT'], 'finish_reason'=>null]]]) . "\n\n"
            . 'data: ' . $json(['choices'=>[['delta'=>[], 'finish_reason'=>'stop']]]) . "\n\n"
            . 'data: ' . $json(['choices'=>[], 'usage'=>['prompt_tokens'=>10,'completion_tokens'=>20,'total_tokens'=>30]]) . "\n\ndata: [DONE]\n\n",
    };
    $seen = '';
    $wire->beforeReturn = function () use (&$seen,$answer): void { usageAssert($seen === $answer, 'Text arrives before the HTTP transfer returns, not after buffering.'); };
    $result = $usage->withTask('learning_chat', false, function () use ($client, $profile, &$seen, $wire): array {
        return $client->generateText($profile, [['role'=>'user','content'=>'문법 예제']], 1200, [],
            function (string $delta) use (&$seen,$wire): void { usageAssert(! $wire->returned, 'Each delta is live.'); $seen .= $delta; });
    });
    usageAssert($result['text'] === $answer && $seen === $answer, 'Free text, code fences and HTML-like text pass without feedback validation.');
    usageAssert(! str_contains($seen,'PRIVATE_THOUGHT'), 'Reasoning/thought fields are not displayed.');
    usageAssert(!isset($wire->sent['body']['format'],$wire->sent['body']['response_format']), 'No structured-output format is requested.');
    usageAssert(($store->records[array_key_last($store->records)]['total_tokens']??null)===30, 'Streaming token usage is retained.');
    if ($adapter==='gemini') { usageAssert(str_ends_with($wire->sent['url'],':streamGenerateContent?alt=sse'), 'Gemini uses its SSE endpoint.'); }
    else { usageAssert($wire->sent['body']['stream']===true, 'Native stream=true is actually sent.'); }
    $wire->beforeReturn = null;
    $wire->body = match ($adapter) {
        'ollama'=>$json(['message'=>['content'=>$answer],'done'=>true,'done_reason'=>'stop']),
        'gemini'=>$json(['candidates'=>[['content'=>['parts'=>[['text'=>$answer]]],'finishReason'=>'STOP']]]),
        default=>$json(['choices'=>[['message'=>['content'=>$answer],'finish_reason'=>'stop']]]),
    };
    usageAssert($client->generateText($profile,[],1200)['text']===$answer,'Non-stream text chat also accepts ordinary code.');
    $wire->body = match ($adapter) {
        'ollama'=>$json(['message'=>['content'=>'부분'],'done'=>false]) . "\n",
        default=>'data: ' . $json($adapter==='gemini'?['candidates'=>[['content'=>['parts'=>[['text'=>'부분']]]]]]:['choices'=>[['delta'=>['content'=>'부분'],'finish_reason'=>null]]]) . "\n\n",
    };
    usageThrows(fn ()=>$client->generateText($profile,[],1200,[],static function(string $s):void{}),'invalid_response');
}
$routingStore = new AiRoutingSettings();
$routingVault = new AiRoutingVault();
$chatProfiles = [];
foreach (['chat-primary', 'chat-fallback'] as $key) {
    $chatProfiles[] = AiProviderProfile::tested($key, $key, 'ollama', 'https://ai.example.com', 'x_api_key', 'test-only', 'model', 'r1', ['learning_chat'], true, 30, ['203.0.113.10'])->toArray();
}
$routingStore->put('ai_provider', 1, $routingVault->store(['profiles'=>$chatProfiles]));
$chatCatalog = new \CodingPanda\OjPlatform\Modules\Settings\Application\AiProviderCatalog();
$chatProviders = new \CodingPanda\OjPlatform\Modules\Settings\Application\AiProviderSettingsService($routingStore,$routingVault);
$chatRouting = new \CodingPanda\OjPlatform\Modules\Settings\Application\AiTaskRoutingService($routingStore,$chatProviders,$chatCatalog);
$chatRouting->save([new \CodingPanda\OjPlatform\Modules\Settings\Domain\AiTaskAssignment('learning_chat','chat-primary','chat-fallback',1200,'transient_only',[],true)],0);
$chatRouter = new \CodingPanda\OjPlatform\Modules\Settings\Application\StoredAiTaskRouter($chatCatalog,$chatProviders,$chatRouting,
    new \CodingPanda\OjPlatform\Modules\Settings\Application\AiProviderClientRegistry([new OllamaClient(new AiHttpJson($wire))]),
    new AiRoutingEndpointPolicy(),new \CodingPanda\OjPlatform\Modules\Settings\Application\AiTaskPromptFactory());
$chatSnapshot=$chatRouter->snapshot('learning_chat',true);
$chatRequest=new \CodingPanda\OjPlatform\Shared\Ai\AiTaskRequest('learning_chat','learning-chat-v2',['question'=>'문법 예제','policy'=>['restrict_problem_solutions'=>true]]);
$frame=$json(['message'=>['content'=>'실제 조각'],'done'=>false])."\n";
$wire->body=$frame.$json(['message'=>['content'=>' 완료'],'done'=>true,'done_reason'=>'stop'])."\n";
$seen='';
$result=$chatRouter->executeText($chatSnapshot,$chatRequest,static function(string $part)use(&$seen):void{$seen.=$part;});
usageAssert($result->output()['text']==='실제 조각 완료' && $seen==='실제 조각 완료','Task routing uses native text generation and forwards live deltas.');
$wire->failAfterBytes=strlen($frame); $start=$wire->calls;
usageThrows(fn ()=>$chatRouter->executeText($chatSnapshot,$chatRequest,static function(string $s):void{}),'provider_unavailable');
usageAssert($wire->calls===$start+1,'A provider failure after visible text must not mix in a fallback model answer.');
$wire->failBefore=1; $start=$wire->calls;
$result=$chatRouter->executeText($chatSnapshot,$chatRequest,static function(string $s):void{});
usageAssert($wire->calls===$start+2 && $result->profileKey()==='chat-fallback','Before the first delta, transient-only fallback remains available.');
$chatRouting->save([new \CodingPanda\OjPlatform\Modules\Settings\Domain\AiTaskAssignment('learning_chat','chat-primary','chat-fallback',1200,'transient_only')],1);
usageAssert($chatRouter->snapshot('learning_chat',true)->profileFingerprint()!==$chatSnapshot->profileFingerprint(),'Stream selection is part of the assignment fingerprint.');
usageThrows(fn ()=>$chatRouter->executeText($chatSnapshot,$chatRequest,static function(string $s):void{}));

$rejectWire = new class implements AiHttpTransport, StreamingAiHttpTransport {
    public int $status = 400;
    public string $body = '';
    public function request(string $method, string $url, array $headers, ?string $body, int $connectTimeoutSeconds, int $timeoutSeconds, array $expectedResolvedIps): AiHttpResponse {
        return new AiHttpResponse($this->status, [], $this->body, 1);
    }
    public function requestStream(string $method, string $url, array $headers, ?string $body, int $connectTimeoutSeconds, int $timeoutSeconds, array $expectedResolvedIps, callable $onChunk): AiHttpResponse {
        return $this->request($method,$url,$headers,$body,$connectTimeoutSeconds,$timeoutSeconds,$expectedResolvedIps);
    }
};
$rejectProfile = AiProviderProfile::tested('reject', 'Reject', 'ollama', 'https://ai.example.test', 'x_api_key', 'PRIVATE_API_KEY', 'model', 'r1', ['learning_chat'], true, 30, ['8.8.8.8']);
$rejectClient = new OllamaClient(new AiHttpJson($rejectWire));
$contextClient = new OllamaClient(new AiHttpJson($wire));
$wire->beforeReturn = null;
$wire->body = $json(['message'=>['content'=>''], 'done'=>true, 'done_reason'=>'length', 'prompt_eval_count'=>3987,'eval_count'=>109]) . "\n";
try {
    $contextClient->generateText($rejectProfile, [['role'=>'user','content'=>'input에 대해 설명해']],4096,[],static function (string $part): void {});
    throw new RuntimeException('Expected early context-length termination.');
} catch (\CodingPanda\OjPlatform\Modules\Settings\Contract\AiProviderException $error) {
    usageAssert($error->safeCode()==='output_truncated' && str_contains($error->getMessage(),'전체 문맥(num_ctx)'), 'A 3987+109 context stop must not be misdiagnosed as exhausting a 4096 output allowance.');
}
$wire->body = $json(['message'=>['content'=>''], 'done'=>true, 'done_reason'=>'length','eval_count'=>4096]) . "\n";
try {
    $contextClient->generateText($rejectProfile,[],4096,[],static function (string $part): void {});
    throw new RuntimeException('Expected full output-limit termination.');
} catch (\CodingPanda\OjPlatform\Modules\Settings\Contract\AiProviderException $error) {
    usageAssert(str_contains($error->getMessage(),'출력 토큰 한도') && !str_contains($error->getMessage(),'전체 문맥'), 'An actually exhausted output allowance retains the original specific guidance.');
}
foreach ([
    [400,['error'=>'input length exceeds maximum context length'],'context_too_small'],
    [413,['error'=>'the input length exceeds the context length'],'context_too_small'],
    [500,['error'=>['message'=>'the prompt is longer than the context length currently available to the model']],'context_too_small'],
    [400,['error'=>'unsupported option PRIVATE_API_KEY PRIVATE_SOURCE'],'invalid_request'],
    [401,['error'=>'PRIVATE_API_KEY'],'authentication_failed'],
    [429,['error'=>'PRIVATE_API_KEY'],'rate_limited'],
] as [$status,$body,$code]) {
    $rejectWire->status=$status; $rejectWire->body=$json($body);
    foreach ([false,true] as $stream) {
        try {
            $rejectClient->generateText($rejectProfile,[['role'=>'user','content'=>'PRIVATE_SOURCE']],1200,[],
                $stream ? static function (string $text): void { throw new RuntimeException('Rejected body must never become a chat delta.'); } : null);
            throw new RuntimeException('Expected request rejection.');
        } catch (\CodingPanda\OjPlatform\Modules\Settings\Contract\AiProviderException $error) {
            usageAssert($error->safeCode()===$code, 'Streaming and ordinary requests classify the same provider rejection.');
            usageAssert(!str_contains($error->getMessage(),'PRIVATE_'), 'Never expose the provider response body, credentials or echoed source.');
            if ($code==='invalid_request') { usageAssert(str_contains($error->getMessage(),'HTTP 400'), 'Unclassified bad requests show the actual status and actionable settings.'); }
        }
    }
}

$budget = new \CodingPanda\OjPlatform\Modules\Settings\Application\LearningChatPromptBudget();
$prompts = new \CodingPanda\OjPlatform\Modules\Settings\Application\AiTaskPromptFactory();
$chatInput = ['question'=>'현재 질문은 그대로', 'context'=>['problem_id'=>1101,'source'=>"print('현재 코드')\n",'learner'=>['status'=>'insufficient']],
    'policy'=>['restrict_problem_solutions'=>true], 'conversation'=>[]];
$budgetRequest = static fn (array $input): \CodingPanda\OjPlatform\Shared\Ai\AiTaskRequest =>
    new \CodingPanda\OjPlatform\Shared\Ai\AiTaskRequest('learning_chat','learning-chat-v2',$input);
$baseEstimate = $budget::estimate($prompts->messages($budgetRequest($chatInput)));
for ($i=1;$i<=100;++$i) {
    $chatInput['conversation'][]=['role'=>'user','text'=>"질문 {$i}",'context_label'=>'문제 1101'];
    $chatInput['conversation'][]=['role'=>'assistant','text'=>str_repeat('설명 ',40).$i];
}
$beforeBudget = serialize($chatInput);
$twoTurns = array_replace($chatInput,['conversation'=>array_slice($chatInput['conversation'],-4)]);
$twoTurnEstimate = $budget::estimate($prompts->messages($budgetRequest($twoTurns)));
$contextWindow = $twoTurnEstimate + 4096 + $budget::CONTEXT_MARGIN;
$bounded = $budget->prepare($prompts,$budgetRequest($chatInput),4096,$contextWindow);
usageAssert($bounded['history_reduced'] && count($bounded['messages'])===7, 'A long conversation keeps exactly the two complete newest turns that fit.');
usageAssert($bounded['messages'][2]['content']==="[당시 화면: 문제 1101]\n질문 99" && $bounded['messages'][5]['role']==='assistant', 'History is a chronological suffix, retaining its original page labels.');
usageAssert($bounded['messages'][0]['role']==='system' && str_contains($bounded['messages'][0]['content'],'제한이 켜져'), 'Trusted policy survives trimming; history never becomes a system instruction.');
usageAssert($bounded['messages'][1]===$prompts->messages($budgetRequest($chatInput))[1]
    && end($bounded['messages'])['content']===$chatInput['question'], 'Current authorized evidence and question are byte-for-byte unchanged.');
usageAssert(serialize($chatInput)===$beforeBudget, 'Budgeting does not mutate the request, stored visible history or archives.');
usageAssert($budget::estimate($bounded['messages']) + 4096 + $budget::CONTEXT_MARGIN <= $contextWindow, 'Input estimate, full output allowance and safety reserve fit the configured context.');
$exactBase = $baseEstimate + 4096 + $budget::CONTEXT_MARGIN;
$noOld = $budget->prepare($prompts,$budgetRequest($chatInput),4096,$exactBase);
usageAssert(count($noOld['messages'])===3 && $noOld['history_reduced'], 'When only mandatory input fits, omit all history without dropping current evidence.');
$shortInput = array_replace($chatInput,['conversation'=>array_slice($chatInput['conversation'],-2)]);
$allFit = $budget->prepare($prompts,$budgetRequest($shortInput),4096,16384);
usageAssert(!$allFit['history_reduced'] && count($allFit['messages'])===5, 'A small conversation remains intact.');
foreach ([8192,16384,1048576,null] as $window) {
    $limited=$budget->prepare($prompts,$budgetRequest($chatInput),4096,$window);
    usageAssert(count($limited['messages'])<=15 && $budget::estimate($limited['messages'])<=$budget::MAX_INPUT_ESTIMATE, 'Neither long sessions nor a larger model window bypass the platform input ceiling or six-turn ceiling.');
}
$giantTurn = $shortInput;
$giantTurn['conversation'][1]['text']=str_repeat('거대한 답변 ',3000);
$dropped=$budget->prepare($prompts,$budgetRequest($giantTurn),4096,8192);
usageAssert(count($dropped['messages'])===3 && $dropped['history_reduced'], 'Oversized turns are omitted whole, never cut through code or split into orphan messages.');
$orphan = array_replace($chatInput,['conversation'=>[['role'=>'assistant','text'=>'연결 없는 답변']]]);
usageAssert(count($budget->prepare($prompts,$budgetRequest($orphan),4096,8192)['messages'])===3, 'An orphan assistant answer is not replayed.');
usageAssert($budget::estimate([['role'=>'user','content'=>'{}[];']])===37, 'Code punctuation is conservatively counted byte by byte plus message framing.');
usageAssert($budget::estimate([['role'=>'user','content'=>'한글🙂']])===37, 'The sizing heuristic handles Korean and four-byte Unicode without invalid slices.');
foreach ([$exactBase-1,4096] as $smallContext) {
    try {
        $budget->prepare($prompts,$budgetRequest($chatInput),4096,$smallContext);
        throw new RuntimeException('Mandatory input must not be silently trimmed.');
    } catch (\CodingPanda\OjPlatform\Modules\Settings\Contract\AiProviderException $error) {
        usageAssert($error->safeCode()==='chat_input_budget_exceeded' && !str_contains($error->getMessage(),'현재 코드'), 'Oversized mandatory input has a safe, specific error distinct from a native provider overflow.');
    }
}

$chatRouting->save([new \CodingPanda\OjPlatform\Modules\Settings\Domain\AiTaskAssignment('learning_chat','chat-primary','chat-fallback',4096,'transient_only',['num_ctx'=>8192],true)],2);
$boundedSnapshot=$chatRouter->snapshot('learning_chat',true);
$wire->body=$json(['message'=>['content'=>'예산 내 답변'],'done'=>true,'done_reason'=>'stop'])."\n";
$start=$wire->calls;
$boundedResponse=$chatRouter->executeText($boundedSnapshot,$budgetRequest($chatInput),static function(string $part):void{});
usageAssert($wire->calls===$start+1 && ($boundedResponse->output()['history_reduced']??false), 'Proactive history reduction takes one inference, with notice metadata for the existing chat UI.');
usageAssert($wire->sent['body']['options']['num_ctx']===8192 && $wire->sent['body']['options']['num_predict']===4096
    && $wire->sent['body']['stream']===true && $wire->sent['body']['shift']===false, 'Bounded prompts preserve the explicit context, output, stream and no-shift provider options.');
usageAssert($budget::estimate($wire->sent['body']['messages'])<=8192-4096-$budget::CONTEXT_MARGIN, 'The actual wire messages, not just an intermediate history list, satisfy the input budget.');
$chatRouting->save([new \CodingPanda\OjPlatform\Modules\Settings\Domain\AiTaskAssignment('learning_chat','chat-primary','chat-fallback',4096,'transient_only',['num_ctx'=>8192],false)],3);
$boundedSnapshot=$chatRouter->snapshot('learning_chat',true);
$wire->body=$json(['message'=>['content'=>'예산 내 답변'],'done'=>true,'done_reason'=>'stop']);
$chatRouter->execute($boundedSnapshot,$budgetRequest($chatInput));
usageAssert($wire->sent['body']['stream']===false && $budget::estimate($wire->sent['body']['messages'])<=3584, 'The same prompt budget applies to non-stream generation.');
$tooLarge=array_replace($chatInput,['question'=>str_repeat('PRIVATE_SOURCE',1000)]);
$start=$wire->calls;
usageThrows(fn()=>$chatRouter->executeText($boundedSnapshot,$budgetRequest($tooLarge),static function(string $part):void{}),'chat_input_budget_exceeded');
usageAssert($wire->calls===$start, 'Oversized mandatory inputs are rejected before inference without extra summary calls or fallback.');

echo 'AI text chat: ' . ($assertions-$beforeTextChat) . " checks passed (fragmented mock transport; no live model calls).\n";
