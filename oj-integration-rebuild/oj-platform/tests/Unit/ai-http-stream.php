<?php

declare(strict_types=1);

require __DIR__ . '/operations.php';
$beforeHttpStream = $operationsAssertions;
$operationsProxy = null; $operationsSkipPin = false; $operationsRemoteFailure = false; $operationsPinFailure = false;
$aiTransport = new \CodingPanda\OjPlatform\Modules\Settings\Infrastructure\WordPress\WordPressAiHttpTransport(
    new class implements \CodingPanda\OjPlatform\Modules\Settings\Contract\HostAddressResolver {
        public function resolve(string $host): array { return ['8.8.8.8']; }
    }
);
$GLOBALS['operationsStreamChunks'] = ['first', 'second'];
$seen = [];
$headers = ['X-OJ-Request-Id'=>'test-stream-request'];
$aiTransport->requestStream('POST','https://ai.example.com/api/chat',$headers,'{}',3,30,['8.8.8.8'], static function(string $chunk) use (&$seen):void{$seen[]=$chunk;});
operationsAssert($seen===['first','second'],'The WordPress curl.before_send hook delivers incremental bytes.');
operationsAssert(($GLOBALS['oj_platform_test_actions']['requests-requests.before_request']??[])===[], 'Streaming hooks are removed after transfer.');
$GLOBALS['operationsStreamStatus']=429; $seen=[];
$response=$aiTransport->requestStream('POST','https://ai.example.com/api/chat',$headers,'{}',3,30,['8.8.8.8'], static function(string $chunk)use(&$seen):void{$seen[]=$chunk;});
operationsAssert($seen===[] && $response->statusCode()===429 && $response->body()==='firstsecond','HTTP error bodies are not forwarded as chat content.');
$GLOBALS['operationsStreamStatus']=200;
try {
    $aiTransport->requestStream('POST','https://ai.example.com/api/chat',$headers,'{}',3,30,['8.8.8.8'], static function(string $chunk):void{throw new DomainException('cancelled');});
    throw new RuntimeException('Cancellation did not stop transport.');
} catch (DomainException $e) { operationsAssert($e->getMessage()==='cancelled','Cancellation aborts the native write callback without retry.'); }
operationsAssert(($GLOBALS['oj_platform_test_actions']['requests-requests.before_request']??[])===[], 'Cancelled stream removes hooks.');
echo 'AI HTTP stream: ' . ($operationsAssertions-$beforeHttpStream) . " checks passed (WordPress HTTP/cURL hook mock).\n";
